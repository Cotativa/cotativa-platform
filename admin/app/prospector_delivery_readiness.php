<?php

declare(strict_types=1);

require_once __DIR__.'/prospector_agents/approved_outreach.php';
require_once __DIR__.'/prospector_recipient_policy.php';

/**
 * Read-only delivery readiness. Never dispatches prospecting, changes a gate,
 * verifies a new address, exposes credentials, or modifies a queue.
 */
function adm_prospector_delivery_readiness(): array
{
    $checks=[];
    $add=static function(string $key,string $title,bool $ok,string $detail,bool $waiting=false) use (&$checks): void {
        $checks[]=['key'=>$key,'title'=>$title,
            'status'=>$waiting?'waiting':($ok?'ok':'blocked'),'detail'=>$detail];
    };
    $enabled=(bool)adm_setting('prospector_autopilot_enabled',true);
    $add('autopilot','Automação',$enabled,
        $enabled?'Autopilot habilitado na configuração.':'Autopilot desabilitado na configuração.');

    $released=(bool)adm_setting('prospector_pipeline_outreach_enabled',false);
    $add('pipeline_release','Liberação da prospecção automática',$released,
        $released?'A trava da fila de envio está liberada.':'A trava da fila de envio está ativa.');

    $lastCycle=(string)adm_setting('prospector_autopilot_last_cycle_at','');
    $lastWorker=(string)adm_setting('worker_lane_central_last_success_at','');
    $workerStatus=(string)adm_setting('worker_lane_central_last_status','unknown');
    $cycleTs=$lastCycle!==''?(strtotime($lastCycle)?:0):0;
    $workerTs=$lastWorker!==''?(strtotime($lastWorker)?:0):0;
    // A configured central cron is expected to run periodically; 90 minutes
    // is a conservative operational warning, not an assumed cron frequency.
    $recent=$cycleTs>0 && $workerTs>0
        && (time()-$cycleTs)<=5400 && (time()-$workerTs)<=5400
        && (time()-$cycleTs)>=-300 && (time()-$workerTs)>=-300;
    $add('worker','Worker central e último ciclo',$recent,
        $lastCycle!==''?'Último Autopilot: '.$lastCycle.' · Worker central: '.($lastWorker?:'sem sucesso registrado')
            .' · estado: '.$workerStatus.'.'
        :'Nenhum ciclo do Autopilot registrado. Verifique se o agendamento do cron/worker.php roda no lane central, sem fast=1.');

    $gate=adm_prospector_guardian_delivery_gate();
    $allowed=!empty($gate['allowed']);
    $reason=(string)($gate['reason']??'');
    if(!empty($gate['safety_paused'])){
        $gateText='Pausa de segurança do provedor ATIVA. Ativar um remetente ou autenticar SMTP não libera o Guardião.';
    }elseif(!$allowed){
        $gateText='Circuito de bounces bloqueando: '.(int)($gate['bounce_hour']??0).' na última hora e '
            .(int)($gate['bounce_day']??0).' nas últimas 24h.';
    }else{
        $gateText='Guardião liberado: '.(int)($gate['bounce_hour']??0).' bounce(s) na última hora e '
            .(int)($gate['bounce_day']??0).' nas últimas 24h.';
    }
    $add('guardian','Guardião e reputação',$allowed,$gateText);

    $capacity=adm_prospector_email_sender_capacity();
    $active=(int)($capacity['active_senders']??0);
    $available=(int)($capacity['available_senders']??0);
    $globalRemaining=(int)($capacity['global_remaining']??0);
    $totalRemaining=(int)($capacity['remaining_total']??0);
    $sendersOk=$available>0 && $active>0;
    $add('senders','Remetentes validados',$sendersOk,
        $active.' conta(s) ativa(s), '.$available.' com SMTP/IMAP e cota disponíveis.'
        .($active>0 && $available===0?' Revise autenticação, pausas individuais e janela diária.':''));
    $add('quota','Cotas do Prospector',$globalRemaining>0 && $totalRemaining>0,
        'Cota geral: '.(int)($capacity['global_sent']??0).'/'.(int)($capacity['global_limit']??0)
        .' nas últimas 24h · restante para envio: '.$totalRemaining.'.'
        .((string)($capacity['global_reason']??'')!==''?' Controle de consumo: '.(string)$capacity['global_reason'].'.':''));

    $queue=['pending'=>0,'due'=>0,'confirmed'=>0,'eligible'=>0,'failed'=>0,'failed_current'=>0];
    $queueError='';
    try {
        if(!adm_table_exists('prospector_outreach_queue') || !adm_table_exists('prospector_leads')
            || !adm_table_exists('prospector_email_verifications') || !adm_table_exists('prospector_suppressions')
            || !adm_table_exists('prospector_intelligence')){
            throw new RuntimeException('Tabelas de prospecção, confirmação ou supressão indisponíveis.');
        }
        $db=adm_db();
        // Current campaign failures must stay visible. Old cancelled/failed
        // campaigns should never masquerade as a live delivery outage.
        $statsSt=$db->prepare("SELECT
          COUNT(*) AS total,
          COALESCE(SUM(status='pending' AND channel='email' AND campaign_key=?),0) AS pending,
          COALESCE(SUM(status='pending' AND channel='email' AND campaign_key=?
              AND scheduled_at<=NOW() AND attempts<3),0) AS due,
          COALESCE(SUM(status='failed'),0) AS failed,
          COALESCE(SUM(status='failed' AND channel='email' AND campaign_key=?),0) AS failed_current
          FROM prospector_outreach_queue");
        $currentCampaign=adm_prospector_active_campaign();
        $statsSt->execute([$currentCampaign,$currentCampaign,$currentCampaign]);
        $stats=$statsSt->fetch()?:[];
        $queue['pending']=(int)($stats['pending']??0);
        $queue['due']=(int)($stats['due']??0);
        $queue['failed']=(int)($stats['failed']??0);
        $queue['failed_current']=(int)($stats['failed_current']??0);
        $queue['confirmed']=(int)($db->query("SELECT COUNT(*) FROM prospector_email_verifications WHERE status='confirmed'")->fetchColumn()?:0);
        // Match the dispatcher's real eligibility rules, not only pending.
        // Reading the approved saved stage jobs avoids false zero-ready counts
        // when intelligence is refreshed after the commercial draft was approved.
        $approvedV2Sql=adm_prospector_saved_v2_draft_exists_sql('q');
        $recipientAllowedSql=adm_prospector_recipient_domain_allowed_sql('q');
        $eligibleSql="SELECT COUNT(*) FROM prospector_outreach_queue q
          JOIN prospector_leads l ON l.id=q.lead_id
          WHERE q.status='pending' AND q.channel='email'
            AND q.scheduled_at<=NOW() AND q.attempts<3
            AND ".$recipientAllowedSql."
            AND EXISTS (SELECT 1 FROM prospector_email_verifications v
              WHERE v.email_key=q.recipient_key AND v.status='confirmed'
                AND v.checked_at>=DATE_SUB(NOW(),INTERVAL 120 DAY))
            AND NOT EXISTS (SELECT 1 FROM prospector_suppressions s
              WHERE s.email_key=q.recipient_key AND s.active=1)
            AND NOT EXISTS (SELECT 1 FROM prospector_mail_intelligence mi
              WHERE mi.email_key=q.recipient_key AND mi.risk_score>=75)
            AND (
              (q.campaign_key='".adm_prospector_active_campaign()."'
                AND l.status IN ('new','analyzing','qualified')
                AND ".$approvedV2Sql.")
              OR
              (q.campaign_key LIKE 'professional_opportunity_followup_%'
                AND '".adm_prospector_active_campaign()."' <> 'professional_opportunity_v3_202612'
                AND l.status IN ('prospected','contacted'))
            )";
        $queue['eligible']=(int)($db->query($eligibleSql)->fetchColumn()?:0);
    } catch(Throwable $error) {
        $queueError='Não foi possível contar os contatos elegíveis: '.mb_substr($error->getMessage(),0,180);
        adm_log('PROSPECTOR_DELIVERY_DIAGNOSTIC_QUEUE_ERROR',['error'=>mb_substr($error->getMessage(),0,250)]);
    }
    // Verification is fully automatic after an administrator configures
    // a professional provider once. This panel is read-only and never
    // auto-confirms individual addresses based only on MX or score.
    $professional=['enabled'=>false,'configured'=>false,'daily_cap'=>0];
    if(function_exists('adm_prospector_email_verifier_config')){
        try{
            $provider=adm_prospector_email_verifier_config();
            $professional=[
                'enabled'=>!empty($provider['enabled']),
                'configured'=>!empty($provider['key']),
                'daily_cap'=>(int)($provider['daily_cap']??0)
            ];
        }catch(Throwable $error){
            adm_log('PROSPECTOR_DELIVERY_VERIFIER_STATUS_ERROR',[
                'error'=>mb_substr($error->getMessage(),0,120)
            ]);
        }
    }
    $queueDetail=$queueError!==''?$queueError:
        $queue['pending'].' pendente(s), '.$queue['due'].' vencido(s), '
        .$queue['confirmed'].' e-mail(s) confirmado(s) na base e '
        .$queue['eligible'].' pronto(s) para o disparador.'
        .($queue['pending']>0 && $queue['eligible']===0?' Pendência de confirmação, etapa comercial, inteligência ou supressão.':'')
        .($queue['pending']>0 && $queue['confirmed']===0
            ?($professional['enabled']&&$professional['configured']
                ?' Validador profissional ativado: a fila será confirmada automaticamente conforme os créditos e ciclos disponíveis.'
                :' Validador profissional não configurado: a peneira gratuita não confirma caixas. Ative a validação automática no Guardião; aprovação manual por e-mail não é obrigatória.')
            :'');
    // Recipient-specific failures belong to the audit trail, not the global
    // delivery gate. Never treat a terminal failed record as pending work.
    // Worker, Guardian, provider, quota and query failures still block as before.
    $queueWaiting=$queueError==='' && $queue['pending']===0
        && $queue['eligible']===0;
    $queueScheduled=$queueError==='' && $queue['pending']>0
        && $queue['due']===0 && $queue['eligible']===0;
    if($queueScheduled){
        $queueDetail='Existem '.$queue['pending'].' proposta(s) na fila, mas nenhuma atingiu '
            .'o horário programado. O disparador está aguardando a próxima janela; '
            .'as verificações de identidade, Guardião e autorização permanecem obrigatórias.';
    }elseif($queueWaiting){
        $queueDetail='Nenhuma proposta pendente. Aguardando novas empresas qualificadas '
            .'e aprovadas para gerar e enviar a próxima proposta premium.';
    }
    if($queueError==='' && $queue['failed_current']>0){
        $queueDetail.=' '.$queue['failed_current']
            .' falha(s) individual(is) arquivada(s) na campanha atual. '
            .'Sem reenvio automático; novos contatos elegíveis continuam normalmente.';
    }
    $pastFailures=max(0,$queue['failed']-$queue['failed_current']);
    if($queueError==='' && $pastFailures>0 && ($queueWaiting || $queueScheduled)){
        $queueDetail.=' Histórico separado: '.$pastFailures
            .' falha(s) de outras campanhas, sem reativação.';
    }
    $add('queue','Fila elegível',$queueError==='' && $queue['eligible']>0,
        $queueDetail,$queueWaiting||$queueScheduled);

    $lastSent='';
    try{
        if(adm_table_exists('prospector_email_sender_usage')){
            $lastSent=(string)(adm_db()->query("SELECT MAX(sent_at) FROM prospector_email_sender_usage")->fetchColumn()?:'');
        }
    }catch(Throwable){}
    if($lastSent==='')$lastSent=(string)adm_setting('prospector_autopilot_last_email_at','');
    $blockers=array_values(array_map(static fn($check)=>(string)$check['title'],
        array_filter($checks,static fn($check)=>(string)$check['status']==='blocked')));
    $ready=$blockers===[];
    $waiting=$ready && ($queueWaiting || $queueScheduled);
    return [
        'ok'=>true,'ready'=>$ready,'waiting'=>$waiting,'checked_at'=>adm_now(),
        'summary'=>$waiting
            ?($queueScheduled
                ?'Automação saudável. Existem propostas programadas; aguardando o horário de envio.'
                :'Automação saudável. Fila processada; aguardando novas empresas qualificadas para a próxima proposta.')
            :($ready
                ?'As condições observáveis estão prontas. O envio depende do próximo ciclo e da aceitação do provedor.'
                :'Há '.count($blockers).' condição(ões) bloqueando o início do envio automático.'),
        'checks'=>$checks,'blockers'=>$blockers,
        'pipeline_released'=>$released,
        'queue'=>$queue,'worker'=>['last_cycle'=>$lastCycle,'last_success'=>$lastWorker,'status'=>$workerStatus],
        'guardian'=>['allowed'=>$allowed,'safety_paused'=>(bool)($gate['safety_paused']??true),'reason'=>$reason],
        'capacity'=>['active'=>$active,'available'=>$available,'remaining'=>$totalRemaining],
        'professional_verifier'=>$professional,
        'last_sent_at'=>$lastSent,
        'last_sent_label'=>$lastSent!==''?'Último envio registrado: '.$lastSent
            :'Nenhum envio confirmado nos registros consultados.',
        'note'=>'Autenticação SMTP aprovada não comprova entrega. Este diagnóstico é somente leitura.'
    ];
}
