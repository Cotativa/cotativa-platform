(() => {
  const allowed = ['original', 'clean', 'saas'];
  const loadPhosphor = () => {
    const assets = [
      ['phosphor-regular', 'https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.2/src/regular/style.css'],
      ['phosphor-duotone', 'https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.2/src/duotone/style.css']
    ];
    assets.forEach(([id, href]) => {
      if (document.querySelector('link[data-cotativa-icon-lib="' + id + '"]')) return;
      const link = document.createElement('link');
      link.rel = 'stylesheet';
      link.href = href;
      link.dataset.cotativaIconLib = id;
      document.head.appendChild(link);
    });
  };
  window.CotativaThemeAssets = { loadPhosphor };
  try {
    const stored = localStorage.getItem('cotativa_admin_theme');
    const theme = allowed.includes(stored) ? stored : 'original';
    document.documentElement.dataset.theme = theme;
    if (theme === 'saas') loadPhosphor();
  } catch (_) {
    document.documentElement.dataset.theme = 'original';
  }
})();
