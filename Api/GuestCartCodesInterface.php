<?php
declare(strict_types=1);

namespace Conciar\Connect\Api;

/**
 * Conciar coupons and gift cards on a cart, for customers without an account.
 *
 * A cart can have several, next to a coupon of the shop itself.
 *
 * @api
 */
interface GuestCartCodesInterface
{
    /**
     * The codes on a cart.
     *
     * @param string $cartId
     * @return \Conciar\Connect\Api\Data\CodeInterface[]
     */
    public function get($cartId);

    /**
     * Put a code on a cart.
     *
     * @param string $cartId
     * @param string $code
     * @return \Conciar\Connect\Api\Data\CodeInterface[]
     */
    public function add($cartId, $code);

    /**
     * Take a code off a cart.
     *
     * @param string $cartId
     * @param string $id
     * @return \Conciar\Connect\Api\Data\CodeInterface[]
     */
    public function remove($cartId, $id);
}
