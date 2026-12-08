-- Complementos pagos e proteção contra pedidos duplicados no checkout.
-- Execute depois de migracao_ecommerce_delivery.sql.

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'pedidos_online'
     AND COLUMN_NAME = 'idempotency_key') = 0,
  'ALTER TABLE `pedidos_online` ADD COLUMN `idempotency_key` CHAR(64) DEFAULT NULL AFTER `protocolo`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'pedidos_online'
     AND COLUMN_NAME = 'whatsapp_destino') = 0,
  'ALTER TABLE `pedidos_online` ADD COLUMN `whatsapp_destino` VARCHAR(15) DEFAULT NULL AFTER `idempotency_key`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'pedidos_online'
     AND INDEX_NAME = 'uq_pedidos_online_idempotency') = 0,
  'CREATE UNIQUE INDEX `uq_pedidos_online_idempotency` ON `pedidos_online` (`idempotency_key`)',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

CREATE TABLE IF NOT EXISTS `produto_delivery_adicionais` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `produto_id` INT(11) NOT NULL,
  `nome` VARCHAR(100) NOT NULL,
  `preco` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `ativo` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_produto_delivery_adicionais_produto_ativo` (`produto_id`, `ativo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `configuracoes_sistema` (`chave`, `valor`, `descricao`)
VALUES
  ('delivery_checkout_enabled', '0', 'Habilita a gravação de pedidos de delivery após integração operacional com o caixa')
ON DUPLICATE KEY UPDATE `chave` = VALUES(`chave`);
