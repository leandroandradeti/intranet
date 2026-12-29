<?php

declare(strict_types=1);

require_once __DIR__ . '/RequestWorkflow.php';

function overtimeEmailRecipients(): array
{
    $configuredRecipients = trim((string)(getenv('INTRANET_OVERTIME_RECIPIENTS') ?: ''));
    if ($configuredRecipients === '') {
        return [];
    }
    $recipients = [];
    foreach (preg_split('/[,;\s]+/', $configuredRecipients, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $recipient) {
        $email = trim($recipient);
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $recipients[$email] = $email;
        }
    }

    return array_values($recipients);
}

function queueOvertimeApprovalEmail(mysqli $conn, int $requestId, int $approverId, string $approvedAt): int
{
    $requestStmt = $conn->prepare(
        'SELECT she.id, she.user_id, she.departamento_id, u.nome AS solicitante_nome, d.nome AS departamento_nome,
                aprovador.nome AS aprovador_nome
         FROM solicitacoes_horas_extras she
         LEFT JOIN usuarios u ON u.id = she.user_id
         LEFT JOIN departamentos d ON d.id = she.departamento_id
         INNER JOIN usuarios aprovador ON aprovador.id = ?
         WHERE she.id = ? AND LOWER(TRIM(she.status)) IN ("concluido", "concluído")'
    );
    if (!$requestStmt) {
        throw new RuntimeException('Não foi possível preparar a consulta para registrar o e-mail: ' . $conn->error);
    }
    $requestStmt->bind_param('ii', $approverId, $requestId);
    if (!$requestStmt->execute()) {
        $error = $requestStmt->error;
        $requestStmt->close();
        throw new RuntimeException('Não foi possível carregar a solicitação aprovada para o e-mail: ' . $error);
    }
    $request = $requestStmt->get_result()->fetch_assoc();
    $requestStmt->close();
    if (!$request) {
        throw new RuntimeException('A solicitação aprovada não foi encontrada para registrar o e-mail.');
    }

    $existingStmt = $conn->prepare(
        'SELECT id FROM solicitacoes_horas_extras_email_historico
         WHERE solicitacao_id = ? ORDER BY tentativa DESC LIMIT 1'
    );
    if (!$existingStmt) {
        throw new RuntimeException('Não foi possível verificar o histórico de e-mails: ' . $conn->error);
    }
    $existingStmt->bind_param('i', $requestId);
    if (!$existingStmt->execute()) {
        $error = $existingStmt->error;
        $existingStmt->close();
        throw new RuntimeException('Não foi possível verificar o histórico de e-mails: ' . $error);
    }
    $existing = $existingStmt->get_result()->fetch_assoc();
    $existingStmt->close();
    if ($existing) {
        return (int)$existing['id'];
    }

    $recipients = implode(', ', overtimeEmailRecipients());
    $overtimeType = overtimeApprovalType($approvedAt);
    $dispatchMode = overtimeEmailDispatchMode($approvedAt);
    $departmentId = isset($request['departamento_id']) ? (int)$request['departamento_id'] : null;
    $departmentName = $request['departamento_nome'] !== null ? (string)$request['departamento_nome'] : null;
    $applicantId = (int)$request['user_id'];
    $applicantName = (string)($request['solicitante_nome'] ?? 'Solicitante não identificado');
    $approverName = (string)$request['aprovador_nome'];

    $insert = $conn->prepare(
        'INSERT INTO solicitacoes_horas_extras_email_historico
            (solicitacao_id, solicitante_id, solicitante_nome, departamento_id, departamento_nome,
             aprovador_id, aprovador_nome, data_aprovacao, tipo_hora_extra, modalidade_envio,
             destinatario, status_envio, tentativa)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "pendente", 1)'
    );
    if (!$insert) {
        throw new RuntimeException('Não foi possível preparar o registro do e-mail: ' . $conn->error);
    }
    $insert->bind_param(
        'iisisisssss',
        $requestId,
        $applicantId,
        $applicantName,
        $departmentId,
        $departmentName,
        $approverId,
        $approverName,
        $approvedAt,
        $overtimeType,
        $dispatchMode,
        $recipients
    );
    if (!$insert->execute()) {
        $error = $insert->error;
        $insert->close();
        throw new RuntimeException('Não foi possível registrar o envio pendente: ' . $error);
    }
    $emailId = (int)$insert->insert_id;
    $insert->close();

    return $emailId;
}

function overtimeEmailHtml(array $requests, string $overtimeType): string
{
    $escape = static fn(mixed $value): string => htmlspecialchars((string)($value ?? '—'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $rows = '';
    foreach ($requests as $request) {
        $rows .= '<tr>'
            . '<td>#' . $escape($request['solicitacao_id']) . '</td>'
            . '<td>' . $escape($request['solicitante_nome']) . '</td>'
            . '<td>' . $escape($request['departamento_nome'] ?: 'Não informado') . '</td>'
            . '<td>' . $escape($request['data_hora_extra']) . '</td>'
            . '<td>' . $escape($request['hora_inicio']) . ' - ' . $escape($request['hora_fim']) . '</td>'
            . '<td>' . $escape($request['quantidade_horas']) . '</td>'
            . '<td>' . $escape($request['lanche'] ? 'Sim' : 'Não') . '</td>'
            . '<td>' . $escape($request['taxi'] ? 'Sim' : 'Não') . '</td>'
            . '<td>' . $escape($request['aprovador_nome']) . '</td>'
            . '<td>' . $escape($request['data_aprovacao']) . '</td>'
            . '<td>' . $escape($request['motivo'] ?: '—') . '</td>'
            . '</tr>';
    }

    $typeLabel = $overtimeType === 'final_de_semana' ? 'Final de semana' : 'Comum';
    return '<!doctype html><html lang="pt-BR"><meta charset="UTF-8"><body>'
        . '<h2>Solicitações aprovadas de horas extras</h2>'
        . '<p>Classificação: <strong>' . $escape($typeLabel) . '</strong></p>'
        . '<table border="1" cellpadding="6" cellspacing="0"><thead><tr>'
        . '<th>ID</th><th>Solicitante</th><th>Departamento</th><th>Data extra</th><th>Horário</th>'
        . '<th>Horas</th><th>Lanche</th><th>Táxi</th><th>Aprovador</th><th>Data aprovação</th><th>Motivo</th>'
        . '</tr></thead><tbody>' . $rows . '</tbody></table></body></html>';
}

function deliverOvertimeEmail(array $requests, string $recipient): bool
{
    $sender = trim((string)(getenv('INTRANET_MAIL_FROM') ?: ini_get('sendmail_from')));
    if ($sender === '' || !filter_var($sender, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Configure INTRANET_MAIL_FROM ou sendmail_from com um endereço válido antes de enviar e-mails.');
    }
    if (trim($recipient) === '') {
        throw new RuntimeException('Configure destinatários válidos em INTRANET_OVERTIME_RECIPIENTS antes de enviar e-mails.');
    }

    $first = $requests[0];
    $type = (string)$first['tipo_hora_extra'];
    $subject = '=?UTF-8?B?' . base64_encode('Hora Extra | Aprovada pelo Supervisor') . '?=';
    $headers = [
        'From' => $sender,
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/html; charset=UTF-8',
    ];

    return mail($recipient, $subject, overtimeEmailHtml($requests, $type), $headers);
}

function dispatchOvertimeApprovalEmails(mysqli $conn, ?string $onlyEmailId = null, ?DateTimeImmutable $now = null): array
{
    $timezone = new DateTimeZone('America/Sao_Paulo');
    $now ??= new DateTimeImmutable('now', $timezone);
    $sql = 'SELECT * FROM solicitacoes_horas_extras_email_historico WHERE status_envio = "pendente"';
    if ($onlyEmailId !== null) {
        $sql .= ' AND id = ' . (int)$onlyEmailId;
    }
    $sql .= ' ORDER BY data_aprovacao, id';
    $result = $conn->query($sql);
    if (!$result) {
        throw new RuntimeException('Não foi possível carregar os e-mails pendentes: ' . $conn->error);
    }

    $groups = [];
    while ($row = $result->fetch_assoc()) {
        $approvedAt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$row['data_aprovacao'], $timezone);
        if (!$approvedAt) {
            $result->free();
            throw new RuntimeException('O histórico contém uma data de aprovação inválida no e-mail #' . (int)$row['id'] . '.');
        }
        $mode = (string)$row['modalidade_envio'];
        if ($mode === 'consolidado_departamento'
            && $approvedAt->format('Y-m-d') === $now->format('Y-m-d')
            && $now->format('H:i:s') < '12:05:00') {
            continue;
        }

        $groupValue = $mode === 'consolidado_departamento'
            ? (string)($row['departamento_id'] ?? '0')
            : (string)$row['solicitante_id'];
        $groupKey = implode('|', [
            $approvedAt->format('Y-m-d'),
            $mode,
            (string)$row['tipo_hora_extra'],
            $groupValue,
            (string)$row['destinatario'],
        ]);
        $groups[$groupKey][] = $row;
    }
    $result->free();

    $summary = ['enviado' => 0, 'erro' => 0, 'adiado' => 0];
    foreach ($groups as $rows) {
        $ids = array_map(static fn(array $row): int => (int)$row['id'], $rows);
        $idList = implode(',', $ids);
        $conn->begin_transaction();
        try {
            $lockedResult = $conn->query(
                'SELECT h.*, she.data_hora_extra, she.hora_inicio, she.hora_fim, she.quantidade_horas,
                        she.lanche, she.taxi, she.motivo
                 FROM solicitacoes_horas_extras_email_historico h
                 INNER JOIN solicitacoes_horas_extras she ON she.id = h.solicitacao_id
                 WHERE h.id IN (' . $idList . ') AND h.status_envio = "pendente"
                 FOR UPDATE'
            );
            if (!$lockedResult) {
                throw new RuntimeException('Não foi possível reservar o lote de e-mails: ' . $conn->error);
            }
            $lockedRows = [];
            while ($row = $lockedResult->fetch_assoc()) {
                $lockedRows[] = $row;
            }
            $lockedResult->free();
            if (!$lockedRows) {
                $conn->rollback();
                continue;
            }

            $recipient = (string)$lockedRows[0]['destinatario'];
            $sent = false;
            $error = null;
            try {
                $sent = deliverOvertimeEmail($lockedRows, $recipient);
                if (!$sent) {
                    $error = 'O servidor de e-mail recusou o envio (mail() retornou false).';
                }
            } catch (RuntimeException $exception) {
                $error = $exception->getMessage();
            }

            $status = $sent ? 'enviado' : 'erro';
            $batchId = sprintf(
                '%08x-%04x-%04x-%04x-%012x',
                random_int(0, 0xffffffff),
                random_int(0, 0xffff),
                random_int(0, 0xffff),
                random_int(0, 0xffff),
                random_int(0, 0xffffffffffff)
            );
            $update = $conn->prepare(
                'UPDATE solicitacoes_horas_extras_email_historico
                 SET status_envio = ?, data_disparo = ?, erro = ?, lote_id = ?
                 WHERE id = ? AND status_envio = "pendente"'
            );
            if (!$update) {
                throw new RuntimeException('Não foi possível preparar a atualização do histórico de e-mail: ' . $conn->error);
            }
            $sentAt = $now->format('Y-m-d H:i:s');
            foreach ($lockedRows as $row) {
                $emailId = (int)$row['id'];
                $update->bind_param('ssssi', $status, $sentAt, $error, $batchId, $emailId);
                if (!$update->execute()) {
                    throw new RuntimeException('Não foi possível atualizar o histórico do e-mail: ' . $update->error);
                }
            }
            $update->close();
            $conn->commit();
            $summary[$status]++;
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }

    return $summary;
}

function retryOvertimeApprovalEmail(mysqli $conn, int $emailId): int
{
    $stmt = $conn->prepare(
        'SELECT h.*
         FROM solicitacoes_horas_extras_email_historico h
         INNER JOIN (
             SELECT solicitacao_id, MAX(tentativa) AS tentativa
             FROM solicitacoes_horas_extras_email_historico
             WHERE solicitacao_id = (SELECT solicitacao_id FROM solicitacoes_horas_extras_email_historico WHERE id = ?)
             GROUP BY solicitacao_id
         ) latest ON latest.solicitacao_id = h.solicitacao_id AND latest.tentativa = h.tentativa
         LIMIT 1'
    );
    if (!$stmt) {
        throw new RuntimeException('Não foi possível preparar a consulta do reenvio: ' . $conn->error);
    }
    $stmt->bind_param('i', $emailId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Não foi possível carregar o e-mail para reenvio: ' . $error);
    }
    $previous = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$previous || $previous['status_envio'] === 'pendente') {
        throw new RuntimeException('O e-mail não existe ou ainda está pendente; não é possível criar um reenvio controlado.');
    }

    $attempt = (int)$previous['tentativa'] + 1;
    $insert = $conn->prepare(
        'INSERT INTO solicitacoes_horas_extras_email_historico
            (solicitacao_id, solicitante_id, solicitante_nome, departamento_id, departamento_nome,
             aprovador_id, aprovador_nome, data_aprovacao, tipo_hora_extra, modalidade_envio,
             destinatario, status_envio, tentativa)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "reenvio_controlado", ?, "pendente", ?)'
    );
    if (!$insert) {
        throw new RuntimeException('Não foi possível preparar o registro de reenvio: ' . $conn->error);
    }
    $insert->bind_param(
        'iisisissssi',
        $previous['solicitacao_id'],
        $previous['solicitante_id'],
        $previous['solicitante_nome'],
        $previous['departamento_id'],
        $previous['departamento_nome'],
        $previous['aprovador_id'],
        $previous['aprovador_nome'],
        $previous['data_aprovacao'],
        $previous['tipo_hora_extra'],
        $previous['destinatario'],
        $attempt
    );
    if (!$insert->execute()) {
        $error = $insert->error;
        $insert->close();
        throw new RuntimeException('Não foi possível registrar o reenvio controlado: ' . $error);
    }
    $newEmailId = (int)$insert->insert_id;
    $insert->close();

    return $newEmailId;
}
