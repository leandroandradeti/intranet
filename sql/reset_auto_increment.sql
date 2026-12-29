-- SQL Reset Instructions
-- IMPORTANT: BACKUP your database before running any destructive commands.
-- This file contains statements to truncate tables (remove all rows) and reset AUTO_INCREMENT.
-- Only run TRUNCATE if you are sure you want to delete existing solicitations.

-- Example: truncate and reset for each module table
-- TRUNCATE TABLE `solicitacoes_horas_extras`;
-- ALTER TABLE `solicitacoes_horas_extras` AUTO_INCREMENT = 1;

-- TRUNCATE TABLE `troca_turno`;
-- ALTER TABLE `troca_turno` AUTO_INCREMENT = 1;

-- TRUNCATE TABLE `justificativas_falta`;
-- ALTER TABLE `justificativas_falta` AUTO_INCREMENT = 1;

-- TRUNCATE TABLE `solicitacoes_servico_externo`;
-- ALTER TABLE `solicitacoes_servico_externo` AUTO_INCREMENT = 1;

-- If you DO NOT want to delete rows, but want to ensure AUTO_INCREMENT starts after the current max(id), run these for each table:
-- ALTER TABLE `solicitacoes_horas_extras` AUTO_INCREMENT = (SELECT COALESCE(MAX(id),0) + 1 FROM `solicitacoes_horas_extras`);
-- Note: MySQL does not allow subqueries directly in ALTER TABLE on some versions. Instead compute the next value in a client and run ALTER TABLE with that value.

-- Safe procedure (recommended):
-- 1) Backup DB (use provided batch or mysqldump).
-- 2) If removing all rows: run the TRUNCATE + ALTER statements above.
-- 3) If keeping rows but resetting to a new base (dangerous): create a mapping and migrate carefully with foreign key updates.

-- Do NOT run these without explicit confirmation.
