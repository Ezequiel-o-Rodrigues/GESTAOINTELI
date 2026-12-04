<?php
require_once __DIR__ . '/../../includes/permissions.php';
requireModuleAccess('admin');
require_once PathConfig::config('database.php');
require_once __DIR__ . '/../../includes/functions.php';

if (!isset($_SESSION['csrf_admin_user'])) {
    $_SESSION['csrf_admin_user'] = bin2hex(random_bytes(32));
}

$erro = '';
$sucesso = $_SESSION['impressoras_sucesso'] ?? '';
unset($_SESSION['impressoras_sucesso']);

try {
    $database = new Database();
    $db = $database->getConnection();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            $csrfToken = $_POST['csrf_token'] ?? '';
            if (!is_string($csrfToken) || !hash_equals($_SESSION['csrf_admin_user'], $csrfToken)) {
                throw new RuntimeException('A sessão expirou. Atualize a página e tente novamente.');
            }

            $action = $_POST['action'] ?? '';
            if ($action === 'create_destination') {
                $nameRaw = $_POST['nome'] ?? null;
                if (!is_string($nameRaw)) {
                    throw new RuntimeException('Informe um nome válido para o destino.');
                }
                $name = trim($nameRaw);
                if ($name === '' || strlen($name) > 80) {
                    throw new RuntimeException('Informe um nome com até 80 caracteres para o destino.');
                }
                $stmt = $db->prepare('INSERT INTO destinos_impressao (nome) VALUES (?)');
                $stmt->execute([$name]);
                $_SESSION['impressoras_sucesso'] = 'Destino de impressão criado.';
            } elseif ($action === 'save_destination') {
                $destinationId = filter_var($_POST['destino_id'] ?? null, FILTER_VALIDATE_INT);
                $nameRaw = $_POST['nome'] ?? null;
                if (!is_string($nameRaw)) {
                    throw new RuntimeException('Informe um nome válido para o destino.');
                }
                $name = trim($nameRaw);
                $active = isset($_POST['ativo']) ? 1 : 0;
                if (!$destinationId || $destinationId < 1 || $name === '' || strlen($name) > 80) {
                    throw new RuntimeException('Confira o nome do destino e tente novamente.');
                }
                $db->beginTransaction();
                $stmt = $db->prepare(
                    'UPDATE destinos_impressao SET nome = ?, ativo = ? WHERE id = ?'
                );
                $stmt->execute([$name, $active, $destinationId]);
                if ($stmt->rowCount() === 0) {
                    $stmt = $db->prepare('SELECT id FROM destinos_impressao WHERE id = ?');
                    $stmt->execute([$destinationId]);
                    if (!$stmt->fetchColumn()) {
                        throw new RuntimeException('O destino selecionado não foi encontrado.');
                    }
                }
                if ($active === 0) {
                    $stmt = $db->prepare(
                        'UPDATE categorias SET destino_impressao_id = NULL WHERE destino_impressao_id = ?'
                    );
                    $stmt->execute([$destinationId]);
                }
                $db->commit();
                $_SESSION['impressoras_sucesso'] = 'Destino atualizado.';
            } elseif ($action === 'save_routes') {
                $routes = $_POST['destinos_categoria'] ?? [];
                if (!is_array($routes)) {
                    throw new RuntimeException('A distribuição por categoria é inválida.');
                }

                $stmt = $db->query('SELECT id FROM categorias');
                $categoryIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
                if (count($routes) !== count($categoryIds)) {
                    throw new RuntimeException('As categorias foram alteradas. Atualize a página e tente novamente.');
                }
                $stmt = $db->query('SELECT id FROM destinos_impressao WHERE ativo = 1');
                $activeDestinationIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

                $db->beginTransaction();
                $stmt = $db->prepare('UPDATE categorias SET destino_impressao_id = ? WHERE id = ?');
                foreach ($routes as $categoryIdRaw => $destinationIdRaw) {
                    $categoryId = filter_var($categoryIdRaw, FILTER_VALIDATE_INT);
                    $destinationId = $destinationIdRaw === ''
                        ? null
                        : filter_var($destinationIdRaw, FILTER_VALIDATE_INT);
                    if (!$categoryId || !in_array($categoryId, $categoryIds, true)
                        || ($destinationId !== null
                            && ($destinationId === false || !in_array($destinationId, $activeDestinationIds, true)))) {
                        throw new RuntimeException('Uma categoria ou destino selecionado é inválido.');
                    }
                    $stmt->execute([$destinationId, $categoryId]);
                }
                $db->commit();
                $_SESSION['impressoras_sucesso'] = 'Distribuição das categorias salva.';
            } else {
                throw new RuntimeException('Ação inválida.');
            }

            header('Location: ' . PathConfig::modules('admin/impressoras.php'));
            exit;
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('Erro ao salvar destinos de impressão: ' . $exception->getMessage());
            if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                $erro = 'Já existe um destino com esse nome. Escolha um nome diferente.';
            } elseif ($exception instanceof PDOException) {
                $erro = 'Não foi possível salvar. Verifique a migração de impressoras e tente novamente.';
            } else {
                $erro = $exception->getMessage();
            }
        }
    }

    $destinationsStatement = $db->query(
        'SELECT id, nome, ativo FROM destinos_impressao ORDER BY ativo DESC, nome'
    );
    $destinos = $destinationsStatement->fetchAll(PDO::FETCH_ASSOC);
    $categoriesStatement = $db->query(
        'SELECT c.id, c.nome, c.destino_impressao_id
         FROM categorias c
         ORDER BY c.nome'
    );
    $categorias = $categoriesStatement->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Erro ao carregar configuração de impressão: ' . $exception->getMessage());
    if ($exception instanceof PDOException) {
        $erro = 'Não foi possível carregar as configurações. Execute migracao_impressoras_rede.sql e atualize a página.';
    } else {
        $erro = $exception->getMessage();
    }
    $destinos = $destinos ?? [];
    $categorias = $categorias ?? [];
}

$tituloPagina = 'Impressoras | Administração';
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="container py-4">
    <header class="admin-view-heading">
        <div>
            <a class="admin-back-link" href="<?= htmlspecialchars(PathConfig::modules('admin/'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="bi bi-arrow-left" aria-hidden="true"></i> Administração
            </a>
            <p class="dashboard-eyebrow">CONFIGURAÇÕES</p>
            <h1>Impressoras</h1>
            <p>Adicione apenas os destinos que seu negócio usa. A impressão é opcional.</p>
        </div>
    </header>

    <?php if ($erro !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= htmlspecialchars($erro, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($sucesso !== ''): ?>
        <div class="alert alert-success" role="status"><?= htmlspecialchars($sucesso, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <section class="card mb-4">
        <div class="card-header">
            <h2 class="h5 mb-0"><i class="bi bi-printer" aria-hidden="true"></i> Destinos de impressão</h2>
        </div>
        <div class="card-body">
            <p class="text-muted">Cada destino representa uma impressora ou uma fila de pedidos. Dê nomes que façam sentido para sua operação; não é necessário criar destinos para cozinha ou bar.</p>

            <form method="POST" class="row g-2 align-items-end mb-4">
                <input type="hidden" name="action" value="create_destination">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="col-md-8">
                    <label class="form-label" for="newDestinationName">Nome do novo destino</label>
                    <input class="form-control" id="newDestinationName" name="nome" maxlength="80"
                           placeholder="Ex.: Impressora principal" required>
                </div>
                <div class="col-md-4">
                    <button class="btn btn-primary w-100" type="submit">
                        <i class="bi bi-plus-lg" aria-hidden="true"></i> Adicionar destino
                    </button>
                </div>
            </form>

            <?php if (!$destinos): ?>
                <p class="alert alert-info mb-0">Ainda não há destinos. Sem destinos cadastrados, os pedidos não são encaminhados para impressão.</p>
            <?php else: ?>
                <div class="row g-3">
                    <?php foreach ($destinos as $destino): ?>
                        <div class="col-lg-6">
                            <form method="POST" class="card printer-destination-card">
                                <div class="card-body d-grid gap-3">
                                    <input type="hidden" name="action" value="save_destination">
                                    <input type="hidden" name="destino_id" value="<?= (int) $destino['id'] ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                                    <div>
                                        <label class="form-label" for="destination-<?= (int) $destino['id'] ?>">Nome do destino</label>
                                        <input class="form-control" id="destination-<?= (int) $destino['id'] ?>"
                                               name="nome" maxlength="80" required
                                               value="<?= htmlspecialchars($destino['nome'], ENT_QUOTES, 'UTF-8') ?>">
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" id="destination-active-<?= (int) $destino['id'] ?>"
                                               type="checkbox" name="ativo" value="1"
                                               <?= (int) $destino['ativo'] === 1 ? 'checked' : '' ?>>
                                        <label class="form-check-label" for="destination-active-<?= (int) $destino['id'] ?>">
                                            Destino ativo
                                        </label>
                                    </div>
                                    <button class="btn btn-outline-primary" type="submit">Salvar destino</button>
                                </div>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="h5 mb-0"><i class="bi bi-diagram-3" aria-hidden="true"></i> Distribuir categorias</h2>
        </div>
        <div class="card-body">
            <p class="text-muted">Escolha onde cada categoria deve sair. Categorias sem destino não geram tickets de produção. A configuração se aplica aos itens adicionados depois de salvar.</p>
            <?php if (!$categorias): ?>
                <p class="alert alert-info mb-0">Cadastre categorias no cardápio antes de configurar a impressão.</p>
            <?php else: ?>
                <form method="POST">
                    <input type="hidden" name="action" value="save_routes">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="table-responsive">
                        <table class="table align-middle">
                            <thead><tr><th>Categoria</th><th>Destino</th></tr></thead>
                            <tbody>
                            <?php foreach ($categorias as $categoria): ?>
                                <tr>
                                    <td><?= htmlspecialchars($categoria['nome'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <select class="form-select" name="destinos_categoria[<?= (int) $categoria['id'] ?>]">
                                            <option value="">Não imprimir</option>
                                            <?php foreach ($destinos as $destino): ?>
                                                <?php if ((int) $destino['ativo'] !== 1) continue; ?>
                                                <option value="<?= (int) $destino['id'] ?>"
                                                    <?= (int) ($categoria['destino_impressao_id'] ?? 0) === (int) $destino['id'] ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($destino['nome'], ENT_QUOTES, 'UTF-8') ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <button class="btn btn-primary" type="submit">
                        <i class="bi bi-check2-circle" aria-hidden="true"></i> Salvar distribuição
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </section>

    <p class="form-text mt-3">Nesta primeira versão, a impressão usa a janela padrão do navegador para o operador escolher uma impressora já disponível no computador. Não exige instalar uma ponte local nem configurar IPs.</p>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
