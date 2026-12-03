<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class AskChunksAppended implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public const string EVENT_NAME = 'ask.chunks.appended';

    public function __construct(
        public int $conversationId,
        public int $messageId,
        public int $sequence,
        public string $text,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(self::channelName($this->conversationId)),
        ];
    }

    public function broadcastAs(): string
    {
        return self::EVENT_NAME;
    }

    public static function channelName(int $conversationId): string
    {
        return 'conversation.'.$conversationId;
    }
}
