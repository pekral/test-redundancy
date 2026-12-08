<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Analysis\AgentReport;
use Pekral\TestRedundancy\Analysis\Candidate;
use Pekral\TestRedundancy\Analysis\FileReport;
use Pekral\TestRedundancy\Console\Application;
use Pekral\TestRedundancy\Console\ReportPrinter;
use Pekral\TestRedundancy\Slow\Cause;
use Pekral\TestRedundancy\Slow\Contention;
use Pekral\TestRedundancy\Slow\SlowFile;
use Pekral\TestRedundancy\Slow\SlowReport;
use Pekral\TestRedundancy\Slow\SlowTest;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

it('prints the JSON report for an agent by default', function (): void {
    $tester = command(fixturePath('pest'), 'analyse');

    $tester->execute(['paths' => ['tests/CalculatorTest.php']]);
    $report = decodedJson($tester->getDisplay());

    expect($tester->getStatusCode())->toBe(0)
        ->and(valueAt($report, 'summary.candidates'))->toBe(3)
        ->and(array_column((array) valueAt($report, 'files.0.candidates'), 'action'))->toContain('delete');
});

it('writes no coverage report of phpunit.xml into the project in a run with coverage (#255)', function (string $name, array $input): void {
    $project = coverageReportProject();
    $tester = command($project, $name);

    $tester->execute($input);

    expect($tester->getStatusCode())->toBe(0)
        ->and($project . '/clover-from-xml.xml')->not->toBeFile()
        ->and($project . '/html-from-xml')->not->toBeDirectory();
})->with([
    'analyse' => ['analyse', ['paths' => ['tests']]],
    'slow' => ['slow', ['paths' => ['tests'], '--threshold' => '0']],
]);

it('reports the same analysis for a project with a coverage report in phpunit.xml (#255)', function (): void {
    $withReport = command(coverageReportProject(), 'analyse');
    $withoutReport = command(pestProject(), 'analyse');

    $withReport->execute(['paths' => ['tests']]);
    $withoutReport->execute(['paths' => ['tests']]);
    $reportWith = decodedJson($withReport->getDisplay());
    $reportWithout = decodedJson($withoutReport->getDisplay());

    $actionsWith = array_column((array) valueAt($reportWith, 'files.0.candidates'), 'action');
    $actionsWithout = array_column((array) valueAt($reportWithout, 'files.0.candidates'), 'action');
    sort($actionsWith);
    sort($actionsWithout);

    expect(valueAt($reportWith, 'summary.candidates'))->toBeGreaterThan(0)
        ->and(valueAt($reportWith, 'summary.candidates'))->toBe(valueAt($reportWithout, 'summary.candidates'))
        ->and($actionsWith)->toBe($actionsWithout);
});

it('prints a text report for people', function (): void {
    $tester = command(fixturePath('pest'), 'analyse');

    $tester->execute(['paths' => ['tests'], '--format' => 'text']);

    expect($tester->getDisplay())->toContain('tests/CalculatorTest.php')
        ->toContain('Tests to review')
        ->toContain('Dataset rows to review')
        ->toContain('action: merge-into-dataset')
        ->toContain('tests/OtherCalculatorTest.php')
        ->toContain('Skipped: the file declares one test case and no dataset');
});

it('reports a failing test case in the JSON report and exits with 1', function (): void {
    $tester = command(failingTestProject(), 'analyse');

    $tester->execute(['paths' => ['tests']]);
    $report = decodedJson($tester->getDisplay());

    expect($tester->getStatusCode())->toBe(1)
        ->and(valueAt($report, 'summary.failedTests'))->toBe(1)
        ->and(valueAt($report, 'files.0.failedTests.0.test'))->toBe('it adds one and one')
        ->and(valueAt($report, 'files.0.failedTests.0.message'))->toContain('Failed asserting that 2 is identical to 3.')
        ->and(valueAt($report, 'summary.candidates'))->toBe(3);
});

it('prints a failing test case in the text report and exits with 1', function (): void {
    $tester = command(failingTestProject(), 'analyse');

    $tester->execute(['paths' => ['tests'], '--format' => 'text']);

    expect($tester->getStatusCode())->toBe(1)
        ->and($tester->getDisplay())->toContain('Failed tests (left out of the analysis')
        ->toContain('adds one and one')
        ->toContain('Failed asserting that 2 is identical to 3.');
});

it('reports a file without candidates as covering a line no other test case covers', function (): void {
    $output = new BufferedOutput();

    new ReportPrinter(new SymfonyStyle(new ArrayInput([]), $output))->printText([new FileReport('tests/FooTest.php', 2, 3, [], [])]);

    expect($output->fetch())->toContain('Every test case covers a line no other test case covers.');
});

it('prints the covering-side tokens of a review and the covering row values of a merge in the text report (#190)', function (): void {
    $output = new BufferedOutput();
    $candidates = [
        new Candidate('tests/FooTest.php :: it stores', ['it forgets'], ['value:1'], ['value:2', 'call:forget'], [], assertsNothing: false),
        new Candidate('tests/FooTest.php :: it adds', ['it subtracts'], ['value:1'], ['value:2'], [], assertsNothing: false),
    ];

    new ReportPrinter(new SymfonyStyle(new ArrayInput([]), $output))->printText([new FileReport('tests/FooTest.php', 4, 2, $candidates, [])]);

    $display = $output->fetch();

    expect($display)->toContain("it stores\n    action: review")
        ->toContain("differs by: value:1\n    covering differs by: call:forget")
        ->toContain("it adds\n    action: merge-into-dataset")
        ->toContain("differs by: value:1\n    covering differs by: value:2")
        ->and(substr_count($display, 'covering differs by'))->toBe(2);
});

it('prints the lines only the union of the covering tests reaches in the text report', function (): void {
    $output = new BufferedOutput();
    $candidate = new Candidate(
        'tests/FooTest.php :: it stores',
        ['it forgets', 'it reads'],
        [],
        [],
        ['src/Foo.php:12', 'src/Foo.php:15'],
        assertsNothing: false,
    );

    new ReportPrinter(new SymfonyStyle(new ArrayInput([]), $output))->printText([
        new FileReport('tests/FooTest.php', 3, 2, [$candidate], []),
    ]);

    $display = $output->fetch();

    expect($display)->toContain("differs by: \n    union only lines: src/Foo.php:12, src/Foo.php:15")
        ->and($display)->not->toContain('No new value or call');
});

it('prints formatter tags in a candidate verbatim and keeps the heading styled in the text report', function (): void {
    $output = new BufferedOutput(decorated: true);
    $candidate = new Candidate(
        'tests/FooTest.php :: it stores <info>a</info>',
        ['it forgets <fg=red>b</>'],
        ['value:\'<error>x</error>\''],
        ['value:\'y\''],
        [],
        assertsNothing: false,
    );

    new ReportPrinter(new SymfonyStyle(new ArrayInput([]), $output))->printText([
        new FileReport('tests/FooTest.php', 2, 2, [$candidate], []),
    ]);

    expect($output->fetch())->toContain("\e[33mTests to review\e[39m")
        ->toContain('it stores <info>a</info>')
        ->toContain('- it forgets <fg=red>b</>')
        ->toContain('differs by: value:\'<error>x</error>\'');
});

it('prints formatter tags in failed tests and tests without source lines verbatim in the text report', function (): void {
    $output = new BufferedOutput();

    new ReportPrinter(new SymfonyStyle(new ArrayInput([]), $output))->printText([
        new FileReport('tests/FooTest.php', 2, 0, [], ['it reads <comment>c</comment>'], failedTests: [
            'it adds <error>d</error>' => 'Failed asserting that \'<info>e</info>\' is identical to \'f\'.',
        ]),
    ]);

    expect($output->fetch())->toContain('it reads <comment>c</comment>')
        ->toContain('it adds <error>d</error>')
        ->toContain('Failed asserting that \'<info>e</info>\' is identical to \'f\'.');
});

it('names a skipped test file in the text report instead of reporting its coverage', function (): void {
    $output = new BufferedOutput();

    new ReportPrinter(new SymfonyStyle(new ArrayInput([]), $output))->printText([FileReport::skipped('tests/OneTest.php')]);

    $display = $output->fetch();

    expect($display)->toContain('tests/OneTest.php')
        ->toContain('Skipped: the file declares one test case and no dataset, so no other test case of the file can cover it.')
        ->and($display)->not->toContain('Covered lines')
        ->and($display)->not->toContain('Every test case covers a line no other test case covers.');
});

it('counts a skipped test file in the summary without a warning about its source lines', function (): void {
    $project = pestProject();
    $tester = command($project, 'analyse');

    $tester->execute(['paths' => ['tests']], ['capture_stderr_separately' => true]);
    $report = decodedJson($tester->getDisplay());

    expect($tester->getErrorOutput())->toBe('')
        ->and(valueAt($report, 'summary.testFiles'))->toBe(2)
        ->and(valueAt($report, 'summary.testCases'))->toBe(7)
        ->and(valueAt($report, 'summary.skippedFiles'))->toBe(1)
        ->and(valueAt($report, 'summary.candidates'))->toBe(3)
        ->and(array_column((array) valueAt($report, 'files'), 'file'))->toBe(['tests/CalculatorTest.php']);

    removeDirectory($project);
});

it('reports when no test file changed', function (): void {
    $project = gitRepository();
    mkdir($project . '/vendor/bin', recursive: true);
    touch($project . '/vendor/bin/phpunit');
    $tester = command($project, 'analyse');

    $tester->execute(['--base' => 'master'], ['capture_stderr_separately' => true]);

    expect(valueAt(decodedJson($tester->getDisplay()), 'summary.testFiles'))->toBe(0)
        ->and($tester->getErrorOutput())->toContain('No test file to analyse.');

    removeDirectory($project);
});

it('builds the map and compares across test files', function (): void {
    $project = pestProject();
    $map = command($project, 'map');
    $map->execute([]);
    file_put_contents($project . '/src/Calculator.php', file_get_contents($project . '/src/Calculator.php') . "\n");
    $across = command($project, 'analyse');

    $across->execute(['paths' => ['tests/OtherCalculatorTest.php'], '--across' => true], ['capture_stderr_separately' => true]);

    expect($map->getDisplay())->toContain('coverage run: tests')->toContain('7 test cases mapped')
        ->and($across->getErrorOutput())->toContain('1 source files changed')
        ->and(valueAt(decodedJson($across->getDisplay()), 'summary.candidates'))->toBe(1);

    removeDirectory($project);
});

it('compares across test files without a warning when the map is current', function (): void {
    $project = pestProject();
    command($project, 'map')->execute(['paths' => ['tests']]);
    $across = command($project, 'analyse');

    $across->execute(['paths' => ['tests'], '--across' => true], ['capture_stderr_separately' => true]);

    expect($across->getErrorOutput())->toBe('')
        ->and(valueAt(decodedJson($across->getDisplay()), 'summary.candidates'))->toBe(4);

    removeDirectory($project);
});

it('warns about a test file that covers no source line', function (): void {
    $project = pestProject();
    file_put_contents($project . '/test-redundancy.json', (string) json_encode([
        'source' => ['lib'],
        'runner' => dirname(__DIR__, 2) . '/vendor/bin/pest',
    ]));
    $tester = command($project, 'analyse');

    $tester->execute(['paths' => ['tests/CalculatorTest.php'], '--format' => 'text'], ['capture_stderr_separately' => true]);

    expect($tester->getErrorOutput())->toContain('tests/CalculatorTest.php covers no line')
        ->and($tester->getDisplay())->toContain('Tests without source lines')->toContain('it adds zero');

    removeDirectory($project);
});

it('runs the analyse command when the first argument is an option', function (): void {
    $application = new Application('/project');

    expect($application->withDefaultCommand(['bin', '--format=text']))->toBe(['bin', 'analyse', '--format=text'])
        ->and($application->withDefaultCommand(['bin', 'tests']))->toBe(['bin', 'analyse', 'tests'])
        ->and($application->withDefaultCommand(['bin']))->toBe(['bin', 'analyse'])
        ->and($application->withDefaultCommand([]))->toBe(['test-redundancy', 'analyse'])
        ->and($application->withDefaultCommand(['bin', 'map', 'tests']))->toBe(['bin', 'map', 'tests'])
        ->and($application->withDefaultCommand(['bin', '--help']))->toBe(['bin', '--help']);
});

it('runs the binary with an option and no path', function (): void {
    $project = pestProject();
    $binary = dirname(__DIR__, 2) . '/bin/test-redundancy';

    $text = runIn($project, [PHP_BINARY, $binary, '--format=text', 'tests/CalculatorTest.php']);
    $noPath = runIn($project, [PHP_BINARY, $binary, '--base=master']);

    expect($text)->toContain('tests/CalculatorTest.php')->toContain('Tests to review')
        ->and(valueAt(decodedJson($noPath), 'summary.testFiles'))->toBe(0);

    removeDirectory($project);
});

it('orders the candidates by seconds and prints the keep group, the seconds and coveringOnly in the text report', function (): void {
    $output = new BufferedOutput();
    $candidates = [
        new Candidate('tests/FooTest.php :: it is fast', ['it covers'], [], ['call:assertOk'], ['src/Foo.php:3'], assertsNothing: false, seconds: 0.1),
        new Candidate('tests/FooTest.php :: it is slow', ['it covers'], [], ['call:assertOk'], ['src/Foo.php:3'], assertsNothing: false, seconds: 2.5),
        new Candidate('tests/FooTest.php :: it is unmeasured', ['it covers'], [], [], ['src/Foo.php:3'], assertsNothing: false),
        new Candidate(
            'tests/FooTest.php :: it is not found',
            ['it covers'],
            ['call:assertNotFound'],
            [],
            [],
            assertsNothing: false,
            rejectionsTheCoveringTestsLack: ['call:assertNotFound'],
        ),
    ];

    new ReportPrinter(new SymfonyStyle(new ArrayInput([]), $output))->printText([
        new FileReport('tests/BarTest.php', 2, 2, [], [], passedOnRetry: ['it flakes']),
        new FileReport('tests/FooTest.php', 5, 2, $candidates, []),
    ]);

    $display = $output->fetch();

    expect(strpos($display, 'tests/FooTest.php'))->toBeLessThan((int) strpos($display, 'tests/BarTest.php'))
        ->and(strpos($display, 'it is slow'))->toBeLessThan((int) strpos($display, 'it is fast'))
        ->and(strpos($display, 'it is fast'))->toBeLessThan((int) strpos($display, 'it is unmeasured'))
        ->and($display)->toContain("action: review\n    seconds: 2.500")
        ->toContain('covering only: call:assertOk')
        ->toMatch('/Candidate seconds +2\.600/')
        ->toContain('Tests to keep (they assert a rejection no covering test asserts)')
        ->toContain('action: keep')
        ->toContain('Tests that failed and passed on a retry')
        ->toContain('it flakes');
});

it('prints the JSON report verbatim when a value holds a backslash before a tag or a formatter tag (#198)', function (): void {
    $output = new BufferedOutput(decorated: true);
    $candidate = new Candidate('tests/FooTest.php :: it maps App\\Models\\<x> <info>y</info>', ['it covers'], ['value:1'], [], [], assertsNothing: false);

    new ReportPrinter(new SymfonyStyle(new ArrayInput([]), $output))->printJson(
        new AgentReport([new FileReport('tests/FooTest.php', 2, 1, [$candidate], [])], 0, staleMap: null),
        pretty: false,
    );

    expect(valueAt(decodedJson($output->fetch()), 'files.0.candidates.0.test'))->toBe('it maps App\\Models\\<x> <info>y</info>');
});

it('names why differsBy is unknown in the text report the way the first step does (#188)', function (bool $hasUnresolvedDatasetRow, string $reason): void {
    $output = new BufferedOutput();
    $candidate = new Candidate(
        'tests/FooTest.php :: it stores › one',
        ['it stores › two'],
        differsBy: null,
        coveringDifference: null,
        unionOnlyLines: [],
        assertsNothing: false,
        hasUnresolvedDatasetRow: $hasUnresolvedDatasetRow,
    );

    new ReportPrinter(new SymfonyStyle(new ArrayInput([]), $output))->printText([new FileReport('tests/FooTest.php', 2, 1, [$candidate], [])]);

    expect($output->fetch())->toContain('differs by: ' . $reason);
})->with([
    'unparsed test' => [false, 'unknown (the test could not be parsed)'],
    'unresolved dataset row' => [true, 'unknown (a dataset row could not be resolved by static analysis)'],
]);

it('prints the other matching causes and the cause order of a slow test in the text report (#238)', function (): void {
    $output = new BufferedOutput();
    $test = new SlowTest(
        'tests/FooTest.php :: it works',
        3.0,
        slow: true,
        cause: Cause::SingleRecordWrites,
        evidence: ['test body, line 8: a record write runs once for each pass of a loop'],
        alsoMatched: [Cause::Network, Cause::RealWait],
        causeOrder: 'The run does not time a single cause.',
    );
    $report = new SlowReport([$test], [], 1.0, 3.5, 3.0, 1, 1, 1, 0, 0);

    new ReportPrinter(new SymfonyStyle(new ArrayInput([]), $output))->printSlowText($report);

    expect($output->fetch())->toContain('cause: single-record-writes')
        ->toContain('also matched: network, real-wait')
        ->toContain('cause order: The run does not time a single cause.');
});

it('prints no also matched line and no cause order for a slow test with one cause in the text report (#238)', function (): void {
    $output = new BufferedOutput();
    $test = new SlowTest('tests/FooTest.php :: it works', 3.0, slow: true, cause: Cause::RealWait, evidence: ['test body, line 8: usleep()']);
    $report = new SlowReport([$test], [], 1.0, 3.5, 3.0, 1, 1, 1, 0, 0);

    new ReportPrinter(new SymfonyStyle(new ArrayInput([]), $output))->printSlowText($report);

    $text = $output->fetch();

    expect($text)->toContain('cause: real-wait')
        ->and($text)->not->toContain('also matched')
        ->and($text)->not->toContain('cause order');
});

it('prints the contention marker of a slow test and the wall time marker of a file in the text report (#242)', function (): void {
    $output = new BufferedOutput();
    $test = new SlowTest(
        'tests/FooTest.php :: it works',
        3.0,
        slow: true,
        cause: Cause::Unclassified,
        contention: Contention::Affected,
        contentionEvidence: ['other processes running when the test started, 0.000 s into its process: 1 of 1'],
    );
    $file = new SlowFile('tests/FooTest.php', 8.0, 2, 1, 2.0, ['the file takes 8.000 s in one process'], 'Split the file.');
    $report = new SlowReport([$test], [$file], 1.0, 8.5, 10.0, 3, 2, 1, 0, 0, processes: 2);

    new ReportPrinter(new SymfonyStyle(new ArrayInput([]), $output))->printSlowText($report);

    expect($output->fetch())->toContain('contention: affected')
        ->toContain('contention evidence: other processes running when the test started, 0.000 s into its process: 1 of 1')
        ->toContain('fix: No fix of the test body is proposed')
        ->toContain('confirm with: Run the test alone')
        ->toContain('Processes')
        ->toContain('tests/FooTest.php (2 test cases, 1 slow)')
        ->toContain('holds the wall time')
        ->toContain('wall time evidence: the file takes 8.000 s in one process')
        ->toContain('fix: Split the file.');
});

it('prints no contention line for a test with a proven cause and no wall time line for a file that holds nothing (#242)', function (): void {
    $output = new BufferedOutput();
    $test = new SlowTest('tests/FooTest.php :: it works', 3.0, slow: true, cause: Cause::RealWait, evidence: ['test body, line 8: usleep()']);
    $file = new SlowFile('tests/FooTest.php', 3.0, 1, 1, 3.0);
    $report = new SlowReport([$test], [$file], 1.0, 3.5, 3.0, 1, 1, 1, 0, 0, processes: 2);

    new ReportPrinter(new SymfonyStyle(new ArrayInput([]), $output))->printSlowText($report);

    $text = $output->fetch();

    expect($text)->not->toContain('contention')
        ->and($text)->not->toContain('wall time evidence')
        ->and($text)->not->toContain('holds the wall time');
});
