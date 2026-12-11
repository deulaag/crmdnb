<?php
declare(strict_types=1);

/** Ajuste de saldo (admin e gestor): botões rápidos da lista ou lançamento pelo drawer. */
require_once __DIR__ . '/../_app.php';
require_once __DIR__ . '/../_catalogo.php';
require_once __DIR__ . '/../partials/catalogo.php';

$user = nc_boot();
nc_require_post();
if (!nc_catalog_can_manage($user)) {
    nc_fail('Ação não permitida.', 403);
}
$pdo = db();

try {
    $id = (int)($_POST['id'] ?? 0);
    $quantity = (float)($_POST['quantity'] ?? 0);
    $reason = trim((string)($_POST['reason'] ?? '')) ?: null;
    $balance = nc_stock_move($pdo, $id, $quantity, 'ajuste', (int)$user['id'], $reason);
    audit($pdo, (int)$user['id'], 'adjust_stock', 'product', $id, ['quantity' => $quantity, 'balance' => $balance]);
    $product = nc_product_load($pdo, $id);
} catch (Throwable $e) {
    nc_fail($e->getMessage(), 400);
}

header('Content-Type: text/html; charset=utf-8');
nc_hx_toast('success', 'Saldo de ' . $product['sku'] . ': ' . nc_qty($balance));
if (($_POST['drawer'] ?? '') === '1') {
    foreach (['sale_price', 'cost_price', 'min_stock_qty'] as $key) {
        $product[$key] = $product[$key] === null ? '' : number_format((float)$product[$key], 2, ',', '');
    }
    nc_product_form($pdo, $product);
    exit;
}
nc_catalog_row($product, true);
