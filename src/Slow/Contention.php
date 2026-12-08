<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Slow;

enum Contention: string
{

    case Affected = 'affected';
    case Alone = 'alone';
    case Unproven = 'unproven';

    public function fix(): ?string
    {
        return match ($this) {
            self::Affected => 'No fix of the test body is proposed: another process ran while the test ran, '
                . 'and the run has no time of the test alone. Settle it with the step in "confirmWith".',
            self::Alone, self::Unproven => null,
        };
    }

    public function confirmWith(): ?string
    {
        return match ($this) {
            self::Affected => 'Run the test alone, with the filter option of the runner, and compare its time with the time in the report. '
                . 'When the time falls well below the threshold, contention explains it and the test needs no change. '
                . 'When it stays slow, the test has a cause of its own: run it alone under a profiler (Xdebug profiler or SPX).',
            self::Alone, self::Unproven => null,
        };
    }

}
