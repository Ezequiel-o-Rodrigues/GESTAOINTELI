<?php
require_once __DIR__ . '/../includes/api-auth.php';
require_once __DIR__ . '/../includes/comissao-comanda.php';
require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método não permitido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
$comandaId = filter_var(is_array($data) ? ($data['comanda_id'] ?? null) : null, FILTER_VALIDATE_INT);
$itemId = filter_var(is_array($data) ? ($data['item_id'] ?? null) : null, FILTER_VALIDATE_INT);
if (!$comandaId || $comandaId < 1 || !$itemId || $itemId < 1) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Comanda ou item inválido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $database = new Database();
    $db = $database->getConnection();
    $db->beginTransaction();

    $stmt = $db->prepare("SELECT id, origem FROM comandas WHERE id = ? AND status = 'aberta' FOR UPDATE");
    $stmt->execute([(int) $comandaId]);
    $comanda = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$comanda) {
        $db->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Comanda aberta não encontrada.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($comanda['origem'] === 'delivery_online') {
        $db->rollBack();
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'Os itens de um pedido online confirmado não podem ser alterados no caixa.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!cancelarItemComanda($db, (int) $comandaId, (int) $itemId, (int) $_SESSION['usuario_id'])) {
        $db->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Item não encontrado nesta comanda.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    atualizarTotalComanda($db, (int) $comandaId);
    $db->commit();
    echo json_encode(['success' => true, 'message' => 'Item cancelado e comissão estornada.'], JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Erro ao cancelar item da comanda no caixa: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Não foi possível cancelar o item.'], JSON_UNESCAPED_UNICODE);
}
?>
