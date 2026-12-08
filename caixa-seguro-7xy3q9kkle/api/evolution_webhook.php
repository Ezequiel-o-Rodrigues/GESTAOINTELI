<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/evolution-whatsapp.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function responderWebhookEvolution(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    responderWebhookEvolution(405, ['success' => false, 'message' => 'Método não permitido.']);
}

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 262144) {
    responderWebhookEvolution(413, ['success' => false, 'message' => 'Evento excede o limite permitido.']);
}

$providedToken = $_GET['token'] ?? null;
if (!is_string($providedToken) || $providedToken === '') {
    responderWebhookEvolution(403, ['success' => false, 'message' => 'Webhook não autorizado.']);
}

try {
    $database = new Database();
    $db = $database->getConnection();
    if (!$db instanceof PDO) {
        throw new RuntimeException('Não foi possível conectar ao banco de dados.');
    }

    $stmt = $db->prepare(
        "SELECT chave, valor FROM configuracoes_sistema
         WHERE chave IN ('delivery_evolution_webhook_token', 'delivery_evolution_instance')"
    );
    $stmt->execute();
    $settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $expectedToken = (string) ($settings['delivery_evolution_webhook_token'] ?? '');
    $instance = (string) ($settings['delivery_evolution_instance'] ?? '');
    if ($expectedToken === '' || !hash_equals($expectedToken, $providedToken)) {
        responderWebhookEvolution(403, ['success' => false, 'message' => 'Webhook não autorizado.']);
    }

    $rawPayload = file_get_contents('php://input', false, null, 0, 262145);
    if (!is_string($rawPayload) || strlen($rawPayload) > 262144) {
        responderWebhookEvolution(413, ['success' => false, 'message' => 'Evento excede o limite permitido.']);
    }
    $payload = json_decode($rawPayload, true);
    if (!is_array($payload) || !is_string($payload['event'] ?? null)) {
        responderWebhookEvolution(400, ['success' => false, 'message' => 'Evento inválido.']);
    }
    if (isset($payload['instance']) && is_string($payload['instance'])
        && $instance !== '' && !hash_equals($instance, $payload['instance'])) {
        responderWebhookEvolution(403, ['success' => false, 'message' => 'Instância não autorizada.']);
    }

    $event = strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $payload['event']));
    $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
    $updatedAt = date('Y-m-d H:i:s');

    if ($event === 'CONNECTIONUPDATE') {
        $state = $data['state'] ?? $data['connection'] ?? $data['status'] ?? null;
        if (is_string($state) && $state !== '') {
            $state = substr(strtolower(trim($state)), 0, 40);
            $db->beginTransaction();
            gravarConfiguracaoEvolution($db, 'delivery_evolution_connection_state', $state, 'Último estado de conexão recebido da Evolution API');
            gravarConfiguracaoEvolution($db, 'delivery_evolution_state_updated_at', $updatedAt, 'Horário do último evento de conexão da Evolution API');
            if ($state === 'open' || $state === 'close' || $state === 'closed') {
                gravarConfiguracaoEvolution($db, 'delivery_evolution_qr_code', '', 'QR temporário da instância Evolution');
            }
            $db->commit();
        }
    } elseif ($event === 'QRCODEUPDATED') {
        $qrData = $data['base64'] ?? $data['code'] ?? null;
        if (is_array($data['qrcode'] ?? null)) {
            $qrData = $data['qrcode']['base64'] ?? $data['qrcode']['code'] ?? $qrData;
        } elseif (is_string($data['qrcode'] ?? null)) {
            $qrData = $data['qrcode'];
        }
        $qrCode = is_string($qrData) ? normalizarQrPngEvolution($qrData) : null;
        $db->beginTransaction();
        gravarConfiguracaoEvolution($db, 'delivery_evolution_connection_state', 'qr_pending', 'Último estado de conexão recebido da Evolution API');
        gravarConfiguracaoEvolution($db, 'delivery_evolution_state_updated_at', $updatedAt, 'Horário do último evento de conexão da Evolution API');
        gravarConfiguracaoEvolution($db, 'delivery_evolution_qr_code', $qrCode ?? '', 'QR temporário da instância Evolution');
        $db->commit();
    }

    responderWebhookEvolution(200, ['success' => true]);
} catch (PDOException $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Falha de banco ao processar webhook Evolution: ' . $e->getMessage());
    responderWebhookEvolution(500, ['success' => false, 'message' => 'Não foi possível processar o evento.']);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Falha ao processar webhook Evolution: ' . $e->getMessage());
    responderWebhookEvolution(500, ['success' => false, 'message' => 'Não foi possível processar o evento.']);
}
