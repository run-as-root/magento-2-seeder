<?php

declare(strict_types=1);

namespace RunAsRoot\Seeder\Console\Command;

use RunAsRoot\Seeder\Service\SeedInventory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SeedStatusCommand extends Command
{
    public function __construct(private readonly SeedInventory $inventory)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('db:seed:status')
            ->setDescription('Show generated counts alongside database totals')
            ->addOption('run', null, InputOption::VALUE_REQUIRED, 'Limit generated counts to a specific run ID')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'table or json', 'table');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        $run = $input->getOption('run');
        if (!in_array($format, ['table', 'json'], true)) {
            throw new \InvalidArgumentException('Choose --format=table or --format=json.');
        }
        if ($run !== null && !preg_match('/^[a-f0-9]{32}$/D', $run)) {
            throw new \InvalidArgumentException('Invalid run ID.');
        }

        $generated = $this->inventory->generated($run);
        $totals = $this->inventory->totals();
        if ($format === 'json') {
            $output->writeln(json_encode([
                'run' => $run,
                'generated' => $generated,
                'total' => $totals,
            ], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return Command::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['Entity', 'Generated', 'Database total']);
        foreach ($totals as $type => $total) {
            $table->addRow([$type, $generated[$type], $total]);
        }
        $table->render();

        return Command::SUCCESS;
    }
}
