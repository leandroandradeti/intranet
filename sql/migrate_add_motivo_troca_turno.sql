-- Migração: adiciona coluna 'motivo' à tabela troca_turno
-- Rode este script no phpMyAdmin ou via cliente mysql.

ALTER TABLE troca_turno
  ADD motivo TEXT DEFAULT NULL;

-- Fim da migração
