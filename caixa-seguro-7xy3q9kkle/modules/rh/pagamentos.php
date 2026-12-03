<?php
require_once __DIR__ . '/../../includes/permissions.php';
requireModuleAccess('rh');
require_once PathConfig::config('database.php');
require_once __DIR__ . '/../../includes/functions.php';

date_default_timezone_set('America/Sao_Paulo');
$database = new Database();
$db = $database->getConnection();

function rhPayrollTableExists(PDO $db, string $table): bool
{
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function rhPayrollColumnExists(PDO $db, string $table, string $column): bool
{
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function rhPayrollEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function rhPayrollValidMonth(string $month): bool
{
    $parsed = DateTime::createFromFormat('!Y-m', $month);
    $errors = DateTime::getLastErrors();
    return $parsed !== false
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $parsed->format('Y-m') === $month;
}

function rhPayrollDeductions(PDO $db, int $payrollId): float
{
    $stmt = $db->prepare(
        "SELECT COALESCE(SUM(valor), 0)
         FROM descontos_folha_pagamento
         WHERE folha_id = ? AND status = 'ativo'"
    );
    $stmt->execute([$payrollId]);
    return (float) $stmt->fetchColumn();
}

function rhPayrollRefresh(PDO $db, string $competencia, string $startDate, string $endDate): void
{
    $salaryExpression = rhPayrollColumnExists($db, 'funcionarios', 'salario') ? 'f.salario' : '0';
    $hasGoalScope = rhPayrollTableExists($db, 'metas_vendas')
        && rhPayrollColumnExists($db, 'metas_vendas', 'escopo')
        && rhPayrollColumnExists($db, 'metas_vendas', 'bonus_valor');
    $bonusExpression = '0';
    if ($hasGoalScope) {
        $bonusExpression = "COALESCE((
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
    }

    $stmt = $db->prepare(
        "SELECT f.id, f.nome, $salaryExpression AS salario_base,
                COALESCE(apuracao.comissao, 0) AS comissao,
                COALESCE(apuracao.gorjeta_comanda, 0) AS gorjeta_comanda,
                COALESCE(apuracao.gorjeta_garcons_turno, 0) AS gorjeta_garcons_turno,
                COALESCE(apuracao.gorjeta_equipe_turno, 0) AS gorjeta_equipe_turno,
                $bonusExpression AS bonificacao
         FROM funcionarios f
         LEFT JOIN (
             SELECT valores.funcionario_id,
                    SUM(valores.comissao) AS comissao,
                    SUM(valores.gorjeta_comanda) AS gorjeta_comanda,
                    SUM(valores.gorjeta_garcons_turno) AS gorjeta_garcons_turno,
                    SUM(valores.gorjeta_equipe_turno) AS gorjeta_equipe_turno
             FROM (
                 SELECT u.funcionario_id, SUM(ic.comissao_valor) AS comissao,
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
             ) valores
             WHERE valores.funcionario_id IS NOT NULL
             GROUP BY valores.funcionario_id
         ) apuracao ON apuracao.funcionario_id = f.id
         WHERE f.ativo = 1
         ORDER BY f.nome"
    );
    $params = [];
    if ($hasGoalScope) {
        $params[] = $startDate;
        $params[] = $endDate;
    }
    array_push(
        $params,
        $startDate, $endDate, $startDate, $endDate,
        $startDate, $endDate, $startDate, $endDate
    );
    $stmt->execute($params);
    $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $findStatement = $db->prepare(
        'SELECT id, status FROM folhas_pagamento_mensal WHERE funcionario_id = ? AND competencia = ?'
    );
    $insertStatement = $db->prepare(
        "INSERT INTO folhas_pagamento_mensal
            (funcionario_id, funcionario_nome_snapshot, competencia, periodo_inicio, periodo_fim,
             salario_base, comissao, gorjeta_comanda, gorjeta_garcons_turno, gorjeta_equipe_turno,
             bonificacao, descontos, valor_liquido, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 'aberta')"
    );
    $updateStatement = $db->prepare(
        "UPDATE folhas_pagamento_mensal
         SET funcionario_nome_snapshot = ?, periodo_inicio = ?, periodo_fim = ?,
             salario_base = ?, comissao = ?, gorjeta_comanda = ?, gorjeta_garcons_turno = ?,
             gorjeta_equipe_turno = ?, bonificacao = ?, descontos = ?, valor_liquido = ?
         WHERE id = ? AND status = 'aberta'"
    );

    foreach ($employees as $employee) {
        $findStatement->execute([(int) $employee['id'], $competencia]);
        $existing = $findStatement->fetch(PDO::FETCH_ASSOC);
        if ($existing && $existing['status'] === 'paga') {
            continue;
        }
        $payrollId = $existing ? (int) $existing['id'] : 0;
        $deductions = $payrollId > 0 ? rhPayrollDeductions($db, $payrollId) : 0.0;
        $gross = (float) $employee['salario_base']
            + (float) $employee['comissao']
            + (float) $employee['gorjeta_comanda']
            + (float) $employee['gorjeta_garcons_turno']
            + (float) $employee['gorjeta_equipe_turno']
            + (float) $employee['bonificacao'];
        $net = round($gross - $deductions, 2);
        if ($existing) {
            $updateStatement->execute([
                $employee['nome'],
                $startDate,
                $endDate,
                $employee['salario_base'],
                $employee['comissao'],
                $employee['gorjeta_comanda'],
                $employee['gorjeta_garcons_turno'],
                $employee['gorjeta_equipe_turno'],
                $employee['bonificacao'],
                $deductions,
                $net,
                $payrollId
            ]);
        } else {
            $insertStatement->execute([
                (int) $employee['id'],
                $employee['nome'],
                $competencia,
                $startDate,
                $endDate,
                $employee['salario_base'],
                $employee['comissao'],
                $employee['gorjeta_comanda'],
                $employee['gorjeta_garcons_turno'],
                $employee['gorjeta_equipe_turno'],
                $employee['bonificacao'],
                $net
            ]);
        }
    }
}

function rhPayrollUpdateNet(PDO $db, int $payrollId): void
{
    $stmt = $db->prepare(
        "UPDATE folhas_pagamento_mensal
         SET descontos = ?,
             valor_liquido = salario_base + comissao + gorjeta_comanda
                 + gorjeta_garcons_turno + gorjeta_equipe_turno + bonificacao - ?
         WHERE id = ? AND status = 'aberta'"
    );
    $deductions = rhPayrollDeductions($db, $payrollId);
    $stmt->execute([$deductions, $deductions, $payrollId]);
}

$hasPayrollSchema = rhPayrollTableExists($db, 'folhas_pagamento_mensal')
    && rhPayrollTableExists($db, 'descontos_folha_pagamento')
    && rhPayrollTableExists($db, 'funcionarios')
    && rhPayrollColumnExists($db, 'funcionarios', 'salario');
$hasCommissionSchema = rhPayrollTableExists($db, 'itens_comanda')
    && rhPayrollTableExists($db, 'comandas')
    && rhPayrollTableExists($db, 'gorjeta_distribuicoes_comanda')
    && rhPayrollTableExists($db, 'gorjeta_distribuicoes_turno')
    && rhPayrollTableExists($db, 'gorjeta_distribuicoes_turno_equipe_funcionarios')
    && rhPayrollTableExists($db, 'turnos_caixa')
    && rhPayrollTableExists($db, 'usuarios')
    && rhPayrollColumnExists($db, 'itens_comanda', 'comissao_valor')
    && rhPayrollColumnExists($db, 'itens_comanda', 'garcom_usuario_id')
    && rhPayrollColumnExists($db, 'itens_comanda', 'cancelado_em')
    && rhPayrollColumnExists($db, 'comandas', 'data_finalizacao')
    && rhPayrollColumnExists($db, 'usuarios', 'funcionario_id')
    && rhPayrollColumnExists($db, 'gorjeta_distribuicoes_comanda', 'funcionario_id')
    && rhPayrollColumnExists($db, 'gorjeta_distribuicoes_turno', 'funcionario_id')
    && rhPayrollColumnExists($db, 'gorjeta_distribuicoes_turno_equipe_funcionarios', 'funcionario_id')
    && rhPayrollColumnExists($db, 'turnos_caixa', 'data_fechamento');
if (!isset($_SESSION['csrf_rh_payroll'])) {
    $_SESSION['csrf_rh_payroll'] = bin2hex(random_bytes(32));
}

$competencia = (string) ($_GET['competencia'] ?? date('Y-m'));
$errorMessage = '';
$successMessage = '';
if (!rhPayrollValidMonth($competencia)) {
    $competencia = date('Y-m');
    $errorMessage = 'O mês informado era inválido; exibindo a competência atual.';
}
$startDate = $competencia . '-01';
$endDate = date('Y-m-t', strtotime($startDate));
$employeeFilter = trim((string) ($_GET['funcionario'] ?? ''));
if ($employeeFilter !== '' && (!ctype_digit($employeeFilter) || (int) $employeeFilter < 1)) {
    $employeeFilter = '';
    $errorMessage = 'O filtro de funcionário era inválido; exibindo todos.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $hasPayrollSchema && $hasCommissionSchema) {
    try {
        if (!hash_equals($_SESSION['csrf_rh_payroll'], (string) ($_POST['csrf_token'] ?? ''))) {
            throw new InvalidArgumentException('A sessão do formulário expirou. Atualize a página e tente novamente.');
        }
        $db->beginTransaction();
        rhPayrollRefresh($db, $competencia, $startDate, $endDate);
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'add_deduction') {
            $payrollId = filter_var($_POST['folha_id'] ?? null, FILTER_VALIDATE_INT);
            $type = (string) ($_POST['tipo'] ?? '');
            $description = trim((string) ($_POST['descricao'] ?? ''));
            $amount = (string) ($_POST['valor'] ?? '');
            if ($payrollId === false || $payrollId < 1
                || !in_array($type, ['desconto', 'perda_bonificacao'], true)
                || $description === '' || strlen($description) > 160
                || !is_numeric($amount) || (float) $amount <= 0 || (float) $amount > 9999999999.99) {
                throw new InvalidArgumentException('Informe uma descrição e um valor válido para o desconto.');
            }
            $stmt = $db->prepare(
                "SELECT id FROM folhas_pagamento_mensal
                 WHERE id = ? AND competencia = ? AND status = 'aberta'"
            );
            $stmt->execute([$payrollId, $competencia]);
            if (!$stmt->fetchColumn()) {
                throw new InvalidArgumentException('A folha não existe ou já foi paga.');
            }
            $stmt = $db->prepare(
                "INSERT INTO descontos_folha_pagamento
                    (folha_id, tipo, descricao, valor, registrado_por_usuario_id)
                 VALUES (?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $payrollId,
                $type,
                $description,
                round((float) $amount, 2),
                (int) $_SESSION['usuario_id']
            ]);
            rhPayrollUpdateNet($db, $payrollId);
            $successMessage = 'Desconto adicionado à folha.';
        } elseif ($action === 'cancel_deduction') {
            $deductionId = filter_var($_POST['desconto_id'] ?? null, FILTER_VALIDATE_INT);
            if ($deductionId === false || $deductionId < 1) {
                throw new InvalidArgumentException('Desconto inválido.');
            }
            $stmt = $db->prepare(
                "SELECT d.folha_id
                 FROM descontos_folha_pagamento d
                 JOIN folhas_pagamento_mensal f ON f.id = d.folha_id
                 WHERE d.id = ? AND d.status = 'ativo'
                   AND f.competencia = ? AND f.status = 'aberta'"
            );
            $stmt->execute([$deductionId, $competencia]);
            $payrollId = $stmt->fetchColumn();
            if ($payrollId === false) {
                throw new InvalidArgumentException('O desconto não foi encontrado ou a folha já foi paga.');
            }
            $stmt = $db->prepare(
                "UPDATE descontos_folha_pagamento
                 SET status = 'cancelado', cancelado_em = NOW(), cancelado_por_usuario_id = ?
                 WHERE id = ? AND status = 'ativo'"
            );
            $stmt->execute([(int) $_SESSION['usuario_id'], $deductionId]);
            rhPayrollUpdateNet($db, (int) $payrollId);
            $successMessage = 'Desconto removido da folha.';
        } elseif ($action === 'mark_paid' || $action === 'mark_all_paid') {
            if ($action === 'mark_paid') {
                $payrollId = filter_var($_POST['folha_id'] ?? null, FILTER_VALIDATE_INT);
                if ($payrollId === false || $payrollId < 1) {
                    throw new InvalidArgumentException('Folha inválida.');
                }
                $stmt = $db->prepare(
                    "UPDATE folhas_pagamento_mensal
                     SET status = 'paga', pago_em = NOW(), pago_por_usuario_id = ?
                     WHERE id = ? AND competencia = ? AND status = 'aberta'"
                );
                $stmt->execute([(int) $_SESSION['usuario_id'], $payrollId, $competencia]);
            } else {
                $stmt = $db->prepare(
                    "UPDATE folhas_pagamento_mensal
                     SET status = 'paga', pago_em = NOW(), pago_por_usuario_id = ?
                     WHERE competencia = ? AND status = 'aberta'"
                );
                $stmt->execute([(int) $_SESSION['usuario_id'], $competencia]);
            }
            if ($stmt->rowCount() < 1) {
                throw new InvalidArgumentException('Não há folhas abertas para confirmar como pagas.');
            }
            $successMessage = 'Pagamento confirmado e folha arquivada.';
        } else {
            throw new InvalidArgumentException('A operação solicitada não é válida.');
        }
        $db->commit();
        $resultCode = $action === 'add_deduction'
            ? 'desconto_adicionado'
            : ($action === 'cancel_deduction' ? 'desconto_removido' : 'pagamento_arquivado');
        $redirectUrl = PathConfig::modules(
            'rh/pagamentos.php?competencia=' . rawurlencode($competencia)
            . '&funcionario=' . rawurlencode($employeeFilter)
            . '&resultado=' . rawurlencode($resultCode)
        );
        header('Location: ' . $redirectUrl);
        exit;
    } catch (InvalidArgumentException $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $errorMessage = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Erro ao atualizar folha mensal: ' . $exception->getMessage());
        $errorMessage = 'Não foi possível atualizar a folha mensal. Confira as migrações e tente novamente.';
    }
} elseif ($hasPayrollSchema && $hasCommissionSchema) {
    try {
        $db->beginTransaction();
        rhPayrollRefresh($db, $competencia, $startDate, $endDate);
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Erro ao atualizar valores da folha mensal: ' . $exception->getMessage());
        $errorMessage = 'Não foi possível atualizar os valores mensais. Confira as migrações e tente novamente.';
    }
}

$employees = [];
$payrollRows = [];
$deductionsByPayroll = [];
$openTotal = 0.0;
$paidTotal = 0.0;
if (rhPayrollTableExists($db, 'funcionarios')) {
    $stmt = $db->query('SELECT id, nome FROM funcionarios WHERE ativo = 1 ORDER BY nome');
    $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
if ($hasPayrollSchema) {
    $sql = "SELECT f.*, COALESCE(d.total_descontos, 0) AS total_descontos
            FROM folhas_pagamento_mensal f
            LEFT JOIN (
                SELECT folha_id, SUM(valor) AS total_descontos
                FROM descontos_folha_pagamento
                WHERE status = 'ativo'
                GROUP BY folha_id
            ) d ON d.folha_id = f.id
            WHERE f.competencia = ?";
    $params = [$competencia];
    if ($employeeFilter !== '') {
        $sql .= ' AND f.funcionario_id = ?';
        $params[] = (int) $employeeFilter;
    }
    $sql .= ' ORDER BY f.funcionario_nome_snapshot';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $payrollRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $db->prepare(
        "SELECT d.*
         FROM descontos_folha_pagamento d
         JOIN folhas_pagamento_mensal f ON f.id = d.folha_id
         WHERE f.competencia = ?"
         . ($employeeFilter !== '' ? ' AND f.funcionario_id = ?' : '')
         . ' ORDER BY d.created_at, d.id'
    );
    $stmt->execute($employeeFilter !== '' ? [$competencia, (int) $employeeFilter] : [$competencia]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $deduction) {
        $deductionsByPayroll[(int) $deduction['folha_id']][] = $deduction;
    }
    foreach ($payrollRows as $payroll) {
        if ($payroll['status'] === 'paga') {
            $paidTotal += (float) $payroll['valor_liquido'];
        } else {
            $openTotal += (float) $payroll['valor_liquido'];
        }
    }
}

$export = (string) ($_GET['export'] ?? '');
if ($export === 'csv' && $hasPayrollSchema) {
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Não foi possível gerar a planilha da folha mensal.');
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="folha-' . $competencia . '.csv"');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, [
        'Funcionário', 'Competência', 'Salário base', 'Comissão', 'Gorjeta individual',
        'Rateio garçons', 'Rateio equipe', 'Bonificação', 'Descontos', 'Valor líquido', 'Situação'
    ], ';', '"', '\\');
    foreach ($payrollRows as $payroll) {
        $name = (string) $payroll['funcionario_nome_snapshot'];
        if (preg_match('/^[\x00-\x20]*[=+\-@]/', $name)) {
            $name = "'" . $name;
        }
        fputcsv($output, [
            $name,
            $competencia,
            number_format((float) $payroll['salario_base'], 2, ',', '.'),
            number_format((float) $payroll['comissao'], 2, ',', '.'),
            number_format((float) $payroll['gorjeta_comanda'], 2, ',', '.'),
            number_format((float) $payroll['gorjeta_garcons_turno'], 2, ',', '.'),
            number_format((float) $payroll['gorjeta_equipe_turno'], 2, ',', '.'),
            number_format((float) $payroll['bonificacao'], 2, ',', '.'),
            number_format((float) $payroll['total_descontos'], 2, ',', '.'),
            number_format((float) $payroll['valor_liquido'], 2, ',', '.'),
            $payroll['status'] === 'paga' ? 'Pago' : 'Em aberto'
        ], ';', '"', '\\');
    }
    fclose($output);
    exit;
}

$resultMessages = [
    'desconto_adicionado' => 'Desconto adicionado à folha.',
    'desconto_removido' => 'Desconto removido da folha.',
    'pagamento_arquivado' => 'Pagamento confirmado e folha arquivada.'
];
$result = (string) ($_GET['resultado'] ?? '');
if (isset($resultMessages[$result])) {
    $successMessage = $resultMessages[$result];
}
$tituloPagina = 'Folha mensal | Recursos Humanos';
require_once __DIR__ . '/../../includes/header.php';
?>
<main class="container py-4 rh-module-page payroll-page">
    <header class="admin-view-heading">
        <div>
            <a class="admin-back-link" href="<?= rhPayrollEscape(PathConfig::modules('rh/')) ?>">
                <i class="bi bi-arrow-left" aria-hidden="true"></i> Recursos Humanos
            </a>
            <p class="dashboard-eyebrow">FOLHA DE PAGAMENTO</p>
            <h1>Pagamentos mensais</h1>
            <p>Consulte os valores apurados por funcionário, registre descontos e arquive o pagamento do mês.</p>
        </div>
    </header>
    <nav class="admin-section-nav" aria-label="Seções de Recursos Humanos">
        <a class="admin-section-link" href="<?= rhPayrollEscape(PathConfig::modules('rh/funcionarios.php')) ?>"><i class="bi bi-person-lines-fill" aria-hidden="true"></i> Funcionários</a>
        <a class="admin-section-link" href="<?= rhPayrollEscape(PathConfig::modules('rh/metas.php?aba=metas')) ?>"><i class="bi bi-trophy" aria-hidden="true"></i> Metas</a>
        <a class="admin-section-link is-active" href="<?= rhPayrollEscape(PathConfig::modules('rh/pagamentos.php')) ?>" aria-current="page"><i class="bi bi-cash-stack" aria-hidden="true"></i> Folha mensal</a>
        <a class="admin-section-link" href="<?= rhPayrollEscape(PathConfig::modules('rh/taxa-servico.php')) ?>"><i class="bi bi-cash-coin" aria-hidden="true"></i> Taxa de serviço</a>
    </nav>

    <?php if (!$hasPayrollSchema || !$hasCommissionSchema): ?>
        <div class="alert alert-warning" role="alert">
            Execute <code>migracao_metas_pagamentos_funcionarios.sql</code> e depois <code>migracao_modulo_rh.sql</code>, além das migrações do motor de gorjetas, para habilitar a folha mensal.
        </div>
    <?php endif; ?>
    <?php if ($errorMessage !== ''): ?><div class="alert alert-danger" role="alert"><?= rhPayrollEscape($errorMessage) ?></div><?php endif; ?>
    <?php if ($successMessage !== ''): ?><div class="alert alert-success" role="status"><?= rhPayrollEscape($successMessage) ?></div><?php endif; ?>

    <section class="card shadow-sm mb-4">
        <div class="card-body">
            <form method="get" class="row g-3 align-items-end payroll-filter-grid">
                <div class="col-md-4">
                    <label class="form-label" for="payroll-month">Mês de pagamento</label>
                    <input class="form-control" id="payroll-month" name="competencia" type="month" value="<?= rhPayrollEscape($competencia) ?>" required>
                </div>
                <div class="col-md-5">
                    <label class="form-label" for="payroll-employee">Funcionário</label>
                    <select class="form-select" id="payroll-employee" name="funcionario">
                        <option value="">Todos os funcionários</option>
                        <?php foreach ($employees as $employee): ?>
                            <option value="<?= (int) $employee['id'] ?>"<?= $employeeFilter === (string) $employee['id'] ? ' selected' : '' ?>><?= rhPayrollEscape($employee['nome']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3"><button class="btn btn-primary payroll-filter-submit" type="submit"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Atualizar valores</button></div>
            </form>
            <p class="form-text mt-3 mb-0">Competência <?= date('m/Y', strtotime($startDate)) ?>. Valores variáveis e salário são atualizados ao abrir ou atualizar esta folha enquanto ela estiver aberta; folhas pagas permanecem arquivadas sem alterações.</p>
        </div>
    </section>

    <section class="row g-3 mb-4" aria-label="Totais da folha">
        <div class="col-md-6 payroll-kpi payroll-kpi--open"><div class="card shadow-sm h-100"><div class="card-body"><div class="text-muted">Total em aberto</div><div class="h3 mb-0 payroll-kpi-value">R$ <?= number_format($openTotal, 2, ',', '.') ?></div></div></div></div>
        <div class="col-md-6 payroll-kpi payroll-kpi--paid"><div class="card shadow-sm h-100"><div class="card-body"><div class="text-muted">Total arquivado como pago</div><div class="h3 mb-0 payroll-kpi-value">R$ <?= number_format($paidTotal, 2, ',', '.') ?></div></div></div></div>
    </section>

    <section class="card shadow-sm">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <h2 class="h5 card-title mb-0">Demonstrativo mensal</h2>
                <div class="payroll-table-actions">
                    <?php if ($payrollRows && $employeeFilter === ''): ?>
                        <form method="post" class="payroll-mark-all-form" onsubmit="return confirm('Confirmar como pagos todos os funcionários com folha aberta neste mês? Os valores ficarão arquivados e não serão recalculados.')">
                            <input type="hidden" name="csrf_token" value="<?= rhPayrollEscape($_SESSION['csrf_rh_payroll']) ?>">
                            <input type="hidden" name="action" value="mark_all_paid">
                            <button type="submit" class="btn btn-success"><i class="bi bi-check2-all" aria-hidden="true"></i> Confirmar pagamento de todos em aberto</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($payrollRows && $hasCommissionSchema): ?>
                        <a class="btn btn-outline-secondary btn-sm payroll-export-button" href="<?= rhPayrollEscape(PathConfig::modules('rh/pagamentos.php?competencia=' . rawurlencode($competencia) . '&funcionario=' . rawurlencode($employeeFilter) . '&export=csv')) ?>">Exportar CSV</a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle payroll-table">
                    <thead><tr><th>Funcionário</th><th>Salário base</th><th>Comissão</th><th>Gorjeta individual</th><th>Rateio garçons</th><th>Rateio equipe</th><th>Metas</th><th>Descontos</th><th>Líquido</th><th>Status</th><th>Ações</th></tr></thead>
                    <tbody>
                    <?php if (!$payrollRows): ?>
                        <tr><td colspan="11" class="text-center text-muted">Nenhuma folha encontrada para este mês. Confirme se há funcionários ativos e se as migrações foram executadas.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($payrollRows as $payroll): ?>
                        <?php $isOpen = $payroll['status'] === 'aberta'; ?>
                        <tr>
                            <td><?= rhPayrollEscape($payroll['funcionario_nome_snapshot']) ?></td>
                            <td class="payroll-money<?= (float) $payroll['salario_base'] === 0.0 ? ' payroll-value-zero' : '' ?>">R$ <?= number_format((float) $payroll['salario_base'], 2, ',', '.') ?></td>
                            <td class="payroll-money<?= (float) $payroll['comissao'] === 0.0 ? ' payroll-value-zero' : '' ?>">R$ <?= number_format((float) $payroll['comissao'], 2, ',', '.') ?></td>
                            <td class="payroll-money<?= (float) $payroll['gorjeta_comanda'] === 0.0 ? ' payroll-value-zero' : '' ?>">R$ <?= number_format((float) $payroll['gorjeta_comanda'], 2, ',', '.') ?></td>
                            <td class="payroll-money<?= (float) $payroll['gorjeta_garcons_turno'] === 0.0 ? ' payroll-value-zero' : '' ?>">R$ <?= number_format((float) $payroll['gorjeta_garcons_turno'], 2, ',', '.') ?></td>
                            <td class="payroll-money<?= (float) $payroll['gorjeta_equipe_turno'] === 0.0 ? ' payroll-value-zero' : '' ?>">R$ <?= number_format((float) $payroll['gorjeta_equipe_turno'], 2, ',', '.') ?></td>
                            <td class="payroll-money<?= (float) $payroll['bonificacao'] === 0.0 ? ' payroll-value-zero' : '' ?>">R$ <?= number_format((float) $payroll['bonificacao'], 2, ',', '.') ?></td>
                            <td class="payroll-money<?= (float) $payroll['total_descontos'] === 0.0 ? ' payroll-value-zero' : '' ?>">R$ <?= number_format((float) $payroll['total_descontos'], 2, ',', '.') ?></td>
                            <td class="payroll-money payroll-net<?= (float) $payroll['valor_liquido'] === 0.0 ? ' payroll-value-zero' : '' ?>">R$ <?= number_format((float) $payroll['valor_liquido'], 2, ',', '.') ?></td>
                            <td>
                                <span class="badge payroll-status-badge payroll-status-<?= $isOpen ? 'open' : 'paid' ?>"><?= $isOpen ? 'Em aberto' : 'Pago' ?></span>
                                <?php if (!$isOpen && $payroll['pago_em']): ?><br><small><?= date('d/m/Y H:i', strtotime($payroll['pago_em'])) ?></small><?php endif; ?>
                            </td>
                            <td>
                                <?php if ($isOpen): ?>
                                    <div class="payroll-row-actions">
                                    <details>
                                        <summary class="btn btn-sm btn-danger payroll-deductions-toggle">Descontos</summary>
                                        <div class="small mb-2">
                                            <?php foreach ($deductionsByPayroll[(int) $payroll['id']] ?? [] as $deduction): ?>
                                                <?php if ($deduction['status'] === 'ativo'): ?>
                                                    <div class="d-flex justify-content-between gap-2">
                                                        <span><?= rhPayrollEscape($deduction['tipo'] === 'perda_bonificacao' ? 'Perda de bonificação: ' : '') ?><?= rhPayrollEscape($deduction['descricao']) ?> — R$ <?= number_format((float) $deduction['valor'], 2, ',', '.') ?></span>
                                                        <form method="post">
                                                            <input type="hidden" name="csrf_token" value="<?= rhPayrollEscape($_SESSION['csrf_rh_payroll']) ?>">
                                                            <input type="hidden" name="action" value="cancel_deduction">
                                                            <input type="hidden" name="desconto_id" value="<?= (int) $deduction['id'] ?>">
                                                            <button class="btn btn-sm btn-link text-danger p-0" type="submit" aria-label="Remover desconto">Remover</button>
                                                        </form>
                                                    </div>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </div>
                                        <form method="post" class="row g-2">
                                            <input type="hidden" name="csrf_token" value="<?= rhPayrollEscape($_SESSION['csrf_rh_payroll']) ?>">
                                            <input type="hidden" name="action" value="add_deduction">
                                            <input type="hidden" name="folha_id" value="<?= (int) $payroll['id'] ?>">
                                            <div class="col-12">
                                                <select class="form-select form-select-sm" name="tipo" required>
                                                    <option value="desconto">Desconto</option>
                                                    <option value="perda_bonificacao">Perda de bonificação</option>
                                                </select>
                                            </div>
                                            <div class="col-12"><input class="form-control form-control-sm" name="descricao" maxlength="160" placeholder="Ex.: INSS, falta ou ajuste" required></div>
                                            <div class="col-7"><input class="form-control form-control-sm" name="valor" type="number" min="0.01" max="9999999999.99" step="0.01" placeholder="Valor (R$)" required></div>
                                            <div class="col-5"><button class="btn btn-sm btn-outline-primary w-100" type="submit">Adicionar</button></div>
                                        </form>
                                    </details>
                                    <form method="post" class="payroll-mark-paid-form" onsubmit="return confirm('Confirmar como pago e arquivar o valor líquido desta folha?')">
                                        <input type="hidden" name="csrf_token" value="<?= rhPayrollEscape($_SESSION['csrf_rh_payroll']) ?>">
                                        <input type="hidden" name="action" value="mark_paid">
                                        <input type="hidden" name="folha_id" value="<?= (int) $payroll['id'] ?>">
                                        <button class="btn btn-sm btn-success payroll-mark-paid-button" type="submit">Marcar paga</button>
                                    </form>
                                    </div>
                                <?php else: ?>
                                    <span class="text-muted small">Arquivada</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="small text-muted mb-0">Os descontos são informados em reais pelo RH. O sistema não presume percentuais ou regras legais de INSS. Informe faltas e perdas de bonificação como lançamentos manuais.</p>
        </div>
    </section>
</main>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
