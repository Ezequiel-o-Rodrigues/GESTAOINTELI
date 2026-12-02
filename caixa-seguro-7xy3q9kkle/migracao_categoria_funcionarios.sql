-- Categoriza o cadastro legado de garçons como funcionários operacionais.
-- Execute após migracao_motor_gorjetas.sql, migracao_vinculo_garcons_usuario.sql
-- e migracao_taxa_servico_duas_fatias.sql.
-- A coluna categoria usa garcom como padrão para preservar os registros existentes.

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'garcons'
     AND COLUMN_NAME = 'categoria') = 0,
  CONCAT(
    'ALTER TABLE `garcons` ADD COLUMN `categoria` ENUM(',
    CHAR(39), 'cozinha', CHAR(39), ', ',
    CHAR(39), 'cumim', CHAR(39), ', ',
    CHAR(39), 'garcom', CHAR(39), ', ',
    CHAR(39), 'limpeza', CHAR(39), ') NOT NULL DEFAULT ',
    CHAR(39), 'garcom', CHAR(39)
  ),
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'turnos_caixa_participantes'
     AND COLUMN_NAME = 'categoria_snapshot') = 0,
  'ALTER TABLE `turnos_caixa_participantes` ADD COLUMN `categoria_snapshot` VARCHAR(20) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'turnos_caixa_participantes_equipe'
     AND COLUMN_NAME = 'categoria_snapshot') = 0,
  'ALTER TABLE `turnos_caixa_participantes_equipe` ADD COLUMN `categoria_snapshot` VARCHAR(20) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gorjeta_distribuicoes_comanda'
     AND COLUMN_NAME = 'categoria_snapshot') = 0,
  'ALTER TABLE `gorjeta_distribuicoes_comanda` ADD COLUMN `categoria_snapshot` VARCHAR(20) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gorjeta_distribuicoes_turno'
     AND COLUMN_NAME = 'categoria_snapshot') = 0,
  'ALTER TABLE `gorjeta_distribuicoes_turno` ADD COLUMN `categoria_snapshot` VARCHAR(20) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gorjeta_distribuicoes_turno_equipe'
     AND COLUMN_NAME = 'categoria_snapshot') = 0,
  'ALTER TABLE `gorjeta_distribuicoes_turno_equipe` ADD COLUMN `categoria_snapshot` VARCHAR(20) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'usuario_abertura_perfil_snapshot') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `usuario_abertura_perfil_snapshot` VARCHAR(20) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comandas'
     AND COLUMN_NAME = 'taxa_servico_incluir_caixa_admin_snapshot') = 0,
  'ALTER TABLE `comandas` ADD COLUMN `taxa_servico_incluir_caixa_admin_snapshot` TINYINT(1) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

-- NULL nos registros de rateio anteriores indica categoria histórica desconhecida.
