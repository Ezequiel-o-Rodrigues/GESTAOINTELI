-- Adiciona e-mail opcional ao cadastro de funcionarios.

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'garcons'
     AND COLUMN_NAME = 'email') = 0,
  'ALTER TABLE `garcons` ADD COLUMN `email` VARCHAR(190) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;
