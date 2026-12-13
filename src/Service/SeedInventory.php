<?php

declare(strict_types=1);

namespace RunAsRoot\Seeder\Service;

use Magento\Framework\App\ResourceConnection;

class SeedInventory
{
    // Dependency order. Cleanup traverses this list backwards.
    public const TABLES = [
        'category' => 'catalog_category_entity',
        'product' => 'catalog_product_entity',
        'customer' => 'customer_entity',
        'order' => 'sales_order',
        'cms_page' => 'cms_page',
        'cms_block' => 'cms_block',
        'cart_rule' => 'salesrule',
        'wishlist' => 'wishlist',
        'newsletter_subscriber' => 'newsletter_subscriber',
        'review' => 'review',
    ];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /** @param array<string, mixed> $data */
    public function isNew(string $type, array $data): bool
    {
        // Upserts must never claim an existing entity for a new run.
        $match = match ($type) {
            'newsletter_subscriber' => ['subscriber_email', $data['email']],
            'wishlist' => ['customer_id', $data['customer_id']],
            'product' => ['sku', $data['sku']],
            default => null,
        };
        if ($match === null) {
            return true;
        }

        $db = $this->resource->getConnection();
        $select = $db->select()->from($this->resource->getTableName(self::TABLES[$type]), $match[0])
            ->where($match[0] . ' = ?', $match[1])->limit(1);
        return $db->fetchOne($select) === false;
    }

    /** @param array<string, mixed> $data */
    public function record(string $runId, string $type, array $data): void
    {
        if ($type === 'cms') {
            $type = ($data['cms_type'] ?? 'page') === 'block' ? 'cms_block' : 'cms_page';
        }
        if (!isset(self::TABLES[$type]) || $data['id'] <= 0) {
            return;
        }
        $db = $this->resource->getConnection();
        $rows = [['run_id' => $runId, $type . '_id' => $data['id']]];
        if ($type === 'product' && ($data['product_type'] ?? '') === 'configurable') {
            $children = $db->select()->from($this->resource->getTableName('catalog_product_super_link'), 'product_id')
                ->where('parent_id = ?', $data['id']);
            foreach ($db->fetchCol($children) as $childId) {
                $rows[] = ['run_id' => $runId, 'product_id' => $childId];
            }
        }
        $table = $this->resource->getTableName('rar_seed_entity');
        $db->insertMultiple($table, $rows);

        if ($type === 'product' && !empty($data['reviews'])) {
            $reviews = $db->select()->from(['r' => $this->resource->getTableName('review')], 'review_id')
                ->join(['e' => $this->resource->getTableName('review_entity')], 'e.entity_id = r.entity_id', [])
                ->where('e.entity_code = ?', 'product')
                ->where('r.entity_pk_value = ?', $data['id']);
            foreach ($db->fetchCol($reviews) as $reviewId) {
                $db->insert($table, ['run_id' => $runId, 'review_id' => $reviewId]);
            }
        }
    }

    /** @return array<string, int> */
    public function generated(?string $runId = null): array
    {
        $columns = [];
        foreach (array_keys(self::TABLES) as $type) {
            $columns[$type] = new \Zend_Db_Expr('COUNT(' . $type . '_id)');
        }
        $db = $this->resource->getConnection();
        $select = $db->select()->from($this->resource->getTableName('rar_seed_entity'), $columns);
        if ($runId !== null) {
            $select->where('run_id = ?', $runId);
        }
        return array_map('intval', $db->fetchRow($select));
    }

    /** @return array<string, int> */
    public function totals(): array
    {
        $totals = [];
        foreach (self::TABLES as $type => $table) {
            $totals[$type] = $this->count($table);
        }
        return $totals;
    }

    /** @return array<string, string> */
    public function cleanupScope(string $type): array
    {
        return match ($type) {
            'category' => ['Non-root categories' => (string) min(10000, $this->count('catalog_category_entity', 'entity_id NOT IN (1, 2)'))],
            'product' => [
                'Products (all SKUs)' => (string) min(10000, $this->count('catalog_product_entity')),
                'Reviews on SEED products' => (string) $this->seedReviewCount(),
            ],
            'customer' => ['Customers (all accounts)' => (string) min(10000, $this->count('customer_entity'))],
            'order' => ['Orders (all states)' => (string) min(10000, $this->count('sales_order'))],
            'cms' => [
                'CMS pages (seed-*)' => (string) min(10000, $this->count('cms_page', "identifier LIKE 'seed-%'")),
                'CMS blocks (seed-*)' => (string) min(10000, $this->count('cms_block', "identifier LIKE 'seed-%'")),
            ],
            'cart_rule' => ['Cart rules (Seed Rule — *)' => (string) $this->count('salesrule', "name LIKE 'Seed Rule — %'")],
            'wishlist' => ['Wishlists (@example.* customers)' => (string) $this->wishlistCount()],
            'newsletter_subscriber' => [
                'Subscribers (@example.*)' => (string) $this->count('newsletter_subscriber', "subscriber_email LIKE '%@example.%'"),
            ],
            default => [$type => 'custom cleanup, unknown row count'],
        };
    }

    private function count(string $table, ?string $where = null): int
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from($this->resource->getTableName($table), new \Zend_Db_Expr('COUNT(*)'));
        if ($where !== null) {
            $select->where($where);
        }
        return (int) $db->fetchOne($select);
    }

    private function wishlistCount(): int
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from(['w' => $this->resource->getTableName('wishlist')], new \Zend_Db_Expr('COUNT(*)'))
            ->join(['c' => $this->resource->getTableName('customer_entity')], 'c.entity_id = w.customer_id', [])
            ->where('c.email LIKE ?', '%@example.%');
        return (int) $db->fetchOne($select);
    }

    private function seedReviewCount(): int
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from(['r' => $this->resource->getTableName('review')], new \Zend_Db_Expr('COUNT(*)'))
            ->join(['p' => $this->resource->getTableName('catalog_product_entity')], 'r.entity_pk_value = p.entity_id', [])
            ->join(['e' => $this->resource->getTableName('review_entity')], 'e.entity_id = r.entity_id', [])
            ->where('e.entity_code = ?', 'product')
            ->where('p.sku LIKE ?', 'SEED-%');
        return (int) $db->fetchOne($select);
    }
}
