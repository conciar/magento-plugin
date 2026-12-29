<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Total\Creditmemo;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Creditmemo\Total\AbstractTotal;

/**
 * What a credit memo gives back: first the money the customer paid, then the gift cards.
 */
class GiftCard extends AbstractTotal
{
    /**
     * @inheritdoc
     */
    public function collect(Creditmemo $creditmemo)
    {
        $order = $creditmemo->getOrder();
        $left = self::left($order, 'conciar_gift_card_amount');
        if ($left < 0.0001) {
            return $this;
        }
        $invoice = $creditmemo->getInvoice();
        $money = $order->getTotalPaid() - $order->getTotalRefunded();
        $baseMoney = $order->getBaseTotalPaid() - $order->getBaseTotalRefunded();
        if ($invoice) {
            $baseMoney = min($baseMoney, $invoice->getBaseGrandTotal() - $invoice->getBaseTotalRefunded());
            $money = min($money, $invoice->getGrandTotal() - $invoice->getBaseTotalRefunded() * ($order->getBaseToOrderRate() ?: 1));
        }

        $amount = round(max(0, min($left, $creditmemo->getGrandTotal() - max(0, $money))), 4);
        $base = round(max(0, min(self::left($order, 'base_conciar_gift_card_amount'), $creditmemo->getBaseGrandTotal() - max(0, $baseMoney))), 4);
        $creditmemo->setData('conciar_gift_card_amount', $amount);
        $creditmemo->setData('base_conciar_gift_card_amount', $base);
        $creditmemo->setGrandTotal(round($creditmemo->getGrandTotal() - $amount, 4));
        $creditmemo->setBaseGrandTotal(round($creditmemo->getBaseGrandTotal() - $base, 4));

        return $this;
    }

    /**
     * Gift card money on the invoices that did not go back yet.
     *
     * @param Order $order
     * @param string $column
     */
    public static function left(Order $order, string $column): float
    {
        if (!(float) $order->getData($column)) {
            return 0.0;
        }
        $left = 0.0;
        foreach ($order->getInvoiceCollection() as $invoice) {
            $left += $invoice->isCanceled() ? 0 : (float) $invoice->getData($column);
        }
        $memos = [];
        foreach ([...($order->getCreditmemosCollection() ?: []), ...($order->getData('conciar_refunding') ?? [])] as $memo) {
            $memos[$memo->getId() ?: spl_object_id($memo)] = (int) $memo->getState() === Creditmemo::STATE_CANCELED ? 0 : (float) $memo->getData($column);
        }
        $left -= array_sum($memos);

        return round($left, 4);
    }
}
