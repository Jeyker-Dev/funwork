<?php

namespace App\Actions\RunBriefs;

use App\Enums\RunBriefStatus;
use App\Exceptions\RunBriefs\EmptyRunBriefException;
use App\Exceptions\RunBriefs\InvalidRunBriefCitationException;
use App\Exceptions\RunBriefs\RunBriefAlreadyConfirmedException;
use App\Models\AiMessage;
use App\Models\RunBrief;

class CompleteRunBriefDraftAction
{
    /**
     * @param  array<int, mixed>  $sources
     */
    public function __invoke(RunBrief $runBrief, string $content, array $sources = []): RunBrief
    {
        if ($runBrief->status === RunBriefStatus::Confirmed) {
            throw RunBriefAlreadyConfirmedException::forBrief($runBrief);
        }

        $trimmed = trim($content);

        if ($trimmed === '') {
            throw EmptyRunBriefException::make();
        }

        $sourceIds = $this->normalizeSourceIds($sources);
        $this->ensureMessagesBelongToConversation($runBrief, $sourceIds);

        $runBrief->update([
            'content' => $trimmed,
            'sources' => $sourceIds,
            'status' => RunBriefStatus::Draft,
            'error' => null,
        ]);

        return $runBrief->refresh();
    }

    /**
     * @param  array<int, mixed>  $sources
     * @return list<int>
     */
    private function normalizeSourceIds(array $sources): array
    {
        $normalized = [];

        foreach ($sources as $source) {
            if (! is_int($source) && ! (is_string($source) && ctype_digit($source))) {
                throw InvalidRunBriefCitationException::invalidIdentifier();
            }

            $id = (int) $source;

            if ($id <= 0) {
                throw InvalidRunBriefCitationException::invalidIdentifier();
            }

            $normalized[] = $id;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param  list<int>  $sourceIds
     */
    private function ensureMessagesBelongToConversation(RunBrief $runBrief, array $sourceIds): void
    {
        if ($sourceIds === []) {
            return;
        }

        $validIds = AiMessage::query()
            ->where('ai_conversation_id', $runBrief->ai_conversation_id)
            ->whereIn('id', $sourceIds)
            ->pluck('id')
            ->all();

        $invalidIds = array_values(array_diff($sourceIds, $validIds));

        if ($invalidIds !== []) {
            throw InvalidRunBriefCitationException::forMessageIds($invalidIds);
        }
    }
}
