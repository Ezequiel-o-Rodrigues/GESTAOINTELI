-- Perfil de acesso do RH e armazenamento das folhas mensais.
-- Execute depois de migracao_normalizacao_funcionarios.sql,
-- migracao_modulo_garcom.sql e migracao_metas_pagamentos_funcionarios.sql.

ALTER TABLE `usuarios`
  MODIFY COLUMN `perfil` ENUM('admin', 'rh', 'caixa', 'estoque', 'garcom') NOT NULL DEFAULT 'caixa';

ALTER TABLE `funcionarios`
  MODIFY COLUMN `categoria` ENUM('cozinha', 'cumim', 'garcom', 'limpeza', 'caixa', 'admin', 'estoque', 'rh', 'outro') NOT NULL DEFAULT 'outro';

CREATE TABLE IF NOT EXISTS `folhas_pagamento_mensal` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `funcionario_id` INT(11) NOT NULL,
  `funcionario_nome_snapshot` VARCHAR(100) NOT NULL,
  `competencia` CHAR(7) NOT NULL,
  `periodo_inicio` DATE NOT NULL,
  `periodo_fim` DATE NOT NULL,
  `salario_base` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `comissao` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `gorjeta_comanda` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `gorjeta_garcons_turno` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `gorjeta_equipe_turno` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `bonificacao` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `descontos` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `valor_liquido` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `status` ENUM('aberta', 'paga') NOT NULL DEFAULT 'aberta',
  `pago_em` DATETIME DEFAULT NULL,
  `pago_por_usuario_id` INT(11) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_folha_funcionario_competencia` (`funcionario_id`, `competencia`),
  KEY `idx_folha_competencia_status` (`competencia`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `descontos_folha_pagamento` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `folha_id` BIGINT UNSIGNED NOT NULL,
  `tipo` ENUM('desconto', 'perda_bonificacao') NOT NULL DEFAULT 'desconto',
  `descricao` VARCHAR(160) NOT NULL,
  `valor` DECIMAL(12,2) NOT NULL,
  `status` ENUM('ativo', 'cancelado') NOT NULL DEFAULT 'ativo',
  `registrado_por_usuario_id` INT(11) NOT NULL,
  `cancelado_por_usuario_id` INT(11) DEFAULT NULL,
  `cancelado_em` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_descontos_folha_status` (`folha_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
