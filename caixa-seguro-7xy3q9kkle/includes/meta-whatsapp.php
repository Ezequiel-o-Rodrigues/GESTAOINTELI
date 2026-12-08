<?php

function carregarConfiguracaoMetaWhatsApp(PDO $db): array
{
    $keys = [
        'delivery_meta_phone_number_id',
        'delivery_meta_access_token',
        'delivery_meta_enabled',
        'delivery_meta_api_version',
        'delivery_meta_template_name',
        'delivery_meta_template_language'
    ];
    $placeholders = implode(', ', array_fill(0, count($keys), '?'));
    $stmt = $db->prepare(
        "SELECT chave, valor FROM configuracoes_sistema WHERE chave IN ($placeholders)"
    );
    $stmt->execute($keys);
    $stored = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    return [
        'phone_number_id' => (string) ($stored['delivery_meta_phone_number_id'] ?? ''),
        'access_token' => (string) ($stored['delivery_meta_access_token'] ?? ''),
        'enabled' => ($stored['delivery_meta_enabled'] ?? '0') === '1',
        'api_version' => (string) ($stored['delivery_meta_api_version'] ?? 'v27.0'),
        'template_name' => (string) ($stored['delivery_meta_template_name'] ?? 'delivery_order_status'),
        'template_language' => (string) ($stored['delivery_meta_template_language'] ?? 'pt_BR')
    ];
}

function gravarConfiguracaoMetaWhatsApp(PDO $db, string $key, string $value, string $description): void
{
    $stmt = $db->prepare(
        'INSERT INTO configuracoes_sistema (chave, valor, descricao)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE valor = VALUES(valor), updated_at = NOW()'
    );
    $stmt->execute([$key, $value, $description]);
}

function normalizarNumeroMetaWhatsApp(string $number): string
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

function requisicaoMetaWhatsApp(
    array $config,
    string $method,
    string $path,
    ?array $payload = null
): array {
    $phoneNumberId = (string) ($config['phone_number_id'] ?? '');
    $accessToken = (string) ($config['access_token'] ?? '');
    $apiVersion = (string) ($config['api_version'] ?? '');
    if (!preg_match('/^\d{5,30}$/', $phoneNumberId)
        || $accessToken === ''
        || strlen($accessToken) > 4096
        || preg_match('/[\r\n]/', $accessToken)
        || !preg_match('/^v\d{1,3}\.0$/', $apiVersion)) {
        throw new RuntimeException('Configure Phone Number ID, token de acesso e versão válidos da API Meta.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('A extensão cURL do PHP precisa estar habilitada para conectar à Cloud API da Meta.');
    }
    if (!in_array($method, ['GET', 'POST'], true)
        || $path === ''
        || ($path[0] !== '/' && !($method === 'GET' && $path[0] === '?'))
        || preg_match('/[\r\n]/', $path)) {
        throw new RuntimeException('A solicitação à Cloud API da Meta é inválida.');
    }

    $endpoint = 'https://graph.facebook.com/'
        . $apiVersion . '/' . $phoneNumberId . $path;
    $options = [
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/json',
            'Authorization: Bearer ' . $accessToken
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
            throw new RuntimeException('Não foi possível preparar a solicitação para a Cloud API da Meta.');
        }
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $encodedPayload;
    } else {
        $options[CURLOPT_HTTPGET] = true;
    }

    $curl = curl_init($endpoint);
    if ($curl === false) {
        throw new RuntimeException('Não foi possível iniciar a conexão com a Cloud API da Meta.');
    }
    curl_setopt_array($curl, $options);
    $response = curl_exec($curl);
    $curlError = curl_errno($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($response === false) {
        error_log('Falha de transporte na Cloud API da Meta. Código cURL: ' . $curlError);
        throw new RuntimeException('Não foi possível conectar à Cloud API da Meta. Verifique a rede e a extensão cURL.');
    }

    $decoded = json_decode((string) $response, true);
    if (!is_array($decoded)) {
        error_log('Resposta JSON inválida da Cloud API da Meta. HTTP: ' . $httpStatus);
        throw new RuntimeException('A Cloud API da Meta retornou uma resposta inválida.');
    }
    if ($httpStatus < 200 || $httpStatus >= 300) {
        $errorCode = $decoded['error']['code'] ?? null;
        error_log(
            'Cloud API da Meta respondeu com erro HTTP ' . $httpStatus
            . (is_numeric($errorCode) ? ', código Meta ' . (int) $errorCode : '')
        );
        throw new RuntimeException(
            'A Meta recusou a solicitação. Confira o token, as permissões, o Phone Number ID '
            . 'e a aprovação/idioma do template configurado.'
        );
    }

    return $decoded;
}

function consultarNumeroMetaWhatsApp(PDO $db): array
{
    $config = carregarConfiguracaoMetaWhatsApp($db);
    $response = requisicaoMetaWhatsApp(
        $config,
        'GET',
        '?fields=id,verified_name,display_phone_number'
    );
    if (!is_string($response['id'] ?? null)) {
        throw new RuntimeException('A Meta respondeu, mas não retornou os dados do número configurado.');
    }

    return [
        'id' => $response['id'],
        'verified_name' => (string) ($response['verified_name'] ?? ''),
        'display_phone_number' => (string) ($response['display_phone_number'] ?? '')
    ];
}

function enviarTemplateStatusMetaWhatsApp(
    PDO $db,
    string $number,
    string $customerName,
    string $protocol,
    string $status,
    bool $allowDisabled = false
): array {
    $config = carregarConfiguracaoMetaWhatsApp($db);
    if (!$config['enabled'] && !$allowDisabled) {
        return ['sent' => false, 'disabled' => true];
    }
    if (!preg_match('/^[a-z0-9_]{1,512}$/', $config['template_name'])
        || !preg_match('/^[A-Za-z0-9_]{2,20}$/', $config['template_language'])) {
        throw new RuntimeException('O nome ou o idioma do template da Meta está inválido.');
    }

    $response = requisicaoMetaWhatsApp(
        $config,
        'POST',
        '/messages',
        [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => normalizarNumeroMetaWhatsApp($number),
            'type' => 'template',
            'template' => [
                'name' => $config['template_name'],
                'language' => ['code' => $config['template_language']],
                'components' => [[
                    'type' => 'body',
                    'parameters' => [
                        ['type' => 'text', 'text' => trim($customerName)],
                        ['type' => 'text', 'text' => trim($protocol)],
                        ['type' => 'text', 'text' => trim($status)]
                    ]
                ]]
            ]
        ]
    );
    $messageId = $response['messages'][0]['id'] ?? null;
    if (!is_string($messageId) || $messageId === '') {
        throw new RuntimeException('A Meta não confirmou o recebimento da mensagem.');
    }

    return ['sent' => true, 'disabled' => false, 'message_id' => $messageId];
}
