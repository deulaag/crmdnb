<?php
declare(strict_types=1);

/** Seções administrativas de Configurações (mesmos campos da antiga tela). */

function nc_cfg_form_open(string $extra = ''): string
{
    return '<form class="nc-form" method="post" action="' . e(nc_url('configuracoes.php')) . '"' . ($extra !== '' ? ' ' . $extra : '') . '>' . csrf_field();
}

function nc_cfg_input(string $id, string $label, string $name, string $value = '', string $type = 'text', string $attrs = ''): void
{
    echo '<div class="nc-field"><label for="' . e($id) . '">' . e($label) . '</label>'
        . '<input class="nc-input" id="' . e($id) . '" type="' . e($type) . '" name="' . e($name) . '" value="' . e($value) . '" ' . $attrs . '></div>';
}

/** Segredos nunca voltam para a tela: em branco mantém o que está salvo. */
function nc_cfg_secret(string $id, string $label, string $name, bool $saved, string $placeholder): void
{
    nc_cfg_input($id, $label, $name, '', 'password', 'autocomplete="new-password" placeholder="' . e($saved ? '•••••••• salvo (deixe em branco para manter)' : $placeholder) . '"');
}

function nc_cfg_branding(PDO $pdo): void
{
    $branding = branding_settings($pdo);
    $logos = [
        'portal' => ['Logo do portal', 'Usada no menu e na tela de login.'],
        'pdf' => ['Logo para PDF', 'Arquivo separado para relatórios e documentos.'],
    ]; ?>
    <section class="nc-card nc-section" id="marca">
        <h2 class="nc-card-title">Identidade visual</h2>
        <p class="nc-muted">PNG, JPG ou WEBP, até 5 MB. A proporção original é preservada e a imagem fica no servidor.</p>
        <?= nc_cfg_form_open('enctype="multipart/form-data"') ?>
            <input type="hidden" name="action" value="branding">
            <div class="nc-field-grid">
            <?php foreach ($logos as $kind => [$label, $help]):
                $url = branding_logo_url($pdo, $kind);
                $url = str_starts_with($url, '/') ? $url : '/' . $url; ?>
                <div class="nc-field">
                    <label for="logo-<?= e($kind) ?>"><?= e($label) ?></label>
                    <div class="nc-logo-preview<?= $kind === 'portal' ? ' is-dark' : '' ?>"><img src="<?= e($url) ?>" alt="Prévia: <?= e($label) ?>"></div>
                    <input class="nc-input" id="logo-<?= e($kind) ?>" type="file" name="<?= e($kind) ?>_logo" accept="image/png,image/jpeg,image/webp">
                    <small class="nc-help"><?= e($help) ?></small>
                    <?php if (!empty($branding[$kind . '_logo'])): ?>
                        <label class="nc-check"><input type="checkbox" name="remove_<?= e($kind) ?>_logo" value="1"> Voltar para a logo padrão</label>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
            <div class="nc-form-actions"><button class="nc-btn nc-btn-primary" type="submit">Salvar logos</button></div>
        </form>
    </section>
    <?php
}

function nc_cfg_integrations(PDO $pdo): void
{
    $providers = [
        'rd_crm' => ['RD Station CRM', 'OAuth para negociações, empresas, contatos e usuários.'],
        'rd_marketing' => ['RD Station Marketing', 'OAuth para importar a base de leads como Clientes.'],
        'openai' => ['ChatGPT / OpenAI', 'Assistência de IA acionada somente pelo backend.'],
        'resend' => ['Resend · E-mail', 'Pendências de orçamento, follow-ups e lembretes da Agenda.'],
        'cnpja' => ['CNPJá · Receita Federal', 'Consulta de CNPJ para preencher os dados cadastrais.'],
        'turnstile' => ['Cloudflare Turnstile', 'Proteção anti-bot do login, validada no servidor.'],
        'security' => ['Sessão e inatividade', 'Tempo de sessão, aviso prévio e renovação de acesso.'],
    ];

    foreach ($providers as $key => [$title, $desc]):
        $cfg = integration_get($pdo, $key);
        $extra = json_decode((string)($cfg['extra_json'] ?? '{}'), true) ?: [];
        $isRd = in_array($key, ['rd_crm', 'rd_marketing'], true);
        $active = $key === 'security' || !empty($cfg['is_active']); ?>
    <section class="nc-card nc-section" id="<?= e($key) ?>">
        <h2 class="nc-card-title"><?= e($title) ?> <?= nc_badge($active ? 'Ativa' : 'Inativa', $active ? 'success' : 'neutral') ?></h2>
        <p class="nc-muted"><?= e($desc) ?></p>
        <?= nc_cfg_form_open() ?>
            <input type="hidden" name="provider" value="<?= e($key) ?>">
            <?php if ($isRd):
                $callback = rd_callback_url($key);
                $connected = !empty($cfg['refresh_token']);
                $expires = (int)($extra['token_expires_at'] ?? 0);
                $lastSync = rd_last_sync($pdo, $key); ?>
                <div class="nc-field">
                    <label for="<?= e($key) ?>-cb">URL de Callback (cole no App da RD Station)</label>
                    <div class="nc-inline-fields">
                        <input class="nc-input nc-grow" id="<?= e($key) ?>-cb" type="text" readonly value="<?= e($callback) ?>">
                        <button class="nc-btn nc-btn-secondary" type="button" data-nc-copy="<?= e($callback) ?>">Copiar</button>
                    </div>
                </div>
                <?php nc_cfg_input($key . '-id', 'Client ID', 'client_id', (string)($cfg['client_id'] ?? ''), 'text', 'autocomplete="off"');
                nc_cfg_secret($key . '-secret', 'Client Secret', 'client_secret', !empty($cfg['client_secret']), 'informe o segredo');
                if ($key === 'rd_marketing') {
                    nc_cfg_input($key . '-seg', 'ID da segmentação (opcional)', 'segmentation_id', (string)($extra['segmentation_id'] ?? ''), 'text', 'placeholder="padrão: Todos os contatos da base de Leads"');
                } ?>
                <p class="nc-help">
                    <?php if ($connected): ?>
                        <strong>Conectado via OAuth.</strong><?= $expires ? ' Token renovado automaticamente · expira ' . e(date('d/m/Y H:i', $expires)) . '.' : '' ?>
                    <?php else: ?>
                        1) Cadastre a URL de Callback no App da RD Station · 2) salve Client ID e Secret · 3) clique em Conectar.
                    <?php endif; ?>
                    <?= $key === 'rd_marketing' ? ' Importa os leads como Clientes (a RD Marketing não tem cadastro de empresas).' : '' ?>
                    <?php if ($lastSync):
                        $summary = json_decode((string)($lastSync['summary'] ?? ''), true); ?>
                        <br>Última sincronização: <?= e(date('d/m/Y H:i', (int)strtotime((string)$lastSync['started_at']))) ?> · <?= e((string)$lastSync['status']) ?><?= is_array($summary) ? ' · ' . e(rd_crm_sync_summary_text($summary)) : '' ?>
                    <?php endif; ?>
                </p>
            <?php elseif ($key === 'openai'):
                nc_cfg_secret('openai-key', 'API Key', 'access_token', !empty($cfg['access_token']), 'API Key');
                nc_cfg_input('openai-model', 'Modelo', 'model', (string)($extra['model'] ?? ''), 'text', 'placeholder="gpt-5.6-sol"'); ?>
            <?php elseif ($key === 'resend'):
                nc_cfg_secret('resend-key', 'API Key do Resend', 'access_token', !empty($cfg['access_token']), 're_...');
                nc_cfg_input('resend-from', 'E-mail remetente verificado', 'client_id', (string)($cfg['client_id'] ?? ''), 'email', 'placeholder="crm@seudominio.com.br"');
                nc_cfg_input('resend-name', 'Nome do remetente', 'from_name', (string)($extra['from_name'] ?? 'DNB CRM')); ?>
            <?php elseif ($key === 'cnpja'):
                nc_cfg_secret('cnpja-key', 'Chave de API CNPJá', 'access_token', !empty($cfg['access_token']), 'cole a chave de API');
                $strategy = strtoupper((string)($extra['strategy'] ?? 'ONLINE')); ?>
                <div class="nc-field">
                    <label for="cnpja-strategy">Estratégia da consulta</label>
                    <select class="nc-input" id="cnpja-strategy" name="strategy">
                        <?php foreach (['ONLINE' => 'ONLINE · consultar a fonte agora', 'CACHE_IF_FRESH' => 'CACHE_IF_FRESH · usar cache recente', 'CACHE_IF_ERROR' => 'CACHE_IF_ERROR · cache como contingência', 'CACHE' => 'CACHE · somente cache'] as $value => $label): ?>
                            <option value="<?= e($value) ?>"<?= $strategy === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="nc-field-grid">
                    <?php nc_cfg_input('cnpja-age', 'Máx. idade do cache (dias)', 'max_age', (string)($extra['max_age'] ?? 1), 'number', 'min="1" max="3650"');
                    nc_cfg_input('cnpja-stale', 'Máx. cache de contingência (dias)', 'max_stale', (string)($extra['max_stale'] ?? 30), 'number', 'min="1" max="3650"'); ?>
                </div>
            <?php elseif ($key === 'turnstile'):
                nc_cfg_input('turnstile-site', 'TURNSTILE_SITE_KEY', 'client_id', (string)($cfg['client_id'] ?? ''), 'text', 'autocomplete="off" placeholder="chave pública do widget"');
                nc_cfg_secret('turnstile-secret', 'TURNSTILE_SECRET_KEY', 'client_secret', !empty($cfg['client_secret']), 'chave privada do servidor'); ?>
            <?php else: ?>
                <div class="nc-field-grid">
                    <?php nc_cfg_input('sec-timeout', 'Inatividade até sair (minutos)', 'inactivity_timeout_minutes', (string)max(5, (int)round(((int)($extra['inactivity_timeout_ms'] ?? 1800000)) / 60000)), 'number', 'min="5" max="720"');
                    nc_cfg_input('sec-warning', 'Aviso antes de sair (segundos)', 'warning_before_timeout_seconds', (string)max(15, (int)round(((int)($extra['warning_before_timeout_ms'] ?? 60000)) / 1000)), 'number', 'min="15" max="600"'); ?>
                </div>
            <?php endif; ?>

            <?php if ($key !== 'security'): ?>
                <label class="nc-check"><input type="checkbox" name="is_active" value="1"<?= !empty($cfg['is_active']) ? ' checked' : '' ?>> <?= $key === 'turnstile' ? 'Turnstile ligado' : 'Integração ativa' ?></label>
            <?php endif; ?>
            <div class="nc-form-actions">
                <?php if ($isRd && !empty($cfg['client_id']) && !empty($cfg['client_secret'])): ?>
                    <a class="nc-btn nc-btn-secondary" href="/<?= e(rd_provider_meta($key)['callback']) ?>?action=connect"><?= !empty($cfg['refresh_token']) ? 'Reconectar com RD Station' : 'Conectar com RD Station' ?></a>
                <?php endif; ?>
                <button class="nc-btn nc-btn-primary" type="submit">Salvar configuração</button>
            </div>
        </form>
        <?php if ($isRd && !empty($cfg['refresh_token'])): ?>
            <?= nc_cfg_form_open('data-nc-busy="Sincronizando com a RD Station."') ?>
                <input type="hidden" name="action" value="rd_sync">
                <input type="hidden" name="provider" value="<?= e($key) ?>">
                <button class="nc-btn nc-btn-secondary" type="submit"><?= $key === 'rd_crm' ? 'Sincronizar agora · Empresas e Clientes' : 'Sincronizar agora · Clientes (leads)' ?></button>
            </form>
        <?php endif; ?>
    </section>
    <?php endforeach;
}

function nc_cfg_automation(PDO $pdo): void
{
    $openai = integration_get($pdo, 'openai');
    $resend = resend_settings($pdo);
    $openaiReady = !empty($openai['is_active']) && secret_decrypt($openai['access_token'] ?? '') !== '';
    $resendReady = $resend['active'] && $resend['api_key'] !== '' && filter_var($resend['from_email'], FILTER_VALIDATE_EMAIL);
    $templates = commercial_automation_settings($pdo)['templates']; ?>
    <section class="nc-card nc-section" id="lembretes-orcamento">
        <h2 class="nc-card-title">Lembretes de orçamento originado de visita</h2>
        <p class="nc-muted">Após 24 horas sem concluir o orçamento, o agente gera um e-mail para o vendedor e o suporte, no máximo uma vez por dia.</p>
        <p><?= nc_badge('ChatGPT / OpenAI ' . ($openaiReady ? 'ativo' : 'pendente'), $openaiReady ? 'success' : 'warning') ?>
           <?= nc_badge('Resend ' . ($resendReady ? 'ativo' : 'pendente'), $resendReady ? 'success' : 'warning') ?></p>
        <p class="nc-help">Agende uma vez por dia (Coolify): <code>php /app/opportunity_reminders.php</code>. Alternativa por HTTP:
            <code>opportunity_reminders.php?token=<?= e(opportunity_reminder_token()) ?></code>. O mesmo agendamento cuida dos lembretes, dos avisos pós-visita e da sincronização RD.</p>
        <?= nc_cfg_form_open('data-nc-busy="Enviando lembretes."') ?>
            <input type="hidden" name="action" value="run_quote_reminders">
            <button class="nc-btn nc-btn-secondary" type="submit"<?= $openaiReady && $resendReady ? '' : ' disabled' ?>>Executar lembretes agora</button>
        </form>
    </section>

    <section class="nc-card nc-section" id="automacao-pos-visita">
        <h2 class="nc-card-title">Automação pós-visita: follow-up em 3 dias e retorno em 60 dias</h2>
        <p class="nc-muted">Variáveis: <code>{nome}</code> <code>{cliente}</code> <code>{data}</code> <code>{visita_data}</code> <code>{contato}</code> <code>{os}</code> <code>{oportunidade}</code> <code>{equipamentos}</code> <code>{objetivo}</code>.</p>
        <?= nc_cfg_form_open() ?>
            <input type="hidden" name="action" value="save_commercial_templates">
            <?php foreach ($templates as $key => $t): ?>
                <details class="nc-details nc-details-neutral">
                    <summary><?= e((string)($t['label'] ?? $key)) ?></summary>
                    <?php nc_cfg_input('tpl-' . $key, 'Assunto', 'templates[' . $key . '][subject]', (string)$t['subject'], 'text', 'maxlength="190" required'); ?>
                    <div class="nc-field">
                        <label for="tplb-<?= e((string)$key) ?>">Mensagem</label>
                        <textarea class="nc-input" id="tplb-<?= e((string)$key) ?>" name="templates[<?= e((string)$key) ?>][body]" rows="7" maxlength="5000" required><?= e((string)$t['body']) ?></textarea>
                    </div>
                </details>
            <?php endforeach; ?>
            <div class="nc-form-actions"><button class="nc-btn nc-btn-primary" type="submit">Salvar os modelos</button></div>
        </form>
        <?= nc_cfg_form_open('data-nc-busy="Enviando avisos."') ?>
            <input type="hidden" name="action" value="run_commercial_reminders">
            <button class="nc-btn nc-btn-secondary" type="submit"<?= $resendReady ? '' : ' disabled' ?>>Executar avisos pós-visita agora</button>
        </form>
    </section>
    <?php
}

/** Política por pessoa (inclusive inativos) e estrutura de linhas de produto. */
function nc_cfg_policies_and_lines(PDO $pdo): void
{
    $definitions = commission_policy_definitions();
    $people = $pdo->query('SELECT id,name,email,role,active FROM users ORDER BY active DESC,name')->fetchAll();
    $lines = $pdo->query('SELECT pl.*,f.label funnel_label FROM product_lines pl JOIN funnels f ON f.funnel_key=pl.funnel_key ORDER BY pl.sort_order')->fetchAll(); ?>
    <section class="nc-card nc-section" id="politicas-pessoa">
        <h2 class="nc-card-title">Políticas de comissão por pessoa</h2>
        <p class="nc-muted">Alterar parâmetros afeta os cálculos do mês corrente e seguintes. A visão completa, com a apuração mensal e a importação da equipe do modelo local, fica em <a href="<?= e(nc_url('equipe.php?aba=politicas')) ?>">Equipe &amp; Comissões › Políticas por pessoa</a>.</p>
        <div class="nc-table-wrap nc-flat">
            <table class="nc-table">
                <thead><tr><th>Pessoa</th><th>Função</th><th>Política</th><th>Operação</th><th class="is-actions">Ações</th></tr></thead>
                <tbody>
                <?php foreach ($people as $p):
                    $policy = user_commission_policy($pdo, (int)$p['id']); ?>
                    <tr>
                        <td><strong><?= e((string)$p['name']) ?></strong><br><small class="nc-muted"><?= e((string)$p['email']) ?></small></td>
                        <td><?= e((string)$policy['operation_role']) ?></td>
                        <td><?= e((string)($definitions[$policy['policy_key']]['label'] ?? 'Sem política')) ?></td>
                        <td><?= nc_badge($policy['active_operation'] ? 'Ativo' : 'Fora', $policy['active_operation'] ? 'success' : 'neutral') ?></td>
                        <td class="is-actions"><button class="nc-btn nc-btn-secondary" type="button" hx-get="<?= e(nc_url('acoes/representante-form.php?id=' . (int)$p['id'])) ?>" hx-target="#nc-drawer-body" hx-swap="innerHTML">Editar política</button></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="nc-card nc-section" id="linhas">
        <h2 class="nc-card-title">Linhas de produto e funil automático</h2>
        <div class="nc-table-wrap nc-flat">
            <table class="nc-table">
                <thead><tr><th>Linha</th><th>Funil</th><th>Tipo</th><th>Agenciamento</th></tr></thead>
                <tbody>
                <?php foreach ($lines as $l): ?>
                    <tr><td><strong><?= e((string)$l['name']) ?></strong></td><td><?= e((string)$l['funnel_label']) ?></td><td><?= e((string)$l['item_type']) ?></td><td><?= (int)$l['is_agency'] ? 'Sim' : 'Não' ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php
}
