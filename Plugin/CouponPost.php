<?php
declare(strict_types=1);

namespace Conciar\Connect\Plugin;

use Conciar\Connect\Model\Voucher\Codes;
use Magento\Checkout\Controller\Cart\CouponPost as Controller;
use Magento\Checkout\Model\Session;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;

/**
 * Conciar codes in the discount code field of the cart page, which does not use the coupon service.
 */
class CouponPost
{
    /**
     * @param Codes $codes
     * @param Session $session
     * @param ManagerInterface $messages
     * @param RedirectFactory $redirects
     */
    public function __construct(
        private readonly Codes $codes,
        private readonly Session $session,
        private readonly ManagerInterface $messages,
        private readonly RedirectFactory $redirects
    ) {
    }

    /**
     * Try Conciar with a code the shop itself doesn't have.
     *
     * @param Controller $subject
     * @param callable $proceed
     */
    public function aroundExecute(Controller $subject, callable $proceed)
    {
        $code = trim((string) $subject->getRequest()->getParam('coupon_code', ''));
        $quote = $this->session->getQuote();
        if ((int) $subject->getRequest()->getParam('remove') === 1 || !$this->codes->mayBeOurs($quote, $code)) {
            return $proceed();
        }
        try {
            if (!$this->codes->add($quote, $code)) {
                return $proceed();
            }
            $this->messages->addSuccessMessage(__('Your code was applied.'));
        } catch (LocalizedException $e) {
            $this->messages->addErrorMessage($e->getMessage());
        }

        return $this->redirects->create()->setPath('checkout/cart');
    }
}
