-- Custo unitário opcional para estimativa de margem bruta nos relatórios.
-- Faça backup do banco antes de executar. Produtos existentes ficam sem custo.
SET @migration_sql = IF(
    (
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'produtos'
          AND COLUMN_NAME = 'custo'
    ) = 0,
    'ALTER TABLE `produtos` ADD COLUMN `custo` decimal(10,2) DEFAULT NULL',
    'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

-- Verificação após execução:
-- SHOW COLUMNS FROM `produtos` LIKE 'custo';
