// The theme is kept in a cookie so the server renders it without a flash.
export function initThemeToggle() {
    for (const button of document.querySelectorAll('[data-theme-toggle]')) {
        button.addEventListener('click', () => {
            const root = document.documentElement;
            const theme = root.dataset.bsTheme === 'dark' ? 'light' : 'dark';

            root.dataset.bsTheme = theme;
            document.querySelector('meta[name="theme-color"]')?.setAttribute('content', theme === 'light' ? '#f6f5f2' : '#111214');
            document.cookie = `pms_theme=${theme}; Path=/; Max-Age=31536000; SameSite=Lax`;
        });
    }
}
