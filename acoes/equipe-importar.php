<?php
declare(strict_types=1);

/**
 * Importar equipe do modelo local (JSON): step=preview mostra o plano; step=apply grava. Somente admin.
 */
require_once __DIR__ . '/../_app.php';
require_once __DIR__ . '/../partials/comissao.php';
require_once __DIR__ . '/../partials/equipe_import.php';

$user = nc_boot();
nc_require_post();
nc_require_admin_action($user);
$pdo = db();
ensure_commission_policy_schema($pdo);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

$step = ($_POST['step'] ?? 'preview') === 'apply' ? 'apply' : 'preview';

try {
    $json = (string)($_POST['json'] ?? '');
    $file = $_FILES['arquivo'] ?? null;
    if (trim($json) === '' && is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        if ((int)$file['size'] > 2 * 1024 * 1024) {
            throw new RuntimeException('Arquivo grande demais (máx. 2 MB).');
        }
        $json = (string)file_get_contents((string)$file['tmp_name']);
    }
    $parsed = nc_team_import_parse($json);

    if ($step === 'preview') {
        nc_team_import_preview($pdo, $parsed, $json);
        exit;
    }

    $sel = is_array($_POST['sel'] ?? null) ? $_POST['sel'] : [];
    $r = nc_team_import_apply($pdo, $parsed, $sel, (int)$user['id']);
    $msg = 'Equipe importada: ' . $r['created'] . ' usuário(s) criado(s), ' . $r['updated'] . ' política(s) atualizada(s)'
        . ($r['occurrences'] ? ', ' . $r['occurrences'] . ' lançamento(s) de ocorrências' : '') . '.';
    if ($r['skipped_occurrences']) {
        $msg .= ' As ocorrências não foram gravadas: aplique a migração 012 e importe de novo.';
    }
    flash('success', $msg);
    nc_hx_redirect(nc_url('equipe.php?aba=politicas'));
} catch (Throwable $e) {
    http_response_code(422);
    echo '<div class="nc-alert nc-alert-danger" role="alert">' . e($e->getMessage()) . '</div>';
}
