<?php
require_once __DIR__ . '/../../includes/permissions.php';
requireModuleAccess('admin');
require_once PathConfig::config('database.php');

if (!isset($_SESSION['csrf_admin_user'])) {
    $_SESSION['csrf_admin_user'] = bin2hex(random_bytes(32));
}

$destinos = [
    'cozinha' => 'Cozinha',
    'bar' => 'Bar'
];
$erro = '';
$sucesso = $_SESSION['impressoras_sucesso'] ?? '';
unset($_SESSION['impressoras_sucesso']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $csrfToken = $_POST['csrf_token'] ?? '';
        if (!is_string($csrfToken) || !hash_equals($_SESSION['csrf_admin_user'], $csrfToken)) {
            throw new RuntimeException('A sessão expirou. Atualize a página e tente novamente.');
        }

        $database = new Database();
        $db = $database->getConnection();
        $action = $_POST['action'] ?? '';

        if ($action === 'save_printer') {
            $sector = $_POST['setor'] ?? '';
            $name = trim((string) ($_POST['nome'] ?? ''));
            $ip = trim((string) ($_POST['endereco_ip'] ?? ''));
            $port = filter_var($_POST['porta'] ?? null, FILTER_VALIDATE_INT);
            if (!isset($destinos[$sector]) || $name === '' || strlen($name) > 80
                || filter_var($ip, FILTER_VALIDATE_IP) === false
                || $port === false || $port < 1 || $port > 65535) {
                throw new RuntimeException('Informe um nome, um IP válido e uma porta entre 1 e 65535.');
            }

            $stmt = $db->prepare(
                'INSERT INTO impressoras_producao (setor, nome, endereco_ip, porta, ativo)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE nome = VALUES(nome), endereco_ip = VALUES(endereco_ip),
                    porta = VALUES(porta), ativo = VALUES(ativo)'
            );
            $stmt->execute([$sector, $name, $ip, $port, isset($_POST['ativo']) ? 1 : 0]);
            $sucesso = 'Destino de impressão salvo.';
        } elseif ($action === 'rotate_agent_token') {
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $stmt = $db->prepare(
                'UPDATE configuracoes_sistema SET valor = ?, descricao = ?
                 WHERE chave = ?'
            );
            $stmt->execute([$tokenHash, 'Hash de autenticação da ponte local de impressão', 'printer_agent_token_hash']);
            if ($stmt->rowCount() === 0) {
                $stmt = $db->prepare('SELECT id FROM configuracoes_sistema WHERE chave = ? LIMIT 1');
                $stmt->execute(['printer_agent_token_hash']);
                if (!$stmt->fetchColumn()) {
                    $stmt = $db->prepare(
                        'INSERT INTO configuracoes_sistema (chave, valor, descricao)
                         VALUES (?, ?, ?)'
                    );
                    $stmt->execute([
                        'printer_agent_token_hash',
                        $tokenHash,
                        'Hash de autenticação da ponte local de impressão'
                    ]);
                }
            }
            $_SESSION['printer_agent_token_once'] = $token;
            $sucesso = 'Token gerado. Copie-o agora para a configuração da ponte local.';
        } else {
            throw new RuntimeException('Ação inválida.');
        }
        $_SESSION['impressoras_sucesso'] = $sucesso;
        header('Location: ' . PathConfig::modules('admin/impressoras.php'));
        exit;
    } catch (Throwable $exception) {
        error_log('Erro ao salvar destinos de impressão: ' . $exception->getMessage());
        $erro = $exception instanceof PDOException
            ? 'Não foi possível salvar. Verifique a migração de impressoras e tente novamente.'
            : $exception->getMessage();
    }
}

try {
    $database = $database ?? new Database();
    $db = $db ?? $database->getConnection();
    $stmt = $db->query('SELECT setor, nome, endereco_ip, porta, ativo FROM impressoras_producao');
    $impressoras = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $printer) {
        $impressoras[$printer['setor']] = $printer;
    }
    $stmt = $db->prepare('SELECT valor FROM configuracoes_sistema WHERE chave = ? LIMIT 1');
    $stmt->execute(['printer_agent_token_hash']);
    $tokenConfigured = is_string($stmt->fetchColumn());
    $stmt = $db->prepare(
        "SELECT CASE
            WHEN valor <> '' AND STR_TO_DATE(valor, '%Y-%m-%d %H:%i:%s') >= DATE_SUB(NOW(), INTERVAL 20 SECOND)
            THEN 1 ELSE 0
         END
         FROM configuracoes_sistema
         WHERE chave = ?
         LIMIT 1"
    );
    $stmt->execute(['printer_agent_last_seen_at']);
    $agentOnline = (int) $stmt->fetchColumn() === 1;
} catch (Throwable $exception) {
    error_log('Erro ao carregar destinos de impressão: ' . $exception->getMessage());
    $impressoras = [];
    $tokenConfigured = false;
    $agentOnline = false;
    $erro = 'Não foi possível carregar as configurações. Execute migracao_impressoras_rede.sql e atualize a página.';
}

$tokenExibicao = $_SESSION['printer_agent_token_once'] ?? null;
unset($_SESSION['printer_agent_token_once']);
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
            <p>Defina uma impressora de rede para cada destino de produção.</p>
        </div>
    </header>

    <?php if ($erro !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= htmlspecialchars($erro, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($sucesso !== ''): ?>
        <div class="alert alert-success" role="status"><?= htmlspecialchars($sucesso, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if (is_string($tokenExibicao)): ?>
        <div class="alert alert-warning" role="alert">
            <strong>Copie este token agora.</strong> Ele não será exibido novamente.
            <code class="d-block mt-2 printer-token"><?= htmlspecialchars($tokenExibicao, ENT_QUOTES, 'UTF-8') ?></code>
        </div>
    <?php endif; ?>

    <div class="row g-3">
        <?php foreach ($destinos as $sector => $label): ?>
            <?php $printer = $impressoras[$sector] ?? ['nome' => '', 'endereco_ip' => '', 'porta' => 9100, 'ativo' => 0]; ?>
            <div class="col-lg-6">
                <section class="card printer-destination-card">
                    <div class="card-header">
                        <h2 class="h5 mb-0"><i class="bi bi-printer" aria-hidden="true"></i> <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></h2>
                    </div>
                    <div class="card-body">
                        <form method="POST" class="d-grid gap-3">
                            <input type="hidden" name="action" value="save_printer">
                            <input type="hidden" name="setor" value="<?= htmlspecialchars($sector, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                            <div>
                                <label class="form-label" for="printer-name-<?= $sector ?>">Nome do destino</label>
                                <input class="form-control" id="printer-name-<?= $sector ?>" name="nome" maxlength="80"
                                       value="<?= htmlspecialchars((string) $printer['nome'], ENT_QUOTES, 'UTF-8') ?>"
                                       placeholder="Ex.: Impressora da cozinha" required>
                            </div>
                            <div class="row g-3">
                                <div class="col-sm-8">
                                    <label class="form-label" for="printer-ip-<?= $sector ?>">Endereço IP</label>
                                    <input class="form-control" id="printer-ip-<?= $sector ?>" name="endereco_ip"
                                           inputmode="decimal" value="<?= htmlspecialchars((string) $printer['endereco_ip'], ENT_QUOTES, 'UTF-8') ?>"
                                           placeholder="192.168.1.50" required>
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label" for="printer-port-<?= $sector ?>">Porta TCP</label>
                                    <input class="form-control" id="printer-port-<?= $sector ?>" name="porta" type="number"
                                           min="1" max="65535" value="<?= (int) $printer['porta'] ?>" required>
                                </div>
                            </div>
                            <p class="form-text mb-0">Padrão para impressão térmica RAW: porta 9100. O dispositivo precisa aceitar comandos ESC/POS.</p>
                            <div class="form-check">
                                <input class="form-check-input" id="printer-active-<?= $sector ?>" name="ativo" type="checkbox" value="1"
                                       <?= (int) $printer['ativo'] === 1 ? 'checked' : '' ?>>
                                <label class="form-check-label" for="printer-active-<?= $sector ?>">Destino ativo</label>
                            </div>
                            <button class="btn btn-primary" type="submit"><i class="bi bi-check2-circle" aria-hidden="true"></i> Salvar destino</button>
                        </form>
                    </div>
                </section>
            </div>
        <?php endforeach; ?>
    </div>

    <section class="card mt-4">
        <div class="card-body">
            <h2 class="h5"><i class="bi bi-pc-display-horizontal" aria-hidden="true"></i> Ponte local de impressão</h2>
            <p class="text-muted">Instale a ponte em um computador ligado à mesma rede das impressoras. Ela consulta a fila da Hostinger por HTTPS e envia tickets às impressoras por TCP; nenhuma conexão de entrada é aberta no restaurante.</p>
            <p>Token da ponte: <strong><?= $tokenConfigured ? 'configurado' : 'ainda não gerado' ?></strong></p>
            <p>Status da ponte: <strong class="<?= $agentOnline ? 'text-success' : 'text-danger' ?>"><?= $agentOnline ? 'online' : 'offline' ?></strong></p>
            <p class="form-text">O status confirma apenas que a ponte está consultando o sistema; não testa a comunicação física com a impressora.</p>
            <form method="POST">
                <input type="hidden" name="action" value="rotate_agent_token">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                <button class="btn btn-outline-danger" type="submit">
                    <i class="bi bi-key" aria-hidden="true"></i>
                    <?= $tokenConfigured ? 'Gerar novo token (invalida o atual)' : 'Gerar token da ponte' ?>
                </button>
            </form>
            <p class="form-text mt-3 mb-0">A configuração da ponte está documentada em <code>INSTALACAO_PONTE_IMPRESSAO.md</code>. A compatibilidade RAW TCP/ESC-POS depende do modelo da impressora.</p>
        </div>
    </section>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
