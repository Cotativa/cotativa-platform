<?php

declare(strict_types=1);

require_once __DIR__ . '/finance_payment_allocation.php';

/**
 * Cotativa Live Ops / Matrix Console v4.0.0
 * Read-only observability helpers for the Admin Command Center.
 */

function adm_live_ops_scalar(string $sql,mixed $default=0): mixed
{
    try{
        $v=adm_db()->query($sql)->fetchColumn();
        return $v===false?$default:$v;
    }catch(Throwable){return $default;}
}

function adm_live_ops_row(string $sql): array
{
    try{return adm_db()->query($sql)->fetch()?:[];}catch(Throwable){return [];}
}

function adm_live_ops_social_pipeline(): array
{
    $out=[
      'queue'=>['pending'=>0,'processing'=>0,'retry'=>0,'failed'=>0],
      'worker'=>['last'=>'','age_minutes'=>null,'status'=>'unknown'],
      'media'=>['images_ready'=>0,'videos_ready'=>0,'last_image'=>'','last_video'=>''],
      'publications'=>['facebook'=>['published_24h'=>0,'last'=>''],'instagram'=>['published_24h'=>0,'last'=>''],'youtube'=>['published_24h'=>0,'last'=>'']],
      'last_error'=>'',
    ];
    try{
        if(adm_table_exists('jobs')){
            $rows=adm_db()->query("SELECT status,COUNT(*) total FROM jobs WHERE type IN ('radar_video_generate','radar_image_generate','social_publish') GROUP BY status")->fetchAll()?:[];
            foreach($rows as $r){$st=(string)$r['status'];if(isset($out['queue'][$st]))$out['queue'][$st]=(int)$r['total'];}
        }
        if(adm_table_exists('cron_logs')){
            $r=adm_live_ops_row("SELECT status,finished_at,started_at,
              GREATEST(0,TIMESTAMPDIFF(MINUTE,COALESCE(finished_at,started_at),NOW())) age_minutes
              FROM cron_logs ORDER BY id DESC LIMIT 1");
            $last=(string)($r['finished_at']??$r['started_at']??'');
            $age=array_key_exists('age_minutes',$r)?(int)$r['age_minutes']:null;
            $threshold=max(5,min(60,(int)adm_setting('worker_watchdog_stale_after_minutes',8)));
            $out['worker']=['last'=>$last,'age_minutes'=>$age,'status'=>$age!==null&&$age>$threshold?'stale':(string)($r['status']??'unknown')];
        }
        if(adm_table_exists('social_media_assets')){
            $m=adm_live_ops_row("SELECT SUM(media_type='image' AND status='ready') images_ready,SUM(media_type='video' AND status='ready') videos_ready,MAX(CASE WHEN media_type='image' THEN updated_at END) last_image,MAX(CASE WHEN media_type='video' THEN updated_at END) last_video FROM social_media_assets");
            $out['media']=['images_ready'=>(int)($m['images_ready']??0),'videos_ready'=>(int)($m['videos_ready']??0),'last_image'=>(string)($m['last_image']??''),'last_video'=>(string)($m['last_video']??'')];
        }
        if(adm_table_exists('social_publications')){
            foreach(['facebook','instagram','youtube'] as $ch){
                $st=adm_db()->prepare("SELECT SUM(status='published' AND published_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)) total,MAX(CASE WHEN status='published' THEN published_at END) last_pub FROM social_publications WHERE channel=?");
                $st->execute([$ch]);$r=$st->fetch()?:[];
                $out['publications'][$ch]=['published_24h'=>(int)($r['total']??0),'last'=>(string)($r['last_pub']??'')];
            }
            $e=adm_live_ops_row("SELECT last_error FROM social_publications WHERE last_error IS NOT NULL AND last_error<>'' ORDER BY updated_at DESC LIMIT 1");
            $out['last_error']=(string)($e['last_error']??'');
        }
    }catch(Throwable $e){$out['last_error']='Observability: '.$e->getMessage();}
    return $out;
}

function adm_live_ops_money_br(float $value): string
{
    return 'R$ '.number_format($value,2,',','.');
}

function adm_live_ops_finance_alerts(): array
{
    $alertDays=max(1,min(30,(int)adm_setting('billing_due_alert_days',3)));
    $out=[
        'alert_days'=>$alertDays,
        'due_soon'=>0,
        'due_today'=>0,
        'overdue'=>0,
        'pending_proofs'=>0,
        'email_sent_today'=>0,
        'email_retry'=>0,
        'payments_confirmed_today'=>0,
        'total'=>0,
        'items'=>[],
    ];

    if(!adm_table_exists('billing_charges') || !adm_table_exists('billing_clients')){
        return $out;
    }

    try{
        $clock=new DateTimeImmutable('now',new DateTimeZone('America/Sao_Paulo'));
        $today=$clock->format('Y-m-d');
        $limitDate=$clock->modify('+'.$alertDays.' days')->format('Y-m-d');
        $paidExpr=finance_payment_effective_paid_sql('c','cp');
        $sql="SELECT c.id,c.client_id,c.amount,c.due_date,c.status,c.description,
                    c.installment_number,c.installment_count,
                    cl.name client_name,cl.company_name,
                    ct.title contract_title,
                    ".$paidExpr." paid_amount
             FROM billing_charges c
             LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
             JOIN billing_clients cl ON cl.id=c.client_id
             LEFT JOIN billing_contracts ct ON ct.id=c.contract_id
             WHERE c.status<>'cancelled'
               AND c.due_date<='".$limitDate."'
             ORDER BY c.due_date ASC,c.id ASC";
        $rows=adm_db()->query($sql)->fetchAll()?:[];

        foreach($rows as $row){
            $remaining=max(0.0,round((float)($row['amount']??0)-(float)($row['paid_amount']??0),2));
            if($remaining<=0.001) continue;

            $due=(string)($row['due_date']??'');
            $type='';
            $tone='warn';
            $label='';
            if($due!=='' && $due<$today){
                $type='overdue';
                $tone='danger';
                $label='Em atraso';
                $out['overdue']++;
            }elseif($due===$today){
                $type='due_today';
                $tone='warn';
                $label='Vence hoje';
                $out['due_today']++;
            }elseif($due!=='' && $due>$today){
                $type='due_soon';
                $tone='info';
                $days=max(1,(int)ceil((strtotime($due)-strtotime($today))/86400));
                $label=$days===1?'Vence amanha':'Vence em '.$days.' dias';
                $out['due_soon']++;
            }else{
                continue;
            }

            $client=trim((string)($row['company_name']??''));
            if($client==='') $client=trim((string)($row['client_name']??'Cliente'));
            $service=trim((string)($row['contract_title']??''));
            if($service==='') $service=trim((string)($row['description']??'Cobranca'));
            $installment=(int)($row['installment_number']??0);
            $installmentCount=(int)($row['installment_count']??0);
            if($installment>0 && $installmentCount>0) $service.=' · Parcela '.$installment.'/'.$installmentCount;

            $out['items'][]=[
                'type'=>$type,
                'tone'=>$tone,
                'label'=>$label,
                'client'=>$client,
                'detail'=>$service.' · '.adm_live_ops_money_br($remaining),
                'date'=>$due!==''?date('d/m/Y',strtotime($due)):'',
                'amount'=>$remaining,
                'url'=>'/admin/billing-lab.php?client='.(int)$row['client_id'].'#charge-'.(int)$row['id'],
            ];
        }

        if(adm_table_exists('billing_proofs')){
            $proofRows=adm_db()->query(
                "SELECT pr.id,pr.client_id,pr.charge_id,pr.declared_amount,pr.uploaded_at,
                        cl.name client_name,cl.company_name,
                        c.description,ct.title contract_title
                 FROM billing_proofs pr
                 JOIN billing_clients cl ON cl.id=pr.client_id
                 JOIN billing_charges c ON c.id=pr.charge_id
                 LEFT JOIN billing_contracts ct ON ct.id=c.contract_id
                 WHERE pr.status='pending'
                 ORDER BY pr.uploaded_at ASC,pr.id ASC"
            )->fetchAll()?:[];

            $out['pending_proofs']=count($proofRows);
            foreach($proofRows as $row){
                $client=trim((string)($row['company_name']??''));
                if($client==='') $client=trim((string)($row['client_name']??'Cliente'));
                $service=trim((string)($row['contract_title']??''));
                if($service==='') $service=trim((string)($row['description']??'Cobranca'));
                $out['items'][]=[
                    'type'=>'pending_proof',
                    'tone'=>'warn',
                    'label'=>'Comprovante aguardando',
                    'client'=>$client,
                    'detail'=>$service.' · declarado '.adm_live_ops_money_br((float)($row['declared_amount']??0)),
                    'date'=>!empty($row['uploaded_at'])?date('d/m/Y H:i',strtotime((string)$row['uploaded_at'])):'',
                    'amount'=>(float)($row['declared_amount']??0),
                    'url'=>'/admin/billing-lab.php?client='.(int)$row['client_id'].'#proof-'.(int)$row['id'],
                ];
            }
        }

        if(adm_table_exists('billing_communications')){
            $st=adm_db()->prepare(
                "SELECT bc.id,bc.client_id,bc.communication_type,bc.status,bc.sent_at,bc.updated_at,bc.last_error,
                        cl.name client_name,cl.company_name
                 FROM billing_communications bc
                 JOIN billing_clients cl ON cl.id=bc.client_id
                 WHERE bc.channel='email'
                   AND (bc.status='retry' OR (bc.status='sent' AND DATE(bc.sent_at)=?))
                 ORDER BY CASE WHEN bc.status='retry' THEN 0 ELSE 1 END,COALESCE(bc.sent_at,bc.updated_at) DESC
                 LIMIT 8"
            );
            $st->execute(array($today));
            $emailRows=$st->fetchAll()?:[];

            $count=adm_db()->prepare("SELECT COUNT(*) FROM billing_communications WHERE channel='email' AND status='sent' AND DATE(sent_at)=?");
            $count->execute(array($today));
            $out['email_sent_today']=(int)$count->fetchColumn();

            $out['email_retry']=(int)adm_db()->query(
                "SELECT COUNT(*) FROM billing_communications WHERE channel='email' AND status='retry'"
            )->fetchColumn();

            foreach($emailRows as $row){
                $client=trim((string)($row['company_name']??''));
                if($client==='') $client=trim((string)($row['client_name']??'Cliente'));
                $isRetry=(string)($row['status']??'')==='retry';
                $type=(string)($row['communication_type']??'');
                $labels=[
                    'reminder_3d'=>'Lembrete de cobrança',
                    'due_today'=>'Vencimento',
                    'overdue'=>'Cobrança em atraso',
                    'payment_thanks'=>'Confirmação de pagamento',
                ];
                $detail=$labels[$type]??'E-mail financeiro';
                if($isRetry && trim((string)($row['last_error']??''))!==''){
                    $err=trim((string)$row['last_error']);
                    if(function_exists('mb_substr')) $err=mb_substr($err,0,120,'UTF-8');
                    else $err=substr($err,0,120);
                    $detail.=' · '.$err;
                }
                $out['items'][]=[
                    'type'=>$isRetry?'email_retry':'email_sent',
                    'tone'=>$isRetry?'danger':'good',
                    'label'=>$isRetry?'Falha no e-mail':'E-mail enviado',
                    'client'=>$client,
                    'detail'=>$detail,
                    'date'=>!empty($row['sent_at'])
                        ?date('d/m/Y H:i',strtotime((string)$row['sent_at']))
                        :(!empty($row['updated_at'])?date('d/m/Y H:i',strtotime((string)$row['updated_at'])):''),
                    'amount'=>0,
                    'url'=>'/admin/billing-lab.php#finance-communications',
                ];
            }
        }

        if(adm_table_exists('billing_payments')){
            $count=adm_db()->prepare("SELECT COUNT(*) FROM billing_payments WHERE DATE(paid_at)=?");
            $count->execute(array($today));
            $out['payments_confirmed_today']=(int)$count->fetchColumn();

            $st=adm_db()->prepare(
                "SELECT p.id,p.client_id,p.amount,p.paid_at,cl.name client_name,cl.company_name,
                        c.description,ct.title contract_title
                 FROM billing_payments p
                 JOIN billing_clients cl ON cl.id=p.client_id
                 JOIN billing_charges c ON c.id=p.charge_id
                 LEFT JOIN billing_contracts ct ON ct.id=c.contract_id
                 WHERE DATE(p.paid_at)=?
                 ORDER BY p.paid_at DESC,p.id DESC
                 LIMIT 4"
            );
            $st->execute(array($today));
            foreach($st->fetchAll()?:[] as $row){
                $client=trim((string)($row['company_name']??''));
                if($client==='') $client=trim((string)($row['client_name']??'Cliente'));
                $service=trim((string)($row['contract_title']??''));
                if($service==='') $service=trim((string)($row['description']??'Pagamento'));
                $out['items'][]=[
                    'type'=>'payment_confirmed',
                    'tone'=>'good',
                    'label'=>'Pagamento confirmado',
                    'client'=>$client,
                    'detail'=>$service.' · '.adm_live_ops_money_br((float)($row['amount']??0)),
                    'date'=>!empty($row['paid_at'])?date('d/m/Y H:i',strtotime((string)$row['paid_at'])):'',
                    'amount'=>(float)($row['amount']??0),
                    'url'=>'/admin/billing-lab.php?client='.(int)$row['client_id'],
                ];
            }
        }

        $priority=['email_retry'=>0,'overdue'=>1,'due_today'=>2,'pending_proof'=>3,'due_soon'=>4,'payment_confirmed'=>5,'email_sent'=>6];
        usort($out['items'],static function(array $a,array $b) use($priority): int{
            $pa=$priority[(string)($a['type']??'')]??9;
            $pb=$priority[(string)($b['type']??'')]??9;
            if($pa!==$pb) return $pa<=>$pb;
            return strcmp((string)($a['date']??''),(string)($b['date']??''));
        });
        $out['items']=array_slice($out['items'],0,10);
        $out['total']=$out['due_soon']+$out['due_today']+$out['overdue']+$out['pending_proofs']+$out['email_retry'];
    }catch(Throwable $e){
        adm_log('FINANCE_ALERTS_SUMMARY_ERROR',['error'=>$e->getMessage()]);
    }

    return $out;
}

function adm_live_ops_summary(): array
{
    $jobs=['pending'=>0,'processing'=>0,'retry'=>0,'failed'=>0,'done_24h'=>0];
    try{
        foreach(adm_db()->query("SELECT status,COUNT(*) total FROM jobs GROUP BY status")->fetchAll() as $r){
            $st=(string)$r['status']; if(isset($jobs[$st]))$jobs[$st]=(int)$r['total'];
        }
        $jobs['done_24h']=(int)adm_live_ops_scalar("SELECT COUNT(*) FROM jobs WHERE status='done' AND updated_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)",0);
    }catch(Throwable){}

    $runs=adm_live_ops_row("SELECT COUNT(*) total,SUM(status='done') done_count,SUM(status='failed') failed_count,
      AVG(CASE WHEN finished_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND,started_at,finished_at) END) avg_seconds
      FROM job_runs WHERE started_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)");
    $runTotal=(int)($runs['total']??0);$runDone=(int)($runs['done_count']??0);$runFailed=(int)($runs['failed_count']??0);
    $success=($runDone+$runFailed)>0?round(($runDone/($runDone+$runFailed))*100,1):0.0;

    $cron=adm_live_ops_row("SELECT status,message,jobs_processed,started_at,finished_at,
      GREATEST(0,TIMESTAMPDIFF(MINUTE,COALESCE(finished_at,started_at),NOW())) age_minutes
      FROM cron_logs ORDER BY id DESC LIMIT 1");
    $lastWorker=(string)($cron['finished_at']??$cron['started_at']??'');
    $workerAge=array_key_exists('age_minutes',$cron)?(int)$cron['age_minutes']:null;
    $workerThreshold=max(5,min(60,(int)adm_setting('worker_watchdog_stale_after_minutes',8)));
    $workerStatus=(string)($cron['status']??'unknown');
    if($workerAge!==null&&$workerAge>$workerThreshold)$workerStatus='stale';

    $idx=adm_live_ops_row("SELECT COUNT(*) pages,
      SUM(operational_status='indexed') indexed,
      SUM(operational_status='waiting_google') waiting_google,
      SUM(operational_status='low_discovery') low_discovery,
      SUM(operational_status='technical_issue') technical_issue,
      SUM(operational_status='persistent') persistent
      FROM indexation_monitor");

    $links=adm_live_ops_row("SELECT SUM(status='active') active,SUM(status='observed') observed FROM seo_internal_links");
    $sim=adm_live_ops_row("SELECT COUNT(*) pairs,SUM(status='duplicate') duplicate_count,SUM(status='structural') structural_count FROM seo_similarity_pairs");
    $ai=adm_live_ops_row("SELECT SUM(calls) calls,SUM(successes) successes,SUM(quota_hits) quota_hits,SUM(errors) errors,SUM(fallbacks) fallbacks
      FROM ai_model_usage WHERE usage_date=CURDATE()");
    $limited=(int)adm_live_ops_scalar("SELECT COUNT(*) FROM ai_model_state WHERE cooldown_until IS NOT NULL AND cooldown_until>NOW()",0);
    $aiEnabled=0;try{$cfg=adm_ai_router_settings();foreach(($cfg['models']??[]) as $m)if(!empty($m['enabled']))$aiEnabled++;}catch(Throwable){}
    $manual=(int)adm_live_ops_scalar("SELECT COUNT(*) FROM autopilot_manual_exceptions WHERE status IN ('open','retrying')",0);
    $authAttention=adm_table_exists('social_connections')
      ?(int)adm_live_ops_scalar("SELECT COUNT(*) FROM social_connections WHERE status='reauthorize'",0)
      :0;
    $manualTotal=$manual+$authAttention;
    $socialDrafts=adm_table_exists('social_posts')?(int)adm_live_ops_scalar("SELECT COUNT(*) FROM social_posts WHERE status='draft'",0):0;
    $socialFailed=adm_table_exists('social_posts')?(int)adm_live_ops_scalar("SELECT COUNT(*) FROM social_posts WHERE status='failed'",0):0;
    $socialActive=adm_table_exists('social_posts')?(int)adm_live_ops_scalar("SELECT COUNT(*) FROM social_posts WHERE status IN ('approved','scheduled','publishing')",0):0;
    $finance=adm_live_ops_finance_alerts();
    $changesToday=(int)adm_live_ops_scalar("SELECT COUNT(*) FROM autopilot_changes WHERE applied_at>=CURDATE()",0);
    $editorialToday=(int)adm_live_ops_scalar("SELECT COUNT(*) FROM editorial_publications WHERE applied_at>=CURDATE()",0);
    $sc=adm_table_exists('search_console_summary')?adm_live_ops_row("SELECT * FROM search_console_summary WHERE id=1"):[];

    $attention=[];
    if($manual>0)$attention[]=['tone'=>'danger','label'=>'Exceções manuais','value'=>$manual,'detail'=>'Itens que realmente precisam de decisão humana','url'=>adm_url('autopilot')];
    if($authAttention>0)$attention[]=['tone'=>'danger','label'=>'Integração precisa reautorizar','value'=>$authAttention,'detail'=>'Uma conexão externa perdeu autorização e precisa ser reconectada','url'=>adm_url('social-media')];
    if($socialFailed>0)$attention[]=['tone'=>'danger','label'=>'Publicações com falha','value'=>$socialFailed,'detail'=>'Redes sociais precisam de revisão ou nova tentativa','url'=>adm_url('social-media')];
    if($socialDrafts>0)$attention[]=['tone'=>'warn','label'=>'Conteúdos aguardando aprovação','value'=>$socialDrafts,'detail'=>'Rascunhos prontos para revisar/publicar','url'=>adm_url('social-media')];
    if($jobs['retry']>0)$attention[]=['tone'=>'warn','label'=>'Retries','value'=>$jobs['retry'],'detail'=>'Tarefas aguardando nova tentativa automática','url'=>adm_url('jobs')];
    if((int)($idx['technical_issue']??0)>0)$attention[]=['tone'=>'danger','label'=>'Indexação técnica','value'=>(int)$idx['technical_issue'],'detail'=>'Corrigir antes de insistir no Google','url'=>adm_url('indexation')];
    if((int)($idx['persistent']??0)>0)$attention[]=['tone'=>'warn','label'=>'Indexação persistente','value'=>(int)$idx['persistent'],'detail'=>'URLs que já passaram por verificações repetidas','url'=>adm_url('indexation')];
    if($limited>0)$attention[]=['tone'=>'warn','label'=>'Modelos em cooldown','value'=>$limited,'detail'=>'O Router está desviando carga automaticamente','url'=>adm_url('gemini')];
    if((int)($sim['duplicate_count']??0)>0)$attention[]=['tone'=>'danger','label'=>'Duplicação real','value'=>(int)$sim['duplicate_count'],'detail'=>'Conteúdo que merece ação editorial','url'=>adm_url('similarity')];
    if((int)($finance['overdue']??0)>0)$attention[]=['tone'=>'danger','label'=>'Cobrancas em atraso','value'=>(int)$finance['overdue'],'detail'=>'Recebimentos vencidos aguardando acao','url'=>'/admin/billing-lab.php'];
    if((int)($finance['pending_proofs']??0)>0)$attention[]=['tone'=>'warn','label'=>'Comprovantes aguardando','value'=>(int)$finance['pending_proofs'],'detail'=>'Pagamentos enviados pelo cliente para conferencia','url'=>'/admin/billing-lab.php'];
    if((int)($finance['email_retry']??0)>0)$attention[]=['tone'=>'danger','label'=>'E-mails financeiros com falha','value'=>(int)$finance['email_retry'],'detail'=>'O SMTP tentara novamente; abra o Finance Lab para ver o erro','url'=>'/admin/billing-lab.php#finance-communications'];
    if(!$attention)$attention[]=['tone'=>'good','label'=>'Sem bloqueios críticos','value'=>0,'detail'=>'O sistema está operando sem pendência crítica detectada','url'=>adm_url('jobs')];

    return [
      'server_time'=>adm_now(),
      'worker'=>['status'=>$workerStatus,'last'=>$lastWorker,'age'=>$workerAge,'jobs'=>(int)($cron['jobs_processed']??0),'message'=>(string)($cron['message']??'')],
      'automation'=>$jobs+['runs_24h'=>$runTotal,'success_24h'=>$success,'failed_runs_24h'=>$runFailed,'avg_seconds'=>(int)round((float)($runs['avg_seconds']??0)),'manual_exceptions'=>$manualTotal,'auth_attention'=>$authAttention],
      'ai'=>[
        'calls'=>(int)($ai['calls']??0),'successes'=>(int)($ai['successes']??0),'quota_hits'=>(int)($ai['quota_hits']??0),
        'errors'=>(int)($ai['errors']??0),'fallbacks'=>(int)($ai['fallbacks']??0),'limited_models'=>$limited,'enabled_models'=>$aiEnabled,
        'internal_used'=>function_exists('adm_ai_daily_calls')?adm_ai_daily_calls():0,'internal_limit'=>(int)adm_setting('gemini_daily_limit',20)
      ],
      'indexation'=>[
        'pages'=>(int)($idx['pages']??0),'indexed'=>(int)($idx['indexed']??0),'waiting_google'=>(int)($idx['waiting_google']??0),
        'low_discovery'=>(int)($idx['low_discovery']??0),'technical_issue'=>(int)($idx['technical_issue']??0),'persistent'=>(int)($idx['persistent']??0)
      ],
      'seo'=>[
        'links_active'=>(int)($links['active']??0),'links_observed'=>(int)($links['observed']??0),
        'similarity_pairs'=>(int)($sim['pairs']??0),'duplicates'=>(int)($sim['duplicate_count']??0),'structural'=>(int)($sim['structural_count']??0)
      ],
      'today'=>['changes'=>$changesToday,'editorial_publications'=>$editorialToday],
      'social'=>['drafts'=>$socialDrafts,'failed'=>$socialFailed,'active'=>$socialActive],
      'finance'=>$finance,
      'social_pipeline'=>adm_live_ops_social_pipeline(),
      'operations'=>function_exists('adm_operation_recent')?adm_operation_recent(12):[],
      'integrations'=>function_exists('adm_operation_integrations')?adm_operation_integrations():[],
      'search_console'=>[
        'clicks'=>(float)($sc['clicks']??0),'impressions'=>(float)($sc['impressions']??0),
        'ctr'=>(float)($sc['ctr']??0),'position'=>(float)($sc['position']??0),'updated_at'=>(string)($sc['updated_at']??'')
      ],
      'attention'=>$attention,
    ];
}

function adm_live_ops_job_label(string $type): string
{
    return match($type){
      'autopilot_page_fix'=>'SEO FIX','autopilot_verify'=>'VERIFY','url_inspection'=>'GOOGLE INSPECT',
      'search_console_sync'=>'SEARCH CONSOLE','gemini_editorial_segment'=>'EDITORIAL AI',
      'gemini_segment_review'=>'GEMINI REVIEW','gemini_category_dna'=>'CATEGORY DNA',
      'seo_internal_links_refresh'=>'INTERNAL LINKS','seo_similarity_audit'=>'SIMILARITY',
      'seo_schema_audit'=>'SCHEMA','seo_local_audit'=>'SEO AUDIT','social_publish'=>'SOCIAL PUBLISH','system_health'=>'SYSTEM',
      'gemini_healthcheck'=>'AI HEALTH',default=>strtoupper(str_replace('_',' ',$type))
    };
}


function adm_live_ops_due_label(?int $ts): string
{
    if(!$ts) return 'sem horário previsto';
    $delta=$ts-time();
    if($delta<=0) return 'agora';
    if($delta<60) return 'em menos de 1 min';
    if($delta<3600) return 'em '.(int)ceil($delta/60).' min';
    if($delta<86400){
        $h=(int)floor($delta/3600);$m=(int)ceil(($delta%3600)/60);
        return 'em '.$h.'h'.($m>0?' '.$m.'min':'');
    }
    $d=(int)floor($delta/86400);$h=(int)floor(($delta%86400)/3600);
    return 'em '.$d.'d'.($h>0?' '.$h.'h':'');
}

function adm_live_ops_next_timestamp(string $last,int $intervalHours): int
{
    $intervalHours=max(1,$intervalHours);
    if($last==='' || strtotime($last)===false) return time();
    return strtotime($last)+($intervalHours*3600);
}

function adm_live_ops_observation_events(): array
{
    $items=[];$now=time();$bucket=(int)(floor($now/300)*300);$at=date('Y-m-d H:i:s',$bucket);
    $db=adm_db();

    try{
        $due=(int)$db->query("SELECT COUNT(*) FROM jobs WHERE status IN ('pending','retry') AND run_after<=NOW()")->fetchColumn();
        $processing=(int)$db->query("SELECT COUNT(*) FROM jobs WHERE status='processing'")->fetchColumn();
        $future=(int)$db->query("SELECT COUNT(*) FROM jobs WHERE status='retry' AND run_after>NOW()")->fetchColumn();
        $nextRetry=(string)($db->query("SELECT MIN(run_after) FROM jobs WHERE status='retry' AND run_after>NOW()")->fetchColumn()?:'');
        $nextTs=$nextRetry!==''&&strtotime($nextRetry)!==false?strtotime($nextRetry):null;
        $msg=$due.' tarefa(s) vencida(s) · '.$processing.' processando';
        if($future>0)$msg.=' · '.$future.' retry(s) futuro(s) · próximo '.adm_live_ops_due_label($nextTs);
        elseif($due===0&&$processing===0)$msg.=' · fila em observação';
        $items[]=['key'=>'observe:queue:'.$bucket,'at'=>$at,'category'=>'observe','level'=>$due>0?'info':'success','channel'=>'QUEUE WATCH','message'=>$msg,'subject'=>''];
    }catch(Throwable){}

    try{
        $pages=(int)$db->query("SELECT COUNT(*) FROM indexation_monitor")->fetchColumn();
        $indexed=(int)$db->query("SELECT COUNT(*) FROM indexation_monitor WHERE operational_status='indexed'")->fetchColumn();
        $waiting=(int)$db->query("SELECT COUNT(*) FROM indexation_monitor WHERE operational_status='waiting_google'")->fetchColumn();
        $low=(int)$db->query("SELECT COUNT(*) FROM indexation_monitor WHERE operational_status='low_discovery'")->fetchColumn();
        $hours=max(1,min(48,(int)adm_setting('indexation_intelligence_interval_hours',6)));
        $last=(string)adm_setting('indexation_intelligence_last_run','');
        $next=adm_live_ops_next_timestamp($last,$hours);
        $items[]=['key'=>'observe:indexation:'.$bucket,'at'=>$at,'category'=>'observe','level'=>'info','channel'=>'INDEX WATCH',
          'message'=>$pages.' monitoradas · '.$indexed.' indexadas · '.$waiting.' aguardando Google · '.$low.' pouco descobertas · próxima inteligência '.adm_live_ops_due_label($next),'subject'=>''];
    }catch(Throwable){}

    try{
        $low=(int)$db->query("SELECT COUNT(*) FROM indexation_monitor WHERE operational_status='low_discovery'")->fetchColumn();
        $reinforced=(int)$db->query("SELECT COUNT(*) FROM indexation_monitor WHERE operational_status IN ('low_discovery','waiting_google') AND discovery_state='reinforced'")->fetchColumn();
        $noPath=(int)$db->query("SELECT COUNT(*) FROM indexation_monitor WHERE operational_status='low_discovery' AND discovery_state='no_indexed_path'")->fetchColumn();
        $hours=max(3,min(72,(int)adm_setting('discovery_boost_interval_hours',12)));
        $last=(string)adm_setting('discovery_boost_last_run','');
        $next=adm_live_ops_next_timestamp($last,$hours);
        $items[]=['key'=>'observe:discovery:'.$bucket,'at'=>$at,'category'=>'observe','level'=>$noPath>0?'info':'success','channel'=>'DISCOVERY WATCH',
          'message'=>$low.' pouco descoberta(s) · '.$reinforced.' reforçada(s) por fonte indexada · '.$noPath.' ainda sem caminho indexado · próximo Boost '.adm_live_ops_due_label($next),'subject'=>''];
    }catch(Throwable){}

    try{
        $infra=max(6,min(168,(int)adm_setting('seo_infrastructure_interval_hours',24)));
        $simLast=(string)adm_setting('seo_similarity_last_run','');
        $linksLast=(string)adm_setting('seo_internal_links_last_run','');
        $simNext=adm_live_ops_next_timestamp($simLast,$infra);
        $linksNext=adm_live_ops_next_timestamp($linksLast,$infra);
        $pairs=(int)$db->query("SELECT COUNT(*) FROM seo_similarity_pairs")->fetchColumn();
        $duplicates=(int)$db->query("SELECT COUNT(*) FROM seo_similarity_pairs WHERE status='duplicate'")->fetchColumn();
        $activeLinks=(int)$db->query("SELECT COUNT(*) FROM seo_internal_links WHERE status='active'")->fetchColumn();

        $items[]=['key'=>'observe:similarity:'.$bucket,'at'=>$at,'category'=>'observe','level'=>$duplicates>0?'warning':'success','channel'=>'SIMILARITY WATCH',
          'message'=>$pairs.' pares monitorados · '.$duplicates.' duplicação(ões) real(is) · próxima auditoria '.adm_live_ops_due_label($simNext),'subject'=>''];

        $items[]=['key'=>'observe:links:'.$bucket,'at'=>$at,'category'=>'observe','level'=>'success','channel'=>'LINKS WATCH',
          'message'=>$activeLinks.' links estratégicos ativos · próximo recálculo '.adm_live_ops_due_label($linksNext),'subject'=>''];
    }catch(Throwable){}

    try{
        $geoHours=max(1,min(168,(int)adm_setting('geo_audit_interval_hours',12)));
        $geoLast=(string)adm_setting('geo_last_audit_at','');
        $geoNext=adm_live_ops_next_timestamp($geoLast,$geoHours);
        $avg=(int)adm_setting('geo_readiness_average',0);
        $items[]=['key'=>'observe:geo:'.$bucket,'at'=>$at,'category'=>'observe','level'=>$avg>=85?'success':'info','channel'=>'GEO WATCH',
          'message'=>'AI Readiness '.$avg.'/100 · próxima auditoria '.adm_live_ops_due_label($geoNext),'subject'=>''];
    }catch(Throwable){}

    try{
        $enabled=0;
        $cfg=adm_ai_router_settings();
        foreach(($cfg['models']??[]) as $m)if(!empty($m['enabled']))$enabled++;
        $limited=(int)$db->query("SELECT COUNT(*) FROM ai_model_state WHERE cooldown_until IS NOT NULL AND cooldown_until>NOW()")->fetchColumn();
        $nextCooldown=(string)($db->query("SELECT MIN(cooldown_until) FROM ai_model_state WHERE cooldown_until IS NOT NULL AND cooldown_until>NOW()")->fetchColumn()?:'');
        $coolTs=$nextCooldown!==''&&strtotime($nextCooldown)!==false?strtotime($nextCooldown):null;
        $available=max(0,$enabled-$limited);
        $msg=$available.' modelo(s) disponível(is) · '.$limited.' em cooldown';
        if($limited>0)$msg.=' · próxima liberação '.adm_live_ops_due_label($coolTs);
        $items[]=['key'=>'observe:ai:'.$bucket,'at'=>$at,'category'=>'observe','level'=>$limited>0?'warning':'success','channel'=>'AI WATCH','message'=>$msg,'subject'=>''];
    }catch(Throwable){}

    try{
        $providers=['cloudflare'=>'Cloudflare Workers AI','pollinations'=>'Pollinations','huggingface'=>'Hugging Face'];
        $cooling=[];$dailyExhausted=false;$nextTs=null;
        foreach($providers as $provider=>$label){
            $until=trim((string)adm_setting('radar_image_'.$provider.'_cooldown_until',''));
            $reason=trim((string)adm_setting('radar_image_'.$provider.'_cooldown_reason',''));
            $ts=$until!==''&&strtotime($until)!==false?strtotime($until):null;
            if($ts===null||$ts<=time()) continue;
            $isDaily=preg_match('/daily free allocation|used up your daily|neurons|limite di[aá]rio|cota gratuita/iu',$reason)===1;
            if($isDaily) $dailyExhausted=true;
            $cooling[]=$label.($isDaily?' · cota FREE diária esgotada':' · cooldown');
            if($nextTs===null||$ts<$nextTs)$nextTs=$ts;
        }

        if($cooling){
            $msg=implode(' · ',$cooling);
            if($nextTs!==null)$msg.=' · próxima liberação '.adm_live_ops_due_label($nextTs);
            $items[]=[
                'key'=>'observe:image-quota:'.$bucket,
                'at'=>$at,
                'category'=>'observe',
                'level'=>'warning',
                'channel'=>'IMAGE WATCH',
                'message'=>($dailyExhausted?'COTA FREE ESGOTADA · ':'').$msg,
                'subject'=>''
            ];
        }
    }catch(Throwable){}

    try{
        $hours=max(1,min(48,(int)adm_setting('sitemap_google_sync_interval_hours',6)));
        $last=(string)adm_setting('sitemap_google_last_sync','');
        $next=adm_live_ops_next_timestamp($last,$hours);
        $items[]=['key'=>'observe:google:'.$bucket,'at'=>$at,'category'=>'observe','level'=>'info','channel'=>'GOOGLE WATCH',
          'message'=>'Sitemap/Search Console monitorados · próxima sincronização de status '.adm_live_ops_due_label($next),'subject'=>''];
    }catch(Throwable){}

    try{
        $enabled=(bool)adm_setting('deploy_remote_enabled',false);
        $remote=(string)adm_setting('deploy_last_checked_version','');
        $checked=(string)adm_setting('deploy_last_checked_at','');
        $newer=$remote!=='' && version_compare($remote,COTATIVA_ADMIN_VERSION,'>');
        $msg='produção v'.COTATIVA_ADMIN_VERSION.' · bridge '.($enabled?'ativo':'desabilitado');
        if($remote!=='') $msg.=' · GitHub v'.$remote.($newer?' disponível':' verificada');
        if($checked!=='') $msg.=' · checado '.date('d/m H:i',strtotime($checked));
        $items[]=['key'=>'observe:deploy:'.$bucket,'at'=>$at,'category'=>'observe','level'=>$newer?'warning':($enabled?'success':'info'),'channel'=>'DEPLOY WATCH','message'=>$msg,'subject'=>''];
    }catch(Throwable){}

    return $items;
}

function adm_live_ops_matrix_events(int $limit=80): array
{
    $limit=max(20,min(200,$limit));$items=adm_live_ops_observation_events();
    try{
        foreach(adm_db()->query("SELECT e.*,p.route FROM autopilot_events e LEFT JOIN pages p ON p.id=e.page_id ORDER BY e.id DESC LIMIT 35")->fetchAll() as $r){
            $items[]=['key'=>'autopilot:'.$r['id'],'at'=>(string)$r['created_at'],'category'=>'autopilot','level'=>(string)$r['severity'],
              'channel'=>strtoupper((string)$r['event_type']),'message'=>(string)$r['title'].(!empty($r['message'])?' · '.(string)$r['message']:''),
              'subject'=>(string)($r['route']??'')];
        }
    }catch(Throwable){}
    try{
        foreach(adm_db()->query("SELECT * FROM ai_model_events ORDER BY id DESC LIMIT 35")->fetchAll() as $r){
            $status=(string)$r['status'];$level=$status==='success'?'success':(in_array($status,['limited','degraded'],true)?'warning':'error');
            $msg=(string)$r['task_type'].' · '.(string)$r['model'].' · HTTP '.(string)($r['http_code']??0);
            if(!empty($r['latency_ms']))$msg.=' · '.number_format(((int)$r['latency_ms'])/1000,1,',','.').'s';
            if(!empty($r['is_fallback']))$msg.=' · fallback';
            if(!empty($r['error_message']))$msg.=' · '.mb_substr((string)$r['error_message'],0,220);
            $items[]=['key'=>'ai:'.$r['id'],'at'=>(string)$r['created_at'],'category'=>'ai','level'=>$level,'channel'=>'AI ROUTER','message'=>$msg,'subject'=>''];
        }
    }catch(Throwable){}
    try{
        foreach(adm_db()->query("SELECT r.*,j.type FROM job_runs r JOIN jobs j ON j.id=r.job_id ORDER BY r.id DESC LIMIT 35")->fetchAll() as $r){
            $status=(string)$r['status'];
            $runMessage=(string)($r['message']??'');
            $quotaNotice=$status==='failed'
                && preg_match('/daily free allocation|used up your daily|neurons|quota|cota gratuita|free tier|resource[_ ]?exhausted|rate limit|HTTP 429|\b429\b/iu',$runMessage)===1;
            $level=$status==='done'?'success':($status==='running'?'info':($quotaNotice?'warning':'error'));
            $at=(string)($r['finished_at']?:$r['started_at']);
            $display=$status==='running'?'executando':($runMessage!==''?$runMessage:$status);
            if($quotaNotice)$display='COTA FREE / COOLDOWN · '.$display;
            $msg='#'.(int)$r['job_id'].' · '.$display;
            $items[]=['key'=>'run:'.$r['id'].':'.$status,'at'=>$at,'category'=>'worker','level'=>$level,'channel'=>adm_live_ops_job_label((string)$r['type']),'message'=>$msg,'subject'=>''];
        }
    }catch(Throwable){}
    try{
        foreach(adm_db()->query("SELECT c.*,p.route FROM autopilot_changes c JOIN pages p ON p.id=c.page_id ORDER BY c.id DESC LIMIT 20")->fetchAll() as $r){
            $at=(string)($r['verified_at']?:$r['applied_at']?:$r['created_at']);
            $score=(int)$r['before_score'].(!is_null($r['after_score'])?' → '.(int)$r['after_score']:'');
            $items[]=['key'=>'change:'.$r['id'].':'.(string)$r['status'],'at'=>$at,'category'=>'edit','level'=>(string)$r['status']==='rolled_back'?'warning':'success',
              'channel'=>'EDIT '.strtoupper((string)$r['change_type']),'message'=>(string)$r['route'].' · score '.$score,'subject'=>(string)$r['route']];
        }
    }catch(Throwable){}
    try{
        foreach(adm_db()->query("SELECT * FROM cron_logs ORDER BY id DESC LIMIT 12")->fetchAll() as $r){
            $at=(string)($r['finished_at']?:$r['started_at']);$st=(string)$r['status'];
            $items[]=['key'=>'cron:'.$r['id'].':'.$st,'at'=>$at,'category'=>'worker','level'=>$st==='done'?'success':($st==='running'?'info':'error'),
              'channel'=>'WORKER','message'=>(string)($r['message']?:$st).' · '.(int)($r['jobs_processed']??0).' job(s)','subject'=>''];
        }
    }catch(Throwable){}

    try{
        if(adm_table_exists('deploy_events')){
            foreach(adm_db()->query("SELECT * FROM deploy_events ORDER BY id DESC LIMIT 25")->fetchAll() as $r){
                $sev=(string)$r['severity'];$level=$sev==='error'?'error':($sev==='warning'?'warning':($sev==='success'?'success':'info'));
                $items[]=['key'=>'deploy:'.$r['id'],'at'=>(string)$r['created_at'],'category'=>'worker','level'=>$level,
                  'channel'=>(string)$r['event_type'],'message'=>(string)$r['message'],'subject'=>!empty($r['run_id'])?'deploy #'.(int)$r['run_id']:''];
            }
        }
    }catch(Throwable){}

    usort($items,static fn(array $a,array $b):int=>strcmp((string)$b['at'],(string)$a['at']));
    return array_slice($items,0,$limit);
}
