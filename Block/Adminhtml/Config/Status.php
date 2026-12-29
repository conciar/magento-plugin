<?php
declare(strict_types=1);

namespace Conciar\Connect\Block\Adminhtml\Config;

use Conciar\Connect\Model\Account;
use Conciar\Connect\Model\Api;
use Conciar\Connect\Model\Config\Scope;
use Conciar\Connect\Model\Links;
use Conciar\Connect\Model\Order\Book;
use Conciar\Connect\Model\State;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * The top of the settings page: the connection, what is waiting and what went wrong.
 */
class Status extends Field
{
    /**
     * @var string
     */
    protected $_template = 'Conciar_Connect::status.phtml';

    /**
     * @param Context $context
     * @param Scope $scope
     * @param Account $account
     * @param State $state
     * @param Links $links
     * @param Book $book
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Scope $scope,
        private readonly Account $account,
        private readonly State $state,
        private readonly Links $links,
        private readonly Book $book,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @inheritdoc
     */
    public function render(AbstractElement $element)
    {
        return '<tr id="row_' . $element->getHtmlId() . '"><td colspan="5">' . $this->_toHtml() . '</td></tr>';
    }

    /**
     * The website these settings are for; null when one has to be chosen first.
     */
    public function getWebsite(): ?int
    {
        return $this->scope->website();
    }

    /**
     * What Conciar said about the connection.
     */
    public function getAccount(): ?array
    {
        return $this->account->get((int) $this->getWebsite());
    }

    /**
     * Either "reconnect", "subscription" or nothing.
     */
    public function getProblem(): string
    {
        return (string) $this->state->get((int) $this->getWebsite(), Api::PROBLEM);
    }

    /**
     * The website that already counts this stock for another business.
     */
    public function getStockClash(): ?string
    {
        return $this->account->sharesStockWith((int) $this->getWebsite());
    }

    /**
     * Where a button goes.
     *
     * @param string $action
     */
    public function getActionUrl(string $action): string
    {
        return $this->getUrl('conciar/account/' . $action, ['website' => $this->getWebsite()]);
    }

    /**
     * What is done and what is waiting.
     *
     * @return array<string, string>
     */
    public function getFigures(): array
    {
        $website = (int) $this->getWebsite();
        $orders = $this->book->summary($website);
        $run = $this->state->get($website, 'products_run');
        $last = $this->state->get($website, 'exchanged_at');
        $corrections = (int) $this->state->db()->fetchOne(
            $this->state->db()->select()->from($this->state->table('conciar_correction'), 'COUNT(*)')->where('website_id = ?', $website)
        );

        return array_filter([
            (string) __('Linked products') => $this->links->count($website) . ($run && !$run['done'] ? ' (' . __('syncing now') . ')' : ''),
            (string) __('Orders in Conciar') => (string) $orders['sent'],
            (string) __('Orders waiting') => (string) $orders['waiting'],
            (string) __('Stock changes waiting') => (string) $corrections,
            (string) __('Last sync') => $last ? $this->formatDate(date('Y-m-d H:i:s', $last), \IntlDateFormatter::MEDIUM, true) : (string) __('Not yet. This takes a few minutes, and needs Magento\'s cron job.'),
        ], static fn (string $value) => $value !== '');
    }

    /**
     * What needs attention.
     *
     * @return array<int, array{title: string, message: string, url: string|null}>
     */
    public function getErrors(): array
    {
        $website = (int) $this->getWebsite();
        $errors = [];
        foreach (['exchange_error', 'products_error'] as $name) {
            if ($error = $this->state->get($website, $name)) {
                $errors[] = ['title' => (string) __('Sync'), 'message' => $error['message'] . ' ' . __('It is tried again by itself.'), 'url' => null];
            }
        }
        foreach ($this->book->summary($website)['errors'] as $order) {
            $errors[] = [
                'title' => (string) __('Order %1', $order['name']), 'message' => $order['message'],
                'url' => $this->getUrl('sales/order/view', ['order_id' => $order['id']]),
            ];
        }
        foreach ($this->state->get($website, 'failed_shipments') ?? [] as $row) {
            $errors[] = [
                'title' => (string) __('Shipment from Conciar'), 'message' => $row['message'],
                'url' => $this->getUrl('sales/order/view', ['order_id' => $row['id']]),
            ];
        }
        foreach ($this->state->get($website, 'product_problems') ?? [] as $problem) {
            $errors[] = ['title' => $problem['name'], 'message' => $problem['message'], 'url' => null];
        }

        return $errors;
    }
}
