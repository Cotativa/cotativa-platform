(() => {
  'use strict';

  // Worker continuity probe: no token is exposed. The server only wakes the
  // Worker when it is actually stale and applies its own cooldown.
  try {
    const key = 'cotativa_worker_probe_at';
    const now = Date.now();
    const last = Number(localStorage.getItem(key) || 0);
    if (!last || (now - last) >= 240000) {
      localStorage.setItem(key, String(now));
      fetch('/cron/watchdog.php?source=site', {
        method: 'GET',
        credentials: 'omit',
        cache: 'no-store',
        headers: {'Accept':'application/json'}
      }).catch(() => {});
    }
  } catch (e) {}


  const toggle = document.querySelector('.nav-toggle');
  const nav = document.querySelector('.main-nav');
  const closeButton = nav?.querySelector('.nav-close');
  const backdrop = document.querySelector('.nav-backdrop');
  const megaItems = [...document.querySelectorAll('.nav-item.has-mega')];
  const mobileQuery = window.matchMedia('(max-width: 1080px)');
  let menuPreviousFocus = null;

  const closeMegas = (except = null) => {
    megaItems.forEach((item) => {
      if (item === except) return;
      item.classList.remove('is-open');
      item.querySelector('.mega-trigger')?.setAttribute('aria-expanded', 'false');
    });
  };

  const setToggleLabel = (open) => {
    const label = toggle?.querySelector('.sr-only');
    if (label) label.textContent = open ? 'Fechar menu' : 'Abrir menu';
  };

  const openNav = () => {
    if (!toggle || !nav || !mobileQuery.matches) return;
    menuPreviousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : toggle;
    toggle.setAttribute('aria-expanded', 'true');
    nav.classList.add('is-open');
    backdrop?.classList.add('is-open');
    document.body.classList.add('menu-open');
    setToggleLabel(true);
    requestAnimationFrame(() => closeButton?.focus());
  };

  const closeNav = (restoreFocus = false) => {
    if (!toggle || !nav) return;
    const wasOpen = nav.classList.contains('is-open');
    toggle.setAttribute('aria-expanded', 'false');
    nav.classList.remove('is-open');
    backdrop?.classList.remove('is-open');
    document.body.classList.remove('menu-open');
    setToggleLabel(false);
    closeMegas();
    if (restoreFocus && wasOpen && mobileQuery.matches) {
      requestAnimationFrame(() => {
        const target = menuPreviousFocus?.isConnected ? menuPreviousFocus : toggle;
        target?.focus?.();
      });
    }
  };

  if (toggle && nav) {
    toggle.addEventListener('click', (event) => {
      event.stopPropagation();
      const open = toggle.getAttribute('aria-expanded') === 'true';
      if (open) closeNav(true);
      else openNav();
    });
  }

  closeButton?.addEventListener('click', () => closeNav(true));
  backdrop?.addEventListener('click', () => closeNav(true));

  megaItems.forEach((item) => {
    const trigger = item.querySelector('.mega-trigger');
    trigger?.addEventListener('click', (event) => {
      event.stopPropagation();
      const willOpen = !item.classList.contains('is-open');
      closeMegas(item);
      item.classList.toggle('is-open', willOpen);
      trigger.setAttribute('aria-expanded', String(willOpen));

      if (willOpen && mobileQuery.matches) {
        requestAnimationFrame(() => {
          const navTop = nav?.scrollTop ?? 0;
          const itemTop = item.offsetTop;
          if (nav && itemTop < navTop + 64) {
            nav.scrollTo({ top: Math.max(0, itemTop - 72), behavior: 'smooth' });
          }
        });
      }
    });
  });

  document.addEventListener('click', (event) => {
    if (!event.target.closest('.nav-item.has-mega')) closeMegas();
    if (mobileQuery.matches && nav?.classList.contains('is-open') &&
        !event.target.closest('.site-header') && !event.target.closest('.main-nav')) {
      closeNav(false);
    }
  });

  document.addEventListener('keydown', (event) => {
    if (!mobileQuery.matches || !nav?.classList.contains('is-open')) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      closeNav(true);
      return;
    }
    if (event.key !== 'Tab') return;

    const focusable = [...nav.querySelectorAll('a[href],button:not([disabled]),[tabindex]:not([tabindex="-1"])')]
      .filter((el) => el instanceof HTMLElement && el.offsetParent !== null);
    if (!focusable.length) return;
    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  });

  nav?.querySelectorAll('a').forEach((link) => link.addEventListener('click', () => closeNav(false)));

  const resetOnDesktop = (event) => {
    if (!event.matches) closeNav(false);
  };
  if (typeof mobileQuery.addEventListener === 'function') mobileQuery.addEventListener('change', resetOnDesktop);
  else if (typeof mobileQuery.addListener === 'function') mobileQuery.addListener(resetOnDesktop);

  window.addEventListener('orientationchange', () => setTimeout(() => closeNav(false), 80));

  document.querySelectorAll('.solution-switcher').forEach((switcher) => {
    const tabs = [...switcher.querySelectorAll('[data-tab-target]')];
    const panels = [...switcher.querySelectorAll('[data-tab-panel]')];
    const activate = (key, focus = false) => {
      tabs.forEach((tab) => {
        const active = tab.dataset.tabTarget === key;
        tab.classList.toggle('is-active', active);
        tab.setAttribute('aria-selected', String(active));
        tab.setAttribute('tabindex', active ? '0' : '-1');
        if (active && focus) tab.focus();
      });
      panels.forEach((panel) => {
        const active = panel.dataset.tabPanel === key;
        panel.classList.toggle('is-active', active);
        panel.hidden = !active;
      });
    };
    tabs.forEach((tab, index) => {
      tab.addEventListener('click', () => activate(tab.dataset.tabTarget));
      tab.addEventListener('keydown', (event) => {
        if (!['ArrowRight','ArrowLeft','Home','End'].includes(event.key)) return;
        event.preventDefault();
        let next = index;
        if (event.key === 'ArrowRight') next = (index + 1) % tabs.length;
        if (event.key === 'ArrowLeft') next = (index - 1 + tabs.length) % tabs.length;
        if (event.key === 'Home') next = 0;
        if (event.key === 'End') next = tabs.length - 1;
        activate(tabs[next].dataset.tabTarget, true);
      });
    });
  });

  const header = document.querySelector('.site-header');
  const onScroll = () => header?.classList.toggle('scrolled', window.scrollY > 20);
  onScroll();
  window.addEventListener('scroll', onScroll, { passive: true });

  const revealItems = [...document.querySelectorAll('[data-reveal]')];
  if ('IntersectionObserver' in window && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    const observer = new IntersectionObserver((entries, obs) => {
      entries.forEach((entry) => {
        if (!entry.isIntersecting) return;
        entry.target.classList.add('is-visible');
        obs.unobserve(entry.target);
      });
    }, { threshold: 0.08, rootMargin: '0px 0px -35px' });
    revealItems.forEach((item) => observer.observe(item));
  } else {
    revealItems.forEach((item) => item.classList.add('is-visible'));
  }
})();

// Cotativa Admin: camada de eventos para GA4/GTM/Google Ads.
(() => {
  window.dataLayer = window.dataLayer || [];
  const pushEvent = (name, payload = {}) => {
    const data = { event: name, page_path: location.pathname, ...payload };
    window.dataLayer.push(data);
    if (!window.COTATIVA_GTM_ACTIVE && typeof window.gtag === 'function') window.gtag('event', name, payload);
  };
  document.addEventListener('click', (event) => {
    const link = event.target.closest('a');
    if (!link) return;
    const href = link.getAttribute('href') || '';
    if (/wa\.me|api\.whatsapp\.com/i.test(href)) pushEvent('whatsapp_click', { link_url: href, link_text: (link.textContent || '').trim().slice(0, 120) });
    else if (href.startsWith('tel:')) pushEvent('phone_click', { link_url: href });
    else if (href.startsWith('mailto:')) pushEvent('email_click', { link_url: href });
    else if (link.classList.contains('btn')) pushEvent('cta_click', { link_url: href, link_text: (link.textContent || '').trim().slice(0, 120) });
  }, { passive: true });
  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (form && form.tagName === 'FORM') pushEvent('form_submit', { form_action: form.getAttribute('action') || location.pathname });
  });
})();

// Conversão confirmada após retorno bem-sucedido do formulário.
(() => {
  const params = new URLSearchParams(location.search);
  if (location.pathname.replace(/\/+$/, '') === '/contato' && params.get('status') === 'success') {
    const key = 'cotativa_lead_generated_' + location.pathname + location.search;
    if (!sessionStorage.getItem(key)) {
      window.dataLayer = window.dataLayer || [];
      window.dataLayer.push({ event: 'lead_generated', page_path: location.pathname, lead_source: 'contact_form' });
      if (!window.COTATIVA_GTM_ACTIVE && typeof window.gtag === 'function') window.gtag('event', 'generate_lead', { method: 'contact_form' });
      sessionStorage.setItem(key, '1');
    }
  }
})();


// v4.9.0 — Radar Cotativa horizontal rails.
document.addEventListener('click', event => {
  const button = event.target.closest('[data-radar-prev],[data-radar-next]');
  if (!button) return;
  const section = button.closest('.section,.radar-page,article');
  const rail = section?.querySelector('[data-radar-rail]');
  if (!rail) return;
  const card = rail.querySelector('.radar-mini-card');
  const step = card ? Math.max(240, card.getBoundingClientRect().width + 14) : Math.max(260, rail.clientWidth * .72);
  rail.scrollBy({left: button.hasAttribute('data-radar-prev') ? -step : step, behavior:'smooth'});
});


// v4.9.2 — Radar Experience: progressive reveal + reading progress.
(() => {
  const story=document.querySelector('[data-radar-story]');
  if(!story) return;
  const reveal=Array.from(story.querySelectorAll('[data-radar-reveal]'));
  const bar=story.querySelector('[data-radar-story-progress]');
  const reduce=window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if(reduce){ reveal.forEach(el=>el.classList.add('is-visible')); }
  else if('IntersectionObserver' in window){
    const io=new IntersectionObserver(entries=>{
      entries.forEach(entry=>{
        if(entry.isIntersecting){entry.target.classList.add('is-visible');io.unobserve(entry.target);}
      });
    },{threshold:.14,rootMargin:'0px 0px -7% 0px'});
    reveal.forEach(el=>io.observe(el));
  }else{reveal.forEach(el=>el.classList.add('is-visible'));}
  const update=()=>{
    if(!bar) return;
    const doc=document.documentElement;
    const max=Math.max(1,doc.scrollHeight-window.innerHeight);
    const pct=Math.max(0,Math.min(100,(window.scrollY/max)*100));
    bar.style.width=pct+'%';
  };
  update();
  window.addEventListener('scroll',update,{passive:true});
  window.addEventListener('resize',update);
})();


// v4.10.12 — Radar Topic Navigator: scalable directory + content search.
(() => {
  const root=document.querySelector('[data-radar-topic-nav]');
  if(!root) return;

  const input=root.querySelector('[data-radar-topic-search]');
  const clearButton=root.querySelector('[data-radar-search-clear]');
  const toggle=root.querySelector('[data-radar-topic-toggle]');
  const directory=root.querySelector('[data-radar-topic-directory]');
  const results=root.querySelector('[data-radar-search-results]');
  const resultList=root.querySelector('[data-radar-search-list]');
  const empty=root.querySelector('[data-radar-search-empty]');
  const resultCount=root.querySelector('[data-radar-result-count]');

  const normalize=(value='')=>String(value)
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g,'')
    .toLowerCase()
    .replace(/\s+/g,' ')
    .trim();

  const topicItems=[...root.querySelectorAll('[data-radar-directory-item]')].map((el)=>({
    type:'Tema',
    title:el.dataset.radarTopicName||el.querySelector('span')?.textContent?.trim()||'',
    meta:el.querySelector('small')?.textContent?.trim()||'',
    url:el.getAttribute('href')||'#',
    search:normalize(el.dataset.radarTopicName||el.textContent||'')
  }));

  const contentMap=new Map();
  document.querySelectorAll('[data-radar-searchable]').forEach((el)=>{
    const url=el.dataset.radarSearchUrl||'';
    if(!url||contentMap.has(url)) return;
    const title=el.dataset.radarSearchTitle||'';
    const category=el.dataset.radarSearchCategory||'Radar';
    const description=el.dataset.radarSearchDescription||'';
    contentMap.set(url,{
      type:'Conteúdo',
      title,
      meta:category+(description?' · '+description:''),
      category,
      url,
      search:normalize([title,category,description].join(' '))
    });
  });
  const contentItems=[...contentMap.values()];

  const closeDirectory=()=>{
    if(!directory||!toggle) return;
    directory.hidden=true;
    toggle.setAttribute('aria-expanded','false');
  };
  const hideResults=()=>{
    if(results) results.hidden=true;
    if(resultList) resultList.replaceChildren();
    if(empty) empty.hidden=true;
    if(resultCount) resultCount.textContent='';
  };
  const scoreItem=(item,query,tokens)=>{
    const title=normalize(item.title);
    if(title===query) return 0;
    if(title.startsWith(query)) return 1;
    if(title.includes(query)) return 2;
    if(tokens.every(token=>title.includes(token))) return 3;
    return 4;
  };
  const createResult=(item)=>{
    const a=document.createElement('a');
    a.className='radar-topic-result';
    a.href=item.url;

    const type=document.createElement('span');
    type.className='radar-topic-result-type';
    type.textContent=item.type;

    const strong=document.createElement('strong');
    strong.textContent=item.title;

    const small=document.createElement('small');
    small.textContent=item.meta;

    const arrow=document.createElement('em');
    arrow.textContent='Abrir →';

    a.append(type,strong,small,arrow);
    return a;
  };
  const runSearch=()=>{
    if(!input||!results||!resultList||!empty) return;
    const query=normalize(input.value);
    if(clearButton) clearButton.hidden=query==='';
    if(query===''){ hideResults(); return; }

    closeDirectory();
    const tokens=query.split(' ').filter(Boolean);
    const matches=(item)=>tokens.every(token=>item.search.includes(token));
    const topicMatches=topicItems.filter(matches).sort((a,b)=>scoreItem(a,query,tokens)-scoreItem(b,query,tokens)||a.title.localeCompare(b.title,'pt-BR')).slice(0,4);
    const contentMatches=contentItems.filter(matches).sort((a,b)=>scoreItem(a,query,tokens)-scoreItem(b,query,tokens)||a.title.localeCompare(b.title,'pt-BR')).slice(0,8);
    const total=topicItems.filter(matches).length+contentItems.filter(matches).length;

    resultList.replaceChildren(...[...topicMatches,...contentMatches].map(createResult));
    empty.hidden=topicMatches.length+contentMatches.length>0;
    if(resultCount) resultCount.textContent=total===1?'1 resultado':total+' resultados';
    results.hidden=false;
  };

  toggle?.addEventListener('click',()=>{
    if(!directory) return;
    const willOpen=directory.hidden;
    hideResults();
    if(input){input.value='';}
    if(clearButton) clearButton.hidden=true;
    directory.hidden=!willOpen;
    toggle.setAttribute('aria-expanded',String(willOpen));
  });

  input?.addEventListener('input',runSearch);
  input?.addEventListener('keydown',(event)=>{
    if(event.key==='Escape'){
      input.value='';
      if(clearButton) clearButton.hidden=true;
      hideResults();
      input.blur();
    }
  });

  clearButton?.addEventListener('click',()=>{
    if(!input) return;
    input.value='';
    clearButton.hidden=true;
    hideResults();
    input.focus();
  });

  root.querySelectorAll('[data-radar-topic-link],[data-radar-directory-item]').forEach((link)=>{
    link.addEventListener('click',()=>{
      closeDirectory();
      hideResults();
    });
  });

  document.addEventListener('click',(event)=>{
    if(!root.contains(event.target)){
      hideResults();
      closeDirectory();
    }
  });
})();
