(()=>{
  document.querySelectorAll('[data-copy-button]').forEach(button=>{
    button.addEventListener('click',async()=>{
      const box=button.closest('.pp-copy-row');
      const value=box&&box.querySelector('[data-copy-value]');
      if(!value)return;
      try{
        await navigator.clipboard.writeText(value.textContent.trim());
        button.textContent='Copiado ✓';
        setTimeout(()=>button.textContent='Copiar chave',1800);
      }catch(_e){
        button.textContent='Copie manualmente';
      }
    });
  });

  const charge=document.querySelector('[data-proof-charge]');
  const amount=document.querySelector('[data-proof-amount]');
  if(charge&&amount){
    const syncAmount=()=>{
      const option=charge.options[charge.selectedIndex];
      const remaining=Number(option&&option.dataset.remaining||0);
      if(Number.isFinite(remaining)&&remaining>0){
        amount.value=remaining.toLocaleString('pt-BR',{minimumFractionDigits:2,maximumFractionDigits:2});
      }else{
        amount.value='';
      }
    };
    charge.addEventListener('change',syncAmount);
    if(charge.options.length===2){
      charge.selectedIndex=1;
      syncAmount();
    }
  }
})();