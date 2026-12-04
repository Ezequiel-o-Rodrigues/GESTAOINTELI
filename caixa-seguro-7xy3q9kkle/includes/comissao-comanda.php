<?php
require_once __DIR__ . '/taxa-servico.php';

function obterTaxaComissao(PDO $db): float
{
    // Novos repasses sao calculados exclusivamente pelo motor da taxa de servico.
    return 0.0;
}

function buscarGarcomAtivo(PDO $db, int $usuarioId): array
{
    $stmt = $db->prepare(
        "SELECT u.id, u.nome
         FROM usuarios u
         JOIN funcionarios f ON f.id = u.funcionario_id
         JOIN garcons g ON g.funcionario_id = f.id AND g.ativo = 1
         WHERE u.id = ? AND u.perfil = 'garcom' AND u.ativo = 1
           AND f.categoria = 'garcom' AND f.ativo = 1"
    );
    $stmt->execute([$usuarioId]);
    $garcom = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$garcom) {
        throw new DomainException('É necessário estar autenticado com uma conta ativa de garçom para lançar itens.');
    }

    return $garcom;
}

function inserirItemComissao(
    PDO $db,
    int $comandaId,
    int $produtoId,
    int $quantidade,
    float $precoUnitario,
    ?int $garcomUsuarioId,
    ?string $garcomNome,
    float $taxaComissao,
    ?int $usuarioLancamentoId,
    ?string $usuarioLancamentoNome,
    ?string $usuarioLancamentoPerfil
): void {
    $subtotal = round($precoUnitario * $quantidade, 2);
    $comissao = round($subtotal * $taxaComissao, 2);
    $stmt = $db->prepare(
        'INSERT INTO itens_comanda
            (comanda_id, produto_id, quantidade, preco_unitario, subtotal, garcom_usuario_id,
             garcom_nome, comissao_percentual, comissao_valor, usuario_lancamento_id,
             usuario_lancamento_nome_snapshot, usuario_lancamento_perfil_snapshot,
             setor_producao_snapshot, destino_impressao_snapshot)
         SELECT ?, p.id, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, c.setor_producao, c.destino_impressao_id
         FROM produtos p
         JOIN categorias c ON c.id = p.categoria_id
         WHERE p.id = ?'
    );
    $stmt->execute([
        $comandaId,
        $quantidade,
        $precoUnitario,
        $subtotal,
        $garcomUsuarioId,
        $garcomNome,
        $taxaComissao,
        $comissao,
        $usuarioLancamentoId,
        $usuarioLancamentoNome,
        $usuarioLancamentoPerfil,
        $produtoId
    ]);
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Não foi possível registrar o destino de impressão do produto.');
    }
}

function atualizarTotalComanda(PDO $db, int $comandaId): void
{
    $stmt = $db->prepare(
        'SELECT
            (SELECT COALESCE(SUM(subtotal), 0) FROM itens_comanda
             WHERE comanda_id = ? AND cancelado_em IS NULL)
            +
            (SELECT COALESCE(SUM(subtotal), 0) FROM itens_livres WHERE comanda_id = ?)'
    );
    $stmt->execute([$comandaId, $comandaId]);
    $total = $stmt->fetchColumn();

    $stmt = $db->prepare("UPDATE comandas SET valor_total = ? WHERE id = ? AND status = 'aberta'");
    $stmt->execute([$total, $comandaId]);
}

function cancelarItemComanda(PDO $db, int $comandaId, int $itemId, int $usuarioId): bool
{
    $stmt = $db->prepare(
        'UPDATE itens_comanda
         SET cancelado_em = NOW(), cancelado_por = ?
         WHERE id = ? AND comanda_id = ? AND cancelado_em IS NULL'
    );
    $stmt->execute([$usuarioId, $itemId, $comandaId]);

    return $stmt->rowCount() === 1;
}

function ajustarQuantidadeItemComanda(
    PDO $db,
    int $comandaId,
    int $itemId,
    int $novaQuantidade,
    int $usuarioId
): bool {
    $stmt = $db->prepare(
        'SELECT ic.produto_id, ic.quantidade, ic.preco_unitario, ic.garcom_usuario_id,
                ic.garcom_nome, ic.comissao_percentual, ic.usuario_lancamento_id,
                ic.usuario_lancamento_nome_snapshot, ic.usuario_lancamento_perfil_snapshot,
                p.estoque_atual
         FROM itens_comanda ic
         JOIN produtos p ON p.id = ic.produto_id
         WHERE ic.id = ? AND ic.comanda_id = ? AND ic.cancelado_em IS NULL
         FOR UPDATE'
    );
    $stmt->execute([$itemId, $comandaId]);
    $item = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$item) {
        return false;
    }

    $quantidadeAtual = (int) $item['quantidade'];
    if ($novaQuantidade === $quantidadeAtual) {
        return true;
    }

    if ($novaQuantidade > $quantidadeAtual) {
        $garcom = null;
        $usuarioLancamento = buscarUsuarioAuditoria($db, $usuarioId);
        $taxaComissao = 0;
        if (currentUserRole() === 'garcom') {
            $garcom = buscarGarcomAtivo($db, $usuarioId);
            $taxaComissao = obterTaxaComissao($db);
        }
        $incremento = $novaQuantidade - $quantidadeAtual;

        $stmt = $db->prepare(
            "SELECT COALESCE(SUM(ic.quantidade), 0)
             FROM itens_comanda ic
             JOIN comandas c ON c.id = ic.comanda_id
             WHERE ic.produto_id = ? AND ic.cancelado_em IS NULL AND c.status = 'aberta'"
        );
        $stmt->execute([(int) $item['produto_id']]);
        $quantidadeReservada = (int) $stmt->fetchColumn();
        if ($quantidadeReservada + $incremento > (int) $item['estoque_atual']) {
            throw new OutOfBoundsException('Estoque insuficiente para aumentar a quantidade.');
        }

        inserirItemComissao(
            $db,
            $comandaId,
            (int) $item['produto_id'],
            $incremento,
            (float) $item['preco_unitario'],
            $garcom === null ? null : (int) $garcom['id'],
            $garcom === null ? null : $garcom['nome'],
            $taxaComissao,
            $usuarioLancamento['id'],
            $usuarioLancamento['nome'],
            $usuarioLancamento['perfil']
        );
    } else {
        $stmt = $db->prepare(
            'UPDATE itens_comanda SET cancelado_em = NOW(), cancelado_por = ?
             WHERE id = ? AND cancelado_em IS NULL'
        );
        $stmt->execute([$usuarioId, $itemId]);

        inserirItemComissao(
            $db,
            $comandaId,
            (int) $item['produto_id'],
            $novaQuantidade,
            (float) $item['preco_unitario'],
            $item['garcom_usuario_id'] === null ? null : (int) $item['garcom_usuario_id'],
            $item['garcom_nome'] === null ? null : (string) $item['garcom_nome'],
            (float) $item['comissao_percentual'],
            $item['usuario_lancamento_id'] === null ? null : (int) $item['usuario_lancamento_id'],
            $item['usuario_lancamento_nome_snapshot'] === null ? null : (string) $item['usuario_lancamento_nome_snapshot'],
            $item['usuario_lancamento_perfil_snapshot'] === null ? null : (string) $item['usuario_lancamento_perfil_snapshot']
        );
    }

    atualizarTotalComanda($db, $comandaId);
    return true;
}
?>
