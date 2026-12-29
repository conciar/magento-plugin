<?php
declare(strict_types=1);

namespace Conciar\Connect\Observer;

use Conciar\Connect\Model\Order\Book;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;

/**
 * Notes that an order was placed or changed. Invoices, shipments and credit memos save their order too.
 */
class OrderSaved implements ObserverInterface
{
    /**
     * @param Book $book
     */
    public function __construct(private readonly Book $book)
    {
    }

    /**
     * @inheritdoc
     */
    public function execute(Observer $observer)
    {
        $order = $observer->getEvent()->getData('order');
        if ($order instanceof Order && $order->getId()) {
            $this->book->changed($order);
        }
    }
}
