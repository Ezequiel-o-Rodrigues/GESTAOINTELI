CREATE TABLE IF NOT EXISTS `destinos_impressao` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nome` VARCHAR(80) NOT NULL,
  `ativo` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_destinos_impressao_nome` (`nome`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'categorias'
     AND COLUMN_NAME = 'destino_impressao_id') = 0,
  'ALTER TABLE `categorias` ADD COLUMN `destino_impressao_id` INT UNSIGNED NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itens_comanda'
     AND COLUMN_NAME = 'destino_impressao_snapshot') = 0,
  'ALTER TABLE `itens_comanda` ADD COLUMN `destino_impressao_snapshot` INT UNSIGNED NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

INSERT INTO `destinos_impressao` (`nome`)
SELECT legado.`nome`
FROM (
  SELECT 'Cozinha' AS `nome`
  WHERE EXISTS (SELECT 1 FROM `categorias` WHERE `setor_producao` = 'cozinha')
  UNION ALL
  SELECT 'Bar' AS `nome`
  WHERE EXISTS (SELECT 1 FROM `categorias` WHERE `setor_producao` = 'bar')
) legado
WHERE NOT EXISTS (SELECT 1 FROM `destinos_impressao`);

INSERT INTO `configuracoes_sistema` (`chave`, `valor`, `descricao`)
VALUES ('printer_routes_migration_v1', '0', 'Controle da conversão dos setores antigos para destinos de impressão')
ON DUPLICATE KEY UPDATE `chave` = VALUES(`chave`);

SET @migration_sql = IF(
  (SELECT `valor` FROM `configuracoes_sistema` WHERE `chave` = 'printer_routes_migration_v1') = '0',
  'UPDATE `categorias` SET `destino_impressao_id` = (SELECT `id` FROM `destinos_impressao` WHERE `nome` = CASE `categorias`.`setor_producao` WHEN ''cozinha'' THEN ''Cozinha'' WHEN ''bar'' THEN ''Bar'' END LIMIT 1) WHERE `destino_impressao_id` IS NULL AND `setor_producao` IN (''cozinha'', ''bar'')',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

UPDATE `configuracoes_sistema`
SET `valor` = '1'
WHERE `chave` = 'printer_routes_migration_v1' AND `valor` = '0';
