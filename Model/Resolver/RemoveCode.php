<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Resolver;

use Conciar\Connect\Api\CartCodesInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;

/**
 * Take a code off a cart.
 */
class RemoveCode implements ResolverInterface
{
    /**
     * @param Cart $carts
     * @param CartCodesInterface $codes
     */
    public function __construct(private readonly Cart $carts, private readonly CartCodesInterface $codes)
    {
    }

    /**
     * @inheritdoc
     */
    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        $quote = $this->carts->get($args['cart_id'], $context);
        try {
            $this->codes->remove((int) $quote->getId(), $args['id']);
        } catch (LocalizedException $e) {
            throw new GraphQlInputException(__($e->getMessage()), $e);
        }

        return ['cart' => ['model' => $quote]];
    }
}
