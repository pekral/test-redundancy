<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Slow;

enum DurationSource: string
{

    case Coverage = 'coverage';

    case Plain = 'plain';

    public function description(): string
    {
        return match ($this) {
            self::Coverage => 'a run with the coverage driver, so every duration includes its overhead',
            self::Plain => 'a run without the coverage driver',
        };
    }

    public function workflowNote(): string
    {
        return match ($this) {
            self::Coverage => 'Every duration includes the overhead of the coverage driver. Compare tests with each other. '
                . 'Run slow with --durations=plain to take the durations from a run that has no such overhead.',
            self::Plain => 'Every duration comes from a run without the coverage driver. '
                . 'The redundancy comes from a second run with the coverage driver, so its time is not in the report.',
        };
    }

}
