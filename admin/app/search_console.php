<?php

declare(strict_types=1);

function adm_sc_data(): array {
    $i=adm_integration('search_console');
    $secret=[]; if(!empty($i['secret'])) { $x=json_decode((string)$i['secret'],true); if(is_array($x))$secret=$x; }
    return ['enabled'=>(bool)($i['enabled']??false),'config'=>$i['config']??[],'secret'=>$secret];
}
function adm_sc_save(array $config, array $secret, bool $enabled=true): void {
    adm_save_integration('search_console','Google Search Console',$enabled,$config,json_encode($secret,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
}
function adm_sc_callback_url(): string { return rtrim((string)adm_setting('site_url','https://cotativa.com'),'/').'/admin/oauth/search-console.php'; }
function adm_sc_auth_url(): string {
    $d=adm_sc_data(); $cid=trim((string)($d['config']['client_id']??'')); if($cid==='') throw new RuntimeException('Cadastre o Client ID do OAuth primeiro.');
    $state=bin2hex(random_bytes(18)); $_SESSION['sc_oauth_state']=$state;
    return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
      'client_id'=>$cid,'redirect_uri'=>adm_sc_callback_url(),'response_type'=>'code',
      'scope'=>'https://www.googleapis.com/auth/webmasters','access_type'=>'offline','prompt'=>'consent',
      'include_granted_scopes'=>'true','state'=>$state
    ]);
}
function adm_sc_token_post(array $params, ?string $tokenUrl=null): array {
    $tokenUrl=$tokenUrl?:'https://oauth2.googleapis.com/token';
    $ch=curl_init($tokenUrl); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($params),CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded'],CURLOPT_TIMEOUT=>25]);
    $body=curl_exec($ch); $err=curl_error($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if($body===false) throw new RuntimeException('Falha OAuth: '.$err); $j=json_decode((string)$body,true); if(!is_array($j))$j=[];
    if($code<200||$code>=300) throw new RuntimeException('OAuth Google: '.($j['error_description']??$j['error']??('HTTP '.$code))); return $j;
}
function adm_sc_oauth_callback(string $code,string $state): void {
    if(!$state||empty($_SESSION['sc_oauth_state'])||!hash_equals((string)$_SESSION['sc_oauth_state'],$state)) throw new RuntimeException('Estado OAuth inválido.'); unset($_SESSION['sc_oauth_state']);
    $d=adm_sc_data(); $cid=(string)($d['config']['client_id']??''); $cs=(string)($d['secret']['client_secret']??'');
    $t=adm_sc_token_post(['code'=>$code,'client_id'=>$cid,'client_secret'=>$cs,'redirect_uri'=>adm_sc_callback_url(),'grant_type'=>'authorization_code']);
    $secret=$d['secret']; $secret['access_token']=(string)($t['access_token']??''); $secret['expires_at']=time()+(int)($t['expires_in']??3600)-60; if(!empty($t['refresh_token']))$secret['refresh_token']=$t['refresh_token'];
    adm_sc_save($d['config'],$secret,true);
}
function adm_sc_auth_method(): string {
    $d=adm_sc_data();
    $method=(string)($d['config']['auth_method']??'');
    if($method==='service_account'||$method==='oauth') return $method;
    return !empty($d['secret']['service_account'])?'service_account':'oauth';
}
function adm_sc_service_account_email(): string {
    $d=adm_sc_data();
    return trim((string)($d['secret']['service_account']['client_email']??''));
}
function adm_sc_b64url(string $data): string {
    return rtrim(strtr(base64_encode($data),'+/','-_'),'=');
}
function adm_sc_service_account_access_token(): string {
    $d=adm_sc_data(); $s=$d['secret']; $sa=is_array($s['service_account']??null)?$s['service_account']:[];
    if(empty($sa['client_email'])||empty($sa['private_key'])) throw new RuntimeException('Conta de serviço do Search Console não configurada.');
    if(!empty($s['sa_access_token']) && (int)($s['sa_expires_at']??0)>time()+60) return (string)$s['sa_access_token'];

    $iat=time(); $tokenUrl=(string)($sa['token_uri']??'https://oauth2.googleapis.com/token');
    $header=adm_sc_b64url((string)json_encode(['alg'=>'RS256','typ'=>'JWT'],JSON_UNESCAPED_SLASHES));
    $claims=adm_sc_b64url((string)json_encode([
        'iss'=>(string)$sa['client_email'],
        'scope'=>'https://www.googleapis.com/auth/webmasters',
        'aud'=>$tokenUrl,
        'iat'=>$iat,
        'exp'=>$iat+3600,
    ],JSON_UNESCAPED_SLASHES));
    $unsigned=$header.'.'.$claims; $signature='';
    if(!openssl_sign($unsigned,$signature,(string)$sa['private_key'],OPENSSL_ALGO_SHA256)) throw new RuntimeException('Não foi possível assinar o JWT da conta de serviço.');
    $assertion=$unsigned.'.'.adm_sc_b64url($signature);
    $t=adm_sc_token_post([
        'grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion'=>$assertion
    ],$tokenUrl);
    $s['sa_access_token']=(string)($t['access_token']??'');
    $s['sa_expires_at']=time()+(int)($t['expires_in']??3600)-60;
    if($s['sa_access_token']==='') throw new RuntimeException('Google não retornou access token para a conta de serviço.');
    adm_sc_save($d['config'],$s,true);
    return $s['sa_access_token'];
}
function adm_sc_access_token(): string {
    if(adm_sc_auth_method()==='service_account') return adm_sc_service_account_access_token();
    $d=adm_sc_data(); $s=$d['secret']; if(!empty($s['access_token']) && (int)($s['expires_at']??0)>time()+30)return (string)$s['access_token'];
    if(empty($s['refresh_token'])) throw new RuntimeException('Search Console ainda não está conectado ao Google.');
    $t=adm_sc_token_post(['client_id'=>(string)($d['config']['client_id']??''),'client_secret'=>(string)($s['client_secret']??''),'refresh_token'=>(string)$s['refresh_token'],'grant_type'=>'refresh_token']);
    $s['access_token']=(string)($t['access_token']??''); $s['expires_at']=time()+(int)($t['expires_in']??3600)-60; adm_sc_save($d['config'],$s,true); return $s['access_token'];
}
function adm_sc_request(string $method,string $url,?array $payload=null): array {
    $token=adm_sc_access_token(); $ch=curl_init($url); $headers=['Authorization: Bearer '.$token,'Accept: application/json'];
    $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>35];
    if($payload!==null){$headers[]='Content-Type: application/json';$opts[CURLOPT_HTTPHEADER]=$headers;$opts[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);} curl_setopt_array($ch,$opts);
    $body=curl_exec($ch);$err=curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch); if($body===false)throw new RuntimeException('Search Console: '.$err);$j=json_decode((string)$body,true);if(!is_array($j))$j=[];if($code<200||$code>=300)throw new RuntimeException('Search Console: '.($j['error']['message']??('HTTP '.$code)));return $j;
}
function adm_sc_sites(): array { $j=adm_sc_request('GET','https://www.googleapis.com/webmasters/v3/sites'); return $j['siteEntry']??[]; }
function adm_sc_force_service_token_refresh(): void {
    if(adm_sc_auth_method()!=='service_account') return;
    $d=adm_sc_data(); $secret=$d['secret'];
    unset($secret['sa_access_token'],$secret['sa_expires_at']);
    adm_sc_save($d['config'],$secret,true);
}
function adm_sc_sitemaps_list(): array {
    $d=adm_sc_data(); $site=trim((string)($d['config']['site_url']??''));
    if($site==='') throw new RuntimeException('Propriedade Search Console não configurada.');
    $url='https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/sitemaps';
    $j=adm_sc_request('GET',$url);
    return is_array($j['sitemap']??null)?$j['sitemap']:[];
}
function adm_sc_sitemap_submit(string $sitemapUrl): void {
    $d=adm_sc_data(); $site=trim((string)($d['config']['site_url']??''));
    if($site==='') throw new RuntimeException('Propriedade Search Console não configurada.');
    if(trim($sitemapUrl)==='') throw new RuntimeException('URL do sitemap inválida.');
    // Força novo token para garantir o escopo webmasters de escrita.
    adm_sc_force_service_token_refresh();
    $url='https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/sitemaps/'.rawurlencode($sitemapUrl);
    adm_sc_request('PUT',$url);
}
function adm_sc_sitemap_status(string $sitemapUrl): ?array {
    foreach(adm_sc_sitemaps_list() as $row){
        if((string)($row['path']??'')===$sitemapUrl) return $row;
    }
    return null;
}
function adm_sc_is_indexed_result(string $verdict,string $coverage): bool {
    if(strtoupper(trim($verdict))==='PASS') return true;
    $c=mb_strtolower(trim($coverage),'UTF-8');
    $c=strtr($c,['á'=>'a','à'=>'a','ã'=>'a','â'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','õ'=>'o','ô'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c']);
    if($c==='') return false;
    if(str_contains($c,'nao indexad') || str_contains($c,'not indexed') || str_contains($c,'not on google')) return false;
    return str_contains($c,'indexada') || str_contains($c,'indexed');
}

function adm_sc_test_access(): array {
    $d=adm_sc_data(); $site=trim((string)($d['config']['site_url']??'sc-domain:cotativa.com'));
    $sites=adm_sc_sites(); $permission=''; $found=false;
    foreach($sites as $row){
        if((string)($row['siteUrl']??'')===$site){$found=true;$permission=(string)($row['permissionLevel']??'');break;}
    }
    if(!$found) throw new RuntimeException('A conta autenticada não possui acesso à propriedade '.$site.'.');
    return ['site'=>$site,'permission'=>$permission,'auth_method'=>adm_sc_auth_method(),'email'=>adm_sc_service_account_email()];
}
function adm_sc_sync(int $days=28): array {
    $d=adm_sc_data(); $site=trim((string)($d['config']['site_url']??'')); if($site==='')throw new RuntimeException('Selecione a propriedade do Search Console.');
    $end=date('Y-m-d',strtotime('-2 days'));$start=date('Y-m-d',strtotime($end.' -'.($days-1).' days'));$base='https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/searchAnalytics/query';
    $sum=adm_sc_request('POST',$base,['startDate'=>$start,'endDate'=>$end,'rowLimit'=>1]);$r=$sum['rows'][0]??[];
    adm_db()->prepare("INSERT INTO search_console_summary(id,clicks,impressions,ctr,position,period_start,period_end,updated_at) VALUES(1,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE clicks=VALUES(clicks),impressions=VALUES(impressions),ctr=VALUES(ctr),position=VALUES(position),period_start=VALUES(period_start),period_end=VALUES(period_end),updated_at=NOW()")
      ->execute([(float)($r['clicks']??0),(float)($r['impressions']??0),(float)($r['ctr']??0),(float)($r['position']??0),$start,$end]);
    $res=adm_sc_request('POST',$base,['startDate'=>$start,'endDate'=>$end,'dimensions'=>['page'],'rowLimit'=>25000]);$rows=$res['rows']??[];
    $find=adm_db()->prepare('SELECT id FROM pages WHERE canonical=? OR route=? LIMIT 1');
    $up=adm_db()->prepare("INSERT INTO search_console_metrics(page_id,page_url,clicks,impressions,ctr,position,period_start,period_end,updated_at) VALUES(?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE page_id=VALUES(page_id),clicks=VALUES(clicks),impressions=VALUES(impressions),ctr=VALUES(ctr),position=VALUES(position),period_start=VALUES(period_start),period_end=VALUES(period_end),updated_at=NOW()");
    $siteBase=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/'); $n=0;
    foreach($rows as $row){$url=(string)($row['keys'][0]??'');if($url==='')continue;$path=parse_url($url,PHP_URL_PATH)?:'/';$find->execute([$url,$path]);$pid=$find->fetchColumn()?:null;$up->execute([$pid,$url,(float)($row['clicks']??0),(float)($row['impressions']??0),(float)($row['ctr']??0),(float)($row['position']??0),$start,$end]);$n++;}
    adm_set_setting('sc_last_sync',adm_now()); return ['rows'=>$n,'start'=>$start,'end'=>$end];
}
function adm_sc_inspect_page(int $pageId): array {
    $st=adm_db()->prepare('SELECT * FROM pages WHERE id=?');$st->execute([$pageId]);$p=$st->fetch();if(!$p)throw new RuntimeException('Página não encontrada.');$d=adm_sc_data();$site=(string)($d['config']['site_url']??'');if($site==='')throw new RuntimeException('Propriedade Search Console não configurada.');$url=(string)$p['canonical'];
    $j=adm_sc_request('POST','https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',['inspectionUrl'=>$url,'siteUrl'=>$site,'languageCode'=>'pt-BR']);$idx=$j['inspectionResult']['indexStatusResult']??[];
    $last=!empty($idx['lastCrawlTime'])?date('Y-m-d H:i:s',strtotime((string)$idx['lastCrawlTime'])):null;
    $sql="INSERT INTO indexation_status(page_id,state,verdict,coverage_state,indexing_state,page_fetch_state,last_crawl_at,google_canonical,user_canonical,source,last_checked_at,raw_json) VALUES(?,?,?,?,?,?,?,?,?,'search_console',NOW(),?) ON DUPLICATE KEY UPDATE state=VALUES(state),verdict=VALUES(verdict),coverage_state=VALUES(coverage_state),indexing_state=VALUES(indexing_state),page_fetch_state=VALUES(page_fetch_state),last_crawl_at=VALUES(last_crawl_at),google_canonical=VALUES(google_canonical),user_canonical=VALUES(user_canonical),source='search_console',last_checked_at=NOW(),raw_json=VALUES(raw_json)";
    adm_db()->prepare($sql)->execute([$pageId,(string)($idx['coverageState']??''),(string)($idx['verdict']??''),(string)($idx['coverageState']??''),(string)($idx['indexingState']??''),(string)($idx['pageFetchState']??''),$last,(string)($idx['googleCanonical']??''),(string)($idx['userCanonical']??''),json_encode($j,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    if(function_exists('adm_indexation_record_inspection')) adm_indexation_record_inspection($pageId,$idx);
    return $idx;
}
