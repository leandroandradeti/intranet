-- Execute apenas se preferir aplicar a migração antes do sincronizador.
ALTER TABLE usuarios ADD COLUMN cpf VARCHAR(11) DEFAULT NULL;
ALTER TABLE usuarios ADD INDEX idx_usuarios_cpf (cpf);