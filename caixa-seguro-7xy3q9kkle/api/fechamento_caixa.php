<?php
require_once __DIR__ . '/../includes/api-auth.php';
require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');

const FORMAS_PAGAMENTO_CAIXA = ['dinheiro', 'pix', 'credito', 'debito', 'outros'];
const TIPOS_MOVIMENTO_CAIXA = ['entrada', 'suprimento', 'sangria', 'retirada', 'reembolso'];

function responderFechamentoCaixa(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function lerValorMonetario($valor, string $campo): float
{
    if (!is_numeric($valor) || (float) $valor < 0 || !is_finite((float) $valor)) {
        throw new DomainException("Informe um valor válido para {$campo}.");
    }

    $valor = round((float) $valor, 2);
    if ($valor > 99999999.99) {
        throw new DomainException("O valor de {$campo} excede o limite permitido.");
    }

    return $valor;
}

function obterUsuarioCaixa(PDO $db): array
{
    $stmt = $db->prepare('SELECT id, nome FROM usuarios WHERE id = ? LIMIT 1');
    $stmt->execute([(int) $_SESSION['usuario_id']]);
    $usuario = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$usuario) {
        throw new DomainException('Não foi possível identificar o usuário da operação.');
    }

    return ['id' => (int) $usuario['id'], 'nome' => (string) $usuario['nome']];
}

function obterResumoSessaoCaixa(PDO $db, int $sessaoId, float $fundoInicial): array
{
    $esperado = array_fill_keys(FORMAS_PAGAMENTO_CAIXA, 0.0);
    $stmt = $db->prepare(
        'SELECT forma_pagamento, COALESCE(SUM(valor), 0) AS total
         FROM comanda_pagamentos
         WHERE caixa_sessao_id = ?
         GROUP BY forma_pagamento'
    );
    $stmt->execute([$sessaoId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $esperado[$linha['forma_pagamento']] = round((float) $linha['total'], 2);
    }

    $stmt = $db->prepare(
        "SELECT COALESCE(SUM(
            CASE
                WHEN tipo IN ('entrada', 'suprimento') THEN valor
                ELSE -valor
            END
         ), 0)
         FROM caixa_movimentos
         WHERE caixa_sessao_id = ?"
    );
    $stmt->execute([$sessaoId]);
    $esperado['dinheiro'] = round($fundoInicial + $esperado['dinheiro'] + (float) $stmt->fetchColumn(), 2);

    return $esperado;
}

function obterSnapshotFechamento(PDO $db, int $sessaoId): array
{
    $stmt = $db->prepare(
        'SELECT forma_pagamento, valor_esperado, valor_conferido, diferenca
         FROM caixa_fechamento_formas
         WHERE caixa_sessao_id = ?
         ORDER BY FIELD(forma_pagamento, "dinheiro", "pix", "credito", "debito", "outros")'
    );
    $stmt->execute([$sessaoId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function obterMovimentosCaixa(PDO $db, int $sessaoId): array
{
    $stmt = $db->prepare(
        'SELECT tipo, valor, motivo, usuario_nome_snapshot, created_at
         FROM caixa_movimentos
         WHERE caixa_sessao_id = ?
         ORDER BY created_at DESC, id DESC
         LIMIT 20'
    );
    $stmt->execute([$sessaoId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

try {
    $database = new Database();
    $db = $database->getConnection();

    if (!$db instanceof PDO) {
        throw new RuntimeException('Conexão com o banco indisponível.');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $stmt = $db->prepare(
            'SELECT a.caixa_sessao_id, s.status, s.aberto_por_nome_snapshot, s.fundo_inicial, s.data_abertura
             FROM caixa_sessao_atual a
             LEFT JOIN caixa_sessoes s ON s.id = a.caixa_sessao_id
             WHERE a.id = 1'
        );
        $stmt->execute();
        $sessao = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$sessao || $sessao['caixa_sessao_id'] === null || $sessao['status'] !== 'aberto') {
            $stmt = $db->prepare(
                "SELECT id, fechado_por_nome_snapshot, data_abertura, data_fechamento, observacao_fechamento
                 FROM caixa_sessoes
                 WHERE status = 'fechado'
                 ORDER BY data_fechamento DESC, id DESC
                 LIMIT 1"
            );
            $stmt->execute();
            $ultimaSessao = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($ultimaSessao) {
                $ultimaSessao['conferencia'] = obterSnapshotFechamento($db, (int) $ultimaSessao['id']);
                $ultimaSessao['movimentos'] = obterMovimentosCaixa($db, (int) $ultimaSessao['id']);
            }
            responderFechamentoCaixa(200, [
                'success' => true,
                'sessao' => null,
                'ultima_sessao' => $ultimaSessao,
                'formas_pagamento' => FORMAS_PAGAMENTO_CAIXA
            ]);
        }

        responderFechamentoCaixa(200, [
            'success' => true,
            'sessao' => $sessao,
            'movimentos' => obterMovimentosCaixa($db, (int) $sessao['caixa_sessao_id']),
            'formas_pagamento' => FORMAS_PAGAMENTO_CAIXA
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        responderFechamentoCaixa(405, ['success' => false, 'message' => 'Método não permitido.']);
    }

    $data = json_decode(file_get_contents('php://input'), true);
    $csrfToken = is_array($data) ? ($data['csrf_token'] ?? null) : null;
    if (!is_array($data) || !isset($_SESSION['csrf_cashier'])
        || !is_string($csrfToken)
        || !hash_equals($_SESSION['csrf_cashier'], $csrfToken)) {
        responderFechamentoCaixa(400, ['success' => false, 'message' => 'Dados da operação ou token de segurança inválidos.']);
    }

    $action = $data['action'] ?? '';
    if (!in_array($action, ['open', 'movement', 'preview', 'close'], true)) {
        responderFechamentoCaixa(400, ['success' => false, 'message' => 'Ação de fechamento inválida.']);
    }

    $db->beginTransaction();
    $stmt = $db->prepare('SELECT caixa_sessao_id FROM caixa_sessao_atual WHERE id = 1 FOR UPDATE');
    $stmt->execute();
    $sessaoAtual = $stmt->fetchColumn();

    if ($action === 'open') {
        if ($sessaoAtual !== false && $sessaoAtual !== null) {
            $stmt = $db->prepare("SELECT status FROM caixa_sessoes WHERE id = ? FOR UPDATE");
            $stmt->execute([(int) $sessaoAtual]);
            if ($stmt->fetchColumn() === 'aberto') {
                throw new DomainException('Já existe um caixa aberto neste estabelecimento.');
            }
        }

        $fundoInicial = lerValorMonetario($data['fundo_inicial'] ?? null, 'fundo inicial');
        $usuario = obterUsuarioCaixa($db);
        $stmt = $db->prepare(
            "INSERT INTO caixa_sessoes
                (status, aberto_por_usuario_id, aberto_por_nome_snapshot, fundo_inicial, data_abertura)
             VALUES ('aberto', ?, ?, ?, NOW())"
        );
        $stmt->execute([$usuario['id'], $usuario['nome'], $fundoInicial]);
        $sessaoId = (int) $db->lastInsertId();
        $stmt = $db->prepare('UPDATE caixa_sessao_atual SET caixa_sessao_id = ? WHERE id = 1');
        $stmt->execute([$sessaoId]);
        $db->commit();
        responderFechamentoCaixa(200, [
            'success' => true,
            'message' => 'Caixa aberto.',
            'sessao_id' => $sessaoId
        ]);
    }

    if ($sessaoAtual === false || $sessaoAtual === null) {
        throw new DomainException('Abra o caixa antes de registrar movimentos ou fechá-lo.');
    }
    $sessaoId = (int) $sessaoAtual;
    $stmt = $db->prepare("SELECT fundo_inicial FROM caixa_sessoes WHERE id = ? AND status = 'aberto' FOR UPDATE");
    $stmt->execute([$sessaoId]);
    $fundoInicial = $stmt->fetchColumn();
    if ($fundoInicial === false) {
        throw new DomainException('O caixa atual não está aberto.');
    }

    if ($action === 'movement') {
        $tipo = $data['tipo'] ?? '';
        if (!in_array($tipo, TIPOS_MOVIMENTO_CAIXA, true)) {
            throw new DomainException('Tipo de movimentação inválido.');
        }
        $valor = lerValorMonetario($data['valor'] ?? null, 'movimentação');
        if (!is_string($data['motivo'] ?? null)) {
            throw new DomainException('Informe um motivo válido para a movimentação.');
        }
        $motivo = trim($data['motivo']);
        if ($valor <= 0 || $motivo === '' || strlen($motivo) > 255) {
            throw new DomainException('Informe um valor maior que zero e um motivo com até 255 caracteres.');
        }
        if (in_array($tipo, ['sangria', 'retirada', 'reembolso'], true)) {
            $esperadoAtual = obterResumoSessaoCaixa($db, $sessaoId, (float) $fundoInicial);
            if ($valor > $esperadoAtual['dinheiro']) {
                throw new DomainException('A retirada não pode ser maior que o dinheiro esperado no caixa.');
            }
        }
        $usuario = obterUsuarioCaixa($db);
        $stmt = $db->prepare(
            'INSERT INTO caixa_movimentos
                (caixa_sessao_id, tipo, valor, motivo, usuario_id, usuario_nome_snapshot, created_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())'
        );
        $stmt->execute([$sessaoId, $tipo, $valor, $motivo, $usuario['id'], $usuario['nome']]);
        $db->commit();
        responderFechamentoCaixa(200, ['success' => true, 'message' => 'Movimentação registrada.']);
    }

    $conferidos = $data['conferidos'] ?? null;
    if (!is_array($conferidos)) {
        throw new DomainException('Informe os valores conferidos por forma de pagamento.');
    }
    $esperados = obterResumoSessaoCaixa($db, $sessaoId, (float) $fundoInicial);
    $usuario = obterUsuarioCaixa($db);
    if (!is_string($data['observacao'] ?? '')) {
        throw new DomainException('Informe uma justificativa válida.');
    }
    $observacao = trim($data['observacao'] ?? '');
    $fechamento = [];
    $temDiferenca = false;

    foreach (FORMAS_PAGAMENTO_CAIXA as $forma) {
        if (!array_key_exists($forma, $conferidos)) {
            throw new DomainException('Informe a conferência de todas as formas de pagamento.');
        }
        $conferido = lerValorMonetario($conferidos[$forma], 'valor conferido');
        $diferenca = round($conferido - $esperados[$forma], 2);
        $temDiferenca = $temDiferenca || $diferenca !== 0.0;
        $fechamento[] = [
            'forma_pagamento' => $forma,
            'valor_esperado' => $esperados[$forma],
            'valor_conferido' => $conferido,
            'diferenca' => $diferenca
        ];
    }
    if ($action === 'preview') {
        $db->commit();
        responderFechamentoCaixa(200, [
            'success' => true,
            'conferencia' => $fechamento,
            'tem_diferenca' => $temDiferenca
        ]);
    }

    if ($temDiferenca && $observacao === '') {
        throw new DomainException('Justifique a sobra ou falta antes de fechar o caixa.');
    }
    if (strlen($observacao) > 500) {
        throw new DomainException('A justificativa deve ter até 500 caracteres.');
    }

    $stmt = $db->prepare(
        'INSERT INTO caixa_fechamento_formas
            (caixa_sessao_id, forma_pagamento, valor_esperado, valor_conferido, diferenca)
         VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($fechamento as $linha) {
        $stmt->execute([
            $sessaoId,
            $linha['forma_pagamento'],
            $linha['valor_esperado'],
            $linha['valor_conferido'],
            $linha['diferenca']
        ]);
    }

    $stmt = $db->prepare(
        "UPDATE caixa_sessoes
         SET status = 'fechado',
             fechado_por_usuario_id = ?,
             fechado_por_nome_snapshot = ?,
             data_fechamento = NOW(),
             observacao_fechamento = ?
         WHERE id = ? AND status = 'aberto'"
    );
    $stmt->execute([$usuario['id'], $usuario['nome'], $observacao !== '' ? $observacao : null, $sessaoId]);
    if ($stmt->rowCount() !== 1) {
        throw new DomainException('O caixa já foi fechado por outro operador.');
    }
    $stmt = $db->prepare('UPDATE caixa_sessao_atual SET caixa_sessao_id = NULL WHERE id = 1');
    $stmt->execute();
    $db->commit();
    responderFechamentoCaixa(200, [
        'success' => true,
        'message' => 'Caixa fechado e conferência registrada.',
        'conferencia' => $fechamento
    ]);
} catch (DomainException $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    responderFechamentoCaixa(409, ['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Erro ao processar fechamento de caixa: ' . $e->getMessage());
    if ($e instanceof PDOException && in_array($e->getCode(), ['42S02', '42S22'], true)) {
        responderFechamentoCaixa(503, [
            'success' => false,
            'message' => 'O banco deste estabelecimento ainda não possui a migração de fechamento de caixa. Solicite a aplicação de migracao_fechamento_caixa.sql.'
        ]);
    }
    responderFechamentoCaixa(500, ['success' => false, 'message' => 'Não foi possível processar o fechamento de caixa.']);
}
