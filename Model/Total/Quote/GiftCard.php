<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Total\Quote;

use Conciar\Connect\Model\ApiException;
use Conciar\Connect\Model\Voucher\Codes;
use Conciar\Connect\Model\Voucher\Vouchers;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Address\Total\AbstractTotal;

/**
 * Gift card money, taken off what is left to pay after everything else, VAT included.
 */
class GiftCard extends AbstractTotal
{
    /**
     * @param Codes $codes
     * @param Vouchers $vouchers
     * @param PriceCurrencyInterface $prices
     */
    public function __construct(
        private readonly Codes $codes,
        private readonly Vouchers $vouchers,
        private readonly PriceCurrencyInterface $prices
    ) {
        $this->setCode('conciar_gift_card');
    }

    /**
     * @inheritdoc
     */
    public function collect(Quote $quote, ShippingAssignmentInterface $shippingAssignment, Total $total)
    {
        parent::collect($quote, $shippingAssignment, $total);
        $total->setData('conciar_gift_card_amount', 0);
        $total->setData('base_conciar_gift_card_amount', 0);
        if (!$shippingAssignment->getItems()) {
            return $this;
        }
        $applied = $this->codes->applied($quote);
        $cards = array_filter($applied['codes'] ?? [], static fn (array $c) => $c['kind'] === 'gift_card');
        if (!$cards) {
            return $this;
        }

        $due = round((float) $total->getGrandTotal(), 2);
        $taxed = array_filter($cards, static fn (array $c) => $c['taxed']);
        if (!$taxed) {
            // Conciar worked with the amounts before VAT was settled. Now it is known to the cent.
            $request = $applied['request'];
            $coupons = array_sum(array_column(array_diff_key($applied['codes'], $cards), 'amount'));
            $known = array_sum(array_column($request['lines'], 'total')) + $request['discount'] + $request['shipping'] - $coupons;
            $request['fees'] = round($due - $known, 2);
            if ($request['fees'] !== $applied['request']['fees']) {
                try {
                    foreach ($this->vouchers->check((int) $quote->getStore()->getWebsiteId(), $request) as $i => $row) {
                        $applied['codes'][$i]['amount'] = (float) $row['amount'];
                    }
                } catch (ApiException) {
                    $this->codes->keep($quote, ['down' => true]);

                    return $this;
                }
                $applied['request'] = $request;
                $this->codes->keep($quote, $applied);
            }
        }

        $amount = 0.0;
        foreach ($applied['codes'] as $code) {
            $amount += $code['kind'] === 'gift_card' && !$code['taxed'] ? $code['amount'] : 0;
        }
        $amount = min(round($amount, 2), max(0.0, $due));
        if ($taxed && abs($due - $amount) <= 0.05) {
            $amount = $due; // Cents that VAT rounding left over.
        }
        $base = $amount === $due
            ? round((float) $total->getBaseGrandTotal(), 2)
            : $this->prices->round($amount / ((float) $quote->getBaseToQuoteRate() ?: 1.0));

        $total->setData('conciar_gift_card_amount', $amount);
        $total->setData('base_conciar_gift_card_amount', $base);
        $total->setGrandTotal(round($total->getGrandTotal() - $amount, 4));
        $total->setBaseGrandTotal(round($total->getBaseGrandTotal() - $base, 4));

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function fetch(Quote $quote, Total $total)
    {
        $amount = (float) $total->getData('conciar_gift_card_amount');

        return $amount ? ['code' => $this->getCode(), 'title' => __('Gift card'), 'value' => -$amount] : [];
    }
}
