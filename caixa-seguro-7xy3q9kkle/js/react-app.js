(() => {
    const root = document.getElementById('react-app');
    const navRoot = document.getElementById('mainNavRoot');
    if (!root && !navRoot) return;
    if (!window.React || !window.ReactDOM) {
        console.error('A interface React não pôde iniciar porque React não foi carregado.');
        [root, navRoot].filter(Boolean).forEach((element) => {
            element.textContent = 'A interface não pôde ser carregada. Atualize a página.';
        });
        return;
    }

    const h = React.createElement;

    function NavigationApp() {
        const role = navRoot.dataset.role;
        const links = [
            { key: 'home', title: 'Início', icon: 'bi-speedometer2', href: navRoot.dataset.homeUrl, active: navRoot.dataset.homeActive === 'true' },
            role === 'admin' && { key: 'menu', title: 'Cardápio', icon: 'bi-journal-text', href: navRoot.dataset.menuUrl, active: navRoot.dataset.activeModule === 'menu' },
            (role === 'admin' || role === 'caixa') && { key: 'caixa', title: 'Caixa', icon: 'bi-cash-stack', href: navRoot.dataset.cashUrl, active: navRoot.dataset.activeModule === 'caixa' },
            (role === 'admin' || role === 'estoque') && { key: 'estoque', title: 'Estoque', icon: 'bi-box-seam', href: navRoot.dataset.stockUrl, active: navRoot.dataset.activeModule === 'estoque' },
            ['admin', 'caixa', 'estoque'].includes(role) && { key: 'relatorios', title: 'Relatórios', icon: 'bi-bar-chart-line', href: navRoot.dataset.reportsUrl, active: navRoot.dataset.activeModule === 'relatorios' },
            role === 'admin' && { key: 'admin', title: 'Admin', icon: 'bi-gear', href: navRoot.dataset.adminUrl, active: navRoot.dataset.activeModule === 'admin' },
            (role === 'admin' || role === 'rh') && { key: 'rh', title: 'RH', icon: 'bi-person-vcard', href: navRoot.dataset.rhUrl, active: navRoot.dataset.activeModule === 'rh' },
            { key: 'ajuda', title: 'Ajuda', icon: 'bi-question-circle', href: navRoot.dataset.helpUrl, active: navRoot.dataset.activeModule === 'ajuda' },
        ].filter(Boolean);

        return h(React.Fragment, null, ...links.map((link) => h('a', {
            key: link.key,
            href: link.href,
            'aria-current': link.active ? 'page' : undefined,
            className: `dashboard-nav-link${link.active ? ' dashboard-nav-link--active' : ''}`
        },
            h('i', { className: `bi ${link.icon}`, 'aria-hidden': 'true' }),
            h('span', null, link.title)
        )));
    }

    function LoginApp() {
        const [submitting, setSubmitting] = React.useState(false);
        const error = root.dataset.error;
        const notice = root.dataset.notice;
        const email = root.dataset.email;
        const cardapio = root.dataset.cardapio === 'true';

        return h('main', { className: 'login-page' },
            h('section', { className: 'login-card', 'aria-label': 'Entrar no Ezy Tables' },
                h('div', { className: 'login-brand' },
                    h('img', {
                        className: 'login-brand-logo',
                        src: root.dataset.logoUrl,
                        alt: 'Ezy Tables by EzzeDev’s'
                    }),
                    h('p', null, 'Acesse sua operação com segurança.')
                ),
                h('div', { className: 'login-content' },
                    error && h('div', { className: 'login-alert login-alert--error', role: 'alert' }, error),
                    notice && h('div', { className: 'login-alert', role: 'status' }, notice),
                    h('form', {
                        method: 'post',
                        action: window.location.pathname + window.location.search,
                        onSubmit: () => setSubmitting(true)
                    },
                        cardapio && h('input', { type: 'hidden', name: 'destino', value: 'cardapio' }),
                        h('label', { className: 'login-label', htmlFor: 'email' }, 'E-mail cadastrado'),
                        h('input', {
                            className: 'login-input',
                            type: 'email',
                            id: 'email',
                            name: 'email',
                            required: true,
                            autoComplete: 'username',
                            autoFocus: true,
                            defaultValue: email,
                            placeholder: 'voce@exemplo.com'
                        }),
                        h('label', { className: 'login-label', htmlFor: 'senha' }, 'Senha'),
                        h('input', {
                            className: 'login-input',
                            type: 'password',
                            id: 'senha',
                            name: 'senha',
                            required: true,
                            autoComplete: 'current-password',
                            placeholder: 'Digite sua senha'
                        }),
                        h('button', { className: 'login-submit', type: 'submit', disabled: submitting },
                            submitting ? 'Entrando...' : 'Entrar'
                        )
                    ),
                    h('p', { className: 'login-help' }, 'Para recuperar sua senha, entre em contato com o suporte.')
                )
            )
        );
    }

    function DashboardApp() {
        const role = root.dataset.role;
        const firstName = root.dataset.firstName || 'equipe';
        const roleLabels = { admin: 'Administrador', rh: 'Recursos Humanos', caixa: 'Operador de caixa', estoque: 'Operador de estoque', garcom: 'Garçom' };
        const modules = [
            { key: 'caixa', title: 'Frente de caixa', description: 'Abra comandas, registre itens e conclua vendas.', href: root.dataset.cashUrl, accent: 'orange', icon: 'bi-cash-stack' },
            { key: 'estoque', title: 'Controle de estoque', description: 'Acompanhe produtos, entradas e inventários.', href: root.dataset.stockUrl, accent: 'amber', icon: 'bi-box-seam' },
            { key: 'relatorios', title: 'Relatórios', description: 'Consulte vendas, desempenho e indicadores.', href: root.dataset.reportsUrl, accent: 'blue', icon: 'bi-bar-chart-line' },
            { key: 'admin', title: 'Administração', description: 'Gerencie usuários, garçons e configurações.', href: root.dataset.adminUrl, accent: 'violet', icon: 'bi-gear' },
            { key: 'rh', title: 'Recursos Humanos', description: 'Gerencie funcionários, metas e folha de pagamentos.', href: root.dataset.rhUrl, accent: 'blue', icon: 'bi-person-vcard' },
            { key: 'cardapio', title: 'Cardápio público', description: 'Atualize os itens exibidos aos clientes.', href: root.dataset.menuUrl, accent: 'green', icon: 'bi-journal-text' },
        ].filter((module) => module.key === 'cardapio'
            ? role === 'admin'
            : role === 'rh'
                ? module.key === 'rh'
            : role === 'garcom'
                ? false
            : role === 'admin' || (role === 'caixa' && ['caixa', 'relatorios'].includes(module.key))
                || (role === 'estoque' && ['estoque', 'relatorios'].includes(module.key)));

        return h('main', { className: 'dashboard-page' },
            h('section', { className: 'dashboard-welcome' },
                h('div', null,
                    h('p', { className: 'dashboard-eyebrow' }, roleLabels[role] || 'Sistema operacional'),
                    h('h1', null, `Olá, ${firstName}`),
                    h('p', null, 'Escolha um módulo para continuar.')
                )
            ),
            h('section', { className: 'module-grid', 'aria-label': 'Módulos disponíveis' },
                ...modules.map((module) => h('a', {
                    key: module.key,
                    className: `module-card module-card--${module.accent}`,
                    href: module.href
                },
                    h('span', { className: 'module-card-icon', 'aria-hidden': 'true' },
                        h('i', { className: `bi ${module.icon}` })
                    ),
                    h('span', { className: 'module-card-kicker' }, 'MÓDULO'),
                    h('h2', null, module.title),
                    h('p', null, module.description),
                    h('span', { className: 'module-card-action' }, 'Acessar módulo')
                ))
            )
        );
    }

    function CashHeaderApp() {
        const [darkMode, setDarkMode] = React.useState(document.body.classList.contains('dark-theme'));
        const [cashOperationsOpen, setCashOperationsOpen] = React.useState(false);
        const [navigationOpen, setNavigationOpen] = React.useState(false);
        const role = root.dataset.role;
        const moduleLinks = [
            { key: 'menu', title: 'Cardápio', icon: 'bi-journal-text', href: root.dataset.menuUrl, roles: ['admin'] },
            { key: 'estoque', title: 'Estoque', icon: 'bi-box-seam', href: root.dataset.stockUrl, roles: ['admin'] },
            { key: 'relatorios', title: 'Relatórios', icon: 'bi-bar-chart-line', href: root.dataset.reportsUrl, roles: ['admin', 'caixa'] },
            { key: 'admin', title: 'Administração', icon: 'bi-gear', href: root.dataset.adminUrl, roles: ['admin'] },
            { key: 'rh', title: 'RH', icon: 'bi-person-vcard', href: root.dataset.rhUrl, roles: ['admin'] },
        ].filter((module) => module.roles.includes(role));

        function toggleTheme() {
            const nextDarkMode = !darkMode;
            document.body.classList.toggle('dark-theme', nextDarkMode);
            setDarkMode(nextDarkMode);
            try {
                localStorage.setItem('site-theme', nextDarkMode ? 'dark' : 'light');
            } catch (error) {
                console.warn('Não foi possível salvar a preferência de tema do caixa.', error);
            }
        }

        function toggleCashOperations() {
            const panel = document.getElementById('cash-operations');
            if (!panel) {
                console.error('O painel Caixa e turnos não foi encontrado.');
                return;
            }

            const nextOpen = !panel.open;
            panel.open = nextOpen;
            setCashOperationsOpen(nextOpen);
            setNavigationOpen(false);
            if (nextOpen) {
                const openCashButton = document.getElementById('btn-abrir-caixa');
                const openShiftButton = document.getElementById('btn-abrir-turno');
                const target = openCashButton && !openCashButton.hidden
                    ? openCashButton
                    : openShiftButton && !openShiftButton.hidden
                        ? openShiftButton
                        : panel.querySelector('button:not([hidden]), input:not([hidden])');
                target?.focus();
            } else if (navigationOpen) {
                document.getElementById('cash-navigation-toggle')?.focus();
            }
        }

        function toggleNavigation() {
            if (!navigationOpen) {
                const panel = document.getElementById('cash-operations');
                if (panel && panel.open) {
                    panel.open = false;
                    setCashOperationsOpen(false);
                }
            }
            setNavigationOpen(!navigationOpen);
        }

        function closeNavigation() {
            setNavigationOpen(false);
            document.getElementById('cash-navigation-toggle')?.focus();
        }

        const navigationToggleSlot = document.getElementById('cash-navigation-toggle-slot');
        if (!navigationToggleSlot) {
            console.error('O local do botão de navegação do caixa não foi encontrado.');
        }
        const navigationToggle = navigationToggleSlot
            ? ReactDOM.createPortal(h('button', {
                id: 'cash-navigation-toggle',
                className: `cash-navigation-toggle${navigationOpen ? ' is-open' : ''}`,
                type: 'button',
                onClick: toggleNavigation,
                'aria-expanded': navigationOpen,
                'aria-controls': 'cash-navigation-sidebar',
                'aria-label': navigationOpen ? 'Fechar menu lateral' : 'Abrir menu lateral',
                title: navigationOpen ? 'Fechar menu lateral' : 'Abrir menu lateral'
            },
                h('i', {
                    className: `bi ${navigationOpen ? 'bi-chevron-left' : 'bi-chevron-right'}`,
                    'aria-hidden': 'true'
                })
            ), navigationToggleSlot)
            : null;

        React.useEffect(() => {
            const panel = document.getElementById('cash-operations');
            if (!panel) {
                console.error('O painel Caixa e turnos não foi encontrado.');
                return undefined;
            }
            const prerequisiteButton = document.getElementById('cash-prerequisite-open');
            if (!prerequisiteButton) {
                console.error('O botão para acessar Caixa e turnos não foi encontrado.');
                return undefined;
            }

            const closePanel = () => {
                panel.open = false;
                setCashOperationsOpen(false);
            };
            const openPanelFromOverlay = () => {
                panel.open = true;
                setCashOperationsOpen(true);
                const openCashButton = document.getElementById('btn-abrir-caixa');
                const openShiftButton = document.getElementById('btn-abrir-turno');
                let target = openCashButton && !openCashButton.hidden ? openCashButton : null;
                if (!target && openShiftButton && !openShiftButton.hidden) target = openShiftButton;
                if (target) target.focus();
            };
            const onPointerDown = (event) => {
                if (panel.open && !panel.contains(event.target) && !root.contains(event.target)) {
                    closePanel();
                }
            };
            const onKeyDown = (event) => {
                if (event.key !== 'Escape') return;
                if (panel.open) {
                    closePanel();
                    const focusTarget = navigationOpen
                        ? document.getElementById('cash-operations-toggle')
                        : document.getElementById('cash-navigation-toggle');
                    focusTarget?.focus();
                } else if (navigationOpen) {
                    closeNavigation();
                }
            };

            document.addEventListener('pointerdown', onPointerDown);
            document.addEventListener('keydown', onKeyDown);
            prerequisiteButton.addEventListener('click', openPanelFromOverlay);
            return () => {
                document.removeEventListener('pointerdown', onPointerDown);
                document.removeEventListener('keydown', onKeyDown);
                prerequisiteButton.removeEventListener('click', openPanelFromOverlay);
            };
        }, [navigationOpen]);

        return h(React.Fragment, null,
            navigationToggle,
            h('button', {
                className: 'cash-navigation-backdrop',
                type: 'button',
                hidden: !navigationOpen,
                onClick: closeNavigation,
                'aria-label': 'Fechar menu lateral'
            }),
            h('aside', {
                id: 'cash-navigation-sidebar',
                className: `cash-navigation-sidebar${navigationOpen ? ' is-open' : ''}`,
                'aria-label': 'Navegação do caixa',
                'aria-hidden': !navigationOpen
            },
                h('a', { className: 'cash-navigation-brand', href: root.dataset.homeUrl },
                    h('span', { className: 'dashboard-brand-mark', 'aria-hidden': 'true' }, 'G'),
                    h('span', { className: 'dashboard-brand-copy' },
                        h('span', { className: 'dashboard-brand-title' }, 'Caixa rápido'),
                        h('span', { className: 'dashboard-brand-subtitle' }, 'Atendimento e comandas')
                    )
                ),
                h('nav', { className: 'cash-navigation-menu', 'aria-label': 'Atalhos do caixa' },
                    h('section', { className: 'cash-navigation-group' },
                        h('h2', { className: 'cash-navigation-group-title' }, 'Rotina'),
                        h('button', {
                            id: 'cash-operations-toggle',
                            className: `cash-navigation-link${cashOperationsOpen ? ' is-active' : ''}`,
                            type: 'button',
                            onClick: toggleCashOperations,
                            'aria-expanded': cashOperationsOpen,
                            'aria-controls': 'cash-operations',
                        },
                            h('i', { className: 'bi bi-safe2', 'aria-hidden': 'true' }),
                            h('span', null, 'Caixa e turnos')
                        )
                    ),
                    moduleLinks.length > 0 && h('section', { className: 'cash-navigation-group' },
                        h('h2', { className: 'cash-navigation-group-title' }, 'Módulos'),
                        ...moduleLinks.map((module) => h('a', {
                            key: module.key,
                            className: 'cash-navigation-link',
                            href: module.href,
                            title: module.title,
                            'aria-label': module.title
                        },
                            h('i', { className: `bi ${module.icon}`, 'aria-hidden': 'true' }),
                            h('span', null, module.title)
                        ))
                    ),
                    h('section', { className: 'cash-navigation-group' },
                        h('h2', { className: 'cash-navigation-group-title' }, 'Acesso rápido'),
                        h('a', { className: 'cash-navigation-link', href: root.dataset.homeUrl, title: 'Voltar ao início' },
                            h('i', { className: 'bi bi-house', 'aria-hidden': 'true' }),
                            h('span', null, 'Voltar ao início')
                        ),
                        h('a', { className: 'cash-navigation-link', href: root.dataset.helpUrl, title: 'Ajuda', 'aria-label': 'Ajuda' },
                            h('i', { className: 'bi bi-question-circle', 'aria-hidden': 'true' }),
                            h('span', null, 'Ajuda')
                        )
                    ),
                ),
                h('button', {
                    className: 'cash-navigation-link cash-navigation-theme',
                    type: 'button',
                    onClick: toggleTheme,
                    'aria-pressed': darkMode,
                    'aria-label': darkMode ? 'Ativar modo claro' : 'Ativar modo escuro',
                    title: darkMode ? 'Ativar modo claro' : 'Ativar modo escuro'
                },
                    h('i', { className: `bi ${darkMode ? 'bi-sun' : 'bi-moon-stars'}`, 'aria-hidden': 'true' }),
                    h('span', null, darkMode ? 'Modo claro' : 'Modo escuro')
                )
            )
        );
    }

    function StockApp() {
        const [category, setCategory] = React.useState('all');
        const [status, setStatus] = React.useState('all');
        const [search, setSearch] = React.useState('');
        const productsElement = document.getElementById(root.dataset.productsId);
        const categoriesElement = document.getElementById(root.dataset.categoriesId);

        if (!productsElement || !categoriesElement) {
            return h('p', { className: 'alert alert-danger', role: 'alert' },
                'Não foi possível carregar a lista de produtos. Atualize a página.'
            );
        }

        let products;
        let categories;
        try {
            products = JSON.parse(productsElement.textContent);
            categories = JSON.parse(categoriesElement.textContent);
            if (!Array.isArray(products) || !Array.isArray(categories)) {
                throw new TypeError('Os dados do estoque devem ser listas.');
            }
        } catch (error) {
            console.error('Não foi possível ler os dados de estoque.', error);
            return h('p', { className: 'alert alert-danger', role: 'alert' },
                'Não foi possível carregar a lista de produtos. Atualize a página.'
            );
        }

        const getStockStatus = (product) => {
            const currentStock = Number(product.estoque_atual);
            const minimumStock = Number(product.estoque_minimo);
            return currentStock === 0 ? 'critical' : currentStock <= minimumStock ? 'low' : 'normal';
        };

        const filteredProducts = products.filter((product) => {
            const productStatus = getStockStatus(product);
            const matchesCategory = category === 'all' || String(product.categoria_id) === category;
            const matchesStatus = status === 'all' || productStatus === status;
            const matchesSearch = String(product.nome).toLocaleLowerCase('pt-BR').includes(search.trim().toLocaleLowerCase('pt-BR'));

            return matchesCategory && matchesStatus && matchesSearch;
        });

        const formatCurrency = (value) => new Intl.NumberFormat('pt-BR', {
            style: 'currency',
            currency: 'BRL'
        }).format(Number(value) || 0);

        const rows = filteredProducts.map((product) => {
            const currentStock = Number(product.estoque_atual);
            const minimumStock = Number(product.estoque_minimo);
            const productStatus = getStockStatus(product);
            const statusLabels = { critical: 'Crítico', low: 'Baixo', normal: 'Normal' };

            return h('tr', { key: product.id },
                h('td', null, product.id),
                h('td', null, h('strong', null, product.nome)),
                h('td', null, product.categoria_nome),
                h('td', null, formatCurrency(product.preco)),
                h('td', { className: productStatus === 'critical' ? 'no-stock' : productStatus === 'low' ? 'low-stock' : '' }, currentStock),
                h('td', null, minimumStock),
                h('td', null, h('span', { className: `status-badge status-${productStatus}` }, statusLabels[productStatus])),
                h('td', null,
                    h('div', { className: 'stock-row-actions' },
                        h('button', {
                            type: 'button',
                            className: 'btn btn-sm btn-outline-primary',
                            onClick: () => window.estoqueManager.editProduct(Number(product.id))
                        }, h('i', { className: 'bi bi-pencil', 'aria-hidden': 'true' }), 'Editar'),
                        h('button', {
                            type: 'button',
                            className: 'btn btn-sm btn-outline-success',
                            onClick: () => window.estoqueManager.showEntryModal(Number(product.id))
                        }, h('i', { className: 'bi bi-box-arrow-in-down', 'aria-hidden': 'true' }), 'Registrar entrada'),
                        h('button', {
                            type: 'button',
                            className: 'btn btn-sm btn-outline-info',
                            onClick: () => window.abrirModalInventarioProduto(Number(product.id))
                        }, h('i', { className: 'bi bi-clipboard-check', 'aria-hidden': 'true' }), 'Inventário'),
                        h('button', {
                            type: 'button',
                            className: 'btn btn-sm btn-outline-warning',
                            onClick: () => window.estoqueManager.toggleProduct(Number(product.id), 0)
                        }, h('i', { className: 'bi bi-slash-circle', 'aria-hidden': 'true' }), 'Desativar')
                    )
                )
            );
        });

        return h(React.Fragment, null,
            h('section', { className: 'card mb-4', 'aria-labelledby': 'stock-filter-title' },
                h('div', { className: 'card-header' },
                    h('h2', { id: 'stock-filter-title', className: 'h5 mb-0' },
                        h('i', { className: 'bi bi-funnel', 'aria-hidden': 'true' }), ' Filtrar produtos')
                ),
                h('div', { className: 'card-body' },
                    h('div', { className: 'stock-filter-grid' },
                        h('div', null,
                            h('label', { className: 'form-label', htmlFor: 'stock-category-filter' }, 'Categoria'),
                            h('select', {
                                id: 'stock-category-filter',
                                className: 'form-select',
                                value: category,
                                onChange: (event) => setCategory(event.target.value)
                            },
                                h('option', { value: 'all' }, 'Todas as categorias'),
                                ...categories.map((item) => h('option', { key: item.id, value: String(item.id) }, item.nome))
                            )
                        ),
                        h('div', null,
                            h('label', { className: 'form-label', htmlFor: 'stock-status-filter' }, 'Status'),
                            h('select', {
                                id: 'stock-status-filter',
                                className: 'form-select',
                                value: status,
                                onChange: (event) => setStatus(event.target.value)
                            },
                                h('option', { value: 'all' }, 'Todos'),
                                h('option', { value: 'normal' }, 'Normal'),
                                h('option', { value: 'low' }, 'Baixo'),
                                h('option', { value: 'critical' }, 'Crítico')
                            )
                        ),
                        h('div', null,
                            h('label', { className: 'form-label', htmlFor: 'stock-search' }, 'Buscar produto'),
                            h('input', {
                                id: 'stock-search',
                                className: 'form-control',
                                type: 'search',
                                value: search,
                                onChange: (event) => setSearch(event.target.value),
                                placeholder: 'Digite o nome do produto'
                            })
                        )
                    )
                )
            ),
            h('section', { className: 'card', 'aria-labelledby': 'stock-list-title' },
                h('div', { className: 'card-header d-flex align-items-center justify-content-between gap-2' },
                    h('h2', { id: 'stock-list-title', className: 'h5 mb-0' },
                        h('i', { className: 'bi bi-box-seam', 'aria-hidden': 'true' }), ' Produtos'),
                    h('span', { className: 'text-muted small', 'aria-live': 'polite' },
                        `${filteredProducts.length} de ${products.length} produtos`
                    )
                ),
                h('div', { className: 'table-responsive' },
                    filteredProducts.length
                        ? h('table', { className: 'table table-hover align-middle mb-0' },
                            h('thead', { className: 'table-light' },
                                h('tr', null,
                                    ...['ID', 'Produto', 'Categoria', 'Preço', 'Estoque', 'Mínimo', 'Status', 'Ações'].map((label) => h('th', { key: label, scope: 'col' }, label))
                                )
                            ),
                            h('tbody', null, ...rows)
                        )
                        : h('p', { className: 'stock-empty-state', role: 'status' },
                            products.length ? 'Nenhum produto corresponde aos filtros.' : 'Nenhum produto ativo cadastrado.'
                        )
                )
            )
        );
    }

    if (navRoot) ReactDOM.createRoot(navRoot).render(h(NavigationApp));
    if (root) {
        const screen = root.dataset.screen;
        const app = screen === 'login'
            ? h(LoginApp)
            : screen === 'dashboard'
                ? h(DashboardApp)
                : screen === 'cash-header'
                    ? h(CashHeaderApp)
                    : screen === 'stock-list'
                        ? h(StockApp)
                    : null;
        if (app) ReactDOM.createRoot(root).render(app);
    }
})();
