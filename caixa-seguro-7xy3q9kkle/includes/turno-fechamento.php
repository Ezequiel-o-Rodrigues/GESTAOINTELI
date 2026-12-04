<?php
require_once __DIR__ . '/taxa-servico.php';

function fecharTurnoOperacional(PDO $db, int $turnoId, ?array $usuario, bool $automatico = false): array
{
    $stmt = $db->prepare("SELECT id FROM turnos_caixa WHERE id = ? AND status = 'aberto' FOR UPDATE");
    $stmt->execute([$turnoId]);
    if (!$stmt->fetchColumn()) {
        throw new DomainException('O turno atual não está aberto.');
    }

    $stmt = $db->prepare("SELECT COUNT(*) FROM comandas WHERE turno_caixa_id = ? AND status = 'aberta'");
    $stmt->execute([$turnoId]);
    if ((int) $stmt->fetchColumn() > 0) {
        throw new DomainException('Feche ou transfira todas as comandas abertas deste turno antes de encerrá-lo.');
    }

    $stmt = $db->prepare(
        "SELECT
            COALESCE(SUM(taxa_servico_garcons_valor_snapshot), 0) AS total_garcons,
            COALESCE(SUM(
                CASE WHEN taxa_servico_modalidade_snapshot = 'global'
                    THEN taxa_servico_garcons_valor_snapshot
                    ELSE 0
                END
            ), 0) AS total_garcons_global
         FROM comandas
         WHERE turno_caixa_id = ? AND status = 'fechada'"
    );
    $stmt->execute([$turnoId]);
    $totaisGarcons = $stmt->fetch(PDO::FETCH_ASSOC);
    $totalTaxaGarcons = round((float) $totaisGarcons['total_garcons'], 2);
    $totalTaxaGarconsGlobal = round((float) $totaisGarcons['total_garcons_global'], 2);

    $stmt = $db->prepare(
        "SELECT COALESCE(SUM(taxa_servico_equipe_valor_snapshot), 0)
         FROM comandas
         WHERE turno_caixa_id = ? AND status = 'fechada'"
    );
    $stmt->execute([$turnoId]);
    $totalTaxaEquipe = round((float) $stmt->fetchColumn(), 2);
    $totalTaxa = round($totalTaxaGarcons + $totalTaxaEquipe, 2);

    $stmt = $db->prepare(
        'SELECT COALESCE(SUM(valor_distribuido), 0)
         FROM gorjeta_distribuicoes_comanda
         WHERE turno_caixa_id = ?'
    );
    $stmt->execute([$turnoId]);
    $totalDistribuido = round((float) $stmt->fetchColumn(), 2);

    $stmt = $db->prepare(
        'SELECT funcionario_id, usuario_id, nome_snapshot, categoria_snapshot
         FROM turnos_caixa_participantes
         WHERE turno_caixa_id = ?
         ORDER BY usuario_id'
    );
    $stmt->execute([$turnoId]);
    $participantes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($totalTaxaGarconsGlobal > 0 && !$participantes) {
        throw new DomainException('O turno não possui participantes registrados para distribuir a fatia dos garçons.');
    }

    $bases = [];
    foreach ($participantes as $participante) {
        $bases[(int) $participante['funcionario_id']] = 1;
    }
    $valores = dividirValorProporcional($totalTaxaGarconsGlobal, $bases);
    if ($totalTaxaGarconsGlobal > 0) {
        $stmt = $db->prepare(
            'INSERT INTO gorjeta_distribuicoes_turno
                (turno_caixa_id, funcionario_id, usuario_id, usuario_nome_snapshot, categoria_snapshot, valor_distribuido)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($participantes as $participante) {
            $valor = $valores[(int) $participante['funcionario_id']] ?? 0;
            $totalDistribuido = round($totalDistribuido + $valor, 2);
            $stmt->execute([
                $turnoId,
                (int) $participante['funcionario_id'],
                (int) $participante['usuario_id'],
                $participante['nome_snapshot'],
                $participante['categoria_snapshot'],
                $valor
            ]);
        }
    }

    $stmt = $db->prepare(
        'SELECT funcionario_id, usuario_id, nome_snapshot, categoria_snapshot
         FROM turnos_caixa_participantes_equipe_funcionarios
         WHERE turno_caixa_id = ?
         ORDER BY funcionario_id'
    );
    $stmt->execute([$turnoId]);
    $participantesEquipe = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($totalTaxaEquipe > 0 && !$participantesEquipe) {
        throw new DomainException('O turno não possui participantes registrados para distribuir a fatia da equipe.');
    }

    $basesEquipe = [];
    foreach ($participantesEquipe as $participante) {
        $basesEquipe[(int) $participante['funcionario_id']] = 1;
    }
    $valoresEquipe = dividirValorProporcional($totalTaxaEquipe, $basesEquipe);
    if ($totalTaxaEquipe > 0) {
        $stmtEquipe = $db->prepare(
            'INSERT INTO gorjeta_distribuicoes_turno_equipe_funcionarios
                (turno_caixa_id, funcionario_id, usuario_id, funcionario_nome_snapshot, categoria_snapshot, valor_distribuido)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($participantesEquipe as $participante) {
            $valor = $valoresEquipe[(int) $participante['funcionario_id']] ?? 0;
            $totalDistribuido = round($totalDistribuido + $valor, 2);
            $stmtEquipe->execute([
                $turnoId,
                (int) $participante['funcionario_id'],
                $participante['usuario_id'],
                $participante['nome_snapshot'],
                $participante['categoria_snapshot'],
                $valor
            ]);
        }
    }

    $stmt = $db->prepare(
        "UPDATE turnos_caixa
         SET status = 'fechado',
             fechado_por_usuario_id = ?,
             fechado_por_nome_snapshot = ?,
             data_fechamento = NOW(),
             total_taxa_servico = ?,
             total_taxa_garcons = ?,
             total_taxa_equipe = ?,
             total_distribuido = ?
         WHERE id = ? AND status = 'aberto'"
    );
    $stmt->execute([
        $automatico ? null : (int) $usuario['id'],
        $automatico ? 'Fechamento automático' : (string) $usuario['nome'],
        $totalTaxa,
        $totalTaxaGarcons,
        $totalTaxaEquipe,
        $totalDistribuido,
        $turnoId
    ]);
    if ($stmt->rowCount() !== 1) {
        throw new DomainException('O turno já foi encerrado por outro operador.');
    }
    $db->prepare('UPDATE turno_caixa_atual SET turno_caixa_id = NULL WHERE id = 1')->execute();

    return [
        'turno_id' => $turnoId,
        'total_taxa_servico' => $totalTaxa,
        'total_taxa_garcons' => $totalTaxaGarcons,
        'total_taxa_equipe' => $totalTaxaEquipe,
        'total_distribuido' => $totalDistribuido
    ];
}
