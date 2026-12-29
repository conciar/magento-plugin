<?php
declare(strict_types=1);

namespace Conciar\Connect\Api\Data;

/**
 * A Conciar coupon or gift card on a cart.
 *
 * @api
 */
interface CodeInterface
{
    /**
     * What to remove it by.
     *
     * @return string
     */
    public function getId();

    /**
     * Set the id.
     *
     * @param string $id
     * @return $this
     */
    public function setId($id);

    /**
     * Either "coupon" or "gift_card", or empty while Conciar can't be reached.
     *
     * @return string
     */
    public function getKind();

    /**
     * Set the kind.
     *
     * @param string $kind
     * @return $this
     */
    public function setKind($kind);

    /**
     * What to show: the coupon code, or the last characters of a gift card.
     *
     * @return string
     */
    public function getLabel();

    /**
     * Set the label.
     *
     * @param string $label
     * @return $this
     */
    public function setLabel($label);

    /**
     * What it takes off, in the currency of the cart.
     *
     * @return float
     */
    public function getAmount();

    /**
     * Set the amount.
     *
     * @param float $amount
     * @return $this
     */
    public function setAmount($amount);
}
