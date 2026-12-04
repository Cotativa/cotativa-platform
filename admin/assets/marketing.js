/* Cotativa · UTM clipboard helper. No network requests. */
(() => {
  'use strict';
  document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-cot-utm-copy]');
    if (!button) return;
    const value = button.getAttribute('data-cot-utm-copy') || '';
    if (!value.startsWith('https://cotativa.com/') || value.length > 1000) return;
    let success = false;
    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(value);
        success = true;
      } else {
        const input = document.createElement('textarea');
        input.value = value;
        input.setAttribute('readonly', '');
        input.style.position = 'fixed';
        input.style.opacity = '0';
        document.body.appendChild(input);
        input.select();
        success = document.execCommand('copy');
        input.remove();
      }
    } catch (_) { success = false; }
    const original = button.dataset.originalLabel || button.textContent.trim();
    button.dataset.originalLabel = original;
    button.textContent = success ? 'URL copiada!' : 'Selecione e copie';
    const feedback = document.querySelector('[data-cot-utm-feedback]');
    if (feedback) feedback.textContent = success
      ? 'Link UTM copiado. Use em sua campanha.'
      : 'Não foi possível copiar automaticamente; selecione o link no campo acima.';
    if (!success) {
      const input = document.querySelector('.cot-utm-copy-row input');
      if (input) { input.focus(); input.select(); }
    }
    window.setTimeout(() => { button.textContent = original; }, 2300);
  });
})();
