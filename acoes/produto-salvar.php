<?php
declare(strict_types=1);

/** Gravar SKU (admin e gestor). */
require_once __DIR__ . '/../_app.php';
require_once __DIR__ . '/../_catalogo.php';
require_once __DIR__ . '/../partials/catalogo.php';

$user = nc_boot();
nc_require_post();
if (!nc_catalog_can_manage($user)) {
    nc_fail('Ação não permitida.', 403);
}
$pdo = db();

$v = nc_product_defaults();
foreach ($v as $key => $_) {
    $v[$key] = trim((string)($_POST[$key] ?? ''));
}

try {
    nc_product_save($pdo, $user, $v);
    flash('success', 'Produto salvo.');
    header('HX-Refresh: true');
    exit;
} catch (Throwable $e) {
    http_response_code(422);
    header('Content-Type: text/html; charset=utf-8');
    nc_product_form($pdo, $v, $e->getMessage());
}
