// modules/admin/admin.js

function openUserModal(user) {
    const modalEl = document.getElementById('userModal');
    const userId = document.getElementById('userId');
    const userNome = document.getElementById('userNome');
    const userEmail = document.getElementById('userEmail');
    const userSenha = document.getElementById('userSenha');
    const userPerfil = document.getElementById('userPerfil');
    const userFuncionario = document.getElementById('userFuncionario');
    const userAtivo = document.getElementById('userAtivo');

    if (!modalEl || !userId || !userNome || !userEmail || !userSenha || !userPerfil || !userFuncionario || !userAtivo) {
        console.error('Não foi possível abrir o formulário: os campos de usuário estão indisponíveis.');
        return;
    }

    if (!user) {
        userId.value = '';
        userNome.value = '';
        userEmail.value = '';
        userSenha.value = '';
        userPerfil.value = 'caixa';
        userFuncionario.value = '';
        userAtivo.checked = true;
    } else {
        userId.value = user.id || '';
        userNome.value = user.nome || '';
        userEmail.value = user.email || '';
        userSenha.value = '';
        userPerfil.value = user.perfil || 'caixa';
        userFuncionario.value = user.funcionarioId || '';
        userAtivo.checked = !!user.ativo;
    }

    atualizarFuncionariosDisponiveis(userFuncionario, userPerfil.value, userId.value, userFuncionario.value);
    userSenha.required = !userId.value;
    const title = document.getElementById('userModalTitle');
    const icon = document.createElement('i');
    icon.className = `bi ${user ? 'bi-pencil-square' : 'bi-person-plus'}`;
    icon.setAttribute('aria-hidden', 'true');
    title.replaceChildren(icon, document.createTextNode(` ${user ? 'Editar usuário' : 'Novo usuário'}`));
    if (!window.bootstrap || !window.bootstrap.Modal) {
        console.error('Não foi possível abrir o formulário: Bootstrap Modal não foi carregado.');
        return;
    }

    window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
}

function atualizarFuncionariosDisponiveis(select, perfil, usuarioId, funcionarioAtual) {
    select.disabled = false;
    select.required = perfil !== 'rh';
    const label = document.getElementById('userFuncionarioLabel');
    if (label) {
        label.textContent = perfil === 'rh' ? 'Funcionário vinculado (opcional)' : 'Funcionário *';
    }
    const categoriaPorPerfil = {
        admin: 'admin',
        rh: 'rh',
        caixa: 'caixa',
        estoque: 'estoque',
        garcom: 'garcom'
    };
    const categoriaEsperada = categoriaPorPerfil[perfil];
    Array.from(select.options).forEach((option, index) => {
        if (index === 0) return;
        const linkedUser = option.dataset.linkedUser || '0';
        const matchesProfile = option.dataset.categoria === categoriaEsperada;
        const available = linkedUser === '0' || linkedUser === usuarioId || option.value === funcionarioAtual;
        option.hidden = !matchesProfile || !available;
        option.disabled = !matchesProfile || !available;
    });
    const selected = select.selectedOptions[0];
    if (selected && (selected.hidden || selected.disabled)) {
        select.value = '';
    }
}

document.addEventListener('DOMContentLoaded', function () {
    const waiterRate = document.getElementById('percentual_taxa_garcons');
    const teamRate = document.getElementById('percentual_taxa_equipe');
    const totalRate = document.getElementById('percentual-total-taxa');
    const updateTotalRate = () => {
        if (!waiterRate || !teamRate || !totalRate) return;
        const total = (Number(waiterRate.value) || 0) + (Number(teamRate.value) || 0);
        totalRate.textContent = `${total.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}%`;
        const exceedsLimit = total > 100;
        waiterRate.setCustomValidity(exceedsLimit ? 'A soma dos percentuais não pode exceder 100%.' : '');
        teamRate.setCustomValidity(exceedsLimit ? 'A soma dos percentuais não pode exceder 100%.' : '');
    };
    if (waiterRate) waiterRate.addEventListener('input', updateTotalRate);
    if (teamRate) teamRate.addEventListener('input', updateTotalRate);
    updateTotalRate();

    const btnNovo = document.getElementById('btn-novo-usuario');
    if (btnNovo) btnNovo.addEventListener('click', () => openUserModal(null));
    const userPerfil = document.getElementById('userPerfil');
    const userFuncionario = document.getElementById('userFuncionario');
    if (userPerfil && userFuncionario) {
        userPerfil.addEventListener('change', () => {
            atualizarFuncionariosDisponiveis(userFuncionario, userPerfil.value, document.getElementById('userId').value, userFuncionario.value);
        });
    }

    document.querySelectorAll('[data-edit-user]').forEach((button) => {
        button.addEventListener('click', function () {
            openUserModal({
                id: this.dataset.id,
                nome: this.dataset.nome,
                email: this.dataset.email,
                perfil: this.dataset.perfil,
                funcionarioId: this.dataset.funcionarioId,
                ativo: this.dataset.ativo === '1'
            });
        });
    });
});
