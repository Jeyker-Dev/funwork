<?php

namespace App\Mcp\Tools;

use App\Actions\Decisions\UpdateDecisionAction;
use App\Data\Mcp\DecisionChangeData;
use App\Enums\DecisionStatus;
use App\Mcp\Support\McpPresenter;
use App\Models\Decision;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('update_decision')]
#[Description('Update an Architecture Decision Record (ADR). Applies changes only when confirmed is true after explicit user confirmation in chat.')]
class UpdateDecisionTool extends KeystoneTool
{
    protected string $authorizationMessage = 'You are not authorized to update this decision.';

    public function __construct(
        private UpdateDecisionAction $updateDecision,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'decision_id' => $schema->integer()
                ->required()
                ->description('ID of the decision to update.'),
            'title' => $schema->string()
                ->description('Optional new title (max 255 characters).'),
            'status' => $schema->string()
                ->enum(array_column(DecisionStatus::cases(), 'value'))
                ->description('Optional new status: Proposed, Accepted, Rejected, or Superseded.'),
            'context' => $schema->string()
                ->description('Optional new problem context and forces in Markdown.'),
            'decision' => $schema->string()
                ->description('Optional new chosen solution and rationale in Markdown.'),
            'consequences' => $schema->string()
                ->description('Optional new trade-offs and implications in Markdown.'),
            'decided_at' => $schema->string()
                ->description('Optional decision date in Y-m-d format.'),
            'superseded_by_id' => $schema->integer()
                ->description('ID of the superseding decision in the same project (required when status is Superseded).'),
            'confirmed' => $schema->boolean()
                ->description('Must be true only after the user explicitly confirms the change in chat.'),
        ];
    }

    protected function execute(Request $request, User $user): Response
    {
        $input = DecisionChangeData::fromRequest($request);

        $decision = Decision::with(['project', 'supersededBy'])->findOrFail($input->decisionId);

        Gate::forUser($user)->authorize('update', $decision);

        if (! $input->confirmed) {
            return Response::error('Decision update requires confirmed: true after explicit user confirmation in chat.');
        }

        $updated = ($this->updateDecision)(
            $decision,
            $user,
            $input->toDecisionData($decision, $user),
        );

        return Response::json(McpPresenter::decisionDetail($updated));
    }
}
