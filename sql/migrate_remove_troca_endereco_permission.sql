START TRANSACTION;

UPDATE usuarios
SET permissions = JSON_REMOVE(permissions, '$.troca_endereco')
WHERE JSON_VALID(permissions) = 1
  AND JSON_CONTAINS_PATH(permissions, 'one', '$.troca_endereco') = 1;

COMMIT;
