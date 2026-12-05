<?php

declare(strict_types=1);

require_once __DIR__.'/../prospector_recipient_policy.php';

function adm_prospector_autopilot_schedule_followups(int $leadId,string $email): void
{
    if($leadId<=0||!filter_var($email,FILTER_VALIDATE_EMAIL)||!adm_table_exists('prospector_outreach_queue')
       ||adm_prospector_recipient_domain_excluded($email)) return;
    if(!(bool)adm_setting('prospector_followup_enabled',true)) return;

    $recipient=strtolower(trim($email));
    $recipientKey=hash('sha256',$recipient);
    $steps=[
        ['days'=>max(1,min(30,(int)adm_setting('prospector_followup_d3_days',3))),'campaign'=>'professional_opportunity_followup_d3_v1'],
        ['days'=>max(2,min(45,(int)adm_setting('prospector_followup_d7_days',7))),'campaign'=>'professional_opportunity_followup_d7_v1'],
    ];
    foreach($steps as $step){
        try{
            $scheduled=(new DateTimeImmutable('now',new DateTimeZone('America/Sao_Paulo')))
                ->modify('+'.(int)$step['days'].' days')->format('Y-m-d H:i:s');
            $st=adm_db()->prepare("INSERT IGNORE INTO prospector_outreach_queue
                (lead_id,search_run_id,channel,recipient,recipient_key,campaign_key,subject,status,attempts,scheduled_at,created_at,updated_at)
                VALUES(?,NULL,'email',?,?,?,'','pending',0,?,NOW(),NOW())");
            $st->execute([$leadId,$recipient,$recipientKey,$step['campaign'],$scheduled]);
            if($st->rowCount()>0){
                adm_prospector_contact_event($leadId,'email','followup_scheduled',$recipient,'',[
                    'campaign'=>$step['campaign'],'days'=>$step['days']
                ]);
            }
        }catch(Throwable $e){
            adm_log('PROSPECTOR_FOLLOWUP_SCHEDULE_ERROR',['lead_id'=>$leadId,'campaign'=>$step['campaign'],'error'=>$e->getMessage()]);
        }
    }
}
