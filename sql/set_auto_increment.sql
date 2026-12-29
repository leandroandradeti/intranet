-- Computed AUTO_INCREMENT resets for solicitation tables
-- Run AFTER taking a full backup.
-- Replace the numbers with the actual values computed from the database if you prefer to verify first.

ALTER TABLE `solicitacoes_horas_extras` AUTO_INCREMENT = 1; -- will be replaced with computed value
ALTER TABLE `troca_turno` AUTO_INCREMENT = 1;
ALTER TABLE `justificativas_falta` AUTO_INCREMENT = 1;
ALTER TABLE `solicitacoes_servico_externo` AUTO_INCREMENT = 1;

-- Note: The script currently sets 1 as placeholder. Prefer to compute MAX(id)+1 per table and update these values.
-- Example manual flow (MySQL client):
-- SELECT @v := COALESCE(MAX(id),0) + 1 FROM solicitacoes_horas_extras; ALTER TABLE solicitacoes_horas_extras AUTO_INCREMENT = @v;

-- Use with caution. Do not run without verifying backup.
