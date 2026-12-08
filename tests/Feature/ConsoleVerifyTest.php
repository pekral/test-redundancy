<?php

declare(strict_types = 1);

it('verifies that no covered source line was lost', function (): void {
    $project = pestProject();
    file_put_contents($project . '/tests/OtherCalculatorTest.php', <<<'PHP'


        test('divide returns another float', function (): void {
            expect((new Calculator())->divide(9, 3))->toBe(3.0);
        });
        PHP, FILE_APPEND);
    command($project, 'analyse')->execute(['paths' => ['tests']]);
    $calculatorTest = $project . '/tests/CalculatorTest.php';
    $original = (string) file_get_contents($calculatorTest);

    file_put_contents($calculatorTest, (string) preg_replace("/it\\('adds zero'.*?\\}\\);\n/s", '', $original));
    $kept = command($project, 'verify');
    $kept->execute(['--pretty' => true]);

    file_put_contents($calculatorTest, (string) preg_replace("/it\\('rejects a division by zero'.*?'Division by zero\\.'\\);\n/s", '', $original));
    $lost = command($project, 'verify');
    $lost->execute([]);

    unlink($project . '/tests/OtherCalculatorTest.php');
    $missing = command($project, 'verify');
    $missing->execute(['--processes' => '3']);

    expect($kept->getStatusCode())->toBe(0)
        ->and(valueAt(decodedJson($kept->getDisplay()), 'ok'))->toBeTrue()
        ->and($lost->getStatusCode())->toBe(1)
        ->and(valueAt(decodedJson($lost->getDisplay()), 'lostLines'))->toBe(['src/Calculator.php:18'])
        ->and(valueAt(decodedJson($missing->getDisplay()), 'missingTestFiles'))->toBe(['tests/OtherCalculatorTest.php']);

    removeDirectory($project);
});

it('reports unstable coverage instead of lost lines when no covering test file changed', function (): void {
    $project = warmCacheProject();
    command($project, 'analyse')->execute(['paths' => ['tests/WarmCacheTest.php']]);
    $verify = command($project, 'verify');

    $verify->execute([]);
    $report = decodedJson($verify->getDisplay());

    expect($verify->getStatusCode())->toBe(0)
        ->and(valueAt($report, 'ok'))->toBeTrue()
        ->and(valueAt($report, 'lostLines'))->toBe([])
        ->and(valueAt($report, 'unstableLines'))->toBe(['src/Calculator.php:17', 'src/Calculator.php:18'])
        ->and(valueAt($report, 'instruction'))->toBe(
            'No test file that covered the lines in "unstableLines" changed, but their coverage differs from the baseline. Do not restore a test. '
            . 'The coverage of an unchanged test depends on state outside the test run, such as a cache or a database. '
            . 'Make that test independent of the state, or run analyse again for a new baseline.',
        );

    removeDirectory($project);
});

it('keeps reporting a lost line when a covering test file changed', function (): void {
    $project = warmCacheProject();
    command($project, 'analyse')->execute(['paths' => ['tests/WarmCacheTest.php']]);
    file_put_contents($project . '/tests/WarmCacheTest.php', "\nit('is another test', fn () => expect(true)->toBeTrue());\n", FILE_APPEND);
    $verify = command($project, 'verify');

    $verify->execute([]);
    $report = decodedJson($verify->getDisplay());

    expect($verify->getStatusCode())->toBe(1)
        ->and(valueAt($report, 'lostLines'))->toBe(['src/Calculator.php:17', 'src/Calculator.php:18'])
        ->and(valueAt($report, 'unstableLines'))->toBe([])
        ->and(valueAt($report, 'instruction'))->toContain('Restore the test');

    removeDirectory($project);
});

it('keeps reporting a lost line when a changed test file covered it beside an unchanged one', function (): void {
    $project = warmCacheProject();
    command($project, 'analyse')->execute(['paths' => ['tests']]);
    $calculatorTest = $project . '/tests/CalculatorTest.php';
    file_put_contents(
        $calculatorTest,
        (string) preg_replace("/it\\('rejects a division by zero'.*?'Division by zero\\.'\\);\n/s", '', (string) file_get_contents($calculatorTest)),
    );
    $verify = command($project, 'verify');

    $verify->execute([]);
    $report = decodedJson($verify->getDisplay());

    expect($verify->getStatusCode())->toBe(1)
        ->and(valueAt($report, 'lostLines'))->toBe(['src/Calculator.php:18'])
        ->and(valueAt($report, 'unstableLines'))->toBe([]);

    removeDirectory($project);
});

it('keeps reporting a lost line when a covering test file was deleted', function (): void {
    $project = warmCacheProject();
    command($project, 'analyse')->execute(['paths' => ['tests']]);
    unlink($project . '/tests/CalculatorTest.php');
    unlink($project . '/tests/OtherCalculatorTest.php');
    unlink($project . '/tests/WarmCacheTest.php');
    $verify = command($project, 'verify');

    $verify->execute([]);
    $report = decodedJson($verify->getDisplay());

    expect($verify->getStatusCode())->toBe(1)
        ->and(valueAt($report, 'lostLines'))->toContain('src/Calculator.php:18')
        ->and(valueAt($report, 'unstableLines'))->toBe([]);

    removeDirectory($project);
});

it('stores a hash of each covered source file in the baseline', function (): void {
    $project = warmCacheProject();
    command($project, 'analyse')->execute(['paths' => ['tests/WarmCacheTest.php']]);
    $baseline = decodedJson((string) file_get_contents($project . '/build/baseline.json'));

    expect(valueAt($baseline, 'sources'))->toBe(['src/Calculator.php' => hash_file('sha256', $project . '/src/Calculator.php')]);

    removeDirectory($project);
});

it('reports a lost line of a changed source file as lost even when no covering test file changed', function (): void {
    $project = warmCacheProject();
    command($project, 'analyse')->execute(['paths' => ['tests/WarmCacheTest.php']]);
    file_put_contents($project . '/src/Calculator.php', "\n// the source changed after analyse\n", FILE_APPEND);
    $verify = command($project, 'verify');

    $verify->execute([]);
    $report = decodedJson($verify->getDisplay());

    expect($verify->getStatusCode())->toBe(1)
        ->and(valueAt($report, 'lostLines'))->toBe(['src/Calculator.php:17', 'src/Calculator.php:18'])
        ->and(valueAt($report, 'unstableLines'))->toBe([])
        ->and(valueAt($report, 'instruction'))->toContain('Restore the test');

    removeDirectory($project);
});

it('reports every lost line of a baseline written before source file hashes existed', function (): void {
    $project = warmCacheProject();
    command($project, 'analyse')->execute(['paths' => ['tests/WarmCacheTest.php']]);
    $baselinePath = $project . '/build/baseline.json';
    $baseline = decodedJson((string) file_get_contents($baselinePath));
    unset($baseline['sources']);
    file_put_contents($baselinePath, (string) json_encode($baseline));
    $verify = command($project, 'verify');

    $verify->execute([]);
    $report = decodedJson($verify->getDisplay());

    expect($verify->getStatusCode())->toBe(1)
        ->and(valueAt($report, 'lostLines'))->toBe(['src/Calculator.php:17', 'src/Calculator.php:18'])
        ->and(valueAt($report, 'unstableLines'))->toBe([]);

    removeDirectory($project);
});
