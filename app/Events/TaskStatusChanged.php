<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TaskStatusChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public const string EVENT_NAME = 'task.status.changed';

    public function __construct(
        public int $taskId,
        public int $projectId,
        public string $status,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(self::channelName($this->projectId)),
        ];
    }

    public function broadcastAs(): string
    {
        return self::EVENT_NAME;
    }

    /**
     * @return array{taskId: int, projectId: int, status: string}
     */
    public function broadcastWith(): array
    {
        return [
            'taskId' => $this->taskId,
            'projectId' => $this->projectId,
            'status' => $this->status,
        ];
    }

    public static function channelName(int $projectId): string
    {
        return 'project.'.$projectId;
    }
}
