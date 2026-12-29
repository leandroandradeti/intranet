CREATE TABLE IF NOT EXISTS paises (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(120) NOT NULL,
    nome_exibicao VARCHAR(120) NOT NULL,
    codigo_iso2 CHAR(2) DEFAULT NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_paises_nome (nome),
    INDEX idx_paises_ativo_nome (ativo, nome_exibicao)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS estados (
    id INT AUTO_INCREMENT PRIMARY KEY,
    pais_id INT NOT NULL,
    nome VARCHAR(150) NOT NULL,
    nome_exibicao VARCHAR(150) NOT NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_estados_pais_nome (pais_id, nome),
    INDEX idx_estados_pais (pais_id),
    CONSTRAINT fk_estados_pais FOREIGN KEY (pais_id) REFERENCES paises(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cidades (
    id INT AUTO_INCREMENT PRIMARY KEY,
    estado_id INT NOT NULL,
    nome VARCHAR(180) NOT NULL,
    nome_exibicao VARCHAR(180) NOT NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_cidades_estado_nome (estado_id, nome),
    INDEX idx_cidades_estado (estado_id),
    CONSTRAINT fk_cidades_estado FOREIGN KEY (estado_id) REFERENCES estados(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO paises (nome, nome_exibicao, codigo_iso2) VALUES
('Brazil', 'Brasil', 'BR'),
('Saudi Arabia', 'Arábia Saudita', 'SA'),
('United States', 'Estados Unidos', 'US'),
('United Kingdom', 'Reino Unido', 'GB'),
('United Arab Emirates', 'Emirados Árabes Unidos', 'AE'),
('Argentina', 'Argentina', 'AR'),
('Chile', 'Chile', 'CL'),
('China', 'China', 'CN'),
('France', 'França', 'FR'),
('Germany', 'Alemanha', 'DE'),
('India', 'Índia', 'IN'),
('Italy', 'Itália', 'IT'),
('Japan', 'Japão', 'JP'),
('Mexico', 'México', 'MX'),
('Portugal', 'Portugal', 'PT'),
('Spain', 'Espanha', 'ES'),
('Switzerland', 'Suíça', 'CH')
ON DUPLICATE KEY UPDATE nome_exibicao = VALUES(nome_exibicao), codigo_iso2 = VALUES(codigo_iso2);

INSERT INTO estados (pais_id, nome, nome_exibicao)
SELECT p.id, x.nome, x.nome_exibicao
FROM paises p
JOIN (
    SELECT 'Brazil' AS pais, 'São Paulo' AS nome, 'São Paulo' AS nome_exibicao UNION ALL
    SELECT 'Brazil', 'Rio de Janeiro', 'Rio de Janeiro' UNION ALL
    SELECT 'Brazil', 'Minas Gerais', 'Minas Gerais' UNION ALL
    SELECT 'Brazil', 'Paraná', 'Paraná' UNION ALL
    SELECT 'Saudi Arabia', 'Riyadh', 'Riad' UNION ALL
    SELECT 'Saudi Arabia', 'Makkah', 'Meca' UNION ALL
    SELECT 'Saudi Arabia', 'Madinah', 'Medina' UNION ALL
    SELECT 'Saudi Arabia', 'Eastern Province', 'Província Oriental' UNION ALL
    SELECT 'Saudi Arabia', 'Asir', 'Asir' UNION ALL
    SELECT 'Saudi Arabia', 'Tabuk', 'Tabuk' UNION ALL
    SELECT 'Saudi Arabia', 'Jizan', 'Jizã' UNION ALL
    SELECT 'Saudi Arabia', 'Najran', 'Najrã' UNION ALL
    SELECT 'United States', 'California', 'Califórnia' UNION ALL
    SELECT 'United States', 'Florida', 'Flórida' UNION ALL
    SELECT 'United States', 'New York', 'Nova York'
) x ON x.pais = p.nome
ON DUPLICATE KEY UPDATE nome_exibicao = VALUES(nome_exibicao);

INSERT INTO estados (pais_id, nome, nome_exibicao)
SELECT p.id, 'Não se aplica', 'Não se aplica'
FROM paises p
LEFT JOIN estados e ON e.pais_id = p.id
WHERE e.id IS NULL
ON DUPLICATE KEY UPDATE nome_exibicao = VALUES(nome_exibicao);

INSERT INTO cidades (estado_id, nome, nome_exibicao)
SELECT e.id, 'Não se aplica', 'Não se aplica'
FROM estados e
LEFT JOIN cidades c ON c.estado_id = e.id
WHERE c.id IS NULL
ON DUPLICATE KEY UPDATE nome_exibicao = VALUES(nome_exibicao);

INSERT INTO cidades (estado_id, nome, nome_exibicao)
SELECT e.id, x.nome, x.nome_exibicao
FROM estados e
JOIN paises p ON p.id = e.pais_id
JOIN (
    SELECT 'Saudi Arabia' AS pais, 'Riyadh' AS estado, 'Riyadh' AS nome, 'Riad' AS nome_exibicao UNION ALL
    SELECT 'Saudi Arabia', 'Makkah', 'Mecca', 'Meca' UNION ALL
    SELECT 'Saudi Arabia', 'Makkah', 'Jeddah', 'Jedá' UNION ALL
    SELECT 'Saudi Arabia', 'Madinah', 'Medina', 'Medina' UNION ALL
    SELECT 'Saudi Arabia', 'Eastern Province', 'Dammam', 'Dammam' UNION ALL
    SELECT 'Saudi Arabia', 'Eastern Province', 'Al Khobar', 'Al Khobar' UNION ALL
    SELECT 'Brazil', 'São Paulo', 'São Paulo', 'São Paulo' UNION ALL
    SELECT 'Brazil', 'Rio de Janeiro', 'Rio de Janeiro', 'Rio de Janeiro' UNION ALL
    SELECT 'Brazil', 'Minas Gerais', 'Belo Horizonte', 'Belo Horizonte' UNION ALL
    SELECT 'Brazil', 'Paraná', 'Curitiba', 'Curitiba' UNION ALL
    SELECT 'United States', 'California', 'Los Angeles', 'Los Angeles' UNION ALL
    SELECT 'United States', 'California', 'San Francisco', 'São Francisco' UNION ALL
    SELECT 'United States', 'Florida', 'Miami', 'Miami' UNION ALL
    SELECT 'United States', 'New York', 'New York City', 'Nova York'
) x ON x.pais = p.nome AND x.estado = e.nome
ON DUPLICATE KEY UPDATE nome_exibicao = VALUES(nome_exibicao);
