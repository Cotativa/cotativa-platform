(()=>{
const root=document.querySelector('[data-site-intelligence]');
if(!root)return;

const tabButtons=[...root.querySelectorAll('[data-si-tab]')];
const tabPanels=[...root.querySelectorAll('[data-si-tab-panel]')];
if(tabButtons.length&&tabPanels.length){
  const valid=new Set(tabButtons.map(btn=>btn.dataset.siTab||'').filter(Boolean));
  const storeKey='cotativa.site-intelligence.tab:'+location.pathname+location.search;
  const hashTab=location.hash.startsWith('#si-')?location.hash.slice(4):'';
  let saved='';
  try{saved=sessionStorage.getItem(storeKey)||'';}catch(e){}
  const initial=valid.has(hashTab)?hashTab:(valid.has(saved)?saved:'overview');

  const activate=(key,updateUrl=false)=>{
    if(!valid.has(key))key='overview';
    tabButtons.forEach(btn=>{
      const active=(btn.dataset.siTab||'')===key;
      btn.classList.toggle('active',active);
      btn.setAttribute('aria-selected',active?'true':'false');
      btn.setAttribute('tabindex',active?'0':'-1');
      btn.setAttribute('role','tab');
    });
    tabPanels.forEach(panel=>{
      const active=(panel.dataset.siTabPanel||'')===key;
      panel.hidden=!active;
      panel.setAttribute('role','tabpanel');
      panel.setAttribute('aria-hidden',active?'false':'true');
    });
    try{sessionStorage.setItem(storeKey,key);}catch(e){}
    if(updateUrl){
      const url=new URL(location.href);
      url.hash='si-'+key;
      history.replaceState(null,'',url);
    }
  };

  tabButtons.forEach((btn,index)=>{
    btn.addEventListener('click',()=>activate(btn.dataset.siTab||'overview',true));
    btn.addEventListener('keydown',e=>{
      if(!['ArrowLeft','ArrowRight','Home','End'].includes(e.key))return;
      e.preventDefault();
      let next=index;
      if(e.key==='ArrowRight')next=(index+1)%tabButtons.length;
      if(e.key==='ArrowLeft')next=(index-1+tabButtons.length)%tabButtons.length;
      if(e.key==='Home')next=0;
      if(e.key==='End')next=tabButtons.length-1;
      tabButtons[next]?.focus();
      activate(tabButtons[next]?.dataset.siTab||'overview',true);
    });
  });
  window.addEventListener('hashchange',()=>{
    const key=location.hash.startsWith('#si-')?location.hash.slice(4):'';
    if(valid.has(key))activate(key,false);
  });
  activate(initial,false);
}


const historyCenter=root.querySelector('[data-si-history-center]');
if(historyCenter){
  // Filtering, searching and pagination are executed against the entire scan
  // history on the server; never silently limit search to the first 30 rows.
  const filters=[...historyCenter.querySelectorAll('[data-si-history-filter]')];
  const search=historyCenter.querySelector('[data-si-history-search]');
  const form=historyCenter.querySelector('[data-si-history-search-form]');
  const kpis=[...root.querySelectorAll('[data-si-history-kpi]')];
  filters.forEach(btn=>btn.addEventListener('click',()=>{
    const url=btn.dataset.siHistoryFilterUrl||'';
    if(url)location.assign(url);
  }));
  kpis.forEach(btn=>btn.addEventListener('click',()=>{
    const url=new URL(location.href);
    url.searchParams.set('history_status',btn.dataset.siHistoryKpi||'all');
    url.searchParams.set('history_page','1');
    url.hash='si-history-center';
    location.assign(url.href);
  }));
  search?.addEventListener('keydown',e=>{
    if(e.key==='Escape'){
      e.preventDefault();
      search.value='';
      form?.requestSubmit();
    }
  });
}

const askRoot=root.querySelector('[data-si-ask]');
if(askRoot){
  const form=askRoot.querySelector('[data-si-ask-form]');
  const thread=askRoot.querySelector('[data-si-ask-thread]');
  const status=askRoot.querySelector('[data-si-ask-status]');
  const submit=askRoot.querySelector('[data-si-ask-submit]');
  const endpoint=askRoot.dataset.endpoint||'';
  const textarea=form?.querySelector('textarea[name="question"]');
  const csrf=form?.querySelector('input[name="csrf"]')?.value||'';
  const scanId=Number(form?.querySelector('input[name="scan_id"]')?.value||0);

  const addTurn=(question,data)=>{
    thread?.querySelector('[data-si-ask-empty]')?.remove();
    const turn=document.createElement('article');turn.className='si-ask-turn';
    const q=document.createElement('div');q.className='si-ask-question';
    const qh=document.createElement('span');qh.textContent='Você';
    const qp=document.createElement('p');qp.textContent=question;
    q.append(qh,qp);

    const a=document.createElement('div');a.className='si-ask-answer';
    const ah=document.createElement('div');
    const al=document.createElement('span');al.textContent=data.source==='rules'?'Cotativa · Regras':'Cotativa · IA';
    const conf=document.createElement('em');conf.textContent=data.confidence||'—';
    ah.append(al,conf);
    const ap=document.createElement('p');ap.textContent=data.answer||'Sem resposta.';
    a.append(ah,ap);
    if(data.evidence_note){
      const note=document.createElement('small');note.textContent=data.evidence_note;a.append(note);
    }
    turn.append(q,a);thread?.append(turn);
    if(thread)thread.scrollTop=thread.scrollHeight;
  };

  const ask=async question=>{
    question=(question||'').trim();
    if(!question||!endpoint||!scanId)return;
    if(status){status.textContent='Cotativa está cruzando a pergunta com o diagnóstico…';status.classList.add('loading');}
    if(submit){submit.disabled=true;submit.textContent='Analisando…';}
    if(textarea)textarea.disabled=true;
    try{
      const response=await fetch(endpoint,{
        method:'POST',
        credentials:'same-origin',
        cache:'no-store',
        headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
        body:JSON.stringify({csrf,scan_id:scanId,question})
      });
      const data=await response.json().catch(()=>({}));
      if(!response.ok||!data.ok)throw new Error(data.message||'Não foi possível responder agora.');
      addTurn(question,data);
      if(textarea){textarea.value='';textarea.focus();}
      if(status){
        status.classList.remove('loading','error');
        status.textContent=data.source==='rules'
          ?'Resposta pelas Regras Cotativa; a IA não respondeu nesta tentativa.'
          :'Resposta baseada somente nos dados deste scan.';
      }
      if(Array.isArray(data.follow_up_suggestions)&&data.follow_up_suggestions.length){
        const bar=askRoot.querySelector('.si-ask-suggestions');
        if(bar){
          bar.innerHTML='';
          data.follow_up_suggestions.slice(0,5).forEach(label=>{
            const b=document.createElement('button');b.type='button';b.dataset.siAskSuggestion=label;b.textContent=label;bar.append(b);
          });
        }
      }
    }catch(err){
      if(status){status.classList.remove('loading');status.classList.add('error');status.textContent=err?.message||'Falha ao consultar a Cotativa.';}
    }finally{
      if(submit){submit.disabled=false;submit.textContent='Perguntar';}
      if(textarea)textarea.disabled=false;
    }
  };

  form?.addEventListener('submit',e=>{e.preventDefault();ask(textarea?.value||'');});
  textarea?.addEventListener('keydown',e=>{if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();form?.requestSubmit();}});
  askRoot.addEventListener('click',e=>{
    const btn=e.target.closest('[data-si-ask-suggestion]');
    if(!btn)return;
    const question=btn.dataset.siAskSuggestion||btn.textContent||'';
    if(textarea)textarea.value=question;
    ask(question);
  });
  if(thread)thread.scrollTop=thread.scrollHeight;
}

const connectionRoot=root.querySelector('[data-si-site-connection]');
if(connectionRoot){
  const connectionEndpoint=connectionRoot.dataset.endpoint||'';
  const connectionCsrf=connectionRoot.dataset.csrf||'';
  const connectionHost=connectionRoot.dataset.host||'';
  const connectionStatus=connectionRoot.querySelector('[data-si-connection-status]');
  const connectionForm=connectionRoot.querySelector('[data-si-connection-form]');

  const postConnection=async payload=>{
    const response=await fetch(connectionEndpoint,{
      method:'POST',
      credentials:'same-origin',
      cache:'no-store',
      headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
      body:JSON.stringify({csrf:connectionCsrf,...payload})
    });
    const data=await response.json().catch(()=>({}));
    if(!response.ok||!data.ok)throw new Error(data.message||'Falha na conexão autorizada.');
    return data;
  };

  connectionForm?.addEventListener('submit',async e=>{
    e.preventDefault();
    const submit=connectionForm.querySelector('button[type="submit"]');
    const oldLabel=submit?.textContent||'Validar e conectar';
    if(submit){submit.disabled=true;submit.textContent='Validando…';}
    if(connectionStatus){connectionStatus.textContent='Testando WordPress e permissões…';connectionStatus.classList.remove('error');}
    const fd=new FormData(connectionForm);
    try{
      const data=await postConnection({
        action:'connect',
        host:connectionHost,
        base_url:String(fd.get('base_url')||''),
        username:String(fd.get('username')||''),
        application_password:String(fd.get('application_password')||''),
        authorized:fd.get('authorized')==='1'
      });
      if(connectionStatus)connectionStatus.textContent=data.message||'Conectado.';
      const url=new URL(location.href);url.hash='si-corrections';history.replaceState(null,'',url);
      setTimeout(()=>location.reload(),500);
    }catch(err){
      if(submit){submit.disabled=false;submit.textContent=oldLabel;}
      if(connectionStatus){connectionStatus.textContent=err?.message||'Não foi possível conectar.';connectionStatus.classList.add('error');}
    }
  });

  connectionRoot.addEventListener('click',async e=>{
    const testBtn=e.target.closest('[data-si-connection-test]');
    const inventoryBtn=e.target.closest('[data-si-connection-inventory]');
    const revokeBtn=e.target.closest('[data-si-connection-revoke]');
    if(!testBtn&&!inventoryBtn&&!revokeBtn)return;
    const btn=testBtn||inventoryBtn||revokeBtn;
    const id=Number(btn.dataset.connectionId||0);
    if(!id)return;
    if(revokeBtn&&!window.confirm('Revogar esta autorização? A credencial criptografada será removida da Cotativa.'))return;
    const oldLabel=btn.textContent;
    btn.disabled=true;
    btn.textContent=testBtn?'Testando…':inventoryBtn?'Lendo WordPress…':'Revogando…';
    if(connectionStatus){
      connectionStatus.textContent=testBtn?'Validando credencial e permissões…':inventoryBtn?'Lendo conteúdo, tema e inventário interno sem alterar o site…':'Removendo autorização…';
      connectionStatus.classList.remove('error');
    }
    try{
      const payload={action:testBtn?'test':inventoryBtn?'inventory':'revoke',connection_id:id};
      if(inventoryBtn)payload.scan_id=Number(inventoryBtn.dataset.scanId||connectionRoot.dataset.scanId||0);
      const data=await postConnection(payload);
      if(connectionStatus)connectionStatus.textContent=data.message||'Conexão atualizada.';
      const url=new URL(location.href);url.hash='si-corrections';history.replaceState(null,'',url);
      setTimeout(()=>location.reload(),450);
    }catch(err){
      btn.disabled=false;btn.textContent=oldLabel;
      if(connectionStatus){connectionStatus.textContent=err?.message||'Falha na operação.';connectionStatus.classList.add('error');}
    }
  });
}

const correctionsRoot=root.querySelector('[data-si-corrections]');
if(correctionsRoot){
  const endpoint=correctionsRoot.dataset.endpoint||'';
  const fixEndpoint=correctionsRoot.dataset.fixEndpoint||'';
  const csrf=correctionsRoot.dataset.csrf||'';

  correctionsRoot.addEventListener('click',async e=>{
    const fixBtn=e.target.closest('[data-si-fix-generate]');
    if(fixBtn){
      const correctionId=Number(fixBtn.dataset.correctionId||0);
      const force=fixBtn.dataset.force==='1';
      if(!correctionId||!fixEndpoint)return;
      const card=fixBtn.closest('[data-correction-id]');
      const status=card?.querySelector('[data-si-fix-status]');
      const oldLabel=fixBtn.textContent;
      fixBtn.disabled=true;
      fixBtn.textContent='Gerando proposta…';
      if(status){status.textContent='Analisando apenas as evidências deste scan…';status.classList.remove('error');}
      try{
        const response=await fetch(fixEndpoint,{
          method:'POST',
          credentials:'same-origin',
          cache:'no-store',
          headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
          body:JSON.stringify({csrf,correction_id:correctionId,force})
        });
        const data=await response.json().catch(()=>({}));
        if(!response.ok||!data.ok)throw new Error(data.message||'Não foi possível gerar a proposta.');
        if(status)status.textContent=data.message||'Proposta gerada.';
        const url=new URL(location.href);
        url.hash='si-corrections';
        history.replaceState(null,'',url);
        setTimeout(()=>location.reload(),500);
      }catch(err){
        fixBtn.disabled=false;
        fixBtn.textContent=oldLabel;
        if(status){status.textContent=err?.message||'Falha ao gerar proposta.';status.classList.add('error');}
      }
      return;
    }

    const btn=e.target.closest('[data-si-correction-transition]');
    if(!btn)return;
    const correctionId=Number(btn.dataset.correctionId||0);
    const toState=btn.dataset.siCorrectionTransition||'';
    if(!correctionId||!toState||!endpoint)return;

    if(toState==='applied'){
      const ok=window.confirm('Isso apenas registra que a correção foi aplicada manualmente/externamente. O Site Intelligence não alterará o site. Continuar?');
      if(!ok)return;
    }

    const card=btn.closest('[data-correction-id]');
    const status=card?.querySelector('[data-si-correction-status]');
    const oldLabel=btn.textContent;
    btn.disabled=true;
    btn.textContent='Atualizando…';
    if(status){status.textContent='Salvando estado…';status.classList.remove('error');}

    try{
      const response=await fetch(endpoint,{
        method:'POST',
        credentials:'same-origin',
        cache:'no-store',
        headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
        body:JSON.stringify({csrf,correction_id:correctionId,to_state:toState})
      });
      const data=await response.json().catch(()=>({}));
      if(!response.ok||!data.ok)throw new Error(data.message||'Não foi possível atualizar a correção.');
      if(status)status.textContent=data.message||'Estado atualizado.';
      const url=new URL(location.href);
      url.hash='si-corrections';
      history.replaceState(null,'',url);
      setTimeout(()=>location.reload(),450);
    }catch(err){
      btn.disabled=false;
      btn.textContent=oldLabel;
      if(status){status.textContent=err?.message||'Falha ao atualizar.';status.classList.add('error');}
    }
  });
}

const scanId=Number(root.dataset.scanId||0);
const endpoint=root.dataset.statusEndpoint||'';
const waitBriefing=root.dataset.waitBriefing==='1';
if(!scanId||!endpoint)return;

const statusEl=root.querySelector('[data-si-status]'),stageEl=root.querySelector('[data-si-stage]'),percentEl=root.querySelector('[data-si-percent]'),trackEl=root.querySelector('[data-si-track]'),messageEl=root.querySelector('[data-si-message]');
const telemetryRoot=root.querySelector('[data-si-telemetry]'),telemetryUrls=root.querySelector('[data-si-telemetry-urls]'),telemetryPages=root.querySelector('[data-si-telemetry-pages]'),telemetryResources=root.querySelector('[data-si-telemetry-resources]'),telemetryErrors=root.querySelector('[data-si-telemetry-errors]'),telemetryLast=root.querySelector('[data-si-telemetry-last]'),telemetryBadge=root.querySelector('[data-si-telemetry-badge]'),eventFeed=root.querySelector('[data-si-event-feed]');
let stopped=false,lastStatus='';

const paintTelemetry=t=>{
  if(!t||!telemetryRoot)return;
  const done=Number(t.urls_done)||0,known=Math.max(Number(t.urls_known)||0,done);
  if(telemetryUrls)telemetryUrls.textContent=done+' / '+(known||'—');
  if(telemetryPages)telemetryPages.textContent=String(Number(t.pages_done)||0);
  if(telemetryResources)telemetryResources.textContent=String(Number(t.resources_done)||0);
  if(telemetryErrors)telemetryErrors.textContent=String(Number(t.errors)||0);
  const errorCard=telemetryErrors?.closest('article');
  if(errorCard)errorCard.classList.toggle('warn',(Number(t.errors)||0)>0);
  if(telemetryLast){
    let last='Aguardando o primeiro evento estruturado do crawler…';
    if(t.last_url){
      try{const u=new URL(t.last_url);last=u.pathname+(u.search?'?…':'');}catch(e){last=t.last_url;}
    }
    telemetryLast.textContent=last;
  }
  if(telemetryBadge){
    telemetryBadge.textContent=t.live?'EVENTOS ATIVOS':'AGUARDANDO EVENTOS';
    telemetryBadge.className='soft-tag '+(t.live?'ok':'pending');
  }
  if(eventFeed&&Array.isArray(t.events)){
    eventFeed.innerHTML='';
    t.events.slice(-8).forEach(ev=>{
      const row=document.createElement('div');row.className='event-'+(ev.event_type||'other');
      const dot=document.createElement('i');
      const label=document.createElement('span');label.textContent=ev.event_label||ev.event_type||'Evento';
      const item=document.createElement('strong');item.textContent=ev.display_url||'';
      const time=document.createElement('small');time.textContent=ev.created_at||'';
      row.append(dot,label,item,time);eventFeed.append(row);
    });
  }
};

const paint=s=>{if(!s)return;lastStatus=s.status||lastStatus;if(statusEl){statusEl.textContent=s.status_label||s.status||'';statusEl.className='pill '+(s.done?'on':(s.failed?'off':'pending'));}if(stageEl)stageEl.textContent=s.stage||'';if(percentEl)percentEl.textContent=(Number(s.percent)||0)+'%';if(trackEl)trackEl.style.width=Math.max(0,Math.min(100,Number(s.percent)||0))+'%';if(messageEl)messageEl.textContent=s.message||s.error||'';paintTelemetry(s.telemetry||null);};
async function poll(){if(stopped)return;try{const r=await fetch(endpoint,{credentials:'same-origin',cache:'no-store'});const j=await r.json();if(!r.ok||!j.ok)throw new Error(j.message||'Falha ao atualizar');paint(j.scan);
if(j.scan?.failed){stopped=true;setTimeout(()=>location.reload(),900);return;}
if(j.scan?.done){if(waitBriefing&&!j.scan?.briefing_ready){setTimeout(poll,4000);return;}stopped=true;setTimeout(()=>location.reload(),900);return;}}
catch(e){if(messageEl)messageEl.textContent=waitBriefing?'O AI Briefing continua no Worker; a atualização automática tentará novamente.':'Acompanhamento temporariamente indisponível; o diagnóstico continua no Worker.';}setTimeout(poll,4000);}
setTimeout(poll,1200);
})();
