-- Divide a taxa unica de servico entre garçons e demais funcionarios.
-- Fazer backup antes de executar em producao. Nao altera comandas fechadas.

INSERT INTO `configuracoes_sistema` (`chave`, `valor`, `descricao`)
SELECT 'percentual_taxa_garcons',
       COALESCE((SELECT `valor` FROM `configuracoes_sistema` WHERE `chave` = 'tip_rate_percent' LIMIT 1), '10'),
       'Percentual da taxa de servico destinado aos garçons'
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `configuracoes_sistema` WHERE `chave` = 'percentual_taxa_garcons'
);

INSERT INTO `configuracoes_sistema` (`chave`, `valor`, `descricao`)
SELECT 'percentual_taxa_equipe', '0',
       'Percentual da taxa de servico destinado aos demais funcionarios'
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `configuracoes_sistema` WHERE `chave` = 'percentual_taxa_equipe'
);

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios'
     AND COLUMN_NAME = 'participa_rateio_equipe') = 0,
  'ALTER TABLE `usuarios` ADD COLUMN `participa_rateio_equipe` TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'taxa_servico_garcons_percentual_snapshot') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `taxa_servico_garcons_percentual_snapshot` DECIMAL(7,4) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'taxa_servico_equipe_percentual_snapshot') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `taxa_servico_equipe_percentual_snapshot` DECIMAL(7,4) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'taxa_servico_garcons_valor_snapshot') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `taxa_servico_garcons_valor_snapshot` DECIMAL(10,2) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'taxa_servico_equipe_valor_snapshot') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `taxa_servico_equipe_valor_snapshot` DECIMAL(10,2) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'turnos_caixa'
     AND COLUMN_NAME = 'total_taxa_garcons') = 0,
  'ALTER TABLE `turnos_caixa` ADD COLUMN `total_taxa_garcons` DECIMAL(10,2) NOT NULL DEFAULT 0.00',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'turnos_caixa'
     AND COLUMN_NAME = 'total_taxa_equipe') = 0,
  'ALTER TABLE `turnos_caixa` ADD COLUMN `total_taxa_equipe` DECIMAL(10,2) NOT NULL DEFAULT 0.00',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

CREATE TABLE IF NOT EXISTS `turnos_caixa_participantes_equipe` (
  `turno_caixa_id` BIGINT UNSIGNED NOT NULL,
  `usuario_id` INT(11) NOT NULL,
  `nome_snapshot` VARCHAR(100) NOT NULL,
  `perfil_snapshot` VARCHAR(20) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`turno_caixa_id`, `usuario_id`),
  KEY `idx_turnos_equipe_participantes_usuario` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gorjeta_distribuicoes_turno_equipe` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `turno_caixa_id` BIGINT UNSIGNED NOT NULL,
  `usuario_id` INT(11) NOT NULL,
  `usuario_nome_snapshot` VARCHAR(100) NOT NULL,
  `valor_distribuido` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_gorjeta_turno_equipe_usuario` (`turno_caixa_id`, `usuario_id`),
  KEY `idx_gorjeta_turno_equipe_usuario_data` (`usuario_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Validacao pos-migracao:
-- SELECT `chave`, `valor` FROM `configuracoes_sistema`
-- WHERE `chave` IN ('percentual_taxa_garcons', 'percentual_taxa_equipe');
-- SHOW COLUMNS FROM `usuarios` LIKE 'participa_rateio_equipe';
-- SHOW COLUMNS FROM `comandas` LIKE 'taxa_servico_garcons_valor_snapshot';
-- SHOW COLUMNS FROM `comandas` LIKE 'taxa_servico_equipe_valor_snapshot';
-- SHOW TABLES LIKE 'turnos_caixa_participantes_equipe';
-- SHOW TABLES LIKE 'gorjeta_distribuicoes_turno_equipe';
