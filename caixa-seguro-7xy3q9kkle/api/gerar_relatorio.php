<?php
require_once __DIR__ . '/../includes/api-auth.php';
require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');

function relatorioJson(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function relatorioTableExists(PDO $db, string $table): bool
{
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function relatorioColumnExists(PDO $db, string $table, string $column): bool
{
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function relatorioFirstColumn(PDO $db, string $table, array $candidates): ?string
{
    foreach ($candidates as $column) {
        if (relatorioColumnExists($db, $table, $column)) {
            return $column;
        }
    }

    return null;
}

function relatorioRequireSchema(PDO $db, array $required): void
{
    foreach ($required as $table => $columns) {
        if (!relatorioTableExists($db, $table)) {
            throw new DomainException("O relatório requer a tabela '{$table}', que não existe neste tenant.");
        }

        foreach ($columns as $column) {
            if (!relatorioColumnExists($db, $table, $column)) {
                throw new DomainException("O relatório requer a coluna '{$table}.{$column}', que não existe neste tenant.");
            }
        }
    }
}

function relatorioDate(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    $errors = DateTime::getLastErrors();
    return $date !== false
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $date->format('Y-m-d') === $value;
}

function relatorioComandaPeriodoSql(): string
{
    return "(
        (c.data_finalizacao IS NOT NULL
            AND c.data_finalizacao >= :inicio_finalizacao
            AND c.data_finalizacao < DATE_ADD(:fim_finalizacao, INTERVAL 1 DAY))
        OR
        (c.data_finalizacao IS NULL
            AND c.data_venda >= :inicio_venda
            AND c.data_venda < DATE_ADD(:fim_venda, INTERVAL 1 DAY))
    )";
}

function relatorioComandaPeriodoParams(string $inicio, string $fim): array
{
    return [
        ':inicio_finalizacao' => $inicio,
        ':fim_finalizacao' => $fim,
        ':inicio_venda' => $inicio,
        ':fim_venda' => $fim,
    ];
}

function relatorioRun(PDO $db, string $sql, array $params = []): array
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function relatorioColumn(string $key, string $title, string $type = 'texto'): array
{
    return ['chave' => $key, 'titulo' => $title, 'tipo' => $type];
}

function relatorioVendas(PDO $db, string $inicio, string $fim): array
{
    relatorioRequireSchema($db, [
        'comandas' => ['id', 'status', 'data_venda', 'data_finalizacao'],
        'itens_comanda' => ['comanda_id', 'produto_id', 'quantidade', 'preco_unitario', 'subtotal'],
        'produtos' => ['id', 'nome', 'categoria_id'],
        'categorias' => ['id', 'nome'],
    ]);

    $cancelFilter = relatorioColumnExists($db, 'itens_comanda', 'cancelado_em')
        ? ' AND ic.cancelado_em IS NULL'
        : '';
    $rows = relatorioRun(
        $db,
        "SELECT p.id AS produto_id, p.nome AS produto, COALESCE(cat.nome, 'Sem categoria') AS categoria,
                SUM(ic.quantidade) AS quantidade,
                SUM(ic.subtotal) / NULLIF(SUM(ic.quantidade), 0) AS preco_medio,
                SUM(ic.subtotal) AS faturamento
         FROM comandas c
         JOIN itens_comanda ic ON ic.comanda_id = c.id{$cancelFilter}
         JOIN produtos p ON p.id = ic.produto_id
         LEFT JOIN categorias cat ON cat.id = p.categoria_id
         WHERE c.status = 'fechada'
           AND " . relatorioComandaPeriodoSql() . "
         GROUP BY p.id, p.nome, cat.nome
         ORDER BY faturamento DESC",
        relatorioComandaPeriodoParams($inicio, $fim)
    );

    $faturamento = array_sum(array_map(static function (array $row): float {
        return (float) $row['faturamento'];
    }, $rows));

    foreach ($rows as &$row) {
        $row['percentual'] = $faturamento > 0 ? (float) $row['faturamento'] * 100 / $faturamento : 0;
    }
    unset($row);

    return [
        'colunas' => [
            relatorioColumn('produto', 'Produto'),
            relatorioColumn('categoria', 'Categoria'),
            relatorioColumn('quantidade', 'Quantidade', 'numero'),
            relatorioColumn('preco_medio', 'Preço médio', 'moeda'),
            relatorioColumn('faturamento', 'Faturamento', 'moeda'),
            relatorioColumn('percentual', 'Participação', 'percentual'),
        ],
        'linhas' => $rows,
        'totais' => [
            'produto' => 'Total Geral',
            'quantidade' => array_sum(array_map(static function (array $row): int {
                return (int) $row['quantidade'];
            }, $rows)),
            'preco_medio' => array_sum(array_map(static function (array $row): float {
                return (float) $row['faturamento'];
            }, $rows)) / max(1, array_sum(array_map(static function (array $row): int {
                return (int) $row['quantidade'];
            }, $rows))),
            'faturamento' => $faturamento,
            'percentual' => $faturamento > 0 ? 100 : 0,
        ],
        'kpis_resumo' => [
            'itens_vendidos' => array_sum(array_map(static function (array $row): int {
                return (int) $row['quantidade'];
            }, $rows)),
            'faturamento' => $faturamento,
        ],
        'dados_grafico' => [
            'labels' => array_column(array_slice($rows, 0, 10), 'produto'),
            'valores' => array_map('floatval', array_column(array_slice($rows, 0, 10), 'faturamento')),
        ],
    ];
}

function relatorioFechamentoTurnos(PDO $db, string $inicio, string $fim): array
{
    relatorioRequireSchema($db, [
        'turnos_caixa' => ['id', 'data_abertura', 'data_fechamento', 'status', 'aberto_por_nome_snapshot'],
        'comandas' => ['turno_caixa_id', 'status', 'valor_total', 'data_finalizacao'],
    ]);

    $paymentColumn = relatorioFirstColumn($db, 'comandas', ['forma_pagamento', 'metodo_pagamento']);
    $expectedColumn = relatorioFirstColumn($db, 'turnos_caixa', ['valor_esperado']);
    $countedColumn = relatorioFirstColumn($db, 'turnos_caixa', ['valor_conferido', 'valor_contado']);
    $hasTurnNameSnapshot = relatorioColumnExists($db, 'turnos_caixa', 'turno_nome_snapshot');
    $hasExceptionReason = relatorioColumnExists($db, 'turnos_caixa', 'abertura_excepcional_justificativa');

    $select = [
        't.id AS turno_id',
        't.aberto_por_nome_snapshot AS operador',
        't.data_abertura',
        't.data_fechamento',
        'COUNT(c.id) AS comandas_fechadas',
        'COALESCE(SUM(c.valor_total), 0) AS faturamento',
    ];
    $groupBy = [
        't.id',
        't.aberto_por_nome_snapshot',
        't.data_abertura',
        't.data_fechamento',
    ];
    $columns = [
        relatorioColumn('turno_id', 'Turno', 'numero'),
        relatorioColumn('operador', 'Operador'),
        relatorioColumn('data_abertura', 'Abertura', 'data'),
        relatorioColumn('data_fechamento', 'Fechamento', 'data'),
        relatorioColumn('comandas_fechadas', 'Comandas fechadas', 'numero'),
        relatorioColumn('faturamento', 'Faturamento', 'moeda'),
    ];
    $totals = [
        'turno_id' => 'Total Geral',
        'comandas_fechadas' => 0,
        'faturamento' => 0,
    ];

    if ($hasTurnNameSnapshot) {
        $select[] = "COALESCE(NULLIF(t.turno_nome_snapshot, ''), CONCAT('Turno #', t.id)) AS turno_nome";
        $groupBy[] = 't.turno_nome_snapshot';
        $columns[] = relatorioColumn('turno_nome', 'Nome do turno');
        $totals['turno_nome'] = 'Total Geral';
    }

    if ($hasExceptionReason) {
        $select[] = 't.abertura_excepcional_justificativa AS justificativa_excecao';
        $groupBy[] = 't.abertura_excepcional_justificativa';
        $columns[] = relatorioColumn('justificativa_excecao', 'Justificativa de exceção');
        $totals['justificativa_excecao'] = '';
    }

    if ($paymentColumn !== null) {
        $select[] = "COALESCE(SUM(CASE WHEN LOWER(c.`{$paymentColumn}`) = 'dinheiro' THEN c.valor_total ELSE 0 END), 0) AS dinheiro";
        $select[] = "COALESCE(SUM(CASE WHEN LOWER(c.`{$paymentColumn}`) = 'pix' THEN c.valor_total ELSE 0 END), 0) AS pix";
        $select[] = "COALESCE(SUM(CASE WHEN LOWER(c.`{$paymentColumn}`) IN ('credito', 'crédito', 'cartao_credito', 'cartão de crédito', 'cartao de credito') THEN c.valor_total ELSE 0 END), 0) AS credito";
        $select[] = "COALESCE(SUM(CASE WHEN LOWER(c.`{$paymentColumn}`) IN ('debito', 'débito', 'cartao_debito', 'cartão de débito', 'cartao de debito') THEN c.valor_total ELSE 0 END), 0) AS debito";
        $columns[] = relatorioColumn('dinheiro', 'Dinheiro', 'moeda');
        $columns[] = relatorioColumn('pix', 'PIX', 'moeda');
        $columns[] = relatorioColumn('credito', 'Crédito', 'moeda');
        $columns[] = relatorioColumn('debito', 'Débito', 'moeda');
        $totals['dinheiro'] = 0;
        $totals['pix'] = 0;
        $totals['credito'] = 0;
        $totals['debito'] = 0;
    }

    if ($expectedColumn !== null) {
        $select[] = "t.`{$expectedColumn}` AS valor_esperado";
        $groupBy[] = "t.`{$expectedColumn}`";
        $columns[] = relatorioColumn('valor_esperado', 'Valor esperado', 'moeda');
        $totals['valor_esperado'] = 0;
    }

    if ($countedColumn !== null) {
        $select[] = "t.`{$countedColumn}` AS valor_conferido";
        $groupBy[] = "t.`{$countedColumn}`";
        $columns[] = relatorioColumn('valor_conferido', 'Valor conferido', 'moeda');
        $totals['valor_conferido'] = 0;
    }

    if ($expectedColumn !== null && $countedColumn !== null) {
        $select[] = "t.`{$countedColumn}` - t.`{$expectedColumn}` AS diferenca";
        $columns[] = relatorioColumn('diferenca', 'Diferença', 'moeda');
        $totals['diferenca'] = 0;
    }

    $rows = relatorioRun(
        $db,
        'SELECT ' . implode(",\n                ", $select) . "
         FROM turnos_caixa t
         LEFT JOIN comandas c ON c.turno_caixa_id = t.id
              AND c.status = 'fechada'
         WHERE t.data_abertura >= :inicio
           AND t.data_abertura < DATE_ADD(:fim, INTERVAL 1 DAY)
         GROUP BY " . implode(', ', $groupBy) . "
         ORDER BY t.data_abertura DESC",
        [':inicio' => $inicio, ':fim' => $fim]
    );

    foreach (array_keys($totals) as $key) {
        if (!in_array($key, ['turno_id', 'turno_nome', 'justificativa_excecao'], true)) {
            $totals[$key] = array_sum(array_column($rows, $key));
        }
    }

    return [
        'colunas' => $columns,
        'linhas' => $rows,
        'totais' => $totals,
    ];
}

function relatorioMetas(PDO $db, string $inicio, string $fim): array
{
    relatorioRequireSchema($db, [
        'metas_vendas' => ['id', 'titulo', 'valor_alvo', 'data_inicio', 'data_fim', 'status'],
        'comandas' => ['id', 'status', 'valor_total', 'data_finalizacao', 'data_venda'],
    ]);

    $rows = relatorioRun(
        $db,
        "SELECT m.id, m.titulo, m.data_inicio, m.data_fim, m.valor_alvo,
                COALESCE(SUM(c.valor_total), 0) AS faturamento_realizado
         FROM metas_vendas m
         LEFT JOIN comandas c ON c.status = 'fechada'
              AND (
                  (c.data_finalizacao IS NOT NULL
                   AND c.data_finalizacao >= GREATEST(m.data_inicio, :inicio_finalizacao)
                   AND c.data_finalizacao < DATE_ADD(LEAST(m.data_fim, :fim_finalizacao), INTERVAL 1 DAY))
                  OR
                  (c.data_finalizacao IS NULL
                   AND c.data_venda >= GREATEST(m.data_inicio, :inicio_venda)
                   AND c.data_venda < DATE_ADD(LEAST(m.data_fim, :fim_venda), INTERVAL 1 DAY))
              )
         WHERE m.status = 'ativa'
           AND m.data_inicio <= :fim_meta AND m.data_fim >= :inicio_meta
         GROUP BY m.id, m.titulo, m.data_inicio, m.data_fim, m.valor_alvo
         ORDER BY m.data_inicio DESC, m.id",
        [
            ':inicio_finalizacao' => $inicio,
            ':fim_finalizacao' => $fim,
            ':inicio_venda' => $inicio,
            ':fim_venda' => $fim,
            ':fim_meta' => $fim,
            ':inicio_meta' => $inicio,
        ]
    );

    foreach ($rows as &$row) {
        $meta = (float) $row['valor_alvo'];
        $realizado = (float) $row['faturamento_realizado'];
        $row['diferenca'] = $realizado - $meta;
        $row['atingimento'] = $meta > 0 ? $realizado * 100 / $meta : 0;
        $row['status_meta'] = $row['atingimento'] >= 100 ? 'Atingida' : 'Abaixo da meta';
    }
    unset($row);

    return [
        'colunas' => [
            relatorioColumn('titulo', 'Meta'),
            relatorioColumn('data_inicio', 'Início', 'data'),
            relatorioColumn('data_fim', 'Fim', 'data'),
            relatorioColumn('valor_alvo', 'Meta estabelecida', 'moeda'),
            relatorioColumn('faturamento_realizado', 'Faturamento realizado', 'moeda'),
            relatorioColumn('diferenca', 'Diferença', 'moeda'),
            relatorioColumn('atingimento', 'Atingimento', 'percentual'),
            relatorioColumn('status_meta', 'Status', 'status'),
        ],
        'linhas' => $rows,
        'totais' => [
            'titulo' => 'Total Geral',
            'valor_alvo' => array_sum(array_column($rows, 'valor_alvo')),
            'faturamento_realizado' => array_sum(array_column($rows, 'faturamento_realizado')),
            'diferenca' => array_sum(array_column($rows, 'diferenca')),
            'atingimento' => array_sum(array_column($rows, 'valor_alvo')) > 0
                ? array_sum(array_column($rows, 'faturamento_realizado')) * 100 / array_sum(array_column($rows, 'valor_alvo'))
                : 0,
        ],
    ];
}

function relatorioEngenharia(PDO $db, string $inicio, string $fim): array
{
    relatorioRequireSchema($db, [
        'comandas' => ['id', 'status', 'data_venda', 'data_finalizacao'],
        'itens_comanda' => ['comanda_id', 'produto_id', 'quantidade', 'preco_unitario', 'subtotal'],
        'produtos' => ['id', 'nome', 'categoria_id'],
        'categorias' => ['id', 'nome'],
    ]);
    $custoExpression = relatorioColumnExists($db, 'produtos', 'custo') ? 'p.custo' : 'NULL';
    $custoGroup = $custoExpression === 'p.custo' ? ', p.custo' : '';
    $cancelFilter = relatorioColumnExists($db, 'itens_comanda', 'cancelado_em')
        ? ' AND ic.cancelado_em IS NULL'
        : '';
    $rows = relatorioRun(
        $db,
        "SELECT p.id AS produto_id, p.nome AS produto, COALESCE(cat.nome, 'Sem categoria') AS categoria,
                SUM(ic.quantidade) AS quantidade, {$custoExpression} AS custo_unitario,
                SUM(ic.preco_unitario * ic.quantidade) / NULLIF(SUM(ic.quantidade), 0) AS preco_medio,
                (SUM(ic.preco_unitario * ic.quantidade) / NULLIF(SUM(ic.quantidade), 0)) - {$custoExpression} AS margem_unitaria,
                ((SUM(ic.preco_unitario * ic.quantidade) / NULLIF(SUM(ic.quantidade), 0)) - {$custoExpression})
                    * SUM(ic.quantidade) AS lucro_bruto
         FROM comandas c
         JOIN itens_comanda ic ON ic.comanda_id = c.id{$cancelFilter}
         JOIN produtos p ON p.id = ic.produto_id
         LEFT JOIN categorias cat ON cat.id = p.categoria_id
         WHERE c.status = 'fechada'
           AND " . relatorioComandaPeriodoSql() . "
         GROUP BY p.id, p.nome, cat.nome{$custoGroup}
         ORDER BY lucro_bruto DESC",
        relatorioComandaPeriodoParams($inicio, $fim)
    );

    $rowsComCusto = array_values(array_filter($rows, static function (array $row): bool {
        return $row['custo_unitario'] !== null;
    }));
    $quantidadeComCusto = array_sum(array_map(static function (array $row): float {
        return (float) $row['quantidade'];
    }, $rowsComCusto));
    $resultadoBrutoConhecido = array_sum(array_map(static function (array $row): float {
        return (float) $row['lucro_bruto'];
    }, $rowsComCusto));
    $custoTotalConhecido = array_sum(array_map(static function (array $row): float {
        return (float) $row['custo_unitario'] * (float) $row['quantidade'];
    }, $rowsComCusto));
    $mediaVolume = count($rowsComCusto) > 0
        ? $quantidadeComCusto / count($rowsComCusto)
        : 0;
    $mediaMargem = count($rowsComCusto) > 0
        ? array_sum(array_map(static function (array $row): float { return (float) $row['margem_unitaria']; }, $rowsComCusto)) / count($rowsComCusto)
        : 0;
    $classificacaoComparativaDisponivel = count($rowsComCusto) >= 2;

    foreach ($rows as &$row) {
        if ($row['custo_unitario'] === null) {
            $row['classificacao'] = 'Sem custo';
            continue;
        }
        if (!$classificacaoComparativaDisponivel) {
            $row['classificacao'] = 'Sem base comparativa';
            continue;
        }
        $volumeAlto = (float) $row['quantidade'] >= $mediaVolume;
        $margemAlta = (float) $row['margem_unitaria'] >= $mediaMargem;
        $row['classificacao'] = $volumeAlto
            ? ($margemAlta ? 'Estrela' : 'Burro de Carga')
            : ($margemAlta ? 'Quebra-Cabeça' : 'Cão');
    }
    unset($row);

    return [
        'descricao' => 'A margem bruta é estimada apenas para produtos com custo informado. O custo atual do cadastro é aplicado também às vendas históricas; impostos, taxas, mão de obra e ficha técnica não estão incluídos. A classificação compara as médias do período e só é calculada quando há pelo menos dois produtos com custo.',
        'colunas' => [
            relatorioColumn('produto', 'Produto'),
            relatorioColumn('categoria', 'Categoria'),
            relatorioColumn('quantidade', 'Volume', 'numero'),
            relatorioColumn('custo_unitario', 'Custo unitário', 'moeda'),
            relatorioColumn('preco_medio', 'Preço médio', 'moeda'),
            relatorioColumn('margem_unitaria', 'Margem bruta unitária estimada', 'moeda'),
            relatorioColumn('lucro_bruto', 'Margem bruta total estimada', 'moeda'),
            relatorioColumn('classificacao', 'Classificação', 'status'),
        ],
        'linhas' => $rows,
        'totais' => [
            'produto' => 'Total Geral',
            'quantidade' => array_sum(array_column($rows, 'quantidade')),
            'custo_unitario' => $quantidadeComCusto > 0
                ? $custoTotalConhecido / $quantidadeComCusto
                : null,
            'preco_medio' => array_sum(array_map(static function (array $row): float {
                return (float) $row['preco_medio'] * (int) $row['quantidade'];
            }, $rows)) / max(1, array_sum(array_column($rows, 'quantidade'))),
            'margem_unitaria' => $quantidadeComCusto > 0
                ? $resultadoBrutoConhecido / $quantidadeComCusto
                : null,
            'lucro_bruto' => $quantidadeComCusto > 0 ? $resultadoBrutoConhecido : null,
        ],
    ];
}

function relatorioGiroMesas(PDO $db, string $inicio, string $fim): array
{
    relatorioRequireSchema($db, [
        'comandas' => ['id', 'status', 'valor_total', 'created_at', 'data_finalizacao', 'data_venda', 'mesa_id'],
        'mesas' => ['id', 'numero'],
    ]);

    $rows = relatorioRun(
        $db,
        "SELECT COALESCE(m.numero, 'Sem mesa') AS mesa,
                CONCAT(LPAD(HOUR(COALESCE(c.data_finalizacao, c.data_venda)), 2, '0'), 'h-', LPAD(HOUR(COALESCE(c.data_finalizacao, c.data_venda)) + 1, 2, '0'), 'h') AS faixa_horaria,
                COUNT(*) AS comandas_fechadas,
                AVG(c.valor_total) AS ticket_medio,
                AVG(TIMESTAMPDIFF(MINUTE, c.created_at, COALESCE(c.data_finalizacao, c.data_venda))) AS permanencia_media_minutos,
                SUM(c.valor_total) AS faturamento
         FROM comandas c
         LEFT JOIN mesas m ON m.id = c.mesa_id
         WHERE c.status = 'fechada'
           AND (
               (c.data_finalizacao IS NOT NULL
                AND c.data_finalizacao >= :inicio_finalizacao
                AND c.data_finalizacao < DATE_ADD(:fim_finalizacao, INTERVAL 1 DAY))
               OR
               (c.data_finalizacao IS NULL
                AND c.data_venda >= :inicio_venda
                AND c.data_venda < DATE_ADD(:fim_venda, INTERVAL 1 DAY))
           )
         GROUP BY m.id, m.numero, HOUR(COALESCE(c.data_finalizacao, c.data_venda))
         ORDER BY HOUR(COALESCE(c.data_finalizacao, c.data_venda)), m.numero",
        [
            ':inicio_finalizacao' => $inicio, ':fim_finalizacao' => $fim,
            ':inicio_venda' => $inicio, ':fim_venda' => $fim,
        ]
    );

    $totalComandas = array_sum(array_column($rows, 'comandas_fechadas'));
    return [
        'colunas' => [
            relatorioColumn('faixa_horaria', 'Faixa horária'),
            relatorioColumn('mesa', 'Mesa'),
            relatorioColumn('comandas_fechadas', 'Comandas fechadas', 'numero'),
            relatorioColumn('ticket_medio', 'Ticket médio', 'moeda'),
            relatorioColumn('permanencia_media_minutos', 'Permanência média (min)', 'numero'),
            relatorioColumn('faturamento', 'Faturamento', 'moeda'),
        ],
        'linhas' => $rows,
        'totais' => [
            'faixa_horaria' => 'Total Geral',
            'comandas_fechadas' => $totalComandas,
            'ticket_medio' => $totalComandas > 0
                ? array_sum(array_column($rows, 'faturamento')) / $totalComandas
                : 0,
            'permanencia_media_minutos' => $totalComandas > 0
                ? array_sum(array_map(static function (array $row): float {
                    return (float) $row['permanencia_media_minutos'] * (int) $row['comandas_fechadas'];
                }, $rows)) / $totalComandas
                : 0,
            'faturamento' => array_sum(array_column($rows, 'faturamento')),
        ],
    ];
}

function relatorioGorjetas(PDO $db, string $inicio, string $fim): array
{
    relatorioRequireSchema($db, [
        'gorjeta_distribuicoes_turno' => ['turno_caixa_id', 'usuario_id', 'usuario_nome_snapshot', 'valor_distribuido'],
        'turnos_caixa_participantes' => ['turno_caixa_id', 'funcionario_id'],
        'turnos_caixa' => ['id', 'status', 'data_fechamento', 'total_taxa_servico'],
        'comandas' => ['turno_caixa_id', 'status'],
        'funcionarios' => ['id', 'nome', 'categoria'],
    ]);
    $employeeColumn = relatorioColumnExists($db, 'gorjeta_distribuicoes_turno', 'funcionario_id')
        ? 'funcionario_id'
        : null;
    if ($employeeColumn === null) {
        throw new DomainException('A tabela gorjeta_distribuicoes_turno não está vinculada a funcionarios.');
    }

    $rows = relatorioRun(
        $db,
        "SELECT f.nome AS funcionario, f.categoria AS funcao,
                COUNT(DISTINCT d.turno_caixa_id) AS turnos_trabalhados,
                SUM(t.total_taxa_servico) AS base_calculo,
                SUM(d.valor_distribuido) AS valor_liquido
         FROM gorjeta_distribuicoes_turno d
         JOIN turnos_caixa t ON t.id = d.turno_caixa_id AND t.status = 'fechado'
         JOIN funcionarios f ON f.id = d.`{$employeeColumn}`
         JOIN turnos_caixa_participantes tp
              ON tp.turno_caixa_id = d.turno_caixa_id AND tp.funcionario_id = d.`{$employeeColumn}`
         WHERE t.data_fechamento >= :inicio
           AND t.data_fechamento < DATE_ADD(:fim, INTERVAL 1 DAY)
           AND EXISTS (
               SELECT 1 FROM comandas c
               WHERE c.turno_caixa_id = t.id AND c.status = 'fechada'
           )
         GROUP BY f.id, f.nome, f.categoria
         ORDER BY valor_liquido DESC, f.nome",
        [':inicio' => $inicio, ':fim' => $fim]
    );
    $baseRows = relatorioRun(
        $db,
        "SELECT COALESCE(SUM(t.total_taxa_servico), 0) AS total
         FROM turnos_caixa t
         WHERE t.status = 'fechado'
           AND t.data_fechamento >= :inicio
           AND t.data_fechamento < DATE_ADD(:fim, INTERVAL 1 DAY)
           AND EXISTS (
               SELECT 1 FROM gorjeta_distribuicoes_turno d
               WHERE d.turno_caixa_id = t.id
           )
           AND EXISTS (
               SELECT 1 FROM comandas c
               WHERE c.turno_caixa_id = t.id AND c.status = 'fechada'
           )",
        [':inicio' => $inicio, ':fim' => $fim]
    );

    return [
        'colunas' => [
            relatorioColumn('funcionario', 'Funcionário'),
            relatorioColumn('funcao', 'Função'),
            relatorioColumn('turnos_trabalhados', 'Turnos trabalhados', 'numero'),
            relatorioColumn('base_calculo', 'Base de serviço nos turnos', 'moeda'),
            relatorioColumn('valor_liquido', 'Valor líquido a receber', 'moeda'),
        ],
        'linhas' => $rows,
        'totais' => [
            'funcionario' => 'Total Geral',
            'turnos_trabalhados' => array_sum(array_column($rows, 'turnos_trabalhados')),
            'base_calculo' => (float) ($baseRows[0]['total'] ?? 0),
            'valor_liquido' => array_sum(array_column($rows, 'valor_liquido')),
        ],
    ];
}

function relatorioDesempenhoGarcons(PDO $db, string $inicio, string $fim): array
{
    relatorioRequireSchema($db, [
        'comandas' => ['id', 'status', 'valor_total', 'data_venda', 'data_finalizacao', 'garcom_id'],
        'garcons' => ['id', 'nome'],
    ]);

    $hasGarcomUsuario = relatorioColumnExists($db, 'comandas', 'garcom_usuario_id')
        && relatorioTableExists($db, 'usuarios')
        && relatorioColumnExists($db, 'usuarios', 'id')
        && relatorioColumnExists($db, 'usuarios', 'nome');
    $usuarioJoin = $hasGarcomUsuario
        ? 'LEFT JOIN usuarios u ON u.id = c.garcom_usuario_id'
        : '';
    $garcomNome = $hasGarcomUsuario ? 'COALESCE(u.nome, g.nome)' : 'g.nome';
    $garcomFilter = $hasGarcomUsuario
        ? '(u.id IS NOT NULL OR g.id IS NOT NULL)'
        : 'g.id IS NOT NULL';

    if ($hasGarcomUsuario) {
        $usuarioFuncionario = relatorioColumnExists($db, 'usuarios', 'funcionario_id')
            ? 'u.funcionario_id'
            : 'NULL';
        $garcomFuncionario = relatorioColumnExists($db, 'garcons', 'funcionario_id')
            ? 'g.funcionario_id'
            : 'NULL';
        $funcionarioId = "COALESCE({$usuarioFuncionario}, {$garcomFuncionario})";
        $garcomIdentidade = "CASE
            WHEN {$funcionarioId} IS NOT NULL THEN CONCAT('funcionario:', {$funcionarioId})
            WHEN u.id IS NOT NULL THEN CONCAT('usuario:', u.id)
            ELSE CONCAT('garcom:', g.id)
        END";
    } else {
        $garcomIdentidade = "CONCAT('garcom:', g.id)";
    }

    $rows = relatorioRun(
        $db,
        "SELECT {$garcomNome} AS garcom, COUNT(c.id) AS comandas_atendidas,
                SUM(c.valor_total) AS faturamento,
                AVG(c.valor_total) AS ticket_medio
         FROM comandas c
         LEFT JOIN garcons g ON g.id = c.garcom_id
         {$usuarioJoin}
         WHERE c.status = 'fechada'
           AND {$garcomFilter}
           AND " . relatorioComandaPeriodoSql() . "
         GROUP BY {$garcomIdentidade}, {$garcomNome}
         ORDER BY faturamento DESC",
        relatorioComandaPeriodoParams($inicio, $fim)
    );

    $totalComandas = array_sum(array_column($rows, 'comandas_atendidas'));
    $totalFaturamento = array_sum(array_column($rows, 'faturamento'));
    return [
        'colunas' => [
            relatorioColumn('garcom', 'Garçom'),
            relatorioColumn('comandas_atendidas', 'Comandas atendidas', 'numero'),
            relatorioColumn('faturamento', 'Faturamento', 'moeda'),
            relatorioColumn('ticket_medio', 'Ticket médio', 'moeda'),
        ],
        'linhas' => $rows,
        'totais' => [
            'garcom' => 'Total Geral',
            'comandas_atendidas' => $totalComandas,
            'faturamento' => $totalFaturamento,
            'ticket_medio' => $totalComandas > 0 ? $totalFaturamento / $totalComandas : 0,
        ],
    ];
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$inicio = (string) ($input['data_inicio'] ?? '');
$fim = (string) ($input['data_fim'] ?? '');
$tipo = (string) ($input['tipo_relatorio'] ?? $input['tipo'] ?? '');
$aliases = [
    'vendas' => 'vendas_periodo',
    'produtos' => 'vendas_periodo',
];
$tipo = $aliases[$tipo] ?? $tipo;

if (!relatorioDate($inicio) || !relatorioDate($fim) || $inicio > $fim) {
    relatorioJson(422, ['success' => false, 'message' => 'Informe um período válido, com data inicial menor ou igual à final.']);
}

$relatorios = [
    'vendas_periodo' => 'relatorioVendas',
    'fechamento_turnos' => 'relatorioFechamentoTurnos',
    'metas_vendas' => 'relatorioMetas',
    'engenharia_cardapio' => 'relatorioEngenharia',
    'giro_mesas_horarios' => 'relatorioGiroMesas',
    'repasse_gorjetas' => 'relatorioGorjetas',
    'desempenho_garcons' => 'relatorioDesempenhoGarcons',
];

if (!isset($relatorios[$tipo])) {
    relatorioJson(422, ['success' => false, 'message' => 'Tipo de relatório inválido.']);
}

try {
    $database = new Database();
    $db = $database->getConnection();
    if (!$db instanceof PDO) {
        throw new RuntimeException('Conexão indisponível.');
    }

    $payload = $relatorios[$tipo]($db, $inicio, $fim);
    $payload['success'] = true;
    $payload['tipo_relatorio'] = $tipo;
    $payload['periodo'] = ['data_inicio' => $inicio, 'data_fim' => $fim];
    $payload['data'] = $payload['linhas'];
    $payload['total'] = count($payload['linhas']);
    relatorioJson(200, $payload);
} catch (DomainException $error) {
    relatorioJson(422, ['success' => false, 'message' => $error->getMessage()]);
} catch (Throwable $error) {
    error_log('Falha ao gerar relatório gerencial: ' . $error->getMessage());
    relatorioJson(500, ['success' => false, 'message' => 'Não foi possível gerar o relatório. Verifique a configuração do banco e tente novamente.']);
}
