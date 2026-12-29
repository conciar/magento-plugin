<?php
declare(strict_types=1);

namespace Conciar\Connect\Observer;

use Conciar\Connect\Model\Account;
use Conciar\Connect\Model\State;
use Conciar\Connect\Model\Stock\Backend;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Notes products that were saved, deleted or changed in bulk, so they go to Conciar within a minute.
 */
class ProductChanged implements ObserverInterface
{
    /**
     * @param State $state
     * @param Account $account
     */
    public function __construct(private readonly State $state, private readonly Account $account)
    {
    }

    /**
     * @inheritdoc
     */
    public function execute(Observer $observer)
    {
        if (Backend::$ours) {
            return;
        }
        $event = $observer->getEvent();
        $ids = $event->getData('product') ? [$event->getData('product')->getId()] : (array) $event->getData('product_ids');
        $ids = array_filter(array_map('intval', $ids));
        if (!$ids) {
            return;
        }
        foreach ($this->account->websites() as $website) {
            if ($this->account->owner($website) === Account::MAGENTO) {
                $this->state->db()->insertArray($this->state->table('conciar_change'), ['product_id'], array_values($ids));

                return;
            }
        }
    }
}
