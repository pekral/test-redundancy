<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Slow;

use Pekral\TestRedundancy\Fingerprint\ContractFingerprints;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;

final readonly class SharedHelpers
{

    private const string FILE = 'tests/Pest.php';

    /**
     * @param array<string, \PhpParser\Node\Stmt\Function_> $functions
     */
    private function __construct(private array $functions)
    {
    }

    public static function in(string $projectRoot): self
    {
        $statements = ContractFingerprints::parsedStatements($projectRoot . DIRECTORY_SEPARATOR . self::FILE) ?? [];
        $functions = [];

        foreach (new NodeFinder()->findInstanceOf($statements, Function_::class) as $function) {
            $functions[$function->name->toLowerString()] ??= $function;
        }

        return new self($functions);
    }

    public function find(string $name): ?Function_
    {
        return $this->functions[strtolower($name)] ?? null;
    }

}
