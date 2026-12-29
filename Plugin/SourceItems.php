<?php
declare(strict_types=1);

namespace Conciar\Connect\Plugin;

use Conciar\Connect\Model\Account;
use Conciar\Connect\Model\Stock\Backend;
use Conciar\Connect\Model\Stock\Corrections;
use Magento\Framework\App\ResourceConnection;

/**
 * Notices when someone changes the stock of a source: in the admin, with an import or through the API.
 *
 * Orders, shipments and credit memos don't come here; Conciar hears of those with the order.
 */
class SourceItems
{
    /**
     * @param ResourceConnection $resource
     * @param Corrections $corrections
     * @param Backend $backend
     * @param Account $account
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Corrections $corrections,
        private readonly Backend $backend,
        private readonly Account $account
    ) {
    }

    /**
     * Compare before and after.
     *
     * No type for the subject: a shop may not have Magento's inventory modules.
     *
     * @param mixed $subject
     * @param callable $proceed
     * @param array $sourceItems
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundExecute($subject, callable $proceed, array $sourceItems): void
    {
        $websites = Backend::$ours ? [] : $this->corrections->counting();
        if (!$websites) {
            $proceed($sourceItems);

            return;
        }
        $skus = array_unique(array_map(static fn ($item) => (string) $item->getSku(), $sourceItems));
        $before = $this->quantities($skus);
        $proceed($sourceItems);
        $after = $this->quantities($skus);

        $products = $this->products($skus);
        foreach ($websites as $website) {
            $changes = [];
            foreach ($products as $id => $sku) {
                $change = $this->change($website, $before[$sku] ?? [], $after[$sku] ?? []);
                if (abs($change) > 0.0001) {
                    $changes[$id] = $change;
                }
            }
            if ($changes) {
                $this->corrections->add($website, $changes, true);
            }
        }
    }

    /**
     * How much the count of a business changed. Its websites can each sell from sources of their own, but
     * they all show Conciar's one count: the same change in two of them is one change, and moving units
     * from one to the other is none.
     *
     * @param int $website
     * @param array<string, float> $before by source
     * @param array<string, float> $after
     */
    private function change(int $website, array $before, array $after): float
    {
        $up = $down = 0.0;
        foreach ($this->account->peers($website) as $peer) {
            $sources = array_flip($this->backend->sources($peer));
            $change = array_sum(array_intersect_key($after, $sources)) - array_sum(array_intersect_key($before, $sources));
            $up = max($up, $change);
            $down = min($down, $change);
        }

        return $up + $down;
    }

    /**
     * Quantity by SKU and source.
     *
     * @param string[] $skus
     * @return array<string, array<string, float>>
     */
    private function quantities(array $skus): array
    {
        $db = $this->resource->getConnection();
        $result = [];
        $rows = $db->fetchAll(
            $db->select()->from($this->resource->getTableName('inventory_source_item'), ['sku', 'source_code', 'quantity'])->where('sku IN (?)', $skus)
        );
        foreach ($rows as $row) {
            $result[mb_strtolower((string) $row['sku'])][$row['source_code']] = (float) $row['quantity'];
        }

        return $result;
    }

    /**
     * SKU by product id.
     *
     * @param string[] $skus
     * @return array<int, string>
     */
    private function products(array $skus): array
    {
        $db = $this->resource->getConnection();

        return array_map('mb_strtolower', array_map('strval', $db->fetchPairs(
            $db->select()->from($this->resource->getTableName('catalog_product_entity'), ['entity_id', 'sku'])->where('sku IN (?)', $skus)
        )));
    }
}
