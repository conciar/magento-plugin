<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Stock;

use Conciar\Connect\Model\Account;
use Conciar\Connect\Model\Api;
use Conciar\Connect\Model\ApiException;
use Conciar\Connect\Model\Links;
use Conciar\Connect\Model\Order\Book;
use Conciar\Connect\Model\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;

/**
 * Conciar counts, for the till and the shop together. Here as many units can be sold as Conciar has
 * available, minus what orders took that Conciar hasn't heard of yet, plus corrections it hasn't
 * heard of yet.
 */
class Stock
{
    /** With this many left over nobody has to wait for anybody. */
    private const PLENTY = 20;
    /** Seconds to wait for the customer before. */
    private const PATIENCE = 20;

    /**
     * @param State $state
     * @param Api $api
     * @param Account $account
     * @param Links $links
     * @param Corrections $corrections
     * @param Book $orders
     * @param Backend $backend
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly State $state,
        private readonly Api $api,
        private readonly Account $account,
        private readonly Links $links,
        private readonly Corrections $corrections,
        private readonly Book $orders,
        private readonly Backend $backend,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Read what changed since the last time. Corrections and orders must have been sent first: without
     * them Conciar's numbers would undo what happened here.
     *
     * @param int $website
     * @throws ApiException
     */
    public function pull(int $website): void
    {
        $cursor = (string) $this->state->get($website, 'stock_cursor');
        do {
            $held = $this->held($website);
            $answer = $this->api->get($website, 'stock', ['limit' => 200] + ($cursor !== '' ? ['after' => $cursor] : []));
            $this->apply($website, $answer['stock'], $held);
            $cursor = (string) $answer['next'];
            $this->state->set($website, 'stock_cursor', $cursor);
        } while ($answer['more']);
    }

    /**
     * Units per product that Conciar still counts as available but that are gone here.
     *
     * @param int $website
     * @return array<int, int>
     */
    public function held(int $website): array
    {
        $held = $this->orders->held($this->account->peers($website));
        foreach ($this->corrections->pending($website) as $productId => $delta) {
            $held[$productId] = ($held[$productId] ?? 0) - $delta;
        }

        return $held;
    }

    /**
     * What Conciar starts with for products it doesn't count yet. Units of orders it hasn't heard of are
     * counted as still there: it takes them off when it gets the order. Units of orders it does have are
     * not, shipped or not: it won't take those off anymore. Changes it still has to hear of are left out.
     *
     * @param int $website
     * @param int[] $productIds
     * @return array<int, int> by product id; products whose stock is not managed are left out
     */
    public function first(int $website, array $productIds): array
    {
        if (!$productIds) {
            return [];
        }
        $db = $this->state->db();
        $skus = $db->fetchPairs(
            $db->select()->from($this->state->table('catalog_product_entity'), ['entity_id', 'sku'])->where('entity_id IN (?)', $productIds)
        );
        $held = $this->held($website);
        $counts = [];
        // Websites of one business can sell from sources of their own, but all show Conciar's one count.
        foreach ($this->account->peers($website) as $peer) {
            foreach ($this->backend->salable($peer, $skus) as $id => $count) {
                $counts[$id] = max($counts[$id] ?? PHP_INT_MIN, $count);
            }
        }
        foreach ($counts as $id => $count) {
            $counts[$id] = $count + ($held[$id] ?? 0);
        }

        return $counts;
    }

    /**
     * Set the stock here to what Conciar says.
     *
     * @param int $website
     * @param array $rows as the API gives them: type, id, available
     * @param array<int, int> $heldBefore held() from before the rows were read
     */
    public function apply(int $website, array $rows, array $heldBefore): void
    {
        $available = [];
        foreach ($rows as $row) {
            if ($row['available'] !== null) { // null: Conciar doesn't count this item
                $available[$row['type'] . ':' . $row['id']] = (int) $row['available'];
            }
        }
        if (!$available) {
            return;
        }

        $db = $this->state->db();
        $where = [];
        foreach (['product' => 'l.conciar_variant_id = 0 AND l.conciar_id IN (?)', 'variant' => 'l.conciar_variant_id IN (?)'] as $type => $condition) {
            $ids = [];
            foreach (array_keys($available) as $key) {
                if (str_starts_with($key, $type)) {
                    $ids[] = (int) substr($key, 8);
                }
            }
            if ($ids) {
                $where[] = $db->quoteInto($condition, $ids);
            }
        }
        $products = $db->fetchAll(
            $db->select()->from(['l' => $this->state->table('conciar_link')], ['product_id', 'conciar_id', 'conciar_variant_id', 'sold_out'])
                ->join(['p' => $this->state->table('catalog_product_entity')], 'p.entity_id = l.product_id', 'sku')
                ->where('l.website_id = ?', $website)->where('(' . implode(') OR (', $where) . ')')
                ->where('p.type_id IN (?)', ['simple', 'virtual', 'downloadable'])
        );

        $held = $this->held($website);
        $salable = [];
        foreach ($products as $p) {
            $id = (int) $p['product_id'];
            $count = $available[$p['conciar_variant_id'] ? 'variant:' . $p['conciar_variant_id'] : 'product:' . $p['conciar_id']];
            // An order placed or sent in between can be in either count: the lower stock is the safe one.
            $salable[$id] = $p['sold_out'] ? 0 : max(0, $count - max($held[$id] ?? 0, $heldBefore[$id] ?? 0));
        }
        $this->backend->write($website, array_column($products, 'sku', 'product_id'), $salable);
    }

    /**
     * Sell something, unless Conciar has less of it. Products that are nearly sold out are sold to one
     * customer at a time: Magento itself lets two of them who order at the same moment both have the last one.
     *
     * @param int $website
     * @param array<int, array{qty: float, name: string}> $wanted by product ID
     * @param Order|null $replaced the order this one is an edit of
     * @param callable $sell
     * @return mixed what $sell returns
     * @throws LocalizedException
     */
    public function sell(int $website, array $wanted, ?Order $replaced, callable $sell)
    {
        $scarce = $this->check($website, $wanted, $replaced);
        if (!$scarce) {
            return $sell();
        }
        rsort($scarce); // Always locked in the same order, or two customers could wait for each other.
        $sold = null;
        $work = function () use ($website, $wanted, $replaced, $sell, &$sold) {
            $this->check($website, $wanted, $replaced);
            $sold = $sell();
        };
        foreach ($scarce as $id) {
            $next = $work;
            $work = function () use ($id, $next, $wanted) {
                if (!$this->state->exclusively('sell_' . $id, self::PATIENCE, $next)) {
                    throw new LocalizedException(
                        __('Another customer is ordering "%1" right now. Try again in a moment.', $wanted[$id]['name'])
                    );
                }
            };
        }
        $work();

        return $sold;
    }

    /**
     * Ask Conciar whether everything in an order can still be sold: the till may have sold the last one
     * a moment ago. When Conciar can't be reached, the shop's own stock decides.
     *
     * @param int $website
     * @param array<int, array{qty: float, name: string}> $wanted by product id
     * @param Order|null $replaced the order this one is an edit of; its units are free again
     * @return int[] products so nearly sold out that customers have to take turns
     * @throws LocalizedException when something is sold out
     */
    public function check(int $website, array $wanted, ?Order $replaced = null): array
    {
        $links = $this->links->rows($website, array_keys($wanted));
        if (!$links || $this->account->owner($website) === '') {
            return [];
        }
        $items = [];
        foreach ($links as $id => $link) {
            $items[$link['conciar_variant_id'] ? 'variant:' . $link['conciar_variant_id'] : 'product:' . $link['conciar_id']] = $id;
        }
        $held = $this->held($website);
        try {
            $rows = $this->api->get($website, 'stock', ['items' => array_slice(array_keys($items), 0, 200)], 4)['stock'];
        } catch (ApiException $e) {
            $this->logger->warning('Conciar could not say what is in stock: ' . $e->getMessage());

            return [];
        }

        $own = $replaced ? $this->orders->units($replaced) : [];
        $short = $scarce = [];
        foreach ($rows as $row) {
            $id = $items[$row['type'] . ':' . $row['id']] ?? null;
            if ($id === null || $row['available'] === null) {
                continue;
            }
            $free = $links[$id]['sold_out'] ? 0 : (int) $row['available'] - ($held[$id] ?? 0) + ($own[$id] ?? 0);
            if ($wanted[$id]['qty'] > $free) {
                $short[$id] = [$wanted[$id]['name'], max(0, $free)];
            } elseif ($free < $wanted[$id]['qty'] * 5 + self::PLENTY) {
                $scarce[] = $id;
            }
        }
        if (!$short) {
            return $scarce;
        }
        $this->apply($website, $rows, $held);
        [$name, $left] = reset($short);
        throw new LocalizedException(
            $left
                ? __('There are only %1 left of "%2". Change your cart and try again.', $left, $name)
                : __('"%1" has just been sold out. Remove it from your cart and try again.', $name)
        );
    }
}
