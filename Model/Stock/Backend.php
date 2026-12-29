<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Stock;

use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockItemRepositoryInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Model\Indexer\Stock\Processor;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Magento's stock, with or without its inventory modules (MSI).
 *
 * With them, what can be sold is the quantity in the sources plus the reservations, which are negative
 * for every order that has not been shipped. Without them, the quantity goes down when an order is placed.
 */
class Backend
{
    /** @var bool True while this extension itself writes stock: then it is not someone's correction. */
    public static bool $ours = false;

    /** @var array<int, int> */
    private array $stockIds = [];

    /**
     * @param ResourceConnection $resource
     * @param Manager $modules
     * @param ObjectManagerInterface $objects only for the inventory modules, which a shop may not have
     * @param StoreManagerInterface $stores
     * @param StockConfigurationInterface $configuration
     * @param StockRegistryInterface $registry
     * @param StockItemRepositoryInterface $stockItems
     * @param Processor $indexer
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Manager $modules,
        private readonly ObjectManagerInterface $objects,
        private readonly StoreManagerInterface $stores,
        private readonly StockConfigurationInterface $configuration,
        private readonly StockRegistryInterface $registry,
        private readonly StockItemRepositoryInterface $stockItems,
        private readonly Processor $indexer
    ) {
    }

    /**
     * Whether Magento's inventory modules are on.
     */
    public function hasSources(): bool
    {
        return $this->modules->isEnabled('Magento_InventorySales') && $this->modules->isEnabled('Magento_InventoryCatalog');
    }

    /**
     * Whether two websites sell from the same stock.
     *
     * @param int $website
     * @param int $other
     */
    public function same(int $website, int $other): bool
    {
        return $this->stockId($website) === $this->stockId($other);
    }

    /**
     * The stock a website sells from.
     *
     * @param int $website
     */
    private function stockId(int $website): int
    {
        if (!$this->hasSources()) {
            return 1;
        }
        $db = $this->resource->getConnection();

        return $this->stockIds[$website] ??= (int) ($db->fetchOne(
            $db->select()->from($this->resource->getTableName('inventory_stock_sales_channel'), 'stock_id')
                ->where("type = 'website'")->where('code = ?', $this->stores->getWebsite($website)->getCode())
        ) ?: 1);
    }

    /**
     * The sources a website sells from, first the one that is used first.
     *
     * @param int $website
     * @return string[]
     */
    public function sources(int $website): array
    {
        $db = $this->resource->getConnection();

        return $db->fetchCol(
            $db->select()->from(['l' => $this->resource->getTableName('inventory_source_stock_link')], 'source_code')
                ->join(['s' => $this->resource->getTableName('inventory_source')], 's.source_code = l.source_code AND s.enabled = 1', [])
                ->where('l.stock_id = ?', $this->stockId($website))->order('l.priority')
        );
    }

    /**
     * The first source that has all of these.
     *
     * @param int $website
     * @param array<int, array{0: string, 1: float}> $goods SKU and units by product id
     */
    public function sourceWith(int $website, array $goods): ?string
    {
        [$quantities] = $this->read($website, array_map(static fn (array $g) => $g[0], $goods));
        $sources = $this->sources($website);
        foreach ($sources as $source) {
            foreach ($goods as $id => [, $units]) {
                if (($quantities[$id][$source] ?? 0) < $units) {
                    continue 2;
                }
            }

            return $source;
        }

        return $sources[0] ?? null;
    }

    /**
     * Units that can still be sold.
     *
     * @param int $website
     * @param array<int, string> $skus by product id
     * @return array<int, int> by product id; products whose stock is not managed are left out
     */
    public function salable(int $website, array $skus): array
    {
        $result = [];
        [$quantities, $reserved] = $this->hasSources() ? $this->read($website, $skus) : [[], []];
        foreach ($this->settings(array_keys($skus)) as $id => $row) {
            if ($row['managed']) {
                $result[$id] = $this->hasSources()
                    ? (int) floor(array_sum($quantities[$id] ?? []) + ($reserved[$id] ?? 0) + 0.0001)
                    : (int) floor((float) $row['qty'] + 0.0001);
            }
        }

        return $result;
    }

    /**
     * Quantity per source, and the sum of the reservations.
     *
     * @param int $website
     * @param array<int, string> $skus
     * @return array{0: array<int, array<string, float>>, 1: array<int, float>}
     */
    private function read(int $website, array $skus): array
    {
        $db = $this->resource->getConnection();
        $ids = array_flip(array_map('mb_strtolower', $skus));
        // First the reservations: an order placed in between is then missing from them, which gives a
        // stock that is too low for a moment instead of too high.
        $reserved = [];
        $rows = $db->fetchPairs(
            $db->select()->from($this->resource->getTableName('inventory_reservation'), ['sku', 'SUM(quantity)'])
                ->where('stock_id = ?', $this->stockId($website))->where('sku IN (?)', array_map('strval', $skus))->group('sku')
        );
        foreach ($rows as $sku => $quantity) {
            $reserved[$ids[mb_strtolower((string) $sku)]] = (float) $quantity;
        }
        $quantities = [];
        $rows = $db->fetchAll(
            $db->select()->from($this->resource->getTableName('inventory_source_item'), ['sku', 'source_code', 'quantity'])
                ->where('source_code IN (?)', $this->sources($website) ?: [''])->where('sku IN (?)', array_map('strval', $skus))
        );
        foreach ($rows as $row) {
            $quantities[$ids[mb_strtolower((string) $row['sku'])]][$row['source_code']] = (float) $row['quantity'];
        }

        return [$quantities, $reserved];
    }

    /**
     * Make exactly this many units salable.
     *
     * @param int $website
     * @param array<int, string> $skus by product id
     * @param array<int, int> $salable by product id
     */
    public function write(int $website, array $skus, array $salable): void
    {
        self::quietly(function () use ($website, $skus, $salable) {
            foreach (array_chunk($salable, 100, true) as $chunk) {
                $rows = $this->settings(array_keys($chunk));
                foreach ($rows as $id => $row) {
                    if (!$row['managed'] || $row['backorders']) {
                        $this->manage($id);
                    }
                }
                if ($this->hasSources()) {
                    $this->writeSources($website, array_intersect_key($skus, $chunk), $chunk);
                } else {
                    $this->writeItems($chunk, $rows);
                }
            }
        });
    }

    /**
     * Set the quantities of the sources. A rise goes to the first source; a fall comes off the first
     * that has it. Units reserved for orders that still have to be shipped are on the shelf too.
     *
     * @param int $website
     * @param array<int, string> $skus
     * @param array<int, int> $salable
     */
    private function writeSources(int $website, array $skus, array $salable): void
    {
        $sources = $this->sources($website);
        if (!$sources) {
            return;
        }
        [$quantities, $reserved] = $this->read($website, $skus);
        $items = [];
        $factory = $this->objects->get(\Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory::class);
        foreach ($salable as $id => $count) {
            $has = $quantities[$id] ?? [];
            $change = round($count - ($reserved[$id] ?? 0) - array_sum($has), 4);
            if (!$change && $has) {
                continue;
            }
            foreach ($sources as $code) {
                $quantity = $has[$code] ?? 0.0;
                $new = max(0.0, $quantity + $change);
                $change = round($change - ($new - $quantity), 4);
                if ($new !== $quantity || !$has) {
                    $item = $factory->create();
                    $item->setSourceCode($code);
                    $item->setSku((string) $skus[$id]);
                    $item->setQuantity($new);
                    $item->setStatus($new > 0 ? 1 : 0);
                    $items[] = $item;
                }
                if (!$change) {
                    break;
                }
            }
        }
        if ($items) {
            $this->objects->get(\Magento\InventoryApi\Api\SourceItemsSaveInterface::class)->execute($items);
        }
    }

    /**
     * Set the quantities of a shop without sources.
     *
     * @param array<int, int> $salable
     * @param array<int, array> $rows
     */
    private function writeItems(array $salable, array $rows): void
    {
        $changed = [];
        foreach ($salable as $id => $count) {
            if (isset($rows[$id]) && (float) $rows[$id]['qty'] === (float) $count && (bool) $rows[$id]['is_in_stock'] === $count > 0) {
                continue;
            }
            $item = $this->registry->getStockItem($id);
            $item->setProductId($id)->setQty($count)->setIsInStock($count > 0);
            $this->stockItems->save($item);
            $changed[] = $id;
        }
        if ($changed) {
            $this->indexer->reindexList($changed);
        }
    }

    /**
     * Have Magento count a product, and stop selling it at zero.
     *
     * @param int $productId
     */
    private function manage(int $productId): void
    {
        $item = $this->registry->getStockItem($productId);
        $item->setUseConfigManageStock(false)->setManageStock(true)->setUseConfigBackorders(false)->setBackorders(0);
        $this->stockItems->save($item);
    }

    /**
     * How Magento treats the stock of these products.
     *
     * @param int[] $productIds
     * @return array<int, array{managed: bool, backorders: bool, qty: string, is_in_stock: string}>
     */
    private function settings(array $productIds): array
    {
        if (!$productIds) {
            return [];
        }
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll(
            $db->select()->from($this->resource->getTableName('cataloginventory_stock_item'))
                ->where('product_id IN (?)', $productIds)->where('website_id = ?', $this->configuration->getDefaultScopeId())
        );
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['product_id']] = [
                'managed' => (bool) ($row['use_config_manage_stock'] ? $this->configuration->getManageStock() : $row['manage_stock']),
                'backorders' => (bool) ($row['use_config_backorders'] ? $this->configuration->getBackorders() : $row['backorders']),
            ] + $row;
        }

        return $result;
    }

    /**
     * Run something that changes stock or products without telling Conciar about it.
     *
     * @param callable $work
     */
    public static function quietly(callable $work): mixed
    {
        $before = self::$ours;
        self::$ours = true;
        try {
            return $work();
        } finally {
            self::$ours = $before;
        }
    }
}
