<?php

declare(strict_types=1);

/**
 * Cotativa Google Business Foundation.
 *
 * v4.3.1: multiempresa, OAuth por empresa, descoberta de contas/localizações,
 * Quota Guard e retomada automática quando o acesso básico da API for liberado.
 */

function adm_gbp_oauth_integration(): array
{
    $i=adm_integration('google_business');
    $config=is_array($i['config']??null)?$i['config']:[];
    $secret=[];
    if(!empty($i['secret'])){
        $decoded=json_decode((string)$i['secret'],true);
        if(is_array($decoded)) $secret=$decoded;
    }
    return ['enabled'=>(bool)($i['enabled']??false),'config'=>$config,'secret'=>$secret];
}

function adm_gbp_oauth_credentials(): array
{
    $own=adm_gbp_oauth_integration();
    $clientId=trim((string)($own['config']['client_id']??''));
    $clientSecret=trim((string)($own['secret']['client_secret']??''));
    $source='google_business';

    if($clientId==='' || $clientSecret===''){
        $sc=adm_integration('search_console');
        $scConfig=is_array($sc['config']??null)?$sc['config']:[];
        $scSecret=[];
        if(!empty($sc['secret'])){
            $decoded=json_decode((string)$sc['secret'],true);
            if(is_array($decoded)) $scSecret=$decoded;
        }
        $fallbackId=trim((string)($scConfig['client_id']??''));
        $fallbackSecret=trim((string)($scSecret['client_secret']??''));
        if($fallbackId!=='' && $fallbackSecret!==''){
            $clientId=$fallbackId;
            $clientSecret=$fallbackSecret;
            $source='search_console';
        }
    }

    return [
        'configured'=>$clientId!=='' && $clientSecret!=='',
        'client_id'=>$clientId,
        'client_secret'=>$clientSecret,
        'source'=>$source,
    ];
}

function adm_gbp_save_oauth(string $clientId,string $clientSecret): void
{
    $existing=adm_gbp_oauth_integration();
    $secret=is_array($existing['secret']??null)?$existing['secret']:[];
    if(trim($clientSecret)!=='') $secret['client_secret']=trim($clientSecret);
    $clientId=trim($clientId);
    if($clientId==='') throw new RuntimeException('Informe o Client ID OAuth do Google.');
    if(empty($secret['client_secret'])) throw new RuntimeException('Informe o Client Secret OAuth do Google.');

    adm_save_integration(
        'google_business',
        'Google Business Profile',
        true,
        ['client_id'=>$clientId],
        json_encode($secret,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)
    );
}

function adm_gbp_callback_url(): string
{
    return rtrim((string)adm_setting('site_url','https://cotativa.com'),'/').'/admin/oauth/google-business.php';
}


function adm_gbp_popup_origin(): string
{
    $site=(string)adm_setting('site_url','https://cotativa.com');
    $parts=parse_url($site);
    $scheme=(string)($parts['scheme']??'https');
    $host=(string)($parts['host']??'cotativa.com');
    $port=isset($parts['port'])?':'.(int)$parts['port']:'';
    return $scheme.'://'.$host.$port;
}

function adm_gbp_quota_wait_key(int $companyId): string
{
    return 'gbp_quota_wait_until_'.$companyId;
}

function adm_gbp_quota_wait_until(int $companyId): int
{
    return max(0,(int)adm_setting(adm_gbp_quota_wait_key($companyId),0));
}

function adm_gbp_quota_waiting(int $companyId): bool
{
    return adm_gbp_quota_wait_until($companyId)>time();
}

function adm_gbp_quota_wait_label(int $companyId): string
{
    $until=adm_gbp_quota_wait_until($companyId);
    return $until>time() ? date('d/m/Y H:i',$until) : '';
}

function adm_gbp_quota_friendly_message(int $companyId): string
{
    $label=adm_gbp_quota_wait_label($companyId);
    return 'Acesso básico da Google Business Profile API ainda sem quota. A Cotativa pausou novas chamadas automaticamente'
        .($label!==''?' e fará uma nova verificação após '.$label:'')
        .'. O restante do sistema continua funcionando normalmente.';
}

function adm_gbp_mark_quota_wait(int $companyId,string $technicalMessage): void
{
    $conn=adm_gbp_connection($companyId);
    $hadSuccessfulSync=trim((string)($conn['last_sync_at']??''))!=='';
    $hours=$hadSuccessfulSync
        ? 1
        : max(1,min(72,(int)adm_setting('gbp_quota_retry_hours',12)));
    $until=time()+($hours*3600);
    $friendly='Aguardando liberação de quota da Google Business Profile API. Próxima verificação automática após '.date('d/m/Y H:i',$until).'.';

    adm_set_setting(adm_gbp_quota_wait_key($companyId),$until,'int');
    adm_set_setting('gbp_quota_last_detected_'.$companyId,adm_now());
    adm_db()->prepare("UPDATE gbp_connections SET status='waiting_quota',last_error=?,updated_at=NOW() WHERE company_id=?")
        ->execute([$friendly,$companyId]);
    adm_log('GBP_QUOTA_WAIT',[
        'company_id'=>$companyId,
        'retry_at'=>date('Y-m-d H:i:s',$until),
        'successful_sync_before'=>$hadSuccessfulSync,
        'technical_error'=>mb_substr($technicalMessage,0,900),
    ]);
}

function adm_gbp_clear_quota_wait(int $companyId): void
{
    adm_set_setting(adm_gbp_quota_wait_key($companyId),0,'int');
    adm_db()->prepare("UPDATE gbp_connections SET status='connected',last_error=NULL,updated_at=NOW() WHERE company_id=?")
        ->execute([$companyId]);
}

function adm_gbp_quota_guard(int $companyId): void
{
    $conn=adm_gbp_connection($companyId);
    if((string)($conn['status']??'')==='waiting_quota' && adm_gbp_quota_waiting($companyId)){
        throw new RuntimeException(adm_gbp_quota_friendly_message($companyId));
    }
}

function adm_gbp_is_quota_error(int $httpCode,array $json,string $message): bool
{
    $raw=strtolower($message.' '.json_encode($json,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    if($httpCode===429) return true;
    if(!in_array($httpCode,[403,429],true)) return false;
    return str_contains($raw,'quota')
        || str_contains($raw,'resource_exhausted')
        || str_contains($raw,'rate limit')
        || str_contains($raw,'requests per minute');
}

function adm_gbp_quota_maintenance(): array
{
    $summary=['checked'=>0,'resumed'=>0,'waiting'=>0,'errors'=>0];
    if(!(bool)adm_setting('gbp_quota_auto_probe',true) || !adm_table_exists('gbp_connections')) return $summary;

    $rows=adm_db()->query("SELECT company_id FROM gbp_connections WHERE status='waiting_quota' ORDER BY company_id")->fetchAll()?:[];
    foreach($rows as $row){
        $companyId=(int)($row['company_id']??0);
        if($companyId<=0) continue;
        if(adm_gbp_quota_waiting($companyId)){
            $summary['waiting']++;
            continue;
        }

        $conn=adm_gbp_connection($companyId);
        if(empty($conn['secret']['refresh_token'])){
            $summary['errors']++;
            continue;
        }

        $summary['checked']++;
        try{
            adm_gbp_sync($companyId);
            $summary['resumed']++;
            adm_log('GBP_QUOTA_RESUMED',['company_id'=>$companyId]);
        }catch(Throwable $e){
            $summary['errors']++;
            if(adm_gbp_quota_wait_until($companyId)<=time()){
                adm_set_setting(adm_gbp_quota_wait_key($companyId),time()+3600,'int');
            }
            adm_log('GBP_QUOTA_PROBE_ERROR',['company_id'=>$companyId,'error'=>$e->getMessage()]);
        }
    }
    return $summary;
}

function adm_gbp_store_oauth_token(int $companyId,array $token): void
{
    $existing=adm_gbp_connection($companyId);
    $oldSecret=is_array($existing['secret']??null)?$existing['secret']:[];
    $refresh=(string)($token['refresh_token']??($oldSecret['refresh_token']??''));
    if($refresh==='') throw new RuntimeException('O Google não retornou refresh_token. Remova o acesso anterior do app na Conta Google e autorize novamente.');

    $secret=[
        'access_token'=>(string)($token['access_token']??''),
        'refresh_token'=>$refresh,
        'expires_at'=>time()+(int)($token['expires_in']??3600)-60,
        'token_type'=>(string)($token['token_type']??'Bearer'),
    ];
    adm_gbp_save_connection(
        $companyId,
        $secret,
        'connected',
        (string)($token['scope']??'https://www.googleapis.com/auth/business.manage'),
        null
    );

    try{
        adm_gbp_sync($companyId);
    }catch(Throwable $e){
        adm_db()->prepare('UPDATE gbp_connections SET last_error=?,updated_at=NOW() WHERE company_id=?')
            ->execute([mb_substr($e->getMessage(),0,1000),$companyId]);
        adm_log('GBP_INITIAL_SYNC_ERROR',['company_id'=>$companyId,'error'=>$e->getMessage()]);
    }
}

function adm_gbp_oauth_popup_exchange(int $companyId,string $code,string $origin): void
{
    if(!adm_gbp_company($companyId)) throw new RuntimeException('Empresa inválida.');
    if(trim($code)==='') throw new RuntimeException('O Google não retornou o código de autorização.');

    $expected=adm_gbp_popup_origin();
    if($origin==='' || !hash_equals($expected,$origin)) throw new RuntimeException('Origem OAuth inválida.');

    $cred=adm_gbp_oauth_credentials();
    if(!$cred['configured']) throw new RuntimeException('Credenciais OAuth não configuradas.');

    $token=adm_gbp_token_post([
        'code'=>$code,
        'client_id'=>$cred['client_id'],
        'client_secret'=>$cred['client_secret'],
        'redirect_uri'=>$expected,
        'grant_type'=>'authorization_code',
    ]);

    adm_gbp_store_oauth_token($companyId,$token);
}

function adm_gbp_companies(): array
{
    if(!adm_table_exists('gbp_companies')) return [];
    return adm_db()->query("SELECT * FROM gbp_companies WHERE active=1 ORDER BY name,id")->fetchAll() ?: [];
}

function adm_gbp_company(int $companyId): ?array
{
    if($companyId<=0 || !adm_table_exists('gbp_companies')) return null;
    $st=adm_db()->prepare('SELECT * FROM gbp_companies WHERE id=? LIMIT 1');
    $st->execute([$companyId]);
    $row=$st->fetch();
    return $row?:null;
}

function adm_gbp_company_create(string $name,string $mode='COTATIVA_MANAGED'): int
{
    $name=trim($name);
    if($name==='') throw new RuntimeException('Informe o nome da empresa.');
    if(!in_array($mode,['COTATIVA_MANAGED','CLIENT_OWNED'],true)) $mode='COTATIVA_MANAGED';

    $base=strtolower($name);
    if(function_exists('iconv')){
        $x=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$base);
        if(is_string($x) && $x!=='') $base=$x;
    }
    $base=trim((string)preg_replace('/[^a-z0-9]+/','-',$base),'-');
    if($base==='') $base='empresa';
    $slug=$base;
    $n=2;
    while(true){
        $st=adm_db()->prepare('SELECT COUNT(*) FROM gbp_companies WHERE slug=?');
        $st->execute([$slug]);
        if((int)$st->fetchColumn()===0) break;
        $slug=$base.'-'.$n++;
    }

    adm_db()->prepare("INSERT INTO gbp_companies(name,slug,connection_mode,active,created_at,updated_at) VALUES(?,?,?,1,NOW(),NOW())")
        ->execute([$name,$slug,$mode]);
    return (int)adm_db()->lastInsertId();
}

function adm_gbp_connection(int $companyId): array
{
    $empty=[
        'company_id'=>$companyId,
        'status'=>'disconnected',
        'secret'=>[],
        'scopes'=>'',
        'connected_at'=>null,
        'access_token_expires_at'=>null,
        'last_sync_at'=>null,
        'last_error'=>null,
    ];
    if($companyId<=0 || !adm_table_exists('gbp_connections')) return $empty;

    $st=adm_db()->prepare('SELECT * FROM gbp_connections WHERE company_id=? LIMIT 1');
    $st->execute([$companyId]);
    $row=$st->fetch();
    if(!$row) return $empty;

    $secret=[];
    if(!empty($row['secret_enc'])){
        $decoded=json_decode(adm_decrypt((string)$row['secret_enc']),true);
        if(is_array($decoded)) $secret=$decoded;
    }
    $row['secret']=$secret;
    return array_merge($empty,$row);
}

function adm_gbp_save_connection(int $companyId,array $secret,string $status='connected',string $scopes='',?string $error=null): void
{
    $expiresAt=null;
    if(!empty($secret['expires_at']) && (int)$secret['expires_at']>0) $expiresAt=date('Y-m-d H:i:s',(int)$secret['expires_at']);
    $enc=adm_encrypt((string)json_encode($secret,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));

    $sql="INSERT INTO gbp_connections(company_id,status,secret_enc,scopes,connected_at,access_token_expires_at,last_error,created_at,updated_at)
          VALUES(?,?,?,?,NOW(),?,?,NOW(),NOW())
          ON DUPLICATE KEY UPDATE
            status=VALUES(status),
            secret_enc=VALUES(secret_enc),
            scopes=VALUES(scopes),
            connected_at=COALESCE(connected_at,VALUES(connected_at)),
            access_token_expires_at=VALUES(access_token_expires_at),
            last_error=VALUES(last_error),
            updated_at=NOW()";
    adm_db()->prepare($sql)->execute([$companyId,$status,$enc,$scopes,$expiresAt,$error]);
}

function adm_gbp_token_post(array $params): array
{
    if(!function_exists('curl_init')) throw new RuntimeException('A extensão cURL não está disponível.');
    $ch=curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>http_build_query($params),
        CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT=>8,
        CURLOPT_TIMEOUT=>30,
        CURLOPT_SSL_VERIFYPEER=>true,
    ]);
    $body=curl_exec($ch);
    $error=(string)curl_error($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);

    if($body===false || $body==='') throw new RuntimeException('Falha no OAuth Google'.($error!==''?': '.$error:'.'));
    $json=json_decode((string)$body,true);
    if(!is_array($json)) $json=[];
    if($code<200 || $code>=300){
        $message=(string)($json['error_description']??$json['error']??('HTTP '.$code));
        throw new RuntimeException('OAuth Google: '.$message);
    }
    return $json;
}

function adm_gbp_auth_url(int $companyId): string
{
    $company=adm_gbp_company($companyId);
    if(!$company) throw new RuntimeException('Empresa inválida.');
    $cred=adm_gbp_oauth_credentials();
    if(!$cred['configured']) throw new RuntimeException('Configure o OAuth do Google Business primeiro.');

    $state=bin2hex(random_bytes(24));
    $_SESSION['gbp_oauth_state']=[
        'state'=>$state,
        'company_id'=>$companyId,
        'created_at'=>time(),
    ];

    return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
        'client_id'=>$cred['client_id'],
        'redirect_uri'=>adm_gbp_callback_url(),
        'response_type'=>'code',
        'scope'=>'https://www.googleapis.com/auth/business.manage',
        'access_type'=>'offline',
        'prompt'=>'consent',
        'include_granted_scopes'=>'true',
        'state'=>$state,
    ]);
}

function adm_gbp_oauth_callback(string $code,string $state): int
{
    $session=$_SESSION['gbp_oauth_state']??null;
    if(!is_array($session) || empty($session['state']) || !hash_equals((string)$session['state'],$state)){
        throw new RuntimeException('Estado OAuth inválido.');
    }
    unset($_SESSION['gbp_oauth_state']);
    if((int)($session['created_at']??0)<time()-900) throw new RuntimeException('A autorização expirou. Inicie a conexão novamente.');

    $companyId=(int)($session['company_id']??0);
    if(!adm_gbp_company($companyId)) throw new RuntimeException('Empresa da autorização não encontrada.');
    if(trim($code)==='') throw new RuntimeException('O Google não retornou o código de autorização.');

    $cred=adm_gbp_oauth_credentials();
    if(!$cred['configured']) throw new RuntimeException('Credenciais OAuth não configuradas.');

    $token=adm_gbp_token_post([
        'code'=>$code,
        'client_id'=>$cred['client_id'],
        'client_secret'=>$cred['client_secret'],
        'redirect_uri'=>adm_gbp_callback_url(),
        'grant_type'=>'authorization_code',
    ]);

    adm_gbp_store_oauth_token($companyId,$token);

    return $companyId;
}

function adm_gbp_access_token(int $companyId): string
{
    $conn=adm_gbp_connection($companyId);
    $secret=is_array($conn['secret']??null)?$conn['secret']:[];
    if(!empty($secret['access_token']) && (int)($secret['expires_at']??0)>time()+60) return (string)$secret['access_token'];
    if(empty($secret['refresh_token'])) throw new RuntimeException('Esta empresa ainda não está conectada ao Google Business.');

    $cred=adm_gbp_oauth_credentials();
    if(!$cred['configured']) throw new RuntimeException('Credenciais OAuth do Google Business não configuradas.');

    $token=adm_gbp_token_post([
        'client_id'=>$cred['client_id'],
        'client_secret'=>$cred['client_secret'],
        'refresh_token'=>(string)$secret['refresh_token'],
        'grant_type'=>'refresh_token',
    ]);
    $secret['access_token']=(string)($token['access_token']??'');
    $secret['expires_at']=time()+(int)($token['expires_in']??3600)-60;
    if(!empty($token['token_type'])) $secret['token_type']=(string)$token['token_type'];

    adm_gbp_save_connection($companyId,$secret,'connected',(string)($conn['scopes']??''),null);
    return (string)$secret['access_token'];
}

function adm_gbp_request(int $companyId,string $method,string $url,?array $payload=null): array
{
    if(!function_exists('curl_init')) throw new RuntimeException('A extensão cURL não está disponível.');
    adm_gbp_quota_guard($companyId);
    $token=adm_gbp_access_token($companyId);
    $headers=['Authorization: Bearer '.$token,'Accept: application/json'];
    $opts=[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CUSTOMREQUEST=>strtoupper($method),
        CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_CONNECTTIMEOUT=>8,
        CURLOPT_TIMEOUT=>35,
        CURLOPT_SSL_VERIFYPEER=>true,
    ];
    if($payload!==null){
        $headers[]='Content-Type: application/json';
        $opts[CURLOPT_HTTPHEADER]=$headers;
        $opts[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }

    $ch=curl_init($url);
    curl_setopt_array($ch,$opts);
    $body=curl_exec($ch);
    $error=(string)curl_error($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);

    if($body===false) throw new RuntimeException('Falha ao acessar Google Business'.($error!==''?': '.$error:'.'));
    $json=$body!==''?json_decode((string)$body,true):[];
    if(!is_array($json)) $json=[];
    if($code<200 || $code>=300){
        $message=(string)($json['error']['message']??$json['error_description']??('HTTP '.$code));
        if(adm_gbp_is_quota_error($code,$json,$message)){
            adm_gbp_mark_quota_wait($companyId,$message);
            throw new RuntimeException(adm_gbp_quota_friendly_message($companyId));
        }
        if($code===403) $message.=' · Verifique se o projeto tem acesso às APIs do Google Business Profile.';
        throw new RuntimeException('Google Business: '.$message);
    }
    return $json;
}

function adm_gbp_fetch_accounts(int $companyId): array
{
    $all=[];$pageToken='';
    for($page=0;$page<20;$page++){
        $url='https://mybusinessaccountmanagement.googleapis.com/v1/accounts?pageSize=20';
        if($pageToken!=='') $url.='&pageToken='.rawurlencode($pageToken);
        $json=adm_gbp_request($companyId,'GET',$url);
        foreach(($json['accounts']??[]) as $row) if(is_array($row)) $all[]=$row;
        $pageToken=(string)($json['nextPageToken']??'');
        if($pageToken==='') break;
    }
    return $all;
}

function adm_gbp_fetch_locations(int $companyId): array
{
    $all=[];$pageToken='';
    $readMask='name,title,storeCode,websiteUri,phoneNumbers,categories,metadata';
    for($page=0;$page<50;$page++){
        $url='https://mybusinessbusinessinformation.googleapis.com/v1/accounts/-/locations?readMask='.rawurlencode($readMask).'&pageSize=100&orderBy='.rawurlencode('title');
        if($pageToken!=='') $url.='&pageToken='.rawurlencode($pageToken);
        $json=adm_gbp_request($companyId,'GET',$url);
        foreach(($json['locations']??[]) as $row) if(is_array($row)) $all[]=$row;
        $pageToken=(string)($json['nextPageToken']??'');
        if($pageToken==='') break;
    }
    return $all;
}

function adm_gbp_sync(int $companyId): array
{
    if(!adm_gbp_company($companyId)) throw new RuntimeException('Empresa inválida.');
    adm_gbp_quota_guard($companyId);
    $runId=0;
    try{
        adm_db()->prepare("INSERT INTO gbp_sync_runs(company_id,status,accounts_count,locations_count,started_at) VALUES(?,'running',0,0,NOW())")
            ->execute([$companyId]);
        $runId=(int)adm_db()->lastInsertId();

        $accounts=adm_gbp_fetch_accounts($companyId);
        $locations=adm_gbp_fetch_locations($companyId);

        adm_db()->prepare('UPDATE gbp_accounts SET active=0 WHERE company_id=?')->execute([$companyId]);
        adm_db()->prepare('UPDATE gbp_locations SET active=0 WHERE company_id=?')->execute([$companyId]);

        $accountSql="INSERT INTO gbp_accounts(company_id,resource_name,account_id,account_name,account_type,role,verification_state,vetted_state,active,raw_json,synced_at)
            VALUES(?,?,?,?,?,?,?,?,1,?,NOW())
            ON DUPLICATE KEY UPDATE account_id=VALUES(account_id),account_name=VALUES(account_name),account_type=VALUES(account_type),role=VALUES(role),verification_state=VALUES(verification_state),vetted_state=VALUES(vetted_state),active=1,raw_json=VALUES(raw_json),synced_at=NOW()";
        $accountSt=adm_db()->prepare($accountSql);
        foreach($accounts as $row){
            $resource=(string)($row['name']??'');
            if($resource==='') continue;
            $accountSt->execute([
                $companyId,
                $resource,
                str_replace('accounts/','',$resource),
                (string)($row['accountName']??''),
                (string)($row['type']??''),
                (string)($row['role']??''),
                (string)($row['verificationState']??''),
                (string)($row['vettedState']??''),
                json_encode($row,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            ]);
        }

        $locationSql="INSERT INTO gbp_locations(company_id,resource_name,location_id,title,store_code,website_uri,primary_phone,primary_category_id,primary_category_name,place_id,maps_uri,selected,active,raw_json,synced_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,0,1,?,NOW())
            ON DUPLICATE KEY UPDATE title=VALUES(title),store_code=VALUES(store_code),website_uri=VALUES(website_uri),primary_phone=VALUES(primary_phone),primary_category_id=VALUES(primary_category_id),primary_category_name=VALUES(primary_category_name),place_id=VALUES(place_id),maps_uri=VALUES(maps_uri),active=1,raw_json=VALUES(raw_json),synced_at=NOW()";
        $locationSt=adm_db()->prepare($locationSql);
        foreach($locations as $row){
            $resource=(string)($row['name']??'');
            if($resource==='') continue;
            $primary=is_array($row['categories']['primaryCategory']??null)?$row['categories']['primaryCategory']:[];
            $metadata=is_array($row['metadata']??null)?$row['metadata']:[];
            $phones=is_array($row['phoneNumbers']??null)?$row['phoneNumbers']:[];
            $locationSt->execute([
                $companyId,
                $resource,
                str_replace('locations/','',$resource),
                (string)($row['title']??''),
                (string)($row['storeCode']??''),
                (string)($row['websiteUri']??''),
                (string)($phones['primaryPhone']??''),
                (string)($primary['name']??''),
                (string)($primary['displayName']??''),
                (string)($metadata['placeId']??''),
                (string)($metadata['mapsUri']??''),
                json_encode($row,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            ]);
        }

        $st=adm_db()->prepare('SELECT COUNT(*) FROM gbp_locations WHERE company_id=? AND selected=1 AND active=1');
        $st->execute([$companyId]);
        if((int)$st->fetchColumn()===0){
            $st=adm_db()->prepare('SELECT id FROM gbp_locations WHERE company_id=? AND active=1 ORDER BY title,id LIMIT 1');
            $st->execute([$companyId]);
            $first=(int)($st->fetchColumn()?:0);
            if($first>0) adm_db()->prepare('UPDATE gbp_locations SET selected=1 WHERE id=?')->execute([$first]);
        }

        adm_gbp_clear_quota_wait($companyId);
        adm_db()->prepare("UPDATE gbp_connections SET status='connected',last_sync_at=NOW(),last_error=NULL,updated_at=NOW() WHERE company_id=?")->execute([$companyId]);
        adm_set_setting('gbp_last_sync',adm_now());
        if($runId>0) adm_db()->prepare("UPDATE gbp_sync_runs SET status='success',accounts_count=?,locations_count=?,finished_at=NOW() WHERE id=?")
            ->execute([count($accounts),count($locations),$runId]);

        adm_audit('gbp_sync','google_business',(string)$companyId,['accounts'=>count($accounts),'locations'=>count($locations)]);
        return ['accounts'=>count($accounts),'locations'=>count($locations)];
    }catch(Throwable $e){
        if($runId>0){
            try{adm_db()->prepare("UPDATE gbp_sync_runs SET status='error',error_message=?,finished_at=NOW() WHERE id=?")->execute([mb_substr($e->getMessage(),0,1000),$runId]);}catch(Throwable){}
        }
        try{adm_db()->prepare('UPDATE gbp_connections SET last_error=?,updated_at=NOW() WHERE company_id=?')->execute([mb_substr($e->getMessage(),0,1000),$companyId]);}catch(Throwable){}
        throw $e;
    }
}

function adm_gbp_disconnect(int $companyId): void
{
    if(!adm_gbp_company($companyId)) throw new RuntimeException('Empresa inválida.');
    adm_set_setting(adm_gbp_quota_wait_key($companyId),0,'int');
    adm_db()->prepare("UPDATE gbp_connections SET status='disconnected',secret_enc=NULL,scopes='',access_token_expires_at=NULL,last_error=NULL,updated_at=NOW() WHERE company_id=?")
        ->execute([$companyId]);
    adm_audit('gbp_disconnect','google_business',(string)$companyId);
}

function adm_gbp_set_primary_location(int $companyId,int $locationDbId): void
{
    $st=adm_db()->prepare('SELECT id FROM gbp_locations WHERE id=? AND company_id=? AND active=1 LIMIT 1');
    $st->execute([$locationDbId,$companyId]);
    if(!(int)$st->fetchColumn()) throw new RuntimeException('Localização inválida.');
    adm_db()->prepare('UPDATE gbp_locations SET selected=0 WHERE company_id=?')->execute([$companyId]);
    adm_db()->prepare('UPDATE gbp_locations SET selected=1 WHERE id=?')->execute([$locationDbId]);
    adm_audit('gbp_primary_location','google_business_location',(string)$locationDbId,['company_id'=>$companyId]);
}

function adm_gbp_db_accounts(int $companyId): array
{
    $st=adm_db()->prepare('SELECT * FROM gbp_accounts WHERE company_id=? AND active=1 ORDER BY account_name,resource_name');
    $st->execute([$companyId]);
    return $st->fetchAll()?:[];
}

function adm_gbp_db_locations(int $companyId): array
{
    $st=adm_db()->prepare('SELECT * FROM gbp_locations WHERE company_id=? AND active=1 ORDER BY selected DESC,title,id');
    $st->execute([$companyId]);
    return $st->fetchAll()?:[];
}

function adm_gbp_page_url(int $companyId,array $extra=[]): string
{
    return adm_url('google-business',array_merge(['company'=>$companyId],$extra));
}

function adm_view_google_business(): void
{
    $companies=adm_gbp_companies();
    if(!$companies){
        $id=adm_gbp_company_create('Cotativa','COTATIVA_MANAGED');
        $companies=adm_gbp_companies();
    }

    $requested=(int)($_GET['company']??0);
    $company=null;
    foreach($companies as $row){
        if((int)$row['id']===$requested) $company=$row;
    }
    if(!$company) $company=$companies[0];
    $companyId=(int)$company['id'];

    $cred=adm_gbp_oauth_credentials();
    $conn=adm_gbp_connection($companyId);
    $authorized=!empty($conn['secret']['refresh_token']);
    $waitingQuota=$authorized && (string)($conn['status']??'')==='waiting_quota';
    $connected=$authorized && !$waitingQuota && (string)($conn['status']??'')==='connected';
    $quotaRetryLabel=$waitingQuota?adm_gbp_quota_wait_label($companyId):'';
    $accounts=adm_gbp_db_accounts($companyId);
    $locations=adm_gbp_db_locations($companyId);
    $lastSync=(string)($conn['last_sync_at']??'');
    $lastError=trim((string)($conn['last_error']??''));
    ?>
    <div class="gbp-shell">
      <div class="gbp-company-bar">
        <div>
          <span class="eyebrow">Empresas gerenciadas</span>
          <div class="gbp-company-tabs">
            <?php foreach($companies as $c):?>
              <a class="<?=((int)$c['id']===$companyId)?'active':''?>" href="<?=adm_e(adm_gbp_page_url((int)$c['id']))?>">
                <i></i><span><?=adm_e((string)$c['name'])?></span>
              </a>
            <?php endforeach;?>
          </div>
        </div>
        <details class="gbp-add-company">
          <summary>+ Adicionar empresa</summary>
          <form method="post">
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <input type="hidden" name="action" value="gbp_add_company">
            <label><span>Nome da empresa</span><input name="gbp_company_name" required placeholder="Ex.: Enriaquece"></label>
            <label><span>Modelo de gestão</span><select name="gbp_connection_mode"><option value="COTATIVA_MANAGED">Gerenciada pela Cotativa</option><option value="CLIENT_OWNED">Projeto do cliente</option></select></label>
            <button class="btn primary">Criar empresa</button>
          </form>
        </details>
      </div>

      <section class="gbp-hero">
        <div>
          <span class="eyebrow">GOOGLE BUSINESS · FOUNDATION</span>
          <h2><?=adm_e((string)$company['name'])?></h2>
          <p>Controle o Perfil da Empresa no Google pelo Cotativa Admin. Esta fundação já separa cada empresa, conta e localização para receber avaliações, posts, mídia, serviços, desempenho e automações nas próximas releases.</p>
          <div class="form-actions">
            <?php if($cred['configured'] && !$authorized):?>
              <button type="button" class="btn primary" data-gbp-popup-connect data-company-id="<?=$companyId?>" data-client-id="<?=adm_e((string)$cred['client_id'])?>" data-csrf="<?=adm_e(adm_csrf())?>">Conectar com Google</button>
            <?php elseif($waitingQuota):?>
              <button type="button" class="btn primary" disabled>Aguardando quota do Google</button>
            <?php elseif($authorized):?>
              <form method="post">
                <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                <input type="hidden" name="action" value="gbp_sync">
                <input type="hidden" name="company_id" value="<?=$companyId?>">
                <button class="btn primary">Sincronizar agora</button>
              </form>
            <?php endif;?>
            <a class="btn ghost" href="#gbp-config">Configuração</a>
          </div>
        </div>
        <div class="gbp-status-card <?=$connected?'is-on':'is-off'?>">
          <i></i>
          <span>GOOGLE BUSINESS</span>
          <strong><?=$waitingQuota?'AGUARDANDO QUOTA':($connected?'CONECTADO':'DESCONECTADO')?></strong>
          <small><?=$waitingQuota?'OAuth autorizado; API aguardando liberação':($connected?'OAuth autorizado para esta empresa':'Aguardando autorização')?></small>
          <?php if($waitingQuota && $quotaRetryLabel!==''):?><em>Próxima verificação automática<br><b><?=adm_e($quotaRetryLabel)?></b></em>
          <?php elseif($lastSync!==''):?><em>Última sincronização<br><b><?=adm_e($lastSync)?></b></em><?php endif;?>
        </div>
      </section>

      <div class="gbp-kpis">
        <article><span>Empresas</span><strong><?=count($companies)?></strong><small>estrutura multiempresa ativa</small></article>
        <article><span>Contas Google</span><strong><?=count($accounts)?></strong><small>contas descobertas</small></article>
        <article><span>Localizações</span><strong><?=count($locations)?></strong><small>perfis sincronizados</small></article>
        <article class="<?=$connected?'good':'warn'?>"><span>Automação</span><strong><?=$waitingQuota?'EM ESPERA':($connected?'BASE OK':'PAUSADA')?></strong><small><?=$waitingQuota?'retomada automática quando a quota liberar':($connected?'pronta para próximas etapas':'conecte a empresa primeiro')?></small></article>
      </div>

      <?php if($waitingQuota):?>
        <div class="flash warning"><strong>Google Business autorizado.</strong> A quota principal do projeto ainda está indisponível. A Cotativa bloqueou novas chamadas repetidas e fará o próximo teste automaticamente<?=($quotaRetryLabel!==''?' após '.adm_e($quotaRetryLabel):'')?>. Search Console, SEO, Autopilot, IA e os demais módulos continuam independentes.</div>
      <?php elseif($lastError!==''):?>
        <div class="flash error">Último retorno do Google: <?=adm_e($lastError)?></div>
      <?php endif;?>

      <?php if($authorized):?>
        <div class="gbp-grid">
          <section class="panel span-2">
            <div class="panel-head"><div><span class="eyebrow">Perfis encontrados</span><h2>Localizações</h2></div><span class="pill on"><?=count($locations)?> sincronizadas</span></div>
            <?php if(!$locations):?>
              <div class="empty-chart"><strong><?=$waitingQuota?'Aguardando liberação da API':'Nenhuma localização retornada'?></strong><p><?=$waitingQuota?'O OAuth já está autorizado. Assim que a quota do Google sair de zero, a Cotativa retomará a sincronização automaticamente sem bloquear o restante do sistema.':'A conexão está autorizada, mas o Google ainda não retornou Perfis da Empresa para esta conta. Confira as permissões do usuário autorizado e o acesso do projeto às APIs GBP.'?></p></div>
            <?php else:?>
              <div class="gbp-location-grid">
                <?php foreach($locations as $loc):?>
                  <article class="gbp-location-card <?=((int)$loc['selected']===1)?'primary':''?>">
                    <div class="gbp-location-head">
                      <div><span><?=((int)$loc['selected']===1)?'LOCAL PRINCIPAL':'LOCALIZAÇÃO'?></span><strong><?=adm_e((string)($loc['title']?:$loc['location_id']))?></strong></div>
                      <span class="pill <?=((int)$loc['selected']===1)?'on':'pending'?>"><?=((int)$loc['selected']===1)?'Principal':'Ativa'?></span>
                    </div>
                    <dl>
                      <div><dt>Categoria</dt><dd><?=adm_e((string)($loc['primary_category_name']?:'—'))?></dd></div>
                      <div><dt>Telefone</dt><dd><?=adm_e((string)($loc['primary_phone']?:'—'))?></dd></div>
                      <div><dt>Site</dt><dd><?=adm_e((string)($loc['website_uri']?:'—'))?></dd></div>
                      <div><dt>Location ID</dt><dd><?=adm_e((string)$loc['location_id'])?></dd></div>
                    </dl>
                    <?php if((int)$loc['selected']!==1):?>
                      <form method="post">
                        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                        <input type="hidden" name="action" value="gbp_set_primary_location">
                        <input type="hidden" name="company_id" value="<?=$companyId?>">
                        <input type="hidden" name="location_id" value="<?=(int)$loc['id']?>">
                        <button class="btn ghost">Definir como principal</button>
                      </form>
                    <?php endif;?>
                  </article>
                <?php endforeach;?>
              </div>
            <?php endif;?>
          </section>

          <section class="panel">
            <div class="panel-head"><div><span class="eyebrow">Acesso Google</span><h2>Contas</h2></div></div>
            <?php if(!$accounts):?>
              <p class="muted">Nenhuma conta sincronizada ainda.</p>
            <?php else:?>
              <div class="gbp-account-list">
                <?php foreach($accounts as $account):?>
                  <div><i></i><span><strong><?=adm_e((string)($account['account_name']?:$account['account_id']))?></strong><small><?=adm_e((string)($account['account_type']?:'Google Business'))?> · <?=adm_e((string)($account['role']?:'acesso autorizado'))?></small></span></div>
                <?php endforeach;?>
              </div>
            <?php endif;?>
          </section>
        </div>
      <?php endif;?>

      <div class="gbp-grid" id="gbp-config">
        <section class="panel span-2">
          <div class="panel-head">
            <div><span class="eyebrow">OAuth 2.0</span><h2>Aplicativo Google da Cotativa</h2></div>
            <span class="pill <?=$cred['configured']?'on':'pending'?>"><?=$cred['configured']?'Configurado':'Configurar'?></span>
          </div>
          <p class="muted">O aplicativo OAuth é global. Cada empresa recebe uma autorização própria e seu refresh token fica criptografado separadamente. O modo principal usa Google Identity Services em popup, evitando o callback por URL que o ModSecurity da hospedagem bloqueia. Escopo solicitado: <code>business.manage</code>.</p>
          <div class="inline-note"><strong>Origem JavaScript autorizada:</strong> <code><?=adm_e(adm_gbp_popup_origin())?></code><br><small>Cadastre esta origem no mesmo Cliente OAuth do Google Cloud. O callback antigo pode permanecer cadastrado apenas como fallback.</small></div>
          <?php if($cred['source']==='search_console' && $cred['configured']):?>
            <div class="inline-note"><strong>Reaproveitamento inteligente:</strong> o módulo está usando o Client ID e Client Secret OAuth já cadastrados no Search Console. Você só precisa garantir que o mesmo projeto do Google Cloud tenha acesso às APIs do Business Profile.</div>
          <?php endif;?>
          <form method="post" class="gbp-oauth-form">
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <input type="hidden" name="action" value="save_google_business_oauth">
            <input type="hidden" name="company_id" value="<?=$companyId?>">
            <div class="field-grid">
              <label><span>Client ID</span><input name="gbp_client_id" value="<?=adm_e($cred['source']==='google_business'?(string)$cred['client_id']:'')?>" placeholder="<?=$cred['source']==='search_console'?'Herdado do Search Console':'xxxx.apps.googleusercontent.com'?>"></label>
              <label><span>Client Secret</span><input type="password" name="gbp_client_secret" placeholder="<?=$cred['configured']?'••••••••••••':'Informe o Client Secret'?>"></label>
            </div>
            <label><span>Callback autorizado no Google Cloud</span><input value="<?=adm_e(adm_gbp_callback_url())?>" readonly></label>
            <div class="form-actions"><button class="btn primary">Salvar OAuth Google Business</button></div>
          </form>
        </section>

        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">Arquitetura</span><h2>Isolamento da empresa</h2></div></div>
          <div class="gbp-architecture">
            <div><b>01</b><span><strong>App Cotativa</strong><small>credencial OAuth global</small></span></div>
            <div><b>02</b><span><strong><?=adm_e((string)$company['name'])?></strong><small>token criptografado próprio</small></span></div>
            <div><b>03</b><span><strong><?=count($locations)?> localizações</strong><small>perfis independentes</small></span></div>
          </div>
          <?php if($authorized):?>
            <details class="gbp-danger">
              <summary>Diagnóstico avançado</summary>
              <form method="post">
                <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                <input type="hidden" name="action" value="gbp_disconnect">
                <input type="hidden" name="company_id" value="<?=$companyId?>">
                <button class="btn ghost">Desconectar esta empresa</button>
              </form>
            </details>
          <?php endif;?>
        </section>
      </div>
    </div>
    <?php if($cred['configured'] && !$authorized):?>
      <script src="https://accounts.google.com/gsi/client" async defer></script>
      <script>
      (() => {
        const button=document.querySelector('[data-gbp-popup-connect]');
        if(!button) return;
        const original=button.textContent;
        const setState=(label,disabled=true)=>{button.textContent=label;button.disabled=disabled;};

        button.addEventListener('click', () => {
          if(!window.google?.accounts?.oauth2){
            setState('Carregando Google...',true);
            setTimeout(()=>{button.textContent=original;button.disabled=false;},1200);
            return;
          }

          const client=google.accounts.oauth2.initCodeClient({
            client_id:button.dataset.clientId,
            scope:'https://www.googleapis.com/auth/business.manage',
            ux_mode:'popup',
            prompt:'consent select_account',
            callback:async(response)=>{
              if(response.error){
                button.textContent=original;button.disabled=false;
                alert('Google OAuth: '+(response.error_description||response.error));
                return;
              }
              if(!response.code){
                button.textContent=original;button.disabled=false;
                alert('O Google não retornou o código de autorização.');
                return;
              }

              setState('Conectando...',true);
              try{
                const res=await fetch('/admin/api/google-business-oauth.php',{
                  method:'POST',
                  credentials:'same-origin',
                  headers:{
                    'Content-Type':'application/json',
                    'X-Requested-With':'XmlHttpRequest'
                  },
                  body:JSON.stringify({
                    company_id:Number(button.dataset.companyId||0),
                    csrf:button.dataset.csrf||'',
                    code:response.code
                  })
                });
                const data=await res.json().catch(()=>({ok:false,message:'Resposta inválida do servidor.'}));
                if(!res.ok || !data.ok) throw new Error(data.message||('HTTP '+res.status));
                window.location.href=data.redirect||window.location.href;
              }catch(err){
                button.textContent=original;button.disabled=false;
                alert('Não foi possível concluir a conexão: '+(err?.message||err));
              }
            },
            error_callback:(err)=>{
              button.textContent=original;button.disabled=false;
              if(err?.type!=='popup_closed') alert('Não foi possível abrir a autorização do Google.');
            }
          });
          setState('Aguardando Google...',true);
          client.requestCode();
        });
      })();
      </script>
    <?php endif;?>
    <?php
}
