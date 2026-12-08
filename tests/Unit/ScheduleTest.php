<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Coverage\CoverageResult;
use Pekral\TestRedundancy\Slow\Contention;
use Pekral\TestRedundancy\Slow\Schedule;

/**
 * @param array<string, float> $seconds
 * @param list<list<string>> $groups
 */
function scheduleOf(array $seconds, array $groups): Schedule
{
    return Schedule::of(new CoverageResult([], [], $seconds, [], $groups));
}

function twoProcessSchedule(): Schedule
{
    return scheduleOf([
        'tests/ATest.php :: it first' => 3.0,
        'tests/ATest.php :: it second' => 1.0,
        'tests/BTest.php :: it only' => 2.0,
    ], [['tests/ATest.php'], ['tests/BTest.php']]);
}

it('counts the other processes that still run when a test starts, from the order of the tests in its process (#242)', function (): void {
    $schedule = twoProcessSchedule();

    expect($schedule->processes())->toBe(2)
        ->and($schedule->evidenceOf('tests/ATest.php :: it first')[0])->toBe(
            'other processes running when the test started, 0.000 s into its process: 1 of 1',
        )
        ->and($schedule->evidenceOf('tests/ATest.php :: it second')[0])->toBe(
            'no other process was running when the test started, 3.000 s into its process',
        )
        ->and($schedule->evidenceOf('tests/BTest.php :: it only')[0])->toBe(
            'other processes running when the test started, 0.000 s into its process: 1 of 1',
        );
});

it('proves contention only while another process runs and proves its absence in the tail of the longest process (#242)', function (): void {
    $schedule = twoProcessSchedule();

    expect($schedule->contentionOf('tests/ATest.php :: it first'))->toBe(Contention::Affected)
        ->and($schedule->contentionOf('tests/ATest.php :: it second'))->toBe(Contention::Alone)
        ->and($schedule->evidenceOf('tests/ATest.php :: it first'))->toBe([
            'other processes running when the test started, 0.000 s into its process: 1 of 1',
            'the run has no time of the test alone, so it cannot prove that the other processes slowed the test, or by how many seconds',
        ])
        ->and($schedule->evidenceOf('tests/ATest.php :: it second'))->toBe([
            'no other process was running when the test started, 3.000 s into its process',
        ]);
});

it('cannot prove contention for a test the schedule does not list or for a run without a schedule (#242)', function (
    Schedule $schedule,
): void {
    expect($schedule->contentionOf('tests/ATest.php :: it first'))->toBe(Contention::Unproven)
        ->and($schedule->evidenceOf('tests/ATest.php :: it first'))->toBe([
            'the run recorded no schedule of its processes for the test, so it cannot prove whether other tests ran at the same time',
        ]);
})->with([
    'a run without a schedule' => [fn (): Schedule => scheduleOf(['tests/ATest.php :: it first' => 3.0], [])],
    'a test of a file no process ran' => [fn (): Schedule => scheduleOf(['tests/ATest.php :: it first' => 3.0], [['tests/BTest.php']])],
]);

it('knows no process for a run without a schedule (#242)', function (): void {
    expect(scheduleOf(['tests/ATest.php :: it first' => 3.0], [])->processes())->toBe(0);
});
