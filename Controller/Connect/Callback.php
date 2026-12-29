<?php
declare(strict_types=1);

namespace Conciar\Connect\Controller\Connect;

use Conciar\Connect\Model\Account;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;

/**
 * Where Conciar sends the merchant back to. It passes the answer on to the admin, whose address stays
 * secret: only someone with the secret of a sign-in that is going on is sent there.
 */
class Callback implements HttpGetActionInterface
{
    /**
     * @param RequestInterface $request
     * @param Account $account
     * @param RedirectFactory $redirects
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly Account $account,
        private readonly RedirectFactory $redirects
    ) {
    }

    /**
     * @inheritdoc
     */
    public function execute(): Redirect
    {
        $state = (string) $this->request->getParam('state');
        $login = $this->account->login((int) $this->request->getParam('website'), $state);
        $redirect = $this->redirects->create();
        $redirect->setHeader('Cache-Control', 'no-store', true);
        $redirect->setHeader('Referrer-Policy', 'no-referrer', true);
        if (!$login) {
            return $redirect->setPath('/');
        }

        return $redirect->setUrl($login['return'] . '?' . http_build_query(['code' => (string) $this->request->getParam('code'), 'state' => $state]));
    }
}
