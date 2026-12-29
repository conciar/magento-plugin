<?php
/*
 * Uses the installed module the way a merchant and a customer do, in a real Magento against
 * tests/conciar.php. Runs in the shop's folder; see tests/smoke.sh.
 */
use Conciar\Connect\Model\Account;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Sales\Api\InvoiceOrderInterface;
use Magento\Sales\Model\OrderFactory;

require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$db = $om->get(ResourceConnection::class)->getConnection();

function fail(string $message): never
{
    fwrite(STDERR, "FAILED  $message\n");
    exit(1);
}

function same(mixed $expected, mixed $actual, string $what): void
{
    if ($expected !== $actual) {
        fail("$what: expected " . json_encode($expected) . ', got ' . json_encode($actual));
    }
    echo "ok  $what\n";
}

function call(string $method, string $path, ?array $body = null, int $expect = 200): mixed
{
    $curl = curl_init('http://127.0.0.1:8082/rest/default/V1/' . $path);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => ['Content-Type: application/json']]
        + ($body === null ? [] : [CURLOPT_POSTFIELDS => json_encode($body)]));
    $text = (string) curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $status === $expect || fail("$method $path answered $status: " . substr($text, 0, 1500));

    return json_decode($text, true);
}

function console(string $command): void
{
    exec("php bin/magento $command 2>&1", $output, $status);
    $status === 0 || fail("$command:\n" . implode("\n", $output));
}

$count = static fn (string $sql) => (int) $db->fetchOne($sql);
if (($argv[1] ?? '') === 'gone') {
    same([], $db->fetchCol("SHOW TABLES LIKE 'conciar\\_%'"), 'no tables left');
    same(1, $count("SELECT COUNT(*) FROM catalog_product_entity WHERE sku = 'TEST-MUG'"), 'products stay');
    $tables = "SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name LIKE '%conciar%' ORDER BY 1";
    same(['sales_creditmemo', 'sales_invoice', 'sales_order'], $db->fetchCol($tables), 'only orders keep what was paid with a gift card');
    // Magento has nothing that removes the settings of a module in app/code.
    ($argv[2] ?? '') === 'zip' || same(0, $count("SELECT COUNT(*) FROM core_config_data WHERE path LIKE 'conciar/%'"), 'no settings left');
    exit;
}

$account = $om->get(Account::class);
parse_str(parse_url($account->connect(1, 1, 'http://127.0.0.1:8082/back'), PHP_URL_QUERY), $query);
same('S256', $query['code_challenge_method'], 'sign-in with PKCE');
$refused = false;
try {
    $account->finish(1, 'c', 'other', 1);
} catch (\Exception) {
    $refused = true;
}
same(true, $refused, 'not with another state');
$account->finish(1, 'c', $query['state'], 1);
same('Test <Shop>', $account->get(1)['organization']['name'], 'connected');
same(0, $count("SELECT COUNT(*) FROM conciar_state WHERE value LIKE '%test-refresh%'"), 'tokens are not stored readable');

console('config:set conciar/products/owner conciar');
console('conciar:sync');
console('indexer:reindex');
console('cache:flush');
same(['TEST-CUP', 'TEST-MUG', 'TEST-TEE', 'TEST-TEE-M', 'TEST-TEE-S'], $db->fetchCol("SELECT sku FROM catalog_product_entity WHERE sku LIKE 'TEST-%' ORDER BY sku"), 'products with their variants');
same(1, $count("SELECT COUNT(*) FROM catalog_product_entity_media_gallery WHERE value LIKE '%conciar-7-%'"), 'and pictures');
// What can still be sold, asked from Magento itself: with its inventory modules, or without them.
$sources = $om->get(\Magento\Framework\Module\Manager::class)->isEnabled('Magento_InventorySales');
$stock = static fn (string $sku = 'TEST-MUG') => $sources
    ? (float) $om->create(\Magento\InventorySalesApi\Api\GetProductSalableQtyInterface::class)->execute($sku, 1)
    : (float) $db->fetchOne('SELECT qty FROM cataloginventory_stock_item i JOIN catalog_product_entity p ON p.entity_id = i.product_id WHERE p.sku = ?', [$sku]);
same(8.0, $stock(), 'and stock');

$address = ['firstname' => 'Ada', 'lastname' => 'Byron', 'street' => ['Damrak 1'], 'city' => 'Amsterdam', 'postcode' => '1012 LG', 'country_id' => 'NL', 'telephone' => '0612345678', 'email' => 'ada@example.test'];
$cart = call('POST', 'guest-carts');
call('POST', "guest-carts/$cart/items", ['cartItem' => ['sku' => 'TEST-MUG', 'qty' => 2, 'quote_id' => $cart]]);
call('POST', "guest-carts/$cart/shipping-information", ['addressInformation' => ['shipping_address' => $address, 'billing_address' => $address, 'shipping_carrier_code' => 'flatrate', 'shipping_method_code' => 'flatrate']]);
$full = (float) call('GET', "guest-carts/$cart/totals")['grand_total'];
call('PUT', "guest-carts/$cart/coupons/nope", null, 404);
call('PUT', "guest-carts/$cart/coupons/ten");
call('PUT', "guest-carts/$cart/coupons/card5");
$totals = array_column(call('GET', "guest-carts/$cart/totals")['total_segments'], 'value', 'code');
same(-5.0, (float) $totals['conciar_gift_card'], 'a gift card from Conciar');
same(true, $totals['grand_total'] < $full - 5, 'and a coupon');
$id = (int) call('POST', "guest-carts/$cart/payment-information", ['email' => 'ada@example.test', 'paymentMethod' => ['method' => 'checkmo'], 'billingAddress' => $address]);
same(6.0, $stock(), 'ordering lowers the stock');

$om->get(InvoiceOrderInterface::class)->execute($id, true);
console('conciar:sync --no-products');
$sent = json_decode(file_get_contents(sys_get_temp_dir() . '/conciar-test.json'), true);
same([$id], array_keys($sent['orders']), 'the paid order is in Conciar');
$got = $sent['orders'][$id];
same(['ada@example.test', 'Amsterdam'], [$got['customer']['email'], $got['billing_address']['city']], 'with the customer');
$order = $om->get(OrderFactory::class)->create()->load($id);
same(round((float) $order->getGrandTotal(), 2), round(array_sum(array_column($got['lines'], 'total')), 2), 'for the amount paid, the gift card taken off');
same(6.0, $stock(), 'the stock is the same in both');
console('conciar:sync --no-products');
$tracks = array_map(static fn ($track) => $track->getTrackNumber(), array_values($om->get(OrderFactory::class)->create()->load($id)->getTracksCollection()->getItems()));
same(['3STEST'], $tracks, 'shipped in Conciar, shipped here with its tracking code');
same([], array_merge(...array_values($om->get(\Conciar\Connect\Model\Sync::class)->problems())), 'nothing left to do');

// A product Conciar doesn't count yet, with one order it has (not shipped) and one it doesn't have (not paid).
$file = sys_get_temp_dir() . '/conciar-test.json';
$cups = static fn () => json_decode(file_get_contents($file), true)['cups'];
$receive = static function (int $more) use ($om): void {
    $om->get(\Magento\CatalogInventory\Model\StockRegistryStorage::class)->clean();
    $registry = $om->get(\Magento\CatalogInventory\Api\StockRegistryInterface::class);
    $item = $registry->getStockItemBySku('TEST-CUP');
    $item->setUseConfigManageStock(false)->setManageStock(true)->setIsInStock(true)->setQty($item->getQty() + $more);
    $registry->updateStockItemBySku('TEST-CUP', $item);
};
$buy = static function (int $qty) use ($address): int {
    $cart = call('POST', 'guest-carts');
    call('POST', "guest-carts/$cart/items", ['cartItem' => ['sku' => 'TEST-CUP', 'qty' => $qty, 'quote_id' => $cart]]);
    call('POST', "guest-carts/$cart/shipping-information", ['addressInformation' => ['shipping_address' => $address, 'billing_address' => $address, 'shipping_carrier_code' => 'flatrate', 'shipping_method_code' => 'flatrate']]);

    return (int) call('POST', "guest-carts/$cart/payment-information", ['email' => 'ada@example.test', 'paymentMethod' => ['method' => 'checkmo'], 'billingAddress' => $address]);
};
$receive(12);
console('conciar:sync --no-products');
same(12, $cups(), 'entering stock starts the count in Conciar');
file_put_contents($file, json_encode(['cups' => null] + json_decode(file_get_contents($file), true))); // someone stops counting there
$om->get(InvoiceOrderInterface::class)->execute($buy(2), true);
console('conciar:sync --no-products');
$unpaid = $buy(1);
same([null, 9.0], [$cups(), $stock('TEST-CUP')], 'two orders, only counted here');
$receive(10);
$receive(1);
same(20.0, $stock('TEST-CUP'), 'stock comes in');
console('conciar:sync --no-products');
same([21, 20.0], [$cups(), $stock('TEST-CUP')], 'Conciar starts without the order it has, and with the unpaid one');
$om->get(InvoiceOrderInterface::class)->execute($unpaid, true);
console('conciar:sync --no-products');
same([20, 20.0], [$cups(), $stock('TEST-CUP')], 'which comes off once, when it is paid');
