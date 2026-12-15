<?php

namespace App\Jobs;

use App\Actions\RunBriefs\CompleteRunBriefDraftAction;
use App\Actions\RunBriefs\CreateRunBriefDraftCompanionJobAction;
use App\Actions\RunBriefs\RequestRunBriefDraftAction;
use App\Actions\RunBriefs\Support\RunBriefPromptBuilder;
use App\Exceptions\AiConversations\MissingAiConnectionException;
use App\Exceptions\BusinessRuleException;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\Project;
use App\Models\RunBrief;
use App\Models\Task;
use App\Models\User;
use App\Services\AiProviders\AiProviderResolver;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

/**
 * Generates a run brief draft in the background using the existing AI reply provider path.
 */
class GenerateRunBriefDraftJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const int JOB_TIMEOUT_SECONDS = 90;

    private const string GENERIC_ERROR_MESSAGE = RunBrief::GENERATION_FAILURE_MESSAGE;

    private const string PROJECT_ACCESS_LOST_MESSAGE = 'You no longer have access to this project.';

    public int $tries = 1;

    public int $timeout = self::JOB_TIMEOUT_SECONDS;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public RunBrief $runBrief,
        public ?AiConversation $conversation = null,
        public ?Task $task = null,
        public int $historyCap = RequestRunBriefDraftAction::BRIEF_MAX_HISTORY_CHARS,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->runBrief->id;
    }

    public function handle(
        AiProviderResolver $resolver,
        RunBriefPromptBuilder $promptBuilder,
        CompleteRunBriefDraftAction $completeDraft,
        CreateRunBriefDraftCompanionJobAction $createCompanionJob,
    ): void {
        $draft = $this->runBrief->fresh([
            'conversation.project',
            'conversation.user',
            'conversation.aiConnection',
            'task',
        ]);

        if (! $draft instanceof RunBrief || ! $draft->status->isDraft()) {
            return;
        }

        $conversation = $draft->conversation ?? $this->conversation;
        $task = $draft->task ?? $this->task;

        if (
            ! $conversation instanceof AiConversation
            || ! $conversation->project instanceof Project
            || ! $conversation->user instanceof User
            || ! $task instanceof Task
        ) {
            $draft->markFailedIfDraft(self::GENERIC_ERROR_MESSAGE);

            return;
        }

        if (! $conversation->user->can('view', $conversation->project)) {
            $draft->markFailedIfDraft(self::PROJECT_ACCESS_LOST_MESSAGE);

            return;
        }

        if ($conversation->usesCompanionDevice()) {
            $this->createCompanionDraftJob($draft, $conversation, $task, $promptBuilder, $createCompanionJob);

            return;
        }

        $connection = $conversation->preferredAiConnection();

        if (! $connection instanceof AiConnection) {
            $draft->markFailedIfDraft(MissingAiConnectionException::make()->getMessage());

            return;
        }

        try {
            $chatMessages = $promptBuilder->build($conversation, $task, $this->historyCap);
            $reply = $resolver->resolve($connection)->chat($connection, $chatMessages);
            $parsed = $promptBuilder->parseResponse($reply->text);

            $completeDraft($draft, $parsed['content'], $parsed['sources']);
        } catch (BusinessRuleException $exception) {
            $draft->markFailedIfDraft($exception->getMessage());
        } catch (Throwable $exception) {
            if ($draft->markFailedIfDraft(self::GENERIC_ERROR_MESSAGE)) {
                report($this->scrubApiKey($exception, $connection));
            }
        }
    }

    /**
     * Marks the draft as failed when the worker gives up on the job (timeout or
     * crash), so an empty draft is never left looking ready.
     */
    public function failed(?Throwable $exception): void
    {
        $draft = $this->runBrief->fresh();

        if ($draft instanceof RunBrief) {
            $draft->markFailedIfDraft(self::GENERIC_ERROR_MESSAGE);
        }
    }

    private function createCompanionDraftJob(
        RunBrief $draft,
        AiConversation $conversation,
        Task $task,
        RunBriefPromptBuilder $promptBuilder,
        CreateRunBriefDraftCompanionJobAction $createCompanionJob,
    ): void {
        try {
            $createCompanionJob($draft, $conversation, $promptBuilder->build($conversation, $task, $this->historyCap));
        } catch (BusinessRuleException $exception) {
            $draft->markFailedIfDraft($exception->getMessage());
        }
    }

    private function scrubApiKey(Throwable $exception, AiConnection $connection): Throwable
    {
        $apiKey = (string) $connection->api_key;

        if ($apiKey === '' || ! str_contains($exception->getMessage(), $apiKey)) {
            return $exception;
        }

        return new RuntimeException(
            str_replace($apiKey, '[REDACTED]', $exception->getMessage()),
            (int) $exception->getCode(),
        );
    }
}
