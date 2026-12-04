(function(){
  'use strict';

  var dialog=document.getElementById('prospector-inbound-dialog');
  if(!dialog) return;

  var title=dialog.querySelector('[data-inbound-title]');
  var status=dialog.querySelector('[data-inbound-status]');
  var meta=dialog.querySelector('[data-inbound-meta]');
  var body=dialog.querySelector('[data-inbound-body]');
  var attachments=dialog.querySelector('[data-inbound-attachments]');
  var reply=dialog.querySelector('[data-inbound-reply]');
  var currentId=0;

  function addDetail(label,value){
    var item=document.createElement('div');
    var key=document.createElement('span');
    var val=document.createElement('strong');
    key.textContent=label;
    val.textContent=String(value||'—');
    item.append(key,val);
    meta.appendChild(item);
  }
  function show(){
    if(typeof dialog.showModal==='function'&&!dialog.open) dialog.showModal();
    else dialog.setAttribute('open','');
  }
  function close(){
    if(typeof dialog.close==='function'&&dialog.open) dialog.close();
    else dialog.removeAttribute('open');
  }
  function clean(){
    title.textContent='Abrindo mensagem…';
    status.textContent='Carregando o conteúdo original da caixa…';
    meta.replaceChildren();
    body.textContent='';
    attachments.replaceChildren();
    reply.hidden=true;
    reply.removeAttribute('href');
  }
  function appendAttachments(items,id){
    if(!items||!items.length) return;
    var header=document.createElement('h4');
    header.textContent='Anexos ('+items.length+')';
    attachments.appendChild(header);
    items.forEach(function(file){
      var item=document.createElement('div');
      item.className='prospector-inbound-attachment';
      var name=document.createElement('span');
      name.textContent=file.filename||'Anexo';
      var detail=document.createElement('small');
      detail.textContent=(Math.round((Number(file.bytes)||0)/1024)||0)+' KB';
      item.appendChild(name);
      item.appendChild(detail);
      if(file.available){
        var link=document.createElement('a');
        link.href='/admin/api/prospector-inbound.php?id='+encodeURIComponent(id)+'&part='+encodeURIComponent(file.part_id);
        link.textContent='Baixar';
        link.setAttribute('download',file.filename||'anexo');
        item.appendChild(link);
      }else{
        var unavailable=document.createElement('small');
        unavailable.textContent='Abrir na caixa de origem';
        item.appendChild(unavailable);
      }
      attachments.appendChild(item);
    });
  }
  async function openMessage(id){
    if(!Number.isInteger(id)||id<=0) return;
    currentId=id;
    clean();
    show();
    try{
      var response=await fetch('/admin/api/prospector-inbound.php?id='+encodeURIComponent(id),{
        method:'GET',credentials:'same-origin',cache:'no-store',
        headers:{'Accept':'application/json'}
      });
      var json=await response.json();
      if(!response.ok||!json.ok) throw new Error(json.message||'Não foi possível carregar o original.');
      if(currentId!==id) return;
      var item=json.message||{};
      title.textContent=item.subject||'Mensagem sem assunto';
      status.textContent=item.truncated
        ?'Mensagem grande: o texto foi limitado para leitura segura. Consulte a caixa original para o restante.'
        :'Mensagem original recebida em '+(item.mailbox||'');
      addDetail('Empresa',item.lead_name);
      addDetail('De',item.from);
      addDetail('Para',item.to);
      addDetail('Data',item.date);
      body.textContent=item.body||'[Mensagem sem texto]';
      appendAttachments(item.attachments||[],id);

      var match=String(item.from||'').match(/<([^>]+)>/);
      var from=match?match[1]:String(item.from||'').trim();
      if(/^[^\s@<>]+@[^\s@<>]+\.[^\s@<>]+$/.test(from)){
        reply.href='mailto:'+encodeURIComponent(from).replace(/%40/g,'@')+'?subject='+encodeURIComponent('Re: '+(item.subject||''));
        reply.hidden=false;
      }
    }catch(e){
      if(currentId!==id) return;
      status.textContent='Não foi possível abrir o e-mail completo.';
      body.textContent=String(e&&e.message||'Verifique se a caixa de origem continua conectada.');
    }
  }

  document.querySelectorAll('[data-prospector-inbound-open]').forEach(function(btn){
    btn.addEventListener('click',function(){
      openMessage(parseInt(btn.getAttribute('data-message-id')||'0',10));
    });
  });
  dialog.querySelectorAll('[data-inbound-close]').forEach(function(btn){
    btn.addEventListener('click',close);
  });
  dialog.addEventListener('click',function(e){
    if(e.target===dialog) close();
  });
  var params=new URLSearchParams(location.search);
  var initial=parseInt(params.get('message')||'0',10);
  if(initial>0) openMessage(initial);
})();