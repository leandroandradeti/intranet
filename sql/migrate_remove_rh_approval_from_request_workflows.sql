-- Run once during deployment to clear requests that are still waiting for the
-- removed RH step. Review affected records before running this migration.
--
-- SELECT id, status, lanche, taxi
-- FROM solicitacoes_horas_extras
-- WHERE status IN ('pendente_rh', 'aprovado_supervisor');
--
-- SELECT id, status
-- FROM justificativas_falta
-- WHERE status IN ('pendente_rh', 'aprovado_supervisor');
--
-- SELECT id, status
-- FROM solicitacoes_servico_externo
-- WHERE LOWER(TRIM(status)) IN ('pendente_rh', 'aprovado_supervisor');

START TRANSACTION;

UPDATE solicitacoes_horas_extras
SET status = CASE
    WHEN COALESCE(lanche, 0) <> 0 OR COALESCE(taxi, 0) <> 0 THEN 'pendente_administrativo'
    ELSE 'aprovado_rh'
END
WHERE status IN ('pendente_rh', 'aprovado_supervisor');

UPDATE justificativas_falta
SET status = 'aprovado_rh'
WHERE status IN ('pendente_rh', 'aprovado_supervisor');

UPDATE solicitacoes_servico_externo
SET status = 'aprovado_rh'
WHERE LOWER(TRIM(status)) IN ('pendente_rh', 'aprovado_supervisor');

COMMIT;
