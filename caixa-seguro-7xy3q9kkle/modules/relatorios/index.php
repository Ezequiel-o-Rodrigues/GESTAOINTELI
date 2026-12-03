<?php
require_once __DIR__ . '/../../includes/permissions.php';
requireModuleAccess('relatorios');

require_once '../../config/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/header.php';

$database = new Database();
$db = $database->getConnection();

// Calcular datas da semana
$inicio_semana = date('Y-m-d', strtotime('monday this week'));
$fim_semana = date('Y-m-d');

// Dados para o dashboard - foco na semana
try {
    // Vendas da semana
    $query_semana = "SELECT 
        COUNT(*) as vendas_semana,
        COALESCE(SUM(valor_total), 0) as faturamento_semana,
        COALESCE(AVG(valor_total), 0) as ticket_medio_semana
        FROM comandas 
        WHERE status = 'fechada' 
        AND DATE(data_venda) BETWEEN :inicio_semana AND :fim_semana";
    
    $stmt_semana = $db->prepare($query_semana);
    $stmt_semana->bindParam(':inicio_semana', $inicio_semana);
    $stmt_semana->bindParam(':fim_semana', $fim_semana);
    $stmt_semana->execute();
    $dashboard_semana = $stmt_semana->fetch(PDO::FETCH_ASSOC);
    
    // Alertas de estoque
    $query_estoque = "SELECT COUNT(*) as alertas_estoque FROM produtos WHERE estoque_atual <= estoque_minimo AND ativo = 1";
    $stmt_estoque = $db->prepare($query_estoque);
    $stmt_estoque->execute();
    $alertas_estoque = $stmt_estoque->fetch(PDO::FETCH_ASSOC);
    
    // Produtos com perdas (últimos 30 dias)
    $query_perdas = "SELECT COUNT(*) as total_perdas FROM (
        SELECT p.id
        FROM produtos p
        WHERE p.ativo = 1
        AND (
            (SELECT COALESCE(SUM(me.quantidade), 0) FROM movimentacoes_estoque me WHERE me.produto_id = p.id AND me.tipo = 'entrada' AND me.data_movimentacao >= DATE_SUB(NOW(), INTERVAL 30 DAY)) -
            (SELECT COALESCE(SUM(ic.quantidade), 0) FROM itens_comanda ic JOIN comandas c ON ic.comanda_id = c.id WHERE ic.produto_id = p.id AND c.status = 'fechada' AND ic.cancelado_em IS NULL AND c.data_venda >= DATE_SUB(NOW(), INTERVAL 30 DAY)) -
            p.estoque_atual
        ) > 0
    ) as perdas";
    
    $stmt_perdas = $db->prepare($query_perdas);
    $stmt_perdas->execute();
    $total_perdas = $stmt_perdas->fetch(PDO::FETCH_ASSOC);
    
    $dashboard = array_merge($dashboard_semana, $alertas_estoque, $total_perdas);
    
} catch (Exception $e) {
    $dashboard = [
        'vendas_semana' => 0,
        'faturamento_semana' => 0,
        'ticket_medio_semana' => 0,
        'alertas_estoque' => 0,
        'total_perdas' => 0
    ];
}

// Produtos mais vendidos (da semana)
try {
    $query_top_produtos = "
        SELECT 
            p.nome,
            cat.nome as categoria,
            SUM(ic.quantidade) as total_vendido,
            SUM(ic.subtotal) as valor_total_vendido
        FROM itens_comanda ic
        JOIN produtos p ON ic.produto_id = p.id
        JOIN categorias cat ON p.categoria_id = cat.id
        JOIN comandas c ON ic.comanda_id = c.id
        WHERE c.status = 'fechada'
        AND ic.cancelado_em IS NULL
        AND DATE(c.data_venda) BETWEEN :inicio_semana AND :fim_semana
        GROUP BY p.id
        ORDER BY total_vendido DESC
        LIMIT 10";
    
    $stmt_top_produtos = $db->prepare($query_top_produtos);
    $stmt_top_produtos->bindParam(':inicio_semana', $inicio_semana);
    $stmt_top_produtos->bindParam(':fim_semana', $fim_semana);
    $stmt_top_produtos->execute();
    $top_produtos = $stmt_top_produtos->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $top_produtos = [];
}
?>

<div class="relatorios-container">
    <h2>Relatórios e Analytics</h2>
    
    <div class="dashboard-cards">
        <div class="dashboard-card">
            <h3>Vendas dessa semana</h3>
            <div class="numero"><?= $dashboard['vendas_semana'] ?? 0 ?></div>
            <p>Comandas fechadas</p>
        </div>
        
        <div class="dashboard-card">
            <h3>Faturamento dessa semana</h3>
            <div class="numero"><?= formatarMoeda($dashboard['faturamento_semana'] ?? 0) ?></div>
            <p>Valor total vendido</p>
        </div>
        
        <div class="dashboard-card <?= ($dashboard['alertas_estoque'] ?? 0) > 0 ? 'alerta' : '' ?>">
            <h3>Alertas Estoque</h3>
            <div class="numero <?= ($dashboard['alertas_estoque'] ?? 0) > 0 ? 'alerta' : '' ?>">
                <?= $dashboard['alertas_estoque'] ?? 0 ?>
            </div>
            <p>Produtos com estoque baixo</p>
        </div>
        
        <div class="dashboard-card <?= ($dashboard['total_perdas'] ?? 0) > 0 ? 'alerta' : '' ?>">
            <h3>Perdas Identificadas</h3>
            <div class="numero <?= ($dashboard['total_perdas'] ?? 0) > 0 ? 'alerta' : '' ?>" id="perdas-nao-visualizadas">
                0
            </div>
            <p>Produtos com divergência</p>
            <button class="btn btn-sm btn-outline-primary mt-2" onclick="abrirHistoricoPerdas();">
                Ver histórico
            </button>
        </div>
    </div>



    <div class="relatorios-section">
        <div class="filtros-relatorios">
            <h3>Filtrar Relatórios</h3>
            <div class="filtros-grid">
                <div class="filtro-group">
                    <label>Data Início:</label>
                    <input type="date" id="data-inicio" class="form-input" value="<?= date('Y-m-01') ?>">
                </div>
                <div class="filtro-group">
                    <label>Data Fim:</label>
                    <input type="date" id="data-fim" class="form-input" value="<?= date('Y-m-d') ?>">
                </div>
                <div class="filtro-group">
                    <label>Tipo de Relatório:</label>
                    <select id="tipo-relatorio" class="form-select">
                        <optgroup label="Financeiro e caixa">
                            <option value="vendas_periodo">Vendas por Período</option>
                            <option value="fechamento_turnos">Fechamento de Caixa por Turno</option>
                            <option value="itens_avulsos">Auditoria de Itens Livres / Avulsos</option>
                            <option value="metas_vendas">Atingimento de Metas</option>
                        </optgroup>
                        <optgroup label="Cardápio e operação">
                            <option value="engenharia_cardapio">Matriz de Rentabilidade</option>
                            <option value="giro_mesas_horarios">Ticket Médio e Horários de Pico</option>
                        </optgroup>
                        <optgroup label="Estoque e perdas">
                            <option value="quebra_estoque">Divergências e Perdas de Estoque</option>
                            <option value="auditoria_operacional">Auditoria Operacional</option>
                        </optgroup>
                        <optgroup label="Equipe e gorjetas">
                            <option value="repasse_gorjetas">Distribuição de Gorjetas</option>
                            <option value="desempenho_garcons">Desempenho de Garçons</option>
                        </optgroup>
                    </select>
                </div>
                <div class="filtro-group">
                    <button class="btn btn-primary" type="button" onclick="gerarRelatorio()">Gerar Relatório</button>
                    <div class="export-menu">
                        <button class="btn btn-export" id="btn-exportar-relatorio" type="button" onclick="alternarMenuExportacao(event)" disabled aria-haspopup="true" aria-expanded="false">
                            Exportar
                        </button>
                        <div class="export-dropdown" id="menu-exportar-relatorio" hidden>
                            <button type="button" onclick="exportarRelatorio('csv')">Exportar CSV / Excel</button>
                            <button type="button" onclick="exportarRelatorio('pdf')">Imprimir / Salvar PDF</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="resultados-relatorio">
            <h3>Produtos Mais Vendidos da Semana (Top 10)</h3>
            <?php if (count($top_produtos) > 0): ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Produto</th>
                            <th>Categoria</th>
                            <th>Quantidade</th>
                            <th>Valor Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($top_produtos as $produto): ?>
                        <tr>
                            <td><?= htmlspecialchars($produto['nome']) ?></td>
                            <td><?= htmlspecialchars($produto['categoria']) ?></td>
                            <td><?= $produto['total_vendido'] ?></td>
                            <td><?= formatarMoeda($produto['valor_total_vendido']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="sem-dados">Nenhuma venda registrada nesta semana</div>
            <?php endif; ?>
        </div>

        <div class="graficos-section">
            <div class="grafico-card">
                <h4>Vendas por Dia (Últimos 7 dias)</h4>
                <canvas id="grafico-vendas"></canvas>
            </div>
            <div class="grafico-card">
                <h4>Top Categorias</h4>
                <canvas id="grafico-categorias"></canvas>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script src="relatorios.js?v=<?= time() ?>"></script>

<style>
.dashboard-cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 1.5rem;
    margin: 2rem 0;
}

.dashboard-card {
    background: white;
    padding: 1.5rem;
    border-radius: 10px;
    text-align: center;
    box-shadow: 0 2px 10px rgba(0,0,0,0.1);
    border-left: 4px solid #3498db;
}

.dashboard-card.alerta {
    border-left-color: #e74c3c;
}

.dashboard-card .numero {
    font-size: 2.5rem;
    font-weight: bold;
    color: #2c3e50;
    margin: 0.5rem 0;
}

.dashboard-card .numero.alerta {
    color: #e74c3c;
}



.filtros-relatorios {
    background: white;
    padding: 1.5rem;
    border-radius: 10px;
    margin: 2rem 0;
}

.filtros-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 1rem;
    align-items: end;
}

.filtro-group {
    display: flex;
    flex-direction: column;
}

.graficos-section {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(400px, 1fr));
    gap: 2rem;
    margin: 2rem 0;
}

.grafico-card {
    background: white;
    padding: 1.5rem;
    border-radius: 10px;
    height: 300px;
}

.sem-dados {
    text-align: center;
    padding: 2rem;
    color: #7f8c8d;
    font-style: italic;
    background: #f8f9fa;
    border-radius: 5px;
}

.analise-estoque-table th {
    background: #f8f9fa;
    position: sticky;
    top: 0;
}

.perda-destaque {
    background: #fff5f5 !important;
    font-weight: bold;
}

.sem-perda {
    background: #f0fff4 !important;
}

.export-menu {
    position: relative;
}

.btn-export {
    color: #e5e7eb;
    background: #1f2937;
    border: 1px solid #6b7280;
    min-width: 130px;
}

.btn-export:hover:not(:disabled) {
    color: #fff;
    background: #374151;
    border-color: #9ca3af;
}

.btn-export:disabled {
    opacity: 0.45;
    cursor: not-allowed;
}

.export-dropdown {
    position: absolute;
    z-index: 20;
    right: 0;
    top: calc(100% + 0.35rem);
    min-width: 190px;
    padding: 0.35rem;
    background: #1f2937;
    border: 1px solid #4b5563;
    border-radius: 0.5rem;
    box-shadow: 0 8px 20px rgba(0, 0, 0, 0.28);
}

.export-dropdown[hidden] {
    display: none;
}

.export-dropdown button {
    display: block;
    width: 100%;
    padding: 0.6rem 0.75rem;
    color: #f9fafb;
    text-align: left;
    background: transparent;
    border: 0;
    border-radius: 0.3rem;
}

.export-dropdown button:hover {
    background: #374151;
}

.table-relatorio-gerencial {
    width: 100%;
}

.table-relatorio-gerencial .valor-numerico {
    text-align: right;
    white-space: nowrap;
}

.table-relatorio-gerencial tfoot {
    position: sticky;
    bottom: 0;
    z-index: 1;
    font-weight: 700;
    background: #1f2937;
    color: #f9fafb;
}

.sem-dados-cell {
    padding: 1.5rem;
    text-align: center;
    color: #9ca3af;
}

.status-badge {
    display: inline-block;
    padding: 0.2rem 0.55rem;
    border-radius: 999px;
    font-size: 0.85em;
    font-weight: 600;
    white-space: nowrap;
}

.badge-positivo {
    color: #bbf7d0;
    background: rgba(22, 163, 74, 0.2);
}

.badge-alerta {
    color: #fde68a;
    background: rgba(217, 119, 6, 0.22);
}

.badge-negativo {
    color: #fecaca;
    background: rgba(220, 38, 38, 0.2);
}

@media print {
    body * {
        visibility: hidden !important;
    }

    .resultados-relatorio,
    .resultados-relatorio * {
        visibility: visible !important;
    }

    .resultados-relatorio {
        position: absolute !important;
        inset: 0 auto auto 0 !important;
        width: 100% !important;
        padding: 0 !important;
        margin: 0 !important;
        color: #111827 !important;
        background: #fff !important;
    }

    .resultados-relatorio .table-responsive {
        overflow: visible !important;
    }

    .table-relatorio-gerencial {
        border-collapse: collapse !important;
        color: #111827 !important;
        font-size: 9pt !important;
    }

    .table-relatorio-gerencial th,
    .table-relatorio-gerencial td {
        padding: 0.35rem !important;
        color: #111827 !important;
        border: 1px solid #9ca3af !important;
        background: #fff !important;
    }

    .status-badge {
        color: #111827 !important;
        background: transparent !important;
        border: 1px solid #9ca3af !important;
    }
}

.relatorios-container {
    max-width: 1560px !important;
    margin: 0 auto !important;
    padding: 28px 24px 48px !important;
    color: #0f172a !important;
}

.relatorios-container > h2 {
    margin: 0 0 24px !important;
    color: #0f172a !important;
    font-size: clamp(1.6rem, 3vw, 2rem) !important;
    font-weight: 700 !important;
    letter-spacing: -0.03em !important;
}

.dashboard-cards {
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr)) !important;
    gap: 16px !important;
    margin: 0 0 24px !important;
}

.dashboard-card {
    min-width: 0 !important;
    padding: 20px !important;
    border: 1px solid #e2e8f0 !important;
    border-left: 4px solid #ea580c !important;
    border-radius: 12px !important;
    background: #fff !important;
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05) !important;
    text-align: left !important;
    transition: transform 0.18s ease, box-shadow 0.18s ease, border-color 0.18s ease !important;
}

.dashboard-card:nth-child(3),
.dashboard-card:nth-child(4) {
    border-left-color: #16a34a !important;
}

.dashboard-card.alerta {
    border-left-color: #dc2626 !important;
}

.dashboard-card:hover {
    transform: translateY(-2px) !important;
    box-shadow: 0 10px 24px rgba(15, 23, 42, 0.09) !important;
}

.dashboard-card h3 {
    margin: 0 0 8px !important;
    color: #64748b !important;
    font-size: 0.82rem !important;
    font-weight: 600 !important;
}

.dashboard-card .numero {
    margin: 0 0 6px !important;
    color: #0f172a !important;
    font-size: 1.75rem !important;
    font-variant-numeric: tabular-nums !important;
    font-weight: 700 !important;
}

.dashboard-card .numero.alerta {
    color: #dc2626 !important;
}

.dashboard-card p {
    margin: 0 !important;
    color: #64748b !important;
    font-size: 0.82rem !important;
}

.relatorios-section {
    display: grid !important;
    gap: 20px !important;
}

.filtros-relatorios,
.resultados-relatorio,
.grafico-card {
    padding: 20px !important;
    border: 1px solid #e2e8f0 !important;
    border-radius: 12px !important;
    background: #fff !important;
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05) !important;
}

.filtros-relatorios {
    margin: 0 !important;
}

.filtros-relatorios h3,
.resultados-relatorio h3,
.grafico-card h4 {
    margin: 0 0 16px !important;
    color: #0f172a !important;
    font-size: 1rem !important;
    font-weight: 700 !important;
}

.filtros-grid {
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr)) !important;
    gap: 16px !important;
}

.filtro-group {
    min-width: 0 !important;
    gap: 6px !important;
}

.filtro-group label {
    color: #475569 !important;
    font-size: 0.82rem !important;
    font-weight: 600 !important;
}

.filtro-group .form-input,
.filtro-group .form-select {
    width: 100% !important;
    min-height: 44px !important;
    padding: 9px 12px !important;
    border: 1px solid #cbd5e1 !important;
    border-radius: 8px !important;
    background-color: #fff !important;
    color: #0f172a !important;
    font: inherit !important;
    font-size: 0.9rem !important;
}

.filtro-group .form-input:focus,
.filtro-group .form-select:focus {
    border-color: #ea580c !important;
    outline: 0 !important;
    box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.16) !important;
}

.filtro-group:last-child {
    flex-direction: row !important;
    align-items: flex-end !important;
    gap: 8px !important;
}

.filtro-group:last-child > .btn,
.filtro-group:last-child .btn-export {
    min-height: 40px !important;
    white-space: nowrap !important;
}

.btn-export {
    min-width: 110px !important;
    border: 1px solid #cbd5e1 !important;
    border-radius: 8px !important;
    background: #fff !important;
    color: #475569 !important;
    font: inherit !important;
    font-size: 0.875rem !important;
    font-weight: 600 !important;
}

.btn-export:hover:not(:disabled),
.btn-export:focus-visible:not(:disabled) {
    border-color: #94a3b8 !important;
    background: #f8fafc !important;
    color: #0f172a !important;
}

.export-dropdown {
    padding: 6px !important;
    border: 1px solid #e2e8f0 !important;
    border-radius: 10px !important;
    background: #fff !important;
    box-shadow: 0 12px 30px rgba(15, 23, 42, 0.14) !important;
}

.export-dropdown button {
    border-radius: 6px !important;
    color: #334155 !important;
}

.export-dropdown button:hover,
.export-dropdown button:focus-visible {
    background: #f8fafc !important;
    color: #0f172a !important;
}

.resultados-relatorio .table,
.table-relatorio-gerencial,
.table-analise-estoque {
    --bs-table-bg: #fff !important;
    --bs-table-color: #0f172a !important;
    --bs-table-border-color: #e2e8f0 !important;
    --bs-table-striped-bg: #fff !important;
    --bs-table-hover-bg: #f8fafc !important;
    margin-bottom: 0 !important;
    color: #0f172a !important;
}

.resultados-relatorio .table thead th,
.table-analise-estoque .analise-thead th {
    padding: 12px 14px !important;
    border-bottom: 1px solid #e2e8f0 !important;
    background: #f8fafc !important;
    color: #64748b !important;
    font-size: 0.75rem !important;
    font-weight: 700 !important;
    text-align: left !important;
    text-shadow: none !important;
    vertical-align: middle !important;
}

.resultados-relatorio .table tbody td,
.table-analise-estoque tbody td {
    padding: 12px 14px !important;
    border-bottom: 1px solid #e2e8f0 !important;
    background: #fff !important;
    color: #334155 !important;
    vertical-align: middle !important;
}

.resultados-relatorio .table tbody tr:hover > td,
.table-analise-estoque tbody tr:hover > td {
    --bs-table-bg-state: #f8fafc !important;
    background: #f8fafc !important;
}

.table-relatorio-gerencial .valor-numerico,
.table-analise-estoque .numero-cell {
    font-variant-numeric: tabular-nums !important;
    white-space: nowrap !important;
    text-align: right !important;
}

.table-relatorio-gerencial tfoot {
    background: #f8fafc !important;
    color: #0f172a !important;
}

.sem-dados,
.sem-dados-cell {
    padding: 20px !important;
    border-radius: 8px !important;
    background: #f8fafc !important;
    color: #64748b !important;
    text-align: center !important;
}

.graficos-section {
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 320px), 1fr)) !important;
    gap: 16px !important;
    margin: 0 !important;
}

.grafico-card {
    height: 320px !important;
}

.grafico-card canvas {
    max-width: 100% !important;
}

.analise-estoque-container {
    overflow: hidden !important;
    border: 1px solid #e2e8f0 !important;
    border-radius: 12px !important;
    background: #fff !important;
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05) !important;
}

.analise-header {
    padding: 18px 20px !important;
    border-bottom: 1px solid #e2e8f0 !important;
    background: #fff !important;
    color: #0f172a !important;
}

.analise-header h3 {
    color: #0f172a !important;
    font-size: 1rem !important;
    font-weight: 700 !important;
}

.periodo-info {
    margin-top: 8px !important;
    padding: 7px 10px !important;
    border-radius: 7px !important;
    background: #f8fafc !important;
    color: #64748b !important;
    font-size: 0.82rem !important;
}

.totais-analise,
.analise-footer {
    padding: 16px 20px !important;
    background: #f8fafc !important;
}

.totais-analise {
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 190px), 1fr)) !important;
    gap: 12px !important;
}

.total-item {
    padding: 14px !important;
    border: 1px solid #e2e8f0 !important;
    border-left: 3px solid #ea580c !important;
    border-radius: 10px !important;
    background: #fff !important;
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04) !important;
}

.total-item .total-icon {
    color: #ea580c !important;
}

.total-item .total-value {
    color: #0f172a !important;
    font-size: 1.25rem !important;
    font-variant-numeric: tabular-nums !important;
    font-weight: 700 !important;
}

.total-item .total-value.alerta,
.destaque-perda {
    color: #dc2626 !important;
}

.total-item .total-label {
    color: #64748b !important;
}

.table-analise-estoque {
    font-size: 0.82rem !important;
}

.table-analise-estoque .positivo {
    border-left: 0 !important;
    background: #f0fdf4 !important;
    color: #166534 !important;
}

.table-analise-estoque .negativo,
.table-analise-estoque .perda {
    border-left: 0 !important;
    background: #fef2f2 !important;
    color: #b91c1c !important;
}

.table-analise-estoque .teorico {
    border-left: 0 !important;
    background: #fff7ed !important;
    color: #9a3412 !important;
}

.table-analise-estoque .real,
.table-analise-estoque .faturamento {
    border-left: 0 !important;
    background: #f8fafc !important;
    color: #334155 !important;
}

.linha-com-perda,
.linha-sem-perda {
    transform: none !important;
    box-shadow: none !important;
}

.linha-com-perda,
.linha-com-perda > td {
    border-left-color: #dc2626 !important;
    background: #fff7f7 !important;
}

.linha-sem-perda,
.linha-sem-perda > td {
    border-left-color: #16a34a !important;
    background: #fff !important;
}

.categoria-badge {
    border: 1px solid #fed7aa !important;
    background: #fff7ed !important;
    color: #c2410c !important;
}

.status-badge {
    padding: 4px 10px !important;
    border-radius: 999px !important;
    font-size: 0.75rem !important;
    font-weight: 600 !important;
}

.badge-positivo {
    border: 1px solid #bbf7d0 !important;
    background: #f0fdf4 !important;
    color: #166534 !important;
}

.badge-alerta {
    border: 1px solid #fde68a !important;
    background: #fffbeb !important;
    color: #b45309 !important;
}

.badge-negativo {
    border: 1px solid #fecaca !important;
    background: #fef2f2 !important;
    color: #b91c1c !important;
}

.analise-footer {
    border-top: 1px solid #e2e8f0 !important;
}

.legenda-item {
    color: #64748b !important;
}

.legenda-cor.perda {
    border: 1px solid #fecaca !important;
    background: #fef2f2 !important;
}

.legenda-cor.sem-perda {
    border: 1px solid #bbf7d0 !important;
    background: #f0fdf4 !important;
}

.filtros-data-container .card-header {
    border-bottom: 1px solid #e2e8f0 !important;
    background: #f8fafc !important;
    color: #0f172a !important;
}

.filtros-data-container .form-control:focus {
    border-color: #ea580c !important;
    box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.16) !important;
}

.filtros-avancados {
    margin-top: 16px !important;
    padding: 18px !important;
    border: 1px solid #e2e8f0 !important;
    border-radius: 12px !important;
    background: #fff !important;
}

.filtros-grid-avancado {
    display: grid !important;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 190px), 1fr)) !important;
    align-items: end !important;
    gap: 14px !important;
}

.filtros-grid-avancado .form-select,
.filtros-grid-avancado .form-input {
    min-height: 42px !important;
    border-color: #cbd5e1 !important;
    border-radius: 8px !important;
}

html.dark-theme .relatorios-container,
html.dark-theme .relatorios-container > h2,
html.dark-theme .relatorios-container h3,
html.dark-theme .relatorios-container h4 {
    color: #e2e8f0 !important;
}

html.dark-theme .dashboard-card,
html.dark-theme .filtros-relatorios,
html.dark-theme .resultados-relatorio,
html.dark-theme .grafico-card,
html.dark-theme .analise-estoque-container,
html.dark-theme .total-item {
    border-color: #334155 !important;
    background: #172033 !important;
}

html.dark-theme .dashboard-card:not(.alerta) {
    border-left-color: #fb923c !important;
}

html.dark-theme .dashboard-card:nth-child(3):not(.alerta),
html.dark-theme .dashboard-card:nth-child(4):not(.alerta) {
    border-left-color: #4ade80 !important;
}

html.dark-theme .dashboard-card.alerta {
    border-left-color: #f87171 !important;
}

html.dark-theme .total-item {
    border-left-color: #fb923c !important;
}

html.dark-theme .dashboard-card h3,
html.dark-theme .dashboard-card p,
html.dark-theme .dashboard-card .numero,
html.dark-theme .resultados-relatorio .table tbody td,
html.dark-theme .table-analise-estoque tbody td,
html.dark-theme .total-item .total-value {
    color: #e2e8f0 !important;
}

html.dark-theme .dashboard-card .numero.alerta,
html.dark-theme .destaque-perda {
    color: #fca5a5 !important;
}

html.dark-theme .filtro-group label {
    color: #cbd5e1 !important;
}

html.dark-theme .filtro-group .form-input,
html.dark-theme .filtro-group .form-select {
    border-color: #475569 !important;
    background: #0f172a !important;
    color: #e2e8f0 !important;
}

html.dark-theme .export-dropdown {
    border-color: #334155 !important;
    background: #172033 !important;
}

html.dark-theme .export-dropdown button {
    color: #e2e8f0 !important;
}

html.dark-theme .export-dropdown button:hover,
html.dark-theme .export-dropdown button:focus-visible {
    background: #263449 !important;
}

html.dark-theme .resultados-relatorio .table thead th,
html.dark-theme .table-analise-estoque .analise-thead th,
html.dark-theme .table-relatorio-gerencial tfoot,
html.dark-theme .analise-header,
html.dark-theme .periodo-info,
html.dark-theme .totais-analise,
html.dark-theme .analise-footer,
html.dark-theme .filtros-data-container .card-header {
    border-color: #334155 !important;
    background: #1e293b !important;
    color: #e2e8f0 !important;
}

html.dark-theme .resultados-relatorio .table tbody td,
html.dark-theme .table-analise-estoque tbody td {
    border-color: #334155 !important;
    background: #172033 !important;
}

html.dark-theme .resultados-relatorio .table tbody tr:hover > td,
html.dark-theme .table-analise-estoque tbody tr:hover > td {
    --bs-table-bg-state: #1e293b !important;
    background: #1e293b !important;
}

html.dark-theme .table-analise-estoque .positivo {
    background: #14532d !important;
    color: #bbf7d0 !important;
}

html.dark-theme .table-analise-estoque .negativo,
html.dark-theme .table-analise-estoque .perda {
    background: #7f1d1d !important;
    color: #fecaca !important;
}

html.dark-theme .table-analise-estoque .teorico,
html.dark-theme .categoria-badge {
    background: #431407 !important;
    color: #fdba74 !important;
}

html.dark-theme .table-analise-estoque .real,
html.dark-theme .table-analise-estoque .faturamento {
    background: #1e293b !important;
    color: #e2e8f0 !important;
}

html.dark-theme .filtros-avancados {
    border-color: #334155 !important;
    background: #172033 !important;
}

html.dark-theme .filtros-grid-avancado .form-select,
html.dark-theme .filtros-grid-avancado .form-input {
    border-color: #475569 !important;
    background: #0f172a !important;
    color: #e2e8f0 !important;
}

@media (max-width: 700px) {
    .relatorios-container {
        padding: 20px 14px 32px !important;
    }

    .dashboard-cards,
    .filtros-grid,
    .graficos-section {
        grid-template-columns: minmax(0, 1fr) !important;
    }

    .filtro-group:last-child {
        flex-wrap: wrap !important;
    }

    .grafico-card {
        height: 280px !important;
    }

    .analise-header,
    .analise-footer {
        padding: 14px !important;
    }
}
</style>

<?php require_once '../../includes/footer.php'; ?>