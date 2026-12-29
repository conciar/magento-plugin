<?php
declare(strict_types=1);

namespace Conciar\Connect\Observer;

use Conciar\Connect\Model\Order\Describer;
use Conciar\Connect\Model\Voucher\Checkout;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Someone edits an order in the admin: its coupons and gift cards stay on it. A reorder starts without them.
 */
class OrderEdited implements ObserverInterface
{
    /**
     * @param Describer $describer
     * @param Checkout $checkout
     */
    public function __construct(private readonly Describer $describer, private readonly Checkout $checkout)
    {
    }

    /**
     * @inheritdoc
     */
    public function execute(Observer $observer)
    {
        $order = $observer->getEvent()->getData('order');
        $applied = $this->describer->applied($order);
        if ($applied && !$order->getReordered()) {
            $this->checkout->edit($applied, $observer->getEvent()->getData('quote'));
        }
    }
}
