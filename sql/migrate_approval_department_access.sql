CREATE TABLE IF NOT EXISTS approval_user_department_settings (
    user_id INT NOT NULL PRIMARY KEY,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS approval_user_departments (
    user_id INT NOT NULL,
    department_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, department_id),
    KEY idx_approval_user_departments_department (department_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS approval_department_access_migrations (
    version INT NOT NULL PRIMARY KEY,
    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

START TRANSACTION;

INSERT INTO approval_user_department_settings (user_id)
SELECT u.id
FROM usuarios u
WHERE u.ativo = 1
  AND u.nivel = 4
  AND NOT EXISTS (
      SELECT 1 FROM approval_department_access_migrations WHERE version = 1
  );

INSERT INTO approval_user_departments (user_id, department_id)
SELECT u.id,
       CASE
           WHEN UPPER(TRIM(COALESCE(u.setor, ''))) = 'RH'
             OR LOWER(COALESCE(u.setor, '')) LIKE '%recursos humanos%'
             OR LOWER(COALESCE(d.nome, '')) LIKE '%recursos humanos%'
           THEN rh.id
           ELSE u.departamento_id
       END
FROM usuarios u
LEFT JOIN departamentos d ON d.id = u.departamento_id
LEFT JOIN departamentos rh ON UPPER(rh.codigo) = 'RH'
WHERE u.ativo = 1
  AND u.nivel = 4
  AND NOT EXISTS (
      SELECT 1 FROM approval_department_access_migrations WHERE version = 1
  )
  AND CASE
          WHEN UPPER(TRIM(COALESCE(u.setor, ''))) = 'RH'
            OR LOWER(COALESCE(u.setor, '')) LIKE '%recursos humanos%'
            OR LOWER(COALESCE(d.nome, '')) LIKE '%recursos humanos%'
          THEN rh.id
          ELSE u.departamento_id
      END IS NOT NULL;

INSERT INTO approval_department_access_migrations (version)
VALUES (1)
ON DUPLICATE KEY UPDATE version = VALUES(version);

COMMIT;
