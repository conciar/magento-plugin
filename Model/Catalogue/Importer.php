<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Catalogue;

use Conciar\Connect\Model\Account;
use Conciar\Connect\Model\Api;
use Conciar\Connect\Model\ApiException;
use Conciar\Connect\Model\Links;
use Conciar\Connect\Model\State;
use Conciar\Connect\Model\Stock\Backend;
use Conciar\Connect\Model\Stock\Stock;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ProductFactory;
use Magento\ConfigurableProduct\Helper\Product\Options\Factory as OptionsFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\Exception\UrlAlreadyExistsException;
use Psr\Log\LoggerInterface;

/**
 * Products from Conciar, when Conciar owns them. A run goes through all pages and switches off what is
 * no longer there.
 */
class Importer
{
    /** Products without a SKU get one: this and their number in Conciar. */
    private const PREFIX = 'CNC-';

    private const PAGE = 25;

    /**
     * @param State $state
     * @param Api $api
     * @param Account $account
     * @param Links $links
     * @param Stock $stock
     * @param Attributes $attributes
     * @param Prices $prices
     * @param Images $images
     * @param Categories $categories
     * @param ProductRepositoryInterface $products
     * @param ProductFactory $factory
     * @param Action $action
     * @param OptionsFactory $options
     * @param StoreManagerInterface $stores
     * @param Json $json
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly State $state,
        private readonly Api $api,
        private readonly Account $account,
        private readonly Links $links,
        private readonly Stock $stock,
        private readonly Attributes $attributes,
        private readonly Prices $prices,
        private readonly Images $images,
        private readonly Categories $categories,
        private readonly ProductRepositoryInterface $products,
        private readonly ProductFactory $factory,
        private readonly Action $action,
        private readonly OptionsFactory $options,
        private readonly StoreManagerInterface $stores,
        private readonly Json $json,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * One page of a run.
     *
     * @param int $website
     * @param string $run
     * @param int $after
     * @return int|null where the next page starts, null when the run is complete
     * @throws ApiException
     */
    public function page(int $website, string $run, int $after): ?int
    {
        $this->attributes->reset();
        $this->prices->reset();
        $this->categories->reset();
        $held = $this->stock->held($website);
        $answer = $this->api->get($website, 'products', ['after' => $after, 'limit' => self::PAGE], 60);
        $problems = $after ? (array) $this->state->get($website, 'product_problems') : [];

        $rows = [];
        foreach ($answer['products'] as $data) {
            try {
                $this->inAdminScope(fn () => Backend::quietly(fn () => $this->save($website, $data, $run)));
            } catch (\Throwable $e) {
                $this->logger->error("Conciar product {$data['id']} could not be saved: " . $e->getMessage(), ['exception' => $e]);
                $problems[] = ['name' => $data['name'], 'message' => mb_substr($e->getMessage(), 0, 300)];
                // It is still sold in Conciar, so the end of the run must not switch it off.
                $this->seen($website, (int) $data['id'], $run);
                continue;
            }
            $rows[] = ['type' => 'product', 'id' => $data['id'], 'available' => $data['out_of_stock'] ? 0 : $data['available']];
            foreach ($data['variants'] as $variant) {
                $rows[] = ['type' => 'variant', 'id' => $variant['id'], 'available' => $variant['out_of_stock'] ? 0 : $variant['available']];
            }
        }
        $this->stock->apply($website, $rows, $held);
        $this->state->set($website, 'product_problems', array_slice($problems, 0, 20));

        if ($answer['next'] !== null) {
            return (int) $answer['next'];
        }
        $this->switchOff($website, $run);

        return null;
    }

    /**
     * Save values for all store views, not for the one that happens to be current.
     *
     * @param callable $work
     */
    private function inAdminScope(callable $work): void
    {
        $current = $this->stores->getStore()->getId();
        $this->stores->setCurrentStore(Store::DEFAULT_STORE_ID);
        try {
            $work();
        } finally {
            $this->stores->setCurrentStore($current);
        }
    }

    /**
     * Note that this run came across a product.
     *
     * @param int $website
     * @param int $conciarId
     * @param string $run
     */
    private function seen(int $website, int $conciarId, string $run): void
    {
        $this->state->db()->update(
            $this->state->table('conciar_link'),
            ['run' => $run],
            ['website_id = ?' => $website, 'conciar_id = ?' => $conciarId, 'run IS NOT NULL']
        );
    }

    /**
     * Save one product with its variants, unless nothing changed.
     *
     * @param int $website
     * @param array $data
     * @param string $run
     */
    private function save(int $website, array $data, string $run): void
    {
        $link = $this->links->find($website, (int) $data['id']);
        $product = $this->load((int) ($link['product_id'] ?? 0)) ?? $this->bySku($website, $data['sku'], (string) $data['id']);

        // What is available changes all the time and has its own way (Stock).
        $content = $data;
        unset($content['available']);
        $content['variants'] = array_map(static fn (array $v) => array_diff_key($v, ['available' => true]), $data['variants']);
        $hash = hash('sha256', $this->json->serialize([$content, $this->prices->mode($website), 1]));
        if ($product && $link && $link['hash'] === $hash) {
            $this->seen($website, (int) $data['id'], $run);

            return;
        }

        $new = $product === null;
        $type = $data['variants'] ? 'configurable' : ($data['digital'] ? 'virtual' : 'simple');
        if ($new) {
            $product = $this->blank($type, $data['sku'], (string) $data['id']);
        } elseif (($type === 'configurable') !== ($product->getTypeId() === 'configurable')) {
            throw new LocalizedException($type === 'configurable'
                ? __('It has variants in Conciar but not in this shop. Delete it here, or give one of the two another SKU.')
                : __('It has variants in this shop but not in Conciar. Delete it here, or give one of the two another SKU.'));
        }

        $taxClass = $this->prices->classFor($website, $data['tax_rate'] === null ? null : (float) $data['tax_rate']);
        $rate = $data['tax_rate'] === null ? $this->prices->rate($website, $taxClass) : (float) $data['tax_rate'];
        $before = $link && $link['data'] ? $this->json->unserialize($link['data']) : [];
        $variants = $this->variants($data['variants']);

        $links = [];
        $childIds = [];
        foreach ($variants as $variant) {
            $child = $this->saveVariant($website, $data, $variant, $taxClass, $rate);
            $childIds[] = (int) $child->getId();
            $links[] = [(int) $child->getId(), (int) $variant['id'], $variant['out_of_stock']];
        }

        $categories = $this->categories->idsFor($website, $data['categories']);
        $product->setCategoryIds(array_values(array_unique(array_map('intval', [
            ...array_diff($product->getCategoryIds() ?: [], $before['categories'] ?? []), // the merchant's own
            ...$categories,
        ]))));
        $this->common($website, $product, $data, $taxClass);
        $product->setName(mb_substr($data['name'], 0, 255));
        if ($new && $product->formatUrlKey($product->getName()) === '') {
            $product->setUrlKey('product-' . $data['id']); // a name like "茶"
        }
        $product->setData('description', $data['description']);
        $product->setStatus($data['price'] !== null || $variants ? Status::STATUS_ENABLED : Status::STATUS_DISABLED);
        if ($new || $link === null) {
            $product->setVisibility(Visibility::VISIBILITY_BOTH);
        }
        if ($type === 'configurable') {
            $this->configure($product, $variants, $childIds);
        } else {
            $this->price($website, $product, $data, $rate);
        }
        $this->stockData($product, $data, $new, $link);
        if (!$data['manufacturer']) {
            $product->setData('manufacturer', null);
        } else {
            $this->attributes->addToSet((int) $product->getAttributeSetId(), 'manufacturer');
            $product->setData('manufacturer', $this->attributes->option('manufacturer', $data['manufacturer']));
        }

        $known = array_map(static fn ($e) => (int) $e->getId(), $product->getMediaGalleryEntries() ?? []);
        $earlier = $this->images->earlier($product, $before['images'] ?? []);
        $pictures = $this->images->put($product, $data['images'], $earlier);
        $placed = $product->getData('conciar_new_images') ?? [];
        $product->unsetData('conciar_new_images');
        $saved = $this->persist($website, $product, $new, (string) $data['id']);

        $this->texts($website, $saved, $data);
        $this->websitePrice($website, $saved, $type === 'configurable' ? null : $data, $rate);
        $this->links->save($website, (int) $saved->getId(), (int) $data['id'], 0, [
            'name' => mb_substr($data['name'], 0, 255),
            'hash' => $pictures === null ? null : $hash, // A picture failed. Without a hash the next run tries it again.
            'run' => $run,
            'switched_off' => 0,
            'sold_out' => (int) $data['out_of_stock'],
            'data' => ['categories' => $categories, 'images' => $this->images->placed($saved, $data['images'], $earlier, $known, $placed)],
        ]);
        foreach ($links as [$productId, $variantId, $soldOut]) {
            $this->links->save($website, $productId, (int) $data['id'], $variantId, ['run' => $run, 'switched_off' => 0, 'sold_out' => (int) $soldOut]);
        }
    }

    /**
     * Save the simple product behind a variant.
     *
     * @param int $website
     * @param array $data
     * @param array $variant
     * @param int $taxClass
     * @param float $rate
     */
    private function saveVariant(int $website, array $data, array $variant, int $taxClass, float $rate): Product
    {
        $link = $this->links->find($website, (int) $data['id'], (int) $variant['id']);
        $child = $this->load((int) ($link['product_id'] ?? 0)) ?? $this->bySku($website, $variant['sku'], $data['id'] . '-' . $variant['id']);
        $new = $child === null;
        if ($new) {
            $child = $this->blank($data['digital'] ? 'virtual' : 'simple', $variant['sku'], $data['id'] . '-' . $variant['id']);
            $child->setVisibility(Visibility::VISIBILITY_NOT_VISIBLE);
            $child->setUrlKey($child->formatUrlKey($data['name'] . '-' . $child->getSku()));
        } elseif ($child->getTypeId() === 'configurable') {
            throw new LocalizedException(__('Its variant "%1" has the SKU of a product with variants in this shop.', $child->getSku()));
        }
        $this->common($website, $child, ['barcode' => $variant['barcode']] + $data, $taxClass);
        $child->setName(mb_substr($data['name'] . ' - ' . implode(' / ', array_column($variant['options'], 'value')), 0, 255));
        $child->setStatus(Status::STATUS_ENABLED);
        foreach ($variant['values'] as $code => $optionId) {
            $this->attributes->addToSet((int) $child->getAttributeSetId(), $code);
            $child->setData($code, $optionId);
        }
        $price = $variant['price'] === null ? $data : $variant;
        $this->price($website, $child, $price, $rate);
        $this->stockData($child, $variant, $new, $link);
        $saved = $this->persist($website, $child, $new, $data['id'] . '-' . $variant['id']);
        $this->websitePrice($website, $saved, $price, $rate);

        return $saved;
    }

    /**
     * A new product.
     *
     * @param string $type
     * @param string|null $sku
     * @param string $conciarId
     */
    private function blank(string $type, ?string $sku, string $conciarId): Product
    {
        $product = $this->factory->create();
        $product->setTypeId($type)->setAttributeSetId($this->attributes->defaultSet())->setSku($this->freeSku($sku, $conciarId))->setStoreId(0);

        return $product;
    }

    /**
     * What a product and its variants share.
     *
     * @param int $website
     * @param Product $product
     * @param array $data
     * @param int $taxClass
     */
    private function common(int $website, Product $product, array $data, int $taxClass): void
    {
        $product->setStoreId(0);
        $product->setWebsiteIds(array_values(array_unique([...array_map('intval', $product->getWebsiteIds() ?: []), $website])));
        $product->setData('tax_class_id', $taxClass);
        if ($data['weight_grams'] !== null) {
            $perUnit = $this->account->storeSetting($website, 'general/locale/weight_unit') === 'kgs' ? 1000 : 453.59237;
            $product->setWeight(round($data['weight_grams'] / $perUnit, 4));
        }
        if ($data['barcode'] || $this->attributes->barcode()) {
            $code = $this->attributes->barcode(true);
            $this->attributes->addToSet((int) $product->getAttributeSetId(), $code);
            $product->setData($code, $data['barcode']);
        }
    }

    /**
     * Set the price. With a price it was before, the lower one is a special price.
     *
     * @param int $website
     * @param Product $product
     * @param array $data
     * @param float $rate
     */
    private function price(int $website, Product $product, array $data, float $rate): void
    {
        foreach ($this->priceValues($website, $data, $rate) as $code => $value) {
            $product->setData($code, $value);
        }
    }

    /**
     * The price attributes.
     *
     * @param int $website
     * @param array $data
     * @param float $rate
     */
    private function priceValues(int $website, array $data, float $rate): array
    {
        $price = $this->prices->toShop($website, (float) $data['price'], $data['currency'], $rate);
        $was = $data['compare_price'] === null ? null : $this->prices->toShop($website, (float) $data['compare_price'], $data['currency'], $rate);

        return $was > $price
            ? ['price' => $was, 'special_price' => $price]
            : ['price' => $price, 'special_price' => null, 'special_from_date' => null, 'special_to_date' => null];
    }

    /**
     * A shop with prices per website has them apart from the product itself.
     *
     * @param int $website
     * @param Product $product
     * @param array|null $data
     * @param float $rate
     */
    private function websitePrice(int $website, Product $product, ?array $data, float $rate): void
    {
        if ($data && $data['price'] !== null && $this->account->storeSetting($website, Store::XML_PATH_PRICE_SCOPE)) {
            $values = array_diff_key($this->priceValues($website, $data, $rate), ['special_from_date' => 1, 'special_to_date' => 1]);
            $this->action->updateAttributes([(int) $product->getId()], $values, (int) $this->account->store($website)->getId());
        }
    }

    /**
     * Names and descriptions of the store views in another language.
     *
     * @param int $website
     * @param Product $product
     * @param array $data
     */
    private function texts(int $website, Product $product, array $data): void
    {
        foreach ($this->stores->getWebsite($website)->getStores() as $store) {
            $text = self::translation((array) $data['translations'], (string) $store->getConfig('general/locale/code'));
            if ($text && !empty($text['name'])) {
                $this->action->updateAttributes(
                    [(int) $product->getId()],
                    ['name' => mb_substr($text['name'], 0, 255), 'description' => $text['description'] ?? $data['description']],
                    (int) $store->getId()
                );
            }
        }
    }

    /**
     * The text for a language: "nl_BE", or else any "nl".
     *
     * @param array $texts
     * @param string $locale
     */
    private static function translation(array $texts, string $locale): ?array
    {
        $language = strtok($locale, '_');
        $found = null;
        foreach ($texts as $code => $text) {
            $code = str_replace('-', '_', (string) $code);
            if ($code === $locale) {
                return $text;
            }
            if (strtok($code, '_') === $language) {
                $found ??= $text;
            }
        }

        return $found;
    }

    /**
     * Whether Magento counts the product. How many there are is written by Stock.
     *
     * @param Product $product
     * @param array $data
     * @param bool $new
     * @param array|null $link
     */
    private function stockData(Product $product, array $data, bool $new, ?array $link): void
    {
        if ($product->getTypeId() === 'configurable') {
            if ($new) {
                $product->setStockData(['use_config_manage_stock' => 1, 'is_in_stock' => 1]);
            }

            return;
        }
        $counted = $data['available'] !== null || $data['out_of_stock'];
        if ($new && $counted) {
            $product->setStockData(['use_config_manage_stock' => 0, 'manage_stock' => 1, 'qty' => 0, 'is_in_stock' => 0]);
        } elseif (!$counted && ($new || !empty($link['sold_out']))) {
            $product->setStockData(['use_config_manage_stock' => 0, 'manage_stock' => 0, 'is_in_stock' => 1]);
        }
    }

    /**
     * Tell Magento which variants a product has.
     *
     * @param Product $product
     * @param array $variants
     * @param int[] $childIds
     */
    private function configure(Product $product, array $variants, array $childIds): void
    {
        $attributes = [];
        foreach (array_keys($variants[0]['values']) as $position => $code) {
            $attribute = $this->attributes->get($code);
            $values = [];
            foreach (array_unique(array_column(array_column($variants, 'values'), $code)) as $optionId) {
                $values[] = ['label' => $attribute->getDefaultFrontendLabel(), 'attribute_id' => $attribute->getAttributeId(), 'value_index' => $optionId];
            }
            $attributes[] = [
                'attribute_id' => $attribute->getAttributeId(), 'code' => $code, 'label' => $attribute->getDefaultFrontendLabel(),
                'position' => $position, 'values' => $values,
            ];
            $this->attributes->addToSet((int) $product->getAttributeSetId(), $code);
        }
        $extension = $product->getExtensionAttributes();
        $extension->setConfigurableProductOptions($this->options->create($attributes));
        $extension->setConfigurableProductLinks($childIds);
        $product->setExtensionAttributes($extension);
        $product->setData('can_save_configurable_attributes', true);
    }

    /**
     * Save, with another address in the shop when this one is taken. A product that was here already keeps
     * its address in the other websites.
     *
     * @param int $website
     * @param Product $product
     * @param bool $new
     * @param string $conciarId
     */
    private function persist(int $website, Product $product, bool $new, string $conciarId): Product
    {
        try {
            return $this->products->save($product);
        } catch (\Exception $e) {
            for ($cause = $e; $cause && !$cause instanceof UrlAlreadyExistsException; $cause = $cause->getPrevious()) {
                continue;
            }
            if (!($cause || str_contains($e->getMessage(), 'URL key'))) {
                throw $e;
            }
            $address = trim($product->formatUrlKey($product->getName()) . '-' . $conciarId, '-');
            if ($new) {
                $product->setUrlKey($address);
                $product->unsetData('entity_id');
            } else {
                foreach ($this->stores->getWebsite($website)->getStoreIds() as $store) {
                    $this->action->updateAttributes([(int) $product->getId()], ['url_key' => $address], (int) $store);
                }
            }

            return $this->products->save($product);
        }
    }

    /**
     * The product with this id, fresh from the database.
     *
     * @param int $id
     */
    private function load(int $id): ?Product
    {
        return $id && $this->state->db()->fetchOne(
            $this->state->db()->select()->from($this->state->table('catalog_product_entity'), 'entity_id')->where('entity_id = ?', $id)
        ) ? $this->products->getById($id, true, 0, true) : null;
    }

    /**
     * A product already here with this SKU, that is not another product of Conciar.
     *
     * @param int $website
     * @param string|null $sku
     * @param string $conciarId
     */
    private function bySku(int $website, ?string $sku, string $conciarId): ?Product
    {
        $sku = trim((string) $sku);
        if ($sku === '') {
            $sku = self::PREFIX . $conciarId; // what it was given when this shop was connected before
        }
        $db = $this->state->db();
        $others = array_diff($this->account->websites(), $this->account->peers($website));
        $id = $db->fetchOne(
            $db->select()->from(['p' => $this->state->table('catalog_product_entity')], 'entity_id')
                ->joinLeft(
                    ['l' => $this->state->table('conciar_link')],
                    'l.product_id = p.entity_id AND ' . $db->quoteInto('l.website_id IN (?)', [$website, ...$others]),
                    []
                )
                ->where('p.sku = ?', $sku)->where('l.id IS NULL')
                ->where('p.type_id IN (?)', ['simple', 'virtual', 'downloadable', 'configurable'])
        );

        return $this->load((int) $id);
    }

    /**
     * Magento wants a unique SKU for every product; Conciar doesn't.
     *
     * @param string|null $sku
     * @param string $conciarId
     */
    private function freeSku(?string $sku, string $conciarId): string
    {
        $sku = trim((string) $sku);
        if ($sku !== '' && mb_strlen($sku) <= 64 && !$this->taken($sku)) {
            return $sku;
        }
        $free = self::PREFIX . $conciarId;
        for ($n = 2; $this->taken($free); $n++) {
            $free = self::PREFIX . $conciarId . '-' . $n;
        }

        return $free;
    }

    /**
     * Whether a SKU is in use.
     *
     * @param string $sku
     */
    private function taken(string $sku): bool
    {
        return (bool) $this->state->db()->fetchOne(
            $this->state->db()->select()->from($this->state->table('catalog_product_entity'), 'entity_id')->where('sku = ?', $sku)
        );
    }

    /**
     * Variants with their attribute values here. Magento tells variants apart by these only, and every
     * variant needs a value for each.
     *
     * @param array $variants
     */
    private function variants(array $variants): array
    {
        $result = [];
        $codes = null;
        foreach ($variants as $variant) {
            $values = [];
            foreach ($variant['options'] as $option) {
                $code = $this->attributes->forOption((string) $option['name']);
                $values[$code] = $this->attributes->option($code, (string) $option['value']);
            }
            ksort($values);
            if (!$values) {
                throw new LocalizedException(__('A variant has no options (size, colour), so customers could not choose it.'));
            }
            $codes ??= array_keys($values);
            if (array_keys($values) !== $codes) {
                throw new LocalizedException(__('Its variants don\'t all have the same options. Magento needs a value for each option of every variant.'));
            }
            $key = implode('-', $values);
            if (isset($result[$key])) {
                throw new LocalizedException(__('Two variants have the same options, so customers could not choose between them.'));
            }
            $result[$key] = ['values' => $values] + $variant;
        }

        return array_values($result);
    }

    /**
     * Products and variants this run did not see are no longer sold in Conciar. One that comes back is
     * written in full.
     *
     * @param int $website
     * @param string $run
     */
    private function switchOff(int $website, string $run): void
    {
        $db = $this->state->db();
        $table = $this->state->table('conciar_link');
        $gone = $db->fetchCol(
            $db->select()->from(['l' => $table], 'l.id')->joinLeft(['p' => $this->state->table('catalog_product_entity')], 'p.entity_id = l.product_id', [])
                ->where('l.website_id = ?', $website)->where('p.entity_id IS NULL')
        );
        if ($gone) {
            $db->delete($table, ['id IN (?)' => $gone]);
        }
        $ids = $db->fetchCol(
            $db->select()->from($table, 'product_id')->where('website_id = ?', $website)
                ->where('switched_off = 0')->where('run IS NOT NULL')->where('run != ?', $run)
        );
        foreach (array_chunk($ids, 100) as $chunk) {
            Backend::quietly(fn () => $this->action->updateAttributes($chunk, ['status' => Status::STATUS_DISABLED], Store::DEFAULT_STORE_ID));
            $db->update($table, ['switched_off' => 1, 'hash' => null], ['website_id = ?' => $website, 'product_id IN (?)' => $chunk]);
        }
    }
}
