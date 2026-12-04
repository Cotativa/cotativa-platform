(()=>{const app=document.querySelector('[data-si-public-app]');if(!app)return;
const endpoint=app.dataset.endpoint||'/site-intelligence-api.php';
const startForm=app.querySelector('[data-si-start-form]');
const startBtn=startForm?.querySelector('button[type=submit]');
const startError=app.querySelector('[data-si-start-error]');
const workspace=app.querySelector('[data-si-workspace]');
const resultSection=app.querySelector('[data-si-result]');
const hostEls=[...app.querySelectorAll('[data-si-host]')];
const totalBar=app.querySelector('[data-si-total-bar]');
const totalPct=app.querySelector('[data-si-total-percent]');
const totalStage=app.querySelector('[data-si-total-stage]');
const totalMessage=app.querySelector('[data-si-total-message]');
const feed=app.querySelector('[data-si-feed]');
const metricUrls=app.querySelector('[data-si-metric-urls]');
const metricSignals=app.querySelector('[data-si-metric-signals]');
const metricAi=app.querySelector('[data-si-metric-ai]');
const moduleEls={};app.querySelectorAll('[data-si-module]').forEach(el=>moduleEls[el.dataset.siModule]=el);
let token=sessionStorage.getItem('cotativa_si_token')||'';let stopped=false;let timer=null;let latest=null;

const safe=s=>String(s??'').replace(/[&<>"']/g,m=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m]));
function showError(el,msg){if(!el)return;el.textContent=msg||'';el.hidden=!msg}
function setHost(host){hostEls.forEach(el=>el.textContent=host||'site')}
function scrollWorkspace(){workspace?.scrollIntoView({behavior:'smooth',block:'start'})}
async function api(url,opts={}){const r=await fetch(url,{cache:'no-store',credentials:'same-origin',...opts});let j={};try{j=await r.json()}catch{}if(!r.ok||!j.ok)throw new Error(j.message||'Não foi possível concluir esta etapa.');return j}

function paintModules(progress){
  (progress?.modules||[]).forEach(m=>{const el=moduleEls[m.key];if(!el)return;
    const bar=el.querySelector('[data-si-module-bar]'),pct=el.querySelector('[data-si-module-percent]'),state=el.querySelector('[data-si-module-state]');
    if(bar)bar.style.width=Math.max(0,Math.min(100,Number(m.percent)||0))+'%';
    if(pct)pct.textContent=(Number(m.percent)||0)+'%';
    if(state)state.textContent=m.state||'Aguardando';
  });
}
function paintFeed(events){
  if(!feed)return;feed.innerHTML='';
  (events||[]).slice(-8).forEach(ev=>{const row=document.createElement('div');row.className='si-event '+(ev.type||'info');row.innerHTML='<i></i><span>'+safe(ev.text||'')+'</span>';feed.appendChild(row)});
  if(!feed.children.length)feed.innerHTML='<div class="si-event live"><i></i><span>Preparando o Cotativa Technical Engine…</span></div>';
}
function scoreClass(n){return n>=85?'good':(n>=65?'mid':'low')}
function paintResult(result){
  if(!result||!resultSection)return;
  resultSection.hidden=false;
  const score=Number(result.score)||0;
  const ring=resultSection.querySelector('[data-si-score-ring]');if(ring)ring.style.setProperty('--score',score);
  const scoreVal=resultSection.querySelector('[data-si-score]');if(scoreVal)scoreVal.textContent=score;
  const map={seo:'SEO',performance:'Performance',security:'Segurança',accessibility:'Acessibilidade',best_practices:'Boas práticas',conversion:'Conversão'};
  Object.keys(map).forEach(k=>{const el=resultSection.querySelector('[data-si-score-'+k.replace('_','-')+']');if(el){el.textContent=Number(result.scores?.[k]||0);el.closest('article')?.setAttribute('data-score-state',scoreClass(Number(result.scores?.[k]||0)))}});
  const a=result.analysis||{};
  const aiBadge=resultSection.querySelector('[data-si-ai-badge]');if(aiBadge)aiBadge.textContent=result.ai_used?'IA Cotativa · análise concluída':'Cotativa Intelligence · análise concluída';
  const h=resultSection.querySelector('[data-si-ai-headline]');if(h)h.textContent=a.headline||'Diagnóstico concluído';
  const s=resultSection.querySelector('[data-si-ai-summary]');if(s)s.textContent=a.summary||'Consolidamos os principais sinais técnicos encontrados.';
  const p=resultSection.querySelector('[data-si-ai-priority]');if(p)p.textContent=a.priority||'Veja abaixo os pontos que merecem atenção.';
  const impact=resultSection.querySelector('[data-si-business-impact]');if(impact)impact.textContent=a.business_impact||'Priorize o que afeta descoberta, confiança, velocidade e mensuração.';
  const ops=resultSection.querySelector('[data-si-opportunities]');if(ops){ops.innerHTML='';(a.opportunities||[]).slice(0,3).forEach(x=>ops.insertAdjacentHTML('beforeend','<li>'+safe(x)+'</li>'))}
  const healthy=resultSection.querySelector('[data-si-healthy]');if(healthy){healthy.innerHTML='';(a.healthy||[]).slice(0,3).forEach(x=>healthy.insertAdjacentHTML('beforeend','<li>'+safe(x)+'</li>'))}
  const findings=resultSection.querySelector('[data-si-findings]');if(findings){findings.innerHTML='';(result.findings||[]).forEach(f=>{const sev=String(f.severity||'INFO').toLowerCase();const label=sev==='critical'?'Crítico':(sev==='warning'?'Alerta':(sev==='ok'?'OK':'Info'));findings.insertAdjacentHTML('beforeend','<article class="si-public-finding '+sev+'"><b>'+label+'</b><p>'+safe(f.message||'')+'</p></article>')})}
  const hidden=Number(result.findings_hidden)||0;const count=resultSection.querySelector('[data-si-hidden-count]');if(count)count.textContent=hidden>0?hidden+' análise(s) adicional(is) disponíveis':'Diagnóstico completo disponível';
  const unlock=resultSection.querySelector('[data-si-unlock]');const unlocked=resultSection.querySelector('[data-si-unlocked]');
  if(result.unlocked){if(unlock)unlock.hidden=true;if(unlocked)unlocked.classList.add('visible')}else{if(unlock)unlock.hidden=false;if(unlocked)unlocked.classList.remove('visible')}
}
function paint(j){
  latest=j;workspace.hidden=false;setHost(j.host);
  const t=Number(j.progress?.total)||1;if(totalBar)totalBar.style.width=t+'%';if(totalPct)totalPct.textContent=t+'%';
  if(totalStage)totalStage.textContent=j.complete?'Diagnóstico concluído':(j.scan?.stage||'Analisando site');
  if(totalMessage)totalMessage.textContent=j.complete?'Cotativa Intelligence consolidou o diagnóstico técnico e comercial.':(j.scan?.message||'Processando sinais técnicos reais.');
  paintModules(j.progress);paintFeed(j.events);
  if(metricUrls)metricUrls.textContent=Number(j.scan?.urls||0);
  if(metricSignals)metricSignals.textContent=j.result?Number(j.result.findings_total||0):'—';
  if(metricAi)metricAi.textContent=j.complete?(j.result?.ai_used?'IA concluída':'Inteligência concluída'):(j.progress?.modules?.find(m=>m.key==='ai')?.state||'Aguardando dados');
  if(j.error&&!j.complete)showError(startError,j.error);
  if(j.complete&&j.result){paintResult(j.result);stopped=true;clearTimeout(timer);setTimeout(()=>resultSection?.scrollIntoView({behavior:'smooth',block:'start'}),450)}
}
async function poll(){if(!token||stopped)return;try{const j=await api(endpoint+'?action=status&token='+encodeURIComponent(token));paint(j)}catch(e){showError(startError,e.message)}if(!stopped)timer=setTimeout(poll,4000)}

startForm?.addEventListener('submit',async e=>{e.preventDefault();showError(startError,'');stopped=false;clearTimeout(timer);resultSection.hidden=true;if(startBtn){startBtn.disabled=true;startBtn.textContent='Iniciando análise…'}
  const fd=new FormData(startForm);const body={url:String(fd.get('url')||''),company_site:String(fd.get('company_site')||'')};
  try{const j=await api(endpoint+'?action=start',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)});token=j.token;sessionStorage.setItem('cotativa_si_token',token);setHost(j.host);workspace.hidden=false;scrollWorkspace();timer=setTimeout(poll,600)}
  catch(err){showError(startError,err.message)}
  finally{if(startBtn){startBtn.disabled=false;startBtn.textContent='Analisar meu site'}}
});

app.querySelector('[data-si-new-scan]')?.addEventListener('click',()=>{stopped=true;clearTimeout(timer);token='';sessionStorage.removeItem('cotativa_si_token');workspace.hidden=true;resultSection.hidden=true;startForm?.reset();window.scrollTo({top:0,behavior:'smooth'})});

function cotSafeUtmForLead(){
  if(navigator.globalPrivacyControl===true || navigator.doNotTrack==='1')return {};
  const keys=['utm_source','utm_medium','utm_campaign','utm_content','utm_term'];
  let previous={};
  try {
    const saved=JSON.parse(sessionStorage.getItem('cot_utm_last')||'{}');
    if(saved && Date.now()-(Number(saved.recorded_at)||0)<86400000)previous=saved;
  }catch(_){}
  const query=new URLSearchParams(location.search);
  const values={};
  for(const key of keys){
    const raw=String(query.get(key)||previous[key]||'').trim();
    if(raw===''||/@/.test(raw)||/\d{9,}/.test(raw))continue;
    const slug=raw.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'')
      .replace(/[^a-z0-9_-]+/g,'-').replace(/^-+|-+$/g,'').slice(0,100);
    if(slug)values[key]=slug;
  }
  return values.utm_source&&values.utm_medium&&values.utm_campaign?values:{};
}

const leadForm=app.querySelector('[data-si-lead-form]');const leadError=app.querySelector('[data-si-lead-error]');
leadForm?.addEventListener('submit',async e=>{e.preventDefault();showError(leadError,'');if(!token)return;const btn=leadForm.querySelector('button[type=submit]');if(btn){btn.disabled=true;btn.textContent='Liberando diagnóstico…'}const fd=new FormData(leadForm);const body={token,name:String(fd.get('name')||''),company:String(fd.get('company')||''),sector:String(fd.get('sector')||''),phone:String(fd.get('phone')||''),email:String(fd.get('email')||''),company_site:String(fd.get('company_site')||'')};Object.assign(body,cotSafeUtmForLead());
  try{const j=await api(endpoint+'?action=capture',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)});if(j.captured){window.location.assign('/diagnostico-site/obrigado/')}else{paint(j);throw new Error('Seu diagnóstico ainda não está liberado.')}}
  catch(err){showError(leadError,err.message)}
  finally{if(btn){btn.disabled=false;btn.textContent='Ver meu plano personalizado →'}}
});

if(token){workspace.hidden=false;timer=setTimeout(poll,250)}
})();