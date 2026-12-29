SET NAMES utf8mb4;
START TRANSACTION;

SET @logistics_id = (SELECT id FROM departamentos WHERE codigo = 'LOG' LIMIT 1);

DELETE FROM approval_user_departments
WHERE department_id = @logistics_id
  AND NOT EXISTS (
      SELECT 1 FROM usuarios WHERE departamento_id = @logistics_id
  );

DELETE FROM supervisores_departamento
WHERE departamento_id = @logistics_id
  AND NOT EXISTS (
      SELECT 1 FROM usuarios WHERE departamento_id = @logistics_id
  );

UPDATE departamentos
SET ativo = 0
WHERE id = @logistics_id
  AND NOT EXISTS (
      SELECT 1 FROM usuarios WHERE departamento_id = @logistics_id
  );

COMMIT;
