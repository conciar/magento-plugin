<?php
declare(strict_types=1);

namespace Conciar\Connect\Plugin;

use Conciar\Connect\Model\Stock\Backend;
use Conciar\Connect\Model\Stock\Corrections;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\StockItemRepositoryInterface;
use Magento\Framework\App\ResourceConnection;

/**
 * The same as SourceItems, for a shop without Magento's inventory modules.
 */
class StockItem
{
    /**
     * @param ResourceConnection $resource
     * @param Corrections $corrections
     * @param Backend $backend
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Corrections $corrections,
        private readonly Backend $backend
    ) {
    }

    /**
     * Someone changed the stock of a product.
     *
     * @param StockItemRepositoryInterface $subject
     * @param callable $proceed
     * @param StockItemInterface $stockItem
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundSave(StockItemRepositoryInterface $subject, callable $proceed, StockItemInterface $stockItem)
    {
        return $this->compare([(int) $stockItem->getProductId()], static fn () => $proceed($stockItem));
    }

    /**
     * A product import. It writes to the database directly.
     *
     * @param mixed $subject
     * @param callable $proceed
     * @param array $stockData
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundImport($subject, callable $proceed, array $stockData)
    {
        return $this->compare(array_map('intval', array_column($stockData, 'product_id')), static fn () => $proceed($stockData));
    }

    /**
     * A credit memo or a cancelled order puts units back. Conciar hears of that with the order.
     *
     * @param mixed $subject
     * @param callable $proceed
     * @param mixed ...$arguments
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundBackItemQty($subject, callable $proceed, ...$arguments)
    {
        return Backend::quietly(static fn () => $proceed(...$arguments));
    }

    /**
     * Compare before and after.
     *
     * @param int[] $productIds
     * @param callable $work
     */
    private function compare(array $productIds, callable $work): mixed
    {
        $websites = Backend::$ours || $this->backend->hasSources() || !array_filter($productIds) ? [] : $this->corrections->counting();
        if (!$websites) {
            return $work();
        }
        $before = $this->quantities($productIds);
        $result = $work();
        $after = $this->quantities($productIds);
        $changes = [];
        foreach ($after as $id => $quantity) {
            $changes[$id] = $quantity - ($before[$id] ?? 0);
        }
        if ($changes = array_filter($changes, static fn (float $c) => abs($c) > 0.0001)) {
            foreach ($websites as $website) {
                $this->corrections->add($website, $changes, $after);
            }
        }

        return $result;
    }

    /**
     * Quantity by product id.
     *
     * @param int[] $productIds
     * @return array<int, float>
     */
    private function quantities(array $productIds): array
    {
        $db = $this->resource->getConnection();

        return array_map('floatval', $db->fetchPairs(
            $db->select()->from($this->resource->getTableName('cataloginventory_stock_item'), ['product_id', 'SUM(qty)'])
                ->where('product_id IN (?)', $productIds)->group('product_id')
        ));
    }
}
