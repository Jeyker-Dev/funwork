<?php

use App\Actions\Companion\StartAgentRunAction;
use App\Enums\AgentAuthStatus;
use App\Enums\AgentKind;
use App\Enums\CompanionAgentCli;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\RunBriefs\RunBriefNotConfirmedException;
use App\Exceptions\RunBriefs\RunBriefTaskMismatchException;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\RunBrief;
use App\Models\Task;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $projectId;

    #[Locked]
    public int $taskId;

    #[Locked]
    public ?int $runBriefId = null;

    #[Locked]
    public ?int $conversationId = null;

    public ?int $deviceId = null;

    public string $agent = AgentKind::Antigravity->value;

    public function mount(
        Project $project,
        Task $task,
        ?int $runBriefId = null,
        ?int $conversationId = null,
    ): void {
        $this->authorize('view', $project);
        $this->authorize('view', $task);

        if ($task->project_id !== $project->id) {
            abort(404);
        }

        if ($runBriefId !== null) {
            $brief = RunBrief::query()->with('conversation')->findOrFail($runBriefId);
            $this->authorize('view', $brief->conversation);
        }

        $this->projectId = $project->id;
        $this->taskId = $task->id;
        $this->runBriefId = $runBriefId;
        $this->conversationId = $conversationId;
        $this->agent = $this->resolveInitialAgent()->value;
        $this->deviceId = $this->readyDevices->first()?->id;
    }

    public function updatedAgent(): void
    {
        unset($this->selectedAgentKind, $this->readyDevices, $this->selectedDevice, $this->isSelectedAgentSignedOut);
        $this->deviceId = $this->readyDevices->first()?->id;
    }

    #[On('task-updated')]
    public function refreshTask(): void
    {
        unset($this->task, $this->promptPreview);
    }

    #[Computed]
    public function project(): Project
    {
        return Project::query()->findOrFail($this->projectId);
    }

    #[Computed]
    public function task(): Task
    {
        return Task::query()
            ->where('project_id', $this->projectId)
            ->findOrFail($this->taskId);
    }

    #[Computed]
    public function selectedAgentKind(): AgentKind
    {
        return AgentKind::tryFrom($this->agent) ?? AgentKind::Antigravity;
    }

    /**
     * @return Collection<int, CompanionDevice>
     */
    #[Computed]
    public function readyDevices(): Collection
    {
        return $this->readyDevicesFor($this->selectedAgentKind);
    }

    #[Computed]
    public function isSelectedAgentSignedOut(): bool
    {
        return $this->selectedDevice instanceof CompanionDevice
            && $this->selectedDevice->isAgentSignedOut($this->selectedAgentKind->toCompanionAgentCli());
    }

    private function resolveInitialAgent(): AgentKind
    {
        $firstAvailable = null;

        foreach (AgentKind::cases() as $candidateAgent) {
            $devices = $this->readyDevicesFor($candidateAgent);

            if ($devices->isEmpty()) {
                continue;
            }

            $firstAvailable ??= $candidateAgent;
            $cli = $candidateAgent->toCompanionAgentCli();

            if ($devices->contains(static fn (CompanionDevice $device): bool => ! $device->isAgentSignedOut($cli))) {
                return $candidateAgent;
            }
        }

        return $firstAvailable ?? AgentKind::Antigravity;
    }

    /**
     * @return Collection<int, CompanionDevice>
     */
    private function readyDevicesFor(AgentKind $agent): Collection
    {
        return CompanionDevice::readyForProjectAndAgent(
            Auth::user(),
            $this->project,
            $agent->toCompanionAgentCli(),
        );
    }

    #[Computed]
    public function selectedDevice(): ?CompanionDevice
    {
        if ($this->deviceId === null) {
            return null;
        }

        return $this->readyDevices->firstWhere('id', $this->deviceId);
    }

    #[Computed]
    public function runBrief(): ?RunBrief
    {
        if ($this->runBriefId === null) {
            return null;
        }

        return RunBrief::query()
            ->with('conversation')
            ->find($this->runBriefId);
    }

    #[Computed]
    public function promptPreview(): string
    {
        $runBrief = $this->runBrief;

        if ($runBrief instanceof RunBrief) {
            return trim((string) $runBrief->content);
        }

        $task = $this->task;
        $title = trim($task->title);
        $description = trim((string) $task->description);

        if ($description === '') {
            return $title;
        }

        return "{$title}\n\n{$description}";
    }

    public function startRun(StartAgentRunAction $startAgentRun): void
    {
        $this->resetErrorBag();

        $project = $this->project;
        $task = $this->task;
        $this->authorize('view', $project);
        $this->authorize('view', $task);

        $runBrief = null;

        if ($this->runBriefId !== null) {
            $runBrief = RunBrief::query()->with('conversation')->find($this->runBriefId);

            if (! $runBrief instanceof RunBrief) {
                $this->addError('runBrief', __('The selected brief is no longer available.'));

                return;
            }

            $this->authorize('view', $runBrief->conversation);

            if ($this->conversationId !== null && $runBrief->ai_conversation_id !== $this->conversationId) {
                $this->addError('runBrief', __('The selected brief belongs to another conversation.'));

                return;
            }
        }

        if ($this->deviceId === null) {
            $this->addError('deviceId', __('Select a ready computer first.'));

            return;
        }

        $device = CompanionDevice::query()->find($this->deviceId);
        if (! $device instanceof CompanionDevice) {
            $this->addError('deviceId', __('The selected computer is no longer available.'));

            return;
        }

        $this->authorize('createJob', $device);

        $agentKind = AgentKind::tryFrom($this->agent);
        if (! $agentKind instanceof AgentKind) {
            $this->addError('agent', __('Unsupported agent selected.'));

            return;
        }

        try {
            $run = $startAgentRun(Auth::user(), $task, $device, $agentKind, $runBrief);
        } catch (RunBriefNotConfirmedException|RunBriefTaskMismatchException $exception) {
            $this->addError('runBrief', $exception->getMessage());

            return;
        } catch (BusinessRuleException $exception) {
            $this->addError('deviceId', $exception->getMessage());

            return;
        }

        Flux::modal('run-with-agent-'.$this->taskId)->close();

        $this->redirect(route('show.agent-run', [$project, $task, $run]), navigate: true);
    }
};
?>

@php
    $modalName = 'run-with-agent-'.$taskId;
    $linkCommand = "keystone-companion link {$this->project->id} /path/to/repo";
@endphp

<flux:modal :name="$modalName" class="w-[calc(100vw-2rem)] max-w-lg border-t-4 border-t-brand p-0 overflow-hidden">
    <form wire:submit="startRun" class="flex flex-col min-w-0">
        <div class="p-6 space-y-5 min-w-0">
            <div class="flex items-start gap-3">
                <div class="size-10 rounded-xl bg-brand-tint text-accent-content flex items-center justify-center shrink-0">
                    <flux:icon.command-line class="size-5" aria-hidden="true" />
                </div>

                <div class="min-w-0">
                    <flux:heading size="lg">{{ __('Run with agent') }}</flux:heading>
                    <flux:text class="mt-0.5 text-xs text-ink-muted">
                        {{ $this->task->title }}
                    </flux:text>
                </div>
            </div>

            <p class="text-sm text-ink-muted leading-relaxed">
                {{ __(':agent will work on this task on your computer, in its own branch. You approve every command from here.', ['agent' => $this->selectedAgentKind->label()]) }}
            </p>

            <flux:field>
                <flux:label>{{ __('Agent') }}</flux:label>
                <flux:select variant="listbox" wire:model.live="agent">
                    @foreach (\App\Enums\AgentKind::cases() as $agentOption)
                        <flux:select.option :value="$agentOption->value" wire:key="agent-option-{{ $agentOption->value }}">
                            {{ $agentOption->label() }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="agent" />
            </flux:field>

            @if ($this->readyDevices->isEmpty())
                <div
                    class="rounded-xl border border-ghost bg-surface-low/60 dark:bg-surface-low p-4 space-y-3 min-w-0"
                    x-data="{
                        copied: false,
                        timer: null,
                        async copyLinkCommand() {
                            clearTimeout(this.timer);
                            try {
                                await navigator.clipboard.writeText(@js($linkCommand));
                                this.copied = true;
                                this.timer = setTimeout(() => this.copied = false, 2000);
                            } catch (e) {}
                        }
                    }"
                >
                    <p class="text-sm font-medium text-ink">
                        {{ __('No computer is ready for this project. Link it with:') }}
                    </p>

                    <div class="rounded-lg bg-zinc-900 dark:bg-zinc-950 text-zinc-100 px-3 py-2.5 flex items-center justify-between gap-2 min-w-0">
                        <code class="font-mono text-xs overflow-x-auto whitespace-nowrap">{{ $linkCommand }}</code>

                        <button
                            type="button"
                            x-on:click="copyLinkCommand()"
                            aria-label="{{ __('Copy link command') }}"
                            class="shrink-0 inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-medium text-zinc-300 hover:text-white hover:bg-zinc-800 transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                        >
                            <flux:icon x-show="!copied" name="clipboard-document" variant="micro" class="size-3.5" aria-hidden="true" />
                            <flux:icon x-show="copied" x-cloak name="check" variant="micro" class="size-3.5 text-emerald-400" aria-hidden="true" />
                            <span x-text="copied ? '{{ __('Copied') }}' : '{{ __('Copy') }}'">{{ __('Copy') }}</span>
                        </button>
                    </div>

                    <div class="flex items-center justify-between gap-2 text-xs text-ink-muted">
                        <span>{{ __('Make sure the companion daemon is online and :agent CLI is installed.', ['agent' => $this->selectedAgentKind->label()]) }}</span>
                        <a
                            href="{{ route('integrations.edit') }}"
                            wire:navigate
                            class="shrink-0 font-medium text-accent-content hover:underline"
                        >
                            {{ __('Settings → Integrations') }}
                        </a>
                    </div>
                </div>
            @else
                <div class="space-y-4 min-w-0">
                    <flux:field>
                        <flux:label>{{ __('Computer') }}</flux:label>
                        <flux:select variant="listbox" wire:model.live="deviceId" placeholder="{{ __('Choose a computer...') }}">
                            @foreach ($this->readyDevices as $device)
                                <flux:select.option :value="$device->id" wire:key="ready-device-{{ $device->id }}">
                                    <span class="flex items-center gap-2 min-w-0">
                                        <span class="size-2 rounded-full bg-emerald-500 shrink-0" aria-hidden="true"></span>
                                        <span class="font-medium text-ink truncate">{{ $device->name }}</span>
                                    </span>
                                </flux:select.option>
                            @endforeach
                        </flux:select>

                        @if ($this->selectedDevice instanceof \App\Models\CompanionDevice)
                            @php
                                $selectedCli = $this->selectedAgentKind->toCompanionAgentCli();
                                $selectedVersion = $this->selectedDevice->detectedAgentVersion($selectedCli);
                                $selectedAuthStatus = $this->selectedDevice->agentAuthStatus($selectedCli);
                                $agentVersionLabel = $selectedVersion !== ''
                                    ? __('Project linked · :agent :version', ['agent' => $this->selectedAgentKind->label(), 'version' => $selectedVersion])
                                    : __('Project linked · :agent', ['agent' => $this->selectedAgentKind->label()]);
                            @endphp
                            <p class="text-xs text-ink-muted flex items-center gap-1.5 mt-1">
                                <span @class([
                                    'size-2 rounded-full shrink-0',
                                    'bg-amber-500' => $selectedAuthStatus === AgentAuthStatus::SignedOut,
                                    'bg-emerald-500' => $selectedAuthStatus !== AgentAuthStatus::SignedOut,
                                ]) aria-hidden="true"></span>
                                <span>
                                    {{ $agentVersionLabel }}
                                    @if ($selectedAuthStatus !== null)
                                        · {{ __($selectedAuthStatus->label()) }}
                                    @endif
                                </span>
                            </p>

                            @if ($selectedAuthStatus === AgentAuthStatus::SignedOut)
                                <div
                                    role="status"
                                    data-test="agent-signed-out-reason"
                                    class="mt-2 rounded-xl border border-amber-300/80 dark:border-amber-700/70 bg-amber-50 dark:bg-amber-950/50 px-3 py-2 text-xs text-amber-800 dark:text-amber-300"
                                >
                                    <span class="font-semibold">{{ __($selectedAuthStatus->label()) }}:</span>
                                    <span>{{ __($selectedAuthStatus->blockedReason($this->selectedAgentKind->label())) }}</span>
                                </div>
                            @endif
                        @endif

                        <flux:error name="deviceId" />
                    </flux:field>

                    <div class="space-y-1.5 min-w-0">
                        <span class="block text-xs font-semibold uppercase tracking-wider text-ink-muted">
                            {{ $this->runBrief instanceof \App\Models\RunBrief ? __('Confirmed brief') : __('Prompt instructions') }}
                        </span>
                        <div class="rounded-xl border border-ghost bg-surface-low/60 dark:bg-surface-low px-3.5 py-3 text-sm text-ink whitespace-pre-wrap break-words max-h-40 overflow-y-auto">{{ $this->promptPreview }}</div>
                    </div>

                    <div class="rounded-xl bg-brand-tint/70 dark:bg-surface-high px-3.5 py-2.5 text-xs text-ink-muted flex items-start gap-2">
                        <flux:icon.code-bracket class="size-4 text-accent-content shrink-0 mt-0.5" aria-hidden="true" />
                        <span>
                            {{ __('Branch: a new keystone/run-… branch will be created from the repository\'s current HEAD.') }}
                        </span>
                    </div>
                </div>
            @endif

            <flux:error name="runBrief" />
        </div>

        <div class="px-6 py-4 bg-surface-low/70 dark:bg-surface-low border-t border-ghost flex items-center justify-end gap-2">
            <flux:modal.close>
                <flux:button type="button" variant="ghost" class="max-md:min-h-11">
                    {{ __('Cancel') }}
                </flux:button>
            </flux:modal.close>

            <flux:button
                type="submit"
                variant="primary"
                icon="play"
                :disabled="$this->readyDevices->isEmpty() || $this->isSelectedAgentSignedOut"
                data-test="start-agent-run-button"
                class="max-md:min-h-11"
            >
                {{ __('Start run') }}
            </flux:button>
        </div>
    </form>
</flux:modal>
