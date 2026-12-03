<?php
require_once __DIR__ . '/../../includes/permissions.php';
requireModuleAccess('rh');
require_once __DIR__ . '/../../includes/functions.php';

$tituloPagina = 'Recursos Humanos';
require_once __DIR__ . '/../../includes/header.php';
?>
<main class="container py-4 rh-module-page">
    <header class="admin-view-heading">
        <div>
            <p class="dashboard-eyebrow">GESTÃO DE PESSOAS</p>
            <h1>Recursos Humanos</h1>
            <p>Funcionários, metas e valores mensais da equipe em um só lugar.</p>
        </div>
    </header>
    <section class="module-grid" aria-label="Áreas de Recursos Humanos">
        <a class="module-card module-card--blue" href="<?= htmlspecialchars(PathConfig::modules('rh/funcionarios.php'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="module-card-icon" aria-hidden="true"><i class="bi bi-person-vcard"></i></span>
            <span class="module-card-kicker">EQUIPE</span>
            <h2>Funcionários</h2>
            <p>Cadastre funcionários, salários base e vínculos de acesso.</p>
            <span class="module-card-action">Gerenciar funcionários</span>
        </a>
        <a class="module-card module-card--amber" href="<?= htmlspecialchars(PathConfig::modules('rh/metas.php?aba=metas'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="module-card-icon" aria-hidden="true"><i class="bi bi-graph-up"></i></span>
            <span class="module-card-kicker">DESEMPENHO</span>
            <h2>Metas e comissões</h2>
            <p>Acompanhe metas, comissões e gorjetas registradas.</p>
            <span class="module-card-action">Acessar metas</span>
        </a>
        <a class="module-card module-card--orange" href="<?= htmlspecialchars(PathConfig::modules('rh/pagamentos.php'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="module-card-icon" aria-hidden="true"><i class="bi bi-cash-coin"></i></span>
            <span class="module-card-kicker">FOLHA MENSAL</span>
            <h2>Pagamentos</h2>
            <p>Consulte o valor a pagar, registre descontos e arquive pagamentos mensais.</p>
            <span class="module-card-action">Consultar folha mensal</span>
        </a>
        <a class="module-card module-card--violet" href="<?= htmlspecialchars(PathConfig::modules('rh/taxa-servico.php'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="module-card-icon" aria-hidden="true"><i class="bi bi-percent"></i></span>
            <span class="module-card-kicker">DISTRIBUIÇÃO</span>
            <h2>Taxa de serviço</h2>
            <p>Consulte e configure as regras de distribuição da taxa.</p>
            <span class="module-card-action">Configurar taxa</span>
        </a>
    </section>
</main>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
