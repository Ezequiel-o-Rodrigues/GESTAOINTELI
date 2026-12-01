-- Registra a modalidade de distribuição desejada para implementação futura.
-- A configuração não altera o cálculo atual da gorjeta.

INSERT INTO `configuracoes_sistema` (`chave`, `valor`, `descricao`)
VALUES ('tip_distribution_mode', 'pessoal', 'Modalidade de distribuição da gorjeta')
ON DUPLICATE KEY UPDATE `chave` = `chave`;
