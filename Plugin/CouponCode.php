<?php
declare(strict_types=1);

namespace Conciar\Connect\Plugin;

use Conciar\Connect\Model\Voucher\Codes;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\CouponManagementInterface;

/**
 * Conciar codes in Magento's own discount code field, in the checkout, REST and GraphQL.
 */
class CouponCode
{
    /**
     * @param Codes $codes
     * @param CartRepositoryInterface $quotes
     */
    public function __construct(private readonly Codes $codes, private readonly CartRepositoryInterface $quotes)
    {
    }

    /**
     * Try Conciar with a code the shop itself doesn't have.
     *
     * @param CouponManagementInterface $subject
     * @param callable $proceed
     * @param int $cartId
     * @param string $couponCode
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundSet(CouponManagementInterface $subject, callable $proceed, $cartId, $couponCode)
    {
        $code = trim((string) $couponCode);
        $quote = $this->quotes->getActive($cartId);
        if ($this->codes->mayBeOurs($quote, $code) && $this->codes->add($quote, $code)) {
            return true;
        }

        return $proceed($cartId, $couponCode);
    }
}
