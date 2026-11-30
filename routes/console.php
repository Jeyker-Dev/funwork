<?php

use App\Console\Commands\ExpireAgentRunsCommand;
use App\Console\Commands\ExpireCompanionJobsCommand;
use App\Console\Commands\SendDailyDigestCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(SendDailyDigestCommand::class)->hourly();
Schedule::command(ExpireCompanionJobsCommand::class)->everyMinute();
Schedule::command(ExpireAgentRunsCommand::class)->everyMinute();
