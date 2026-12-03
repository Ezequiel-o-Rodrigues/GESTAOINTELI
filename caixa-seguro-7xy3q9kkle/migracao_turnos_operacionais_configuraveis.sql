-- Executar uma vez em cada banco de dados de tenant antes de habilitar a
-- configuração de horários dos turnos operacionais.
CREATE TABLE IF NOT EXISTS `turnos_configurados` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nome` VARCHAR(80) NOT NULL,
  `hora_inicio` TIME NOT NULL,
  `hora_fim` TIME NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'turnos_caixa'
     AND COLUMN_NAME = 'turno_configuracao_id') = 0,
  'ALTER TABLE `turnos_caixa` ADD COLUMN `turno_configuracao_id` INT UNSIGNED NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'turnos_caixa'
     AND COLUMN_NAME = 'turno_nome_snapshot') = 0,
  'ALTER TABLE `turnos_caixa` ADD COLUMN `turno_nome_snapshot` VARCHAR(80) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'turnos_caixa'
     AND COLUMN_NAME = 'abertura_excepcional_justificativa') = 0,
  'ALTER TABLE `turnos_caixa` ADD COLUMN `abertura_excepcional_justificativa` VARCHAR(500) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'turnos_caixa'
     AND INDEX_NAME = 'idx_turnos_caixa_configuracao') = 0,
  'CREATE INDEX `idx_turnos_caixa_configuracao` ON `turnos_caixa` (`turno_configuracao_id`)',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

-- Turnos operacionais anteriores permanecem sem modelo associado.
-- SHOW COLUMNS FROM `turnos_caixa`;
-- SELECT * FROM `turnos_configurados`;
