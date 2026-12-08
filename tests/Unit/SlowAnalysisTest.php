<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Analysis\Candidate;
use Pekral\TestRedundancy\Analysis\FileReport;
use Pekral\TestRedundancy\Coverage\CoverageResult;
use Pekral\TestRedundancy\Slow\Cause;
use Pekral\TestRedundancy\Slow\Contention;
use Pekral\TestRedundancy\Slow\DurationSource;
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
 * @param list<list<string>> $groups
 */
function slowReport(
    string $project,
    array $seconds,
    float $threshold = 1.0,
    int $top = 20,
    array $reports = [],
    array $groups = [],
    DurationSource $source = DurationSource::Coverage,
): SlowReport {
    return new SlowAnalysis($project, $threshold, $top)->report(new CoverageResult([], [], $seconds, [], $groups), $reports, 3.5, $source);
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
    'the cause of the hook and the cause of the body, the fastest test takes a sixth of the time of the slow test' => [
        hookAndBodySource(),
        0.5,
    ],
    'the cause of the hook and the cause of the body, the fastest test takes half of the time of the slow test' => [
        hookAndBodySource(),
        1.5,
    ],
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
    $report = slowReport(slowProject([]), ['tests/SampleTest.php :: it is fast' => 0.1], groups: [['tests/SampleTest.php']]);

    expect($report->tests[0]->cause)->toBeNull()
        ->and($report->tests[0]->fix())->toBeNull()
        ->and($report->tests[0]->jsonSerialize()['confirmWith'])->toBeNull()
        ->and($report->openPoints())->toBe([]);
});

function plainTestSource(): string
{
    return "it('works', function (): void {\n    expect(1)->toBe(1);\n});\n";
}

function fileOf(SlowReport $report, string $file): SlowFile
{
    foreach ($report->files as $candidate) {
        if ($candidate->file === $file) {
            return $candidate;
        }
    }

    throw new RuntimeException('The report lists no file ' . $file);
}

it('marks a slow test with no proven cause that ran beside another process as affected by contention (#242)', function (): void {
    $project = slowProject(['ATest.php' => plainTestSource(), 'BTest.php' => plainTestSource()]);

    $report = slowReport(
        $project,
        ['tests/ATest.php :: it works' => 2.0, 'tests/BTest.php :: it works' => 3.0],
        groups: [['tests/ATest.php'], ['tests/BTest.php']],
    );
    $test = $report->tests[1];

    expect($test->file())->toBe('tests/ATest.php')
        ->and($test->cause)->toBe(Cause::Unclassified)
        ->and($test->contention)->toBe(Contention::Affected)
        ->and($test->contentionEvidence)->toBe([
            'other processes running when the test started, 0.000 s into its process: 1 of 1',
            'the run has no time of the test alone, so it cannot prove that the other processes slowed the test, or by how many seconds',
        ])
        ->and($test->fix())->toStartWith('No fix of the test body is proposed')
        ->and($test->confirmWith())->toStartWith('Run the test alone')
        ->and($test->jsonSerialize()['contention'])->toBe(['evidence' => $test->contentionEvidence, 'status' => 'affected'])
        ->and($test->jsonSerialize()['fix'])->toBe($test->fix());
});

it('keeps the cause and the fix of a slow test the source explains and gives it no contention marker (#242)', function (): void {
    $project = slowProject(['ATest.php' => "it('works', function (): void {\n    usleep(500000);\n});\n", 'BTest.php' => plainTestSource()]);

    $report = slowReport(
        $project,
        ['tests/ATest.php :: it works' => 2.0, 'tests/BTest.php :: it works' => 3.0],
        groups: [['tests/ATest.php'], ['tests/BTest.php']],
    );
    $test = $report->tests[1];

    expect($test->cause)->toBe(Cause::RealWait)
        ->and($test->contention)->toBeNull()
        ->and($test->fix())->toBe(Cause::RealWait->fix())
        ->and($test->confirmWith())->toBe(Cause::RealWait->confirmWith())
        ->and($test->jsonSerialize()['contention'])->toBeNull();
});

it('says that no other process ran when the schedule shows the slow test alone and keeps the fix of an unclassified test (#242)', function (): void {
    $project = slowProject(['ATest.php' => plainTestSource(), 'BTest.php' => plainTestSource()]);

    $report = slowReport(
        $project,
        ['tests/ATest.php :: it first' => 1.0, 'tests/ATest.php :: it works' => 4.0, 'tests/BTest.php :: it works' => 1.0],
        groups: [['tests/ATest.php'], ['tests/BTest.php']],
    );
    expect($report->tests[0]->file())->toBe('tests/ATest.php')
        ->and($report->tests[0]->contention)->toBe(Contention::Alone)
        ->and($report->tests[0]->contentionEvidence)->toBe(['no other process was running when the test started, 1.000 s into its process'])
        ->and($report->tests[0]->fix())->toBe(Cause::Unclassified->fix())
        ->and($report->tests[0]->confirmWith())->toBe(Cause::Unclassified->confirmWith());
});

it('says that it cannot prove contention when the run has no schedule and names it as an open point (#242)', function (): void {
    $project = slowProject(['ATest.php' => plainTestSource()]);

    $report = slowReport($project, ['tests/ATest.php :: it works' => 2.0]);

    expect($report->tests[0]->contention)->toBe(Contention::Unproven)
        ->and($report->tests[0]->fix())->toBe(Cause::Unclassified->fix())
        ->and($report->processes)->toBe(0)
        ->and($report->openPoints())->toContain(
            'The run has no schedule of its processes, because it ran files again after a failure. '
            . 'The report cannot prove which tests ran at the same time or which file holds the wall time.',
        );
});

it('marks the file that needs more seconds in one process than the even share of the run and proposes splitting it (#242)', function (): void {
    $report = slowReport(
        slowProject([]),
        ['tests/BigTest.php :: it a' => 4.0, 'tests/BigTest.php :: it b' => 4.0, 'tests/SmallTest.php :: it c' => 2.0],
        groups: [['tests/BigTest.php'], ['tests/SmallTest.php']],
    );
    $big = fileOf($report, 'tests/BigTest.php');
    $small = fileOf($report, 'tests/SmallTest.php');

    expect($report->processes)->toBe(2)
        ->and($big->holdsWallTime())->toBeTrue()
        ->and($big->wallTimeEvidence)->toBe([
            'the file takes 8.000 s in one process, more than the even share of 5.000 s (10.000 s of tests across 2 processes)',
            'one file runs in one process, so the wall time cannot fall below 8.000 s while the file stays whole',
        ])
        ->and($big->fix)->toBe(
            'Split the file into at least 2 files of 5.000 s or less each, by test or by dataset, so that the processes can balance. '
            . 'Keep every test and every assertion. Run slow again: the wall time must fall.',
        )
        ->and($big->jsonSerialize()['holdsWallTime'])->toBeTrue()
        ->and($big->jsonSerialize()['wallTimeEvidence'])->toBe($big->wallTimeEvidence)
        ->and($big->jsonSerialize()['fix'])->toBe($big->fix)
        ->and($small->holdsWallTime())->toBeFalse()
        ->and($small->jsonSerialize()['holdsWallTime'])->toBeFalse()
        ->and($small->jsonSerialize()['wallTimeEvidence'])->toBe([])
        ->and($small->jsonSerialize()['fix'])->toBeNull();
});

it('marks no file when the processes carry the same seconds, because splitting a file then lowers nothing (#242)', function (): void {
    $report = slowReport(
        slowProject([]),
        ['tests/ATest.php :: it a' => 5.0, 'tests/BTest.php :: it b' => 5.0],
        groups: [['tests/ATest.php'], ['tests/BTest.php']],
    );

    expect(array_map(static fn (SlowFile $file): bool => $file->holdsWallTime(), $report->files))->toBe([false, false]);
});

it('says that a file with one test case holds the wall time but cannot be split into files (#242)', function (): void {
    $report = slowReport(
        slowProject([]),
        ['tests/BigTest.php :: it a' => 8.0, 'tests/SmallTest.php :: it c' => 2.0],
        groups: [['tests/BigTest.php'], ['tests/SmallTest.php']],
    );

    expect($report->files[0]->holdsWallTime())->toBeTrue()
        ->and($report->files[0]->fix)->toBe(
            'The file has one test case, so splitting it into files does not help. Only a faster test lowers the wall time.',
        );
});

it('marks no file as holding the wall time when the run has no schedule (#242)', function (): void {
    $report = slowReport(slowProject([]), ['tests/BigTest.php :: it a' => 8.0, 'tests/SmallTest.php :: it c' => 2.0]);

    expect(array_map(static fn (SlowFile $file): bool => $file->holdsWallTime(), $report->files))->toBe([false, false]);
});

function preparedTestsSource(): string
{
    return "it('works', function (): void {\n    preparedRepository();\n    expect(1)->toBe(1);\n});\n\n"
        . "it('also works', function (): void {\n    preparedRepository();\n    expect(2)->toBe(2);\n});\n";
}

function preparedRepositoryHelper(): string
{
    return "function preparedRepository(): string\n{\n    return gitRepository();\n}\n\n"
        . "function gitRepository(): string\n{\n    \$process = new Process(['git', 'init']);\n\n    return \$process->mustRun()->getOutput();\n}\n";
}

it('names the process that a function of tests/Pest.php starts for the slow tests of a file that call it (#241)', function (): void {
    $project = slowProject(['Pest.php' => preparedRepositoryHelper(), 'FeatureTest.php' => preparedTestsSource()]);

    $report = slowReport($project, ['tests/FeatureTest.php :: it works' => 2.0, 'tests/FeatureTest.php :: it also works' => 1.5]);
    $test = slowTestOf($report, 'it works');

    expect($test->cause)->toBe(Cause::ExternalResource)
        ->and($test->alsoMatched)->toBe([])
        ->and($test->evidence)->toBe([
            'test body, line 6: preparedRepository() → gitRepository() in tests/Pest.php, line 12: new Process() starts a process',
            'the fastest test of the file takes 1.500 s, so every test of the file pays this cost',
        ])
        ->and($test->fix())->toBe(Cause::ExternalResource->fix())
        ->and(slowTestOf($report, 'it also works')->cause)->toBe(Cause::ExternalResource)
        ->and($report->openPoints())->not->toContain(
            '1 slow tests with no proven cause call a function of tests/Pest.php that the report cannot read. '
            . 'The evidence of each test names the call.',
        );
});

it(
    'keeps a slow test unclassified when the process of a function of tests/Pest.php is no cost that every test of the file pays (#241)',
    function (): void {
        $project = slowProject(['Pest.php' => preparedRepositoryHelper(), 'FeatureTest.php' => preparedTestsSource()]);
    
        $report = slowReport($project, ['tests/FeatureTest.php :: it works' => 2.0, 'tests/FeatureTest.php :: it also works' => 0.1]);
        $test = slowTestOf($report, 'it works');
    
        expect($test->cause)->toBe(Cause::Unclassified)
            ->and($test->evidence)->toBe([]);
    },
);

it('keeps a slow test unclassified when another test of the file does not reach the process of a function of tests/Pest.php (#241)', function (): void {
    $source = "it('works', function (): void {\n    gitRepository();\n    expect(1)->toBe(1);\n});\n\n"
        . "it('also works', function (): void {\n    usleep(1500000);\n    expect(2)->toBe(2);\n});\n";
    $project = slowProject([
        'Pest.php' => "function gitRepository(): void\n{\n    shell_exec('git init');\n}\n",
        'FeatureTest.php' => $source,
    ]);

    $report = slowReport($project, ['tests/FeatureTest.php :: it works' => 2.0, 'tests/FeatureTest.php :: it also works' => 1.5]);
    $test = slowTestOf($report, 'it works');

    expect($test->cause)->toBe(Cause::Unclassified)
        ->and($test->evidence)->toBe([])
        ->and(slowTestOf($report, 'it also works')->cause)->toBe(Cause::RealWait);
});

it('names a wait that a function of tests/Pest.php holds without a shared cost (#241)', function (): void {
    $project = slowProject([
        'Pest.php' => "function waitForServer(): void\n{\n    usleep(500000);\n}\n",
        'FeatureTest.php' => "it('works', function (): void {\n    waitForServer();\n});\n",
    ]);

    $test = slowTestOf(slowReport($project, ['tests/FeatureTest.php :: it works' => 2.0]), 'it works');

    expect($test->cause)->toBe(Cause::RealWait)
        ->and($test->evidence)->toBe(['test body, line 6: waitForServer() in tests/Pest.php, line 7: usleep() waits for real time']);
});

it('keeps a slow test unclassified and names the function of tests/Pest.php that the report cannot read as an open point (#241)', function (): void {
    $project = slowProject([
        'Pest.php' => "function preparedRepository(callable \$build): void\n{\n    \$build();\n}\n",
        'FeatureTest.php' => "it('works', function (): void {\n    preparedRepository(fn () => 1);\n});\n",
    ]);

    $report = slowReport($project, ['tests/FeatureTest.php :: it works' => 2.0]);
    $test = slowTestOf($report, 'it works');

    expect($test->cause)->toBe(Cause::Unclassified)
        ->and($test->fix())->toBe(Cause::Unclassified->fix())
        ->and($test->evidence)->toBe([
            'test body, line 6: preparedRepository() in tests/Pest.php, line 7: calls a function through a variable, which the report does not read',
        ])
        ->and($report->openPoints())->toContain(
            '1 slow tests with no proven cause call a function of tests/Pest.php that the report cannot read. '
            . 'The evidence of each test names the call.',
        );
});

it('does not list the call that the report cannot read as a cause beside the cause it proves (#241)', function (): void {
    $project = slowProject([
        'Pest.php' => "function preparedRepository(callable \$build): void\n{\n    shell_exec('git init');\n    \$build();\n}\n",
        'FeatureTest.php' => strtr(preparedTestsSource(), ['preparedRepository()' => 'preparedRepository(fn () => 1)']),
    ]);

    $report = slowReport($project, ['tests/FeatureTest.php :: it works' => 2.0, 'tests/FeatureTest.php :: it also works' => 1.5]);
    $test = slowTestOf($report, 'it works');

    expect($test->cause)->toBe(Cause::ExternalResource)
        ->and($test->alsoMatched)->toBe([])
        ->and($test->causeOrder)->toBeNull()
        ->and($test->evidence)->toHaveCount(2)
        ->and($report->openPoints())->not->toContain(
            '1 slow tests with no proven cause call a function of tests/Pest.php that the report cannot read. '
            . 'The evidence of each test names the call.',
        );
});

it('says in an open point that only the functions of tests/Pest.php are read from the other files of the tests (#241)', function (): void {
    $report = slowReport(slowProject([]), ['tests/FeatureTest.php :: it works' => 2.0]);

    expect($report->openPoints())->toContain(
        'The causes come from the test file and from the functions of tests/Pest.php that its tests call. '
        . 'A hook, a trait or a function in any other file, such as a base test case, is not read.',
    );
});

it('names a process that two tests reach in a function of tests/Pest.php through different paths (#241)', function (): void {
    $source = "it('works', function (): void {\n    pestProject();\n    expect(1)->toBe(1);\n});\n\n"
        . "it('also works', function (): void {\n    gitRepository();\n    expect(2)->toBe(2);\n});\n";
    $project = slowProject([
        'Pest.php' => "function gitRepository(): void\n{\n    shell_exec('git init');\n}\n\nfunction pestProject(): void\n{\n    gitRepository();\n}\n",
        'FeatureTest.php' => $source,
    ]);

    $report = slowReport($project, ['tests/FeatureTest.php :: it works' => 2.0, 'tests/FeatureTest.php :: it also works' => 1.5]);

    expect(slowTestOf($report, 'it works')->cause)->toBe(Cause::ExternalResource)
        ->and(slowTestOf($report, 'it also works')->cause)->toBe(Cause::ExternalResource);
});

it('carries the source of the durations into the report', function (DurationSource $source): void {
    $report = slowReport(slowProject([]), ['tests/ATest.php :: it a' => 0.5], source: $source);

    expect($report->durationsFrom)->toBe($source);
})->with([DurationSource::Coverage, DurationSource::Plain]);
