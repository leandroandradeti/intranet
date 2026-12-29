CREATE TABLE IF NOT EXISTS approval_user_stages (
    user_id INT NOT NULL,
    stage VARCHAR(30) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, stage),
    KEY idx_approval_user_stages_stage (stage)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS approval_department_access_migrations (
    version INT NOT NULL PRIMARY KEY,
    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

START TRANSACTION;

UPDATE usuarios u
SET u.permissions = '{}'
WHERE u.ativo = 1
  AND u.nivel IN (4, 5, 6, 7)
  AND (u.permissions IS NULL OR JSON_VALID(u.permissions) = 0)
  AND NOT EXISTS (
      SELECT 1 FROM approval_department_access_migrations WHERE version = 3
  );

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.horas_extras', JSON_OBJECT())
WHERE u.ativo = 1 AND u.nivel IN (4, 5, 6, 7)
  AND COALESCE(JSON_TYPE(JSON_EXTRACT(u.permissions, '$.horas_extras')), '') <> 'OBJECT'
  AND NOT EXISTS (SELECT 1 FROM approval_department_access_migrations WHERE version = 3);

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.justificativa', JSON_OBJECT())
WHERE u.ativo = 1 AND u.nivel IN (4, 5, 6, 7)
  AND COALESCE(JSON_TYPE(JSON_EXTRACT(u.permissions, '$.justificativa')), '') <> 'OBJECT'
  AND NOT EXISTS (SELECT 1 FROM approval_department_access_migrations WHERE version = 3);

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.troca_turno', JSON_OBJECT())
WHERE u.ativo = 1 AND u.nivel IN (4, 5, 6, 7)
  AND COALESCE(JSON_TYPE(JSON_EXTRACT(u.permissions, '$.troca_turno')), '') <> 'OBJECT'
  AND NOT EXISTS (SELECT 1 FROM approval_department_access_migrations WHERE version = 3);

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.servico_externo', JSON_OBJECT())
WHERE u.ativo = 1 AND u.nivel IN (4, 5, 6, 7)
  AND COALESCE(JSON_TYPE(JSON_EXTRACT(u.permissions, '$.servico_externo')), '') <> 'OBJECT'
  AND NOT EXISTS (SELECT 1 FROM approval_department_access_migrations WHERE version = 3);

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.central', JSON_OBJECT())
WHERE u.ativo = 1 AND u.nivel IN (4, 5, 6, 7)
  AND COALESCE(JSON_TYPE(JSON_EXTRACT(u.permissions, '$.central')), '') <> 'OBJECT'
  AND NOT EXISTS (SELECT 1 FROM approval_department_access_migrations WHERE version = 3);

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.relatorios', JSON_OBJECT())
WHERE u.ativo = 1 AND u.nivel IN (4, 5, 6, 7)
  AND COALESCE(JSON_TYPE(JSON_EXTRACT(u.permissions, '$.relatorios')), '') <> 'OBJECT'
  AND NOT EXISTS (SELECT 1 FROM approval_department_access_migrations WHERE version = 3);

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.admin_users', JSON_OBJECT())
WHERE u.ativo = 1 AND u.nivel IN (4, 5, 6, 7)
  AND COALESCE(JSON_TYPE(JSON_EXTRACT(u.permissions, '$.admin_users')), '') <> 'OBJECT'
  AND NOT EXISTS (SELECT 1 FROM approval_department_access_migrations WHERE version = 3);

UPDATE usuarios u
SET u.permissions = JSON_SET(
    u.permissions,
    '$.horas_extras.approve', IF(JSON_CONTAINS_PATH(u.permissions, 'one', '$.horas_extras.approve'), JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.horas_extras.approve')), '1'),
    '$.justificativa.approve', IF(JSON_CONTAINS_PATH(u.permissions, 'one', '$.justificativa.approve'), JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.justificativa.approve')), '1'),
    '$.troca_turno.approve', IF(JSON_CONTAINS_PATH(u.permissions, 'one', '$.troca_turno.approve'), JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.troca_turno.approve')), '1'),
    '$.servico_externo.approve', IF(JSON_CONTAINS_PATH(u.permissions, 'one', '$.servico_externo.approve'), JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.servico_externo.approve')), '1'),
    '$.central.access', IF(JSON_CONTAINS_PATH(u.permissions, 'one', '$.central.access'), JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.central.access')), '1'),
    '$.relatorios.access', IF(JSON_CONTAINS_PATH(u.permissions, 'one', '$.relatorios.access'), JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.relatorios.access')), '1'),
    '$.admin_users.access', IF(JSON_CONTAINS_PATH(u.permissions, 'one', '$.admin_users.access'), JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.admin_users.access')), IF(u.nivel = 5, '1', '0'))
)
WHERE u.ativo = 1
  AND u.nivel IN (4, 5, 6, 7)
  AND NOT EXISTS (
      SELECT 1 FROM approval_department_access_migrations WHERE version = 3
  );

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.horas_extras.approve', JSON_UNQUOTE(JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.horas_extras.approve'))))
WHERE JSON_TYPE(JSON_EXTRACT(u.permissions, '$.horas_extras.approve')) = 'STRING'
  AND JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.horas_extras.approve')) IN ('"1"', '"0"');

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.justificativa.approve', JSON_UNQUOTE(JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.justificativa.approve'))))
WHERE JSON_TYPE(JSON_EXTRACT(u.permissions, '$.justificativa.approve')) = 'STRING'
  AND JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.justificativa.approve')) IN ('"1"', '"0"');

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.troca_turno.approve', JSON_UNQUOTE(JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.troca_turno.approve'))))
WHERE JSON_TYPE(JSON_EXTRACT(u.permissions, '$.troca_turno.approve')) = 'STRING'
  AND JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.troca_turno.approve')) IN ('"1"', '"0"');

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.servico_externo.approve', JSON_UNQUOTE(JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.servico_externo.approve'))))
WHERE JSON_TYPE(JSON_EXTRACT(u.permissions, '$.servico_externo.approve')) = 'STRING'
  AND JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.servico_externo.approve')) IN ('"1"', '"0"');

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.central.access', JSON_UNQUOTE(JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.central.access'))))
WHERE JSON_TYPE(JSON_EXTRACT(u.permissions, '$.central.access')) = 'STRING'
  AND JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.central.access')) IN ('"1"', '"0"');

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.relatorios.access', JSON_UNQUOTE(JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.relatorios.access'))))
WHERE JSON_TYPE(JSON_EXTRACT(u.permissions, '$.relatorios.access')) = 'STRING'
  AND JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.relatorios.access')) IN ('"1"', '"0"');

UPDATE usuarios u
SET u.permissions = JSON_SET(u.permissions, '$.admin_users.access', JSON_UNQUOTE(JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.admin_users.access'))))
WHERE JSON_TYPE(JSON_EXTRACT(u.permissions, '$.admin_users.access')) = 'STRING'
  AND JSON_UNQUOTE(JSON_EXTRACT(u.permissions, '$.admin_users.access')) IN ('"1"', '"0"');

INSERT IGNORE INTO approval_user_stages (user_id, stage)
SELECT u.id, 'supervisor'
FROM usuarios u
WHERE u.ativo = 1
  AND u.nivel = 4
  AND NOT EXISTS (
      SELECT 1 FROM approval_department_access_migrations WHERE version = 3
  );

INSERT IGNORE INTO approval_user_stages (user_id, stage)
SELECT u.id, 'administrativo'
FROM usuarios u
WHERE u.ativo = 1
  AND (u.nivel = 7 OR u.nivel = 5)
  AND NOT EXISTS (
      SELECT 1 FROM approval_department_access_migrations WHERE version = 3
  );

INSERT IGNORE INTO approval_user_stages (user_id, stage)
SELECT u.id, stages.stage
FROM usuarios u
CROSS JOIN (
    SELECT 'supervisor' AS stage
    UNION ALL SELECT 'administrativo'
) AS stages
WHERE u.ativo = 1
  AND u.nivel = 5
  AND NOT EXISTS (
      SELECT 1 FROM approval_department_access_migrations WHERE version = 3
  );

INSERT IGNORE INTO approval_user_department_settings (user_id)
SELECT u.id
FROM usuarios u
WHERE u.ativo = 1
  AND u.nivel = 5
  AND NOT EXISTS (
      SELECT 1 FROM approval_department_access_migrations WHERE version = 3
  );

INSERT IGNORE INTO approval_user_departments (user_id, department_id)
SELECT u.id, d.id
FROM usuarios u
CROSS JOIN departamentos d
WHERE u.ativo = 1
  AND u.nivel = 5
  AND NOT EXISTS (
      SELECT 1 FROM approval_department_access_migrations WHERE version = 3
  );

INSERT INTO approval_department_access_migrations (version)
VALUES (3)
ON DUPLICATE KEY UPDATE version = VALUES(version);

COMMIT;
