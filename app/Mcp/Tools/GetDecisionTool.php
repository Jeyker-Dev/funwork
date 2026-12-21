<?php

namespace App\Mcp\Tools;

use App\Data\Mcp\GetDecisionData;
use App\Mcp\Support\McpPresenter;
use App\Models\Decision;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_decision')]
#[IsReadOnly]
#[Description('Get the full details of a single Architecture Decision Record (ADR) by ID.')]
class GetDecisionTool extends KeystoneTool
{
    protected string $authorizationMessage = 'You are not authorized to view this decision.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'decision_id' => $schema->integer()
                ->required()
                ->description('ID of the decision.'),
        ];
    }

    protected function execute(Request $request, User $user): Response
    {
        $input = GetDecisionData::fromRequest($request);

        $decision = Decision::with(['project', 'supersededBy'])->findOrFail($input->decisionId);

        Gate::forUser($user)->authorize('view', $decision);

        return Response::json(McpPresenter::decisionDetail($decision));
    }
}
