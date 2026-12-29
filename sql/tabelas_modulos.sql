-- Script SQL para criar as tabelas necessárias para os módulos da intranet

-- Tabela de Horas Extras
CREATE TABLE IF NOT EXISTS solicitacoes_horas_extras (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    data_solicitacao DATETIME DEFAULT CURRENT_TIMESTAMP,
    data_hora_extra DATE NOT NULL,
    quantidade_horas DECIMAL(5,2) NOT NULL,
    motivo VARCHAR(500),
    status ENUM('Pendente', 'Aprovado', 'Rejeitado') DEFAULT 'Pendente',
    data_resposta DATETIME DEFAULT NULL,
    responsavel_aprovacao INT,
    empresa VARCHAR(255) DEFAULT NULL,
    pais VARCHAR(100) DEFAULT NULL,
    estado VARCHAR(100) DEFAULT NULL,
    cidade VARCHAR(255) DEFAULT NULL,
    endereco VARCHAR(512) DEFAULT NULL,
    data_inicio_visita DATE DEFAULT NULL,
    data_fim_visita DATE DEFAULT NULL,
    hora_saida_planejada TIME DEFAULT NULL,
    hora_retorno_planejada TIME DEFAULT NULL,
    transporte VARCHAR(50) DEFAULT NULL,
    transporte_outro VARCHAR(255) DEFAULT NULL,
    reserva_hotel TINYINT DEFAULT NULL,
    hotel_entrada DATE DEFAULT NULL,
    hotel_saida DATE DEFAULT NULL,
    hotel_nome VARCHAR(255) DEFAULT NULL,
    hotel_cidade VARCHAR(255) DEFAULT NULL,
    reserva_carro TINYINT DEFAULT NULL,
    carro_retirada DATE DEFAULT NULL,
    carro_devolucao DATE DEFAULT NULL,
    categoria_veiculo VARCHAR(50) DEFAULT NULL,
    local_retirada VARCHAR(255) DEFAULT NULL,
    FOREIGN KEY (user_id) REFERENCES usuarios(id),
    FOREIGN KEY (responsavel_aprovacao) REFERENCES usuarios(id),
    INDEX idx_user (user_id),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabela de Justificativas de Falta
CREATE TABLE IF NOT EXISTS justificativas_falta (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    data_solicitacao DATETIME DEFAULT CURRENT_TIMESTAMP,
    data_falta DATE NOT NULL,
    tipo_ausencia ENUM('Falta', 'Atraso', 'Saída antecipada', 'Outro') DEFAULT 'Falta',
    justificativa VARCHAR(1000) NOT NULL,
    documento_comprovante VARCHAR(255),
    status ENUM('Pendente', 'Aprovado', 'Rejeitado', 'pendente_supervisor', 'pendente_rh', 'aprovado_rh', 'rejeitado') DEFAULT 'pendente_supervisor',
    data_resposta DATETIME DEFAULT NULL,
    responsavel_aprovacao INT,
    FOREIGN KEY (user_id) REFERENCES usuarios(id),
    FOREIGN KEY (responsavel_aprovacao) REFERENCES usuarios(id),
    INDEX idx_user (user_id),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabela de Solicitações de Serviço Externo
CREATE TABLE IF NOT EXISTS solicitacoes_servico_externo (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    data_solicitacao DATETIME DEFAULT CURRENT_TIMESTAMP,
    tipo_servico VARCHAR(100) NOT NULL,
    descricao VARCHAR(1000) NOT NULL,
    urgencia ENUM('Baixa', 'Média', 'Alta', 'Crítica') DEFAULT 'Média',
    status ENUM('Pendente', 'Aprovado', 'Em andamento', 'Concluído', 'Rejeitado') DEFAULT 'Pendente',
    data_resposta DATETIME DEFAULT NULL,
    responsavel_aprovacao INT,
    FOREIGN KEY (user_id) REFERENCES usuarios(id),
    FOREIGN KEY (responsavel_aprovacao) REFERENCES usuarios(id),
    INDEX idx_user (user_id),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabela de Depósitos
CREATE TABLE IF NOT EXISTS depositos (
    id INT PRIMARY KEY AUTO_INCREMENT,
    codigo VARCHAR(50) NOT NULL UNIQUE,
    nome VARCHAR(100) NOT NULL,
    localizacao VARCHAR(200),
    capacidade INT,
    ativo BOOLEAN DEFAULT 1,
    data_criacao TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_codigo (codigo),
    INDEX idx_ativo (ativo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Inserir depósitos operacionais iniciais
INSERT INTO depositos (codigo, nome, localizacao, capacidade) VALUES
('DEP001', 'Depósito Principal', 'Galpão A - Piso 1', 5000),
('DEP002', 'Depósito Secundário', 'Galpão B - Piso 1', 3000),
('DEP003', 'Depósito Frigorífico', 'Galpão C - Piso 2', 2000),
('DEP004', 'Quarentena', 'Galpão A - Piso 2', 1000);

-- Tabela de Recebimento WMS
CREATE TABLE IF NOT EXISTS recebimento_wms (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    data_recebimento DATETIME DEFAULT CURRENT_TIMESTAMP,
    numero_etiqueta VARCHAR(100) NOT NULL,
    deposito_id INT NOT NULL,
    quantidade INT NOT NULL,
    status ENUM('Recebido', 'Processado', 'Cancelado') DEFAULT 'Recebido',
    observacoes VARCHAR(500),
    FOREIGN KEY (user_id) REFERENCES usuarios(id),
    FOREIGN KEY (deposito_id) REFERENCES depositos(id),
    INDEX idx_etiqueta (numero_etiqueta),
    INDEX idx_user (user_id),
    INDEX idx_deposito (deposito_id),
    INDEX idx_data (data_recebimento)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
