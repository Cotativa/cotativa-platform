<?php

declare(strict_types=1);

require_once __DIR__.'/prospector_recipient_policy.php';

/**
 * Cotativa Mail Intelligence v2 — local, bounded, read-only risk analysis.
 *
 * This stage NEVER confirms a mailbox, sends SMTP, purchases API credits,
 * unblocks suppressed addresses or changes the Guardian safety pause.
 *
 * Bundled MIT-licensed MailChecker catalog; optional MIT Composer
 * php-email-validator. Never invoke SMTP RCPT probes from shared hosting.
 * No paid APIs, no unsolicited email or external network list fetching.
 */
const COT_MAIL_INTEL_MODEL_VERSION = 2;

/**
 * Always-available MIT Mailchecker vendor plus optional Composer PHP validator.
 * No API keys, SMTP probes or paid services are invoked by this loader.
 */
function adm_prospector_mail_intel_load_libs(): void
{
    static $loaded=false;
    if($loaded)return;
    $loaded=true;
    $autoload=dirname(__DIR__,2).'/vendor/autoload.php';
    if(is_file($autoload))require_once $autoload;
    $bundled=__DIR__.'/vendor/mailchecker/MailChecker.php';
    if(!class_exists('Fgribreau\\MailChecker',false) && is_file($bundled)){
        require_once $bundled;
    }
}

function adm_prospector_mail_intel_capabilities(): array
{
    adm_prospector_mail_intel_load_libs();
    $mailchecker=class_exists('Fgribreau\\MailChecker',false);
    $phpValidator=class_exists('HarunGecit\\EmailValidator\\EmailValidator');
    $domains=0;
    if($mailchecker){
        try{$domains=count(\Fgribreau\MailChecker::blacklist());}
        catch(Throwable){$mailchecker=false;}
    }
    return [
        'mailchecker'=>$mailchecker,'mailchecker_domains'=>$domains,
        'php_email_validator'=>$phpValidator,
        'reacher_enabled'=>false,
        'source'=>$phpValidator?'composer+bundled':'bundled_offline',
        'cost'=>'zero','smtp_probes'=>false,
        'model_version'=>COT_MAIL_INTEL_MODEL_VERSION
    ];
}

/** Test a single address locally; never writes a verdict or sends a message. */
function adm_prospector_mail_intel_diagnose_email(string $email): array
{
    $email=strtolower(trim($email));
    if($email==='' || strlen($email)>190){
        throw new InvalidArgumentException('Informe um endereço com até 190 caracteres.');
    }
    $result=adm_prospector_mail_intel_classify($email);
    return [
        'status'=>$result['status'],'risk'=>$result['risk'],
        'reason'=>$result['reason'],'signals'=>$result['signals'],
        'source'=>$result['source'],'no_smtp'=>true,
        'mailbox_confirmed'=>false,'stored'=>false
    ];
}

function adm_prospector_mail_intel_disposable(string $domain,?callable $resolver=null): array
{
    if($resolver!==null){
        return ['yes'=>(bool)$resolver($domain),'source'=>'test_resolver'];
    }
    adm_prospector_mail_intel_load_libs();
    // PHP Email Validator is an optional MIT Composer dependency. Never use
    // strict(), validateSMTP() or isCatchAll() on shared HostGator hosting.
    if(class_exists('HarunGecit\\EmailValidator\\EmailValidator')){
        try{
            static $validator=null;
            if($validator===null)$validator=\HarunGecit\EmailValidator\EmailValidator::create();
            if((bool)$validator->isDisposableDomain($domain)){
                return ['yes'=>true,'source'=>'php-email-validator'];
            }
            // A different list can contain a domain absent from this one;
            // keep the bundled Mailchecker as the next independent check.
        }catch(Throwable $e){
            if(function_exists('adm_log')){
                adm_log('COT_EMAIL_VALIDATOR_LIB_FALLBACK',['component'=>'php','class'=>get_class($e)]);
            }
        }
    }
    // Bundled full MailChecker MIT list: no Composer or network required.
    if(class_exists('Fgribreau\\MailChecker')){
        try{
            return ['yes'=>(bool)\Fgribreau\MailChecker::isDomainBlocked($domain,true),
                'source'=>'mailchecker_bundled'];
        }catch(Throwable $e){
            if(function_exists('adm_log')){
                adm_log('COT_EMAIL_VALIDATOR_LIB_FALLBACK',['component'=>'mailchecker',
                    'class'=>get_class($e)]);
            }
        }
    }

    // If the host accidentally removes dependencies, fail over conservatively
    // without presenting a format/MX pass as a confirmed mailbox.
    foreach(['mailinator.com','maildrop.cc','yopmail.com','trashmail.com',
        '10minutemail.com','sharklasers.com','guerrillamail.com'] as $candidate){
        if($domain===$candidate || str_ends_with($domain,'.'.$candidate)){
            return ['yes'=>true,'source'=>'fallback_conservative'];
        }
    }
    return ['yes'=>false,'source'=>'fallback_conservative'];
}

/**
 * @return array{status:string,risk:int,reason:string,signals:array,source:string}
 */
function adm_prospector_mail_intel_classify(
    string $email,?callable $mxResolver=null,?callable $disposableResolver=null
): array {
    $email=strtolower(trim($email));
    if(strlen($email)>190 || !filter_var($email,FILTER_VALIDATE_EMAIL)){
        return ['status'=>'blocked','risk'=>100,'reason'=>'invalid_format',
            'signals'=>['invalid_format'],'source'=>'local'];
    }
    if(adm_prospector_recipient_domain_excluded($email)){
        return ['status'=>'blocked','risk'=>100,'reason'=>'recipient_domain_excluded',
            'signals'=>['recipient_domain_excluded'],'source'=>'commercial_policy'];
    }
    $domain=(string)substr(strrchr($email,'@'),1);
    $label=(string)substr($email,0,strpos($email,'@'));
    if(in_array($domain,['example.com','example.net','example.org','localhost'],true)
        ||preg_match('/\\.(?:invalid|example|test|localhost)$/i',$domain)){
        return ['status'=>'blocked','risk'=>100,'reason'=>'reserved_domain',
            'signals'=>['reserved_domain'],'source'=>'local'];
    }
    $disc=adm_prospector_mail_intel_disposable($domain,$disposableResolver);
    if(!empty($disc['yes'])){
        // A temporary-domain database can contain false positives: quarantine
        // for review rather than permanently suppressing a business contact.
        return ['status'=>'review','risk'=>90,'reason'=>'temporary_domain',
            'signals'=>['temporary_domain'],'source'=>(string)$disc['source']];
    }

    if($mxResolver===null){
        $mxResolver=static function(string $host): array {
            if(!function_exists('dns_get_record'))return [];
            $rows=@dns_get_record($host,DNS_MX);
            return is_array($rows)?$rows:[];
        };
    }
    try{$mx=(array)$mxResolver($domain);}catch(Throwable){$mx=[];}
    foreach($mx as $record){
        if(trim((string)($record['target']??''))==='.'){
            return ['status'=>'blocked','risk'=>100,'reason'=>'null_mx',
                'signals'=>['null_mx'],'source'=>'local'];
        }
    }
    if(!$mx){
        // A/AAAA mail fallback and transient DNS failures both exist.
        return ['status'=>'review','risk'=>65,'reason'=>'mx_unavailable',
            'signals'=>['mx_unavailable'],'source'=>'local'];
    }

    $roles=['admin','administrator','billing','compras','contato','contact',
        'financeiro','hello','info','marketing','noreply','no-reply',
        'office','sales','suporte','support','vendas','webmaster'];
    if(in_array($label,$roles,true)){
        // Role inboxes are legitimate in B2B; flag, do not suppress.
        return ['status'=>'review','risk'=>42,'reason'=>'role_account',
            'signals'=>['role_account','mx_present'],'source'=>'local'];
    }
    return ['status'=>'screened','risk'=>15,'reason'=>'local_checks_passed',
        'signals'=>['format_ok','mx_present','no_known_disposable'],
        'source'=>(string)($disc['source']??'local')];
}

/** Local scoring for a diagnosed prospect, independent of the SMTP queue. */
function adm_prospector_mail_intel_candidate(string $email, ?callable $mxResolver = null): array
{
    $cached = adm_db()->prepare("SELECT status,risk_score AS risk,reason,source,signals_json
        FROM prospector_mail_intelligence
        WHERE email_key=? AND (status='blocked' OR risk_score>=75
          OR (model_version>=? AND checked_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)))");
    $cached->execute([adm_prospector_email_key($email), COT_MAIL_INTEL_MODEL_VERSION]);
    $row = $cached->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $row['signals'] = json_decode((string)$row['signals_json'], true) ?: [];
        unset($row['signals_json']);
        return $row;
    }
    return adm_prospector_mail_intel_classify($email, $mxResolver);
}

function adm_prospector_mail_intel_settings(): array
{
    return [
        'enabled'=>(bool)adm_setting('prospector_mail_intel_enabled',true),
        'batch_size'=>max(5,min(60,(int)adm_setting('prospector_mail_intel_batch_size',25)))
    ];
}

function adm_prospector_mail_intel_settings_save(bool $enabled,int $batchSize): void
{
    if(!in_array(strtolower((string)(adm_user()['role']??'')),['administrator','admin','superadmin','owner'],true)){
        throw new RuntimeException('Apenas administradores podem configurar o Mail Intelligence.');
    }
    if($batchSize<5 || $batchSize>60)throw new RuntimeException('Lote entre 5 e 60 endereços.');
    adm_set_setting('prospector_mail_intel_enabled',$enabled,'bool');
    adm_set_setting('prospector_mail_intel_batch_size',$batchSize,'int');
    if(!$enabled && adm_prospector_mail_intel_run_state()==='running'){
        // A manual disable must pause rather than silently mark the run failed.
        adm_set_setting('prospector_mail_intel_run_state','paused');
    }
    adm_audit('prospector_mail_intelligence_settings','setting','prospector_mail_intel',[
        'enabled'=>$enabled,'batch_size'=>$batchSize,'email_sent'=>false]);
}

/**
 * Persistent one-click full-run switch. The browser can be closed: the central
 * Worker continues only while state=running. This never touches SMTP gates.
 */
function adm_prospector_mail_intel_run_state(): string
{
    $state=(string)adm_setting('prospector_mail_intel_run_state','idle');
    return in_array($state,['idle','running','paused','completed','error'],true)?$state:'idle';
}

function adm_prospector_mail_intel_control(string $command): array
{
    if(!in_array(strtolower((string)(adm_user()['role']??'')),['administrator','admin','superadmin','owner'],true)){
        throw new RuntimeException('Apenas administradores podem controlar a análise.');
    }
    if(!in_array($command,['start','pause','resume'],true)){
        throw new InvalidArgumentException('Controle de execução inválido.');
    }
    $previous=adm_prospector_mail_intel_run_state();
    if($command==='pause'){
        adm_set_setting('prospector_mail_intel_run_state','paused');
    }elseif($previous!=='running'){
        adm_set_setting('prospector_mail_intel_enabled',true,'bool');
        adm_set_setting('prospector_mail_intel_run_state','running');
        adm_set_setting('prospector_mail_intel_run_last_error','');
        adm_set_setting('prospector_mail_intel_run_failures',0,'int');
        if($command==='start' || (string)adm_setting('prospector_mail_intel_run_started_at','')===''){
            adm_set_setting('prospector_mail_intel_run_started_at',adm_now());
            if($command==='start'){
                adm_set_setting('prospector_mail_intel_run_last_batch_at','');
                adm_set_setting('prospector_mail_intel_wake_error','');
            }
        }
    }
    adm_audit('prospector_mail_intel_run_control','prospector','mail_intelligence',[
        'command'=>$command,'before'=>$previous,'after'=>adm_prospector_mail_intel_run_state(),
        'no_smtp'=>true,'guardian_unchanged'=>true
    ]);
    return adm_prospector_mail_intel_summary();
}

/** Called by the existing central worker, not an HTTP browser loop. */
function adm_prospector_mail_intel_worker_cycle(?int $limit=null): array
{
    if(adm_prospector_mail_intel_run_state()!=='running'){
        return ['processed'=>0,'reason'=>'full_run_not_started'];
    }
    try{
        adm_set_setting('prospector_mail_intel_run_last_attempt_at',adm_now());
        $batch=adm_prospector_mail_intel_cycle($limit);
        $processed=(int)($batch['processed']??0);
        $reason=(string)($batch['reason']??'');
        if($reason==='already_processing')return $batch;
        if(in_array($reason,['disabled','migration_pending'],true)){
            adm_set_setting('prospector_mail_intel_run_state','error');
            adm_set_setting('prospector_mail_intel_run_last_error','A análise não está disponível: '.$reason);
            return $batch;
        }
        if($processed>0){
            adm_set_setting('prospector_mail_intel_run_last_batch_at',adm_now());
            adm_set_setting('prospector_mail_intel_run_last_error','');
            adm_set_setting('prospector_mail_intel_run_failures',0,'int');
            // When the last partial chunk is small, confirm completion now
            // rather than waiting for another cron cycle to report zero rows.
            $batchCap=max(1,min(60,$limit??adm_prospector_mail_intel_settings()['batch_size']));
            if($processed<$batchCap && (int)adm_prospector_mail_intel_summary()['pending']===0){
                adm_set_setting('prospector_mail_intel_run_state','completed');
                adm_set_setting('prospector_mail_intel_run_completed_at',adm_now());
            }
        }else{
            $pending=(int)adm_prospector_mail_intel_summary()['pending'];
            if($pending===0){
                adm_set_setting('prospector_mail_intel_run_state','completed');
                adm_set_setting('prospector_mail_intel_run_completed_at',adm_now());
            }else{
                adm_set_setting('prospector_mail_intel_run_state','error');
                adm_set_setting('prospector_mail_intel_run_last_error',
                    'Restam '.$pending.' endereços sem avanço. Há registros de fila inconsistentes ou uma falha de seleção. Consulte os logs do Mail Intelligence.');
            }
        }
        return $batch;
    }catch(Throwable $e){
        $failures=1+(int)adm_setting('prospector_mail_intel_run_failures',0);
        adm_set_setting('prospector_mail_intel_run_failures',$failures,'int');
        adm_set_setting('prospector_mail_intel_run_last_error',mb_substr($e->getMessage(),0,240));
        if($failures>=3)adm_set_setting('prospector_mail_intel_run_state','error');
        adm_log('PROSPECTOR_MAIL_INTEL_WORKER_ERROR',[
            'error'=>$e->getMessage(),'failures'=>$failures,'email_sent'=>false]);
        return ['processed'=>0,'reason'=>'worker_error','failures'=>$failures];
    }
}

function adm_prospector_mail_intel_cycle(?int $limit=null): array
{
    $settings=adm_prospector_mail_intel_settings();
    if(!$settings['enabled'])return ['processed'=>0,'reason'=>'disabled'];
    if(!adm_table_exists('prospector_mail_intelligence') || !adm_table_exists('prospector_outreach_queue'))
        return ['processed'=>0,'reason'=>'migration_pending'];

    $limit=max(1,min(60,$limit??$settings['batch_size']));
    $db=adm_db();
    // Named MySQL lock prevents the browser's initial batch and cron from
    // classifying the same addresses simultaneously.
    $lockName='cotativa_prospector_mail_intel';
    $locked=(int)($db->query('SELECT GET_LOCK('.$db->quote($lockName).',0)')->fetchColumn()?:0)===1;
    if(!$locked)return ['processed'=>0,'reason'=>'already_processing'];
    try{
    // Prioritize one row per email key, most valuable queue leads first.
    // Historical queue entries remain untouched, even when risk is high.
    $sql="SELECT q.recipient_key,MIN(q.recipient) email,MAX(q.lead_id) lead_id,
          MAX(COALESCE(l.score,0)) score
          FROM prospector_outreach_queue q
          JOIN prospector_leads l ON l.id=q.lead_id
          LEFT JOIN prospector_mail_intelligence mi ON mi.email_key=q.recipient_key
          WHERE q.channel='email' AND q.status='pending'
            AND (mi.email_key IS NULL OR mi.model_version<".COT_MAIL_INTEL_MODEL_VERSION.")
          GROUP BY q.recipient_key
          ORDER BY score DESC,MIN(q.id) ASC LIMIT ".$limit;
    $rows=$db->query($sql)->fetchAll()?:[];

    $counts=['processed'=>0,'screened'=>0,'review'=>0,'blocked'=>0,
        'suppressed'=>0,'invalid_keys'=>0,'source'=>'offline','email_sent'=>false];
    $mxCache=[];
    $resolver=static function(string $domain) use (&$mxCache):array {
        if(!array_key_exists($domain,$mxCache)){
            $rows=function_exists('dns_get_record')?@dns_get_record($domain,DNS_MX):[];
            $mxCache[$domain]=is_array($rows)?$rows:[];
        }
        return $mxCache[$domain];
    };
    $insert=$db->prepare("INSERT INTO prospector_mail_intelligence
      (email_key,email,lead_id,status,risk_score,reason,source,signals_json,
       model_version,checked_at,created_at,updated_at)
      VALUES(?,?,?,?,?,?,?,?,?,NOW(),NOW(),NOW())
      ON DUPLICATE KEY UPDATE email=VALUES(email),lead_id=VALUES(lead_id),
       status=VALUES(status),risk_score=VALUES(risk_score),reason=VALUES(reason),
       source=VALUES(source),signals_json=VALUES(signals_json),
       model_version=VALUES(model_version),checked_at=NOW(),updated_at=NOW()");
    foreach($rows as $item){
        $email=strtolower(trim((string)($item['email']??'')));
        $key=(string)($item['recipient_key']??'');
        if(!preg_match('/^[a-f0-9]{64}$/i',$key)){
            // A truly malformed queue key cannot be indexed safely: report
            // it without making an invented hash or changing the source row.
            $counts['invalid_keys']=(int)($counts['invalid_keys']??0)+1;
            adm_log('PROSPECTOR_MAIL_INTEL_INVALID_QUEUE_KEY',[
                'queue_key_length'=>strlen($key),'email_sent'=>false]);
            continue;
        }
        if(!hash_equals(hash('sha256',$email),strtolower($key))){
            // Legacy inconsistent hashes previously caused an infinite loop:
            // the same top-priority row would be skipped every cycle. Store a
            // conservative 100-risk hold under its ORIGINAL key, so it can
            // never pass dispatch and does not starve the next recipients.
            $result=['status'=>'blocked','risk'=>100,
                'reason'=>'recipient_hash_mismatch',
                'signals'=>['recipient_hash_mismatch'],'source'=>'queue_integrity'];
        }else{
            $result=adm_prospector_mail_intel_classify($email,$resolver);
        }
        $suppressed=false;
        if(function_exists('adm_prospector_suppression_is_active')){
            $suppressed=adm_prospector_suppression_is_active($email);
        }
        if($suppressed){
            $result=['status'=>'blocked','risk'=>100,'reason'=>'existing_suppression',
                'signals'=>['existing_suppression'],'source'=>'local'];
            $counts['suppressed']++;
        }
        $insert->execute([$key,$email,(int)($item['lead_id']??0)?:null,
            $result['status'],$result['risk'],$result['reason'],$result['source'],
            json_encode($result['signals'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            COT_MAIL_INTEL_MODEL_VERSION]);
        $counts['processed']++;
        $counts[$result['status']]++;
    }
    if($counts['processed']>0){
        adm_set_setting('prospector_mail_intel_last_cycle_at',adm_now());
        adm_log('PROSPECTOR_MAIL_INTEL_SCREENED',[
            'processed'=>$counts['processed'],'screened'=>$counts['screened'],
            'review'=>$counts['review'],'blocked'=>$counts['blocked'],
            'email_sent'=>false
        ]);
    }
    return $counts;
    }finally{
        try{$db->query('SELECT RELEASE_LOCK('.$db->quote($lockName).')');}
        catch(Throwable $e){adm_log('PROSPECTOR_MAIL_INTEL_LOCK_RELEASE',['error'=>$e->getMessage()]);}
    }
}

function adm_prospector_mail_intel_summary(): array
{
    $settings=adm_prospector_mail_intel_settings();
    $runState=adm_prospector_mail_intel_run_state();
    $s=['enabled'=>$settings['enabled'],'batch_size'=>$settings['batch_size'],
        'processed'=>0,'screened'=>0,'review'=>0,'blocked'=>0,
        'reasons'=>['temporary_domain'=>0,'role_account'=>0,'mx_unavailable'=>0,
            'invalid_format'=>0,'reserved_domain'=>0,'null_mx'=>0],
        'pending'=>0,'scope_total'=>0,'scope_processed'=>0,'progress_pct'=>0,
        'run_state'=>$runState,
        'run_started_at'=>(string)adm_setting('prospector_mail_intel_run_started_at',''),
        'run_completed_at'=>(string)adm_setting('prospector_mail_intel_run_completed_at',''),
        'run_last_error'=>(string)adm_setting('prospector_mail_intel_run_last_error',''),
        'run_last_attempt_at'=>(string)adm_setting('prospector_mail_intel_run_last_attempt_at',''),
        'run_last_batch_at'=>(string)adm_setting('prospector_mail_intel_run_last_batch_at',''),
        'worker_last_success_at'=>(string)adm_setting('worker_lane_central_last_success_at',''),
        'worker_last_status'=>(string)adm_setting('worker_lane_central_last_status','unknown'),
        'worker_wake_error'=>(string)adm_setting('prospector_mail_intel_wake_error',''),
        'run_stalled'=>false,'capabilities'=>adm_prospector_mail_intel_capabilities(),
        'last_cycle'=>(string)adm_setting('prospector_mail_intel_last_cycle_at',''),
        'note'=>'Filtragem local não é confirmação de caixa nem autorização para contato.'];
    if(!adm_table_exists('prospector_mail_intelligence'))return $s+['reason'=>'migration_pending'];
    $db=adm_db();
    foreach($db->query('SELECT status,reason,COUNT(*) qty FROM prospector_mail_intelligence GROUP BY status,reason')->fetchAll()?:[] as $item){
        $key=(string)($item['status']??'');
        $reason=(string)($item['reason']??'');
        if(in_array($key,['screened','review','blocked'],true))$s[$key]+=(int)$item['qty'];
        if(array_key_exists($reason,$s['reasons']))$s['reasons'][$reason]+=(int)$item['qty'];
    }
    $s['processed']=$s['screened']+$s['review']+$s['blocked'];
    // Current queue progress, not historical table totals. All counts are
    // distinct recipient keys to avoid inflating percentage by duplicates.
    $sql="SELECT COUNT(DISTINCT q.recipient_key) scope_total,
        COUNT(DISTINCT CASE WHEN mi.model_version>=".COT_MAIL_INTEL_MODEL_VERSION."
            THEN q.recipient_key ELSE NULL END) scope_processed
        FROM prospector_outreach_queue q
        LEFT JOIN prospector_mail_intelligence mi ON mi.email_key=q.recipient_key
        WHERE q.channel='email' AND q.status='pending'";
    $scope=$db->query($sql)->fetch()?:[];
    $s['scope_total']=(int)($scope['scope_total']??0);
    $s['scope_processed']=(int)($scope['scope_processed']??0);
    $s['pending']=max(0,$s['scope_total']-$s['scope_processed']);
    $s['progress_pct']=$s['scope_total']>0
        ?round(100*$s['scope_processed']/$s['scope_total'],1):100;
    $lastProgress=(string)($s['run_last_batch_at']??'');
    $started=(string)($s['run_started_at']??'');
    $since=$lastProgress!==''?(strtotime($lastProgress)?:0):(strtotime($started)?:0);
    $s['run_stalled']=$runState==='running' && $s['pending']>0
        && ($since<=0 || time()-$since>120);
    return $s;
}
