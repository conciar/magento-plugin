<?php
declare(strict_types=1);

namespace Conciar\Connect\Controller\Adminhtml\Account;

use Magento\Framework\App\Action\HttpGetActionInterface;

/**
 * Back from Conciar. The sign-in has a secret of its own, tied to the admin who started it.
 */
class Finish extends AbstractAccount implements HttpGetActionInterface
{
    /** @var string[] actions that can be opened without the secret key in the address */
    protected $_publicActions = ['finish'];

    /**
     * @inheritdoc
     */
    public function execute()
    {
        return $this->run(function (int $website) {
            $this->account->finish(
                $website,
                (string) $this->getRequest()->getParam('code'),
                (string) $this->getRequest()->getParam('state'),
                (int) $this->_auth->getUser()->getId()
            );
            $this->messageManager->addSuccessMessage(__('Connected to %1. Choose below what to sync.', $this->account->get($website)['organization']['name']));
        });
    }
}
