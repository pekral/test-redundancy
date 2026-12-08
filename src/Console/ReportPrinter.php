<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Console;

use JsonSerializable;
use Pekral\TestRedundancy\Analysis\Action;
use Pekral\TestRedundancy\Analysis\AgentReport;
use Pekral\TestRedundancy\Analysis\Candidate;
use Pekral\TestRedundancy\Analysis\FileReport;
use Pekral\TestRedundancy\Slow\Cause;
use Pekral\TestRedundancy\Slow\Contention;
use Pekral\TestRedundancy\Slow\SlowFile;
use Pekral\TestRedundancy\Slow\SlowReport;
use Pekral\TestRedundancy\Slow\SlowTest;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final readonly class ReportPrinter
{

    private const string NO_NEW_VALUE_OR_CALL = 'No new value or call (same lines; check how inputs pair with results before deleting)';

    private const string TESTS = 'Tests to review';

    private const string REVIEW_RULE = 'Coverage cannot see what a test asserts. '
        . 'Delete a candidate only when a covering test asserts the same input and result.';

    private const string SKIPPED = 'Skipped: the file declares one test case and no dataset, '
        . 'so no other test case of the file can cover it.';

    private const string UNPARSED = 'unknown (the test could not be parsed)';

    private const string UNRESOLVED_DATASET_ROW = 'unknown (a dataset row could not be resolved by static analysis)';

    private const string KEEP = 'Tests to keep (they assert a rejection no covering test asserts)';

    private const string DATASET_ROWS = 'Dataset rows to review (same lines, different data — check the input class)';

    public function __construct(private SymfonyStyle $io)
    {
    }

    /**
     * @param list<\Pekral\TestRedundancy\Analysis\FileReport> $reports
     */
    public function printText(array $reports): void
    {
        foreach (AgentReport::bySeconds($reports) as $report) {
            $this->printReport($report);
        }
    }

    /**
     * @throws \JsonException
     */
    public function printJson(JsonSerializable $report, bool $pretty): void
    {
        $this->io->writeln(Json::encode($report, $pretty), OutputInterface::OUTPUT_RAW);
    }

    public function printSlowText(SlowReport $report): void
    {
        $this->io->definitionList(
            ['Durations from' => $report->durationsFrom->description()],
            ['Wall time' => sprintf('%.3f s', $report->wallSeconds)],
            ['Sum of test times' => sprintf('%.3f s', $report->testSeconds)],
            ['Processes' => $report->processes > 0 ? (string) $report->processes : 'unknown'],
            ['Test cases' => (string) $report->testCases],
            ['Slow tests' => sprintf('%d (from %s s)', $report->slowTests, $report->threshold)],
            ['Failed tests' => (string) $report->failedTests],
        );

        $this->io->section('Slowest tests');
        $this->io->listing(array_map($this->describeSlowTest(...), $report->tests));
        $this->io->section('Slowest files');
        $this->io->listing(array_map($this->describeSlowFile(...), $report->files));

        $openPoints = $report->openPoints();

        if ($openPoints === []) {
            return;
        }

        $this->io->writeln('<comment>Open points</comment>');
        $this->io->listing(array_map(OutputFormatter::escape(...), $openPoints));
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function labelled(string $label, array $values): array
    {
        return array_map(static fn (string $value): string => sprintf('    %s: %s', $label, $value), $values);
    }

    private function describeSlowFile(SlowFile $file): string
    {
        $lines = [sprintf('%.3f s  %s (%d test cases, %d slow)', $file->total, $file->file, $file->testCases, $file->slow)];

        if ($file->holdsWallTime()) {
            $lines[] = '    holds the wall time';
            $lines = [...$lines, ...$this->labelled('wall time evidence', $file->wallTimeEvidence)];
            $lines[] = '    fix: ' . $file->fix;
        }

        return OutputFormatter::escape(implode("\n", $lines));
    }

    private function describeSlowTest(SlowTest $test): string
    {
        $lines = [sprintf('%.3f s  %s :: %s%s', $test->seconds, $test->file(), $test->testCase(), $test->slow ? '  [slow]' : '')];

        if ($test->cause instanceof Cause) {
            $lines[] = '    cause: ' . $test->cause->value;

            if ($test->alsoMatched !== []) {
                $alsoMatched = array_map(static fn (Cause $cause): string => $cause->value, $test->alsoMatched);
                $lines[] = '    also matched: ' . implode(', ', $alsoMatched);
                $lines[] = '    cause order: ' . $test->causeOrder;
            }

            $lines = [...$lines, ...$this->labelled('evidence', $test->evidence)];

            if ($test->contention instanceof Contention) {
                $lines[] = '    contention: ' . $test->contention->value;
                $lines = [...$lines, ...$this->labelled('contention evidence', $test->contentionEvidence)];
            }

            $lines[] = '    fix: ' . $test->fix();
            $lines[] = '    confirm with: ' . $test->confirmWith();
        }

        if ($test->redundancy instanceof Candidate) {
            $lines[] = sprintf(
                '    redundancy: %s, covered by %s',
                $test->redundancy->action()->value,
                implode(', ', $test->redundancy->coveredBy),
            );
            $lines[] = '    redundancy recommendation: ' . $test->redundancyRecommendation();
        }

        return OutputFormatter::escape(implode("\n", $lines));
    }

    private function printReport(FileReport $report): void
    {
        $this->io->section($report->testFile);

        if ($report->skipped) {
            $this->io->text(self::SKIPPED);

            return;
        }

        $this->io->definitionList(
            ['Test cases' => (string) $report->testCases],
            ['Covered lines' => (string) $report->coveredLines],
            ['Candidates' => (string) count($report->candidates)],
            ['Tests without source lines' => (string) count($report->testsWithoutSourceLines)],
            ['Failed tests' => (string) count($report->failedTests)],
            ['Candidate seconds' => sprintf('%.3f', $report->candidateSeconds())],
        );

        $this->printFailedTests($report);

        $this->printTests('Tests that failed and passed on a retry (they depend on timing, order or shared state)', $report->passedOnRetry);
        $this->printTests('Tests without source lines (check what they test, or "source")', $report->testsWithoutSourceLines);

        if ($report->candidates === []) {
            $this->io->success('Every test case covers a line no other test case covers.');

            return;
        }

        $this->io->text(self::REVIEW_RULE);

        foreach (array_filter($this->groups($report)) as $title => $candidates) {
            $this->io->writeln(sprintf('<comment>%s</comment>', $title));
            $this->io->listing(array_map($this->describe(...), $candidates));
        }
    }

    /**
     * @param list<string> $tests
     */
    private function printTests(string $title, array $tests): void
    {
        if ($tests !== []) {
            $this->io->writeln(sprintf('<comment>%s</comment>', $title));
            $this->io->listing(array_map(OutputFormatter::escape(...), $tests));
        }
    }

    private function printFailedTests(FileReport $report): void
    {
        if ($report->failedTests === []) {
            return;
        }

        $this->io->writeln('<comment>Failed tests (left out of the analysis; fix them and run analyse again)</comment>');
        $this->io->listing(array_map(
            static fn (string $test, string $message): string => OutputFormatter::escape(
                $test . "\n    " . str_replace("\n", "\n    ", $message),
            ),
            array_keys($report->failedTests),
            $report->failedTests,
        ));
    }

    private function describe(Candidate $candidate): string
    {
        $coveringTokens = $candidate->coveringDiffersBy();

        return OutputFormatter::escape(sprintf(
            "%s\n    action: %s%s\n    covered by:\n      - %s\n    differs by: %s%s%s%s",
            $candidate->testCase(),
            $candidate->action()->value,
            $candidate->seconds === null ? '' : sprintf("\n    seconds: %.3f", $candidate->seconds),
            implode("\n      - ", $candidate->coveredBy),
            match (true) {
                $candidate->differsBy !== null => implode(', ', $candidate->differsBy),
                $candidate->hasUnresolvedDatasetRow => self::UNRESOLVED_DATASET_ROW,
                default => self::UNPARSED,
            },
            $coveringTokens === [] ? '' : "\n    covering differs by: " . implode(', ', $coveringTokens),
            $candidate->coveringOnly() === [] ? '' : "\n    covering only: " . implode(', ', $candidate->coveringOnly()),
            $candidate->unionOnlyLines === [] ? '' : "\n    union only lines: " . implode(', ', $candidate->unionOnlyLines),
        ));
    }

    /**
     * @return array<string, list<\Pekral\TestRedundancy\Analysis\Candidate>>
     */
    private function groups(FileReport $report): array
    {
        $groups = [self::NO_NEW_VALUE_OR_CALL => [], self::TESTS => [], self::DATASET_ROWS => [], self::KEEP => []];

        foreach ($report->candidatesBySeconds() as $candidate) {
            $group = match (true) {
                $candidate->action() === Action::Keep => self::KEEP,
                $candidate->addsNoValueOrCall() => self::NO_NEW_VALUE_OR_CALL,
                $candidate->isDatasetRow() => self::DATASET_ROWS,
                default => self::TESTS,
            };
            $groups[$group][] = $candidate;
        }

        return $groups;
    }

}
