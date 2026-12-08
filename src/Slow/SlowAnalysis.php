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

    private const string FIXED_ORDER = 'The run does not time a single cause, so it cannot show which matching cause costs more. '
        . 'The cause is the first in the fixed order, and the other matching causes follow in that order.';

    public function __construct(private string $projectRoot, private float $threshold, private int $top)
    {
    }

    /**
     * @param list<\Pekral\TestRedundancy\Analysis\FileReport> $reports
     */
    public function report(CoverageResult $run, array $reports, float $wallSeconds, DurationSource $source): SlowReport
    {
        $ranked = $run->seconds;
        arsort($ranked);
        $schedule = Schedule::of($run);
        $files = $this->files($ranked, $schedule);
        $tests = $this->tests($ranked, $files, $this->candidates($reports), $schedule);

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
            $schedule->processes(),
            $source,
        );
    }

    /**
     * @param array<string, float> $ranked
     * @param array<string, \Pekral\TestRedundancy\Slow\SlowFile> $files
     * @param array<string, \Pekral\TestRedundancy\Analysis\Candidate> $candidates
     * @return list<\Pekral\TestRedundancy\Slow\SlowTest>
     */
    private function tests(array $ranked, array $files, array $candidates, Schedule $schedule): array
    {
        $scans = [];
        $tests = [];
        $helpers = null;

        foreach (array_slice($ranked, 0, $this->limit(), preserve_keys: true) as $testKey => $seconds) {
            $measured = new SlowTest($testKey, $seconds, slow: $seconds >= $this->threshold);

            if (!$measured->slow) {
                $tests[] = $measured;

                continue;
            }

            $file = $measured->file();
            $helpers ??= SharedHelpers::in($this->projectRoot);
            $scans[$file] ??= SourceScanner::scan($this->projectRoot . DIRECTORY_SEPARATOR . $file, $helpers);
            $tests[] = $this->classified($measured, $files[$file], $candidates[$testKey] ?? null, $scans[$file], $schedule);
        }

        return $tests;
    }

    private function limit(): ?int
    {
        return $this->top > 0 ? $this->top : null;
    }

    /**
     * @param array<string, float> $secondsByTest
     * @return array<string, \Pekral\TestRedundancy\Slow\SlowFile>
     */
    private function files(array $secondsByTest, Schedule $schedule): array
    {
        $secondsByFile = [];

        foreach ($secondsByTest as $testKey => $seconds) {
            $secondsByFile[TestKey::file($testKey)][] = $seconds;
        }

        $files = [];
        $processes = $schedule->processes();
        $testSeconds = array_sum($secondsByTest);
        $evenShare = $testSeconds / max($processes, 1);

        foreach ($secondsByFile as $file => $seconds) {
            $total = array_sum($seconds);
            $holdsWallTime = $processes > 0 && $total > $evenShare;
            $files[$file] = new SlowFile(
                $file,
                $total,
                count($seconds),
                count(array_filter($seconds, fn (float $value): bool => $value >= $this->threshold)),
                min($seconds),
                $holdsWallTime ? $this->wallTimeEvidence($total, $evenShare, $testSeconds, $processes) : [],
                $holdsWallTime ? $this->splitFix($total, $evenShare, count($seconds)) : null,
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
    private function classified(SlowTest $measured, SlowFile $file, ?Candidate $candidate, array $scan, Schedule $schedule): SlowTest
    {
        $findings = $this->applicable($scan[TestKey::withoutDatasetRow($measured->testCase())] ?? [], $measured->seconds, $file, $scan);
        $causes = $this->causesOf($findings);
        $cause = $causes[0] ?? Cause::Unclassified;

        return new SlowTest(
            $measured->testKey,
            $measured->seconds,
            slow: true,
            cause: $cause,
            evidence: $this->evidenceOf($cause, $findings, $file),
            alsoMatched: array_slice($causes, 1),
            causeOrder: count($causes) > 1 ? self::FIXED_ORDER : null,
            redundancy: $candidate,
            contention: $cause === Cause::Unclassified ? $schedule->contentionOf($measured->testKey) : null,
            contentionEvidence: $cause === Cause::Unclassified ? $schedule->evidenceOf($measured->testKey) : [],
        );
    }

    /**
     * @return list<string>
     */
    private function wallTimeEvidence(float $total, float $evenShare, float $testSeconds, int $processes): array
    {
        return [
            sprintf(
                'the file takes %.3f s in one process, more than the even share of %.3f s (%.3f s of tests across %d processes)',
                $total,
                $evenShare,
                $testSeconds,
                $processes,
            ),
            sprintf('one file runs in one process, so the wall time cannot fall below %.3f s while the file stays whole', $total),
        ];
    }

    private function splitFix(float $total, float $evenShare, int $testCases): string
    {
        return $testCases >= 2
            ? sprintf(
                'Split the file into at least %d files of %.3f s or less each, by test or by dataset, so that the processes can balance. '
                . 'Keep every test and every assertion. Run slow again: the wall time must fall.',
                (int) ceil($total / $evenShare),
                $evenShare,
            )
            : 'The file has one test case, so splitting it into files does not help. Only a faster test lowers the wall time.';
    }

    private function paysSharedCost(float $seconds, SlowFile $file): bool
    {
        return $file->testCases >= 2 && $file->fastest >= self::SHARED_COST_RATIO * $seconds;
    }

    /**
     * @param list<\Pekral\TestRedundancy\Slow\Finding> $findings
     * @param array<string, list<\Pekral\TestRedundancy\Slow\Finding>> $scan
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private function applicable(array $findings, float $seconds, SlowFile $file, array $scan): array
    {
        $paysSharedCost = $this->paysSharedCost($seconds, $file);

        return array_values(array_filter(
            $findings,
            fn (Finding $finding): bool => !$finding->cause->needsSharedCost()
                || ($paysSharedCost && $this->everyTestCarries($finding, $scan)),
        ));
    }

    /**
     * @param array<string, list<\Pekral\TestRedundancy\Slow\Finding>> $scan
     */
    private function everyTestCarries(Finding $finding, array $scan): bool
    {
        $cost = $this->withoutCallSite($finding->evidence);

        return array_all($scan, fn (array $found): bool => array_any(
            $found,
            fn (Finding $other): bool => $other->cause === $finding->cause && $this->withoutCallSite($other->evidence) === $cost,
        ));
    }

    private function withoutCallSite(string $evidence): string
    {
        return preg_replace('~^[^,]+, line \d+: (?:[^,]* in tests/Pest\.php, )?~', '', $evidence) ?? $evidence;
    }

    /**
     * @param list<\Pekral\TestRedundancy\Slow\Finding> $findings
     * @return list<\Pekral\TestRedundancy\Slow\Cause>
     */
    private function causesOf(array $findings): array
    {
        return array_values(array_filter(
            Cause::cases(),
            static fn (Cause $cause): bool => $cause !== Cause::Unclassified && array_any(
                $findings,
                static fn (Finding $finding): bool => $finding->cause === $cause,
            ),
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
