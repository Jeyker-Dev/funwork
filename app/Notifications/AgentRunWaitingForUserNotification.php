<?php

namespace App\Notifications;

use App\Models\AgentRun;
use App\Models\User;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Alerts the run owner when an agent run finishes its turn and waits for a reply.
 */
class AgentRunWaitingForUserNotification extends Notification
{
    public int $runId;

    public int $taskId;

    public int $projectId;

    public string $taskTitle;

    public string $agentLabel;

    public string $runUrl;

    public function __construct(AgentRun $run)
    {
        $run->loadMissing('task:id,title');

        $this->runId = $run->id;
        $this->taskId = $run->task_id;
        $this->projectId = $run->project_id;
        $this->taskTitle = (string) ($run->task?->title ?? 'Untitled task');
        $this->agentLabel = $run->agent->label();
        $this->runUrl = route('show.agent-run', [
            'project' => $run->project_id,
            'task' => $run->task_id,
            'run' => $run->id,
        ]);
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if ($notifiable instanceof User && $notifiable->pushSubscriptions()->exists()) {
            $channels[] = WebPushChannel::class;
        }

        return $channels;
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title($this->title())
            ->body($this->summary())
            ->icon('/apple-touch-icon.png')
            ->data(['url' => $this->runUrl]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'type' => 'agent_run_waiting_for_user',
            'title' => $this->title(),
            'summary' => $this->summary(),
            'run_id' => $this->runId,
            'task_id' => $this->taskId,
            'project_id' => $this->projectId,
            'url' => $this->runUrl,
        ];
    }

    private function title(): string
    {
        return "Run waiting for you: {$this->taskTitle}";
    }

    private function summary(): string
    {
        return "{$this->agentLabel} finished its turn and is waiting for your reply.";
    }
}
