<?php
/*
 * A pretended Conciar for tests/smoke.php: `php -S 127.0.0.1:8095 tests/conciar.php`. It answers what
 * the real API answers for one small business, and keeps the orders it gets in a file.
 */
$file = sys_get_temp_dir() . '/conciar-test.json';
$state = json_decode((string) @file_get_contents($file), true) ?: ['orders' => [], 'reserved' => [], 'available' => 8, 'cups' => null];
$path = $_SERVER['REQUEST_METHOD'] . ' ' . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode(file_get_contents('php://input'), true) ?? [];
if ($path === 'GET /mug.png') {
    header('Content-Type: image/png');
    imagepng(imagecreatetruecolor(40, 40));
    exit;
}
$account = [
    'organization' => ['guid' => 'test-guid', 'name' => 'Test <Shop>', 'currency' => 'EUR'],
    'connected_by' => 'merchant@example.test',
    'features' => ['catalogue' => true, 'orders' => true, 'shipments' => true, 'vouchers' => true],
    'sales_channel_id' => null, 'sales_channels' => [], 'shipping_method_id' => null, 'shipping_methods' => [],
];
$product = [
    'barcode' => null, 'description' => 'Nice', 'translations' => (object) [], 'manufacturer' => 'Royal', 'digital' => false, 'weight_grams' => 300,
    'length_mm' => null, 'width_mm' => null, 'height_mm' => null, 'tax_rate' => 21, 'images' => [], 'compare_price' => null, 'currency' => 'EUR', 'out_of_stock' => false,
];
$variant = static fn (int $id, string $size) => [
    'id' => $id, 'sku' => "TEST-TEE-$size", 'barcode' => null, 'options' => [['name' => 'Size', 'value' => $size]], 'price' => 20, 'compare_price' => null,
    'currency' => 'EUR', 'available' => 5, 'out_of_stock' => false, 'active' => true, 'image_id' => null, 'images' => [],
];
$products = [
    ['id' => 1, 'sku' => 'TEST-MUG', 'name' => 'Mug', 'categories' => [['Kitchen', 'Mugs']], 'price' => 12.1, 'available' => $state['available'], 'variants' => [],
        'images' => [['id' => 7, 'url' => 'http://127.0.0.1:8095/mug.png']]] + $product,
    ['id' => 3, 'sku' => 'TEST-CUP', 'name' => 'Cup', 'categories' => [['Kitchen', 'Mugs']], 'price' => 5, 'available' => $state['cups'], 'variants' => []] + $product,
    ['id' => 2, 'sku' => 'TEST-TEE', 'name' => 'T-shirt', 'categories' => [['Clothes']], 'price' => 20, 'available' => null, 'variants' => [$variant(21, 'S'), $variant(22, 'M')]] + $product,
];
$codes = static fn () => array_map(static fn (string $code) => match (strtoupper($code)) {
    'TEN' => ['code' => 'TEN', 'kind' => 'coupon', 'valid' => true, 'reason' => null, 'message' => null, 'label' => 'TEN', 'lines' => null, 'shipping' => false, 'tax' => 'share',
        'amount' => round(array_sum(array_column($body['lines'], 'total')) * 0.1, 2)],
    'CARD5' => ['code' => 'CARD5', 'kind' => 'gift_card', 'valid' => true, 'reason' => null, 'message' => null, 'label' => '••••-CARD', 'lines' => null, 'shipping' => false, 'tax' => 'none', 'amount' => 5],
    default => ['code' => $code, 'kind' => null, 'valid' => false, 'reason' => 'unknown', 'message' => 'Unknown', 'label' => null, 'amount' => 0, 'lines' => null, 'shipping' => false, 'tax' => 'none'],
}, $body['codes']);

if ($path !== 'POST /magento/v1/register' && $path !== 'POST /oauth/token' && ($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test-access') {
    $answer = [401, ['message' => 'Unauthenticated.']];
} else {
    $answer = match ($path) {
        'POST /magento/v1/register' => [200, ['client_id' => 'test-client']],
        'POST /oauth/token' => [200, ['access_token' => 'test-access', 'refresh_token' => 'test-refresh', 'expires_in' => 864000]],
        'GET /magento/v1/connection', 'POST /magento/v1/connection' => [200, $account],
        'DELETE /magento/v1/connection' => [200, ['ok' => true]],
        'GET /magento/v1/products' => [200, ['products' => $products, 'next' => null]],
        'GET /magento/v1/stock' => [200, ['stock' => [['type' => 'product', 'id' => 1, 'available' => $state['available']], ['type' => 'product', 'id' => 3, 'available' => $state['cups']]], 'next' => 1, 'more' => false]],
        'POST /magento/v1/stock' => [200, ['ok' => true]],
        'GET /magento/v1/shipments' => [200, ['shipments' => array_values(array_map(static fn (array $o) => [
            'id' => 1, 'order_external_id' => $o['external_id'], 'tracking_number' => '3STEST', 'tracking_url' => 'https://track.example/3STEST', 'carrier' => 'PostNL', 'lines' => [], 'complete' => true,
        ], array_filter($state['orders'], static fn (array $o) => !in_array('TEST-CUP', array_column($o['lines'], 'sku'), true)))), 'next' => 1, 'more' => false]],
        'POST /magento/v1/vouchers/check' => [200, ['codes' => $codes()]],
        'POST /magento/v1/vouchers/reserve' => [200, ['status' => 'reserved']],
        'POST /magento/v1/vouchers/release' => [200, ['released' => true]],
        'POST /magento/v1/vouchers/keep' => [200, ['ok' => true]],
        'POST /magento/v1/orders' => [200, ['reference' => 'C-1', 'status' => 'paid']],
        default => [404, ['message' => "Not pretended: $path"]],
    };
}
if ($path === 'POST /magento/v1/orders') {
    if (!isset($state['orders'][$body['external_id']])) {
        foreach ($body['lines'] as $line) {
            if (($line['sku'] ?? '') === 'TEST-MUG') {
                $state['available'] -= $line['stock_taken'];
            } elseif (($line['sku'] ?? '') === 'TEST-CUP' && $state['cups'] !== null) { // not counted: nothing comes off
                $state['cups'] -= $line['stock_taken'];
            }
        }
    }
    $state['orders'][$body['external_id']] = $body;
} elseif ($path === 'POST /magento/v1/stock') {
    foreach ($body['adjustments'] as $a) {
        if (($a['conciar_id'] ?? null) === 3) {
            // A quantity starts the count of an item that isn't counted yet.
            $state['cups'] = $state['cups'] === null ? ($a['quantity'] ?? null) : $state['cups'] + $a['delta'];
        }
    }
} elseif ($path === 'POST /magento/v1/vouchers/reserve') {
    $state['reserved'][] = $body['key'];
}
file_put_contents($file, json_encode($state));
http_response_code($answer[0]);
header('Content-Type: application/json');
echo json_encode($answer[1]);
