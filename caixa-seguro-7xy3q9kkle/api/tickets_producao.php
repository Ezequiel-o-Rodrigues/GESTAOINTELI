<?php
require_once __DIR__ . '/../includes/api-auth.php';
require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');

function responderTicketsProducao(int $status, array $payload): void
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
            responderTicketsProducao(400, ['success' => false, 'message' => 'Comanda inválida.']);
        }

        $stmt = $db->prepare(
            "SELECT id, cliente_nome, mesa_numero
             FROM comandas
             WHERE id = ? AND status = 'aberta'"
        );
        $stmt->execute([(int) $comandaId]);
        $comanda = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$comanda) {
            responderTicketsProducao(404, ['success' => false, 'message' => 'Comanda aberta não encontrada.']);
        }

        $stmt = $db->prepare(
            "SELECT id, produto_id, quantidade, nome_produto, observacoes_delivery,
                    destino_impressao_snapshot,
                    destino_impressao_nome,
                    cancelado_em, producao_impresso_em, producao_cancelamento_impresso_em
             FROM (
                 SELECT ic.id, ic.produto_id, ic.quantidade,
                        COALESCE(ic.nome_produto_delivery_snapshot, p.nome) AS nome_produto,
                        ic.observacoes_delivery,
                        ic.destino_impressao_snapshot, d.nome AS destino_impressao_nome,
                        ic.cancelado_em,
                        ic.producao_impresso_em, ic.producao_cancelamento_impresso_em
                 FROM itens_comanda ic
                 JOIN produtos p ON p.id = ic.produto_id
                 LEFT JOIN destinos_impressao d ON d.id = ic.destino_impressao_snapshot
                 WHERE ic.comanda_id = ?
                   AND (
                       (ic.cancelado_em IS NULL AND ic.producao_impresso_em IS NULL)
                       OR (ic.cancelado_em IS NOT NULL AND ic.producao_impresso_em IS NOT NULL
                           AND ic.producao_cancelamento_impresso_em IS NULL)
                   )
             ) itens
             WHERE destino_impressao_snapshot IS NOT NULL
             ORDER BY destino_impressao_snapshot, id"
        );
        $stmt->execute([(int) $comandaId]);
        $destinos = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $destinoId = (int) $item['destino_impressao_snapshot'];
            $cancelamento = $item['cancelado_em'] !== null;
            if (!isset($destinos[$destinoId])) {
                $destinos[$destinoId] = [
                    'id' => $destinoId,
                    'nome' => (string) ($item['destino_impressao_nome'] ?? 'Destino removido'),
                    'itens' => []
                ];
            }
            $destinos[$destinoId]['itens'][] = [
                'id' => (int) $item['id'],
                'nome' => (string) $item['nome_produto'],
                'quantidade' => (int) $item['quantidade'],
                'observacoes' => (string) ($item['observacoes_delivery'] ?? ''),
                'tipo' => $cancelamento ? 'cancelamento' : 'preparo'
            ];
        }

        responderTicketsProducao(200, [
            'success' => true,
            'comanda' => [
                'id' => (int) $comanda['id'],
                'cliente_nome' => $comanda['cliente_nome'],
                'mesa_numero' => $comanda['mesa_numero']
            ],
            'destinos' => array_values($destinos)
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        responderTicketsProducao(405, ['success' => false, 'message' => 'Método não permitido.']);
    }

    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)
        || !isset($_SESSION['csrf_cashier'])
        || !is_string($data['csrf_token'] ?? null)
        || !hash_equals($_SESSION['csrf_cashier'], $data['csrf_token'])) {
        responderTicketsProducao(400, ['success' => false, 'message' => 'Token de segurança inválido. Atualize a página.']);
    }

    $comandaId = filter_var($data['comanda_id'] ?? null, FILTER_VALIDATE_INT);
    $itemIds = $data['item_ids'] ?? null;
    $destinoId = filter_var($data['destino_id'] ?? null, FILTER_VALIDATE_INT);
    $tipo = $data['tipo'] ?? null;
    $action = $data['action'] ?? 'confirm_print';
    if (!$comandaId || $comandaId < 1 || !is_array($itemIds) || !$itemIds
        || count($itemIds) > 100 || !$destinoId || $destinoId < 1
        || !in_array($tipo, ['preparo', 'cancelamento'], true)) {
        responderTicketsProducao(400, ['success' => false, 'message' => 'Dados do ticket inválidos.']);
    }

    $ids = [];
    foreach ($itemIds as $itemIdRaw) {
        $itemId = filter_var($itemIdRaw, FILTER_VALIDATE_INT);
        if (!$itemId || $itemId < 1) {
            responderTicketsProducao(400, ['success' => false, 'message' => 'Um item do ticket é inválido.']);
        }
        $ids[$itemId] = $itemId;
    }

    $db->beginTransaction();
    $stmt = $db->prepare("SELECT id FROM comandas WHERE id = ? AND status = 'aberta' FOR UPDATE");
    $stmt->execute([(int) $comandaId]);
    if (!$stmt->fetchColumn()) {
        $db->rollBack();
        responderTicketsProducao(409, ['success' => false, 'message' => 'A comanda não está mais aberta.']);
    }

    $placeholders = implode(', ', array_fill(0, count($ids), '?'));
    if ($action !== 'confirm_print') {
        $db->rollBack();
        responderTicketsProducao(400, ['success' => false, 'message' => 'Ação de impressão inválida.']);
    }

    if ($tipo === 'preparo') {
        $query = "UPDATE itens_comanda SET producao_impresso_em = NOW()
                  WHERE comanda_id = ? AND destino_impressao_snapshot = ?
                    AND cancelado_em IS NULL AND producao_impresso_em IS NULL
                    AND id IN ({$placeholders})";
    } else {
        $query = "UPDATE itens_comanda SET producao_cancelamento_impresso_em = NOW()
                  WHERE comanda_id = ? AND destino_impressao_snapshot = ?
                    AND cancelado_em IS NOT NULL AND producao_impresso_em IS NOT NULL
                    AND producao_cancelamento_impresso_em IS NULL
                    AND id IN ({$placeholders})";
    }
    $stmt = $db->prepare($query);
    $stmt->execute(array_merge([(int) $comandaId, (int) $destinoId], array_values($ids)));
    if ($stmt->rowCount() !== count($ids)) {
        $db->rollBack();
        responderTicketsProducao(409, [
            'success' => false,
            'message' => 'Os itens do ticket foram alterados. Prepare novamente antes de confirmar a impressão.'
        ]);
    }
    $db->commit();
    responderTicketsProducao(200, ['success' => true, 'message' => 'Ticket marcado como enviado.']);
} catch (PDOException $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Erro ao preparar ou marcar ticket de produção: ' . $e->getMessage());
    responderTicketsProducao(500, ['success' => false, 'message' => 'Não foi possível processar o ticket de produção.']);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Erro ao processar ticket de produção: ' . $e->getMessage());
    responderTicketsProducao(500, ['success' => false, 'message' => 'Não foi possível processar o ticket de produção.']);
}
