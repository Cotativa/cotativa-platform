<?php

declare(strict_types=1);

/**
 * Cotativa Site Intelligence · Local Fallback Engine
 *
 * Contingency crawler used only when the remote SiteOne/GitHub Actions path
 * cannot execute. It keeps diagnostics available with a smaller, explicit
 * scope and never pretends to be the full SiteOne engine.
 */

function adm_site_intelligence_local_available(): bool
{
    return (bool)adm_setting('site_intelligence_local_fallback_enabled',true)
        && function_exists('curl_init')
        && class_exists('DOMDocument');
}

function adm_site_intelligence_local_page_limit(array $scan): int
{
    $mode=(string)($scan['mode']??'prospect');
    $origin=(string)($scan['origin']??'manual');
    $configured=$origin==='public'
        ?max(4,min(12,(int)adm_setting('site_intelligence_local_public_limit',8)))
        :match($mode){
            'client'=>max(6,min(25,(int)adm_setting('site_intelligence_local_client_limit',15))),
            'recheck'=>max(6,min(20,(int)adm_setting('site_intelligence_local_recheck_limit',12))),
            default=>max(5,min(15,(int)adm_setting('site_intelligence_local_prospect_limit',10))),
        };
    $scanLimit=max(1,(int)($scan['url_limit']??$configured));
    return max(1,min($configured,$scanLimit));
}

function adm_site_intelligence_local_resolve_url(string $base,string $href): string
{
    $href=trim(html_entity_decode($href,ENT_QUOTES|ENT_HTML5,'UTF-8'));
    if($href===''||str_starts_with($href,'#')||preg_match('#^(?:mailto|tel|javascript|data):#i',$href)) return '';
    if(preg_match('#^https?://#i',$href)) return $href;
    $bp=parse_url($base);
    if(!is_array($bp)||empty($bp['scheme'])||empty($bp['host'])) return '';
    if(str_starts_with($href,'//')) return (string)$bp['scheme'].':'.$href;
    $origin=(string)$bp['scheme'].'://'.(string)$bp['host'].(isset($bp['port'])?':'.(int)$bp['port']:'');
    if(str_starts_with($href,'/')) return $origin.$href;

    $path=(string)($bp['path']??'/');
    $dir=preg_replace('#/[^/]*$#','/',$path)?:'/';
    $combined=$dir.$href;
    $segments=[];
    foreach(explode('/',$combined) as $segment){
        if($segment===''||$segment==='.') continue;
        if($segment==='..'){array_pop($segments);continue;}
        $segments[]=$segment;
    }
    return $origin.'/'.implode('/',$segments);
}

function adm_site_intelligence_local_same_site(string $url,string $rootHost): bool
{
    $host=strtolower((string)(parse_url($url,PHP_URL_HOST)??''));
    if($host==='') return false;
    return adm_site_intelligence_host_key($host)===adm_site_intelligence_host_key($rootHost);
}

function adm_site_intelligence_local_clean_url(string $url,string $rootHost): string
{
    $parts=parse_url($url);
    if(!is_array($parts)) return '';
    $scheme=strtolower((string)($parts['scheme']??''));
    $host=strtolower((string)($parts['host']??''));
    if(!in_array($scheme,['http','https'],true)||$host===''||!adm_site_intelligence_local_same_site($url,$rootHost)) return '';
    $path=(string)($parts['path']??'/');
    if($path==='') $path='/';
    if(preg_match('/\.(?:jpg|jpeg|png|gif|webp|svg|ico|pdf|zip|rar|7z|mp4|mp3|avi|mov|css|js|xml|json|woff2?|ttf|eot)$/i',$path)) return '';
    $port=isset($parts['port'])?':'.(int)$parts['port']:'';
    return $scheme.'://'.$host.$port.$path;
}

function adm_site_intelligence_local_fetch(string $url,int $depth=0): array
{
    $info=adm_site_intelligence_normalize_url($url);
    if(!function_exists('curl_init')) throw new RuntimeException('cURL não está disponível para o fallback local.');

    // Fresh DNS lookup, immediate public-IP verification, then pin the socket.
    // Never let libcurl perform a second uncontrolled DNS lookup.
    $host=(string)$info['host'];
    $ips=adm_site_intelligence_public_dns_ips($host);
    $scheme=(string)$info['scheme'];
    $port=(int)(parse_url((string)$info['url'],PHP_URL_PORT)?:($scheme==='https'?443:80));
    $resolvedIp=(string)$ips[0];
    $resolveEntry=$host.':'.$port.':'.(str_contains($resolvedIp,':')?'['.$resolvedIp.']':$resolvedIp);

    $headers=[];$body='';$maxBody=700000;
    $ch=curl_init($info['url']);
    $opts=[];
    // Literal IP URLs are already validated and do not require DNS pinning.
    if(!filter_var(trim($host,'[]'),FILTER_VALIDATE_IP)){
        $opts[CURLOPT_RESOLVE]=[$resolveEntry];
    }
    curl_setopt_array($ch,$opts+ [
        CURLOPT_RETURNTRANSFER=>false,
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>5,
        CURLOPT_TIMEOUT=>12,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_ENCODING=>'',
        CURLOPT_USERAGENT=>'Cotativa-LocalAudit/1.0 (+https://cotativa.com)',
        CURLOPT_HTTPHEADER=>[
            'Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.2',
            'Accept-Language: pt-BR,pt;q=0.9,en;q=0.4',
        ],
        CURLOPT_HEADERFUNCTION=>static function($ch,string $line) use (&$headers): int {
            $len=strlen($line);
            $line=trim($line);
            if($line===''||!str_contains($line,':')) return $len;
            [$name,$value]=array_map('trim',explode(':',$line,2));
            $headers[strtolower($name)]=$value;
            return $len;
        },
        CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk) use (&$body,$maxBody): int {
            $len=strlen($chunk);
            $remaining=$maxBody-strlen($body);
            if($remaining>0) $body.=substr($chunk,0,$remaining);
            return $len;
        },
    ]);
    // Restrict protocol types even if malformed URLs or redirects are supplied.
    if(defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')){
        curl_setopt($ch,CURLOPT_PROTOCOLS,CURLPROTO_HTTP|CURLPROTO_HTTPS);
    }
    $ok=curl_exec($ch);
    $error=(string)curl_error($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    $contentType=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
    $elapsed=(float)curl_getinfo($ch,CURLINFO_TOTAL_TIME);
    $size=(int)round((float)curl_getinfo($ch,CURLINFO_SIZE_DOWNLOAD));
    $redirect=(string)curl_getinfo($ch,CURLINFO_REDIRECT_URL);
    curl_close($ch);

    if($ok===false && $body===''){
        return [
            'ok'=>false,'url'=>$info['url'],'status'=>$code,'content_type'=>$contentType,'body'=>'',
            'headers'=>$headers,'elapsed'=>$elapsed,'size'=>$size,'redirects'=>$depth,'error'=>$error!==''?$error:'Falha de conexão',
        ];
    }

    if($code>=300&&$code<400&&$depth<3){
        $location=trim((string)($headers['location']??$redirect));
        if($location!==''){
            $next=adm_site_intelligence_local_resolve_url($info['url'],$location);
            if($next!==''){
                try{
                    $nextInfo=adm_site_intelligence_normalize_url($next);
                    $out=adm_site_intelligence_local_fetch($nextInfo['url'],$depth+1);
                    $out['redirects']=max((int)($out['redirects']??0),$depth+1);
                    return $out;
                }catch(Throwable){}
            }
        }
    }

    return [
        'ok'=>$code>=200&&$code<400&&$body!=='',
        'url'=>$info['url'],
        'status'=>$code,
        'content_type'=>$contentType,
        'body'=>$body,
        'headers'=>$headers,
        'elapsed'=>$elapsed,
        'size'=>$size>0?$size:strlen($body),
        'redirects'=>$depth,
        'error'=>$code>=400?'HTTP '.$code:$error,
    ];
}

function adm_site_intelligence_local_meta(DOMXPath $xp,string $name): string
{
    $q='//meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="'.strtolower($name).'"]/@content';
    $nodes=$xp->query($q);
    return ($nodes&&$nodes->length)?trim((string)$nodes->item(0)->nodeValue):'';
}

function adm_site_intelligence_local_analyze_html(string $url,string $html,string $rootHost): array
{
    $dom=new DOMDocument();
    $old=libxml_use_internal_errors(true);
    @$dom->loadHTML($html,LIBXML_NOWARNING|LIBXML_NOERROR|LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($old);
    $xp=new DOMXPath($dom);

    $title='';
    $nodes=$xp->query('//title');
    if($nodes&&$nodes->length) $title=trim((string)$nodes->item(0)->textContent);
    $description=adm_site_intelligence_local_meta($xp,'description');
    $viewport=adm_site_intelligence_local_meta($xp,'viewport')!=='';
    $robots=strtolower(adm_site_intelligence_local_meta($xp,'robots'));
    $indexable=!str_contains($robots,'noindex');

    $h1Nodes=$xp->query('//h1');
    $h1Count=$h1Nodes?$h1Nodes->length:0;
    $h1=$h1Count>0?trim((string)$h1Nodes->item(0)->textContent):'';

    $canonical='';
    $canonNodes=$xp->query('//link[contains(concat(" ",normalize-space(translate(@rel,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"))," ")," canonical ")]/@href');
    if($canonNodes&&$canonNodes->length) $canonical=trim((string)$canonNodes->item(0)->nodeValue);
    $canonicalResolved=$canonical!==''?adm_site_intelligence_local_resolve_url($url,$canonical):'';

    $schemaNodes=$xp->query('//script[contains(translate(@type,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"ld+json")]');
    $schema=$schemaNodes&&$schemaNodes->length>0;

    $images=$xp->query('//img');
    $imageCount=$images?$images->length:0;
    $missingAlt=0;
    if($images){
        foreach($images as $img){
            if(!$img instanceof DOMElement) continue;
            if(!$img->hasAttribute('alt')) $missingAlt++;
        }
    }

    $lang='';
    $htmlNodes=$xp->query('/html');
    if($htmlNodes&&$htmlNodes->length&&$htmlNodes->item(0) instanceof DOMElement){
        $lang=trim((string)$htmlNodes->item(0)->getAttribute('lang'));
    }

    $lower=mb_strtolower($html,'UTF-8');
    $analytics=str_contains($lower,'googletagmanager.com')
        || str_contains($lower,'gtag(')
        || str_contains($lower,'google-analytics.com')
        || str_contains($lower,'connect.facebook.net')
        || str_contains($lower,'fbq(');
    $whatsapp=str_contains($lower,'wa.me/')
        || str_contains($lower,'api.whatsapp.com')
        || str_contains($lower,'whatsapp');
    $tel=str_contains($lower,'tel:');
    $forms=str_contains($lower,'<form');
    $conversion=$whatsapp||$tel||$forms;

    $links=[];$external=0;
    $aNodes=$xp->query('//a[@href]');
    if($aNodes){
        foreach($aNodes as $a){
            if(!$a instanceof DOMElement) continue;
            $href=trim((string)$a->getAttribute('href'));
            $resolved=adm_site_intelligence_local_resolve_url($url,$href);
            if($resolved==='') continue;
            if(adm_site_intelligence_local_same_site($resolved,$rootHost)){
                $clean=adm_site_intelligence_local_clean_url($resolved,$rootHost);
                if($clean!=='') $links[]=$clean;
            }else{
                $scheme=strtolower((string)(parse_url($resolved,PHP_URL_SCHEME)??''));
                if(in_array($scheme,['http','https'],true)) $external++;
            }
        }
    }

    return [
        'title'=>mb_substr($title,0,300),
        'description'=>mb_substr($description,0,500),
        'viewport'=>$viewport,
        'robots'=>$robots,
        'indexable'=>$indexable,
        'h1'=>mb_substr($h1,0,300),
        'h1_count'=>$h1Count,
        'canonical'=>$canonical,
        'canonical_resolved'=>$canonicalResolved,
        'schema'=>$schema,
        'image_count'=>$imageCount,
        'missing_alt'=>$missingAlt,
        'lang'=>$lang,
        'analytics'=>$analytics,
        'whatsapp'=>$whatsapp,
        'tel'=>$tel,
        'forms'=>$forms,
        'conversion'=>$conversion,
        'links'=>array_values(array_unique($links)),
        'external_links'=>$external,
    ];
}

function adm_site_intelligence_local_event(int $scanId,string $url,int $status,float $elapsed,int $size,int $done,int $total): void
{
    if(!adm_table_exists('site_intelligence_scan_events')) return;
    try{
        $payload=[
            'type'=>'url','url'=>$url,'status'=>$status,'contentType'=>'HTML',
            'timeMs'=>(int)round($elapsed*1000),'size'=>$size,'done'=>$done,'total'=>$total,
            'provider'=>'cotativa_local'
        ];
        $json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE)?:'{}';
        adm_db()->prepare("INSERT IGNORE INTO site_intelligence_scan_events(
            scan_id,request_id,event_hash,event_type,event_label,url,status_code,content_type,done_count,total_count,time_ms,size_bytes,payload_json,created_at
        ) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())")->execute([
            $scanId,'local-'.$scanId,hash('sha256',$json),'url',$status.' · HTML',$url,$status,'HTML',
            $done,$total,(int)round($elapsed*1000),$size,$json
        ]);
    }catch(Throwable $e){
        adm_log('SITE_INTELLIGENCE_LOCAL_EVENT_ERROR',['scan_id'=>$scanId,'error'=>mb_substr($e->getMessage(),0,400)]);
    }
}

function adm_site_intelligence_local_queue(int $scanId,string $reason='GitHub Actions indisponível'): array
{
    if(!adm_site_intelligence_local_available()) throw new RuntimeException('Fallback técnico local indisponível neste servidor.');
    $scan=adm_site_intelligence_scan_row($scanId);
    if(!$scan) throw new RuntimeException('Scan não encontrado para fallback local.');
    if(in_array((string)($scan['status']??''),['done','superseded'],true)){
        return ['queued'=>false,'scan_id'=>$scanId,'status'=>(string)$scan['status']];
    }

    $existing=0;
    try{
        $st=adm_db()->prepare("SELECT id FROM jobs
            WHERE type='site_intelligence_local_fallback'
              AND status IN ('pending','retry','processing')
              AND JSON_EXTRACT(payload_json,'$.scan_id')=?
            ORDER BY id DESC LIMIT 1");
        $st->execute([$scanId]);$existing=(int)($st->fetchColumn()?:0);
    }catch(Throwable){}

    $message='Cotativa Local ativo: auditoria HTTP/HTML em escopo reduzido, sem depender de runners privados.';
    adm_db()->prepare("UPDATE site_intelligence_scans SET
        status='running',provider='cotativa_local',request_id=NULL,
        progress_percent=34,progress_stage='Fallback técnico local',progress_message=?,
        last_error=NULL,updated_at=NOW()
        WHERE id=? AND status NOT IN ('done','superseded')")
        ->execute([$message,$scanId]);

    if($existing>0){
        try{
            adm_db()->prepare("UPDATE jobs SET
                priority=LEAST(priority,5),run_after=NOW(),updated_at=NOW()
                WHERE id=? AND status IN ('pending','retry')")->execute([$existing]);
        }catch(Throwable){}
        if(function_exists('adm_operation_wake_worker')) adm_operation_wake_worker($existing);
        return ['queued'=>false,'scan_id'=>$scanId,'job_id'=>$existing,'status'=>'running','deduplicated'=>true];
    }

    $payload=json_encode(['scan_id'=>$scanId,'reason'=>$reason],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,
        progress_percent,progress_stage,progress_message,progress_updated_at,created_at,updated_at)
        VALUES('site_intelligence_local_fallback',?,'pending',5,0,2,NOW(),10,'Fallback Site Intelligence',
        'Preparando auditoria local com escopo reduzido.',NOW(),NOW(),NOW())")->execute([$payload]);
    $jobId=(int)adm_db()->lastInsertId();

    adm_log('SITE_INTELLIGENCE_LOCAL_FALLBACK_QUEUED',[
        'scan_id'=>$scanId,'job_id'=>$jobId,'reason'=>mb_substr($reason,0,500)
    ]);
    if(function_exists('adm_operation_wake_worker')) adm_operation_wake_worker($jobId);
    return ['queued'=>true,'scan_id'=>$scanId,'job_id'=>$jobId,'status'=>'running'];
}


function adm_site_intelligence_local_watchdog(int $scanId): array
{
    if($scanId<=0) return ['ok'=>false,'reason'=>'invalid_scan'];
    $scan=adm_site_intelligence_scan_row($scanId);
    if(!$scan) return ['ok'=>false,'reason'=>'scan_not_found'];
    if((string)($scan['provider']??'')!=='cotativa_local' || (string)($scan['status']??'')!=='running'){
        return ['ok'=>true,'action'=>'noop','status'=>(string)($scan['status']??''),'provider'=>(string)($scan['provider']??'')];
    }

    $db=adm_db();
    $job=null;
    try{
        $st=$db->prepare("SELECT * FROM jobs
            WHERE type='site_intelligence_local_fallback'
              AND JSON_EXTRACT(payload_json,'$.scan_id')=?
              AND status IN ('pending','retry','processing')
            ORDER BY id DESC LIMIT 1");
        $st->execute([$scanId]);
        $job=$st->fetch()?:null;
    }catch(Throwable $e){
        adm_log('SITE_INTELLIGENCE_LOCAL_WATCHDOG_LOOKUP_ERROR',[
            'scan_id'=>$scanId,'error'=>mb_substr($e->getMessage(),0,500)
        ]);
    }

    $action='wake';
    if($job && (string)$job['status']==='processing'){
        $lockedAt=strtotime((string)($job['locked_at']??''))?:0;
        $progressAt=strtotime((string)($job['progress_updated_at']??''))?:0;
        $freshAt=max($lockedAt,$progressAt);
        if($freshAt>0 && time()-$freshAt<300){
            return ['ok'=>true,'action'=>'processing','job_id'=>(int)$job['id']];
        }
        try{
            $db->prepare("UPDATE jobs SET
                status='retry',run_after=NOW(),locked_at=NULL,last_error=NULL,
                progress_stage='Recuperando fallback local',
                progress_message='Execução local sem progresso detectada; retomada automática solicitada.',
                progress_updated_at=NOW(),updated_at=NOW()
                WHERE id=? AND status='processing'")
                ->execute([(int)$job['id']]);
            $job['status']='retry';
            $action='recover_stale_processing';
            adm_log('SITE_INTELLIGENCE_LOCAL_WATCHDOG_RECOVERED_STALE',[
                'scan_id'=>$scanId,'job_id'=>(int)$job['id'],'stale_seconds'=>$freshAt>0?time()-$freshAt:null
            ]);
        }catch(Throwable $e){
            adm_log('SITE_INTELLIGENCE_LOCAL_WATCHDOG_RECOVER_ERROR',[
                'scan_id'=>$scanId,'job_id'=>(int)$job['id'],'error'=>mb_substr($e->getMessage(),0,500)
            ]);
        }
    }

    if(!$job){
        try{
            $payload=json_encode([
                'scan_id'=>$scanId,
                'reason'=>'Watchdog: fallback local sem job ativo.'
            ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            $db->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,
                progress_percent,progress_stage,progress_message,progress_updated_at,created_at,updated_at)
                VALUES('site_intelligence_local_fallback',?,'pending',5,0,3,NOW(),10,
                'Fallback Site Intelligence','Watchdog recriou a execução local.',NOW(),NOW(),NOW())")
                ->execute([$payload]);
            $job=[
                'id'=>(int)$db->lastInsertId(),
                'status'=>'pending',
            ];
            $action='recreate_job';
            adm_log('SITE_INTELLIGENCE_LOCAL_WATCHDOG_RECREATED',[
                'scan_id'=>$scanId,'job_id'=>(int)$job['id']
            ]);
        }catch(Throwable $e){
            return ['ok'=>false,'reason'=>'job_create_failed','error'=>$e->getMessage()];
        }
    }else{
        try{
            $db->prepare("UPDATE jobs SET
                priority=LEAST(priority,5),run_after=NOW(),
                progress_stage=CASE WHEN status='processing' THEN progress_stage ELSE 'Fallback pronto para executar' END,
                progress_message=CASE WHEN status='processing' THEN progress_message ELSE 'Diagnóstico local priorizado pelo watchdog.' END,
                progress_updated_at=NOW(),updated_at=NOW()
                WHERE id=? AND status IN ('pending','retry')")
                ->execute([(int)$job['id']]);
        }catch(Throwable){}
    }

    $jobId=(int)($job['id']??0);
    $woke=false;
    if($jobId>0 && function_exists('adm_operation_wake_worker')){
        try{$woke=adm_operation_wake_worker($jobId);}catch(Throwable){}
    }
    if(!$woke && function_exists('adm_operation_wake_worker_full')){
        try{$woke=adm_operation_wake_worker_full('site-intelligence-local-watchdog');}catch(Throwable){}
    }

    try{
        $db->prepare("UPDATE site_intelligence_scans SET
            progress_percent=GREATEST(progress_percent,35),
            progress_stage='Cotativa Local · aguardando execução',
            progress_message=?,
            updated_at=NOW()
            WHERE id=? AND status='running' AND provider='cotativa_local'")
            ->execute([
                $woke
                    ?'Worker local acionado automaticamente; a auditoria começará nesta execução.'
                    :'Fallback preservado e priorizado; o watchdog continuará tentando acionar o Worker.',
                $scanId
            ]);
    }catch(Throwable){}

    return [
        'ok'=>true,'action'=>$action,'job_id'=>$jobId,'woke'=>$woke
    ];
}


function adm_site_intelligence_local_fallback_run(int $scanId): array
{
    $scan=adm_site_intelligence_scan_row($scanId);
    if(!$scan) throw new RuntimeException('Scan não encontrado para auditoria local.');
    if((string)($scan['status']??'')==='superseded') return ['status'=>'superseded','scan_id'=>$scanId];
    if((string)($scan['status']??'')==='done') return ['status'=>'done','scan_id'=>$scanId,'cached'=>true];

    $pageLimit=adm_site_intelligence_local_page_limit($scan);
    $target=adm_site_intelligence_normalize_url((string)$scan['target_url']);
    $rootHost=(string)$target['host'];
    $queue=[$target['url']];
    $seen=[];$pages=[];$results=[];$seoRows=[];$headingRows=[];

    $counts=[
        'html'=>0,'http_errors'=>0,'redirects'=>0,'missing_title'=>0,'bad_title'=>0,
        'missing_desc'=>0,'bad_desc'=>0,'missing_h1'=>0,'multi_h1'=>0,
        'missing_canonical'=>0,'canonical_mismatch'=>0,'missing_alt_pages'=>0,
        'missing_viewport'=>0,'missing_schema'=>0,'missing_analytics'=>0,
        'missing_conversion'=>0,'missing_lang'=>0,'external_links'=>0,'slow_pages'=>0
    ];
    $elapsedSum=0.0;$bytes=0;$homeHeaders=[];$homeScheme=(string)$target['scheme'];

    try{
        adm_db()->prepare("UPDATE site_intelligence_scans SET
            status='running',provider='cotativa_local',request_id=NULL,progress_percent=38,
            progress_stage='Mapeando site localmente',
            progress_message='Fallback ativo: coletando páginas HTML e sinais técnicos diretamente pela Cotativa.',
            started_at=COALESCE(started_at,NOW()),updated_at=NOW()
            WHERE id=? AND status<>'superseded'")->execute([$scanId]);

        while($queue&&count($seen)<$pageLimit){
            $url=array_shift($queue);
            if(isset($seen[$url])) continue;
            $seen[$url]=true;
            $fetch=adm_site_intelligence_local_fetch($url);
            $done=count($seen);
            $status=(int)($fetch['status']??0);
            $elapsed=(float)($fetch['elapsed']??0);
            $size=(int)($fetch['size']??0);
            $elapsedSum+=$elapsed;$bytes+=$size;
            if($done===1){
                $homeHeaders=(array)($fetch['headers']??[]);
                $homeScheme=strtolower((string)(parse_url((string)($fetch['url']??$url),PHP_URL_SCHEME)??$homeScheme));
            }
            if((int)($fetch['redirects']??0)>0) $counts['redirects']+=(int)$fetch['redirects'];
            if($status>=400||empty($fetch['ok'])) $counts['http_errors']++;
            if($elapsed>=2.0) $counts['slow_pages']++;

            $contentType=strtolower((string)($fetch['content_type']??''));
            $html=(string)($fetch['body']??'');
            $isHtml=$html!==''&&(str_contains($contentType,'html')||stripos($html,'<html')!==false||stripos($html,'<!doctype')!==false);
            $analysis=[];
            if($isHtml){
                $analysis=adm_site_intelligence_local_analyze_html((string)($fetch['url']??$url),$html,$rootHost);
                $counts['html']++;
                if($analysis['indexable']){
                    if($analysis['title']==='')$counts['missing_title']++;
                    elseif(mb_strlen((string)$analysis['title'])<10||mb_strlen((string)$analysis['title'])>60)$counts['bad_title']++;
                    if($analysis['description']==='')$counts['missing_desc']++;
                    elseif(mb_strlen((string)$analysis['description'])<50||mb_strlen((string)$analysis['description'])>160)$counts['bad_desc']++;
                    if((int)$analysis['h1_count']===0)$counts['missing_h1']++;
                    elseif((int)$analysis['h1_count']>1)$counts['multi_h1']++;
                    if(trim((string)$analysis['canonical'])==='')$counts['missing_canonical']++;
                    elseif((string)$analysis['canonical_resolved']!==''){
                        $canonHost=(string)(parse_url((string)$analysis['canonical_resolved'],PHP_URL_HOST)??'');
                        if($canonHost!==''&&adm_site_intelligence_host_key($canonHost)!==adm_site_intelligence_host_key($rootHost)) $counts['canonical_mismatch']++;
                    }
                }
                if((int)$analysis['missing_alt']>0)$counts['missing_alt_pages']++;
                if(!$analysis['viewport'])$counts['missing_viewport']++;
                if(!$analysis['schema'])$counts['missing_schema']++;
                if(!$analysis['analytics'])$counts['missing_analytics']++;
                if(!$analysis['conversion'])$counts['missing_conversion']++;
                if(trim((string)$analysis['lang'])==='')$counts['missing_lang']++;
                $counts['external_links']+=(int)$analysis['external_links'];

                foreach((array)$analysis['links'] as $link){
                    if(count($seen)+count($queue)>=$pageLimit*3) break;
                    if(!isset($seen[$link])&&!in_array($link,$queue,true)) $queue[]=$link;
                }

                $path=(string)(parse_url((string)($fetch['url']??$url),PHP_URL_PATH)??'/');
                $query=(string)(parse_url((string)($fetch['url']??$url),PHP_URL_QUERY)??'');
                if($query!=='')$path.='?'.$query;
                $seoRows[]=[
                    'urlPathAndQuery'=>$path,
                    'title'=>(string)$analysis['title'],
                    'description'=>(string)$analysis['description'],
                    'h1'=>(string)$analysis['h1'],
                    'robotsIndex'=>$analysis['indexable']?'1':'0',
                    'deniedByRobotsTxt'=>'false',
                ];
                $headingRows[]=[
                    'urlPathAndQuery'=>$path,
                    'headings'=>str_repeat('<h1></h1>',max(0,(int)$analysis['h1_count'])),
                    'headingsErrorsCount'=>0,
                ];
            }

            $extras=['CotCanonical'=>(string)($analysis['canonical']??'')];
            if($done===1 && $status>=200 && $status<400){
                // Evidence attached to the HOME response only; never extrapolate
                // missing headers to all crawled pages or call them vulnerabilities.
                $expected=['content-security-policy','x-content-type-options',
                    'x-frame-options','referrer-policy','strict-transport-security'];
                $present=[];$missing=[];
                foreach($expected as $header){
                    if($header==='strict-transport-security'&&$homeScheme!=='https')continue;
                    if(trim((string)($homeHeaders[$header]??''))!=='')$present[]=$header;
                    else $missing[]=$header;
                }
                $extras['CotSecurityPresent']=implode(', ',$present);
                $extras['CotSecurityMissing']=implode(', ',$missing);
                $extras['CotSecurityChecked']='first_http_response_only';
            }
            $results[]=[
                'url'=>(string)($fetch['url']??$url),
                'status'=>$status,
                'type'=>$isHtml?1:0,
                'elapsedTime'=>$elapsed,
                'size'=>$size,
                'extras'=>$extras,
            ];
            $pages[]=['url'=>(string)($fetch['url']??$url),'status'=>$status,'analysis'=>$analysis];
            adm_site_intelligence_local_event($scanId,(string)($fetch['url']??$url),$status,$elapsed,$size,$done,$pageLimit);

            $pct=min(82,40+(int)round(($done/max(1,$pageLimit))*42));
            adm_db()->prepare("UPDATE site_intelligence_scans SET
                progress_percent=?,progress_stage='Auditoria local em andamento',
                progress_message=?,updated_at=NOW()
                WHERE id=? AND status='running'")->execute([
                    $pct,$done.'/'.$pageLimit.' páginas previstas processadas pelo fallback local.',$scanId
                ]);
        }

        $htmlCount=max(1,(int)$counts['html']);
        if((int)$counts['html']<=0) throw new RuntimeException('O fallback local não encontrou HTML utilizável no domínio.');

        $items=[];
        $add=static function(string $code,string $status,string $text) use (&$items): void {
            $items[]=['aplCode'=>$code,'status'=>$status,'text'=>$text];
        };
        $n=(int)$counts['missing_title'];if($n>0)$add('seo-title-missing','WARNING',$n.' página(s) indexável(is) sem title.');else$add('seo-title-missing','OK','Titles presentes no escopo local.');
        $n=(int)$counts['bad_title'];if($n>0)$add('seo-title-length','INFO',$n.' página(s) com title fora da faixa de 10–60 caracteres.');
        $n=(int)$counts['missing_desc'];if($n>0)$add('seo-meta-description-missing','INFO',$n.' página(s) indexável(is) sem meta description.');
        $n=(int)$counts['bad_desc'];if($n>0)$add('seo-meta-description-length','INFO',$n.' página(s) com meta description fora da faixa de 50–160 caracteres.');
        $n=(int)$counts['missing_h1'];if($n>0)$add('pages-without-h1','WARNING',$n.' página(s) sem heading H1.');
        $n=(int)$counts['multi_h1'];if($n>0)$add('pages-with-multiple-h1','INFO',$n.' página(s) com mais de um H1.');
        $n=(int)$counts['missing_canonical'];if($n>0)$add('seo-canonical-missing','INFO',$n.' página(s) indexável(is) sem rel=canonical.');
        $n=(int)$counts['canonical_mismatch'];if($n>0)$add('seo-canonical-mismatch','WARNING',$n.' página(s) com canonical apontando para outro host.');
        $n=(int)$counts['missing_alt_pages'];if($n>0)$add('pages-without-image-alt-attributes','WARNING',$n.' página(s) com imagem(ns) sem atributo alt.');
        $n=(int)$counts['missing_viewport'];if($n>0)$add('mobile-viewport-missing','WARNING',$n.' página(s) sem viewport mobile.');
        $n=(int)$counts['missing_schema'];if($n===$htmlCount)$add('schema-missing','INFO','Schema JSON-LD não foi identificado nas páginas analisadas.');else$add('schema-detected','OK','Schema JSON-LD identificado no escopo local.');
        $n=(int)$counts['missing_analytics'];if($n===$htmlCount)$add('analytics-missing','INFO','Analytics/Ads não foram identificados no HTML analisado.');else$add('analytics-detected','OK','Sinais de mensuração foram identificados no HTML.');
        $n=(int)$counts['missing_conversion'];if($n===$htmlCount)$add('conversion-contact-missing','WARNING','Nenhum CTA forte de contato foi identificado no escopo local.');else$add('conversion-contact','OK','Canal de contato/conversão identificado no escopo local.');
        $n=(int)$counts['http_errors'];if($n>0)$add('404','WARNING',$n.' URL(s) retornaram erro HTTP/rede durante o fallback local.');
        $n=(int)$counts['redirects'];if($n>0)$add('redirects','INFO',$n.' redirecionamento(s) observado(s) durante a auditoria local.');
        $n=(int)$counts['external_links'];if($n>0)$add('external-urls','INFO',$n.' ocorrência(s) de links externos identificados no HTML; não representa falhas HTTP ou URLs únicas.');

        $avgElapsed=$elapsedSum/max(1,count($results));
        if($avgElapsed>=2.0)$add('performance-response-time','WARNING','Tempo médio de resposta observado: '.number_format($avgElapsed,2,',','.').' s.');
        elseif($avgElapsed>=1.2)$add('performance-response-time','INFO','Tempo médio de resposta observado: '.number_format($avgElapsed,2,',','.').' s.');
        else$add('performance-response-time','OK','Tempo médio de resposta abaixo de 1,2 s no escopo local.');

        $securityHeaders=0;
        foreach(['content-security-policy','x-content-type-options','x-frame-options','referrer-policy'] as $h){
            if(trim((string)($homeHeaders[$h]??''))!=='')$securityHeaders++;
        }
        if($homeScheme==='https'&&trim((string)($homeHeaders['strict-transport-security']??''))!=='')$securityHeaders++;
        if($homeScheme!=='https')$add('security','CRITICAL','A página inicial foi observada sem HTTPS.');
        elseif($securityHeaders<2)$add('security','WARNING','HTTPS está ativo, mas poucos headers de segurança foram identificados na resposta inicial.');
        else$add('security','OK','HTTPS e headers básicos de segurança foram identificados na resposta inicial.');

        $ratio=static fn(int $count): float => min(1,max(0,$count/$htmlCount));
        $seo=100
            -(int)round(28*$ratio((int)$counts['missing_title']))
            -(int)round(10*$ratio((int)$counts['bad_title']))
            -(int)round(18*$ratio((int)$counts['missing_desc']))
            -(int)round(8*$ratio((int)$counts['bad_desc']))
            -(int)round(18*$ratio((int)$counts['missing_h1']))
            -(int)round(8*$ratio((int)$counts['multi_h1']))
            -(int)round(10*$ratio((int)$counts['missing_canonical']))
            -(int)round(15*$ratio((int)$counts['canonical_mismatch']));
        $seo=max(0,min(100,$seo));

        $performance=$avgElapsed<0.8?95:($avgElapsed<1.2?88:($avgElapsed<2?74:($avgElapsed<3?58:40)));
        $avgBytes=$bytes/max(1,count($results));
        if($avgBytes>600000)$performance-=10;
        elseif($avgBytes>350000)$performance-=5;
        $performance=max(0,min(100,$performance));

        $security=$homeScheme==='https'?60:20;
        $security+=min(40,$securityHeaders*8);
        $security=max(0,min(100,$security));

        $accessibility=100
            -(int)round(35*$ratio((int)$counts['missing_alt_pages']))
            -(int)round(25*$ratio((int)$counts['missing_viewport']))
            -(int)round(12*$ratio((int)$counts['missing_lang']))
            -(int)round(8*$ratio((int)$counts['missing_h1']));
        $accessibility=max(0,min(100,$accessibility));

        $best=100;
        if((int)$counts['missing_schema']===$htmlCount)$best-=12;
        if((int)$counts['missing_analytics']===$htmlCount)$best-=12;
        if((int)$counts['missing_conversion']===$htmlCount)$best-=18;
        $best-=min(25,(int)$counts['http_errors']*8);
        $best-=min(10,(int)$counts['redirects']*2);
        $best=max(0,min(100,$best));

        $overall=(int)round($seo*.30+$performance*.20+$security*.20+$accessibility*.15+$best*.15);

        $data=[
            'crawler'=>[
                'name'=>'Cotativa Local Fallback',
                'version'=>'1.0',
                'provider'=>'cotativa_local',
                'scope'=>'contingency',
            ],
            'qualityScores'=>[
                'overall'=>['score'=>$overall/10],
                'categories'=>[
                    ['code'=>'seo','score'=>$seo/10],
                    ['code'=>'performance','score'=>$performance/10],
                    ['code'=>'security','score'=>$security/10],
                    ['code'=>'accessibility','score'=>$accessibility/10],
                    ['code'=>'best-practices','score'=>$best/10],
                ],
            ],
            'stats'=>[
                'totalUrls'=>count($results),
                'htmlPages'=>(int)$counts['html'],
                'bytes'=>$bytes,
                'averageResponseSeconds'=>$avgElapsed,
            ],
            'summary'=>['items'=>$items],
            'results'=>$results,
            'tables'=>[
                'seo'=>['title'=>'Cotativa Local · SEO metadata','rows'=>$seoRows],
                'seo-headings'=>['title'=>'Cotativa Local · Heading structure','rows'=>$headingRows],
            ],
            'cotativaLocal'=>[
                'limitedScope'=>true,
                'pageLimit'=>$pageLimit,
                'pagesProcessed'=>count($results),
                'reason'=>'Auditoria local de contingência ou modo econômico selecionado pelo administrador.',
            ],
        ];

        adm_db()->prepare("UPDATE site_intelligence_scans SET
            provider='cotativa_local',progress_percent=90,progress_stage='Normalizando diagnóstico local',
            progress_message='Coleta local concluída; consolidando scores, páginas e achados.',updated_at=NOW()
            WHERE id=? AND status='running'")->execute([$scanId]);

        $done=adm_site_intelligence_import_result($scanId,$data,0,0);
        adm_db()->prepare("UPDATE site_intelligence_scans SET
            provider='cotativa_local',progress_percent=100,progress_stage='Diagnóstico concluído',
            progress_message='Diagnóstico concluído pelo fallback técnico local da Cotativa. Escopo reduzido e evidências reais de HTTP/HTML.',
            last_error=NULL,updated_at=NOW() WHERE id=? AND status='done'")->execute([$scanId]);

        adm_log('SITE_INTELLIGENCE_LOCAL_FALLBACK_COMPLETED',[
            'scan_id'=>$scanId,'host'=>$rootHost,'pages'=>count($results),'html'=>(int)$counts['html'],
            'overall'=>$overall,'seo'=>$seo,'performance'=>$performance,'security'=>$security,
            'accessibility'=>$accessibility,'best_practices'=>$best
        ]);
        return [
            'status'=>'done','scan_id'=>$scanId,'provider'=>'cotativa_local','pages'=>count($results),
            'overall'=>$overall,'limited_scope'=>true,'scan'=>$done
        ];
    }catch(Throwable $e){
        $msg=mb_substr($e->getMessage(),0,1900);
        adm_db()->prepare("UPDATE site_intelligence_scans SET
            status='failed',provider='cotativa_local',last_error=?,progress_stage='Falha no fallback local',
            progress_message=?,completed_at=NOW(),updated_at=NOW()
            WHERE id=? AND status<>'superseded'")->execute([$msg,mb_substr($msg,0,500),$scanId]);
        adm_log('SITE_INTELLIGENCE_LOCAL_FALLBACK_ERROR',['scan_id'=>$scanId,'error'=>$msg]);
        throw $e;
    }
}
