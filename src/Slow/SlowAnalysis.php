<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Slow;

use Pekral\TestRedundancy\Analysis\Action;
use Pekral\TestRedundancy\Analysis\Candidate;
use Pekral\TestRedundancy\Coverage\CoverageResult;
use Pekral\TestRedundancy\Support\TestKey;

final readonly class SlowAnalysis
{

    private const float SHARED_COST_RATIO = 0.5;

    public function __construct(private string $projectRoot, private float $threshold, private int $top)
    {
    }

    /**
     * @param list<\Pekral\TestRedundancy\Analysis\FileReport> $reports
     */
    public function report(CoverageResult $run, array $reports, float $wallSeconds): SlowReport
    {
        $ranked = $run->seconds;
        arsort($ranked);
        $files = $this->files($ranked);
        $candidates = $this->candidates($reports);
        $scans = [];
        $tests = [];

        foreach (array_slice($ranked, 0, $this->limit(), preserve_keys: true) as $testKey => $seconds) {
            $measured = new SlowTest($testKey, $seconds, slow: $seconds >= $this->threshold);

            if (!$measured->slow) {
                $tests[] = $measured;

                continue;
            }

            $file = $measured->file();
            $scans[$file] ??= SourceScanner::scan($this->projectRoot . DIRECTORY_SEPARATOR . $file);
            $tests[] = $this->classified($measured, $files[$file], $candidates[$testKey] ?? null, $scans[$file]);
        }

        usort($files, static fn (SlowFile $first, SlowFile $second): int => $second->total <=> $first->total);

        return new SlowReport(
            $tests,
            array_slice($files, 0, $this->limit()),
            $this->threshold,
            $wallSeconds,
            array_sum($ranked),
            count($ranked),
            count($files),
            count(array_filter($ranked, fn (float $seconds): bool => $seconds >= $this->threshold)),
            count($run->failedTests),
            count($run->passedOnRetry),
        );
    }

    private function limit(): ?int
    {
        return $this->top > 0 ? $this->top : null;
    }

    /**
     * @param array<string, float> $secondsByTest
     * @return array<string, \Pekral\TestRedundancy\Slow\SlowFile>
     */
    private function files(array $secondsByTest): array
    {
        $secondsByFile = [];

        foreach ($secondsByTest as $testKey => $seconds) {
            $secondsByFile[TestKey::file($testKey)][] = $seconds;
        }

        $files = [];

        foreach ($secondsByFile as $file => $seconds) {
            $files[$file] = new SlowFile(
                $file,
                array_sum($seconds),
                count($seconds),
                count(array_filter($seconds, fn (float $value): bool => $value >= $this->threshold)),
                min($seconds),
            );
        }

        return $files;
    }

    /**
     * @param list<\Pekral\TestRedundancy\Analysis\FileReport> $reports
     * @return array<string, \Pekral\TestRedundancy\Analysis\Candidate>
     */
    private function candidates(array $reports): array
    {
        $candidates = [];

        foreach ($reports as $report) {
            foreach ($report->candidates as $candidate) {
                $candidates[$candidate->testKey] = $candidate;
            }
        }

        return array_filter($candidates, static fn (Candidate $candidate): bool => $candidate->action() !== Action::Keep);
    }

    /**
     * @param array<string, list<\Pekral\TestRedundancy\Slow\Finding>> $scan
     */
    private function classified(SlowTest $measured, SlowFile $file, ?Candidate $candidate, array $scan): SlowTest
    {
        $findings = $scan[TestKey::withoutDatasetRow($measured->testCase())] ?? [];

        if ($candidate instanceof Candidate) {
            $findings[] = new Finding(Cause::RedundantTest, sprintf('covered by %s', implode(', ', $candidate->coveredBy)));
        }

        $evidence = $this->evidenceByCause($findings, $measured->seconds, $file);
        $causes = array_map(Cause::from(...), array_keys($evidence));
        $cause = $causes[0] ?? Cause::Unclassified;

        return new SlowTest(
            $measured->testKey,
            $measured->seconds,
            slow: true,
            cause: $cause,
            evidence: $evidence[$cause->value] ?? [],
            alsoMatched: array_slice($causes, 1),
            redundancy: $cause === Cause::RedundantTest ? $candidate : null,
        );
    }

    /**
     * @param list<\Pekral\TestRedundancy\Slow\Finding> $findings
     * @return array<string, list<string>>
     */
    private function evidenceByCause(array $findings, float $seconds, SlowFile $file): array
    {
        $isSharedCost = $file->testCases >= 2 && $file->fastest >= self::SHARED_COST_RATIO * $seconds;
        $applicable = array_filter($findings, static fn (Finding $finding): bool => $isSharedCost || !$finding->cause->needsSharedCost());
        $evidence = [];

        foreach (Cause::cases() as $cause) {
            $own = array_values(array_map(
                static fn (Finding $finding): string => $finding->evidence,
                array_filter($applicable, static fn (Finding $finding): bool => $finding->cause === $cause),
            ));

            if ($own !== []) {
                $evidence[$cause->value] = $cause->needsSharedCost() ? [...$own, $this->sharedCostProof($file)] : $own;
            }
        }

        return $evidence;
    }

    private function sharedCostProof(SlowFile $file): string
    {
        return sprintf('the fastest test of the file takes %.3f s, so every test of the file pays this cost', $file->fastest);
    }

}
