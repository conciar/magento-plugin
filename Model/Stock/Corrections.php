<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Stock;

use Conciar\Connect\Model\Account;
use Conciar\Connect\Model\Api;
use Conciar\Connect\Model\ApiException;
use Conciar\Connect\Model\Links;
use Conciar\Connect\Model\State;
use Magento\Framework\DataObject\IdentityGeneratorInterface;
use Psr\Log\LoggerInterface;

/**
 * Stock that changed here in a way Conciar doesn't hear of by itself, until Conciar has it: someone
 * counted again, or a website that doesn't send its orders sold something from the same stock.
 */
class Corrections
{
    /**
     * @param State $state
     * @param Account $account
     * @param Links $links
     * @param Api $api
     * @param Backend $backend
     * @param IdentityGeneratorInterface $ids
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly State $state,
        private readonly Account $account,
        private readonly Links $links,
        private readonly Api $api,
        private readonly Backend $backend,
        private readonly IdentityGeneratorInterface $ids,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Websites whose business counts these products, one for each business.
     *
     * @param int|null $soldBy only those that sell from the same stock as this website
     * @return int[]
     */
    public function counting(?int $soldBy = null): array
    {
        $websites = [];
        foreach ($this->account->websites() as $website) {
            if ($this->account->owner($website) !== '' && ($soldBy === null || $this->backend->same($website, $soldBy))) {
                $websites[$this->account->get($website)['organization']['guid']] ??= $website;
            }
        }

        return array_values($websites);
    }

    /**
     * Note a change.
     *
     * @param int $website
     * @param array<int, float> $changes by product id
     * @param bool $byHand someone counted: from then on Conciar counts it too, if it didn't yet
     */
    public function add(int $website, array $changes, bool $byHand = false): void
    {
        // Another website of the same business may have the link.
        foreach ($this->account->peers($website) as $peer) {
            foreach (array_keys($this->links->rows($peer, array_keys($changes))) as $productId) {
                $delta = (int) round($changes[$productId]);
                if ($delta) {
                    $this->state->db()->insert($this->state->table('conciar_correction'), [
                        'uuid' => $this->ids->generateId(), // Conciar counts each of these once, however often it is sent.
                        'website_id' => $peer,
                        'product_id' => $productId,
                        'delta' => $delta,
                        'by_hand' => (int) $byHand,
                    ]);
                }
                unset($changes[$productId]);
            }
        }
    }

    /**
     * What Conciar doesn't know yet, by product id.
     *
     * @param int $website
     * @return array<int, int>
     */
    public function pending(int $website): array
    {
        return array_map('intval', $this->state->db()->fetchPairs(
            $this->state->db()->select()->from($this->state->table('conciar_correction'), ['product_id', 'SUM(delta)'])
                ->where('website_id IN (?)', $this->account->peers($website))->group('product_id')
        ));
    }

    /**
     * Send what is waiting.
     *
     * @param int $website
     * @param callable $first Stock::first() for these product ids: what Conciar would start counting with
     * @throws ApiException when Conciar can't take them now
     */
    public function flush(int $website, callable $first): void
    {
        $table = $this->state->table('conciar_correction');
        $select = $this->state->db()->select()->from($table)->where('website_id = ?', $website)->order('id')->limit(100);
        while ($rows = $this->state->db()->fetchAll($select)) {
            $ids = $this->links->idsFor($website, array_column($rows, 'product_id'));
            $counts = $first(array_unique(array_column(array_filter($rows, static fn (array $r) => (bool) $r['by_hand']), 'product_id')));
            $adjustments = [];
            foreach ($rows as $row) {
                // The count is from before what waits here, so each change is added when its turn comes.
                if (isset($counts[$row['product_id']])) {
                    $counts[$row['product_id']] += (int) $row['delta'];
                }
                if (isset($ids[$row['product_id']])) {
                    $adjustments[] = $ids[$row['product_id']]
                        + ['key' => $row['uuid'], 'delta' => (int) $row['delta']]
                        // With a quantity Conciar starts counting an item it didn't count yet.
                        + ($row['by_hand'] && isset($counts[$row['product_id']]) ? ['quantity' => max(0, $counts[$row['product_id']])] : []);
                }
            }
            try {
                if ($adjustments) {
                    $this->api->post($website, 'stock', ['adjustments' => $adjustments]);
                }
            } catch (ApiException $e) {
                if (!$e->refused()) {
                    throw $e;
                }
                $this->logger->error('Conciar refused a stock correction: ' . $e->getMessage());
            }
            $this->state->db()->delete($table, ['id IN (?)' => array_column($rows, 'id')]);
        }
    }
}
