-- Estrutura inicial do banco de dados - Labnim

-- 1. Níveis e cenários (começando pelo mais simples)
CREATE TABLE IF NOT EXISTS niveis (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(60) NOT NULL,
    descricao VARCHAR(255) DEFAULT NULL,
    qtd_pilhas INT NOT NULL DEFAULT 3,
    max_por_pilha INT NOT NULL DEFAULT 4,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. Banco de perguntas editável pelo Admin
CREATE TABLE IF NOT EXISTS perguntas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    area ENUM('laboratorio','bioquimica','cq','hematologia','bacteriologia','pre_analitico') NOT NULL,
    nivel_id INT DEFAULT NULL,
    enunciado TEXT NOT NULL,
    alternativa_a VARCHAR(255) NOT NULL,
    alternativa_b VARCHAR(255) NOT NULL,
    alternativa_c VARCHAR(255) NOT NULL,
    alternativa_d VARCHAR(255) NOT NULL,
    correta ENUM('A','B','C','D') NOT NULL,
    explicacao VARCHAR(255) DEFAULT NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_perguntas_nivel FOREIGN KEY (nivel_id) REFERENCES niveis(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3. Administrador exclusivo do painel
CREATE TABLE IF NOT EXISTS admins (
    id INT AUTO_INCREMENT PRIMARY KEY,
    usuario VARCHAR(50) NOT NULL UNIQUE,
    senha_hash VARCHAR(255) NOT NULL,
    nome VARCHAR(100) NOT NULL,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4. Tabelas já utilizadas no Nim Misère v5.1
CREATE TABLE IF NOT EXISTS jogadores (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(80) NOT NULL UNIQUE,
    vitorias INT NOT NULL DEFAULT 0,
    derrotas INT NOT NULL DEFAULT 0,
    melhor_turnos INT DEFAULT NULL,
    melhor_tempo_seg INT DEFAULT NULL,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partidas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    jogador_id INT NOT NULL,
    iniciou ENUM('player','ai') NOT NULL DEFAULT 'player',
    modo ENUM('coach','challenge') NOT NULL DEFAULT 'coach',
    vencedor ENUM('player','ai') NOT NULL,
    total_turnos INT NOT NULL DEFAULT 1,
    duracao_seg INT NOT NULL DEFAULT 0,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_partidas_jogador FOREIGN KEY (jogador_id) REFERENCES jogadores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS nim_salas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    codigo CHAR(6) NOT NULL UNIQUE,
    estado_json LONGTEXT NOT NULL,
    token1 CHAR(64) NOT NULL,
    token2 CHAR(64) DEFAULT NULL,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_nim_atualizado (atualizado_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Cenário inicial mais simples
INSERT INTO niveis (nome, descricao, qtd_pilhas, max_por_pilha, ativo)
VALUES ('Iniciante', 'Cenário mais simples: 3 pilhas com até 4 peças por pilha.', 3, 4, 1);
