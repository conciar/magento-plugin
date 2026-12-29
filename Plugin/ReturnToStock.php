<?php
declare(strict_types=1);

namespace Conciar\Connect\Plugin;

use Conciar\Connect\Model\Order\Book;
use Conciar\Connect\Model\Order\Items;
use Conciar\Connect\Model\Stock\Backend;
use Magento\Framework\Event\Observer;
use Magento\SalesInventory\Observer\RefundOrderInventoryObserver;

/**
 * Notes which units a credit memo puts back in stock: Magento itself forgets it.
 *
 * Around the observer, because Magento's inventory modules replace what it calls and leave no room
 * for another plugin there.
 */
class ReturnToStock
{
    /**
     * @param Book $book
     * @param Backend $backend
     */
    public function __construct(private readonly Book $book, private readonly Backend $backend)
    {
    }

    /**
     * Put them back, and note it.
     *
     * @param RefundOrderInventoryObserver $subject
     * @param callable $proceed
     * @param Observer $observer
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundExecute(RefundOrderInventoryObserver $subject, callable $proceed, Observer $observer): void
    {
        Backend::quietly(static fn () => $proceed($observer));
        $creditmemo = $observer->getEvent()->getData('creditmemo');
        $chosen = [];
        foreach ($creditmemo->getItems() as $item) {
            if ($item->getBackToStock()) {
                $chosen[(int) $item->getOrderItemId()] = true;
            }
        }
        $quantities = [];
        foreach ($creditmemo->getItems() as $item) {
            $orderItem = $item->getOrderItem();
            // Without the inventory modules a chosen configurable product stands for its variant too.
            $back = isset($chosen[(int) $item->getOrderItemId()])
                || (isset($chosen[(int) $orderItem->getParentItemId()]) && !$this->backend->hasSources());
            if ($back && $item->getQty() > 0 && in_array($orderItem->getProductType(), Items::COUNTED, true)) {
                $quantities[$orderItem->getId()] = ($quantities[$orderItem->getId()] ?? 0) + (float) $item->getQty();
            }
        }
        if ($quantities) {
            $this->book->putBack((int) $creditmemo->getOrderId(), $quantities);
        }
    }
}
