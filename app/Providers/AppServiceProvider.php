<?php

namespace App\Providers;

use App\Actions\AiConversations\SendAiMessageAction;
use App\Actions\Companion\AppendAgentRunEventsAction;
use App\Actions\Companion\PollCompanionPairingAction;
use App\Actions\Companion\RecordCompanionHeartbeatAction;
use App\Actions\Companion\StartCompanionPairingAction;
use App\Contracts\RepositoryDocsSource;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Models\AgentRun;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\CompanionPairing;
use App\Models\RepositoryConnection;
use App\Models\User;
use App\Policies\AgentRunPolicy;
use App\Policies\CompanionDevicePolicy;
use App\Policies\RepositoryConnectionPolicy;
use App\Services\AiProviders\AiProviderResolver;
use App\Services\GitHub\GitHubTokenDocsSource;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(RepositoryDocsSource::class, GitHubTokenDocsSource::class);
        $this->app->scoped(AiProviderResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRateLimiting();
        Gate::policy(RepositoryConnection::class, RepositoryConnectionPolicy::class);
        Gate::policy(CompanionDevice::class, CompanionDevicePolicy::class);
        Gate::policy(AgentRun::class, AgentRunPolicy::class);
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('github-webhooks', function (Request $request): Limit {
            $connection = $request->route('connection');
            $connectionKey = $connection instanceof RepositoryConnection
                ? (string) $connection->getKey()
                : (string) $connection;

            return Limit::perMinute(60)->by($connectionKey !== '' ? $connectionKey : (string) $request->ip());
        });

        RateLimiter::for(SendAiMessageAction::RATE_LIMITER_NAME, function (User $user): Limit {
            return Limit::perHour(SendAiMessageAction::MAX_MESSAGES_PER_HOUR)
                ->by('ai-messages:'.$user->getKey());
        });

        RateLimiter::for(StartCompanionPairingAction::RATE_LIMITER_NAME, function (Request $request): Limit {
            return Limit::perMinute(StartCompanionPairingAction::MAX_ATTEMPTS_PER_MINUTE)
                ->by('companion-pairing-start:'.(string) $request->ip());
        });

        RateLimiter::for(PollCompanionPairingAction::RATE_LIMITER_NAME, function (Request $request): Limit {
            $deviceCode = $request->input('device_code');
            $key = is_string($deviceCode) && trim($deviceCode) !== ''
                ? CompanionPairing::hashDeviceCode(trim($deviceCode))
                : (string) $request->ip();

            return Limit::perMinute(PollCompanionPairingAction::MAX_ATTEMPTS_PER_MINUTE)
                ->by('companion-pairing-poll:'.$key);
        });

        /*
         * Per-device companion rate limit budget (requests / minute / device):
         * - Heartbeat (`companion-heartbeat`): 15s interval = 4/min; limit = 12/min (3x margin).
         * - Jobs poll & lifecycle (`companion-jobs`): 3s idle poll = 20/min + ~6 claim/complete/fail = 26/min peak; limit = 60/min (>2x margin).
         * - Active run/ask streaming & permission polling (`companion-agent-run`): ~30/min permission polls + ~30/min event/chunk bursts; limit = 120/min (2x margin).
         */
        RateLimiter::for(RecordCompanionHeartbeatAction::RATE_LIMITER_NAME, function (Request $request): Limit {
            return Limit::perMinute(RecordCompanionHeartbeatAction::MAX_ATTEMPTS_PER_MINUTE)
                ->by($this->companionDeviceRateLimitKey($request, 'companion-heartbeat'));
        });

        RateLimiter::for(CompanionJob::RATE_LIMITER_NAME, function (Request $request): Limit {
            return Limit::perMinute(CompanionJob::MAX_POLL_ATTEMPTS_PER_MINUTE)
                ->by($this->companionDeviceRateLimitKey($request, 'companion-jobs'));
        });

        RateLimiter::for(AppendAgentRunEventsAction::RATE_LIMITER_NAME, function (Request $request): Limit {
            return Limit::perMinute(AppendAgentRunEventsAction::MAX_ATTEMPTS_PER_MINUTE)
                ->by($this->companionDeviceRateLimitKey($request, 'companion-agent-run'));
        });
    }

    private function companionDeviceRateLimitKey(Request $request, string $prefix): string
    {
        $device = $request->attributes->get(AuthenticateCompanionDevice::DEVICE_ATTRIBUTE);
        $suffix = $device instanceof CompanionDevice
            ? 'device:'.$device->getKey()
            : 'ip:'.(string) $request->ip();

        return $prefix.':'.$suffix;
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn () => Password::min(6));
    }
}
