<?php

namespace App\Support;

readonly class RunTestEvidence
{
    private const string TEST_COMMAND_PATTERN = '/artisan test|pest|phpunit|composer test/i';

    private function __construct(
        private string $status,
        private ?string $command,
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
                $latest = ['command' => $title, 'statusKey' => $entry['statusKey'] ?? null];
            }
        }

        if ($latest === null) {
            return new self('none', null);
        }

        return new self(self::statusFor($latest['statusKey']), $latest['command']);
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
