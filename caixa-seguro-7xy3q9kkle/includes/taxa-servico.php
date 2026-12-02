<?php
function obterConfiguracaoTaxaServico(PDO $db): array
{
    $stmt = $db->prepare(
        "SELECT chave, valor
         FROM configuracoes_sistema
         WHERE chave IN (
             'tip_enabled', 'tip_rate_percent', 'tip_distribution_mode', 'tip_cash_admin_enabled',
             'percentual_taxa_garcons', 'percentual_taxa_equipe'
         )"
    );
    $stmt->execute();
    $config = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $config[$row['chave']] = $row['valor'];
    }

    $mode = $config['tip_distribution_mode'] ?? null;
    $waiterRate = $config['percentual_taxa_garcons'] ?? $config['tip_rate_percent'] ?? null;
    $teamRate = $config['percentual_taxa_equipe'] ?? '0';
    if (!isset($config['tip_enabled'], $config['tip_cash_admin_enabled'])
        || !in_array($mode, ['global', 'por_mesa', 'pessoal'], true)
        || !is_numeric($waiterRate) || (float) $waiterRate < 0 || (float) $waiterRate > 100
        || !is_numeric($teamRate) || (float) $teamRate < 0 || (float) $teamRate > 100
        || (float) $waiterRate + (float) $teamRate > 100
        || !in_array($config['tip_enabled'], ['0', '1'], true)
        || !in_array($config['tip_cash_admin_enabled'], ['0', '1'], true)) {
        throw new RuntimeException('As configurações da taxa de serviço estão incompletas ou inválidas. A soma dos percentuais não pode exceder 100%.');
    }

    return [
        'enabled' => $config['tip_enabled'] === '1',
        'waiter_rate_percent' => (float) $waiterRate,
        'team_rate_percent' => (float) $teamRate,
        'mode' => $mode,
        'cash_admin_enabled' => $config['tip_cash_admin_enabled'] === '1'
    ];
}

function taxaServicoExigeTurno(array $config): bool
{
    if (!$config['enabled']) {
        return false;
    }

    return $config['team_rate_percent'] > 0
        || ($config['mode'] === 'global' && $config['waiter_rate_percent'] > 0);
}

function buscarUsuarioAuditoria(PDO $db, int $usuarioId): array
{
    $stmt = $db->prepare('SELECT id, nome, perfil FROM usuarios WHERE id = ? AND ativo = 1');
    $stmt->execute([$usuarioId]);
    $usuario = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$usuario) {
        throw new DomainException('O usuário responsável não está ativo.');
    }

    return [
        'id' => (int) $usuario['id'],
        'nome' => (string) $usuario['nome'],
        'perfil' => strtolower((string) $usuario['perfil'])
    ];
}

function usuarioGeraTaxaServico(string $perfil, bool $caixaAdminHabilitado): bool
{
    $perfil = strtolower(trim($perfil));
    return $caixaAdminHabilitado || !in_array($perfil, ['caixa', 'admin'], true);
}

function obterFuncionariosElegiveisTaxa(PDO $db, ?string $categoria = null): array
{
    if ($categoria !== null && $categoria !== 'garcom') {
        throw new InvalidArgumentException('Categoria de funcionário inválida.');
    }

    $where = $categoria === 'garcom'
        ? "f.categoria = 'garcom' AND u.id IS NOT NULL AND u.perfil = 'garcom'"
        : "f.categoria <> 'garcom'";
    $stmt = $db->prepare(
        'SELECT f.id AS funcionario_id, f.nome AS funcionario_nome, f.categoria,
                u.id AS usuario_id, u.nome AS usuario_nome, u.perfil
         FROM funcionarios f
         LEFT JOIN usuarios u ON u.funcionario_id = f.id AND u.ativo = 1
         LEFT JOIN garcons g ON g.funcionario_id = f.id AND g.ativo = 1
         WHERE f.ativo = 1 AND ' . $where . '
           AND (:categoria <> \'garcom\' OR g.id IS NOT NULL)
         ORDER BY f.id'
    );
    $stmt->execute(['categoria' => $categoria ?? 'equipe']);
    $funcionarios = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $funcionario) {
        $usuarioId = $funcionario['usuario_id'] === null ? null : (int) $funcionario['usuario_id'];
        $id = $categoria === 'garcom' ? $usuarioId : (int) $funcionario['funcionario_id'];
        if ($id === null) {
            continue;
        }
        $funcionarios[$id] = [
            'funcionario_id' => (int) $funcionario['funcionario_id'],
            'usuario_id' => $usuarioId,
            'nome' => $categoria === 'garcom'
                ? (string) $funcionario['usuario_nome']
                : (string) $funcionario['funcionario_nome'],
            'perfil' => $funcionario['perfil'] === null ? null : (string) $funcionario['perfil'],
            'categoria' => (string) $funcionario['categoria']
        ];
    }
    return $funcionarios;
}

function obterBaseElegivelItens(
    PDO $db,
    int $comandaId,
    bool $caixaAdminHabilitado,
    array $garconsElegiveis,
    ?array $itensPrecarregados = null
): array
{
    if ($itensPrecarregados === null) {
        $stmt = $db->prepare(
            "SELECT usuario_lancamento_id AS usuario_id,
                    usuario_lancamento_nome_snapshot AS nome,
                    usuario_lancamento_perfil_snapshot AS perfil,
                    subtotal
             FROM itens_comanda
             WHERE comanda_id = ? AND cancelado_em IS NULL
             UNION ALL
             SELECT usuario_lancamento_id AS usuario_id,
                    usuario_lancamento_nome_snapshot AS nome,
                    usuario_lancamento_perfil_snapshot AS perfil,
                    subtotal
             FROM itens_livres
             WHERE comanda_id = ?"
        );
        $stmt->execute([$comandaId, $comandaId]);
        $itens = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $itens = $itensPrecarregados;
    }

    $basesGarcons = [];
    $base = 0.0;
    foreach ($itens as $item) {
        if ($item['usuario_id'] === null || $item['nome'] === null || $item['perfil'] === null
            || !usuarioGeraTaxaServico((string) $item['perfil'], $caixaAdminHabilitado)) {
            continue;
        }

        $usuarioId = (int) $item['usuario_id'];
        $subtotal = (float) $item['subtotal'];
        if (isset($garconsElegiveis[$usuarioId])) {
            $basesGarcons[$usuarioId] = round(($basesGarcons[$usuarioId] ?? 0) + $subtotal, 2);
        }
        $base = round($base + $subtotal, 2);
    }

    return ['base' => $base, 'bases_garcons' => $basesGarcons];
}

function dividirValorProporcional(float $valor, array $bases): array
{
    $baseTotal = array_sum($bases);
    if ($valor <= 0 || $baseTotal <= 0 || !$bases) {
        return array_fill_keys(array_keys($bases), 0.0);
    }

    $valorCentavos = (int) round($valor * 100);
    $alocacoes = [];
    $restantes = [];
    $centavosAlocados = 0;
    foreach ($bases as $usuarioId => $base) {
        $exato = $valorCentavos * ((float) $base / $baseTotal);
        $centavos = (int) floor($exato);
        $alocacoes[$usuarioId] = $centavos;
        $restantes[$usuarioId] = $exato - $centavos;
        $centavosAlocados += $centavos;
    }

    $ordem = array_keys($restantes);
    usort($ordem, static function ($a, $b) use ($restantes) {
        if ($restantes[$a] === $restantes[$b]) {
            return (int) $a <=> (int) $b;
        }
        return $restantes[$a] > $restantes[$b] ? -1 : 1;
    });

    for ($i = 0; $i < $valorCentavos - $centavosAlocados; $i++) {
        $alocacoes[$ordem[$i]]++;
    }

    foreach ($alocacoes as $usuarioId => $centavos) {
        $alocacoes[$usuarioId] = $centavos / 100;
    }
    return $alocacoes;
}

function calcularTaxaServicoComanda(
    PDO $db,
    int $comandaId,
    array $config,
    bool $associarTurno = false,
    ?array $comandaPrecarregada = null,
    ?array $itensPrecarregados = null,
    ?array $garconsElegiveisPrecarregados = null
): array
{
    if ($comandaPrecarregada === null) {
        $stmt = $db->prepare(
            'SELECT c.titular_usuario_id, c.usuario_abertura_id, c.garcom_usuario_id,
                    c.turno_caixa_id,
                    COALESCE(c.usuario_abertura_perfil_snapshot, u.perfil) AS perfil_abertura
             FROM comandas c
             LEFT JOIN usuarios u ON u.id = c.usuario_abertura_id
             WHERE c.id = ?'
        );
        $stmt->execute([$comandaId]);
        $comanda = $stmt->fetch(PDO::FETCH_ASSOC);
    } else {
        $comanda = $comandaPrecarregada;
    }
    if (!$comanda) {
        throw new RuntimeException('Comanda não encontrada para cálculo da taxa de serviço.');
    }

    $taxaGarcons = 0.0;
    $taxaEquipe = 0.0;
    $base = 0.0;
    $distribuicoes = [];
    if (!$config['enabled']) {
        return [
            'taxa' => 0.0,
            'taxa_garcons' => 0.0,
            'taxa_equipe' => 0.0,
            'base' => $base,
            'distribuicoes' => $distribuicoes,
            'turno_id' => null
        ];
    }

    if (!usuarioGeraTaxaServico((string) ($comanda['perfil_abertura'] ?? ''), $config['cash_admin_enabled'])) {
        return [
            'taxa' => 0.0,
            'taxa_garcons' => 0.0,
            'taxa_equipe' => 0.0,
            'base' => 0.0,
            'distribuicoes' => [],
            'turno_id' => null
        ];
    }

    $garconsElegiveis = $garconsElegiveisPrecarregados
        ?? ($config['waiter_rate_percent'] > 0 && $config['mode'] !== 'global'
            ? obterFuncionariosElegiveisTaxa($db, 'garcom')
            : []);
    $itens = obterBaseElegivelItens(
        $db,
        $comandaId,
        $config['cash_admin_enabled'],
        $garconsElegiveis,
        $itensPrecarregados
    );
    $base = $itens['base'];
    $totalRate = $config['waiter_rate_percent'] + $config['team_rate_percent'];
    $totalTaxaCalculada = round($base * $totalRate / 100, 2);
    $valoresFatias = dividirValorProporcional($totalTaxaCalculada, [
        0 => $config['waiter_rate_percent'],
        1 => $config['team_rate_percent']
    ]);
    $taxaGarcons = $valoresFatias[0] ?? 0.0;
    $taxaEquipe = $valoresFatias[1] ?? 0.0;

    if ($config['mode'] === 'por_mesa') {
        $taxaGarconsCalculada = $taxaGarcons;
        $titularId = $comanda['titular_usuario_id'] ?? $comanda['usuario_abertura_id'] ?? $comanda['garcom_usuario_id'];
        if ($titularId) {
            if (isset($garconsElegiveis[(int) $titularId])) {
                $titular = $garconsElegiveis[(int) $titularId];
                if ($taxaGarconsCalculada > 0) {
                    $distribuicoes[] = [
                        'funcionario_id' => (int) $titular['funcionario_id'],
                        'usuario_id' => (int) $titular['usuario_id'],
                        'nome' => (string) $titular['nome'],
                        'categoria' => (string) $titular['categoria'],
                        'base' => $base,
                        'valor' => $taxaGarconsCalculada
                    ];
                }
            }
        }
    } else {
        if ($config['mode'] === 'pessoal' && $taxaGarcons > 0) {
            $bases = $itens['bases_garcons'];
            $valores = dividirValorProporcional($taxaGarcons, $bases);
            foreach ($bases as $usuarioId => $baseGarcom) {
                if (($valores[$usuarioId] ?? 0) > 0) {
                    $distribuicoes[] = [
                        'funcionario_id' => (int) $garconsElegiveis[$usuarioId]['funcionario_id'],
                        'usuario_id' => $usuarioId,
                        'nome' => $garconsElegiveis[$usuarioId]['nome'],
                        'categoria' => $garconsElegiveis[$usuarioId]['categoria'],
                        'base' => $baseGarcom,
                        'valor' => $valores[$usuarioId]
                    ];
                }
            }
        }
    }

    $turnoId = null;
    if (taxaServicoExigeTurno($config)) {
        $turnoId = $comanda['turno_caixa_id'] === null ? null : (int) $comanda['turno_caixa_id'];
        if (($taxaGarcons > 0 || $taxaEquipe > 0) && $turnoId === null) {
            $query = 'SELECT turno_caixa_id FROM turno_caixa_atual WHERE id = 1';
            if ($associarTurno) {
                $query .= ' FOR UPDATE';
            }
            $stmt = $db->prepare($query);
            $stmt->execute();
            $currentTurno = $stmt->fetchColumn();
            if ($currentTurno === false || $currentTurno === null) {
                if ($associarTurno) {
                    throw new DomainException('Abra um turno de caixa para distribuir a taxa de serviço global.');
                }
            } else {
                $turnoId = (int) $currentTurno;
                if ($associarTurno) {
                    $stmt = $db->prepare("UPDATE comandas SET turno_caixa_id = ? WHERE id = ? AND status = 'aberta'");
                    $stmt->execute([$turnoId, $comandaId]);
                }
            }
        }
        if ($turnoId !== null) {
            $query = "SELECT id FROM turnos_caixa WHERE id = ? AND status = 'aberto'";
            if ($associarTurno) {
                $query .= ' FOR UPDATE';
            }
            $stmt = $db->prepare($query);
            $stmt->execute([$turnoId]);
            if (!$stmt->fetchColumn()) {
                throw new DomainException('O turno associado à comanda não está aberto.');
            }
        }
    }

    return [
        'taxa' => round($taxaGarcons + $taxaEquipe, 2),
        'taxa_garcons' => $taxaGarcons,
        'taxa_equipe' => $taxaEquipe,
        'base' => $base,
        'distribuicoes' => $distribuicoes,
        'turno_id' => $turnoId
    ];
}

function gravarDistribuicoesComanda(PDO $db, int $comandaId, array $calculo, string $modalidade): void
{
    if ($modalidade === 'global' || !$calculo['distribuicoes']) {
        return;
    }

    $stmt = $db->prepare(
        'INSERT INTO gorjeta_distribuicoes_comanda
            (comanda_id, turno_caixa_id, modalidade, funcionario_id, usuario_id, usuario_nome_snapshot, categoria_snapshot, valor_base, valor_distribuido)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($calculo['distribuicoes'] as $distribuicao) {
        $stmt->execute([
            $comandaId,
            $calculo['turno_id'],
            $modalidade,
            $distribuicao['funcionario_id'],
            $distribuicao['usuario_id'],
            $distribuicao['nome'],
            $distribuicao['categoria'],
            $distribuicao['base'],
            $distribuicao['valor']
        ]);
    }
}

function obterTurnoAberto(PDO $db, bool $bloquear = false): ?array
{
    $query = "SELECT t.id, t.status, t.data_abertura
              FROM turno_caixa_atual a
              JOIN turnos_caixa t ON t.id = a.turno_caixa_id
              WHERE a.id = 1 AND t.status = 'aberto'";
    if ($bloquear) {
        $query .= ' FOR UPDATE';
    }
    $stmt = $db->prepare($query);
    $stmt->execute();
    $turno = $stmt->fetch(PDO::FETCH_ASSOC);
    return $turno ? $turno : null;
}
?>
