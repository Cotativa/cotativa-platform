<?php

declare(strict_types=1);

require_once __DIR__.'/approved_outreach.php';
require_once __DIR__.'/../prospector_recipient_policy.php';

function adm_prospector_autopilot_prepare_pending_opportunities(int $maxPerCycle=6): array
{
    if(!(bool)adm_setting('prospector_pipeline_outreach_enabled',false))
        return ['ran'=>false,'reason'=>'outreach_not_released'];
    if(!(bool)adm_setting('prospector_autopilot_enabled',true)) return ['ran'=>false,'reason'=>'disabled'];
    // V3 receives already-approved, immutable V2 drafts from the separate
    // stage queue. Re-analyzing a queued contact here can consume AI credits,
    // change the saved subject, and reintroduce the stale-draft blocker.
    // Do not touch those saved proposals; last-moment preflight still runs.
    if(adm_prospector_active_campaign()==='professional_opportunity_v3_202612'){
        return ['ran'=>true,'reason'=>'approved_v2_snapshot_no_reanalysis',
            'considered'=>0,'analyzed'=>0,'prepared'=>0,'ready'=>0,
            'deferred'=>0,'failed'=>0];
    }
    if(!adm_table_exists('prospector_outreach_queue')||!adm_table_exists('prospector_leads')){
        return ['ran'=>false,'reason'=>'queue_unavailable'];
    }

    $capacity=function_exists('adm_prospector_email_sender_capacity')
        ?adm_prospector_email_sender_capacity()
        :['remaining_total'=>0,'capacity_total'=>0,'sent_current_windows'=>0,'active_senders'=>0];
    $remaining=max(0,(int)($capacity['remaining_total']??0));
    if($remaining<=0) return [
        'ran'=>false,'reason'=>'sender_capacity',
        'active_senders'=>(int)($capacity['active_senders']??0),
        'capacity_total'=>(int)($capacity['capacity_total']??0),
        'sent_current_windows'=>(int)($capacity['sent_current_windows']??0)
    ];

    $limit=max(1,min(12,min($maxPerCycle,$remaining)));
    // Filter before any paid AI/intelligence preparation, not only at SMTP.
    $allowedRecipients=adm_prospector_recipient_domain_allowed_sql('q');
    $rows=adm_db()->query("SELECT q.id queue_id,q.lead_id,q.search_run_id,q.recipient,l.score,l.status
        FROM prospector_outreach_queue q
        JOIN prospector_leads l ON l.id=q.lead_id
        WHERE q.status='pending'
          AND q.channel='email'
          AND q.campaign_key='".adm_prospector_active_campaign()."'
          AND q.scheduled_at<=NOW()
          AND q.attempts<3
          AND ".$allowedRecipients."
          AND EXISTS (SELECT 1 FROM prospector_email_verifications v
            WHERE v.email_key=q.recipient_key AND v.status='confirmed')
          AND l.status IN ('new','analyzing','qualified')
          AND NOT EXISTS (
            SELECT 1 FROM prospector_suppressions s
            WHERE s.email_key=q.recipient_key AND s.active=1
          )
        ORDER BY
          l.score DESC,q.scheduled_at ASC,q.id ASC
        LIMIT ".$limit)->fetchAll()?:[];

    $analyzed=0;$prepared=0;$ready=0;$deferred=0;$failed=0;
    foreach($rows as $row){
        $leadId=(int)($row['lead_id']??0);
        if($leadId<=0) continue;

        try{
            $intel=function_exists('adm_prospector_intelligence_for_lead')
                ?adm_prospector_intelligence_for_lead($leadId)
                :[];
            $analysis=is_array($intel['analysis']??null)?$intel['analysis']:[];

            if(!$analysis){
                adm_prospector_refresh_intelligence($leadId);
                $analyzed++;
                $intel=adm_prospector_intelligence_for_lead($leadId);
                $analysis=is_array($intel['analysis']??null)?$intel['analysis']:[];
            }

            if(!$analysis){
                throw new RuntimeException('Análise comercial não ficou disponível para preparar a oportunidade.');
            }

            $siteIntelligence=is_array($intel['site_intelligence']??null)?$intel['site_intelligence']:[];
            $scanStatus=(string)($siteIntelligence['scan_status']??'');
            if(in_array($scanStatus,['queued','dispatching','remote_queued','running'],true)){
                $deferred++;
                continue;
            }

            $outreach=is_array($analysis['outreach']??null)?$analysis['outreach']:[];
            $technical=is_array($intel['technical_overlay']??null)?$intel['technical_overlay']:[];
            $template=(string)($outreach['template']??'');
            $currentTechnicalScan=(int)($technical['scan_id']??0);
            $outreachTechnicalScan=(int)($outreach['technical_scan_id']??0);
            $needsPrepare=!$outreach
                || $template!=='professional_opportunity_v2'
                || ($currentTechnicalScan>0 && $outreachTechnicalScan!==$currentTechnicalScan);

            if($needsPrepare){
                $result=adm_prospector_opportunity_agent_prepare($leadId);
                $prepared++;
                $outreach=is_array($result['outreach']??null)?$result['outreach']:[];
            }

            if((string)($outreach['template']??'')!=='professional_opportunity_v2'){
                throw new RuntimeException('Agente Oportunidade não concluiu o Template Profissional V2.');
            }

            $subject=trim((string)($outreach['email_subject']??''));
            if($subject!==''){
                adm_db()->prepare("UPDATE prospector_outreach_queue
                    SET subject=?,updated_at=NOW()
                    WHERE id=? AND status='pending'")
                    ->execute([mb_substr($subject,0,255),(int)$row['queue_id']]);
            }
            $ready++;
        }catch(Throwable $e){
            $failed++;
            adm_log('PROSPECTOR_AUTOPILOT_OPPORTUNITY_ERROR',[
                'lead_id'=>$leadId,
                'queue_id'=>(int)($row['queue_id']??0),
                'error'=>mb_substr($e->getMessage(),0,1200),
            ]);
        }
    }

    return [
        'ran'=>true,
        'considered'=>count($rows),
        'analyzed'=>$analyzed,
        'prepared'=>$prepared,
        'ready'=>$ready,
        'deferred'=>$deferred,
        'failed'=>$failed,
        'per_sender_limit'=>adm_prospector_email_daily_limit(),
        'active_senders'=>(int)($capacity['active_senders']??0),
        'capacity_total'=>(int)($capacity['capacity_total']??0),
        'sent_current_windows'=>(int)($capacity['sent_current_windows']??0),
        'remaining_total'=>$remaining,
    ];
}

function adm_prospector_autopilot_cycle(): array
{
    if(!(bool)adm_setting('prospector_autopilot_enabled',true)){
        // Local risk screening is independent of outbound Autopilot.
        // Administrators can process the queue without enabling SMTP dispatch.
        return ['enabled'=>false,'mail_intelligence'=>['processed'=>0,'reason'=>'handled_by_worker_central']];
    }
    $responses=function_exists('adm_prospector_responses_cycle')?adm_prospector_responses_cycle(25):['ran'=>false,'reason'=>'unavailable'];
    // Screen historical Hunter captures in small batches even when delivery is suspended.
    $hygiene=function_exists('adm_prospector_email_backfill')?adm_prospector_email_backfill(40):['processed'=>0];
    // Prioritized offline intelligence uses only bounded local DNS checks.
    // It never confirms mailbox existence, sends email or spends API credits.
    // Mail Intelligence now executes independently at the central Worker entry,
    // including fast lane wakes. Do not duplicate its batch inside Autopilot.
    $mailIntel=['processed'=>0,'reason'=>'handled_by_worker_central'];
    // External checks only occur after an administrator explicitly enables the provider.
    $verifier=adm_prospector_verifalia_config()['enabled']
        ?['processed'=>0,'reason'=>'verifalia_via_guardian_stages']
        :(function_exists('adm_prospector_email_verifier_cycle')
            ?adm_prospector_email_verifier_cycle(1):['processed'=>0]);
    $cancelled=adm_prospector_autopilot_cancel_ineligible_followups();
    $remote=adm_prospector_autopilot_reconcile_remote(2);
    $search=adm_prospector_autopilot_search_cycle();
    // Separate job runner: never creates SMTP jobs or sends email.
    $screening=adm_prospector_screening_cycle(12);
    $approvedQueue=adm_prospector_approved_outreach_cycle(6);
    $opportunity=adm_prospector_autopilot_prepare_pending_opportunities(6);
    $email=adm_prospector_autopilot_dispatch_emails(6);
    adm_set_setting('prospector_autopilot_last_cycle_at',adm_now());
    $result=[
        'enabled'=>true,
        'responses'=>$responses,'email_hygiene'=>$hygiene,'mail_intelligence'=>$mailIntel,
        'professional_verifier'=>$verifier,
        'cancelled_followups'=>$cancelled,
        'remote'=>$remote,
        'search'=>$search,'screening'=>$screening,
        'opportunity'=>$opportunity,
        'approved_queue'=>$approvedQueue,
        'email'=>$email
    ];
    adm_log('PROSPECTOR_AUTOPILOT_CYCLE',$result);
    return $result;
}
