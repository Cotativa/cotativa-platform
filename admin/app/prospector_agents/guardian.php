<?php

declare(strict_types=1);

function adm_prospector_suppression_key(string $email): string
{
    return hash('sha256',strtolower(trim($email)));
}

function adm_prospector_suppression_is_active(string $email): bool
{
    $email=strtolower(trim($email));
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)||!adm_table_exists('prospector_suppressions')) return false;
    try{
        $st=adm_db()->prepare("SELECT 1 FROM prospector_suppressions WHERE email_key=? AND active=1 LIMIT 1");
        $st->execute([adm_prospector_suppression_key($email)]);
        return (bool)$st->fetchColumn();
    }catch(Throwable){return false;}
}

function adm_prospector_suppress_email(
    string $email,string $reason,string $source='system',int $leadId=0,array $meta=[]
): bool {
    $email=strtolower(trim($email));
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)||!adm_table_exists('prospector_suppressions')) return false;
    $key=adm_prospector_suppression_key($email);
    try{
        adm_db()->prepare("INSERT INTO prospector_suppressions
            (lead_id,email,email_key,reason,source,active,meta_json,created_at,updated_at)
            VALUES(?,?,?,?,?,1,?,NOW(),NOW())
            ON DUPLICATE KEY UPDATE lead_id=VALUES(lead_id),reason=VALUES(reason),source=VALUES(source),active=1,meta_json=VALUES(meta_json),updated_at=NOW()")
            ->execute([
                $leadId>0?$leadId:null,$email,$key,mb_substr($reason,0,50),mb_substr($source,0,50),
                json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}'
            ]);
        if(adm_table_exists('prospector_outreach_queue')){
            adm_db()->prepare("UPDATE prospector_outreach_queue
                SET status='cancelled',last_error='Contato suprimido pelo Guardião.',updated_at=NOW()
                WHERE LOWER(recipient)=LOWER(?) AND status='pending'")->execute([$email]);
        }
        if($leadId>0 && function_exists('adm_prospector_contact_event')){
            adm_prospector_contact_event($leadId,'guardian','suppressed',$email,'',[
                'reason'=>$reason,'source'=>$source
            ]);
        }
        adm_log('PROSPECTOR_GUARDIAN_SUPPRESSED',['lead_id'=>$leadId,'email'=>$email,'reason'=>$reason,'source'=>$source]);
        return true;
    }catch(Throwable $e){
        adm_log('PROSPECTOR_GUARDIAN_SUPPRESSION_ERROR',['email'=>$email,'error'=>$e->getMessage()]);
        return false;
    }
}

function adm_prospector_unsubscribe_token(int $leadId,string $email): string
{
    return hash_hmac('sha256',$leadId.'|'.strtolower(trim($email)),adm_secret_key());
}

function adm_prospector_unsubscribe_url(array $lead): string
{
    if(!(bool)adm_setting('prospector_unsubscribe_enabled',true)) return '';
    $leadId=(int)($lead['id']??0);
    $email=strtolower(trim((string)($lead['email']??'')));
    if($leadId<=0||!filter_var($email,FILTER_VALIDATE_EMAIL)||adm_secret_key()==='') return '';
    $base=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/');
    $token=adm_prospector_unsubscribe_token($leadId,$email);
    return $base.'/admin/prospector-unsubscribe.php?id='.$leadId.'&token='.rawurlencode($token);
}

function adm_prospector_guardian_summary(): array
{
    $out=['suppressed'=>0,'bounce_hard'=>0,'bounce_soft_repeat'=>0,'optout'=>0,'not_interested'=>0,'failed_queue'=>0];
    if(adm_table_exists('prospector_suppressions')){
        try{
            $row=adm_db()->query("SELECT
                SUM(active=1) suppressed,
                SUM(active=1 AND reason='bounce_hard') bounce_hard,
                SUM(active=1 AND reason='bounce_soft_repeat') bounce_soft_repeat,
                SUM(active=1 AND reason='optout') optout,
                SUM(active=1 AND reason='not_interested') not_interested
              FROM prospector_suppressions")->fetch()?:[];
            foreach(['suppressed','bounce_hard','bounce_soft_repeat','optout','not_interested'] as $k) $out[$k]=(int)($row[$k]??0);
        }catch(Throwable){}
    }
    if(adm_table_exists('prospector_outreach_queue')){
        try{$out['failed_queue']=(int)(adm_db()->query("SELECT COUNT(*) FROM prospector_outreach_queue WHERE status='failed'")->fetchColumn()?:0);}catch(Throwable){}
    }
    return $out;
}

/**
 * Read the current blocks directly so a failed database query cannot be
 * interpreted as a clean history.
 */
function adm_prospector_guardian_contact_block(string $email, int $leadId = 0): string
{
    $key = adm_prospector_email_key($email);
    $check = adm_db()->prepare("SELECT CASE
        WHEN EXISTS (SELECT 1 FROM prospector_suppressions WHERE email_key=? AND active=1)
          THEN 'suppressed'
        WHEN EXISTS (SELECT 1 FROM cotativa_titan_bounce_blocks WHERE email_key=? AND active=1)
          THEN 'titan_bounce'
        WHEN EXISTS (SELECT 1 FROM prospector_outreach_queue WHERE recipient_key=? OR lead_id=?)
          OR EXISTS (SELECT 1 FROM prospector_leads WHERE LOWER(TRIM(email))=?
            AND status IN ('prospected','contacted','replied','meeting','proposal','won','lost','discarded'))
          OR EXISTS (SELECT 1 FROM prospector_contact_events
            WHERE event_type IN ('sent','sent_confirmed','reply','optout','not_interested','bounce')
              AND (lead_id=? OR LOWER(TRIM(recipient))=?))
          THEN 'prior_contact'
        ELSE '' END");
    $check->execute([$key, $key, $key, $leadId ?: null, $email, $leadId ?: null, $email]);
    return (string)$check->fetchColumn();
}

/** Recipient checks for an internal draft. Delivery authorization is separate. */
function adm_prospector_guardian_review_candidate(string $email, int $leadId, array $risk): array
{
    $block = adm_prospector_guardian_contact_block($email, $leadId);
    if ($block !== '') {
        return ['status' => 'blocked', 'reason' => $block];
    }

    $latest = adm_db()->prepare("SELECT 1 FROM prospector_mail_intelligence
        WHERE email_key=? AND (status='blocked' OR risk_score>=75)");
    $latest->execute([adm_prospector_email_key($email)]);
    if ($latest->fetchColumn() || (int)($risk['risk'] ?? 100) >= 75
        || !in_array($risk['status'] ?? '', ['screened', 'review'], true)) {
        return ['status' => 'blocked', 'reason' => 'mail_risk'];
    }

    $verification = adm_prospector_email_verification_row($email);
    if ($verification === null) {
        adm_prospector_email_request_review($email, $leadId);
    }
    if (in_array($verification['status'] ?? '', ['invalid', 'blocked'], true)) {
        return ['status' => 'blocked', 'reason' => 'mailbox_blocked'];
    }
    if (($verification['status'] ?? '') !== 'confirmed') {
        return ['status' => 'waiting', 'reason' => 'mailbox_confirmation_required'];
    }
    if (!adm_prospector_email_confirmation_is_fresh($verification)) {
        return ['status' => 'waiting', 'reason' => 'mailbox_confirmation_expired'];
    }

    return ['status' => 'done', 'reason' => 'recipient_checked'];
}

function adm_prospector_guardian_delivery_gate(): array
{
    $hourLimit=max(1,min(20,(int)adm_setting('prospector_guardian_bounce_hour_limit',4)));
    $dayLimit=max($hourLimit,min(50,(int)adm_setting('prospector_guardian_bounce_day_limit',8)));
    $hour=0;$day=0;
    if(adm_table_exists('prospector_inbound_messages')){
        try{
            $row=adm_db()->query("SELECT
                SUM(classification LIKE 'bounce_%' AND processed_at>=DATE_SUB(NOW(),INTERVAL 1 HOUR)) bounce_hour,
                SUM(classification LIKE 'bounce_%' AND processed_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)) bounce_day
              FROM prospector_inbound_messages")->fetch()?:[];
            $hour=(int)($row['bounce_hour']??0);
            $day=(int)($row['bounce_day']??0);
        }catch(Throwable){}
    }
    $circuitAllowed=$hour<$hourLimit && $day<$dayLimit;
    $reason='';
    if($day>=$dayLimit) $reason='bounce_day_limit';
    elseif($hour>=$hourLimit) $reason='bounce_hour_limit';

    $forceUntil=trim((string)adm_setting('prospector_guardian_force_release_until',''));
    $forceTs=$forceUntil!==''?(strtotime($forceUntil)?:0):0;
    $forced=$forceTs>time();
    $safetyPaused=(bool)adm_setting('prospector_email_safety_paused',true);
    $allowed=(!$safetyPaused)&&($circuitAllowed || $forced);
    if($safetyPaused)$reason='provider_safety_pause';
    elseif($forced) $reason='manual_override';

    return [
        'allowed'=>$allowed,'reason'=>$reason,'safety_paused'=>$safetyPaused,
        'circuit_allowed'=>$circuitAllowed,
        'forced'=>$forced,'force_until'=>$forced?$forceUntil:'',
        'bounce_hour'=>$hour,'bounce_day'=>$day,
        'hour_limit'=>$hourLimit,'day_limit'=>$dayLimit
    ];
}

function adm_prospector_autopilot_summary(): array
{
    $out=[
        'enabled'=>(bool)adm_setting('prospector_autopilot_enabled',true),
        'daily_limit'=>adm_prospector_email_daily_limit(),
        'per_sender_limit'=>adm_prospector_email_daily_limit(),
        'active_senders'=>0,'available_senders'=>0,'capacity_total'=>0,'remaining_total'=>0,'sent_current_windows'=>0,
        'min_score'=>max(0,min(100,(int)adm_setting('prospector_autopilot_min_score',60))),
        'search_interval_minutes'=>max(15,min(1440,(int)adm_setting('prospector_autopilot_search_interval_minutes',45))),
        'queued'=>0,'sent_today'=>0,'failed'=>0,
        'last_search_at'=>(string)adm_setting('prospector_autopilot_last_search_at',''),
        'last_email_at'=>(string)adm_setting('prospector_autopilot_last_email_at',''),
        'last_cycle_at'=>(string)adm_setting('prospector_autopilot_last_cycle_at',''),
    ];
    if(adm_table_exists('prospector_outreach_queue')){
        try{
            $row=adm_db()->query("SELECT
                SUM(status='pending') queued,
                SUM(status='failed') failed,
                SUM(status='sent' AND DATE(sent_at)=CURDATE()) sent_today
                FROM prospector_outreach_queue")->fetch()?:[];
            $out['queued']=(int)($row['queued']??0);
            $out['failed']=(int)($row['failed']??0);
            $out['sent_today']=(int)($row['sent_today']??0);
        }catch(Throwable){}
    }
    if(function_exists('adm_prospector_email_sender_capacity')){
        $capacity=adm_prospector_email_sender_capacity();
        foreach(['active_senders','available_senders','capacity_total','remaining_total','sent_current_windows'] as $key){
            $out[$key]=(int)($capacity[$key]??0);
        }
    }
    return $out;
}

function adm_prospector_autopilot_business_window(): bool
{
    if(!(bool)adm_setting('prospector_autopilot_business_hours_only',true)) return true;
    $weekday=(int)date('N');
    $hour=(int)date('G');
    return $weekday>=1 && $weekday<=5 && $hour>=9 && $hour<18;
}

function adm_prospector_email_is_gmail(string $email): bool
{
    $email=strtolower(trim($email));
    return str_ends_with($email,'@gmail.com') || str_ends_with($email,'@googlemail.com');
}

function adm_prospector_autopilot_cancel_ineligible_followups(): int
{
    if(!adm_table_exists('prospector_outreach_queue')||!adm_table_exists('prospector_leads')) return 0;
    try{
        $st=adm_db()->prepare("UPDATE prospector_outreach_queue q
            JOIN prospector_leads l ON l.id=q.lead_id
            SET q.status='cancelled',q.last_error='Follow-up cancelado: oportunidade avançou de estágio.',q.updated_at=NOW()
            WHERE q.status='pending'
              AND q.campaign_key LIKE 'professional_opportunity_followup_%'
              AND l.status IN ('replied','meeting','proposal','won','lost','discarded')");
        $st->execute();
        return $st->rowCount();
    }catch(Throwable $e){
        adm_log('PROSPECTOR_FOLLOWUP_CANCEL_ERROR',['error'=>$e->getMessage()]);
        return 0;
    }
}


function adm_prospector_suppression_list(int $limit=120): array
{
    if(!adm_table_exists('prospector_suppressions')) return [];
    $limit=max(1,min(300,$limit));
    try{
        return adm_db()->query("SELECT s.*,l.name lead_name
            FROM prospector_suppressions s
            LEFT JOIN prospector_leads l ON l.id=s.lead_id
            WHERE s.active=1
            ORDER BY s.updated_at DESC,s.id DESC LIMIT ".$limit)->fetchAll()?:[];
    }catch(Throwable $e){
        adm_log('PROSPECTOR_SUPPRESSION_LIST_ERROR',['error'=>$e->getMessage()]);
        return [];
    }
}
