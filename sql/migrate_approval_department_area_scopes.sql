CREATE TABLE IF NOT EXISTS approval_department_access_migrations (
    version INT NOT NULL PRIMARY KEY,
    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TEMPORARY TABLE approval_initial_department_scopes (
    user_id INT NOT NULL PRIMARY KEY,
    department_id INT NOT NULL
) ENGINE=InnoDB;

INSERT INTO approval_initial_department_scopes (user_id, department_id)
SELECT u.id, target_department.id
FROM usuarios u
JOIN departamentos target_department
  ON target_department.codigo = CASE
      WHEN u.departamento_id = 3 AND UPPER(COALESCE(u.setor, '')) LIKE '%INJECAO%' THEN 'INJ'
      WHEN u.departamento_id = 3 AND UPPER(COALESCE(u.setor, '')) LIKE '%MONTAGEM%' THEN 'MONT'
      WHEN u.departamento_id = 3
           AND (
               UPPER(COALESCE(u.setor, '')) LIKE '%TRATAMENTO%'
               OR UPPER(COALESCE(u.setor, '')) LIKE '%ACABAMENTO%'
               OR UPPER(COALESCE(u.setor, '')) LIKE '%REVESTIMENTO%'
           ) THEN 'TRAT'
      WHEN u.departamento_id = 12 AND UPPER(COALESCE(u.setor, '')) LIKE '%INJECAO%' THEN 'MAN-INJ'
      WHEN u.departamento_id = 12 AND UPPER(COALESCE(u.setor, '')) LIKE '%MONTAGEM%' THEN 'MAN-MONT'
      WHEN u.departamento_id = 12
           AND (
               UPPER(COALESCE(u.setor, '')) LIKE '%TRATAMENTO%'
               OR UPPER(COALESCE(u.setor, '')) LIKE '%ACABAMENTO%'
               OR UPPER(COALESCE(u.setor, '')) LIKE '%REVESTIMENTO%'
           ) THEN 'MAN-TRAT'
  END
WHERE u.ativo = 1
  AND u.nivel = 4
  AND NOT EXISTS (
      SELECT 1 FROM approval_department_access_migrations WHERE version = 2
  )
  AND (
      (u.departamento_id = 3 AND (
          UPPER(COALESCE(u.setor, '')) LIKE '%INJECAO%'
          OR UPPER(COALESCE(u.setor, '')) LIKE '%MONTAGEM%'
          OR UPPER(COALESCE(u.setor, '')) LIKE '%TRATAMENTO%'
          OR UPPER(COALESCE(u.setor, '')) LIKE '%ACABAMENTO%'
          OR UPPER(COALESCE(u.setor, '')) LIKE '%REVESTIMENTO%'
      ))
      OR (u.departamento_id = 12 AND (
          UPPER(COALESCE(u.setor, '')) LIKE '%INJECAO%'
          OR UPPER(COALESCE(u.setor, '')) LIKE '%MONTAGEM%'
          OR UPPER(COALESCE(u.setor, '')) LIKE '%TRATAMENTO%'
          OR UPPER(COALESCE(u.setor, '')) LIKE '%ACABAMENTO%'
          OR UPPER(COALESCE(u.setor, '')) LIKE '%REVESTIMENTO%'
      ))
  );

START TRANSACTION;

DELETE approvals
FROM approval_user_departments approvals
JOIN approval_initial_department_scopes initial_scope ON initial_scope.user_id = approvals.user_id
WHERE NOT EXISTS (
    SELECT 1 FROM approval_department_access_migrations WHERE version = 2
);

INSERT INTO approval_user_departments (user_id, department_id)
SELECT initial_scope.user_id, initial_scope.department_id
FROM approval_initial_department_scopes initial_scope
WHERE NOT EXISTS (
    SELECT 1 FROM approval_department_access_migrations WHERE version = 2
);

INSERT INTO approval_department_access_migrations (version)
VALUES (2)
ON DUPLICATE KEY UPDATE version = VALUES(version);

COMMIT;

DROP TEMPORARY TABLE approval_initial_department_scopes;
