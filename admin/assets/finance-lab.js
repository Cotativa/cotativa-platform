(()=>{
  // Open the separate financial SMTP account setup when linked directly.
  const openFinanceMailSettings=()=>{
    if(location.hash!=='#finance-smtp')return;
    const section=document.getElementById('finance-smtp');
    if(!(section instanceof HTMLDetailsElement))return;
    section.open=true;
    requestAnimationFrame(()=>section.scrollIntoView({block:'start',behavior:'smooth'}));
  };
  window.addEventListener('hashchange',openFinanceMailSettings);
  openFinanceMailSettings();

  const search=document.querySelector('[data-finance-search]');
  if(search){
    const cards=[...document.querySelectorAll('[data-finance-client]')];
    search.addEventListener('input',()=>{
      const q=search.value.toLocaleLowerCase('pt-BR').trim();
      cards.forEach(card=>{card.hidden=!!q && !(card.dataset.search||'').includes(q);});
    });
  }

  document.querySelectorAll('[data-finance-ai-description]').forEach(button=>{
    button.addEventListener('click',async()=>{
      const form=button.closest('form');
      if(!form)return;

      const textarea=form.querySelector('[data-finance-description]');
      const status=form.querySelector('[data-finance-ai-status]');
      if(!textarea||!status)return;

      const selected=[...form.querySelectorAll('input[name="services[]"]:checked')];
      if(selected.length===0){
        status.textContent='Selecione pelo menos um serviço antes de gerar.';
        status.dataset.state='error';
        return;
      }

      const originalLabel=button.textContent;
      button.disabled=true;
      button.textContent='Gerando...';
      status.textContent='A IA está montando o escopo com base nos serviços selecionados.';
      status.dataset.state='loading';

      try{
        const data=new FormData(form);
        data.set('action','finance_lab_ai_description');

        const response=await fetch('/admin/billing-lab.php',{
          method:'POST',
          body:data,
          credentials:'same-origin',
          headers:{'X-Requested-With':'XMLHttpRequest'}
        });

        let payload=null;
        try{
          payload=await response.json();
        }catch(_error){
          throw new Error('A resposta da IA não pôde ser interpretada.');
        }

        if(!response.ok || !payload || !payload.ok){
          throw new Error((payload&&payload.message)||'Não foi possível gerar a descrição.');
        }

        textarea.value=String(payload.description||'').trim();
        textarea.dispatchEvent(new Event('input',{bubbles:true}));

        const model=String(payload.model||'IA Cotativa');
        status.textContent='Descrição gerada com '+model+(payload.fallback_used?' (fallback)':'')+'. Revise antes de salvar.';
        status.dataset.state='success';
        textarea.focus();
      }catch(error){
        status.textContent=error&&error.message?error.message:'Falha ao gerar a descrição com IA.';
        status.dataset.state='error';
      }finally{
        button.disabled=false;
        button.textContent=originalLabel;
      }
    });
  });

  const money=(value)=>new Intl.NumberFormat('pt-BR',{style:'currency',currency:'BRL'}).format((Number(value)||0)/100);
  const toCents=(raw)=>{
    let value=String(raw||'').trim().replace(/\s/g,'');
    if(!value)return 0;
    if(value.includes(',')){
      value=value.replace(/\./g,'').replace(',','.');
    }
    const number=Number(value);
    return Number.isFinite(number)?Math.round(number*100):0;
  };
  const centsInput=(cents)=>(Math.max(0,cents)/100).toLocaleString('pt-BR',{minimumFractionDigits:2,maximumFractionDigits:2});

  document.querySelectorAll('[data-finance-charge-form]').forEach(form=>{
    const contract=form.querySelector('[data-finance-charge-contract]');
    const competence=form.querySelector('[data-finance-competence]');
    const container=form.querySelector('[data-installments]');
    const add=form.querySelector('[data-add-installment]');
    const expectedEl=form.querySelector('[data-charge-expected]');
    const sumEl=form.querySelector('[data-charge-sum]');
    const balanceEl=form.querySelector('[data-charge-balance]');
    if(!contract||!competence||!container||!add||!expectedEl||!sumEl||!balanceEl)return;

    const expectedCents=()=>{
      const option=contract.options[contract.selectedIndex];
      return Math.round((Number(option&&option.dataset.amount||0)||0)*100);
    };

    const defaultDue=()=>{
      const option=contract.options[contract.selectedIndex];
      const day=Math.max(0,Number(option&&option.dataset.billingDay||0)||0);
      const month=String(competence.value||'');
      if(!day||!/^[0-9]{4}-[0-9]{2}$/.test(month))return '';
      const parts=month.split('-');
      const year=Number(parts[0]);
      const monthNumber=Number(parts[1]);
      const lastDay=new Date(year,monthNumber,0).getDate();
      const safeDay=Math.min(day,lastDay);
      return month+'-'+String(safeDay).padStart(2,'0');
    };

    const renumber=()=>{
      const rows=[...container.querySelectorAll('[data-installment-row]')];
      rows.forEach((row,index)=>{
        const number=row.querySelector('.fl-installment-number');
        const remove=row.querySelector('[data-remove-installment]');
        if(number)number.textContent='Parcela '+(index+1);
        if(remove)remove.disabled=rows.length===1;
      });
    };

    const updateTotals=()=>{
      const expected=expectedCents();
      let sum=0;
      container.querySelectorAll('[data-installment-amount]').forEach(input=>{sum+=toCents(input.value);});
      const diff=expected-sum;
      expectedEl.textContent=money(expected);
      sumEl.textContent=money(sum);
      if(diff===0){
        balanceEl.textContent='Valores fecham exatamente';
        balanceEl.dataset.state='ok';
      }else if(diff>0){
        balanceEl.textContent='Falta '+money(diff);
        balanceEl.dataset.state='warn';
      }else{
        balanceEl.textContent='Excede '+money(Math.abs(diff));
        balanceEl.dataset.state='error';
      }
    };

    const makeRow=()=>{
      const row=document.createElement('div');
      row.className='fl-installment-row';
      row.dataset.installmentRow='';
      row.innerHTML='<span class="fl-installment-number"></span><label><span>Valor</span><input name="installment_amount[]" inputmode="decimal" required data-installment-amount></label><label><span>Vencimento</span><input type="date" name="installment_due[]" required data-installment-due></label><button type="button" class="fl-remove-installment" data-remove-installment aria-label="Remover parcela">×</button>';
      container.appendChild(row);
      return row;
    };

    const bindRows=()=>{
      container.querySelectorAll('[data-installment-row]').forEach(row=>{
        const amount=row.querySelector('[data-installment-amount]');
        const remove=row.querySelector('[data-remove-installment]');
        if(amount&&!amount.dataset.bound){
          amount.dataset.bound='1';
          amount.addEventListener('input',updateTotals);
        }
        if(remove&&!remove.dataset.bound){
          remove.dataset.bound='1';
          remove.addEventListener('click',()=>{
            if(container.querySelectorAll('[data-installment-row]').length<=1)return;
            row.remove();
            renumber();
            updateTotals();
          });
        }
      });
      renumber();
      updateTotals();
    };

    const seedFirst=()=>{
      const rows=[...container.querySelectorAll('[data-installment-row]')];
      if(!rows.length)makeRow();
      const first=container.querySelector('[data-installment-row]');
      const amount=first&&first.querySelector('[data-installment-amount]');
      const due=first&&first.querySelector('[data-installment-due]');
      if(amount&&!String(amount.value||'').trim())amount.value=centsInput(expectedCents());
      if(due&&!due.value)due.value=defaultDue();
      bindRows();
    };

    contract.addEventListener('change',()=>{
      const rows=[...container.querySelectorAll('[data-installment-row]')];
      if(rows.length===1){
        const amount=rows[0].querySelector('[data-installment-amount]');
        const due=rows[0].querySelector('[data-installment-due]');
        if(amount)amount.value=centsInput(expectedCents());
        if(due)due.value=defaultDue();
      }
      updateTotals();
    });

    competence.addEventListener('change',()=>{
      const rows=[...container.querySelectorAll('[data-installment-row]')];
      if(rows.length===1){
        const due=rows[0].querySelector('[data-installment-due]');
        if(due)due.value=defaultDue();
      }
    });

    add.addEventListener('click',()=>{
      const row=makeRow();
      const due=row.querySelector('[data-installment-due]');
      if(due)due.value=defaultDue();
      bindRows();
      const amount=row.querySelector('[data-installment-amount]');
      if(amount)amount.focus();
    });

    form.addEventListener('submit',(event)=>{
      const expected=expectedCents();
      let sum=0;
      container.querySelectorAll('[data-installment-amount]').forEach(input=>{sum+=toCents(input.value);});
      if(expected!==sum){
        event.preventDefault();
        balanceEl.textContent='Ajuste as parcelas antes de salvar. Previsto '+money(expected)+' e parcelado '+money(sum)+'.';
        balanceEl.dataset.state='error';
      }
    });

    seedFirst();
  });
})();

;(()=>{
  document.querySelectorAll('[data-payment-method-form]').forEach(form=>{
    const type=form.querySelector('[data-payment-method-type]');
    const groups=[...form.querySelectorAll('[data-method-fields]')];
    if(!type)return;
    const refresh=()=>{
      groups.forEach(group=>{group.hidden=group.dataset.methodFields!==type.value;});
    };
    type.addEventListener('change',refresh);
    refresh();
  });

  const copyText=async(field)=>{
    const value=String(field&&('value' in field?field.value:field.textContent)||'');
    if(!value)return false;
    if(navigator.clipboard&&window.isSecureContext){
      try{
        await navigator.clipboard.writeText(value);
        return true;
      }catch(_error){}
    }
    try{
      field.focus();
      if(typeof field.select==='function')field.select();
      if(typeof field.setSelectionRange==='function')field.setSelectionRange(0,value.length);
      return document.execCommand('copy');
    }catch(_error){
      return false;
    }
  };

  document.querySelectorAll('[data-copy-share]').forEach(button=>{
    button.addEventListener('click',async()=>{
      const box=button.closest('.fl-share-ready, .fl-quality-checkout, .fl-mp-webhook, .fl-share-url')||button.parentElement;
      const input=box&&box.querySelector('[data-share-url]');
      if(!input)return;
      const original=button.textContent;
      const ok=await copyText(input);
      button.textContent=ok?'Copiado ✓':'Selecione e copie';
      if(!ok){
        input.focus();
        if(typeof input.select==='function')input.select();
      }
      setTimeout(()=>button.textContent=original,1800);
    });
  });
})();

;(()=>{
  document.querySelectorAll('[data-mp-settings-form]').forEach(form=>{
    const mode=form.querySelector('[data-mp-mode]');
    const panels=[...form.querySelectorAll('[data-mp-environment-panel]')];
    const note=form.querySelector('[data-mp-mode-note]');
    if(!mode)return;

    const sync=()=>{
      const selected=String(mode.value||'test');
      panels.forEach(panel=>{
        panel.hidden=panel.dataset.mpEnvironmentPanel!==selected;
      });
      document.querySelectorAll('[data-mp-test-only]').forEach(block=>{
        block.hidden=selected!=='test';
      });
      if(note){
        note.textContent=selected==='production'
          ?'Produção selecionada. Campos e ferramentas de teste ficam ocultos.'
          :'Teste selecionado. Nenhum dado de produção é exibido aqui.';
      }
    };

    mode.addEventListener('change',sync);
    sync();
  });
})();

;(()=>{
  document.querySelectorAll('[data-one-off-form]').forEach(form=>{
    const toggle=form.querySelector('[data-one-off-received-toggle]');
    const fields=form.querySelector('[data-one-off-received-fields]');
    if(!toggle||!fields)return;
    const sync=()=>{fields.hidden=!toggle.checked;};
    toggle.addEventListener('change',sync);
    sync();
  });
})();

;(()=>{
  const key='cotativa.financeLab.periodScrollY';

  const remember=()=>{
    try{
      sessionStorage.setItem(key,String(Math.max(0,window.scrollY||window.pageYOffset||0)));
    }catch(_error){}
  };

  const restore=()=>{
    let raw=null;
    try{
      raw=sessionStorage.getItem(key);
      if(raw===null)return;
      sessionStorage.removeItem(key);
    }catch(_error){
      return;
    }

    const y=Number(raw);
    if(!Number.isFinite(y)||y<0)return;

    try{
      if('scrollRestoration' in history)history.scrollRestoration='manual';
    }catch(_error){}

    const apply=()=>window.scrollTo({top:y,left:0,behavior:'auto'});
    requestAnimationFrame(()=>{
      apply();
      requestAnimationFrame(apply);
    });
  };

  document.querySelectorAll('[data-finance-period-link]').forEach(link=>{
    link.addEventListener('click',event=>{
      if(event.defaultPrevented||event.metaKey||event.ctrlKey||event.shiftKey||event.altKey)return;
      remember();
    });
  });

  const yearForm=document.querySelector('[data-finance-year-form]');
  if(yearForm){
    yearForm.addEventListener('submit',remember);
    const yearSelect=yearForm.querySelector('[data-finance-year-select]');
    if(yearSelect){
      yearSelect.addEventListener('change',()=>{
        remember();
        yearForm.submit();
      });
    }
  }

  restore();
})();

;(()=>{
  document.querySelectorAll('[data-copy-comm]').forEach(button=>{
    button.addEventListener('click',async()=>{
      const card=button.closest('.fl-comm-row');
      const field=card&&card.querySelector('[data-comm-message]');
      if(!field)return;
      const text=field.value||field.textContent||'';
      try{
        await navigator.clipboard.writeText(text);
        const original=button.textContent;
        button.textContent='Copiado ✓';
        setTimeout(()=>button.textContent=original,1600);
      }catch(_error){
        field.focus();
        field.select();
        button.textContent='Selecione e copie';
      }
    });
  });
})();

;(()=>{
  // v4.26.8 — Finance Lab uses the same Global Action Progress visual contract as the Admin.
  const wrap=document.createElement('div');
  wrap.className='action-progress';
  wrap.dataset.actionProgress='1';
  wrap.innerHTML='<div class="action-progress-card"><div class="action-progress-head"><span data-action-progress-label>Executando ação…</span><b data-action-progress-percent>0%</b></div><div class="action-progress-track"><i data-action-progress-bar></i></div><small data-action-progress-message>Preparando…</small></div>';
  document.body.appendChild(wrap);

  const label=wrap.querySelector('[data-action-progress-label]');
  const percent=wrap.querySelector('[data-action-progress-percent]');
  const bar=wrap.querySelector('[data-action-progress-bar]');
  const message=wrap.querySelector('[data-action-progress-message]');
  let timer=null;

  const set=(value,text='')=>{
    const n=Math.max(0,Math.min(100,Number(value)||0));
    if(percent)percent.textContent=Math.round(n)+'%';
    if(bar)bar.style.width=n+'%';
    if(message&&text)message.textContent=text;
  };

  const start=(title='Executando ação…',text='Enviando solicitação ao servidor…')=>{
    if(timer)clearInterval(timer);
    wrap.classList.remove('success','error');
    wrap.classList.add('show');
    if(label)label.textContent=title;
    set(8,text);
    let value=8;
    timer=setInterval(()=>{
      value=Math.min(88,value+Math.max(1,(88-value)*.08));
      set(value,value<35?'Processando…':value<70?'Executando operação…':'Finalizando e validando…');
    },420);
  };

  const reset=()=>{
    if(timer)clearInterval(timer);
    timer=null;
    wrap.classList.remove('show','success','error');
    set(0,'Preparando…');
    document.querySelectorAll('form[data-finance-progress-active="1"]').forEach(form=>{
      delete form.dataset.financeProgressActive;
    });
  };

  window.CotativaFinanceActionProgress={start,set,reset};

  const actionCopy={
    finance_lab_smtp_save:['Salvando SMTP…','Protegendo credenciais e validando configurações…'],
    finance_lab_smtp_test:['Testando SMTP…','Conectando ao servidor de e-mail e validando autenticação…'],
    finance_lab_smtp_dispatch_now:['Processando fila de e-mails…','Revalidando cobranças e enviando comunicações elegíveis…'],
    finance_lab_mp_save:['Salvando Mercado Pago…','Protegendo credenciais e configurando o checkout financeiro…'],
    finance_lab_mp_test:['Testando Mercado Pago…','Validando o Access Token com a API do Mercado Pago…'],
    finance_lab_comms_prepare:['Atualizando comunicações…','Verificando vencimentos, pagamentos e próximos avisos…'],
    finance_lab_comms_templates_save:['Salvando modelos…','Atualizando textos da régua de cobrança…'],
    finance_lab_comms_mark_sent:['Atualizando histórico…','Registrando comunicação como enviada…'],
    finance_lab_comms_snooze:['Adiando comunicação…','Reprogramando o próximo processamento…'],
    finance_lab_comms_dismiss:['Dispensando comunicação…','Atualizando o histórico financeiro…'],
    finance_lab_client_create:['Salvando cliente…','Validando e cadastrando os dados do cliente…'],
    finance_lab_client_update:['Atualizando cliente…','Validando contato de cobranca e salvando o cadastro…'],
    finance_lab_contract_create:['Salvando contrato…','Criando contrato e serviços recorrentes…'],
    finance_lab_contract_update:['Atualizando contrato…','Salvando alterações do contrato…'],
    finance_lab_competency_create:['Criando cobrança…','Validando parcelas, vencimentos e competência…'],
    finance_lab_payment_method_save:['Salvando forma de pagamento…','Atualizando os dados financeiros com segurança…'],
    finance_lab_share_create:['Gerando link seguro…','Preparando o portal de cobrança do cliente…'],
    finance_lab_payment_confirm:['Confirmando pagamento…','Registrando pagamento e atualizando o saldo…'],
    finance_lab_proof_reject:['Rejeitando comprovante…','Atualizando a conferência da cobrança…'],
    finance_lab_one_off_create:['Salvando lançamento…','Registrando o serviço ou bônus no financeiro…'],
    finance_lab_one_off_update:['Atualizando lançamento…','Salvando as alterações financeiras…'],
    finance_lab_one_off_receive:['Confirmando recebimento…','Registrando o recebimento no financeiro…'],
    finance_lab_manual_payment_create:['Registrando pagamento…','Atualizando cobrança, saldo e histórico…'],
    finance_lab_movement_update:['Atualizando movimento…','Recalculando período e competência…'],
    finance_lab_document_statement_create:['Gerando documento…','Montando a cobrança em PDF…'],
    finance_lab_document_receipt_create:['Gerando recibo…','Montando o recibo e validando os dados…'],
    finance_lab_document_share_create:['Gerando link do documento…','Criando acesso seguro para o cliente…']
  };

  document.addEventListener('submit',event=>{
    const form=event.target;
    if(!(form instanceof HTMLFormElement))return;
    if(event.defaultPrevented)return;
    if(String(form.method||'get').toLowerCase()!=='post')return;

    const actionField=form.querySelector('input[name="action"]');
    const submitter=event.submitter instanceof HTMLElement?event.submitter:null;
    const action=String((actionField&&actionField.value)||(submitter&&submitter.getAttribute('value'))||'').trim();
    if(!action)return;

    if(form.dataset.financeProgressActive==='1'){
      event.preventDefault();
      return;
    }

    event.preventDefault();
    form.dataset.financeProgressActive='1';

    if(submitter&&submitter.getAttribute('name')){
      const hidden=document.createElement('input');
      hidden.type='hidden';
      hidden.name=submitter.getAttribute('name')||'';
      hidden.value=submitter.getAttribute('value')||'';
      hidden.dataset.financeProgressSubmitter='1';
      form.appendChild(hidden);
    }

    const copy=actionCopy[action]||['Processando ação…','Enviando solicitação ao servidor…'];
    start(copy[0],copy[1]);

    requestAnimationFrame(()=>{
      requestAnimationFrame(()=>{
        HTMLFormElement.prototype.submit.call(form);
      });
    });
  });

  window.addEventListener('pageshow',event=>{
    if(event.persisted)reset();
  });
})();
