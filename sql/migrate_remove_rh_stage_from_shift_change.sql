-- Run once during deployment to remove the obsolete RH approval stage from
-- shift-change requests and approver assignments. Review affected records first.
--
-- SELECT id, status
-- FROM troca_turno
-- WHERE status = 'aprovado_supervisor';
--
-- SELECT user_id, stage
-- FROM approval_user_stages
-- WHERE stage = 'rh';

START TRANSACTION;

UPDATE troca_turno
SET status = 'aprovado_rh'
WHERE status = 'aprovado_supervisor';

DELETE FROM approval_user_stages
WHERE stage = 'rh';

COMMIT;
