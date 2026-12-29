<?php
declare(strict_types=1);

namespace Conciar\Connect\Model;

use Magento\Framework\Serialize\Serializer\Json;

/**
 * Which product here is which one in Conciar, per website (table conciar_link).
 */
class Links
{
    /**
     * @param State $state
     * @param Json $json
     */
    public function __construct(private readonly State $state, private readonly Json $json)
    {
    }

    /**
     * The ids Conciar knows these products by.
     *
     * @param int $website
     * @param int[] $productIds
     * @return array<int, array{conciar_id: int, conciar_variant_id?: int}> by product id, as the API takes it
     */
    public function idsFor(int $website, array $productIds): array
    {
        return array_map(
            fn (array $row) => ['conciar_id' => (int) $row['conciar_id']]
                + ($row['conciar_variant_id'] ? ['conciar_variant_id' => (int) $row['conciar_variant_id']] : []),
            $this->rows($website, $productIds)
        );
    }

    /**
     * Links by product id.
     *
     * @param int $website
     * @param int[] $productIds
     * @return array<int, array<string, mixed>>
     */
    public function rows(int $website, array $productIds): array
    {
        if (!$productIds) {
            return [];
        }
        $rows = $this->state->db()->fetchAll(
            $this->state->db()->select()->from($this->state->table('conciar_link'))->where('website_id = ?', $website)->where('product_id IN (?)', $productIds)
        );

        return array_column($rows, null, 'product_id');
    }

    /**
     * The link of a Conciar item.
     *
     * @param int $website
     * @param int $conciarId
     * @param int $variantId
     */
    public function find(int $website, int $conciarId, int $variantId = 0): ?array
    {
        return $this->state->db()->fetchRow(
            $this->state->db()->select()->from($this->state->table('conciar_link'))
                ->where('website_id = ?', $website)->where('conciar_id = ?', $conciarId)->where('conciar_variant_id = ?', $variantId)
        ) ?: null;
    }

    /**
     * Link a product.
     *
     * @param int $website
     * @param int $productId
     * @param int $conciarId
     * @param int $variantId
     * @param array $more other columns
     */
    public function save(int $website, int $productId, int $conciarId, int $variantId = 0, array $more = []): void
    {
        if (isset($more['data'])) {
            $more['data'] = $this->json->serialize($more['data']);
        }
        // One product here for one there: a link that says otherwise is older.
        $this->state->db()->delete($this->state->table('conciar_link'), [
            'website_id = ?' => $website, 'conciar_id = ?' => $conciarId, 'conciar_variant_id = ?' => $variantId, 'product_id != ?' => $productId,
        ]);
        $values = ['conciar_id' => $conciarId, 'conciar_variant_id' => $variantId] + $more;
        $this->state->db()->insertOnDuplicate(
            $this->state->table('conciar_link'),
            ['website_id' => $website, 'product_id' => $productId] + $values,
            array_keys($values)
        );
    }

    /**
     * How many products are linked, not counting variants.
     *
     * @param int $website
     */
    public function count(int $website): int
    {
        return (int) $this->state->db()->fetchOne(
            $this->state->db()->select()->from($this->state->table('conciar_link'), 'COUNT(*)')->where('website_id = ?', $website)->where('conciar_variant_id = 0')
        );
    }
}
