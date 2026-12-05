<?php

declare(strict_types=1);

require_once __DIR__.'/../prospector_recipient_policy.php';

/**
 * The vNext pipeline prepares V2 proposals independently of SMTP.
 * Only explicitly released, verified and still eligible internal drafts
 * may enter the NEW active campaign queue. Historic jobs are never revived.
 */
function adm_prospector_approved_outreach_payload(array $job, array $lead, array $analysis, ?string &$failureReason=null): ?array
{
    $failureReason='unknown';
    $company=json_decode((string)($job['company_json']??''),true);
    $diagnosis=json_decode((string)($job['diagnosis_result_json']??''),true);
    $draft=json_decode((string)($job['draft_json']??''),true);
    $mail=json_decode((string)($job['mail_result']??''),true);
    if(!is_array($company)||!is_array($diagnosis)||!is_array($draft)||!is_array($mail)){
        $failureReason='saved_evidence_missing';
        return null;
    }
    // Niche evidence is an intake / pre-credit decision (Peneira + Priority).
    // Previously completed, already-verified premium drafts are not forced to
    // requalify or use a second paid API credit at dispatch time. Preserve all
    // sender, mailbox, opt-out, identity, deduplication and quota checks.

    $leadId=(int)($lead['id']??0);
    $email=adm_prospector_email_normalize((string)($lead['email']??''));
    if($leadId<=0||!filter_var($email,FILTER_VALIDATE_EMAIL)){
        $failureReason='lead_or_email_invalid';return null;
    }
    if(adm_prospector_recipient_domain_excluded($email)){
        $failureReason='recipient_domain_excluded';return null;
    }
    if(!in_array((string)($lead['status']??''),['new','analyzing','qualified'],true)){
        $failureReason='lead_contacted_or_closed';return null;
    }
    if($email!==adm_prospector_email_normalize((string)($company['email']??''))){
        $failureReason='recipient_address_changed';return null;
    }
    if((string)($lead['source']??'')!==(string)($company['source']??'osm')
       || (string)($lead['source_type']??'')!==(string)($company['source_type']??'')
       || (string)($lead['source_id']??'')!==(string)($company['source_id']??'')){
        $failureReason='company_identity_changed';return null;
    }
    if($leadId!==(int)($diagnosis['lead_id']??0)
       || $leadId!==(int)($draft['lead_id']??0)
       || ($draft['status']??'')!=='done'
       || ($draft['reason']??'')!=='internal_draft'){
        $failureReason='saved_approval_changed';return null;
    }

    $key=adm_prospector_email_key($email);
    if($key===''||$key!==(string)($job['approach_recipient_key']??'')
       || $key!==(string)($draft['recipient_key']??'')
       || $key!==(string)($mail['recipient_key']??'')
       || !is_array($mail['risk']??null)){
        $failureReason='verification_evidence_changed';return null;
    }

    // The persisted diagnosis+approach are the immutable approved commercial
    // snapshot. The live intelligence may have been refreshed after approval;
    // its new outreach copy must never invalidate or silently replace the
    // original draft at SMTP time.
    $proposal=$diagnosis['proposal']??null;
    if(!is_array($proposal)
       || ($proposal['template']??'')!=='professional_opportunity_v2'){
        $failureReason='v2_proposal_missing';return null;
    }

    $subject=trim((string)($draft['subject']??''));
    $body=trim((string)($draft['body']??''));
    if($subject===''||$body===''
       || $subject!==trim((string)($proposal['email_subject']??''))
       || $body!==trim((string)($proposal['email_body']??''))){
        $failureReason='saved_draft_copy_changed';return null;
    }
    $failureReason=null;

    return [
        'lead_id'=>$leadId,'email'=>$email,'recipient_key'=>$key,
        'subject'=>$subject,'body'=>$body,'risk'=>$mail['risk'],
        'outreach'=>$proposal,
        'analysis'=>is_array($diagnosis['analysis']??null)?$diagnosis['analysis']:[],
        'search_run_id'=>(int)($job['search_run_id']??0),
    ];
}

/**
 * Shared, read-only V3 queue gate. Both the dispatcher and the dashboard
 * must consult the same saved APPROVED diagnosis + internal draft, rather
 * than the mutable prospector_intelligence.ai_analysis_json copy.
 * This SQL only filters candidates; last-moment preflight still verifies
 * address, identity, authorization, risk, suppression and final message.
 */
function adm_prospector_saved_v2_draft_exists_sql(string $queueAlias='q'): string
{
    if(!preg_match('/^[a-z][a-z0-9_]*$/iD',$queueAlias)){
        throw new InvalidArgumentException('Invalid outbound queue SQL alias');
    }
    return "EXISTS (
        SELECT 1 FROM prospector_stage_jobs a
        JOIN prospector_screening_jobs s ON s.id=a.screening_id AND s.status='approved'
        JOIN prospector_stage_jobs d ON d.screening_id=a.screening_id
            AND d.stage='diagnosis' AND d.status='done'
        JOIN prospector_stage_jobs g ON g.screening_id=a.screening_id
            AND g.stage='guardian' AND g.status='done'
        JOIN prospector_stage_jobs m ON m.screening_id=a.screening_id
            AND m.stage='mail_intelligence' AND m.status='done'
        WHERE a.stage='approach' AND a.status='done'
          AND a.approach_recipient_key=".$queueAlias.".recipient_key
          AND CAST(JSON_UNQUOTE(JSON_EXTRACT(d.diagnosis_result_json,'$.lead_id')) AS UNSIGNED)=".$queueAlias.".lead_id
          AND JSON_UNQUOTE(JSON_EXTRACT(d.diagnosis_result_json,'$.proposal.template'))='professional_opportunity_v2'
          AND JSON_UNQUOTE(JSON_EXTRACT(a.stage_result_json,'$.reason'))='internal_draft'
          AND JSON_UNQUOTE(JSON_EXTRACT(a.stage_result_json,'$.recipient_key'))=".$queueAlias.".recipient_key
    )";
}

function adm_prospector_approved_outreach_cycle(int $maxPerCycle=6, ?int $onlyApproachJobId=null): array
{
    if(!(bool)adm_setting('prospector_autopilot_enabled',true)
       || !(bool)adm_setting('prospector_pipeline_outreach_enabled',false)) {
        return ['ran'=>false,'reason'=>'outreach_not_released'];
    }
    // Only the new campaign is allowed to consume approved vNext drafts.
    if(adm_prospector_active_campaign()!=='professional_opportunity_v3_202612') {
        return ['ran'=>false,'reason'=>'campaign_not_rotated'];
    }
    $gate=adm_prospector_guardian_delivery_gate();
    if(empty($gate['allowed']))return ['ran'=>false,'reason'=>'guardian_paused'];
    foreach(['prospector_screening_jobs','prospector_stage_jobs','prospector_leads',
             'prospector_outreach_queue'] as $table){
        if(!adm_table_exists($table))return ['ran'=>false,'reason'=>'schema_missing'];
    }

    $db=adm_db();
    $limit=max(1,min(12,$maxPerCycle));
    $singleDraft=($onlyApproachJobId!==null && $onlyApproachJobId>0)
        ?' AND a.id='.(int)$onlyApproachJobId : '';
    // Explicit admin-selected drafts can be released before a previous
    // non-safety 60-minute UI cooldown expires; SMTP still checks everything.
    $scheduleGate=$singleDraft!=='' ? '' : ' AND (a.next_at IS NULL OR a.next_at<=NOW())';
    // Exclude any older campaign or cancelled/sent queue for the same mailbox.
    $rows=$db->prepare("SELECT a.id AS approach_job_id,a.approach_recipient_key,
            a.stage_result_json AS draft_json,d.diagnosis_result_json,
            m.stage_result_json AS mail_result,s.company_json,s.segment,s.search_run_id
        FROM prospector_stage_jobs a
        JOIN prospector_screening_jobs s ON s.id=a.screening_id AND s.status='approved'
        JOIN prospector_stage_jobs d ON d.screening_id=a.screening_id
            AND d.stage='diagnosis' AND d.status='done'
        JOIN prospector_stage_jobs g ON g.screening_id=a.screening_id
            AND g.stage='guardian' AND g.status='done'
        JOIN prospector_stage_jobs m ON m.screening_id=a.screening_id
            AND m.stage='mail_intelligence' AND m.status='done'
        LEFT JOIN prospector_outreach_queue old_q ON old_q.channel='email'
            AND old_q.recipient_key=a.approach_recipient_key
        WHERE a.stage='approach' AND a.status='done'
          AND a.approach_recipient_key IS NOT NULL
          AND old_q.id IS NULL
          ".$scheduleGate."
          ".$singleDraft."
        ORDER BY a.updated_at,a.id LIMIT ?");
    $rows->bindValue(1,max(24,$limit*6),PDO::PARAM_INT);
    $rows->execute();
    $leadStmt=$db->prepare('SELECT id,email,source,source_type,source_id,status FROM prospector_leads WHERE id=? LIMIT 1');
    $enqueue=$db->prepare("INSERT IGNORE INTO prospector_outreach_queue
        (lead_id,search_run_id,channel,recipient,recipient_key,campaign_key,
         subject,status,attempts,scheduled_at,created_at,updated_at)
        VALUES (?,?,'email',?,?,'professional_opportunity_v3_202612',
                ?,'pending',0,NOW(),NOW(),NOW())");
    $defer=$db->prepare("UPDATE prospector_stage_jobs
        SET next_at=DATE_ADD(NOW(),INTERVAL 60 MINUTE),updated_at=NOW()
        WHERE id=? AND stage='approach' AND status='done'");

    $stats=['ran'=>true,'considered'=>0,'queued'=>0,'held'=>0,'failed'=>0];
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $job){
        if($stats['queued'] >= $limit)break;
        $stats['considered']++;
        try{
            $diagnosis=json_decode((string)$job['diagnosis_result_json'],true);
            $leadId=(int)($diagnosis['lead_id']??0);
            if($leadId<=0){$stats['held']++;$defer->execute([(int)$job['approach_job_id']]);continue;}
            $leadStmt->execute([$leadId]);
            $lead=$leadStmt->fetch(PDO::FETCH_ASSOC);
            // The AI record can be refreshed, removed or temporarily missing
            // after a premium draft is approved. It is not an authorization
            // source, and it must not force another AI run or hide this draft.
            $candidate=is_array($lead)
                ?adm_prospector_approved_outreach_payload($job,$lead,[]):null;
            if($candidate===null){
                $stats['held']++;
                $defer->execute([(int)$job['approach_job_id']]);
                continue;
            }
            // Recheck after draft creation: opt-out, prior contact, risk and
            // verified mailbox may have changed. Never infer from a score.
            $decision=adm_prospector_guardian_review_candidate(
                $candidate['email'],$candidate['lead_id'],$candidate['risk']
            );
            if(($decision['status']??'')!=='done'){
                $stats['held']++;
                $defer->execute([(int)$job['approach_job_id']]);
                continue;
            }
            adm_prospector_email_assert_sendable($candidate['email']);
            // Fail closed if a separate admin pauses delivery mid-cycle.
            if(!(bool)adm_setting('prospector_pipeline_outreach_enabled',false)
                || empty(adm_prospector_guardian_delivery_gate()['allowed']))break;
            $enqueue->execute([
                $candidate['lead_id'],$candidate['search_run_id']?:null,
                $candidate['email'],$candidate['recipient_key'],
                mb_substr($candidate['subject'],0,255)
            ]);
            if($enqueue->rowCount()===1){
                $stats['queued']++;
                adm_prospector_contact_event($candidate['lead_id'],'email','queued',
                    $candidate['email'],$candidate['subject'],[
                        'source'=>'approved_pipeline','campaign'=>'professional_opportunity_v3_202612',
                        'approach_job_id'=>(int)$job['approach_job_id'],
                        'template'=>'professional_opportunity_v2'
                    ]);
            }else{$stats['held']++;}
        }catch(Throwable $e){
            $stats['failed']++;
            $defer->execute([(int)$job['approach_job_id']]);
            adm_log('PROSPECTOR_APPROVED_QUEUE_ERROR',[
                'approach_job_id'=>(int)$job['approach_job_id'],
                'error'=>mb_substr($e->getMessage(),0,350)
            ]);
        }
    }
    return $stats;
}


/**
 * Last-moment vNext preflight after the dispatcher claims the queue row.
 * A previously confirmed mailbox or draft may have changed since enqueue.
 * This recheck does not consult the queue-wide prior-contact blocker, because
 * the ONE claimed queue row is expected to exist at this point.
 */
function adm_prospector_approved_outreach_preflight(int $leadId, string $recipient, string $recipientKey): array
{
    $email=adm_prospector_email_normalize($recipient);
    if($leadId<=0 || !filter_var($email,FILTER_VALIDATE_EMAIL)
        || $recipientKey!==adm_prospector_email_key($email)
        || !(bool)adm_setting('prospector_pipeline_outreach_enabled',false)
        || adm_prospector_active_campaign()!=='professional_opportunity_v3_202612'
        || empty(adm_prospector_guardian_delivery_gate()['allowed'])){
        throw new RuntimeException('Proposta automática não autorizada no preflight.');
    }

    $db=adm_db();
    $q=$db->prepare('SELECT id,email,source,source_type,source_id,status FROM prospector_leads WHERE id=? LIMIT 1');
    $q->execute([$leadId]);
    $lead=$q->fetch(PDO::FETCH_ASSOC);
    if(!$lead || adm_prospector_email_normalize((string)$lead['email'])!==$email
        || !in_array((string)$lead['status'],['new','analyzing','qualified'],true)){
        throw new RuntimeException('Cadastro ou e-mail alterado após a aprovação.');
    }

    $draft=$db->prepare("SELECT a.approach_recipient_key,a.stage_result_json AS draft_json,
            d.diagnosis_result_json,m.stage_result_json AS mail_result,
            s.company_json,s.segment,s.search_run_id
        FROM prospector_stage_jobs a
        JOIN prospector_screening_jobs s ON s.id=a.screening_id AND s.status='approved'
        JOIN prospector_stage_jobs d ON d.screening_id=a.screening_id
            AND d.stage='diagnosis' AND d.status='done'
        JOIN prospector_stage_jobs g ON g.screening_id=a.screening_id
            AND g.stage='guardian' AND g.status='done'
        JOIN prospector_stage_jobs m ON m.screening_id=a.screening_id
            AND m.stage='mail_intelligence' AND m.status='done'
        WHERE a.stage='approach' AND a.status='done'
          AND a.approach_recipient_key=?
          AND CAST(JSON_UNQUOTE(JSON_EXTRACT(d.diagnosis_result_json,'$.lead_id')) AS UNSIGNED)=?
        ORDER BY a.id DESC LIMIT 1");
    $draft->execute([$recipientKey,$leadId]);
    $job=$draft->fetch(PDO::FETCH_ASSOC);
    // Compare the already-vetted immutable diagnosis to the saved internal
    // draft. Current AI intelligence is not a safe source of replacement copy.
    $failureReason=$job?'unknown':'matching_approved_draft_not_found';
    $candidate=$job
        ?adm_prospector_approved_outreach_payload($job,$lead,[],$failureReason):null;
    if(!$candidate || $candidate['lead_id']!==$leadId
        || $candidate['email']!==$email || $candidate['recipient_key']!==$recipientKey){
        adm_log('PROSPECTOR_APPROVED_DRAFT_PREFLIGHT_HOLD',[
            'lead_id'=>$leadId,
            'reason'=>$failureReason?:'lead_identity_mismatch',
            'automatic_mail_sent'=>false
        ]);
        throw new RuntimeException('Rascunho V2 retido ('
            .($failureReason?:'lead_identity_mismatch').'). Confira o cadastro e o histórico da fila.');
    }

    $risk=$db->prepare("SELECT 1 FROM prospector_mail_intelligence
        WHERE email_key=? AND (status='blocked' OR risk_score>=75) LIMIT 1");
    $risk->execute([$recipientKey]);
    if($risk->fetchColumn())throw new RuntimeException('Risco elevado identificado antes do SMTP.');
    $history=$db->prepare("SELECT 1 FROM prospector_contact_events
        WHERE event_type IN ('sent','sent_confirmed','reply','optout','not_interested','bounce')
          AND (lead_id=? OR LOWER(TRIM(recipient))=?) LIMIT 1");
    $history->execute([$leadId,$email]);
    if($history->fetchColumn())throw new RuntimeException('Contato anterior ou resposta detectada antes do SMTP.');

    adm_prospector_email_assert_sendable($email);
    return $candidate;
}
