<?php
declare(strict_types=1);

namespace Conciar\Connect\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Hangs a credit memo on its order before it is saved: Magento decides then whether the order is closed,
 * and for that it has to know how much gift card money is left.
 */
class OrderRefunded implements ObserverInterface
{
    /**
     * @inheritdoc
     */
    public function execute(Observer $observer)
    {
        $creditmemo = $observer->getEvent()->getData('creditmemo');
        if ((float) $creditmemo->getData('conciar_gift_card_amount')) {
            $order = $creditmemo->getOrder();
            $order->setData('conciar_refunding', [...($order->getData('conciar_refunding') ?? []), $creditmemo]);
        }
    }
}
