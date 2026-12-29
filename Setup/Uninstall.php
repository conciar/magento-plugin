<?php
declare(strict_types=1);

namespace Conciar\Connect\Setup;

use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

/**
 * bin/magento module:uninstall --remove-data
 *
 * Products, attributes and orders stay: they are the merchant's. So does the gift card money on orders,
 * because without it their totals would no longer add up.
 */
class Uninstall implements UninstallInterface
{
    /**
     * @inheritdoc
     */
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        $db = $setup->getConnection();
        foreach (['state', 'link', 'order', 'correction', 'change', 'reservation'] as $name) {
            $db->dropTable($setup->getTable('conciar_' . $name));
        }
        foreach (['conciar_codes', 'conciar_replaces'] as $column) {
            $db->dropColumn($setup->getTable('quote'), $column);
        }
        foreach (['conciar_applied', 'conciar_gift_card_amount', 'base_conciar_gift_card_amount'] as $column) {
            $db->dropColumn($setup->getTable('quote_address'), $column);
        }
        $db->delete($setup->getTable('core_config_data'), ["path LIKE 'conciar/%'"]);
    }
}
