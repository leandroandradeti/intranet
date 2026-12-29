-- Separa a aprovação do Supervisor da baixa administrativa de lanche/táxi.
-- Execute uma vez após revisar os SELECTs de prévia.

ALTER TABLE solicitacoes_horas_extras
    MODIFY COLUMN status VARCHAR(32) DEFAULT 'pendente_supervisor'
        COMMENT 'pendente_supervisor, concluido, rejeitado',
    ADD COLUMN IF NOT EXISTS baixa_status VARCHAR(20) NULL
        COMMENT 'pendente, concluido ou nao_aplicavel',
    ADD COLUMN IF NOT EXISTS baixa_por INT NULL,
    ADD COLUMN IF NOT EXISTS data_baixa DATETIME NULL,
    ADD COLUMN IF NOT EXISTS lanche_baixado TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS taxi_baixado TINYINT(1) NOT NULL DEFAULT 0,
    ADD INDEX IF NOT EXISTS idx_horas_baixa_status (baixa_status);

-- Prévia de solicitações ainda na antiga etapa administrativa de aprovação.
-- SELECT id, status, lanche, taxi, aprovado_por, data_aprovacao
-- FROM solicitacoes_horas_extras
-- WHERE LOWER(TRIM(status)) IN ('pendente_admin', 'pendente_administrativo');

UPDATE solicitacoes_horas_extras
SET status = 'concluido',
    baixa_status = CASE
        WHEN COALESCE(lanche, 0) = 1 OR COALESCE(taxi, 0) = 1 THEN 'pendente'
        ELSE 'nao_aplicavel'
    END
WHERE LOWER(TRIM(status)) IN ('pendente_admin', 'pendente_administrativo');

UPDATE solicitacoes_horas_extras
SET status = 'concluido'
WHERE LOWER(TRIM(status)) IN ('aprovado', 'aprovado_rh');

UPDATE solicitacoes_horas_extras
SET baixa_status = CASE
    WHEN COALESCE(lanche, 0) = 1 OR COALESCE(taxi, 0) = 1 THEN 'pendente'
    ELSE 'nao_aplicavel'
END
WHERE baixa_status IS NULL
  AND LOWER(TRIM(status)) IN ('aprovado', 'aprovado_rh', 'concluido', 'concluído');

CREATE TABLE IF NOT EXISTS solicitacoes_horas_extras_baixa_historico (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    solicitacao_id INT NOT NULL,
    usuario_id INT NOT NULL,
    lanche_baixado TINYINT(1) NOT NULL DEFAULT 0,
    taxi_baixado TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_horas_baixa_request (solicitacao_id, created_at),
    KEY idx_horas_baixa_user (usuario_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS solicitacoes_horas_extras_email_historico (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    solicitacao_id INT NOT NULL,
    solicitante_id INT NOT NULL,
    solicitante_nome VARCHAR(190) NOT NULL,
    departamento_id INT NULL,
    departamento_nome VARCHAR(190) NULL,
    aprovador_id INT NOT NULL,
    aprovador_nome VARCHAR(190) NOT NULL,
    data_aprovacao DATETIME NOT NULL,
    tipo_hora_extra VARCHAR(30) NOT NULL,
    modalidade_envio VARCHAR(40) NOT NULL,
    destinatario VARCHAR(500) NOT NULL DEFAULT '',
    status_envio VARCHAR(20) NOT NULL DEFAULT 'pendente',
    tentativa SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    lote_id CHAR(36) NULL,
    data_disparo DATETIME NULL,
    erro TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_horas_email_attempt (solicitacao_id, tentativa),
    KEY idx_horas_email_pending (status_envio, data_aprovacao),
    KEY idx_horas_email_batch (lote_id),
    KEY idx_horas_email_request (solicitacao_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
