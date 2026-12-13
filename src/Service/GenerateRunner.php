<?php

declare(strict_types=1);

namespace RunAsRoot\Seeder\Service;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;
use RunAsRoot\Seeder\Api\SubtypeAwareInterface;

class GenerateRunner
{
    private const BATCH_SIZE = 50;

    public function __construct(
        private readonly DataGeneratorPool $generatorPool,
        private readonly EntityHandlerPool $handlerPool,
        private readonly DependencyResolver $resolver,
        private readonly FakerFactory $fakerFactory,
        private readonly GeneratedDataRegistry $registry,
        private readonly LoggerInterface $logger,
        private readonly ?ResourceConnection $resource = null,
        private readonly ?SeedInventory $inventory = null,
    ) {
    }

    /** @return array<string, int> */
    public function plan(GenerateRunConfig $config): array
    {
        $this->validateCounts($config->counts);
        $plan = $this->resolver->resolve($config->counts);
        $this->validateCounts($plan);

        foreach (array_keys($plan) as $type) {
            [$base, $subtype] = array_pad(explode('.', $type, 2), 2, null);
            $generator = $this->generatorPool->get($base);
            $this->handlerPool->get($base);
            if ($subtype === null) {
                continue;
            }
            if ($subtype === '' || !$generator instanceof SubtypeAwareInterface) {
                throw new \InvalidArgumentException("Unsupported subtype: {$type}");
            }
            try {
                $generator->setForcedSubtype($subtype);
            } finally {
                $generator->setForcedSubtype(null);
            }
        }

        return $plan;
    }

    /** @param array<array-key, mixed> $counts */
    private function validateCounts(array $counts): void
    {
        if ($counts === []) {
            throw new \InvalidArgumentException('An empty generation plan cannot be executed.');
        }
        $remaining = PHP_INT_MAX;
        foreach ($counts as $type => $count) {
            if (!is_string($type) || !is_int($count) || $count < 1 || $count > $remaining) {
                throw new \InvalidArgumentException("Invalid generation type or count: {$type}");
            }
            $remaining -= $count;
        }
    }

    /**
     * @param callable(string, int, int): void|null $onProgress Invoked after each iteration with
     *                                                          ($type, $done, $total).
     * @return array<array{type: string, success: bool, count: int, failed: int, error: ?string}>
     */
    public function run(GenerateRunConfig $config, ?callable $onProgress = null): array
    {
        $resolvedCounts = $this->plan($config);
        $this->registry->reset();

        $faker = $this->fakerFactory->create($config->locale, $config->seed);

        if ($config->fresh) {
            $this->cleanTypes(array_keys($resolvedCounts));
        }

        $results = [];
        foreach ($resolvedCounts as $type => $count) {
            $result = $this->generateType($type, $count, $faker, $config, $onProgress);
            $results[] = $result;
            if (!$result['success'] && $config->stopOnError) {
                break;
            }
        }

        return $results;
    }

    /**
     * @param callable(string, int, int): void|null $onProgress
     * @return array{type: string, success: bool, count: int, failed: int, error: ?string}
     */
    private function generateType(
        string $type,
        int $count,
        \Faker\Generator $faker,
        GenerateRunConfig $config,
        ?callable $onProgress = null
    ): array {
        $parts = explode('.', $type, 2);
        $baseType = $parts[0];
        $subtype = $parts[1] ?? null;

        $generator = $this->generatorPool->get($baseType);
        $handler = $this->handlerPool->get($baseType);

        $subtypeAware = $subtype !== null && $generator instanceof SubtypeAwareInterface;
        if ($subtypeAware) {
            $generator->setForcedSubtype($subtype);
        }

        $created = 0;
        $failed = 0;
        $lastError = null;
        $connection = $this->resource?->getConnection();
        $pending = 0;

        try {
            for ($i = 0; $i < $count; $i++) {
                if ($connection !== null && $pending === 0) {
                    $connection->beginTransaction();
                }
                try {
                    $data = $generator->generate($faker, $this->registry);
                    $track = $this->inventory?->isNew($baseType, $data);
                    $data['id'] = $handler->create($data);
                    if ($track) {
                        $this->inventory->record($config->runId, $baseType, $data);
                    }
                    $this->registry->add($baseType, $data);
                    if ($connection === null) {
                        $created++;
                    } else {
                        $pending++;
                    }
                } catch (\Throwable $e) {
                    $connection?->rollBack();
                    $this->registry->discardLast($baseType, $pending);
                    $failed += $pending + 1;
                    $pending = 0;
                    $lastError = $e->getMessage();
                    $this->logger->error('Generate failed', [
                        'type' => $type,
                        'iteration' => $i,
                        'exception' => $e,
                    ]);
                }

                if ($pending === self::BATCH_SIZE || ($pending > 0 && $i + 1 === $count)) {
                    $connection?->commit();
                    $created += $pending;
                    $pending = 0;
                }
                if ($onProgress !== null) {
                    $onProgress($type, $i + 1, $count);
                }
                if ($config->stopOnError && $failed > 0) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            if ($pending > 0) {
                $this->registry->discardLast($baseType, $pending);
                $connection?->rollBack();
            }
            throw $e;
        } finally {
            if ($subtypeAware && $generator instanceof SubtypeAwareInterface) {
                $generator->setForcedSubtype(null);
            }
        }

        return [
            'type' => $type,
            'success' => $failed === 0,
            'count' => $created,
            'failed' => $failed,
            'error' => $lastError,
        ];
    }

    private function cleanTypes(array $types): void
    {
        $baseTypes = [];
        foreach ($types as $type) {
            $baseTypes[] = explode('.', $type, 2)[0];
        }
        $reversed = array_reverse(array_values(array_unique($baseTypes)));

        foreach ($reversed as $baseType) {
            if ($this->handlerPool->has($baseType)) {
                $this->handlerPool->get($baseType)->clean();
            }
        }
    }
}
