<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Resolver;

use Conciar\Connect\Model\Voucher\Codes;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;

/**
 * What is paid with gift cards.
 */
class GiftCardAmount implements ResolverInterface
{
    /**
     * @inheritdoc
     */
    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        $quote = $value['model'];

        return [
            'value' => (float) Codes::address($quote)->getData('conciar_gift_card_amount'),
            'currency' => $quote->getQuoteCurrencyCode(),
        ];
    }
}
