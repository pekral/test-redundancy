<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Console;

use Symfony\Component\Console\Input\InputInterface;

final class ProcessesOption
{

    public static function of(InputInterface $input): ?int
    {
        $processes = $input->getOption('processes');

        return is_numeric($processes) ? (int) $processes : null;
    }

}
