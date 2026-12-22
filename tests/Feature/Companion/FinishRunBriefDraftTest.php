<?php

use App\Actions\Auth\CreateApiTokenAction;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Enums\RunBriefStatus;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\Project;
use App\Models\RunBrief;
use App\Models\Task;
use App\Models\User;

/**
 * @return array{0: User, 1: string, 2: CompanionDevice, 3: AiConversation, 4: AiMessage, 5: RunBrief, 6: CompanionJob}
 */
function makeRunBriefFinishContext(): array
{
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->create(['project_id' => $project->id]);
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create([
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
            'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        ]);

    $conversation = AiConversation::factory()->forTask($task)->create([
        'user_id' => $user->id,
        'ai_connection_id' => null,
        'companion_device_id' => $device->id,
    ]);
    $message = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'We agreed on the schema.',
    ]);
    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => '',
    ]);
    $job = CompanionJob::factory()->claimed()->create([
        'companion_device_id' => $device->id,
        'user_id' => $user->id,
        'type' => CompanionJobType::RunBriefDraft,
        'payload' => ['run_brief_id' => $draft->id],
    ]);

    return [$user, $plainToken, $device, $conversation, $message, $draft, $job];
}

it('stores completed content and sources and leaves the draft ready for confirmation', function () {
    [, $token, , , $message, $draft, $job] = makeRunBriefFinishContext();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.run-briefs.finish', ['runBrief' => $draft->id]), [
            'status' => 'completed',
            'content' => '  Build the brief from the agreed schema.  ',
            'sources' => [$message->id],
        ])
        ->assertOk()
        ->assertJsonPath('run_brief.id', $draft->id)
        ->assertJsonPath('run_brief.status', RunBriefStatus::Draft->value);

    $fresh = $draft->fresh();

    expect($fresh->status)->toBe(RunBriefStatus::Draft)
        ->and($fresh->content)->toBe('Build the brief from the agreed schema.')
        ->and($fresh->sources)->toBe([$message->id])
        ->and($fresh->error)->toBeNull()
        ->and($fresh->isPendingGeneration())->toBeFalse()
        ->and($job->fresh()->status)->toBe(CompanionJobStatus::Completed);
});

it('stores only the brief text when the companion sends the agent JSON envelope', function () {
    [, $token, , , $message, $draft] = makeRunBriefFinishContext();

    $envelope = json_encode([
        'content' => '# Execution Brief\n\nBuild the brief from the agreed schema.',
        'sources' => [$message->id],
    ], JSON_THROW_ON_ERROR);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.run-briefs.finish', ['runBrief' => $draft->id]), [
            'status' => 'completed',
            'content' => $envelope,
            'sources' => [],
        ])
        ->assertOk()
        ->assertJsonPath('run_brief.status', RunBriefStatus::Draft->value);

    expect($draft->fresh()->content)->toBe('# Execution Brief\n\nBuild the brief from the agreed schema.')
        ->and($draft->fresh()->sources)->toBe([$message->id]);
});

it('marks the draft failed when the device fails its brief job through the generic job endpoint', function () {
    [, $token, , , , $draft, $job] = makeRunBriefFinishContext();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.jobs.fail', ['job' => $job->id]), [
            'reason' => 'Unsupported job type',
            'error_code' => 'unknown_job_type',
        ])
        ->assertSuccessful()
        ->assertJsonPath('job.status', CompanionJobStatus::Failed->value);

    expect($job->fresh()->status)->toBe(CompanionJobStatus::Failed)
        ->and($draft->fresh()->status)->toBe(RunBriefStatus::Failed)
        ->and($draft->fresh()->error)->toBe('Unsupported job type')
        ->and($draft->fresh()->isPendingGeneration())->toBeFalse();
});

it('marks the draft failed with the given reason and fails its job when the device reports a failure', function () {
    [, $token, , , , $draft, $job] = makeRunBriefFinishContext();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.run-briefs.finish', ['runBrief' => $draft->id]), [
            'status' => 'failed',
            'failure_reason' => 'The local agent crashed.',
        ])
        ->assertOk()
        ->assertJsonPath('run_brief.status', RunBriefStatus::Failed->value);

    expect($draft->fresh()->status)->toBe(RunBriefStatus::Failed)
        ->and($draft->fresh()->error)->toBe('The local agent crashed.')
        ->and($job->fresh()->status)->toBe(CompanionJobStatus::Failed)
        ->and($job->fresh()->result['reason'])->toBe('The local agent crashed.');
});

it('marks the draft failed with the citation message when a source is outside the conversation', function () {
    [, $token, , , , $draft, $job] = makeRunBriefFinishContext();
    $foreignMessage = AiMessage::factory()->create([
        'ai_conversation_id' => AiConversation::factory()->create()->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
    ]);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.run-briefs.finish', ['runBrief' => $draft->id]), [
            'status' => 'completed',
            'content' => 'Brief text.',
            'sources' => [$foreignMessage->id],
        ])
        ->assertOk();

    expect($draft->fresh()->status)->toBe(RunBriefStatus::Failed)
        ->and($draft->fresh()->error)->not->toBeNull()
        ->and($job->fresh()->status)->toBe(CompanionJobStatus::Failed);
});

it('refuses a finish from another device and treats a brief that is no longer pending as a no-op', function () {
    [$user, $token, $device, $conversation, , $draft, $job] = makeRunBriefFinishContext();

    $otherToken = CompanionDevice::generatePlainTextToken();
    CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($otherToken)
        ->create(['last_seen_at' => now()]);

    $this->withHeader('Authorization', 'Bearer '.$otherToken)
        ->postJson(route('companion.run-briefs.finish', ['runBrief' => $draft->id]), [
            'status' => 'completed',
            'content' => 'Hijacked brief.',
        ])
        ->assertNotFound();

    expect($draft->fresh()->content)->toBe('')
        ->and($draft->fresh()->status)->toBe(RunBriefStatus::Draft)
        ->and($job->fresh()->status)->toBe(CompanionJobStatus::Claimed);

    $draft->update(['content' => 'Already completed.']);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.run-briefs.finish', ['runBrief' => $draft->id]), [
            'status' => 'failed',
            'failure_reason' => 'Late failure.',
        ])
        ->assertOk()
        ->assertJsonPath('run_brief.status', RunBriefStatus::Draft->value);

    expect($draft->fresh()->content)->toBe('Already completed.')
        ->and($draft->fresh()->error)->toBeNull();

    $draft->update(['status' => RunBriefStatus::Confirmed, 'content' => 'Confirmed brief.', 'confirmed_at' => now()]);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.run-briefs.finish', ['runBrief' => $draft->id]), [
            'status' => 'completed',
            'content' => 'Replacement.',
        ])
        ->assertOk()
        ->assertJsonPath('run_brief.status', RunBriefStatus::Confirmed->value);

    expect($draft->fresh()->content)->toBe('Confirmed brief.')
        ->and($draft->fresh()->status)->toBe(RunBriefStatus::Confirmed);
});

it('requires the companion device token and validates the finish body', function () {
    [$user, $token, , , , $draft] = makeRunBriefFinishContext();
    $url = route('companion.run-briefs.finish', ['runBrief' => $draft->id]);
    $apiToken = app(CreateApiTokenAction::class)($user, 'MCP Client')->plainTextToken;

    $this->postJson($url, ['status' => 'failed', 'failure_reason' => 'x'])->assertUnauthorized();

    $this->withHeader('Authorization', 'Bearer '.$apiToken)
        ->postJson($url, ['status' => 'failed', 'failure_reason' => 'x'])
        ->assertUnauthorized();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson($url, ['status' => 'cancelled'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson($url, ['status' => 'completed'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('content');

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson($url, ['status' => 'failed'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('failure_reason');

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson($url, ['status' => 'completed', 'content' => 'Text.', 'sources' => ['not-an-id']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sources.0');

    expect($draft->fresh()->status)->toBe(RunBriefStatus::Draft)
        ->and($draft->fresh()->content)->toBe('');
});
