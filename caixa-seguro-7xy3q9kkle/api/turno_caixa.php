<?php
require_once __DIR__ . '/../includes/api-auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/taxa-servico.php';
require_once __DIR__ . '/../includes/turnos-config.php';
require_once __DIR__ . '/../includes/turno-fechamento.php';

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
        $turnosConfigurados = carregarTurnosConfigurados($db);
        $horaAtual = horaAtualTurnos($db);
        $turnoPrevisto = encontrarTurnoConfigurado($turnosConfigurados, $horaAtual);
        $participantes = [];
        $participantesEquipe = [];
        if ($turno) {
            $stmt = $db->prepare(
                'SELECT turno_configuracao_id, turno_nome_snapshot, abertura_excepcional_justificativa,
                        auto_close_bloqueado_em
                 FROM turnos_caixa WHERE id = ?'
            );
            $stmt->execute([(int) $turno['id']]);
            $turno = array_merge($turno, $stmt->fetch(PDO::FETCH_ASSOC) ?: []);
            $stmt = $db->prepare(
                'SELECT usuario_id, nome_snapshot, perfil_snapshot, categoria_snapshot
                 FROM turnos_caixa_participantes
                 WHERE turno_caixa_id = ?
                 ORDER BY nome_snapshot'
            );
            $stmt->execute([(int) $turno['id']]);
            $participantes = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt = $db->prepare(
                'SELECT funcionario_id, usuario_id, nome_snapshot, perfil_snapshot, categoria_snapshot
                 FROM turnos_caixa_participantes_equipe_funcionarios
                 WHERE turno_caixa_id = ?
                 ORDER BY nome_snapshot'
            );
            $stmt->execute([(int) $turno['id']]);
            $participantesEquipe = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        responderTurnoCaixa(200, [
            'success' => true,
            'modalidade' => $config['mode'],
            'taxa_ativa' => $config['enabled'],
            'percentual_taxa_garcons' => $config['waiter_rate_percent'],
            'percentual_taxa_equipe' => $config['team_rate_percent'],
            'hora_atual' => $horaAtual,
            'turno_previsto' => $turnoPrevisto,
            'fora_horario' => $turnoPrevisto === null,
            'turno' => $turno,
            'participantes' => $participantes,
            'participantes_equipe' => $participantesEquipe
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
        if (!taxaServicoExigeTurno($config)) {
            throw new DomainException('Configure uma taxa de serviço para garçons ou equipe antes de abrir o turno.');
        }
        $turnosConfigurados = carregarTurnosConfigurados($db);
        $turnoPrevisto = encontrarTurnoConfigurado($turnosConfigurados, horaAtualTurnos($db));
        $justificativaInput = $data['justificativa'] ?? '';
        if (!is_string($justificativaInput)) {
            throw new DomainException('A justificativa informada é inválida.');
        }
        $justificativa = trim($justificativaInput);
        if ($turnoPrevisto === null && $justificativa === '') {
            throw new DomainException('Fora dos horários configurados, informe a justificativa para abrir uma exceção.');
        }
        $tamanhoJustificativa = preg_match_all('/./us', $justificativa);
        if ($tamanhoJustificativa === false || $tamanhoJustificativa > 500) {
            throw new DomainException('A justificativa não pode exceder 500 caracteres.');
        }
        if ($currentTurnoId !== false && $currentTurnoId !== null) {
            $stmt = $db->prepare("SELECT status FROM turnos_caixa WHERE id = ? FOR UPDATE");
            $stmt->execute([(int) $currentTurnoId]);
            if ($stmt->fetchColumn() === 'aberto') {
                throw new DomainException('Já existe um turno de caixa aberto.');
            }
            $db->prepare('UPDATE turno_caixa_atual SET turno_caixa_id = NULL WHERE id = 1')->execute();
        }

        $garconsDoTurno = $config['waiter_rate_percent'] > 0
            ? obterFuncionariosElegiveisTaxa(
                $db,
                'garcom',
                $turnoPrevisto === null ? null : (int) $turnoPrevisto['id']
            )
            : [];
        if ($config['waiter_rate_percent'] > 0 && !$garconsDoTurno) {
            throw new DomainException('Associe ao turno pelo menos um garçom ativo com conta de acesso ativa.');
        }
        $participantes = $garconsDoTurno;

        $participantesEquipe = $config['team_rate_percent'] > 0
            ? obterFuncionariosElegiveisTaxa(
                $db,
                null,
                $turnoPrevisto === null ? null : (int) $turnoPrevisto['id']
            )
            : [];
        if ($config['team_rate_percent'] > 0 && !$participantesEquipe) {
            throw new DomainException('Cadastre ao menos um funcionário ativo que não seja garçom para participar do rateio da equipe.');
        }

        $usuario = buscarUsuarioAuditoria($db, (int) $_SESSION['usuario_id']);
        $stmt = $db->prepare(
            "INSERT INTO turnos_caixa
                (status, aberto_por_usuario_id, aberto_por_nome_snapshot, data_abertura,
                 turno_configuracao_id, turno_nome_snapshot, abertura_excepcional_justificativa,
                 turno_hora_inicio_snapshot, turno_hora_fim_snapshot)
             VALUES ('aberto', ?, ?, NOW(), ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $usuario['id'],
            $usuario['nome'],
            $turnoPrevisto === null ? null : (int) $turnoPrevisto['id'],
            $turnoPrevisto === null ? 'Exceção de horário' : (string) $turnoPrevisto['nome'],
            $turnoPrevisto === null ? $justificativa : null,
            $turnoPrevisto === null ? null : (string) $turnoPrevisto['hora_inicio'],
            $turnoPrevisto === null ? null : (string) $turnoPrevisto['hora_fim']
        ]);
        $turnoId = (int) $db->lastInsertId();

        $stmt = $db->prepare(
            'INSERT INTO turnos_caixa_participantes
                (turno_caixa_id, funcionario_id, usuario_id, nome_snapshot, perfil_snapshot, categoria_snapshot)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($participantes as $participante) {
            $stmt->execute([
                $turnoId,
                (int) $participante['funcionario_id'],
                (int) $participante['usuario_id'],
                (string) $participante['nome'],
                (string) $participante['perfil'],
                (string) $participante['categoria']
            ]);
        }
        $stmt = $db->prepare(
            'INSERT INTO turnos_caixa_participantes_equipe_funcionarios
                (turno_caixa_id, funcionario_id, usuario_id, nome_snapshot, perfil_snapshot, categoria_snapshot)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($participantesEquipe as $participante) {
            $stmt->execute([
                $turnoId,
                (int) $participante['funcionario_id'],
                $participante['usuario_id'],
                (string) $participante['nome'],
                $participante['perfil'],
                (string) $participante['categoria']
            ]);
        }
        $stmt = $db->prepare('UPDATE turno_caixa_atual SET turno_caixa_id = ? WHERE id = 1');
        $stmt->execute([$turnoId]);
        $db->commit();
        $turnoNome = $turnoPrevisto === null ? 'Exceção de horário' : (string) $turnoPrevisto['nome'];
        responderTurnoCaixa(200, [
            'success' => true,
            'message' => 'Turno ' . $turnoNome . ' aberto.',
            'turno_id' => $turnoId,
            'turno_nome' => $turnoNome
        ]);
    }

    if ($currentTurnoId === false || $currentTurnoId === null) {
        throw new DomainException('Não há turno aberto para encerrar.');
    }
    $turnoId = (int) $currentTurnoId;
    $usuario = buscarUsuarioAuditoria($db, (int) $_SESSION['usuario_id']);
    $resultado = fecharTurnoOperacional($db, $turnoId, $usuario);
    $db->commit();

    responderTurnoCaixa(200, [
        'success' => true,
        'message' => 'Turno encerrado e gorjetas distribuídas.',
        'turno_id' => $resultado['turno_id'],
        'total_taxa_servico' => $resultado['total_taxa_servico'],
        'total_taxa_garcons' => $resultado['total_taxa_garcons'],
        'total_taxa_equipe' => $resultado['total_taxa_equipe'],
        'total_distribuido' => $resultado['total_distribuido']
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
