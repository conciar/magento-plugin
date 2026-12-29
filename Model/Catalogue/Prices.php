<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Catalogue;

use Conciar\Connect\Model\Account;
use Magento\Customer\Api\GroupManagementInterface;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Shipping\Model\Config as Origin;
use Magento\Store\Model\Store;
use Magento\Tax\Api\Data\TaxClassInterfaceFactory;
use Magento\Tax\Api\Data\TaxRateInterfaceFactory;
use Magento\Tax\Api\Data\TaxRuleInterfaceFactory;
use Magento\Tax\Api\TaxClassRepositoryInterface;
use Magento\Tax\Api\TaxRateRepositoryInterface;
use Magento\Tax\Api\TaxRuleRepositoryInterface;
use Magento\Tax\Model\Calculation;
use Magento\Tax\Model\Config;

/**
 * Prices and VAT. Conciar has what the customer pays; a Magento shop chooses whether its prices are
 * with or without VAT, and has classes of products instead of a rate on the product.
 */
class Prices
{
    /** @var array<int, array<int, float>> rate by tax class id, per website */
    private array $rates = [];

    /**
     * @param Account $account
     * @param Config $config
     * @param Calculation $calculation
     * @param CurrencyFactory $currencies
     * @param ResourceConnection $resource
     * @param GroupManagementInterface $groups
     * @param TaxClassRepositoryInterface $classes
     * @param TaxRateRepositoryInterface $rateRepository
     * @param TaxRuleRepositoryInterface $rules
     * @param TaxClassInterfaceFactory $classFactory
     * @param TaxRateInterfaceFactory $rateFactory
     * @param TaxRuleInterfaceFactory $ruleFactory
     */
    public function __construct(
        private readonly Account $account,
        private readonly Config $config,
        private readonly Calculation $calculation,
        private readonly CurrencyFactory $currencies,
        private readonly ResourceConnection $resource,
        private readonly GroupManagementInterface $groups,
        private readonly TaxClassRepositoryInterface $classes,
        private readonly TaxRateRepositoryInterface $rateRepository,
        private readonly TaxRuleRepositoryInterface $rules,
        private readonly TaxClassInterfaceFactory $classFactory,
        private readonly TaxRateInterfaceFactory $rateFactory,
        private readonly TaxRuleInterfaceFactory $ruleFactory
    ) {
    }

    /**
     * Forget what was looked up.
     */
    public function reset(): void
    {
        $this->rates = [];
    }

    /**
     * What decides how prices are stored, for noticing that the merchant changed it.
     *
     * @param int $website
     */
    public function mode(int $website): string
    {
        $store = $this->account->store($website);

        return $store->getBaseCurrencyCode() . (int) $this->config->priceIncludesTax($store)
            . ($this->account->storeSetting($website, Store::XML_PATH_PRICE_SCOPE) ? 'w' . $website : '');
    }

    /**
     * A price from Conciar as this shop stores it.
     *
     * @param int $website
     * @param float $gross
     * @param string|null $currency
     * @param float $rate
     */
    public function toShop(int $website, float $gross, ?string $currency, float $rate): float
    {
        $store = $this->account->store($website);
        $amount = $gross * $this->exchange($currency ?? $store->getBaseCurrencyCode(), $store->getBaseCurrencyCode());

        return round($this->config->priceIncludesTax($store) ? $amount : $amount / (1 + $rate / 100), 4);
    }

    /**
     * A price of this shop as Conciar wants it: in its currency, VAT included.
     *
     * @param int $website
     * @param float $price
     * @param float $rate
     */
    public function toConciar(int $website, float $price, float $rate): float
    {
        $store = $this->account->store($website);
        $currency = $this->account->get($website)['organization']['currency'];
        $gross = $this->config->priceIncludesTax($store) ? $price : $price * (1 + $rate / 100);

        return round($gross * $this->exchange($store->getBaseCurrencyCode(), $currency), 2);
    }

    /**
     * The exchange rate the shop has.
     *
     * @param string $from
     * @param string $to
     */
    private function exchange(string $from, string $to): float
    {
        if ($from === $to) {
            return 1.0;
        }
        $rate = (float) $this->currencies->create()->load($from)->getRate($to);
        if (!$rate) {
            $back = (float) $this->currencies->create()->load($to)->getRate($from);
            $rate = $back ? 1 / $back : 0.0;
        }
        if (!$rate) {
            throw new LocalizedException(__('This website has prices in %1 and Conciar in %2. Add an exchange rate first.', $to, $from));
        }

        return $rate;
    }

    /**
     * The VAT rate of a tax class, for a customer in the shop's own country.
     *
     * @param int $website
     * @param int $classId
     */
    public function rate(int $website, int $classId): float
    {
        return $this->rates($website)[$classId] ?? 0.0;
    }

    /**
     * The rates of all tax classes for products.
     *
     * @param int $website
     * @return array<int, float>
     */
    private function rates(int $website): array
    {
        if (isset($this->rates[$website])) {
            return $this->rates[$website];
        }
        $db = $this->resource->getConnection();
        $ids = $db->fetchCol(
            $db->select()->from($this->resource->getTableName('tax_class'), 'class_id')->where("class_type = 'PRODUCT'")->order('class_id')
        );
        $rates = [];
        $request = $this->calculation->getRateRequest(false, false, false, $this->account->store($website));
        foreach ($ids as $id) {
            $rates[(int) $id] = (float) $this->calculation->getRate($request->setProductClassId((int) $id));
        }

        return $this->rates[$website] = $rates;
    }

    /**
     * The tax class for a rate. Made when the shop has none, for sales in its own country.
     *
     * @param int $website
     * @param float|null $rate null: the class new products get here
     * @return int
     */
    public function classFor(int $website, ?float $rate): int
    {
        $default = (int) $this->account->storeSetting($website, 'tax/classes/default_product_tax_class');
        if ($rate === null) {
            return $default;
        }
        $rates = $this->rates($website);
        if (isset($rates[$default]) && abs($rates[$default] - $rate) < 0.001) {
            return $default;
        }
        foreach ($rates as $id => $has) {
            if (abs($has - $rate) < 0.001) {
                return $id;
            }
        }
        if ($rate < 0.001) {
            return 0;
        }

        $country = $this->account->storeSetting($website, Origin::XML_PATH_ORIGIN_COUNTRY_ID) ?: 'NL';
        $name = 'Conciar ' . $country . ' ' . rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.') . '%';
        $class = $this->existing('tax_class', 'class_id', 'class_name', $name)
            ?: (int) $this->classes->save($this->classFactory->create()->setClassName($name)->setClassType('PRODUCT'));
        $rateId = $this->existing('tax_calculation_rate', 'tax_calculation_rate_id', 'code', $name)
            ?: (int) $this->rateRepository->save(
                $this->rateFactory->create()->setCode($name)->setTaxCountryId($country)->setTaxRegionId(0)->setTaxPostcode('*')->setRate($rate)
            )->getId();
        if (!$this->existing('tax_calculation_rule', 'tax_calculation_rule_id', 'code', $name)) {
            $customers = [(int) $this->groups->getDefaultGroup($this->account->store($website)->getId())->getTaxClassId()];
            $guests = (int) $this->groups->getNotLoggedInGroup()->getTaxClassId();
            $this->rules->save(
                $this->ruleFactory->create()->setCode($name)->setPriority(0)->setPosition(0)->setCalculateSubtotal(false)
                    ->setCustomerTaxClassIds(array_values(array_unique([...$customers, $guests])))->setProductTaxClassIds([$class])->setTaxRateIds([$rateId])
            );
        }
        $this->rates[$website][$class] = $rate;

        return $class;
    }

    /**
     * Something with this name, made here before.
     *
     * @param string $table
     * @param string $id
     * @param string $column
     * @param string $name
     */
    private function existing(string $table, string $id, string $column, string $name): int
    {
        $db = $this->resource->getConnection();

        return (int) $db->fetchOne($db->select()->from($this->resource->getTableName($table), $id)->where($column . ' = ?', $name)->limit(1));
    }
}
