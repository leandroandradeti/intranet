ALTER TABLE justificativas_falta
    MODIFY COLUMN status ENUM(
        'Pendente',
        'Aprovado',
        'Rejeitado',
        'pendente_supervisor',
        'pendente_rh',
        'aprovado_rh',
        'rejeitado'
    ) DEFAULT 'pendente_supervisor';