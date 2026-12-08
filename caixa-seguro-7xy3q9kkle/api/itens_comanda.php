<?php
require_once __DIR__ . '/../includes/api-auth.php';
// ✅ CORRIGIDO
require_once __DIR__ . '/../config/paths.php';
require_once PathConfig::config('database.php');
require_once __DIR__ . '/../includes/taxa-servico.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método não permitido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$comandaId = filter_var($_GET['comanda_id'] ?? null, FILTER_VALIDATE_INT);
if (!$comandaId || $comandaId < 1) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Informe uma comanda válida.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $database = new Database();
    $db = $database->getConnection();
    
    $stmt = $db->prepare("SELECT id, origem FROM comandas WHERE id = ? AND status = 'aberta'");
    $stmt->execute([(int) $comandaId]);
    $comanda = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$comanda) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Comanda aberta não encontrada.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $query = "SELECT ic.id, ic.comanda_id, ic.produto_id, ic.quantidade, ic.subtotal,
                     ic.observacoes_delivery,
                     COALESCE(ic.usuario_lancamento_nome_snapshot, ic.garcom_nome, u.nome) AS garcom_nome,
                     COALESCE(ic.nome_produto_delivery_snapshot, p.nome) AS nome_produto
              FROM itens_comanda ic 
              JOIN produtos p ON ic.produto_id = p.id 
              LEFT JOIN usuarios u ON u.id = ic.garcom_usuario_id
              WHERE ic.comanda_id = ? AND ic.cancelado_em IS NULL";
    $stmt = $db->prepare($query);
    $stmt->execute([(int) $comandaId]);
    $itens = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $db->prepare(
        'SELECT id, descricao, quantidade, valor, subtotal
         FROM itens_livres WHERE comanda_id = ? ORDER BY id'
    );
    $stmt->execute([(int) $comandaId]);
    $itensLivres = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $db->prepare(
        'SELECT
            (SELECT COALESCE(SUM(subtotal), 0) FROM itens_comanda WHERE comanda_id = ? AND cancelado_em IS NULL)
            + (SELECT COALESCE(SUM(subtotal), 0) FROM itens_livres WHERE comanda_id = ?) AS valor_total'
    );
    $stmt->execute([(int) $comandaId, (int) $comandaId]);
    $valorTotal = (float) $stmt->fetchColumn();
    $configTaxa = obterConfiguracaoTaxaServico($db);
    $calculoTaxa = calcularTaxaServicoComanda($db, (int) $comandaId, $configTaxa);
    $taxaGorjeta = $calculoTaxa['taxa'];

    echo json_encode([
        'success' => true,
        'comanda_origem' => (string) ($comanda['origem'] ?? 'caixa'),
        'itens' => $itens,
        'itens_livres' => $itensLivres,
        'valor_total' => $valorTotal,
        'taxa_gorjeta' => $taxaGorjeta,
        'total_a_pagar' => round($valorTotal + $taxaGorjeta, 2)
    ], JSON_UNESCAPED_UNICODE);
    
} catch (Throwable $e) {
    error_log('Erro ao carregar itens da comanda no caixa: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Não foi possível carregar os itens da comanda.'], JSON_UNESCAPED_UNICODE);
}
?>