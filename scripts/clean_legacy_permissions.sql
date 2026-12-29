-- Script para limpar permissões legadas no campo usuarios.permissions.
-- Use no MySQL do XAMPP em seu banco de dados `intranet`.

-- Remover a ação finalize de servico_externo em JSON válido.
UPDATE usuarios
SET permissions = JSON_REMOVE(permissions, '$.servico_externo.finalize')
WHERE JSON_VALID(permissions)
  AND JSON_EXTRACT(permissions, '$.servico_externo.finalize') IS NOT NULL;

-- Backup rápido de permissões com finalize ainda presentes, caso queira revisar.
SELECT id, login, permissions
FROM usuarios
WHERE permissions LIKE '%"finalize"%';

-- Se seu campo permissions não for JSON estrito, remova ocorrências textuais.
UPDATE usuarios
SET permissions = REPLACE(REPLACE(permissions, '"finalize":"1",', ''), ',"finalize":"1"', '')
WHERE permissions LIKE '%"finalize":"1"%';

-- Verifique novamente.
SELECT id, login, permissions
FROM usuarios
WHERE permissions LIKE '%"finalize"%';
