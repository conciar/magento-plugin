<?php
declare(strict_types=1);

namespace Conciar\Connect\Plugin;

use Conciar\Connect\Model\Voucher\Codes;
use Conciar\Connect\Model\Voucher\Vouchers;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\CartTotalRepositoryInterface;
use Magento\Quote\Api\Data\TotalsExtensionFactory;
use Magento\Quote\Api\Data\TotalsInterface;

/**
 * Adds the Conciar codes to the totals of a cart, and remembers what the customer was told.
 */
class CartTotals
{
    /**
     * @param CartRepositoryInterface $quotes
     * @param Codes $codes
     * @param Vouchers $vouchers
     * @param TotalsExtensionFactory $extensions
     */
    public function __construct(
        private readonly CartRepositoryInterface $quotes,
        private readonly Codes $codes,
        private readonly Vouchers $vouchers,
        private readonly TotalsExtensionFactory $extensions
    ) {
    }

    /**
     * Add the codes.
     *
     * @param CartTotalRepositoryInterface $subject
     * @param TotalsInterface $totals
     * @param int $cartId
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterGet(CartTotalRepositoryInterface $subject, TotalsInterface $totals, $cartId): TotalsInterface
    {
        $quote = $this->quotes->getActive($cartId);
        if ($this->codes->of($quote)) {
            $extension = $totals->getExtensionAttributes() ?? $this->extensions->create();
            $extension->setConciarCodes($this->codes->present($quote));
            $totals->setExtensionAttributes($extension);
            $this->vouchers->shown((int) $quote->getId(), $this->codes->applied($quote)['codes'] ?? []);
        }

        return $totals;
    }
}
