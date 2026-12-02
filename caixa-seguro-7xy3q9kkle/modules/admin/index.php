<?php
require_once __DIR__ . '/../../includes/permissions.php';
requireModuleAccess('admin');

require_once PathConfig::config('database.php');
require_once __DIR__ . '/../../includes/functions.php';

$adminPage = $adminPage ?? 'inicio';
$adminRoutes = [
    'inicio' => PathConfig::modules('admin/'),
    'usuarios' => PathConfig::modules('admin/usuarios.php'),
    'taxa-servico' => PathConfig::modules('admin/taxa-servico.php'),
    'funcionarios' => PathConfig::modules('admin/funcionarios.php'),
    'mapa-mesas' => PathConfig::modules('admin/mapa-mesas.php')
];
$adminPage = isset($adminRoutes[$adminPage]) ? $adminPage : 'inicio';
$adminRedirectUrl = $adminRoutes[$adminPage];
$adminPageTitles = [
    'usuarios' => 'Usuários',
    'taxa-servico' => 'Taxa de serviço',
    'funcionarios' => 'Funcionários',
    'mapa-mesas' => 'Mapeamento de mesas'
];

$database = new Database();
$db = $database->getConnection();

function adminColumnExists(PDO $db, string $table, string $column): bool
{
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
}

$hasGarcomUsuarioColumn = adminColumnExists($db, 'garcons', 'usuario_id');
$hasTeamRateioColumn = adminColumnExists($db, 'usuarios', 'participa_rateio_equipe');
$hasFuncionarioCategoriaColumn = adminColumnExists($db, 'garcons', 'categoria');
$hasFuncionarioEmailColumn = adminColumnExists($db, 'garcons', 'email');
$categoriasFuncionarios = [
    'cozinha' => 'Cozinha',
    'cumim' => 'Cumim',
    'garcom' => 'Garçom',
    'limpeza' => 'Limpeza'
];

if (!isset($_SESSION['csrf_admin_user'])) {
    $_SESSION['csrf_admin_user'] = bin2hex(random_bytes(32));
}

function ensureAnotherActiveAdmin(PDO $db, $userId) {
    $stmt = $db->prepare("SELECT COUNT(*) FROM usuarios WHERE perfil = 'admin' AND ativo = 1 AND id <> ?");
    $stmt->execute([(int) $userId]);

    if ((int) $stmt->fetchColumn() < 1) {
        throw new Exception('O sistema precisa manter pelo menos um administrador ativo.');
    }
}

$action = $_POST['action'] ?? '';

// Handlers: salvar/atualizar usuário, alternar ativo, deletar
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (in_array($action, [
            'save_user', 'toggle_user', 'delete_user', 'save_tip_settings', 'save_garcom_usuario',
            'save_garcom', 'toggle_garcom', 'remove_garcom', 'toggle_mapa_mesas'
        ], true)
            && !hash_equals($_SESSION['csrf_admin_user'], (string) ($_POST['csrf_token'] ?? ''))) {
            throw new Exception('A sessão do formulário expirou. Atualize a página e tente novamente.');
        }

        if ($action === 'save_user') {
            $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
            $nome = trim((string) ($_POST['nome'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $perfil = strtolower(trim((string) ($_POST['perfil'] ?? 'caixa')));
            $ativo = isset($_POST['ativo']) ? 1 : 0;
            $senha = (string) ($_POST['senha'] ?? '');

            if ($nome === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Informe um nome e um e-mail válido.');
            }
            if (!in_array($perfil, ['admin', 'caixa', 'estoque', 'garcom'], true)) {
                throw new Exception('Perfil inválido.');
            }
            if (($id === null || $senha !== '') && strlen($senha) < 8) {
                throw new Exception('A senha deve ter pelo menos 8 caracteres.');
            }

            if ($id) {
                $stmt = $db->prepare('SELECT perfil, ativo FROM usuarios WHERE id = ?');
                $stmt->execute([$id]);
                $usuarioAtual = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$usuarioAtual) {
                    throw new Exception('Usuário não encontrado.');
                }
                if ((int) $id === (int) ($_SESSION['usuario_id'] ?? 0) && ($perfil !== 'admin' || !$ativo)) {
                    throw new Exception('Não é possível remover seu próprio acesso de administrador.');
                }
                if ($usuarioAtual['perfil'] === 'admin' && (int) $usuarioAtual['ativo'] === 1
                    && ($perfil !== 'admin' || !$ativo)) {
                    ensureAnotherActiveAdmin($db, $id);
                }

                $fields = ['nome = ?', 'email = ?', 'perfil = ?', 'ativo = ?'];
                $values = [$nome, $email, $perfil, $ativo];
                if ($senha !== '') {
                    $fields[] = 'senha = ?';
                    $values[] = password_hash($senha, PASSWORD_DEFAULT);
                }
                $values[] = $id;
                $stmt = $db->prepare('UPDATE usuarios SET ' . implode(', ', $fields) . ' WHERE id = ?');
                $stmt->execute($values);
                $_SESSION['sucesso'] = 'Usuário atualizado com sucesso.';
            } else {
                if (empty($senha)) throw new Exception('Senha é obrigatória para novo usuário.');
                $columns = ['nome', 'email', 'senha', 'perfil', 'ativo', 'created_at'];
                $placeholders = ['?', '?', '?', '?', '?', 'NOW()'];
                $values = [$nome, $email, password_hash($senha, PASSWORD_DEFAULT), $perfil, $ativo];
                $stmt = $db->prepare(
                    'INSERT INTO usuarios (' . implode(', ', $columns) . ')
                     VALUES (' . implode(', ', $placeholders) . ')'
                );
                $stmt->execute($values);
                $_SESSION['sucesso'] = 'Usuário criado com sucesso.';
            }
            header('Location: ' . $adminRedirectUrl); exit;
        }

        if ($action === 'toggle_user') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id === (int) ($_SESSION['usuario_id'] ?? 0)) {
                throw new Exception('Não é possível desativar sua própria conta.');
            }
            $stmt = $db->prepare('SELECT perfil, ativo FROM usuarios WHERE id = ?');
            $stmt->execute([$id]);
            $usuario = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$usuario) {
                throw new Exception('Usuário não encontrado.');
            }
            if ($usuario['perfil'] === 'admin' && (int) $usuario['ativo'] === 1) {
                ensureAnotherActiveAdmin($db, $id);
            }
            $stmt = $db->prepare('UPDATE usuarios SET ativo = NOT ativo WHERE id = ?');
            $stmt->execute([$id]);
            $_SESSION['sucesso'] = 'Status do usuário alterado.';
            header('Location: ' . $adminRedirectUrl); exit;
        }

        if ($action === 'delete_user') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id === (int) ($_SESSION['usuario_id'] ?? 0)) {
                throw new Exception('Não é possível remover sua própria conta.');
            }
            $stmt = $db->prepare('SELECT perfil, ativo FROM usuarios WHERE id = ?');
            $stmt->execute([$id]);
            $usuario = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$usuario) {
                throw new Exception('Usuário não encontrado.');
            }
            if ($usuario['perfil'] === 'admin' && (int) $usuario['ativo'] === 1) {
                ensureAnotherActiveAdmin($db, $id);
            }
            $stmt = $db->prepare('DELETE FROM usuarios WHERE id = ?');
            $stmt->execute([$id]);
            $_SESSION['sucesso'] = 'Usuário removido.';
            header('Location: ' . $adminRedirectUrl); exit;
        }

        if ($action === 'save_tip_settings') {
            $waiterRateInput = trim((string) ($_POST['percentual_taxa_garcons'] ?? ''));
            $teamRateInput = trim((string) ($_POST['percentual_taxa_equipe'] ?? ''));
            if (!is_numeric($waiterRateInput) || (float) $waiterRateInput < 0 || (float) $waiterRateInput > 100
                || !is_numeric($teamRateInput) || (float) $teamRateInput < 0 || (float) $teamRateInput > 100) {
                throw new Exception('Informe percentuais válidos entre 0% e 100%.');
            }
            $waiterRate = (float) $waiterRateInput;
            $teamRate = (float) $teamRateInput;
            if ($waiterRate + $teamRate > 100) {
                throw new Exception('A soma dos percentuais dos garçons e da equipe não pode exceder 100%.');
            }
            if ($teamRate > 0 && !$hasTeamRateioColumn) {
                throw new Exception('Execute migracao_taxa_servico_duas_fatias.sql antes de configurar a fatia da equipe.');
            }
            $taxaAtiva = isset($_POST['tip_enabled']);
            if ($taxaAtiva && ($waiterRate > 0 || $teamRate > 0)
                && (!$hasFuncionarioCategoriaColumn || !$hasGarcomUsuarioColumn)) {
                throw new Exception('Execute migracao_vinculo_garcons_usuario.sql e migracao_categoria_funcionarios.sql antes de ativar o rateio por categoria.');
            }
            $mode = (string) ($_POST['tip_distribution_mode'] ?? '');
            if (!in_array($mode, ['global', 'por_mesa', 'pessoal'], true)) {
                throw new Exception('Selecione uma modalidade válida para a taxa de serviço.');
            }

            $db->beginTransaction();
            $settings = [
                'tip_enabled' => $taxaAtiva ? '1' : '0',
                'percentual_taxa_garcons' => (string) $waiterRate,
                'percentual_taxa_equipe' => (string) $teamRate,
                'tip_rate_percent' => (string) $waiterRate,
                'tip_distribution_mode' => $mode,
                'tip_cash_admin_enabled' => isset($_POST['tip_cash_admin_enabled']) ? '1' : '0'
            ];
            $stmt = $db->prepare(
                'INSERT INTO configuracoes_sistema (chave, valor, descricao)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE valor = VALUES(valor), updated_at = NOW()'
            );
            $descriptions = [
                'tip_enabled' => 'Ativa a taxa de serviço para novas comandas',
                'percentual_taxa_garcons' => 'Percentual da taxa de serviço destinado aos garçons',
                'percentual_taxa_equipe' => 'Percentual da taxa de serviço destinado aos funcionários das categorias elegíveis',
                'tip_rate_percent' => 'Compatibilidade: percentual da taxa destinado aos garçons',
                'tip_distribution_mode' => 'Modalidade de distribuição: global, por_mesa ou pessoal',
                'tip_cash_admin_enabled' => 'Permite taxa de serviço sobre atendimentos de caixa e administração'
            ];
            foreach ($settings as $key => $value) {
                $stmt->execute([$key, $value, $descriptions[$key]]);
            }
            $db->commit();
            $_SESSION['sucesso'] = 'Configurações da taxa de serviço salvas. Aplicam-se aos próximos fechamentos.';
            header('Location: ' . $adminRedirectUrl);
            exit;
        }

        if ($action === 'save_garcom_usuario') {
            if (!$hasGarcomUsuarioColumn) {
                throw new Exception('Execute migracao_vinculo_garcons_usuario.sql para habilitar o vínculo das contas dos garçons.');
            }
            $garcomId = filter_var($_POST['garcom_id'] ?? null, FILTER_VALIDATE_INT);
            $usuarioId = filter_var($_POST['usuario_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$garcomId || $garcomId < 1 || $usuarioId === false || $usuarioId < 0) {
                throw new Exception('Selecione um funcionário e uma conta válidos.');
            }
            if ($usuarioId > 0) {
                $stmt = $db->prepare('SELECT id, ativo FROM usuarios WHERE id = ?');
                $stmt->execute([$usuarioId]);
                $usuarioVinculado = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$usuarioVinculado) {
                    throw new Exception('A conta vinculada não existe.');
                }
                if ((int) $usuarioVinculado['ativo'] !== 1) {
                    $stmt = $db->prepare('SELECT usuario_id FROM garcons WHERE id = ?');
                    $stmt->execute([$garcomId]);
                    if ((int) $stmt->fetchColumn() !== (int) $usuarioId) {
                        throw new Exception('A nova conta vinculada precisa estar ativa.');
                    }
                }
            }

            $stmt = $db->prepare('UPDATE garcons SET usuario_id = ? WHERE id = ?');
            $stmt->execute([$usuarioId > 0 ? $usuarioId : null, $garcomId]);
            $_SESSION['sucesso'] = 'Vínculo da conta do funcionário atualizado.';
            header('Location: ' . $adminRedirectUrl);
            exit;
        }

        if ($action === 'save_garcom') {
            if (!$hasFuncionarioEmailColumn) {
                throw new Exception('Execute migracao_email_funcionarios.sql antes de cadastrar ou editar funcionários.');
            }
            if (!$hasFuncionarioCategoriaColumn) {
                throw new Exception('Execute migracao_categoria_funcionarios.sql antes de cadastrar ou editar funcionários.');
            }
            $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
            $nome = trim($_POST['nome'] ?? '');
            $email = trim((string) ($_POST['email'] ?? ''));
            $codigo = trim($_POST['codigo'] ?? '');
            $categoria = (string) ($_POST['categoria'] ?? '');
            $ativo = isset($_POST['ativo']) ? 1 : 0;

            if ($nome === '') throw new Exception('Nome é obrigatório.');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Informe um e-mail válido para o funcionário.');
            }
            if (!array_key_exists($categoria, $categoriasFuncionarios)) {
                throw new Exception('Selecione uma categoria válida para o funcionário.');
            }

            if ($id) {
                $stmt = $db->prepare("UPDATE garcons SET nome = ?, email = ?, codigo = ?, categoria = ?, ativo = ? WHERE id = ?");
                $stmt->execute([$nome, $email !== '' ? $email : null, $codigo, $categoria, $ativo, $id]);
                $_SESSION['sucesso'] = 'Funcionário atualizado com sucesso.';
            } else {
                $stmt = $db->prepare("INSERT INTO garcons (nome, email, codigo, categoria, ativo, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
                $stmt->execute([$nome, $email !== '' ? $email : null, $codigo, $categoria, $ativo]);
                $_SESSION['sucesso'] = 'Funcionário criado com sucesso.';
            }
            header('Location: ' . $adminRedirectUrl); exit;
        }

        if ($action === 'toggle_garcom') {
            $id = (int)($_POST['id'] ?? 0);
            $stmt = $db->prepare('UPDATE garcons SET ativo = NOT ativo WHERE id = ?');
            $stmt->execute([$id]);
            $_SESSION['sucesso'] = 'Status do funcionário alterado.';
            header('Location: ' . $adminRedirectUrl); exit;
        }

        if ($action === 'remove_garcom') {
            $id = (int)($_POST['id'] ?? 0);
            $stmt = $db->prepare('UPDATE garcons SET ativo = 0 WHERE id = ?');
            $stmt->execute([$id]);
            $_SESSION['sucesso'] = 'Garçom removido da lista.';
            header('Location: ' . $adminRedirectUrl); exit;
        }

        if ($action === 'toggle_mapa_mesas') {
            $valor = isset($_POST['usar_mapa_mesas']) ? '1' : '0';
            $stmt = $db->prepare(
                "INSERT INTO configuracoes_sistema (chave, valor, descricao)
                 VALUES ('usar_mapa_mesas', ?, 'Habilita o mapa visual de mesas')
                 ON DUPLICATE KEY UPDATE valor = VALUES(valor), updated_at = NOW()"
            );
            $stmt->execute([$valor]);
            $_SESSION['sucesso'] = 'Configuração do mapa de mesas salva.';
            header('Location: ' . $adminRedirectUrl); exit;
        }
    } catch (Exception $e) {
        if ($db instanceof PDO && $db->inTransaction()) {
            $db->rollBack();
        }
        $_SESSION['erro'] = 'Erro: ' . $e->getMessage();
        header('Location: ' . $adminRedirectUrl); exit;
    }
}

if ($adminPage === 'usuarios') {
    $stmt = $db->prepare(
        'SELECT id, nome, email, perfil, ativo, created_at FROM usuarios ORDER BY id DESC'
    );
    $stmt->execute();
    $usuarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

if ($adminPage === 'funcionarios') {
    $filtroCategoriaFuncionario = (string) ($_GET['categoria'] ?? 'todas');
    if ($filtroCategoriaFuncionario !== 'todas'
        && !array_key_exists($filtroCategoriaFuncionario, $categoriasFuncionarios)) {
        $filtroCategoriaFuncionario = 'todas';
    }
    $filtroStatusFuncionario = (string) ($_GET['status'] ?? 'ativos');
    if (!in_array($filtroStatusFuncionario, ['ativos', 'inativos', 'todos'], true)) {
        $filtroStatusFuncionario = 'ativos';
    }
    $garcomUsuarioSelect = $hasGarcomUsuarioColumn ? 'usuario_id' : 'NULL AS usuario_id';
    $categoriaSelect = $hasFuncionarioCategoriaColumn ? 'categoria' : "'garcom' AS categoria";
    $emailFuncionarioSelect = $hasFuncionarioEmailColumn ? 'email' : 'NULL AS email';
    $sqlFuncionarios = 'SELECT id, nome, ' . $emailFuncionarioSelect . ', codigo, ativo, ' . $categoriaSelect . ', '
        . $garcomUsuarioSelect . ', created_at FROM garcons';
    $condicoesFuncionarios = [];
    $paramsFuncionarios = [];
    if ($hasFuncionarioCategoriaColumn && $filtroCategoriaFuncionario !== 'todas') {
        $condicoesFuncionarios[] = 'categoria = ?';
        $paramsFuncionarios[] = $filtroCategoriaFuncionario;
    }
    if ($filtroStatusFuncionario === 'ativos') {
        $condicoesFuncionarios[] = 'ativo = 1';
    } elseif ($filtroStatusFuncionario === 'inativos') {
        $condicoesFuncionarios[] = 'ativo = 0';
    }
    if ($condicoesFuncionarios) {
        $sqlFuncionarios .= ' WHERE ' . implode(' AND ', $condicoesFuncionarios);
    }
    $sqlFuncionarios .= ' ORDER BY nome';
    $stmt = $db->prepare($sqlFuncionarios);
    $stmt->execute($paramsFuncionarios);
    $funcionarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $db->prepare('SELECT id, nome, email, ativo FROM usuarios ORDER BY nome');
    $stmt->execute();
    $usuariosVinculaveis = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$tip_enabled = false;
$tip_rate_garcons = 10.0;
$tip_rate_equipe = 0.0;
$tip_distribution_mode = 'pessoal';
$tip_cash_admin_enabled = false;
$usar_mapa_mesas = false;
$tip_config_error = '';
try {
    if ($adminPage === 'taxa-servico') {
    $stmt = $db->prepare("SELECT valor FROM configuracoes_sistema WHERE chave = 'tip_enabled'");
    $stmt->execute();
    $tip_enabled = $stmt->fetchColumn() === '1';

    $stmt = $db->prepare("SELECT valor FROM configuracoes_sistema WHERE chave = 'tip_distribution_mode'");
    $stmt->execute();
    $savedTipMode = $stmt->fetchColumn();
    if (in_array($savedTipMode, ['global', 'por_mesa', 'pessoal'], true)) {
        $tip_distribution_mode = $savedTipMode;
    } elseif ($savedTipMode === 'mesa') {
        $tip_distribution_mode = 'por_mesa';
    }

    $stmt = $db->prepare("SELECT chave, valor FROM configuracoes_sistema WHERE chave IN ('percentual_taxa_garcons', 'tip_rate_percent')");
    $stmt->execute();
    $savedRates = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $savedWaiterRate = $savedRates['percentual_taxa_garcons'] ?? $savedRates['tip_rate_percent'] ?? null;
    if (is_numeric($savedWaiterRate) && (float) $savedWaiterRate >= 0 && (float) $savedWaiterRate <= 100) {
        $tip_rate_garcons = (float) $savedWaiterRate;
    }

    $stmt = $db->prepare("SELECT valor FROM configuracoes_sistema WHERE chave = 'percentual_taxa_equipe'");
    $stmt->execute();
    $savedTeamRate = $stmt->fetchColumn();
    if ($savedTeamRate !== false && is_numeric($savedTeamRate) && (float) $savedTeamRate >= 0 && (float) $savedTeamRate <= 100) {
        $tip_rate_equipe = (float) $savedTeamRate;
    }

    $stmt = $db->prepare("SELECT valor FROM configuracoes_sistema WHERE chave = 'tip_cash_admin_enabled'");
    $stmt->execute();
    $tip_cash_admin_enabled = $stmt->fetchColumn() === '1';

    }
} catch (Exception $e) {
    error_log('Erro ao carregar configurações administrativas: ' . $e->getMessage());
    if ($adminPage === 'taxa-servico') {
        $tip_config_error = 'Não foi possível carregar as configurações da taxa de serviço. Verifique o banco de dados.';
    }
}

if ($adminPage === 'mapa-mesas') {
    try {
        $stmt = $db->prepare("SELECT valor FROM configuracoes_sistema WHERE chave = 'usar_mapa_mesas'");
        $stmt->execute();
        $usar_mapa_mesas = $stmt->fetchColumn() === '1';
    } catch (Exception $e) {
        error_log('Erro ao carregar a configuração do mapa de mesas: ' . $e->getMessage());
        $tip_config_error = 'Não foi possível carregar a configuração do mapa de mesas. Verifique o banco de dados.';
    }
}

$tituloPagina = $adminPage === 'inicio'
    ? 'Administração'
    : $adminPageTitles[$adminPage] . ' | Administração';
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="container py-4">
    <?php if ($adminPage === 'inicio'): ?>
        <section class="admin-home dashboard-page">
            <header class="dashboard-welcome">
                <div>
                    <p class="dashboard-eyebrow">CONFIGURAÇÕES</p>
                    <h1>Administração</h1>
                    <p>Escolha uma área para gerenciar as configurações do sistema.</p>
                </div>
            </header>
            <div class="module-grid" aria-label="Áreas de administração">
                <a class="module-card module-card--orange" href="<?= htmlspecialchars($adminRoutes['usuarios'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="module-card-kicker">ADMINISTRAÇÃO</span>
                    <h2>Usuários</h2>
                    <p>Gerencie contas, perfis de acesso e permissões da equipe.</p>
                    <span class="module-card-action">Acessar usuários</span>
                </a>
                <a class="module-card module-card--amber" href="<?= htmlspecialchars($adminRoutes['taxa-servico'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="module-card-kicker">ADMINISTRAÇÃO</span>
                    <h2>Taxa de serviço</h2>
                    <p>Configure percentuais e regras de distribuição da taxa.</p>
                    <span class="module-card-action">Configurar taxa</span>
                </a>
                <a class="module-card module-card--blue" href="<?= htmlspecialchars($adminRoutes['funcionarios'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="module-card-kicker">ADMINISTRAÇÃO</span>
                    <h2>Funcionários</h2>
                    <p>Cadastre garçons, vincule contas e consulte desempenho.</p>
                    <span class="module-card-action">Acessar funcionários</span>
                </a>
                <a class="module-card module-card--violet" href="<?= htmlspecialchars($adminRoutes['mapa-mesas'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="module-card-kicker">ADMINISTRAÇÃO</span>
                    <h2>Mapeamento de mesas</h2>
                    <p>Organize ambientes, mesas e o layout visual do salão.</p>
                    <span class="module-card-action">Acessar mapeamento</span>
                </a>
            </div>
        </section>
    <?php else: ?>
        <header class="admin-view-heading">
            <div>
                <a class="admin-back-link" href="<?= htmlspecialchars($adminRoutes['inicio'], ENT_QUOTES, 'UTF-8') ?>">
                    <i class="bi bi-arrow-left" aria-hidden="true"></i> Administração
                </a>
                <p class="dashboard-eyebrow">CONFIGURAÇÕES</p>
                <h1><?= htmlspecialchars($adminPageTitles[$adminPage], ENT_QUOTES, 'UTF-8') ?></h1>
                <p><?= htmlspecialchars([
                    'usuarios' => 'Gerencie as contas e os níveis de acesso do sistema.',
                    'taxa-servico' => 'Defina como a taxa de serviço é cobrada e distribuída.',
                    'funcionarios' => 'Gerencie garçons, vínculos de conta e desempenho.',
                    'mapa-mesas' => 'Configure o mapa visual e o posicionamento das mesas.'
                ][$adminPage], ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </header>
        <nav class="admin-section-nav" aria-label="Seções de administração">
            <?php foreach ([
                'usuarios' => ['Usuários', 'bi-people'],
                'taxa-servico' => ['Taxa de serviço', 'bi-cash-coin'],
                'funcionarios' => ['Funcionários', 'bi-person-lines-fill'],
                'mapa-mesas' => ['Mapeamento de mesas', 'bi-grid-3x3-gap']
            ] as $route => [$label, $icon]): ?>
                <a class="admin-section-link<?= $adminPage === $route ? ' is-active' : '' ?>"
                   href="<?= htmlspecialchars($adminRoutes[$route], ENT_QUOTES, 'UTF-8') ?>"
                   <?= $adminPage === $route ? 'aria-current="page"' : '' ?>>
                    <i class="bi <?= $icon ?>" aria-hidden="true"></i>
                    <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                </a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <?php if (isset($_SESSION['sucesso'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <?= $_SESSION['sucesso'] ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php unset($_SESSION['sucesso']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['erro'])): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= $_SESSION['erro'] ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php unset($_SESSION['erro']); ?>
    <?php endif; ?>

    <?php if ($adminPage === 'usuarios'): ?>
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2 py-3">
            <div>
                <h2 class="h5 mb-1"><i class="bi bi-people" aria-hidden="true"></i> Usuários do sistema</h2>
                <p class="mb-0 text-muted small">Gerencie contas e atribua um dos quatro perfis de acesso, incluindo Garçom.</p>
            </div>
            <button type="button" class="btn btn-primary" id="btn-novo-usuario"><i class="bi bi-person-plus" aria-hidden="true"></i> Novo usuário</button>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Nome</th>
                        <th>E-mail</th>
                        <th>Perfil</th>
                        <th>Status</th>
                        <th>Criado em</th>
                        <th>Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($usuarios)): ?>
                    <tr><td colspan="6" class="py-4 text-center text-muted">Nenhum usuário cadastrado.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($usuarios as $usuario): ?>
                    <tr>
                        <td><?= htmlspecialchars($usuario['nome'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($usuario['email'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars([
                            'admin' => 'Administrador',
                            'caixa' => 'Caixa',
                            'estoque' => 'Estoque',
                            'garcom' => 'Garçom'
                        ][strtolower(trim((string) $usuario['perfil']))] ?? 'Perfil inválido', ENT_QUOTES, 'UTF-8') ?></td>
                        <td><span class="badge bg-<?= $usuario['ativo'] ? 'success' : 'secondary' ?>"><?= $usuario['ativo'] ? 'Ativo' : 'Inativo' ?></span></td>
                        <td><?= !empty($usuario['created_at']) ? date('d/m/Y', strtotime($usuario['created_at'])) : '-' ?></td>
                        <td>
                            <div class="d-flex flex-wrap gap-1">
                                <button
                                    type="button"
                                    class="btn btn-sm btn-outline-primary"
                                    data-edit-user
                                    data-id="<?= (int) $usuario['id'] ?>"
                                    data-nome="<?= htmlspecialchars($usuario['nome'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-email="<?= htmlspecialchars($usuario['email'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-perfil="<?= htmlspecialchars($usuario['perfil'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-ativo="<?= (int) $usuario['ativo'] ?>"
                                ><i class="bi bi-pencil" aria-hidden="true"></i> Editar</button>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Alterar o status deste usuário?')">
                                    <input type="hidden" name="action" value="toggle_user">
                                    <input type="hidden" name="id" value="<?= (int) $usuario['id'] ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-warning"><i class="bi <?= $usuario['ativo'] ? 'bi-person-slash' : 'bi-person-check' ?>" aria-hidden="true"></i> <?= $usuario['ativo'] ? 'Desativar' : 'Ativar' ?></button>
                                </form>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Remover este usuário? A ação não pode ser desfeita.')">
                                    <input type="hidden" name="action" value="delete_user">
                                    <input type="hidden" name="id" value="<?= (int) $usuario['id'] ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash" aria-hidden="true"></i> Remover</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="modal fade" id="userModal" tabindex="-1" aria-labelledby="userModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title fs-5" id="userModalTitle"><i class="bi bi-person-plus" aria-hidden="true"></i> Novo usuário</h2>
                        <p class="mb-0 mt-1 small text-muted">Defina os dados de acesso e o perfil da conta.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <form method="POST">
                    <div class="modal-body">
                        <input type="hidden" name="action" value="save_user">
                        <input type="hidden" name="id" id="userId">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                        <div class="mb-3">
                            <label for="userNome" class="form-label">Nome</label>
                            <input type="text" class="form-control" id="userNome" name="nome" required maxlength="120">
                        </div>
                        <div class="mb-3">
                            <label for="userEmail" class="form-label">E-mail</label>
                            <input type="email" class="form-control" id="userEmail" name="email" required maxlength="190">
                        </div>
                        <div class="mb-3">
                            <label for="userPerfil" class="form-label">Perfil</label>
                            <select class="form-select" id="userPerfil" name="perfil" required>
                                <option value="admin">Administrador</option>
                                <option value="caixa">Caixa</option>
                                <option value="estoque">Estoque</option>
                                <option value="garcom">Garçom</option>
                            </select>
                            <div class="form-text">O perfil determina quais módulos e operações estarão disponíveis para a conta.</div>
                        </div>
                        <div class="mb-3">
                            <label for="userSenha" class="form-label">Senha</label>
                            <input type="password" class="form-control" id="userSenha" name="senha" minlength="8" autocomplete="new-password">
                            <div class="form-text">Obrigatória para novos usuários; deixe em branco para manter a senha atual.</div>
                        </div>
                        <div class="form-check stock-account-status">
                            <input class="form-check-input" type="checkbox" id="userAtivo" name="ativo" checked>
                            <label class="form-check-label" for="userAtivo">Conta ativa</label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle" aria-hidden="true"></i> Cancelar</button>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-check2-circle" aria-hidden="true"></i> Salvar usuário</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php endif; ?>

    <?php if ($adminPage === 'taxa-servico'): ?>
    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h5 card-title"><i class="bi bi-cash-coin" aria-hidden="true"></i> Taxa de serviço</h2>
            <p class="text-muted">O cliente paga uma única taxa, formada pela soma das duas fatias. As regras se aplicam a novos fechamentos; comandas fechadas não são recalculadas.</p>
            <?php if ($tip_config_error !== ''): ?>
                <p class="alert alert-danger" role="alert"><?= htmlspecialchars($tip_config_error, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
            <?php if (!$hasGarcomUsuarioColumn): ?>
                <p class="alert alert-warning" role="alert">O vínculo de contas do cadastro legado está indisponível. Execute `migracao_vinculo_garcons_usuario.sql` para habilitá-lo.</p>
            <?php endif; ?>
            <?php if (!$hasFuncionarioCategoriaColumn): ?>
                <p class="alert alert-warning" role="alert">Execute `migracao_categoria_funcionarios.sql` para selecionar categorias e calcular a elegibilidade dos funcionários.</p>
            <?php endif; ?>
            <?php if (!$hasTeamRateioColumn): ?>
                <p class="alert alert-warning" role="alert">Execute `migracao_taxa_servico_duas_fatias.sql` para habilitar os percentuais independentes e o rateio da equipe antes de ativar a nova regra.</p>
            <?php endif; ?>
            <form method="POST" class="row g-3">
                <input type="hidden" name="action" value="save_tip_settings">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="col-md-3">
                    <label for="percentual_taxa_garcons" class="form-label">Percentual dos garçons (%)</label>
                    <input type="number" class="form-control" id="percentual_taxa_garcons" name="percentual_taxa_garcons" min="0" max="100" step="0.01" value="<?= htmlspecialchars((string) $tip_rate_garcons, ENT_QUOTES, 'UTF-8') ?>" required>
                    <div class="form-text">Aplica-se à base elegível. Só funcionários ativos da categoria Garçom com conta ativa vinculada recebem esta fatia.</div>
                </div>
                <div class="col-md-3">
                    <label for="percentual_taxa_equipe" class="form-label">Percentual da equipe (%)</label>
                    <input type="number" class="form-control" id="percentual_taxa_equipe" name="percentual_taxa_equipe" min="0" max="100" step="0.01" value="<?= htmlspecialchars((string) $tip_rate_equipe, ENT_QUOTES, 'UTF-8') ?>" required <?= $hasTeamRateioColumn ? '' : 'readonly' ?>>
                    <div class="form-text">Rateado igualmente entre funcionários ativos vinculados das categorias Cozinha, Cumim, Garçom e Limpeza. Garçons também podem receber a fatia própria.</div>
                </div>
                <div class="col-md-4">
                    <label for="tip_distribution_mode" class="form-label">Modalidade de distribuição</label>
                    <select class="form-select" id="tip_distribution_mode" name="tip_distribution_mode" required>
                        <option value="global" <?= $tip_distribution_mode === 'global' ? 'selected' : '' ?>>Global — rateio igualitário por turno</option>
                        <option value="por_mesa" <?= $tip_distribution_mode === 'por_mesa' ? 'selected' : '' ?>>Por Mesa — titular da comanda</option>
                        <option value="pessoal" <?= $tip_distribution_mode === 'pessoal' ? 'selected' : '' ?>>Pessoal — por item lançado</option>
                    </select>
                </div>
                <div class="col-md-2 d-flex flex-column justify-content-center gap-2">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="tip_enabled" name="tip_enabled" value="1" <?= $tip_enabled ? 'checked' : '' ?>>
                        <label class="form-check-label" for="tip_enabled">Cobrar taxa de serviço</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="tip_cash_admin_enabled" name="tip_cash_admin_enabled" value="1" <?= $tip_cash_admin_enabled ? 'checked' : '' ?>>
                        <label class="form-check-label" for="tip_cash_admin_enabled">Incluir itens/comandas de Caixa e Admin</label>
                    </div>
                </div>
                <div class="col-12">
                    <p class="form-text">Global: rateio igualitário entre garçons elegíveis registrados ao abrir o turno. Por Mesa: a fatia dos garçons vai ao titular elegível. Pessoal: a fatia dos garçons é distribuída proporcionalmente aos itens lançados por garçons elegíveis. A equipe é sempre rateada por turno.</p>
                    <p class="form-text">Sem vínculo/conta ativa, funcionário não recebe rateio. Em Por Mesa ou Pessoal, se não houver garçom elegível, a fatia dos garçons continua cobrada e fica sem distribuição. Desativado, o flag exclui da base a comanda aberta por Caixa/Admin e os itens lançados por esses perfis; ativado, inclui ambos, sem tornar Caixa/Admin elegível como garçom.</p>
                    <p class="form-text">Percentual total cobrado do cliente: <strong id="percentual-total-taxa"><?= htmlspecialchars(number_format($tip_rate_garcons + $tip_rate_equipe, 2, ',', '.'), ENT_QUOTES, 'UTF-8') ?>%</strong>. A soma não pode exceder 100%.</p>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check2-circle" aria-hidden="true"></i> Salvar regras da taxa</button>
                </div>
            </form>
        </div>
    </div>

    <?php endif; ?>

    <?php if ($adminPage === 'funcionarios'): ?>
    <!-- Card: Desempenho dos Garçons -->
    <div class="card mb-4">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="card-title mb-0"><i class="bi bi-graph-up" aria-hidden="true"></i> Desempenho dos garçons</h5>
                <div class="d-flex gap-2 align-items-center flex-wrap">
                    <div class="btn-group btn-group-sm" role="group">
                        <button type="button" class="btn btn-outline-secondary" onclick="setPeriodoRapido('hoje')">Hoje</button>
                        <button type="button" class="btn btn-outline-secondary" onclick="setPeriodoRapido('semana')">Esta Semana</button>
                        <button type="button" class="btn btn-outline-secondary" onclick="setPeriodoRapido('mes')">Este Mês</button>
                    </div>
                    <input type="date" id="data-inicio-garcons" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" style="width: 150px;">
                    <input type="date" id="data-fim-garcons" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" style="width: 150px;">
                    <button class="btn btn-primary btn-sm" onclick="atualizarDesempenhoGarcons()"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Atualizar</button>
                </div>
            </div>
            <div id="garcons-performance">
                <div class="text-center py-4" id="garcons-loading">Carregando dados...</div>
            </div>
        </div>
    </div>

    <!-- Card: Gerenciar funcionários -->
    <div class="card mb-4">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="card-title mb-0"><i class="bi bi-person-lines-fill" aria-hidden="true"></i> Funcionários</h5>
                <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#garcomModal" onclick="novoGarcom()"><i class="bi bi-person-plus" aria-hidden="true"></i> Novo funcionário</button>
            </div>
            <form method="GET" class="row g-2 align-items-end mb-3">
                <div class="col-sm-5 col-md-4">
                    <label for="filtro-categoria-funcionario" class="form-label">Filtrar por categoria</label>
                    <select class="form-select" id="filtro-categoria-funcionario" name="categoria" onchange="this.form.submit()" <?= $hasFuncionarioCategoriaColumn ? '' : 'disabled' ?>>
                        <option value="todas" <?= $filtroCategoriaFuncionario === 'todas' ? 'selected' : '' ?>>Todas</option>
                        <?php foreach ($categoriasFuncionarios as $categoriaValor => $categoriaNome): ?>
                        <option value="<?= htmlspecialchars($categoriaValor, ENT_QUOTES, 'UTF-8') ?>" <?= $filtroCategoriaFuncionario === $categoriaValor ? 'selected' : '' ?>>
                            <?= htmlspecialchars($categoriaNome, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-5 col-md-4">
                    <label for="filtro-status-funcionario" class="form-label">Exibir</label>
                    <select class="form-select" id="filtro-status-funcionario" name="status" onchange="this.form.submit()">
                        <option value="ativos" <?= $filtroStatusFuncionario === 'ativos' ? 'selected' : '' ?>>Ativos</option>
                        <option value="inativos" <?= $filtroStatusFuncionario === 'inativos' ? 'selected' : '' ?>>Inativos (ocultos)</option>
                        <option value="todos" <?= $filtroStatusFuncionario === 'todos' ? 'selected' : '' ?>>Todos</option>
                    </select>
                </div>
            </form>
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th>Nome</th>
                            <th>Categoria</th>
                            <th>Código</th>
                            <th>Status</th>
                            <th>Criado em</th>
                            <th>Conta vinculada</th>
                            <th>Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($funcionarios)): ?>
                        <tr>
                            <td colspan="7" class="text-center text-muted">Nenhum funcionário encontrado.</td>
                        </tr>
                        <?php endif; ?>
                        <?php foreach ($funcionarios as $funcionario): ?>
                        <tr>
                            <td><?= htmlspecialchars($funcionario['nome'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($categoriasFuncionarios[$funcionario['categoria']] ?? $funcionario['categoria'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($funcionario['codigo'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <span class="badge bg-<?= $funcionario['ativo'] ? 'success' : 'secondary' ?>">
                                    <?= $funcionario['ativo'] ? 'Ativo' : 'Inativo' ?>
                                </span>
                            </td>
                            <td><?= date('d/m/Y', strtotime($funcionario['created_at'])) ?></td>
                            <td>
                                <?php if ($hasGarcomUsuarioColumn): ?>
                                <form method="POST" class="d-flex gap-1">
                                    <input type="hidden" name="action" value="save_garcom_usuario">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="garcom_id" value="<?= (int) $funcionario['id'] ?>">
                                    <select class="form-select form-select-sm" name="usuario_id" aria-label="Conta de usuário vinculada ao funcionário <?= htmlspecialchars($funcionario['nome'], ENT_QUOTES, 'UTF-8') ?>">
                                        <option value="0">Sem vínculo</option>
                                        <?php foreach ($usuariosVinculaveis as $usuarioVinculavel): ?>
                                        <option value="<?= (int) $usuarioVinculavel['id'] ?>" <?= (int) $funcionario['usuario_id'] === (int) $usuarioVinculavel['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($usuarioVinculavel['nome'] . ' (' . $usuarioVinculavel['email'] . ')' . ((int) $usuarioVinculavel['ativo'] ? '' : ' — inativo'), ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-sm btn-outline-primary">Vincular</button>
                                </form>
                                    <?php else: ?>
                                    <span class="text-muted small">Migração de vínculo pendente</span>
                                    <?php endif; ?>
                            </td>
                            <td>
                                <button
                                    type="button"
                                    class="btn btn-sm btn-outline-primary"
                                    data-edit-funcionario
                                    data-id="<?= (int) $funcionario['id'] ?>"
                                    data-nome="<?= htmlspecialchars($funcionario['nome'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-email="<?= htmlspecialchars($funcionario['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                    data-codigo="<?= htmlspecialchars($funcionario['codigo'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                    data-categoria="<?= htmlspecialchars($funcionario['categoria'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-ativo="<?= (int) $funcionario['ativo'] ?>"
                                    data-bs-toggle="modal"
                                    data-bs-target="#garcomModal"
                                ><i class="bi bi-pencil" aria-hidden="true"></i> Editar</button>
                                <form method="POST" class="d-inline" onsubmit="return confirm('<?= $funcionario['ativo'] ? 'Excluir este funcionário da lista? O histórico será preservado.' : 'Reativar este funcionário?' ?>')">
                                    <input type="hidden" name="action" value="toggle_garcom">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="id" value="<?= (int) $funcionario['id'] ?>">
                                    <button type="submit" class="btn btn-sm <?= $funcionario['ativo'] ? 'btn-outline-danger' : 'btn-outline-success' ?>">
                                        <i class="bi <?= $funcionario['ativo'] ? 'bi-trash' : 'bi-person-check' ?>" aria-hidden="true"></i>
                                        <?= $funcionario['ativo'] ? 'Excluir da lista' : 'Reativar' ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<!-- Modal Funcionário -->
<div class="modal fade" id="garcomModal" tabindex="-1" aria-labelledby="garcomModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="garcomModalTitle"><i class="bi bi-person-badge" aria-hidden="true"></i> Novo funcionário</h5>
                    <p class="mb-0 mt-1 small text-muted">Cada funcionário pertence a uma categoria operacional.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <form method="POST" id="garcomForm">
                <div class="modal-body">
                    <input type="hidden" name="action" value="save_garcom">
                    <input type="hidden" name="id" id="garcom_id">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                    
                    <div class="mb-3">
                        <label for="garcom_nome" class="form-label">Nome *</label>
                        <input type="text" class="form-control" id="garcom_nome" name="nome" required>
                    </div>

                    <div class="mb-3">
                        <label for="garcom_email" class="form-label">E-mail</label>
                        <input type="email" class="form-control" id="garcom_email" name="email" maxlength="190">
                    </div>
                    
                    <div class="mb-3">
                        <label for="garcom_codigo" class="form-label">Código</label>
                        <input type="text" class="form-control" id="garcom_codigo" name="codigo">
                    </div>
                    <div class="mb-3">
                        <label for="funcionario_categoria" class="form-label">Categoria *</label>
                        <select class="form-select" id="funcionario_categoria" name="categoria" required <?= $hasFuncionarioCategoriaColumn ? '' : 'disabled' ?>>
                            <?php foreach ($categoriasFuncionarios as $categoriaValor => $categoriaNome): ?>
                            <option value="<?= htmlspecialchars($categoriaValor, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($categoriaNome, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="garcom_ativo" name="ativo" checked>
                        <label class="form-check-label" for="garcom_ativo">Ativo</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle" aria-hidden="true"></i> Cancelar</button>
                    <button type="submit" class="btn btn-primary" <?= $hasFuncionarioCategoriaColumn ? '' : 'disabled' ?>><i class="bi bi-check2-circle" aria-hidden="true"></i> Salvar funcionário</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php endif; ?>

<?php if (in_array($adminPage, ['usuarios', 'taxa-servico'], true)): ?>
<script src="<?= PathConfig::modules('admin/') ?>admin.js?v=<?= filemtime(__DIR__ . '/admin.js') ?>"></script>
<?php endif; ?>

<?php if ($adminPage === 'funcionarios'): ?>
<!-- Fetch and render performance dos garçons -->
<script>
function formatCurrency(v) {
    return v.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
}

function escapeHtml(value) {
    const element = document.createElement('span');
    element.textContent = value == null ? '' : String(value);
    return element.innerHTML;
}

function formatPeriod(dataInicio, dataFim) {
    if (dataInicio === dataFim) {
        return new Date(dataInicio + 'T00:00:00').toLocaleDateString('pt-BR');
    }
    return new Date(dataInicio + 'T00:00:00').toLocaleDateString('pt-BR') + ' a ' + new Date(dataFim + 'T00:00:00').toLocaleDateString('pt-BR');
}

function carregarDesempenhoGarcons() {
    const container = document.getElementById('garcons-performance');
    const loading = document.getElementById('garcons-loading');
    const dataInicio = document.getElementById('data-inicio-garcons').value;
    const dataFim = document.getElementById('data-fim-garcons').value;
    const apiUrl = '<?= PathConfig::api("garcons.php") ?>';
    
    const url = `${apiUrl}?data_inicio=${dataInicio}&data_fim=${dataFim}`;
    
    if (!loading) {
        container.innerHTML = '<div class="text-center py-4">Carregando dados...</div>';
    }

    fetch(url)
        .then(r => r.json())
        .then(data => {
            if (data.error) {
                container.innerHTML = '<div class="alert alert-danger">Erro: ' + data.error + '</div>';
                return;
            }

            const avg = data.average || 0;
            const periodo = formatPeriod(data.data_inicio, data.data_fim);
            let html = '';
            html += '<p class="small text-muted">Período: <strong>' + periodo + '</strong> • Comandas atribuídas por itens: <strong>' + data.total_comandas + '</strong> • Garçons com vendas: <strong>' + data.active_garcons + '</strong> • Média: <strong>' + avg + '</strong> • Comissões históricas de antes da taxa de serviço unificada</p>';
            html += '<div class="table-responsive"><table class="table table-sm align-middle">';
            html += '<thead><tr><th>Garçom</th><th>Comandas</th><th>Performance</th><th>Vendas</th><th>Comissão histórica</th><th>Classificação</th></tr></thead><tbody>';

            data.garcons.forEach(g => {
                const pct = g.percent_of_average !== null ? g.percent_of_average : 0;
                const barValue = Math.min(pct, 200);
                const badgeClass = g.badge ? 'badge bg-' + g.badge : 'badge bg-secondary';
                html += '<tr>';
                const origem = 'Conta';
                html += '<td><small class="text-muted">' + origem + (g.codigo ? ' · ' + escapeHtml(g.codigo) : '') + '</small><br>' + escapeHtml(g.nome) + '</td>';
                html += '<td>' + g.comandas + '</td>';
                html += '<td style="min-width:220px">';
                html += '<div class="d-flex align-items-center">';
                html += '<div class="progress flex-grow-1 me-2" style="height:12px"><div class="progress-bar" role="progressbar" style="width:' + barValue + '%" aria-valuenow="' + barValue + '" aria-valuemin="0" aria-valuemax="200"></div></div>';
                html += '<small class="text-muted">' + (g.percent_of_average !== null ? g.percent_of_average + '%':'-') + '</small>';
                html += '</div></td>';
                html += '<td>' + formatCurrency(g.vendas_total) + '</td>';
                html += '<td>' + formatCurrency(g.comissao) + '</td>';
                html += '<td><span class="' + badgeClass + '">' + escapeHtml(g.classification) + '</span></td>';
                html += '</tr>';
            });

            html += '</tbody></table></div>';
            container.innerHTML = html;
        })
        .catch(err => {
            container.innerHTML = '<div class="alert alert-danger">Erro ao carregar dados</div>';
            console.error(err);
        });
}

function atualizarDesempenhoGarcons() {
    carregarDesempenhoGarcons();
}

function setPeriodoRapido(periodo) {
    const dataInicioInput = document.getElementById('data-inicio-garcons');
    const dataFimInput = document.getElementById('data-fim-garcons');
    const hoje = new Date();
    
    switch(periodo) {
        case 'hoje':
            const hojeStr = hoje.toISOString().split('T')[0];
            dataInicioInput.value = hojeStr;
            dataFimInput.value = hojeStr;
            break;
            
        case 'semana':
            const inicioSemana = new Date(hoje);
            inicioSemana.setDate(hoje.getDate() - hoje.getDay() + 1); // Segunda-feira
            dataInicioInput.value = inicioSemana.toISOString().split('T')[0];
            dataFimInput.value = hoje.toISOString().split('T')[0];
            break;
            
        case 'mes':
            const inicioMes = new Date(hoje.getFullYear(), hoje.getMonth(), 1);
            dataInicioInput.value = inicioMes.toISOString().split('T')[0];
            dataFimInput.value = hoje.toISOString().split('T')[0];
            break;
    }
    
    carregarDesempenhoGarcons();
}

document.addEventListener('DOMContentLoaded', function () {
    carregarDesempenhoGarcons();
    document.querySelectorAll('[data-edit-funcionario]').forEach((button) => {
        button.addEventListener('click', function () {
            editarGarcom(
                this.dataset.id,
                this.dataset.nome,
                this.dataset.email,
                this.dataset.codigo,
                this.dataset.categoria,
                this.dataset.ativo
            );
        });
    });
});

function novoGarcom() {
    definirTituloGarcom('Novo funcionário', 'bi-person-plus');
    document.getElementById('garcomForm').reset();
    document.getElementById('garcom_id').value = '';
    document.getElementById('garcom_ativo').checked = true;
    document.getElementById('funcionario_categoria').value = 'garcom';
}

function editarGarcom(id, nome, email, codigo, categoria, ativo) {
    definirTituloGarcom('Editar funcionário', 'bi-pencil-square');
    document.getElementById('garcom_id').value = id;
    document.getElementById('garcom_nome').value = nome;
    document.getElementById('garcom_email').value = email || '';
    document.getElementById('garcom_codigo').value = codigo;
    document.getElementById('funcionario_categoria').value = categoria;
    document.getElementById('garcom_ativo').checked = ativo == 1;
}

function definirTituloGarcom(texto, icone) {
    const titulo = document.getElementById('garcomModalTitle');
    const elementoIcone = document.createElement('i');
    elementoIcone.className = `bi ${icone}`;
    elementoIcone.setAttribute('aria-hidden', 'true');
    titulo.replaceChildren(elementoIcone, document.createTextNode(` ${texto}`));
}
</script>
<?php endif; ?>

<?php if ($adminPage === 'mapa-mesas'): ?>
<?php if ($tip_config_error !== ''): ?>
    <p class="container alert alert-danger mt-3" role="alert"><?= htmlspecialchars($tip_config_error, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<!-- Card: Editor de Layout do Salão -->
<div class="card mb-4">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2 py-3">
        <div>
            <h5 class="card-title mb-1"><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i> Editor de Layout do Salão</h5>
            <p class="text-muted small mb-0">Arraste as mesas para posicioná-las. Clique em uma mesa para editar. Salve ao terminar.</p>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <form method="POST" class="d-flex align-items-center gap-2 mb-0">
                <input type="hidden" name="action" value="toggle_mapa_mesas">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="form-check form-switch mb-0">
                    <input class="form-check-input" type="checkbox" role="switch" id="usar_mapa_mesas"
                           name="usar_mapa_mesas" value="1" <?= $usar_mapa_mesas ? 'checked' : '' ?>
                           onchange="this.form.submit()">
                    <label class="form-check-label small" for="usar_mapa_mesas">
                        <?= $usar_mapa_mesas ? 'Mapa ativado' : 'Mapa desativado' ?>
                    </label>
                </div>
            </form>
            <button id="btnNovaMesaEditor" class="btn btn-primary btn-sm">
                <i class="bi bi-plus-circle" aria-hidden="true"></i> Nova mesa
            </button>
            <button id="btnSalvarLayout" class="btn btn-success btn-sm">
                <i class="bi bi-floppy" aria-hidden="true"></i> Salvar layout
            </button>
        </div>
    </div>
    <div class="card-body p-0">
        <!-- Toolbar canvas -->
        <div class="le-toolbar">
            <div id="layoutAmbienteTabs" class="le-tabs" role="tablist" aria-label="Ambientes"></div>
            <div class="le-tool-group" role="group" aria-label="Ferramentas">
                <button class="le-tool-btn le-tool--active" data-tool="select" title="Selecionar / Mover" aria-label="Selecionar">
                    <i class="bi bi-cursor"></i>
                </button>
                <button class="le-tool-btn" data-tool="linha" title="Desenhar linha / divisória" aria-label="Linha">
                    <i class="bi bi-slash-lg"></i>
                </button>
                <button class="le-tool-btn" data-tool="texto" title="Adicionar texto / rótulo" aria-label="Texto">
                    <i class="bi bi-fonts"></i>
                </button>
                <label class="le-color-label" title="Cor do elemento">
                    <i class="bi bi-palette"></i>
                    <input type="color" id="leCorPicker" value="#475569" aria-label="Cor">
                </label>
            </div>
            <div class="le-zoom-controls">
                <button id="btnZoomOut" class="le-zoom-btn" title="Diminuir zoom" aria-label="Diminuir zoom"><i class="bi bi-dash"></i></button>
                <button id="btnZoomReset" class="le-zoom-btn" title="Resetar zoom" aria-label="Resetar zoom"><i class="bi bi-aspect-ratio"></i></button>
                <button id="btnZoomIn" class="le-zoom-btn" title="Aumentar zoom" aria-label="Aumentar zoom"><i class="bi bi-plus"></i></button>
            </div>
            <span id="layoutStatus" class="layout-status layout-status--info" aria-live="polite"></span>
        </div>
        <!-- Canvas -->
        <div id="layoutCanvasWrap" class="le-canvas-wrap" style="touch-action:none">
            <div id="layoutCanvas" class="le-canvas le-grid"></div>
            <svg id="layoutSvg" class="le-svg" xmlns="http://www.w3.org/2000/svg"
                 width="1400" height="900" aria-hidden="true"></svg>
        </div>
        <!-- Tabela lista -->
        <div class="table-responsive px-3 pb-3">
            <table class="table table-sm align-middle mt-3">
                <thead>
                    <tr>
                        <th>Número</th><th>Ambiente</th><th>Formato</th><th>Posição (X,Y)</th><th>Status</th><th>Ações</th>
                    </tr>
                </thead>
                <tbody id="mesas-tbody">
                    <tr><td colspan="6" class="text-center text-muted">Carregando...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Mesa -->
<div class="modal fade" id="mesaModal" tabindex="-1" aria-labelledby="mesaModalTitle" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="mesaModalTitle"><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i> Mesa</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="mesa_id">
                <div class="mb-3">
                    <label for="mesa_numero" class="form-label">Número *</label>
                    <input type="text" class="form-control" id="mesa_numero" maxlength="20" required>
                </div>
                <div class="mb-3">
                    <label for="mesa_ambiente" class="form-label">Ambiente</label>
                    <input type="text" class="form-control" id="mesa_ambiente" value="Salão Principal" maxlength="50">
                </div>
                <div class="mb-3">
                    <label for="mesa_formato" class="form-label">Formato</label>
                    <select class="form-select" id="mesa_formato">
                        <option value="quadrada">Quadrada</option>
                        <option value="redonda">Redonda</option>
                        <option value="retangular">Retangular</option>
                    </select>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col">
                        <label for="mesa_largura" class="form-label">Largura (px)</label>
                        <input type="number" class="form-control" id="mesa_largura" value="60" min="40" max="200">
                    </div>
                    <div class="col">
                        <label for="mesa_altura" class="form-label">Altura (px)</label>
                        <input type="number" class="form-control" id="mesa_altura" value="60" min="40" max="200">
                    </div>
                </div>
                <div class="row g-2">
                    <div class="col">
                        <label for="mesa_x" class="form-label">Posição X</label>
                        <input type="number" class="form-control" id="mesa_x" value="0" min="0">
                    </div>
                    <div class="col">
                        <label for="mesa_y" class="form-label">Posição Y</label>
                        <input type="number" class="form-control" id="mesa_y" value="0" min="0">
                    </div>
                </div>
                <p id="mesa_erro" class="text-danger mt-2" hidden></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-primary" onclick="salvarMesa()">Salvar mesa</button>
            </div>
        </div>
    </div>
</div>

<script>
window.layoutEditorConfig = {
    mapaMesasUrl:  '<?= PathConfig::api('mapa_mesas.php') ?>',
    salvarMesaUrl: '<?= PathConfig::api('salvar_mesa.php') ?>',
    deletarMesaUrl:'<?= PathConfig::api('deletar_mesa.php') ?>',
    salvarLayoutUrl:'<?= PathConfig::api('salvar_layout.php') ?>',
    csrfToken: <?= json_encode($_SESSION['csrf_admin_user']) ?>
};
</script>
<script src="<?= PathConfig::modules('admin/') ?>layout-editor.js?v=<?= filemtime(__DIR__ . '/layout-editor.js') ?>"></script>
<?php endif; ?>

</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>