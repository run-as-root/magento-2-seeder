<?php

declare(strict_types=1);

namespace RunAsRoot\Seeder\Test\Unit\Service;

use RunAsRoot\Seeder\Api\DataGeneratorInterface;
use RunAsRoot\Seeder\Api\EntityHandlerInterface;
use RunAsRoot\Seeder\Api\SubtypeAwareInterface;
use RunAsRoot\Seeder\Faker\Provider\CommerceProviderFactory;
use RunAsRoot\Seeder\Service\DataGeneratorPool;
use RunAsRoot\Seeder\Service\DependencyResolver;
use RunAsRoot\Seeder\Service\EntityHandlerPool;
use RunAsRoot\Seeder\Service\FakerFactory;
use RunAsRoot\Seeder\Service\GeneratedDataRegistry;
use RunAsRoot\Seeder\Service\GenerateRunConfig;
use RunAsRoot\Seeder\Service\GenerateRunner;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;

final class GenerateRunnerTest extends TestCase
{
    public function test_generates_and_creates_entities_via_handlers(): void
    {
        $generator = $this->createMock(DataGeneratorInterface::class);
        $generator->method('getType')->willReturn('customer');
        $generator->method('getOrder')->willReturn(30);
        $generator->method('getDependencies')->willReturn([]);
        $generator->expects($this->exactly(3))
            ->method('generate')
            ->willReturnOnConsecutiveCalls(
                ['email' => 'a@test.com'],
                ['email' => 'b@test.com'],
                ['email' => 'c@test.com'],
            );

        $handler = $this->createMock(EntityHandlerInterface::class);
        $handler->expects($this->exactly(3))->method('create');

        $genPool = new DataGeneratorPool(['customer' => $generator]);
        $handlerPool = new EntityHandlerPool(['customer' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            new GeneratedDataRegistry(),
            $this->createMock(LoggerInterface::class),
        );

        $config = new GenerateRunConfig(counts: ['customer' => 3]);
        $results = $runner->run($config);

        $this->assertCount(1, $results);
        $this->assertSame('customer', $results[0]['type']);
        $this->assertTrue($results[0]['success']);
        $this->assertSame(3, $results[0]['count']);
    }

    public function test_fresh_cleans_before_generating(): void
    {
        $generator = $this->createMock(DataGeneratorInterface::class);
        $generator->method('getType')->willReturn('customer');
        $generator->method('getOrder')->willReturn(30);
        $generator->method('getDependencies')->willReturn([]);
        $generator->method('generate')->willReturn(['email' => 'a@test.com']);

        $handler = $this->createMock(EntityHandlerInterface::class);
        $handler->expects($this->once())->method('clean');

        $genPool = new DataGeneratorPool(['customer' => $generator]);
        $handlerPool = new EntityHandlerPool(['customer' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            new GeneratedDataRegistry(),
            $this->createMock(LoggerInterface::class),
        );

        $config = new GenerateRunConfig(counts: ['customer' => 1], fresh: true);
        $runner->run($config);
    }

    public function test_registers_generated_data_in_registry(): void
    {
        $registry = new GeneratedDataRegistry();
        $data = ['email' => 'a@test.com', 'firstname' => 'John'];

        $generator = $this->createMock(DataGeneratorInterface::class);
        $generator->method('getType')->willReturn('customer');
        $generator->method('getOrder')->willReturn(30);
        $generator->method('getDependencies')->willReturn([]);
        $generator->method('generate')->willReturn($data);

        $handler = $this->createMock(EntityHandlerInterface::class);

        $genPool = new DataGeneratorPool(['customer' => $generator]);
        $handlerPool = new EntityHandlerPool(['customer' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            $registry,
            $this->createMock(LoggerInterface::class),
        );

        $config = new GenerateRunConfig(counts: ['customer' => 1]);
        $runner->run($config);

        $stored = $registry->getAll('customer');
        $this->assertCount(1, $stored);
        $this->assertSame('a@test.com', $stored[0]['email']);
    }

    public function test_stores_handler_returned_id_in_registry(): void
    {
        $registry = new GeneratedDataRegistry();

        $generator = $this->createMock(DataGeneratorInterface::class);
        $generator->method('getType')->willReturn('category');
        $generator->method('getOrder')->willReturn(10);
        $generator->method('getDependencies')->willReturn([]);
        $generator->method('generate')->willReturn(['name' => 'Home & Garden']);

        $handler = $this->createMock(EntityHandlerInterface::class);
        $handler->method('create')->willReturn(42);

        $genPool = new DataGeneratorPool(['category' => $generator]);
        $handlerPool = new EntityHandlerPool(['category' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            $registry,
            $this->createMock(LoggerInterface::class),
        );

        $runner->run(new GenerateRunConfig(counts: ['category' => 1]));

        $stored = $registry->getAll('category');
        $this->assertCount(1, $stored);
        $this->assertSame(42, $stored[0]['id'], 'Handler-returned id must be stored in registry so later generators can reference it');
        $this->assertSame('Home & Garden', $stored[0]['name']);
    }

    public function test_all_iterations_failing_reports_failure_even_without_stop_on_error(): void
    {
        $generator = $this->createMock(DataGeneratorInterface::class);
        $generator->method('getType')->willReturn('customer');
        $generator->method('getOrder')->willReturn(30);
        $generator->method('getDependencies')->willReturn([]);
        $generator->method('generate')->willReturn(['email' => 'a@test.com']);

        $handler = $this->createMock(EntityHandlerInterface::class);
        $handler->method('create')->willThrowException(new \RuntimeException('invalid phone'));

        $genPool = new DataGeneratorPool(['customer' => $generator]);
        $handlerPool = new EntityHandlerPool(['customer' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            new GeneratedDataRegistry(),
            $this->createMock(LoggerInterface::class),
        );

        $config = new GenerateRunConfig(counts: ['customer' => 3]);
        $results = $runner->run($config);

        $this->assertFalse($results[0]['success'], 'All-failed run must report success=false');
        $this->assertSame(0, $results[0]['count']);
        $this->assertSame(3, $results[0]['failed']);
        $this->assertSame('invalid phone', $results[0]['error']);
    }

    public function test_partial_failure_reports_failed_count(): void
    {
        $generator = $this->createMock(DataGeneratorInterface::class);
        $generator->method('getType')->willReturn('customer');
        $generator->method('getOrder')->willReturn(30);
        $generator->method('getDependencies')->willReturn([]);
        $generator->method('generate')->willReturn(['email' => 'a@test.com']);

        $handler = $this->createMock(EntityHandlerInterface::class);
        $calls = 0;
        $handler->method('create')->willReturnCallback(function () use (&$calls): int {
            $calls++;
            if ($calls === 2) {
                throw new \RuntimeException('boom');
            }

            return $calls;
        });

        $genPool = new DataGeneratorPool(['customer' => $generator]);
        $handlerPool = new EntityHandlerPool(['customer' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            new GeneratedDataRegistry(),
            $this->createMock(LoggerInterface::class),
        );

        $config = new GenerateRunConfig(counts: ['customer' => 3]);
        $results = $runner->run($config);

        $this->assertFalse($results[0]['success']);
        $this->assertSame(2, $results[0]['count']);
        $this->assertSame(1, $results[0]['failed']);
    }

    public function test_stop_on_error_halts_generation(): void
    {
        $generator = $this->createMock(DataGeneratorInterface::class);
        $generator->method('getType')->willReturn('customer');
        $generator->method('getOrder')->willReturn(30);
        $generator->method('getDependencies')->willReturn([]);
        $generator->method('generate')->willReturn(['email' => 'a@test.com']);

        $handler = $this->createMock(EntityHandlerInterface::class);
        $handler->method('create')->willThrowException(new \RuntimeException('DB error'));

        $genPool = new DataGeneratorPool(['customer' => $generator]);
        $handlerPool = new EntityHandlerPool(['customer' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            new GeneratedDataRegistry(),
            $this->createMock(LoggerInterface::class),
        );

        $config = new GenerateRunConfig(counts: ['customer' => 5], stopOnError: true);
        $results = $runner->run($config);

        $this->assertFalse($results[0]['success']);
    }

    public function test_runner_forces_subtype_on_dotted_key_via_setter(): void
    {
        $generator = $this->createMock(SubtypeAwareDataGeneratorStub::class);
        $generator->method('getType')->willReturn('product');
        $generator->method('getOrder')->willReturn(20);
        $generator->method('getDependencies')->willReturn([]);
        $generator->method('generate')->willReturn(['sku' => 'SEED-1']);

        $calls = [];
        $generator->expects($this->exactly(4))
            ->method('setForcedSubtype')
            ->willReturnCallback(function (?string $subtype) use (&$calls): void {
                $calls[] = $subtype;
            });

        $handler = $this->createMock(EntityHandlerInterface::class);
        $handler->expects($this->exactly(3))->method('create');

        $genPool = new DataGeneratorPool(['product' => $generator]);
        $handlerPool = new EntityHandlerPool(['product' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            new GeneratedDataRegistry(),
            $this->createMock(LoggerInterface::class),
        );

        $config = new GenerateRunConfig(counts: ['product.bundle' => 3]);
        $results = $runner->run($config);

        $this->assertSame(['bundle', null, 'bundle', null], $calls);
        $this->assertSame('product.bundle', $results[0]['type']);
        $this->assertTrue($results[0]['success']);
        $this->assertSame(3, $results[0]['count']);
    }

    public function test_runner_does_not_call_setter_on_plain_type(): void
    {
        $generator = $this->createMock(SubtypeAwareDataGeneratorStub::class);
        $generator->method('getType')->willReturn('product');
        $generator->method('getOrder')->willReturn(20);
        $generator->method('getDependencies')->willReturn([]);
        $generator->method('generate')->willReturn(['sku' => 'SEED-1']);

        $generator->expects($this->never())->method('setForcedSubtype');

        $handler = $this->createMock(EntityHandlerInterface::class);
        $handler->expects($this->exactly(3))->method('create');

        $genPool = new DataGeneratorPool(['product' => $generator]);
        $handlerPool = new EntityHandlerPool(['product' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            new GeneratedDataRegistry(),
            $this->createMock(LoggerInterface::class),
        );

        $config = new GenerateRunConfig(counts: ['product' => 3]);
        $runner->run($config);
    }

    public function test_runner_invokes_progress_callback(): void
    {
        $generator = $this->createMock(DataGeneratorInterface::class);
        $generator->method('getType')->willReturn('customer');
        $generator->method('getOrder')->willReturn(30);
        $generator->method('getDependencies')->willReturn([]);
        $generator->method('generate')->willReturn(['email' => 'a@test.com']);

        $handler = $this->createMock(EntityHandlerInterface::class);

        $genPool = new DataGeneratorPool(['customer' => $generator]);
        $handlerPool = new EntityHandlerPool(['customer' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            new GeneratedDataRegistry(),
            $this->createMock(LoggerInterface::class),
        );

        $calls = [];
        $runner->run(
            new GenerateRunConfig(counts: ['customer' => 3]),
            function (string $type, int $done, int $total) use (&$calls): void {
                $calls[] = [$type, $done, $total];
            }
        );

        $this->assertSame(
            [['customer', 1, 3], ['customer', 2, 3], ['customer', 3, 3]],
            $calls
        );
    }

    public function test_runner_invokes_progress_callback_on_failed_iterations(): void
    {
        $generator = $this->createMock(DataGeneratorInterface::class);
        $generator->method('getType')->willReturn('customer');
        $generator->method('getOrder')->willReturn(30);
        $generator->method('getDependencies')->willReturn([]);
        $generator->method('generate')->willReturn(['email' => 'a@test.com']);

        $handler = $this->createMock(EntityHandlerInterface::class);
        $handler->method('create')->willThrowException(new \RuntimeException('boom'));

        $genPool = new DataGeneratorPool(['customer' => $generator]);
        $handlerPool = new EntityHandlerPool(['customer' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            new GeneratedDataRegistry(),
            $this->createMock(LoggerInterface::class),
        );

        $calls = [];
        $runner->run(
            new GenerateRunConfig(counts: ['customer' => 2]),
            function (string $type, int $done, int $total) use (&$calls): void {
                $calls[] = [$type, $done, $total];
            }
        );

        $this->assertSame(
            [['customer', 1, 2], ['customer', 2, 2]],
            $calls,
            'Progress callback must be invoked after every iteration, including failures'
        );
    }

    public function test_invalid_requested_or_inferred_type_never_cleans_valid_entries(): void
    {
        $handler = $this->createMock(EntityHandlerInterface::class);
        $handler->expects($this->never())->method('clean');
        $handler->expects($this->never())->method('create');
        $customer = $this->createMock(DataGeneratorInterface::class);
        $customer->method('getDependencies')->willReturn([]);
        $dependent = $this->createMock(DataGeneratorInterface::class);
        $dependent->method('getDependencies')->willReturn(['missing']);
        $dependent->method('getDependencyCount')->willReturn(1);
        $pool = new DataGeneratorPool(['customer' => $customer, 'dependent' => $dependent]);
        $runner = new GenerateRunner(
            $pool,
            new EntityHandlerPool(['customer' => $handler, 'dependent' => $handler]),
            new DependencyResolver($pool),
            new FakerFactory(),
            new GeneratedDataRegistry(),
            new \Psr\Log\NullLogger(),
        );

        foreach (['customer.unknown' => 1, 'unknown' => 1, 'dependent' => 1, 'customer' => 0] as $type => $count) {
            try {
                $runner->run(new GenerateRunConfig([$type => $count] + ['customer' => 2], fresh: true));
                self::fail('Expected plan validation to reject ' . $type);
            } catch (\InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function test_failure_after_committed_batch_removes_pending_rows_and_stops_other_types(): void
    {
        $generator = $this->createMock(DataGeneratorInterface::class);
        $generator->method('getDependencies')->willReturn([]);
        $first = $this->createMock(EntityHandlerInterface::class);
        $second = $this->createMock(EntityHandlerInterface::class);
        $second->expects($this->never())->method('create');
        $attempt = 0;
        $first->method('create')->willReturnCallback(static function () use (&$attempt): int {
            if (++$attempt === 52) {
                throw new \RuntimeException('failed record');
            }
            return $attempt;
        });
        $db = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $db->expects($this->once())->method('commit');
        $db->expects($this->once())->method('rollBack');
        $resource = $this->createMock(\Magento\Framework\App\ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $pool = new DataGeneratorPool(['first' => $generator, 'second' => $generator]);
        $registry = new GeneratedDataRegistry();
        $runner = new GenerateRunner(
            $pool,
            new EntityHandlerPool(['first' => $first, 'second' => $second]),
            new DependencyResolver($pool),
            new FakerFactory(),
            $registry,
            new \Psr\Log\NullLogger(),
            $resource,
        );
        $results = $runner->run(new GenerateRunConfig(['first' => 53, 'second' => 1], stopOnError: true));
        self::assertCount(1, $results);
        self::assertSame(50, $results[0]['count']);
        self::assertSame(2, $results[0]['failed']);
        self::assertSame(range(1, 50), array_column($registry->getAll('first'), 'id'));
    }

    public function test_runner_wraps_iterations_in_transactions(): void
    {
        $generator = $this->createMock(DataGeneratorInterface::class);
        $generator->method('getType')->willReturn('customer');
        $generator->method('getOrder')->willReturn(30);
        $generator->method('getDependencies')->willReturn([]);
        $generator->method('generate')->willReturn(['email' => 'x@y.z']);

        $handler = $this->createMock(EntityHandlerInterface::class);
        $handler->method('create')->willReturn(1);

        $genPool = new DataGeneratorPool(['customer' => $generator]);
        $handlerPool = new EntityHandlerPool(['customer' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $connection = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('commit');
        $connection->expects($this->never())->method('rollBack');

        $resource = $this->createMock(\Magento\Framework\App\ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            new GeneratedDataRegistry(),
            $this->createMock(LoggerInterface::class),
            $resource,
        );

        $runner->run(new GenerateRunConfig(counts: ['customer' => 3]));
    }

    public function test_runner_commits_every_batch_size_iterations(): void
    {
        $generator = $this->createMock(DataGeneratorInterface::class);
        $generator->method('getType')->willReturn('customer');
        $generator->method('getOrder')->willReturn(30);
        $generator->method('getDependencies')->willReturn([]);
        $generator->method('generate')->willReturn(['email' => 'x@y.z']);

        $handler = $this->createMock(EntityHandlerInterface::class);
        $handler->method('create')->willReturn(1);

        $genPool = new DataGeneratorPool(['customer' => $generator]);
        $handlerPool = new EntityHandlerPool(['customer' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $connection = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        // 125 iterations at BATCH_SIZE=50 → 2 intermediate commits + 1 final = 3 commits
        // and 3 beginTransaction calls (initial + 2 after intermediate commits)
        $connection->expects($this->exactly(3))->method('beginTransaction');
        $connection->expects($this->exactly(3))->method('commit');

        $resource = $this->createMock(\Magento\Framework\App\ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            new GeneratedDataRegistry(),
            $this->createMock(LoggerInterface::class),
            $resource,
        );

        $runner->run(new GenerateRunConfig(counts: ['customer' => 125]));
    }

    public function test_runner_rolls_back_on_iteration_exception_and_continues(): void
    {
        $generator = $this->createMock(DataGeneratorInterface::class);
        $generator->method('getType')->willReturn('customer');
        $generator->method('getOrder')->willReturn(30);
        $generator->method('getDependencies')->willReturn([]);
        $generator->method('generate')->willReturn(['email' => 'x@y.z']);

        $handler = $this->createMock(EntityHandlerInterface::class);
        $calls = 0;
        $handler->method('create')->willReturnCallback(function () use (&$calls): int {
            $calls++;
            if ($calls === 2) {
                throw new \RuntimeException('boom');
            }
            return $calls;
        });

        $genPool = new DataGeneratorPool(['customer' => $generator]);
        $handlerPool = new EntityHandlerPool(['customer' => $handler]);
        $resolver = new DependencyResolver($genPool);

        $connection = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connection->expects($this->atLeastOnce())->method('rollBack');
        $connection->expects($this->atLeastOnce())->method('commit');

        $resource = $this->createMock(\Magento\Framework\App\ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);

        $runner = new GenerateRunner(
            $genPool,
            $handlerPool,
            $resolver,
            new FakerFactory(new CommerceProviderFactory()),
            new GeneratedDataRegistry(),
            $this->createMock(LoggerInterface::class),
            $resource,
        );

        $results = $runner->run(new GenerateRunConfig(counts: ['customer' => 5]));

        $this->assertSame(3, $results[0]['count']);
        $this->assertSame(2, $results[0]['failed']);
    }
}

/**
 * Test stub combining DataGeneratorInterface and SubtypeAwareInterface so PHPUnit
 * can build a single mock that satisfies both.
 */
abstract class SubtypeAwareDataGeneratorStub implements DataGeneratorInterface, SubtypeAwareInterface
{
}
