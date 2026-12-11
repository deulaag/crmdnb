<?php
declare(strict_types=1);

require_once __DIR__ . '/_layout.php';
require_once __DIR__ . '/partials/configuracoes.php';

$user = nc_boot();
$isAdmin = nc_is_admin($user);
if ($isAdmin) {
    ensure_commission_policy_schema(db());
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    nc_require_post();
    if (!$isAdmin) {
        http_response_code(403);
        exit('Acesso restrito ao administrador.');
    }
    require_once __DIR__ . '/_configuracoes_acoes.php';
    nc_config_handle(db(), $user);
}

nc_header('Configurações', 'configuracoes');
nc_page_header($isAdmin ? 'Integrações, segurança, automações e preferências' : 'Preferências deste navegador', 'Configurações');

$groups = [
    ['key' => 'theme', 'title' => 'Tema', 'help' => 'Claro, escuro ou o mesmo do seu sistema operacional.',
     'options' => ['light' => 'Claro', 'dark' => 'Escuro', 'system' => 'Seguir sistema']],
    ['key' => 'density', 'title' => 'Densidade das tabelas', 'help' => 'A compacta mostra mais linhas na tela.',
     'options' => ['comfortable' => 'Confortável', 'compact' => 'Compacta']],
    ['key' => 'sidebar', 'title' => 'Menu lateral', 'help' => 'Também pode recolher com a tecla [ em qualquer tela.',
     'options' => ['expanded' => 'Expandido', 'collapsed' => 'Recolhido']],
];
?>
<section class="nc-card nc-section" aria-labelledby="h-aparencia">
    <h2 class="nc-card-title" id="h-aparencia">Aparência</h2>
    <p class="nc-muted">As escolhas ficam salvas neste navegador e valem só para você.</p>
    <div class="nc-prefs">
        <?php foreach ($groups as $g): ?>
            <fieldset class="nc-pref">
                <legend><?= e($g['title']) ?></legend>
                <p class="nc-help"><?= e($g['help']) ?></p>
                <div class="nc-segmented nc-segmented-radio">
                    <?php foreach ($g['options'] as $value => $label): ?>
                        <label class="nc-seg-radio">
                            <input type="radio" name="pref-<?= e($g['key']) ?>" value="<?= e($value) ?>" data-nc-pref="<?= e($g['key']) ?>">
                            <span><?= e($label) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
        <?php endforeach; ?>
    </div>
</section>

<?php if ($isAdmin): ?>
<section class="nc-card nc-section" aria-labelledby="h-atalhos">
    <h2 class="nc-card-title" id="h-atalhos">Atalhos</h2>
    <ul class="nc-shortcuts">
        <li><a class="nc-shortcut" href="<?= e(nc_url('usuarios.php')) ?>"><strong>Usuários</strong><span class="nc-muted">Criar acessos, trocar senha, ativar e desativar.</span></a></li>
        <li><a class="nc-shortcut" href="#marca"><strong>Identidade visual</strong><span class="nc-muted">Logos do portal e do PDF.</span></a></li>
        <li><a class="nc-shortcut" href="#rd_crm"><strong>RD Station, IA, e-mail, CNPJ e segurança</strong><span class="nc-muted">Credenciais protegidas das integrações.</span></a></li>
        <li><a class="nc-shortcut" href="#lembretes-orcamento"><strong>Automações</strong><span class="nc-muted">Lembretes de orçamento e modelos de e-mail pós-visita.</span></a></li>
        <li><a class="nc-shortcut" href="#politicas-pessoa"><strong>Políticas de comissão</strong><span class="nc-muted">Parâmetros por pessoa.</span></a></li>
        <li><a class="nc-shortcut" href="#integracoes"><strong>Saneamento e n8n</strong><span class="nc-muted">BrasilAPI e agendamento do Saneamento.</span></a></li>
        <li><a class="nc-shortcut" href="<?= e(nc_url('saneamento.php')) ?>"><strong>Saneamento de CNPJ e duplicadas</strong><span class="nc-muted">Fila de CNPJ, sugestões da IA e mesclagem.</span></a></li>
        <li><a class="nc-shortcut" href="<?= e(nc_url('migrations/run.php')) ?>"><strong>Migrações do banco</strong><span class="nc-muted">Aplica as alterações aditivas pendentes.</span></a></li>
    </ul>
</section>
<?php nc_cfg_branding(db());
nc_cfg_integrations(db());
nc_cfg_automation(db());
nc_cfg_policies_and_lines(db());
endif; ?>
<?php if ($isAdmin):
    $pdo = db();
    $sanFile = __DIR__ . '/_saneamento.php';
    $sanPartial = __DIR__ . '/partials/saneamento.php'; ?>
<div id="integracoes"></div>
<?php if (is_file($sanFile) && is_file($sanPartial)):
    require_once $sanFile;
    require_once $sanPartial;
    if (nc_san_ready($pdo)):
        nc_san_settings_section($pdo, true, 'config');
    else: ?>
<section class="nc-card nc-section" aria-labelledby="h-integ">
    <h2 class="nc-card-title" id="h-integ">Integrações</h2>
    <div class="nc-alert nc-alert-warning" role="status">As tabelas do Saneamento ainda não existem. <a href="<?= e(nc_url('migrations/run.php')) ?>">Aplicar a migração 011</a> para liberar BrasilAPI, OpenAI e n8n.</div>
</section>
    <?php endif;
endif;
    $hasProb = nc_column_exists($pdo, 'funnel_stages', 'probability');
    $stages = $pdo->query('SELECT f.label funnel_label, fs.id, fs.name' . ($hasProb ? ', fs.probability' : ', NULL probability') . '
        FROM funnel_stages fs JOIN funnels f ON f.id = fs.funnel_id WHERE f.active = 1 ORDER BY f.sort_order, fs.sort_order')->fetchAll(); ?>
<section class="nc-card nc-section" aria-labelledby="h-prob">
    <h2 class="nc-card-title" id="h-prob">Probabilidade por etapa</h2>
    <p class="nc-muted">Percentual exibido nos cards do kanban de Oportunidades. Deixe em branco para não exibir.</p>
    <?php if (!$hasProb): ?>
        <div class="nc-alert nc-alert-warning" role="status">A coluna de probabilidade ainda não existe. <a href="<?= e(nc_url('migrations/run.php')) ?>">Aplicar migrações</a>.</div>
    <?php elseif (!$stages): ?>
        <p class="nc-muted">Nenhum funil ativo.</p>
    <?php else: ?>
        <div class="nc-table-wrap nc-flat">
            <table class="nc-table">
                <thead><tr><th>Funil</th><th>Etapa</th><th class="is-num">Probabilidade (%)</th><th><span class="nc-sr-only">Salvar</span></th></tr></thead>
                <tbody>
                <?php foreach ($stages as $st): ?>
                    <tr>
                        <td><?= e((string)$st['funnel_label']) ?></td>
                        <td><?= e((string)$st['name']) ?></td>
                        <td colspan="2">
                            <form class="nc-inline-fields" method="post" hx-post="<?= e(nc_url('acoes/etapa-probabilidade.php')) ?>" hx-swap="none">
                                <input type="hidden" name="stage_id" value="<?= (int)$st['id'] ?>">
                                <label class="nc-sr-only" for="pb-<?= (int)$st['id'] ?>">Probabilidade da etapa <?= e((string)$st['name']) ?></label>
                                <input class="nc-input nc-auto" id="pb-<?= (int)$st['id'] ?>" type="number" name="probability" min="0" max="100" step="1" inputmode="numeric"
                                       value="<?= $st['probability'] !== null ? (int)$st['probability'] : '' ?>" placeholder="—">
                                <button class="nc-btn nc-btn-secondary" type="submit">Salvar</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php endif;

nc_footer();
