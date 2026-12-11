<?php
$root = dirname(__DIR__);

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/** Concatena os arquivos (caminhos relativos à raiz). */
function src(string ...$files): string
{
    global $root;
    $out = '';
    foreach ($files as $file) {
        if (!is_file($root . '/' . $file)) {
            fail("Arquivo obrigatório ausente: {$file}");
        }
        $out .= file_get_contents($root . '/' . $file);
    }
    return $out;
}

function must(string $label, string $haystack, array $needles): void
{
    foreach ($needles as $needle) {
        if (!str_contains($haystack, $needle)) {
            fail("{$label}: {$needle}");
        }
    }
}

function must_not(string $label, string $haystack, array $needles): void
{
    foreach ($needles as $needle) {
        if (str_contains($haystack, $needle)) {
            fail("{$label}: {$needle}");
        }
    }
}

foreach ([
    // acesso, instalação e integrações
    'index.php','install.php','login.php','logout.php','session_refresh.php','branding_asset.php','opportunity_reminders.php',
    'rd_crm_oauth.php','rd_marketing_oauth.php','includes/rd_oauth_flow.php','includes/bootstrap.php','includes/auth.php','includes/security.php',
    'assets/css/app.css','assets/js/auth.js','assets/js/ui.js','assets/dnb-logo.png','config/database.example.php',
    // interface única na raiz
    '_app.php','_layout.php','_lib.php','painel.php','oportunidades.php','oportunidade.php','pedidos.php','pedido.php','visitas.php','cadencia.php',
    'clientes.php','cliente.php','equipe.php','catalogo.php','configuracoes.php','usuarios.php','importar.php','importar-documentos.php','saneamento.php',
    '_importar_documentos.php','_configuracoes_acoes.php','_catalogo.php','partials/configuracoes.php','partials/catalogo.php',
    'partials/oportunidade.php','partials/comissao.php','partials/icons.php','partials/kpi.php','partials/equipe.php',
    'partials/clientes-empresas.php','partials/clientes-contatos.php','partials/clientes-importacoes.php','partials/contato.php',
    'partials/empresa-picker.php','partials/empresa-mesclar.php','partials/importar.php',
    'acoes/busca.php','acoes/cliente-salvar.php','acoes/cnpj-consulta.php','acoes/meta-salvar.php','acoes/pedido-salvar.php','acoes/pedido-faturar.php',
    'acoes/visita-promover.php','acoes/agenda-status.php','acoes/agenda-reagendar.php','acoes/oportunidade-etapa.php','acoes/oportunidade-acao.php',
    'acoes/oportunidade-salvar.php','acoes/equipe-fechar.php','acoes/equipe-pagar.php','acoes/equipe-csv.php','acoes/representante-form.php',
    'acoes/representante-salvar.php','acoes/empresa-busca.php','acoes/contato-form.php','acoes/contato-salvar.php','acoes/contato-vincular-form.php',
    'acoes/contato-vincular.php','acoes/empresa-mesclar-form.php','acoes/empresa-mesclar.php','acoes/produto-form.php','acoes/produto-salvar.php',
    'acoes/produto-busca.php','acoes/estoque-ajuste.php',
    '_empresas.php','_empresas_merge.php','_import.php','_import_match.php','_import_run.php',
    'acoes/importar-enviar.php','acoes/importar-mapear.php','acoes/importar-processar.php','acoes/importar-revisar-form.php',
    'acoes/importar-resolver.php','acoes/importar-acao.php','acoes/importar-csv.php','acoes/importar-cnpja.php',
    'assets/css/novocrm.css','assets/js/novocrm.js','assets/js/theme-init.js','assets/vendor/htmx.min.js','assets/vendor/Sortable.min.js',
    // migrações
    'migrations/run.php','migrations/001_opportunity_position.sql','migrations/002_company_portfolio_status.sql','migrations/003_order_items.sql',
    'migrations/004_sales_targets.sql','migrations/004_user_monthly_target.sql','migrations/004b_migrate_monthly_target.sql','migrations/005_catalog.sql',
    'migrations/006_commission_closings.sql','migrations/007_stage_probability.sql','migrations/008_import_tracking_columns.sql',
    'migrations/009_import_tables.sql','migrations/010_import_extra_columns.sql',
] as $file) {
    if (!is_file($root . '/' . $file)) {
        fail("Arquivo obrigatório ausente: {$file}");
    }
}

$install = file_get_contents($root . '/install.php');
foreach (['opportunities','orders','visits','agenda','companies','contacts'] as $table) {
    if (preg_match('/INSERT\s+INTO\s+' . preg_quote($table, '/') . '\b/i', $install)) {
        fwrite(STDERR, "O instalador não pode criar registros comerciais em {$table}.\n");
        exit(1);
    }
}

$all = '';
foreach (glob($root . '/*.php') as $file) {
    $all .= file_get_contents($file);
}

if (str_contains($all, '.env')) {
    $clean = str_replace(['Não usamos <code>.env</code>.','Sem <code>.env</code>:'], '', $all);
    if (str_contains($clean, '.env')) {
        fwrite(STDERR, "Uso indevido de .env encontrado.\n");
        exit(1);
    }
}

$login = file_get_contents($root . '/login.php');
foreach (['sys_dnb_crm_user','sys_dnb_crm_pass','cf-turnstile-response','redirect_to'] as $needle) {
    if (!str_contains($login, $needle)) {
        fwrite(STDERR, "Login sem requisito de segurança: {$needle}\n");
        exit(1);
    }
}

$bootstrap = file_get_contents($root . '/includes/bootstrap.php');
foreach (["session_name('DNBCRMSESSID')", "'secure' => true", "'httponly' => true", "'samesite' => 'Lax'"] as $needle) {
    if (!str_contains($bootstrap, $needle)) {
        fwrite(STDERR, "Cookie de sessão fora do padrão: {$needle}\n");
        exit(1);
    }
}

if (preg_match("/['\"]domain['\"]\s*=>/i", $bootstrap)) {
    fwrite(STDERR, "Cookie de sessão não pode definir Domain amplo.\n");
    exit(1);
}

// Interface única: nada pode voltar a depender do endereço /novocrm nem das telas antigas.
$pages = '';
foreach ([...glob($root . '/*.php'), ...glob($root . '/acoes/*.php'), ...glob($root . '/partials/*.php'), $root . '/assets/js/novocrm.js'] as $file) {
    $pages .= file_get_contents($file);
}
must_not('Referência a caminho antigo', $pages, ["'/novocrm", '"/novocrm', "includes/layout.php", "cnpja_lookup.php'", 'assets/js/app.js', 'confirm("', "window.confirm("]);

$app = src('_app.php');
must('Trava de segurança ausente', $app, ["const NC_BASE = '/';", '/includes/auth.php', 'function nc_require_post', 'verify_csrf()', "'leitura'"]);
must('Redirecionamento de /novocrm ausente', src('Caddyfile'), ['redir @antigo', '/partials/*', '/_*.php']);
foreach (['orcamentos.php' => 'oportunidades.php', 'cronograma.php' => 'visitas.php', 'empresas.php' => 'clientes.php', 'comissoes.php' => 'equipe.php'] as $old => $new) {
    must("{$old} deve redirecionar (301)", src($old), [$new, '301']);
}

// Escopo do comercial: cada ação sobre registro de vendedor confere o dono.
must('Funções de escopo ausentes', src('_lib.php'), ['function nc_own_id', 'function nc_owns', 'function nc_assert_own']);
foreach (['oportunidade-acao','oportunidade-etapa','oportunidade-form','oportunidade-salvar','pedido-faturar','pedido-item','pedido-salvar',
          'visita-promover','visita-acao','agenda-status','agenda-reagendar','agenda-reagendar-form'] as $action) {
    if (!preg_match('/nc_(assert_own|owns|own_id)\(/', src("acoes/{$action}.php"))) {
        fail("acoes/{$action}.php sem checagem de dono do registro.");
    }
}

// Importações de documentos (vieram das telas antigas).
$docs = src('_importar_documentos.php');
must('Importação ausente', $docs, ['function nc_doc_import_cotador', 'function nc_doc_import_erp', 'function nc_doc_sync_salesforce',
    'function nc_doc_extract_visits', 'function nc_doc_import_visits_json', 'schedule_visit_commercial_automation']);
$docsPage = src('importar-documentos.php');
must('Tela de importação incompleta', $docsPage, ['nc_require_post()', 'nc_is_manager(', 'cotador', 'salesforce', 'enctype="multipart/form-data"']);
must('Triagem e funis ausentes', src('oportunidades.php', 'partials/oportunidade.php'), ['nc_opp_lead_triage', 'nc_opp_funnel_summary']);
must('Acompanhamento da oportunidade incompleto', src('oportunidade.php', 'partials/oportunidade.php', 'acoes/oportunidade-acao.php'),
    ['opportunity_notes', 'quote_completed_at', 'Motivo da perda']);
must_not('Campo manual de comissão DNB não pode existir', src('pedidos.php', 'pedido.php', 'partials/pedido.php', 'oportunidades.php', 'partials/oportunidade.php'),
    ['name="dnb_commission"', 'name="dnb_commission_estimated"']);

// Configurações (somente admin grava) e usuários.
$config = src('configuracoes.php', '_configuracoes_acoes.php', 'partials/configuracoes.php');
must('Configurações incompletas', $config, ['nc_require_post()', 'nc_is_admin(', 'portal_logo', 'pdf_logo', 'multipart/form-data',
    'rd_sync', 'rd_callback_url', 'action=connect', 'run_quote_reminders', 'run_commercial_reminders', '$defaults[\'templates\']']);
must('Modelos de e-mail ausentes', src('includes/functions.php'),
    ['followup_relacionamento', 'followup_oportunidade', 'followup_tecnico', 'visita_relacionamento', 'visita_oportunidade', 'visita_tecnica']);
must('Usuários sem trava', src('usuarios.php'), ['nc_require_post()', 'nc_is_admin(', 'password_hash']);

// Catálogo & Estoque: só admin/gestor grava; faturamento não baixa saldo.
must('Catálogo incompleto', src('_catalogo.php'), ['const NC_STOCK_AUTO_DEBIT = false;', 'function nc_stock_move', 'FOR UPDATE', 'function nc_catalog_preview']);
foreach (['produto-form', 'produto-salvar', 'estoque-ajuste'] as $action) {
    must("acoes/{$action}.php sem permissão", src("acoes/{$action}.php"), ['nc_catalog_can_manage(']);
}
foreach (['produto-salvar', 'estoque-ajuste'] as $action) {
    must("acoes/{$action}.php sem POST + CSRF", src("acoes/{$action}.php"), ['nc_require_post()']);
}

$functions = file_get_contents($root . '/includes/functions.php');
foreach ([
    'openai_read_salesforce_report',
    'openai_build_quote_reminder_email',
    'resend_send_email',
    'process_quote_reminders',
    'commercial_automation_defaults',
    'schedule_visit_commercial_automation',
    'process_commercial_agenda_reminders'
] as $needle) {
    if (!str_contains($functions, 'function ' . $needle)) {
        fwrite(STDERR, "Automação/agente ausente: {$needle}\n");
        exit(1);
    }
}

$job = file_get_contents($root . '/opportunity_reminders.php');
if (!str_contains($job, 'process_commercial_agenda_reminders')) {
    fwrite(STDERR, "Job diário não processa os lembretes do cronograma.\n");
    exit(1);
}

$functions = file_get_contents($root . '/includes/functions.php');
foreach (['Retornar ao cliente para acompanhar','+60 days'] as $needle) {
    if (!str_contains($functions, $needle)) {
        fwrite(STDERR, "Fallback obrigatório de retorno da IA ausente: {$needle}\n");
        exit(1);
    }
}

foreach (['rd_crm_oauth.php' => "'rd_crm'", 'rd_marketing_oauth.php' => "'rd_marketing'"] as $callbackFile => $providerNeedle) {
    $callback = file_get_contents($root . '/' . $callbackFile);
    if (!str_contains($callback, $providerNeedle) || !str_contains($callback, 'includes/rd_oauth_flow.php')) {
        fwrite(STDERR, "Callback OAuth inválido: {$callbackFile}
");
        exit(1);
    }
}

$oauth = file_get_contents($root . '/includes/rd_oauth_flow.php');
foreach (['require_admin()','random_bytes','hash_equals','rd_exchange_code'] as $needle) {
    if (!str_contains($oauth, $needle)) {
        fwrite(STDERR, "Callback OAuth da RD Station sem requisito: {$needle}\n");
        exit(1);
    }
}

$functions = file_get_contents($root . '/includes/functions.php');
foreach (['function rd_crm_sync','function rd_marketing_sync','accounts.rdstation.com/oauth/authorize','api.rd.services/oauth2/token','api.rd.services/auth/dialog','api.rd.services/auth/token','api.rd.services/crm/v2/','api.rd.services/platform/',"'grant_type'] = 'refresh_token'"] as $needle) {
    if (!str_contains($functions, $needle)) {
        fwrite(STDERR, "Integração RD Station CRM incompleta: {$needle}\n");
        exit(1);
    }
}

// Endereço inexistente não pode virar loop de redirecionamento.
must('index.php sem 404 para endereço inexistente', src('index.php'), ['http_response_code(404)']);
must('redirect() sem destino a partir da raiz', src('includes/functions.php'), ['$path = \'/\' . $path;']);

$ncJs = src('assets/js/novocrm.js');
must('JS sem tratamento de CSRF/419', $ncJs, ['htmx:configRequest', "'csrf_token'", 'htmx:responseError', '419']);

// V3: endpoints que gravam exigem POST + CSRF; mesclar é só admin; vincular em lote é admin/gestor.
foreach (['contato-salvar','contato-vincular','empresa-mesclar'] as $ncAction) {
    $src = file_get_contents($root . '/acoes/' . $ncAction . '.php');
    if (!str_contains($src, 'nc_require_post()')) {
        fwrite(STDERR, "acoes/{$ncAction}.php deve chamar nc_require_post() (POST + CSRF).\n");
        exit(1);
    }
}
foreach (['empresa-mesclar' => 'nc_is_admin(', 'empresa-mesclar-form' => 'nc_is_admin(', 'contato-vincular' => 'nc_is_manager(', 'contato-vincular-form' => 'nc_is_manager('] as $ncAction => $guard) {
    if (!str_contains(file_get_contents($root . '/acoes/' . $ncAction . '.php'), $guard)) {
        fwrite(STDERR, "acoes/{$ncAction}.php sem checagem de permissão ({$guard}).\n");
        exit(1);
    }
}
$ncRun = file_get_contents($root . '/migrations/run.php');
if (!str_contains($ncRun, 'create_index') || preg_match('/UNIQUE\s+INDEX/i', file_get_contents($root . '/migrations/008_import_tracking_columns.sql'))) {
    fwrite(STDERR, "a 008 só pode criar índices comuns (não únicos) pelo run.php.\n");
    exit(1);
}

// V3 (Central de Importação): só admin/gestor, POST + CSRF nas ações que gravam e nenhuma chamada externa durante a importação.
foreach (['importar-enviar','importar-mapear','importar-processar','importar-resolver','importar-acao','importar-cnpja'] as $ncAction) {
    $src = file_get_contents($root . '/acoes/' . $ncAction . '.php');
    if (!str_contains($src, 'nc_require_post()') || !str_contains($src, 'nc_is_manager(')) {
        fwrite(STDERR, "acoes/{$ncAction}.php deve exigir nc_require_post() e nc_is_manager().\n");
        exit(1);
    }
}
foreach (['importar-csv','importar-revisar-form'] as $ncAction) {
    if (!str_contains(file_get_contents($root . '/acoes/' . $ncAction . '.php'), 'nc_is_manager(')) {
        fwrite(STDERR, "acoes/{$ncAction}.php deve exigir nc_is_manager().\n");
        exit(1);
    }
}
if (!str_contains(file_get_contents($root . '/importar.php'), 'nc_is_manager(')) {
    fwrite(STDERR, "importar.php deve exigir nc_is_manager().\n");
    exit(1);
}
$ncImport = '';
foreach (['_import.php', '_import_match.php', 'importar.php', 'partials/importar.php', 'acoes/importar-enviar.php', 'acoes/importar-mapear.php', 'acoes/importar-processar.php', 'acoes/importar-resolver.php', 'acoes/importar-acao.php'] as $ncFile) {
    $ncImport .= file_get_contents($root . '/' . $ncFile);
}
foreach (['cnpja_lookup(', 'rd_sync_all(', 'rd_api_get(', 'rd_access_token(', 'rd_crm_access_token(', 'send_mail(', 'mail('] as $forbidden) {
    if (str_contains($ncImport, $forbidden)) {
        fwrite(STDERR, "A importação não pode chamar serviços externos ({$forbidden}); o CNPJá só roda na fila pós-confirmação (acoes/importar-cnpja.php).\n");
        exit(1);
    }
}
$ncRunSrc = file_get_contents($root . '/_import_run.php');
if (substr_count($ncRunSrc, 'cnpja_lookup(') !== 1 || !str_contains($ncRunSrc, 'function nc_import_cnpja_step')) {
    fwrite(STDERR, "cnpja_lookup() só pode ser chamado em nc_import_cnpja_step().\n");
    exit(1);
}
foreach (['LIMIT 1', ' LIKE '] as $forbidden) {
    if (str_contains(file_get_contents($root . '/_import_match.php'), $forbidden)) {
        fwrite(STDERR, "O vínculo com a empresa não pode usar {$forbidden} (só regras determinísticas e únicas).\n");
        exit(1);
    }
}
if (!is_file($root . '/tests/novocrm_import_test.php') || !is_file($root . '/tests/fixtures/orcamentos.xlsx')) {
    fwrite(STDERR, "Faltam tests/novocrm_import_test.php e as planilhas de exemplo em tests/fixtures.\n");
    exit(1);
}

// VPS (Coolify): extensões, bloqueio de pastas internas e instalação por variáveis de ambiente.
$composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
$caddy = (string) file_get_contents($root . '/Caddyfile');
if (!isset($composer['require']['ext-pdo_mysql']) || !str_contains($caddy, '/storage/*') || !str_contains($caddy, '*.sql')) {
    fwrite(STDERR, "Configuração do Railpack incompleta (composer.json / Caddyfile).\n");
    exit(1);
}
require $root . '/includes/config.php';
putenv('DB_HOST=db.invalid');
if (!app_env_mode() || app_config() !== [] || is_installed()) {
    fwrite(STDERR, "Modo ambiente sem todas as variáveis deve ficar não instalado e sem configuração.\n");
    exit(1);
}
putenv('DB_HOST');

echo "Smoke test OK\n";
