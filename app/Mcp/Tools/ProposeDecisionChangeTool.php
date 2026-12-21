<?php

namespace App\Mcp\Tools;

use App\Actions\Decisions\UpdateDecisionAction;
use App\Data\Mcp\DecisionChangeData;
use App\Enums\DecisionStatus;
use App\Mcp\Support\McpPresenter;
use App\Models\Decision;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('propose_decision_change')]
#[IsReadOnly]
#[Description('Preview a proposed change to an Architecture Decision Record (ADR) without writing to the database.')]
class ProposeDecisionChangeTool extends KeystoneTool
{
    /**
     * @var list<string>
     */
    private const array DIFF_FIELDS = [
        'title',
        'status',
        'context',
        'decision',
        'consequences',
        'decided_at',
        'superseded_by_id',
        'superseded_by',
    ];

    protected string $authorizationMessage = 'You are not authorized to update this decision.';

    public function __construct(
        private UpdateDecisionAction $updateDecision,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'decision_id' => $schema->integer()
                ->required()
                ->description('ID of the decision to preview changes for.'),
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
        ];
    }

    protected function execute(Request $request, User $user): Response
    {
        $input = DecisionChangeData::fromRequest($request);

        $decision = Decision::with(['project', 'supersededBy'])->findOrFail($input->decisionId);

        $proposed = $this->updateDecision->preview(
            $decision,
            $user,
            $input->toDecisionData($decision, $user),
        );

        $before = McpPresenter::decisionDetail($decision);
        $after = McpPresenter::decisionDetail($proposed);

        return Response::json([
            'applied' => false,
            'requires_confirmation' => true,
            'changes' => $this->diff($before, $after),
            'current' => $before,
            'proposed' => $after,
        ]);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function diff(array $before, array $after): array
    {
        $changes = [];

        foreach (self::DIFF_FIELDS as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $changes[$field] = [
                    'from' => $before[$field] ?? null,
                    'to' => $after[$field] ?? null,
                ];
            }
        }

        return $changes;
    }
}
