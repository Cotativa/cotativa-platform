const app=document.querySelector('[data-prospector-app]');
if(app){
  const endpoint=app.dataset.endpoint;
  const csrf=app.dataset.csrf;
  const form=app.querySelector('[data-prospector-search]');
  const submit=app.querySelector('[data-prospector-submit]');
  const message=app.querySelector('[data-prospector-message]');
  const resultsEl=app.querySelector('[data-prospector-results]');
  const emptyEl=app.querySelector('[data-prospector-empty]');
  const titleEl=app.querySelector('[data-prospector-result-title]');
  const filterEl=app.querySelector('[data-prospector-filter]');
  const mapLabel=app.querySelector('[data-prospector-map-label]');
  const savedEl=app.querySelector('[data-prospector-saved]');
  const mapEl=document.getElementById('prospector-map');
  const bootstrapEl=document.getElementById('prospector-bootstrap');

  let bootstrap={saved:[],stats:{},history:[],strategy:{niches:[],regions:[],counts:{}},search_runs:[],search_run_total:0};
  try{bootstrap=JSON.parse(bootstrapEl?.textContent||'{}')||bootstrap;}catch{}
  let saved=Array.isArray(bootstrap.saved)?bootstrap.saved:[];
  // Full database totals are supplied by the server, not derived from the
  // first 100 leads rendered locally. Keep the last authoritative snapshot.
  let authoritativeStats=bootstrap.stats&&typeof bootstrap.stats==='object'
    ?{...bootstrap.stats}:{};
  let history=Array.isArray(bootstrap.history)?bootstrap.history:[];
  const historyWrap=app.querySelector('[data-prospector-history]');
  const historyChips=app.querySelector('[data-prospector-history-chips]');
  let strategy=bootstrap.strategy&&typeof bootstrap.strategy==='object'?bootstrap.strategy:{niches:[],regions:[],counts:{}};
  let searchRuns=Array.isArray(bootstrap.search_runs)?bootstrap.search_runs:[];
  let searchRunTotal=Math.max(Number(bootstrap.search_run_total)||0,searchRuns.length);
  const nicheForm=app.querySelector('[data-strategy-niche-form]');
  const regionForm=app.querySelector('[data-strategy-region-form]');
  const nicheList=app.querySelector('[data-strategy-niche-list]');
  const regionList=app.querySelector('[data-strategy-region-list]');
  const nichePick=app.querySelector('[data-prospector-niche-pick]');
  const regionPick=app.querySelector('[data-prospector-region-pick]');
  const runHistoryEl=app.querySelector('[data-prospector-run-history]');
  const runHistoryCount=app.querySelector('[data-run-history-count]');
  const localResearchBtn=app.querySelector('[data-prospector-local-run]');
  const localResearchProgress=app.querySelector('[data-prospector-local-progress]');
  const localBudgetSelect=app.querySelector('[data-prospector-local-budget]');
  const localBudgetSave=app.querySelector('[data-prospector-local-budget-save]');
  const localBudgetStatus=app.querySelector('[data-prospector-local-budget-status]');
  let localResearchBusy=false;
  const positiveHistoryRows=[...app.querySelectorAll('[data-positive-search-id]')];
  let currentResults=[];
  let currentSearch=null;
  let map=null;
  let maplibregl=null;
  let mapReady=false;
  let markers=[];
  let markerIndex=new Map();
  let selectedKey='';
  let overturePollToken=0;
  let siteIntelligencePollToken=0;

  const statuses={
    new:'Novo',
    analyzing:'Analisado',
    qualified:'Pronto para abordagem',
    prospected:'Abordagem iniciada',
    contacted:'Abordado',
    replied:'Respondeu',
    meeting:'Reunião',
    proposal:'Proposta',
    won:'Cliente',
    lost:'Perdido',
    discarded:'Descartado'
  };

  function text(v){return String(v??'').trim();}
  function companyKey(c){return text(c.source||'osm')+':'+text(c.source_type)+':'+text(c.source_id);}
  function leadKey(c){return companyKey(c);}
  function scoreClass(v){v=Number(v)||0;return v>=80?'hot':(v>=65?'medium':'');}
  function safeUrl(v){
    v=text(v);if(!v)return '';
    if(!/^https?:\/\//i.test(v))v='https://'+v;
    try{const u=new URL(v);return /^https?:$/.test(u.protocol)?u.href:'';}catch{return '';}
  }
  function googleMapsUrl(c){
    const parts=[text(c?.name),text(c?.address),text(c?.city),text(c?.state)].filter(Boolean);
    const query=parts.join(', ');
    if(!query)return '';
    return 'https://www.google.com/maps/search/?api=1&query='+encodeURIComponent(query);
  }
  function openGoogleListing(c){
    const url=googleMapsUrl(c);
    if(!url)return;
    const popup=window.open(url,'cotativa_google_place','popup=yes,width=1120,height=780,resizable=yes,scrollbars=yes');
    if(!popup)window.open(url,'_blank','noopener');
  }
  function updateSelectedCard(){
    resultsEl.querySelectorAll('.prospector-result-card').forEach(card=>{
      card.classList.toggle('is-selected',text(card.dataset.companyKey)===selectedKey);
    });
  }
  function focusCompany(c,{openPopup=true}={}){
    const pageX=window.scrollX;
    const pageY=window.scrollY;
    const listScroll=resultsEl.scrollTop;
    selectedKey=companyKey(c);
    updateSelectedCard();
    const lat=Number(c?.lat),lng=Number(c?.lng);
    if(!map||!mapReady||!lat||!lng)return;
    map.flyTo({center:[lng,lat],zoom:14.7,bearing:0,pitch:0,duration:720,essential:true});
    const marker=markerIndex.get(companyKey(c));
    if(marker&&openPopup){
      const popup=marker.getPopup?.();
      if(popup&&!popup.isOpen())marker.togglePopup();
    }
    requestAnimationFrame(()=>{
      resultsEl.scrollTop=listScroll;
      window.scrollTo(pageX,pageY);
    });
  }

  function phoneHref(v){return text(v).replace(/[^+\d]/g,'');}
  function whatsappPhone(v){
    let digits=text(v).replace(/\D/g,'').replace(/^0+/,'');
    if(!digits)return '';
    if((digits.length===10||digits.length===11)&&!digits.startsWith('55'))digits='55'+digits;
    return digits;
  }
  function whatsappUrl(phone,message=''){
    const p=whatsappPhone(phone);if(!p)return '';
    return 'https://wa.me/'+p+(text(message)?'?text='+encodeURIComponent(text(message)):'');
  }
  function mailtoUrl(email,subject='',body=''){
    const e=text(email);if(!e)return '';
    const q=[];
    if(text(subject))q.push('subject='+encodeURIComponent(text(subject)));
    if(text(body))q.push('body='+encodeURIComponent(text(body)));
    return 'mailto:'+encodeURIComponent(e)+(q.length?'?'+q.join('&'):'');
  }
  async function copyToClipboard(value){
    const v=String(value??'');
    if(!v)return false;
    try{await navigator.clipboard.writeText(v);return true;}catch{
      const ta=document.createElement('textarea');ta.value=v;ta.style.position='fixed';ta.style.opacity='0';document.body.append(ta);ta.select();
      const ok=document.execCommand('copy');ta.remove();return ok;
    }
  }

  async function markProspected(lead,channel=''){
    const id=Number(lead?.id||lead?.saved_id)||0;
    if(!id)return;
    if(channel==='WhatsApp'){
      try{
        const res=await post({action:'whatsapp_opened',lead_id:id,message:diagnosisWhatsAppMessage(lead)});
        if(res.lead){
          Object.assign(lead,res.lead);
          syncLeadEverywhere(res.lead);
        }
        if(res.stats)setStats(res.stats);else recomputeLocalStats();
        renderResults();renderSaved();renderMap();
        setMessage('WhatsApp aberto · abordagem iniciada registrada. Confirme depois se a mensagem foi realmente enviada.');
      }catch(err){
        setMessage('WhatsApp aberto, mas não consegui registrar a abordagem: '+(err.message||'erro desconhecido'),true);
      }
      return;
    }
    if(['prospected','contacted','replied','meeting','proposal','won'].includes(text(lead.status||lead.saved_status)))return;
    try{
      const res=await post({action:'status',lead_id:id,status:'prospected'});
      if(res.lead){
        Object.assign(lead,res.lead);
        syncLeadEverywhere(res.lead);
      }
      if(res.stats)setStats(res.stats);else recomputeLocalStats();
      renderResults();renderSaved();renderMap();
      setMessage('Abordagem iniciada'+(channel?' via '+channel:'')+'.');
    }catch(err){
      setMessage('Contato aberto, mas não consegui registrar a abordagem: '+(err.message||'erro desconhecido'),true);
    }
  }

  async function markWhatsAppSent(lead,button=null){
    const id=Number(lead?.id||lead?.saved_id)||0;
    if(!id)return;
    const old=button?.textContent||'✓ Marcar como enviado';
    if(button){button.disabled=true;button.textContent='Registrando…';}
    try{
      const res=await post({action:'whatsapp_sent',lead_id:id,message:diagnosisWhatsAppMessage(lead)});
      if(res.lead){
        Object.assign(lead,res.lead);
        syncLeadEverywhere(res.lead);
      }
      if(res.stats)setStats(res.stats);else recomputeLocalStats();
      renderResults();renderSaved();renderMap();
      setMessage('WhatsApp confirmado como enviado · empresa marcada como Abordada.');
      if(button){button.textContent='Enviado ✓';}
    }catch(err){
      if(button){button.disabled=false;button.textContent=old;}
      setMessage(err.message||'Não foi possível confirmar o envio do WhatsApp.',true);
    }
  }

  function diagnosisWhatsAppMessage(lead){
    const outreach=lead?.intelligence?.analysis?.outreach||{};
    if(text(outreach.whatsapp_message))return text(outreach.whatsapp_message).slice(0,1200);

    const name=text(lead?.name)||'sua empresa';
    const city=text(lead?.city);
    const category=text(lead?.category)||'empresas do seu segmento';
    return [
      'Olá! Tudo bem? Estava pesquisando '+category+(city?' em '+city:' na região')+' e conheci a '+name+'.',
      '',
      'A Cotativa trabalha com pequenas empresas que querem crescer no digital começando com investimento acessível.',
      '',
      'Hoje dá para começar com um site profissional a partir de R$ 500, com domínio e hospedagem, e campanhas no Google a partir de R$ 18/dia de mídia.',
      '',
      'A ideia é começar pequeno, buscar mais procura e orçamentos qualificados e ampliar conforme fizer sentido.',
      '',
      'Se quiser, posso te mostrar de forma objetiva por onde eu começaria na '+name+'.',
      '',
      'Cotativa · O meu negócio é vender o seu.'
    ].join('\n').slice(0,1200);
  }

  async function sendInternalEmail(lead,button=null){
    const id=Number(lead?.id||lead?.saved_id)||0;
    const email=text(lead?.email);
    if(!id||!email)return;
    if(!window.confirm('Enviar agora a análise comercial para '+email+' usando o e-mail interno da Cotativa?'))return;
    const old=button?.textContent||'Enviar oportunidade por e-mail';
    if(button){button.disabled=true;button.textContent='Enviando…';}
    setMessage('Enviando oportunidade para '+email+' pelo SMTP interno da Cotativa…');
    try{
      const res=await post({action:'send_outreach_email',lead_id:id});
      if(res.lead){
        Object.assign(lead,res.lead);
        syncLeadEverywhere(res.lead);
      }
      if(res.stats)setStats(res.stats);else recomputeLocalStats();
      renderResults();renderSaved();renderMap();
      setMessage('E-mail enviado para '+email+' · empresa marcada como Abordada.');
      if(res.lead)showDiagnosis(res.lead);
    }catch(err){
      if(button){button.disabled=false;button.textContent=old;}
      setMessage(err.message||'Não foi possível enviar o e-mail interno.',true);
    }
  }

  function historyKey(item){
    return [text(item.segment).toLowerCase(),text(item.location).toLowerCase(),Number(item.radius_km)||20].join('|');
  }

  function rememberSearch(item){
    if(!item)return;
    const normalized={
      id:Number(item.id)||0,
      segment:text(item.segment),
      location:text(item.location||item.location_text),
      radius_km:Number(item.radius_km)||20,
      result_count:Number(item.result_count??item.count)||0,
      searched_at:text(item.searched_at)||new Date().toISOString()
    };
    if(!normalized.segment||!normalized.location)return;
    const key=historyKey(normalized);
    history=[normalized,...history.filter(x=>historyKey(x)!==key)].slice(0,12);
    renderHistory();
  }

  function renderHistory(){
    if(!historyWrap||!historyChips)return;
    historyChips.innerHTML='';
    const usable=history.filter(x=>text(x.segment)&&text(x.location)).slice(0,12);
    historyWrap.hidden=!usable.length;
    usable.forEach(item=>{
      const btn=document.createElement('button');
      btn.type='button';
      btn.className='prospector-history-chip';
      btn.title='Repetir esta busca';
      const main=document.createElement('span');
      main.textContent=text(item.segment)+' · '+text(item.location);
      const meta=document.createElement('small');
      meta.textContent=(Number(item.radius_km)||20)+' km'+(Number(item.result_count)>0?' · '+Number(item.result_count)+' resultado(s)':'');
      btn.append(main,meta);
      btn.addEventListener('click',()=>{
        const segmentInput=form.querySelector('[name="segment"]');
        const locationInput=form.querySelector('[name="location"]');
        const radiusInput=form.querySelector('[name="radius_km"]');
        if(segmentInput)segmentInput.value=text(item.segment);
        if(locationInput)locationInput.value=text(item.location);
        if(radiusInput)radiusInput.value=String(Number(item.radius_km)||20);
        setMessage('Repetindo busca: '+text(item.segment)+' · '+text(item.location)+' · '+(Number(item.radius_km)||20)+' km…');
        form.requestSubmit();
      });
      historyChips.append(btn);
    });
  }

  function strategyPriorityLabel(v){
    v=Number(v)||3;
    return v===1?'Máxima':v===2?'Alta':v===4?'Baixa':v===5?'Mínima':'Normal';
  }

  function resetStrategyForm(kind){
    const f=kind==='niche'?nicheForm:regionForm;
    if(!f)return;
    f.reset();
    const id=f.querySelector('[name="id"]');if(id)id.value='0';
    const active=f.querySelector('[name="active"]');if(active)active.checked=true;
    const priority=f.querySelector('[name="priority"]');if(priority)priority.value='3';
    if(kind==='region'){
      const city=f.querySelector('[name="city"]');if(city)city.value='São Paulo';
      const state=f.querySelector('[name="state"]');if(state)state.value='SP';
      const radius=f.querySelector('[name="radius_km"]');if(radius)radius.value='10';
    }
    const cancel=f.querySelector('[data-strategy-cancel]');if(cancel)cancel.hidden=true;
    const aiNote=f.querySelector('[data-strategy-ai-note]');if(aiNote){aiNote.hidden=true;aiNote.textContent='';}
    updateStrategyAiButtons();
  }

  function updateStrategyAiButtons(){
    if(nicheForm){
      const btn=nicheForm.querySelector('[data-strategy-ai="niche"]');
      const hasName=!!text(nicheForm.querySelector('[name="name"]')?.value);
      if(btn)btn.textContent=hasName?'✨ IA · Completar este nicho':'✨ IA · Sugerir novo nicho';
    }
    if(regionForm){
      const btn=regionForm.querySelector('[data-strategy-ai="region"]');
      const hasRegion=!!text(regionForm.querySelector('[name="name"]')?.value)||!!text(regionForm.querySelector('[name="location_text"]')?.value);
      if(btn)btn.textContent=hasRegion?'✨ IA · Completar esta região':'✨ IA · Sugerir novo bairro';
    }
  }

  async function strategyAiAssist(kind,button){
    const f=kind==='niche'?nicheForm:regionForm;
    if(!f)return;
    const fd=new FormData(f);
    const payload={};
    for(const [key,value] of fd.entries()){
      if(key==='id'||key==='active')continue;
      payload[key]=String(value??'');
    }
    const note=f.querySelector('[data-strategy-ai-note]');
    const completing=kind==='niche'
      ?!!text(f.querySelector('[name="name"]')?.value)
      :(!!text(f.querySelector('[name="name"]')?.value)||!!text(f.querySelector('[name="location_text"]')?.value));
    const old=button?.textContent||(kind==='niche'
      ?(completing?'✨ IA · Completar este nicho':'✨ IA · Sugerir novo nicho')
      :(completing?'✨ IA · Completar esta região':'✨ IA · Sugerir novo bairro'));
    if(button){button.disabled=true;button.textContent=completing?'✨ IA completando…':'✨ IA escolhendo…';}
    if(note){note.hidden=false;note.textContent=completing
      ?'A IA está lendo sua estratégia atual e completando este cadastro sem sobrescrever o que já faz sentido.'
      :'A IA está comparando o que já existe e escolhendo uma oportunidade nova. Nada será salvo automaticamente.';}
    setMessage(kind==='niche'
      ?(completing?'Cotativa IA completando este nicho…':'Cotativa IA procurando um novo nicho…')
      :(completing?'Cotativa IA completando esta região…':'Cotativa IA procurando um novo bairro de São Paulo…'));

    try{
      const res=await post({action:'strategy_ai_assist',kind,payload:JSON.stringify(payload)});
      const s=res.suggestion||{};
      if(kind==='niche'){
        const name=f.querySelector('[name="name"]');if(name&&text(s.name))name.value=text(s.name);
        const variations=f.querySelector('[name="variations"]');if(variations&&Array.isArray(s.variations))variations.value=s.variations.map(text).filter(Boolean).join('\n');
        const priority=f.querySelector('[name="priority"]');if(priority)priority.value=String(Number(s.priority)||3);
        const notes=f.querySelector('[name="notes"]');if(notes&&text(s.notes))notes.value=text(s.notes);
      }else{
        ['name','location_text','city','state'].forEach(key=>{
          const el=f.querySelector('[name="'+key+'"]');
          if(el&&text(s[key]))el.value=text(s[key]);
        });
        const radius=f.querySelector('[name="radius_km"]');if(radius)radius.value=String(Number(s.radius_km)||10);
        const priority=f.querySelector('[name="priority"]');if(priority)priority.value=String(Number(s.priority)||3);
        const notes=f.querySelector('[name="notes"]');if(notes&&text(s.notes))notes.value=text(s.notes);
      }
      if(note){
        const reason=text(s.reason);
        const model=text(s.model);
        note.innerHTML='';
        const strong=document.createElement('strong');strong.textContent=s.mode==='suggest'?'Nova sugestão da Cotativa IA':'Cadastro completado pela Cotativa IA';
        const span=document.createElement('span');span.textContent=reason||(s.mode==='suggest'?'Nova opção sugerida. Revise antes de salvar.':'Cadastro completado. Revise antes de salvar.');
        note.append(strong,span);
        if(model){const small=document.createElement('small');small.textContent='Modelo: '+model+' · sugestão não salva';note.append(small);}
      }
      setMessage(res.message||'Sugestão da IA aplicada ao formulário. Revise antes de salvar.');
    }catch(err){
      if(note){note.hidden=false;note.textContent=err.message||'A IA não conseguiu completar este cadastro agora.';}
      setMessage(err.message||'A IA não conseguiu completar este cadastro agora.',true);
    }finally{
      if(button){button.disabled=false;button.textContent=old;}
      updateStrategyAiButtons();
    }
  }

  function updateStrategyCounts(){
    const counts=strategy.counts||{};
    ['niches','regions','combinations'].forEach(key=>{
      const el=app.querySelector('[data-strategy-count="'+key+'"]');
      if(el)el.textContent=new Intl.NumberFormat('pt-BR').format(Number(counts[key])||0);
    });
  }

  function strategyButton(label,cls,onClick){
    const b=document.createElement('button');b.type='button';b.className='btn '+cls;b.textContent=label;b.addEventListener('click',onClick);return b;
  }

  function renderStrategy(){
    strategy.niches=Array.isArray(strategy.niches)?strategy.niches:[];
    strategy.regions=Array.isArray(strategy.regions)?strategy.regions:[];
    updateStrategyCounts();

    if(nicheList){
      nicheList.innerHTML='';
      if(!strategy.niches.length){
        const empty=document.createElement('div');empty.className='prospector-strategy-empty';empty.innerHTML='<strong>Nenhum nicho cadastrado</strong><span>Cadastre qualquer serviço ou segmento que queira prospectar.</span>';nicheList.append(empty);
      }
      strategy.niches.forEach(niche=>{
        const card=document.createElement('article');card.className='prospector-strategy-item'+(niche.active?'':' is-off');
        const copy=document.createElement('div');copy.className='prospector-strategy-item-copy';
        const head=document.createElement('div');head.className='prospector-strategy-item-title';
        const title=document.createElement('strong');title.textContent=text(niche.name);
        const badge=document.createElement('span');badge.textContent=niche.active?'ATIVO':'PAUSADO';badge.className='pill '+(niche.active?'on':'');
        head.append(title,badge);
        const meta=document.createElement('small');meta.textContent='Prioridade '+strategyPriorityLabel(niche.priority)+' · '+(Array.isArray(niche.terms)?niche.terms.filter(t=>t.active).length:0)+' variação(ões)';
        copy.append(head,meta);
        const terms=document.createElement('div');terms.className='prospector-strategy-terms';
        (Array.isArray(niche.terms)?niche.terms:[]).filter(t=>t.active).slice(0,10).forEach(t=>{const s=document.createElement('span');s.textContent=text(t.term);terms.append(s);});
        if(terms.children.length)copy.append(terms);
        const actions=document.createElement('div');actions.className='prospector-strategy-item-actions';
        actions.append(
          strategyButton('Editar','ghost',()=>{
            if(!nicheForm)return;
            nicheForm.querySelector('[name="id"]').value=String(Number(niche.id)||0);
            nicheForm.querySelector('[name="name"]').value=text(niche.name);
            nicheForm.querySelector('[name="variations"]').value=(Array.isArray(niche.terms)?niche.terms.filter(t=>t.active).map(t=>t.term):[]).join('\n');
            nicheForm.querySelector('[name="priority"]').value=String(Number(niche.priority)||3);
            nicheForm.querySelector('[name="active"]').checked=!!niche.active;
            nicheForm.querySelector('[name="notes"]').value=text(niche.notes);
            const cancel=nicheForm.querySelector('[data-strategy-cancel]');if(cancel)cancel.hidden=false;
            updateStrategyAiButtons();
            nicheForm.scrollIntoView({behavior:'smooth',block:'center'});
          }),
          strategyButton(niche.active?'Pausar':'Ativar',niche.active?'ghost':'primary',async()=>{
            try{
              const res=await post({action:'strategy_toggle',kind:'niche',id:Number(niche.id)||0,active:niche.active?0:1});
              strategy=res.strategy||strategy;renderStrategy();setMessage(res.message||'Estratégia atualizada.');
            }catch(err){setMessage(err.message||'Não foi possível atualizar o nicho.',true);}
          })
        );
        card.append(copy,actions);nicheList.append(card);
      });
    }

    if(regionList){
      regionList.innerHTML='';
      if(!strategy.regions.length){
        const empty=document.createElement('div');empty.className='prospector-strategy-empty';empty.innerHTML='<strong>Nenhuma região cadastrada</strong><span>Cadastre bairros, cidades ou qualquer área que queira trabalhar.</span>';regionList.append(empty);
      }
      strategy.regions.forEach(region=>{
        const card=document.createElement('article');card.className='prospector-strategy-item'+(region.active?'':' is-off');
        const copy=document.createElement('div');copy.className='prospector-strategy-item-copy';
        const head=document.createElement('div');head.className='prospector-strategy-item-title';
        const title=document.createElement('strong');title.textContent=text(region.name);
        const badge=document.createElement('span');badge.textContent=region.active?'ATIVA':'PAUSADA';badge.className='pill '+(region.active?'on':'');
        head.append(title,badge);
        const meta=document.createElement('small');meta.textContent=text(region.location_text)+' · '+(Number(region.radius_km)||10)+' km · prioridade '+strategyPriorityLabel(region.priority);
        copy.append(head,meta);
        const actions=document.createElement('div');actions.className='prospector-strategy-item-actions';
        actions.append(
          strategyButton('Editar','ghost',()=>{
            if(!regionForm)return;
            ['id','name','location_text','city','state','radius_km','priority','notes'].forEach(key=>{const el=regionForm.querySelector('[name="'+key+'"]');if(el)el.value=String(region[key]??'');});
            regionForm.querySelector('[name="active"]').checked=!!region.active;
            const cancel=regionForm.querySelector('[data-strategy-cancel]');if(cancel)cancel.hidden=false;
            updateStrategyAiButtons();
            regionForm.scrollIntoView({behavior:'smooth',block:'center'});
          }),
          strategyButton(region.active?'Pausar':'Ativar',region.active?'ghost':'primary',async()=>{
            try{
              const res=await post({action:'strategy_toggle',kind:'region',id:Number(region.id)||0,active:region.active?0:1});
              strategy=res.strategy||strategy;renderStrategy();setMessage(res.message||'Estratégia atualizada.');
            }catch(err){setMessage(err.message||'Não foi possível atualizar a região.',true);}
          })
        );
        card.append(copy,actions);regionList.append(card);
      });
    }

    if(nichePick){
      const selected=Number(nichePick.value)||0;
      nichePick.innerHTML='<option value="0">Digitar manualmente</option>';
      strategy.niches.filter(n=>n.active).forEach(n=>{
        const o=document.createElement('option');o.value=String(n.id);o.textContent=n.name+' · prioridade '+strategyPriorityLabel(n.priority);nichePick.append(o);
      });
      nichePick.value=strategy.niches.some(n=>Number(n.id)===selected&&n.active)?String(selected):'0';
    }
    if(regionPick){
      const selected=Number(regionPick.value)||0;
      regionPick.innerHTML='<option value="0">Digitar manualmente</option>';
      strategy.regions.filter(r=>r.active).forEach(r=>{
        const o=document.createElement('option');o.value=String(r.id);o.textContent=r.name+' · '+r.radius_km+' km';regionPick.append(o);
      });
      regionPick.value=strategy.regions.some(r=>Number(r.id)===selected&&r.active)?String(selected):'0';
    }
  }

  function upsertSearchRun(run){
    if(!run||!Number(run.id))return;
    const id=Number(run.id);
    const existed=searchRuns.some(r=>Number(r.id)===id);
    searchRuns=[run,...searchRuns.filter(r=>Number(r.id)!==id)].slice(0,30);
    if(!existed)searchRunTotal++;
    renderSearchRuns();
  }

  function renderSearchRuns(){
    if(!runHistoryEl)return;
    runHistoryEl.innerHTML='';
    if(runHistoryCount)runHistoryCount.textContent=searchRunTotal+' execuções';
    if(!searchRuns.length){
      const empty=document.createElement('div');empty.className='prospector-strategy-empty';empty.innerHTML='<strong>Nenhuma execução registrada</strong><span>As próximas pesquisas ficarão registradas aqui, inclusive quando reutilizarem cache.</span>';runHistoryEl.append(empty);return;
    }
    searchRuns.slice(0,30).forEach(run=>{
      const row=document.createElement('article');row.className='prospector-run-row';
      const main=document.createElement('div');main.className='prospector-run-main';
      const title=document.createElement('strong');title.textContent=text(run.segment)+' × '+text(run.location_text);
      const meta=document.createElement('small');
      const when=text(run.completed_at||run.created_at||run.started_at);
      meta.textContent=(text(run.niche_name)||'Busca livre')+' · '+(text(run.region_name)||'Região livre')+' · '+(Number(run.radius_km)||0)+' km'+(when?' · '+when:'');
      main.append(title,meta);
      const source=document.createElement('div');source.className='prospector-run-source';
      const s=document.createElement('span');s.textContent=text(run.source)||'Fonte';
      const cache=document.createElement('small');cache.textContent=Number(run.cache_hit)?'CACHE':'NOVA COLETA';
      source.append(s,cache);
      const metrics=document.createElement('div');metrics.className='prospector-run-metrics';
      [
        ['Encontradas',run.result_count],
        ['Novas',run.new_count],
        ['Já conhecidas',run.existing_count],
        ['Salvas',run.saved_count]
      ].forEach(([label,value])=>{const d=document.createElement('div');const b=document.createElement('b');b.textContent=String(Number(value)||0);const small=document.createElement('span');small.textContent=label;d.append(b,small);metrics.append(d);});
      row.append(main,source,metrics);runHistoryEl.append(row);
    });
  }

  if(nicheForm){
    nicheForm.addEventListener('submit',async ev=>{
      ev.preventDefault();const fd=new FormData(nicheForm);const btn=nicheForm.querySelector('button[type="submit"]');const old=btn?.textContent||'Salvar nicho';
      if(btn){btn.disabled=true;btn.textContent='Salvando…';}
      try{
        const res=await post({action:'strategy_niche_save',id:fd.get('id')||0,name:fd.get('name')||'',variations:fd.get('variations')||'',priority:fd.get('priority')||3,active:nicheForm.querySelector('[name="active"]')?.checked?1:0,notes:fd.get('notes')||''});
        strategy=res.strategy||strategy;resetStrategyForm('niche');renderStrategy();setMessage(res.message||'Nicho salvo.');
      }catch(err){setMessage(err.message||'Não foi possível salvar o nicho.',true);}
      finally{if(btn){btn.disabled=false;btn.textContent=old;}}
    });
  }
  if(regionForm){
    regionForm.addEventListener('submit',async ev=>{
      ev.preventDefault();const fd=new FormData(regionForm);const btn=regionForm.querySelector('button[type="submit"]');const old=btn?.textContent||'Salvar região';
      if(btn){btn.disabled=true;btn.textContent='Salvando…';}
      try{
        const res=await post({action:'strategy_region_save',id:fd.get('id')||0,name:fd.get('name')||'',location_text:fd.get('location_text')||'',city:fd.get('city')||'',state:fd.get('state')||'',radius_km:fd.get('radius_km')||10,priority:fd.get('priority')||3,active:regionForm.querySelector('[name="active"]')?.checked?1:0,notes:fd.get('notes')||''});
        strategy=res.strategy||strategy;resetStrategyForm('region');renderStrategy();setMessage(res.message||'Região salva.');
      }catch(err){setMessage(err.message||'Não foi possível salvar a região.',true);}
      finally{if(btn){btn.disabled=false;btn.textContent=old;}}
    });
  }
  updateStrategyAiButtons();
  nicheForm?.querySelector('[name="name"]')?.addEventListener('input',updateStrategyAiButtons);
  regionForm?.querySelector('[name="name"]')?.addEventListener('input',updateStrategyAiButtons);
  regionForm?.querySelector('[name="location_text"]')?.addEventListener('input',updateStrategyAiButtons);
  app.querySelectorAll('[data-strategy-ai]').forEach(btn=>btn.addEventListener('click',()=>strategyAiAssist(btn.dataset.strategyAi||'',btn)));
  app.querySelectorAll('[data-strategy-new]').forEach(btn=>btn.addEventListener('click',()=>resetStrategyForm(btn.dataset.strategyNew||'')));
  app.querySelectorAll('[data-strategy-cancel]').forEach(btn=>btn.addEventListener('click',()=>resetStrategyForm(btn.dataset.strategyCancel||'')));

  nichePick?.addEventListener('change',()=>{
    const id=Number(nichePick.value)||0;
    const niche=strategy.niches.find(n=>Number(n.id)===id);
    const segmentInput=form.querySelector('[name="segment"]');
    const hidden=form.querySelector('[name="niche_id"]');
    if(hidden)hidden.value=String(id);
    if(niche&&segmentInput)segmentInput.value=text(niche.name);
  });
  regionPick?.addEventListener('change',()=>{
    const id=Number(regionPick.value)||0;
    const region=strategy.regions.find(r=>Number(r.id)===id);
    const locationInput=form.querySelector('[name="location"]');
    const radiusInput=form.querySelector('[name="radius_km"]');
    const hidden=form.querySelector('[name="region_id"]');
    if(hidden)hidden.value=String(id);
    if(region){
      if(locationInput)locationInput.value=text(region.location_text);
      if(radiusInput)radiusInput.value=String(Number(region.radius_km)||10);
    }
  });
  form.querySelector('[name="segment"]')?.addEventListener('input',()=>{
    const id=Number(nichePick?.value)||0;if(!id)return;
    const niche=strategy.niches.find(n=>Number(n.id)===id);
    if(niche&&text(form.querySelector('[name="segment"]')?.value)!==text(niche.name)){
      nichePick.value='0';const hidden=form.querySelector('[name="niche_id"]');if(hidden)hidden.value='0';
    }
  });
  form.querySelector('[name="location"]')?.addEventListener('input',()=>{
    const id=Number(regionPick?.value)||0;if(!id)return;
    const region=strategy.regions.find(r=>Number(r.id)===id);
    if(region&&text(form.querySelector('[name="location"]')?.value)!==text(region.location_text)){
      regionPick.value='0';const hidden=form.querySelector('[name="region_id"]');if(hidden)hidden.value='0';
    }
  });

  function scoreLabel(v){
    v=Number(v)||0;
    if(v>=85)return 'Muito quente';
    if(v>=70)return 'Quente';
    if(v>=55)return 'Potencial';
    return 'Monitorar';
  }
  function syncLeadEverywhere(lead){
    const idx=saved.findIndex(x=>Number(x.id)===Number(lead.id));
    if(idx>=0)saved[idx]=lead;else saved.unshift(lead);
    const result=currentResults.find(x=>
      (lead.source||'osm')===text(x.source||'osm') &&
      text(lead.source_type)===text(x.source_type) &&
      text(lead.source_id)===text(x.source_id)
    );
    if(result){
      result.saved_id=lead.id;
      result.saved_status=lead.status;
      result.score=lead.score;
      result.category=lead.category;
      result.client=lead.client||null;
      result.intelligence=lead.intelligence||{};
    }
  }
  async function pollSiteIntelligence(lead,token){
    const leadId=Number(lead?.id||lead?.saved_id)||0;
    if(!leadId)return;
    const started=Date.now();
    while(token===siteIntelligencePollToken && Date.now()-started<180000){
      await new Promise(resolve=>setTimeout(resolve,4500));
      if(token!==siteIntelligencePollToken)return;
      try{
        const res=await post({action:'site_intelligence_status',lead_id:leadId});
        if(!res.lead)continue;
        syncLeadEverywhere(res.lead);
        const si=res.lead?.intelligence?.site_intelligence||{};
        const st=text(si.scan_status);
        if(st==='done'||st==='failed'||st==='error'){
          renderResults();renderSaved();renderMap();
          if(document.querySelector('[data-prospector-modal].is-open'))showDiagnosis(res.lead);
          setMessage(st==='done'
            ?'Site Intelligence concluído para '+(res.lead.name||'a empresa')+' · '+(Number(si.urls)||0)+' URLs analisadas.'
            :'O scan técnico terminou com falha; o diagnóstico comercial continua disponível.',st!=='done');
          return;
        }
      }catch(err){
        setMessage('Diagnóstico comercial pronto; o acompanhamento do scan técnico tentará novamente.',false);
      }
    }
  }

  async function restartSiteIntelligence(lead,button=null){
    const leadId=Number(lead?.id||lead?.saved_id)||0;
    if(!leadId)return;
    const old=button?.textContent||'Reiniciar diagnóstico';
    if(button){button.disabled=true;button.textContent='Reiniciando…';}
    setMessage('Encerrando o scan anterior e iniciando um diagnóstico limpo para '+(lead.name||'a empresa')+'…');
    try{
      const res=await post({action:'restart_site_intelligence',lead_id:leadId});
      if(res.lead){
        Object.assign(lead,res.lead);
        syncLeadEverywhere(res.lead);
      }
      renderResults();renderSaved();renderMap();
      const current=res.lead||lead;
      setMessage(text(res.message)||'Novo diagnóstico técnico iniciado.');
      showDiagnosis(current);
    }catch(err){
      if(button){button.disabled=false;button.textContent=old;}
      setMessage(err.message||'Não foi possível reiniciar o diagnóstico técnico.',true);
    }
  }

  async function forceSiteIntelligence(lead,button=null){
    const leadId=Number(lead?.id||lead?.saved_id)||0;
    if(!leadId)return;
    const old=button?.textContent||'Aprofundar agora';
    if(button){button.disabled=true;button.textContent='Iniciando…';}
    setMessage('Iniciando aprofundamento técnico para '+(lead.name||'a empresa')+'…');
    try{
      const res=await post({action:'force_site_intelligence',lead_id:leadId});
      if(res.lead){
        Object.assign(lead,res.lead);
        syncLeadEverywhere(res.lead);
      }
      renderResults();renderSaved();renderMap();
      const current=res.lead||lead;
      setMessage(text(res.message)||'Aprofundamento técnico iniciado.');
      showDiagnosis(current);
    }catch(err){
      if(button){button.disabled=false;button.textContent=old;}
      setMessage(err.message||'Não foi possível aprofundar o diagnóstico técnico.',true);
    }
  }

  function showDiagnosis(lead){
    const intel=lead?.intelligence||{};
    const analysis=intel.analysis||{};
    const audit=intel.website_audit||{};
    const outreach=analysis.outreach||{};
    const siteIntelligence=intel.site_intelligence||{};
    const depthPolicy=siteIntelligence.policy||{};
    const technicalOverlay=intel.technical_overlay||{};
    const outreachTechnicalCurrent=!technicalOverlay.applied
      || (Number(outreach.technical_scan_id)||0)===(Number(technicalOverlay.scan_id)||0);
    let modal=document.querySelector('[data-prospector-modal]');
    if(!modal){
      modal=document.createElement('div');
      modal.className='prospector-modal';
      modal.dataset.prospectorModal='';
      modal.innerHTML='<div class="prospector-modal-backdrop" data-prospector-close></div><section class="prospector-modal-card"><button class="prospector-modal-x" type="button" data-prospector-close aria-label="Fechar">×</button><div data-prospector-modal-body></div></section>';
      document.body.append(modal);
      modal.addEventListener('click',ev=>{if(ev.target.closest('[data-prospector-close]')){modal.classList.remove('is-open');siteIntelligencePollToken++;}});
    }
    const body=modal.querySelector('[data-prospector-modal-body]');
    body.innerHTML='';

    const hero=document.createElement('div');hero.className='prospector-diagnosis-hero';
    const copy=document.createElement('div');
    const kicker=document.createElement('span');kicker.className='eyebrow';kicker.textContent='DIAGNÓSTICO COMERCIAL';
    const h=document.createElement('h2');h.textContent=lead.name||'Empresa';
    const p=document.createElement('p');p.textContent=analysis.summary||'Análise comercial concluída.';
    copy.append(kicker,h,p);
    const score=document.createElement('div');score.className='prospector-diagnosis-score '+scoreClass(lead.score);
    score.innerHTML='<strong>'+String(Number(lead.score)||0)+'</strong><span>'+scoreLabel(lead.score)+'</span>';
    hero.append(copy,score);body.append(hero);

    const siPanel=document.createElement('section');siPanel.className='prospector-site-intelligence';
    const siHead=document.createElement('div');siHead.className='prospector-site-intelligence-head';
    const siTitle=document.createElement('div');
    const sik=document.createElement('span');sik.className='eyebrow';sik.textContent='SITE INTELLIGENCE';
    const sit=document.createElement('strong');sit.textContent='Diagnóstico técnico conectado';
    siTitle.append(sik,sit);
    const siBadge=document.createElement('span');siBadge.className='pill';
    const siStatus=text(siteIntelligence.scan_status);
    if(siStatus==='done'){siBadge.classList.add('on');siBadge.textContent='CONCLUÍDO';}
    else if(['queued','dispatching','remote_queued','running'].includes(siStatus)){siBadge.classList.add('pending');siBadge.textContent='EM ANÁLISE';}
    else if(text(depthPolicy.decision)==='defer'){siBadge.classList.add('pending');siBadge.textContent='AGUARDAR';}
    else if(text(depthPolicy.decision)==='light_only'){siBadge.classList.add('on');siBadge.textContent='ANÁLISE LEVE';}
    else if(text(depthPolicy.decision)==='disabled'){siBadge.textContent='AUTOMAÇÃO OFF';}
    else if(siteIntelligence.eligible){siBadge.textContent='DOMÍNIO VÁLIDO';}
    else{siBadge.classList.add('off');siBadge.textContent=siteIntelligence.domain_status==='no_website'?'SEM SITE':'NÃO ELEGÍVEL';}
    siHead.append(siTitle,siBadge);siPanel.append(siHead);

    const siBody=document.createElement('div');siBody.className='prospector-site-intelligence-body';

    if(text(depthPolicy.decision)){
      const policyBox=document.createElement('div');policyBox.className='prospector-depth-policy '+text(depthPolicy.decision);
      const policyHead=document.createElement('div');policyHead.className='prospector-depth-policy-head';
      const policyCopy=document.createElement('div');
      const pk=document.createElement('span');pk.textContent='DECISÃO DE PROFUNDIDADE';
      const pt=document.createElement('strong');
      pt.textContent=(siStatus==='done'&&text(depthPolicy.decision)==='scan')
        ?'Aprofundamento justificado'
        :(text(depthPolicy.label)||'Política técnica');
      policyCopy.append(pk,pt);
      const ps=document.createElement('b');
      const decision=text(depthPolicy.decision);
      ps.textContent=decision==='reuse'?'CACHE':(decision==='continue'?'ATIVO':(decision==='manual'?'MANUAL':((Number(depthPolicy.depth_score)||0)+'/100')));
      policyHead.append(policyCopy,ps);policyBox.append(policyHead);

      const reasons=Array.isArray(depthPolicy.reasons)?depthPolicy.reasons.slice(0,3):[];
      if(reasons.length){
        const ul=document.createElement('ul');
        reasons.forEach(reason=>{const li=document.createElement('li');li.textContent=text(reason);ul.append(li);});
        policyBox.append(ul);
      }
      if(text(depthPolicy.cost_guard)){
        const cg=document.createElement('small');cg.textContent=text(depthPolicy.cost_guard);policyBox.append(cg);
      }
      siBody.append(policyBox);
    }

    if(siStatus==='done'){
      const metrics=document.createElement('div');metrics.className='prospector-site-intelligence-metrics';
      [
        ['Saúde Digital',(Number(siteIntelligence.score)||0)+'/100'],
        ['URLs',String(Number(siteIntelligence.urls)||0)],
        ['Críticos',String(Number(siteIntelligence.critical)||0)],
        ['Alertas',String(Number(siteIntelligence.warning)||0)]
      ].forEach(([label,value])=>{const item=document.createElement('div');const s=document.createElement('span');s.textContent=label;const b=document.createElement('strong');b.textContent=value;item.append(s,b);metrics.append(item);});
      siBody.append(metrics);
      const note=document.createElement('p');note.textContent=siteIntelligence.cached
        ?'Resultado técnico recente reaproveitado do cache da Cotativa.'
        :'Scan técnico leve concluído pelo mesmo motor usado no Site Intelligence.';
      siBody.append(note);
      if(text(siteIntelligence.open_url)){
        const a=document.createElement('a');a.className='btn ghost';a.href=siteIntelligence.open_url;a.textContent='Abrir diagnóstico técnico completo';siBody.append(a);
      }
    }else if(['queued','dispatching','remote_queued','running','runner_waiting'].includes(siStatus)){
      const note=document.createElement('p');note.textContent='O Prospector já vinculou esta empresa ao Technical Engine. Se este processo ficar parado, você pode encerrar somente esta execução e iniciar um scan novo.';
      siBody.append(note);
      const progress=document.createElement('div');progress.className='prospector-site-intelligence-progress';
      progress.innerHTML='<i></i><span>'+text(siteIntelligence.scan_status_label||'Processando diagnóstico técnico')+'</span>';
      siBody.append(progress);
      const restart=document.createElement('button');restart.type='button';restart.className='btn ghost prospector-depth-force';
      restart.textContent='Reiniciar diagnóstico';
      restart.addEventListener('click',()=>{void restartSiteIntelligence(lead,restart);});
      siBody.append(restart);
    }else{
      const note=document.createElement('p');
      if(text(depthPolicy.decision)==='defer'){
        note.textContent='A Cotativa decidiu não gastar o crawler agora. A análise comercial continua válida e o aprofundamento pode ser acionado manualmente se você quiser investigar este site.';
      }else if(text(depthPolicy.decision)==='light_only'){
        note.textContent='Os sinais atuais indicam que a análise leve já é suficiente para qualificar esta oportunidade sem consumir um runner técnico.';
      }else{
        note.textContent=text(siteIntelligence.domain_reason)||(
          siteIntelligence.eligible
            ?'O domínio está pronto para entrar no Technical Engine quando houver sinal suficiente para aprofundar.'
            :'Nenhum domínio elegível foi encontrado para o scan técnico.'
        );
      }
      siBody.append(note);

      if(siteIntelligence.eligible && depthPolicy.can_force && !['scan','reuse','continue','manual'].includes(text(depthPolicy.decision))){
        const force=document.createElement('button');force.type='button';force.className='btn ghost prospector-depth-force';
        force.textContent='Aprofundar agora';
        force.addEventListener('click',()=>{void forceSiteIntelligence(lead,force);});
        siBody.append(force);
      }
    }
    siPanel.append(siBody);body.append(siPanel);

    if(technicalOverlay.applied){
      const overlay=document.createElement('section');overlay.className='prospector-technical-overlay';
      const oh=document.createElement('div');oh.className='prospector-technical-overlay-head';
      const ot=document.createElement('div');
      const ok=document.createElement('span');ok.className='eyebrow';ok.textContent='SCORE COTATIVA + INTELIGÊNCIA TÉCNICA';
      const os=document.createElement('strong');os.textContent='Prioridades comerciais com evidência técnica';
      ot.append(ok,os);
      const delta=Number(technicalOverlay.score_delta)||0;
      const od=document.createElement('span');od.className='prospector-score-delta '+(delta>0?'up':(delta<0?'down':'neutral'));
      od.textContent=(delta>0?'+':'')+delta+' pts técnicos';
      oh.append(ot,od);overlay.append(oh);

      const scoreFlow=document.createElement('div');scoreFlow.className='prospector-score-flow';
      const scorePart=(label,value,cls='')=>{const item=document.createElement('div');if(cls)item.className=cls;const s=document.createElement('span');s.textContent=label;const b=document.createElement('strong');b.textContent=String(value);item.append(s,b);return item;};
      scoreFlow.append(
        scorePart('Base comercial',Number(technicalOverlay.base_score)||0),
        scorePart('Ajuste técnico',(delta>0?'+':'')+delta,'adjustment'),
        scorePart('Score final',Number(technicalOverlay.final_score)||Number(lead.score)||0,'final')
      );
      overlay.append(scoreFlow);

      const explanation=document.createElement('p');explanation.className='prospector-technical-overlay-explanation';
      explanation.textContent=text(technicalOverlay.score_explanation)||'O Score Cotativa combina oportunidade comercial com a evidência técnica disponível.';
      overlay.append(explanation);

      const priorities=Array.isArray(technicalOverlay.priorities)?technicalOverlay.priorities.slice(0,3):[];
      if(priorities.length){
        const list=document.createElement('div');list.className='prospector-commercial-priorities';
        priorities.forEach((priority,index)=>{
          const item=document.createElement('article');
          const rank=document.createElement('b');rank.textContent=String(index+1).padStart(2,'0');
          const main=document.createElement('div');
          const label=document.createElement('span');label.textContent=text(priority.label)||'Prioridade técnica';
          const title=document.createElement('strong');title.textContent=text(priority.title)||label.textContent;
          const meta=document.createElement('small');
          meta.textContent='Impacto '+(Number(priority.impact)||0)+'/10 · Esforço '+(Number(priority.effort)||0)+'/10 · Confiança '+(text(priority.confidence)||'—');
          main.append(label,title,meta);item.append(rank,main);list.append(item);
        });
        overlay.append(list);
      }

      const reasons=Array.isArray(technicalOverlay.reasons)?technicalOverlay.reasons.slice(0,4):[];
      if(reasons.length){
        const details=document.createElement('details');details.className='prospector-score-reasons';
        const summary=document.createElement('summary');summary.textContent='Por que o Score mudou?';
        const ul=document.createElement('ul');
        reasons.forEach(reason=>{const li=document.createElement('li');li.textContent=text(reason);ul.append(li);});
        details.append(summary,ul);overlay.append(details);
      }

      const safe=Array.isArray(technicalOverlay.safe_talking_points)?technicalOverlay.safe_talking_points.slice(0,2):[];
      if(safe.length){
        const safeBox=document.createElement('div');safeBox.className='prospector-safe-summary';
        const sh=document.createElement('strong');sh.textContent='Resumo comercial seguro';
        const sp=document.createElement('p');sp.textContent=safe.map(x=>text(x.text)).filter(Boolean).join(' ');
        safeBox.append(sh,sp);overlay.append(safeBox);
      }
      body.append(overlay);
    }

    const contact=document.createElement('section');contact.className='prospector-contact-panel';
    const contactHead=document.createElement('div');contactHead.className='prospector-contact-head';
    const contactTitle=document.createElement('div');
    const ck=document.createElement('span');ck.className='eyebrow';ck.textContent='CONTATO PÚBLICO';
    const ch=document.createElement('strong');ch.textContent='Canais encontrados';
    contactTitle.append(ck,ch);
    const direct=document.createElement('small');direct.textContent='Use os canais encontrados na fonte pública. O envio continua sob seu controle.';
    contactHead.append(contactTitle,direct);contact.append(contactHead);

    const contactGrid=document.createElement('div');contactGrid.className='prospector-contact-grid';
    const addContact=(label,value,href,kind)=>{
      if(!text(value))return;
      const item=document.createElement('div');item.className='prospector-contact-item';
      const lab=document.createElement('span');lab.textContent=label;
      const val=href?document.createElement('a'):document.createElement('strong');
      val.textContent=text(value);if(href){val.href=href;if(/^https?:/i.test(href)){val.target='_blank';val.rel='noopener';}}
      item.append(lab,val);
      if(kind)item.dataset.kind=kind;
      contactGrid.append(item);
    };
    const siteUrl=safeUrl(lead.website);
    addContact('Telefone',lead.phone,text(lead.phone)?'tel:'+phoneHref(lead.phone):'','phone');
    addContact('E-mail',lead.email,text(lead.email)?'mailto:'+encodeURIComponent(text(lead.email)):'','email');
    addContact('Site',lead.website,siteUrl,'site');
    if(!contactGrid.children.length){
      const none=document.createElement('div');none.className='prospector-contact-empty';none.textContent='Nenhum telefone, e-mail ou site público foi encontrado nesta fonte.';
      contactGrid.append(none);
    }
    contact.append(contactGrid);

    const contactActions=document.createElement('div');contactActions.className='prospector-contact-actions';
    const diagnosticMessage=diagnosisWhatsAppMessage(lead);
    const wa=whatsappUrl(lead.phone,diagnosticMessage);
    if(wa){
      const a=document.createElement('a');a.className='btn prospector-whatsapp';a.href=wa;a.target='_blank';a.rel='noopener';a.textContent='Abrir WhatsApp';
      a.addEventListener('click',()=>{void markProspected(lead,'WhatsApp');});
      contactActions.append(a);
      const sent=document.createElement('button');sent.type='button';sent.className='btn ghost prospector-whatsapp-confirm';sent.textContent='✓ Marcar como enviado';
      sent.addEventListener('click',()=>{void markWhatsAppSent(lead,sent);});
      contactActions.append(sent);
    }
    if(text(lead.email)){
      const btn=document.createElement('button');btn.type='button';btn.className='btn ghost';btn.textContent='Enviar oportunidade por e-mail';
      btn.addEventListener('click',()=>{void sendInternalEmail(lead,btn);});
      contactActions.append(btn);
    }
    if(siteUrl){
      const a=document.createElement('a');a.className='btn ghost';a.href=siteUrl;a.target='_blank';a.rel='noopener';a.textContent='Abrir site';contactActions.append(a);
    }
    const prepare=document.createElement('button');prepare.type='button';prepare.className='btn intelligence';
    prepare.textContent=(!outreachTechnicalCurrent&&technicalOverlay.applied)
      ?'Atualizar oportunidade com IA'
      :(outreach.whatsapp_message?'Atualizar oportunidade com IA':'Preparar oportunidade com IA');
    prepare.addEventListener('click',async()=>{
      if(!lead.id)return;
      const alreadyPrepared=!!outreach.whatsapp_message;
      prepare.disabled=true;prepare.textContent=alreadyPrepared?'Atualizando…':'Preparando…';
      setMessage((alreadyPrepared?'Reanalisando diagnóstico, score e abordagem de ':'Preparando oportunidade comercial para ')+(lead.name||'a empresa')+'…');
      try{
        const res=await post({action:alreadyPrepared?'refresh_opportunity':'prepare_outreach',lead_id:lead.id});
        syncLeadEverywhere(res.lead);
        renderResults();renderSaved();
        setMessage(alreadyPrepared
          ?'Diagnóstico, score e abordagem atualizados. Revise antes de enviar.'
          :'Oportunidade pronta. Revise e escolha WhatsApp ou e-mail.');
        showDiagnosis(res.lead);
      }catch(err){
        prepare.disabled=false;prepare.textContent=alreadyPrepared?'Atualizar oportunidade com IA':'Preparar oportunidade com IA';
        setMessage(err.message||'Não foi possível atualizar a oportunidade.',true);
      }
    });
    contactActions.append(prepare);contact.append(contactActions);
    body.append(contact);

    const grid=document.createElement('div');grid.className='prospector-diagnosis-grid';
    const site=document.createElement('article');site.className='prospector-diagnosis-box';
    const siteTitle=document.createElement('h3');siteTitle.textContent='Presença digital';
    const siteList=document.createElement('div');siteList.className='prospector-diagnosis-signals';
    const add=(label,good)=>{const x=document.createElement('span');x.className=good?'good':'warn';x.textContent=label;siteList.append(x);};
    if(audit.has_website){
      add(audit.reachable?'Site acessível':'Site não respondeu',!!audit.reachable);
      if(audit.reachable){
        add('Qualidade técnica '+(Number(audit.quality_score)||0)+'/100',Number(audit.quality_score)>=70);
        add(audit.https?'HTTPS':'Sem HTTPS',!!audit.https);
        add(audit.analytics?'Mensuração detectada':'Mensuração não detectada',!!audit.analytics);
        add(audit.conversion_contact?'CTA de contato detectado':'CTA de contato não detectado',!!audit.conversion_contact);
      }
    }else add('Sem site nas fontes consultadas',false);
    site.append(siteTitle,siteList);grid.append(site);

    const opp=document.createElement('article');opp.className='prospector-diagnosis-box';
    const oppTitle=document.createElement('h3');oppTitle.textContent='Oportunidades identificadas';opp.append(oppTitle);
    const ul=document.createElement('ul');
    (analysis.opportunities||[]).slice(0,4).forEach(v=>{const li=document.createElement('li');li.textContent=v;ul.append(li);});
    if(!ul.children.length){const li=document.createElement('li');li.textContent='Qualificação manual recomendada.';ul.append(li);}
    opp.append(ul);grid.append(opp);body.append(grid);

    const services=document.createElement('div');services.className='prospector-diagnosis-services';
    const st=document.createElement('strong');st.textContent='Serviços Cotativa com melhor encaixe';
    const chips=document.createElement('div');
    (analysis.recommended_services||[]).slice(0,4).forEach(v=>{const span=document.createElement('span');span.textContent=v;chips.append(span);});
    services.append(st,chips);body.append(services);

    const approach=document.createElement('div');approach.className='prospector-diagnosis-approach';
    const ah=document.createElement('strong');ah.textContent='Como abordar';
    const ap=document.createElement('p');ap.textContent=analysis.approach||'Faça uma abordagem individual e consultiva.';
    const reason=document.createElement('small');reason.textContent=analysis.priority_reason||'';
    approach.append(ah,ap,reason);body.append(approach);

    if(outreachTechnicalCurrent&&(outreach.whatsapp_message||outreach.email_body||outreach.proposal_body)){
      const sales=document.createElement('section');sales.className='prospector-outreach';
      const sh=document.createElement('div');sh.className='prospector-outreach-head';
      const sw=document.createElement('div');const sk=document.createElement('span');sk.className='eyebrow';sk.textContent='ABORDAGEM PREPARADA';const ss=document.createElement('strong');ss.textContent='Template profissional de oportunidade';sw.append(sk,ss);
      const sm=document.createElement('small');sm.textContent='Revise antes de enviar. Nenhum contato é disparado automaticamente.';
      sh.append(sw,sm);sales.append(sh);

      if(outreach.whatsapp_message){
        const box=document.createElement('div');box.className='prospector-outreach-box';
        const t=document.createElement('strong');t.textContent='WhatsApp · oportunidade profissional';
        const fullMessage=diagnosisWhatsAppMessage(lead);
        const p=document.createElement('p');p.textContent=fullMessage;
        const actions=document.createElement('div');actions.className='prospector-outreach-actions';
        if(whatsappUrl(lead.phone,fullMessage)){
          const a=document.createElement('a');a.className='btn prospector-whatsapp';a.href=whatsappUrl(lead.phone,fullMessage);a.target='_blank';a.rel='noopener';a.textContent='Abrir WhatsApp';a.addEventListener('click',()=>{void markProspected(lead,'WhatsApp');});actions.append(a);
          const sent=document.createElement('button');sent.type='button';sent.className='btn ghost prospector-whatsapp-confirm';sent.textContent='✓ Marcar como enviado';sent.addEventListener('click',()=>{void markWhatsAppSent(lead,sent);});actions.append(sent);
        }
        const cp=document.createElement('button');cp.type='button';cp.className='btn ghost';cp.textContent='Copiar mensagem';cp.addEventListener('click',async()=>{if(await copyToClipboard(fullMessage)){cp.textContent='Copiado ✓';setTimeout(()=>cp.textContent='Copiar mensagem',1600);}});actions.append(cp);
        box.append(t,p,actions);sales.append(box);
      }

      if(outreach.email_body){
        const box=document.createElement('div');box.className='prospector-outreach-box';
        const t=document.createElement('strong');t.textContent='E-mail profissional · '+(outreach.email_subject||'Contato Cotativa');
        const p=document.createElement('p');p.textContent=outreach.email_body;
        const actions=document.createElement('div');actions.className='prospector-outreach-actions';
        if(text(lead.email)){const btn=document.createElement('button');btn.type='button';btn.className='btn primary';btn.textContent='Enviar pelo e-mail interno';btn.addEventListener('click',()=>{void sendInternalEmail(lead,btn);});actions.append(btn);}
        const cp=document.createElement('button');cp.type='button';cp.className='btn ghost';cp.textContent='Copiar e-mail';cp.addEventListener('click',async()=>{if(await copyToClipboard((outreach.email_subject||'')+'\n\n'+outreach.email_body)){cp.textContent='Copiado ✓';setTimeout(()=>cp.textContent='Copiar e-mail',1600);}});actions.append(cp);
        box.append(t,p,actions);sales.append(box);
      }

      if(outreach.proposal_body){
        const box=document.createElement('div');box.className='prospector-outreach-box proposal';
        const t=document.createElement('strong');t.textContent=outreach.proposal_title||'Proposta inicial';
        const p=document.createElement('p');p.textContent=outreach.proposal_body;
        const actions=document.createElement('div');actions.className='prospector-outreach-actions';
        const cp=document.createElement('button');cp.type='button';cp.className='btn ghost';cp.textContent='Copiar proposta';cp.addEventListener('click',async()=>{if(await copyToClipboard((outreach.proposal_title||'Proposta inicial')+'\n\n'+outreach.proposal_body)){cp.textContent='Copiado ✓';setTimeout(()=>cp.textContent='Copiar proposta',1600);}});actions.append(cp);
        box.append(t,p,actions);sales.append(box);
      }
      body.append(sales);
    }

    const foot=document.createElement('div');foot.className='prospector-diagnosis-foot';
    foot.textContent='Análise '+(analysis.fallback?'por regras locais':'assistida por '+(intel.model||analysis.model||'IA'))+' · nenhum contato foi enviado automaticamente.';
    body.append(foot);
    modal.classList.add('is-open');

    siteIntelligencePollToken++;
    const pollToken=siteIntelligencePollToken;
    if(['queued','dispatching','remote_queued','running'].includes(text(siteIntelligence.scan_status))){
      void pollSiteIntelligence(lead,pollToken);
    }
  }
  async function analyzeCompany(company,button){
    const old=button?.textContent||'Analisar com IA';
    if(button){button.disabled=true;button.textContent='Analisando…';}
    setMessage('Auditando presença digital e preparando o diagnóstico comercial…');
    try{
      const res=await post({action:'analyze',company:JSON.stringify(company)});
      syncLeadEverywhere(res.lead);
      if(res.stats)setStats(res.stats);else recomputeLocalStats();
      if(res.search_run)upsertSearchRun(res.search_run);
      renderResults();renderSaved();renderMap();
      const si=res.lead?.intelligence?.site_intelligence||{};
      const policy=si.policy||{};
      setMessage('Análise comercial concluída: '+res.lead.name+' · Score Cotativa '+res.lead.score+
        (['queued','dispatching','remote_queued','running'].includes(text(si.scan_status))
          ?' · scan técnico iniciado em segundo plano.'
          :(text(si.scan_status)==='done'
            ?' · Site Intelligence reaproveitado/concluído.'
            :(text(policy.label)?' · '+text(policy.label)+'.':'.'))));
      showDiagnosis(res.lead);
      return res.lead;
    }catch(err){
      setMessage(err.message||'Não foi possível concluir a análise.',true);
      if(button){button.disabled=false;button.textContent=old;}
      return null;
    }
  }
  function setMessage(v,isError=false){
    message.textContent=v;
    message.dataset.copyState='';
    message.title='Clique para copiar esta informação';
    const note=message.closest('.prospector-search-note');
    if(note)note.style.color=isError?'#b74343':'';
  }

  async function copyStatusMessage(){
    const value=text(message.textContent);
    if(!value)return;
    const ok=await copyToClipboard(value);
    if(!ok)return;
    message.dataset.copyState='copied';
    window.setTimeout(()=>{
      if(message.dataset.copyState==='copied')message.dataset.copyState='';
    },1400);
  }

  message.setAttribute('role','button');
  message.setAttribute('tabindex','0');
  message.title='Clique para copiar esta informação';
  message.addEventListener('click',copyStatusMessage);
  message.addEventListener('keydown',ev=>{
    if(ev.key!=='Enter'&&ev.key!==' ')return;
    ev.preventDefault();
    copyStatusMessage();
  });
  function setStats(stats){
    if(!stats||typeof stats!=='object')return;
    authoritativeStats={...authoritativeStats,...stats};
    Object.entries(authoritativeStats).forEach(([key,value])=>{
      const el=app.querySelector('[data-stat="'+key+'"]');
      if(el&&Number.isFinite(Number(value)))el.textContent=new Intl.NumberFormat('pt-BR').format(Number(value));
    });
  }
  function recomputeLocalStats(){
    // API updates return database-wide stats; when a response lacks stats,
    // preserve the most recent authoritative snapshot, never count the local
    // 100-item sample as if it were the entire commercial portfolio.
    setStats(authoritativeStats);
  }

  async function post(data){
    const fd=new FormData();
    Object.entries(data).forEach(([k,v])=>fd.append(k,typeof v==='string'?v:String(v)));
    fd.append('csrf',csrf);
    const res=await fetch(endpoint,{
      method:'POST',
      body:fd,
      headers:{'X-Requested-With':'XMLHttpRequest'},
      credentials:'same-origin',
      cache:'no-store'
    });
    let json={};
    try{json=await res.json();}catch{}
    if(!res.ok||!json.ok)throw new Error(json.message||('Falha HTTP '+res.status));
    return json;
  }

  async function pollOverture(enrichment,token){
    const requestId=text(enrichment?.request_id);
    if(!requestId)return;
    const started=Date.now();
    setMessage(currentSearch?.degraded
      ? 'OpenStreetMap não respondeu a tempo. Buscando gratuitamente no Overture Places…'
      : 'OpenStreetMap trouxe poucos resultados. Ampliando gratuitamente no Overture Places…');
    while(token===overturePollToken && Date.now()-started<120000){
      await new Promise(resolve=>setTimeout(resolve,4000));
      if(token!==overturePollToken)return;
      try{
        const res=await post({action:'poll_overture',request_id:requestId,search_run_id:Number(currentSearch?.search_run_id)||0});
        if(res.status==='done'&&res.data){
          const preservedRunId=Number(res.data.search_run_id)||Number(currentSearch?.search_run_id)||0;
          currentSearch={...res.data,search_run_id:preservedRunId};
          currentResults=Array.isArray(res.data.results)?res.data.results:[];
          currentResults.forEach(company=>{company.search_run_id=preservedRunId;});
          if(res.data.search_run)upsertSearchRun(res.data.search_run);
          selectedKey='';filterEl.value=defaultNicheFilter(currentSearch);
          titleEl.textContent=currentResults.length+' empresa(s)';
          const source=text(res.data.source)||'Overture Places';
          setMessage(currentResults.length
            ?currentResults.length+' empresa(s) encontradas · '+source+'.'
            :'A busca complementar terminou sem empresas para este segmento.');
          renderResults();renderMap();
          return;
        }
        if(res.status==='failed'){
          setMessage(res.message||'A busca Overture falhou. Os resultados locais foram preservados.',true);
          return;
        }
        if(res.status==='paused'){
          setMessage(res.message||'Overture pausado temporariamente. A busca local continua disponível.',true);
          return;
        }
        currentSearch.enrichment={
          ...(currentSearch.enrichment||{}),
          status:res.status||'running',
          progress:Number(res.progress)||0,
          phase:text(res.phase)||'Consultando Overture'
        };
        renderResults();
        setMessage(res.message||'Consultando Overture Places… isso pode levar alguns segundos.');
      }catch(err){
        const msg=err.message||'Falha na busca complementar.';
        setMessage(msg.includes('resultados locais')?msg:(msg+' Os resultados locais foram preservados.'),true);
        return;
      }
    }
    if(token===overturePollToken){
      setMessage('A busca Overture continua processando. Faça a mesma busca novamente em instantes para recuperar o resultado.');
    }
  }

  function nicheRelevanceStatus(company){
    return text(company?.niche_relevance?.status)||'not_evaluated';
  }
  function defaultNicheFilter(search){
    return text(search?.relevance_profile)&&text(search?.relevance_profile)!=='other'?'relevant':'all';
  }
  function visibleResults(){
    const mode=filterEl.value||'all';
    return currentResults.filter(c=>{
      if(mode==='relevant')return ['relevant','not_evaluated'].includes(nicheRelevanceStatus(c));
      if(mode==='review')return nicheRelevanceStatus(c)==='review';
      if(mode==='off_topic')return nicheRelevanceStatus(c)==='off_topic';
      if(mode==='phone')return !!text(c.phone);
      if(mode==='website')return !!text(c.website);
      if(mode==='no_website')return !text(c.website);
      if(mode==='hot')return Number(c.score)>=80 && ['relevant','not_evaluated'].includes(nicheRelevanceStatus(c));
      if(mode==='analyzed')return !!c.intelligence?.analysis;
      if(mode==='unsaved')return !c.saved_id;
      return true;
    });
  }

  function resultCard(c){
    const card=document.createElement('article');
    const nicheStatus=nicheRelevanceStatus(c);
    card.className='prospector-result-card'+(companyKey(c)===selectedKey?' is-selected':'')
      +(nicheStatus==='off_topic'?' is-off-topic':nicheStatus==='review'?' is-review':'');
    card.dataset.companyKey=companyKey(c);

    const top=document.createElement('div');top.className='prospector-result-top';
    const title=document.createElement('div');title.className='prospector-result-title';
    const strong=document.createElement('strong');strong.textContent=text(c.name)||'Empresa sem nome';
    const small=document.createElement('small');small.textContent=text(c.category)||'Empresa local';
    title.append(strong,small);
    const score=document.createElement('div');
    score.className='prospector-score '+(['relevant','not_evaluated'].includes(nicheStatus)?scoreClass(c.score):'');
    score.textContent=String(Number(c.score)||0);
    score.title='Score comercial Cotativa, independente da pertinência ao nicho';
    top.append(title,score);card.append(top);

    if(text(c.address)){
      const addr=document.createElement('p');addr.className='prospector-result-address';addr.textContent=c.address;card.append(addr);
    }

    const signals=document.createElement('div');signals.className='prospector-signals';
    const addSignal=(label,cls='')=>{const s=document.createElement('span');s.textContent=label;if(cls)s.className=cls;signals.append(s);};
    if(text(c.phone))addSignal('Telefone');
    if(text(c.email))addSignal('E-mail');
    if(text(c.website))addSignal('Com site');
    else addSignal('Sem site','opportunity');
    if(nicheStatus==='relevant')addSignal('✓ Compatível com nicho','saved');
    else if(nicheStatus==='review')addSignal('Revisar pertinência ao nicho','opportunity');
    else if(nicheStatus==='off_topic')addSignal('Fora do nicho · não qualificar','opportunity');
    if(['relevant','not_evaluated'].includes(nicheStatus)){
      if(Number(c.score)>=85)addSignal('🔥 Muito quente','hot');
      else if(Number(c.score)>=70)addSignal('Quente','hot');
    }
    if(nicheStatus==='review'||nicheStatus==='off_topic'){
      const why=text(c?.niche_relevance?.reason);
      if(why){const explanation=document.createElement('small');explanation.className='prospector-niche-reason';explanation.textContent=why;signals.append(explanation);}
    }
    const local=c.local_intelligence;
    if(local?.version==='cotativa-local-evidence-v1'){
      addSignal(local.status==='relevant'
        ?'Codex Local · evidências confirmadas'
        :'Codex Local · sem confirmação','analyzed');
      const detail=document.createElement('details');
      detail.className='prospector-local-evidence';
      const summary=document.createElement('summary');
      summary.textContent='Ver análise local e evidências';
      const reason=document.createElement('p');
      reason.textContent=text(local.reason)||'Dados insuficientes.';
      detail.append(summary,reason);
      (Array.isArray(local.evidence)?local.evidence:[]).slice(0,6).forEach(item=>{
        const evidence=document.createElement('p');evidence.textContent='• '+text(item);
        detail.append(evidence);
      });
      signals.append(detail);
    }
    if(c.intelligence?.analysis)addSignal('Analisada com IA','analyzed');
    const csi=c.intelligence?.site_intelligence||{};
    const depth=csi.policy||{};
    if(text(csi.scan_status)==='done')addSignal('Site Intelligence '+(Number(csi.score)||0)+'/100','analyzed');
    else if(['queued','dispatching','remote_queued','running'].includes(text(csi.scan_status)))addSignal('Scan técnico','analyzed');
    else if(text(depth.decision)==='defer')addSignal('Aguardar aprofundamento','saved');
    else if(text(depth.decision)==='light_only')addSignal('Análise leve suficiente','saved');
    else if(csi.eligible)addSignal('Domínio válido','saved');
    const overlay=c.intelligence?.technical_overlay||{};
    if(overlay.applied){
      const delta=Number(overlay.score_delta)||0;
      addSignal('Score técnico '+(delta>0?'+':'')+delta,(delta>=0?'hot':'saved'));
    }
    if(c.client?.linked)addSignal('Cliente Cotativa #'+Number(c.client.client_id),'hot');
    if(c.saved_id)addSignal('Salva · '+(statuses[c.saved_status]||c.saved_status||'Nova'),'saved');
    card.append(signals);

    const verify=document.createElement('div');verify.className='prospector-result-verify';
    const locate=document.createElement('button');locate.type='button';locate.className='prospector-verify-action';
    locate.textContent='⌖ Localizar';locate.title='Aproximar e abrir esta empresa no mapa';
    locate.addEventListener('click',ev=>{ev.stopPropagation();focusCompany(c);});
    const google=document.createElement('button');google.type='button';google.className='prospector-verify-action google';
    google.textContent='G Ver no Google';google.title='Conferir ficha pública, fotos e avaliações no Google Maps';
    google.addEventListener('click',ev=>{ev.stopPropagation();openGoogleListing(c);});
    verify.append(locate,google);card.append(verify);

    const quick=document.createElement('div');quick.className='prospector-result-contact';
    if(text(c.phone)){
      const a=document.createElement('a');a.href='tel:'+phoneHref(c.phone);a.textContent='☎ '+text(c.phone);quick.append(a);
    }
    if(text(c.email)){
      const a=document.createElement('a');a.href='mailto:'+encodeURIComponent(text(c.email));a.textContent='✉ '+text(c.email);quick.append(a);
    }
    if(text(c.website)){
      const a=document.createElement('a');a.href=safeUrl(c.website);a.target='_blank';a.rel='noopener';a.textContent='↗ '+text(c.website).replace(/^https?:\/\//i,'').replace(/\/$/,'');quick.append(a);
    }
    if(quick.children.length){quick.addEventListener('click',ev=>ev.stopPropagation());card.append(quick);}

    const actions=document.createElement('div');actions.className='prospector-result-actions';actions.addEventListener('click',ev=>ev.stopPropagation());
    const site=safeUrl(c.website);
    if(site){
      const a=document.createElement('a');a.className='btn ghost';a.href=site;a.target='_blank';a.rel='noopener';a.textContent='Abrir site';actions.append(a);
    }
    if(text(c.osm_url)){
      const a=document.createElement('a');a.className='btn ghost';a.href=c.osm_url;a.target='_blank';a.rel='noopener';a.textContent='Ver no mapa';actions.append(a);
    }
    if(c.intelligence?.analysis&&whatsappUrl(c.phone,diagnosisWhatsAppMessage(c))){
      const a=document.createElement('a');a.className='btn prospector-whatsapp';a.href=whatsappUrl(c.phone,diagnosisWhatsAppMessage(c));a.target='_blank';a.rel='noopener';a.textContent='WhatsApp';a.addEventListener('click',()=>{void markProspected(c,'WhatsApp');});actions.append(a);
    }
    if(c.intelligence?.analysis&&text(c.email)){
      const btn=document.createElement('button');btn.type='button';btn.className='btn ghost';btn.textContent='E-mail';btn.addEventListener('click',()=>{void sendInternalEmail(c,btn);});actions.append(btn);
    }
    const analyzeBtn=document.createElement('button');analyzeBtn.type='button';analyzeBtn.className='btn intelligence';
    analyzeBtn.textContent=c.intelligence?.analysis?'Ver diagnóstico':'Analisar com IA';
    analyzeBtn.addEventListener('click',async ev=>{
      ev.stopPropagation();
      if(c.intelligence?.analysis){
        const lead=saved.find(x=>Number(x.id)===Number(c.saved_id))||{...c,id:c.saved_id,status:c.saved_status,intelligence:c.intelligence};
        showDiagnosis(lead);
      }else{
        await analyzeCompany(c,analyzeBtn);
      }
    });
    actions.append(analyzeBtn);

    const saveBtn=document.createElement('button');saveBtn.type='button';saveBtn.className='btn '+(c.saved_id?'ghost':'primary');
    saveBtn.textContent=c.saved_id?'Oportunidade salva':'Salvar oportunidade';
    saveBtn.disabled=!!c.saved_id;
    saveBtn.addEventListener('click',async ev=>{
      ev.stopPropagation();
      if(c.saved_id)return;
      const old=saveBtn.textContent;saveBtn.disabled=true;saveBtn.textContent='Salvando…';
      try{
        const res=await post({action:'save',company:JSON.stringify(c)});
        c.saved_id=res.lead.id;c.saved_status=res.lead.status;c.score=res.lead.score;
        const idx=saved.findIndex(x=>Number(x.id)===Number(res.lead.id));
        if(idx>=0)saved[idx]=res.lead;else saved.unshift(res.lead);
        if(res.stats)setStats(res.stats);else recomputeLocalStats();
        if(res.search_run)upsertSearchRun(res.search_run);
        renderResults();renderSaved();renderMap();
        setMessage('Oportunidade salva: '+c.name+'.');
      }catch(err){
        saveBtn.disabled=false;saveBtn.textContent=old;setMessage(err.message||'Não foi possível salvar.',true);
      }
    });
    actions.append(saveBtn);card.append(actions);

    card.addEventListener('click',()=>focusCompany(c));
    return card;
  }

  function progressMeta(enrichment){
    const status=text(enrichment?.status);
    const raw=Number(enrichment?.progress);
    let progress=Number.isFinite(raw)&&raw>0?Math.max(0,Math.min(100,raw)):0;
    let phase=text(enrichment?.phase);
    if(!progress){
      if(status==='queued'){progress=25;phase=phase||'Preparando busca';}
      else if(status==='running'){progress=65;phase=phase||'Consultando Overture';}
      else if(status==='done'){progress=100;phase=phase||'Concluído';}
    }
    let step=1;
    if(progress>=85)step=3;
    else if(progress>=45)step=2;
    if(progress>=100)step=4;
    return {progress,phase:phase||'Preparando busca',step};
  }

  function renderSearchProgress(enrichment){
    const meta=progressMeta(enrichment);
    emptyEl.innerHTML='';
    const title=document.createElement('b');
    title.textContent='Buscando empresas…';

    const subtitle=document.createElement('span');
    subtitle.textContent=meta.phase+' · etapa '+meta.step+' de 4';

    const shell=document.createElement('div');
    shell.className='prospector-search-progress';

    const head=document.createElement('div');
    head.className='prospector-search-progress-head';
    const phase=document.createElement('strong');phase.textContent=meta.phase;
    const pct=document.createElement('span');pct.textContent=Math.round(meta.progress)+'%';
    head.append(phase,pct);

    const track=document.createElement('div');
    track.className='prospector-search-progress-track';
    track.setAttribute('role','progressbar');
    track.setAttribute('aria-valuemin','0');
    track.setAttribute('aria-valuemax','100');
    track.setAttribute('aria-valuenow',String(Math.round(meta.progress)));
    const fill=document.createElement('div');
    fill.className='prospector-search-progress-fill';
    fill.style.width=meta.progress+'%';
    track.append(fill);

    const steps=document.createElement('div');
    steps.className='prospector-search-progress-steps';
    ['Preparando','Overture','Resultado','Empresas'].forEach((label,index)=>{
      const item=document.createElement('span');
      const step=index+1;
      item.textContent=label;
      if(step<meta.step)item.className='done';
      else if(step===meta.step)item.className='active';
      steps.append(item);
    });

    shell.append(head,track,steps);
    emptyEl.append(title,subtitle,shell);
  }

  function renderEmptyState(title,subtitle){
    emptyEl.innerHTML='';
    const b=document.createElement('b');b.textContent=title;
    const span=document.createElement('span');span.textContent=subtitle;
    emptyEl.append(b,span);
  }

  function updateLocalResearchUI(){
    if(!localResearchBtn)return;
    const hasProfile=!!text(currentSearch?.relevance_profile)
      && text(currentSearch?.relevance_profile)!=='other';
    const hasSearch=Number(currentSearch?.search_id)>0;
    const remaining=currentResults.filter(c=>nicheRelevanceStatus(c)==='review'
      && c.local_intelligence?.version!=='cotativa-local-evidence-v1').length;
    localResearchBtn.disabled=localResearchBusy||!hasProfile||!hasSearch||remaining===0;
    if(!localResearchBusy && localResearchProgress){
      if(!currentSearch)localResearchProgress.textContent='Execute uma busca para começar.';
      else if(!hasProfile)localResearchProgress.textContent='Nicho ainda sem modelo local; nenhuma classificação será inventada.';
      else if(!hasSearch)localResearchProgress.textContent='Abra uma busca salva para utilizar cache e análise local.';
      else localResearchProgress.textContent=remaining+' empresa(s) ainda em revisão, sem análise local nesta pesquisa.';
    }
  }
  function renderResults(){
    updateLocalResearchUI();
    const list=visibleResults();
    resultsEl.innerHTML='';
    if(!currentSearch){
      emptyEl.style.display='';
      resultsEl.style.display='none';
      return;
    }

    const enrichmentStatus=text(currentSearch?.enrichment?.status);
    const searchingOverture=!currentResults.length&&['queued','running'].includes(enrichmentStatus);

    resultsEl.style.display='grid';
    emptyEl.style.display=list.length?'none':'flex';

    if(searchingOverture){
      renderSearchProgress(currentSearch.enrichment);
      titleEl.textContent='Buscando empresas…';
      return;
    }

    if(!list.length){
      renderEmptyState('Nenhuma empresa neste filtro','Troque o filtro ou faça outra busca.');
    }
    list.forEach(c=>resultsEl.append(resultCard(c)));
    const summary=currentSearch?.relevance_summary||{};
    const hasProfile=text(currentSearch?.relevance_profile)!=='other'&&!!text(currentSearch?.relevance_profile);
    titleEl.textContent=list.length+' de '+currentResults.length+' empresa(s)'
      +(hasProfile?' · '+(Number(summary.relevant)||0)+' compatíveis · '+(Number(summary.review)||0)+' para revisão · '+(Number(summary.off_topic)||0)+' fora do nicho':'');
  }

  function leadCard(lead){
    const card=document.createElement('article');card.className='prospector-lead-card';
    const head=document.createElement('div');head.className='prospector-lead-head';
    const info=document.createElement('div');
    const strong=document.createElement('strong');strong.textContent=lead.name;
    const small=document.createElement('small');small.textContent=(lead.category||'Empresa local')+(lead.city?' · '+lead.city:'');
    info.append(strong,small);
    const sc=document.createElement('div');sc.className='prospector-lead-score';sc.textContent=String(Number(lead.score)||0);
    head.append(info,sc);card.append(head);

    const contact=document.createElement('div');contact.className='prospector-lead-contact';
    if(text(lead.phone)){const s=document.createElement('span');s.textContent='☎ '+lead.phone;contact.append(s);}
    if(text(lead.email)){const s=document.createElement('span');s.textContent='✉ '+lead.email;contact.append(s);}
    if(!contact.children.length){const s=document.createElement('span');s.textContent='Sem contato público disponível nesta fonte';contact.append(s);}
    card.append(contact);

    if(lead.client?.linked){
      const handoff=document.createElement('div');handoff.className='prospector-client-handoff is-linked';
      const copy=document.createElement('div');
      const k=document.createElement('span');k.textContent='CLIENTE COTATIVA';
      const b=document.createElement('strong');b.textContent='Histórico preservado · Ficha 360º #'+Number(lead.client.client_id);
      copy.append(k,b);
      const a=document.createElement('a');a.href=lead.client.url||('/admin/billing-lab.php?client='+Number(lead.client.client_id));a.textContent='Abrir cliente ↗';
      handoff.append(copy,a);card.append(handoff);
    }else if(lead.status==='won'&&text(lead.client?.sync_error)){
      const handoff=document.createElement('div');handoff.className='prospector-client-handoff is-error';
      const copy=document.createElement('div');
      const k=document.createElement('span');k.textContent='VÍNCULO COM CLIENTE';
      const b=document.createElement('strong');b.textContent='Conversão comercial salva · sincronização pendente';
      const sm=document.createElement('small');sm.textContent=text(lead.client.sync_error);
      copy.append(k,b,sm);
      const retry=document.createElement('button');retry.type='button';retry.className='btn ghost';retry.textContent='Tentar vínculo novamente';
      retry.addEventListener('click',async()=>{
        const oldLabel=retry.textContent;retry.disabled=true;retry.textContent='Sincronizando…';
        try{
          const res=await post({action:'retry_client_sync',lead_id:lead.id});
          if(res.lead){
            Object.assign(lead,res.lead);
            syncLeadEverywhere(res.lead);
          }
          if(res.stats)setStats(res.stats);else recomputeLocalStats();
          renderSaved();renderResults();renderMap();
          setMessage('Cliente vinculado à Ficha 360º com histórico preservado.');
        }catch(err){
          retry.disabled=false;retry.textContent=oldLabel;
          setMessage(err.message||'Não foi possível refazer o vínculo com o Billing.',true);
        }
      });
      handoff.append(copy,retry);card.append(handoff);
    }

    const select=document.createElement('select');select.className='prospector-status-select';select.dataset.leadId=lead.id;
    Object.entries(statuses).forEach(([value,label])=>{
      const opt=document.createElement('option');opt.value=value;opt.textContent=label;opt.selected=lead.status===value;select.append(opt);
    });
    select.addEventListener('change',async()=>{
      const previous=lead.status;select.disabled=true;
      try{
        const res=await post({action:'status',lead_id:lead.id,status:select.value});
        Object.assign(lead,res.lead);
        const r=currentResults.find(x=>Number(x.saved_id)===Number(lead.id));
        if(r)r.saved_status=lead.status;
        if(res.stats)setStats(res.stats);else recomputeLocalStats();
        renderSaved();renderResults();renderMap();
        if(lead.status==='won'&&lead.client?.linked){
          setMessage(lead.name+' virou Cliente Cotativa · histórico do Prospector e Site Intelligence preservado na Ficha 360º #'+Number(lead.client.client_id)+'.');
        }else if(lead.status==='won'&&text(lead.client?.sync_error)){
          setMessage(lead.name+' foi marcado como Cliente, mas o vínculo com o Billing ficou pendente: '+text(lead.client.sync_error),true);
        }else{
          setMessage('Status atualizado: '+lead.name+' → '+(statuses[lead.status]||lead.status)+'.');
        }
      }catch(err){
        lead.status=previous;select.value=previous;select.disabled=false;setMessage(err.message||'Não foi possível atualizar o status.',true);
      }
    });
    card.append(select);

    const intelActions=document.createElement('div');intelActions.className='prospector-lead-intelligence';
    const analyze=document.createElement('button');analyze.type='button';analyze.className='btn '+(lead.intelligence?.analysis?'ghost':'intelligence');
    analyze.textContent=lead.intelligence?.analysis?'Ver diagnóstico':'Analisar com IA';
    analyze.addEventListener('click',async()=>{
      if(lead.intelligence?.analysis)showDiagnosis(lead);
      else await analyzeCompany(lead,analyze);
    });
    const label=document.createElement('span');label.className='prospector-lead-priority '+scoreClass(lead.score);label.textContent=scoreLabel(lead.score);
    intelActions.append(analyze,label);card.append(intelActions);

    const links=document.createElement('div');links.className='prospector-lead-links';
    const site=safeUrl(lead.website);
    if(site){const a=document.createElement('a');a.href=site;a.target='_blank';a.rel='noopener';a.textContent='Site ↗';links.append(a);}
    if(text(lead.phone)){
      const p=phoneHref(lead.phone);if(p){const a=document.createElement('a');a.href='tel:'+p;a.textContent='Telefone';links.append(a);}
    }
    if(text(lead.osm_url)){const a=document.createElement('a');a.href=lead.osm_url;a.target='_blank';a.rel='noopener';a.textContent='Mapa ↗';links.append(a);}
    if(lead.client?.linked){const a=document.createElement('a');a.href=lead.client.url||('/admin/billing-lab.php?client='+Number(lead.client.client_id));a.textContent='Ficha 360º ↗';links.append(a);}
    card.append(links);
    return card;
  }

  function renderSaved(){
    savedEl.innerHTML='';
    if(!saved.length){
      const e=document.createElement('div');e.className='prospector-saved-empty';e.textContent='Nenhuma oportunidade salva ainda. Use a busca acima para montar a primeira carteira.';savedEl.append(e);return;
    }
    saved.forEach(lead=>savedEl.append(leadCard(lead)));
    const pill=savedEl.closest('.prospector-pipeline')?.querySelector('.panel-head .pill');
    if(pill){
      const total=Number(authoritativeStats.total);
      pill.textContent=Number.isFinite(total)
        ?'Exibindo '+saved.length+' de '+new Intl.NumberFormat('pt-BR').format(total)
        :'Exibindo '+saved.length+' registros';
    }
  }

  function clearMarkers(){markers.forEach(m=>m.remove());markers=[];markerIndex.clear();}

  function circleGeoJSON(center,radiusKm){
    const [lng,lat]=center;const points=72;const coords=[];const earth=6371;
    for(let i=0;i<=points;i++){
      const bearing=(i/points)*Math.PI*2;
      const d=radiusKm/earth;
      const lat1=lat*Math.PI/180;const lng1=lng*Math.PI/180;
      const lat2=Math.asin(Math.sin(lat1)*Math.cos(d)+Math.cos(lat1)*Math.sin(d)*Math.cos(bearing));
      const lng2=lng1+Math.atan2(Math.sin(bearing)*Math.sin(d)*Math.cos(lat1),Math.cos(d)-Math.sin(lat1)*Math.sin(lat2));
      coords.push([lng2*180/Math.PI,lat2*180/Math.PI]);
    }
    return {type:'Feature',geometry:{type:'Polygon',coordinates:[coords]},properties:{}};
  }

  function updateRadius(){
    if(!map||!mapReady)return;
    const data=currentSearch?.center?circleGeoJSON([Number(currentSearch.center.lng),Number(currentSearch.center.lat)],Number(currentSearch.radius_km)||20):null;
    const src=map.getSource('prospector-radius');
    if(src){src.setData(data||{type:'FeatureCollection',features:[]});return;}
    map.addSource('prospector-radius',{type:'geojson',data:data||{type:'FeatureCollection',features:[]}});
    map.addLayer({id:'prospector-radius-fill',type:'fill',source:'prospector-radius',paint:{'fill-color':'#2f7fbc','fill-opacity':0.055}});
    map.addLayer({id:'prospector-radius-line',type:'line',source:'prospector-radius',paint:{'line-color':'#2f7fbc','line-width':1.5,'line-opacity':0.55}});
  }

  function markerPopup(c){
    const wrap=document.createElement('div');wrap.className='prospector-popup';
    const strong=document.createElement('strong');strong.textContent=text(c.name)||'Empresa';
    const meta=document.createElement('small');
    const nicheStatus=nicheRelevanceStatus(c);
    meta.textContent=(text(c.category)||'Empresa local')+' · Score comercial '+(Number(c.score)||0)
      +(nicheStatus==='off_topic'?' · Fora do nicho':nicheStatus==='review'?' · Revisar nicho':'');
    wrap.append(strong,meta);
    if(text(c.address)){const a=document.createElement('small');a.className='prospector-popup-address';a.textContent=c.address;wrap.append(a);}

    const contact=document.createElement('div');contact.className='prospector-popup-contact';
    if(text(c.phone)){const a=document.createElement('a');a.href='tel:'+phoneHref(c.phone);a.textContent='☎ '+text(c.phone);contact.append(a);}
    if(text(c.email)){const a=document.createElement('a');a.href='mailto:'+encodeURIComponent(text(c.email));a.textContent='✉ '+text(c.email);contact.append(a);}
    if(contact.children.length)wrap.append(contact);

    const actions=document.createElement('div');actions.className='prospector-popup-actions';
    const google=document.createElement('button');google.type='button';google.className='prospector-popup-google';google.textContent='Ver no Google';
    google.addEventListener('click',ev=>{ev.stopPropagation();openGoogleListing(c);});
    actions.append(google);
    const site=safeUrl(c.website);
    if(site){
      const a=document.createElement('a');a.href=site;a.target='_blank';a.rel='noopener';a.textContent='Abrir site';
      actions.append(a);
    }
    wrap.append(actions);
    return wrap;
  }

  function renderMap(){
    if(!map||!mapReady)return;
    clearMarkers();updateRadius();
    const list=currentSearch?visibleResults():saved.map(x=>({...x,saved_id:x.id,saved_status:x.status}));
    const bounds=new maplibregl.LngLatBounds();
    list.forEach(c=>{
      const lat=Number(c.lat),lng=Number(c.lng);if(!lat||!lng)return;
      const outer=document.createElement('div');outer.className='prospector-marker-wrap';
      const pin=document.createElement('div');pin.className='prospector-marker '+scoreClass(c.score)+(c.saved_id?' saved':'');outer.append(pin);
      outer.title=c.name;
      const popup=new maplibregl.Popup({offset:16,closeButton:true,maxWidth:'250px',focusAfterOpen:false}).setDOMContent(markerPopup(c));
      const marker=new maplibregl.Marker({element:outer,anchor:'bottom'}).setLngLat([lng,lat]).setPopup(popup).addTo(map);
      outer.addEventListener('click',()=>{selectedKey=companyKey(c);updateSelectedCard();map.flyTo({center:[lng,lat],zoom:14.7,bearing:0,pitch:0,duration:650,essential:true});});
      markers.push(marker);markerIndex.set(companyKey(c),marker);bounds.extend([lng,lat]);
    });
    if(!bounds.isEmpty()){
      map.fitBounds(bounds,{padding:55,maxZoom:14,duration:650});
    }else if(currentSearch?.center){
      map.flyTo({center:[Number(currentSearch.center.lng),Number(currentSearch.center.lat)],zoom:11,duration:600});
    }
  }

  async function initMap(){
    try{
      maplibregl=await import('https://unpkg.com/maplibre-gl@6.14.0/dist/maplibre-gl.mjs');
      map=new maplibregl.Map({
        container:'prospector-map',
        style:'https://tiles.openfreemap.org/styles/liberty',
        center:[-46.6333,-23.5505],
        zoom:9.5,
        attributionControl:true
      });
      map.addControl(new maplibregl.NavigationControl({showCompass:true}),'top-right');
      map.on('load',()=>{
        mapReady=true;mapEl.classList.add('is-ready');
        renderMap();
        if(saved.length)mapLabel.textContent='Carteira salva · '+saved.length+' oportunidade(s)';
      });
      map.on('error',ev=>{
        if(!mapReady && ev?.error)setMessage('Mapa visual temporariamente indisponível; a busca e a carteira continuam funcionando.',true);
      });
    }catch(err){
      mapEl.querySelector('.prospector-map-loading').textContent='Mapa visual indisponível. A lista de empresas continua funcionando.';
      setMessage('Não foi possível carregar o mapa agora. A prospecção continua disponível pela lista.',true);
    }
  }

  async function openHistoricalSearch(row){
    const searchId=Number(row?.dataset?.positiveSearchId)||0;
    if(!searchId)return;
    const oldLabel=row.querySelector('.prospector-positive-history-action b')?.textContent||'Abrir empresas ›';
    row.classList.add('is-loading');
    const actionLabel=row.querySelector('.prospector-positive-history-action b');
    if(actionLabel)actionLabel.textContent='Carregando…';
    setMessage('Abrindo empresas preservadas desta busca histórica…');
    try{
      const res=await post({action:'history_open',search_id:searchId});
      const data=res.data||{};
      currentSearch=data;
      currentResults=Array.isArray(data.results)?data.results:[];
      currentResults.forEach(company=>{company.search_run_id=Number(data.search_run_id)||0;});
      selectedKey='';
      filterEl.value=defaultNicheFilter(currentSearch);
      titleEl.textContent=currentResults.length+' empresa(s) · histórico';
      const segment=text(data.segment)||'Busca histórica';
      const location=text(data.location)||'';
      const radius=Number(data.radius_km)||0;
      mapLabel.textContent=segment+(location?' · '+location:'')+(radius?' · '+radius+' km':'');
      setMessage(currentResults.length
        ?currentResults.length+' empresa(s) abertas do histórico · nenhuma nova consulta foi disparada.'
        :'A busca histórica foi encontrada, mas a lista de empresas não está mais preservada.',
        !currentResults.length
      );
      renderResults();
      renderMap();
      document.querySelector('.prospector-workspace')?.scrollIntoView({behavior:'smooth',block:'start'});
    }catch(err){
      setMessage(err.message||'Não foi possível abrir esta busca histórica.',true);
    }finally{
      row.classList.remove('is-loading');
      if(actionLabel)actionLabel.textContent=oldLabel;
    }
  }

  positiveHistoryRows.forEach(row=>{
    row.addEventListener('click',()=>openHistoricalSearch(row));
    row.addEventListener('keydown',ev=>{
      if(ev.key==='Enter'||ev.key===' '){
        ev.preventDefault();
        openHistoricalSearch(row);
      }
    });
  });

  function updateLocalBudgetStatus(data){
    if(!data||!localBudgetStatus)return;
    const limit=Number(data.limit)||60;
    const used=Math.max(0,Number(data.used)||0);
    if(localBudgetSelect)localBudgetSelect.value=String(limit);
    localBudgetStatus.textContent=used+' / '+limit+' auditorias públicas usadas hoje · '
      +Math.max(0,limit-used)+' disponíveis.'
      +(data.cooldown?' Pausa automática após erro de origem, até '+text(data.cooldown_until)+'.':'')
      +' Este limite é operacional, não uma cota garantida pela HostGator.';
  }
  localBudgetSave?.addEventListener('click',async()=>{
    if(localResearchBusy)return;
    const old=localBudgetSave.textContent;
    localBudgetSave.disabled=true;localBudgetSave.textContent='Salvando…';
    try{
      const res=await post({action:'local_intelligence_budget_save',
        daily_budget:Number(localBudgetSelect?.value)||60});
      updateLocalBudgetStatus(res.data);
      setMessage('Capacidade diária atualizada. Monitore CPU e processos no cPanel antes de aumentar o nível.');
    }catch(err){
      setMessage(err.message||'Falha ao salvar limite local.',true);
    }finally{
      localBudgetSave.disabled=false;localBudgetSave.textContent=old;
    }
  });

  async function runLocalResearch(){
    const searchId=Number(currentSearch?.search_id)||0;
    if(!searchId||localResearchBusy)return;
    localResearchBusy=true;
    const oldLabel=localResearchBtn?.textContent||'Analisar pendências';
    if(localResearchBtn){localResearchBtn.disabled=true;localResearchBtn.textContent='Analisando…';}
    let total=0;
    try{
      // Explicit click only; bounded foreground batches. Never a hidden
      // background task or automatic website crawler.
      // 15 small sequential HTTP requests × 8 cheap local decisions:
      // up to 120 decisions per click but only one homepage audit at a time.
      for(let pass=0;pass<15;pass++){
        if(Number(currentSearch?.search_id)!==searchId)break;
        if(pass>0)await new Promise(resolve=>window.setTimeout(resolve,500));
        const res=await post({action:'local_intelligence_batch',search_id:searchId,limit:8});
        const data=res.data||{};
        for(const change of Array.isArray(data.changes)?data.changes:[]){
          const index=Number(change.index);
          if(!Number.isInteger(index)||index<0||index>=currentResults.length)continue;
          currentResults[index].local_intelligence=change.local_intelligence;
          currentResults[index].niche_relevance=change.niche_relevance;
        }
        if(data.summary)currentSearch.relevance_summary=data.summary;
        if(localBudgetStatus){
          updateLocalBudgetStatus({
            limit:data.daily_web_limit,
            used:data.daily_web_used,
            cooldown:data.web_cooldown,
            cooldown_until:data.web_cooldown_until
          });
        }
        total+=Number(data.processed)||0;
        if(localResearchProgress){
          localResearchProgress.textContent=total+' empresa(s) analisada(s) nesta execução · '
            +(Number(data.remaining)||0)+' ainda pendentes · '
            +(Number(data.daily_web_remaining)||0)+' auditorias públicas disponíveis hoje.';
        }
        renderResults();
        renderMap();
        if(!(Number(data.processed)>0)||!(Number(data.remaining)>0))break;
        // If every remaining candidate requires a public website visit and
        // the daily budget is exhausted, stop instead of retrying pointlessly.
        if((Number(data.daily_web_remaining)||0)===0
          && (Number(data.processed)||0)===0)break;
      }
      setMessage('Codex IA Local: '+total+' empresa(s) processada(s), com evidências salvas nesta pesquisa. '
        +'As revisões sem confirmação permanecem bloqueadas para qualificação automática.');
    }catch(err){
      setMessage('Inteligência local: '+(err.message||'Falha ao analisar empresas.'),true);
    }finally{
      localResearchBusy=false;
      if(localResearchBtn)localResearchBtn.textContent=oldLabel;
      updateLocalResearchUI();
      submit.disabled=false;
    }
  }
  localResearchBtn?.addEventListener('click',runLocalResearch);

  form.addEventListener('submit',async ev=>{
    ev.preventDefault();
    overturePollToken++;
    const fd=new FormData(form);
    const segment=text(fd.get('segment'));const location=text(fd.get('location'));const radius=Number(fd.get('radius_km'))||20;
    const nicheId=Number(fd.get('niche_id'))||0;const regionId=Number(fd.get('region_id'))||0;
    if(!segment||!location)return;
    submit.disabled=true;const old=submit.textContent;submit.textContent='Buscando…';
    setMessage('Consultando fontes gratuitas e preparando o mapa…');
    try{
      const res=await post({action:'search',segment,location,radius_km:radius,niche_id:nicheId,region_id:regionId});
      currentSearch=res.data;currentResults=Array.isArray(res.data.results)?res.data.results:[];
      const searchRunId=Number(res.data.search_run_id)||0;
      currentResults.forEach(company=>{company.search_run_id=searchRunId;});
      if(res.data.search_run)upsertSearchRun(res.data.search_run);
      rememberSearch({
        id:Number(res.data.search_id)||0,
        segment:res.data.segment||segment,
        location:res.data.location||location,
        radius_km:Number(res.data.radius_km)||radius,
        result_count:Number(res.data.count)||0
      });
      selectedKey='';filterEl.value=defaultNicheFilter(currentSearch);
      titleEl.textContent=currentResults.length+' empresa(s)';
      mapLabel.textContent=segment+' · '+location+' · '+radius+' km';
      const enrichment=res.data.enrichment||null;
      if(enrichment&&['queued','running'].includes(enrichment.status)){
        const fallback=res.data.degraded
          ? 'OpenStreetMap está lento. Continuando automaticamente pelo Overture Places…'
          : ((currentResults.length?currentResults.length+' empresa(s) no OSM. ':'')+'Ampliando no Overture Places…');
        setMessage(fallback);
      }else if(enrichment&&enrichment.status==='failed'){
        setMessage((currentResults.length?currentResults.length+' empresa(s) encontradas. ':'')+(enrichment.message||'Busca complementar indisponível.'),true);
      }else if(enrichment&&enrichment.status==='paused'){
        setMessage((currentResults.length?currentResults.length+' empresa(s) locais encontradas. ':'')+(enrichment.message||'Overture pausado temporariamente; a busca local continua disponível.'),true);
      }else{
        setMessage(currentResults.length
          ? currentResults.length+' empresa(s) encontradas'+(res.data.cached?' · resultado em cache.':'.')
          : (res.data.notice||'Nenhuma empresa encontrada nesta fonte.'));
      }
      renderResults();renderMap();
      overturePollToken++;
      const token=overturePollToken;
      if(enrichment&&['queued','running'].includes(enrichment.status))pollOverture(enrichment,token);
    }catch(err){
      currentSearch=null;currentResults=[];renderResults();
      setMessage(err.message||'Não foi possível concluir a busca.',true);
    }finally{
      submit.disabled=false;submit.textContent=old;
    }
  });

  filterEl.addEventListener('change',()=>{renderResults();renderMap();});
  renderStrategy();renderSearchRuns();renderHistory();renderSaved();recomputeLocalStats();initMap();
}
