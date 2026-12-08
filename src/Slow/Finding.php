<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Slow;

final readonly class Finding
{

    public function __construct(public Cause $cause, public string $evidence, public bool $shared = false)
    {
    }

}
