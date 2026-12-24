<?php

use App\Actions\AiConversations\CancelAiReplyAction;
use App\Actions\AiConversations\ConfirmAskPlanChangeAction;
use App\Actions\AiConversations\DeleteAiConversationAction;
use App\Actions\AiConversations\DismissAskPlanChangeAction;
use App\Actions\AiConversations\EditAiMessageAction;
use App\Actions\AiConversations\RegenerateAiReplyAction;
use App\Actions\AiConversations\RenameAiConversationAction;
use App\Actions\AiConversations\RetryAiReplyAction;
use App\Actions\AiConversations\SelectAiConversationEffortAction;
use App\Actions\AiConversations\SelectAiConversationModelAction;
use App\Actions\AiConversations\SendAiMessageAction;
use App\Actions\AiConversations\StartAiConversationAction;
use App\Actions\AiConversations\SwitchAiConversationSourceAction;
use App\Actions\AiConversations\UndoAskPlanChangesAction;
use App\Actions\Tasks\ConfirmTaskPlanAction;
use App\Actions\Companion\DecideAskPermissionAction;
use App\Actions\Companion\EnsureDeviceReadyForProjectAction;
use App\Actions\RunBriefs\ConfirmRunBriefAction;
use App\Actions\RunBriefs\EditRunBriefDraftAction;
use App\Actions\RunBriefs\RequestRunBriefDraftAction;
use App\Enums\AgentAuthStatus;
use App\Enums\AgentKind;
use App\Enums\AiMessageRole;
use App\Enums\CompanionAgentCli;
use App\Enums\RunBriefStatus;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\Companion\InvalidAgentEffortException;
use App\Exceptions\Companion\InvalidAgentModelException;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessagePermission;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\RunBrief;
use App\Models\Task;
use App\Support\AgentModelCatalog;
use App\Support\TaskDiscussionQuestions;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app')]
#[Title('Ask')]
class extends Component
{
    private const array EXAMPLE_QUESTIONS = [
        'What tasks are open or blocked right now?',
        'Summarize the accepted architecture decisions.',
        'What should we focus on next based on recent notes?',
    ];

    #[Locked]
    public int $projectId;

    #[Locked]
    public ?int $conversationId = null;

    #[Locked]
    public ?int $renamingConversationId = null;

    #[Locked]
    public ?int $deletingConversationId = null;

    #[Locked]
    public ?int $editingMessageId = null;

    #[Locked]
    public ?string $syncedRunBriefSignature = null;

    public string $draft = '';

    public string $editingDraft = '';

    public string $runBriefDraftContent = '';

    public string $renameTitle = '';

    public string $selectedSource = '';

    public ?string $selectedModelId = null;

    public ?string $selectedEffortId = null;

    public ?string $staleModelNotice = null;

    public bool $echoConnected = false;

    public function mount(Project $project, ?AiConversation $conversation = null): void
    {
        $this->authorize('view', $project);
        $this->projectId = $project->id;

        if ($conversation instanceof AiConversation) {
            if ($conversation->project_id !== $project->id) {
                abort(404);
            }

            $this->authorize('view', $conversation);
            $this->conversationId = $conversation->id;
        }

        $this->syncSelectedSource();
        $this->syncRunBriefDraftContent();
    }

    public function rendering(): void
    {
        $this->syncRunBriefDraftContent();
    }

    #[Computed]
    public function project(): Project
    {
        return Project::query()->findOrFail($this->projectId);
    }

    /**
     * @return Collection<int, AiConnection>
     */
    #[Computed]
    public function availableConnections(): Collection
    {
        return Auth::user()
            ->aiConnections()
            ->orderByDesc('is_default')
            ->latest('id')
            ->get(['id', 'user_id', 'provider', 'label', 'model', 'is_default']);
    }

    /**
     * @return Collection<int, CompanionDevice>
     */
    #[Computed]
    public function allOwnDevices(): Collection
    {
        return CompanionDevice::query()
            ->where('user_id', Auth::id())
            ->whereNull('revoked_at')
            ->latest('last_seen_at')
            ->latest('id')
            ->get(['id', 'user_id', 'name', 'platform', 'agents', 'agent_models', 'linked_project_ids', 'last_seen_at', 'revoked_at']);
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{key: string, device: CompanionDevice, agent: AgentKind, cli: CompanionAgentCli}>
     */
    #[Computed]
    public function readySources(): \Illuminate\Support\Collection
    {
        return $this->askSources()
            ->reject(static fn (array $entry): bool => $entry['isSignedOut'])
            ->map(static fn (array $entry): array => [
                'key' => $entry['key'],
                'device' => $entry['device'],
                'agent' => $entry['agent'],
                'cli' => $entry['cli'],
            ])
            ->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{key: string, device: CompanionDevice, agent: AgentKind, cli: CompanionAgentCli}>
     */
    #[Computed]
    public function signedOutSources(): \Illuminate\Support\Collection
    {
        return $this->askSources()
            ->filter(static fn (array $entry): bool => $entry['isSignedOut'])
            ->map(static fn (array $entry): array => [
                'key' => $entry['key'],
                'device' => $entry['device'],
                'agent' => $entry['agent'],
                'cli' => $entry['cli'],
            ])
            ->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{key: string, device: CompanionDevice, agent: AgentKind, cli: CompanionAgentCli, isSignedOut: bool}>
     */
    private function askSources(): \Illuminate\Support\Collection
    {
        $project = $this->project;
        $entries = [];

        foreach ($this->allOwnDevices as $device) {
            if (! $device->isOnline() || ! $device->hasLinkedProject($project)) {
                continue;
            }

            foreach (AgentKind::cases() as $agent) {
                $cli = $agent->toCompanionAgentCli();

                if (! $device->hasAskCapability($cli)) {
                    continue;
                }

                $entries[] = [
                    'key' => $this->deviceSourceKey($device->id, $agent),
                    'device' => $device,
                    'agent' => $agent,
                    'cli' => $cli,
                    'isSignedOut' => $device->isAgentSignedOut($cli),
                ];
            }
        }

        return collect($entries);
    }

    /**
     * @return Collection<int, CompanionDevice>
     */
    #[Computed]
    public function readyDevices(): Collection
    {
        return new Collection(
            $this->readySources
                ->pluck('device')
                ->unique('id')
                ->values()
                ->all(),
        );
    }

    /**
     * @return Collection<int, CompanionDevice>
     */
    #[Computed]
    public function unavailableDevices(): Collection
    {
        $representedDeviceIds = $this->readyDevices
            ->pluck('id')
            ->merge($this->signedOutSources->pluck('device.id'))
            ->unique()
            ->all();

        return $this->allOwnDevices
            ->reject(static fn (CompanionDevice $device): bool => in_array($device->id, $representedDeviceIds, true))
            ->values();
    }

    #[Computed]
    public function hasAvailableSource(): bool
    {
        return $this->availableConnections->isNotEmpty() || $this->readySources->isNotEmpty();
    }

    #[Computed]
    public function activeSourceSignedOutReason(): ?string
    {
        $device = $this->activeDevice;
        $agentKind = $this->activeAgentKind;

        if (! $device instanceof CompanionDevice || ! $agentKind instanceof AgentKind) {
            return null;
        }

        if (! $device->isAgentSignedOut($agentKind->toCompanionAgentCli())) {
            return null;
        }

        return AgentAuthStatus::SignedOut->blockedReason($agentKind->label());
    }

    #[Computed]
    public function activeDevice(): ?CompanionDevice
    {
        $parsed = $this->parseDeviceSourceKey($this->selectedSource);

        if ($parsed === null) {
            return null;
        }

        return $this->allOwnDevices->firstWhere('id', $parsed['deviceId']);
    }

    #[Computed]
    public function activeAgentKind(): ?AgentKind
    {
        return $this->parseDeviceSourceKey($this->selectedSource)['agent'] ?? null;
    }

    /**
     * @return array{
     *     available: bool,
     *     families: list<array<string, mixed>>,
     *     defaultModelId: ?string,
     *     effectiveModelId: ?string,
     *     activeFamily: ?array<string, mixed>,
     *     activeOption: ?array<string, mixed>,
     *     label: string,
     *     isStale: bool,
     * }
     */
    #[Computed]
    public function activeModelState(): array
    {
        $device = $this->activeDevice;
        $agentKind = $this->activeAgentKind;

        if (! $device instanceof CompanionDevice || ! $agentKind instanceof AgentKind || ! $agentKind->supportsAskModels()) {
            return [
                'available' => false,
                'families' => [],
                'defaultModelId' => null,
                'effectiveModelId' => null,
                'activeFamily' => null,
                'activeOption' => null,
                'label' => __('Default'),
                'isStale' => false,
            ];
        }

        $cli = $agentKind->toCompanionAgentCli();
        $models = $device->agentModels($cli);

        if ($models === []) {
            return [
                'available' => false,
                'families' => [],
                'defaultModelId' => null,
                'effectiveModelId' => null,
                'activeFamily' => null,
                'activeOption' => null,
                'label' => __('Default'),
                'isStale' => $this->selectedModelId !== null,
            ];
        }

        $defaultModelId = $device->defaultAgentModelId($cli);
        $families = $agentKind === AgentKind::ClaudeCode
            ? AgentModelCatalog::groupFlat($models, $defaultModelId)
            : AgentModelCatalog::groupByFamily($models, $defaultModelId);

        $isStale = $this->selectedModelId !== null
            && ! $device->hasAgentModel($cli, $this->selectedModelId);

        $effectiveModelId = ! $isStale && $this->selectedModelId !== null
            ? $this->selectedModelId
            : ($defaultModelId ?? ($models[0]['id'] ?? null));

        $activeFamily = $families[0] ?? null;
        $activeOption = $activeFamily['options'][0] ?? null;

        foreach ($families as $family) {
            foreach ($family['options'] as $option) {
                if ($option['id'] === $effectiveModelId) {
                    $activeFamily = $family;
                    $activeOption = $option;

                    break 2;
                }
            }
        }

        return [
            'available' => true,
            'families' => $families,
            'defaultModelId' => $defaultModelId,
            'effectiveModelId' => $effectiveModelId,
            'activeFamily' => $activeFamily,
            'activeOption' => $activeOption,
            'label' => (string) ($activeFamily['family'] ?? __('Default')),
            'isStale' => $isStale,
        ];
    }

    /**
     * @return array{
     *     available: bool,
     *     efforts: list<array{id: string, name: string}>,
     *     effectiveEffortId: ?string,
     *     label: string,
     * }
     */
    #[Computed]
    public function activeEffortState(): array
    {
        $device = $this->activeDevice;
        $agentKind = $this->activeAgentKind;

        if (! $device instanceof CompanionDevice || ! $agentKind instanceof AgentKind || ! $agentKind->supportsAskEfforts()) {
            return ['available' => false, 'efforts' => [], 'effectiveEffortId' => null, 'label' => ''];
        }

        $cli = $agentKind->toCompanionAgentCli();
        $efforts = $device->agentEfforts($cli);

        if ($efforts === []) {
            return ['available' => false, 'efforts' => [], 'effectiveEffortId' => null, 'label' => ''];
        }

        $conversationEffortId = $this->conversationId !== null
            ? $this->findConversationForProjectOrFail($this->conversationId)->agent_effort_id
            : null;
        $candidateId = $conversationEffortId ?? $this->selectedEffortId;
        $isValid = $candidateId !== null && $device->hasAgentEffort($cli, $candidateId);
        $effectiveEffortId = $isValid ? $candidateId : $device->defaultAgentEffortId($cli);
        $activeOption = collect($efforts)->firstWhere('id', $effectiveEffortId) ?? $efforts[0];

        return [
            'available' => true,
            'efforts' => $efforts,
            'effectiveEffortId' => $effectiveEffortId,
            'label' => $activeOption['name'],
        ];
    }

    #[Computed]
    public function isProjectOwner(): bool
    {
        $userId = Auth::id();

        if ($userId === null || $this->project->owner_id !== $userId) {
            return false;
        }

        return $this->activeConversation === null || $this->activeConversation->user_id === $userId;
    }

    /**
     * @return array{kind: string, label: string, isOnline: bool}
     */
    #[Computed]
    public function activeSourceSummary(): array
    {
        $parsedDevice = $this->parseDeviceSourceKey($this->selectedSource);

        if ($parsedDevice !== null) {
            $device = $this->allOwnDevices->firstWhere('id', $parsedDevice['deviceId']);

            if ($device instanceof CompanionDevice) {
                $expectedKey = $this->deviceSourceKey($device->id, $parsedDevice['agent']);
                $isReady = $this->readySources->contains(fn (array $entry): bool => $entry['key'] === $expectedKey);

                return [
                    'kind' => 'device',
                    'label' => __(':agent · :device', [
                        'agent' => $parsedDevice['agent']->label(),
                        'device' => $device->name,
                    ]),
                    'isOnline' => $isReady,
                ];
            }
        }

        if (str_starts_with($this->selectedSource, 'connection:')) {
            $connectionId = (int) substr($this->selectedSource, strlen('connection:'));
            $connection = $this->availableConnections->firstWhere('id', $connectionId);

            if ($connection instanceof AiConnection) {
                $label = filled($connection->model)
                    ? $connection->displayName().' · '.$connection->model
                    : $connection->displayName();

                return [
                    'kind' => 'connection',
                    'label' => $label,
                    'isOnline' => false,
                ];
            }
        }

        return [
            'kind' => 'none',
            'label' => __('Select source'),
            'isOnline' => false,
        ];
    }

    /**
     * @return Collection<int, AiConversation>
     */
    #[Computed]
    public function conversations(): Collection
    {
        return AiConversation::query()
            ->where('user_id', Auth::id())
            ->where('project_id', $this->projectId)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get(['id', 'user_id', 'project_id', 'title', 'updated_at']);
    }

    #[Computed]
    public function activeConversation(): ?AiConversation
    {
        if ($this->conversationId === null) {
            return null;
        }

        $conversation = AiConversation::query()
            ->with([
                'task:id,project_id,title,description,status,plan_confirmed_at',
                'task.steps:id,task_id,title,position,status,completed_by_run_id',
            ])
            ->where('user_id', Auth::id())
            ->where('project_id', $this->projectId)
            ->find($this->conversationId, ['id', 'user_id', 'project_id', 'task_id', 'ai_connection_id', 'companion_device_id', 'companion_agent', 'agent_model_id', 'title', 'updated_at']);

        return $conversation;
    }

    #[Computed]
    public function linkedTask(): ?Task
    {
        $task = $this->activeConversation?->task;

        if (! $task instanceof Task || $task->project_id !== $this->projectId) {
            return null;
        }

        if (! Auth::user()?->can('view', $task)) {
            return null;
        }

        return $task;
    }

    #[Computed]
    public function activeRunBrief(): ?RunBrief
    {
        if ($this->linkedTask === null || $this->activeConversation === null) {
            return null;
        }

        return $this->activeConversation->runBriefs()
            ->reorder('id', 'desc')
            ->first();
    }

    #[Computed]
    public function hasPendingRunBrief(): bool
    {
        $brief = $this->activeRunBrief;

        return $brief instanceof RunBrief && $brief->isPendingGeneration();
    }

    /**
     * @return Collection<int, AiMessage>
     */
    #[Computed]
    public function citedRunBriefMessages(): Collection
    {
        $brief = $this->activeRunBrief;

        if (! $brief instanceof RunBrief || ! is_array($brief->sources) || $brief->sources === []) {
            return new Collection;
        }

        $sourceIds = array_values(array_filter($brief->sources, 'is_int'));

        if ($sourceIds === []) {
            return new Collection;
        }

        return $this->messages->whereIn('id', $sourceIds)->values();
    }

    /**
     * @return Collection<int, AiMessage>
     */
    #[Computed]
    public function messages(): Collection
    {
        $conversation = $this->activeConversation;

        if (! $conversation instanceof AiConversation) {
            return new Collection;
        }

        return $conversation->messages()
            ->with(['companionDevice:id,name,agent_models', 'permissions'])
            ->get([
                'id',
                'ai_conversation_id',
                'companion_device_id',
                'role',
                'content',
                'model',
                'device_label',
                'files_read',
                'tools_used',
                'last_chunk_sequence',
                'pickup_ms',
                'setup_ms',
                'answer_ms',
                'status',
                'error',
                'plan_warning',
                'plan_changes',
                'created_at',
            ]);
    }

    /**
     * @return list<int>
     */
    #[Computed]
    public function changedTaskStepIds(): array
    {
        return $this->messages
            ->filter(static fn (AiMessage $message): bool => $message->hasPlanChanges())
            ->flatMap(static fn (AiMessage $message): array => array_column($message->appliedPlanChanges(), 'step_id'))
            ->filter(static fn (mixed $stepId): bool => is_int($stepId) || is_numeric($stepId))
            ->map(static fn (mixed $stepId): int => (int) $stepId)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, AiMessage>
     */
    #[Computed]
    public function pendingAssistantMessages(): Collection
    {
        return $this->messages
            ->filter(fn (AiMessage $message): bool => $message->role === AiMessageRole::Assistant && $message->status->isPending())
            ->values();
    }

    #[Computed]
    public function hasPendingReply(): bool
    {
        return $this->pendingAssistantMessages->isNotEmpty();
    }

    #[Computed]
    public function latestAssistantMessageId(): ?int
    {
        /** @var AiMessage|null $latestAssistant */
        $latestAssistant = $this->messages
            ->where('role', AiMessageRole::Assistant)
            ->last();

        return $latestAssistant instanceof AiMessage ? $latestAssistant->id : null;
    }

    #[Computed]
    public function latestUserMessageId(): ?int
    {
        /** @var AiMessage|null $latestUser */
        $latestUser = $this->messages
            ->where('role', AiMessageRole::User)
            ->last();

        return $latestUser instanceof AiMessage ? $latestUser->id : null;
    }

    #[Computed]
    public function latestFailedAssistantMessageId(): ?int
    {
        /** @var AiMessage|null $latestAssistant */
        $latestAssistant = $this->messages
            ->where('role', AiMessageRole::Assistant)
            ->last();

        if (! $latestAssistant instanceof AiMessage || ! $latestAssistant->status->isFailed()) {
            return null;
        }

        return $latestAssistant->id;
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function exampleQuestions(): array
    {
        if ($this->linkedTask instanceof Task) {
            return TaskDiscussionQuestions::forTask($this->linkedTask);
        }

        return self::EXAMPLE_QUESTIONS;
    }

    public function selectConversation(int $conversationId): void
    {
        $conversation = $this->findConversationForProjectOrFail($conversationId);
        $this->authorize('view', $conversation);

        $this->conversationId = $conversation->id;
        $this->renamingConversationId = null;
        $this->renameTitle = '';
        $this->editingMessageId = null;
        $this->editingDraft = '';
        $this->resetErrorBag();
        $this->clearComputedCaches();
        $this->syncSelectedSource();
        $this->syncRunBriefDraftContent();

        Flux::modal('ask-history-drawer')->close();
        $this->syncBrowserUrl($conversation);
    }

    public function newChat(): void
    {
        $this->authorize('view', $this->project);

        $this->conversationId = null;
        $this->renamingConversationId = null;
        $this->renameTitle = '';
        $this->editingMessageId = null;
        $this->editingDraft = '';
        $this->resetErrorBag();
        $this->clearComputedCaches();
        $this->syncSelectedSource();
        $this->syncRunBriefDraftContent();

        Flux::modal('ask-history-drawer')->close();
        $this->syncBrowserUrl(null);
    }

    public function selectSource(
        string $sourceKey,
        SwitchAiConversationSourceAction $switchSource,
        EnsureDeviceReadyForProjectAction $ensureDeviceReady,
    ): void {
        $this->resetErrorBag('draft');
        $this->staleModelNotice = null;
        $project = $this->project;
        $this->authorize('view', $project);

        $source = $this->parseSourceKey($sourceKey);
        if ($source === null) {
            return;
        }

        try {
            if ($this->conversationId === null) {
                if (is_array($source)) {
                    $ensureDeviceReady(Auth::user(), $source['device'], $project, $source['agent']);
                }

                if ($this->selectedSource !== $sourceKey) {
                    $this->selectedModelId = null;
                }

                $this->selectedSource = $sourceKey;
                unset(
                    $this->activeSourceSummary,
                    $this->activeDevice,
                    $this->activeAgentKind,
                    $this->activeModelState,
                    $this->activeSourceSignedOutReason,
                );

                return;
            }

            $conversation = $this->findConversationForProjectOrFail($this->conversationId);
            if (is_array($source)) {
                $switchSource($conversation, Auth::user(), $source['device'], $source['agent']);
            } else {
                $switchSource($conversation, Auth::user(), $source);
            }
            $this->clearComputedCaches();
            $this->syncSelectedSource();
        } catch (BusinessRuleException $exception) {
            $this->addError('draft', $exception->getMessage());
        }
    }

    public function selectAgentModelFamily(
        string $familyName,
        SelectAiConversationModelAction $selectModel,
    ): void {
        $families = $this->activeModelState['families'];
        $currentEffort = $this->activeModelState['activeOption']['effort'] ?? null;
        $defaultModelId = $this->activeModelState['defaultModelId'];

        foreach ($families as $family) {
            if ($family['family'] !== $familyName) {
                continue;
            }

            $targetModelId = $family['options'][0]['id'] ?? null;

            if ($family['isDefault'] && $defaultModelId !== null) {
                $targetModelId = $defaultModelId;
            } elseif ($currentEffort !== null) {
                foreach ($family['options'] as $option) {
                    if ($option['effort'] === $currentEffort) {
                        $targetModelId = $option['id'];

                        break;
                    }
                }
            }

            $this->selectAgentModel($targetModelId, $selectModel);

            return;
        }
    }

    public function selectAgentModel(
        ?string $modelId,
        SelectAiConversationModelAction $selectModel,
    ): void {
        $this->resetErrorBag('draft');
        $this->staleModelNotice = null;

        if ($this->hasPendingReply) {
            return;
        }

        $project = $this->project;
        $this->authorize('view', $project);

        try {
            if ($this->conversationId === null) {
                $source = $this->parseSourceKey($this->selectedSource);

                if (
                    $modelId !== null
                    && (
                        ! is_array($source)
                        || ! $source['agent']->supportsAskModels()
                        || ! $source['device']->hasAgentModel($source['agent']->toCompanionAgentCli(), $modelId)
                    )
                ) {
                    throw InvalidAgentModelException::notAvailableOnDevice();
                }

                $this->selectedModelId = $modelId;
                unset($this->activeModelState);

                return;
            }

            $conversation = $this->findConversationForProjectOrFail($this->conversationId);
            $updated = $selectModel($conversation, Auth::user(), $modelId);
            $this->selectedModelId = $updated->agent_model_id;
            $this->clearComputedCaches();
        } catch (BusinessRuleException $exception) {
            $this->addError('draft', $exception->getMessage());
        }
    }

    public function selectAgentEffort(
        ?string $effortId,
        SelectAiConversationEffortAction $selectEffort,
    ): void {
        $this->resetErrorBag('draft');

        if ($this->hasPendingReply) {
            return;
        }

        $this->authorize('view', $this->project);

        try {
            if ($this->conversationId === null) {
                $device = $this->activeDevice;
                $agentKind = $this->activeAgentKind;

                if (
                    $effortId !== null
                    && (
                        ! $device instanceof CompanionDevice
                        || ! $agentKind instanceof AgentKind
                        || ! $agentKind->supportsAskEfforts()
                        || ! $device->hasAgentEffort($agentKind->toCompanionAgentCli(), $effortId)
                    )
                ) {
                    throw InvalidAgentEffortException::notAvailableOnDevice();
                }

                $this->selectedEffortId = $effortId;
                unset($this->activeEffortState);

                return;
            }

            $conversation = $this->findConversationForProjectOrFail($this->conversationId);
            $updated = $selectEffort($conversation, Auth::user(), $effortId);
            $this->selectedEffortId = $updated->agent_effort_id;
            $this->clearComputedCaches();
        } catch (BusinessRuleException $exception) {
            $this->addError('draft', $exception->getMessage());
        }
    }

    public function askExample(
        string $question,
        StartAiConversationAction $startConversation,
        SendAiMessageAction $sendMessage,
    ): void {
        $this->draft = $question;
        $this->sendMessage($startConversation, $sendMessage);
    }

    public function sendMessage(
        StartAiConversationAction $startConversation,
        SendAiMessageAction $sendMessage,
    ): void {
        $this->resetErrorBag('draft');
        $this->staleModelNotice = null;
        $project = $this->project;
        $this->authorize('view', $project);

        $content = $this->draft;
        $selectedSource = $this->parseSourceKey($this->selectedSource);

        try {
            if ($this->conversationId === null) {
                $selectedDevice = is_array($selectedSource) ? $selectedSource['device'] : null;
                $selectedAgent = is_array($selectedSource) ? $selectedSource['agent'] : AgentKind::Antigravity;
                $requestedModelId = $selectedDevice instanceof CompanionDevice && $selectedAgent->supportsAskModels()
                    ? $this->selectedModelId
                    : null;
                $fellBackFromStale = false;

                if (
                    $selectedDevice instanceof CompanionDevice
                    && $requestedModelId !== null
                    && ! $selectedDevice->hasAgentModel($selectedAgent->toCompanionAgentCli(), $requestedModelId)
                ) {
                    $requestedModelId = null;
                    $fellBackFromStale = true;
                }

                $requestedEffortId = $selectedDevice instanceof CompanionDevice && $selectedAgent->supportsAskEfforts()
                    && $selectedDevice->hasAgentEffort($selectedAgent->toCompanionAgentCli(), (string) $this->selectedEffortId)
                    ? $this->selectedEffortId
                    : null;

                $conversationSource = $selectedDevice ?? $selectedSource;

                $conversation = DB::transaction(function () use ($startConversation, $sendMessage, $project, $content, $conversationSource, $requestedModelId, $requestedEffortId, $selectedAgent): AiConversation {
                    $started = $startConversation(Auth::user(), $project, $conversationSource, $requestedModelId, $selectedAgent, $requestedEffortId);
                    $sendMessage($started, Auth::user(), $content);

                    return $started;
                });

                $this->conversationId = $conversation->id;
                $this->draft = '';
                $this->clearComputedCaches();
                $this->syncSelectedSource();
                if ($fellBackFromStale && $selectedDevice instanceof CompanionDevice) {
                    $this->staleModelNotice = $this->staleModelFallbackMessage($selectedDevice->name);
                }
                $this->syncBrowserUrl($conversation);

                return;
            }

            $conversation = $this->findConversationForProjectOrFail($this->conversationId);
            $previousModelId = $conversation->agent_model_id;
            $deviceName = $conversation->companionDevice?->name;

            $sendMessage($conversation, Auth::user(), $content);
            $this->draft = '';
            $this->editingMessageId = null;
            $this->editingDraft = '';
            $this->clearComputedCaches();
            $this->syncSelectedSource();

            if ($previousModelId !== null && $this->selectedModelId === null) {
                $this->staleModelNotice = $this->staleModelFallbackMessage($deviceName);
            }
        } catch (BusinessRuleException $exception) {
            $this->addError('draft', $exception->getMessage());
        }
    }

    public function retryReply(int $messageId, RetryAiReplyAction $retryReply): void
    {
        $this->resetErrorBag('draft');
        $this->staleModelNotice = null;

        $message = $this->findAssistantMessageInProjectOrFail($messageId);

        $previousModelId = $message->conversation->agent_model_id;
        $deviceName = $message->conversation->companionDevice?->name;

        try {
            $retryReply($message, Auth::user());
            $this->editingMessageId = null;
            $this->editingDraft = '';
            $this->clearComputedCaches();
            $this->syncSelectedSource();

            if ($previousModelId !== null && $this->selectedModelId === null) {
                $this->staleModelNotice = $this->staleModelFallbackMessage($deviceName);
            }
        } catch (BusinessRuleException $exception) {
            $this->addError('draft', $exception->getMessage());
        }
    }

    public function regenerateReply(int $messageId, RegenerateAiReplyAction $regenerateReply): void
    {
        $this->resetErrorBag('draft');
        $this->staleModelNotice = null;

        $message = $this->findAssistantMessageInProjectOrFail($messageId);

        $previousModelId = $message->conversation->agent_model_id;
        $deviceName = $message->conversation->companionDevice?->name;

        try {
            $regenerateReply($message, Auth::user());
            $this->editingMessageId = null;
            $this->editingDraft = '';
            $this->clearComputedCaches();
            $this->syncSelectedSource();

            if ($previousModelId !== null && $this->selectedModelId === null) {
                $this->staleModelNotice = $this->staleModelFallbackMessage($deviceName);
            }
        } catch (BusinessRuleException $exception) {
            $this->addError('draft', $exception->getMessage());
        }
    }

    public function cancelReply(CancelAiReplyAction $cancelReply): void
    {
        $this->resetErrorBag('draft');

        if ($this->conversationId === null) {
            return;
        }

        $conversation = $this->findConversationForProjectOrFail($this->conversationId);
        $pending = $conversation->messages()
            ->where('role', AiMessageRole::Assistant->value)
            ->where('status', \App\Enums\AiMessageStatus::Pending->value)
            ->reorder('id', 'desc')
            ->first();

        if (! $pending instanceof AiMessage) {
            return;
        }

        try {
            $cancelReply($pending, Auth::user());
            $this->clearComputedCaches();
        } catch (BusinessRuleException $exception) {
            $this->addError('draft', $exception->getMessage());
        }
    }

    public function approvePermission(int $permissionId, DecideAskPermissionAction $decidePermission): void
    {
        $this->decideAskPermission($permissionId, true, $decidePermission);
    }

    public function denyPermission(int $permissionId, DecideAskPermissionAction $decidePermission): void
    {
        $this->decideAskPermission($permissionId, false, $decidePermission);
    }

    public function confirmTaskPlan(ConfirmTaskPlanAction $confirmTaskPlan): void
    {
        $this->resetErrorBag('plan');

        if ($this->linkedTask === null) {
            return;
        }

        try {
            $confirmTaskPlan($this->linkedTask, Auth::user());
            $this->clearComputedCaches();
        } catch (BusinessRuleException $exception) {
            $this->addError('plan', $exception->getMessage());
        }
    }

    public function undoPlanChanges(int $messageId, UndoAskPlanChangesAction $undoPlanChanges): void
    {
        $this->resetErrorBag('plan');
        $message = $this->findAssistantMessageInProjectOrFail($messageId);

        if ($message->ai_conversation_id !== $this->conversationId) {
            abort(404);
        }

        try {
            $undoPlanChanges($message, Auth::user());
            $this->clearComputedCaches();
        } catch (BusinessRuleException $exception) {
            $this->addError('plan', $exception->getMessage());
        }
    }

    public function confirmPlanStepChange(
        int $messageId,
        int $stepId,
        ConfirmAskPlanChangeAction $confirmPlanStepChange,
    ): void {
        $this->resetErrorBag('plan');
        $message = $this->findAssistantMessageInProjectOrFail($messageId);

        if ($message->ai_conversation_id !== $this->conversationId) {
            abort(404);
        }

        try {
            $confirmPlanStepChange($message, Auth::user(), $stepId);
            $this->clearComputedCaches();
        } catch (BusinessRuleException $exception) {
            $this->addError('plan', $exception->getMessage());
        }
    }

    public function dismissPlanStepChange(
        int $messageId,
        int $stepId,
        DismissAskPlanChangeAction $dismissPlanStepChange,
    ): void {
        $this->resetErrorBag('plan');
        $message = $this->findAssistantMessageInProjectOrFail($messageId);

        if ($message->ai_conversation_id !== $this->conversationId) {
            abort(404);
        }

        try {
            $dismissPlanStepChange($message, Auth::user(), $stepId);
            $this->clearComputedCaches();
        } catch (BusinessRuleException $exception) {
            $this->addError('plan', $exception->getMessage());
        }
    }

    public function startEditMessage(int $messageId): void
    {
        $this->resetErrorBag('editingDraft');

        if ($this->hasPendingReply || $this->conversationId === null || $messageId !== $this->latestUserMessageId) {
            return;
        }

        $conversation = $this->findConversationForProjectOrFail($this->conversationId);
        $this->authorize('send', $conversation);

        $message = $conversation->messages()
            ->where('role', AiMessageRole::User->value)
            ->whereKey($messageId)
            ->firstOrFail();

        $this->editingMessageId = $message->id;
        $this->editingDraft = $message->content;
    }

    public function cancelEditMessage(): void
    {
        $this->editingMessageId = null;
        $this->editingDraft = '';
        $this->resetErrorBag('editingDraft');
    }

    public function saveEditedMessage(EditAiMessageAction $editMessage): void
    {
        $this->resetErrorBag(['editingDraft', 'draft']);
        $this->staleModelNotice = null;

        if ($this->editingMessageId === null || $this->conversationId === null) {
            return;
        }

        $conversation = $this->findConversationForProjectOrFail($this->conversationId);
        $message = $conversation->messages()
            ->with('conversation.companionDevice')
            ->where('role', AiMessageRole::User->value)
            ->whereKey($this->editingMessageId)
            ->firstOrFail();

        $previousModelId = $conversation->agent_model_id;
        $deviceName = $conversation->companionDevice?->name;

        try {
            $editMessage($message, Auth::user(), $this->editingDraft);
            $this->editingMessageId = null;
            $this->editingDraft = '';
            $this->clearComputedCaches();
            $this->syncSelectedSource();

            if ($previousModelId !== null && $this->selectedModelId === null) {
                $this->staleModelNotice = $this->staleModelFallbackMessage($deviceName);
            }
        } catch (BusinessRuleException $exception) {
            $this->addError('editingDraft', $exception->getMessage());
        }
    }

    public function startRename(int $conversationId): void
    {
        $conversation = $this->findConversationForProjectOrFail($conversationId);
        $this->authorize('update', $conversation);

        $this->renamingConversationId = $conversation->id;
        $this->renameTitle = (string) ($conversation->title ?? '');
        $this->resetErrorBag('renameTitle');
    }

    public function cancelRename(): void
    {
        $this->renamingConversationId = null;
        $this->renameTitle = '';
        $this->resetErrorBag('renameTitle');
    }

    public function saveRename(RenameAiConversationAction $renameConversation): void
    {
        if ($this->renamingConversationId === null) {
            return;
        }

        $conversation = $this->findConversationForProjectOrFail($this->renamingConversationId);

        try {
            $renameConversation($conversation, Auth::user(), $this->renameTitle);
            $this->cancelRename();
            $this->clearComputedCaches();
        } catch (BusinessRuleException $exception) {
            $this->addError('renameTitle', $exception->getMessage());
        }
    }

    public function confirmDelete(int $conversationId): void
    {
        $conversation = $this->findConversationForProjectOrFail($conversationId);
        $this->authorize('delete', $conversation);

        $this->deletingConversationId = $conversation->id;
        Flux::modal('confirm-delete-ai-conversation')->show();
    }

    public function deleteConversation(DeleteAiConversationAction $deleteConversation): void
    {
        if ($this->deletingConversationId === null) {
            return;
        }

        $conversation = $this->findConversationForProjectOrFail($this->deletingConversationId);
        $deletedActive = $this->conversationId === $conversation->id;

        $deleteConversation($conversation, Auth::user());

        if ($deletedActive) {
            $this->conversationId = null;
            $this->syncBrowserUrl(null);
        }

        if ($this->renamingConversationId === $conversation->id) {
            $this->cancelRename();
        }

        $this->deletingConversationId = null;
        $this->clearComputedCaches();
        $this->syncRunBriefDraftContent();

        Flux::modal('confirm-delete-ai-conversation')->close();
        Flux::toast(__('Conversation deleted.'), variant: 'success');
    }

    public function requestRunBriefDraft(RequestRunBriefDraftAction $requestDraft): void
    {
        $this->resetErrorBag('runBrief');

        if ($this->conversationId === null) {
            return;
        }

        $conversation = $this->findConversationForProjectOrFail($this->conversationId);

        try {
            $requestDraft($conversation, Auth::user());
            $this->clearComputedCaches();
            $this->syncRunBriefDraftContent();
        } catch (BusinessRuleException $exception) {
            $this->addError('runBrief', $exception->getMessage());
        }
    }

    public function saveRunBriefDraft(EditRunBriefDraftAction $editDraft): void
    {
        $this->resetErrorBag('runBrief');

        $brief = $this->activeRunBrief;

        if (! $brief instanceof RunBrief) {
            return;
        }

        try {
            $editDraft($brief, Auth::user(), $this->runBriefDraftContent);
            $this->clearComputedCaches();
            $this->syncRunBriefDraftContent();
        } catch (BusinessRuleException $exception) {
            $this->addError('runBrief', $exception->getMessage());
        }
    }

    public function confirmRunBrief(
        EditRunBriefDraftAction $editDraft,
        ConfirmRunBriefAction $confirmBrief,
    ): void {
        $this->resetErrorBag('runBrief');

        $brief = $this->activeRunBrief;

        if (! $brief instanceof RunBrief) {
            return;
        }

        try {
            if ($brief->status === RunBriefStatus::Draft && trim($this->runBriefDraftContent) !== trim((string) $brief->content)) {
                $brief = $editDraft($brief, Auth::user(), $this->runBriefDraftContent);
            }

            $confirmBrief($brief, Auth::user());
            $this->clearComputedCaches();
            $this->syncRunBriefDraftContent();
        } catch (BusinessRuleException $exception) {
            $this->addError('runBrief', $exception->getMessage());
        }
    }

    public function reviseRunBrief(): void
    {
        $this->resetErrorBag('runBrief');

        if ($this->conversationId === null) {
            return;
        }

        $conversation = $this->findConversationForProjectOrFail($this->conversationId);
        $this->authorize('update', $conversation);

        $confirmed = $this->activeRunBrief;

        if (! $confirmed instanceof RunBrief || ! $confirmed->status->isConfirmed()) {
            return;
        }

        DB::transaction(function () use ($conversation, $confirmed): void {
            $conversation->runBriefs()
                ->whereIn('status', [RunBriefStatus::Draft->value, RunBriefStatus::Failed->value])
                ->delete();

            RunBrief::create([
                'ai_conversation_id' => $conversation->id,
                'task_id' => $confirmed->task_id,
                'content' => $confirmed->content,
                'sources' => $confirmed->sources,
                'status' => RunBriefStatus::Draft,
                'error' => null,
            ]);
        });

        $this->clearComputedCaches();
        $this->syncRunBriefDraftContent();
    }

    private function findConversationForProjectOrFail(int $conversationId): AiConversation
    {
        $conversation = AiConversation::query()->findOrFail($conversationId);

        if ($conversation->project_id !== $this->projectId) {
            abort(404);
        }

        return $conversation;
    }

    private function findAssistantMessageInProjectOrFail(int $messageId): AiMessage
    {
        $message = AiMessage::query()
            ->with('conversation.companionDevice')
            ->where('role', AiMessageRole::Assistant->value)
            ->findOrFail($messageId);

        if ($message->conversation->project_id !== $this->projectId) {
            abort(404);
        }

        return $message;
    }

    private function decideAskPermission(
        int $permissionId,
        bool $approve,
        DecideAskPermissionAction $decidePermission,
    ): void {
        $this->resetErrorBag('permission');

        if ($this->conversationId === null) {
            return;
        }

        $permission = AiMessagePermission::query()
            ->with('aiMessage.conversation')
            ->findOrFail($permissionId);

        if (
            $permission->aiMessage->ai_conversation_id !== $this->conversationId
            || $permission->aiMessage->conversation->project_id !== $this->projectId
        ) {
            abort(404);
        }

        $optionId = $approve ? $permission->allowOptionId() : $permission->rejectOptionId();

        if ($optionId === null) {
            $this->addError('permission', $approve
                ? __('No allow option is available for this permission request.')
                : __('No deny option is available for this permission request.'));

            return;
        }

        try {
            $decidePermission(Auth::user(), $permission, $optionId);
            $this->clearComputedCaches();
        } catch (BusinessRuleException $exception) {
            $this->addError('permission', $exception->getMessage());
            Flux::toast($exception->getMessage(), variant: 'danger');
            $this->clearComputedCaches();
        }
    }

    private function clearComputedCaches(): void
    {
        unset(
            $this->conversations,
            $this->activeConversation,
            $this->linkedTask,
            $this->activeRunBrief,
            $this->hasPendingRunBrief,
            $this->citedRunBriefMessages,
            $this->activeEffortState,
            $this->messages,
            $this->changedTaskStepIds,
            $this->pendingAssistantMessages,
            $this->hasPendingReply,
            $this->latestAssistantMessageId,
            $this->latestUserMessageId,
            $this->latestFailedAssistantMessageId,
            $this->availableConnections,
            $this->allOwnDevices,
            $this->readySources,
            $this->signedOutSources,
            $this->readyDevices,
            $this->unavailableDevices,
            $this->hasAvailableSource,
            $this->activeDevice,
            $this->activeAgentKind,
            $this->activeModelState,
            $this->activeSourceSummary,
            $this->activeSourceSignedOutReason,
            $this->isProjectOwner,
            $this->exampleQuestions,
        );
    }

    private function syncRunBriefDraftContent(): void
    {
        $brief = $this->activeRunBrief;

        if (! $brief instanceof RunBrief) {
            $this->runBriefDraftContent = '';
            $this->syncedRunBriefSignature = null;

            return;
        }

        $signature = sprintf(
            '%d:%s:%s',
            $brief->id,
            $brief->status->value,
            $brief->isPendingGeneration() ? 'pending' : 'ready',
        );

        if ($this->syncedRunBriefSignature !== $signature) {
            $this->runBriefDraftContent = (string) $brief->content;
            $this->syncedRunBriefSignature = $signature;
        }
    }

    private function syncSelectedSource(): void
    {
        $conversation = $this->activeConversation;

        if ($conversation instanceof AiConversation) {
            if ($conversation->companion_device_id !== null) {
                $agentKind = $conversation->companionAgentKind();
                $this->selectedSource = $this->deviceSourceKey($conversation->companion_device_id, $agentKind);
                $this->selectedModelId = $agentKind->supportsAskModels() ? $conversation->agent_model_id : null;

                return;
            }

            if ($conversation->ai_connection_id !== null) {
                $this->selectedSource = 'connection:'.$conversation->ai_connection_id;
                $this->selectedModelId = null;

                return;
            }
        }

        $this->selectedModelId = null;

        $firstConnection = $this->availableConnections->first();
        if ($firstConnection instanceof AiConnection) {
            $this->selectedSource = 'connection:'.$firstConnection->id;

            return;
        }

        $firstSource = $this->readySources->first();
        if (is_array($firstSource)) {
            $this->selectedSource = $firstSource['key'];

            return;
        }

        $firstSignedOutSource = $this->signedOutSources->first();
        if (is_array($firstSignedOutSource)) {
            $this->selectedSource = $firstSignedOutSource['key'];

            return;
        }

        $this->selectedSource = '';
    }

    private function staleModelFallbackMessage(?string $deviceName): string
    {
        return __('Selected model is no longer reported by :device — using its default.', [
            'device' => filled($deviceName) ? $deviceName : __('this computer'),
        ]);
    }

    /**
     * @return AiConnection|array{device: CompanionDevice, agent: AgentKind}|null
     */
    private function parseSourceKey(string $sourceKey): AiConnection|array|null
    {
        $parsedDevice = $this->parseDeviceSourceKey($sourceKey);

        if ($parsedDevice !== null) {
            $device = CompanionDevice::query()
                ->where('user_id', Auth::id())
                ->whereNull('revoked_at')
                ->find($parsedDevice['deviceId']);

            return $device instanceof CompanionDevice
                ? ['device' => $device, 'agent' => $parsedDevice['agent']]
                : null;
        }

        if (str_starts_with($sourceKey, 'connection:')) {
            $connectionId = (int) substr($sourceKey, strlen('connection:'));

            return AiConnection::query()
                ->where('user_id', Auth::id())
                ->find($connectionId);
        }

        return null;
    }

    /**
     * @return array{deviceId: int, agent: AgentKind}|null
     */
    private function parseDeviceSourceKey(string $sourceKey): ?array
    {
        if (preg_match('/^device:(\d+)$/', $sourceKey, $matches) === 1) {
            return [
                'deviceId' => (int) $matches[1],
                'agent' => AgentKind::Antigravity,
            ];
        }

        if (preg_match('/^device:(\d+):([a-z0-9-]+)$/', $sourceKey, $matches) === 1) {
            $agent = AgentKind::tryFrom($matches[2]);

            if (! $agent instanceof AgentKind) {
                return null;
            }

            return [
                'deviceId' => (int) $matches[1],
                'agent' => $agent,
            ];
        }

        return null;
    }

    private function deviceSourceKey(int $deviceId, AgentKind $agent): string
    {
        return $agent === AgentKind::Antigravity
            ? 'device:'.$deviceId
            : 'device:'.$deviceId.':'.$agent->value;
    }

    private function syncBrowserUrl(?AiConversation $conversation): void
    {
        $url = $conversation instanceof AiConversation
            ? route('project.ask', [$this->project, $conversation])
            : route('project.ask', $this->project);

        $this->js('window.history.replaceState({}, "", '.json_encode($url).')');
    }
};
?>

<div
    x-data="askStream()"
    data-conversation-id="{{ $this->conversationId ?? '' }}"
    data-pending-message-ids="{{ $this->pendingAssistantMessages->pluck('id')->implode(',') }}"
    data-pending-sequences="{{ json_encode((object) $this->pendingAssistantMessages->mapWithKeys(fn (\App\Models\AiMessage $message): array => [(string) $message->id => (int) $message->last_chunk_sequence])->all()) }}"
    @if ($this->hasPendingReply || $this->hasPendingRunBrief) wire:poll.{{ $this->echoConnected ? '10s' : '2s' }} @endif
    class="max-w-7xl mx-auto w-full min-w-0 py-1 sm:py-2"
>
    <div class="flex flex-col lg:flex-row gap-5 min-w-0 lg:h-[calc(100vh-8.5rem)]">
        {{-- Desktop History Column --}}
        <aside
            aria-label="{{ __('Conversation history') }}"
            class="hidden lg:flex lg:w-72 xl:w-80 shrink-0 flex-col bg-surface-card rounded-2xl border border-ghost shadow-ambient overflow-hidden"
        >
            @include('components.projects.ask.history-panel', [
                'conversations' => $this->conversations,
                'activeConversationId' => $this->conversationId,
                'renamingConversationId' => $this->renamingConversationId,
                'keyPrefix' => 'desktop',
            ])
        </aside>

        {{-- Main Chat Surface --}}
        <section class="flex-1 min-w-0 flex flex-col bg-surface-card rounded-2xl border border-ghost shadow-ambient overflow-hidden min-h-[70vh] lg:min-h-0">
            <header class="px-4 sm:px-6 py-3.5 border-b border-ghost flex items-center justify-between gap-3 shrink-0 min-w-0">
                <div class="flex items-center gap-2.5 min-w-0">
                    <flux:modal.trigger name="ask-history-drawer" class="lg:hidden shrink-0">
                        <flux:button
                            type="button"
                            size="sm"
                            variant="ghost"
                            icon="bars-3-bottom-left"
                            aria-label="{{ __('Open conversation history') }}"
                            data-test="open-ask-history-drawer"
                            class="min-h-11 min-w-11"
                        />
                    </flux:modal.trigger>

                    <div class="min-w-0">
                        <h1 class="font-headline font-bold text-base sm:text-lg text-ink truncate">
                            {{ $this->activeConversation?->title ?: __('Ask about :project', ['project' => $this->project->name]) }}
                        </h1>
                        @if ($this->linkedTask !== null)
                            <div class="flex items-center gap-1.5 mt-0.5 min-w-0">
                                <span class="text-xs text-ink-muted shrink-0">{{ __('Task:') }}</span>
                                <a
                                    href="{{ route('project.tasks', ['project' => $this->project, 'task' => $this->linkedTask->id]) }}"
                                    wire:navigate
                                    data-test="ask-linked-task-link"
                                    class="inline-flex items-center gap-1 py-0.5 max-md:min-h-11 text-xs font-medium text-accent-content hover:underline truncate min-w-0 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand rounded"
                                >
                                    <flux:icon.check-circle variant="micro" class="size-3.5 shrink-0" aria-hidden="true" />
                                    <span class="truncate">{{ $this->linkedTask->title }}</span>
                                </a>
                            </div>
                        @endif
                        <p class="text-xs text-ink-muted truncate">
                            {{ __('Answers use only this project\'s tasks, decisions, notebooks, and inbox.') }}
                        </p>
                    </div>
                </div>

                <flux:button
                    type="button"
                    size="sm"
                    variant="ghost"
                    icon="plus"
                    wire:click="newChat"
                    class="lg:hidden shrink-0 min-h-11"
                >
                    {{ __('New') }}
                </flux:button>
            </header>

            {{-- Message Thread --}}
            <div class="flex-1 overflow-y-auto px-4 sm:px-6 py-6 min-w-0">
                <div class="max-w-3xl mx-auto w-full flex flex-col gap-6 min-w-0">
                    @if ($this->activeConversation !== null && $this->linkedTask !== null)
                        <x-projects.ask.task-plan-card
                            :task="$this->linkedTask"
                            :project="$this->project"
                            :changed-step-ids="$this->changedTaskStepIds"
                        />
                        <flux:error name="plan" />
                    @endif

                    @if ($this->messages->isEmpty())
                        @if ($this->linkedTask !== null)
                            <div data-test="ask-task-opening" class="flex flex-col gap-3 min-w-0">
                                <div class="flex items-start gap-3 min-w-0">
                                    <div class="size-8 rounded-xl bg-brand-tint text-accent-content flex items-center justify-center shrink-0 mt-0.5" aria-hidden="true">
                                        <flux:icon.sparkles class="size-4" />
                                    </div>

                                    <div class="flex-1 min-w-0 space-y-1">
                                        <h2 class="font-headline font-semibold text-base text-ink">
                                            {{ __('Where do you want to start?') }}
                                        </h2>
                                        <p class="text-sm text-ink-muted leading-relaxed">
                                            {{ __('Pick an open question below to start the discussion, or write your own message.') }}
                                        </p>
                                    </div>
                                </div>

                                <div class="w-full flex flex-col gap-2 text-left sm:pl-11">
                                    @foreach ($this->exampleQuestions as $index => $question)
                                        <button
                                            type="button"
                                            wire:click="askExample(@js($question))"
                                            @disabled(! $this->hasAvailableSource || $this->activeSourceSignedOutReason !== null)
                                            data-test="ask-example-{{ $index }}"
                                            class="w-full rounded-xl border border-ghost bg-surface-low/60 hover:bg-surface-low px-4 py-3 min-h-11 text-sm font-medium text-ink flex items-center justify-between gap-3 transition-colors cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                                        >
                                            <span>{{ $question }}</span>
                                            <flux:icon.arrow-right class="size-4 text-ink-muted shrink-0" aria-hidden="true" />
                                        </button>
                                    @endforeach
                                </div>
                            </div>
                        @else
                            <div class="py-6 sm:py-10 flex flex-col items-center text-center gap-6">
                                <div class="size-12 rounded-2xl bg-brand-tint text-accent-content flex items-center justify-center" aria-hidden="true">
                                    <flux:icon.sparkles class="size-6" />
                                </div>

                                <div class="space-y-1.5 max-w-md">
                                    <h2 class="font-headline font-bold text-xl text-ink">
                                        {{ __('What do you want to know about :project?', ['project' => $this->project->name]) }}
                                    </h2>
                                    <p class="text-sm text-ink-muted leading-relaxed">
                                        {{ __('Ask questions grounded in your project data with inline citations to ADRs, tasks, and notebook pages.') }}
                                    </p>
                                </div>

                                @if ($this->hasAvailableSource)
                                    <div class="w-full max-w-lg flex flex-col gap-2.5 text-left">
                                        @foreach ($this->exampleQuestions as $index => $question)
                                            <button
                                                type="button"
                                                wire:click="askExample(@js($question))"
                                                @disabled($this->activeSourceSignedOutReason !== null)
                                                data-test="ask-example-{{ $index }}"
                                                class="w-full rounded-xl border border-ghost bg-surface-low/60 hover:bg-surface-low px-4 py-3 min-h-11 text-sm font-medium text-ink flex items-center justify-between gap-3 transition-colors cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                                            >
                                                <span>{{ $question }}</span>
                                                <flux:icon.arrow-right class="size-4 text-ink-muted shrink-0" aria-hidden="true" />
                                            </button>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @endif
                    @else
                        @foreach ($this->messages as $message)
                            @if ($message->role === \App\Enums\AiMessageRole::User)
                                <div id="ai-message-{{ $message->id }}" wire:key="ai-message-{{ $message->id }}" class="flex flex-col items-end gap-1.5 min-w-0">
                                    @if ($this->editingMessageId === $message->id)
                                        <form
                                            wire:submit="saveEditedMessage"
                                            class="w-full max-w-[92%] sm:max-w-[82%] rounded-2xl border border-brand-strong bg-surface-card p-3 space-y-2.5 shadow-ambient"
                                        >
                                            <label for="edit-question-{{ $message->id }}" class="sr-only">
                                                {{ __('Edit question') }}
                                            </label>
                                            <textarea
                                                id="edit-question-{{ $message->id }}"
                                                wire:model="editingDraft"
                                                rows="3"
                                                @keydown.enter="if (! $event.shiftKey && ! $event.isComposing) { $event.preventDefault(); $wire.saveEditedMessage(); }"
                                                @keydown.escape="$wire.cancelEditMessage()"
                                                class="w-full resize-y bg-transparent text-sm text-ink placeholder:text-ink-subtle outline-none"
                                            ></textarea>

                                            <flux:error name="editingDraft" />

                                            <div class="flex flex-wrap items-center justify-end gap-2">
                                                <flux:button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    wire:click="cancelEditMessage"
                                                    class="max-md:min-h-11"
                                                >
                                                    {{ __('Cancel') }}
                                                </flux:button>

                                                <flux:button
                                                    type="submit"
                                                    size="sm"
                                                    variant="primary"
                                                    data-test="save-edit-message-{{ $message->id }}"
                                                    class="max-md:min-h-11"
                                                >
                                                    {{ __('Save & resend') }}
                                                </flux:button>
                                            </div>
                                        </form>
                                    @else
                                        <div class="max-w-[88%] sm:max-w-[78%] rounded-2xl rounded-br-sm bg-brand-tint/75 dark:bg-surface-high px-4 py-3 text-sm text-ink whitespace-pre-wrap break-words">{{ $message->content }}</div>

                                        @if ($message->id === $this->latestUserMessageId && ! $this->hasPendingReply)
                                            <button
                                                type="button"
                                                wire:click="startEditMessage({{ $message->id }})"
                                                data-test="edit-user-message-{{ $message->id }}"
                                                class="inline-flex items-center gap-1 px-2 py-1 min-h-7 max-md:min-h-11 rounded-lg text-xs font-medium text-ink-muted hover:text-ink hover:bg-surface-low transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                                            >
                                                <flux:icon.pencil variant="micro" class="size-3.5" aria-hidden="true" />
                                                <span>{{ __('Edit') }}</span>
                                            </button>
                                        @endif
                                    @endif
                                </div>
                            @else
                                <div id="ai-message-{{ $message->id }}" wire:key="ai-message-{{ $message->id }}" class="flex items-start gap-3 min-w-0">
                                    <div class="size-8 rounded-xl bg-brand-tint text-accent-content flex items-center justify-center shrink-0 mt-0.5" aria-hidden="true">
                                        <flux:icon.sparkles class="size-4" />
                                    </div>

                                    <div class="flex-1 min-w-0 max-w-full flex flex-col gap-2.5">
                                        @if ($message->isFromCompanion())
                                            <div class="flex items-center gap-2 text-xs text-ink-muted">
                                                <flux:icon.computer-desktop variant="micro" class="size-3.5 text-accent-content shrink-0" aria-hidden="true" />
                                                <span class="font-medium text-ink truncate">
                                                    {{ \App\Support\AgentModelCatalog::formatHeaderLabel($message->model, (string) $message->device_label, $message->companionDevice, $this->activeConversation?->companionAgentKind() ?? \App\Enums\AgentKind::Antigravity) }}
                                                </span>
                                                @if ($message->status->isPending())
                                                    <span class="size-1.5 rounded-full bg-emerald-500 animate-pulse motion-reduce:animate-none shrink-0" aria-hidden="true"></span>
                                                @elseif ($message->status->isCompleted())
                                                    <span class="size-1.5 rounded-full bg-emerald-500 shrink-0" aria-hidden="true"></span>
                                                @elseif ($message->status->isCancelled())
                                                    <span class="size-1.5 rounded-full bg-ink-subtle shrink-0" aria-hidden="true"></span>
                                                @else
                                                    <span class="size-1.5 rounded-full bg-danger shrink-0" aria-hidden="true"></span>
                                                @endif
                                            </div>
                                        @endif

                                        @if ($message->status->isPending())
                                            @if (filled($message->content))
                                                <div class="markdown-content text-sm min-w-0 max-w-full overflow-hidden">
                                                    {{ \App\Support\AiReplyFormatter::toHtml($message->content) }}
                                                </div>
                                            @endif

                                            <div
                                                x-show="streamedTextFor({{ $message->id }}).length > 0"
                                                x-cloak
                                                x-text="streamedTextFor({{ $message->id }})"
                                                data-test="ask-streamed-text-{{ $message->id }}"
                                                class="text-sm text-ink whitespace-pre-wrap break-words min-w-0 max-w-full"
                                            ></div>

                                            <flux:error name="permission" />

                                            @php
                                                $resolvedAskPermissions = $message->permissions->reject(
                                                    fn ($permission): bool => $permission->isPending() && ! $permission->isExpired()
                                                );
                                                $pendingAskPermissions = $message->permissions->filter(
                                                    fn ($permission): bool => $permission->isPending() && ! $permission->isExpired()
                                                );
                                                $permissionDeviceName = filled($message->device_label) ? $message->device_label : __('your computer');
                                            @endphp

                                            @foreach ($resolvedAskPermissions as $resolvedPermission)
                                                @php
                                                    $effectiveStatus = $resolvedPermission->isPending() && $resolvedPermission->isExpired()
                                                        ? \App\Enums\AgentPermissionStatus::Expired
                                                        : $resolvedPermission->status;
                                                @endphp
                                                <div
                                                    wire:key="ask-resolved-permission-{{ $resolvedPermission->id }}"
                                                    class="rounded-xl border border-ghost bg-surface-low/60 px-3.5 py-2 flex flex-wrap items-center justify-between gap-2 text-xs min-w-0"
                                                >
                                                    <code class="font-mono text-ink-muted break-all">{{ $resolvedPermission->title }}</code>
                                                    <span class="px-2 py-0.5 rounded-full border text-[11px] font-semibold shrink-0 {{ $effectiveStatus->badgeClasses() }}">
                                                        {{ __($effectiveStatus->label()) }}
                                                    </span>
                                                </div>
                                            @endforeach

                                            @foreach ($pendingAskPermissions as $pendingPermission)
                                                <div wire:key="ask-pending-permission-{{ $pendingPermission->id }}">
                                                    @include('components.projects.ask.permission-card', [
                                                        'permission' => $pendingPermission,
                                                        'deviceName' => $permissionDeviceName,
                                                        'isOwner' => $this->isProjectOwner,
                                                    ])
                                                </div>
                                            @endforeach

                                            <div role="status" x-show="isPendingMessage({{ $message->id }})" class="inline-flex items-center gap-2.5 py-2 text-sm text-ink-muted">
                                                <span class="inline-flex items-center gap-1" aria-hidden="true">
                                                    <span class="size-1.5 rounded-full bg-brand animate-bounce motion-reduce:animate-none"></span>
                                                    <span class="size-1.5 rounded-full bg-brand animate-bounce [animation-delay:150ms] motion-reduce:animate-none"></span>
                                                    <span class="size-1.5 rounded-full bg-brand animate-bounce [animation-delay:300ms] motion-reduce:animate-none"></span>
                                                </span>
                                                <span>{{ __('Thinking…') }}</span>
                                            </div>
                                        @elseif ($message->status->isFailed())
                                            <flux:callout variant="danger" icon="exclamation-circle" inline>
                                                <flux:callout.text>
                                                    {{ $message->error ?: __('Something went wrong. Try again.') }}
                                                </flux:callout.text>

                                                @if ($message->id === $this->latestFailedAssistantMessageId)
                                                    <x-slot name="actions">
                                                        <flux:button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            wire:click="retryReply({{ $message->id }})"
                                                            data-test="retry-ai-reply-{{ $message->id }}"
                                                            class="bg-surface-card! max-md:min-h-11"
                                                        >
                                                            {{ __('Retry') }}
                                                        </flux:button>
                                                    </x-slot>
                                                @endif
                                            </flux:callout>

                                            @include('components.projects.ask.tools-used', ['message' => $message])
                                        @else
                                            @if (filled($message->content))
                                                <div class="markdown-content text-sm min-w-0 max-w-full overflow-hidden">
                                                    {{ \App\Support\AiReplyFormatter::toHtml($message->content) }}
                                                </div>
                                            @endif

                                            @if ($message->status->isCancelled())
                                                <div>
                                                    <span
                                                        data-test="ask-message-stopped-{{ $message->id }}"
                                                        class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border border-ghost bg-surface-low text-[11px] font-medium text-ink-muted"
                                                    >
                                                        <flux:icon.stop-circle variant="micro" class="size-3.5 text-ink-muted shrink-0" aria-hidden="true" />
                                                        {{ __('Stopped') }}
                                                    </span>
                                                </div>
                                            @endif

                                            @if ($message->status->isCompleted())
                                                @include('components.projects.ask.plan-update-feedback', ['message' => $message])
                                            @endif

                                            @include('components.projects.ask.tools-used', ['message' => $message])

                                            @if ($this->isProjectOwner && $message->hasTimings())
                                                <details
                                                    data-test="ask-message-timings"
                                                    class="group rounded-xl border border-ghost bg-surface-low/60 dark:bg-surface-low px-3.5 py-2 text-xs text-ink-muted"
                                                >
                                                    <summary class="flex items-center justify-between gap-2 cursor-pointer list-none select-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand rounded">
                                                        <span class="flex items-center gap-2 min-w-0">
                                                            <flux:icon.clock variant="micro" class="size-4 text-ink-muted shrink-0" aria-hidden="true" />
                                                            <span class="font-medium text-ink">{{ __('Details') }}</span>
                                                        </span>
                                                        <flux:icon.chevron-down variant="micro" class="size-4 text-ink-subtle shrink-0 transition-transform duration-150 group-open:rotate-180" aria-hidden="true" />
                                                    </summary>
                                                    <dl class="mt-2 pt-2 border-t border-ghost grid grid-cols-3 gap-3 text-[11px]">
                                                        @if ($message->pickup_ms !== null)
                                                            <div>
                                                                <dt class="text-ink-subtle">{{ __('Pickup') }}</dt>
                                                                <dd class="font-mono font-medium text-ink tabular-nums">{{ \App\Support\AgentModelCatalog::formatDurationMs($message->pickup_ms) }}</dd>
                                                            </div>
                                                        @endif
                                                        @if ($message->setup_ms !== null)
                                                            <div>
                                                                <dt class="text-ink-subtle">{{ __('Setup') }}</dt>
                                                                <dd class="font-mono font-medium text-ink tabular-nums">{{ \App\Support\AgentModelCatalog::formatDurationMs($message->setup_ms) }}</dd>
                                                            </div>
                                                        @endif
                                                        @if ($message->answer_ms !== null)
                                                            <div>
                                                                <dt class="text-ink-subtle">{{ __('Answer') }}</dt>
                                                                <dd class="font-mono font-medium text-ink tabular-nums">{{ \App\Support\AgentModelCatalog::formatDurationMs($message->answer_ms) }}</dd>
                                                            </div>
                                                        @endif
                                                    </dl>
                                                </details>
                                            @endif

                                            <div
                                                class="flex flex-wrap items-center justify-between gap-2 pt-1"
                                                x-data="{
                                                    copied: false,
                                                    timer: null,
                                                    async copyReply() {
                                                        clearTimeout(this.timer);
                                                        try {
                                                            await navigator.clipboard.writeText(@js($message->content));
                                                            this.copied = true;
                                                            this.timer = setTimeout(() => this.copied = false, 2000);
                                                        } catch (e) {}
                                                    }
                                                }"
                                            >
                                                @if (filled($message->model))
                                                    <span class="text-xs font-mono text-ink-muted break-all">
                                                        {{ $message->model }}
                                                    </span>
                                                @else
                                                    <span></span>
                                                @endif

                                                <div class="flex items-center gap-1">
                                                    @if (filled($message->content))
                                                        <button
                                                            type="button"
                                                            x-on:click="copyReply()"
                                                            class="inline-flex items-center gap-1.5 px-2.5 py-1 min-h-8 max-md:min-h-11 rounded-lg text-xs font-medium text-ink-muted hover:text-ink hover:bg-surface-low transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                                                        >
                                                            <flux:icon x-show="!copied" name="clipboard-document" variant="micro" class="size-3.5" aria-hidden="true" />
                                                            <flux:icon x-show="copied" x-cloak name="check" variant="micro" class="size-3.5 text-emerald-600 dark:text-emerald-400" aria-hidden="true" />
                                                            <span x-text="copied ? '{{ __('Copied') }}' : '{{ __('Copy') }}'">{{ __('Copy') }}</span>
                                                        </button>
                                                    @endif

                                                    @if ($message->id === $this->latestAssistantMessageId && ! $this->hasPendingReply)
                                                        <button
                                                            type="button"
                                                            wire:click="regenerateReply({{ $message->id }})"
                                                            data-test="regenerate-ai-reply-{{ $message->id }}"
                                                            class="inline-flex items-center gap-1.5 px-2.5 py-1 min-h-8 max-md:min-h-11 rounded-lg text-xs font-medium text-ink-muted hover:text-ink hover:bg-surface-low transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                                                        >
                                                            <flux:icon.arrow-path variant="micro" class="size-3.5" aria-hidden="true" />
                                                            <span>{{ __('Regenerate') }}</span>
                                                        </button>
                                                    @endif
                                                </div>
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            @endif
                        @endforeach
                    @endif

                    @if ($this->activeConversation !== null && $this->linkedTask !== null)
                        @include('components.projects.ask.run-brief-card', [
                            'brief' => $this->activeRunBrief,
                            'citedMessages' => $this->citedRunBriefMessages,
                        ])
                    @endif
                </div>
            </div>

            {{-- Composer / Missing Connection Footer --}}
            <footer class="px-4 sm:px-6 py-4 border-t border-ghost bg-surface-low/40 shrink-0 min-w-0">
                <div class="max-w-3xl mx-auto w-full min-w-0">
                    @if (! $this->hasAvailableSource && ! $this->hasPendingReply && $this->signedOutSources->isEmpty() && $this->activeSourceSignedOutReason === null)
                        <flux:callout
                            variant="warning"
                            icon="key"
                            inline
                            :heading="__('No AI source configured')"
                            :text="__('Add an AI provider API key or pair a computer in Settings → Integrations to start asking questions.')"
                        >
                            <x-slot name="actions">
                                <flux:button
                                    :href="route('integrations.edit')"
                                    wire:navigate
                                    size="sm"
                                    variant="outline"
                                    class="bg-surface-card! max-md:min-h-11"
                                >
                                    {{ __('Settings → Integrations') }}
                                </flux:button>
                            </x-slot>
                        </flux:callout>
                    @else
                        <form
                            wire:submit="sendMessage"
                            data-test="ask-composer"
                            x-data="{
                                charCount: {{ mb_strlen($draft) }},
                                maxChars: {{ \App\Actions\AiConversations\SendAiMessageAction::MAX_CONTENT_LENGTH }}
                            }"
                            class="flex flex-col gap-2 min-w-0"
                        >
                            <div class="rounded-xl border border-ghost bg-surface-card p-2.5 sm:p-3 flex flex-col gap-2 focus-within:border-brand-strong focus-within:ring-4 focus-within:ring-brand/15 transition-shadow">
                                <label for="ask-composer-input" class="sr-only">
                                    {{ __('Ask a question about this project') }}
                                </label>

                                <textarea
                                    id="ask-composer-input"
                                    wire:model="draft"
                                    rows="2"
                                    @input="charCount = $el.value.length"
                                    @keydown.enter="if (! $event.shiftKey && ! $event.isComposing) { $event.preventDefault(); $wire.sendMessage(); }"
                                    @disabled($this->hasPendingReply)
                                    placeholder="{{ __('Ask about this project…') }}"
                                    class="w-full resize-none bg-transparent text-sm text-ink placeholder:text-ink-subtle outline-none disabled:opacity-60"
                                ></textarea>

                                <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                                    <div class="flex items-center gap-3 text-[11px] text-ink-muted">
                                        <span class="hidden sm:inline">{{ __('Enter to send · Shift+Enter for new line') }}</span>
                                        <span
                                            class="tabular-nums"
                                            x-show="charCount >= maxChars * 0.9"
                                            :class="charCount > maxChars ? 'text-danger dark:text-red-400 font-medium' : ''"
                                            x-text="`${charCount.toLocaleString()} / ${maxChars.toLocaleString()}`"
                                        >
                                            {{ number_format(mb_strlen($draft)) }} / {{ number_format(\App\Actions\AiConversations\SendAiMessageAction::MAX_CONTENT_LENGTH) }}
                                        </span>
                                    </div>

                                    <div class="flex flex-wrap items-center justify-end gap-2 min-w-0 max-w-full">
                                        @include('components.projects.ask.source-selector', [
                                            'sourceSummary' => $this->activeSourceSummary,
                                            'selectedSource' => $this->selectedSource,
                                            'readySources' => $this->readySources,
                                            'signedOutSources' => $this->signedOutSources,
                                            'unavailableDevices' => $this->unavailableDevices,
                                            'availableConnections' => $this->availableConnections,
                                            'project' => $this->project,
                                            'hasPendingReply' => $this->hasPendingReply,
                                        ])

                                        @include('components.projects.ask.model-selector', [
                                            'modelState' => $this->activeModelState,
                                            'hasPendingReply' => $this->hasPendingReply,
                                        ])

                                        @include('components.projects.ask.effort-selector', [
                                            'effortState' => $this->activeEffortState,
                                            'hasPendingReply' => $this->hasPendingReply,
                                        ])

                                        @if ($this->hasPendingReply)
                                            <flux:button
                                                type="button"
                                                size="sm"
                                                variant="danger"
                                                icon="stop"
                                                wire:click="cancelReply"
                                                data-test="stop-ask-message"
                                                class="max-md:min-h-11 shrink-0"
                                            >
                                                {{ __('Stop') }}
                                            </flux:button>
                                        @else
                                            <flux:button
                                                type="submit"
                                                size="sm"
                                                variant="primary"
                                                icon="paper-airplane"
                                                :disabled="$this->activeSourceSignedOutReason !== null"
                                                data-test="send-ask-message"
                                                class="max-md:min-h-11 shrink-0"
                                            >
                                                {{ __('Send') }}
                                            </flux:button>
                                        @endif
                                    </div>
                                </div>
                            </div>

                            @if ($this->activeSourceSignedOutReason !== null)
                                <p data-test="ask-signed-out-note" role="status" class="text-xs text-amber-700 dark:text-amber-300 px-1">
                                    <span class="font-semibold">{{ __(\App\Enums\AgentAuthStatus::SignedOut->label()) }}:</span>
                                    {{ $this->activeSourceSignedOutReason }}
                                </p>
                            @endif

                            @if ($this->staleModelNotice !== null)
                                <p data-test="stale-model-note" role="status" class="text-xs text-ink-muted px-1">
                                    {{ $this->staleModelNotice }}
                                </p>
                            @elseif ($this->activeModelState['isStale'])
                                <p data-test="stale-model-note" role="status" class="text-xs text-ink-muted px-1">
                                    {{ __('Previously selected model is no longer available on :device — using its default.', ['device' => $this->activeDevice?->name ?? __('this computer')]) }}
                                </p>
                            @endif

                            <flux:error name="draft" />
                        </form>
                    @endif
                </div>
            </footer>
        </section>
    </div>

    {{-- Phone History Drawer --}}
    <flux:modal name="ask-history-drawer" variant="flyout" position="left" class="w-[85vw] max-w-xs p-0!">
        <div class="h-full bg-surface-card">
            @include('components.projects.ask.history-panel', [
                'conversations' => $this->conversations,
                'activeConversationId' => $this->conversationId,
                'renamingConversationId' => $this->renamingConversationId,
                'keyPrefix' => 'mobile',
            ])
        </div>
    </flux:modal>

    {{-- Delete Confirmation Modal --}}
    <flux:modal name="confirm-delete-ai-conversation" class="w-[calc(100vw-2rem)] max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete conversation?') }}</flux:heading>
                <flux:text class="mt-2">
                    {{ __('This will permanently remove this conversation and all of its messages.') }}
                </flux:text>
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button type="button" variant="ghost" class="max-md:min-h-11">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button
                    type="button"
                    variant="danger"
                    wire:click="deleteConversation"
                    data-test="confirm-delete-ai-conversation-button"
                    class="max-md:min-h-11"
                >
                    {{ __('Delete') }}
                </flux:button>
            </div>
        </div>
    </flux:modal>

    @if (
        $this->activeConversation !== null
        && $this->linkedTask !== null
        && $this->linkedTask->hasConfirmedPlan()
    )
        <livewire:projects.tasks.run-with-agent-modal
            :project="$this->project"
            :task="$this->linkedTask"
            :conversation-id="$this->activeConversation->id"
            :key="'run-with-agent-'.$this->linkedTask->id"
        />
    @endif
</div>
