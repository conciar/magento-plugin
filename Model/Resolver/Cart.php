<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Resolver;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Quote\Model\Quote;

/**
 * Finds a cart for the customer who asks. Not with Magento's own class for it: a shop can do without
 * the module that has it.
 */
class Cart
{
    /**
     * @param MaskedQuoteIdToQuoteIdInterface $ids
     * @param CartRepositoryInterface $quotes
     */
    public function __construct(private readonly MaskedQuoteIdToQuoteIdInterface $ids, private readonly CartRepositoryInterface $quotes)
    {
    }

    /**
     * The cart, if it is this customer's (or a guest's).
     *
     * @param string $maskedId
     * @param mixed $context
     * @throws GraphQlNoSuchEntityException
     */
    public function get(string $maskedId, $context): Quote
    {
        try {
            $quote = $this->quotes->getActive($this->ids->execute($maskedId), [$context->getExtensionAttributes()->getStore()->getId()]);
        } catch (NoSuchEntityException) {
            $quote = null;
        }
        if (!$quote || (int) $quote->getCustomerId() !== (int) $context->getUserId()) {
            throw new GraphQlNoSuchEntityException(__('Could not find a cart with ID "%masked_cart_id"', ['masked_cart_id' => $maskedId]));
        }

        return $quote;
    }
}
