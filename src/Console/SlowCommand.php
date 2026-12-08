<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Console;

use InvalidArgumentException;
use Pekral\TestRedundancy\Slow\DurationSource;
use Pekral\TestRedundancy\TestRedundancy;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'slow', description: 'Rank the slowest tests and files of one run, name the cause of each slow test and propose a fix')]
final class SlowCommand extends Command
{

    public function __construct(private readonly string $projectRoot)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('paths', InputArgument::IS_ARRAY, 'Test files or directories to run', ['tests'])
            ->addOption('threshold', mode: InputOption::VALUE_REQUIRED, description: 'Seconds from which a test is slow', default: '1')
            ->addOption('top', mode: InputOption::VALUE_REQUIRED, description: 'Tests and files to list; 0 lists all', default: '20')
            ->addOption(
                'durations',
                mode: InputOption::VALUE_REQUIRED,
                description: 'Run that times the tests: coverage, or plain (no coverage driver, a second run for redundancy)',
                default: 'coverage',
            )
            ->addOption('format', mode: InputOption::VALUE_REQUIRED, description: 'Output: json (for AI agents) or text', default: 'json')
            ->addOption('processes', mode: InputOption::VALUE_REQUIRED, description: 'Parallel processes; overrides "processes"')
            ->addOption('pretty', mode: InputOption::VALUE_NONE, description: 'Indent the JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $threshold = $input->getOption('threshold');
        $top = $input->getOption('top');

        if (!is_numeric($threshold) || (float) $threshold < 0 || !is_numeric($top) || (int) $top < 0) {
            throw new InvalidArgumentException('"--threshold" and "--top" must be numbers that are not negative.');
        }

        $source = $input->getOption('durations');
        $durations = is_string($source) ? DurationSource::tryFrom($source) : null;

        if (!$durations instanceof DurationSource) {
            throw new InvalidArgumentException('"--durations" must be "coverage" or "plain".');
        }

        $testRedundancy = TestRedundancy::forProject($this->projectRoot, ProcessesOption::of($input));
        /** @var list<string> $paths */
        $paths = $input->getArgument('paths');
        $testFiles = $testRedundancy->testFiles($paths, baseRef: null);

        if ($testFiles === []) {
            $io->getErrorStyle()->note('No test file to run.');
        }

        $report = $testRedundancy->slow($testFiles, (float) $threshold, (int) $top, $durations);
        $printer = new ReportPrinter($io);

        $input->getOption('format') === 'text'
            ? $printer->printSlowText($report)
            : $printer->printJson($report, $input->getOption('pretty') === true);

        return $report->failedTests === 0 ? self::SUCCESS : self::FAILURE;
    }

}
