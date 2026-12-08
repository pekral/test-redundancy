<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Slow;

use ArrayObject;
use Pekral\TestRedundancy\Fingerprint\ContractFingerprints;
use Pekral\TestRedundancy\Fingerprint\TestNodes;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;

final class SourceScanner
{

    private const array WAITS = ['sleep', 'usleep', 'time_nanosleep', 'time_sleep_until'];

    private const array NETWORK_CALLS = [
        'fsockopen', 'pfsockopen', 'stream_socket_client', 'socket_connect', 'curl_exec', 'curl_multi_exec',
        'gethostbyname', 'gethostbynamel', 'gethostbyaddr', 'dns_get_record', 'checkdnsrr', 'getmxrr',
    ];

    private const array URL_READERS = ['file_get_contents', 'fopen', 'copy', 'readfile', 'file', 'get_headers'];

    private const string REMOTE_URL = '~^(?:https?|ftps?)://~i';

    private const string RESET_COMMAND = '~^(?:migrate:(?:fresh|refresh|reset)|db:wipe)$~';

    private const string RESET_TRAIT = 'DatabaseMigrations';

    private const array RECORD_WRITES = [
        'create', 'createone', 'forcecreate', 'save', 'insert', 'insertgetid', 'persist', 'firstorcreate', 'updateorcreate',
    ];

    private const array REPEATING_CALLS = ['each', 'times', 'map', 'array_map', 'array_walk'];

    private const array RESOURCE_CLASSES = ['pdo', 'redis', 'memcached', 'mysqli', 'process'];

    private const array PROCESS_CALLS = ['proc_open', 'popen', 'shell_exec', 'exec', 'passthru', 'system'];

    private const array RESOURCE_CALLS = [...self::PROCESS_CALLS, 'mkdir', 'tempnam', 'tmpfile'];

    private const array INDIRECT_CALLS = ['call_user_func', 'call_user_func_array'];

    private const int HELPER_DEPTH = 5;

    private const array CONTAINER_CALLS = ['app', 'resolve'];

    /**
     * @return array<string, list<\Pekral\TestRedundancy\Slow\Finding>>
     */
    public static function scan(string $testFile, SharedHelpers $helpers): array
    {
        return array_map(static fn (TestNodes $nodes): array => self::of($nodes, $helpers), ContractFingerprints::sources($testFile));
    }

    /**
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private static function of(TestNodes $nodes, SharedHelpers $helpers): array
    {
        return [
            ...self::resetTraits($nodes->uses),
            ...self::inNodes($nodes->body, 'test body', inHook: false, helpers: $helpers),
            ...self::inNodes($nodes->setUp, 'per-test hook (setUp or beforeEach)', inHook: true, helpers: $helpers),
        ];
    }

    /**
     * @param array<\PhpParser\Node> $uses
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private static function resetTraits(array $uses): array
    {
        $findings = [];

        foreach (new NodeFinder()->find($uses, static fn (): bool => true) as $node) {
            $names = match (true) {
                $node instanceof TraitUse => $node->traits,
                $node instanceof ClassConstFetch => [$node->class],
                default => [],
            };

            foreach ($names as $name) {
                if ($name instanceof Name && $name->getLast() === self::RESET_TRAIT) {
                    $findings[] = new Finding(Cause::StorageReset, sprintf(
                        'file, line %d: %s migrates the database again before every test; RefreshDatabase migrates once per run.',
                        $node->getStartLine(),
                        self::RESET_TRAIT,
                    ));
                }
            }
        }

        return $findings;
    }

    /**
     * @param array<\PhpParser\Node> $nodes
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private static function inNodes(array $nodes, string $where, bool $inHook, SharedHelpers $helpers): array
    {
        $findings = [];

        foreach (new NodeFinder()->find($nodes, static fn (): bool => true) as $node) {
            $findings = [...$findings, ...self::describe($node, $inHook)];
        }

        $evidence = [];

        foreach ([...$findings, ...self::calledHelpers($nodes, $helpers)] as $finding) {
            $evidence[$finding->evidence] = new Finding($finding->cause, $where . ', ' . $finding->evidence);
        }

        return array_values($evidence);
    }

    /**
     * @param array<\PhpParser\Node> $nodes
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private static function calledHelpers(array $nodes, SharedHelpers $helpers): array
    {
        $level = [];

        foreach (new NodeFinder()->findInstanceOf($nodes, FuncCall::class) as $call) {
            $helper = self::helperOf($call, $helpers);

            if ($helper instanceof Function_) {
                $level[$helper->name->toLowerString()] ??= [$call->getStartLine(), $helper, []];
            }
        }

        return self::inLevel(array_values($level), $helpers, new ArrayObject(array_fill_keys(array_keys($level), value: true)));
    }

    /**
     * @param list<array{int, \PhpParser\Node\Stmt\Function_, list<string>}> $level
     * @param \ArrayObject<string, bool> $read
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private static function inLevel(array $level, SharedHelpers $helpers, ArrayObject $read): array
    {
        $findings = [];
        $next = [];

        foreach ($level as [$line, $helper, $path]) {
            $path = [...$path, $helper->name->toString() . '()'];

            foreach (self::inHelper($helper, $helpers, $path, $read) as $finding) {
                $findings[] = new Finding($finding->cause, sprintf('line %d: %s', $line, $finding->evidence));
            }

            foreach (self::unreadCallees($helper, $helpers, $path, $read) as $callee) {
                $read[$callee->name->toLowerString()] = true;
                $next[] = [$line, $callee, $path];
            }
        }

        return $next === [] ? $findings : [...$findings, ...self::inLevel($next, $helpers, $read)];
    }

    /**
     * @param list<string> $path
     * @param \ArrayObject<string, bool> $read
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private static function inHelper(Function_ $helper, SharedHelpers $helpers, array $path, ArrayObject $read): array
    {
        $where = implode(' → ', $path) . ' in tests/Pest.php, ';
        $findings = [];

        foreach (new NodeFinder()->find($helper->stmts, static fn (): bool => true) as $node) {
            $tooDeep = self::unreadHelper($node, $helpers, $read) instanceof Function_ && count($path) >= self::HELPER_DEPTH;
            $own = [...self::describe($node, inHook: false), ...self::processStarts($node), ...self::unread($node, $tooDeep)];

            foreach ($own as $finding) {
                $findings[] = new Finding($finding->cause, $where . $finding->evidence);
            }
        }

        return $findings;
    }

    /**
     * @param list<string> $path
     * @param \ArrayObject<string, bool> $read
     * @return list<\PhpParser\Node\Stmt\Function_>
     */
    private static function unreadCallees(Function_ $helper, SharedHelpers $helpers, array $path, ArrayObject $read): array
    {
        $callees = [];

        foreach (new NodeFinder()->find($helper->stmts, static fn (): bool => true) as $node) {
            $callee = count($path) < self::HELPER_DEPTH ? self::unreadHelper($node, $helpers, $read) : null;
            $callees[$callee?->name->toLowerString() ?? ''] = $callee;
        }

        return array_values(array_filter($callees));
    }

    /**
     * @param \ArrayObject<string, bool> $read
     */
    private static function unreadHelper(Node $node, SharedHelpers $helpers, ArrayObject $read): ?Function_
    {
        $helper = $node instanceof FuncCall ? self::helperOf($node, $helpers) : null;

        return $helper instanceof Function_ && !isset($read[$helper->name->toLowerString()]) ? $helper : null;
    }

    /**
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private static function unread(Node $node, bool $tooDeep): array
    {
        $name = $node instanceof FuncCall ? self::nameOf($node) : null;
        $reason = match (true) {
            $tooDeep => sprintf('calls nest deeper than %d functions', self::HELPER_DEPTH),
            $node instanceof Include_ => 'includes a file',
            $node instanceof Eval_ => 'evaluates code',
            $node instanceof FuncCall && !$node->name instanceof Name => 'calls a function through a variable',
            in_array($name, self::INDIRECT_CALLS, strict: true) => sprintf('calls a function through %s()', $name),
            default => null,
        };

        return $reason === null ? [] : [self::finding(Cause::Unclassified, $node, $reason . ', which the report does not read')];
    }

    /**
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private static function processStarts(Node $node): array
    {
        $name = $node instanceof FuncCall ? self::nameOf($node) : null;
        $label = match (true) {
            $node instanceof New_ && self::isProcessClass($node) => 'new Process()',
            in_array($name, self::PROCESS_CALLS, strict: true) => sprintf('%s()', $name),
            default => null,
        };

        return $label === null ? [] : [self::finding(Cause::ExternalResource, $node, $label . ' starts a process')];
    }

    private static function isProcessClass(New_ $new): bool
    {
        return $new->class instanceof Name && strtolower($new->class->getLast()) === 'process';
    }

    private static function helperOf(FuncCall $call, SharedHelpers $helpers): ?Function_
    {
        return $call->name instanceof Name && count($call->name->getParts()) === 1 ? $helpers->find($call->name->getFirst()) : null;
    }

    /**
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private static function describe(Node $node, bool $inHook): array
    {
        return match (true) {
            $node instanceof String_ => preg_match(self::RESET_COMMAND, $node->value) === 1
                ? [self::finding(Cause::StorageReset, $node, sprintf('the command "%s" resets the database', $node->value))]
                : [],
            $node instanceof New_ => $inHook ? self::construction($node) : [],
            $node instanceof For_, $node instanceof Foreach_ => self::writesIn($node->stmts),
            $node instanceof While_, $node instanceof Do_ => self::writesIn($node->stmts),
            $node instanceof CallLike => self::callFindings($node, $inHook),
            default => [],
        };
    }

    /**
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private static function callFindings(CallLike $call, bool $inHook): array
    {
        $name = self::nameOf($call);

        if ($name === null) {
            return [];
        }

        $findings = in_array($name, self::REPEATING_CALLS, strict: true) ? self::writesIn(self::closuresOf($call)) : [];

        return $call instanceof FuncCall ? [...$findings, ...self::functionFindings($call, $name, $inHook)] : $findings;
    }

    /**
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private static function functionFindings(FuncCall $call, string $name, bool $inHook): array
    {
        $cause = match (true) {
            in_array($name, self::WAITS, strict: true) => Cause::RealWait,
            in_array($name, self::NETWORK_CALLS, strict: true), self::readsRemoteUrl($call, $name) => Cause::Network,
            $inHook && in_array($name, self::RESOURCE_CALLS, strict: true) => Cause::ExternalResource,
            $inHook && in_array($name, self::CONTAINER_CALLS, strict: true) => Cause::HeavySetup,
            default => null,
        };

        return $cause === null ? [] : [self::finding($cause, $call, sprintf('%s() %s', $name, self::meaning($cause)))];
    }

    /**
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private static function construction(New_ $new): array
    {
        if (!$new->class instanceof Name) {
            return [];
        }

        $isResource = in_array($new->class->toLowerString(), self::RESOURCE_CLASSES, strict: true);
        $cause = $isResource ? Cause::ExternalResource : Cause::HeavySetup;

        return [self::finding($cause, $new, sprintf('new %s() %s', $new->class->toString(), self::meaning($cause)))];
    }

    /**
     * @param \PhpParser\Node|array<\PhpParser\Node> $nodes
     * @return list<\Pekral\TestRedundancy\Slow\Finding>
     */
    private static function writesIn(Node|array $nodes): array
    {
        $writes = new NodeFinder()->find(
            $nodes,
            static fn (Node $node): bool => $node instanceof CallLike
                && !$node instanceof FuncCall
                && in_array(self::nameOf($node), self::RECORD_WRITES, strict: true),
        );

        return array_values(array_map(
            static fn (Node $write): Finding => self::finding(
                Cause::SingleRecordWrites,
                $write,
                'a record write runs once for each pass of a loop',
            ),
            $writes,
        ));
    }

    /**
     * @return list<\PhpParser\Node>
     */
    private static function closuresOf(CallLike $call): array
    {
        $closures = [];

        foreach ($call->getRawArgs() as $argument) {
            if ($argument instanceof Arg && ($argument->value instanceof Closure || $argument->value instanceof ArrowFunction)) {
                $closures[] = $argument->value;
            }
        }

        return $closures;
    }

    private static function readsRemoteUrl(FuncCall $call, string $name): bool
    {
        $first = $call->getRawArgs()[0] ?? null;

        return in_array($name, self::URL_READERS, strict: true)
            && $first instanceof Arg
            && $first->value instanceof String_
            && preg_match(self::REMOTE_URL, $first->value->value) === 1;
    }

    private static function nameOf(CallLike $call): ?string
    {
        return match (true) {
            $call instanceof FuncCall && $call->name instanceof Name => $call->name->toLowerString(),
            ($call instanceof MethodCall || $call instanceof StaticCall || $call instanceof NullsafeMethodCall)
                && $call->name instanceof Identifier => $call->name->toLowerString(),
            default => null,
        };
    }

    private static function meaning(Cause $cause): string
    {
        return match ($cause) {
            Cause::RealWait => 'waits for real time',
            Cause::Network => 'reaches the network',
            Cause::ExternalResource => 'creates an external resource for each test',
            default => 'builds an object or a dependency graph for each test',
        };
    }

    private static function finding(Cause $cause, Node $node, string $text): Finding
    {
        return new Finding($cause, sprintf('line %d: %s', $node->getStartLine(), $text));
    }

}
