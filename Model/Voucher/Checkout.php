<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Voucher;

use Conciar\Connect\Model\Account;
use Conciar\Connect\Model\ApiException;
use Conciar\Connect\Model\Order\Items;
use Conciar\Connect\Model\Stock\Stock;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

/**
 * What has to happen around placing an order: ask what is in stock, and take the coupons and the money
 * of gift cards before the order exists, so they can't be spent twice.
 */
class Checkout
{
    /**
     * @param Account $account
     * @param Stock $stock
     * @param Codes $codes
     * @param Vouchers $vouchers
     * @param EncryptorInterface $encryptor
     * @param OrderFactory $orders
     * @param OrderResource $orderResource
     * @param Json $json
     */
    public function __construct(
        private readonly Account $account,
        private readonly Stock $stock,
        private readonly Codes $codes,
        private readonly Vouchers $vouchers,
        private readonly EncryptorInterface $encryptor,
        private readonly OrderFactory $orders,
        private readonly OrderResource $orderResource,
        private readonly Json $json
    ) {
    }

    /**
     * Place an order.
     *
     * @param Quote $quote
     * @param array $orderData
     * @param callable $place
     * @return OrderInterface|null
     * @throws LocalizedException
     */
    public function place(Quote $quote, array $orderData, callable $place)
    {
        $website = (int) $quote->getStore()->getWebsiteId();
        if (!$quote->getAllVisibleItems() || !$this->account->get($website)) {
            return $place();
        }
        [$wanted, $replaced] = $this->wanted($quote, (int) ($orderData['relation_parent_id'] ?? 0));

        return $this->stock->sell($website, $wanted, $replaced, fn () => $this->pay($website, $quote, $place));
    }

    /**
     * Place an order and take what is on its coupons and gift cards.
     *
     * @param int $website
     * @param Quote $quote
     * @param callable $place
     * @return OrderInterface|null
     * @throws LocalizedException
     */
    private function pay(int $website, Quote $quote, callable $place)
    {
        $key = $this->reserve($website, $quote);
        try {
            $order = $place();
        } catch (\Throwable $e) {
            if ($key) {
                $this->vouchers->release($website, $key);
            }
            throw $e;
        }
        if ($key) {
            $order ? $this->vouchers->placed($key) : $this->vouchers->release($website, $key);
        }

        return $order;
    }

    /**
     * How many of which products are ordered, and the order this one is an edit of.
     *
     * @param Quote $quote
     * @param int $replacedId
     * @return array{0: array, 1: Order|null}
     */
    private function wanted(Quote $quote, int $replacedId): array
    {
        $wanted = [];
        foreach (Items::parts($quote->getAllItems()) as ['price' => $price, 'product' => $product]) {
            if ($product) {
                $id = (int) $product->getProductId();
                // The quantity of a part is per unit of the whole.
                $parent = $product->getParentItem();
                $wanted[$id]['qty'] = ($wanted[$id]['qty'] ?? 0) + $product->getQty() * ($parent ? $parent->getQty() : 1);
                $wanted[$id]['name'] = (string) ($price ?? $product)->getName();
            }
        }
        $replaced = null;
        if ($replacedId) {
            $replaced = $this->orders->create();
            $this->orderResource->load($replaced, $replacedId);
        }

        return [$wanted, $replaced];
    }

    /**
     * Take what the customer saw.
     *
     * @param int $website
     * @param Quote $quote
     * @return string|null the key of the reservation
     */
    private function reserve(int $website, Quote $quote): ?string
    {
        $codes = $this->codes->of($quote);
        if (!$codes || $quote->getIsMultiShipping() || !$this->account->takesVouchers($website)) {
            $this->codes->keep($quote, []);

            return null;
        }
        $applied = $this->codes->applied($quote);
        if (!isset($applied['codes'], $applied['request'])) {
            throw new LocalizedException(
                __('Your gift card or coupon can\'t be checked right now. Try again in a moment, or remove it from your cart.')
            );
        }
        if ($this->vouchers->differs((int) $quote->getId(), $applied['codes'])) {
            throw $this->changed($quote);
        }

        $request = $applied['request'];
        $request['customer_email'] = $quote->getCustomerEmail() ?: $request['customer_email'];
        try {
            $key = $this->vouchers->reserve($website, $request, array_column($applied['codes'], 'amount'));
        } catch (ApiException $e) {
            if ($e->status === 409) {
                $this->codes->collect($quote);
                throw $this->changed($quote);
            }
            throw new LocalizedException(
                __('Your gift card or coupon can\'t be used right now. Try again in a moment, or remove it from your cart.'),
                $e
            );
        }
        $this->codes->keep($quote, [
            'reservation' => $key,
            'codes' => $applied['codes'],
            // Only for editing the order: Magento then makes a new cart of it. A gift card code is money.
            'sealed' => $this->encryptor->encrypt($this->json->serialize($codes)),
        ]);

        return $key;
    }

    /**
     * Tell the customer about the new total. From here on that is the one they saw.
     *
     * @param Quote $quote
     */
    private function changed(Quote $quote): ChangedException
    {
        $this->vouchers->shown((int) $quote->getId(), $this->codes->applied($quote)['codes'] ?? []);
        $total = $quote->getStore()->getCurrentCurrency()->formatTxt($quote->getGrandTotal());

        return new ChangedException(
            __('Your gift card or coupon is worth a different amount now. The new total is %1. Check it and place your order again.', $total)
        );
    }

    /**
     * An order that is being edited: its codes go to the new cart, and what they took is free again for it.
     *
     * @param array $applied
     * @param Quote $quote
     */
    public function edit(array $applied, Quote $quote): void
    {
        $codes = $this->json->unserialize($this->encryptor->decrypt($applied['sealed'] ?? '') ?: '[]');
        $this->codes->set($quote, $codes);
        $quote->setData('conciar_replaces', $applied['reservation'] ?? null);
    }
}
