-- Estrutura inicial do e-commerce de delivery.
-- Faça backup do banco antes de executar esta migração.

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'produtos'
     AND COLUMN_NAME = 'disponivel_delivery') = 0,
  'ALTER TABLE `produtos` ADD COLUMN `disponivel_delivery` TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

CREATE TABLE IF NOT EXISTS `pedidos_online` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `protocolo` VARCHAR(32) NOT NULL,
  `status` VARCHAR(32) NOT NULL DEFAULT 'AGUARDANDO_CONFIRMACAO',
  `cliente_nome` VARCHAR(120) NOT NULL,
  `cliente_telefone` VARCHAR(20) NOT NULL,
  `endereco_logradouro` VARCHAR(160) NOT NULL,
  `endereco_numero` VARCHAR(30) NOT NULL,
  `endereco_complemento` VARCHAR(120) DEFAULT NULL,
  `endereco_bairro` VARCHAR(120) NOT NULL,
  `endereco_referencia` VARCHAR(255) DEFAULT NULL,
  `forma_pagamento` VARCHAR(32) NOT NULL,
  `troco_para` DECIMAL(10,2) DEFAULT NULL,
  `subtotal` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `taxa_entrega` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `total` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `observacoes` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pedidos_online_protocolo` (`protocolo`),
  KEY `idx_pedidos_online_status_created` (`status`, `created_at`),
  KEY `idx_pedidos_online_telefone_created` (`cliente_telefone`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `itens_pedido_online` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pedido_id` INT UNSIGNED NOT NULL,
  `produto_id` INT(11) DEFAULT NULL,
  `produto_nome_snapshot` VARCHAR(150) NOT NULL,
  `quantidade` INT UNSIGNED NOT NULL,
  `preco_unitario` DECIMAL(10,2) NOT NULL,
  `subtotal` DECIMAL(10,2) NOT NULL,
  `opcoes_snapshot` LONGTEXT DEFAULT NULL,
  `observacoes` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_itens_pedido_online_pedido` (`pedido_id`),
  CONSTRAINT `fk_itens_pedido_online_pedido`
    FOREIGN KEY (`pedido_id`) REFERENCES `pedidos_online` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `delivery_areas` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `bairro` VARCHAR(120) NOT NULL,
  `taxa_entrega` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `ativo` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_delivery_areas_bairro` (`bairro`),
  KEY `idx_delivery_areas_ativo_bairro` (`ativo`, `bairro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `configuracoes_sistema` (`chave`, `valor`, `descricao`)
VALUES
  ('delivery_whatsapp_number', '', 'Número internacional que recebe os pedidos de delivery pelo WhatsApp'),
  ('delivery_horario_inicio', '18:00', 'Horário inicial de funcionamento do delivery'),
  ('delivery_horario_fim', '23:00', 'Horário final de funcionamento do delivery')
ON DUPLICATE KEY UPDATE `chave` = VALUES(`chave`);

-- Os produtos existentes começam indisponíveis para delivery até serem
-- habilitados explicitamente em Administração > Delivery online.
