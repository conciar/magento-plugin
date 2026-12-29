<?php
declare(strict_types=1);

namespace Conciar\Connect\Plugin;

use Conciar\Connect\Model\Total\Creditmemo\GiftCard;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;

/**
 * An order that was paid with a gift card can still be refunded when there is no money left to give back.
 */
class Refund
{
    /**
     * Whether a credit memo can be made.
     *
     * @param Order $subject
     * @param bool $result
     */
    public function afterCanCreditmemo(Order $subject, $result)
    {
        if (!(float) $subject->getData('conciar_gift_card_amount')) {
            return $result;
        }
        $left = GiftCard::left($subject, 'conciar_gift_card_amount') > 0.0001;
        if ($result) {
            // Without a cent of other money Magento keeps saying yes, also when everything went back.
            return $left || abs((float) $subject->getGrandTotal()) > 0.0001;
        }

        return $left && !$subject->canUnhold() && !$subject->isPaymentReview() && !$subject->isCanceled()
            && $subject->getState() !== Order::STATE_CLOSED && $subject->getData('forced_can_creditmemo') !== false;
    }

    /**
     * Whether a credit memo without money is right.
     *
     * @param Creditmemo $subject
     * @param bool $result
     */
    public function afterIsValidGrandTotal(Creditmemo $subject, $result)
    {
        return $result || (float) $subject->getData('conciar_gift_card_amount') > 0;
    }
}
