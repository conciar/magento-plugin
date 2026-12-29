<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Order;

use Magento\Quote\Model\Quote\Item\AbstractItem;
use Magento\Sales\Model\Order\Item;

/**
 * The parts of a cart or an order: a configurable product and its variant are two rows, a bundle has a
 * row for itself and one for each product in it.
 */
class Items
{
    /** Products with stock of their own. */
    public const COUNTED = ['simple', 'virtual', 'downloadable'];

    /**
     * What was bought: per part the row with the price (null when the price is on another part) and the
     * row of the product that leaves the shelf (null for a product that is only a price).
     *
     * @param iterable<AbstractItem|Item> $items
     * @return array<int, array{price: AbstractItem|Item|null, product: AbstractItem|Item|null}>
     */
    public static function parts(iterable $items): array
    {
        $parts = [];
        foreach ($items as $item) {
            if ($item->getParentItemId() || $item->getParentItem()) {
                continue;
            }
            $children = $item instanceof Item ? $item->getChildrenItems() : $item->getChildren();
            if (!$children) {
                $parts[] = ['price' => $item, 'product' => in_array($item->getProductType(), self::COUNTED, true) ? $item : null];
            } elseif ($item->getProductType() === 'configurable') {
                $parts[] = ['price' => $item, 'product' => reset($children)];
            } else {
                $separate = $item->isChildrenCalculated();
                if (!$separate) {
                    $parts[] = ['price' => $item, 'product' => null];
                }
                foreach ($children as $child) {
                    $parts[] = ['price' => $separate ? $child : null, 'product' => $child];
                }
            }
        }

        return $parts;
    }
}
