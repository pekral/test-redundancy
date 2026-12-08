<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Console\Application;
use Symfony\Component\Filesystem\Filesystem;

it('runs the suite once and ranks the tests and files of a Pest suite run in parallel groups (#232)', function (): void {
    $tester = command(fixturePath('pest'), 'slow');

    $tester->execute(['paths' => ['tests'], '--threshold' => '0']);
    $report = decodedJson($tester->getDisplay());
    $seconds = array_column((array) valueAt($report, 'tests'), 'seconds');
    $ranked = $seconds;
    rsort($ranked);
    $redundant = array_values(array_filter(
        (array) valueAt($report, 'tests'),
        static fn (mixed $test): bool => is_array($test) && $test['test'] === 'it adds one and two',
    ))[0];

    expect($tester->getStatusCode())->toBe(0)
        ->and(valueAt($report, 'summary.testCases'))->toBe(7)
        ->and(valueAt($report, 'summary.testFiles'))->toBe(2)
        ->and(valueAt($report, 'summary.slowTests'))->toBe(7)
        ->and(valueAt($report, 'summary.wallSeconds'))->toBeGreaterThan(0)
        ->and(valueAt($report, 'summary.testSeconds'))->toBeGreaterThan(0)
        ->and($seconds)->toBe($ranked)
        ->and(valueAt($redundant, 'cause'))->toBe('unclassified')
        ->and(valueAt($redundant, 'fix'))->toStartWith('No fix')
        ->and(valueAt($redundant, 'redundancy.action'))->toBe('delete')
        ->and(valueAt($redundant, 'redundancy.recommendation'))->toStartWith('Delete the test');
});

it(
    'reads the JUnit report of a single test file run in one process and of a PHPUnit suite (#232)',
    function (string $fixture, string $path, int $testCases): void {
        $tester = command(fixturePath($fixture), 'slow');
    
        $tester->execute(['paths' => [$path]]);
        $report = decodedJson($tester->getDisplay());
    
        expect($tester->getStatusCode())->toBe(0)
            ->and(valueAt($report, 'summary.testCases'))->toBe($testCases)
            ->and(valueAt($report, 'summary.testFiles'))->toBe(1)
            ->and(valueAt($report, 'summary.slowTests'))->toBe(0)
            ->and(valueAt($report, 'summary.threshold'))->toBe(1)
            ->and(valueAt($report, 'summary.wallSeconds'))->toBeGreaterThan(0)
            ->and((array) valueAt($report, 'tests'))->toHaveCount($testCases);
    },
)->with([
    'a PHPUnit run' => ['phpunit', 'tests/GreeterTest.php', 4],
    'a serial Pest run' => ['pest', 'tests/OtherCalculatorTest.php', 1],
]);

it('lists the slowest tests and files up to --top and prints the open points (#232)', function (): void {
    $tester = command(fixturePath('pest'), 'slow');

    $tester->execute(['paths' => ['tests'], '--threshold' => '0', '--top' => '1']);
    $report = decodedJson($tester->getDisplay());

    expect((array) valueAt($report, 'tests'))->toHaveCount(1)
        ->and((array) valueAt($report, 'files'))->toHaveCount(1)
        ->and((array) valueAt($report, 'openPoints'))->toContain('6 slow tests are not listed. Run with --top=0 to list every test.');
});

it('prints the slow report as text for people (#232)', function (): void {
    $tester = command(fixturePath('pest'), 'slow');

    $tester->execute(['paths' => ['tests'], '--threshold' => '0', '--format' => 'text']);

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getDisplay())->toContain('Wall time')
        ->toContain('Slowest tests')
        ->toContain('tests/CalculatorTest.php :: it adds one and two  [slow]')
        ->toContain('cause: unclassified')
        ->toContain('confirm with: Run the test alone')
        ->toContain('redundancy: delete, covered by')
        ->toContain('redundancy recommendation: Delete the test')
        ->toContain('Slowest files')
        ->toContain('Open points')
        ->toContain('have no proven cause');
});

it('prints a test below the threshold without a cause in the text report (#232)', function (): void {
    $tester = command(fixturePath('pest'), 'slow');

    $tester->execute(['paths' => ['tests/OtherCalculatorTest.php'], '--format' => 'text']);

    expect($tester->getDisplay())->toContain('tests/OtherCalculatorTest.php :: divide returns a float')
        ->and($tester->getDisplay())->not->toContain('[slow]')
        ->and($tester->getDisplay())->not->toContain('cause:')
        ->and($tester->getDisplay())->not->toContain('Open points');
});

it('lists the tests that fail in the slow report and exits with 1 (#232)', function (): void {
    $tester = command(failingTestProject(), 'slow');

    $tester->execute(['paths' => ['tests']]);
    $report = decodedJson($tester->getDisplay());

    expect($tester->getStatusCode())->toBe(1)
        ->and(valueAt($report, 'summary.failedTests'))->toBe(1)
        ->and((array) valueAt($report, 'openPoints'))->toContain(
            '1 tests failed in the run, so their durations are unreliable. Fix them and run slow again.',
        );
});

/**
 * @return string a PHPUnit project with two test files, so the suite runs in two parallel groups
 */
function phpunitProjectWithTwoTestFiles(): string
{
    $project = temporaryDirectory();
    new Filesystem()->mirror(fixturePath('phpunit'), $project);
    file_put_contents($project . '/test-redundancy.json', (string) json_encode([
        'runner' => dirname(__DIR__, 2) . '/vendor/bin/phpunit',
        'source' => ['src'],
    ]));
    file_put_contents($project . '/tests/OtherGreeterTest.php', strtr(
        (string) file_get_contents($project . '/tests/GreeterTest.php'),
        ['final class GreeterTest' => 'final class OtherGreeterTest'],
    ));

    return $project;
}

it('ranks every test of a PHPUnit suite whose two test files run in parallel groups (#232)', function (): void {
    $project = phpunitProjectWithTwoTestFiles();
    $tester = command($project, 'slow');

    $tester->execute(['paths' => ['tests'], '--threshold' => '0', '--processes' => '2']);
    $report = decodedJson($tester->getDisplay());
    $tests = (array) valueAt($report, 'tests');
    $seconds = array_column($tests, 'seconds');
    $ranked = $seconds;
    rsort($ranked);

    expect($tester->getStatusCode())->toBe(0)
        ->and(valueAt($report, 'summary.testFiles'))->toBe(2)
        ->and(valueAt($report, 'summary.testCases'))->toBe(8)
        ->and(valueAt($report, 'summary.failedTests'))->toBe(0)
        ->and(valueAt($report, 'summary.testSeconds'))->toBeGreaterThan(0)
        ->and($tests)->toHaveCount(8)
        ->and(array_values(array_unique(array_map(
            static fn (mixed $test): string => is_array($test) && is_string($test['file']) ? $test['file'] : '',
            $tests,
        ))))->toEqualCanonicalizing(['tests/GreeterTest.php', 'tests/OtherGreeterTest.php'])
        ->and($seconds)->toBe($ranked);

    removeDirectory($project);
});

it('runs nothing when no test file is found for the slow report (#232)', function (): void {
    $project = gitRepository();
    mkdir($project . '/tests');
    file_put_contents($project . '/test-redundancy.json', (string) json_encode(['runner' => dirname(__DIR__, 2) . '/vendor/bin/pest']));
    $tester = command($project, 'slow');

    $tester->execute(['paths' => ['tests']], ['capture_stderr_separately' => true]);
    $report = decodedJson($tester->getDisplay());

    expect($tester->getStatusCode())->toBe(0)
        ->and($tester->getErrorOutput())->toContain('No test file to run.')
        ->and(valueAt($report, 'summary.testCases'))->toBe(0)
        ->and(valueAt($report, 'tests'))->toBe([]);
});

it('rejects a threshold or a top count that is not a number or is negative (#232)', function (string $option, string $value): void {
    $tester = command(fixturePath('pest'), 'slow');

    expect(fn (): int => $tester->execute(['--' . $option => $value]))
        ->toThrow(InvalidArgumentException::class, '"--threshold" and "--top" must be numbers that are not negative.');
})->with([
    'a negative threshold' => ['threshold', '-1'],
    'a negative top count' => ['top', '-5'],
    'a threshold that is not a number' => ['threshold', 'fast'],
    'a top count that is not a number' => ['top', 'all'],
]);

it('runs the slow command by its name and lists it among the commands (#232)', function (): void {
    $application = new Application(fixturePath('pest'));

    expect($application->has('slow'))->toBeTrue()
        ->and($application->withDefaultCommand(['test-redundancy', 'slow', '--top=3']))->toBe(['test-redundancy', 'slow', '--top=3']);
});

it('marks the contention of a slow test and the file that holds the wall time in the JSON report of a parallel run (#242)', function (): void {
    $tester = command(fixturePath('pest'), 'slow');

    $tester->execute(['paths' => ['tests'], '--threshold' => '0']);
    $report = decodedJson($tester->getDisplay());
    $tests = (array) valueAt($report, 'tests');
    $files = (array) valueAt($report, 'files');
    $holding = array_values(array_filter($files, static fn (mixed $file): bool => is_array($file) && $file['holdsWallTime'] === true));
    $unknownStatuses = array_filter(
        array_map(static fn (mixed $test): mixed => valueAt($test, 'contention.status'), $tests),
        static fn (mixed $status): bool => !in_array($status, ['affected', 'alone'], strict: true),
    );

    expect(valueAt($report, 'summary.processes'))->toBe(2)
        ->and($unknownStatuses)->toBe([])
        ->and($holding)->toHaveCount(1)
        ->and(valueAt($holding[0], 'wallTimeEvidence'))->not->toBe([])
        ->and(valueAt($holding[0], 'fix'))->not->toBeEmpty()->toBeString();
});

it('marks the contention of a slow test and the file that holds the wall time in the text report of a parallel run (#242)', function (): void {
    $tester = command(fixturePath('pest'), 'slow');

    $tester->execute(['paths' => ['tests'], '--threshold' => '0', '--format' => 'text']);

    expect($tester->getDisplay())->toContain('Processes')
        ->toContain('contention: ')
        ->toContain('contention evidence: ')
        ->toContain('holds the wall time')
        ->toContain('wall time evidence: ');
});

it('names the wait that a function of tests/Pest.php holds in a project whose slow setup lies there (#241)', function (): void {
    $project = pestProject();
    file_put_contents(
        $project . '/tests/Pest.php',
        "<?php\n\ndeclare(strict_types = 1);\n\nfunction preparedWorkspace(): void\n{\n    usleep(300000);\n}\n",
    );
    file_put_contents($project . '/tests/WorkspaceTest.php', "<?php\n\ndeclare(strict_types = 1);\n\n"
        . "require_once __DIR__ . '/Pest.php';\n\nit('prepares the workspace', function (): void {\n    preparedWorkspace();\n\n"
        . "    expect(true)->toBeTrue();\n});\n");
    $tester = command($project, 'slow');

    $tester->execute(['paths' => ['tests/WorkspaceTest.php'], '--threshold' => '0.2']);
    $report = decodedJson($tester->getDisplay());
    $test = (array) ((array) valueAt($report, 'tests'))[0];

    expect($tester->getStatusCode())->toBe(0)
        ->and(valueAt($test, 'test'))->toBe('it prepares the workspace')
        ->and(valueAt($test, 'cause'))->toBe('real-wait')
        ->and(valueAt($test, 'evidence'))->toBe([
            'test body, line 8: preparedWorkspace() in tests/Pest.php, line 7: usleep() waits for real time',
        ]);
});

it('takes the durations from a run without the coverage driver and keeps the redundancy of the coverage run (#237)', function (): void {
    $tester = command(fixturePath('pest'), 'slow');

    $tester->execute(['paths' => ['tests'], '--threshold' => '0', '--durations' => 'plain']);
    $report = decodedJson($tester->getDisplay());
    $seconds = array_column((array) valueAt($report, 'tests'), 'seconds');
    $ranked = $seconds;
    rsort($ranked);
    $redundant = array_values(array_filter(
        (array) valueAt($report, 'tests'),
        static fn (mixed $test): bool => is_array($test) && $test['test'] === 'it adds one and two',
    ))[0];

    expect($tester->getStatusCode())->toBe(0)
        ->and(valueAt($report, 'summary.durationsFrom'))->toBe('plain')
        ->and(valueAt($report, 'summary.testCases'))->toBe(7)
        ->and(valueAt($report, 'summary.wallSeconds'))->toBeGreaterThan(0)
        ->and($seconds)->toBe($ranked)
        ->and(valueAt($redundant, 'redundancy.action'))->toBe('delete')
        ->and(implode(' ', array_filter((array) valueAt($report, 'workflow'), is_string(...))))
        ->toContain('Every duration comes from a run without the coverage driver.');
});

it('names the run of the durations in the JSON and in the text report (#237)', function (string $durations, string $source, string $line): void {
    $tester = command(fixturePath('pest'), 'slow');

    $tester->execute(['paths' => ['tests/OtherCalculatorTest.php'], '--durations' => $durations]);
    $json = decodedJson($tester->getDisplay());
    $tester->execute(['paths' => ['tests/OtherCalculatorTest.php'], '--durations' => $durations, '--format' => 'text']);

    expect(valueAt($json, 'summary.durationsFrom'))->toBe($source)
        ->and(preg_replace('/\s+/', ' ', $tester->getDisplay()))->toContain($line);
})->with([
    'a run without coverage' => ['plain', 'plain', 'Durations from a run without the coverage driver'],
    'the default' => ['coverage', 'coverage', 'Durations from a run with the coverage driver, so every duration includes its overhead'],
]);

it('reports the durations of the coverage run when --durations is not given (#237)', function (): void {
    $tester = command(fixturePath('pest'), 'slow');

    $tester->execute(['paths' => ['tests/OtherCalculatorTest.php']]);

    expect(valueAt(decodedJson($tester->getDisplay()), 'summary.durationsFrom'))->toBe('coverage');
});

it('lists the tests that fail in a run without the coverage driver and exits with 1 (#237)', function (): void {
    $tester = command(failingTestProject(), 'slow');

    $tester->execute(['paths' => ['tests'], '--durations' => 'plain']);
    $report = decodedJson($tester->getDisplay());

    expect($tester->getStatusCode())->toBe(1)
        ->and(valueAt($report, 'summary.durationsFrom'))->toBe('plain')
        ->and(valueAt($report, 'summary.failedTests'))->toBe(1);
});

it('runs nothing and reads the durations of an empty run when no test file is found for --durations=plain (#237)', function (): void {
    $project = gitRepository();
    mkdir($project . '/tests');
    file_put_contents($project . '/test-redundancy.json', (string) json_encode(['runner' => dirname(__DIR__, 2) . '/vendor/bin/pest']));
    $tester = command($project, 'slow');

    $tester->execute(['paths' => ['tests'], '--durations' => 'plain'], ['capture_stderr_separately' => true]);
    $report = decodedJson($tester->getDisplay());

    expect($tester->getStatusCode())->toBe(0)
        ->and(valueAt($report, 'summary.testCases'))->toBe(0)
        ->and(valueAt($report, 'summary.durationsFrom'))->toBe('plain');
});

it('runs a project with a coverage report in phpunit.xml without the coverage driver (#237)', function (): void {
    $tester = command(coverageReportProject(), 'slow');

    $tester->execute(['paths' => ['tests'], '--threshold' => '0', '--durations' => 'plain']);

    expect($tester->getStatusCode())->toBe(0)
        ->and(valueAt(decodedJson($tester->getDisplay()), 'summary.durationsFrom'))->toBe('plain');
});

it('rejects a --durations value that names no run (#237)', function (): void {
    $tester = command(fixturePath('pest'), 'slow');

    expect(fn (): int => $tester->execute(['--durations' => 'fast']))
        ->toThrow(InvalidArgumentException::class, '"--durations" must be "coverage" or "plain".');
});
