<?php

declare(strict_types=1);

/**
 * Cotativa WhatsApp Center v1.
 *
 * Foundation for WhatsApp Business App + Cloud API coexistence.
 * Outbound automation is intentionally disabled in this release.
 */

function adm_whatsapp_default_account(): array
{
    return [
        'id'=>0,
        'company_key'=>'cotativa',
        'provider'=>'meta_cloud',
        'mode'=>'coexistence',
        'status'=>'disconnected',
        'graph_version'=>'v26.0',
        'app_id'=>'',
        'waba_id'=>'',
        'phone_number_id'=>'',
        'display_phone'=>'',
        'business_name'=>'Cotativa',
        'access_token'=>'',
        'app_secret'=>'',
        'verify_token'=>'',
        'config'=>[],
        'last_webhook_at'=>null,
        'last_error'=>null,
        'created_at'=>null,
        'updated_at'=>null,
    ];
}

function adm_whatsapp_account(): array
{
    $empty=adm_whatsapp_default_account();
    if(!adm_table_exists('whatsapp_accounts')) return $empty;
    try{
        $st=adm_db()->prepare("SELECT * FROM whatsapp_accounts WHERE company_key='cotativa' LIMIT 1");
        $st->execute();
        $row=$st->fetch();
        if(!$row) return $empty;
        $row['access_token']=adm_decrypt((string)($row['access_token_enc']??''));
        $row['app_secret']=adm_decrypt((string)($row['app_secret_enc']??''));
        $row['verify_token']=adm_decrypt((string)($row['verify_token_enc']??''));
        $row['config']=json_decode((string)($row['config_json']??'{}'),true)?:[];
        return array_merge($empty,$row);
    }catch(Throwable $e){
        adm_log('WHATSAPP_ACCOUNT_LOAD_ERROR',['error'=>$e->getMessage()]);
        return $empty;
    }
}

function adm_whatsapp_webhook_url(): string
{
    return rtrim((string)adm_setting('site_url','https://cotativa.com'),'/').'/webhooks/whatsapp.php';
}

function adm_whatsapp_generate_verify_token(): string
{
    return 'cotativa_'.bin2hex(random_bytes(24));
}

function adm_whatsapp_save_account(array $input): array
{
    $current=adm_whatsapp_account();
    $graph=trim((string)($input['graph_version']??'v26.0'));
    if(!preg_match('/^v\d+\.\d+$/',$graph)) $graph='v26.0';

    $appId=trim((string)($input['app_id']??''));
    $wabaId=preg_replace('/\D+/','',(string)($input['waba_id']??''))??'';
    $phoneId=preg_replace('/\D+/','',(string)($input['phone_number_id']??''))??'';
    $displayPhone=trim((string)($input['display_phone']??''));
    $businessName=trim((string)($input['business_name']??'Cotativa'));
    $configId=trim((string)($input['config_id']??($current['config']['embedded_signup_config_id']??'')));
    if($businessName==='') $businessName='Cotativa';

    $accessToken=trim((string)($input['access_token']??''));
    if($accessToken==='') $accessToken=(string)($current['access_token']??'');
    $appSecret=trim((string)($input['app_secret']??''));
    if($appSecret==='') $appSecret=(string)($current['app_secret']??'');
    $verifyToken=trim((string)($input['verify_token']??''));
    if($verifyToken==='') $verifyToken=(string)($current['verify_token']??'');
    if($verifyToken==='') $verifyToken=adm_whatsapp_generate_verify_token();

    $configured=$appId!=='' && $wabaId!=='' && $phoneId!=='' && $accessToken!=='' && $appSecret!=='';
    $status=$configured ? ((string)($current['status']??'')==='active'?'active':'configured') : 'disconnected';

    $config=is_array($current['config']??null)?$current['config']:[];
    $config['automation_enabled']=false;
    $config['coexistence']=true;
    $config['human_pause_minutes']=max(15,(int)adm_setting('whatsapp_human_pause_minutes',120));
    $config['embedded_signup_config_id']=$configId;

    $sql="INSERT INTO whatsapp_accounts
        (company_key,provider,mode,status,graph_version,app_id,waba_id,phone_number_id,display_phone,business_name,
         access_token_enc,app_secret_enc,verify_token_enc,config_json,last_webhook_at,last_error,created_at,updated_at)
        VALUES('cotativa','meta_cloud','coexistence',?,?,?,?,?,?,?,?,?,?,?,NULL,NULL,NOW(),NOW())
        ON DUPLICATE KEY UPDATE
          provider=VALUES(provider),mode=VALUES(mode),status=VALUES(status),graph_version=VALUES(graph_version),
          app_id=VALUES(app_id),waba_id=VALUES(waba_id),phone_number_id=VALUES(phone_number_id),
          display_phone=VALUES(display_phone),business_name=VALUES(business_name),
          access_token_enc=VALUES(access_token_enc),app_secret_enc=VALUES(app_secret_enc),
          verify_token_enc=VALUES(verify_token_enc),config_json=VALUES(config_json),updated_at=NOW()";
    adm_db()->prepare($sql)->execute([
        $status,$graph,$appId,$wabaId,$phoneId,$displayPhone,$businessName,
        $accessToken!==''?adm_encrypt($accessToken):null,
        $appSecret!==''?adm_encrypt($appSecret):null,
        adm_encrypt($verifyToken),
        json_encode($config,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}'
    ]);

    adm_set_setting('whatsapp_automation_enabled',false,'bool');
    adm_set_setting('whatsapp_human_pause_minutes',$config['human_pause_minutes'],'int');
    adm_audit('whatsapp_account_saved','whatsapp','cotativa',[
        'configured'=>$configured,
        'mode'=>'coexistence',
        'phone_number_id'=>$phoneId,
        'waba_id'=>$wabaId,
        'automation_enabled'=>false,
    ]);
    adm_log('WHATSAPP_ACCOUNT_SAVED',[
        'configured'=>$configured,
        'mode'=>'coexistence',
        'phone_number_id'=>$phoneId,
        'automation_enabled'=>false,
    ]);
    return adm_whatsapp_account();
}

function adm_whatsapp_http_json(string $method,string $url,array $params=[],string $accessToken=''): array
{
    if(!function_exists('curl_init')) throw new RuntimeException('A extensão cURL não está disponível.');
    $method=strtoupper($method);
    $headers=['Accept: application/json'];
    if($accessToken!=='') $headers[]='Authorization: Bearer '.$accessToken;
    if($method==='GET' && $params){
        $url.=(str_contains($url,'?')?'&':'?').http_build_query($params);
    }
    $ch=curl_init($url);
    $opts=[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>10,
        CURLOPT_TIMEOUT=>45,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_HTTPHEADER=>$headers,
    ];
    if($method!=='GET'){
        $opts[CURLOPT_CUSTOMREQUEST]=$method;
        if($params){
            $opts[CURLOPT_POSTFIELDS]=json_encode($params,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            $opts[CURLOPT_HTTPHEADER]=array_merge($headers,['Content-Type: application/json']);
        }
    }
    curl_setopt_array($ch,$opts);
    $body=curl_exec($ch);
    $err=(string)curl_error($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    if($body===false) throw new RuntimeException('Falha de rede Meta: '.$err);
    $json=json_decode((string)$body,true);
    if(!is_array($json)) $json=[];
    if($code<200 || $code>=300 || isset($json['error'])){
        $msg=(string)($json['error']['message']??('HTTP '.$code));
        $type=(string)($json['error']['type']??'');
        throw new RuntimeException('Meta WhatsApp API: '.$msg.($type!==''?' · '.$type:''));
    }
    return $json;
}

function adm_whatsapp_graph(string $method,string $path,array $params=[]): array
{
    $account=adm_whatsapp_account();
    $token=(string)($account['access_token']??'');
    if($token==='') throw new RuntimeException('Access Token do WhatsApp ainda não foi configurado.');
    $version=(string)($account['graph_version']??'v26.0');
    if(!preg_match('/^v\d+\.\d+$/',$version)) $version='v26.0';
    return adm_whatsapp_http_json($method,'https://graph.facebook.com/'.$version.'/'.ltrim($path,'/'),$params,$token);
}

function adm_whatsapp_check_remote(): array
{
    $account=adm_whatsapp_account();
    $phoneId=trim((string)($account['phone_number_id']??''));
    if($phoneId==='') throw new RuntimeException('Informe o Phone Number ID antes de testar.');
    try{
        $data=adm_whatsapp_graph('GET',$phoneId,['fields'=>'id,display_phone_number,verified_name,is_on_biz_app,platform_type']);
        $display=trim((string)($data['display_phone_number']??''));
        $name=trim((string)($data['verified_name']??''));
        $config=is_array($account['config']??null)?$account['config']:[];
        $config['is_on_biz_app']=(bool)($data['is_on_biz_app']??false);
        $config['platform_type']=(string)($data['platform_type']??'');
        $config['coexistence_checked_at']=date('c');
        $config['automation_enabled']=false;
        adm_db()->prepare("UPDATE whatsapp_accounts SET status='configured',
            display_phone=COALESCE(NULLIF(?,''),display_phone),
            business_name=COALESCE(NULLIF(?,''),business_name),
            config_json=?,last_error=NULL,updated_at=NOW()
            WHERE company_key='cotativa'")->execute([
                $display,$name,json_encode($config,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}'
            ]);
        adm_audit('whatsapp_connection_checked','whatsapp','cotativa',[
            'phone_number_id'=>$phoneId,
            'ok'=>true,
            'is_on_biz_app'=>(bool)($data['is_on_biz_app']??false),
            'platform_type'=>(string)($data['platform_type']??'')
        ]);
        return [
            'ok'=>true,
            'display_phone'=>$display,
            'verified_name'=>$name,
            'id'=>(string)($data['id']??$phoneId),
            'is_on_biz_app'=>(bool)($data['is_on_biz_app']??false),
            'platform_type'=>(string)($data['platform_type']??''),
        ];
    }catch(Throwable $e){
        adm_db()->prepare("UPDATE whatsapp_accounts SET status='error',last_error=?,updated_at=NOW()
            WHERE company_key='cotativa'")->execute([mb_substr($e->getMessage(),0,2000)]);
        adm_log('WHATSAPP_CONNECTION_CHECK_ERROR',['error'=>$e->getMessage()]);
        throw $e;
    }
}

function adm_whatsapp_graph_url(string $version,string $path): string
{
    if(!preg_match('/^v\d+\.\d+$/',$version)) $version='v26.0';
    return 'https://graph.facebook.com/'.$version.'/'.ltrim($path,'/');
}

function adm_whatsapp_persist_config(array $config,array $extra=[]): void
{
    $json=json_encode($config,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}';
    $status=array_key_exists('status',$extra)?(string)$extra['status']:null;
    $error=array_key_exists('last_error',$extra)?$extra['last_error']:null;

    if($status!==null){
        adm_db()->prepare("UPDATE whatsapp_accounts SET config_json=?,status=?,last_error=?,updated_at=NOW()
            WHERE company_key='cotativa'")->execute([$json,$status,$error]);
    }elseif(array_key_exists('last_error',$extra)){
        adm_db()->prepare("UPDATE whatsapp_accounts SET config_json=?,last_error=?,updated_at=NOW()
            WHERE company_key='cotativa'")->execute([$json,$error]);
    }else{
        adm_db()->prepare("UPDATE whatsapp_accounts SET config_json=?,updated_at=NOW()
            WHERE company_key='cotativa'")->execute([$json]);
    }
}

function adm_whatsapp_discover_phone(string $wabaId,string $accessToken,string $phoneHint=''): array
{
    $account=adm_whatsapp_account();
    $version=(string)($account['graph_version']??'v26.0');
    $data=adm_whatsapp_http_json('GET',adm_whatsapp_graph_url($version,$wabaId.'/phone_numbers'),[
        'fields'=>'id,display_phone_number,verified_name,is_on_biz_app,platform_type,quality_rating',
        'limit'=>100,
    ],$accessToken);

    $rows=is_array($data['data']??null)?$data['data']:[];
    if(!$rows) throw new RuntimeException('A Meta não retornou nenhum número para o WABA concluído no onboarding.');

    $phoneHint=preg_replace('/\D+/','',$phoneHint)??'';
    $chosen=null;
    foreach($rows as $row){
        if(!is_array($row)) continue;
        if($phoneHint!=='' && (string)($row['id']??'')===$phoneHint){$chosen=$row;break;}
        if($chosen===null && !empty($row['is_on_biz_app'])) $chosen=$row;
    }
    if($chosen===null) $chosen=$rows[0];
    return is_array($chosen)?$chosen:[];
}

function adm_whatsapp_request_sync_type(string $syncType): array
{
    if(!in_array($syncType,['history','smb_app_state_sync'],true)){
        throw new InvalidArgumentException('Tipo de sincronização inválido.');
    }
    $account=adm_whatsapp_account();
    $phoneId=trim((string)($account['phone_number_id']??''));
    $token=(string)($account['access_token']??'');
    if($phoneId==='' || $token==='') throw new RuntimeException('Conta WhatsApp incompleta para sincronização.');

    $config=is_array($account['config']??null)?$account['config']:[];
    $sync=is_array($config['initial_sync']??null)?$config['initial_sync']:[];
    if(!empty($sync[$syncType]['requested_at'])){
        return ['ok'=>true,'already_requested'=>true,'sync_type'=>$syncType,'request_id'=>(string)($sync[$syncType]['request_id']??'')];
    }

    $version=(string)($account['graph_version']??'v26.0');
    try{
        $result=adm_whatsapp_http_json('POST',adm_whatsapp_graph_url($version,$phoneId.'/smb_app_data'),[
            'messaging_product'=>'whatsapp',
            'sync_type'=>$syncType,
        ],$token);
        $sync[$syncType]=[
            'requested_at'=>date('c'),
            'request_id'=>(string)($result['request_id']??''),
            'ok'=>true,
        ];
        $config['initial_sync']=$sync;
        adm_whatsapp_persist_config($config);
        adm_log('WHATSAPP_INITIAL_SYNC_REQUESTED',['sync_type'=>$syncType,'request_id'=>$sync[$syncType]['request_id']]);
        return ['ok'=>true,'already_requested'=>false,'sync_type'=>$syncType,'request_id'=>$sync[$syncType]['request_id']];
    }catch(Throwable $e){
        $sync[$syncType]=[
            'attempted_at'=>date('c'),
            'ok'=>false,
            'error'=>mb_substr($e->getMessage(),0,1000),
        ];
        $config['initial_sync']=$sync;
        adm_whatsapp_persist_config($config,['last_error'=>mb_substr($e->getMessage(),0,2000)]);
        adm_log('WHATSAPP_INITIAL_SYNC_ERROR',['sync_type'=>$syncType,'error'=>$e->getMessage()]);
        throw $e;
    }
}

function adm_whatsapp_finalize_coexistence(): array
{
    $account=adm_whatsapp_account();
    $wabaId=trim((string)($account['waba_id']??''));
    $phoneId=trim((string)($account['phone_number_id']??''));
    $token=(string)($account['access_token']??'');
    if($wabaId==='' || $phoneId==='' || $token===''){
        throw new RuntimeException('Onboarding incompleto: WABA, Phone Number ID ou token ausente.');
    }

    $version=(string)($account['graph_version']??'v26.0');
    $config=is_array($account['config']??null)?$account['config']:[];
    $result=['subscribed'=>false,'contacts'=>null,'history'=>null,'warnings'=>[]];

    try{
        // Meta requires the WABA app subscription first; callback override is applied only after that succeeds.
        $sub=adm_whatsapp_http_json('POST',adm_whatsapp_graph_url($version,$wabaId.'/subscribed_apps'),[],$token);
        $result['subscribed']=(bool)($sub['success']??true);

        $callback=adm_whatsapp_webhook_url();
        $verifyToken=(string)($account['verify_token']??'');
        if($verifyToken==='') throw new RuntimeException('Verify Token do webhook ausente.');

        $override=adm_whatsapp_http_json('POST',adm_whatsapp_graph_url($version,$wabaId.'/subscribed_apps'),[
            'override_callback_uri'=>$callback,
            'verify_token'=>$verifyToken,
        ],$token);
        $result['callback_override']=(bool)($override['success']??true);

        $config['waba_subscribed_at']=date('c');
        $config['webhook_override_at']=date('c');
        $config['webhook_callback']=$callback;
        adm_whatsapp_persist_config($config);
    }catch(Throwable $e){
        adm_log('WHATSAPP_WABA_SUBSCRIBE_ERROR',['waba_id'=>$wabaId,'error'=>$e->getMessage()]);
        throw new RuntimeException('A conta foi conectada, mas não consegui concluir o webhook do WABA: '.$e->getMessage());
    }

    foreach(['smb_app_state_sync'=>'contacts','history'=>'history'] as $syncType=>$label){
        try{
            $result[$label]=adm_whatsapp_request_sync_type($syncType);
        }catch(Throwable $e){
            $result['warnings'][]=$label.': '.$e->getMessage();
        }
    }

    $fresh=adm_whatsapp_account();
    $config=is_array($fresh['config']??null)?$fresh['config']:[];
    $config['embedded_signup_completed_at']=$config['embedded_signup_completed_at']??date('c');
    $config['coexistence_finalize_at']=date('c');
    adm_whatsapp_persist_config($config,['status'=>'configured','last_error'=>$result['warnings']?implode(' | ',$result['warnings']):null]);
    adm_audit('whatsapp_coexistence_finalized','whatsapp','cotativa',[
        'waba_id'=>$wabaId,'phone_number_id'=>$phoneId,'subscribed'=>$result['subscribed'],
        'sync_warnings'=>count($result['warnings'])
    ]);
    return $result;
}

function adm_whatsapp_complete_embedded_signup(string $code,string $wabaHint='',string $phoneHint=''): array
{
    $code=trim($code);
    $wabaHint=preg_replace('/\D+/','',$wabaHint)??'';
    $phoneHint=preg_replace('/\D+/','',$phoneHint)??'';
    if($code==='') throw new RuntimeException('A Meta não retornou o código de autorização.');

    $account=adm_whatsapp_account();
    $appId=trim((string)($account['app_id']??''));
    $appSecret=(string)($account['app_secret']??'');
    $configId=trim((string)($account['config']['embedded_signup_config_id']??''));
    $version=(string)($account['graph_version']??'v26.0');
    if($appId==='' || $appSecret==='' || $configId===''){
        throw new RuntimeException('Salve App ID, App Secret e Configuration ID antes de iniciar o Embedded Signup.');
    }

    $tokenResult=adm_whatsapp_http_json('GET',adm_whatsapp_graph_url($version,'oauth/access_token'),[
        'client_id'=>$appId,
        'client_secret'=>$appSecret,
        'code'=>$code,
    ]);
    $accessToken=trim((string)($tokenResult['access_token']??''));
    if($accessToken==='') throw new RuntimeException('A Meta não retornou um access token após o onboarding.');

    $wabaId=$wabaHint;
    if($wabaId===''){
        throw new RuntimeException('O Embedded Signup terminou sem informar o WABA ID. Reabra o fluxo e conclua novamente.');
    }

    $phone=adm_whatsapp_discover_phone($wabaId,$accessToken,$phoneHint);
    $phoneId=preg_replace('/\D+/','',(string)($phone['id']??''))??'';
    if($phoneId==='') throw new RuntimeException('Não foi possível descobrir o Phone Number ID do número conectado.');

    $saved=adm_whatsapp_save_account([
        'business_name'=>(string)($phone['verified_name']??$account['business_name']??'Cotativa'),
        'graph_version'=>$version,
        'app_id'=>$appId,
        'config_id'=>$configId,
        'waba_id'=>$wabaId,
        'phone_number_id'=>$phoneId,
        'display_phone'=>(string)($phone['display_phone_number']??''),
        'access_token'=>$accessToken,
        'app_secret'=>'',
        'verify_token'=>'',
    ]);

    $config=is_array($saved['config']??null)?$saved['config']:[];
    $config['embedded_signup_completed_at']=date('c');
    $config['is_on_biz_app']=(bool)($phone['is_on_biz_app']??false);
    $config['platform_type']=(string)($phone['platform_type']??'');
    $config['quality_rating']=(string)($phone['quality_rating']??'');
    adm_whatsapp_persist_config($config);

    $finalize=adm_whatsapp_finalize_coexistence();
    $fresh=adm_whatsapp_account();

    adm_log('WHATSAPP_EMBEDDED_SIGNUP_COMPLETED',[
        'waba_id'=>$wabaId,
        'phone_number_id'=>$phoneId,
        'is_on_biz_app'=>(bool)($phone['is_on_biz_app']??false),
        'sync_warnings'=>count($finalize['warnings']??[]),
    ]);

    return [
        'ok'=>true,
        'waba_id'=>$wabaId,
        'phone_number_id'=>$phoneId,
        'display_phone'=>(string)($fresh['display_phone']??''),
        'business_name'=>(string)($fresh['business_name']??'Cotativa'),
        'is_on_biz_app'=>(bool)($fresh['config']['is_on_biz_app']??false),
        'platform_type'=>(string)($fresh['config']['platform_type']??''),
        'finalize'=>$finalize,
    ];
}

function adm_whatsapp_verify_token_matches(string $provided): bool
{
    $expected=(string)(adm_whatsapp_account()['verify_token']??'');
    return $expected!=='' && $provided!=='' && hash_equals($expected,$provided);
}

function adm_whatsapp_signature_valid(string $rawBody,string $signature): bool
{
    $secret=(string)(adm_whatsapp_account()['app_secret']??'');
    if($secret==='' || $signature==='') return false;
    $expected='sha256='.hash_hmac('sha256',$rawBody,$secret);
    return hash_equals($expected,trim($signature));
}

function adm_whatsapp_phone_digits(string $value): string
{
    return preg_replace('/\D+/','',$value)??'';
}

function adm_whatsapp_match_prospector_lead(string $waId): ?int
{
    if(!adm_table_exists('prospector_leads')) return null;
    $needle=adm_whatsapp_phone_digits($waId);
    if($needle==='') return null;
    try{
        $rows=adm_db()->query("SELECT id,phone FROM prospector_leads WHERE phone IS NOT NULL AND phone<>'' ORDER BY id DESC LIMIT 1500")->fetchAll()?:[];
        foreach($rows as $row){
            $candidate=adm_whatsapp_phone_digits((string)($row['phone']??''));
            if($candidate==='') continue;
            if($candidate===$needle || (strlen($needle)>=10 && str_ends_with($candidate,substr($needle,-10))) || (strlen($candidate)>=10 && str_ends_with($needle,substr($candidate,-10)))){
                return (int)$row['id'];
            }
        }
    }catch(Throwable $e){
        adm_log('WHATSAPP_PROSPECTOR_MATCH_ERROR',['error'=>$e->getMessage()]);
    }
    return null;
}

function adm_whatsapp_upsert_contact(int $accountId,string $waId,string $profileName=''): int
{
    $waId=adm_whatsapp_phone_digits($waId);
    if($waId==='') throw new RuntimeException('Contato WhatsApp sem identificador.');
    $leadId=adm_whatsapp_match_prospector_lead($waId);
    $sql="INSERT INTO whatsapp_contacts(account_id,wa_id,phone_e164,profile_name,prospector_lead_id,last_seen_at,created_at,updated_at)
          VALUES(?,?,?,?,?,NOW(),NOW(),NOW())
          ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id),
            phone_e164=VALUES(phone_e164),
            profile_name=COALESCE(NULLIF(VALUES(profile_name),''),profile_name),
            prospector_lead_id=COALESCE(prospector_lead_id,VALUES(prospector_lead_id)),
            last_seen_at=NOW(),updated_at=NOW()";
    adm_db()->prepare($sql)->execute([$accountId,$waId,$waId,mb_substr($profileName,0,190),$leadId]);
    return (int)adm_db()->lastInsertId();
}

function adm_whatsapp_upsert_conversation(int $accountId,int $contactId): int
{
    $sql="INSERT INTO whatsapp_conversations(account_id,contact_id,status,unread_count,created_at,updated_at)
          VALUES(?,?,'open',0,NOW(),NOW())
          ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id),updated_at=NOW()";
    adm_db()->prepare($sql)->execute([$accountId,$contactId]);
    return (int)adm_db()->lastInsertId();
}

function adm_whatsapp_extract_body(array $message): string
{
    $type=(string)($message['type']??'unknown');
    if($type==='text') return trim((string)($message['text']['body']??''));
    if(in_array($type,['image','video','document'],true)){
        $caption=trim((string)($message[$type]['caption']??''));
        if($caption!=='') return $caption;
        if($type==='document' && !empty($message['document']['filename'])) return '[Documento] '.(string)$message['document']['filename'];
        return '['.ucfirst($type).']';
    }
    if($type==='audio') return '[Áudio]';
    if($type==='sticker') return '[Sticker]';
    if($type==='location') return '[Localização]';
    if($type==='contacts') return '[Contato]';
    if($type==='button') return trim((string)($message['button']['text']??'[Botão]'));
    if($type==='interactive'){
        $interactive=is_array($message['interactive']??null)?$message['interactive']:[];
        $kind=(string)($interactive['type']??'');
        if($kind==='button_reply') return trim((string)($interactive['button_reply']['title']??'[Resposta interativa]'));
        if($kind==='list_reply') return trim((string)($interactive['list_reply']['title']??'[Resposta interativa]'));
        return '[Interativo]';
    }
    return '['.($type!==''?ucfirst($type):'Mensagem').']';
}

function adm_whatsapp_event_account_id(array $value,string $entryId=''): int
{
    $phoneId=trim((string)($value['metadata']['phone_number_id']??''));
    if($phoneId!==''){
        $st=adm_db()->prepare('SELECT id FROM whatsapp_accounts WHERE phone_number_id=? LIMIT 1');
        $st->execute([$phoneId]);
        $id=(int)($st->fetchColumn()?:0);
        if($id>0) return $id;
    }

    $entryId=trim($entryId);
    if($entryId!==''){
        $st=adm_db()->prepare('SELECT id FROM whatsapp_accounts WHERE waba_id=? LIMIT 1');
        $st->execute([$entryId]);
        $id=(int)($st->fetchColumn()?:0);
        if($id>0) return $id;
    }

    $id=(int)(adm_whatsapp_account()['id']??0);
    if($id<=0) throw new RuntimeException('Conta WhatsApp não configurada.');
    return $id;
}

function adm_whatsapp_store_message(
    int $accountId,
    int $contactId,
    int $conversationId,
    string $messageId,
    string $direction,
    string $source,
    string $type,
    string $body,
    string $status,
    array $payload,
    string $happenedAt
): bool {
    if($messageId==='') $messageId='local_'.hash('sha256',json_encode($payload).$happenedAt);
    $sql="INSERT IGNORE INTO whatsapp_messages
        (account_id,contact_id,conversation_id,message_id,direction,source,type,body,status,payload_json,happened_at,created_at)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,NOW())";
    $st=adm_db()->prepare($sql);
    $st->execute([
        $accountId,$contactId,$conversationId,mb_substr($messageId,0,190),
        $direction,$source,mb_substr($type,0,60),$body,mb_substr($status,0,40),
        json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}',$happenedAt
    ]);
    return $st->rowCount()>0;
}

function adm_whatsapp_update_conversation(
    int $conversationId,
    string $direction,
    string $type,
    string $body,
    string $happenedAt,
    bool $human=false,
    bool $incrementUnread=false
): void {
    $pauseMinutes=max(15,(int)adm_setting('whatsapp_human_pause_minutes',120));
    $humanAt=$human?$happenedAt:null;
    $pauseUntil=$human?date('Y-m-d H:i:s',strtotime($happenedAt)+($pauseMinutes*60)):null;
    $sql="UPDATE whatsapp_conversations SET
          last_message_body=?,last_message_type=?,last_message_at=?,last_direction=?,
          human_last_at=COALESCE(?,human_last_at),
          automation_paused_until=COALESCE(?,automation_paused_until),
          unread_count=IF(?,unread_count+1,unread_count),
          updated_at=NOW()
          WHERE id=?";
    adm_db()->prepare($sql)->execute([
        mb_substr($body,0,65000),$type,$happenedAt,$direction,$humanAt,$pauseUntil,$incrementUnread?1:0,$conversationId
    ]);
}

function adm_whatsapp_handle_inbound_messages(int $accountId,array $value): int
{
    $messages=is_array($value['messages']??null)?$value['messages']:[];
    if(!$messages) return 0;
    $profiles=[];
    foreach((array)($value['contacts']??[]) as $contact){
        if(!is_array($contact)) continue;
        $wa=adm_whatsapp_phone_digits((string)($contact['wa_id']??''));
        if($wa!=='') $profiles[$wa]=trim((string)($contact['profile']['name']??''));
    }
    $count=0;
    foreach($messages as $message){
        if(!is_array($message)) continue;
        $waId=adm_whatsapp_phone_digits((string)($message['from']??''));
        if($waId==='') continue;
        $contactId=adm_whatsapp_upsert_contact($accountId,$waId,(string)($profiles[$waId]??''));
        $conversationId=adm_whatsapp_upsert_conversation($accountId,$contactId);
        $type=(string)($message['type']??'unknown');
        $body=adm_whatsapp_extract_body($message);
        $timestamp=(int)($message['timestamp']??time());
        $at=date('Y-m-d H:i:s',$timestamp>0?$timestamp:time());
        $inserted=adm_whatsapp_store_message(
            $accountId,$contactId,$conversationId,(string)($message['id']??''),
            'inbound','customer',$type,$body,'received',$message,$at
        );
        if($inserted){
            adm_whatsapp_update_conversation($conversationId,'inbound',$type,$body,$at,false,true);
            $count++;
        }
    }
    return $count;
}

function adm_whatsapp_handle_message_echoes(int $accountId,array $value): int
{
    $echoes=is_array($value['message_echoes']??null)?$value['message_echoes']:[];
    if(!$echoes) return 0;
    $count=0;
    foreach($echoes as $message){
        if(!is_array($message)) continue;
        $waId=adm_whatsapp_phone_digits((string)($message['to']??''));
        if($waId==='') continue;
        $contactId=adm_whatsapp_upsert_contact($accountId,$waId,'');
        $conversationId=adm_whatsapp_upsert_conversation($accountId,$contactId);
        $type=(string)($message['type']??'unknown');
        $body=adm_whatsapp_extract_body($message);
        $timestamp=(int)($message['timestamp']??time());
        $at=date('Y-m-d H:i:s',$timestamp>0?$timestamp:time());
        $inserted=adm_whatsapp_store_message(
            $accountId,$contactId,$conversationId,(string)($message['id']??''),
            'outbound','business_app',$type,$body,'sent',$message,$at
        );
        if($inserted){
            adm_whatsapp_update_conversation($conversationId,'outbound',$type,$body,$at,true,false);
            $count++;
        }
    }
    return $count;
}

function adm_whatsapp_handle_statuses(int $accountId,array $value): int
{
    $statuses=is_array($value['statuses']??null)?$value['statuses']:[];
    $count=0;
    foreach($statuses as $status){
        if(!is_array($status)) continue;
        $messageId=trim((string)($status['id']??''));
        $state=trim((string)($status['status']??''));
        if($messageId==='' || $state==='') continue;
        $st=adm_db()->prepare('UPDATE whatsapp_messages SET status=? WHERE account_id=? AND message_id=?');
        $st->execute([mb_substr($state,0,40),$accountId,$messageId]);
        $count+=$st->rowCount();
    }
    return $count;
}

function adm_whatsapp_recalculate_conversation(int $conversationId): void
{
    $st=adm_db()->prepare("SELECT direction,type,body,happened_at FROM whatsapp_messages
        WHERE conversation_id=? ORDER BY happened_at DESC,id DESC LIMIT 1");
    $st->execute([$conversationId]);
    $last=$st->fetch();
    if(!$last) return;

    $st=adm_db()->prepare("SELECT MAX(happened_at) FROM whatsapp_messages
        WHERE conversation_id=? AND direction='outbound' AND source='business_app'");
    $st->execute([$conversationId]);
    $humanLast=(string)($st->fetchColumn()?:'');
    $pauseUntil=null;
    if($humanLast!==''){
        $candidate=strtotime($humanLast)+(max(15,(int)adm_setting('whatsapp_human_pause_minutes',120))*60);
        if($candidate>time()) $pauseUntil=date('Y-m-d H:i:s',$candidate);
    }

    adm_db()->prepare("UPDATE whatsapp_conversations SET
        last_message_body=?,last_message_type=?,last_message_at=?,last_direction=?,
        human_last_at=NULLIF(?,''),automation_paused_until=?,updated_at=NOW()
        WHERE id=?")->execute([
            mb_substr((string)$last['body'],0,65000),(string)$last['type'],(string)$last['happened_at'],
            (string)$last['direction'],$humanLast,$pauseUntil,$conversationId
        ]);
}

function adm_whatsapp_handle_contact_sync(int $accountId,array $value): int
{
    $items=is_array($value['state_sync']??null)?$value['state_sync']:[];
    $count=0;
    foreach($items as $item){
        if(!is_array($item) || (string)($item['type']??'')!=='contact') continue;
        $contact=is_array($item['contact']??null)?$item['contact']:[];
        $phone=adm_whatsapp_phone_digits((string)($contact['phone_number']??''));
        if($phone==='') continue;
        $name=trim((string)($contact['full_name']??$contact['first_name']??''));
        adm_whatsapp_upsert_contact($accountId,$phone,$name);
        $count++;
    }
    return $count;
}

function adm_whatsapp_handle_history(int $accountId,array $value): int
{
    $chunks=is_array($value['history']??null)?$value['history']:[];
    $businessPhone=adm_whatsapp_phone_digits((string)($value['metadata']['display_phone_number']??''));
    $count=0;

    foreach($chunks as $chunk){
        if(!is_array($chunk) || !empty($chunk['errors'])) continue;
        foreach((array)($chunk['threads']??[]) as $thread){
            if(!is_array($thread)) continue;
            $waId=adm_whatsapp_phone_digits((string)($thread['id']??''));
            if($waId==='') continue;

            $contactId=adm_whatsapp_upsert_contact($accountId,$waId,'');
            $conversationId=adm_whatsapp_upsert_conversation($accountId,$contactId);

            $historyMessages=[];
            foreach((array)($thread['messages']??[]) as $message){
                if(is_array($message)) $historyMessages[]=['message'=>$message,'echo'=>false];
            }
            foreach((array)($thread['message_echoes']??[]) as $message){
                if(is_array($message)) $historyMessages[]=['message'=>$message,'echo'=>true];
            }

            foreach($historyMessages as $historyItem){
                $message=$historyItem['message'];
                $isEcho=(bool)$historyItem['echo'];
                $from=adm_whatsapp_phone_digits((string)($message['from']??''));
                $direction=$isEcho?'outbound':(($from===$waId)?'inbound':'outbound');
                if($businessPhone!=='' && $from===$businessPhone) $direction='outbound';
                $source=$direction==='outbound'?'business_app':'customer';
                $type=(string)($message['type']??'unknown');
                $body=adm_whatsapp_extract_body($message);
                $timestamp=(int)($message['timestamp']??time());
                $at=date('Y-m-d H:i:s',$timestamp>0?$timestamp:time());
                $status=trim((string)($message['history_context']['status']??($direction==='inbound'?'received':'sent')));

                if(adm_whatsapp_store_message(
                    $accountId,$contactId,$conversationId,(string)($message['id']??''),
                    $direction,$source,$type,$body,$status!==''?$status:'sent',$message,$at
                )) $count++;
            }
            adm_whatsapp_recalculate_conversation($conversationId);
        }
    }
    return $count;
}

function adm_whatsapp_handle_account_update(int $accountId,array $value): int
{
    $event=strtoupper(trim((string)($value['event']??'')));
    if($event==='') return 0;

    $status='configured';
    $error=null;
    if(in_array($event,['ACCOUNT_OFFBOARDED','PARTNER_REMOVED'],true)){
        $status='disconnected';
        $error='Coexistência desconectada pela Meta: '.$event;
    }elseif($event==='ACCOUNT_RECONNECTED'){
        $status='active';
    }

    adm_db()->prepare('UPDATE whatsapp_accounts SET status=?,last_error=?,updated_at=NOW() WHERE id=?')
        ->execute([$status,$error,$accountId]);
    adm_log('WHATSAPP_ACCOUNT_UPDATE',['account_id'=>$accountId,'event'=>$event,'status'=>$status]);
    return 1;
}

function adm_whatsapp_mark_conversation_read(int $conversationId): void
{
    if($conversationId<=0 || !adm_table_exists('whatsapp_conversations')) return;
    try{
        adm_db()->prepare('UPDATE whatsapp_conversations SET unread_count=0,updated_at=NOW() WHERE id=?')
            ->execute([$conversationId]);
    }catch(Throwable $e){
        adm_log('WHATSAPP_MARK_READ_ERROR',['conversation_id'=>$conversationId,'error'=>$e->getMessage()]);
    }
}

function adm_whatsapp_handle_webhook(array $payload): array
{
    if(!adm_table_exists('whatsapp_webhook_events')) throw new RuntimeException('Migração do WhatsApp ainda não foi aplicada.');
    if((string)($payload['object']??'')!=='whatsapp_business_account'){
        return ['ok'=>true,'ignored'=>true,'reason'=>'object'];
    }

    $processed=0;$duplicates=0;$errors=0;
    foreach((array)($payload['entry']??[]) as $entry){
        if(!is_array($entry)) continue;
        foreach((array)($entry['changes']??[]) as $change){
            if(!is_array($change)) continue;
            $field=(string)($change['field']??'unknown');
            $value=is_array($change['value']??null)?$change['value']:[];
            $eventPayload=['entry_id'=>(string)($entry['id']??''),'field'=>$field,'value'=>$value];
            $json=json_encode($eventPayload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}';
            $hash=hash('sha256',$json);

            $accountId=null;
            try{$accountId=adm_whatsapp_event_account_id($value,(string)($entry['id']??''));}catch(Throwable){$accountId=null;}

            $st=adm_db()->prepare("INSERT IGNORE INTO whatsapp_webhook_events
                (account_id,event_field,payload_hash,payload_json,processed,last_error,received_at)
                VALUES(?,?,?,?,0,NULL,NOW())");
            $st->execute([$accountId,$field,$hash,$json]);
            if($st->rowCount()===0){
                $dup=adm_db()->prepare('SELECT id,processed FROM whatsapp_webhook_events WHERE payload_hash=? LIMIT 1');
                $dup->execute([$hash]);
                $existing=$dup->fetch();
                if($existing && (int)$existing['processed']===1){$duplicates++;continue;}
                $eventId=(int)($existing['id']??0);
                if($eventId<=0){$duplicates++;continue;}
                adm_log('WHATSAPP_WEBHOOK_RETRY_RESUME',['event_id'=>$eventId,'field'=>$field]);
            }else{
                $eventId=(int)adm_db()->lastInsertId();
            }

            try{
                if(!$accountId) throw new RuntimeException('Nenhuma conta corresponde ao webhook recebido.');
                if($field==='messages'){
                    $processed+=adm_whatsapp_handle_inbound_messages($accountId,$value);
                    $processed+=adm_whatsapp_handle_statuses($accountId,$value);
                }elseif($field==='smb_message_echoes'){
                    $processed+=adm_whatsapp_handle_message_echoes($accountId,$value);
                }elseif($field==='smb_app_state_sync'){
                    $processed+=adm_whatsapp_handle_contact_sync($accountId,$value);
                }elseif($field==='history'){
                    $processed+=adm_whatsapp_handle_history($accountId,$value);
                }elseif($field==='account_update'){
                    $processed+=adm_whatsapp_handle_account_update($accountId,$value);
                }
                adm_db()->prepare('UPDATE whatsapp_webhook_events SET processed=1,last_error=NULL WHERE id=?')->execute([$eventId]);
                adm_db()->prepare("UPDATE whatsapp_accounts SET status='active',last_webhook_at=NOW(),last_error=NULL,updated_at=NOW() WHERE id=?")
                    ->execute([$accountId]);
            }catch(Throwable $e){
                $errors++;
                adm_db()->prepare('UPDATE whatsapp_webhook_events SET last_error=? WHERE id=?')->execute([mb_substr($e->getMessage(),0,2000),$eventId]);
                if($accountId){
                    adm_db()->prepare("UPDATE whatsapp_accounts SET last_error=?,updated_at=NOW() WHERE id=?")
                        ->execute([mb_substr($e->getMessage(),0,2000),$accountId]);
                }
                adm_log('WHATSAPP_WEBHOOK_PROCESS_ERROR',['field'=>$field,'event_id'=>$eventId,'error'=>$e->getMessage()]);
            }
        }
    }
    return ['ok'=>true,'processed'=>$processed,'duplicates'=>$duplicates,'errors'=>$errors];
}

function adm_whatsapp_recent_conversations(int $limit=80): array
{
    if(!adm_table_exists('whatsapp_conversations')) return [];
    $limit=max(1,min(200,$limit));
    $sql="SELECT c.*,ct.wa_id,ct.phone_e164,ct.profile_name,ct.prospector_lead_id,
                 pl.name prospector_name
          FROM whatsapp_conversations c
          JOIN whatsapp_contacts ct ON ct.id=c.contact_id
          LEFT JOIN prospector_leads pl ON pl.id=ct.prospector_lead_id
          ORDER BY COALESCE(c.last_message_at,c.updated_at) DESC,c.id DESC
          LIMIT ".$limit;
    try{return adm_db()->query($sql)->fetchAll()?:[];}catch(Throwable $e){adm_log('WHATSAPP_CONVERSATIONS_LOAD_ERROR',['error'=>$e->getMessage()]);return [];}
}

function adm_whatsapp_messages(int $conversationId,int $limit=160): array
{
    if($conversationId<=0 || !adm_table_exists('whatsapp_messages')) return [];
    $limit=max(1,min(300,$limit));
    $st=adm_db()->prepare("SELECT m.*,ct.profile_name,ct.wa_id
        FROM whatsapp_messages m
        JOIN whatsapp_contacts ct ON ct.id=m.contact_id
        WHERE m.conversation_id=?
        ORDER BY m.happened_at DESC,m.id DESC LIMIT ".$limit);
    $st->execute([$conversationId]);
    return array_reverse($st->fetchAll()?:[]);
}

function adm_whatsapp_contacts(int $limit=120): array
{
    if(!adm_table_exists('whatsapp_contacts')) return [];
    $limit=max(1,min(300,$limit));
    return adm_db()->query("SELECT ct.*,pl.name prospector_name
        FROM whatsapp_contacts ct
        LEFT JOIN prospector_leads pl ON pl.id=ct.prospector_lead_id
        ORDER BY COALESCE(ct.last_seen_at,ct.updated_at) DESC,ct.id DESC LIMIT ".$limit)->fetchAll()?:[];
}

function adm_whatsapp_webhook_events(int $limit=100): array
{
    if(!adm_table_exists('whatsapp_webhook_events')) return [];
    $limit=max(1,min(300,$limit));
    return adm_db()->query("SELECT id,event_field,processed,last_error,received_at
        FROM whatsapp_webhook_events ORDER BY id DESC LIMIT ".$limit)->fetchAll()?:[];
}

function adm_whatsapp_health(): array
{
    $a=adm_whatsapp_account();
    $counts=['contacts'=>0,'conversations'=>0,'messages'=>0,'unread'=>0];
    try{
        if(adm_table_exists('whatsapp_contacts')) $counts['contacts']=(int)(adm_db()->query('SELECT COUNT(*) FROM whatsapp_contacts')->fetchColumn()?:0);
        if(adm_table_exists('whatsapp_conversations')){
            $counts['conversations']=(int)(adm_db()->query('SELECT COUNT(*) FROM whatsapp_conversations')->fetchColumn()?:0);
            $counts['unread']=(int)(adm_db()->query('SELECT COALESCE(SUM(unread_count),0) FROM whatsapp_conversations')->fetchColumn()?:0);
        }
        if(adm_table_exists('whatsapp_messages')) $counts['messages']=(int)(adm_db()->query('SELECT COUNT(*) FROM whatsapp_messages')->fetchColumn()?:0);
    }catch(Throwable){}
    return [
        'status'=>(string)($a['status']??'disconnected'),
        'configured'=>((string)($a['phone_number_id']??'')!=='' && (string)($a['access_token']??'')!==''),
        'phone'=>(string)($a['display_phone']??''),
        'last_webhook'=>(string)($a['last_webhook_at']??''),
        'last_error'=>(string)($a['last_error']??''),
        'automation_enabled'=>false,
        'coexistence_confirmed'=>(bool)($a['config']['is_on_biz_app']??false),
        'platform_type'=>(string)($a['config']['platform_type']??''),
        'counts'=>$counts,
    ];
}

function adm_whatsapp_tab_url(string $tab,array $extra=[]): string
{
    return adm_url('whatsapp',array_merge(['tab'=>$tab],$extra));
}

function adm_view_whatsapp(): void
{
    $account=adm_whatsapp_account();
    $health=adm_whatsapp_health();
    $tab=(string)($_GET['tab']??'inbox');
    if(!in_array($tab,['inbox','contacts','settings','logs'],true)) $tab='inbox';
    $conversationId=max(0,(int)($_GET['conversation']??0));
    $conversations=adm_whatsapp_recent_conversations();
    $selected=null;
    foreach($conversations as $row){if((int)$row['id']===$conversationId){$selected=$row;break;}}
    if(!$selected && $conversationId===0 && $conversations) $selected=$conversations[0];
    if($selected) adm_whatsapp_mark_conversation_read((int)$selected['id']);
    $messages=$selected?adm_whatsapp_messages((int)$selected['id']):[];
    $status=(string)$health['status'];
    $tone=$status==='active'?'on':($status==='error'?'off':'pending');
    ?>
    <section class="panel">
      <div class="panel-head">
        <div><span class="eyebrow">WHATSAPP CENTER · COEXISTÊNCIA</span><h2>O celular continua no comando. O Admin ganha contexto.</h2></div>
        <span class="pill <?=$tone?>"><?=adm_e(strtoupper($status))?></span>
      </div>
      <p class="muted">Módulo independente para o número da Cotativa, integrado ao Prospector e preparado para WhatsApp Business App + Cloud API. Nesta etapa, nenhum envio automático é executado.</p>
      <div class="form-actions">
        <a class="btn <?=$tab==='inbox'?'primary':'ghost'?>" href="<?=adm_e(adm_whatsapp_tab_url('inbox'))?>">Caixa de Entrada</a>
        <a class="btn <?=$tab==='contacts'?'primary':'ghost'?>" href="<?=adm_e(adm_whatsapp_tab_url('contacts'))?>">Contatos</a>
        <a class="btn <?=$tab==='settings'?'primary':'ghost'?>" href="<?=adm_e(adm_whatsapp_tab_url('settings'))?>">Conexão Meta</a>
        <a class="btn <?=$tab==='logs'?'primary':'ghost'?>" href="<?=adm_e(adm_whatsapp_tab_url('logs'))?>">Saúde / Logs</a>
      </div>
    </section>

    <div class="command-kpis">
      <article class="<?=$status==='active'?'good':''?>"><span>Conexão</span><strong><?=adm_e($status==='active'?'ATIVA':($health['configured']?'PRONTA':'OFF'))?></strong><small><?=adm_e($health['phone']!==''?$health['phone']:'aguardando número')?></small></article>
      <article><span>Conversas</span><strong><?=number_format((int)$health['counts']['conversations'],0,',','.')?></strong><small><?=number_format((int)$health['counts']['unread'],0,',','.')?> não lidas</small></article>
      <article><span>Mensagens</span><strong><?=number_format((int)$health['counts']['messages'],0,',','.')?></strong><small>app + webhook</small></article>
      <article class="<?=$health['coexistence_confirmed']?'good':'warn'?>"><span>Coexistência</span><strong><?=$health['coexistence_confirmed']?'SIM':'PENDENTE'?></strong><small><?=adm_e($health['platform_type']?:'aguardando validação Meta')?></small></article>
      <article class="warn"><span>Envio automático</span><strong>OFF</strong><small>travado nesta release</small></article>
    </div>

    <?php if($tab==='inbox'): ?>
      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">INBOX</span><h2>Conversas sincronizadas</h2></div><span class="soft-tag"><?=count($conversations)?> recentes</span></div>
        <?php if(!$conversations): ?>
          <div class="empty-chart"><strong>Aguardando o primeiro webhook</strong><p>Configure a conexão Meta e o callback. As mensagens recebidas e as respostas enviadas pelo WhatsApp Business App aparecerão aqui.</p></div>
        <?php else: ?>
          <div class="table-wrap"><table class="data-table"><thead><tr><th>Contato</th><th>Última mensagem</th><th>Origem</th><th>Quando</th><th></th></tr></thead><tbody>
          <?php foreach($conversations as $c): $name=trim((string)$c['profile_name']); if($name==='')$name=(string)$c['phone_e164']; ?>
            <tr>
              <td><strong><?=adm_e($name)?></strong><small><?=adm_e((string)$c['phone_e164'])?><?=!empty($c['prospector_name'])?' · '.adm_e((string)$c['prospector_name']):''?></small></td>
              <td><?=adm_e(mb_strimwidth((string)($c['last_message_body']??''),0,95,'…'))?></td>
              <td><span class="pill <?=((string)$c['last_direction']==='inbound')?'pending':'on'?>"><?=adm_e((string)$c['last_direction']==='inbound'?'CLIENTE':'COTATIVA')?></span></td>
              <td><?=adm_e((string)($c['last_message_at']??'—'))?></td>
              <td><a class="row-action" href="<?=adm_e(adm_whatsapp_tab_url('inbox',['conversation'=>(int)$c['id']]))?>">Abrir</a></td>
            </tr>
          <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
      </section>

      <?php if($selected): ?>
      <section class="panel">
        <div class="panel-head">
          <div><span class="eyebrow">CONVERSA</span><h2><?=adm_e((string)($selected['profile_name']?:$selected['phone_e164']))?></h2><p class="muted"><?=adm_e((string)$selected['phone_e164'])?><?=!empty($selected['prospector_name'])?' · Lead: '.adm_e((string)$selected['prospector_name']):''?></p></div>
          <?php if(!empty($selected['prospector_lead_id'])):?><a class="btn ghost" href="<?=adm_e(adm_url('prospector-portfolio',['lead'=>(int)$selected['prospector_lead_id']]))?>">Abrir no Prospector</a><?php endif;?>
        </div>
        <?php if(!empty($selected['automation_paused_until']) && strtotime((string)$selected['automation_paused_until'])>time()):?><div class="flash success">Atividade humana detectada. Automações ficam bloqueadas até <?=adm_e((string)$selected['automation_paused_until'])?> — e o envio automático global continua desligado.</div><?php endif;?>
        <div class="prospector-timeline">
        <?php foreach($messages as $m): ?>
          <article class="timeline-event type-<?=adm_e((string)$m['direction'])?>">
            <i></i><div>
              <div><strong><?=adm_e((string)$m['direction']==='inbound'?'Cliente':((string)$m['source']==='business_app'?'Você · WhatsApp Business':'Cotativa API'))?></strong><time><?=adm_e((string)$m['happened_at'])?></time></div>
              <p><?=nl2br(adm_e((string)$m['body']))?></p>
              <small><?=adm_e(strtoupper((string)$m['type']))?> · <?=adm_e(strtoupper((string)$m['status']))?> · <?=adm_e(strtoupper((string)$m['source']))?></small>
            </div>
          </article>
        <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

    <?php elseif($tab==='contacts'): $contacts=adm_whatsapp_contacts(); ?>
      <section class="panel"><div class="panel-head"><div><span class="eyebrow">CONTATOS</span><h2>Agenda sincronizada</h2></div><span class="soft-tag"><?=count($contacts)?> contatos</span></div>
      <?php if($contacts):?><div class="table-wrap"><table class="data-table"><thead><tr><th>Nome</th><th>WhatsApp</th><th>Prospector</th><th>Última atividade</th></tr></thead><tbody>
      <?php foreach($contacts as $c):?><tr><td><strong><?=adm_e((string)($c['profile_name']?:'Sem nome'))?></strong></td><td><?=adm_e((string)$c['phone_e164'])?></td><td><?=!empty($c['prospector_lead_id'])?'<a class="row-action" href="'.adm_e(adm_url('prospector-portfolio',['lead'=>(int)$c['prospector_lead_id']])).'">'.adm_e((string)($c['prospector_name']?:'Lead #'.$c['prospector_lead_id'])).'</a>':'—'?></td><td><?=adm_e((string)($c['last_seen_at']??'—'))?></td></tr><?php endforeach;?>
      </tbody></table></div><?php else:?><div class="empty-chart"><strong>Nenhum contato sincronizado</strong><p>Os contatos surgirão conforme os webhooks forem recebidos.</p></div><?php endif;?></section>

    <?php elseif($tab==='settings'): ?>
      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">META · CLOUD API</span><h2>Conectar o número da Cotativa</h2></div><span class="pill pending">COEXISTÊNCIA</span></div>
        <div class="flash info">O número continua no WhatsApp Business App. Este formulário prepara a Cloud API e o webhook; não migra nem substitui seu aplicativo.</div>
        <form method="post">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="whatsapp_save_account">
          <div class="field-grid">
            <label><span>Nome da empresa</span><input name="business_name" value="<?=adm_e((string)$account['business_name'])?>"></label>
            <label><span>Graph API</span><input name="graph_version" value="<?=adm_e((string)$account['graph_version'])?>" placeholder="v26.0"></label>
            <label><span>Meta App ID</span><input name="app_id" value="<?=adm_e((string)$account['app_id'])?>" autocomplete="off"></label>
            <label><span>Embedded Signup Configuration ID</span><input name="config_id" value="<?=adm_e((string)($account['config']['embedded_signup_config_id']??''))?>" autocomplete="off" placeholder="Facebook Login for Business"></label>
            <label><span>WABA ID</span><input name="waba_id" value="<?=adm_e((string)$account['waba_id'])?>" inputmode="numeric"></label>
            <label><span>Phone Number ID</span><input name="phone_number_id" value="<?=adm_e((string)$account['phone_number_id'])?>" inputmode="numeric"></label>
            <label><span>Número exibido</span><input name="display_phone" value="<?=adm_e((string)$account['display_phone'])?>" placeholder="+55 ..."></label>
            <label><span>Access Token</span><input type="password" name="access_token" value="" placeholder="<?=!empty($account['access_token'])?'Já salvo — deixe vazio para manter':'Cole o token'?>" autocomplete="new-password"></label>
            <label><span>App Secret</span><input type="password" name="app_secret" value="" placeholder="<?=!empty($account['app_secret'])?'Já salvo — deixe vazio para manter':'Cole o App Secret'?>" autocomplete="new-password"></label>
          </div>
          <label><span>Verify Token do webhook</span><input name="verify_token" value="<?=adm_e((string)$account['verify_token'])?>" placeholder="Será gerado ao salvar"></label>
          <label><span>Callback URL</span><input value="<?=adm_e(adm_whatsapp_webhook_url())?>" readonly></label>
          <div class="form-actions"><button class="btn primary">Salvar conexão</button></div>
        </form>
        <?php
          $embeddedConfigId=trim((string)($account['config']['embedded_signup_config_id']??''));
          $embeddedReady=trim((string)$account['app_id'])!=='' && $embeddedConfigId!=='' && !empty($account['app_secret']);
        ?>
        <section class="panel" style="margin-top:16px">
          <div class="panel-head">
            <div><span class="eyebrow">EMBEDDED SIGNUP</span><h2>Conectar o WhatsApp Business sem migrar o número</h2></div>
            <span class="pill <?=$embeddedReady?'on':'pending'?>"><?=$embeddedReady?'PRONTO':'CONFIGURE'?></span>
          </div>
          <p class="muted">O botão abre o Embedded Signup v4 da Meta em modo <strong>WhatsApp Business App onboarding</strong>. A versão do fluxo é definida pela Configuration ID do Facebook Login for Business; o Admin envia apenas o seletor de coexistência. Ao concluir, troca o código no servidor, descobre WABA/número, assina webhooks e solicita a sincronização inicial de contatos e histórico.</p>
          <div class="form-actions">
            <button type="button" class="btn primary" id="cotativa-wa-embedded-signup" <?=$embeddedReady?'':'disabled'?>>Conectar com a Meta</button>
            <?php if($health['configured']):?>
              <form method="post" style="display:inline">
                <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                <input type="hidden" name="action" value="whatsapp_finalize_coexistence">
                <button class="btn ghost">Revalidar assinatura/sincronização</button>
              </form>
            <?php endif;?>
          </div>
          <div id="cotativa-wa-onboarding-status" class="muted" style="margin-top:10px"></div>
        </section>

        <?php if($embeddedReady):?>
        <script>
        (function(){
          const button=document.getElementById('cotativa-wa-embedded-signup');
          const status=document.getElementById('cotativa-wa-onboarding-status');
          const appId=<?=json_encode((string)$account['app_id'],JSON_UNESCAPED_SLASHES)?>;
          const configId=<?=json_encode($embeddedConfigId,JSON_UNESCAPED_SLASHES)?>;
          const csrf=<?=json_encode(adm_csrf(),JSON_UNESCAPED_SLASHES)?>;
          let signupData={waba_id:'',phone_number_id:''};
          let authCode='';
          let sdkReady=false;
          let submitting=false;

          function setStatus(message,isError){
            if(!status)return;
            status.textContent=message||'';
            status.style.fontWeight=message?'700':'';
            status.dataset.state=isError?'error':'ok';
          }

          async function finishIfReady(){
            if(submitting || !authCode || !signupData.waba_id) return;
            submitting=true;
            button.disabled=true;
            setStatus('Finalizando conexão segura com a Meta…',false);
            try{
              const response=await fetch('/admin/api/whatsapp-onboard.php',{
                method:'POST',
                credentials:'same-origin',
                headers:{'Content-Type':'application/json','Accept':'application/json'},
                body:JSON.stringify({
                  csrf,
                  code:authCode,
                  waba_id:signupData.waba_id,
                  phone_number_id:signupData.phone_number_id||''
                })
              });
              const data=await response.json().catch(()=>({ok:false,message:'Resposta inválida do servidor.'}));
              if(!response.ok || !data.ok) throw new Error(data.message||('HTTP '+response.status));
              const warning=(data.finalize&&Array.isArray(data.finalize.warnings)&&data.finalize.warnings.length)
                ?' Atenção: '+data.finalize.warnings.join(' | ')
                :'';
              setStatus('Conectado: '+(data.display_phone||data.phone_number_id)+'.'+warning,false);
              window.setTimeout(()=>window.location.href='<?=adm_e(adm_whatsapp_tab_url('settings'))?>',900);
            }catch(error){
              submitting=false;
              button.disabled=false;
              setStatus('Não foi possível concluir: '+(error&&error.message?error.message:String(error)),true);
            }
          }

          window.addEventListener('message',function(event){
            if(event.origin!=='https://www.facebook.com' && event.origin!=='https://web.facebook.com') return;
            let payload=event.data;
            if(typeof payload==='string'){
              try{payload=JSON.parse(payload);}catch(_){return;}
            }
            if(!payload || payload.type!=='WA_EMBEDDED_SIGNUP') return;
            if(payload.event==='FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING' || payload.event==='FINISH'){
              const data=payload.data||{};
              signupData.waba_id=String(data.waba_id||data.wabaId||'');
              signupData.phone_number_id=String(data.phone_number_id||data.phoneNumberId||'');
              setStatus('Meta autorizada. Finalizando no servidor…',false);
              finishIfReady();
            }else if(payload.event==='CANCEL'){
              setStatus('Fluxo cancelado antes da conclusão.',true);
            }else if(payload.event==='ERROR'){
              const data=payload.data||{};
              setStatus('A Meta informou um erro no onboarding'+(data.error_message?': '+data.error_message:'.'),true);
            }
          });

          window.fbAsyncInit=function(){
            FB.init({appId:appId,cookie:true,xfbml:false,version:'v26.0'});
            sdkReady=true;
            button.disabled=false;
          };

          if(!document.getElementById('facebook-jssdk')){
            const js=document.createElement('script');
            js.id='facebook-jssdk';
            js.async=true;
            js.defer=true;
            js.crossOrigin='anonymous';
            js.src='https://connect.facebook.net/pt_BR/sdk.js';
            js.onerror=function(){setStatus('Não consegui carregar o SDK oficial da Meta.',true);};
            document.head.appendChild(js);
          }

          button.addEventListener('click',function(){
            if(!sdkReady || typeof FB==='undefined'){
              setStatus('SDK da Meta ainda não está disponível. Recarregue a página.',true);
              return;
            }
            authCode='';
            signupData={waba_id:'',phone_number_id:''};
            setStatus('Abrindo o onboarding oficial da Meta…',false);
            FB.login(function(response){
              if(response && response.authResponse && response.authResponse.code){
                authCode=String(response.authResponse.code);
                finishIfReady();
              }else if(response && response.status && response.status!=='connected'){
                setStatus('A autorização da Meta não foi concluída.',true);
              }
            },{
              config_id:configId,
              auth_type:'rerequest',
              response_type:'code',
              override_default_response_type:true,
              extras:{
                setup:{},
                featureType:'whatsapp_business_app_onboarding'
              }
            });
          });
        })();
        </script>
        <?php endif;?>

        <?php if($health['configured']):?>
        <form method="post" class="form-actions" style="margin-top:12px">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="whatsapp_check_connection">
          <button class="btn ghost">Testar credenciais na Meta</button>
        </form>
        <?php endif;?>
        <p class="muted">Tokens e App Secret ficam criptografados com a chave já usada pelo Cotativa Admin. O envio automático permanece bloqueado independentemente da configuração.</p>
      </section>

    <?php else: $events=adm_whatsapp_webhook_events(); ?>
      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">SAÚDE / WEBHOOKS</span><h2>Observabilidade do WhatsApp</h2></div><span class="soft-tag">último webhook: <?=adm_e($health['last_webhook']?:'nunca')?></span></div>
        <?php if($health['last_error']!==''):?><div class="flash error"><?=adm_e($health['last_error'])?></div><?php endif;?>
        <div class="table-wrap"><table class="data-table"><thead><tr><th>ID</th><th>Campo</th><th>Processado</th><th>Recebido</th><th>Erro</th></tr></thead><tbody>
        <?php foreach($events as $e):?><tr><td>#<?=(int)$e['id']?></td><td><strong><?=adm_e((string)$e['event_field'])?></strong></td><td><span class="pill <?=((int)$e['processed']===1)?'on':'off'?>"><?=((int)$e['processed']===1)?'SIM':'NÃO'?></span></td><td><?=adm_e((string)$e['received_at'])?></td><td><?=adm_e((string)($e['last_error']?:'—'))?></td></tr><?php endforeach;?>
        <?php if(!$events):?><tr><td colspan="5">Nenhum evento recebido ainda.</td></tr><?php endif;?>
        </tbody></table></div>
      </section>
    <?php endif;
}
