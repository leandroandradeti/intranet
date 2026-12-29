-- Compute MAX(id)+1 and set AUTO_INCREMENT for solicitation tables
-- Run this AFTER creating a full backup (use backup.bat).
-- Usage (Windows cmd):
--   mysql -u root intranet < sql\compute_and_set_auto_increment.sql

-- For each table below we compute the next id and apply ALTER TABLE dynamically.
SET @db := DATABASE();

-- solicitacoes_horas_extras
SELECT @v := COALESCE(MAX(id), 0) + 1 FROM solicitacoes_horas_extras;
SET @s = CONCAT('ALTER TABLE `solicitacoes_horas_extras` AUTO_INCREMENT = ', @v);
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- troca_turno
SELECT @v := COALESCE(MAX(id), 0) + 1 FROM troca_turno;
SET @s = CONCAT('ALTER TABLE `troca_turno` AUTO_INCREMENT = ', @v);
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- justificativas_falta
SELECT @v := COALESCE(MAX(id), 0) + 1 FROM justificativas_falta;
SET @s = CONCAT('ALTER TABLE `justificativas_falta` AUTO_INCREMENT = ', @v);
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- solicitacoes_servico_externo
SELECT @v := COALESCE(MAX(id), 0) + 1 FROM solicitacoes_servico_externo;
SET @s = CONCAT('ALTER TABLE `solicitacoes_servico_externo` AUTO_INCREMENT = ', @v);
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Optional: recompute for log_aprovacoes if you rely on its id sequence
-- SELECT @v := COALESCE(MAX(id), 0) + 1 FROM log_aprovacoes;
-- SET @s = CONCAT('ALTER TABLE `log_aprovacoes` AUTO_INCREMENT = ', @v);
-- PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'done' AS status;
