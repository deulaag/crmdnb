<?php
declare(strict_types=1);

/** Importar documentos: PDF do ERP, Salesforce, Cotador (JSON), OS em PDF e visitas em JSON. */
require_once __DIR__ . '/_layout.php';
require_once __DIR__ . '/_importar_documentos.php';

$user = nc_boot();
$pdo = db();
ensure_opportunity_visit_schema($pdo);
ensure_opportunity_tracking_schema($pdo);
ensure_commercial_automation_schema($pdo);

$manager = nc_is_manager($user);
$tabs = $manager
    ? ['erp' => 'PDF do ERP', 'salesforce' => 'Salesforce', 'cotador' => 'Cotador (JSON)', 'os' => 'OS em PDF (IA)', 'visitas' => 'Visitas (JSON)']
    : ['os' => 'OS em PDF (IA)', 'visitas' => 'Visitas (JSON)'];
$tab = (string)($_GET['tipo'] ?? '');
if (!isset($tabs[$tab])) {
    $tab = (string)array_key_first($tabs);
}
$self = nc_url('importar-documentos.php?tipo=' . $tab);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // Envio maior que post_max_size chega sem nenhum campo (nem o CSRF): explica em vez de dar "sessão expirada".
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        flash('danger', 'Os arquivos não chegaram: o envio ultrapassou o limite do servidor (' . ini_get('post_max_size') . ').');
        redirect($self);
    }
    nc_require_post();
    $action = (string)($_POST['action'] ?? '');
    try {
        if (in_array($action, ['erp', 'salesforce', 'cotador'], true) && !$manager) {
            throw new RuntimeException('Somente administradores e gestores importam orçamentos.');
        }
        if ($action === 'descartar') {
            unset($_SESSION['visit_pdf_drafts']);
            $result = ['success', 'Prévia extraída descartada.'];
        } else {
            $result = match ($action) {
                'erp' => nc_doc_import_erp($pdo, $user, $_FILES['erp_pdfs'] ?? []),
                'salesforce' => nc_doc_sync_salesforce($pdo, $user, $_FILES['salesforce_file'] ?? null),
                'cotador' => nc_doc_import_cotador($pdo, $user, (string)($_POST['cotador_json'] ?? '')),
                'extrair' => nc_doc_extract_visits($pdo, $user, $_FILES['visit_pdfs'] ?? []),
                'importar_extraidos' => nc_doc_import_extracted($pdo, $user, (array)($_POST['drafts'] ?? [])),
                'visitas' => nc_doc_import_visits_json($pdo, $user, (string)($_POST['visits_json'] ?? '')),
                default => throw new RuntimeException('Ação inválida.'),
            };
        }
        flash($result[0], $result[1]);
    } catch (JsonException) {
        flash('danger', 'O texto colado não é um JSON válido.');
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect($self);
}

$openai = nc_doc_openai($pdo);
$drafts = $_SESSION['visit_pdf_drafts'] ?? [];
$drafts = is_array($drafts) ? $drafts : [];
$area = in_array($tab, ['os', 'visitas'], true) ? 'visitas' : 'oportunidades';

nc_header('Importar documentos', $area, [$area === 'visitas' ? 'Visitas & Agenda' : 'Oportunidades', 'Importar documentos']);
nc_page_header('Leitura de arquivos e integrações com o Cotador e o Salesforce', 'Importar documentos');

$aiNotice = static function () use ($openai, $user): void {
    if ($openai['ready']) {
        echo '<p class="nc-muted">ChatGPT / OpenAI ativo · ' . e($openai['model']) . '</p>';
        return;
    }
    echo '<div class="nc-alert nc-alert-warning" role="status">A leitura por IA está desligada. '
        . (nc_is_admin($user)
            ? '<a href="' . e(nc_url('configuracoes.php#openai')) . '">Configure ChatGPT / OpenAI</a> para liberar.'
            : 'Peça ao administrador para configurar ChatGPT / OpenAI.')
        . '</div>';
};
$disabled = $openai['ready'] ? '' : ' disabled';
$open = static function (string $action, bool $upload = false): void {
    echo '<form class="nc-form" method="post"' . ($upload ? ' enctype="multipart/form-data"' : '') . ' data-nc-busy="'
        . ($upload ? 'O agente está lendo os arquivos. Não feche a página.' : 'Importando…') . '">'
        . csrf_field() . '<input type="hidden" name="action" value="' . e($action) . '">';
};
?>
<div class="nc-tabs" role="tablist" aria-label="Origem da importação">
    <?php foreach ($tabs as $key => $label): ?>
        <a class="nc-tab<?= $tab === $key ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $tab === $key ? 'true' : 'false' ?>"
           href="<?= e(nc_url('importar-documentos.php?tipo=' . $key)) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</div>

<?php if ($tab === 'erp'): ?>
<section class="nc-card nc-section">
    <h2 class="nc-card-title">Orçamentos do ERP em PDF</h2>
    <p class="nc-muted">O agente lê o documento e extrai número, data, cliente, vendedor, suporte, valor e linha. Aceita vários arquivos (até 20 MB cada). Revise os dados importados em Oportunidades.</p>
    <?php $aiNotice(); $open('erp', true); ?>
        <div class="nc-field">
            <label for="f-erp">Arquivos PDF</label>
            <input class="nc-input" id="f-erp" type="file" name="erp_pdfs[]" accept="application/pdf,.pdf" multiple required<?= $disabled ?>>
        </div>
        <div class="nc-form-actions"><button class="nc-btn nc-btn-primary" type="submit"<?= $disabled ?>>Importar PDFs</button></div>
    </form>
</section>

<?php elseif ($tab === 'salesforce'): ?>
<section class="nc-card nc-section">
    <h2 class="nc-card-title">Relatório semanal do Salesforce (agenciados IR)</h2>
    <p class="nc-muted">CSV, XLSX ou PDF. O agente identifica ID, cliente, valor, fase, proprietário e comissão DNB. Oportunidades já sincronizadas são atualizadas, nunca duplicadas.</p>
    <?php $aiNotice(); $open('salesforce', true); ?>
        <div class="nc-field">
            <label for="f-sf">Arquivo</label>
            <input class="nc-input" id="f-sf" type="file" name="salesforce_file" accept=".csv,.xlsx,application/pdf,.pdf" required<?= $disabled ?>>
        </div>
        <div class="nc-form-actions"><button class="nc-btn nc-btn-primary" type="submit"<?= $disabled ?>>Sincronizar relatório com IA</button></div>
    </form>
</section>

<?php elseif ($tab === 'cotador'): ?>
<section class="nc-card nc-section">
    <h2 class="nc-card-title">Propostas do Cotador DNB</h2>
    <p class="nc-muted">Cole o JSON gerado em “Exportar p/ CRM” no Cotador. Aceita um objeto ou uma lista com: numero, data, cliente, vendedor, suporte, linha ou tipo, valor.</p>
    <?php $open('cotador'); ?>
        <div class="nc-field">
            <label for="f-cot">JSON</label>
            <textarea class="nc-input" id="f-cot" name="cotador_json" rows="8" required placeholder='[{"numero":"...","data":"AAAA-MM-DD","cliente":"...","vendedor":"...","linha":"...","valor":0}]'></textarea>
        </div>
        <div class="nc-form-actions"><button class="nc-btn nc-btn-primary" type="submit">Importar propostas</button></div>
    </form>
</section>

<?php elseif ($tab === 'visitas'): ?>
<section class="nc-card nc-section">
    <h2 class="nc-card-title">Visitas em JSON</h2>
    <p class="nc-muted">Chaves aceitas: os, data, tipo, cliente, vendedor, contato, fone, setor, equipamentos, oportunidade. Cada visita gera follow-up em 3 dias e retorno em 60 dias.</p>
    <?php $open('visitas'); ?>
        <div class="nc-field">
            <label for="f-vj">JSON</label>
            <textarea class="nc-input" id="f-vj" name="visits_json" rows="8" required placeholder='[{"os":"...","data":"AAAA-MM-DD","cliente":"...","vendedor":"..."}]'></textarea>
        </div>
        <div class="nc-form-actions"><button class="nc-btn nc-btn-primary" type="submit">Importar visitas</button></div>
    </form>
</section>

<?php else: ?>
<section class="nc-card nc-section">
    <h2 class="nc-card-title">OS do iliot em PDF</h2>
    <p class="nc-muted">Até 10 PDFs de 20 MB cada. A IA extrai os dados e mostra uma prévia: nada é gravado antes da sua conferência. Limite do servidor por envio: <?= e((string)ini_get('post_max_size')) ?>.</p>
    <?php $aiNotice(); $open('extrair', true); ?>
        <div class="nc-field">
            <label for="f-os">Arquivos PDF</label>
            <input class="nc-input" id="f-os" type="file" name="visit_pdfs[]" accept="application/pdf,.pdf" multiple required<?= $disabled ?>>
        </div>
        <div class="nc-form-actions"><button class="nc-btn nc-btn-primary" type="submit"<?= $disabled ?>>Extrair dados com IA</button></div>
    </form>
</section>

<?php if ($drafts): $users = nc_users($pdo); ?>
<section class="nc-card nc-section" id="dados-extraidos">
    <h2 class="nc-card-title">Dados extraídos pela IA (<?= count($drafts) ?>)</h2>
    <p class="nc-muted">Revise e complete antes de importar.</p>
    <?php $open('importar_extraidos'); ?>
        <?php foreach ($drafts as $id => $d):
            $n = 'drafts[' . $id . ']';
            $field = static function (string $key, string $label, string $type = 'text', bool $required = false) use ($d, $id, $n): void {
                $htmlId = 'd-' . $id . '-' . $key;
                echo '<div class="nc-field"><label for="' . e($htmlId) . '">' . e($label) . ($required ? ' *' : '') . '</label>'
                    . '<input class="nc-input" id="' . e($htmlId) . '" type="' . e($type) . '" name="' . e($n . '[' . $key . ']') . '" value="' . e((string)($d[$key] ?? '')) . '"'
                    . ($required ? ' required' : '') . '></div>';
            };
            ?>
            <fieldset class="nc-fieldset">
                <legend><?= e((string)$d['arquivo']) ?></legend>
                <div class="nc-field-grid">
                    <?php $field('os', 'Nº da OS'); $field('data', 'Data', 'date', true); $field('cliente', 'Cliente', 'text', true); ?>
                    <div class="nc-field">
                        <label for="d-<?= e((string)$id) ?>-seller">Responsável</label>
                        <select class="nc-input" id="d-<?= e((string)$id) ?>-seller" name="<?= e($n . '[seller_user_id]') ?>">
                            <option value="">A definir</option>
                            <?php foreach ($users as $u): ?><option value="<?= (int)$u['id'] ?>"<?= (int)($d['seller_user_id'] ?? 0) === (int)$u['id'] ? ' selected' : '' ?>><?= e((string)$u['name']) ?></option><?php endforeach; ?>
                        </select>
                        <?php if (!empty($d['vendedor'])): ?><small class="nc-help">PDF informou: <?= e((string)$d['vendedor']) ?></small><?php endif; ?>
                    </div>
                    <?php $field('setor', 'Setor'); $field('contato', 'Contato'); $field('fone', 'Telefone'); $field('equipamentos', 'Equipamentos');
                    $field('data_sugerida', 'Data sugerida para retorno', 'date', true); $field('agendar', 'Retorno / nova visita sugerida', 'text', true); ?>
                </div>
                <div class="nc-field">
                    <label for="d-<?= e((string)$id) ?>-op">Oportunidades identificadas</label>
                    <textarea class="nc-input" id="d-<?= e((string)$id) ?>-op" name="<?= e($n . '[oportunidade]') ?>" rows="3"><?= e((string)($d['oportunidade'] ?? '')) ?></textarea>
                </div>
            </fieldset>
        <?php endforeach; ?>
        <div class="nc-form-actions"><button class="nc-btn nc-btn-primary" type="submit">Importar visita(s)</button></div>
    </form>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="descartar">
        <button class="nc-btn nc-btn-danger-outline" type="submit" data-nc-confirm="Descartar os dados extraídos? Nada será gravado." data-nc-confirm-ok="Descartar">Descartar extração</button>
    </form>
</section>
<?php endif; ?>
<?php endif;

nc_footer();
