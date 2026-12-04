<?php

declare(strict_types=1);

/**
 * Cotativa Analytics Intelligence v1
 * Google Analytics Admin API + Data API, with Google Identity Services popup OAuth.
 * Tokens are encrypted at rest and dashboard responses are cached locally.
 */

function adm_analytics_workspace_key(): string
{
    return 'cotativa';
}

function adm_analytics_scopes(): array
{
    return [
        'https://www.googleapis.com/auth/analytics.readonly',
        'https://www.googleapis.com/auth/analytics.edit',
        'https://www.googleapis.com/auth/tagmanager.readonly',
        'https://www.googleapis.com/auth/tagmanager.edit.containers',
        'https://www.googleapis.com/auth/tagmanager.edit.containerversions',
        'https://www.googleapis.com/auth/tagmanager.publish',
    ];
}

function adm_analytics_scope_string(): string
{
    return implode(' ',adm_analytics_scopes());
}

function adm_analytics_popup_origin(): string
{
    $site=(string)adm_setting('site_url','https://cotativa.com');
    $parts=parse_url($site);
    $scheme=(string)($parts['scheme']??'https');
    $host=(string)($parts['host']??'cotativa.com');
    $port=isset($parts['port'])?':'.(int)$parts['port']:'';
    return $scheme.'://'.$host.$port;
}

function adm_analytics_callback_url(): string
{
    return rtrim((string)adm_setting('site_url','https://cotativa.com'),'/').'/admin/oauth/analytics.php';
}

function adm_analytics_oauth_credentials(): array
{
    // Prefer the exact OAuth client the user configured in Cotativa Search Console.
    $sc=adm_integration('search_console');
    $cfg=is_array($sc['config']??null)?$sc['config']:[];
    $secret=[];
    if(!empty($sc['secret'])){
        $x=json_decode((string)$sc['secret'],true);
        if(is_array($x)) $secret=$x;
    }
    $id=trim((string)($cfg['client_id']??''));
    $cs=trim((string)($secret['client_secret']??''));
    if($id!==''&&$cs!==''){
        return [
            'configured'=>true,
            'client_id'=>$id,
            'client_secret'=>$cs,
            'source'=>'search_console',
        ];
    }

    if(function_exists('adm_gbp_oauth_credentials')){
        $g=adm_gbp_oauth_credentials();
        if(!empty($g['configured'])){
            return [
                'configured'=>true,
                'client_id'=>(string)$g['client_id'],
                'client_secret'=>(string)$g['client_secret'],
                'source'=>(string)($g['source']??'google_business'),
            ];
        }
    }

    return ['configured'=>false,'client_id'=>'','client_secret'=>'','source'=>'none'];
}

function adm_analytics_connection(string $workspaceKey='cotativa'): array
{
    $empty=[
        'id'=>0,
        'workspace_key'=>$workspaceKey,
        'status'=>'disconnected',
        'secret'=>[],
        'scopes'=>'',
        'account_id'=>null,
        'account_name'=>null,
        'property_id'=>null,
        'property_name'=>null,
        'connected_at'=>null,
        'access_token_expires_at'=>null,
        'last_sync_at'=>null,
        'last_error'=>null,
    ];
    if(!adm_table_exists('analytics_connections')) return $empty;

    $st=adm_db()->prepare('SELECT * FROM analytics_connections WHERE workspace_key=? LIMIT 1');
    $st->execute([$workspaceKey]);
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

function adm_analytics_save_connection(
    array $secret,
    string $status='connected',
    ?string $accountId=null,
    ?string $accountName=null,
    ?string $propertyId=null,
    ?string $propertyName=null,
    ?string $error=null,
    string $workspaceKey='cotativa'
): void {
    $enc=adm_encrypt((string)json_encode($secret,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    $expires=!empty($secret['expires_at'])?date('Y-m-d H:i:s',(int)$secret['expires_at']):null;
    $scopes=(string)($secret['scope']??adm_analytics_scope_string());

    $sql="INSERT INTO analytics_connections(
            workspace_key,status,secret_enc,scopes,account_id,account_name,property_id,property_name,
            connected_at,access_token_expires_at,last_error,created_at,updated_at
          ) VALUES(?,?,?,?,?,?,?,?,NOW(),?,?,NOW(),NOW())
          ON DUPLICATE KEY UPDATE
            status=VALUES(status),
            secret_enc=VALUES(secret_enc),
            scopes=VALUES(scopes),
            account_id=COALESCE(VALUES(account_id),account_id),
            account_name=COALESCE(VALUES(account_name),account_name),
            property_id=COALESCE(VALUES(property_id),property_id),
            property_name=COALESCE(VALUES(property_name),property_name),
            connected_at=COALESCE(connected_at,VALUES(connected_at)),
            access_token_expires_at=VALUES(access_token_expires_at),
            last_error=VALUES(last_error),
            updated_at=NOW()";
    adm_db()->prepare($sql)->execute([
        $workspaceKey,$status,$enc,$scopes,$accountId,$accountName,$propertyId,$propertyName,$expires,$error
    ]);
}

function adm_analytics_token_post(array $params): array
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

    if($body===false || $body==='') throw new RuntimeException('Falha no OAuth do Analytics'.($error!==''?': '.$error:'.'));
    $json=json_decode((string)$body,true);
    if(!is_array($json)) $json=[];
    if($code<200 || $code>=300){
        $message=(string)($json['error_description']??$json['error']??('HTTP '.$code));
        throw new RuntimeException('Google OAuth: '.$message);
    }
    return $json;
}

function adm_analytics_store_oauth_token(array $token): void
{
    $current=adm_analytics_connection();
    $old=is_array($current['secret']??null)?$current['secret']:[];
    $refresh=(string)($token['refresh_token']??($old['refresh_token']??''));
    if($refresh===''){
        throw new RuntimeException('O Google não retornou refresh_token. Revogue o acesso anterior da Cotativa na Conta Google e autorize novamente.');
    }

    $secret=[
        'access_token'=>(string)($token['access_token']??''),
        'refresh_token'=>$refresh,
        'expires_at'=>time()+max(300,(int)($token['expires_in']??3600)-60),
        'token_type'=>(string)($token['token_type']??'Bearer'),
        'scope'=>(string)($token['scope']??adm_analytics_scope_string()),
    ];
    if($secret['access_token']==='') throw new RuntimeException('O Google não retornou access token do Analytics.');

    adm_analytics_save_connection(
        $secret,
        'connected',
        $current['account_id']!==null?(string)$current['account_id']:null,
        $current['account_name']!==null?(string)$current['account_name']:null,
        $current['property_id']!==null?(string)$current['property_id']:null,
        $current['property_name']!==null?(string)$current['property_name']:null,
        null
    );
}

function adm_analytics_popup_exchange(string $code,string $origin): array
{
    if(trim($code)==='') throw new RuntimeException('O Google não retornou o código de autorização do Analytics.');
    $expected=adm_analytics_popup_origin();
    if($origin==='' || !hash_equals($expected,$origin)) throw new RuntimeException('Origem OAuth do Analytics inválida.');

    $cred=adm_analytics_oauth_credentials();
    if(empty($cred['configured'])) throw new RuntimeException('OAuth Google não configurado no projeto Cotativa.');

    $token=adm_analytics_token_post([
        'code'=>$code,
        'client_id'=>(string)$cred['client_id'],
        'client_secret'=>(string)$cred['client_secret'],
        'redirect_uri'=>$expected,
        'grant_type'=>'authorization_code',
    ]);
    adm_analytics_store_oauth_token($token);

    $properties=adm_analytics_available_properties(true);
    if(count($properties)===1){
        adm_analytics_select_property((string)$properties[0]['property_id'],false);
        try{ adm_analytics_sync_dashboard(28); }catch(Throwable $e){
            adm_log('ANALYTICS_INITIAL_SYNC_ERROR',['error'=>$e->getMessage()]);
        }
    }

    adm_audit('analytics_connected_popup','integration','analytics_google',[
        'flow'=>'gis_popup',
        'properties'=>count($properties),
        'oauth_source'=>(string)$cred['source'],
    ]);

    return ['properties'=>count($properties)];
}

function adm_analytics_access_token(): string
{
    $conn=adm_analytics_connection();
    $secret=is_array($conn['secret']??null)?$conn['secret']:[];
    if(!empty($secret['access_token']) && (int)($secret['expires_at']??0)>time()+60){
        return (string)$secret['access_token'];
    }
    if(empty($secret['refresh_token'])) throw new RuntimeException('Google Analytics ainda não está conectado.');

    $cred=adm_analytics_oauth_credentials();
    if(empty($cred['configured'])) throw new RuntimeException('Credenciais OAuth do Google não configuradas.');

    $token=adm_analytics_token_post([
        'client_id'=>(string)$cred['client_id'],
        'client_secret'=>(string)$cred['client_secret'],
        'refresh_token'=>(string)$secret['refresh_token'],
        'grant_type'=>'refresh_token',
    ]);
    $secret['access_token']=(string)($token['access_token']??'');
    $secret['expires_at']=time()+max(300,(int)($token['expires_in']??3600)-60);
    if(!empty($token['token_type'])) $secret['token_type']=(string)$token['token_type'];
    if($secret['access_token']==='') throw new RuntimeException('Não foi possível renovar o token do Analytics.');

    adm_analytics_save_connection(
        $secret,
        'connected',
        $conn['account_id']!==null?(string)$conn['account_id']:null,
        $conn['account_name']!==null?(string)$conn['account_name']:null,
        $conn['property_id']!==null?(string)$conn['property_id']:null,
        $conn['property_name']!==null?(string)$conn['property_name']:null,
        null
    );
    return (string)$secret['access_token'];
}

function adm_analytics_google_json(string $method,string $url,?array $payload=null): array
{
    $token=adm_analytics_access_token();
    $headers=['Authorization: Bearer '.$token,'Accept: application/json'];
    $opts=[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CUSTOMREQUEST=>strtoupper($method),
        CURLOPT_CONNECTTIMEOUT=>8,
        CURLOPT_TIMEOUT=>40,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_HTTPHEADER=>$headers,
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

    if($body===false) throw new RuntimeException('Google Analytics API: '.$error);
    $json=$body!==''?json_decode((string)$body,true):[];
    if(!is_array($json)) $json=[];
    if($code<200 || $code>=300){
        $message=(string)($json['error']['message']??$json['error_description']??('HTTP '.$code));
        throw new RuntimeException('Google Analytics API: '.$message);
    }
    return $json;
}

function adm_analytics_cache_get(string $reportKey,string $periodKey='current',int $maxAge=0): ?array
{
    $conn=adm_analytics_connection();
    $connectionId=(int)($conn['id']??0);
    if($connectionId<=0 || !adm_table_exists('analytics_cache')) return null;

    $st=adm_db()->prepare('SELECT payload_json,quota_json,fetched_at FROM analytics_cache WHERE connection_id=? AND report_key=? AND period_key=? LIMIT 1');
    $st->execute([$connectionId,$reportKey,$periodKey]);
    $row=$st->fetch();
    if(!$row) return null;
    if($maxAge>0 && strtotime((string)$row['fetched_at'])<time()-$maxAge) return null;

    $payload=json_decode((string)$row['payload_json'],true);
    $quota=json_decode((string)($row['quota_json']??'{}'),true);
    return [
        'payload'=>is_array($payload)?$payload:[],
        'quota'=>is_array($quota)?$quota:[],
        'fetched_at'=>(string)$row['fetched_at'],
    ];
}

function adm_analytics_cache_put(string $reportKey,string $periodKey,array $payload,array $quota=[]): void
{
    $conn=adm_analytics_connection();
    $connectionId=(int)($conn['id']??0);
    if($connectionId<=0) return;

    $sql="INSERT INTO analytics_cache(connection_id,report_key,period_key,payload_json,quota_json,fetched_at,created_at,updated_at)
          VALUES(?,?,?,?,?,NOW(),NOW(),NOW())
          ON DUPLICATE KEY UPDATE payload_json=VALUES(payload_json),quota_json=VALUES(quota_json),fetched_at=NOW(),updated_at=NOW()";
    adm_db()->prepare($sql)->execute([
        $connectionId,$reportKey,$periodKey,
        json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        json_encode($quota,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
    ]);
}

function adm_analytics_available_properties(bool $force=false): array
{
    if(!$force){
        $cached=adm_analytics_cache_get('properties','current',21600);
        if($cached!==null) return is_array($cached['payload']['properties']??null)?$cached['payload']['properties']:[];
    }

    $all=[];$pageToken='';
    for($page=0;$page<20;$page++){
        $url='https://analyticsadmin.googleapis.com/v1beta/accountSummaries?pageSize=200';
        if($pageToken!=='') $url.='&pageToken='.rawurlencode($pageToken);
        $j=adm_analytics_google_json('GET',$url);

        foreach(($j['accountSummaries']??[]) as $account){
            if(!is_array($account)) continue;
            $accountResource=(string)($account['account']??'');
            $accountId=preg_replace('/^accounts\//','',$accountResource);
            $accountName=(string)($account['displayName']??$accountResource);
            foreach(($account['propertySummaries']??[]) as $property){
                if(!is_array($property)) continue;
                $resource=(string)($property['property']??'');
                $propertyId=(string)preg_replace('/^properties\//','',$resource);
                if($propertyId==='') continue;
                $all[]=[
                    'account_id'=>$accountId,
                    'account_name'=>$accountName,
                    'property_id'=>$propertyId,
                    'property_name'=>(string)($property['displayName']??$resource),
                ];
            }
        }

        $pageToken=(string)($j['nextPageToken']??'');
        if($pageToken==='') break;
    }

    usort($all,static fn(array $a,array $b): int=>strcasecmp($a['account_name'].' '.$a['property_name'],$b['account_name'].' '.$b['property_name']));
    adm_analytics_cache_put('properties','current',['properties'=>$all]);
    return $all;
}

function adm_analytics_select_property(string $propertyId,bool $sync=true): array
{
    $propertyId=trim((string)preg_replace('/^properties\//','',$propertyId));
    if($propertyId==='' || !ctype_digit($propertyId)) throw new RuntimeException('Selecione uma propriedade GA4 válida.');

    $found=null;
    foreach(adm_analytics_available_properties(false) as $row){
        if((string)($row['property_id']??'')===$propertyId){$found=$row;break;}
    }
    if(!$found){
        foreach(adm_analytics_available_properties(true) as $row){
            if((string)($row['property_id']??'')===$propertyId){$found=$row;break;}
        }
    }
    if(!$found) throw new RuntimeException('A conta Google conectada não possui acesso a essa propriedade GA4.');

    $conn=adm_analytics_connection();
    $secret=is_array($conn['secret']??null)?$conn['secret']:[];
    adm_analytics_save_connection(
        $secret,
        'connected',
        (string)$found['account_id'],
        (string)$found['account_name'],
        (string)$found['property_id'],
        (string)$found['property_name'],
        null
    );

    if($sync){
        try{ adm_analytics_sync_dashboard(28); }catch(Throwable $e){
            adm_db()->prepare('UPDATE analytics_connections SET last_error=?,updated_at=NOW() WHERE workspace_key=?')
                ->execute([mb_substr($e->getMessage(),0,1900),adm_analytics_workspace_key()]);
            throw $e;
        }
    }
    return $found;
}

function adm_analytics_property_id(): string
{
    $conn=adm_analytics_connection();
    $propertyId=trim((string)($conn['property_id']??''));
    if($propertyId==='') throw new RuntimeException('Selecione uma propriedade GA4.');
    return $propertyId;
}

function adm_analytics_run_report(array $payload,bool $realtime=false): array
{
    $propertyId=adm_analytics_property_id();
    $method=$realtime?'runRealtimeReport':'runReport';
    $payload['returnPropertyQuota']=true;
    return adm_analytics_google_json(
        'POST',
        'https://analyticsdata.googleapis.com/v1beta/properties/'.rawurlencode($propertyId).':'.$method,
        $payload
    );
}

function adm_analytics_metric_values(array $report): array
{
    $headers=array_map(static fn($x)=>(string)($x['name']??''),$report['metricHeaders']??[]);
    $values=$report['totals'][0]['metricValues']??$report['rows'][0]['metricValues']??[];
    $out=[];
    foreach($headers as $i=>$name){
        if($name==='') continue;
        $out[$name]=(float)($values[$i]['value']??0);
    }
    return $out;
}

function adm_analytics_rows(array $report): array
{
    $dimensions=array_map(static fn($x)=>(string)($x['name']??''),$report['dimensionHeaders']??[]);
    $metrics=array_map(static fn($x)=>(string)($x['name']??''),$report['metricHeaders']??[]);
    $out=[];
    foreach(($report['rows']??[]) as $row){
        $item=[];
        foreach($dimensions as $i=>$name) $item[$name]=(string)($row['dimensionValues'][$i]['value']??'');
        foreach($metrics as $i=>$name) $item[$name]=(float)($row['metricValues'][$i]['value']??0);
        $out[]=$item;
    }
    return $out;
}

function adm_analytics_date_ranges(int $days): array
{
    $days=max(1,min(365,$days));
    return [
        'current'=>[['startDate'=>($days-1).'daysAgo','endDate'=>'today']],
        'previous'=>[['startDate'=>(($days*2)-1).'daysAgo','endDate'=>$days.'daysAgo']],
    ];
}

function adm_analytics_change(float $current,float $previous): ?float
{
    if(abs($previous)<0.000001) return null;
    return (($current-$previous)/abs($previous))*100;
}

function adm_analytics_sync_dashboard(int $days=28): array
{
    $days=max(1,min(365,$days));
    $period=$days.'d';
    $ranges=adm_analytics_date_ranges($days);
    $metricSet=[
        ['name'=>'activeUsers'],
        ['name'=>'sessions'],
        ['name'=>'screenPageViews'],
        ['name'=>'engagementRate'],
        ['name'=>'eventCount'],
        ['name'=>'keyEvents'],
    ];

    $currentOverview=adm_analytics_run_report([
        'dateRanges'=>$ranges['current'],
        'metrics'=>$metricSet,
        'metricAggregations'=>['TOTAL'],
    ]);
    $previousOverview=adm_analytics_run_report([
        'dateRanges'=>$ranges['previous'],
        'metrics'=>$metricSet,
        'metricAggregations'=>['TOTAL'],
    ]);
    $currentMetrics=adm_analytics_metric_values($currentOverview);
    $previousMetrics=adm_analytics_metric_values($previousOverview);
    $changes=[];
    foreach($currentMetrics as $key=>$value){
        $changes[$key]=adm_analytics_change((float)$value,(float)($previousMetrics[$key]??0));
    }
    adm_analytics_cache_put('overview',$period,[
        'metrics'=>$currentMetrics,
        'previous'=>$previousMetrics,
        'changes'=>$changes,
        'days'=>$days,
    ],is_array($currentOverview['propertyQuota']??null)?$currentOverview['propertyQuota']:[]);

    $trend=adm_analytics_run_report([
        'dateRanges'=>$ranges['current'],
        'dimensions'=>[['name'=>'date']],
        'metrics'=>[
            ['name'=>'activeUsers'],
            ['name'=>'sessions'],
            ['name'=>'keyEvents'],
        ],
        'orderBys'=>[['dimension'=>['dimensionName'=>'date'],'desc'=>false]],
        'limit'=>(string)min(366,$days+2),
    ]);
    adm_analytics_cache_put('trend',$period,[
        'rows'=>adm_analytics_rows($trend),
        'days'=>$days,
    ],is_array($trend['propertyQuota']??null)?$trend['propertyQuota']:[]);

    $acquisition=adm_analytics_run_report([
        'dateRanges'=>$ranges['current'],
        'dimensions'=>[['name'=>'sessionDefaultChannelGroup']],
        'metrics'=>[
            ['name'=>'sessions'],
            ['name'=>'activeUsers'],
            ['name'=>'keyEvents'],
        ],
        'orderBys'=>[['metric'=>['metricName'=>'sessions'],'desc'=>true]],
        'limit'=>'12',
    ]);
    adm_analytics_cache_put('acquisition',$period,[
        'rows'=>adm_analytics_rows($acquisition),
        'days'=>$days,
    ],is_array($acquisition['propertyQuota']??null)?$acquisition['propertyQuota']:[]);

    $devices=adm_analytics_run_report([
        'dateRanges'=>$ranges['current'],
        'dimensions'=>[['name'=>'deviceCategory']],
        'metrics'=>[
            ['name'=>'sessions'],
            ['name'=>'activeUsers'],
            ['name'=>'keyEvents'],
        ],
        'orderBys'=>[['metric'=>['metricName'=>'sessions'],'desc'=>true]],
        'limit'=>'10',
    ]);
    adm_analytics_cache_put('devices',$period,[
        'rows'=>adm_analytics_rows($devices),
        'days'=>$days,
    ],is_array($devices['propertyQuota']??null)?$devices['propertyQuota']:[]);

    $cities=adm_analytics_run_report([
        'dateRanges'=>$ranges['current'],
        'dimensions'=>[['name'=>'city'],['name'=>'country']],
        'metrics'=>[
            ['name'=>'activeUsers'],
            ['name'=>'sessions'],
            ['name'=>'keyEvents'],
        ],
        'orderBys'=>[['metric'=>['metricName'=>'activeUsers'],'desc'=>true]],
        'limit'=>'12',
    ]);
    adm_analytics_cache_put('cities',$period,[
        'rows'=>adm_analytics_rows($cities),
        'days'=>$days,
    ],is_array($cities['propertyQuota']??null)?$cities['propertyQuota']:[]);

    $events=adm_analytics_run_report([
        'dateRanges'=>$ranges['current'],
        'dimensions'=>[['name'=>'eventName']],
        'metrics'=>[
            ['name'=>'eventCount'],
            ['name'=>'keyEvents'],
            ['name'=>'totalUsers'],
        ],
        'orderBys'=>[['metric'=>['metricName'=>'eventCount'],'desc'=>true]],
        'limit'=>'20',
    ]);
    adm_analytics_cache_put('events',$period,[
        'rows'=>adm_analytics_rows($events),
        'days'=>$days,
    ],is_array($events['propertyQuota']??null)?$events['propertyQuota']:[]);

    $pagePayload=[
        'dimensions'=>[['name'=>'pagePath'],['name'=>'pageTitle']],
        'metrics'=>[
            ['name'=>'screenPageViews'],
            ['name'=>'activeUsers'],
            ['name'=>'engagementRate'],
            ['name'=>'keyEvents'],
        ],
        'orderBys'=>[['metric'=>['metricName'=>'screenPageViews'],'desc'=>true]],
        'limit'=>'30',
    ];
    $currentPages=adm_analytics_run_report(array_merge($pagePayload,['dateRanges'=>$ranges['current']]));
    $previousPages=adm_analytics_run_report(array_merge($pagePayload,['dateRanges'=>$ranges['previous']]));
    $currentRows=adm_analytics_rows($currentPages);
    $previousRows=adm_analytics_rows($previousPages);
    $previousByPath=[];
    foreach($previousRows as $row){
        $path=(string)($row['pagePath']??'');
        if($path!=='') $previousByPath[$path]=$row;
    }
    foreach($currentRows as &$row){
        $path=(string)($row['pagePath']??'');
        $prev=(float)($previousByPath[$path]['screenPageViews']??0);
        $row['previousScreenPageViews']=$prev;
        $row['viewChange']=adm_analytics_change((float)($row['screenPageViews']??0),$prev);
    }
    unset($row);
    adm_analytics_cache_put('pages',$period,[
        'rows'=>$currentRows,
        'days'=>$days,
    ],is_array($currentPages['propertyQuota']??null)?$currentPages['propertyQuota']:[]);

    $realtime=adm_analytics_run_report([
        'metrics'=>[
            ['name'=>'activeUsers'],
            ['name'=>'screenPageViews'],
            ['name'=>'keyEvents'],
        ],
        'metricAggregations'=>['TOTAL'],
    ],true);
    adm_analytics_cache_put('realtime','current',[
        'metrics'=>adm_analytics_metric_values($realtime),
    ],is_array($realtime['propertyQuota']??null)?$realtime['propertyQuota']:[]);

    adm_db()->prepare("UPDATE analytics_connections SET status='connected',last_sync_at=NOW(),last_error=NULL,updated_at=NOW() WHERE workspace_key=?")
        ->execute([adm_analytics_workspace_key()]);

    return ['days'=>$days,'property_id'=>adm_analytics_property_id()];
}

function adm_analytics_disconnect(): void
{
    if(adm_table_exists('analytics_connections')){
        $st=adm_db()->prepare('SELECT id FROM analytics_connections WHERE workspace_key=? LIMIT 1');
        $st->execute([adm_analytics_workspace_key()]);
        $id=(int)($st->fetchColumn()?:0);
        if($id>0 && adm_table_exists('analytics_cache')){
            adm_db()->prepare('DELETE FROM analytics_cache WHERE connection_id=?')->execute([$id]);
        }
        adm_db()->prepare('DELETE FROM analytics_connections WHERE workspace_key=?')->execute([adm_analytics_workspace_key()]);
    }
    adm_audit('analytics_disconnected','integration','analytics_google');
}

function adm_analytics_handle_post_action(string $action): never
{
    $redirectParams=[];
    if($action==='analytics_select_property'){
        $row=adm_analytics_select_property((string)($_POST['analytics_property_id']??''),true);
        adm_audit('analytics_property_selected','integration','analytics_google',['property_id'=>$row['property_id']]);
        adm_flash('success','Propriedade GA4 conectada e dados sincronizados.');
        $redirectParams=['period'=>28];
    }elseif($action==='analytics_sync'){
        $days=max(1,min(365,(int)($_POST['days']??28)));
        if(!in_array($days,[7,28,90],true)) $days=28;
        adm_analytics_sync_dashboard($days);
        adm_audit('analytics_synced','integration','analytics_google',['days'=>$days]);
        adm_flash('success','Google Analytics sincronizado para '.$days.' dias.');
        $redirectParams=['period'=>$days];
    }elseif($action==='analytics_refresh_properties'){
        $rows=adm_analytics_available_properties(true);
        adm_flash('success',count($rows).' propriedade(s) GA4 encontrada(s).');
    }elseif($action==='analytics_disconnect'){
        adm_analytics_disconnect();
        adm_flash('success','Google Analytics desconectado deste workspace.');
    }else{
        throw new RuntimeException('Ação do Analytics desconhecida.');
    }
    header('Location: '.adm_url('analytics',$redirectParams)); exit;
}

function adm_analytics_num(float $value,int $decimals=0): string
{
    return number_format($value,$decimals,',','.');
}

function adm_analytics_percent(float $value): string
{
    return number_format($value*100,1,',','.').'%';
}

function adm_analytics_change_label(?float $change,string $suffix=''): string
{
    if($change===null) return 'sem base anterior';
    $arrow=$change>0.05?'↑':($change<-0.05?'↓':'→');
    $sign=$change>0?'+':'';
    return $arrow.' '.$sign.number_format($change,1,',','.').'%'.$suffix;
}

function adm_analytics_change_tone(?float $change,bool $higherIsBetter=true): string
{
    if($change===null || abs($change)<0.05) return 'neutral';
    $positive=$change>0;
    return ($positive===$higherIsBetter)?'good':'warn';
}

function adm_analytics_view_rows(string $reportKey,string $period='28d'): array
{
    $cache=adm_analytics_cache_get($reportKey,$period);
    return is_array($cache['payload']['rows']??null)?$cache['payload']['rows']:[];
}

function adm_analytics_insights(array $overview,array $acquisition,array $pages): array
{
    $current=is_array($overview['payload']['metrics']??null)?$overview['payload']['metrics']:[];
    $previous=is_array($overview['payload']['previous']??null)?$overview['payload']['previous']:[];
    $changes=is_array($overview['payload']['changes']??null)?$overview['payload']['changes']:[];

    $out=[];
    $sessionChange=$changes['sessions']??null;
    if($sessionChange!==null){
        $out[]=[
            'tone'=>adm_analytics_change_tone((float)$sessionChange,true),
            'title'=>'Tráfego '.((float)$sessionChange>=0?'cresceu':'recuou').' '.number_format(abs((float)$sessionChange),1,',','.').'%',
            'text'=>'Sessões: '.adm_analytics_num((float)($current['sessions']??0)).' agora contra '.adm_analytics_num((float)($previous['sessions']??0)).' no período anterior.',
        ];
    }

    $keyChange=$changes['keyEvents']??null;
    if($keyChange!==null){
        $out[]=[
            'tone'=>adm_analytics_change_tone((float)$keyChange,true),
            'title'=>'Eventos principais '.((float)$keyChange>=0?'subiram':'caíram').' '.number_format(abs((float)$keyChange),1,',','.').'%',
            'text'=>'O GA4 registrou '.adm_analytics_num((float)($current['keyEvents']??0)).' eventos principais no período selecionado.',
        ];
    }elseif((float)($current['keyEvents']??0)>0){
        $out[]=['tone'=>'good','title'=>'Conversões registradas','text'=>'Foram registrados '.adm_analytics_num((float)$current['keyEvents']).' eventos principais; ainda não há base anterior suficiente para uma comparação percentual.'];
    }

    $engagement=(float)($current['engagementRate']??0);
    $prevEng=(float)($previous['engagementRate']??0);
    if($engagement>0 || $prevEng>0){
        $pp=($engagement-$prevEng)*100;
        $out[]=[
            'tone'=>$pp>=0?'good':'warn',
            'title'=>'Engajamento em '.adm_analytics_percent($engagement),
            'text'=>'Variação de '.($pp>=0?'+':'').number_format($pp,1,',','.').' ponto(s) percentual(is) frente ao período anterior.',
        ];
    }

    if($acquisition){
        $top=$acquisition[0];
        $out[]=[
            'tone'=>'neutral',
            'title'=>'Principal canal: '.((string)($top['sessionDefaultChannelGroup']??'—')),
            'text'=>adm_analytics_num((float)($top['sessions']??0)).' sessões e '.adm_analytics_num((float)($top['keyEvents']??0)).' eventos principais vieram desse canal.',
        ];
    }

    if($pages){
        $top=$pages[0];
        $out[]=[
            'tone'=>'neutral',
            'title'=>'Página com maior audiência',
            'text'=>((string)($top['pageTitle']??$top['pagePath']??'Página')).' somou '.adm_analytics_num((float)($top['screenPageViews']??0)).' visualizações.',
        ];
    }

    return array_slice($out,0,5);
}

function adm_analytics_trend_svg(array $rows): string
{
    if(count($rows)<2) return '<p class="muted">Ainda não há pontos suficientes para desenhar a tendência.</p>';

    $width=900.0;$height=220.0;$pad=20.0;
    $sessions=array_map(static fn($r)=>(float)($r['sessions']??0),$rows);
    $users=array_map(static fn($r)=>(float)($r['activeUsers']??0),$rows);
    $max=max(1.0,max($sessions),max($users));
    $count=count($rows);

    $points=function(array $values) use($width,$height,$pad,$max,$count): string{
        $out=[];
        foreach($values as $i=>$v){
            $x=$pad+(($width-($pad*2))*($count===1?0:$i/($count-1)));
            $y=$height-$pad-(($height-($pad*2))*((float)$v/$max));
            $out[]=number_format($x,1,'.','').','.number_format($y,1,'.','');
        }
        return implode(' ',$out);
    };

    $first=(string)($rows[0]['date']??'');
    $last=(string)($rows[$count-1]['date']??'');
    $fmt=static function(string $date): string{
        if(strlen($date)!==8) return $date;
        return substr($date,6,2).'/'.substr($date,4,2);
    };

    return '<div class="analytics-trend-wrap">'
        .'<svg class="analytics-trend-svg" viewBox="0 0 900 220" role="img" aria-label="Tendência diária de sessões e usuários">'
        .'<polyline class="analytics-line analytics-line-sessions" points="'.adm_e($points($sessions)).'" />'
        .'<polyline class="analytics-line analytics-line-users" points="'.adm_e($points($users)).'" />'
        .'</svg>'
        .'<div class="analytics-trend-axis"><span>'.adm_e($fmt($first)).'</span><span>'.adm_e($fmt($last)).'</span></div>'
        .'<div class="analytics-legend"><span><i class="sessions"></i>Sessões</span><span><i class="users"></i>Usuários</span></div>'
        .'</div>';
}

function adm_analytics_search_console_bridge(array $gaPages): array
{
    if(!adm_table_exists('search_console_metrics')) return ['rows'=>[],'summary'=>null,'last_sync'=>(string)adm_setting('sc_last_sync','')];

    $gaByPath=[];
    foreach($gaPages as $row){
        $path=(string)($row['pagePath']??'');
        if($path!=='') $gaByPath[$path]=$row;
    }

    $rows=[];
    try{
        $sql="SELECT page_url,clicks,impressions,ctr,position,period_start,period_end
              FROM search_console_metrics
              ORDER BY clicks DESC, impressions DESC
              LIMIT 15";
        foreach(adm_db()->query($sql)->fetchAll()?:[] as $r){
            $path=(string)(parse_url((string)$r['page_url'],PHP_URL_PATH)?:'/');
            $ga=$gaByPath[$path]??[];
            $rows[]=[
                'page_url'=>(string)$r['page_url'],
                'page_path'=>$path,
                'clicks'=>(float)$r['clicks'],
                'impressions'=>(float)$r['impressions'],
                'ctr'=>(float)$r['ctr'],
                'position'=>(float)$r['position'],
                'activeUsers'=>(float)($ga['activeUsers']??0),
                'screenPageViews'=>(float)($ga['screenPageViews']??0),
                'keyEvents'=>(float)($ga['keyEvents']??0),
            ];
        }
    }catch(Throwable $e){
        adm_log('ANALYTICS_SC_BRIDGE_ERROR',['error'=>$e->getMessage()]);
    }

    $summary=null;
    if(adm_table_exists('search_console_summary')){
        try{$summary=adm_db()->query('SELECT * FROM search_console_summary WHERE id=1')->fetch()?:null;}catch(Throwable){}
    }
    return ['rows'=>$rows,'summary'=>$summary,'last_sync'=>(string)adm_setting('sc_last_sync','')];
}

function adm_view_analytics(): void
{
    $cred=adm_analytics_oauth_credentials();
    $conn=adm_analytics_connection();
    $connected=!empty($conn['secret']['refresh_token']);
    $propertyId=trim((string)($conn['property_id']??''));
    $properties=[];$propertiesError='';
    $days=(int)($_GET['period']??adm_setting('analytics_default_period_days',28));
    if(!in_array($days,[7,28,90],true)) $days=28;
    $period=$days.'d';

    if($connected && $propertyId===''){
        try{$properties=adm_analytics_available_properties(false);}
        catch(Throwable $e){$propertiesError=$e->getMessage();}
    }

    $overview=adm_analytics_cache_get('overview',$period);
    if($connected && $propertyId!=='' && $overview===null){
        try{
            adm_analytics_sync_dashboard($days);
            $overview=adm_analytics_cache_get('overview',$period);
        }catch(Throwable $e){
            adm_log('ANALYTICS_PERIOD_AUTO_SYNC_ERROR',['days'=>$days,'error'=>$e->getMessage()]);
        }
    }

    $realtime=adm_analytics_cache_get('realtime','current');
    $overviewMetrics=is_array($overview['payload']['metrics']??null)?$overview['payload']['metrics']:[];
    $overviewPrevious=is_array($overview['payload']['previous']??null)?$overview['payload']['previous']:[];
    $changes=is_array($overview['payload']['changes']??null)?$overview['payload']['changes']:[];
    $realtimeMetrics=is_array($realtime['payload']['metrics']??null)?$realtime['payload']['metrics']:[];
    $trend=adm_analytics_view_rows('trend',$period);
    $acquisition=adm_analytics_view_rows('acquisition',$period);
    $devices=adm_analytics_view_rows('devices',$period);
    $cities=adm_analytics_view_rows('cities',$period);
    $events=adm_analytics_view_rows('events',$period);
    $pages=adm_analytics_view_rows('pages',$period);
    $insights=adm_analytics_insights($overview?:[],$acquisition,$pages);
    $bridge=adm_analytics_search_console_bridge($pages);

    ?>
    <div class="metric-grid">
      <?=adm_metric('Conexão',$connected?'Google conectado':'Pendente',$connected?'OAuth popup ativo':'Autorizar conta Google',$connected?'good':'warn')?>
      <?=adm_metric('Propriedade',$propertyId!==''?((string)($conn['property_name']??('GA4 '.$propertyId))):'Selecionar',$propertyId!==''?'ID '.$propertyId:'Nenhuma propriedade ativa',$propertyId!==''?'good':'warn')?>
      <?=adm_metric('Tempo real',$propertyId!==''?adm_analytics_num((float)($realtimeMetrics['activeUsers']??0)):'—','Usuários ativos agora',$propertyId!==''?'good':'neutral')?>
      <?=adm_metric('Última sincronização',(string)($conn['last_sync_at']??'—'),'Cache local · quota protegida','neutral')?>
    </div>

    <?php if(!$connected):?>
      <div class="dash-grid">
        <section class="panel span-2">
          <div class="panel-head"><div><span class="eyebrow">Analytics Intelligence · OAuth popup</span><h2>Conectar Google Analytics 4</h2></div><span class="pill <?=$cred['configured']?'on':'pending'?>"><?=$cred['configured']?'OAuth pronto':'Configurar OAuth'?></span></div>
          <p class="muted">A conexão abre em popup para evitar o bloqueio de callback do ambiente HostGator. O código volta por AJAX autenticado, o servidor troca pelo token e salva refresh token criptografado.</p>
          <?php if($cred['configured']):?>
            <button type="button" class="btn primary" data-analytics-popup-connect data-client-id="<?=adm_e((string)$cred['client_id'])?>" data-csrf="<?=adm_e(adm_csrf())?>">Conectar Google Analytics</button>
            <p class="muted" style="margin-top:10px">Credencial reutilizada de <?=adm_e((string)$cred['source'])?> · sem criar outro Client ID.</p>
          <?php else:?><div class="flash error">Client ID/Secret OAuth do Google não encontrados. Configure primeiro a credencial Google já usada pelo Search Console.</div><?php endif;?>
        </section>
        <section class="panel"><span class="eyebrow">Escopos preparados</span><h2>Analytics + Tag Manager</h2><div class="mini-list"><span>✓ Analytics leitura</span><span>✓ Analytics administração</span><span>✓ GTM leitura</span><span>✓ GTM containers</span><span>✓ GTM versões</span><span>✓ GTM publicação</span></div></section>
      </div>
    <?php elseif($propertyId===''):?>
      <div class="dash-grid">
        <section class="panel span-2">
          <div class="panel-head"><div><span class="eyebrow">Conta Google conectada</span><h2>Escolha a propriedade GA4</h2></div><span class="pill on"><?=count($properties)?> disponível(is)</span></div>
          <?php if($propertiesError):?><div class="flash error"><?=adm_e($propertiesError)?></div><?php endif;?>
          <?php if($properties):?>
            <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="analytics_select_property">
              <label><span>Propriedade Google Analytics</span><select name="analytics_property_id" required><option value="">Selecione…</option><?php foreach($properties as $p):?><option value="<?=adm_e((string)$p['property_id'])?>"><?=adm_e((string)$p['account_name'])?> · <?=adm_e((string)$p['property_name'])?> · <?=adm_e((string)$p['property_id'])?></option><?php endforeach;?></select></label>
              <div class="form-actions"><button class="btn primary">Selecionar e sincronizar</button></div>
            </form>
          <?php else:?><p class="muted">Nenhuma propriedade GA4 foi encontrada para a conta autorizada.</p><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="analytics_refresh_properties"><button class="btn ghost">Buscar propriedades novamente</button></form><?php endif;?>
        </section>
        <section class="panel"><span class="eyebrow">Segurança</span><h2>Token criptografado</h2><p class="muted">O refresh token fica protegido pelo mesmo cofre AES-256-GCM já usado pelo Admin. O navegador nunca recebe o Client Secret.</p></section>
      </div>
    <?php else:?>
      <section class="analytics-toolbar panel">
        <div><span class="eyebrow">Analytics Intelligence Plus</span><h2>Tráfego, comportamento e conversão em uma única leitura.</h2></div>
        <div class="analytics-toolbar-actions">
          <nav class="analytics-periods" aria-label="Período do Analytics">
            <?php foreach([7,28,90] as $p):?><a class="<?=$days===$p?'active':''?>" href="<?=adm_e(adm_url('analytics',['period'=>$p]))?>"><?=$p?> dias</a><?php endforeach;?>
          </nav>
          <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="analytics_sync"><input type="hidden" name="days" value="<?=$days?>"><button class="btn primary">Sincronizar agora</button></form>
        </div>
      </section>

      <div class="metric-grid" style="margin-top:14px">
        <?=adm_metric('Usuários ativos',adm_analytics_num((float)($overviewMetrics['activeUsers']??0)),adm_analytics_change_label(isset($changes['activeUsers'])?(float)$changes['activeUsers']:null).' vs anterior',adm_analytics_change_tone(isset($changes['activeUsers'])?(float)$changes['activeUsers']:null,true))?>
        <?=adm_metric('Sessões',adm_analytics_num((float)($overviewMetrics['sessions']??0)),adm_analytics_change_label(isset($changes['sessions'])?(float)$changes['sessions']:null).' vs anterior',adm_analytics_change_tone(isset($changes['sessions'])?(float)$changes['sessions']:null,true))?>
        <?=adm_metric('Visualizações',adm_analytics_num((float)($overviewMetrics['screenPageViews']??0)),adm_analytics_change_label(isset($changes['screenPageViews'])?(float)$changes['screenPageViews']:null).' vs anterior',adm_analytics_change_tone(isset($changes['screenPageViews'])?(float)$changes['screenPageViews']:null,true))?>
        <?=adm_metric('Engajamento',adm_analytics_percent((float)($overviewMetrics['engagementRate']??0)),adm_analytics_change_label(isset($changes['engagementRate'])?(float)$changes['engagementRate']:null).' vs anterior',adm_analytics_change_tone(isset($changes['engagementRate'])?(float)$changes['engagementRate']:null,true))?>
        <?=adm_metric('Eventos',adm_analytics_num((float)($overviewMetrics['eventCount']??0)),adm_analytics_change_label(isset($changes['eventCount'])?(float)$changes['eventCount']:null).' vs anterior',adm_analytics_change_tone(isset($changes['eventCount'])?(float)$changes['eventCount']:null,true))?>
        <?=adm_metric('Eventos principais',adm_analytics_num((float)($overviewMetrics['keyEvents']??0)),adm_analytics_change_label(isset($changes['keyEvents'])?(float)$changes['keyEvents']:null).' vs anterior',adm_analytics_change_tone(isset($changes['keyEvents'])?(float)$changes['keyEvents']:null,true))?>
      </div>

      <div class="dash-grid analytics-dashboard-grid" style="margin-top:14px">
        <section class="panel span-2">
          <div class="panel-head"><div><span class="eyebrow">Tendência · <?=$days?> dias</span><h2>Sessões e usuários por dia</h2></div></div>
          <?=adm_analytics_trend_svg($trend)?>
        </section>

        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">Tempo real</span><h2><?=adm_analytics_num((float)($realtimeMetrics['activeUsers']??0))?> usuário(s) ativo(s)</h2></div><span class="pill on">LIVE</span></div>
          <div class="mini-list"><span>Visualizações: <?=adm_analytics_num((float)($realtimeMetrics['screenPageViews']??0))?></span><span>Eventos principais: <?=adm_analytics_num((float)($realtimeMetrics['keyEvents']??0))?></span></div>
        </section>

        <section class="panel span-2">
          <div class="panel-head"><div><span class="eyebrow">Insights automáticos</span><h2>O que mudou e onde prestar atenção</h2></div><span class="pill on">SEM IA PAGA</span></div>
          <div class="analytics-insights"><?php foreach($insights as $item):?><article class="analytics-insight <?=adm_e((string)$item['tone'])?>"><strong><?=adm_e((string)$item['title'])?></strong><span><?=adm_e((string)$item['text'])?></span></article><?php endforeach;?></div>
        </section>

        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">Aquisição</span><h2>De onde vêm os acessos</h2></div></div>
          <?php if($acquisition):?><div class="analytics-bars"><?php $max=max(1.0,...array_map(static fn($r)=>(float)($r['sessions']??0),$acquisition)); foreach(array_slice($acquisition,0,8) as $r): $v=(float)($r['sessions']??0);?><div class="analytics-bar-row"><div><strong><?=adm_e((string)($r['sessionDefaultChannelGroup']??'—'))?></strong><span><?=adm_analytics_num($v)?> sessões · <?=adm_analytics_num((float)($r['keyEvents']??0))?> conv.</span></div><i><b style="width:<?=max(2,min(100,($v/$max)*100))?>%"></b></i></div><?php endforeach;?></div><?php else:?><p class="muted">Sem dados de aquisição para este período.</p><?php endif;?>
        </section>

        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">Dispositivos</span><h2>Desktop, mobile e tablet</h2></div></div>
          <?php if($devices):?><div class="table-wrap analytics-table-wrap"><table class="analytics-table analytics-table-compact"><thead><tr><th>Dispositivo</th><th>Sessões</th><th>Usuários</th><th>Conv.</th></tr></thead><tbody><?php foreach($devices as $r):?><tr><td><strong><?=adm_e(ucfirst((string)($r['deviceCategory']??'—')))?></strong></td><td><?=adm_analytics_num((float)($r['sessions']??0))?></td><td><?=adm_analytics_num((float)($r['activeUsers']??0))?></td><td><?=adm_analytics_num((float)($r['keyEvents']??0))?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
        </section>

        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">Localização</span><h2>Cidades com mais usuários</h2></div></div>
          <?php if($cities):?><div class="mini-list"><?php foreach(array_slice($cities,0,10) as $r):?><span><strong><?=adm_e((string)($r['city']??'—'))?></strong> · <?=adm_e((string)($r['country']??''))?> · <?=adm_analytics_num((float)($r['activeUsers']??0))?> usuários</span><?php endforeach;?></div><?php endif;?>
        </section>

        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">Eventos</span><h2>O que as pessoas fazem no site</h2></div></div>
          <?php if($events):?><div class="table-wrap analytics-table-wrap"><table class="analytics-table analytics-table-compact"><thead><tr><th>Evento</th><th>Disparos</th><th>Principal</th></tr></thead><tbody><?php foreach(array_slice($events,0,12) as $r):?><tr><td><strong><?=adm_e((string)($r['eventName']??'—'))?></strong></td><td><?=adm_analytics_num((float)($r['eventCount']??0))?></td><td><?=adm_analytics_num((float)($r['keyEvents']??0))?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
        </section>

        <section class="panel span-2 analytics-wide analytics-pages-panel">
          <div class="panel-head"><div><span class="eyebrow">Conteúdo · <?=$days?> dias</span><h2>Páginas em alta e queda</h2></div></div>
          <?php if($pages):?><div class="table-wrap analytics-table-wrap"><table class="analytics-table analytics-table-pages"><thead><tr><th>Página</th><th>Visualizações</th><th>Usuários</th><th>Conv.</th><th>Vs. anterior</th></tr></thead><tbody><?php foreach(array_slice($pages,0,15) as $r): $chg=$r['viewChange']??null;?><tr><td><strong><?=adm_e((string)($r['pageTitle']??'Sem título'))?></strong><small class="muted"><?=adm_e((string)($r['pagePath']??''))?></small></td><td><?=adm_analytics_num((float)($r['screenPageViews']??0))?></td><td><?=adm_analytics_num((float)($r['activeUsers']??0))?></td><td><?=adm_analytics_num((float)($r['keyEvents']??0))?></td><td><span class="pill <?=adm_analytics_change_tone($chg!==null?(float)$chg:null,true)?>"><?=adm_e(adm_analytics_change_label($chg!==null?(float)$chg:null))?></span></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
        </section>

        <section class="panel span-2 analytics-wide analytics-bridge-panel">
          <div class="panel-head"><div><span class="eyebrow">Google → Site → Conversão</span><h2>Search Console + Analytics</h2></div><span class="pill <?=!empty($bridge['rows'])?'on':'pending'?>"><?=!empty($bridge['rows'])?'CRUZAMENTO ATIVO':'SEM DADOS SC'?></span></div>
          <p class="muted">O Search Console mostra descoberta e clique no Google; o GA4 mostra o que aconteceu depois que a pessoa entrou no site. O bloco usa o último snapshot sincronizado do Search Console.</p>
          <?php if(!empty($bridge['summary'])):?><div class="analytics-bridge-summary"><span><strong><?=adm_analytics_num((float)$bridge['summary']['impressions'])?></strong> impressões Google</span><span><strong><?=adm_analytics_num((float)$bridge['summary']['clicks'])?></strong> cliques Google</span><span><strong><?=adm_analytics_percent((float)$bridge['summary']['ctr'])?></strong> CTR</span><span><strong><?=adm_analytics_num((float)$bridge['summary']['position'],1)?></strong> posição média</span></div><?php endif;?>
          <?php if(!empty($bridge['rows'])):?><div class="table-wrap analytics-table-wrap"><table class="analytics-table analytics-table-bridge"><thead><tr><th>Página</th><th>Impressões</th><th>Cliques</th><th>Usuários GA4</th><th>Visualizações</th><th>Conv.</th></tr></thead><tbody><?php foreach($bridge['rows'] as $r):?><tr><td><strong><?=adm_e((string)$r['page_path'])?></strong></td><td><?=adm_analytics_num((float)$r['impressions'])?></td><td><?=adm_analytics_num((float)$r['clicks'])?></td><td><?=adm_analytics_num((float)$r['activeUsers'])?></td><td><?=adm_analytics_num((float)$r['screenPageViews'])?></td><td><?=adm_analytics_num((float)$r['keyEvents'])?></td></tr><?php endforeach;?></tbody></table></div><?php else:?><p class="muted">Sincronize o Search Console para ativar o cruzamento por página.</p><?php endif;?>
        </section>

        <section class="panel">
          <span class="eyebrow">Conexão</span><h2><?=adm_e((string)($conn['property_name']??'Google Analytics'))?></h2>
          <div class="mini-list"><span>Property ID: <?=adm_e($propertyId)?></span><span>Conta: <?=adm_e((string)($conn['account_name']??'—'))?></span><span>OAuth: popup GIS</span><span>Cache: local</span><span>Search Console: <?=adm_e((string)($bridge['last_sync']?:'não sincronizado'))?></span></div>
          <details style="margin-top:14px"><summary>Gerenciar conexão</summary><div class="form-actions" style="margin-top:12px"><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="analytics_refresh_properties"><button class="btn ghost">Atualizar propriedades</button></form><form method="post" onsubmit="return confirm('Desconectar o Google Analytics deste workspace?')"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="analytics_disconnect"><button class="btn ghost">Desconectar</button></form></div></details>
        </section>
      </div>
    <?php endif;?>

    <?php if($cred['configured'] && !$connected):?>
      <script src="https://accounts.google.com/gsi/client" async defer></script>
      <script>
      (() => {
        const button=document.querySelector('[data-analytics-popup-connect]');
        if(!button) return;
        const original=button.textContent;
        const scope=<?=json_encode(adm_analytics_scope_string(),JSON_UNESCAPED_SLASHES)?>;
        const setState=(label,disabled=true)=>{button.textContent=label;button.disabled=disabled;};
        button.addEventListener('click', () => {
          if(!window.google?.accounts?.oauth2){setState('Carregando Google...',true);setTimeout(()=>{button.textContent=original;button.disabled=false;},1200);return;}
          const client=google.accounts.oauth2.initCodeClient({
            client_id:button.dataset.clientId,scope,ux_mode:'popup',prompt:'consent select_account',
            callback:async(response)=>{
              if(response.error){button.textContent=original;button.disabled=false;alert('Google OAuth: '+(response.error_description||response.error));return;}
              if(!response.code){button.textContent=original;button.disabled=false;alert('O Google não retornou o código de autorização.');return;}
              setState('Conectando...',true);
              try{
                const res=await fetch('/admin/api/analytics-oauth.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-Requested-With':'XmlHttpRequest'},body:JSON.stringify({csrf:button.dataset.csrf||'',code:response.code})});
                const data=await res.json().catch(()=>({ok:false,message:'Resposta inválida do servidor.'}));
                if(!res.ok || !data.ok) throw new Error(data.message||('HTTP '+res.status));
                window.location.href=data.redirect||window.location.href;
              }catch(err){button.textContent=original;button.disabled=false;alert('Não foi possível concluir a conexão: '+(err?.message||err));}
            },
            error_callback:(err)=>{button.textContent=original;button.disabled=false;if(err?.type!=='popup_closed') alert('Não foi possível abrir a autorização do Google.');}
          });
          setState('Aguardando Google...',true);client.requestCode();
        });
      })();
      </script>
    <?php endif;?>
    <?php
}
