<?php
declare(strict_types=1);

/** Apuração mensal: grava as ocorrências operacionais de uma pessoa no mês. Somente admin e gestor. */
require_once __DIR__ . '/../_app.php';
require_once __DIR__ . '/../partials/comissao.php';

$user = nc_boot();
nc_require_post();
if (!nc_is_manager($user)) {
    nc_fail('Ação não permitida.', 403);
}
$pdo = db();

try {
    if (!nc_table_exists($pdo, 'commission_occurrences')) {
        throw new RuntimeException('Aplique a migração 012 em Configurações › Migrações do banco.');
    }
    $userId = (int)($_POST['user_id'] ?? 0);
    $month = (string)($_POST['mes'] ?? '');
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
        throw new RuntimeException('Mês inválido.');
    }
    $raw = trim((string)($_POST['occurrences'] ?? ''));
    if ($raw !== '' && !ctype_digit($raw)) {
        throw new RuntimeException('Informe um número inteiro de ocorrências (0 ou mais).');
    }
    $count = $raw === '' ? 0 : (int)$raw;
    if ($count > 20) {
        throw new RuntimeException('Acima de 20 ocorrências a redução já passa de 100%. Confira o número.');
    }
    $notes = trim((string)($_POST['notes'] ?? ''));
    $notes = $notes === '' ? null : mb_substr($notes, 0, 500);

    $q = $pdo->prepare('SELECT name FROM users WHERE id=?');
    $q->execute([$userId]);
    $name = $q->fetchColumn();
    if ($name === false) {
        throw new RuntimeException('Pessoa não encontrada.');
    }

    if ($count === 0 && $notes === null) {
        $pdo->prepare('DELETE FROM commission_occurrences WHERE user_id=? AND reference_month=?')->execute([$userId, $month]);
    } else {
        $pdo->prepare(
            'INSERT INTO commission_occurrences (user_id,reference_month,occurrences,notes,updated_by) VALUES (?,?,?,?,?)
             ON DUPLICATE KEY UPDATE occurrences=VALUES(occurrences),notes=VALUES(notes),updated_by=VALUES(updated_by)'
        )->execute([$userId, $month, $count, $notes, (int)$user['id']]);
    }

    audit($pdo, (int)$user['id'], 'save_occurrences', 'user', $userId, ['mes' => $month, 'occurrences' => $count]);
    flash('success', $name . ': ' . $count . ' ocorrência(s) em ' . nc_month_label($month) . ' · redução de ' . nc_occurrence_reduction($count) . '% na bonificação.');
    header('HX-Refresh: true');
    exit;
} catch (Throwable $e) {
    nc_fail($e->getMessage(), 400);
}
