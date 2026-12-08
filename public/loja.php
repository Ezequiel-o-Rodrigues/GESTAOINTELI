<?php
require_once __DIR__ . '/../caixa-seguro-7xy3q9kkle/config/database.php';
require_once __DIR__ . '/../caixa-seguro-7xy3q9kkle/includes/menu-images.php';

$produtos = [];
$deliveryHours = ['18:00', '23:00'];
$deliveryAreas = [];
$erroLoja = false;

try {
    $database = new Database();
    $db = $database->getConnection();
    if (!$db instanceof PDO) {
        throw new RuntimeException('Não foi possível conectar ao banco de dados.');
    }

    $stmt = $db->query(
        "SELECT chave, valor FROM configuracoes_sistema
         WHERE chave IN ('delivery_horario_inicio', 'delivery_horario_fim')"
    );
    $hoursByKey = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    if (isset($hoursByKey['delivery_horario_inicio'], $hoursByKey['delivery_horario_fim'])) {
        $deliveryHours = [$hoursByKey['delivery_horario_inicio'], $hoursByKey['delivery_horario_fim']];
    }

    $deliveryAreas = $db->query(
        'SELECT bairro, taxa_entrega FROM delivery_areas WHERE ativo = 1 ORDER BY bairro'
    )->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $db->query(
        'SELECT p.id, p.nome, p.nome_publico, p.descricao_publica, p.preco,
                p.imagem, p.imagem_url, c.nome AS categoria_nome
         FROM produtos p
         INNER JOIN categorias c ON c.id = p.categoria_id
         WHERE p.ativo = 1 AND p.disponivel_delivery = 1
         ORDER BY c.nome, p.nome'
    );
    $produtos = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Erro ao carregar a loja de delivery: ' . $e->getMessage());
    http_response_code(503);
    $erroLoja = true;
} catch (RuntimeException $e) {
    error_log('Erro ao carregar a loja de delivery: ' . $e->getMessage());
    http_response_code(503);
    $erroLoja = true;
}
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
    <link rel="stylesheet" href="loja.css?v=20261208-1">
</head>
<body>
    <header class="store-header">
        <a class="store-back-link" href="cardapio.php">← Voltar ao cardápio</a>
        <span class="eyebrow">Pedido para entrega</span>
        <h1>Delivery online</h1>
        <p>Uma experiência de pedido separada do cardápio de mesa.</p>
    </header>

    <main class="container store-main">
        <section class="store-notice" aria-labelledby="storeNoticeTitle">
            <h2 id="storeNoticeTitle">Estamos preparando a loja online</h2>
            <p>O carrinho e a finalização segura do pedido serão liberados na próxima etapa. O cardápio para consumo no restaurante continua disponível.</p>
            <p class="store-hours">Horário previsto: <?= htmlspecialchars($deliveryHours[0], ENT_QUOTES, 'UTF-8') ?> às <?= htmlspecialchars($deliveryHours[1], ENT_QUOTES, 'UTF-8') ?></p>
        </section>

        <?php if ($erroLoja): ?>
            <p class="store-empty" role="status">A loja está temporariamente indisponível. Tente novamente mais tarde.</p>
        <?php elseif (!$produtos): ?>
            <p class="store-empty">Ainda não há produtos habilitados para delivery.</p>
        <?php else: ?>
            <section class="store-catalog" aria-labelledby="storeCatalogTitle">
                <h2 id="storeCatalogTitle">Produtos que estarão disponíveis para entrega</h2>
                <div class="store-product-grid">
                    <?php foreach ($produtos as $produto): ?>
                        <?php
                        $imagem = menuResolveImageSource(
                            $produto['imagem'] ?? '',
                            $produto['imagem_url'] ?? '',
                            __DIR__ . '/images/menu',
                            'images/menu/'
                        );
                        $nome = $produto['nome_publico'] ?: $produto['nome'];
                        ?>
                        <article class="store-product">
                            <?php if ($imagem !== 'images/menu/default.png'): ?>
                                <img src="<?= htmlspecialchars($imagem, ENT_QUOTES, 'UTF-8') ?>"
                                     alt="" loading="lazy">
                            <?php else: ?>
                                <div class="store-product-placeholder" aria-hidden="true">🔥</div>
                            <?php endif; ?>
                            <div class="store-product-info">
                                <p class="store-product-category"><?= htmlspecialchars($produto['categoria_nome'], ENT_QUOTES, 'UTF-8') ?></p>
                                <h3><?= htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') ?></h3>
                                <?php if (!empty($produto['descricao_publica'])): ?>
                                    <p><?= htmlspecialchars($produto['descricao_publica'], ENT_QUOTES, 'UTF-8') ?></p>
                                <?php endif; ?>
                                <strong>R$ <?= number_format((float) $produto['preco'], 2, ',', '.') ?></strong>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>
        <?php if (!$erroLoja && $deliveryAreas): ?>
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
    </main>
</body>
</html>
