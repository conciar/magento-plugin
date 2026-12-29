<?php
declare(strict_types=1);

namespace Conciar\Connect\Plugin;

use Conciar\Connect\Model\Voucher\ChangedException;
use Conciar\Connect\Model\Voucher\Checkout;
use Conciar\Connect\Model\Voucher\Codes;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;

/**
 * Every checkout, headless ones and the admin included, places its orders through this one service.
 */
class PlaceOrder
{
    /**
     * @param Checkout $checkout
     * @param Codes $codes
     * @param CartRepositoryInterface $quotes
     */
    public function __construct(
        private readonly Checkout $checkout,
        private readonly Codes $codes,
        private readonly CartRepositoryInterface $quotes
    ) {
    }

    /**
     * Check stock and take the codes before the order is made.
     *
     * @param QuoteManagement $subject
     * @param callable $proceed
     * @param Quote $quote
     * @param array $orderData
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundSubmit(QuoteManagement $subject, callable $proceed, Quote $quote, $orderData = [])
    {
        return $this->checkout->place($quote, $orderData, static fn () => $proceed($quote, $orderData));
    }

    /**
     * Save the new totals, so the customer sees them.
     *
     * @param CartManagementInterface $subject
     * @param callable $proceed
     * @param int $cartId
     * @param mixed ...$rest
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundPlaceOrder(CartManagementInterface $subject, callable $proceed, $cartId, ...$rest)
    {
        try {
            return $proceed($cartId, ...$rest);
        } catch (ChangedException $e) {
            $quote = $this->quotes->getActive($cartId);
            $this->codes->collect($quote);
            $this->quotes->save($quote);
            throw $e;
        }
    }
}
