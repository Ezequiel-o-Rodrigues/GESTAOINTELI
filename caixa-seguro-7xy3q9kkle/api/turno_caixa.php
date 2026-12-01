<?php
require_once __DIR__ . '/../includes/api-auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/taxa-servico.php';

header('Content-Type: application/json; charset=utf-8');

function responderTurnoCaixa(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $database = new Database();
    $db = $database->getConnection();

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $config = obterConfiguracaoTaxaServico($db);
        $turno = obterTurnoAberto($db);
        $participantes = [];
        if ($turno) {
            $stmt = $db->prepare(
                'SELECT usuario_id, nome_snapshot, perfil_snapshot
                 FROM turnos_caixa_participantes
                 WHERE turno_caixa_id = ?
                 ORDER BY nome_snapshot'
            );
            $stmt->execute([(int) $turno['id']]);
            $participantes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        responderTurnoCaixa(200, [
            'success' => true,
            'modalidade' => $config['mode'],
            'taxa_ativa' => $config['enabled'],
            'turno' => $turno,
            'participantes' => $participantes
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        responderTurnoCaixa(405, ['success' => false, 'message' => 'Método não permitido.']);
    }

    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data) || !isset($_SESSION['csrf_cashier'])
        || !hash_equals($_SESSION['csrf_cashier'], (string) ($data['csrf_token'] ?? ''))) {
        responderTurnoCaixa(400, ['success' => false, 'message' => 'Dados da operação ou token de segurança inválidos.']);
    }

    $action = $data['action'] ?? '';
    if (!in_array($action, ['open', 'close'], true)) {
        responderTurnoCaixa(400, ['success' => false, 'message' => 'Ação de turno inválida.']);
    }

    $db->beginTransaction();
    $stmt = $db->prepare('SELECT turno_caixa_id FROM turno_caixa_atual WHERE id = 1 FOR UPDATE');
    $stmt->execute();
    $currentTurnoId = $stmt->fetchColumn();
    $config = obterConfiguracaoTaxaServico($db);

    if ($action === 'open') {
        if ($config['mode'] !== 'global') {
            throw new DomainException('Selecione a modalidade GLOBAL antes de abrir um turno de rateio.');
        }
        if ($currentTurnoId !== false && $currentTurnoId !== null) {
            $stmt = $db->prepare("SELECT status FROM turnos_caixa WHERE id = ? FOR UPDATE");
            $stmt->execute([(int) $currentTurnoId]);
            if ($stmt->fetchColumn() === 'aberto') {
                throw new DomainException('Já existe um turno de caixa aberto.');
            }
            $db->prepare('UPDATE turno_caixa_atual SET turno_caixa_id = NULL WHERE id = 1')->execute();
        }

        $stmt = $db->prepare(
            'SELECT id, nome, perfil FROM usuarios
             WHERE ativo = 1 AND participa_rateio_global = 1
             ORDER BY id'
        );
        $stmt->execute();
        $participantes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$participantes) {
            throw new DomainException('Marque ao menos um usuário ativo como participante do rateio GLOBAL na Administração.');
        }

        $usuario = buscarUsuarioAuditoria($db, (int) $_SESSION['usuario_id']);
        $stmt = $db->prepare(
            "INSERT INTO turnos_caixa
                (status, aberto_por_usuario_id, aberto_por_nome_snapshot, data_abertura)
             VALUES ('aberto', ?, ?, NOW())"
        );
        $stmt->execute([$usuario['id'], $usuario['nome']]);
        $turnoId = (int) $db->lastInsertId();

        $stmt = $db->prepare(
            'INSERT INTO turnos_caixa_participantes
                (turno_caixa_id, usuario_id, nome_snapshot, perfil_snapshot)
             VALUES (?, ?, ?, ?)'
        );
        foreach ($participantes as $participante) {
            $stmt->execute([
                $turnoId,
                (int) $participante['id'],
                (string) $participante['nome'],
                (string) $participante['perfil']
            ]);
        }
        $stmt = $db->prepare('UPDATE turno_caixa_atual SET turno_caixa_id = ? WHERE id = 1');
        $stmt->execute([$turnoId]);
        $db->commit();
        responderTurnoCaixa(200, ['success' => true, 'message' => 'Turno aberto.', 'turno_id' => $turnoId]);
    }

    if ($currentTurnoId === false || $currentTurnoId === null) {
        throw new DomainException('Não há turno aberto para encerrar.');
    }
    $turnoId = (int) $currentTurnoId;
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
        "SELECT COALESCE(SUM(taxa_gorjeta), 0)
         FROM comandas
         WHERE turno_caixa_id = ?
           AND status = 'fechada'
           AND taxa_servico_modalidade_snapshot = 'global'"
    );
    $stmt->execute([$turnoId]);
    $totalTaxa = round((float) $stmt->fetchColumn(), 2);

    $stmt = $db->prepare(
        'SELECT usuario_id, nome_snapshot
         FROM turnos_caixa_participantes
         WHERE turno_caixa_id = ?
         ORDER BY usuario_id'
    );
    $stmt->execute([$turnoId]);
    $participantes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($totalTaxa > 0 && !$participantes) {
        throw new DomainException('O turno não possui participantes registrados para distribuir a taxa.');
    }

    $bases = [];
    foreach ($participantes as $participante) {
        $bases[(int) $participante['usuario_id']] = 1;
    }
    $valores = dividirValorProporcional($totalTaxa, $bases);
    $stmt = $db->prepare(
        'INSERT INTO gorjeta_distribuicoes_turno
            (turno_caixa_id, usuario_id, usuario_nome_snapshot, valor_distribuido)
         VALUES (?, ?, ?, ?)'
    );
    $totalDistribuido = 0.0;
    foreach ($participantes as $participante) {
        $valor = $valores[(int) $participante['usuario_id']] ?? 0;
        $totalDistribuido = round($totalDistribuido + $valor, 2);
        $stmt->execute([$turnoId, (int) $participante['usuario_id'], $participante['nome_snapshot'], $valor]);
    }

    $usuario = buscarUsuarioAuditoria($db, (int) $_SESSION['usuario_id']);
    $stmt = $db->prepare(
        "UPDATE turnos_caixa
         SET status = 'fechado',
             fechado_por_usuario_id = ?,
             fechado_por_nome_snapshot = ?,
             data_fechamento = NOW(),
             total_taxa_servico = ?,
             total_distribuido = ?
         WHERE id = ? AND status = 'aberto'"
    );
    $stmt->execute([$usuario['id'], $usuario['nome'], $totalTaxa, $totalDistribuido, $turnoId]);
    if ($stmt->rowCount() !== 1) {
        throw new DomainException('O turno já foi encerrado por outro operador.');
    }
    $db->prepare('UPDATE turno_caixa_atual SET turno_caixa_id = NULL WHERE id = 1')->execute();
    $db->commit();

    responderTurnoCaixa(200, [
        'success' => true,
        'message' => 'Turno encerrado e gorjetas distribuídas.',
        'turno_id' => $turnoId,
        'total_taxa_servico' => $totalTaxa,
        'total_distribuido' => $totalDistribuido
    ]);
} catch (DomainException $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    responderTurnoCaixa(409, ['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Erro ao processar turno de caixa: ' . $e->getMessage());
    responderTurnoCaixa(500, ['success' => false, 'message' => 'Não foi possível processar o turno de caixa.']);
}
?>
