-- Registra o consentimento opcional para notificações de pedido pela Cloud API da Meta.
-- Execute depois das migrações migracao_ecommerce_delivery.sql e migracao_ecommerce_checkout.sql.

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'pedidos_online'
     AND COLUMN_NAME = 'aceita_atualizacoes_whatsapp') = 0,
  'ALTER TABLE `pedidos_online` ADD COLUMN `aceita_atualizacoes_whatsapp` TINYINT(1) NOT NULL DEFAULT 0 AFTER `cliente_telefone`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'pedidos_online'
     AND COLUMN_NAME = 'aceita_atualizacoes_whatsapp_em') = 0,
  'ALTER TABLE `pedidos_online` ADD COLUMN `aceita_atualizacoes_whatsapp_em` DATETIME DEFAULT NULL AFTER `aceita_atualizacoes_whatsapp`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;
