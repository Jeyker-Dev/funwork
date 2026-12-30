<?php

namespace App\Http\Requests\Companion;

use App\Data\Companion\ReportAgentRunPermissionData;
use App\Http\Requests\Companion\Concerns\ValidatesCompanionPermission;
use App\Models\AiMessagePermission;
use Illuminate\Foundation\Http\FormRequest;

class ReportAskPermissionRequest extends FormRequest
{
    use ValidatesCompanionPermission {
        rules as permissionRules;
        messages as permissionMessages;
        toDto as permissionDto;
    }

    private const string ABSOLUTE_PATH_PATTERN = '#^(/|[A-Za-z]:[\\\\/])#';

    private const int MAX_COMMAND_LENGTH = 2000;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...$this->permissionRules(),
            'folder' => [
                'nullable',
                'string',
                'max:'.AiMessagePermission::MAX_FOLDER_LENGTH,
                'regex:'.self::ABSOLUTE_PATH_PATTERN,
            ],
            'command' => ['nullable', 'string', 'max:'.self::MAX_COMMAND_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...$this->permissionMessages(),
            'folder.regex' => 'The folder must be an absolute path.',
        ];
    }

    public function toDto(): ReportAgentRunPermissionData
    {
        $folder = $this->validated('folder');

        $command = $this->validated('command');

        return $this->permissionDto()
            ->withFolder(is_string($folder) ? trim($folder) : null)
            ->withCommand(is_string($command) && trim($command) !== '' ? trim($command) : null);
    }
}
