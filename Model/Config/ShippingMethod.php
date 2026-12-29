<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Config;

use Conciar\Connect\Model\Account;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * Shipping methods of the business in Conciar.
 */
class ShippingMethod implements OptionSourceInterface
{
    /**
     * @param Scope $scope
     * @param Account $account
     */
    public function __construct(private readonly Scope $scope, private readonly Account $account)
    {
    }

    /**
     * @inheritdoc
     */
    public function toOptionArray()
    {
        $account = $this->account->get((int) $this->scope->website());
        $options = [['value' => '', 'label' => __('Choose automatically')]];
        foreach ($account['shipping_methods'] ?? [] as $row) {
            $options[] = ['value' => (string) $row['id'], 'label' => $row['name']];
        }

        return $options;
    }
}
