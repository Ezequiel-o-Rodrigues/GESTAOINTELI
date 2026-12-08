<?php
function buscarItensComprovante(PDO $db, int $comandaId): array
{
    $stmt = $db->prepare(
        'SELECT COALESCE(ic.nome_produto_delivery_snapshot, p.nome) AS descricao,
                ic.observacoes_delivery, ic.quantidade, ic.preco_unitario, ic.subtotal,
                \'catalogo\' AS tipo
         FROM itens_comanda ic
         LEFT JOIN produtos p ON p.id = ic.produto_id
         WHERE ic.comanda_id = ? AND ic.cancelado_em IS NULL
         ORDER BY ic.id'
    );
    $stmt->execute([$comandaId]);
    $itensCatalogo = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $db->prepare(
        'SELECT descricao, quantidade, valor AS preco_unitario, subtotal, \'livre\' AS tipo
         FROM itens_livres
         WHERE comanda_id = ?
         ORDER BY id'
    );
    $stmt->execute([$comandaId]);
    $itensLivres = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return array_merge($itensCatalogo, $itensLivres);
}
?>
