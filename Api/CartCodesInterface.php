<?php
declare(strict_types=1);

namespace Conciar\Connect\Api;

/**
 * Conciar coupons and gift cards on a cart, for shops with a frontend of their own.
 *
 * A cart can have several, next to a coupon of the shop itself.
 *
 * @api
 */
interface CartCodesInterface
{
    /**
     * The codes on a cart.
     *
     * @param int $cartId
     * @return \Conciar\Connect\Api\Data\CodeInterface[]
     */
    public function get($cartId);

    /**
     * Put a code on a cart.
     *
     * @param int $cartId
     * @param string $code
     * @return \Conciar\Connect\Api\Data\CodeInterface[]
     */
    public function add($cartId, $code);

    /**
     * Take a code off a cart.
     *
     * @param int $cartId
     * @param string $id
     * @return \Conciar\Connect\Api\Data\CodeInterface[]
     */
    public function remove($cartId, $id);
}
