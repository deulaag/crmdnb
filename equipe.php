<?php
declare(strict_types=1);

require_once __DIR__ . '/_layout.php';
require_once __DIR__ . '/partials/comissao.php';

$user = nc_boot();
$pdo = db();
$isAdmin = nc_is_admin($user);
$isManager = nc_is_manager($user);
$selfId = (int)$user['id'];

$month = valid_month($_GET['mes'] ?? null);
$aba = (string)($_GET['aba'] ?? 'reps');
$aba = in_array($aba, ['extrato', 'apuracao', 'politicas'], true) ? $aba : 'reps';
if ($aba === 'politicas' && !$isManager) {
    $aba = 'reps';
}
$personFilter = $isManager ? (int)($_GET['pessoa'] ?? 0) : $selfId;
[$year, $mon] = array_map('intval', explode('-', $month));
$isCurrent = $month === current_month();
$isPast = $month < current_month();

$report = nc_commission_report($pdo, $month);
$summary = $report['summary'];

// comercial (e demais papéis sem gestão) vê só o próprio card e o próprio extrato.
$reps = array_values(array_filter(
    nc_commission_reps($report),
    static fn($p) => $isManager || (int)$p['id'] === $selfId
));
$statement = array_values(array_filter(
    $report['statement'],
    static fn($r) => ($isManager || (int)$r['person_id'] === $selfId)
        && ($personFilter === 0 || (int)$r['person_id'] === $personFilter)
));

// --- KPIs (a soma dos cards bate com o KPI) ---
$goalSum = 0.0;
$hasGoal = false;
$billedReps = 0.0;
$payable = 0.0;
foreach ($reps as $p) {
    $s = $summary[(int)$p['id']];
    if ($s['target'] !== null && (int)$p['active'] === 1) {
        $goalSum += (float)$s['target'];
        $hasGoal = true;
    }
    $billedReps += (float)$s['billed'];
    if ($s['closing_status'] !== 'paga') {
        $payable += (float)$s['commission'];
    }
}
$realized = $isManager ? (float)$report['team_billed'] : $billedReps;
$attain = $hasGoal && $goalSum > 0 ? $realized / $goalSum * 100 : null;
$attainSub = $attain !== null && $attain >= 100 ? 'Meta batida' : ($isCurrent ? 'Em andamento' : ($isPast ? 'Encerrado' : 'Mês futuro'));

$openToClose = false;
foreach ($report['people'] as $p) {
    $s = $summary[(int)$p['id']];
    if (!$s['from_snapshot'] && $s['has_policy'] && $s['orders'] > 0) {
        $openToClose = true;
        break;
    }
}

$canClose = $isManager && $report['has_closings'] && $openToClose && $month <= current_month();

$actions = '';
if ($isManager) {
    $actions = '<button type="button" class="nc-btn nc-btn-primary" hx-get="' . e(nc_url('acoes/representante-form.php?mes=' . $month))
        . '" hx-target="#nc-drawer-body" hx-swap="innerHTML">' . nc_icon('plus', 18) . ' Cadastrar Representante</button>';
}

nc_header('Equipe & Comissões', 'equipe', ['Equipe & Comissões']);
nc_page_header(
    nc_month_label($month) . ' · ' . nc_money_short($realized) . ' faturados',
    'Equipe Comercial, Metas & Comissões',
    $actions,
    'Representantes comerciais (RCAs), metas de faturamento e fechamento de comissões.'
);
?>
<div class="nc-filterbar">
    <form method="get" class="nc-inline-field">
        <input type="hidden" name="aba" value="<?= e($aba) ?>">
        <?php if ($personFilter > 0 && $isManager): ?><input type="hidden" name="pessoa" value="<?= $personFilter ?>"><?php endif; ?>
        <label for="eq-mes">Mês</label>
        <input class="nc-input" id="eq-mes" type="month" name="mes" value="<?= e($month) ?>" data-nc-autosubmit>
    </form>
</div>

<?php if (!$report['has_targets'] && $isAdmin): ?>
    <div class="nc-alert nc-alert-warning" role="status">
        A tabela de metas ainda não existe, então as metas ficam ocultas.
        <a href="<?= e(nc_url('migrations/run.php')) ?>">Aplicar migrações</a>.
    </div>
<?php endif; ?>

<div class="nc-kpis">
    <?php
    nc_kpi('Meta Global da Equipe', $hasGoal ? money($goalSum) : '—', $hasGoal ? 'Soma das metas mensais de vendas' : 'Nenhuma meta cadastrada', 'target', 'info');
    nc_kpi('Faturamento Realizado', money($realized), 'Pedidos faturados no período', 'trending', 'success', 'success');
    nc_kpi('Atingimento da Meta', $attain !== null ? number_format($attain, 1, ',', '.') . '%' : '—', $attain !== null ? $attainSub : 'Sem meta para comparar', 'medal', 'warning');
    nc_kpi('Comissões a Pagar', money($payable), 'Pendentes de quitação', 'dollar', 'neutral');
    ?>
</div>

<div class="nc-tabbar">
    <div class="nc-tabs" role="tablist" aria-label="Seções">
        <a class="nc-tab<?= $aba === 'reps' ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $aba === 'reps' ? 'true' : 'false' ?>"
           href="<?= e(nc_query_url(['aba' => null])) ?>">Representantes <span class="nc-tab-count"><?= count($reps) ?></span></a>
        <a class="nc-tab<?= $aba === 'extrato' ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $aba === 'extrato' ? 'true' : 'false' ?>"
           href="<?= e(nc_query_url(['aba' => 'extrato'])) ?>">Extrato de Comissões <span class="nc-tab-count"><?= count($statement) ?></span></a>
        <a class="nc-tab<?= $aba === 'apuracao' ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $aba === 'apuracao' ? 'true' : 'false' ?>"
           href="<?= e(nc_query_url(['aba' => 'apuracao', 'pessoa' => null])) ?>">Apuração mensal</a>
        <?php if ($isManager): ?>
        <a class="nc-tab<?= $aba === 'politicas' ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $aba === 'politicas' ? 'true' : 'false' ?>"
           href="<?= e(nc_query_url(['aba' => 'politicas', 'pessoa' => null])) ?>">Políticas por pessoa <span class="nc-tab-count"><?= count($report['people']) ?></span></a>
        <?php endif; ?>
    </div>
    <div class="nc-search-field-inline">
        <?= nc_icon('search', 18) ?>
        <label class="nc-sr-only" for="eq-busca">Buscar representante</label>
        <input class="nc-input" id="eq-busca" type="search" placeholder="Buscar representante..." autocomplete="off"
               data-nc-filter="#eq-lista" aria-controls="eq-lista">
    </div>
</div>

<div id="eq-lista">
<?php if ($aba === 'reps'): ?>
    <?php if (!$reps): ?>
        <?php nc_empty(
            'Nenhum representante com política de comissão',
            'Cadastre um representante ou defina a política de comissão de um usuário para vê-lo aqui.',
            $isManager ? '<button type="button" class="nc-btn nc-btn-primary" hx-get="' . e(nc_url('acoes/representante-form.php?mes=' . $month)) . '" hx-target="#nc-drawer-body" hx-swap="innerHTML">Cadastrar Representante</button>' : ''
        ); ?>
    <?php else: ?>
        <div class="nc-people">
            <?php foreach ($reps as $p):
                $id = (int)$p['id'];
                $s = $summary[$id];
                $pct = $s['target'] !== null && $s['target'] > 0 ? $s['billed'] / $s['target'] * 100 : null;
                $editUrl = nc_url('acoes/representante-form.php?id=' . $id . '&mes=' . $month); ?>
                <article class="nc-person<?= (int)$p['active'] === 1 ? '' : ' is-inactive' ?>" data-nc-filter-item data-nc-filter-text="<?= e(strtolower((string)$p['name'] . ' ' . (string)$p['email'])) ?>">
                    <header class="nc-person-head">
                        <span class="nc-avatar nc-avatar-lg" style="background:<?= e(nc_avatar_color($id)) ?>" aria-hidden="true"><?= e(nc_initials((string)$p['name'])) ?></span>
                        <div class="nc-person-id">
                            <h2><?= e((string)$p['name']) ?></h2>
                            <p class="nc-muted"><?= e(nc_policy_caption($report, $id)) ?><?= (int)$p['active'] === 1 ? '' : ' · inativo' ?></p>
                        </div>
                        <?php if ($isManager): ?>
                            <button type="button" class="nc-icon-btn" hx-get="<?= e($editUrl) ?>" hx-target="#nc-drawer-body" hx-swap="innerHTML"
                                    aria-label="Editar representante <?= e((string)$p['name']) ?>" title="Editar representante"><?= nc_icon('pencil', 18) ?></button>
                        <?php endif; ?>
                    </header>

                    <div class="nc-goal">
                        <div class="nc-bar-head">
                            <span>Progresso da Meta</span>
                            <strong class="nc-num"><?= $pct !== null ? e(number_format($pct, 1, ',', '.')) . '% (' . e(money($s['billed'])) . ')' : e(money($s['billed'])) ?></strong>
                        </div>
                        <?php if ($pct !== null): ?>
                            <div class="nc-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int)min(100, round($pct)) ?>" aria-label="Meta de <?= e((string)$p['name']) ?>">
                                <span style="width:<?= round(min(100, $pct), 1) ?>%"></span>
                            </div>
                            <div class="nc-bar-head nc-bar-foot"><span>Meta <?= e(money($s['target'])) ?></span><span><?= (int)$s['orders'] ?> pedido(s) faturado(s)</span></div>
                        <?php else: ?>
                            <div class="nc-progress is-empty" role="img" aria-label="Sem meta definida"><span style="width:0"></span></div>
                            <div class="nc-bar-head nc-bar-foot">
                                <span>Sem meta definida<?php if ($isManager): ?> ·
                                    <a href="<?= e($editUrl) ?>" hx-get="<?= e($editUrl) ?>" hx-target="#nc-drawer-body" hx-swap="innerHTML">Definir meta</a><?php endif; ?></span>
                                <span><?= (int)$s['orders'] ?> pedido(s) faturado(s)</span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <p class="nc-person-commission">
                        <span class="nc-muted">Comissão do mês</span>
                        <strong class="nc-num"><?= e(money($s['commission'])) ?></strong>
                        <?= nc_badge(nc_closing_label($s['closing_status']), $s['closing_status'] === 'paga' ? 'success' : ($s['closing_status'] === 'fechada' ? 'info' : 'warning')) ?>
                    </p>

                    <footer class="nc-person-foot">
                        <?php if ($p['email']): ?><span><?= nc_icon('mail', 16) ?> <?= e((string)$p['email']) ?></span><?php endif; ?>
                    </footer>
                </article>
            <?php endforeach; ?>
        </div>
        <p class="nc-empty-filter nc-muted" data-nc-filter-empty hidden>Nenhum representante encontrado para a busca.</p>
    <?php endif; ?>

<?php elseif ($aba === 'extrato'): ?>
    <div class="nc-toolbar">
        <?php if ($isManager): ?>
            <form method="get" class="nc-inline-field">
                <input type="hidden" name="aba" value="extrato"><input type="hidden" name="mes" value="<?= e($month) ?>">
                <label class="nc-sr-only" for="eq-pessoa">Representante</label>
                <select class="nc-input nc-auto" id="eq-pessoa" name="pessoa" data-nc-autosubmit>
                    <option value="">Todos os representantes</option>
                    <?php foreach (nc_commission_reps($report) as $p): ?>
                        <option value="<?= (int)$p['id'] ?>"<?= $personFilter === (int)$p['id'] ? ' selected' : '' ?>><?= e((string)$p['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        <?php endif; ?>
        <div class="nc-toolbar-actions">
            <a class="nc-btn nc-btn-secondary" href="<?= e(nc_url('acoes/equipe-csv.php?mes=' . $month . ($personFilter > 0 && $isManager ? '&pessoa=' . $personFilter : ''))) ?>"><?= nc_icon('download', 18) ?> Exportar CSV</a>
            <?php if ($canClose): ?>
                <button type="button" class="nc-btn nc-btn-primary" hx-post="<?= e(nc_url('acoes/equipe-fechar.php')) ?>" hx-vals='<?= e((string)json_encode(['mes' => $month])) ?>' hx-swap="none"
                        data-nc-confirm="Fechar <?= e(nc_month_label($month)) ?>? Os valores de comissão de cada pessoa serão congelados e o mês passa a ser exibido a partir do fechamento."
                        data-nc-confirm-title="Fechar mês" data-nc-confirm-ok="Fechar mês">Fechar mês</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$statement): ?>
        <?php nc_empty('Sem pedidos faturados', 'Nenhum pedido faturado neste mês gera comissão para o filtro escolhido.'); ?>
    <?php else:
        $totAmount = 0.0; $totCommission = 0.0; ?>
        <div class="nc-table-wrap">
            <table class="nc-table">
                <thead><tr>
                    <th>Pedido</th><th>Faturado em</th><th>Cliente</th><th>Representante</th>
                    <th class="is-num">Valor do pedido</th><th class="is-num">Base</th><th>% / Política</th><th class="is-num">Comissão</th><th>Status</th>
                </tr></thead>
                <tbody>
                <?php foreach ($statement as $r):
                    $totAmount += (float)$r['amount']; $totCommission += (float)$r['commission'];
                    $st = $r['status'] === 'aberta' ? null : (string)$r['status']; ?>
                    <tr data-nc-filter-item data-nc-filter-text="<?= e(strtolower((string)$r['person'] . ' ' . (string)$r['client'] . ' ' . (string)$r['number'])) ?>">
                        <td class="nc-num-left"><a href="<?= e(nc_url('pedido.php?id=' . (int)$r['order_id'])) ?>" hx-get="<?= e(nc_url('pedido.php?id=' . (int)$r['order_id'])) ?>" hx-target="#nc-drawer-body" hx-swap="innerHTML"><?= e((string)$r['number']) ?></a></td>
                        <td><?= e(nc_date((string)$r['invoice_date'])) ?></td>
                        <td><?= e((string)$r['client']) ?> <?= nc_badge($r['modality'] === 'agenciada' ? 'Agenciada' : 'Revenda', $r['modality'] === 'agenciada' ? 'info' : 'neutral') ?></td>
                        <td><?= e((string)$r['person']) ?></td>
                        <td class="is-num"><?= e(money($r['amount'])) ?></td>
                        <td class="is-num"><?= e(money($r['base'])) ?></td>
                        <td><?= e(rtrim(rtrim(number_format((float)$r['pct'], 2, ',', '.'), '0'), ',')) ?>%<br><small class="nc-muted"><?= e((string)$r['policy']) ?></small></td>
                        <td class="is-num"><strong><?= e(money($r['commission'])) ?></strong></td>
                        <td><?= nc_badge(nc_closing_label($st), $st === 'paga' ? 'success' : ($st === 'fechada' ? 'info' : 'warning')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr>
                    <th colspan="4" scope="row">Total</th>
                    <td class="is-num"><strong><?= e(money($totAmount)) ?></strong></td>
                    <td colspan="2"></td>
                    <td class="is-num"><strong><?= e(money($totCommission)) ?></strong></td>
                    <td></td>
                </tr></tfoot>
            </table>
        </div>
        <p class="nc-empty-filter nc-muted" data-nc-filter-empty hidden>Nenhuma linha encontrada para a busca.</p>
        <p class="nc-help">Somente pedidos faturados no mês entram na apuração. A comissão DNB de agenciamentos é um dado de integração, não um campo manual.</p>
    <?php endif; ?>

    <?php
    $closed = array_values(array_filter($reps, static fn($p) => $summary[(int)$p['id']]['closing_id'] !== null));
    if ($closed): ?>
        <section class="nc-card nc-section" aria-labelledby="h-fech">
            <h2 class="nc-card-title" id="h-fech">Fechamentos de <?= e(nc_month_label($month)) ?></h2>
            <div class="nc-table-wrap nc-flat">
                <table class="nc-table">
                    <thead><tr><th>Representante</th><th class="is-num">Faturado</th><th class="is-num">Comissão</th><th>Status</th><th><span class="nc-sr-only">Ação</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($closed as $p): $s = $summary[(int)$p['id']]; ?>
                        <tr>
                            <td><?= e((string)$p['name']) ?></td>
                            <td class="is-num"><?= e(money($s['billed'])) ?></td>
                            <td class="is-num"><strong><?= e(money($s['commission'])) ?></strong></td>
                            <td><?= nc_badge(nc_closing_label($s['closing_status']), $s['closing_status'] === 'paga' ? 'success' : 'info') ?>
                                <?php if ($s['closing_status'] === 'paga' && $s['paid_at']): ?><small class="nc-muted"> em <?= e(nc_date((string)$s['paid_at'])) ?></small><?php endif; ?></td>
                            <td class="is-actions">
                                <?php if ($isAdmin && $s['closing_status'] === 'fechada'): ?>
                                    <form class="nc-inline-fields" method="post" hx-post="<?= e(nc_url('acoes/equipe-pagar.php')) ?>" hx-swap="none"
                                          data-nc-confirm="Marcar a comissão de <?= e((string)$p['name']) ?> (<?= e(money($s['commission'])) ?>) como paga?"
                                          data-nc-confirm-title="Marcar como paga" data-nc-confirm-ok="Marcar como paga">
                                        <input type="hidden" name="id" value="<?= (int)$s['closing_id'] ?>">
                                        <label class="nc-sr-only" for="pg-<?= (int)$s['closing_id'] ?>">Data do pagamento</label>
                                        <input class="nc-input nc-auto" id="pg-<?= (int)$s['closing_id'] ?>" type="date" name="paid_at" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>" required>
                                        <button class="nc-btn nc-btn-secondary" type="submit">Marcar como paga</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <?php
    $breakdown = array_filter(nc_commission_breakdown($pdo, $report),
        static fn($id) => ($isManager || $id === $selfId) && ($personFilter === 0 || $id === $personFilter), ARRAY_FILTER_USE_KEY); ?>
    <details class="nc-details nc-details-neutral">
        <summary>Detalhamento por modalidade (<?= count($breakdown) ?>)</summary>
        <div class="nc-table-wrap nc-flat">
            <table class="nc-table">
                <thead><tr><th>Pessoa e política</th><th class="is-num">Pedidos faturados</th><th class="is-num">Revenda</th><th class="is-num">Agenciadas</th><th class="is-num">Base revenda</th><th class="is-num">Base agenciada</th><th class="is-num">Base calculada</th></tr></thead>
                <tbody>
                <?php foreach ($breakdown as $b): ?>
                    <tr>
                        <td><strong><?= e($b['name']) ?></strong><br><small class="nc-muted"><?= e($b['policy']) ?></small></td>
                        <td class="is-num"><?= (int)$b['orders'] ?></td>
                        <td class="is-num"><?= e(money($b['resale'])) ?></td>
                        <td class="is-num"><?= e(money($b['agency'])) ?></td>
                        <td class="is-num"><?= e(money($b['base_resale'])) ?></td>
                        <td class="is-num"><?= e(money($b['base_agency'])) ?><?= $b['agency'] > 0 && $b['dnb'] <= 0 ? '<br><small class="nc-muted">aguardando base de comissão DNB</small>' : '' ?></td>
                        <td class="is-num"><strong><?= e(money($b['total'])) ?></strong></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="nc-help">Pedidos faturados no mês pela data de faturamento. O quadro mostra o cálculo em aberto, mesmo em mês já fechado.</p>
    </details>
<?php elseif ($aba === 'apuracao'):
    $hasOcc = nc_table_exists($pdo, 'commission_occurrences');
    $occ = nc_occurrences($pdo, $month);
    $apuPeople = array_values(array_filter($report['people'], static function ($p) use ($report, $isManager, $selfId) {
        $pol = $report['policies'][(int)$p['id']];
        return (int)$p['active'] === 1 && $pol['active_operation'] && in_array($pol['policy_key'], NC_OCCURRENCE_POLICIES, true)
            && ($isManager || (int)$p['id'] === $selfId);
    }));
    $canEditOcc = $isManager && $hasOcc; ?>
    <section class="nc-card nc-section" aria-labelledby="h-apu">
        <h2 class="nc-card-title" id="h-apu">Apuração mensal · <?= e(nc_month_label($month)) ?> (somente ocorrências operacionais)</h2>
        <p class="nc-muted">
            A diretoria lança aqui apenas as desconformidades documentais (relatórios, pipeline, reuniões, assiduidade).
            Cada ocorrência reduz a bonificação em <?= NC_OCCURRENCE_PCT ?>%, limitada a 100%. Vale para Vendedor IR, Vendedor Externo e Suporte IR ativos na operação.
        </p>
        <?php if (!$hasOcc): ?>
            <div class="nc-alert nc-alert-warning" role="status">
                A tabela de ocorrências ainda não existe.
                <?php if ($isAdmin): ?><a href="<?= e(nc_url('migrations/run.php')) ?>">Aplicar a migração 012</a>.<?php else: ?>Peça ao administrador para aplicar as migrações.<?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if (!$apuPeople): ?>
            <?php nc_empty('Ninguém sujeito a ocorrências', 'Aparecem aqui as pessoas ativas na operação com política Vendedor IR, Vendedor Externo ou Suporte IR. Ajuste na aba Políticas por pessoa.'); ?>
        <?php else: ?>
            <div class="nc-table-wrap nc-flat">
                <table class="nc-table">
                    <thead><tr><th>Pessoa</th><th class="is-num">Redução na bonificação</th><th>Ocorrências operacionais (−<?= NC_OCCURRENCE_PCT ?>% cada)</th></tr></thead>
                    <tbody>
                    <?php foreach ($apuPeople as $p):
                        $id = (int)$p['id'];
                        $o = $occ[$id] ?? ['occurrences' => 0, 'notes' => ''];
                        $red = nc_occurrence_reduction($o['occurrences']); ?>
                        <tr data-nc-filter-item data-nc-filter-text="<?= e(strtolower((string)$p['name'])) ?>">
                            <td><strong><?= e((string)$p['name']) ?></strong><br><small class="nc-muted"><?= e(nc_policy_caption($report, $id)) ?></small></td>
                            <td class="is-num"><?= $red > 0 ? nc_badge('−' . $red . '%', $red >= 100 ? 'danger' : 'warning') : '<span class="nc-muted">—</span>' ?></td>
                            <td>
                                <?php if ($canEditOcc): ?>
                                    <form class="nc-inline-fields" method="post" hx-post="<?= e(nc_url('acoes/equipe-ocorrencias.php')) ?>" hx-swap="none" hx-disabled-elt="find button">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="user_id" value="<?= $id ?>">
                                        <input type="hidden" name="mes" value="<?= e($month) ?>">
                                        <label class="nc-sr-only" for="oc-<?= $id ?>">Ocorrências de <?= e((string)$p['name']) ?></label>
                                        <input class="nc-input nc-auto" id="oc-<?= $id ?>" type="number" name="occurrences" min="0" max="20" step="1" inputmode="numeric"
                                               value="<?= $o['occurrences'] > 0 ? $o['occurrences'] : '' ?>" placeholder="0" style="max-width:6rem">
                                        <label class="nc-sr-only" for="on-<?= $id ?>">Observação</label>
                                        <input class="nc-input" id="on-<?= $id ?>" name="notes" maxlength="500" value="<?= e($o['notes']) ?>" placeholder="Observação (opcional)">
                                        <button class="nc-btn nc-btn-secondary" type="submit">Salvar</button>
                                    </form>
                                <?php else: ?>
                                    <?= (int)$o['occurrences'] ?> ocorrência(s)<?= $o['notes'] !== '' ? '<br><small class="nc-muted">' . e($o['notes']) . '</small>' : '' ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="nc-empty-filter nc-muted" data-nc-filter-empty hidden>Ninguém encontrado para a busca.</p>
        <?php endif; ?>
        <p class="nc-help">O CRM online ainda não calcula a bonificação (escala pela meta e KPIs automáticos): a redução fica registrada aqui e entra na apuração feita pela diretoria.</p>
    </section>

<?php elseif ($aba === 'politicas'):
    $names = [];
    foreach ($report['people'] as $p) {
        $names[(int)$p['id']] = (string)$p['name'];
    }
    $withPolicy = count(array_filter($report['policies'], static fn($pol) => $pol['policy_key'] !== 'sem_politica'));
    $fmtParam = static function (string $label, $value): string {
        $v = (float)$value;
        if (str_contains($label, 'R$')) {
            return money($v);
        }
        $txt = rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
        return str_contains($label, '%') ? $txt . '%' : $txt;
    }; ?>
    <?php if ($isAdmin): ?>
        <details class="nc-details nc-details-neutral"<?= $withPolicy === 0 ? ' open' : '' ?>>
            <summary>Importar equipe do modelo local (DNB_CRM_Teste_Local.html)</summary>
            <p class="nc-help">
                Traz as pessoas, as políticas com os parâmetros, os vínculos de suporte e orientação e as ocorrências da apuração.
                Envie o arquivo <code>equipe_modelo_local.json</code> ou, para levar o que foi editado no navegador, abra o HTML,
                pressione F12 › Console, rode o comando abaixo e cole o resultado no campo.
            </p>
            <pre class="nc-code"><code>copy(JSON.stringify({config: JSON.parse(localStorage.getItem('dnb:dnb-crm-config')), apuracao: JSON.parse(localStorage.getItem('dnb:dnb-crm-apuracao') || '{}')}))</code></pre>
            <form class="nc-form" method="post" hx-post="<?= e(nc_url('acoes/equipe-importar.php')) ?>" hx-encoding="multipart/form-data"
                  hx-target="#eq-import-result" hx-swap="innerHTML" hx-disabled-elt="find button[type=submit]">
                <?= csrf_field() ?>
                <input type="hidden" name="step" value="preview">
                <div class="nc-field">
                    <label for="eq-imp-file">Arquivo JSON</label>
                    <input class="nc-input" id="eq-imp-file" type="file" name="arquivo" accept=".json,application/json">
                </div>
                <div class="nc-field">
                    <label for="eq-imp-json">Ou cole o JSON</label>
                    <textarea class="nc-input" id="eq-imp-json" name="json" rows="4" spellcheck="false" placeholder='{"config":{"vendedores":[...]},"apuracao":{}}'></textarea>
                </div>
                <div class="nc-form-actions">
                    <button type="submit" class="nc-btn nc-btn-secondary">Pré-visualizar</button>
                </div>
            </form>
            <div id="eq-import-result" aria-live="polite"></div>
        </details>
    <?php endif; ?>

    <div class="nc-table-wrap">
        <table class="nc-table">
            <thead><tr>
                <th>Pessoa</th><th>Operação</th><th>Política</th><th>Parâmetros</th><th>Vínculos</th>
                <th class="is-num">Meta de propostas derivada</th><th><span class="nc-sr-only">Ação</span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($report['people'] as $p):
                $id = (int)$p['id'];
                $pol = $report['policies'][$id];
                $def = $report['definitions'][$pol['policy_key']] ?? $report['definitions']['sem_politica'];
                $labels = commission_policy_field_labels((string)$pol['policy_key']);
                $links = [];
                if ($pol['operation_role'] === 'suporte') {
                    $sup = array_filter([$names[$pol['linked_user_id'] ?? 0] ?? null, $names[$pol['linked_user_id2'] ?? 0] ?? null]);
                    $links[] = $sup ? 'Suporte de ' . implode(' e ', $sup) : 'Suporte sem vínculo (vendas próprias)';
                }
                if (!empty($pol['mentor_user_id']) && isset($names[$pol['mentor_user_id']])) {
                    $links[] = 'Orientado por ' . $names[$pol['mentor_user_id']];
                }
                if ($pol['hired_month'] !== '') {
                    $links[] = 'Contratação ' . nc_month_label($pol['hired_month']);
                }
                $proposal = nc_proposal_target($pol);
                $editUrl = nc_url('acoes/representante-form.php?id=' . $id . '&mes=' . $month); ?>
                <tr data-nc-filter-item data-nc-filter-text="<?= e(strtolower((string)$p['name'] . ' ' . (string)$p['email'])) ?>"<?= (int)$p['active'] === 1 ? '' : ' class="is-inactive"' ?>>
                    <td><strong><?= e((string)$p['name']) ?></strong><br><small class="nc-muted"><?= e((string)$p['email']) ?><?= (int)$p['active'] === 1 ? '' : ' · login inativo' ?></small></td>
                    <td><?= nc_badge($pol['active_operation'] ? 'Ativo na operação' : 'Fora da operação', $pol['active_operation'] ? 'success' : 'neutral') ?></td>
                    <td><?= e((string)$def['label']) ?><br><small class="nc-muted"><?= e((string)$pol['operation_role']) ?></small></td>
                    <td><small>
                        <?php if ($pol['policy_key'] === 'sem_politica'): ?>—<?php else:
                            $parts = [];
                            foreach ($labels as $k => $label) {
                                if (array_key_exists($k, $pol['params'])) {
                                    $parts[] = $label . ': ' . $fmtParam($label, $pol['params'][$k]);
                                }
                            }
                            echo e(implode(' · ', $parts));
                        endif; ?>
                    </small></td>
                    <td><small><?= e(implode(' · ', $links) ?: '—') ?></small></td>
                    <td class="is-num"><?= $proposal > 0 ? e(money($proposal)) . '<small class="nc-muted">/mês</small>' : '—' ?></td>
                    <td class="is-actions">
                        <button type="button" class="nc-icon-btn" hx-get="<?= e($editUrl) ?>" hx-target="#nc-drawer-body" hx-swap="innerHTML"
                                aria-label="Editar política de <?= e((string)$p['name']) ?>" title="Editar política"><?= nc_icon('pencil', 18) ?></button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="nc-empty-filter nc-muted" data-nc-filter-empty hidden>Ninguém encontrado para a busca.</p>
    <p class="nc-help">Alterar parâmetros muda o cálculo do mês corrente e seguintes. Registre alterações formais com aditivo à política.</p>
<?php endif; ?>
</div>
<?php
nc_footer();
