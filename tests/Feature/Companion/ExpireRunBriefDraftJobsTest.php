<?php

use App\Actions\Companion\ExpireRunBriefDraftJobsAction;
use App\Console\Commands\ExpireAgentRunsCommand;
use App\Console\Commands\ExpireCompanionJobsCommand;
use App\Enums\CompanionAgentCli;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Enums\RunBriefStatus;
use App\Models\AiConversation;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\Project;
use App\Models\RunBrief;
use App\Models\Task;
use App\Models\User;

/**
 * @return array{0: RunBrief, 1: AiConversation}
 */
function makePendingRunBriefForExpiry(): array
{
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->create(['project_id' => $project->id]);
    $device = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);
    $conversation = AiConversation::factory()->forTask($task)->create([
        'user_id' => $user->id,
        'ai_connection_id' => null,
        'companion_device_id' => $device->id,
    ]);
    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => '',
    ]);

    return [$draft, $conversation];
}

it('fails an unclaimed run_brief_draft job past its TTL and marks its brief failed with the generic message', function () {
    [$draft, $conversation] = makePendingRunBriefForExpiry();
    $job = CompanionJob::factory()->expired()->create([
        'companion_device_id' => $conversation->companion_device_id,
        'user_id' => $conversation->user_id,
        'type' => CompanionJobType::RunBriefDraft,
        'payload' => ['run_brief_id' => $draft->id],
    ]);

    $this->artisan(ExpireAgentRunsCommand::class)->assertSuccessful();

    expect($draft->fresh()->status)->toBe(RunBriefStatus::Failed)
        ->and($draft->fresh()->error)->toBe('Something went wrong. Try again.')
        ->and($job->fresh()->status)->toBe(CompanionJobStatus::Failed)
        ->and($job->fresh()->result['reason'])->toBeString()
        ->and($job->fresh()->completed_at)->not->toBeNull();
});

it('fails a claimed run_brief_draft job whose claim is older than the companion timeout', function () {
    [$draft, $conversation] = makePendingRunBriefForExpiry();
    $job = CompanionJob::factory()->claimed()->create([
        'companion_device_id' => $conversation->companion_device_id,
        'user_id' => $conversation->user_id,
        'type' => CompanionJobType::RunBriefDraft,
        'payload' => ['run_brief_id' => $draft->id],
        'claimed_at' => now()->subMinutes(ExpireRunBriefDraftJobsAction::CLAIMED_TIMEOUT_MINUTES + 1),
    ]);

    $this->artisan(ExpireAgentRunsCommand::class)->assertSuccessful();

    expect($draft->fresh()->status)->toBe(RunBriefStatus::Failed)
        ->and($draft->fresh()->error)->toBe('Something went wrong. Try again.')
        ->and($job->fresh()->status)->toBe(CompanionJobStatus::Failed);
});

it('leaves fresh run_brief_draft jobs and their briefs untouched', function () {
    [$draft, $conversation] = makePendingRunBriefForExpiry();
    $pendingJob = CompanionJob::factory()->create([
        'companion_device_id' => $conversation->companion_device_id,
        'user_id' => $conversation->user_id,
        'type' => CompanionJobType::RunBriefDraft,
        'payload' => ['run_brief_id' => $draft->id],
    ]);

    $this->artisan(ExpireAgentRunsCommand::class)->assertSuccessful();

    expect($draft->fresh()->status)->toBe(RunBriefStatus::Draft)
        ->and($draft->fresh()->isPendingGeneration())->toBeTrue()
        ->and($pendingJob->fresh()->status)->toBe(CompanionJobStatus::Pending);

    $pendingJob->update(['status' => CompanionJobStatus::Claimed, 'claimed_at' => now()]);

    $this->artisan(ExpireAgentRunsCommand::class)->assertSuccessful();

    expect($draft->fresh()->status)->toBe(RunBriefStatus::Draft)
        ->and($pendingJob->fresh()->status)->toBe(CompanionJobStatus::Claimed);
});

it('does not let companion:expire-jobs strand a run_brief_draft job, so companion:expire-runs fails the brief', function () {
    [$draft, $conversation] = makePendingRunBriefForExpiry();
    $job = CompanionJob::factory()->expired()->create([
        'companion_device_id' => $conversation->companion_device_id,
        'user_id' => $conversation->user_id,
        'type' => CompanionJobType::RunBriefDraft,
        'payload' => ['run_brief_id' => $draft->id],
    ]);

    $this->artisan(ExpireCompanionJobsCommand::class)->assertSuccessful();

    expect($job->fresh()->status)->toBe(CompanionJobStatus::Pending)
        ->and($draft->fresh()->status)->toBe(RunBriefStatus::Draft);

    $this->artisan(ExpireAgentRunsCommand::class)->assertSuccessful();

    expect($draft->fresh()->status)->toBe(RunBriefStatus::Failed)
        ->and($job->fresh()->status)->toBe(CompanionJobStatus::Failed);
});
