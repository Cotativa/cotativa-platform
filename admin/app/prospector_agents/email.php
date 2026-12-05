<?php

declare(strict_types=1);

require_once __DIR__.'/../prospector_mail_accounts.php';
require_once __DIR__.'/../prospector_recipient_policy.php';
require_once __DIR__.'/approved_outreach.php';

function adm_prospector_autopilot_queue_lead(array $lead,int $searchRunId=0): bool
{
    if(!adm_table_exists('prospector_outreach_queue')) return false;
    $leadId=(int)($lead['id']??0);
    $email=strtolower(trim((string)($lead['email']??'')));
    $score=(int)($lead['score']??0);
    $status=(string)($lead['status']??'new');
    $minScore=max(0,min(100,(int)adm_setting('prospector_autopilot_min_score',60)));

    if($leadId<=0||!filter_var($email,FILTER_VALIDATE_EMAIL)||$score<$minScore
       ||adm_prospector_recipient_domain_excluded($email)) return false;
    if(function_exists('adm_prospector_suppression_is_active') && adm_prospector_suppression_is_active($email)) return false;
    if(function_exists('adm_prospector_email_screen')){
        $screen=adm_prospector_email_screen($email,$leadId);
        if((string)($screen['status']??'')!=='confirmed')return false;
    }
    if(!in_array($status,['new','analyzing','qualified'],true)) return false;

    $campaign=adm_prospector_active_campaign();
    if($campaign!=='professional_opportunity_v1'){
        // No automatic recycling of email addresses from historical runs,
        // regardless of whether an old attempt was sent, cancelled or failed.
        $old=adm_db()->prepare("SELECT 1 FROM prospector_outreach_queue
            WHERE channel='email' AND recipient_key=? AND campaign_key<>? LIMIT 1");
        $old->execute([hash('sha256',$email),$campaign]);
        if($old->fetchColumn())return false;
    }
    $recipientKey=hash('sha256',$email);
    $subject='🔥 Oportunidade para '.trim((string)($lead['name']??'sua empresa')).' crescer no digital';

    try{
        $st=adm_db()->prepare("INSERT IGNORE INTO prospector_outreach_queue
            (lead_id,search_run_id,channel,recipient,recipient_key,campaign_key,subject,status,attempts,scheduled_at,created_at,updated_at)
            VALUES(?,?,'email',?,?,?,?,'pending',0,NOW(),NOW(),NOW())");
        $st->execute([
            $leadId,$searchRunId>0?$searchRunId:null,$email,$recipientKey,$campaign,mb_substr($subject,0,255)
        ]);
        if($st->rowCount()>0){
            adm_prospector_contact_event($leadId,'email','queued',$email,$subject,[
                'source'=>'autopilot',
                'campaign'=>$campaign,
                'search_run_id'=>$searchRunId
            ]);
            return true;
        }
    }catch(Throwable $e){
        adm_log('PROSPECTOR_AUTOPILOT_QUEUE_ERROR',['lead_id'=>$leadId,'error'=>$e->getMessage()]);
    }
    return false;
}

function adm_prospector_email_daily_limit(): int
{
    // Hard service ceiling: never allow an individual mailbox above 100 / 24 h.
    return max(1,min(100,(int)adm_setting('prospector_autopilot_daily_email_limit',80)));
}

/**
 * Operational pool for ALL Prospector senders combined. Keep headroom under
 * the reported 100/day mailbox limit for manual/transactional traffic.
 * Counts a rolling 24-hour window, rather than resetting at midnight.
 */
function adm_prospector_email_global_daily_limit(): int
{
    return max(1,min(100,(int)adm_setting('prospector_autopilot_global_daily_email_limit',80)));
}

function adm_prospector_email_global_window(): array
{
    $limit=adm_prospector_email_global_daily_limit();
    if(!adm_table_exists('prospector_email_sender_usage')){
        return ['limit'=>$limit,'sent'=>0,'remaining'=>0,'reason'=>'usage_tracking_unavailable'];
    }
    try{
        $sent=(int)(adm_db()->query("SELECT COUNT(*) FROM prospector_email_sender_usage
            WHERE sent_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)")->fetchColumn()?:0);
        return ['limit'=>$limit,'sent'=>$sent,'remaining'=>max(0,$limit-$sent),'reason'=>''];
    }catch(Throwable $e){
        adm_log('PROSPECTOR_GLOBAL_QUOTA_READ_ERROR',['error'=>$e->getMessage()]);
        return ['limit'=>$limit,'sent'=>0,'remaining'=>0,'reason'=>'usage_tracking_error'];
    }
}

/**
 * Serializes ALL Cotativa Prospector SMTP sends (manual and automatic)
 * to prevent parallel requests from consuming the same remaining slot.
 * This does not measure external mail clients or other application modules.
 */
function adm_prospector_email_send_with_quota(
    string $to,string $subject,string $html,string $textBody,
    array $senderOverride,string $senderEmail,int $leadId,string $sendType
): void {
    // Recipient-only veto also protects manual sends and existing confirmed rows.
    adm_prospector_recipient_domain_assert_allowed($to);
    $db=adm_db();
    $lock='cotativa_prospector_mail_quota_v1';
    $quoted=$db->quote($lock);
    $locked=(int)($db->query('SELECT GET_LOCK('.$quoted.',10)')->fetchColumn()?:0)===1;
    if(!$locked)throw new RuntimeException('Fila de envios ocupada. Tente novamente sem ultrapassar o limite diário.');
    try{
        $global=adm_prospector_email_global_window();
        if((int)$global['remaining']<1){
            throw new RuntimeException('Limite geral da prospecção atingido: '.(int)$global['limit'].' envios nas últimas 24 horas. Novos envios bloqueados.');
        }
        $sender=adm_prospector_email_sender_find($senderEmail);
        if(!$sender||empty($sender['available'])){
            throw new RuntimeException('A caixa remetente não possui cota disponível nesta janela de 24 horas.');
        }

        require_once __DIR__.'/../finance_mailer.php';
        $transport=adm_prospector_mail_account_smtp_override($sender);
        adm_prospector_recipient_domain_assert_allowed($to);
        finance_mailer_smtp_send($to,$subject,$html,$textBody,false,$transport);
        // The SMTP provider accepted the message; record consumption before
        // releasing the lock so a parallel request cannot overshoot the cap.
        adm_prospector_email_sender_record_usage($senderEmail,$leadId,$sendType);
    }finally{
        try{$db->query('SELECT RELEASE_LOCK('.$quoted.')');}catch(Throwable $e){
            adm_log('PROSPECTOR_GLOBAL_QUOTA_UNLOCK_ERROR',['error'=>$e->getMessage()]);
        }
    }
}

function adm_prospector_email_sender_window(array $sender): array
{
    $limit=max(1,min(100,(int)($sender['daily_limit']??adm_prospector_email_daily_limit())));
    $registered=(string)($sender['registered_at']??'');
    $registeredTs=$registered!==''?(strtotime($registered)?:time()):time();
    $now=time();
    $elapsed=max(0,$now-$registeredTs);
    $cycle=(int)floor($elapsed/86400);
    $startTs=$registeredTs+($cycle*86400);
    $endTs=$startTs+86400;
    $email=strtolower(trim((string)($sender['email']??'')));

    $sent=0;
    if($email!==''){
        try{
            if(adm_table_exists('prospector_email_sender_usage')){
                $st=adm_db()->prepare("SELECT COUNT(*) FROM prospector_email_sender_usage
                    WHERE LOWER(sender_email)=LOWER(?) AND sent_at>=? AND sent_at<?");
                $st->execute([$email,date('Y-m-d H:i:s',$startTs),date('Y-m-d H:i:s',$endTs)]);
                $sent=(int)($st->fetchColumn()?:0);
            }elseif(adm_table_exists('prospector_outreach_queue')){
                $st=adm_db()->prepare("SELECT COUNT(*) FROM prospector_outreach_queue
                    WHERE status='sent' AND LOWER(sender_email)=LOWER(?)
                      AND sent_at>=? AND sent_at<?");
                $st->execute([$email,date('Y-m-d H:i:s',$startTs),date('Y-m-d H:i:s',$endTs)]);
                $sent=(int)($st->fetchColumn()?:0);
            }
        }catch(Throwable $e){
            adm_log('PROSPECTOR_SENDER_WINDOW_ERROR',['email'=>$email,'error'=>$e->getMessage()]);
        }
    }

    return [
        'limit'=>$limit,
        'sent'=>$sent,
        'remaining'=>max(0,$limit-$sent),
        'window_start'=>date('Y-m-d H:i:s',$startTs),
        'window_end'=>date('Y-m-d H:i:s',$endTs),
        'seconds_to_reset'=>max(0,$endTs-$now),
    ];
}

function adm_prospector_email_senders(bool $activeOnly=false): array
{
    $rows=[];
    if(adm_table_exists('prospector_email_senders')){
        try{
            $where=$activeOnly?" WHERE active=1":"";
            $rows=adm_db()->query("SELECT * FROM prospector_email_senders".$where." ORDER BY active DESC,registered_at ASC,id ASC")->fetchAll()?:[];
        }catch(Throwable $e){
            adm_log('PROSPECTOR_SENDER_LIST_ERROR',['error'=>$e->getMessage()]);
        }
    }

    if(!$rows && !adm_table_exists('prospector_email_senders')){
        require_once __DIR__.'/../finance_mailer.php';
        $cfg=finance_mailer_config();
        $email=strtolower(trim((string)($cfg['from_email']??$cfg['username']??'')));
        if(filter_var($email,FILTER_VALIDATE_EMAIL)){
            $rows=[[
                'id'=>0,'email'=>$email,'password_enc'=>'','password'=>(string)($cfg['secret']??''),'password_configured'=>(string)($cfg['secret']??'')!=='','active'=>1,
                'daily_limit'=>adm_prospector_email_daily_limit(),
                'registered_at'=>(string)adm_setting('prospector_sender_legacy_registered_at',adm_now()),
                'last_used_at'=>'','last_error'=>'','paused_until'=>'',
                'last_uid'=>(int)adm_setting('prospector_responses_last_uid',0),
                'last_sync_at'=>(string)adm_setting('prospector_responses_last_sync_at',''),
                'last_imap_error'=>(string)adm_setting('prospector_responses_last_error',''),
                'fallback'=>true,
            ]];
        }
    }

    require_once __DIR__.'/../finance_mailer.php';
    $sharedCfg=finance_mailer_config();
    $sharedPassword=(string)($sharedCfg['secret']??'');

    foreach($rows as &$row){
        $row['active']=!empty($row['active']);
        $individualPassword=adm_decrypt((string)($row['password_enc']??''));
        $hasIndependentTransport=trim((string)($row['transport_json']??''))!=='';
        $row['password']=$individualPassword!==''?$individualPassword:($hasIndependentTransport?'':$sharedPassword);
        $row['password_source']=$individualPassword!==''?'individual':(!$hasIndependentTransport&&$sharedPassword!==''?'shared':'missing');
        $row['imap_password']=adm_decrypt((string)($row['imap_password_enc']??''));
        if($row['imap_password']==='')$row['imap_password']=$row['password'];
        $row['transport']=adm_prospector_mail_account_transport($row);
        $row['transport_validated']=!$hasIndependentTransport || (!empty($row['smtp_test_ok_at'])&&!empty($row['imap_test_ok_at']));
        $row['password_configured']=$row['password']!=='';
        $row['window']=adm_prospector_email_sender_window($row);
        $pausedUntil=(string)($row['paused_until']??'');
        $row['paused']=$pausedUntil!=='' && (strtotime($pausedUntil)?:0)>time();
        $row['available']=$row['active'] && !empty($row['password_configured']) && !empty($row['transport_validated']) && !$row['paused'] && (int)$row['window']['remaining']>0;
    }
    unset($row);
    return $rows;
}

function adm_prospector_email_sender_capacity(): array
{
    $senders=adm_prospector_email_senders(true);
    $out=[
        'active_senders'=>0,'available_senders'=>0,'capacity_total'=>0,
        'sent_current_windows'=>0,'remaining_total'=>0,'per_sender_limit'=>adm_prospector_email_daily_limit(),
        'senders'=>$senders,
    ];
    foreach($senders as $sender){
        if(empty($sender['active'])) continue;
        $out['active_senders']++;
        $out['capacity_total']+=(int)($sender['window']['limit']??adm_prospector_email_daily_limit());
        $out['sent_current_windows']+=(int)($sender['window']['sent']??0);
        if(!empty($sender['available'])){
            $out['available_senders']++;
            $out['remaining_total']+=(int)($sender['window']['remaining']??0);
        }
    }
    // Even six active accounts must not multiply the 100/day service quota.
    $global=adm_prospector_email_global_window();
    $out['global_limit']=(int)$global['limit'];
    $out['global_sent']=(int)$global['sent'];
    $out['global_remaining']=(int)$global['remaining'];
    $out['global_reason']=(string)$global['reason'];
    $out['remaining_total']=min($out['remaining_total'],$out['global_remaining']);
    $out['capacity_total']=min($out['capacity_total'],$out['global_limit']);
    return $out;
}

function adm_prospector_email_sender_find(string $email): ?array
{
    $email=strtolower(trim($email));
    if($email==='') return null;
    foreach(adm_prospector_email_senders(false) as $sender){
        if(strtolower((string)($sender['email']??''))===$email) return $sender;
    }
    return null;
}

function adm_prospector_email_sender_record_usage(string $senderEmail,int $leadId=0,string $sendType='outreach'): void
{
    $senderEmail=strtolower(trim($senderEmail));
    if(!filter_var($senderEmail,FILTER_VALIDATE_EMAIL)) return;
    try{
        if(adm_table_exists('prospector_email_sender_usage')){
            adm_db()->prepare("INSERT INTO prospector_email_sender_usage
                (sender_email,lead_id,queue_id,send_type,sent_at,created_at)
                VALUES(?,?,NULL,?,NOW(),NOW())")
                ->execute([$senderEmail,$leadId>0?$leadId:null,mb_substr($sendType,0,40)]);
        }
        if(adm_table_exists('prospector_email_senders')){
            adm_db()->prepare("UPDATE prospector_email_senders
                SET last_used_at=NOW(),last_error=NULL,paused_until=NULL,updated_at=NOW()
                WHERE LOWER(email)=LOWER(?)")->execute([$senderEmail]);
        }
    }catch(Throwable $e){
        // A delivered message without a counter is a dangerous uncertainty.
        // Freeze future prospecting until an administrator investigates.
        try{adm_set_setting('prospector_email_safety_paused',true,'bool');}catch(Throwable){}
        adm_log('PROSPECTOR_SENDER_USAGE_ERROR_PAUSED',['sender'=>$senderEmail,'lead_id'=>$leadId,'error'=>$e->getMessage()]);
    }
}

function adm_prospector_email_sender_pick(): ?array
{
    $senders=array_values(array_filter(
        adm_prospector_email_senders(true),
        static fn($sender)=>!empty($sender['available'])
    ));
    if(!$senders) return null;

    usort($senders,static function(array $a,array $b): int{
        $sent=((int)($a['window']['sent']??0))<=>((int)($b['window']['sent']??0));
        if($sent!==0) return $sent;
        $aUsed=(string)($a['last_used_at']??'');
        $bUsed=(string)($b['last_used_at']??'');
        if($aUsed===$bUsed) return ((int)($a['id']??0))<=>((int)($b['id']??0));
        if($aUsed==='') return -1;
        if($bUsed==='') return 1;
        return strcmp($aUsed,$bUsed);
    });
    return $senders[0];
}

function adm_prospector_email_sender_add(string $email,string $password): array
{
    if(!adm_table_exists('prospector_email_senders')) throw new RuntimeException('Atualize o sistema antes de cadastrar remetentes.');
    require_once __DIR__.'/../finance_mailer.php';
    $cfg=finance_mailer_config();
    if(empty($cfg['enabled'])) throw new RuntimeException('O SMTP compartilhado precisa estar ativo antes de cadastrar remetentes.');

    $email=strtolower(trim($email));
    $password=trim($password);
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Informe um e-mail válido.');

    $sharedPassword=(string)($cfg['secret']??'');
    $authPassword=$password!==''?$password:$sharedPassword;
    if($authPassword==='') throw new RuntimeException('Informe a senha desta caixa ou configure a senha SMTP compartilhada.');

    $baseEmail=strtolower(trim((string)($cfg['from_email']??$cfg['username']??'')));
    $baseDomain=str_contains($baseEmail,'@')?substr(strrchr($baseEmail,'@'),1):'';
    $domain=str_contains($email,'@')?substr(strrchr($email,'@'),1):'';
    if($baseDomain!=='' && $domain!==$baseDomain){
        throw new RuntimeException('O remetente precisa usar o mesmo domínio do SMTP já configurado: '.$baseDomain.'.');
    }

    if(function_exists('finance_mailer_smtp_auth_check')) finance_mailer_smtp_auth_check($email,$authPassword);
    if(function_exists('adm_prospector_responses_mailbox_auth_check')) adm_prospector_responses_mailbox_auth_check($email,$authPassword);

    $passwordEnc=$password!==''?adm_encrypt($password):null;
    $defaultLimit=adm_prospector_email_daily_limit();
    $st=adm_db()->prepare("INSERT INTO prospector_email_senders
        (email,password_enc,active,daily_limit,registered_at,last_uid,created_at,updated_at)
        VALUES(?,?,1,?,NOW(),0,NOW(),NOW())
        ON DUPLICATE KEY UPDATE password_enc=COALESCE(VALUES(password_enc),password_enc),active=1,
            paused_until=NULL,last_error=NULL,updated_at=NOW()");
    $st->execute([$email,$passwordEnc,$defaultLimit]);

    adm_audit('prospector_sender_added','prospector_email_sender',$email,[
        'daily_limit'=>$defaultLimit,'shared_smtp'=>true,'shared_imap'=>true,'individual_password'=>$password!=='','shared_password_fallback'=>$password===''
    ]);
    adm_log('PROSPECTOR_SENDER_ADDED',['email'=>$email,'daily_limit'=>$defaultLimit]);

    foreach(adm_prospector_email_senders(false) as $sender){
        if(strtolower((string)$sender['email'])===$email) return $sender;
    }
    throw new RuntimeException('Remetente cadastrado, mas não foi possível recarregar o registro.');
}

/**
 * Define o limite de cada caixa, sem reiniciar a janela nem apagar o consumo.
 * O valor fica salvo tanto para as caixas existentes quanto para novos cadastros.
 */
function adm_prospector_email_sender_set_daily_limit(int $limit): void
{
    if($limit<1||$limit>100) throw new InvalidArgumentException('Informe um limite entre 1 e 100 e-mails por remetente.');
    if(!adm_table_exists('prospector_email_senders')) throw new RuntimeException('Atualize o sistema antes de ajustar o limite de e-mails.');

    $db=adm_db();
    $db->beginTransaction();
    try{
        $st=$db->prepare("UPDATE prospector_email_senders SET daily_limit=?,updated_at=NOW() WHERE daily_limit<>?");
        $st->execute([$limit,$limit]);
        adm_set_setting('prospector_autopilot_daily_email_limit',$limit,'int');
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction()) $db->rollBack();
        unset($GLOBALS['cotativa_setting_cache']['prospector_autopilot_daily_email_limit']);
        throw $e;
    }

    adm_audit('prospector_sender_daily_limit_changed','prospector_email_senders','all',[
        'daily_limit'=>$limit,
        'user_id'=>(int)(adm_user()['id']??0),
    ]);
    adm_log('PROSPECTOR_SENDER_DAILY_LIMIT_CHANGED',['daily_limit'=>$limit]);
}

function adm_prospector_email_global_set_daily_limit(int $limit): void
{
    if($limit<1||$limit>100)throw new InvalidArgumentException('Informe um limite geral entre 1 e 100 por 24 horas.');
    adm_set_setting('prospector_autopilot_global_daily_email_limit',$limit,'int');
    adm_audit('prospector_global_daily_email_limit_changed','setting','prospector_autopilot_global_daily_email_limit',[
        'limit'=>$limit,'user_id'=>(int)(adm_user()['id']??0)
    ]);
}

function adm_prospector_email_sender_set_active(int $id,bool $active): void
{
    adm_prospector_mail_accounts_admin();
    if($active)adm_prospector_mail_account_assert_ready($id);
    if($id<=0||!adm_table_exists('prospector_email_senders')) throw new RuntimeException('Remetente inválido.');
    $st=adm_db()->prepare("UPDATE prospector_email_senders SET active=?,paused_until=NULL,updated_at=NOW() WHERE id=?");
    $st->execute([$active?1:0,$id]);
    if($st->rowCount()<1){
        $q=adm_db()->prepare("SELECT COUNT(*) FROM prospector_email_senders WHERE id=?");
        $q->execute([$id]);
        if((int)$q->fetchColumn()<1) throw new RuntimeException('Remetente não encontrado.');
    }
    adm_log('PROSPECTOR_SENDER_STATUS',['id'=>$id,'active'=>$active]);
}

function adm_prospector_email_sender_note_success(array $sender): void
{
    $id=(int)($sender['id']??0);
    if($id<=0||!adm_table_exists('prospector_email_senders')) return;
    try{
        adm_db()->prepare("UPDATE prospector_email_senders
            SET last_used_at=NOW(),last_error=NULL,paused_until=NULL,updated_at=NOW() WHERE id=?")->execute([$id]);
    }catch(Throwable){}
}

function adm_prospector_email_sender_note_error(array $sender,string $message): void
{
    $id=(int)($sender['id']??0);
    if($id<=0||!adm_table_exists('prospector_email_senders')) return;
    $msg=mb_substr($message,0,1500);
    $transport=(bool)preg_match('/AUTH|senha SMTP|usuario SMTP|usuário SMTP|conectar ao SMTP|MAIL FROM|quota|rate|too many|limit|limite/ui',$msg);
    try{
        if($transport){
            adm_db()->prepare("UPDATE prospector_email_senders
                SET last_error=?,paused_until=DATE_ADD(NOW(),INTERVAL 1 HOUR),updated_at=NOW() WHERE id=?")->execute([$msg,$id]);
        }else{
            adm_db()->prepare("UPDATE prospector_email_senders SET last_error=?,updated_at=NOW() WHERE id=?")->execute([$msg,$id]);
        }
    }catch(Throwable){}
}

function adm_prospector_autopilot_dispatch_emails(int $maxPerCycle=2, ?int $onlyLeadId=null): array
{
    // Cancel old pending entries before delivery gates; never erase history.
    adm_prospector_recipient_domain_cancel_pending();
    // Independent fail-closed release: legacy jobs must never wake on deploy.
    if(!(bool)adm_setting('prospector_pipeline_outreach_enabled',false))
        return ['ran'=>false,'reason'=>'outreach_not_released'];
    if(!(bool)adm_setting('prospector_autopilot_enabled',true)) return ['ran'=>false,'reason'=>'disabled'];
    if(function_exists('adm_prospector_guardian_delivery_gate')){
        $gate=adm_prospector_guardian_delivery_gate();
        if(empty($gate['allowed'])){
            adm_log('PROSPECTOR_GUARDIAN_DELIVERY_PAUSED',$gate);
            return ['ran'=>false,'reason'=>'guardian_bounce_circuit','guardian'=>$gate];
        }
    }
    if(!adm_table_exists('prospector_outreach_queue')) return ['ran'=>false,'reason'=>'queue_unavailable'];

    $capacity=adm_prospector_email_sender_capacity();
    $remaining=max(0,(int)($capacity['remaining_total']??0));
    if($remaining<=0){
        return [
            'ran'=>false,'reason'=>'sender_capacity',
            'active_senders'=>(int)($capacity['active_senders']??0),
            'capacity_total'=>(int)($capacity['capacity_total']??0),
            'sent_current_windows'=>(int)($capacity['sent_current_windows']??0),
        ];
    }

    $limit=max(1,min(12,min($maxPerCycle,$remaining)));
    // Explicit single-recipient send action never processes unrelated queue
    // rows. Cast server-side before composing the SQL fragment.
    $onlyLeadSql=$onlyLeadId!==null && $onlyLeadId>0
        ?' AND q.lead_id='.(int)$onlyLeadId : '';
    // V3 must use the approved SAVED job snapshot, not the mutable AI row.
    // Preflight remains mandatory after the queue row is claimed.
    $approvedV2Sql=adm_prospector_saved_v2_draft_exists_sql('q');
    $recipientAllowedSql=adm_prospector_recipient_domain_allowed_sql('q');
    $rows=adm_db()->query("SELECT q.*,l.status lead_status,l.score lead_score
        FROM prospector_outreach_queue q
        JOIN prospector_leads l ON l.id=q.lead_id
        WHERE q.status='pending' AND q.channel='email'
          AND q.scheduled_at<=NOW()
          AND q.attempts<3
          AND ".$recipientAllowedSql."
          ".$onlyLeadSql."
          AND EXISTS (SELECT 1 FROM prospector_email_verifications v
            WHERE v.email_key=q.recipient_key AND v.status='confirmed'
              AND v.checked_at>=DATE_SUB(NOW(),INTERVAL 120 DAY))
          AND NOT EXISTS (
            SELECT 1 FROM prospector_suppressions s
            WHERE s.email_key=q.recipient_key AND s.active=1
          )
          AND NOT EXISTS (
            SELECT 1 FROM prospector_mail_intelligence mi
            WHERE mi.email_key=q.recipient_key AND mi.risk_score>=75
          )
          AND (
            (
              q.campaign_key='".adm_prospector_active_campaign()."'
              AND l.status IN ('new','analyzing','qualified')
              AND ".$approvedV2Sql."
            )
            OR
            (q.campaign_key LIKE 'professional_opportunity_followup_%'
              AND '".adm_prospector_active_campaign()."' <> 'professional_opportunity_v3_202612'
              AND l.status IN ('prospected','contacted'))
          )
        ORDER BY
          CASE WHEN q.campaign_key='".adm_prospector_active_campaign()."' THEN 0 ELSE 1 END ASC,
          l.score DESC,q.scheduled_at ASC,q.id ASC
        LIMIT ".$limit)->fetchAll()?:[];

    $sent=0;$failed=0;$capacityStopped=false;
    foreach($rows as $row){
        $sender=adm_prospector_email_sender_pick();
        if(!$sender){$capacityStopped=true;break;}

        $queueId=(int)$row['id'];
        $leadId=(int)$row['lead_id'];
        $senderEmail=strtolower(trim((string)($sender['email']??'')));
        if(!filter_var($senderEmail,FILTER_VALIDATE_EMAIL)){$capacityStopped=true;break;}

        // Coordinate each real SMTP dispatch with the administrative reset.
        // A reset never races with a message between claim and SMTP result.
        $dispatchDb=adm_db();
        $mysqlLock=$dispatchDb instanceof PDO
            && (string)$dispatchDb->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $lockQuoted=$mysqlLock?$dispatchDb->quote('cotativa_prospector_outreach_reset_guard_v1'):'';
        $dispatchLocked=false;
        if($mysqlLock){
            $dispatchLocked=(int)($dispatchDb->query(
                'SELECT GET_LOCK('.$lockQuoted.',10)'
            )->fetchColumn()?:0)===1;
            if(!$dispatchLocked){
                $capacityStopped=true;
                adm_log('PROSPECTOR_DISPATCH_RESET_LOCK_BUSY',[
                    'queue_id'=>$queueId,'safe_to_retry'=>true
                ]);
                break;
            }
        }
        try{
            $claim=adm_db()->prepare("UPDATE prospector_outreach_queue
                SET status='sending',sender_email=?,attempts=attempts+1,updated_at=NOW()
                WHERE id=? AND status='pending'");
            $claim->execute([$senderEmail,$queueId]);
            // The safe reset or another worker may have cancelled/claimed
            // this row since selection. Do not send or alter its history.
            if($claim->rowCount()!==1)continue;

            $campaign=(string)($row['campaign_key']??adm_prospector_active_campaign());
            if($campaign==='professional_opportunity_followup_d3_v1'){
                adm_prospector_send_followup_email($leadId,3,'autopilot',$senderEmail);
            }elseif($campaign==='professional_opportunity_followup_d7_v1'){
                adm_prospector_send_followup_email($leadId,7,'autopilot',$senderEmail);
            }else{
                $pipelineV3=$campaign==='professional_opportunity_v3_202612';
                $approvedDraft=null;
                if($pipelineV3){
                    // The draft/email can change after enqueue: revalidate
                    // at the claimed row, just before real SMTP.
                    if(!function_exists('adm_prospector_approved_outreach_preflight')){
                        throw new RuntimeException('Preflight vNext não carregado; envio interrompido.');
                    }
                    $approvedDraft=adm_prospector_approved_outreach_preflight(
                        $leadId,(string)$row['recipient'],(string)$row['recipient_key']
                    );
                }
                adm_prospector_send_outreach_email($leadId,false,
                    $pipelineV3?'approved_pipeline':'autopilot',$senderEmail,$approvedDraft);
            }

            adm_db()->prepare("UPDATE prospector_outreach_queue
                SET status='sent',sent_at=NOW(),last_error=NULL,updated_at=NOW() WHERE id=?")
                ->execute([$queueId]);
            adm_prospector_email_sender_note_success($sender);
            adm_set_setting('prospector_autopilot_last_email_at',adm_now());
            $sent++;
        }catch(Throwable $e){
            $failed++;
            $msg=mb_substr($e->getMessage(),0,1500);
            // A commercial/identity/preflight failure is a QUEUE error, not
            // an SMTP authentication failure. Actual SMTP failures are already
            // recorded by the send helper that owns the network attempt.
            // Never mark an authenticated sender as faulty for a stale draft.
            // Each failed recipient is terminal: preserve the error and
            // proceed to the next queue row without automatic retries.
            // Transport failures still apply their independent sender/Guardian
            // safety pauses. Uncertain SMTP outcomes must never be resent.
            $attempts=(int)($row['attempts']??0)+1;
            adm_db()->prepare("UPDATE prospector_outreach_queue
                SET status='failed',last_error=?,updated_at=NOW()
                WHERE id=? AND status='sending'")
                ->execute([$msg,$queueId]);
            adm_prospector_contact_event($leadId,'email','failed',(string)($row['recipient']??''),(string)($row['subject']??''),[
                'source'=>'autopilot','error'=>$msg,'attempt'=>$attempts,'sender'=>$senderEmail
            ]);
            adm_log('PROSPECTOR_AUTOPILOT_EMAIL_ERROR',[
                'queue_id'=>$queueId,'lead_id'=>$leadId,'sender'=>$senderEmail,'error'=>$msg
            ]);
        }finally{
            if($dispatchLocked){
                try{$dispatchDb->query('SELECT RELEASE_LOCK('.$lockQuoted.')');}
                catch(Throwable $unlockError){
                    adm_log('PROSPECTOR_DISPATCH_RESET_LOCK_RELEASE_ERROR',[
                        'error'=>mb_substr($unlockError->getMessage(),0,180)
                    ]);
                }
            }
        }
    }

    $after=adm_prospector_email_sender_capacity();
    return [
        'ran'=>true,'sent'=>$sent,'failed'=>$failed,
        'active_senders'=>(int)($after['active_senders']??0),
        'available_senders'=>(int)($after['available_senders']??0),
        'capacity_total'=>(int)($after['capacity_total']??0),
        'sent_current_windows'=>(int)($after['sent_current_windows']??0),
        'remaining_total'=>(int)($after['remaining_total']??0),
        'per_sender_limit'=>adm_prospector_email_daily_limit(),
        'capacity_stopped'=>$capacityStopped,
    ];
}
