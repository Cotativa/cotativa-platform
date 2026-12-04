import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

const source=readFileSync(new URL('../admin/assets/expenses.js',import.meta.url),'utf8');
const fragments=[
  '[data-expenses-calendar]',
  '[data-expenses-period-summary]',
  '[data-expenses-category-period]',
  '[data-expenses-history-period]'
];
const active={};
const handlers={};
const windowHandlers={};
const requests=[];
let replaces=0,pushes=0,redirects=0,focuses=0;
const draft={description:'Valor não salvo pelo usuário'};

function elementFor(selector){
  return {
    dataset:{expensesYear:'2026',expensesMonth:'11'},
    setAttribute(){},
    replaceWith(next){active[selector]=next;replaces++;},
    focus(){focuses++;}
  };
}
fragments.forEach(selector=>active[selector]=elementFor(selector));

const expenseRoot={
  classList:{add(name){assert.equal(name,'expenses-ajax-ready');}},
  isConnected:true,
  querySelector(selector){
    if(selector==='[data-expenses-period-link][aria-current="date"]')return elementFor(selector);
    return active[selector]||null;
  },
  addEventListener(type,handler){handlers[type]=handler;}
};
const doc={
  querySelector(selector){return selector==='.expenses-shell'?expenseRoot:null;},
  querySelectorAll(){return [];}
};
const location={
  href:'https://cotativa.com/admin/?page=expenses',
  origin:'https://cotativa.com',
  pathname:'/admin/',
  assign(url){redirects++;this.href=url;}
};
const window={
  location,
  fetch:async url=>{
    requests.push(url);
    return {ok:true,url,text:async()=>'<html lang="pt-BR"><body></body></html>'};
  },
  DOMParser:class{
    parseFromString(_html,type){
      assert.equal(type,'text/html');
      return {querySelector:selector=>fragments.includes(selector)?elementFor(selector):null};
    }
  },
  history:{
    pushState(_state,_title,url){pushes++;location.href=url;}
  },
  addEventListener(type,handler){windowHandlers[type]=handler;}
};
vm.runInNewContext(source,{window,document:doc,fetch:window.fetch,DOMParser:window.DOMParser,URL,AbortController,Intl,Number,parseInt,parseFloat,FormData,console});
const settle=()=>new Promise(resolve=>setImmediate(resolve));

let prevented=false;
handlers.click({
  target:{closest:()=>({href:'https://cotativa.com/admin/?page=expenses&year=2026&month=10'})},
  ctrlKey:false,metaKey:false,shiftKey:false,altKey:false,button:0,detail:1,
  preventDefault(){prevented=true;}
});
await settle();
assert.equal(prevented,true,'AJAX must intercept ordinary month navigation');
assert.equal(replaces,4,'All four month-dependent sections must refresh');
assert.equal(pushes,1,'A month click must create exactly one history entry');
assert.equal(redirects,0,'A successful month click must not reload the page');
assert.equal(new URL(location.href).searchParams.get('month'),'10');

handlers.change({
  target:{closest:()=>({
    value:'2025',
    closest:()=>({querySelector:()=>({value:'10'})})
  })}
});
await settle();
assert.equal(replaces,8,'Year change must refresh all four sections');
assert.equal(pushes,2,'Year selection must be included in navigation history');
assert.equal(new URL(location.href).searchParams.get('year'),'2025');

location.href='https://cotativa.com/admin/?page=expenses';
windowHandlers.popstate();
await settle();
assert.equal(replaces,12,'Back/forward must restore all period sections');
assert.equal(pushes,2,'Browser history restoration must not push another entry');
assert.equal(redirects,0,'Back/forward must not reload the page when the request works');
assert.ok(requests.at(-1).includes('month=11'),'Initial bare URL must restore its original month');
assert.ok(requests.at(-1).includes('year=2026'),'Initial bare URL must restore its original year');
assert.equal(draft.description,'Valor não salvo pelo usuário','Unsaved form data must remain untouched');

let modifiedClickPrevented=false;
handlers.click({
  target:{closest:()=>({href:'https://cotativa.com/admin/?page=expenses&year=2026&month=12'})},
  ctrlKey:true,metaKey:false,shiftKey:false,altKey:false,button:0,detail:1,
  preventDefault(){modifiedClickPrevented=true;}
});
assert.equal(modifiedClickPrevented,false,'Ctrl-click must preserve native browser navigation');
assert.equal(requests.length,3,'Modified click must not fetch unexpectedly');

console.log('EXPENSES_AJAX_MONTH_NAVIGATION_OK',JSON.stringify({
  sections:replaces,historyPushes:pushes,requests:requests.length,redirects,focuses
}));
