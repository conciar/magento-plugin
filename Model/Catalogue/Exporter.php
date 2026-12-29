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
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Products to Conciar, when this shop owns them. The first time a product goes there, its stock goes along.
 */
class Exporter
{
    private const PAGE = 10;

    /** Bundles, grouped products and gift cards are not products with stock of their own. */
    private const TYPES = ['simple', 'virtual', 'downloadable', 'configurable'];

    /**
     * @param State $state
     * @param Api $api
     * @param Account $account
     * @param Links $links
     * @param Stock $stock
     * @param Backend $backend
     * @param Attributes $attributes
     * @param Prices $prices
     * @param Images $images
     * @param Categories $categories
     * @param CollectionFactory $collections
     * @param StoreManagerInterface $stores
     * @param TimezoneInterface $clock
     * @param Json $json
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly State $state,
        private readonly Api $api,
        private readonly Account $account,
        private readonly Links $links,
        private readonly Stock $stock,
        private readonly Backend $backend,
        private readonly Attributes $attributes,
        private readonly Prices $prices,
        private readonly Images $images,
        private readonly Categories $categories,
        private readonly CollectionFactory $collections,
        private readonly StoreManagerInterface $stores,
        private readonly TimezoneInterface $clock,
        private readonly Json $json,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * One page of a run through all products.
     *
     * @param int $website
     * @param int $after
     * @return int|null where the next page starts, null when the run is complete
     * @throws ApiException
     */
    public function page(int $website, int $after): ?int
    {
        $this->attributes->reset();
        $this->prices->reset();
        $this->categories->reset();
        $ids = $this->ids($website, $after);
        $problems = $this->send($website, $ids);
        $before = $after ? (array) $this->state->get($website, 'product_problems') : [];
        $this->state->set($website, 'product_problems', array_slice([...$before, ...$problems], 0, 20));
        if (count($ids) === self::PAGE) {
            return end($ids);
        }
        while ($gone = $this->gone($website)) {
            $this->retire($website, $gone);
        }

        return null;
    }

    /**
     * Products of the website that go to Conciar on their own: a variant goes with its product.
     *
     * @param int $website
     * @param int $after
     * @param int[]|null $only
     * @return int[]
     */
    private function ids(int $website, int $after, ?array $only = null): array
    {
        $db = $this->state->db();
        $select = $db->select()->from(['p' => $this->state->table('catalog_product_entity')], 'entity_id')
            ->join(['w' => $this->state->table('catalog_product_website')], $db->quoteInto('w.product_id = p.entity_id AND w.website_id = ?', $website), [])
            ->joinLeft(['s' => $this->state->table('catalog_product_super_link')], 's.product_id = p.entity_id', [])
            ->where('p.type_id IN (?)', self::TYPES)->where('s.link_id IS NULL')->where('p.entity_id > ?', $after)
            ->order('p.entity_id')->limit($only === null ? self::PAGE : count($only));
        if ($only !== null) {
            $select->where('p.entity_id IN (?)', $only);
        }

        return array_map('intval', $db->fetchCol($select));
    }

    /**
     * What changed here since the last time.
     *
     * @param int[] $websites
     */
    public function flush(array $websites): void
    {
        $db = $this->state->db();
        $table = $this->state->table('conciar_change');
        while ($rows = $db->fetchPairs($db->select()->from($table, ['id', 'product_id'])->order('id')->limit(100))) {
            $changed = array_values(array_unique(array_map('intval', $rows)));
            $changed = array_values(array_unique([...$changed, ...array_map('intval', array_merge([], ...array_values($this->parents($changed))))]));
            foreach ($websites as $website) {
                try {
                    foreach (array_chunk($this->ids($website, 0, $changed), self::PAGE) as $ids) {
                        $this->send($website, $ids);
                    }
                    if ($gone = $this->gone($website, $changed)) {
                        $this->retire($website, $gone);
                    }
                } catch (ApiException $e) {
                    // The next run through all products finds what is different.
                    $this->state->forget($website, 'products_run');
                    $this->logger->warning('Changed products did not reach Conciar: ' . $e->getMessage());
                }
            }
            $db->delete($table, ['id IN (?)' => array_keys($rows)]);
        }
    }

    /**
     * The products variants belong to.
     *
     * @param int[] $ids
     * @return array<int, string[]> parent ids by child id
     */
    private function parents(array $ids): array
    {
        $db = $this->state->db();
        $field = $this->linkField();
        $rows = $db->fetchAll(
            $db->select()->from(['s' => $this->state->table('catalog_product_super_link')], ['product_id'])
                ->join(['p' => $this->state->table('catalog_product_entity')], "p.$field = s.parent_id", 'entity_id')
                ->where('s.product_id IN (?)', $ids)
        );
        $parents = [];
        foreach ($rows as $row) {
            $parents[(int) $row['product_id']][] = $row['entity_id'];
        }

        return $parents;
    }

    /**
     * Adobe Commerce links rows by row_id, Magento Open Source by entity_id.
     */
    private function linkField(): string
    {
        return $this->state->db()->tableColumnExists($this->state->table('catalog_product_entity'), 'row_id') ? 'row_id' : 'entity_id';
    }

    /**
     * Send products that are different from what was sent last.
     *
     * @param int $website
     * @param int[] $ids
     * @return array<int, array{name: string, message: string}> products Conciar did not take
     */
    private function send(int $website, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $links = $this->links->rows($website, $ids);
        $problems = $payload = $hashes = $pictures = [];
        foreach ($this->load($website, $ids) as $id => $loaded) {
            try {
                $data = $this->describe($website, $loaded, $links[$id] ?? null);
            } catch (LocalizedException $e) {
                $problems[] = ['name' => (string) $loaded['product']->getName(), 'message' => $e->getMessage()];
                continue;
            }
            $compare = $data;
            unset($compare['stock'], $compare['conciar_id']);
            foreach ($compare['variants'] ?? [] as $i => $_) {
                unset($compare['variants'][$i]['stock']);
            }
            $hash = hash('sha256', $this->json->serialize($compare));
            if (($links[$id]['hash'] ?? null) !== $hash) {
                $payload[$id] = $data;
                $hashes[$id] = $hash;
                $pictures[$id] = $this->images->of($loaded['product']);
            }
        }
        if (!$payload) {
            return $problems;
        }

        try {
            $answers = $this->api->post($website, 'products', ['products' => array_values($payload)], 120)['products'];
        } catch (ApiException $e) {
            if (!$e->refused()) {
                throw $e;
            }
            if (count($payload) > 1) {
                // One of them is not accepted; the others are.
                return array_merge($problems, ...array_map(fn (int $id) => $this->send($website, [$id]), array_keys($payload)));
            }
            $this->logger->error('Conciar refused product ' . array_key_first($payload) . ': ' . $e->getMessage());

            return [...$problems, ['name' => reset($payload)['name'], 'message' => $e->getMessage()]];
        }

        foreach ($answers as $answer) {
            if ($answer['conciar_id'] === null) {
                continue; // Not sold here and unknown there.
            }
            $id = (int) $answer['external_id'];
            $complete = $this->upload($website, (int) $answer['conciar_id'], $answer['missing_images'], $pictures[$id]);
            foreach ($answer['variants'] as $variant) {
                $this->links->save($website, (int) $variant['external_id'], (int) $answer['conciar_id'], (int) $variant['conciar_id']);
            }
            $this->links->save($website, $id, (int) $answer['conciar_id'], 0, [
                'name' => $payload[$id]['name'], 'hash' => $complete ? $hashes[$id] : null, 'switched_off' => 0, 'sold_out' => 0,
            ]);
            foreach ($answer['warnings'] ?? [] as $warning) {
                $problems[] = ['name' => $payload[$id]['name'], 'message' => (string) $warning];
            }
        }

        return $problems;
    }

    /**
     * Send the pictures Conciar doesn't have.
     *
     * @param int $website
     * @param int $conciarId
     * @param array $missing
     * @param array<int, string> $files
     * @return bool false when one has to be tried again
     */
    private function upload(int $website, int $conciarId, array $missing, array $files): bool
    {
        $complete = true;
        foreach ($missing as $imageId) {
            $file = $files[(int) $imageId] ?? null;
            if ($file === null) {
                continue;
            }
            try {
                $position = (int) array_search((int) $imageId, array_keys($files), true);
                $this->api->upload($website, "products/$conciarId/images", ['external_id' => $imageId, 'position' => $position], $this->images->read($file), basename($file));
            } catch (ApiException $e) {
                $complete = $complete && $e->refused(); // Without the hash the next run sends it again.
                $this->logger->warning("Picture $file did not reach Conciar: " . $e->getMessage());
            } catch (\Exception $e) {
                $this->logger->warning("Picture $file could not be read: " . $e->getMessage());
            }
        }

        return $complete;
    }

    /**
     * Products with their variants and texts per language.
     *
     * @param int $website
     * @param int[] $ids
     * @return array<int, array{product: Product, children: Product[], texts: array}>
     */
    private function load(int $website, array $ids): array
    {
        $db = $this->state->db();
        $field = $this->linkField();
        $children = $db->fetchAll(
            $db->select()->from(['s' => $this->state->table('catalog_product_super_link')], ['child' => 'product_id'])
                ->join(['p' => $this->state->table('catalog_product_entity')], "p.$field = s.parent_id", ['parent' => 'entity_id'])
                ->where('p.entity_id IN (?)', $ids)->order('s.product_id')
        );
        $store = (int) $this->account->store($website)->getId();
        $collection = $this->collections->create()->setStoreId($store)->addAttributeToSelect('*')
            ->addIdFilter([...$ids, ...array_column($children, 'child')])->addCategoryIds();
        $collection->setFlag('has_stock_status_filter', true); // sold-out ones too
        $collection->addMediaGalleryData();

        $texts = [];
        foreach ($this->stores->getWebsite($website)->getStores() as $view) {
            $locale = (string) $view->getConfig('general/locale/code');
            if (!isset($texts[$locale])) {
                $translated = $this->collections->create()->setStoreId((int) $view->getId())->addAttributeToSelect(['name', 'description'])->addIdFilter($ids);
                $translated->setFlag('has_stock_status_filter', true);
                foreach ($translated as $product) {
                    $texts[$locale][(int) $product->getId()] = ['name' => mb_substr((string) $product->getName(), 0, 255), 'description' => self::text($product->getData('description'))];
                }
            }
        }

        $result = [];
        foreach ($ids as $id) {
            if ($product = $collection->getItemById($id)) {
                $product->setStoreId($store);
                $own = array_column(array_filter($children, static fn (array $c) => (int) $c['parent'] === $id), 'child');
                $result[$id] = [
                    'product' => $product,
                    'children' => array_values(array_filter(array_map(static fn ($c) => $collection->getItemById($c), $own))),
                    'texts' => array_filter(array_map(static fn (array $t) => $t[$id] ?? null, $texts)),
                ];
            }
        }

        return $result;
    }

    /**
     * A product as Conciar's API takes it.
     *
     * @param int $website
     * @param array $loaded
     * @param array|null $link
     */
    private function describe(int $website, array $loaded, ?array $link): array
    {
        ['product' => $product, 'children' => $children, 'texts' => $texts] = $loaded;
        $configurable = $product->getTypeId() === 'configurable';
        if (count($children) > 500) {
            throw new LocalizedException(__('It has more than 500 variants.'));
        }
        $rate = $this->prices->rate($website, (int) $product->getData('tax_class_id'));
        $barcode = $this->attributes->barcode();
        $skus = [];
        foreach ($configurable ? $children : [$product] as $counted) {
            $skus[(int) $counted->getId()] = $counted->getSku();
        }
        $stock = $this->firstStock($website, $skus, $link);
        $perUnit = $this->account->storeSetting($website, 'general/locale/weight_unit') === 'kgs' ? 1000 : 453.59237;
        $name = trim(strip_tags((string) $product->getName()));

        $data = [
            'external_id' => (string) $product->getId(),
            'conciar_id' => $link ? (int) $link['conciar_id'] : null,
            'sku' => mb_substr((string) $product->getSku(), 0, 100),
            'barcode' => $barcode ? self::cut($product->getData($barcode), 50) : null,
            'name' => mb_substr($name !== '' ? $name : (string) $product->getSku(), 0, 255),
            'description' => self::text($product->getData('description')),
            'translations' => $texts ?: null,
            'manufacturer' => $product->getData('manufacturer') ? self::cut((string) $product->getAttributeText('manufacturer'), 191) : null,
            'digital' => in_array($product->getTypeId(), ['virtual', 'downloadable'], true),
            'weight_grams' => $product->getWeight() === null ? null : max(0, (int) round($product->getWeight() * $perUnit)),
            'tax_rate' => $rate,
            'active' => (int) $product->getStatus() === Status::STATUS_ENABLED,
            'categories' => $this->categories->paths($website, $product->getCategoryIds()),
            'images' => array_map('strval', array_keys($this->images->of($product))),
        ];
        if (!$configurable) {
            return $data + $this->selling($website, $product, $rate) + (isset($stock[(int) $product->getId()]) ? ['stock' => $stock[(int) $product->getId()]] : []);
        }

        $attributes = [];
        foreach ($product->getTypeInstance()->getConfigurableAttributes($product) as $attribute) {
            $own = $attribute->getProductAttribute();
            if ($own) {
                $attributes[$own->getAttributeCode()] = mb_substr((string) ($own->getStoreLabel() ?: $own->getAttributeCode()), 0, 100);
            }
        }
        $variants = [];
        foreach ($children as $child) {
            $options = [];
            foreach ($attributes as $code => $label) {
                $options[] = ['name' => $label, 'value' => mb_substr((string) $child->getAttributeText($code), 0, 191)];
            }
            $id = (int) $child->getId();
            $variants[] = [
                'external_id' => (string) $id,
                'sku' => mb_substr((string) $child->getSku(), 0, 100),
                'barcode' => $barcode ? self::cut($child->getData($barcode), 50) : null,
                'active' => (int) $child->getStatus() === Status::STATUS_ENABLED,
                'options' => $options,
            ] + $this->selling($website, $child, $this->prices->rate($website, (int) $child->getData('tax_class_id'))) + (isset($stock[$id]) ? ['stock' => $stock[$id]] : []);
        }
        $prices = array_filter(array_column($variants, 'price'), static fn ($p) => $p !== null);

        return $data + ['price' => $prices ? min($prices) : null, 'compare_price' => null, 'variants' => $variants];
    }

    /**
     * Stock for products Conciar may not know yet. Units of orders it hasn't heard of are counted as
     * still there: Conciar takes them off when it gets the order.
     *
     * @param int $website
     * @param array<int, string> $skus
     * @param array|null $link
     * @return array<int, int>
     */
    private function firstStock(int $website, array $skus, ?array $link): array
    {
        if (!$skus || ($link && count($this->links->rows($website, array_keys($skus))) === count($skus))) {
            return [];
        }
        $held = $this->stock->held($website);
        $stock = [];
        foreach ($this->backend->salable($website, $skus) as $id => $count) {
            $stock[$id] = max(0, $count + ($held[$id] ?? 0));
        }

        return $stock;
    }

    /**
     * The price a customer pays now, and the one it was before.
     *
     * @param int $website
     * @param Product $product
     * @param float $rate
     */
    private function selling(int $website, Product $product, float $rate): array
    {
        if ($product->getData('price') === null) {
            return ['price' => null, 'compare_price' => null];
        }
        $price = (float) $product->getData('price');
        $special = $product->getData('special_price');
        $now = $special !== null && $special !== '' && (float) $special < $price && $this->clock->isScopeDateInInterval(
            $this->account->store($website),
            $product->getData('special_from_date'),
            $product->getData('special_to_date')
        );

        return [
            'price' => $this->prices->toConciar($website, $now ? (float) $special : $price, $rate),
            'compare_price' => $now ? $this->prices->toConciar($website, $price, $rate) : null,
        ];
    }

    /**
     * Links of products that were deleted here or taken off the website.
     *
     * @param int $website
     * @param int[]|null $ids
     */
    private function gone(int $website, ?array $ids = null): array
    {
        $db = $this->state->db();
        $select = $db->select()->from(['l' => $this->state->table('conciar_link')], ['product_id', 'conciar_id', 'name'])
            ->joinLeft(['w' => $this->state->table('catalog_product_website')], 'w.product_id = l.product_id AND w.website_id = l.website_id', [])
            ->where('l.website_id = ?', $website)->where('l.conciar_variant_id = 0')->where('w.product_id IS NULL')->limit(25);
        if ($ids !== null) {
            $select->where('l.product_id IN (?)', $ids);
        }

        return $db->fetchAll($select);
    }

    /**
     * They stop being sold in Conciar; past orders there keep pointing at them.
     *
     * @param int $website
     * @param array $links
     */
    private function retire(int $website, array $links): void
    {
        $this->api->post($website, 'products', ['products' => array_map(static fn (array $l) => [
            'external_id' => (string) $l['product_id'], 'conciar_id' => (int) $l['conciar_id'], 'name' => $l['name'] ?: '-', 'active' => false,
        ], $links)]);
        $this->state->db()->delete($this->state->table('conciar_link'), [
            'website_id = ?' => $website, 'conciar_id IN (?)' => array_column($links, 'conciar_id'),
        ]);
    }

    /**
     * Trim a text.
     *
     * @param string|null $value
     * @param int $length
     */
    private static function cut(?string $value, int $length): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }

    /**
     * A description Conciar can take.
     *
     * @param string|null $html
     */
    private static function text(?string $html): ?string
    {
        return $html === null || mb_strlen($html) > 60000 ? null : $html;
    }
}
