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
    return $caixaAdminHabilitado || !in_array($perfil, ['caixa', 'admin'], true);
}

function obterBaseElegivelItens(PDO $db, int $comandaId, bool $caixaAdminHabilitado): array
{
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

    $usuarios = [];
    $base = 0.0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        if ($item['usuario_id'] === null || $item['nome'] === null || $item['perfil'] === null
            || !usuarioGeraTaxaServico((string) $item['perfil'], $caixaAdminHabilitado)) {
            continue;
        }

        $usuarioId = (int) $item['usuario_id'];
        $subtotal = (float) $item['subtotal'];
        if (!isset($usuarios[$usuarioId])) {
            $usuarios[$usuarioId] = [
                'usuario_id' => $usuarioId,
                'nome' => (string) $item['nome'],
                'base' => 0.0
            ];
        }
        $usuarios[$usuarioId]['base'] = round($usuarios[$usuarioId]['base'] + $subtotal, 2);
        $base = round($base + $subtotal, 2);
    }

    return ['base' => $base, 'usuarios' => $usuarios];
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

function calcularTaxaServicoComanda(PDO $db, int $comandaId, array $config, bool $associarTurno = false): array
{
    $stmt = $db->prepare(
        'SELECT titular_usuario_id, usuario_abertura_id, garcom_usuario_id, turno_caixa_id
         FROM comandas WHERE id = ?'
    );
    $stmt->execute([$comandaId]);
    $comanda = $stmt->fetch(PDO::FETCH_ASSOC);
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

    $itens = obterBaseElegivelItens($db, $comandaId, $config['cash_admin_enabled']);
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
        $taxaGarcons = 0.0;
        $titularId = $comanda['titular_usuario_id'] ?? $comanda['usuario_abertura_id'] ?? $comanda['garcom_usuario_id'];
        if ($titularId) {
            $stmt = $db->prepare('SELECT id, nome, perfil FROM usuarios WHERE id = ?');
            $stmt->execute([(int) $titularId]);
            $titular = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($titular && usuarioGeraTaxaServico((string) $titular['perfil'], $config['cash_admin_enabled'])) {
                $taxaGarcons = $taxaGarconsCalculada;
                if ($taxaGarcons > 0) {
                    $distribuicoes[] = [
                        'usuario_id' => (int) $titular['id'],
                        'nome' => (string) $titular['nome'],
                        'base' => $base,
                        'valor' => $taxaGarcons
                    ];
                }
            }
        }
    } else {
        if ($config['mode'] === 'pessoal' && $taxaGarcons > 0) {
            $bases = [];
            foreach ($itens['usuarios'] as $usuarioId => $usuario) {
                $bases[$usuarioId] = $usuario['base'];
            }
            $valores = dividirValorProporcional($taxaGarcons, $bases);
            foreach ($itens['usuarios'] as $usuarioId => $usuario) {
                if ($valores[$usuarioId] > 0) {
                    $distribuicoes[] = [
                        'usuario_id' => $usuarioId,
                        'nome' => $usuario['nome'],
                        'base' => $usuario['base'],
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
            (comanda_id, turno_caixa_id, modalidade, usuario_id, usuario_nome_snapshot, valor_base, valor_distribuido)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($calculo['distribuicoes'] as $distribuicao) {
        $stmt->execute([
            $comandaId,
            $calculo['turno_id'],
            $modalidade,
            $distribuicao['usuario_id'],
            $distribuicao['nome'],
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
