<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Voucher;

use Conciar\Connect\Api\CartCodesInterface;
use Conciar\Connect\Api\GuestCartCodesInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;

/**
 * @inheritdoc
 */
class GuestCartCodes implements GuestCartCodesInterface
{
    /**
     * @param CartCodesInterface $codes
     * @param MaskedQuoteIdToQuoteIdInterface $ids
     */
    public function __construct(private readonly CartCodesInterface $codes, private readonly MaskedQuoteIdToQuoteIdInterface $ids)
    {
    }

    /**
     * @inheritdoc
     */
    public function get($cartId)
    {
        return $this->codes->get($this->ids->execute($cartId));
    }

    /**
     * @inheritdoc
     */
    public function add($cartId, $code)
    {
        return $this->codes->add($this->ids->execute($cartId), $code);
    }

    /**
     * @inheritdoc
     */
    public function remove($cartId, $id)
    {
        return $this->codes->remove($this->ids->execute($cartId), $id);
    }
}
