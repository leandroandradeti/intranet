USE intranet;
UPDATE usuarios SET permissions = '{"horas_extras":{"access":"1","view":"1"},"justificativa":{"access":"1","view":"1"},"troca_turno":{"access":"1","view":"1"},"servico_externo":{"access":"1","view":"1"},"consultar":{"access":"1"},"central":{"access":"0"}}' WHERE permissions IS NULL OR permissions = '' OR permissions = 'null';
