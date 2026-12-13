<?php

declare(strict_types=1);

namespace RunAsRoot\Seeder\Test\Integration\Console\Command;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use RunAsRoot\Seeder\Console\Command\SeedCommand;
use RunAsRoot\Seeder\Console\Command\SeedCleanCommand;
use RunAsRoot\Seeder\Console\Command\SeedStatusCommand;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * End-to-end smoke test: spins the db:seed command against a real Magento
 * install, verifies exit 0, and checks row counts grew as expected.
 *
 * Products are generated as `product.simple`: the weighted subtype pick is not
 * reproducible in a full Magento install (core code draws from the same
 * mt_rand() state as Faker, e.g. once per stored product image), and a vanilla
 * install cannot build every subtype (configurable needs color/size options).
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
final class SeedCommandSmokeTest extends TestCase
{
    public function test_preflight_and_run_cleanup_preserve_unrelated_customers(): void
    {
        $objects = Bootstrap::getObjectManager();
        $seed = new CommandTester($objects->create(SeedCommand::class));
        $clean = new CommandTester($objects->create(SeedCleanCommand::class));
        $status = new CommandTester($objects->create(SeedStatusCommand::class));
        $read = static function (?string $run = null) use ($status): array {
            $options = ['--format' => 'json'];
            if ($run !== null) {
                $options['--run'] = $run;
            }
            self::assertSame(0, $status->execute($options));
            return json_decode($status->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        };
        $before = $read();
        $ids = [];
        foreach ([61, 62] as $number) {
            self::assertSame(0, $seed->execute(['--generate' => 'customer:2', '--seed' => (string) $number]));
            self::assertSame(1, preg_match('/Run ID: ([a-f0-9]{32})/', $seed->getDisplay(), $matches));
            $ids[] = $matches[1];
        }
        $after = $read();
        self::assertSame($before['total']['customer'] + 4, $after['total']['customer']);
        self::assertSame(2, $read($ids[0])['generated']['customer']);

        foreach (['customer:typo', 'customer:1,order.invalid:1', 'customer:1,missing:1'] as $entry) {
            self::assertNotSame(0, $seed->execute(['--generate' => $entry, '--fresh' => true]));
            self::assertSame($after, $read());
        }
        self::assertSame(0, $seed->execute(['--generate' => 'order:8', '--dry-run' => true, '--fresh' => true]));
        self::assertStringContainsString('category: 1 (dependency)', $seed->getDisplay());
        self::assertStringContainsString('Customers (all accounts): ' . $after['total']['customer'], $seed->getDisplay());
        self::assertSame(0, $clean->execute(['--run' => $ids[0], '--dry-run' => true]));
        self::assertSame($after, $read());

        self::assertSame(0, $clean->execute(['--run' => $ids[0]]));
        self::assertSame(0, $read($ids[0])['generated']['customer']);
        self::assertSame(2, $read($ids[1])['generated']['customer']);
        self::assertSame(0, $clean->execute(['--run' => $ids[1]]));
        self::assertSame($before, $read());
    }

    public function test_generates_customers_and_products_deterministically(): void
    {
        $objectManager = Bootstrap::getObjectManager();

        $customerRepo = $objectManager->create(CustomerRepositoryInterface::class);
        $productRepo = $objectManager->create(ProductRepositoryInterface::class);
        $searchCriteria = $objectManager->create(SearchCriteriaBuilder::class)->create();

        $customersBefore = $customerRepo->getList($searchCriteria)->getTotalCount();
        $productsBefore = $productRepo->getList($searchCriteria)->getTotalCount();

        $command = $objectManager->create(SeedCommand::class);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([
            '--generate' => 'customer:5,product.simple:5',
            '--seed' => '42',
        ]);

        self::assertSame(
            0,
            $exitCode,
            "db:seed exited non-zero. Output:\n" . $tester->getDisplay()
        );

        $customersAfter = $customerRepo->getList($searchCriteria)->getTotalCount();
        $productsAfter = $productRepo->getList($searchCriteria)->getTotalCount();

        self::assertSame(
            $customersBefore + 5,
            $customersAfter,
            'Expected 5 new customers from --generate=customer:5'
        );
        self::assertGreaterThanOrEqual(
            $productsBefore + 5,
            $productsAfter,
            'Expected at least 5 new products from --generate=product.simple:5'
        );
    }
}
