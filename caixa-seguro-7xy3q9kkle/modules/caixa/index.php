<?php
require_once __DIR__ . '/../../config/paths.php';
require_once __DIR__ . '/../../includes/permissions.php';
requireModuleAccess('caixa');
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/menu-images.php';

$base_path = rtrim(PathConfig::url(), '/') . '/';
if (!isset($_SESSION['csrf_cashier'])) {
    $_SESSION['csrf_cashier'] = bin2hex(random_bytes(32));
}
$paymentMode = 'cashier';

// INICIALIZAR VARIÁVEIS COM VALORES PADRÃO
$produtos_por_categoria = [];
$categorias = [];

try {
    $database = new Database();
    $db = $database->getConnection();
    $stmt = $db->prepare("SELECT valor FROM configuracoes_sistema WHERE chave = 'payment_mode'");
    $stmt->execute();
    $configuredPaymentMode = $stmt->fetchColumn();
    if (is_string($configuredPaymentMode)
        && in_array($configuredPaymentMode, ['cashier', 'table', 'both'], true)) {
        $paymentMode = $configuredPaymentMode;
    }

    // Buscar TODOS os produtos ativos com suas categorias
    $query = "SELECT p.*, c.nome as categoria_nome, c.id as categoria_id 
              FROM produtos p 
              JOIN categorias c ON p.categoria_id = c.id 
              WHERE p.ativo = 1 
              ORDER BY c.nome, p.nome";
    $stmt = $db->prepare($query);
    $stmt->execute();
    $produtos = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Agrupar produtos por categoria
    foreach ($produtos as $produto) {
        $categoria_id = $produto['categoria_id'];
        if (!isset($produtos_por_categoria[$categoria_id])) {
            $produtos_por_categoria[$categoria_id] = [
                'categoria_nome' => $produto['categoria_nome'],
                'produtos' => []
            ];
        }
        $produtos_por_categoria[$categoria_id]['produtos'][] = $produto;
    }

    // BUSCAR CATEGORIAS PARA O SELECT
    $query_categorias = "SELECT * FROM categorias ORDER BY nome";
    $stmt_categorias = $db->prepare($query_categorias);
    $stmt_categorias->execute();
    $categorias = $stmt_categorias->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {
    // Log do erro sem quebrar a aplicação
    error_log("Erro ao carregar dados: " . $e->getMessage());
    $produtos_por_categoria = [];
    $categorias = [];
}
  // BUSCAR GARÇONS ATIVOS
    $query_garcons = "SELECT g.id, f.nome, g.codigo
                      FROM garcons g
                      JOIN funcionarios f ON f.id = g.funcionario_id
                      JOIN usuarios u ON u.funcionario_id = f.id
                      WHERE g.ativo = 1 AND f.ativo = 1 AND f.categoria = 'garcom'
                        AND u.ativo = 1 AND u.perfil = 'garcom'
                      ORDER BY g.codigo";
    $stmt_garcons = $db->prepare($query_garcons);
    $stmt_garcons->execute();
    $garcons = $stmt_garcons->fetchAll(PDO::FETCH_ASSOC);

$usar_mapa_mesas_caixa = false;
$erro_config_mapa_mesas_caixa = false;
try {
    $stmt_mapa_caixa = $db->prepare("SELECT valor FROM configuracoes_sistema WHERE chave = 'usar_mapa_mesas'");
    $stmt_mapa_caixa->execute();
    $usar_mapa_mesas_caixa = $stmt_mapa_caixa->fetchColumn() === '1';
} catch (Exception $e) {
    error_log('Erro ao carregar configuração do mapa de mesas no caixa: ' . $e->getMessage());
    $erro_config_mapa_mesas_caixa = true;
}

$tip_mode_caixa = 'pessoal';
$tip_enabled_caixa = false;
$tip_rate_equipe_caixa = 0.0;
try {
    $stmt_taxa_caixa = $db->prepare(
        "SELECT chave, valor FROM configuracoes_sistema
         WHERE chave IN ('tip_distribution_mode', 'tip_enabled', 'percentual_taxa_equipe')"
    );
    $stmt_taxa_caixa->execute();
    foreach ($stmt_taxa_caixa->fetchAll(PDO::FETCH_KEY_PAIR) as $chave => $valor) {
        if ($chave === 'tip_distribution_mode' && in_array($valor, ['global', 'por_mesa', 'pessoal'], true)) {
            $tip_mode_caixa = $valor;
        }
        if ($chave === 'tip_enabled') {
            $tip_enabled_caixa = $valor === '1';
        }
        if ($chave === 'percentual_taxa_equipe' && is_numeric($valor)) {
            $tip_rate_equipe_caixa = (float) $valor;
        }
    }
} catch (Exception $e) {
    error_log('Erro ao carregar configuração da taxa de serviço no caixa: ' . $e->getMessage());
}
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Caixa - Ezy Tables</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(PathConfig::url('css/style.css'), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #f8f9fa;
            color: #333;
            height: 100vh;
        }

        /* CABEÇALHO */
        .mini-header {
            background: #2c3e50;
            color: white;
            padding: 8px 15px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            height: 32px;
        }

        .mini-header h1 {
            font-size: 1.2rem;
            font-weight: 600;
        }

        .mini-header > a {
            color: white;
            text-decoration: none;
            padding: 7px 12px;
            border-radius: 5px;
            font-size: 0.9rem;
            transition: background 0.2s ease;
        }

        .mini-header > a:hover,
        .mini-header > a:focus-visible {
            background: rgba(255, 255, 255, 0.15);
        }

        .btn-voltar {
            background: #34495e;
            color: white;
            border: none;
            padding: 6px 12px;
            border-radius: 4px;
            cursor: pointer;
            font-size: 0.85rem;
            text-decoration: none;
        }

        /* COMANDA HORIZONTAL - NOVO LAYOUT */
        .comanda-horizontal {
            background: white;
            border-bottom: 2px solid #3498db;
            padding: 8px 15px;
            display: flex;
            align-items: center;
            gap: 15px;
            height: 70px;
            flex-shrink: 0;
        }

        .comanda-info-horizontal {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 120px;
        }

        .comanda-numero {
            font-weight: bold;
            color: #2c3e50;
            font-size: 1rem;
        }

        .itens-comanda-horizontal {
            flex: 1;
            display: flex;
            gap: 8px;
            overflow-x: auto;
            padding: 5px 0;
            min-height: 50px;
            align-items: center;
        }

        .item-comanda-horizontal {
            background: #ecf0f1;
            border: 1px solid #bdc3c7;
            border-radius: 20px;
            padding: 6px 12px;
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 0.8rem;
            white-space: nowrap;
            flex-shrink: 0;
        }

        .item-nome {
            font-weight: 600;
            color: #2c3e50;
        }

        .item-quantidade {
            background: #3498db;
            color: white;
            border-radius: 50%;
            width: 20px;
            height: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.7rem;
            font-weight: bold;
            cursor: pointer;
            transition: background 0.2s ease;
        }
        
        .item-quantidade:hover {
            background: #2980b9;
            transform: scale(1.1);
        }

        .item-preco {
            font-weight: bold;
            color: #27ae60;
        }

        .btn-remover,
        .btn-remover-item {
            background: #e74c3c;
            color: white;
            border: none;
            border-radius: 6px;
            min-width: 64px;
            height: 30px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.75rem;
            font-weight: 600;
            cursor: pointer;
            padding: 0 8px;
        }

        .btn-remover:hover,
        .btn-remover-item:hover {
            background: #c0392b;
        }

        .total-comanda {
            font-weight: bold;
            color: #2c3e50;
            font-size: 1rem;
            min-width: 100px;
            text-align: right;
        }

        .empty-comanda {
            color: #95a5a6;
            font-style: italic;
            font-size: 0.85rem;
        }

        /* BOTÕES DE AÇÃO */
        .botoes-comanda {
            display: flex;
            gap: 8px;
            align-items: center;
        }

        .btn {
            padding: 6px 12px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 0.8rem;
            height: 32px;
        }

        .btn-primary {
            background: #3498db;
            color: white;
        }

        .btn-success {
            background: #27ae60;
            color: white;
        }

        .btn:disabled {
            background: #bdc3c7;
            cursor: not-allowed;
        }

        /* CONTEÚDO PRINCIPAL - MAIS ESPAÇO PARA PRODUTOS */
        .conteudo-principal {
            height: calc(100vh - 120px);
            display: flex;
            flex-direction: column;
            padding: 0;
        }

        /* FILTROS */
        .filtros-container {
            background: white;
            padding: 8px 12px;
            border-bottom: 1px solid #e0e0e0;
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }

        .search-input {
            flex: 1;
            min-width: 150px;
            padding: 6px 10px;
            border: 1px solid #ddd;
            border-radius: 4px;
            font-size: 0.85rem;
            height: 32px;
        }

        .categoria-filtro {
            padding: 6px 8px;
            border: 1px solid #ddd;
            border-radius: 4px;
            font-size: 0.85rem;
            background: white;
            height: 32px;
            min-width: 120px;
        }

        .contador-produtos {
            color: #7f8c8d;
            font-size: 0.8rem;
            white-space: nowrap;
        }

       /* PRODUTOS - NOVO ESTILO COM CORES POR CATEGORIA */
.produtos-scroll-container {
    flex: 1;
    overflow-y: auto;
    padding: 5px;
    height: 100%;
}

/* Remove os títulos de categoria com fundo azul */
.categoria-produtos {
    margin-bottom: 8px;
}

.categoria-titulo {
    display: none; /* Esconde os títulos azuis */
}

.produtos-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(120px, 1fr));
    gap: 8px;
    margin-bottom: 10px;
}

.produto-card {
    padding: 8px;
    border: 0.5px solid; /* Borda mais espessa para o efeito tabela periódica */
    border-radius: 8px;
    text-align: center;
    cursor: pointer;
    transition: all 0.5s ease;
    background: white;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    min-height: 90px;
    position: relative;
    overflow: hidden;
}

/* Efeito de brilho suave no hover */
.produto-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
    filter: brightness(1.05);
}

/* Mini indicador de categoria no topo */
.produto-card::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 3px;
    background: currentColor;
    opacity: 0.7;
}

.produto-nome {
    font-weight: 600;
    font-size: 0.75rem;
    line-height: 1.2;
    margin-bottom: 4px;
    color: #000000ff;
    z-index: 1;
}

.produto-preco {
    font-weight: bold;
    font-size: 0.8rem;
    margin: 3px 0;
    z-index: 1;
}

.produto-estoque {
    font-size: 0.7rem;
    z-index: 1;
    color: #007a1bff;
}

.estoque-baixo {
    font-weight: bold;
    color: #ff1900ff;
}

/* CORES POR CATEGORIA - Inspirado na Tabela Periódica */
/* Alimenticio - Verde (como metais alcalinos) */
.produto-card[data-produto-categoria="1"] {
    border-color: #128040ff;
    background: linear-gradient(135deg, #006e0062, #0e8b239c);
    color: #27ae60;
}

.produto-card[data-produto-categoria="1"] .produto-preco {
    color: #229954;
}

/* Bebidas não alcoólicas - Azul (como gases nobres) */
.produto-card[data-produto-categoria="3"] {
    border-color: #3498db;
    background: linear-gradient(135deg, #023a8386, #abccf8ad);
    color: #3498db;
}

.produto-card[data-produto-categoria="3"] .produto-preco {
    color: #2980b9;
}

/* Bebidas alcoólicas - Vermelho/Laranja (como metais de transição) */
.produto-card[data-produto-categoria="4"] {
    border-color: #ff1900ff;
    background: linear-gradient(135deg, #8a040485, #fadbd8);
    color: #e74c3c;
}

.produto-card[data-produto-categoria="4"] .produto-preco {
    color: #cb4335;
}

/* Diversos - Roxo (como lantanídeos) */
.produto-card[data-produto-categoria="5"] {
    border-color: #8e44ad;
    background: linear-gradient(135deg, #faf8ff, #e8daef);
    color: #8e44ad;
}

.produto-card[data-produto-categoria="5"] .produto-preco {
    color: #7d3c98;
}

/* Estoque baixo - destaque adicional */
.produto-card.estoque-baixo {
    animation: pulse-alert 10s infinite;
    border-width: 3px;
}

@keyframes pulse-alert {
    0% { border-color: currentColor; }
    50% { border-color: #e74c3c; }
    100% { border-color: currentColor; }
}


        /* SCROLL HORIZONTAL PARA COMANDA */
        .itens-comanda-horizontal::-webkit-scrollbar {
            height: 4px;
        }

        .itens-comanda-horizontal::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 2px;
        }

        .itens-comanda-horizontal::-webkit-scrollbar-thumb {
            background: #c1c1c1;
            border-radius: 2px;
        }

        @media (max-width: 768px) {
            .comanda-horizontal {
                flex-direction: column;
                height: auto;
                padding: 8px;
                gap: 8px;
            }
            
            .itens-comanda-horizontal {
                order: 2;
                width: 100%;
            }
            
            .botoes-comanda {
                order: 1;
                width: 100%;
                justify-content: space-between;
            }
            
            .produtos-grid {
                grid-template-columns: repeat(auto-fill, minmax(100px, 1fr));
            }
        }

        .btn-garcom {
            background: #f8f9fa;
            border: 2px solid #ddd;
            border-radius: 8px;
            padding: 15px 10px;
            cursor: pointer;
            transition: all 0.3s ease;
            font-family: inherit;
            min-height: 80px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
        }

        .btn-garcom:hover {
            background: #e3f2fd;
            border-color: #3498db;
            transform: translateY(-2px);
            box-shadow: 0 4px 8px rgba(52, 152, 219, 0.2);
        }

        .btn-garcom:active {
            transform: translateY(0);
        }
    </style>
    <link rel="stylesheet" href="<?= htmlspecialchars(PathConfig::modules('caixa/caixa.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= filemtime(__DIR__ . '/caixa.css') ?>">
</head>
<body class="cash-register">
    <script>
        try {
            if ((localStorage.getItem('site-theme') || localStorage.getItem('cash-register-theme')) === 'dark') {
                document.body.classList.add('dark-theme');
            }
        } catch (error) {
            console.warn('Não foi possível carregar a preferência de tema do caixa.', error);
        }
    </script>
    <!-- CABEÇALHO -->
    <div
        id="react-app"
        data-screen="cash-header"
        data-role="<?= htmlspecialchars(currentUserRole(), ENT_QUOTES, 'UTF-8') ?>"
        data-home-url="<?= htmlspecialchars(PathConfig::url('index.php'), ENT_QUOTES, 'UTF-8') ?>"
        data-help-url="<?= htmlspecialchars(PathConfig::modules('ajuda/'), ENT_QUOTES, 'UTF-8') ?>"
        data-menu-url="<?= htmlspecialchars(PathConfig::modules('cardapio/'), ENT_QUOTES, 'UTF-8') ?>"
        data-stock-url="<?= htmlspecialchars(PathConfig::modules('estoque/'), ENT_QUOTES, 'UTF-8') ?>"
        data-reports-url="<?= htmlspecialchars(PathConfig::modules('relatorios/'), ENT_QUOTES, 'UTF-8') ?>"
        data-admin-url="<?= htmlspecialchars(PathConfig::modules('admin/'), ENT_QUOTES, 'UTF-8') ?>"
        data-rh-url="<?= htmlspecialchars(PathConfig::modules('rh/'), ENT_QUOTES, 'UTF-8') ?>"
    ></div>

    <div id="cash-prerequisite-overlay" class="cash-prerequisite-overlay" hidden>
        <section class="cash-prerequisite-card" role="region" aria-labelledby="cash-prerequisite-title" aria-live="polite">
            <span class="cash-prerequisite-icon" aria-hidden="true"><i class="bi bi-safe2"></i></span>
            <h2 id="cash-prerequisite-title">Prepare o caixa para começar</h2>
            <p id="cash-prerequisite-message">Abra o caixa e, se necessário, inicie o turno antes de começar os atendimentos.</p>
            <button type="button" class="cash-prerequisite-button" id="cash-prerequisite-open">
                <i class="bi bi-arrow-up-right-square" aria-hidden="true"></i>
                Acessar Caixa e turnos
            </button>
        </section>
    </div>

    <!-- COMANDA HORIZONTAL - NOVA POSIÇÃO -->
    <div class="comanda-horizontal">
        <div class="comanda-info-horizontal">
            <span class="comanda-numero" id="numero-comanda">--</span>
            <span class="cash-navigation-toggle-slot" id="cash-navigation-toggle-slot"></span>
            <button type="button" class="btn btn-orders" id="toggle-open-orders" aria-expanded="false" aria-controls="open-orders-panel">
                <i class="bi bi-list-ul" aria-hidden="true"></i> Comandas
            </button>
            <a class="btn btn-orders" href="<?= htmlspecialchars(PathConfig::modules('caixa/pedidos_delivery.php'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="bi bi-bicycle" aria-hidden="true"></i> Pedidos delivery
            </a>
            <?php if ($usar_mapa_mesas_caixa): ?>
            <button type="button" class="btn btn-orders" id="toggle-mesas-map" aria-expanded="false" aria-controls="mapas-mesas-panel">
                <i class="bi bi-grid-3x3-gap" aria-hidden="true"></i> Mesas
            </button>
            <?php endif; ?>
            <button class="btn btn-primary" id="btn-nova-comanda-topo" onclick="novaComanda()"><i class="bi bi-plus-circle" aria-hidden="true"></i> Nova comanda</button>
            <span id="contexto-comanda" class="cash-order-context" aria-live="polite"></span>
        </div>
        
        <div class="itens-comanda-horizontal" id="itens-comanda">
            <div class="empty-comanda">Selecione uma comanda para iniciar</div>
        </div>

        <div id="open-orders-backdrop" class="open-orders-backdrop" hidden></div>
        <aside id="open-orders-panel" class="open-orders-panel" role="dialog" aria-modal="true" aria-label="Comandas abertas" aria-hidden="true" inert>
            <div class="open-orders-heading">
                <div>
                    <p class="waiter-eyebrow">ATENDIMENTOS</p>
                    <h2>Comandas abertas</h2>
                </div>
                <button type="button" id="close-open-orders" class="open-orders-close" aria-label="Fechar lista de comandas">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </div>
            <label class="open-orders-search" for="search-open-orders">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input id="search-open-orders" type="search" placeholder="Cliente ou mesa..." autocomplete="off">
            </label>
            <button type="button" class="cash-button cash-button--primary open-orders-new" onclick="novaComanda()">
                <i class="bi bi-plus-circle" aria-hidden="true"></i> Nova comanda
            </button>
            <div id="open-orders-list" class="open-orders-list" aria-live="polite">
                <p class="open-orders-empty">Carregando comandas...</p>
            </div>
        </aside>

        <?php if ($usar_mapa_mesas_caixa): ?>
        <div id="mapas-mesas-backdrop" class="open-orders-backdrop" hidden></div>
        <aside id="mapas-mesas-panel" class="open-orders-panel mesas-map-panel" role="dialog" aria-modal="true" aria-label="Mapa de mesas" aria-hidden="true" inert>
            <div class="open-orders-heading">
                <div>
                    <p class="waiter-eyebrow">ATENDIMENTO</p>
                    <h2>Mapa de mesas</h2>
                </div>
                <div class="mesas-map-actions">
                    <button type="button" id="refresh-mesas-map" class="open-orders-close" aria-label="Atualizar mapa de mesas">
                        <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
                    </button>
                    <button type="button" id="close-mesas-map" class="open-orders-close" aria-label="Fechar mapa de mesas">
                        <i class="bi bi-x-lg" aria-hidden="true"></i>
                    </button>
                </div>
            </div>
            <p class="open-orders-empty">Selecione uma mesa livre para abrir uma comanda. Se estiver ocupada, abra a comanda existente.</p>
            <div class="mapa-canvas-caixa" id="mapaCanvasCaixa" aria-live="polite"></div>
        </aside>
        <?php endif; ?>

        <?php if ($usar_mapa_mesas_caixa): ?>
        <div id="mesaNomeCaixaDialog" class="cash-modal" role="dialog" aria-modal="true" aria-labelledby="mesaNomeCaixaTitle" aria-hidden="true" style="display: none;">
            <form id="mesaNomeCaixaForm" class="cash-modal-card cash-modal-card--mesa-name">
                <h2 id="mesaNomeCaixaTitle" class="cash-modal-title"><i class="bi bi-person-vcard" aria-hidden="true"></i> Identificar comanda</h2>
                <p class="cash-modal-description">Informe o nome do cliente para abrir a comanda nesta mesa.</p>
                <label for="mesaNomeCaixaInput" class="cash-field-label">Nome do cliente</label>
                <input id="mesaNomeCaixaInput" class="cash-field-input cash-field-input--client-name" name="cliente_nome" type="text" maxlength="120" autocomplete="name" required placeholder="Ex.: Maria Silva">
                <p id="mesaNomeCaixaErro" class="cash-form-error" role="alert" hidden></p>
                <div class="cash-modal-actions cash-modal-actions--mesa-name">
                    <button id="mesaNomeCaixaCancelar" type="button" class="cash-button cash-button--secondary">Cancelar</button>
                    <button id="mesaNomeCaixaConfirmar" type="submit" class="cash-button cash-button--primary">Abrir comanda</button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <div class="botoes-comanda">
            <span class="total-comanda" id="total-comanda">
                R$ 0,00
            </span>
            <button class="btn btn-success" onclick="finalizarComanda()" id="btn-finalizar" disabled <?= currentUserRole() !== 'admin' && $paymentMode === 'table' ? 'hidden' : '' ?>>
                <i class="bi bi-check2-circle" aria-hidden="true"></i> Finalizar venda
            </button>
            <button type="button" class="btn btn-outline-secondary" id="btn-preparar-producao" disabled>
                <i class="bi bi-printer" aria-hidden="true"></i> Tickets de produção
            </button>
            <?php if (currentUserRole() !== 'admin' && $paymentMode === 'table'): ?>
            <span class="text-muted small">Esta configuração exige que o garçom receba o pagamento na mesa.</span>
            <?php endif; ?>
            <button type="button" class="btn btn-outline-primary" id="btn-transferir-titular" hidden>
                <i class="bi bi-person-up" aria-hidden="true"></i> Titular
            </button>
        </div>
        <div id="tickets-producao-caixa" class="d-flex flex-wrap gap-2 mt-2" hidden aria-live="polite"></div>
    </div>
    <!-- CONTEÚDO PRINCIPAL - MAIS ESPAÇO PARA PRODUTOS -->
    <div class="conteudo-principal">
        <details id="cash-operations" class="cash-operations" role="region" aria-label="Caixa e turnos">
            <summary>
                Caixa e turnos
            </summary>
            <div class="cash-operations-content">
                <div class="cash-operations-heading">
                    <strong><i class="bi bi-safe2" aria-hidden="true"></i> Caixa e turnos</strong>
                    <span class="cash-operations-hint" id="cash-operations-status" aria-live="polite">Consultando turno...</span>
                </div>
                <section id="fechamento-caixa-panel" class="cash-close-panel" aria-labelledby="fechamento-caixa-title">
                    <div class="cash-close-copy">
                        <h2 id="fechamento-caixa-title"><i class="bi bi-safe2" aria-hidden="true"></i> Caixa e conferência</h2>
                        <p id="fechamento-caixa-status" aria-live="polite">Consultando caixa...</p>
                        <p id="fechamento-caixa-resumo" class="cash-close-summary"></p>
                        <ul id="fechamento-caixa-movimentos" class="cash-close-movements" aria-label="Movimentações recentes do caixa"></ul>
                        <section id="fechamento-caixa-ultima-conferencia" class="cash-close-history" hidden aria-label="Resumo do último fechamento">
                            <h3>Última conferência</h3>
                            <div id="fechamento-caixa-ultima-conferencia-linhas"></div>
                            <p id="fechamento-caixa-ultima-observacao"></p>
                            <button type="button" class="cash-button cash-button--secondary" id="btn-imprimir-fechamento">Imprimir / Salvar PDF</button>
                        </section>
                    </div>
                    <div class="cash-close-actions">
                        <button type="button" class="cash-button cash-button--primary" id="btn-abrir-caixa" hidden>Abrir caixa</button>
                        <button type="button" class="cash-button cash-button--secondary" id="btn-movimento-caixa" hidden>Registrar movimento</button>
                        <button type="button" class="cash-button cash-button--danger" id="btn-fechar-caixa" hidden>Conferir e fechar</button>
                    </div>
                </section>

                <div id="turno-caixa-panel" class="alert alert-info mb-0 flex-wrap align-items-center cash-shift-panel" hidden>
                    <strong>Rateio GLOBAL:</strong>
                    <span id="turno-caixa-status">Carregando turno...</span>
                    <span id="turno-caixa-participantes" class="small"></span>
                    <button type="button" class="btn btn-sm btn-success ms-auto" id="btn-abrir-turno" hidden>Abrir turno</button>
                    <button type="button" class="btn btn-sm btn-outline-danger ms-auto" id="btn-fechar-turno" hidden>Fechar turno e distribuir</button>
                </div>
            </div>
        </details>

        <div id="modalExcecaoTurno" class="cash-modal" role="dialog" aria-modal="true" aria-labelledby="modalExcecaoTurnoTitulo" aria-hidden="true" style="display: none;">
            <div class="cash-modal-card">
                <h2 class="cash-modal-title" id="modalExcecaoTurnoTitulo">Abrir turno fora do horário</h2>
                <p class="cash-modal-description">O horário atual não corresponde a nenhum turno configurado. Informe o motivo para registrar esta exceção.</p>
                <label class="cash-field-label" for="justificativaExcecaoTurno">Justificativa</label>
                <textarea class="cash-field-input" id="justificativaExcecaoTurno" maxlength="500" rows="3" required></textarea>
                <div class="cash-modal-actions">
                    <button type="button" class="cash-button cash-button--secondary" data-close-cash-modal="modalExcecaoTurno">Cancelar</button>
                    <button type="button" class="cash-button cash-button--primary" id="confirmarExcecaoTurno">Abrir turno</button>
                </div>
            </div>
        </div>

        <div class="filtros-container">
            <label class="cash-filter-search" for="search-produto">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input type="text" id="search-produto" class="search-input" placeholder="Buscar produto...">
            </label>
            <label class="cash-filter-category" for="filtro-categoria">
                <i class="bi bi-funnel" aria-hidden="true"></i>
                <select id="filtro-categoria" class="categoria-filtro">
                <option value="">Todas categorias</option>
                <?php foreach($categorias as $categoria): ?>
                <option value="<?= $categoria['id'] ?>"><?= htmlspecialchars($categoria['nome']) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <span id="contador-produtos" class="contador-produtos"></span>
        </div>

        <!-- Na parte dos produtos (mantenha tudo igual, só observe o data-categoria) -->
<div class="produtos-scroll-container" id="produtos-container">
    <?php if (!empty($produtos_por_categoria)): ?>
        <?php foreach($produtos_por_categoria as $categoria_id => $categoria_data): ?>
        <div class="categoria-produtos" data-categoria="<?= $categoria_id ?>">
            <!-- O título da categoria será escondido pelo CSS -->
            <div class="categoria-titulo" style="display: none;">
                <?= htmlspecialchars($categoria_data['categoria_nome']) ?>
                <span class="contador-categoria">(<?= count($categoria_data['produtos']) ?>)</span>
            </div>
            <div class="produtos-grid pos-grid">
                <?php foreach($categoria_data['produtos'] as $produto): ?>
                <?php
                    $imagemProduto = menuResolveImageSource(
                        $produto['imagem'] ?? '',
                        $produto['imagem_url'] ?? '',
                        __DIR__ . '/../../../public/images/menu',
                        $base_path . '../public/images/menu/'
                    );
                ?>
                <div class="produto-card<?= $imagemProduto === ($base_path . '../public/images/menu/default.png') ? ' produto-card--sem-imagem' : '' ?>"
                     data-produto-id="<?= $produto['id'] ?>"
                     data-produto-nome="<?= htmlspecialchars($produto['nome']) ?>"
                     data-produto-preco="<?= $produto['preco'] ?>"
                     data-produto-categoria="<?= $categoria_id ?>" 
                     data-produto-estoque="<?= $produto['estoque_atual'] ?>"
                     role="button"
                     tabindex="0"
                     aria-label="Adicionar <?= htmlspecialchars($produto['nome'], ENT_QUOTES, 'UTF-8') ?> à comanda"
                     onclick="adicionarProduto(<?= (int) $produto['id'] ?>, <?= htmlspecialchars(json_encode($produto['nome'], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8') ?>, <?= json_encode((float) $produto['preco']) ?>)"
                     onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();this.click();}">
                    <div class="produto-visual">
                        <img
                            class="produto-imagem"
                            src="<?= htmlspecialchars($imagemProduto, ENT_QUOTES, 'UTF-8') ?>"
                            alt=""
                            loading="lazy"
                            onerror="this.onerror=null;this.src='<?= htmlspecialchars($base_path . '../public/images/menu/default.png', ENT_QUOTES, 'UTF-8') ?>'"
                        >
                        <span class="produto-image-placeholder" aria-hidden="true">
                            <i class="bi bi-image"></i>
                            <span>Sem imagem</span>
                        </span>
                    </div>
                    <div class="produto-card-info">
                        <div class="produto-nome"><?= htmlspecialchars($produto['nome']) ?></div>
                        <div class="produto-card-meta">
                            <div class="produto-preco">R$ <?= number_format($produto['preco'], 2, ',', '.') ?></div>
                            <div class="produto-estoque <?= $produto['estoque_atual'] <= $produto['estoque_minimo'] ? 'estoque-baixo' : '' ?>">
                                Est: <?= $produto['estoque_atual'] ?>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    <?php else: ?>
        <div style="text-align: center; padding: 40px; color: #7f8c8d;">
            <h3>Nenhum produto cadastrado</h3>
            <p>Cadastre produtos no sistema primeiro</p>
        </div>
    <?php endif; ?>
</div>
        <!-- JavaScript -->
    <script>
          // Passar variáveis PHP para JavaScript - VERIFICAR SE JÁ EXISTE
    window.appConfig = Object.assign({
            comandaAtualId: null,
            basePath: <?= json_encode($base_path) ?>,
            apiBase: <?= json_encode(rtrim(PathConfig::api(), '/') . '/') ?>,
            createOrderUrl: <?= json_encode(PathConfig::modules('caixa/criar_comanda.php')) ?>,
            openOrdersUrl: <?= json_encode(PathConfig::api('comandas_abertas.php')) ?>,
            mapaMesasUrl: <?= json_encode(PathConfig::api('mapa_mesas.php')) ?>,
            novaComandaUrl: <?= json_encode(PathConfig::api('nova_comanda.php')) ?>,
            usarMapaMesas: <?= $usar_mapa_mesas_caixa ? 'true' : 'false' ?>,
            erroConfigMapaMesas: <?= $erro_config_mapa_mesas_caixa ? 'true' : 'false' ?>,
            tipDistributionMode: <?= json_encode($tip_mode_caixa) ?>,
            tipTeamRate: <?= json_encode($tip_rate_equipe_caixa) ?>,
            tipEnabled: <?= $tip_enabled_caixa ? 'true' : 'false' ?>,
            paymentMode: <?= json_encode($paymentMode) ?>,
            cashierCsrfToken: <?= json_encode($_SESSION['csrf_cashier']) ?>
        }, window.appConfig || {});
    </script>   

        <!-- Modal para definir se a nova comanda será aberta pelo caixa ou por um garçom. -->
    <div id="modalGarcom" class="cash-modal" role="dialog" aria-modal="true" aria-labelledby="modalGarcomTitle" aria-hidden="true" style="display: none;">
        <div class="cash-modal-card">
            <h2 id="modalGarcomTitle" class="cash-modal-title"><i class="bi bi-person-badge" aria-hidden="true"></i> Como identificar a comanda?</h2>
            <p class="cash-modal-description">Este vínculo não define comissão. Cada item será atribuído ao garçom autenticado que o lançar.</p>
            
            <div id="gridGarcons" class="cash-waiter-grid">
                <button type="button" class="btn-garcom btn-caixa" id="btnAbrirComandaCaixa">
                    <span class="cash-waiter-code"><i class="bi bi-cash-register" aria-hidden="true"></i> Caixa</span>
                    <span class="cash-waiter-name">Abrir comanda manual</span>
                </button>
                <?php if (!empty($garcons)): ?>
                    <?php foreach($garcons as $garcom): ?>
                    <button type="button" class="btn-garcom" data-garcom="<?= htmlspecialchars((string) $garcom['codigo'], ENT_QUOTES, 'UTF-8') ?>" data-garcom-name="<?= htmlspecialchars($garcom['nome'], ENT_QUOTES, 'UTF-8') ?>" aria-pressed="false">
                        <span class="cash-waiter-code"><?= htmlspecialchars($garcom['codigo']) ?></span>
                        <span class="cash-waiter-name"><?= htmlspecialchars($garcom['nome']) ?></span>
                    </button>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="cash-waiter-empty">
                        <p>Nenhum garçom cadastrado</p>
                        <button type="button" class="cash-button cash-button--secondary" onclick="fecharModalGarcom()">
                            <i class="bi bi-x-circle" aria-hidden="true"></i>
                            Fechar
                        </button>
                    </div>

                <?php endif; ?>
            </div>

            <div class="cash-modal-actions">
                <button type="button" class="cash-button cash-button--secondary" onclick="fecharModalGarcom()">
                    <i class="bi bi-x-circle" aria-hidden="true"></i>
                    Cancelar
                </button>
            </div>
        </div>
    </div>

    <div id="modalTransferirTitular" class="cash-modal" role="dialog" aria-modal="true" aria-labelledby="modalTransferirTitularTitle" aria-hidden="true" style="display: none;">
        <div class="cash-modal-card">
            <h2 id="modalTransferirTitularTitle" class="cash-modal-title"><i class="bi bi-person-up" aria-hidden="true"></i> Transferir titular da comanda</h2>
            <p class="cash-modal-description">A transferência será registrada no histórico da comanda.</p>
            <label for="novoTitularComanda" class="form-label">Novo titular</label>
            <select id="novoTitularComanda" class="form-select"></select>
            <label for="motivoTransferenciaTitular" class="form-label mt-3">Motivo (opcional)</label>
            <input id="motivoTransferenciaTitular" class="form-control" maxlength="255">
            <div class="cash-modal-actions">
                <button type="button" class="btn btn-outline-secondary" id="cancelarTransferenciaTitular">Cancelar</button>
                <button type="button" class="btn btn-primary" id="confirmarTransferenciaTitular">Transferir</button>
            </div>
        </div>
    </div>

    <!-- MODAL COMPROVANTE -->
    <div id="modalComprovante" class="cash-modal" role="dialog" aria-modal="true" aria-labelledby="modalComprovanteTitle" aria-hidden="true" style="display: none;">
        <div class="cash-modal-card cash-modal-card--receipt">
            <h2 id="modalComprovanteTitle" class="cash-modal-title"><i class="bi bi-check-circle" aria-hidden="true"></i> Venda finalizada</h2>
            <p id="totalVenda" class="cash-modal-total">Total: <strong>R$ 0,00</strong></p>
            <p class="cash-modal-description">Deseja imprimir o comprovante?</p>
            
            <div class="cash-modal-actions cash-modal-actions--center">
                <button id="btnImprimirComprovante" class="cash-button cash-button--primary">
                    <i class="bi bi-printer" aria-hidden="true"></i>
                    Imprimir
                </button>
                <button id="btnPularImpressao" class="cash-button cash-button--secondary">
                    <i class="bi bi-check2" aria-hidden="true"></i>
                    Não imprimir
                </button>
            </div>
        </div>
    </div>

    <div id="modalAbrirCaixa" class="cash-modal" role="dialog" aria-modal="true" aria-labelledby="modalAbrirCaixaTitle" aria-hidden="true" style="display: none;">
        <form id="formAbrirCaixa" class="cash-modal-card">
            <h2 id="modalAbrirCaixaTitle" class="cash-modal-title"><i class="bi bi-safe2" aria-hidden="true"></i> Abrir caixa</h2>
            <p class="cash-modal-description">Informe o fundo de troco contado no início deste caixa.</p>
            <label class="cash-field-label" for="fundoInicialCaixa">Fundo inicial (R$)</label>
            <input id="fundoInicialCaixa" class="cash-field-input" type="number" min="0" max="99999999.99" step="0.01" value="0.00" required>
            <div class="cash-modal-actions">
                <button type="button" class="cash-button cash-button--secondary" data-close-cash-modal="modalAbrirCaixa">Cancelar</button>
                <button type="submit" class="cash-button cash-button--primary">Abrir caixa</button>
            </div>
        </form>
    </div>

    <div id="modalMovimentoCaixa" class="cash-modal" role="dialog" aria-modal="true" aria-labelledby="modalMovimentoCaixaTitle" aria-hidden="true" style="display: none;">
        <form id="formMovimentoCaixa" class="cash-modal-card">
            <h2 id="modalMovimentoCaixaTitle" class="cash-modal-title"><i class="bi bi-arrow-left-right" aria-hidden="true"></i> Movimento de caixa</h2>
            <p class="cash-modal-description">Toda entrada ou retirada exige valor e motivo para auditoria.</p>
            <label class="cash-field-label" for="tipoMovimentoCaixa">Tipo</label>
            <select id="tipoMovimentoCaixa" class="cash-field-input" required>
                <option value="entrada">Entrada de dinheiro</option>
                <option value="suprimento">Suprimento de troco</option>
                <option value="sangria">Sangria</option>
                <option value="retirada">Retirada</option>
                <option value="reembolso">Reembolso em dinheiro</option>
            </select>
            <label class="cash-field-label" for="valorMovimentoCaixa">Valor (R$)</label>
            <input id="valorMovimentoCaixa" class="cash-field-input" type="number" min="0.01" max="99999999.99" step="0.01" required>
            <label class="cash-field-label" for="motivoMovimentoCaixa">Motivo</label>
            <input id="motivoMovimentoCaixa" class="cash-field-input" type="text" maxlength="255" required>
            <div class="cash-modal-actions">
                <button type="button" class="cash-button cash-button--secondary" data-close-cash-modal="modalMovimentoCaixa">Cancelar</button>
                <button type="submit" class="cash-button cash-button--primary">Registrar movimento</button>
            </div>
        </form>
    </div>

    <div id="modalFecharCaixa" class="cash-modal" role="dialog" aria-modal="true" aria-labelledby="modalFecharCaixaTitle" aria-hidden="true" style="display: none;">
        <form id="formFecharCaixa" class="cash-modal-card cash-modal-card--cash-close">
            <h2 id="modalFecharCaixaTitle" class="cash-modal-title"><i class="bi bi-clipboard-check" aria-hidden="true"></i> Conferir e fechar caixa</h2>
            <p class="cash-modal-description">Confira o valor esperado com o dinheiro e os relatórios dos meios eletrônicos. O esperado fica oculto até a conferência.</p>
            <div id="fechamento-formas" class="cash-reconciliation-list"></div>
            <div id="fechamento-caixa-preview" class="cash-reconciliation-preview" hidden></div>
            <label class="cash-field-label" for="observacaoFechamentoCaixa">Justificativa da sobra/falta (obrigatória se houver diferença)</label>
            <textarea id="observacaoFechamentoCaixa" class="cash-field-input" rows="3" maxlength="500"></textarea>
            <p id="fechamento-caixa-diferenca" class="cash-close-difference" aria-live="polite"></p>
            <div class="cash-modal-actions">
                <button type="button" class="cash-button cash-button--secondary" data-close-cash-modal="modalFecharCaixa">Cancelar</button>
                <button type="button" class="cash-button cash-button--primary" id="btn-calcular-fechamento">Calcular diferença</button>
                <button type="submit" class="cash-button cash-button--danger" id="btn-confirmar-fechamento" hidden>Confirmar fechamento</button>
            </div>
        </form>
    </div>

    <div id="modalPagamentoComanda" class="cash-modal" role="dialog" aria-modal="true" aria-labelledby="modalPagamentoTitle" aria-hidden="true" style="display: none;">
        <form id="formPagamentoComanda" class="cash-modal-card">
            <h2 id="modalPagamentoTitle" class="cash-modal-title"><i class="bi bi-credit-card" aria-hidden="true"></i> Receber pagamento</h2>
            <p id="totalPagamentoComanda" class="cash-modal-total"></p>
            <p class="cash-modal-description">Divida o valor entre as formas utilizadas. A soma deve corresponder ao total, incluindo a taxa de serviço.</p>
            <div id="pagamento-comanda-linhas" class="cash-payment-list"></div>
            <button type="button" id="btnAdicionarFormaPagamento" class="cash-button cash-button--secondary">Adicionar forma de pagamento</button>
            <p id="pagamento-comanda-soma" class="cash-close-difference" aria-live="polite"></p>
            <div class="cash-modal-actions">
                <button type="button" class="cash-button cash-button--secondary" data-close-cash-modal="modalPagamentoComanda">Cancelar</button>
                <button type="submit" class="cash-button cash-button--primary">Confirmar pagamento</button>
            </div>
        </form>
    </div>

    <!-- JavaScript do Modal -->
    <script>
        // Variável global para armazenar o garçom selecionado
        let garcomSelecionado = null;
        let garcomNomeSelecionado = null;

        function notificarCaixa(mensagem, tipo) {
            if (window.caixaSystem && typeof window.caixaSystem.mostrarToast === 'function') {
                window.caixaSystem.mostrarToast(mensagem, tipo);
                return;
            }
            alert(mensagem);
        }

        function abrirModalGarcom() {
            const modal = document.getElementById('modalGarcom');
            modal.style.display = 'flex';
            modal.setAttribute('aria-hidden', 'false');
            garcomSelecionado = null;
            garcomNomeSelecionado = null;
            // Resetar seleção visual
            document.querySelectorAll('.btn-garcom').forEach(btn => {
                btn.classList.remove('is-selected');
                btn.setAttribute('aria-pressed', 'false');
            });
        }

        function fecharModalGarcom() {
            const modal = document.getElementById('modalGarcom');
            modal.style.display = 'none';
            modal.setAttribute('aria-hidden', 'true');
            garcomSelecionado = null;
            garcomNomeSelecionado = null;
        }

        function selecionarGarcom(codigo, nome) {
            garcomSelecionado = codigo;
            garcomNomeSelecionado = nome;
            
            // Efeito visual de seleção
            document.querySelectorAll('.btn-garcom').forEach(btn => {
                const selecionado = btn.getAttribute('data-garcom') === codigo;
                btn.classList.toggle('is-selected', selecionado);
                btn.setAttribute('aria-pressed', String(selecionado));
            });
            
            // Criar comanda automaticamente após 300ms (feedback visual)
            setTimeout(() => {
                criarComandaComGarcom();
            }, 300);
        }

        document.getElementById('gridGarcons').addEventListener('click', function(event) {
            const button = event.target.closest('.btn-garcom');
            if (button && button.dataset.garcom) {
                selecionarGarcom(button.dataset.garcom, button.dataset.garcomName);
            }
        });

        document.getElementById('btnAbrirComandaCaixa').addEventListener('click', criarComandaCaixa);

        async function criarComandaCaixa(event) {
            const button = event.currentTarget;
            if (button.disabled) return;
            if (!window.caixaSystem || typeof window.caixaSystem.atualizarUIComanda !== 'function') {
                notificarCaixa('O caixa ainda está carregando. Tente novamente.', 'warning');
                return;
            }
            button.disabled = true;
            try {
                const response = await fetch(window.appConfig.apiBase + 'nova_comanda.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' }
                });
                const data = await response.json();
                if (!response.ok || !data.success || !data.comanda_id) {
                    throw new Error(data.message || 'Não foi possível abrir uma comanda pelo caixa.');
                }

                window.caixaSystem.comandaAtual = { id: Number(data.comanda_id) };
                window.caixaSystem.itensComanda = [];
                window.caixaSystem.totalComanda = 0;
                window.caixaSystem.taxaGorjeta = 0;
                window.caixaSystem.totalAPagar = 0;
                window.caixaSystem.atualizarUIComanda();
                if (window.comandasAbertasUI) window.comandasAbertasUI.load();
                fecharModalGarcom();
                notificarCaixa(data.message || 'Comanda aberta pelo caixa.', 'success');
            } catch (error) {
                console.error('Erro ao abrir comanda pelo caixa:', error);
                notificarCaixa(error.message || 'Não foi possível abrir uma comanda pelo caixa.', 'error');
            } finally {
                button.disabled = false;
            }
        }

        async function criarComandaComGarcom() {
            if (!garcomSelecionado) {
                notificarCaixa('Selecione um garçom para continuar.', 'warning');
                return;
            }
            
            try {
                // Fazer requisição direta
                const response = await fetch(window.appConfig.createOrderUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({
                        garcom: garcomSelecionado
                    })
                });
                
                const data = await response.json();
                
                if (data.success) {
                    // Atualizar CaixaSystem se disponível
                    if (window.caixaSystem) {
                        window.caixaSystem.comandaAtual = { id: data.comanda_id };
                        window.caixaSystem.itensComanda = [];
                        window.caixaSystem.totalComanda = 0;
                        window.caixaSystem.taxaGorjeta = 0;
                        window.caixaSystem.totalAPagar = 0;
                        window.caixaSystem.atualizarUIComanda();
                    }
                    if (window.comandasAbertasUI) {
                        window.comandasAbertasUI.load();
                    }
                    
                    fecharModalGarcom();
                    
                    // Mostrar toast se disponível
                    if (window.caixaSystem && typeof window.caixaSystem.mostrarToast === 'function') {
                        window.caixaSystem.mostrarToast(data.message, 'success');
                    }
                } else {
                    throw new Error(data.message || 'Erro ao criar comanda');
                }
            } catch (error) {
                console.error('Erro ao criar comanda:', error);
                notificarCaixa('Erro ao criar comanda: ' + error.message, 'error');
                fecharModalGarcom();
            }
        }

        // Função novaComanda (chamada pelo botão)
        function novaComanda() {
            if (window.comandasAbertasUI) {
                window.comandasAbertasUI.close();
            }

            if (window.appConfig && window.appConfig.erroConfigMapaMesas) {
                notificarCaixa('Não foi possível carregar a configuração do atendimento. Avise o administrador antes de abrir comandas.', 'error');
                return;
            }

            if (window.caixaSystem && window.caixaSystem.comandaAtual) {
                if (!confirm('A comanda atual continuará aberta. Deseja iniciar outra comanda?')) return;
            }

            if (window.appConfig && window.appConfig.usarMapaMesas) {
                if (!window.mapaMesasCaixaUI) {
                    notificarCaixa('O mapa de mesas está ativo, mas não foi possível carregá-lo. Atualize a página ou avise o administrador.', 'error');
                    return;
                }
                window.mapaMesasCaixaUI.open();
                return;
            }

            abrirModalGarcom();
        }
    </script>

    <script>
        // Wrapper global para compatibilidade com os elementos inline do template
        // Chamado pelos onclick nos cards: adicionarProduto(produtoId, nome, preco)
        function adicionarProduto(produtoId, nome, preco) {
            if (window.caixaSystem && typeof window.caixaSystem.adicionarItem === 'function') {
                // O CaixaSystem exige uma comanda selecionada antes de adicionar itens.
                window.caixaSystem.adicionarItem(produtoId, 1);
                return;
            }

            // Fallback (CaixaSystem ainda não carregou)
            console.warn('CaixaSystem ainda não pronto. Tente novamente em alguns momentos.');
        }

        // Delegar chamadas de busca pra CaixaSystem se existir
        function filtrarProdutos() {
            const el = document.getElementById('search-produto') || document.getElementById('busca-produto');
            const termo = el ? el.value : '';
            if (window.caixaSystem && typeof window.caixaSystem.filtrarProdutos === 'function') {
                window.caixaSystem.filtrarProdutos(termo);
            }
        }

        // Delegar finalização de comanda pro CaixaSystem
        function finalizarComanda() {
            if (window.caixaSystem && typeof window.caixaSystem.finalizarComanda === 'function') {
                window.caixaSystem.finalizarComanda();
            } else {
                notificarCaixa('O caixa ainda está carregando. Tente novamente em alguns instantes.', 'warning');
            }
        }

        // Delegar cancelamento de comanda pro CaixaSystem
        function cancelarComanda() {
            if (window.caixaSystem && typeof window.caixaSystem.cancelarComanda === 'function') {
                window.caixaSystem.cancelarComanda();
            }
        }
    </script>

    <!-- Script de impressão -->
<script src="<?= htmlspecialchars(PathConfig::modules('caixa/impressao-service.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars(PathConfig::modules('caixa/producao-impressao.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= filemtime(__DIR__ . '/producao-impressao.js') ?>"></script>

<script>
// Teste de compatibilidade Web USB
document.addEventListener('DOMContentLoaded', function() {
    if (navigator.usb) {
        console.log('Web USB API suportada');
        // Opcional: mostrar status da impressora
        const statusElement = document.createElement('div');
        statusElement.style.cssText = 'position: fixed; bottom: 10px; right: 10px; background: #f8f9fa; padding: 5px 10px; border-radius: 4px; font-size: 0.8rem; border: 1px solid #dee2e6;';
        statusElement.textContent = 'Web USB disponível';
        document.body.appendChild(statusElement);
    } else {
        console.warn('Web USB não suportada');
    }
});
</script>

    <script src="<?= htmlspecialchars(PathConfig::modules('caixa/caixa.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= time() ?>"></script>
    <script src="<?= htmlspecialchars(PathConfig::modules('caixa/comandas-abertas.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= filemtime(__DIR__ . '/comandas-abertas.js') ?>"></script>

    <?php if (!empty($usar_mapa_mesas_caixa)): ?>
    <style>
        #mesaNomeCaixaDialog { z-index: 1100; }
        .mesas-map-panel { width: min(760px, 100vw); }
        .mesas-map-actions { display: flex; gap: 8px; }
        .mesas-map-panel .mapa-canvas-caixa { position: relative; flex: 1; width: 100%; min-width: 0; min-height: 300px; background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 6px; overflow: auto; }
        .mesa-btn-caixa { position: absolute; width: 68px; height: 68px; border-radius: 8px; border: 2px solid; cursor: pointer; display: flex; flex-direction: column; align-items: center; justify-content: center; font-weight: 700; font-size: 0.8rem; transition: transform .15s; background: white; }
        .mesa-btn-caixa:hover { transform: scale(1.07); }
        .mesa-btn-caixa.livre   { border-color: #27ae60; color: #27ae60; }
        .mesa-btn-caixa.ocupada { border-color: #e74c3c; color: #e74c3c; background: #fef2f2; }
        .mesa-btn-caixa small { font-size: 0.6rem; font-weight: 400; }
        @media (max-width: 700px) {
            .mesas-map-panel { width: min(100vw, 760px); padding: 18px; }
        }
    </style>
    <script>
    (function() {
        const canvas = document.getElementById('mapaCanvasCaixa');
        const panel = document.getElementById('mapas-mesas-panel');
        const backdrop = document.getElementById('mapas-mesas-backdrop');
        const toggle = document.getElementById('toggle-mesas-map');
        const close = document.getElementById('close-mesas-map');
        const refresh = document.getElementById('refresh-mesas-map');
        const cfg = window.appConfig;
        if (!canvas || !panel || !backdrop || !toggle || !close || !refresh) return;
        const nameDialog = document.getElementById('mesaNomeCaixaDialog');
        const nameForm = document.getElementById('mesaNomeCaixaForm');
        const nameInput = document.getElementById('mesaNomeCaixaInput');
        const nameError = document.getElementById('mesaNomeCaixaErro');
        const nameConfirm = document.getElementById('mesaNomeCaixaConfirmar');
        const nameCancel = document.getElementById('mesaNomeCaixaCancelar');
        let mesaParaAbrir = null;
        let mesaAcionadora = null;

        function fecharMapaCaixa(returnFocus = true) {
            panel.classList.remove('is-open');
            panel.setAttribute('aria-hidden', 'true');
            panel.inert = true;
            backdrop.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
            if (returnFocus) toggle.focus();
        }

        function abrirMapaCaixa() {
            if (window.comandasAbertasUI) window.comandasAbertasUI.close();
            panel.classList.add('is-open');
            panel.setAttribute('aria-hidden', 'false');
            panel.inert = false;
            backdrop.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
            close.focus();
            carregarMapaCaixa();
        }

        async function carregarMapaCaixa() {
            try {
                const r = await fetch(cfg.mapaMesasUrl);
                const d = await r.json();
                if (!r.ok || !d.success) {
                    throw new Error(d.message || 'Não foi possível carregar o mapa de mesas.');
                }
                canvas.replaceChildren();
                canvas.style.minWidth = '0';
                canvas.style.height = 'auto';
                if (d.mesas.length === 0) {
                    const empty = document.createElement('p');
                    empty.setAttribute('role', 'status');
                    empty.textContent = 'Nenhuma mesa ativa cadastrada.';
                    canvas.appendChild(empty);
                    return;
                }
                let maxX = 0, maxY = 0;
                d.mesas.forEach(m => {
                    const bw = parseInt(m.largura) || 68;
                    const bh = parseInt(m.altura)  || 68;
                    if (m.posicao_x + bw + 10 > maxX) maxX = m.posicao_x + bw + 10;
                    if (m.posicao_y + bh + 10 > maxY) maxY = m.posicao_y + bh + 10;
                });
                const decoracoes = d.decoracoes || [];
                decoracoes.forEach(dec => {
                    const ex = Math.max(dec.x1, dec.x2) + 20;
                    const ey = Math.max(dec.y1, dec.y2) + 20;
                    if (ex > maxX) maxX = ex;
                    if (ey > maxY) maxY = ey;
                });
                const W = Math.max(maxX, 300);
                const H = Math.max(maxY, 200);

                const inner = document.createElement('div');
                inner.style.cssText = `position:relative;width:${W}px;height:${H}px;`;

                const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                svg.setAttribute('width', W); svg.setAttribute('height', H);
                svg.style.cssText = 'position:absolute;top:0;left:0;pointer-events:none;overflow:visible';
                svg.setAttribute('aria-hidden', 'true');
                decoracoes.forEach(dec => {
                    if (dec.tipo === 'linha') {
                        const line = document.createElementNS('http://www.w3.org/2000/svg', 'line');
                        line.setAttribute('x1', dec.x1); line.setAttribute('y1', dec.y1);
                        line.setAttribute('x2', dec.x2); line.setAttribute('y2', dec.y2);
                        line.setAttribute('stroke', dec.cor || '#94a3b8');
                        line.setAttribute('stroke-width', '3');
                        line.setAttribute('stroke-linecap', 'round');
                        svg.appendChild(line);
                    } else if (dec.tipo === 'texto') {
                        const txt = document.createElementNS('http://www.w3.org/2000/svg', 'text');
                        txt.setAttribute('x', dec.x1); txt.setAttribute('y', dec.y1);
                        txt.setAttribute('fill', dec.cor || '#475569');
                        txt.setAttribute('font-size', '14');
                        txt.setAttribute('font-family', 'Segoe UI, sans-serif');
                        txt.setAttribute('font-weight', '600');
                        txt.textContent = dec.texto || '';
                        svg.appendChild(txt);
                    }
                });
                inner.appendChild(svg);

                d.mesas.forEach(m => {
                    const btn = document.createElement('button');
                    const bw = parseInt(m.largura) || 68;
                    const bh = parseInt(m.altura)  || 68;
                    const fmt = m.formato || 'quadrada';
                    const radius = fmt === 'redonda' ? '50%' : fmt === 'retangular' ? '6px' : '8px';
                    btn.type = 'button';
                    btn.className = `mesa-btn-caixa ${m.status_mesa}`;
                    btn.style.cssText = `left:${m.posicao_x}px;top:${m.posicao_y}px;width:${bw}px;height:${bh}px;border-radius:${radius};`;
                    const esc = v => { const s = document.createElement('span'); s.textContent = v ?? ''; return s.innerHTML; };
                    btn.innerHTML = `<span>${esc(m.numero_mesa)}</span><small>${esc(m.ambiente)}</small>`;
                    btn.setAttribute('aria-label', `Mesa ${m.numero_mesa} – ${m.status_mesa}`);
                    btn.addEventListener('click', () => clicarMesaCaixa(m).catch(error =>
                        notificarCaixa(error.message || 'Não foi possível abrir esta mesa.', 'error')
                    ));
                    inner.appendChild(btn);
                });

                canvas.appendChild(inner);
                requestAnimationFrame(() => {
                    const available = canvas.clientWidth || panel.clientWidth || window.innerWidth;
                    const scale = Math.min(1, (available - 16) / W);
                    inner.style.transform = `scale(${scale})`;
                    inner.style.transformOrigin = '0 0';
                    canvas.style.height = Math.ceil(H * scale) + 'px';
                });
            } catch(e) {
                const error = document.createElement('p');
                error.setAttribute('role', 'alert');
                error.textContent = e.message || 'Não foi possível carregar o mapa de mesas.';
                canvas.replaceChildren(error);
            }
        }

        async function clicarMesaCaixa(mesa) {
            if (mesa.status_mesa === 'livre') {
                if (!window.caixaSystem) { alert('Caixa ainda carregando.'); return; }
                if (!nameDialog || !nameForm || !nameInput || !nameConfirm) {
                    notificarCaixa('Não foi possível abrir o campo de identificação da comanda. Atualize a página.', 'error');
                    return;
                }
                mesaParaAbrir = mesa;
                mesaAcionadora = document.activeElement;
                nameInput.value = '';
                nameError.hidden = true;
                nameError.textContent = '';
                nameDialog.style.display = 'flex';
                nameDialog.setAttribute('aria-hidden', 'false');
                nameInput.focus();
            } else {
                // Mesa ocupada: abrir painel de comandas filtrado
                const panel = document.getElementById('open-orders-panel');
                const search = document.getElementById('search-open-orders');
                if (panel && search) {
                    if (window.comandasAbertasUI) await window.comandasAbertasUI.load();
                    search.value = mesa.numero_mesa;
                    search.dispatchEvent(new Event('input'));
                    fecharMapaCaixa(false);
                    if (panel.getAttribute('aria-hidden') === 'true') {
                        document.getElementById('toggle-open-orders')?.click();
                    }
                }
            }
        }

        function fecharDialogoNomeMesa() {
            if (!nameDialog) return;
            nameDialog.style.display = 'none';
            nameDialog.setAttribute('aria-hidden', 'true');
            mesaParaAbrir = null;
            if (mesaAcionadora && typeof mesaAcionadora.focus === 'function') mesaAcionadora.focus();
            mesaAcionadora = null;
        }

        if (nameForm && nameInput && nameError && nameConfirm && nameCancel) {
            nameCancel.addEventListener('click', fecharDialogoNomeMesa);
            nameForm.addEventListener('submit', async event => {
                event.preventDefault();
                const clienteNome = nameInput.value.trim();
                if (!clienteNome) {
                    nameError.textContent = 'Informe o nome do cliente para identificar a comanda.';
                    nameError.hidden = false;
                    nameInput.focus();
                    return;
                }
                if (!mesaParaAbrir || nameConfirm.disabled) return;

                nameConfirm.disabled = true;
                try {
                    const r = await fetch(cfg.novaComandaUrl, {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json'},
                        body: JSON.stringify({ mesa_id: mesaParaAbrir.mesa_id, cliente_nome: clienteNome })
                    });
                    const d = await r.json();
                    if (!r.ok || !d.success) throw new Error(d.message || 'Não foi possível abrir a comanda.');
                    const numeroMesa = mesaParaAbrir.numero_mesa;
                    fecharDialogoNomeMesa();
                    fecharMapaCaixa(false);
                    window.caixaSystem.comandaAtual = { id: Number(d.comanda_id) };
                    window.caixaSystem.itensComanda = [];
                    window.caixaSystem.totalComanda = 0;
                    window.caixaSystem.taxaGorjeta  = 0;
                    window.caixaSystem.totalAPagar  = 0;
                    window.caixaSystem.atualizarUIComanda();
                    const produtosContainer = document.getElementById('produtos-container');
                    if (produtosContainer) produtosContainer.scrollTop = 0;
                    const buscaProdutos = document.getElementById('search-produto');
                    if (buscaProdutos) buscaProdutos.focus();
                    if (window.comandasAbertasUI) window.comandasAbertasUI.load();
                    carregarMapaCaixa();
                    notificarCaixa(`Comanda aberta na mesa ${numeroMesa}.`, 'success');
                } catch (error) {
                    notificarCaixa(error.message || 'Não foi possível abrir a comanda.', 'error');
                    carregarMapaCaixa();
                } finally {
                    nameConfirm.disabled = false;
                }
            });
        }

        toggle.addEventListener('click', abrirMapaCaixa);
        close.addEventListener('click', () => fecharMapaCaixa());
        refresh.addEventListener('click', carregarMapaCaixa);
        backdrop.addEventListener('click', () => fecharMapaCaixa());
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && nameDialog && nameDialog.getAttribute('aria-hidden') === 'false') {
                fecharDialogoNomeMesa();
                return;
            }
            if (event.key === 'Escape' && panel.classList.contains('is-open')) fecharMapaCaixa();
        });

        document.addEventListener('comandaFinalizada', carregarMapaCaixa);
        window.mapaMesasCaixaUI = {
            open: abrirMapaCaixa,
            close: () => fecharMapaCaixa()
        };
        window.setInterval(() => {
            if (panel.classList.contains('is-open')) carregarMapaCaixa();
        }, 15000);
    })();
    </script>
    <?php endif; ?>
    
    <script>
    // Event listeners para modal de comprovante
    document.addEventListener('DOMContentLoaded', function() {
        const btnImprimir = document.getElementById('btnImprimirComprovante');
        const btnPular = document.getElementById('btnPularImpressao');
        
        if (btnImprimir) {
            btnImprimir.addEventListener('click', function() {
                const modal = document.getElementById('modalComprovante');
                const comprovanteId = modal ? modal.dataset.comprovanteId : null;
                
                if (comprovanteId && window.caixaSystem) {
                    window.caixaSystem.imprimirComprovante(comprovanteId);
                }
                
                if (window.caixaSystem) {
                    window.caixaSystem.fecharModalComprovante();
                }
            });
        }
        
        if (btnPular) {
            btnPular.addEventListener('click', function() {
                if (window.caixaSystem) {
                    window.caixaSystem.fecharModalComprovante();
                }
            });
        }
    });
    </script>
    
    <script>
// SISTEMA DE EMERGÊNCIA - Garante funcionamento mesmo com versão antiga
console.log('Verificando serviço de impressão...');

// Aguardar carregamento completo
setTimeout(function() {
    // Se o serviço não existe ou tem métodos USB, substituir
    if (!window.impressaoService || window.impressaoService.conectarImpressora) {
        console.log('Substituindo serviço problemático...');
        
        // Remover serviço antigo
        if (window.impressaoService) {
            delete window.impressaoService;
        }
        
        // Criar serviço novo
        window.impressaoService = {
            imprimirComprovante: function(conteudo) {
                console.log('Imprimindo em modo de emergência.');
                try {
                    const texto = conteudo.replace(/\x1B\[[0-9;]*[A-Za-z]/g, '').replace(/\x0A/g, '\n');
                    const janela = window.open('', '_blank', 'width=400,height=600');
                    if (janela) {
                        janela.document.write('<h3>Ezy Tables</h3><pre>' + texto + '</pre><button onclick="window.print()">Imprimir</button>');
                        janela.document.close();
                    }
                    return Promise.resolve({success: true, message: 'Comprovante aberto!'});
                } catch (error) {
                    return Promise.resolve({success: false, message: 'Erro: ' + error.message});
                }
            }
        };
        
        console.log('Serviço de emergência ativado.');
    } else {
        console.log('Serviço OK.');
    }
}, 1000);
</script>
    <script src="https://cdn.jsdelivr.net/npm/react@18.3.1/umd/react.production.min.js" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/react-dom@18.3.1/umd/react-dom.production.min.js" crossorigin="anonymous"></script>
    <script src="<?= htmlspecialchars(PathConfig::url('js/react-app.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= filemtime(__DIR__ . '/../../js/react-app.js') ?>"></script>
</body>
</html>