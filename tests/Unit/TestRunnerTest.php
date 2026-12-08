<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Configuration;
use Pekral\TestRedundancy\Coverage\TestRunner;

function projectWithBinaries(string ...$binaries): string
{
    $directory = temporaryDirectory();
    mkdir($directory . '/vendor/bin', recursive: true);

    foreach ($binaries as $binary) {
        touch($directory . '/vendor/bin/' . $binary);
    }

    return $directory;
}

/**
 * @param list<string> $command
 * @return list<string>
 */
function fromRunner(array $command): array
{
    $runnerIndex = (int) array_key_first(array_filter($command, static fn (string $argument): bool => str_starts_with($argument, 'vendor/bin/')));

    return array_slice($command, $runnerIndex);
}

it('builds the Pest command', function (): void {
    $directory = projectWithBinaries('pest', 'phpunit');
    touch($directory . '/phpunit.xml.dist');
    $runner = TestRunner::detect(Configuration::load($directory));

    $command = $runner->command(['tests'], coverageFile: 'coverage.php', junitFile: 'junit.xml');

    expect(fromRunner($command))
        ->toBe([
            'vendor/bin/pest',
            'tests',
            '--configuration=' . $directory . '/phpunit.xml.dist',
            '--no-coverage',
            '--coverage-php=coverage.php',
            '--log-junit=junit.xml',
            '--cache-directory=' . $runner->cacheDirectory(),
        ])
        ->and($command)->toContain('pcov.directory=' . $directory)
        ->and($runner->rootDirectory())->toBe($directory);

    removeDirectory($directory);
});

it('builds the PHPUnit command', function (): void {
    $directory = projectWithBinaries('phpunit');
    $runner = TestRunner::detect(Configuration::load($directory));

    expect(array_slice(fromRunner($runner->command(['tests'], coverageFile: 'coverage.php', junitFile: 'junit.xml')), 0, 4))
        ->toBe(['vendor/bin/phpunit', 'tests', '--no-coverage', '--coverage-php=coverage.php']);

    removeDirectory($directory);
});

it('fails when no test runner is installed', function (): void {
    $directory = temporaryDirectory();

    expect(fn (): TestRunner => TestRunner::detect(Configuration::load($directory)))->toThrow(
        RuntimeException::class,
        'No test runner found',
    );

    removeDirectory($directory);
});

it('builds a command without the coverage driver and without a coverage file', function (): void {
    $directory = projectWithBinaries('pest');
    $runner = TestRunner::detect(Configuration::load($directory));

    $command = $runner->command(['tests'], coverageFile: null, junitFile: 'junit.xml');

    expect(fromRunner($command))->toBe([
        'vendor/bin/pest',
        'tests',
        '--no-coverage',
        '--log-junit=junit.xml',
        '--cache-directory=' . $runner->cacheDirectory(),
    ])
        ->and(array_filter($command, static fn (string $argument): bool => preg_match('/pcov|xdebug|--coverage/', $argument) === 1))->toBe([]);

    removeDirectory($directory);
});
