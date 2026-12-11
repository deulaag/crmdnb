<?php
declare(strict_types=1);

/** Drawer: novo SKU ou edição (admin e gestor). */
require_once __DIR__ . '/../_app.php';
require_once __DIR__ . '/../_catalogo.php';
require_once __DIR__ . '/../partials/catalogo.php';

$user = nc_boot();
if (!nc_catalog_can_manage($user)) {
    nc_fail('Ação não permitida.', 403);
}
$pdo = db();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

try {
    $id = max(0, (int)($_GET['id'] ?? 0));
    $values = [];
    if ($id > 0) {
        $values = nc_product_load($pdo, $id);
        foreach (['sale_price', 'cost_price', 'min_stock_qty'] as $key) {
            $values[$key] = $values[$key] === null ? '' : number_format((float)$values[$key], 2, ',', '');
        }
    }
    nc_product_form($pdo, $values);
} catch (Throwable $e) {
    nc_fail($e->getMessage(), 404);
}
