<?php
declare(strict_types=1);

namespace Conciar\Connect\Observer;

use Conciar\Connect\Model\Account;
use Conciar\Connect\Model\Api;
use Conciar\Connect\Model\ApiException;
use Conciar\Connect\Model\State;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Message\ManagerInterface;

/**
 * The merchant saved the settings: starts over where that is needed, and tells Conciar its part of them.
 */
class SettingsSaved implements ObserverInterface
{
    /**
     * @param Account $account
     * @param Api $api
     * @param State $state
     * @param ManagerInterface $messages
     */
    public function __construct(
        private readonly Account $account,
        private readonly Api $api,
        private readonly State $state,
        private readonly ManagerInterface $messages
    ) {
    }

    /**
     * @inheritdoc
     */
    public function execute(Observer $observer)
    {
        foreach ($this->account->websites() as $website) {
            $owner = $this->account->setting($website, 'products/owner');
            if ($owner !== (string) $this->state->get($website, 'owner')) {
                // Everything again, for the other direction, and all stock counts.
                $this->state->db()->update($this->state->table('conciar_link'), ['hash' => null], ['website_id = ?' => $website]);
                $this->state->forget($website, 'stock_cursor');
                $this->state->set($website, 'owner', $owner);
            }
            $this->state->forget($website, 'products_run', 'exchanged_at');
            if ($other = $this->account->sharesStockWith($website)) {
                $this->messages->addWarningMessage(
                    __('Products and stock are not synced for this website: it sells from the same stock as "%1", which is connected to another business in Conciar.', $other)
                );
            }
            $this->tell($website);
        }
    }

    /**
     * Conciar itself uses the sales channel and the shipping method.
     *
     * @param int $website
     */
    private function tell(int $website): void
    {
        $account = $this->account->get($website);
        $choice = [
            'sales_channel_id' => (int) $this->account->setting($website, 'orders/sales_channel') ?: null,
            'shipping_method_id' => (int) $this->account->setting($website, 'orders/shipping_method') ?: null,
        ];
        if ($choice['sales_channel_id'] === $account['sales_channel_id'] && $choice['shipping_method_id'] === $account['shipping_method_id']) {
            return;
        }
        try {
            $this->state->set($website, 'account', $this->api->post($website, 'connection', $choice));
        } catch (ApiException $e) {
            $this->messages->addErrorMessage(__('The sales channel and shipping method were not saved in Conciar: %1', $e->getMessage()));
        }
    }
}
