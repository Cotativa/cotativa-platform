<?php

declare(strict_types=1);

function runtime_db(): ?PDO
{
    static $db = false;
    if ($db instanceof PDO) return $db;
    if ($db === null) return null;
    $file = dirname(__DIR__) . '/config/database.php';
    if (!is_file($file) || !is_file(dirname(__DIR__) . '/storage/install.lock')) { $db=null; return null; }
    try {
        $c=require $file;
        $db=new PDO('mysql:host='.$c['host'].';port='.($c['port']??3306).';dbname='.$c['database'].';charset=utf8mb4',$c['username'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
        return $db;
    } catch(Throwable $e){ @file_put_contents(dirname(__DIR__).'/storage/logs/runtime-db.log','['.date('c').'] '.$e->getMessage().PHP_EOL,FILE_APPEND); $db=null; return null; }
}
function runtime_setting(string $key,mixed $default=null):mixed{
    $db=runtime_db();if(!$db)return $default;try{$s=$db->prepare('SELECT setting_value,value_type FROM settings WHERE setting_key=? LIMIT 1');$s->execute([$key]);$r=$s->fetch();if(!$r)return $default;$v=$r['setting_value'];if($r['value_type']==='bool')return $v==='1';if($r['value_type']==='int')return(int)$v;if($r['value_type']==='json')return json_decode((string)$v,true)??$default;return $v;}catch(Throwable){return $default;}}
function runtime_integration(string $slug):array{$db=runtime_db();if(!$db)return['enabled'=>false,'config'=>[]];try{$s=$db->prepare('SELECT enabled,config_json FROM integrations WHERE slug=? LIMIT 1');$s->execute([$slug]);$r=$s->fetch();if(!$r)return['enabled'=>false,'config'=>[]];return['enabled'=>(bool)$r['enabled'],'config'=>json_decode((string)$r['config_json'],true)?:[]];}catch(Throwable){return['enabled'=>false,'config'=>[]];}}
function runtime_content(string $table,bool $assoc=false):?array{
    $db=runtime_db();if(!$db||runtime_setting('content_source','files')!=='database')return null;
    $allowed=['segments','categories','services','articles','case_studies'];if(!in_array($table,$allowed,true))return null;
    try{$rows=$db->query("SELECT slug,payload_json FROM `$table` ORDER BY id")->fetchAll();if(!$rows)return null;$out=[];foreach($rows as $r){$v=json_decode((string)$r['payload_json'],true);if(!is_array($v))continue;if($assoc)$out[$r['slug']]=$v;else$out[]=$v;}return$out;}catch(Throwable){return null;}
}


function runtime_normalize_path(string $path): string
{
    $path=(string)(parse_url(trim($path),PHP_URL_PATH)?:'/');
    $path='/'.trim($path,'/');
    return $path==='/'?'/':$path.'/';
}

function runtime_apply_redirects(): void
{
    if(PHP_SAPI==='cli') return;
    $db=runtime_db();if(!$db)return;
    $current=runtime_normalize_path((string)($_SERVER['REQUEST_URI']??'/'));
    try{
        $st=$db->prepare("SELECT * FROM seo_redirects WHERE source_path=? AND status='active' LIMIT 1");
        $st->execute([$current]);$r=$st->fetch();if(!$r)return;
        $target=trim((string)$r['target_url']);if($target==='')return;
        $site=rtrim((string)runtime_setting('site_url','https://cotativa.com'),'/');
        if(str_starts_with($target,'/'))$target=$site.runtime_normalize_path($target);
        $targetPath=runtime_normalize_path((string)(parse_url($target,PHP_URL_PATH)?:'/'));
        if($targetPath===$current)return;
        $query=(string)(parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_QUERY)?:'');
        if($query!=='' && parse_url($target,PHP_URL_QUERY)===null)$target.=(str_contains($target,'?')?'&':'?').$query;
        try{$db->prepare("UPDATE seo_redirects SET hits=hits+1,last_hit_at=NOW(),updated_at=NOW() WHERE id=?")->execute([(int)$r['id']]);}catch(Throwable){}
        header('Location: '.$target,true,in_array((int)$r['http_code'],[301,302],true)?(int)$r['http_code']:301);
        exit;
    }catch(Throwable){}
}

function runtime_internal_links_for_path(string $path,int $limit=2): array
{
    $db=runtime_db();if(!$db)return[];
    $limit=max(1,min(2,$limit));$source=runtime_normalize_path($path);
    try{
        $st=$db->prepare("SELECT l.anchor_text,l.relation_type,l.score,p.route,p.title,p.description
          FROM pages sp
          JOIN seo_internal_links l ON l.source_page_id=sp.id AND l.status='active'
          JOIN pages p ON p.id=l.target_page_id AND p.status='published'
          WHERE sp.route=?
          ORDER BY l.score DESC,l.id ASC
          LIMIT ".$limit);
        $st->execute([$source]);return $st->fetchAll()?:[];
    }catch(Throwable){return[];}
}
