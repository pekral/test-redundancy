<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Slow;

use JsonSerializable;

final readonly class SlowFile implements JsonSerializable
{

    /**
     * @param list<string> $wallTimeEvidence
     */
    public function __construct(
        public string $file,
        public float $total,
        public int $testCases,
        public int $slow,
        public float $fastest,
        public array $wallTimeEvidence = [],
        public ?string $fix = null,
    ) {
    }

    public function holdsWallTime(): bool
    {
        return $this->wallTimeEvidence !== [];
    }

    /**
     * @return array{
     *     fastestSeconds: float,
     *     file: string,
     *     fix: string|null,
     *     holdsWallTime: bool,
     *     seconds: float,
     *     slowTests: int,
     *     testCases: int,
     *     wallTimeEvidence: list<string>,
     * }
     */
    public function jsonSerialize(): array
    {
        return [
            'fastestSeconds' => round($this->fastest, 3),
            'file' => $this->file,
            'fix' => $this->fix,
            'holdsWallTime' => $this->holdsWallTime(),
            'seconds' => round($this->total, 3),
            'slowTests' => $this->slow,
            'testCases' => $this->testCases,
            'wallTimeEvidence' => $this->wallTimeEvidence,
        ];
    }

}
