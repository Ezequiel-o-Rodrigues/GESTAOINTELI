-- Vincula o cadastro legado de garcons a contas de usuario autenticadas.
-- Execute apos migracao_motor_gorjetas.sql e antes de publicar o novo fluxo.

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'garcons'
     AND COLUMN_NAME = 'usuario_id') = 0,
  'ALTER TABLE `garcons` ADD COLUMN `usuario_id` INT(11) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'garcons'
     AND INDEX_NAME = 'uk_garcons_usuario') = 0,
  'CREATE UNIQUE INDEX `uk_garcons_usuario` ON `garcons` (`usuario_id`)',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

-- A associacao e preenchida manualmente pela Administracao; nao e inferida por nome.
