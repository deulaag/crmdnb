<?php
declare(strict_types=1);

/** Linha da tabela do catálogo (também devolvida pelo ajuste rápido). */
function nc_catalog_row(array $p, bool $manage): void
{
    $id = (int)$p['id'];
    [, $statusLabel, $tone] = nc_stock_status($p);
    $sale = (float)$p['sale_price'];
    $margin = $p['cost_price'] !== null && $sale > 0 ? ($sale - (float)$p['cost_price']) / $sale * 100 : null;
    $formUrl = nc_url('acoes/produto-form.php?id=' . $id);
    ?>
    <tr id="prod-<?= $id ?>">
        <td class="nc-num-left nc-mono">
            <?php if ($manage): ?><a href="<?= e($formUrl) ?>" hx-get="<?= e($formUrl) ?>" hx-target="#nc-drawer-body" hx-swap="innerHTML"><?= e((string)$p['sku']) ?></a>
            <?php else: ?><?= e((string)$p['sku']) ?><?php endif; ?>
        </td>
        <td>
            <strong><?= e((string)$p['name']) ?></strong>
            <?= (int)$p['active'] === 1 ? '' : ' ' . nc_badge('Inativo') ?>
            <br><small class="nc-muted"><?= e(implode(' · ', array_filter([(string)$p['pack_size'], (string)$p['unit'], 'Mínimo ' . nc_qty($p['min_stock_qty'])]))) ?></small>
        </td>
        <td><?= e((string)($p['line_name'] ?: '—')) ?></td>
        <td class="is-num"><?= e(money($sale)) ?></td>
        <?php if ($manage): ?>
            <td class="is-num"><?= $p['cost_price'] !== null ? e(money($p['cost_price'])) : '—' ?></td>
            <td class="is-num"><?= $margin === null ? '—' : nc_badge(number_format($margin, 1, ',', '.') . '%', $margin >= 25 ? 'success' : ($margin >= 10 ? 'warning' : 'danger')) ?></td>
        <?php endif; ?>
        <td class="is-num"><strong><?= e(nc_qty($p['stock_qty'])) ?></strong> <?= e((string)$p['unit']) ?><br><?= nc_badge($statusLabel, $tone) ?></td>
        <?php if ($manage): ?>
            <td class="is-actions">
                <?php foreach ([-10, -1, 1, 10] as $step): ?>
                    <button class="nc-btn nc-btn-secondary" type="button" hx-post="<?= e(nc_url('acoes/estoque-ajuste.php')) ?>"
                            hx-vals='{"id":<?= $id ?>,"quantity":<?= $step ?>}' hx-target="#prod-<?= $id ?>" hx-swap="outerHTML" hx-disabled-elt="this"
                            aria-label="<?= $step > 0 ? 'Somar ' . $step : 'Retirar ' . abs($step) ?> no saldo de <?= e((string)$p['sku']) ?>"><?= $step > 0 ? '+' . $step : '−' . abs($step) ?></button>
                <?php endforeach; ?>
            </td>
        <?php endif; ?>
    </tr>
    <?php
}

function nc_product_form(PDO $pdo, array $v, string $error = ''): void
{
    $v = array_merge(nc_product_defaults(), $v);
    $id = (int)$v['id'];
    $lines = $pdo->query('SELECT id,name FROM product_lines WHERE active=1 ORDER BY sort_order')->fetchAll();
    $moves = [];
    if ($id > 0) {
        $q = $pdo->prepare('SELECT m.*,u.name user_name FROM stock_movements m LEFT JOIN users u ON u.id=m.user_id WHERE m.product_id=? ORDER BY m.id DESC LIMIT 50');
        $q->execute([$id]);
        $moves = $q->fetchAll();
    }
    $input = static function (string $key, string $label, string $attrs = '') use ($v): void {
        echo '<div class="nc-field"><label for="pf-' . e($key) . '">' . e($label) . '</label>'
            . '<input class="nc-input" id="pf-' . e($key) . '" name="' . e($key) . '" value="' . e((string)$v[$key]) . '" ' . $attrs . '></div>';
    };
    ?>
    <div data-drawer-title="<?= $id > 0 ? 'Editar SKU' : 'Novo SKU' ?>">
        <form class="nc-form" method="post" hx-post="<?= e(nc_url('acoes/produto-salvar.php')) ?>" hx-target="#nc-drawer-body" hx-swap="innerHTML" hx-disabled-elt="find button[type=submit]">
            <?php if ($error !== ''): ?><div class="nc-alert nc-alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="nc-field-grid">
                <?php $input('sku', 'SKU', 'required maxlength="80"'); $input('name', 'Descrição', 'required maxlength="255"'); ?>
                <div class="nc-field">
                    <label for="pf-line">Linha de produto</label>
                    <select class="nc-input" id="pf-line" name="product_line_id">
                        <option value="">—</option>
                        <?php foreach ($lines as $l): ?><option value="<?= (int)$l['id'] ?>"<?= (int)$v['product_line_id'] === (int)$l['id'] ? ' selected' : '' ?>><?= e((string)$l['name']) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <?php $input('category', 'Categoria', 'maxlength="120"'); ?>
                <div class="nc-field">
                    <label for="pf-unit">Unidade</label>
                    <select class="nc-input" id="pf-unit" name="unit">
                        <?php foreach (NC_UNITS as $u): ?><option<?= $v['unit'] === $u ? ' selected' : '' ?>><?= e($u) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <?php $input('pack_size', 'Embalagem', 'maxlength="60"');
                $input('sale_price', 'Preço de venda (R$)', 'inputmode="decimal"');
                $input('cost_price', 'Custo (R$)', 'inputmode="decimal"');
                $input('min_stock_qty', 'Estoque mínimo', 'inputmode="decimal"');
                if ($id === 0) {
                    $input('stock_qty', 'Saldo inicial', 'inputmode="decimal"');
                } ?>
            </div>
            <label class="nc-check"><input type="checkbox" name="active" value="1"<?= !empty($v['active']) ? ' checked' : '' ?>> Produto ativo</label>
            <div class="nc-form-actions">
                <button type="button" class="nc-btn nc-btn-secondary" data-nc-drawer-close>Cancelar</button>
                <button type="submit" class="nc-btn nc-btn-primary">Salvar</button>
            </div>
        </form>

        <?php if ($id > 0): ?>
            <section class="nc-ficha-section" aria-label="Movimentações">
                <h3>Ajustar saldo</h3>
                <form class="nc-inline-fields" method="post" hx-post="<?= e(nc_url('acoes/estoque-ajuste.php')) ?>" hx-target="#nc-drawer-body" hx-swap="innerHTML">
                    <input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="drawer" value="1">
                    <input class="nc-input" type="number" step="0.01" name="quantity" required placeholder="+ entra / − sai" aria-label="Quantidade do ajuste">
                    <input class="nc-input" name="reason" maxlength="255" placeholder="Motivo (opcional)" aria-label="Motivo do ajuste">
                    <button class="nc-btn nc-btn-secondary" type="submit">Lançar</button>
                </form>
                <h3>Movimentações (últimas 50)</h3>
                <?php if (!$moves): ?><p class="nc-muted">Nenhuma movimentação.</p><?php else: ?>
                    <ol class="nc-timeline">
                        <?php foreach ($moves as $m): ?>
                            <li>
                                <div class="nc-timeline-meta"><strong><?= (float)$m['quantity'] > 0 ? '+' : '' ?><?= e(nc_qty($m['quantity'])) ?></strong>
                                    <span class="nc-muted">saldo <?= e(nc_qty($m['balance_after'])) ?> · <?= e(ucfirst((string)$m['movement_type'])) ?> · <?= e((string)($m['user_name'] ?: 'Sistema')) ?> · <?= e(date('d/m/Y H:i', (int)strtotime((string)$m['created_at']))) ?></span></div>
                                <?php if ($m['reason']): ?><p><?= e((string)$m['reason']) ?></p><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
    <?php
}
