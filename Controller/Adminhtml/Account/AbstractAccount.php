<?php
declare(strict_types=1);

namespace Conciar\Connect\Controller\Adminhtml\Account;

use Conciar\Connect\Model\Account;
use Conciar\Connect\Model\ApiException;
use Conciar\Connect\Model\Sync;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect;
use Psr\Log\LoggerInterface;

/**
 * The buttons on the settings page.
 */
abstract class AbstractAccount extends Action
{
    public const ADMIN_RESOURCE = 'Conciar_Connect::config';

    /**
     * @param Context $context
     * @param Account $account
     * @param Sync $sync
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        protected readonly Account $account,
        protected readonly Sync $sync,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Do it, and go back to the settings.
     *
     * @param callable $action may answer with a page to go to instead
     */
    protected function run(callable $action): Redirect
    {
        $redirect = $this->resultRedirectFactory->create();
        $website = $this->website();
        try {
            $url = $action($website);
            if (is_string($url)) {
                return $redirect->setUrl($url);
            }
        } catch (ApiException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Exception $e) {
            $this->logger->error('Conciar: ' . $e->getMessage(), ['exception' => $e]);
            $this->messageManager->addErrorMessage(__('Something went wrong. The details are in the log.'));
        }

        return $redirect->setPath('adminhtml/system_config/edit', ['section' => 'conciar', 'website' => $website]);
    }

    /**
     * The website the button is for.
     */
    protected function website(): int
    {
        return (int) $this->getRequest()->getParam('website');
    }
}
