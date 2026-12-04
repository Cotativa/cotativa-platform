/* Cotativa Prospector: only UI assistance; never sends credentials to third parties. */
(() => {
  'use strict';
  const presets = {
    titan: {smtp_host:'smtp.titan.email',smtp_port:'465',smtp_encryption:'ssl',imap_host:'imap.titan.email',imap_port:'993',imap_encryption:'ssl'},
    gmail: {smtp_host:'smtp.gmail.com',smtp_port:'587',smtp_encryption:'tls',imap_host:'imap.gmail.com',imap_port:'993',imap_encryption:'ssl'},
    microsoft365: {smtp_host:'smtp.office365.com',smtp_port:'587',smtp_encryption:'tls',imap_host:'outlook.office365.com',imap_port:'993',imap_encryption:'ssl'},
  };
  const names = {
    smtp_host:'sender_smtp_host',smtp_port:'sender_smtp_port',
    smtp_encryption:'sender_smtp_encryption',imap_host:'sender_imap_host',
    imap_port:'sender_imap_port',imap_encryption:'sender_imap_encryption',
  };
  document.addEventListener('change', event => {
    const target = event.target;
    if (!(target instanceof HTMLSelectElement) || !target.matches('[data-prospector-provider]')) return;
    const form = target.closest('form');
    const profile = presets[target.value];
    if (!form || !profile) return;
    Object.entries(profile).forEach(([key, value]) => {
      const element = form.elements.namedItem(names[key]);
      if (element instanceof HTMLInputElement || element instanceof HTMLSelectElement) element.value = value;
    });
  });
  document.addEventListener('input', event => {
    const target = event.target;
    if (!(target instanceof HTMLInputElement) || target.name !== 'sender_email') return;
    const form = target.closest('form');
    if (!form || target.readOnly) return;
    ['sender_smtp_username', 'sender_imap_username'].forEach(name => {
      const field = form.elements.namedItem(name);
      if (!(field instanceof HTMLInputElement)) return;
      if (!field.dataset.mailboxManuallyEdited) field.value = target.value.trim().toLowerCase();
    });
  });
  document.addEventListener('input', event => {
    const el = event.target;
    if (el instanceof HTMLInputElement && (el.name==='sender_smtp_username' || el.name==='sender_imap_username') && event.isTrusted){
      el.dataset.mailboxManuallyEdited = '1';
    }
  });

  const endpoint = '/admin/api/prospector-mail-accounts.php';
  const protocols = ['smtp', 'imap'];
  const feedback = (node, state, message) => {
    if (!node) return;
    node.dataset.state = state;
    node.textContent = message;
    node.setAttribute('role', 'status');
    node.setAttribute('aria-live', 'polite');
  };
  const formField = (form, name) => form.elements.namedItem(name);

  const send = async (data) => {
    let response;
    try {
      response = await fetch(endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        body: data
      });
    } catch (error) {
      throw new Error('Não foi possível acessar o servidor. Confira a conexão e tente novamente.');
    }
    let payload;
    try {
      payload = await response.json();
    } catch (error) {
      throw new Error(response.status === 401 || response.status === 419
        ? 'Sessão expirada. Entre novamente no painel.'
        : 'O servidor retornou uma resposta inesperada. Verifique os logs.');
    }
    if (!response.ok || !payload.ok) {
      throw new Error(String(payload.message || 'Não foi possível concluir a solicitação.'));
    }
    return payload;
  };

  const setBusy = (button, busy) => {
    if (!button) return;
    if (busy) {
      button.dataset.mailOriginalText = button.textContent.trim();
      button.disabled = true;
      button.classList.add('is-mail-testing');
      button.setAttribute('aria-busy', 'true');
      button.textContent = 'Verificando…';
    } else {
      button.disabled = false;
      button.classList.remove('is-mail-testing');
      button.removeAttribute('aria-busy');
      if (button.dataset.mailOriginalText) button.textContent = button.dataset.mailOriginalText;
      delete button.dataset.mailOriginalText;
    }
  };

  const showSavedState = payload => {
    const id = Number(payload?.sender_id || 0);
    if (id < 1 || typeof payload.ready !== 'boolean') return;
    const forms = [...document.querySelectorAll('form[data-mail-form]')];
    forms.forEach(form => {
      if (Number(formField(form, 'sender_id')?.value || 0) !== id) return;
      form.dataset.mailActive = payload.active ? '1' : '0';
      form.dataset.mailReady = payload.ready ? '1' : '0';
      const button = form.querySelector('[data-mail-inline-toggle]');
      if (button) {
        button.hidden = false;
        button.dataset.mailActive = payload.active ? '1' : '0';
        button.textContent = payload.active ? 'Pausar conta' : 'Ativar conta';
      }
      const status = form.querySelector('[data-mail-toggle-feedback]');
      let message = payload.active
        ? (payload.global_paused
          ? 'Conta ativa. Os envios continuam suspensos pelo Guardião.'
          : 'Conta ativa. Os envios seguem sujeitos às cotas e à qualificação.')
        : (payload.ready
          ? 'SMTP e IMAP validados. Clique em Ativar conta.'
          : String(payload.reason || 'Teste SMTP e IMAP para habilitar a ativação.'));
      feedback(status, payload.active ? (payload.global_paused ? 'warning' : 'success')
        : (payload.ready ? 'success' : 'warning'), message);
    });
    document.querySelectorAll('form[data-mail-row-toggle]').forEach(form => {
      if (Number(formField(form, 'sender_id')?.value || 0) !== id) return;
      const next = formField(form, 'sender_active');
      if (next) next.value = payload.active ? '0' : '1';
      const toggle = form.querySelector('[data-mail-toggle-button]');
      if (toggle) toggle.textContent = payload.active ? 'Pausar' : 'Ativar';
      const row = form.closest('tr');
      const pill = row?.querySelector('[data-mail-row-state]');
      if (pill) {
        pill.textContent = payload.active
          ? (payload.global_paused ? 'Ativo · Guardião pausado' : 'Ativo')
          : 'Pausado';
        pill.classList.toggle('on', !!payload.active && !payload.global_paused);
        pill.classList.toggle('warn', !payload.active || !!payload.global_paused);
      }
      const tests = row?.querySelector('[data-mail-row-tests]');
      if (tests) tests.textContent = 'SMTP: ' + (payload.smtp_tested ? 'testado' : 'pendente')
        + ' · IMAP: ' + (payload.imap_tested ? 'testado' : 'pendente');
    });
    if (Number.isFinite(Number(payload.active_senders))) {
      document.querySelectorAll('[data-mail-active-count], [data-mail-active-kpi]').forEach(el => {
        el.textContent = String(payload.active_senders);
      });
    }
  };

  const toggleSender = async (id, activate, csrf, button, status, ownerForm = null) => {
    if (id < 1) {
      feedback(status, 'error', 'Cadastre e salve a conta antes de ativá-la.');
      return;
    }
    if (ownerForm && ownerForm.dataset.mailClean !== '1') {
      feedback(status, 'error', 'Existem alterações não salvas. Salve as configurações antes de ativar.');
      return;
    }
    const data = new FormData();
    data.set('mode', 'toggle');
    data.set('csrf', csrf);
    data.set('sender_id', String(id));
    data.set('active', activate ? '1' : '0');
    setBusy(button, true);
    feedback(status, 'pending', activate ? 'Validando testes e ativando a conta…' : 'Pausando a conta…');
    let response = null;
    try {
      response = await send(data);
      feedback(status, response.global_paused && response.active ? 'warning' : 'success',
        response.message);
    } catch (error) {
      feedback(status, 'error', error.message);
    } finally {
      setBusy(button, false);
    }
    if (response) showSavedState(response);
  };

  const markDirty = (form) => {
    form.dataset.mailClean = '0';
    protocols.forEach(protocol => {
      form.dataset['mailDraft' + protocol] = '0';
      const state = form.querySelector('[data-mail-feedback="' + protocol + '"]');
      if (state && state.dataset.state === 'success') {
        feedback(state, 'idle', 'Configuração alterada. Teste novamente.');
      }
    });
    const saveState = form.querySelector('[data-mail-save-feedback]');
    if (saveState?.dataset.state === 'success') {
      feedback(saveState, 'idle', 'Alterações não salvas. Salve antes de ativar.');
    }
  };

  const runSavedTest = async (id, protocol, csrf, button, status) => {
    const data = new FormData();
    data.set('csrf', csrf);
    data.set('mode', 'test_saved');
    data.set('protocol', protocol);
    data.set('sender_id', String(id));
    setBusy(button, true);
    feedback(status, 'pending', 'Conectando e validando autenticação ' + protocol.toUpperCase() + '…');
    try {
      const payload = await send(data);
      feedback(status, 'success', payload.message);
      showSavedState(payload);
      return payload;
    } catch (error) {
      feedback(status, 'error', error.message);
      // A failed saved login revokes that protocol and pauses the sender.
      // Re-read the persisted flags without hiding the actual error.
      try {
        const stateData = new FormData();
        stateData.set('csrf', csrf);
        stateData.set('mode', 'status');
        stateData.set('sender_id', String(id));
        showSavedState(await send(stateData));
      } catch (ignored) { /* Keep the original test error visible. */ }
      return null;
    } finally {
      setBusy(button, false);
    }
  };

  const runFormTest = async (button, protocol) => {
    const form = button.closest('form[data-mail-form]');
    if (!form) return;
    const status = form.querySelector('[data-mail-feedback="' + protocol + '"]');
    const id = Number(formField(form, 'sender_id')?.value || 0);
    const isClean = form.dataset.mailClean === '1';
    if (id > 0 && isClean) {
      const payload = await runSavedTest(
        id, protocol, String(formField(form, 'csrf')?.value || ''),
        button, status
      );
      if (payload) form.dataset['mailDraft' + protocol] = '1';
      return;
    }

    const required = protocol === 'smtp'
      ? ['sender_email', 'sender_smtp_host', 'sender_smtp_port', 'sender_smtp_username']
      : ['sender_email', 'sender_imap_host', 'sender_imap_port', 'sender_imap_username'];
    const missing = required.find(name => !String(formField(form, name)?.value || '').trim());
    if (missing) {
      const field = formField(form, missing);
      feedback(status, 'error', 'Preencha os campos de ' + protocol.toUpperCase() + ' antes de testar.');
      field?.focus();
      return;
    }

    const data = new FormData(form);
    data.set('mode', 'test_draft');
    data.set('protocol', protocol);
    setBusy(button, true);
    feedback(status, 'pending', 'Verificando o servidor e a autenticação…');
    try {
      const payload = await send(data);
      form.dataset['mailDraft' + protocol] = '1';
      feedback(status, 'success', payload.message);
    } catch (error) {
      form.dataset['mailDraft' + protocol] = '0';
      feedback(status, 'error', error.message);
    } finally {
      setBusy(button, false);
    }
  };

  const saveForm = async (form) => {
    const button = form.querySelector('[data-mail-save-button]');
    const status = form.querySelector('[data-mail-save-feedback]');
    if (!form.reportValidity()) return;
    if (form.dataset.mailSaving === '1') return;
    form.dataset.mailSaving = '1';
    const draftTested = protocols.filter(p => form.dataset['mailDraft' + p] === '1');
    const idBefore = Number(formField(form, 'sender_id')?.value || 0);
    const data = new FormData(form);
    data.set('mode', 'save');
    setBusy(button, true);
    feedback(status, 'pending', 'Salvando a conta com segurança…');
    try {
      const payload = await send(data);
      const newId = Number(payload.sender_id || 0);
      if (newId < 1) throw new Error('O servidor não confirmou o cadastro da conta.');
      formField(form, 'sender_id').value = String(newId);
      const email = formField(form, 'sender_email');
      if (email) email.readOnly = true;
      const smtpPassword = formField(form, 'sender_password');
      if (smtpPassword) {
        smtpPassword.required = false;
        smtpPassword.value = '';
        smtpPassword.placeholder = 'Vazio = manter senha salva';
      }
      const imapPassword = formField(form, 'sender_imap_password');
      if (imapPassword) imapPassword.value = '';
      const label = form.querySelector('[data-mail-save-button]');
      if (label) label.dataset.mailOriginalText = 'Salvar configuração da conta';
      form.dataset.mailClean = '1';
      protocols.forEach(p => { form.dataset['mailDraft' + p] = '0'; });
      feedback(status, 'success', payload.message);
      showSavedState(payload);
      // If the user already tested draft credentials, verify the newly saved
      // transport again on the server; only the saved checks can unlock activation.
      if (draftTested.length > 0) {
        for (const protocol of draftTested) {
          const testButton = form.querySelector('[data-mail-preview-test="' + protocol + '"]');
          const testStatus = form.querySelector('[data-mail-feedback="' + protocol + '"]');
          await runSavedTest(newId, protocol, String(formField(form, 'csrf')?.value || ''),
            testButton, testStatus);
        }
        feedback(status, 'success', 'Conta salva. Confira as autenticações acima e clique em Ativar conta nesta tela quando ambos os testes estiverem aprovados.');
      }
      // Keep the user's scroll position and the input data on screen.
      if (idBefore === 0) {
        form.dataset.mailJustCreated = '1';
      }
    } catch (error) {
      feedback(status, 'error', error.message);
    } finally {
      form.dataset.mailSaving = '0';
      setBusy(button, false);
    }
  };

  document.addEventListener('click', event => {
    const button = event.target.closest?.('[data-mail-preview-test]');
    if (!button) return;
    event.preventDefault();
    if (button.disabled) return;
    runFormTest(button, button.dataset.mailPreviewTest);
  });

  document.addEventListener('click', event => {
    const button = event.target.closest?.('[data-mail-inline-toggle]');
    if (!button || button.disabled) return;
    event.preventDefault();
    const form = button.closest('form[data-mail-form]');
    if (!form) return;
    const id = Number(formField(form, 'sender_id')?.value || 0);
    const csrf = String(formField(form, 'csrf')?.value || '');
    const activate = button.dataset.mailActive !== '1';
    toggleSender(id, activate, csrf, button, form.querySelector('[data-mail-toggle-feedback]'), form);
  });

  document.addEventListener('submit', event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (form.matches('[data-mail-form]')) {
      event.preventDefault();
      saveForm(form);
    } else if (form.matches('[data-mail-row-test]')) {
      event.preventDefault();
      const button = form.querySelector('button[type="submit"]');
      const status = form.querySelector('[data-mail-row-feedback]');
      const id = Number(formField(form, 'sender_id')?.value || 0);
      const protocol = String(formField(form, 'protocol')?.value || '');
      if (id < 1 || !protocols.includes(protocol)) {
        feedback(status, 'error', 'Conta ou protocolo inválido.');
        return;
      }
      runSavedTest(id, protocol, String(formField(form, 'csrf')?.value || ''),
        button, status);
    } else if (form.matches('[data-mail-row-toggle]')) {
      event.preventDefault();
      const button = form.querySelector('[data-mail-toggle-button]');
      const id = Number(formField(form, 'sender_id')?.value || 0);
      const activate = String(formField(form, 'sender_active')?.value || '') === '1';
      const status = form.querySelector('[data-mail-row-activation-feedback]');
      if (button?.disabled) return;
      toggleSender(id, activate, String(formField(form, 'csrf')?.value || ''),
        button, status);
    }
  });

  const renderDelivery = (root, data) => {
    if (!root || !Array.isArray(data.checks)) return;
    const chip = root.querySelector('[data-delivery-chip]');
    if (chip) {
      chip.textContent = data.waiting ? 'AGUARDANDO PROPOSTAS'
        : (data.ready ? 'CONDIÇÕES PRONTAS' : 'VERIFICAR BLOQUEIOS');
      chip.classList.toggle('on', !!data.ready);
      chip.classList.toggle('warn', !data.ready);
    }
    feedback(root.querySelector('[data-delivery-summary]'),
      data.ready ? 'success' : 'warning',
      String(data.summary || 'Diagnóstico atualizado.'));
    const history = root.querySelector('[data-delivery-last-sent]');
    if (history) history.textContent = String(data.last_sent_label || '');
    const grid = root.querySelector('[data-delivery-checks]');
    if (!grid) return;
    const cards = data.checks.map(check => {
      const article = document.createElement('article');
      const ready = check.status === 'ok';
      const waiting = check.status === 'waiting';
      article.className = 'prospector-delivery-item ' +
        (waiting ? 'is-waiting' : (ready ? 'is-ready' : 'is-blocked'));
      const head = document.createElement('div');
      head.className = 'prospector-delivery-item-head';
      const title = document.createElement('strong');
      title.textContent = String(check.title || 'Verificação');
      const state = document.createElement('span');
      state.textContent = waiting ? '◷ AGUARDANDO' : (ready ? '✓ OK' : '! BLOQUEADO');
      head.append(title, state);
      const detail = document.createElement('p');
      detail.textContent = String(check.detail || '');
      article.append(head, detail);
      return article;
    });
    grid.replaceChildren(...cards);
    const releaseForm = root.querySelector('[data-delivery-release-form]');
    if (releaseForm && typeof data.guardian?.safety_paused === 'boolean') {
      releaseForm.hidden = !data.guardian.safety_paused;
    }
    const enableForm = root.querySelector('[data-delivery-pipeline-enable-form]');
    const pauseForm = root.querySelector('[data-delivery-pipeline-pause-form]');
    if (typeof data.pipeline_released === 'boolean') {
      if (enableForm) enableForm.hidden = data.pipeline_released;
      if (pauseForm) pauseForm.hidden = !data.pipeline_released;
    }
    const noConfirmed = root.querySelector('[data-delivery-zero-warning]');
    if (noConfirmed && data.queue && Number.isFinite(Number(data.queue.confirmed))) {
      noConfirmed.hidden = Number(data.queue.confirmed) !== 0;
    }
  };

  const refreshDelivery = async (button) => {
    const root = button.closest('[data-prospector-delivery]');
    if (!root || button.disabled) return;
    const data = new FormData();
    data.set('mode', 'diagnose');
    data.set('csrf', String(root.querySelector('[data-delivery-csrf]')?.value || ''));
    const status = root.querySelector('[data-delivery-summary]');
    setBusy(button, true);
    feedback(status, 'pending', 'Consultando Worker, Guardião e fila real de prospecção…');
    try {
      renderDelivery(root, await send(data));
    } catch (error) {
      feedback(status, 'error', error.message);
    } finally {
      setBusy(button, false);
    }
  };

  document.addEventListener('click', event => {
    const button = event.target.closest?.('[data-delivery-refresh]');
    if (!button || button.disabled) return;
    event.preventDefault();
    refreshDelivery(button);
  });

  document.addEventListener('submit', async event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('[data-delivery-release-form]')) return;
    event.preventDefault();
    if (!form.reportValidity()) return;
    const root = form.closest('[data-prospector-delivery]');
    const button = form.querySelector('[data-delivery-release-button]');
    const state = form.querySelector('[data-delivery-release-feedback]');
    if (!root || !button || button.disabled) return;
    const data = new FormData(form);
    data.set('mode', 'guardian_release');
    setBusy(button, true);
    feedback(state, 'pending', 'Registrando confirmação e verificando Guardião…');
    try {
      const result = await send(data);
      renderDelivery(root, result);
      feedback(root.querySelector('[data-delivery-summary]'), result.ready ? 'success' : 'warning',
        String(result.message || '') + ' ' + String(result.summary || ''));
      feedback(state, 'success', String(result.message || 'Condição reavaliada.'));
    } catch (error) {
      feedback(state, 'error', error.message);
    } finally {
      setBusy(button, false);
    }
  });

  // Independent authorization for vNext proposal delivery. Never bypasses Guardião.
  document.addEventListener('submit', async event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) ||
        !form.matches('[data-delivery-pipeline-enable-form], [data-delivery-pipeline-pause-form]')) return;
    event.preventDefault();
    if (!form.reportValidity()) return;
    const root = form.closest('[data-prospector-delivery]');
    const enable = form.matches('[data-delivery-pipeline-enable-form]');
    const button = form.querySelector('button[type="submit"]');
    const state = form.querySelector(enable ? '[data-delivery-pipeline-feedback]'
      : '[data-delivery-pipeline-pause-feedback]');
    if (!root || !button || button.disabled) return;
    const data = new FormData(form);
    data.set('mode', enable ? 'pipeline_enable' : 'pipeline_pause');
    setBusy(button, true);
    feedback(state, 'pending', enable
      ? 'Conferindo Guardião e enfileirando propostas elegíveis…'
      : 'Pausando a nova campanha sem apagar rascunhos…');
    try {
      const result = await send(data);
      renderDelivery(root, result);
      feedback(state, 'success', String(result.message || 'Atualização concluída.'));
      if (enable) form.reset();
    } catch (error) {
      feedback(state, 'error', error.message);
    } finally {
      setBusy(button, false);
    }
  });

  // Cotativa Email Validator: stateless local diagnosis, no SMTP/credits.
  document.addEventListener('submit', async event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('[data-free-validator-test]')) return;
    event.preventDefault();
    const button = form.querySelector('button[type="submit"]');
    const root = form.closest('[data-email-validator]');
    const result = root?.querySelector('[data-free-validator-result]');
    if (!root || !button || button.disabled || !form.reportValidity()) return;
    const data = new FormData(form);
    data.set('mode', 'mail_intel_test');
    setBusy(button, true);
    if (result) result.hidden = false;
    feedback(result, 'pending', 'Verificando formato, domínio e riscos conhecidos, sem enviar mensagens…');
    try {
      const payload = await send(data);
      const r = payload.result || {};
      const names = {
        invalid_format:'Formato de endereço inválido',
        reserved_domain:'Domínio reservado para testes',
        temporary_domain:'Domínio de e-mail temporário',
        null_mx:'O domínio informa que não recebe e-mails',
        mx_unavailable:'MX ausente ou consulta DNS inconclusiva',
        role_account:'Conta genérica de empresa · revisão recomendada',
        local_checks_passed:'Passou pela triagem local básica'
      };
      const status = String(r.status || 'review');
      const label = status === 'blocked' ? 'Bloqueio técnico'
        : status === 'review' ? 'Revisão recomendada' : 'Filtro local aprovado';
      const reason = names[r.reason] || String(r.reason || 'Resultado inconclusivo');
      const score = Number(r.risk);
      const extra = Number.isFinite(score) ? ' · Risco ' + score + '/100' : '';
      feedback(result, status === 'blocked' ? 'error' : status === 'review' ? 'warning' : 'success',
        label + ' — ' + reason + extra
          + '. Não confirma existência da caixa, não libera disparos e não foi armazenado.');
      const caps = payload.capabilities || {};
      const cover = root.querySelector('[data-free-validator-domains]');
      if (cover) cover.textContent = Number(caps.mailchecker_domains || 0).toLocaleString('pt-BR');
      const availability = root.querySelector('[data-free-validator-mailchecker]');
      if (availability) availability.textContent = caps.mailchecker
        ? 'Domínios monitorados · instalado' : 'Base indisponível · verificar deploy';
    } catch (error) {
      feedback(result, 'error', error.message);
    } finally {
      setBusy(button, false);
    }
  });

  const renderMailIntel = (root, stats) => {
    if (!root || !stats) return;
    const locale = n => new Intl.NumberFormat('pt-BR').format(Number(n) || 0);
    for (const key of ['processed','screened','review','blocked','pending']) {
      const field = root.querySelector('[data-mail-intel-stat="' + key + '"]');
      if (field) field.textContent = locale(stats[key]);
    }
    for (const reason of ['temporary_domain','role_account','mx_unavailable']) {
      const target = root.querySelector('[data-free-reason="' + reason + '"]');
      if (target) target.textContent = locale(stats.reasons?.[reason] || 0);
    }
    const state = String(stats.run_state || 'idle');
    const cap = stats.capabilities || {};
    const cover = document.querySelector('[data-free-validator-domains]');
    if (cover) cover.textContent = Number(cap.mailchecker_domains || 0).toLocaleString('pt-BR');
    const install = document.querySelector('[data-free-validator-mailchecker]');
    if (install) install.textContent = cap.mailchecker
      ? 'Domínios monitorados · instalado' : 'Base indisponível · verificar deploy';
    const php = document.querySelector('[data-free-validator-php]');
    if (php) php.textContent = cap.php_email_validator ? 'Detectado' : 'Opcional';
    const stalled = !!stats.run_stalled;
    const run = root.querySelector('[data-mail-intel-run-state]');
    if (run) run.dataset.mailIntelRunState = state;
    const chip = root.querySelector('[data-mail-intel-enabled-label]');
    if (chip) {
      const labels = {idle:'AGUARDANDO INÍCIO',running:'PROCESSANDO FILA',
        paused:'PAUSADO',completed:'CONCLUÍDO',error:'VERIFICAR ERRO'};
      chip.textContent = labels[state] || labels.idle;
      chip.classList.toggle('on', state === 'running');
      chip.classList.toggle('warn', state !== 'running');
    }
    const done = Number(stats.scope_processed || 0);
    const total = Number(stats.scope_total || 0);
    const pending = Number(stats.pending || 0);
    const pct = Math.min(100, Math.max(0, Number(stats.progress_pct || 0)));
    const progress = root.querySelector('[data-mail-intel-progress]');
    if (progress) {
      progress.value = pct;
      progress.textContent = pct.toFixed(1) + '%';
      progress.setAttribute('aria-label', 'Progresso da análise: ' + pct.toFixed(1) + '%');
    }
    const caption = root.querySelector('[data-mail-intel-progress-label]');
    if (caption) caption.textContent = locale(done) + ' de ' + locale(total)
      + ' endereços únicos · ' + pct.toLocaleString('pt-BR', {maximumFractionDigits:1}) + '%';
    const title = root.querySelector('[data-mail-intel-run-title]');
    if (title) {
      title.textContent = state === 'running' && stalled ? 'Análise sem avanço — recuperar Worker'
        : state === 'running' ? 'Análise automática em andamento'
        : state === 'completed' || pending === 0 ? 'Análise da fila concluída'
        : state === 'paused' ? 'Análise pausada — retome quando desejar'
        : state === 'error' ? 'Análise interrompida — confira os detalhes'
        : 'Um clique para analisar toda a fila';
    }
    root.querySelectorAll('[data-mail-intel-command]').forEach(form => {
      const command = form.dataset.mailIntelCommand;
      if (command === 'start') form.hidden = state === 'running' || state === 'paused' || pending === 0;
      if (command === 'pause') form.hidden = state !== 'running';
      if (command === 'resume') form.hidden = !(['paused','error'].includes(state) || stalled);
    });
    const advanced = root.querySelector('.prospector-mail-intel-advanced summary');
    if (advanced) advanced.textContent =
      'Configuração avançada · ' + locale(stats.batch_size || 25) + ' endereços por ciclo';
    const workerHealth = root.querySelector('[data-mail-intel-worker-health]');
    if (workerHealth) {
      const last = String(stats.run_last_batch_at || 'ainda não registrado');
      const worker = String(stats.worker_last_status || 'desconhecido');
      const wakeError = String(stats.worker_wake_error || '');
      const error = String(stats.run_last_error || '');
      workerHealth.dataset.state = error && state === 'error' ? 'error' : stalled ? 'warning' : 'ok';
      workerHealth.textContent = (stalled
        ? 'Sem avanço recente. O Worker não está executando novos lotes. '
        : 'Último lote: ' + last + ' · Worker central: ' + worker + '. ')
        + (wakeError ? ' ' + wakeError : '')
        + (error ? ' Erro: ' + error : '')
        + (stalled ? ' Clique em Retomar / corrigir execução ou mantenha a página aberta para a recuperação automática.' : '');
    }
  };

  const runMailIntel = async (form) => {
    const root = form.closest('[data-mail-intelligence]');
    const button = form.querySelector('button[type="submit"]');
    const result = root?.querySelector('[data-mail-intel-feedback]');
    if (!root || !button || button.disabled) return;
    if (!form.reportValidity()) return;
    const command = form.dataset.mailIntelCommand || '';
    const mode = command
      ? 'mail_intel_' + command
      : form.matches('[data-mail-intel-settings]') ? 'mail_intel_settings' : 'mail_intel_scan';
    const data = new FormData(form);
    data.set('mode', mode);
    setBusy(button, true);
    feedback(result, 'pending',
      mode === 'mail_intel_start' ? 'Iniciando análise completa no Worker…'
      : mode === 'mail_intel_pause' ? 'Pausando próximos lotes…'
      : mode === 'mail_intel_status' ? 'Atualizando progresso da fila…'
      : 'Conferindo a fila local, sem enviar mensagens…');
    try {
      const payload = await send(data);
      renderMailIntel(root, payload.stats);
      const batch = payload.batch || {};
      const detail = payload.mode === 'mail_intel_scan'
        ? ' Aprovados no filtro: ' + Number(batch.screened || 0)
          + ', revisão: ' + Number(batch.review || 0)
          + ', bloqueio: ' + Number(batch.blocked || 0) + '.'
        : '';
      const error = String(payload.stats?.run_last_error || '');
      const wakeError = String(payload.stats?.worker_wake_error || '');
      const danger = payload.stats?.run_state === 'error' || payload.stats?.run_stalled;
      feedback(result, danger ? 'error' : wakeError ? 'warning' : 'success',
        String(payload.message || 'Progresso atualizado.') + detail
          + (error ? ' ' + error : '') + (wakeError ? ' ' + wakeError : ''));
    } catch (error) {
      feedback(result, 'error', error.message);
    } finally {
      setBusy(button, false);
    }
  };

  document.addEventListener('submit', event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)
      || !form.matches('[data-mail-intel-command],[data-mail-intel-scan],[data-mail-intel-settings]')) return;
    event.preventDefault();
    runMailIntel(form);
  });

  // This is presentation polling, not the processing engine. The central cron
  // progresses even if the admin closes this tab or loses connectivity.
  document.addEventListener('DOMContentLoaded', () => {
    const root = document.querySelector('[data-mail-intelligence]');
    if (!root) return;
    setInterval(async () => {
      if (document.visibilityState === 'hidden') return;
      if (root.querySelector('[data-mail-intel-run-state]')?.dataset.mailIntelRunState !== 'running') return;
      const form = root.querySelector('[data-mail-intel-command="status"]');
      const csrf = form?.querySelector('[name="csrf"]')?.value;
      if (!csrf || root.dataset.mailIntelPolling === '1') return;
      root.dataset.mailIntelPolling = '1';
      const data = new FormData();
      data.set('csrf', csrf);
      // The endpoint runs at most one bounded safe batch every 12 seconds.
      // This recovers visible sessions when the hosting blocks loopback cron.
      data.set('mode', 'mail_intel_tick');
      try {
        const payload = await send(data);
        renderMailIntel(root, payload.stats);
      } catch (ignored) {
        // Manual "Atualizar progresso" reports detailed errors.
      } finally {
        root.dataset.mailIntelPolling = '0';
      }
    }, 15000);
  });

  const titanEndpoint = '/admin/api/prospector-titan-bounce-import.php';
  const titanSend = async data => {
    const response = await fetch(titanEndpoint, {
      method:'POST',credentials:'same-origin',body:data,headers:{Accept:'application/json'}
    });
    let result;
    try { result = await response.json(); }
    catch (_) { throw new Error('Resposta inválida do servidor. Confira a sessão e os logs.'); }
    if (!response.ok || !result.ok) {
      throw new Error(String(result.message || 'Não foi possível importar o relatório.'));
    }
    return result;
  };

  const titanUpdateSelection = root => {
    const all = [...root.querySelectorAll('[data-titan-selection-item]')];
    const chosen = all.filter(input => input.checked).length;
    const label = root.querySelector('[data-titan-selection-count]');
    if (label) label.textContent = chosen.toLocaleString('pt-BR')
      + ' de ' + all.length.toLocaleString('pt-BR') + ' selecionado(s)';
    const block = root.querySelector('[data-titan-block-selected]');
    if (block) {
      block.disabled = chosen === 0;
      block.textContent = chosen > 0
        ? 'Bloquear ' + chosen.toLocaleString('pt-BR') + ' selecionado(s)'
        : 'Selecione ao menos um destinatário';
    }
    return chosen;
  };

  const titanRenderRecipients = (root, recipients) => {
    const list = root.querySelector('[data-titan-selection-list]');
    if (!list) return;
    list.replaceChildren();
    const fragment = document.createDocumentFragment();
    const kinds = {
      nonexistent: '550 5.1.1 · caixa inexistente',
      inactive: '550 5.2.1 · conta inativa',
      full_inactive: '552 5.2.2 · caixa cheia/inativa'
    };
    for (const item of recipients) {
      if (!item || typeof item.email !== 'string'
          || !/^[a-f0-9]{64}$/.test(String(item.email_key || ''))) continue;
      const line = document.createElement('label');
      line.className = 'prospector-titan-selection-row';
      const input = document.createElement('input');
      input.type = 'checkbox';
      input.checked = true;
      input.value = item.email_key;
      input.dataset.titanSelectionItem = '';
      const address = document.createElement('span');
      address.textContent = item.email;
      const type = document.createElement('small');
      type.textContent = kinds[item.kind] || 'Rejeição documentada';
      line.append(input,address,type);
      fragment.append(line);
    }
    list.append(fragment);
    titanUpdateSelection(root);
  };

  document.addEventListener('click', event => {
    const button = event.target.closest?.('[data-titan-select-all],[data-titan-clear-all]');
    if (!button) return;
    const root = button.closest('[data-titan-bounce-import]');
    if (!root) return;
    const selected = button.hasAttribute('data-titan-select-all');
    for (const checkbox of root.querySelectorAll('[data-titan-selection-item]')) {
      checkbox.checked = selected;
    }
    titanUpdateSelection(root);
  });

  document.addEventListener('change', event => {
    if (!event.target.matches?.('[data-titan-selection-item]')) return;
    const root = event.target.closest('[data-titan-bounce-import]');
    if (root) titanUpdateSelection(root);
  });

  document.addEventListener('change', event => {
    if (!event.target.matches?.('[data-titan-preview] input[name="report"]')) return;
    const root = event.target.closest('[data-titan-bounce-import]');
    if (!root) return;
    const summary = root.querySelector('[data-titan-import-summary]');
    if (summary) summary.hidden = true;
    const confirm = root.querySelector('[data-titan-apply] input[name="confirm"]');
    if (confirm) confirm.checked = false;
    const token = root.querySelector('[data-titan-apply] input[name="preview_token"]');
    if (token) token.value = '';
    const list = root.querySelector('[data-titan-selection-list]');
    if (list) list.replaceChildren();
    titanUpdateSelection(root);
  });

  document.addEventListener('submit', async event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) ||
        !form.matches('[data-titan-preview],[data-titan-apply]')) return;
    event.preventDefault();
    const root = form.closest('[data-titan-bounce-import]');
    const button = form.querySelector('button[type="submit"]');
    const status = root?.querySelector('[data-titan-import-feedback]');
    if (!root || !button || button.disabled || !form.reportValidity()) return;

    const isPreview = form.matches('[data-titan-preview]');
    const data = new FormData(form);
    data.set('mode', isPreview ? 'preview' : 'apply');
    if (!isPreview) {
      const selected = root.querySelectorAll('[data-titan-selection-item]:checked');
      if (!selected.length) {
        feedback(status,'error','Selecione os destinatários antes de bloquear.');
        return;
      }
      selected.forEach(input => data.append('selected_keys[]',input.value));
    }
    setBusy(button,true);
    feedback(status,'pending',isPreview
      ? 'Lendo o CSV e conferindo códigos SMTP. Nenhum bloqueio será aplicado nesta etapa…'
      : 'Aplicando supressões e quarentenas no Guardião, sem disparar mensagens…');

    try {
      const result = await titanSend(data);
      const stats = result.summary || {};
      const container = root.querySelector('[data-titan-import-summary]');
      if (isPreview) {
        for (const key of ['unique','already_suppressed','in_queue']) {
          const target = root.querySelector('[data-titan-stat="' + key + '"]');
          if (target) target.textContent = Number(stats[key] || 0).toLocaleString('pt-BR');
        }
        for (const key of ['nonexistent','inactive','full_inactive']) {
          const target = root.querySelector('[data-titan-stat="' + key + '"]');
          if (target) target.textContent = Number(stats.counts?.[key] || 0).toLocaleString('pt-BR');
        }
        const meta = root.querySelector('[data-titan-import-meta]');
        if (meta) meta.textContent =
          Number(stats.sender_count || 0) + ' remetentes identificados · '
          + Number(stats.ignored || 0) + ' linhas ignoradas · arquivo SHA-256 '
          + String(stats.file_sha256 || '').slice(0,16) + '…';
        const token = root.querySelector('[data-titan-apply] input[name="preview_token"]');
        if (token) token.value = result.preview_token || '';
        titanRenderRecipients(root,Array.isArray(result.recipients) ? result.recipients : []);
        if (container) container.hidden = false;
      } else {
        if (container) container.hidden = true;
        const file = root.querySelector('[data-titan-preview] input[name="report"]');
        if (file) file.value = '';
      }
      feedback(status,'success',String(result.message || 'Etapa concluída.'));
    } catch (error) {
      feedback(status,'error',error.message);
    } finally {
      setBusy(button,false);
    }
  });

  document.addEventListener('input', event => {
    const form = event.target.closest?.('form[data-mail-form]');
    if (!form || event.target.name === 'csrf' || event.target.name === 'sender_id') return;
    markDirty(form);
  });
  document.addEventListener('change', event => {
    const form = event.target.closest?.('form[data-mail-form]');
    if (!form || event.target.name === 'csrf' || event.target.name === 'sender_id') return;
    markDirty(form);
  });

})();
