<?php

namespace App\Console\Commands;

use App\Actions\Companion\ExpireAgentRunStateAction;
use App\Actions\Companion\ExpireCompanionAsksAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('companion:expire-runs')]
#[Description('Expire stale pending agent run permissions and fail active runs or asks whose device went offline or timed out')]
class ExpireAgentRunsCommand extends Command
{
    public function __construct(
        private ExpireAgentRunStateAction $expireRunState,
        private ExpireCompanionAsksAction $expireAsks,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $runSummary = ($this->expireRunState)();
        $askSummary = ($this->expireAsks)();
        $failedAsks = $askSummary['failed_offline_asks'] + $askSummary['failed_timed_out_asks'];

        $this->info("Expired {$runSummary['expired_permissions']} permission(s), failed {$runSummary['failed_runs']} offline run(s), cancelled {$runSummary['timed_out_waiting_runs']} timed-out waiting run(s), and failed {$failedAsks} ask(s).");

        return self::SUCCESS;
    }
}
