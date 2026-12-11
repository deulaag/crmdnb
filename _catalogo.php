<?php
declare(strict_types=1);

/**
 * Catálogo & Estoque (migração 005). O estoque oficial é o do ERP: faturar pedido não baixa saldo.
 */

require_once __DIR__ . '/_import.php';

const NC_STOCK_AUTO_DEBIT = false;
const NC_UNITS = ['UN', 'PC', 'CX', 'KIT', 'L', 'M'];

function nc_catalog_ready(PDO $pdo): bool
{
    return nc_table_exists($pdo, 'products') && nc_table_exists($pdo, 'stock_movements');
}

/** Custo, margem, cadastro e ajuste de estoque: somente administrador e gestor. */
function nc_catalog_can_manage(array $user): bool
{
    return nc_is_manager($user);
}

function nc_qty(float|int|string|null $value): string
{
    return rtrim(rtrim(number_format((float)$value, 2, ',', '.'), '0'), ',');
}

/** ['zerado'|'baixo'|'normal', rótulo, tom do selo] */
function nc_stock_status(array $p): array
{
    $qty = (float)$p['stock_qty'];
    if ($qty <= 0) {
        return ['zerado', 'Zerado', 'danger'];
    }
    if ($qty < (float)$p['min_stock_qty']) {
        return ['baixo', 'Abaixo do mínimo', 'warning'];
    }
    return ['normal', 'Normal', 'success'];
}

function nc_product_load(PDO $pdo, int $id): array
{
    $q = $pdo->prepare('SELECT p.*, pl.name line_name FROM products p LEFT JOIN product_lines pl ON pl.id=p.product_line_id WHERE p.id=?');
    $q->execute([$id]);
    $row = $q->fetch();
    if (!$row) {
        throw new RuntimeException('Produto não encontrado.');
    }
    return $row;
}

/** Movimenta o saldo em transação. Saldo negativo é bloqueado. Devolve o novo saldo. */
function nc_stock_move(PDO $pdo, int $productId, float $quantity, string $type, int $userId, ?string $reason = null): float
{
    if (round($quantity, 2) == 0.0) {
        throw new RuntimeException('Informe uma quantidade diferente de zero.');
    }
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $q = $pdo->prepare('SELECT stock_qty FROM products WHERE id=? FOR UPDATE');
        $q->execute([$productId]);
        $current = $q->fetchColumn();
        if ($current === false) {
            throw new RuntimeException('Produto não encontrado.');
        }
        $balance = round((float)$current + $quantity, 2);
        if ($balance < 0) {
            throw new RuntimeException('O saldo não pode ficar negativo (saldo atual: ' . nc_qty($current) . ').');
        }
        $pdo->prepare('UPDATE products SET stock_qty=? WHERE id=?')->execute([$balance, $productId]);
        $pdo->prepare('INSERT INTO stock_movements (product_id,movement_type,quantity,balance_after,reason,user_id) VALUES (?,?,?,?,?,?)')
            ->execute([$productId, $type, $quantity, $balance, $reason, $userId]);
        if ($own) {
            $pdo->commit();
        }
        return $balance;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Campos do formulário (todos como texto, para reexibir). */
function nc_product_defaults(): array
{
    return ['id' => 0, 'sku' => '', 'name' => '', 'product_line_id' => '', 'category' => '', 'unit' => 'UN', 'pack_size' => '',
        'sale_price' => '', 'cost_price' => '', 'stock_qty' => '', 'min_stock_qty' => '', 'active' => '1'];
}

/** Cria ou atualiza um SKU. O saldo só é informado na criação; depois muda por movimentação. */
function nc_product_save(PDO $pdo, array $user, array $v): int
{
    $id = (int)$v['id'];
    $sku = trim((string)$v['sku']);
    $name = trim((string)$v['name']);
    if ($sku === '' || $name === '') {
        throw new RuntimeException('Informe o SKU e a descrição.');
    }
    $unit = in_array($v['unit'], NC_UNITS, true) ? $v['unit'] : 'UN';
    $money = static function (string $raw, string $label): ?float {
        if (trim($raw) === '') {
            return null;
        }
        $n = nc_parse_money($raw);
        if ($n === null || $n < 0) {
            throw new RuntimeException($label . ' inválido.');
        }
        return $n;
    };
    $sale = $money((string)$v['sale_price'], 'Preço de venda') ?? 0.0;
    $cost = $money((string)$v['cost_price'], 'Custo');
    $min = $money((string)$v['min_stock_qty'], 'Estoque mínimo') ?? 0.0;
    $initial = $id > 0 ? null : $money((string)$v['stock_qty'], 'Saldo inicial');

    $q = $pdo->prepare('SELECT id FROM products WHERE sku=? AND id<>?');
    $q->execute([$sku, $id]);
    if ($q->fetchColumn()) {
        throw new RuntimeException('Já existe um produto com o SKU ' . $sku . '.');
    }

    $fields = [
        $sku, $name, (int)$v['product_line_id'] ?: null, trim((string)$v['category']) ?: null, $unit,
        trim((string)$v['pack_size']) ?: null, $sale, $cost, $min, !empty($v['active']) ? 1 : 0,
    ];
    if ($id > 0) {
        nc_product_load($pdo, $id);
        $pdo->prepare('UPDATE products SET sku=?,name=?,product_line_id=?,category=?,unit=?,pack_size=?,sale_price=?,cost_price=?,min_stock_qty=?,active=? WHERE id=?')
            ->execute([...$fields, $id]);
        audit($pdo, (int)$user['id'], 'update', 'product', $id, ['sku' => $sku]);
        return $id;
    }

    $pdo->prepare('INSERT INTO products (sku,name,product_line_id,category,unit,pack_size,sale_price,cost_price,min_stock_qty,active) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute($fields);
    $id = (int)$pdo->lastInsertId();
    if ($initial !== null && $initial > 0) {
        nc_stock_move($pdo, $id, $initial, 'ajuste', (int)$user['id'], 'Saldo inicial do cadastro');
    }
    audit($pdo, (int)$user['id'], 'create', 'product', $id, ['sku' => $sku]);
    return $id;
}

/**
 * Lê a planilha (sku, descricao, linha, unidade, preco, custo, estoque, minimo) e monta a prévia.
 * Nada é gravado aqui. Célula vazia significa "manter o que já existe".
 */
function nc_catalog_preview(PDO $pdo, array $file): array
{
    $rows = nc_catalog_read_upload($file);
    $headers = array_map(static fn($v) => normalized_name($v), array_shift($rows)['cells'] ?? []);
    $items = [];
    foreach ($rows as $r) {
        $assoc = [];
        foreach ($headers as $i => $header) {
            if ($header !== '') {
                $assoc[$header] = trim((string)($r['cells'][$i] ?? ''));
            }
        }
        if (array_filter($assoc, static fn($v) => $v !== '')) {
            $items[] = [(int)$r['n'], $assoc];
        }
    }
    if (!$items) {
        throw new RuntimeException('A planilha não tem linhas de dados.');
    }
    if (count($items) > 5000) {
        throw new RuntimeException('Importe no máximo 5.000 linhas por vez.');
    }

    $lines = [];
    foreach ($pdo->query('SELECT id,name FROM product_lines')->fetchAll() as $l) {
        $lines[normalized_name((string)$l['name'])] = (int)$l['id'];
    }
    $existing = [];
    foreach ($pdo->query('SELECT id,sku FROM products')->fetchAll() as $p) {
        $existing[strtolower((string)$p['sku'])] = (int)$p['id'];
    }

    $preview = [];
    $seen = [];
    foreach ($items as [$sheetRow, $row]) {
        $sku = pick_assoc_value($row, ['sku', 'codigo', 'código']);
        $name = pick_assoc_value($row, ['descricao', 'descrição', 'produto', 'nome']);
        $key = strtolower($sku);
        $errors = [];
        $data = ['sku' => $sku, 'name' => $name];

        if ($sku === '') {
            $errors[] = 'sem SKU';
        } elseif (isset($seen[$key])) {
            $errors[] = 'SKU repetido na planilha';
        } elseif (!isset($existing[$key]) && $name === '') {
            $errors[] = 'produto novo sem descrição';
        }
        $seen[$key] = true;

        $line = pick_assoc_value($row, ['linha', 'linha de produto']);
        if ($line !== '') {
            $data['product_line_id'] = $lines[normalized_name($line)] ?? product_line_id_from_text($pdo, $line);
            if (!$data['product_line_id']) {
                $errors[] = 'linha "' . $line . '" não reconhecida';
            }
        }
        $unit = strtoupper(pick_assoc_value($row, ['unidade', 'un']));
        if ($unit !== '') {
            if (!in_array($unit, NC_UNITS, true)) {
                $errors[] = 'unidade "' . $unit . '" inválida';
            }
            $data['unit'] = $unit;
        }
        foreach (['sale_price' => ['preco', 'preço', 'preco de venda'], 'cost_price' => ['custo'],
                  'stock_qty' => ['estoque', 'saldo'], 'min_stock_qty' => ['minimo', 'mínimo']] as $field => $keys) {
            $raw = pick_assoc_value($row, $keys);
            if ($raw === '') {
                continue;
            }
            $n = nc_parse_money($raw);
            if ($n === null || $n < 0) {
                $errors[] = $keys[0] . ' inválido';
            } else {
                $data[$field] = $n;
            }
        }

        $preview[] = ['line' => $sheetRow, 'id' => $existing[$key] ?? 0, 'data' => $data, 'errors' => $errors];
    }
    return $preview;
}

/** Valida o envio e lê a planilha com o mesmo leitor da Central de Importação. */
function nc_catalog_read_upload(array $file): array
{
    $tmp = (string)($file['tmp_name'] ?? '');
    $size = (int)($file['size'] ?? 0);
    if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
        throw new RuntimeException('Não foi possível receber o arquivo.');
    }
    if ($size <= 0 || $size > 15 * 1024 * 1024) {
        throw new RuntimeException('O arquivo deve ter no máximo 15 MB.');
    }
    return match (strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION))) {
        'csv' => nc_csv_parse((string)file_get_contents($tmp)),
        'xlsx' => nc_xlsx_with_zip($tmp, static fn(callable $get) => nc_xlsx_parse($get))['rows'],
        default => throw new RuntimeException('Formato não suportado. Use CSV ou XLSX.'),
    };
}

/** Grava as linhas sem erro (upsert por SKU). Devolve [novos, atualizados]. */
function nc_catalog_apply(PDO $pdo, array $user, array $preview): array
{
    $created = 0;
    $updated = 0;
    $userId = (int)$user['id'];
    $pdo->beginTransaction();
    try {
        foreach ($preview as $item) {
            if ($item['errors']) {
                continue;
            }
            $d = $item['data'];
            $stock = $d['stock_qty'] ?? null;
            unset($d['stock_qty']);
            if (($d['name'] ?? '') === '') {
                unset($d['name']);
            }
            $q = $pdo->prepare('SELECT id,stock_qty FROM products WHERE sku=? FOR UPDATE');
            $q->execute([$d['sku']]);
            $current = $q->fetch();

            // As chaves de $d vêm só de nc_catalog_preview (lista fixa de colunas).
            if ($current) {
                $id = (int)$current['id'];
                unset($d['sku']);
                if ($d) {
                    $set = implode(',', array_map(static fn($c) => "$c=?", array_keys($d)));
                    $pdo->prepare("UPDATE products SET $set WHERE id=?")->execute([...array_values($d), $id]);
                }
                $updated++;
                $delta = $stock !== null ? round($stock - (float)$current['stock_qty'], 2) : 0.0;
            } else {
                $cols = implode(',', array_keys($d));
                $marks = implode(',', array_fill(0, count($d), '?'));
                $pdo->prepare("INSERT INTO products ($cols) VALUES ($marks)")->execute(array_values($d));
                $id = (int)$pdo->lastInsertId();
                $created++;
                $delta = (float)($stock ?? 0);
            }
            if (round($delta, 2) != 0.0) {
                nc_stock_move($pdo, $id, $delta, 'importacao', $userId, 'Importação de planilha');
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    audit($pdo, $userId, 'import_catalog', 'product', null, ['created' => $created, 'updated' => $updated]);
    return [$created, $updated];
}
