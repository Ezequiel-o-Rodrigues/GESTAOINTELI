(() => {
    const configElement = document.getElementById('deliveryStoreConfig');
    const cartItemsElement = document.getElementById('cartItems');
    const areaSelect = document.getElementById('deliveryArea');
    const form = document.getElementById('checkoutForm');
    const messageElement = document.getElementById('checkoutMessage');
    const submitButton = document.getElementById('submitOrder');
    if (!configElement || !cartItemsElement || !areaSelect || !form || !messageElement || !submitButton) return;

    let config;
    try {
        config = JSON.parse(configElement.textContent || '{}');
    } catch (error) {
        messageElement.textContent = 'Não foi possível carregar os dados da loja. Atualize a página.';
        submitButton.disabled = true;
        return;
    }

    const products = new Map((Array.isArray(config.products) ? config.products : []).map((product) => [Number(product.id), product]));
    const areas = new Map((Array.isArray(config.areas) ? config.areas : []).map((area) => [Number(area.id), area]));
    let cart = [];
    let localStorageAvailable = true;

    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;'
    })[character]);

    const formatMoney = (cents) => 'R$ ' + (Number(cents || 0) / 100).toLocaleString('pt-BR', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });

    const getProduct = (productId) => products.get(Number(productId));
    const getAddon = (product, addonId) => (product.adicionais || []).find((addon) => Number(addon.id) === Number(addonId));

    const lineUnitCents = (line) => {
        const product = getProduct(line.produto_id);
        if (!product) return 0;
        const addonCents = line.adicionais.reduce((sum, addonId) => {
            const addon = getAddon(product, addonId);
            return sum + (addon ? Number(addon.preco_centavos) : 0);
        }, 0);
        return Number(product.preco_centavos) + addonCents;
    };

    const getSubtotalCents = () => cart.reduce(
        (sum, line) => sum + lineUnitCents(line) * Number(line.quantidade),
        0
    );

    const getDeliveryFeeCents = () => {
        const area = areas.get(Number(areaSelect.value));
        return area ? Number(area.taxa_centavos) : 0;
    };

    const saveCart = () => {
        if (!localStorageAvailable) return;
        try {
            localStorage.setItem('delivery_cart_v1', JSON.stringify(cart));
        } catch (error) {
            localStorageAvailable = false;
            messageElement.textContent = 'O carrinho não pôde ser salvo neste navegador, mas você ainda pode continuar o pedido nesta página.';
        }
    };

    const normalizeSavedCart = (saved) => {
        if (!Array.isArray(saved)) return [];
        return saved.reduce((normalized, line) => {
            const productId = Number(line.produto_id);
            const product = getProduct(productId);
            const quantity = Number(line.quantidade);
            if (!product || !Number.isInteger(quantity) || quantity < 1 || quantity > 20) return normalized;
            const addonIds = Array.isArray(line.adicionais)
                ? Array.from(new Set(line.adicionais.map(Number).filter((id) => getAddon(product, id))))
                : [];
            normalized.push({
                id: String(line.id || `${productId}-${normalized.length}`),
                produto_id: productId,
                quantidade: quantity,
                adicionais: addonIds,
                observacoes: typeof line.observacoes === 'string' ? line.observacoes.slice(0, 300) : ''
            });
            return normalized;
        }, []);
    };

    try {
        const savedCart = localStorage.getItem('delivery_cart_v1');
        if (savedCart) cart = normalizeSavedCart(JSON.parse(savedCart));
    } catch (error) {
        localStorageAvailable = false;
        messageElement.textContent = 'Não foi possível recuperar o carrinho salvo; você pode montar um novo pedido.';
    }

    const renderCart = () => {
        if (!cart.length) {
            cartItemsElement.innerHTML = '<p class="store-cart-empty">Seu carrinho está vazio.</p>';
        } else {
            cartItemsElement.innerHTML = cart.map((line) => {
                const product = getProduct(line.produto_id);
                if (!product) return '';
                const addons = line.adicionais
                    .map((addonId) => getAddon(product, addonId))
                    .filter(Boolean);
                const lineTotal = lineUnitCents(line) * line.quantidade;
                const addonSummary = addons.length
                    ? `<p class="store-cart-addons">${addons.map((addon) => escapeHtml(addon.nome)).join(', ')}</p>`
                    : '';
                return `<article class="store-cart-line" data-line-id="${escapeHtml(line.id)}">
                    <div class="store-cart-line-heading">
                        <div>
                            <h3>${escapeHtml(product.nome)}</h3>
                            ${addonSummary}
                            <strong>${formatMoney(lineTotal)}</strong>
                        </div>
                        <button class="store-remove-line" type="button" data-remove-line="${escapeHtml(line.id)}" aria-label="Remover ${escapeHtml(product.nome)} do carrinho">&times;</button>
                    </div>
                    <div class="store-cart-line-controls">
                        <div class="store-quantity-control" aria-label="Quantidade">
                            <button type="button" data-quantity-change="-1" data-line-id="${escapeHtml(line.id)}" aria-label="Diminuir quantidade">−</button>
                            <span>${line.quantidade}</span>
                            <button type="button" data-quantity-change="1" data-line-id="${escapeHtml(line.id)}" aria-label="Aumentar quantidade">+</button>
                        </div>
                    </div>
                    <label class="store-item-note-label" for="note-${escapeHtml(line.id)}">Observação do item (opcional)</label>
                    <textarea id="note-${escapeHtml(line.id)}" data-note-line="${escapeHtml(line.id)}" maxlength="300" rows="2">${escapeHtml(line.observacoes)}</textarea>
                </article>`;
            }).join('');
        }

        const subtotalCents = getSubtotalCents();
        const feeCents = getDeliveryFeeCents();
        const selectedArea = areas.has(Number(areaSelect.value));
        document.getElementById('cartSubtotal').textContent = formatMoney(subtotalCents);
        document.getElementById('cartDeliveryFee').textContent = selectedArea ? formatMoney(feeCents) : 'Selecione o bairro';
        document.getElementById('cartTotal').textContent = formatMoney(subtotalCents + (selectedArea ? feeCents : 0));
        submitButton.disabled = submitButton.dataset.checkoutReady !== '1' || !cart.length || !selectedArea;
        saveCart();
    };

    document.querySelectorAll('[data-add-product]').forEach((button) => {
        button.addEventListener('click', () => {
            const productId = Number(button.dataset.addProduct);
            const product = getProduct(productId);
            const productCard = button.closest('.store-product');
            if (!product || !productCard) return;
            const addonIds = Array.from(productCard.querySelectorAll('.store-addon:checked'))
                .map((checkbox) => Number(checkbox.value))
                .sort((left, right) => left - right);
            const lineKey = `${productId}:${addonIds.join(',')}`;
            const currentLine = cart.find((line) => `${line.produto_id}:${line.adicionais.join(',')}` === lineKey);
            if (currentLine) {
                currentLine.quantidade = Math.min(20, currentLine.quantidade + 1);
            } else {
                cart.push({
                    id: `${Date.now()}-${Math.random().toString(16).slice(2)}`,
                    produto_id: productId,
                    quantidade: 1,
                    adicionais: addonIds,
                    observacoes: ''
                });
            }
            productCard.querySelectorAll('.store-addon').forEach((checkbox) => {
                checkbox.checked = false;
            });
            renderCart();
        });
    });

    cartItemsElement.addEventListener('click', (event) => {
        const removeButton = event.target.closest('[data-remove-line]');
        if (removeButton) {
            cart = cart.filter((line) => line.id !== removeButton.dataset.removeLine);
            renderCart();
            return;
        }

        const quantityButton = event.target.closest('[data-quantity-change]');
        if (!quantityButton) return;
        const line = cart.find((item) => item.id === quantityButton.dataset.lineId);
        if (!line) return;
        const change = Number(quantityButton.dataset.quantityChange);
        const nextQuantity = line.quantidade + change;
        if (nextQuantity < 1) {
            cart = cart.filter((item) => item.id !== line.id);
        } else if (nextQuantity <= 20) {
            line.quantidade = nextQuantity;
        }
        renderCart();
    });

    cartItemsElement.addEventListener('input', (event) => {
        const noteField = event.target.closest('[data-note-line]');
        if (!noteField) return;
        const line = cart.find((item) => item.id === noteField.dataset.noteLine);
        if (line) {
            line.observacoes = noteField.value.slice(0, 300);
            saveCart();
        }
    });

    areaSelect.addEventListener('change', renderCart);
    document.getElementById('paymentMethod').addEventListener('change', (event) => {
        document.getElementById('changeField').hidden = event.target.value !== 'dinheiro';
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!cart.length || submitButton.disabled) return;

        const fields = new FormData(form);
        const payload = {
            csrf_token: config.csrfToken,
            idempotency_key: config.idempotencyKey,
            cliente_nome: fields.get('cliente_nome'),
            cliente_telefone: fields.get('cliente_telefone'),
            aceita_atualizacoes_whatsapp: fields.get('aceita_atualizacoes_whatsapp') === '1',
            endereco_logradouro: fields.get('endereco_logradouro'),
            endereco_numero: fields.get('endereco_numero'),
            endereco_complemento: fields.get('endereco_complemento'),
            endereco_referencia: fields.get('endereco_referencia'),
            delivery_area_id: fields.get('delivery_area_id'),
            forma_pagamento: fields.get('forma_pagamento'),
            troco_para: fields.get('troco_para'),
            observacoes: fields.get('observacoes'),
            itens: cart.map((line) => ({
                produto_id: line.produto_id,
                quantidade: line.quantidade,
                adicionais: line.adicionais,
                observacoes: line.observacoes
            }))
        };

        let whatsappWindow = null;
        try {
            whatsappWindow = window.open('about:blank', '_blank');
            submitButton.disabled = true;
            submitButton.textContent = 'Registrando pedido...';
            messageElement.textContent = 'Registrando seu pedido com segurança.';

            const response = await fetch(config.createOrderUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const result = await response.json();
            if (!response.ok || !result.success || !result.whatsapp_url) {
                throw new Error(result.message || 'Não foi possível registrar o pedido.');
            }

            try {
                localStorage.removeItem('delivery_cart_v1');
            } catch (storageError) {
                localStorageAvailable = false;
            }
            messageElement.textContent = `Pedido ${result.protocolo} registrado. Abrindo o WhatsApp para enviar os detalhes ao restaurante.`;
            if (whatsappWindow && !whatsappWindow.closed) {
                whatsappWindow.opener = null;
                whatsappWindow.location.href = result.whatsapp_url;
            } else {
                window.location.assign(result.whatsapp_url);
            }
        } catch (error) {
            if (whatsappWindow && !whatsappWindow.closed) whatsappWindow.close();
            messageElement.textContent = error.message || 'Não foi possível registrar o pedido. Tente novamente.';
            submitButton.disabled = false;
            submitButton.textContent = 'Finalizar e abrir WhatsApp';
        }
    });

    document.getElementById('changeField').hidden = document.getElementById('paymentMethod').value !== 'dinheiro';
    renderCart();
})();
