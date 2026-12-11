<?php
declare(strict_types=1);

/**
 * Importações de documentos: Cotador (JSON), PDF do ERP, relatório Salesforce, OS do iliot (PDF) e visitas (JSON).
 * Regras trazidas das antigas telas de Orçamentos e Visitas. Cada função devolve [tipo do aviso, mensagem].
 */

require_once __DIR__ . '/partials/oportunidade.php';
require_once __DIR__ . '/partials/visita.php';

/** Situação da integração OpenAI: ['ready' => bool, 'model' => string]. */
function nc_doc_openai(PDO $pdo): array
{
    $cfg = integration_get($pdo, 'openai');
    $extra = json_decode((string)($cfg['extra_json'] ?? '{}'), true) ?: [];
    return [
        'ready' => !empty($cfg['is_active']) && secret_decrypt($cfg['access_token'] ?? '') !== '',
        'model' => trim((string)($extra['model'] ?? '')) ?: 'gpt-5.6-sol',
    ];
}

/** Normaliza $_FILES (um ou vários) numa lista de arquivos. */
function nc_doc_files(array $files): array
{
    if (!isset($files['name'])) {
        return [];
    }
    if (!is_array($files['name'])) {
        return $files['name'] === '' ? [] : [$files];
    }
    $out = [];
    foreach ($files['name'] as $i => $name) {
        if ($name === '') {
            continue;
        }
        $out[] = [
            'name' => $name,
            'type' => $files['type'][$i] ?? '',
            'tmp_name' => $files['tmp_name'][$i] ?? '',
            'error' => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE,
            'size' => $files['size'][$i] ?? 0,
        ];
    }
    return $out;
}

function nc_doc_upload_error(int $code): string
{
    return match ($code) {
        UPLOAD_ERR_INI_SIZE => 'o arquivo ultrapassa o upload_max_filesize do servidor',
        UPLOAD_ERR_FORM_SIZE => 'o arquivo ultrapassa o limite permitido pelo formulário',
        UPLOAD_ERR_PARTIAL => 'o upload foi recebido apenas parcialmente',
        UPLOAD_ERR_NO_FILE => 'nenhum arquivo foi recebido',
        UPLOAD_ERR_NO_TMP_DIR => 'o servidor está sem diretório temporário para upload',
        UPLOAD_ERR_CANT_WRITE => 'o servidor não conseguiu gravar o arquivo temporariamente',
        UPLOAD_ERR_EXTENSION => 'uma extensão do PHP interrompeu o upload',
        default => 'falha de upload (código ' . $code . ')',
    };
}

/** Valida um PDF enviado (até 20 MB) e devolve o caminho temporário. */
function nc_doc_pdf_path(array $file): string
{
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException(nc_doc_upload_error($error));
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) {
        throw new RuntimeException('arquivo vazio');
    }
    if ($size > 20 * 1024 * 1024) {
        throw new RuntimeException('o PDF ultrapassa 20 MB');
    }
    if (!is_uploaded_file($tmp)) {
        throw new RuntimeException('o arquivo temporário do upload não é válido');
    }
    if ((new finfo(FILEINFO_MIME_TYPE))->file($tmp) !== 'application/pdf') {
        throw new RuntimeException('o arquivo não foi reconhecido como PDF');
    }
    return $tmp;
}

/** "1.234,56" ou "1,234.56" em float (formato livre do Cotador). */
function nc_doc_number(string $value): float
{
    $value = trim($value);
    if ($value === '') {
        return 0.0;
    }
    $value = preg_replace('/[^0-9,\.\-]/', '', $value) ?: '0';
    if (str_contains($value, ',') && str_contains($value, '.')) {
        if (strrpos($value, ',') > strrpos($value, '.')) {
            $value = str_replace(',', '.', str_replace('.', '', $value));
        } else {
            $value = str_replace(',', '', $value);
        }
    } elseif (str_contains($value, ',')) {
        $value = str_replace(',', '.', str_replace('.', '', $value));
    }
    return (float)$value;
}

function nc_doc_result(int $imported, string $label, array $errors): array
{
    return [
        $imported > 0 ? ($errors ? 'warning' : 'success') : 'danger',
        $imported . ' ' . $label . ($errors ? ' ' . implode(' | ', array_slice($errors, 0, 3)) : ''),
    ];
}

/* ------------------------------------------------------------------ */
/* Orçamentos: Cotador, PDF do ERP e Salesforce                        */
/* ------------------------------------------------------------------ */

function nc_doc_import_cotador(PDO $pdo, array $user, string $raw): array
{
    $decoded = json_decode(trim($raw), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new RuntimeException('Cole o JSON exportado pelo Cotador.');
    }
    $items = array_is_list($decoded) ? $decoded : [$decoded];
    $imported = 0;
    $errors = [];

    foreach ($items as $index => $item) {
        if (!is_array($item)) {
            continue;
        }
        try {
            $client = trim((string)($item['cliente'] ?? ''));
            $lineId = product_line_id_from_text($pdo, (string)($item['linha'] ?? $item['tipo'] ?? ''));
            if ($client === '' || !$lineId) {
                throw new RuntimeException('cliente ou linha de produto não identificado');
            }
            $id = nc_opp_insert($pdo, (int)$user['id'], [
                'number' => trim((string)($item['numero'] ?? '')),
                'date' => valid_date_string($item['data'] ?? '') ? (string)$item['data'] : date('Y-m-d'),
                'client_name' => $client,
                'seller_user_id' => find_user_id_by_name($pdo, (string)($item['vendedor'] ?? '')),
                'support_user_id' => find_user_id_by_name($pdo, (string)($item['suporte'] ?? '')),
                'product_line_id' => $lineId,
                'amount' => nc_doc_number((string)($item['valor'] ?? 0)),
                'source' => 'cotador',
            ]);
            audit($pdo, (int)$user['id'], 'import_cotador', 'opportunity', $id);
            $imported++;
        } catch (Throwable $e) {
            $errors[] = 'Item ' . ($index + 1) . ': ' . $e->getMessage();
        }
    }

    return nc_doc_result($imported, 'proposta(s) importada(s) do Cotador.', $errors);
}

function nc_doc_import_erp(PDO $pdo, array $user, array $upload): array
{
    $files = nc_doc_files($upload);
    if (!$files) {
        throw new RuntimeException('Selecione pelo menos um PDF do ERP.');
    }
    @set_time_limit(300);
    $imported = 0;
    $errors = [];

    foreach ($files as $file) {
        $filename = (string)$file['name'];
        try {
            $data = openai_extract_erp_quote($pdo, nc_doc_pdf_path($file), $filename);
            $lineId = product_line_id_from_text($pdo, $data['linha']);
            if (!$lineId) {
                throw new RuntimeException('linha de produto não identificada pela IA');
            }
            if ($data['cliente'] === '') {
                throw new RuntimeException('cliente não identificado');
            }
            $id = nc_opp_insert($pdo, (int)$user['id'], [
                'number' => $data['numero'],
                'date' => valid_date_string($data['data']) ? $data['data'] : date('Y-m-d'),
                'client_name' => $data['cliente'],
                'seller_user_id' => find_user_id_by_name($pdo, $data['vendedor']),
                'support_user_id' => find_user_id_by_name($pdo, $data['suporte']),
                'product_line_id' => $lineId,
                'amount' => (float)$data['valor'],
                'source' => 'erp_pdf',
                'notes' => 'Importado do PDF do ERP. Revise os dados antes de usar.',
            ]);
            audit($pdo, (int)$user['id'], 'import_erp_pdf', 'opportunity', $id, ['file' => $filename]);
            $imported++;
        } catch (Throwable $e) {
            $errors[] = $filename . ': ' . $e->getMessage();
        }
    }

    return nc_doc_result($imported, 'orçamento(s) importado(s) do ERP.', $errors);
}

function nc_doc_salesforce_stage(PDO $pdo, int $funnelId, string $stageText): ?int
{
    $needle = normalized_name($stageText);
    $q = $pdo->prepare('SELECT id,name FROM funnel_stages WHERE funnel_id=? ORDER BY sort_order');
    $q->execute([$funnelId]);
    $rows = $q->fetchAll();

    foreach ($rows as $stage) {
        if (normalized_name((string)$stage['name']) === $needle) {
            return (int)$stage['id'];
        }
    }

    $map = [
        'Fechamento' => ['closed', 'fechamento', 'ganho', 'won', 'perdido', 'lost'],
        'Negociação' => ['negociacao', 'negotiation'],
        'Proposta emitida' => ['proposta', 'proposal', 'quote'],
        'Levantamento técnico / Visita' => ['levantamento', 'visita', 'discovery', 'technical'],
        'Prospecção' => ['prospeccao', 'prospecting', 'prospect'],
    ];
    foreach ($map as $name => $keywords) {
        foreach ($keywords as $keyword) {
            if ($needle !== '' && str_contains($needle, normalized_name($keyword))) {
                foreach ($rows as $stage) {
                    if ((string)$stage['name'] === $name) {
                        return (int)$stage['id'];
                    }
                }
            }
        }
    }

    return $rows ? (int)$rows[0]['id'] : null;
}

function nc_doc_salesforce_status(string $stageText): string
{
    $needle = normalized_name($stageText);
    if (str_contains($needle, 'closed won') || str_contains($needle, 'ganho') || str_contains($needle, 'won')) {
        return 'Ganha';
    }
    if (str_contains($needle, 'closed lost') || str_contains($needle, 'perdido') || str_contains($needle, 'lost')) {
        return 'Perdida';
    }
    return 'Aberta';
}

function nc_doc_sync_salesforce(PDO $pdo, array $user, ?array $file): array
{
    if (!is_array($file) || ($file['name'] ?? '') === '') {
        throw new RuntimeException('Selecione o relatório Salesforce.');
    }
    @set_time_limit(300);
    $items = openai_read_salesforce_report($pdo, $file);
    if (!$items) {
        throw new RuntimeException('A IA não identificou oportunidades no relatório.');
    }
    $lineId = product_line_id_from_text($pdo, 'Compressores IR (agenciamento)');
    if (!$lineId) {
        throw new RuntimeException('A linha Compressores IR (agenciamento) não está configurada.');
    }
    [$line, $funnelId, $firstStageId] = nc_opp_line_context($pdo, $lineId);

    $created = 0;
    $updated = 0;
    $skipped = 0;

    foreach ($items as $item) {
        if (!is_array($item)) {
            $skipped++;
            continue;
        }
        $dealId = trim((string)($item['deal_id'] ?? ''));
        $dealName = trim((string)($item['name'] ?? ''));
        $client = trim((string)($item['client'] ?? ''));
        $stageText = trim((string)($item['stage'] ?? ''));
        $amount = max(0, (float)($item['amount'] ?? 0));
        $commission = max(0, (float)($item['commission'] ?? 0));
        $lossReason = trim((string)($item['loss_reason'] ?? ''));

        if ($client === '' || ($dealId === '' && $dealName === '')) {
            $skipped++;
            continue;
        }

        $status = nc_doc_salesforce_status($stageText);
        if ($status === 'Perdida' && $lossReason === '') {
            $lossReason = 'Motivo não informado no relatório Salesforce.';
        }
        $stageId = nc_doc_salesforce_stage($pdo, $funnelId, $stageText) ?: $firstStageId;
        $seller = find_user_id_by_name($pdo, trim((string)($item['owner'] ?? '')));
        $lost = $status === 'Perdida';

        $existing = null;
        if ($dealId !== '') {
            $q = $pdo->prepare('SELECT * FROM opportunities WHERE rd_deal_id=? LIMIT 1');
            $q->execute([$dealId]);
            $existing = $q->fetch();
        }
        if (!$existing && $dealName !== '') {
            $q = $pdo->prepare('SELECT * FROM opportunities WHERE number=? LIMIT 1');
            $q->execute([$dealName]);
            $existing = $q->fetch();
        }

        if ($existing) {
            $pdo->prepare(
                'UPDATE opportunities SET
                 client_name=?,seller_user_id=?,product_line_id=?,funnel_id=?,stage_id=?,item_type=?,
                 amount=?,dnb_commission_estimated=?,status=?,loss_reason=?,loss_recorded_at=?,
                 source="salesforce_ai",rd_deal_id=?,updated_at=CURRENT_TIMESTAMP
                 WHERE id=?'
            )->execute([
                $client, $seller, $lineId, $funnelId, $stageId, $line['item_type'], $amount, $commission,
                $status, $lost ? $lossReason : null, $lost ? date('Y-m-d H:i:s') : null,
                $dealId ?: ($existing['rd_deal_id'] ?? null), (int)$existing['id'],
            ]);
            $updated++;
            continue;
        }

        $number = $dealName !== '' ? $dealName : 'SF-' . $dealId;
        $pdo->prepare(
            'INSERT INTO opportunities
            (number,opportunity_date,client_name,seller_user_id,product_line_id,funnel_id,stage_id,item_type,
             amount,dnb_commission_estimated,status,loss_reason,loss_recorded_at,source,rd_deal_id,created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,"salesforce_ai",?,?)'
        )->execute([
            $number, date('Y-m-d'), $client, $seller, $lineId, $funnelId, $stageId, $line['item_type'],
            $amount, $commission, $status,
            $lost ? $lossReason : null, $lost ? date('Y-m-d H:i:s') : null,
            $dealId ?: null, (int)$user['id'],
        ]);
        $created++;
    }

    audit($pdo, (int)$user['id'], 'sync_salesforce_ai', 'opportunity', null, [
        'created' => $created, 'updated' => $updated, 'skipped' => $skipped,
    ]);

    return ['success', 'Agente leu o relatório Salesforce: ' . $created . ' nova(s), ' . $updated . ' atualizada(s), ' . $skipped . ' ignorada(s).'];
}

/* ------------------------------------------------------------------ */
/* Visitas: JSON e OS em PDF                                           */
/* ------------------------------------------------------------------ */

/** Conclui compromissos que a visita atendeu e cria o retorno sugerido pela IA. */
function nc_doc_update_agenda(PDO $pdo, int $visitId, array $data, int $createdBy): bool
{
    $client = trim((string)($data['cliente'] ?? ''));
    $visitDate = (string)($data['data'] ?? date('Y-m-d'));
    $prefix = strtolower(substr($client, 0, 12));

    if ($prefix !== '') {
        $q = $pdo->prepare("SELECT id, client_name, event_date FROM agenda WHERE status IN ('agendado','confirmado') AND (visit_id IS NULL OR visit_id<>?) ORDER BY id DESC");
        $q->execute([$visitId]);
        foreach ($q->fetchAll() as $agenda) {
            $days = abs((strtotime((string)$agenda['event_date']) - strtotime($visitDate)) / 86400);
            if (str_contains(strtolower((string)$agenda['client_name']), $prefix) && $days < 8) {
                $pdo->prepare("UPDATE agenda SET status='concluido', visit_id=? WHERE id=?")->execute([$visitId, (int)$agenda['id']]);
            }
        }
    }

    if (trim((string)($data['agendar'] ?? '')) === '' || !valid_date_string($data['data_sugerida'] ?? '')) {
        return false;
    }
    $q = $pdo->prepare("SELECT COUNT(*) FROM agenda WHERE visit_id=? AND status='sugerido'");
    $q->execute([$visitId]);
    if ((int)$q->fetchColumn()) {
        return false;
    }

    $contact = trim(implode(' · ', array_filter([trim((string)($data['contato'] ?? '')), trim((string)($data['fone'] ?? ''))])));
    $pdo->prepare(
        'INSERT INTO agenda
        (event_date,event_time,client_name,user_id,contact_name,objective,status,source,visit_id,created_by)
        VALUES (?,NULL,?,?,?,?,"sugerido","ia-os",?,?)'
    )->execute([
        (string)$data['data_sugerida'], $client,
        ($data['seller_user_id'] ?? '') !== '' && $data['seller_user_id'] !== null ? (int)$data['seller_user_id'] : null,
        $contact, trim((string)$data['agendar']), $visitId, $createdBy,
    ]);

    return true;
}

function nc_doc_import_visits_json(PDO $pdo, array $user, string $raw): array
{
    $decoded = json_decode(trim($raw), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new RuntimeException('Cole o JSON das visitas.');
    }
    $items = array_is_list($decoded) ? $decoded : [$decoded];
    $count = 0;
    $automated = 0;
    $withoutResponsible = 0;

    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $client = trim((string)($item['cliente'] ?? ''));
        if ($client === '') {
            continue;
        }
        $sellerId = find_user_id_by_name($pdo, (string)($item['vendedor'] ?? ''));
        $typeRaw = strtolower(trim((string)($item['tipo'] ?? 'visita')));
        $data = [
            'os' => trim((string)($item['os'] ?? '')),
            'data' => valid_date_string($item['data'] ?? '') ? (string)$item['data'] : date('Y-m-d'),
            'cliente' => $client,
            'seller_user_id' => $sellerId,
            'tipo' => str_starts_with($typeRaw, 'prosp') ? 'prospeccao' : 'visita',
            'contato' => trim((string)($item['contato'] ?? '')),
            'fone' => trim((string)($item['fone'] ?? $item['telefone'] ?? '')),
            'setor' => trim((string)($item['setor'] ?? '')),
            'equipamentos' => trim((string)($item['equipamentos'] ?? $item['equipamento'] ?? '')),
            'oportunidade' => trim((string)($item['oportunidade'] ?? $item['comentario'] ?? '')),
        ];
        $visitId = nc_visita_insert($pdo, (int)$user['id'], $data, 'json');
        $plan = schedule_visit_commercial_automation($pdo, $visitId, $data, (int)$user['id']);

        if (!empty($plan['followup']['created']) || !empty($plan['visita_retorno']['created'])) {
            $automated++;
        }
        if (!$sellerId) {
            $withoutResponsible++;
        }
        audit($pdo, (int)$user['id'], 'import_json', 'visit', $visitId, [
            'followup_date' => $plan['followup']['date'] ?? null,
            'return_date' => $plan['visita_retorno']['date'] ?? null,
        ]);
        $count++;
    }

    $message = $count . ' visita(s) importada(s). ' . $automated . ' com follow-up em 3 dias e próxima visita em 60 dias adicionados à Agenda.';
    if ($withoutResponsible > 0) {
        $message .= ' ' . $withoutResponsible . ' visita(s) ficaram sem responsável identificado; o e-mail automático só será enviado após definir o colaborador.';
    }

    return [$withoutResponsible > 0 || $count === 0 ? 'warning' : 'success', $message];
}

/** Lê os PDFs com IA e guarda a prévia na sessão (nada é gravado como visita). */
function nc_doc_extract_visits(PDO $pdo, array $user, array $upload): array
{
    $openai = nc_doc_openai($pdo);
    if (!$openai['ready']) {
        throw new RuntimeException('A integração ChatGPT / OpenAI não está ativa ou não possui API Key salva.');
    }
    @set_time_limit(300);
    $files = nc_doc_files($upload);
    if (!$files) {
        throw new RuntimeException('Selecione pelo menos um PDF.');
    }
    if (count($files) > 10) {
        throw new RuntimeException('Envie no máximo 10 PDFs por vez.');
    }

    $log = static function (string $status, string $excerpt) use ($pdo, $openai, $user): void {
        $pdo->prepare(
            'INSERT INTO ai_logs (feature,entity_type,entity_id,model_name,status,prompt_hash,response_excerpt,created_by)
             VALUES ("visita_pdf","visit",NULL,?,?,?,?,?)'
        )->execute([$openai['model'], $status, hash('sha256', 'iliot-visit-v2'), substr($excerpt, 0, 500), (int)$user['id']]);
    };

    $drafts = [];
    $errors = [];
    foreach ($files as $file) {
        $filename = (string)($file['name'] ?? 'arquivo.pdf');
        try {
            $x = openai_extract_iliot_visit($pdo, nc_doc_pdf_path($file), $filename);
            $draftId = bin2hex(random_bytes(8));
            $text = static fn(string $key): string => trim((string)($x[$key] ?? ''));
            $drafts[$draftId] = [
                'draft_id' => $draftId,
                'arquivo' => $filename,
                'os' => $text('os'),
                'data' => valid_date_string($x['data'] ?? '') ? (string)$x['data'] : '',
                'cliente' => $text('cliente'),
                'vendedor' => $text('vendedor'),
                'seller_user_id' => find_user_id_by_name($pdo, (string)($x['vendedor'] ?? '')),
                'contato' => $text('contato'),
                'fone' => $text('fone'),
                'setor' => $text('setor'),
                'equipamentos' => $text('equipamentos'),
                'oportunidade' => $text('oportunidade'),
                'agendar' => $text('agendar'),
                'data_sugerida' => valid_date_string($x['data_sugerida'] ?? '') ? (string)$x['data_sugerida'] : '',
            ];
            $log('success', (string)($x['oportunidade'] ?? ''));
            audit($pdo, (int)$user['id'], 'extract_pdf', 'visit', null, ['file' => $filename]);
        } catch (Throwable $e) {
            $errors[] = $filename . ': ' . $e->getMessage();
            try {
                $log('error', $e->getMessage());
            } catch (Throwable) {
                // o registro de IA nunca impede a leitura dos demais arquivos
            }
        }
    }

    $_SESSION['visit_pdf_drafts'] = $drafts;

    if (!$drafts) {
        return ['danger', 'Nenhum PDF foi extraído. ' . implode(' | ', array_slice($errors, 0, 3))];
    }
    return [
        $errors ? 'warning' : 'success',
        count($drafts) . ' PDF(s) extraído(s) com IA. Revise os campos abaixo e clique em Importar visita(s).'
            . ($errors ? ' ' . count($errors) . ' arquivo(s) tiveram erro: ' . implode(' | ', array_slice($errors, 0, 3)) : ''),
    ];
}

/** Grava as visitas revisadas na prévia; itens inválidos continuam na tela. */
function nc_doc_import_extracted(PDO $pdo, array $user, array $posted): array
{
    $stored = $_SESSION['visit_pdf_drafts'] ?? [];
    if (!is_array($stored) || !$stored) {
        throw new RuntimeException('Não há dados extraídos aguardando importação.');
    }

    $imported = 0;
    $warnings = [];
    foreach ($posted as $draftId => $fields) {
        if (!isset($stored[$draftId]) || !is_array($fields)) {
            continue;
        }
        $name = (string)($stored[$draftId]['arquivo'] ?? 'PDF');
        $data = ['tipo' => 'visita'];
        foreach (['os', 'data', 'cliente', 'contato', 'fone', 'setor', 'equipamentos', 'oportunidade', 'agendar', 'data_sugerida'] as $key) {
            $data[$key] = trim((string)($fields[$key] ?? ''));
        }
        $data['seller_user_id'] = ($fields['seller_user_id'] ?? '') !== '' ? (int)$fields['seller_user_id'] : null;

        // Mantém na tela o que a pessoa já corrigiu, caso o item não possa ser gravado.
        $stored[$draftId] = array_merge($stored[$draftId], $data);

        if ($data['cliente'] === '') {
            $warnings[] = $name . ': informe o cliente antes de importar.';
            continue;
        }
        if (!valid_date_string($data['data'])) {
            $warnings[] = $name . ': informe uma data válida.';
            continue;
        }
        if ($data['agendar'] === '') {
            $warnings[] = $name . ': preencha "Retorno / nova visita sugerida".';
            continue;
        }
        if (!valid_date_string($data['data_sugerida'])) {
            $warnings[] = $name . ': preencha uma "Data sugerida para retorno" válida.';
            continue;
        }

        $visitId = nc_visita_insert($pdo, (int)$user['id'], $data, 'ia-pdf');
        $plan = schedule_visit_commercial_automation($pdo, $visitId, $data, (int)$user['id']);
        $scheduled = nc_doc_update_agenda($pdo, $visitId, $data, (int)$user['id']);

        if (empty($data['seller_user_id'])) {
            $warnings[] = $name . ': responsável não identificado; o follow-up e o retorno foram criados, mas o e-mail automático aguarda a definição do colaborador.';
        }
        audit($pdo, (int)$user['id'], 'import_extracted_pdf', 'visit', $visitId, [
            'file' => $name, 'os' => $data['os'], 'ai_suggested_agenda' => $scheduled,
            'followup_date' => $plan['followup']['date'] ?? null,
            'return_date' => $plan['visita_retorno']['date'] ?? null,
        ]);
        unset($stored[$draftId]);
        $imported++;
    }

    $_SESSION['visit_pdf_drafts'] = $stored;
    $message = $imported . ' visita(s) importada(s). Cada visita recebeu follow-up automático para 3 dias e próxima visita na Agenda para 60 dias.';
    if ($warnings) {
        $message .= ' ' . implode(' | ', $warnings);
    }

    return [$warnings && $imported === 0 ? 'danger' : ($warnings ? 'warning' : 'success'), $message];
}
