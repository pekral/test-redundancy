<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Slow;

use Pekral\TestRedundancy\Coverage\CoverageResult;
use Pekral\TestRedundancy\Support\TestKey;

final readonly class Schedule
{

    /**
     * @param array<string, int> $processOfFile
     * @param array<string, float> $startByTest
     * @param array<int, float> $busySeconds
     */
    private function __construct(private array $processOfFile, private array $startByTest, private array $busySeconds)
    {
    }

    public static function of(CoverageResult $run): self
    {
        $processOfFile = [];

        foreach ($run->groups as $process => $files) {
            foreach ($files as $file) {
                $processOfFile[$file] = $process;
            }
        }

        $busySeconds = array_fill(0, count($run->groups), 0.0);
        $startByTest = [];

        foreach ($run->seconds as $testKey => $seconds) {
            $process = $processOfFile[TestKey::file($testKey)] ?? null;

            if ($process === null) {
                continue;
            }

            $startByTest[$testKey] = $busySeconds[$process];
            $busySeconds[$process] += $seconds;
        }

        return new self($processOfFile, $startByTest, $busySeconds);
    }

    public function processes(): int
    {
        return count($this->busySeconds);
    }

    public function contentionOf(string $testKey): Contention
    {
        return match ($this->runningWith($testKey)) {
            null => Contention::Unproven,
            0 => Contention::Alone,
            default => Contention::Affected,
        };
    }

    /**
     * @return list<string>
     */
    public function evidenceOf(string $testKey): array
    {
        $running = $this->runningWith($testKey);
        $start = (float) $this->startOf($testKey);

        return match ($running) {
            null => [
                'the run recorded no schedule of its processes for the test, '
                . 'so it cannot prove whether other tests ran at the same time',
            ],
            0 => [sprintf('no other process was running when the test started, %.3f s into its process', $start)],
            default => [
                sprintf(
                    'other processes running when the test started, %.3f s into its process: %d of %d',
                    $start,
                    $running,
                    $this->processes() - 1,
                ),
                'the run has no time of the test alone, '
                . 'so it cannot prove that the other processes slowed the test, or by how many seconds',
            ],
        };
    }

    private function startOf(string $testKey): ?float
    {
        return $this->startByTest[$testKey] ?? null;
    }

    private function runningWith(string $testKey): ?int
    {
        $start = $this->startOf($testKey);

        if ($start === null) {
            return null;
        }

        $own = $this->processOfFile[TestKey::file($testKey)];

        return count(array_filter(
            $this->busySeconds,
            static fn (float $busy, int $process): bool => $process !== $own && $busy > $start,
            ARRAY_FILTER_USE_BOTH,
        ));
    }

}
