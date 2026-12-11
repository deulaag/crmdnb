<?php
declare(strict_types=1);

/** Autocomplete do catálogo para os itens de pedido (SKU ou descrição). */
require_once __DIR__ . '/../_app.php';
require_once __DIR__ . '/../_catalogo.php';

$user = nc_boot();
$pdo = db();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

$q = trim((string)($_GET['produto'] ?? ''));
if (strlen($q) < 2 || !nc_catalog_ready($pdo)) {
    exit;
}
$stmt = $pdo->prepare('SELECT id,sku,name,sale_price,stock_qty,unit FROM products WHERE active=1 AND (sku LIKE ? OR name LIKE ?) ORDER BY name LIMIT 8');
$stmt->execute([nc_like($q), nc_like($q)]);
$rows = $stmt->fetchAll();
if (!$rows) {
    echo '<p class="nc-help">Nenhum produto no catálogo. Preencha o item manualmente.</p>';
    exit;
}
foreach ($rows as $r) {
    echo '<button type="button" class="nc-search-item" data-nc-product data-id="' . (int)$r['id'] . '" data-sku="' . e((string)$r['sku'])
        . '" data-name="' . e((string)$r['name']) . '" data-price="' . e(number_format((float)$r['sale_price'], 2, '.', '')) . '">'
        . '<span>' . e($r['sku'] . ' · ' . $r['name']) . '</span><small class="nc-muted">' . e(money($r['sale_price']) . ' · saldo ' . nc_qty($r['stock_qty']) . ' ' . $r['unit']) . '</small></button>';
}
