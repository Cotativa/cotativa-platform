<?php
declare(strict_types=1);

function pav_view(): void {
  pav_access();
  $projects=pav_projects();$workers=pav_workers();
  $pid=(int)($_GET['project']??($projects[0]['id']??0));
  $project=pav_project($pid);if(!$project)$pid=0;
  [$start,$end,$month]=$pid
    ? pav_period_range($pid,(string)($_GET['month']??date('Y-m')))
    : pav_month((string)($_GET['month']??date('Y-m')));
  $specialDays=$pid?pav_period_special_days($start,$end):[];
  $workerId=(int)($_GET['worker']??0);$worker=pav_worker($workerId);
  $reviewId=(int)($_GET['review']??0);$review=$reviewId>0?pav_import($reviewId):null;
  if($review && (int)$review['project_id']!==$pid)$review=null;
  $report=$pid?pav_report($pid,$start,$end):null;
  $reimb=$pid?pav_reimbursement_balance($pid,$start,$end):null;
  $imports=$pid?pav_imports($pid,$month):[];
  $peopleSummary=$pid?pav_people_preview($imports,$report,$start,$end):null;
  $pdfReadiness=$peopleSummary?pav_people_export_check($peopleSummary,$report):null;
  $dupContext=$pid&&function_exists('pav_dup_context')
    ?pav_dup_context($pid,$month,$imports,$workers):[];
  $dupSummary=$dupContext&&function_exists('pav_dup_overview')
    ?pav_dup_overview($dupContext):['count'=>0,'by_import'=>[]];
  $personDuplicates=$pid&&function_exists('pav_dup_person_groups')
    ?pav_dup_person_groups($imports,$workers)
    :['total'=>0,'pending_people'=>0,'completed_people'=>0,'needs_attention'=>0,'groups'=>[]];
  $finishedImports=count(array_filter($imports,static fn(array $r):bool=>
    in_array((string)($r['status']??''),['approved','discarded'],true)));
  $verifiedDuplicates=$pid&&function_exists('pav_dup_verified_preview')
    ?pav_dup_verified_preview($pid,$month,$imports):[];
  $autoEnabled=$pid && function_exists('pav_auto_enabled') && pav_auto_enabled($pid);
  $recoveryActive=$pid&&function_exists('pav_recovery_active')&&pav_recovery_active($pid);
  $recoveryPlan=$recoveryActive?pav_recovery_preview($pid,$month):null;
  $visualProgress=$recoveryActive&&function_exists('pav_visual_progress')
    ?pav_visual_progress($pid,$month):null;
  $visualCandidates=$recoveryActive&&$visualProgress&&$visualProgress['completed']>0
    ?pav_visual_candidates($pid,$month,45):[];
  $recoveryArchiveHistory=$recoveryActive?pav_recovery_archives($pid,$month):[];
  $oneclick=$pid&&function_exists('pav_oneclick_status')
    ?pav_oneclick_status($pid,$month)
    :['total'=>0,'queued'=>0,'processing'=>0,'done'=>0,'review'=>0,'new_days'=>0,
        'repeated_days'=>0,'issues'=>[],'finished'=>false];
  $autoWarnings=array_values(array_filter($imports,static fn(array $sheet):bool=>
    str_starts_with((string)($sheet['ai_error']??''),'AUTO_')));
  $autoPending=count(array_filter($autoWarnings,static fn(array $sheet):bool=>
    str_starts_with((string)($sheet['ai_error']??''),'AUTO_PENDENTE:')));
  $autoProcessed=count(array_filter($imports,static fn(array $sheet):bool=>
    in_array((string)$sheet['status'],['approved','discarded'],true)));
  $autoTest=$pid && (string)($_GET['auto_test']??'')==='1'
    ?pav_auto_consolidation_preview($pid,$month):null;
  $importPending=count(array_filter($imports,static fn($r)=>in_array($r['status'],['uploaded','processing','analyzed','error'],true)));
  $base=adm_url('pavibem',['project'=>$pid,'month'=>$month]);
  ?>
  <link rel="stylesheet" href="<?=pav_e(adm_asset('pavibem.css'))?>">
  <div class="pav-shell <?=$recoveryActive?'pav-recovery-mode':''?>">
    <header class="pav-hero">
      <div><small>CONTROLE OPERACIONAL · PAVIBEM</small><h1>Diárias & Reembolsos</h1>
        <p>Pagamento dos funcionários pela Pavibem. Prestação de contas e reembolso pela contratante.</p>
      </div>
      <span class="pav-mark">P</span>
    </header>

    <section class="pav-panel">
      <div class="pav-panel-header"><h2>Obra e competência</h2><span class="pav-muted">Selecione o período que será conferido</span></div>
      <form method="get" class="pav-inline-form">
        <input type="hidden" name="page" value="pavibem">
        <label>Obra<select name="project">
          <option value="0">Selecionar obra...</option>
          <?php foreach($projects as $p):?><option value="<?=$p['id']?>" <?=$pid===(int)$p['id']?'selected':''?>><?=pav_e($p['name']?:'Obra #'.$p['id'])?> · <?=pav_e($p['contractor']?:'Contratante pendente')?></option><?php endforeach;?>
        </select></label>
        <label>Competência do lote de fichas<input type="month" name="month" value="<?=pav_e($month)?>"></label>
        <button class="btn primary">Abrir</button>
      </form>
      <details class="pav-form-drawer"><summary>+ Cadastrar / editar obra e empresa contratante</summary>
        <form method="post" class="pav-form-grid">
          <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
          <input type="hidden" name="action" value="pavibem_project_save">
          <input type="hidden" name="project_id" value="<?=$pid?>">
          <label>Obra<input name="name" value="<?=pav_e($project['name']??'')?>" placeholder="Ex.: Recuperação pavimento"></label>
          <label>Empresa contratante (reembolsa a Pavibem)<input name="contractor" value="<?=pav_e($project['contractor']??'')?>"></label>
          <label>Local da obra<input name="site_address" value="<?=pav_e($project['site_address']??'')?>"></label>
          <label>Observações<input name="notes" value="<?=pav_e($project['notes']??'')?>"></label>
          <button class="btn primary">Salvar obra</button>
        </form>
      </details>
      <?php if($pid):?>
      <div class="pav-work-window">
        <strong>Período real trabalhado: <?=pav_e(date('d/m/Y',strtotime($start)))?> até <?=pav_e(date('d/m/Y',strtotime($end)))?></strong>
        <span>As fotografias podem ter sido enviadas em novembro; isso não altera os dias de serviço.</span>
      </div>
      <details class="pav-form-drawer">
        <summary>Configurar datas reais da obra (podem atravessar meses)</summary>
        <form method="post" class="pav-form-grid">
          <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
          <input type="hidden" name="action" value="pavibem_period_save">
          <input type="hidden" name="project_id" value="<?=$pid?>">
          <input type="hidden" name="month" value="<?=pav_e($month)?>">
          <label>Início do serviço<input type="date" name="period_start" required value="<?=pav_e($start)?>"></label>
          <label>Último dia de serviço<input type="date" name="period_end" required value="<?=pav_e($end)?>"></label>
          <button class="btn primary" type="submit">Salvar período da obra</button>
        </form>
      </details>
      <?php endif;?>
    </section>

    <?php if(!$pid):?>
      <section class="pav-empty"><h2>Cadastre a primeira obra</h2><p>A obra identifica a contratante que deverá reembolsar os pagamentos realizados pela Pavibem.</p></section>
    <?php else:
      $tot=$report['totals'];$closed=!empty($report['closed']);?>
      <section class="pav-stats">
        <article><small>Funcionários na competência</small><strong><?=count($report['workers'])?></strong></article>
        <article><small>Total apurado (bruto)</small><strong><?=pav_e(pav_money((float)$tot['gross']))?></strong></article>
        <article><small>Pago pela Pavibem</small><strong><?=pav_e(pav_money((float)$tot['paid_by_pavibem']))?></strong></article>
        <article><small>Saldo a pagar aos funcionários</small><strong><?=pav_e(pav_money((float)$tot['net_due']))?></strong></article>
        <article><small>Valor reembolsável</small><strong><?=pav_e(pav_money((float)$tot['reimbursable']))?></strong></article>
        <article><small>Reembolso recebido</small><strong><?=pav_e(pav_money((float)$reimb['received']))?></strong></article>
        <article><small>Saldo solicitado a receber</small><strong><?=pav_e(pav_money((float)$reimb['outstanding']))?></strong></article>
        <article><small>Status da conferência</small><strong class="<?=$closed?'pav-green':'pav-amber'?>"><?=$closed?'Fechado':'Em revisão'?></strong><span><?=intval($report['pending_workers'])?> funcionário(s) com pendências</span></article>
      </section>

      <section class="pav-people-master" id="pav-people-master">
        <div class="pav-people-header">
          <div>
            <h2>Funcionários consolidados</h2>
            <p>Uma pessoa por nome, mesmo que tenha várias fotografias. A foto mais recente fica
              como referência para verificar correções; nenhuma diária anterior é substituída automaticamente.
              Datas em vermelho são domingos ou feriados <strong>quando o trabalho estiver confirmado</strong>.</p>
          </div>
          <span class="pav-people-period">Período real: <?=pav_e(date('d/m/Y',strtotime($start)))?> a
            <?=pav_e(date('d/m/Y',strtotime($end)))?></span>
        </div>
        <div class="pav-people-numbers">
          <div><strong><?=intval($peopleSummary['unique_names'])?></strong><span>nomes encontrados nas fotos</span></div>
          <div><strong><?=intval($peopleSummary['photo_count'])?></strong><span>fotografias originais</span></div>
          <div><strong><?=intval($peopleSummary['ready_people'])?></strong><span>sem pendência identificada</span></div>
          <div><strong><?=intval($peopleSummary['review_people'])?></strong><span>precisam concluir conferência</span></div>
          <div><strong><?=intval($peopleSummary['possibly_missing'])?></strong><span>com datas sugeridas ainda não lançadas</span></div>
        </div>
        <div class="pav-people-pdf-state <?=$pdfReadiness['ready']?'pav-people-ready':'pav-people-review'?>">
          <?php if($pdfReadiness['ready']):?>
            <strong>Conferência das fichas sem bloqueios identificados nesta competência.</strong>
            O PDF utilizará somente os dias e valores efetivamente aprovados.
          <?php else:?>
            <strong>PDF ainda em conferência.</strong>
            O relatório financeiro considera somente as diárias lançadas, mas há
            <?=intval($peopleSummary['review_people'])?> nome(s) com documentos/datas por conferir.
            Não trate este PDF como fechamento definitivo.
          <?php endif;?>
        </div>
        <label class="pav-people-search">
          Localizar funcionário
          <input type="search" id="pav-master-search"
             placeholder="Digite o nome do funcionário..." autocomplete="off">
        </label>
        <div class="pav-people-list">
          <?php foreach($peopleSummary['people'] as $person):
            $countApproved=count($person['confirmed_dates']);
            $newCandidates=count($person['missing_candidates']);
            $mainId=(int)$person['latest_id'];
            $mainStatus=(string)$person['latest_status'];?>
            <details class="pav-people-entry" data-person-name="<?=pav_e($person['name'])?>">
              <summary>
                <strong><?=pav_e($person['name'])?></strong>
                <span><?=intval($person['photo_count'])?> foto(s)</span>
                <span><?=intval($countApproved)?> data(s) lançada(s)</span>
                <?php if($newCandidates):?>
                  <span class="pav-people-attention"><?=intval($newCandidates)?> data(s) sugerida(s) não lançada(s)</span>
                <?php endif;?>
                <?php if($person['updated_after_approval']):?>
                  <span class="pav-people-attention">Reenvio após aprovação — comparar correção</span>
                <?php elseif(!empty($person['latest_approved'])):?>
                  <span class="pav-people-ok">Foto mais recente aprovada</span>
                <?php elseif($person['requires_attention']):?>
                  <span class="pav-people-attention">Revisar última ficha</span>
                <?php else:?>
                  <span class="pav-people-ok">Conferida</span>
                <?php endif;?>
              </summary>
              <div class="pav-people-content">
                <p>Referência mais recente: <b>foto #<?=$mainId?></b> (<?=pav_e($mainStatus)?>)
                  · <?=pav_e($person['latest_at']?date('d/m/Y H:i',strtotime($person['latest_at'])):'horário não disponível')?>.
                  A fotografia mais recente é usada para comparar correções, não para acrescentar diárias automaticamente.</p>
                <?php if($person['identity_warning']):?>
                  <p class="pav-people-warning">Existem cadastros ou contatos divergentes para este nome.
                    Confira antes de considerar que todas as fotos são da mesma pessoa.</p>
                <?php endif;?>
                <?php if($person['uncertain']):?>
                  <p class="pav-people-warning">A última foto contém
                    <?=intval($person['uncertain'])?> data(s) não identificada(s) com segurança.
                    A Cotativa não preenche mês ou presença por suposição.</p>
                <?php endif;?>
                <div class="pav-people-days">
                  <div>
                    <b>Dias já registrados</b>
                    <?php foreach(array_keys($person['confirmed_dates']) as $date):
                      $special=pav_day_meta($date)['premium'];?>
                      <span class="<?=$special?'pav-people-premium':''?>">
                        <?=pav_e(date('d/m/Y',strtotime($date)))?>
                      </span>
                    <?php endforeach;?>
                    <?php if(!$person['confirmed_dates']):?><small>Nenhum dia aprovado neste cadastro.</small><?php endif;?>
                  </div>
                  <div>
                    <b>Datas sugeridas pela última foto, ainda não registradas</b>
                    <?php foreach($person['missing_candidates'] as $date=>$suggestion):?>
                      <span class="<?=!empty($suggestion['premium'])?'pav-people-premium':''?>"
                        title="Leitura preliminar · <?=pav_e($suggestion['label'])?>">
                        <?=pav_e(date('d/m/Y',strtotime($date)))?>
                      </span>
                    <?php endforeach;?>
                    <?php if(!$person['missing_candidates']):?><small>Nenhuma data nova confiável na última leitura.</small><?php endif;?>
                  </div>
                </div>
                <div class="pav-people-images">
                  <?php foreach($person['photos'] as $photo):?>
                    <figure>
                      <?php if(str_starts_with((string)$photo['mime_type'],'image/')):?>
                        <img loading="lazy"
                          src="/admin/pavibem-file.php?id=<?=intval($photo['id'])?>"
                          alt="Fotografia da ficha #<?=intval($photo['id'])?>">
                      <?php else:?>
                        <a href="/admin/pavibem-file.php?id=<?=intval($photo['id'])?>">Ver PDF original da ficha</a>
                      <?php endif;?>
                      <figcaption>#<?=intval($photo['id'])?> · <?=pav_e($photo['status'])?>
                        <?=intval($photo['id'])===$mainId?' · mais recente':''?></figcaption>
                    </figure>
                  <?php endforeach;?>
                </div>
                <?php if($mainStatus==='analyzed'):?>
                  <a class="btn primary" href="<?=pav_e(adm_url('pavibem',
                     ['project'=>$pid,'month'=>$month,'review'=>$mainId]))?>#pav-review">
                    Conferir a foto mais recente e ajustar os dias
                  </a>
                <?php endif;?>
                <?php if($person['worker_ids']):?>
                  <a class="btn ghost" href="<?=pav_e(adm_url('pavibem',[
                    'project'=>$pid,'month'=>$month,'worker'=>(int)$person['worker_ids'][0]]))?>#pav-worker-tools">
                    Ver lançamentos aprovados
                  </a>
                <?php endif;?>
              </div>
            </details>
          <?php endforeach;?>
        </div>
        <p class="pav-muted">Nomes não identificados aparecem como fichas separadas, sem fusão forçada.
          <?=intval($peopleSummary['unique_names'])?> é uma contagem provisória de nomes, não uma
          confirmação de que todos são funcionários distintos. Fotos antigas e correções são mantidas para auditoria.</p>
      </section>

      <section class="pav-panel pav-special-calendar">
        <div class="pav-panel-header">
          <h2>Domingos e feriados no período</h2>
          <span class="pav-muted">Vermelho = adicional de 100% somente quando houve trabalho</span>
        </div>
        <div class="pav-day-chips">
          <?php foreach($specialDays as $special):?>
            <span class="pav-red-day" title="<?=pav_e($special['label'])?>">
              <strong><?=pav_e(date('d/m/Y',strtotime($special['date'])))?></strong>
              <?=pav_e($special['label'])?>
            </span>
          <?php endforeach;?>
          <?php if(!$specialDays):?><span class="pav-muted">Nenhum domingo ou feriado nacional identificado no período.</span><?php endif;?>
        </div>
        <p class="pav-muted">O sistema apenas destaca as datas; faltas não geram diária. Feriados municipais ou estaduais podem ser marcados manualmente após conferir o local da obra.</p>
      </section>

      <section class="pav-panel">
        <div class="pav-panel-header"><h2>Fichas de papel · leitura com IA</h2>
          <span class="pav-pill"><?=count($imports)?> ficha(s) · <?=$importPending?> pendente(s) · <?=intval($personDuplicates['pending_people'])?> pessoa(s) com fichas pendentes agrupadas</span>
        </div>
        <details class="pav-technical-archive">
          <summary>Fotografias originais, comparação visual e ferramentas técnicas (<?=count($imports)?> arquivos)</summary>
        <section class="pav-recovery-panel" id="pav-recovery-panel">
          <div class="pav-recovery-head">
            <div>
              <strong><span aria-hidden="true">▣</span> Organizar os dois envios de fotografias</strong>
              <p>Você fotografou as mesmas folhas novamente para incluir as fichas que faltavam.
                Aqui a Cotativa compara tudo o que já foi enviado por nome completo, dias,
                função e contatos — sem nova leitura da IA.</p>
            </div>
            <?php if(!$recoveryActive):?>
              <form method="post" onsubmit="return confirm('Suspender a fila automática desta obra para comparar os dois envios? Nenhuma foto ou diária será removida.');">
                <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
                <input type="hidden" name="action" value="pavibem_recovery_begin">
                <input type="hidden" name="project_id" value="<?=$pid?>">
                <input type="hidden" name="month" value="<?=pav_e($month)?>">
                <button class="btn primary" type="submit">Suspender fila e comparar envios</button>
              </form>
            <?php else:?>
              <span class="pav-recovery-frozen">Fila antiga suspensa · fichas preservadas</span>
            <?php endif;?>
          </div>
          <?php if($recoveryPlan):?>
            <div class="pav-recovery-metrics">
              <span><strong><?=intval($recoveryPlan['total_photos'])?></strong> fotografias existentes</span>
              <span><strong><?=intval($recoveryPlan['safe_count'])?></strong> repetições comprovadas</span>
              <span><strong><?=intval($recoveryPlan['keep_count'])?></strong> fichas com dados a aproveitar</span>
              <span><strong><?=intval($recoveryPlan['review_count'])?></strong> leituras incertas</span>
            </div>
            <p class="pav-muted">A comparação considera as duas remessas juntas, independentemente do horário de envio.
              Fichas com dias ainda não cadastrados continuam disponíveis. Nenhum dia será criado,
              alterado ou excluído pelo arquivamento de fotografias repetidas.</p>
            <section class="pav-visual-panel" id="pav-visual-panel"
              data-project="<?=$pid?>" data-month="<?=pav_e($month)?>"
              data-csrf="<?=pav_e(adm_csrf())?>"
              data-remaining="<?=intval($visualProgress['pending']??0)?>"
              data-gd="<?=!empty($visualProgress['gd_available'])?'1':'0'?>">
              <div class="pav-visual-heading">
                <strong>Comparação das fotografias originais</strong>
                <p>O sistema anterior dependia das datas que a IA leu incorretamente.
                  Agora compara as imagens diretamente e procura as fotos da mesma folha,
                  mesmo que tenham sido tiradas novamente. Não utiliza Gemini e não altera lançamentos.</p>
              </div>
              <?php if(empty($visualProgress['gd_available'])):?>
                <p class="pav-visual-warning">Comparação visual indisponível: extensão GD não habilitada.
                  O painel permanece em modo seguro e nenhuma foto será arquivada por semelhança.</p>
              <?php else:?>
                <div class="pav-visual-status">
                  <span id="pav-visual-message">
                    <?=intval($visualProgress['completed'])?> de <?=intval($visualProgress['total'])?>
                    fotografias verificadas. <?=$visualProgress['pending']>0?'A comparação continuará enquanto esta página estiver aberta.':'Comparação visual local concluída.'?>
                  </span>
                  <progress id="pav-visual-bar" max="<?=max(1,(int)$visualProgress['total'])?>"
                    value="<?=intval($visualProgress['completed'])?>"></progress>
                </div>
              <?php endif;?>
              <?php if($visualCandidates):?>
                <?php $visualEligible=count(array_filter($visualCandidates,
                    static fn(array $pair):bool=>$pair['score']>=85 && $pair['identity_confirmed']));?>
                <form method="post" class="pav-visual-review-form"
                  onsubmit="return confirm('Você conferiu as duas fotografias de CADA par marcado e confirmou que mostram exatamente a mesma ficha manuscrita? O arquivo original será preservado, e nenhuma diária será excluída.');">
                  <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
                  <input type="hidden" name="action" value="pavibem_visual_confirm">
                  <input type="hidden" name="project_id" value="<?=$pid?>">
                  <input type="hidden" name="month" value="<?=pav_e($month)?>">
                  <input type="hidden" name="snapshot" value="<?=pav_e($recoveryPlan['snapshot'])?>">
                  <input type="hidden" name="visual_confirm" value="CONFIRMEI_MESMA_FOLHA">
                <details class="pav-visual-pairs" open>
                  <summary><?=count($visualCandidates)?> possível(is) correspondência(s) visual(is) para conferir</summary>
                  <p>Estas são <strong>sugestões de imagem parecida, não duplicidades comprovadas</strong>.
                    Fichas diferentes podem usar o mesmo formulário. A Cotativa não vai descartar
                    nenhuma delas automaticamente apenas por esse resultado.</p>
                  <div class="pav-visual-list">
                    <?php foreach($visualCandidates as $pair):?>
                      <article class="pav-visual-pair">
                        <strong><?=pav_e($pair['name'])?></strong>
                        <div class="pav-visual-photos">
                          <figure>
                            <img loading="lazy" src="/admin/pavibem-file.php?id=<?=intval($pair['reference_id'])?>" alt="Fotografia de referência">
                            <figcaption>Referência #<?=intval($pair['reference_id'])?> · <?=pav_e($pair['reference_status'])?></figcaption>
                          </figure>
                          <figure>
                            <img loading="lazy" src="/admin/pavibem-file.php?id=<?=intval($pair['photo_id'])?>" alt="Fotografia comparada">
                            <figcaption>Nova foto #<?=intval($pair['photo_id'])?></figcaption>
                          </figure>
                        </div>
                        <small><?=pav_e($pair['score']>=85?'Alta semelhança visual — confirmar se é a mesma folha':
                          ($pair['score']>=75?'Semelhança visual moderada — conferir':'Possível correspondência, ainda inconclusiva'))?></small>
                        <?php if($pair['score']>=85 && $pair['identity_confirmed']):?>
                          <label class="pav-visual-select">
                            <input type="checkbox" name="visual_pairs[]"
                              value="<?=intval($pair['photo_id'])?>:<?=intval($pair['reference_id'])?>">
                            Conferi: as duas fotos mostram exatamente a mesma ficha de papel
                          </label>
                        <?php endif;?>
                      </article>
                    <?php endforeach;?>
                  </div>
                </details>
                <?php if($visualEligible && !$closed):?>
                  <button class="btn primary" type="submit">
                    Arquivar somente os pares que confirmei visualmente
                  </button>
                  <p class="pav-muted">Nenhum par vem marcado. Confira as fotografias antes de selecionar.
                    A ação é reversível pelo histórico acima e não altera diárias.</p>
                <?php endif;?>
                </form>
              <?php elseif($visualProgress['pending']===0):?>
                <p class="pav-muted">Nenhum par atingiu os critérios de semelhança da comparação local.
                  Isso não prova que os documentos são diferentes; as imagens permanecem disponíveis.</p>
              <?php endif;?>
            </section>
            <?php if($recoveryPlan['archive']):?>
              <details class="pav-recovery-section" open>
                <summary>Fotografias integralmente repetidas (<?=count($recoveryPlan['archive'])?>)</summary>
                <div class="pav-recovery-list">
                  <?php foreach($recoveryPlan['archive'] as $photo):?>
                    <div>
                      <strong><?=pav_e($photo['name'])?></strong>
                      <span>Foto #<?=intval($photo['id'])?> → manter foto #<?=intval($photo['keep_id'])?></span>
                      <small><?=intval($photo['days'])?> data(s) conferida(s). <?=pav_e($photo['reason'])?></small>
                    </div>
                  <?php endforeach;?>
                </div>
              </details>
              <?php if(!$closed):?>
                <form method="post" class="pav-recovery-apply"
                   onsubmit="return confirm('Arquivar somente as fotografias comprovadamente repetidas? Nenhuma imagem será apagada, e todas as diárias e pagamentos continuarão intactos. A ação poderá ser desfeita.');">
                  <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
                  <input type="hidden" name="action" value="pavibem_recovery_apply">
                  <input type="hidden" name="project_id" value="<?=$pid?>">
                  <input type="hidden" name="month" value="<?=pav_e($month)?>">
                  <input type="hidden" name="snapshot" value="<?=pav_e($recoveryPlan['snapshot'])?>">
                  <input type="hidden" name="recovery_confirm" value="ARQUIVAR_SOMENTE_COMPROVADAS">
                  <button class="btn primary" type="submit">Arquivar <?=count($recoveryPlan['archive'])?> fotos comprovadamente repetidas</button>
                </form>
              <?php endif;?>
            <?php else:?>
              <p class="pav-muted"><strong>Nenhuma fotografia foi classificada como repetição comprovada.</strong>
                As demais serão mantidas; não vamos descartar só porque os nomes são iguais.</p>
            <?php endif;?>
            <?php if($recoveryPlan['new']):?>
              <details class="pav-recovery-section" open>
                <summary>Preservadas para aproveitar dias que faltavam (<?=count($recoveryPlan['new'])?>)</summary>
                <div class="pav-recovery-list">
                  <?php foreach($recoveryPlan['new'] as $photo):?>
                    <div>
                      <strong><?=pav_e($photo['name'])?> · foto #<?=intval($photo['id'])?></strong>
                      <span><?=count($photo['dates'])?> data(s) que ainda não constam nos lançamentos</span>
                      <?php if($photo['dates']):?>
                        <small>
                          <?php foreach(array_slice($photo['dates'],0,20) as $date):
                            $meta=pav_day_meta($date);$special=!empty($meta['holiday'])||!empty($meta['sunday']);?>
                            <span class="<?=$special?'pav-recovery-premium':''?>">
                              <?=pav_e(date('d/m/Y',strtotime($date)))?>
                            </span>
                          <?php endforeach;?>
                        </small>
                      <?php endif;?>
                      <a href="<?=pav_e(adm_url('pavibem',
                        ['project'=>$pid,'month'=>$month,'review'=>(int)$photo['id']]))?>#pav-review">
                        Conferir informações desta ficha
                      </a>
                    </div>
                  <?php endforeach;?>
                </div>
              </details>
            <?php endif;?>
            <?php if($recoveryPlan['review']):?>
              <details class="pav-recovery-section">
                <summary>Informações que não podem ser descartadas com segurança (<?=count($recoveryPlan['review'])?>)</summary>
                <div class="pav-recovery-list">
                  <?php foreach($recoveryPlan['review'] as $photo):?>
                    <div><strong><?=pav_e($photo['name'])?> · foto #<?=intval($photo['id'])?></strong>
                      <span><?=pav_e($photo['reason'])?></span></div>
                  <?php endforeach;?>
                </div>
              </details>
            <?php endif;?>
            <details class="pav-recovery-section">
              <summary>Histórico de fotos arquivadas nesta recuperação (<?=count($recoveryArchiveHistory)?>)</summary>
              <?php foreach($recoveryArchiveHistory as $history):?>
                <form method="post" class="pav-recovery-restore">
                  <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
                  <input type="hidden" name="action" value="pavibem_recovery_restore">
                  <input type="hidden" name="project_id" value="<?=$pid?>">
                  <input type="hidden" name="month" value="<?=pav_e($month)?>">
                  <input type="hidden" name="import_id" value="<?=intval($history['import_id'])?>">
                  <span>Ficha #<?=intval($history['import_id'])?> · original preservada #<?=intval($history['kept_import_id'])?></span>
                  <button type="submit" class="btn ghost">Desfazer arquivamento</button>
                </form>
              <?php endforeach;?>
            </details>
          <?php endif;?>
        </section>
        </details>
        <?php if(!$recoveryActive):?>
        <section class="pav-oneclick-panel" id="pav-oneclick-panel"
                 data-project="<?=$pid?>" data-month="<?=pav_e($month)?>"
                 data-csrf="<?=pav_e(adm_csrf())?>">
          <div class="pav-oneclick-head">
            <div>
              <strong>✦ Corrigir todas as fichas com IA</strong>
              <p>Um único clique para agrupar fotografias por funcionário, reler as imagens,
                eliminar dias repetidos e consolidar somente o que estiver seguro.
                Domingos e feriados continuam destacados em vermelho.</p>
            </div>
            <form method="post" class="pav-oneclick-start-form">
              <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
              <input type="hidden" name="action" value="pavibem_oneclick_start">
              <input type="hidden" name="project_id" value="<?=$pid?>">
              <input type="hidden" name="month" value="<?=pav_e($month)?>">
              <button class="btn primary" type="submit">✦ IA corrigir todas com 1 clique</button>
            </form>
          </div>
          <p class="pav-oneclick-note">As fotos originais, os dias aprovados e os pagamentos não serão apagados.
            Datas ou funções ilegíveis, pessoas com PIX conflitante e informações divergentes ficam
            separadas no resumo. O processamento continua pelo worker central.</p>
          <div class="pav-oneclick-progress" id="pav-oneclick-progress" <?=$oneclick['total']===0?'hidden':''?>>
            <div class="pav-oneclick-stats">
              <span><strong id="pav-oc-total"><?=intval($oneclick['total'])?></strong> grupos</span>
              <span><strong id="pav-oc-done"><?=intval($oneclick['done'])?></strong> concluídos</span>
              <span><strong id="pav-oc-waiting"><?=intval($oneclick['queued']+$oneclick['processing'])?></strong> na fila</span>
              <span><strong id="pav-oc-review"><?=intval($oneclick['review'])?></strong> para conferir</span>
              <span><strong id="pav-oc-paused"><?=intval($oneclick['paused'])?></strong> suspensos</span>
              <span><strong id="pav-oc-new"><?=intval($oneclick['new_days'])?></strong> dias novos</span>
            </div>
            <div class="pav-oneclick-track"><div id="pav-oc-bar" style="width:<?=$oneclick['total']?intval(100*($oneclick['done']+$oneclick['review'])/$oneclick['total']):0?>%"></div></div>
            <p class="pav-oneclick-status-text" id="pav-oc-label">
              <?=$oneclick['paused']>0
                ?'Pausa de segurança: a IA não concluiu três grupos seguidos. Confira as causas antes de consumir mais chamadas.'
                :'Os grupos são analisados em sequência pelo worker central. Acompanhe o andamento aqui.'?>
            </p>
            <div id="pav-oc-diagnostics" class="pav-oc-diagnostics" <?=$oneclick['review']===0?'hidden':''?>>
              <strong>Por que os grupos não foram concluídos?</strong>
              <div id="pav-oc-diagnostic-items">
                <?php foreach($oneclick['diagnostics'] as $reason):?>
                  <p><b><?=intval($reason['count'])?> · <?=pav_e($reason['label'])?></b>
                    <small><?=pav_e($reason['example'])?></small>
                  </p>
                <?php endforeach;?>
              </div>
            </div>
            <div id="pav-oc-safety" class="pav-oc-safety" <?=$oneclick['paused']===0?'hidden':''?>>
              <strong>A fila de IA foi suspensa para evitar consumo sem resultados.</strong>
              <p>As fichas e as diárias já lançadas continuam intactas. Confira o diagnóstico acima.
                Você pode testar somente um grupo após corrigir a causa; se funcionar, o restante da fila será liberado automaticamente.</p>
              <form method="post">
                <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
                <input type="hidden" name="action" value="pavibem_oneclick_resume_test">
                <input type="hidden" name="project_id" value="<?=$pid?>">
                <input type="hidden" name="month" value="<?=pav_e($month)?>">
                <button class="btn" type="submit">Testar apenas 1 grupo e retomar se funcionar</button>
              </form>
            </div>
            <details class="pav-oneclick-issues" id="pav-oc-issues" <?=$oneclick['review']>0?'':'hidden'?>>
              <summary>Conferir somente exceções (<span id="pav-oc-review-num"><?=intval($oneclick['review'])?></span>)</summary>
              <div id="pav-oc-review-list">
                <?php foreach($oneclick['issues'] as $issue):?>
                <div class="pav-oc-issue">
                  <strong><?=pav_e($issue['name'])?></strong>
                  <span><?=pav_e($issue['reason'])?></span>
                  <?php if(!empty($issue['has_proposal'])):?>
                    <button class="btn ghost pav-oc-load" type="button"
                      data-job="<?=intval($issue['id'])?>">Conferir proposta da IA</button>
                  <?php elseif(!empty($issue['first_photo'])):?>
                    <a class="btn ghost" href="<?=pav_e(adm_url('pavibem',[
                        'project'=>$pid,'month'=>$month,'review'=>(int)$issue['first_photo']]))?>#pav-review">Conferir ficha #<?=intval($issue['first_photo'])?></a>
                  <?php endif;?>
                </div>
                <?php endforeach;?>
              </div>
            </details>
          </div>
        </section>
        <?php endif;?>
        <?php if(!$recoveryActive):?>
        <div class="pav-autopilot-control" id="pav-autopilot-control">
          <div class="pav-autopilot-top">
            <div>
              <span class="pav-auto-kicker">PAVIBEM · CONSOLIDAÇÃO AUTÔNOMA</span>
              <h3>IA lê, identifica o funcionário e reúne as diárias</h3>
              <p>Sem aprovar ficha por ficha. Datas novas entram uma vez, datas iguais não são repetidas e divergências ficam para sua conferência pelo resumo geral. Valores já pagos e fotos originais são preservados.</p>
            </div>
            <span class="pav-pilot-state <?=$autoEnabled?'pav-pilot-on':'pav-pilot-off'?>">
              <?=$autoEnabled?'AUTOMÁTICO ATIVO':'AUTOMÁTICO DESLIGADO'?>
            </span>
          </div>
          <div class="pav-autopilot-actions">
            <form method="post" onsubmit="return confirm('<?=$autoEnabled?'Desativar a consolidação automática desta obra? Fichas já consolidadas continuarão preservadas.':'Ativar a consolidação automática para esta obra? A IA poderá criar cadastros e lançar somente datas novas sem aprovação individual; conflitos e leituras incertas ficarão sinalizados no resumo.'?>');">
              <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
              <input type="hidden" name="action" value="pavibem_auto_toggle">
              <input type="hidden" name="project_id" value="<?=$pid?>">
              <input type="hidden" name="month" value="<?=pav_e($month)?>">
              <input type="hidden" name="auto_enabled" value="<?=$autoEnabled?0:1?>">
              <button class="btn <?=$autoEnabled?'ghost':'primary'?>" type="submit">
                <?=$autoEnabled?'Desativar modo automático':'Ativar consolidação automática'?>
              </button>
            </form>
            <?php if($autoEnabled):?>
            <form method="post">
              <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
              <input type="hidden" name="action" value="pavibem_auto_run">
              <input type="hidden" name="project_id" value="<?=$pid?>">
              <input type="hidden" name="month" value="<?=pav_e($month)?>">
              <button class="btn" type="submit">Reprocessar pendentes e alertas agora</button>
            </form>
            <?php endif;?>
          </div>
          <div class="pav-autopilot-metrics">
            <span><strong><?=$autoProcessed?></strong> aprovadas/descartadas</span>
            <span><strong><?=intval($importPending)?></strong> ainda pendentes</span>
            <span><strong><?=count($autoWarnings)?></strong> com alertas</span>
          </div>
          <?php if($autoWarnings):?>
            <p class="pav-auto-note"><strong>Datas de outubro aparecendo como inválidas?</strong> Na seção “Obra e competência”, abra “Configurar datas reais da obra” e confira o intervalo efetivamente trabalhado. O mês de envio das fichas não altera as datas do serviço. Após salvar, o sistema tentará novamente as pendentes.</p>
            <details class="pav-auto-alerts">
              <summary>Conferir <?=count($autoWarnings)?> alerta(s) de consolidação · <?=$autoPending?> ficha(s) ainda dependem de decisão</summary>
              <div class="pav-auto-alert-list">
                <?php foreach(array_slice($autoWarnings,0,80) as $alert):?>
                  <div>
                    <strong>Ficha #<?=intval($alert['id'])?> · <?=pav_e((string)$alert['status'])?></strong>
                    <span><?=pav_e((string)$alert['ai_error'])?></span>
                  </div>
                <?php endforeach;?>
              </div>
            </details>
          <?php endif;?>
        </div>
        <?php endif;?>
        <p class="pav-muted">Envie todas as fichas: os arquivos idênticos já são ignorados no upload. Com o modo automático ativado, a IA faz a leitura e consolidação. O fechamento continua exigindo que eventuais fichas incertas sejam resolvidas.</p>

        <section class="pav-auto-test" id="pav-auto-test" aria-label="Teste automático de consolidação">
          <div class="pav-auto-test-header">
            <div>
              <span class="pav-auto-kicker">CONFERÊNCIA AUTOMÁTICA · SEM GRAVAR DADOS</span>
              <h3>Teste automático de consolidação</h3>
              <p>Compare todas as fichas analisadas com os funcionários cadastrados, por nome completo, função, datas e horas extras. A simulação não altera nenhum lançamento.</p>
            </div>
            <form method="get" action="">
              <input type="hidden" name="page" value="pavibem">
              <input type="hidden" name="project" value="<?=$pid?>">
              <input type="hidden" name="month" value="<?=pav_e($month)?>">
              <input type="hidden" name="auto_test" value="1">
              <button class="btn primary" type="submit">Simular consolidação</button>
            </form>
          </div>
          <?php if($autoTest):
            $sum=$autoTest['summary'];?>
            <div class="pav-auto-summary">
              <div><small>Fichas analisadas</small><strong><?=intval($sum['analyzed'])?></strong></div>
              <div><small>Aptas a consolidar</small><strong><?=intval($sum['ready'])?></strong></div>
              <div><small>Dias novos</small><strong><?=intval($sum['new_days'])?></strong></div>
              <div><small>Datas já existentes</small><strong><?=intval($sum['repeated_days'])?></strong></div>
              <div><small>Precisam conferir</small><strong><?=intval($sum['review'])?></strong></div>
            </div>
            <div class="pav-scroll">
              <table class="pav-table pav-auto-result">
                <thead><tr><th>Ficha</th><th>Funcionário identificado</th><th>Novos</th><th>Repetidos</th><th>Resultado</th></tr></thead>
                <tbody>
                  <?php foreach($autoTest['items'] as $item):?>
                    <tr>
                      <td><strong>#<?=intval($item['id'])?></strong></td>
                      <td><?=pav_e($item['name'])?>
                        <?php if($item['worker_id']):?><small>Cadastro #<?=intval($item['worker_id'])?> · <?=pav_e($item['worker_name'])?></small><?php endif;?>
                      </td>
                      <td><?=intval($item['new_days'])?></td>
                      <td><?=intval($item['repeated_days'])?></td>
                      <td>
                        <?php if($item['status']==='ready_new'):?>
                          <strong class="pav-auto-ready">Apta a consolidar</strong>
                        <?php elseif($item['status']==='ready_repeat'):?>
                          <strong class="pav-auto-ready">Ficha totalmente repetida</strong>
                        <?php else:?>
                          <strong class="pav-auto-review">Conferir manualmente</strong>
                        <?php endif;?>
                        <small><?=pav_e($item['reason'])?></small>
                      </td>
                    </tr>
                  <?php endforeach;?>
                  <?php if(!$autoTest['items']):?><tr><td colspan="5">Não há fichas analisadas aguardando aprovação neste lote.</td></tr><?php endif;?>
                </tbody>
              </table>
            </div>
            <?php if(!$closed && $sum['ready']>0):?>
              <form method="post" class="pav-auto-submit"
                onsubmit="return confirm('Deseja consolidar as fichas aptas, até 25 por execução? Serão incluídos apenas dias novos, e fichas totalmente repetidas serão marcadas como descartadas. As divergências continuarão para conferência.');">
                <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
                <input type="hidden" name="action" value="pavibem_auto_consolidate">
                <input type="hidden" name="project_id" value="<?=$pid?>">
                <input type="hidden" name="month" value="<?=pav_e($month)?>">
                <input type="hidden" name="auto_confirm" value="CONSOLIDAR_SEGUROS">
                <button class="btn primary" type="submit">Consolidar fichas seguras (até 25 por vez)</button>
                <span class="pav-muted">O servidor verifica novamente cada ficha. Nenhuma data existente será sobrescrita.</span>
              </form>
            <?php elseif($closed):?>
              <p class="pav-auto-note">Esta competência está fechada: o teste continua disponível, mas a consolidação está bloqueada.</p>
            <?php endif;?>
            <p class="pav-auto-note">Casos com nomes ambíguos, informações divergentes ou sem cadastro principal permanecem em revisão. Nenhum arquivo original é apagado.</p>
          <?php endif;?>
        </section>

        <section class="pav-person-groups" id="pav-person-groups" aria-label="Resumo de fichas agrupadas">
          <div class="pav-person-head">
            <div>
              <strong>Fichas agrupadas por funcionário</strong>
              <p>O mesmo nome em várias fotografias é normal. Datas consolidadas não são somadas duas vezes para o mesmo cadastro; fichas concluídas ficam no histórico. Identidades conflitantes seguem sinalizadas.</p>
            </div>
            <span class="pav-person-count"><?=intval($personDuplicates['total'])?> funcionário(s) com múltiplas fichas</span>
          </div>
          <div class="pav-person-metrics">
            <span><strong><?=intval($personDuplicates['pending_people'])?></strong> pessoa(s) ainda com fichas pendentes</span>
            <span><strong><?=intval($personDuplicates['completed_people'])?></strong> pessoa(s) com fichas concluídas</span>
            <span><strong><?=intval($personDuplicates['needs_attention'])?></strong> possível(is) divergência(s) de identidade</span>
          </div>
          <?php if($personDuplicates['total'] || $oneclick['total']):?>
            <div class="pav-group-actions" id="pav-group-actions"
                 data-project="<?=$pid?>" data-month="<?=pav_e($month)?>"
                 data-csrf="<?=pav_e(adm_csrf())?>"
                 data-holidays="<?=pav_e(json_encode(array_reduce($specialDays,
                     static function(array $carry,array $item):array{
                       if(str_starts_with($item['label'],'Feriado nacional:'))
                         $carry[$item['date']]=$item['label'];
                       return $carry;
                     },[]),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))?>">
              <label>Funcionário com imagens repetidas
                <select id="pav-group-picker">
                  <option value="">Escolha um funcionário...</option>
                  <?php foreach($personDuplicates['groups'] as $person):?>
                    <option value="<?=pav_e($person['key'])?>" <?=$person['needs_attention']?'disabled':''?>>
                      <?=pav_e($person['name'])?> · <?=intval($person['sheet_count'])?> foto(s)
                      <?=$person['needs_attention']?' · Identidade divergente':''?>
                    </option>
                  <?php endforeach;?>
                </select>
              </label>
              <button class="btn primary" id="pav-group-analyze" type="button">
                <span class="pav-group-button-icon">✦</span> Agrupar imagens e reanalisar com IA
              </button>
            </div>
            <p class="pav-muted">A IA compara até 6 fotos por execução, reúne os dias numa tabela única e destaca domingos/feriados em vermelho. Confira a proposta antes de salvar. Os originais continuam guardados.</p>
            <div class="pav-group-feedback" id="pav-group-feedback" role="status" aria-live="polite" hidden></div>
            <section class="pav-group-preview" id="pav-group-preview" hidden>
              <h3>Consolidação das fotografias</h3>
              <div class="pav-group-images" id="pav-group-images"></div>
              <p id="pav-group-summary"></p>
              <div class="pav-group-warnings" id="pav-group-warnings" hidden>
                <strong>Diferenças e observações da IA</strong>
                <ul id="pav-group-warning-list"></ul>
              </div>
              <form method="post" class="pav-group-save-form" id="pav-group-save-form">
                <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
                <input type="hidden" name="action" value="pavibem_group_save">
                <input type="hidden" name="project_id" value="<?=$pid?>">
                <input type="hidden" name="month" value="<?=pav_e($month)?>">
                <input type="hidden" name="group_key" id="pav-group-key" value="">
                <input type="hidden" name="group_confirm" value="CONFERI">
                <input type="hidden" name="group_conflicts" id="pav-group-conflicts" value="0">
                <input type="hidden" name="group_warnings_count" id="pav-group-warnings-count" value="0">
                <input type="hidden" name="oneclick_job_id" id="pav-oneclick-job-id" value="0">
                <div id="pav-group-source-inputs"></div>
                <div class="pav-scroll">
                  <table class="pav-table pav-group-table">
                    <thead><tr><th>Data trabalhada</th><th>Tipo</th><th>Fração</th><th>Horas extras</th><th>Observação</th><th>Fotos de origem</th><th>Ação</th></tr></thead>
                    <tbody id="pav-group-days"></tbody>
                  </table>
                </div>
                <div class="pav-group-save-controls">
                  <button type="button" class="btn ghost" id="pav-group-add-day">+ Adicionar dia</button>
                  <label id="pav-group-confirm-conflicts-label" hidden>
                    <input type="checkbox" name="confirm_conflicts" value="1" id="pav-group-confirm-conflicts">
                    Conferi os avisos e as divergências das fotografias e ajustei o necessário
                  </label>
                  <button type="submit" class="btn primary">Conferir e salvar dias sem duplicar</button>
                </div>
                <p class="pav-muted">Salvar inclui somente datas novas. Se alguma data já tiver presença ou horas diferentes no cadastro, nenhum lançamento existente será sobrescrito.</p>
              </form>
            </section>
            <?php if($personDuplicates['total']):?>
            <details class="pav-person-details">
              <summary>Ver histórico agrupado por pessoa (<?=intval($personDuplicates['total'])?>)</summary>
              <div class="pav-person-items">
              <?php foreach($personDuplicates['groups'] as $person):?>
                <details class="pav-person-entry">
                  <summary>
                    <strong><?=pav_e($person['name'])?></strong>
                    <span><?=intval($person['sheet_count'])?> ficha(s)</span>
                    <?php if($person['pending_count']):?>
                      <span class="pav-person-pending"><?=intval($person['pending_count'])?> pendente(s)</span>
                    <?php else:?>
                      <span class="pav-person-done">Consolidadas/descartadas</span>
                    <?php endif;?>
                    <?php if($person['needs_attention']):?>
                      <span class="pav-person-warning">Verificar identidade</span>
                    <?php endif;?>
                  </summary>
                  <div class="pav-person-content">
                    <p>Fichas vinculadas a este nome: <?=pav_e(implode(', ',array_map(
                      static fn(int $id):string=>'#'.$id,(array)$person['sheet_ids'])))?>.</p>
                    <p><?=intval($person['approved'])?> aprovada(s) ·
                       <?=intval($person['discarded'])?> descartada(s) ·
                       <?=intval($person['pending_count'])?> ainda analisada(s)/pendente(s).</p>
                    <?php if($person['pending_count']):?>
                      <div class="pav-person-links">
                        <?php foreach($person['pending_ids'] as $pendingId):?>
                          <a href="<?=pav_e(adm_url('pavibem',['project'=>$pid,'month'=>$month,'review'=>(int)$pendingId]))?>#pav-review">Conferir ficha #<?=intval($pendingId)?></a>
                        <?php endforeach;?>
                      </div>
                    <?php endif;?>
                    <?php if($person['needs_attention']):?>
                      <p class="pav-person-alert-text">Há mais de um cadastro com o nome, ou contatos/identidade divergentes. Essas fichas não devem ser unidas apenas pelo nome.</p>
                    <?php endif;?>
                  </div>
                </details>
              <?php endforeach;?>
              </div>
            </details>
            <?php endif;?>
          <?php else:?>
            <p class="pav-muted">Ainda não há funcionários com várias fichas identificadas neste lote.</p>
          <?php endif;?>
        </section>

        <?php if(!$recoveryActive):?>
        <details class="pav-dupe-triage pav-dupe-advanced" aria-label="Triagem de duplicidades" <?=!$autoEnabled?'open':''?>>
          <summary>Ferramentas avançadas: <?=count($verifiedDuplicates)?> repetição(ões) confirmada(s) ainda analisadas</summary>
          <div class="pav-dupe-heading">
            <div>
              <strong>Triagem inteligente de fichas repetidas</strong>
              <p>Compara os dados já lidos pela IA com dias e funcionários aprovados. Repetições completas podem ser descartadas em lote; divergências continuam para conferência.</p>
            </div>
            <span class="pav-dupe-counter"><?=count($verifiedDuplicates)?> repetição(ões) confirmada(s)</span>
          </div>
          <?php if($verifiedDuplicates):?>
            <div class="pav-scroll">
              <table class="pav-table pav-dupe-table">
                <thead><tr><th>Ficha que será descartada</th><th>Original preservada</th><th>Conferência</th></tr></thead>
                <tbody>
                <?php foreach($verifiedDuplicates as $duplicateId=>$match):?>
                  <tr>
                    <td><strong>Ficha #<?=intval($duplicateId)?></strong>
                      <small><?=pav_e($match['name'])?></small></td>
                    <td><strong>Ficha #<?=intval($match['source_import_id'])?></strong>
                      <small>Já aprovada · funcionário #<?=intval($match['worker_id'])?></small></td>
                    <td><strong><?=intval($match['days'])?> dia(s) conferidos</strong>
                      <small>Mesmas datas, função e horas; nenhum dia novo identificado</small></td>
                  </tr>
                <?php endforeach;?>
                </tbody>
              </table>
            </div>
            <?php if(!$closed):?>
              <form method="post" class="pav-dupe-action"
                onsubmit="return confirm('Descartar apenas as fichas analisadas cujos dias já estão integralmente aprovados? As originais, seus lançamentos e as imagens privadas serão preservados. Fichas com dúvidas continuarão para revisão.');">
                <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
                <input type="hidden" name="action" value="pavibem_discard_verified">
                <input type="hidden" name="project_id" value="<?=$pid?>">
                <input type="hidden" name="month" value="<?=pav_e($month)?>">
                <input type="hidden" name="confirm_verified" value="DESCARTAR_REPETIDAS">
                <button class="btn primary" type="submit">Descartar <?=count($verifiedDuplicates)?> repetição(ões) confirmada(s)</button>
              </form>
            <?php endif;?>
          <?php else:?>
            <p class="pav-muted">Nenhuma repetição integral confirmada entre as fichas analisadas. Arquivos idênticos já são ignorados no upload; correspondências parciais permanecem para revisão.</p>
          <?php endif;?>
          <?php if(!$autoEnabled && $dupSummary['count']>count($verifiedDuplicates)):?>
            <p class="pav-dupe-attention">Há outras <?=intval($dupSummary['count']-count($verifiedDuplicates))?> ficha(s) com possíveis correspondências. Elas não serão descartadas automaticamente porque podem conter novos dias ou informações diferentes.</p>
          <?php endif;?>
        </details>
        <?php endif;?>
        <?php if($imports && !$closed && !$recoveryActive):?>
        <form method="post" class="pav-reset-form"
          onsubmit="return confirm('ATENÇÃO: arquivar as fichas desta obra/competência e remover os dias lançados por essas fichas? Os cadastros e pagamentos serão preservados. Os arquivos originais ficarão guardados em área privada. Deseja reiniciar o lote?')">
          <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
          <input type="hidden" name="action" value="pavibem_reset_sheets">
          <input type="hidden" name="project_id" value="<?=$pid?>">
          <input type="hidden" name="month" value="<?=pav_e($month)?>">
          <input type="hidden" name="confirm_reset" value="REINICIAR_FICHAS">
          <span class="pav-muted">Reinicie apenas as fichas deste lote. Os dados financeiros e funcionários continuam preservados.</span>
          <button type="submit" class="btn ghost pav-reset-button">Arquivar fichas deste lote e recomeçar upload</button>
        </form>
        <?php endif;?>
        <form method="post" enctype="multipart/form-data" id="pav-upload-form" class="pav-upload-form"
          data-project="<?=$pid?>" data-month="<?=pav_e($month)?>" data-csrf="<?=pav_e(adm_csrf())?>">
          <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
          <input type="hidden" name="action" value="pavibem_upload">
          <input type="hidden" name="project_id" value="<?=$pid?>">
          <input type="hidden" name="month" value="<?=pav_e($month)?>">
          <label>Selecionar todas as fichas JPG, PNG ou PDF
            <input type="file" name="sheets[]" id="pav-upload-files" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" multiple required>
          </label>
          <button class="btn primary" id="pav-upload-button" type="submit">Enviar e analisar todas com IA</button>
        </form>
        <div class="pav-batch-monitor" id="pav-batch-monitor" aria-live="polite"
          data-project="<?=$pid?>" data-month="<?=pav_e($month)?>" data-csrf="<?=pav_e(adm_csrf())?>">
          <div class="pav-batch-track"><span>Envio das fichas</span><strong id="pav-upload-label">Selecione os arquivos</strong></div>
          <progress id="pav-upload-bar" max="100" value="0"></progress>
          <div class="pav-batch-track"><span>Leitura pela IA</span><strong id="pav-analysis-label">Aguardando arquivos</strong></div>
          <progress id="pav-analysis-bar" max="100" value="0"></progress>
          <p class="pav-muted" id="pav-batch-detail">As fichas enviadas ficam armazenadas, mesmo se você sair da página. O Worker continua a análise e permite retomar as tentativas.</p>
        </div>
        <?php if($imports):?>
          <div class="pav-import-actions">
            <button type="button" class="btn" id="pav-analyze-all" data-project="<?=$pid?>" data-month="<?=pav_e($month)?>" data-csrf="<?=pav_e(adm_csrf())?>">Processar fichas ainda na fila</button>
            <span id="pav-ai-progress" aria-live="polite">Aguardando início.</span>
          </div>
          <details class="pav-technical-archive pav-technical-sheet-history">
            <summary>Histórico técnico das <?=count($imports)?> fotografias, mensagens de IA e descarte individual</summary>
          <div class="pav-import-filters">
            <label class="pav-import-filter">Localizar ficha por número, nome ou status
              <input id="pav-import-search" type="search" placeholder="Ex.: 107, José Francisco ou Aprovada" autocomplete="off">
            </label>
            <label class="pav-history-toggle">
              <input type="checkbox" id="pav-show-history">
              Mostrar fichas concluídas (<?=intval($finishedImports)?>)
            </label>
          </div>
          <div class="pav-scroll"><table class="pav-table pav-imports-table" id="pav-imports"><thead><tr><th>Ficha #</th><th>Arquivo</th><th>Leitura</th><th>Funcionário / duplicidade</th><th>Ações</th></tr></thead><tbody>
          <?php foreach($imports as $item):
            $data=json_decode((string)($item['ai_json']??''),true)?:[];
            $status=(string)$item['status'];?>
            <tr data-pav-import-row data-pav-import-status="<?=pav_e($status)?>" <?=in_array($status,['approved','discarded'],true)?'hidden':''?>>
                <td><strong class="pav-ficha-id">#<?=intval($item['id'])?></strong></td>
                <td><?=pav_e($item['original_name'])?><small><?=pav_e(date('d/m/Y H:i',strtotime($item['created_at'])))?></small></td>
                <td><span class="pav-status"><?=$status==='analyzed'?'Revisar':($status==='approved'?'Aprovada':($status==='uploaded'?'Aguardando IA':($status==='processing'?'IA analisando':($status==='discarded'?'Descartada':'Falha da IA'))))?></span>
                   <?php if(!empty($item['ai_error'])):?><small><?=pav_e($item['ai_error'])?></small><?php endif;?></td>
                <td><?=pav_e($data['name']??'Aguardando leitura')?>
                  <?php $rowDuplicates=(array)($dupSummary['by_import'][(int)$item['id']]??[]);
                    // No automático, escondemos nomes iguais já agrupados,
                    // mas mantemos alerta se PIX/telefone coincide com OUTRO nome.
                    $differentIdentity=array_values(array_filter($rowDuplicates,
                      static fn(array $m):bool=>
                        (in_array('Mesma chave Pix',(array)$m['reasons'],true) ||
                         in_array('Mesmo telefone',(array)$m['reasons'],true)) &&
                        !in_array('Nome igual',(array)$m['reasons'],true)));
                    if($status==='analyzed' && $rowDuplicates && (!$autoEnabled || $differentIdentity)):
                      $top=$autoEnabled?$differentIdentity[0]:$rowDuplicates[0]; ?>
                    <small class="pav-dup-indicator" title="<?=pav_e(implode(' · ',(array)$top['reasons']))?>">⚠ Possível duplicidade: <?=pav_e((string)$top['label'])?>
                      <?php if((int)$top['overlap_count']>0):?> · <?=intval($top['overlap_count'])?> data(s) coincidente(s)<?php endif;?>
                    </small>
                  <?php endif;?></td>
                <td class="pav-actions">
                  <?php if($status==='analyzed'):?><a class="btn" href="<?=pav_e(adm_url('pavibem',['project'=>$pid,'month'=>$month,'review'=>(int)$item['id']]))?>#pav-review">Conferir</a><?php endif;?>
                  <?php if(in_array($status,['uploaded','error'],true)):?>
                  <form method="post"><input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>"><input type="hidden" name="action" value="pavibem_analyze"><input type="hidden" name="import_id" value="<?=$item['id']?>"><button class="btn" type="submit">Analisar</button></form><?php endif;?>
                  <?php if(in_array($status,['analyzed','uploaded','error'],true)):?>
                  <form method="post" onsubmit="return confirm('Descartar a ficha #<?=intval($item['id'])?>? Confirme antes que ela não possui datas ou horas extras exclusivas. O arquivo original continuará guardado.')">
                    <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
                    <input type="hidden" name="action" value="pavibem_discard">
                    <input type="hidden" name="project_id" value="<?=$pid?>">
                    <input type="hidden" name="month" value="<?=pav_e($month)?>">
                    <input type="hidden" name="import_id" value="<?=intval($item['id'])?>">
                    <button class="btn ghost pav-discard-visible" type="submit">Descartar #<?=intval($item['id'])?></button>
                  </form>
                  <?php elseif($status==='approved'):?>
                    <small class="pav-muted">Já aprovada: dias registrados; não pode descartar diretamente.</small>
                  <?php elseif($status==='processing'):?>
                    <small class="pav-muted">Em análise: aguarde a conclusão.</small>
                  <?php endif;?>
                </td></tr>
          <?php endforeach;?></tbody></table></div>
          </details>
        <?php endif;?>
      </section>

      <?php if($review && $review['status']==='analyzed'):
        $ai=json_decode((string)$review['ai_json'],true)?:[];
        $aiDays=(array)($ai['days']??[]);
        $reviewDuplicates=(array)($dupSummary['by_import'][(int)$review['id']]??[]);
      ?>
      <section class="pav-panel" id="pav-review">
        <div class="pav-panel-header"><h2>Conferir ficha #<?=$review['id']?></h2><span class="pav-pill pav-amber">RASCUNHO IA — NÃO LANÇADO</span></div>
        <div class="pav-review-grid">
          <div class="pav-document">
            <?php if(str_starts_with((string)$review['mime_type'],'image/')):?>
              <img src="/admin/pavibem-file.php?id=<?=$review['id']?>" alt="Ficha original para conferência">
            <?php else:?>
              <iframe title="Ficha original em PDF" src="/admin/pavibem-file.php?id=<?=$review['id']?>"></iframe>
            <?php endif;?>
          </div>
          <div>
            <p class="pav-muted">Confira os dados com a imagem original. Datas ambíguas precisam ser corrigidas em AAAA-MM-DD. Nenhum campo do funcionário é obrigatório.</p>
            <?php if(!empty($ai['uncertainties'])):?>
              <div class="pav-warning"><strong>Dúvidas sinalizadas pela IA</strong>
                <?php foreach($ai['uncertainties'] as $d):?><p>• <?=pav_e($d)?></p><?php endforeach;?>
              </div>
            <?php endif;?>
            <p class="pav-muted">Total manuscrito: <?=pav_e((string)($ai['reported_total']??'não identificado'))?> · Diárias manuscritas: <?=pav_e((string)($ai['reported_days']??'não identificadas'))?>. Estes valores NÃO entram automaticamente no cálculo.</p>
            <?php if($reviewDuplicates):?>
              <details class="pav-dup-review" <?=!$autoEnabled?'open':''?>>
                <summary>Comparação detalhada de fichas deste funcionário (<?=count($reviewDuplicates)?> correspondência(s))</summary>
                <p>Compare os números e as datas antes de decidir qual ficha manter. Fichas com dias diferentes precisam ser conferidas. As originais permanecem armazenadas.</p>
                <div class="pav-dup-list">
                  <?php foreach($reviewDuplicates as $match): ?>
                    <div class="pav-dup-item">
                      <span><?=pav_e((string)$match['label'])?>
                        <small><?=pav_e(implode(' · ',(array)$match['reasons']))?></small>
                        <?php if((int)$match['overlap_count']>0):?><small class="pav-dup-red">Datas coincidentes: <?=pav_e(implode(', ',(array)$match['overlapping_dates']))?></small><?php endif;?>
                      </span>
                      <?php if($match['kind']==='sheet'&&$match['status']==='analyzed'):?>
                        <div class="pav-dup-inline-actions">
                          <a class="btn ghost" href="<?=pav_e(adm_url('pavibem',['project'=>$pid,'month'=>$month,'review'=>(int)$match['id']]))?>#pav-review">Conferir #<?=intval($match['id'])?></a>
                          <?php
                            $relative=pav_import((int)$match['id']);
                            $relativeAI=json_decode((string)($relative['ai_json']??''),true)?:[];
                            $canQuickDiscard=pav_dup_confirm_same_days($ai,$relativeAI);
                          ?>
                          <?php if($canQuickDiscard && !$closed):?>
                          <form method="post"
                            onsubmit="return confirm('A ficha #<?=intval($match['id'])?> possui somente dias já presentes na ficha #<?=intval($review['id'])?>. Descartar a repetida e manter a #<?=intval($review['id'])?>?');">
                            <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
                            <input type="hidden" name="action" value="pavibem_discard_matching">
                            <input type="hidden" name="project_id" value="<?=$pid?>">
                            <input type="hidden" name="month" value="<?=pav_e($month)?>">
                            <input type="hidden" name="import_id" value="<?=intval($match['id'])?>">
                            <input type="hidden" name="return_review" value="<?=intval($review['id'])?>">
                            <button class="btn ghost pav-discard-visible" type="submit">Descartar #<?=intval($match['id'])?></button>
                          </form>
                          <?php else:?>
                            <small class="pav-dup-red">Não liberado para descarte rápido: confira dias, horas ou dados diferentes.</small>
                          <?php endif;?>
                        </div>
                      <?php elseif($match['kind']==='sheet'):?>
                        <div class="pav-dup-inline-actions">
                          <span class="pav-muted">Ficha #<?=intval($match['id'])?> já aprovada — não pode descartar diretamente.</span>
                          <a class="btn ghost" href="/admin/pavibem-file.php?id=<?=intval($match['id'])?>" target="_blank" rel="noopener">Consultar original #<?=intval($match['id'])?></a>
                        </div>
                      <?php else: ?>
                        <a class="btn ghost" href="<?=pav_e(adm_url('pavibem',['project'=>$pid,'month'=>$month,'worker'=>(int)$match['id']]))?>#pav-worker-tools">Ver funcionário #<?=intval($match['id'])?></a>
                      <?php endif;?>
                    </div>
                  <?php endforeach;?>
                </div>
              </details>
            <?php endif;?>
            <form method="post" class="pav-review-form">
              <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
              <input type="hidden" name="action" value="pavibem_approve">
              <input type="hidden" name="import_id" value="<?=$review['id']?>">
              <label>Funcionário / consolidação de fichas<select name="worker_id">
                <option value="0">Automático pelo nome completo (recomendado)</option>
                <?php foreach($workers as $w):?><option value="<?=$w['id']?>"><?=pav_e($w['name']?:'Funcionário #'.$w['id'])?> (#<?=$w['id']?>)</option><?php endforeach;?>
              </select></label>
              <p class="pav-muted">O sistema localiza o cadastro pelo nome completo, adiciona somente as datas ainda não registradas e ignora datas idênticas. Se uma data já existir com outras horas extras, a aprovação é interrompida para você conferir. Nenhuma diária aprovada é substituída.</p>
              <div class="pav-form-grid">
                <label>Nome completo<input name="name" value="<?=pav_e($ai['name']??'')?>"></label>
                <label>Função<input name="role_name" list="pav-role-options" data-pav-role value="<?=pav_e($ai['role_name']??'')?>"></label>
                <label>Telefone<input name="phone" value="<?=pav_e($ai['phone']??'')?>"></label>
                <label>Chave Pix<input name="pix" value="<?=pav_e($ai['pix']??'')?>"></label>
                <label>Valor da diária (R$)<input name="daily_rate" value="<?=pav_e($ai['daily_rate']??'')?>"></label>
                <label>Notas da ficha<input name="notes" value="<?=pav_e($ai['notes']??'')?>"></label>
              </div>
              <p class="pav-muted">Confira cada data na foto. Datas em vermelho representam domingo ou feriado, mas não comprovam presença. O adicional só é calculado se o dia for aprovado como trabalhado. Para as quatro funções tabeladas, a hora extra será calculada automaticamente com +20% sobre a hora-base, mesmo que a ficha manuscrita traga outro valor.</p>
              <div class="pav-ai-review-toolbar" id="pav-ai-review-toolbar"
                   data-import-id="<?=intval($review['id'])?>"
                   data-project-id="<?=$pid?>"
                   data-month="<?=pav_e($month)?>"
                   data-csrf="<?=pav_e(adm_csrf())?>">
                <div>
                  <strong>Correção da própria ficha com IA</strong>
                  <p>Reconstrói a tabela a partir da fotografia original, sem confiar nas datas preenchidas anteriormente. Substitui linhas sem data por uma proposta quando a imagem permitir. Nada é lançado até você salvar.</p>
                </div>
                <button type="button" class="btn primary" id="pav-ai-suggest">IA reler a foto e preencher corretamente</button>
              </div>
              <section id="pav-ai-review-result" class="pav-ai-review-result" aria-live="polite" hidden>
                <strong id="pav-ai-review-title">Sugestões de correção</strong>
                <p id="pav-ai-review-summary"></p>
                <ul id="pav-ai-review-warnings"></ul>
                <p><strong>Ainda não foi salvo.</strong> A IA preencheu uma proposta na tabela; confira as dúvidas e clique em “Conferir e salvar ficha sem duplicar”.</p>
              </section>
              <div class="pav-scroll"><table class="pav-table pav-edit-days"
                data-period-start="<?=pav_e($start)?>" data-period-end="<?=pav_e($end)?>"
                data-holidays="<?=pav_e(json_encode(array_reduce($specialDays,static function(array $carry,array $item):array{
                   if(str_starts_with($item['label'],'Feriado nacional:'))$carry[$item['date']]=$item['label'];
                   return $carry;
                },[]),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))?>">
                <thead><tr><th>Data AAAA-MM-DD</th><th>Tipo</th><th>Fração</th><th>H. extras</th><th>R$/hora</th><th>Observação</th><th>Revisão</th></tr></thead><tbody>
                <?php foreach($aiDays as $d):
                    $iso=trim((string)($d['date']??''));
                    $rawType=(string)($d['day_type']??'normal');
                    $dayMeta=pav_day_meta($iso,$rawType);
                    $selectedType=$rawType==='absence'?'absence':
                      ($dayMeta['holiday']?'holiday':($dayMeta['sunday']?'sunday':$rawType));
                ?>
                  <tr class="<?=trim($iso)===''?'pav-review-missing-date':($dayMeta['premium']?'pav-premium-row':'')?>">
                    <td><input name="day_date[]" value="<?=pav_e($iso)?>" placeholder="Data não identificada" title="Este campo não possui data confirmada; use a releitura da IA para preencher">
                      <small class="pav-date-badge <?=($dayMeta['premium']?'pav-red-text':(!$dayMeta['valid']?'pav-amber':''))?>">
                        <?=pav_e($iso===''?'DATA NÃO IDENTIFICADA · RELEITURA IA':$dayMeta['label'])?>
                      </small>
                    </td>
                    <td><select name="day_type[]">
                      <?php foreach(['normal'=>'Normal','sunday'=>'Domingo (+100%)','holiday'=>'Feriado (+100%)','absence'=>'Falta'] as $key=>$label):?>
                        <option value="<?=$key?>" <?=$selectedType===$key?'selected':''?>><?=$label?></option>
                      <?php endforeach;?></select></td>
                    <td><input name="day_fraction[]" value="<?=pav_e($d['fraction']??1)?>"></td>
                    <td><input name="day_extra_hours[]" value="<?=pav_e($d['extra_hours']??0)?>"></td>
                    <td><input name="day_extra_rate[]" value="<?=pav_e($d['extra_hour_rate']??'')?>"></td>
                    <td><input name="day_note[]" value="<?=pav_e($d['note']??'')?>"></td>
                    <td><button class="btn ghost pav-remove-review-day" type="button" title="Remover somente esta linha da proposta">Remover linha</button></td>
                  </tr>
                <?php endforeach;?></tbody>
              </table></div>
              <button type="button" class="btn ghost pav-add-review-day" id="pav-add-review-day">Adicionar dia manualmente</button>
              <p id="pav-review-duplicate-notice" class="pav-warning" role="alert" hidden></p>
              <label class="pav-dup-confirm">
                <input type="checkbox" name="confirm_separate_person" value="1">
                Caso eu esteja criando um novo funcionário, confirmo que é uma pessoa diferente apesar dos dados semelhantes. Não autoriza substituir outro funcionário nem repetir datas já registradas.
              </label>
              <button class="btn primary" type="submit">Conferir e salvar ficha sem duplicar</button>
            </form>
          </div>
        </div>
      </section>
      <?php endif;?>

      <section class="pav-panel">
        <div class="pav-panel-header"><h2>Funcionários por função</h2><span class="pav-muted">Ordem alfabética dentro de cada função · campos opcionais</span></div>
        <datalist id="pav-role-options"><option value="Ajudante"><option value="Encarregado"><option value="Pedreiro"><option value="Pintor"></datalist>
        <div class="pav-role-rates">
          <?php foreach(['Ajudante','Encarregado','Pedreiro','Pintor'] as $roleLabel):
            $default=pav_role_defaults($roleLabel);?>
            <span><strong><?=pav_e($roleLabel)?></strong> · diária <?=pav_e(pav_money($default['daily_rate']))?>
              · hora extra <?=pav_e(pav_money($default['extra_hour']))?> (+20%)</span>
          <?php endforeach;?>
        </div>
        <details class="pav-form-drawer" <?=$worker?'open':''?>>
          <summary>+ <?=$worker?'Editar funcionário #'.$workerId:'Cadastrar funcionário manualmente'?></summary>
          <form method="post" class="pav-form-grid">
            <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
            <input type="hidden" name="action" value="pavibem_worker_save">
            <input type="hidden" name="worker_id" value="<?=$workerId?>">
            <input type="hidden" name="project_id" value="<?=$pid?>">
            <input type="hidden" name="month" value="<?=pav_e($month)?>">
            <label>Nome<input name="name" value="<?=pav_e($worker['name']??'')?>"></label>
            <label>Função<input name="role_name" list="pav-role-options" data-pav-role value="<?=pav_e($worker['role_name']??'')?>"></label>
            <label>Telefone<input name="phone" value="<?=pav_e($worker['phone']??'')?>"></label>
            <label>Pix<input name="pix" value="<?=pav_e($worker['pix']??'')?>"></label>
            <label>Diária (R$)<input name="daily_rate" value="<?=pav_e($worker['daily_rate']??'')?>" inputmode="decimal"></label>
            <label>Observações<input name="notes" value="<?=pav_e($worker['notes']??'')?>"></label>
            <label class="pav-dup-confirm"><input type="checkbox" name="confirm_separate_person" value="1">
              Conferi e confirmo que este é outro funcionário, mesmo se houver nome, telefone ou Pix semelhante.
            </label>
            <button class="btn primary">Salvar funcionário</button>
          </form>
        </details>
        <input id="pav-search" type="search" placeholder="Buscar funcionário por nome ou função...">
        <div class="pav-scroll"><table class="pav-table" id="pav-workers"><thead><tr>
          <th>Funcionário</th><th>Diária</th><th>Normais</th><th>Domingos</th><th>Feriados</th><th>Extras</th><th>Bruto</th><th>Pago</th><th>A pagar</th><th>Reembolsável</th><th></th>
        </tr></thead><tbody>
        <?php foreach(pav_pdf_groups($report) as $group):?>
          <tr class="pav-role-group"><td colspan="11"><strong><?=pav_e(mb_strtoupper($group['role'],'UTF-8'))?></strong>
            · <?=count($group['workers'])?> funcionário(s) · <?=number_format($group['normal']+$group['special'],1,',','.')?> diárias
            · <?=number_format($group['sunday'],1,',','.')?> domingos
            · <?=number_format($group['holiday'],1,',','.')?> feriados
            · <?=number_format($group['extra'],1,',','.')?> h extras</td></tr>
          <?php foreach($group['workers'] as $w):?>
          <tr class="pav-worker-row"><td><strong><?=pav_e($w['name'])?></strong><small><?=pav_e($w['role'])?></small>
            <?php if($w['warnings']):?><small class="pav-amber" title="<?=pav_e(implode(' | ',$w['warnings']))?>">⚠ Conferir valores</small><?php endif;?></td>
            <td><?=$w['daily_rate']===null?'Pendente':pav_e(pav_money((float)$w['daily_rate']))?></td>
            <td><?=number_format((float)$w['normal_days'],1,',','.')?></td>
            <?php $dayBreakdown=pav_pdf_day_counts($w);?>
            <td class="pav-red-text"><strong><?=number_format($dayBreakdown['sunday'],1,',','.')?></strong></td>
            <td class="pav-red-text"><strong><?=number_format($dayBreakdown['holiday'],1,',','.')?></strong></td>
            <td><?=number_format((float)$w['extra_hours'],1,',','.')?> h</td>
            <td><?=pav_e(pav_money((float)$w['gross']))?></td>
            <td><?=pav_e(pav_money((float)$w['paid_by_pavibem']))?></td>
            <td><?=pav_e(pav_money((float)$w['net_due']))?></td>
            <td><?=pav_e(pav_money((float)$w['reimbursable']))?></td>
            <td><a class="btn ghost" href="<?=pav_e(adm_url('pavibem',['project'=>$pid,'month'=>$month,'worker'=>$w['id']]))?>#pav-worker-tools">Abrir</a></td></tr>
        <?php endforeach;?>
        <?php endforeach;?>
        <?php if(!$report['workers']):?><tr><td colspan="11">Sem lançamentos neste período. Cadastre funcionários e dias ou importe as fichas.</td></tr><?php endif;?>
        </tbody></table></div>
      </section>

      <section class="pav-panel" id="pav-worker-tools">
        <div class="pav-panel-header"><h2>Lançamentos manuais</h2><span class="pav-muted">Domingo e feriado têm adicional de 100% (valor dobrado)</span></div>
        <details class="pav-form-drawer"><summary>+ Lançar dia trabalhado, falta ou hora extra</summary>
          <form method="post" class="pav-form-grid">
            <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
            <input type="hidden" name="action" value="pavibem_day_save"><input type="hidden" name="project_id" value="<?=$pid?>">
            <input type="hidden" name="month" value="<?=pav_e($month)?>">
            <label>Funcionário<select name="worker_id"><?php foreach($workers as $w):?><option value="<?=$w['id']?>" <?=$workerId===(int)$w['id']?'selected':''?>><?=pav_e($w['name']?:'Funcionário #'.$w['id'])?></option><?php endforeach;?></select></label>
            <label>Data<input type="date" name="work_date" min="<?=pav_e($start)?>" max="<?=pav_e($end)?>" value="<?=pav_e($end)?>" required></label>
            <label>Tipo<select name="day_type"><option value="normal">Normal</option><option value="sunday">Domingo (+100%)</option><option value="holiday">Feriado (+100%)</option><option value="absence">Falta</option></select></label>
            <label>Fração (1 = dia inteiro)<input name="fraction" value="1"></label>
            <label>Horas extras<input name="extra_hours" value="0"></label>
            <label>Valor da hora extra R$ (vazio = automático por função, +20%)<input name="extra_hour_rate" inputmode="decimal"></label>
            <label>Observações<input name="note"></label>
            <button class="btn primary">Registrar / atualizar dia</button>
          </form>
        </details>
        <details class="pav-form-drawer"><summary>+ Vale, adiantamento, desconto ou adicional</summary>
          <form method="post" class="pav-form-grid">
            <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
            <input type="hidden" name="action" value="pavibem_adjustment"><input type="hidden" name="project_id" value="<?=$pid?>">
            <input type="hidden" name="month" value="<?=pav_e($month)?>">
            <label>Funcionário<select name="worker_id"><?php foreach($workers as $w):?><option value="<?=$w['id']?>" <?=$workerId===(int)$w['id']?'selected':''?>><?=pav_e($w['name']?:'Funcionário #'.$w['id'])?></option><?php endforeach;?></select></label>
            <label>Data<input type="date" name="event_date" min="<?=pav_e($start)?>" max="<?=pav_e($end)?>" value="<?=pav_e($end)?>" required></label>
            <label>Tipo<select name="kind"><option value="advance">Vale / adiantamento (parte já paga)</option><option value="addition">Adicional</option><option value="discount">Desconto</option></select></label>
            <label>Valor R$<input name="amount" required inputmode="decimal"></label>
            <label><input type="checkbox" name="reimbursable" value="1"> Incluir adicional/desconto na base do reembolso</label>
            <label>Observação<input name="note"></label>
            <button class="btn primary">Registrar ajuste</button>
          </form>
        </details>
        <details class="pav-form-drawer"><summary>+ Registrar pagamento realizado pela Pavibem</summary>
          <form method="post" class="pav-form-grid">
            <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
            <input type="hidden" name="action" value="pavibem_payment"><input type="hidden" name="project_id" value="<?=$pid?>">
            <input type="hidden" name="month" value="<?=pav_e($month)?>">
            <label>Funcionário<select name="worker_id"><?php foreach($workers as $w):?><option value="<?=$w['id']?>" <?=$workerId===(int)$w['id']?'selected':''?>><?=pav_e($w['name']?:'Funcionário #'.$w['id'])?></option><?php endforeach;?></select></label>
            <label>Data<input type="date" name="paid_on" value="<?=pav_e(date('Y-m-d'))?>" required></label>
            <label>Valor pago R$<input name="amount" inputmode="decimal" required></label>
            <label>Meio<select name="method"><option>Pix</option><option>Dinheiro</option><option>Transferência</option><option>Outro</option></select></label>
            <label>Observação<input name="note"></label>
            <button class="btn primary">Registrar pagamento</button>
          </form>
        </details>
      </section>

      <?php if($workerId>0):?>
      <section class="pav-panel">
        <div class="pav-panel-header"><h2>Histórico do funcionário #<?=$workerId?></h2></div>
        <div class="pav-scroll"><table class="pav-table"><thead><tr><th>Data</th><th>Tipo</th><th>Fração</th><th>Horas extras</th><th>Observação</th><th>Ações</th></tr></thead><tbody>
          <?php foreach(pav_all("SELECT * FROM pavibem_days WHERE project_id=? AND worker_id=? AND work_date BETWEEN ? AND ? ORDER BY work_date",[$pid,$workerId,$start,$end]) as $d):?>
            <?php $approvedMeta=pav_day_meta((string)$d['work_date'],(string)$d['day_type']);?>
            <tr class="<?=$approvedMeta['premium']?'pav-premium-row':''?>">
              <td class="<?=$approvedMeta['premium']?'pav-red-text':''?>">
                <?=pav_e(date('d/m/Y',strtotime($d['work_date'])))?>
                <?php if($approvedMeta['premium']):?><small class="pav-red-text"><?=pav_e($approvedMeta['label'])?></small><?php endif;?>
              </td>
              <td class="<?=$approvedMeta['premium']?'pav-red-text':''?>"><?=pav_e($d['day_type'])?></td>
              <td><?=pav_e($d['fraction'])?></td>
              <td><?=pav_e($d['extra_hours'])?></td><td><?=pav_e($d['note']??'')?></td>
              <td><form method="post" onsubmit="return confirm('Excluir este dia?')">
                <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
                <input type="hidden" name="action" value="pavibem_delete">
                <input type="hidden" name="table" value="days"><input type="hidden" name="id" value="<?=$d['id']?>">
                <input type="hidden" name="project_id" value="<?=$pid?>"><input type="hidden" name="month" value="<?=pav_e($month)?>">
                <button class="btn ghost">Excluir</button>
              </form></td></tr>
          <?php endforeach;?></tbody></table></div>
        <p class="pav-muted">Para corrigir um dia, use “Registrar / atualizar dia” com a mesma data. O sistema substitui o apontamento anterior, sem duplicar.</p>
        <h3>Vales, descontos e adicionais</h3>
        <div class="pav-scroll"><table class="pav-table"><thead><tr><th>Data</th><th>Tipo</th><th>Valor</th><th>Reembolsável</th><th>Observação</th><th>Ação</th></tr></thead><tbody>
          <?php foreach(pav_all("SELECT * FROM pavibem_adjustments WHERE project_id=? AND worker_id=? AND event_date BETWEEN ? AND ? ORDER BY event_date,id",[$pid,$workerId,$start,$end]) as $d):?>
            <tr><td><?=pav_e($d['event_date'])?></td><td><?=pav_e($d['kind'])?></td><td><?=pav_e(pav_money((float)$d['amount']))?></td>
            <td><?=!empty($d['reimbursable'])?'Sim':'Não'?></td><td><?=pav_e($d['note']??'')?></td>
            <td><form method="post" onsubmit="return confirm('Excluir este lançamento?')">
              <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
              <input type="hidden" name="action" value="pavibem_delete"><input type="hidden" name="table" value="adjustments">
              <input type="hidden" name="id" value="<?=$d['id']?>"><input type="hidden" name="project_id" value="<?=$pid?>">
              <input type="hidden" name="month" value="<?=pav_e($month)?>"><button class="btn ghost">Excluir</button>
            </form></td></tr>
          <?php endforeach;?></tbody></table></div>
        <h3>Pagamentos da Pavibem vinculados a <?=pav_e($month)?></h3>
        <div class="pav-scroll"><table class="pav-table"><thead><tr><th>Pagamento realizado em</th><th>Valor</th><th>Forma</th><th>Observação</th><th>Ação</th></tr></thead><tbody>
          <?php foreach(pav_all("SELECT * FROM pavibem_payments WHERE project_id=? AND worker_id=? AND period_start=? ORDER BY paid_on,id",[$pid,$workerId,pav_period_reference_date($pid,$start,$end)]) as $d):?>
            <tr><td><?=pav_e($d['paid_on'])?></td><td><?=pav_e(pav_money((float)$d['amount']))?></td>
            <td><?=pav_e($d['method']??'')?></td><td><?=pav_e($d['note']??'')?></td>
            <td><form method="post" onsubmit="return confirm('Excluir este pagamento?')">
              <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
              <input type="hidden" name="action" value="pavibem_delete"><input type="hidden" name="table" value="payments">
              <input type="hidden" name="id" value="<?=$d['id']?>"><input type="hidden" name="project_id" value="<?=$pid?>">
              <input type="hidden" name="month" value="<?=pav_e($month)?>"><button class="btn ghost">Excluir</button>
            </form></td></tr>
          <?php endforeach;?></tbody></table></div>
      </section>
      <?php endif;?>

      <section class="pav-panel">
        <div class="pav-panel-header"><h2>Reembolso da contratante à Pavibem</h2><span class="pav-pill">Solicitado <?=pav_e(pav_money((float)$reimb['requested']))?></span></div>
        <p class="pav-muted">O reembolso é um recebimento da Pavibem. Não muda os pagamentos individuais dos funcionários.</p>
        <form method="post" class="pav-form-grid">
          <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>"><input type="hidden" name="action" value="pavibem_reimbursement">
          <input type="hidden" name="project_id" value="<?=$pid?>"><input type="hidden" name="month" value="<?=pav_e($month)?>">
          <label>Movimento<select name="kind"><option value="requested">Solicitado à contratante</option><option value="received">Recebido da contratante</option></select></label>
          <label>Data<input type="date" name="event_date" value="<?=pav_e(date('Y-m-d'))?>" required></label>
          <label>Valor R$<input name="amount" inputmode="decimal" required></label>
          <label>Observação<input name="note"></label>
          <button class="btn primary">Registrar movimento</button>
        </form>
        <div class="pav-scroll"><table class="pav-table"><thead><tr><th>Data</th><th>Movimento</th><th>Valor</th><th>Observação</th><th></th></tr></thead><tbody>
          <?php foreach($reimb['rows'] as $r):?>
          <tr><td><?=pav_e($r['event_date'])?></td><td><?=$r['kind']==='requested'?'Solicitado':'Recebido'?></td><td><?=pav_e(pav_money((float)$r['amount']))?></td><td><?=pav_e($r['note']??'')?></td>
          <td><form method="post" onsubmit="return confirm('Excluir este movimento?')">
            <input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
            <input type="hidden" name="action" value="pavibem_delete"><input type="hidden" name="table" value="reimbursements">
            <input type="hidden" name="id" value="<?=$r['id']?>"><input type="hidden" name="project_id" value="<?=$pid?>">
            <input type="hidden" name="month" value="<?=pav_e($month)?>"><button class="btn ghost">Excluir</button>
          </form></td></tr>
          <?php endforeach;?></tbody></table></div>
      </section>

      <section class="pav-panel pav-report">
        <div class="pav-panel-header"><h2>Fechamento e relatórios</h2><span class="pav-pill <?=$closed?'pav-green':'pav-amber'?>"><?=$closed?'CONFERIDO / FECHADO':'RELATÓRIO PRELIMINAR'?></span></div>
        <p class="pav-muted">A exportação identifica quando o período ainda está em revisão. O fechamento congela uma cópia dos valores para prestação de contas.</p>
        <div class="pav-report-actions">
          <?php if(!$closed):?>
            <form method="post"><input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
              <input type="hidden" name="action" value="pavibem_close"><input type="hidden" name="project_id" value="<?=$pid?>">
              <input type="hidden" name="month" value="<?=pav_e($month)?>">
              <button class="btn primary" type="submit" <?=$importPending||$report['pending_workers']?'disabled title="Revise fichas e valores pendentes"':''?>>Fechar competência</button></form>
          <?php else:?>
            <form method="post" onsubmit="return confirm('Reabrir o período para correções?')"><input type="hidden" name="csrf" value="<?=pav_e(adm_csrf())?>">
              <input type="hidden" name="action" value="pavibem_reopen"><input type="hidden" name="project_id" value="<?=$pid?>">
              <input type="hidden" name="month" value="<?=pav_e($month)?>">
              <button class="btn ghost">Reabrir fechamento</button></form>
          <?php endif;?>
          <form method="get" class="pav-export-form">
            <input type="hidden" name="page" value="pavibem">
            <input type="hidden" name="project" value="<?=$pid?>">
            <input type="hidden" name="month" value="<?=pav_e($month)?>">
            <input type="hidden" name="export" value="pdf">
            <label class="pav-export-choice">
              <input type="checkbox" name="show_values" value="1">
              <span><strong>Mostrar valores pagos no PDF</strong>
                <small>Desmarcado por padrão para enviar à contratante sem divulgar remunerações.</small>
              </span>
            </label>
            <button class="btn primary" type="submit"><?=$pdfReadiness['ready']?'Gerar PDF premium':'Gerar PDF preliminar (ainda em conferência)'?></button>
          </form>
          <a class="btn" href="<?=pav_e(adm_url('pavibem',['project'=>$pid,'month'=>$month,'export'=>'xlsx']))?>">Excel financeiro interno (.xlsx)</a>
        </div>
        <?php if(!$pdfReadiness['ready']):?>
          <p class="pav-warning"><strong>O PDF ainda não representa a consolidação final:</strong>
            <?=pav_e(implode(' · ',$pdfReadiness['reasons']))?>.
            Nenhuma data extraída de fotografia pendente entra no relatório até ser conferida e lançada.</p>
        <?php endif;?>
        <?php if($report['pending_workers']||$importPending):?>
        <p class="pav-warning">Há <?=$report['pending_workers']?> funcionário(s) com valor pendente e <?=$importPending?> ficha(s) sem aprovação. Confira antes de fechar.</p>
        <?php endif;?>
      </section>
    <?php endif;?>
  </div>
  <script src="<?=pav_e(adm_asset('pavibem.js'))?>" defer></script>
  <?php
}
function pav_handle_post(string $action,array $post,array $files): void {
  pav_access();$pid=(int)($post['project_id']??0);$month=(string)($post['month']??date('Y-m'));
  [$start,$end,$month]=$pid?pav_period_range($pid,$month):pav_month($month);
  $message='Lançamento salvo.';
  if($action==='pavibem_project_save'){$pid=pav_save_project($post);$message='Obra e contratante salvos.';}
  elseif($action==='pavibem_period_save'){
    pav_period_save($post);
    $message='Período real trabalhado atualizado, preservando todas as fichas.';
    if(pav_auto_enabled($pid)){
      $retry=pav_auto_retry_pending($pid,$month);
      $batch=pav_auto_reconcile_batch($pid,$month,25);
      $recovered=pav_auto_recover_approved_batch($pid,$month,25);
      $message.=' '.$retry.' ficha(s) pendente(s) reaberta(s); '.
        ((int)$batch['new_days']+(int)$recovered['added_days']).
        ' dia(s) novo(s) incluído(s), inclusive de fichas já aprovadas.';
    }
  }
  elseif($action==='pavibem_worker_save'){$id=pav_save_worker($post);$message='Funcionário #'.$id.' salvo (campos opcionais).';}
  elseif($action==='pavibem_day_save'){pav_save_day($post);$message='Dia atualizado sem duplicidade.';}
  elseif($action==='pavibem_adjustment'){pav_add_adjustment($post);$message='Vale, desconto ou adicional registrado.';}
  elseif($action==='pavibem_payment'){pav_add_payment($post);$message='Pagamento da Pavibem registrado.';}
  elseif($action==='pavibem_reimbursement'){pav_add_reimbursement($post);$message='Movimento da contratante registrado.';}
  elseif($action==='pavibem_upload'){
    // Bloqueia POST tradicional: max_file_uploads poderia aceitar apenas parte
    // das 80 fichas silenciosamente. A interface usa upload_chunk autenticado.
    throw new RuntimeException('O envio em massa exige o upload seguro da página atualizada. Recarregue esta página e selecione as fichas novamente.');
  }
  elseif($action==='pavibem_analyze'){$r=pav_analyze_import((int)($post['import_id']??0));$message='Ficha #'.$r['id'].' analisada. Confira antes de aprovar.';}
  elseif($action==='pavibem_recovery_begin'){
    $result=pav_recovery_begin($pid,$month);
    adm_flash('success','Fila automática pausada para recuperar os dois envios. '.
      (int)$result['paused'].' tarefa(s) suspensa(s); nenhum dia foi removido.');
    header('Location: '.adm_url('pavibem',['project'=>$pid,'month'=>$month]).'#pav-recovery-panel');
    exit;
  }
  elseif($action==='pavibem_recovery_apply'){
    $result=pav_recovery_apply($pid,$month,(string)($post['snapshot']??''),
      (string)($post['recovery_confirm']??''));
    adm_flash('success',(int)$result['archived'].' fotografia(s) comprovadamente repetida(s) arquivada(s). '.
      (int)$result['new_preserved'].' ficha(s) mantida(s) para aproveitar dados. '.
      'Nenhuma diária nem pagamento foi alterado. Arquivamento reversível.');
    header('Location: '.adm_url('pavibem',['project'=>$pid,'month'=>$month]).'#pav-recovery-panel');
    exit;
  }
  elseif($action==='pavibem_visual_confirm'){
    $result=pav_visual_archive_confirmed($pid,$month,(array)($post['visual_pairs']??[]),
        (string)($post['snapshot']??''),(string)($post['visual_confirm']??''));
    adm_flash('success',(int)$result['archived'].' fotografia(s) confirmada(s) como a mesma folha e arquivada(s). '.
       'As imagens foram preservadas, com opção de desfazer; nenhuma diária foi alterada.');
    header('Location: '.adm_url('pavibem',['project'=>$pid,'month'=>$month]).'#pav-visual-panel');
    exit;
  }
  elseif($action==='pavibem_recovery_restore'){
    pav_recovery_restore($pid,$month,(int)($post['import_id']??0));
    adm_flash('success','Arquivamento desfeito. A fotografia e os registros anteriores foram mantidos.');
    header('Location: '.adm_url('pavibem',['project'=>$pid,'month'=>$month]).'#pav-recovery-panel');
    exit;
  }
  elseif(pav_recovery_active($pid) && in_array($action,[
      'pavibem_oneclick_start','pavibem_oneclick_resume_test','pavibem_auto_toggle',
      'pavibem_auto_run','pavibem_auto_consolidate','pavibem_reset_sheets',
      'pavibem_discard_verified','pavibem_discard_matching','pavibem_discard'
    ],true)){
    throw new RuntimeException('Recuperação dos dois envios em andamento. '.
      'A fila e as ferramentas antigas de descarte estão suspensas para proteger as fichas.');
  }
  elseif($action==='pavibem_oneclick_start'){
    $started=pav_oneclick_start($pid,$month);
    $message='IA em lote iniciada: '.intval($started['added']).' grupo(s) novo(s) na fila; '.
      intval($started['initial_review']).' caso(s) de identidade sem confirmação.';
    adm_flash('success',$message);
    header('Location: '.adm_url('pavibem',['project'=>$pid,'month'=>$month]).'#pav-oneclick-panel');
    exit;
  }
  elseif($action==='pavibem_oneclick_resume_test'){
    $testId=pav_oneclick_resume_test($pid,$month);
    $message=$testId>0
      ?'Um único grupo foi liberado para testar novamente a IA. Os demais permanecem protegidos até o resultado.'
      :'Não há grupos suspensos para testar.';
    adm_flash('success',$message);
    header('Location: '.adm_url('pavibem',['project'=>$pid,'month'=>$month]).'#pav-oneclick-panel');
    exit;
  }
  elseif($action==='pavibem_group_save'){
    if((int)($post['group_conflicts']??0)>0 && empty($post['confirm_conflicts']))
      throw new RuntimeException('Há datas divergentes entre fotografias. Confirme a conferência das diferenças antes de salvar.');
    $merged=pav_group_save($pid,$month,$post);
    if((int)($post['oneclick_job_id']??0)>0)
      pav_oneclick_mark_review_saved($pid,$month,(int)$post['oneclick_job_id'],
        (string)($post['group_key']??''),(array)($post['source_ids']??[]));
    $message='Grupo consolidado: '.(int)$merged['processed_images'].' fotografia(s) conferida(s), '.
      (int)$merged['new_days'].' dia(s) novo(s) incluído(s), '.
      (int)$merged['repeated_days'].' data(s) já registradas mantida(s) sem duplicar. '.
      'Funcionário #'.(int)$merged['worker_id'].'.';
    adm_flash('success',$message);
    header('Location: '.adm_url('pavibem',['project'=>$pid,'month'=>$month]).'#pav-person-groups');
    exit;
  }
  elseif($action==='pavibem_approve'){
    $id=(int)($post['import_id']??0);$import=pav_import($id);
    $pid=(int)$import['project_id'];$month=substr($import['reference_month'],0,7);
    $consolidated=pav_approve_import($id,$post);
    $wid=(int)$consolidated['worker_id'];
    $message='Ficha #'.$id.' conferida para funcionário #'.$wid.': '.
      (int)$consolidated['new_days'].' dia(s) novo(s) incluído(s), '.
      (int)$consolidated['repeated_days'].' data(s) já existente(s) mantida(s) sem duplicação.'.
      ($consolidated['status']==='discarded'?' Ficha repetida marcada como Descartada.':'');
  }
  elseif($action==='pavibem_discard_matching'){
    $targetId=(int)($post['import_id']??0);
    $keepId=(int)($post['return_review']??0);
    if($targetId<=0||$keepId<=0||$targetId===$keepId)
      throw new RuntimeException('Selecione fichas diferentes para comparar.');
    $keep=pav_import($keepId);$target=pav_import($targetId);
    foreach([$keep,$target] as $source){
      if((int)$source['project_id']!==$pid ||
         substr((string)$source['reference_month'],0,7)!==$month)
        throw new RuntimeException('As fichas precisam pertencer à mesma obra e competência.');
    }
    if(!in_array((string)$keep['status'],['analyzed','approved'],true))
      throw new RuntimeException('A ficha principal não está disponível para comparação.');
    if((string)$target['status']!=='analyzed')
      throw new RuntimeException('A ficha secundária já foi aprovada ou mudou de status.');
    $keepAI=json_decode((string)($keep['ai_json']??''),true)?:[];
    $targetAI=json_decode((string)($target['ai_json']??''),true)?:[];
    if(!pav_dup_confirm_same_days($keepAI,$targetAI))
      throw new RuntimeException('Os dados das fichas são diferentes; revise antes de descartar.');
    pav_discard_import($targetId,$pid,$month);
    $message='Ficha #'.$targetId.' descartada após comparação; ficha principal #'.$keepId.' preservada.';
    adm_flash('success',$message);
    header('Location: '.adm_url('pavibem',
      ['project'=>$pid,'month'=>$month,'review'=>$keepId]).'#pav-review');
    exit;
  }
  elseif($action==='pavibem_discard'){
    $targetId=(int)($post['import_id']??0);
    pav_discard_import($targetId,$pid,$month);
    $message='Ficha #'.$targetId.' descartada; a original e os lançamentos existentes permanecem preservados.';
    $returnReview=(int)($post['return_review']??0);
    if($returnReview>0 && $returnReview!==$targetId){
      $kept=pav_import($returnReview);
      if((int)$kept['project_id']===$pid
        && substr((string)$kept['reference_month'],0,7)===$month
        && $kept['status']==='analyzed'){
        adm_flash('success',$message);
        header('Location: '.adm_url('pavibem',
          ['project'=>$pid,'month'=>$month,'review'=>$returnReview]).'#pav-review');
        exit;
      }
    }
  }
  elseif($action==='pavibem_auto_toggle'){
    pav_require_project($pid);
    $enabled=(string)($post['auto_enabled']??'0')==='1';
    adm_set_setting('pavibem_auto_consolidate_'.$pid,$enabled,'bool');
    if($enabled){
      $batch=pav_auto_reconcile_batch($pid,$month,12);
      $message='Consolidação automática ATIVADA. '.
        intval($batch['processed']).' ficha(s) examinada(s) neste primeiro ciclo; '.
        intval($batch['new_days']).' dia(s) novo(s). As demais continuarão pelo worker.';
    }else{
      $message='Consolidação automática desativada. Nenhum lançamento existente foi alterado.';
    }
    adm_flash('success',$message);
    header('Location: '.adm_url('pavibem',['project'=>$pid,'month'=>$month]).'#pav-autopilot-control');
    exit;
  }
  elseif($action==='pavibem_auto_run'){
    pav_require_project($pid);
    if(!pav_auto_enabled($pid))
      throw new RuntimeException('Ative primeiro a consolidação automática para esta obra.');
    $released=pav_auto_retry_pending($pid,$month);
    $batch=pav_auto_reconcile_batch($pid,$month,25);
    $recovered=pav_auto_recover_approved_batch($pid,$month,25);
    $message='Consolidação: '.intval($released).' pendência(s) reaberta(s), '.
      intval($batch['processed']).' ficha(s) processada(s), '.
      intval($recovered['added_days']).' dia(s) recuperado(s) de fichas aprovadas, '.
      intval($batch['new_days']).' dia(s) novo(s), '.
      intval($batch['repeated_days']).' data(s) repetida(s) mantida(s), '.
      intval($batch['attention']).' ficha(s) sinalizada(s) para conferência geral.';
    adm_flash('success',$message);
    header('Location: '.adm_url('pavibem',['project'=>$pid,'month'=>$month]).'#pav-autopilot-control');
    exit;
  }
  elseif($action==='pavibem_auto_consolidate'){
    $out=pav_auto_consolidation_apply($pid,$month,(string)($post['auto_confirm']??''));
    $message='Consolidação concluída: '.intval($out['processed']).' ficha(s) processada(s), '.
      intval($out['new_days']).' dia(s) novo(s), '.intval($out['repeated_days']).
      ' data(s) já cadastrada(s) mantida(s), '.intval($out['discarded_sheets']).
      ' ficha(s) totalmente repetida(s) descartada(s).';
    if($out['errors'])$message.=' '.count($out['errors']).' pendência(s): '.implode(' | ',array_slice($out['errors'],0,3));
    adm_flash('success',$message);
    header('Location: '.adm_url('pavibem',['project'=>$pid,'month'=>$month,'auto_test'=>1]).'#pav-auto-test');
    exit;
  }
  elseif($action==='pavibem_discard_verified'){
    $result=pav_dup_discard_verified_batch($pid,$month,(string)($post['confirm_verified']??''));
    $message=$result['discarded'].' repetição(ões) confirmada(s) descartada(s). As fichas aprovadas e todos os lançamentos foram preservados.';
  }
  elseif($action==='pavibem_reset_sheets'){
    $result=pav_reset_import_batch($pid,$month,(string)($post['confirm_reset']??''));
    $message=$result['sheets'].' ficha(s) arquivada(s); '.$result['days'].' dia(s) vinculado(s) removido(s) para nova conferência.';
  }
  elseif($action==='pavibem_close'){pav_close_period($pid,$start,$end);$message='Período fechado e valores congelados.';}
  elseif($action==='pavibem_reopen'){pav_reopen_period($pid,$start,$end);$message='Período reaberto para correções.';}
  elseif($action==='pavibem_delete'){pav_delete_event((string)($post['table']??''),(int)($post['id']??0),$pid);$message='Lançamento excluído.';}
  else throw new RuntimeException('Ação Pavibem inválida.');
  adm_flash('success',$message);
  header('Location: '.adm_url('pavibem',['project'=>$pid,'month'=>$month]));
  exit;
}
