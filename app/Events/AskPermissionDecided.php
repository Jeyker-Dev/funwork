<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class AskPermissionDecided implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public const string EVENT_NAME = 'ask.permission.decided';

    public function __construct(
        public int $conversationId,
        public int $messageId,
        public int $permissionId,
        public string $status,
        public string $optionId,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(AskChunksAppended::channelName($this->conversationId)),
        ];
    }

    public function broadcastAs(): string
    {
        return self::EVENT_NAME;
    }

    /**
     * @return array{conversationId: int, messageId: int, permissionId: int, status: string, optionId: string}
     */
    public function broadcastWith(): array
    {
        return [
            'conversationId' => $this->conversationId,
            'messageId' => $this->messageId,
            'permissionId' => $this->permissionId,
            'status' => $this->status,
            'optionId' => $this->optionId,
        ];
    }
}
