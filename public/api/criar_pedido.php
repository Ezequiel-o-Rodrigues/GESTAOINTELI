<?php
ob_start();
require_once __DIR__ . '/../../caixa-seguro-7xy3q9kkle/config/auth.php';
require_once __DIR__ . '/../../caixa-seguro-7xy3q9kkle/config/database.php';

function responderPedidoOnline(int $status, array $payload): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function rejeitarPedidoOnline(int $status, string $message): void
{
    throw new DomainException($message, $status);
}

function textoPedidoOnline($value, string $label, int $maxLength, bool $required = true): string
{
    if (!is_string($value)) {
        rejeitarPedidoOnline(400, $label . ' inválido.');
    }
    $value = trim($value);
    $value = preg_replace('/\s+/u', ' ', $value);
    if ($value === null) {
        rejeitarPedidoOnline(400, $label . ' contém caracteres inválidos.');
    }
    $length = preg_match_all('/./us', $value);
    if ($length === false || ($required && $value === '') || $length > $maxLength) {
        rejeitarPedidoOnline(400, 'Confira o campo ' . $label . '.');
    }
    return $value;
}

function centavosPedidoOnline($decimal): int
{
    $value = (string) $decimal;
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $value)) {
        rejeitarPedidoOnline(503, 'Um valor financeiro do cardápio está inválido.');
    }
    $parts = explode('.', $value, 2);
    $fraction = str_pad($parts[1] ?? '', 2, '0');
    return ((int) $parts[0] * 100) + (int) substr($fraction, 0, 2);
}

function dinheiroPedidoOnline(int $cents): string
{
    return number_format($cents / 100, 2, ',', '.');
}

function horarioDeliveryAberto(string $start, string $end): bool
{
    if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $start)
        || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $end)
        || $start === $end) {
        rejeitarPedidoOnline(503, 'O horário de delivery não está configurado corretamente.');
    }
    $now = date('H:i');
    if ($start < $end) {
        return $now >= $start && $now < $end;
    }
    return $now >= $start || $now < $end;
}

function mensagemWhatsAppPedidoOnline(array $order, array $items): string
{
    $lines = [
        '*NOVO PEDIDO - PROTOCOLO ' . $order['protocolo'] . '*',
        '-----------------------------------',
        '*Cliente:* ' . $order['cliente_nome'],
        '*Telefone:* ' . $order['cliente_telefone'],
        '-----------------------------------',
        '*ITENS DO PEDIDO:*'
    ];

    foreach ($items as $item) {
        $lines[] = (int) $item['quantidade'] . 'x ' . $item['produto_nome_snapshot']
            . ' (R$ ' . dinheiroPedidoOnline(centavosPedidoOnline($item['subtotal'])) . ')';
        $options = json_decode((string) ($item['opcoes_snapshot'] ?? ''), true);
        if (is_array($options)) {
            foreach ($options as $option) {
                if (is_array($option) && isset($option['nome'], $option['preco'])) {
                    $lines[] = '   + Adicional: ' . $option['nome']
                        . ' (R$ ' . dinheiroPedidoOnline(centavosPedidoOnline($option['preco'])) . ')';
                }
            }
        }
        if (!empty($item['observacoes'])) {
            $lines[] = '   _Obs: ' . $item['observacoes'] . '_';
        }
    }

    $address = $order['endereco_logradouro'] . ', ' . $order['endereco_numero'];
    if (!empty($order['endereco_complemento'])) {
        $address .= ', ' . $order['endereco_complemento'];
    }
    if (!empty($order['endereco_referencia'])) {
        $address .= ' (Ref.: ' . $order['endereco_referencia'] . ')';
    }
    $address .= ' - ' . $order['endereco_bairro'];

    $paymentLabels = [
        'pix' => 'Pix',
        'cartao_entrega' => 'Cartão na entrega',
        'dinheiro' => 'Dinheiro'
    ];
    $lines[] = '-----------------------------------';
    $lines[] = '*Entrega:* ' . $address;
    $lines[] = '*Taxa de entrega:* R$ ' . dinheiroPedidoOnline(centavosPedidoOnline($order['taxa_entrega']));
    $lines[] = '*TOTAL:* R$ ' . dinheiroPedidoOnline(centavosPedidoOnline($order['total']));
    $lines[] = '*Pagamento:* ' . ($paymentLabels[$order['forma_pagamento']] ?? $order['forma_pagamento']);
    if ($order['troco_para'] !== null) {
        $lines[] = '*Troco para:* R$ ' . dinheiroPedidoOnline(centavosPedidoOnline($order['troco_para']));
    }
    if (!empty($order['observacoes'])) {
        $lines[] = '*Observações do pedido:* ' . $order['observacoes'];
    }
    $lines[] = '-----------------------------------';
    $lines[] = '_Aguardando confirmação do restaurante._';
    return implode("\n", $lines);
}

function linkWhatsAppPedidoOnline(array $order, array $items): string
{
    $number = (string) ($order['whatsapp_destino'] ?? '');
    $message = mensagemWhatsAppPedidoOnline($order, $items);
    return 'https://wa.me/' . rawurlencode($number) . '?text=' . rawurlencode($message);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    responderPedidoOnline(405, ['success' => false, 'message' => 'Método não permitido.']);
}

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($contentType, 'application/json') === false) {
    responderPedidoOnline(415, ['success' => false, 'message' => 'Envie os dados do pedido em JSON.']);
}

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 32768) {
    responderPedidoOnline(413, ['success' => false, 'message' => 'O pedido excedeu o tamanho permitido.']);
}
$requestBody = file_get_contents('php://input');
if (!is_string($requestBody) || strlen($requestBody) > 32768) {
    responderPedidoOnline(413, ['success' => false, 'message' => 'O pedido excedeu o tamanho permitido.']);
}
$data = json_decode($requestBody, true);
if (!is_array($data)) {
    responderPedidoOnline(400, ['success' => false, 'message' => 'Dados do pedido inválidos.']);
}

$csrfToken = $data['csrf_token'] ?? null;
$idempotencyKey = $data['idempotency_key'] ?? null;
$orderTokens = $_SESSION['delivery_order_tokens'] ?? [];
if (!is_string($csrfToken) || !isset($_SESSION['delivery_order_csrf'])
    || !hash_equals($_SESSION['delivery_order_csrf'], $csrfToken)
    || !is_string($idempotencyKey)
    || !preg_match('/^[a-f0-9]{64}$/', $idempotencyKey)
    || !is_array($orderTokens)
    || !array_key_exists($idempotencyKey, $orderTokens)) {
    responderPedidoOnline(403, ['success' => false, 'message' => 'Sessão do pedido expirada. Atualize a página e tente novamente.']);
}

try {
    $customerName = textoPedidoOnline($data['cliente_nome'] ?? null, 'nome', 120);
    $phoneInput = textoPedidoOnline($data['cliente_telefone'] ?? null, 'WhatsApp', 24);
    $customerPhone = preg_replace('/\D+/', '', $phoneInput);
    if (!is_string($customerPhone) || !preg_match('/^\d{10,13}$/', $customerPhone)) {
        rejeitarPedidoOnline(400, 'Informe um WhatsApp com DDD válido.');
    }
    $whatsappUpdatesOptIn = $data['aceita_atualizacoes_whatsapp'] ?? false;
    if (!is_bool($whatsappUpdatesOptIn)) {
        rejeitarPedidoOnline(400, 'A autorização para atualizações pelo WhatsApp é inválida.');
    }
    $street = textoPedidoOnline($data['endereco_logradouro'] ?? null, 'logradouro', 160);
    $streetNumber = textoPedidoOnline($data['endereco_numero'] ?? null, 'número', 30);
    $complement = textoPedidoOnline($data['endereco_complemento'] ?? '', 'complemento', 120, false);
    $reference = textoPedidoOnline($data['endereco_referencia'] ?? '', 'referência', 255, false);
    $orderNote = textoPedidoOnline($data['observacoes'] ?? '', 'observações', 500, false);

    $areaId = filter_var($data['delivery_area_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$areaId || $areaId < 1) {
        rejeitarPedidoOnline(400, 'Selecione um bairro atendido pelo delivery.');
    }

    $paymentMethod = $data['forma_pagamento'] ?? null;
    if (!is_string($paymentMethod) || !in_array($paymentMethod, ['pix', 'cartao_entrega', 'dinheiro'], true)) {
        rejeitarPedidoOnline(400, 'Selecione uma forma de pagamento válida.');
    }
    $changeInput = $data['troco_para'] ?? '';
    if (!is_string($changeInput) && !is_int($changeInput) && !is_float($changeInput)) {
        rejeitarPedidoOnline(400, 'Informe um valor válido para o troco.');
    }
    $changeInput = trim((string) $changeInput);
    $changeCents = null;
    if ($changeInput !== '') {
        $changeInput = str_replace(',', '.', $changeInput);
        if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $changeInput)) {
            rejeitarPedidoOnline(400, 'Informe um valor válido para o troco.');
        }
        $changeCents = centavosPedidoOnline($changeInput);
    }
    if ($paymentMethod !== 'dinheiro' && $changeCents !== null) {
        rejeitarPedidoOnline(400, 'Troco só pode ser informado para pagamento em dinheiro.');
    }

    $rawItems = $data['itens'] ?? null;
    if (!is_array($rawItems) || count($rawItems) < 1 || count($rawItems) > 30) {
        rejeitarPedidoOnline(400, 'Adicione ao carrinho de 1 a 30 itens.');
    }
    $items = [];
    $requestedQuantities = [];
    foreach ($rawItems as $rawItem) {
        if (!is_array($rawItem)) {
            rejeitarPedidoOnline(400, 'Um dos itens do pedido é inválido.');
        }
        $productId = filter_var($rawItem['produto_id'] ?? null, FILTER_VALIDATE_INT);
        $quantity = filter_var($rawItem['quantidade'] ?? null, FILTER_VALIDATE_INT);
        if (!$productId || $productId < 1 || !$quantity || $quantity < 1 || $quantity > 20) {
            rejeitarPedidoOnline(400, 'Confira o produto e a quantidade dos itens.');
        }
        $optionIds = $rawItem['adicionais'] ?? [];
        if (!is_array($optionIds) || count($optionIds) > 10) {
            rejeitarPedidoOnline(400, 'A lista de adicionais é inválida.');
        }
        $normalizedOptionIds = [];
        foreach ($optionIds as $rawOptionId) {
            $optionId = filter_var($rawOptionId, FILTER_VALIDATE_INT);
            if (!$optionId || $optionId < 1 || isset($normalizedOptionIds[$optionId])) {
                rejeitarPedidoOnline(400, 'Um dos adicionais selecionados é inválido.');
            }
            $normalizedOptionIds[$optionId] = $optionId;
        }
        $itemNote = textoPedidoOnline($rawItem['observacoes'] ?? '', 'observação do item', 300, false);
        $items[] = [
            'produto_id' => (int) $productId,
            'quantidade' => (int) $quantity,
            'adicionais' => array_values($normalizedOptionIds),
            'observacoes' => $itemNote
        ];
        $requestedQuantities[(int) $productId] = ($requestedQuantities[(int) $productId] ?? 0) + (int) $quantity;
    }

    $database = new Database();
    $db = $database->getConnection();
    if (!$db instanceof PDO) {
        rejeitarPedidoOnline(503, 'A loja está temporariamente indisponível. Tente novamente.');
    }
    $db->exec('SET NAMES utf8mb4');

    $stmt = $db->prepare(
        'SELECT COUNT(DISTINCT COLUMN_NAME) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?
           AND COLUMN_NAME IN (?, ?, ?, ?)'
    );
    $stmt->execute([
        'pedidos_online',
        'idempotency_key',
        'whatsapp_destino',
        'aceita_atualizacoes_whatsapp',
        'aceita_atualizacoes_whatsapp_em'
    ]);
    $orderColumnsReady = (int) $stmt->fetchColumn() === 4;
    $stmt = $db->prepare(
        'SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME IN (?, ?, ?, ?)'
    );
    $stmt->execute([
        'pedidos_online',
        'itens_pedido_online',
        'delivery_areas',
        'produto_delivery_adicionais'
    ]);
    if (!$orderColumnsReady || (int) $stmt->fetchColumn() !== 4) {
        rejeitarPedidoOnline(503, 'O checkout ainda está sendo preparado. Tente novamente mais tarde.');
    }
    $stmt = $db->prepare(
        'SELECT COUNT(DISTINCT CONCAT(TABLE_NAME, CHAR(0), COLUMN_NAME))
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND ((TABLE_NAME = ? AND COLUMN_NAME IN (?, ?, ?))
             OR (TABLE_NAME = ? AND COLUMN_NAME = ?)
             OR (TABLE_NAME = ? AND COLUMN_NAME IN (?, ?))
             OR (TABLE_NAME = ? AND COLUMN_NAME IN (?, ?))
             OR (TABLE_NAME = ? AND COLUMN_NAME IN (?, ?, ?, ?)))'
    );
    $stmt->execute([
        'pedidos_online', 'comanda_id', 'operador_status_id', 'aceito_em',
        'comandas', 'origem',
        'itens_comanda', 'nome_produto_delivery_snapshot', 'observacoes_delivery',
        'categorias', 'setor_producao', 'destino_impressao_id',
        'itens_comanda', 'setor_producao_snapshot', 'destino_impressao_snapshot',
        'producao_impresso_em', 'producao_cancelamento_impresso_em'
    ]);
    if ((int) $stmt->fetchColumn() !== 12) {
        rejeitarPedidoOnline(503, 'A integração operacional com o caixa ainda está sendo preparada.');
    }

    $db->beginTransaction();
    $stmt = $db->prepare(
        'SELECT id FROM pedidos_online WHERE idempotency_key = ? FOR UPDATE'
    );
    $stmt->execute([$idempotencyKey]);
    $existingOrderId = $stmt->fetchColumn();
    if ($existingOrderId) {
        $stmt = $db->prepare('SELECT * FROM pedidos_online WHERE id = ?');
        $stmt->execute([(int) $existingOrderId]);
        $existingOrder = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = $db->prepare('SELECT * FROM itens_pedido_online WHERE pedido_id = ? ORDER BY id');
        $stmt->execute([(int) $existingOrderId]);
        $existingItems = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $db->commit();
        responderPedidoOnline(200, [
            'success' => true,
            'protocolo' => $existingOrder['protocolo'],
            'whatsapp_url' => linkWhatsAppPedidoOnline($existingOrder, $existingItems)
        ]);
    }

    $stmt = $db->prepare(
        "SELECT chave, valor FROM configuracoes_sistema
         WHERE chave IN ('delivery_whatsapp_number', 'delivery_horario_inicio', 'delivery_horario_fim',
                         'delivery_checkout_enabled')"
    );
    $stmt->execute();
    $settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    if (($settings['delivery_checkout_enabled'] ?? '0') !== '1') {
        rejeitarPedidoOnline(409, 'O recebimento de pedidos online será liberado após a integração com o caixa.');
    }
    $restaurantNumber = (string) ($settings['delivery_whatsapp_number'] ?? '');
    if (!preg_match('/^55\d{10,11}$/', $restaurantNumber)) {
        rejeitarPedidoOnline(409, 'O restaurante ainda não configurou o WhatsApp para pedidos online.');
    }
    $deliveryStart = (string) ($settings['delivery_horario_inicio'] ?? '');
    $deliveryEnd = (string) ($settings['delivery_horario_fim'] ?? '');
    if (!horarioDeliveryAberto($deliveryStart, $deliveryEnd)) {
        rejeitarPedidoOnline(409, 'O delivery está fechado neste horário. Confira os horários informados na loja.');
    }

    $stmt = $db->prepare('SELECT bairro, taxa_entrega FROM delivery_areas WHERE id = ? AND ativo = 1 FOR UPDATE');
    $stmt->execute([(int) $areaId]);
    $area = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$area) {
        rejeitarPedidoOnline(409, 'O bairro selecionado não está mais disponível para entrega. Atualize a página.');
    }
    $deliveryFeeCents = centavosPedidoOnline($area['taxa_entrega']);

    $productIds = array_keys($requestedQuantities);
    $placeholders = implode(', ', array_fill(0, count($productIds), '?'));
    $stmt = $db->prepare(
        "SELECT id, nome, nome_publico, preco, estoque_atual
         FROM produtos
         WHERE id IN ($placeholders) AND ativo = 1 AND disponivel_delivery = 1
         ORDER BY id
         FOR UPDATE"
    );
    $stmt->execute($productIds);
    $productsById = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $product) {
        $productsById[(int) $product['id']] = $product;
    }
    if (count($productsById) !== count($productIds)) {
        rejeitarPedidoOnline(409, 'Um ou mais produtos não estão mais disponíveis para delivery. Atualize o carrinho.');
    }
    foreach ($requestedQuantities as $productId => $quantity) {
        if ((float) $productsById[$productId]['estoque_atual'] < $quantity) {
            rejeitarPedidoOnline(409, 'Estoque insuficiente para ' . $productsById[$productId]['nome'] . '. Atualize o carrinho.');
        }
    }

    $subtotalCents = 0;
    foreach ($items as &$item) {
        $product = $productsById[$item['produto_id']];
        $basePriceCents = centavosPedidoOnline($product['preco']);
        $selectedAddons = [];
        $addonPriceCents = 0;
        if ($item['adicionais']) {
            $optionPlaceholders = implode(', ', array_fill(0, count($item['adicionais']), '?'));
            $stmt = $db->prepare(
                "SELECT id, nome, preco
                 FROM produto_delivery_adicionais
                 WHERE produto_id = ? AND ativo = 1 AND id IN ($optionPlaceholders)
                 ORDER BY id"
            );
            $stmt->execute(array_merge([$item['produto_id']], $item['adicionais']));
            $optionsById = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $option) {
                $optionsById[(int) $option['id']] = $option;
            }
            if (count($optionsById) !== count($item['adicionais'])) {
                rejeitarPedidoOnline(409, 'Um adicional do carrinho não está mais disponível. Atualize o pedido.');
            }
            foreach ($item['adicionais'] as $optionId) {
                $option = $optionsById[$optionId];
                $optionCents = centavosPedidoOnline($option['preco']);
                $addonPriceCents += $optionCents;
                $selectedAddons[] = [
                    'nome' => (string) $option['nome'],
                    'preco' => number_format($optionCents / 100, 2, '.', '')
                ];
            }
        }
        $lineTotalCents = ($basePriceCents + $addonPriceCents) * $item['quantidade'];
        $subtotalCents += $lineTotalCents;
        $item['produto_nome'] = (string) ($product['nome_publico'] ?: $product['nome']);
        $item['preco_unitario'] = number_format($basePriceCents / 100, 2, '.', '');
        $item['subtotal'] = number_format($lineTotalCents / 100, 2, '.', '');
        $item['opcoes_snapshot'] = json_encode($selectedAddons, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    unset($item);

    $totalCents = $subtotalCents + $deliveryFeeCents;
    if ($subtotalCents > 9999999999 || $totalCents > 9999999999) {
        rejeitarPedidoOnline(400, 'O total do pedido excede o limite permitido.');
    }
    if ($paymentMethod === 'dinheiro' && $changeCents !== null && $changeCents < $totalCents) {
        rejeitarPedidoOnline(400, 'O valor informado para troco precisa cobrir o total do pedido.');
    }

    $protocol = '#' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $order = [
        'protocolo' => $protocol,
        'idempotency_key' => $idempotencyKey,
        'whatsapp_destino' => $restaurantNumber,
        'status' => 'AGUARDANDO_CONFIRMACAO',
        'cliente_nome' => $customerName,
        'cliente_telefone' => $customerPhone,
        'aceita_atualizacoes_whatsapp' => $whatsappUpdatesOptIn ? 1 : 0,
        'aceita_atualizacoes_whatsapp_em' => $whatsappUpdatesOptIn ? date('Y-m-d H:i:s') : null,
        'endereco_logradouro' => $street,
        'endereco_numero' => $streetNumber,
        'endereco_complemento' => $complement === '' ? null : $complement,
        'endereco_bairro' => (string) $area['bairro'],
        'endereco_referencia' => $reference === '' ? null : $reference,
        'forma_pagamento' => $paymentMethod,
        'troco_para' => $changeCents === null ? null : number_format($changeCents / 100, 2, '.', ''),
        'subtotal' => number_format($subtotalCents / 100, 2, '.', ''),
        'taxa_entrega' => number_format($deliveryFeeCents / 100, 2, '.', ''),
        'total' => number_format($totalCents / 100, 2, '.', ''),
        'observacoes' => $orderNote === '' ? null : $orderNote
    ];
    $stmt = $db->prepare(
        'INSERT INTO pedidos_online
            (protocolo, idempotency_key, whatsapp_destino, status, cliente_nome, cliente_telefone,
             aceita_atualizacoes_whatsapp, aceita_atualizacoes_whatsapp_em,
             endereco_logradouro, endereco_numero, endereco_complemento, endereco_bairro,
             endereco_referencia, forma_pagamento, troco_para, subtotal, taxa_entrega, total,
             observacoes)
         VALUES
            (:protocolo, :idempotency_key, :whatsapp_destino, :status, :cliente_nome, :cliente_telefone,
             :aceita_atualizacoes_whatsapp, :aceita_atualizacoes_whatsapp_em,
             :endereco_logradouro, :endereco_numero, :endereco_complemento, :endereco_bairro,
             :endereco_referencia, :forma_pagamento, :troco_para, :subtotal, :taxa_entrega, :total,
             :observacoes)'
    );
    $stmt->execute($order);
    $orderId = (int) $db->lastInsertId();

    $stmtItem = $db->prepare(
        'INSERT INTO itens_pedido_online
            (pedido_id, produto_id, produto_nome_snapshot, quantidade, preco_unitario,
             subtotal, opcoes_snapshot, observacoes)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($items as $item) {
        $stmtItem->execute([
            $orderId,
            $item['produto_id'],
            $item['produto_nome'],
            $item['quantidade'],
            $item['preco_unitario'],
            $item['subtotal'],
            $item['opcoes_snapshot'],
            $item['observacoes'] === '' ? null : $item['observacoes']
        ]);
    }
    $db->commit();

    $_SESSION['delivery_order_tokens'][$idempotencyKey] = ['used' => true];
    responderPedidoOnline(201, [
        'success' => true,
        'protocolo' => $protocol,
        'whatsapp_url' => linkWhatsAppPedidoOnline($order, $items)
    ]);
} catch (DomainException $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $status = (int) $e->getCode();
    if ($status < 400 || $status > 599) {
        $status = 400;
    }
    responderPedidoOnline($status, ['success' => false, 'message' => $e->getMessage()]);
} catch (PDOException $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Erro ao criar pedido online: ' . $e->getMessage());
    responderPedidoOnline(500, ['success' => false, 'message' => 'Não foi possível registrar o pedido. Tente novamente.']);
}
