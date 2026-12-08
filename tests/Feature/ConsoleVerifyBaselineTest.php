<?php

declare(strict_types = 1);

it('reports a lost line as lost when a test support file changed since analyse', function (Closure $change): void {
    $project = warmCacheProject();
    command($project, 'analyse')->execute(['paths' => ['tests/WarmCacheTest.php']]);
    $change($project);
    $verify = command($project, 'verify');

    $verify->execute([]);
    $report = decodedJson($verify->getDisplay());

    expect($verify->getStatusCode())->toBe(1)
        ->and(valueAt($report, 'lostLines'))->toBe(['src/Calculator.php:17', 'src/Calculator.php:18'])
        ->and(valueAt($report, 'unstableLines'))->toBe([])
        ->and(valueAt($report, 'instruction'))->toBe(
            'Coverage dropped, and a test support file changed since analyse, so the lines in "lostLines" may be lost because of that change '
            . 'and not because a test was removed. Check the changed support file, then run verify again. Run analyse again when the change is intended.',
        );

    removeDirectory($project);
})->with([
    'added' => static fn (string $project): int|bool => file_put_contents($project . '/tests/Datasets.php', "<?php\n"),
    'added dot file' => static fn (string $project): int|bool => file_put_contents($project . '/tests/.env.testing', "APP_ENV=testing\n"),
    'deleted' => static fn (string $project): bool => unlink($project . '/tests/Pest.php'),
    'edited' => static fn (string $project): int|bool => file_put_contents(
        $project . '/tests/Pest.php',
        "\n// the shared setup changed after analyse\n",
        FILE_APPEND,
    ),
]);

it('reports every lost line of a baseline written before test support file hashes existed', function (): void {
    $project = warmCacheProject();
    command($project, 'analyse')->execute(['paths' => ['tests/WarmCacheTest.php']]);
    $baselinePath = $project . '/build/baseline.json';
    $baseline = decodedJson((string) file_get_contents($baselinePath));
    unset($baseline['support']);
    file_put_contents($baselinePath, (string) json_encode($baseline));
    $verify = command($project, 'verify');

    $verify->execute([]);
    $report = decodedJson($verify->getDisplay());

    expect($verify->getStatusCode())->toBe(1)
        ->and(valueAt($report, 'lostLines'))->toBe(['src/Calculator.php:17', 'src/Calculator.php:18'])
        ->and(valueAt($report, 'unstableLines'))->toBe([])
        ->and(valueAt($report, 'instruction'))->toContain('Restore the test');

    removeDirectory($project);
});

it('reports every lost line of a baseline written before test file hashes existed', function (): void {
    $project = warmCacheProject();
    command($project, 'analyse')->execute(['paths' => ['tests/WarmCacheTest.php']]);
    $baselinePath = $project . '/build/baseline.json';
    file_put_contents(
        $baselinePath,
        (string) json_encode(['across' => false, 'lines' => ['src/Calculator.php:18'], 'testFiles' => ['tests/WarmCacheTest.php']]),
    );
    $verify = command($project, 'verify');

    $verify->execute([]);
    $report = decodedJson($verify->getDisplay());

    expect($verify->getStatusCode())->toBe(1)
        ->and(valueAt($report, 'lostLines'))->toBe(['src/Calculator.php:18'])
        ->and(valueAt($report, 'unstableLines'))->toBe([]);

    removeDirectory($project);
});

it('verifies against the coverage map after a cross-file analysis', function (): void {
    $project = pestProject();
    command($project, 'map')->execute([]);
    command($project, 'analyse')->execute(['paths' => ['tests/CalculatorTest.php'], '--across' => true]);
    $calculatorTest = $project . '/tests/CalculatorTest.php';
    file_put_contents(
        $calculatorTest,
        (string) preg_replace("/it\\('divides two numbers'.*?\\}\\);\n/s", '', (string) file_get_contents($calculatorTest)),
    );
    $verify = command($project, 'verify');

    $verify->execute([]);
    unlink($calculatorTest);
    $deleted = command($project, 'verify');
    $deleted->execute([]);

    expect($verify->getStatusCode())->toBe(0)
        ->and(valueAt(decodedJson($verify->getDisplay()), 'lostLines'))->toBe([])
        ->and($deleted->getStatusCode())->toBe(1)
        ->and(valueAt(decodedJson($deleted->getDisplay()), 'lostLines'))->toContain('src/Calculator.php:18');

    removeDirectory($project);
});

it('fails to verify without a baseline', function (): void {
    $project = pestProject();

    expect(fn (): int => command($project, 'verify')->execute([]))->toThrow(RuntimeException::class, 'No baseline');

    removeDirectory($project);
});

it('prints the verify report verbatim when a lost line holds a backslash before a tag or a formatter tag (#198)', function (): void {
    $project = pestProject();
    command($project, 'analyse')->execute(['paths' => ['tests']]);
    $baselinePath = $project . '/build/baseline.json';
    $baseline = decodedJson((string) file_get_contents($baselinePath));
    $baseline['lines'] = [...(array) $baseline['lines'], 'src/App\\<x> <info>y</info>.php:1'];
    file_put_contents($baselinePath, (string) json_encode($baseline));

    $verify = command($project, 'verify');
    $verify->execute([]);

    expect(valueAt(decodedJson($verify->getDisplay()), 'lostLines'))->toBe(['src/App\\<x> <info>y</info>.php:1']);
});
