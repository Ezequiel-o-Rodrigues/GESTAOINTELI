<?php
require_once __DIR__ . '/../includes/api-auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/taxa-servico.php';

header('Content-Type: application/json; charset=utf-8');

function responderTransferenciaTitular(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $database = new Database();
    $db = $database->getConnection();

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $comandaId = filter_var($_GET['comanda_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$comandaId || $comandaId < 1) {
            responderTransferenciaTitular(400, ['success' => false, 'message' => 'Comanda inválida.']);
        }

        $stmt = $db->prepare(
            "SELECT c.titular_usuario_id, u.nome AS titular_nome
             FROM comandas c
             LEFT JOIN usuarios u ON u.id = c.titular_usuario_id
             WHERE c.id = ? AND c.status = 'aberta'"
        );
        $stmt->execute([(int) $comandaId]);
        $comanda = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$comanda) {
            responderTransferenciaTitular(404, ['success' => false, 'message' => 'Comanda aberta não encontrada.']);
        }

        $stmt = $db->prepare("SELECT id, nome, perfil FROM usuarios WHERE ativo = 1 ORDER BY nome");
        $stmt->execute();
        responderTransferenciaTitular(200, [
            'success' => true,
            'titular_id' => $comanda['titular_usuario_id'] === null ? null : (int) $comanda['titular_usuario_id'],
            'titular_nome' => $comanda['titular_nome'],
            'usuarios' => $stmt->fetchAll(PDO::FETCH_ASSOC)
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        responderTransferenciaTitular(405, ['success' => false, 'message' => 'Método não permitido.']);
    }

    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data) || !isset($_SESSION['csrf_cashier'])
        || !hash_equals($_SESSION['csrf_cashier'], (string) ($data['csrf_token'] ?? ''))) {
        responderTransferenciaTitular(400, ['success' => false, 'message' => 'Dados da operação ou token de segurança inválidos.']);
    }
    $comandaId = filter_var($data['comanda_id'] ?? null, FILTER_VALIDATE_INT);
    $novoTitularId = filter_var($data['titular_usuario_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$comandaId || $comandaId < 1 || !$novoTitularId || $novoTitularId < 1) {
        responderTransferenciaTitular(400, ['success' => false, 'message' => 'Comanda ou novo titular inválidos.']);
    }

    $db->beginTransaction();
    $stmt = $db->prepare(
        "SELECT titular_usuario_id
         FROM comandas
         WHERE id = ? AND status = 'aberta'
         FOR UPDATE"
    );
    $stmt->execute([(int) $comandaId]);
    $comanda = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$comanda) {
        throw new DomainException('Comanda aberta não encontrada.');
    }

    $novoTitular = buscarUsuarioAuditoria($db, (int) $novoTitularId);
    $operador = buscarUsuarioAuditoria($db, (int) $_SESSION['usuario_id']);
    $titularAnteriorId = $comanda['titular_usuario_id'] === null ? null : (int) $comanda['titular_usuario_id'];
    $titularAnteriorNome = null;
    if ($titularAnteriorId !== null) {
        $stmt = $db->prepare('SELECT nome FROM usuarios WHERE id = ?');
        $stmt->execute([$titularAnteriorId]);
        $titularAnteriorNome = $stmt->fetchColumn();
    }

    $stmt = $db->prepare('UPDATE comandas SET titular_usuario_id = ? WHERE id = ?');
    $stmt->execute([$novoTitular['id'], (int) $comandaId]);
    $stmt = $db->prepare(
        'INSERT INTO comanda_transferencias
            (comanda_id, titular_anterior_id, titular_anterior_nome_snapshot,
             titular_novo_id, titular_novo_nome_snapshot,
             alterado_por_usuario_id, alterado_por_nome_snapshot, motivo)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $motivo = isset($data['motivo']) && is_string($data['motivo']) ? trim($data['motivo']) : '';
    if (preg_match('/^.{0,255}/us', $motivo, $motivoLimitado) !== 1) {
        throw new DomainException('O motivo da transferência contém caracteres inválidos.');
    }
    $stmt->execute([
        (int) $comandaId,
        $titularAnteriorId,
        $titularAnteriorNome === false ? null : $titularAnteriorNome,
        $novoTitular['id'],
        $novoTitular['nome'],
        $operador['id'],
        $operador['nome'],
        $motivoLimitado[0] === '' ? null : $motivoLimitado[0]
    ]);

    $db->commit();
    responderTransferenciaTitular(200, [
        'success' => true,
        'message' => 'Titular da comanda atualizado.',
        'titular_id' => $novoTitular['id'],
        'titular_nome' => $novoTitular['nome']
    ]);
} catch (DomainException $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    responderTransferenciaTitular(409, ['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Erro ao transferir titular da comanda: ' . $e->getMessage());
    responderTransferenciaTitular(500, ['success' => false, 'message' => 'Não foi possível transferir o titular da comanda.']);
}
?>
