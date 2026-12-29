<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Total\Quote;

use Conciar\Connect\Model\Account;
use Conciar\Connect\Model\ApiException;
use Conciar\Connect\Model\Links;
use Conciar\Connect\Model\Order\Items;
use Conciar\Connect\Model\Voucher\Codes;
use Conciar\Connect\Model\Voucher\Vouchers;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Quote\Api\Data\ShippingAssignmentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Address\Total\AbstractTotal;
use Magento\Quote\Model\Quote\Item\AbstractItem;
use Magento\Tax\Model\Config;
use Psr\Log\LoggerInterface;

/**
 * Asks Conciar what the codes are worth and takes the coupons off, as discounts on the products and the
 * shipping. It runs after Magento's own discounts and before the VAT, so VAT, invoices and credit memos
 * treat them like any other discount. Gift cards are money: see GiftCard.
 */
class Coupon extends AbstractTotal
{
    /**
     * @param Account $account
     * @param Codes $codes
     * @param Vouchers $vouchers
     * @param Links $links
     * @param Config $tax
     * @param PriceCurrencyInterface $prices
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Account $account,
        private readonly Codes $codes,
        private readonly Vouchers $vouchers,
        private readonly Links $links,
        private readonly Config $tax,
        private readonly PriceCurrencyInterface $prices,
        private readonly LoggerInterface $logger
    ) {
        $this->setCode('conciar_coupon');
    }

    /**
     * @inheritdoc
     */
    public function collect(Quote $quote, ShippingAssignmentInterface $shippingAssignment, Total $total)
    {
        parent::collect($quote, $shippingAssignment, $total);
        if (!$shippingAssignment->getItems()) {
            return $this;
        }
        $quote->unsetData('conciar_refused');
        $this->codes->keep($quote, []);
        $codes = $this->codes->of($quote);
        $website = (int) $quote->getStore()->getWebsiteId();
        if (!$codes || $quote->getIsMultiShipping() || !$this->account->takesVouchers($website)) {
            return $this;
        }

        $items = array_values(array_filter(array_column(Items::parts($shippingAssignment->getItems()), 'price')));
        $request = $this->request($quote, $items, $total, $codes);
        try {
            $rows = $this->vouchers->check($website, $request);
            if ($refused = array_filter($rows, static fn (array $row) => !$row['valid'])) {
                $this->drop($quote, $codes, $refused);
                $codes = $this->codes->of($quote);
                $request['codes'] = $codes;
                $rows = $codes ? $this->vouchers->check($website, $request) : [];
            }
        } catch (ApiException $e) {
            $this->logger->warning('Conciar codes could not be checked: ' . $e->getMessage());
            $this->codes->keep($quote, ['down' => true]);

            return $this;
        }
        if (!$rows) {
            return $this;
        }

        $applied = [];
        foreach ($rows as $row) {
            $taxed = $row['kind'] === 'gift_card' && $row['tax'] === 'share';
            if ($row['amount'] > 0 && ($row['kind'] === 'coupon' || $taxed)) {
                $this->discount($quote, $items, $total, $row, $taxed);
            }
            $applied[] = ['kind' => $row['kind'], 'label' => $row['label'], 'amount' => (float) $row['amount'], 'taxed' => $taxed]
                + ($row['kind'] === 'coupon' ? ['code' => $row['code']] : []);
        }
        $this->codes->keep($quote, ['codes' => $applied, 'request' => $request]);

        return $this;
    }

    /**
     * Forget codes that don't work (any more).
     *
     * @param Quote $quote
     * @param string[] $codes
     * @param array $refused
     */
    private function drop(Quote $quote, array $codes, array $refused): void
    {
        $reasons = [];
        foreach ($refused as $i => $row) {
            $reasons[$codes[$i]] = ['reason' => $row['reason'], 'message' => (string) $row['message']];
        }
        $quote->setData('conciar_refused', $reasons);
        $this->codes->set($quote, array_diff_key($codes, $refused));
    }

    /**
     * The cart as Conciar's vouchers/check takes it: amounts a customer pays, VAT included.
     *
     * @param Quote $quote
     * @param AbstractItem[] $items
     * @param Total $total
     * @param string[] $codes
     */
    private function request(Quote $quote, array $items, Total $total, array $codes): array
    {
        $ids = [];
        foreach ($items as $i => $item) {
            // Of a configurable product, the variant that was chosen.
            $children = $item->getProductType() === 'configurable' ? $item->getChildren() : [];
            $ids[$i] = (int) ($children ? reset($children) : $item)->getProductId();
        }
        $links = $this->links->idsFor((int) $quote->getStore()->getWebsiteId(), $ids);
        $lines = [];
        $discount = $fees = 0.0;
        foreach ($items as $i => $item) {
            $lines[] = ['key' => 'l' . $i, 'sku' => mb_substr((string) $item->getSku(), 0, 100) ?: null, 'total' => round(self::gross($item), 2)]
                + ($links[$ids[$i]] ?? []);
            $discount += $item->getDiscountAmount() * $this->factor($quote, (float) $item->getTaxPercent(), $this->tax->priceIncludesTax($quote->getStore()));
            $fees += (float) $item->getWeeeTaxAppliedRowAmountInclTax();
        }

        return [
            'codes' => array_values($codes),
            'currency' => $quote->getQuoteCurrencyCode(),
            'customer_email' => $quote->getCustomerEmail() ?: null,
            'shipping' => max(0.0, round((float) $total->getShippingInclTax() - $total->getShippingDiscountAmount() * $this->shippingFactor($quote, $total), 2)),
            'fees' => round($fees, 2),
            'discount' => round(-$discount, 2),
            'lines' => $lines,
        ] + ($quote->getData('conciar_replaces') ? ['replaces' => $quote->getData('conciar_replaces')] : []);
    }

    /**
     * What the customer pays for an item before discounts.
     *
     * @param AbstractItem $item
     */
    private static function gross(AbstractItem $item): float
    {
        return (float) ($item->getRowTotalInclTax() ?? $item->getRowTotal());
    }

    /**
     * How much less the customer pays when a discount of 1 is given: more than 1 when VAT comes on top of it.
     *
     * @param Quote $quote
     * @param float $rate
     * @param bool $includesTax
     */
    private function factor(Quote $quote, float $rate, bool $includesTax): float
    {
        return !$includesTax && $this->tax->applyTaxAfterDiscount($quote->getStore()) ? 1 + $rate / 100 : 1.0;
    }

    /**
     * The same for shipping.
     *
     * @param Quote $quote
     * @param Total $total
     */
    private function shippingFactor(Quote $quote, Total $total): float
    {
        $net = (float) $total->getShippingAmount();
        $rate = $net > 0 ? ($total->getShippingInclTax() / $net - 1) * 100 : 0.0;

        return $this->factor($quote, $rate, $this->tax->shippingPriceIncludesTax($quote->getStore()));
    }

    /**
     * Take an amount off the products it is for, or off the shipping.
     *
     * @param Quote $quote
     * @param AbstractItem[] $items
     * @param Total $total
     * @param array $row
     * @param bool $everything a gift card that is a discount pays for shipping too
     */
    private function discount(Quote $quote, array $items, Total $total, array $row, bool $everything): void
    {
        $left = (float) $row['amount'];
        if (!$row['shipping']) {
            $open = $factors = [];
            foreach ($items as $i => $item) {
                if ($row['lines'] === null || in_array('l' . $i, $row['lines'], true)) {
                    $factors[$i] = $this->factor($quote, (float) $item->getTaxPercent(), $this->tax->priceIncludesTax($quote->getStore()));
                    $open[$i] = max(0.0, self::gross($item) - $item->getDiscountAmount() * $factors[$i]);
                }
            }
            $sum = array_sum($open);
            $share = min($left, $sum);
            $given = 0.0;
            $last = array_key_last(array_filter($open));
            foreach (array_filter($open) as $i => $room) {
                // The last one gets what rounding left over.
                $gross = $i === $last ? $share - $given : round($share * $room / $sum, 2);
                $given += $gross;
                $amount = min($this->prices->round($gross / $factors[$i]), $items[$i]->getRowTotalInclTax() - $items[$i]->getDiscountAmount());
                $base = $this->base($quote, $amount);
                $items[$i]->setDiscountAmount($items[$i]->getDiscountAmount() + $amount);
                $items[$i]->setBaseDiscountAmount($items[$i]->getBaseDiscountAmount() + $base);
                $this->take($total, $amount, $base);
            }
            $left = round($left - $given, 2);
        }
        if ($left > 0 && ($row['shipping'] || $everything)) {
            $amount = $this->prices->round($left / $this->shippingFactor($quote, $total));
            $base = $this->base($quote, $amount);
            $total->setShippingDiscountAmount($total->getShippingDiscountAmount() + $amount);
            $total->setBaseShippingDiscountAmount($total->getBaseShippingDiscountAmount() + $base);
            $address = Codes::address($quote);
            $address->setShippingDiscountAmount($total->getShippingDiscountAmount());
            $address->setBaseShippingDiscountAmount($total->getBaseShippingDiscountAmount());
            $this->take($total, $amount, $base);
        }

        $names = array_filter([(string) $total->getDiscountDescription(), (string) $row['label']]);
        $total->setDiscountDescription(implode(', ', $names));
        $address = Codes::address($quote);
        $address->setDiscountDescription($total->getDiscountDescription());
        $address->setDiscountAmount($total->getDiscountAmount());
        $address->setBaseDiscountAmount($total->getBaseDiscountAmount());
    }

    /**
     * Add to the discount total.
     *
     * @param Total $total
     * @param float $amount
     * @param float $base
     */
    private function take(Total $total, float $amount, float $base): void
    {
        $total->addTotalAmount('discount', -$amount);
        $total->addBaseTotalAmount('discount', -$base);
        $total->setSubtotalWithDiscount($total->getSubtotal() + $total->getDiscountAmount());
        $total->setBaseSubtotalWithDiscount($total->getBaseSubtotal() + $total->getBaseDiscountAmount());
    }

    /**
     * An amount in the shop's base currency.
     *
     * @param Quote $quote
     * @param float $amount
     */
    private function base(Quote $quote, float $amount): float
    {
        return $this->prices->round($amount / ((float) $quote->getBaseToQuoteRate() ?: 1.0));
    }
}
