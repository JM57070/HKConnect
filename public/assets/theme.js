(() => {
  const key = 'hkconnect-theme';
  let theme = 'light';

  try {
    theme = localStorage.getItem(key) === 'dark' ? 'dark' : 'light';
  } catch {
    theme = 'light';
  }

  function applyTheme(nextTheme, save = true) {
    theme = nextTheme === 'dark' ? 'dark' : 'light';
    document.documentElement.dataset.theme = theme;
    const metaTheme = document.querySelector('meta[name="theme-color"]');
    if (metaTheme) metaTheme.content = theme === 'dark' ? '#0c0914' : '#f7f5ef';

    document.querySelectorAll('.theme-toggle').forEach((button) => {
      const label = theme === 'dark' ? 'Thème clair' : 'Thème sombre';
      button.setAttribute('aria-label', `Activer le ${label.toLowerCase()}`);
      button.querySelector('.theme-label').textContent = label;
      button.querySelector('.theme-icon').textContent = theme === 'dark' ? '☀' : '☾';
    });

    if (save) {
      try {
        localStorage.setItem(key, theme);
      } catch {
        return;
      }
    }
  }

  applyTheme(theme, false);
  document.querySelectorAll('.theme-toggle').forEach((button) => {
    button.addEventListener('click', () => applyTheme(theme === 'light' ? 'dark' : 'light'));
  });
})();
