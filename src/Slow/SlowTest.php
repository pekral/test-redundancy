<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Slow;

use JsonSerializable;
use Pekral\TestRedundancy\Analysis\Action;
use Pekral\TestRedundancy\Analysis\Candidate;
use Pekral\TestRedundancy\Support\TestKey;

final readonly class SlowTest implements JsonSerializable
{

    private const string DELETE_FIX = 'Delete the test: the redundancy analysis proves that the tests in "redundancy.coveredBy" '
        . 'run every source line it runs. Follow the steps in "redundancy".';

    private const string KEEP_FIX = 'Do not delete the test yet: the redundancy analysis marks it "%s". '
        . 'Follow the steps in "redundancy".';

    /**
     * @param list<string> $evidence
     * @param list<\Pekral\TestRedundancy\Slow\Cause> $alsoMatched
     */
    public function __construct(
        public string $testKey,
        public float $seconds,
        public bool $slow,
        public ?Cause $cause = null,
        public array $evidence = [],
        public array $alsoMatched = [],
        public ?Candidate $redundancy = null,
    ) {
    }

    public function testCase(): string
    {
        return TestKey::testCase($this->testKey);
    }

    public function file(): string
    {
        return TestKey::file($this->testKey);
    }

    public function fix(): ?string
    {
        return match (true) {
            !$this->cause instanceof Cause => null,
            $this->cause === Cause::RedundantTest && $this->redundancy instanceof Candidate => $this->redundancyFix($this->redundancy),
            default => $this->cause->fix(),
        };
    }

    /**
     * @return array{
     *     alsoMatched: list<string>,
     *     cause: string|null,
     *     confirmWith: string|null,
     *     evidence: list<string>,
     *     file: string,
     *     fix: string|null,
     *     redundancy: array{action: string, coveredBy: list<string>, steps: list<string>}|null,
     *     seconds: float,
     *     slow: bool,
     *     test: string,
     * }
     */
    public function jsonSerialize(): array
    {
        return [
            'alsoMatched' => array_map(static fn (Cause $cause): string => $cause->value, $this->alsoMatched),
            'cause' => $this->cause?->value,
            'confirmWith' => $this->cause?->confirmWith(),
            'evidence' => $this->evidence,
            'file' => $this->file(),
            'fix' => $this->fix(),
            'redundancy' => $this->redundancy instanceof Candidate
                ? [
                    'action' => $this->redundancy->action()->value,
                    'coveredBy' => $this->redundancy->coveredBy,
                    'steps' => $this->redundancy->steps(),
                ]
                : null,
            'seconds' => round($this->seconds, 3),
            'slow' => $this->slow,
            'test' => $this->testCase(),
        ];
    }

    private function redundancyFix(Candidate $candidate): string
    {
        return $candidate->action() === Action::Delete
            ? self::DELETE_FIX
            : sprintf(self::KEEP_FIX, $candidate->action()->value);
    }

}
