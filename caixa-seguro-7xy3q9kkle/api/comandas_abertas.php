<?php
require_once __DIR__ . '/../includes/api-auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/taxa-servico.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método não permitido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $database = new Database();
    $db = $database->getConnection();
    $configTaxa = obterConfiguracaoTaxaServico($db);
    $stmt = $db->prepare(
        "SELECT c.id, c.cliente_nome, c.mesa_numero, c.origem,
                c.titular_usuario_id,
                c.usuario_abertura_id, c.garcom_usuario_id, c.turno_caixa_id,
                COALESCE(c.usuario_abertura_perfil_snapshot, u_abertura.perfil) AS perfil_abertura,
                titular.nome AS titular_nome,
                (
                    SELECT COALESCE(SUM(ic.subtotal), 0)
                    FROM itens_comanda ic
                    WHERE ic.comanda_id = c.id AND ic.cancelado_em IS NULL
                ) + (
                    SELECT COALESCE(SUM(il.subtotal), 0)
                    FROM itens_livres il
                    WHERE il.comanda_id = c.id
                ) AS valor_total,
                COALESCE(u.nome, f.nome) AS garcom_nome
         FROM comandas c
         LEFT JOIN usuarios u ON u.id = c.garcom_usuario_id
         LEFT JOIN usuarios u_abertura ON u_abertura.id = c.usuario_abertura_id
         LEFT JOIN usuarios titular ON titular.id = c.titular_usuario_id
         LEFT JOIN garcons g ON g.id = c.garcom_id
         LEFT JOIN funcionarios f ON f.id = g.funcionario_id
         WHERE c.status = 'aberta'
         ORDER BY c.created_at DESC, c.id DESC"
    );
    $stmt->execute();
    $comandas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $comandasComTaxa = array_filter(
        $comandas,
        static fn(array $comanda): bool => $configTaxa['enabled']
            && usuarioGeraTaxaServico(
                (string) ($comanda['perfil_abertura'] ?? ''),
                $configTaxa['cash_admin_enabled']
            )
    );

    $itensPorComanda = [];
    if ($comandasComTaxa) {
        $ids = array_map(static fn(array $comanda): int => (int) $comanda['id'], $comandasComTaxa);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmtItens = $db->prepare(
            "SELECT comanda_id, usuario_lancamento_id AS usuario_id,
                    usuario_lancamento_nome_snapshot AS nome,
                    usuario_lancamento_perfil_snapshot AS perfil, subtotal
             FROM itens_comanda
             WHERE comanda_id IN ($placeholders) AND cancelado_em IS NULL
             UNION ALL
             SELECT comanda_id, usuario_lancamento_id AS usuario_id,
                    usuario_lancamento_nome_snapshot AS nome,
                    usuario_lancamento_perfil_snapshot AS perfil, subtotal
             FROM itens_livres
             WHERE comanda_id IN ($placeholders)"
        );
        $stmtItens->execute(array_merge($ids, $ids));
        foreach ($stmtItens->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $itensPorComanda[(int) $item['comanda_id']][] = $item;
        }
    }

    $precisaGarconsElegiveis = $comandasComTaxa
        && $configTaxa['waiter_rate_percent'] > 0
        && $configTaxa['mode'] !== 'global';
    $garconsElegiveis = $precisaGarconsElegiveis
        ? obterFuncionariosElegiveisTaxa($db, 'garcom')
        : [];

    foreach ($comandas as &$comanda) {
        $subtotal = (float) $comanda['valor_total'];
        $comandaId = (int) $comanda['id'];
        $gorjeta = calcularTaxaServicoComanda(
            $db,
            $comandaId,
            $configTaxa,
            false,
            $comanda,
            $itensPorComanda[$comandaId] ?? [],
            $garconsElegiveis
        )['taxa'];
        $comanda['taxa_gorjeta'] = $gorjeta;
        $comanda['total_a_pagar'] = round($subtotal + $gorjeta, 2);
        unset(
            $comanda['usuario_abertura_id'],
            $comanda['garcom_usuario_id'],
            $comanda['turno_caixa_id'],
            $comanda['perfil_abertura']
        );
    }
    unset($comanda);
    echo json_encode(['success' => true, 'comandas' => $comandas], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('Erro ao listar comandas abertas para o caixa: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Não foi possível carregar as comandas abertas.'], JSON_UNESCAPED_UNICODE);
}
?>
