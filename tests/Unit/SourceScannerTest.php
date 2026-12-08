<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Slow\Cause;
use Pekral\TestRedundancy\Slow\Finding;
use Pekral\TestRedundancy\Slow\SourceScanner;

/**
 * @return array<string, list<\Pekral\TestRedundancy\Slow\Finding>>
 */
function scanSource(string $source): array
{
    $file = temporaryDirectory() . '/SampleTest.php';
    file_put_contents($file, "<?php\n\ndeclare(strict_types = 1);\n\n" . $source);

    return SourceScanner::scan($file);
}

/**
 * @param list<\Pekral\TestRedundancy\Slow\Finding> $findings
 * @return list<string>
 */
function causesOf(array $findings): array
{
    return array_values(array_unique(array_map(static fn (Finding $finding): string => $finding->cause->value, $findings)));
}

it('names the cause of a statement in the body of a Pest test', function (string $statement, string $cause): void {
    $findings = scanSource("it('works', function (): void {\n    {$statement}\n});\n")['it works'] ?? [];

    expect(causesOf($findings))->toBe([$cause]);
})->with([
    'a database reset by a command' => ['Artisan::call(\'migrate:fresh\');', 'storage-reset'],
    'a database reset by a test helper' => ['$this->artisan(\'db:wipe\');', 'storage-reset'],
    'a DNS lookup' => ['gethostbyname(\'example.com\');', 'network'],
    'a namespaced call of sleep' => ['\\usleep(1000);', 'real-wait'],
    'a read of a remote URL' => ['file_get_contents(\'https://example.com/data.json\');', 'network'],
    'a socket' => ['fsockopen(\'example.com\', 80);', 'network'],
    'a write in a do while' => ['do { $model->persist(); } while (--$count > 0);', 'single-record-writes'],
    'a write in a for' => ['for ($number = 0; $number < 3; $number++) { $repository->save($number); }', 'single-record-writes'],
    'a write in a foreach' => ['foreach ([1, 2, 3] as $number) { User::factory()->create(); }', 'single-record-writes'],
    'a write in an array_map' => ['array_map(static fn (int $id) => User::create([\'id\' => $id]), [1, 2]);', 'single-record-writes'],
    'a write in an each' => ['collect([1, 2])->each(function (int $id): void { $this->users->firstOrCreate($id); });', 'single-record-writes'],
    'a write in a while' => ['while ($row = next($rows)) { DB::table("users")->insert($row); }', 'single-record-writes'],
    'sleep' => ['sleep(1);', 'real-wait'],
    'usleep' => ['usleep(200000);', 'real-wait'],
]);

it('names no cause for a statement that is not slow by itself', function (string $statement): void {
    $findings = scanSource("it('works', function (): void {\n    {$statement}\n});\n")['it works'] ?? [];

    expect($findings)->toBe([]);
})->with([
    'a call of a variable function' => ['$callable(1);'],
    'a construction in the body' => ['new Calculator();'],
    'a container call in the body' => ['app(Calculator::class);'],
    'a first-class callable' => ['$names = array_map(...);'],
    'a loop without a write' => ['foreach ([1, 2] as $number) { $total += $number; }'],
    'an array of a string that is not a command' => ['expect([\'migrate\' => \'migrate:status\'])->toBeArray();'],
    'an iteration that passes a closure without a write' => ['array_map(static fn (string $name): string => strtoupper($name), [\'a\']);'],
    'an iteration without a closure' => ['array_map(\'strtoupper\', [\'a\']);'],
    'a read of a local file' => ['file_get_contents(__DIR__ . \'/data.json\');'],
    'a read of a local path' => ['file_get_contents(\'/tmp/data.json\');'],
    'a resource call in the body' => ['mkdir(\'/tmp/folder\');'],
    'one write outside a loop' => ['User::factory()->create();'],
]);

it('names the cause of a statement in the beforeEach hook of a Pest file', function (string $statement, string $cause): void {
    $source = "beforeEach(function (): void {\n    {$statement}\n});\n\nit('works', function (): void {\n    expect(1)->toBe(1);\n});\n";

    expect(causesOf(scanSource($source)['it works'] ?? []))->toBe([$cause]);
})->with([
    'a database connection' => ['$this->pdo = new PDO(\'sqlite::memory:\');', 'external-resource'],
    'a folder' => ['mkdir(\'/tmp/folder\');', 'external-resource'],
    'an object' => ['$this->calculator = new Calculator();', 'heavy-setup'],
    'a process' => ['$this->server = new Process([\'php\', \'-S\', \'localhost:8000\']);', 'external-resource'],
    'a record in a loop' => ['foreach ([1, 2] as $number) { $this->repository->save($number); }', 'single-record-writes'],
    'a resolved service' => ['$this->service = resolve(Service::class);', 'heavy-setup'],
    'a service from the container' => ['$this->service = app(Service::class);', 'heavy-setup'],
    'a shell command' => ['shell_exec(\'docker compose up -d\');', 'external-resource'],
    'a wait' => ['usleep(100000);', 'real-wait'],
]);

it('does not read an anonymous class or a class in a variable in a hook as a construction', function (): void {
    $source = "beforeEach(function (): void {\n    \$this->object = new class {};\n    \$this->other = new \$class();\n});\n\n"
        . "it('works', function (): void {\n    expect(1)->toBe(1);\n});\n";

    expect(scanSource($source)['it works'] ?? [])->toBe([]);
});

it('reads only the beforeEach hook of the top level of a Pest file', function (): void {
    $source = "describe('group', function (): void {\n    beforeEach(function (): void {\n        \$this->calculator = new Calculator();\n"
        . "    });\n\n    it('works', function (): void {\n        expect(1)->toBe(1);\n    });\n});\n";

    expect(scanSource($source))->toBe(['`group` → it works' => []]);
});

it('names a database reset by the DatabaseMigrations trait in a Pest file', function (string $uses): void {
    $source = "{$uses}\n\nit('works', function (): void {\n    expect(1)->toBe(1);\n});\n";

    $findings = scanSource($source)['it works'] ?? [];

    expect(causesOf($findings))->toBe(['storage-reset'])
        ->and($findings[0]->evidence)->toContain('DatabaseMigrations migrates the database again before every test')->toContain('line 5');
})->with([
    'a qualified name in uses' => ['uses(Illuminate\\Foundation\\Testing\\DatabaseMigrations::class)->in(\'Feature\');'],
    'uses' => ['uses(DatabaseMigrations::class);'],
]);

it('does not read another trait, a constant or a class in a variable as the DatabaseMigrations trait', function (): void {
    $source = "uses(RefreshDatabase::class, \$other::class);\n\nit('works', function (): void {\n    expect(Foo::BAR)->toBe(1);\n});\n";

    expect(scanSource($source)['it works'] ?? [])->toBe([]);
});

it('records the line of the evidence and names each statement once', function (): void {
    $source = "it('works', function (): void {\n    foreach ([1, 2] as \$number) {\n        foreach ([3] as \$other) {\n"
        . "            User::create();\n        }\n    }\n});\n";

    $findings = scanSource($source)['it works'] ?? [];

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->cause)->toBe(Cause::SingleRecordWrites)
        ->and($findings[0]->evidence)->toBe('test body, line 8: a record write runs once for each pass of a loop');
});

it('scans a test without a closure and a test of a dataset under the name without the row', function (): void {
    $source = "it('has no body');\n\nit('adds', function (int \$number): void {\n    usleep(\$number);\n})->with([1, 2]);\n";

    $scan = scanSource($source);

    expect($scan['it has no body'])->toBe([])
        ->and(causesOf($scan['it adds']))->toBe(['real-wait']);
});

it('names the cause of a statement in a PHPUnit class', function (): void {
    $source = <<<'PHP'
        namespace Sample;

        use Illuminate\Foundation\Testing\DatabaseMigrations;
        use PHPUnit\Framework\Attributes\Test;
        use PHPUnit\Framework\TestCase;

        final class SampleTest extends TestCase
        {
            use DatabaseMigrations;

            protected function setUp(): void
            {
                $this->calculator = new Calculator();
            }

            public function testWaits(): void
            {
                sleep(1);
            }

            #[Test]
            public function waitsToo(): void
            {
                gethostbyname('example.com');
            }

            public function helper(): void
            {
                sleep(5);
            }
        }
        PHP;

    $scan = scanSource($source);

    expect(array_keys($scan))->toBe(['testWaits', 'waitsToo'])
        ->and(causesOf($scan['testWaits']))->toBe(['storage-reset', 'real-wait', 'heavy-setup'])
        ->and(causesOf($scan['waitsToo']))->toBe(['storage-reset', 'network', 'heavy-setup']);
});

it('returns nothing for a file that is missing or does not parse', function (): void {
    $file = temporaryDirectory() . '/BrokenTest.php';
    file_put_contents($file, '<?php it(');

    expect(SourceScanner::scan(temporaryDirectory() . '/MissingTest.php'))->toBe([])
        ->and(SourceScanner::scan($file))->toBe([]);
});

it('marks the findings of the hook and the trait as paid by every test, the findings of the body as paid by one (#238)', function (): void {
    $source = "uses(DatabaseMigrations::class);\n\nbeforeEach(function (): void {\n    gethostbyname('example.com');\n});\n\n"
        . "it('works', function (): void {\n    usleep(1000);\n});\n";

    $findings = scanSource($source)['it works'] ?? [];

    expect(array_map(static fn (Finding $finding): array => [$finding->cause, $finding->shared], $findings))->toBe([
        [Cause::StorageReset, true],
        [Cause::RealWait, false],
        [Cause::Network, true],
    ]);
});
