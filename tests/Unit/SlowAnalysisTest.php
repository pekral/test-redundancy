<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Analysis\Candidate;
use Pekral\TestRedundancy\Analysis\FileReport;
use Pekral\TestRedundancy\Coverage\CoverageResult;
use Pekral\TestRedundancy\Slow\Cause;
use Pekral\TestRedundancy\Slow\SlowAnalysis;
use Pekral\TestRedundancy\Slow\SlowFile;
use Pekral\TestRedundancy\Slow\SlowReport;
use Pekral\TestRedundancy\Slow\SlowTest;

/**
 * @param array<string, string> $files
 */
function slowProject(array $files): string
{
    $project = temporaryDirectory();
    mkdir($project . '/tests');

    foreach ($files as $name => $source) {
        file_put_contents($project . '/tests/' . $name, "<?php\n\ndeclare(strict_types = 1);\n\n" . $source);
    }

    return $project;
}

/**
 * @param array<string, float> $seconds
 * @param list<\Pekral\TestRedundancy\Analysis\FileReport> $reports
 */
function slowReport(string $project, array $seconds, float $threshold = 1.0, int $top = 20, array $reports = []): SlowReport
{
    return new SlowAnalysis($project, $threshold, $top)->report(new CoverageResult([], [], $seconds, []), $reports, 3.5);
}

function slowTestOf(SlowReport $report, string $testCase): SlowTest
{
    foreach ($report->tests as $test) {
        if ($test->testCase() === $testCase) {
            return $test;
        }
    }

    throw new RuntimeException('The report lists no test ' . $testCase);
}

it('ranks the tests and the files by seconds and marks each test from the threshold', function (): void {
    $report = slowReport(slowProject([]), [
        'tests/AFastTest.php :: it is fast' => 0.25,
        'tests/BSlowTest.php :: it is slow' => 1.5,
        'tests/BSlowTest.php :: it is exactly at the threshold' => 1.0,
        'tests/AFastTest.php :: it is also fast' => 0.5,
    ]);

    expect(array_map(static fn (SlowTest $test): string => $test->testCase(), $report->tests))
        ->toBe(['it is slow', 'it is exactly at the threshold', 'it is also fast', 'it is fast'])
        ->and(array_map(static fn (SlowTest $test): bool => $test->slow, $report->tests))->toBe([true, true, false, false])
        ->and(array_column(array_map(static fn (SlowFile $file): array => [$file->file, $file->total], $report->files), 1, 0))
        ->toBe(['tests/BSlowTest.php' => 2.5, 'tests/AFastTest.php' => 0.75])
        ->and($report->slowTests)->toBe(2)
        ->and($report->testCases)->toBe(4)
        ->and($report->testFiles)->toBe(2)
        ->and($report->testSeconds)->toBe(3.25)
        ->and($report->wallSeconds)->toBe(3.5)
        ->and($report->files[0]->slow)->toBe(2);
});

it('lists the slowest tests and files up to the top count and every one for a top of zero', function (): void {
    $seconds = ['tests/ATest.php :: it a' => 3.0, 'tests/BTest.php :: it b' => 2.0, 'tests/CTest.php :: it c' => 1.0];

    $top = slowReport(slowProject([]), $seconds, top: 2);
    $all = slowReport(slowProject([]), $seconds, top: 0);

    expect($top->tests)->toHaveCount(2)
        ->and($top->files)->toHaveCount(2)
        ->and($top->slowTests)->toBe(3)
        ->and($top->openPoints())->toContain('1 slow tests are not listed. Run with --top=0 to list every test.')
        ->and($all->tests)->toHaveCount(3)
        ->and($all->files)->toHaveCount(3);
});

it('names the cause of a slow test from its source and proposes the fix of that cause', function (string $source, Cause $cause): void {
    $project = slowProject(['SampleTest.php' => $source]);

    $test = slowTestOf(slowReport($project, ['tests/SampleTest.php :: it works' => 2.0]), 'it works');

    expect($test->cause)->toBe($cause)
        ->and($test->fix())->toBe($cause->fix())
        ->and($test->evidence)->not->toBe([])
        ->and($test->redundancy)->toBeNull();
})->with([
    'a database reset' => ["it('works', function (): void {\n    Artisan::call('migrate:fresh');\n});\n", Cause::StorageReset],
    'a DNS lookup' => ["it('works', function (): void {\n    gethostbyname('example.com');\n});\n", Cause::Network],
    'a wait' => ["it('works', function (): void {\n    usleep(500000);\n});\n", Cause::RealWait],
    'records written one by one' => [
        "it('works', function (): void {\n    foreach ([1, 2] as \$id) {\n        User::create(\$id);\n    }\n});\n",
        Cause::SingleRecordWrites,
    ],
]);

it('reports a slow test the source does not explain as unclassified and proposes no fix', function (): void {
    $project = slowProject(['SampleTest.php' => "it('works', function (): void {\n    expect(1)->toBe(1);\n});\n"]);

    $report = slowReport($project, ['tests/SampleTest.php :: it works' => 2.0, 'tests/MissingTest.php :: it is not on disk' => 1.5]);

    expect(slowTestOf($report, 'it works')->cause)->toBe(Cause::Unclassified)
        ->and(slowTestOf($report, 'it works')->evidence)->toBe([])
        ->and(slowTestOf($report, 'it works')->fix())->toBe(Cause::Unclassified->fix())
        ->and(slowTestOf($report, 'it is not on disk')->cause)->toBe(Cause::Unclassified)
        ->and($report->openPoints())->toContain('2 slow tests have no proven cause. Settle each with the step in its confirmWith.');
});

it('assigns exactly one cause, the first of the order, and lists the others as alsoMatched', function (): void {
    $source = "beforeEach(function (): void {\n    \$this->pdo = new PDO('sqlite::memory:');\n});\n\n"
        . "it('works', function (): void {\n    usleep(1000);\n    gethostbyname('example.com');\n    Artisan::call('migrate:fresh');\n});\n\n"
        . "it('is fast', function (): void {\n    expect(1)->toBe(1);\n});\n";
    $project = slowProject(['SampleTest.php' => $source]);

    $test = slowTestOf(
        slowReport($project, ['tests/SampleTest.php :: it works' => 2.0, 'tests/SampleTest.php :: it is fast' => 1.5]),
        'it works',
    );

    expect($test->cause)->toBe(Cause::StorageReset)
        ->and($test->alsoMatched)->toBe([Cause::Network, Cause::RealWait, Cause::ExternalResource])
        ->and($test->evidence)->toHaveCount(1);
});

function hookAndBodySource(): string
{
    return "beforeEach(function (): void {\n    gethostbyname('example.com');\n});\n\n"
        . "it('works', function (): void {\n    foreach ([1, 2] as \$id) {\n        User::create(\$id);\n    }\n});\n\n"
        . "it('is fast', function (): void {\n    expect(1)->toBe(1);\n});\n";
}

it('names the cause of the test body before the cause of the hook when the run shows that the test costs more than the hook (#238)', function (): void {
    $project = slowProject(['SampleTest.php' => hookAndBodySource()]);

    $test = slowTestOf(
        slowReport($project, ['tests/SampleTest.php :: it works' => 3.0, 'tests/SampleTest.php :: it is fast' => 0.5]),
        'it works',
    );

    expect($test->cause)->toBe(Cause::SingleRecordWrites)
        ->and($test->alsoMatched)->toBe([Cause::Network])
        ->and($test->evidence)->toHaveCount(1)
        ->and($test->causeOrder)->toBe(
            'The run shows that the part of this test that the other tests of the file do not pay costs at least 2.500 s, '
            . 'and that the part every test of the file pays costs at most 0.500 s, the time of the fastest test of the file. '
            . 'So the causes in the test body rank before the causes in the hook or the trait. '
            . 'Causes in the same part keep the fixed order, because the run does not time a single cause.',
        )
        ->and($test->jsonSerialize()['causeOrder'])->toBe($test->causeOrder);
});

const FIXED_ORDER_SENTENCE = 'The run does not time a single cause, so it cannot show which matching cause costs more. '
    . 'The cause is the first in the fixed order, and the other matching causes follow in that order.';

it('keeps the fixed order and says so when the run cannot show which matching cause costs more (#238)', function (
    string $source,
    float $fastest,
): void {
    $project = slowProject(['SampleTest.php' => $source]);

    $test = slowTestOf(
        slowReport($project, ['tests/SampleTest.php :: it works' => 3.0, 'tests/SampleTest.php :: it is fast' => $fastest]),
        'it works',
    );

    expect($test->cause)->toBe(Cause::Network)
        ->and($test->alsoMatched)->toBe([Cause::SingleRecordWrites])
        ->and($test->causeOrder)->toBe(FIXED_ORDER_SENTENCE);
})->with([
    'both causes are in the hook' => [
        "beforeEach(function (): void {\n    gethostbyname('example.com');\n    foreach ([1, 2] as \$id) {\n        User::create(\$id);\n    }\n});\n\n"
        . "it('works', function (): void {\n    expect(1)->toBe(1);\n});\n\nit('is fast', function (): void {\n    expect(1)->toBe(1);\n});\n",
        0.5,
    ],
    'both causes are in the test body' => [
        "it('works', function (): void {\n    gethostbyname('example.com');\n    foreach ([1, 2] as \$id) {\n        User::create(\$id);\n    }\n});\n\n"
        . "it('is fast', function (): void {\n    expect(1)->toBe(1);\n});\n",
        0.5,
    ],
    'the fastest test takes half of the time of the slow test' => [hookAndBodySource(), 1.5],
]);

it('keeps the fixed order and says so for a file with one test case (#238)', function (): void {
    $project = slowProject(['SampleTest.php' => hookAndBodySource()]);

    $test = slowTestOf(slowReport($project, ['tests/SampleTest.php :: it works' => 3.0]), 'it works');

    expect($test->cause)->toBe(Cause::Network)
        ->and($test->alsoMatched)->toBe([Cause::SingleRecordWrites])
        ->and($test->causeOrder)->toBe(FIXED_ORDER_SENTENCE);
});

it('gives a test with one matching cause or none no cause order (#238)', function (string $source): void {
    $project = slowProject(['SampleTest.php' => $source]);

    $test = slowTestOf(slowReport($project, ['tests/SampleTest.php :: it works' => 3.0, 'tests/SampleTest.php :: it is fast' => 0.5]), 'it works');

    expect($test->causeOrder)->toBeNull()
        ->and($test->jsonSerialize()['causeOrder'])->toBeNull();
})->with([
    'no cause' => ["it('works', function (): void {\n    expect(1)->toBe(1);\n});\n"],
    'one cause' => ["it('works', function (): void {\n    usleep(1000);\n});\n"],
]);

it('names a cost every test of the file pays only when the fastest test of the file takes at least half of the time', function (
    float $fastest,
    Cause $cause,
): void {
    $source = "beforeEach(function (): void {\n    \$this->calculator = new Calculator();\n});\n\n"
        . "it('works', function (): void {\n    expect(1)->toBe(1);\n});\n\nit('also works', function (): void {\n    expect(1)->toBe(1);\n});\n";
    $project = slowProject(['SampleTest.php' => $source]);

    $test = slowTestOf(
        slowReport($project, ['tests/SampleTest.php :: it works' => 2.0, 'tests/SampleTest.php :: it also works' => $fastest]),
        'it works',
    );

    expect($test->cause)->toBe($cause);
})->with([
    'the fastest test takes half of the time' => [1.0, Cause::HeavySetup],
    'the fastest test takes less than half of the time' => [0.9, Cause::Unclassified],
    'the fastest test takes more than half of the time' => [1.9, Cause::HeavySetup],
]);

it('names the shared cost with the time of the fastest test and never for a file with one test', function (): void {
    $source = "beforeEach(function (): void {\n    \$this->pdo = new PDO('sqlite::memory:');\n});\n\n"
        . "it('works', function (): void {\n    expect(1)->toBe(1);\n});\n";
    $project = slowProject(['SampleTest.php' => $source]);

    $single = slowTestOf(slowReport($project, ['tests/SampleTest.php :: it works' => 2.0]), 'it works');
    $shared = slowTestOf(
        slowReport($project, ['tests/SampleTest.php :: it works' => 2.0, 'tests/SampleTest.php :: it other' => 1.25]),
        'it works',
    );

    expect($single->cause)->toBe(Cause::Unclassified)
        ->and($shared->cause)->toBe(Cause::ExternalResource)
        ->and($shared->evidence[1])->toBe(
            'the fastest test of the file takes 1.250 s, so every test of the file pays this cost',
        );
});

it('classifies a dataset row by the test it belongs to', function (): void {
    $project = slowProject(['SampleTest.php' => "it('waits', function (int \$milliseconds): void {\n    usleep(\$milliseconds);\n})->with([1, 2]);\n"]);

    $report = slowReport($project, ['tests/SampleTest.php :: it waits › dataset "1"' => 2.0]);

    expect($report->tests[0]->cause)->toBe(Cause::RealWait);
});

it('reports the redundancy of a slow test apart from its cause and never proposes a deletion the analysis does not prove', function (): void {
    $project = slowProject(['SampleTest.php' => "it('works', function (): void {\n    expect(1)->toBe(1);\n});\n"]);
    $candidates = [
        new Candidate('tests/SampleTest.php :: it adds nothing', ['it covers'], [], [], [], assertsNothing: false),
        new Candidate(
            'tests/SampleTest.php :: it asserts a rejection',
            ['it covers'],
            ['call:assertNotFound'],
            [],
            [],
            assertsNothing: false,
            rejectionsTheCoveringTestsLack: ['call:assertNotFound'],
        ),
        new Candidate('tests/SampleTest.php :: it is another input', ['it covers'], ['call:assertOk'], [], [], assertsNothing: false),
    ];
    $report = slowReport($project, [
        'tests/SampleTest.php :: it adds nothing' => 3.0,
        'tests/SampleTest.php :: it asserts a rejection' => 2.0,
        'tests/SampleTest.php :: it is another input' => 1.0,
    ], reports: [new FileReport('tests/SampleTest.php', 4, 2, $candidates, [])]);

    $deletable = slowTestOf($report, 'it adds nothing');
    $keep = slowTestOf($report, 'it asserts a rejection');
    $review = slowTestOf($report, 'it is another input');

    expect($deletable->cause)->toBe(Cause::Unclassified)
        ->and($deletable->evidence)->toBe([])
        ->and($deletable->fix())->toBe(Cause::Unclassified->fix())
        ->and($deletable->redundancy)->toBe($candidates[0])
        ->and($deletable->redundancyRecommendation())->toStartWith('Delete the test: the redundancy analysis proves')
        ->and($keep->cause)->toBe(Cause::Unclassified)
        ->and($keep->redundancy)->toBeNull()
        ->and($keep->redundancyRecommendation())->toBeNull()
        ->and($review->cause)->toBe(Cause::Unclassified)
        ->and($review->redundancyRecommendation())->toBe(
            'Do not delete the test yet: the redundancy analysis marks it "review". Follow the steps in "redundancy".',
        )
        ->and($report->openPoints())->toContain('3 slow tests have no proven cause. Settle each with the step in its confirmWith.');
});

it('keeps the cause found in the source and reports the redundancy of the same test beside it', function (): void {
    $project = slowProject(['SampleTest.php' => "it('works', function (): void {\n    usleep(1000);\n});\n"]);
    $candidate = new Candidate('tests/SampleTest.php :: it works', ['it covers'], [], [], [], assertsNothing: false);

    $report = slowReport($project, ['tests/SampleTest.php :: it works' => 2.0], reports: [new FileReport('tests/SampleTest.php', 2, 2, [$candidate], [])]);

    expect($report->tests[0]->cause)->toBe(Cause::RealWait)
        ->and($report->tests[0]->evidence)->not->toBe([])
        ->and($report->tests[0]->fix())->toBe(Cause::RealWait->fix())
        ->and($report->tests[0]->alsoMatched)->toBe([])
        ->and($report->tests[0]->redundancy)->toBe($candidate)
        ->and($report->tests[0]->jsonSerialize()['redundancy'])->toBe([
            'action' => 'delete',
            'coveredBy' => ['it covers'],
            'recommendation' => $report->tests[0]->redundancyRecommendation(),
            'steps' => $candidate->steps(),
        ]);
});

it('lists a test below the threshold without a cause, a fix and an open point', function (): void {
    $report = slowReport(slowProject([]), ['tests/SampleTest.php :: it is fast' => 0.1]);

    expect($report->tests[0]->cause)->toBeNull()
        ->and($report->tests[0]->fix())->toBeNull()
        ->and($report->tests[0]->jsonSerialize()['confirmWith'])->toBeNull()
        ->and($report->openPoints())->toBe([]);
});
