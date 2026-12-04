/* Cotativa Interest Intelligence — privacy-conscious first-party analytics.
 * Aggregated clicks / page impressions, not visitor identities or CRM leads.
 */
(() => {
  'use strict';
  if (navigator.globalPrivacyControl === true || navigator.doNotTrack === '1') return;
  if (location.pathname.startsWith('/admin/') || location.pathname.startsWith('/api/')) return;

  const path = location.pathname.replace(/\/{2,}/g, '/');
  const pagePath = path.startsWith('/') && path.length <= 240 ? path : '';
  if (!pagePath) return;

  const clean = (value, max = 100) => String(value ?? '')
    .replace(/[\x00-\x1F\x7F]/g, ' ').replace(/<[^>]*>/g, '')
    .replace(/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/gi, '[endereço omitido]')
    .replace(/(?:\+?\d[\d\s().-]{9,}\d)/g, '[número omitido]')
    .trim().slice(0, max);

  const segments = pagePath.split('/').filter(Boolean);
  const segment = segments[0] || '';
  const title = clean(document.querySelector('main h1')?.textContent || document.title, 150);
  const pageKind = segment === '' ? 'home' : ({
    solucoes: segments.length > 1 ? 'service' : 'services',
    segmentos: segments.length > 1 ? 'segment' : 'segments',
    conteudos: 'content', cases: 'case', contato: 'contact',
    'diagnostico-site': 'diagnostic', 'diagnostico-site.php': 'diagnostic'
  }[segment] || 'other');
  const contentKind = ({ service: 'service', segment: 'segment', diagnostic: 'diagnostic',
    case: 'case', content: 'content' })[pageKind] || '';
  // Interest by service is a category/label, not information entered in forms.
  const contentName = contentKind ? title : '';

  const params = new URLSearchParams(location.search);
  const utm = clean(params.get('utm_source') || '', 60).toLowerCase();
  const medium = clean(params.get('utm_medium') || '', 50).toLowerCase();
  const campaign = clean(params.get('utm_campaign') || '', 100);
  // Session-only UTM bridge to the voluntary diagnostic lead form. No gclid,
  // fingerprints, visitor IDs or contact details are stored or transmitted.
  if (utm && medium && campaign) {
    const accepted = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];
    const data = { recorded_at: Date.now() };
    for (const key of accepted) {
      const raw = params.get(key) || '';
      if (/@/.test(raw) || /\d{9,}/.test(raw)) continue;
      const slug = clean(raw, 100).toLowerCase().normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/[^a-z0-9_-]+/g, '-').replace(/^-+|-+$/g, '');
      if (slug) data[key] = slug;
    }
    try { sessionStorage.setItem('cot_utm_last', JSON.stringify(data)); } catch (_) {}
  }
  const hasGoogleAds = !!params.get('gclid') || !!params.get('gbraid') || !!params.get('wbraid')
    || ((utm === 'google' || utm === 'adwords') && /cpc|ppc|paid/.test(medium));
  let source = 'direct';
  if (hasGoogleAds) source = 'google_ads';
  else if (/(facebook|instagram|meta)/.test(utm) && /paid|cpc|ppc/.test(medium)) source = 'meta_ads';
  else if (/(google|bing)/.test(utm)) source = 'google_organic';
  else if (/(facebook|instagram|tiktok|linkedin)/.test(utm)) source = 'social';
  else if (/newsletter|email|mailing/.test(utm + ' ' + medium)) source = 'email';
  else if (utm) source = 'referral';
  else if (document.referrer) {
    try {
      const host = new URL(document.referrer).hostname.toLowerCase();
      if (host === location.hostname) source = 'direct';
      else if (/(^|\.)google\.|(^|\.)bing\./.test(host)) source = 'google_organic';
      else if (/(^|\.)(facebook|instagram|linkedin|tiktok)\.com$/.test(host)) source = 'social';
      else source = 'referral';
    } catch (_) {}
  }

  let attribution = { channel: source, campaign };
  try {
    const stored = JSON.parse(sessionStorage.getItem('cot_interest_source') || 'null');
    if (source === 'direct' && stored?.channel) attribution = stored;
    else if (source !== 'direct') sessionStorage.setItem('cot_interest_source', JSON.stringify(attribution));
  } catch (_) {}

  const base = {
    page_path: pagePath, page_kind: pageKind, page_name: title,
    content_kind: contentKind, content_name: contentName,
    source_channel: attribution.channel || 'unknown',
    campaign: attribution.campaign || ''
  };
  const recent = new Map();
  const send = (type, extra = {}) => {
    const payload = { ...base, event_type: type, ...extra };
    // Browser-only anti-duplication; nothing identifying is transmitted.
    const key = type + '|' + (extra.click_label || '') + '|' + (extra.placement || '');
    const now = Date.now();
    if (now - (recent.get(key) || 0) < 1800) return;
    recent.set(key, now);
    const body = JSON.stringify(payload);
    if (body.length > 3000) return;
    try {
      if (navigator.sendBeacon &&
          navigator.sendBeacon('/webhooks/interest.php', new Blob([body], { type: 'text/plain;charset=UTF-8' }))) return;
    } catch (_) {}
    fetch('/webhooks/interest.php', {
      method: 'POST', headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
      credentials: 'same-origin', keepalive: true, body
    }).catch(() => {});
  };
  send('page_view');

  document.addEventListener('click', e => {
    const a = e.target.closest('a[href]');
    if (!a) return;
    const href = (a.getAttribute('href') || '').trim();
    const label = clean(a.dataset.interestLabel || a.textContent || a.getAttribute('aria-label') || 'Link', 100);
    const placement = a.classList.contains('whatsapp-float') ? 'floating_whatsapp'
      : a.closest('.site-footer') ? 'footer' : a.closest('.final-cta') ? 'final_cta'
      : a.closest('nav') ? 'navigation' : a.closest('main') ? 'content' : 'other';
    let event = '';
    if (/^(https?:\/\/)?(?:wa\.me|api\.whatsapp\.com)\//i.test(href) || /(?:^|\/)wa\.me\//i.test(href)) event = 'whatsapp_click';
    else if (href.startsWith('tel:')) event = 'phone_click';
    else if (href.startsWith('mailto:')) event = 'email_click';
    else if (a.matches('.btn,.button,[data-interest-cta]')) event = 'cta_click';
    else if (a.closest('nav')) event = 'navigation_click';
    if (event) send(event, { click_label: label, placement });
  }, { passive: true });

  document.addEventListener('submit', e => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    // START signals only: never a successful conversion claim.
    if (pageKind === 'contact' || form.classList.contains('contact-form')) {
      send('contact_start', { click_label: 'Início do formulário de contato', placement: 'contact_form' });
    } else if (pageKind === 'diagnostic' || form.closest('[data-site-intelligence-public]')) {
      send('diagnostic_start', { click_label: 'Início do diagnóstico público', placement: 'diagnostic_form' });
    }
  }, { passive: true });
})();
