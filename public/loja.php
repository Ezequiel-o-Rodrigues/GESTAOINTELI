<?php
require_once __DIR__ . '/../caixa-seguro-7xy3q9kkle/config/auth.php';
require_once __DIR__ . '/../caixa-seguro-7xy3q9kkle/config/database.php';
require_once __DIR__ . '/../caixa-seguro-7xy3q9kkle/includes/menu-images.php';

function lojaHorarioValido($start, $end): bool
{
    return is_string($start)
        && is_string($end)
        && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $start)
        && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $end)
        && $start !== $end;
}

function lojaAbertaAgora(string $start, string $end): bool
{
    $now = date('H:i');
    if ($start < $end) {
        return $now >= $start && $now < $end;
    }
    return $now >= $start || $now < $end;
}

function lojaCentavos($amount): int
{
    $amount = (string) $amount;
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) {
        return 0;
    }
    $parts = explode('.', $amount, 2);
    return ((int) $parts[0] * 100) + (int) substr(str_pad($parts[1] ?? '', 2, '0'), 0, 2);
}

if (!isset($_SESSION['delivery_order_csrf'])) {
    $_SESSION['delivery_order_csrf'] = bin2hex(random_bytes(32));
}
$checkoutToken = bin2hex(random_bytes(32));
$orderTokens = $_SESSION['delivery_order_tokens'] ?? [];
if (!is_array($orderTokens)) {
    $orderTokens = [];
}
$orderTokens[$checkoutToken] = ['used' => false];
while (count($orderTokens) > 5) {
    reset($orderTokens);
    unset($orderTokens[key($orderTokens)]);
}
$_SESSION['delivery_order_tokens'] = $orderTokens;

$produtos = [];
$addonsPorProduto = [];
$deliveryAreas = [];
$deliveryHours = ['18:00', '23:00'];
$checkoutSchemaReady = false;
$deliveryOperationsReady = false;
$checkoutOperationalReady = false;
$restaurantNumberReady = false;
$deliveryIsOpen = false;
$erroLoja = false;

try {
    $database = new Database();
    $db = $database->getConnection();
    if (!$db instanceof PDO) {
        throw new RuntimeException('Não foi possível conectar ao banco de dados.');
    }

    $db->exec('SET NAMES utf8mb4');
    $stmt = $db->query(
        "SELECT chave, valor FROM configuracoes_sistema
         WHERE chave IN ('delivery_whatsapp_number', 'delivery_horario_inicio', 'delivery_horario_fim',
                         'delivery_checkout_enabled')"
    );
    $settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $restaurantNumberReady = isset($settings['delivery_whatsapp_number'])
        && preg_match('/^55\d{10,11}$/', (string) $settings['delivery_whatsapp_number']) === 1;
    $checkoutOperationalReady = ($settings['delivery_checkout_enabled'] ?? '0') === '1';
    if (isset($settings['delivery_horario_inicio'], $settings['delivery_horario_fim'])
        && lojaHorarioValido($settings['delivery_horario_inicio'], $settings['delivery_horario_fim'])) {
        $deliveryHours = [$settings['delivery_horario_inicio'], $settings['delivery_horario_fim']];
        $deliveryIsOpen = lojaAbertaAgora($deliveryHours[0], $deliveryHours[1]);
    }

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
    $hasOrderColumns = (int) $stmt->fetchColumn() === 4;
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?'
    );
    $stmt->execute(['produto_delivery_adicionais']);
    $checkoutSchemaReady = $hasOrderColumns && (int) $stmt->fetchColumn() > 0;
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
    $deliveryOperationsReady = (int) $stmt->fetchColumn() === 12;

    $deliveryAreas = $db->query(
        'SELECT id, bairro, taxa_entrega FROM delivery_areas WHERE ativo = 1 ORDER BY bairro'
    )->fetchAll(PDO::FETCH_ASSOC);
    $produtos = $db->query(
        'SELECT p.id, p.nome, p.nome_publico, p.descricao_publica, p.preco,
                p.imagem, p.imagem_url, c.nome AS categoria_nome
         FROM produtos p
         INNER JOIN categorias c ON c.id = p.categoria_id
         WHERE p.ativo = 1 AND p.disponivel_delivery = 1
         ORDER BY c.nome, p.nome'
    )->fetchAll(PDO::FETCH_ASSOC);
    if ($checkoutSchemaReady && $produtos) {
        $stmt = $db->query(
            'SELECT id, produto_id, nome, preco
             FROM produto_delivery_adicionais
             WHERE ativo = 1
             ORDER BY produto_id, nome'
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $addon) {
            $addonsPorProduto[(int) $addon['produto_id']][] = [
                'id' => (int) $addon['id'],
                'nome' => (string) $addon['nome'],
                'preco_centavos' => lojaCentavos($addon['preco'])
            ];
        }
    }
} catch (PDOException $e) {
    error_log('Erro ao carregar a loja de delivery: ' . $e->getMessage());
    http_response_code(503);
    $erroLoja = true;
} catch (RuntimeException $e) {
    error_log('Erro ao carregar a loja de delivery: ' . $e->getMessage());
    http_response_code(503);
    $erroLoja = true;
}

$storeProducts = [];
foreach ($produtos as $produto) {
    $image = menuResolveImageSource(
        $produto['imagem'] ?? '',
        $produto['imagem_url'] ?? '',
        __DIR__ . '/images/menu',
        'images/menu/'
    );
    $storeProducts[] = [
        'id' => (int) $produto['id'],
        'nome' => (string) ($produto['nome_publico'] ?: $produto['nome']),
        'descricao' => (string) ($produto['descricao_publica'] ?? ''),
        'categoria' => (string) $produto['categoria_nome'],
        'preco_centavos' => lojaCentavos($produto['preco']),
        'imagem' => $image,
        'adicionais' => $addonsPorProduto[(int) $produto['id']] ?? []
    ];
}

$checkoutEnabled = !$erroLoja
    && $checkoutSchemaReady
    && $deliveryOperationsReady
    && $checkoutOperationalReady
    && $restaurantNumberReady
    && $deliveryIsOpen
    && $deliveryAreas
    && $storeProducts;
$publicStoreConfig = [
    'products' => $storeProducts,
    'areas' => array_map(static function (array $area): array {
        return [
            'id' => (int) $area['id'],
            'bairro' => (string) $area['bairro'],
            'taxa_centavos' => lojaCentavos($area['taxa_entrega'])
        ];
    }, $deliveryAreas),
    'csrfToken' => $_SESSION['delivery_order_csrf'],
    'idempotencyKey' => $checkoutToken,
    'createOrderUrl' => 'api/criar_pedido.php'
];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#12090b">
    <title>Delivery online | Espetinho do Júnior</title> 
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Fraunces:opsz,wght@9..144,400;9..144,500;9..144,600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="cardapio.css?v=20261208-1">
    <link rel="stylesheet" href="loja.css?v=20261208-3">
</head>
<body>
    <header class="store-header">
        <a class="store-back-link" href="cardapio.php">← Voltar ao cardápio de mesa</a>
        <span class="eyebrow">Pedido para entrega</span>
        <h1>Delivery online</h1>
        <p>Peça pelo site, sem baixar aplicativo e sem criar senha.</p>
        <p class="store-hours">
            <?= $deliveryIsOpen ? 'Delivery aberto' : 'Delivery fechado' ?>
            · <?= htmlspecialchars($deliveryHours[0], ENT_QUOTES, 'UTF-8') ?> às <?= htmlspecialchars($deliveryHours[1], ENT_QUOTES, 'UTF-8') ?>
        </p>
    </header>

    <main class="container store-main">
        <?php if ($erroLoja): ?>
            <p class="store-empty" role="alert">A loja está temporariamente indisponível. Tente novamente mais tarde.</p>
        <?php else: ?>
            <?php if (!$checkoutSchemaReady): ?>
                <p class="store-status store-status--warning" role="status">O checkout está sendo preparado. A finalização online estará disponível após a instalação das migrações do checkout e das notificações da Meta.</p>
            <?php elseif (!$deliveryOperationsReady): ?>
                <p class="store-status store-status--warning" role="status">A integração com o caixa está sendo instalada. Os pedidos serão liberados após essa etapa.</p>
            <?php elseif (!$checkoutOperationalReady): ?>
                <p class="store-status store-status--warning" role="status">O restaurante ainda não ativou o recebimento de pedidos online.</p>
            <?php elseif (!$restaurantNumberReady): ?>
                <p class="store-status store-status--warning" role="status">A loja ainda não está configurada para receber pedidos. Entre em contato com o restaurante.</p>
            <?php elseif (!$deliveryIsOpen): ?>
                <p class="store-status" role="status">Estamos fechados para delivery. Você pode montar o carrinho e voltar durante o horário de atendimento.</p>
            <?php elseif (!$deliveryAreas): ?>
                <p class="store-status store-status--warning" role="status">Ainda não há bairros cadastrados para entrega.</p>
            <?php endif; ?>

            <?php if (!$storeProducts): ?>
                <p class="store-empty">Ainda não há produtos habilitados para delivery.</p>
            <?php else: ?>
                <div class="store-layout">
                    <section class="store-catalog" aria-labelledby="storeCatalogTitle">
                        <h2 id="storeCatalogTitle">Escolha seus produtos</h2>
                        <div class="store-product-grid">
                            <?php foreach ($storeProducts as $product): ?>
                                <article class="store-product" data-product-id="<?= (int) $product['id'] ?>">
                                    <?php if ($product['imagem'] !== 'images/menu/default.png'): ?>
                                        <img src="<?= htmlspecialchars($product['imagem'], ENT_QUOTES, 'UTF-8') ?>"
                                             alt="" loading="lazy">
                                    <?php else: ?>
                                        <div class="store-product-placeholder" aria-hidden="true">🔥</div>
                                    <?php endif; ?>
                                    <div class="store-product-info">
                                        <p class="store-product-category"><?= htmlspecialchars($product['categoria'], ENT_QUOTES, 'UTF-8') ?></p>
                                        <h3><?= htmlspecialchars($product['nome'], ENT_QUOTES, 'UTF-8') ?></h3>
                                        <?php if ($product['descricao'] !== ''): ?>
                                            <p><?= htmlspecialchars($product['descricao'], ENT_QUOTES, 'UTF-8') ?></p>
                                        <?php endif; ?>
                                        <strong>R$ <?= number_format($product['preco_centavos'] / 100, 2, ',', '.') ?></strong>
                                        <?php if ($product['adicionais']): ?>
                                            <fieldset class="store-addons">
                                                <legend>Adicionais</legend>
                                                <?php foreach ($product['adicionais'] as $addon): ?>
                                                    <label>
                                                        <input type="checkbox" class="store-addon"
                                                               value="<?= (int) $addon['id'] ?>">
                                                        <span><?= htmlspecialchars($addon['nome'], ENT_QUOTES, 'UTF-8') ?></span>
                                                        <strong>+ R$ <?= number_format($addon['preco_centavos'] / 100, 2, ',', '.') ?></strong>
                                                    </label>
                                                <?php endforeach; ?>
                                            </fieldset>
                                        <?php endif; ?>
                                        <button class="store-add-button" type="button" data-add-product="<?= (int) $product['id'] ?>">
                                            Adicionar ao carrinho
                                        </button>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <aside class="store-cart" aria-labelledby="cartTitle">
                        <h2 id="cartTitle">Seu pedido</h2>
                        <div id="cartItems" class="store-cart-items" aria-live="polite"></div>
                        <div class="store-totals">
                            <p><span>Subtotal</span><strong id="cartSubtotal">R$ 0,00</strong></p>
                            <p><span>Entrega</span><strong id="cartDeliveryFee">Selecione o bairro</strong></p>
                            <p class="store-grand-total"><span>Total</span><strong id="cartTotal">R$ 0,00</strong></p>
                        </div>

                        <form id="checkoutForm" class="store-checkout" <?= !$checkoutEnabled ? 'aria-disabled="true"' : '' ?>>
                            <h3>Dados para entrega</h3>
                            <label for="deliveryArea">Bairro</label>
                            <select id="deliveryArea" name="delivery_area_id" required <?= !$deliveryAreas ? 'disabled' : '' ?>>
                                <option value="">Selecione seu bairro</option>
                                <?php foreach ($deliveryAreas as $area): ?>
                                    <option value="<?= (int) $area['id'] ?>">
                                        <?= htmlspecialchars($area['bairro'], ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>

                            <label for="customerName">Seu nome</label>
                            <input id="customerName" name="cliente_nome" autocomplete="name" maxlength="120" required>

                            <label for="customerPhone">WhatsApp para contato</label>
                            <input id="customerPhone" name="cliente_telefone" type="tel" inputmode="tel"
                                   autocomplete="tel" maxlength="24" placeholder="(64) 99999-9999" required>

                            <label class="store-whatsapp-consent">
                                <input name="aceita_atualizacoes_whatsapp" type="checkbox" value="1">
                                <span>Autorizo o Espetinho do Júnior a enviar atualizações deste pedido pelo WhatsApp. Opcional; posso fazer o pedido sem autorizar.</span>
                            </label>

                            <label for="street">Rua ou avenida</label>
                            <input id="street" name="endereco_logradouro" autocomplete="address-line1" maxlength="160" required>

                            <label for="streetNumber">Número</label>
                            <input id="streetNumber" name="endereco_numero" maxlength="30" required>

                            <label for="addressComplement">Complemento <span>(opcional)</span></label>
                            <input id="addressComplement" name="endereco_complemento" autocomplete="address-line2" maxlength="120">

                            <label for="addressReference">Referência <span>(opcional)</span></label>
                            <input id="addressReference" name="endereco_referencia" maxlength="255">

                            <label for="paymentMethod">Forma de pagamento</label>
                            <select id="paymentMethod" name="forma_pagamento" required>
                                <option value="dinheiro">Dinheiro</option>
                                <option value="pix">Pix</option>
                                <option value="cartao_entrega">Cartão na entrega</option>
                            </select>

                            <div id="changeField" class="store-change-field">
                                <label for="changeFor">Troco para <span>(opcional)</span></label>
                                <input id="changeFor" name="troco_para" inputmode="decimal" placeholder="0,00">
                            </div>

                            <label for="orderNote">Observações do pedido <span>(opcional)</span></label>
                            <textarea id="orderNote" name="observacoes" rows="2" maxlength="500"></textarea>

                            <p class="store-privacy-note">Usaremos seus dados para registrar e entregar este pedido. O pedido só será confirmado pelo restaurante.</p>
                            <button id="submitOrder" class="store-submit-button" type="submit"
                                    data-checkout-ready="<?= $checkoutEnabled ? '1' : '0' ?>"
                                    <?= !$checkoutEnabled ? 'disabled' : '' ?>>
                                Finalizar e abrir WhatsApp
                            </button>
                            <p id="checkoutMessage" class="store-checkout-message" role="status" aria-live="polite"></p>
                        </form>
                    </aside>
                </div>
            <?php endif; ?>

            <?php if ($deliveryAreas): ?>
                <section class="store-areas" aria-labelledby="storeAreasTitle">
                    <h2 id="storeAreasTitle">Áreas de entrega</h2>
                    <ul>
                        <?php foreach ($deliveryAreas as $area): ?>
                            <li>
                                <span><?= htmlspecialchars($area['bairro'], ENT_QUOTES, 'UTF-8') ?></span>
                                <strong>R$ <?= number_format((float) $area['taxa_entrega'], 2, ',', '.') ?></strong>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>
        <?php endif; ?>
    </main>
    <script id="deliveryStoreConfig" type="application/json"><?= json_encode($publicStoreConfig, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <script src="loja.js?v=20261208-3" defer></script>
</body>
</html>
