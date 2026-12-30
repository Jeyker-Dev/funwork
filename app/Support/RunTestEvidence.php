<?php

namespace App\Support;

readonly class RunTestEvidence
{
    private const string TEST_COMMAND_PATTERN = '/artisan test|pest|phpunit|composer test/i';

    private const string SUMMARY_PATTERN = '/Tests:\s+(.+?)\s+\(\d+ assertions?\)/';

    private function __construct(
        private string $status,
        private ?string $command,
        private ?string $outputText,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $timeline
     */
    public static function fromTimeline(array $timeline): self
    {
        $latest = null;

        foreach ($timeline as $entry) {
            if (($entry['type'] ?? null) !== 'tool_call' || ($entry['kind'] ?? null) !== 'execute') {
                continue;
            }

            $title = is_string($entry['title'] ?? null) ? $entry['title'] : '';

            if (preg_match(self::TEST_COMMAND_PATTERN, $title) === 1) {
                $latest = [
                    'command' => $title,
                    'statusKey' => $entry['statusKey'] ?? null,
                    'outputText' => is_string($entry['outputText'] ?? null) ? $entry['outputText'] : null,
                ];
            }
        }

        if ($latest === null) {
            return new self('none', null, null);
        }

        return new self(self::statusFor($latest['statusKey']), $latest['command'], $latest['outputText']);
    }

    public function summary(): ?string
    {
        if ($this->outputText === null || preg_match(self::SUMMARY_PATTERN, $this->outputText, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * @return 'none'|'pending'|'passed'|'failed'
     */
    public function status(): string
    {
        return $this->status;
    }

    public function command(): ?string
    {
        return $this->command;
    }

    private static function statusFor(mixed $statusKey): string
    {
        return match ($statusKey) {
            'completed' => 'passed',
            'failed' => 'failed',
            default => 'pending',
        };
    }
}
