<?php

declare(strict_types=1);

namespace RunAsRoot\Seeder\Service;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\SalesRule\Api\RuleRepositoryInterface;

class SeedRunCleaner
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly CategoryRepositoryInterface $categories,
        private readonly ProductRepositoryInterface $products,
        private readonly CustomerRepositoryInterface $customers,
        private readonly OrderRepositoryInterface $orders,
        private readonly PageRepositoryInterface $pages,
        private readonly BlockRepositoryInterface $blocks,
        private readonly RuleRepositoryInterface $rules,
    ) {
    }

    public function clean(string $runId): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('rar_seed_entity');
        foreach (array_reverse(SeedInventory::TABLES, true) as $type => $entityTable) {
            $column = $type . '_id';
            $query = $db->select()->from($table, $column)
                ->where('run_id = ?', $runId)
                ->where($column . ' IS NOT NULL')
                ->order('link_id DESC');
            foreach ($db->fetchCol($query) as $id) {
                $id = (int) $id;
                match ($type) {
                    'category' => $this->categories->deleteByIdentifier($id),
                    'product' => $this->products->delete($this->products->getById($id)),
                    'customer' => $this->customers->deleteById($id),
                    'order' => $this->orders->delete($this->orders->get($id)),
                    'cms_page' => $this->pages->deleteById($id),
                    'cms_block' => $this->blocks->deleteById($id),
                    'cart_rule' => $this->rules->deleteById($id),
                    'newsletter_subscriber', 'wishlist', 'review' => $db->delete(
                        $this->resource->getTableName($entityTable),
                        [($type === 'newsletter_subscriber' ? 'subscriber_id' : $column) . ' = ?' => $id]
                    ),
                };
            }
        }
    }
}
