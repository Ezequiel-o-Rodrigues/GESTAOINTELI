<?php
require_once __DIR__ . '/../../includes/permissions.php';
requireModuleAccess('admin');
require_once PathConfig::config('database.php');
require_once __DIR__ . '/../../includes/functions.php';

date_default_timezone_set('America/Sao_Paulo');
$database = new Database();
$db = $database->getConnection();

function metasTableExists(PDO $db, string $table): bool
{
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function metasColumnExists(PDO $db, string $table, string $column): bool
{
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function metasEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function metasCsvText($value): string
{
    $text = (string) $value;
    return preg_match('/^[\x00-\x20]*[=+\-@]/', $text) ? "'" . $text : $text;
}

function metasValidDate(string $date): bool
{
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    $errors = DateTime::getLastErrors();
    return $parsed !== false
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $parsed->format('Y-m-d') === $date;
}

function metasRedirect(string $tab, string $message): void
{
    $url = PathConfig::modules('admin/metas.php?aba=' . rawurlencode($tab) . '&resultado=' . rawurlencode($message));
    header('Location: ' . $url);
    exit;
}

$hasEmployees = metasTableExists($db, 'funcionarios');
$hasEmployeeSalary = metasColumnExists($db, 'funcionarios', 'salario');
$hasFinanceTables = metasTableExists($db, 'metas_vendas')
    && metasTableExists($db, 'pagamentos_funcionarios');
$hasGoalScope = metasColumnExists($db, 'metas_vendas', 'escopo')
    && metasColumnExists($db, 'metas_vendas', 'bonus_valor');
$hasSalesSchema = $hasEmployees
    && metasTableExists($db, 'comandas')
    && metasTableExists($db, 'itens_comanda')
    && metasTableExists($db, 'usuarios')
    && metasColumnExists($db, 'comandas', 'data_finalizacao')
    && metasColumnExists($db, 'itens_comanda', 'garcom_usuario_id')
    && metasColumnExists($db, 'itens_comanda', 'cancelado_em')
    && metasColumnExists($db, 'usuarios', 'funcionario_id');
$hasCommissionSchema = $hasSalesSchema
    && metasColumnExists($db, 'itens_comanda', 'comissao_valor')
    && metasTableExists($db, 'gorjeta_distribuicoes_comanda')
    && metasColumnExists($db, 'gorjeta_distribuicoes_comanda', 'funcionario_id')
    && metasTableExists($db, 'gorjeta_distribuicoes_turno')
    && metasColumnExists($db, 'gorjeta_distribuicoes_turno', 'funcionario_id')
    && metasTableExists($db, 'gorjeta_distribuicoes_turno_equipe_funcionarios')
    && metasTableExists($db, 'turnos_caixa')
    && metasColumnExists($db, 'turnos_caixa', 'data_fechamento');

if (!isset($_SESSION['csrf_admin_metas'])) {
    $_SESSION['csrf_admin_metas'] = bin2hex(random_bytes(32));
}

$tab = (string) ($_GET['aba'] ?? 'metas');
if (!in_array($tab, ['metas', 'pagamentos', 'comissoes'], true)) {
    $tab = 'metas';
}
$errorMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['csrf_admin_metas'], (string) ($_POST['csrf_token'] ?? ''))) {
            throw new InvalidArgumentException('A sessão do formulário expirou. Atualize a página e tente novamente.');
        }

        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'save_goal') {
            if (!$hasFinanceTables || !$hasSalesSchema || !$hasGoalScope) {
                throw new InvalidArgumentException('Execute a versão atualizada da migração de metas e pagamentos e confirme as migrações de funcionários antes de cadastrar metas.');
            }

            $title = trim((string) ($_POST['titulo'] ?? ''));
            $scope = (string) ($_POST['escopo'] ?? '');
            $employeeId = trim((string) ($_POST['funcionario_id'] ?? ''));
            $target = (string) ($_POST['valor_alvo'] ?? '');
            $bonus = (string) ($_POST['bonus_valor'] ?? '0');
            $start = (string) ($_POST['data_inicio'] ?? '');
            $end = (string) ($_POST['data_fim'] ?? '');

            if (!in_array($scope, ['geral', 'funcionario', 'todos_garcons'], true)) {
                throw new InvalidArgumentException('Selecione um tipo de meta válido.');
            }
            if ($title === '' || strlen($title) > 100) {
                throw new InvalidArgumentException('Informe um nome para a meta com até 100 caracteres.');
            }
            if (!is_numeric($target) || (float) $target <= 0 || (float) $target > 9999999999.99) {
                throw new InvalidArgumentException('Informe um valor de meta válido e maior que zero.');
            }
            if (!is_numeric($bonus) || (float) $bonus < 0 || (float) $bonus > 9999999999.99) {
                throw new InvalidArgumentException('Informe um valor válido para a bonificação ou deixe zero.');
            }
            if ($scope === 'geral' && (float) $bonus > 0) {
                throw new InvalidArgumentException('A bonificação é individual; escolha um funcionário ou todos os garçons.');
            }
            if (!metasValidDate($start) || !metasValidDate($end) || $end < $start) {
                throw new InvalidArgumentException('Informe um período válido, com a data final igual ou posterior à inicial.');
            }

            $employeeIdValue = null;
            if ($scope === 'funcionario') {
                $employeeIdValue = filter_var($employeeId, FILTER_VALIDATE_INT);
                if ($employeeIdValue === false || $employeeIdValue < 1) {
                    throw new InvalidArgumentException('Selecione um funcionário válido.');
                }
                $stmt = $db->prepare('SELECT COUNT(*) FROM funcionarios WHERE id = ? AND ativo = 1');
                $stmt->execute([$employeeIdValue]);
                if ((int) $stmt->fetchColumn() !== 1) {
                    throw new InvalidArgumentException('O funcionário selecionado não está ativo.');
                }
            } elseif ($scope === 'todos_garcons') {
                $stmt = $db->prepare(
                    "SELECT COUNT(*) FROM funcionarios
                     WHERE categoria = 'garcom' AND ativo = 1"
                );
                $stmt->execute();
                if ((int) $stmt->fetchColumn() === 0) {
                    throw new InvalidArgumentException('Cadastre ao menos um garçom ativo antes de criar a meta para todos.');
                }
            }

            $stmt = $db->prepare(
                "INSERT INTO metas_vendas
                    (titulo, escopo, funcionario_id, valor_alvo, bonus_valor, data_inicio, data_fim, status, criado_por_usuario_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'ativa', ?)"
            );
            $stmt->execute([
                $title,
                $scope,
                $employeeIdValue,
                round((float) $target, 2),
                round((float) $bonus, 2),
                $start,
                $end,
                (int) $_SESSION['usuario_id']
            ]);
            metasRedirect('metas', $scope === 'todos_garcons' ? 'meta_garcons_criada' : 'meta_criada');
        }

        if ($action === 'cancel_goal') {
            if (!$hasFinanceTables) {
                throw new InvalidArgumentException('Execute a migração de metas e pagamentos antes de alterar metas.');
            }
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                throw new InvalidArgumentException('Meta inválida.');
            }
            $stmt = $db->prepare(
                "UPDATE metas_vendas
                 SET status = 'cancelada', cancelado_em = NOW(), cancelado_por_usuario_id = ?
                 WHERE id = ? AND status = 'ativa'"
            );
            $stmt->execute([(int) $_SESSION['usuario_id'], $id]);
            if ($stmt->rowCount() !== 1) {
                throw new InvalidArgumentException('A meta não foi encontrada ou já foi cancelada.');
            }
            metasRedirect('metas', 'meta_cancelada');
        }

        if ($action === 'save_payment') {
            if (!$hasFinanceTables || !$hasEmployees) {
                throw new InvalidArgumentException('Execute a migração de metas e pagamentos e confirme o cadastro de funcionários antes de registrar pagamentos.');
            }

            $employeeId = filter_var($_POST['funcionario_id'] ?? null, FILTER_VALIDATE_INT);
            $type = (string) ($_POST['tipo'] ?? '');
            $amount = (string) ($_POST['valor'] ?? '');
            $paidOn = (string) ($_POST['data_pagamento'] ?? '');
            $periodStart = (string) ($_POST['periodo_inicio'] ?? '');
            $periodEnd = (string) ($_POST['periodo_fim'] ?? '');
            $description = trim((string) ($_POST['descricao'] ?? ''));

            if ($employeeId === false || $employeeId < 1) {
                throw new InvalidArgumentException('Selecione um funcionário válido.');
            }
            if (!in_array($type, ['salario', 'adiantamento', 'outro'], true)) {
                throw new InvalidArgumentException('Selecione um tipo de pagamento válido.');
            }
            if (!is_numeric($amount) || (float) $amount <= 0 || (float) $amount > 9999999999.99) {
                throw new InvalidArgumentException('Informe um valor de pagamento válido e maior que zero.');
            }
            if (!metasValidDate($paidOn) || !metasValidDate($periodStart) || !metasValidDate($periodEnd) || $periodEnd < $periodStart) {
                throw new InvalidArgumentException('Informe datas válidas para o pagamento e para o período de referência.');
            }
            if ($description === '' || strlen($description) > 255) {
                throw new InvalidArgumentException('Informe uma descrição com até 255 caracteres.');
            }

            $stmt = $db->prepare('SELECT nome FROM funcionarios WHERE id = ? AND ativo = 1');
            $stmt->execute([$employeeId]);
            $employeeName = $stmt->fetchColumn();
            if ($employeeName === false) {
                throw new InvalidArgumentException('O funcionário selecionado não está ativo ou não foi encontrado.');
            }

            $stmt = $db->prepare(
                "INSERT INTO pagamentos_funcionarios
                    (funcionario_id, funcionario_nome_snapshot, tipo, periodo_inicio, periodo_fim,
                     data_pagamento, valor, descricao, status, registrado_por_usuario_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pago', ?)"
            );
            $stmt->execute([
                $employeeId,
                $employeeName,
                $type,
                $periodStart,
                $periodEnd,
                $paidOn,
                round((float) $amount, 2),
                $description,
                (int) $_SESSION['usuario_id']
            ]);
            metasRedirect('pagamentos', 'pagamento_registrado');
        }

        if ($action === 'cancel_payment') {
            if (!$hasFinanceTables) {
                throw new InvalidArgumentException('Execute a migração de metas e pagamentos antes de alterar pagamentos.');
            }
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                throw new InvalidArgumentException('Pagamento inválido.');
            }
            $stmt = $db->prepare(
                "UPDATE pagamentos_funcionarios
                 SET status = 'cancelado', cancelado_em = NOW(), cancelado_por_usuario_id = ?
                 WHERE id = ? AND status = 'pago'"
            );
            $stmt->execute([(int) $_SESSION['usuario_id'], $id]);
            if ($stmt->rowCount() !== 1) {
                throw new InvalidArgumentException('O pagamento não foi encontrado ou já foi cancelado.');
            }
            metasRedirect('pagamentos', 'pagamento_cancelado');
        }

        throw new InvalidArgumentException('A operação solicitada não é válida.');
    } catch (InvalidArgumentException $exception) {
        $errorMessage = $exception->getMessage();
        $tab = in_array((string) ($_POST['tab'] ?? ''), ['metas', 'pagamentos', 'comissoes'], true)
            ? (string) $_POST['tab']
            : $tab;
    } catch (PDOException $exception) {
        error_log('Erro no módulo de metas e pagamentos: ' . $exception->getMessage());
        $errorMessage = 'Não foi possível salvar os dados. Verifique a migração do módulo e tente novamente.';
    }
}

$employees = [];
if ($hasEmployees) {
    $stmt = $db->query('SELECT id, nome, categoria FROM funcionarios WHERE ativo = 1 ORDER BY nome');
    $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$defaultStart = date('Y-m-01');
$defaultEnd = date('Y-m-d');
$startDate = (string) ($_GET['inicio'] ?? $defaultStart);
$endDate = (string) ($_GET['fim'] ?? $defaultEnd);
$filterError = '';
if (!metasValidDate($startDate) || !metasValidDate($endDate) || $endDate < $startDate) {
    $startDate = $defaultStart;
    $endDate = $defaultEnd;
    $filterError = 'O filtro de datas era inválido; exibindo o período deste mês.';
}
$employeeFilter = trim((string) ($_GET['funcionario'] ?? ''));
if ($employeeFilter !== '' && (!ctype_digit($employeeFilter) || (int) $employeeFilter < 1)) {
    $employeeFilter = '';
    $filterError = 'O filtro de funcionário era inválido; exibindo todos.';
}

$goalRows = [];
if ($tab === 'metas' && $hasFinanceTables && $hasSalesSchema && $hasGoalScope) {
    $stmt = $db->query(
        "SELECT m.*, f.nome AS funcionario_nome,
                CASE WHEN m.escopo = 'geral' THEN
                    (SELECT COALESCE(SUM(c.valor_total), 0)
                     FROM comandas c
                     WHERE c.status = 'fechada'
                       AND c.data_finalizacao >= m.data_inicio
                       AND c.data_finalizacao < DATE_ADD(m.data_fim, INTERVAL 1 DAY))
                WHEN m.escopo = 'funcionario' THEN
                    (SELECT COALESCE(SUM(ic.subtotal), 0)
                     FROM itens_comanda ic
                     JOIN comandas c ON c.id = ic.comanda_id
                     JOIN usuarios u ON u.id = ic.garcom_usuario_id
                     WHERE u.funcionario_id = m.funcionario_id
                       AND c.status = 'fechada'
                       AND c.data_finalizacao >= m.data_inicio
                       AND c.data_finalizacao < DATE_ADD(m.data_fim, INTERVAL 1 DAY)
                       AND ic.cancelado_em IS NULL)
                ELSE 0
                END AS valor_realizado
         FROM metas_vendas m
         LEFT JOIN funcionarios f ON f.id = m.funcionario_id
         ORDER BY (m.status = 'ativa') DESC, m.data_inicio DESC, m.id DESC"
    );
    $goalRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$rankingsByGoal = [];
if ($goalRows && $hasSalesSchema && $hasGoalScope) {
    $rankingStatement = $db->prepare(
        "SELECT f.id AS funcionario_id, f.nome,
               COALESCE(SUM(CASE WHEN c.id IS NULL THEN 0 ELSE ic.subtotal END), 0) AS valor_vendido
         FROM funcionarios f
         LEFT JOIN usuarios u ON u.funcionario_id = f.id AND u.ativo = 1 AND u.perfil = 'garcom'
         LEFT JOIN itens_comanda ic ON ic.garcom_usuario_id = u.id AND ic.cancelado_em IS NULL
         LEFT JOIN comandas c ON c.id = ic.comanda_id
              AND c.status = 'fechada'
              AND c.data_finalizacao >= ?
              AND c.data_finalizacao < DATE_ADD(?, INTERVAL 1 DAY)
         WHERE f.categoria = 'garcom' AND f.ativo = 1
         GROUP BY f.id, f.nome
         ORDER BY valor_vendido DESC, f.nome ASC"
    );
    foreach ($goalRows as $goal) {
        if ($goal['escopo'] !== 'todos_garcons') {
            continue;
        }
        $rankingStatement->execute([$goal['data_inicio'], $goal['data_fim']]);
        $rankingsByGoal[(int) $goal['id']] = $rankingStatement->fetchAll(PDO::FETCH_ASSOC);
    }
}

$paymentRows = [];
$paymentsTotal = 0.0;
if ($tab === 'pagamentos' && $hasFinanceTables) {
    $sql = 'SELECT id, funcionario_nome_snapshot, tipo, periodo_inicio, periodo_fim,
                   data_pagamento, valor, descricao, status
            FROM pagamentos_funcionarios
            WHERE data_pagamento BETWEEN ? AND ?';
    $params = [$startDate, $endDate];
    if ($employeeFilter !== '') {
        $sql .= ' AND funcionario_id = ?';
        $params[] = (int) $employeeFilter;
    }
    $sql .= ' ORDER BY data_pagamento DESC, id DESC';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $paymentRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($paymentRows as $payment) {
        if ($payment['status'] === 'pago') {
            $paymentsTotal += (float) $payment['valor'];
        }
    }
}

$commissionRows = [];
$commissionTotals = [
    'salario_base' => 0.0,
    'comissao' => 0.0,
    'gorjeta_comanda' => 0.0,
    'gorjeta_garcons_turno' => 0.0,
    'gorjeta_equipe_turno' => 0.0,
    'bonificacao' => 0.0
];
if ($tab === 'comissoes' && $hasCommissionSchema) {
    $salarySelect = $hasEmployeeSalary ? 'f.salario' : '0';
    $bonusSelect = '0';
    $params = [];
    if ($hasGoalScope) {
        $bonusSelect = "COALESCE((
            SELECT SUM(m.bonus_valor)
            FROM metas_vendas m
            WHERE m.status = 'ativa' AND m.bonus_valor > 0
              AND m.data_fim BETWEEN ? AND ?
              AND (
                  (m.escopo = 'funcionario' AND m.funcionario_id = f.id
                   AND (
                       SELECT COALESCE(SUM(ic.subtotal), 0)
                       FROM itens_comanda ic
                       JOIN comandas c ON c.id = ic.comanda_id
                       JOIN usuarios u ON u.id = ic.garcom_usuario_id
                       WHERE u.funcionario_id = f.id
                         AND c.status = 'fechada'
                         AND c.data_finalizacao >= m.data_inicio
                         AND c.data_finalizacao < DATE_ADD(m.data_fim, INTERVAL 1 DAY)
                         AND ic.cancelado_em IS NULL
                   ) >= m.valor_alvo)
                  OR
                  (m.escopo = 'todos_garcons' AND f.categoria = 'garcom' AND f.ativo = 1
                   AND (
                       SELECT COALESCE(SUM(ic.subtotal), 0)
                       FROM itens_comanda ic
                       JOIN comandas c ON c.id = ic.comanda_id
                       JOIN usuarios u ON u.id = ic.garcom_usuario_id
                       WHERE u.funcionario_id = f.id
                         AND u.ativo = 1 AND u.perfil = 'garcom'
                         AND c.status = 'fechada'
                         AND c.data_finalizacao >= m.data_inicio
                         AND c.data_finalizacao < DATE_ADD(m.data_fim, INTERVAL 1 DAY)
                         AND ic.cancelado_em IS NULL
                   ) >= m.valor_alvo)
              )
        ), 0)";
        $params = [$startDate, $endDate];
    }

    $sql = "SELECT f.id AS funcionario_id, f.nome,
                   $salarySelect AS salario_base,
                   $bonusSelect AS bonificacao,
                   COALESCE(SUM(apuracao.comissao), 0) AS comissao,
                   COALESCE(SUM(apuracao.gorjeta_comanda), 0) AS gorjeta_comanda,
                   COALESCE(SUM(apuracao.gorjeta_garcons_turno), 0) AS gorjeta_garcons_turno,
                   COALESCE(SUM(apuracao.gorjeta_equipe_turno), 0) AS gorjeta_equipe_turno
            FROM funcionarios f
            LEFT JOIN (
                SELECT u.funcionario_id,
                       SUM(ic.comissao_valor) AS comissao,
                       0 AS gorjeta_comanda, 0 AS gorjeta_garcons_turno, 0 AS gorjeta_equipe_turno
                FROM itens_comanda ic
                JOIN comandas c ON c.id = ic.comanda_id
                JOIN usuarios u ON u.id = ic.garcom_usuario_id
                WHERE c.status = 'fechada' AND c.data_finalizacao >= ?
                  AND c.data_finalizacao < DATE_ADD(?, INTERVAL 1 DAY)
                  AND ic.cancelado_em IS NULL AND u.funcionario_id IS NOT NULL
                GROUP BY u.funcionario_id
                UNION ALL
                SELECT COALESCE(d.funcionario_id, u.funcionario_id),
                       0, SUM(d.valor_distribuido), 0, 0
                FROM gorjeta_distribuicoes_comanda d
                JOIN comandas c ON c.id = d.comanda_id
                LEFT JOIN usuarios u ON u.id = d.usuario_id
                WHERE c.status = 'fechada' AND c.data_finalizacao >= ?
                  AND c.data_finalizacao < DATE_ADD(?, INTERVAL 1 DAY)
                GROUP BY COALESCE(d.funcionario_id, u.funcionario_id)
                UNION ALL
                SELECT COALESCE(d.funcionario_id, u.funcionario_id),
                       0, 0, SUM(d.valor_distribuido), 0
                FROM gorjeta_distribuicoes_turno d
                JOIN turnos_caixa t ON t.id = d.turno_caixa_id
                LEFT JOIN usuarios u ON u.id = d.usuario_id
                WHERE t.data_fechamento >= ? AND t.data_fechamento < DATE_ADD(?, INTERVAL 1 DAY)
                GROUP BY COALESCE(d.funcionario_id, u.funcionario_id)
                UNION ALL
                SELECT d.funcionario_id, 0, 0, 0, SUM(d.valor_distribuido)
                FROM gorjeta_distribuicoes_turno_equipe_funcionarios d
                JOIN turnos_caixa t ON t.id = d.turno_caixa_id
                WHERE t.data_fechamento >= ? AND t.data_fechamento < DATE_ADD(?, INTERVAL 1 DAY)
                GROUP BY d.funcionario_id
            ) apuracao ON apuracao.funcionario_id = f.id";
    $params = array_merge($params, [
        $startDate, $endDate, $startDate, $endDate,
        $startDate, $endDate, $startDate, $endDate
    ]);
    $sql .= ' WHERE 1 = 1';
    if ($employeeFilter !== '') {
        $sql .= ' AND f.id = ?';
        $params[] = (int) $employeeFilter;
    }
    $sql .= ' GROUP BY f.id, f.nome, f.categoria, f.ativo';
    if ($hasEmployeeSalary) {
        $sql .= ', f.salario';
    }
    $sql .= ' ORDER BY f.nome';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $commissionRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($commissionRows as $commission) {
        foreach ($commissionTotals as $key => $total) {
            $commissionTotals[$key] += (float) $commission[$key];
        }
    }
}

if (isset($_GET['export']) && $tab === 'pagamentos' && $hasFinanceTables) {
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Não foi possível gerar a planilha de pagamentos.');
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="pagamentos-funcionarios-' . $startDate . '-a-' . $endDate . '.csv"');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, ['Funcionário', 'Tipo', 'Período inicial', 'Período final', 'Data do pagamento', 'Valor', 'Descrição', 'Situação'], ';', '"', '\\');
    foreach ($paymentRows as $payment) {
        fputcsv($output, [
            metasCsvText($payment['funcionario_nome_snapshot']),
            $payment['tipo'],
            $payment['periodo_inicio'],
            $payment['periodo_fim'],
            $payment['data_pagamento'],
            number_format((float) $payment['valor'], 2, ',', '.'),
            metasCsvText($payment['descricao']),
            $payment['status']
        ], ';', '"', '\\');
    }
    fclose($output);
    exit;
}

if (isset($_GET['export']) && $tab === 'comissoes'
    && $hasCommissionSchema && $hasEmployeeSalary && $hasGoalScope) {
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Não foi possível gerar a planilha de comissões.');
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="comissoes-funcionarios-' . $startDate . '-a-' . $endDate . '.csv"');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, ['Funcionário', 'Salário base mensal', 'Comissão por item', 'Gorjeta individual', 'Rateio garçons por turno', 'Rateio equipe por turno', 'Bonificação por metas', 'Total remuneração'], ';', '"', '\\');
    foreach ($commissionRows as $commission) {
        $total = (float) $commission['salario_base']
            + (float) $commission['comissao']
            + (float) $commission['gorjeta_comanda']
            + (float) $commission['gorjeta_garcons_turno']
            + (float) $commission['gorjeta_equipe_turno']
            + (float) $commission['bonificacao'];
        fputcsv($output, [
            metasCsvText($commission['nome']),
            number_format((float) $commission['salario_base'], 2, ',', '.'),
            number_format((float) $commission['comissao'], 2, ',', '.'),
            number_format((float) $commission['gorjeta_comanda'], 2, ',', '.'),
            number_format((float) $commission['gorjeta_garcons_turno'], 2, ',', '.'),
            number_format((float) $commission['gorjeta_equipe_turno'], 2, ',', '.'),
            number_format((float) $commission['bonificacao'], 2, ',', '.'),
            number_format($total, 2, ',', '.')
        ], ';', '"', '\\');
    }
    fclose($output);
    exit;
}

$resultMessages = [
    'meta_criada' => 'Meta cadastrada com sucesso.',
    'meta_garcons_criada' => 'Meta aplicada a todos os garçons ativos com sucesso.',
    'meta_cancelada' => 'Meta cancelada.',
    'pagamento_registrado' => 'Pagamento registrado com sucesso.',
    'pagamento_cancelado' => 'Pagamento cancelado.'
];
$tituloPagina = 'Metas e pagamentos | Administração';
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="container py-4">
    <header class="admin-view-heading">
        <div>
            <a class="admin-back-link" href="<?= metasEscape(PathConfig::modules('admin/')) ?>">
                <i class="bi bi-arrow-left" aria-hidden="true"></i> Administração
            </a>
            <p class="dashboard-eyebrow">GESTÃO DA EQUIPE</p>
            <h1>Metas e pagamentos</h1>
            <p>Defina objetivos de vendas, acompanhe os valores já registrados e controle pagamentos da equipe.</p>
        </div>
    </header>
    <nav class="admin-section-nav" aria-label="Seções de administração">
        <a class="admin-section-link" href="<?= metasEscape(PathConfig::modules('admin/usuarios.php')) ?>">
            <i class="bi bi-people" aria-hidden="true"></i> Usuários
        </a>
        <a class="admin-section-link" href="<?= metasEscape(PathConfig::modules('admin/taxa-servico.php')) ?>">
            <i class="bi bi-cash-coin" aria-hidden="true"></i> Taxa de serviço
        </a>
        <a class="admin-section-link" href="<?= metasEscape(PathConfig::modules('admin/funcionarios.php')) ?>">
            <i class="bi bi-person-lines-fill" aria-hidden="true"></i> Funcionários
        </a>
        <a class="admin-section-link is-active" href="<?= metasEscape(PathConfig::modules('admin/metas.php')) ?>" aria-current="page">
            <i class="bi bi-trophy" aria-hidden="true"></i> Metas e pagamentos
        </a>
        <a class="admin-section-link" href="<?= metasEscape(PathConfig::modules('admin/mapa-mesas.php')) ?>">
            <i class="bi bi-grid-3x3-gap" aria-hidden="true"></i> Mapeamento de mesas
        </a>
    </nav>

    <?php $resultCode = is_string($_GET['resultado'] ?? null) ? $_GET['resultado'] : ''; ?>
    <?php if (isset($resultMessages[$resultCode])): ?>
        <div class="alert alert-success" role="status"><?= metasEscape($resultMessages[$resultCode]) ?></div>
    <?php endif; ?>
    <?php if ($errorMessage !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= metasEscape($errorMessage) ?></div>
    <?php endif; ?>
    <?php if ($filterError !== ''): ?>
        <div class="alert alert-warning" role="alert"><?= metasEscape($filterError) ?></div>
    <?php endif; ?>
    <?php if (!$hasFinanceTables): ?>
        <div class="alert alert-warning" role="alert">
            Execute <code>migracao_metas_pagamentos_funcionarios.sql</code> no banco do sistema de caixa para habilitar o módulo.
        </div>
    <?php endif; ?>
    <?php if ($hasFinanceTables && !$hasGoalScope): ?>
        <div class="alert alert-warning" role="alert">
            Atualize as tabelas executando novamente <code>migracao_metas_pagamentos_funcionarios.sql</code> para habilitar metas para todos os garçons e bonificações.
        </div>
    <?php endif; ?>
    <?php if (!$hasEmployees): ?>
        <div class="alert alert-warning" role="alert">
            Execute <code>migracao_normalizacao_funcionarios.sql</code> antes de cadastrar metas e pagamentos por funcionário.
        </div>
    <?php endif; ?>

    <nav class="nav nav-pills mb-4" aria-label="Seções de metas e pagamentos">
        <a class="nav-link<?= $tab === 'metas' ? ' active' : '' ?>" href="<?= metasEscape(PathConfig::modules('admin/metas.php?aba=metas')) ?>">Metas</a>
        <a class="nav-link<?= $tab === 'pagamentos' ? ' active' : '' ?>" href="<?= metasEscape(PathConfig::modules('admin/metas.php?aba=pagamentos')) ?>">Pagamentos</a>
        <a class="nav-link<?= $tab === 'comissoes' ? ' active' : '' ?>" href="<?= metasEscape(PathConfig::modules('admin/metas.php?aba=comissoes')) ?>">Comissões e gorjetas</a>
    </nav>

    <?php if ($tab === 'metas'): ?>
        <?php if (!$hasSalesSchema): ?>
            <div class="alert alert-warning" role="alert">As metas dependem do cadastro de funcionários e do histórico de vendas do caixa. Confirme as migrações existentes do sistema.</div>
        <?php endif; ?>
        <section class="card shadow-sm mb-4">
            <div class="card-body">
                <h2 class="h5 card-title">Criar meta de vendas</h2>
                <p class="text-muted">As metas são baseadas em vendas, sem taxa de serviço. Você pode criar uma meta para todos os garçons de uma vez; nesse caso, o valor-alvo e a bonificação valem individualmente para cada garçom, e o ranking é calculado pelas vendas atribuídas no período. A bonificação atingida deve ser registrada manualmente na aba Pagamentos.</p>
                <form method="post" class="row g-3">
                    <input type="hidden" name="csrf_token" value="<?= metasEscape($_SESSION['csrf_admin_metas']) ?>">
                    <input type="hidden" name="action" value="save_goal">
                    <input type="hidden" name="tab" value="metas">
                    <div class="col-md-4">
                        <label class="form-label" for="goal-title">Nome da meta</label>
                        <input class="form-control" id="goal-title" name="titulo" maxlength="100" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="goal-scope">Aplicar meta a</label>
                        <select class="form-select" id="goal-scope" name="escopo" required>
                            <option value="geral">Vendas gerais</option>
                            <option value="funcionario">Um funcionário</option>
                            <option value="todos_garcons">Todos os garçons (meta individual para cada um)</option>
                        </select>
                    </div>
                    <div class="col-md-3" id="goal-employee-group">
                        <label class="form-label" for="goal-employee">Funcionário</label>
                        <select class="form-select" id="goal-employee" name="funcionario_id">
                            <option value="">Selecione</option>
                            <?php foreach ($employees as $employee): ?>
                                <option value="<?= (int) $employee['id'] ?>"><?= metasEscape($employee['nome']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="goal-value">Valor-alvo (R$)</label>
                        <input class="form-control" id="goal-value" name="valor_alvo" type="number" min="0.01" step="0.01" required>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="goal-bonus">Bonificação por funcionário (R$)</label>
                        <input class="form-control" id="goal-bonus" name="bonus_valor" type="number" min="0" step="0.01" value="0" disabled>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="goal-start">Data inicial</label>
                        <input class="form-control" id="goal-start" name="data_inicio" type="date" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="goal-end">Data final</label>
                        <input class="form-control" id="goal-end" name="data_fim" type="date" required>
                    </div>
                    <div class="col-12">
                        <button class="btn btn-primary" type="submit">Criar meta</button>
                    </div>
                </form>
            </div>
        </section>
        <script>
        (() => {
            const scope = document.getElementById('goal-scope');
            const employeeGroup = document.getElementById('goal-employee-group');
            const employee = document.getElementById('goal-employee');
            const bonus = document.getElementById('goal-bonus');
            const updateEmployeeField = () => {
                const isIndividual = scope.value === 'funcionario';
                const hasIndividualReward = isIndividual || scope.value === 'todos_garcons';
                employeeGroup.hidden = !isIndividual;
                employee.required = isIndividual;
                bonus.disabled = !hasIndividualReward;
                if (!hasIndividualReward) bonus.value = '0';
            };
            scope.addEventListener('change', updateEmployeeField);
            updateEmployeeField();
        })();
        </script>

        <section class="card shadow-sm">
            <div class="card-body">
                <h2 class="h5 card-title">Acompanhamento das metas</h2>
                <div class="table-responsive">
                    <table class="table table-striped align-middle">
                        <thead><tr><th>Meta</th><th>Aplicação</th><th>Período</th><th>Realizado</th><th>Progresso</th><th>Situação</th><th></th></tr></thead>
                        <tbody>
                        <?php if (!$goalRows): ?>
                            <tr><td colspan="7" class="text-center text-muted">Nenhuma meta cadastrada.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($goalRows as $goal): ?>
                            <?php
                            $actual = (float) $goal['valor_realizado'];
                            $target = (float) $goal['valor_alvo'];
                            $progress = $target > 0 ? min(100, max(0, $actual / $target * 100)) : 0;
                            $scopeLabel = $goal['escopo'] === 'todos_garcons'
                                ? 'Todos os garçons (meta individual)'
                                : ($goal['escopo'] === 'funcionario' ? $goal['funcionario_nome'] : 'Vendas gerais');
                            ?>
                            <tr>
                                <td><?= metasEscape($goal['titulo']) ?></td>
                                <td><?= metasEscape($scopeLabel) ?></td>
                                <td><?= date('d/m/Y', strtotime($goal['data_inicio'])) ?> a <?= date('d/m/Y', strtotime($goal['data_fim'])) ?></td>
                                <td>
                                    <?php if ($goal['escopo'] === 'todos_garcons'): ?>
                                        Individual: R$ <?= number_format($target, 2, ',', '.') ?>
                                    <?php else: ?>
                                        R$ <?= number_format($actual, 2, ',', '.') ?> / R$ <?= number_format($target, 2, ',', '.') ?>
                                    <?php endif; ?>
                                    <?php if ((float) $goal['bonus_valor'] > 0): ?>
                                        <br><small class="text-muted">Bônus ao atingir: R$ <?= number_format((float) $goal['bonus_valor'], 2, ',', '.') ?></small>
                                    <?php endif; ?>
                                </td>
                                <td style="min-width: 150px">
                                    <?php if ($goal['escopo'] !== 'todos_garcons'): ?>
                                    <div class="progress" role="progressbar" aria-label="Progresso da meta" aria-valuenow="<?= (int) round($progress) ?>" aria-valuemin="0" aria-valuemax="100">
                                        <div class="progress-bar" style="width: <?= number_format($progress, 2, '.', '') ?>%"><?= (int) round($progress) ?>%</div>
                                    </div>
                                    <?php else: ?>
                                        Confira o ranking abaixo
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge text-bg-<?= $goal['status'] === 'ativa' ? 'success' : 'secondary' ?>"><?= metasEscape(ucfirst($goal['status'])) ?></span></td>
                                <td>
                                    <?php if ($goal['status'] === 'ativa'): ?>
                                        <form method="post" onsubmit="return confirm('Cancelar esta meta?')">
                                            <input type="hidden" name="csrf_token" value="<?= metasEscape($_SESSION['csrf_admin_metas']) ?>">
                                            <input type="hidden" name="action" value="cancel_goal">
                                            <input type="hidden" name="tab" value="metas">
                                            <input type="hidden" name="id" value="<?= (int) $goal['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger" type="submit">Cancelar</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php if ($goal['escopo'] === 'todos_garcons'): ?>
                                <tr>
                                    <td colspan="7" class="p-0">
                                        <div class="p-3 bg-light">
                                            <h3 class="h6">Ranking de vendas — <?= metasEscape($goal['titulo']) ?></h3>
                                            <div class="table-responsive">
                                                <table class="table table-sm table-striped align-middle mb-0">
                                                    <thead><tr><th>Posição</th><th>Garçom</th><th>Vendas atribuídas</th><th>Meta</th><th>Progresso</th><th>Bonificação</th></tr></thead>
                                                    <tbody>
                                                    <?php foreach ($rankingsByGoal[(int) $goal['id']] ?? [] as $position => $rankedEmployee): ?>
                                                        <?php
                                                        $employeeSales = (float) $rankedEmployee['valor_vendido'];
                                                        $employeeProgress = $target > 0 ? min(100, max(0, $employeeSales / $target * 100)) : 0;
                                                        $reachedGoal = $goal['status'] === 'ativa' && $employeeSales >= $target;
                                                        ?>
                                                        <tr>
                                                            <td><?= $position + 1 ?>º</td>
                                                            <td><?= metasEscape($rankedEmployee['nome']) ?></td>
                                                            <td>R$ <?= number_format($employeeSales, 2, ',', '.') ?></td>
                                                            <td>R$ <?= number_format($target, 2, ',', '.') ?></td>
                                                            <td style="min-width: 130px">
                                                                <div class="progress" role="progressbar" aria-label="Progresso da meta de <?= metasEscape($rankedEmployee['nome']) ?>" aria-valuenow="<?= (int) round($employeeProgress) ?>" aria-valuemin="0" aria-valuemax="100">
                                                                    <div class="progress-bar" style="width: <?= number_format($employeeProgress, 2, '.', '') ?>%"><?= (int) round($employeeProgress) ?>%</div>
                                                                </div>
                                                            </td>
                                                            <td><?= $goal['status'] !== 'ativa'
                                                                ? 'Meta cancelada'
                                                                : ($reachedGoal && (float) $goal['bonus_valor'] > 0
                                                                    ? 'Atingida — R$ ' . number_format((float) $goal['bonus_valor'], 2, ',', '.')
                                                                    : ($reachedGoal ? 'Meta atingida' : 'Em andamento')) ?></td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                    <?php if (empty($rankingsByGoal[(int) $goal['id']])): ?>
                                                        <tr><td colspan="6" class="text-center text-muted">Nenhum garçom ativo cadastrado.</td></tr>
                                                    <?php endif; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    <?php elseif ($tab === 'pagamentos'): ?>
        <section class="card shadow-sm mb-4">
            <div class="card-body">
                <h2 class="h5 card-title">Registrar pagamento realizado</h2>
                <p class="text-muted">Cada lançamento registra um pagamento já efetuado, como salário, adiantamento ou outro valor. Não calcula folha nem altera comissões.</p>
                <form method="post" class="row g-3">
                    <input type="hidden" name="csrf_token" value="<?= metasEscape($_SESSION['csrf_admin_metas']) ?>">
                    <input type="hidden" name="action" value="save_payment">
                    <input type="hidden" name="tab" value="pagamentos">
                    <div class="col-md-4">
                        <label class="form-label" for="payment-employee">Funcionário</label>
                        <select class="form-select" id="payment-employee" name="funcionario_id" required>
                            <option value="">Selecione</option>
                            <?php foreach ($employees as $employee): ?>
                                <option value="<?= (int) $employee['id'] ?>"><?= metasEscape($employee['nome']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="payment-type">Tipo</label>
                        <select class="form-select" id="payment-type" name="tipo" required>
                            <option value="salario">Salário</option>
                            <option value="adiantamento">Adiantamento</option>
                            <option value="outro">Outro</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="payment-value">Valor (R$)</label>
                        <input class="form-control" id="payment-value" name="valor" type="number" min="0.01" step="0.01" required>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="payment-date">Data do pagamento</label>
                        <input class="form-control" id="payment-date" name="data_pagamento" type="date" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="payment-start">Início do período</label>
                        <input class="form-control" id="payment-start" name="periodo_inicio" type="date" required>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="payment-end">Fim do período</label>
                        <input class="form-control" id="payment-end" name="periodo_fim" type="date" required>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label" for="payment-description">Descrição</label>
                        <input class="form-control" id="payment-description" name="descricao" maxlength="255" required>
                    </div>
                    <div class="col-12">
                        <button class="btn btn-primary" type="submit">Registrar pagamento</button>
                    </div>
                </form>
            </div>
        </section>

        <section class="card shadow-sm">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h2 class="h5 card-title mb-0">Planilha de pagamentos</h2>
                    <a class="btn btn-outline-success btn-sm" href="<?= metasEscape(PathConfig::modules('admin/metas.php?aba=pagamentos&export=csv&inicio=' . rawurlencode($startDate) . '&fim=' . rawurlencode($endDate) . '&funcionario=' . rawurlencode($employeeFilter))) ?>">Exportar CSV</a>
                </div>
                <form method="get" class="row g-3 my-2">
                    <input type="hidden" name="aba" value="pagamentos">
                    <div class="col-md-3"><label class="form-label" for="payment-filter-start">Pagamento de</label><input class="form-control" id="payment-filter-start" name="inicio" type="date" value="<?= metasEscape($startDate) ?>" required></div>
                    <div class="col-md-3"><label class="form-label" for="payment-filter-end">Pagamento até</label><input class="form-control" id="payment-filter-end" name="fim" type="date" value="<?= metasEscape($endDate) ?>" required></div>
                    <div class="col-md-4">
                        <label class="form-label" for="payment-filter-employee">Funcionário</label>
                        <select class="form-select" id="payment-filter-employee" name="funcionario">
                            <option value="">Todos</option>
                            <?php foreach ($employees as $employee): ?>
                                <option value="<?= (int) $employee['id'] ?>"<?= $employeeFilter === (string) $employee['id'] ? ' selected' : '' ?>><?= metasEscape($employee['nome']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2 d-flex align-items-end"><button class="btn btn-secondary" type="submit">Filtrar</button></div>
                </form>
                <p class="fw-semibold">Total pago no período: R$ <?= number_format($paymentsTotal, 2, ',', '.') ?></p>
                <div class="table-responsive">
                    <table class="table table-striped align-middle">
                        <thead><tr><th>Data</th><th>Funcionário</th><th>Tipo</th><th>Período de referência</th><th>Descrição</th><th>Valor</th><th>Situação</th><th></th></tr></thead>
                        <tbody>
                        <?php if (!$paymentRows): ?>
                            <tr><td colspan="8" class="text-center text-muted">Nenhum pagamento neste período.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($paymentRows as $payment): ?>
                            <tr>
                                <td><?= date('d/m/Y', strtotime($payment['data_pagamento'])) ?></td>
                                <td><?= metasEscape($payment['funcionario_nome_snapshot']) ?></td>
                                <td><?= metasEscape(ucfirst($payment['tipo'])) ?></td>
                                <td><?= date('d/m/Y', strtotime($payment['periodo_inicio'])) ?> a <?= date('d/m/Y', strtotime($payment['periodo_fim'])) ?></td>
                                <td><?= metasEscape($payment['descricao']) ?></td>
                                <td>R$ <?= number_format((float) $payment['valor'], 2, ',', '.') ?></td>
                                <td><span class="badge text-bg-<?= $payment['status'] === 'pago' ? 'success' : 'secondary' ?>"><?= metasEscape(ucfirst($payment['status'])) ?></span></td>
                                <td>
                                    <?php if ($payment['status'] === 'pago'): ?>
                                        <form method="post" onsubmit="return confirm('Cancelar este registro de pagamento?')">
                                            <input type="hidden" name="csrf_token" value="<?= metasEscape($_SESSION['csrf_admin_metas']) ?>">
                                            <input type="hidden" name="action" value="cancel_payment">
                                            <input type="hidden" name="tab" value="pagamentos">
                                            <input type="hidden" name="id" value="<?= (int) $payment['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger" type="submit">Cancelar</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    <?php else: ?>
        <?php if (!$hasCommissionSchema): ?>
            <div class="alert alert-warning" role="alert">
                O relatório precisa das migrações do motor de gorjetas, da normalização de funcionários e da comissão por item. Consulte a ordem de implantação no guia do sistema.
            </div>
        <?php endif; ?>
        <?php if (!$hasEmployeeSalary): ?>
            <div class="alert alert-warning" role="alert">
                Execute <code>migracao_metas_pagamentos_funcionarios.sql</code> para habilitar o salário base no relatório.
            </div>
        <?php endif; ?>
        <?php if (!$hasGoalScope): ?>
            <div class="alert alert-warning" role="alert">
                Atualize <code>migracao_metas_pagamentos_funcionarios.sql</code> para incluir bonificações no relatório.
            </div>
        <?php endif; ?>
        <section class="card shadow-sm">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <h2 class="h5 card-title mb-1">Resumo de remuneração</h2>
                        <p class="text-muted mb-0">Exibe o salário base mensal, os valores registrados no período e as bonificações de metas ativas atingidas com término no período selecionado.</p>
                    </div>
                    <?php if ($hasCommissionSchema && $hasEmployeeSalary && $hasGoalScope): ?>
                        <a class="btn btn-outline-success btn-sm" href="<?= metasEscape(PathConfig::modules('admin/metas.php?aba=comissoes&export=csv&inicio=' . rawurlencode($startDate) . '&fim=' . rawurlencode($endDate) . '&funcionario=' . rawurlencode($employeeFilter))) ?>">Exportar CSV</a>
                    <?php endif; ?>
                </div>
                <form method="get" class="row g-3 my-2">
                    <input type="hidden" name="aba" value="comissoes">
                    <div class="col-md-3"><label class="form-label" for="commission-filter-start">De</label><input class="form-control" id="commission-filter-start" name="inicio" type="date" value="<?= metasEscape($startDate) ?>" required></div>
                    <div class="col-md-3"><label class="form-label" for="commission-filter-end">Até</label><input class="form-control" id="commission-filter-end" name="fim" type="date" value="<?= metasEscape($endDate) ?>" required></div>
                    <div class="col-md-4">
                        <label class="form-label" for="commission-filter-employee">Funcionário</label>
                        <select class="form-select" id="commission-filter-employee" name="funcionario">
                            <option value="">Todos</option>
                            <?php foreach ($employees as $employee): ?>
                                <option value="<?= (int) $employee['id'] ?>"<?= $employeeFilter === (string) $employee['id'] ? ' selected' : '' ?>><?= metasEscape($employee['nome']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2 d-flex align-items-end"><button class="btn btn-secondary" type="submit">Filtrar</button></div>
                </form>
                <div class="table-responsive">
                    <table class="table table-striped align-middle">
                        <thead><tr><th>Funcionário</th><th>Salário base mensal</th><th>Comissão por item</th><th>Gorjeta individual</th><th>Rateio garçons por turno</th><th>Rateio equipe por turno</th><th>Bonificação por metas</th><th>Total remuneração</th></tr></thead>
                        <tbody>
                        <?php if (!$commissionRows): ?>
                            <tr><td colspan="8" class="text-center text-muted">Nenhum funcionário encontrado.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($commissionRows as $commission): ?>
                            <?php $total = (float) $commission['salario_base'] + (float) $commission['comissao'] + (float) $commission['gorjeta_comanda'] + (float) $commission['gorjeta_garcons_turno'] + (float) $commission['gorjeta_equipe_turno'] + (float) $commission['bonificacao']; ?>
                            <tr>
                                <td><?= metasEscape($commission['nome']) ?></td>
                                <td>R$ <?= number_format((float) $commission['salario_base'], 2, ',', '.') ?></td>
                                <td>R$ <?= number_format((float) $commission['comissao'], 2, ',', '.') ?></td>
                                <td>R$ <?= number_format((float) $commission['gorjeta_comanda'], 2, ',', '.') ?></td>
                                <td>R$ <?= number_format((float) $commission['gorjeta_garcons_turno'], 2, ',', '.') ?></td>
                                <td>R$ <?= number_format((float) $commission['gorjeta_equipe_turno'], 2, ',', '.') ?></td>
                                <td>R$ <?= number_format((float) $commission['bonificacao'], 2, ',', '.') ?></td>
                                <td class="fw-semibold">R$ <?= number_format($total, 2, ',', '.') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr class="table-light fw-semibold">
                                <td>Total exibido</td>
                                <td>R$ <?= number_format($commissionTotals['salario_base'], 2, ',', '.') ?></td>
                                <td>R$ <?= number_format($commissionTotals['comissao'], 2, ',', '.') ?></td>
                                <td>R$ <?= number_format($commissionTotals['gorjeta_comanda'], 2, ',', '.') ?></td>
                                <td>R$ <?= number_format($commissionTotals['gorjeta_garcons_turno'], 2, ',', '.') ?></td>
                                <td>R$ <?= number_format($commissionTotals['gorjeta_equipe_turno'], 2, ',', '.') ?></td>
                                <td>R$ <?= number_format($commissionTotals['bonificacao'], 2, ',', '.') ?></td>
                                <td>R$ <?= number_format(array_sum($commissionTotals), 2, ',', '.') ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </section>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
