<?php

declare(strict_types=1);

function ensureRequestApprovalHistoryTable(mysqli $conn): bool
{
    $result = $conn->query(
        'CREATE TABLE IF NOT EXISTS solicitacoes_aprovacao_historico (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            request_type VARCHAR(40) NOT NULL,
            request_id BIGINT NOT NULL,
            usuario_id INT NOT NULL,
            etapa VARCHAR(30) NOT NULL,
            resultado VARCHAR(20) NOT NULL,
            status_anterior VARCHAR(40) NOT NULL,
            status_novo VARCHAR(40) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_request_history (request_type, request_id),
            KEY idx_request_history_user (usuario_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );

    return $result !== false;
}

function recordRequestApprovalHistory(
    mysqli $conn,
    string $requestType,
    int $requestId,
    int $userId,
    string $previousStatus,
    string $newStatus
): void {
    $previousStatus = strtolower(trim($previousStatus));
    $newStatus = strtolower(trim($newStatus));
    $stage = match ($previousStatus) {
        'pendente', 'pendente_supervisor' => 'supervisor',
        'pendente_rh', 'aprovado_supervisor' => 'rh',
        'pendente_admin', 'pendente_administrativo' => 'administrativo',
        default => '',
    };
    if ($stage === '') {
        return;
    }

    $decision = $newStatus === 'rejeitado' ? 'rejeitado' : 'aprovado';
    $stmt = $conn->prepare(
        'INSERT INTO solicitacoes_aprovacao_historico
            (request_type, request_id, usuario_id, etapa, resultado, status_anterior, status_novo)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    if (!$stmt) {
        error_log('Could not prepare request approval history insert: ' . $conn->error);
        return;
    }
    $stmt->bind_param('siissss', $requestType, $requestId, $userId, $stage, $decision, $previousStatus, $newStatus);
    if (!$stmt->execute()) {
        error_log('Could not record request approval history: ' . $stmt->error);
    }
    $stmt->close();
}

function loadRequestApprovalHistory(mysqli $conn, array $items): array
{
    if (!ensureRequestApprovalHistoryTable($conn)) {
        return [];
    }

    $idsByType = [];
    foreach ($items as $item) {
        $type = (string)($item['tipo'] ?? '');
        $id = (int)($item['id'] ?? 0);
        if ($type !== '' && $id > 0) {
            $idsByType[$type][$id] = $id;
        }
    }

    $history = [];
    foreach ($idsByType as $type => $ids) {
        $idList = implode(',', array_map('intval', array_values($ids)));
        $escapedType = $conn->real_escape_string($type);
        $result = $conn->query(
            "SELECT h.request_id, h.etapa, h.resultado, h.created_at, u.nome AS responsavel
             FROM solicitacoes_aprovacao_historico h
             LEFT JOIN usuarios u ON u.id = h.usuario_id
             WHERE h.request_type = '{$escapedType}' AND h.request_id IN ({$idList})
             ORDER BY h.created_at, h.id"
        );
        if (!$result) {
            continue;
        }
        while ($row = $result->fetch_assoc()) {
            $key = $type . ':' . (int)$row['request_id'];
            $history[$key][] = [
                'etapa' => (string)$row['etapa'],
                'resultado' => (string)$row['resultado'],
                'created_at' => $row['created_at'],
                'responsavel' => $row['responsavel'] ?? null,
            ];
        }
        $result->free();
    }

    $legacyIds = $idsByType['horas_extras'] ?? [];
    if ($legacyIds) {
        $tableResult = $conn->query("SHOW TABLES LIKE 'log_aprovacoes'");
        $hasLegacyTable = $tableResult && $tableResult->num_rows > 0;
        if ($tableResult) {
            $tableResult->free();
        }
        if ($hasLegacyTable) {
            $idList = implode(',', array_map('intval', array_values($legacyIds)));
            $result = $conn->query(
                "SELECT l.solicitacao_id AS request_id, l.tipo_aprovacao AS etapa, l.status_novo,
                        l.data_acao AS created_at, u.nome AS responsavel
                 FROM log_aprovacoes l
                 LEFT JOIN usuarios u ON u.id = l.usuario_id
                 WHERE l.solicitacao_id IN ({$idList})
                 ORDER BY l.data_acao, l.id"
            );
            if ($result) {
                while ($row = $result->fetch_assoc()) {
                    $key = 'horas_extras:' . (int)$row['request_id'];
                    $stage = (string)$row['etapa'];
                    $alreadyLogged = false;
                    foreach ($history[$key] ?? [] as $event) {
                        if (($event['etapa'] ?? '') === $stage) {
                            $alreadyLogged = true;
                            break;
                        }
                    }
                    if (!$alreadyLogged) {
                        $history[$key][] = [
                            'etapa' => $stage,
                            'resultado' => strtolower((string)$row['status_novo']) === 'rejeitado' ? 'rejeitado' : 'aprovado',
                            'created_at' => $row['created_at'],
                            'responsavel' => $row['responsavel'] ?? null,
                        ];
                    }
                }
                $result->free();
            }
        }
    }

    return $history;
}