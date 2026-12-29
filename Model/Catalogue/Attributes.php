<?php
declare(strict_types=1);

namespace Conciar\Connect\Model\Catalogue;

use Magento\Catalog\Api\Data\ProductAttributeInterface;
use Magento\Catalog\Api\ProductAttributeOptionManagementInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Eav\Api\Data\AttributeOptionInterfaceFactory;
use Magento\Eav\Model\Config;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;
use Magento\Eav\Setup\EavSetup;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\ModuleDataSetupInterface;

/**
 * The product attributes that hold what Magento has no fixed place for: the brand, the barcode and the
 * options of variants. Uses what the shop has, and makes what it hasn't.
 */
class Attributes
{
    private const BARCODES = ['ean', 'gtin', 'barcode', 'ean13', 'upc'];

    /** @var array<string, string|null> attribute code by option name */
    private array $codes = [];

    /** @var array<string, int> */
    private array $options = [];

    /** @var array<string, bool> */
    private array $inSet = [];

    /**
     * @param Config $config
     * @param EavSetupFactory $setups
     * @param ModuleDataSetupInterface $data
     * @param ResourceConnection $resource
     * @param ProductAttributeRepositoryInterface $attributes
     * @param ProductAttributeOptionManagementInterface $optionManagement
     * @param AttributeOptionInterfaceFactory $optionFactory
     */
    public function __construct(
        private readonly Config $config,
        private readonly EavSetupFactory $setups,
        private readonly ModuleDataSetupInterface $data,
        private readonly ResourceConnection $resource,
        private readonly ProductAttributeRepositoryInterface $attributes,
        private readonly ProductAttributeOptionManagementInterface $optionManagement,
        private readonly AttributeOptionInterfaceFactory $optionFactory
    ) {
    }

    /**
     * Forget what was looked up: a merchant may have changed it since.
     */
    public function reset(): void
    {
        $this->codes = $this->options = $this->inSet = [];
    }

    /**
     * The attribute set of new products.
     */
    public function defaultSet(): int
    {
        return (int) $this->config->getEntityType(Product::ENTITY)->getDefaultAttributeSetId();
    }

    /**
     * The attribute with the barcode (EAN, GTIN or UPC).
     *
     * @param bool $create
     */
    public function barcode(bool $create = false): ?string
    {
        foreach (self::BARCODES as $code) {
            if ($this->config->getAttribute(Product::ENTITY, $code)?->getId()) {
                return $code;
            }
        }
        if (!$create) {
            return null;
        }
        $this->create('ean', 'EAN', ['type' => 'varchar', 'input' => 'text', 'searchable' => true, 'visible_in_advanced_search' => true, 'used_in_product_listing' => false]);

        return 'ean';
    }

    /**
     * The attribute variants are told apart by, for an option called "Colour" for example.
     *
     * @param string $name
     */
    public function forOption(string $name): string
    {
        $key = mb_strtolower(trim($name));
        if (isset($this->codes[$key])) {
            return $this->codes[$key];
        }
        $db = $this->resource->getConnection();
        $code = $db->fetchOne(
            $db->select()->from(['a' => $this->resource->getTableName('eav_attribute')], 'attribute_code')
                ->join(['c' => $this->resource->getTableName('catalog_eav_attribute')], 'c.attribute_id = a.attribute_id', [])
                ->where('a.entity_type_id = ?', $this->config->getEntityType(Product::ENTITY)->getId())
                ->where('a.frontend_input = ?', 'select')->where('a.is_user_defined = 1')->where('c.is_global = ?', ScopedAttributeInterface::SCOPE_GLOBAL)
                ->where("c.apply_to IS NULL OR c.apply_to = '' OR FIND_IN_SET('simple', c.apply_to)")
                ->where('a.source_model IS NULL OR a.source_model IN (?)', ['', \Magento\Eav\Model\Entity\Attribute\Source\Table::class])
                ->where('LOWER(a.frontend_label) = ? OR a.attribute_code = ?', $key)
                ->order('a.attribute_id')->limit(1)
        );
        if (!$code) {
            $code = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $key))), '_');
            $code = substr('conciar_' . ($code !== '' ? $code : substr(hash('sha256', $key), 0, 8)), 0, 50);
            if ($this->config->getAttribute(Product::ENTITY, $code)?->getId()) {
                $code = substr($code, 0, 40) . '_' . substr(hash('sha256', $key), 0, 6);
            }
            $this->create($code, mb_substr(trim($name), 0, 255), ['type' => 'int', 'input' => 'select', 'source' => \Magento\Eav\Model\Entity\Attribute\Source\Table::class]);
        }

        return $this->codes[$key] = (string) $code;
    }

    /**
     * The id of a value of an attribute, made when it is new.
     *
     * @param string $code
     * @param string $label
     */
    public function option(string $code, string $label): int
    {
        $label = trim($label);
        $key = $code . '|' . mb_strtolower($label);
        if (isset($this->options[$key])) {
            return $this->options[$key];
        }
        $db = $this->resource->getConnection();
        $select = $db->select()->from(['o' => $this->resource->getTableName('eav_attribute_option')], 'option_id')
            ->join(['v' => $this->resource->getTableName('eav_attribute_option_value')], 'v.option_id = o.option_id AND v.store_id = 0', [])
            ->where('o.attribute_id = ?', $this->config->getAttribute(Product::ENTITY, $code)->getId())
            ->where('v.value = ?', $label)->order('o.option_id')->limit(1);
        $id = $db->fetchOne($select);
        if (!$id) {
            $this->optionManagement->add($code, $this->optionFactory->create()->setLabel($label)->setSortOrder(0));
            $id = $db->fetchOne($select);
        }

        return $this->options[$key] = (int) $id;
    }

    /**
     * Make sure products of an attribute set have an attribute.
     *
     * @param int $setId
     * @param string $code
     */
    public function addToSet(int $setId, string $code): void
    {
        if (isset($this->inSet[$setId . $code])) {
            return;
        }
        $db = $this->resource->getConnection();
        $attributeId = (int) $this->config->getAttribute(Product::ENTITY, $code)->getId();
        $has = $db->fetchOne(
            $db->select()->from($this->resource->getTableName('eav_entity_attribute'), 'entity_attribute_id')
                ->where('attribute_set_id = ?', $setId)->where('attribute_id = ?', $attributeId)
        );
        if (!$has) {
            $setup = $this->setup();
            $setup->addAttributeToSet(Product::ENTITY, $setId, $setup->getDefaultAttributeGroupId(Product::ENTITY, $setId), $attributeId);
            $this->config->clear();
        }
        $this->inSet[$setId . $code] = true;
    }

    /**
     * An attribute, by its code.
     *
     * @param string $code
     */
    public function get(string $code): ProductAttributeInterface|AbstractAttribute
    {
        return $this->attributes->get($code);
    }

    /**
     * Make an attribute.
     *
     * @param string $code
     * @param string $label
     * @param array $properties
     */
    private function create(string $code, string $label, array $properties): void
    {
        $this->setup()->addAttribute(Product::ENTITY, $code, $properties + [
            'label' => $label,
            'required' => false,
            'user_defined' => true,
            'global' => ScopedAttributeInterface::SCOPE_GLOBAL,
            'visible_on_front' => false,
            'group' => '',
        ]);
        $this->config->clear();
    }

    /**
     * Magento's own tool for making attributes.
     */
    private function setup(): EavSetup
    {
        return $this->setups->create(['setup' => $this->data]);
    }
}
