<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Slow;

use JsonSerializable;

final readonly class SlowReport implements JsonSerializable
{

    private const array WORKFLOW = [
        'Goal: a lower wall time with the same tests, the same result and the same covered lines. '
        . 'Start at the top: tests are ordered by seconds, files by the sum of their seconds.',
        'A test with slow: true took at least summary.threshold seconds. Each carries one cause, the evidence for it, '
        . 'a fix and the step in confirmWith that confirms the cause. '
        . 'alsoMatched lists causes found in the same test that follow in the fixed order, and causeOrder '
        . 'says that the run does not time a single cause, so it cannot show which of them costs more.',
        'unclassified means the tool cannot prove a cause. Never guess one: settle it with the step in confirmWith.',
        'contention is set for an unclassified slow test only. affected: another process ran when the test started, per the '
        . 'schedule of the run, and the run has no time of the test alone, '
        . 'so it cannot prove that the other processes slowed the test, or by how many seconds. '
        . 'The report proposes no fix of the test body: settle it with the step in confirmWith. '
        . 'alone: no other process ran. unproven: the run recorded no schedule for the test.',
        'holdsWallTime: true marks a file that needs more seconds in one process than the even share of summary.testSeconds across '
        . 'summary.processes, so the wall time cannot fall below its seconds while the file stays whole. Split it as its fix says.',
        'redundancy is not a cause. It says that other tests cover the lines of the test, whatever its cause, '
        . 'and its recommendation says what to do about it.',
        'Never change an assertion. Never delete a test unless the action in redundancy is "delete".',
        'After a fix, run vendor/bin/test-redundancy verify and the suite: the same test count, the same result and a lower wall time.',
        'openPoints lists what this report cannot settle.',
    ];

    /**
     * @param list<\Pekral\TestRedundancy\Slow\SlowTest> $tests
     * @param list<\Pekral\TestRedundancy\Slow\SlowFile> $files
     */
    public function __construct(
        public array $tests,
        public array $files,
        public float $threshold,
        public float $wallSeconds,
        public float $testSeconds,
        public int $testCases,
        public int $testFiles,
        public int $slowTests,
        public int $failedTests,
        public int $passedOnRetry,
        public int $processes = 0,
        public DurationSource $durationsFrom = DurationSource::Coverage,
    ) {
    }

    /**
     * @return list<string>
     */
    public function openPoints(): array
    {
        $listedSlowTests = count(array_filter($this->tests, static fn (SlowTest $test): bool => $test->slow));

        return array_values(array_filter([
            $this->slowTests > $listedSlowTests
                ? sprintf('%d slow tests are not listed. Run with --top=0 to list every test.', $this->slowTests - $listedSlowTests)
                : null,
            ...$this->unclassifiedPoints(),
            $this->failedTests > 0
                ? sprintf('%d tests failed in the run, so their durations are unreliable. Fix them and run slow again.', $this->failedTests)
                : null,
            $this->passedOnRetry > 0
                ? sprintf(
                    '%d tests failed and passed on a retry. The wall time includes the retry run and their durations come from it.',
                    $this->passedOnRetry,
                )
                : null,
            $this->processes === 0 && $this->testCases > 0
                ? 'The run has no schedule of its processes, because it ran files again after a failure. '
                    . 'The report cannot prove which tests ran at the same time or which file holds the wall time.'
                : null,
            $this->slowTests > 0
                ? 'The causes come from the test file and from the functions of tests/Pest.php that its tests call. '
                    . 'A hook, a trait or a function in any other file, such as a base test case, is not read.'
                : null,
        ], static fn (?string $point): bool => $point !== null));
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'files' => $this->files,
            'openPoints' => $this->openPoints(),
            'summary' => [
                'durationsFrom' => $this->durationsFrom->value,
                'failedTests' => $this->failedTests,
                'processes' => $this->processes > 0 ? $this->processes : null,
                'slowTests' => $this->slowTests,
                'testCases' => $this->testCases,
                'testFiles' => $this->testFiles,
                'testSeconds' => round($this->testSeconds, 3),
                'threshold' => $this->threshold,
                'wallSeconds' => round($this->wallSeconds, 3),
            ],
            'tests' => $this->tests,
            'tool' => 'pekral/test-redundancy',
            'workflow' => [...self::WORKFLOW, $this->durationsFrom->workflowNote()],
        ];
    }

    /**
     * @return list<string|null>
     */
    private function unclassifiedPoints(): array
    {
        $unclassified = count(array_filter($this->tests, static fn (SlowTest $test): bool => $test->cause === Cause::Unclassified));
        $unreadHelpers = count(array_filter(
            $this->tests,
            static fn (SlowTest $test): bool => $test->cause === Cause::Unclassified && $test->evidence !== [],
        ));

        return [
            $unclassified > 0
                ? sprintf('%d slow tests have no proven cause. Settle each with the step in its confirmWith.', $unclassified)
                : null,
            $unreadHelpers > 0
                ? sprintf(
                    '%d slow tests with no proven cause call a function of tests/Pest.php that the report cannot read. '
                    . 'The evidence of each test names the call.',
                    $unreadHelpers,
                )
                : null,
        ];
    }

}
