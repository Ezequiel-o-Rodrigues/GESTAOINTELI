(() => {
    const config = window.garcomConfig;
    const message = document.getElementById('waiterMessage');
    const ordersList = document.getElementById('ordersList');
    const dashboardOrders = document.getElementById('dashboardOrders');
    const ordersDashboard = document.getElementById('ordersDashboard');
    const orderDetail = document.getElementById('orderDetail');
    const ordersCount = document.getElementById('ordersCount');
    const activeOrderTitle = document.getElementById('activeOrderTitle');
    const activeOrderDetail = document.getElementById('activeOrderDetail');
    const orderItems = document.getElementById('orderItems');
    const orderTotal = document.getElementById('orderTotal');
    const productionTickets = document.getElementById('productionTickets');
    const prepareProductionTickets = document.getElementById('prepareProductionTickets');
    const tablePaymentDialog = document.getElementById('tablePaymentDialog');
    const tablePaymentForm = document.getElementById('tablePaymentForm');
    let currentOrderQuote = null;
    const newOrderForm = document.getElementById('newOrderForm');
    const createOrderError = document.getElementById('createOrderError');
    const createOrderDialog = document.getElementById('createOrderDialog');
    const openCreateOrder = document.getElementById('openCreateOrder');
    const closeCreateOrder = document.getElementById('closeCreateOrder');
    const cancelCreateOrder = document.getElementById('cancelCreateOrder');
    const backToOrders = document.getElementById('backToOrders');
    const productSearch = document.getElementById('productSearch');
    const productCategory = document.getElementById('productCategory');
    const productsCount = document.getElementById('productsCount');
    const productsEmpty = document.getElementById('productsEmpty');
    const ordersSidebar = document.getElementById('ordersSidebar');
    const ordersBackdrop = document.getElementById('ordersBackdrop');
    const toggleOrders = document.getElementById('toggleOrders');
    const closeOrders = document.getElementById('closeOrders');
    const searchOrders = document.getElementById('searchOrders');
    let orders = [];
    let selectedOrder = null;
    let isLoading = false;
    let isRefreshingOrders = false;
    const quantityTimers = new Map();

    const formatCurrency = (value) => `R$ ${Number(value || 0).toFixed(2).replace('.', ',')}`;

    function showMessage(text, isError) {
        message.textContent = text;
        message.classList.toggle('is-error', Boolean(isError));
    }

    async function request(url, options) {
        const response = await fetch(url, options);
        const data = await response.json();
        if (!response.ok || data.success === false) {
            throw new Error(data.message || 'Não foi possível concluir a operação.');
        }
        return data;
    }

    function orderLabel(order) {
        const details = [];
        if (order.cliente_nome) details.push(order.cliente_nome);
        if (order.mesa_numero) details.push(`Mesa ${order.mesa_numero}`);
        return details.length ? details.join(' · ') : `Comanda #${order.id}`;
    }

    function renderOrders() {
        ordersCount.textContent = String(orders.length);
        const term = searchOrders.value.trim().toLocaleLowerCase();
        const matchingOrders = orders.filter((order) =>
            `${order.cliente_nome || ''} ${order.mesa_numero || ''} ${order.id}`.toLocaleLowerCase().includes(term)
        );
        dashboardOrders.replaceChildren();
        ordersList.replaceChildren();
        if (orders.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'waiter-empty';
            empty.textContent = 'Não há comandas abertas neste momento.';
            dashboardOrders.appendChild(empty);
            ordersList.appendChild(empty.cloneNode(true));
        }

        orders.forEach((order) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = `waiter-order-button${selectedOrder && Number(selectedOrder.id) === Number(order.id) ? ' is-selected' : ''}`;
            button.dataset.orderId = String(order.id);

            const title = document.createElement('span');
            title.className = 'waiter-order-title';
            title.textContent = order.cliente_nome || `Comanda #${order.id}`;
            const number = document.createElement('span');
            number.className = 'waiter-order-meta';
            const details = order.mesa_numero
                ? `Mesa ${order.mesa_numero} · Comanda #${order.id}`
                : `Comanda #${order.id}`;
            number.textContent = order.garcom_nome
                ? `${details} · Aberta por ${order.garcom_nome}`
                : details;
            const total = document.createElement('span');
            total.className = 'waiter-order-total';
            total.textContent = formatCurrency(order.valor_total);

            button.append(title, number, total);
            dashboardOrders.appendChild(button);

            const sidebarButton = button.cloneNode(true);
            sidebarButton.classList.add('waiter-order-button--sidebar');
            if (matchingOrders.includes(order)) ordersList.appendChild(sidebarButton);
        });

        if (orders.length > 0 && matchingOrders.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'waiter-empty';
            empty.textContent = 'Nenhuma comanda corresponde à pesquisa.';
            ordersList.appendChild(empty);
        }
    }

    function showDashboard() {
        selectedOrder = null;
        currentOrderQuote = null;
        productionTickets.hidden = true;
        productionTickets.replaceChildren();
        ordersDashboard.hidden = false;
        orderDetail.hidden = true;
        renderOrders();
    }

    function showOrderDetail() {
        ordersDashboard.hidden = true;
        orderDetail.hidden = false;
    }

    function setOrdersSidebarOpen(isOpen) {
        ordersSidebar.classList.toggle('is-open', isOpen);
        ordersSidebar.setAttribute('aria-hidden', String(!isOpen));
        ordersSidebar.inert = !isOpen;
        toggleOrders.setAttribute('aria-expanded', String(isOpen));
        ordersBackdrop.hidden = !isOpen;
        if (isOpen) {
            searchOrders.focus();
            loadOrders().catch((error) => showMessage(error.message, true));
        } else {
            toggleOrders.focus();
        }
    }

    function renderItems(items) {
        quantityTimers.forEach((timer) => window.clearTimeout(timer));
        quantityTimers.clear();
        orderItems.replaceChildren();
        if (items.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'waiter-empty';
            empty.textContent = 'Nenhum item adicionado.';
            orderItems.appendChild(empty);
        }

        let total = 0;
        items.forEach((item) => {
            total += Number(item.subtotal || 0);
            const row = document.createElement('div');
            row.className = 'waiter-item';

            const name = document.createElement('span');
            name.className = 'waiter-item-name';
            name.textContent = item.nome_produto;
            const quantity = document.createElement('input');
            quantity.className = 'waiter-quantity';
            quantity.type = 'number';
            quantity.min = '1';
            quantity.step = '1';
            quantity.value = String(item.quantidade);
            quantity.dataset.savedValue = String(item.quantidade);
            quantity.setAttribute('aria-label', `Quantidade de ${item.nome_produto}`);
            quantity.addEventListener('input', () => scheduleQuantitySave(item.id, quantity));
            quantity.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    clearQuantityTimer(item.id);
                    updateQuantity(item.id, quantity, true);
                }
            });
            quantity.addEventListener('blur', () => {
                clearQuantityTimer(item.id);
                updateQuantity(item.id, quantity, true);
            });
            const quantityControl = document.createElement('label');
            quantityControl.className = 'waiter-quantity-control';
            const quantityLabel = document.createElement('span');
            quantityLabel.className = 'waiter-quantity-label';
            quantityLabel.textContent = 'Qtd.';
            quantityControl.append(quantityLabel, quantity);
            const price = document.createElement('span');
            price.className = 'waiter-item-price';
            price.textContent = formatCurrency(item.subtotal);

            const actions = document.createElement('div');
            actions.className = 'waiter-item-actions';
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'waiter-icon-button waiter-icon-button--remove';
            remove.title = 'Remover item';
            remove.setAttribute('aria-label', `Remover ${item.nome_produto}`);
            remove.innerHTML = '<i class="bi bi-trash" aria-hidden="true"></i>';
            remove.addEventListener('click', () => removeItem(item.id));

            actions.append(remove);
            row.append(name, quantityControl, price, actions);
            orderItems.appendChild(row);
        });
        orderTotal.textContent = formatCurrency(total);
    }

    function renderOrderData(data) {
        renderItems(data.itens);
        currentOrderQuote = {
            subtotal: Number(data.subtotal || 0),
            taxaServico: Number(data.taxa_servico || 0),
            total: Number(data.total_a_pagar || 0)
        };
        const subtotal = document.getElementById('tablePaymentSubtotal');
        const tip = document.getElementById('tablePaymentTip');
        const total = document.getElementById('tablePaymentTotal');
        if (subtotal) subtotal.textContent = formatCurrency(currentOrderQuote.subtotal);
        if (tip) tip.textContent = formatCurrency(currentOrderQuote.taxaServico);
        if (total) total.textContent = formatCurrency(currentOrderQuote.total);
    }

    function clearQuantityTimer(itemId) {
        const timer = quantityTimers.get(itemId);
        if (timer) window.clearTimeout(timer);
        quantityTimers.delete(itemId);
    }

    function scheduleQuantitySave(itemId, input, delay = 500) {
        clearQuantityTimer(itemId);
        const timer = window.setTimeout(() => {
            quantityTimers.delete(itemId);
            updateQuantity(itemId, input);
        }, delay);
        quantityTimers.set(itemId, timer);
    }

    function filterProducts() {
        const term = productSearch.value.trim().toLocaleLowerCase();
        const category = productCategory.value;
        const cards = Array.from(document.querySelectorAll('[data-product-card]'));
        const groups = Array.from(document.querySelectorAll('[data-category-group]'));
        let visibleCount = 0;

        cards.forEach((card) => {
            const matchesName = card.dataset.productName.toLocaleLowerCase().includes(term);
            const matchesCategory = !category || card.dataset.productCategory === category;
            card.hidden = !matchesName || !matchesCategory;
            if (!card.hidden) visibleCount++;
        });

        groups.forEach((group) => {
            const hasVisibleProducts = group.querySelector('[data-product-card]:not([hidden])') !== null;
            group.hidden = !hasVisibleProducts;
        });

        productsCount.textContent = `${visibleCount} ${visibleCount === 1 ? 'produto' : 'produtos'}`;
        if (productsEmpty) productsEmpty.hidden = visibleCount > 0;
    }

    async function loadOrders(selectId) {
        const data = await request(config.ordersUrl);
        orders = data.comandas;
        renderOrders();
        if (selectId) {
            const order = orders.find((item) => Number(item.id) === Number(selectId));
            if (order) await selectOrder(order);
        } else if (selectedOrder) {
            selectedOrder = orders.find((item) => Number(item.id) === Number(selectedOrder.id)) || null;
            if (!selectedOrder) {
                renderItems([]);
                currentOrderQuote = null;
                productionTickets.hidden = true;
                productionTickets.replaceChildren();
                activeOrderTitle.textContent = 'Comanda finalizada';
                activeOrderDetail.textContent = 'Selecione outra comanda ou abra um novo atendimento.';
                ordersDashboard.hidden = false;
                orderDetail.hidden = true;
                showMessage('A comanda selecionada não está mais aberta.', false);
            } else {
                updateActiveOrderHeading(selectedOrder);
                if (!orderDetail.hidden) {
                    const selectedId = Number(selectedOrder.id);
                    const itemsData = await request(
                        `${config.itemsUrl}?comanda_id=${encodeURIComponent(selectedId)}`
                    );
                    if (selectedOrder && Number(selectedOrder.id) === selectedId) {
                        renderOrderData(itemsData);
                    }
                }
            }
        } else {
            ordersDashboard.hidden = false;
            orderDetail.hidden = true;
        }
        renderOrders();
    }

    function updateActiveOrderHeading(order) {
        activeOrderTitle.textContent = orderLabel(order);
        activeOrderDetail.textContent = `Comanda #${order.id}`;
    }

    async function selectOrder(order) {
        const data = await request(`${config.itemsUrl}?comanda_id=${encodeURIComponent(order.id)}`);
        selectedOrder = order;
        updateActiveOrderHeading(order);
        renderOrderData(data);
        productionTickets.hidden = true;
        productionTickets.replaceChildren();
        showOrderDetail();
        showMessage('', false);
        renderOrders();
    }

    async function refreshSelectedOrder() {
        if (!selectedOrder) return;
        const data = await request(`${config.itemsUrl}?comanda_id=${encodeURIComponent(selectedOrder.id)}`);
        renderOrderData(data);
        await loadOrders();
    }

    async function prepararTicketsProducao() {
        if (!selectedOrder) {
            showMessage('Selecione uma comanda antes de preparar os tickets.', true);
            return;
        }
        const data = await request(
            `${config.productionTicketsUrl}?comanda_id=${encodeURIComponent(selectedOrder.id)}`
        );
        productionTickets.replaceChildren();
        const destinos = data.destinos.filter((destino) => destino.itens.length > 0);
        if (destinos.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'waiter-help';
            empty.textContent = 'Não há itens pendentes de impressão. Confira a distribuição das categorias em Administração > Impressoras.';
            productionTickets.appendChild(empty);
        }
        destinos.forEach((destino) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'waiter-button waiter-button--secondary';
            button.textContent = `Imprimir ${destino.nome} (${destino.itens.length} ${destino.itens.length === 1 ? 'item' : 'itens'})`;
            button.addEventListener('click', () => {
                imprimirTicketProducao(destino, destino.itens, data.comanda);
            });
            productionTickets.appendChild(button);
        });
        productionTickets.hidden = false;
    }

    function imprimirTicketProducao(destino, itens, comanda) {
        try {
            window.producaoImpressao.imprimirDestino(
                config.productionTicketsUrl,
                config.csrfToken,
                comanda,
                destino,
                itens,
                (error) => {
                    if (error) {
                        showMessage(error.message, true);
                        return;
                    }
                    showMessage(`Ticket de ${destino.nome} marcado como impresso.`, false);
                    prepararTicketsProducao().catch((refreshError) => showMessage(refreshError.message, true));
                }
            );
        } catch (error) {
            showMessage(error.message, true);
        }
    }

    async function abrirPagamentoMesa() {
        if (!selectedOrder || !tablePaymentDialog) return;
        const errorElement = document.getElementById('tablePaymentError');
        errorElement.hidden = true;
        errorElement.textContent = '';
        try {
            const data = await request(`${config.itemsUrl}?comanda_id=${encodeURIComponent(selectedOrder.id)}`);
            renderOrderData(data);
            if (data.total_a_pagar <= 0) {
                throw new Error('Adicione ao menos um item antes de finalizar a comanda.');
            }
            resetTablePaymentLines();
            tablePaymentDialog.showModal();
        } catch (error) {
            errorElement.textContent = error.message;
            errorElement.hidden = false;
            tablePaymentDialog.showModal();
        }
    }

    function resetTablePaymentLines() {
        const container = document.getElementById('tablePaymentLines');
        if (!container || !currentOrderQuote) return;
        container.replaceChildren();
        addTablePaymentLine(currentOrderQuote.total);
        updateTablePaymentAllocation();
    }

    function addTablePaymentLine(initialAmount) {
        const container = document.getElementById('tablePaymentLines');
        if (!container) return;
        if (container.children.length >= 5) {
            showMessage('É possível usar até cinco formas de pagamento.', true);
            return;
        }

        const row = document.createElement('article');
        row.className = 'waiter-payment-line';
        const rowNumber = container.children.length + 1;
        const heading = document.createElement('div');
        heading.className = 'waiter-payment-line-heading';

        const methodLabel = document.createElement('label');
        methodLabel.className = 'waiter-payment-method';
        const methodCaption = document.createElement('span');
        methodCaption.textContent = `Forma ${rowNumber}`;
        methodCaption.dataset.paymentCaption = 'true';
        const method = document.createElement('select');
        method.required = true;
        method.dataset.paymentMethod = 'true';
        [
            ['dinheiro', 'Dinheiro'],
            ['pix', 'PIX'],
            ['credito', 'Cartão de crédito'],
            ['debito', 'Cartão de débito'],
            ['outros', 'Outros']
        ].forEach(([value, label]) => {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = label;
            method.appendChild(option);
        });
        methodLabel.append(methodCaption, method);

        const remove = document.createElement('button');
        remove.className = 'waiter-payment-remove';
        remove.type = 'button';
        remove.setAttribute('aria-label', `Remover forma de pagamento ${rowNumber}`);
        remove.dataset.paymentRemove = 'true';
        remove.innerHTML = '<i class="bi bi-trash3" aria-hidden="true"></i>';
        remove.addEventListener('click', () => {
            row.remove();
            updateTablePaymentAllocation();
        });
        heading.append(methodLabel, remove);

        const amountLabel = document.createElement('label');
        amountLabel.className = 'waiter-payment-amount';
        const amountCaption = document.createElement('span');
        amountCaption.textContent = 'Valor nesta forma';
        const amountFields = document.createElement('div');
        amountFields.className = 'waiter-payment-amount-fields';
        const amount = document.createElement('input');
        amount.type = 'number';
        amount.min = '0.01';
        amount.max = '99999999.99';
        amount.step = '0.01';
        amount.required = true;
        amount.value = Number(initialAmount || 0).toFixed(2);
        amount.dataset.paymentAmount = 'true';
        amount.addEventListener('input', updateTablePaymentAllocation);

        const fillRemaining = document.createElement('button');
        fillRemaining.className = 'waiter-payment-fill';
        fillRemaining.type = 'button';
        fillRemaining.textContent = 'Usar restante';
        fillRemaining.addEventListener('click', () => {
            const otherAmounts = Array.from(container.querySelectorAll('[data-payment-amount]'))
                .filter((input) => input !== amount)
                .reduce((sum, input) => sum + Math.round((Number(input.value) || 0) * 100), 0);
            const remaining = Math.max(0, Math.round(currentOrderQuote.total * 100) - otherAmounts);
            amount.value = (remaining / 100).toFixed(2);
            updateTablePaymentAllocation();
            amount.focus();
        });

        amountFields.append(amount, fillRemaining);
        amountLabel.append(amountCaption, amountFields);
        row.append(heading, amountLabel);
        container.appendChild(row);
        updateTablePaymentAllocation();
    }

    function updateTablePaymentAllocation() {
        const container = document.getElementById('tablePaymentLines');
        const status = document.getElementById('tablePaymentAllocation');
        const addButton = document.getElementById('addTablePaymentMethod');
        if (!container || !status || !currentOrderQuote) return;

        const rows = Array.from(container.querySelectorAll('.waiter-payment-line'));
        rows.forEach((row, index) => {
            const number = index + 1;
            const caption = row.querySelector('[data-payment-caption]');
            const remove = row.querySelector('[data-payment-remove]');
            if (caption) caption.textContent = `Forma ${number}`;
            if (remove) remove.setAttribute('aria-label', `Remover forma de pagamento ${number}`);
        });
        const amountInputs = rows.map((row) => row.querySelector('[data-payment-amount]'));
        const paidCents = amountInputs.reduce((sum, input) => {
            const amount = Number(input.value);
            return sum + (Number.isFinite(amount) && amount > 0 ? Math.round(amount * 100) : 0);
        }, 0);
        const totalCents = Math.round(currentOrderQuote.total * 100);
        const differenceCents = totalCents - paidCents;
        const hasInvalidAmount = amountInputs.some((input) => {
            const amount = Number(input.value);
            return !Number.isFinite(amount) || amount <= 0;
        });
        const removeButtons = rows.map((row) => row.querySelector('.waiter-payment-remove'));
        removeButtons.forEach((button) => {
            button.disabled = rows.length <= 1;
            button.title = rows.length <= 1 ? 'A comanda precisa ter ao menos uma forma de pagamento.' : 'Remover forma de pagamento';
        });
        if (addButton) addButton.disabled = rows.length >= 5;

        if (hasInvalidAmount) {
            status.textContent = 'Informe um valor maior que zero em cada forma de pagamento.';
            status.classList.remove('is-complete', 'is-over');
        } else if (differenceCents > 0) {
            status.textContent = `Faltam ${formatCurrency(differenceCents / 100)} para completar o total.`;
            status.classList.remove('is-complete', 'is-over');
        } else if (differenceCents < 0) {
            status.textContent = `O pagamento excede o total em ${formatCurrency(Math.abs(differenceCents) / 100)}.`;
            status.classList.remove('is-complete');
            status.classList.add('is-over');
        } else {
            status.textContent = `Total distribuído: ${formatCurrency(paidCents / 100)}. Pronto para confirmar.`;
            status.classList.remove('is-over');
            status.classList.add('is-complete');
        }
    }

    async function addItem(productId) {
        if (!selectedOrder) {
            showMessage('Abra uma comanda ou selecione uma na lista antes de adicionar produtos.', true);
            return;
        }
        if (isLoading) return;
        isLoading = true;
        try {
            await request(config.itemsUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ comanda_id: selectedOrder.id, produto_id: productId, quantidade: 1 })
            });
            await refreshSelectedOrder();
            showMessage('Produto adicionado à comanda.', false);
        } catch (error) {
            showMessage(error.message, true);
        } finally {
            isLoading = false;
        }
    }

    async function updateQuantity(itemId, input, reportInvalid = false) {
        if (!input.isConnected) return;
        if (input.value === '') {
            if (reportInvalid) {
                showMessage('Informe uma quantidade inteira maior que zero.', true);
                input.value = input.dataset.savedValue;
            }
            return;
        }
        const quantity = Number(input.value);
        if (!Number.isInteger(quantity) || quantity < 1) {
            showMessage('Informe uma quantidade inteira maior que zero.', true);
            return;
        }
        if (quantity === Number(input.dataset.savedValue)) return;
        if (!selectedOrder) return;
        if (isLoading) {
            scheduleQuantitySave(itemId, input, 250);
            return;
        }
        isLoading = true;
        input.disabled = true;
        try {
            await request(config.itemsUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    comanda_id: selectedOrder.id,
                    item_id: itemId,
                    nova_quantidade: quantity
                })
            });
            await refreshSelectedOrder();
            showMessage('Quantidade atualizada.', false);
        } catch (error) {
            showMessage(error.message, true);
        } finally {
            isLoading = false;
            if (input.isConnected) input.disabled = false;
        }
    }

    async function removeItem(itemId) {
        if (!selectedOrder || isLoading) return;
        isLoading = true;
        try {
            await request(config.removeItemUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ comanda_id: selectedOrder.id, item_id: itemId })
            });
            await refreshSelectedOrder();
            showMessage('Item removido da comanda.', false);
        } catch (error) {
            showMessage(error.message, true);
        } finally {
            isLoading = false;
        }
    }

    newOrderForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (config.erroConfigMapaMesas) {
            createOrderError.textContent = 'Não foi possível carregar a configuração do atendimento. Avise o administrador antes de abrir comandas.';
            createOrderError.hidden = false;
            return;
        }
        if (config.usarMapaMesas) {
            createOrderError.textContent = 'Selecione uma mesa livre no mapa para abrir uma nova comanda.';
            createOrderError.hidden = false;
            return;
        }
        const formData = new FormData(newOrderForm);
        const clienteNome = String(formData.get('cliente_nome') || '').trim();
        const mesaNumero = String(formData.get('mesa_numero') || '').trim();
        createOrderError.hidden = true;
        createOrderError.textContent = '';
        if (!clienteNome && !mesaNumero) {
            createOrderError.textContent = 'Informe o nome do cliente ou o número da mesa.';
            createOrderError.hidden = false;
            return;
        }

        const submitButton = newOrderForm.querySelector('button[type="submit"]');
        submitButton.disabled = true;
        let comandaCriada = false;
        try {
            const data = await request(config.ordersUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ cliente_nome: clienteNome, mesa_numero: mesaNumero })
            });
            comandaCriada = true;
            newOrderForm.reset();
            await loadOrders(data.comanda_id);
            createOrderDialog.close();
            showMessage(data.message, false);
            orderDetail.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } catch (error) {
            if (comandaCriada) {
                createOrderDialog.close();
                showDashboard();
                showMessage('A comanda foi criada, mas não foi possível atualizar a lista. Atualize a página antes de tentar abrir outra.', true);
            } else {
                createOrderError.textContent = error.message;
                createOrderError.hidden = false;
            }
        } finally {
            submitButton.disabled = false;
        }
    });

    async function handleOrderSelection(event) {
        const button = event.target.closest('[data-order-id]');
        if (!button) return;
        const order = orders.find((item) => Number(item.id) === Number(button.dataset.orderId));
        if (!order) return;
        try {
            await selectOrder(order);
            setOrdersSidebarOpen(false);
        } catch (error) {
            showMessage(error.message, true);
        }
    }

    ordersList.addEventListener('click', handleOrderSelection);
    dashboardOrders.addEventListener('click', handleOrderSelection);

    toggleOrders.addEventListener('click', () =>
        setOrdersSidebarOpen(ordersSidebar.getAttribute('aria-hidden') === 'true')
    );
    closeOrders.addEventListener('click', () => setOrdersSidebarOpen(false));
    ordersBackdrop.addEventListener('click', () => setOrdersSidebarOpen(false));
    searchOrders.addEventListener('input', renderOrders);
    if (prepareProductionTickets) {
        prepareProductionTickets.addEventListener('click', () =>
            prepararTicketsProducao().catch((error) => showMessage(error.message, true))
        );
    }
    const openTablePayment = document.getElementById('openTablePayment');
    if (openTablePayment) openTablePayment.addEventListener('click', abrirPagamentoMesa);
    const addTablePaymentMethod = document.getElementById('addTablePaymentMethod');
    if (addTablePaymentMethod) {
        addTablePaymentMethod.addEventListener('click', () => {
            if (!currentOrderQuote) return;
            const container = document.getElementById('tablePaymentLines');
            const otherAmounts = Array.from(container.querySelectorAll('[data-payment-amount]'))
                .reduce((sum, input) => sum + Math.round((Number(input.value) || 0) * 100), 0);
            const remaining = Math.max(0, Math.round(currentOrderQuote.total * 100) - otherAmounts);
            addTablePaymentLine(remaining / 100);
        });
    }
    if (tablePaymentDialog) {
        document.getElementById('closeTablePayment').addEventListener('click', () => tablePaymentDialog.close());
        document.getElementById('cancelTablePayment').addEventListener('click', () => tablePaymentDialog.close());
        tablePaymentDialog.addEventListener('click', (event) => {
            if (event.target === tablePaymentDialog) tablePaymentDialog.close();
        });
        tablePaymentForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const paymentRows = Array.from(document.querySelectorAll('#tablePaymentLines .waiter-payment-line'));
            const payments = paymentRows.map((row) => ({
                forma_pagamento: row.querySelector('[data-payment-method]').value,
                valor: Number(row.querySelector('[data-payment-amount]').value)
            }));
            const paidCents = payments.reduce((sum, payment) => {
                return Number.isFinite(payment.valor) && payment.valor > 0
                    ? sum + Math.round(payment.valor * 100)
                    : sum;
            }, 0);
            if (!selectedOrder || !currentOrderQuote || payments.some((payment) => !Number.isFinite(payment.valor) || payment.valor <= 0)
                || paidCents !== Math.round(currentOrderQuote.total * 100)) {
                const errorElement = document.getElementById('tablePaymentError');
                errorElement.textContent = 'Confira os valores: a soma das formas de pagamento precisa ser igual ao total da comanda.';
                errorElement.hidden = false;
                return;
            }
            const submit = tablePaymentForm.querySelector('[type="submit"]');
            submit.disabled = true;
            try {
                const data = await request(config.finalizeOrderUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        comanda_id: selectedOrder.id,
                        pagamentos: payments.map((payment) => ({
                            forma_pagamento: payment.forma_pagamento,
                            valor: payment.valor.toFixed(2)
                        })),
                        csrf_token: config.csrfToken
                    })
                });
                tablePaymentDialog.close();
                showMessage(data.message || 'Pagamento registrado na mesa.', false);
                await loadOrders();
            } catch (error) {
                const errorElement = document.getElementById('tablePaymentError');
                errorElement.textContent = error.message;
                errorElement.hidden = false;
            } finally {
                submit.disabled = false;
            }
        });
    }
    openCreateOrder.addEventListener('click', () => {
        if (config.usarMapaMesas) {
            showMessage('Selecione uma mesa livre no Mapa de Mesas para abrir uma nova comanda.', true);
            const mapa = document.getElementById('mapaMesas');
            if (mapa) mapa.scrollIntoView({ behavior: 'smooth', block: 'start' });
            return;
        }
        createOrderDialog.showModal();
    });
    closeCreateOrder.addEventListener('click', () => createOrderDialog.close());
    cancelCreateOrder.addEventListener('click', () => createOrderDialog.close());
    createOrderDialog.addEventListener('click', (event) => {
        if (event.target === createOrderDialog) createOrderDialog.close();
    });
    backToOrders.addEventListener('click', () => {
        showDashboard();
        showMessage('', false);
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && ordersSidebar.classList.contains('is-open')) {
            setOrdersSidebarOpen(false);
        }
    });

    document.querySelectorAll('[data-product-card]').forEach((card) => {
        card.addEventListener('click', () => addItem(Number(card.dataset.productId)));
        card.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                card.click();
            }
        });
    });

    productSearch.addEventListener('input', filterProducts);
    productCategory.addEventListener('change', filterProducts);

    filterProducts();
    loadOrders().catch((error) => showMessage(error.message, true));
    async function refreshOrdersInBackground() {
        if (document.visibilityState === 'hidden' || isRefreshingOrders) return;
        isRefreshingOrders = true;
        try {
            await loadOrders();
        } catch (error) {
            showMessage(error.message, true);
        } finally {
            isRefreshingOrders = false;
        }
    }

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') refreshOrdersInBackground();
    });
    window.setInterval(() => {
        refreshOrdersInBackground();
    }, 15000);

    // Expõe selectOrder para o módulo MapaMesas
    window._garcomSelectOrder = (order) => selectOrder(order).catch((e) => showMessage(e.message, true));
})();


// ── Mapa de Mesas ──────────────────────────────────────────────────────────
if (window.garcomConfig && window.garcomConfig.usarMapaMesas) {
    (() => {
        const cfg         = window.garcomConfig;
        const canvas      = document.getElementById('mapaCanvas');
        const multiDialog = document.getElementById('mesaMultiDialog');
        const multiLista  = document.getElementById('mesaMultiLista');
        const mapMessage  = document.getElementById('waiterMessage');
        if (!canvas) return;

        // Garantir que o dialog inicia fechado independente de cache
        if (multiDialog) multiDialog.hidden = true;
        const nomeDialog  = document.getElementById('mesaNomeDialog');
        const nomeInput   = document.getElementById('mesaNomeInput');
        const nomeErro    = document.getElementById('mesaNomeErro');
        const nomeCancelar  = document.getElementById('mesaNomeCancelar');
        const nomeConfirmar = document.getElementById('mesaNomeConfirmar');
        if (nomeDialog) nomeDialog.hidden = true;
        let isLoadingMap = false;

        function pedirNomeEAbrir(mesa) {
            nomeInput.value = '';
            nomeErro.hidden = true;
            nomeDialog.hidden = false;
            nomeInput.focus();
            // Fecha o detalhe de comanda se estiver aberto
            const orderDetail = document.getElementById('orderDetail');
            const ordersDashboard = document.getElementById('ordersDashboard');
            if (orderDetail && !orderDetail.hidden) {
                orderDetail.hidden = true;
                if (ordersDashboard) ordersDashboard.hidden = false;
            }

            function confirmar() {
                const nome = nomeInput.value.trim();
                if (!nome) {
                    nomeErro.textContent = 'Informe o nome do cliente.';
                    nomeErro.hidden = false;
                    nomeInput.focus();
                    return;
                }
                cleanup();
                nomeDialog.hidden = true;
                abrirComandaMesa(mesa, nome);
            }
            function cancelar() { cleanup(); nomeDialog.hidden = true; }
            function cleanup() {
                nomeConfirmar.removeEventListener('click', confirmar);
                nomeCancelar.removeEventListener('click', cancelar);
                nomeInput.removeEventListener('keydown', onKey);
            }
            function onKey(e) { if (e.key === 'Enter') { e.preventDefault(); confirmar(); } }
            nomeConfirmar.addEventListener('click', confirmar);
            nomeCancelar.addEventListener('click', cancelar);
            nomeInput.addEventListener('keydown', onKey);
        }

        function showMapMessage(text, isError) {
            mapMessage.textContent = text;
            mapMessage.classList.toggle('is-error', Boolean(isError));
        }

        async function carregarMapa() {
            if (document.visibilityState === 'hidden' || isLoadingMap) return;
            isLoadingMap = true;
            try {
                const r = await fetch(cfg.mapaMesasUrl);
                const d = await r.json();
                if (!r.ok || !d.success) {
                    throw new Error(d.message || 'Não foi possível carregar o mapa de mesas.');
                }
                if (multiDialog && !multiDialog.hidden) multiDialog.hidden = true;
                renderMapa(d.mesas, d.decoracoes || []);
            } catch (e) {
                const error = document.createElement('p');
                error.className = 'waiter-empty';
                error.setAttribute('role', 'alert');
                error.textContent = e.message || 'Não foi possível carregar o mapa de mesas.';
                canvas.replaceChildren(error);
            } finally {
                isLoadingMap = false;
            }
        }

        function renderMapa(mesas, decoracoes) {
            canvas.replaceChildren();
            if (mesas.length === 0) {
                const empty = document.createElement('p');
                empty.className = 'waiter-empty';
                empty.textContent = 'Nenhuma mesa ativa cadastrada. Solicite ao administrador o cadastro das mesas.';
                canvas.appendChild(empty);
                return;
            }
            let maxX = 0, maxY = 0;
            mesas.forEach(m => {
                const w = parseInt(m.largura) || 72;
                const h = parseInt(m.altura)  || 72;
                if (m.posicao_x + w + 10 > maxX) maxX = m.posicao_x + w + 10;
                if (m.posicao_y + h + 10 > maxY) maxY = m.posicao_y + h + 10;
            });
            decoracoes.forEach(d => {
                const ex = Math.max(d.x1, d.x2) + 20;
                const ey = Math.max(d.y1, d.y2) + 20;
                if (ex > maxX) maxX = ex;
                if (ey > maxY) maxY = ey;
            });
            const W = Math.max(maxX, 300);
            const H = Math.max(maxY, 200);

            // wrapper que aplica zoom automático
            const wrap = document.createElement('div');
            wrap.style.cssText = 'position:relative;overflow:auto;width:100%;';
            const inner = document.createElement('div');
            inner.style.cssText = `position:relative;width:${W}px;height:${H}px;`;

            // SVG layer
            const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            svg.setAttribute('width', W); svg.setAttribute('height', H);
            svg.style.cssText = 'position:absolute;top:0;left:0;pointer-events:none;overflow:visible';
            svg.setAttribute('aria-hidden', 'true');
            decoracoes.forEach(dec => {
                if (dec.tipo === 'linha') {
                    const line = document.createElementNS('http://www.w3.org/2000/svg', 'line');
                    line.setAttribute('x1', dec.x1); line.setAttribute('y1', dec.y1);
                    line.setAttribute('x2', dec.x2); line.setAttribute('y2', dec.y2);
                    line.setAttribute('stroke', dec.cor || '#94a3b8');
                    line.setAttribute('stroke-width', '3');
                    line.setAttribute('stroke-linecap', 'round');
                    svg.appendChild(line);
                } else if (dec.tipo === 'texto') {
                    const txt = document.createElementNS('http://www.w3.org/2000/svg', 'text');
                    txt.setAttribute('x', dec.x1); txt.setAttribute('y', dec.y1);
                    txt.setAttribute('fill', dec.cor || '#475569');
                    txt.setAttribute('font-size', '14');
                    txt.setAttribute('font-family', 'Segoe UI, sans-serif');
                    txt.setAttribute('font-weight', '600');
                    txt.textContent = dec.texto || '';
                    svg.appendChild(txt);
                }
            });
            inner.appendChild(svg);

            mesas.forEach(m => {
                const btn = document.createElement('button');
                const w = parseInt(m.largura) || 72;
                const h = parseInt(m.altura)  || 72;
                const fmt = m.formato || 'quadrada';
                const radius = fmt === 'redonda' ? '50%' : fmt === 'retangular' ? '6px' : '10px';
                btn.type = 'button';
                btn.className = `mesa-btn ${m.status_mesa}`;
                btn.style.cssText = `left:${m.posicao_x}px;top:${m.posicao_y}px;width:${w}px;height:${h}px;border-radius:${radius};`;
                btn.innerHTML = `<span>${escapeHtmlMapa(m.numero_mesa)}</span><small>${escapeHtmlMapa(m.ambiente)}</small>`;
                btn.setAttribute('aria-label', `Mesa ${m.numero_mesa} – ${m.status_mesa}`);
                btn.addEventListener('click', () => clicarMesa(m).catch(error =>
                    showMapMessage(error.message || 'Não foi possível abrir esta mesa.', true)
                ));
                inner.appendChild(btn);
            });

            wrap.appendChild(inner);
            canvas.appendChild(wrap);

            // zoom automático para caber na tela
            requestAnimationFrame(() => {
                const available = canvas.clientWidth || wrap.clientWidth || window.innerWidth;
                const scale = Math.min(1, (available - 8) / W);
                inner.style.transform = `scale(${scale})`;
                inner.style.transformOrigin = '0 0';
                wrap.style.height = Math.ceil(H * scale) + 'px';
            });
        }

        async function clicarMesa(mesa) {
            if (mesa.status_mesa === 'livre') {
                pedirNomeEAbrir(mesa);
            } else {
                const r = await fetch(cfg.ordersUrl);
                const d = await r.json();
                if (!r.ok || !d.success) {
                    throw new Error(d.message || 'Não foi possível carregar as comandas abertas.');
                }
                const abertas = d.comandas.filter(c =>
                    Number(c.mesa_id) === Number(mesa.mesa_id)
                    || (Number(c.mesa_id) === 0 || !c.mesa_id)
                        && String(c.mesa_numero).trim() === String(mesa.numero_mesa).trim()
                );
                if (abertas.length === 0) {
                    multiDialog.hidden = true;
                    await carregarMapa();
                    return;
                }
                mostrarMultiComanda(abertas, mesa);
            }
        }

        async function abrirComandaMesa(mesa, clienteNome) {
            try {
                const r = await fetch(cfg.novaComandaUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ mesa_id: mesa.mesa_id, cliente_nome: clienteNome })
                });
                const d = await r.json();
                if (!r.ok || !d.success) throw new Error(d.message || 'Não foi possível abrir a comanda.');
                await carregarMapa();
                const rOrders = await fetch(cfg.ordersUrl);
                const dOrders = await rOrders.json();
                if (!rOrders.ok || !dOrders.success) {
                    throw new Error(dOrders.message || 'A comanda foi aberta, mas a lista não pôde ser atualizada.');
                }
                const nova = dOrders.comandas.find(c => Number(c.id) === Number(d.comanda_id));
                if (nova && window._garcomSelectOrder) window._garcomSelectOrder(nova);
            } catch (e) {
                showMapMessage(e.message || 'Não foi possível abrir a comanda.', true);
                await carregarMapa();
            }
        }

        function selecionarComandaDoMapa(comanda) {
            if (window._garcomSelectOrder) window._garcomSelectOrder(comanda);
        }

        function mostrarMultiComanda(abertas, mesa) {
            if (!abertas.length) return;
            multiLista.replaceChildren();
            abertas.forEach(c => {
                const btn = document.createElement('button');
                btn.className = 'waiter-button waiter-button--secondary';
                btn.style.cssText = 'width:100%;margin-bottom:8px';
                btn.textContent = c.cliente_nome ? `${c.cliente_nome} – Comanda #${c.id}` : `Comanda #${c.id}`;
                btn.addEventListener('click', () => {
                    multiDialog.hidden = true;
                    selecionarComandaDoMapa(c);
                });
                multiLista.appendChild(btn);
            });
            if (mesa) {
                const sep = document.createElement('hr');
                sep.style.margin = '8px 0';
                const btnNova = document.createElement('button');
                btnNova.className = 'waiter-button';
                btnNova.style.cssText = 'width:100%';
                btnNova.textContent = '+ Nova comanda nesta mesa';
                btnNova.addEventListener('click', () => {
                    multiDialog.hidden = true;
                    pedirNomeEAbrir(mesa);
                });
                multiLista.append(sep, btnNova);
            }
            multiDialog.hidden = false;
        }

        function escapeHtmlMapa(str) {
            const el = document.createElement('span');
            el.textContent = str == null ? '' : String(str);
            return el.innerHTML;
        }

        document.getElementById('btnAtualizarMapa')?.addEventListener('click', carregarMapa);
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') carregarMapa();
        });

        carregarMapa();
        setInterval(() => {
            if (document.visibilityState === 'visible') carregarMapa();
        }, 15000);
    })();
}
