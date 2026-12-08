<?php
require_once __DIR__ . '/../../includes/permissions.php';
requireModuleAccess('admin');
require_once PathConfig::config('database.php');
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/evolution-whatsapp.php';

if (!isset($_SESSION['csrf_admin_user'])) {
    $_SESSION['csrf_admin_user'] = bin2hex(random_bytes(32));
}

$erro = '';
$sucesso = $_SESSION['ecommerce_sucesso'] ?? '';
unset($_SESSION['ecommerce_sucesso']);
$db = null;
$schemaReady = false;
$whatsAppNumber = '';
$deliveryStart = '18:00';
$deliveryEnd = '23:00';
$products = [];
$deliveryAreas = [];
$deliveryAddons = [];
$checkoutSchemaReady = false;
$deliveryOperationsSchemaReady = false;
$deliveryCheckoutEnabled = false;
$evolutionBaseUrl = '';
$evolutionInstance = '';
$evolutionEnabled = false;
$evolutionApiKeyConfigured = false;
$evolutionWebhookBaseUrl = '';
$evolutionConnectionState = '';
$evolutionQrCode = null;
$evolutionStateUpdatedAt = '';

try {
    $database = new Database();
    $db = $database->getConnection();
    if (!$db instanceof PDO) {
        throw new RuntimeException('Não foi possível conectar ao banco de dados do caixa.');
    }
    $evolutionConfig = carregarConfiguracaoEvolution($db);
    $evolutionBaseUrl = $evolutionConfig['base_url'];
    $evolutionInstance = $evolutionConfig['instance'];
    $evolutionEnabled = $evolutionConfig['enabled'];
    $evolutionApiKeyConfigured = $evolutionConfig['api_key'] !== '';
    $evolutionWebhookBaseUrl = $evolutionConfig['webhook_base_url'];
    $evolutionConnectionState = $evolutionConfig['connection_state'];
    $evolutionQrCode = normalizarQrPngEvolution($evolutionConfig['qr_code']);
    $evolutionStateUpdatedAt = $evolutionConfig['state_updated_at'];

    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?
           AND COLUMN_NAME = ?'
    );
    $stmt->execute(['produtos', 'disponivel_delivery']);
    $schemaReady = (int) $stmt->fetchColumn() > 0;
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?'
    );
    $stmt->execute(['delivery_areas']);
    $schemaReady = $schemaReady && (int) $stmt->fetchColumn() > 0;
    $stmt->execute(['produto_delivery_adicionais']);
    $checkoutSchemaReady = (int) $stmt->fetchColumn() > 0;
    if ($checkoutSchemaReady) {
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
        $deliveryOperationsSchemaReady = (int) $stmt->fetchColumn() === 12;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $csrfToken = $_POST['csrf_token'] ?? '';
        if (!is_string($csrfToken) || !hash_equals($_SESSION['csrf_admin_user'], $csrfToken)) {
            throw new RuntimeException('A sessão expirou. Atualize a página e tente novamente.');
        }
        if (!$schemaReady) {
            throw new RuntimeException('Execute migracao_ecommerce_delivery.sql antes de configurar o delivery.');
        }

        $action = $_POST['action'] ?? '';
        if (in_array($action, ['create_delivery_addon', 'save_delivery_addon'], true)
            && !$checkoutSchemaReady) {
            throw new RuntimeException('Execute migracao_ecommerce_checkout.sql para configurar adicionais do delivery.');
        }

        if ($action === 'save_whatsapp_number') {
            $numberInput = $_POST['whatsapp_number'] ?? null;
            if (!is_string($numberInput)) {
                throw new RuntimeException('Informe um número de WhatsApp válido.');
            }
            $number = preg_replace('/\D+/', '', $numberInput);
            if ($number === null || ($number !== '' && !preg_match('/^55\d{10,11}$/', $number))) {
                throw new RuntimeException('Informe um número brasileiro com código do país (+55), DDD e telefone, por exemplo: +55 64 99999-9999.');
            }

            $stmt = $db->prepare(
                'INSERT INTO configuracoes_sistema (chave, valor, descricao)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE valor = VALUES(valor), updated_at = NOW()'
            );
            $stmt->execute([
                'delivery_whatsapp_number',
                $number,
                'Número internacional que recebe os pedidos de delivery pelo WhatsApp'
            ]);
            $_SESSION['ecommerce_sucesso'] = 'Número do WhatsApp salvo.';
            header('Location: ' . PathConfig::modules('admin/ecommerce.php'));
            exit;
        }

        if ($action === 'save_evolution_config') {
            $baseUrlInput = $_POST['evolution_base_url'] ?? null;
            $instanceInput = $_POST['evolution_instance'] ?? null;
            $apiKeyInput = $_POST['evolution_api_key'] ?? '';
            if (!is_string($baseUrlInput)
                || !is_string($instanceInput)
                || !is_string($apiKeyInput)) {
                throw new RuntimeException('Informe URL, instância e chave válidas para a Evolution API.');
            }

            $baseUrl = validarUrlBaseEvolution($baseUrlInput);
            $instance = trim($instanceInput);
            $apiKeyInput = trim($apiKeyInput);
            if (!preg_match('/^[A-Za-z0-9._-]{1,100}$/', $instance)) {
                throw new RuntimeException('O nome da instância deve conter apenas letras, números, ponto, hífen ou sublinhado.');
            }
            if (strlen($baseUrl) > 500 || preg_match('/[\r\n]/', $apiKeyInput)) {
                throw new RuntimeException('A URL ou a chave da Evolution API contém caracteres ou tamanho inválidos.');
            }
            if (strlen($apiKeyInput) > 2048) {
                throw new RuntimeException('A chave da Evolution API excede o tamanho permitido.');
            }
            $currentConfig = carregarConfiguracaoEvolution($db);
            $apiKey = $apiKeyInput !== '' ? $apiKeyInput : $currentConfig['api_key'];
            $enabled = isset($_POST['evolution_enabled']) ? '1' : '0';
            if ($enabled === '1' && $apiKey === '') {
                throw new RuntimeException('Informe a chave da Evolution API antes de ativar as notificações.');
            }

            $db->beginTransaction();
            $stmt = $db->prepare(
                'INSERT INTO configuracoes_sistema (chave, valor, descricao)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE valor = VALUES(valor), updated_at = NOW()'
            );
            $stmt->execute(['delivery_evolution_base_url', $baseUrl, 'URL HTTPS da Evolution API']);
            $stmt->execute(['delivery_evolution_instance', $instance, 'Instância usada para notificações de delivery']);
            if ($apiKeyInput !== '') {
                $stmt->execute(['delivery_evolution_api_key', $apiKeyInput, 'Chave de acesso da Evolution API']);
            }
            $stmt->execute([
                'delivery_evolution_enabled',
                $enabled,
                'Habilita notificações de status de pedidos pelo WhatsApp'
            ]);
            $db->commit();
            $_SESSION['ecommerce_sucesso'] = $enabled === '1'
                ? 'Notificações da Evolution API ativadas.'
                : 'Configurações da Evolution API salvas; notificações desativadas.';
            header('Location: ' . PathConfig::modules('admin/ecommerce.php'));
            exit;
        }

        if ($action === 'send_evolution_test') {
            $testNumber = $_POST['evolution_test_number'] ?? null;
            if (!is_string($testNumber)) {
                throw new RuntimeException('Informe um número de WhatsApp para o teste.');
            }
            normalizarNumeroEvolution($testNumber);
            enviarTextoEvolution(
                $db,
                $testNumber,
                'Teste de integração: as notificações de pedidos do restaurante estão conectadas.',
                true
            );
            $_SESSION['ecommerce_sucesso'] = 'Mensagem de teste enviada pelo WhatsApp.';
            header('Location: ' . PathConfig::modules('admin/ecommerce.php'));
            exit;
        }

        if ($action === 'check_evolution_state') {
            $connection = consultarEstadoEvolution($db);
            gravarConfiguracaoEvolution(
                $db,
                'delivery_evolution_connection_state',
                $connection['state'],
                'Último estado de conexão consultado na Evolution API'
            );
            gravarConfiguracaoEvolution(
                $db,
                'delivery_evolution_state_updated_at',
                date('Y-m-d H:i:s'),
                'Horário da última consulta de conexão da Evolution API'
            );
            if ($connection['state'] === 'open' || $connection['state'] === 'close' || $connection['state'] === 'closed') {
                gravarConfiguracaoEvolution(
                    $db,
                    'delivery_evolution_qr_code',
                    '',
                    'QR temporário da instância Evolution'
                );
            }
            $_SESSION['ecommerce_sucesso'] = $connection['state'] === 'open'
                ? 'Instância Evolution conectada.'
                : 'Evolution API respondeu. Estado da instância: ' . $connection['state'] . '.';
            header('Location: ' . PathConfig::modules('admin/ecommerce.php'));
            exit;
        }

        if ($action === 'configure_evolution_webhook') {
            $callbackInput = $_POST['evolution_webhook_base_url'] ?? null;
            if (!is_string($callbackInput)) {
                throw new RuntimeException('Informe o endereço base do callback do Evolution.');
            }
            $callbackBase = validarBaseCallbackEvolution($callbackInput);
            $currentConfig = carregarConfiguracaoEvolution($db);
            $webhookToken = $currentConfig['webhook_token'] !== ''
                ? $currentConfig['webhook_token']
                : bin2hex(random_bytes(32));
            $apiUrl = PathConfig::api('evolution_webhook.php');
            $apiPath = parse_url($apiUrl, PHP_URL_PATH);
            if (!is_string($apiPath) || $apiPath === '') {
                throw new RuntimeException('Não foi possível determinar o caminho do callback.');
            }

            $db->beginTransaction();
            gravarConfiguracaoEvolution(
                $db,
                'delivery_evolution_webhook_base_url',
                $callbackBase,
                'Origem acessível pelo contêiner Evolution para callbacks'
            );
            gravarConfiguracaoEvolution(
                $db,
                'delivery_evolution_webhook_token',
                $webhookToken,
                'Token de autenticação dos callbacks da Evolution API'
            );
            $db->commit();

            configurarWebhookConexaoEvolution($db, $callbackBase, $apiPath, $webhookToken);
            $_SESSION['ecommerce_sucesso'] = 'Webhook de conexão e QR configurado na instância Evolution.';
            header('Location: ' . PathConfig::modules('admin/ecommerce.php'));
            exit;
        }

        if ($action === 'save_delivery_hours') {
            $start = $_POST['delivery_start'] ?? null;
            $end = $_POST['delivery_end'] ?? null;
            $timePattern = '/^(?:[01]\d|2[0-3]):[0-5]\d$/';
            if (!is_string($start) || !is_string($end)
                || !preg_match($timePattern, $start)
                || !preg_match($timePattern, $end)
                || $start === $end) {
                throw new RuntimeException('Informe horários válidos e diferentes para início e fim do delivery.');
            }

            $db->beginTransaction();
            $stmt = $db->prepare(
                'INSERT INTO configuracoes_sistema (chave, valor, descricao)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE valor = VALUES(valor), updated_at = NOW()'
            );
            $stmt->execute(['delivery_horario_inicio', $start, 'Horário inicial de funcionamento do delivery']);
            $stmt->execute(['delivery_horario_fim', $end, 'Horário final de funcionamento do delivery']);
            $db->commit();
            $_SESSION['ecommerce_sucesso'] = 'Horário de delivery salvo.';
            header('Location: ' . PathConfig::modules('admin/ecommerce.php'));
            exit;
        }

        if ($action === 'save_delivery_checkout') {
            if (!$checkoutSchemaReady || !$deliveryOperationsSchemaReady) {
                throw new RuntimeException('Execute as migrações do delivery e da integração operacional antes de liberar a loja.');
            }
            $enabled = isset($_POST['delivery_checkout_enabled']) ? '1' : '0';
            if ($enabled === '1') {
                $stmt = $db->prepare(
                    "SELECT valor FROM configuracoes_sistema WHERE chave = 'delivery_whatsapp_number'"
                );
                $stmt->execute();
                $number = (string) $stmt->fetchColumn();
                if (!preg_match('/^55\d{10,11}$/', $number)) {
                    throw new RuntimeException('Configure primeiro o WhatsApp do restaurante.');
                }
                $activeAreas = (int) $db->query(
                    'SELECT COUNT(*) FROM delivery_areas WHERE ativo = 1'
                )->fetchColumn();
                $activeProducts = (int) $db->query(
                    'SELECT COUNT(*) FROM produtos WHERE ativo = 1 AND disponivel_delivery = 1'
                )->fetchColumn();
                if ($activeAreas < 1 || $activeProducts < 1) {
                    throw new RuntimeException('Cadastre ao menos um bairro ativo e habilite produtos para delivery antes de liberar a loja.');
                }
            }
            $stmt = $db->prepare(
                'INSERT INTO configuracoes_sistema (chave, valor, descricao)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE valor = VALUES(valor), updated_at = NOW()'
            );
            $stmt->execute([
                'delivery_checkout_enabled',
                $enabled,
                'Habilita a gravação de pedidos de delivery após integração operacional com o caixa'
            ]);
            $_SESSION['ecommerce_sucesso'] = $enabled === '1'
                ? 'Recebimento de pedidos online ativado.'
                : 'Recebimento de pedidos online desativado.';
            header('Location: ' . PathConfig::modules('admin/ecommerce.php'));
            exit;
        }

        if ($action === 'create_delivery_area' || $action === 'save_delivery_area') {
            $areaId = null;
            if ($action === 'save_delivery_area') {
                $areaId = filter_var($_POST['area_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$areaId || $areaId < 1) {
                    throw new RuntimeException('Bairro inválido.');
                }
            }
            $areaName = $_POST['bairro'] ?? null;
            $feeInput = $_POST['taxa_entrega'] ?? null;
            if (!is_string($areaName) || !is_string($feeInput)) {
                throw new RuntimeException('Informe um bairro e uma taxa de entrega válidos.');
            }
            $areaName = trim($areaName);
            $areaNameLength = preg_match_all('/./us', $areaName);
            if ($areaName === '' || $areaNameLength === false || $areaNameLength > 120
                || !preg_match('/^\d{1,8}(?:[,.]\d{1,2})?$/', trim($feeInput))) {
                throw new RuntimeException('Informe um bairro com até 120 caracteres e uma taxa não negativa com até duas casas decimais.');
            }
            $fee = (float) str_replace(',', '.', trim($feeInput));
            $active = isset($_POST['ativo']) ? 1 : 0;

            if ($action === 'create_delivery_area') {
                $stmt = $db->prepare('INSERT INTO delivery_areas (bairro, taxa_entrega) VALUES (?, ?)');
                $stmt->execute([$areaName, $fee]);
            } else {
                $stmt = $db->prepare(
                    'UPDATE delivery_areas SET bairro = ?, taxa_entrega = ?, ativo = ? WHERE id = ?'
                );
                $stmt->execute([$areaName, $fee, $active, $areaId]);
                if ($stmt->rowCount() === 0) {
                    $stmt = $db->prepare('SELECT id FROM delivery_areas WHERE id = ?');
                    $stmt->execute([$areaId]);
                    if (!$stmt->fetchColumn()) {
                        throw new RuntimeException('O bairro selecionado não foi encontrado.');
                    }
                }
            }
            $_SESSION['ecommerce_sucesso'] = 'Área de entrega salva.';
            header('Location: ' . PathConfig::modules('admin/ecommerce.php'));
            exit;
        }

        if ($action === 'create_delivery_addon' || $action === 'save_delivery_addon') {
            $addonId = null;
            if ($action === 'save_delivery_addon') {
                $addonId = filter_var($_POST['addon_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$addonId || $addonId < 1) {
                    throw new RuntimeException('Adicional inválido.');
                }
            }
            $productId = filter_var($_POST['produto_id'] ?? null, FILTER_VALIDATE_INT);
            $addonName = $_POST['nome'] ?? null;
            $priceInput = $_POST['preco'] ?? null;
            if (!$productId || $productId < 1 || !is_string($addonName) || !is_string($priceInput)) {
                throw new RuntimeException('Informe o produto, o nome e o preço do adicional.');
            }
            $addonName = trim($addonName);
            $addonNameLength = preg_match_all('/./us', $addonName);
            $priceInput = trim($priceInput);
            if ($addonName === '' || $addonNameLength === false || $addonNameLength > 100
                || !preg_match('/^\d{1,8}(?:[,.]\d{1,2})?$/', $priceInput)) {
                throw new RuntimeException('Informe um nome de até 100 caracteres e um preço não negativo com até duas casas decimais.');
            }
            $stmt = $db->prepare(
                'SELECT id FROM produtos
                 WHERE id = ? AND ativo = 1 AND disponivel_delivery = 1'
            );
            $stmt->execute([$productId]);
            if (!$stmt->fetchColumn()) {
                throw new RuntimeException('Selecione um produto ativo e habilitado para delivery.');
            }
            $price = (float) str_replace(',', '.', $priceInput);
            $active = isset($_POST['ativo']) ? 1 : 0;

            if ($action === 'create_delivery_addon') {
                $stmt = $db->prepare(
                    'INSERT INTO produto_delivery_adicionais (produto_id, nome, preco)
                     VALUES (?, ?, ?)'
                );
                $stmt->execute([$productId, $addonName, $price]);
            } else {
                $stmt = $db->prepare(
                    'UPDATE produto_delivery_adicionais
                     SET produto_id = ?, nome = ?, preco = ?, ativo = ?
                     WHERE id = ?'
                );
                $stmt->execute([$productId, $addonName, $price, $active, $addonId]);
                if ($stmt->rowCount() === 0) {
                    $stmt = $db->prepare('SELECT id FROM produto_delivery_adicionais WHERE id = ?');
                    $stmt->execute([$addonId]);
                    if (!$stmt->fetchColumn()) {
                        throw new RuntimeException('O adicional selecionado não foi encontrado.');
                    }
                }
            }
            $_SESSION['ecommerce_sucesso'] = 'Adicional salvo.';
            header('Location: ' . PathConfig::modules('admin/ecommerce.php'));
            exit;
        }

        if ($action === 'save_delivery_products') {
            $submittedIds = $_POST['delivery_products'] ?? [];
            if (!is_array($submittedIds)) {
                throw new RuntimeException('A seleção de produtos para delivery é inválida.');
            }

            $stmt = $db->query('SELECT id FROM produtos WHERE ativo = 1');
            $activeIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $allowedIds = array_fill_keys($activeIds, true);
            $enabledIds = [];
            foreach ($submittedIds as $rawId) {
                $productId = filter_var($rawId, FILTER_VALIDATE_INT);
                if (!$productId || !isset($allowedIds[(int) $productId])) {
                    throw new RuntimeException('A lista de produtos foi alterada. Atualize a página e tente novamente.');
                }
                $enabledIds[(int) $productId] = (int) $productId;
            }

            $db->beginTransaction();
            $db->exec('UPDATE produtos SET disponivel_delivery = 0');
            $update = $db->prepare('UPDATE produtos SET disponivel_delivery = 1 WHERE id = ? AND ativo = 1');
            foreach ($enabledIds as $productId) {
                $update->execute([$productId]);
            }
            $db->commit();
            $_SESSION['ecommerce_sucesso'] = 'Disponibilidade dos produtos para delivery salva.';
            header('Location: ' . PathConfig::modules('admin/ecommerce.php'));
            exit;
        }

        throw new RuntimeException('Ação inválida.');
    }

    if ($schemaReady) {
        $stmt = $db->prepare(
            "SELECT valor FROM configuracoes_sistema WHERE chave = 'delivery_whatsapp_number'"
        );
        $stmt->execute();
        $storedNumber = $stmt->fetchColumn();
        $whatsAppNumber = is_string($storedNumber) ? $storedNumber : '';

        $stmt = $db->query(
            "SELECT chave, valor FROM configuracoes_sistema
             WHERE chave IN ('delivery_horario_inicio', 'delivery_horario_fim')"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $key => $value) {
            if ($key === 'delivery_horario_inicio' && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value)) {
                $deliveryStart = $value;
            }
            if ($key === 'delivery_horario_fim' && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value)) {
                $deliveryEnd = $value;
            }
        }
        $stmt = $db->prepare(
            "SELECT valor FROM configuracoes_sistema WHERE chave = 'delivery_checkout_enabled'"
        );
        $stmt->execute();
        $deliveryCheckoutEnabled = $stmt->fetchColumn() === '1';

        $deliveryAreas = $db->query(
            'SELECT id, bairro, taxa_entrega, ativo FROM delivery_areas ORDER BY bairro'
        )->fetchAll(PDO::FETCH_ASSOC);
        $products = $db->query(
            'SELECT id, nome, preco, ativo, disponivel_delivery
             FROM produtos
             WHERE ativo = 1
             ORDER BY nome'
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($checkoutSchemaReady) {
            $deliveryAddons = $db->query(
                'SELECT a.id, a.produto_id, a.nome, a.preco, a.ativo, p.nome AS produto_nome
                 FROM produto_delivery_adicionais a
                 INNER JOIN produtos p ON p.id = a.produto_id
                 ORDER BY p.nome, a.nome'
            )->fetchAll(PDO::FETCH_ASSOC);
        }
    }
} catch (RuntimeException $e) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $erro = $e->getMessage();
} catch (PDOException $e) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Erro ao carregar ou salvar configurações de delivery: ' . $e->getMessage());
    $erro = 'Não foi possível carregar ou salvar as configurações de delivery.';
}

$tituloPagina = 'Delivery online | Administração';
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="container py-4">
    <header class="admin-view-heading">
        <div>
            <a class="admin-back-link" href="<?= htmlspecialchars(PathConfig::modules('admin/'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="bi bi-arrow-left" aria-hidden="true"></i> Administração
            </a>
            <p class="dashboard-eyebrow">CONFIGURAÇÕES</p>
            <h1>Delivery online</h1>
            <p>Configure o contato do restaurante e escolha quais produtos poderão aparecer na loja de delivery.</p>
        </div>
    </header>

    <?php if ($erro !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= htmlspecialchars($erro, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($sucesso !== ''): ?>
        <div class="alert alert-success" role="status"><?= htmlspecialchars($sucesso, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if (!$schemaReady): ?>
        <div class="alert alert-warning" role="alert">
            Para iniciar a configuração, faça backup do banco e execute
            <code>migracao_ecommerce_delivery.sql</code>.
        </div>
    <?php else: ?>
        <section class="card mb-4">
            <div class="card-body">
                <h2 class="h5 card-title"><i class="bi bi-whatsapp" aria-hidden="true"></i> WhatsApp que recebe os pedidos</h2>
                <p class="text-muted">Informe um número brasileiro com código do país (+55). Ele será usado pelo link do WhatsApp na etapa de finalização.</p>
                <form method="POST" class="row g-3">
                    <input type="hidden" name="action" value="save_whatsapp_number">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="col-md-8">
                        <label class="form-label" for="whatsappNumber">Número do WhatsApp</label>
                        <input class="form-control" id="whatsappNumber" name="whatsapp_number" type="tel"
                               inputmode="tel" autocomplete="tel" maxlength="24"
                               placeholder="+55 64 99999-9999"
                               value="<?= htmlspecialchars($whatsAppNumber, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <button class="btn btn-primary w-100" type="submit">
                            <i class="bi bi-check2-circle" aria-hidden="true"></i> Salvar número
                        </button>
                    </div>
                </form>
            </div>
        </section>

        <section class="card mb-4">
            <div class="card-body">
                <h2 class="h5 card-title"><i class="bi bi-clock" aria-hidden="true"></i> Horário do delivery</h2>
                <form method="POST" class="row g-3">
                    <input type="hidden" name="action" value="save_delivery_hours">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="col-md-4">
                        <label class="form-label" for="deliveryStart">Abre</label>
                        <input class="form-control" id="deliveryStart" name="delivery_start" type="time" required
                               value="<?= htmlspecialchars($deliveryStart, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="deliveryEnd">Fecha</label>
                        <input class="form-control" id="deliveryEnd" name="delivery_end" type="time" required
                               value="<?= htmlspecialchars($deliveryEnd, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <button class="btn btn-primary w-100" type="submit">
                            <i class="bi bi-check2-circle" aria-hidden="true"></i> Salvar horário
                        </button>
                    </div>
                </form>
            </div>
        </section>

        <section class="card mb-4">
            <div class="card-body">
                <h2 class="h5 card-title"><i class="bi bi-chat-dots" aria-hidden="true"></i> Atualizações pelo WhatsApp</h2>
                <p class="text-muted">A Evolution API pode avisar o cliente quando o pedido for confirmado, ficar pronto, sair para entrega ou for recusado/entregue. A chave não será exibida novamente depois de salva.</p>
                <form method="POST" class="row g-3">
                    <input type="hidden" name="action" value="save_evolution_config">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="col-md-7">
                        <label class="form-label" for="evolutionBaseUrl">URL base da Evolution API</label>
                        <input class="form-control" id="evolutionBaseUrl" name="evolution_base_url" type="url"
                               placeholder="https://evolution.exemplo.com ou http://localhost:8080" maxlength="500" required
                               value="<?= htmlspecialchars($evolutionBaseUrl, ENT_QUOTES, 'UTF-8') ?>">
                        <div class="form-text">HTTP é aceito somente para localhost e host.docker.internal no ambiente local.</div>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label" for="evolutionInstance">Nome da instância</label>
                        <input class="form-control" id="evolutionInstance" name="evolution_instance" type="text"
                               maxlength="100" required
                               value="<?= htmlspecialchars($evolutionInstance, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="col-md-8">
                        <label class="form-label" for="evolutionApiKey">Chave da API</label>
                        <input class="form-control" id="evolutionApiKey" name="evolution_api_key" type="password"
                               autocomplete="new-password" maxlength="2048"
                               placeholder="<?= $evolutionApiKeyConfigured ? 'Chave já configurada; deixe vazio para manter' : 'Informe a chave da Evolution API' ?>">
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" id="evolutionEnabled" name="evolution_enabled"
                                   type="checkbox" value="1" <?= $evolutionEnabled ? 'checked' : '' ?>>
                            <label class="form-check-label" for="evolutionEnabled">
                                <?= $evolutionEnabled ? 'Notificações ativadas' : 'Notificações desativadas' ?>
                            </label>
                        </div>
                    </div>
                    <div class="col-12">
                        <button class="btn btn-primary" type="submit">Salvar configuração</button>
                    </div>
                </form>
                <hr>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="action" value="send_evolution_test">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="col-md-8">
                        <label class="form-label" for="evolutionTestNumber">Número para receber a mensagem de teste</label>
                        <input class="form-control" id="evolutionTestNumber" name="evolution_test_number" type="tel"
                               inputmode="tel" autocomplete="tel" maxlength="24"
                               placeholder="+55 64 99999-9999" required>
                    </div>
                    <div class="col-md-4">
                        <button class="btn btn-outline-primary w-100" type="submit">
                            <i class="bi bi-send" aria-hidden="true"></i> Enviar teste
                        </button>
                    </div>
                </form>
                <form method="POST" class="mt-3">
                    <input type="hidden" name="action" value="check_evolution_state">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                    <button class="btn btn-outline-secondary" type="submit">
                        <i class="bi bi-activity" aria-hidden="true"></i> Verificar conexão da instância
                    </button>
                </form>
                <?php if ($evolutionConnectionState !== ''): ?>
                    <p class="mt-3 mb-1">
                        Estado reportado: <strong><?= htmlspecialchars($evolutionConnectionState, ENT_QUOTES, 'UTF-8') ?></strong>
                        <?php if ($evolutionStateUpdatedAt !== ''): ?>
                            <span class="text-muted">· <?= htmlspecialchars($evolutionStateUpdatedAt, ENT_QUOTES, 'UTF-8') ?></span>
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
                <?php if (is_string($evolutionQrCode) && $evolutionQrCode !== ''): ?>
                    <div class="mt-3">
                        <p class="mb-2">QR temporário recebido pelo webhook:</p>
                        <img src="data:image/png;base64,<?= htmlspecialchars($evolutionQrCode, ENT_QUOTES, 'UTF-8') ?>"
                             alt="QR temporário para parear o WhatsApp"
                             class="img-thumbnail" width="240" height="240">
                    </div>
                <?php endif; ?>
                <hr>
                <p class="text-muted">Para receber atualizações da instância, o Evolution precisa alcançar o servidor PHP pela rede Docker.</p>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="action" value="configure_evolution_webhook">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="col-md-8">
                        <label class="form-label" for="evolutionWebhookBaseUrl">Origem do sistema acessível pelo contêiner Evolution</label>
                        <input class="form-control" id="evolutionWebhookBaseUrl" name="evolution_webhook_base_url"
                               type="url" maxlength="500" required
                               placeholder="http://172.18.128.1:8000"
                               value="<?= htmlspecialchars($evolutionWebhookBaseUrl, ENT_QUOTES, 'UTF-8') ?>">
                        <div class="form-text">Informe somente esquema, host e porta; o caminho da API é montado pelo sistema.</div>
                    </div>
                    <div class="col-md-4">
                        <button class="btn btn-outline-primary w-100" type="submit">
                            <i class="bi bi-arrow-repeat" aria-hidden="true"></i> Configurar webhook
                        </button>
                    </div>
                </form>
                <?php if ($evolutionBaseUrl !== ''): ?>
                    <a class="btn btn-link px-0 mt-2" href="<?= htmlspecialchars(rtrim($evolutionBaseUrl, '/') . '/manager', ENT_QUOTES, 'UTF-8') ?>"
                       target="_blank" rel="noopener noreferrer">Abrir Evolution Manager para parear/ler o QR</a>
                <?php endif; ?>
            </div>
        </section>

        <section class="card mb-4">
            <div class="card-body">
                <h2 class="h5 card-title"><i class="bi bi-toggle-on" aria-hidden="true"></i> Recebimento de pedidos online</h2>
                <?php if (!$checkoutSchemaReady || !$deliveryOperationsSchemaReady): ?>
                    <p class="alert alert-warning mb-0">Execute as migrações do checkout e da integração operacional antes de ativar o recebimento.</p>
                <?php else: ?>
                    <p class="text-muted">Pedidos confirmados nesta tela criam uma comanda aberta, reservam o estoque e ficam disponíveis no fluxo de produção do caixa.</p>
                    <form method="POST" class="d-flex flex-wrap align-items-center gap-3">
                        <input type="hidden" name="action" value="save_delivery_checkout">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                        <div class="form-check form-switch">
                            <input class="form-check-input" id="deliveryCheckoutEnabled" type="checkbox"
                                   name="delivery_checkout_enabled" value="1"
                                   <?= $deliveryCheckoutEnabled ? 'checked' : '' ?>>
                            <label class="form-check-label" for="deliveryCheckoutEnabled">
                                <?= $deliveryCheckoutEnabled ? 'Loja recebendo pedidos' : 'Loja pausada' ?>
                            </label>
                        </div>
                        <button class="btn btn-primary" type="submit">Salvar estado da loja</button>
                    </form>
                <?php endif; ?>
            </div>
        </section>

        <section class="card mb-4">
            <div class="card-body">
                <h2 class="h5 card-title"><i class="bi bi-geo-alt" aria-hidden="true"></i> Bairros e taxas de entrega</h2>
                <form method="POST" class="row g-3 mb-4">
                    <input type="hidden" name="action" value="create_delivery_area">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="col-md-6">
                        <label class="form-label" for="newDeliveryArea">Bairro</label>
                        <input class="form-control" id="newDeliveryArea" name="bairro" maxlength="120" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="newDeliveryFee">Taxa (R$)</label>
                        <input class="form-control" id="newDeliveryFee" name="taxa_entrega" inputmode="decimal"
                               placeholder="0,00" required>
                    </div>
                    <div class="col-md-3 d-flex align-items-end">
                        <button class="btn btn-primary w-100" type="submit">
                            <i class="bi bi-plus-lg" aria-hidden="true"></i> Adicionar bairro
                        </button>
                    </div>
                </form>
                <?php if (!$deliveryAreas): ?>
                    <p class="alert alert-info mb-0">Cadastre os bairros atendidos e suas taxas.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table align-middle">
                            <thead><tr><th>Bairro</th><th>Taxa (R$)</th><th>Ativo</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($deliveryAreas as $area): ?>
                                    <tr>
                                        <td colspan="4">
                                            <form method="POST" class="row g-2 align-items-center">
                                                <input type="hidden" name="action" value="save_delivery_area">
                                                <input type="hidden" name="area_id" value="<?= (int) $area['id'] ?>">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                                                <div class="col-md-5">
                                                    <label class="visually-hidden" for="deliveryArea<?= (int) $area['id'] ?>">Bairro</label>
                                                    <input class="form-control" id="deliveryArea<?= (int) $area['id'] ?>"
                                                           name="bairro" maxlength="120" required
                                                           value="<?= htmlspecialchars($area['bairro'], ENT_QUOTES, 'UTF-8') ?>">
                                                </div>
                                                <div class="col-md-3">
                                                    <label class="visually-hidden" for="deliveryFee<?= (int) $area['id'] ?>">Taxa</label>
                                                    <input class="form-control" id="deliveryFee<?= (int) $area['id'] ?>"
                                                           name="taxa_entrega" inputmode="decimal" required
                                                           value="<?= number_format((float) $area['taxa_entrega'], 2, ',', '') ?>">
                                                </div>
                                                <div class="col-md-2">
                                                    <div class="form-check">
                                                        <input class="form-check-input" id="deliveryAreaActive<?= (int) $area['id'] ?>"
                                                               type="checkbox" name="ativo" value="1"
                                                               <?= (int) $area['ativo'] === 1 ? 'checked' : '' ?>>
                                                        <label class="form-check-label" for="deliveryAreaActive<?= (int) $area['id'] ?>">Ativo</label>
                                                    </div>
                                                </div>
                                                <div class="col-md-2">
                                                    <button class="btn btn-outline-primary w-100" type="submit">Salvar</button>
                                                </div>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <section class="card">
            <div class="card-body">
                <h2 class="h5 card-title"><i class="bi bi-bag-check" aria-hidden="true"></i> Produtos disponíveis para delivery</h2>
                <p class="text-muted">A seleção é independente da disponibilidade no salão. Produtos não marcados continuam aparecendo no cardápio de mesa normalmente.</p>
                <?php if (!$products): ?>
                    <p class="alert alert-info mb-0">Cadastre e ative produtos no estoque para configurá-los para delivery.</p>
                <?php else: ?>
                    <form method="POST">
                        <input type="hidden" name="action" value="save_delivery_products">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                        <div class="table-responsive">
                            <table class="table align-middle">
                                <thead>
                                    <tr><th>Produto</th><th>Preço atual</th><th>Disponível para delivery</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($products as $product): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($product['nome'], ENT_QUOTES, 'UTF-8') ?></td>
                                            <td>R$ <?= number_format((float) $product['preco'], 2, ',', '.') ?></td>
                                            <td>
                                                <div class="form-check">
                                                    <input class="form-check-input" id="deliveryProduct<?= (int) $product['id'] ?>"
                                                           type="checkbox" name="delivery_products[]"
                                                           value="<?= (int) $product['id'] ?>"
                                                           <?= (int) $product['disponivel_delivery'] === 1 ? 'checked' : '' ?>>
                                                    <label class="form-check-label" for="deliveryProduct<?= (int) $product['id'] ?>">
                                                        Incluir na loja
                                                    </label>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <button class="btn btn-primary" type="submit">
                            <i class="bi bi-check2-circle" aria-hidden="true"></i> Salvar disponibilidade
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </section>

        <section class="card mt-4">
            <div class="card-body">
                <h2 class="h5 card-title"><i class="bi bi-plus-circle" aria-hidden="true"></i> Adicionais pagos</h2>
                <?php if (!$checkoutSchemaReady): ?>
                    <p class="alert alert-info mb-0">Execute <code>migracao_ecommerce_checkout.sql</code> para cadastrar adicionais com preço próprio.</p>
                <?php else: ?>
                    <?php
                    $deliveryProducts = array_values(array_filter(
                        $products,
                        static function (array $product): bool {
                            return (int) $product['disponivel_delivery'] === 1;
                        }
                    ));
                    ?>
                    <?php if (!$deliveryProducts): ?>
                        <p class="alert alert-info mb-0">Habilite produtos para delivery antes de cadastrar adicionais.</p>
                    <?php else: ?>
                        <form method="POST" class="row g-3 mb-4">
                            <input type="hidden" name="action" value="create_delivery_addon">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                            <div class="col-md-5">
                                <label class="form-label" for="addonProduct">Produto</label>
                                <select class="form-select" id="addonProduct" name="produto_id" required>
                                    <?php foreach ($deliveryProducts as $product): ?>
                                        <option value="<?= (int) $product['id'] ?>"><?= htmlspecialchars($product['nome'], ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="addonName">Adicional</label>
                                <input class="form-control" id="addonName" name="nome" maxlength="100" required>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="addonPrice">Preço (R$)</label>
                                <input class="form-control" id="addonPrice" name="preco" inputmode="decimal" placeholder="0,00" required>
                            </div>
                            <div class="col-md-1 d-flex align-items-end">
                                <button class="btn btn-primary w-100" type="submit" aria-label="Adicionar adicional">
                                    <i class="bi bi-plus-lg" aria-hidden="true"></i>
                                </button>
                            </div>
                        </form>
                    <?php endif; ?>

                    <?php if ($deliveryAddons): ?>
                        <div class="table-responsive">
                            <table class="table align-middle">
                                <thead><tr><th>Produto</th><th>Adicional</th><th>Preço (R$)</th><th>Ativo</th><th></th></tr></thead>
                                <tbody>
                                    <?php foreach ($deliveryAddons as $addon): ?>
                                        <tr>
                                            <td colspan="5">
                                                <form method="POST" class="row g-2 align-items-center">
                                                    <input type="hidden" name="action" value="save_delivery_addon">
                                                    <input type="hidden" name="addon_id" value="<?= (int) $addon['id'] ?>">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                                                    <div class="col-md-4">
                                                        <label class="visually-hidden" for="addonProduct<?= (int) $addon['id'] ?>">Produto</label>
                                                        <select class="form-select" id="addonProduct<?= (int) $addon['id'] ?>" name="produto_id" required>
                                                            <?php foreach ($deliveryProducts as $product): ?>
                                                                <option value="<?= (int) $product['id'] ?>" <?= (int) $product['id'] === (int) $addon['produto_id'] ? 'selected' : '' ?>>
                                                                    <?= htmlspecialchars($product['nome'], ENT_QUOTES, 'UTF-8') ?>
                                                                </option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-4">
                                                        <label class="visually-hidden" for="addonName<?= (int) $addon['id'] ?>">Adicional</label>
                                                        <input class="form-control" id="addonName<?= (int) $addon['id'] ?>" name="nome"
                                                               maxlength="100" required value="<?= htmlspecialchars($addon['nome'], ENT_QUOTES, 'UTF-8') ?>">
                                                    </div>
                                                    <div class="col-md-2">
                                                        <label class="visually-hidden" for="addonPrice<?= (int) $addon['id'] ?>">Preço</label>
                                                        <input class="form-control" id="addonPrice<?= (int) $addon['id'] ?>" name="preco"
                                                               inputmode="decimal" required
                                                               value="<?= number_format((float) $addon['preco'], 2, ',', '') ?>">
                                                    </div>
                                                    <div class="col-md-1">
                                                        <div class="form-check">
                                                            <input class="form-check-input" id="addonActive<?= (int) $addon['id'] ?>"
                                                                   type="checkbox" name="ativo" value="1"
                                                                   <?= (int) $addon['ativo'] === 1 ? 'checked' : '' ?>>
                                                            <label class="visually-hidden" for="addonActive<?= (int) $addon['id'] ?>">Adicional ativo</label>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-1">
                                                        <button class="btn btn-outline-primary w-100" type="submit" aria-label="Salvar adicional">
                                                            <i class="bi bi-check2" aria-hidden="true"></i>
                                                        </button>
                                                    </div>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <p class="text-muted">Ainda não há adicionais cadastrados.</p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
