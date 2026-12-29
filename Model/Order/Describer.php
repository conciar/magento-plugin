<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Order;

use Conciar\Connect\Model\Links;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item;

/**
 * An order as Conciar's API takes it: what the customer pays, VAT included, whatever way the shop
 * calculates and shows its prices.
 */
class Describer
{
    /** What Adobe Commerce takes off the total because it was paid another way: its own gift cards and so on. */
    private const PAID_OTHERWISE = ['gift_cards_amount', 'customer_balance_amount', 'reward_currency_amount'];

    /**
     * @param Book $book
     * @param Links $links
     * @param Json $json
     */
    public function __construct(private readonly Book $book, private readonly Links $links, private readonly Json $json)
    {
    }

    /**
     * Describe an order.
     *
     * @param int $website
     * @param Order[] $chain the order and what it became when it was edited
     */
    public function describe(int $website, array $chain): array
    {
        $root = reset($chain);
        $latest = end($chain);
        $alive = array_filter($chain, static fn (Order $o) => !$o->isCanceled()) ?: [$latest];
        [$reservation, $replaces] = $this->reservations($chain, $latest);
        $state = $this->state($alive, $latest);
        $lines = $this->lines($website, $alive);
        if ($state !== 'refunded') {
            $lines = [...$lines, ...$this->refund($alive)];
        }

        return array_filter([
            'external_id' => (string) $root->getId(),
            'number' => (string) $latest->getIncrementId(),
            'currency' => $latest->getOrderCurrencyCode(),
            'state' => $state,
            'customer' => $this->customer($latest),
            'billing_address' => $this->address($latest->getBillingAddress()),
            'shipping_address' => $latest->getIsVirtual() ? null : $this->address($latest->getShippingAddress()),
            'customer_note' => self::cut($latest->getCustomerNote(), 2000),
            'reservation' => $reservation,
            'replaces' => $replaces,
            'gift_card_refunded' => $state === 'cancelled' || !$reservation ? null : $this->cardRefund($alive),
            'lines' => $lines,
        ], static fn (mixed $value) => $value !== null && $value !== []);
    }

    /**
     * The coupons and gift cards of the order as it is now, and those of what it was before.
     *
     * @param Order[] $chain
     * @param Order $latest
     * @return array{0: string|null, 1: string[]}
     */
    private function reservations(array $chain, Order $latest): array
    {
        $now = $this->applied($latest)['reservation'] ?? null;
        $before = [];
        foreach ($chain as $order) {
            $before[] = $this->applied($order)['reservation'] ?? null;
        }

        return [$now, array_values(array_diff(array_unique(array_filter($before)), [$now]))];
    }

    /**
     * What the Conciar codes were worth in an order.
     *
     * @param Order $order
     */
    public function applied(Order $order): array
    {
        return $order->getData('conciar_applied') ? $this->json->unserialize($order->getData('conciar_applied')) : [];
    }

    /**
     * How far the order is.
     *
     * @param Order[] $alive
     * @param Order $latest
     */
    private function state(array $alive, Order $latest): string
    {
        if (reset($alive)->isCanceled()) {
            return 'cancelled';
        }
        $states = array_values(array_unique(array_map(static fn (Order $o) => $o->getState(), $alive)));
        if ($states === [Order::STATE_CLOSED]) {
            return 'refunded';
        }
        if (!array_diff($states, [Order::STATE_COMPLETE, Order::STATE_CLOSED])) {
            return 'completed';
        }
        $shipped = false;
        foreach ($latest->getAllItems() as $item) {
            $shipped = $shipped || $item->getQtyShipped() > 0;
            if (!$item->getIsVirtual() && !$item->isDummy(true) && $item->getQtyToShip() > 0) {
                return 'paid';
            }
        }

        return $shipped ? 'shipped' : 'paid';
    }

    /**
     * The parts of an order under the names Conciar knows its lines by. Not Magento's row numbers:
     * an edited order has new ones.
     *
     * @param Order[] $orders
     * @return array<string, array{order: Order, price: Item|null, product: Item|null}>
     */
    public function parts(array $orders): array
    {
        $parts = [];
        foreach ($orders as $order) {
            foreach (Items::parts($order->getAllItems()) as $part) {
                $name = ($part['product'] ? 'p' : 'x') . (int) ($part['product'] ?? $part['price'])->getProductId();
                $key = $name;
                for ($n = 2; isset($parts[$key]); $n++) {
                    $key = $name . '-' . $n;
                }
                $parts[$key] = ['order' => $order] + $part;
            }
        }

        return $parts;
    }

    /**
     * The lines of the order, which add up to what the customer paid.
     *
     * @param int $website
     * @param Order[] $orders
     */
    private function lines(int $website, array $orders): array
    {
        $parts = $this->parts($orders);
        $ids = [];
        foreach ($parts as $part) {
            $ids[] = (int) $part['product']?->getProductId();
        }
        $links = $this->links->idsFor($website, array_filter($ids));
        $lines = [];
        $discount = $discountTax = [];
        foreach ($parts as $key => ['order' => $order, 'price' => $price, 'product' => $product]) {
            $ordered = (float) ($product ?? $price)->getQtyOrdered();
            $left = $order->isCanceled() ? $ordered : Book::left($order, $price, $product);
            if ($left <= 0) {
                continue;
            }
            $share = $left / $ordered;
            $gross = $tax = 0.0;
            if ($price) {
                $gross = (float) $price->getRowTotalInclTax() * $share;
                $tax = $gross - (float) $price->getRowTotal() * $share;
                $paid = ($price->getRowTotal() + $price->getTaxAmount() + $price->getDiscountTaxCompensationAmount() - $price->getDiscountAmount()) * $share;
                $id = $order->getId();
                $discount[$id] = ($discount[$id] ?? 0) + $gross - $paid;
                $discountTax[$id] = ($discountTax[$id] ?? 0) + $tax - $price->getTaxAmount() * $share;
            }
            $lines[] = $this->product($key, $order, $price, $product, $left, $gross, $tax) + ($links[(int) $product?->getProductId()] ?? []);
        }

        foreach ($orders as $order) {
            $id = $order->getId();
            array_push($lines, ...$this->shipping($order, $discount[$id], $discountTax[$id]));
            array_push($lines, ...$this->discounts($order, $discount[$id] ?? 0, $discountTax[$id] ?? 0));
        }
        $lines = $this->number($lines);
        $this->balance($lines, $orders);
        foreach ($orders as $order) {
            foreach ($this->applied($order)['codes'] ?? [] as $code) {
                if ($code['kind'] === 'gift_card' && !$code['taxed'] && $code['amount'] > 0) {
                    $lines[] = self::line('card', 'gift_card', (string) $code['label'], -$code['amount'], 0);
                }
            }
        }

        return $this->number($lines);
    }

    /**
     * A line for a product.
     *
     * @param string $key
     * @param Order $order
     * @param Item|null $price
     * @param Item|null $product
     * @param float $left
     * @param float $gross
     * @param float $tax
     */
    private function product(string $key, Order $order, ?Item $price, ?Item $product, float $left, float $gross, float $tax): array
    {
        $item = $price ?? $product;
        $whole = abs($left - round($left)) < 0.0001;
        $qty = $whole ? max(1, (int) round($left)) : 1; // Conciar counts in units: 1.5 kg is one line of 1.5 kg.
        $refunded = (float) ($price ?? $product)->getQtyRefunded();
        $returned = $product ? (float) ($this->book->returned((int) $order->getId())[$product->getId()] ?? 0) : 0;

        return [
            'sku' => self::cut($product?->getSku() ?? $item->getSku(), 100),
            'qty' => $qty,
            'refunded_qty' => $whole ? min($qty, (int) floor($refunded)) : (int) ($refunded >= $left),
            'stock_taken' => $product && !$order->isCanceled() ? (int) ceil(max(0, $left - $returned)) : 0,
        ] + self::line($key, 'product', $item->getName() . ($whole ? '' : ' × ' . round($left, 4)), $gross, $tax);
    }

    /**
     * The line for shipping. What was taken off it is added to the discount.
     *
     * @param Order $order
     * @param float|null $discount
     * @param float|null $discountTax
     */
    private function shipping(Order $order, ?float &$discount, ?float &$discountTax): array
    {
        $share = $order->getShippingAmount() > 0 && !$order->isCanceled() ? 1 - $order->getShippingCanceled() / $order->getShippingAmount() : 1;
        if ($order->getIsVirtual() || $share <= 0) {
            return [];
        }
        $gross = $order->getShippingInclTax() * $share;
        $tax = $gross - $order->getShippingAmount() * $share;
        $paid = ($order->getShippingAmount() + $order->getShippingTaxAmount()
            + $order->getShippingDiscountTaxCompensationAmount() - $order->getShippingDiscountAmount()) * $share;
        $discount += $gross - $paid;
        $discountTax += $tax - $order->getShippingTaxAmount() * $share;

        return [
            ['refunded_qty' => $order->getShippingAmount() > 0 && $order->getShippingRefunded() >= $order->getShippingAmount() - 0.001 ? 1 : 0]
                + self::line('shipping', 'shipping', $order->getShippingDescription() ?: 'Shipping', $gross, $tax),
        ];
    }

    /**
     * Conciar's own coupons (and gift cards that were taxed when they were sold), and the shop's promotions.
     *
     * @param Order $order
     * @param float $discount everything that was taken off, VAT included
     * @param float $tax
     */
    private function discounts(Order $order, float $discount, float $tax): array
    {
        $lines = [];
        $left = $discount;
        foreach ($this->applied($order)['codes'] ?? [] as $code) {
            $amount = round(min($code['amount'], max(0, $left)), 2);
            if ($amount > 0 && ($code['kind'] === 'coupon' || $code['taxed'])) {
                $left -= $amount;
                $lines[] = array_filter(['sku' => $code['kind'] === 'coupon' ? $code['code'] : null])
                    + self::line($code['kind'] === 'coupon' ? 'coupon' : 'card', $code['kind'], (string) $code['label'], -$amount, -$tax * $amount / $discount);
            }
        }
        $left = round($left, 2);
        if ($left && $lines && abs($left) <= 0.05) { // cents lost in dividing a code over the products
            $lines[count($lines) - 1]['total'] = round($lines[count($lines) - 1]['total'] - $left, 2);
        } elseif ($left) {
            $labels = array_column($this->applied($order)['codes'] ?? [], 'label');
            $names = array_diff(array_map('trim', explode(',', (string) $order->getDiscountDescription())), $labels, ['']);
            $name = implode(', ', $names) ?: 'Discount';
            $lines[] = self::line('discount', $left > 0 ? 'discount' : 'fee', $name, -$left, -$tax * $left / $discount);
        }

        return $lines;
    }

    /**
     * Costs other extensions added, and cents lost in rounding.
     *
     * @param array $lines
     * @param Order[] $orders
     */
    private function balance(array &$lines, array $orders): void
    {
        $paid = 0.0;
        foreach ($orders as $order) {
            $paid += $order->getGrandTotal() - ($order->isCanceled() ? 0 : $order->getTotalCanceled()) + $order->getData('conciar_gift_card_amount');
            foreach (self::PAID_OTHERWISE as $column) {
                $paid += (float) $order->getData($column);
            }
        }
        $off = round($paid - array_sum(array_column($lines, 'total')), 2);
        if (!$off || !$lines) {
            return;
        }
        if (abs($off) <= 0.05) {
            $totals = array_column($lines, 'total');
            $largest = array_search(max($totals), $totals, true);
            $lines[$largest]['total'] = round($lines[$largest]['total'] + $off, 2);
        } else {
            $lines[] = $off > 0 ? self::line('fee', 'fee', 'Other costs', $off, 0) : self::line('less', 'discount', 'Other discounts', $off, 0);
        }
    }

    /**
     * Money given back or kept that is not the price of a product: part of the shipping, a goodwill
     * amount, a fee.
     *
     * @param Order[] $orders
     */
    private function refund(array $orders): array
    {
        $amount = $tax = 0.0;
        foreach ($orders as $order) {
            foreach ($order->getCreditmemosCollection() ?: [] as $memo) {
                $amount += $memo->getAdjustmentPositive() - $memo->getAdjustmentNegative();
                if ($order->getShippingRefunded() < $order->getShippingAmount() - 0.001) {
                    $amount += $memo->getShippingAmount() + $memo->getShippingTaxAmount();
                    $tax += $memo->getShippingTaxAmount();
                }
            }
        }
        $amount = round($amount, 2);

        return $amount ? [self::line('refund', $amount > 0 ? 'discount' : 'fee', $amount > 0 ? 'Refund' : 'Kept from the refund', -$amount, -$tax)] : [];
    }

    /**
     * Gift card money that went back to the cards.
     *
     * @param Order[] $orders
     */
    private function cardRefund(array $orders): float
    {
        $refunded = 0.0;
        foreach ($orders as $order) {
            $taxed = 0.0;
            foreach ($this->applied($order)['codes'] ?? [] as $code) {
                $taxed += $code['kind'] === 'gift_card' && $code['taxed'] ? $code['amount'] : 0;
            }
            foreach ($order->getCreditmemosCollection() ?: [] as $memo) {
                $refunded += (float) $memo->getData('conciar_gift_card_amount');
                // A card that was taxed when it was sold is part of the discount, and goes back with it.
                $discount = (float) $order->getDiscountAmount();
                $refunded += $discount ? $taxed * $memo->getDiscountAmount() / $discount : 0;
            }
        }

        return round($refunded, 2);
    }

    /**
     * Give lines with the same name a number: Conciar tells them apart by it.
     *
     * @param array $lines
     */
    private function number(array $lines): array
    {
        $seen = [];
        foreach ($lines as &$line) {
            $name = $line['external_id'];
            for ($n = 2; isset($seen[$line['external_id']]); $n++) {
                $line['external_id'] = $name . '-' . $n;
            }
            $seen[$line['external_id']] = true;
        }

        return $lines;
    }

    /**
     * A line.
     *
     * @param string $id
     * @param string $kind
     * @param string $name
     * @param float $total
     * @param float $tax
     */
    private static function line(string $id, string $kind, string $name, float $total, float $tax): array
    {
        return [
            'external_id' => $id, 'kind' => $kind, 'name' => self::cut($name, 1000) ?? '-', 'qty' => 1,
            'total' => round($total, 2) + 0.0, 'tax' => round($tax, 2) + 0.0,
        ];
    }

    /**
     * The customer.
     *
     * @param Order $order
     */
    private function customer(Order $order): array
    {
        $billing = $order->getBillingAddress();

        return [
            'email' => self::cut($order->getCustomerEmail()),
            'first_name' => self::cut($order->getCustomerFirstname() ?: $billing?->getFirstname()),
            'last_name' => self::cut($order->getCustomerLastname() ?: $billing?->getLastname()),
            'phone' => self::cut($billing?->getTelephone() ?: $order->getShippingAddress()?->getTelephone(), 40),
            'company' => self::cut($billing?->getCompany()),
            'vat_number' => self::cut($billing?->getVatId() ?: $order->getCustomerTaxvat(), 50),
        ];
    }

    /**
     * An address.
     *
     * @param Address|null $address
     */
    private function address(?Address $address): ?array
    {
        if (!$address) {
            return null;
        }
        $street = array_values(array_filter(array_map('trim', $address->getStreet() ?: [])));

        return [
            'name' => self::cut($address->getFirstname() . ' ' . $address->getLastname()),
            'street' => self::cut($street[0] ?? null),
            'additional' => self::cut(implode(' ', array_slice($street, 1))),
            'zipcode' => self::cut($address->getPostcode(), 50),
            'city' => self::cut($address->getCity()),
            'state' => self::cut($address->getRegion()),
            'country' => $address->getCountryId() ?: null,
        ];
    }

    /**
     * Trim a text to what the API takes.
     *
     * @param string|null $value
     * @param int $length
     */
    private static function cut(?string $value, int $length = 191): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
