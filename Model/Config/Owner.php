<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Config;

use Conciar\Connect\Model\Account;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * Where products are kept.
 */
class Owner implements OptionSourceInterface
{
    /**
     * @inheritdoc
     */
    public function toOptionArray()
    {
        return [
            ['value' => '', 'label' => __('Don\'t sync products and stock')],
            ['value' => Account::CONCIAR, 'label' => __('In Conciar')],
            ['value' => Account::MAGENTO, 'label' => __('In this shop')],
        ];
    }
}
