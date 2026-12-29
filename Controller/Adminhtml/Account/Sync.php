<?php
declare(strict_types=1);

namespace Conciar\Connect\Controller\Adminhtml\Account;

use Magento\Framework\App\Action\HttpPostActionInterface;

/**
 * Send refused orders again, and sync now.
 */
class Sync extends AbstractAccount implements HttpPostActionInterface
{
    /**
     * @inheritdoc
     */
    public function execute()
    {
        return $this->run(function (int $website) {
            $this->account->refresh($website);
            $this->sync->retry($website);
            $this->sync->exchange($website, true);
            $this->messageManager->addSuccessMessage(__('Orders, stock and shipments are up to date. Products follow in the background.'));
        });
    }
}
