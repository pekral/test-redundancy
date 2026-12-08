<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Analysis\FileReport;
use Pekral\TestRedundancy\TestRedundancy;
use Symfony\Component\Filesystem\Filesystem;

it('analyses a Pest test folder', function (): void {
    $testRedundancy = TestRedundancy::forProject(fixturePath('pest'), processes: null);

    $reports = $testRedundancy->analyse($testRedundancy->testFiles(['tests'], baseRef: null));

    expect(candidatesOf($reports))->toBe([
        'tests/CalculatorTest.php :: it adds one and two' => 'delete',
        'tests/CalculatorTest.php :: it adds zero' => 'merge-into-dataset',
        'tests/CalculatorTest.php :: it adds two numbers › small numbers' => 'review-dataset-row',
    ]);
});

it('reads every test case of a run whose test name is not valid UTF-8', function (array $testCases, string ...$paths): void {
    $testRedundancy = TestRedundancy::forProject(fixturePath('invalid-utf8'), processes: null);

    $reports = $testRedundancy->analyse($testRedundancy->testFiles(array_values($paths), baseRef: null));

    expect(array_column(array_map(fn (FileReport $report): array => [$report->testFile, $report->testCases], $reports), 1, 0))->toBe($testCases);
})->with([
    'a file' => [['tests/PhoneTest.php' => 3], 'tests/PhoneTest.php'],
    'a folder' => [['tests/DescribedPhoneTest.php' => 2, 'tests/OtherPhoneTest.php' => 2, 'tests/PhoneTest.php' => 3], 'tests'],
    'a test whose description is not valid UTF-8' => [['tests/DescribedPhoneTest.php' => 2], 'tests/DescribedPhoneTest.php'],
    'several files' => [['tests/PhoneTest.php' => 3, 'tests/OtherPhoneTest.php' => 2], 'tests/PhoneTest.php', 'tests/OtherPhoneTest.php'],
]);

it('analyses a single PHPUnit test file', function (): void {
    $testRedundancy = TestRedundancy::forProject(fixturePath('phpunit'), processes: null);

    $reports = $testRedundancy->analyse(['tests/GreeterTest.php']);

    expect(candidatesOf($reports))->toBe([
        'tests/GreeterTest.php :: testGreetsJane' => 'delete',
        'tests/GreeterTest.php :: testGreetsByName › jane' => 'review-dataset-row',
    ]);
});

it('runs from a project path with an apostrophe', function (): void {
    $project = temporaryDirectory() . '/o\'brien';
    new Filesystem()->mirror(fixturePath('phpunit'), $project);
    file_put_contents($project . '/test-redundancy.json', (string) json_encode([
        'source' => ['src'],
        'runner' => dirname(__DIR__, 2) . '/vendor/bin/phpunit',
    ]));

    $reports = TestRedundancy::forProject($project, processes: null)->analyse(['tests/GreeterTest.php']);

    expect(candidatesOf($reports))->toHaveCount(2);
});

it('compares test files with each other through the coverage map', function (): void {
    $project = gitRepository();
    new Filesystem()->mirror(fixturePath('pest'), $project, options: ['override' => true]);
    file_put_contents($project . '/test-redundancy.json', (string) json_encode([
        'source' => ['src'],
        'runner' => dirname(__DIR__, 2) . '/vendor/bin/pest',
        'map' => 'build/coverage-map.json.gz',
    ]));
    runIn($project, ['git', 'add', '.']);
    runIn($project, ['git', 'commit', '--quiet', '-m', 'fixture']);
    $testRedundancy = TestRedundancy::forProject($project, processes: null);
    $chunks = new ArrayObject();

    $map = $testRedundancy->buildMap(['tests'], function (array $chunk) use ($chunks): void {
        $chunks->append($chunk);
    });
    $fromMap = $testRedundancy->analyseAcross(['tests/CalculatorTest.php', 'tests/OtherCalculatorTest.php'], $testRedundancy->loadMap());
    file_put_contents($project . '/src/Calculator.php', file_get_contents($project . '/src/Calculator.php') . "\n");
    $rerun = $testRedundancy->analyseAcross(['tests/OtherCalculatorTest.php'], $map);

    expect($chunks->getArrayCopy())->toBe([['tests']])
        ->and($map->testCount())->toBe(7)
        ->and(candidatesOf($fromMap))->toBe([
            'tests/CalculatorTest.php :: it adds one and two' => 'delete',
            'tests/CalculatorTest.php :: it adds zero' => 'merge-into-dataset',
            'tests/CalculatorTest.php :: it adds two numbers › small numbers' => 'review-dataset-row',
            'tests/CalculatorTest.php :: it divides two numbers' => 'delete',
        ])
        ->and($testRedundancy->changedSourceFiles($map))->toBe(['src/Calculator.php'])
        ->and($testRedundancy->sourceChangedSince($map))->toBeTrue()
        ->and(candidatesOf($rerun))->toBe(['tests/OtherCalculatorTest.php :: divide returns a float' => 'delete']);

    removeDirectory($project);
});

it('saves a coverage map of a folder with a test whose name is not valid UTF-8', function (): void {
    $project = gitRepository();
    new Filesystem()->mirror(fixturePath('invalid-utf8'), $project, options: ['override' => true]);
    file_put_contents($project . '/test-redundancy.json', (string) json_encode([
        'source' => ['src'],
        'runner' => dirname(__DIR__, 2) . '/vendor/bin/pest',
        'map' => 'build/coverage-map.json.gz',
    ]));
    runIn($project, ['git', 'add', '.']);
    runIn($project, ['git', 'commit', '--quiet', '-m', 'fixture']);
    $testRedundancy = TestRedundancy::forProject($project, processes: null);
    $chunks = new ArrayObject();

    $testRedundancy->buildMap(['tests'], function (array $chunk) use ($chunks): void {
        $chunks->append($chunk);
    });

    $mappedTests = array_keys($testRedundancy->loadMap()->testsOfFile('tests/PhoneTest.php'));
    $describedTests = array_keys($testRedundancy->loadMap()->testsOfFile('tests/DescribedPhoneTest.php'));
    sort($describedTests);

    expect($chunks->getArrayCopy())->toBe([['tests']])
        ->and($mappedTests)->toContain('tests/PhoneTest.php :: it normalizes a phone number › (\'733?382412\', \'733382412\')')
        ->and($describedTests)->toBe([
            'tests/DescribedPhoneTest.php :: it keeps an empty phone number',
            'tests/DescribedPhoneTest.php :: it normalizes 733?382412',
        ]);

    removeDirectory($project);
});

it('takes the changed test files from git', function (): void {
    $project = gitRepository();
    mkdir($project . '/tests');
    file_put_contents($project . '/tests/NewTest.php', '<?php');
    file_put_contents($project . '/tests/helper.php', '<?php');
    mkdir($project . '/vendor/bin', recursive: true);
    touch($project . '/vendor/bin/phpunit');

    expect(TestRedundancy::forProject($project, processes: null)->testFiles([], 'master'))->toBe(['tests/NewTest.php'])
        ->and(TestRedundancy::forProject($project, processes: null)->testFiles([], baseRef: null))->toBe(['tests/NewTest.php']);

    removeDirectory($project);
});

it('ignores lines outside the configured source paths', function (): void {
    $project = temporaryDirectory();
    new Filesystem()->mirror(fixturePath('pest'), $project);
    file_put_contents($project . '/test-redundancy.json', (string) json_encode([
        'source' => ['lib'],
        'runner' => dirname(__DIR__, 2) . '/vendor/bin/pest',
    ]));

    $reports = TestRedundancy::forProject($project, processes: null)->analyse(['tests/CalculatorTest.php']);

    expect($reports[0]->testCases)->toBe(5)
        ->and($reports[0]->coveredLines)->toBe(0)
        ->and($reports[0]->candidates)->toBe([])
        ->and($reports[0]->testsWithoutSourceLines)->toBe([
            'it adds two numbers',
            'it adds one and two',
            'it divides two numbers',
            'it rejects a division by zero',
            'it adds zero',
        ]);

    removeDirectory($project);
});
