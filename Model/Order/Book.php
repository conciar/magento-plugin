<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Order;

use Conciar\Connect\Model\Account;
use Conciar\Connect\Model\State;
use Conciar\Connect\Model\Stock\Corrections;
use Magento\Framework\DB\Select;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

/**
 * The orders Conciar gets (table conciar_order).
 *
 * Magento edits an order by cancelling it and placing a new one. Conciar sees one order: every row
 * points to the first (root_id), and what was sent is kept on that row.
 */
class Book
{
    /** Methods where the customer pays at the door, so the order has to be shipped before it is paid. */
    private const PAID_LATER = ['cashondelivery'];

    /**
     * @param State $state
     * @param Account $account
     * @param Corrections $corrections
     * @param OrderFactory $orders
     * @param OrderResource $resource
     * @param Json $json
     */
    public function __construct(
        private readonly State $state,
        private readonly Account $account,
        private readonly Corrections $corrections,
        private readonly OrderFactory $orders,
        private readonly OrderResource $resource,
        private readonly Json $json
    ) {
    }

    /**
     * An order was placed or changed.
     *
     * @param Order $order
     */
    public function changed(Order $order): void
    {
        $row = $this->row((int) $order->getId());
        if (!$row) {
            $row = $this->start($order);
        } elseif ($row['counted'] === null) {
            $this->again((int) $row['root_id']);
        }
        if ($row && $row['counted'] !== null) {
            $this->count($order, $row);
        }
    }

    /**
     * Send an order again, whatever was sent before.
     *
     * @param int $rootId
     * @param bool $anyway also when it did not change
     */
    public function again(int $rootId, bool $anyway = false): void
    {
        $this->state->db()->update(
            $this->state->table('conciar_order'),
            ['revision' => new \Zend_Db_Expr('revision + 1')] + ($anyway ? ['hash' => null] : []),
            ['order_id = ?' => $rootId]
        );
    }

    /**
     * Start following an order. Orders from before the website was connected are left alone.
     *
     * @param Order $order
     */
    private function start(Order $order): ?array
    {
        $website = (int) $order->getStore()->getWebsiteId();
        $placed = strtotime($order->getCreatedAt() . ' UTC') ?: time();
        $parent = $order->getRelationParentId() ? $this->row((int) $order->getRelationParentId()) : null;
        $row = [
            'order_id' => (int) $order->getId(),
            'root_id' => (int) ($parent['root_id'] ?? $order->getId()),
            'website_id' => $website,
            'counted' => null,
            'returned' => null,
        ];
        if (!$parent || $parent['counted'] !== null) {
            $since = $this->account->sendsOrders($website) ? $this->state->get($website, 'connected_at') : null;
            if ($since === null || $placed < $since) {
                // Conciar doesn't get this order. If it counts the same stock, it hears what was taken.
                $since = array_map(fn (int $w) => $this->state->get($w, 'connected_at'), $this->corrections->counting($website));
                if (!$since || $placed < min($since)) {
                    return null;
                }
                $row['counted'] = '[]';
            }
        }
        $this->state->db()->insertOnDuplicate($this->state->table('conciar_order'), $row, ['root_id']);
        if ($parent && $row['counted'] === null) {
            $this->again($row['root_id']);
        }

        return $row;
    }

    /**
     * Report what an order takes from the shelf as a stock change.
     *
     * @param Order $order
     * @param array $row
     */
    private function count(Order $order, array $row): void
    {
        $before = $this->json->unserialize($row['counted']);
        $now = array_filter($this->units($order));
        $changes = [];
        foreach ($before + $now as $productId => $_) {
            $changes[$productId] = ($before[$productId] ?? 0) - ($now[$productId] ?? 0);
        }
        if (array_filter($changes)) {
            foreach ($this->corrections->counting((int) $row['website_id']) as $website) {
                $this->corrections->add($website, array_filter($changes));
            }
            $this->update((int) $row['order_id'], ['counted' => $this->json->serialize($now)]);
        }
    }

    /**
     * On connecting: orders placed while disconnected, and unpaid ones that already took stock.
     *
     * @param int $website
     */
    public function adopt(int $website): void
    {
        $since = (int) $this->state->get($website, 'connected_at');
        $db = $this->state->db();
        $select = $db->select()->from(['o' => $this->state->table('sales_order')], [])
            ->join(['s' => $this->state->table('store')], 's.store_id = o.store_id', [])
            ->joinLeft(['c' => $this->state->table('conciar_order')], 'c.order_id = o.entity_id', [])
            ->columns(['order_id' => 'o.entity_id', 'root_id' => 'o.entity_id', 'website_id' => 's.website_id'])
            ->where('s.website_id = ?', $website)->where('c.order_id IS NULL')->where('o.state != ?', Order::STATE_CANCELED)
            ->where(implode(' OR ', [
                $db->quoteInto('o.created_at >= ?', gmdate('Y-m-d H:i:s', $since)),
                $db->quoteInto('(o.created_at >= ?', gmdate('Y-m-d H:i:s', $since - 60 * 86400)) . ' AND NOT ' . $this->ready() . ')',
            ]));
        $this->join($select, 'o');
        $db->query($db->insertFromSelect($select, $this->state->table('conciar_order'), ['order_id', 'root_id', 'website_id'], $db::INSERT_IGNORE));
    }

    /**
     * SQL: someone paid, or the merchant went on with the order without it.
     *
     * An invoice that is paid counts, whatever the status is called in this shop. An order that was only
     * authorized is in the state "processing", as is one the merchant ships on account. Nothing to pay
     * (a gift card covered it) is paid too.
     */
    private function ready(): string
    {
        $db = $this->state->db();

        return "(o.state NOT IN ('canceled', 'holded', 'payment_review', 'pending_payment') AND ("
            . "o.state IN ('processing', 'complete', 'closed') OR o.base_grand_total < 0.0001 OR o.total_paid > 0"
            . $db->quoteInto(' OR pay.method IN (?)', self::PAID_LATER)
            . ' OR EXISTS (SELECT 1 FROM ' . $this->state->table('sales_invoice') . ' i WHERE i.order_id = o.entity_id AND i.state = 2)))';
    }

    /**
     * Add the payment that ready() looks at.
     *
     * @param Select $select
     * @param string $order
     */
    private function join(Select $select, string $order): void
    {
        $select->joinLeft(['pay' => $this->state->table('sales_order_payment')], "pay.parent_id = $order.entity_id", []);
    }

    /**
     * Units per product that orders took from stock here and Conciar doesn't have yet.
     *
     * @param int[] $websites
     * @return array<int, int>
     */
    public function held(array $websites): array
    {
        if (!$websites) {
            return [];
        }
        $select = $this->state->db()->select()
            ->from(['c' => $this->state->table('conciar_order')], [])
            ->join(['r' => $this->state->table('conciar_order')], 'r.order_id = c.root_id', [])
            ->join(['o' => $this->state->table('sales_order')], 'o.entity_id = c.order_id', [])
            ->join(['i' => $this->state->table('sales_order_item')], 'i.order_id = o.entity_id', [])
            ->joinLeft(['p' => $this->state->table('sales_order_item')], "p.item_id = i.parent_item_id AND p.product_type = 'configurable'", [])
            ->where('c.website_id IN (?)', $websites)->where('r.reference IS NULL')->where('r.counted IS NULL')
            ->where('o.state != ?', Order::STATE_CANCELED)->where('i.product_type IN (?)', Items::COUNTED)->where('i.product_id IS NOT NULL')
            ->columns(['i.product_id', new \Zend_Db_Expr('CEIL(SUM(i.qty_ordered - GREATEST(i.qty_canceled, IFNULL(p.qty_canceled, 0))))')])
            ->group('i.product_id');

        return array_map('intval', $this->state->db()->fetchPairs($select));
    }

    /**
     * Units per product an order has taken from the shelf, or keeps there for the customer.
     *
     * @param Order $order
     * @return array<int, int>
     */
    public function units(Order $order): array
    {
        $returned = $this->returned((int) $order->getId());
        $units = [];
        foreach (Items::parts($order->getAllItems()) as ['price' => $price, 'product' => $product]) {
            if ($product && $product->getProductId()) {
                $id = (int) $product->getProductId();
                $units[$id] = ($units[$id] ?? 0) + self::left($order, $price, $product) - ($returned[$product->getId()] ?? 0);
            }
        }

        return array_map(static fn (float $n) => (int) ceil(max(0, $n)), $units);
    }

    /**
     * Units of a part that were not cancelled.
     *
     * @param Order $order
     * @param Order\Item|null $price
     * @param Order\Item|null $product
     */
    public static function left(Order $order, ?Order\Item $price, ?Order\Item $product): float
    {
        if ($order->isCanceled()) {
            return 0.0;
        }
        $item = $product ?? $price;

        return max(0.0, (float) $item->getQtyOrdered() - max((float) $item->getQtyCanceled(), (float) ($price?->getQtyCanceled() ?? 0)));
    }

    /**
     * Note what a credit memo put back in stock. Magento doesn't keep that.
     *
     * @param int $orderId
     * @param array<int, float> $quantities by order item id
     */
    public function putBack(int $orderId, array $quantities): void
    {
        if (!$this->row($orderId)) {
            return;
        }
        $returned = $this->returned($orderId);
        foreach ($quantities as $itemId => $quantity) {
            $returned[$itemId] = ($returned[$itemId] ?? 0) + $quantity;
        }
        $this->update($orderId, ['returned' => $this->json->serialize($returned)]);
    }

    /**
     * What credit memos put back in stock.
     *
     * @param int $orderId
     * @return array<int, float> by order item id
     */
    public function returned(int $orderId): array
    {
        $returned = $this->row($orderId)['returned'] ?? null;

        return $returned ? $this->json->unserialize($returned) : [];
    }

    /**
     * Orders with something Conciar doesn't have, that can be sent (or that are gone or cancelled).
     *
     * @param int $website
     * @param int $limit
     */
    public function waiting(int $website, int $limit): array
    {
        $db = $this->state->db();
        $latest = $db->select()->from(['x' => $this->state->table('conciar_order')], 'MAX(x.order_id)')->where('x.root_id = c.order_id');
        $select = $db->select()->from(['c' => $this->state->table('conciar_order')])
            ->joinLeft(['o' => $this->state->table('sales_order')], 'o.entity_id = (' . $latest . ')', ['state'])
            ->where('c.website_id = ?', $website)->where('c.order_id = c.root_id')->where('c.counted IS NULL')->where('c.revision > c.sent_revision')
            ->where("o.entity_id IS NULL OR c.reference IS NOT NULL OR o.state = 'canceled' OR " . $this->ready())
            ->order('c.order_id')->limit($limit);
        $this->join($select, 'o');

        return $db->fetchAll($select);
    }

    /**
     * An order and what it became when it was edited, oldest first.
     *
     * @param int $rootId
     * @return Order[]
     */
    public function chain(int $rootId): array
    {
        $ids = $this->state->db()->fetchCol(
            $this->state->db()->select()->from($this->state->table('conciar_order'), 'order_id')->where('root_id = ?', $rootId)->order('order_id')
        );
        $orders = [];
        foreach ($ids as $id) {
            $order = $this->orders->create();
            $this->resource->load($order, $id);
            if ($order->getId()) {
                $orders[] = $order;
            }
        }

        return $orders;
    }

    /**
     * Reservations of orders that still wait for their payment.
     *
     * @param int $website
     * @return string[]
     */
    public function unpaidReservations(int $website): array
    {
        $db = $this->state->db();
        $rows = $db->fetchCol(
            $db->select()->from(['c' => $this->state->table('conciar_order')], [])
                ->join(['o' => $this->state->table('sales_order')], 'o.entity_id = c.order_id', 'conciar_applied')
                ->join(['r' => $this->state->table('conciar_order')], 'r.order_id = c.root_id', [])
                ->where('c.website_id = ?', $website)->where('r.reference IS NULL')->where('o.conciar_applied IS NOT NULL')->where("o.state != 'canceled'")
        );

        return array_values(array_filter(array_map(fn (string $json) => $this->json->unserialize($json)['reservation'] ?? null, $rows)));
    }

    /**
     * Conciar has the order as it was at this revision.
     *
     * @param array $row
     * @param string|null $hash
     * @param string|null $reference
     */
    public function sent(array $row, ?string $hash, ?string $reference): void
    {
        $this->update((int) $row['order_id'], ['sent_revision' => $row['revision'], 'hash' => $hash, 'reference' => $reference, 'error' => null]);
    }

    /**
     * Conciar does not accept the order.
     *
     * @param array $row
     * @param string $error
     */
    public function refused(array $row, string $error): void
    {
        $this->update((int) $row['order_id'], ['sent_revision' => $row['revision'], 'error' => mb_substr($error, 0, 500)]);
    }

    /**
     * Send refused orders once more.
     *
     * @param int $website
     */
    public function retry(int $website): void
    {
        $this->state->db()->update(
            $this->state->table('conciar_order'),
            ['revision' => new \Zend_Db_Expr('revision + 1'), 'error' => null],
            ['website_id = ?' => $website, 'error IS NOT NULL']
        );
    }

    /**
     * A deleted order.
     *
     * @param int $rootId
     */
    public function forget(int $rootId): void
    {
        $this->state->db()->delete($this->state->table('conciar_order'), ['root_id = ?' => $rootId]);
    }

    /**
     * The row of an order.
     *
     * @param int $orderId
     */
    public function row(int $orderId): ?array
    {
        return $this->state->db()->fetchRow(
            $this->state->db()->select()->from($this->state->table('conciar_order'))->where('order_id = ?', $orderId)
        ) ?: null;
    }

    /**
     * Change the row of an order.
     *
     * @param int $orderId
     * @param array $values
     */
    public function update(int $orderId, array $values): void
    {
        $this->state->db()->update($this->state->table('conciar_order'), $values, ['order_id = ?' => $orderId]);
    }

    /**
     * For the settings page.
     *
     * @param int $website
     * @return array{sent: int, waiting: int, errors: array}
     */
    public function summary(int $website): array
    {
        $db = $this->state->db();

        return [
            'sent' => (int) $db->fetchOne(
                $db->select()->from($this->state->table('conciar_order'), 'COUNT(*)')->where('website_id = ?', $website)->where('reference IS NOT NULL')
            ),
            'waiting' => count($this->waiting($website, 1000)),
            'errors' => $db->fetchAll(
                $db->select()->from(['c' => $this->state->table('conciar_order')], ['id' => 'order_id', 'message' => 'error'])
                    ->join(['o' => $this->state->table('sales_order')], 'o.entity_id = c.order_id', ['name' => 'increment_id'])
                    ->where('c.website_id = ?', $website)->where('c.error IS NOT NULL')->order('c.order_id DESC')->limit(20)
            ),
        ];
    }
}
