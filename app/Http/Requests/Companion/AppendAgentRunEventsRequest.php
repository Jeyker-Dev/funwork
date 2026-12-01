<?php

namespace App\Http\Requests\Companion;

use App\Models\AgentRunEvent;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AppendAgentRunEventsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'events' => ['required', 'array', 'min:1', 'max:'.AgentRunEvent::MAX_BATCH_SIZE],
            'events.*' => ['required', 'array'],
            'events.*.sequence' => ['required', 'integer', 'min:1'],
            'events.*.type' => ['required', 'string', Rule::in(AgentRunEvent::ALLOWED_TYPES)],
            'events.*.payload' => [
                'required',
                'array',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }

                    $encoded = json_encode($value);

                    if ($encoded === false || strlen($encoded) > AgentRunEvent::MAX_EVENT_PAYLOAD_BYTES) {
                        $fail('Each event payload must not exceed '.AgentRunEvent::MAX_EVENT_PAYLOAD_BYTES.' bytes.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'events.required' => 'At least one event is required.',
            'events.max' => 'Too many events in a single batch.',
            'events.*.sequence.min' => 'Event sequence numbers must be positive integers.',
            'events.*.type.in' => 'Unsupported agent run event type.',
        ];
    }

    /**
     * @return list<array{sequence: int, type: string, payload: array<string, mixed>}>
     */
    public function eventsPayload(): array
    {
        /** @var list<array{sequence: int|string, type: string, payload: array<string, mixed>}> $events */
        $events = $this->validated('events');

        return array_map(
            static fn (array $event): array => [
                'sequence' => (int) $event['sequence'],
                'type' => $event['type'],
                'payload' => $event['payload'],
            ],
            $events,
        );
    }
}
