<?php
require_once __DIR__ . '/../../includes/permissions.php';
requireModuleAccess('caixa');
// criar_comanda.php - Módulo de Caixa

$base_path = '/';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/taxa-servico.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $garcomCodigo = $input['garcom'] ?? null;
    
    if (!$garcomCodigo) {
        echo json_encode(['success' => false, 'message' => 'Código do garçom não informado']);
        exit;
    }
    
    try {
        $database = new Database();
        $db = $database->getConnection();

        $stmtMapa = $db->prepare("SELECT valor FROM configuracoes_sistema WHERE chave = 'usar_mapa_mesas'");
        $stmtMapa->execute();
        if ($stmtMapa->fetchColumn() === '1') {
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'message' => 'O mapa de mesas está ativo. Abra novas comandas selecionando uma mesa livre no mapa.'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        
        // Buscar ID do garçom pelo código
        $queryGarcom = "SELECT g.id, f.nome, g.codigo, u.id AS usuario_id
                        FROM garcons g
                        JOIN funcionarios f ON f.id = g.funcionario_id
                        JOIN usuarios u ON u.funcionario_id = f.id
                        WHERE g.codigo = :codigo
                          AND g.ativo = 1
                          AND f.ativo = 1
                          AND f.categoria = 'garcom'
                          AND u.ativo = 1
                          AND u.perfil = 'garcom'";
        $stmtGarcom = $db->prepare($queryGarcom);
        $stmtGarcom->bindParam(':codigo', $garcomCodigo);
        $stmtGarcom->execute();
        $garcom = $stmtGarcom->fetch(PDO::FETCH_ASSOC);
        
        if (!$garcom) {
            http_response_code($garcom ? 409 : 404);
            echo json_encode(['success' => false, 'message' => 'Garçom não encontrado, inativo ou sem conta de acesso ativa!']);
            exit;
        }

        $db->beginTransaction();
        $usuarioAbertura = buscarUsuarioAuditoria($db, (int) $_SESSION['usuario_id']);
        $usuarioTitular = buscarUsuarioAuditoria($db, (int) $garcom['usuario_id']);
        if ($usuarioTitular['perfil'] !== 'garcom') {
            throw new DomainException('A conta vinculada ao cadastro legado não está mais configurada como Garçom.');
        }

        $configTaxa = obterConfiguracaoTaxaServico($db);
        $turno = null;
        if (taxaServicoExigeTurno($configTaxa)) {
            $turno = obterTurnoAberto($db, true);
            if ($turno === null) {
                throw new DomainException('Abra um turno de caixa antes de criar comandas com taxa GLOBAL.');
            }
        }

        $query = "INSERT INTO comandas
                      (garcom_id, garcom_usuario_id, usuario_abertura_id, usuario_abertura_perfil_snapshot, titular_usuario_id,
                       turno_caixa_id, status, valor_total, created_at, updated_at)
                  VALUES
                      (:garcom_id, :garcom_usuario_id, :usuario_abertura_id, :usuario_abertura_perfil_snapshot, :titular_usuario_id,
                       :turno_caixa_id, 'aberta', 0.00, NOW(), NOW())";
        $stmt = $db->prepare($query);
        $stmt->bindParam(':garcom_id', $garcom['id']);
        $stmt->bindValue(':garcom_usuario_id', $usuarioTitular['id'], PDO::PARAM_INT);
        $stmt->bindValue(':usuario_abertura_id', $usuarioAbertura['id'], PDO::PARAM_INT);
        $stmt->bindValue(':usuario_abertura_perfil_snapshot', $usuarioAbertura['perfil']);
        $stmt->bindValue(':titular_usuario_id', $usuarioTitular['id'], PDO::PARAM_INT);
        $stmt->bindValue(':turno_caixa_id', $turno === null ? null : (int) $turno['id'], $turno === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->execute();
        
        $comandaId = $db->lastInsertId();
        $db->commit();
        
        echo json_encode([
            'success' => true, 
            'comanda_id' => $comandaId,
            'garcom' => $garcom['codigo'],
            'garcom_nome' => $garcom['nome'],
            'message' => 'Comanda #' . $comandaId . ' criada para ' . $garcom['nome'] . ' (' . $garcom['codigo'] . ')'
        ]);
        
    } catch (Exception $e) {
        if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log("Erro ao criar comanda: " . $e->getMessage());
        http_response_code($e instanceof DomainException ? 409 : 500);
        echo json_encode(['success' => false, 'message' => $e instanceof DomainException ? $e->getMessage() : 'Erro interno do sistema.'], JSON_UNESCAPED_UNICODE);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Método não permitido']);
}
?>