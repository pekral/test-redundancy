<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Fingerprint;

final readonly class TestNodes
{

    /**
     * @param array<\PhpParser\Node> $body
     * @param array<\PhpParser\Node> $setUp
     * @param array<\PhpParser\Node> $uses
     */
    public function __construct(public array $body, public array $setUp, public array $uses)
    {
    }

}
