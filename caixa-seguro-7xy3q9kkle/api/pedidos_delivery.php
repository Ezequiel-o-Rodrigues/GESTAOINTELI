<?php
require_once __DIR__ . '/../includes/api-auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/comissao-comanda.php';
require_once __DIR__ . '/../includes/meta-whatsapp.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function responderPedidosDelivery(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function centavosDelivery($value): int
{
    $decimal = (string) $value;
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $decimal)) {
        throw new RuntimeException('O pedido contém um valor financeiro inválido.');
    }
    $parts = explode('.', $decimal, 2);
    return ((int) $parts[0] * 100) + (int) substr(str_pad($parts[1] ?? '', 2, '0'), 0, 2);
}

function decimalDelivery(int $cents): string
{
    return number_format($cents / 100, 2, '.', '');
}

function notificarStatusPedidoDelivery(
    PDO $db,
    string $phone,
    string $customerName,
    string $protocol,
    string $status,
    bool $whatsappOptIn
): ?array
{
    $statusMessages = [
        'EM_PREPARO' => 'confirmado e em preparo',
        'PRONTO' => 'pronto',
        'SAIU_PARA_ENTREGA' => 'saiu para entrega',
        'ENTREGUE' => 'entregue. Obrigado pela preferência!',
        'RECUSADO' => 'recusado. Entre em contato com o restaurante para mais informações.'
    ];
    if (!isset($statusMessages[$status])) {
        throw new RuntimeException('Não há uma mensagem configurada para este status de pedido.');
    }
    if (!$whatsappOptIn) {
        return null;
    }

    try {
        $result = enviarTemplateStatusMetaWhatsApp(
            $db,
            $phone,
            $customerName,
            $protocol,
            $statusMessages[$status]
        );
        if ($result['disabled']) {
            return null;
        }
        return ['enviada' => true];
    } catch (Throwable $e) {
        error_log(
            'Não foi possível enviar a notificação do pedido '
            . $protocol
            . ' para o status '
            . $status
            . ': '
            . $e->getMessage()
        );
        return [
            'enviada' => false,
            'aviso' => 'O status foi atualizado, mas a Meta não aceitou a mensagem. Verifique a integração e tente novamente.'
        ];
    }
}

function garantirSchemaPedidosDelivery(PDO $db): void
{
    $stmt = $db->prepare(
        'SELECT COUNT(DISTINCT CONCAT(TABLE_NAME, CHAR(0), COLUMN_NAME))
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND ((TABLE_NAME = ? AND COLUMN_NAME IN (?, ?, ?))
             OR (TABLE_NAME = ? AND COLUMN_NAME IN (?, ?))
             OR (TABLE_NAME = ? AND COLUMN_NAME = ?)
             OR (TABLE_NAME = ? AND COLUMN_NAME IN (?, ?))
             OR (TABLE_NAME = ? AND COLUMN_NAME IN (?, ?))
             OR (TABLE_NAME = ? AND COLUMN_NAME IN (?, ?, ?, ?)))'
    );
    $stmt->execute([
        'pedidos_online', 'comanda_id', 'operador_status_id', 'aceito_em',
        'pedidos_online', 'aceita_atualizacoes_whatsapp', 'aceita_atualizacoes_whatsapp_em',
        'comandas', 'origem',
        'itens_comanda', 'nome_produto_delivery_snapshot', 'observacoes_delivery',
        'categorias', 'setor_producao', 'destino_impressao_id',
        'itens_comanda', 'setor_producao_snapshot', 'destino_impressao_snapshot',
        'producao_impresso_em', 'producao_cancelamento_impresso_em'
    ]);
    if ((int) $stmt->fetchColumn() !== 14) {
        throw new DomainException('A integração de pedidos com o caixa ainda não foi instalada.', 503);
    }
}

function aceitarPedidoDelivery(PDO $db, int $orderId, int $operatorId): array
{
    $stmt = $db->prepare('SELECT * FROM pedidos_online WHERE id = ? FOR UPDATE');
    $stmt->execute([$orderId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        throw new DomainException('Pedido online não encontrado.', 404);
    }
    if ($order['status'] !== 'AGUARDANDO_CONFIRMACAO' || $order['comanda_id'] !== null) {
        throw new DomainException('Este pedido já foi processado por outro operador.', 409);
    }

    $stmt = $db->prepare(
        'SELECT id, produto_id, produto_nome_snapshot, quantidade, preco_unitario,
                subtotal, opcoes_snapshot, observacoes
         FROM itens_pedido_online
         WHERE pedido_id = ?
         ORDER BY id
         FOR UPDATE'
    );
    $stmt->execute([$orderId]);
    $orderItems = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$orderItems || count($orderItems) > 30) {
        throw new DomainException('Os itens deste pedido não estão disponíveis para confirmação.', 409);
    }

    $quantities = [];
    $itemsToInsert = [];
    $itemsSubtotalCents = 0;
    foreach ($orderItems as $item) {
        $productId = filter_var($item['produto_id'], FILTER_VALIDATE_INT);
        $quantity = filter_var($item['quantidade'], FILTER_VALIDATE_INT);
        if (!$productId || $productId < 1 || !$quantity || $quantity < 1 || $quantity > 20) {
            throw new DomainException('Um item deste pedido não pode ser vinculado ao estoque.', 409);
        }

        $basePriceCents = centavosDelivery($item['preco_unitario']);
        $options = json_decode((string) ($item['opcoes_snapshot'] ?? '[]'), true);
        if (!is_array($options) || count($options) > 10) {
            throw new DomainException('Os adicionais deste pedido estão inválidos.', 409);
        }

        $optionCents = 0;
        $notes = [];
        foreach ($options as $option) {
            if (!is_array($option) || !is_string($option['nome'] ?? null) || !isset($option['preco'])) {
                throw new DomainException('Um adicional deste pedido está inválido.', 409);
            }
            $price = centavosDelivery($option['preco']);
            $optionCents += $price;
            $notes[] = 'Adicional: ' . trim($option['nome']) . ' (+R$ '
                . number_format($price / 100, 2, ',', '.') . ')';
        }

        $unitPriceCents = $basePriceCents + $optionCents;
        $lineSubtotalCents = $unitPriceCents * (int) $quantity;
        if ($lineSubtotalCents !== centavosDelivery($item['subtotal'])) {
            throw new DomainException('O total dos itens deste pedido não confere. Verifique o pedido antes de aceitar.', 409);
        }
        $itemsSubtotalCents += $lineSubtotalCents;
        $customerNote = trim((string) ($item['observacoes'] ?? ''));
        if ($customerNote !== '') {
            $notes[] = 'Obs.: ' . $customerNote;
        }

        $itemsToInsert[] = [
            'produto_id' => (int) $productId,
            'quantidade' => (int) $quantity,
            'preco_unitario' => $unitPriceCents,
            'nome' => (string) $item['produto_nome_snapshot'],
            'observacoes' => $notes ? implode(' | ', $notes) : null
        ];
        $quantities[(int) $productId] = ($quantities[(int) $productId] ?? 0) + (int) $quantity;
    }

    if ($itemsSubtotalCents !== centavosDelivery($order['subtotal'])) {
        throw new DomainException('O subtotal do pedido não confere. Verifique o pedido antes de aceitar.', 409);
    }

    $productIds = array_keys($quantities);
    sort($productIds, SORT_NUMERIC);
    $placeholders = implode(', ', array_fill(0, count($productIds), '?'));
    $stmt = $db->prepare(
        "SELECT id, nome, estoque_atual
         FROM produtos
         WHERE id IN ($placeholders) AND ativo = 1 AND disponivel_delivery = 1
         ORDER BY id
         FOR UPDATE"
    );
    $stmt->execute($productIds);
    $products = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $product) {
        $products[(int) $product['id']] = $product;
    }
    if (count($products) !== count($productIds)) {
        throw new DomainException('Um ou mais produtos não estão mais disponíveis para delivery.', 409);
    }

    $reservedStmt = $db->prepare(
        "SELECT COALESCE(SUM(ic.quantidade), 0)
         FROM itens_comanda ic
         JOIN comandas c ON c.id = ic.comanda_id
         WHERE ic.produto_id = ? AND ic.cancelado_em IS NULL AND c.status = 'aberta'"
    );
    foreach ($quantities as $productId => $quantity) {
        $reservedStmt->execute([$productId]);
        $reserved = (int) $reservedStmt->fetchColumn();
        if ($reserved + $quantity > (int) $products[$productId]['estoque_atual']) {
            throw new DomainException(
                'Estoque insuficiente para aceitar ' . $products[$productId]['nome'] . '.',
                409
            );
        }
    }

    $operator = buscarUsuarioAuditoria($db, $operatorId);
    $commandLabel = 'Delivery ' . (string) $order['protocolo'];
    $stmt = $db->prepare(
        "INSERT INTO comandas
            (garcom_usuario_id, usuario_abertura_id, usuario_abertura_perfil_snapshot,
             titular_usuario_id, turno_caixa_id, mesa_id, mesa_numero, cliente_nome,
             status, valor_total, taxa_gorjeta, origem, created_at, updated_at)
         VALUES (NULL, ?, 'delivery_online', ?, NULL, NULL, NULL, ?,
                 'aberta', 0, 0, 'delivery_online', NOW(), NOW())"
    );
    $stmt->execute([$operator['id'], $operator['id'], $commandLabel]);
    $commandId = (int) $db->lastInsertId();

    foreach ($itemsToInsert as $item) {
        inserirItemComissao(
            $db,
            $commandId,
            $item['produto_id'],
            $item['quantidade'],
            $item['preco_unitario'] / 100,
            null,
            null,
            0,
            $operator['id'],
            $operator['nome'],
            $operator['perfil']
        );
        $commandItemId = (int) $db->lastInsertId();
        $stmt = $db->prepare(
            'UPDATE itens_comanda
             SET nome_produto_delivery_snapshot = ?, observacoes_delivery = ?
             WHERE id = ? AND comanda_id = ?'
        );
        $stmt->execute([
            preg_replace('/^(.{0,150}).*$/us', '$1', $item['nome']),
            $item['observacoes'],
            $commandItemId,
            $commandId
        ]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Não foi possível registrar os detalhes do item para a cozinha.');
        }
    }

    $deliveryFeeCents = centavosDelivery($order['taxa_entrega']);
    if ($deliveryFeeCents > 0) {
        $stmt = $db->prepare(
            'INSERT INTO itens_livres (comanda_id, descricao, valor, quantidade, subtotal)
             VALUES (?, ?, ?, 1, ?)'
        );
        $description = 'Taxa de entrega ' . (string) $order['protocolo'];
        $fee = decimalDelivery($deliveryFeeCents);
        $stmt->execute([$commandId, $description, $fee, $fee]);
    }

    atualizarTotalComanda($db, $commandId);
    $stmt = $db->prepare('SELECT valor_total FROM comandas WHERE id = ?');
    $stmt->execute([$commandId]);
    if (centavosDelivery($stmt->fetchColumn()) !== centavosDelivery($order['total'])) {
        throw new RuntimeException('O total da comanda não corresponde ao total do pedido online.');
    }

    $stmt = $db->prepare(
        "UPDATE pedidos_online
         SET comanda_id = ?, status = 'EM_PREPARO', operador_status_id = ?,
             aceito_em = NOW(), updated_at = NOW()
         WHERE id = ? AND status = 'AGUARDANDO_CONFIRMACAO' AND comanda_id IS NULL"
    );
    $stmt->execute([$commandId, $operator['id'], $orderId]);
    if ($stmt->rowCount() !== 1) {
        throw new DomainException('O pedido foi alterado por outro operador. Atualize a lista.', 409);
    }

    return [
        'comanda_id' => $commandId,
        'status' => 'EM_PREPARO',
        'notificacao_pedido' => [
            'telefone' => (string) $order['cliente_telefone'],
            'nome' => (string) $order['cliente_nome'],
            'protocolo' => (string) $order['protocolo'],
            'opt_in' => (bool) $order['aceita_atualizacoes_whatsapp']
        ]
    ];
}

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    responderPedidosDelivery(405, ['success' => false, 'message' => 'Método não permitido.']);
}

try {
    $database = new Database();
    $db = $database->getConnection();
    if (!$db instanceof PDO) {
        throw new RuntimeException('Não foi possível conectar ao banco de dados.');
    }
    garantirSchemaPedidosDelivery($db);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $stmt = $db->query(
            "SELECT id, protocolo, status, cliente_nome, cliente_telefone,
                    endereco_logradouro, endereco_numero, endereco_complemento,
                    endereco_bairro, endereco_referencia, forma_pagamento, troco_para,
                    subtotal, taxa_entrega, total, observacoes, created_at,
                    comanda_id, aceito_em
             FROM pedidos_online
             WHERE status IN ('AGUARDANDO_CONFIRMACAO', 'EM_PREPARO', 'PRONTO', 'SAIU_PARA_ENTREGA')
             ORDER BY created_at ASC
             LIMIT 100"
        );
        $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($orders) {
            $ids = array_map(static function (array $order): int {
                return (int) $order['id'];
            }, $orders);
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $stmt = $db->prepare(
                "SELECT pedido_id, produto_nome_snapshot, quantidade, subtotal,
                        opcoes_snapshot, observacoes
                 FROM itens_pedido_online
                 WHERE pedido_id IN ($placeholders)
                 ORDER BY id"
            );
            $stmt->execute($ids);
            $itemsByOrder = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $item['opcoes'] = json_decode((string) ($item['opcoes_snapshot'] ?? '[]'), true);
                unset($item['opcoes_snapshot']);
                $itemsByOrder[(int) $item['pedido_id']][] = $item;
            }
            foreach ($orders as &$order) {
                $order['itens'] = $itemsByOrder[(int) $order['id']] ?? [];
            }
            unset($order);
        }
        responderPedidosDelivery(200, ['success' => true, 'pedidos' => $orders]);
    }

    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > 4096) {
        responderPedidosDelivery(413, ['success' => false, 'message' => 'Dados da operação excedem o limite permitido.']);
    }
    $data = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($data)
        || !isset($_SESSION['csrf_cashier'])
        || !is_string($data['csrf_token'] ?? null)
        || !hash_equals($_SESSION['csrf_cashier'], $data['csrf_token'])) {
        responderPedidosDelivery(400, ['success' => false, 'message' => 'Token de segurança inválido. Atualize a página.']);
    }
    $orderId = filter_var($data['pedido_id'] ?? null, FILTER_VALIDATE_INT);
    $action = $data['action'] ?? null;
    if (!$orderId || $orderId < 1 || !is_string($action)) {
        responderPedidosDelivery(400, ['success' => false, 'message' => 'Pedido ou ação inválidos.']);
    }

    $db->beginTransaction();
    if ($action === 'accept') {
        $result = aceitarPedidoDelivery($db, (int) $orderId, (int) $_SESSION['usuario_id']);
        $db->commit();
        $notificationData = $result['notificacao_pedido'];
        unset($result['notificacao_pedido']);
        $notification = notificarStatusPedidoDelivery(
            $db,
            $notificationData['telefone'],
            $notificationData['nome'],
            $notificationData['protocolo'],
            $result['status'],
            $notificationData['opt_in']
        );
        $payload = ['success' => true] + $result;
        if ($notification !== null) {
            $payload['notificacao'] = $notification;
        }
        responderPedidosDelivery(200, $payload);
    }

    $stmt = $db->prepare(
        'SELECT status, comanda_id, protocolo, cliente_nome, cliente_telefone,
                aceita_atualizacoes_whatsapp
         FROM pedidos_online WHERE id = ? FOR UPDATE'
    );
    $stmt->execute([(int) $orderId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        throw new DomainException('Pedido online não encontrado.', 404);
    }

    if ($action === 'retry_notification') {
        $db->commit();
        $notification = notificarStatusPedidoDelivery(
            $db,
            (string) $order['cliente_telefone'],
            (string) $order['cliente_nome'],
            (string) $order['protocolo'],
            (string) $order['status'],
            (bool) $order['aceita_atualizacoes_whatsapp']
        );
        responderPedidosDelivery(200, [
            'success' => true,
            'status' => $order['status'],
            'notificacao' => $notification
        ]);
    }

    if ($action === 'reject') {
        if ($order['status'] !== 'AGUARDANDO_CONFIRMACAO' || $order['comanda_id'] !== null) {
            throw new DomainException('Somente pedidos pendentes podem ser recusados.', 409);
        }
        $nextStatus = 'RECUSADO';
    } elseif ($action === 'advance') {
        $nextStatuses = [
            'EM_PREPARO' => 'PRONTO',
            'PRONTO' => 'SAIU_PARA_ENTREGA',
            'SAIU_PARA_ENTREGA' => 'ENTREGUE'
        ];
        $nextStatus = $nextStatuses[$order['status']] ?? null;
        if ($nextStatus === null || !$order['comanda_id']) {
            throw new DomainException('O status deste pedido não pode avançar.', 409);
        }
    } else {
        throw new DomainException('Ação de pedido inválida.', 400);
    }

    $stmt = $db->prepare(
        'UPDATE pedidos_online
         SET status = ?, operador_status_id = ?, updated_at = NOW()
         WHERE id = ? AND status = ?'
    );
    $stmt->execute([$nextStatus, (int) $_SESSION['usuario_id'], (int) $orderId, $order['status']]);
    if ($stmt->rowCount() !== 1) {
        throw new DomainException('O pedido foi alterado por outro operador. Atualize a lista.', 409);
    }
    $db->commit();
    $notification = notificarStatusPedidoDelivery(
        $db,
        (string) $order['cliente_telefone'],
        (string) $order['cliente_nome'],
        (string) $order['protocolo'],
        $nextStatus,
        (bool) $order['aceita_atualizacoes_whatsapp']
    );
    $payload = ['success' => true, 'status' => $nextStatus];
    if ($notification !== null) {
        $payload['notificacao'] = $notification;
    }
    responderPedidosDelivery(200, $payload);
} catch (DomainException $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $status = (int) $e->getCode();
    if ($status < 400 || $status > 599) {
        $status = 400;
    }
    responderPedidosDelivery($status, ['success' => false, 'message' => $e->getMessage()]);
} catch (PDOException $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Erro ao processar pedido de delivery no caixa: ' . $e->getMessage());
    responderPedidosDelivery(500, ['success' => false, 'message' => 'Não foi possível processar o pedido online.']);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Erro inesperado ao processar pedido de delivery: ' . $e->getMessage());
    responderPedidosDelivery(500, ['success' => false, 'message' => 'Não foi possível processar o pedido online.']);
}
