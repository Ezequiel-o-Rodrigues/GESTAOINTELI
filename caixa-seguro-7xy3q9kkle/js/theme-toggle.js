(() => {
    const storageKey = 'site-theme';
    let isDark = false;

    try {
        isDark = (localStorage.getItem(storageKey) || localStorage.getItem('cash-register-theme')) === 'dark';
    } catch (error) {
        console.warn('Não foi possível carregar a preferência de tema.', error);
    }

    function applyTheme(dark) {
        isDark = dark;
        document.documentElement.classList.toggle('dark-theme', isDark);
        document.body?.classList.toggle('dark-theme', isDark);

        const themeColor = document.querySelector('meta[name="theme-color"]');
        if (themeColor) themeColor.setAttribute('content', isDark ? '#0b1120' : '#f8fafc');

        document.querySelectorAll('.site-theme-toggle').forEach((button) => {
            const label = isDark ? 'Ativar modo claro' : 'Ativar modo escuro';
            button.setAttribute('aria-pressed', String(isDark));
            button.setAttribute('aria-label', label);
            button.title = label;
            button.querySelector('i')?.classList.toggle('bi-moon-stars', !isDark);
            button.querySelector('i')?.classList.toggle('bi-sun', isDark);
            const text = button.querySelector('span');
            if (text) text.textContent = isDark ? 'Modo claro' : 'Modo escuro';
        });
        document.dispatchEvent(new CustomEvent('site-theme-changed', { detail: { dark: isDark } }));
    }

    applyTheme(isDark);

    document.addEventListener('click', (event) => {
        if (!event.target.closest('.site-theme-toggle')) return;
        const nextTheme = !isDark;
        applyTheme(nextTheme);
        try {
            localStorage.setItem(storageKey, nextTheme ? 'dark' : 'light');
        } catch (error) {
            console.warn('Não foi possível salvar a preferência de tema.', error);
        }
    });
})();