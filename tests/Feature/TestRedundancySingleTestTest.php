<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Analysis\FileReport;
use Pekral\TestRedundancy\Coverage\CoverageBaseline;
use Pekral\TestRedundancy\TestRedundancy;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @return array<string, string>
 */
function singleTestFiles(): array
{
    return [
        'DatasetTest' => <<<'PHP'
            it('adds a dataset row', function (int $first): void {
                touch(__DIR__ . '/../markers/dataset');

                expect((new Calculator())->add($first, 1))->toBe($first + 1);
            })->with(['five' => [5]]);
            PHP,
        'PairTest' => <<<'PHP'
            it('adds', function (): void {
                expect((new Calculator())->add(1, 2))->toBe(3);
            });

            it('adds again', function (): void {
                expect((new Calculator())->add(1, 2))->toBe(3);
            });

            it('divides', function (): void {
                expect((new Calculator())->divide(6, 3))->toBe(2.0);
            });
            PHP,
        'SingleTest' => <<<'PHP'
            it('divides once', function (): void {
                touch(__DIR__ . '/../markers/single');

                expect((new Calculator())->divide(8, 2))->toBe(4.0);
            });
            PHP,
    ];
}

function singleTestProject(): string
{
    $project = gitRepository();
    new Filesystem()->mirror(fixturePath('pest'), $project, options: ['override' => true]);
    new Filesystem()->remove([$project . '/tests', $project . '/build']);
    mkdir($project . '/tests');
    mkdir($project . '/markers');
    file_put_contents($project . '/test-redundancy.json', (string) json_encode([
        'runner' => dirname(__DIR__, 2) . '/vendor/bin/pest',
        'source' => ['src'],
    ]));

    foreach (singleTestFiles() as $name => $tests) {
        file_put_contents($project . '/tests/' . $name . '.php', <<<PHP
            <?php

            declare(strict_types = 1);

            require_once __DIR__ . '/../src/Calculator.php';

            use Fixture\Pest\Calculator;

            {$tests}
            PHP);
    }

    return $project;
}

it('skips a test file with a single test case from the coverage run without changing the candidates', function (): void {
    $project = singleTestProject();
    $testFiles = ['tests/DatasetTest.php', 'tests/PairTest.php', 'tests/SingleTest.php'];
    $withoutSingle = TestRedundancy::forProject($project, processes: 2)
        ->analyse(['tests/DatasetTest.php', 'tests/PairTest.php']);
    unlink($project . '/markers/dataset');

    $reports = TestRedundancy::forProject($project, processes: 2)->analyse($testFiles);

    expect(is_file($project . '/markers/single'))->toBeFalse()
        ->and(is_file($project . '/markers/dataset'))->toBeTrue()
        ->and(array_map(fn (FileReport $report): string => $report->testFile, $reports))->toBe($testFiles)
        ->and(array_map(fn (FileReport $report): bool => $report->skipped, $reports))->toBe([false, false, true])
        ->and($reports[2])->toEqual(FileReport::skipped('tests/SingleTest.php'))
        ->and($reports[2]->testCases)->toBe(1)
        ->and($reports[2]->candidates)->toBe([])
        ->and(candidatesOf($reports))->toBe(candidatesOf($withoutSingle))
        ->and(candidatesOf($reports))->toHaveCount(1)
        ->and(CoverageBaseline::load($project . '/.test-redundancy/baseline.json')->testFiles)->toBe($testFiles)
        ->and(array_keys(decodedJson((string) file_get_contents($project . '/.test-redundancy/durations.json'))))
        ->toEqualCanonicalizing(['tests/DatasetTest.php', 'tests/PairTest.php']);
});

it('keeps verify working for every file that had candidates when a single-test file is skipped', function (): void {
    $project = singleTestProject();
    $testRedundancy = TestRedundancy::forProject($project, processes: 2);
    $testRedundancy->analyse(['tests/DatasetTest.php', 'tests/PairTest.php', 'tests/SingleTest.php']);
    $pair = (string) file_get_contents($project . '/tests/PairTest.php');
    $withoutDivides = (string) preg_replace("/\n\nit\\('divides'.*?\\}\\);\$/s", '', $pair);
    $withoutAddsAgain = (string) preg_replace("/it\\('adds again'.*?\\}\\);\n\n/s", '', $pair);

    $untouched = $testRedundancy->verify();
    file_put_contents($project . '/tests/PairTest.php', $withoutDivides);
    $coveredBySkippedFile = $testRedundancy->verify();
    file_put_contents($project . '/tests/PairTest.php', $withoutAddsAgain);
    $candidateRemoved = $testRedundancy->verify();
    file_put_contents($project . '/tests/PairTest.php', $pair);
    unlink($project . '/tests/SingleTest.php');
    $skippedFileDeleted = $testRedundancy->verify();
    file_put_contents($project . '/tests/PairTest.php', $withoutDivides);
    $coverageDropped = $testRedundancy->verify();

    expect($untouched->isOk())->toBeTrue()
        ->and($untouched->baselineLines)->toBe(3)
        ->and($coveredBySkippedFile->isOk())->toBeTrue()
        ->and($coveredBySkippedFile->lostLines)->toBe([])
        ->and($candidateRemoved->isOk())->toBeTrue()
        ->and($candidateRemoved->lostLines)->toBe([])
        ->and($skippedFileDeleted->isOk())->toBeTrue()
        ->and($skippedFileDeleted->missingTestFiles)->toBe(['tests/SingleTest.php'])
        ->and($skippedFileDeleted->lostLines)->toBe([])
        ->and($coverageDropped->isOk())->toBeFalse()
        ->and($coverageDropped->lostLines)->toHaveCount(2)
        ->and($coverageDropped->missingTestFiles)->toBe(['tests/SingleTest.php']);
});

it('runs a skipped test file in verify and stores it without lines when every test file has a single test case', function (): void {
    $project = singleTestProject();
    $testRedundancy = TestRedundancy::forProject($project, processes: 2);

    $reports = $testRedundancy->analyse(['tests/SingleTest.php']);
    $markerAfterAnalyse = is_file($project . '/markers/single');
    $verification = $testRedundancy->verify();

    expect($markerAfterAnalyse)->toBeFalse()
        ->and($reports)->toEqual([FileReport::skipped('tests/SingleTest.php')])
        ->and(CoverageBaseline::load($project . '/.test-redundancy/baseline.json')->testFiles)->toBe(['tests/SingleTest.php'])
        ->and(is_file($project . '/markers/single'))->toBeTrue()
        ->and($verification->isOk())->toBeTrue()
        ->and($verification->baselineLines)->toBe(0);
});

it('runs a test file with a single test case when it is compared across files', function (): void {
    $project = singleTestProject();
    runIn($project, ['git', 'add', '.']);
    runIn($project, ['git', 'commit', '--quiet', '-m', 'fixture']);
    $testRedundancy = TestRedundancy::forProject($project, processes: 2);

    $testRedundancy->buildMap(['tests/PairTest.php', 'tests/SingleTest.php'], static function (): void {
    });
    $reports = $testRedundancy->analyseAcross(['tests/SingleTest.php'], $testRedundancy->loadMap());

    expect(is_file($project . '/markers/single'))->toBeTrue()
        ->and($reports[0]->skipped)->toBeFalse()
        ->and(candidatesOf($reports))->toBe(['tests/SingleTest.php :: it divides once' => 'review']);
});
