<?php
require_once __DIR__ . '/../includes/api-auth.php';
// API: finalizar_comanda.php
// Retorna JSON limpo; usa Database class
ini_set('display_errors', 0);
error_reporting(E_ALL);
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/taxa-servico.php';
require_once __DIR__ . '/../includes/comprovante-itens.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método não permitido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Buffer para evitar qualquer saída acidental
if (!ob_get_level()) ob_start();

$data = json_decode(file_get_contents('php://input'), true);

try {
    $csrfToken = is_array($data) ? ($data['csrf_token'] ?? null) : null;
    if (!is_array($data) || !isset($_SESSION['csrf_cashier'])
        || !is_string($csrfToken)
        || !hash_equals($_SESSION['csrf_cashier'], $csrfToken)) {
        http_response_code(400);
        throw new DomainException('Token de segurança inválido. Atualize a página e tente novamente.');
    }

    $comanda_id = filter_var(is_array($data) ? ($data['comanda_id'] ?? null) : null, FILTER_VALIDATE_INT);

    if (!$comanda_id || $comanda_id < 1) {
        http_response_code(400);
        throw new Exception('Informe uma comanda válida.');
    }
    $pagamentos = $data['pagamentos'] ?? null;
    if (!is_array($pagamentos) || !$pagamentos || count($pagamentos) > 5) {
        http_response_code(400);
        throw new DomainException('Informe de uma a cinco formas de pagamento.');
    }
    $formasPermitidas = ['dinheiro', 'pix', 'credito', 'debito', 'outros'];
    $totalPagamentosCentavos = 0;
    foreach ($pagamentos as $pagamento) {
        if (!is_array($pagamento)
            || !in_array($pagamento['forma_pagamento'] ?? '', $formasPermitidas, true)
            || !isset($pagamento['valor'])
            || !is_numeric($pagamento['valor'])
            || !is_finite((float) $pagamento['valor'])
            || (float) $pagamento['valor'] <= 0
            || (float) $pagamento['valor'] > 99999999.99) {
            http_response_code(400);
            throw new DomainException('Uma das formas ou valores de pagamento é inválida.');
        }
        $valorCentavos = (int) round((float) $pagamento['valor'] * 100);
        if (abs(((float) $pagamento['valor'] * 100) - $valorCentavos) > 0.00001) {
            http_response_code(400);
            throw new DomainException('Os valores de pagamento devem ter no máximo duas casas decimais.');
        }
        $totalPagamentosCentavos += $valorCentavos;
    }

    // Conectar ao banco
    $database = new Database();
    $db = $database->getConnection();
    $stmt = $db->prepare("SELECT valor FROM configuracoes_sistema WHERE chave = 'payment_mode'");
    $stmt->execute();
    $paymentMode = $stmt->fetchColumn();
    $paymentMode = is_string($paymentMode) ? $paymentMode : 'cashier';
    if (!in_array($paymentMode, ['cashier', 'table', 'both'], true)) {
        throw new RuntimeException('A configuração da modalidade de pagamento é inválida.');
    }
    $role = currentUserRole();
    if ($role !== 'admin'
        && (($role === 'garcom' && !in_array($paymentMode, ['table', 'both'], true))
            || ($role === 'caixa' && !in_array($paymentMode, ['cashier', 'both'], true)))) {
        http_response_code(403);
        throw new DomainException('A modalidade de pagamento não permite finalizar esta comanda por este perfil.');
    }

    // Rodar transação: calcular total, atualizar comanda, registrar movimentação e baixar estoque
    $db->beginTransaction();

    $stmt = $db->prepare('SELECT caixa_sessao_id FROM caixa_sessao_atual WHERE id = 1 FOR UPDATE');
    $stmt->execute();
    $caixaSessaoId = $stmt->fetchColumn();
    if ($caixaSessaoId === false || $caixaSessaoId === null) {
        http_response_code(409);
        throw new DomainException('Abra o caixa antes de receber pagamentos e finalizar comandas.');
    }
    $stmt = $db->prepare("SELECT id FROM caixa_sessoes WHERE id = ? AND status = 'aberto' FOR UPDATE");
    $stmt->execute([(int) $caixaSessaoId]);
    if (!$stmt->fetchColumn()) {
        http_response_code(409);
        throw new DomainException('O caixa não está aberto para receber pagamentos.');
    }

    $stmt = $db->prepare('SELECT status FROM comandas WHERE id = ? FOR UPDATE');
    $stmt->execute([(int) $comanda_id]);
    $comandaAtual = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$comandaAtual || $comandaAtual['status'] !== 'aberta') {
        http_response_code(409);
        throw new Exception('A comanda não existe ou já foi finalizada.');
    }

    $stmt = $db->prepare(
        'SELECT produto_id, SUM(quantidade) AS quantidade
         FROM itens_comanda
         WHERE comanda_id = ? AND cancelado_em IS NULL
         GROUP BY produto_id
         ORDER BY produto_id'
    );
    $stmt->execute([$comanda_id]);
    $itensPorProduto = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $produtoEstoqueStmt = $db->prepare('SELECT nome, estoque_atual FROM produtos WHERE id = ? FOR UPDATE');
    foreach ($itensPorProduto as $itemProduto) {
        $produtoId = (int) $itemProduto['produto_id'];
        $quantidadeNecessaria = (int) $itemProduto['quantidade'];
        $produtoEstoqueStmt->execute([$produtoId]);
        $produtoEstoque = $produtoEstoqueStmt->fetch(PDO::FETCH_ASSOC);
        if (!$produtoEstoque) {
            http_response_code(409);
            throw new DomainException('Um produto da comanda não está disponível para baixa de estoque.');
        }
        if ((float) $produtoEstoque['estoque_atual'] < $quantidadeNecessaria) {
            http_response_code(409);
            throw new DomainException(
                'Estoque insuficiente para finalizar a comanda: '
                . $produtoEstoque['nome']
                . ' (disponível: '
                . $produtoEstoque['estoque_atual']
                . ', necessário: '
                . $quantidadeNecessaria
                . ').'
            );
        }
    }

    // Calcular total da comanda (itens_comanda + itens_livres)
    $stmt = $db->prepare("SELECT COALESCE(SUM(subtotal),0) as total FROM (SELECT subtotal FROM itens_comanda WHERE comanda_id = ? AND cancelado_em IS NULL UNION ALL SELECT subtotal FROM itens_livres WHERE comanda_id = ?) t");
    $stmt->execute([$comanda_id, $comanda_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $total_comanda = floatval($row['total'] ?? 0);

    $configTaxa = obterConfiguracaoTaxaServico($db);
    $calculoTaxa = calcularTaxaServicoComanda($db, (int) $comanda_id, $configTaxa, true);
    $taxa_gorjeta = $calculoTaxa['taxa'];
    $totalAPagarCentavos = (int) round(($total_comanda + $taxa_gorjeta) * 100);
    if ($totalPagamentosCentavos !== $totalAPagarCentavos) {
        http_response_code(400);
        throw new DomainException('A soma dos pagamentos deve ser igual ao total da comanda, incluindo a taxa de serviço.');
    }
    $stmt = $db->prepare('SELECT id, nome FROM usuarios WHERE id = ? LIMIT 1');
    $stmt->execute([(int) $_SESSION['usuario_id']]);
    $usuarioPagamento = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$usuarioPagamento) {
        throw new DomainException('Não foi possível identificar o operador do pagamento.');
    }

    $stmt = $db->prepare(
        "UPDATE comandas
         SET status = 'fechada',
             valor_total = ?,
             taxa_gorjeta = ?,
             taxa_servico_ativa_snapshot = ?,
             taxa_servico_percentual_snapshot = ?,
             taxa_servico_garcons_percentual_snapshot = ?,
             taxa_servico_equipe_percentual_snapshot = ?,
             taxa_servico_garcons_valor_snapshot = ?,
             taxa_servico_equipe_valor_snapshot = ?,
             taxa_servico_incluir_caixa_admin_snapshot = ?,
             taxa_servico_modalidade_snapshot = ?,
             taxa_servico_base_snapshot = ?,
             turno_caixa_id = COALESCE(?, turno_caixa_id),
             data_venda = NOW(),
             data_finalizacao = NOW(),
             usuario_fechamento_id = ?
         WHERE id = ? AND status = 'aberta'"
    );
    $stmt->execute([
        $total_comanda,
        $taxa_gorjeta,
        $configTaxa['enabled'] ? 1 : 0,
        $configTaxa['waiter_rate_percent'] + $configTaxa['team_rate_percent'],
        $configTaxa['waiter_rate_percent'],
        $configTaxa['team_rate_percent'],
        $calculoTaxa['taxa_garcons'],
        $calculoTaxa['taxa_equipe'],
        $configTaxa['cash_admin_enabled'] ? 1 : 0,
        $configTaxa['mode'],
        $calculoTaxa['base'],
        $calculoTaxa['turno_id'],
        (int) $_SESSION['usuario_id'],
        (int) $comanda_id
    ]);
    if ($stmt->rowCount() !== 1) {
        http_response_code(409);
        throw new Exception('A comanda já foi finalizada por outro operador.');
    }
    gravarDistribuicoesComanda($db, (int) $comanda_id, $calculoTaxa, $configTaxa['mode']);

    $stmtPagamento = $db->prepare(
        'INSERT INTO comanda_pagamentos
            (comanda_id, caixa_sessao_id, forma_pagamento, valor, usuario_id, usuario_nome_snapshot, created_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())'
    );
    foreach ($pagamentos as $pagamento) {
        $stmtPagamento->execute([
            (int) $comanda_id,
            (int) $caixaSessaoId,
            $pagamento['forma_pagamento'],
            round((float) $pagamento['valor'], 2),
            (int) $usuarioPagamento['id'],
            (string) $usuarioPagamento['nome']
        ]);
    }

    // Baixar estoque: para cada item em itens_comanda, inserir movimentacao tipo 'saida' e decrementar estoque
    $stmt = $db->prepare("SELECT ic.produto_id, ic.quantidade FROM itens_comanda ic WHERE ic.comanda_id = ? AND ic.cancelado_em IS NULL");
    $stmt->execute([$comanda_id]);
    $itens = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $mov_stmt = $db->prepare("INSERT INTO movimentacoes_estoque (produto_id, tipo, quantidade, observacao, data_movimentacao, created_at) VALUES (?, 'saida', ?, ?, NOW(), NOW())");
    $update_prod = $db->prepare("UPDATE produtos SET estoque_atual = estoque_atual - ?, updated_at = NOW() WHERE id = ? AND estoque_atual >= ?");

    foreach ($itens as $item) {
        $pid = (int)$item['produto_id'];
        $qtd = (int)$item['quantidade'];
        // registrar movimentação
        $mov_stmt->execute([$pid, $qtd, 'Venda - comanda ' . $comanda_id]);
        $update_prod->execute([$qtd, $pid, $qtd]);
        if ($update_prod->rowCount() !== 1) {
            http_response_code(409);
            throw new DomainException('O estoque mudou durante o fechamento. Atualize a comanda e tente novamente.');
        }
    }

    // Gerar comprovante automaticamente
    $query_comprovante = "
        SELECT 
            c.id as comanda_id,
            c.valor_total,
            c.taxa_gorjeta,
            c.data_venda,
            c.cliente_nome,
            c.mesa_numero,
            MAX(COALESCE(u.nome, f.nome, g.nome) COLLATE utf8mb4_unicode_ci) as garcom_nome,
            MAX(g.codigo COLLATE utf8mb4_unicode_ci) as garcom_codigo
        FROM comandas c
        LEFT JOIN garcons g ON c.garcom_id = g.id
        LEFT JOIN funcionarios f ON f.id = g.funcionario_id
        LEFT JOIN usuarios u ON c.garcom_usuario_id = u.id
        WHERE c.id = ?
        GROUP BY c.id
    ";
    
    $stmt_comp = $db->prepare($query_comprovante);
    $stmt_comp->execute([$comanda_id]);
    $comanda_data = $stmt_comp->fetch(PDO::FETCH_ASSOC);
    
    $comprovante_id = null;
    if ($comanda_data) {
        $itensComprovante = buscarItensComprovante($db, (int) $comanda_id);
        $conteudo = gerarConteudoComprovante($comanda_data, $itensComprovante);
        
        // Salvar comprovante
        $query_insert = "INSERT INTO comprovantes_venda (comanda_id, conteudo, tipo) VALUES (?, ?, 'cliente')";
        $stmt_insert = $db->prepare($query_insert);
        $stmt_insert->execute([$comanda_id, $conteudo]);
        $comprovante_id = $db->lastInsertId();
    }

    $db->commit();

    // Verificar se a mesa ficou livre
    $mesa_liberada = false;
    $stmt_mesa = $db->prepare("SELECT mesa_id FROM comandas WHERE id = ?");
    $stmt_mesa->execute([$comanda_id]);
    $mesa_id_fechada = $stmt_mesa->fetchColumn();
    if ($mesa_id_fechada) {
        $stmt_check = $db->prepare("SELECT COUNT(*) FROM comandas WHERE mesa_id = ? AND status = 'aberta'");
        $stmt_check->execute([$mesa_id_fechada]);
        $mesa_liberada = (int) $stmt_check->fetchColumn() === 0;
    }

    // Limpar buffer e enviar JSON
    while (ob_get_level()) ob_end_clean();
    echo json_encode([
        'success' => true,
        'message' => 'Comanda finalizada e estoque baixado com sucesso',
        'valor_total' => $total_comanda,
        'taxa_gorjeta' => $taxa_gorjeta,
        'total_a_pagar' => $total_comanda + $taxa_gorjeta,
        'comprovante_id' => $comprovante_id,
        'mesa_liberada'   => $mesa_liberada
    ], JSON_UNESCAPED_UNICODE);
    exit;

} catch (Exception $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    while (ob_get_level()) ob_end_clean();
    if ($e instanceof DomainException && http_response_code() < 400) {
        http_response_code(409);
    } elseif (http_response_code() < 400) {
        http_response_code(500);
    }
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function gerarConteudoComprovante(array $comanda, array $itens) {
    $linhas = [];
    
    // Comandos ESC/POS
    $reset = "\x1B\x40"; // Reset printer
    $center = "\x1B\x61\x01"; // Center align
    $left = "\x1B\x61\x00"; // Left align
    $bold_on = "\x1B\x45\x01"; // Bold on
    $bold_off = "\x1B\x45\x00"; // Bold off
    $cut = "\x1B\x69"; // Partial cut
    
    // Cabeçalho
    $linhas[] = $reset . $center . $bold_on . "EZY TABLES" . $bold_off . $left;
    $linhas[] = str_repeat("-", 48);
    $linhas[] = "Comanda: #" . $comanda['comanda_id'];
    $linhas[] = "Data: " . date('d/m/Y H:i', strtotime($comanda['data_venda']));
    if (!empty($comanda['cliente_nome'])) {
        $linhas[] = "Cliente: " . $comanda['cliente_nome'];
    }
    if (!empty($comanda['mesa_numero'])) {
        $linhas[] = "Mesa: " . $comanda['mesa_numero'];
    }
    $identificacaoGarcom = $comanda['garcom_nome'] ?? 'Não informado';
    if (!empty($comanda['garcom_codigo'])) {
        $identificacaoGarcom .= " (" . $comanda['garcom_codigo'] . ")";
    }
    $linhas[] = "Garçom: " . $identificacaoGarcom;
    $linhas[] = str_repeat("-", 48);
    $linhas[] = "QTD  DESCRICAO";
    $linhas[] = "     VALOR UNIT.   SUBTOTAL";
    $linhas[] = str_repeat("-", 48);
    
    // Itens
    foreach ($itens as $item) {
        $nome = (string) ($item['descricao'] ?? 'Produto sem nome');
        if ($item['tipo'] === 'livre') {
            $nome = 'Avulso: ' . $nome;
        }
        $quantidade = (int) $item['quantidade'];
        $preco_unitario = (float) $item['preco_unitario'];
        $subtotal = (float) $item['subtotal'];
        
        // Formatar nome do produto
        $nome_linhas = str_split($nome, 25);
        
        $linhas[] = str_pad($quantidade, 4) . " " . $nome_linhas[0];
        $linhas[] = "     R$ " . str_pad(number_format($preco_unitario, 2, ',', '.'), 8) . 
                   "   R$ " . number_format($subtotal, 2, ',', '.');
        
        // Linhas adicionais do nome
        for ($i = 1; $i < count($nome_linhas); $i++) {
            $linhas[] = "     " . $nome_linhas[$i];
        }
        if (!empty($item['observacoes_delivery'])) {
            $linhas[] = "     " . $item['observacoes_delivery'];
        }
        
        $linhas[] = ""; // Linha em branco
    }
    
    // Rodapé
    $linhas[] = str_repeat("-", 48);
    $linhas[] = "SUBTOTAL: R$ " . number_format($comanda['valor_total'], 2, ',', '.');
    if ((float) $comanda['taxa_gorjeta'] > 0) {
        $linhas[] = "SERVICO:  R$ " . number_format($comanda['taxa_gorjeta'], 2, ',', '.');
    }
    $linhas[] = str_repeat("=", 48);
    $linhas[] = $bold_on . "TOTAL:    R$ " . number_format($comanda['valor_total'] + $comanda['taxa_gorjeta'], 2, ',', '.') . $bold_off;
    $linhas[] = str_repeat("=", 48);
    $linhas[] = "";
    $linhas[] = $center . "OBRIGADO PELA PREFERÊNCIA!";
    $linhas[] = $center . "VOLTE SEMPRE!";
    $linhas[] = "";
    $linhas[] = $center . date('d/m/Y H:i:s');
    $linhas[] = "\n\n\n\n\n"; // Avançar papel
    $linhas[] = $cut; // Cortar papel
    
    return implode("\n", $linhas);
}

?>