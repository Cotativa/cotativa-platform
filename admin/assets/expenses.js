(function(){
  function parseMoney(value){
    var raw=String(value||'').replace(/R\$/g,'').replace(/\s/g,'');
    if(raw.indexOf(',')>=0) raw=raw.replace(/\./g,'').replace(',','.');
    var n=parseFloat(raw);
    return Number.isFinite(n)?n:0;
  }
  function brl(value){
    try{return new Intl.NumberFormat('pt-BR',{style:'currency',currency:'BRL'}).format(value||0);}
    catch(e){return 'R$ '+Number(value||0).toFixed(2).replace('.',',');}
  }

  var form=document.querySelector('[data-expense-form]');
  if(form){
    var type=form.querySelector('[data-expense-type]');
    var amount=form.querySelector('[data-expense-amount]');
    var qty=form.querySelector('[data-expense-quantity]');
    var count=form.querySelector('[data-expense-installment-count]');
    var dailyTotal=form.querySelector('[data-expense-daily-total]');
    var installmentValue=form.querySelector('[data-expense-installment-value]');

    function refresh(){
      var selected=type?type.value:'single';
      form.querySelectorAll('[data-expense-dynamic]').forEach(function(el){
        el.hidden=el.getAttribute('data-expense-dynamic')!==selected;
      });
      var value=parseMoney(amount&&amount.value);
      var q=Math.max(1,parseInt(qty&&qty.value||'1',10)||1);
      var c=Math.max(2,parseInt(count&&count.value||'2',10)||2);
      if(dailyTotal) dailyTotal.textContent=brl(value*q);
      if(installmentValue) installmentValue.textContent=brl(value/c);
    }
    ['input','change'].forEach(function(evt){
      form.addEventListener(evt,function(e){
        if(e.target===type||e.target===amount||e.target===qty||e.target===count) refresh();
      });
    });
    refresh();
  }

  document.querySelectorAll('[data-installment-card]').forEach(function(card){
    function pending(){
      return Array.prototype.slice.call(card.querySelectorAll('[data-installment-check]'));
    }
    function clear(){
      pending().forEach(function(cb){cb.checked=false;});
    }
    card.querySelectorAll('[data-installment-shortcut]').forEach(function(btn){
      btn.addEventListener('click',function(){
        var list=pending();
        if(!list.length) return;
        clear();
        var mode=btn.getAttribute('data-installment-shortcut');
        if(mode==='all'){
          list.forEach(function(cb){cb.checked=true;});
          return;
        }
        if(mode==='current-last'){
          list[0].checked=true;
          if(list.length>1) list[list.length-1].checked=true;
          return;
        }
        if(mode==='last-n'){
          var field=card.querySelector('[data-last-n]');
          var n=Math.max(1,Math.min(list.length,parseInt(field&&field.value||'1',10)||1));
          list.slice(-n).forEach(function(cb){cb.checked=true;});
        }
      });
    });
  });

  // Expenses monthly history. Native links/forms remain the fallback if JS
  // or the authenticated same-origin request is unavailable.
  var expenseRoot=document.querySelector('.expenses-shell');
  if(expenseRoot && window.fetch && window.DOMParser && window.history){
    expenseRoot.classList.add('expenses-ajax-ready');
    var monthFragments=[
      '[data-expenses-calendar]',
      '[data-expenses-period-summary]',
      '[data-expenses-category-period]',
      '[data-expenses-history-period]'
    ];
    var activeRequest=null;
    var requestNumber=0;
    var initialCalendar=expenseRoot.querySelector('[data-expenses-calendar]');
    var initialYear=Number(initialCalendar && initialCalendar.dataset.expensesYear)||new Date().getFullYear();
    var initialMonth=Number(initialCalendar && initialCalendar.dataset.expensesMonth)||(new Date().getMonth()+1);

    function periodUrl(raw){
      var url=new URL(raw,window.location.href);
      if(url.origin!==window.location.origin || url.pathname!==window.location.pathname) return null;
      if(url.searchParams.get('page')!=='expenses') return null;
      var rawMonth=url.searchParams.get('month');
      var rawYear=url.searchParams.get('year');
      var month=rawMonth===null?initialMonth:Number(rawMonth);
      var year=rawYear===null?initialYear:Number(rawYear);
      if(!Number.isInteger(month)||month<1||month>12||!Number.isInteger(year)||year<2000||year>2100) return null;
      if(rawMonth===null) url.searchParams.set('month',String(month));
      if(rawYear===null) url.searchParams.set('year',String(year));
      return url;
    }
    function markBusy(value){
      monthFragments.forEach(function(selector){
        var node=expenseRoot.querySelector(selector);
        if(node) node.setAttribute('aria-busy',value?'true':'false');
      });
    }
    async function showPeriod(raw,addHistory,focusMonth){
      var url=periodUrl(raw);
      if(!url){window.location.assign(raw);return;}
      if(activeRequest) activeRequest.abort();
      var controller=new AbortController();
      activeRequest=controller;
      var sequence=++requestNumber;
      markBusy(true);
      try{
        var response=await fetch(url.href,{
          credentials:'same-origin',
          cache:'no-store',
          redirect:'follow',
          signal:controller.signal,
          headers:{'Accept':'text/html','X-Requested-With':'XMLHttpRequest'}
        });
        var responseUrl=new URL(response.url||url.href);
        if(!response.ok||responseUrl.searchParams.get('page')!=='expenses') throw new Error('Sessão ou resposta inválida');
        var html=await response.text();
        if(controller.signal.aborted||sequence!==requestNumber) return;
        var doc=new DOMParser().parseFromString(html,'text/html');
        var incoming=monthFragments.map(function(selector){return doc.querySelector(selector);});
        var old=monthFragments.map(function(selector){return expenseRoot.querySelector(selector);});
        if(incoming.some(function(el){return !el;})||old.some(function(el){return !el;})){
          throw new Error('Fragmentos de gastos indisponíveis');
        }
        incoming.forEach(function(element,index){old[index].replaceWith(element);});
        if(addHistory && url.href!==window.location.href) window.history.pushState({expensesPeriod:true},'',url.href);
        if(focusMonth){
          var selected=expenseRoot.querySelector('[data-expenses-period-link][aria-current="date"]');
          if(selected) selected.focus({preventScroll:true});
        }
      }catch(error){
        if(error && error.name==='AbortError') return;
        // Never leave a partially filtered or stale period on the screen.
        window.location.assign(url.href);
      }finally{
        if(sequence===requestNumber){
          activeRequest=null;
          markBusy(false);
        }
      }
    }

    expenseRoot.addEventListener('click',function(event){
      var link=event.target.closest('[data-expenses-period-link]');
      if(!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button!==0) return;
      var url=periodUrl(link.href);
      if(!url) return;
      event.preventDefault();
      if(url.href===window.location.href) return;
      showPeriod(url.href,true,event.detail===0);
    });
    expenseRoot.addEventListener('change',function(event){
      var select=event.target.closest('[data-expenses-year-select]');
      if(!select) return;
      var form=select.closest('[data-expenses-year-form]');
      if(!form) return;
      var url=new URL(window.location.href);
      url.searchParams.set('page','expenses');
      url.searchParams.set('year',select.value);
      url.searchParams.set('month',form.querySelector('[name="month"]').value);
      showPeriod(url.href,true,false);
    });
    expenseRoot.addEventListener('submit',function(event){
      var form=event.target.closest('[data-expenses-year-form]');
      if(!form) return;
      event.preventDefault();
      var url=new URL(window.location.href);
      var values=new FormData(form);
      url.searchParams.set('page','expenses');
      url.searchParams.set('year',String(values.get('year')||''));
      url.searchParams.set('month',String(values.get('month')||''));
      showPeriod(url.href,true,false);
    });
    window.addEventListener('popstate',function(){
      if(!expenseRoot.isConnected) return;
      if(new URL(window.location.href).searchParams.get('page')!=='expenses') return;
      showPeriod(window.location.href,false,false);
    });
  }
})();