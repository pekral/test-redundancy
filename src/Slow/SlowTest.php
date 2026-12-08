<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Slow;

use JsonSerializable;
use Pekral\TestRedundancy\Analysis\Action;
use Pekral\TestRedundancy\Analysis\Candidate;
use Pekral\TestRedundancy\Support\TestKey;

final readonly class SlowTest implements JsonSerializable
{

    private const string DELETE_RECOMMENDATION = 'Delete the test: the redundancy analysis proves that the tests in "redundancy.coveredBy" '
        . 'run every source line it runs. Follow the steps in "redundancy".';

    private const string KEEP_RECOMMENDATION = 'Do not delete the test yet: the redundancy analysis marks it "%s". '
        . 'Follow the steps in "redundancy".';

    /**
     * @param list<string> $evidence
     * @param list<\Pekral\TestRedundancy\Slow\Cause> $alsoMatched
     * @param list<string> $contentionEvidence
     */
    public function __construct(
        public string $testKey,
        public float $seconds,
        public bool $slow,
        public ?Cause $cause = null,
        public array $evidence = [],
        public array $alsoMatched = [],
        public ?string $causeOrder = null,
        public ?Candidate $redundancy = null,
        public ?Contention $contention = null,
        public array $contentionEvidence = [],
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
        return $this->contention?->fix() ?? $this->cause?->fix();
    }

    public function confirmWith(): ?string
    {
        return $this->contention?->confirmWith() ?? $this->cause?->confirmWith();
    }

    public function redundancyRecommendation(): ?string
    {
        return match (true) {
            !$this->redundancy instanceof Candidate => null,
            $this->redundancy->action() === Action::Delete => self::DELETE_RECOMMENDATION,
            default => sprintf(self::KEEP_RECOMMENDATION, $this->redundancy->action()->value),
        };
    }

    /**
     * @return array{
     *     alsoMatched: list<string>,
     *     cause: string|null,
     *     causeOrder: string|null,
     *     confirmWith: string|null,
     *     contention: array{evidence: list<string>, status: string}|null,
     *     evidence: list<string>,
     *     file: string,
     *     fix: string|null,
     *     redundancy: array{action: string, coveredBy: list<string>, recommendation: string|null, steps: list<string>}|null,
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
            'causeOrder' => $this->causeOrder,
            'confirmWith' => $this->confirmWith(),
            'contention' => $this->contention instanceof Contention
                ? ['evidence' => $this->contentionEvidence, 'status' => $this->contention->value]
                : null,
            'evidence' => $this->evidence,
            'file' => $this->file(),
            'fix' => $this->fix(),
            'redundancy' => $this->redundancy instanceof Candidate
                ? [
                    'action' => $this->redundancy->action()->value,
                    'coveredBy' => $this->redundancy->coveredBy,
                    'recommendation' => $this->redundancyRecommendation(),
                    'steps' => $this->redundancy->steps(),
                ]
                : null,
            'seconds' => round($this->seconds, 3),
            'slow' => $this->slow,
            'test' => $this->testCase(),
        ];
    }

}
