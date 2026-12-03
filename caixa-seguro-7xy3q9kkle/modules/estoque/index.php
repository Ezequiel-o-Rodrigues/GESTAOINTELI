<?php
require_once __DIR__ . '/../../includes/permissions.php';
requireModuleAccess('estoque');

require_once '../../config/database.php';
require_once '../../config/auth.php';
require_once '../../includes/functions.php';

if (!isset($_SESSION['usuario_logado']) || $_SESSION['usuario_logado'] !== true) {
    header('Location: ' . PathConfig::url('login.php'));
    exit;
}

if (!isset($_SESSION['csrf_produto'])) {
    $_SESSION['csrf_produto'] = bin2hex(random_bytes(32));
}

$database = new Database();
$db = $database->getConnection();

// Processar ajuste de saldo antes de renderizar a página.
$action = $_POST['action'] ?? '';
if ($action === 'ajustar_saldo') {
    try {
        $csrfToken = (string) ($_POST['csrf_token'] ?? '');
        $produtoId = filter_var($_POST['produto_id'] ?? null, FILTER_VALIDATE_INT);
        $saldoContado = filter_var($_POST['saldo_contado'] ?? null, FILTER_VALIDATE_INT);

        if (!hash_equals($_SESSION['csrf_produto'], $csrfToken)) {
            throw new RuntimeException('A sessão expirou. Atualize a página e tente novamente.');
        }
        if ($produtoId === false || $produtoId < 1 || $saldoContado === false || $saldoContado < 0) {
            throw new InvalidArgumentException('Selecione um produto e informe um saldo contado válido.');
        }

        $db->beginTransaction();
        $stmt = $db->prepare('SELECT id FROM produtos WHERE id = ? AND ativo = 1 FOR UPDATE');
        $stmt->execute([$produtoId]);
        if (!$stmt->fetchColumn()) {
            throw new RuntimeException('O produto selecionado não está disponível.');
        }

        $stmt = $db->prepare('UPDATE produtos SET estoque_atual = ?, updated_at = NOW() WHERE id = ?');
        $stmt->execute([$saldoContado, $produtoId]);
        $db->commit();

        $_SESSION['sucesso'] = 'Saldo atualizado com sucesso.';
        header('Location: index.php');
        exit();
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $_SESSION['erro'] = 'Não foi possível atualizar o saldo: ' . $e->getMessage();
        header('Location: index.php');
        exit();
    }
}

require_once '../../includes/header.php';

// Buscar produtos ativos
$query_produtos = "SELECT p.*, c.nome as categoria_nome 
                   FROM produtos p 
                   JOIN categorias c ON p.categoria_id = c.id 
                   WHERE p.ativo = 1 
                   ORDER BY c.nome, p.nome";
$stmt_produtos = $db->prepare($query_produtos);
$stmt_produtos->execute();
$produtos = $stmt_produtos->fetchAll(PDO::FETCH_ASSOC);

// Buscar todas as categorias
$query_categorias = "SELECT * FROM categorias ORDER BY nome";
$stmt_categorias = $db->prepare($query_categorias);
$stmt_categorias->execute();
$todas_categorias = $stmt_categorias->fetchAll(PDO::FETCH_ASSOC);

// Buscar fornecedores
$query_fornecedores = "SELECT * FROM fornecedores ORDER BY nome";
$stmt_fornecedores = $db->prepare($query_fornecedores);
$stmt_fornecedores->execute();
$fornecedores = $stmt_fornecedores->fetchAll(PDO::FETCH_ASSOC);

// Buscar alertas de estoque
$alertas_criticos = [];
$alertas_aviso = [];
$alertas_count = 0;

foreach ($produtos as $produto) {
    if ($produto['estoque_atual'] <= 0) {
        $alertas_criticos[] = $produto;
        $alertas_count++;
    } elseif ($produto['estoque_atual'] <= $produto['estoque_minimo']) {
        $alertas_aviso[] = $produto;
        $alertas_count++;
    }
}

$stockReactProducts = array_map(static function ($produto) {
    return [
        'id' => (int) $produto['id'],
        'nome' => (string) $produto['nome'],
        'categoria_id' => (int) $produto['categoria_id'],
        'categoria_nome' => (string) $produto['categoria_nome'],
        'preco' => (float) $produto['preco'],
        'estoque_atual' => (float) $produto['estoque_atual'],
        'estoque_minimo' => (float) $produto['estoque_minimo'],
    ];
}, $produtos);

$stockReactCategories = array_map(static function ($categoria) {
    return [
        'id' => (int) $categoria['id'],
        'nome' => (string) $categoria['nome'],
    ];
}, $todas_categorias);
?>

<div class="container-fluid py-4">
    <!-- Header -->
    <div class="row mb-4">
        <div class="col-12">
            <div class="d-flex justify-content-between align-items-center">
                <h1 class="h3">
                    <i class="bi bi-box-seam text-primary" aria-hidden="true"></i> Gestão de estoque
                </h1>
                <div>
                    <button class="btn btn-primary" onclick="estoqueManager.showProductModal()"><i class="bi bi-plus-circle" aria-hidden="true"></i> Novo produto</button>
                    <button class="btn btn-outline-primary ms-2" onclick="abrirModalInventario()"><i class="bi bi-clipboard-check" aria-hidden="true"></i> Ajuste rápido de saldo</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Alertas -->
    <?php if ($alertas_count > 0): ?>
    <div class="row mb-4">
        <div class="col-12">
            <div class="alert alert-warning" id="alertaEstoque">
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="alert-heading mb-0">
                        <i class="bi bi-exclamation-triangle" aria-hidden="true"></i> 
                        Alertas de Estoque (<?= $alertas_count ?>)
                    </h5>
                    <div>
                        <span class="badge bg-danger"><?= $alertas_count ?></span>
                        <button class="btn btn-sm btn-dark ms-2" onclick="toggleAlertaEstoque()" id="btnToggleAlerta" title="Minimizar alertas">
                            <i class="bi bi-chevron-up" aria-hidden="true"></i> Recolher
                        </button>
                    </div>
                </div>
                <hr>
                <div class="row" id="conteudoAlerta">
                    <div class="col-12 mb-3">
                        <strong>Estoque baixo / zerado — conferir disponibilidade física para reposição</strong>
                    </div>
                    <?php if (!empty($alertas_criticos)): ?>
                    <div class="col-md-6">
                        <h6><i class="bi bi-exclamation-octagon text-danger" aria-hidden="true"></i> Crítico</h6>
                        <?php foreach($alertas_criticos as $produto): ?>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span><?= htmlspecialchars($produto['nome']) ?></span>
                            <div>
                                <span class="badge bg-danger">Zerado</span>
                                <button class="btn btn-sm btn-outline-primary ms-2" onclick="estoqueManager.showEntryModal(<?= $produto['id'] ?>)"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Registrar entrada</button>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($alertas_aviso)): ?>
                    <div class="col-md-6">
                        <h6><i class="bi bi-exclamation-triangle text-warning" aria-hidden="true"></i> Atenção</h6>
                        <?php foreach($alertas_aviso as $produto): ?>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span><?= htmlspecialchars($produto['nome']) ?></span>
                            <div>
                                <span class="badge bg-warning">Baixo</span>
                                <button class="btn btn-sm btn-outline-primary ms-2" onclick="estoqueManager.showEntryModal(<?= $produto['id'] ?>)"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Registrar entrada</button>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div
        id="react-app"
        data-screen="stock-list"
        data-products-id="stock-react-products"
        data-categories-id="stock-react-categories"
    ></div>
    <script id="stock-react-products" type="application/json"><?= json_encode($stockReactProducts, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?></script>
    <script id="stock-react-categories" type="application/json"><?= json_encode($stockReactCategories, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?></script>
</div>

<!-- Modal Entrada -->
<div class="modal fade" id="entryModal" tabindex="-1" aria-labelledby="entryModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="entryModalLabel"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Registrar entrada</h5>
                    <p class="mb-0 mt-1 small text-muted">Atualize o estoque com os dados do recebimento.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <form id="entryForm">
                    <input type="hidden" id="entryProductId">
                    <div class="mb-3 stock-product-reference">
                        <label class="form-label">Produto</label>
                        <div id="entryProductName" class="form-control-plaintext fw-bold"></div>
                    </div>
                    <div class="mb-3">
                        <label for="entryQuantity" class="form-label">Quantidade</label>
                        <input type="number" id="entryQuantity" class="form-control" min="1" step="1" required>
                    </div>
                    <div class="mb-3">
                        <label for="entrySupplier" class="form-label">Fornecedor</label>
                        <select id="entrySupplier" class="form-select">
                            <option value="">Selecione...</option>
                            <?php foreach($fornecedores as $fornecedor): ?>
                            <option value="<?= $fornecedor['id'] ?>"><?= htmlspecialchars($fornecedor['nome']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="entryNotes" class="form-label">Observação</label>
                        <textarea id="entryNotes" class="form-control" rows="3"></textarea>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle" aria-hidden="true"></i> Cancelar</button>
                <button type="button" class="btn btn-primary" onclick="estoqueManager.registerEntry()">
                    <i class="bi bi-box-arrow-in-down" aria-hidden="true"></i>
                    Registrar Entrada
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Produto -->
<div class="modal fade" id="productModal" tabindex="-1" aria-labelledby="productModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="productModalLabel"><i class="bi bi-box-seam" aria-hidden="true"></i> Novo produto</h5>
                    <p class="mb-0 mt-1 small text-muted">Cadastre os dados do item e sua apresentação no cardápio.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <form id="productForm" data-csrf-token="<?= htmlspecialchars($_SESSION['csrf_produto'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" id="productId">
                    <h6 class="stock-form-section-title"><i class="bi bi-card-list" aria-hidden="true"></i> Dados do produto</h6>
                    <div class="mb-3">
                        <label for="productName" class="form-label">Nome</label>
                        <input type="text" id="productName" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label for="productCategory" class="form-label">Categoria</label>
                        <select id="productCategory" class="form-select" required>
                            <option value="">Selecione...</option>
                            <?php foreach($todas_categorias as $categoria): ?>
                            <option value="<?= $categoria['id'] ?>"><?= htmlspecialchars($categoria['nome']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">A categoria é compartilhada com relatórios; reclassificar altera o agrupamento das vendas históricas.</div>
                    </div>
                    <div class="mb-3">
                        <label for="productPrice" class="form-label">Preço</label>
                        <input type="number" id="productPrice" class="form-control" step="0.01" min="0" required>
                    </div>
                    <div class="mb-3">
                        <label for="productCost" class="form-label">Custo unitário (opcional)</label>
                        <input type="number" id="productCost" class="form-control" step="0.01" min="0">
                        <div class="form-text">Usado para estimar a margem bruta. Períodos anteriores também usam o custo atual; impostos, taxas e mão de obra não estão incluídos.</div>
                    </div>
                    <div class="mb-3">
                        <label for="productMinStock" class="form-label">Estoque Mínimo</label>
                        <input type="number" id="productMinStock" class="form-control" min="0" required>
                    </div>
                    <div class="mb-3">
                        <label for="productInitialStock" class="form-label">Estoque Inicial</label>
                        <input type="number" id="productInitialStock" class="form-control" min="0" step="1" value="0">
                    </div>
                    <hr>
                    <h6 class="stock-form-section-title"><i class="bi bi-card-image" aria-hidden="true"></i> Apresentação no cardápio público</h6>
                    <p class="form-text">Nome e descrição são informativos. Preço e categoria continuam vindo do produto no caixa. Se houver opções relacionadas, elas aparecem no lugar do card principal.</p>
                    <div class="mb-3">
                        <label for="productPublicName" class="form-label">Nome público (opcional)</label>
                        <input type="text" id="productPublicName" class="form-control" maxlength="100">
                    </div>
                    <div class="mb-3">
                        <label for="productPublicDescription" class="form-label">Descrição pública (opcional)</label>
                        <textarea id="productPublicDescription" class="form-control" rows="2" maxlength="1000"></textarea>
                    </div>
                    <div class="mb-3">
                        <label for="productImage" class="form-label">Imagem do produto (opcional, JPG/PNG/GIF/WebP, até 5 MB)</label>
                        <input type="file" id="productImage" class="form-control" accept="image/jpeg,image/png,image/gif,image/webp">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Opções relacionadas (informativas; compartilham produto, preço e estoque)</label>
                        <div id="productOptions"></div>
                        <button type="button" class="btn btn-outline-secondary btn-sm mt-2" onclick="estoqueManager.addProductOption()">
                            <i class="bi bi-plus-circle" aria-hidden="true"></i>
                            Adicionar opção
                        </button>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle" aria-hidden="true"></i> Cancelar</button>
                <button type="button" class="btn btn-primary" onclick="estoqueManager.saveProduct()">
                    <i class="bi bi-check2-circle" aria-hidden="true"></i>
                    Salvar Produto
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal de ajuste rápido do saldo -->
<div class="modal fade" id="inventarioModal" tabindex="-1" aria-labelledby="inventarioModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="inventarioModalLabel"><i class="bi bi-clipboard-check" aria-hidden="true"></i> Ajuste rápido de saldo</h5>
                    <p class="mb-0 mt-1 small text-muted">Confira a quantidade no freezer ou na despensa e informe o saldo real.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <form method="POST" action="index.php">
                <input type="hidden" name="action" value="ajustar_saldo">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_produto'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="pesquisaProduto" class="form-label">Pesquisar produto</label>
                        <input type="search" id="pesquisaProduto" class="form-control mb-2"
                               placeholder="Digite o nome do produto..." oninput="filtrarProdutos()">
                        <label for="produto_id" class="form-label">Produto *</label>
                        <select id="produto_id" name="produto_id" class="form-select" required
                                onchange="atualizarInfoEstoque()">
                            <option value="">Selecione um produto...</option>
                            <?php foreach($produtos as $produto): ?>
                            <option value="<?= $produto['id'] ?>" 
                                    data-estoque-atual="<?= $produto['estoque_atual'] ?>"
                                    data-nome="<?= htmlspecialchars($produto['nome'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($produto['nome']) ?> (Saldo: <?= $produto['estoque_atual'] ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="alert alert-info">
                        <strong>Saldo atual no sistema: <span id="estoque_atual_sistema">-</span></strong>
                    </div>
                    <div class="mb-3">
                        <label for="saldo_contado" class="form-label">Quantidade real contada *</label>
                        <input type="number" id="saldo_contado" name="saldo_contado" class="form-control"
                               min="0" step="1" required placeholder="Informe o saldo encontrado">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                        <i class="bi bi-x-circle" aria-hidden="true"></i>
                        Cancelar
                    </button>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check2-circle" aria-hidden="true"></i>
                        Salvar saldo
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

<!-- Estoque Manager -->
<script src="js/estoque-manager-fixed.js?v=<?= time() ?>"></script>

<script>
window.estoqueManager.apiUrl = <?= json_encode(rtrim(PathConfig::api(), '/')) ?>;
window.estoqueManager.csrfToken = <?= json_encode($_SESSION['csrf_produto']) ?>;
</script>

<script>
// Funções para Inventário Físico
function abrirModalInventario() {
    const modal = new bootstrap.Modal(document.getElementById('inventarioModal'));
    modal.show();
    setTimeout(() => {
        document.getElementById('pesquisaProduto').focus();
    }, 500);
}

function abrirModalInventarioProduto(produtoId) {
    const produtoSelect = document.getElementById('produto_id');
    produtoSelect.value = produtoId;
    atualizarInfoEstoque();
    
    const modal = new bootstrap.Modal(document.getElementById('inventarioModal'));
    modal.show();
}

function filtrarProdutos() {
    const termo = document.getElementById('pesquisaProduto').value.toLocaleLowerCase('pt-BR').trim();
    const select = document.getElementById('produto_id');
    Array.from(select.options).slice(1).forEach(option => {
        option.hidden = !option.dataset.nome.toLocaleLowerCase('pt-BR').includes(termo);
    });
}

function atualizarInfoEstoque() {
    const produtoSelect = document.getElementById('produto_id');
    const selectedOption = produtoSelect.options[produtoSelect.selectedIndex];
    
    if (!selectedOption || selectedOption.value === '') {
        document.getElementById('estoque_atual_sistema').textContent = '-';
        document.getElementById('saldo_contado').value = '';
        return;
    }
    
    const estoqueAtual = selectedOption.getAttribute('data-estoque-atual');
    document.getElementById('estoque_atual_sistema').textContent = estoqueAtual || '0';
    document.getElementById('saldo_contado').value = '';
}

document.getElementById('inventarioModal').addEventListener('hidden.bs.modal', function () {
    document.getElementById('pesquisaProduto').value = '';
    document.getElementById('produto_id').value = '';
    document.getElementById('saldo_contado').value = '';
    document.getElementById('estoque_atual_sistema').textContent = '-';
    filtrarProdutos();
});

// Função para toggle dos alertas
function toggleAlertaEstoque() {
    const conteudo = document.getElementById('conteudoAlerta');
    const btn = document.getElementById('btnToggleAlerta');
    
    if (conteudo.style.display === 'none') {
        conteudo.style.display = 'block';
        btn.replaceChildren(
            Object.assign(document.createElement('i'), { className: 'bi bi-chevron-up' }),
            document.createTextNode(' Recolher')
        );
        btn.querySelector('i').setAttribute('aria-hidden', 'true');
        btn.title = 'Minimizar alertas';
    } else {
        conteudo.style.display = 'none';
        btn.replaceChildren(
            Object.assign(document.createElement('i'), { className: 'bi bi-chevron-down' }),
            document.createTextNode(' Expandir')
        );
        btn.querySelector('i').setAttribute('aria-hidden', 'true');
        btn.title = 'Expandir alertas';
    }
}

// Inicializar quando DOM estiver pronto
document.addEventListener('DOMContentLoaded', function() {
    estoqueManager.init();
    document.getElementById('pesquisaProduto')?.addEventListener('keypress', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            document.getElementById('produto_id').focus();
        }
    });
});
</script>

<style>
.stock-alert { border-left: 4px solid #f39c12; background: #fff3cd; }
.stock-critical { border-left: 4px solid #e74c3c; background: #f8d7da; }
.product-card { transition: transform 0.2s; border: 1px solid #dee2e6; }
.product-card:hover { transform: translateY(-2px); box-shadow: 0 4px 8px rgba(0,0,0,0.1); }
.low-stock { color: #f39c12; font-weight: bold; }
.no-stock { color: #e74c3c; font-weight: bold; }
.status-badge { padding: 4px 8px; border-radius: 12px; font-size: 0.8em; font-weight: bold; }
.status-normal { background: #d4edda; color: #155724; }
.status-low { background: #fff3cd; color: #856404; }
.status-critical { background: #f8d7da; color: #721c24; }

/* Alertas de estoque - botões visíveis */
#alertaEstoque .btn {
    z-index: 10;
    position: relative;
    background: white;
    border: 1px solid #0d6efd;
    color: #0d6efd;
}

#alertaEstoque .btn:hover {
    background: #0d6efd;
    color: white;
}

#alertaEstoque .btn-outline-primary {
    border-color: #0d6efd;
    color: #0d6efd;
    background: white;
}

#alertaEstoque .btn-outline-primary:hover {
    background: #0d6efd;
    border-color: #0d6efd;
    color: white;
}

/* Estilos para os botões com emojis */
.btn-group-sm .btn {
    font-size: 0.85rem;
    padding: 0.25rem 0.5rem;
}

/* Destaque para itens pesquisados */
mark {
    background-color: #fff3cd;
    padding: 0.1rem 0.2rem;
    border-radius: 0.2rem;
}

/* Select estilizado */
#produto_id {
    min-height: 150px;
}

#produto_id option {
    padding: 0.5rem;
    border-bottom: 1px solid #f8f9fa;
}

#produto_id option:hover {
    background-color: #e9ecef;
}

/* Alertas dinâmicos */
.alert-success {
    border-left: 4px solid #28a745;
}

.alert-danger {
    border-left: 4px solid #dc3545;
}

.alert-info {
    border-left: 4px solid #17a2b8;
}

/* Status badges melhorados */
.status-badge {
    padding: 0.35rem 0.65rem;
    border-radius: 50rem;
    font-size: 0.75em;
    font-weight: 600;
}

.status-normal { 
    background: #d1edff; 
    color: #004085; 
    border: 1px solid #b3d7ff;
}

.status-low { 
    background: #fff3cd; 
    color: #856404; 
    border: 1px solid #ffeaa7;
}

.status-critical { 
    background: #f8d7da; 
    color: #721c24; 
    border: 1px solid #f1b0b7;
}

.stock-filter-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
}

.stock-row-actions {
    display: flex;
    min-width: 250px;
    flex-wrap: wrap;
    gap: 6px;
}

.stock-row-actions .btn {
    min-height: 34px;
    padding: 5px 9px;
    font-size: 0.8rem;
}

.stock-empty-state {
    margin: 0;
    padding: 36px 16px;
    color: #64748b;
    text-align: center;
}

@media (max-width: 768px) {
    .stock-filter-grid {
        grid-template-columns: 1fr;
        gap: 10px;
    }

    .stock-row-actions {
        min-width: 220px;
    }
}

/* Hover effects nos botões */
.btn-outline-primary:hover { background-color: #0d6efd; color: white; }
.btn-outline-success:hover { background-color: #198754; color: white; }
.btn-outline-info:hover { background-color: #0dcaf0; color: white; }
.btn-outline-warning:hover { background-color: #ffc107; color: black; }
</style>
<?php require_once '../../includes/footer.php'; ?>