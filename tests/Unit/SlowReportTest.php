<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Console\Json;
use Pekral\TestRedundancy\Slow\Cause;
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
    static fn (Cause $cause): bool => $cause !== Cause::RedundantTest && $cause !== Cause::Unclassified,
));

it('proposes a deletion only in the fix of a redundant test whose action is delete', function (): void {
    expect(array_values(array_filter(Cause::cases(), static fn (Cause $cause): bool => str_contains($cause->fix(), 'Delete'))))
        ->toBe([Cause::RedundantTest]);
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
            'failedTests' => 2,
            'slowTests' => 1,
            'testCases' => 1,
            'testFiles' => 1,
            'testSeconds' => 2.0,
            'threshold' => 1.0,
            'wallSeconds' => 4.5,
        ])
        ->and(valueAt($json, 'files.0'))->toEqual(
            ['fastestSeconds' => 2.0, 'file' => 'tests/SampleTest.php', 'seconds' => 2.0, 'slowTests' => 1, 'testCases' => 1],
        )
        ->and(valueAt($json, 'tests.0.cause'))->toBe('real-wait')
        ->and(valueAt($json, 'tests.0.evidence'))->toBe(['test body, line 1: usleep()'])
        ->and(valueAt($json, 'tests.0.redundancy'))->toBeNull()
        ->and(valueAt($json, 'tool'))->toBe('pekral/test-redundancy')
        ->and((array) valueAt($json, 'workflow'))->not->toBe([]);
});
