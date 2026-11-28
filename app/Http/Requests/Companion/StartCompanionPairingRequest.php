<?php

namespace App\Http\Requests\Companion;

use App\Data\Companion\StartCompanionPairingData;
use Illuminate\Foundation\Http\FormRequest;

class StartCompanionPairingRequest extends FormRequest
{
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
            'name' => ['required', 'string', 'max:'.StartCompanionPairingData::MAX_NAME_LENGTH],
            'platform' => ['required', 'string', 'max:'.StartCompanionPairingData::MAX_PLATFORM_LENGTH],
            'version' => ['required', 'string', 'max:'.StartCompanionPairingData::MAX_VERSION_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'A device name is required to start pairing.',
            'platform.required' => 'A device platform is required to start pairing.',
            'version.required' => 'The companion version is required to start pairing.',
        ];
    }

    public function toDto(): StartCompanionPairingData
    {
        /** @var array{name: string, platform: string, version: string} $validated */
        $validated = $this->validated();

        return new StartCompanionPairingData(
            deviceName: trim($validated['name']),
            platform: trim($validated['platform']),
            companionVersion: trim($validated['version']),
        );
    }
}
