<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

function fixturePath(string $fixture): string
{
    return __DIR__ . '/Fixtures/' . $fixture;
}

function temporaryDirectory(): string
{
    $directory = Path::canonicalize(__DIR__ . '/../build/tmp/project' . bin2hex(random_bytes(6)));
    new Filesystem()->mkdir($directory);
    register_shutdown_function(removeDirectory(...), $directory);

    return $directory;
}

function removeDirectory(string $directory): void
{
    new Filesystem()->remove($directory);
}

/**
 * @param list<string> $command
 */
function runIn(string $directory, array $command): string
{
    return new Process($command, $directory)->mustRun()->getOutput();
}

/**
 * @param \Closure(): string $build
 */
function copyOfTemplate(string $name, Closure $build): string
{
    /** @var array<string, string> $templates */
    static $templates = [];

    $templates[$name] ??= $build();
    $directory = temporaryDirectory();
    new Filesystem()->mirror($templates[$name], $directory);

    return $directory;
}

function gitRepository(): string
{
    return copyOfTemplate('git', static function (): string {
        $directory = temporaryDirectory();
        runIn($directory, ['git', 'init', '--quiet', '--initial-branch=master']);
        runIn($directory, ['git', 'config', 'user.email', 'test@example.com']);
        runIn($directory, ['git', 'config', 'user.name', 'Test']);
        runIn($directory, ['git', 'config', 'maintenance.auto', 'false']);
        file_put_contents($directory . '/README.md', 'readme');
        runIn($directory, ['git', 'add', '.']);
        runIn($directory, ['git', 'commit', '--quiet', '-m', 'initial']);

        return $directory;
    });
}

function command(string $projectRoot, string $name): CommandTester
{
    return new CommandTester(new Application($projectRoot)->find($name));
}

function pestProject(): string
{
    return copyOfTemplate('pest', static function (): string {
        $project = gitRepository();
        new Filesystem()->mirror(fixturePath('pest'), $project, options: ['override' => true]);
        removeDirectory($project . '/build');
        removeDirectory($project . '/.test-redundancy');
        file_put_contents($project . '/test-redundancy.json', (string) json_encode([
            'map' => 'build/coverage-map.json.gz',
            'runner' => Path::canonicalize(__DIR__ . '/../vendor/bin/pest'),
            'source' => ['src'],
        ]));
        runIn($project, ['git', 'add', '.']);
        runIn($project, ['git', 'commit', '--quiet', '-m', 'fixture']);

        return $project;
    });
}

function valueAt(mixed $data, string $path): mixed
{
    foreach (explode('.', $path) as $segment) {
        if (!is_array($data) || !array_key_exists($segment, $data)) {
            return null;
        }

        $data = $data[$segment];
    }

    return $data;
}

/**
 * @return array<string, mixed>
 */
function decodedJson(string $json): array
{
    $decoded = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
    $result = [];

    foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
        $result[(string) $key] = $value;
    }

    return $result;
}

function warmCacheProject(): string
{
    $project = pestProject();
    file_put_contents($project . '/tests/Pest.php', "<?php\n\ndeclare(strict_types = 1);\n");
    file_put_contents($project . '/tests/WarmCacheTest.php', <<<'PHP'
        <?php

        declare(strict_types = 1);

        require_once __DIR__ . '/../src/Calculator.php';

        use Fixture\Pest\Calculator;

        it('reads a warm cache', function (): void {
            $cacheMarker = __DIR__ . '/../warm-cache';

            if (!is_file($cacheMarker)) {
                touch($cacheMarker);
                expect(fn (): float => (new Calculator())->divide(1, 0))->toThrow(InvalidArgumentException::class);
            }

            expect(is_file($cacheMarker))->toBeTrue();
        });

        it('adds beside the warm cache', function (): void {
            expect((new Calculator())->add(1, 1))->toBe(2);
        });
        PHP);

    return $project;
}

function failingTestProject(): string
{
    $project = pestProject();
    file_put_contents($project . '/tests/CalculatorTest.php', <<<'PHP'


        it('adds one and one', function (): void {
            expect((new Calculator())->add(1, 1))->toBe(3);
        });
        PHP, FILE_APPEND);

    return $project;
}

function coverageReportProject(): string
{
    $project = pestProject();
    $configuration = (string) file_get_contents($project . '/phpunit.xml');
    file_put_contents($project . '/phpunit.xml', str_replace(
        '</phpunit>',
        '<coverage><report><clover outputFile="clover-from-xml.xml"/><html outputDirectory="html-from-xml"/></report></coverage></phpunit>',
        $configuration,
    ));

    return $project;
}

/**
 * @param list<\Pekral\TestRedundancy\Analysis\FileReport> $reports
 * @return array<string, string>
 */
function candidatesOf(array $reports): array
{
    $candidates = [];

    foreach ($reports as $report) {
        foreach ($report->candidates as $candidate) {
            $candidates[$candidate->testKey] = $candidate->action()->value;
        }
    }

    return $candidates;
}
