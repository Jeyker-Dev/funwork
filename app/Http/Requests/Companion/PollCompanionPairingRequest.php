<?php

namespace App\Http\Requests\Companion;

use Illuminate\Foundation\Http\FormRequest;

class PollCompanionPairingRequest extends FormRequest
{
    private const int MAX_DEVICE_CODE_LENGTH = 256;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'device_code' => ['required', 'string', 'max:'.self::MAX_DEVICE_CODE_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'device_code.required' => 'A device code is required to poll pairing status.',
        ];
    }

    public function deviceCode(): string
    {
        return trim((string) $this->validated('device_code'));
    }
}
