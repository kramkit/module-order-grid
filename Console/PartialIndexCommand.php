<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Console;

use KramKit\OrderGrid\Model\Partial\Manager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class PartialIndexCommand extends Command
{
    /**
     * @param Manager $manager Index manager.
     */
    public function __construct(private readonly Manager $manager)
    {
        parent::__construct('kramkit:order-grid:partial-index');
    }

    /**
     * Configure the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setDescription('Inspect or maintain the optional partial-shipment index.')
            ->addArgument('action', InputArgument::OPTIONAL, 'status, build, rebuild, refresh, or disable', 'status')
            ->addOption('batches', null, InputOption::VALUE_REQUIRED, 'Maximum batches to process (1 to 100000).');
    }

    /**
     * Run the selected action.
     *
     * @param InputInterface $input Command input.
     * @param OutputInterface $output Command output.
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = $input->getArgument('action');
        if (!in_array($action, ['status', 'build', 'rebuild', 'refresh', 'disable'], true)) {
            $output->writeln('<error>Choose status, build, rebuild, refresh, or disable.</error>');
            return self::INVALID;
        }

        $rawBatches = $input->getOption('batches');
        $batches = null;
        if ($rawBatches !== null) {
            if (!in_array($action, ['build', 'rebuild', 'refresh'], true)
                || !preg_match('/\A[0-9]{1,6}\z/', $rawBatches)
                || (int) $rawBatches < 1 || (int) $rawBatches > 100000
            ) {
                $output->writeln(
                    '<error>--batches requires a number from 1 to 100000 with build, rebuild, or refresh.</error>'
                );
                return self::INVALID;
            }
            $batches = (int) $rawBatches;
        }

        try {
            $summary = match ($action) {
                'status' => $this->manager->status(),
                'build' => $this->manager->build(false, $batches),
                'rebuild' => $this->manager->build(true, $batches),
                'refresh' => $this->manager->refresh($batches),
                'disable' => $this->manager->disable(),
            };
            foreach ($summary as $key => $value) {
                $output->writeln(OutputFormatter::escape((string) $key . ': ' . (string) $value));
            }
            return self::SUCCESS;
        } catch (\Throwable $exception) {
            $output->writeln('<error>Partial index failed: '
                . OutputFormatter::escape($exception->getMessage()) . '</error>');
            return self::FAILURE;
        }
    }
}
