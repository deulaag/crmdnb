<?php
declare(strict_types=1);

/** Catálogo & Estoque: lista de SKUs, ajuste rápido e importação de planilha com prévia. */
require_once __DIR__ . '/_layout.php';
require_once __DIR__ . '/_catalogo.php';
require_once __DIR__ . '/partials/catalogo.php';

$user = nc_boot();
$pdo = db();
$manage = nc_catalog_can_manage($user);

if (!nc_catalog_ready($pdo)) {
    nc_header('Catálogo & Estoque', 'catalogo');
    nc_empty('Falta preparar o banco de dados', 'Um administrador precisa aplicar a migração 005 do catálogo.',
        nc_is_admin($user) ? '<a class="nc-btn nc-btn-primary" href="' . e(nc_url('migrations/run.php')) . '">Aplicar migrações</a>' : '');
    nc_footer();
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    nc_require_post();
    if (!$manage) {
        http_response_code(403);
        exit('Somente administradores e gestores importam o catálogo.');
    }
    $action = (string)($_POST['action'] ?? '');
    $to = nc_url('catalogo.php?importar=1');
    try {
        if ($action === 'previa') {
            $_SESSION['catalog_preview'] = nc_catalog_preview($pdo, $_FILES['arquivo'] ?? []);
        } elseif ($action === 'confirmar') {
            if (empty($_SESSION['catalog_preview'])) {
                throw new RuntimeException('Envie a planilha novamente.');
            }
            [$created, $updated] = nc_catalog_apply($pdo, $user, $_SESSION['catalog_preview']);
            unset($_SESSION['catalog_preview']);
            flash('success', $created . ' produto(s) novo(s) e ' . $updated . ' atualizado(s).');
            $to = nc_url('catalogo.php');
        } else {
            unset($_SESSION['catalog_preview']);
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect($to);
}

if ($manage && ($_GET['importar'] ?? '') === '1') {
    $preview = $_SESSION['catalog_preview'] ?? [];
    nc_header('Importar catálogo', 'catalogo', ['Catálogo & Estoque', 'Importar planilha']);
    nc_page_header('CSV ou XLSX com as colunas sku, descricao, linha, unidade, preco, custo, estoque, minimo', 'Importar planilha'); ?>
    <section class="nc-card nc-section">
        <p class="nc-muted">Os produtos são identificados pelo SKU. Célula vazia mantém o que já está cadastrado. Nada é gravado antes da confirmação.</p>
        <form class="nc-form" method="post" enctype="multipart/form-data" data-nc-busy="Lendo a planilha.">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="previa">
            <div class="nc-field"><label for="cat-file">Arquivo (até 15 MB)</label><input class="nc-input" id="cat-file" type="file" name="arquivo" accept=".csv,.xlsx" required></div>
            <div class="nc-form-actions"><button class="nc-btn nc-btn-primary" type="submit">Ver prévia</button></div>
        </form>
    </section>
    <?php if ($preview):
        $bad = array_filter($preview, static fn($p) => $p['errors']);
        $new = array_filter($preview, static fn($p) => !$p['errors'] && !$p['id']);
        $upd = count($preview) - count($bad) - count($new); ?>
        <section class="nc-card nc-section">
            <h2 class="nc-card-title">Prévia: <?= count($new) ?> novos · <?= $upd ?> atualizados · <?= count($bad) ?> com erro</h2>
            <div class="nc-table-wrap nc-flat">
                <table class="nc-table">
                    <thead><tr><th>Linha</th><th>SKU</th><th>Descrição</th><th class="is-num">Preço</th><th class="is-num">Estoque</th><th>Situação</th></tr></thead>
                    <tbody>
                    <?php // erros primeiro; a tabela mostra até 200 linhas
                    foreach (array_slice(array_merge($bad, array_filter($preview, static fn($p) => !$p['errors'])), 0, 200) as $p): ?>
                        <tr>
                            <td><?= (int)$p['line'] ?></td>
                            <td class="nc-mono"><?= e((string)$p['data']['sku']) ?></td>
                            <td><?= e((string)($p['data']['name'] ?? '')) ?></td>
                            <td class="is-num"><?= isset($p['data']['sale_price']) ? e(money($p['data']['sale_price'])) : '—' ?></td>
                            <td class="is-num"><?= isset($p['data']['stock_qty']) ? e(nc_qty($p['data']['stock_qty'])) : '—' ?></td>
                            <td><?= $p['errors'] ? nc_badge(implode('; ', $p['errors']), 'danger') : nc_badge($p['id'] ? 'Atualiza' : 'Novo', $p['id'] ? 'info' : 'success') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="nc-help">As linhas com erro são ignoradas.</p>
            <div class="nc-inline-fields">
                <?php foreach (['confirmar' => ['Gravar no catálogo', 'nc-btn-primary'], 'descartar' => ['Descartar', 'nc-btn-secondary']] as $action => [$label, $class]): ?>
                    <form method="post" data-nc-busy="Gravando.">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="<?= e($action) ?>">
                        <button class="nc-btn <?= e($class) ?>" type="submit"><?= e($label) ?></button>
                    </form>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif;
    nc_footer();
    exit;
}

$q = trim((string)($_GET['q'] ?? ''));
$tab = (string)($_GET['aba'] ?? 'todos');
$perPage = 50;
$page = max(1, (int)($_GET['p'] ?? 1));
$below = 'p.active = 1 AND (p.stock_qty <= 0 OR p.stock_qty < p.min_stock_qty)';

$totals = $pdo->query("SELECT COALESCE(SUM(p.active),0) ativos, COALESCE(SUM(CASE WHEN p.active=1 THEN p.stock_qty * COALESCE(p.cost_price,0) ELSE 0 END),0) custo,
        COALESCE(SUM(CASE WHEN $below THEN 1 ELSE 0 END),0) abaixo FROM products p")->fetch();
$lines = $pdo->query('SELECT pl.id, pl.name, COUNT(p.id) qtd FROM product_lines pl JOIN products p ON p.product_line_id=pl.id WHERE pl.active=1 GROUP BY pl.id ORDER BY pl.sort_order')->fetchAll();

$where = [];
$params = [];
if ($tab === 'abaixo') {
    $where[] = $below;
} elseif ((int)$tab > 0) {
    $where[] = 'p.product_line_id = ?';
    $params[] = (int)$tab;
}
if ($q !== '') {
    $where[] = '(p.sku LIKE ? OR p.name LIKE ?)';
    array_push($params, nc_like($q), nc_like($q));
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$count = $pdo->prepare('SELECT COUNT(*) FROM products p' . $whereSql);
$count->execute($params);
$pages = max(1, (int)ceil((int)$count->fetchColumn() / $perPage));
$page = min($page, $pages);
$stmt = $pdo->prepare('SELECT p.*, pl.name line_name FROM products p LEFT JOIN product_lines pl ON pl.id=p.product_line_id'
    . $whereSql . ' ORDER BY p.active DESC, p.name LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
$stmt->execute($params);
$rows = $stmt->fetchAll();

nc_header('Catálogo & Estoque', 'catalogo');
$newButton = '<button type="button" class="nc-btn nc-btn-primary" hx-get="' . e(nc_url('acoes/produto-form.php')) . '" hx-target="#nc-drawer-body" hx-swap="innerHTML">+ Novo SKU</button>';
nc_page_header(
    (int)$totals['ativos'] . ' SKUs ativos' . ($manage ? ' · estoque a custo ' . money($totals['custo']) : '') . ' · ' . (int)$totals['abaixo'] . ' abaixo do mínimo',
    'Catálogo & Estoque',
    $manage ? '<a class="nc-btn nc-btn-secondary" href="' . e(nc_url('catalogo.php?importar=1')) . '">Importar planilha</a>' . $newButton : ''
);
$tabs = ['todos' => 'Todos'];
foreach ($lines as $l) {
    $tabs[(string)$l['id']] = (string)$l['name'];
}
$tabs['abaixo'] = 'Abaixo do mínimo';
?>
<div class="nc-tabs" role="tablist" aria-label="Linhas de produto">
    <?php foreach ($tabs as $key => $label): $key = (string)$key; ?>
        <a class="nc-tab<?= $tab === $key ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $tab === $key ? 'true' : 'false' ?>"
           href="<?= e(nc_query_url(['aba' => $key === 'todos' ? null : $key, 'p' => null])) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</div>
<form method="get" class="nc-toolbar" role="search">
    <?php if ($tab !== 'todos'): ?><input type="hidden" name="aba" value="<?= e($tab) ?>"><?php endif; ?>
    <label class="nc-sr-only" for="cat-q">Buscar</label>
    <input class="nc-input nc-grow" id="cat-q" type="search" name="q" value="<?= e($q) ?>" placeholder="Buscar por SKU ou descrição">
    <button class="nc-btn nc-btn-secondary" type="submit">Buscar</button>
</form>
<?php if (!$rows): ?>
    <?php nc_empty('Nenhum produto encontrado', $manage ? 'Cadastre o primeiro SKU ou importe uma planilha.' : 'Ajuste a busca ou o filtro.', $manage ? $newButton : ''); ?>
<?php else: ?>
    <div class="nc-table-wrap">
        <table class="nc-table">
            <thead><tr><th>SKU</th><th>Produto</th><th>Linha</th><th class="is-num">Preço de venda</th>
                <?php if ($manage): ?><th class="is-num">Custo</th><th class="is-num">Margem</th><?php endif; ?>
                <th class="is-num">Saldo</th><?php if ($manage): ?><th class="is-actions">Ajuste rápido</th><?php endif; ?></tr></thead>
            <tbody><?php foreach ($rows as $row) { nc_catalog_row($row, $manage); } ?></tbody>
        </table>
    </div>
    <?php nc_pagination($page, $pages); ?>
<?php endif;

nc_footer();
