(() => {
  const workerWatchdogProbe = () => {
    if (document.visibilityState !== 'visible') return;
    fetch('/cron/watchdog.php?source=admin', {
      method: 'GET',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {'Accept':'application/json'}
    }).catch(() => {});
  };
  workerWatchdogProbe();
  setInterval(workerWatchdogProbe, 240000);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') workerWatchdogProbe();
  });

  const root = document.documentElement;
  const allowedThemes = ['original', 'clean', 'saas'];
  const themeSelect = document.querySelector('[data-theme-select]');

  const navIcons = {
    dashboard:'house', dot:'robot', segments:'squares-four', categories:'tag', services:'briefcase',
    articles:'article', cases:'folder-notch-open', media:'image',
    seo:'magnifying-glass', 'search-console':'chart-line-up', 'google-business':'map-pin',
    indexation:'globe-hemisphere-west', sitemap:'tree-structure', 'ai-visibility':'eye',
    autopilot:'navigation-arrow', 'internal-links':'link', similarity:'copy',
    redirects:'arrows-left-right', schema:'code',
    prospector:'binoculars', 'prospector-hunter':'crosshair', 'prospector-qualifier':'seal-check',
    'prospector-opportunity':'target', 'prospector-sends':'paper-plane-tilt',
    'prospector-email':'envelope', 'prospector-followup':'clock-counter-clockwise',
    'prospector-responses':'chat-circle-dots', 'prospector-portfolio':'briefcase',
    'prospector-guardian':'shield-check', 'prospector-matrix':'grid-four',
    whatsapp:'whatsapp-logo',
    'social-media':'share-network', 'social-media-library':'images-square', analytics:'chart-bar', conversions:'target', interest:'chart-line', 'google-ads':'megaphone', utm:'path', leads:'users',
    gemini:'sparkle', 'editorial-engine':'pen-nib', 'category-dna':'dna',
    'editorial-drafts':'file-text', 'ai-suggestions':'lightbulb', 'ai-pending':'clock-countdown',
    prompts:'terminal-window', 'ai-history':'clock-counter-clockwise',
    matrix:'activity', 'deploy-center':'rocket-launch', jobs:'list-checks', cron:'timer',
    tasks:'check-square', runs:'play-circle',
    integrations:'plugs-connected', users:'user-circle', logs:'file-magnifying-glass',
    backup:'database', health:'heartbeat', settings:'sliders-horizontal'
  };
  const kpiIcons = ['list-checks','arrows-clockwise','check-circle','sparkle','clock-countdown','globe-hemisphere-west','link','warning-circle'];
  const moduleIcons = ['list-checks','sparkle','globe-hemisphere-west','link','copy','activity'];

  const loadPhosphor = () => window.CotativaThemeAssets?.loadPhosphor?.();
  const icon = (name, className, weight='regular') => {
    const i = document.createElement('i');
    i.className = (weight === 'duotone' ? 'ph-duotone ' : 'ph ') + 'ph-' + name + ' ' + className;
    i.setAttribute('aria-hidden','true');
    i.dataset.saasInjected = '1';
    return i;
  };
  const linkPage = a => {
    try { return new URL(a.href, location.origin).searchParams.get('page') || 'dashboard'; }
    catch (_) { return 'dashboard'; }
  };
  const clearSaasDecor = () => {
    document.querySelectorAll('[data-saas-injected="1"]').forEach(el => el.remove());
  };
  const applySaasDecor = () => {
    loadPhosphor();
    clearSaasDecor();

    document.querySelectorAll('.side-nav .nav-link').forEach(a => {
      const page = linkPage(a);
      const name = navIcons[page] || 'circle';
      const label = a.querySelector('span');
      const i = icon(name,'saas-nav-icon');
      if (label) a.insertBefore(i,label); else a.prepend(i);
    });

    // O cabeçalho expansível usa o mesmo ícone e as cores do grupo de navegação.
    document.querySelectorAll('.side-nav .nav-submenu[data-nav-page]').forEach(submenu => {
      const summary = submenu.querySelector('summary');
      if (!summary) return;
      const label = summary.querySelector('span');
      const name = navIcons[submenu.dataset.navPage] || 'squares-four';
      const i = icon(name, 'saas-nav-icon');
      if (label) summary.insertBefore(i, label); else summary.prepend(i);
    });

    document.querySelectorAll('.command-kpis article').forEach((card, index) => {
      const name = kpiIcons[index] || 'chart-line-up';
      card.prepend(icon(name,'saas-kpi-icon','duotone'));
    });

    document.querySelectorAll('.module-health-grid>a').forEach((card, index) => {
      const name = moduleIcons[index] || 'circle';
      card.prepend(icon(name,'saas-module-icon','duotone'));
    });
  };
  const setTheme = theme => {
    const next = allowedThemes.includes(theme) ? theme : 'original';
    root.dataset.theme = next;
    if (next === 'saas') applySaasDecor(); else clearSaasDecor();
    try { localStorage.setItem('cotativa_admin_theme', next); } catch (_) {}
  };

  const activeTheme = allowedThemes.includes(root.dataset.theme) ? root.dataset.theme : 'original';
  if (themeSelect) {
    if (!themeSelect.querySelector('option[value="saas"]')) {
      const option = document.createElement('option');
      option.value = 'saas';
      option.textContent = 'SaaS Premium';
      themeSelect.appendChild(option);
    }
    themeSelect.value = activeTheme;
    themeSelect.addEventListener('change', () => setTheme(themeSelect.value));
  }
  setTheme(activeTheme);
  const sidebar = document.getElementById('sidebar');
  const sideNav = sidebar?.querySelector('.side-nav');
  const collapse = document.querySelector('[data-side-collapse]');
  const mobile = document.querySelector('[data-mobile-menu]');

  // v4.8.2 — mantém a posição do menu lateral entre navegações.
  const sideScrollKey = 'cotativa_admin_side_scroll';
  const saveSideScroll = () => {
    if (!sideNav) return;
    try { sessionStorage.setItem(sideScrollKey, String(Math.max(0, Math.round(sideNav.scrollTop)))); } catch (_) {}
  };
  const restoreSideScroll = () => {
    if (!sideNav) return;
    let saved = null;
    try { saved = sessionStorage.getItem(sideScrollKey); } catch (_) {}
    if (saved !== null && saved !== '') {
      const top = Math.max(0, Number(saved) || 0);
      sideNav.scrollTop = top;
      requestAnimationFrame(() => { sideNav.scrollTop = top; });
      return;
    }

    const active = sideNav.querySelector('.nav-link.active');
    if (active) {
      requestAnimationFrame(() => {
        const navRect = sideNav.getBoundingClientRect();
        const activeRect = active.getBoundingClientRect();
        if (activeRect.top < navRect.top || activeRect.bottom > navRect.bottom) {
          active.scrollIntoView({block:'center', inline:'nearest'});
        }
      });
    }
  };

  if (sideNav) {
    let sideScrollFrame = 0;
    sideNav.addEventListener('scroll', () => {
      if (sideScrollFrame) cancelAnimationFrame(sideScrollFrame);
      sideScrollFrame = requestAnimationFrame(saveSideScroll);
    }, {passive:true});
    sideNav.querySelectorAll('.nav-link').forEach(link => {
      link.addEventListener('pointerdown', saveSideScroll, {passive:true});
      link.addEventListener('click', saveSideScroll);
    });
    window.addEventListener('pagehide', saveSideScroll);
    restoreSideScroll();
  }

  // v4.25.26 — mantém a posição vertical da tela após ações/reloads da mesma área.
  // A identidade ignora filtros transitórios, mas preserva o módulo principal (?page=).
  const mainScrollKey = 'cotativa_admin_main_scroll_v1';
  const mainViewIdentity = () => {
    try {
      const url = new URL(location.href);
      const page = url.searchParams.get('page') || '';
      return url.pathname + (page ? '?page=' + page : '');
    } catch (_) {
      return location.pathname;
    }
  };
  const saveMainScroll = () => {
    try {
      sessionStorage.setItem(mainScrollKey, JSON.stringify({
        view: mainViewIdentity(),
        y: Math.max(0, Math.round(window.scrollY || document.documentElement.scrollTop || 0)),
        at: Date.now()
      }));
    } catch (_) {}
  };
  const restoreMainScroll = () => {
    if (location.hash) {
      try { sessionStorage.removeItem(mainScrollKey); } catch (_) {}
      return;
    }
    let raw = '';
    try { raw = sessionStorage.getItem(mainScrollKey) || ''; } catch (_) {}
    if (!raw) return;

    let saved = null;
    try { saved = JSON.parse(raw); } catch (_) {}
    try { sessionStorage.removeItem(mainScrollKey); } catch (_) {}
    if (!saved || saved.view !== mainViewIdentity()) return;
    if (Date.now() - Number(saved.at || 0) > 20000) return;

    const top = Math.max(0, Number(saved.y) || 0);
    const apply = () => window.scrollTo({top, left:0, behavior:'auto'});
    requestAnimationFrame(() => {
      apply();
      requestAnimationFrame(apply);
    });
    setTimeout(apply, 90);
    setTimeout(apply, 260);
  };
  const shouldKeepMainScroll = target => {
    if (!(target instanceof Element)) return true;
    if (target.closest('[data-scroll-top]')) return false;
    const link = target.closest('a[href]');
    if (link) {
      const href = link.getAttribute('href') || '';
      if (href.startsWith('#')) return false;
      try {
        const url = new URL(link.href, location.href);
        if (url.hash) return false;
        const page = url.searchParams.get('page') || '';
        const identity = url.pathname + (page ? '?page=' + page : '');
        return identity === mainViewIdentity();
      } catch (_) {
        return true;
      }
    }
    return true;
  };

  document.addEventListener('submit', event => {
    if (shouldKeepMainScroll(event.target)) saveMainScroll();
  }, true);
  document.addEventListener('click', event => {
    if (!shouldKeepMainScroll(event.target)) return;
    const action = event.target instanceof Element
      ? event.target.closest('button,input[type="submit"],input[type="button"],[role="button"],a[href]')
      : null;
    if (action) saveMainScroll();
  }, true);
  window.addEventListener('pagehide', saveMainScroll);
  restoreMainScroll();

  const stored = localStorage.getItem('cotativa_admin_sidebar');
  if (stored === 'collapsed') root.classList.add('sidebar-collapsed');
  collapse?.addEventListener('click', () => {
    root.classList.toggle('sidebar-collapsed');
    localStorage.setItem('cotativa_admin_sidebar', root.classList.contains('sidebar-collapsed') ? 'collapsed' : 'open');
  });
  mobile?.addEventListener('click', () => sidebar?.classList.toggle('mobile-open'));
  document.addEventListener('click', e => {
    if (window.innerWidth < 980 && sidebar?.classList.contains('mobile-open') && !sidebar.contains(e.target) && e.target !== mobile) sidebar.classList.remove('mobile-open');
  });
  const search = document.querySelector('[data-global-search]');
  search?.addEventListener('keydown', e => {
    if (e.key === 'Enter' && search.value.trim()) location.href = '/admin/?page=segments&q=' + encodeURIComponent(search.value.trim());
  });

  const autopilot = document.querySelector('[data-autopilot-live]');
  if (autopilot) {
    let dirty = false;
    autopilot.querySelectorAll('input,select,textarea').forEach(el => el.addEventListener('change', () => dirty = true));
    setInterval(() => {
      const active = document.activeElement;
      const editing = active && ['INPUT','SELECT','TEXTAREA'].includes(active.tagName);
      if (!dirty && !editing && document.visibilityState === 'visible') location.reload();
    }, 45000);
  }

  const livePath = (obj, path) => path.split('.').reduce((v, k) => (v && Object.prototype.hasOwnProperty.call(v, k)) ? v[k] : undefined, obj);
  const liveNumber = value => new Intl.NumberFormat('pt-BR', {maximumFractionDigits: 0}).format(Number(value || 0));
  const livePercent = value => new Intl.NumberFormat('pt-BR', {minimumFractionDigits: 1, maximumFractionDigits: 1}).format(Number(value || 0)) + '%';

  const opsEscape = value => String(value ?? '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[ch]));
  const renderOperationRows = (container, operations, compact=false) => {
    if (!container) return;
    if (!Array.isArray(operations) || !operations.length) {
      container.innerHTML = '<div class="ops-empty">Nenhuma operação ativa neste momento.</div>';
      return;
    }
    container.innerHTML = operations.slice(0, compact ? 8 : 12).map(op => {
      const pct = Math.max(0, Math.min(100, Number(op.percent || 0)));
      const detail = op.message || op.last_error || op.updated_at || '';
      return '<article class="operation-live-item status-' + opsEscape(op.status || '') + '">' +
        '<div class="operation-live-head"><span>' + opsEscape(op.label || op.type || 'Processo') + ' · #' + Number(op.id || 0) + '</span><b>' + pct + '%</b></div>' +
        '<strong>' + opsEscape(op.stage || op.status || 'Aguardando') + '</strong>' +
        '<div class="operation-track"><i style="width:' + pct + '%"></i></div>' +
        '<small>' + opsEscape(detail) + '</small></article>';
    }).join('');
  };
  const renderIntegrationRows = (container, integrations) => {
    if (!container) return;
    if (!Array.isArray(integrations) || !integrations.length) {
      container.innerHTML = '<div class="ops-empty">Integrações indisponíveis.</div>';
      return;
    }
    container.innerHTML = integrations.map(item =>
      '<div class="status-' + opsEscape(item.status || 'pending') + '"><i></i><span><strong>' +
      opsEscape(item.label || 'Integração') + '</strong><small>' + opsEscape(item.detail || '') +
      '</small></span></div>'
    ).join('');
  };

  const liveDashboard = document.querySelector('[data-live-dashboard]');
  if (liveDashboard) {
    const endpoint = liveDashboard.dataset.liveEndpoint || '/admin/api/live.php?mode=summary';
    let running = false;
    const refreshDashboard = async () => {
      if (running || document.visibilityState !== 'visible') return;
      running = true;
      try {
        const res = await fetch(endpoint, {credentials: 'same-origin', cache: 'no-store', headers: {'Accept': 'application/json'}});
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const json = await res.json();
        if (!json.ok || !json.summary) throw new Error(json.message || 'Resposta inválida');
        const summary = json.summary;

        liveDashboard.querySelectorAll('[data-live-key]').forEach(el => {
          const value = livePath(summary, el.dataset.liveKey);
          if (typeof value === 'undefined' || value === null) return;
          const format = el.dataset.liveFormat || 'number';
          el.textContent = format === 'percent' ? livePercent(value) : (typeof value === 'number' ? liveNumber(value) : String(value).toUpperCase());
        });

        const attention = liveDashboard.querySelector('[data-live-attention]');
        if (attention && Array.isArray(summary.attention)) {
          attention.innerHTML = summary.attention.map(item => {
            const tone = ['good','warn','danger'].includes(item.tone) ? item.tone : 'warn';
            const url = String(item.url || '#').replace(/"/g, '&quot;');
            const label = String(item.label || '').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            const detail = String(item.detail || '').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            return '<a href="' + url + '" class="attention-live-item ' + tone + '"><i></i><div><strong>' + label + '</strong><small>' + detail + '</small></div><b>' + liveNumber(item.value) + '</b></a>';
          }).join('');
        }

        const financeAlerts = liveDashboard.querySelector('[data-live-finance-alerts]');
        if (financeAlerts && summary.finance) {
          const items = Array.isArray(summary.finance.items) ? summary.finance.items : [];
          if (!items.length) {
            financeAlerts.innerHTML = '<div class="finance-alert-empty"><strong>Financeiro em dia</strong><small>Nenhuma cobrança urgente, falha de e-mail ou comprovante aguardando conferência.</small></div>';
          } else {
            financeAlerts.innerHTML = items.map(item => {
              const tone = ['danger','warn','info','good'].includes(item.tone) ? item.tone : 'warn';
              const url = opsEscape(item.url || '/admin/billing-lab.php');
              const label = opsEscape(item.label || 'Alerta financeiro');
              const client = opsEscape(item.client || 'Cliente');
              const detail = opsEscape(item.detail || '');
              const date = opsEscape(item.date || '');
              return '<a href="' + url + '" class="finance-alert-item ' + tone + '"><i></i><div><span>' + label + '</span><strong>' + client + '</strong><small>' + detail + '</small></div><time>' + date + '</time></a>';
            }).join('');
          }
        }

        renderOperationRows(liveDashboard.querySelector('[data-live-operations]'), summary.operations || []);
        renderIntegrationRows(liveDashboard.querySelector('[data-live-integrations]'), summary.integrations || []);

        const clock = liveDashboard.querySelector('[data-live-clock]');
        if (clock) clock.textContent = new Date().toLocaleTimeString('pt-BR', {hour:'2-digit', minute:'2-digit', second:'2-digit'});
        liveDashboard.classList.remove('live-offline');
      } catch (err) {
        liveDashboard.classList.add('live-offline');
      } finally {
        running = false;
      }
    };
    refreshDashboard();
    setInterval(refreshDashboard, 15000);
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') refreshDashboard(); });
  }

  const matrixEscape = value => String(value ?? '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[ch]));
  const matrixFeeds = [...document.querySelectorAll('[data-matrix-feed]')];

  matrixFeeds.forEach(feed => {
    const endpoint = feed.dataset.matrixEndpoint || '/admin/api/live.php?mode=matrix&limit=80';
    const maxLines = Math.max(10, Number(feed.dataset.maxLines || 80));
    const compact = feed.dataset.matrixCompact === '1';
    const seen = new Set();
    let paused = false;
    let fetching = false;
    let booted = false;

    const page = feed.closest('[data-matrix-page]');
    const pauseBtn = page?.querySelector('[data-matrix-pause]');
    const clearBtn = page?.querySelector('[data-matrix-clear]');
    const filter = page?.querySelector('[data-matrix-filter]');
    const connection = page?.querySelector('[data-matrix-connection]');
    const clock = page?.querySelector('[data-matrix-clock]');

    const applyFilter = () => {
      const mode = filter?.value || 'all';
      feed.querySelectorAll('.matrix-line').forEach(line => {
        const cat = line.dataset.category || '';
        const level = line.dataset.level || '';
        line.hidden = !(mode === 'all' || cat === mode || (mode === 'error' && level === 'error'));
      });
    };

    const appendEvent = event => {
      if (!event?.key || seen.has(event.key)) return;
      seen.add(event.key);

      const line = document.createElement('div');
      line.className = 'matrix-line level-' + (event.level || 'info');
      line.dataset.category = event.category || '';
      line.dataset.level = event.level || 'info';

      const at = event.at ? String(event.at).split(' ')[1] || event.at : '--:--:--';
      const subject = event.subject ? '<em>' + matrixEscape(event.subject) + '</em>' : '';
      line.innerHTML = '<time>[' + matrixEscape(at) + ']</time><b>' + matrixEscape(event.channel || 'SYSTEM') + '</b><span>' + matrixEscape(event.message || '') + subject + '</span>';
      feed.appendChild(line);

      while (feed.querySelectorAll('.matrix-line').length > maxLines) {
        feed.querySelector('.matrix-line')?.remove();
      }
      applyFilter();
      if (!compact) feed.scrollTop = feed.scrollHeight;
    };

    const fetchMatrix = async () => {
      if (paused || fetching || document.visibilityState !== 'visible') return;
      fetching = true;
      try {
        const res = await fetch(endpoint, {credentials: 'same-origin', cache: 'no-store', headers: {'Accept': 'application/json'}});
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const json = await res.json();
        if (!json.ok || !Array.isArray(json.events)) throw new Error('stream');
        if (!booted) {
          feed.querySelectorAll('.matrix-boot').forEach(x => x.remove());
          booted = true;
        }
        [...json.events].reverse().forEach(appendEvent);
        if (connection) {
          connection.textContent = 'LIVE';
          connection.classList.remove('offline');
        }
        if (clock) clock.textContent = json.server_time || new Date().toLocaleTimeString('pt-BR');
      } catch (err) {
        if (connection) {
          connection.textContent = 'RECONNECTING';
          connection.classList.add('offline');
        }
      } finally {
        fetching = false;
      }
    };

    pauseBtn?.addEventListener('click', () => {
      paused = !paused;
      pauseBtn.textContent = paused ? 'Continuar' : 'Pausar';
      if (connection) connection.textContent = paused ? 'PAUSED' : 'LIVE';
      if (!paused) fetchMatrix();
    });
    clearBtn?.addEventListener('click', () => {
      feed.querySelectorAll('.matrix-line').forEach(x => x.remove());
    });
    filter?.addEventListener('change', applyFilter);

    fetchMatrix();
    setInterval(fetchMatrix, compact ? 5000 : 3000);
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') fetchMatrix(); });
  });

  const oneClickDeploy = document.querySelector('[data-deploy-one-click]');
  if (oneClickDeploy) {
    const endpoint = oneClickDeploy.dataset.deployEndpoint || '/admin/api/deploy.php';
    const csrf = oneClickDeploy.dataset.deployCsrf || '';
    const trigger = oneClickDeploy.querySelector('[data-deploy-trigger]');
    const buttonLabel = oneClickDeploy.querySelector('[data-deploy-button-label]');
    const title = oneClickDeploy.querySelector('[data-deploy-title]');
    const detail = oneClickDeploy.querySelector('[data-deploy-detail]');
    const status = oneClickDeploy.querySelector('[data-deploy-status]');
    const progress = oneClickDeploy.querySelector('[data-deploy-progress]');
    const stages = [...oneClickDeploy.querySelectorAll('[data-deploy-stage]')];
    const rainCols = [...oneClickDeploy.querySelectorAll('[data-matrix-rain-col]')];
    let running = false;

    const glyphs = '01010100110101100101011100101101';
    rainCols.forEach((col, index) => {
      const len = 18 + (index % 7) * 3;
      let text = '';
      for (let i = 0; i < len; i++) text += glyphs[Math.floor(Math.random() * glyphs.length)] + (i % 3 === 2 ? '\n' : '');
      col.textContent = text;
      col.style.setProperty('--matrix-x', ((index + 0.5) / Math.max(1, rainCols.length) * 100) + '%');
      col.style.setProperty('--matrix-delay', (-1 * (index % 9) * 0.7) + 's');
      col.style.setProperty('--matrix-duration', (6 + (index % 5) * 1.3) + 's');
    });

    const markStage = (name, mode = 'active') => {
      stages.forEach(el => {
        const key = el.dataset.deployStage;
        el.classList.toggle('active', key === name && mode === 'active');
        if (mode === 'done' && key === name) el.classList.add('done');
      });
    };

    const setProgress = value => {
      if (progress) progress.style.width = Math.max(0, Math.min(100, value)) + '%';
    };

    const postStep = async (step, extra = {}) => {
      const body = new URLSearchParams({csrf, step, ...extra});
      const res = await fetch(endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'},
        body: body.toString()
      });
      const raw = await res.text();
      let json = null;
      try { json = JSON.parse(raw); } catch (e) {}
      if (!res.ok || !json?.ok) throw new Error(json?.message || raw || ('HTTP ' + res.status));
      return json;
    };

    // HostGator diagnosis is independent from One-Click and NEVER calls
    // check/validate/deploy. Server side repeats auth, role and CSRF checks.
    const hostAuditPanel = document.querySelector('[data-deploy-host-audit-panel]');
    const hostAuditButton = hostAuditPanel?.querySelector('[data-deploy-host-audit]');
    const hostAuditResult = hostAuditPanel?.querySelector('[data-deploy-host-audit-result]');
    const hostAuditHead = hostAuditPanel?.querySelector('[data-deploy-host-audit-head]');
    const hostAuditDescription = hostAuditPanel?.querySelector('[data-deploy-host-audit-description]');
    const hostAuditJson = hostAuditPanel?.querySelector('[data-deploy-host-audit-json]');
    const hostAuditCopy = hostAuditPanel?.querySelector('[data-deploy-host-audit-copy]');
    let hostAuditWorking = false;

    hostAuditButton?.addEventListener('click', async () => {
      if (hostAuditWorking) return;
      hostAuditWorking = true;
      hostAuditButton.disabled = true;
      hostAuditButton.textContent = 'VERIFICANDO HOSPEDAGEM...';
      if (hostAuditResult) hostAuditResult.hidden = false;
      if (hostAuditHead) hostAuditHead.textContent = 'Conferindo instalação local';
      if (hostAuditDescription) hostAuditDescription.textContent = 'Nenhum arquivo ou configuração será alterado.';
      if (hostAuditJson) hostAuditJson.textContent = '';
      if (hostAuditCopy) hostAuditCopy.disabled = true;
      try {
        const payload = await postStep('host-readiness');
        const report = payload.report;
        if (!report || report.source_exported !== false || report.production_deploy_authorized !== false) {
          throw new Error('Resposta de diagnóstico inesperada. Nenhum deploy foi realizado.');
        }
        if (hostAuditHead) hostAuditHead.textContent = report.local_checks_ok
          ? 'Pré-requisitos locais identificados'
          : 'Pré-requisitos locais incompletos';
        if (hostAuditDescription) hostAuditDescription.textContent = report.local_checks_ok
          ? 'Leitura concluída. Rotas, envio de e-mails e rollback real ainda exigem homologação.'
          : 'Veja as pendências técnicas abaixo. O One-Click público não foi autorizado.';
        if (hostAuditJson) hostAuditJson.textContent = JSON.stringify(report, null, 2);
        if (hostAuditCopy) hostAuditCopy.disabled = false;
      } catch (error) {
        if (hostAuditHead) hostAuditHead.textContent = 'Não foi possível verificar a hospedagem';
        if (hostAuditDescription) hostAuditDescription.textContent = error?.message || 'Erro no diagnóstico';
      } finally {
        hostAuditWorking = false;
        hostAuditButton.disabled = false;
        hostAuditButton.textContent = 'Verificar esta instalação';
      }
    });

    hostAuditCopy?.addEventListener('click', async () => {
      const report = (hostAuditJson?.textContent || '').trim();
      if (!report) return;
      try {
        await navigator.clipboard.writeText(report);
        hostAuditCopy.textContent = 'RELATÓRIO COPIADO';
      } catch (_) {
        hostAuditCopy.textContent = 'SELECIONE O TEXTO PARA COPIAR';
      }
    });

    const copyDeployError = async () => {
      if (!detail || !oneClickDeploy.classList.contains('is-error')) return;
      const text = (detail.dataset.deployErrorText || detail.textContent || '').trim();
      if (!text) return;

      let copied = false;
      try {
        if (navigator.clipboard?.writeText) {
          await navigator.clipboard.writeText(text);
          copied = true;
        }
      } catch (_) {}

      if (!copied) {
        try {
          const helper = document.createElement('textarea');
          helper.value = text;
          helper.setAttribute('readonly','');
          helper.style.position = 'fixed';
          helper.style.left = '-9999px';
          document.body.appendChild(helper);
          helper.select();
          copied = document.execCommand('copy');
          helper.remove();
        } catch (_) {}
      }

      if (copied) {
        detail.classList.add('is-copied');
        if (status) status.textContent = 'COPIADO · MENSAGEM NA ÁREA DE TRANSFERÊNCIA';
        setTimeout(() => {
          detail.classList.remove('is-copied');
          if (oneClickDeploy.classList.contains('is-error') && status) {
            status.textContent = 'ERRO · CLIQUE NA MENSAGEM PARA COPIAR';
          }
        }, 1800);
      } else if (status) {
        status.textContent = 'ERRO · NÃO FOI POSSÍVEL COPIAR AUTOMATICAMENTE';
      }
    };

    detail?.addEventListener('click', copyDeployError);
    detail?.addEventListener('keydown', event => {
      if (!oneClickDeploy.classList.contains('is-error')) return;
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        copyDeployError();
      }
    });

    const fail = message => {
      oneClickDeploy.classList.remove('is-running', 'is-success');
      oneClickDeploy.classList.add('is-error');
      if (buttonLabel) buttonLabel.textContent = 'TENTAR NOVAMENTE';
      if (title) title.textContent = 'Atualização interrompida com segurança';
      if (detail) {
        const errorText = message || 'O processo foi interrompido antes de continuar.';
        detail.textContent = errorText;
        detail.dataset.deployErrorText = errorText;
        detail.classList.add('is-copyable');
        detail.setAttribute('role','button');
        detail.setAttribute('tabindex','0');
        detail.setAttribute('title','Clique para copiar esta mensagem');
        detail.setAttribute('aria-label','Mensagem de erro. Clique para copiar: ' + errorText);
      }
      if (status) status.textContent = 'ERRO · CLIQUE NA MENSAGEM PARA COPIAR';
      if (trigger) trigger.disabled = false;
      running = false;
    };

    trigger?.addEventListener('click', async () => {
      if (running || trigger.disabled) return;
      running = true;
      trigger.disabled = true;
      oneClickDeploy.classList.remove('is-error', 'is-success');
      oneClickDeploy.classList.add('is-running');
      if (detail) {
        detail.classList.remove('is-copyable','is-copied');
        detail.removeAttribute('role');
        detail.removeAttribute('tabindex');
        detail.removeAttribute('title');
        detail.removeAttribute('aria-label');
        delete detail.dataset.deployErrorText;
      }
      stages.forEach(el => el.classList.remove('active', 'done'));
      setProgress(7);

      try {
        markStage('check');
        if (buttonLabel) buttonLabel.textContent = 'CONECTANDO AO GITHUB...';
        if (title) title.textContent = 'Verificando release oficial';
        if (detail) detail.textContent = 'Lendo o manifesto da origem configurada e fixando a versão + commit SHA antes de qualquer ação.';
        if (status) status.textContent = 'ETAPA 1/4 · GITHUB';
        const check = await postStep('check');
        markStage('check', 'done');
        setProgress(25);

        if (!check.update_available) {
          markStage('done', 'done');
          setProgress(100);
          oneClickDeploy.classList.remove('is-running');
          oneClickDeploy.classList.add('is-success');
          if (buttonLabel) buttonLabel.textContent = 'SISTEMA ATUALIZADO';
          if (title) title.textContent = 'Produção já está na versão mais recente';
          if (detail) detail.textContent = 'Cotativa v' + check.production_version + ' · GitHub v' + check.remote_version + '. Nenhum arquivo precisou ser alterado.';
          if (status) status.textContent = 'OK · NENHUMA ATUALIZAÇÃO PENDENTE';
          setTimeout(() => {
            if (buttonLabel) buttonLabel.textContent = 'VERIFICAR E ATUALIZAR';
            if (trigger) trigger.disabled = false;
            running = false;
          }, 2600);
          return;
        }

        const pin = {expected_version: check.remote_version, expected_ref: check.source_ref};
        markStage('validate');
        if (buttonLabel) buttonLabel.textContent = 'VALIDANDO V' + String(check.remote_version).toUpperCase() + '...';
        if (title) title.textContent = 'Staging protegido em andamento';
        if (detail) detail.textContent = check.files + ' arquivos no manifesto. Comparando os hashes com a hospedagem antes de baixar; arquivos iguais serão ignorados.';
        if (status) status.textContent = 'ETAPA 2/4 · VALIDAR';
        const validate = await postStep('validate', pin);
        markStage('validate', 'done');
        setProgress(52);

        markStage('deploy');
        if (buttonLabel) buttonLabel.textContent = 'IMPLANTANDO V' + String(check.remote_version).toUpperCase() + '...';
        if (title) title.textContent = 'Backup + escrita atômica + healthcheck';
        if (detail) detail.textContent = (validate.total ?? check.files) + ' conferidos · '
          + (validate.unchanged ?? 0) + ' idênticos · '
          + (validate.downloaded ?? validate.files) + ' baixados na validação. O deploy reutilizará o staging aprovado.';
        if (status) status.textContent = 'ETAPA 3/4 · DEPLOY SEGURO';
        setProgress(68);
        const deploy = await postStep('deploy', {...pin, validated_run_id: validate.run_id});

        markStage('deploy', 'done');
        markStage('done');
        setProgress(92);
        if (buttonLabel) buttonLabel.textContent = 'HEALTHCHECK APROVADO';
        if (title) title.textContent = 'Finalizando atualização';
        if (detail) detail.textContent = 'v' + deploy.version + ': '
          + (deploy.total ?? check.files) + ' conferidos · '
          + deploy.files + ' atualizados · '
          + (deploy.unchanged ?? 0) + ' idênticos ignorados · '
          + (deploy.reused ?? 0) + ' reaproveitados do staging · '
          + (deploy.downloaded ?? 0) + ' downloads adicionais. Backup e healthcheck aprovados.';
        if (status) status.textContent = 'ETAPA 4/4 · CONCLUÍDO';
        await new Promise(resolve => setTimeout(resolve, 550));
        markStage('done', 'done');
        setProgress(100);
        oneClickDeploy.classList.remove('is-running');
        oneClickDeploy.classList.add('is-success');
        if (buttonLabel) buttonLabel.textContent = 'ATUALIZAÇÃO CONCLUÍDA';
        if (status) status.textContent = 'SUCCESS · RECARREGANDO COTATIVA';
        setTimeout(() => location.reload(), 1400);
      } catch (err) {
        fail(err?.message || 'Não foi possível concluir o One-Click Deploy.');
      }
    });

    // The topbar invokes the EXACT SAME One-Click trigger and secured API.
    // Unlike a shortcut, it starts the process without navigation.
    const quickTrigger = document.querySelector('[data-quick-deploy-trigger]');
    const quickModal = document.querySelector('[data-deploy-modal]');
    const closeQuickModal = () => {
      if (!quickModal || running) return; // never hide a running deploy
      quickModal.hidden = true;
      document.body.classList.remove('cot-quick-deploy-open');
      quickTrigger?.focus();
    };
    quickTrigger?.addEventListener('click', () => {
      if (quickModal) {
        quickModal.hidden = false;
        document.body.classList.add('cot-quick-deploy-open');
        quickModal.querySelector('[data-deploy-modal-close].cot-quick-deploy-close')?.focus();
      }
      if (!running && trigger && !trigger.disabled) trigger.click();
      else if (!quickModal && trigger) oneClickDeploy.scrollIntoView({behavior:'smooth', block:'center'});
    });
    quickModal?.querySelectorAll('[data-deploy-modal-close]').forEach(el => {
      el.addEventListener('click', closeQuickModal);
    });
    if (quickModal) {
      document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && !quickModal.hidden && !running) {
          e.preventDefault();
          closeQuickModal();
        }
      });
    }
  }


  // v4.8.0 — Global Operations Drawer. Available from every authenticated page.
  const opsDrawer = document.querySelector('[data-ops-drawer]');
  const opsBackdrop = document.querySelector('[data-ops-backdrop]');
  const opsToggles = [...document.querySelectorAll('[data-ops-toggle]')];
  if (opsDrawer) {
    const endpoint = opsDrawer.dataset.opsEndpoint || '/admin/api/live.php?mode=summary';
    const list = opsDrawer.querySelector('[data-ops-list]');
    const integrations = opsDrawer.querySelector('[data-ops-integrations]');
    const closeBtn = opsDrawer.querySelector('[data-ops-close]');
    let fetchingOps = false;

    const setDrawer = open => {
      document.body.classList.toggle('ops-drawer-open', open);
      opsDrawer.setAttribute('aria-hidden', open ? 'false' : 'true');
      if (open) refreshOps();
    };
    const refreshOps = async () => {
      if (fetchingOps || document.visibilityState !== 'visible') return;
      fetchingOps = true;
      try {
        const res = await fetch(endpoint, {credentials:'same-origin', cache:'no-store', headers:{'Accept':'application/json'}});
        const data = await res.json();
        if (!res.ok || !data.ok || !data.summary) throw new Error(data.message || 'Falha ao atualizar');
        renderOperationRows(list, data.summary.operations || [], true);
        renderIntegrationRows(integrations, data.summary.integrations || []);
        const pending = Number(data.summary?.automation?.pending || 0) + Number(data.summary?.automation?.retry || 0) + Number(data.summary?.automation?.processing || 0);
        opsToggles.forEach(btn => {
          const badge = btn.querySelector('b');
          if (badge) badge.textContent = String(pending);
        });
      } catch (_) {
        if (list) list.innerHTML = '<div class="ops-empty">Não foi possível atualizar agora. Tentando novamente…</div>';
      } finally { fetchingOps = false; }
    };

    opsToggles.forEach(btn => btn.addEventListener('click', () => setDrawer(!document.body.classList.contains('ops-drawer-open'))));
    closeBtn?.addEventListener('click', () => setDrawer(false));
    opsBackdrop?.addEventListener('click', () => setDrawer(false));
    document.addEventListener('keydown', e => { if (e.key === 'Escape') setDrawer(false); });
    refreshOps();
    setInterval(refreshOps, 7000);
  }

  // v4.8.0 — Social progress updates without changing pages.
  const socialOperationCenter = document.querySelector('[data-social-operation-center]');
  if (socialOperationCenter) {
    const endpoint = socialOperationCenter.dataset.socialStatusEndpoint;
    let socialBusy = false;
    const safeRemoteUrl = value => {
      try {
        const u = new URL(String(value || ''), location.origin);
        return /^https?:$/.test(u.protocol) ? u.href : '';
      } catch (_) { return ''; }
    };
    const refreshSocial = async () => {
      if (!endpoint || socialBusy || document.visibilityState !== 'visible') return;
      socialBusy = true;
      try {
        const res = await fetch(endpoint, {credentials:'same-origin', cache:'no-store', headers:{'Accept':'application/json'}});
        const data = await res.json();
        if (!res.ok || !data.ok || !Array.isArray(data.posts)) throw new Error(data.message || 'status');
        data.posts.forEach(post => {
          const card = socialOperationCenter.querySelector('[data-social-post-id="' + Number(post.id) + '"]');
          if (!card) return;
          card.className = card.className.replace(/status-[a-z_-]+/g, '').trim() + ' status-' + String(post.status || '').replace(/[^a-z_-]/g,'');
          const status = card.querySelector('[data-social-post-status]');
          if (status) {
            status.textContent = post.status_label || String(post.status || '').toUpperCase();
            status.classList.toggle('on', post.status === 'published');
            status.classList.toggle('off', post.status === 'failed');
            status.classList.toggle('pending', !['published','failed'].includes(post.status));
          }
          const operation = card.querySelector('[data-social-operation]');
          if (operation && Number(post.job_id || 0) > 0) operation.classList.remove('is-hidden');
          const pct = Math.max(0, Math.min(100, Number(post.percent || 0)));
          const pctEl = card.querySelector('[data-social-percent]');
          const bar = card.querySelector('[data-social-progress-bar]');
          const stage = card.querySelector('[data-social-stage]');
          const msg = card.querySelector('[data-social-message]');
          if (pctEl) pctEl.textContent = pct + '%';
          if (bar) bar.style.width = pct + '%';
          if (stage) stage.textContent = post.stage || post.status_label || '';
          if (msg) msg.textContent = post.message || post.last_error || '';
          const links = card.querySelector('[data-social-links]');
          if (links && Array.isArray(post.links)) {
            links.innerHTML = post.links.map(link => {
              const url = safeRemoteUrl(link.url);
              const channel = String(link.channel || 'Publicação');
              return url ? '<a href="' + opsEscape(url) + '" target="_blank" rel="noopener">' + opsEscape(channel.charAt(0).toUpperCase() + channel.slice(1)) + ' ↗</a>' : '';
            }).join('');
          }
          if (['publishing','published'].includes(post.status)) {
            card.querySelectorAll('form input,form textarea,form select,form button').forEach(el => el.disabled = true);
          }
        });
        socialOperationCenter.classList.remove('live-offline');
      } catch (_) {
        socialOperationCenter.classList.add('live-offline');
      } finally {
        socialBusy = false;
      }
    };
    window.CotativaRefreshSocial = refreshSocial;
    refreshSocial();
    setInterval(refreshSocial, 2200);
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') refreshSocial(); });
  }


  // v4.8.5 — Global Action Progress: every operational action gets visible progress.
  const actionProgress = (() => {
    let wrap = document.querySelector('[data-action-progress]');
    if (!wrap) {
      wrap = document.createElement('div');
      wrap.className = 'action-progress';
      wrap.dataset.actionProgress = '1';
      wrap.innerHTML = '<div class="action-progress-card"><div class="action-progress-head"><span data-action-progress-label>Executando ação…</span><b data-action-progress-percent>0%</b></div><div class="action-progress-track"><i data-action-progress-bar></i></div><small data-action-progress-message>Preparando…</small></div>';
      document.body.appendChild(wrap);
    }
    let timer = null;
    const label = wrap.querySelector('[data-action-progress-label]');
    const pct = wrap.querySelector('[data-action-progress-percent]');
    const bar = wrap.querySelector('[data-action-progress-bar]');
    const msg = wrap.querySelector('[data-action-progress-message]');
    const set = (value, message='') => {
      const n = Math.max(0, Math.min(100, Number(value)||0));
      if (pct) pct.textContent = Math.round(n) + '%';
      if (bar) bar.style.width = n + '%';
      if (msg && message) msg.textContent = message;
    };
    const start = (title='Executando ação…', message='Enviando solicitação ao servidor…') => {
      if (timer) clearInterval(timer);
      wrap.classList.add('show');
      if (label) label.textContent = title;
      set(8, message);
      let value = 8;
      timer = setInterval(() => {
        value = Math.min(88, value + Math.max(1, (88-value)*0.08));
        set(value, value < 35 ? 'Processando…' : value < 70 ? 'Executando operação…' : 'Finalizando e validando…');
      }, 420);
    };
    const done = (message='Concluído.') => {
      if (timer) clearInterval(timer);
      timer = null;
      set(100, message);
      wrap.classList.add('success');
      setTimeout(() => {
        wrap.classList.remove('show','success','error');
        set(0,'Preparando…');
      }, 900);
    };
    const fail = (message='Não foi possível concluir.') => {
      if (timer) clearInterval(timer);
      timer = null;
      wrap.classList.add('show','error');
      set(100, message);
      setTimeout(() => wrap.classList.remove('show','success','error'), 2400);
    };
    return {start,set,done,fail};
  })();

  // v4.8.1 — AJAX Operations: actions execute in-place while live polling keeps state fresh.
  const ajaxActionEndpoint = '/admin/api/action.php';
  const ajaxToast = (() => {
    let wrap = document.querySelector('[data-ajax-toast]');
    if (wrap) return wrap;
    wrap = document.createElement('div');
    wrap.className = 'ajax-toast-stack';
    wrap.dataset.ajaxToast = '1';
    document.body.appendChild(wrap);
    return wrap;
  })();

  const showAjaxToast = (message, tone='success') => {
    if (!ajaxToast) return;
    const item = document.createElement('div');
    item.className = 'ajax-toast ' + tone;
    item.textContent = message;
    ajaxToast.appendChild(item);
    requestAnimationFrame(() => item.classList.add('show'));
    setTimeout(() => {
      item.classList.remove('show');
      setTimeout(() => item.remove(), 220);
    }, 3600);
  };

  const submitAjaxForm = async (form, submitter) => {
    const data = new FormData(form);
    const action = submitter?.value || data.get('action') || '';
    if (submitter?.name) data.set(submitter.name, submitter.value);
    data.set('action', action);

    const controls = [...form.querySelectorAll('button,input,select,textarea')];
    const prev = controls.map(el => el.disabled);
    controls.forEach(el => el.disabled = true);
    if (submitter) {
      submitter.dataset.originalLabel = submitter.textContent;
      submitter.textContent = action === 'social_publish_now' ? 'Publicando…' :
        action === 'run_job_now' ? 'Iniciando…' :
        action === 'recover_stale_job' ? 'Recuperando…' :
        action === 'social_schedule_post' ? 'Agendando…' :
        action === 'radar_image_generate_pending' ? 'Gerando…' :
        action === 'radar_image_upgrade_legacy' ? 'Melhorando…' :
        action === 'radar_video_generate_pending' ? 'Gerando vídeo…' :
        action === 'radar_video_reset_generate' ? 'Resetando e gerando…' :
        action === 'radar_video_reset' ? 'Resetando processo…' :
        action === 'radar_video_retry_failed' ? 'Tentando novamente…' :
        action === 'radar_video_sync_remote' ? 'Sincronizando…' :
        action === 'prospector_whatsapp_open' ? 'Abrindo WhatsApp…' :
        action === 'prospector_whatsapp_followup_open' ? 'Abrindo follow-up…' : 'Salvando…';
    }

    try {
      const res = await fetch(ajaxActionEndpoint, {
        method:'POST',
        credentials:'same-origin',
        cache:'no-store',
        headers:{'X-Requested-With':'XmlHttpRequest','Accept':'application/json'},
        body:data
      });
      const payload = await res.json().catch(() => ({ok:false,message:'Resposta inválida do servidor.'}));
      if (!res.ok || !payload.ok) throw new Error(payload.message || ('HTTP ' + res.status));
      showAjaxToast(payload.message || 'Ação concluída.');
      return payload;
    } finally {
      controls.forEach((el, idx) => { el.disabled = prev[idx]; });
      if (submitter?.dataset.originalLabel) {
        submitter.textContent = submitter.dataset.originalLabel;
        delete submitter.dataset.originalLabel;
      }
    }
  };

  document.addEventListener('submit', async event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    const submitter = event.submitter;
    const action = submitter?.value || form.querySelector('input[name="action"]')?.value || '';

    const ajaxActions = new Set([
      'social_save_post',
      'social_schedule_post',
      'social_publish_now',
      'run_job_now',
      'recover_stale_job',
      'rebuild_sitemap',
      'submit_sitemap_google',
      'sync_sitemap_google',
      'save_sitemap_settings',
      'radar_generate_article',
      'radar_social_prepare_pending',
      'radar_social_repair_assets',
      'radar_image_generate_pending',
      'radar_image_upgrade_legacy',
      'radar_video_generate_pending',
      'radar_video_reset',
      'radar_video_reset_generate',
      'radar_video_retry_failed',
      'radar_video_sync_remote',
      'prospector_whatsapp_open',
      'prospector_whatsapp_followup_open'
    ]);
    if (!ajaxActions.has(action)) return;

    event.preventDefault();
    const actionLabels = {
      social_save_post:'Salvando conteúdo',
      social_schedule_post:'Agendando conteúdo',
      social_publish_now:'Publicando conteúdo',
      run_job_now:'Executando tarefa',
      recover_stale_job:'Recuperando tarefa',
      rebuild_sitemap:'Regenerando sitemap',
      submit_sitemap_google:'Enviando sitemap ao Google',
      sync_sitemap_google:'Executando Sitemap Guardian',
      save_sitemap_settings:'Salvando automação',
      radar_generate_article:'Gerando conteúdo do Radar',
      radar_social_prepare_pending:'Preparando distribuição social',
      radar_social_repair_assets:'Gerando mídia social e corrigindo rascunhos',
      radar_image_generate_pending:'Gerando imagens premium do Radar',
      radar_image_upgrade_legacy:'Melhorando visual antigo do Radar',
      radar_video_generate_pending:'Gerando vídeo vertical do Radar',
      radar_video_reset:'Resetando processo de vídeo',
      radar_video_reset_generate:'Resetando e iniciando novo render',
      radar_video_retry_failed:'Tentando novamente o vídeo com falha',
      radar_video_sync_remote:'Sincronizando vídeos do GitHub',
      prospector_whatsapp_open:'Registrando envio pelo WhatsApp',
      prospector_whatsapp_followup_open:'Registrando follow-up pelo WhatsApp'
    };
    const isWhatsappAction=action==='prospector_whatsapp_open'||action==='prospector_whatsapp_followup_open';
    const whatsappDesktopUrl=isWhatsappAction?String(form.dataset.whatsappDesktopUrl||''):'';
    if(isWhatsappAction && whatsappDesktopUrl){
      window.location.href=whatsappDesktopUrl;
    }
    actionProgress.start(actionLabels[action] || 'Executando ação');
    try {
      const result = await submitAjaxForm(form, submitter);
      actionProgress.done(result.message || 'Ação concluída.');

      if (action === 'prospector_whatsapp_open') {
        const card=form.closest('.prospector-send-ready-card');
        if (card) {
          card.classList.add('is-whatsapp-sent');
          const stage=card.querySelector('.prospector-stage-chip');
          if (stage) stage.textContent='✓ Enviado via WhatsApp';
          const actions=card.querySelector('.prospector-send-ready-actions');
          if (actions) {
            actions.querySelectorAll('form').forEach(item=>item.remove());
            const badge=document.createElement('span');
            badge.className='pill on';
            badge.textContent='✓ WhatsApp enviado · '+(result.sent_at_label||'agora');
            actions.prepend(badge);
          }
        }

        const row=form.closest('tr');
        if (row) {
          const actions=row.querySelector('.prospector-send-actions');
          if (actions) {
            actions.querySelectorAll('form').forEach(item=>item.remove());
            const badge=document.createElement('span');
            badge.className='pill on';
            badge.textContent='✓ WhatsApp enviado · '+(result.sent_at_label||'agora');
            actions.prepend(badge);
          }
        }
      }

      if (action === 'prospector_whatsapp_followup_open') {
        const card=form.closest('[data-whatsapp-followup-card]');
        if (card) {
          card.classList.add('is-whatsapp-sent');
          const stage=card.querySelector('.prospector-stage-chip');
          if (stage) stage.textContent='✓ Follow-up enviado · '+(result.sent_at_label||'agora');
          const actions=card.querySelector('.prospector-send-ready-actions');
          if (actions) {
            actions.querySelectorAll('form').forEach(item=>item.remove());
            const badge=document.createElement('span');
            badge.className='pill on';
            badge.textContent='✓ Follow-up enviado';
            actions.prepend(badge);
          }
        }
        const count=document.querySelector('[data-whatsapp-followup-count]');
        if (count) {
          const current=parseInt(count.textContent,10)||0;
          count.textContent=Math.max(0,current-1)+' pronto(s)';
        }
      }

      if (action.startsWith('social_')) {
        const card = form.closest('[data-social-post-id]');
        if (card) {
          const op = card.querySelector('[data-social-operation]');
          op?.classList.remove('is-hidden');
          const stage = card.querySelector('[data-social-stage]');
          const pct = card.querySelector('[data-social-percent]');
          const bar = card.querySelector('[data-social-progress-bar]');
          const msg = card.querySelector('[data-social-message]');
          if (stage) stage.textContent = action === 'social_publish_now' ? 'Aguardando Worker' : (action === 'social_schedule_post' ? 'Na fila' : 'Rascunho salvo');
          if (pct && action !== 'social_save_post') pct.textContent = '5%';
          if (bar && action !== 'social_save_post') bar.style.width = '5%';
          if (msg) msg.textContent = result.message || '';
        }
        if (typeof window.CotativaRefreshSocial === 'function') window.CotativaRefreshSocial();
      }

      if (action === 'radar_video_generate_pending' || action === 'radar_video_reset' || action === 'radar_video_reset_generate' || action === 'radar_video_retry_failed' || action === 'radar_video_sync_remote') {
        clearTimeout(videoProgressTimer);
        videoProgressTimer = setTimeout(refreshRadarVideoProgress, 900);
      }

      if (action === 'run_job_now' || action === 'recover_stale_job') {
        const row = form.closest('tr');
        const pct = Number(result?.job?.progress_percent || 5);
        const stageText = result?.job?.progress_stage || 'Aguardando Worker';
        const cell = row?.querySelector('.job-progress-cell');
        if (cell) {
          const strong = cell.querySelector('.job-progress-top strong');
          const b = cell.querySelector('.job-progress-top b');
          const bar = cell.querySelector('.operation-track i');
          if (strong) strong.textContent = stageText;
          if (b) b.textContent = pct + '%';
          if (bar) bar.style.width = Math.max(0,Math.min(100,pct)) + '%';
        }
      }
      if (result?.refresh && action.startsWith('sitemap')) {
        setTimeout(() => window.location.reload(), 550);
      }
    } catch (err) {
      actionProgress.fail(err?.message || 'Não foi possível concluir a ação.');
      showAjaxToast(err?.message || 'Não foi possível concluir a ação.', 'error');
    }
  });

  // Video Factory v3.0 — live progress without opening GitHub.
  const videoProgressBox = document.querySelector('[data-radar-video-progress]');
  let videoProgressTimer = null;
  const refreshRadarVideoProgress = async () => {
    if (!videoProgressBox) return;
    const endpoint = videoProgressBox.dataset.endpoint || '/admin/api/radar-video-progress.php';
    let nextDelay = 12000;
    try {
      const res = await fetch(endpoint, {
        credentials:'same-origin',
        cache:'no-store',
        headers:{'Accept':'application/json'}
      });
      const payload = await res.json().catch(() => null);
      if (!res.ok || !payload?.ok || !payload?.progress) throw new Error(payload?.message || ('HTTP ' + res.status));
      const p = payload.progress;
      const pct = Math.max(0, Math.min(100, Number(p.percent || 0)));
      const stage = videoProgressBox.querySelector('[data-radar-video-stage]');
      const style = videoProgressBox.querySelector('[data-radar-video-style]');
      const percent = videoProgressBox.querySelector('[data-radar-video-percent]');
      const bar = videoProgressBox.querySelector('[data-radar-video-bar]');
      const message = videoProgressBox.querySelector('[data-radar-video-message]');
      if (stage) stage.textContent = p.stage || 'Video Factory';
      if (style) style.textContent = (p.style || 'auto').replaceAll('_',' ');
      if (percent) percent.textContent = pct + '%';
      if (bar) bar.style.width = pct + '%';
      if (message) message.textContent = p.message || '';
      videoProgressBox.classList.toggle('is-failed', Boolean(p.failed));
      videoProgressBox.classList.toggle('is-done', Boolean(p.done));
      nextDelay = p.active ? 4000 : 15000;
    } catch (err) {
      const message = videoProgressBox.querySelector('[data-radar-video-message]');
      if (message) message.textContent = 'Acompanhamento pausado momentaneamente. O render continua normalmente.';
      nextDelay = 15000;
    } finally {
      clearTimeout(videoProgressTimer);
      videoProgressTimer = setTimeout(refreshRadarVideoProgress, nextDelay);
    }
  };
  if (videoProgressBox) {
    setTimeout(refreshRadarVideoProgress, 700);
  }

  // Non-AJAX POST actions still receive the same visual feedback while the next
  // module is progressively migrated to the shared AJAX runner.
  document.addEventListener('submit', event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || String(form.method||'').toLowerCase() !== 'post') return;
    if (event.defaultPrevented) return;
    const submitter = event.submitter;
    const action = submitter?.value || form.querySelector('input[name="action"]')?.value || '';
    if (!action) return;
    actionProgress.start('Executando ação', 'Processando no Cotativa Admin…');
  }, {capture:false});

})();


/* v4.10.17 — Biblioteca Social mobile video player */
(() => {
  document.querySelectorAll('[data-media-video-preview]').forEach(stage => {
    const video=stage.querySelector('[data-media-video]');
    const play=stage.querySelector('[data-media-video-play]');
    if(!(video instanceof HTMLVideoElement) || !(play instanceof HTMLButtonElement)) return;

    const sync=()=>{
      const playing=!video.paused&&!video.ended;
      stage.classList.toggle('is-playing',playing);
      stage.classList.toggle('is-paused',!playing);
      play.setAttribute('aria-label',playing?'Pausar vídeo':'Reproduzir vídeo');
      play.title=playing?'Pausar vídeo':'Reproduzir vídeo';
    };

    play.addEventListener('click',async event=>{
      event.preventDefault();
      event.stopPropagation();
      try{
        if(video.paused||video.ended){
          if(video.ended) video.currentTime=0;
          await video.play();
        }else{
          video.pause();
        }
      }catch(err){
        stage.classList.add('is-paused');
        play.title='Não foi possível iniciar. Toque novamente ou use os controles do vídeo.';
      }
      sync();
    });

    ['play','playing','pause','ended','loadedmetadata','error'].forEach(name=>video.addEventListener(name,sync));
    sync();
  });
})();


(() => {
  // v4.10.37 — Execution Center live heartbeat.
  const center = document.querySelector('[data-execution-center]');
  if (!center) return;

  const endpoint = center.dataset.liveEndpoint || '/admin/api/live.php?mode=executions&period=24';
  const liveState = center.querySelector('[data-execution-live-state]');
  const serverTime = center.querySelector('[data-execution-server-time]');
  const newRuns = center.querySelector('[data-execution-new-runs]');
  let busy = false;
  let latestRunId = 0;

  center.querySelectorAll('[data-execution-run-id]').forEach(el => {
    latestRunId = Math.max(latestRunId, Number(el.dataset.executionRunId || 0));
  });

  const setKpi = (key, value) => {
    const el = center.querySelector('[data-exec-kpi="' + key + '"]');
    if (!el) return;
    el.textContent = value;
  };

  const refresh = async () => {
    if (busy || document.visibilityState !== 'visible') return;
    busy = true;
    try {
      const res = await fetch(endpoint, {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {'Accept':'application/json'}
      });
      const data = await res.json();
      if (!res.ok || !data?.ok || !data?.executions) throw new Error(data?.message || 'Falha ao atualizar');
      const snap = data.executions;
      const stats = snap.stats || {};

      setKpi('total', new Intl.NumberFormat('pt-BR').format(Number(stats.total || 0)));
      setKpi('success', Number(stats.success || 0).toLocaleString('pt-BR', {minimumFractionDigits:1, maximumFractionDigits:1}) + '%');
      setKpi('failed', new Intl.NumberFormat('pt-BR').format(Number(stats.failed || 0)));
      setKpi('running', new Intl.NumberFormat('pt-BR').format(Number(stats.running || 0)));

      if (serverTime) serverTime.textContent = String(snap.server_time || '');
      liveState?.classList.remove('is-off');

      const incoming = Array.isArray(snap.items) ? snap.items : [];
      const newest = incoming.reduce((max, item) => Math.max(max, Number(item.run_id || 0)), 0);
      if (latestRunId > 0 && newest > latestRunId && newRuns) newRuns.classList.add('show');

      incoming.forEach(item => {
        const card = center.querySelector('[data-execution-run-id="' + Number(item.run_id || 0) + '"]');
        if (!card) return;
        const status = String(item.status || '');
        card.classList.remove('status-done','status-failed','status-running');
        if (status) card.classList.add('status-' + status);
        const pill = card.querySelector('.pill');
        if (pill) {
          pill.classList.remove('on','off','pending');
          pill.classList.add(status === 'done' ? 'on' : status === 'failed' ? 'off' : 'pending');
          pill.textContent = status === 'done' ? 'Concluído' : status === 'failed' ? 'Falhou' : 'Executando';
        }
      });
    } catch (_) {
      liveState?.classList.add('is-off');
    } finally {
      busy = false;
    }
  };

  refresh();
  setInterval(refresh, 5000);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') refresh();
  });
})();


(() => {
  // DOT Office v4.19.0 — Cinematic Office: perspective rooms + realistic 3D staff.
  const office = document.querySelector('[data-dot-office]');
  if (!office) return;

  const endpoint = office.dataset.dotEndpoint || '/admin/api/dot.php';
  const csrf = office.dataset.dotCsrf || '';
  const nf = new Intl.NumberFormat('pt-BR');
  const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, ch => ({
    '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'
  }[ch]));

  const setText = (selector, value) => {
    const el = office.querySelector(selector);
    if (el) el.textContent = String(value ?? '');
  };

  const stationMap = new Map();
  let currentDrawerStation = '';
  let latestSnapshot = null;
  try {
    const payloadEl = office.querySelector('[data-dot-office-stations-json]');
    const payload = payloadEl ? JSON.parse(payloadEl.textContent || '{}') : {};
    (Array.isArray(payload.stations) ? payload.stations : []).forEach(data => {
      stationMap.set(String(data.key || ''), data);
    });
  } catch (_) {}

  const renderChat = messages => {
    const box = office.querySelector('[data-dot-chat-history]');
    if (!box) return;
    const items = Array.isArray(messages) ? messages : [];
    if (!items.length) {
      box.innerHTML = '<div class="dot-chat-empty">Diga ao Dot o que você quer que ele acompanhe ou investigue.</div>';
      return;
    }
    box.innerHTML = items.map(msg => {
      const direction = msg.direction === 'user' ? 'user' : 'dot';
      const who = direction === 'user' ? 'Você' : 'Dot';
      return '<div class="dot-message ' + direction + '">' +
        '<span>' + who + '</span>' +
        '<p>' + escapeHtml(msg.message || '').replace(/\n/g,'<br>') + '</p>' +
        '<small>' + escapeHtml(msg.created_at || '') + '</small>' +
      '</div>';
    }).join('');
    box.scrollTop = box.scrollHeight;
  };

  const renderTimeline = events => {
    const box = office.querySelector('[data-dot-timeline]');
    if (!box) return;
    const items = Array.isArray(events) ? events : [];
    if (!items.length) {
      box.innerHTML = '<div class="ops-empty">Nenhuma atividade recente.</div>';
      return;
    }
    box.innerHTML = items.map(ev =>
      '<article class="level-' + escapeHtml(ev.level || 'info') + '">' +
        '<time>' + escapeHtml(ev.at || '') + '</time>' +
        '<b>' + escapeHtml(ev.channel || 'SYSTEM') + '</b>' +
        '<p>' + escapeHtml(ev.message || '') + '</p>' +
      '</article>'
    ).join('');
  };

  const renderAttention = items => {
    const box = office.querySelector('[data-dot-attention]');
    if (!box) return;
    const list = Array.isArray(items) ? items : [];
    if (!list.length) {
      box.innerHTML = '<div class="dot-attention-clear"><b>Sem bloqueios</b><small>Dot não precisa de você agora.</small></div>';
      return;
    }
    box.innerHTML = '';
    list.forEach(item => {
      const a = document.createElement('a');
      a.className = 'tone-' + String(item.tone || 'warn').replace(/[^a-z_-]/gi,'');
      a.href = String(item.url || '#');
      a.innerHTML = '<span>' + escapeHtml(item.label || '') + '</span>' +
        '<b>' + escapeHtml(item.value ?? 0) + '</b>' +
        '<small>' + escapeHtml(item.detail || '') + '</small>';
      box.appendChild(a);
    });
  };

  const renderSupervisorQueue = snap => {
    const box = office.querySelector('[data-dot-supervisor-queue]');
    if (!box) return;
    if (currentDrawerStation !== 'control_tv') {
      box.hidden = true;
      box.innerHTML = '';
      return;
    }

    box.hidden = false;
    const supervisor = snap?.supervisor || {};
    const tasks = (Array.isArray(snap?.task_board) ? snap.task_board : []).filter(task => Number(task?.id || 0) > 0).slice(0,6);
    const action = escapeHtml(supervisor.action || 'Monitorando operação');

    let html = '<div class="dot-supervisor-head">' +
      '<div><span>GERENTE DOT</span><strong>' + action + '</strong></div>' +
      '<button type="button" class="btn primary" data-dot-supervisor-action="dispatch" data-job-id="0">Distribuir agora</button>' +
    '</div>';

    if (!tasks.length) {
      html += '<div class="dot-supervisor-empty">Fila operacional sem tarefas ativas.</div>';
    } else {
      html += '<div class="dot-supervisor-list">';
      tasks.forEach(task => {
        const status = String(task.status || 'pending').toLowerCase();
        const jobId = Number(task.id || 0);
        const canRedistribute = ['pending','retry'].includes(status);
        const canRetry = ['retry','failed'].includes(status);
        html += '<article class="dot-supervisor-job" data-job-id="' + jobId + '">' +
          '<div class="dot-supervisor-job-main">' +
            '<span>#' + jobId + ' · ' + escapeHtml(status.toUpperCase()) + '</span>' +
            '<strong>' + escapeHtml(task.label || task.type || 'Tarefa') + '</strong>' +
            '<small>' + escapeHtml(task.agent_name || task.role || 'Sem responsável') + '</small>' +
          '</div>' +
          '<div class="dot-supervisor-job-actions">' +
            '<button type="button" data-dot-supervisor-action="prioritize" data-job-id="' + jobId + '">Priorizar</button>' +
            '<button type="button" data-dot-supervisor-action="redistribute" data-job-id="' + jobId + '"' + (canRedistribute ? '' : ' disabled') + '>Redistribuir</button>' +
            (canRetry ? '<button type="button" data-dot-supervisor-action="retry_now" data-job-id="' + jobId + '">Retry agora</button>' : '') +
          '</div>' +
        '</article>';
      });
      html += '</div>';
    }
    html += '<small class="dot-supervisor-state" data-dot-supervisor-state>TV e tablet conectados à fila real.</small>';
    box.innerHTML = html;
  };

  const renderStationDrawer = key => {
    currentDrawerStation = String(key || '');
    const drawer = office.querySelector('[data-dot-station-drawer]');
    const empty = office.querySelector('[data-dot-drawer-empty]');
    const content = office.querySelector('[data-dot-drawer-content]');
    if (!drawer || !content || !empty) return;
    const data = stationMap.get(String(key || ''));
    if (!data) {
      renderSupervisorQueue(latestSnapshot);
      empty.hidden = false;
      content.hidden = true;
      return;
    }

    empty.hidden = true;
    content.hidden = false;
    setText('[data-dot-drawer-title]', data.label || key);
    setText('[data-dot-drawer-status]', String(data.status || 'standby').toUpperCase());
    setText('[data-dot-drawer-detail]', data.detail || '');

    const statusEl = office.querySelector('[data-dot-drawer-status]');
    if (statusEl) {
      statusEl.className = 'pill ' + (['ok','done','healthy'].includes(String(data.status || '').toLowerCase()) ? 'on' : ['attention','error','failed','stale'].includes(String(data.status || '').toLowerCase()) ? 'off' : 'pending');
    }

    const metrics = office.querySelector('[data-dot-drawer-metrics]');
    if (metrics) {
      metrics.innerHTML = (Array.isArray(data.metrics) ? data.metrics : []).map(m =>
        '<article><span>' + escapeHtml(m.label || '') + '</span><strong>' + escapeHtml(m.value ?? '') + '</strong></article>'
      ).join('');
    }

    const open = office.querySelector('[data-dot-drawer-open]');
    if (open) open.href = String(data.url || '#');

    const ask = office.querySelector('[data-dot-drawer-ask]');
    if (ask) ask.dataset.dotAskStation = String(data.label || key);
    renderSupervisorQueue(latestSnapshot);
  };

  const activateStation = key => {
    const safeKey = String(key || 'operations');
    office.dataset.dotZone = safeKey;
    office.querySelectorAll('[data-dot-station]').forEach(station => {
      station.classList.toggle('is-active', station.dataset.dotStation === safeKey);
    });
    const active = office.querySelector('[data-dot-station="' + CSS.escape(safeKey) + '"]');
    if (active) active.classList.add('is-working-here');
  };

  office.addEventListener('dot:station-click', event => {
    const key = String(event.detail?.key || '');
    if (key) renderStationDrawer(key);
  });

  office.querySelector('[data-dot-camera-reset]')?.addEventListener('click', () => window.DotOfficeEngine?.resetView?.());
  const navmeshButton = office.querySelector('[data-dot-navmesh-toggle]');
  const syncNavmeshButton = visible => {
    if (!navmeshButton) return;
    navmeshButton.setAttribute('aria-pressed', visible ? 'true' : 'false');
    navmeshButton.textContent = 'Circulação: ' + (visible ? 'ON' : 'OFF');
    office.dataset.dotNavmesh = visible ? 'on' : 'off';
  };
  navmeshButton?.addEventListener('click', () => {
    const visible = window.DotOfficeEngine?.toggleNavigation?.();
    if (typeof visible === 'boolean') syncNavmeshButton(visible);
  });
  office.addEventListener('dot:navmesh-change', event => {
    syncNavmeshButton(Boolean(event.detail?.visible));
  });

  office.querySelector('[data-dot-supervisor-queue]')?.addEventListener('click', async event => {
    const button = event.target.closest('[data-dot-supervisor-action]');
    if (!button || button.disabled) return;
    const operation = String(button.dataset.dotSupervisorAction || '');
    const jobId = Number(button.dataset.jobId || 0);
    const box = office.querySelector('[data-dot-supervisor-queue]');
    const state = box?.querySelector('[data-dot-supervisor-state]');
    const buttons = box ? [...box.querySelectorAll('button')] : [];
    buttons.forEach(el => { el.disabled = true; });
    if (state) state.textContent = 'Gerente Dot está executando a ação no tablet…';

    try {
      const res = await fetch(endpoint, {
        method:'POST',
        credentials:'same-origin',
        cache:'no-store',
        headers:{'Content-Type':'application/json','Accept':'application/json','X-Requested-With':'XMLHttpRequest'},
        body:JSON.stringify({action:'supervisor_action',operation,job_id:jobId,csrf})
      });
      const data = await res.json();
      if (data?.snapshot) renderSnapshot(data.snapshot);
      if (!res.ok || !data?.ok) throw new Error(data?.message || 'Ação não executada');
      const nextState = office.querySelector('[data-dot-supervisor-state]');
      if (nextState) nextState.textContent = data.message || 'Ação executada pelo Gerente Dot.';
    } catch (error) {
      const nextState = office.querySelector('[data-dot-supervisor-state]');
      if (nextState) nextState.textContent = error?.message || 'Não foi possível executar a ação.';
      buttons.forEach(el => { el.disabled = false; });
    }
  });

  office.querySelector('[data-dot-drawer-ask]')?.addEventListener('click', event => {
    const button = event.currentTarget;
    const station = String(button.dataset.dotAskStation || '');
    const input = office.querySelector('[data-dot-chat-form] textarea');
    if (!input) return;
    input.value = station
      ? 'Dot, verifique agora a área de ' + station + ' e me diga se existe algo que precisa de atenção.'
      : 'Dot, verifique o sistema e me diga o que precisa de atenção.';
    input.focus();
    input.scrollIntoView({behavior:'smooth',block:'center'});
  });

  const updateStationMap = stations => {
    (Array.isArray(stations) ? stations : []).forEach(data => {
      const key = String(data.key || '');
      if (!key) return;
      stationMap.set(key, data);
      const card = office.querySelector('[data-dot-station="' + CSS.escape(key) + '"]');
      if (!card) return;
      card.dataset.status = String(data.status || '');
      const st = card.querySelector('[data-dot-desk-status]');
      const dt = card.querySelector('[data-dot-desk-detail]');
      if (st) st.textContent = String(data.status || '').toUpperCase();
      if (dt) dt.textContent = String(data.detail || '');
    });
  };

  const renderSnapshot = snap => {
    if (!snap) return;
    latestSnapshot = snap;
    const employee = snap.employee || {};
    const metrics = snap.metrics || {};

    office.classList.remove('status-working','status-waiting_user','status-monitoring','status-idle','dot-offline');
    office.classList.add('status-' + String(employee.status || 'idle'));

    setText('[data-dot-status]', employee.status_label || 'Ocioso');
    setText('[data-dot-role]', employee.role_label || 'Dot · Operações');
    setText('[data-dot-autonomy]', (employee.autonomy || 1) + '/5');
    setText('[data-dot-zero-cost]', employee.zero_cost ? 'ON' : 'OFF');
    setText('[data-dot-function]', employee.role || 'Operações');
    setText('[data-dot-task]', employee.task || 'Monitorando a Cotativa');
    setText('[data-dot-task-detail]', employee.task_detail || '');

    const state = office.querySelector('.dot-avatar-state');
    if (state) state.textContent = employee.status_label || 'Ocioso';

    ['pending','retry','done_24h','needs_user'].forEach(key => {
      setText('[data-dot-metric="' + key + '"]', nf.format(Number(metrics[key] || 0)));
    });
    setText('[data-dot-metric="success_24h"]', Number(metrics.success_24h || 0).toLocaleString('pt-BR', {minimumFractionDigits:1, maximumFractionDigits:1}) + '%');

    updateStationMap(snap.stations || snap.desks || []);
    activateStation(employee.station || 'operations');
    window.DotOfficeEngine?.updateSnapshot?.(snap);
    renderTimeline(snap.timeline || []);
    renderAttention(snap.attention || []);
    renderChat(snap.chat || []);
    renderSupervisorQueue(snap);
  };

  let polling = false;
  const refresh = async () => {
    if (polling || document.visibilityState !== 'visible') return;
    polling = true;
    try {
      const res = await fetch(endpoint, {
        credentials:'same-origin',
        cache:'no-store',
        headers:{'Accept':'application/json'}
      });
      const data = await res.json();
      if (!res.ok || !data?.ok) throw new Error(data?.message || 'Falha ao atualizar o Dot');
      renderSnapshot(data.snapshot);
    } catch (_) {
      office.classList.add('dot-offline');
    } finally {
      polling = false;
    }
  };

  const form = office.querySelector('[data-dot-chat-form]');
  const input = form?.querySelector('textarea');
  const chatState = office.querySelector('[data-dot-chat-state]');
  form?.addEventListener('submit', async event => {
    event.preventDefault();
    const message = String(input?.value || '').trim();
    if (!message) return;
    const button = form.querySelector('button[type="submit"]');
    if (button) button.disabled = true;
    if (input) input.disabled = true;
    if (chatState) chatState.textContent = 'Dot está analisando o estado real da Cotativa…';

    try {
      const res = await fetch(endpoint, {
        method:'POST',
        credentials:'same-origin',
        cache:'no-store',
        headers:{'Content-Type':'application/json','Accept':'application/json','X-Requested-With':'XMLHttpRequest'},
        body:JSON.stringify({action:'ask',message,csrf})
      });
      const data = await res.json();
      if (input) input.value = '';
      if (data?.snapshot) renderSnapshot(data.snapshot);
      else await refresh();
      if (chatState) chatState.textContent = data?.ok
        ? 'Resposta registrada no expediente do Dot.'
        : (data?.message || 'A IA não respondeu; o monitoramento continua ativo.');
    } catch (_) {
      if (chatState) chatState.textContent = 'Não foi possível falar com o Dot agora.';
    } finally {
      if (button) button.disabled = false;
      if (input) { input.disabled = false; input.focus(); }
    }
  });

  activateStation(office.dataset.dotZone || 'operations');
  refresh();
  setInterval(refresh, 4000);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') refresh();
  });
})();


/* v4.24.1 Finance Workspace */
(()=>{
 const root=document.querySelector('.billing-shell');if(!root)return;
 const modal=root.querySelector('[data-billing-client-modal]');
 root.querySelector('[data-billing-new-client]')?.addEventListener('click',()=>{if(modal)modal.hidden=false;});
 root.querySelectorAll('[data-billing-close]').forEach(b=>b.addEventListener('click',()=>{if(modal)modal.hidden=true;}));
 const search=root.querySelector('[data-billing-client-search]');
 search?.addEventListener('input',()=>{const q=search.value.toLocaleLowerCase('pt-BR').trim();root.querySelectorAll('[data-billing-client-card]').forEach(c=>c.hidden=q&&!c.dataset.search.includes(q));});
 root.querySelectorAll('form[data-billing-ajax]').forEach(form=>form.addEventListener('submit',async e=>{
   e.preventDefault();const btn=form.querySelector('button[type="submit"],button:not([type])');const progress=form.querySelector('.billing-progress');
   if(btn){btn.disabled=true;btn.dataset.oldText=btn.textContent;btn.textContent='Processando…';}if(progress)progress.hidden=false;
   try{const r=await fetch(form.action,{method:'POST',body:new FormData(form),headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json'}});const j=await r.json();if(!r.ok||!j.ok)throw new Error(j.message||'Não foi possível concluir.');
     if(progress){progress.querySelector('span').textContent=j.message||'Concluído ✓';progress.classList.add('done');}
     if(j.redirect){setTimeout(()=>location.href=j.redirect,350);return;}setTimeout(()=>location.reload(),450);
   }catch(err){if(progress){progress.hidden=false;progress.querySelector('span').textContent=err.message;progress.classList.add('error');}if(btn){btn.disabled=false;btn.textContent=btn.dataset.oldText||'Tentar novamente';}}
 }));
 const live=root.querySelector('[data-billing-live]');if(live){
   const ticker=live.querySelector('[data-billing-ticker]'),stamp=live.querySelector('[data-billing-updated]');let eventIndex=0,lastEvents=[];
   const money=n=>new Intl.NumberFormat('pt-BR',{style:'currency',currency:'BRL'}).format(Number(n||0));
   const cycle=()=>{if(!ticker||!lastEvents.length)return;const ev=lastEvents[eventIndex++%lastEvents.length];ticker.classList.remove('swap');void ticker.offsetWidth;ticker.innerHTML='<strong></strong><span></span>';ticker.querySelector('strong').textContent=ev.client;ticker.querySelector('span').textContent=ev.text+' · '+money(ev.amount);ticker.classList.add('swap');};
   const refresh=async()=>{try{const r=await fetch(live.dataset.endpoint,{headers:{'Accept':'application/json'},cache:'no-store'}),j=await r.json();if(!j.ok)return;lastEvents=j.events||[];if(stamp)stamp.textContent='atualizado '+new Date().toLocaleTimeString('pt-BR',{hour:'2-digit',minute:'2-digit'});cycle();}catch(_){}};
   refresh();setInterval(refresh,20000);setInterval(cycle,6500);
 }
})();
