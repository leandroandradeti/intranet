-- Remanejamento de Níveis de Permissão
-- Antes (4 níveis): 1=User, 2=Supervisor, 3=Admin, 4=Líderes (novos)
-- Depois (5 níveis): 1=User, 2=Funcionário, 3=Líder, 4=Supervisor, 5=Admin

-- Passo 1: Fazer o remanejamento com SQL direto
-- Os supervisores (2) vão para 4
UPDATE usuarios SET nivel = 4 WHERE nivel = 2;

-- Os admins (3) vão para 5
UPDATE usuarios SET nivel = 5 WHERE nivel = 3;

-- Os líderes (4) vão para 3
UPDATE usuarios SET nivel = 3 WHERE nivel = 4;

-- Verificar distribuição dos novos níveis
SELECT 
    CASE nivel
        WHEN 1 THEN 'Usuário'
        WHEN 2 THEN 'Funcionário'
        WHEN 3 THEN 'Líder'
        WHEN 4 THEN 'Supervisor'
        WHEN 5 THEN 'Administrador'
    END as nivel_nome,
    COUNT(*) as total
FROM usuarios
GROUP BY nivel
ORDER BY nivel;

-- Verificar específicos
SELECT id, login, nome, nivel, departamento_id FROM usuarios WHERE nivel IN (3,4,5) ORDER BY nivel DESC, nome;
