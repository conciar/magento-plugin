<?php
declare(strict_types=1);

namespace Conciar\Connect\Controller\Adminhtml\Account;

use Magento\Framework\App\Action\HttpPostActionInterface;

/**
 * End the connection.
 */
class Disconnect extends AbstractAccount implements HttpPostActionInterface
{
    /**
     * @inheritdoc
     */
    public function execute()
    {
        return $this->run(function (int $website) {
            $this->account->disconnect($website)
                ? $this->messageManager->addSuccessMessage(__('Disconnected. Your products and orders stay as they are, and connecting again picks up where it stopped.'))
                : $this->messageManager->addWarningMessage(__('Disconnected here, but Conciar could not be reached. Remove this shop in Conciar too.'));
        });
    }
}
