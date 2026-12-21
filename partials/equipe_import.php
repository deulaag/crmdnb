<?php
declare(strict_types=1);

/**
 * Importar a equipe do modelo local (DNB_CRM_Teste_Local.html): pessoas, políticas de comissão,
 * vínculos e ocorrências da apuração mensal.
 *
 * Entrada (JSON), qualquer um destes formatos:
 *  - {"config": {"vendedores": [...]}, "apuracao": {"2026-07": {"v5": {"ocorrencias": "1"}}}}
 *  - {"vendedores": [...]}            (valor de localStorage "dnb:dnb-crm-config")
 *  - [ {...}, {...} ]                 (só a lista de pessoas)
 *
 * Casamento com o CRM: e-mail; sem e-mail, nome exato e único. Nunca por semelhança.
 * Quem não tem e-mail no modelo recebe um endereço provisório em @sem-email.invalid (sem acesso real).
 * Usuário novo nasce com senha aleatória que ninguém conhece: o admin define a senha em Usuários.
 */

const NC_IMPORT_PLACEHOLDER_DOMAIN = 'sem-email.invalid';

/** Lê o JSON e devolve ['people' => [...], 'apuracao' => [...]] já normalizados. */
function nc_team_import_parse(string $json): array
{
    $json = trim(preg_replace('/^\xEF\xBB\xBF/', '', $json) ?? '');
    if ($json === '') {
        throw new RuntimeException('Cole o JSON ou envie o arquivo exportado do modelo local.');
    }
    $data = json_decode($json, true);
    if (!is_array($data)) {
        throw new RuntimeException('JSON inválido: ' . json_last_error_msg() . '.');
    }

    $apuracao = [];
    if (array_is_list($data)) {
        $list = $data;
    } else {
        $config = isset($data['config']) && is_array($data['config']) ? $data['config'] : $data;
        $list = $config['vendedores'] ?? null;
        $apuracao = is_array($data['apuracao'] ?? null) ? $data['apuracao'] : [];
    }
    if (!is_array($list) || !$list) {
        throw new RuntimeException('Nenhuma pessoa encontrada: o JSON precisa ter a lista "vendedores".');
    }

    $definitions = commission_policy_definitions();
    $people = [];
    foreach ($list as $i => $v) {
        if (!is_array($v)) {
            continue;
        }
        $name = trim((string)($v['nome'] ?? ''));
        if ($name === '') {
            continue;
        }
        $localId = trim((string)($v['id'] ?? '')) ?: 'linha' . ($i + 1);
        $policyKey = (string)($v['politica'] ?? 'sem_politica');
        $warnings = [];
        if (!isset($definitions[$policyKey])) {
            $warnings[] = 'Política "' . $policyKey . '" desconhecida: importada como "Sem política".';
            $policyKey = 'sem_politica';
        }
        $params = [];
        foreach ((array)($v['pol'] ?? []) as $k => $val) {
            if (array_key_exists((string)$k, $definitions[$policyKey]['defaults']) && $val !== '' && $val !== null && is_numeric($val)) {
                $params[(string)$k] = (float)$val;
            }
        }
        $email = strtolower(trim((string)($v['email'] ?? '')));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $warnings[] = 'E-mail "' . $email . '" inválido: ignorado.';
            $email = '';
        }
        $hired = (string)($v['dataContratacao'] ?? '');
        $people[$localId] = [
            'local_id' => $localId,
            'name' => mb_substr($name, 0, 150),
            'email' => $email,
            'phone' => trim((string)($v['fone'] ?? '')),
            'operation_role' => ($v['funcao'] ?? '') === 'suporte' ? 'suporte' : 'vendedor',
            'policy_key' => $policyKey,
            'params' => $params,
            'active_operation' => empty($v['oculto']),
            'linked' => (string)($v['vinculoId'] ?? ''),
            'linked2' => (string)($v['vinculoId2'] ?? ''),
            'mentor' => (string)($v['orientadorId'] ?? ''),
            'hired_month' => preg_match('/^\d{4}-\d{2}$/', $hired) ? $hired : '',
            'warnings' => $warnings,
        ];
    }
    if (!$people) {
        throw new RuntimeException('Nenhuma pessoa com nome na lista.');
    }

    // Apuração: { "AAAA-MM": { idLocal: { ocorrencias: n } } } → só números inteiros >= 0.
    $occ = [];
    foreach ($apuracao as $month => $byPerson) {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)$month) || !is_array($byPerson)) {
            continue;
        }
        foreach ($byPerson as $localId => $row) {
            $n = is_array($row) ? ($row['ocorrencias'] ?? '') : '';
            if ($n === '' || $n === null || !is_numeric($n) || (int)$n < 0 || !isset($people[(string)$localId])) {
                continue;
            }
            $occ[(string)$month][(string)$localId] = min(20, (int)$n);
        }
    }

    return ['people' => $people, 'apuracao' => $occ];
}

/** Endereço provisório para quem não tem e-mail no modelo (domínio reservado, nunca entrega). */
function nc_team_import_placeholder_email(string $name): string
{
    $ascii = strtr(mb_strtolower($name), [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'ê' => 'e', 'è' => 'e', 'ë' => 'e',
        'í' => 'i', 'î' => 'i', 'ì' => 'i', 'ï' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ò' => 'o', 'ö' => 'o',
        'ú' => 'u', 'û' => 'u', 'ù' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
    ]);
    $slug = trim((string)preg_replace('/[^a-z0-9]+/', '.', $ascii), '.');
    return ($slug !== '' ? $slug : 'pessoa') . '@' . NC_IMPORT_PLACEHOLDER_DOMAIN;
}

/**
 * Plano: para cada pessoa, se cria ou atualiza e com qual usuário do CRM casou.
 * @return array<string,array<string,mixed>> por id local
 */
function nc_team_import_plan(PDO $pdo, array $parsed): array
{
    $users = $pdo->query('SELECT id,name,email,role,active FROM users')->fetchAll();
    $byEmail = [];
    $byName = [];
    foreach ($users as $u) {
        $byEmail[strtolower((string)$u['email'])] = $u;
        $byName[mb_strtolower(trim((string)$u['name']))][] = $u;
    }
    $definitions = commission_policy_definitions();

    $plan = [];
    foreach ($parsed['people'] as $localId => $p) {
        $email = $p['email'] !== '' ? $p['email'] : nc_team_import_placeholder_email($p['name']);
        $match = $byEmail[$email] ?? null;
        $how = $match ? 'e-mail' : '';
        if (!$match) {
            $same = $byName[mb_strtolower($p['name'])] ?? [];
            if (count($same) === 1) {
                $match = $same[0];
                $how = 'nome';
            } elseif (count($same) > 1) {
                $p['warnings'][] = 'Há ' . count($same) . ' usuários com este nome: será criado um novo. Confira em Usuários.';
            }
        }
        if ($p['email'] === '') {
            $p['warnings'][] = $match
                ? 'Sem e-mail no modelo: casado pelo ' . $how . '.'
                : 'Sem e-mail no modelo: entra como ' . $email . ', sem acesso. Troque pelo e-mail real em Usuários.';
        }
        $current = $match ? user_commission_policy($pdo, (int)$match['id']) : null;
        $plan[$localId] = $p + [
            'final_email' => $email,
            'user_id' => $match ? (int)$match['id'] : null,
            'user_name' => $match ? (string)$match['name'] : null,
            'matched_by' => $how,
            'current_policy' => $current ? (string)($definitions[$current['policy_key']]['label'] ?? '') : null,
            'new_policy' => (string)$definitions[$p['policy_key']]['label'],
        ];
    }

    // Vínculos que apontam para alguém fora da lista
    foreach ($plan as $localId => $p) {
        foreach (['linked' => 'Suporte vinculado a', 'linked2' => 'Vínculo adicional', 'mentor' => 'Orientado por'] as $k => $label) {
            if ($p[$k] !== '' && !isset($plan[$p[$k]])) {
                $plan[$localId]['warnings'][] = $label . ' "' . $p[$k] . '" não está na lista: vínculo ignorado.';
                $plan[$localId][$k] = '';
            }
        }
    }
    return $plan;
}

/**
 * Aplica o plano às pessoas marcadas. Tudo numa transação.
 * @return array{created:int,updated:int,occurrences:int,skipped_occurrences:bool}
 */
function nc_team_import_apply(PDO $pdo, array $parsed, array $selected, int $actorId): array
{
    ensure_commission_policy_schema($pdo); // DDL fora da transação (commit implícito no MySQL)
    $plan = nc_team_import_plan($pdo, $parsed);
    $selected = array_values(array_intersect(array_map('strval', $selected), array_keys($plan)));
    if (!$selected) {
        throw new RuntimeException('Marque pelo menos uma pessoa para importar.');
    }
    $hasOcc = nc_table_exists($pdo, 'commission_occurrences');

    $created = 0;
    $updated = 0;
    $occCount = 0;
    $pdo->beginTransaction();
    try {
        // 1) usuários: cria quem não existe (perfil pela função; fora da operação nasce inativo)
        $ids = [];
        foreach ($plan as $localId => $p) {
            if ($p['user_id'] !== null) {
                $ids[$localId] = (int)$p['user_id'];
            }
        }
        foreach ($selected as $localId) {
            $p = $plan[$localId];
            if ($p['user_id'] !== null) {
                continue;
            }
            $role = $p['operation_role'] === 'suporte' ? 'suporte' : 'comercial';
            $pdo->prepare('INSERT INTO users(name,email,password_hash,role,active) VALUES(?,?,?,?,?)')
                ->execute([$p['name'], $p['final_email'], password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), $role, $p['active_operation'] ? 1 : 0]);
            $ids[$localId] = (int)$pdo->lastInsertId();
            audit($pdo, $actorId, 'create', 'user', $ids[$localId], ['role' => $role, 'origem' => 'modelo_local']);
            $created++;
        }

        // 2) políticas e vínculos (os vínculos usam os ids já resolvidos)
        foreach ($selected as $localId) {
            $p = $plan[$localId];
            save_user_commission_policy($pdo, $ids[$localId], [
                'operation_role' => $p['operation_role'],
                'policy_key' => $p['policy_key'],
                'params' => $p['params'],
                'linked_user_id' => $p['linked'] !== '' ? ($ids[$p['linked']] ?? null) : null,
                'linked_user_id2' => $p['linked2'] !== '' ? ($ids[$p['linked2']] ?? null) : null,
                'mentor_user_id' => $p['mentor'] !== '' ? ($ids[$p['mentor']] ?? null) : null,
                'hired_month' => $p['hired_month'],
                'active_operation' => $p['active_operation'],
            ], $actorId);
            audit($pdo, $actorId, 'save_policy', 'user', $ids[$localId], ['policy_key' => $p['policy_key'], 'origem' => 'modelo_local']);
            if ($p['user_id'] !== null) {
                $updated++;
            }
        }

        // 3) ocorrências da apuração mensal
        if ($hasOcc) {
            $q = $pdo->prepare(
                'INSERT INTO commission_occurrences (user_id,reference_month,occurrences,updated_by) VALUES (?,?,?,?)
                 ON DUPLICATE KEY UPDATE occurrences=VALUES(occurrences),updated_by=VALUES(updated_by)'
            );
            foreach ($parsed['apuracao'] as $month => $byPerson) {
                foreach ($byPerson as $localId => $n) {
                    if (in_array((string)$localId, $selected, true) && isset($ids[$localId])) {
                        $q->execute([$ids[$localId], $month, $n, $actorId]);
                        $occCount++;
                    }
                }
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'created' => $created,
        'updated' => $updated,
        'occurrences' => $occCount,
        'skipped_occurrences' => !$hasOcc && $parsed['apuracao'] !== [],
    ];
}

/** Prévia com caixas de seleção; o botão reenvia o mesmo JSON para aplicar. */
function nc_team_import_preview(PDO $pdo, array $parsed, string $json): void
{
    $plan = nc_team_import_plan($pdo, $parsed);
    $names = array_map(static fn($p) => $p['name'], $plan);
    $occTotal = array_sum(array_map('count', $parsed['apuracao']));
    ?>
    <form class="nc-form" method="post" hx-post="<?= e(nc_url('acoes/equipe-importar.php')) ?>" hx-target="#eq-import-result"
          hx-swap="innerHTML" hx-disabled-elt="find button[type=submit]"
          data-nc-confirm="Aplicar a importação às pessoas marcadas? Usuários novos são criados e as políticas de quem já existe são substituídas."
          data-nc-confirm-title="Importar equipe" data-nc-confirm-ok="Importar">
        <?= csrf_field() ?>
        <input type="hidden" name="step" value="apply">
        <textarea name="json" hidden><?= e($json) ?></textarea>
        <div class="nc-table-wrap nc-flat">
            <table class="nc-table">
                <thead><tr><th>Importar</th><th>Pessoa</th><th>No CRM</th><th>Política</th><th>Operação</th><th>Vínculos</th><th>Avisos</th></tr></thead>
                <tbody>
                <?php foreach ($plan as $localId => $p):
                    $links = [];
                    if ($p['linked'] !== '') { $links[] = 'Suporte de ' . ($names[$p['linked']] ?? '?'); }
                    if ($p['linked2'] !== '') { $links[] = 'e de ' . ($names[$p['linked2']] ?? '?'); }
                    if ($p['mentor'] !== '') { $links[] = 'Orientado por ' . ($names[$p['mentor']] ?? '?'); }
                    if ($p['hired_month'] !== '') { $links[] = 'Contratação ' . nc_month_label($p['hired_month']); } ?>
                    <tr>
                        <td><label class="nc-check"><input type="checkbox" name="sel[]" value="<?= e((string)$localId) ?>" checked><span class="nc-sr-only">Importar <?= e($p['name']) ?></span></label></td>
                        <td><strong><?= e($p['name']) ?></strong><br><small class="nc-muted"><?= e($p['final_email']) ?></small></td>
                        <td><?= $p['user_id'] !== null
                                ? nc_badge('Já existe', 'info') . '<br><small class="nc-muted">' . e((string)$p['user_name']) . ' · atual: ' . e((string)$p['current_policy']) . '</small>'
                                : nc_badge('Criar', 'success') . '<br><small class="nc-muted">perfil ' . e($p['operation_role'] === 'suporte' ? 'Suporte' : 'Comercial') . '</small>' ?></td>
                        <td><?= e($p['new_policy']) ?><br><small class="nc-muted"><?= e($p['operation_role']) ?><?= $p['params'] ? ' · ' . count($p['params']) . ' parâmetro(s)' : '' ?></small></td>
                        <td><?= nc_badge($p['active_operation'] ? 'Ativo' : 'Fora', $p['active_operation'] ? 'success' : 'neutral') ?></td>
                        <td><small><?= e(implode(' · ', $links) ?: '—') ?></small></td>
                        <td><?php foreach ($p['warnings'] as $w): ?><small class="nc-muted"><?= e($w) ?></small><br><?php endforeach; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="nc-help">
            <?= count($plan) ?> pessoa(s) no arquivo · <?= $occTotal ?> lançamento(s) de ocorrências na apuração.
            Usuários novos ficam com senha aleatória: defina a senha em Usuários antes de liberar o acesso.
            Quem está "Fora" da operação nasce com o login desativado. Telefones não são importados (o CRM não tem esse campo).
        </p>
        <div class="nc-form-actions">
            <button type="submit" class="nc-btn nc-btn-primary">Aplicar importação</button>
        </div>
    </form>
    <?php
}
