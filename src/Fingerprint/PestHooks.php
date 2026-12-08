<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Fingerprint;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Expression;

final class PestHooks
{

    /**
     * @param array<\PhpParser\Node\Stmt> $statements
     * @return list<\PhpParser\Node>
     */
    public static function calls(array $statements, string $function): array
    {
        $calls = [];

        foreach ($statements as $statement) {
            if ($statement instanceof Expression && self::isRootedIn($statement->expr, [$function])) {
                $calls[] = $statement->expr;
            }
        }

        return $calls;
    }

    /**
     * @param list<string> $functions
     */
    public static function isRootedIn(Node $expression, array $functions): bool
    {
        while ($expression instanceof MethodCall) {
            $expression = $expression->var;
        }

        return $expression instanceof FuncCall
            && $expression->name instanceof Name
            && in_array($expression->name->toLowerString(), $functions, strict: true);
    }

}
