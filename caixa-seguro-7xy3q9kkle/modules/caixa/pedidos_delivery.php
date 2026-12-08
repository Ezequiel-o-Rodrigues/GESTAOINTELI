<?php
require_once __DIR__ . '/../../config/paths.php';
require_once __DIR__ . '/../../includes/permissions.php';
requireModuleAccess('caixa');
require_once __DIR__ . '/../../config/database.php';

if (!isset($_SESSION['csrf_cashier'])) {
    $_SESSION['csrf_cashier'] = bin2hex(random_bytes(32));
}

$tituloPagina = 'Pedidos delivery | Caixa';
$deliveryOrdersConfig = [
    'apiUrl' => PathConfig::api('pedidos_delivery.php'),
    'cashierUrl' => PathConfig::modules('caixa/'),
    'csrfToken' => $_SESSION['csrf_cashier']
];

require_once __DIR__ . '/../../includes/header.php';
?>

<div class="container py-4 delivery-orders-page">
    <header class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
        <div>
            <a class="text-decoration-none" href="<?= htmlspecialchars(PathConfig::modules('caixa/'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="bi bi-arrow-left" aria-hidden="true"></i> Voltar ao caixa
            </a>
            <p class="text-uppercase small text-muted mt-3 mb-1">Operação de delivery</p>
            <h1 class="h2 mb-1">Pedidos online</h1>
            <p class="text-muted mb-0">Pedidos pendentes e em andamento. A lista atualiza automaticamente.</p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <span id="deliveryPendingCount" class="badge text-bg-danger" aria-live="polite">0 pendentes</span>
            <button type="button" class="btn btn-outline-secondary" id="deliverySoundToggle" aria-pressed="false">
                <i class="bi bi-volume-mute" aria-hidden="true"></i> Ativar som
            </button>
            <button type="button" class="btn btn-outline-primary" id="deliveryRefresh">
                <i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Atualizar
            </button>
        </div>
    </header>

    <div id="deliveryOrdersMessage" class="alert alert-info" role="status" aria-live="polite">
        Carregando pedidos...
    </div>
    <section id="deliveryOrdersList" class="d-grid gap-3" aria-label="Pedidos online"></section>
</div>

<script id="deliveryOrdersConfig" type="application/json"><?= json_encode($deliveryOrdersConfig, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?></script>
<script src="<?= htmlspecialchars(PathConfig::modules('caixa/pedidos_delivery.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= filemtime(__DIR__ . '/pedidos_delivery.js') ?>" defer></script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
