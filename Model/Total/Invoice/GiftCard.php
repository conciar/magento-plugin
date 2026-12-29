<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Total\Invoice;

use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Invoice\Total\AbstractTotal;

/**
 * Gift card money on an invoice: used up first, so the last invoice is the one the customer still pays.
 */
class GiftCard extends AbstractTotal
{
    /**
     * @inheritdoc
     */
    public function collect(Invoice $invoice)
    {
        $order = $invoice->getOrder();
        $left = (float) $order->getData('conciar_gift_card_amount');
        $baseLeft = (float) $order->getData('base_conciar_gift_card_amount');
        if (!$left) {
            return $this;
        }
        foreach ($order->getInvoiceCollection() as $other) {
            if ($other->getId() && $other->getId() !== $invoice->getId() && !$other->isCanceled()) {
                $left -= $other->getData('conciar_gift_card_amount');
                $baseLeft -= $other->getData('base_conciar_gift_card_amount');
            }
        }

        $amount = round(max(0, min($left, $invoice->getGrandTotal())), 4);
        $base = $amount >= round($left, 4) ? round($baseLeft, 4) : round(max(0, min($baseLeft, $invoice->getBaseGrandTotal())), 4);
        $invoice->setData('conciar_gift_card_amount', $amount);
        $invoice->setData('base_conciar_gift_card_amount', $base);
        $invoice->setGrandTotal(round($invoice->getGrandTotal() - $amount, 4));
        $invoice->setBaseGrandTotal(round($invoice->getBaseGrandTotal() - $base, 4));

        return $this;
    }
}
