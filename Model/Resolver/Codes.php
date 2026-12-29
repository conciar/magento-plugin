<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Resolver;

use Conciar\Connect\Model\Voucher\Codes as CartCodes;
use Conciar\Connect\Model\Voucher\Vouchers;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;

/**
 * The Conciar codes on a cart.
 */
class Codes implements ResolverInterface
{
    /**
     * @param CartCodes $codes
     * @param Vouchers $vouchers
     */
    public function __construct(private readonly CartCodes $codes, private readonly Vouchers $vouchers)
    {
    }

    /**
     * @inheritdoc
     */
    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        $quote = $value['model'];
        $codes = $this->codes->present($quote);
        if ($codes) {
            $this->vouchers->shown((int) $quote->getId(), $this->codes->applied($quote)['codes'] ?? []);
        }

        return array_map(static fn ($code) => $code->getData(), $codes);
    }
}
