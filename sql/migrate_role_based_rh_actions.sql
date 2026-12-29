START TRANSACTION;

UPDATE usuarios
SET permissions = JSON_OBJECT(
    'horas_extras', JSON_OBJECT('access', '1', 'create', '1'),
    'justificativa', JSON_OBJECT('access', '1', 'create', '1'),
    'troca_turno', JSON_OBJECT('access', '1', 'create', '1'),
    'servico_externo', JSON_OBJECT('access', '1', 'create', '1'),
    'consultar', JSON_OBJECT('access', '1'),
    'central', JSON_OBJECT('access', '0')
)
WHERE matricula = '26197';

UPDATE usuarios
SET permissions = JSON_OBJECT(
    'horas_extras', JSON_OBJECT('access', '1'),
    'justificativa', JSON_OBJECT('access', '1'),
    'troca_turno', JSON_OBJECT('access', '1'),
    'servico_externo', JSON_OBJECT('access', '1'),
    'consultar', JSON_OBJECT('access', '1'),
    'central', JSON_OBJECT('access', '0')
)
WHERE matricula = '26040';

COMMIT;
