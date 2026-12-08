-- Integra pedidos de delivery ao caixa e aos tickets de produção.
-- Execute depois das migracoes ecommerce_delivery, ecommerce_checkout,
-- fluxos_operacionais_restaurante e impressoras_rede.

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'pedidos_online'
     AND COLUMN_NAME = 'comanda_id') = 0,
  'ALTER TABLE `pedidos_online` ADD COLUMN `comanda_id` INT(11) NULL DEFAULT NULL AFTER `whatsapp_destino`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'pedidos_online'
     AND COLUMN_NAME = 'operador_status_id') = 0,
  'ALTER TABLE `pedidos_online` ADD COLUMN `operador_status_id` INT(11) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'pedidos_online'
     AND COLUMN_NAME = 'aceito_em') = 0,
  'ALTER TABLE `pedidos_online` ADD COLUMN `aceito_em` DATETIME NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'pedidos_online'
     AND INDEX_NAME = 'uq_pedidos_online_comanda') = 0,
  'CREATE UNIQUE INDEX `uq_pedidos_online_comanda` ON `pedidos_online` (`comanda_id`)',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'origem') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `origem` VARCHAR(24) NOT NULL DEFAULT ''caixa''',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'itens_comanda'
     AND COLUMN_NAME = 'nome_produto_delivery_snapshot') = 0,
  'ALTER TABLE `itens_comanda` ADD COLUMN `nome_produto_delivery_snapshot` VARCHAR(150) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'itens_comanda'
     AND COLUMN_NAME = 'observacoes_delivery') = 0,
  'ALTER TABLE `itens_comanda` ADD COLUMN `observacoes_delivery` TEXT NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;
