document.addEventListener('DOMContentLoaded', () => {
  const q = document.getElementById('pav-search');
  q?.addEventListener('input', () => {
    const term = q.value.trim().toLocaleLowerCase('pt-BR');
    let heading = null;
    let visibleWorkers = 0;
    const closeGroup = () => { if (heading) heading.hidden = visibleWorkers === 0; };
    document.querySelectorAll('#pav-workers tbody tr').forEach(tr => {
      if (tr.classList.contains('pav-role-group')) {
        closeGroup();
        heading = tr;
        visibleWorkers = 0;
        heading.hidden = false;
      } else if (tr.classList.contains('pav-worker-row')) {
        tr.hidden = !tr.textContent.toLocaleLowerCase('pt-BR').includes(term);
        if (!tr.hidden) visibleWorkers++;
      }
    });
    closeGroup();
  });

  // Histórico já conciliado fica recolhido. A busca por ID revela qualquer
  // ficha automaticamente, sem precisar ativar o histórico completo.
  const importSearch = document.getElementById('pav-import-search');
  const showHistory = document.getElementById('pav-show-history');
  const filterImports = () => {
    const term = (importSearch?.value || '').trim().normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('pt-BR');
    document.querySelectorAll('#pav-imports tbody tr[data-pav-import-row]').forEach(tr => {
      const content = tr.textContent.normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .toLocaleLowerCase('pt-BR');
      const status = tr.dataset.pavImportStatus || '';
      const isHistorical = status === 'approved' || status === 'discarded';
      tr.hidden = !content.includes(term) || (isHistorical && !showHistory?.checked && !term);
    });
  };
  importSearch?.addEventListener('input', filterImports);
  showHistory?.addEventListener('change', filterImports);
  filterImports();

  const defaultDaily = { ajudante: 150, encarregado: 350, pedreiro: 220, pintor: 200 };
  document.querySelectorAll('[data-pav-role]').forEach(roleInput => {
    roleInput.addEventListener('change', () => {
      const role = roleInput.value.trim().toLocaleLowerCase('pt-BR');
      const suggested = defaultDaily[role];
      const dailyField = roleInput.closest('form')?.querySelector('[name="daily_rate"]');
      if (!dailyField || suggested === undefined) return;
      const current = Number(dailyField.value.trim().replace(/\./g, '').replace(',', '.'));
      const wasDefault = dailyField.value.trim() === '' ||
        Object.values(defaultDaily).some(rate => rate === current);
      if (wasDefault) dailyField.value = suggested.toFixed(2).replace('.', ',');
    });
  });

  const form = document.getElementById('pav-upload-form');
  const fileInput = document.getElementById('pav-upload-files');
  const uploadButton = document.getElementById('pav-upload-button');
  const monitor = document.getElementById('pav-batch-monitor');
  const uploadBar = document.getElementById('pav-upload-bar');
  const uploadLabel = document.getElementById('pav-upload-label');
  const analysisBar = document.getElementById('pav-analysis-bar');
  const analysisLabel = document.getElementById('pav-analysis-label');
  const detail = document.getElementById('pav-batch-detail');
  const analyzeButton = document.getElementById('pav-analyze-all');
  const legacyProgress = document.getElementById('pav-ai-progress');
  if (!monitor) return;

  const projectId = monitor.dataset.project;
  const month = monitor.dataset.month;
  const csrf = monitor.dataset.csrf;
  const chunkSize = 1024 * 1024; // Envio seguro mesmo quando post_max_size é pequeno.
  let uploading = false;
  let analyzing = false;
  let lastStats = null;
  let progressError = '';
  const pause = ms => new Promise(resolve => setTimeout(resolve, ms));
  const token = () => Array.from(crypto.getRandomValues(new Uint8Array(16)))
    .map(n => n.toString(16).padStart(2, '0')).join('');

  async function post(action, extras = {}, file = null) {
    const data = new FormData();
    data.append('action', action);
    data.append('csrf', csrf);
    data.append('project_id', projectId);
    data.append('month', month);
    Object.entries(extras).forEach(([key, value]) => data.append(key, String(value)));
    if (file) data.append('chunk', file, 'fragmento.bin');
    const response = await fetch('/admin/pavibem-api.php', {
      method: 'POST',
      body: data,
      credentials: 'same-origin',
      cache: 'no-store'
    });
    let json;
    try { json = await response.json(); }
    catch { throw new Error('O servidor não retornou resposta válida. Confira os limites de upload ou a sessão.'); }
    if (!response.ok || !json.ok) throw new Error(json.error || 'Falha na comunicação com a Cotativa.');
    return json.result;
  }

  async function withRetries(action, extras, blob) {
    let error;
    for (let attempt = 1; attempt <= 3; attempt++) {
      try { return await post(action, extras, blob); }
      catch (err) {
        error = err;
        if (attempt < 3) await pause(600 * attempt);
      }
    }
    throw error;
  }

  function showUploadProgress(completed, total, activeName = '') {
    const percent = total > 0 ? Math.round(100 * completed / total) : 0;
    uploadBar.value = percent;
    uploadLabel.textContent = total > 0
      ? completed + '/' + total + ' ficha(s) transferida(s)' + (activeName ? ' · ' + activeName : '')
      : 'Nenhuma ficha selecionada';
  }

  async function refreshStatus() {
    try {
      const r = await post('batch_status');
      lastStats = r;
      const finished = Number(r.analyzed || 0) + Number(r.approved || 0);
      const total = Number(r.total || 0) - Number(r.discarded || 0);
      analysisBar.value = total > 0 ? Math.round(100 * finished / total) : 0;
      analysisLabel.textContent =
        finished + ' analisada(s) · ' + (r.processing || 0) + ' em leitura · ' +
        (r.uploaded || 0) + ' na fila' + (r.error ? ' · ' + r.error + ' com erro/tentativa' : '');
      if (!uploading && !progressError) {
        detail.textContent = Number(r.pending || 0) > 0
          ? 'As fichas estão salvas. O Worker continua analisando mesmo com esta página fechada; volte para conferir os resultados.'
          : (r.error ? 'Há fichas com erro. O sistema tenta novamente quando possível; confira a lista para corrigir as demais.'
            : 'Análises concluídas até o momento. Confira os dados extraídos antes de aprovar os lançamentos.');
      }
      if (legacyProgress && !analyzing) {
        legacyProgress.textContent = finished + ' analisada(s); ' +
          (r.queued || 0) + ' aguardando leitura e ' + (r.error || 0) + ' com falha.';
      }
      return r;
    } catch (err) {
      if (detail) detail.textContent = 'Não foi possível atualizar o progresso: ' + err.message;
      return null;
    }
  }

  async function runAnalysis() {
    if (analyzing || uploading) return;
    analyzing = true;
    if (analyzeButton) analyzeButton.disabled = true;
    let completed = 0;
    try {
      for (let cycle = 0; cycle < 150; cycle++) {
        if (legacyProgress) legacyProgress.textContent = 'IA lendo as fichas. Processadas nesta execução: ' + completed;
        let result;
        try { result = await post('analyze_next'); }
        catch (err) {
          const msg = String(err.message || err);
          progressError = 'A IA encontrou um problema: ' + msg;
          if (detail) detail.textContent = progressError +
            '. A ficha foi preservada; nenhuma outra ficha será perdida.';
          await refreshStatus();
          // Cotas do Gemini exigem intervalo. Um arquivo ruim, por outro lado,
          // não deve impedir a leitura dos demais arquivos do lote.
          if (/429|quota|rate.?limit|resource.?exhausted/i.test(msg)) break;
          await pause(1500);
          continue;
        }
        await refreshStatus();
        if (result?.busy) {
          await pause(4000);
          continue;
        }
        if (!result) break;
        completed++;
      }
      const stats = await refreshStatus();
      if (legacyProgress) legacyProgress.textContent =
        'IA: ' + (stats?.analyzed || 0) + ' ficha(s) prontas para conferência. ' +
        (stats?.uploaded || 0) + ' aguardando leitura.';
      if (completed > 0 && !uploading) {
        // Atualiza a tabela de fichas, sem descartar a fila pendente.
        const u = new URL(location.href);
        u.searchParams.delete('review');
        if (!document.querySelector('#pav-review input:focus')) location.assign(u.toString());
      }
    } finally {
      analyzing = false;
      if (analyzeButton) analyzeButton.disabled = false;
    }
  }

  async function uploadOne(file, onChunkProgress) {
    if (file.size === 0 || file.size > 12 * 1024 * 1024)
      throw new Error('Esta ficha deve ter entre 1 byte e 12 MB.');
    if (!/\.(jpe?g|png|pdf)$/i.test(file.name))
      throw new Error('Formato não suportado. Use JPG, PNG ou PDF.');
    const id = token();
    const total = Math.ceil(file.size / chunkSize);
    let result = null;
    for (let index = 0; index < total; index++) {
      const part = file.slice(index * chunkSize, Math.min(file.size, (index + 1) * chunkSize));
      result = await withRetries('upload_chunk', {
        upload_id: id, chunk_index: index, chunk_total: total,
        file_size: file.size, file_name: file.name
      }, part);
      onChunkProgress((index + 1) / total);
    }
    return result;
  }

  form?.addEventListener('submit', async event => {
    event.preventDefault(); // Não faz POST das 80 fotos em uma única requisição PHP.
    if (uploading) return;
    const files = Array.from(fileInput?.files || []);
    if (!files.length) { detail.textContent = 'Selecione as fichas primeiro.'; return; }
    if (files.length > 120) { detail.textContent = 'Selecione no máximo 120 fichas por envio.'; return; }
    // Cada arquivo é validado individualmente, sem cancelar as outras 79 fichas.
    uploading = true;
    progressError = '';
    uploadButton.disabled = true;
    if (analyzeButton) analyzeButton.disabled = true;
    fileInput.disabled = true;
    detail.textContent = 'Recebendo todas as fichas. A transferência é feita em blocos; o servidor salva cada arquivo separadamente.';
    let saved = 0, duplicates = 0, rejected = 0;
    const failures = [];
    showUploadProgress(0, files.length);
    for (const file of files) {
      try {
        const result = await uploadOne(file, fraction => {
          // Progresso granular de bytes, evitando parecer travado em imagens grandes.
          const percent = Math.round(100 * (saved + duplicates + rejected + fraction) / files.length);
          uploadBar.value = Math.min(100, percent);
          uploadLabel.textContent =
            (saved + duplicates + rejected) + '/' + files.length + ' concluída(s) · ' + file.name;
        });
        if (result?.duplicates) duplicates++;
        else if (result?.uploaded) saved++;
        else throw new Error('O servidor não confirmou a ficha.');
      } catch (err) {
        rejected++;
        failures.push(file.name + ': ' + err.message);
      }
      showUploadProgress(saved + duplicates + rejected, files.length);
    }
    uploading = false;
    uploadButton.disabled = false;
    fileInput.disabled = false;
    fileInput.value = '';
    if (analyzeButton) analyzeButton.disabled = false;
    detail.textContent = saved + ' ficha(s) novas salvas, ' + duplicates +
      ' já existentes e ' + rejected + ' com falha.' +
      (failures.length ? ' Problemas: ' + failures.slice(0, 3).join(' | ') +
        '. Você pode selecionar novamente os arquivos com erro.' : ' A IA vai analisar automaticamente.');
    await refreshStatus();
    if (saved > 0 || Number(lastStats?.uploaded || 0) > 0) void runAnalysis();
  });

  analyzeButton?.addEventListener('click', () => { progressError = ''; void runAnalysis(); });

  void refreshStatus().then(stats => {
    if (stats && Number(stats.uploaded || 0) > 0) void runAnalysis();
  });
  setInterval(() => {
    void refreshStatus().then(stats => {
      if (!uploading && !analyzing && stats && Number(stats.uploaded || 0) > 0) void runAnalysis();
    });
  }, 20000);
});

/* v4.29.5 — feedback visual imediato ao revisar datas extraídas pela IA. */
document.addEventListener('DOMContentLoaded', () => {
  const table = document.querySelector('.pav-edit-days[data-period-start]');
  if (!table) return;
  let holidays = {};
  try { holidays = JSON.parse(table.dataset.holidays || '{}'); } catch {}
  const periodStart = table.dataset.periodStart || '';
  const periodEnd = table.dataset.periodEnd || '';
  const parseDate = (value) => {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return null;
    const date = new Date(value + 'T12:00:00Z');
    return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === value ? date : null;
  };
  const refreshRow = (row, dateChanged = false) => {
    const input = row.querySelector('[name="day_date[]"]');
    const type = row.querySelector('[name="day_type[]"]');
    const badge = row.querySelector('.pav-date-badge');
    if (!input || !type || !badge) return;
    const date = input.value.trim(), parsed = parseDate(date);
    const sunday = parsed !== null && parsed.getUTCDay() === 0;
    const national = parsed !== null && (holidays[date] || '');
    if (dateChanged && type.value !== 'absence') {
      // A classificação da data recém-corrigida tem prioridade sobre a seleção anterior.
      if (national) type.value = 'holiday';
      else if (sunday) type.value = 'sunday';
      else if (type.value === 'sunday' || type.value === 'holiday') type.value = 'normal';
    }
    const outside = parsed !== null && (date < periodStart || date > periodEnd);
    const premium = sunday || !!national || type.value === 'holiday' || type.value === 'sunday';
    let label = parsed === null ? (date ? 'Data ilegível — confirmar com IA' : 'Data não identificada — usar IA') :
      (national || (sunday ? 'Domingo' :
        (type.value === 'holiday' ? 'Feriado informado manualmente' :
          (type.value === 'sunday' ? 'Domingo informado manualmente' : 'Dia normal'))));
    if (outside) label += ' · FORA DO PERÍODO DE TRABALHO';
    if (type.value === 'absence') label += ' · falta (sem diária)';
    badge.textContent = label;
    badge.classList.toggle('pav-red-text', premium);
    badge.classList.toggle('pav-amber', parsed === null || outside);
    row.classList.toggle('pav-premium-row', premium);
    row.classList.toggle('pav-date-outside', outside);
  };
  const bindRows = () => table.querySelectorAll('tbody tr').forEach(row => {
    const input = row.querySelector('[name="day_date[]"]');
    const select = row.querySelector('[name="day_type[]"]');
    if (!input || !select) return;
    if (!row.dataset.pavCalendarBound) {
      input.addEventListener('input', () => refreshRow(row, true));
      select.addEventListener('change', () => refreshRow(row));
      row.dataset.pavCalendarBound = '1';
    }
    refreshRow(row);
  });
  bindRows();
  table.addEventListener('pav-review-days-updated', bindRows);
});


/* A revisão assistida altera apenas a proposta na tela; a gravação exige salvar. */
document.addEventListener('DOMContentLoaded', () => {
  const toolbar = document.getElementById('pav-ai-review-toolbar');
  const reviewForm = document.querySelector('form.pav-review-form');
  const table = document.querySelector('.pav-edit-days');
  const button = document.getElementById('pav-ai-suggest');
  const status = document.getElementById('pav-ai-review-result');
  const title = document.getElementById('pav-ai-review-title');
  const summary = document.getElementById('pav-ai-review-summary');
  const warningList = document.getElementById('pav-ai-review-warnings');
  const duplicateNotice = document.getElementById('pav-review-duplicate-notice');
  if (!toolbar || !reviewForm || !table || !button) return;
  const tbody = table.querySelector('tbody');
  const fields = [
    ['date', 'day_date[]'], ['day_type', 'day_type[]'],
    ['fraction', 'day_fraction[]'], ['extra_hours', 'day_extra_hours[]'],
    ['extra_hour_rate', 'day_extra_rate[]'], ['note', 'day_note[]']
  ];
  const getRows = () => Array.from(tbody.querySelectorAll('tr')).map(tr => {
    const day = {};
    fields.forEach(([key, name]) => {
      const input = tr.querySelector('[name="' + name + '"]');
      day[key] = input ? input.value : '';
    });
    return day;
  });
  const createRow = day => {
    const tr = document.createElement('tr');
    fields.forEach(([key, name]) => {
      const td = document.createElement('td');
      if (key === 'day_type') {
        const sel = document.createElement('select');
        sel.name = name;
        [
          ['normal', 'Normal'], ['sunday', 'Domingo (+100%)'],
          ['holiday', 'Feriado (+100%)'], ['absence', 'Falta']
        ].forEach(([value, label]) => {
          const option = document.createElement('option');
          option.value = value; option.textContent = label;
          sel.appendChild(option);
        });
        sel.value = String(day.day_type || 'normal');
        td.appendChild(sel);
      } else {
        const input = document.createElement('input');
        input.name = name;
        input.value = String(day[key] ?? (key === 'fraction' ? 1 : key === 'extra_hours' ? 0 : ''));
        if (key === 'date') input.placeholder = 'Data não identificada';
        td.appendChild(input);
        if (key === 'date') {
          const badge = document.createElement('small');
          badge.className = 'pav-date-badge';
          td.appendChild(badge);
        }
      }
      tr.appendChild(td);
    });
    const action = document.createElement('td');
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'btn ghost pav-remove-review-day';
    remove.textContent = 'Remover linha';
    remove.title = 'Remover somente esta linha da proposta';
    action.appendChild(remove);
    tr.appendChild(action);
    return tr;
  };
  const renderRows = days => {
    tbody.replaceChildren(...days.map(createRow));
    table.dispatchEvent(new CustomEvent('pav-review-days-updated'));
    validateDuplicates(false);
  };
  const duplicates = () => {
    const counts = new Map();
    getRows().forEach(day => {
      const date = String(day.date || '').trim();
      if (date) counts.set(date, (counts.get(date) || 0) + 1);
    });
    return [...counts].filter(([, count]) => count > 1).map(([date]) => date);
  };
  const validateDuplicates = (focus = false) => {
    const dupes = duplicates();
    tbody.querySelectorAll('tr').forEach(row => {
      const date = row.querySelector('[name="day_date[]"]')?.value.trim();
      row.classList.toggle('pav-review-duplicated', dupes.includes(date));
    });
    if (duplicateNotice) {
      duplicateNotice.hidden = dupes.length === 0;
      duplicateNotice.textContent = dupes.length
        ? 'Atenção: ' + dupes.join(', ') +
          ' aparece em mais de uma linha. Use a IA ou remova a repetição antes de salvar.'
        : '';
      if (focus && dupes.length) duplicateNotice.scrollIntoView({behavior: 'smooth', block: 'center'});
    }
    return dupes.length === 0;
  };
  tbody.addEventListener('input', event => {
    if (event.target?.name === 'day_date[]') validateDuplicates(false);
  });
  tbody.addEventListener('click', event => {
    const btn = event.target.closest('button.pav-remove-review-day');
    if (!btn) return;
    btn.closest('tr')?.remove();
    validateDuplicates(false);
  });
  document.getElementById('pav-add-review-day')?.addEventListener('click', () => {
    const row = createRow({date: '', day_type: 'normal', fraction: 1, extra_hours: 0});
    tbody.appendChild(row);
    table.dispatchEvent(new CustomEvent('pav-review-days-updated'));
    row.querySelector('[name="day_date[]"]')?.focus();
  });
  reviewForm.addEventListener('submit', event => {
    if (!validateDuplicates(true)) {
      event.preventDefault();
      return;
    }
    const invalid = getRows().some(day => {
      const date = String(day.date || '').trim();
      return !/^\d{4}-\d{2}-\d{2}$/.test(date);
    });
    if (invalid) {
      event.preventDefault();
      if (duplicateNotice) {
        duplicateNotice.hidden = false;
        duplicateNotice.textContent =
          'Há linhas sem data confirmada ou com data inválida. Use “IA reler a foto e preencher corretamente” antes de salvar.';
        duplicateNotice.scrollIntoView({behavior: 'smooth', block: 'center'});
      }
    }
  });
  validateDuplicates(false);
  button.addEventListener('click', async () => {
    const originalText = button.textContent;
    button.disabled = true;
    button.textContent = 'IA relendo foto original do zero...';
    const draft = {
      name: reviewForm.querySelector('[name="name"]')?.value || '',
      role_name: reviewForm.querySelector('[name="role_name"]')?.value || '',
      notes: reviewForm.querySelector('[name="notes"]')?.value || '',
      days: getRows()
    };
    if (status) status.hidden = false;
    if (title) title.textContent = 'Conferindo a ficha com IA';
    if (summary) summary.textContent = 'A IA está interpretando somente a fotografia original. As datas anteriores não são usadas como referência e nada é salvo.';
    if (warningList) warningList.replaceChildren();
    try {
      const body = new FormData();
      body.append('action', 'review_suggest');
      body.append('csrf', toolbar.dataset.csrf || '');
      body.append('project_id', toolbar.dataset.projectId || '');
      body.append('month', toolbar.dataset.month || '');
      body.append('import_id', toolbar.dataset.importId || '');
      body.append('draft_json', JSON.stringify(draft));
      const response = await fetch('/admin/pavibem-api.php', {
        method: 'POST', credentials: 'same-origin', body,
        headers: {'Accept': 'application/json'}
      });
      const payload = await response.json();
      if (!response.ok || !payload.ok) throw new Error(payload.error || 'Falha ao consultar a IA.');
      const result = payload.result || {};
      if (!Array.isArray(result.days) || !result.days.length) {
        throw new Error('Não foi possível reconstruir datas confiáveis pela fotografia. Nada foi alterado.');
      }
      renderRows(result.days);
      if (title) title.textContent = result.source === 'gemini'
        ? 'Fotografia relida: proposta aplicada ao formulário'
        : 'Releitura da fotografia indisponível: apenas validação local';
      if (summary) summary.textContent = [
        String(result.original_rows || draft.days.length) + ' linha(s) antes',
        String(result.suggested_rows || result.days.length) + ' após a sugestão',
        String(result.removed_duplicates || 0) + ' repetição(ões) removida(s)',
        String(result.conflicting_duplicates || 0) + ' repetição(ões) divergente(s)'
      ].join(' · ');
      if (warningList) {
        warningList.replaceChildren();
        (Array.isArray(result.warnings) ? result.warnings : []).forEach(message => {
          const li = document.createElement('li');
          li.textContent = String(message);
          warningList.appendChild(li);
        });
      }
      status?.scrollIntoView({behavior: 'smooth', block: 'nearest'});
    } catch (error) {
      if (title) title.textContent = 'Não foi possível concluir a sugestão';
      if (summary) summary.textContent = error?.message || 'Confira as linhas manualmente.';
    } finally {
      button.disabled = false;
      button.textContent = originalText;
    }
  });
});


/* Pavibem · mesma pessoa, várias fotos: uma tabela proposta, nenhuma gravação sem confirmação. */
document.addEventListener('DOMContentLoaded', () => {
  const panel = document.getElementById('pav-group-actions');
  const select = document.getElementById('pav-group-picker');
  const analyze = document.getElementById('pav-group-analyze');
  const preview = document.getElementById('pav-group-preview');
  const feedback = document.getElementById('pav-group-feedback');
  const photos = document.getElementById('pav-group-images');
  const dayBody = document.getElementById('pav-group-days');
  const save = document.getElementById('pav-group-save-form');
  const confirmBox = document.getElementById('pav-group-confirm-conflicts');
  const confirmLabel = document.getElementById('pav-group-confirm-conflicts-label');
  const warnings = document.getElementById('pav-group-warnings');
  const warningList = document.getElementById('pav-group-warning-list');
  const summary = document.getElementById('pav-group-summary');
  if (!panel || !select || !analyze || !preview || !save || !dayBody) return;
  const holidays = (() => {
    try { return JSON.parse(panel.dataset.holidays || '{}'); } catch { return {}; }
  })();
  const parseDate = value => {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return null;
    const date = new Date(value + 'T12:00:00Z');
    return Number.isNaN(date.getTime()) || date.toISOString().slice(0, 10) !== value ? null : date;
  };
  const showFeedback = (message, error = false) => {
    feedback.hidden = false;
    feedback.textContent = message;
    feedback.classList.toggle('pav-group-error', error);
  };
  const classify = row => {
    const dateInput = row.querySelector('[name="day_date[]"]');
    const type = row.querySelector('[name="day_type[]"]');
    const badge = row.querySelector('.pav-group-day-badge');
    if (!dateInput || !type || !badge) return;
    const iso = dateInput.value.trim();
    const parsed = parseDate(iso);
    const sunday = parsed !== null && parsed.getUTCDay() === 0;
    const holiday = !!holidays[iso];
    if (type.value !== 'absence') {
      if (holiday) type.value = 'holiday';
      else if (sunday) type.value = 'sunday';
      else if (type.value === 'sunday') type.value = 'normal';
    }
    row.classList.toggle('pav-group-premium', !!(sunday || holiday || type.value === 'holiday'));
    const label = type.value === 'absence'
      ? ((holiday || sunday ? 'Domingo/feriado · ' : '') + 'Falta · sem diária')
      : (holiday ? (holidays[iso] || 'Feriado (+100%)')
        : sunday ? 'Domingo (+100%)'
          : type.value === 'holiday' ? 'Feriado informado (+100%)' : 'Dia normal');
    badge.textContent = parsed ? label : 'Data não identificada';
    badge.classList.toggle('pav-group-red-date', !!(holiday || sunday || type.value === 'holiday'));
  };
  const rowFor = day => {
    const tr = document.createElement('tr');
    const cell = (field, value) => {
      const td = document.createElement('td');
      const input = document.createElement('input');
      input.name = field;
      input.value = String(value ?? '');
      td.appendChild(input);
      tr.appendChild(td);
      return {td, input};
    };
    const date = cell('day_date[]', day.date ?? '');
    const badge = document.createElement('small');
    badge.className = 'pav-group-day-badge';
    date.td.appendChild(badge);
    const typeCell = document.createElement('td');
    const type = document.createElement('select');
    type.name = 'day_type[]';
    [
      ['normal', 'Normal'],['sunday','Domingo (+100%)'],
      ['holiday','Feriado (+100%)'],['absence','Falta']
    ].forEach(([v,label]) => {
      const opt = document.createElement('option');
      opt.value = v; opt.textContent = label; type.appendChild(opt);
    });
    type.value = String(day.day_type || 'normal');
    typeCell.appendChild(type);tr.appendChild(typeCell);
    cell('day_fraction[]', day.fraction ?? 1);
    cell('day_extra_hours[]', day.extra_hours ?? 0);
    cell('day_note[]', day.note ?? '');
    const sourceTd = document.createElement('td');
    sourceTd.className = 'pav-group-sources';
    sourceTd.textContent = (Array.isArray(day.sources) ? day.sources : [])
      .map(id => '#' + id).join(', ') || 'Inclusão manual';
    tr.appendChild(sourceTd);
    const removeTd = document.createElement('td');
    const remove = document.createElement('button');
    remove.type = 'button';remove.className = 'btn ghost';
    remove.textContent = 'Remover';
    remove.addEventListener('click', () => tr.remove());
    removeTd.appendChild(remove);tr.appendChild(removeTd);
    date.input.addEventListener('change', () => classify(tr));
    type.addEventListener('change', () => classify(tr));
    if (day.conflict) {
      tr.classList.add('pav-group-conflict');
      tr.title = 'As fotografias discordam desta data. Confira antes de salvar.';
    }
    classify(tr);
    return tr;
  };
  const renderProposal = (result, key) => {
      if (!Array.isArray(result.days) || result.days.length === 0)
        throw new Error('A IA não confirmou nenhuma data trabalhada neste grupo; nenhuma alteração foi feita.');
      document.getElementById('pav-group-key').value = result.name_key || key;
      document.getElementById('pav-oneclick-job-id').value = String(result.job_id || 0);
      document.getElementById('pav-group-conflicts').value = String(result.conflicts || 0);
      const inputs = document.getElementById('pav-group-source-inputs');
      inputs.replaceChildren();
      (result.source_ids || []).forEach(id => {
        const input = document.createElement('input');
        input.type='hidden';input.name='source_ids[]';input.value=String(id);
        inputs.appendChild(input);
      });
      dayBody.replaceChildren(...result.days.map(rowFor));
      photos.replaceChildren();
      (result.images || []).forEach(item => {
        const box = document.createElement('div');box.className='pav-group-photo';
        const cap = document.createElement('strong');
        cap.textContent = 'Ficha #' + item.id + ' · ' + item.status;
        box.appendChild(cap);
        const url = '/admin/pavibem-file.php?id=' + encodeURIComponent(String(item.id));
        if (item.mime === 'application/pdf') {
          const iframe=document.createElement('iframe');
          iframe.src=url;iframe.title='Imagem original da ficha '+item.id;
          iframe.loading='lazy';box.appendChild(iframe);
        } else {
          const img=document.createElement('img');
          img.src=url;img.alt='Fotografia original da ficha '+item.id;
          img.loading='lazy';box.appendChild(img);
        }
        photos.appendChild(box);
      });
      summary.textContent=(result.images?.length || 0)+' fotografia(s) comparada(s) · '+
        result.days.length+' data(s) únicas · '+
        (result.duplicates || 0)+' repetição(ões) identificada(s) · '+
        (result.conflicts || 0)+' conflito(s).';
      const alerts=Array.isArray(result.warnings)?result.warnings:[];
      document.getElementById('pav-group-warnings-count').value=String(alerts.length);
      warnings.hidden=alerts.length===0;
      warningList.replaceChildren();
      alerts.forEach(text => {
        const li=document.createElement('li');
        li.textContent=String(text);warningList.appendChild(li);
      });
      const needsConfirmation=Number(result.conflicts || 0)>0 || alerts.length>0;
      confirmLabel.hidden=!needsConfirmation;
      confirmBox.required=needsConfirmation;confirmBox.checked=false;
      preview.hidden=false;
      feedback.hidden=true;
      preview.scrollIntoView({behavior:'smooth',block:'start'});
  };
  analyze.addEventListener('click', async () => {
    const key = select.value;
    if (!key) { showFeedback('Escolha o funcionário antes de reanalisar as fotografias.', true);return; }
    preview.hidden = true;analyze.disabled = true;
    analyze.textContent = 'IA lendo as fotografias do grupo...';
    showFeedback('Comparando as imagens originais e reunindo os dias por data. Nada está sendo salvo.');
    try {
      const body = new FormData();
      body.append('action','group_preview');
      body.append('csrf',panel.dataset.csrf || '');
      body.append('project_id',panel.dataset.project || '');
      body.append('month',panel.dataset.month || '');
      body.append('group_key',key);
      const response = await fetch('/admin/pavibem-api.php',{
        method:'POST',credentials:'same-origin',body,
        headers:{Accept:'application/json'}
      });
      const payload = await response.json();
      if (!response.ok || !payload.ok)
        throw new Error(payload.error || 'Não foi possível comparar as imagens.');
      renderProposal(payload.result || {}, key);
    } catch (error) {
      showFeedback(error?.message || 'Não foi possível reanalisar. As fichas continuam intactas.',true);
    } finally {
      analyze.disabled=false;
      analyze.textContent='✦ Agrupar imagens e reanalisar com IA';
    }
  });
  // Abre um resultado JÁ gerado pelo lote; não faz nova chamada Gemini.
  document.addEventListener('click', async event => {
    const button = event.target.closest('.pav-oc-load');
    if (!button) return;
    const jobId = Number(button.dataset.job || 0);
    if (!jobId) return;
    button.disabled = true;
    showFeedback('Abrindo a proposta da IA já preparada pelo processamento em lote...');
    try {
      const body = new FormData();
      body.append('action', 'oneclick_proposal');
      body.append('csrf', panel.dataset.csrf || '');
      body.append('project_id', panel.dataset.project || '');
      body.append('month', panel.dataset.month || '');
      body.append('job_id', String(jobId));
      const response = await fetch('/admin/pavibem-api.php', {
        method:'POST',credentials:'same-origin',body,
        headers:{Accept:'application/json'}
      });
      const data = await response.json();
      if (!response.ok || !data.ok) throw new Error(data.error || 'Proposta não disponível.');
      renderProposal(data.result, data.result.name_key || '');
    } catch (error) {
      showFeedback(error?.message || 'A proposta não está disponível para edição.',true);
      document.getElementById('pav-group-actions')?.scrollIntoView({behavior:'smooth'});
    } finally {
      button.disabled = false;
    }
  });
  document.getElementById('pav-group-add-day')?.addEventListener('click',()=>{
    const row=rowFor({date:'',day_type:'normal',fraction:1,extra_hours:0});
    dayBody.appendChild(row);
    row.querySelector('[name="day_date[]"]')?.focus();
  });
  save.addEventListener('submit',event => {
    const dates=new Set();let error='';
    const rows=Array.from(dayBody.querySelectorAll('tr'));
    if (!rows.length)error='A proposta não possui datas trabalhadas.';
    for(const row of rows) {
      const iso=row.querySelector('[name="day_date[]"]')?.value.trim() || '';
      if(!parseDate(iso)){error='Confira todas as datas no formato AAAA-MM-DD.';break;}
      if(dates.has(iso)){error='A data '+iso+' aparece duas vezes. Corrija antes de salvar.';break;}
      dates.add(iso);
      const fraction=Number((row.querySelector('[name="day_fraction[]"]')?.value || '').replace(',','.'));
      const hours=Number((row.querySelector('[name="day_extra_hours[]"]')?.value || '').replace(',','.'));
      if (!Number.isFinite(fraction) || fraction<0 || fraction>2 ||
          !Number.isFinite(hours) || hours<0 || hours>24) {
        error='Confira as frações e horas extras antes de salvar.';break;
      }
    }
    if(!error && confirmBox.required && !confirmBox.checked)
      error='Marque a conferência das divergências entre as fotografias.';
    if(error){
      event.preventDefault();showFeedback(error,true);
      feedback.scrollIntoView({behavior:'smooth',block:'center'});
    }else if(!window.confirm('Salvar a tabela conferida para este funcionário? As datas já aprovadas não serão sobrescritas.')){
      event.preventDefault();
    }
  });
});


/* Uma ação inicia o lote; estes contadores consultam somente o banco (sem IA). */
document.addEventListener('DOMContentLoaded', () => {
  const panel = document.getElementById('pav-oneclick-panel');
  const progress = document.getElementById('pav-oneclick-progress');
  if (!panel || !progress || progress.hidden) return;
  const field = (id,value) => {
    const node=document.getElementById(id);
    if (node) node.textContent=String(value);
  };
  const refresh = async () => {
    const body=new FormData();
    body.append('action','oneclick_status');
    body.append('csrf',panel.dataset.csrf || '');
    body.append('project_id',panel.dataset.project || '');
    body.append('month',panel.dataset.month || '');
    try{
      const response=await fetch('/admin/pavibem-api.php',{
        method:'POST',body,credentials:'same-origin',
        headers:{Accept:'application/json'}
      });
      const answer=await response.json();
      if (!response.ok || !answer.ok) throw new Error(answer.error || 'Consulta indisponível.');
      const data=answer.result || {};
      const remaining=Number(data.queued||0)+Number(data.processing||0);
      field('pav-oc-total',Number(data.total||0));
      field('pav-oc-done',Number(data.done||0));
      field('pav-oc-waiting',remaining);
      field('pav-oc-review',Number(data.review||0));
      field('pav-oc-paused',Number(data.paused||0));
      field('pav-oc-review-num',Number(data.review||0));
      field('pav-oc-new',Number(data.new_days||0));
      const total=Number(data.total||0);
      document.getElementById('pav-oc-bar').style.width =
        (total?Math.round(100*(Number(data.done||0)+Number(data.review||0))/total):0)+'%';
      const label=document.getElementById('pav-oc-label');
      if(label)label.textContent=Number(data.paused||0)>0
        ?Number(data.paused||0)+' grupo(s) suspenso(s) após três análises seguidas sem conclusão. Verifique as causas abaixo antes de consumir mais chamadas de IA.'
        :remaining>0
        ?remaining+' grupo(s) ainda serão processados pelo worker central, mesmo com o painel fechado.'
        :'Análise do lote concluída. Confira apenas as exceções e os totais de diárias.';
      const safety=document.getElementById('pav-oc-safety');
      if(safety)safety.hidden=Number(data.paused||0)===0;
      const diag=document.getElementById('pav-oc-diagnostics');
      if(diag)diag.hidden=Number(data.review||0)===0;
      const items=document.getElementById('pav-oc-diagnostic-items');
      if(items){
        items.replaceChildren();
        (Array.isArray(data.diagnostics)?data.diagnostics:[]).forEach(issue=>{
          const row=document.createElement('p');
          const title=document.createElement('b');
          title.textContent=String(issue.count||0)+' · '+(issue.label||'Sem classificação');
          const desc=document.createElement('small');
          desc.textContent=String(issue.example||'');
          row.append(title,desc);items.appendChild(row);
        });
      }
      const reviewBox=document.getElementById('pav-oc-issues');
      reviewBox.hidden=Number(data.review||0)===0;
      const list=document.getElementById('pav-oc-review-list');
      list.replaceChildren();
      (Array.isArray(data.issues)?data.issues:[]).forEach(item=>{
        const card=document.createElement('div');card.className='pav-oc-issue';
        const strong=document.createElement('strong');strong.textContent=item.name || 'Funcionário';
        const reason=document.createElement('span');reason.textContent=item.reason || 'Conferência necessária';
        const action=document.createElement(item.has_proposal?'button':'a');
        action.className='btn ghost';
        if(item.has_proposal){
          action.type='button';action.classList.add('pav-oc-load');
          action.dataset.job=String(item.id);
          action.textContent='Conferir proposta da IA';
        }else{
          const base=new URL(window.location.href);
          base.searchParams.set('review',String(item.first_photo || ''));
          base.hash='pav-review';
          action.href=base.toString();
          action.textContent='Conferir ficha #'+String(item.first_photo || '');
        }
        card.append(strong,reason,action);list.appendChild(card);
      });
    }catch(error){
      const label=document.getElementById('pav-oc-label');
      if(label)label.textContent='Não foi possível atualizar o progresso. Recarregue a página para conferir.';
    }
  };
  refresh();
  // Apenas acompanhamento da fila existente, sem novos gastos Gemini.
  const timer=window.setInterval(refresh,15000);
  window.addEventListener('pagehide',()=>window.clearInterval(timer),{once:true});
});


/* Compara as fotos originais dentro do servidor sem consumir Gemini.
 * Inicia sozinho quando o modo de recuperação já está ativo. Cache retomável. */
document.addEventListener('DOMContentLoaded', () => {
  const box=document.getElementById('pav-visual-panel');
  if(!box || box.dataset.gd!=='1' || Number(box.dataset.remaining||0)<=0)return;
  const status=document.getElementById('pav-visual-message');
  const progress=document.getElementById('pav-visual-bar');
  let stopped=false;
  window.addEventListener('pagehide',()=>{stopped=true;},{once:true});
  const run=async()=>{
    let cycles=0;
    while(!stopped && cycles++<180){
      try{
        const body=new FormData();
        body.append('action','recovery_visual_step');
        body.append('project_id',box.dataset.project||'');
        body.append('month',box.dataset.month||'');
        body.append('csrf',box.dataset.csrf||'');
        const response=await fetch('/admin/pavibem-api.php',{
          method:'POST',body,credentials:'same-origin',
          headers:{Accept:'application/json'}
        });
        const data=await response.json();
        if(!response.ok||!data.ok)
          throw new Error(data.error||'Não foi possível comparar as fotografias.');
        const info=data.result||{};
        if(progress){
          progress.max=Math.max(1,Number(info.total||1));
          progress.value=Math.max(0,Number(info.completed||0));
        }
        if(status){
          status.textContent=Number(info.completed||0)+' de '+
            Number(info.total||0)+' fotografias comparadas localmente. '+
            (Number(info.pending||0)>0?'Separando possíveis repetições...':
             'Leitura visual concluída; exibindo os pares encontrados.');
        }
        if(Number(info.pending||0)===0){
          if(!stopped)window.location.reload();
          return;
        }
        if(Number(info.step_processed||0)<=0)
          throw new Error('Nenhuma fotografia foi processada. Verifique a extensão GD e o armazenamento.');
      }catch(error){
        if(status)status.textContent='Comparação visual interrompida: '+
          (error?.message||'erro desconhecido')+
          '. As fotos estão preservadas; recarregue a página para retomar.';
        return;
      }
    }
  };
  run();
});


/* Pavibem: busca UM funcionário, não 114 imagens. */
document.addEventListener('DOMContentLoaded', () => {
  const input=document.getElementById('pav-master-search');
  const entries=Array.from(document.querySelectorAll('.pav-people-entry[data-person-name]'));
  if(!input || !entries.length)return;
  const normalize=value=>String(value||'').normalize('NFD')
    .replace(/[\u0300-\u036f]/g,'').toLocaleLowerCase('pt-BR').trim();
  input.addEventListener('input',()=>{
    const q=normalize(input.value);
    entries.forEach(entry=>{
      const matches=normalize(entry.dataset.personName).includes(q);
      entry.hidden=!matches;
      if(q && matches)entry.open=true;
    });
  });
});
