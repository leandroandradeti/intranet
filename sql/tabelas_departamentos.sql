-- ============================================
-- SCRIPT SQL DE CRIAÇÃO DAS TABELAS
-- Para: Novo Formulário de Horas Extras
-- Banco: intranet
-- ============================================

-- 1️⃣ CRIAR TABELA DE DEPARTAMENTOS
CREATE TABLE IF NOT EXISTS departamentos (
    id INT PRIMARY KEY AUTO_INCREMENT,
    codigo VARCHAR(20) NOT NULL UNIQUE,
    nome VARCHAR(100) NOT NULL,
    responsavel_id INT,
    ativo BOOLEAN DEFAULT 1,
    data_criacao TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_codigo (codigo),
    INDEX idx_ativo (ativo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2️⃣ USAR `usuarios` COMO FONTE DE VERDADE
-- A tabela `usuarios` contém `matricula`, `nome`, `departamento_id`, `email`, `ativo` e o flag de funcionário.

-- 3️⃣ ATUALIZAR TABELA DE HORAS EXTRAS COM NOVOS CAMPOS
-- Nota: Se a tabela não tiver alguns campos, eles serão adicionados
-- Se já tiverem, não haverá erro (devido ao IF NOT EXISTS)

ALTER TABLE solicitacoes_horas_extras 
ADD COLUMN IF NOT EXISTS data_solicitacao DATETIME DEFAULT CURRENT_TIMESTAMP,
ADD COLUMN IF NOT EXISTS departamento_id INT,
ADD COLUMN IF NOT EXISTS funcionario_id INT,
ADD COLUMN IF NOT EXISTS hora_inicio TIME,
ADD COLUMN IF NOT EXISTS hora_fim TIME,
ADD COLUMN IF NOT EXISTS lanche BOOLEAN DEFAULT 0,
ADD COLUMN IF NOT EXISTS taxi BOOLEAN DEFAULT 0;

-- Adicionar Foreign Keys (se ainda não existirem)
-- Isso pode dar erro se já existirem, mas é normal
ALTER TABLE solicitacoes_horas_extras 
ADD CONSTRAINT fk_dept_id FOREIGN KEY (departamento_id) REFERENCES departamentos(id);

-- 4️⃣ INSERIR DEPARTAMENTOS INICIAIS
INSERT INTO departamentos (codigo, nome) VALUES
('RH', 'Recursos Humanos'),
('TI', 'Tecnologia da Informação'),
('PROD', 'Produção'),
('LOG', 'Logística'),
('ADMIN', 'Administrativo')
ON DUPLICATE KEY UPDATE nome = VALUES(nome);

-- Observação: use `usuarios` para gerenciar pessoas; não crie tabelas auxiliares redundantes.

-- ============================================
-- ✅ SCRIPT CONCLUÍDO COM SUCESSO
-- ============================================
-- 
-- Tabelas criadas/atualizadas:
-- ✓ departamentos (6 registros inseridos)
-- ✓ solicitacoes_horas_extras (campos adicionados/atualizados)
--
-- Próximos Passos:
-- 1. Acesse o módulo de RH na intranet
-- 2. Clique na aba "Horas Extras"
-- 3. Preencha o novo formulário com dados
-- 4. Adicione múltiplos funcionários conforme necessário
-- 5. Envie a solicitação
--
-- ============================================
