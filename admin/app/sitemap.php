<?php

declare(strict_types=1);

function adm_sitemap_base_url(): string
{
    return rtrim((string)adm_setting('site_url','https://cotativa.com'),'/');
}

function adm_sitemap_public_url(string $filename='sitemap.xml'): string
{
    return adm_sitemap_base_url().'/'.ltrim($filename,'/');
}

function adm_sitemap_groups(): array
{
    return [
        'pages'=>['label'=>'Páginas','filename'=>'sitemap-pages.xml'],
        'segments'=>['label'=>'Segmentos','filename'=>'sitemap-segments.xml'],
        'categories'=>['label'=>'Categorias','filename'=>'sitemap-categories.xml'],
        'articles'=>['label'=>'Conteúdos','filename'=>'sitemap-articles.xml'],
        'services'=>['label'=>'Soluções','filename'=>'sitemap-services.xml'],
        'cases'=>['label'=>'Cases','filename'=>'sitemap-cases.xml'],
    ];
}

function adm_sitemap_group_for_page_type(string $type): string
{
    $type=strtolower(trim($type));
    if($type==='segment') return 'segments';
    if(in_array($type,['article','content','post','blog'],true)) return 'articles';
    if(in_array($type,['service','solution','solucao','solução'],true)) return 'services';
    if(in_array($type,['case','case_study','case-study','case_studies'],true)) return 'cases';
    return 'pages';
}

function adm_sitemap_normalize_route(string $route): string
{
    $route=trim($route);
    if($route==='') return '/';
    $path=(string)(parse_url($route,PHP_URL_PATH)?:$route);
    if($path==='') $path='/';
    if($path[0]!=='/') $path='/'.$path;
    if($path!=='/' && !str_ends_with($path,'/')) $path.='/';
    return preg_replace('#/+#','/',$path) ?: '/';
}

function adm_sitemap_normalize_url(string $canonical,string $route): string
{
    $base=adm_sitemap_base_url();
    $candidate=trim($canonical);
    if($candidate==='') $candidate=$base.adm_sitemap_normalize_route($route);
    if(!preg_match('#^https?://#i',$candidate)) $candidate=$base.'/'.ltrim($candidate,'/');

    $baseHost=strtolower((string)(parse_url($base,PHP_URL_HOST)?:''));
    $host=strtolower((string)(parse_url($candidate,PHP_URL_HOST)?:''));
    if($baseHost!=='' && $host!=='' && $baseHost!==$host) return '';
    return $candidate;
}

function adm_sitemap_xml(string $value): string
{
    return htmlspecialchars($value,ENT_QUOTES|ENT_XML1,'UTF-8');
}

function adm_sitemap_iso_lastmod(?string $value): ?string
{
    $value=trim((string)$value);
    if($value==='') return null;
    $ts=strtotime($value);
    if($ts===false) return null;
    return date('Y-m-d',$ts);
}

function adm_sitemap_segment_indexable_map(): array
{
    if(!adm_table_exists('segments')) return [];
    try{
        $hasIndexable=adm_column_exists('segments','indexable');
        $sql=$hasIndexable
            ? "SELECT slug,indexable,updated_at FROM segments"
            : "SELECT slug,1 AS indexable,updated_at FROM segments";
        $rows=adm_db()->query($sql)->fetchAll();
        $out=[];
        foreach($rows as $r)$out[(string)$r['slug']]=[
            'indexable'=>(int)$r['indexable']===1,
            'updated_at'=>(string)($r['updated_at']??''),
        ];
        return $out;
    }catch(Throwable){return [];}
}

function adm_sitemap_category_slug_map(): array
{
    if(!adm_table_exists('categories')) return [];
    try{
        $rows=adm_db()->query("SELECT slug FROM categories")->fetchAll();
        $out=[];foreach($rows as $r){$slug=trim((string)($r['slug']??''));if($slug!=='')$out[$slug]=true;}
        return $out;
    }catch(Throwable){return [];}
}

function adm_sitemap_entity_updated_maps(): array
{
    $maps=['categories'=>[],'services'=>[],'articles'=>[],'cases'=>[]];
    foreach([
        'categories'=>['table'=>'categories'],
        'services'=>['table'=>'services'],
        'articles'=>['table'=>'articles'],
        'cases'=>['table'=>'case_studies'],
    ] as $key=>$meta){
        $table=$meta['table'];
        if(!adm_table_exists($table)) continue;
        try{
            $rows=adm_db()->query("SELECT slug,updated_at FROM ".$table." ORDER BY slug")->fetchAll();
            foreach($rows as $row){
                $slug=trim((string)($row['slug']??''));
                if($slug!=='') $maps[$key][$slug]=(string)($row['updated_at']??'');
            }
        }catch(Throwable){}
    }
    return $maps;
}

function adm_sitemap_collect(): array
{
    $groups=[];foreach(adm_sitemap_groups() as $key=>$meta)$groups[$key]=[];
    if(!adm_table_exists('pages')) return $groups;

    $rows=adm_db()->query("SELECT id,page_type,route,canonical,status,lastmod,updated_at FROM pages WHERE status='published' ORDER BY route,id")->fetchAll();
    $segmentIndexable=adm_sitemap_segment_indexable_map();
    $categorySlugs=adm_sitemap_category_slug_map();
    $entityUpdatedMaps=adm_sitemap_entity_updated_maps();
    $seen=[];

    foreach($rows as $row){
        $route=adm_sitemap_normalize_route((string)($row['route']??''));
        if(str_starts_with($route,'/admin/') || str_starts_with($route,'/preview/') || str_starts_with($route,'/api/')) continue;

        $group=adm_sitemap_group_for_page_type((string)($row['page_type']??''));
        if($route==='/segmentos/'){
            $group='pages';
        }elseif(preg_match('#^/segmentos/([^/]+)/?$#',$route,$routeMatch)){
            $routeSlug=(string)$routeMatch[1];
            $group=isset($categorySlugs[$routeSlug])?'categories':'segments';
        }elseif($group==='pages'){
            if(str_starts_with($route,'/solucoes/')) $group='services';
            elseif(str_starts_with($route,'/conteudos/') || str_starts_with($route,'/blog/')) $group='articles';
            elseif(str_starts_with($route,'/cases/')) $group='cases';
        }
        $segmentUpdatedAt='';
        $entityUpdatedAt='';
        $entitySlug=trim((string)($row['entity_slug']??''));
        if($group==='segments'){
            $slug='';
            if(preg_match('#^/segmentos/([^/]+)/?#',$route,$m)) $slug=(string)$m[1];
            if($slug!=='' && array_key_exists($slug,$segmentIndexable)){
                $meta=$segmentIndexable[$slug];
                if(empty($meta['indexable'])) continue;
                $segmentUpdatedAt=(string)($meta['updated_at']??'');
            }
        }else{
            $lookupSlug=$entitySlug;
            if($lookupSlug==='' && preg_match('#/([^/]+)/?$#',$route,$m)) $lookupSlug=(string)$m[1];
            if($lookupSlug!=='' && isset($entityUpdatedMaps[$group][$lookupSlug])){
                $entityUpdatedAt=(string)$entityUpdatedMaps[$group][$lookupSlug];
            }
        }

        $url=adm_sitemap_normalize_url((string)($row['canonical']??''),$route);
        if($url==='' || isset($seen[$url])) continue;
        $seen[$url]=true;

        $lastSource=(string)($row['lastmod']??'');
        $pageUpdated=(string)($row['updated_at']??'');
        if($pageUpdated!=='' && ($lastSource==='' || strtotime($pageUpdated)>strtotime($lastSource))) $lastSource=$pageUpdated;
        if($segmentUpdatedAt!=='' && ($lastSource==='' || strtotime($segmentUpdatedAt)>strtotime($lastSource))) $lastSource=$segmentUpdatedAt;
        if($entityUpdatedAt!=='' && ($lastSource==='' || strtotime($entityUpdatedAt)>strtotime($lastSource))) $lastSource=$entityUpdatedAt;
        $lastmod=adm_sitemap_iso_lastmod($lastSource);

        $groups[$group][]=[
            'id'=>(int)$row['id'],
            'url'=>$url,
            'route'=>$route,
            'lastmod'=>$lastmod,
        ];
    }
    return $groups;
}

function adm_sitemap_urlset_xml(array $rows): string
{
    $xml='<?xml version="1.0" encoding="UTF-8"?>'."\n";
    $xml.='<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
    foreach($rows as $row){
        $xml.="  <url>\n";
        $xml.='    <loc>'.adm_sitemap_xml((string)$row['url'])."</loc>\n";
        if(!empty($row['lastmod'])) $xml.='    <lastmod>'.adm_sitemap_xml((string)$row['lastmod'])."</lastmod>\n";
        $xml.="  </url>\n";
    }
    return $xml."</urlset>\n";
}

function adm_sitemap_index_xml(array $entries): string
{
    $xml='<?xml version="1.0" encoding="UTF-8"?>'."\n";
    $xml.='<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
    foreach($entries as $row){
        $xml.="  <sitemap>\n";
        $xml.='    <loc>'.adm_sitemap_xml((string)$row['url'])."</loc>\n";
        if(!empty($row['lastmod'])) $xml.='    <lastmod>'.adm_sitemap_xml((string)$row['lastmod'])."</lastmod>\n";
        $xml.="  </sitemap>\n";
    }
    return $xml."</sitemapindex>\n";
}

function adm_sitemap_write_atomic(string $path,string $contents): void
{
    $dir=dirname($path);
    if(!is_dir($dir) || !is_writable($dir)) throw new RuntimeException('A raiz pública não está gravável para gerar o sitemap.');
    $tmp=$path.'.tmp.'.getmypid().'.'.bin2hex(random_bytes(3));
    if(file_put_contents($tmp,$contents,LOCK_EX)===false) throw new RuntimeException('Não foi possível gravar '.$path.'.');
    @chmod($tmp,0644);
    if(!@rename($tmp,$path)){
        @unlink($tmp);
        throw new RuntimeException('Não foi possível publicar '.$path.'.');
    }
}

function adm_sitemap_ensure_robots_reference(): array
{
    $path=COTATIVA_ROOT.'/robots.txt';
    $sitemapUrl=adm_sitemap_public_url('sitemap.xml');
    $current=is_file($path)?(string)@file_get_contents($path):'';
    if(preg_match('/^\s*Sitemap:\s*'.preg_quote($sitemapUrl,'/').'\s*$/mi',$current)){
        return ['changed'=>false,'path'=>$path,'url'=>$sitemapUrl];
    }

    $append="Sitemap: ".$sitemapUrl."\n";
    if(trim($current)==='') $next="User-agent: *\nAllow: /\n\n".$append;
    else $next=rtrim($current)."\n\n".$append;

    adm_sitemap_write_atomic($path,$next);
    return ['changed'=>true,'path'=>$path,'url'=>$sitemapUrl];
}

function adm_sitemap_source_fingerprint(): string
{
    if(!adm_table_exists('pages')) return hash('sha256','no-pages');
    try{
        $pages=adm_db()->query("SELECT id,page_type,entity_slug,route,canonical,robots,status,content_hash,lastmod,updated_at
            FROM pages WHERE status='published' ORDER BY id")->fetchAll();
        $segments=[];
        if(adm_table_exists('segments')){
            $hasIndexable=adm_column_exists('segments','indexable');
            $sql=$hasIndexable
                ? "SELECT id,slug,status,indexable,content_hash,updated_at FROM segments ORDER BY id"
                : "SELECT id,slug,status,1 AS indexable,content_hash,updated_at FROM segments ORDER BY id";
            $segments=adm_db()->query($sql)->fetchAll();
        }
        $categories=array_keys(adm_sitemap_category_slug_map());
        sort($categories,SORT_STRING);
        $entitySources=[];
        foreach([
            'categories'=>['slug','content_hash','updated_at'],
            'services'=>['slug','content_hash','updated_at'],
            'articles'=>['slug','content_hash','updated_at'],
            'case_studies'=>['slug','content_hash','updated_at'],
        ] as $table=>$cols){
            if(!adm_table_exists($table)) continue;
            $entitySources[$table]=adm_db()->query("SELECT ".implode(',',$cols)." FROM ".$table." ORDER BY slug")->fetchAll();
        }
        $payload=[
            'base_url'=>adm_sitemap_base_url(),
            'pages'=>$pages,
            'segments'=>$segments,
            'categories'=>$categories,
            'entities'=>$entitySources,
        ];
        return hash('sha256',(string)json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }catch(Throwable $e){
        adm_log('SITEMAP_FINGERPRINT_ERROR',['error'=>$e->getMessage()]);
        return hash('sha256','fallback|'.adm_now().'|'.$e->getMessage());
    }
}

function adm_sitemap_current_source_hash(): string
{
    return adm_sitemap_source_fingerprint();
}

function adm_sitemap_current_index_hash(): string
{
    $path=COTATIVA_ROOT.'/sitemap.xml';
    if(!is_file($path)) return '';
    $hash=@hash_file('sha256',$path);
    return is_string($hash)?$hash:'';
}

function adm_sitemap_record_version(string $sourceFingerprint,string $indexHash,int $total,int $files,string $trigger): void
{
    if(!adm_table_exists('sitemap_versions')) return;
    try{
        adm_db()->prepare("INSERT INTO sitemap_versions(source_fingerprint,index_hash,total_urls,files_count,trigger_source,generated_at)
            VALUES(?,?,?,?,?,NOW())")->execute([$sourceFingerprint,$indexHash,$total,$files,mb_substr($trigger,0,40)]);
    }catch(Throwable $e){
        adm_log('SITEMAP_VERSION_LOG_ERROR',['error'=>$e->getMessage()]);
    }
}

function adm_sitemap_versions(int $limit=12): array
{
    if(!adm_table_exists('sitemap_versions')) return [];
    try{
        return adm_db()->query("SELECT * FROM sitemap_versions ORDER BY id DESC LIMIT ".max(1,min(50,$limit)))->fetchAll()?:[];
    }catch(Throwable){return [];}
}

function adm_sitemap_rebuild(bool $force=false,string $trigger='worker'): array
{
    $sourceHash=adm_sitemap_source_fingerprint();
    $lastHash=(string)adm_setting('sitemap_source_hash','');
    $indexPath=COTATIVA_ROOT.'/sitemap.xml';
    if(!$force && $lastHash!=='' && hash_equals($lastHash,$sourceHash) && is_file($indexPath)){
        return [
            'changed'=>false,
            'total'=>(int)adm_setting('sitemap_total_urls',0),
            'generated_at'=>(string)adm_setting('sitemap_last_generated',''),
            'url'=>adm_sitemap_public_url('sitemap.xml'),
            'source_fingerprint'=>$sourceHash,
            'index_hash'=>adm_sitemap_current_index_hash(),
        ];
    }

    $groups=adm_sitemap_collect();
    $entries=[];$total=0;$db=adm_db();
    $up=$db->prepare("INSERT INTO sitemap_files(sitemap_key,filename,public_url,url_count,lastmod_max,content_hash,generated_at)
        VALUES(?,?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE filename=VALUES(filename),public_url=VALUES(public_url),url_count=VALUES(url_count),lastmod_max=VALUES(lastmod_max),content_hash=VALUES(content_hash),generated_at=NOW()");

    foreach(adm_sitemap_groups() as $key=>$meta){
        $rows=$groups[$key]??[];
        $filename=(string)$meta['filename'];
        $xml=adm_sitemap_urlset_xml($rows);
        adm_sitemap_write_atomic(COTATIVA_ROOT.'/'.$filename,$xml);

        $lastmods=array_values(array_filter(array_map(static fn($r)=>$r['lastmod']??null,$rows)));
        $maxLastmod=$lastmods?max($lastmods):null;
        $hash=hash('sha256',$xml);
        $url=adm_sitemap_public_url($filename);
        $up->execute([$key,$filename,$url,count($rows),$maxLastmod,$hash]);
        if($rows){
            $entries[]=['url'=>$url,'lastmod'=>$maxLastmod];
            $total+=count($rows);
        }
    }

    $indexXml=adm_sitemap_index_xml($entries);
    adm_sitemap_write_atomic($indexPath,$indexXml);
    $indexHash=hash('sha256',$indexXml);
    $robotsError='';
    try{adm_sitemap_ensure_robots_reference();}
    catch(Throwable $e){$robotsError=$e->getMessage();adm_log('SITEMAP_ROBOTS_ERROR',['error'=>$robotsError]);}

    $generatedAt=adm_now();
    adm_set_setting('sitemap_source_hash',$sourceHash);
    adm_set_setting('sitemap_total_urls',$total,'int');
    adm_set_setting('sitemap_last_generated',$generatedAt);
    adm_set_setting('sitemap_index_hash',$indexHash);
    adm_sitemap_record_version($sourceHash,$indexHash,$total,count($entries),$trigger);

    if(function_exists('adm_geo_generate_llms_if_changed')){
        try{adm_geo_generate_llms_if_changed();}catch(Throwable $e){adm_log('GEO_LLMS_AFTER_SITEMAP_ERROR',['error'=>$e->getMessage()]);}
    }

    $result=[
        'changed'=>true,
        'total'=>$total,
        'generated_at'=>$generatedAt,
        'url'=>adm_sitemap_public_url('sitemap.xml'),
        'files'=>count($entries),
        'robots_error'=>$robotsError,
        'source_fingerprint'=>$sourceHash,
        'index_hash'=>$indexHash,
        'trigger'=>$trigger,
    ];
    adm_log('SITEMAP_REBUILT',$result);
    if(function_exists('adm_autopilot_event')){
        adm_autopilot_event('sitemap_rebuilt','info','Sitemap reconstruído',
            $total.' URLs · fingerprint '.substr($sourceHash,0,10).'…',
            null,null,['index_hash'=>$indexHash,'trigger'=>$trigger]);
    }
    return $result;
}

function adm_sitemap_rebuild_if_changed(string $trigger='worker'): array
{
    if(!(bool)adm_setting('sitemap_auto_rebuild',true)) return ['changed'=>false,'disabled'=>true];
    try{return adm_sitemap_rebuild(false,$trigger);}
    catch(Throwable $e){
        adm_log('SITEMAP_REBUILD_ERROR',['error'=>$e->getMessage(),'trigger'=>$trigger]);
        return ['changed'=>false,'error'=>$e->getMessage()];
    }
}

function adm_sitemap_files(): array
{
    if(!adm_table_exists('sitemap_files')) return [];
    try{return adm_db()->query("SELECT * FROM sitemap_files ORDER BY FIELD(sitemap_key,'pages','categories','segments','articles','services','cases'),sitemap_key")->fetchAll();}
    catch(Throwable){return [];}
}

function adm_sitemap_google_status(): ?array
{
    if(!adm_table_exists('sitemap_google_status')) return null;
    try{$r=adm_db()->query("SELECT * FROM sitemap_google_status WHERE id=1")->fetch();return $r?:null;}
    catch(Throwable){return null;}
}

function adm_sitemap_save_google_status(array $row): void
{
    $contents=json_encode($row['contents']??[],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    adm_db()->prepare("INSERT INTO sitemap_google_status(id,sitemap_url,is_pending,is_sitemaps_index,last_submitted_at,last_downloaded_at,warnings,errors,contents_json,updated_at)
      VALUES(1,?,?,?,?,?,?,?,?,NOW())
      ON DUPLICATE KEY UPDATE sitemap_url=VALUES(sitemap_url),is_pending=VALUES(is_pending),is_sitemaps_index=VALUES(is_sitemaps_index),
      last_submitted_at=VALUES(last_submitted_at),last_downloaded_at=VALUES(last_downloaded_at),warnings=VALUES(warnings),errors=VALUES(errors),
      contents_json=VALUES(contents_json),updated_at=NOW()")
      ->execute([
          (string)($row['path']??adm_sitemap_public_url('sitemap.xml')),
          !empty($row['isPending'])?1:0,
          !empty($row['isSitemapsIndex'])?1:0,
          !empty($row['lastSubmitted'])?date('Y-m-d H:i:s',strtotime((string)$row['lastSubmitted'])):null,
          !empty($row['lastDownloaded'])?date('Y-m-d H:i:s',strtotime((string)$row['lastDownloaded'])):null,
          (int)($row['warnings']??0),
          (int)($row['errors']??0),
          $contents,
      ]);
}

function adm_sitemap_guardian_event(string $eventType,string $status,string $message,array $meta=[]): void
{
    $local=adm_sitemap_current_index_hash();
    $submitted=(string)adm_setting('sitemap_google_last_submitted_hash','');
    if(adm_table_exists('sitemap_guardian_events')){
        try{
            adm_db()->prepare("INSERT INTO sitemap_guardian_events(event_type,status,message,local_hash,submitted_hash,meta_json,created_at)
                VALUES(?,?,?,?,?,?,NOW())")->execute([
                    mb_substr($eventType,0,60),
                    mb_substr($status,0,20),
                    mb_substr($message,0,1000),
                    $local?:null,
                    $submitted?:null,
                    json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                ]);
        }catch(Throwable $e){
            adm_log('SITEMAP_GUARDIAN_EVENT_ERROR',['error'=>$e->getMessage()]);
        }
    }

    adm_log('SITEMAP_GUARDIAN',array_merge([
        'event'=>$eventType,
        'status'=>$status,
        'message'=>$message,
        'local_hash'=>$local,
        'submitted_hash'=>$submitted,
    ],$meta));

    if(function_exists('adm_autopilot_event')){
        $severity=in_array($status,['error','critical'],true)?'error':($status==='warning'?'warning':'info');
        adm_autopilot_event('sitemap_guardian_'.$eventType,$severity,'Sitemap Guardian',$message,null,null,$meta);
    }
}

function adm_sitemap_guardian_events(int $limit=20): array
{
    if(!adm_table_exists('sitemap_guardian_events')) return [];
    try{
        return adm_db()->query("SELECT * FROM sitemap_guardian_events ORDER BY id DESC LIMIT ".max(1,min(100,$limit)))->fetchAll()?:[];
    }catch(Throwable){return [];}
}

function adm_sitemap_guardian_due(string $value,int $seconds): bool
{
    if($value==='') return true;
    $ts=strtotime($value);
    return $ts===false || $ts<=time()-$seconds;
}

function adm_sitemap_guardian_run(bool $forceStatus=false,bool $forceSubmit=false,string $trigger='worker'): array
{
    $result=[
        'rebuilt'=>false,
        'status_checked'=>false,
        'submitted'=>false,
        'submit_reason'=>'',
        'error'=>'',
    ];

    $rebuild=adm_sitemap_rebuild_if_changed($trigger);
    $result['rebuilt']=!empty($rebuild['changed']);
    $result['local_hash']=adm_sitemap_current_index_hash();
    $result['source_fingerprint']=(string)($rebuild['source_fingerprint']??adm_sitemap_source_fingerprint());

    if(!(bool)adm_setting('sitemap_google_guardian_enabled',true)){
        $result['guardian_disabled']=true;
        return $result;
    }
    if(!(bool)adm_setting('sitemap_google_auto_sync',true)){
        $result['google_sync_disabled']=true;
        return $result;
    }
    if(!is_file(COTATIVA_ROOT.'/sitemap.xml')){
        $result['error']='sitemap.xml inexistente';
        adm_sitemap_guardian_event('local_missing','error','O sitemap.xml não existe na raiz pública.');
        return $result;
    }
    if(!function_exists('adm_sc_auth_method') || adm_sc_auth_method()!=='service_account'){
        $result['auth_skipped']=true;
        return $result;
    }

    $url=adm_sitemap_public_url('sitemap.xml');
    $hours=max(1,min(48,(int)adm_setting('sitemap_google_sync_interval_hours',6)));
    $lastSync=(string)adm_setting('sitemap_google_last_sync','');
    $statusDue=$forceStatus || $result['rebuilt'] || adm_sitemap_guardian_due($lastSync,$hours*3600);
    $remote=null;

    if($statusDue){
        try{
            $remote=adm_sc_sitemap_status($url);
            $result['status_checked']=true;
            if($remote) adm_sitemap_save_google_status($remote);
            adm_set_setting('sitemap_google_last_sync',adm_now());
        }catch(Throwable $e){
            $result['error']=$e->getMessage();
            adm_sitemap_guardian_event('status_error','warning','Falha ao consultar o sitemap no Search Console.',['error'=>$e->getMessage()]);
        }
    }else{
        $remote=adm_sitemap_google_status();
    }

    $localHash=(string)$result['local_hash'];
    $submittedHash=(string)adm_setting('sitemap_google_last_submitted_hash','');
    $remoteMissing=!$remote;
    $remoteErrors=(int)($remote['errors']??0);
    $needsHashSubmit=$localHash!=='' && ($submittedHash==='' || !hash_equals($submittedHash,$localHash));

    $reason='';
    if($forceSubmit) $reason='manual_force';
    elseif($remoteMissing) $reason='remote_missing';
    elseif($needsHashSubmit) $reason='local_changed';
    elseif($remoteErrors>0) $reason='remote_errors';

    if($reason==='') return $result;

    $cooldown=max(15,min(1440,(int)adm_setting('sitemap_google_submit_cooldown_minutes',60)));
    $lastAttempt=(string)adm_setting('sitemap_google_last_submit_attempt','');
    $canSubmit=$forceSubmit || adm_sitemap_guardian_due($lastAttempt,$cooldown*60);
    if(!$canSubmit){
        $result['submit_reason']=$reason;
        $result['submit_waiting']=true;
        return $result;
    }

    adm_set_setting('sitemap_google_last_submit_attempt',adm_now());
    try{
        adm_sc_sitemap_submit($url);
        adm_set_setting('sitemap_google_last_submitted_hash',$localHash);
        adm_set_setting('sitemap_google_last_submit_success',adm_now());
        adm_set_setting('sitemap_google_last_submit_error','');
        $result['submitted']=true;
        $result['submit_reason']=$reason;

        try{
            $fresh=adm_sc_sitemap_status($url);
            if($fresh) adm_sitemap_save_google_status($fresh);
            adm_set_setting('sitemap_google_last_sync',adm_now());
        }catch(Throwable $e){
            adm_log('SITEMAP_GUARDIAN_POST_SUBMIT_STATUS_ERROR',['error'=>$e->getMessage()]);
        }

        adm_sitemap_guardian_event(
            'submitted',
            'success',
            'Sitemap enviado automaticamente ao Google.',
            ['reason'=>$reason,'url'=>$url,'hash'=>$localHash]
        );
    }catch(Throwable $e){
        adm_set_setting('sitemap_google_last_submit_error',mb_substr($e->getMessage(),0,1000));
        $result['error']=$e->getMessage();
        $result['submit_reason']=$reason;
        adm_sitemap_guardian_event(
            'submit_error',
            'error',
            'Falha no envio automático do sitemap ao Google.',
            ['reason'=>$reason,'error'=>$e->getMessage()]
        );
    }

    return $result;
}

function adm_sitemap_stats(): array
{
    $files=adm_sitemap_files();$total=0;$latest='';
    foreach($files as $f){
        $total+=(int)$f['url_count'];
        if((string)$f['generated_at']>$latest)$latest=(string)$f['generated_at'];
    }
    $google=adm_sitemap_google_status();
    $localHash=adm_sitemap_current_index_hash();
    $submittedHash=(string)adm_setting('sitemap_google_last_submitted_hash','');

    return [
        'files'=>$files,
        'total'=>$total ?: (int)adm_setting('sitemap_total_urls',0),
        'generated_at'=>$latest ?: (string)adm_setting('sitemap_last_generated',''),
        'index_url'=>adm_sitemap_public_url('sitemap.xml'),
        'index_exists'=>is_file(COTATIVA_ROOT.'/sitemap.xml'),
        'robots_exists'=>is_file(COTATIVA_ROOT.'/robots.txt'),
        'google'=>$google,
        'source_fingerprint'=>adm_sitemap_source_fingerprint(),
        'stored_fingerprint'=>(string)adm_setting('sitemap_source_hash',''),
        'index_hash'=>$localHash,
        'submitted_hash'=>$submittedHash,
        'google_in_sync'=>$localHash!=='' && $submittedHash!=='' && hash_equals($localHash,$submittedHash),
        'last_submit_attempt'=>(string)adm_setting('sitemap_google_last_submit_attempt',''),
        'last_submit_success'=>(string)adm_setting('sitemap_google_last_submit_success',''),
        'last_submit_error'=>(string)adm_setting('sitemap_google_last_submit_error',''),
        'versions'=>adm_sitemap_versions(10),
        'guardian_events'=>adm_sitemap_guardian_events(12),
    ];
}
