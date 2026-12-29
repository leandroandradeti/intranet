-- ============================================================================
-- SCRIPT: Criar tabela de Troca de Turno
-- ============================================================================

CREATE TABLE IF NOT EXISTS troca_turno (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,

    user_id BIGINT DEFAULT NULL,
    matricula VARCHAR(30),
    nome VARCHAR(150),

    departamento_id BIGINT,
    setor_id BIGINT,

    turno_atual VARCHAR(50),
    novo_turno VARCHAR(50),

    tipo_troca ENUM(
        'pontual',
        'temporaria',
        'definitiva'
    ),

    data_troca DATE NULL,

    data_inicio DATE NULL,
    data_fim DATE NULL,

    utiliza_fretado BOOLEAN DEFAULT FALSE,

    status ENUM(
        'pendente',
        'aprovado_supervisor',
        'aprovado_rh',
        'rejeitado'
    ) DEFAULT 'pendente',

    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

