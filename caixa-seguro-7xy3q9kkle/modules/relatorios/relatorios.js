class Relatorios {
    constructor() {
        this.graficoVendas = null;
        this.graficoCategorias = null;
        this.graficoMensal = null;
        this.graficoRelatorio = null;
        this.init();
    }

    init() {
        this.inicializarGraficos();
        this.atualizarTemaGraficos(document.documentElement.classList.contains('dark-theme'));
        document.addEventListener('site-theme-changed', (event) => {
            this.atualizarTemaGraficos(event.detail.dark);
        });
        document.addEventListener('click', (event) => {
            const menu = document.getElementById('menu-exportar-relatorio');
            const button = document.getElementById('btn-exportar-relatorio');
            if (menu && button && !menu.parentElement.contains(event.target)) {
                menu.hidden = true;
                button.setAttribute('aria-expanded', 'false');
            }
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                const menu = document.getElementById('menu-exportar-relatorio');
                const button = document.getElementById('btn-exportar-relatorio');
                if (menu && button) {
                    menu.hidden = true;
                    button.setAttribute('aria-expanded', 'false');
                }
            }
        });
        this.carregarDadosIniciais();
    }

    atualizarTemaGraficos(dark) {
        const textColor = dark ? '#cbd5e1' : '#64748b';
        const gridColor = dark ? 'rgba(148, 163, 184, 0.18)' : 'rgba(100, 116, 139, 0.15)';

        [this.graficoVendas, this.graficoCategorias, this.graficoMensal, this.graficoRelatorio].filter(Boolean).forEach((grafico) => {
            grafico.options.color = textColor;
            if (grafico.options.plugins.legend) {
                grafico.options.plugins.legend.labels.color = textColor;
            }
            if (grafico.options.plugins.title) {
                grafico.options.plugins.title.color = textColor;
            }
            Object.values(grafico.options.scales || {}).forEach((escala) => {
                escala.ticks.color = textColor;
                escala.grid.color = gridColor;
            });
            grafico.update('none');
        });
    }

    inicializarGraficos() {
        const ctxVendas = document.getElementById('grafico-vendas');
        const ctxCategorias = document.getElementById('grafico-categorias');
        const ctxMensal = document.getElementById('grafico-mensal');

        if (ctxVendas) {
            this.graficoVendas = new Chart(ctxVendas.getContext('2d'), {
                type: 'line',
                data: {
                    labels: [],
                    datasets: [{
                        label: 'Vendas (R$)',
                        data: [],
                        borderColor: '#3498db',
                        backgroundColor: 'rgba(52, 152, 219, 0.1)',
                        tension: 0.4,
                        fill: true
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        title: {
                            display: true,
                            text: 'Vendas dos Últimos 7 Dias'
                        }
                    }
                }
            });
        }

        if (ctxCategorias) {
            this.graficoCategorias = new Chart(ctxCategorias.getContext('2d'), {
                type: 'doughnut',
                data: {
                    labels: [],
                    datasets: [{
                        data: [],
                        backgroundColor: [
                            '#3498db', '#2ecc71', '#e74c3c', '#f39c12', 
                            '#9b59b6', '#1abc9c', '#d35400', '#34495e'
                        ]
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false
                }
            });
        }

        if (ctxMensal) {
            this.graficoMensal = new Chart(ctxMensal.getContext('2d'), {
                type: 'bar',
                data: {
                    labels: [],
                    datasets: [{
                        label: 'Vendas Mensais (R$)',
                        data: [],
                        backgroundColor: 'rgba(52, 152, 219, 0.8)',
                        borderColor: '#3498db',
                        borderWidth: 1
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        title: {
                            display: true,
                            text: 'Vendas por Mês'
                        }
                    }
                }
            });
        }
    }

    async carregarDadosIniciais() {
        await this.carregarVendasUltimos7Dias();
        await this.carregarTopCategorias();
        await this.carregarVendasMensais();
    }

    async carregarVendasUltimos7Dias() {
        try {
            const response = await fetch('../../api/relatorio_vendas_7dias.php');
            const dados = await response.json();

            if (dados.success && this.graficoVendas) {
                this.graficoVendas.data.labels = dados.labels;
                this.graficoVendas.data.datasets[0].data = dados.valores;
                this.graficoVendas.update();
            }
        } catch (error) {
            console.error('Erro ao carregar vendas:', error);
        }
    }

    async carregarTopCategorias() {
        try {
            const response = await fetch('../../api/relatorio_top_categorias.php');
            const dados = await response.json();

            if (dados.success && this.graficoCategorias) {
                this.graficoCategorias.data.labels = dados.labels;
                this.graficoCategorias.data.datasets[0].data = dados.valores;
                this.graficoCategorias.update();
            }
        } catch (error) {
            console.error('Erro ao carregar categorias:', error);
        }
    }

    async carregarVendasMensais() {
        try {
            const response = await fetch('../../api/relatorio_vendas_mensais.php');
            const dados = await response.json();

            if (dados.success && this.graficoMensal) {
                this.graficoMensal.data.labels = dados.grafico.labels;
                this.graficoMensal.data.datasets[0].data = dados.grafico.valores;
                this.graficoMensal.update();
            }
        } catch (error) {
            console.error('Erro ao carregar vendas mensais:', error);
        }
    }

    async gerarRelatorio() {
        const dataInicio = document.getElementById('data-inicio').value;
        const dataFim = document.getElementById('data-fim').value;
        const tipoRelatorio = document.getElementById('tipo-relatorio').value;
        const exportButton = document.getElementById('btn-exportar-relatorio');

        if (!dataInicio || !dataFim || dataInicio > dataFim) {
            alert('Informe um período válido, com data inicial menor ou igual à final.');
            return;
        }

        if (exportButton) {
            exportButton.disabled = true;
        }

        try {
            const response = await fetch('../../api/gerar_relatorio.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    data_inicio: dataInicio,
                    data_fim: dataFim,
                    tipo_relatorio: tipoRelatorio
                })
            });
            const resultado = await response.json();

            if (!response.ok || !resultado.success) {
                throw new Error(resultado.message || 'Não foi possível gerar o relatório.');
            }

            this.exibirResultados(resultado);
        } catch (error) {
            console.error('Erro ao gerar relatório:', error);
            alert('Erro ao gerar relatório: ' + error.message);
        }
    }

    escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, (character) => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        })[character]);
    }

    formatarValorRelatorio(value, type) {
        if (value === null || value === undefined || value === '') {
            return '—';
        }
        if (type === 'moeda') {
            return this.formatarMoeda(value);
        }
        if (type === 'percentual') {
            return `${new Intl.NumberFormat('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(Number(value) || 0)}%`;
        }
        if (type === 'numero' && Number.isFinite(Number(value))) {
            return new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 2 }).format(Number(value));
        }
        if (type === 'data') {
            const dateValue = String(value);
            const dateOnly = /^\d{4}-\d{2}-\d{2}$/.test(dateValue);
            const date = new Date(dateOnly ? `${dateValue}T00:00:00` : dateValue.replace(' ', 'T'));
            if (!Number.isNaN(date.getTime())) {
                return date.toLocaleString('pt-BR', dateOnly ? { dateStyle: 'short' } : undefined);
            }
        }
        return this.escapeHtml(value);
    }

    exibirResultados(payload) {
        const container = document.querySelector('.resultados-relatorio');
        const columns = Array.isArray(payload.colunas) ? payload.colunas : [];
        const rows = Array.isArray(payload.linhas) ? payload.linhas : [];
        const totals = payload.totais || {};
        const reportType = document.getElementById('tipo-relatorio')?.value || '';
        const reportTitle = document.querySelector('#tipo-relatorio option:checked')?.textContent.trim() || 'Relatório';

        if (!container || columns.length === 0) {
            throw new Error('O relatório retornou um formato inválido.');
        }

        if (this.graficoRelatorio) {
            this.graficoRelatorio.destroy();
            this.graficoRelatorio = null;
        }

        const headers = columns.map((column) =>
            `<th scope="col" class="${['moeda', 'numero', 'percentual'].includes(column.tipo) ? 'valor-numerico' : ''}">${this.escapeHtml(column.titulo)}</th>`
        ).join('');
        const body = rows.length
            ? rows.map((row) => `<tr>${columns.map((column) => {
                const rawValue = row[column.chave];
                const value = this.formatarValorRelatorio(rawValue, column.tipo);
                if (column.tipo === 'percentual') {
                    const numericValue = Number(rawValue) || 0;
                    const badgeClass = numericValue >= 100 ? 'badge-positivo' : (numericValue > 0 ? 'badge-alerta' : 'badge-negativo');
                    return `<td class="valor-numerico"><span class="status-badge ${badgeClass}">${value}</span></td>`;
                }
                if (column.tipo === 'status') {
                    const normalized = String(rawValue ?? '').toLocaleLowerCase('pt-BR');
                    const badgeClass = /atingida|estrela|positivo|fechado|conclu[ií]do/.test(normalized)
                        ? 'badge-positivo'
                        : (/abaixo|cão|perda|cancel|alerta/.test(normalized) ? 'badge-negativo' : 'badge-alerta');
                    return `<td><span class="status-badge ${badgeClass}">${value}</span></td>`;
                }
                return `<td class="${['moeda', 'numero'].includes(column.tipo) ? 'valor-numerico' : ''}">${value}</td>`;
            }).join('')}</tr>`).join('')
            : `<tr><td class="sem-dados-cell" colspan="${columns.length}">Nenhum dado encontrado no período selecionado.</td></tr>`;

        const footer = `<tr>${columns.map((column, index) => {
            const rawValue = totals[column.chave];
            if (index === 0 && (rawValue === undefined || rawValue === null || rawValue === '')) {
                return '<th scope="row">Total Geral</th>';
            }
            if (rawValue === undefined || rawValue === null || rawValue === '') {
                return '<td></td>';
            }
            const value = this.formatarValorRelatorio(rawValue, column.tipo);
            return `<td class="${['moeda', 'numero', 'percentual'].includes(column.tipo) ? 'valor-numerico' : ''}">${value}</td>`;
        }).join('')}</tr>`;

        container.innerHTML = `
            <h3>${this.escapeHtml(reportTitle)}</h3>
            ${typeof payload.descricao === 'string' ? `<p class="text-muted">${this.escapeHtml(payload.descricao)}</p>` : ''}
            ${this.criarVisualizacaoRelatorio(reportType, rows)}
            <div class="table-responsive">
                <table class="table table-relatorio-gerencial">
                    <thead><tr>${headers}</tr></thead>
                    <tbody>${body}</tbody>
                    <tfoot>${footer}</tfoot>
                </table>
            </div>`;

        const canvas = container.querySelector('#grafico-relatorio-gerado');
        if (canvas) {
            const configuracao = this.configurarGraficoRelatorio(reportType, rows);
            if (configuracao) {
                this.graficoRelatorio = new Chart(canvas.getContext('2d'), configuracao);
                this.atualizarTemaGraficos(document.documentElement.classList.contains('dark-theme'));
            }
        }

        const exportButton = document.getElementById('btn-exportar-relatorio');
        const exportMenu = document.getElementById('menu-exportar-relatorio');
        if (exportButton) {
            exportButton.disabled = rows.length === 0;
            exportButton.setAttribute('aria-expanded', 'false');
        }
        if (exportMenu) {
            exportMenu.hidden = true;
        }
    }

    criarVisualizacaoRelatorio(tipo, rows) {
        const tiposVisuais = ['engenharia_cardapio', 'giro_mesas_horarios', 'desempenho_garcons', 'metas_vendas'];
        if (!tiposVisuais.includes(tipo)) {
            return '';
        }

        const hasChartData = tipo === 'engenharia_cardapio'
            ? rows.some((row) => row.custo_unitario !== null && row.custo_unitario !== undefined && Number.isFinite(Number(row.margem_unitaria)))
            : rows.length > 0;
        if (!hasChartData) {
            return '<p class="relatorio-grafico-vazio">Não há dados suficientes para exibir o gráfico neste período.</p>';
        }

        const titles = {
            engenharia_cardapio: 'Matriz de rentabilidade por produto',
            giro_mesas_horarios: 'Comandas e ticket médio por horário',
            desempenho_garcons: 'Faturamento por garçom',
            metas_vendas: 'Meta estabelecida x faturamento realizado'
        };
        return `
            <section class="relatorio-grafico" aria-label="Visualização gráfica do relatório">
                <h4>${titles[tipo]}</h4>
                <div class="relatorio-grafico-canvas">
                    <canvas id="grafico-relatorio-gerado" role="img" aria-label="Gráfico do relatório selecionado"></canvas>
                </div>
            </section>`;
    }

    configurarGraficoRelatorio(tipo, rows) {
        const moeda = (value) => this.formatarMoeda(value);
        const numero = (value) => new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 }).format(value);
        const baseOptions = {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { position: 'bottom' }
            }
        };

        if (tipo === 'metas_vendas') {
            return {
                type: 'bar',
                data: {
                    labels: rows.map((row) => row.titulo),
                    datasets: [
                        {
                            label: 'Meta estabelecida',
                            data: rows.map((row) => Number(row.valor_alvo) || 0),
                            backgroundColor: 'rgba(100, 116, 139, 0.7)',
                            borderRadius: 5
                        },
                        {
                            label: 'Faturamento realizado',
                            data: rows.map((row) => Number(row.faturamento_realizado) || 0),
                            backgroundColor: 'rgba(234, 88, 12, 0.8)',
                            borderRadius: 5
                        }
                    ]
                },
                options: {
                    ...baseOptions,
                    indexAxis: 'y',
                    scales: {
                        x: {
                            beginAtZero: true,
                            ticks: { callback: (value) => moeda(value) }
                        }
                    },
                    plugins: {
                        ...baseOptions.plugins,
                        tooltip: {
                            callbacks: {
                                label: (context) => `${context.dataset.label}: ${moeda(context.raw)}`,
                                afterLabel: (context) => context.datasetIndex === 1
                                    ? `Atingimento: ${numero(Number(rows[context.dataIndex].atingimento) || 0)}%`
                                    : ''
                            }
                        }
                    }
                }
            };
        }

        if (tipo === 'engenharia_cardapio') {
            const validRows = rows.filter((row) =>
                row.custo_unitario !== null
                && row.custo_unitario !== undefined
                && Number.isFinite(Number(row.margem_unitaria))
            );
            if (validRows.length === 0) {
                return null;
            }

            const maxProfit = Math.max(0, ...validRows.map((row) => Number(row.lucro_bruto) || 0));
            const quantities = validRows.map((row) => Number(row.quantidade) || 0);
            const margins = validRows.map((row) => Number(row.margem_unitaria) || 0);
            const minQuantity = Math.min(...quantities);
            const maxQuantity = Math.max(...quantities);
            const minMargin = Math.min(...margins);
            const maxMargin = Math.max(...margins);
            const averageQuantity = quantities.reduce((total, value) => total + value, 0) / validRows.length;
            const averageMargin = margins.reduce((total, value) => total + value, 0) / validRows.length;
            const classifications = [
                { label: 'Estrela', color: '#16a34a' },
                { label: 'Burro de Carga', color: '#2563eb' },
                { label: 'Quebra-Cabeça', color: '#d97706' },
                { label: 'Cão', color: '#dc2626' },
                { label: 'Sem base comparativa', color: '#64748b' }
            ];
            const datasets = classifications.map(({ label, color }) => ({
                label,
                backgroundColor: `${color}b3`,
                borderColor: color,
                data: validRows
                    .filter((row) => row.classificacao === label)
                    .map((row) => {
                        const lucro = Number(row.lucro_bruto) || 0;
                        return {
                            x: Number(row.quantidade) || 0,
                            y: Number(row.margem_unitaria) || 0,
                            r: maxProfit > 0 ? 5 + 13 * Math.sqrt(Math.max(0, lucro) / maxProfit) : 7,
                            produto: row.produto,
                            lucro
                        };
                    })
            }));
            if (validRows.length > 1) {
                datasets.push({
                    type: 'line',
                    label: 'Volume médio',
                    data: [{ x: averageQuantity, y: minMargin }, { x: averageQuantity, y: maxMargin }],
                    borderColor: '#475569',
                    borderDash: [6, 4],
                    borderWidth: 1.5,
                    pointRadius: 0
                }, {
                    type: 'line',
                    label: 'Margem média',
                    data: [{ x: minQuantity, y: averageMargin }, { x: maxQuantity, y: averageMargin }],
                    borderColor: '#94a3b8',
                    borderDash: [6, 4],
                    borderWidth: 1.5,
                    pointRadius: 0
                });
            }
            return {
                type: 'bubble',
                data: { datasets: datasets.filter((dataset) => dataset.data.length > 0) },
                options: {
                    ...baseOptions,
                    scales: {
                        x: {
                            title: { display: true, text: 'Volume vendido' },
                            beginAtZero: true
                        },
                        y: {
                            title: { display: true, text: 'Margem bruta unitária estimada (R$)' },
                            ticks: { callback: (value) => moeda(value) }
                        }
                    },
                    plugins: {
                        ...baseOptions.plugins,
                        tooltip: {
                            callbacks: {
                                label: (context) => {
                                    const point = context.raw;
                                    return `${point.produto}: ${numero(point.x)} un. | Margem: ${moeda(point.y)} | Lucro estimado: ${moeda(point.lucro)}`;
                                }
                            }
                        }
                    }
                }
            };
        }

        if (tipo === 'giro_mesas_horarios') {
            const horarios = new Map();
            rows.forEach((row) => {
                const hora = String(row.faixa_horaria || '');
                const item = horarios.get(hora) || { comandas: 0, faturamento: 0 };
                item.comandas += Number(row.comandas_fechadas) || 0;
                item.faturamento += Number(row.faturamento) || 0;
                horarios.set(hora, item);
            });
            const labels = Array.from(horarios.keys()).sort();
            return {
                type: 'bar',
                data: {
                    labels,
                    datasets: [
                        {
                            label: 'Comandas fechadas',
                            data: labels.map((label) => horarios.get(label).comandas),
                            backgroundColor: 'rgba(37, 99, 235, 0.75)',
                            borderRadius: 5,
                            yAxisID: 'y'
                        },
                        {
                            type: 'line',
                            label: 'Ticket médio',
                            data: labels.map((label) => {
                                const item = horarios.get(label);
                                return item.comandas > 0 ? item.faturamento / item.comandas : 0;
                            }),
                            borderColor: '#ea580c',
                            backgroundColor: '#ea580c',
                            tension: 0.25,
                            yAxisID: 'yTicket'
                        }
                    ]
                },
                options: {
                    ...baseOptions,
                    scales: {
                        y: {
                            beginAtZero: true,
                            title: { display: true, text: 'Comandas' }
                        },
                        yTicket: {
                            beginAtZero: true,
                            position: 'right',
                            title: { display: true, text: 'Ticket médio (R$)' },
                            ticks: { callback: (value) => moeda(value) },
                            grid: { drawOnChartArea: false }
                        }
                    },
                    plugins: {
                        ...baseOptions.plugins,
                        tooltip: {
                            callbacks: {
                                label: (context) => context.dataset.yAxisID === 'yTicket'
                                    ? `${context.dataset.label}: ${moeda(context.raw)}`
                                    : `${context.dataset.label}: ${numero(context.raw)}`
                            }
                        }
                    }
                }
            };
        }

        if (tipo === 'desempenho_garcons') {
            const sortedRows = [...rows].sort((a, b) => (Number(b.faturamento) || 0) - (Number(a.faturamento) || 0));
            return {
                type: 'bar',
                data: {
                    labels: sortedRows.map((row) => row.garcom),
                    datasets: [{
                        label: 'Faturamento',
                        data: sortedRows.map((row) => Number(row.faturamento) || 0),
                        backgroundColor: 'rgba(22, 163, 74, 0.75)',
                        borderRadius: 5
                    }]
                },
                options: {
                    ...baseOptions,
                    indexAxis: 'y',
                    scales: {
                        x: {
                            beginAtZero: true,
                            ticks: { callback: (value) => moeda(value) }
                        }
                    },
                    plugins: {
                        ...baseOptions.plugins,
                        tooltip: {
                            callbacks: {
                                label: (context) => `Faturamento: ${moeda(context.raw)}`,
                                afterLabel: (context) => {
                                    const row = sortedRows[context.dataIndex];
                                    return `${numero(Number(row.comandas_atendidas) || 0)} comandas | Ticket médio: ${moeda(row.ticket_medio)}`;
                                }
                            }
                        }
                    }
                }
            };
        }

        return null;
    }

    criarTabelaVendas(dados) {
        if (!Array.isArray(dados) || dados.length === 0) {
            return '<div class="sem-dados">Nenhuma venda encontrada no período selecionado</div>';
        }

        let html = `<h3>Vendas por período</h3>
                   <div class="table-responsive">
                   <table class="table">
                   <thead>
                   <tr><th>Data</th><th>Comandas</th><th>Valor Total</th><th>Gorjetas</th><th>Ticket Médio</th></tr>
                   </thead><tbody>`;

        dados.forEach(item => {
            html += `<tr>
                    <td>${item.data || item.data_venda || item.periodo || item.mes_ano || 'N/A'}</td>
                    <td>${item.total_comandas || 0}</td>
                    <td>${this.formatarMoeda(item.valor_total || item.valor_total_vendas)}</td>
                    <td>${this.formatarMoeda(item.total_gorjetas)}</td>
                    <td>${this.formatarMoeda(item.ticket_medio)}</td>
                    </tr>`;
        });

        const totalVendas = dados.reduce((sum, item) => sum + parseFloat(item.valor_total || item.valor_total_vendas || 0), 0);
        const totalComandas = dados.reduce((sum, item) => sum + parseInt(item.total_comandas || 0), 0);

        html += `<tr class="total-row">
                <td><strong>Total</strong></td>
                <td><strong>${totalComandas}</strong></td>
                <td><strong>${this.formatarMoeda(totalVendas)}</strong></td>
                <td colspan="2"></td>
                </tr>`;
        html += `</tbody></table></div>`;
        return html;
    }

    criarTabelaProdutos(dados) {
        if (!Array.isArray(dados) || dados.length === 0) {
            return '<div class="sem-dados">Nenhum produto encontrado no período selecionado</div>';
        }

        let html = `<h3>Produtos mais vendidos</h3>
                   <div class="table-responsive">
                   <table class="table">
                   <thead>
                   <tr><th>Produto</th><th>Categoria</th><th>Quantidade Vendida</th><th>Valor Total</th><th>Preço Unitário</th></tr>
                   </thead><tbody>`;

        dados.forEach(item => {
            html += `<tr>
                    <td><strong>${item.produto_nome}</strong></td>
                    <td>${item.categoria_nome}</td>
                    <td>${item.total_vendido}</td>
                    <td>${this.formatarMoeda(item.valor_total)}</td>
                    <td>${this.formatarMoeda(item.preco_unitario)}</td>
                    </tr>`;
        });

        const totalQuantidade = dados.reduce((sum, item) => sum + parseInt(item.total_vendido || 0), 0);
        const totalValor = dados.reduce((sum, item) => sum + parseFloat(item.valor_total || 0), 0);

        html += `<tr class="total-row">
                <td colspan="2"><strong>Total</strong></td>
                <td><strong>${totalQuantidade}</strong></td>
                <td><strong>${this.formatarMoeda(totalValor)}</strong></td>
                <td></td>
                </tr>`;
        html += `</tbody></table></div>`;
        return html;
    }

    formatarMoeda(valor) {
        const numero = parseFloat(valor) || 0;
        return new Intl.NumberFormat('pt-BR', {
            style: 'currency',
            currency: 'BRL'
        }).format(numero);
    }

    exportarRelatorio(formato = 'csv') {
        const tabela = document.querySelector('.resultados-relatorio table');
        if (!tabela || !document.getElementById('btn-exportar-relatorio') || document.getElementById('btn-exportar-relatorio').disabled) {
            alert('Gere um relatório primeiro para exportar');
            return;
        }

        if (formato === 'pdf') {
            window.print();
            return;
        }

        const linhas = Array.from(tabela.querySelectorAll('tr')).map((linha) =>
            Array.from(linha.querySelectorAll('th, td')).map((celula) => {
                const valor = celula.innerText.replace(/\s+/g, ' ').trim();
                return `"${valor.replace(/"/g, '""')}"`;
            }).join(';')
        );
        const conteudo = `\uFEFF${linhas.join('\r\n')}`;
        const blob = new Blob([conteudo], { type: 'text/csv;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `relatorio-${new Date().toISOString().slice(0, 10)}.csv`;
        a.click();
        window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    }
    
    mostrarToast(mensagem, tipo = 'info') {
        // Criar toast simples
        const toast = document.createElement('div');
        toast.className = `alert alert-${tipo === 'error' ? 'danger' : tipo === 'success' ? 'success' : 'info'} position-fixed`;
        toast.style.cssText = 'top: 20px; right: 20px; z-index: 9999; min-width: 300px;';
        toast.innerHTML = `
            ${mensagem}
            <button type="button" class="btn-close" onclick="this.parentElement.remove()"></button>
        `;
        
        document.body.appendChild(toast);
        
        setTimeout(() => {
            if (toast.parentElement) {
                toast.remove();
            }
        }, 5000);
    }
}
// Inicializar relatórios
const relatorios = new Relatorios();

// REMOVA qualquer style antigo
const oldStyles = document.querySelectorAll('style[data-relatorios]');
oldStyles.forEach(style => style.remove());

// INJETE este novo CSS com alta prioridade
const style = document.createElement('style');
style.setAttribute('data-relatorios', 'true');
style.textContent = `
    /* CONTAINER PRINCIPAL */
    .analise-estoque-container {
        background: white !important;
        border-radius: 12px !important;
        box-shadow: 0 2px 20px rgba(0,0,0,0.1) !important;
        overflow: hidden !important;
        margin-bottom: 2rem !important;
    }

    .analise-header {
        background: linear-gradient(135deg, #2c3e50, #34495e) !important;
        color: white !important;
        padding: 1.5rem !important;
        border-bottom: none !important;
    }

    .analise-header h3 {
        margin: 0 !important;
        font-weight: 600 !important;
        color: white !important;
    }

    .periodo-info {
        background: rgba(255,255,255,0.1) !important;
        padding: 0.75rem 1rem !important;
        border-radius: 6px !important;
        margin-top: 0.5rem !important;
        font-size: 0.9rem !important;
        color: white !important;
    }

    /* CARDS DE TOTAIS */
    .totais-analise {
        display: grid !important;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)) !important;
        gap: 1rem !important;
        padding: 1.5rem !important;
        background: #f8f9fa !important;
    }

    .total-item {
        background: white !important;
        padding: 1.25rem !important;
        border-radius: 10px !important;
        display: flex !important;
        align-items: center !important;
        gap: 1rem !important;
        box-shadow: 0 2px 8px rgba(0,0,0,0.08) !important;
        border-left: 4px solid #3498db !important;
    }

    .total-item .total-icon {
        font-size: 1.5rem !important;
        color: #3498db !important;
    }

    .total-item .total-value {
        font-size: 1.5rem !important;
        font-weight: bold !important;
        color: #2c3e50 !important;
        line-height: 1.2 !important;
    }

    .total-item .total-value.alerta {
        color: #e74c3c !important;
    }

    .total-item .total-label {
        font-size: 0.85rem !important;
        color: #7f8c8d !important;
        margin-top: 0.25rem !important;
    }

    /* CABEÇALHOS DA TABELA - MAIS VISÍVEIS */
    .table-analise-estoque {
        margin: 0 !important;
        font-size: 0.85rem !important;
        width: 100% !important;
        border-collapse: collapse !important;
        background: white !important;
    }

    .analise-thead th {
        background: linear-gradient(135deg, #2c3e50, #34495e) !important;
        color: white !important;
        font-weight: 700 !important;
        border-bottom: 3px solid #1a2530 !important;
        padding: 1rem 0.75rem !important;
        text-align: center !important;
        vertical-align: middle !important;
        white-space: nowrap !important;
        font-size: 0.9rem !important;
        text-transform: none !important;
        letter-spacing: 0.5px !important;
    }

    .header-text {
        font-weight: 700 !important;
        color: white !important;
        text-shadow: 0 1px 2px rgba(0,0,0,0.3) !important;
        margin-left: 5px !important;
    }

    /* MELHOR CONTRASTE PARA OS ÍCONES */
    .analise-thead th i {
        color: #ecf0f1 !important;
        margin-right: 5px !important;
        font-size: 0.95rem !important;
    }

    /* CORES DAS COLUNAS - MANTENDO CONTRASTE */
    .positivo { 
        background: rgba(39, 174, 96, 0.1) !important; 
        border-left: 3px solid #27ae60 !important;
    }
    .negativo { 
        background: rgba(231, 76, 60, 0.1) !important;
        border-left: 3px solid #e74c3c !important;
    }
    .teorico { 
        background: rgba(52, 152, 219, 0.1) !important;
        border-left: 3px solid #3498db !important;
        font-weight: bold !important; 
    }
    .real { 
        background: rgba(44, 62, 80, 0.1) !important;
        border-left: 3px solid #2c3e50 !important;
    }
    .perda { 
        background: rgba(231, 76, 60, 0.15) !important;
        border-left: 3px solid #e74c3c !important;
    }
    .faturamento { 
        background: rgba(39, 174, 96, 0.1) !important;
        border-left: 3px solid #27ae60 !important;
    }

    /* CÉLULAS */
    .table-analise-estoque td {
        padding: 0.75rem !important;
        vertical-align: middle !important;
        text-align: center !important;
        border-color: #e9ecef !important;
        color: #2c3e50 !important;
        background: inherit !important;
        font-weight: 500 !important;
    }

    .produto-cell {
        text-align: left !important;
        font-weight: 600 !important;
    }

    .categoria-cell {
        text-align: center !important;
    }

    .numero-cell {
        font-family: 'Courier New', monospace !important;
        font-weight: 600 !important;
        text-align: center !important;
    }

    /* BADGES */
    .categoria-badge {
        background: #e3f2fd !important;
        color: #1976d2 !important;
        padding: 0.35rem 0.75rem !important;
        border-radius: 20px !important;
        font-size: 0.75rem !important;
        font-weight: 500 !important;
        border: none !important;
    }

    /* LINHAS COM DESTAQUE */
    .linha-com-perda {
        background: #fff5f5 !important;
        border-left: 4px solid #e74c3c !important;
    }

    .linha-com-perda:hover {
        background: #ffeaea !important;
        transform: translateY(-1px) !important;
        box-shadow: 0 2px 8px rgba(231, 76, 60, 0.2) !important;
    }

    .linha-sem-perda {
        background: #f8fff8 !important;
        border-left: 4px solid #27ae60 !important;
    }

    .linha-sem-perda:hover {
        background: #f0fff0 !important;
        transform: translateY(-1px) !important;
        box-shadow: 0 2px 8px rgba(39, 174, 96, 0.2) !important;
    }

    .destaque-perda {
        color: #e74c3c !important;
        font-weight: bold !important;
        background: #fff0f0 !important;
        border-radius: 4px !important;
        padding: 2px 6px !important;
    }

    /* FOOTER */
    .analise-footer {
        padding: 1.5rem !important;
        background: #f8f9fa !important;
        border-top: 1px solid #dee2e6 !important;
        display: flex !important;
        justify-content: space-between !important;
        align-items: center !important;
        flex-wrap: wrap !important;
        gap: 1rem !important;
    }

    .legenda-analise {
        display: flex !important;
        gap: 1.5rem !important;
        align-items: center !important;
    }

    .legenda-item {
        display: flex !important;
        align-items: center !important;
        gap: 0.5rem !important;
        font-size: 0.85rem !important;
        color: #6c757d !important;
    }

    .legenda-cor {
        width: 16px !important;
        height: 16px !important;
        border-radius: 3px !important;
    }

    .legenda-cor.perda {
        background: #fff5f5 !important;
        border: 2px solid #e74c3c !important;
    }

    .legenda-cor.sem-perda {
        background: #f0fff4 !important;
        border: 2px solid #27ae60 !important;
    }

    /* ESTILOS PARA ALERTAS DE PERDA */
    .alertas-header {
        display: flex !important;
        justify-content: space-between !important;
        align-items: center !important;
        margin-bottom: 1rem !important;
        padding-bottom: 0.5rem !important;
        border-bottom: 2px solid #e74c3c !important;
    }

    .alertas-actions {
        display: flex !important;
        gap: 0.5rem !important;
    }

    .alertas-content {
        transition: all 0.3s ease !important;
    }

    .alerta-item {
        display: flex !important;
        justify-content: space-between !important;
        align-items: center !important;
        padding: 1rem !important;
        margin-bottom: 0.5rem !important;
        border-radius: 8px !important;
        border-left: 4px solid #e74c3c !important;
    }

    .alerta-item.perda {
        background: #fff5f5 !important;
        border-left-color: #e74c3c !important;
    }

    .alerta-item.sucesso {
        background: #f0fff4 !important;
        border-left-color: #27ae60 !important;
        justify-content: center !important;
    }

    .alerta-info {
        flex: 1 !important;
    }

    @keyframes fadeOut {
        from { opacity: 1; transform: translateX(0); }
        to { opacity: 0; transform: translateX(100%); }
    }

    /* ESTILOS PARA FILTROS DE DATA */
    .filtros-data-container .card {
        border: 1px solid #dee2e6 !important;
        box-shadow: 0 2px 4px rgba(0,0,0,0.1) !important;
    }

    .filtros-data-container .card-header {
        background: linear-gradient(135deg, #667eea, #764ba2) !important;
        color: white !important;
        border-bottom: none !important;
    }

    .filtros-data-container .form-control {
        border: 1px solid #ced4da !important;
        border-radius: 6px !important;
        transition: border-color 0.15s ease-in-out, box-shadow 0.15s ease-in-out !important;
    }

    .filtros-data-container .form-control:focus {
        border-color: #667eea !important;
        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25) !important;
    }

    .filtros-data-container .btn-group .btn {
        border-radius: 6px !important;
    }

    .filtros-data-container .btn-group .btn:first-child {
        border-top-right-radius: 0 !important;
        border-bottom-right-radius: 0 !important;
    }

    .filtros-data-container .btn-group .btn:last-child {
        border-top-left-radius: 0 !important;
        border-bottom-left-radius: 0 !important;
    }

    /* RESPONSIVIDADE */
    @media (max-width: 1200px) {
        .table-analise-estoque {
            font-size: 0.8rem !important;
        }
        
        .analise-thead th {
            padding: 0.75rem 0.5rem !important;
            font-size: 0.85rem !important;
        }
        
        .header-text {
            font-size: 0.85rem !important;
        }

        .alertas-header {
            flex-direction: column !important;
            gap: 0.5rem !important;
        }

        .alerta-item {
            flex-direction: column !important;
            gap: 0.5rem !important;
            text-align: center !important;
        }

        .filtros-data-container .row {
            flex-direction: column !important;
        }

        .filtros-data-container .col-md-3 {
            margin-bottom: 1rem !important;
        }

        .filtros-data-container .btn-group {
            flex-direction: row !important;
        }
    }
`;
document.head.appendChild(style);

// Funções globais para os botões HTML
function gerarRelatorio() {
    relatorios.gerarRelatorio();
}

function alternarMenuExportacao(event) {
    const button = event.currentTarget;
    const menu = document.getElementById('menu-exportar-relatorio');
    if (!menu || button.disabled) {
        return;
    }

    menu.hidden = !menu.hidden;
    button.setAttribute('aria-expanded', String(!menu.hidden));
}

function exportarRelatorio(formato = 'csv') {
    const menu = document.getElementById('menu-exportar-relatorio');
    const button = document.getElementById('btn-exportar-relatorio');
    if (menu) {
        menu.hidden = true;
    }
    if (button) {
        button.setAttribute('aria-expanded', 'false');
    }
    relatorios.exportarRelatorio(formato);
}
