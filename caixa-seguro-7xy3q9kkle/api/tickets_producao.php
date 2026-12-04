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
            "SELECT id, produto_id, quantidade, nome_produto, setor_producao_snapshot,
                    cancelado_em, producao_impresso_em, producao_cancelamento_impresso_em
             FROM (
                 SELECT ic.id, ic.produto_id, ic.quantidade, p.nome AS nome_produto,
                        ic.setor_producao_snapshot, ic.cancelado_em,
                        ic.producao_impresso_em, ic.producao_cancelamento_impresso_em
                 FROM itens_comanda ic
                 JOIN produtos p ON p.id = ic.produto_id
                 WHERE ic.comanda_id = ?
                   AND NOT EXISTS (
                       SELECT 1
                       FROM impressao_job_itens ji
                       JOIN impressao_jobs j ON j.id = ji.job_id
                       WHERE ji.item_id = ic.id
                         AND j.status IN ('pending', 'printing')
                         AND (
                             (ic.cancelado_em IS NULL AND ji.tipo = 'preparo')
                             OR (ic.cancelado_em IS NOT NULL AND ji.tipo = 'cancelamento')
                         )
                   )
                   AND (
                       (ic.cancelado_em IS NULL AND ic.producao_impresso_em IS NULL)
                       OR (ic.cancelado_em IS NOT NULL AND ic.producao_impresso_em IS NOT NULL
                           AND ic.producao_cancelamento_impresso_em IS NULL)
                   )
             ) itens
             WHERE setor_producao_snapshot IN ('cozinha', 'bar')
             ORDER BY setor_producao_snapshot, id"
        );
        $stmt->execute([(int) $comandaId]);
        $setores = ['cozinha' => [], 'bar' => []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $setor = (string) $item['setor_producao_snapshot'];
            $cancelamento = $item['cancelado_em'] !== null;
            $setores[$setor][] = [
                'id' => (int) $item['id'],
                'nome' => (string) $item['nome_produto'],
                'quantidade' => (int) $item['quantidade'],
                'tipo' => $cancelamento ? 'cancelamento' : 'preparo'
            ];
        }
        $stmt = $db->query('SELECT setor, nome FROM impressoras_producao WHERE ativo = 1');
        $impressoras = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $printer) {
            $impressoras[(string) $printer['setor']] = (string) $printer['nome'];
        }
        $stmt = $db->prepare(
            "SELECT CASE
                WHEN valor <> '' AND STR_TO_DATE(valor, '%Y-%m-%d %H:%i:%s') >= DATE_SUB(NOW(), INTERVAL 20 SECOND)
                THEN 1 ELSE 0
             END
             FROM configuracoes_sistema
             WHERE chave = ?
             LIMIT 1"
        );
        $stmt->execute(['printer_agent_last_seen_at']);
        $ponteOnline = (int) $stmt->fetchColumn() === 1;

        responderTicketsProducao(200, [
            'success' => true,
            'comanda' => [
                'id' => (int) $comanda['id'],
                'cliente_nome' => $comanda['cliente_nome'],
                'mesa_numero' => $comanda['mesa_numero']
            ],
            'setores' => $setores,
            'impressoras' => $impressoras,
            'ponte_online' => $ponteOnline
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
    $setor = $data['setor'] ?? null;
    $tipo = $data['tipo'] ?? null;
    $action = $data['action'] ?? 'confirm_print';
    if (!$comandaId || $comandaId < 1 || !is_array($itemIds) || !$itemIds
        || count($itemIds) > 100 || !in_array($setor, ['cozinha', 'bar'], true)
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
    if ($action === 'enqueue') {
        $stmt = $db->prepare(
            "SELECT CASE
                WHEN valor <> '' AND STR_TO_DATE(valor, '%Y-%m-%d %H:%i:%s') >= DATE_SUB(NOW(), INTERVAL 20 SECOND)
                THEN 1 ELSE 0
             END
             FROM configuracoes_sistema
             WHERE chave = ?
             LIMIT 1"
        );
        $stmt->execute(['printer_agent_last_seen_at']);
        if ((int) $stmt->fetchColumn() !== 1) {
            $db->rollBack();
            responderTicketsProducao(409, [
                'success' => false,
                'message' => 'A ponte local está offline. Atualize os tickets e use a impressão pelo navegador.'
            ]);
        }

        $stmt = $db->prepare(
            'SELECT id FROM impressoras_producao WHERE setor = ? AND ativo = 1 LIMIT 1'
        );
        $stmt->execute([$setor]);
        if (!$stmt->fetchColumn()) {
            $db->rollBack();
            responderTicketsProducao(409, [
                'success' => false,
                'message' => 'Não há uma impressora ativa configurada para este destino.'
            ]);
        }

        $tipoCondition = $tipo === 'preparo'
            ? 'ic.cancelado_em IS NULL AND ic.producao_impresso_em IS NULL'
            : 'ic.cancelado_em IS NOT NULL AND ic.producao_impresso_em IS NOT NULL
               AND ic.producao_cancelamento_impresso_em IS NULL';
        $stmt = $db->prepare(
            "SELECT ic.id
             FROM itens_comanda ic
             WHERE ic.comanda_id = ? AND ic.setor_producao_snapshot = ?
               AND {$tipoCondition}
               AND ic.id IN ({$placeholders})
               AND NOT EXISTS (
                   SELECT 1
                   FROM impressao_job_itens ji
                   JOIN impressao_jobs j ON j.id = ji.job_id
                   WHERE ji.item_id = ic.id AND ji.tipo = ?
                     AND j.status IN ('pending', 'printing')
               )
             FOR UPDATE"
        );
        $stmt->execute(array_merge([(int) $comandaId, $setor], array_values($ids), [$tipo]));
        $validIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if (count($validIds) !== count($ids)) {
            $db->rollBack();
            responderTicketsProducao(409, [
                'success' => false,
                'message' => 'Os itens do ticket foram alterados ou já estão na fila. Prepare novamente.'
            ]);
        }

        $stmt = $db->prepare(
            "INSERT INTO impressao_jobs (comanda_id, setor, tipo, status)
             VALUES (?, ?, ?, 'pending')"
        );
        $stmt->execute([(int) $comandaId, $setor, $tipo]);
        $jobId = (int) $db->lastInsertId();
        $stmt = $db->prepare(
            'INSERT INTO impressao_job_itens (job_id, item_id, tipo) VALUES (?, ?, ?)'
        );
        foreach ($validIds as $itemId) {
            $stmt->execute([$jobId, $itemId, $tipo]);
        }
        $db->commit();
        responderTicketsProducao(202, [
            'success' => true,
            'job_id' => $jobId,
            'message' => 'Ticket enviado para a fila de impressão.'
        ]);
    }

    if ($action !== 'confirm_print') {
        $db->rollBack();
        responderTicketsProducao(400, ['success' => false, 'message' => 'Ação de impressão inválida.']);
    }

    if ($tipo === 'preparo') {
        $query = "UPDATE itens_comanda SET producao_impresso_em = NOW()
                  WHERE comanda_id = ? AND setor_producao_snapshot = ?
                    AND cancelado_em IS NULL AND producao_impresso_em IS NULL
                    AND id IN ({$placeholders})";
    } else {
        $query = "UPDATE itens_comanda SET producao_cancelamento_impresso_em = NOW()
                  WHERE comanda_id = ? AND setor_producao_snapshot = ?
                    AND cancelado_em IS NOT NULL AND producao_impresso_em IS NOT NULL
                    AND producao_cancelamento_impresso_em IS NULL
                    AND id IN ({$placeholders})";
    }
    $stmt = $db->prepare($query);
    $stmt->execute(array_merge([(int) $comandaId, $setor], array_values($ids)));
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
