<?php
require_once __DIR__ . '/../includes/api-auth.php';
// api/imprimir_simples.php - NOVO ARQUIVO
// VERSÃO 100% NOVA - SEM CACHE

header('Content-Type: application/json');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/comprovante-itens.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $comprovante_id = $input['comprovante_id'] ?? null;
    
    try {
        $database = new Database();
        $db = $database->getConnection();
        
        // Buscar dados da comanda
        $query = "SELECT c.id as comanda_id, c.valor_total, c.taxa_gorjeta, c.data_venda,
                         c.cliente_nome, c.mesa_numero,
                         MAX(COALESCE(u.nome, f.nome)) as garcom_nome
                  FROM comandas c
                  LEFT JOIN garcons g ON c.garcom_id = g.id
                  LEFT JOIN funcionarios f ON f.id = g.funcionario_id
                  LEFT JOIN usuarios u ON c.garcom_usuario_id = u.id
                  WHERE c.id = (SELECT comanda_id FROM comprovantes_venda WHERE id = :id)
                  GROUP BY c.id";
        
        $stmt = $db->prepare($query);
        $stmt->bindParam(':id', $comprovante_id);
        $stmt->execute();
        $comanda = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$comanda) throw new Exception('Comanda não encontrada');
        $itens = buscarItensComprovante($db, (int) $comanda['comanda_id']);
        
        // GERAR COMPROVANTE SIMPLES - SEM GORJETA
        $linhas = [];
        $linhas[] = "ESPETINHO DO JUNIOR";
        $linhas[] = "-------------------";
        $linhas[] = "Comanda: #" . $comanda['comanda_id'];
        $linhas[] = "Data: " . date('d/m/Y H:i');

        if (!empty($comanda['cliente_nome'])) {
            $linhas[] = "Cliente: " . $comanda['cliente_nome'];
        }
        if (!empty($comanda['mesa_numero'])) {
            $linhas[] = "Mesa: " . $comanda['mesa_numero'];
        }
        
        if ($comanda['garcom_nome']) {
            $linhas[] = "Garcom: " . $comanda['garcom_nome'];
        }
        
        $linhas[] = "-------------------";
        
        // Itens
        foreach ($itens as $item) {
            $nome = (string) ($item['descricao'] ?? 'Produto sem nome');
            if ($item['tipo'] === 'livre') {
                $nome = 'Avulso: ' . $nome;
            }
            $linhas[] = (int) $item['quantidade'] . "x " . substr($nome, 0, 18);
            $linhas[] = "   R$ " . number_format((float) $item['subtotal'], 2, ',', '.');
        }
        
        $linhas[] = "-------------------";
        if ((float) $comanda['taxa_gorjeta'] > 0) {
            $linhas[] = "SUBTOTAL: R$ " . number_format($comanda['valor_total'], 2, ',', '.');
            $linhas[] = "SERVICO:  R$ " . number_format($comanda['taxa_gorjeta'], 2, ',', '.');
        }
        $linhas[] = "TOTAL: R$ " . number_format($comanda['valor_total'] + $comanda['taxa_gorjeta'], 2, ',', '.');
        $linhas[] = "================";
        $linhas[] = "Obrigado!";
        
        $conteudo = implode("\n", $linhas);
        
        // Marcar como impresso
        $update = "UPDATE comprovantes_venda SET impresso = 1 WHERE id = :id";
        $stmt_update = $db->prepare($update);
        $stmt_update->bindParam(':id', $comprovante_id);
        $stmt_update->execute();
        
        echo json_encode([
            'success' => true,
            'message' => 'Comprovante de cliente gerado.',
            'conteudo' => $conteudo,
            'versao' => 'HOSTINGER-SIMPLES-1.0'
        ]);
        
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Erro: ' . $e->getMessage()]);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Método não permitido']);
}
?>