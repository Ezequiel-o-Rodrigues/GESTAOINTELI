(() => {
    const configElement = document.getElementById('deliveryOrdersConfig');
    const listElement = document.getElementById('deliveryOrdersList');
    const messageElement = document.getElementById('deliveryOrdersMessage');
    const countElement = document.getElementById('deliveryPendingCount');
    const refreshButton = document.getElementById('deliveryRefresh');
    const soundButton = document.getElementById('deliverySoundToggle');
    if (!configElement || !listElement || !messageElement || !countElement || !refreshButton || !soundButton) return;

    let config;
    try {
        config = JSON.parse(configElement.textContent || '{}');
    } catch (error) {
        messageElement.className = 'alert alert-danger';
        messageElement.textContent = 'Não foi possível carregar as configurações desta tela.';
        return;
    }

    const statusLabels = {
        AGUARDANDO_CONFIRMACAO: 'Aguardando confirmação',
        EM_PREPARO: 'Em preparo',
        PRONTO: 'Pronto',
        SAIU_PARA_ENTREGA: 'Saiu para entrega'
    };
    const paymentLabels = {
        dinheiro: 'Dinheiro',
        pix: 'Pix',
        cartao_entrega: 'Cartão na entrega'
    };
    const advanceLabels = {
        EM_PREPARO: 'Marcar como pronto',
        PRONTO: 'Saiu para entrega',
        SAIU_PARA_ENTREGA: 'Marcar como entregue'
    };

    let loading = false;
    let soundEnabled = false;
    let audioContext = null;
    let seenPending = null;
    let notificationRetry = null;

    const money = (value) => Number(value || 0).toLocaleString('pt-BR', {
        style: 'currency',
        currency: 'BRL'
    });

    const appendText = (parent, tag, className, text) => {
        const element = document.createElement(tag);
        if (className) element.className = className;
        element.textContent = text;
        parent.appendChild(element);
        return element;
    };

    const playAlert = async () => {
        if (!soundEnabled || !audioContext) return;
        try {
            if (audioContext.state === 'suspended') await audioContext.resume();
            const oscillator = audioContext.createOscillator();
            const gain = audioContext.createGain();
            oscillator.type = 'sine';
            oscillator.frequency.value = 880;
            gain.gain.value = 0.12;
            oscillator.connect(gain);
            gain.connect(audioContext.destination);
            oscillator.start();
            oscillator.stop(audioContext.currentTime + 0.22);
        } catch (error) {
            console.warn('Não foi possível reproduzir o alerta sonoro de delivery.', error);
        }
    };

    const renderOrder = (order) => {
        const card = document.createElement('article');
        card.className = 'card shadow-sm border-start border-5';
        if (order.status === 'AGUARDANDO_CONFIRMACAO') card.classList.add('border-danger');
        if (order.status === 'EM_PREPARO') card.classList.add('border-warning');
        if (order.status === 'PRONTO') card.classList.add('border-success');
        if (order.status === 'SAIU_PARA_ENTREGA') card.classList.add('border-primary');

        const body = document.createElement('div');
        body.className = 'card-body';
        card.appendChild(body);

        const heading = document.createElement('div');
        heading.className = 'd-flex flex-wrap justify-content-between align-items-start gap-2';
        body.appendChild(heading);
        const titleGroup = document.createElement('div');
        heading.appendChild(titleGroup);
        appendText(titleGroup, 'h2', 'h5 mb-1', `Pedido ${order.protocolo}`);
        appendText(titleGroup, 'p', 'text-muted mb-0', `${order.cliente_nome} · ${order.cliente_telefone}`);
        appendText(heading, 'span', 'badge text-bg-secondary', statusLabels[order.status] || order.status);

        const address = [
            `${order.endereco_logradouro}, ${order.endereco_numero}`,
            order.endereco_complemento,
            order.endereco_bairro,
            order.endereco_referencia ? `Ref.: ${order.endereco_referencia}` : ''
        ].filter(Boolean).join(' · ');
        appendText(body, 'p', 'mt-3 mb-2', `Entrega: ${address}`);

        const itemsList = document.createElement('ul');
        itemsList.className = 'ps-4 mb-3';
        (Array.isArray(order.itens) ? order.itens : []).forEach((item) => {
            const listItem = document.createElement('li');
            listItem.appendChild(document.createTextNode(`${item.quantidade}x ${item.produto_nome_snapshot} · ${money(item.subtotal)}`));
            const options = Array.isArray(item.opcoes) ? item.opcoes : [];
            options.forEach((option) => {
                if (!option || typeof option.nome !== 'string') return;
                appendText(listItem, 'span', 'd-block text-muted small', `+ ${option.nome} (${money(option.preco)})`);
            });
            if (item.observacoes) {
                appendText(listItem, 'span', 'd-block text-muted small', `Obs.: ${item.observacoes}`);
            }
            itemsList.appendChild(listItem);
        });
        body.appendChild(itemsList);

        if (order.observacoes) appendText(body, 'p', 'mb-2', `Observações: ${order.observacoes}`);
        const payment = paymentLabels[order.forma_pagamento] || order.forma_pagamento;
        let paymentText = `Pagamento: ${payment}`;
        if (order.forma_pagamento === 'dinheiro' && order.troco_para !== null) {
            paymentText += ` · Troco para ${money(order.troco_para)}`;
        }
        appendText(body, 'p', 'mb-1', paymentText);
        appendText(body, 'p', 'mb-3', `Subtotal ${money(order.subtotal)} + entrega ${money(order.taxa_entrega)} = ${money(order.total)}`);

        const actions = document.createElement('div');
        actions.className = 'd-flex flex-wrap gap-2';
        body.appendChild(actions);
        if (order.status === 'AGUARDANDO_CONFIRMACAO') {
            actions.appendChild(createActionButton(order, 'accept', 'Confirmar pedido', 'btn-success'));
            actions.appendChild(createActionButton(order, 'reject', 'Recusar', 'btn-outline-danger'));
        } else {
            if (order.comanda_id) {
                const cashierLink = document.createElement('a');
                cashierLink.className = 'btn btn-outline-primary';
                cashierLink.href = config.cashierUrl;
                cashierLink.textContent = `Abrir no caixa · Comanda #${order.comanda_id}`;
                actions.appendChild(cashierLink);
            }
            if (advanceLabels[order.status]) {
                actions.appendChild(createActionButton(order, 'advance', advanceLabels[order.status], 'btn-primary'));
            }
        }

        return card;
    };

    const createActionButton = (order, action, label, style) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = `btn ${style}`;
        button.textContent = label;
        button.addEventListener('click', () => updateOrder(order, action, button));
        return button;
    };

    const showUpdateResult = (order, result, action) => {
        const notification = result.notificacao;
        if (notification && notification.enviada === false) {
            notificationRetry = { order, result };
            renderNotificationRetry();
            return;
        }

        notificationRetry = null;
        messageElement.className = 'alert alert-success';
        if (action === 'accept') {
            messageElement.textContent = `Pedido confirmado e vinculado à comanda #${result.comanda_id}. Selecione a comanda no caixa para imprimir os tickets de produção.`;
        } else if (action === 'retry_notification') {
            messageElement.textContent = notification && notification.enviada
                ? 'Mensagem de status aceita pela Cloud API da Meta.'
                : 'As notificações pelo WhatsApp estão desativadas.';
        } else {
            messageElement.textContent = 'Status do pedido atualizado.';
        }
    };

    const renderNotificationRetry = () => {
        if (!notificationRetry) return;
        const { order, result } = notificationRetry;
        const notification = result.notificacao;
        if (!notification || notification.enviada !== false) return;

        messageElement.className = 'alert alert-warning d-flex flex-wrap align-items-center gap-2';
        const warning = document.createElement('span');
        warning.textContent = notification.aviso || 'Status atualizado, mas não foi possível enviar a notificação pelo WhatsApp.';
        messageElement.replaceChildren(warning);
        messageElement.appendChild(createActionButton(
            order,
            'retry_notification',
            'Tentar enviar novamente',
            'btn-outline-warning'
        ));
    };

    const updateOrder = async (order, action, button) => {
        if (action === 'accept' && !window.confirm(
            `Confirmar ${order.protocolo}? O pedido será associado a uma comanda aberta e os itens reservarão estoque.`
        )) return;
        if (action === 'reject' && !window.confirm(`Recusar o pedido ${order.protocolo}?`)) return;

        button.disabled = true;
        messageElement.className = 'alert alert-info';
        messageElement.textContent = 'Atualizando pedido...';
        try {
            const response = await fetch(config.apiUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    csrf_token: config.csrfToken,
                    pedido_id: order.id,
                    action
                })
            });
            const result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Não foi possível atualizar o pedido.');
            }
            await loadOrders();
            showUpdateResult(order, result, action);
        } catch (error) {
            messageElement.className = 'alert alert-danger';
            messageElement.textContent = error.message || 'Não foi possível atualizar o pedido.';
            button.disabled = false;
        }
    };

    const loadOrders = async () => {
        if (loading || document.hidden) return;
        loading = true;
        refreshButton.disabled = true;
        try {
            const response = await fetch(config.apiUrl, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            const result = await response.json();
            if (!response.ok || !result.success || !Array.isArray(result.pedidos)) {
                throw new Error(result.message || 'Não foi possível carregar os pedidos.');
            }

            const orders = result.pedidos;
            const pendingIds = new Set(orders
                .filter((order) => order.status === 'AGUARDANDO_CONFIRMACAO')
                .map((order) => String(order.id)));
            countElement.textContent = `${pendingIds.size} pendente${pendingIds.size === 1 ? '' : 's'}`;
            if (seenPending !== null) {
                for (const id of pendingIds) {
                    if (!seenPending.has(id)) {
                        playAlert();
                        break;
                    }
                }
            }
            seenPending = pendingIds;

            listElement.replaceChildren();
            if (!orders.length) {
                appendText(listElement, 'div', 'alert alert-light border', 'Não há pedidos pendentes ou em andamento.');
                messageElement.className = 'alert alert-success';
                messageElement.textContent = 'Monitoramento ativo. A lista é atualizada a cada 15 segundos.';
            } else {
                const fragment = document.createDocumentFragment();
                orders.forEach((order) => fragment.appendChild(renderOrder(order)));
                listElement.appendChild(fragment);
                messageElement.className = 'alert alert-success';
                messageElement.textContent = `Monitoramento ativo · ${orders.length} pedido(s) em andamento.`;
            }
            renderNotificationRetry();
        } catch (error) {
            messageElement.className = 'alert alert-danger';
            messageElement.textContent = error.message || 'Não foi possível carregar os pedidos.';
        } finally {
            loading = false;
            refreshButton.disabled = false;
        }
    };

    soundButton.addEventListener('click', async () => {
        if (!soundEnabled) {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextClass) {
                messageElement.className = 'alert alert-warning';
                messageElement.textContent = 'Este navegador não oferece alerta sonoro. A lista visual continuará atualizando.';
                return;
            }
            try {
                audioContext = new AudioContextClass();
                await audioContext.resume();
                soundEnabled = true;
                soundButton.setAttribute('aria-pressed', 'true');
                soundButton.innerHTML = '<i class="bi bi-volume-up" aria-hidden="true"></i> Som ativado';
                await playAlert();
            } catch (error) {
                messageElement.className = 'alert alert-warning';
                messageElement.textContent = 'Não foi possível ativar o som neste navegador.';
            }
            return;
        }

        soundEnabled = false;
        soundButton.setAttribute('aria-pressed', 'false');
        soundButton.innerHTML = '<i class="bi bi-volume-mute" aria-hidden="true"></i> Ativar som';
    });

    refreshButton.addEventListener('click', loadOrders);
    loadOrders();
    window.setInterval(loadOrders, 15000);
})();
