<?php
declare(strict_types=1);

namespace Conciar\Connect\Observer;

use Conciar\Connect\Model\Voucher\Codes;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Takes the gift card money and the codes from the cart to the order.
 *
 * Not with a fieldset: Magento drops columns that are not in its own order interface.
 */
class CopyToOrder implements ObserverInterface
{
    /**
     * @inheritdoc
     */
    public function execute(Observer $observer)
    {
        $address = Codes::address($observer->getEvent()->getData('quote'));
        $order = $observer->getEvent()->getData('order');
        foreach (['conciar_applied', 'conciar_gift_card_amount', 'base_conciar_gift_card_amount'] as $column) {
            $order->setData($column, $address->getData($column) ?: null);
        }
    }
}
