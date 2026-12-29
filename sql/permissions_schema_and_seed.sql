-- Permissions schema and initial seed
-- Run on a test/staging DB. Keep backup before applying.

-- 1) Catalog of permissions
CREATE TABLE IF NOT EXISTS permissions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  module VARCHAR(128) NOT NULL,
  action VARCHAR(128) NOT NULL,
  code VARCHAR(255) NOT NULL,
  label VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY ux_permissions_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Roles
CREATE TABLE IF NOT EXISTS roles (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  label VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY ux_roles_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Role -> Permission
CREATE TABLE IF NOT EXISTS role_permissions (
  role_id INT NOT NULL,
  permission_id INT NOT NULL,
  granted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (role_id, permission_id),
  FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) User -> Permission (direct grants)
CREATE TABLE IF NOT EXISTS user_permissions (
  user_id INT NOT NULL,
  permission_id INT NOT NULL,
  granted_by INT DEFAULT NULL,
  granted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, permission_id),
  FOREIGN KEY (user_id) REFERENCES usuarios(id) ON DELETE CASCADE,
  FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5) User -> Role
CREATE TABLE IF NOT EXISTS user_roles (
  user_id INT NOT NULL,
  role_id INT NOT NULL,
  assigned_by INT DEFAULT NULL,
  assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, role_id),
  FOREIGN KEY (user_id) REFERENCES usuarios(id) ON DELETE CASCADE,
  FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6) User role scoped to department (for supervisor mapping)
CREATE TABLE IF NOT EXISTS user_department_roles (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  role_id INT NOT NULL,
  departamento_id INT NOT NULL,
  assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES usuarios(id) ON DELETE CASCADE,
  FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  FOREIGN KEY (departamento_id) REFERENCES departamentos(id) ON DELETE CASCADE,
  UNIQUE KEY ux_user_dept_role (user_id, role_id, departamento_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==================================================================
-- Seed: populate permissions and basic roles. Adjust as needed.
-- ==================================================================

-- Permissions seed (examples taken from current UI)
INSERT IGNORE INTO permissions (module, action, code, label) VALUES
('horas_extras','access','horas_extras.access','Acessar Horas Extras'),
('horas_extras','view','horas_extras.view','Visualizar Horas Extras'),
('horas_extras','create','horas_extras.create','Criar Horas Extras'),
('horas_extras','edit','horas_extras.edit','Editar Horas Extras'),
('horas_extras','delete','horas_extras.delete','Excluir Horas Extras'),
('horas_extras','approve','horas_extras.approve','Aprovar Horas Extras'),
('horas_extras','cancel','horas_extras.cancel','Cancelar Horas Extras'),
('horas_extras','export','horas_extras.export','Exportar Horas Extras'),

('justificativa','access','justificativa.access','Acessar Justificativa'),
('justificativa','view','justificativa.view','Visualizar Justificativa'),
('justificativa','create','justificativa.create','Criar Justificativa'),
('justificativa','edit','justificativa.edit','Editar Justificativa'),
('justificativa','delete','justificativa.delete','Excluir Justificativa'),
('justificativa','approve','justificativa.approve','Aprovar Justificativa'),
('justificativa','reject','justificativa.reject','Rejeitar Justificativa'),

('troca_turno','access','troca_turno.access','Acessar Troca de Turno'),
('troca_turno','view','troca_turno.view','Visualizar Troca de Turno'),
('troca_turno','create','troca_turno.create','Criar Troca de Turno'),
('troca_turno','edit','troca_turno.edit','Editar Troca de Turno'),
('troca_turno','delete','troca_turno.delete','Excluir Troca de Turno'),
('troca_turno','approve','troca_turno.approve','Aprovar Troca de Turno'),
('troca_turno','reject','troca_turno.reject','Rejeitar Troca de Turno'),

('servico_externo','access','servico_externo.access','Acessar Serviço Externo'),
('servico_externo','view','servico_externo.view','Visualizar Serviço Externo'),
('servico_externo','create','servico_externo.create','Criar Serviço Externo'),
('servico_externo','edit','servico_externo.edit','Editar Serviço Externo'),
('servico_externo','delete','servico_externo.delete','Excluir Serviço Externo'),
('servico_externo','approve','servico_externo.approve','Aprovar/Rejeitar Serviço Externo'),

('consultar','access','consultar.access','Acessar Consulta'),

('central','access','central.access','Acessar Central de Aprovações'),
('central','approve_horas','central.approve_horas','Aprovar Horas Extras na Central'),
('central','approve_justificativa','central.approve_justificativa','Aprovar Justificativas na Central'),
('central','approve_troca','central.approve_troca','Aprovar Trocas na Central'),
('central','approve_servico','central.approve_servico','Aprovar Serviços na Central'),
('central','reject','central.reject','Rejeitar Solicitações na Central'),
('central','bulk_approve','central.bulk_approve','Aprovação em Lote na Central');

-- Roles seed
INSERT IGNORE INTO roles (name,label) VALUES
('admin','Administrador'),
('supervisor','Supervisor'),
('rh','Recursos Humanos'),
('central','Central de Aprovações');

-- Example role_permissions assignments (adjust per policy)
-- Grant all central permissions to 'central' role
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.module = 'central' WHERE r.name = 'central'
ON DUPLICATE KEY UPDATE granted_at = granted_at;

-- Grant admin role all permissions
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON 1=1 WHERE r.name = 'admin'
ON DUPLICATE KEY UPDATE granted_at = granted_at;

-- Grant supervisor role relevant approve permissions
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.action IN ('approve') WHERE r.name = 'supervisor'
ON DUPLICATE KEY UPDATE granted_at = granted_at;

-- Grant rh role a subset
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.module IN ('horas_extras','justificativa','troca_turno','servico_externo') AND p.action IN ('approve') WHERE r.name = 'rh'
ON DUPLICATE KEY UPDATE granted_at = granted_at;

-- End of seed
