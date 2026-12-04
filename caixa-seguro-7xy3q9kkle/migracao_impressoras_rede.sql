CREATE TABLE IF NOT EXISTS `impressoras_producao` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `setor` VARCHAR(12) NOT NULL,
  `nome` VARCHAR(80) NOT NULL,
  `endereco_ip` VARCHAR(45) NOT NULL,
  `porta` SMALLINT UNSIGNED NOT NULL DEFAULT 9100,
  `ativo` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_impressoras_producao_setor` (`setor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `impressao_jobs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `comanda_id` INT(11) NOT NULL,
  `setor` VARCHAR(12) NOT NULL,
  `tipo` VARCHAR(16) NOT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending',
  `erro` VARCHAR(500) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `claimed_at` DATETIME DEFAULT NULL,
  `processed_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_impressao_jobs_queue` (`status`, `created_at`),
  KEY `idx_impressao_jobs_comanda` (`comanda_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `impressao_job_itens` (
  `job_id` BIGINT UNSIGNED NOT NULL,
  `item_id` INT(11) NOT NULL,
  `tipo` VARCHAR(16) NOT NULL,
  PRIMARY KEY (`job_id`, `item_id`, `tipo`),
  KEY `idx_impressao_job_itens_item_tipo` (`item_id`, `tipo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `configuracoes_sistema` (`chave`, `valor`, `descricao`)
SELECT 'printer_agent_last_seen_at', '', 'Última atividade da ponte local de impressão'
WHERE NOT EXISTS (
  SELECT 1 FROM `configuracoes_sistema` WHERE `chave` = 'printer_agent_last_seen_at'
);
