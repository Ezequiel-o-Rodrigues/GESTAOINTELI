<?php
require_once __DIR__ . '/../../includes/permissions.php';
$adminPage = $adminPage ?? 'inicio';
requireModuleAccess(in_array($adminPage, ['funcionarios', 'taxa-servico'], true) ? 'rh' : 'admin');
$isRhArea = in_array($adminPage, ['funcionarios', 'taxa-servico'], true);
$isRhUser = currentUserRole() === 'rh';

require_once PathConfig::config('database.php');
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/turnos-config.php';

$adminRoutes = [
    'inicio' => PathConfig::modules('admin/'),
    'usuarios' => PathConfig::modules('admin/usuarios.php'),
    'turnos' => PathConfig::modules('admin/turnos.php'),
    'pagamentos' => PathConfig::modules('admin/pagamentos.php'),
    'taxa-servico' => PathConfig::modules('admin/taxa-servico.php'),
    'funcionarios' => PathConfig::modules('admin/funcionarios.php'),
    'metas' => PathConfig::modules('admin/metas.php'),
    'rh' => PathConfig::modules('rh/'),
    'mapa-mesas' => PathConfig::modules('admin/mapa-mesas.php'),
    'impressoras' => PathConfig::modules('admin/impressoras.php')
];
$adminPage = isset($adminRoutes[$adminPage]) ? $adminPage : 'inicio';
$adminRedirectUrl = $isRhUser
    ? PathConfig::modules('rh/' . ($adminPage === 'funcionarios' ? 'funcionarios.php' : 'taxa-servico.php'))
    : $adminRoutes[$adminPage];
$adminPageTitles = [
    'usuarios' => 'Usuários',
    'turnos' => 'Turnos',
    'pagamentos' => 'Pagamentos',
    'taxa-servico' => 'Taxa de serviço',
    'funcionarios' => 'Funcionários',
    'metas' => 'Metas e pagamentos',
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

$hasTeamRateioColumn = adminColumnExists($db, 'usuarios', 'participa_rateio_equipe');
$hasFuncionarioTable = adminColumnExists($db, 'funcionarios', 'id');
$hasFuncionarioSalaryColumn = adminColumnExists($db, 'funcionarios', 'salario');
$hasUsuarioFuncionarioColumn = adminColumnExists($db, 'usuarios', 'funcionario_id');
$hasShiftConfigTable = adminColumnExists($db, 'turnos_configurados', 'id')
    && adminColumnExists($db, 'turnos_caixa', 'turno_configuracao_id')
    && adminColumnExists($db, 'turnos_caixa', 'turno_nome_snapshot')
    && adminColumnExists($db, 'turnos_caixa', 'abertura_excepcional_justificativa')
    && adminColumnExists($db, 'turnos_caixa', 'turno_hora_inicio_snapshot')
    && adminColumnExists($db, 'turnos_caixa', 'turno_hora_fim_snapshot');
$hasShiftRosterTable = adminColumnExists($db, 'funcionarios_turnos', 'funcionario_id')
    && adminColumnExists($db, 'funcionarios_turnos', 'turno_configuracao_id');
$turnosParaFuncionarios = [];
if (adminColumnExists($db, 'turnos_configurados', 'id')) {
    $turnosParaFuncionarios = $db->query(
        "SELECT id, nome, TIME_FORMAT(hora_inicio, '%H:%i') AS hora_inicio,
                TIME_FORMAT(hora_fim, '%H:%i') AS hora_fim
         FROM turnos_configurados
         ORDER BY hora_inicio, id"
    )->fetchAll(PDO::FETCH_ASSOC);
}
$funcionariosPorTurno = [];
if ($hasShiftRosterTable) {
    $stmt = $db->query('SELECT funcionario_id, turno_configuracao_id FROM funcionarios_turnos');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $vinculoTurno) {
        $funcionariosPorTurno[(int) $vinculoTurno['funcionario_id']][] = (int) $vinculoTurno['turno_configuracao_id'];
    }
}
$stmt = $db->prepare("SELECT valor FROM configuracoes_sistema WHERE chave = 'payment_mode'");
$stmt->execute();
$paymentMode = $stmt->fetchColumn();
$paymentMode = is_string($paymentMode) && in_array($paymentMode, ['cashier', 'table', 'both'], true)
    ? $paymentMode
    : 'cashier';
$stmt = $db->prepare("SELECT valor FROM configuracoes_sistema WHERE chave = 'auto_close_turnos'");
$stmt->execute();
$autoCloseShifts = $stmt->fetchColumn() === '1';
$categoriasFuncionarios = [
    'cozinha' => 'Cozinha',
    'cumim' => 'Cumim',
    'garcom' => 'Garçom',
    'limpeza' => 'Limpeza',
    'caixa' => 'Caixa',
    'admin' => 'Administração',
    'estoque' => 'Estoque',
    'rh' => 'Recursos Humanos',
    'outro' => 'Outro'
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
            'save_user', 'toggle_user', 'delete_user', 'save_tip_settings', 'save_funcionario_usuario',
            'save_garcom', 'toggle_garcom', 'remove_garcom', 'toggle_mapa_mesas', 'save_turnos_config',
            'save_payment_mode'
        ], true)
            && !hash_equals($_SESSION['csrf_admin_user'], (string) ($_POST['csrf_token'] ?? ''))) {
            throw new Exception('A sessão do formulário expirou. Atualize a página e tente novamente.');
        }

        if (currentUserRole() === 'rh') {
            $rhAllowedActions = $adminPage === 'funcionarios'
                ? ['save_garcom', 'toggle_garcom', 'remove_garcom']
                : ($adminPage === 'taxa-servico' ? ['save_tip_settings'] : []);
            if (!in_array($action, $rhAllowedActions, true)) {
                throw new Exception('Seu perfil não tem permissão para esta operação.');
            }
        }

        if ($action === 'save_user') {
            if (!$hasFuncionarioTable || !$hasUsuarioFuncionarioColumn) {
                throw new Exception('Execute migracao_normalizacao_funcionarios.sql antes de cadastrar ou editar contas de acesso.');
            }
            $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
            $nome = trim((string) ($_POST['nome'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $perfil = strtolower(trim((string) ($_POST['perfil'] ?? 'caixa')));
            $funcionarioIdRaw = trim((string) ($_POST['funcionario_id'] ?? ''));
            $funcionarioId = $funcionarioIdRaw === ''
                ? null
                : filter_var($funcionarioIdRaw, FILTER_VALIDATE_INT);
            $ativo = isset($_POST['ativo']) ? 1 : 0;
            $senha = (string) ($_POST['senha'] ?? '');
            $funcionarioAtualId = null;
            if ($id !== null) {
                $stmt = $db->prepare('SELECT funcionario_id FROM usuarios WHERE id = ?');
                $stmt->execute([$id]);
                $funcionarioAtualId = $stmt->fetchColumn();
                if ($funcionarioAtualId === false) {
                    throw new Exception('Usuário não encontrado.');
                }
            }

            if ($nome === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Informe um nome e um e-mail válido.');
            }
            if (!in_array($perfil, ['admin', 'rh', 'caixa', 'estoque', 'garcom'], true)) {
                throw new Exception('Perfil inválido.');
            }
            $categoriasPorPerfil = [
                'admin' => 'admin',
                'rh' => 'rh',
                'caixa' => 'caixa',
                'estoque' => 'estoque',
                'garcom' => 'garcom'
            ];
            if ($perfil !== 'rh' || $funcionarioId !== null) {
                if ($funcionarioId === false || $funcionarioId === null || $funcionarioId < 1) {
                    throw new Exception('Selecione o funcionário que terá acesso ao sistema.');
                }
                $stmt = $db->prepare('SELECT categoria, ativo FROM funcionarios WHERE id = ?');
                $stmt->execute([$funcionarioId]);
                $funcionarioConta = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$funcionarioConta
                    || ((int) $funcionarioConta['ativo'] !== 1 && (int) $funcionarioAtualId !== (int) $funcionarioId)) {
                    throw new Exception('O funcionário selecionado não existe ou está inativo.');
                }
                if ($funcionarioConta['categoria'] !== $categoriasPorPerfil[$perfil]) {
                    throw new Exception('O perfil de acesso deve corresponder à categoria do funcionário.');
                }
                if ($perfil === 'garcom') {
                    $stmt = $db->prepare('SELECT id FROM garcons WHERE funcionario_id = ? AND ativo = 1');
                    $stmt->execute([$funcionarioId]);
                    if (!$stmt->fetchColumn()) {
                        throw new Exception('Edite o funcionário e informe um código ativo antes de criar a conta de garçom.');
                    }
                }
                $stmt = $db->prepare('SELECT id FROM usuarios WHERE funcionario_id = ? AND id <> ?');
                $stmt->execute([$funcionarioId, $id ?? 0]);
                if ($stmt->fetchColumn()) {
                    throw new Exception('Este funcionário já possui uma conta de acesso vinculada.');
                }
            }
            if (($id === null || $senha !== '') && strlen($senha) < 8) {
                throw new Exception('A senha deve ter pelo menos 8 caracteres.');
            }

            $db->beginTransaction();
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

                $fields = ['nome = ?', 'email = ?', 'perfil = ?', 'ativo = ?', 'funcionario_id = ?'];
                $values = [$nome, $email, $perfil, $ativo, $funcionarioId];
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
                $columns = ['nome', 'email', 'senha', 'perfil', 'ativo', 'funcionario_id', 'created_at'];
                $placeholders = ['?', '?', '?', '?', '?', '?', 'NOW()'];
                $values = [$nome, $email, password_hash($senha, PASSWORD_DEFAULT), $perfil, $ativo, $funcionarioId];
                $stmt = $db->prepare(
                    'INSERT INTO usuarios (' . implode(', ', $columns) . ')
                     VALUES (' . implode(', ', $placeholders) . ')'
                );
                $stmt->execute($values);
                $_SESSION['sucesso'] = 'Usuário criado com sucesso.';
            }
            $db->commit();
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
                && (!$hasFuncionarioTable || !$hasUsuarioFuncionarioColumn)) {
                throw new Exception('Execute migracao_normalizacao_funcionarios.sql antes de ativar o rateio por categoria.');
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

        if ($action === 'save_payment_mode') {
            if ($adminPage !== 'pagamentos') {
                throw new Exception('A configuração de pagamento só pode ser alterada na tela de pagamentos.');
            }
            $mode = (string) ($_POST['payment_mode'] ?? '');
            if (!in_array($mode, ['cashier', 'table', 'both'], true)) {
                throw new Exception('Selecione uma modalidade de pagamento válida.');
            }
            $stmt = $db->prepare(
                'INSERT INTO configuracoes_sistema (chave, valor, descricao)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE valor = VALUES(valor), updated_at = NOW()'
            );
            $stmt->execute([
                'payment_mode',
                $mode,
                'Define se o pagamento da comanda ocorre no caixa, na mesa ou em ambos'
            ]);
            $_SESSION['sucesso'] = 'Modalidade de pagamento salva.';
            header('Location: ' . $adminRedirectUrl);
            exit;
        }

        if ($action === 'save_turnos_config') {
            if (!$hasShiftConfigTable) {
                throw new Exception('Execute migracao_turnos_operacionais_configuraveis.sql e migracao_fluxos_operacionais_restaurante.sql antes de configurar os turnos.');
            }
            $turnosEnviados = $_POST['turnos'] ?? null;
            if (!is_array($turnosEnviados)) {
                throw new Exception('Informe ao menos um turno com horários válidos.');
            }
            $turnos = normalizarTurnosConfigurados($turnosEnviados);
            $stmt = $db->query('SELECT id FROM turnos_configurados');
            $existingIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            foreach ($turnos as $turno) {
                if ($turno['id'] !== null && !in_array($turno['id'], $existingIds, true)) {
                    throw new Exception('Um dos turnos enviados não existe mais. Atualize a página e tente novamente.');
                }
            }

            $db->beginTransaction();
            $retainedIds = [];
            $newShiftIds = [];
            foreach ($turnos as $turno) {
                if ($turno['id'] === null) {
                    $stmt = $db->prepare(
                        'INSERT INTO turnos_configurados (nome, hora_inicio, hora_fim) VALUES (?, ?, ?)'
                    );
                    $stmt->execute([$turno['nome'], $turno['hora_inicio'], $turno['hora_fim']]);
                    $retainedIds[] = (int) $db->lastInsertId();
                    $newShiftIds[] = (int) $db->lastInsertId();
                } else {
                    $stmt = $db->prepare(
                        'UPDATE turnos_configurados SET nome = ?, hora_inicio = ?, hora_fim = ? WHERE id = ?'
                    );
                    $stmt->execute([
                        $turno['nome'],
                        $turno['hora_inicio'],
                        $turno['hora_fim'],
                        $turno['id']
                    ]);
                    $retainedIds[] = $turno['id'];
                }
            }
            $placeholders = implode(', ', array_fill(0, count($retainedIds), '?'));
            $stmt = $db->prepare("DELETE FROM turnos_configurados WHERE id NOT IN ({$placeholders})");
            $stmt->execute($retainedIds);
            if ($hasShiftRosterTable) {
                $stmt = $db->prepare(
                    'INSERT IGNORE INTO funcionarios_turnos (funcionario_id, turno_configuracao_id)
                     SELECT id, ? FROM funcionarios WHERE ativo = 1'
                );
                foreach ($newShiftIds as $newShiftId) {
                    $stmt->execute([$newShiftId]);
                }
                $stmt = $db->prepare(
                    "DELETE FROM funcionarios_turnos
                     WHERE turno_configuracao_id NOT IN ({$placeholders})"
                );
                $stmt->execute($retainedIds);
            }
            $stmt = $db->prepare(
                'INSERT INTO configuracoes_sistema (chave, valor, descricao)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE valor = VALUES(valor), updated_at = NOW()'
            );
            $stmt->execute([
                'auto_close_turnos',
                isset($_POST['auto_close_turnos']) ? '1' : '0',
                'Fecha automaticamente o turno operacional no horario configurado quando nao ha comandas abertas'
            ]);
            $db->commit();
            $_SESSION['sucesso'] = 'Turnos e horários salvos. O Caixa identificará o turno vigente automaticamente.';
            header('Location: ' . $adminRedirectUrl);
            exit;
        }

        if ($action === 'save_funcionario_usuario') {
            if (!$hasFuncionarioTable || !$hasUsuarioFuncionarioColumn) {
                throw new Exception('Execute migracao_normalizacao_funcionarios.sql para habilitar o vínculo das contas.');
            }
            $funcionarioId = filter_var($_POST['funcionario_id'] ?? null, FILTER_VALIDATE_INT);
            $usuarioId = filter_var($_POST['usuario_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$funcionarioId || $funcionarioId < 1 || $usuarioId === false || $usuarioId < 0) {
                throw new Exception('Selecione um funcionário e uma conta válidos.');
            }
            $stmt = $db->prepare('SELECT categoria, ativo FROM funcionarios WHERE id = ?');
            $stmt->execute([$funcionarioId]);
            $funcionarioVinculo = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$funcionarioVinculo) {
                throw new Exception('Funcionário não encontrado.');
            }
            $categoriaFuncionario = $funcionarioVinculo['categoria'];
            $perfilPorCategoria = [
                'admin' => 'admin',
                'rh' => 'rh',
                'caixa' => 'caixa',
                'estoque' => 'estoque',
                'garcom' => 'garcom'
            ];
            $stmt = $db->prepare('SELECT id FROM usuarios WHERE funcionario_id = ?');
            $stmt->execute([$funcionarioId]);
            $usuarioAtualId = $stmt->fetchColumn();
            if ($usuarioId > 0) {
                $stmt = $db->prepare('SELECT id, perfil, funcionario_id FROM usuarios WHERE id = ?');
                $stmt->execute([$usuarioId]);
                $usuarioVinculado = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$usuarioVinculado) {
                    throw new Exception('A conta vinculada não existe.');
                }
                if ((int) $funcionarioVinculo['ativo'] !== 1
                    && (int) $usuarioVinculado['funcionario_id'] !== (int) $funcionarioId) {
                    throw new Exception('Ative o funcionário antes de vinculá-lo a uma conta.');
                }
                if (!isset($perfilPorCategoria[$categoriaFuncionario])
                    || $usuarioVinculado['perfil'] !== $perfilPorCategoria[$categoriaFuncionario]) {
                    throw new Exception('O perfil da conta deve corresponder à categoria do funcionário.');
                }
                if ($usuarioVinculado['funcionario_id'] !== null
                    && (int) $usuarioVinculado['funcionario_id'] !== (int) $funcionarioId) {
                    throw new Exception('Esta conta já está vinculada a outro funcionário.');
                }
                if ($categoriaFuncionario === 'garcom') {
                    $stmt = $db->prepare('SELECT id FROM garcons WHERE funcionario_id = ? AND ativo = 1');
                    $stmt->execute([$funcionarioId]);
                    if (!$stmt->fetchColumn()) {
                        throw new Exception('Edite o funcionário e informe um código ativo antes de vincular a conta de garçom.');
                    }
                }
            }

            $db->beginTransaction();
            if ($usuarioAtualId !== false && (int) $usuarioAtualId !== (int) $usuarioId) {
                $stmt = $db->prepare('UPDATE usuarios SET funcionario_id = NULL WHERE id = ?');
                $stmt->execute([(int) $usuarioAtualId]);
            }
            if ($usuarioId > 0) {
                $stmt = $db->prepare('UPDATE usuarios SET funcionario_id = ? WHERE id = ?');
                $stmt->execute([$funcionarioId, $usuarioId]);
            }
            $db->commit();
            $_SESSION['sucesso'] = 'Conta vinculada ao funcionário atualizado.';
            header('Location: ' . $adminRedirectUrl);
            exit;
        }

        if ($action === 'save_garcom') {
            if (!$hasFuncionarioTable) {
                throw new Exception('Execute migracao_normalizacao_funcionarios.sql antes de cadastrar ou editar funcionários.');
            }
            if (!$hasFuncionarioSalaryColumn) {
                throw new Exception('Execute migracao_metas_pagamentos_funcionarios.sql para habilitar o salário base obrigatório.');
            }
            $id = !empty($_POST['id']) ? (int) $_POST['id'] : null;
            $nome = trim((string) ($_POST['nome'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $codigo = trim((string) ($_POST['codigo'] ?? ''));
            $categoria = (string) ($_POST['categoria'] ?? '');
            $salario = trim((string) ($_POST['salario'] ?? ''));
            $ativo = isset($_POST['ativo']) ? 1 : 0;
            $turnoIds = [];
            if ($hasShiftRosterTable) {
                $turnoIdsEnviados = $_POST['turno_ids'] ?? [];
                if (!is_array($turnoIdsEnviados)) {
                    throw new Exception('Selecione turnos válidos para o funcionário.');
                }
                $turnoIdsExistentes = array_map(
                    'intval',
                    $db->query('SELECT id FROM turnos_configurados')->fetchAll(PDO::FETCH_COLUMN)
                );
                foreach ($turnoIdsEnviados as $turnoIdRaw) {
                    $turnoId = filter_var($turnoIdRaw, FILTER_VALIDATE_INT);
                    if (!$turnoId || !in_array($turnoId, $turnoIdsExistentes, true)) {
                        throw new Exception('Um dos turnos selecionados não existe mais. Atualize a página.');
                    }
                    $turnoIds[$turnoId] = $turnoId;
                }
            }

            if ($nome === '') throw new Exception('Nome é obrigatório.');
            if ($salario === '' || !is_numeric($salario) || (float) $salario < 0 || (float) $salario > 9999999999.99) {
                throw new Exception('Informe um salário base válido, maior ou igual a zero.');
            }
            $salario = round((float) $salario, 2);
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Informe um e-mail válido para o funcionário.');
            }
            if (!array_key_exists($categoria, $categoriasFuncionarios)) {
                throw new Exception('Selecione uma categoria válida para o funcionário.');
            }
            if ($categoria === 'garcom' && ($codigo === '' || strlen($codigo) > 10)) {
                throw new Exception('Informe um código de até 10 caracteres para o garçom.');
            }

            $db->beginTransaction();
            if ($id) {
                $stmt = $db->prepare('SELECT categoria FROM funcionarios WHERE id = ?');
                $stmt->execute([$id]);
                if ($stmt->fetchColumn() === false) {
                    throw new Exception('Funcionário não encontrado.');
                }
                $perfilPorCategoria = ['admin' => 'admin', 'rh' => 'rh', 'caixa' => 'caixa', 'estoque' => 'estoque', 'garcom' => 'garcom'];
                $stmt = $db->prepare('SELECT perfil FROM usuarios WHERE funcionario_id = ?');
                $stmt->execute([$id]);
                $perfilVinculado = $stmt->fetchColumn();
                if ($perfilVinculado !== false
                    && (!isset($perfilPorCategoria[$categoria]) || $perfilVinculado !== $perfilPorCategoria[$categoria])) {
                    throw new Exception('Antes de alterar a categoria, ajuste ou remova a conta de acesso vinculada.');
                }
                $stmt = $db->prepare('UPDATE funcionarios SET nome = ?, email = ?, categoria = ?, salario = ?, ativo = ? WHERE id = ?');
                $stmt->execute([$nome, $email !== '' ? $email : null, $categoria, $salario, $ativo, $id]);
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO funcionarios (nome, email, categoria, salario, ativo, created_at)
                     VALUES (?, ?, ?, ?, ?, NOW())'
                );
                $stmt->execute([$nome, $email !== '' ? $email : null, $categoria, $salario, $ativo]);
                $id = (int) $db->lastInsertId();
            }

            $stmt = $db->prepare('SELECT id FROM garcons WHERE funcionario_id = ?');
            $stmt->execute([$id]);
            $garcomId = $stmt->fetchColumn();
            if ($categoria === 'garcom') {
                if ($garcomId !== false) {
                    $stmt = $db->prepare(
                        'UPDATE garcons SET nome = ?, codigo = ?, ativo = ? WHERE funcionario_id = ?'
                    );
                    $stmt->execute([$nome, $codigo, $ativo, $id]);
                } else {
                    $stmt = $db->prepare(
                        'INSERT INTO garcons (nome, codigo, ativo, created_at, funcionario_id)
                         VALUES (?, ?, ?, NOW(), ?)'
                    );
                    $stmt->execute([$nome, $codigo, $ativo, $id]);
                }
            } elseif ($garcomId !== false) {
                $stmt = $db->prepare('UPDATE garcons SET ativo = 0 WHERE funcionario_id = ?');
                $stmt->execute([$id]);
            }
            if ($hasShiftRosterTable) {
                $stmt = $db->prepare('DELETE FROM funcionarios_turnos WHERE funcionario_id = ?');
                $stmt->execute([$id]);
                $stmt = $db->prepare(
                    'INSERT INTO funcionarios_turnos (funcionario_id, turno_configuracao_id) VALUES (?, ?)'
                );
                foreach ($turnoIds as $turnoId) {
                    $stmt->execute([$id, $turnoId]);
                }
            }
            $db->commit();
            $_SESSION['sucesso'] = !empty($_POST['id'])
                ? 'Funcionário atualizado com sucesso.'
                : 'Funcionário criado com sucesso.';
            header('Location: ' . $adminRedirectUrl);
            exit;
        }

        if ($action === 'toggle_garcom') {
            $id = (int) ($_POST['id'] ?? 0);
            $stmt = $db->prepare('UPDATE funcionarios SET ativo = NOT ativo WHERE id = ?');
            $stmt->execute([$id]);
            $stmt = $db->prepare('UPDATE garcons SET ativo = (SELECT ativo FROM funcionarios WHERE id = ?) WHERE funcionario_id = ?');
            $stmt->execute([$id, $id]);
            $_SESSION['sucesso'] = 'Status do funcionário alterado.';
            header('Location: ' . $adminRedirectUrl);
            exit;
        }

        if ($action === 'remove_garcom') {
            $id = (int) ($_POST['id'] ?? 0);
            $stmt = $db->prepare('UPDATE funcionarios SET ativo = 0 WHERE id = ?');
            $stmt->execute([$id]);
            $stmt = $db->prepare('UPDATE garcons SET ativo = 0 WHERE funcionario_id = ?');
            $stmt->execute([$id]);
            $_SESSION['sucesso'] = 'Funcionário removido da lista.';
            header('Location: ' . $adminRedirectUrl);
            exit;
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
    $funcionariosParaConta = [];
    if ($hasFuncionarioTable && $hasUsuarioFuncionarioColumn) {
        $stmt = $db->prepare(
            'SELECT u.id, u.nome, u.email, u.perfil, u.ativo, u.funcionario_id,
                    f.nome AS funcionario_nome, u.created_at
             FROM usuarios u
             LEFT JOIN funcionarios f ON f.id = u.funcionario_id
             ORDER BY u.id DESC'
        );
        $stmt->execute();
        $usuarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt = $db->prepare(
            'SELECT f.id, f.nome, f.categoria, f.ativo, u.id AS usuario_id
             FROM funcionarios f
             LEFT JOIN usuarios u ON u.funcionario_id = f.id
             WHERE f.ativo = 1 OR u.id IS NOT NULL
             ORDER BY f.nome'
        );
        $stmt->execute();
        $funcionariosParaConta = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmt = $db->prepare('SELECT id, nome, email, perfil, ativo, NULL AS funcionario_id, NULL AS funcionario_nome, created_at FROM usuarios ORDER BY id DESC');
        $stmt->execute();
        $usuarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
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
    $funcionarios = [];
    $usuariosVinculaveis = [];
    if ($hasFuncionarioTable && $hasUsuarioFuncionarioColumn) {
        $salarioSelect = $hasFuncionarioSalaryColumn ? 'f.salario' : '0 AS salario';
        $sqlFuncionarios = 'SELECT f.id, f.nome, f.email, f.categoria, ' . $salarioSelect . ', f.ativo, f.created_at,
                                   g.codigo, u.id AS usuario_id, u.nome AS usuario_nome,
                                   u.email AS usuario_email, u.ativo AS usuario_ativo
                            FROM funcionarios f
                            LEFT JOIN garcons g ON g.funcionario_id = f.id
                            LEFT JOIN usuarios u ON u.funcionario_id = f.id';
        $condicoesFuncionarios = [];
        $paramsFuncionarios = [];
        if ($filtroCategoriaFuncionario !== 'todas') {
            $condicoesFuncionarios[] = 'f.categoria = ?';
            $paramsFuncionarios[] = $filtroCategoriaFuncionario;
        }
        if ($filtroStatusFuncionario === 'ativos') {
            $condicoesFuncionarios[] = 'f.ativo = 1';
        } elseif ($filtroStatusFuncionario === 'inativos') {
            $condicoesFuncionarios[] = 'f.ativo = 0';
        }
        if ($condicoesFuncionarios) {
            $sqlFuncionarios .= ' WHERE ' . implode(' AND ', $condicoesFuncionarios);
        }
        $sqlFuncionarios .= ' ORDER BY f.nome';
        $stmt = $db->prepare($sqlFuncionarios);
        $stmt->execute($paramsFuncionarios);
        $funcionarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt = $db->prepare('SELECT id, nome, email, perfil, ativo, funcionario_id FROM usuarios ORDER BY nome');
        $stmt->execute();
        $usuariosVinculaveis = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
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
    : $adminPageTitles[$adminPage] . ($isRhArea ? ' | Recursos Humanos' : ' | Administração');
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="container py-4<?= $isRhArea ? ' rh-module-page' : '' ?>">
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
                    <span class="module-card-icon" aria-hidden="true"><i class="bi bi-people"></i></span>
                    <span class="module-card-kicker">ADMINISTRAÇÃO</span>
                    <h2>Usuários</h2>
                    <p>Gerencie contas, perfis de acesso e permissões da equipe.</p>
                    <span class="module-card-action">Acessar usuários</span>
                </a>
                <a class="module-card module-card--violet" href="<?= htmlspecialchars($adminRoutes['turnos'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="module-card-icon" aria-hidden="true"><i class="bi bi-clock-history"></i></span>
                    <span class="module-card-kicker">ADMINISTRAÇÃO</span>
                    <h2>Turnos</h2>
                    <p>Defina a quantidade de turnos do restaurante e os horários diários de cada um.</p>
                    <span class="module-card-action">Configurar turnos</span>
                </a>
                <a class="module-card module-card--orange" href="<?= htmlspecialchars($adminRoutes['pagamentos'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="module-card-icon" aria-hidden="true"><i class="bi bi-credit-card"></i></span>
                    <span class="module-card-kicker">ADMINISTRAÇÃO</span>
                    <h2>Pagamentos</h2>
                    <p>Defina se as comandas serão pagas no caixa, na mesa ou nas duas modalidades.</p>
                    <span class="module-card-action">Configurar pagamentos</span>
                </a>
                <a class="module-card module-card--violet" href="<?= htmlspecialchars($adminRoutes['mapa-mesas'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="module-card-icon" aria-hidden="true"><i class="bi bi-grid-3x3-gap"></i></span>
                    <span class="module-card-kicker">ADMINISTRAÇÃO</span>
                    <h2>Mapeamento de mesas</h2>
                    <p>Organize ambientes, mesas e o layout visual do salão.</p>
                    <span class="module-card-action">Acessar mapeamento</span>
                </a>
                <a class="module-card module-card--orange" href="<?= htmlspecialchars($adminRoutes['impressoras'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="module-card-icon" aria-hidden="true"><i class="bi bi-printer"></i></span>
                    <span class="module-card-kicker">ADMINISTRAÇÃO</span>
                    <h2>Impressoras</h2>
                    <p>Adicione os destinos que seu negócio usa e distribua as categorias.</p>
                    <span class="module-card-action">Configurar impressoras</span>
                </a>
                <a class="module-card module-card--violet" href="<?= htmlspecialchars(PathConfig::modules('admin/ecommerce.php'), ENT_QUOTES, 'UTF-8') ?>">
                    <span class="module-card-icon" aria-hidden="true"><i class="bi bi-bag-check"></i></span>
                    <span class="module-card-kicker">ADMINISTRAÇÃO</span>
                    <h2>Delivery online</h2>
                    <p>Configure o WhatsApp de pedidos e os produtos disponíveis para entrega.</p>
                    <span class="module-card-action">Configurar delivery</span>
                </a>
            </div>
        </section>
    <?php else: ?>
        <header class="admin-view-heading">
            <div>
                <a class="admin-back-link" href="<?= htmlspecialchars($isRhArea ? $adminRoutes['rh'] : $adminRoutes['inicio'], ENT_QUOTES, 'UTF-8') ?>">
                    <i class="bi bi-arrow-left" aria-hidden="true"></i> <?= $isRhArea ? 'Recursos Humanos' : 'Administração' ?>
                </a>
                <p class="dashboard-eyebrow"><?= $isRhArea ? 'GESTÃO DE PESSOAS' : 'CONFIGURAÇÕES' ?></p>
                <h1><?= htmlspecialchars($adminPageTitles[$adminPage], ENT_QUOTES, 'UTF-8') ?></h1>
                <p><?= htmlspecialchars([
                    'usuarios' => 'Gerencie as contas e os níveis de acesso do sistema.',
                    'turnos' => 'Defina os nomes e horários dos turnos de funcionamento do restaurante.',
                    'pagamentos' => 'Defina onde as comandas podem ser pagas.',
                    'taxa-servico' => 'Defina como a taxa de serviço é cobrada e distribuída.',
                    'funcionarios' => 'Gerencie funcionários, salários base e desempenho.',
                    'metas' => 'Acompanhe metas, pagamentos e comissões da equipe.',
                    'mapa-mesas' => 'Configure o mapa visual e o posicionamento das mesas.'
                ][$adminPage], ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </header>
        <nav class="admin-section-nav" aria-label="<?= $isRhArea ? 'Seções de Recursos Humanos' : 'Seções de administração' ?>">
            <?php foreach ($isRhArea ? [
                'funcionarios' => ['Funcionários', 'bi-person-lines-fill'],
                'metas' => ['Metas', 'bi-trophy'],
                'taxa-servico' => ['Taxa de serviço', 'bi-cash-coin'],
                'rh' => ['Folha mensal', 'bi-cash-stack']
            ] : [
                'usuarios' => ['Usuários', 'bi-people'],
                'turnos' => ['Turnos', 'bi-clock-history'],
                'pagamentos' => ['Pagamentos', 'bi-credit-card'],
                'mapa-mesas' => ['Mapeamento de mesas', 'bi-grid-3x3-gap'],
                'impressoras' => ['Impressoras', 'bi-printer']
            ] as $route => [$label, $icon]): ?>
                <a class="admin-section-link<?= $adminPage === $route ? ' is-active' : '' ?>"
                   href="<?= htmlspecialchars($isRhArea ? ($route === 'rh' ? PathConfig::modules('rh/pagamentos.php') : ($route === 'metas' ? PathConfig::modules('rh/metas.php?aba=metas') : PathConfig::modules('rh/' . ($route === 'funcionarios' ? 'funcionarios.php' : 'taxa-servico.php')))) : $adminRoutes[$route], ENT_QUOTES, 'UTF-8') ?>"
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
                <p class="mb-0 text-muted small">Esta lista contém somente contas com acesso à plataforma.</p>
            </div>
            <button type="button" class="btn btn-primary" id="btn-novo-usuario" <?= $hasFuncionarioTable && $hasUsuarioFuncionarioColumn ? '' : 'disabled' ?>><i class="bi bi-person-plus" aria-hidden="true"></i> Novo usuário</button>
        </div>
        <?php if (!$hasFuncionarioTable || !$hasUsuarioFuncionarioColumn): ?>
            <p class="alert alert-warning m-3" role="alert">Execute `migracao_normalizacao_funcionarios.sql` para associar cada conta de acesso a um funcionário.</p>
        <?php endif; ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Nome</th>
                        <th>E-mail</th>
                        <th>Funcionário</th>
                        <th>Perfil</th>
                        <th>Status</th>
                        <th>Criado em</th>
                        <th>Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($usuarios)): ?>
                    <tr><td colspan="7" class="py-4 text-center text-muted">Nenhum usuário cadastrado.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($usuarios as $usuario): ?>
                    <tr>
                        <td><?= htmlspecialchars($usuario['nome'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($usuario['email'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($usuario['funcionario_nome'] ?? 'Sem funcionário vinculado', ENT_QUOTES, 'UTF-8') ?></td>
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
                                    data-funcionario-id="<?= (int) ($usuario['funcionario_id'] ?? 0) ?>"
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
                                <option value="rh">Recursos Humanos</option>
                                <option value="caixa">Caixa</option>
                                <option value="estoque">Estoque</option>
                                <option value="garcom">Garçom</option>
                            </select>
                            <div class="form-text">O perfil determina quais módulos e operações estarão disponíveis. Para RH, o vínculo com um funcionário da categoria Recursos Humanos é opcional.</div>
                        </div>
                        <div class="mb-3">
                            <label for="userFuncionario" class="form-label" id="userFuncionarioLabel">Funcionário *</label>
                            <select class="form-select" id="userFuncionario" name="funcionario_id" required>
                                <option value="">Selecione o funcionário que terá acesso</option>
                                <?php foreach ($funcionariosParaConta as $funcionarioConta): ?>
                                <option
                                    value="<?= (int) $funcionarioConta['id'] ?>"
                                    data-categoria="<?= htmlspecialchars($funcionarioConta['categoria'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-linked-user="<?= (int) ($funcionarioConta['usuario_id'] ?? 0) ?>"
                                ><?= htmlspecialchars($funcionarioConta['nome'] . ' (' . ($categoriasFuncionarios[$funcionarioConta['categoria']] ?? $funcionarioConta['categoria']) . ')', ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">Cadastre primeiro o funcionário. Cada funcionário pode ter no máximo uma conta.</div>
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
            <?php if (!$hasFuncionarioTable || !$hasUsuarioFuncionarioColumn): ?>
                <p class="alert alert-warning" role="alert">Execute `migracao_normalizacao_funcionarios.sql` para habilitar o cadastro e o rateio por funcionário.</p>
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
                    <div class="form-text">Rateado igualmente entre funcionários ativos de todas as categorias, exceto Garçom. Conta de acesso não é necessária.</div>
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
                    <p class="form-text">A fatia da equipe é dividida entre funcionários ativos de qualquer categoria, exceto Garçom, mesmo sem conta na plataforma. A fatia dos garçons exige funcionário Garçom ativo com conta ativa. Em Por Mesa ou Pessoal, se não houver garçom elegível, a fatia dos garçons continua cobrada e fica sem distribuição. O controle abaixo define se comandas/itens de Caixa e Admin entram na base de cálculo; não os torna elegíveis para a fatia dos garçons.</p>
                    <p class="form-text">Percentual total cobrado do cliente: <strong id="percentual-total-taxa"><?= htmlspecialchars(number_format($tip_rate_garcons + $tip_rate_equipe, 2, ',', '.'), ENT_QUOTES, 'UTF-8') ?>%</strong>. A soma não pode exceder 100%.</p>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check2-circle" aria-hidden="true"></i> Salvar regras da taxa</button>
                </div>
            </form>
        </div>
    </div>

    <?php endif; ?>

    <?php if ($adminPage === 'turnos'): ?>
    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h5 card-title"><i class="bi bi-clock-history" aria-hidden="true"></i> Horários dos turnos</h2>
            <p class="text-muted">Cadastre quantos turnos diários forem necessários. O sistema associa automaticamente o turno vigente quando o operador abre o turno no Caixa.</p>
            <p class="form-text">É permitido atravessar a meia-noite, por exemplo, das 18:00 às 02:00. Os períodos não podem se sobrepor. Fora dos horários cadastrados, o operador poderá abrir uma exceção com justificativa.</p>
            <?php if (!$hasShiftConfigTable): ?>
                <p class="alert alert-warning" role="alert">Execute <code>migracao_turnos_operacionais_configuraveis.sql</code> e <code>migracao_fluxos_operacionais_restaurante.sql</code> antes de configurar os turnos.</p>
            <?php else: ?>
                <?php
                try {
                    $turnosConfigurados = carregarTurnosConfigurados($db);
                } catch (Throwable $e) {
                    error_log('Erro ao carregar turnos configurados: ' . $e->getMessage());
                    $turnosConfigurados = [];
                    echo '<p class="alert alert-danger" role="alert">Não foi possível carregar os turnos. Verifique o banco de dados.</p>';
                }
                if (!$turnosConfigurados) {
                    $turnosConfigurados = [['id' => '', 'nome' => '', 'hora_inicio' => '', 'hora_fim' => '']];
                }
                ?>
                <form method="POST" id="turnos-config-form">
                    <input type="hidden" name="action" value="save_turnos_config">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                    <div id="turnos-config-list" class="vstack gap-3">
                        <?php foreach ($turnosConfigurados as $index => $turno): ?>
                        <div class="row g-2 align-items-end turno-config-row">
                            <input type="hidden" name="turnos[<?= (int) $index ?>][id]" value="<?= htmlspecialchars((string) $turno['id'], ENT_QUOTES, 'UTF-8') ?>">
                            <div class="col-md-5">
                                <label class="form-label" for="turno-nome-<?= (int) $index ?>">Nome do turno</label>
                                <input class="form-control" id="turno-nome-<?= (int) $index ?>" name="turnos[<?= (int) $index ?>][nome]" maxlength="80" value="<?= htmlspecialchars((string) $turno['nome'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Ex.: Almoço" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="turno-inicio-<?= (int) $index ?>">Início</label>
                                <input type="time" class="form-control" id="turno-inicio-<?= (int) $index ?>" name="turnos[<?= (int) $index ?>][hora_inicio]" value="<?= htmlspecialchars((string) $turno['hora_inicio'], ENT_QUOTES, 'UTF-8') ?>" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="turno-fim-<?= (int) $index ?>">Fim</label>
                                <input type="time" class="form-control" id="turno-fim-<?= (int) $index ?>" name="turnos[<?= (int) $index ?>][hora_fim]" value="<?= htmlspecialchars((string) $turno['hora_fim'], ENT_QUOTES, 'UTF-8') ?>" required>
                            </div>
                            <div class="col-md-1 d-grid">
                                <button type="button" class="btn btn-outline-danger" data-remover-turno aria-label="Remover turno"><i class="bi bi-trash" aria-hidden="true"></i></button>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <template id="turno-config-template">
                        <div class="row g-2 align-items-end turno-config-row">
                            <input type="hidden" name="turnos[__INDEX__][id]" value="">
                            <div class="col-md-5">
                                <label class="form-label" for="turno-nome-__INDEX__">Nome do turno</label>
                                <input class="form-control" id="turno-nome-__INDEX__" name="turnos[__INDEX__][nome]" maxlength="80" placeholder="Ex.: Jantar" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="turno-inicio-__INDEX__">Início</label>
                                <input type="time" class="form-control" id="turno-inicio-__INDEX__" name="turnos[__INDEX__][hora_inicio]" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="turno-fim-__INDEX__">Fim</label>
                                <input type="time" class="form-control" id="turno-fim-__INDEX__" name="turnos[__INDEX__][hora_fim]" required>
                            </div>
                            <div class="col-md-1 d-grid">
                                <button type="button" class="btn btn-outline-danger" data-remover-turno aria-label="Remover turno"><i class="bi bi-trash" aria-hidden="true"></i></button>
                            </div>
                        </div>
                    </template>
                    <div class="d-flex gap-2 mt-3">
                        <button type="button" class="btn btn-outline-primary" id="adicionar-turno-config"><i class="bi bi-plus-circle" aria-hidden="true"></i> Adicionar turno</button>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-check2-circle" aria-hidden="true"></i> Salvar horários</button>
                    </div>
                    <hr class="my-4">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="auto_close_turnos" name="auto_close_turnos" value="1" <?= $autoCloseShifts ? 'checked' : '' ?>>
                        <label class="form-check-label" for="auto_close_turnos">Fechar automaticamente o turno operacional no horário configurado</label>
                    </div>
                    <p class="form-text">A automação exige uma tarefa Cron do servidor executada a cada minuto. Se houver comandas abertas, o turno permanece aberto e o fechamento deve ser manual. O fechamento financeiro do caixa continua manual e exige conferência.</p>
                </form>
                <script>
                    (function () {
                        const list = document.getElementById('turnos-config-list');
                        const template = document.getElementById('turno-config-template');
                        let index = list ? list.querySelectorAll('.turno-config-row').length : 0;
                        if (!list || !template) return;
                        const atualizarRemocao = function () {
                            const disableRemoval = list.querySelectorAll('.turno-config-row').length <= 1;
                            list.querySelectorAll('[data-remover-turno]').forEach((button) => {
                                button.disabled = disableRemoval;
                            });
                        };
                        atualizarRemocao();
                        document.getElementById('adicionar-turno-config').addEventListener('click', function () {
                            list.insertAdjacentHTML('beforeend', template.innerHTML.replace(/__INDEX__/g, String(index++)));
                            atualizarRemocao();
                        });
                        list.addEventListener('click', function (event) {
                            const button = event.target.closest('[data-remover-turno]');
                            if (button && list.querySelectorAll('.turno-config-row').length > 1) {
                                button.closest('.turno-config-row').remove();
                                atualizarRemocao();
                            }
                        });
                    })();
                </script>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($adminPage === 'pagamentos'): ?>
    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h5 card-title"><i class="bi bi-credit-card" aria-hidden="true"></i> Modalidade de pagamento</h2>
            <p class="text-muted">O pagamento feito na mesa é registrado na sessão financeira do caixa que estiver aberta, preservando a conferência de entradas.</p>
            <form method="POST" class="row g-3">
                <input type="hidden" name="action" value="save_payment_mode">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="col-md-8">
                    <label for="payment_mode" class="form-label">Onde o cliente pode pagar?</label>
                    <select class="form-select" id="payment_mode" name="payment_mode" required>
                        <option value="cashier" <?= $paymentMode === 'cashier' ? 'selected' : '' ?>>Somente no caixa</option>
                        <option value="table" <?= $paymentMode === 'table' ? 'selected' : '' ?>>Na mesa, pelo garçom</option>
                        <option value="both" <?= $paymentMode === 'both' ? 'selected' : '' ?>>No caixa ou na mesa</option>
                    </select>
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check2-circle" aria-hidden="true"></i> Salvar modalidade</button>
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
            <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#garcomModal" onclick="novoGarcom()" <?= $hasFuncionarioTable && $hasFuncionarioSalaryColumn ? '' : 'disabled' ?>><i class="bi bi-person-plus" aria-hidden="true"></i> Novo funcionário</button>
            </div>
        <?php if (!$hasFuncionarioTable || !$hasUsuarioFuncionarioColumn): ?>
            <p class="alert alert-warning" role="alert">Execute `migracao_normalizacao_funcionarios.sql` para habilitar o cadastro completo de funcionários e o vínculo opcional de contas.</p>
        <?php endif; ?>
        <?php if ($hasFuncionarioTable && !$hasFuncionarioSalaryColumn): ?>
            <p class="alert alert-warning" role="alert">Execute `migracao_metas_pagamentos_funcionarios.sql` para habilitar o salário base obrigatório. Os funcionários existentes serão iniciados com R$ 0,00; atualize cada cadastro com o valor correto.</p>
        <?php endif; ?>
        <?php if (!$hasShiftRosterTable): ?>
            <p class="alert alert-warning" role="alert">Execute <code>migracao_fluxos_operacionais_restaurante.sql</code> para habilitar a associação de funcionários aos turnos.</p>
        <?php endif; ?>
        <form method="GET" class="row g-2 align-items-end mb-3">
                <div class="col-sm-5 col-md-4">
                    <label for="filtro-categoria-funcionario" class="form-label">Filtrar por categoria</label>
                    <select class="form-select" id="filtro-categoria-funcionario" name="categoria" onchange="this.form.submit()" <?= $hasFuncionarioTable ? '' : 'disabled' ?>>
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
                            <th>E-mail</th>
                            <th>Categoria</th>
                            <?php if ($hasFuncionarioSalaryColumn): ?><th>Salário base</th><?php endif; ?>
                            <th>Código</th>
                            <th>Status</th>
                            <th>Criado em</th>
                            <?php if (!$isRhUser): ?><th>Conta vinculada</th><?php endif; ?>
                            <th>Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($funcionarios)): ?>
                        <tr>
                            <td colspan="<?= $hasFuncionarioSalaryColumn ? ($isRhUser ? 8 : 9) : ($isRhUser ? 7 : 8) ?>" class="text-center text-muted">Nenhum funcionário encontrado.</td>
                        </tr>
                        <?php endif; ?>
                        <?php foreach ($funcionarios as $funcionario): ?>
                        <tr>
                            <td><?= htmlspecialchars($funcionario['nome'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($funcionario['email'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($categoriasFuncionarios[$funcionario['categoria']] ?? $funcionario['categoria'], ENT_QUOTES, 'UTF-8') ?></td>
                            <?php if ($hasFuncionarioSalaryColumn): ?>
                            <td>R$ <?= number_format((float) $funcionario['salario'], 2, ',', '.') ?></td>
                            <?php endif; ?>
                            <td><?= htmlspecialchars($funcionario['codigo'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <span class="badge bg-<?= $funcionario['ativo'] ? 'success' : 'secondary' ?>">
                                    <?= $funcionario['ativo'] ? 'Ativo' : 'Inativo' ?>
                                </span>
                            </td>
                            <td><?= date('d/m/Y', strtotime($funcionario['created_at'])) ?></td>
                            <?php if (!$isRhUser): ?>
                            <td>
                                <?php if ($hasFuncionarioTable && $hasUsuarioFuncionarioColumn): ?>
                                <form method="POST" class="d-flex gap-1">
                                    <input type="hidden" name="action" value="save_funcionario_usuario">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="funcionario_id" value="<?= (int) $funcionario['id'] ?>">
                                    <select class="form-select form-select-sm" name="usuario_id" aria-label="Conta de usuário vinculada ao funcionário <?= htmlspecialchars($funcionario['nome'], ENT_QUOTES, 'UTF-8') ?>">
                                        <option value="0">Sem vínculo</option>
                                        <?php foreach ($usuariosVinculaveis as $usuarioVinculavel): ?>
                                        <?php
                                        $perfilEsperado = ['admin' => 'admin', 'rh' => 'rh', 'caixa' => 'caixa', 'estoque' => 'estoque', 'garcom' => 'garcom'][$funcionario['categoria']] ?? '';
                                        if ($perfilEsperado === '' || $usuarioVinculavel['perfil'] !== $perfilEsperado) continue;
                                        if ($usuarioVinculavel['funcionario_id'] !== null
                                            && (int) $usuarioVinculavel['funcionario_id'] !== (int) $funcionario['id']) continue;
                                        ?>
                                        <option value="<?= (int) $usuarioVinculavel['id'] ?>" <?= (int) $funcionario['usuario_id'] === (int) $usuarioVinculavel['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($usuarioVinculavel['nome'] . ' (' . $usuarioVinculavel['email'] . ')' . ((int) $usuarioVinculavel['ativo'] ? '' : ' — inativo'), ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-sm btn-outline-primary">Vincular</button>
                                </form>
                                    <?php else: ?>
                                    <span class="text-muted small">Migração pendente</span>
                                    <?php endif; ?>
                            </td>
                            <?php endif; ?>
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
                                    data-salario="<?= htmlspecialchars((string) $funcionario['salario'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-ativo="<?= (int) $funcionario['ativo'] ?>"
                                    data-turnos="<?= htmlspecialchars(json_encode($funcionariosPorTurno[(int) $funcionario['id']] ?? []), ENT_QUOTES, 'UTF-8') ?>"
                                    data-bs-toggle="modal"
                                    data-bs-target="#garcomModal"
                                ><i class="bi bi-pencil" aria-hidden="true"></i> Editar</button>
                                <form method="POST" class="d-inline" onsubmit="return confirm('<?= $funcionario['ativo'] ? 'Inativar este funcionário? O histórico será preservado.' : 'Reativar este funcionário?' ?>')">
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
<style>
    .shift-assignment {
        min-width: 0;
        margin: 0 0 1rem;
        padding: 0;
        border: 0;
    }

    .shift-assignment legend {
        float: none;
        width: auto;
        margin-bottom: .35rem;
        font-size: 1rem;
        font-weight: 600;
    }

    .shift-assignment-help {
        margin-bottom: .75rem;
        color: #64748b;
        font-size: .875rem;
    }

    .shift-assignment-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
        gap: .65rem;
    }

    .shift-assignment-option {
        display: flex;
        min-height: 64px;
        align-items: center;
        gap: .7rem;
        margin: 0;
        padding: .7rem .8rem;
        border: 1px solid #d7dee8;
        border-radius: .75rem;
        background: #fff;
        cursor: pointer;
        transition: border-color .15s ease, background-color .15s ease, box-shadow .15s ease;
    }

    .shift-assignment-option:hover {
        border-color: #f97316;
        background: #fffaf5;
    }

    .shift-assignment-option.is-selected {
        border-color: #ea580c;
        background: #fff7ed;
        box-shadow: 0 0 0 1px #ea580c;
    }

    .shift-assignment-option:focus-within {
        outline: 3px solid #fdba7480;
        outline-offset: 2px;
    }

    .shift-assignment-checkbox {
        width: 1.1rem;
        height: 1.1rem;
        flex: 0 0 1.1rem;
        margin: 0;
        accent-color: #ea580c;
    }

    .shift-assignment-copy {
        display: grid;
        gap: .15rem;
        line-height: 1.25;
    }

    .shift-assignment-copy strong {
        color: #1e293b;
        font-size: .925rem;
    }

    .shift-assignment-copy small {
        color: #64748b;
        font-size: .8rem;
    }

    .shift-assignment-empty {
        margin: 0;
        padding: .8rem 1rem;
        border: 1px dashed #cbd5e1;
        border-radius: .75rem;
        background: #f8fafc;
        color: #64748b;
        font-size: .875rem;
    }
</style>
<div class="modal fade" id="garcomModal" tabindex="-1" aria-labelledby="garcomModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="garcomModalTitle"><i class="bi bi-person-badge" aria-hidden="true"></i> Novo funcionário</h5>
                    <p class="mb-0 mt-1 small text-muted">O cadastro do funcionário não cria uma conta de acesso.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <form method="POST" id="garcomForm">
                <div class="modal-body">
                    <input type="hidden" name="action" value="save_garcom">
                    <input type="hidden" name="id" id="funcionario_id">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin_user'], ENT_QUOTES, 'UTF-8') ?>">
                    
                    <div class="mb-3">
                        <label for="garcom_nome" class="form-label">Nome *</label>
                        <input type="text" class="form-control" id="garcom_nome" name="nome" required maxlength="100">
                    </div>

                    <div class="mb-3">
                        <label for="garcom_email" class="form-label">E-mail</label>
                        <input type="email" class="form-control" id="garcom_email" name="email" maxlength="190">
                    </div>

                    <div class="mb-3">
                        <label for="funcionario_salario" class="form-label">Salário base mensal (R$) *</label>
                        <input type="number" class="form-control" id="funcionario_salario" name="salario" min="0" max="9999999999.99" step="0.01" required>
                        <div class="form-text">Informe 0,00 se o funcionário não tiver salário fixo.</div>
                    </div>
                    
                    <div class="mb-3">
                        <label for="garcom_codigo" class="form-label">Código (obrigatório para garçons)</label>
                        <input type="text" class="form-control" id="garcom_codigo" name="codigo" maxlength="10">
                    </div>
                    <div class="mb-3">
                        <label for="funcionario_categoria" class="form-label">Categoria *</label>
                        <select class="form-select" id="funcionario_categoria" name="categoria" required <?= $hasFuncionarioTable ? '' : 'disabled' ?>>
                            <option value="">Selecione uma categoria</option>
                            <?php foreach ($categoriasFuncionarios as $categoriaValor => $categoriaNome): ?>
                            <option value="<?= htmlspecialchars($categoriaValor, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($categoriaNome, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php if ($hasShiftRosterTable): ?>
                    <fieldset class="shift-assignment">
                        <legend>Turnos de trabalho</legend>
                        <p class="shift-assignment-help">Marque os horários em que este funcionário trabalha. O rateio considera apenas os turnos selecionados.</p>
                        <?php if ($turnosParaFuncionarios): ?>
                        <div class="shift-assignment-grid" id="funcionario_turnos">
                            <?php foreach ($turnosParaFuncionarios as $turnoOpcao): ?>
                            <label class="shift-assignment-option is-selected">
                                <input class="shift-assignment-checkbox" type="checkbox" name="turno_ids[]" value="<?= (int) $turnoOpcao['id'] ?>" checked>
                                <span class="shift-assignment-copy">
                                    <strong><?= htmlspecialchars($turnoOpcao['nome'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <small><?= htmlspecialchars($turnoOpcao['hora_inicio'], ENT_QUOTES, 'UTF-8') ?>–<?= htmlspecialchars($turnoOpcao['hora_fim'], ENT_QUOTES, 'UTF-8') ?></small>
                                </span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <?php else: ?>
                        <p class="shift-assignment-empty">Nenhum turno cadastrado. Configure os horários na área Turnos.</p>
                        <?php endif; ?>
                    </fieldset>
                    <?php endif; ?>
                    
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="garcom_ativo" name="ativo" checked>
                        <label class="form-check-label" for="garcom_ativo">Ativo</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle" aria-hidden="true"></i> Cancelar</button>
                    <button type="submit" class="btn btn-primary" <?= $hasFuncionarioTable && $hasFuncionarioSalaryColumn ? '' : 'disabled' ?>><i class="bi bi-check2-circle" aria-hidden="true"></i> Salvar funcionário</button>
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
                this.dataset.ativo,
                this.dataset.salario,
                this.dataset.turnos
            );
        });
    });
});

function novoGarcom() {
    definirTituloGarcom('Novo funcionário', 'bi-person-plus');
    document.getElementById('garcomForm').reset();
    document.getElementById('funcionario_id').value = '';
    document.getElementById('funcionario_salario').value = '';
    document.getElementById('garcom_ativo').checked = true;
    document.getElementById('funcionario_categoria').value = '';
    document.getElementById('garcom_codigo').required = false;
    const turnos = document.getElementById('funcionario_turnos');
    if (turnos) {
        turnos.querySelectorAll('input[name="turno_ids[]"]').forEach((input) => { input.checked = true; });
        atualizarCartoesTurnos();
    }
}

function editarGarcom(id, nome, email, codigo, categoria, ativo, salario, turnosJson) {
    definirTituloGarcom('Editar funcionário', 'bi-pencil-square');
    document.getElementById('funcionario_id').value = id;
    document.getElementById('garcom_nome').value = nome;
    document.getElementById('garcom_email').value = email || '';
    document.getElementById('funcionario_salario').value = salario || '0.00';
    document.getElementById('garcom_codigo').value = codigo;
    document.getElementById('funcionario_categoria').value = categoria;
    document.getElementById('garcom_ativo').checked = ativo == 1;
    document.getElementById('garcom_codigo').required = categoria === 'garcom';
    const turnos = document.getElementById('funcionario_turnos');
    if (turnos) {
        const turnoIds = JSON.parse(turnosJson || '[]').map(Number);
        turnos.querySelectorAll('input[name="turno_ids[]"]').forEach((input) => {
            input.checked = turnoIds.includes(Number(input.value));
        });
        atualizarCartoesTurnos();
    }
}

function atualizarCartoesTurnos() {
    document.querySelectorAll('.shift-assignment-option').forEach((option) => {
        const checkbox = option.querySelector('input[name="turno_ids[]"]');
        option.classList.toggle('is-selected', Boolean(checkbox && checkbox.checked));
    });
}

const turnosFuncionario = document.getElementById('funcionario_turnos');
if (turnosFuncionario) {
    turnosFuncionario.addEventListener('change', atualizarCartoesTurnos);
}

document.getElementById('funcionario_categoria').addEventListener('change', function () {
    document.getElementById('garcom_codigo').required = this.value === 'garcom';
});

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
            <p class="text-muted small mb-0">Arraste as mesas para posicioná-las ou clique para editar e excluir. Salve o layout ao terminar.</p>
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
        <section class="le-mesa-list-wrap" aria-label="Mesas cadastradas">
            <div class="le-mesa-list-heading">
                <h6 class="mb-0">Mesas cadastradas</h6>
                <span class="text-muted small">Edite os detalhes ou remova uma mesa.</span>
            </div>
            <div id="mesas-lista" class="le-mesa-list" aria-live="polite">
                <p class="le-mesa-list-empty">Carregando mesas...</p>
            </div>
        </section>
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
                <button type="button" class="btn btn-outline-danger me-auto" id="btnExcluirMesaModal" hidden>
                    <i class="bi bi-trash" aria-hidden="true"></i> Excluir mesa
                </button>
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