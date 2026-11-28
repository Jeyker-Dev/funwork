<?php

namespace App\Http\Requests\Companion;

use App\Models\CompanionJob;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class CompleteCompanionJobRequest extends FormRequest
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
            'result' => [
                'nullable',
                'array',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }

                    $encoded = json_encode($value);

                    if ($encoded === false || strlen($encoded) > CompanionJob::MAX_RESULT_BYTES) {
                        $fail('The job result exceeds the maximum size of '.CompanionJob::MAX_RESULT_BYTES.' bytes.');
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
            'result.array' => 'The job result must be a JSON object.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function resultPayload(): array
    {
        /** @var array<string, mixed>|null $result */
        $result = $this->validated('result');

        return $result ?? [];
    }
}
