<?php

declare(strict_types=1);

require_once __DIR__.'/prospector_recipient_policy.php';

/**
 * Email hygiene for the Prospector. DNS/MX does NOT prove mailbox existence.
 * Only an independently confirmed mailbox may enter SMTP delivery.
 */
function adm_prospector_email_normalize(string $email): string
{
    return strtolower(trim($email));
}

function adm_prospector_email_key(string $email): string
{
    return hash('sha256',adm_prospector_email_normalize($email));
}

function adm_prospector_email_review(string $email,?callable $mxResolver=null): array
{
    $email=adm_prospector_email_normalize($email);
    if(!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>190){
        return ['email'=>$email,'status'=>'invalid','reason'=>'invalid_format','mx'=>false];
    }
    if(adm_prospector_recipient_domain_excluded($email)){
        return ['email'=>$email,'status'=>'blocked','reason'=>'recipient_domain_excluded','mx'=>false];
    }
    $domain=substr(strrchr($email,'@'),1);
    if(in_array($domain,['example.com','example.org','example.net','localhost'],true)
       ||preg_match('/\\.(?:invalid|example|test|localhost)$/i',$domain)){
        return ['email'=>$email,'status'=>'invalid','reason'=>'reserved_domain','mx'=>false];
    }
    if($mxResolver===null){
        $mxResolver=static function(string $host): array {
            if(!function_exists('dns_get_record')) return [];
            $mx=@dns_get_record($host,DNS_MX);
            return is_array($mx)?$mx:[];
        };
    }
    $mx=(array)$mxResolver($domain);
    foreach($mx as $record){
        if(trim((string)($record['target']??''))==='.') {
            return ['email'=>$email,'status'=>'invalid','reason'=>'null_mx','mx'=>false];
        }
    }
    // MX proves domain routing only. No MX does not justify deletion:
    // legacy A/AAAA fallback and temporary DNS errors are possible.
    return [
        'email'=>$email,'status'=>'review',
        'reason'=>count($mx)>0?'mx_domain_only':'mx_unavailable_or_absent',
        'mx'=>count($mx)>0,
    ];
}

function adm_prospector_email_verification_row(string $email): ?array
{
    if(!adm_table_exists('prospector_email_verifications')) return null;
    $q=adm_db()->prepare('SELECT * FROM prospector_email_verifications WHERE email_key=? LIMIT 1');
    $q->execute([adm_prospector_email_key($email)]);
    return $q->fetch()?:null;
}

function adm_prospector_email_store(string $email,string $status,string $reason,string $source='screen',int $leadId=0,string $evidence=''): array
{
    $email=adm_prospector_email_normalize($email);
    if($email===''||strlen($email)>190) return ['status'=>'invalid','reason'=>'invalid_format','email'=>$email];
    if(!adm_table_exists('prospector_email_verifications')) throw new RuntimeException('Migração da verificação de e-mails pendente.');
    if(!in_array($status,['invalid','review','confirmed','blocked'],true)) throw new InvalidArgumentException('Status de validação inválido.');
    // Never let a verifier, provider callback or legacy confirmation bypass
    // a user-chosen commercial recipient exclusion.
    if(adm_prospector_recipient_domain_excluded($email)){
        $status='blocked';
        $reason='recipient_domain_excluded';
        $source='domain_policy';
        $evidence='';
    }
    $existing=adm_prospector_email_verification_row($email);
    // A periodic DNS pass must not un-block hard bounces or erase confirmed evidence.
    // An inbound reply or provider result must never clear a prior suppression either.
    if($existing&&in_array((string)$existing['status'],['invalid','blocked'],true)
        &&$status==='confirmed')return $existing;
    if($source==='screen'&&(
        in_array((string)($existing['status']??''),['invalid','blocked','confirmed'],true)
        || (($existing['source']??'')==='verifalia' && ($existing['status']??'')==='review')
    )){
        return $existing;
    }
    $evidence=mb_substr(trim($evidence),0,300);
    adm_db()->prepare("INSERT INTO prospector_email_verifications
      (email_key,email,lead_id,status,reason,source,evidence,checked_at,created_at,updated_at)
      VALUES(?,?,?,?,?,?,?,NOW(),NOW(),NOW())
      ON DUPLICATE KEY UPDATE email=VALUES(email),lead_id=COALESCE(VALUES(lead_id),lead_id),
        status=VALUES(status),reason=VALUES(reason),source=VALUES(source),
        evidence=VALUES(evidence),checked_at=NOW(),updated_at=NOW()")
      ->execute([adm_prospector_email_key($email),$email,$leadId?:null,$status,mb_substr($reason,0,80),mb_substr($source,0,40),$evidence]);
    return ['email'=>$email,'status'=>$status,'reason'=>$reason,'source'=>$source];
}

function adm_prospector_email_screen(string $email,int $leadId=0,?callable $mxResolver=null): array
{
    $email=adm_prospector_email_normalize($email);
    if($email==='') return ['email'=>'','status'=>'invalid','reason'=>'empty'];
    if(adm_prospector_recipient_domain_excluded($email)){
        if(!adm_table_exists('prospector_email_verifications')){
            return ['email'=>$email,'status'=>'blocked','reason'=>'recipient_domain_excluded'];
        }
        // A previous successful verification must not override this business rule.
        return adm_prospector_email_store($email,'blocked',
            'recipient_domain_excluded','domain_policy',$leadId);
    }
    if(!adm_table_exists('prospector_email_verifications')) return ['email'=>$email,'status'=>'review','reason'=>'migration_pending'];
    $old=adm_prospector_email_verification_row($email);
    if($old&&in_array((string)$old['status'],['invalid','blocked','confirmed'],true)) return $old;

    if(filter_var($email,FILTER_VALIDATE_EMAIL)&&function_exists('adm_prospector_suppression_is_active')
       && adm_prospector_suppression_is_active($email)){
        return adm_prospector_email_store($email,'blocked','prior_suppression','screen',$leadId);
    }
    $result=adm_prospector_email_review($email,$mxResolver);
    $saved=adm_prospector_email_store($email,(string)$result['status'],(string)$result['reason'],'screen',$leadId);
    if((string)$saved['status']==='invalid' && filter_var($email,FILTER_VALIDATE_EMAIL)
       &&function_exists('adm_prospector_suppress_email')){
        adm_prospector_suppress_email($email,'email_invalid','email_screen',$leadId,['reason'=>$saved['reason']]);
    }
    return $saved;
}

/** Add a review record without overwriting any independent confirmation or block. */
function adm_prospector_email_request_review(string $email, int $leadId): void
{
    adm_db()->prepare("INSERT INTO prospector_email_verifications
        (email_key,email,lead_id,status,reason,source,evidence,checked_at,created_at,updated_at)
        VALUES(?,?,?,'review','pipeline_mailbox_required','screen','',NOW(),NOW(),NOW())
        ON DUPLICATE KEY UPDATE email_key=prospector_email_verifications.email_key")
        ->execute([adm_prospector_email_key($email), $email, $leadId]);
}

function adm_prospector_email_confirmation_is_fresh(array $verification): bool
{
    $checkedAt = strtotime((string)($verification['checked_at'] ?? '')) ?: 0;
    return $checkedAt > 0 && $checkedAt >= time() - 120 * 86400;
}

/** Fail closed, including manual sends. A syntax/MX success is NOT confirmed. */
function adm_prospector_email_assert_sendable(string $email): void
{
    if((bool)adm_setting('prospector_email_safety_paused',true)){
        throw new RuntimeException('Envios de prospecção pausados até liberação do provedor e revisão da carteira.');
    }
    $email=adm_prospector_email_normalize($email);
    adm_prospector_recipient_domain_assert_allowed($email);
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('E-mail com formato inválido.');
    if(!adm_table_exists('prospector_email_verifications')){
        throw new RuntimeException('Verificação de e-mails ainda não instalada. Envio bloqueado.');
    }
    if(function_exists('adm_prospector_suppression_is_active')&&adm_prospector_suppression_is_active($email)){
        throw new RuntimeException('Contato na lista de supressão. Envio bloqueado.');
    }
    $row=adm_prospector_email_verification_row($email);
    if(!$row || (string)$row['status']!=='confirmed'){
        throw new RuntimeException('E-mail ainda não confirmado. Reavalie no Agente Guardião antes de enviar.');
    }
    // An address that was previously confirmed may become a known high-risk
    // address later. Local risk is an extra veto, never a confirmation shortcut.
    if(adm_table_exists('prospector_mail_intelligence')){
        $risk=adm_db()->prepare('SELECT status,risk_score,reason FROM prospector_mail_intelligence WHERE email_key=? LIMIT 1');
        $risk->execute([adm_prospector_email_key($email)]);
        $intel=$risk->fetch()?:[];
        if((int)($intel['risk_score']??0)>=75){
            throw new RuntimeException('Mail Intelligence: endereço em revisão de risco elevado ('
                .(string)($intel['reason']??'risk_hold').'). Envio bloqueado.');
        }
    }
    // Old confirmations age out; a mailbox can be disabled later.
    if(!adm_prospector_email_confirmation_is_fresh($row)){
        throw new RuntimeException('Confirmação antiga: verifique novamente a caixa antes do envio.');
    }
}

/**
 * Backfill all past saved leads + hunter search snapshots in bounded batches.
 * No destructive deletion. Historical proof never auto-assumes "exists".
 */
function adm_prospector_email_backfill(int $limit=40): array
{
    if(!adm_table_exists('prospector_email_verifications')) return ['processed'=>0,'reason'=>'migration_pending'];
    $limit=max(1,min(60,$limit));
    $db=adm_db();
    $total=0;$invalid=0;$review=0;$blocked=0;$mxCache=[];
    $resolver=static function(string $domain)use(&$mxCache):array {
        if(!array_key_exists($domain,$mxCache)){
            $records=function_exists('dns_get_record')?@dns_get_record($domain,DNS_MX):[];
            $mxCache[$domain]=is_array($records)?$records:[];
        }
        return $mxCache[$domain];
    };
    $q=$db->query("SELECT l.id lead_id,LOWER(TRIM(l.email)) email
      FROM prospector_leads l
      LEFT JOIN prospector_email_verifications v ON v.email_key=SHA2(LOWER(TRIM(l.email)),256)
      WHERE l.email IS NOT NULL AND l.email<>''
        AND (v.email_key IS NULL OR (v.status='review' AND v.checked_at<DATE_SUB(NOW(),INTERVAL 30 DAY)))
      ORDER BY l.id ASC LIMIT ".$limit);
    $leads=$q->fetchAll()?:[];
    foreach($leads as $lead){
        $result=adm_prospector_email_screen((string)$lead['email'],(int)$lead['lead_id'],$resolver);
        $total++;if($result['status']==='invalid')$invalid++;elseif($result['status']==='blocked')$blocked++;else $review++;
    }
    // Old hunter captures can exist without a saved lead. Screen their email keys too.
    if($total<$limit && adm_table_exists('prospector_search_run_results')){
        $remaining=$limit-$total;
        $q=$db->query("SELECT LOWER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(r.snapshot_json,'$.email')))) email
          FROM prospector_search_run_results r
          WHERE r.snapshot_json IS NOT NULL AND JSON_VALID(r.snapshot_json)
            AND JSON_UNQUOTE(JSON_EXTRACT(r.snapshot_json,'$.email')) IS NOT NULL
            AND JSON_UNQUOTE(JSON_EXTRACT(r.snapshot_json,'$.email'))<>''
            AND NOT EXISTS (SELECT 1 FROM prospector_email_verifications v
              WHERE v.email_key=SHA2(LOWER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(r.snapshot_json,'$.email')))),256))
          ORDER BY r.id ASC LIMIT ".$remaining);
        foreach($q->fetchAll()?:[] as $row){
            $result=adm_prospector_email_screen((string)$row['email'],0,$resolver);
            $total++;if($result['status']==='invalid')$invalid++;elseif($result['status']==='blocked')$blocked++;else $review++;
        }
    }
    return ['processed'=>$total,'invalid'=>$invalid,'review'=>$review,'blocked'=>$blocked];
}

function adm_prospector_email_hygiene_summary(): array
{
    $out=['invalid'=>0,'review'=>0,'confirmed'=>0,'blocked'=>0,'unreviewed_leads'=>0,'recent'=>[]];
    if(!adm_table_exists('prospector_email_verifications'))return $out;
    $db=adm_db();
    $r=$db->query("SELECT status,COUNT(*) cnt FROM prospector_email_verifications GROUP BY status")->fetchAll()?:[];
    foreach($r as $row){$out[(string)$row['status']]=(int)$row['cnt'];}
    $out['unreviewed_leads']=(int)($db->query("SELECT COUNT(*) FROM prospector_leads l
      LEFT JOIN prospector_email_verifications v ON v.email_key=SHA2(LOWER(TRIM(l.email)),256)
      WHERE l.email IS NOT NULL AND l.email<>'' AND v.email_key IS NULL")->fetchColumn()?:0);
    $out['recent']=$db->query("SELECT v.*,l.name lead_name FROM prospector_email_verifications v
      LEFT JOIN prospector_leads l ON l.id=v.lead_id
      ORDER BY CASE v.status WHEN 'review' THEN 0 WHEN 'invalid' THEN 1 ELSE 2 END,
        v.updated_at DESC LIMIT 60")->fetchAll()?:[];
    return $out;
}

function adm_prospector_email_hygiene_decide(string $email,string $decision,string $evidence): array
{
    $email=adm_prospector_email_normalize($email);
    $evidence=trim($evidence);
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('E-mail inválido.');
    if(!in_array($decision,['confirmed','invalid'],true)) throw new RuntimeException('Decisão inválida.');
    if(mb_strlen($evidence)<8) throw new RuntimeException('Descreva em pelo menos 8 caracteres a evidência da decisão.');
    $old=adm_prospector_email_verification_row($email);
    if(!$old)throw new RuntimeException('Execute a peneira primeiro.');
    if(function_exists('adm_prospector_suppression_is_active')&&adm_prospector_suppression_is_active($email)){
        throw new RuntimeException('Contato já suprimido. Não é possível liberar automaticamente.');
    }
    if($decision==='confirmed'&&strtolower((string)$old['status'])==='invalid'){
        throw new RuntimeException('Contato inválido não pode ser confirmado sem revisão formal da supressão.');
    }
    $saved=adm_prospector_email_store($email,$decision,
        $decision==='confirmed'?'manual_evidence':'manual_invalid','admin',(int)($old['lead_id']??0),$evidence);
    if($decision==='invalid'&&function_exists('adm_prospector_suppress_email')){
        adm_prospector_suppress_email($email,'email_invalid','manual_review',(int)($old['lead_id']??0),['evidence'=>$evidence]);
    }
    adm_audit('prospector_email_hygiene_decision','prospector_email',adm_prospector_email_key($email),
        ['decision'=>$decision,'evidence'=>$evidence]);
    return $saved;
}

function adm_prospector_email_import_hard_bounces(string $text): array
{
    $items=preg_split('/[\\s,;]+/',trim($text))?:[];
    $emails=array_values(array_unique(array_filter(array_map('adm_prospector_email_normalize',$items))));
    if(count($emails)>150)throw new RuntimeException('Importe no máximo 150 endereços por lote.');
    $blocked=0;$ignored=0;
    foreach($emails as $email){
        if(!filter_var($email,FILTER_VALIDATE_EMAIL)){$ignored++;continue;}
        $existing=adm_prospector_email_verification_row($email);
        $leadId=(int)($existing['lead_id']??0);
        adm_prospector_email_store($email,'invalid','provider_hard_bounce','provider_import',$leadId);
        if(function_exists('adm_prospector_suppress_email')){
            if(adm_prospector_suppress_email($email,'bounce_hard','provider_import',$leadId,['reported'=>'hostgator']))$blocked++;
        }
    }
    adm_audit('prospector_email_hard_bounce_import','integration','email_hygiene',
      ['addresses'=>count($emails),'blocked'=>$blocked,'ignored'=>$ignored]);
    return ['blocked'=>$blocked,'ignored'=>$ignored];
}

/**
 * Optional professional mailbox validation.
 * Activated only with an admin's explicit opt-in and API key.
 * Transfers only email addresses to ZeroBounce (may incur paid credits).
 * Returns 'review' for unknown/catch-all rather than guessing delivery.
 */
function adm_prospector_email_verifier_config(): array
{
    $i=adm_integration('prospector_email_verifier');
    return [
        'enabled'=>!empty($i['enabled']),
        'key'=>(string)($i['secret']??''),
        'daily_cap'=>max(1,min(100,(int)adm_setting('prospector_email_verifier_daily_cap',5))),
    ];
}

function adm_prospector_email_verifier_save(bool $enabled,string $key,int $dailyCap=5): void
{
    $key=trim($key);
    $old=adm_prospector_email_verifier_config();
    if($enabled&&$key===''&&$old['key']===''){
        throw new RuntimeException('Informe uma chave da API ZeroBounce antes de ativar.');
    }
    $dailyCap=max(1,min(100,$dailyCap));
    adm_save_integration('prospector_email_verifier','Validação profissional de e-mails do Prospector',
        $enabled,['provider'=>'zerobounce'],$key!==''?$key:null);
    adm_set_setting('prospector_email_verifier_daily_cap',$dailyCap,'int');
    adm_audit('prospector_email_verifier_settings','integration','prospector_email_verifier',[
        'enabled'=>$enabled,'daily_cap'=>$dailyCap,'key_changed'=>$key!==''
    ]);
}

/** Separate pure mapping is covered by the smoke test. */
function adm_prospector_email_verifier_classify(array $row): array
{
    $providerStatus=strtolower(trim((string)($row['status']??'')));
    $subStatus=strtolower(trim((string)($row['sub_status']??'')));
    $reason='zerobounce_'.substr(preg_replace('/[^a-z0-9_]/','',$providerStatus.'_'.$subStatus)??'',0,62);
    if($providerStatus==='valid'&&!in_array($subStatus,['role_based_accept_all','role_based_catch_all','accept_all'],true)){
        return ['status'=>'confirmed','reason'=>$reason];
    }
    if($providerStatus==='invalid'){
        // A full mailbox needs manual recheck when provider says quota exceeded.
        if($subStatus==='mailbox_quota_exceeded')return ['status'=>'review','reason'=>$reason];
        return ['status'=>'invalid','reason'=>$reason];
    }
    if(in_array($providerStatus,['do_not_mail','spamtrap','abuse'],true)){
        return ['status'=>'blocked','reason'=>$reason];
    }
    return ['status'=>'review','reason'=>$reason];
}

function adm_prospector_email_verifier_cycle(int $limit=1): array
{
    // One validation per cron avoids 45–70 second batch HTTP calls on shared hosting.
    // Spend optional paid credits only on queued business opportunities,
    // highest commercial score first, never on known high-risk addresses.
    if(!adm_prospector_email_verifier_config()['enabled'] || !adm_table_exists('prospector_email_verifications'))return ['processed'=>0,'reason'=>'not_configured'];
    $rows=adm_db()->query("SELECT v.email
        FROM prospector_email_verifications v
        JOIN prospector_outreach_queue q ON q.recipient_key=v.email_key
          AND q.status='pending' AND q.channel='email'
        JOIN prospector_leads l ON l.id=q.lead_id
        LEFT JOIN prospector_mail_intelligence mi ON mi.email_key=v.email_key
        WHERE v.status='review' AND v.source='screen'
          AND (mi.email_key IS NULL OR mi.risk_score<75)
        GROUP BY v.email
        ORDER BY MAX(l.score) DESC,MIN(q.scheduled_at) ASC
        LIMIT 8")->fetchAll()?:[];
    $email='';
    foreach($rows as $row){
        $candidate=adm_prospector_email_normalize((string)$row['email']);
        if(!filter_var($candidate,FILTER_VALIDATE_EMAIL))continue;
        if(function_exists('adm_prospector_suppression_is_active')&&adm_prospector_suppression_is_active($candidate))continue;
        $email=$candidate;break;
    }
    if($email==='')return ['processed'=>0,'reason'=>'none_pending'];

    return adm_prospector_email_verify_now($email);
}

/** Shared quota and lock for both queues. Only configured verification is performed. */
function adm_prospector_email_verify_now(string $email): array
{
    if(!filter_var($email,FILTER_VALIDATE_EMAIL))return ['processed'=>0,'reason'=>'mailbox_blocked'];
    $cfg=adm_prospector_email_verifier_config();
    if(!$cfg['enabled']||$cfg['key']==='')return ['processed'=>0,'reason'=>'not_configured'];
    if(!function_exists('curl_init'))return ['processed'=>0,'reason'=>'curl_unavailable'];
    $db=adm_db();
    if((int)$db->query("SELECT GET_LOCK('cotativa_prospector_email_verification',0)")->fetchColumn()!==1){
        return ['processed'=>0,'reason'=>'verifier_busy'];
    }
    try{
        $prev=adm_prospector_email_verification_row($email);
        if(in_array((string)($prev['status']??''),['invalid','blocked'],true)
            || (($prev['status']??'')==='confirmed' && adm_prospector_email_confirmation_is_fresh($prev))
            || (($prev['status']??'')==='review' && ($prev['source']??'')==='zerobounce')){
            return ['processed'=>0,'reason'=>'already_decided'];
        }
        if(adm_prospector_suppression_is_active($email))return ['processed'=>0,'reason'=>'suppressed'];

        $day=(string)$db->query("SELECT CURDATE()")->fetchColumn();
        $raw=$db->query("SELECT setting_value FROM settings WHERE setting_key='prospector_email_verifier_usage'")->fetchColumn();
        $usage=json_decode((string)$raw,true) ?: [];
        $stored=(int)$db->query("SELECT COUNT(*) FROM prospector_email_verifications
            WHERE source='zerobounce' AND checked_at>=CURDATE()")->fetchColumn();
        $used=max($stored,($usage['day']??'')===$day?(int)($usage['used']??0):0);
        if($used>=$cfg['daily_cap'])return ['processed'=>0,'reason'=>'daily_cap'];
        adm_set_setting('prospector_email_verifier_usage',['day'=>$day,'used'=>$used+1],'json');
        return adm_prospector_email_verify_provider($email,$cfg['key']);
    }finally{
        $db->query("SELECT RELEASE_LOCK('cotativa_prospector_email_verification')");
    }
}

function adm_prospector_email_verify_provider(string $email,string $apiKey): array
{
    // The official ZeroBounce v2 single validator accepts POST form data.
    // Never send credentials in GET URLs or log the raw provider response.
    $ch=curl_init('https://api.zerobounce.net/v2/validate');
    curl_setopt_array($ch,[
        CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>http_build_query(['api_key'=>$apiKey,'email'=>$email,'timeout'=>12]),
        CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>6,
        CURLOPT_TIMEOUT=>20,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
    ]);
    $body=curl_exec($ch);
    $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    $curlError=curl_error($ch);
    curl_close($ch);
    $entry=is_string($body)?json_decode($body,true):null;
    $providerError=is_array($entry)?strtolower((string)($entry['error']??'')):'';
    if(str_contains($providerError,'insufficient credits') || str_contains($providerError,'not enough credits')){
        return ['processed'=>0,'reason'=>'provider_no_credits'];
    }
    if($body===false||$http!==200){
        adm_log('PROSPECTOR_EMAIL_VERIFIER_API_ERROR',['http'=>$http,'curl_error'=>mb_substr($curlError,0,140)]);
        return ['processed'=>0,'reason'=>'provider_unavailable','http'=>$http];
    }
    if(!is_array($entry)
      ||!in_array(strtolower((string)($entry['status']??'')),
        ['valid','invalid','catch-all','unknown','spamtrap','abuse','do_not_mail'],true)
      ||adm_prospector_email_normalize((string)($entry['address']??''))!==$email){
        adm_log('PROSPECTOR_EMAIL_VERIFIER_BAD_RESPONSE',['http'=>$http]);
        return ['processed'=>0,'reason'=>'invalid_response'];
    }
    $prev=adm_prospector_email_verification_row($email);
    if(in_array((string)($prev['status']??''),['invalid','blocked'],true)
        || (($prev['status']??'')==='confirmed' && adm_prospector_email_confirmation_is_fresh($prev)))return ['processed'=>0,'reason'=>'already_decided'];
    if (strtolower((string)$entry['status'])==='unknown'
        && in_array(strtolower((string)($entry['sub_status']??'')),
           ['greylisted','mail_server_temporary_error','timeout_exceeded','mail_server_did_not_respond'],true)) {
        return ['processed'=>0,'reason'=>'provider_unavailable'];
    }
    $verdict=adm_prospector_email_verifier_classify($entry);
    $status=$verdict['status'];$leadId=(int)($prev['lead_id']??0);
    adm_prospector_email_store($email,$status,(string)$verdict['reason'],'zerobounce',$leadId);
    if(in_array($status,['invalid','blocked'],true)&&function_exists('adm_prospector_suppress_email')){
        adm_prospector_suppress_email($email,$status==='invalid'?'email_invalid':'email_risk',
            'zerobounce',$leadId,['reason'=>$verdict['reason']]);
    }
    adm_audit('prospector_email_verifier_batch','integration','prospector_email_verifier',[
       'processed'=>1,'status'=>$status
    ]);
    return ['processed'=>1,'reason'=>$verdict['reason'],'confirmed'=>$status==='confirmed'?1:0,
       'invalid'=>$status==='invalid'?1:0,'blocked'=>$status==='blocked'?1:0,
       'review'=>$status==='review'?1:0];
}
