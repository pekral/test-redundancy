<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Console\Json;
use Pekral\TestRedundancy\Slow\Cause;
use Pekral\TestRedundancy\Slow\Contention;
use Pekral\TestRedundancy\Slow\DurationSource;
use Pekral\TestRedundancy\Slow\SlowFile;
use Pekral\TestRedundancy\Slow\SlowReport;
use Pekral\TestRedundancy\Slow\SlowTest;

it('proposes for every cause a fix that keeps the assertions and a step that confirms the cause', function (Cause $cause): void {
    $test = new SlowTest('tests/SampleTest.php :: it works', 2.0, slow: true, cause: $cause);

    expect($test->fix())->toBe($cause->fix())
        ->and($cause->fix())->not->toBe('')
        ->and($cause->confirmWith())->not->toBe('');
})->with(Cause::cases());

it('ends the fix of a cause that changes the code of the test with the promise to keep every assertion', function (Cause $cause): void {
    expect($cause->fix())->toEndWith('Do not change an assertion.')
        ->and($cause->fix())->not->toContain('Delete');
})->with(array_filter(
    Cause::cases(),
    static fn (Cause $cause): bool => $cause !== Cause::Unclassified,
));

it('proposes a deletion in no fix of a cause', function (): void {
    expect(array_filter(Cause::cases(), static fn (Cause $cause): bool => str_contains($cause->fix(), 'Delete')))->toBe([]);
});

it('reports the failed tests as an open point and the summary of the run', function (): void {
    $report = new SlowReport(
        [new SlowTest('tests/SampleTest.php :: it works', 2.0, slow: true, cause: Cause::RealWait, evidence: ['test body, line 1: usleep()'])],
        [new SlowFile('tests/SampleTest.php', 2.0, 1, 1, 2.0)],
        threshold: 1.0,
        wallSeconds: 4.5,
        testSeconds: 2.0,
        testCases: 1,
        testFiles: 1,
        slowTests: 1,
        failedTests: 2,
        passedOnRetry: 0,
    );

    $json = decodedJson(Json::encode($report, pretty: false));

    expect($report->openPoints())->toContain('2 tests failed in the run, so their durations are unreliable. Fix them and run slow again.')
        ->and(valueAt($json, 'summary'))->toEqual([
            'durationsFrom' => 'coverage',
            'failedTests' => 2,
            'processes' => null,
            'slowTests' => 1,
            'testCases' => 1,
            'testFiles' => 1,
            'testSeconds' => 2.0,
            'threshold' => 1.0,
            'wallSeconds' => 4.5,
        ])
        ->and(valueAt($json, 'files.0'))->toEqual([
            'fastestSeconds' => 2.0,
            'file' => 'tests/SampleTest.php',
            'fix' => null,
            'holdsWallTime' => false,
            'seconds' => 2.0,
            'slowTests' => 1,
            'testCases' => 1,
            'wallTimeEvidence' => [],
        ])
        ->and(valueAt($json, 'tests.0.contention'))->toBeNull()
        ->and(valueAt($json, 'tests.0.cause'))->toBe('real-wait')
        ->and(valueAt($json, 'tests.0.evidence'))->toBe(['test body, line 1: usleep()'])
        ->and(valueAt($json, 'tests.0.redundancy'))->toBeNull()
        ->and(valueAt($json, 'tool'))->toBe('pekral/test-redundancy')
        ->and((array) valueAt($json, 'workflow'))->not->toBe([])
        ->and(implode(' ', array_filter((array) valueAt($json, 'workflow'), is_string(...))))->toContain('cannot prove');
});

it('carries the contention marker of a test and the wall time marker of a file in the JSON report (#242)', function (): void {
    $test = new SlowTest(
        'tests/SampleTest.php :: it works',
        2.0,
        slow: true,
        cause: Cause::Unclassified,
        contention: Contention::Affected,
        contentionEvidence: ['other processes running when the test started, 0.000 s into its process: 1 of 1'],
    );
    $file = new SlowFile('tests/SampleTest.php', 8.0, 2, 1, 2.0, ['the file takes 8.000 s in one process'], 'Split the file.');
    $report = new SlowReport([$test], [$file], 1.0, 8.5, 10.0, 3, 2, 1, 0, 0, processes: 2);

    $json = decodedJson(Json::encode($report, pretty: false));

    expect(valueAt($json, 'summary.processes'))->toBe(2)
        ->and(valueAt($json, 'tests.0.contention.status'))->toBe('affected')
        ->and(valueAt($json, 'tests.0.contention.evidence'))->toBe(['other processes running when the test started, 0.000 s into its process: 1 of 1'])
        ->and(valueAt($json, 'tests.0.fix'))->toStartWith('No fix of the test body is proposed')
        ->and(valueAt($json, 'tests.0.confirmWith'))->toStartWith('Run the test alone')
        ->and(valueAt($json, 'files.0.holdsWallTime'))->toBeTrue()
        ->and(valueAt($json, 'files.0.wallTimeEvidence'))->toBe(['the file takes 8.000 s in one process'])
        ->and(valueAt($json, 'files.0.fix'))->toBe('Split the file.');
});

it('proposes no fix of the test body for contention and no cause of its own', function (): void {
    expect(Contention::Affected->fix())->toStartWith('No fix of the test body is proposed')
        ->and(Contention::Affected->fix())->not->toContain('Delete')
        ->and(Contention::Alone->fix())->toBeNull()
        ->and(Contention::Unproven->fix())->toBeNull()
        ->and(Contention::Alone->confirmWith())->toBeNull()
        ->and(Contention::Unproven->confirmWith())->toBeNull();
});

it('says in the workflow which run the durations come from', function (DurationSource $source, string $sentence, string $other): void {
    $report = new SlowReport([], [], 1.0, 4.5, 0.0, 0, 0, 0, 0, 0, durationsFrom: $source);

    $json = decodedJson(Json::encode($report, pretty: false));
    $workflow = implode(' ', array_filter((array) valueAt($json, 'workflow'), is_string(...)));

    expect(valueAt($json, 'summary.durationsFrom'))->toBe($source->value)
        ->and($workflow)->toContain($sentence)
        ->and(str_contains($workflow, $other))->toBeFalse();
})->with([
    'a run with coverage' => [DurationSource::Coverage, 'Every duration includes the overhead of the coverage driver.', 'without the coverage driver'],
    'a run without coverage' => [DurationSource::Plain, 'Every duration comes from a run without the coverage driver.', 'includes the overhead'],
]);

it('describes the run the durations come from', function (DurationSource $source, string $description): void {
    expect($source->description())->toBe($description);
})->with([
    'a run with coverage' => [DurationSource::Coverage, 'a run with the coverage driver, so every duration includes its overhead'],
    'a run without coverage' => [DurationSource::Plain, 'a run without the coverage driver'],
]);
