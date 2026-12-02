<?php

namespace App\Http\Requests\Companion;

use App\Models\AiMessage;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class AppendCompanionAskChunksRequest extends FormRequest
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
            'chunks' => [
                'required',
                'array',
                'min:1',
                'max:'.AiMessage::MAX_CHUNK_BATCH_SIZE,
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }

                    $totalBytes = 0;

                    foreach ($value as $chunk) {
                        if (is_array($chunk) && is_string($chunk['text'] ?? null)) {
                            $totalBytes += strlen($chunk['text']);
                        }
                    }

                    if ($totalBytes > AiMessage::MAX_CHUNK_REQUEST_BYTES) {
                        $fail('Ask chunk batch must not exceed '.AiMessage::MAX_CHUNK_REQUEST_BYTES.' bytes.');
                    }
                },
            ],
            'chunks.*' => ['required', 'array'],
            'chunks.*.sequence' => ['required', 'integer', 'min:1'],
            'chunks.*.text' => ['present', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'chunks.required' => 'At least one chunk is required.',
            'chunks.max' => 'Too many chunks in a single batch.',
            'chunks.*.sequence.min' => 'Chunk sequence numbers must be positive integers.',
            'chunks.*.text.present' => 'Each chunk must include a text string.',
        ];
    }

    /**
     * @return list<array{sequence: int, text: string}>
     */
    public function chunksPayload(): array
    {
        /** @var list<array{sequence: int|string, text: string}> $chunks */
        $chunks = $this->validated('chunks');

        return array_map(
            static fn (array $chunk): array => [
                'sequence' => (int) $chunk['sequence'],
                'text' => $chunk['text'],
            ],
            $chunks,
        );
    }
}
