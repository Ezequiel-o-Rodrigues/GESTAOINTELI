<?php

function carregarConfiguracaoEvolution(PDO $db): array
{
    $keys = [
        'delivery_evolution_base_url',
        'delivery_evolution_instance',
        'delivery_evolution_api_key',
        'delivery_evolution_enabled'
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
        'enabled' => ($stored['delivery_evolution_enabled'] ?? '0') === '1'
    ];
}

function validarUrlBaseEvolution(string $url): string
{
    $url = trim($url);
    $parts = parse_url($url);
    if ($url === '' || strlen($url) > 500
        || !filter_var($url, FILTER_VALIDATE_URL)
        || !is_array($parts)
        || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || empty($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])) {
        throw new RuntimeException('Informe a URL HTTPS pública da sua Evolution API, sem caminho de endpoint, usuário ou senha.');
    }

    $host = strtolower(trim((string) $parts['host'], '[]'));
    if ($host === 'localhost' || substr($host, -10) === '.localhost') {
        throw new RuntimeException('A URL da Evolution API precisa usar um endereço público HTTPS.');
    }
    if (filter_var($host, FILTER_VALIDATE_IP)
        && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        throw new RuntimeException('A URL da Evolution API não pode apontar para um endereço IP privado ou reservado.');
    }

    return rtrim($url, '/');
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

function enviarTextoEvolution(PDO $db, string $number, string $text, bool $allowDisabled = false): array
{
    $config = carregarConfiguracaoEvolution($db);
    if (!$config['enabled'] && !$allowDisabled) {
        return ['sent' => false, 'disabled' => true];
    }
    if ($config['base_url'] === '' || $config['instance'] === '' || $config['api_key'] === '') {
        throw new RuntimeException('Configure URL, instância e chave da Evolution API antes de enviar mensagens.');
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

    $baseUrl = validarUrlBaseEvolution($config['base_url']);
    $endpoint = $baseUrl . '/message/sendText/' . rawurlencode($config['instance']);
    $payload = json_encode([
        'number' => normalizarNumeroEvolution($number),
        'text' => $text
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($payload)) {
        throw new RuntimeException('Não foi possível preparar a mensagem do WhatsApp.');
    }

    $curl = curl_init($endpoint);
    if ($curl === false) {
        throw new RuntimeException('Não foi possível iniciar a conexão com a Evolution API.');
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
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
    ]);

    $response = curl_exec($curl);
    $curlError = curl_errno($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($response === false) {
        error_log('Falha de transporte ao enviar notificação pela Evolution API. Código cURL: ' . $curlError);
        throw new RuntimeException('Não foi possível conectar à Evolution API. Verifique a URL, a conexão e a extensão cURL.');
    }
    if ($httpStatus < 200 || $httpStatus >= 300) {
        error_log('Evolution API recusou a notificação. Código HTTP: ' . $httpStatus);
        throw new RuntimeException('A Evolution API recusou a mensagem. Confira a chave, a instância e o telefone configurados.');
    }

    return ['sent' => true, 'disabled' => false];
}
