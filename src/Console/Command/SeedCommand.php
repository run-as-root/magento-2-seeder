<?php

declare(strict_types=1);

namespace RunAsRoot\Seeder\Console\Command;

use RunAsRoot\Seeder\Service\GenerateRunConfig;
use RunAsRoot\Seeder\Service\SeedInventory;
use RunAsRoot\Seeder\Service\GenerateRunner;
use RunAsRoot\Seeder\Service\ProgressReporter;
use RunAsRoot\Seeder\Service\SeederRunConfig;
use RunAsRoot\Seeder\Service\SeederRunner;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Registry;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SeedCommand extends Command
{
    public function __construct(
        private readonly State $appState,
        private readonly SeederRunner $runner,
        private readonly GenerateRunner $generateRunner,
        private readonly Registry $registry,
        private readonly ProgressReporter $progressReporter,
        private readonly ?SeedInventory $inventory = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('db:seed');
        $this->setDescription('Seed the database with test data');

        $this->addOption(
            'only',
            null,
            InputOption::VALUE_REQUIRED,
            'Only run specific seeder types (comma-separated, e.g. customer,order)'
        );
        $this->addOption(
            'exclude',
            null,
            InputOption::VALUE_REQUIRED,
            'Exclude specific seeder types (comma-separated, e.g. cms)'
        );
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview a generation plan without writing');
        $this->addOption(
            'fresh',
            null,
            InputOption::VALUE_NONE,
            'Clean existing entity data before seeding'
        );
        $this->addOption(
            'stop-on-error',
            null,
            InputOption::VALUE_NONE,
            'Stop execution on first seeder error'
        );
        $this->addOption(
            'generate',
            null,
            InputOption::VALUE_REQUIRED,
            'Generate fake data (e.g. order:1000,customer:500)'
        );
        $this->addOption(
            'locale',
            null,
            InputOption::VALUE_REQUIRED,
            'Faker locale (default: en_US)',
            'en_US'
        );
        $this->addOption(
            'seed',
            null,
            InputOption::VALUE_REQUIRED,
            'Faker seed for deterministic generation'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->appState->setAreaCode(Area::AREA_ADMINHTML);
        } catch (LocalizedException) {
            // Area code already set
        }

        if ($this->registry->registry('isSecureArea') === null) {
            $this->registry->register('isSecureArea', true);
        }

        $generateOption = $input->getOption('generate');
        if ($generateOption !== null) {
            try {
                return $this->executeGenerate($input, $output);
            } catch (\InvalidArgumentException $exception) {
                $output->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
                return Command::FAILURE;
            }
        }
        if ($input->getOption('dry-run')) {
            $output->writeln('<error>Use --dry-run with --generate. File seeders can execute arbitrary code.</error>');
            return Command::FAILURE;
        }

        $config = new SeederRunConfig(
            only: $this->parseCommaSeparated($input->getOption('only')),
            exclude: $this->parseCommaSeparated($input->getOption('exclude')),
            fresh: (bool) $input->getOption('fresh'),
            stopOnError: (bool) $input->getOption('stop-on-error'),
        );

        if ($config->fresh) {
            $output->writeln('<comment>Fresh mode: checking seeders before cleanup...</comment>');
        }

        try {
            $results = $this->runner->run($config, $this->progressReporter->asCallable());
        } catch (\InvalidArgumentException $exception) {
            $output->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        } finally {
            $this->progressReporter->finish();
        }

        if ($results === []) {
            $output->writeln('<comment>No seeders found in dev/seeders/</comment>');
            $output->writeln('<info>Run bin/magento db:seed:make to scaffold one.</info>');

            return Command::SUCCESS;
        }

        $hasError = false;
        foreach ($results as $result) {
            if ($result['success']) {
                $output->writeln(sprintf('<info>Seeding %s... done</info>', $result['type']));
            } else {
                $hasError = true;
                $output->writeln(sprintf(
                    '<error>Seeding %s... failed: %s</error>',
                    $result['type'],
                    $result['error'] ?? 'Unknown error'
                ));
            }
        }

        $successCount = count(array_filter($results, static fn (array $r): bool => $r['success']));
        $output->writeln('');
        $output->writeln(sprintf('Done. %d seeder(s) completed.', $successCount));

        return $hasError ? Command::FAILURE : Command::SUCCESS;
    }

    private function executeGenerate(InputInterface $input, OutputInterface $output): int
    {
        $counts = $this->parseGenerateCounts($input->getOption('generate'));
        $config = new GenerateRunConfig(
            counts: $counts,
            locale: $input->getOption('locale') ?? 'en_US',
            seed: $input->getOption('seed') !== null ? (int) $input->getOption('seed') : null,
            fresh: (bool) $input->getOption('fresh'),
            stopOnError: (bool) $input->getOption('stop-on-error'),
        );

        if ($input->getOption('dry-run')) {
            $plan = $this->generateRunner->plan($config);
            $output->writeln('Dry run. No records will be changed.');
            foreach ($plan as $type => $count) {
                $source = isset($counts[$type]) ? 'requested' : 'dependency';
                $output->writeln(sprintf('  %s: %d (%s)', $type, $count, $source));
            }
            if ($config->fresh && $this->inventory !== null) {
                $output->writeln('Cleanup before generation (direct rows, excluding cascades):');
                $types = array_map(static fn (string $key): string => explode('.', $key, 2)[0], array_keys($plan));
                foreach (array_reverse(array_unique($types)) as $type) {
                    foreach ($this->inventory->cleanupScope($type) as $scope => $rows) {
                        $output->writeln(sprintf('  %s: %s', $scope, $rows));
                    }
                }
            }
            return Command::SUCCESS;
        }

        $output->writeln(sprintf('Run ID: %s', $config->runId));
        $output->writeln(sprintf('<comment>Generating with locale: %s</comment>', $config->locale));
        try {
            $results = $this->generateRunner->run($config, $this->progressReporter->asCallable());
        } finally {
            $this->progressReporter->finish();
        }

        $hasError = false;
        foreach ($results as $result) {
            if ($result['success']) {
                $output->writeln(sprintf('<info>Generated %d %s(s)... done</info>', $result['count'], $result['type']));
                continue;
            }

            $hasError = true;
            $output->writeln(sprintf(
                '<error>Generated %d/%d %s(s), %d failed: %s</error>',
                $result['count'],
                $result['count'] + ($result['failed'] ?? 0),
                $result['type'],
                $result['failed'] ?? 0,
                $result['error'] ?? 'Unknown error'
            ));
        }

        $totalCount = array_sum(array_column($results, 'count'));
        $totalFailed = array_sum(array_map(static fn (array $r): int => $r['failed'] ?? 0, $results));
        $output->writeln('');
        if ($hasError) {
            $output->writeln(sprintf(
                '<error>Done with errors. %d entities generated, %d failed. See var/log for details.</error>',
                $totalCount,
                $totalFailed
            ));
        } else {
            $output->writeln(sprintf('Done. %d entities generated.', $totalCount));
        }

        return $hasError ? Command::FAILURE : Command::SUCCESS;
    }

    /** @return array<string, int> */
    private function parseGenerateCounts(string $value): array
    {
        $counts = [];
        foreach (explode(',', $value) as $pair) {
            $parts = array_map('trim', explode(':', $pair));
            if (count($parts) !== 2 || $parts[0] === '' || !ctype_digit($parts[1])) {
                throw new \InvalidArgumentException('Each --generate entry must be type:count with a positive integer.');
            }
            [$type, $rawCount] = $parts;
            $count = filter_var(ltrim($rawCount, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($count === false || isset($counts[$type])) {
                throw new \InvalidArgumentException("Invalid count or duplicate type in --generate: {$type}");
            }
            $counts[$type] = $count;
        }

        return $counts;
    }

    /** @return string[] */
    private function parseCommaSeparated(?string $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        return array_map('trim', explode(',', $value));
    }
}
