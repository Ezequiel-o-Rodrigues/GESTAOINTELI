<?php

function carregarConfiguracaoEvolution(PDO $db): array
{
    $keys = [
        'delivery_evolution_base_url',
        'delivery_evolution_instance',
        'delivery_evolution_api_key',
        'delivery_evolution_enabled',
        'delivery_evolution_webhook_base_url',
        'delivery_evolution_webhook_token',
        'delivery_evolution_connection_state',
        'delivery_evolution_qr_code',
        'delivery_evolution_state_updated_at'
    ];
    $placeholders = implode(', ', array_fill(0, count($keys), '?'));
    $stmt = $db->prepare(
        "SELECT chave, valor FROM configuracoes_sistema WHERE chave IN ($placeholders)"
    );
    $stmt->execute($keys);
    $stored = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    return [
        'base_url' => (string) ($stored['delivery_evolution_base_url'] ?? ''),
        'instance' => (string) ($stored['delivery_evolution_instance'] ?? ''),
        'api_key' => (string) ($stored['delivery_evolution_api_key'] ?? ''),
        'enabled' => ($stored['delivery_evolution_enabled'] ?? '0') === '1',
        'webhook_base_url' => (string) ($stored['delivery_evolution_webhook_base_url'] ?? ''),
        'webhook_token' => (string) ($stored['delivery_evolution_webhook_token'] ?? ''),
        'connection_state' => (string) ($stored['delivery_evolution_connection_state'] ?? ''),
        'qr_code' => (string) ($stored['delivery_evolution_qr_code'] ?? ''),
        'state_updated_at' => (string) ($stored['delivery_evolution_state_updated_at'] ?? '')
    ];
}

function gravarConfiguracaoEvolution(PDO $db, string $key, string $value, string $description): void
{
    $stmt = $db->prepare(
        'INSERT INTO configuracoes_sistema (chave, valor, descricao)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE valor = VALUES(valor), updated_at = NOW()'
    );
    $stmt->execute([$key, $value, $description]);
}

function validarUrlBaseEvolution(string $url): string
{
    $url = trim($url);
    $parts = parse_url($url);
    $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
    $host = is_array($parts) ? strtolower(trim((string) ($parts['host'] ?? ''), '[]')) : '';
    $localHosts = ['localhost', 'host.docker.internal', '127.0.0.1', '::1'];
    $isLocalHost = in_array($host, $localHosts, true) || substr($host, -10) === '.localhost';
    if ($url === '' || strlen($url) > 500
        || !filter_var($url, FILTER_VALIDATE_URL)
        || !is_array($parts)
        || !in_array($scheme, ['https', 'http'], true)
        || $host === ''
        || ($scheme === 'http' && !$isLocalHost)
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])) {
        throw new RuntimeException('Use uma URL HTTPS para serviços públicos ou HTTP somente para localhost/host.docker.internal, sem usuário, senha, query ou fragmento.');
    }

    if (!$isLocalHost
        && filter_var($host, FILTER_VALIDATE_IP)
        && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        throw new RuntimeException('A URL pública da Evolution API não pode apontar para um endereço IP privado ou reservado.');
    }

    return rtrim($url, '/');
}

function validarBaseCallbackEvolution(string $url): string
{
    $url = trim($url);
    $parts = parse_url($url);
    $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
    $host = is_array($parts) ? strtolower(trim((string) ($parts['host'] ?? ''), '[]')) : '';
    $localHosts = ['localhost', 'host.docker.internal', '127.0.0.1', '::1'];
    $isLocalHost = in_array($host, $localHosts, true) || substr($host, -10) === '.localhost';
    $isPrivateIp = $host !== ''
        && filter_var($host, FILTER_VALIDATE_IP)
        && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);

    if ($url === '' || strlen($url) > 500
        || !filter_var($url, FILTER_VALIDATE_URL)
        || !is_array($parts)
        || !in_array($scheme, ['https', 'http'], true)
        || $host === ''
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])
        || !in_array((string) ($parts['path'] ?? ''), ['', '/'], true)
        || ($scheme === 'http' && !$isLocalHost && !$isPrivateIp)) {
        throw new RuntimeException('Informe a origem HTTPS ou o endereço HTTP interno alcançável pelo Evolution, sem caminho ou credenciais.');
    }

    return rtrim($url, '/');
}

function construirUrlWebhookEvolution(string $callbackBase, string $apiPath, string $token): string
{
    if ($apiPath === '' || $apiPath[0] !== '/' || $token === '') {
        throw new RuntimeException('Não foi possível gerar a URL de callback do Evolution.');
    }
    return rtrim($callbackBase, '/') . $apiPath . '?token=' . rawurlencode($token);
}

function normalizarQrPngEvolution(string $value): ?string
{
    $value = trim($value);
    if (preg_match('/^data:image\/png;base64,(.+)$/s', $value, $matches)) {
        $value = $matches[1];
    }
    if ($value === '' || strlen($value) > 262144) {
        return null;
    }

    $decoded = base64_decode($value, true);
    if (!is_string($decoded) || substr($decoded, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        return null;
    }
    return base64_encode($decoded);
}

function normalizarNumeroEvolution(string $number): string
{
    $digits = preg_replace('/\D+/', '', $number);
    if (!is_string($digits)) {
        throw new RuntimeException('O telefone para WhatsApp é inválido.');
    }
    if (preg_match('/^\d{10,11}$/', $digits)) {
        return '55' . $digits;
    }
    if (preg_match('/^55\d{10,11}$/', $digits)) {
        return $digits;
    }

    throw new RuntimeException('O telefone precisa ser brasileiro, com DDD e número válidos.');
}

function requisicaoEvolution(
    array $config,
    string $method,
    string $path,
    ?array $payload = null
): string
{
    if ($config['base_url'] === '' || $config['instance'] === '' || $config['api_key'] === '') {
        throw new RuntimeException('Configure URL, instância e chave da Evolution API antes de fazer solicitações.');
    }
    if (preg_match('/[\r\n]/', $config['api_key'])) {
        throw new RuntimeException('A chave da Evolution API contém caracteres inválidos.');
    }
    if (!preg_match('/^[A-Za-z0-9._-]{1,100}$/', $config['instance'])) {
        throw new RuntimeException('O nome da instância da Evolution API contém caracteres inválidos.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('A extensão cURL do PHP precisa estar habilitada para conectar à Evolution API.');
    }
    if (!in_array($method, ['GET', 'POST'], true) || $path === '' || $path[0] !== '/') {
        throw new RuntimeException('A solicitação à Evolution API é inválida.');
    }

    $baseUrl = validarUrlBaseEvolution($config['base_url']);
    $endpoint = $baseUrl . str_replace('{instance}', rawurlencode($config['instance']), $path);
    $options = [
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/json',
            'apikey: ' . $config['api_key']
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ];
    if ($method === 'POST') {
        $encodedPayload = json_encode($payload ?? [], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($encodedPayload)) {
            throw new RuntimeException('Não foi possível preparar a solicitação para a Evolution API.');
        }
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $encodedPayload;
    } else {
        $options[CURLOPT_HTTPGET] = true;
    }

    $curl = curl_init($endpoint);
    if ($curl === false) {
        throw new RuntimeException('Não foi possível iniciar a conexão com a Evolution API.');
    }
    curl_setopt_array($curl, $options);

    $response = curl_exec($curl);
    $curlError = curl_errno($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($response === false) {
        error_log('Falha de transporte ao enviar notificação pela Evolution API. Código cURL: ' . $curlError);
        throw new RuntimeException('Não foi possível conectar à Evolution API. Verifique a URL, a conexão e a extensão cURL.');
    }
    if ($httpStatus < 200 || $httpStatus >= 300) {
        error_log('Evolution API respondeu com erro HTTP: ' . $httpStatus);
        throw new RuntimeException('A Evolution API recusou a solicitação. Confira a chave, a instância e a configuração.');
    }

    return (string) $response;
}

function enviarTextoEvolution(PDO $db, string $number, string $text, bool $allowDisabled = false): array
{
    $config = carregarConfiguracaoEvolution($db);
    if (!$config['enabled'] && !$allowDisabled) {
        return ['sent' => false, 'disabled' => true];
    }

    $response = requisicaoEvolution(
        $config,
        'POST',
        '/message/sendText/{instance}',
        [
            'number' => normalizarNumeroEvolution($number),
            'text' => $text
        ]
    );

    return ['sent' => true, 'disabled' => false];
}

function consultarEstadoEvolution(PDO $db): array
{
    $config = carregarConfiguracaoEvolution($db);
    $response = requisicaoEvolution(
        $config,
        'GET',
        '/instance/connectionState/{instance}'
    );

    $data = json_decode($response, true);
    $state = is_array($data)
        ? ($data['instance']['state'] ?? $data['state'] ?? null)
        : null;
    if (!is_string($state) || trim($state) === '') {
        throw new RuntimeException('A Evolution API respondeu, mas não informou o estado da instância.');
    }

    return ['state' => trim($state)];
}

function configurarWebhookConexaoEvolution(PDO $db, string $callbackBase, string $apiPath, string $token): void
{
    $config = carregarConfiguracaoEvolution($db);
    $callbackUrl = construirUrlWebhookEvolution($callbackBase, $apiPath, $token);
    requisicaoEvolution(
        $config,
        'POST',
        '/webhook/set/{instance}',
        [
            'enabled' => true,
            'url' => $callbackUrl,
            'webhookByEvents' => false,
            'webhookBase64' => false,
            'events' => ['CONNECTION_UPDATE', 'QRCODE_UPDATED']
        ]
    );
}
