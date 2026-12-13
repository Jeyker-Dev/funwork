<?php

namespace App\Http\Resources\Companion;

use App\Models\AgentRun;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AgentRun
 */
class AgentRunWaitingResource extends JsonResource
{
    public static $wrap = 'run';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'waiting_since' => $this->waiting_since?->toIso8601String(),
        ];
    }
}
