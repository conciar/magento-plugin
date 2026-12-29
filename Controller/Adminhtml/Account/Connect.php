<?php
declare(strict_types=1);

namespace Conciar\Connect\Controller\Adminhtml\Account;

use Magento\Framework\App\Action\HttpPostActionInterface;

/**
 * Start signing in to Conciar.
 */
class Connect extends AbstractAccount implements HttpPostActionInterface
{
    /**
     * @inheritdoc
     */
    public function execute()
    {
        return $this->run(fn (int $website) => $this->account->connect(
            $website,
            (int) $this->_auth->getUser()->getId(),
            // Without a secret key: Magento makes another one for every session.
            $this->_backendUrl->turnOffSecretKey()->getUrl('conciar/account/finish', ['website' => $website])
        ));
    }
}
