<?php

declare(strict_types=1);

// Shared immutable V2 queue selector used by the dispatcher and this dashboard.
require_once __DIR__.'/prospector_agents/approved_outreach.php';

function adm_prospector_module_assets(): void
{
    ?><link rel="stylesheet" href="<?=adm_e(adm_asset('prospector.css'))?>"><script defer src="<?=adm_e(adm_asset('prospector-mail-accounts.js'))?>"></script><?php
}

function adm_prospector_fmt_dt(string $value): string
{
    $ts=$value!==''?(strtotime($value)?:0):0;
    return $ts?date('d/m/Y H:i',$ts):'—';
}

function adm_prospector_module_header(string $eyebrow,string $title,string $description,string $agent=''): void
{
    ?>
    <section class="prospector-module-hero">
      <div>
        <span class="eyebrow"><?=adm_e($eyebrow)?></span>
        <h2><?=adm_e($title)?></h2>
        <p><?=adm_e($description)?></p>
      </div>
      <?php if($agent!==''): ?><span class="prospector-agent-chip">● <?=adm_e($agent)?></span><?php endif; ?>
    </section>
    <?php
}

function adm_view_prospector_overview(): void
{
    adm_prospector_module_assets();
    $agents=adm_prospector_agent_runtime_snapshot();
    $stats=adm_prospector_stats();
    $auto=adm_prospector_autopilot_summary();
    $portfolio=adm_prospector_contact_portfolio(300);
    $reset=adm_prospector_safe_reset_preview();
    $links=[
        'hunter'=>'prospector-hunter',
        'qualifier'=>'prospector-qualifier',
        'screening'=>'prospector-screening',
        'opportunity'=>'prospector-opportunity',
        'email'=>'prospector-email',
        'whatsapp'=>'prospector-sends',
        'followup'=>'prospector-followup',
        'responses'=>'prospector-responses',
        'portfolio'=>'prospector-portfolio',
        'guardian'=>'prospector-guardian',
        'orchestrator'=>'prospector-matrix',
    ];
    adm_prospector_module_header(
        'CENTRO COMERCIAL · LIVE',
        'Prospector Cotativa',
        'Uma visão única do funil comercial e dos agentes especialistas que estão trabalhando agora.',
        'Orquestrador Comercial'
    );
    ?>
    <?php adm_prospector_pipeline_nav('prospector'); ?>
    <?php adm_prospector_pipeline_panel(); ?>
    <section class="prospector-center-kpis">
      <article><span>Carteira</span><strong><?=number_format((int)($stats['total']??0),0,',','.')?></strong><small>oportunidades salvas</small></article>
      <article><span>Qualificadas</span><strong><?=number_format((int)($stats['qualified']??0),0,',','.')?></strong><small>potencial comercial</small></article>
      <article><span>Abordagem iniciada</span><strong><?=number_format((int)($stats['prospected']??0),0,',','.')?></strong><small>abordagem iniciada</small></article>
      <article><span>Abordadas (CRM)</span><strong><?=number_format((int)($stats['contacted']??0),0,',','.')?></strong><small>etapa comercial, não entregas SMTP</small></article>
      <article><span>Carteira exibida</span><strong><?=number_format(count($portfolio),0,',','.')?></strong><small>amostra de até 300 registros</small></article>
      <article class="good"><span>Clientes</span><strong><?=number_format((int)($stats['won']??0),0,',','.')?></strong><small>convertidos</small></article>
    </section>


    <section class="panel prospector-restart-panel" id="safe-restart">
      <div class="panel-head">
        <div><span class="eyebrow">QUALIDADE COMERCIAL + SEGURANÇA</span><h2>Prospector por perfil de cliente real</h2></div>
        <span class="pill">Perfis iniciais · ajustáveis com resultados reais</span>
      </div>
      <div class="prospector-restart-profile-grid">
        <article><strong>Profissionais especializados</strong><p>Referência comercial: Dr. Sérgio. Priorizar clínicas, consultórios e serviços especializados com necessidade demonstrável de presença digital.</p></article>
        <article><strong>Empresas prestadoras de serviço</strong><p>Referência comercial: HRClima. Priorizar empresas de serviços recorrentes, técnicos e de orçamento, com contato empresarial identificável.</p></article>
      </div>
      <p class="muted">O novo score usa o segmento + sinais públicos verificáveis. Gmail continua elegível. A nota comercial não confirma um endereço nem garante intenção de compra. Marque os clientes efetivamente fechados na Carteira para consolidar os resultados reais.</p>
      <div class="prospector-restart-summary">
        <strong>Reinicialização segura da fila antiga</strong>
        <div><span>Pendentes antigos: <b><?=number_format((int)$reset['pending'],0,',','.')?></b></span>
          <span>Destinatários distintos: <b><?=number_format((int)$reset['pending_recipients'],0,',','.')?></b></span>
          <span>Histórico enviado preservado: <b><?=number_format((int)$reset['sent'],0,',','.')?></b></span>
          <span>Clientes preservados: <b><?=number_format((int)$reset['won'],0,',','.')?></b></span></div>
        <div class="prospector-reset-diagnostic" role="status">
          <span><strong>Em processamento:</strong> <?=intval($reset['sending']??0)?></span>
          <span><strong>Antigos, acima de 2 horas:</strong> <?=intval($reset['sending_stale']??0)?></span>
          <span><strong>Recentes:</strong> <?=intval($reset['sending_recent']??0)?></span>
          <?php if(!empty($reset['oldest_sending'])): ?>
            <span><strong>Mais antiga:</strong> <?=adm_e(adm_prospector_fmt_dt((string)$reset['oldest_sending']))?></span>
          <?php endif; ?>
        </div>
        <?php if(!empty($reset['sending_stale'])): ?>
          <p class="prospector-reset-uncertain">Existem tentativas antigas presas em “enviando”. O reset as encerra como entrega não confirmada, sem reenviar e sem apagá-las do histórico.</p>
        <?php endif;?>
      </div>
      <?php if(!empty($reset['already_reset'])): ?>
        <p class="prospector-restart-done">Fila antiga encerrada. Histórico e bloqueios preservados. A nova campanha está isolada e os disparos exigem confirmação independente dos destinatários.</p>
        <div class="prospector-discovery-restart">
          <div>
            <strong>Retomar Caçador e Qualificador</strong>
            <p>Inicia uma busca de empresas nesta ação e mantém as próximas pesquisas pelo Worker. O modo seguro mantém os e-mails comerciais pausados e não reaproveita a fila antiga.</p>
            <small>Última solicitação manual: <?=adm_e(adm_prospector_fmt_dt((string)adm_setting('prospector_safe_discovery_last_requested_at','')))?> · intervalo mínimo entre buscas manuais: 15 minutos.</small>
          </div>
          <form method="post" onsubmit="return confirm('Retomar as pesquisas e qualificação agora? Os envios SMTP comerciais continuarão pausados.');">
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <input type="hidden" name="action" value="prospector_safe_discovery_restart">
            <button type="submit" class="btn primary">Retomar buscas agora</button>
          </form>
        </div>
      <?php elseif(!empty($reset['ready'])): ?>
        <form method="post" class="prospector-restart-form" onsubmit="return confirm('Encerrar todos os e-mails pendentes da prospecção antiga? Esta ação preserva histórico e clientes, mas cancela o agendamento antigo. Os disparos permanecerão pausados.');">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="prospector_safe_reset">
          <input type="hidden" name="confirmation" value="ENCERRAR FILA ANTIGA">
          <button class="btn primary" type="submit">Encerrar fila antiga e iniciar nova fase</button>
          <small>Sem exclusão de clientes, sem envio de e-mails, com registro de auditoria. A pausa SMTP continuará ativa.</small>
        </form>
      <?php else: ?>
        <?php if(!empty($reset['error'])): ?>
          <p class="prospector-restart-alert"><strong>Falha ao consultar o banco.</strong> <?=adm_e((string)$reset['error'])?> Os detalhes técnicos foram registrados nos logs. Nenhuma mensagem será cancelada enquanto isso.</p>
        <?php elseif(intval($reset['sending_recent']??0)>0 || intval($reset['sending_unknown']??0)>0): ?>
          <p class="prospector-restart-alert"><strong>Existem <?=intval(($reset['sending_recent']??0)+($reset['sending_unknown']??0))?> envios recentes ou sem horário confiável.</strong> O sistema não pode determinar o resultado deles agora. O SMTP continua pausado; verifique novamente após a conclusão dessas tentativas.</p>
        <?php else: ?>
          <p class="prospector-restart-alert">Não foi possível confirmar as condições para o reset. Consulte os logs do Prospector. O envio segue protegido.</p>
        <?php endif; ?>
      <?php endif; ?>
    </section>

    <section class="prospector-flow-line">
      <span>BUSCAR</span><i>→</i><span>PENEIRAR</span><i>→</i><span>QUALIFICAR</span><i>→</i><span>CRIAR OPORTUNIDADE</span><i>→</i><span>ENVIAR</span><i>→</i><span>ACOMPANHAR</span><i>→</i><span>LER RESPOSTAS</span><i>→</i><span>CONVERTER</span>
    </section>

    <section class="prospector-agent-grid">
      <?php foreach($agents as $slug=>$agent): 
        $status=(string)($agent['status']??'active');
        $page=$links[$slug]??'prospector';
      ?>
      <a class="prospector-agent-card status-<?=adm_e($status)?>" href="<?=adm_e(adm_url($page))?>">
        <div class="prospector-agent-card-head">
          <div><span class="agent-dot"></span><strong><?=adm_e((string)$agent['label'])?></strong></div>
          <em><?=adm_e(strtoupper($status==='attention'?'atenção':($status==='paused'?'pausado':'ativo')))?></em>
        </div>
        <p><?=adm_e((string)$agent['description'])?></p>
        <div class="prospector-agent-metric">
          <strong><?=adm_e((string)($agent['metric']??'—'))?></strong>
          <span><?=adm_e((string)($agent['metric_label']??''))?></span>
        </div>
        <small><?=adm_e((string)($agent['secondary']??''))?></small>
        <?php if(!empty($agent['last_at'])): ?><small>Última atividade: <?=adm_e(adm_prospector_fmt_dt((string)$agent['last_at']))?></small><?php endif; ?>
      </a>
      <?php endforeach; ?>
    </section>

    <section class="panel prospector-now-panel">
      <div class="panel-head"><div><span class="eyebrow">AGORA</span><h2>O que está acontecendo</h2></div><span class="pill on"><?=!empty($auto['enabled'])?'AUTOPILOTO ATIVO':'PAUSADO'?></span></div>
      <div class="prospector-now-grid">
        <div><span>Último ciclo</span><strong><?=adm_e(adm_prospector_fmt_dt((string)($auto['last_cycle_at']??'')))?></strong></div>
        <div><span>Última busca</span><strong><?=adm_e(adm_prospector_fmt_dt((string)($auto['last_search_at']??'')))?></strong></div>
        <div><span>Último e-mail</span><strong><?=adm_e(adm_prospector_fmt_dt((string)($auto['last_email_at']??'')))?></strong></div>
        <div><span>Capacidade de e-mail</span><strong><?=number_format((int)($auto['capacity_total']??0),0,',','.')?> / 24h</strong><small><?=intval($auto['active_senders']??0)?> remetente(s) × <?=intval($auto['per_sender_limit']??80)?></small></div>
      </div>
    </section>
    <?php
}

function adm_view_prospector_screening(): void
{
    adm_prospector_module_assets();
    $data=adm_prospector_screening_summary(100);
    $counts=(array)($data['counts']??[]);
    $count=static fn(string $key): int => (int)($counts[$key]??0);
    adm_prospector_module_header(
        'PENEIRA COMERCIAL · CODEX IA LOCAL',
        'Peneira Inteligente',
        'Recebe automaticamente as descobertas do Caçador, verifica pertinência e prioriza diagnósticos. Nenhum e-mail é criado nesta etapa.',
        'Peneira Inteligente'
    );
    ?>
    <?php adm_prospector_pipeline_nav('prospector-screening'); ?>
    <section class="prospector-center-kpis">
      <article><span>Pendentes</span><strong><?=$count('pending')+$count('processing')?></strong><small>em processamento / aguardando</small></article>
      <article class="good"><span>Selecionadas</span><strong><?=$count('approved')?></strong><small>para diagnóstico, não para envio</small></article>
      <article class="warn"><span>Precisam de revisão</span><strong><?=$count('review')?></strong><small>evidência insuficiente</small></article>
      <article><span>Fora do perfil</span><strong><?=$count('rejected')?></strong><small>descartadas da campanha</small></article>
      <article><span>Fila de diagnóstico</span><strong><?=intval($data['diagnosis_pending']??0)?></strong><small>próxima etapa independente</small></article>
      <article><span>Erros</span><strong><?=$count('failed')?></strong><small>não avançam automaticamente</small></article>
    </section>
    <section class="panel">
      <div class="panel-head">
        <div>
          <span class="eyebrow">PENEIRA AUTOMÁTICA</span>
          <h2>Empresas recebidas do Caçador</h2>
          <p>Apenas evidências públicas e regras locais; score é indicativo, não comprova intenção de compra, verificação do e-mail ou autorização de envio.</p>
        </div>
        <a class="btn ghost" href="<?=adm_e(adm_url('prospector-diagnosis'))?>">Acompanhar diagnóstico</a>
      </div>
      <?php if(!empty($data['error'])): ?>
        <p class="muted"><?=adm_e((string)$data['error'])?></p>
      <?php endif; ?>
      <?php if(!empty($data['rows'])): ?>
      <div class="prospector-module-table-wrap">
        <table class="prospector-module-table">
          <thead><tr><th>Empresa</th><th>Nicho</th><th>Potencial</th><th>Decisão</th><th>Motivo</th><th>Atualizada</th></tr></thead>
          <tbody>
          <?php
          $labels=['pending'=>'Aguardando','processing'=>'Analisando','approved'=>'Diagnóstico',
              'review'=>'Revisar','rejected'=>'Fora do perfil','failed'=>'Falha'];
          foreach($data['rows'] as $row):
              $status=(string)($row['status']??'pending');
          ?>
            <tr>
              <td><strong><?=adm_e((string)($row['company_name']??''))?></strong><small>#<?=intval($row['id']??0)?> · busca <?=intval($row['search_run_id']??0)?></small></td>
              <td><?=adm_e((string)($row['segment']??''))?></td>
              <td><?=isset($row['score'])?intval($row['score']).'/100':'—'?></td>
              <td><span class="prospector-stage-tag <?=$status==='approved'?'ready':($status==='failed'?'failed':'waiting')?>"><?=adm_e($labels[$status]??$status)?></span></td>
              <td><small><?=adm_e((string)($row['reason']??'Em análise'))?></small></td>
              <td><small><?=adm_e(adm_prospector_fmt_dt((string)($row['updated_at']??'')))?></small></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php else: ?>
      <div class="prospector-premium-empty"><strong>Aguardando empresas do Caçador.</strong>
        <span>As buscas automáticas cadastradas alimentarão esta fila. Não é necessário disparar e-mails ou salvar cada resultado manualmente.</span>
      </div>
      <?php endif; ?>
    </section>
    <?php
}

function adm_view_prospector_qualifier(): void
{
    adm_prospector_module_assets();
    $saved=adm_prospector_saved(200);
    usort($saved,static fn($a,$b)=>((int)($b['score']??0))<=>((int)($a['score']??0)));
    $qualifierTotals=['analyzed'=>count($saved),'hot'=>0,'eligible'=>0];
    if(adm_table_exists('prospector_leads')){
        $eligibleExpr="email IS NOT NULL AND TRIM(email)<>'' AND email LIKE '%@%'";
        if(adm_table_exists('prospector_suppressions')){
            $eligibleExpr.=" AND NOT EXISTS (
                SELECT 1 FROM prospector_suppressions s
                WHERE s.email_key=SHA2(LOWER(TRIM(prospector_leads.email)),256) AND s.active=1
            )";
        }
        $row=adm_db()->query("SELECT COUNT(*) analyzed, SUM(score>=75) hot, SUM(".$eligibleExpr.") eligible FROM prospector_leads")->fetch()?:[];
        $qualifierTotals=['analyzed'=>(int)($row['analyzed']??0),'hot'=>(int)($row['hot']??0),'eligible'=>(int)($row['eligible']??0)];
    }
    adm_prospector_module_header('AGENTE QUALIFICADOR','Qualificação de oportunidades','Prioridade comercial, score e elegibilidade para abordagem.','Agente Qualificador');
    ?>
    <section class="prospector-center-kpis">
      <article><span>Analisadas</span><strong><?=number_format($qualifierTotals['analyzed'],0,',','.')?></strong><small>total na carteira</small></article>
      <article class="good"><span>Quentes</span><strong><?=number_format($qualifierTotals['hot'],0,',','.')?></strong><small>score ≥ 75</small></article>
      <article><span>Com e-mail</span><strong><?=number_format($qualifierTotals['eligible'],0,',','.')?></strong><small>aptas para fila</small></article>
      <article><span>Score mínimo</span><strong><?=max(0,min(100,(int)adm_setting('prospector_autopilot_min_score',60)))?></strong><small>regra do autopiloto</small></article>
    </section>
    <section class="panel">
      <div class="panel-head"><div><span class="eyebrow">RANKING</span><h2>Melhores oportunidades</h2></div><span class="pill on">TOP 60</span></div>
      <div class="prospector-module-table-wrap"><table class="prospector-module-table"><thead><tr><th>Empresa</th><th>Score</th><th>E-mail</th><th>Status</th></tr></thead><tbody>
      <?php foreach(array_slice($saved,0,60) as $lead): ?>
        <tr><td><strong><?=adm_e((string)$lead['name'])?></strong><small><?=adm_e((string)($lead['category']??''))?> · <?=adm_e((string)($lead['city']??''))?></small></td>
        <td><b class="prospector-score-mini"><?=intval($lead['score']??0)?></b></td>
        <td><?=adm_e((string)($lead['email']??'—'))?></td>
        <td><?=adm_e((string)($lead['status']??'new'))?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    </section>
    <?php
}

function adm_prospector_opportunity_pipeline(int $limit=240): array
{
    $emptySummary=[
        'total'=>0,'active'=>0,'pending'=>0,'awaiting_analysis'=>0,'preparing_v2'=>0,
        'prepared'=>0,'sending'=>0,'sent'=>0,'failed'=>0,'cancelled'=>0
    ];
    if(!adm_table_exists('prospector_outreach_queue')
        || !adm_table_exists('prospector_leads')
        || !adm_table_exists('prospector_intelligence')){
        return ['summary'=>$emptySummary,'rows'=>[]];
    }

    $limit=max(1,min(300,$limit));
    try{
        $v3=adm_prospector_active_campaign()==='professional_opportunity_v3_202612';
        $savedDraftSql=$v3?adm_prospector_saved_v2_draft_exists_sql('q'):'';
        $pendingAnalysisSql=$v3
            ?'SUM(q.status=\'pending\' AND NOT ('.$savedDraftSql.'))'
            :"SUM(q.status='pending' AND (pi.ai_analysis_json IS NULL OR TRIM(pi.ai_analysis_json)=''))";
        $preparingSql=$v3?'0'
            :"SUM(q.status='pending' AND pi.ai_analysis_json IS NOT NULL
                AND TRIM(pi.ai_analysis_json)<>''
                AND pi.ai_analysis_json NOT LIKE '%professional_opportunity_v2%')";
        $approvedSql=$v3?'SUM('.$savedDraftSql.')'
            :"SUM(pi.ai_analysis_json LIKE '%professional_opportunity_v2%')";
        $summary=adm_db()->query("SELECT
            COUNT(*) total,
            SUM(q.status IN ('pending','sending')) active,
            SUM(q.status='pending') pending,
            SUM(q.status='sending') sending,
            SUM(q.status='sent') sent,
            SUM(q.status='failed') failed,
            SUM(q.status='cancelled') cancelled,
            ".$pendingAnalysisSql." awaiting_analysis,
            ".$preparingSql." preparing_v2,
            ".$approvedSql." prepared
          FROM prospector_outreach_queue q
          JOIN prospector_leads l ON l.id=q.lead_id
          LEFT JOIN prospector_intelligence pi ON pi.lead_id=q.lead_id
          WHERE q.channel='email'
            AND q.campaign_key='".adm_prospector_active_campaign()."'")->fetch()?:[];

        $rows=adm_db()->query("SELECT
            q.id queue_id,q.lead_id,q.recipient,q.subject,q.status queue_status,
            q.scheduled_at,q.sent_at,q.last_error,q.updated_at queue_updated_at,
            l.name,l.category,l.city,l.state,l.score,l.status lead_status,l.email,
            pi.ai_analysis_json,pi.ai_model,pi.analyzed_at,pi.updated_at intelligence_updated_at,
            ".($v3?$savedDraftSql:'0')." AS saved_v2_approved
          FROM prospector_outreach_queue q
          JOIN prospector_leads l ON l.id=q.lead_id
          LEFT JOIN prospector_intelligence pi ON pi.lead_id=q.lead_id
          WHERE q.channel='email'
            AND q.campaign_key='".adm_prospector_active_campaign()."'
          ORDER BY
            FIELD(q.status,'sending','pending','failed','sent','cancelled'),
            l.score DESC,q.scheduled_at ASC,q.id DESC
          LIMIT ".$limit)->fetchAll()?:[];

        $out=[];
        foreach($rows as $row){
            $analysis=json_decode((string)($row['ai_analysis_json']??''),true);
            if(!is_array($analysis)) $analysis=[];
            $outreach=is_array($analysis['outreach']??null)?$analysis['outreach']:[];
            $hasAnalysis=!empty($analysis);
            $hasV2=$v3?!empty($row['saved_v2_approved'])
                :(string)($outreach['template']??'')==='professional_opportunity_v2';
            $emailReady=$v3
                ?$hasV2 && trim((string)($row['subject']??''))!==''
                :($hasV2
                    && trim((string)($outreach['email_subject']??''))!==''
                    && trim((string)($outreach['email_body']??''))!=='');

            $queueStatus=(string)($row['queue_status']??'pending');
            $stage='waiting';
            $stageLabel='Aguardando análise';
            if($queueStatus==='sending'){
                $stage='sending';$stageLabel='Enviando';
            }elseif($queueStatus==='sent'){
                $stage='sent';$stageLabel='Enviado';
            }elseif($queueStatus==='failed'){
                $stage='failed';$stageLabel='Falha isolada';
            }elseif($queueStatus==='cancelled'){
                $stage='cancelled';$stageLabel='Cancelado';
            }elseif($hasV2 && $emailReady){
                $stage='ready';$stageLabel='Pronto para envio';
            }elseif($hasAnalysis){
                $stage='preparing';$stageLabel='Preparando V2';
            }

            $out[]=[
                'lead_id'=>(int)($row['lead_id']??0),
                'name'=>(string)($row['name']??''),
                'category'=>(string)($row['category']??''),
                'city'=>(string)($row['city']??''),
                'state'=>(string)($row['state']??''),
                'score'=>(int)($row['score']??0),
                'lead_status'=>(string)($row['lead_status']??'new'),
                'email'=>(string)($row['email']??$row['recipient']??''),
                'has_analysis'=>$hasAnalysis,
                'analysis_at'=>(string)($row['analyzed_at']??''),
                'has_v2'=>$hasV2,
                'model'=>(string)($outreach['model']??$row['ai_model']??''),
                'email_ready'=>$emailReady,
                'subject'=>(string)($v3?($row['subject']??''):($outreach['email_subject']??$row['subject']??'')),
                'queue_status'=>$queueStatus,
                'scheduled_at'=>(string)($row['scheduled_at']??''),
                'sent_at'=>(string)($row['sent_at']??''),
                'last_error'=>(string)($row['last_error']??''),
                'stage'=>$stage,
                'stage_label'=>$stageLabel,
            ];
        }

        foreach($emptySummary as $key=>$default) $emptySummary[$key]=(int)($summary[$key]??0);
        return ['summary'=>$emptySummary,'rows'=>$out];
    }catch(Throwable $e){
        adm_log('PROSPECTOR_OPPORTUNITY_PANEL_ERROR',['error'=>mb_substr($e->getMessage(),0,1200)]);
        return ['summary'=>$emptySummary,'rows'=>[]];
    }
}

/**
 * Shared production diagnostic, displayed in Oportunidades and E-mails.
 * Safety release requires a separate explicit provider-authorization attestation.
 */
function adm_prospector_delivery_status_panel(): void
{
    require_once __DIR__.'/prospector_delivery_readiness.php';
    try{
        $delivery=adm_prospector_delivery_readiness();
    }catch(Throwable $e){
        adm_log('PROSPECTOR_DELIVERY_READINESS_VIEW_ERROR',['error'=>mb_substr($e->getMessage(),0,220)]);
        $delivery=['ready'=>false,'summary'=>'Diagnóstico indisponível. Verifique os logs do Worker e a conexão do banco.','checks'=>[],'last_sent_label'=>'','guardian'=>['safety_paused'=>true],'queue'=>['confirmed'=>0]];
    }
    ?>
    <section class="panel prospector-delivery-diagnostic" data-prospector-delivery>
      <div class="panel-head">
        <div>
          <span class="eyebrow">SAÚDE DA AUTOMAÇÃO · DADOS REAIS</span>
          <h2>Pronto para enviar?</h2>
          <p>Leitura direta do banco de produção: cron, Guardião, remetentes, cotas e fila elegível. Esta checagem não envia mensagens.</p>
        </div>
        <div class="prospector-delivery-actions">
          <span class="pill <?=!empty($delivery['ready'])?'on':'warn'?>" data-delivery-chip><?=!empty($delivery['waiting'])?'AGUARDANDO PROPOSTAS':(!empty($delivery['ready'])?'CONDIÇÕES PRONTAS':'VERIFICAR BLOQUEIOS')?></span>
          <button type="button" class="btn ghost" data-delivery-refresh>Verificar agora</button>
        </div>
      </div>
      <input type="hidden" data-delivery-csrf value="<?=adm_e(adm_csrf())?>">
      <p class="prospector-delivery-summary" data-delivery-summary role="status" aria-live="polite"><?=adm_e((string)($delivery['summary']??''))?></p>
      <div class="prospector-delivery-grid" data-delivery-checks>
        <?php foreach((array)($delivery['checks']??[]) as $check): ?>
        <article class="prospector-delivery-item <?=($check['status']??'')==='waiting'?'is-waiting':(($check['status']??'')==='ok'?'is-ready':'is-blocked')?>">
          <div class="prospector-delivery-item-head"><strong><?=adm_e((string)($check['title']??''))?></strong><span><?=($check['status']??'')==='waiting'?'◷ AGUARDANDO':(($check['status']??'')==='ok'?'✓ OK':'! BLOQUEADO')?></span></div>
          <p><?=adm_e((string)($check['detail']??''))?></p>
        </article>
        <?php endforeach; ?>
      </div>
      <p class="prospector-delivery-history" data-delivery-last-sent><?=adm_e((string)($delivery['last_sent_label']??''))?></p>
      <form method="post" class="prospector-delivery-release-form" data-delivery-release-form <?=!empty($delivery['guardian']['safety_paused'])?'':'hidden'?>>
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
        <input type="hidden" name="mode" value="guardian_release">
        <label class="prospector-delivery-release-confirm">
          <input type="checkbox" name="provider_released" value="1" required>
          Confirmo que o provedor atualmente utilizado liberou os envios de prospecção e que somente destinatários realmente confirmados serão contatados.
        </label>
        <button class="btn ghost" type="submit" data-delivery-release-button>Reativar envios somente para contatos confirmados</button>
        <span class="prospector-delivery-release-feedback" data-delivery-release-feedback role="status" aria-live="polite">A reativação não envia e-mails agora e não ignora bloqueios por bounce, descadastro ou limite.</span>
      </form>
      <form method="post" class="prospector-delivery-release-form" data-delivery-pipeline-enable-form <?=!empty($delivery['pipeline_released'])?'hidden':''?>>
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
        <label class="prospector-delivery-release-confirm"><input type="checkbox" name="provider_released" value="1" required> Confirmo que o provedor permite esta modalidade de contato comercial.</label>
        <label class="prospector-delivery-release-confirm"><input type="checkbox" name="contact_eligibility" value="1" required> Confirmo a elegibilidade legal dos contatos B2B e que descadastros e bloqueios serão respeitados.</label>
        <button type="submit" class="btn primary" data-delivery-pipeline-enable-button>Ativar envio automático das propostas premium V2</button>
        <span data-delivery-pipeline-feedback role="status" aria-live="polite">Ao ativar, somente rascunhos V2 já aprovados e destinatários confirmados entram na nova campanha. A fila histórica permanece isolada.</span>
      </form>
      <form method="post" class="prospector-delivery-release-form" data-delivery-pipeline-pause-form <?=empty($delivery['pipeline_released'])?'hidden':''?>>
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
        <button type="submit" class="btn ghost" data-delivery-pipeline-pause-button>Pausar propostas automáticas</button>
        <span data-delivery-pipeline-pause-feedback role="status" aria-live="polite">A pausa preserva os contatos e as propostas já preparadas.</span>
      </form>
      <p class="prospector-delivery-zero-warning" data-delivery-zero-warning <?=(int)($delivery['queue']['confirmed']??0)===0?'':'hidden'?>>Nenhum destinatário confirmado para envio. O Prospector pode validar e classificar automaticamente, inclusive contatos Gmail, sem revisão manual por mensagem. A validação gratuita não comprova a existência da caixa. <a href="<?=adm_e(adm_url('prospector-guardian'))?>#higiene-emails">Configurar validação profissional automática no Guardião</a>. O envio só ocorrerá quando houver destinatários confirmados, sem supressões e com o provedor autorizado.</p>
      <p class="prospector-delivery-footnote">A confirmação SMTP verifica a autenticação, mas não prova entrega. O disparo real continua sujeito à reputação do provedor, confirmação de destinatário e Guardião.</p>
    </section>

    <?php
}

/**
 * Painel de rastreio comercial. Nenhuma acao altera a fila ou usa APIs pagas.
 * Disponivel tanto em Oportunidades quanto na Central de E-mails.
 */
function adm_prospector_outreach_audit_panel(): void
{
    require_once __DIR__.'/prospector_outreach_audit.php';
    $audit=adm_prospector_outreach_audit_snapshot(80);
    $familyLabels=[
        'sem_detalhe'=>'Sem motivo técnico registrado',
        'proposta_ou_identidade'=>'Rascunho, proposta ou identidade',
        'transporte_ou_autenticacao'=>'SMTP, transporte ou autenticação (indício)',
        'validacao_do_contato'=>'Validação de destinatário (indício)',
        'cotas_ou_limites'=>'Cotas ou limites (indício)',
        'guardiao_ou_suppressao'=>'Guardião ou supressão (indício)',
        'outros_a_investigar'=>'Outras falhas a investigar'
    ];
    ?>
    <section class="panel" id="prospector-auditoria-fila">
      <div class="panel-head">
        <div>
          <span class="eyebrow">AUDITORIA DE PROSPECÇÃO · SOMENTE LEITURA</span>
          <h2>Por que as propostas não entram na fila?</h2>
          <p>Este diagnóstico cruza rascunhos aprovados, confirmação da caixa, risco, supressão e histórico. Nenhum registro é reenviado ou revalidado aqui.</p>
        </div>
        <a class="btn ghost" href="<?=adm_e(adm_url('prospector-opportunity'))?>#prospector-auditoria-fila">Atualizar auditoria</a>
      </div>
      <?php if(empty($audit['drafts_ok'])): ?>
        <p class="muted"><?=adm_e((string)($audit['drafts_error']??'Diagnostico indisponivel.'))?></p>
      <?php else: ?>
        <p class="muted"><strong><?=intval($audit['drafts_sampled']??0)?></strong> rascunho(s) V2 concluído(s) examinado(s)<?=!empty($audit['drafts_truncated'])?' · amostra limitada aos 80 mais recentes':''?>. Um rascunho não equivale a uma proposta autorizada para SMTP.</p>
        <?php if(!empty($audit['drafts'])): ?>
          <div class="prospector-module-table-wrap">
            <table class="prospector-module-table">
              <thead><tr><th>Empresa</th><th>Nicho</th><th>Impedimento identificado</th><th>Registro</th></tr></thead>
              <tbody>
              <?php foreach(array_slice((array)$audit['drafts'],0,40) as $draft): ?>
                <tr>
                  <td><strong><?=adm_e((string)$draft['company'])?></strong></td>
                  <td><?=adm_e((string)$draft['segment'])?></td>
                  <td><span class="prospector-stage-tag <?=($draft['reason_code']??'')==='preflight_final'?'waiting':'failed'?>"><?=adm_e((string)$draft['reason_label'])?></span></td>
                  <td>
                    <?php if((int)($draft['lead_id']??0)>0): ?>
                    <a class="row-action" href="<?=adm_e(adm_url('prospector-portfolio',['lead'=>(int)$draft['lead_id']]))?>">Histórico</a>
                    <?php else: ?>—<?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php else: ?>
          <p class="muted">Nenhum rascunho V2 concluído foi encontrado no recorte atual. Verifique Peneira, Diagnóstico e Guardião.</p>
        <?php endif; ?>
        <p class="muted">O estado "sem veto identificado" exige preflight final e autorização do provedor. Esta tabela não libera o envio.</p>
      <?php endif; ?>
    </section>
    <section class="panel" id="prospector-auditoria-historico">
      <div class="panel-head">
        <div>
          <span class="eyebrow">ARQUIVO · NÃO REENVIAR</span>
          <h2>Falhas antigas por causa e campanha</h2>
          <p>Totais derivados do banco de histórico de e-mail. Classificação aproximada pela mensagem de erro, não por comprovante de rejeição SMTP.</p>
        </div>
      </div>
      <?php if(empty($audit['history_ok'])): ?>
        <p class="muted"><?=adm_e((string)($audit['history_error']??'Historico indisponivel.'))?></p>
      <?php else: ?>
        <p class="muted"><strong><?=number_format((int)$audit['failure_total'],0,',','.')?></strong> registro(s) com estado failed no histórico de e-mail; todos permanecem arquivados, sem reativação automática.</p>
        <div class="prospector-module-table-wrap">
          <table class="prospector-module-table">
            <thead><tr><th>Categoria indicativa de falha</th><th>Registros</th></tr></thead>
            <tbody>
              <?php foreach((array)$audit['failure_families'] as $family): ?>
                <tr><td><?=adm_e($familyLabels[(string)$family['family_code']]??'Outros a investigar')?></td><td><strong><?=number_format((int)$family['total'],0,',','.')?></strong></td></tr>
              <?php endforeach; ?>
              <?php if(empty($audit['failure_families'])): ?><tr><td colspan="2">Nenhuma falha de e-mail registrada.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
        <div class="prospector-module-table-wrap">
          <table class="prospector-module-table">
            <thead><tr><th>Campanha</th><th>Total</th><th>Falhas</th><th>Enviados</th><th>Cancelados</th></tr></thead>
            <tbody>
              <?php foreach((array)$audit['campaigns'] as $campaign): ?>
                <tr>
                  <td><?=adm_e((string)$campaign['campaign_key'])?><?=((string)$campaign['campaign_key']===(string)$audit['active_campaign'])?' · atual':''?></td>
                  <td><?=number_format((int)$campaign['total'],0,',','.')?></td>
                  <td><?=number_format((int)$campaign['failed'],0,',','.')?></td>
                  <td><?=number_format((int)$campaign['sent'],0,',','.')?></td>
                  <td><?=number_format((int)$campaign['cancelled'],0,',','.')?></td>
                </tr>
              <?php endforeach; ?>
              <?php if(empty($audit['campaigns'])): ?><tr><td colspan="5">Nenhuma campanha histórica registrada.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
        <p class="muted">Os enviados representam status no banco, não confirmação de entrega ao destinatário. Falhas da fila não devem ser confundidas com hard bounces do provedor.</p>
      <?php endif; ?>
    </section>
    <?php
}

function adm_prospector_approach_panel(): void
{
    $available = true;
    try {
        $rows = adm_prospector_approach_recent();
    } catch (Throwable $e) {
        adm_log('PROSPECTOR_APPROACH_PANEL_ERROR', ['error' => $e->getMessage()]);
        $rows = [];
        $available = false;
    }

    $steps = ['mail_intelligence' => 'E-mail Inteligente', 'guardian' => 'Guardião', 'approach' => 'Abordagem'];
    $states = [
        'pending' => 'Na fila', 'processing' => 'Em análise', 'waiting' => 'Aguardando confirmação',
        'blocked' => 'Retido', 'failed' => 'Falha de processamento', 'done' => 'Concluído',
    ];
    $reasons = [
        'invalid_diagnosis_contact' => 'O diagnóstico não contém um contato válido.',
        'contact_changed' => 'O cadastro ou o e-mail mudou desde o diagnóstico.',
        'prior_contact' => 'A empresa ou o endereço já tem histórico de abordagem.',
        'suppressed' => 'O destinatário consta na lista de supressão.',
        'titan_bounce' => 'A Titan registrou rejeição para este endereço.',
        'mail_risk' => 'O E-mail Inteligente apontou risco elevado.',
        'mailbox_blocked' => 'A verificação da caixa registrou bloqueio ou endereço inválido.',
        'mailbox_confirmation_required' => 'A caixa precisa de confirmação independente.',
        'mailbox_confirmation_expired' => 'A confirmação da caixa precisa ser renovada.',
        'duplicate_draft' => 'Já existe um rascunho para este endereço.',
        'draft_unavailable' => 'A proposta do diagnóstico está incompleta.',
        'not_configured' => 'O validador profissional ainda precisa ser configurado no Guardião.',
        'daily_cap' => 'A cota interna de validação foi atingida. O Guardião tentará novamente no próximo período.',
        'verifalia_no_free_credits' => 'Créditos diários gratuitos da Verifalia esgotados. Retomada automática após a renovação, sem consumir créditos pagos.',
        'verifalia_pending' => 'Verificação Verifalia em processamento. A consulta ao resultado será retomada sem novo consumo de crédito.',
        'commercial_priority_low' => 'Empresa qualificada, mas a Cotativa reservou os créditos gratuitos para oportunidades com maior prioridade comercial. Sem gasto de API neste contato.',
        'balance_unavailable' => 'Não foi possível consultar o saldo gratuito da Verifalia. Nenhuma nova validação foi contratada.',
        'verifalia_api_unavailable' => 'Verifalia temporariamente indisponível. Nova checagem automática agendada.',
        'provider_no_credits' => 'O provedor informou falta de créditos.',
        'verifier_busy' => 'O validador está ocupado com outro contato.',
        'provider_unavailable' => 'O provedor de validação está indisponível.',
        'invalid_response' => 'O provedor retornou uma resposta inválida.',
        'curl_unavailable' => 'O servidor não consegue consultar o provedor de validação.',
    ];
    ?>
    <section class="panel" id="prospector-approach">
      <div class="panel-head">
        <div>
          <h2>Preparação da abordagem</h2>
          <p>Empresas diagnosticadas passam pelo E-mail Inteligente e pelo Guardião. A Cotativa compara as oportunidades antes de consumir créditos da Verifalia; Gmail não perde pontos. Rascunhos ficam disponíveis para revisão interna.</p>
        </div>
        <form method="post">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="prospector_validate_now">
          <button type="submit" class="btn primary">Validar agora</button>
        </form>
      </div>
      <?php if (!$available): ?>
        <p role="status">A preparação está temporariamente indisponível.</p>
      <?php elseif (!$rows): ?>
        <div class="prospector-premium-empty"><strong>Aguardando diagnósticos concluídos.</strong></div>
      <?php else: ?>
        <div class="prospector-module-table-wrap">
          <table class="prospector-module-table">
            <thead><tr><th>Empresa</th><th>Etapa</th><th>Situação</th><th>Detalhes</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row):
                $step = (string)$row['step_name'];
                $status = (string)$row['step_status'];
                $result = json_decode((string)$row['result_json'], true);
                $draft = $step === 'approach' && $status === 'done';
                $company=json_decode((string)($row['company_json']??''),true);
                $nicheGate=is_array($company) && function_exists('adm_prospector_niche_send_gate')
                    ?adm_prospector_niche_send_gate((string)$row['segment'],$company)
                    :['allowed'=>false,'detail'=>'Evidência de nicho indisponível.'];
                $nicheReview=$draft && empty($nicheGate['allowed']);
                $reason = ($result['status'] ?? '') === $status ? (string)($result['reason'] ?? '') : '';
                $verification = (string)($result['verification_reason'] ?? '');
                if ($status==='waiting' && $verification!=='') {
                    $reason = $verification;
                }
                $error = (string)($row['last_error'] ?? '');
                if ($status==='pending' || $status==='failed') {
                    $reason = isset($reasons[$error]) ? $error : $reason;
                }
                $tag = $status === 'done' ? 'ready'
                    : (in_array($status, ['blocked','failed'], true) ? 'failed' : 'waiting');
            ?>
              <tr>
                <td><strong><?=adm_e((string)$row['company_name'])?></strong><small><?=adm_e((string)$row['segment'])?></small></td>
                <td><?=adm_e($steps[$step] ?? $step)?></td>
                <td><span class="prospector-stage-tag <?=$tag?>"><?=adm_e($draft ? 'Rascunho interno' : ($states[$status] ?? $status))?></span></td>
                <td>
                  <?php if ($draft): ?>
                    <?php if($nicheReview): ?>
                      <strong><?=adm_e((string)($nicheGate['detail']??'Revisar pertinência do nicho.'))?></strong>
                      <small>Alerta informativo: este rascunho já passou pela qualificação anterior. Confira o texto antes de enviar; a melhoria de nicho será aplicada antes de novos créditos.</small>
                    <?php endif;?>
                    <details>
                      <summary><?=adm_e((string)($result['subject'] ?? 'Ver rascunho'))?></summary>
                      <p><?=nl2br(adm_e((string)($result['body'] ?? '')))?></p>
                    </details>
                    <form method="post" action="/admin/?page=prospector-opportunity#prospector-approach" style="margin-top:10px">
                      <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                      <input type="hidden" name="action" value="prospector_send_prepared_now">
                      <input type="hidden" name="approach_job_id" value="<?=intval($row['approach_job_id']??0)?>">
                      <button type="submit" class="btn primary">Enviar proposta agora</button>
                      <small>Somente esta empresa, se a caixa já estiver confirmada e o Guardião/SMTP liberados. Sem nova consulta Verifalia.</small>
                    </form>
                  <?php else: ?>
                    <?=adm_e($reasons[$reason] ?? (str_starts_with($reason,'zerobounce_') || $reason==='already_decided'
                        ? 'A validação foi inconclusiva. O endereço precisa de revisão.' : '—'))?>
                    <?php if(isset($result['priority_score'])): ?>
                      <small>Prioridade para validação: <?=intval($result['priority_score'])?>/100 (mínimo 80). Nota indicativa, não probabilidade de fechamento.</small>
                      <?php if(!empty($result['priority_evidence']) && is_array($result['priority_evidence'])): ?>
                        <details><summary>Critérios da priorização</summary>
                          <ul><?php foreach(array_slice($result['priority_evidence'],0,9) as $evidence): ?>
                            <li><?=adm_e((string)$evidence)?></li>
                          <?php endforeach;?></ul>
                        </details>
                      <?php endif;?>
                    <?php endif;?>
                    <?php if (in_array($status,['waiting','pending'],true) && !empty($row['next_at'])): ?>
                      <small>Nova checagem a partir de <?=adm_e(adm_prospector_fmt_dt((string)$row['next_at']))?></small>
                    <?php endif; ?>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
    <?php
}

function adm_view_prospector_opportunity(): void
{
    adm_prospector_module_assets();
    $pipeline=adm_prospector_opportunity_pipeline(240);
    $summary=(array)($pipeline['summary']??[]);
    $rows=(array)($pipeline['rows']??[]);

    adm_prospector_module_header('AGENTE OPORTUNIDADE','Abordagens comerciais','Revise os rascunhos internos, veja as retenções e consulte o histórico de envios.','Agente Oportunidade');
    ?>
    <?php adm_prospector_pipeline_nav('prospector-opportunity'); ?>
    <?php adm_prospector_approach_panel(); ?>
    <?php adm_prospector_crm_quick_lookup(); ?>
    <?php adm_prospector_delivery_status_panel(); ?>
    <?php adm_prospector_outreach_audit_panel(); ?>
    <section class="prospector-center-kpis">
      <article><span>Na fila</span><strong><?=number_format((int)($summary['active']??0),0,',','.')?></strong><small>aguardando ou enviando</small></article>
      <article class="warn"><span>Aguardando análise</span><strong><?=number_format((int)($summary['awaiting_analysis']??0),0,',','.')?></strong><small>ainda sem análise comercial</small></article>
      <article><span>Preparando V2</span><strong><?=number_format((int)($summary['preparing_v2']??0),0,',','.')?></strong><small>análise pronta, abordagem em preparo</small></article>
      <article class="good"><span>Preparadas</span><strong><?=number_format((int)($summary['prepared']??0),0,',','.')?></strong><small>Template Profissional V2</small></article>
      <article><span>Enviadas</span><strong><?=number_format((int)($summary['sent']??0),0,',','.')?></strong><small>primeiro contato enviado</small></article>
      <article class="<?=((int)($summary['failed']??0)>0)?'warn':''?>"><span>Falhas</span><strong><?=number_format((int)($summary['failed']??0),0,',','.')?></strong><small>precisam de atenção</small></article>
    </section>

    <section class="panel">
      <div class="panel-head prospector-opportunity-panel-head">
        <div>
          <h2>Histórico da fila de envios</h2>
        </div>
        <div class="prospector-opportunity-filter">
          <label for="prospector-opportunity-stage">Mostrar</label>
          <select id="prospector-opportunity-stage">
            <option value="">Todos os estados</option>
            <option value="waiting">Aguardando análise</option>
            <option value="preparing">Preparando V2</option>
            <option value="ready">Pronto para envio</option>
            <option value="sending">Enviando</option>
            <option value="sent">Enviado</option>
            <option value="failed">Falha</option>
            <option value="cancelled">Cancelado</option>
          </select>
        </div>
      </div>

      <?php if(!$rows): ?>
        <div class="prospector-premium-empty"><strong>Nenhuma oportunidade na fila.</strong><span>Esta área acompanha o histórico da fila de envios.</span></div>
      <?php else: ?>
        <div class="prospector-module-table-wrap">
          <table class="prospector-module-table prospector-opportunity-table">
            <thead><tr><th>Empresa</th><th>Score</th><th>Análise</th><th>Oportunidade V2</th><th>E-mail</th><th>Estado</th></tr></thead>
            <tbody id="prospector-opportunity-body">
            <?php foreach($rows as $row): ?>
              <tr data-opportunity-stage="<?=adm_e((string)$row['stage'])?>">
                <td>
                  <strong><?=adm_e((string)$row['name'])?></strong>
                  <small><?=adm_e((string)($row['email']?:'sem e-mail'))?></small>
                  <?php if(trim((string)$row['city'])!==''): ?><small><?=adm_e((string)$row['city'])?><?=trim((string)$row['state'])!==''?' · '.adm_e((string)$row['state']):''?></small><?php endif; ?>
                </td>
                <td><b class="prospector-score-mini"><?=intval($row['score']??0)?></b></td>
                <td>
                  <?php if(!empty($row['has_analysis'])): ?>
                    <span class="prospector-stage-tag ready">Concluída</span>
                    <small><?=adm_e(adm_prospector_fmt_dt((string)($row['analysis_at']??'')))?></small>
                  <?php else: ?>
                    <span class="prospector-stage-tag waiting">Aguardando</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if(!empty($row['has_v2'])): ?>
                    <span class="prospector-stage-tag ready">V2 pronta</span>
                    <small><?=adm_e((string)($row['model']?:'modelo disponível'))?></small>
                  <?php elseif(!empty($row['has_analysis'])): ?>
                    <span class="prospector-stage-tag preparing">Preparando</span>
                  <?php else: ?>
                    <span class="prospector-stage-tag waiting">Aguardando análise</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if(!empty($row['email_ready'])): ?>
                    <span class="prospector-stage-tag ready">Pronto</span>
                    <small><?=adm_e(mb_substr((string)($row['subject']??''),0,70))?></small>
                  <?php else: ?>
                    <span class="prospector-stage-tag waiting">Aguardando V2</span>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="prospector-stage-tag <?=adm_e((string)$row['stage'])?>"><?=adm_e((string)$row['stage_label'])?></span>
                  <?php if((string)$row['queue_status']==='sent'): ?>
                    <small><?=adm_e(adm_prospector_fmt_dt((string)($row['sent_at']??'')))?></small>
                  <?php elseif((string)$row['queue_status']==='failed' && trim((string)$row['last_error'])!==''): ?>
                    <small title="<?=adm_e((string)$row['last_error'])?>"><?=adm_e(mb_substr((string)$row['last_error'],0,80))?></small>
                    <small>Registro arquivado · sem reenvio automático. Próximas propostas continuam.</small>
                  <?php else: ?>
                    <small>Fila: <?=adm_e(adm_prospector_fmt_dt((string)($row['scheduled_at']??'')))?></small>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="prospector-opportunity-foot">
          <span>Exibindo até <?=count($rows)?> oportunidades priorizadas da fila.</span>
          <strong id="prospector-opportunity-visible"><?=count($rows)?> visíveis</strong>
        </div>
      <?php endif; ?>
    </section>

    <section class="panel">
      <div class="panel-head"><div><span class="eyebrow">PADRÃO COMERCIAL</span><h2>O que o prospect recebe</h2></div><span class="pill on">TEMPLATE V2</span></div>
      <div class="prospector-opportunity-rules">
        <article><strong>1. Contexto</strong><p>Encontramos a empresa enquanto pesquisávamos aquele segmento e região.</p></article>
        <article><strong>2. Valor</strong><p>Pequenas empresas podem começar com investimento acessível e crescer aos poucos.</p></article>
        <article><strong>3. Oferta</strong><p>Site a partir de R$ 500 + Google Ads a partir de R$ 18/dia de mídia.</p></article>
        <article><strong>4. CTA</strong><p>Conversa objetiva para mostrar por onde começar.</p></article>
      </div>
    </section>

    <?php if($rows): ?>
    <script>
    (function(){
      var select=document.getElementById('prospector-opportunity-stage');
      var body=document.getElementById('prospector-opportunity-body');
      var visible=document.getElementById('prospector-opportunity-visible');
      if(!select||!body) return;
      select.addEventListener('change',function(){
        var wanted=select.value,count=0;
        body.querySelectorAll('tr[data-opportunity-stage]').forEach(function(row){
          var show=!wanted||row.getAttribute('data-opportunity-stage')===wanted;
          row.hidden=!show;
          if(show) count++;
        });
        if(visible) visible.textContent=count+' visíveis';
      });
    })();
    </script>
    <?php endif; ?>
    <?php
}

function adm_prospector_queue_rows(string $mode,int $limit=100): array
{
    if(!adm_table_exists('prospector_outreach_queue')) return [];
    $limit=max(1,min(300,$limit));
    $where="1=1";
    if($mode==='initial') $where="q.campaign_key='".adm_prospector_active_campaign()."'";
    elseif($mode==='followup') $where="q.campaign_key LIKE 'professional_opportunity_followup_%'";
    try{
        return adm_db()->query("SELECT q.*,l.name,l.score,l.status lead_status FROM prospector_outreach_queue q
          JOIN prospector_leads l ON l.id=q.lead_id WHERE ".$where."
          ORDER BY FIELD(q.status,'pending','sending','failed','sent','cancelled'),q.scheduled_at ASC,q.id DESC LIMIT ".$limit)->fetchAll()?:[];
    }catch(Throwable){return [];}
}

function adm_view_prospector_sends(): void
{
    adm_prospector_module_assets();
    $auto=adm_prospector_autopilot_summary();
    $wa=adm_prospector_whatsapp_summary();
    $responses=adm_prospector_responses_summary();
    $pendingWa=adm_prospector_whatsapp_pending(80);
    $ready=adm_prospector_whatsapp_ready(120);
    $waFollowupReady=adm_prospector_whatsapp_followup_ready(120);
    $emailRows=adm_prospector_queue_rows('initial',240);
    $emailPending=count(array_filter($emailRows,static fn($r)=>(string)$r['status']==='pending'));
    $followRows=adm_prospector_queue_rows('followup',240);
    $followPending=count(array_filter($followRows,static fn($r)=>(string)$r['status']==='pending'));
    $labels=['new'=>'Novo','analyzing'=>'Analisado','qualified'=>'Pronto para abordagem','prospected'=>'Abordagem iniciada','contacted'=>'Abordado','replied'=>'Respondeu','meeting'=>'Reunião','proposal'=>'Proposta','won'=>'Cliente','lost'=>'Perdido','discarded'=>'Descartado'];

    adm_prospector_module_header(
        'CENTRAL DE ENVIOS',
        'Contato comercial',
        'E-mail automatizado com controle e WhatsApp manual rastreado. No WhatsApp, um clique abre a conversa e já registra o envio.',
        'Operação multicanal'
    );
    ?>
    <section class="prospector-center-kpis">
      <article><span>E-mails hoje</span><strong><?=intval($auto['sent_today']??0)?></strong><small><?=intval($emailPending)?> aguardando na fila</small></article>
      <article class="good"><span>WhatsApp enviados</span><strong><?=intval($wa['sent_today']??0)?></strong><small>registrados no clique hoje</small></article>
      <article class="<?=intval($wa['pending_confirmation']??0)>0?'warn':''?>"><span>Pendências antigas</span><strong><?=intval($wa['pending_confirmation']??0)?></strong><small>abertos antes da regra de 1 clique</small></article>
      <article><span>Follow-ups e-mail</span><strong><?=$followPending?></strong><small>D+3 / D+7 pendentes</small></article>
      <article class="<?=count($waFollowupReady)>0?'good':''?>"><span>Follow-up WhatsApp</span><strong><?=count($waFollowupReady)?></strong><small>mensagem de valor pronta</small></article>
      <article class="good"><span>Respostas hoje</span><strong><?=intval($responses['replies_today']??0)?></strong><small>capturadas pelo Agente Respostas</small></article>
    </section>

    <section class="prospector-channel-grid">
      <article class="prospector-channel-card email">
        <div class="prospector-channel-icon">✉</div>
        <div><span>AGENTE E-MAIL</span><h3>Automático e controlado</h3><p>Fila, prioridade, limite diário, SMTP, follow-up e Guardião antes de cada envio.</p></div>
        <a class="btn ghost" href="<?=adm_e(adm_url('prospector-email'))?>">Abrir E-mails</a>
      </article>
      <article class="prospector-channel-card whatsapp">
        <div class="prospector-channel-icon">W</div>
        <div><span>AGENTE WHATSAPP</span><h3>Manual com histórico real</h3><p>O sistema prepara a mensagem. Ao abrir o WhatsApp, o envio já fica registrado na Timeline.</p></div>
        <span class="pill on">SEM DISPARO AUTOMÁTICO</span>
      </article>
    </section>

    <section class="panel prospector-action-panel">
      <div class="panel-head">
        <div><span class="eyebrow">FLUXO ANTERIOR</span><h2>WhatsApp abertos antes da regra de 1 clique</h2></div>
        <span class="pill <?=count($pendingWa)?'warn':'on'?>"><?=count($pendingWa)?> pendente(s)</span>
      </div>
      <?php if($pendingWa): ?>
      <div class="prospector-module-table-wrap"><table class="prospector-module-table"><thead><tr><th>Empresa</th><th>Telefone</th><th>Score</th><th>Aberto em</th><th>Status</th><th>Ações</th></tr></thead><tbody>
      <?php foreach($pendingWa as $lead): ?>
        <tr>
          <td><strong><?=adm_e((string)$lead['name'])?></strong><small><?=adm_e((string)$lead['category'])?> · <?=adm_e((string)$lead['city'])?></small></td>
          <td><?=adm_e((string)$lead['phone'])?></td>
          <td><b class="prospector-score-mini"><?=intval($lead['score']??0)?></b></td>
          <td><?=adm_e(adm_prospector_fmt_dt((string)$lead['last_opened']))?></td>
          <td><?=adm_e((string)($labels[(string)$lead['status']]??$lead['status']))?></td>
          <td class="prospector-send-actions">
            <form method="post" data-whatsapp-desktop-url="<?=adm_e(adm_prospector_whatsapp_url_for_lead($lead))?>">
              <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
              <input type="hidden" name="action" value="prospector_whatsapp_open">
              <input type="hidden" name="lead_id" value="<?=intval($lead['id'])?>">
              <button class="btn prospector-whatsapp" type="submit">Abrir WhatsApp Desktop · registrar enviado</button>
            </form>
            <a class="row-action" href="<?=adm_e(adm_url('prospector-portfolio',['lead'=>(int)$lead['id']]))?>">Timeline</a>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody></table></div>
      <?php else: ?>
        <div class="prospector-premium-empty"><strong>Tudo conferido.</strong><span>Nenhum WhatsApp aberto está aguardando confirmação de envio.</span></div>
      <?php endif; ?>
    </section>

    <section class="panel">
      <div class="panel-head"><div><span class="eyebrow">PRÓXIMAS AÇÕES</span><h2>Empresas prontas para contato manual</h2></div><span class="pill on"><?=count($ready)?> disponível(is)</span></div>
      <div class="prospector-send-ready-grid">
      <?php foreach(array_slice($ready,0,40) as $lead):
        $message=adm_prospector_whatsapp_message_for_lead($lead);
      ?>
        <article class="prospector-send-ready-card">
          <div class="prospector-send-ready-head">
            <div><strong><?=adm_e((string)$lead['name'])?></strong><small><?=adm_e((string)$lead['category'])?> · <?=adm_e((string)$lead['city'])?></small></div>
            <b class="prospector-score-mini"><?=intval($lead['score']??0)?></b>
          </div>
          <span class="prospector-stage-chip"><?=adm_e((string)($labels[(string)$lead['status']]??$lead['status']))?></span>
          <p><?=adm_e(mb_substr($message,0,210))?><?=mb_strlen($message)>210?'…':''?></p>
          <div class="prospector-send-ready-actions">
            <form method="post" data-whatsapp-desktop-url="<?=adm_e(adm_prospector_whatsapp_url_for_lead($lead,$message))?>">
              <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
              <input type="hidden" name="action" value="prospector_whatsapp_open">
              <input type="hidden" name="lead_id" value="<?=intval($lead['id'])?>">
              <button class="btn prospector-whatsapp" type="submit">Abrir WhatsApp Desktop</button>
            </form>
            <a class="row-action" href="<?=adm_e(adm_url('prospector-portfolio',['lead'=>(int)$lead['id']]))?>">Histórico</a>
          </div>
        </article>
      <?php endforeach; ?>
      <?php if(!$ready): ?><div class="prospector-premium-empty"><strong>Nenhuma abordagem manual pronta.</strong><span>O Agente Oportunidade alimentará esta área conforme novas empresas forem qualificadas.</span></div><?php endif; ?>
      </div>
    </section>

    <section class="panel">
      <div class="panel-head">
        <div>
          <span class="eyebrow">FOLLOW-UP DE VALOR</span>
          <h2>Segunda abordagem no WhatsApp</h2>
          <p class="muted">Empresas que já receberam a primeira mensagem e ainda não avançaram. O envio continua manual e só acontece quando você clicar.</p>
        </div>
        <span class="pill <?=count($waFollowupReady)?'on':''?>" data-whatsapp-followup-count><?=count($waFollowupReady)?> pronto(s)</span>
      </div>
      <div class="prospector-send-ready-grid">
      <?php foreach(array_slice($waFollowupReady,0,40) as $lead):
        $followMessage=adm_prospector_whatsapp_followup_message_for_lead($lead);
      ?>
        <article class="prospector-send-ready-card" data-whatsapp-followup-card>
          <div class="prospector-send-ready-head">
            <div>
              <strong><?=adm_e((string)$lead['name'])?></strong>
              <small><?=adm_e((string)$lead['category'])?> · <?=adm_e((string)$lead['city'])?></small>
            </div>
            <b class="prospector-score-mini"><?=intval($lead['score']??0)?></b>
          </div>
          <span class="prospector-stage-chip">1ª abordagem enviada em <?=adm_e(adm_prospector_fmt_dt((string)($lead['first_whatsapp_sent_at']??'')))?></span>
          <p><?=adm_e(mb_substr($followMessage,0,260))?><?=mb_strlen($followMessage)>260?'…':''?></p>
          <div class="prospector-send-ready-actions">
            <form method="post" data-whatsapp-desktop-url="<?=adm_e(adm_prospector_whatsapp_url_for_lead($lead,$followMessage))?>">
              <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
              <input type="hidden" name="action" value="prospector_whatsapp_followup_open">
              <input type="hidden" name="lead_id" value="<?=intval($lead['id'])?>">
              <button class="btn prospector-whatsapp" type="submit">Enviar follow-up no WhatsApp</button>
            </form>
            <a class="row-action" href="<?=adm_e(adm_url('prospector-portfolio',['lead'=>(int)$lead['id']]))?>">Histórico</a>
          </div>
        </article>
      <?php endforeach; ?>
      <?php if(!$waFollowupReady): ?>
        <div class="prospector-premium-empty">
          <strong>Nenhum follow-up pendente.</strong>
          <span>Quando uma primeira abordagem for enviada e a oportunidade continuar aberta, ela aparecerá aqui.</span>
        </div>
      <?php endif; ?>
      </div>
    </section>
    <?php
}

/**
 * Origin is the sender's recorded event metadata, never inferred from the
 * recipient or message subject. New vNext events use approved_pipeline.
 */
function adm_prospector_email_origin(string $source): array
{
    $source=strtolower(trim($source));
    if(in_array($source,['approved_pipeline','prospector_approved_pipeline_smtp'],true)){
        return ['origin'=>'automatic','label'=>'Automático · Premium V2'];
    }
    if(in_array($source,['autopilot','prospector_autopilot_smtp'],true)){
        return ['origin'=>'automatic','label'=>'Automático'];
    }
    if(in_array($source,['manual','prospector_internal_smtp'],true)){
        return ['origin'=>'manual','label'=>'Manual'];
    }
    return ['origin'=>'unknown','label'=>'Não identificado'];
}

function adm_prospector_email_sent_rows(int $limit=120): array
{
    if(!adm_table_exists('prospector_contact_events')||!adm_table_exists('prospector_leads')) return [];
    $limit=max(1,min(300,$limit));
    try{
        $rows=adm_db()->query("SELECT
            e.id,e.lead_id,e.recipient,e.subject,e.meta_json,e.occurred_at,
            l.name,l.score,l.status lead_status
          FROM prospector_contact_events e
          JOIN prospector_leads l ON l.id=e.lead_id
          WHERE e.channel='email' AND e.event_type='sent'
          ORDER BY e.occurred_at DESC,e.id DESC
          LIMIT ".$limit)->fetchAll()?:[];
    }catch(Throwable $e){
        adm_log('PROSPECTOR_EMAIL_SENT_ROWS_ERROR',['error'=>$e->getMessage()]);
        return [];
    }
    foreach($rows as &$row){
        $meta=json_decode((string)($row['meta_json']??'{}'),true);
        if(!is_array($meta)) $meta=[];
        $origin=adm_prospector_email_origin((string)($meta['source']??''));
        $row['origin']=$origin['origin'];
        $row['origin_label']=$origin['label'];
        $row['sender']=strtolower(trim((string)($meta['sender']??'')));
        $row['score']=(int)($row['score']??0);
    }
    unset($row);
    return $rows;
}

function adm_prospector_email_sent_today(): int
{
    if(!adm_table_exists('prospector_contact_events')) return 0;
    try{
        return (int)(adm_db()->query("SELECT COUNT(*) FROM prospector_contact_events
            WHERE channel='email' AND event_type='sent' AND DATE(occurred_at)=CURDATE()")->fetchColumn()?:0);
    }catch(Throwable $e){
        adm_log('PROSPECTOR_EMAIL_SENT_TODAY_ERROR',['error'=>$e->getMessage()]);
        return 0;
    }
}

/** Campos completos por remetente; senhas jamais são exibidas novamente. */
function adm_prospector_sender_transport_fields(array $sender=[]): void
{
    $t=(array)($sender['transport']??[]);
    $id=(int)($sender['id']??0);
    $email=(string)($sender['email']??'');
    $provider=(string)($t['provider']??'custom');
    $fields=[
      ['sender_smtp_host','smtp_host','Servidor SMTP','smtp.seudominio.com','text'],
      ['sender_smtp_port','smtp_port','Porta SMTP','465','number'],
      ['sender_smtp_username','smtp_username','Usuário SMTP','email@dominio.com','email'],
      ['sender_imap_host','imap_host','Servidor IMAP','imap.seudominio.com','text'],
      ['sender_imap_port','imap_port','Porta IMAP','993','number'],
      ['sender_imap_username','imap_username','Usuário IMAP','email@dominio.com','email']
    ];
    ?>
    <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
    <input type="hidden" name="action" value="prospector_email_sender_save">
    <input type="hidden" name="sender_id" value="<?=$id?>">
    <div class="prospector-mail-form-grid">
      <label class="prospector-mail-wide">
        <span>E-mail remetente <?=$id>0?'(endereço preservado)':''?></span>
        <input type="email" name="sender_email" value="<?=adm_e($email)?>" placeholder="nome@seudominio.com" <?=$id>0?'readonly':''?> required autocomplete="off">
      </label>
      <label>
        <span>Provedor de e-mail</span>
        <select name="sender_provider" data-prospector-provider>
          <?php foreach(['titan'=>'Titan','cpanel'=>'cPanel / HostGator','gmail'=>'Google Workspace','microsoft365'=>'Microsoft 365','custom'=>'Outro / Personalizado'] as $value=>$label): ?>
            <option value="<?=adm_e($value)?>" <?=$provider===$value?'selected':''?>><?=adm_e($label)?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>
        <span>Nome exibido aos clientes</span>
        <input name="sender_from_name" maxlength="120" value="<?=adm_e((string)($t['from_name']??'Cotativa'))?>" required>
      </label>
      <h3 class="prospector-mail-wide">Saída · SMTP</h3>
      <?php foreach(array_slice($fields,0,3) as [$name,$key,$label,$hint,$type]): ?>
      <label><span><?=adm_e($label)?></span>
        <input name="<?=adm_e($name)?>" type="<?=adm_e($type)?>" value="<?=adm_e((string)($t[$key]??($key==='smtp_port'?'465':'')))?>" placeholder="<?=adm_e($hint)?>" <?=$type==='number'?'min="1" max="65535"':''?> required autocomplete="off">
      </label>
      <?php endforeach; ?>
      <label><span>Criptografia SMTP</span>
        <select name="sender_smtp_encryption">
          <?php foreach(['ssl'=>'SSL/TLS (465)','tls'=>'STARTTLS (587)'] as $value=>$label): ?>
          <option value="<?=$value?>" <?=(string)($t['smtp_encryption']??'ssl')===$value?'selected':''?>><?=$label?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label><span>Senha SMTP <?=$id>0?'(vazio = manter)':'(obrigatória)'?></span>
        <input name="sender_password" type="password" maxlength="1024" placeholder="<?=$id>0?'Manter senha atual':'Senha ou senha de aplicativo'?>" autocomplete="new-password" <?=$id>0?'':'required'?>>
      </label>
      <div class="prospector-mail-connection prospector-mail-wide" data-mail-test-section="smtp">
        <div class="prospector-mail-connection-copy">
          <strong>Verificar conexão de saída</strong>
          <small>Somente autenticação SMTP. Nenhum e-mail é enviado.</small>
        </div>
        <button class="btn ghost" type="button" data-mail-preview-test="smtp">Testar SMTP</button>
        <span class="prospector-mail-connection-status" data-mail-feedback="smtp" role="status" aria-live="polite">Aguardando teste</span>
      </div>
      <h3 class="prospector-mail-wide">Entrada · IMAP</h3>
      <?php foreach(array_slice($fields,3,3) as [$name,$key,$label,$hint,$type]): ?>
      <label><span><?=adm_e($label)?></span>
        <input name="<?=adm_e($name)?>" type="<?=adm_e($type)?>" value="<?=adm_e((string)($t[$key]??($key==='imap_port'?'993':'')))?>" placeholder="<?=adm_e($hint)?>" <?=$type==='number'?'min="1" max="65535"':''?> required autocomplete="off">
      </label>
      <?php endforeach; ?>
      <label><span>Criptografia IMAP</span>
        <select name="sender_imap_encryption">
          <?php foreach(['ssl'=>'SSL/TLS (993)','tls'=>'STARTTLS (143)'] as $value=>$label): ?>
          <option value="<?=$value?>" <?=(string)($t['imap_encryption']??'ssl')===$value?'selected':''?>><?=$label?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label><span>Senha IMAP (opcional)</span>
        <input name="sender_imap_password" type="password" maxlength="1024" placeholder="Vazio = mesma senha SMTP" autocomplete="new-password">
      </label>
      <label><span>Limite desta conta / 24h</span>
        <input name="sender_daily_limit" type="number" min="1" max="100" value="<?=intval($sender['daily_limit']??adm_prospector_email_daily_limit())?>" required>
      </label>
      <div class="prospector-mail-connection prospector-mail-wide" data-mail-test-section="imap">
        <div class="prospector-mail-connection-copy">
          <strong>Verificar conexão de entrada</strong>
          <small>Somente login IMAP. Nenhuma mensagem é lida ou alterada.</small>
        </div>
        <button class="btn ghost" type="button" data-mail-preview-test="imap">Testar IMAP</button>
        <span class="prospector-mail-connection-status" data-mail-feedback="imap" role="status" aria-live="polite">Aguardando teste</span>
      </div>
    </div>
    <p class="prospector-mail-hint">Salvar mantém o histórico e pausa esta caixa até que você teste SMTP e IMAP e a ative manualmente. O bloqueio global do Guardião permanece em vigor. Senhas ficam criptografadas e não são exibidas no painel.</p>
    <div class="prospector-mail-savebar">
      <button class="btn primary" type="submit" data-mail-save-button><?=$id>0?'Salvar configuração da conta':'+ Cadastrar conta'?></button>
      <button class="btn ghost prospector-mail-inline-toggle" type="button"
        data-mail-inline-toggle data-mail-active="<?=!empty($sender['active'])?'1':'0'?>" <?=$id>0?'':'hidden'?>>
        <?=!empty($sender['active'])?'Pausar conta':'Ativar conta'?>
      </button>
      <span class="prospector-mail-save-status" data-mail-save-feedback role="status" aria-live="polite">Os testes são independentes e não disparam e-mails.</span>
      <span class="prospector-mail-save-status" data-mail-toggle-feedback role="status" aria-live="polite"><?php if($id>0 && empty($sender['active']) && (empty($sender['smtp_test_ok_at']) || empty($sender['imap_test_ok_at']))): ?>Para ativar: teste <?=empty($sender['smtp_test_ok_at'])?'SMTP':''?><?=empty($sender['smtp_test_ok_at']) && empty($sender['imap_test_ok_at'])?' e ':''?><?=empty($sender['imap_test_ok_at'])?'IMAP':''?>.<?php endif; ?></span>
    </div>
    <?php
}

function adm_view_prospector_email(): void
{
    adm_prospector_module_assets();
    $auto=adm_prospector_autopilot_summary();
    $rows=adm_prospector_queue_rows('initial',160);
    $sentRows=adm_prospector_email_sent_rows(160);
    $senders=function_exists('adm_prospector_email_senders')?adm_prospector_email_senders(false):[];
    $testDestinations=adm_prospector_smtp_test_destinations($senders);
    $testSources=array_values(array_filter($senders,static fn(array $s): bool=>
        (int)($s['id']??0)>0 && !empty($s['active']) && !empty($s['available'])
        && !empty($s['smtp_test_ok_at']) && !empty($s['imap_test_ok_at'])
    ));
    $lastSmtpTest=adm_prospector_smtp_test_last();
    $dailyLimit=adm_prospector_email_daily_limit();
    $globalQuota=adm_prospector_email_global_window();
    $capacity=function_exists('adm_prospector_email_sender_capacity')
        ?adm_prospector_email_sender_capacity()
        :['active_senders'=>0,'available_senders'=>0,'capacity_total'=>0,'sent_current_windows'=>0,'remaining_total'=>0];
    $pending=count(array_filter($rows,static fn($r)=>(string)$r['status']==='pending'));
    $failed=count(array_filter($rows,static fn($r)=>(string)$r['status']==='failed'));

    adm_prospector_module_header(
        'AGENTE E-MAIL',
        'Fila, remetentes e entregas',
        'Configure cada remetente com seu provedor, SMTP e IMAP próprios. Testes de autenticação e limites são individuais.',
        'Agente E-mail'
    );
    ?>
    <?php if((bool)adm_setting('prospector_email_safety_paused',true)):?>
    <section class="panel prospector-email-hygiene-alert">
      <strong>Envios de prospecção suspensos para proteger o domínio.</strong>
      <p>A verificação dos endereços antigos está disponível no Guardião. Nenhum SMTP de prospecção, incluindo envios manuais, será liberado até a confirmação de retorno do provedor.</p>
      <a class="btn ghost" href="<?=adm_e(adm_url('prospector-guardian'))?>#higiene-emails">Abrir peneira de e-mails</a>
    </section>
    <?php endif;?>
    <?php adm_prospector_delivery_status_panel(); ?>
    <?php adm_prospector_outreach_audit_panel(); ?>
    <section class="prospector-center-kpis">
      <article><span>Na fila</span><strong><?=$pending?></strong><small>primeiros contatos</small></article>
      <article class="good"><span>Remetentes ativos</span><strong data-mail-active-kpi><?=intval($capacity['active_senders']??0)?></strong><small><?=intval($dailyLimit)?> por conta / 24h</small></article>
      <article><span>Capacidade</span><strong><?=number_format((int)($capacity['capacity_total']??0),0,',','.')?></strong><small>máximo da prospecção / 24h</small></article>
      <article><span>Já usados</span><strong><?=number_format((int)($capacity['sent_current_windows']??0),0,',','.')?></strong><small>somando as janelas individuais</small></article>
      <article class="good"><span>Disponíveis</span><strong><?=number_format((int)($capacity['remaining_total']??0),0,',','.')?></strong><small>respeitando cota conjunta</small></article>
      <article class="<?=$failed>0?'warn':''?>"><span>Falhas</span><strong><?=$failed?></strong><small>exigem atenção</small></article>
    </section>

    <section class="panel prospector-email-limit-panel" id="limite-envios">
      <div class="panel-head">
        <div>
          <span class="eyebrow">CONTROLE DE ENVIOS</span>
          <h2>Limites de envios seguros</h2>
          <p>O provedor informou um teto de 100 e-mails por dia. A Cotativa aplica um limite individual de até 100 por caixa e um limite geral para a prospecção somando todos os remetentes, com janela móvel de 24 horas. O padrão geral é 80 para preservar margem.</p>
        </div>
        <span class="pill on">EDITÁVEL</span>
      </div>
      <form method="post" class="prospector-email-limit-form">
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
        <input type="hidden" name="action" value="prospector_email_limit_save">
        <label for="prospector-daily-limit">
          <span>E-mails / remetente / 24h (máximo 100)</span>
          <input id="prospector-daily-limit" name="daily_limit" type="number" min="1" max="100" step="1" inputmode="numeric" value="<?=intval($dailyLimit)?>" required>
        </label>
        <button type="submit" class="btn primary">Salvar limite</button>
      </form>
      <form method="post" class="prospector-email-limit-form" style="margin-top:12px">
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
        <input type="hidden" name="action" value="prospector_email_global_limit_save">
        <label for="prospector-global-limit">
          <span>Limite conjunto de prospecção / 24h</span>
          <input id="prospector-global-limit" name="global_limit" type="number" min="1" max="100" step="1" inputmode="numeric" value="<?=intval($globalQuota['limit'])?>" required>
        </label>
        <button type="submit" class="btn primary">Salvar limite geral</button>
      </form>
      <p class="prospector-email-limit-note"><strong>Consumo conjunto:</strong> <?=intval($globalQuota['sent'])?> / <?=intval($globalQuota['limit'])?> e-mail(s) nas últimas 24 horas; <?=intval($globalQuota['remaining'])?> restante(s). O limite geral inclui apenas os envios rastreados pelo Prospector. Mensagens externas, Financeiro e Diagnósticos podem consumir a cota da hospedagem separadamente. O histórico não é zerado ao salvar. Com a pausa de segurança ativada, nenhum e-mail de prospecção é enviado.</p>
    </section>

    <section class="panel prospector-sender-panel" id="caixas">
      <div class="panel-head">
        <div>
          <span class="eyebrow">REMETENTES</span>
          <h2>Caixas do Agente E-mail</h2>
          <p>Cada conta usa seu próprio provedor, servidor SMTP e IMAP, portas, autenticação e senha. Após salvar, teste os dois protocolos antes de ativar os envios.</p>
        </div>
        <span class="pill on"><b data-mail-active-count><?=intval($capacity['active_senders']??0)?></b> ativo(s)</span>
      </div>

      <details class="prospector-mail-account-new" open>
        <summary><strong>+ Adicionar nova caixa de e-mail</strong><small>Configurar SMTP, IMAP e provedor sem alterar o Finance Lab</small></summary>
        <form method="post" class="prospector-mail-account-form" data-mail-form data-mail-clean="0">
          <?php adm_prospector_sender_transport_fields(); ?>
        </form>
      </details>

      <?php if($senders): ?>
      <div class="prospector-module-table-wrap">
        <table class="prospector-module-table prospector-sender-table">
          <thead><tr><th>Remetente</th><th>Uso</th><th>Janela iniciada</th><th>Renova em</th><th>Status</th><th></th></tr></thead>
          <tbody>
          <?php foreach($senders as $sender):
            $window=(array)($sender['window']??[]);
            $active=!empty($sender['active']);
            $paused=!empty($sender['paused']);
            $remaining=(int)($window['remaining']??0);
            $hasPassword=!empty($sender['password_configured']);
            $passwordSource=(string)($sender['password_source']??($hasPassword?'individual':'missing'));
            $statusLabel=!$active?'Pausado':(!$hasPassword?'Senha pendente':($paused?'Espera automática':($remaining<=0?((int)($window['sent']??0)).'/'.((int)($window['limit']??$dailyLimit)):'Ativo')));
            $statusClass=(!$active||!$hasPassword||$paused||$remaining<=0)?'warn':'on';
          ?>
            <tr>
              <td>
                <strong><?=adm_e((string)$sender['email'])?></strong>
                <small>Cadastrado em <?=adm_e(adm_prospector_fmt_dt((string)($sender['registered_at']??'')))?> · <?=adm_e(strtoupper((string)(($sender['transport']['provider']??'legado'))))?> · <?=$passwordSource==='individual'?'senha individual':($passwordSource==='shared'?'senha compartilhada':'sem senha')?></small>
                <small data-mail-row-tests>SMTP: <?=!empty($sender['smtp_test_ok_at'])?'testado':'pendente'?> · IMAP: <?=!empty($sender['imap_test_ok_at'])?'testado':'pendente'?></small>
                <?php if(!empty($sender['last_error'])):
                  $oldDraftWarning=str_contains((string)$sender['last_error'],'Rascunho V2 ou identidade da empresa ficou desatualizado.');
                  $senderDisplay=$oldDraftWarning
                    ?'Aviso anterior da fila de propostas (não é falha SMTP/IMAP): '.(string)$sender['last_error']
                    :(string)$sender['last_error'];
                ?>
                  <small class="prospector-sender-error" title="<?=adm_e($senderDisplay)?>"><?=adm_e(mb_substr($senderDisplay,0,160))?></small>
                <?php endif; ?>
              </td>
              <td>
                <strong><?=intval($window['sent']??0)?> / <?=intval($window['limit']??$dailyLimit)?></strong>
                <small><?=intval($remaining)?> disponível(is)</small>
              </td>
              <td><?=adm_e(adm_prospector_fmt_dt((string)($window['window_start']??'')))?></td>
              <td><strong><?=adm_e(adm_prospector_fmt_dt((string)($window['window_end']??'')))?></strong><small>reset automático</small></td>
              <td><span class="pill <?=$statusClass?>" data-mail-row-state><?=adm_e($statusLabel)?></span></td>
              <td>
                <?php if((int)($sender['id']??0)>0): ?>
                <div class="prospector-mail-actions">
                  <?php foreach(['smtp'=>'Testar SMTP','imap'=>'Testar IMAP'] as $protocol=>$label): ?>
                  <form method="post" class="prospector-mail-row-test" data-mail-row-test>
                    <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                    <input type="hidden" name="action" value="prospector_email_sender_test">
                    <input type="hidden" name="sender_id" value="<?=intval($sender['id'])?>">
                    <input type="hidden" name="protocol" value="<?=$protocol?>">
                    <button class="btn ghost" type="submit"><?=adm_e($label)?></button>
                    <span class="prospector-mail-row-status" data-mail-row-feedback role="status" aria-live="polite"></span>
                  </form>
                  <?php endforeach; ?>
                  <form method="post" class="prospector-mail-row-toggle" data-mail-row-toggle>
                    <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                    <input type="hidden" name="action" value="prospector_email_sender_toggle">
                    <input type="hidden" name="sender_id" value="<?=intval($sender['id'])?>">
                    <input type="hidden" name="sender_active" value="<?=$active?'0':'1'?>">
                    <button class="btn ghost" type="submit" data-mail-toggle-button><?=$active?'Pausar':'Ativar'?></button>
                    <span class="prospector-mail-row-status" data-mail-row-activation-feedback role="status" aria-live="polite"></span>
                  </form>
                </div>
                <?php endif; ?>
              </td>
            </tr>
            <tr class="prospector-mail-edit-row"><td colspan="6">
              <details class="prospector-mail-account-edit">
                <summary>Editar provedor e SMTP / IMAP de <?=adm_e((string)$sender['email'])?></summary>
                <form method="post" class="prospector-mail-account-form" data-mail-form data-mail-clean="1">
                  <?php adm_prospector_sender_transport_fields($sender); ?>
                </form>
              </details>
            </td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php else: ?>
        <div class="prospector-premium-empty"><strong>Nenhum remetente cadastrado.</strong><span>Adicione a primeira caixa para liberar o envio automático.</span></div>
      <?php endif; ?>
    </section>

    <section class="panel prospector-smtp-self-test" id="teste-smtp-real">
      <div class="panel-head">
        <div>
          <span class="eyebrow">DIAGNÓSTICO DE ENTREGA · SMTP REAL</span>
          <h2>Enviar e-mail de teste</h2>
          <p>Como no Finance Lab, envie uma mensagem real e confira a caixa de entrada. Aqui o remetente será uma das contas próprias do Prospector, com SMTP e IMAP já autenticados.</p>
        </div>
        <span class="pill on">TESTE CONTROLADO</span>
      </div>
      <div class="prospector-smtp-self-test-guide">
        <span><strong>1.</strong> Selecione a conta que vai enviar</span>
        <span><strong>2.</strong> Escolha outra caixa já cadastrada</span>
        <span><strong>3.</strong> Confira o recebimento no webmail</span>
      </div>
      <?php if($testSources && $testDestinations): ?>
      <form method="post" class="prospector-smtp-self-test-form"
        onsubmit="return confirm('Enviar um e-mail real de teste entre suas próprias caixas? Esta ação consome cota, mas não libera o envio de prospecção.');">
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
        <input type="hidden" name="action" value="prospector_smtp_self_test_send">
        <div class="prospector-smtp-self-test-fields">
          <label>
            <span>Enviar pela conta</span>
            <select name="sender_id" required>
              <?php foreach($testSources as $sender): ?>
                <option value="<?=intval($sender['id'])?>"><?=adm_e((string)$sender['email'])?> · <?=intval($sender['window']['remaining']??0)?> disponível(is)</option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>
            <span>Receber na caixa de teste</span>
            <select name="recipient" required>
              <?php foreach($testDestinations as $recipient): ?>
                <option value="<?=adm_e($recipient)?>"><?=adm_e($recipient)?></option>
              <?php endforeach; ?>
            </select>
          </label>
        </div>
        <label class="prospector-smtp-self-test-consent">
          <input type="checkbox" name="confirm_test" value="1" required>
          <span>Confirmo que controlo a caixa de destino e quero enviar <strong>uma mensagem real</strong>.</span>
        </label>
        <div class="prospector-smtp-self-test-footer">
          <button class="btn primary" type="submit"><span aria-hidden="true">✉</span> Enviar teste SMTP agora</button>
          <span>Máximo de 3 testes por conta a cada 24h, respeitando também a cota individual e geral.</span>
        </div>
      </form>
      <?php else: ?>
        <div class="prospector-premium-empty">
          <strong>Não há contas prontas para um teste real.</strong>
          <span>Ative uma conta com SMTP e IMAP testados, confirme a senha individual e verifique a cota disponível. O envio da fila comercial continua suspenso.</span>
          <a class="btn ghost" href="#caixas">Ver caixas configuradas</a>
        </div>
      <?php endif; ?>
      <?php if(!empty($lastSmtpTest['sent_at'])): ?>
        <div class="prospector-smtp-self-test-last" role="status">
          <strong>Último envio aceito pelo SMTP</strong>
          <span><?=adm_e((string)($lastSmtpTest['sender']??''))?> → <?=adm_e((string)($lastSmtpTest['recipient']??''))?></span>
          <small><?=adm_e(adm_prospector_fmt_dt((string)$lastSmtpTest['sent_at']))?> · confira o webmail para confirmar a entrega.</small>
        </div>
      <?php endif; ?>
      <p class="prospector-smtp-self-test-notice">Este teste não usa listas de empresas, não altera o estado do Guardião, não confirma a validade de e-mails externos e não libera a fila antiga. Os testes de autenticação SMTP/IMAP acima continuam independentes.</p>
    </section>

    <section class="panel">
      <div class="panel-head"><div><span class="eyebrow">HISTÓRICO REAL</span><h2>Envios realizados</h2></div><span class="pill on"><?=count($sentRows)?> recente(s)</span></div>
      <?php if($sentRows): ?>
      <div class="prospector-module-table-wrap"><table class="prospector-module-table"><thead><tr><th>Empresa</th><th>Destinatário</th><th>Remetente</th><th>Score</th><th>Enviado em</th><th>Origem</th></tr></thead><tbody>
      <?php foreach($sentRows as $row): ?><tr>
        <td><strong><?=adm_e((string)$row['name'])?></strong><small><?=adm_e((string)$row['subject'])?></small></td>
        <td><?=adm_e((string)$row['recipient'])?></td>
        <td><?=adm_e((string)($row['sender']?:'SMTP anterior'))?></td>
        <td><?=intval($row['score']??0)?></td>
        <td><?=adm_e(adm_prospector_fmt_dt((string)$row['occurred_at']))?></td>
        <td><span class="pill <?=($row['origin']??'manual')==='automatic'?'on':''?>"><?=adm_e((string)$row['origin_label'])?></span></td>
      </tr><?php endforeach; ?>
      </tbody></table></div>
      <?php else: ?>
      <div class="prospector-premium-empty"><strong>Nenhum envio registrado ainda.</strong><span>Os primeiros contatos reais aparecerão aqui.</span></div>
      <?php endif; ?>
    </section>

    <section class="panel">
      <div class="panel-head"><div><span class="eyebrow">FILA AUTOMÁTICA</span><h2>Primeiros contatos aguardando processamento</h2></div><span class="pill on">6 por ciclo</span></div>
      <div class="prospector-module-table-wrap"><table class="prospector-module-table"><thead><tr><th>Empresa</th><th>Destinatário</th><th>Score</th><th>Agendado</th><th>Remetente</th><th>Status</th></tr></thead><tbody>
      <?php foreach($rows as $row): ?><tr>
        <td><strong><?=adm_e((string)$row['name'])?></strong></td>
        <td><?=adm_e((string)$row['recipient'])?></td>
        <td><?=intval($row['score']??0)?></td>
        <td><?=adm_e(adm_prospector_fmt_dt((string)$row['scheduled_at']))?></td>
        <td><?=adm_e((string)($row['sender_email']??'—'))?></td>
        <td><?=adm_e((string)$row['status'])?></td>
      </tr><?php endforeach; ?>
      </tbody></table></div>
    </section>
    <?php
}

function adm_view_prospector_followup(): void
{
    adm_prospector_module_assets();
    $rows=adm_prospector_queue_rows('followup',160);
    $pending=array_values(array_filter($rows,static fn($r)=>(string)$r['status']==='pending'));
    $due=array_values(array_filter($pending,static fn($r)=>strtotime((string)$r['scheduled_at'])<=time()));
    $sent=array_values(array_filter($rows,static fn($r)=>(string)$r['status']==='sent'));
    adm_prospector_module_header('AGENTE FOLLOW-UP','Régua D+3 / D+7','Acompanha empresas sem retorno e para automaticamente quando o lead avança.','Agente Follow-up');
    ?>
    <section class="prospector-center-kpis">
      <article><span>Agendados</span><strong><?=count($pending)?></strong><small>D+3 e D+7</small></article>
      <article class="<?=count($due)?'warn':''?>"><span>Prontos agora</span><strong><?=count($due)?></strong><small>scheduled_at vencido</small></article>
      <article><span>Já enviados</span><strong><?=count($sent)?></strong><small>follow-ups concluídos</small></article>
      <article class="good"><span>Regra</span><strong>STOP</strong><small>respondeu/proposta/cliente/descartado</small></article>
    </section>
    <section class="panel"><div class="panel-head"><div><span class="eyebrow">AGENDA</span><h2>Próximos follow-ups</h2></div></div>
      <div class="prospector-module-table-wrap"><table class="prospector-module-table"><thead><tr><th>Empresa</th><th>Etapa</th><th>Data</th><th>Status lead</th><th>Fila</th></tr></thead><tbody>
      <?php foreach($rows as $row): $stage=str_contains((string)$row['campaign_key'],'d3')?'D+3':'D+7'; ?>
      <tr><td><strong><?=adm_e((string)$row['name'])?></strong><small><?=adm_e((string)$row['recipient'])?></small></td><td><?=$stage?></td><td><?=adm_e(adm_prospector_fmt_dt((string)$row['scheduled_at']))?></td><td><?=adm_e((string)$row['lead_status'])?></td><td><?=adm_e((string)$row['status'])?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    </section>
    <?php
}

function adm_view_prospector_responses(): void
{
    adm_prospector_module_assets();
    $summary=adm_prospector_responses_summary();
    $perPage=60;
    $inboxPage=max(1,min(10000,(int)($_GET['inbox_page']??1)));
    $total=adm_prospector_inbound_total();
    $totalPages=max(1,(int)ceil($total/$perPage));
    $inboxPage=min($inboxPage,$totalPages);
    $items=adm_prospector_recent_inbound($perPage,($inboxPage-1)*$perPage);
    $labels=[
      'reply'=>'Resposta','interested'=>'Interessado','later'=>'Falar depois',
      'auto_reply'=>'Automática','bounce_hard'=>'Bounce definitivo','bounce_soft'=>'Bounce temporário',
      'optout'=>'Descadastro','not_interested'=>'Sem interesse'
    ];
    $forwardLabels=[
      'sent'=>'Encaminhado','pending'=>'Pendente','failed'=>'Falha no envio',
      'review'=>'Verificar envio','legacy'=>'Histórico anterior','skipped'=>'Não encaminhar',
      'sending'=>'Encaminhando'
    ];
    $enabled=(bool)adm_setting('prospector_inbound_forward_enabled',true);
    $status=!empty($summary['last_error'])?'attention':(!empty($summary['enabled'])?'active':'paused');
    adm_prospector_module_header(
        'AGENTE RESPOSTAS',
        'Caixa de entrada comercial',
        'Clique em um assunto para ler a mensagem completa, sem sair do Admin. Apenas novas respostas comerciais reais são encaminhadas.',
        'Agente Respostas'
    );
    ?>
    <section class="prospector-center-kpis">
      <article class="<?=$status==='active'?'good':($status==='attention'?'warn':'')?>"><span>IMAP</span><strong><?=adm_e(strtoupper($status==='attention'?'ATENÇÃO':($status==='active'?'ATIVO':'PAUSADO')))?></strong><small><?=intval($summary['mailbox_count']??0)?> caixa(s) · última sincronização <?=adm_e(adm_prospector_fmt_dt((string)($summary['last_sync_at']??'')))?></small></article>
      <article class="good"><span>Respostas hoje</span><strong><?=intval($summary['replies_today']??0)?></strong><small>leads reconhecidos</small></article>
      <article class="<?=intval($summary['bounces_today']??0)>0?'warn':''?>"><span>Bounces hoje</span><strong><?=intval($summary['bounces_today']??0)?></strong><small>Guardião avalia automaticamente</small></article>
      <article><span>Saídas hoje</span><strong><?=intval($summary['optouts_today']??0)?></strong><small>opt-out / sem interesse</small></article>
      <article><span>Encaminhados hoje</span><strong><?=intval($summary['forwarded_today']??0)?></strong><small>para contato@cotativa.com</small></article>
    </section>

    <?php if(!empty($summary['last_error'])): ?>
      <section class="panel prospector-response-alert"><div class="panel-head"><div><span class="eyebrow">ATENÇÃO</span><h2>Leitura da caixa precisa de atenção</h2></div><span class="pill off">IMAP</span></div><p class="muted"><?=adm_e((string)$summary['last_error'])?></p></section>
    <?php endif; ?>

    <section class="panel prospector-inbound-status-panel">
      <div class="panel-head">
        <div><span class="eyebrow">RECEBIMENTOS FUTUROS</span><h2>Encaminhamento automático</h2></div>
        <span class="pill <?=$enabled?'on':'off'?>"><?=$enabled?'ATIVO':'PAUSADO'?></span>
      </div>
      <p class="muted">Apenas novas respostas humanas relacionadas a leads vão para <strong>contato@cotativa.com</strong>. Bounces e respostas automáticas permanecem no painel. Mensagens antigas não são reenviadas.</p>
      <div class="prospector-inbound-forward-summary">
        <span>Na fila: <strong><?=intval($summary['forward_pending']??0)?></strong></span>
        <span>Falhas: <strong><?=intval($summary['forward_failed']??0)?></strong></span>
        <span>Conferir: <strong><?=intval($summary['forward_review']??0)?></strong></span>
        <form method="post">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="prospector_inbound_forward_toggle">
          <input type="hidden" name="enabled" value="<?=$enabled?'0':'1'?>">
          <button type="submit" class="btn ghost"><?=$enabled?'Pausar encaminhamento':'Ativar encaminhamento'?></button>
        </form>
      </div>
    </section>

    <section class="panel">
      <div class="panel-head">
        <div><span class="eyebrow">SINCRONIZAÇÃO</span><h2>Respostas e devoluções</h2></div>
        <form method="post">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="prospector_responses_sync_now">
          <button class="btn primary" type="submit">Sincronizar agora</button>
        </form>
      </div>
      <div class="prospector-module-table-wrap"><table class="prospector-module-table"><thead><tr><th>Empresa</th><th>Caixa</th><th>Remetente</th><th>Assunto</th><th>Classificação</th><th>Recebido</th></tr></thead><tbody>
      <?php foreach($items as $item): ?>
        <tr>
          <td><strong><?=adm_e((string)($item['lead_name']??'Não relacionado'))?></strong><small><?=adm_e((string)($item['lead_status']??''))?></small></td>
          <td><?=adm_e((string)($item['mailbox_key']??'—'))?></td>
          <td><?=adm_e((string)($item['from_email']??'—'))?></td>
          <td>
            <button type="button" class="prospector-inbound-open" data-prospector-inbound-open data-message-id="<?=intval($item['id'])?>">
              <strong><?=adm_e((string)($item['subject']??'Sem assunto'))?></strong>
              <small><?=adm_e(mb_substr((string)($item['body_preview']??''),0,150))?></small>
            </button>
            <span class="prospector-inbound-forward-state state-<?=adm_e((string)($item['forward_state']??'legacy'))?>"><?=adm_e((string)($forwardLabels[(string)($item['forward_state']??'legacy')]??'Histórico'))?></span>
          </td>
          <td><span class="prospector-response-tag type-<?=adm_e((string)$item['classification'])?>"><?=adm_e((string)($labels[(string)$item['classification']]??$item['classification']))?></span></td>
          <td><?=adm_e(adm_prospector_fmt_dt((string)($item['received_at']??$item['processed_at']??'')))?></td>
        </tr>
      <?php endforeach; ?>
      <?php if(!$items): ?><tr><td colspan="6">Nenhuma resposta processada ainda.</td></tr><?php endif; ?>
      </tbody></table></div>
      <?php if($totalPages>1): ?>
        <nav class="prospector-inbound-pages" aria-label="Páginas de respostas">
          <span>Página <?=intval($inboxPage)?> de <?=intval($totalPages)?> · <?=intval($total)?> mensagens</span>
          <div>
            <?php if($inboxPage>1): ?><a class="btn ghost" href="<?=adm_e(adm_url('prospector-responses',['inbox_page'=>$inboxPage-1]))?>">← Mais recentes</a><?php endif; ?>
            <?php if($inboxPage<$totalPages): ?><a class="btn ghost" href="<?=adm_e(adm_url('prospector-responses',['inbox_page'=>$inboxPage+1]))?>">Mais antigas →</a><?php endif; ?>
          </div>
        </nav>
      <?php endif; ?>
    </section>

    <dialog id="prospector-inbound-dialog" class="prospector-inbound-dialog" aria-labelledby="prospector-inbound-dialog-title">
      <div class="prospector-inbound-modal">
        <header>
          <div><span class="eyebrow">E-MAIL ORIGINAL</span><h2 id="prospector-inbound-dialog-title" data-inbound-title>Mensagem recebida</h2></div>
          <button type="button" class="prospector-inbound-close" data-inbound-close aria-label="Fechar mensagem">×</button>
        </header>
        <p class="prospector-inbound-status" data-inbound-status>Carregando…</p>
        <div class="prospector-inbound-meta" data-inbound-meta></div>
        <div class="prospector-inbound-message" data-inbound-body></div>
        <section class="prospector-inbound-attachments" data-inbound-attachments></section>
        <footer>
          <a href="#" data-inbound-reply class="btn primary" hidden>Responder por e-mail</a>
          <button type="button" class="btn ghost" data-inbound-close>Fechar</button>
        </footer>
      </div>
    </dialog>
    <script src="<?=adm_e(adm_asset('prospector-inbound.js'))?>" defer></script>
    <?php
}


/** Links email replies and WhatsApp conversions to the same Prospector lead. */
function adm_prospector_crm_quick_lookup(): void
{
    ?>
    <section class="panel prospector-whatsapp-lookup">
      <div>
        <span class="eyebrow">CRM · RETORNOS PELO WHATSAPP</span>
        <h3>O cliente respondeu pelo WhatsApp?</h3>
        <p>Encontre a empresa pelo nome, e-mail ou telefone e registre o interesse ou o fechamento. Sem enviar novas mensagens.</p>
      </div>
      <form method="get" action="/admin/" class="prospector-whatsapp-search-form">
        <input type="hidden" name="page" value="prospector-portfolio">
        <label for="prospector-whatsapp-lookup-input" class="sr-only">Buscar empresa ou contato</label>
        <input id="prospector-whatsapp-lookup-input" type="search" name="q" placeholder="Nome, e-mail, telefone ou ID" maxlength="120" autocomplete="off">
        <button class="btn primary" type="submit">Localizar cliente</button>
      </form>
    </section>
    <?php
}

function adm_view_prospector_portfolio(): void
{
    adm_prospector_module_assets();
    $portfolio=adm_prospector_contact_portfolio(300);
    $labels=['new'=>'Novo','analyzing'=>'Analisado','qualified'=>'Pronto para abordagem','prospected'=>'Abordagem iniciada','contacted'=>'Abordado','replied'=>'Respondeu','meeting'=>'Reunião','proposal'=>'Proposta','won'=>'Cliente','lost'=>'Perdido','discarded'=>'Descartado'];
    $lookup=trim(mb_substr((string)($_GET['q']??''),0,120));
    $view=trim((string)($_GET['stage']??'all'));
    if(!in_array($view,['all','emailed','responded','interested','won'],true))$view='all';
    try{$crm=adm_prospector_crm_search($lookup,$view,80);}
    catch(Throwable $e){
        adm_log('PROSPECTOR_CRM_SEARCH_ERROR',['error'=>mb_substr($e->getMessage(),0,180)]);
        $crm=['query'=>$lookup,'view'=>$view,'rows'=>[],'matching'=>0,
            'total'=>0,'emailed'=>0,'responded'=>0,'contacted'=>0,
            'interested'=>0,'won'=>0,'error'=>true];
    }
    $selectedId=max(0,(int)($_GET['lead']??0));
    $selected=null;$timeline=[];
    if($selectedId>0){
        try{
            $st=adm_db()->prepare("SELECT * FROM prospector_leads WHERE id=? LIMIT 1");
            $st->execute([$selectedId]);
            $selected=$st->fetch()?:null;
        }catch(Throwable){}
        if($selected) $timeline=adm_prospector_lead_timeline($selectedId,160);
    }

    adm_prospector_module_header('AGENTE CARTEIRA','Carteira de Prospecção','Diferencie a base encontrada dos contatos realizados, respostas registradas e clientes fechados.','Agente Carteira');
    ?>

    <section class="panel prospector-crm-search-panel" id="crm-whatsapp-results">
      <div class="panel-head">
        <div>
          <span class="eyebrow">CRM · FUNIL COMERCIAL REAL</span>
          <h2>Da empresa encontrada ao cliente fechado</h2>
          <p>Empresas cadastradas não são propostas enviadas. Os indicadores abaixo separam contatos efetivos, respostas documentadas e negócios fechados, sem inventar conversões.</p>
        </div>
      </div>
      <div class="prospector-crm-funnel" aria-label="Indicadores reais do funil">
        <article><span>Base cadastrada</span><strong><?=number_format((int)($crm['total']??0),0,',','.')?></strong><small>Empresas encontradas, não contatadas necessariamente</small></article>
        <article><span>Contatos registrados</span><strong><?=number_format((int)($crm['contacted']??0),0,',','.')?></strong><small>Empresas únicas com e-mail enviado ou WhatsApp registrado</small></article>
        <article><span>E-mail enviado</span><strong><?=number_format((int)($crm['emailed']??0),0,',','.')?></strong><small>Empresas únicas com envio registrado, não entrega garantida</small></article>
        <article><span>Respostas registradas</span><strong><?=number_format((int)($crm['responded']??0),0,',','.')?></strong><small>Respostas humanas por e-mail ou interesse marcado no WhatsApp</small></article>
        <article><span>Clientes fechados</span><strong><?=number_format((int)($crm['won']??0),0,',','.')?></strong><small>Conversão confirmada no CRM</small></article>
      </div>
      <form method="get" action="/admin/" class="prospector-crm-search-form" role="search">
        <input type="hidden" name="page" value="prospector-portfolio">
        <input type="hidden" name="stage" value="<?=adm_e($view)?>">
        <label for="prospector-crm-q">Nome, e-mail, telefone ou ID</label>
        <div>
          <input id="prospector-crm-q" type="search" name="q" value="<?=adm_e($lookup)?>" placeholder="Ex.: empresa@gmail.com, nome da empresa, 1199…" maxlength="120">
          <button class="btn primary" type="submit">Pesquisar</button>
          <?php if($lookup!==''):?><a class="btn ghost" href="<?=adm_e(adm_url('prospector-portfolio',['stage'=>$view]))?>">Limpar busca</a><?php endif;?>
        </div>
      </form>
      <?php if($lookup!==''):?>
      <p class="prospector-crm-filter-notice" role="status"><strong>Filtro aplicado:</strong> “<?=adm_e($lookup)?>” · <?=number_format((int)($crm['matching']??0),0,',','.')?> encontrado(s) no filtro atual. <a href="<?=adm_e(adm_url('prospector-portfolio',['stage'=>$view]))?>">Mostrar sem pesquisa</a></p>
      <?php endif;?>
      <div class="prospector-crm-tabs" aria-label="Filtrar resultados da carteira">
        <a class="<?=$view==='all'?'is-active':''?>" href="<?=adm_e(adm_url('prospector-portfolio',['stage'=>'all','q'=>$lookup]))?>">Na base <b><?=intval($crm['total']??0)?></b></a>
        <a class="<?=$view==='emailed'?'is-active':''?>" href="<?=adm_e(adm_url('prospector-portfolio',['stage'=>'emailed','q'=>$lookup]))?>">E-mails enviados <b><?=intval($crm['emailed']??0)?></b></a>
        <a class="<?=$view==='responded'?'is-active':''?>" href="<?=adm_e(adm_url('prospector-portfolio',['stage'=>'responded','q'=>$lookup]))?>">Responderam <b><?=intval($crm['responded']??0)?></b></a>
        <a class="<?=$view==='interested'?'is-active':''?>" href="<?=adm_e(adm_url('prospector-portfolio',['stage'=>'interested','q'=>$lookup]))?>">Interesse no WhatsApp <b><?=intval($crm['interested']??0)?></b></a>
        <a class="<?=$view==='won'?'is-active':''?>" href="<?=adm_e(adm_url('prospector-portfolio',['stage'=>'won','q'=>$lookup]))?>">Clientes <b><?=intval($crm['won']??0)?></b></a>
      </div>
      <?php if(!empty($crm['error'])):?>
        <p class="prospector-crm-feedback" role="alert">Falha ao consultar a carteira. Consulte os logs do sistema; nenhum cadastro foi modificado.</p>
      <?php else: ?>
      <p class="muted" role="status"><?=number_format((int)($crm['matching']??0),0,',','.')?> resultado(s) neste filtro<?=intval($crm['matching']??0)>count($crm['rows']??[])?' · exibindo os primeiros '.count($crm['rows']):''?>. Os totais dos indicadores são da base completa; um resultado na busca não significa apenas um contato na carteira.</p>
      <p class="prospector-crm-data-note">“Responderam” inclui somente respostas registradas. Aberturas, cliques e interesses presumidos não são contabilizados como negócio fechado. Confira o histórico antes de classificar uma oportunidade.</p>
      <?php if(!empty($crm['rows'])): ?>
      <div class="prospector-portfolio-table-wrap">
        <table class="prospector-portfolio-table prospector-crm-table">
          <thead><tr><th>Empresa</th><th>E-mail / telefone</th><th>Contato e retorno</th><th>Etapa comercial</th><th>Resultado pelo WhatsApp</th></tr></thead>
          <tbody>
          <?php foreach($crm['rows'] as $lead): ?>
            <tr>
              <td><strong><?=adm_e((string)$lead['name'])?></strong>
                <small>#<?=intval($lead['id'])?> · <?=adm_e((string)($lead['city']??''))?> · score <?=intval($lead['score']??0)?></small>
                <a class="row-action" href="<?=adm_e(adm_url('prospector-portfolio',['lead'=>(int)$lead['id'],'q'=>$lookup,'stage'=>$view]))?>#crm-whatsapp-results">Histórico / Timeline</a>
              </td>
              <td><span><?=adm_e((string)($lead['email']??''))?></span><small><?=adm_e((string)($lead['phone']??''))?></small></td>
              <td><div class="prospector-crm-evidence">
                <?php if(!empty($lead['email_sent_recorded'])):?><small class="prospector-crm-evidence-on">E-mail enviado registrado</small><?php else:?><small>Sem envio de e-mail registrado</small><?php endif;?>
                <?php if(!empty($lead['response_recorded'])):?><small class="prospector-crm-evidence-on">Resposta registrada</small><?php else:?><small>Sem resposta registrada</small><?php endif;?>
              </div></td>
              <td><span class="prospector-portfolio-status status-<?=adm_e((string)$lead['status'])?>"><?=adm_e((string)($labels[(string)$lead['status']]??$lead['status']))?></span>
                <?php if(!empty($lead['whatsapp_interested']) && $lead['status']!=='won'):?><small class="prospector-crm-interest-tag">Interesse registrado no WhatsApp</small><?php endif;?>
                <?php if($lead['status']==='won' && ($lead['client_sync_status']??'')==='error'):?><small class="prospector-crm-sync-warning">Verificar vínculo no Billing</small><?php endif;?>
              </td>
              <td>
                <?php if($lead['status']!=='won'): ?>
                <form method="post" class="prospector-crm-outcome-form">
                  <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                  <input type="hidden" name="action" value="prospector_crm_whatsapp_outcome">
                  <input type="hidden" name="lead_id" value="<?=intval($lead['id'])?>">
                  <input type="hidden" name="return_query" value="<?=adm_e($lookup)?>">
                  <input type="hidden" name="return_view" value="<?=adm_e($view)?>">
                  <input type="text" name="note" maxlength="700" placeholder="Observação do retorno (opcional)" aria-label="Observação do atendimento pelo WhatsApp">
                  <div>
                    <button class="btn ghost" type="submit" name="decision" value="interested">Interessado no WhatsApp</button>
                    <button class="btn primary" type="submit" name="decision" value="won" onclick="return confirm('Confirmar que esta empresa realmente fechou negócio e deve virar cliente no Billing?')">Virou cliente</button>
                  </div>
                </form>
                <?php else: ?>
                  <span class="prospector-crm-won-tag">Cliente registrado</span>
                  <?php if((int)($lead['billing_client_id']??0)>0):?><small>Billing #<?=intval($lead['billing_client_id'])?></small><?php endif;?>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php else: ?><div class="prospector-portfolio-empty">Nenhuma empresa encontrada. Experimente parte do nome, e-mail ou telefone.</div><?php endif; ?>
      <?php endif; ?>
    </section>

    <?php if($selected): ?>
    <section class="panel prospector-timeline-panel">
      <div class="panel-head">
        <div><span class="eyebrow">TIMELINE COMERCIAL</span><h2><?=adm_e((string)$selected['name'])?></h2><p class="muted"><?=adm_e((string)$selected['email'])?> · <?=adm_e((string)($labels[(string)$selected['status']]??$selected['status']))?></p></div>
        <a class="btn ghost" href="<?=adm_e(adm_url('prospector-portfolio',['stage'=>$view,'q'=>$lookup]))?>#crm-whatsapp-results">Fechar timeline</a>
      </div>
      <div class="prospector-timeline">
        <?php foreach($timeline as $event): ?>
        <article class="timeline-event type-<?=adm_e((string)$event['type'])?>">
          <i></i>
          <div>
            <div><strong><?=adm_e((string)$event['title'])?></strong><time><?=adm_e(adm_prospector_fmt_dt((string)$event['at']))?></time></div>
            <?php if(!empty($event['detail'])): ?><p><?=adm_e((string)$event['detail'])?></p><?php endif; ?>
            <small><?=adm_e(strtoupper((string)$event['channel']))?></small>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

    <section class="panel prospector-contact-portfolio">
      <div class="panel-head"><div><span class="eyebrow">CRM COMERCIAL</span><h2><?=count($portfolio)?> empresa(s) acompanhada(s)</h2></div></div>
      <?php if($portfolio): ?><div class="prospector-portfolio-table-wrap"><table class="prospector-portfolio-table">
      <thead><tr><th>Empresa</th><th>Contato</th><th>1º envio</th><th>Contatos</th><th>Próximo passo</th><th>Status</th><th></th></tr></thead><tbody>
      <?php foreach($portfolio as $item): ?>
      <tr>
        <td><strong><?=adm_e((string)$item['name'])?></strong><small><?=adm_e((string)$item['category'])?> · <?=adm_e((string)$item['city'])?></small></td>
        <td>
        <?php if(!empty($item['email'])): ?><span><?=adm_e((string)$item['email'])?></span><?php if(!empty($item['gmail'])):?><em class="prospector-gmail-badge">GMAIL</em><?php endif;?><?php endif; ?>
        <?php if(!empty($item['phone'])): ?><small><?=adm_e((string)$item['phone'])?></small><?php endif; ?>
      </td>
        <td><strong><?=adm_e(adm_prospector_fmt_dt((string)$item['first_sent_at']))?></strong></td>
        <td><strong><?=intval($item['sent_count'])?></strong><small>envio(s)</small></td>
        <td><strong><?=adm_e((string)$item['next_action'])?></strong><small><?=!empty($item['next_followup_at'])?adm_e(adm_prospector_fmt_dt((string)$item['next_followup_at'])):'sem envio pendente'?></small></td>
        <td><span class="prospector-portfolio-status status-<?=adm_e((string)$item['status'])?>"><?=adm_e((string)($labels[(string)$item['status']]??$item['status']))?></span></td>
        <td><a class="row-action" href="<?=adm_e(adm_url('prospector-portfolio',['lead'=>(int)$item['id']]))?>">Ver timeline</a></td>
      </tr>
      <?php endforeach; ?></tbody></table></div><?php else:?><div class="prospector-portfolio-empty">Nenhum e-mail enviado ainda.</div><?php endif;?>
    </section>
    <?php
}

function adm_view_prospector_guardian(): void
{
    adm_prospector_module_assets();
    $auto=adm_prospector_autopilot_summary();
    $guard=adm_prospector_guardian_summary();
    $gate=adm_prospector_guardian_delivery_gate();
    $suppressed=adm_prospector_suppression_list(120);
    $hygiene=adm_prospector_email_hygiene_summary();
    $verifierCfg=adm_prospector_email_verifier_config();
    $verifaliaCfg=adm_prospector_verifalia_config();
    $verifaliaBalance=(array)adm_setting('prospector_verifalia_last_balance',[]);
    try{$mailIntel=adm_prospector_mail_intel_summary();}
    catch(Throwable $e){
        adm_log('MAIL_INTEL_SUMMARY_ERROR',['error'=>mb_substr($e->getMessage(),0,180)]);
        $mailIntel=['enabled'=>true,'batch_size'=>25,'processed'=>0,
            'screened'=>0,'review'=>0,'blocked'=>0,'pending'=>0,'last_cycle'=>'',
            'note'=>'Diagnóstico temporariamente indisponível. Consulte os logs.'];
    }
    $mailPaused=(bool)adm_setting('prospector_email_safety_paused',true);
    adm_prospector_module_header('AGENTE GUARDIÃO','Proteções comerciais','Duplicidade, bounce, descadastro, supressão e limites antes de qualquer novo envio.','Agente Guardião');
    ?>
    <section class="panel prospector-mail-intelligence" id="mail-intelligence" data-mail-intelligence>
      <div class="panel-head">
        <div>
          <span class="eyebrow">CAÇADOR · ANÁLISE AUTOMÁTICA DE RISCO</span>
          <h2>Mail Intelligence</h2>
          <p>Processa a fila em pequenos lotes, sem consumir créditos externos e sem enviar e-mails. Verifica sintaxe, MX, domínios descartáveis e contas genéricas. Passar nesta etapa <strong>não confirma</strong> a caixa nem autoriza o disparo.</p>
        </div>
        <?php $runLabels=['idle'=>'AGUARDANDO INÍCIO','running'=>'PROCESSANDO FILA','paused'=>'PAUSADO','completed'=>'CONCLUÍDO','error'=>'VERIFICAR ERRO']; ?>
        <span class="pill <?=($mailIntel['run_state']??'idle')==='running'?'on':'warn'?>" data-mail-intel-enabled-label><?=adm_e($runLabels[(string)($mailIntel['run_state']??'idle')]??'AGUARDANDO INÍCIO')?></span>
      </div>
      <?php $freeValidator=$mailIntel['capabilities']??[]; ?>
      <div class="prospector-free-validator" data-email-validator>
        <div class="prospector-free-validator-head">
          <div>
            <span class="eyebrow">COTATIVA EMAIL VALIDATOR · MOTOR GRATUITO</span>
            <h3>Validação local profissional</h3>
            <p>Domínios descartáveis, formato, DNS/MX e contas genéricas — sem créditos, sem mensagens SMTP e sem cobrança por endereço.</p>
          </div>
          <span class="pill on">R$ 0 · 100% local</span>
        </div>
        <div class="prospector-free-validator-modules">
          <article>
            <span>Mailchecker · MIT</span>
            <strong data-free-validator-domains><?=number_format((int)($freeValidator['mailchecker_domains']??0),0,',','.')?></strong>
            <small data-free-validator-mailchecker><?=!empty($freeValidator['mailchecker'])?'Domínios monitorados · instalado':'Base indisponível · verificar deploy'?></small>
          </article>
          <article>
            <span>PHP Email Validator · MIT</span>
            <strong data-free-validator-php><?=!empty($freeValidator['php_email_validator'])?'Detectado':'Opcional'?></strong>
            <small>Ativação por Composer no servidor, sem necessidade para a triagem local</small>
          </article>
          <article>
            <span>Reacher · MIT</span>
            <strong>Desativado</strong>
            <small>Exige servidor separado e porta 25. Nenhuma conexão SMTP será aberta aqui.</small>
          </article>
        </div>
        <form data-free-validator-test method="post">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <label for="free-email-test">Testar endereço sem enviar mensagens</label>
          <div class="prospector-free-validator-test-row">
            <input id="free-email-test" name="test_email" type="email" placeholder="contato@empresa.com.br" maxlength="190" autocomplete="off" required>
            <button class="btn ghost" type="submit">Verificar endereço</button>
          </div>
        </form>
        <div class="prospector-free-validator-result" data-free-validator-result role="status" aria-live="polite" hidden></div>
        <p class="muted"><strong>Importante:</strong> este teste não comprova que a caixa individual existe, não autoriza prospecção e não substitui os comprovantes ZeroBounce/NeverBounce solicitados pela Titan.</p>
      </div>
      <div class="prospector-mail-intel-grid">
        <article><span>Endereços analisados</span><strong data-mail-intel-stat="processed"><?=intval($mailIntel['processed']??0)?></strong><small>Únicos, com histórico preservado</small></article>
        <article class="good"><span>Filtro básico aprovado</span><strong data-mail-intel-stat="screened"><?=intval($mailIntel['screened']??0)?></strong><small>Não significa caixa confirmada</small></article>
        <article><span>Exigem revisão</span><strong data-mail-intel-stat="review"><?=intval($mailIntel['review']??0)?></strong><small>Incerto, temporário ou genérico</small></article>
        <article class="warn"><span>Bloqueio técnico</span><strong data-mail-intel-stat="blocked"><?=intval($mailIntel['blocked']??0)?></strong><small>Formato ou domínio inválido, supressão</small></article>
        <article><span>Ainda não analisados</span><strong data-mail-intel-stat="pending"><?=intval($mailIntel['pending']??0)?></strong><small>Na fila atual, sem duplicidade</small></article>
      </div>
      <div class="prospector-validator-reasons" aria-label="Motivos da triagem">
        <div><span>Domínios temporários</span><strong data-free-reason="temporary_domain"><?=intval($mailIntel['reasons']['temporary_domain']??0)?></strong></div>
        <div><span>Contas genéricas</span><strong data-free-reason="role_account"><?=intval($mailIntel['reasons']['role_account']??0)?></strong></div>
        <div><span>DNS/MX inconclusivo</span><strong data-free-reason="mx_unavailable"><?=intval($mailIntel['reasons']['mx_unavailable']??0)?></strong></div>
      </div>
      <div class="prospector-mail-intel-run" data-mail-intel-run-state="<?=adm_e((string)($mailIntel['run_state']??'idle'))?>">
        <div class="prospector-mail-intel-progress-head">
          <strong data-mail-intel-run-title><?=($mailIntel['run_state']??'idle')==='running'?'Análise automática em andamento':(($mailIntel['run_state']??'idle')==='completed'?'Análise da fila concluída':'Um clique para analisar toda a fila')?></strong>
          <span data-mail-intel-progress-label><?=intval($mailIntel['scope_processed']??0)?> de <?=intval($mailIntel['scope_total']??0)?> endereços únicos · <?=number_format((float)($mailIntel['progress_pct']??0),1,',','.')?>%</span>
        </div>
        <progress data-mail-intel-progress value="<?=max(0,min(100,(float)($mailIntel['progress_pct']??0)))?>" max="100">0%</progress>
        <p class="prospector-mail-intel-run-note">O Worker continua processando lotes com a página fechada quando a hospedagem permite a execução automática. O limite por ciclo protege o servidor, <strong>não</strong> limita o total da fila. Nenhum e-mail é enviado nesta análise.</p>
        <p class="prospector-mail-intel-worker-health" data-mail-intel-worker-health role="status" aria-live="polite">
          <?php if(!empty($mailIntel['run_stalled'])): ?>
            <strong>Sem avanço recente.</strong> O Worker pode estar sem agendamento ou com o despertar interno bloqueado. Use Retomar processamento ou mantenha o painel aberto para a recuperação assistida.
          <?php elseif(($mailIntel['run_state']??'idle')==='running'): ?>
            Processando · último lote <?=adm_e((string)($mailIntel['run_last_batch_at']??'ainda não registrado'))?> · Worker central <?=adm_e((string)($mailIntel['worker_last_status']??'desconhecido'))?>.
          <?php else: ?>
            Último lote <?=adm_e((string)($mailIntel['run_last_batch_at']??'ainda não registrado'))?> · Worker central <?=adm_e((string)($mailIntel['worker_last_status']??'desconhecido'))?>.
          <?php endif; ?>
        </p>
        <div class="prospector-mail-intel-run-actions">
          <form method="post" data-mail-intel-command="start" <?=($mailIntel['run_state']??'idle')==='running' || (int)($mailIntel['pending']??0)===0?'hidden':''?>>
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <button class="btn primary" type="submit">Iniciar / reanalisar toda a fila</button>
          </form>
          <form method="post" data-mail-intel-command="pause" <?=($mailIntel['run_state']??'idle')!=='running'?'hidden':''?>>
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <button class="btn ghost" type="submit">Pausar análise</button>
          </form>
          <form method="post" data-mail-intel-command="resume" <?=!in_array((string)($mailIntel['run_state']??'idle'),['paused','error'],true) && empty($mailIntel['run_stalled'])?'hidden':''?>>
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <button class="btn primary" type="submit">Retomar / corrigir execução</button>
          </form>
          <form method="post" data-mail-intel-command="status">
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <button class="btn ghost" type="submit">Atualizar progresso</button>
          </form>
        </div>
      </div>
      <details class="prospector-mail-intel-advanced">
        <summary>Configuração avançada · <?=intval($mailIntel['batch_size']??25)?> endereços por ciclo</summary>
        <div class="prospector-mail-intel-controls">
          <form method="post" data-mail-intel-settings>
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <input type="hidden" name="action" value="prospector_mail_intel_settings">
            <label class="prospector-mail-intel-check"><input type="checkbox" name="enabled" value="1" <?=!empty($mailIntel['enabled'])?'checked':''?>> Permitir processamento no Worker</label>
            <label><span>Endereços por ciclo (5 a 60)</span><input name="batch_size" type="number" min="5" max="60" value="<?=intval($mailIntel['batch_size']??25)?>" required></label>
            <button class="btn ghost" type="submit">Salvar configuração</button>
          </form>
        </div>
      </details>
      <p class="prospector-mail-intel-feedback" role="status" aria-live="polite" data-mail-intel-feedback>Última análise: <?=adm_e(adm_prospector_fmt_dt((string)($mailIntel['last_cycle']??'')))?>. <?=adm_e((string)($mailIntel['run_last_error']??''))?> A fila de envio permanece sujeita ao Guardião, à confirmação individual e à permissão de contato.</p>
      <p class="prospector-mail-intel-footnote"><strong>Proteção:</strong> o filtro não marca e-mails como “confirmados”, não remove descadastros e não reativa a pausa do provedor. Validação avançada por ZeroBounce continua opcional e só é usada quando estiver habilitada separadamente.</p>
    </section>

    <section class="prospector-email-hygiene panel" id="higiene-emails">
      <div class="panel-head">
        <div>
          <span class="eyebrow">PROTEÇÃO DA REPUTAÇÃO · NOVO</span>
          <h2>Peneira de e-mails do Caçador</h2>
          <p>Avalia leads antigos e registros brutos das buscas sem apagar a carteira. MX verifica o domínio, <strong>não</strong> a existência de uma caixa individual. Só contatos com confirmação documentada ficam elegíveis ao SMTP.</p>
        </div>
        <span class="pill <?=$mailPaused?'warn':'on'?>"><?=$mailPaused?'ENVIOS PAUSADOS':'ENVIO CONDICIONAL'?></span>
      </div>
      <div class="prospector-center-kpis">
        <article><span>Para revisão</span><strong><?=intval($hygiene['review']??0)?></strong><small>domínio avaliado; caixa não confirmada</small></article>
        <article><span>Não avaliados</span><strong><?=intval($hygiene['unreviewed_leads']??0)?></strong><small>leads cadastrados aguardando peneira</small></article>
        <article class="warn"><span>Inválidos</span><strong><?=intval($hygiene['invalid']??0)?></strong><small>endereço bloqueado, sem exclusão do histórico</small></article>
        <article><span>Suprimidos</span><strong><?=intval($hygiene['blocked']??0)?></strong><small>histórico de bloqueio preservado</small></article>
        <article class="good"><span>Confirmados</span><strong><?=intval($hygiene['confirmed']??0)?></strong><small>via provedor profissional ou evidência independente</small></article>
      </div>
      <div class="prospector-hygiene-actions">
        <form method="post">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="prospector_email_hygiene_scan">
          <button class="btn primary" type="submit">Revisar próximo lote (40)</button>
        </form>
        <form method="post" onsubmit="return confirm('O provedor atualmente usado pelo Prospector já liberou os envios e você conferiu a reputação e a lista? Somente destinatários confirmados poderão ser contatados.');">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="prospector_email_hygiene_pause">
          <input type="hidden" name="pause" value="<?=$mailPaused?'0':'1'?>">
          <?php if($mailPaused):?>
            <label class="prospector-hygiene-confirm"><input type="checkbox" name="provider_released" value="1" required> Confirmo que o provedor atualmente utilizado liberou os envios e que revisarei os destinatários antes de prosseguir.</label>
            <button class="btn ghost" type="submit">Reativar somente contatos confirmados</button>
          <?php else:?>
            <button class="btn ghost" type="submit">Pausar imediatamente novos envios</button>
          <?php endif;?>
        </form>
      </div>
      <div class="inline-note"><strong>Alerta:</strong> houve suspensão de envios nas caixas anteriores, segundo o atendimento informado. Não retome os envios sem liberação do provedor atual. Reduza o limite diário no retorno e confirme automaticamente as caixas com validação profissional, sem aprovar contato por contato. Não marque um e-mail como confirmado apenas por ter registro MX.</div>
      <div class="prospector-hygiene-import" id="verifalia-config">
        <div class="panel-head">
          <div>
            <span class="eyebrow">GUARDIÃO · VALIDAÇÃO PROFISSIONAL PRIORITÁRIA</span>
            <h3>Verifalia · créditos gratuitos diários</h3>
            <p>A Cotativa usa a Verifalia quando este conector está habilitado. O ZeroBounce continua salvo como alternativa, mas <strong>não é acionado automaticamente</strong> quando faltam créditos gratuitos.</p>
          </div>
          <span class="pill <?=!empty($verifaliaCfg['enabled'])?'on':''?>"><?=!empty($verifaliaCfg['enabled'])?'PRINCIPAL ATIVO':'DESATIVADO'?></span>
        </div>
        <p><strong>Política financeira:</strong> somente créditos diários gratuitos (25/dia no plano Grátis, dependendo do saldo real). Qualidade Standard, uma verificação por crédito, com limite interno de segurança; pacotes pagos nunca são usados automaticamente. A consulta pode levar vários ciclos, pois a API devolve trabalhos em processamento.</p>
        <form method="post" class="prospector-hygiene-provider">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="prospector_verifalia_save">
          <label><span>Usuário dedicado da API Verifalia</span><input name="verifalia_username" maxlength="160" autocomplete="username" value="<?=adm_e((string)$verifaliaCfg['username'])?>" placeholder="Usuário criado para a integração"></label>
          <label><span>Senha do usuário dedicado</span><input type="password" name="verifalia_password" autocomplete="new-password" placeholder="<?=!empty($verifaliaCfg['has_credentials'])?'Credencial salva · deixe em branco para manter':'Cadastre a senha apenas aqui'?>"></label>
          <label><span>Verificações diárias permitidas na Cotativa</span><input type="number" min="1" max="25" name="verifalia_daily_cap" value="<?=intval($verifaliaCfg['daily_cap'])?>" required></label>
          <label class="prospector-hygiene-confirm"><input type="checkbox" name="verifalia_enabled" value="1" <?=!empty($verifaliaCfg['enabled'])?'checked':''?>> Ativar o envio dos endereços selecionados para validação profissional pela Verifalia, respeitando créditos gratuitos e política de privacidade.</label>
          <button class="btn primary" type="submit">Salvar configuração Verifalia</button>
        </form>
        <form method="post" class="prospector-hygiene-provider" style="margin-top:12px">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="prospector_verifalia_balance">
          <button class="btn ghost" type="submit" <?=empty($verifaliaCfg['has_credentials'])?'disabled':''?>>Consultar saldo gratuito na Verifalia</button>
          <p class="muted">Última consulta: <?=adm_e((string)($verifaliaBalance['checked_at']??'Ainda não consultado'))?> · Créditos gratuitos: <?=array_key_exists('free_credits',$verifaliaBalance)?adm_e((string)$verifaliaBalance['free_credits']):'—'?> · Renovação em: <?=adm_e((string)($verifaliaBalance['reset_in']??'—'))?>.</p>
        </form>
        <p class="muted"><strong>Proteção:</strong> apenas resultado <strong>Success + Deliverable</strong> para o endereço exato, sem indicação de conta genérica ou descartável, confirma a caixa. Gmail não é penalizado por ser gratuito. Catch-all, arriscado, desconhecido e trabalho pendente ficam aguardando; descadastros e bounces continuam bloqueados. Nenhum envio SMTP é disparado nesta configuração.</p>
        <p class="muted">Por segurança, crie um usuário <strong>Standard</strong> na Verifalia com acesso apenas aos trabalhos próprios e à leitura de créditos. Não use a senha principal da conta. Os endereços são transmitidos à API da Verifalia, com processamento fora do Brasil.</p>
      </div>
      <div class="prospector-hygiene-import">
        <h3>ZeroBounce · alternativa opcional</h3>
        <p>Para descobrir se a caixa individual é provavelmente entregável, a Cotativa pode usar uma API de validação. Ela diferencia <strong>valid</strong>, <strong>invalid</strong>, <strong>catch-all</strong>, <strong>unknown</strong> e <strong>do_not_mail</strong>. Somente valid sem sinal de catch-all é confirmado automaticamente; os demais permanecem em análise ou são bloqueados.</p>
        <p><strong>Privacidade e custos:</strong> ao ativar, os endereços coletados serão transmitidos à ZeroBounce para validação, com processamento fora do Brasil e possível consumo de créditos pagos. Nada é enviado para esse serviço enquanto estiver desativado.</p>
        <form method="post" class="prospector-hygiene-provider">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="prospector_email_verifier_save">
          <label><span>Chave API ZeroBounce</span><input type="password" name="api_key" autocomplete="new-password" placeholder="<?=$verifierCfg['key']!==''?'Já configurada · deixe em branco para manter':'Insira a chave da sua conta'?>"></label>
          <label><span>Verificações / dia</span><input type="number" min="1" max="100" name="daily_cap" value="<?=intval($verifierCfg['daily_cap'])?>"></label>
          <label class="prospector-hygiene-confirm"><input type="checkbox" name="enabled" value="1" <?=!empty($verifierCfg['enabled'])?'checked':''?>> Ativar consulta automática ao serviço externo e aceitar seu consumo de créditos.</label>
          <button class="btn ghost" type="submit">Salvar verificação profissional</button>
        </form>
        <p class="muted"><strong>Sem aprovação manual individual:</strong> após configurar a API uma única vez, o Worker consulta automaticamente os contatos priorizados pelo score comercial, inclusive empresas com Gmail. Status <strong>valid</strong> sem sinais impeditivos confirma a caixa; endereços desconhecidos, catch-all ou arriscados ficam fora do envio. Uma verificação é feita por ciclo, respeitando o teto diário e os créditos disponíveis. <strong>Status atual:</strong> <?=!empty($verifierCfg['enabled'])?'Ativado':'Desativado'?>. A pausa de segurança e os limites de SMTP continuam independentes.</p>
      </div>
      <section class="prospector-titan-import panel" id="titan-relatorio" data-titan-bounce-import>
        <div class="panel-head">
          <div>
            <span class="eyebrow">TITAN / HOSTGATOR · REGULARIZAÇÃO DE BOUNCES</span>
            <h3>Importar relatório de rejeições</h3>
            <p>Selecione o <strong>report.csv</strong> recebido da Titan. O sistema identifica os códigos SMTP, calcula os bloqueios e mostra uma prévia antes de alterar a base.</p>
          </div>
          <span class="pill warn">Nenhum envio é realizado</span>
        </div>
        <form method="post" enctype="multipart/form-data" data-titan-preview>
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <label><span>Arquivo CSV da Titan</span>
            <input type="file" name="report" accept=".csv,text/csv" required>
          </label>
          <button class="btn primary" type="submit">1. Conferir relatório</button>
        </form>
        <div class="prospector-titan-import-summary" data-titan-import-summary hidden>
          <h4>Prévia de proteção dos destinatários</h4>
          <div class="prospector-titan-import-grid">
            <article><span>Total de endereços únicos</span><strong data-titan-stat="unique">—</strong></article>
            <article><span>Caixas inexistentes · bloqueio</span><strong data-titan-stat="nonexistent">—</strong></article>
            <article><span>Contas inativas · bloqueio</span><strong data-titan-stat="inactive">—</strong></article>
            <article><span>Caixas cheias/inativas · quarentena</span><strong data-titan-stat="full_inactive">—</strong></article>
            <article><span>Já suprimidos no Guardião</span><strong data-titan-stat="already_suppressed">—</strong></article>
            <article><span>Destinatários ainda na fila</span><strong data-titan-stat="in_queue">—</strong></article>
          </div>
          <p data-titan-import-meta class="muted"></p>
          <div class="prospector-titan-selection">
            <div class="prospector-titan-selection-bar">
              <div>
                <strong>Destinatários identificados pela Titan</strong>
                <small data-titan-selection-count>0 selecionados</small>
              </div>
              <div class="prospector-titan-selection-actions">
                <button class="btn ghost" type="button" data-titan-select-all>Selecionar todos</button>
                <button class="btn ghost" type="button" data-titan-clear-all>Desmarcar todos</button>
              </div>
            </div>
            <div class="prospector-titan-selection-list" data-titan-selection-list role="group" aria-label="Destinatários do relatório Titan"></div>
          </div>
          <form method="post" data-titan-apply>
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <input type="hidden" name="preview_token" value="">
            <input type="hidden" name="selection_mode" value="explicit">
            <input type="hidden" name="confirm" value="1">
            <button class="btn primary" type="submit" data-titan-block-selected disabled>Bloquear todos os selecionados</button>
            <small>Uma única ação bloqueia os e-mails selecionados no Guardião e no SMTP global. As caixas inexistentes são invalidadas; as inativas ficam em quarentena. Nenhum lead será excluído.</small>
          </form>
        </div>
        <p class="prospector-titan-import-feedback" data-titan-import-feedback role="status" aria-live="polite">Nenhum contato será bloqueado antes da sua confirmação.</p>
        <?php $titanLast=adm_setting('prospector_titan_last_bounce_import',[]); ?>
        <?php if(is_array($titanLast) && !empty($titanLast['applied_at'])): ?>
          <p class="prospector-titan-import-last"><strong>Última importação:</strong>
            <?=adm_e(adm_prospector_fmt_dt((string)$titanLast['applied_at']))?> ·
            <?=intval($titanLast['unique']??0)?> endereços no relatório ·
            <?=intval($titanLast['new_suppressions']??0)?> novos bloqueios ·
            <?=intval($titanLast['already_suppressed']??0)?> já protegidos.
          </p>
        <?php endif; ?>
        <p class="muted"><strong>Tratamento:</strong> caixas inexistentes (550 5.1.1) entram em supressão por hard bounce; contas inativas (550 5.2.1) e caixas sem espaço e inativas (552 5.2.2) ficam bloqueadas até revisão individual. A importação não exclui leads, não usa SMTP e não altera a suspensão Titan.</p>
      </section>
      <div class="prospector-hygiene-import">
        <h3>Importação manual de hard bounces individuais</h3>
        <p>Use esta alternativa somente para caixas comprovadamente inexistentes. Para o relatório completo da Titan, utilize a importação estruturada acima, que diferencia inexistentes, inativos e caixas indisponíveis.</p>
        <form method="post" onsubmit="return confirm('Confirmar que todos os endereços informados foram reportados como falha permanente pelo provedor?');">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="prospector_email_hygiene_import">
          <textarea name="emails" rows="4" placeholder="empresa1@gmail.com&#10;empresa2@gmail.com" required></textarea>
          <button class="btn ghost" type="submit">Importar hard bounces e bloquear</button>
        </form>
      </div>
      <h3>Resultados da peneira — até 60 endereços</h3>
      <div class="prospector-module-table-wrap">
        <table class="prospector-module-table">
          <thead><tr><th>Empresa / endereço</th><th>Avaliação</th><th>Motivo</th><th>Revisado em</th><th>Revisão humana</th></tr></thead>
          <tbody>
          <?php foreach(($hygiene['recent']??[]) as $mailRow):
            $mailStatus=(string)($mailRow['status']??'review');
            $mailLabels=['review'=>'Aguardando prova','invalid'=>'Inválido · bloqueado','blocked'=>'Suprimido','confirmed'=>'Confirmado'];
          ?>
            <tr>
              <td><strong><?=adm_e((string)($mailRow['lead_name']??'Origem Caçador'))?></strong><small><?=adm_e((string)$mailRow['email'])?></small></td>
              <td><span class="pill <?=$mailStatus==='confirmed'?'on':'warn'?>"><?=adm_e($mailLabels[$mailStatus]??$mailStatus)?></span></td>
              <td><?=adm_e((string)($mailRow['reason']??''))?></td>
              <td><?=adm_e(adm_prospector_fmt_dt((string)($mailRow['checked_at']??'')))?></td>
              <td>
                <?php if($mailStatus==='review'):?>
                <form method="post" class="prospector-hygiene-decision">
                  <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                  <input type="hidden" name="action" value="prospector_email_hygiene_decide">
                  <input type="hidden" name="email" value="<?=adm_e((string)$mailRow['email'])?>">
                  <input type="text" name="evidence" placeholder="Evidência da caixa ou motivo da recusa" minlength="8" maxlength="300" required>
                  <div>
                    <button class="btn ghost" name="decision" value="confirmed" type="submit" onclick="return confirm('Você tem confirmação independente de que a caixa existe?')">Confirmar com evidência</button>
                    <button class="btn ghost" name="decision" value="invalid" type="submit" onclick="return confirm('Bloquear este endereço e preservar o histórico?')">Bloquear</button>
                  </div>
                </form>
                <?php else:?>—<?php endif;?>
              </td>
            </tr>
          <?php endforeach;?>
          <?php if(empty($hygiene['recent'])): ?><tr><td colspan="5">Clique em "Revisar próximo lote" para iniciar a análise da carteira histórica.</td></tr><?php endif;?>
          </tbody>
        </table>
      </div>
    </section>

    <section class="prospector-guardian-grid">
      <article class="good"><span>Duplicidade</span><strong>BLOQUEADA</strong><p>Mesmo e-mail + mesma campanha não entram duas vezes na fila.</p></article>
      <article class="good"><span>Blacklist</span><strong><?=intval($guard['suppressed']??0)?></strong><p>E-mails bloqueados pelo Guardião e impedidos de voltar para a fila.</p></article>
      <article class="<?=intval($guard['bounce_hard']??0)>0?'warn':'good'?>"><span>Hard bounce</span><strong><?=intval($guard['bounce_hard']??0)?></strong><p>Endereços inválidos entram imediatamente na Blacklist.</p></article>
      <article class="<?=intval($guard['bounce_soft_repeat']??0)>0?'warn':'good'?>"><span>Soft bounce repetido</span><strong><?=intval($guard['bounce_soft_repeat']??0)?></strong><p>2 falhas temporárias em até 7 dias também entram na Blacklist.</p></article>
      <article><span>Descadastros</span><strong><?=intval($guard['optout']??0)?></strong><p>Pedidos de saída registrados pelo link ou resposta.</p></article>
      <article><span>Sem interesse</span><strong><?=intval($guard['not_interested']??0)?></strong><p>Empresas que pediram para encerrar a abordagem.</p></article>
      <article class="<?=intval($guard['failed_queue']??0)>0?'warn':'good'?>"><span>Falhas de fila</span><strong><?=intval($guard['failed_queue']??0)?></strong><p>Falhas ainda aguardando revisão.</p></article>
      <article><span>Limite</span><strong><?=intval(adm_prospector_email_daily_limit())?> / remetente</strong><p>Janela individual de 24h. Capacidade ativa: <?=number_format((int)($auto['capacity_total']??0),0,',','.')?>.</p></article>
      <article class="<?=!empty($gate['allowed'])?'good':'warn'?>">
        <span>Circuit breaker</span>
        <strong><?=!empty($gate['forced'])?'LIBERADO MANUALMENTE':(!empty($gate['allowed'])?'LIBERADO':'PAUSADO')?></strong>
        <p><?=intval($gate['bounce_hour']??0)?>/<?=intval($gate['hour_limit']??4)?> bounces em 1h · <?=intval($gate['bounce_day']??0)?>/<?=intval($gate['day_limit']??8)?> em 24h.</p>
        <?php if(!empty($gate['forced'])): ?>
          <small>Liberação manual até <?=adm_e(adm_prospector_fmt_dt((string)($gate['force_until']??'')))?>. O histórico de bounces permanece intacto.</small>
        <?php elseif(empty($gate['allowed']) && empty($gate['safety_paused'])): ?>
          <form method="post" onsubmit="return confirm('Forçar a liberação dos envios por 1 hora mesmo com o circuit breaker ativo?');" style="margin-top:12px">
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <input type="hidden" name="action" value="prospector_guardian_force_release">
            <button class="btn primary" type="submit">Forçar liberação · 1h</button>
          </form>
        <?php endif; ?>
      </article>
      <article class="good"><span>Follow-up</span><strong>AUTO STOP</strong><p>Resposta, proposta, cliente, descarte ou supressão interrompem a régua.</p></article>
    </section>

    <section class="panel">
      <div class="panel-head"><div><span class="eyebrow">BLACKLIST</span><h2>Contatos bloqueados</h2></div><span class="pill on"><?=count($suppressed)?> ativo(s)</span></div>
      <div class="prospector-module-table-wrap"><table class="prospector-module-table"><thead><tr><th>Empresa</th><th>E-mail</th><th>Motivo</th><th>Origem</th><th>Atualizado</th></tr></thead><tbody>
      <?php foreach($suppressed as $row):
        $reasonLabels=[
          'bounce_hard'=>'E-mail inválido · hard bounce',
          'bounce_soft_repeat'=>'Soft bounce repetido',
          'optout'=>'Descadastro solicitado',
          'not_interested'=>'Sem interesse'
        ];
      ?>
        <tr><td><strong><?=adm_e((string)($row['lead_name']??'—'))?></strong></td><td><?=adm_e((string)$row['email'])?></td><td><?=adm_e((string)($reasonLabels[(string)$row['reason']]??$row['reason']))?></td><td><?=adm_e((string)$row['source'])?></td><td><?=adm_e(adm_prospector_fmt_dt((string)$row['updated_at']))?></td></tr>
      <?php endforeach; ?>
      <?php if(!$suppressed): ?><tr><td colspan="5">Nenhum contato suprimido.</td></tr><?php endif; ?>
      </tbody></table></div>
    </section>
    <?php
}

function adm_view_prospector_matrix(): void
{
    adm_prospector_module_assets();
    $agents=adm_prospector_agent_runtime_snapshot();
    $quota=function_exists('adm_prospector_quota_snapshot')?adm_prospector_quota_snapshot():['controls'=>[],'sources'=>[]];
    $controls=(array)($quota['controls']??[]);
    $sources=(array)($quota['sources']??[]);
    adm_prospector_module_header('MATRIX COMERCIAL','Observabilidade dos agentes','Veja quem está ativo, o que processou e onde precisa de atenção.','Orquestrador Comercial');
    ?>
    <section class="prospector-matrix-grid">
      <?php foreach($agents as $slug=>$agent): $status=(string)($agent['status']??'active'); ?>
      <article class="prospector-matrix-card status-<?=adm_e($status)?>">
        <div><span class="agent-dot"></span><strong><?=adm_e((string)$agent['label'])?></strong><em><?=adm_e(strtoupper($status==='attention'?'ATENÇÃO':($status==='paused'?'PAUSADO':'ATIVO')))?></em></div>
        <p><?=adm_e((string)$agent['description'])?></p>
        <b><?=adm_e((string)($agent['metric']??'—'))?></b>
        <span><?=adm_e((string)($agent['metric_label']??''))?></span>
        <small><?=adm_e((string)($agent['secondary']??''))?></small>
        <?php if(!empty($agent['last_at'])):?><small>Última atividade <?=adm_e(adm_prospector_fmt_dt((string)$agent['last_at']))?></small><?php endif;?>
      </article>
      <?php endforeach; ?>
    </section>

    <section class="prospector-center-kpis" style="margin-top:18px">
      <article class="<?=!empty($controls['enabled'])?'good':'warn'?>"><span>Autopiloto</span><strong><?=!empty($controls['enabled'])?'ATIVO':'PAUSADO'?></strong><small>orquestração comercial</small></article>
      <article><span>Intervalo Caçador</span><strong><?=intval($controls['search_interval_minutes']??45)?> min</strong><small>entre buscas automáticas</small></article>
      <article><span>Score mínimo</span><strong><?=intval($controls['min_score']??60)?></strong><small>elegibilidade para fila</small></article>
      <article><span>E-mail</span><strong><?=intval($controls['active_senders']??0)?> × <?=intval(adm_prospector_email_daily_limit())?></strong><small><?=number_format((int)($controls['total_email_capacity']??0),0,',','.')?> por janelas de 24h · máx. <?=intval($controls['email_cycle_limit']??6)?> por ciclo</small></article>
      <article class="<?=!empty($controls['delivery_allowed'])?'good':'warn'?>"><span>Guardião</span><strong><?=!empty($controls['delivery_allowed'])?'LIBERADO':'PAUSADO'?></strong><small>circuit breaker de entrega</small></article>
      <article><span>Envio</span><strong>24H</strong><small><?=number_format((int)($controls['remaining_email_capacity']??0),0,',','.')?> envio(s) disponíveis nas janelas atuais</small></article>
    </section>

    <section class="panel" style="margin-top:18px">
      <div class="panel-head">
        <div><span class="eyebrow">P11 · AUTONOMIA E QUOTAS</span><h2>Uso, cache e próxima liberação</h2></div>
        <span class="pill on">ZERO-COST GUARD</span>
      </div>
      <div class="prospector-module-table-wrap">
        <table class="prospector-module-table">
          <thead><tr><th>Fonte</th><th>Chamadas hoje</th><th>Cache</th><th>Evitadas</th><th>Falhas</th><th>Próxima liberação</th><th>Proteção</th></tr></thead>
          <tbody>
          <?php foreach($sources as $source): ?>
            <tr>
              <td><strong><?=adm_e((string)($source['label']??'Fonte'))?></strong></td>
              <td><?=is_null($source['calls']??null)?'—':intval($source['calls'])?></td>
              <td><?=is_null($source['cache']??null)?'—':intval($source['cache'])?></td>
              <td><?=is_null($source['avoided']??null)?'—':intval($source['avoided'])?></td>
              <td><?=is_null($source['failures']??null)?'—':intval($source['failures'])?></td>
              <td><strong><?=adm_e((string)($source['next']??'—'))?></strong></td>
              <td><small><?=adm_e((string)($source['note']??''))?></small></td>
            </tr>
          <?php endforeach; ?>
          <?php if(!$sources): ?><tr><td colspan="7">Métricas de cotas ainda não disponíveis.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
      <p class="muted" style="margin-top:12px">“Chamadas evitadas” só é exibido quando a Cotativa possui um contador interno comprovável. Onde não existe histórico confiável, o painel mostra “—” em vez de estimar.</p>
    </section>
    <?php
}
