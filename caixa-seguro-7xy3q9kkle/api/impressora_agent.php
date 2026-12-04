<?php
require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');

function responderPonteImpressao(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function obterTokenPonte(): string
{
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($authorization === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        $authorization = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    }
    if (!is_string($authorization) || !preg_match('/^Bearer ([a-f0-9]{64})$/i', $authorization, $matches)) {
        return '';
    }
    return strtolower($matches[1]);
}

try {
    $database = new Database();
    $db = $database->getConnection();
    $token = obterTokenPonte();
    $stmt = $db->prepare('SELECT valor FROM configuracoes_sistema WHERE chave = ? LIMIT 1');
    $stmt->execute(['printer_agent_token_hash']);
    $storedHash = $stmt->fetchColumn();
    if (!is_string($storedHash) || $storedHash === '') {
        responderPonteImpressao(503, ['success' => false, 'message' => 'A ponte local ainda não foi configurada.']);
    }
    if ($token === '' || !hash_equals($storedHash, hash('sha256', $token))) {
        responderPonteImpressao(401, ['success' => false, 'message' => 'Token da ponte inválido.']);
    }

    $action = $_GET['action'] ?? '';
    if ($action === 'poll' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $stmt = $db->prepare(
            "UPDATE configuracoes_sistema
             SET valor = DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s')
             WHERE chave = ?
               AND (
                   valor = ''
                   OR STR_TO_DATE(valor, '%Y-%m-%d %H:%i:%s') < DATE_SUB(NOW(), INTERVAL 15 SECOND)
               )"
        );
        $stmt->execute(['printer_agent_last_seen_at']);
        $db->beginTransaction();
        $stmt = $db->query(
            "SELECT id, comanda_id, setor, tipo
             FROM impressao_jobs
             WHERE status = 'pending'
                OR (status = 'printing' AND claimed_at < DATE_SUB(NOW(), INTERVAL 90 SECOND))
             ORDER BY created_at, id
             LIMIT 1
             FOR UPDATE"
        );
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) {
            $db->commit();
            responderPonteImpressao(200, ['success' => true, 'job' => null]);
        }

        $stmt = $db->prepare(
            'SELECT nome, endereco_ip, porta
             FROM impressoras_producao
             WHERE setor = ? AND ativo = 1
             LIMIT 1'
        );
        $stmt->execute([$job['setor']]);
        $printer = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$printer) {
            $stmt = $db->prepare(
                "UPDATE impressao_jobs SET status = 'failed', erro = ?, processed_at = NOW()
                 WHERE id = ?"
            );
            $stmt->execute(['Não há uma impressora ativa configurada para este destino.', $job['id']]);
            $db->commit();
            responderPonteImpressao(200, ['success' => true, 'job' => null]);
        }

        $stmt = $db->prepare(
            "SELECT c.id, c.cliente_nome, c.mesa_numero
             FROM comandas c
             WHERE c.id = ?"
        );
        $stmt->execute([(int) $job['comanda_id']]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = $db->prepare(
            'SELECT ic.id, p.nome, ic.quantidade
             FROM impressao_job_itens ji
             JOIN itens_comanda ic ON ic.id = ji.item_id
             JOIN produtos p ON p.id = ic.produto_id
             WHERE ji.job_id = ? AND ji.tipo = ?
               AND (
                   (? = \'preparo\' AND ic.cancelado_em IS NULL AND ic.producao_impresso_em IS NULL)
                   OR (? = \'cancelamento\' AND ic.cancelado_em IS NOT NULL
                       AND ic.producao_impresso_em IS NOT NULL
                       AND ic.producao_cancelamento_impresso_em IS NULL)
               )
             ORDER BY ic.id'
        );
        $stmt->execute([(int) $job['id'], $job['tipo'], $job['tipo'], $job['tipo']]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM impressao_job_itens WHERE job_id = ? AND tipo = ?'
        );
        $stmt->execute([(int) $job['id'], $job['tipo']]);
        $expectedItems = (int) $stmt->fetchColumn();
        if (!$order || !$items || count($items) !== $expectedItems) {
            $stmt = $db->prepare(
                "UPDATE impressao_jobs SET status = 'failed', erro = ?, processed_at = NOW()
                 WHERE id = ?"
            );
            $stmt->execute(['A comanda ou os itens do ticket não estão mais disponíveis.', $job['id']]);
            $db->commit();
            responderPonteImpressao(200, ['success' => true, 'job' => null]);
        }

        $stmt = $db->prepare(
            "UPDATE impressao_jobs SET status = 'printing', claimed_at = NOW(), erro = NULL
             WHERE id = ?"
        );
        $stmt->execute([(int) $job['id']]);
        $db->commit();

        responderPonteImpressao(200, [
            'success' => true,
            'job' => [
                'id' => (int) $job['id'],
                'setor' => (string) $job['setor'],
                'tipo' => (string) $job['tipo'],
                'impressora' => [
                    'nome' => (string) $printer['nome'],
                    'endereco_ip' => (string) $printer['endereco_ip'],
                    'porta' => (int) $printer['porta']
                ],
                'comanda' => [
                    'id' => (int) $order['id'],
                    'cliente_nome' => (string) ($order['cliente_nome'] ?? ''),
                    'mesa_numero' => (string) ($order['mesa_numero'] ?? '')
                ],
                'itens' => array_map(static function (array $item): array {
                    return [
                        'id' => (int) $item['id'],
                        'nome' => (string) $item['nome'],
                        'quantidade' => (int) $item['quantidade']
                    ];
                }, $items)
            ]
        ]);
    }

    if ($action === 'complete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $jobId = filter_var($data['job_id'] ?? null, FILTER_VALIDATE_INT);
        if (!is_array($data) || !$jobId || $jobId < 1 || !is_bool($data['success'] ?? null)) {
            responderPonteImpressao(400, ['success' => false, 'message' => 'Confirmação de impressão inválida.']);
        }
        $error = trim((string) ($data['error'] ?? ''));
        $error = substr(preg_replace('/[\x00-\x1F\x7F]/', ' ', $error), 0, 500);

        $db->beginTransaction();
        $stmt = $db->prepare('SELECT id, tipo, status FROM impressao_jobs WHERE id = ? FOR UPDATE');
        $stmt->execute([(int) $jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job || $job['status'] !== 'printing') {
            $db->rollBack();
            responderPonteImpressao(409, ['success' => false, 'message' => 'Este ticket não está aguardando confirmação.']);
        }

        if ($data['success']) {
            $stmt = $db->prepare('SELECT COUNT(*) FROM impressao_job_itens WHERE job_id = ? AND tipo = ?');
            $stmt->execute([(int) $jobId, $job['tipo']]);
            $expectedRows = (int) $stmt->fetchColumn();
            $column = $job['tipo'] === 'preparo'
                ? 'producao_impresso_em'
                : 'producao_cancelamento_impresso_em';
            $condition = $job['tipo'] === 'preparo'
                ? 'ic.producao_impresso_em IS NULL'
                : 'ic.cancelado_em IS NOT NULL AND ic.producao_impresso_em IS NOT NULL
                   AND ic.producao_cancelamento_impresso_em IS NULL';
            $stmt = $db->prepare(
                "UPDATE itens_comanda ic
                 JOIN impressao_job_itens ji ON ji.item_id = ic.id
                 SET ic.{$column} = NOW()
                 WHERE ji.job_id = ? AND ji.tipo = ? AND {$condition}"
            );
            $stmt->execute([(int) $jobId, $job['tipo']]);
            if ($expectedRows < 1 || $stmt->rowCount() !== $expectedRows) {
                $stmt = $db->prepare(
                    "UPDATE impressao_jobs SET status = 'failed', processed_at = NOW(), erro = ?
                     WHERE id = ?"
                );
                $stmt->execute([
                    'Os itens do ticket mudaram antes da confirmação. Prepare o ticket novamente.',
                    (int) $jobId
                ]);
                $db->commit();
                responderPonteImpressao(409, [
                    'success' => false,
                    'message' => 'Os itens do ticket mudaram antes da confirmação; prepare o ticket novamente.'
                ]);
            }
            $stmt = $db->prepare(
                "UPDATE impressao_jobs SET status = 'printed', processed_at = NOW(), erro = NULL
                 WHERE id = ?"
            );
            $stmt->execute([(int) $jobId]);
        } else {
            $stmt = $db->prepare(
                "UPDATE impressao_jobs SET status = 'failed', processed_at = NOW(), erro = ?
                 WHERE id = ?"
            );
            $stmt->execute([$error !== '' ? $error : 'A ponte não conseguiu enviar o ticket.', (int) $jobId]);
        }

        $db->commit();
        responderPonteImpressao(200, ['success' => true]);
    }

    responderPonteImpressao(400, ['success' => false, 'message' => 'Ação da ponte inválida.']);
} catch (PDOException $exception) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Erro de banco na ponte de impressão: ' . $exception->getMessage());
    responderPonteImpressao(500, ['success' => false, 'message' => 'Não foi possível processar a fila de impressão.']);
} catch (Throwable $exception) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Erro na ponte de impressão: ' . $exception->getMessage());
    responderPonteImpressao(500, ['success' => false, 'message' => 'Não foi possível processar a fila de impressão.']);
}
