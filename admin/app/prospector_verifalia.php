<?php

declare(strict_types=1);

/**
 * Verifalia v2.7 — free-daily-credit-only connector for the Prospector.
 * Backend-only Basic authentication with a dedicated Verifalia user.
 * The integration is opt-in and never authorizes SMTP on its own.
 *
 * API: https://verifalia.com/developers
 */
function adm_prospector_verifalia_config(): array
{
    $integration=adm_integration('prospector_verifalia');
    $config=is_array($integration['config']??null)?$integration['config']:[];
    return [
        'enabled'=>!empty($integration['enabled']),
        'username'=>trim((string)($config['username']??'')),
        'password'=>(string)($integration['secret']??''),
        'daily_cap'=>max(1,min(25,(int)adm_setting('prospector_verifalia_daily_cap',20))),
        'has_credentials'=>trim((string)($config['username']??''))!=='' && (string)($integration['secret']??'')!=='',
    ];
}

function adm_prospector_verifalia_save(bool $enabled,string $username,string $password,int $dailyCap): void
{
    $previous=adm_prospector_verifalia_config();
    $username=trim($username);
    $password=trim($password);
    if($username==='' && $password==='') $username=$previous['username'];
    if($enabled && ($username==='' || ($password==='' && $previous['password']===''))){
        throw new InvalidArgumentException('Informe o usuário de API e a senha do usuário Verifalia.');
    }
    if($username==='' || mb_strlen($username)>160 || preg_match('/[\r\n]/',$username)){
        throw new InvalidArgumentException('Usuário Verifalia inválido.');
    }
    if($password!=='' && (strlen($password)>500 || preg_match('/[\r\n]/',$password))){
        throw new InvalidArgumentException('Credencial Verifalia inválida.');
    }
    $dailyCap=max(1,min(25,$dailyCap));
    adm_save_integration('prospector_verifalia','Validação Verifalia do Prospector',
        $enabled,['username'=>$username,'quality'=>'Standard','free_credits_only'=>true],
        $password!==''?$password:null);
    adm_set_setting('prospector_verifalia_daily_cap',$dailyCap,'int');
    adm_audit('prospector_verifalia_settings','integration','prospector_verifalia',[
        'enabled'=>$enabled,'daily_cap'=>$dailyCap,'credentials_changed'=>$password!=='',
        'credit_pack_spend_allowed'=>false
    ]);
}

/** Fixed HTTPS endpoints; never accept a URL or host from a lead or browser. */
function adm_prospector_verifalia_http(string $method,string $resource,?array $payload=null): array
{
    $cfg=adm_prospector_verifalia_config();
    if(!$cfg['has_credentials'] || !function_exists('curl_init')){
        return ['http'=>0,'body'=>null,'reason'=>'not_configured'];
    }
    if(!preg_match('~^/(?:credits/balance|email-validations(?:/[a-f0-9-]{36})?)$~i',$resource)){
        throw new InvalidArgumentException('Recurso Verifalia não permitido.');
    }
    if(!in_array($method,['GET','POST'],true))throw new InvalidArgumentException('Método de API inválido.');
    $url='https://api.verifalia.com/v2.7'.$resource;
    if($method==='POST')$url.='?waitTime=0';
    $ch=curl_init($url);
    $options=[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>5,
        CURLOPT_TIMEOUT=>19,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,
        CURLOPT_USERPWD=>$cfg['username'].':'.$cfg['password'],
        CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json'],
        CURLOPT_ENCODING=>'',
    ];
    if($method==='POST'){
        $options[CURLOPT_POST]=true;
        $options[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_THROW_ON_ERROR);
    }
    curl_setopt_array($ch,$options);
    $raw=curl_exec($ch);
    $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded=is_string($raw)&&strlen($raw)<100000?json_decode($raw,true):null;
    return ['http'=>$http,'body'=>is_array($decoded)?$decoded:null,
        'reason'=>$raw===false?'provider_unavailable':''];
}

/** Only explicitly successful, matching, non-role, non-disposable addresses are confirmed. */
function adm_prospector_verifalia_classify(string $email,array $job): array
{
    $email=adm_prospector_email_normalize($email);
    $entry=$job['entries']['data'][0]??null;
    $overview=$job['overview']??null;
    if(!is_array($entry) || !is_array($overview)
       || (int)($entry['index']??-1)!==0
       || adm_prospector_email_normalize((string)($entry['inputData']??''))!==$email
       || (isset($entry['emailAddress']) && adm_prospector_email_normalize((string)$entry['emailAddress'])!==$email)){
        return ['status'=>'review','reason'=>'verifalia_invalid_response'];
    }
    $status=(string)($entry['status']??'');
    $classification=(string)($entry['classification']??'');
    $role=!empty($entry['isRoleAccount']);
    $disposable=!empty($entry['isDisposableEmailAddress']);
    if($status==='Success' && $classification==='Deliverable' && !$role && !$disposable){
        return ['status'=>'confirmed','reason'=>'verifalia_success'];
    }
    // Only indisputably hard-invalid outcomes get permanent suppression.
    $hard=['MailboxDoesNotExist','DomainDoesNotExist','DomainHasNullMx',
        'AtSignNotFound','InvalidCharacterInSequence','DomainIsMisconfigured'];
    if($classification==='Undeliverable' && in_array($status,$hard,true)){
        return ['status'=>'invalid','reason'=>'verifalia_hard_invalid'];
    }
    // Account-specific classification overrides cannot turn catch-all or
    // otherwise ambiguous status codes into independently confirmed mailboxes.
    return ['status'=>'review','reason'=>'verifalia_needs_review'];
}

function adm_prospector_verifalia_balance(): array
{
    $response=adm_prospector_verifalia_http('GET','/credits/balance');
    if($response['http']!==200 || !is_array($response['body'])){
        return ['ok'=>false,'reason'=>'balance_unavailable','http'=>(int)$response['http']];
    }
    $body=$response['body'];
    if(!isset($body['freeCredits']) || !is_numeric($body['freeCredits'])){
        return ['ok'=>false,'reason'=>'no_free_credit_information'];
    }
    return [
        'ok'=>true,'free_credits'=>max(0,(float)$body['freeCredits']),
        'reset_in'=>preg_match('/^\d{2,3}:\d{2}:\d{2}$/',(string)($body['freeCreditsResetIn']??''))
            ?(string)$body['freeCreditsResetIn']:'',
        // Paid pack credits are intentionally never used by this connector.
        'packs_available'=>max(0,(float)($body['creditPacks']??0))
    ];
}

function adm_prospector_verifalia_check_balance_now(): array
{
    if(!adm_prospector_verifalia_config()['has_credentials'])return ['ok'=>false,'reason'=>'not_configured'];
    $balance=adm_prospector_verifalia_balance();
    if($balance['ok']){
        adm_set_setting('prospector_verifalia_last_balance',[
            'checked_at'=>gmdate('Y-m-d H:i:s').' UTC',
            'free_credits'=>$balance['free_credits'],
            'reset_in'=>$balance['reset_in'],
        ],'json');
    }
    return $balance;
}

function adm_prospector_verifalia_complete(string $email,array $job): array
{
    $result=adm_prospector_verifalia_classify($email,$job);
    if($result['reason']==='verifalia_invalid_response'){
        return ['processed'=>0,'reason'=>'invalid_response'];
    }
    $prev=adm_prospector_email_verification_row($email);
    if(in_array((string)($prev['status']??''),['invalid','blocked'],true)
      || ((string)($prev['status']??'')==='confirmed' && adm_prospector_email_confirmation_is_fresh($prev))
      || adm_prospector_suppression_is_active($email)){
        return ['processed'=>0,'reason'=>'already_decided'];
    }
    $leadId=(int)($prev['lead_id']??0);
    adm_prospector_email_store($email,$result['status'],$result['reason'],'verifalia',$leadId,
        'Standard; classificação independente');
    if($result['status']==='invalid' && function_exists('adm_prospector_suppress_email')){
        adm_prospector_suppress_email($email,'email_invalid','verifalia',$leadId,
            ['reason'=>$result['reason']]);
    }
    adm_audit('prospector_verifalia_validated','integration','prospector_verifalia',[
        'status'=>$result['status'],'free_only'=>true
    ]);
    return ['processed'=>1,'reason'=>$result['reason'],
        'confirmed'=>(int)($result['status']==='confirmed'),
        'invalid'=>(int)($result['status']==='invalid'),
        'review'=>(int)($result['status']==='review')];
}

/**
 * One job per address. 202 returns a durable job ID stored with its mailbox
 * verification row; subsequent Worker cycles only poll that job for free.
 * Never submits a second job while a pending one exists.
 */
function adm_prospector_verifalia_verify_now(string $email): array
{
    $email=adm_prospector_email_normalize($email);
    if(!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>190){
        return ['processed'=>0,'reason'=>'mailbox_blocked'];
    }
    $cfg=adm_prospector_verifalia_config();
    if(!$cfg['enabled'] || !$cfg['has_credentials'])return ['processed'=>0,'reason'=>'not_configured'];
    $db=adm_db();
    if((int)$db->query("SELECT GET_LOCK('cotativa_prospector_email_verification',0)")->fetchColumn()!==1){
        return ['processed'=>0,'reason'=>'verifier_busy'];
    }
    try{
        if(adm_prospector_suppression_is_active($email))return ['processed'=>0,'reason'=>'suppressed'];
        $prev=adm_prospector_email_verification_row($email);
        if(in_array((string)($prev['status']??''),['invalid','blocked'],true)
            || (($prev['status']??'')==='confirmed' && adm_prospector_email_confirmation_is_fresh($prev))){
            return ['processed'=>0,'reason'=>'already_decided'];
        }
        if(($prev['status']??'')==='review' && ($prev['source']??'')==='verifalia'){
            if(($prev['reason']??'')!=='verifalia_pending'){
                return ['processed'=>0,'reason'=>'already_decided'];
            }
            $evidence=(string)($prev['evidence']??'');
            if(!preg_match('/^job:([0-9a-f-]{36})$/i',$evidence,$match)){
                return ['processed'=>0,'reason'=>'invalid_response'];
            }
            $resp=adm_prospector_verifalia_http('GET','/email-validations/'.$match[1]);
            if($resp['http']===202)return ['processed'=>0,'reason'=>'verifalia_pending'];
            if($resp['http']!==200 || !is_array($resp['body'])){
                return ['processed'=>0,'reason'=>'verifalia_api_unavailable'];
            }
            return adm_prospector_verifalia_complete($email,$resp['body']);
        }

        $usage=(array)adm_setting('prospector_verifalia_usage',[]);
        $day=gmdate('Y-m-d');
        $used=(string)($usage['day']??'')===$day?(int)($usage['used']??0):0;
        if($used >= $cfg['daily_cap'])return ['processed'=>0,'reason'=>'daily_cap'];
        $balance=adm_prospector_verifalia_balance();
        if(!$balance['ok'])return ['processed'=>0,'reason'=>'balance_unavailable'];
        // Never spend paid packs when daily free credits are exhausted.
        if($balance['free_credits']<1.0)return ['processed'=>0,'reason'=>'verifalia_no_free_credits'];
        adm_set_setting('prospector_verifalia_last_balance',[
            'checked_at'=>gmdate('Y-m-d H:i:s').' UTC',
            'free_credits'=>$balance['free_credits'],'reset_in'=>$balance['reset_in'],
        ],'json');
        // Pre-reserve this daily request to avoid overspending under concurrent workers.
        adm_set_setting('prospector_verifalia_usage',['day'=>$day,'used'=>$used+1],'json');
        $resp=adm_prospector_verifalia_http('POST','/email-validations',[
            'entries'=>[['inputData'=>$email]],'quality'=>'Standard'
        ]);
        if($resp['http']===200 && is_array($resp['body'])){
            return adm_prospector_verifalia_complete($email,$resp['body']);
        }
        if($resp['http']===202 && is_array($resp['body'])){
            $id=(string)($resp['body']['overview']['id']??'');
            if(!preg_match('/^[0-9a-f-]{36}$/i',$id)){
                return ['processed'=>0,'reason'=>'invalid_response'];
            }
            adm_prospector_email_store($email,'review','verifalia_pending','verifalia',
                (int)($prev['lead_id']??0),'job:'.$id);
            return ['processed'=>0,'reason'=>'verifalia_pending'];
        }
        // 401/403, rate limits, timeout and 402 all fail closed.
        adm_log('PROSPECTOR_VERIFALIA_API_UNAVAILABLE',['http'=>(int)$resp['http']]);
        return ['processed'=>0,'reason'=>'verifalia_api_unavailable'];
    }finally{
        $db->query("SELECT RELEASE_LOCK('cotativa_prospector_email_verification')");
    }
}

/** Use the selected provider, no automatic paid/other-service fallback. */
function adm_prospector_email_verify_selected(string $email): array
{
    if(adm_prospector_verifalia_config()['enabled']){
        return adm_prospector_verifalia_verify_now($email);
    }
    return adm_prospector_email_verify_now($email);
}
