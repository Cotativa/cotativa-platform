<?php

declare(strict_types=1);

/**
 * Cotativa Indexation Intelligence v3.9.7
 * Interpreta sinais do Search Console e coordena descoberta, inspeções e exceções
 * sem confundir demora do Google com falha editorial.
 * A URL Inspection é diagnóstico/acompanhamento; a decisão de indexar continua sendo do Google.
 */

function adm_indexation_norm(string $text): string
{
    $text=mb_strtolower(trim($text),'UTF-8');
    $text=strtr($text,[
        'á'=>'a','à'=>'a','ã'=>'a','â'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
        'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','õ'=>'o','ô'=>'o','ö'=>'o',
        'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c'
    ]);
    return trim(preg_replace('/\s+/u',' ',$text)??$text);
}

function adm_indexation_google_bucket(string $coverage,string $verdict=''): string
{
    if(function_exists('adm_sc_is_indexed_result') && adm_sc_is_indexed_result($verdict,$coverage)) return 'indexed';
    $c=adm_indexation_norm($coverage);
    if($c==='') return 'unknown';
    if(str_contains($c,'nao reconhece') || str_contains($c,'unknown to google') || str_contains($c,'url is unknown')) return 'unknown';
    if(str_contains($c,'detectada') || str_contains($c,'discovered')) return 'discovered';
    if(str_contains($c,'rastreada') || str_contains($c,'crawled')) return 'crawled';
    if(str_contains($c,'redirecion') || str_contains($c,'redirect')) return 'redirect';
    if(str_contains($c,'copia') || str_contains($c,'duplicate') || str_contains($c,'canonica') || str_contains($c,'canonical')) return 'canonical';
    return 'waiting';
}

function adm_indexation_base_query(string $where=''): array
{
    $sql="SELECT
        p.id page_id,p.route,p.title,p.canonical,p.robots,p.status page_status,
        ix.verdict,ix.coverage_state,ix.indexing_state,ix.page_fetch_state,ix.last_crawl_at,
        ix.google_canonical,ix.user_canonical,ix.last_checked_at,
        COALESCE(sc.impressions,0) impressions,COALESCE(sc.clicks,0) clicks,COALESCE(sc.position,0) position,
        g.score geo_score,g.status geo_status,g.crawlable,g.indexable,g.in_sitemap,g.canonical_ok,g.title_ok,g.description_ok,g.google_indexed,
        ps.state autopilot_state,ps.last_action,ps.last_action_at,ps.inspection_cooldown_until,ps.last_error,
        im.operational_status,im.priority,im.first_seen_at,im.last_state_change_at,im.consecutive_not_indexed,
        im.last_inspection_at,im.next_inspection_at,im.last_action monitor_action,im.last_reason,im.manual_review,
        im.discovery_score,im.discovery_state,im.indexed_incoming_links,im.discovery_boosted_at,
        im.discovery_source_page_id,im.discovery_source_score,
        COALESCE(il.incoming_links,0) incoming_links
      FROM pages p
      LEFT JOIN indexation_status ix ON ix.page_id=p.id
      LEFT JOIN search_console_metrics sc ON sc.page_id=p.id
      LEFT JOIN geo_page_audits g ON g.page_id=p.id
      LEFT JOIN autopilot_page_state ps ON ps.page_id=p.id
      LEFT JOIN indexation_monitor im ON im.page_id=p.id
      LEFT JOIN (
        SELECT target_page_id,COUNT(*) incoming_links
        FROM seo_internal_links
        WHERE status='active'
        GROUP BY target_page_id
      ) il ON il.target_page_id=p.id
      WHERE p.page_type='segment' AND p.status='published' ".$where;
    return adm_db()->query($sql)->fetchAll();
}

function adm_indexation_classify(array $r): array
{
    $indexed=function_exists('adm_sc_is_indexed_result')
        ? adm_sc_is_indexed_result((string)($r['verdict']??''),(string)($r['coverage_state']??''))
        : ((string)($r['verdict']??'')==='PASS');

    $technicalKnown=$r['crawlable']!==null || $r['indexable']!==null || $r['in_sitemap']!==null || $r['canonical_ok']!==null;
    $technicalOk=$technicalKnown
        && (int)($r['crawlable']??0)===1
        && (int)($r['indexable']??0)===1
        && (int)($r['in_sitemap']??0)===1
        && (int)($r['canonical_ok']??0)===1;

    $bucket=adm_indexation_google_bucket((string)($r['coverage_state']??''),(string)($r['verdict']??''));
    $checks=max(1,(int)($r['consecutive_not_indexed']??0));
    $first=(string)($r['first_seen_at']??'');
    $persistentDays=max(7,min(90,(int)adm_setting('indexation_intelligence_persistent_days',14)));
    $persistentChecks=max(2,min(10,(int)adm_setting('indexation_intelligence_persistent_checks',3)));
    $oldEnough=$first!=='' && strtotime($first)!==false && strtotime($first)<=time()-($persistentDays*86400);
    $persistent=!empty($r['manual_review']) || (!$indexed && $checks>=$persistentChecks && $oldEnough);

    if($indexed){
        return ['status'=>'indexed','priority'=>0,'reason'=>'Google confirmou a indexação.','bucket'=>$bucket,'indexed'=>true,'technical_ok'=>$technicalOk];
    }

    if($persistent){
        return ['status'=>'persistent','priority'=>100,'reason'=>'A URL permaneceu não indexada após verificações repetidas e entrou em revisão persistente.','bucket'=>$bucket,'indexed'=>false,'technical_ok'=>$technicalOk];
    }

    if($technicalKnown && !$technicalOk){
        $issues=[];
        if(!(int)($r['crawlable']??0))$issues[]='crawl';
        if(!(int)($r['indexable']??0))$issues[]='indexabilidade';
        if(!(int)($r['in_sitemap']??0))$issues[]='sitemap';
        if(!(int)($r['canonical_ok']??0))$issues[]='canonical';
        return ['status'=>'technical_issue','priority'=>90,'reason'=>'Há sinal técnico a corrigir antes de insistir em nova inspeção: '.implode(', ',$issues).'.','bucket'=>$bucket,'indexed'=>false,'technical_ok'=>false];
    }

    if(in_array($bucket,['redirect','canonical'],true)){
        return ['status'=>'technical_issue','priority'=>85,'reason'=>'O Search Console indicou redirecionamento/canonical que merece validação técnica.','bucket'=>$bucket,'indexed'=>false,'technical_ok'=>$technicalOk];
    }

    $impressions=(float)($r['impressions']??0);
    $links=(int)($r['incoming_links']??0);
    if($bucket==='unknown' || empty($r['last_checked_at'])){
        $reason='Google ainda não reconheceu a URL ou ela não possui inspeção recente.';
        if($links===0)$reason.=' Nenhum reforço estratégico adicional está ativo para esta página.';
        return ['status'=>'low_discovery','priority'=>70,'reason'=>$reason,'bucket'=>$bucket,'indexed'=>false,'technical_ok'=>$technicalOk];
    }

    if($bucket==='discovered'){
        return ['status'=>'waiting_google','priority'=>$impressions>0?35:50,'reason'=>'Google já detectou a URL; o próximo passo é aguardar rastreamento e reinspecionar no prazo.','bucket'=>$bucket,'indexed'=>false,'technical_ok'=>$technicalOk];
    }

    if($bucket==='crawled'){
        return ['status'=>'waiting_google','priority'=>45,'reason'=>'Google já rastreou a URL, mas ainda não a selecionou para o índice.','bucket'=>$bucket,'indexed'=>false,'technical_ok'=>$technicalOk];
    }

    return ['status'=>'waiting_google','priority'=>40,'reason'=>'A página está tecnicamente apta; o sistema acompanha a decisão de indexação do Google.','bucket'=>$bucket,'indexed'=>false,'technical_ok'=>$technicalOk];
}

function adm_indexation_next_check(string $status,?string $lastInspection=null): ?string
{
    if($status==='indexed' || $status==='technical_issue') return null;
    $base=($lastInspection && strtotime($lastInspection)!==false)?strtotime($lastInspection):time();
    if($status==='low_discovery'){
        $hours=max(24,min(336,(int)adm_setting('indexation_intelligence_unknown_hours',72)));
        return date('Y-m-d H:i:s',$base+$hours*3600);
    }
    if($status==='persistent'){
        return date('Y-m-d H:i:s',$base+14*86400);
    }
    $days=max(3,min(30,(int)adm_setting('indexation_intelligence_waiting_days',7)));
    return date('Y-m-d H:i:s',$base+$days*86400);
}

function adm_indexation_upsert_monitor(array $r,bool $fromInspection=false): array
{
    $db=adm_db();$pageId=(int)$r['page_id'];
    $current=$r;
    $class=adm_indexation_classify($current);
    $prevStatus=(string)($r['operational_status']??'');
    $firstSeen=(string)($r['first_seen_at']??'');

    if(!$class['indexed'] && $firstSeen===''){
        $firstSeen=(string)($r['last_checked_at']??'');
        if($firstSeen==='')$firstSeen=adm_now();
    }
    if($class['indexed'])$firstSeen='';

    $consecutive=(int)($r['consecutive_not_indexed']??0);
    if($fromInspection){
        $consecutive=$class['indexed']?0:max(1,$consecutive+1);
    }elseif($r['operational_status']===null && !$class['indexed'] && !empty($r['last_checked_at'])){
        $consecutive=1;
    }

    $manual=(int)($r['manual_review']??0);
    $persistentDays=max(7,min(90,(int)adm_setting('indexation_intelligence_persistent_days',14)));
    $persistentChecks=max(2,min(10,(int)adm_setting('indexation_intelligence_persistent_checks',3)));
    if(!$class['indexed'] && $firstSeen!=='' && strtotime($firstSeen)!==false && strtotime($firstSeen)<=time()-($persistentDays*86400) && $consecutive>=$persistentChecks){
        $manual=1;
        $class=['status'=>'persistent','priority'=>100,'reason'=>'A URL permaneceu não indexada após verificações repetidas e entrou em revisão persistente.','bucket'=>$class['bucket'],'indexed'=>false,'technical_ok'=>$class['technical_ok']];
    }
    if($class['indexed'])$manual=0;

    $lastInspection=(string)($r['last_checked_at']??$r['last_inspection_at']??'');
    $next=adm_indexation_next_check($class['status'],$lastInspection?:null);
    $stateChange=($prevStatus==='' || $prevStatus!==$class['status'])?adm_now():(string)($r['last_state_change_at']??adm_now());

    $sql="INSERT INTO indexation_monitor
      (page_id,operational_status,priority,first_seen_at,last_state_change_at,consecutive_not_indexed,last_inspection_at,next_inspection_at,last_action,last_reason,manual_review,created_at,updated_at)
      VALUES(?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())
      ON DUPLICATE KEY UPDATE
        operational_status=VALUES(operational_status),priority=VALUES(priority),first_seen_at=VALUES(first_seen_at),
        last_state_change_at=VALUES(last_state_change_at),consecutive_not_indexed=VALUES(consecutive_not_indexed),
        last_inspection_at=VALUES(last_inspection_at),next_inspection_at=VALUES(next_inspection_at),
        last_reason=VALUES(last_reason),manual_review=VALUES(manual_review),updated_at=NOW()";
    $db->prepare($sql)->execute([
        $pageId,$class['status'],$class['priority'],$firstSeen?:null,$stateChange,$consecutive,
        $lastInspection?:null,$next,$fromInspection?'inspection_done':(string)($r['monitor_action']??''),$class['reason'],$manual
    ]);

    return $class+['next_inspection_at'=>$next,'consecutive'=>$consecutive,'manual_review'=>$manual];
}

function adm_indexation_record_inspection(int $pageId,array $idx): void
{
    if($pageId<=0 || !adm_table_exists('indexation_history') || !adm_table_exists('indexation_monitor')) return;
    $last=!empty($idx['lastCrawlTime'])?date('Y-m-d H:i:s',strtotime((string)$idx['lastCrawlTime'])):null;
    adm_db()->prepare("INSERT INTO indexation_history
      (page_id,verdict,coverage_state,indexing_state,page_fetch_state,last_crawl_at,google_canonical,user_canonical,checked_at)
      VALUES(?,?,?,?,?,?,?,?,NOW())")->execute([
        $pageId,(string)($idx['verdict']??''),(string)($idx['coverageState']??''),
        (string)($idx['indexingState']??''),(string)($idx['pageFetchState']??''),$last,
        (string)($idx['googleCanonical']??''),(string)($idx['userCanonical']??'')
    ]);

    $rows=adm_indexation_base_query(' AND p.id='.(int)$pageId.' LIMIT 1');
    if($rows) adm_indexation_upsert_monitor($rows[0],true);
}

function adm_indexation_intelligence_refresh(bool $force=false): array
{
    if(!(bool)adm_setting('indexation_intelligence_enabled',true)) return ['disabled'=>true,'queued'=>0];
    $hours=max(1,min(48,(int)adm_setting('indexation_intelligence_interval_hours',6)));
    $last=(string)adm_setting('indexation_intelligence_last_run','');
    if(!$force && $last!=='' && strtotime($last)!==false && strtotime($last)>time()-($hours*3600)){
        return ['throttled'=>true,'queued'=>0];
    }

    $rows=adm_indexation_base_query(' ORDER BY p.id');
    $batch=max(1,min(30,(int)adm_setting('indexation_intelligence_inspection_batch',8)));

    // v4.10.52: mantém o diagnóstico ativo, mas congela novas inspeções
    // quando a fila global já entrou em backpressure.
    $backpressureLimit=max(20,min(500,(int)adm_setting('worker_backpressure_limit',80)));
    $activeQueueCount=0;
    try{
        $activeQueueCount=(int)adm_db()->query("SELECT COUNT(*) FROM jobs
            WHERE status IN ('pending','retry','processing')")->fetchColumn();
    }catch(Throwable){}
    $queueAllowed=$force || $activeQueueCount<$backpressureLimit;
    $queued=0;$counts=['indexed'=>0,'waiting_google'=>0,'low_discovery'=>0,'technical_issue'=>0,'persistent'=>0];

    foreach($rows as $r){
        $class=adm_indexation_upsert_monitor($r,false);
        $status=(string)$class['status'];
        if(isset($counts[$status]))$counts[$status]++;

        if($queued>=$batch || !in_array($status,['low_discovery','waiting_google','persistent'],true)) continue;
        $next=(string)($class['next_inspection_at']??'');
        $neverInspected=empty($r['last_checked_at']);
        $due=$neverInspected || $next==='' || strtotime($next)===false || strtotime($next)<=time();
        if(!$due) continue;

        if($queueAllowed && function_exists('adm_autopilot_queue_inspection') && adm_autopilot_queue_inspection((int)$r['page_id'],false)){
            $queued++;
            adm_db()->prepare("UPDATE indexation_monitor SET last_action='inspection_queued',updated_at=NOW() WHERE page_id=?")->execute([(int)$r['page_id']]);
        }
    }

    adm_set_setting('indexation_intelligence_last_run',adm_now());
    $summary=$counts+[
        'pages'=>count($rows),
        'queued'=>$queued,
        'backpressure'=>!$queueAllowed,
        'active_queue'=>$activeQueueCount,
        'backpressure_limit'=>$backpressureLimit,
        'at'=>adm_now()
    ];
    adm_set_setting('indexation_intelligence_last_summary',$summary,'json');
    if(function_exists('adm_autopilot_event')) adm_autopilot_event(
        'indexation_intelligence','success','Indexação reavaliada',
        $counts['indexed'].' indexada(s) · '.$counts['waiting_google'].' aguardando Google · '.$counts['low_discovery'].' pouco descoberta(s) · '.$counts['technical_issue'].' problema(s) técnico(s) · '.$queued.' inspeção(ões) enfileirada(s).',
        null,null,$summary
    );
    return $summary;
}


function adm_discovery_normalize(string $text): string
{
    $text=mb_strtolower(strip_tags($text),'UTF-8');
    $text=strtr($text,[
        'á'=>'a','à'=>'a','ã'=>'a','â'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
        'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','õ'=>'o','ô'=>'o','ö'=>'o',
        'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c'
    ]);
    $text=preg_replace('/[^\p{L}\p{N}]+/u',' ',$text)??'';
    return trim(preg_replace('/\s+/u',' ',$text)??$text);
}

function adm_discovery_tokens(string $text): array
{
    $text=adm_discovery_normalize($text);
    if($text==='')return [];
    $stop=array_fill_keys([
        'para','com','uma','que','das','dos','por','como','mais','seu','sua','seus','suas','nos','nas','sem','sobre',
        'entre','quando','onde','pela','pelo','pelos','pelas','este','esta','esse','essa','isso','tambem','muito',
        'cada','todo','toda','todos','todas','ser','ter','tem','sao','foi','aos','ainda','pode','podem','forma',
        'marketing','digital','cotativa','empresa','empresas','negocio','negocios','cliente','clientes'
    ],true);
    $parts=preg_split('/\s+/u',$text,-1,PREG_SPLIT_NO_EMPTY)?:[];$out=[];
    foreach($parts as $p){
        if(mb_strlen($p,'UTF-8')<3 || isset($stop[$p]))continue;
        $out[$p]=true;
    }
    return array_keys($out);
}

function adm_discovery_jaccard(array $a,array $b): float
{
    if(!$a||!$b)return 0.0;
    $aa=array_fill_keys($a,true);$bb=array_fill_keys($b,true);
    $inter=count(array_intersect_key($aa,$bb));$union=count($aa+$bb);
    return $union>0?($inter/$union)*100:0.0;
}

function adm_discovery_services(array $row): array
{
    if(function_exists('adm_infra_service_list')){
        try{return array_values(array_unique(array_filter(array_map('strval',adm_infra_service_list($row)))));}
        catch(Throwable){}
    }
    $raw=json_decode((string)($row['services_json']??'[]'),true);
    if(!is_array($raw))return [];
    $out=[];
    foreach($raw as $v){
        if(is_string($v) && trim($v)!=='')$out[]=trim($v);
        elseif(is_array($v)){
            $name=trim((string)($v['name']??$v['title']??''));
            if($name!=='')$out[]=$name;
        }
    }
    return array_values(array_unique($out));
}

function adm_discovery_technical_ok(array $row): bool
{
    return (int)($row['crawlable']??0)===1
        && (int)($row['indexable']??0)===1
        && (int)($row['in_sitemap']??0)===1
        && (int)($row['canonical_ok']??0)===1;
}

function adm_discovery_readiness_score(array $row,int $activeIncoming,int $indexedIncoming): int
{
    $score=0;
    if((int)($row['crawlable']??0)===1)$score+=10;
    if((int)($row['indexable']??0)===1)$score+=10;
    if((int)($row['in_sitemap']??0)===1)$score+=10;
    if((int)($row['canonical_ok']??0)===1)$score+=10;
    $score+=min(20,$activeIncoming*10);
    $score+=min(25,$indexedIncoming*15);
    if((float)($row['impressions']??0)>0)$score+=10;
    if(!empty($row['last_checked_at']))$score+=5;
    return min(100,max(0,$score));
}

function adm_discovery_link_maps(): array
{
    $active=[];$indexed=[];$out=[];$pairs=[];$boost=[];
    try{
        $rows=adm_db()->query("SELECT l.source_page_id,l.target_page_id,l.relation_type,l.score,l.applied_at,
              COALESCE(sim.operational_status,'') source_status
            FROM seo_internal_links l
            LEFT JOIN indexation_monitor sim ON sim.page_id=l.source_page_id
            WHERE l.status='active'")->fetchAll();
        foreach($rows as $r){
            $sid=(int)$r['source_page_id'];$tid=(int)$r['target_page_id'];
            $active[$tid]=($active[$tid]??0)+1;
            $out[$sid]=($out[$sid]??0)+1;
            $pairs[$sid.':'.$tid]=true;
            if((string)$r['source_status']==='indexed')$indexed[$tid]=($indexed[$tid]??0)+1;
            if((string)$r['relation_type']==='discovery_boost'){
                $current=$boost[$tid]??null;
                if(!$current || (int)$r['score']>(int)$current['score'])$boost[$tid]=[
                    'source_page_id'=>$sid,'score'=>(int)$r['score'],'applied_at'=>(string)($r['applied_at']??'')
                ];
            }
        }
    }catch(Throwable){}
    return ['active'=>$active,'indexed'=>$indexed,'out'=>$out,'pairs'=>$pairs,'boost'=>$boost];
}

function adm_discovery_boost_refresh(bool $force=false): array
{
    if(!(bool)adm_setting('discovery_boost_enabled',true))return ['disabled'=>true,'created'=>0];
    $hours=max(3,min(72,(int)adm_setting('discovery_boost_interval_hours',12)));
    $last=(string)adm_setting('discovery_boost_last_run','');
    if(!$force && $last!=='' && strtotime($last)!==false && strtotime($last)>time()-($hours*3600)){
        return ['throttled'=>true,'created'=>0,'last'=>$last];
    }

    $db=adm_db();
    $rows=$db->query("SELECT s.id segment_id,s.slug,s.name,s.category,s.category_slug,s.objective,s.services_json,
        p.id page_id,p.route,p.title,
        COALESCE(im.operational_status,'unknown') operational_status,COALESCE(im.priority,0) monitor_priority,
        ix.last_checked_at,
        COALESCE(g.score,0) geo_score,COALESCE(g.crawlable,0) crawlable,COALESCE(g.indexable,0) indexable,
        COALESCE(g.in_sitemap,0) in_sitemap,COALESCE(g.canonical_ok,0) canonical_ok,
        COALESCE(sc.impressions,0) impressions,COALESCE(sc.clicks,0) clicks
      FROM segments s
      JOIN pages p ON p.page_type='segment' AND p.entity_slug=s.slug
      LEFT JOIN indexation_monitor im ON im.page_id=p.id
      LEFT JOIN indexation_status ix ON ix.page_id=p.id
      LEFT JOIN geo_page_audits g ON g.page_id=p.id
      LEFT JOIN search_console_metrics sc ON sc.page_id=p.id
      WHERE p.status='published' AND s.indexable=1
      ORDER BY p.id")->fetchAll();

    $byId=[];$serviceFrequency=[];$total=max(1,count($rows));
    foreach($rows as &$r){
        $r['services']=adm_discovery_services($r);
        $r['objective_tokens']=adm_discovery_tokens((string)($r['objective']??''));
        $byId[(int)$r['page_id']]=$r;
        foreach($r['services'] as $service){
            $key=adm_discovery_normalize((string)$service);
            if($key!=='')$serviceFrequency[$key]=($serviceFrequency[$key]??0)+1;
        }
    }
    unset($r);

    // Libera reforços que já cumpriram o papel ou deixaram de ter fonte indexada.
    try{
        $stale=$db->query("SELECT l.id,l.target_page_id,l.source_page_id,
              COALESCE(tim.operational_status,'unknown') target_status,
              COALESCE(sim.operational_status,'unknown') source_status
            FROM seo_internal_links l
            LEFT JOIN indexation_monitor tim ON tim.page_id=l.target_page_id
            LEFT JOIN indexation_monitor sim ON sim.page_id=l.source_page_id
            WHERE l.relation_type='discovery_boost' AND l.status='active'")->fetchAll();
        $off=$db->prepare("UPDATE seo_internal_links SET status='observed',updated_at=NOW() WHERE id=?");
        foreach($stale as $r){
            if(in_array((string)$r['target_status'],['indexed','technical_issue','persistent'],true)
                || (string)$r['source_status']!=='indexed')$off->execute([(int)$r['id']]);
        }
    }catch(Throwable){}

    $maps=adm_discovery_link_maps();
    $runtimeCap=2;
    $batch=max(1,min(50,(int)adm_setting('discovery_boost_batch',20)));
    $minScore=max(65,min(95,(int)adm_setting('discovery_boost_min_score',74)));
    $genericPct=max(20,min(80,(int)adm_setting('discovery_boost_generic_service_percent',45)));
    $donorBoostCap=max(1,min(3,(int)adm_setting('discovery_boost_donor_cap',1)));

    $donors=[];
    foreach($rows as $r){
        if((string)$r['operational_status']!=='indexed' || !adm_discovery_technical_ok($r))continue;
        $authority=30;
        $imp=(float)$r['impressions'];$clicks=(float)$r['clicks'];$geo=(int)$r['geo_score'];
        if($imp>=20)$authority+=18;elseif($imp>=5)$authority+=12;elseif($imp>=1)$authority+=7;
        if($clicks>=1)$authority+=5;
        if($geo>=90)$authority+=8;elseif($geo>=80)$authority+=5;
        $r['authority_score']=min(100,$authority);
        $donors[]=$r;
    }

    $targets=[];
    foreach($rows as $r){
        $status=(string)$r['operational_status'];
        if(!in_array($status,['low_discovery','waiting_google'],true) || !adm_discovery_technical_ok($r))continue;
        $pid=(int)$r['page_id'];
        if((int)($maps['indexed'][$pid]??0)>0)continue;
        $urgency=$status==='low_discovery'?100:45;
        $urgency+=(int)($r['monitor_priority']??0);
        if((int)($maps['active'][$pid]??0)===0)$urgency+=15;
        if((float)$r['impressions']<=0)$urgency+=8;
        $r['discovery_urgency']=$urgency;
        $targets[]=$r;
    }
    usort($targets,static fn(array $a,array $b):int=>((int)$b['discovery_urgency'])<=>((int)$a['discovery_urgency']));

    $ins=$db->prepare("INSERT INTO seo_internal_links
      (source_page_id,target_page_id,anchor_text,relation_type,score,status,context_json,created_at,updated_at,applied_at)
      VALUES(?,?,?,?,?,'active',?,NOW(),NOW(),NOW())
      ON DUPLICATE KEY UPDATE anchor_text=VALUES(anchor_text),relation_type='discovery_boost',score=VALUES(score),
        status='active',context_json=VALUES(context_json),updated_at=NOW(),applied_at=NOW()");

    $created=0;$donorUse=[];$considered=0;$noAffinity=0;
    foreach($targets as $target){
        if($created>=$batch)break;
        $tid=(int)$target['page_id'];$rank=[];$considered++;
        foreach($donors as $source){
            $sid=(int)$source['page_id'];
            if($sid===$tid)continue;
            if(($maps['out'][$sid]??0)>=$runtimeCap)continue;
            if(($donorUse[$sid]??0)>=$donorBoostCap)continue;
            if(isset($maps['pairs'][$sid.':'.$tid]))continue;

            $sameCategory=(string)$source['category_slug']===(string)$target['category_slug'];
            $shared=array_values(array_intersect($source['services'],$target['services']));
            $specificWeight=0.0;$signals=[];
            foreach($shared as $service){
                $key=adm_discovery_normalize((string)$service);
                $freq=(int)($serviceFrequency[$key]??$total);
                $pct=($freq/$total)*100;
                if($pct>$genericPct)continue;
                $w=$pct<=10?1.0:($pct<=25?.7:.45);
                $specificWeight+=$w;$signals[]=['service'=>$service,'weight'=>$w,'frequency_percent'=>round($pct,1)];
            }
            $objective=adm_discovery_jaccard($source['objective_tokens'],$target['objective_tokens']);
            if(!$sameCategory && $specificWeight<.7 && $objective<24)continue;

            $affinity=42
                +($sameCategory?22:0)
                +min(18,$specificWeight*12)
                +min(10,$objective*.28);
            $score=(int)min(100,round(
                $affinity
                +min(8,(int)$source['authority_score']*.10)
                +((string)$target['operational_status']==='low_discovery'?5:0)
            ));
            if($score<$minScore)continue;
            $rank[]=['source'=>$source,'score'=>$score,'same_category'=>$sameCategory,
                'shared'=>$signals,'objective_overlap'=>round($objective,1),'affinity'=>round($affinity,1)];
        }

        usort($rank,static function(array $a,array $b):int{
            if($a['score']!==$b['score'])return $b['score']<=>$a['score'];
            return ((int)$b['source']['authority_score'])<=>((int)$a['source']['authority_score']);
        });
        if(!$rank){$noAffinity++;continue;}

        $best=$rank[0];$source=$best['source'];$sid=(int)$source['page_id'];
        $context=[
            'reason'=>'Google Discovery Boost: página prioritária recebeu um caminho editorial forte a partir de uma URL já indexada.',
            'target_status'=>(string)$target['operational_status'],
            'source_indexed'=>true,'source_authority'=>(int)$source['authority_score'],
            'same_category'=>(bool)$best['same_category'],'shared_services'=>$best['shared'],
            'objective_overlap'=>$best['objective_overlap'],'affinity_score'=>$best['affinity'],
        ];
        $ins->execute([
            $sid,$tid,'Marketing digital para '.$target['name'],'discovery_boost',(int)$best['score'],
            json_encode($context,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)
        ]);
        $created++;$donorUse[$sid]=($donorUse[$sid]??0)+1;
        $maps['out'][$sid]=($maps['out'][$sid]??0)+1;
        $maps['active'][$tid]=($maps['active'][$tid]??0)+1;
        $maps['indexed'][$tid]=($maps['indexed'][$tid]??0)+1;
        $maps['pairs'][$sid.':'.$tid]=true;
    }

    // Atualiza o mapa real depois das inserções e grava o Discovery Score por página.
    $maps=adm_discovery_link_maps();
    $up=$db->prepare("UPDATE indexation_monitor SET discovery_score=?,discovery_state=?,indexed_incoming_links=?,
        discovery_boosted_at=?,discovery_source_page_id=?,discovery_source_score=?,updated_at=NOW() WHERE page_id=?");
    foreach($rows as $r){
        $pid=(int)$r['page_id'];$status=(string)$r['operational_status'];
        $active=(int)($maps['active'][$pid]??0);$indexed=(int)($maps['indexed'][$pid]??0);
        if($status==='indexed')$state='indexed';
        elseif($status==='technical_issue')$state='technical';
        elseif($indexed>0)$state='reinforced';
        elseif($active>0)$state='weak_path';
        else $state='no_indexed_path';
        $boost=$maps['boost'][$pid]??null;
        $score=adm_discovery_readiness_score($r,$active,$indexed);
        $up->execute([
            $score,$state,$indexed,
            $boost&&!empty($boost['applied_at'])?$boost['applied_at']:null,
            $boost?(int)$boost['source_page_id']:null,$boost?(int)$boost['score']:0,$pid
        ]);
    }

    $current=['low_discovery'=>0,'waiting_google'=>0,'reinforced'=>0,'weak_path'=>0,'no_indexed_path'=>0,'hub_candidates'=>0];
    try{
        $monitor=$db->query("SELECT operational_status,discovery_state,COUNT(*) c
          FROM indexation_monitor GROUP BY operational_status,discovery_state")->fetchAll();
        foreach($monitor as $m){
            $status=(string)$m['operational_status'];$state=(string)$m['discovery_state'];$c=(int)$m['c'];
            if(isset($current[$status]))$current[$status]+=$c;
            if(in_array($status,['low_discovery','waiting_google'],true) && isset($current[$state]))$current[$state]+=$c;
            if($status==='low_discovery' && $state==='no_indexed_path')$current['hub_candidates']+=$c;
        }
    }catch(Throwable){}

    $summary=$current+[
        'created'=>$created,'considered'=>$considered,'no_affinity'=>$noAffinity,
        'eligible_donors'=>count($donors),'batch'=>$batch,'min_score'=>$minScore,'at'=>adm_now()
    ];
    adm_set_setting('discovery_boost_last_run',adm_now());
    adm_set_setting('discovery_boost_last_summary',$summary,'json');
    if(function_exists('adm_autopilot_event'))adm_autopilot_event(
        'discovery_boost','success','Google Discovery Boost atualizado',
        $created.' novo(s) caminho(s) forte(s) · '.$current['reinforced'].' página(s) com fonte indexada · '.
        $current['hub_candidates'].' pouco descoberta(s) ainda sem caminho indexado.',
        null,null,$summary
    );
    return $summary;
}

function adm_discovery_boost_stats(): array
{
    $summary=adm_setting('discovery_boost_last_summary',[]);
    if(!is_array($summary))$summary=[];
    $out=[
        'low_discovery'=>(int)($summary['low_discovery']??0),
        'waiting_google'=>(int)($summary['waiting_google']??0),
        'reinforced'=>(int)($summary['reinforced']??0),
        'weak_path'=>(int)($summary['weak_path']??0),
        'no_indexed_path'=>(int)($summary['no_indexed_path']??0),
        'hub_candidates'=>(int)($summary['hub_candidates']??0),
        'created'=>(int)($summary['created']??0),
        'eligible_donors'=>(int)($summary['eligible_donors']??0),
        'last'=>(string)adm_setting('discovery_boost_last_run',''),
        'interval_hours'=>max(3,min(72,(int)adm_setting('discovery_boost_interval_hours',12))),
    ];
    try{
        $r=adm_db()->query("SELECT
          SUM(operational_status='low_discovery') low_discovery,
          SUM(operational_status='waiting_google') waiting_google,
          SUM(operational_status IN ('low_discovery','waiting_google') AND discovery_state='reinforced') reinforced,
          SUM(operational_status IN ('low_discovery','waiting_google') AND discovery_state='weak_path') weak_path,
          SUM(operational_status IN ('low_discovery','waiting_google') AND discovery_state='no_indexed_path') no_indexed_path,
          SUM(operational_status='low_discovery' AND discovery_state='no_indexed_path') hub_candidates
          FROM indexation_monitor")->fetch()?:[];
        foreach(['low_discovery','waiting_google','reinforced','weak_path','no_indexed_path','hub_candidates'] as $k){
            if($r[$k]!==null)$out[$k]=(int)$r[$k];
        }
    }catch(Throwable){}
    return $out;
}

function adm_indexation_stats(): array
{
    $summary=adm_setting('indexation_intelligence_last_summary',[]);
    if(!is_array($summary))$summary=[];
    $out=[
        'pages'=>(int)($summary['pages']??0),'indexed'=>(int)($summary['indexed']??0),
        'waiting_google'=>(int)($summary['waiting_google']??0),'low_discovery'=>(int)($summary['low_discovery']??0),
        'technical_issue'=>(int)($summary['technical_issue']??0),'persistent'=>(int)($summary['persistent']??0),
        'queued'=>(int)($summary['queued']??0),'last'=>(string)adm_setting('indexation_intelligence_last_run','')
    ];
    try{
        if($out['pages']===0){
            $r=adm_db()->query("SELECT COUNT(*) pages,
              SUM(operational_status='indexed') indexed,
              SUM(operational_status='waiting_google') waiting_google,
              SUM(operational_status='low_discovery') low_discovery,
              SUM(operational_status='technical_issue') technical_issue,
              SUM(operational_status='persistent') persistent
              FROM indexation_monitor")->fetch()?:[];
            foreach(['pages','indexed','waiting_google','low_discovery','technical_issue','persistent'] as $k)$out[$k]=(int)($r[$k]??0);
        }
        $out['queue_now']=(int)adm_db()->query("SELECT COUNT(*) FROM jobs WHERE type='url_inspection' AND status IN ('pending','retry','processing')")->fetchColumn();
    }catch(Throwable){$out['queue_now']=0;}
    return $out;
}

function adm_indexation_rows(int $limit=600): array
{
    $limit=max(1,min(1000,$limit));
    return adm_indexation_base_query(" ORDER BY COALESCE(im.priority,0) DESC,COALESCE(ix.last_checked_at,'1970-01-01') ASC,COALESCE(sc.impressions,0) DESC,p.route LIMIT ".$limit);
}

function adm_indexation_status_label(string $status): string
{
    return match($status){
        'indexed'=>'Indexada',
        'waiting_google'=>'Aguardando Google',
        'low_discovery'=>'Pouco descoberta',
        'technical_issue'=>'Problema técnico',
        'persistent'=>'Exceção persistente',
        default=>'Em diagnóstico'
    };
}

function adm_indexation_status_tone(string $status): string
{
    return match($status){
        'indexed'=>'on',
        'technical_issue','persistent'=>'off',
        default=>'pending'
    };
}

function adm_indexation_action_label(array $r): string
{
    $status=(string)($r['operational_status']??'');
    if($status==='indexed')return 'Monitorar';
    if($status==='technical_issue'){
        if(!(int)($r['indexable']??1) || !(int)($r['crawlable']??1))return 'Revisão técnica';
        return 'Autopilot técnico';
    }
    if($status==='persistent')return 'Revisão persistente';
    if($status==='low_discovery')return 'Descoberta + inspeção';
    return 'Aguardar + reinspecionar';
}

function adm_indexation_should_autopilot_inspect(int $pageId): bool
{
    if($pageId<=0 || !adm_table_exists('indexation_monitor')) return true;
    try{
        $st=adm_db()->prepare("SELECT operational_status,next_inspection_at FROM indexation_monitor WHERE page_id=? LIMIT 1");
        $st->execute([$pageId]);$r=$st->fetch();
        if(!$r) return true;
        $status=(string)($r['operational_status']??'');
        if(in_array($status,['indexed','technical_issue'],true)) return false;
        $next=(string)($r['next_inspection_at']??'');
        return $next==='' || strtotime($next)===false || strtotime($next)<=time();
    }catch(Throwable){
        return true;
    }
}

function adm_indexation_timeline(int $pageId): array
{
    $items=[];
    if($pageId<=0)return $items;
    try{
        $st=adm_db()->prepare("SELECT checked_at,verdict,coverage_state,last_crawl_at FROM indexation_history WHERE page_id=? ORDER BY checked_at DESC LIMIT 12");
        $st->execute([$pageId]);
        foreach($st->fetchAll() as $h){
            $items[]=[
                'at'=>(string)$h['checked_at'],'type'=>'inspection','title'=>'Inspeção Google',
                'message'=>(string)($h['coverage_state']?:$h['verdict']?:'Sem estado retornado')
            ];
        }
    }catch(Throwable){}
    try{
        $st=adm_db()->prepare("SELECT created_at,event_type,title,message,severity FROM autopilot_events WHERE page_id=? ORDER BY created_at DESC LIMIT 16");
        $st->execute([$pageId]);
        foreach($st->fetchAll() as $e){
            $items[]=[
                'at'=>(string)$e['created_at'],'type'=>(string)$e['event_type'],'title'=>(string)$e['title'],
                'message'=>(string)($e['message']??'')
            ];
        }
    }catch(Throwable){}
    usort($items,static fn(array $a,array $b):int=>strcmp((string)$b['at'],(string)$a['at']));
    return array_slice($items,0,20);
}

function adm_view_indexation_intelligence(): void
{
    $st=adm_indexation_stats();
    $rows=adm_indexation_rows(600);
    $detail=max(0,(int)($_GET['detail']??0));
    $detailRow=null;$timeline=[];
    if($detail>0){
        foreach($rows as $r)if((int)$r['page_id']===$detail){$detailRow=$r;break;}
        $timeline=adm_indexation_timeline($detail);
    }
    ?>
    <div class="metric-grid">
      <?=adm_metric('Indexadas',(string)$st['indexed'],$st['pages'].' páginas monitoradas','good')?>
      <?=adm_metric('Aguardando Google',(string)$st['waiting_google'],'detectadas/rastreadas, sem falha técnica','neutral')?>
      <?=adm_metric('Pouco descobertas',(string)$st['low_discovery'],'Google ainda não reconheceu ou falta inspeção',$st['low_discovery']?'warn':'good')?>
      <?=adm_metric('Problema técnico',(string)$st['technical_issue'],'corrigir antes de insistir',$st['technical_issue']?'warn':'good')?>
    </div>
    <div class="metric-grid" style="margin-top:12px">
      <?=adm_metric('Exceções persistentes',(string)$st['persistent'],'após verificações repetidas',$st['persistent']?'warn':'good')?>
      <?=adm_metric('Inspeções na fila',(string)($st['queue_now']??0),'URL Inspection em processamento','neutral')?>
      <?=adm_metric('Última inteligência',$st['last']?:'—','ciclo automático','neutral')?>
      <?=adm_metric('Decisão final','Google','Cotativa prepara e acompanha; não força indexação','neutral')?>
    </div>

    <section class="panel">
      <div class="panel-head">
        <div><span class="eyebrow">Indexation Intelligence</span><h2>Detectar → diagnosticar → preparar → inspecionar → acompanhar.</h2></div>
        <div class="form-actions">
          <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="refresh_indexation_intelligence"><button class="btn primary">Atualizar inteligência</button></form>
          <a class="btn ghost" href="<?=adm_e(adm_url('search-console'))?>">Search Console</a>
        </div>
      </div>
      <p class="muted">A demora do Google não vira automaticamente uma reescrita por IA. O sistema separa espera normal, pouca descoberta, falha técnica e persistência; reinspeções respeitam cooldown e prioridade.</p>
      <div class="inline-note"><strong>Automático:</strong> páginas tecnicamente saudáveis aguardam o Google; URLs pouco descobertas entram em inspeção no prazo; problemas técnicos ficam com o Autopilot; casos persistentes sobem para revisão após múltiplas verificações.</div>
    </section>

    <?php $boost=adm_discovery_boost_stats(); ?>
    <div class="metric-grid" style="margin-top:14px">
      <?=adm_metric('Reforçadas',(string)$boost['reinforced'],'recebem caminho de página já indexada',$boost['reinforced']?'good':'neutral')?>
      <?=adm_metric('Sem caminho indexado',(string)$boost['no_indexed_path'],'prioridade para descoberta',$boost['no_indexed_path']?'warn':'good')?>
      <?=adm_metric('Caminho fraco',(string)$boost['weak_path'],'há link ativo, mas sem fonte indexada','neutral')?>
      <?=adm_metric('Candidatas a hub',(string)$boost['hub_candidates'],'pouco descobertas ainda sem rota forte',$boost['hub_candidates']?'neutral':'good')?>
    </div>
    <section class="panel" style="margin-top:14px">
      <div class="panel-head">
        <div><span class="eyebrow">Google Discovery Boost</span><h2>Levar o Google até as páginas certas sem reescrever conteúdo.</h2></div>
        <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="refresh_discovery_boost"><button class="btn primary">Executar Discovery Boost</button></form>
      </div>
      <p class="muted">Prioriza primeiro URLs pouco descobertas. O motor procura uma página já indexada, tecnicamente saudável e semanticamente próxima; só cria o reforço quando a afinidade passa do limite de segurança. Não consome Gemini.</p>
      <div class="inline-note"><strong>Último ciclo:</strong> <?=$boost['created']?> novo(s) reforço(s) · <?=$boost['eligible_donors']?> fonte(s) indexada(s) elegível(is) · atualização a cada <?=$boost['interval_hours']?>h · última execução <?=adm_e($boost['last']?:'ainda não executada')?>.</div>
    </section>

    <?php if($detailRow):?>
      <section class="panel" style="margin-top:14px">
        <div class="panel-head"><div><span class="eyebrow">Linha do tempo</span><h2><?=adm_e((string)($detailRow['title']?:$detailRow['route']))?></h2><p class="muted"><?=adm_e((string)$detailRow['route'])?></p></div><div class="form-actions"><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="force_indexation_inspection"><input type="hidden" name="page_id" value="<?=(int)$detailRow['page_id']?>"><button class="btn primary">Inspecionar agora</button></form><a class="btn ghost" href="<?=adm_e(adm_url('indexation'))?>">Fechar histórico</a></div></div>
        <div class="system-list">
          <div><span>Status operacional</span><strong><?=adm_e(adm_indexation_status_label((string)($detailRow['operational_status']??'')))?></strong></div>
          <div><span>Google</span><strong><?=adm_e((string)($detailRow['coverage_state']?:'Não inspecionada'))?></strong></div>
          <div><span>Última inspeção</span><strong><?=adm_e((string)($detailRow['last_checked_at']?:'—'))?></strong></div>
          <div><span>Próxima verificação</span><strong><?=adm_e((string)($detailRow['next_inspection_at']?:'Conforme ação técnica'))?></strong></div>
          <div><span>Discovery Score</span><strong><?=(int)($detailRow['discovery_score']??0)?>/100</strong></div>
          <div><span>Caminho indexado</span><strong><?=(int)($detailRow['indexed_incoming_links']??0)?> fonte(s)</strong></div>
        </div>
        <?php if(!$timeline):?><div class="empty-chart"><strong>Ainda sem histórico acumulado</strong><p>As próximas inspeções passarão a compor esta linha do tempo.</p></div>
        <?php else:?><div class="mini-list" style="margin-top:16px"><?php foreach($timeline as $t):?><span><strong><?=adm_e((string)$t['at'])?> · <?=adm_e((string)$t['title'])?></strong><br><?=adm_e((string)$t['message'])?></span><?php endforeach;?></div><?php endif;?>
      </section>
    <?php endif;?>

    <section class="panel" style="margin-top:14px">
      <div class="panel-head"><div><span class="eyebrow">Páginas monitoradas</span><h2>O que está acontecendo com cada URL</h2></div><span class="soft-tag"><?=count($rows)?> exibidas</span></div>
      <div class="table-wrap"><table class="data-table"><thead><tr>
        <th>Página</th><th>Status operacional</th><th>Google</th><th>Descoberta</th><th>Discovery Boost</th><th>Autopilot</th><th>Próxima verificação</th><th></th>
      </tr></thead><tbody>
      <?php foreach($rows as $r):
        $status=(string)($r['operational_status']??'unknown');
        $tone=adm_indexation_status_tone($status);
        $signals=[];
        $signals[]=(int)($r['in_sitemap']??0)===1?'Sitemap ✓':'Sitemap ×';
        $signals[]=(int)($r['canonical_ok']??0)===1?'Canonical ✓':'Canonical ×';
        $signals[]=(int)($r['incoming_links']??0).' link(s) estratégico(s)';
      ?>
        <tr>
          <td><strong><?=adm_e((string)($r['title']?:$r['route']))?></strong><small><?=adm_e((string)$r['route'])?></small></td>
          <td><span class="pill <?=$tone?>"><?=adm_e(adm_indexation_status_label($status))?></span><small><?=adm_e((string)($r['last_reason']?:'Aguardando diagnóstico'))?></small></td>
          <td><strong><?=adm_e((string)($r['coverage_state']?:'Não inspecionada'))?></strong><small><?=adm_e((string)($r['verdict']?:'—'))?> · rastreio <?=adm_e((string)($r['last_crawl_at']?:'—'))?></small></td>
          <td><small><?=adm_e(implode(' · ',$signals))?></small><small><?=number_format((float)($r['impressions']??0),0,',','.')?> imp. · <?=number_format((float)($r['clicks']??0),0,',','.')?> cliques</small></td>
          <td><strong><?=(int)($r['discovery_score']??0)?>/100</strong><small><?=adm_e((string)($r['discovery_state']?:'aguardando cálculo'))?> · <?=(int)($r['indexed_incoming_links']??0)?> fonte(s) indexada(s)</small></td>
          <td><strong><?=adm_e(adm_indexation_action_label($r))?></strong><small><?=adm_e((string)($r['autopilot_state']?:'observando'))?> · <?=adm_e((string)($r['last_action']?:'—'))?></small></td>
          <td><?=adm_e((string)($r['next_inspection_at']?:($status==='technical_issue'?'Após correção':'—')))?><small><?=((int)($r['consecutive_not_indexed']??0)>0)?((int)$r['consecutive_not_indexed'].' verificação(ões) sem indexar'):''?></small></td>
          <td><a class="btn ghost" href="<?=adm_e(adm_url('indexation',['detail'=>(int)$r['page_id']]))?>">Histórico</a></td>
        </tr>
      <?php endforeach;?></tbody></table></div>
    </section>
    <?php
}
