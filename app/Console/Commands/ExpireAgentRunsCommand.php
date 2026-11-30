<?php

namespace App\Console\Commands;

use App\Actions\Companion\ExpireAgentRunStateAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('companion:expire-runs')]
#[Description('Expire stale pending agent run permissions and fail active runs whose device went offline')]
class ExpireAgentRunsCommand extends Command
{
    public function __construct(
        private ExpireAgentRunStateAction $expireRunState,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $summary = ($this->expireRunState)();

        $this->info("Expired {$summary['expired_permissions']} permission(s) and failed {$summary['failed_runs']} offline run(s).");

        return self::SUCCESS;
    }
}
