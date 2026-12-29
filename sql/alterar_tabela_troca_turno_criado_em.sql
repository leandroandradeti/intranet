-- ==========================================================================
-- SCRIPT: Alterar tabela troca_turno para suportar criado_em (NOW())
-- Execute no PHPMyAdmin na base de dados "intranet".
--
-- Se a coluna já existir, o script não fará alterações.
-- ==========================================================================

ALTER TABLE troca_turno
ADD COLUMN IF NOT EXISTS criado_em DATETIME NULL AFTER status;

