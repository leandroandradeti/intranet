<?php

declare(strict_types=1);

function ensureRequestStatusNotificationReadsTable(mysqli $conn): bool
{
    $result = $conn->query(
        'CREATE TABLE IF NOT EXISTS solicitacoes_aprovacao_historico_leitura (
            historico_id BIGINT UNSIGNED NOT NULL,
            usuario_id INT NOT NULL,
            read_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (historico_id, usuario_id),
            KEY idx_request_history_reads_user (usuario_id, read_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );

    return $result !== false;
}

function requestStatusNotificationSources(): array
{
    return [
        'horas_extras' => [
            'table' => 'solicitacoes_horas_extras',
            'label' => 'Horas Extras',
        ],
        'justificativa' => [
            'table' => 'justificativas_falta',
            'label' => 'Justificativa de Ponto',
        ],
        'servico_externo' => [
            'table' => 'solicitacoes_servico_externo',
            'label' => 'Serviço Externo',
        ],
        'troca_turno' => [
            'table' => 'troca_turno',
            'label' => 'Troca de Turno',
        ],
    ];
}
