<?php

declare(strict_types=1);

/**
 * Cotativa GEO / AI Visibility.
 * Readiness is a technical heuristic for discoverability, not a promise of citation or ranking.
 */

function adm_geo_base_url(): string
{
    return rtrim((string)adm_setting('site_url','https://cotativa.com'),'/');
}

function adm_geo_crawler_catalog(): array
{
    return [
        'OAI-SearchBot'=>[
            'label'=>'OpenAI Search',
            'provider'=>'OpenAI',
            'purpose'=>'Busca e citações no ChatGPT',
            'kind'=>'search',
            'default'=>'allow',
        ],
        'Claude-SearchBot'=>[
            'label'=>'Claude Search',
            'provider'=>'Anthropic',
            'purpose'=>'Busca e descoberta no Claude',
            'kind'=>'search',
            'default'=>'allow',
        ],
        'Claude-User'=>[
            'label'=>'Claude User',
            'provider'=>'Anthropic',
            'purpose'=>'Acesso solicitado pelo usuário no Claude',
            'kind'=>'user',
            'default'=>'allow',
        ],
        'GPTBot'=>[
            'label'=>'GPTBot',
            'provider'=>'OpenAI',
            'purpose'=>'Possível uso para treinamento de modelos',
            'kind'=>'training',
            'default'=>'inherit',
        ],
        'ClaudeBot'=>[
            'label'=>'ClaudeBot',
            'provider'=>'Anthropic',
            'purpose'=>'Possível uso para desenvolvimento de modelos',
            'kind'=>'training',
            'default'=>'inherit',
        ],
        'Google-Extended'=>[
            'label'=>'Google-Extended',
            'provider'=>'Google',
            'purpose'=>'Controle de uso por produtos Gemini / grounding; não controla Google Search',
            'kind'=>'training_grounding',
            'default'=>'inherit',
        ],
    ];
}

function adm_geo_crawler_settings(): array
{
    $stored=adm_setting('geo_crawler_rules',[]);
    if(!is_array($stored)) $stored=[];
    $out=[];
    foreach(adm_geo_crawler_catalog() as $agent=>$meta){
        $state=(string)($stored[$agent]??$meta['default']);
        if(!in_array($state,['allow','block','inherit'],true)) $state=(string)$meta['default'];
        $out[$agent]=$state;
    }
    return $out;
}

function adm_geo_managed_robots_block(array $rules): string
{
    $catalog=adm_geo_crawler_catalog();
    $lines=['# BEGIN COTATIVA AI CRAWLERS','# Managed by Cotativa Admin. Do not edit this block manually.'];
    foreach($catalog as $agent=>$meta){
        $state=(string)($rules[$agent]??'inherit');
        if($state==='inherit') continue;
        $lines[]='';
        $lines[]='User-agent: '.$agent;
        if($state==='block'){
            $lines[]='Disallow: /';
        }else{
            $lines[]='Allow: /';
            $lines[]='Disallow: /admin/';
            $lines[]='Disallow: /config/';
            $lines[]='Disallow: /storage/';
        }
    }
    $lines[]='';
    $lines[]='# END COTATIVA AI CRAWLERS';
    return implode("\n",$lines)."\n";
}

function adm_geo_apply_robots(array $rules): array
{
    $path=COTATIVA_ROOT.'/robots.txt';
    $current=is_file($path)?(string)@file_get_contents($path):'';
    $current=preg_replace('/\n?# BEGIN COTATIVA AI CRAWLERS.*?# END COTATIVA AI CRAWLERS\n?/s',"\n",$current) ?? $current;
    $current=rtrim($current);
    if($current==='') $current="User-agent: *\nAllow: /";

    $block=adm_geo_managed_robots_block($rules);
    $next=$current."\n\n".$block;

    if(function_exists('adm_sitemap_write_atomic')) adm_sitemap_write_atomic($path,$next);
    elseif(file_put_contents($path,$next,LOCK_EX)===false) throw new RuntimeException('Não foi possível atualizar robots.txt.');

    adm_set_setting('geo_crawler_rules',$rules,'json');
    adm_set_setting('geo_robots_applied_at',adm_now());
    return ['path'=>$path,'applied_at'=>adm_now(),'managed'=>true];
}

function adm_geo_robots_raw(): string
{
    $path=COTATIVA_ROOT.'/robots.txt';
    return is_file($path)?(string)@file_get_contents($path):'';
}

function adm_geo_managed_block_present(): bool
{
    return str_contains(adm_geo_robots_raw(),'# BEGIN COTATIVA AI CRAWLERS');
}

function adm_geo_llms_public_pages(): array
{
    $sitemap=function_exists('adm_sitemap_collect')?adm_sitemap_collect():[];
    $allowed=[];
    foreach($sitemap as $group=>$rows){
        foreach($rows as $row)$allowed[(string)$row['route']]=(string)$group;
    }
    if(!$allowed) return [];

    $rows=adm_db()->query("SELECT id,route,page_type,title,description,canonical,robots,lastmod,updated_at
        FROM pages WHERE status='published' ORDER BY route,id")->fetchAll();
    $out=[];
    foreach($rows as $row){
        $route=function_exists('adm_sitemap_normalize_route')?adm_sitemap_normalize_route((string)$row['route']):(string)$row['route'];
        if(!isset($allowed[$route])) continue;
        $row['route']=$route;
        $row['group']=$allowed[$route];
        $row['url']=function_exists('adm_sitemap_normalize_url')
            ? adm_sitemap_normalize_url((string)($row['canonical']??''),$route)
            : adm_geo_base_url().$route;
        if((string)$row['url']==='') continue;
        $out[]=$row;
    }
    return $out;
}

function adm_geo_llms_line(array $row): string
{
    $title=trim((string)($row['title']??''));
    if($title==='') $title=(string)($row['route']??$row['url']);
    $desc=trim(preg_replace('/\s+/u',' ',(string)($row['description']??''))??'');
    if(mb_strlen($desc)>180) $desc=rtrim(mb_substr($desc,0,177)).'...';
    return '- ['.$title.']('.(string)$row['url'].')'.($desc!==''?': '.$desc:'');
}

function adm_geo_generate_llms(bool $force=true): array
{
    $pages=adm_geo_llms_public_pages();
    if(!$pages) throw new RuntimeException('Nenhuma página pública elegível foi encontrada para gerar llms.txt.');

    $home=null;$byGroup=[];
    foreach($pages as $row){
        if((string)$row['route']==='/') $home=$row;
        $byGroup[(string)$row['group']][]=$row;
    }

    $siteName=(string)adm_setting('site_name','Cotativa');
    $summary=trim((string)($home['description']??''));
    if($summary==='') $summary='Site oficial da '.$siteName.'.';

    $groups=[
        'pages'=>'Páginas principais',
        'services'=>'Soluções',
        'categories'=>'Mercados e categorias',
        'articles'=>'Conteúdos',
        'cases'=>'Cases',
    ];

    $txt='# '.$siteName."\n\n> ".preg_replace('/\s+/u',' ',$summary)."\n\n";
    $txt.="Este arquivo apresenta os principais recursos públicos do site para sistemas que optem por consultar llms.txt. O sitemap XML continua sendo a fonte técnica completa de descoberta de URLs.\n\n";
    foreach($groups as $key=>$label){
        $rows=$byGroup[$key]??[];
        if(!$rows) continue;
        $txt.='## '.$label."\n\n";
        foreach($rows as $row)$txt.=adm_geo_llms_line($row)."\n";
        $txt.="\n";
    }
    $txt.="## Descoberta técnica\n\n";
    $txt.='- [Sitemap XML]('.adm_geo_base_url()."/sitemap.xml): índice completo das URLs públicas.\n";

    $full='# '.$siteName." — índice público completo\n\n";
    $full.="> Lista de páginas públicas e indexáveis gerada automaticamente pela Cotativa.\n\n";
    foreach(['pages'=>'Páginas','categories'=>'Categorias','services'=>'Soluções','articles'=>'Conteúdos','cases'=>'Cases','segments'=>'Segmentos'] as $key=>$label){
        $rows=$byGroup[$key]??[];
        if(!$rows) continue;
        $full.='## '.$label."\n\n";
        foreach($rows as $row)$full.=adm_geo_llms_line($row)."\n";
        $full.="\n";
    }

    if(function_exists('adm_sitemap_write_atomic')){
        adm_sitemap_write_atomic(COTATIVA_ROOT.'/llms.txt',$txt);
        adm_sitemap_write_atomic(COTATIVA_ROOT.'/llms-full.txt',$full);
    }else{
        if(file_put_contents(COTATIVA_ROOT.'/llms.txt',$txt,LOCK_EX)===false) throw new RuntimeException('Não foi possível gerar llms.txt.');
        if(file_put_contents(COTATIVA_ROOT.'/llms-full.txt',$full,LOCK_EX)===false) throw new RuntimeException('Não foi possível gerar llms-full.txt.');
    }

    $hash=hash('sha256',$full);
    adm_set_setting('geo_llms_hash',$hash);
    adm_set_setting('geo_llms_generated_at',adm_now());
    adm_set_setting('geo_llms_url_count',count($pages),'int');
    return ['count'=>count($pages),'generated_at'=>adm_now(),'hash'=>$hash];
}

function adm_geo_llms_source_hash(): string
{
    $rows=adm_geo_llms_public_pages();
    $parts=[];
    foreach($rows as $r)$parts[]=(string)$r['id'].'|'.(string)$r['route'].'|'.(string)($r['updated_at']??'').'|'.(string)($r['lastmod']??'');
    return hash('sha256',implode("\n",$parts));
}

function adm_geo_generate_llms_if_changed(): array
{
    if(!(bool)adm_setting('geo_llms_auto',true)) return ['changed'=>false,'disabled'=>true];
    $source=adm_geo_llms_source_hash();
    $last=(string)adm_setting('geo_llms_source_hash','');
    if($last!=='' && hash_equals($last,$source) && is_file(COTATIVA_ROOT.'/llms.txt') && is_file(COTATIVA_ROOT.'/llms-full.txt')){
        return ['changed'=>false,'count'=>(int)adm_setting('geo_llms_url_count',0)];
    }
    $r=adm_geo_generate_llms(true);
    adm_set_setting('geo_llms_source_hash',$source);
    $r['changed']=true;
    return $r;
}

function adm_geo_crawler_test_one(string $agent): array
{
    $url=adm_geo_base_url().'/';
    if(!function_exists('curl_init')) return ['agent'=>$agent,'code'=>0,'ok'=>false,'message'=>'cURL indisponível'];
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_FOLLOWLOCATION=>true,
        CURLOPT_MAXREDIRS=>4,
        CURLOPT_CONNECTTIMEOUT=>8,
        CURLOPT_TIMEOUT=>15,
        CURLOPT_USERAGENT=>$agent,
        CURLOPT_HTTPHEADER=>['Accept: text/html,application/xhtml+xml'],
        CURLOPT_RANGE=>'0-4095',
    ]);
    $started=microtime(true);
    $body=curl_exec($ch);$err=curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    $effective=(string)curl_getinfo($ch,CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    $ms=(int)round((microtime(true)-$started)*1000);
    return [
        'agent'=>$agent,'code'=>$code,'ok'=>$body!==false && $code>=200 && $code<400,
        'latency_ms'=>$ms,'effective_url'=>$effective,'message'=>$body===false?$err:'',
    ];
}

function adm_geo_test_crawlers(): array
{
    $catalog=adm_geo_crawler_catalog();$results=[];
    foreach($catalog as $agent=>$meta){
        if(!in_array($meta['kind'],['search','user'],true)) continue;
        $results[$agent]=adm_geo_crawler_test_one($agent);
    }
    adm_set_setting('geo_crawler_last_test',$results,'json');
    adm_set_setting('geo_crawler_last_test_at',adm_now());
    return $results;
}

function adm_geo_sitemap_url_set(): array
{
    $set=[];
    if(!function_exists('adm_sitemap_collect')) return $set;
    foreach(adm_sitemap_collect() as $group=>$rows){
        foreach($rows as $r)$set[(string)$r['url']]=true;
    }
    return $set;
}

function adm_geo_run_readiness_audit(): array
{
    $sitemap=adm_geo_sitemap_url_set();
    $rows=adm_db()->query("SELECT p.id,p.route,p.page_type,p.entity_slug,p.title,p.description,p.canonical,p.robots,p.status,p.content_hash,p.lastmod,p.updated_at,
            ix.verdict,ix.coverage_state,ix.google_canonical,ix.last_checked_at,
            sc.impressions,sc.clicks,sc.position
        FROM pages p
        LEFT JOIN indexation_status ix ON ix.page_id=p.id
        LEFT JOIN search_console_metrics sc ON sc.page_id=p.id
        WHERE p.status='published'
        ORDER BY p.id")->fetchAll();

    $up=adm_db()->prepare("INSERT INTO geo_page_audits(page_id,score,status,crawlable,indexable,in_sitemap,canonical_ok,title_ok,description_ok,lastmod_ok,google_indexed,issues_json,audited_at)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE score=VALUES(score),status=VALUES(status),crawlable=VALUES(crawlable),indexable=VALUES(indexable),in_sitemap=VALUES(in_sitemap),
        canonical_ok=VALUES(canonical_ok),title_ok=VALUES(title_ok),description_ok=VALUES(description_ok),lastmod_ok=VALUES(lastmod_ok),
        google_indexed=VALUES(google_indexed),issues_json=VALUES(issues_json),audited_at=NOW()");

    $sum=0;$count=0;$critical=0;$ready=0;
    foreach($rows as $r){
        $issues=[];$score=0;
        $robots=mb_strtolower((string)($r['robots']??''),'UTF-8');
        $indexable=!str_contains($robots,'noindex');
        $crawlable=!str_contains($robots,'nofollow') || $indexable;
        if($crawlable){$score+=15;}else{$issues[]='Rastreamento restrito pela configuração da página.';}
        if($indexable){$score+=10;}else{$issues[]='Página marcada como noindex.';}

        $route=function_exists('adm_sitemap_normalize_route')?adm_sitemap_normalize_route((string)$r['route']):(string)$r['route'];
        $url=function_exists('adm_sitemap_normalize_url')?adm_sitemap_normalize_url((string)($r['canonical']??''),$route):adm_geo_base_url().$route;
        $inSitemap=$url!=='' && isset($sitemap[$url]);
        if($inSitemap){$score+=15;}else{$issues[]='URL não encontrada no sitemap público.';}

        $canonical=trim((string)($r['canonical']??''));
        $canonicalOk=$canonical!=='' && ($url!=='' && str_starts_with($url,adm_geo_base_url()));
        if($canonicalOk){$score+=10;}else{$issues[]='Canonical ausente ou fora do domínio principal.';}

        $title=trim((string)($r['title']??''));$titleLen=mb_strlen($title);
        $titleOk=$titleLen>=15 && $titleLen<=75;
        if($titleOk){$score+=10;}else{$issues[]='Title precisa de revisão de clareza/tamanho.';}

        $desc=trim((string)($r['description']??''));$descLen=mb_strlen($desc);
        $descOk=$descLen>=60 && $descLen<=190;
        if($descOk){$score+=10;}else{$issues[]='Description precisa de revisão de clareza/tamanho.';}

        $lastmod=trim((string)($r['lastmod']??''));$updated=trim((string)($r['updated_at']??''));
        $lastmodOk=$lastmod!=='' || $updated!=='';
        if($lastmodOk){$score+=5;}else{$issues[]='Sem sinal confiável de última modificação.';}

        $googleIndexed=function_exists('adm_sc_is_indexed_result')
            ? adm_sc_is_indexed_result((string)($r['verdict']??''),(string)($r['coverage_state']??''))
            : ((string)($r['verdict']??'')==='PASS');
        if($googleIndexed){$score+=20;}
        elseif(!empty($r['last_checked_at'])){$score+=8;$issues[]='Google ainda não confirmou indexação.';}
        else{$score+=3;$issues[]='URL ainda não possui inspeção recente do Google.';}

        if(trim((string)($r['content_hash']??''))!==''){$score+=5;}else{$issues[]='Conteúdo sem hash editorial/estrutural registrado.';}

        $status=$score>=85?'ready':($score>=70?'good':($score>=50?'review':'critical'));
        if($status==='ready')$ready++;if($status==='critical')$critical++;
        $sum+=$score;$count++;
        $up->execute([
            (int)$r['id'],$score,$status,$crawlable?1:0,$indexable?1:0,$inSitemap?1:0,$canonicalOk?1:0,$titleOk?1:0,$descOk?1:0,$lastmodOk?1:0,$googleIndexed?1:0,
            json_encode($issues,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)
        ]);
    }
    $avg=$count?(int)round($sum/$count):0;
    adm_set_setting('geo_last_audit_at',adm_now());
    adm_set_setting('geo_readiness_average',$avg,'int');
    return ['pages'=>$count,'average'=>$avg,'ready'=>$ready,'critical'=>$critical];
}

function adm_geo_readiness_rows(int $limit=600): array
{
    $limit=max(1,min(1000,$limit));
    return adm_db()->query("SELECT g.*,p.route,p.title,p.page_type,p.entity_slug,ix.coverage_state,sc.impressions,sc.clicks,sc.position
        FROM geo_page_audits g
        JOIN pages p ON p.id=g.page_id
        LEFT JOIN indexation_status ix ON ix.page_id=p.id
        LEFT JOIN search_console_metrics sc ON sc.page_id=p.id
        ORDER BY g.score ASC,COALESCE(sc.impressions,0) DESC,p.route
        LIMIT ".$limit)->fetchAll();
}

function adm_geo_stats(): array
{
    $avg=(int)adm_setting('geo_readiness_average',0);
    $rows=adm_table_exists('geo_page_audits')?adm_geo_readiness_rows(1000):[];
    $ready=0;$review=0;$critical=0;
    foreach($rows as $r){
        if($r['status']==='ready')$ready++;
        elseif($r['status']==='critical')$critical++;
        else $review++;
    }
    $rules=adm_geo_crawler_settings();
    $managed=adm_geo_managed_block_present();
    $searchAllowed=0;
    if($managed){
        foreach(adm_geo_crawler_catalog() as $agent=>$meta){
            if(in_array($meta['kind'],['search','user'],true) && ($rules[$agent]??'inherit')==='allow')$searchAllowed++;
        }
    }
    return [
        'average'=>$avg,'pages'=>count($rows),'ready'=>$ready,'review'=>$review,'critical'=>$critical,
        'search_allowed'=>$searchAllowed,
        'llms_exists'=>is_file(COTATIVA_ROOT.'/llms.txt'),
        'llms_full_exists'=>is_file(COTATIVA_ROOT.'/llms-full.txt'),
        'llms_generated_at'=>(string)adm_setting('geo_llms_generated_at',''),
        'llms_count'=>(int)adm_setting('geo_llms_url_count',0),
        'robots_managed'=>$managed,
        'crawler_test'=>(array)adm_setting('geo_crawler_last_test',[]),
        'crawler_test_at'=>(string)adm_setting('geo_crawler_last_test_at',''),
    ];
}
