<?php

declare(strict_types = 1);

use Pekral\TestRedundancy\Slow\Cause;
use Pekral\TestRedundancy\Slow\Finding;
use Pekral\TestRedundancy\Slow\SharedHelpers;
use Pekral\TestRedundancy\Slow\SourceScanner;
use PhpParser\Node;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * @return array<string, list<\Pekral\TestRedundancy\Slow\Finding>>
 */
function scanSource(string $source, string $pest = ''): array
{
    $project = temporaryDirectory();
    $file = $project . '/SampleTest.php';
    file_put_contents($file, "<?php\n\ndeclare(strict_types = 1);\n\n" . $source);

    if ($pest !== '') {
        mkdir($project . '/tests');
        file_put_contents($project . '/tests/Pest.php', "<?php\n\ndeclare(strict_types = 1);\n\n" . $pest);
    }

    return SourceScanner::scan($file, SharedHelpers::in($project));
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

    expect(SourceScanner::scan(temporaryDirectory() . '/MissingTest.php', SharedHelpers::in(temporaryDirectory())))->toBe([])
        ->and(SourceScanner::scan($file, SharedHelpers::in(temporaryDirectory())))->toBe([]);
});

function helperTestSource(string $call = 'prepare();'): string
{
    return "it('works', function (): void {\n    {$call}\n});\n";
}

function sevenLevelChain(): string
{
    $pest = '';

    foreach (range(1, 7) as $level) {
        $pest .= sprintf("function level%d(): void\n{\n    %s\n}\n\n", $level, $level < 7 ? 'level' . ($level + 1) . '();' : 'shell_exec(\'git init\');');
    }

    return $pest;
}

it('follows the call of a test into a function of tests/Pest.php and names the cost the function proves (#241)', function (
    string $statement,
    string $cause,
    string $evidence,
): void {
    $findings = scanSource(helperTestSource(), "function prepare(): void\n{\n    {$statement}\n}\n")['it works'] ?? [];

    expect(causesOf($findings))->toBe([$cause])
        ->and($findings)->toHaveCount(1)
        ->and($findings[0]->evidence)->toBe('test body, line 6: prepare() in tests/Pest.php, line 7: ' . $evidence);
})->with([
    'a database reset' => ['Artisan::call(\'migrate:fresh\');', 'storage-reset', 'the command "migrate:fresh" resets the database'],
    'a DNS lookup' => ['gethostbyname(\'example.com\');', 'network', 'gethostbyname() reaches the network'],
    'a process function' => ['shell_exec(\'git init\');', 'external-resource', 'shell_exec() starts a process'],
    'a process object' => ['$process = new Process([\'git\', \'init\']);', 'external-resource', 'new Process() starts a process'],
    'a record written in a loop' => [
        'foreach ([1, 2] as $number) { $repository->save($number); }',
        'single-record-writes',
        'a record write runs once for each pass of a loop',
    ],
    'a wait' => ['usleep(1000);', 'real-wait', 'usleep() waits for real time'],
]);

it('follows a function of tests/Pest.php that another function of the file calls and names the whole path (#241)', function (): void {
    $pest = "function prepare(): void\n{\n    foreach (['a'] as \$name) {\n        inner(\$name);\n    }\n}\n\n"
        . "function inner(string \$name): void\n{\n    run(\$name);\n}\n\n"
        . "function run(string \$name): void\n{\n    \$process = new Process([\$name]);\n}\n";

    $findings = scanSource(helperTestSource(), $pest)['it works'] ?? [];

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->cause)->toBe(Cause::ExternalResource)
        ->and($findings[0]->evidence)->toBe(
            'test body, line 6: prepare() → inner() → run() in tests/Pest.php, line 19: new Process() starts a process',
        );
});

it('follows a function of tests/Pest.php that the beforeEach hook calls and names each function once (#241)', function (): void {
    $source = "beforeEach(function (): void {\n    prepare();\n    PREPARE();\n});\n\nit('works', function (): void {\n    expect(1)->toBe(1);\n});\n";

    $findings = scanSource($source, "function prepare(): void\n{\n    shell_exec('git init');\n}\n")['it works'] ?? [];

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->evidence)->toBe(
            'per-test hook (setUp or beforeEach), line 6: prepare() in tests/Pest.php, line 7: shell_exec() starts a process',
        );
});

it('names no cost for a call that is not a function of tests/Pest.php or has no proven cost (#241)', function (string $call, string $pest): void {
    expect(scanSource(helperTestSource($call), $pest)['it works'] ?? [])->toBe([]);
})->with([
    'a file that does not parse' => ['prepare();', 'function prepare( {'],
    'a function that calls itself' => ['prepare();', 'function prepare(): void { prepare(); }'],
    'a function that the file does not declare' => ['prepare();', 'function other(): void { shell_exec(\'git init\'); }'],
    'a function with a cost that is no proof in a helper' => [
        'prepare();',
        'function prepare(): void { mkdir(\'/tmp/folder\'); $calculator = new Calculator(); }',
    ],
    'a method with the name of a function of the file' => ['$this->prepare();', 'function prepare(): void { shell_exec(\'git init\'); }'],
    'a namespaced function with the name of a function of the file' => ['Other\\prepare();', 'function prepare(): void { shell_exec(\'git init\'); }'],
    'a static call with the name of a function of the file' => ['Setup::prepare();', 'function prepare(): void { shell_exec(\'git init\'); }'],
    'two functions that call each other' => ['prepare();', 'function prepare(): void { inner(); } function inner(): void { prepare(); }'],
]);

it('finds a function declared in a condition or a namespace of tests/Pest.php (#241)', function (): void {
    $pest = "namespace Tests;\n\nif (!function_exists('prepare')) {\n    function prepare(): void\n    {\n        usleep(1);\n    }\n}\n";

    expect(causesOf(scanSource(helperTestSource(), $pest)['it works'] ?? []))->toBe(['real-wait']);
});

it('marks a function of tests/Pest.php as not read when it calls through a variable, a callback, an include or an eval (#241)', function (
    string $statement,
    string $reason,
): void {
    $findings = scanSource(helperTestSource(), "function prepare(): void\n{\n    {$statement}\n}\n")['it works'] ?? [];

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->cause)->toBe(Cause::Unclassified)
        ->and($findings[0]->evidence)->toBe('test body, line 6: prepare() in tests/Pest.php, line 7: ' . $reason . ', which the report does not read');
})->with([
    'a call through a variable' => ['$build();', 'calls a function through a variable'],
    'a call_user_func' => ['call_user_func(\'build\');', 'calls a function through call_user_func()'],
    'a call_user_func_array' => ['\\call_user_func_array(\'build\', []);', 'calls a function through call_user_func_array()'],
    'an eval' => ['eval(\'1;\');', 'evaluates code'],
    'an include' => ['require __DIR__ . \'/helpers.php\';', 'includes a file'],
]);

it('marks a function as not read when the calls nest deeper than five functions of tests/Pest.php (#241)', function (): void {
    $findings = scanSource(helperTestSource('level1();'), sevenLevelChain())['it works'] ?? [];

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->cause)->toBe(Cause::Unclassified)
        ->and($findings[0]->evidence)->toBe(
            'test body, line 6: level1() → level2() → level3() → level4() → level5() in tests/Pest.php, line 27: '
            . 'calls nest deeper than 5 functions, which the report does not read',
        );
});

it('reads a function of tests/Pest.php once for a test that reaches it through two paths (#241)', function (): void {
    $pest = "function prepare(): void\n{\n    left();\n    right();\n}\n\n"
        . "function left(): void\n{\n    wait();\n}\n\n"
        . "function right(): void\n{\n    wait();\n}\n\n"
        . "function wait(): void\n{\n    usleep(1);\n}\n";

    $findings = scanSource(helperTestSource(), $pest)['it works'] ?? [];

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->cause)->toBe(Cause::RealWait)
        ->and($findings[0]->evidence)->toBe('test body, line 6: prepare() → left() → wait() in tests/Pest.php, line 23: usleep() waits for real time');
});

it('reads a function of tests/Pest.php once, at the shortest path, when the test also calls a function that reaches it (#241)', function (): void {
    $pest = "function prepare(): void\n{\n    wait();\n}\n\nfunction wait(): void\n{\n    usleep(1);\n}\n";

    $findings = scanSource(helperTestSource("prepare();\n    wait();"), $pest)['it works'] ?? [];

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->evidence)->toBe('test body, line 7: wait() in tests/Pest.php, line 12: usleep() waits for real time');
});

it('does not mark a function of tests/Pest.php as too deep when the test calls it directly (#241)', function (): void {
    $findings = scanSource(helperTestSource("level1();\n    level6();"), sevenLevelChain())['it works'] ?? [];

    expect(causesOf($findings))->toBe(['external-resource']);
});

it('reads a function of tests/Pest.php at the shortest path whatever the order of the calls in the test (#241)', function (string $calls): void {
    $findings = scanSource(helperTestSource($calls), sevenLevelChain())['it works'] ?? [];

    expect(causesOf($findings))->toBe(['external-resource'])
        ->and($findings)->toHaveCount(1)
        ->and($findings[0]->evidence)->toContain('level5() → level6() → level7() in tests/Pest.php, line 37: shell_exec() starts a process');
})->with([
    'the deep call first' => ["level1();\n    level5();"],
    'the direct call first' => ["level5();\n    level1();"],
]);

it('keeps both the cost and the unread call of a function of tests/Pest.php (#241)', function (): void {
    $findings = scanSource(helperTestSource(), "function prepare(): void\n{\n    shell_exec('git init');\n    \$build();\n}\n")['it works'] ?? [];

    expect(causesOf($findings))->toBe(['external-resource', 'unclassified']);
});

/**
 * @return list<string>
 */
function slowClasses(): array
{
    $paths = glob(dirname(__DIR__, 2) . '/src/Slow/*.php');

    if ($paths === false || $paths === []) {
        throw new RuntimeException('No class found in src/Slow.');
    }

    return array_map(static fn (string $path): string => basename($path, '.php'), $paths);
}

/**
 * @param \Closure(\PhpParser\Node): bool $matches
 * @return list<int>
 */
function slowLinesOf(string $class, Closure $matches): array
{
    $source = file_get_contents(dirname(__DIR__, 2) . '/src/Slow/' . $class . '.php');
    $statements = new ParserFactory()->createForHostVersion()->parse(is_string($source) ? $source : '') ?? [];

    return array_values(array_map(static fn (Node $node): int => $node->getStartLine(), new NodeFinder()->find($statements, $matches)));
}

it('reads the source of the analysed project without evaluating, loading, reflecting or opening it (#241)', function (string $class): void {
    $lines = slowLinesOf($class, static fn (Node $node): bool => $node instanceof Eval_
        || $node instanceof Include_
        || ($node instanceof FuncCall && $node->name instanceof Name && in_array($node->name->toLowerString(), [
            'call_user_func', 'call_user_func_array', 'iterator_to_array', 'constant', 'defined', 'class_exists', 'enum_exists',
            'function_exists', 'get_defined_functions', 'file_get_contents', 'fopen', 'file', 'readfile', 'parse_ini_file',
            'glob', 'scandir', 'opendir',
        ], strict: true))
        || (($node instanceof New_ || $node instanceof StaticCall) && $node->class instanceof Name
            && str_starts_with($node->class->getLast(), 'Reflection')));

    expect($lines)->toBe([]);
})->with(static fn (): array => slowClasses());
