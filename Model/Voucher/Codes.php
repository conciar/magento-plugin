<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Voucher;

use Conciar\Connect\Api\Data\CodeInterface;
use Conciar\Connect\Api\Data\CodeInterfaceFactory;
use Conciar\Connect\Model\Account;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\SalesRule\Model\CouponFactory;
use Magento\SalesRule\Model\Spi\CodeLimitManagerInterface;

/**
 * The Conciar codes on a cart. Apart from Magento's own coupon, of which a cart has only one.
 */
class Codes
{
    private const MOST = 10;

    /**
     * @param Account $account
     * @param CartRepositoryInterface $quotes
     * @param CouponFactory $coupons
     * @param CodeLimitManagerInterface $limit
     * @param CodeInterfaceFactory $codes
     * @param Json $json
     */
    public function __construct(
        private readonly Account $account,
        private readonly CartRepositoryInterface $quotes,
        private readonly CouponFactory $coupons,
        private readonly CodeLimitManagerInterface $limit,
        private readonly CodeInterfaceFactory $codes,
        private readonly Json $json
    ) {
    }

    /**
     * The codes the customer entered.
     *
     * @param Quote $quote
     * @return string[]
     */
    public function of(Quote $quote): array
    {
        return $quote->getData('conciar_codes') ? $this->json->unserialize($quote->getData('conciar_codes')) : [];
    }

    /**
     * Change the codes.
     *
     * @param Quote $quote
     * @param string[] $codes
     */
    public function set(Quote $quote, array $codes): void
    {
        $quote->setData('conciar_codes', $codes ? $this->json->serialize(array_values($codes)) : null);
    }

    /**
     * Whether a code should be looked up in Conciar: a coupon of the shop itself goes first.
     *
     * @param Quote $quote
     * @param string $code
     */
    public function mayBeOurs(Quote $quote, string $code): bool
    {
        return $code !== '' && mb_strlen($code) <= 64 && $quote->getItemsCount() && !$quote->getIsMultiShipping()
            && $this->account->takesVouchers((int) $quote->getStore()->getWebsiteId())
            && !$this->coupons->create()->loadByCode($code)->getId();
    }

    /**
     * Put a code on a cart.
     *
     * @param Quote $quote
     * @param string $code
     * @return bool false when Conciar doesn't know it
     * @throws LocalizedException when it can't be used
     */
    public function add(Quote $quote, string $code): bool
    {
        $before = $this->of($quote);
        if (in_array(mb_strtolower($code), array_map('mb_strtolower', $before), true)) {
            return true;
        }
        if (count($before) >= self::MOST) {
            throw new CouldNotSaveException(__('You can use up to %1 codes.', self::MOST));
        }
        $this->limit->checkRequest($code); // Magento's own brake on guessing codes.
        $this->set($quote, [...$before, $code]);
        $this->collect($quote);

        $applied = $this->applied($quote);
        $refused = $quote->getData('conciar_refused')[$code] ?? null;
        if ($refused || !empty($applied['down'])) {
            $this->set($quote, $before);
            $this->collect($quote);
            if (!$refused) {
                throw new CouldNotSaveException(__('This code can\'t be checked right now. Try again in a moment.'));
            }
            if ($refused['reason'] !== 'unknown') {
                throw new CouldNotSaveException(__($refused['message']));
            }
            $quote->setTotalsCollectedFlag(false); // Magento tries the code next, and works out the totals with it.

            return false;
        }
        $this->quotes->save($quote);

        return true;
    }

    /**
     * Take a code off a cart.
     *
     * @param Quote $quote
     * @param string $id
     * @throws NoSuchEntityException
     */
    public function remove(Quote $quote, string $id): void
    {
        $codes = $this->of($quote);
        $left = array_filter($codes, static fn (string $code) => self::id($code) !== $id);
        if (count($left) === count($codes)) {
            throw new NoSuchEntityException(__('This code is not on the cart.'));
        }
        $this->set($quote, $left);
        $this->collect($quote);
        $this->quotes->save($quote);
    }

    /**
     * Work out the totals again.
     *
     * @param Quote $quote
     */
    public function collect(Quote $quote): void
    {
        $quote->getShippingAddress()->setCollectShippingRates(true);
        $quote->setTotalsCollectedFlag(false)->collectTotals();
    }

    /**
     * What the codes were worth when the totals were worked out last.
     *
     * @param Quote $quote
     */
    public function applied(Quote $quote): array
    {
        $json = self::address($quote)->getData('conciar_applied');

        return $json ? $this->json->unserialize($json) : [];
    }

    /**
     * Keep what the codes are worth on the address, from where Magento copies it to the order.
     *
     * @param Quote $quote
     * @param array $applied
     */
    public function keep(Quote $quote, array $applied): void
    {
        self::address($quote)->setData('conciar_applied', $applied ? $this->json->serialize($applied) : null);
    }

    /**
     * The address with the totals.
     *
     * @param Quote $quote
     */
    public static function address(Quote $quote): Address
    {
        return $quote->isVirtual() ? $quote->getBillingAddress() : $quote->getShippingAddress();
    }

    /**
     * For the cart and the checkout.
     *
     * @param Quote $quote
     * @return CodeInterface[]
     */
    public function present(Quote $quote): array
    {
        $applied = $this->applied($quote)['codes'] ?? [];
        $result = [];
        foreach ($this->of($quote) as $i => $code) {
            $row = $applied[$i] ?? null;
            $result[] = $this->codes->create()
                ->setId(self::id($code))
                ->setKind((string) ($row['kind'] ?? ''))
                ->setLabel((string) ($row['label'] ?? '…' . mb_substr($code, -4)))
                ->setAmount((float) ($row['amount'] ?? 0));
        }

        return $result;
    }

    /**
     * What a shop's frontend calls a code. The code itself is money.
     *
     * @param string $code
     */
    private static function id(string $code): string
    {
        return substr(hash('sha256', 'conciar' . mb_strtolower($code)), 0, 16);
    }
}
