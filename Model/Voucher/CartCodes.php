<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Voucher;

use Conciar\Connect\Api\CartCodesInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;

/**
 * @inheritdoc
 */
class CartCodes implements CartCodesInterface
{
    /**
     * @param CartRepositoryInterface $quotes
     * @param Codes $codes
     */
    public function __construct(private readonly CartRepositoryInterface $quotes, private readonly Codes $codes)
    {
    }

    /**
     * @inheritdoc
     */
    public function get($cartId)
    {
        return $this->codes->present($this->quotes->getActive($cartId));
    }

    /**
     * @inheritdoc
     */
    public function add($cartId, $code)
    {
        $quote = $this->quotes->getActive($cartId);
        $code = trim((string) $code);
        if (!$this->codes->mayBeOurs($quote, $code) || !$this->codes->add($quote, $code)) {
            throw new NoSuchEntityException(__("The coupon code isn't valid. Verify the code and try again."));
        }

        return $this->codes->present($quote);
    }

    /**
     * @inheritdoc
     */
    public function remove($cartId, $id)
    {
        $quote = $this->quotes->getActive($cartId);
        $this->codes->remove($quote, (string) $id);

        return $this->codes->present($quote);
    }
}
