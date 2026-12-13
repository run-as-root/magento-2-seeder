<?php

declare(strict_types=1);

namespace RunAsRoot\Seeder\Test\Unit\Console\Command;

use PHPUnit\Framework\TestCase;
use RunAsRoot\Seeder\Console\Command\SeedStatusCommand;
use RunAsRoot\Seeder\Service\SeedInventory;
use Symfony\Component\Console\Tester\CommandTester;

final class SeedStatusCommandTest extends TestCase
{
    public function test_generated_counts_are_separate_from_database_totals(): void
    {
        $inventory = $this->createMock(SeedInventory::class);
        $inventory->expects($this->once())->method('generated')->with(null)->willReturn([
            'customer' => 3,
            'wishlist' => 2,
            'cart_rule' => 1,
            'newsletter_subscriber' => 2,
        ]);
        $inventory->method('totals')->willReturn([
            'customer' => 42,
            'wishlist' => 7,
            'cart_rule' => 8,
            'newsletter_subscriber' => 12,
        ]);
        $tester = new CommandTester(new SeedStatusCommand($inventory));
        self::assertSame(0, $tester->execute([]));
        foreach (['Generated', 'Database total', '42', 'customer', 'wishlist', 'cart_rule', 'newsletter_subscriber'] as $label) {
            self::assertStringContainsString($label, $tester->getDisplay());
        }
    }

    public function test_json_can_filter_generated_rows_by_run(): void
    {
        $id = str_repeat('a', 32);
        $inventory = $this->createMock(SeedInventory::class);
        $inventory->expects($this->once())->method('generated')->with($id)->willReturn(['customer' => 3]);
        $inventory->method('totals')->willReturn(['customer' => 5]);
        $tester = new CommandTester(new SeedStatusCommand($inventory));
        self::assertSame(0, $tester->execute(['--run' => $id, '--format' => 'json']));
        self::assertSame(
            ['run' => $id, 'generated' => ['customer' => 3], 'total' => ['customer' => 5]],
            json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)
        );
    }
}
