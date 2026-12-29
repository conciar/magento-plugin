<?php
declare(strict_types=1);

namespace Conciar\Connect\Block\Order;

use Magento\Framework\DataObject;
use Magento\Framework\View\Element\AbstractBlock;

/**
 * The gift card line in the totals of an order, invoice or credit memo: in the shop, the admin and mails.
 */
class GiftCard extends AbstractBlock
{
    /**
     * Magento calls this on every block inside the totals.
     */
    public function initTotals(): self
    {
        $parent = $this->getParentBlock();
        $source = $parent->getSource();
        $amount = $source ? (float) $source->getData('conciar_gift_card_amount') : 0.0;
        if ($amount) {
            $parent->addTotalBefore(new DataObject([
                'code' => 'conciar_gift_card',
                'label' => __('Gift card'),
                'value' => -$amount,
                'base_value' => -(float) $source->getData('base_conciar_gift_card_amount'),
            ]), 'grand_total');
        }

        return $this;
    }
}
