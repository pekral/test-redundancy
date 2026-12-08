<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Analysis\Candidate;
use Pekral\TestRedundancy\Analysis\FileReport;
use Pekral\TestRedundancy\Coverage\CoverageBaseline;
use Pekral\TestRedundancy\Slow\SlowTest;
use Pekral\TestRedundancy\TestRedundancy;
use Symfony\Component\Filesystem\Filesystem;

it('runs several test files and a folder as the same concurrent groups', function (): void {
    $project = temporaryDirectory();
    new Filesystem()->mirror(fixturePath('pest'), $project);
    file_put_contents($project . '/test-redundancy.json', (string) json_encode([
        'source' => ['src'],
        'runner' => dirname(__DIR__, 2) . '/vendor/bin/pest',
    ]));
    $testFiles = ['tests/CalculatorTest.php', 'tests/OtherCalculatorTest.php'];
    file_put_contents($project . '/tests/OtherCalculatorTest.php', <<<'PHP'


        test('divide returns another float', function (): void {
            expect((new Calculator())->divide(9, 3))->toBe(3.0);
        });
        PHP, FILE_APPEND);

    $testRedundancy = TestRedundancy::forProject($project, processes: 2);

    $concurrent = $testRedundancy->analyse($testFiles);
    $folder = $testRedundancy->analyse($testRedundancy->testFiles(['tests'], baseRef: null));

    expect(candidatesOf($concurrent))->toBe(candidatesOf($folder))
        ->and(array_map(fn (FileReport $report): int => $report->testCases, $concurrent))->toBe([6, 2]);

    removeDirectory($project);
});

/**
 * @param list<\Pekral\TestRedundancy\Analysis\FileReport> $reports
 * @return list<\Pekral\TestRedundancy\Analysis\FileReport>
 */
function withoutSeconds(array $reports): array
{
    return array_map(
        static fn (FileReport $report): FileReport => new FileReport(
            $report->testFile,
            $report->testCases,
            $report->coveredLines,
            array_map(
                static fn (Candidate $candidate): Candidate => new Candidate(
                    $candidate->testKey,
                    $candidate->coveredBy,
                    $candidate->differsBy,
                    $candidate->coveringDifference,
                    $candidate->unionOnlyLines,
                    $candidate->assertsNothing,
                    $candidate->sharedDataset,
                    $candidate->coveringDatasetParameters,
                    $candidate->omittedByCovering,
                    $candidate->coveringSharedDataset,
                    $candidate->hasUnresolvedDatasetRow,
                    rejectionsTheCoveringTestsLack: $candidate->rejectionsTheCoveringTestsLack,
                ),
                $report->candidates,
            ),
            $report->testsWithoutSourceLines,
            $report->skipped,
            $report->failedTests,
            $report->passedOnRetry,
        ),
        $reports,
    );
}

/**
 * @return array<string, string>
 */
function takeWorkerTokens(string $project): array
{
    $tokens = [];

    foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
        $tokens[$name] = (string) file_get_contents($project . '/tokens/' . $name);
        unlink($project . '/tokens/' . $name);
    }

    return $tokens;
}

it('starts every concurrent group with the Laravel testing flag unless the project sets it', function (array $environment, string $expected): void {
    $project = temporaryDirectory();
    new Filesystem()->mirror(fixturePath('pest'), $project);
    new Filesystem()->remove($project . '/tests');
    mkdir($project . '/tests');
    mkdir($project . '/tokens');
    file_put_contents($project . '/test-redundancy.json', (string) json_encode([
        'source' => ['src'],
        'runner' => dirname(__DIR__, 2) . '/vendor/bin/pest',
        'env' => $environment,
    ]));
    file_put_contents($project . '/tests/WorkerTest.php', <<<'PHP'
        <?php

        declare(strict_types = 1);

        test('reads the worker environment', function (): void {
            file_put_contents(__DIR__ . '/../tokens/worker', getenv('LARAVEL_PARALLEL_TESTING') . ':' . getenv('TEST_TOKEN'));

            expect(true)->toBeTrue();
        });

        test('runs a second test in the same file', function (): void {
            expect(true)->toBeTrue();
        });
        PHP);

    TestRedundancy::forProject($project, processes: 2)->analyse(['tests/WorkerTest.php']);

    expect(file_get_contents($project . '/tokens/worker'))->toBe($expected);

    removeDirectory($project);
})->with([
    'the default' => [[], '1:1'],
    'the project overrides it' => [['LARAVEL_PARALLEL_TESTING' => '0'], '0:1'],
]);

it('balances the concurrent groups by the durations of the last run without changing the result', function (): void {
    $project = temporaryDirectory();
    new Filesystem()->mirror(fixturePath('pest'), $project);
    new Filesystem()->remove($project . '/tests');
    mkdir($project . '/tests');
    mkdir($project . '/tokens');
    file_put_contents($project . '/test-redundancy.json', (string) json_encode([
        'source' => ['src'],
        'runner' => dirname(__DIR__, 2) . '/vendor/bin/pest',
    ]));
    $testFiles = [];

    foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
        $testFiles[] = 'tests/' . $name . 'Test.php';
        file_put_contents($project . '/tests/' . $name . 'Test.php', <<<PHP
            <?php

            declare(strict_types = 1);

            require_once __DIR__ . '/../src/Calculator.php';

            use Fixture\Pest\Calculator;

            test('adds in {$name}', function (): void {
                file_put_contents(__DIR__ . '/../tokens/{$name}', (string) getenv('TEST_TOKEN'));

                expect((new Calculator())->add(1, 2))->toBe(3);
            });

            test('adds again in {$name}', function (): void {
                expect((new Calculator())->add(1, 2))->toBe(3);
            });
            PHP);
    }

    $roundRobin = TestRedundancy::forProject($project, processes: 2)->analyse($testFiles);
    $roundRobinTokens = takeWorkerTokens($project);
    $roundRobinBaseline = (string) file_get_contents($project . '/.test-redundancy/baseline.json');
    $recorded = json_decode((string) file_get_contents($project . '/.test-redundancy/durations.json'), associative: true);
    file_put_contents($project . '/.test-redundancy/durations.json', (string) json_encode([
        $testFiles[0] => 10.0,
        $testFiles[1] => 5.0,
        $testFiles[2] => 5.0,
    ]));

    $balanced = TestRedundancy::forProject($project, processes: 2)->analyse($testFiles);
    $balancedTokens = takeWorkerTokens($project);

    expect(array_keys(is_array($recorded) ? $recorded : []))->toEqualCanonicalizing($testFiles)
        ->and($roundRobinTokens)->toBe(['Alpha' => '1', 'Beta' => '2', 'Gamma' => '1'])
        ->and($balancedTokens)->toBe(['Alpha' => '1', 'Beta' => '2', 'Gamma' => '2'])
        ->and(withoutSeconds($balanced))->toEqual(withoutSeconds($roundRobin))
        ->and((string) file_get_contents($project . '/.test-redundancy/baseline.json'))->toBe($roundRobinBaseline);

    removeDirectory($project);
});

it('records the lines of every existing source directory when pcov is narrowed to them', function (): void {
    $project = temporaryDirectory();
    new Filesystem()->mirror(fixturePath('pest'), $project);
    new Filesystem()->remove($project . '/tests');
    mkdir($project . '/tests');
    mkdir($project . '/app');
    mkdir($project . '/config');
    mkdir($project . '/database');
    file_put_contents($project . '/test-redundancy.json', (string) json_encode([
        'source' => ['src', 'app', 'missing'],
        'runner' => dirname(__DIR__, 2) . '/vendor/bin/pest',
    ]));
    file_put_contents($project . '/phpunit.xml', str_replace(
        '<directory>src</directory>',
        '<directory>src</directory><directory>app</directory><directory>config</directory><directory>database</directory>',
        (string) file_get_contents($project . '/phpunit.xml'),
    ));
    file_put_contents($project . '/app/Pricing.php', <<<'PHP'
        <?php

        declare(strict_types = 1);

        function priced(int $amount): int
        {
            return $amount * 2;
        }
        PHP);
    file_put_contents($project . '/config/settings.php', "<?php\n\nfunction setting(): int\n{\n    return 7;\n}\n");
    file_put_contents($project . '/database/Seeder.php', "<?php\n\nfunction seeded(): int\n{\n    return 5;\n}\n");
    file_put_contents($project . '/tests/MixedTest.php', <<<'PHP'
        <?php

        declare(strict_types = 1);

        require_once __DIR__ . '/../src/Calculator.php';
        require_once __DIR__ . '/../app/Pricing.php';
        require_once __DIR__ . '/../config/settings.php';
        require_once __DIR__ . '/../database/Seeder.php';

        use Fixture\Pest\Calculator;

        test('adds and prices', function (): void {
            expect((new Calculator())->add(setting(), seeded()))->toBe(12)
                ->and(priced(2))->toBe(4);
        });

        test('adds and prices once more', function (): void {
            expect(priced(2))->toBe(4);
        });
        PHP);
    file_put_contents($project . '/tests/OtherMixedTest.php', <<<'PHP'
        <?php

        declare(strict_types = 1);

        require_once __DIR__ . '/../app/Pricing.php';
        require_once __DIR__ . '/../database/Seeder.php';

        test('prices the seed', function (): void {
            expect(priced(seeded()))->toBe(10);
        });

        test('prices the seed once more', function (): void {
            expect(priced(seeded()))->toBe(10);
        });
        PHP);

    TestRedundancy::forProject($project, processes: 2)->analyse(['tests/MixedTest.php', 'tests/OtherMixedTest.php']);

    $baseline = CoverageBaseline::load($project . '/.test-redundancy/baseline.json');

    expect($baseline->files['tests/MixedTest.php']['lines'])->toEqualCanonicalizing(['app/Pricing.php:7', 'src/Calculator.php:12'])
        ->and($baseline->files['tests/OtherMixedTest.php']['lines'])->toBe(['app/Pricing.php:7']);

    removeDirectory($project);
});

it('measures a test by its own time while another concurrent group fills its output pipe (#243)', function (): void {
    $project = temporaryDirectory();
    new Filesystem()->mirror(fixturePath('pest'), $project);
    new Filesystem()->remove($project . '/tests');
    mkdir($project . '/tests');
    file_put_contents($project . '/test-redundancy.json', (string) json_encode([
        'source' => ['src'],
        'runner' => dirname(__DIR__, 2) . '/vendor/bin/pest',
    ]));
    file_put_contents($project . '/tests/FirstGroupTest.php', <<<'PHP'
        <?php

        declare(strict_types = 1);

        test('waits until the second group has written its output', function (): void {
            $deadline = microtime(true) + 5.0;

            while (!is_file(__DIR__ . '/../written') && microtime(true) < $deadline) {
                usleep(10_000);
            }

            expect(true)->toBeTrue();
        });
        PHP);
    file_put_contents($project . '/tests/SecondGroupTest.php', <<<'PHP'
        <?php

        declare(strict_types = 1);

        test('writes more output than a pipe holds', function (): void {
            fwrite(STDERR, str_repeat('x', 1_048_576));
            touch(__DIR__ . '/../written');

            expect(true)->toBeTrue();
        });
        PHP);

    $report = TestRedundancy::forProject($project, processes: 2)->slow(['tests/FirstGroupTest.php', 'tests/SecondGroupTest.php'], threshold: 1.0, top: 0);

    expect(array_map(static fn (SlowTest $test): bool => $test->slow, $report->tests))->toBe([false, false])
        ->and($report->testCases)->toBe(2);

    removeDirectory($project);
});

it('reads a concurrent group while the result of a finished group is processed (#247)', function (): void {
    $project = temporaryDirectory();
    new Filesystem()->mirror(fixturePath('pest'), $project);
    new Filesystem()->remove($project . '/tests');
    mkdir($project . '/tests');
    mkdir($project . '/vendor/bin', recursive: true);
    file_put_contents(
        $project . '/vendor/autoload.php',
        "<?php\n\nrequire " . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', return: true) . ";\n",
    );
    file_put_contents($project . '/vendor/bin/gated-runner', str_replace('__PEST__', dirname(__DIR__, 2) . '/vendor/bin/pest', <<<'PHP'
        <?php

        declare(strict_types = 1);

        $isFirstGroup = str_contains(implode(' ', $_SERVER['argv']), 'FirstGroupTest.php');
        $coverageFile = substr(array_values(array_filter(
            $_SERVER['argv'],
            static fn (string $argument): bool => str_starts_with($argument, '--coverage-php='),
        ))[0], strlen('--coverage-php='));
        $markers = dirname(__DIR__, 2);

        register_shutdown_function(static function () use ($isFirstGroup, $coverageFile, $markers): void {
            if ($isFirstGroup) {
                rename($coverageFile, $coverageFile . '.real');
                posix_mkfifo($coverageFile, 0600);
                file_put_contents($markers . '/first-group-finished', $coverageFile);

                return;
            }

            $deadline = microtime(true) + 30.0;

            while (!is_file($markers . '/first-group-finished') && microtime(true) < $deadline) {
                usleep(10_000);
            }

            $firstCoverageFile = (string) file_get_contents($markers . '/first-group-finished');
            usleep(300_000);
            stream_set_blocking(STDERR, false);
            $written = 0;
            $deadline = microtime(true) + 2.0;

            while ($written < 1_048_576 && microtime(true) < $deadline) {
                $writable = [STDERR];
                $none = null;
                $written += stream_select($none, $writable, $none, 0, 10_000) === 1 ? (int) fwrite(STDERR, str_repeat('x', 65_536)) : 0;
            }

            $written < 1_048_576 && touch($markers . '/second-group-stalled');
            $release = fopen($firstCoverageFile, 'r+');
            rename($firstCoverageFile . '.real', $firstCoverageFile);
            fwrite($release, (string) file_get_contents($firstCoverageFile, length: 64));
            fclose($release);
        });

        require '__PEST__';
        PHP));
    file_put_contents($project . '/test-redundancy.json', (string) json_encode([
        'source' => ['src'],
        'runner' => $project . '/vendor/bin/gated-runner',
    ]));
    $test = <<<'PHP'
        <?php

        declare(strict_types = 1);

        test('passes', function (): void {
            expect(true)->toBeTrue();
        });
        PHP;
    file_put_contents($project . '/tests/FirstGroupTest.php', $test);
    file_put_contents($project . '/tests/SecondGroupTest.php', $test);

    $report = TestRedundancy::forProject($project, processes: 2)->slow(['tests/FirstGroupTest.php', 'tests/SecondGroupTest.php'], threshold: 1.0, top: 0);

    expect($project . '/second-group-stalled')->not->toBeFile()
        ->and($report->testCases)->toBe(2);

    removeDirectory($project);
})->skip(!function_exists('posix_mkfifo'), 'Needs the posix extension.');
