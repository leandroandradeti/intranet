SET NAMES utf8mb4;
START TRANSACTION;

INSERT INTO departamentos (codigo, nome, ativo)
SELECT 'LOG-REC', 'Recebimento', 1
WHERE NOT EXISTS (
    SELECT 1 FROM departamentos
    WHERE codigo = 'LOG-REC' OR LOWER(nome) = 'recebimento'
);

INSERT INTO departamentos (codigo, nome, ativo)
SELECT 'LOG-EXP', 'Expedição', 1
WHERE NOT EXISTS (
    SELECT 1 FROM departamentos
    WHERE codigo = 'LOG-EXP' OR LOWER(nome) IN ('expedicao', 'expedição')
);

SET @logistics_id = (SELECT id FROM departamentos WHERE codigo = 'LOG' LIMIT 1);
SET @receiving_id = (SELECT id FROM departamentos WHERE codigo = 'LOG-REC' OR LOWER(nome) = 'recebimento' LIMIT 1);
SET @expedition_id = (SELECT id FROM departamentos WHERE codigo = 'LOG-EXP' OR LOWER(nome) IN ('expedicao', 'expedição') LIMIT 1);

UPDATE usuarios
SET departamento_id = @receiving_id
WHERE departamento_id = @logistics_id
  AND (
      UPPER(COALESCE(cargo, '')) LIKE '%RECEBIMENTO%'
      OR UPPER(TRIM(COALESCE(setor, ''))) LIKE '% - R'
  );

UPDATE usuarios
SET departamento_id = @expedition_id
WHERE departamento_id = @logistics_id
  AND (
      UPPER(COALESCE(cargo, '')) LIKE '%EXPEDICAO%'
      OR UPPER(TRIM(COALESCE(setor, ''))) LIKE '% - L'
  );

UPDATE approval_user_departments aud
JOIN usuarios u ON u.id = aud.user_id
SET aud.department_id = CASE
    WHEN UPPER(TRIM(COALESCE(u.setor, ''))) LIKE '% - R' THEN @receiving_id
    WHEN UPPER(TRIM(COALESCE(u.setor, ''))) LIKE '% - L' THEN @expedition_id
    ELSE aud.department_id
END
WHERE aud.department_id = @logistics_id
  AND (
      UPPER(TRIM(COALESCE(u.setor, ''))) LIKE '% - R'
      OR UPPER(TRIM(COALESCE(u.setor, ''))) LIKE '% - L'
  );

UPDATE supervisores_departamento sd
JOIN usuarios u ON u.id = sd.supervisor_id
SET sd.departamento_id = CASE
    WHEN UPPER(TRIM(COALESCE(u.setor, ''))) LIKE '% - R' THEN @receiving_id
    WHEN UPPER(TRIM(COALESCE(u.setor, ''))) LIKE '% - L' THEN @expedition_id
    ELSE sd.departamento_id
END
WHERE sd.departamento_id = @logistics_id
  AND (
      UPPER(TRIM(COALESCE(u.setor, ''))) LIKE '% - R'
      OR UPPER(TRIM(COALESCE(u.setor, ''))) LIKE '% - L'
  );

COMMIT;
