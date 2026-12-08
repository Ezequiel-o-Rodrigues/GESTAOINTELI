// modules/caixa/caixa.js
// Proteção contra dupla inicialização/declaração quando o script é incluído mais de uma vez
if (window.CaixaSystemAlreadyLoaded) {
    console.warn('CaixaSystem já carregado. Ignorando segunda inclusão.');
} else {
    window.CaixaSystemAlreadyLoaded = true;

    class CaixaSystem {
    constructor() {
        this.comandaAtual = null;
        this.itensComanda = [];
        this.itensLivresComanda = [];
        this.totalComanda = 0;
        this.taxaGorjeta = 0;
        this.totalAPagar = 0;
        this.produtos = [];
        this.carregando = false;
        this.caixaSessaoAberta = false;
        this.caixaStatusVerificado = false;
        this.previewFechamentoCaixa = false;
        this.turnoForaHorario = false;
        this.turnoSessaoAberto = false;
        this.turnoNecessario = false;
        this.turnoStatusVerificado = false;
        this.productionOrderId = null;
        
        this.init();
    }
    
    async init() {
        await this.carregarProdutos();
        this.configurarEventos();
        this.atualizarUIComanda();
        this.carregarStatusTurno();
        this.carregarStatusCaixa();

        this.mostrarToast('Sistema de caixa carregado', 'success');
    }
    
    configurarEventos() {
        // Nota: botões finalizarComanda e cancelarComanda têm onclick inline no template
        // que delega para as funções globais, então não registramos listeners aqui
        // para evitar duplicação de chamadas
        
        // Busca de produtos (aceitar nomes de id alternativos do template)
        const buscaInput = document.getElementById('busca-produto') || document.getElementById('search-produto');
        if (buscaInput) {
            buscaInput.addEventListener('input', (e) => {
                this.filtrarProdutos(e.target.value);
            });
        }

        const filtroCategoria = document.getElementById('filtro-categoria');
        if (filtroCategoria) {
            filtroCategoria.addEventListener('change', () => this.filtrarProdutos());
        }

        const openShiftButton = document.getElementById('btn-abrir-turno');
        if (openShiftButton) openShiftButton.addEventListener('click', () => this.processarTurno('open'));
        const closeShiftButton = document.getElementById('btn-fechar-turno');
        if (closeShiftButton) closeShiftButton.addEventListener('click', () => this.processarTurno('close'));
        const exceptionModal = document.getElementById('modalExcecaoTurno');
        if (exceptionModal) {
            exceptionModal.addEventListener('click', (event) => {
                if (event.target === exceptionModal) this.fecharModalCaixa('modalExcecaoTurno');
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && exceptionModal.style.display !== 'none') {
                    this.fecharModalCaixa('modalExcecaoTurno');
                }
            });
        }
        const confirmExceptionButton = document.getElementById('confirmarExcecaoTurno');
        if (confirmExceptionButton) {
            confirmExceptionButton.addEventListener('click', () => {
                const reason = document.getElementById('justificativaExcecaoTurno');
                if (!reason || !reason.value.trim()) {
                    if (reason) reason.reportValidity();
                    return;
                }
                this.processarTurno('open', reason.value.trim());
            });
        }
        const transferButton = document.getElementById('btn-transferir-titular');
        if (transferButton) transferButton.addEventListener('click', () => this.abrirTransferenciaTitular());
        const productionButton = document.getElementById('btn-preparar-producao');
        if (productionButton) productionButton.addEventListener('click', () => this.prepararTicketsProducao());
        const cancelTransferButton = document.getElementById('cancelarTransferenciaTitular');
        if (cancelTransferButton) cancelTransferButton.addEventListener('click', () => this.fecharTransferenciaTitular());
        const confirmTransferButton = document.getElementById('confirmarTransferenciaTitular');
        if (confirmTransferButton) confirmTransferButton.addEventListener('click', () => this.confirmarTransferenciaTitular());
        const openCashButton = document.getElementById('btn-abrir-caixa');
        if (openCashButton) openCashButton.addEventListener('click', () => this.abrirModalCaixa('modalAbrirCaixa'));
        const movementCashButton = document.getElementById('btn-movimento-caixa');
        if (movementCashButton) movementCashButton.addEventListener('click', () => this.abrirModalCaixa('modalMovimentoCaixa'));
        const closeCashButton = document.getElementById('btn-fechar-caixa');
        if (closeCashButton) closeCashButton.addEventListener('click', () => this.abrirModalFechamentoCaixa());
        const printCloseButton = document.getElementById('btn-imprimir-fechamento');
        if (printCloseButton) printCloseButton.addEventListener('click', () => {
            document.body.classList.add('printing-cash-closure');
            window.print();
        });
        window.addEventListener('afterprint', () => document.body.classList.remove('printing-cash-closure'));
        document.querySelectorAll('[data-close-cash-modal]').forEach((button) => {
            button.addEventListener('click', () => this.fecharModalCaixa(button.dataset.closeCashModal));
        });
        const openCashForm = document.getElementById('formAbrirCaixa');
        if (openCashForm) openCashForm.addEventListener('submit', (event) => this.abrirCaixa(event));
        const movementCashForm = document.getElementById('formMovimentoCaixa');
        if (movementCashForm) movementCashForm.addEventListener('submit', (event) => this.registrarMovimentoCaixa(event));
        const closeCashForm = document.getElementById('formFecharCaixa');
        if (closeCashForm) closeCashForm.addEventListener('submit', (event) => this.fecharCaixa(event));
        const previewCloseButton = document.getElementById('btn-calcular-fechamento');
        if (previewCloseButton) previewCloseButton.addEventListener('click', () => this.calcularFechamentoCaixa());
        const paymentForm = document.getElementById('formPagamentoComanda');
        if (paymentForm) paymentForm.addEventListener('submit', (event) => this.confirmarPagamentoComanda(event));
        const addPaymentButton = document.getElementById('btnAdicionarFormaPagamento');
        if (addPaymentButton) addPaymentButton.addEventListener('click', () => {
            this.adicionarLinhaPagamento();
            this.atualizarResumoPagamento();
        });
        
        // Filtro por categoria
        document.querySelectorAll('.categoria-btn').forEach(btn => {
            btn.addEventListener('click', (e) => {
                this.filtrarPorCategoria(e.target.dataset.categoria);
            });
        });
        
        // Foco automático na busca
        if (buscaInput) {
            buscaInput.focus();
        }

        // NOTA: Os produtos têm onclick inline no template (adicionarProduto)
        // que delega para this.adicionarItem(), então NÃO registramos listeners aqui
        // para evitar duplicação de chamadas de clique
    }
    
    carregarProdutos() {
        this.produtos = Array.from(document.querySelectorAll('.produto-card[data-produto-id]')).map((card) => ({
            id: card.dataset.produtoId,
            nome: card.dataset.produtoNome || '',
            preco: card.dataset.produtoPreco || '0',
            categoria_id: card.dataset.produtoCategoria || ''
        }));
    }

    apiUrl(endpoint) {
        const apiBase = window.appConfig && window.appConfig.apiBase;
        if (!apiBase) {
            throw new Error('URL da API do caixa não foi configurada');
        }
        return apiBase + endpoint.replace(/^\/+/, '');
    }

    atualizarAvisoAbertura() {
        const overlay = document.getElementById('cash-prerequisite-overlay');
        const message = document.getElementById('cash-prerequisite-message');
        if (!overlay || !message) {
            console.error('O aviso de abertura do caixa não foi encontrado.');
            return;
        }

        const caixaFechado = this.caixaStatusVerificado && !this.caixaSessaoAberta;
        const turnoFechado = this.turnoStatusVerificado && this.turnoNecessario && !this.turnoSessaoAberto;
        const precisaAbertura = caixaFechado || turnoFechado;
        overlay.hidden = !precisaAbertura;
        if (!precisaAbertura) return;

        if (caixaFechado && turnoFechado) {
            message.textContent = 'Abra o caixa e inicie o turno para começar os atendimentos.';
        } else if (caixaFechado) {
            message.textContent = 'Abra o caixa para começar. Se o controle de turnos estiver ativo, inicie também o turno.';
        } else {
            message.textContent = 'O caixa está aberto. Inicie o turno para continuar os atendimentos.';
        }
    }

    async carregarStatusTurno() {
        const panel = document.getElementById('turno-caixa-panel');
        const status = document.getElementById('turno-caixa-status');
        const participants = document.getElementById('turno-caixa-participantes');
        const summaryStatus = document.getElementById('cash-operations-status');
        const openButton = document.getElementById('btn-abrir-turno');
        const closeButton = document.getElementById('btn-fechar-turno');
        if (!panel || !status || !openButton || !closeButton) return;

        try {
            const response = await fetch(this.apiUrl('turno_caixa.php'));
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Não foi possível consultar o turno.');
            }

            const turnoAberto = !!data.turno;
            this.turnoForaHorario = !!data.fora_horario;
            const precisaTurno = data.taxa_ativa
                && (Number(data.percentual_taxa_equipe) > 0 || Number(data.percentual_taxa_garcons) > 0);
            this.turnoSessaoAberto = turnoAberto;
            this.turnoNecessario = !!precisaTurno;
            this.turnoStatusVerificado = true;
            this.atualizarAvisoAbertura();
            const podeAbrirTurno = precisaTurno;
            panel.hidden = !podeAbrirTurno && !turnoAberto;
            panel.classList.toggle('d-flex', !panel.hidden);
            if (!turnoAberto) {
                if (data.turno_previsto) {
                    status.textContent = `Nenhum turno aberto. Horário atual: ${data.turno_previsto.nome} (${data.turno_previsto.hora_inicio}–${data.turno_previsto.hora_fim}).`;
                    if (summaryStatus) summaryStatus.textContent = `Sem turno aberto · ${data.turno_previsto.nome}`;
                } else {
                    status.textContent = 'Nenhum turno configurado para o horário atual. A abertura exigirá justificativa.';
                    if (summaryStatus) summaryStatus.textContent = 'Fora do horário configurado';
                }
                if (participants) participants.textContent = '';
                openButton.hidden = !podeAbrirTurno;
                closeButton.hidden = true;
                return;
            }

            const openedAt = data.turno.data_abertura
                ? new Date(data.turno.data_abertura.replace(' ', 'T')).toLocaleString('pt-BR')
                : '';
            const turnoNome = data.turno.turno_nome_snapshot || `#${data.turno.id}`;
            const exceptionReason = data.turno.abertura_excepcional_justificativa;
            status.textContent = `Turno ${turnoNome} (#${data.turno.id}) aberto${openedAt ? ` desde ${openedAt}` : ''}.`;
            if (summaryStatus) summaryStatus.textContent = `Turno ${turnoNome} aberto`;
            if (exceptionReason) status.textContent += ` Exceção: ${exceptionReason}.`;
            if (data.turno.auto_close_bloqueado_em) {
                status.textContent += ' O fechamento automático foi bloqueado por comandas abertas; feche este turno manualmente.';
            }
            if (participants) {
                const waiterNames = (data.participantes || []).map((person) => person.nome_snapshot).filter(Boolean);
                const teamNames = (data.participantes_equipe || []).map((person) => person.nome_snapshot).filter(Boolean);
                const groups = [];
                if (waiterNames.length) groups.push(`Garçons: ${waiterNames.join(', ')}`);
                if (teamNames.length) groups.push(`Equipe: ${teamNames.join(', ')}`);
                participants.textContent = groups.length ? `Participantes — ${groups.join(' | ')}` : 'Sem participantes.';
            }
            openButton.hidden = true;
            closeButton.hidden = false;
        } catch (error) {
            this.turnoStatusVerificado = false;
            panel.hidden = window.appConfig.tipDistributionMode !== 'global'
                && !(window.appConfig.tipEnabled && Number(window.appConfig.tipTeamRate) > 0);
            panel.classList.toggle('d-flex', !panel.hidden);
            status.textContent = error.message || 'Não foi possível consultar o turno.';
            if (summaryStatus) summaryStatus.textContent = 'Não foi possível consultar o turno';
            openButton.hidden = true;
            closeButton.hidden = true;
            this.atualizarAvisoAbertura();
        }
    }

    formatarMoeda(valor) {
        return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(valor) || 0);
    }

    mostrarModalCaixa(id) {
        const modal = document.getElementById(id);
        if (!modal) return;
        modal.style.display = 'flex';
        modal.setAttribute('aria-hidden', 'false');
    }

    fecharModalCaixa(id) {
        const modal = document.getElementById(id);
        if (!modal) return;
        modal.style.display = 'none';
        modal.setAttribute('aria-hidden', 'true');
    }

    async requisitarCaixa(payload) {
        const response = await fetch(this.apiUrl('fechamento_caixa.php'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ...payload, csrf_token: window.appConfig.cashierCsrfToken })
        });
        const data = await response.json();
        if (!response.ok || !data.success) {
            throw new Error(data.message || 'Não foi possível processar o caixa.');
        }
        return data;
    }

    async carregarStatusCaixa() {
        const status = document.getElementById('fechamento-caixa-status');
        const resumo = document.getElementById('fechamento-caixa-resumo');
        const movements = document.getElementById('fechamento-caixa-movimentos');
        const closeHistory = document.getElementById('fechamento-caixa-ultima-conferencia');
        const closeHistoryLines = document.getElementById('fechamento-caixa-ultima-conferencia-linhas');
        const closeHistoryNote = document.getElementById('fechamento-caixa-ultima-observacao');
        const openButton = document.getElementById('btn-abrir-caixa');
        const movementButton = document.getElementById('btn-movimento-caixa');
        const closeButton = document.getElementById('btn-fechar-caixa');
        if (!status || !resumo || !openButton || !movementButton || !closeButton) return;

        try {
            const response = await fetch(this.apiUrl('fechamento_caixa.php'));
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Não foi possível consultar o caixa.');
            }

            this.caixaSessaoAberta = !!data.sessao;
            this.caixaStatusVerificado = true;
            this.atualizarAvisoAbertura();
            const dataSessao = data.sessao;
            const movimentos = dataSessao ? (data.movimentos || []) : ((data.ultima_sessao && data.ultima_sessao.movimentos) || []);
            if (closeHistory) closeHistory.hidden = !!dataSessao || !data.ultima_sessao;
            if (movements) {
                movements.replaceChildren();
                movimentos.slice(0, 5).forEach((movimento) => {
                    const item = document.createElement('li');
                    const dataMovimento = movimento.created_at
                        ? new Date(movimento.created_at.replace(' ', 'T')).toLocaleString('pt-BR')
                        : '';
                    item.textContent = `${dataMovimento} · ${movimento.tipo} · ${this.formatarMoeda(movimento.valor)} · ${movimento.motivo} · ${movimento.usuario_nome_snapshot}`;
                    movements.appendChild(item);
                });
            }
            if (dataSessao) {
                const abertoEm = dataSessao.data_abertura
                    ? new Date(dataSessao.data_abertura.replace(' ', 'T')).toLocaleString('pt-BR')
                    : '';
                status.textContent = `Caixa #${dataSessao.caixa_sessao_id} aberto por ${dataSessao.aberto_por_nome_snapshot || 'operador'}${abertoEm ? ` desde ${abertoEm}` : ''}.`;
                resumo.textContent = `Fundo inicial: ${this.formatarMoeda(dataSessao.fundo_inicial)}. Valores esperados ficam disponíveis após iniciar a conferência.`;
                openButton.hidden = true;
                movementButton.hidden = false;
                closeButton.hidden = false;
                return;
            }

            const ultimaSessao = data.ultima_sessao;
            if (ultimaSessao && closeHistoryLines) {
                closeHistoryLines.replaceChildren();
                const labels = { dinheiro: 'Dinheiro', pix: 'PIX', credito: 'Crédito', debito: 'Débito', outros: 'Outros' };
                (ultimaSessao.conferencia || []).forEach((linha) => {
                    const row = document.createElement('p');
                    row.textContent = `${labels[linha.forma_pagamento]} — esperado: ${this.formatarMoeda(linha.valor_esperado)} | conferido: ${this.formatarMoeda(linha.valor_conferido)} | diferença: ${this.formatarMoeda(linha.diferenca)}`;
                    closeHistoryLines.appendChild(row);
                });
                if (closeHistoryNote) {
                    closeHistoryNote.textContent = ultimaSessao.observacao_fechamento
                        ? `Justificativa: ${ultimaSessao.observacao_fechamento}`
                        : 'Fechamento sem divergências registradas.';
                }
            }
            status.textContent = ultimaSessao
                ? `Caixa fechado por ${ultimaSessao.fechado_por_nome_snapshot || 'operador'} em ${new Date(ultimaSessao.data_fechamento.replace(' ', 'T')).toLocaleString('pt-BR')}.`
                : 'Nenhum caixa aberto neste estabelecimento.';
            resumo.textContent = ultimaSessao ? `Último caixa: #${ultimaSessao.id}.` : 'Abra o caixa informando o fundo de troco para receber pagamentos.';
            openButton.hidden = false;
            movementButton.hidden = true;
            closeButton.hidden = true;
        } catch (error) {
            this.caixaSessaoAberta = false;
            this.caixaStatusVerificado = false;
            status.textContent = error.message || 'Não foi possível consultar o caixa.';
            resumo.textContent = '';
            openButton.hidden = true;
            movementButton.hidden = true;
            closeButton.hidden = true;
            this.atualizarAvisoAbertura();
        }
    }

    abrirModalCaixa(id) {
        if (id !== 'modalAbrirCaixa' && !this.caixaSessaoAberta) {
            this.mostrarToast('Abra o caixa antes de registrar movimentações.', 'warning');
            return;
        }
        this.mostrarModalCaixa(id);
    }

    async abrirCaixa(event) {
        event.preventDefault();
        const fundo = document.getElementById('fundoInicialCaixa');
        const submitButton = event.currentTarget.querySelector('[type="submit"]');
        if (submitButton) submitButton.disabled = true;
        try {
            await this.requisitarCaixa({ action: 'open', fundo_inicial: fundo.value });
            this.fecharModalCaixa('modalAbrirCaixa');
            this.mostrarToast('Caixa aberto.', 'success');
            await this.carregarStatusCaixa();
        } catch (error) {
            this.mostrarToast(error.message || 'Não foi possível abrir o caixa.', 'error');
        } finally {
            if (submitButton) submitButton.disabled = false;
        }
    }

    async registrarMovimentoCaixa(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const tipo = document.getElementById('tipoMovimentoCaixa');
        const valor = document.getElementById('valorMovimentoCaixa');
        const motivo = document.getElementById('motivoMovimentoCaixa');
        const submitButton = event.currentTarget.querySelector('[type="submit"]');
        if (submitButton) submitButton.disabled = true;
        try {
            await this.requisitarCaixa({
                action: 'movement',
                tipo: tipo.value,
                valor: valor.value,
                motivo: motivo.value
            });
            form.reset();
            this.fecharModalCaixa('modalMovimentoCaixa');
            this.mostrarToast('Movimentação registrada.', 'success');
            await this.carregarStatusCaixa();
        } catch (error) {
            this.mostrarToast(error.message || 'Não foi possível registrar a movimentação.', 'error');
        } finally {
            if (submitButton) submitButton.disabled = false;
        }
    }

    async abrirModalFechamentoCaixa() {
        if (!this.caixaSessaoAberta) {
            this.mostrarToast('Não há caixa aberto para conferir.', 'warning');
            return;
        }
        const container = document.getElementById('fechamento-formas');
        const preview = document.getElementById('fechamento-caixa-preview');
        const message = document.getElementById('fechamento-caixa-diferenca');
        const note = document.getElementById('observacaoFechamentoCaixa');
        const confirmButton = document.getElementById('btn-confirmar-fechamento');
        const calculateButton = document.getElementById('btn-calcular-fechamento');
        if (!container || !preview || !message || !note || !confirmButton || !calculateButton) return;

        const labels = { dinheiro: 'Dinheiro contado', pix: 'PIX conferido', credito: 'Crédito conferido', debito: 'Débito conferido', outros: 'Outros meios' };
        container.replaceChildren();
        ['dinheiro', 'pix', 'credito', 'debito', 'outros'].forEach((forma) => {
            const row = document.createElement('div');
            row.className = 'cash-reconciliation-row';
            const label = document.createElement('label');
            label.htmlFor = `conferido-${forma}`;
            label.textContent = labels[forma];
            const input = document.createElement('input');
            input.className = 'cash-field-input';
            input.id = `conferido-${forma}`;
            input.dataset.formaPagamento = forma;
            input.type = 'number';
            input.min = '0';
            input.max = '99999999.99';
            input.step = '0.01';
            input.value = '';
            input.required = true;
            input.addEventListener('input', () => this.invalidarPreviewFechamento());
            row.append(label, input);
            container.appendChild(row);
        });
        preview.replaceChildren();
        preview.hidden = true;
        message.textContent = '';
        note.value = '';
        confirmButton.hidden = true;
        calculateButton.hidden = false;
        this.previewFechamentoCaixa = false;
        this.mostrarModalCaixa('modalFecharCaixa');
    }

    invalidarPreviewFechamento() {
        const preview = document.getElementById('fechamento-caixa-preview');
        const confirmButton = document.getElementById('btn-confirmar-fechamento');
        const calculateButton = document.getElementById('btn-calcular-fechamento');
        const message = document.getElementById('fechamento-caixa-diferenca');
        this.previewFechamentoCaixa = false;
        if (preview) preview.hidden = true;
        if (confirmButton) confirmButton.hidden = true;
        if (calculateButton) calculateButton.hidden = false;
        if (message) message.textContent = '';
    }

    coletarContagensCaixa() {
        const inputs = Array.from(document.querySelectorAll('#fechamento-formas [data-forma-pagamento]'));
        const conferidos = {};
        for (const input of inputs) {
            if (input.value === '' || !Number.isFinite(Number(input.value)) || Number(input.value) < 0) {
                throw new Error('Informe um valor válido em todas as formas de pagamento.');
            }
            conferidos[input.dataset.formaPagamento] = Number(input.value);
        }
        return conferidos;
    }

    async calcularFechamentoCaixa() {
        const message = document.getElementById('fechamento-caixa-diferenca');
        const preview = document.getElementById('fechamento-caixa-preview');
        const confirmButton = document.getElementById('btn-confirmar-fechamento');
        const calculateButton = document.getElementById('btn-calcular-fechamento');
        try {
            const data = await this.requisitarCaixa({
                action: 'preview',
                conferidos: this.coletarContagensCaixa()
            });
            const labels = { dinheiro: 'Dinheiro', pix: 'PIX', credito: 'Crédito', debito: 'Débito', outros: 'Outros' };
            preview.replaceChildren();
            data.conferencia.forEach((item) => {
                const row = document.createElement('p');
                row.textContent = `${labels[item.forma_pagamento]} — esperado: ${this.formatarMoeda(item.valor_esperado)} | conferido: ${this.formatarMoeda(item.valor_conferido)} | diferença: ${this.formatarMoeda(item.diferenca)}`;
                preview.appendChild(row);
            });
            preview.hidden = false;
            message.textContent = data.tem_diferenca
                ? 'Há diferença. Registre a justificativa antes de confirmar.'
                : 'Conferência sem divergências.';
            this.previewFechamentoCaixa = true;
            confirmButton.hidden = false;
            calculateButton.hidden = true;
        } catch (error) {
            this.mostrarToast(error.message || 'Não foi possível calcular a conferência.', 'error');
        }
    }

    async fecharCaixa(event) {
        event.preventDefault();
        if (!this.previewFechamentoCaixa) {
            this.mostrarToast('Calcule a diferença antes de confirmar o fechamento.', 'warning');
            return;
        }
        const submitButton = event.submitter || event.currentTarget.querySelector('[type="submit"]');
        if (submitButton) submitButton.disabled = true;
        try {
            const data = await this.requisitarCaixa({
                action: 'close',
                conferidos: this.coletarContagensCaixa(),
                observacao: document.getElementById('observacaoFechamentoCaixa').value
            });
            this.fecharModalCaixa('modalFecharCaixa');
            this.mostrarToast(data.message || 'Caixa fechado.', 'success');
            this.previewFechamentoCaixa = false;
            await this.carregarStatusCaixa();
        } catch (error) {
            this.mostrarToast(error.message || 'Não foi possível fechar o caixa.', 'error');
        } finally {
            if (submitButton) submitButton.disabled = false;
        }
    }

    async processarTurno(action, justification = '') {
        if (action === 'open' && this.turnoForaHorario && !justification) {
            const reason = document.getElementById('justificativaExcecaoTurno');
            if (reason) reason.value = '';
            this.mostrarModalCaixa('modalExcecaoTurno');
            if (reason) reason.focus();
            return;
        }
        const button = document.getElementById(action === 'open' ? 'btn-abrir-turno' : 'btn-fechar-turno');
        const exceptionButton = document.getElementById('confirmarExcecaoTurno');
        if (button) button.disabled = true;
        if (action === 'open' && exceptionButton) exceptionButton.disabled = true;
        try {
            const response = await fetch(this.apiUrl('turno_caixa.php'), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action,
                    justificativa: justification,
                    csrf_token: window.appConfig.cashierCsrfToken
                })
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Não foi possível processar o turno.');
            }
            if (action === 'open') {
                this.fecharModalCaixa('modalExcecaoTurno');
            }
            this.mostrarToast(data.message, 'success');
            await this.carregarStatusTurno();
            if (window.comandasAbertasUI) window.comandasAbertasUI.load();
        } catch (error) {
            this.mostrarToast(error.message || 'Não foi possível processar o turno.', 'error');
            await this.carregarStatusTurno();
        } finally {
            if (button) button.disabled = false;
            if (action === 'open' && exceptionButton) exceptionButton.disabled = false;
        }
    }

    async abrirTransferenciaTitular() {
        if (!this.comandaAtual || !Number.isInteger(Number(this.comandaAtual.id)) || Number(this.comandaAtual.id) < 1) return;
        const modal = document.getElementById('modalTransferirTitular');
        const select = document.getElementById('novoTitularComanda');
        if (!modal || !select) return;
        try {
            const response = await fetch(
                `${this.apiUrl('transferir_titular.php')}?comanda_id=${encodeURIComponent(this.comandaAtual.id)}`
            );
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Não foi possível carregar os titulares.');
            }
            select.replaceChildren();
            (data.usuarios || []).forEach((usuario) => {
                const option = document.createElement('option');
                option.value = String(usuario.id);
                option.textContent = `${usuario.nome} (${usuario.perfil})`;
                option.selected = Number(usuario.id) === Number(data.titular_id);
                select.appendChild(option);
            });
            const reason = document.getElementById('motivoTransferenciaTitular');
            if (reason) reason.value = '';
            modal.style.display = 'flex';
            modal.setAttribute('aria-hidden', 'false');
        } catch (error) {
            this.mostrarToast(error.message || 'Não foi possível carregar os titulares.', 'error');
        }
    }

    fecharTransferenciaTitular() {
        const modal = document.getElementById('modalTransferirTitular');
        if (modal) {
            modal.style.display = 'none';
            modal.setAttribute('aria-hidden', 'true');
        }
    }

    async confirmarTransferenciaTitular() {
        if (!this.comandaAtual || !Number.isInteger(Number(this.comandaAtual.id)) || Number(this.comandaAtual.id) < 1) return;
        const select = document.getElementById('novoTitularComanda');
        const button = document.getElementById('confirmarTransferenciaTitular');
        if (!select || !select.value) {
            this.mostrarToast('Selecione o novo titular da comanda.', 'warning');
            return;
        }
        if (button) button.disabled = true;
        try {
            const response = await fetch(this.apiUrl('transferir_titular.php'), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    comanda_id: this.comandaAtual.id,
                    titular_usuario_id: Number(select.value),
                    motivo: document.getElementById('motivoTransferenciaTitular')?.value || '',
                    csrf_token: window.appConfig.cashierCsrfToken
                })
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Não foi possível transferir o titular.');
            }
            this.comandaAtual.titular_usuario_id = data.titular_id;
            this.comandaAtual.titular_nome = data.titular_nome;
            this.atualizarUIComanda();
            this.mostrarToast(data.message, 'success');
            this.fecharTransferenciaTitular();
            if (window.comandasAbertasUI) window.comandasAbertasUI.load();
        } catch (error) {
            this.mostrarToast(error.message || 'Não foi possível transferir o titular.', 'error');
        } finally {
            if (button) button.disabled = false;
        }
    }
    
    renderizarProdutos(produtos) {
        const container = document.getElementById('lista-produtos');
        if (!container) return;
        
        container.innerHTML = '';
        
        if (produtos.length === 0) {
            container.innerHTML = '<div class="produto-vazio">Nenhum produto encontrado</div>';
            return;
        }
        
        produtos.forEach(produto => {
            const produtoEl = this.criarElementoProduto(produto);
            container.appendChild(produtoEl);
        });
    }
    
    criarElementoProduto(produto) {
        const div = document.createElement('div');
        div.className = 'produto-card';
        div.innerHTML = `
            <div class="produto-info">
                <h4 class="produto-nome">${this.escapeHtml(produto.nome)}</h4>
                <p class="produto-preco">R$ ${parseFloat(produto.preco).toFixed(2)}</p>
                <div class="produto-estoque ${produto.estoque_atual <= produto.estoque_minimo ? 'estoque-baixo' : ''}">
                    Estoque: ${produto.estoque_atual}
                    ${produto.estoque_atual <= produto.estoque_minimo ? 'Estoque baixo' : ''}
                </div>
            </div>
            <button class="btn-add-item" data-produto-id="${produto.id}">
                Adicionar
            </button>
        `;
        
        div.querySelector('.btn-add-item').addEventListener('click', () => {
            this.adicionarItem(produto.id, 1);
        });
        
        return div;
    }
    
    async novaComanda() {
        if (this.carregando) return;
        
        try {
            this.carregando = true;
            
            // Usar endpoint PHP do projeto (sem garçom)
            const response = await fetch(this.apiUrl('nova_comanda.php'), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' }
            });

            const data = await response.json();
            if (!response.ok || data.success === false) {
                throw new Error(data.message || 'Não foi possível carregar os itens da comanda.');
            }

            if (data.success) {
                // API pode retornar comanda (objeto) ou apenas comanda_id
                if (data.comanda) {
                    this.comandaAtual = data.comanda;
                } else if (data.comanda_id) {
                    this.comandaAtual = { id: Number(data.comanda_id) };
                } else {
                    throw new Error('A API não retornou o identificador da comanda criada.');
                }
                if (!Number.isInteger(Number(this.comandaAtual.id)) || Number(this.comandaAtual.id) < 1) {
                    throw new Error('A API retornou um identificador inválido para a comanda.');
                }

                this.itensComanda = [];
                this.itensLivresComanda = [];
                this.totalComanda = 0;
                this.taxaGorjeta = 0;
                this.totalAPagar = 0;
                this.atualizarUIComanda();
                this.mostrarToast('Nova comanda criada (sem garçom)', 'success');
                if (window.comandasAbertasUI) window.comandasAbertasUI.load();
            } else {
                throw new Error(data.message || 'Erro ao criar comanda');
            }
        } catch (error) {
            console.error('Erro ao criar comanda:', error);
            this.mostrarToast('Erro ao criar comanda', 'error');
        } finally {
            this.carregando = false;
        }
    }
    
    async criarComandaComGarcom(garcomCodigo) {
        if (this.carregando) return;
        
        try {
            this.carregando = true;
            
            // Usar endpoint específico para criar comanda com garçom
            const response = await fetch(window.appConfig.createOrderUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ garcom: garcomCodigo })
            });

            const data = await response.json();

            if (response.ok && data.success && Number(data.comanda_id) > 0) {
                this.comandaAtual = { id: Number(data.comanda_id) };
                this.itensComanda = [];
                this.itensLivresComanda = [];
                this.totalComanda = 0;
                this.taxaGorjeta = 0;
                this.totalAPagar = 0;
                this.atualizarUIComanda();
                this.mostrarToast(data.message || 'Comanda criada com garçom', 'success');
                if (window.comandasAbertasUI) window.comandasAbertasUI.load();
                return true;
            } else {
                throw new Error(data.message || 'Erro ao criar comanda com garçom');
            }
        } catch (error) {
            console.error('Erro ao criar comanda com garçom:', error);
            this.mostrarToast('Erro ao criar comanda: ' + error.message, 'error');
            return false;
        } finally {
            this.carregando = false;
        }
    }
    
    async adicionarItem(produtoId, quantidade = 1) {
        if (!this.comandaAtual) {
            this.mostrarToast('Selecione uma comanda aberta ou crie uma nova antes de adicionar produtos.', 'warning');
            return;
        }
        if (this.comandaAtual.origem === 'delivery_online') {
            this.mostrarToast('Os itens de um pedido online confirmado não podem ser alterados no caixa.', 'warning');
            return;
        }
        
        if (this.carregando) return;
        
        try {
            this.carregando = true;
            
            // Usar endpoint PHP instalado no projeto
            const response = await fetch(this.apiUrl('adicionar_item.php'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    comanda_id: this.comandaAtual.id,
                    produto_id: produtoId,
                    quantidade: quantidade
                })
            });
            
            const data = await response.json();
            
            if (response.ok && data.success) {
                await this.carregarItensComanda();
                if (window.comandasAbertasUI) window.comandasAbertasUI.load();
                this.mostrarToast('Item adicionado à comanda', 'success');
            } else {
                this.mostrarToast(data.message || 'Erro ao adicionar item', 'error');
            }
        } catch (error) {
            console.error('Erro ao adicionar item:', error);
            this.mostrarToast('Erro ao adicionar item', 'error');
        } finally {
            this.carregando = false;
        }
    }
    
    async carregarItensComanda() {
        if (!this.comandaAtual) return;
        
        try {
            // Usar endpoint PHP do projeto
            const response = await fetch(`${this.apiUrl('itens_comanda.php')}?comanda_id=${encodeURIComponent(this.comandaAtual.id)}`);
            const data = await response.json();
            if (!response.ok || data.success === false) {
                throw new Error(data.message || 'Não foi possível carregar os itens da comanda.');
            }

            // DEBUG: log para diagnóstico
            console.log('Resposta itens_comanda.php:', data);

            // aceitar formatos diferentes retornados pela API
            if (data.success && data.itens) {
                this.itensComanda = data.itens;
            } else if (data.itens && Array.isArray(data.itens)) {
                this.itensComanda = data.itens;
            } else if (Array.isArray(data)) {
                this.itensComanda = data;
            } else if (data.itens_comanda) {
                this.itensComanda = data.itens_comanda;
            } else {
                // Se nada der match, tentar assumir que é um array vazio ou erro
                this.itensComanda = [];
                console.warn('Formato inesperado na resposta de itens:', data);
            }
            this.itensLivresComanda = Array.isArray(data.itens_livres) ? data.itens_livres : [];
            if (this.comandaAtual) this.comandaAtual.origem = data.comanda_origem || 'caixa';
            this.totalComanda = Number(data.valor_total);
            this.taxaGorjeta = Number(data.taxa_gorjeta);
            this.totalAPagar = Number(data.total_a_pagar);

            console.log('Itens carregados:', this.itensComanda);

            this.atualizarListaItens();
            this.atualizarTotal();
            this.atualizarBotaoFinalizar();
        } catch (error) {
            console.error('Erro ao carregar itens:', error);
            this.itensComanda = [];
            this.itensLivresComanda = [];
            this.atualizarListaItens();
            throw error;
        }
    }

    async abrirComandaSelecionada(comanda) {
        const comandaAnterior = this.comandaAtual;
        const itensAnteriores = this.itensComanda;
        const itensLivresAnteriores = this.itensLivresComanda;
        const totalAnterior = this.totalComanda;
        const gorjetaAnterior = this.taxaGorjeta;
        const totalAPagarAnterior = this.totalAPagar;
        this.comandaAtual = {
            id: Number(comanda.id),
            cliente_nome: comanda.cliente_nome || '',
            mesa_numero: comanda.mesa_numero || '',
            origem: comanda.origem || 'caixa',
            titular_usuario_id: comanda.titular_usuario_id || null,
            titular_nome: comanda.titular_nome || ''
        };
        this.itensComanda = [];
        this.itensLivresComanda = [];
        this.totalComanda = 0;
        this.taxaGorjeta = 0;
        this.totalAPagar = 0;
        try {
            await this.carregarItensComanda();
            this.atualizarUIComanda();
        } catch (error) {
            this.comandaAtual = comandaAnterior;
            this.itensComanda = itensAnteriores;
            this.itensLivresComanda = itensLivresAnteriores;
            this.totalComanda = totalAnterior;
            this.taxaGorjeta = gorjetaAnterior;
            this.totalAPagar = totalAPagarAnterior;
            this.atualizarUIComanda();
            throw error;
        }
    }
    
    atualizarListaItens() {
        // Usar container horizontal (novo layout) ou fallback para lista-itens (se existir)
        const containerHorizontal = document.getElementById('itens-comanda-horizontal') || document.getElementById('itens-comanda');
        const containerLista = document.getElementById('lista-itens');
        
        // Decidir qual container usar
        const container = containerHorizontal || containerLista;
        const totalElement = document.getElementById('total-comanda');
        
        if (!container) {
            console.warn('Nenhum container de itens encontrado (itens-comanda-horizontal, itens-comanda, ou lista-itens)');
            return;
        }
        
        console.log('Atualizando lista itens. Container:', container.id, 'Itens:', this.itensComanda.length);
        
        if (this.itensComanda.length === 0) {
            container.innerHTML = '<div class="empty-comanda">Nenhum item adicionado</div>';
            if (totalElement) totalElement.textContent = 'R$ 0,00';
            return;
        }
        
        container.innerHTML = '';
        this.itensComanda.forEach((item, index) => {
            try {
                let itemEl;
                // Renderizar em formato horizontal se for container horizontal
                if (container === containerHorizontal) {
                    itemEl = this.criarElementoItemHorizontal(item);
                } else {
                    itemEl = this.criarElementoItem(item);
                }
                if (itemEl) {
                    container.appendChild(itemEl);
                }
            } catch (e) {
                console.error('Erro ao renderizar item:', index, item, e);
            }
        });
        (this.itensLivresComanda || []).forEach((item) => {
            const itemEl = document.createElement('div');
            itemEl.className = container === containerHorizontal
                ? 'item-comanda-horizontal item-livre-comanda'
                : 'item-comanda item-livre-comanda';
            const description = document.createElement('span');
            description.className = 'item-nome';
            description.textContent = item.descricao || 'Item adicional';
            const quantity = document.createElement('span');
            quantity.className = 'item-quantidade';
            quantity.textContent = `${item.quantidade}x`;
            const subtotal = document.createElement('span');
            subtotal.className = container === containerHorizontal ? 'item-preco' : 'item-subtotal';
            subtotal.textContent = `R$ ${Number(item.subtotal || 0).toFixed(2)}`;
            itemEl.append(description, quantity, subtotal);
            container.appendChild(itemEl);
        });
        
        console.log('Lista de itens atualizada com sucesso');
    }
    
    criarElementoItem(item) {
        const div = document.createElement('div');
        div.className = 'item-comanda';
        // Aceitar tanto 'nome_produto' quanto 'nome'
        const nomeProduto = item.nome_produto || item.nome || 'Produto';
        const isDelivery = this.comandaAtual?.origem === 'delivery_online';
        div.innerHTML = `
            <div class="item-info">
                <span class="item-nome">${this.escapeHtml(nomeProduto)}</span>
                <span class="item-quantidade">${item.quantidade}x</span>
                <span class="item-subtotal">R$ ${parseFloat(item.subtotal).toFixed(2)}</span>
            </div>
            ${isDelivery ? '' : `<button class="btn-remover-item" data-item-id="${item.id}" type="button" aria-label="Remover ${this.escapeHtml(nomeProduto)}">
                <i class="bi bi-trash" aria-hidden="true"></i>
                Remover
            </button>`}
        `;
        if (item.observacoes_delivery) {
            const note = document.createElement('span');
            note.className = 'item-delivery-note';
            note.textContent = item.observacoes_delivery;
            div.querySelector('.item-info').appendChild(note);
        }
        
        if (!isDelivery) {
            div.querySelector('.btn-remover-item').addEventListener('click', () => {
                this.removerItem(item.id);
            });
        }
        
        return div;
    }

    criarElementoItemHorizontal(item) {
        const div = document.createElement('div');
        div.className = 'item-comanda-horizontal';
        // Aceitar tanto 'nome_produto' quanto 'nome'
        const nomeProduto = item.nome_produto || item.nome || 'Produto';
        const preco = item.subtotal ? parseFloat(item.subtotal).toFixed(2) : '0.00';
        const isDelivery = this.comandaAtual?.origem === 'delivery_online';
        
        div.innerHTML = `
            <span class="item-nome">${this.escapeHtml(nomeProduto)}</span>
            <span class="item-quantidade" ${isDelivery ? '' : `data-item-id="${item.id}" title="Clique para alterar quantidade"`}>${item.quantidade}</span>
            <span class="item-preco">R$ ${preco}</span>
            ${isDelivery ? '' : `<button class="btn-remover" data-item-id="${item.id}" type="button" aria-label="Remover ${this.escapeHtml(nomeProduto)}">
                <i class="bi bi-trash" aria-hidden="true"></i> Remover
            </button>`}
        `;
        if (item.observacoes_delivery) {
            const note = document.createElement('span');
            note.className = 'item-delivery-note';
            note.textContent = item.observacoes_delivery;
            div.appendChild(note);
        }
        
        const btnRemover = div.querySelector('.btn-remover');
        if (btnRemover) {
            btnRemover.addEventListener('click', (e) => {
                e.stopPropagation();
                console.log('Botão remover clicado. Item ID:', item.id);
                this.removerItem(item.id);
            });
        }
        
        const quantidadeSpan = isDelivery ? null : div.querySelector('.item-quantidade');
        if (quantidadeSpan) {
            quantidadeSpan.addEventListener('click', (e) => {
                e.stopPropagation();
                this.alterarQuantidadeItem(item.id, item.quantidade, nomeProduto);
            });
        }
        
        return div;
    }
    
    async alterarQuantidadeItem(itemId, quantidadeAtual, nomeProduto) {
        const novaQuantidade = prompt(`Quantidade de "${nomeProduto}":`, quantidadeAtual);
        if (novaQuantidade === null) return; // Cancelou
        
        const qtd = parseInt(novaQuantidade);
        if (isNaN(qtd) || qtd <= 0) {
            this.mostrarToast('Informe uma quantidade válida.', 'warning');
            return;
        }
        
        if (qtd === parseInt(quantidadeAtual)) return; // Sem alteração
        
        if (this.carregando) {
            this.mostrarToast('Operação em andamento...', 'info');
            return;
        }
        
        try {
            this.carregando = true;
            
            const response = await fetch(this.apiUrl('adicionar_item.php'), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    comanda_id: this.comandaAtual.id,
                    item_id: itemId,
                    nova_quantidade: qtd
                })
            });
            
            const data = await response.json();
            
            if (data.success) {
                await this.carregarItensComanda();
                if (window.comandasAbertasUI) window.comandasAbertasUI.load();
                this.mostrarToast('Quantidade alterada', 'success');
            } else {
                this.mostrarToast(data.message || 'Erro ao alterar quantidade', 'error');
            }
        } catch (error) {
            console.error('Erro ao alterar quantidade:', error);
            this.mostrarToast('Erro ao alterar quantidade', 'error');
        } finally {
            this.carregando = false;
        }
    }
    
    async removerItem(itemId) {
        console.log('removerItem chamado. itemId:', itemId, 'comandaAtual:', this.comandaAtual, 'carregando:', this.carregando);
        
        if (!this.comandaAtual) {
            this.mostrarToast('Nenhuma comanda ativa', 'warning');
            return;
        }
        
        if (this.carregando) {
            this.mostrarToast('Operação em andamento...', 'info');
            return;
        }
        
        try {
            this.carregando = true;
            
            console.log('Enviando requisição para remover item:', itemId, 'de comanda:', this.comandaAtual.id);
            
            // Usar endpoint PHP do projeto (API espera comanda_id E item_id)
            const response = await fetch(this.apiUrl('remover_item.php'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    comanda_id: this.comandaAtual.id,
                    item_id: itemId
                })
            });
            
            const data = await response.json();
            
            console.log('Resposta remover_item:', data);
            
            if (data.success) {
                await this.carregarItensComanda();
                if (window.comandasAbertasUI) window.comandasAbertasUI.load();
                this.mostrarToast('Item removido com sucesso', 'success');
            } else {
                this.mostrarToast(data.message || 'Erro ao remover item', 'error');
            }
        } catch (error) {
            console.error('Erro ao remover item:', error);
            this.mostrarToast('Erro ao remover item: ' + error.message, 'error');
        } finally {
            this.carregando = false;
        }
    }
    
    async finalizarComanda() {
        console.log('finalizarComanda chamado. Estado:', {
            comandaAtual: this.comandaAtual,
            itensCount: this.itensComanda.length,
            carregando: this.carregando
        });

        if (!this.comandaAtual || this.itensComanda.length === 0) {
            this.mostrarToast('Comanda vazia ou não existe comanda aberta', 'warning');
            return;
        }

        if (this.carregando) {
            this.mostrarToast('Operação em andamento, aguarde...', 'info');
            return;
        }
        if (!this.caixaSessaoAberta) {
            this.mostrarToast('Abra o caixa antes de receber pagamentos e finalizar comandas.', 'warning');
            return;
        }

        this.carregando = true;
        try {
            const estoqueOk = await this.validarEstoqueFinalizacao();
            if (!estoqueOk) {
                this.mostrarToast('Estoque insuficiente para finalizar venda', 'error');
                return;
            }

            this.abrirModalPagamento();
        } catch (error) {
            console.error('Erro ao preparar finalização da comanda:', error);
            this.mostrarToast('Não foi possível preparar o pagamento: ' + error.message, 'error');
        } finally {
            this.carregando = false;
        }
    }

    async prepararTicketsProducao() {
        if (!this.comandaAtual) {
            this.mostrarToast('Selecione uma comanda antes de preparar os tickets.', 'warning');
            return;
        }
        const panel = document.getElementById('tickets-producao-caixa');
        if (!panel) {
            this.mostrarToast('A área de tickets de produção não está disponível.', 'error');
            return;
        }
        const button = document.getElementById('btn-preparar-producao');
        const orderId = Number(this.comandaAtual.id);
        if (button) button.disabled = true;
        try {
            const response = await fetch(
                this.apiUrl(`tickets_producao.php?comanda_id=${encodeURIComponent(orderId)}`)
            );
            const data = await response.json();
            if (!response.ok || data.success === false) {
                throw new Error(data.message || 'Não foi possível carregar os tickets.');
            }
            if (!this.comandaAtual || Number(this.comandaAtual.id) !== orderId) return;
            this.productionOrderId = Number(data.comanda.id);
            panel.replaceChildren();
            const destinos = data.destinos.filter((destino) => destino.itens.length > 0);
            if (!destinos.length) {
                const empty = document.createElement('span');
                empty.className = 'text-muted small';
                empty.textContent = 'Não há itens pendentes de impressão. Confira a distribuição das categorias em Administração > Impressoras.';
                panel.appendChild(empty);
            }
            destinos.forEach((destino) => {
                const printButton = document.createElement('button');
                printButton.type = 'button';
                printButton.className = 'btn btn-outline-secondary';
                printButton.textContent = `Imprimir ${destino.nome} (${destino.itens.length})`;
                printButton.addEventListener('click', () => {
                    try {
                        window.producaoImpressao.imprimirDestino(
                            this.apiUrl('tickets_producao.php'),
                            window.appConfig.cashierCsrfToken,
                            data.comanda,
                            destino,
                            destino.itens,
                            (error) => {
                                if (error) {
                                    this.mostrarToast(error.message, 'error');
                                    return;
                                }
                                this.mostrarToast(`Ticket de ${destino.nome} marcado como impresso.`, 'success');
                                this.prepararTicketsProducao();
                            }
                        );
                    } catch (error) {
                        this.mostrarToast(error.message, 'error');
                    }
                });
                panel.appendChild(printButton);
            });
            panel.hidden = false;
        } catch (error) {
            this.mostrarToast(error.message, 'error');
        } finally {
            if (button) button.disabled = !this.comandaAtual || this.itensComanda.length === 0;
        }
    }

    abrirModalPagamento() {
        const container = document.getElementById('pagamento-comanda-linhas');
        const totalElement = document.getElementById('totalPagamentoComanda');
        const message = document.getElementById('pagamento-comanda-soma');
        if (!container || !totalElement || !message) {
            this.mostrarToast('A tela de pagamento não está disponível. Atualize a página.', 'error');
            return;
        }
        container.replaceChildren();
        totalElement.textContent = `Total da comanda: ${this.formatarMoeda(this.totalAPagar)}`;
        message.textContent = '';
        this.adicionarLinhaPagamento(Number(this.totalAPagar).toFixed(2));
        this.atualizarResumoPagamento();
        this.mostrarModalCaixa('modalPagamentoComanda');
    }

    adicionarLinhaPagamento(valorInicial = '0.00') {
        const container = document.getElementById('pagamento-comanda-linhas');
        if (!container) return;
        if (container.querySelectorAll('.cash-payment-row').length >= 5) {
            this.mostrarToast('Uma comanda pode ter até cinco formas de pagamento.', 'warning');
            return;
        }
        const row = document.createElement('div');
        row.className = 'cash-payment-row';
        const select = document.createElement('select');
        select.className = 'cash-field-input';
        select.dataset.paymentMethod = 'true';
        const methods = [
            ['dinheiro', 'Dinheiro'],
            ['pix', 'PIX'],
            ['credito', 'Cartão de crédito'],
            ['debito', 'Cartão de débito'],
            ['outros', 'Outros']
        ];
        methods.forEach(([value, label]) => {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = label;
            select.appendChild(option);
        });
        const amount = document.createElement('input');
        amount.className = 'cash-field-input';
        amount.type = 'number';
        amount.min = '0.01';
        amount.max = '99999999.99';
        amount.step = '0.01';
        amount.value = valorInicial;
        amount.required = true;
        amount.dataset.paymentValue = 'true';
        amount.addEventListener('input', () => this.atualizarResumoPagamento());
        const remove = document.createElement('button');
        remove.className = 'cash-button cash-button--secondary';
        remove.type = 'button';
        remove.textContent = 'Remover';
        remove.setAttribute('aria-label', 'Remover forma de pagamento');
        remove.addEventListener('click', () => {
            row.remove();
            this.atualizarResumoPagamento();
        });
        row.append(select, amount, remove);
        container.appendChild(row);
    }

    atualizarResumoPagamento() {
        const message = document.getElementById('pagamento-comanda-soma');
        const form = document.getElementById('pagamento-comanda-linhas');
        if (!message || !form) return;
        const inputs = Array.from(form.querySelectorAll('[data-payment-value]'));
        const somaCentavos = inputs.reduce((total, input) => {
            const valor = Number(input.value);
            return total + (Number.isFinite(valor) ? Math.round(valor * 100) : 0);
        }, 0);
        const totalCentavos = Math.round(Number(this.totalAPagar) * 100);
        message.textContent = `Soma informada: ${this.formatarMoeda(somaCentavos / 100)} de ${this.formatarMoeda(totalCentavos / 100)}.`;
        message.classList.toggle('is-valid', somaCentavos === totalCentavos);
        message.classList.toggle('is-invalid', somaCentavos !== totalCentavos);
    }

    async confirmarPagamentoComanda(event) {
        event.preventDefault();
        const rows = Array.from(document.querySelectorAll('#pagamento-comanda-linhas .cash-payment-row'));
        const pagamentos = [];
        for (const row of rows) {
            const forma = row.querySelector('[data-payment-method]').value;
            const valorInput = row.querySelector('[data-payment-value]');
            const valor = Number(valorInput.value);
            if (!Number.isFinite(valor) || valor <= 0) {
                this.mostrarToast('Informe um valor maior que zero em cada forma ou remova a linha.', 'warning');
                return;
            }
            pagamentos.push({ forma_pagamento: forma, valor: valorInput.value });
        }
        const somaCentavos = pagamentos.reduce((soma, pagamento) => soma + Math.round(Number(pagamento.valor) * 100), 0);
        if (somaCentavos !== Math.round(Number(this.totalAPagar) * 100)) {
            this.mostrarToast('A soma dos pagamentos deve ser igual ao total da comanda.', 'warning');
            return;
        }
        const submitButton = event.submitter || event.currentTarget.querySelector('[type="submit"]');
        if (submitButton) submitButton.disabled = true;
        try {
            await this.enviarFinalizacao(pagamentos);
        } finally {
            if (submitButton) submitButton.disabled = false;
        }
    }

    async enviarFinalizacao(pagamentos) {
        if (this.carregando || !this.comandaAtual) return;
        this.carregando = true;
        try {
            const response = await fetch(this.apiUrl('finalizar_comanda.php'), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    comanda_id: this.comandaAtual.id,
                    pagamentos,
                    csrf_token: window.appConfig.cashierCsrfToken
                })
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Não foi possível finalizar a comanda.');
            }

            const totalAPagar = Number(data.total_a_pagar ?? data.valor_total);
            this.mostrarToast(`Comanda finalizada com sucesso! Total: ${this.formatarMoeda(totalAPagar)}`, 'success');
            this.fecharModalCaixa('modalPagamentoComanda');

            const receiptModal = document.getElementById('modalComprovante');
            const totalElement = document.getElementById('totalVenda');
            if (receiptModal) {
                if (totalElement) {
                    totalElement.innerHTML = `Total: <strong>${this.formatarMoeda(totalAPagar)}</strong>`;
                }
                receiptModal.dataset.comprovanteId = data.comprovante_id;
                receiptModal.style.display = 'flex';
                receiptModal.setAttribute('aria-hidden', 'false');
            }

            this.limparComanda();
            await this.carregarStatusCaixa();
            if (window.comandasAbertasUI) window.comandasAbertasUI.load();
        } catch (error) {
            console.error('Erro ao finalizar comanda:', error);
            this.mostrarToast(error.message || 'Erro ao finalizar comanda.', 'error');
        } finally {
            this.carregando = false;
        }
    }
    
    async validarEstoqueFinalizacao() {
        if (!this.comandaAtual) {
            console.warn('validarEstoqueFinalizacao: comanda não existe');
            return false;
        }
        
        try {
            console.log('Validando estoque para comanda:', this.comandaAtual.id);
            
            // Usar endpoint PHP do projeto
            const response = await fetch(this.apiUrl('verificar_estoque.php'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    comanda_id: this.comandaAtual.id
                })
            });
            
            const data = await response.json();
            console.log('Resposta verificar_estoque:', data);
            
            // aceitar diferentes formatos
            if (typeof data.estoque_suficiente !== 'undefined') {
                const resultado = data.estoque_suficiente;
                console.log('Estoque suficiente:', resultado);
                return resultado;
            }
            if (typeof data.success !== 'undefined' && data.success === false) {
                console.log('API retornou erro');
                return false;
            }
            console.log('Estoque válido (sem bloqueios explícitos)');
            return true;
        } catch (error) {
            console.error('Erro ao validar estoque:', error);
            return false;
        }
    }

    cancelarComanda() {
        if (!this.comandaAtual) {
            this.mostrarToast('Nenhuma comanda ativa', 'warning');
            return;
        }
        
        if (confirm('Cancelar comanda atual? Os itens serão perdidos.')) {
            this.limparComanda();
            this.mostrarToast('Comanda cancelada', 'info');
        }
    }
    
    limparComanda() {
        this.comandaAtual = null;
        this.itensComanda = [];
        this.itensLivresComanda = [];
        this.totalComanda = 0;
        this.taxaGorjeta = 0;
        this.totalAPagar = 0;
        this.atualizarUIComanda();
    }
    
    atualizarUIComanda() {
        const numeroElement = document.getElementById('comanda-numero') || document.getElementById('numero-comanda');
        const totalElement = document.getElementById('total-comanda');
        const toolbar = document.querySelector('.comanda-horizontal');
        const newOrderButton = document.getElementById('btn-nova-comanda-topo');
        const transferButton = document.getElementById('btn-transferir-titular');
        
        if (!numeroElement) {
            console.warn('Elemento numero-comanda não encontrado');
            return;
        }
        
        console.log('Atualizando UI comanda. Estado:', this.comandaAtual);
        
        if (this.comandaAtual) {
            numeroElement.textContent = '#' + this.comandaAtual.id;
            const comandaPersistida = Number.isInteger(Number(this.comandaAtual.id)) && Number(this.comandaAtual.id) > 0;
            if (transferButton) transferButton.hidden = !comandaPersistida;
            if (toolbar) toolbar.classList.add('has-order');
            if (newOrderButton) newOrderButton.hidden = true;
            const contexto = document.getElementById('contexto-comanda');
            if (contexto) {
                const detalhes = [
                    this.comandaAtual.cliente_nome,
                    this.comandaAtual.mesa_numero ? 'Mesa ' + this.comandaAtual.mesa_numero : '',
                    this.comandaAtual.titular_nome ? 'Titular: ' + this.comandaAtual.titular_nome : ''
                ]
                    .filter(Boolean);
                contexto.textContent = detalhes.join(' · ');
            }
        } else {
            numeroElement.textContent = '--';
            if (transferButton) transferButton.hidden = true;
            if (toolbar) toolbar.classList.remove('has-order');
            if (newOrderButton) newOrderButton.hidden = false;
            const contexto = document.getElementById('contexto-comanda');
            if (contexto) contexto.textContent = '';
            if (totalElement) totalElement.textContent = 'R$ 0,00';
        }
        
        this.atualizarListaItens();
        this.atualizarTotal();
        this.atualizarBotaoFinalizar();
    }
    
    atualizarTotal() {
        const totalElement = document.getElementById('total-comanda');
        if (!totalElement) return;
        
        const totalAPagar = this.totalAPagar;
        const valorFormatado = totalAPagar.toFixed(2).replace('.', ',');
        if (this.taxaGorjeta > 0) {
            const subtotalFormatado = this.totalComanda.toFixed(2).replace('.', ',');
            const gorjetaFormatada = this.taxaGorjeta.toFixed(2).replace('.', ',');
            totalElement.innerHTML = `Total: R$ ${valorFormatado}<small class="cash-total-breakdown">Subtotal R$ ${subtotalFormatado} + taxa de serviço R$ ${gorjetaFormatada}</small>`;
        } else {
            totalElement.textContent = 'R$ ' + valorFormatado;
        }
    }
    
    atualizarBotaoFinalizar() {
        const btnFinalizar = document.getElementById('btn-finalizar');
        const btnProducao = document.getElementById('btn-preparar-producao');
        const ticketsPanel = document.getElementById('tickets-producao-caixa');
        const hasItems = Boolean(this.comandaAtual && this.itensComanda.length > 0);
        if (btnFinalizar) {
            btnFinalizar.disabled = !hasItems;
        }
        if (btnProducao) {
            btnProducao.disabled = !hasItems;
        }
        if (ticketsPanel && (!this.comandaAtual
            || (this.productionOrderId !== null
                && this.productionOrderId !== Number(this.comandaAtual.id)))) {
            ticketsPanel.replaceChildren();
            ticketsPanel.hidden = true;
            this.productionOrderId = null;
        }
    }
    
    filtrarProdutos(termo) {
        const buscaInput = document.getElementById('search-produto');
        const filtroCategoria = document.getElementById('filtro-categoria');
        const texto = String(typeof termo === 'string' ? termo : (buscaInput ? buscaInput.value : ''))
            .trim()
            .toLowerCase();
        const categoria = filtroCategoria ? filtroCategoria.value : '';
        let quantidadeVisivel = 0;

        document.querySelectorAll('.categoria-produtos').forEach((grupo) => {
            const categoriaId = grupo.dataset.categoria || '';
            const categoriaVisivel = !categoria || categoria === categoriaId;
            let produtosVisiveis = 0;

            grupo.querySelectorAll('.produto-card[data-produto-id]').forEach((card) => {
                const nome = (card.dataset.produtoNome || '').toLowerCase();
                const visivel = categoriaVisivel && nome.includes(texto);
                card.style.display = visivel ? '' : 'none';
                if (visivel) produtosVisiveis++;
            });

            grupo.style.display = produtosVisiveis === 0 ? 'none' : '';
            quantidadeVisivel += produtosVisiveis;
        });

        const contador = document.getElementById('contador-produtos');
        if (contador) {
            contador.textContent = `${quantidadeVisivel} produto(s)`;
        }
    }
    
    filtrarPorCategoria(categoria) {
        // Ativar botão da categoria
        document.querySelectorAll('.categoria-btn').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.categoria === categoria);
        });
        
        if (categoria === 'todas') {
            this.renderizarProdutos(this.produtos);
        } else {
            const produtosFiltrados = this.produtos.filter(produto =>
                produto.categoria_nome === categoria
            );
            this.renderizarProdutos(produtosFiltrados);
        }
    }
    
    mostrarLoadingProdutos(mostrar) {
        const loading = document.getElementById('loading-produtos');
        const lista = document.getElementById('lista-produtos');
        
        if (!loading || !lista) return;
        
        if (mostrar) {
            loading.style.display = 'block';
            lista.style.display = 'none';
        } else {
            loading.style.display = 'none';
            lista.style.display = 'grid';
        }
    }
    
    mostrarToast(mensagem, tipo = 'info') {
        // Criar container se não existir
        let toastContainer = document.getElementById('toast-container');
        if (!toastContainer) {
            toastContainer = document.createElement('div');
            toastContainer.id = 'toast-container';
            toastContainer.style.cssText = `
                position: fixed;
                top: 20px;
                left: 50%;
                transform: translateX(-50%);
                z-index: 3000;
                display: flex;
                flex-direction: column;
                gap: 10px;
                align-items: center;
            `;
            document.body.appendChild(toastContainer);
        }
        
        const toast = document.createElement('div');
        toast.className = `toast toast-${tipo}`;
        toast.setAttribute('role', tipo === 'error' ? 'alert' : 'status');
        toast.setAttribute('aria-live', tipo === 'error' ? 'assertive' : 'polite');
        const toastIcons = {
            success: 'bi-check-circle',
            error: 'bi-exclamation-triangle',
            warning: 'bi-exclamation-circle',
            info: 'bi-info-circle'
        };
        const icon = document.createElement('i');
        icon.className = `bi ${toastIcons[tipo] || toastIcons.info}`;
        icon.setAttribute('aria-hidden', 'true');
        toast.append(icon, document.createTextNode(mensagem));
        
        // Estilos do toast
        const cores = {
            success: '#047857',
            error: '#b91c1c',
            warning: '#b45309',
            info: '#0369a1'
        };
        
        toast.style.cssText = `
            background: ${cores[tipo] || cores.info};
            color: white;
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 13px 16px;
            border-radius: 10px;
            box-shadow: 0 4px 8px rgba(0,0,0,0.2);
            font-size: 0.9rem;
            max-width: min(420px, calc(100vw - 32px));
            line-height: 1.45;
            animation: slideIn 0.3s ease;
        `;
        icon.style.cssText = 'flex: 0 0 auto; margin-top: 2px;';
        
        toastContainer.appendChild(toast);
        
        setTimeout(() => {
            toast.style.animation = 'slideOut 0.3s ease';
            setTimeout(() => {
                if (toast.parentNode) {
                    toast.remove();
                }
            }, 300);
        }, 3000);
        
        // Adicionar animações CSS se não existirem
        if (!document.getElementById('toast-animations')) {
            const style = document.createElement('style');
            style.id = 'toast-animations';
            style.textContent = `
                @keyframes slideIn {
                    from { transform: translateX(100%); opacity: 0; }
                    to { transform: translateX(0); opacity: 1; }
                }
                @keyframes slideOut {
                    from { transform: translateX(0); opacity: 1; }
                    to { transform: translateX(100%); opacity: 0; }
                }
            `;
            document.head.appendChild(style);
        }
    }
    

    mostrarModalComprovante(comprovanteId, valorTotal) {
        console.log('mostrarModalComprovante chamado:', comprovanteId, valorTotal);
        
        const modal = document.getElementById('modalComprovante');
        console.log('Modal encontrado:', modal);
        
        const totalElement = document.getElementById('totalVenda');
        console.log('Total element encontrado:', totalElement);
        
        if (!modal) {
            console.error('Modal de comprovante não encontrado no DOM');
            return;
        }
        
        // Atualizar valor total
        if (totalElement) {
            totalElement.innerHTML = `Total: <strong>R$ ${valorTotal.toFixed(2).replace('.', ',')}</strong>`;
        }
        
        console.log('Mostrando modal...');
        // Mostrar modal
        modal.style.display = 'flex';
        modal.setAttribute('aria-hidden', 'false');
        
        // Armazenar comprovante_id para uso nos botões
        modal.dataset.comprovanteId = comprovanteId;
        
        console.log('Modal deve estar visível agora');
    }
    
    fecharModalComprovante() {
        const modal = document.getElementById('modalComprovante');
        if (modal) {
            modal.style.display = 'none';
            modal.setAttribute('aria-hidden', 'true');
        }
    }
    
    // No caixa.js, atualize o método imprimirComprovante:

async imprimirComprovante(comprovanteId) {
    try {
        console.log('Solicitando comprovante:', comprovanteId);
        
        const response = await fetch(this.apiUrl('imprimir_simples.php'), {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({comprovante_id: comprovanteId})
        });
        
        const data = await response.json();
        
        if (data.success) {
            // DELEGAR COMPLETAMENTE PARA O SERVIÇO DE IMPRESSÃO
            if (window.impressaoService) {
                const resultado = await window.impressaoService.imprimirComprovante(data.conteudo);
                
                if (resultado.success) {
                    if (resultado.usadoUSB) {
                        this.mostrarToast('Comprovante impresso.', 'success');
                    } else if (resultado.fallback) {
                        this.mostrarToast('Comprovante aberto para impressão.', 'success');
                    } else if (resultado.download) {
                        this.mostrarToast('Comprovante baixado. Imprima manualmente.', 'info');
                    }
                } else {
                    this.mostrarToast(resultado.message, 'error');
                }
            } else {
                // Fallback direto se o serviço não carregou
                this.mostrarComprovanteParaImpressao(data.conteudo);
            }
        } else {
            this.mostrarToast('Erro: ' + data.message, 'error');
        }
    } catch (error) {
        console.error('Erro geral de impressão:', error);
        this.mostrarToast('Erro no sistema de impressão', 'error');
    } finally {
        // Fechar modal independente do resultado
        this.fecharModalComprovante();
    }
}
    mostrarComprovanteParaImpressao(conteudo) {
        // Converter comandos ESC/POS para texto legível
        const textoLimpo = conteudo
            .replace(/\x1B[\x40\x61\x01\x00\x45\x69]/g, '') // Remover comandos ESC/POS
            .replace(/\x01/g, '')
            .replace(/\x00/g, '')
            .replace(/\n{3,}/g, '\n\n'); // Reduzir múltiplas quebras de linha
        
        const janela = window.open('', '_blank', 'width=400,height=600');
        janela.document.write(`
            <html>
                <head>
                    <title>Comprovante</title>
                    <style>
                        body { font-family: 'Courier New', monospace; font-size: 12px; margin: 20px; }
                        pre { white-space: pre-wrap; }
                    </style>
                </head>
                <body>
                    <pre>${textoLimpo}</pre>
                    <script>
                        window.onload = function() {
                            if (confirm('Imprimir comprovante?')) {
                                window.print();
                            }
                        };
                    </script>
                </body>
            </html>
        `);
        janela.document.close();
    }
    
    escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }
}

// Inicializar sistema quando DOM estiver pronto
document.addEventListener('DOMContentLoaded', () => {
    // evitar duplicação de instância
    if (!window.caixaSystem) {
        window.caixaSystem = new CaixaSystem();
    }
});

}