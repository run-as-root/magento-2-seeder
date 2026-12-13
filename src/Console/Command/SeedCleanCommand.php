<?php

declare(strict_types=1);

namespace RunAsRoot\Seeder\Console\Command;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Registry;
use RunAsRoot\Seeder\Service\SeedInventory;
use RunAsRoot\Seeder\Service\SeedRunCleaner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SeedCleanCommand extends Command
{
    public function __construct(
        private readonly State $state,
        private readonly Registry $registry,
        private readonly SeedInventory $inventory,
        private readonly SeedRunCleaner $cleaner,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('db:seed:clean')
            ->setDescription('Remove only the entities created by one generation run')
            ->addOption('run', null, InputOption::VALUE_REQUIRED, 'Run ID from db:seed --generate')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show affected rows without deleting anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $run = (string) $input->getOption('run');
        if (!preg_match('/^[a-f0-9]{32}$/D', $run)) {
            throw new \InvalidArgumentException('Specify a complete --run ID from db:seed --generate.');
        }
        $counts = array_filter($this->inventory->generated($run));
        if (!$counts) {
            $output->writeln('No tracked entities remain for this run.');
            return Command::FAILURE;
        }
        foreach ($counts as $type => $count) {
            $output->writeln(sprintf('%s: %d', $type, $count));
        }
        if ($input->getOption('dry-run')) {
            $output->writeln('Dry run. No records will be changed.');
            return Command::SUCCESS;
        }

        $register = $this->registry->registry('isSecureArea') === null;
        if ($register) {
            $this->registry->register('isSecureArea', true);
        }
        try {
            $this->state->emulateAreaCode(Area::AREA_ADMINHTML, [$this->cleaner, 'clean'], [$run]);
        } finally {
            if ($register) {
                $this->registry->unregister('isSecureArea');
            }
        }
        $output->writeln('Run cleaned.');
        return Command::SUCCESS;
    }
}
