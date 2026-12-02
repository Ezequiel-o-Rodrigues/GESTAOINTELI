-- Cadastro central de funcionarios, contas de acesso opcionais e rateio por funcionario.
-- Execute depois de migracao_categoria_funcionarios.sql,
-- migracao_vinculo_garcons_usuario.sql e migracao_taxa_servico_duas_fatias.sql.
-- A tabela garcons permanece como identidade tecnica das comandas; os dados operacionais
-- e as contas passam a ter como fonte unica a tabela funcionarios.

CREATE TABLE IF NOT EXISTS `funcionarios` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `nome` VARCHAR(100) NOT NULL,
  `email` VARCHAR(190) DEFAULT NULL,
  `categoria` ENUM('cozinha', 'cumim', 'garcom', 'limpeza', 'caixa', 'admin', 'estoque', 'rh', 'outro') NOT NULL DEFAULT 'outro',
  `ativo` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_funcionarios_categoria_ativo` (`categoria`, `ativo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'garcons' AND COLUMN_NAME = 'email') = 0,
  'ALTER TABLE `garcons` ADD COLUMN `email` VARCHAR(190) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'garcons' AND COLUMN_NAME = 'categoria') = 0,
  'ALTER TABLE `garcons` ADD COLUMN `categoria` ENUM(''cozinha'', ''cumim'', ''garcom'', ''limpeza'') NOT NULL DEFAULT ''garcom''',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'garcons' AND COLUMN_NAME = 'usuario_id') = 0,
  'ALTER TABLE `garcons` ADD COLUMN `usuario_id` INT(11) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'garcons' AND COLUMN_NAME = 'funcionario_id') = 0,
  'ALTER TABLE `garcons` ADD COLUMN `funcionario_id` INT(11) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'funcionario_id') = 0,
  'ALTER TABLE `usuarios` ADD COLUMN `funcionario_id` INT(11) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

INSERT INTO `funcionarios` (`id`, `nome`, `email`, `categoria`, `ativo`, `created_at`)
SELECT g.`id`, g.`nome`, NULLIF(g.`email`, ''), g.`categoria`, COALESCE(g.`ativo`, 1), g.`created_at`
FROM `garcons` g
WHERE g.`funcionario_id` IS NULL
ON DUPLICATE KEY UPDATE
  `id` = VALUES(`id`);

UPDATE `garcons` SET `funcionario_id` = `id` WHERE `funcionario_id` IS NULL;

UPDATE `usuarios` u
JOIN `garcons` g ON g.`usuario_id` = u.`id`
SET u.`funcionario_id` = g.`funcionario_id`
WHERE u.`funcionario_id` IS NULL;

SET @funcionario_id_offset = (SELECT COALESCE(MAX(`id`), 0) FROM `garcons`);
INSERT INTO `funcionarios` (`id`, `nome`, `email`, `categoria`, `ativo`, `created_at`)
SELECT @funcionario_id_offset + u.`id`,
       u.`nome`,
       NULLIF(u.`email`, ''),
       CASE LOWER(u.`perfil`)
         WHEN 'admin' THEN 'admin'
         WHEN 'caixa' THEN 'caixa'
         WHEN 'estoque' THEN 'estoque'
         WHEN 'garcom' THEN 'garcom'
         ELSE 'outro'
       END,
       COALESCE(u.`ativo`, 1),
       u.`created_at`
FROM `usuarios` u
WHERE u.`funcionario_id` IS NULL
ON DUPLICATE KEY UPDATE `id` = VALUES(`id`);

UPDATE `usuarios` u
JOIN `funcionarios` f ON f.`id` = @funcionario_id_offset + u.`id`
SET u.`funcionario_id` = f.`id`
WHERE u.`funcionario_id` IS NULL;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'garcons'
     AND INDEX_NAME = 'uk_garcons_usuario') > 0,
  'ALTER TABLE `garcons` DROP INDEX `uk_garcons_usuario`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'garcons' AND COLUMN_NAME = 'usuario_id') > 0,
  'ALTER TABLE `garcons` DROP COLUMN `usuario_id`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'garcons' AND COLUMN_NAME = 'email') > 0,
  'ALTER TABLE `garcons` DROP COLUMN `email`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'garcons' AND COLUMN_NAME = 'categoria') > 0,
  'ALTER TABLE `garcons` DROP COLUMN `categoria`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'turnos_caixa_participantes'
     AND COLUMN_NAME = 'funcionario_id') = 0,
  'ALTER TABLE `turnos_caixa_participantes` ADD COLUMN `funcionario_id` INT(11) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

UPDATE `turnos_caixa_participantes` p
JOIN `usuarios` u ON u.`id` = p.`usuario_id`
SET p.`funcionario_id` = u.`funcionario_id`
WHERE p.`funcionario_id` IS NULL;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gorjeta_distribuicoes_turno'
     AND COLUMN_NAME = 'funcionario_id') = 0,
  'ALTER TABLE `gorjeta_distribuicoes_turno` ADD COLUMN `funcionario_id` INT(11) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

UPDATE `gorjeta_distribuicoes_turno` d
JOIN `usuarios` u ON u.`id` = d.`usuario_id`
SET d.`funcionario_id` = u.`funcionario_id`
WHERE d.`funcionario_id` IS NULL;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gorjeta_distribuicoes_comanda'
     AND COLUMN_NAME = 'funcionario_id') = 0,
  'ALTER TABLE `gorjeta_distribuicoes_comanda` ADD COLUMN `funcionario_id` INT(11) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

UPDATE `gorjeta_distribuicoes_comanda` d
JOIN `usuarios` u ON u.`id` = d.`usuario_id`
SET d.`funcionario_id` = u.`funcionario_id`
WHERE d.`funcionario_id` IS NULL;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios'
     AND INDEX_NAME = 'uk_usuarios_funcionario') = 0,
  'CREATE UNIQUE INDEX `uk_usuarios_funcionario` ON `usuarios` (`funcionario_id`)',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'garcons'
     AND INDEX_NAME = 'uk_garcons_funcionario') = 0,
  'CREATE UNIQUE INDEX `uk_garcons_funcionario` ON `garcons` (`funcionario_id`)',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

CREATE TABLE IF NOT EXISTS `turnos_caixa_participantes_equipe_funcionarios` (
  `turno_caixa_id` BIGINT UNSIGNED NOT NULL,
  `funcionario_id` INT(11) NOT NULL,
  `usuario_id` INT(11) DEFAULT NULL,
  `nome_snapshot` VARCHAR(100) NOT NULL,
  `perfil_snapshot` VARCHAR(20) DEFAULT NULL,
  `categoria_snapshot` VARCHAR(20) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`turno_caixa_id`, `funcionario_id`),
  KEY `idx_turnos_equipe_funcionario` (`funcionario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gorjeta_distribuicoes_turno_equipe_funcionarios` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `turno_caixa_id` BIGINT UNSIGNED NOT NULL,
  `funcionario_id` INT(11) NOT NULL,
  `usuario_id` INT(11) DEFAULT NULL,
  `funcionario_nome_snapshot` VARCHAR(100) NOT NULL,
  `categoria_snapshot` VARCHAR(20) NOT NULL,
  `valor_distribuido` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_gorjeta_turno_equipe_funcionario` (`turno_caixa_id`, `funcionario_id`),
  KEY `idx_gorjeta_turno_equipe_funcionario_data` (`funcionario_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `funcionarios` (`id`, `nome`, `categoria`, `ativo`, `created_at`)
SELECT @funcionario_id_offset + p.`usuario_id`, p.`nome_snapshot`,
       COALESCE(p.`categoria_snapshot`, 'outro'), 0, p.`created_at`
FROM `turnos_caixa_participantes_equipe` p
LEFT JOIN `usuarios` u ON u.`id` = p.`usuario_id`
WHERE u.`id` IS NULL
ON DUPLICATE KEY UPDATE `id` = VALUES(`id`);

INSERT IGNORE INTO `turnos_caixa_participantes_equipe_funcionarios`
  (`turno_caixa_id`, `funcionario_id`, `usuario_id`, `nome_snapshot`, `perfil_snapshot`, `categoria_snapshot`, `created_at`)
SELECT p.`turno_caixa_id`, f.`id`, u.`id`, p.`nome_snapshot`,
       p.`perfil_snapshot`, COALESCE(p.`categoria_snapshot`, f.`categoria`), p.`created_at`
FROM `turnos_caixa_participantes_equipe` p
LEFT JOIN `usuarios` u ON u.`id` = p.`usuario_id`
JOIN `funcionarios` f ON f.`id` = COALESCE(u.`funcionario_id`, @funcionario_id_offset + p.`usuario_id`);

-- Verificacoes:
-- SELECT COUNT(*) AS funcionarios FROM `funcionarios`;
-- SELECT COUNT(*) AS contas_sem_funcionario FROM `usuarios` WHERE `funcionario_id` IS NULL;
-- SELECT COUNT(*) AS garcons_sem_funcionario FROM `garcons` WHERE `funcionario_id` IS NULL;
