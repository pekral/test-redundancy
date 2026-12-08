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

    private const string RANKED_ORDER = 'The run shows that the part of this test that the other tests of the file do not pay '
        . 'costs at least %.3f s, '
        . 'and that the part every test of the file pays costs at most %.3f s, the time of the fastest test of the file. '
        . 'So the causes in the test body rank before the causes in the hook or the trait. '
        . 'Causes in the same part keep the fixed order, because the run does not time a single cause.';

    private const string FIXED_ORDER = 'The run does not time a single cause, so it cannot show which matching cause costs more. '
        . 'The cause is the first in the fixed order, and the other matching causes follow in that order.';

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
        $findings = $this->applicable($scan[TestKey::withoutDatasetRow($measured->testCase())] ?? [], $measured->seconds, $file);
        $matched = $this->causesOf($findings);
        $own = $this->causesOf(array_values(array_filter($findings, static fn (Finding $finding): bool => !$finding->shared)));
        $paidByEveryTest = array_values(array_filter($matched, static fn (Cause $cause): bool => !in_array($cause, $own, strict: true)));
        $isRanked = $this->provesOwnCostHigher($measured->seconds, $file) && $own !== [] && $paidByEveryTest !== [];
        $causes = $isRanked ? [...$own, ...$paidByEveryTest] : $matched;
        $cause = $causes[0] ?? Cause::Unclassified;

        return new SlowTest(
            $measured->testKey,
            $measured->seconds,
            slow: true,
            cause: $cause,
            evidence: $this->evidenceOf($cause, $findings, $file),
            alsoMatched: array_slice($causes, 1),
            causeOrder: $this->causeOrder(count($causes), $isRanked, $measured->seconds, $file),
            redundancy: $candidate,
        );
    }

    private function causeOrder(int $matched, bool $isRanked, float $seconds, SlowFile $file): ?string
    {
        return match (true) {
            $matched < 2 => null,
            $isRanked => sprintf(self::RANKED_ORDER, $seconds - $file->fastest, $file->fastest),
            default => self::FIXED_ORDER,
        };
    }

    private function paysSharedCost(float $seconds, SlowFile $file): bool
    {
        return $file->testCases >= 2 && $file->fastest >= self::SHARED_COST_RATIO * $seconds;
    }

    private function provesOwnCostHigher(float $seconds, SlowFile $file): bool
    {
        return $file->testCases >= 2 && !$this->paysSharedCost($seconds, $file);
    }

    /**
     * @param list<\Pekral\TestRedundancy\Slow\Finding> $findings
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private function applicable(array $findings, float $seconds, SlowFile $file): array
    {
        $paysSharedCost = $this->paysSharedCost($seconds, $file);

        return array_values(array_filter(
            $findings,
            static fn (Finding $finding): bool => $paysSharedCost || !$finding->cause->needsSharedCost(),
        ));
    }

    /**
     * @param list<\Pekral\TestRedundancy\Slow\Finding> $findings
     * @return list<\Pekral\TestRedundancy\Slow\Cause>
     */
    private function causesOf(array $findings): array
    {
        return array_values(array_filter(
            Cause::cases(),
            static fn (Cause $cause): bool => array_any($findings, static fn (Finding $finding): bool => $finding->cause === $cause),
        ));
    }

    /**
     * @param list<\Pekral\TestRedundancy\Slow\Finding> $findings
     * @return list<string>
     */
    private function evidenceOf(Cause $cause, array $findings, SlowFile $file): array
    {
        $own = array_values(array_map(
            static fn (Finding $finding): string => $finding->evidence,
            array_filter($findings, static fn (Finding $finding): bool => $finding->cause === $cause),
        ));

        return $own !== [] && $cause->needsSharedCost() ? [...$own, $this->sharedCostProof($file)] : $own;
    }

    private function sharedCostProof(SlowFile $file): string
    {
        return sprintf('the fastest test of the file takes %.3f s, so every test of the file pays this cost', $file->fastest);
    }

}
