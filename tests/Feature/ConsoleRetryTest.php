<?php

declare(strict_types = 1);

/**
 * @return string the project whose test fails in the first run and does what $retryBody says in the retry
 */
function flakyTestProject(string $retryBody): string
{
    $project = pestProject();
    file_put_contents($project . '/tests/CalculatorTest.php', <<<PHP


        it('adds one and one once the marker exists', function (): void {
            \$marker = __DIR__ . '/../flaky-marker';

            if (!is_file(\$marker)) {
                touch(\$marker);
                expect(1)->toBe(2);
            }

            {$retryBody}
        });
        PHP, FILE_APPEND);

    return $project;
}

it('retries the files of failed tests once and analyses a test that passes on the retry', function (): void {
    $tester = command(flakyTestProject('expect((new Calculator())->add(1, 1))->toBe(2);'), 'analyse');

    $tester->execute(['paths' => ['tests']]);
    $report = decodedJson($tester->getDisplay());
    $calculator = array_values(array_filter(
        (array) valueAt($report, 'files'),
        static fn (mixed $file): bool => is_array($file) && $file['file'] === 'tests/CalculatorTest.php',
    ))[0];

    expect($tester->getStatusCode())->toBe(0)
        ->and(valueAt($report, 'summary.failedTests'))->toBe(0)
        ->and(valueAt($report, 'summary.passedOnRetry'))->toBe(1)
        ->and(valueAt($calculator, 'passedOnRetry'))->toBe(['it adds one and one once the marker exists']);
});

it('keeps the result of the first run when the retry run itself fails', function (): void {
    $tester = command(flakyTestProject('exit(255);'), 'analyse');

    $tester->execute(['paths' => ['tests']]);
    $report = decodedJson($tester->getDisplay());

    expect($tester->getStatusCode())->toBe(1)
        ->and(valueAt($report, 'summary.failedTests'))->toBe(1)
        ->and(valueAt($report, 'summary.passedOnRetry'))->toBe(0);
});

it('reports a test that passed only on the retry as an open point of the slow report (#232)', function (): void {
    $project = flakyTestProject('expect((new Calculator())->add(1, 1))->toBe(2);');
    $tester = command($project, 'slow');

    $tester->execute(['paths' => ['tests']]);
    $report = decodedJson($tester->getDisplay());

    expect($tester->getStatusCode())->toBe(0)
        ->and(valueAt($report, 'summary.failedTests'))->toBe(0)
        ->and((array) valueAt($report, 'openPoints'))->toContain(
            '1 tests failed and passed on a retry. The wall time includes the retry run and their durations come from it.',
        );

    removeDirectory($project);
});
