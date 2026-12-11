<?php
declare(strict_types=1);

/**
 * Ações de Configurações (somente admin): integrações, logos, modelos de e-mail,
 * lembretes manuais e política de comissão. Regras trazidas da antiga tela de Configurações.
 */
function nc_config_handle(PDO $pdo, array $user): never
{
    $allowedProviders = ['rd_crm','rd_marketing','openai','resend','cnpja','turnstile','security'];

    try {
        $action = (string)($_POST['action'] ?? 'integration');

        if ($action === 'rd_sync') {
            $syncProvider = (string)($_POST['provider'] ?? '');
            if (!in_array($syncProvider, ['rd_crm','rd_marketing'], true)) {
                throw new RuntimeException('Integração inválida.');
            }
            $stats = rd_sync($pdo, $syncProvider, (int)$user['id']);
            audit($pdo, (int)$user['id'], 'sync', 'integration', null, ['provider' => $syncProvider]);
            flash($stats['status'] === 'success' ? 'success' : 'warning', rd_provider_meta($syncProvider)['label'] . ' sincronizada. ' . rd_crm_sync_summary_text($stats));
            redirect('configuracoes.php#' . $syncProvider);
        }

        if ($action === 'save_commercial_templates') {
            $defaults = commercial_automation_defaults();
            $posted = $_POST['templates'] ?? [];
            if (!is_array($posted)) {
                throw new RuntimeException('Modelos de e-mail inválidos.');
            }

            $templates = [];
            foreach ($defaults['templates'] as $key => $defaultTemplate) {
                $subject = trim((string)($posted[$key]['subject'] ?? $defaultTemplate['subject']));
                $body = trim((string)($posted[$key]['body'] ?? $defaultTemplate['body']));

                if ($subject === '' || $body === '') {
                    throw new RuntimeException('Assunto e mensagem não podem ficar vazios.');
                }
                if (mb_strlen($subject) > 190 || mb_strlen($body) > 5000) {
                    throw new RuntimeException('Um dos modelos ultrapassa o tamanho permitido.');
                }

                $templates[$key] = [
                    'subject' => $subject,
                    'body' => $body,
                ];
            }

            integration_upsert($pdo, 'commercial_automation', [
                'is_active' => true,
                'extra' => [
                    'followup_days' => 3,
                    'return_days' => 60,
                    'templates' => $templates,
                ],
            ], (int)$user['id']);

            audit($pdo, (int)$user['id'], 'configure', 'commercial_automation', null, [
                'followup_days' => 3,
                'return_days' => 60,
            ]);
            flash('success', 'Modelos automáticos de follow-up e cronograma atualizados.');
            redirect('configuracoes.php#automacao-pos-visita');
        }

        if ($action === 'run_commercial_reminders') {
            $result = process_commercial_agenda_reminders($pdo);
            $message = (int)$result['sent'] . ' aviso(s) de follow-up/cronograma enviado(s)';
            if (!empty($result['skipped'])) $message .= ' · ' . (int)$result['skipped'] . ' ignorado(s)';
            if (!empty($result['errors'])) $message .= ' · ' . implode(' | ', array_slice($result['errors'], 0, 3));
            flash(!empty($result['errors']) && !(int)$result['sent'] ? 'warning' : 'success', $message . '.');
            redirect('configuracoes.php#automacao-pos-visita');
        }

        if ($action === 'run_quote_reminders') {
            $result = process_quote_reminders($pdo);
            $message = (int)$result['sent'] . ' lembrete(s) enviado(s)';
            if (!empty($result['skipped'])) $message .= ' · ' . (int)$result['skipped'] . ' ignorado(s)';
            if (!empty($result['errors'])) $message .= ' · ' . implode(' | ', array_slice($result['errors'], 0, 3));
            flash(!empty($result['errors']) && !(int)$result['sent'] ? 'warning' : 'success', $message . '.');
            redirect('configuracoes.php#lembretes-orcamento');
        }

        if ($action === 'commission_policy') {
            $targetUserId = (int)($_POST['user_id'] ?? 0);
            $q = $pdo->prepare('SELECT id FROM users WHERE id=? LIMIT 1');
            $q->execute([$targetUserId]);
            if (!$q->fetchColumn()) {
                throw new RuntimeException('Usuário não encontrado.');
            }

            $params = $_POST['params'] ?? [];
            if (!is_array($params)) {
                $params = [];
            }

            save_user_commission_policy($pdo, $targetUserId, [
                'operation_role' => (string)($_POST['operation_role'] ?? 'vendedor'),
                'policy_key' => (string)($_POST['policy_key'] ?? 'sem_politica'),
                'params' => $params,
                'linked_user_id' => (string)($_POST['linked_user_id'] ?? ''),
                'linked_user_id2' => (string)($_POST['linked_user_id2'] ?? ''),
                'mentor_user_id' => (string)($_POST['mentor_user_id'] ?? ''),
                'hired_month' => (string)($_POST['hired_month'] ?? ''),
                'active_operation' => isset($_POST['active_operation']),
            ], (int)$user['id']);

            audit($pdo, (int)$user['id'], 'save_policy', 'user', $targetUserId, [
                'policy_key' => (string)($_POST['policy_key'] ?? 'sem_politica'),
            ]);
            flash('success', 'Política da pessoa atualizada.');
            redirect('configuracoes.php#politicas-pessoa');
        }

        if ($action === 'branding') {
            $branding = branding_settings($pdo);
            $changed = false;

            if (isset($_POST['remove_portal_logo'])) {
                branding_remove_logo($pdo, 'portal');
                unset($branding['portal_logo'], $branding['portal_meta']);
                $changed = true;
            }

            if (isset($_POST['remove_pdf_logo'])) {
                branding_remove_logo($pdo, 'pdf');
                unset($branding['pdf_logo'], $branding['pdf_meta']);
                $changed = true;
            }

            foreach (['portal' => 'portal_logo', 'pdf' => 'pdf_logo'] as $kind => $field) {
                $file = $_FILES[$field] ?? null;
                if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    continue;
                }

                $saved = branding_save_logo_upload($file, $kind);
                $branding[$kind . '_logo'] = $saved['relative_path'];
                $branding[$kind . '_meta'] = [
                    'mime' => $saved['mime'],
                    'width' => $saved['width'],
                    'height' => $saved['height'],
                    'size' => $saved['size'],
                    'updated_at' => date(DATE_ATOM),
                ];
                $changed = true;
            }

            if (!$changed) {
                throw new RuntimeException('Selecione uma logo para o portal ou para o PDF.');
            }

            integration_upsert($pdo, 'branding', [
                'is_active' => true,
                'extra' => $branding,
            ], (int)$user['id']);

            audit($pdo, (int)$user['id'], 'configure', 'branding', null, [
                'portal_logo' => !empty($branding['portal_logo']),
                'pdf_logo' => !empty($branding['pdf_logo']),
            ]);

            flash('success', 'Identidade visual atualizada. A proporção original da imagem será preservada.');
            redirect('configuracoes.php');
        }

        $provider = (string)($_POST['provider'] ?? '');
        if (!in_array($provider, $allowedProviders, true)) {
            throw new RuntimeException('Integração inválida.');
        }

        $current = integration_get($pdo, $provider);
        $secret = trim((string)($_POST['client_secret'] ?? ''));
        $access = trim((string)($_POST['access_token'] ?? ''));
        $refresh = trim((string)($_POST['refresh_token'] ?? ''));

        $extra = [];

        if (in_array($provider, ['rd_crm','rd_marketing'], true)) {
            $extra = json_decode((string)($current['extra_json'] ?? '{}'), true) ?: [];
            $newClientId = trim((string)($_POST['client_id'] ?? ''));
            if ($newClientId !== '' && $newClientId !== trim((string)($current['client_id'] ?? ''))) {
                // Outro App: os tokens antigos deixam de valer e é preciso conectar de novo.
                $current['access_token'] = '';
                $current['refresh_token'] = '';
                unset($extra['token_expires_at'], $extra['connected_at']);
            }
        }

        if ($provider === 'rd_marketing') {
            $extra['segmentation_id'] = trim((string)($_POST['segmentation_id'] ?? ''));
        }

        if ($provider === 'openai') {
            $extra['model'] = trim((string)($_POST['model'] ?? ''));
        }

        if ($provider === 'resend') {
            $extra['from_name'] = trim((string)($_POST['from_name'] ?? 'DNB CRM'));
        }

        if ($provider === 'cnpja') {
            $strategy = strtoupper(trim((string)($_POST['strategy'] ?? 'ONLINE')));
            if (!in_array($strategy, ['ONLINE','CACHE_IF_FRESH','CACHE_IF_ERROR','CACHE'], true)) {
                $strategy = 'ONLINE';
            }

            $extra = [
                'strategy' => $strategy,
                'max_age' => max(1, min(3650, (int)($_POST['max_age'] ?? 1))),
                'max_stale' => max(1, min(3650, (int)($_POST['max_stale'] ?? 30))),
            ];
        }

        if ($provider === 'security') {
            $timeoutMinutes = max(5, min(720, (int)($_POST['inactivity_timeout_minutes'] ?? 30)));
            $warningSeconds = max(15, min(600, (int)($_POST['warning_before_timeout_seconds'] ?? 60)));

            if (($warningSeconds * 1000) >= ($timeoutMinutes * 60000)) {
                throw new RuntimeException('O aviso de inatividade precisa acontecer antes do encerramento da sessão.');
            }

            $extra = [
                'inactivity_timeout_ms' => $timeoutMinutes * 60000,
                'warning_before_timeout_ms' => $warningSeconds * 1000,
            ];
        }

        $isActive = $provider === 'security' ? true : isset($_POST['is_active']);

        $data = [
            'client_id' => trim((string)($_POST['client_id'] ?? '')) ?: ($current['client_id'] ?? null),
            'client_secret' => $secret !== '' ? $secret : secret_decrypt($current['client_secret'] ?? ''),
            'access_token' => $access !== '' ? $access : secret_decrypt($current['access_token'] ?? ''),
            'refresh_token' => $refresh !== '' ? $refresh : secret_decrypt($current['refresh_token'] ?? ''),
            'is_active' => $isActive,
            'extra' => $extra,
        ];

        if ($provider === 'turnstile' && $isActive) {
            if (trim((string)$data['client_id']) === '' || trim((string)$data['client_secret']) === '') {
                throw new RuntimeException('Para ativar o Turnstile, informe TURNSTILE_SITE_KEY e TURNSTILE_SECRET_KEY.');
            }
        }

        integration_upsert($pdo, $provider, $data, (int)$user['id']);
        audit($pdo, (int)$user['id'], 'configure', 'integration', null, ['provider' => $provider]);
        flash('success', 'Configuração salva com credenciais protegidas.');
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }

    redirect('configuracoes.php');
}
