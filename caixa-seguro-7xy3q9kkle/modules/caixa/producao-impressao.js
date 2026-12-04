window.producaoImpressao = {
    async enfileirarSetor(apiUrl, csrfToken, comanda, setor, itens) {
        const jobIds = [];
        for (const tipo of ['preparo', 'cancelamento']) {
            const itemIds = itens.filter((item) => item.tipo === tipo).map((item) => item.id);
            if (!itemIds.length) continue;
            const response = await fetch(apiUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'enqueue',
                    comanda_id: comanda.id,
                    setor,
                    tipo,
                    item_ids: itemIds,
                    csrf_token: csrfToken
                })
            });
            const result = await response.json();
            if (!response.ok || result.success === false) {
                throw new Error(result.message || 'Não foi possível enviar o ticket para a fila de impressão.');
            }
            jobIds.push(result.job_id);
        }
        return jobIds;
    },

    imprimirSetor(apiUrl, csrfToken, comanda, setor, itens, aoConcluir) {
        const popup = window.open('', '_blank', 'width=480,height=640');
        if (!popup) {
            throw new Error('O navegador bloqueou a janela de impressão. Permita pop-ups para selecionar a impressora.');
        }

        const documento = popup.document;
        documento.title = `Ticket ${setor}`;
        const estilo = documento.createElement('style');
        estilo.textContent = '@page { size: 80mm auto; margin: 4mm; } body { font: 14px monospace; } h1, p { text-align: center; } hr { border: 0; border-top: 1px dashed #000; } .item { margin: 10px 0; }';
        documento.head.appendChild(estilo);
        const titulo = documento.createElement('h1');
        titulo.textContent = setor.toUpperCase();
        const detalhes = documento.createElement('p');
        detalhes.textContent = `Comanda #${comanda.id}${comanda.mesa_numero ? ` · Mesa ${comanda.mesa_numero}` : ''}${comanda.cliente_nome ? ` · ${comanda.cliente_nome}` : ''}`;
        const separador = documento.createElement('hr');
        const lista = documento.createElement('div');
        itens.forEach((item) => {
            const linha = documento.createElement('p');
            linha.className = 'item';
            linha.textContent = `${item.tipo === 'cancelamento' ? 'CANCELAR · ' : ''}${item.quantidade}x ${item.nome}`;
            lista.appendChild(linha);
        });
        documento.body.append(titulo, detalhes, separador, lista);

        popup.onafterprint = async () => {
            popup.onafterprint = null;
            if (!window.confirm(`A impressão do ticket de ${setor} foi concluída?`)) {
                popup.close();
                return;
            }
            try {
                for (const tipo of ['preparo', 'cancelamento']) {
                    const itemIds = itens.filter((item) => item.tipo === tipo).map((item) => item.id);
                    if (!itemIds.length) continue;
                    const response = await fetch(apiUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            comanda_id: comanda.id,
                            setor,
                            tipo,
                            item_ids: itemIds,
                            csrf_token: csrfToken
                        })
                    });
                    const result = await response.json();
                    if (!response.ok || result.success === false) {
                        throw new Error(result.message || 'Não foi possível marcar o ticket como impresso.');
                    }
                }
                if (aoConcluir) aoConcluir(null);
            } catch (error) {
                if (aoConcluir) aoConcluir(error);
            } finally {
                popup.close();
            }
        };
        documento.close();
        popup.focus();
        popup.print();
    }
};
