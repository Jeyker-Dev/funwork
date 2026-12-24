<?php

namespace App\Mcp\Tools;

use App\Data\Mcp\UpdateTaskTitleData;
use App\Mcp\Support\McpPresenter;
use App\Models\Task;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('update_task_title')]
#[Description('Rename an existing Keystone task.')]
class UpdateTaskTitleTool extends KeystoneTool
{
    protected string $authorizationMessage = 'You are not authorized to update this task.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'task_id' => $schema->integer()
                ->required()
                ->description('ID of the task to rename.'),
            'title' => $schema->string()
                ->required()
                ->max(255)
                ->description('New title for the task (max 255 characters).'),
        ];
    }

    protected function execute(Request $request, User $user): Response
    {
        $input = UpdateTaskTitleData::fromRequest($request);

        $task = Task::with(['project', 'area'])->findOrFail($input->taskId);

        Gate::forUser($user)->authorize('update', $task);

        $task->updateTitle($input->title);

        return Response::json(McpPresenter::taskDetail($task));
    }
}
