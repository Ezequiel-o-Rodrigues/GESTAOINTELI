-- Preparacao aditiva do banco para o motor configuravel de taxa de servico.
-- Fazer backup antes de executar no banco de producao.
-- As comandas fechadas e seus valores atuais nao sao alterados.
-- Novas opcoes iniciam desativadas; o percentual padrao fica em 10%.
-- O calculo atual da gorjeta continua sendo usado ate a implantacao do codigo PHP.

-- A producao foi verificada sem esta trigger. Remove-a tambem em bancos
-- restaurados dos dumps legados, para evitar duas fontes de calculo.
DROP TRIGGER IF EXISTS `aplica_taxa_gorjeta`;

-- Configuracoes independentes do mecanismo legado de comissao.
INSERT INTO `configuracoes_sistema` (`chave`, `valor`, `descricao`)
VALUES
  ('tip_enabled', '0', 'Ativa a taxa de servico para novas comandas'),
  ('tip_rate_percent', '10', 'Percentual padrao da taxa de servico'),
  ('tip_distribution_mode', 'pessoal', 'Modalidade de distribuicao: global, por_mesa ou pessoal'),
  ('tip_cash_admin_enabled', '0', 'Permite taxa de servico sobre atendimentos de caixa e administracao')
ON DUPLICATE KEY UPDATE `chave` = `chave`;

-- Normaliza a modalidade Por Mesa salva pela tela de preparacao anterior.
UPDATE `configuracoes_sistema`
SET `valor` = 'por_mesa', `updated_at` = NOW()
WHERE `chave` = 'tip_distribution_mode' AND `valor` = 'mesa';

-- Usuarios com participacao GLOBAL precisam ser selecionados explicitamente.
SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'usuarios'
     AND COLUMN_NAME = 'participa_rateio_global') = 0,
  'ALTER TABLE `usuarios` ADD COLUMN `participa_rateio_global` TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

-- Autoria de abertura, titularidade atual, turno e snapshot da taxa na comanda.
SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'usuario_abertura_id') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `usuario_abertura_id` INT(11) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'titular_usuario_id') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `titular_usuario_id` INT(11) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'turno_caixa_id') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `turno_caixa_id` BIGINT UNSIGNED NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'taxa_servico_ativa_snapshot') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `taxa_servico_ativa_snapshot` TINYINT(1) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'taxa_servico_percentual_snapshot') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `taxa_servico_percentual_snapshot` DECIMAL(7,4) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'taxa_servico_modalidade_snapshot') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `taxa_servico_modalidade_snapshot` VARCHAR(20) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'taxa_servico_base_snapshot') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `taxa_servico_base_snapshot` DECIMAL(10,2) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

-- NULL nos registros existentes significa autoria historica desconhecida.
-- Nome e perfil guardam o contexto do lancamento mesmo se a conta mudar depois.
SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itens_comanda'
     AND COLUMN_NAME = 'usuario_lancamento_id') = 0,
  'ALTER TABLE `itens_comanda` ADD COLUMN `usuario_lancamento_id` INT(11) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itens_comanda'
     AND COLUMN_NAME = 'usuario_lancamento_nome_snapshot') = 0,
  'ALTER TABLE `itens_comanda` ADD COLUMN `usuario_lancamento_nome_snapshot` VARCHAR(100) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itens_comanda'
     AND COLUMN_NAME = 'usuario_lancamento_perfil_snapshot') = 0,
  'ALTER TABLE `itens_comanda` ADD COLUMN `usuario_lancamento_perfil_snapshot` VARCHAR(20) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

-- Itens avulsos tambem entram na base e precisam de autoria futura.
SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itens_livres'
     AND COLUMN_NAME = 'usuario_lancamento_id') = 0,
  'ALTER TABLE `itens_livres` ADD COLUMN `usuario_lancamento_id` INT(11) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itens_livres'
     AND COLUMN_NAME = 'usuario_lancamento_nome_snapshot') = 0,
  'ALTER TABLE `itens_livres` ADD COLUMN `usuario_lancamento_nome_snapshot` VARCHAR(100) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itens_livres'
     AND COLUMN_NAME = 'usuario_lancamento_perfil_snapshot') = 0,
  'ALTER TABLE `itens_livres` ADD COLUMN `usuario_lancamento_perfil_snapshot` VARCHAR(20) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

-- Turnos guardam o periodo de apuracao do rateio GLOBAL.
CREATE TABLE IF NOT EXISTS `turnos_caixa` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `status` ENUM('aberto', 'fechado') NOT NULL DEFAULT 'aberto',
  `aberto_por_usuario_id` INT(11) NOT NULL,
  `aberto_por_nome_snapshot` VARCHAR(100) NOT NULL,
  `fechado_por_usuario_id` INT(11) DEFAULT NULL,
  `fechado_por_nome_snapshot` VARCHAR(100) DEFAULT NULL,
  `data_abertura` DATETIME NOT NULL,
  `data_fechamento` DATETIME DEFAULT NULL,
  `total_taxa_servico` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `total_distribuido` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_turnos_caixa_status` (`status`, `data_abertura`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Linha singleton bloqueada transacionalmente pelo codigo ao abrir/fechar turno.
CREATE TABLE IF NOT EXISTS `turno_caixa_atual` (
  `id` TINYINT UNSIGNED NOT NULL,
  `turno_caixa_id` BIGINT UNSIGNED DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `turno_caixa_atual` (`id`, `turno_caixa_id`)
VALUES (1, NULL)
ON DUPLICATE KEY UPDATE `id` = `id`;

-- Snapshot de elegibilidade GLOBAL capturado quando o turno for aberto.
CREATE TABLE IF NOT EXISTS `turnos_caixa_participantes` (
  `turno_caixa_id` BIGINT UNSIGNED NOT NULL,
  `usuario_id` INT(11) NOT NULL,
  `nome_snapshot` VARCHAR(100) NOT NULL,
  `perfil_snapshot` VARCHAR(20) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`turno_caixa_id`, `usuario_id`),
  KEY `idx_turnos_participantes_usuario` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Auditoria de transferencias de titularidade das comandas.
CREATE TABLE IF NOT EXISTS `comanda_transferencias` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `comanda_id` INT(11) NOT NULL,
  `titular_anterior_id` INT(11) DEFAULT NULL,
  `titular_anterior_nome_snapshot` VARCHAR(100) DEFAULT NULL,
  `titular_novo_id` INT(11) NOT NULL,
  `titular_novo_nome_snapshot` VARCHAR(100) NOT NULL,
  `alterado_por_usuario_id` INT(11) NOT NULL,
  `alterado_por_nome_snapshot` VARCHAR(100) NOT NULL,
  `motivo` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_comanda_transferencias_comanda_data` (`comanda_id`, `created_at`),
  KEY `idx_comanda_transferencias_titular_novo` (`titular_novo_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Distribuicao PESSOAL/POR_MESA consolidada por comanda e funcionario.
CREATE TABLE IF NOT EXISTS `gorjeta_distribuicoes_comanda` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `comanda_id` INT(11) NOT NULL,
  `turno_caixa_id` BIGINT UNSIGNED DEFAULT NULL,
  `modalidade` ENUM('por_mesa', 'pessoal') NOT NULL,
  `usuario_id` INT(11) NOT NULL,
  `usuario_nome_snapshot` VARCHAR(100) NOT NULL,
  `valor_base` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `valor_distribuido` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_gorjeta_comanda_usuario` (`comanda_id`, `usuario_id`),
  KEY `idx_gorjeta_comanda_turno` (`turno_caixa_id`),
  KEY `idx_gorjeta_comanda_usuario_data` (`usuario_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rateio GLOBAL materializado ao fechar o turno.
CREATE TABLE IF NOT EXISTS `gorjeta_distribuicoes_turno` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `turno_caixa_id` BIGINT UNSIGNED NOT NULL,
  `usuario_id` INT(11) NOT NULL,
  `usuario_nome_snapshot` VARCHAR(100) NOT NULL,
  `valor_distribuido` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_gorjeta_turno_usuario` (`turno_caixa_id`, `usuario_id`),
  KEY `idx_gorjeta_turno_usuario_data` (`usuario_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Indices para autoria e consulta operacional.
SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND INDEX_NAME = 'idx_comandas_usuario_abertura') = 0,
  'CREATE INDEX `idx_comandas_usuario_abertura` ON `comandas` (`usuario_abertura_id`)',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND INDEX_NAME = 'idx_comandas_titular_status') = 0,
  'CREATE INDEX `idx_comandas_titular_status` ON `comandas` (`titular_usuario_id`, `status`)',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND INDEX_NAME = 'idx_comandas_turno_status') = 0,
  'CREATE INDEX `idx_comandas_turno_status` ON `comandas` (`turno_caixa_id`, `status`)',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itens_comanda'
     AND INDEX_NAME = 'idx_itens_comanda_autor_ativos') = 0,
  'CREATE INDEX `idx_itens_comanda_autor_ativos` ON `itens_comanda` (`comanda_id`, `usuario_lancamento_id`, `cancelado_em`)',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itens_livres'
     AND INDEX_NAME = 'idx_itens_livres_autor_comanda') = 0,
  'CREATE INDEX `idx_itens_livres_autor_comanda` ON `itens_livres` (`comanda_id`, `usuario_lancamento_id`)',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

-- Verificacao sugerida apos a execucao:
-- SHOW TRIGGERS LIKE 'comandas';
-- SHOW COLUMNS FROM `comandas`;
-- SHOW COLUMNS FROM `itens_comanda`;
-- SHOW COLUMNS FROM `itens_livres`;
-- SHOW COLUMNS FROM `usuarios` LIKE 'participa_rateio_global';
-- SHOW TABLES LIKE 'turnos_caixa';
-- SHOW TABLES LIKE 'turnos_caixa_participantes';
-- SHOW TABLES LIKE 'comanda_transferencias';
-- SHOW TABLES LIKE 'gorjeta_distribuicoes_comanda';
-- SHOW TABLES LIKE 'gorjeta_distribuicoes_turno';
-- SELECT `chave`, `valor` FROM `configuracoes_sistema`
-- WHERE `chave` IN ('tip_enabled', 'tip_rate_percent', 'tip_distribution_mode', 'tip_cash_admin_enabled');
