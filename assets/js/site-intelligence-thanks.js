(()=>{'use strict';
const root=document.querySelector('[data-si-thanks]');if(!root)return;
const loading=root.querySelector('[data-thanks-loading]'),error=root.querySelector('[data-thanks-error]'),content=root.querySelector('[data-thanks-content]');
const token=sessionStorage.getItem('cotativa_si_token')||'';
const safe=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
const put=(name,val)=>{const el=root.querySelector('[data-thanks-'+name+']');if(el)el.textContent=String(val??'')};
const money=n=>new Intl.NumberFormat('pt-BR',{style:'currency',currency:'BRL',minimumFractionDigits:0,maximumFractionDigits:2}).format(Number(n)||0);
const waNumber=(root.dataset.whatsapp||'').replace(/\D/g,'');
function wa(message){return 'https://wa.me/'+waNumber+'?text='+encodeURIComponent(message)}
function card(plan,site,sector,small){
  const message='Olá, Cotativa! Fiz o diagnóstico do site '+site+' ('+sector+') e gostaria de entender o plano '+plan.name+' a partir de '+money(plan.price)+(plan.kind==='monthly'?'/mês':' por projeto')+'. Podemos conversar?';
  const scope=plan.scope&&typeof plan.scope==='object'?plan.scope:{};
  const included=Array.isArray(scope.included)?scope.included.slice(0,5):[];
  const bullets=included.length?
    '<ul class="cot-thanks-included">'+included.map(s=>'<li>'+safe(s)+'</li>').join('')+'</ul>':'';
  const lines=[
    ['Limites do serviço',scope.limits],
    ['Não incluído',scope.not_included],
    ['Entrega / prazo',scope.delivery],
  ].filter(row=>row[1]);
  const details=lines.length?
    '<details class="cot-thanks-plan-details"><summary>Ver limites e condições</summary>'+
      lines.map(row=>'<div><strong>'+safe(row[0])+':</strong> '+safe(row[1])+'</div>').join('')+
    '</details>':'';
  return '<article class="cot-thanks-plan'+(plan.featured?' is-featured':'')+'">'+
    (plan.featured?'<div class="cot-thanks-featured">Recomendado para seu diagnóstico</div>':'')+
    '<h3>'+safe(plan.name)+'</h3><p>'+safe(plan.description)+'</p>'+
    bullets+
    details+
    '<div class="cot-thanks-cost"><small>A partir de</small><strong>'+safe(money(plan.price))+'</strong><span>/ '+safe(plan.period)+'</span></div>'+
    '<a href="'+safe(wa(message))+'" target="_blank" rel="noopener noreferrer">'+(small?'Solicitar este serviço':'Quero conversar sobre este plano')+' ↗</a>'+
    '</article>';
}
async function load(){
  if(!token){loading.hidden=true;error.hidden=false;return;}
  try{
    const res=await fetch(root.dataset.endpoint+'?action=proposal',{
      method:'POST',credentials:'same-origin',cache:'no-store',
      headers:{'Accept':'application/json','Content-Type':'application/json'},
      body:JSON.stringify({token}),
    });
    const data=await res.json();
    if(!res.ok||!data.ok||!data.offer)throw Error(data.message||'Análise indisponível');
    const o=data.offer,site=String(data.host||o.site||''),sector=String(o.sector_label||'seu segmento');
    put('company',data.company||site||'sua empresa');put('host',site);put('sector',sector);
    put('priority',o.priority||'Comece pelas melhorias que afetam descoberta e contato.');
    put('score',String(o.score??'—'));put('focus',o.focus||'gerar mais contatos');
    put('sector-goal',sector);put('goal',o.goal||'gerar mais contatos qualificados');
    const plans=Array.isArray(o.plans)?o.plans:[];
    const month=root.querySelector('[data-thanks-monthly]'),once=root.querySelector('[data-thanks-once]');
    if(month)month.innerHTML=plans.filter(p=>p.kind==='monthly').map(p=>card(p,site,sector,false)).join('');
    if(once)once.innerHTML=plans.filter(p=>p.kind==='oneoff').map(p=>card(p,site,sector,true)).join('');
    put('disclaimer',o.disclaimer||'Os preços são indicativos e dependem de avaliação e escopo.');
    root.querySelectorAll('[data-thanks-whatsapp]').forEach(a=>{
      a.href=wa('Olá, Cotativa! Fiz o diagnóstico de '+site+' ('+sector+', nota '+o.score+'/100). Minha prioridade é '+o.focus+'. Quero conversar sobre uma proposta para '+(data.company||'minha empresa')+'.');
    });
    loading.hidden=true;error.hidden=true;content.hidden=false;
  }catch(e){loading.hidden=true;error.hidden=false;}
}
load();
})();