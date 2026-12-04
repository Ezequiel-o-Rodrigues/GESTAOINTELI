-- Executar uma vez por banco de dados de restaurante, depois das migracoes
-- de turnos configuraveis, funcionarios e taxa de servico.

CREATE TABLE IF NOT EXISTS `funcionarios_turnos` (
  `funcionario_id` INT(11) NOT NULL,
  `turno_configuracao_id` INT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`funcionario_id`, `turno_configuracao_id`),
  KEY `idx_funcionarios_turnos_configuracao` (`turno_configuracao_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mantem o rateio atual para a equipe cadastrada antes de configurar escalas.
INSERT IGNORE INTO `funcionarios_turnos` (`funcionario_id`, `turno_configuracao_id`)
SELECT f.`id`, t.`id`
FROM `funcionarios` f
CROSS JOIN `turnos_configurados` t
WHERE f.`ativo` = 1;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'categorias'
     AND COLUMN_NAME = 'setor_producao') = 0,
  'ALTER TABLE `categorias` ADD COLUMN `setor_producao` VARCHAR(12) NOT NULL DEFAULT ''nenhum''',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itens_comanda'
     AND COLUMN_NAME = 'setor_producao_snapshot') = 0,
  'ALTER TABLE `itens_comanda` ADD COLUMN `setor_producao_snapshot` VARCHAR(12) NOT NULL DEFAULT ''nenhum''',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itens_comanda'
     AND COLUMN_NAME = 'producao_impresso_em') = 0,
  'ALTER TABLE `itens_comanda` ADD COLUMN `producao_impresso_em` DATETIME NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itens_comanda'
     AND COLUMN_NAME = 'producao_cancelamento_impresso_em') = 0,
  'ALTER TABLE `itens_comanda` ADD COLUMN `producao_cancelamento_impresso_em` DATETIME NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'turnos_caixa'
     AND COLUMN_NAME = 'turno_hora_inicio_snapshot') = 0,
  'ALTER TABLE `turnos_caixa` ADD COLUMN `turno_hora_inicio_snapshot` TIME NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'turnos_caixa'
     AND COLUMN_NAME = 'turno_hora_fim_snapshot') = 0,
  'ALTER TABLE `turnos_caixa` ADD COLUMN `turno_hora_fim_snapshot` TIME NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'turnos_caixa'
     AND COLUMN_NAME = 'auto_close_bloqueado_em') = 0,
  'ALTER TABLE `turnos_caixa` ADD COLUMN `auto_close_bloqueado_em` DATETIME NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

INSERT INTO `configuracoes_sistema` (`chave`, `valor`, `descricao`)
VALUES
  ('payment_mode', 'cashier', 'Define se o pagamento da comanda ocorre no caixa, na mesa ou em ambos'),
  ('auto_close_turnos', '0', 'Fecha automaticamente o turno operacional no horario configurado quando nao ha comandas abertas')
ON DUPLICATE KEY UPDATE `chave` = VALUES(`chave`);
