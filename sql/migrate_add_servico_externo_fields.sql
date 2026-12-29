-- Migração: adiciona colunas necessárias para o formulário de Serviço Externo
-- Rode este script manualmente no phpMyAdmin ou via cliente mysql.
-- Observação: utiliza `ADD COLUMN IF NOT EXISTS` (MySQL 8+). Se estiver em MySQL <8, execute cada checagem manualmente.

ALTER TABLE solicitacoes_servico_externo
  ADD empresa VARCHAR(255) DEFAULT NULL,
  ADD pais VARCHAR(100) DEFAULT NULL,
  ADD estado VARCHAR(100) DEFAULT NULL,
  ADD cidade VARCHAR(255) DEFAULT NULL,
  ADD endereco VARCHAR(512) DEFAULT NULL,
  ADD data_inicio_visita DATE DEFAULT NULL,
  ADD data_fim_visita DATE DEFAULT NULL,
  ADD hora_saida_planejada TIME DEFAULT NULL,
  ADD hora_retorno_planejada TIME DEFAULT NULL,
  ADD transporte VARCHAR(50) DEFAULT NULL,
  ADD transporte_outro VARCHAR(255) DEFAULT NULL,
  ADD reserva_hotel TINYINT DEFAULT NULL,
  ADD hotel_entrada DATE DEFAULT NULL,
  ADD hotel_saida DATE DEFAULT NULL,
  ADD hotel_nome VARCHAR(255) DEFAULT NULL,
  ADD hotel_cidade VARCHAR(255) DEFAULT NULL,
  ADD reserva_carro TINYINT DEFAULT NULL,
  ADD carro_retirada DATE DEFAULT NULL,
  ADD carro_devolucao DATE DEFAULT NULL,
  ADD categoria_veiculo VARCHAR(50) DEFAULT NULL,
  ADD local_retirada VARCHAR(255) DEFAULT NULL;

-- Índices (opcionais) para consultas por user_id e datas
ALTER TABLE solicitacoes_servico_externo
  ADD INDEX idx_servico_user_id (user_id),
  ADD INDEX idx_servico_data_solicitacao (data_solicitacao);

-- Fim da migração
