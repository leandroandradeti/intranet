-- ============================================================================
-- SCRIPT: Criar tabela solicitacoes_servico_externo
-- ============================================================================
-- Execute no PHPMyAdmin na base de dados "intranet".

CREATE TABLE IF NOT EXISTS solicitacoes_servico_externo (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,

    user_id BIGINT NOT NULL,
    data_solicitacao TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    tipo_servico VARCHAR(100) NOT NULL,
    descricao TEXT NOT NULL,
    urgencia VARCHAR(50) DEFAULT 'Média',

    status ENUM(
        'pendente',
        'aprovado_supervisor',
        'aprovado_rh',
        'rejeitado'
    ) DEFAULT 'pendente',

    -- Anexo (upload do formulário de Serviço Externo)
    -- (se houver múltiplos arquivos, pode-se guardar apenas o primeiro por padrão)
    anexo_path VARCHAR(255) NULL,

    empresa VARCHAR(255) NULL,
    pais VARCHAR(100) NULL,
    estado VARCHAR(100) NULL,
    cidade VARCHAR(255) NULL,
    endereco VARCHAR(512) NULL,
    data_inicio_visita DATE NULL,
    data_fim_visita DATE NULL,
    hora_saida_planejada TIME NULL,
    hora_retorno_planejada TIME NULL,
    transporte VARCHAR(50) NULL,
    transporte_outro VARCHAR(255) NULL,
    reserva_hotel TINYINT NULL,
    hotel_entrada DATE NULL,
    hotel_saida DATE NULL,
    hotel_nome VARCHAR(255) NULL,
    hotel_cidade VARCHAR(255) NULL,
    reserva_carro TINYINT NULL,
    carro_retirada DATE NULL,
    carro_devolucao DATE NULL,
    categoria_veiculo VARCHAR(50) NULL,
    local_retirada VARCHAR(255) NULL,

    -- Campos para eventual aprovação (se o fluxo já existir em outra parte do sistema)
    data_resposta DATETIME NULL,
    responsavel_aprovacao BIGINT NULL,


    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX idx_user_id (user_id),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

