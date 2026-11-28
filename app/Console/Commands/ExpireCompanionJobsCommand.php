<?php

namespace App\Console\Commands;

use App\Actions\Companion\ExpireCompanionJobsAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('companion:expire-jobs')]
#[Description('Mark unclaimed expired companion jobs as expired')]
class ExpireCompanionJobsCommand extends Command
{
    public function __construct(
        private ExpireCompanionJobsAction $expireJobs,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $expiredCount = ($this->expireJobs)();

        $this->info("Expired {$expiredCount} companion job(s).");

        return self::SUCCESS;
    }
}
