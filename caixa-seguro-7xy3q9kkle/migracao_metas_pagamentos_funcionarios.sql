-- Cadastro de metas de vendas e registro manual de pagamentos da equipe.
-- Execute no banco do sistema de caixa depois de migracao_normalizacao_funcionarios.sql.

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'funcionarios'
     AND COLUMN_NAME = 'salario') = 0,
  'ALTER TABLE `funcionarios` ADD COLUMN `salario` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `categoria`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

CREATE TABLE IF NOT EXISTS `metas_vendas` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `titulo` VARCHAR(100) NOT NULL,
  `escopo` ENUM('geral', 'funcionario', 'todos_garcons') NOT NULL DEFAULT 'geral',
  `funcionario_id` INT(11) DEFAULT NULL,
  `valor_alvo` DECIMAL(12,2) NOT NULL,
  `bonus_valor` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `data_inicio` DATE NOT NULL,
  `data_fim` DATE NOT NULL,
  `status` ENUM('ativa', 'cancelada') NOT NULL DEFAULT 'ativa',
  `criado_por_usuario_id` INT(11) NOT NULL,
  `cancelado_por_usuario_id` INT(11) DEFAULT NULL,
  `cancelado_em` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_metas_vendas_status_periodo` (`status`, `data_inicio`, `data_fim`),
  KEY `idx_metas_vendas_funcionario_periodo` (`funcionario_id`, `data_inicio`, `data_fim`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'metas_vendas'
     AND COLUMN_NAME = 'escopo') = 0,
  'ALTER TABLE `metas_vendas` ADD COLUMN `escopo` ENUM(''geral'', ''funcionario'', ''todos_garcons'') NOT NULL DEFAULT ''geral'' AFTER `titulo`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

UPDATE `metas_vendas`
SET `escopo` = 'funcionario'
WHERE `escopo` = 'geral' AND `funcionario_id` IS NOT NULL;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'metas_vendas'
     AND COLUMN_NAME = 'bonus_valor') = 0,
  'ALTER TABLE `metas_vendas` ADD COLUMN `bonus_valor` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `valor_alvo`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

CREATE TABLE IF NOT EXISTS `pagamentos_funcionarios` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `funcionario_id` INT(11) NOT NULL,
  `funcionario_nome_snapshot` VARCHAR(100) NOT NULL,
  `tipo` ENUM('salario', 'adiantamento', 'outro') NOT NULL,
  `periodo_inicio` DATE NOT NULL,
  `periodo_fim` DATE NOT NULL,
  `data_pagamento` DATE NOT NULL,
  `valor` DECIMAL(12,2) NOT NULL,
  `descricao` VARCHAR(255) NOT NULL,
  `status` ENUM('pago', 'cancelado') NOT NULL DEFAULT 'pago',
  `registrado_por_usuario_id` INT(11) NOT NULL,
  `cancelado_por_usuario_id` INT(11) DEFAULT NULL,
  `cancelado_em` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pagamentos_funcionarios_data` (`data_pagamento`, `status`),
  KEY `idx_pagamentos_funcionarios_funcionario_data` (`funcionario_id`, `data_pagamento`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
