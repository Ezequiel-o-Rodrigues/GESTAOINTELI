-- Executar uma vez em cada banco de dados de tenant antes de habilitar o fechamento de caixa.
CREATE TABLE IF NOT EXISTS `caixa_sessoes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `status` ENUM('aberto', 'fechado') NOT NULL DEFAULT 'aberto',
  `aberto_por_usuario_id` INT(11) NOT NULL,
  `aberto_por_nome_snapshot` VARCHAR(100) NOT NULL,
  `fundo_inicial` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `data_abertura` DATETIME NOT NULL,
  `fechado_por_usuario_id` INT(11) DEFAULT NULL,
  `fechado_por_nome_snapshot` VARCHAR(100) DEFAULT NULL,
  `data_fechamento` DATETIME DEFAULT NULL,
  `observacao_fechamento` VARCHAR(500) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_caixa_sessoes_status_data` (`status`, `data_abertura`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `caixa_sessao_atual` (
  `id` TINYINT UNSIGNED NOT NULL,
  `caixa_sessao_id` BIGINT UNSIGNED DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `caixa_sessao_atual` (`id`, `caixa_sessao_id`)
VALUES (1, NULL)
ON DUPLICATE KEY UPDATE `id` = `id`;

CREATE TABLE IF NOT EXISTS `comanda_pagamentos` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `comanda_id` INT(11) NOT NULL,
  `caixa_sessao_id` BIGINT UNSIGNED NOT NULL,
  `forma_pagamento` ENUM('dinheiro', 'pix', 'credito', 'debito', 'outros') NOT NULL,
  `valor` DECIMAL(10,2) NOT NULL,
  `usuario_id` INT(11) NOT NULL,
  `usuario_nome_snapshot` VARCHAR(100) NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_comanda_pagamentos_sessao_forma` (`caixa_sessao_id`, `forma_pagamento`),
  KEY `idx_comanda_pagamentos_comanda` (`comanda_id`),
  KEY `idx_comanda_pagamentos_data` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `caixa_movimentos` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `caixa_sessao_id` BIGINT UNSIGNED NOT NULL,
  `tipo` ENUM('entrada', 'suprimento', 'sangria', 'retirada', 'reembolso') NOT NULL,
  `valor` DECIMAL(10,2) NOT NULL,
  `motivo` VARCHAR(255) NOT NULL,
  `usuario_id` INT(11) NOT NULL,
  `usuario_nome_snapshot` VARCHAR(100) NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_caixa_movimentos_sessao_data` (`caixa_sessao_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `caixa_fechamento_formas` (
  `caixa_sessao_id` BIGINT UNSIGNED NOT NULL,
  `forma_pagamento` ENUM('dinheiro', 'pix', 'credito', 'debito', 'outros') NOT NULL,
  `valor_esperado` DECIMAL(10,2) NOT NULL,
  `valor_conferido` DECIMAL(10,2) NOT NULL,
  `diferenca` DECIMAL(10,2) NOT NULL,
  PRIMARY KEY (`caixa_sessao_id`, `forma_pagamento`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
