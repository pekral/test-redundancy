<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Slow;

use JsonSerializable;

final readonly class SlowFile implements JsonSerializable
{

    public function __construct(public string $file, public float $total, public int $testCases, public int $slow, public float $fastest)
    {
    }

    /**
     * @return array{fastestSeconds: float, file: string, seconds: float, slowTests: int, testCases: int}
     */
    public function jsonSerialize(): array
    {
        return [
            'fastestSeconds' => round($this->fastest, 3),
            'file' => $this->file,
            'seconds' => round($this->total, 3),
            'slowTests' => $this->slow,
            'testCases' => $this->testCases,
        ];
    }

}
