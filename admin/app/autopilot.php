<?php

declare(strict_types=1);

/**
 * Cotativa SEO Autopilot / Full Automation.
 *
 * Detecta pendências técnicas/editoriais, cria tarefas, aplica correções seguras,
 * agenda inspeções, valida a melhora e mantém snapshot para rollback.
 */

function adm_autopilot_settings(): array
{
    return [
        'enabled'=>(bool)adm_setting('autopilot_enabled',true),
        'metadata'=>(bool)adm_setting('autopilot_metadata_enabled',true),
        'technical'=>(bool)adm_setting('autopilot_technical_enabled',true),
        'editorial'=>(bool)adm_setting('autopilot_editorial_enabled',true),
        'inspection'=>(bool)adm_setting('autopilot_inspection_enabled',true),
        'rollback'=>(bool)adm_setting('autopilot_rollback_enabled',true),
        'batch'=>max(1,min(50,(int)adm_setting('autopilot_batch_size',12))),
        'daily_limit'=>max(5,min(500,(int)adm_setting('autopilot_daily_change_limit',80))),
        'scan_minutes'=>max(5,min(1440,(int)adm_setting('autopilot_scan_interval_minutes',15))),
        'inspection_cooldown_hours'=>max(1,min(720,(int)adm_setting('autopilot_inspection_cooldown_hours',72))),
        'editorial_regen_attempts'=>max(0,min(5,(int)adm_setting('autopilot_editorial_regen_attempts',3))),
        'intelligence_router'=>(bool)adm_setting('autopilot_intelligence_router_enabled',true),
        'performance_review'=>(bool)adm_setting('autopilot_performance_review_enabled',true),
        'performance_min_impressions'=>max(5,min(5000,(int)adm_setting('autopilot_performance_min_impressions',30))),
        'performance_review_days'=>max(3,min(90,(int)adm_setting('autopilot_performance_review_days',14))),
        'persistent_ai_review'=>(bool)adm_setting('autopilot_persistent_ai_review_enabled',true),
        'ai_jobs_per_cycle'=>max(1,min(10,(int)adm_setting('autopilot_ai_jobs_per_cycle',3))),
    ];
}

function adm_autopilot_job_exists(string $type,int $pageId): bool
{
    $st=adm_db()->prepare("SELECT COUNT(*) FROM jobs WHERE type=? AND status IN ('pending','retry','processing') AND payload_json LIKE ?");
    $st->execute([$type,'%\"page_id\":'.$pageId.'%']);
    return (int)$st->fetchColumn()>0;
}

function adm_autopilot_enqueue(string $type,array $payload,int $priority=45,int $delayMinutes=0): bool
{
    $pageId=(int)($payload['page_id']??0);
    if($pageId>0 && adm_autopilot_job_exists($type,$pageId)) return false;

    $runAfter=$delayMinutes>0?'DATE_ADD(NOW(),INTERVAL '.max(1,$delayMinutes).' MINUTE)':'NOW()';
    $sql="INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,created_at,updated_at)
          VALUES(?,?,'pending',?,0,3,$runAfter,NOW(),NOW())";
    adm_db()->prepare($sql)->execute([$type,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$priority]);
    return true;
}

function adm_autopilot_state_set(int $pageId,array $data): void
{
    if($pageId<=0 || !adm_table_exists('autopilot_page_state')) return;
    try{
        adm_db()->prepare("INSERT INTO autopilot_page_state(page_id,state,created_at,updated_at)
            VALUES(?,'observing',NOW(),NOW()) ON DUPLICATE KEY UPDATE updated_at=NOW()")->execute([$pageId]);
        $allowed=['state','last_score','last_verified_score','last_scan_at','last_action','last_action_at','last_inspection_requested_at','inspection_cooldown_until','editorial_regens','last_error'];
        foreach($allowed as $key){
            if(!array_key_exists($key,$data)) continue;
            adm_db()->prepare("UPDATE autopilot_page_state SET ".$key."=?,updated_at=NOW() WHERE page_id=?")->execute([$data[$key],$pageId]);
        }
    }catch(Throwable $e){adm_log('AUTOPILOT_STATE_ERROR',['page_id'=>$pageId,'error'=>$e->getMessage()]);}
}
function adm_autopilot_state_get(int $pageId): array
{
    if($pageId<=0 || !adm_table_exists('autopilot_page_state')) return [];
    try{$st=adm_db()->prepare("SELECT * FROM autopilot_page_state WHERE page_id=? LIMIT 1");$st->execute([$pageId]);return $st->fetch()?:[];}
    catch(Throwable){return [];}
}

function adm_autopilot_queue_inspection(int $pageId,bool $force=false): bool
{
    if(!(bool)adm_setting('autopilot_inspection_enabled',true)) return false;
    $hours=max(12,min(720,(int)adm_setting('autopilot_inspection_cooldown_hours',72)));

    if(!$force && adm_table_exists('indexation_status')){
        $st=adm_db()->prepare("SELECT last_checked_at FROM indexation_status WHERE page_id=? LIMIT 1");
        $st->execute([$pageId]);$last=(string)($st->fetchColumn()?:'');
        if($last!=='' && strtotime($last)!==false && strtotime($last)>time()-($hours*3600)) return false;
    }

    $queued=adm_autopilot_enqueue('url_inspection',['page_id'=>$pageId],30,0);
    if($queued){
        $until=date('Y-m-d H:i:s',time()+($hours*3600));
        adm_autopilot_state_set($pageId,['state'=>'inspection_queued','last_inspection_requested_at'=>adm_now(),'inspection_cooldown_until'=>$until,'last_action'=>'url_inspection','last_action_at'=>adm_now()]);
        adm_autopilot_event('inspection_queued','info','Inspeção Google adicionada à fila','Cooldown de '.$hours.'h para nova solicitação.',$pageId);
    }
    return $queued;
}

function adm_autopilot_schedule_verify(): void
{
    $st=adm_db()->query("SELECT COUNT(*) FROM jobs WHERE type='autopilot_verify' AND status IN ('pending','retry','processing')");
    if((int)$st->fetchColumn()>0) return;
    adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,created_at,updated_at)
        VALUES('autopilot_verify','{}','pending',35,0,3,DATE_ADD(NOW(),INTERVAL 2 MINUTE),NOW(),NOW())")->execute();
}

function adm_autopilot_page(int $pageId): array
{
    $st=adm_db()->prepare("SELECT p.*,g.score geo_score,g.status geo_status,g.in_sitemap,g.canonical_ok,g.title_ok,g.description_ok,g.google_indexed,g.issues_json,
        s.id segment_id,s.name segment_name,s.category segment_category,s.objective segment_objective
        FROM pages p
        LEFT JOIN geo_page_audits g ON g.page_id=p.id
        LEFT JOIN segments s ON p.page_type='segment' AND s.slug=p.entity_slug
        WHERE p.id=? LIMIT 1");
    $st->execute([$pageId]);
    $row=$st->fetch();
    if(!$row) throw new RuntimeException('Página não encontrada para o Autopilot.');
    return $row;
}

function adm_autopilot_json(string $text): array
{
    $text=trim($text);
    $text=preg_replace('/^\xEF\xBB\xBF/','',$text)??$text;
    $text=preg_replace('/^\x60\x60\x60(?:json)?\s*|\s*\x60\x60\x60$/u','',$text)??$text;
    $j=json_decode($text,true);
    if(is_array($j)) return $j;
    $a=strpos($text,'{');$b=strrpos($text,'}');
    if($a!==false && $b!==false && $b>$a){
        $j=json_decode(substr($text,$a,$b-$a+1),true);
        if(is_array($j)) return $j;
    }
    throw new RuntimeException('A IA não retornou JSON válido para a correção SEO.');
}

function adm_autopilot_normalize_meta(string $value): string
{
    $value=mb_strtolower(trim(preg_replace('/\s+/u',' ',$value)??''),'UTF-8');
    $value=strtr($value,[
        'á'=>'a','à'=>'a','ã'=>'a','â'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
        'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','õ'=>'o','ô'=>'o','ö'=>'o',
        'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c'
    ]);
    $value=preg_replace('/[^\p{L}\p{N} ]+/u',' ',$value)??$value;
    return trim(preg_replace('/\s+/u',' ',$value)??$value);
}

function adm_autopilot_title_core(string $value): string
{
    $v=adm_autopilot_normalize_meta($value);
    $site=adm_autopilot_normalize_meta((string)adm_setting('site_name','Cotativa'));
    if($site!=='') $v=preg_replace('/\b'.preg_quote($site,'/').'\b/u',' ',$v)??$v;

    $boilerplate=[
        'marketing digital para','marketing para','estrategia digital para','presenca digital para',
        'sites seo google e tecnologia para negocios','sites seo e google para','solucoes digitais para'
    ];
    foreach($boilerplate as $phrase){
        $v=preg_replace('/\b'.preg_quote($phrase,'/').'\b/u',' ',$v)??$v;
    }

    $noise=['marketing','digital','seo','google','site','sites','negocio','negocios','empresa','empresas','para','e','de','da','do','das','dos'];
    $parts=preg_split('/\s+/u',trim($v),-1,PREG_SPLIT_NO_EMPTY)?:[];
    $parts=array_values(array_filter($parts,static fn(string $p):bool=>!in_array($p,$noise,true)));
    return trim(implode(' ',$parts));
}

function adm_autopilot_meta_tokens(string $value): array
{
    $v=adm_autopilot_normalize_meta($value);
    if($v==='') return [];
    $stop=array_fill_keys([
        'a','o','as','os','e','de','da','do','das','dos','em','no','na','nos','nas','por','para','com','sem',
        'uma','um','que','se','ao','aos','ou','como','mais','sua','seu','suas','seus'
    ],true);
    $parts=preg_split('/\s+/u',$v,-1,PREG_SPLIT_NO_EMPTY)?:[];
    return array_values(array_unique(array_filter($parts,static fn(string $p):bool=>mb_strlen($p,'UTF-8')>=3 && !isset($stop[$p]))));
}

function adm_autopilot_jaccard(array $a,array $b): float
{
    if(!$a||!$b) return 0.0;
    $aa=array_fill_keys($a,true);$bb=array_fill_keys($b,true);
    $inter=count(array_intersect_key($aa,$bb));$union=count($aa+$bb);
    return $union>0?($inter/$union)*100:0.0;
}

function adm_autopilot_shingles(string $value,int $size=4): array
{
    $words=adm_autopilot_meta_tokens($value);
    if(count($words)<$size) return [];
    $out=[];
    for($i=0,$n=count($words)-$size+1;$i<$n;$i++) $out[]=implode(' ',array_slice($words,$i,$size));
    return array_values(array_unique($out));
}

function adm_autopilot_shingle_containment(string $a,string $b): float
{
    $aa=adm_autopilot_shingles($a,4);$bb=adm_autopilot_shingles($b,4);
    if(!$aa||!$bb) return 0.0;
    $common=count(array_intersect($aa,$bb));
    $base=max(1,min(count($aa),count($bb)));
    return min(100,($common/$base)*100);
}

function adm_autopilot_metadata_collision(int $pageId,string $title,string $description,array $fields=['title','description']): array
{
    $fields=array_values(array_intersect(['title','description'],$fields));
    if(!$fields) return ['duplicate'=>false,'field'=>'','route'=>'','similarity'=>0.0,'rule'=>''];

    $rows=adm_db()->prepare("SELECT id,route,title,description FROM pages WHERE id<>? AND status='published'");
    $rows->execute([$pageId]);

    $worst=['duplicate'=>false,'field'=>'','route'=>'','similarity'=>0.0,'rule'=>'','token_similarity'=>0.0,'phrase_similarity'=>0.0];
    foreach($rows->fetchAll() as $r){
        foreach($fields as $field){
            $candidate=(string)($field==='title'?$title:$description);
            $other=(string)($r[$field]??'');
            if(trim($candidate)==='' || trim($other)==='') continue;

            if($field==='title'){
                $candidateN=adm_autopilot_title_core($candidate);
                $otherN=adm_autopilot_title_core($other);
                if($candidateN==='' || $otherN==='') continue;
                if($candidateN===$otherN){
                    return ['duplicate'=>true,'field'=>'title','route'=>(string)$r['route'],'similarity'=>100.0,'rule'=>'mesma intenção específica do title','token_similarity'=>100.0,'phrase_similarity'=>100.0];
                }

                similar_text($candidateN,$otherN,$pct);
                $tokens=adm_autopilot_jaccard(adm_autopilot_meta_tokens($candidateN),adm_autopilot_meta_tokens($otherN));
                $duplicate=($pct>=94.0 && $tokens>=80.0);
                if($pct>$worst['similarity']){
                    $worst=['duplicate'=>$duplicate,'field'=>'title','route'=>(string)$r['route'],'similarity'=>(float)$pct,'rule'=>'núcleo específico do title','token_similarity'=>$tokens,'phrase_similarity'=>0.0];
                }
                if($duplicate) return $worst;
                continue;
            }

            $candidateN=adm_autopilot_normalize_meta($candidate);
            $otherN=adm_autopilot_normalize_meta($other);
            if($candidateN===$otherN){
                return ['duplicate'=>true,'field'=>'description','route'=>(string)$r['route'],'similarity'=>100.0,'rule'=>'description idêntica','token_similarity'=>100.0,'phrase_similarity'=>100.0];
            }

            similar_text($candidateN,$otherN,$rawPct);
            $tokenPct=adm_autopilot_jaccard(adm_autopilot_meta_tokens($candidate),adm_autopilot_meta_tokens($other));
            $phrasePct=adm_autopilot_shingle_containment($candidate,$other);
            $duplicate=($rawPct>=94.0 && $tokenPct>=72.0) || $phrasePct>=78.0;
            $score=max((float)$rawPct,(float)$phrasePct);

            if($score>$worst['similarity']){
                $worst=[
                    'duplicate'=>$duplicate,'field'=>'description','route'=>(string)$r['route'],
                    'similarity'=>$score,'rule'=>$phrasePct>=78.0?'frases muito repetidas':'description globalmente muito parecida',
                    'token_similarity'=>$tokenPct,'phrase_similarity'=>$phrasePct
                ];
            }
            if($duplicate) return $worst;
        }
    }
    return $worst;
}

function adm_autopilot_meta_trim(string $text,int $max): string
{
    $text=trim(preg_replace('/\s+/u',' ',$text)??$text);
    if(mb_strlen($text,'UTF-8')<=$max) return $text;
    $cut=mb_substr($text,0,$max,'UTF-8');
    $space=mb_strrpos($cut,' ',0,'UTF-8');
    if($space!==false && $space>$max-30) $cut=mb_substr($cut,0,$space,'UTF-8');
    return rtrim($cut," \t\n\r\0\x0B,.;:-");
}

function adm_autopilot_deterministic_title(array $p): string
{
    $segment=trim((string)($p['segment_name']??''));
    $site=trim((string)adm_setting('site_name','Cotativa'));
    if($segment!==''){
        $candidate='Marketing Digital para '.$segment.' | '.$site;
        if(mb_strlen($candidate,'UTF-8')<=75) return $candidate;
        $candidate=$segment.': Marketing Digital | '.$site;
        if(mb_strlen($candidate,'UTF-8')<=75) return $candidate;
        $allowed=max(12,75-mb_strlen(': Marketing Digital | '.$site,'UTF-8'));
        return adm_autopilot_meta_trim($segment,$allowed).': Marketing Digital | '.$site;
    }
    return adm_autopilot_meta_trim((string)($p['title']??$site),75);
}

function adm_autopilot_deterministic_description(array $p): string
{
    $segment=trim((string)($p['segment_name']??''));
    $objective=trim(preg_replace('/\s+/u',' ',strip_tags((string)($p['segment_objective']??'')))??'');
    $category=trim((string)($p['segment_category']??''));
    $lead=$segment!==''?$segment:($category!==''?$category:'este negócio');

    if($objective!==''){
        $objective=adm_autopilot_meta_trim($objective,92);
        $desc=$lead.': '.$objective.'. A Cotativa integra site, SEO e Google para apoiar essa estratégia digital.';
    }else{
        $desc='Para '.$lead.', a Cotativa organiza site, SEO e Google em uma estrutura digital focada em clareza, descoberta e geração de contatos.';
    }

    $desc=adm_autopilot_meta_trim($desc,190);
    if(mb_strlen($desc,'UTF-8')<60){
        $desc=adm_autopilot_meta_trim($desc.' Conheça a abordagem e fale com a Cotativa sobre as prioridades do negócio.',190);
    }
    return $desc;
}

function adm_autopilot_metadata_with_ai(array $p): array
{
    require_once __DIR__.'/gemini.php';

    $title=trim((string)($p['title']??''));
    $desc=trim((string)($p['description']??''));
    $needTitle=empty($p['title_ok']) || mb_strlen($title,'UTF-8')<15 || mb_strlen($title,'UTF-8')>75;
    $needDesc=empty($p['description_ok']) || mb_strlen($desc,'UTF-8')<60 || mb_strlen($desc,'UTF-8')>190;
    if(!$needTitle && !$needDesc) return ['title'=>$title,'description'=>$desc,'model'=>'','attempts'=>0,'fallback'=>false];

    $fields=[];
    if($needTitle)$fields[]='title';
    if($needDesc)$fields[]='description';

    // Title de segmento é determinístico e barato: não consome IA se já ficar único.
    $fixedTitle=$title;
    if($needTitle){
        $candidate=adm_autopilot_deterministic_title($p);
        $collision=adm_autopilot_metadata_collision((int)$p['id'],$candidate,$desc,['title']);
        if(mb_strlen($candidate,'UTF-8')>=15 && mb_strlen($candidate,'UTF-8')<=75 && empty($collision['duplicate'])){
            $fixedTitle=$candidate;
            $needTitle=false;
            $fields=array_values(array_diff($fields,['title']));
        }
    }
    if(!$needTitle && !$needDesc) return ['title'=>$fixedTitle,'description'=>$desc,'model'=>'','attempts'=>0,'fallback'=>true];

    $context=[
        'route'=>(string)$p['route'],
        'page_type'=>(string)$p['page_type'],
        'current_title'=>$fixedTitle,
        'current_description'=>$desc,
        'segment_name'=>(string)($p['segment_name']??''),
        'segment_category'=>(string)($p['segment_category']??''),
        'segment_objective'=>(string)($p['segment_objective']??''),
        'site_name'=>(string)adm_setting('site_name','Cotativa'),
        'business'=>'Sites, SEO, Google Ads, Google Perfil da Empresa, identidade digital e tecnologia para negócios',
    ];

    $maxAttempts=max(1,min(2,(int)adm_setting('autopilot_metadata_ai_attempts',2)));
    $avoid=[];$lastError='';$lastModel='';$lastCollision=[];
    for($attempt=1;$attempt<=$maxAttempts;$attempt++){
        $prompt="Você é o revisor SEO automático da Cotativa. Gere SOMENTE JSON válido com as chaves title e description. "
            ."Não invente fatos, números, certificações, localização, clientes ou garantias. "
            ."O title deve ter entre 15 e 75 caracteres. O padrão 'Marketing Digital para [segmento] | Cotativa' é permitido e NÃO deve ser evitado apenas por repetir a estrutura. "
            ."A description deve ter entre 60 e 190 caracteres e precisa ser específica para o segmento. "
            ."Evite copiar a mesma sequência de frases usada em outros segmentos. Preserve a intenção da página. "
            .(!$needTitle?"Mantenha exatamente este title: ".json_encode($fixedTitle,JSON_UNESCAPED_UNICODE).". ":"")
            .($avoid?"Evite explicitamente estas colisões já recusadas: ".json_encode($avoid,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).". ":"")
            ."DADOS:\n".json_encode($context,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

        $r=adm_gemini_request($prompt,null,null,null,null,'seo_optimization');
        if(empty($r['ok'])) throw new RuntimeException((string)($r['message']??'Falha ao gerar metadados.'));
        if(function_exists('adm_ai_increment')) adm_ai_increment();
        $lastModel=(string)($r['model']??'');

        $j=adm_autopilot_json((string)($r['detail']??''));
        $newTitle=$needTitle?trim((string)($j['title']??'')):$fixedTitle;
        $newDesc=$needDesc?trim(preg_replace('/\s+/u',' ',(string)($j['description']??''))??''):$desc;

        if($needTitle && (mb_strlen($newTitle,'UTF-8')<15 || mb_strlen($newTitle,'UTF-8')>75)){
            $lastError='Title fora da faixa segura.';$avoid[]=['field'=>'title','value'=>$newTitle];continue;
        }
        if($needDesc && (mb_strlen($newDesc,'UTF-8')<60 || mb_strlen($newDesc,'UTF-8')>190)){
            $lastError='Description fora da faixa segura.';$avoid[]=['field'=>'description','value'=>$newDesc];continue;
        }

        $collision=adm_autopilot_metadata_collision((int)$p['id'],$newTitle,$newDesc,$fields);
        if(!empty($collision['duplicate'])){
            $lastCollision=$collision;
            $fieldLabel=$collision['field']==='title'?'Title':'Description';
            $lastError=$fieldLabel.' bloqueado: '.$collision['rule'].' com '.$collision['route'].' ('.number_format((float)$collision['similarity'],1).'%).';
            $avoid[]=[
                'field'=>$collision['field'],'route'=>$collision['route'],'rule'=>$collision['rule'],
                'similarity'=>round((float)$collision['similarity'],1),'title'=>$newTitle,'description'=>$newDesc
            ];
            continue;
        }

        return ['title'=>$newTitle,'description'=>$newDesc,'model'=>$lastModel,'attempts'=>$attempt,'fallback'=>false];
    }

    // Fallback local: evita gastar o job inteiro repetindo chamadas de IA que já falharam semanticamente.
    $fallbackTitle=$needTitle?adm_autopilot_deterministic_title($p):$fixedTitle;
    $fallbackDesc=$needDesc?adm_autopilot_deterministic_description($p):$desc;
    $fallbackFields=[];
    if($needTitle)$fallbackFields[]='title';
    if($needDesc)$fallbackFields[]='description';

    if(mb_strlen($fallbackTitle,'UTF-8')>=15 && mb_strlen($fallbackTitle,'UTF-8')<=75
        && mb_strlen($fallbackDesc,'UTF-8')>=60 && mb_strlen($fallbackDesc,'UTF-8')<=190){
        $fallbackCollision=adm_autopilot_metadata_collision((int)$p['id'],$fallbackTitle,$fallbackDesc,$fallbackFields);
        if(empty($fallbackCollision['duplicate'])){
            return [
                'title'=>$fallbackTitle,'description'=>$fallbackDesc,'model'=>$lastModel,
                'attempts'=>$maxAttempts,'fallback'=>true,'fallback_reason'=>$lastError
            ];
        }
        $lastCollision=$fallbackCollision;
        $fieldLabel=$fallbackCollision['field']==='title'?'Title':'Description';
        $lastError=$fieldLabel.' bloqueado também no fallback: '.$fallbackCollision['rule'].' com '.$fallbackCollision['route'].' ('.number_format((float)$fallbackCollision['similarity'],1).'%).';
    }

    $detail=$lastError?:'Não foi possível produzir metadados distintos com segurança.';
    if($lastCollision){
        $detail.=' Campo: '.($lastCollision['field']==='title'?'title':'description').'.';
    }
    throw new RuntimeException('METADATA_UNIQUENESS_TERMINAL: '.$detail.' Nenhum novo retry automático será consumido.');
}

function adm_autopilot_record_change(int $pageId,string $type,int $beforeScore,array $before,array $after,array $issues,string $model=''): int
{
    $st=adm_db()->prepare("INSERT INTO autopilot_changes
        (page_id,change_type,status,before_score,before_json,after_json,issues_json,model,created_at,applied_at)
        VALUES(?,?,'applied',?,?,?,?,?,NOW(),NOW())");
    $st->execute([
        $pageId,$type,$beforeScore,
        json_encode($before,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        json_encode($after,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        json_encode(array_values($issues),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        $model
    ]);
    return (int)adm_db()->lastInsertId();
}

function adm_autopilot_apply_page_fix(int $pageId): array
{
    $cfg=adm_autopilot_settings();
    if(!$cfg['enabled']) return ['status'=>'disabled','page_id'=>$pageId];
    if(adm_autopilot_daily_change_count()>=$cfg['daily_limit']) return ['status'=>'daily_limit','page_id'=>$pageId];

    $p=adm_autopilot_page($pageId);
    if((string)$p['status']!=='published') return ['status'=>'skipped','page_id'=>$pageId,'reason'=>'Página não publicada.'];

    $before=[
        'title'=>(string)($p['title']??''),
        'description'=>(string)($p['description']??''),
        'canonical'=>(string)($p['canonical']??''),
        'robots'=>(string)($p['robots']??''),
        'lastmod'=>(string)($p['lastmod']??''),
    ];
    $after=$before;$changed=[];$model='';
    $issues=json_decode((string)($p['issues_json']??'[]'),true)?:[];

    if($cfg['technical'] && empty($p['canonical_ok'])){
        $route=function_exists('adm_sitemap_normalize_route')?adm_sitemap_normalize_route((string)$p['route']):(string)$p['route'];
        $after['canonical']=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/').$route;
        $changed[]='canonical';
    }

    if($cfg['metadata'] && (empty($p['title_ok']) || empty($p['description_ok']))){
        $meta=adm_autopilot_metadata_with_ai($p);
        if($meta['title']!==$after['title']){$after['title']=$meta['title'];$changed[]='title';}
        if($meta['description']!==$after['description']){$after['description']=$meta['description'];$changed[]='description';}
        $model=(string)$meta['model'];
    }

    if($changed){
        $st=adm_db()->prepare("UPDATE pages SET title=?,description=?,canonical=?,lastmod=NOW(),updated_at=NOW() WHERE id=?");
        $st->execute([$after['title'],$after['description'],$after['canonical'],$pageId]);

        $after['lastmod']=adm_now();
        $changeId=adm_autopilot_record_change($pageId,implode('+',array_unique($changed)),(int)($p['geo_score']??0),$before,$after,$issues,$model);
        adm_audit('autopilot_page_fixed','page',(string)$pageId,['change_id'=>$changeId,'fields'=>$changed,'before_score'=>(int)($p['geo_score']??0)]);
        adm_autopilot_state_set($pageId,['state'=>'changed','last_score'=>(int)($p['geo_score']??0),'last_action'=>'page_fix','last_action_at'=>adm_now(),'last_error'=>null]);
        adm_autopilot_event('page_changed','success','Página corrigida automaticamente','Campos alterados: '.implode(', ',$changed).'.',$pageId,$changeId,['before_score'=>(int)($p['geo_score']??0),'model'=>$model]);

        if(function_exists('adm_sitemap_rebuild_if_changed')) adm_sitemap_rebuild_if_changed();
        if(function_exists('adm_geo_generate_llms_if_changed')) adm_geo_generate_llms_if_changed();
        adm_autopilot_queue_inspection($pageId);
        adm_autopilot_schedule_verify();

        return ['status'=>'applied','page_id'=>$pageId,'change_id'=>$changeId,'fields'=>$changed];
    }

    if($cfg['technical'] && empty($p['in_sitemap']) && function_exists('adm_sitemap_rebuild')){
        adm_sitemap_rebuild(true);
    }
    if($cfg['inspection'] && empty($p['google_indexed'])) adm_autopilot_queue_inspection($pageId);

    return ['status'=>'no_change','page_id'=>$pageId];
}

function adm_autopilot_restore_snapshot(int $changeId,string $reason='manual'): array
{
    $st=adm_db()->prepare("SELECT * FROM autopilot_changes WHERE id=? LIMIT 1");$st->execute([$changeId]);$c=$st->fetch();
    if(!$c) throw new RuntimeException('Alteração do Autopilot não encontrada.');
    if(in_array((string)$c['status'],['rolled_back','failed'],true)) return ['status'=>(string)$c['status'],'change_id'=>$changeId];

    $before=json_decode((string)$c['before_json'],true)?:[];
    adm_db()->prepare("UPDATE pages SET title=?,description=?,canonical=?,robots=?,lastmod=NOW(),updated_at=NOW() WHERE id=?")
        ->execute([(string)($before['title']??''),(string)($before['description']??''),(string)($before['canonical']??''),(string)($before['robots']??''),(int)$c['page_id']]);

    adm_db()->prepare("UPDATE autopilot_changes SET status='rolled_back',error_message=?,verified_at=NOW() WHERE id=?")
        ->execute(['Rollback '.$reason,$changeId]);

    if(function_exists('adm_sitemap_rebuild_if_changed')) adm_sitemap_rebuild_if_changed();
    if(function_exists('adm_geo_generate_llms_if_changed')) adm_geo_generate_llms_if_changed();
    adm_audit('autopilot_rollback','page',(string)$c['page_id'],['change_id'=>$changeId,'reason'=>$reason]);
    adm_autopilot_state_set((int)$c['page_id'],['state'=>'rolled_back','last_action'=>'rollback','last_action_at'=>adm_now()]);
    adm_autopilot_event('rollback','warning','Alteração revertida',$reason,(int)$c['page_id'],$changeId);
    return ['status'=>'rolled_back','change_id'=>$changeId,'page_id'=>(int)$c['page_id']];
}

function adm_autopilot_verify_changes(): array
{
    $pending=adm_db()->query("SELECT * FROM autopilot_changes WHERE status='applied' ORDER BY id ASC LIMIT 100")->fetchAll();
    if(!$pending) return ['verified'=>0,'rolled_back'=>0,'pending'=>0];

    if(function_exists('adm_geo_run_readiness_audit')) adm_geo_run_readiness_audit();

    $verified=0;$rolled=0;
    $get=adm_db()->prepare("SELECT score FROM geo_page_audits WHERE page_id=? LIMIT 1");
    foreach($pending as $c){
        $get->execute([(int)$c['page_id']]);$after=$get->fetchColumn();$after=$after===false?null:(int)$after;
        if($after===null) continue;

        $before=(int)$c['before_score'];
        if((bool)adm_setting('autopilot_rollback_enabled',true) && $after<$before){
            adm_autopilot_restore_snapshot((int)$c['id'],'automático por regressão de score');
            adm_db()->prepare("UPDATE autopilot_changes SET after_score=? WHERE id=?")->execute([$after,(int)$c['id']]);
            adm_autopilot_event('verify_regression','warning','Regressão detectada','Score '.$before.' → '.$after.'. Rollback automático executado.',(int)$c['page_id'],(int)$c['id']);
            $rolled++;
        }else{
            adm_db()->prepare("UPDATE autopilot_changes SET status='verified',after_score=?,verified_at=NOW() WHERE id=?")
                ->execute([$after,(int)$c['id']]);
            adm_autopilot_state_set((int)$c['page_id'],['state'=>'verified','last_verified_score'=>$after,'last_score'=>$after,'last_action'=>'verified','last_action_at'=>adm_now()]);
            adm_autopilot_event('change_verified','success','Correção validada','Score '.$before.' → '.$after.'.',(int)$c['page_id'],(int)$c['id']);
            $verified++;
        }
    }
    return ['verified'=>$verified,'rolled_back'=>$rolled,'pending'=>count($pending)-$verified-$rolled];
}

function adm_autopilot_decision_record(int $pageId,string $decision,string $action,int $priority,bool $queued,string $reason,array $signals=[]): void
{
    if($pageId<=0 || !adm_table_exists('autopilot_decisions')) return;
    try{
        if(!$queued){
            $st=adm_db()->prepare("SELECT decision_key,action_key,reason,created_at FROM autopilot_decisions WHERE page_id=? ORDER BY id DESC LIMIT 1");
            $st->execute([$pageId]);$last=$st->fetch();
            if($last
                && (string)$last['decision_key']===$decision
                && (string)$last['action_key']===$action
                && (string)$last['reason']===$reason
                && strtotime((string)$last['created_at'])!==false
                && strtotime((string)$last['created_at'])>time()-21600){
                return;
            }
        }
        adm_db()->prepare("INSERT INTO autopilot_decisions(page_id,decision_key,action_key,priority,queued,reason,signals_json,created_at)
            VALUES(?,?,?,?,?,?,?,NOW())")->execute([
                $pageId,mb_substr($decision,0,60),mb_substr($action,0,80),max(0,min(999,$priority)),$queued?1:0,
                mb_substr($reason,0,1200),
                $signals?json_encode($signals,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES):null
            ]);
    }catch(Throwable $e){
        adm_log('AUTOPILOT_DECISION_ERROR',['page_id'=>$pageId,'error'=>$e->getMessage()]);
    }
}

function adm_autopilot_decisions_recent(int $limit=40): array
{
    if(!adm_table_exists('autopilot_decisions')) return [];
    $limit=max(1,min(200,$limit));
    try{
        return adm_db()->query("SELECT d.*,p.route,p.title FROM autopilot_decisions d
            LEFT JOIN pages p ON p.id=d.page_id ORDER BY d.id DESC LIMIT ".$limit)->fetchAll()?:[];
    }catch(Throwable){return [];}
}

function adm_autopilot_recent_ai_review_exists(int $pageId,int $days=14): bool
{
    if($pageId<=0 || !adm_table_exists('ai_suggestions')) return false;
    // Despite the legacy method name, the 4.29.46 rule is one review per
    // niche for the full lifetime, not another one every 14 days.
    try{
        $st=adm_db()->prepare("SELECT COUNT(*) FROM ai_suggestions
            WHERE page_id=? AND suggestion_type='seo_review'");
        $st->execute([$pageId]);
        if((int)$st->fetchColumn()>0)return true;
        $sid=adm_db()->prepare("SELECT s.id FROM pages p
            JOIN segments s ON p.page_type='segment' AND s.slug=p.entity_slug
            WHERE p.id=? LIMIT 1");
        $sid->execute([$pageId]);
        $segmentId=(int)($sid->fetchColumn()?:0);
        return $segmentId>0 && adm_seo_suggestion_has_review($segmentId);
    }catch(Throwable $e){
        adm_log('SEO_SUGGESTION_GUARD_ERROR',['page_id'=>$pageId,'error'=>$e->getMessage()]);
        return true; // fail-closed on DB access errors; do not spend Gemini
    }
}

function adm_autopilot_recent_editorial_exists(int $segmentId,int $days=3): bool
{
    if($segmentId<=0 || !adm_table_exists('editorial_drafts')) return false;
    $days=max(1,min(30,$days));
    try{
        $st=adm_db()->prepare("SELECT COUNT(*) FROM editorial_drafts WHERE segment_id=? AND created_at>=DATE_SUB(NOW(),INTERVAL ".$days." DAY) AND status NOT IN ('rejected')");
        $st->execute([$segmentId]);
        return (int)$st->fetchColumn()>0;
    }catch(Throwable){return false;}
}

function adm_autopilot_enqueue_segment_job(string $type,int $segmentId,int $priority,array $extra=[]): bool
{
    if($segmentId<=0) return false;
    try{
        if($type==='gemini_segment_review' && adm_seo_suggestion_has_review($segmentId))return false;
        $st=adm_db()->prepare("SELECT COUNT(*) FROM jobs WHERE type=? AND status IN ('pending','retry','processing') AND payload_json LIKE ?");
        $st->execute([$type,'%\"segment_id\":'.$segmentId.'%']);
        if((int)$st->fetchColumn()>0) return false;
        $payload=['segment_id'=>$segmentId]+$extra;
        adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,created_at,updated_at)
            VALUES(?,?,'pending',?,0,3,NOW(),NOW(),NOW())")
            ->execute([$type,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$priority]);
        return true;
    }catch(Throwable $e){
        adm_log('AUTOPILOT_SEGMENT_QUEUE_ERROR',['type'=>$type,'segment_id'=>$segmentId,'error'=>$e->getMessage()]);
        return false;
    }
}

function adm_autopilot_intelligence_rows(int $limit=80): array
{
    $limit=max(1,min(650,$limit));
    $minImp=max(5,min(5000,(int)adm_setting('autopilot_performance_min_impressions',30)));
    $perf=(bool)adm_setting('autopilot_performance_review_enabled',true);
    $performanceSql=$perf
        ? " OR (COALESCE(sc.impressions,0)>=".$minImp." AND COALESCE(sc.position,0)>=4 AND COALESCE(sc.position,0)<=30
             AND (COALESCE(sc.clicks,0)=0 OR (COALESCE(sc.impressions,0)>=100 AND (COALESCE(sc.clicks,0)/NULLIF(sc.impressions,0))<0.01)))"
        : "";

    $sql="SELECT
        p.id page_id,p.route,p.title,p.page_type,p.entity_slug,
        g.id geo_id,COALESCE(g.score,0) score,COALESCE(g.status,'unknown') status,
        g.title_ok,g.description_ok,g.canonical_ok,g.in_sitemap,g.google_indexed,
        COALESCE(im.operational_status,'unknown') index_status,COALESCE(im.priority,0) index_priority,
        im.next_inspection_at,im.consecutive_not_indexed,im.indexed_incoming_links,im.discovery_score,im.last_reason index_reason,
        COALESCE(sc.impressions,0) sc_impressions,COALESCE(sc.clicks,0) sc_clicks,COALESCE(sc.position,0) sc_position,
        COALESCE(sc.impressions,0) impressions,COALESCE(sc.clicks,0) clicks,COALESCE(sc.position,0) position,
        a.status seo_status,a.score seo_score,a.technical_score,a.content_score,a.originality_score,a.links_score,
        s.id segment_id,
        ps.state autopilot_state,ps.last_action,ps.last_action_at,ps.last_error,ps.inspection_cooldown_until
      FROM pages p
      LEFT JOIN geo_page_audits g ON g.page_id=p.id
      LEFT JOIN indexation_monitor im ON im.page_id=p.id
      LEFT JOIN search_console_metrics sc ON sc.page_id=p.id
      LEFT JOIN seo_audits a ON a.id=(SELECT a2.id FROM seo_audits a2 WHERE a2.page_id=p.id ORDER BY a2.id DESC LIMIT 1)
      LEFT JOIN segments s ON p.page_type='segment' AND s.slug=p.entity_slug
      LEFT JOIN autopilot_page_state ps ON ps.page_id=p.id
      WHERE p.status='published' AND (
          (g.id IS NOT NULL AND g.status<>'ready')
          OR COALESCE(im.operational_status,'unknown') IN ('technical_issue','low_discovery','persistent')
          OR (COALESCE(im.operational_status,'unknown')='waiting_google' AND (im.next_inspection_at IS NULL OR im.next_inspection_at<=NOW()))
          OR a.status IN ('revisar','prioridade_alta')
          ".$performanceSql."
      )
      ORDER BY
        CASE
          WHEN COALESCE(im.operational_status,'unknown')='technical_issue' THEN 100
          WHEN COALESCE(im.operational_status,'unknown')='persistent' THEN 95
          WHEN a.status='prioridade_alta' THEN 90
          WHEN COALESCE(im.operational_status,'unknown')='low_discovery' THEN 80
          WHEN a.status='revisar' THEN 70
          WHEN COALESCE(sc.impressions,0)>=".$minImp." AND COALESCE(sc.position,0) BETWEEN 4 AND 30 THEN 60
          WHEN COALESCE(im.operational_status,'unknown')='waiting_google' THEN 50
          ELSE 40
        END DESC,
        COALESCE(im.priority,0) DESC,
        COALESCE(a.score,100) ASC,
        COALESCE(g.score,100) ASC,
        COALESCE(sc.impressions,0) DESC,
        p.id ASC
      LIMIT ".$limit;

    try{return adm_db()->query($sql)->fetchAll()?:[];}
    catch(Throwable $e){adm_log('AUTOPILOT_INTELLIGENCE_QUERY_ERROR',['error'=>$e->getMessage()]);return [];}
}

function adm_autopilot_intelligence_count(): int
{
    try{
        $rows=adm_autopilot_intelligence_rows(650);
        return count($rows);
    }catch(Throwable){return 0;}
}

function adm_autopilot_refresh_sources_if_due(): array
{
    $out=['seo'=>false,'search_console'=>false,'indexation'=>null,'discovery'=>null];

    $seoLast=(string)adm_setting('seo_last_audit','');
    if($seoLast==='' || strtotime($seoLast)===false || strtotime($seoLast)<=time()-(12*3600)){
        if(function_exists('adm_run_local_seo_audit')){
            try{
                $r=adm_run_local_seo_audit();
                $out['seo']=true;
                $out['seo_total']=(int)($r['total']??0);
            }catch(Throwable $e){
                $out['seo_error']=$e->getMessage();
                adm_log('AUTOPILOT_SEO_REFRESH_ERROR',['error'=>$e->getMessage()]);
            }
        }
    }

    if(function_exists('adm_sc_auth_method') && adm_sc_auth_method()==='service_account'){
        $last=(string)adm_setting('autopilot_sc_sync_at','');
        if($last==='' || strtotime($last)===false || strtotime($last)<=time()-(6*3600)){
            $exists=(int)adm_db()->query("SELECT COUNT(*) FROM jobs WHERE type='search_console_sync' AND status IN ('pending','retry','processing')")->fetchColumn();
            if($exists===0){
                adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,created_at,updated_at)
                    VALUES('search_console_sync',?,'pending',25,0,3,NOW(),NOW(),NOW())")
                    ->execute([json_encode(['days'=>28])]);
                $out['search_console']=true;
                adm_set_setting('autopilot_sc_sync_at',adm_now());
            }
        }
    }

    if(function_exists('adm_indexation_intelligence_refresh')){
        try{$out['indexation']=adm_indexation_intelligence_refresh(false);}
        catch(Throwable $e){$out['indexation_error']=$e->getMessage();adm_log('AUTOPILOT_INDEXATION_REFRESH_ERROR',['error'=>$e->getMessage()]);}
    }

    if(function_exists('adm_discovery_boost_refresh')){
        try{$out['discovery']=adm_discovery_boost_refresh(false);}
        catch(Throwable $e){$out['discovery_error']=$e->getMessage();adm_log('AUTOPILOT_DISCOVERY_REFRESH_ERROR',['error'=>$e->getMessage()]);}
    }

    return $out;
}

function adm_autopilot_scan_and_queue(bool $force=false): array
{
    $cfg=adm_autopilot_settings();
    if(!$cfg['enabled']) return ['queued'=>0,'disabled'=>true];

    $last=(string)adm_setting('autopilot_last_scan_at','');
    if(!$force && $last!=='' && strtotime($last)!==false && strtotime($last)>time()-($cfg['scan_minutes']*60)){
        return ['queued'=>0,'throttled'=>true];
    }

    $sources=adm_autopilot_refresh_sources_if_due();
    if($force && function_exists('adm_geo_run_readiness_audit')){
        try{
            $sources['geo']=adm_geo_run_readiness_audit();
            adm_autopilot_event('geo_refresh','success','AI Readiness recalculado','O ciclo manual começou com uma auditoria GEO atualizada.');
        }catch(Throwable $e){
            $sources['geo_error']=$e->getMessage();
            adm_autopilot_event('geo_refresh','error','Falha ao recalcular AI Readiness',$e->getMessage());
        }
    }
    if($force && function_exists('adm_indexation_intelligence_refresh')){
        try{$sources['indexation_force']=adm_indexation_intelligence_refresh(true);}
        catch(Throwable $e){$sources['indexation_force_error']=$e->getMessage();}
    }
    if($force && function_exists('adm_discovery_boost_refresh')){
        try{$sources['discovery_force']=adm_discovery_boost_refresh(true);}
        catch(Throwable $e){$sources['discovery_force_error']=$e->getMessage();}
    }

    $remaining=max(0,$cfg['daily_limit']-adm_autopilot_daily_change_count());
    $aiBudget=max(1,min(10,(int)adm_setting('autopilot_ai_jobs_per_cycle',3)));
    $reviewDays=max(3,min(90,(int)adm_setting('autopilot_performance_review_days',14)));
    $persistentReview=(bool)adm_setting('autopilot_persistent_ai_review_enabled',true);
    $routerEnabled=(bool)adm_setting('autopilot_intelligence_router_enabled',true);

    if(!$routerEnabled){
        $rows=[];
        try{
            $limit=$cfg['batch'];
            $rows=adm_db()->query("SELECT g.*,p.page_type,p.entity_slug,
              COALESCE(sc.impressions,0) sc_impressions,COALESCE(sc.clicks,0) sc_clicks,
              (SELECT a.status FROM seo_audits a WHERE a.page_id=p.id ORDER BY a.id DESC LIMIT 1) seo_status,
              (SELECT s.id FROM segments s WHERE p.page_type='segment' AND s.slug=p.entity_slug LIMIT 1) segment_id
              FROM geo_page_audits g JOIN pages p ON p.id=g.page_id
              LEFT JOIN search_console_metrics sc ON sc.page_id=p.id
              WHERE p.status='published' AND g.status<>'ready'
              ORDER BY g.score ASC,COALESCE(sc.impressions,0) DESC,g.page_id ASC LIMIT ".$limit)->fetchAll();
        }catch(Throwable){}
    }else{
        $rows=adm_autopilot_intelligence_rows($cfg['batch']);
    }

    $queued=0;$inspection=0;$editorial=0;$reviews=0;$technical=0;$discovery=0;$observed=0;
    foreach($rows as $r){
        $pageId=(int)($r['page_id']??0);
        if($pageId<=0) continue;

        $geoKnown=(int)($r['geo_id']??0)>0 || array_key_exists('geo_id',$r)===false;
        $geoScore=(int)($r['score']??0);
        $indexStatus=(string)($r['index_status']??'unknown');
        $seoStatus=(string)($r['seo_status']??'');
        $segmentId=(int)($r['segment_id']??0);
        $impressions=(float)($r['sc_impressions']??$r['impressions']??0);
        $clicks=(float)($r['sc_clicks']??$r['clicks']??0);
        $position=(float)($r['sc_position']??$r['position']??0);

        $signals=[
            'geo_status'=>(string)($r['status']??'unknown'),
            'geo_score'=>$geoScore,
            'indexation'=>$indexStatus,
            'index_priority'=>(int)($r['index_priority']??0),
            'seo_status'=>$seoStatus,
            'seo_score'=>(int)($r['seo_score']??0),
            'impressions'=>$impressions,
            'clicks'=>$clicks,
            'position'=>$position,
            'consecutive_not_indexed'=>(int)($r['consecutive_not_indexed']??0),
            'indexed_incoming_links'=>(int)($r['indexed_incoming_links']??0),
        ];

        adm_autopilot_state_set($pageId,['state'=>'detected','last_score'=>$geoScore,'last_scan_at'=>adm_now()]);

        $metadataProblem=$geoKnown && $cfg['metadata'] && ((int)($r['title_ok']??1)!==1 || (int)($r['description_ok']??1)!==1);
        $geoTechnicalProblem=$geoKnown && $cfg['technical'] && ((int)($r['canonical_ok']??1)!==1 || (int)($r['in_sitemap']??1)!==1);
        $technicalProblem=$indexStatus==='technical_issue' || $metadataProblem || $geoTechnicalProblem;

        if($technicalProblem){
            $did=false;
            if($remaining>0 && adm_autopilot_enqueue('autopilot_page_fix',['page_id'=>$pageId,'reason'=>'intelligence_router'],42,0)){
                $queued++;$technical++;$remaining--;$did=true;
                adm_autopilot_state_set($pageId,['state'=>'queued','last_action'=>'page_fix_queued','last_action_at'=>adm_now()]);
                adm_autopilot_event('fix_queued','info','Correção adicionada à fila','Decision Router detectou problema técnico/metadados antes de nova inspeção.',$pageId,null,$signals);
            }
            $reason=(string)($r['index_reason']??'SEO técnico/metadados precisa ser corrigido antes de insistir em indexação.');
            adm_autopilot_decision_record($pageId,'technical','autopilot_page_fix',100,$did,$reason,$signals);
            continue;
        }

        if($cfg['editorial'] && $segmentId>0 && $seoStatus==='prioridade_alta'){
            $did=false;
            if($aiBudget>0
                && !adm_autopilot_recent_editorial_exists($segmentId,3)
                && adm_autopilot_enqueue_segment_job('gemini_editorial_segment',$segmentId,65,[
                    'reason'=>'autopilot_intelligence',
                    'page_id'=>$pageId,
                    'seo_status'=>$seoStatus,
                ])){
                $queued++;$editorial++;$aiBudget--;$did=true;
                adm_autopilot_state_set($pageId,['state'=>'editorial_queued','last_action'=>'gemini_editorial_segment','last_action_at'=>adm_now()]);
                adm_autopilot_event('editorial_queued','info','Motor Editorial acionado','Auditoria SEO marcou a página como prioridade alta.',$pageId,null,$signals);
            }
            adm_autopilot_decision_record($pageId,'editorial_quality','gemini_editorial_segment',90,$did,'Auditoria SEO em prioridade alta; gerar proposta editorial somente se não houver rascunho recente.',$signals);
            continue;
        }

        if($cfg['editorial'] && $segmentId>0 && $seoStatus==='revisar'){
            $did=false;
            if($aiBudget>0
                && !adm_autopilot_recent_ai_review_exists($pageId,$reviewDays)
                && adm_autopilot_enqueue_segment_job('gemini_segment_review',$segmentId,60,[
                    'reason'=>'seo_review',
                    'page_id'=>$pageId,
                ])){
                $queued++;$reviews++;$aiBudget--;$did=true;
                adm_autopilot_state_set($pageId,['state'=>'ai_review_queued','last_action'=>'gemini_segment_review','last_action_at'=>adm_now()]);
                adm_autopilot_event('ai_review_queued','info','Revisão IA acionada','SEO local marcou a página para revisar; IA diagnostica antes de qualquer reescrita.',$pageId,null,$signals);
            }
            adm_autopilot_decision_record($pageId,'seo_review','gemini_segment_review',70,$did,'SEO precisa revisão, mas ainda não justifica reescrita automática direta.',$signals);
            continue;
        }

        if($indexStatus==='persistent' && $segmentId>0 && $persistentReview){
            $did=false;
            if($aiBudget>0 && !adm_autopilot_recent_ai_review_exists($pageId,$reviewDays)
                && adm_autopilot_enqueue_segment_job('gemini_segment_review',$segmentId,58,[
                    'reason'=>'persistent_indexation',
                    'page_id'=>$pageId,
                ])){
                $queued++;$reviews++;$aiBudget--;$did=true;
                adm_autopilot_state_set($pageId,['state'=>'ai_review_queued','last_action'=>'gemini_segment_review','last_action_at'=>adm_now()]);
                adm_autopilot_event('ai_review_queued','info','Revisão IA acionada','Indexação persistente sem falha técnica: IA fará diagnóstico editorial antes de qualquer reescrita.',$pageId,null,$signals);
            }

            if(!$did && $cfg['inspection']){
                $due=!function_exists('adm_indexation_should_autopilot_inspect') || adm_indexation_should_autopilot_inspect($pageId);
                if($due && adm_autopilot_queue_inspection($pageId)){$queued++;$inspection++;$did=true;}
            }
            adm_autopilot_decision_record($pageId,'persistent','gemini_segment_review',$did?95:92,$did,'Página não indexada após verificações repetidas; revisar conteúdo antes de alterar automaticamente.',$signals);
            continue;
        }

        if($indexStatus==='low_discovery'){
            $did=false;
            if($cfg['inspection']){
                $due=!function_exists('adm_indexation_should_autopilot_inspect') || adm_indexation_should_autopilot_inspect($pageId);
                if($due && adm_autopilot_queue_inspection($pageId)){$queued++;$inspection++;$did=true;}
            }
            $discovery++;
            adm_autopilot_state_set($pageId,['state'=>'discovery','last_action'=>'discovery_boost','last_action_at'=>adm_now()]);
            adm_autopilot_decision_record(
                $pageId,'low_discovery',$did?'discovery_boost+inspection':'discovery_boost',80,$did,
                (string)($r['index_reason']??'Google ainda não reconhece bem a URL; priorizar caminhos internos fortes e respeitar o cooldown de inspeção.'),
                $signals
            );
            continue;
        }

        $performanceCandidate=(bool)adm_setting('autopilot_performance_review_enabled',true)
            && $segmentId>0
            && $impressions>=max(5,(int)adm_setting('autopilot_performance_min_impressions',30))
            && $position>=4 && $position<=30
            && ($clicks<=0 || ($impressions>=100 && ($clicks/max(1,$impressions))<0.01));

        if($performanceCandidate){
            $did=false;
            if($aiBudget>0 && !adm_autopilot_recent_ai_review_exists($pageId,$reviewDays)
                && adm_autopilot_enqueue_segment_job('gemini_segment_review',$segmentId,62,[
                    'reason'=>'search_console_opportunity',
                    'page_id'=>$pageId,
                    'impressions'=>$impressions,
                    'clicks'=>$clicks,
                    'position'=>$position,
                ])){
                $queued++;$reviews++;$aiBudget--;$did=true;
                adm_autopilot_state_set($pageId,['state'=>'ai_review_queued','last_action'=>'gemini_segment_review','last_action_at'=>adm_now()]);
                adm_autopilot_event('performance_review_queued','info','Oportunidade do Search Console','Página com impressões e baixo aproveitamento entrou em revisão IA, sem alteração automática imediata.',$pageId,null,$signals);
            }
            adm_autopilot_decision_record($pageId,'search_console_opportunity','gemini_segment_review',60,$did,'Search Console mostra oportunidade de melhorar aproveitamento do resultado orgânico.',$signals);
            if($did) continue;
        }

        if($cfg['inspection'] && $indexStatus!=='indexed' && (int)($r['google_indexed']??0)!==1){
            $due=!function_exists('adm_indexation_should_autopilot_inspect') || adm_indexation_should_autopilot_inspect($pageId);
            if($due && adm_autopilot_queue_inspection($pageId)){
                $queued++;$inspection++;
                adm_autopilot_decision_record($pageId,'indexation_due','url_inspection',50,true,'A próxima inspeção prevista já venceu; solicitar novo estado ao Google.',$signals);
                continue;
            }
        }

        $observed++;
        adm_autopilot_state_set($pageId,['state'=>'observing','last_action'=>'observe','last_action_at'=>adm_now()]);
        adm_autopilot_decision_record($pageId,'observe','observe',40,false,'Nenhuma intervenção é necessária agora; aguardar o próximo sinal objetivo.',$signals);
    }

    $summary=[
        'pages'=>count($rows),
        'evaluated'=>count($rows),
        'queued'=>$queued,
        'technical'=>$technical,
        'discovery'=>$discovery,
        'inspection'=>$inspection,
        'editorial'=>$editorial,
        'ai_reviews'=>$reviews,
        'observed'=>$observed,
        'daily_remaining'=>max(0,$cfg['daily_limit']-adm_autopilot_daily_change_count()),
        'ai_budget_remaining'=>$aiBudget,
        'sources'=>$sources,
    ];
    adm_set_setting('autopilot_last_scan_at',adm_now());
    adm_set_setting('autopilot_last_scan_summary',$summary,'json');
    adm_audit('autopilot_scan','autopilot','scan',$summary);
    adm_autopilot_event(
        'cycle_complete','success','Ciclo automático concluído',
        count($rows).' página(s) avaliadas · '.$queued.' ação(ões) enfileirada(s) · '.$technical.' técnica(s) · '.$discovery.' descoberta(s) · '.$editorial.' editorial(is) · '.$reviews.' revisão(ões) IA.',
        null,null,$summary
    );
    return $summary;
}

function adm_autopilot_stats(): array
{
    $cfg=adm_autopilot_settings();
    $row=[];
    if(adm_table_exists('autopilot_changes')){
        try{$row=adm_db()->query("SELECT
            SUM(status='applied') applied,
            SUM(status='verified') verified,
            SUM(status='rolled_back') rolled_back,
            SUM(status='failed') failed,
            COUNT(*) total
            FROM autopilot_changes")->fetch()?:[];}catch(Throwable $e){adm_log('AUTOPILOT_STATS_ERROR',['error'=>$e->getMessage()]);}
    }
    $pending=(int)adm_db()->query("SELECT COUNT(*) FROM jobs WHERE type IN ('autopilot_page_fix','autopilot_verify','url_inspection','gemini_editorial_segment','gemini_segment_review') AND status IN ('pending','retry','processing')")->fetchColumn();
    $detected=adm_autopilot_intelligence_count();
    $exceptions=adm_table_exists('editorial_drafts')?(int)adm_db()->query("SELECT COUNT(*) FROM editorial_drafts WHERE status IN ('needs_review','similarity_review')")->fetchColumn():0;
    return array_merge($cfg,[
        'total'=>(int)($row['total']??0),
        'applied'=>(int)($row['applied']??0),
        'verified'=>(int)($row['verified']??0),
        'rolled_back'=>(int)($row['rolled_back']??0),
        'failed'=>(int)($row['failed']??0),
        'pending_jobs'=>$pending,
        'detected'=>$detected,
        'exceptions'=>$exceptions,
        'last_scan'=>(string)adm_setting('autopilot_last_scan_at',''),
        'daily_changes'=>adm_autopilot_daily_change_count(),
    ]);
}

function adm_autopilot_recent(int $limit=100): array
{
    if(!adm_table_exists('autopilot_changes')) return [];
    $limit=max(1,min(300,$limit));
    try{return adm_db()->query("SELECT c.*,p.route,p.title FROM autopilot_changes c JOIN pages p ON p.id=c.page_id ORDER BY c.id DESC LIMIT ".$limit)->fetchAll();}
    catch(Throwable $e){adm_log('AUTOPILOT_RECENT_ERROR',['error'=>$e->getMessage()]);return [];}
}


function adm_autopilot_event(string $type,string $severity,string $title,string $message='',?int $pageId=null,?int $changeId=null,array $meta=[]): void
{
    if(!adm_table_exists('autopilot_events')) return;
    try{
        adm_db()->prepare("INSERT INTO autopilot_events(event_type,severity,page_id,change_id,title,message,meta_json,created_at)
            VALUES(?,?,?,?,?,?,?,NOW())")->execute([
                mb_substr($type,0,80),
                in_array($severity,['info','success','warning','error'],true)?$severity:'info',
                $pageId,$changeId,mb_substr($title,0,190),
                $message!==''?mb_substr($message,0,2000):null,
                $meta?json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES):null
            ]);
    }catch(Throwable $e){adm_log('AUTOPILOT_EVENT_ERROR',['type'=>$type,'error'=>$e->getMessage()]);}
}

function adm_autopilot_recent_events(int $limit=40): array
{
    if(!adm_table_exists('autopilot_events')) return [];
    $limit=max(1,min(200,$limit));
    try{return adm_db()->query("SELECT e.*,p.route,p.title page_title FROM autopilot_events e LEFT JOIN pages p ON p.id=e.page_id ORDER BY e.id DESC LIMIT ".$limit)->fetchAll();}
    catch(Throwable){return [];}
}

function adm_autopilot_daily_change_count(): int
{
    if(!adm_table_exists('autopilot_changes')) return 0;
    try{return (int)adm_db()->query("SELECT COUNT(*) FROM autopilot_changes WHERE applied_at>=CURDATE()")->fetchColumn();}
    catch(Throwable){return 0;}
}


function adm_autopilot_worker_health(): array
{
    try{
        $r=adm_db()->query("SELECT status,message,started_at,finished_at,
          GREATEST(0,TIMESTAMPDIFF(MINUTE,COALESCE(finished_at,started_at),NOW())) age_minutes
          FROM cron_logs ORDER BY id DESC LIMIT 1")->fetch();
        if(!$r) return ['status'=>'unknown','last'=>'—','age'=>null,'message'=>'Sem execução registrada'];
        $last=(string)($r['finished_at']?:$r['started_at']);
        $age=(int)($r['age_minutes']??0);
        $threshold=max(5,min(60,(int)adm_setting('worker_watchdog_stale_after_minutes',8)));
        $status=(string)$r['status'];if($age>$threshold)$status='stale';
        return ['status'=>$status,'last'=>$last,'age'=>$age,'message'=>(string)($r['message']??''),'stale_after'=>$threshold];
    }catch(Throwable $e){return ['status'=>'error','last'=>'—','age'=>null,'message'=>$e->getMessage()];}
}
function adm_autopilot_queue_summary(): array
{
    $out=['pending'=>0,'processing'=>0,'retry'=>0,'failed'=>0,'done_24h'=>0];
    try{
        $rows=adm_db()->query("SELECT status,COUNT(*) total FROM jobs WHERE type IN ('autopilot_page_fix','autopilot_verify','url_inspection','search_console_sync','gemini_editorial_segment','gemini_segment_review','seo_internal_links_refresh','seo_similarity_audit','seo_schema_audit') GROUP BY status")->fetchAll();
        foreach($rows as $r)if(isset($out[$r['status']]))$out[$r['status']]=(int)$r['total'];
        $out['done_24h']=(int)adm_db()->query("SELECT COUNT(*) FROM jobs WHERE type IN ('autopilot_page_fix','autopilot_verify','url_inspection','search_console_sync','gemini_editorial_segment','gemini_segment_review','seo_internal_links_refresh','seo_similarity_audit','seo_schema_audit') AND status='done' AND updated_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)")->fetchColumn();
    }catch(Throwable){}
    return $out;
}

function adm_autopilot_job_type_label(string $type): string
{
    return match($type){
        'autopilot_page_fix'=>'Correções SEO',
        'autopilot_verify'=>'Verificações',
        'url_inspection'=>'Inspeções Google',
        'search_console_sync'=>'Search Console',
        'gemini_editorial_segment'=>'Motor Editorial',
        'seo_internal_links_refresh'=>'Links internos',
        'seo_similarity_audit'=>'Conteúdo similar',
        'seo_schema_audit'=>'Schema',
        'seo_local_audit'=>'Auditoria SEO',
        'gemini_segment_review'=>'Revisão Gemini',
        'gemini_category_dna'=>'DNA de categorias',
        'system_health'=>'Saúde do sistema',
        'gemini_healthcheck'=>'Teste Gemini',
        'social_publish'=>'Publicação social',
        default=>$type,
    };
}

function adm_autopilot_job_breakdown(): array
{
    $types=['autopilot_page_fix','autopilot_verify','url_inspection','search_console_sync','gemini_editorial_segment','gemini_segment_review','seo_internal_links_refresh','seo_similarity_audit','seo_schema_audit'];
    $out=[];
    foreach($types as $type){
        $out[$type]=['label'=>adm_autopilot_job_type_label($type),'done_24h'=>0,'pending'=>0,'processing'=>0,'retry'=>0,'failed'=>0];
    }
    try{
        $rows=adm_db()->query("SELECT type,status,COUNT(*) total FROM jobs
            WHERE type IN ('autopilot_page_fix','autopilot_verify','url_inspection','search_console_sync','gemini_editorial_segment','gemini_segment_review','seo_internal_links_refresh','seo_similarity_audit','seo_schema_audit')
              AND (status IN ('pending','processing','retry','failed') OR updated_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR))
            GROUP BY type,status")->fetchAll();
        foreach($rows as $r){
            $type=(string)$r['type'];$status=(string)$r['status'];$total=(int)$r['total'];
            if(!isset($out[$type])) continue;
            if($status==='done') $out[$type]['done_24h']=$total;
            elseif(isset($out[$type][$status])) $out[$type][$status]=$total;
        }
    }catch(Throwable){}
    return $out;
}

function adm_autopilot_retry_reason(string $error): string
{
    if(preg_match('/timeout|timed out|network|rede|0 bytes received/i',$error)) return 'Timeout de rede/modelo';
    if(preg_match('/quota|resource[_ ]?exhausted|rate limit|HTTP 429|429|limite/i',$error)) return 'Limite temporário do provedor';
    if(preg_match('/fallback do roteador agendado/i',$error)) return 'Fallback do Model Router';
    return 'Nova tentativa automática';
}

function adm_autopilot_retry_model(string $error): string
{
    if(preg_match('/\b(gemini-[A-Za-z0-9.\-]+)\b/i',$error,$m)) return $m[1];
    return 'Automático pelo Model Router';
}

function adm_autopilot_retry_rows(int $limit=20): array
{
    $limit=max(1,min(100,$limit));$out=[];
    try{
        $rows=adm_db()->query("SELECT id,type,payload_json,attempts,max_attempts,run_after,last_error,updated_at
            FROM jobs
            WHERE type IN ('autopilot_page_fix','autopilot_verify','url_inspection','search_console_sync','gemini_editorial_segment','gemini_segment_review','seo_internal_links_refresh','seo_similarity_audit','seo_schema_audit')
              AND status='retry'
            ORDER BY run_after ASC,id ASC
            LIMIT ".$limit)->fetchAll();
        $pageStmt=adm_db()->prepare("SELECT route,title FROM pages WHERE id=? LIMIT 1");
        $segmentStmt=adm_db()->prepare("SELECT slug,name FROM segments WHERE id=? LIMIT 1");
        foreach($rows as $r){
            $payload=json_decode((string)($r['payload_json']??'{}'),true)?:[];
            $pageId=(int)($payload['page_id']??0);$segmentId=(int)($payload['segment_id']??0);
            $route='';$title='';
            if($pageId>0){$pageStmt->execute([$pageId]);$p=$pageStmt->fetch();if($p){$route=(string)$p['route'];$title=(string)$p['title'];}}
            elseif($segmentId>0){$segmentStmt->execute([$segmentId]);$sg=$segmentStmt->fetch();if($sg){$route='/segmentos/'.(string)$sg['slug'].'/';$title=(string)$sg['name'];}}
            $error=(string)($r['last_error']??'');
            $out[]=[
                'id'=>(int)$r['id'],'type'=>(string)$r['type'],'label'=>adm_autopilot_job_type_label((string)$r['type']),
                'attempt'=>(int)$r['attempts']+1,'max_attempts'=>(int)$r['max_attempts'],
                'run_after'=>(string)$r['run_after'],'reason'=>adm_autopilot_retry_reason($error),
                'model'=>adm_autopilot_retry_model($error),'error'=>$error,'route'=>$route,'title'=>$title,
            ];
        }
    }catch(Throwable $e){adm_log('AUTOPILOT_RETRY_ROWS_ERROR',['error'=>$e->getMessage()]);}
    return $out;
}



function adm_automation_control_stats(): array
{
    $worker=adm_autopilot_worker_health();
    $out=[
        'pending'=>0,
        'processing'=>0,
        'retry'=>0,
        'failed'=>0,
        'done_24h'=>0,
        'success_24h'=>0.0,
        'runs_24h'=>0,
        'failed_runs_24h'=>0,
        'avg_seconds_24h'=>0,
        'manual_exceptions'=>0,
        'worker'=>$worker,
    ];
    try{
        $statusRows=adm_db()->query("SELECT status,COUNT(*) total FROM jobs GROUP BY status")->fetchAll();
        foreach($statusRows as $sr){
            $st=(string)$sr['status'];
            if(isset($out[$st]))$out[$st]=(int)$sr['total'];
        }
        $out['done_24h']=(int)adm_db()->query("SELECT COUNT(*) FROM jobs WHERE status='done' AND updated_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)")->fetchColumn();

        $r=adm_db()->query("SELECT
          COUNT(*) total,
          SUM(status='done') done_count,
          SUM(status='failed') failed_count,
          AVG(CASE WHEN finished_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND,started_at,finished_at) END) avg_seconds
          FROM job_runs
          WHERE started_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)")->fetch()?:[];
        $out['runs_24h']=(int)($r['total']??0);
        $out['failed_runs_24h']=(int)($r['failed_count']??0);
        $done=(int)($r['done_count']??0);
        $den=max(0,$done+$out['failed_runs_24h']);
        $out['success_24h']=$den>0?round(($done/$den)*100,1):0.0;
        $out['avg_seconds_24h']=(int)round((float)($r['avg_seconds']??0));
    }catch(Throwable){}

    if(adm_table_exists('autopilot_manual_exceptions')){
        try{
            $out['manual_exceptions']=(int)adm_db()->query("SELECT COUNT(*) FROM autopilot_manual_exceptions WHERE status IN ('open','retrying')")->fetchColumn();
        }catch(Throwable){}
    }
    return $out;
}

function adm_automation_breakdown_all(): array
{
    $out=[];
    try{
        $rows=adm_db()->query("SELECT type,status,COUNT(*) total,
          SUM(updated_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR) AND status='done') done_24h
          FROM jobs
          GROUP BY type,status
          ORDER BY type,status")->fetchAll();
        foreach($rows as $r){
            $type=(string)$r['type'];$status=(string)$r['status'];
            if(!isset($out[$type]))$out[$type]=[
                'type'=>$type,'label'=>adm_autopilot_job_type_label($type),
                'pending'=>0,'processing'=>0,'retry'=>0,'failed'=>0,'done'=>0,'done_24h'=>0
            ];
            if(isset($out[$type][$status]))$out[$type][$status]=(int)$r['total'];
            if($status==='done')$out[$type]['done_24h']=(int)$r['done_24h'];
        }
        uasort($out,static function(array $a,array $b):int{
            $activeA=$a['pending']+$a['processing']+$a['retry']+$a['failed'];
            $activeB=$b['pending']+$b['processing']+$b['retry']+$b['failed'];
            if($activeA!==$activeB)return $activeB<=>$activeA;
            return $b['done_24h']<=>$a['done_24h'];
        });
    }catch(Throwable){}
    return array_values($out);
}

function adm_automation_recent_results(int $limit=14): array
{
    $limit=max(1,min(50,$limit));
    try{
        return adm_db()->query("SELECT
          r.id run_id,r.job_id,r.status,r.message,r.started_at,r.finished_at,
          j.type,j.payload_json,j.attempts,j.max_attempts
          FROM job_runs r
          JOIN jobs j ON j.id=r.job_id
          WHERE r.finished_at IS NOT NULL
          ORDER BY r.id DESC
          LIMIT ".$limit)->fetchAll();
    }catch(Throwable){return [];}
}

function adm_automation_next_jobs(int $limit=12): array
{
    $limit=max(1,min(50,$limit));
    try{
        return adm_db()->query("SELECT id,type,status,attempts,max_attempts,run_after,last_error,payload_json
          FROM jobs
          WHERE status IN ('pending','retry','processing')
          ORDER BY
            CASE status WHEN 'processing' THEN 0 WHEN 'retry' THEN 1 ELSE 2 END,
            run_after ASC,id ASC
          LIMIT ".$limit)->fetchAll();
    }catch(Throwable){return [];}
}

function adm_automation_issue_summary(): array
{
    $out=[
        'timeout'=>0,'quota'=>0,'metadata'=>0,'router'=>0,'other'=>0,
    ];
    try{
        $rows=adm_db()->query("SELECT last_error FROM jobs
          WHERE status IN ('retry','failed') AND last_error IS NOT NULL AND last_error<>''
          ORDER BY updated_at DESC LIMIT 200")->fetchAll();
        foreach($rows as $r){
            $e=(string)$r['last_error'];
            if(preg_match('/metadata|metadado|uniqueness|description|title bloqueado/i',$e))$out['metadata']++;
            elseif(preg_match('/timeout|timed out|network|rede|0 bytes received/i',$e))$out['timeout']++;
            elseif(preg_match('/quota|resource[_ ]?exhausted|rate limit|HTTP 429|429|limite/i',$e))$out['quota']++;
            elseif(preg_match('/fallback do roteador|router|roteador/i',$e))$out['router']++;
            else $out['other']++;
        }
    }catch(Throwable){}
    return $out;
}

function adm_automation_job_subject(array $job): string
{
    $payload=json_decode((string)($job['payload_json']??'{}'),true)?:[];
    $pageId=(int)($payload['page_id']??0);
    $segmentId=(int)($payload['segment_id']??0);
    try{
        if($pageId>0){
            $st=adm_db()->prepare("SELECT title,route FROM pages WHERE id=? LIMIT 1");$st->execute([$pageId]);$p=$st->fetch();
            if($p)return (string)($p['title']?:$p['route']);
        }
        if($segmentId>0){
            $st=adm_db()->prepare("SELECT name FROM segments WHERE id=? LIMIT 1");$st->execute([$segmentId]);$v=$st->fetchColumn();
            if($v!==false)return (string)$v;
        }
    }catch(Throwable){}
    return '';
}

function adm_autopilot_manual_exception_upsert(array $job,array $payload,string $error): ?int
{
    if(!adm_table_exists('autopilot_manual_exceptions')) return null;
    $type=(string)($job['type']??'');
    if(!in_array($type,['autopilot_page_fix','gemini_editorial_segment'],true)) return null;

    $pageId=(int)($payload['page_id']??0);
    $segmentId=(int)($payload['segment_id']??0);

    if($segmentId>0 && $pageId<=0){
        try{
            $st=adm_db()->prepare("SELECT p.id FROM segments s LEFT JOIN pages p ON p.page_type='segment' AND p.entity_slug=s.slug WHERE s.id=? LIMIT 1");
            $st->execute([$segmentId]);$pageId=(int)($st->fetchColumn()?:0);
        }catch(Throwable){}
    }elseif($pageId>0 && $segmentId<=0){
        try{
            $st=adm_db()->prepare("SELECT s.id FROM pages p LEFT JOIN segments s ON p.page_type='segment' AND s.slug=p.entity_slug WHERE p.id=? LIMIT 1");
            $st->execute([$pageId]);$segmentId=(int)($st->fetchColumn()?:0);
        }catch(Throwable){}
    }

    $reason=$type==='gemini_editorial_segment'
        ?'Motor Editorial esgotou as tentativas automáticas.'
        :'Correção automática de SEO/metadados esgotou as tentativas.';

    try{
        adm_db()->prepare("INSERT INTO autopilot_manual_exceptions
            (job_id,page_id,segment_id,job_type,status,reason,last_error,attempts,max_attempts,created_at,updated_at)
            VALUES(?,?,?,?, 'open',?,?,?,?,NOW(),NOW())
            ON DUPLICATE KEY UPDATE page_id=VALUES(page_id),segment_id=VALUES(segment_id),job_type=VALUES(job_type),
              status='open',reason=VALUES(reason),last_error=VALUES(last_error),attempts=VALUES(attempts),max_attempts=VALUES(max_attempts),
              updated_at=NOW(),resolved_at=NULL,resolution=NULL")
            ->execute([
                (int)$job['id'],$pageId?:null,$segmentId?:null,$type,$reason,mb_substr($error,0,2000),
                (int)($job['attempts']??0)+1,(int)($job['max_attempts']??3)
            ]);
        $id=(int)adm_db()->lastInsertId();
        if($id===0){
            $st=adm_db()->prepare("SELECT id FROM autopilot_manual_exceptions WHERE job_id=? LIMIT 1");$st->execute([(int)$job['id']]);$id=(int)$st->fetchColumn();
        }
        if($pageId>0) adm_autopilot_state_set($pageId,['state'=>'manual_review','last_action'=>'manual_review_required','last_action_at'=>adm_now(),'last_error'=>$error]);
        adm_autopilot_event('manual_review_required','error','Revisão manual necessária',$reason,$pageId?:null,null,[
            'exception_id'=>$id,'job_id'=>(int)$job['id'],'segment_id'=>$segmentId,'attempts'=>(int)($job['attempts']??0)+1,'max_attempts'=>(int)($job['max_attempts']??3)
        ]);
        return $id;
    }catch(Throwable $e){
        adm_log('AUTOPILOT_MANUAL_EXCEPTION_ERROR',['job_id'=>$job['id']??0,'error'=>$e->getMessage()]);
        return null;
    }
}

function adm_autopilot_manual_exceptions(int $limit=50): array
{
    if(!adm_table_exists('autopilot_manual_exceptions')) return [];
    $limit=max(1,min(200,$limit));
    try{
        return adm_db()->query("SELECT x.*,p.route,p.title page_title,s.name segment_name,s.slug segment_slug
            FROM autopilot_manual_exceptions x
            LEFT JOIN pages p ON p.id=x.page_id
            LEFT JOIN segments s ON s.id=x.segment_id
            WHERE x.status IN ('open','retrying')
            ORDER BY x.created_at DESC
            LIMIT ".$limit)->fetchAll();
    }catch(Throwable $e){adm_log('AUTOPILOT_MANUAL_EXCEPTION_LIST_ERROR',['error'=>$e->getMessage()]);return [];}
}

function adm_autopilot_manual_exception_retry(int $id): void
{
    if(!adm_table_exists('autopilot_manual_exceptions')) throw new RuntimeException('Módulo de exceções indisponível.');
    $st=adm_db()->prepare("SELECT * FROM autopilot_manual_exceptions WHERE id=? LIMIT 1");$st->execute([$id]);$x=$st->fetch();
    if(!$x) throw new RuntimeException('Exceção não encontrada.');

    adm_db()->prepare("UPDATE jobs SET status='pending',attempts=0,last_error=NULL,run_after=NOW(),locked_at=NULL,updated_at=NOW() WHERE id=?")
        ->execute([(int)$x['job_id']]);
    adm_db()->prepare("UPDATE autopilot_manual_exceptions SET status='retrying',updated_at=NOW(),resolution='manual_retry' WHERE id=?")->execute([$id]);

    if((int)$x['page_id']>0) adm_autopilot_state_set((int)$x['page_id'],['state'=>'queued','last_action'=>'manual_retry','last_action_at'=>adm_now(),'last_error'=>null]);
    adm_autopilot_event('manual_retry','warning','Nova tentativa liberada manualmente','A exceção voltou para a fila com contador reiniciado.',(int)$x['page_id']?:null,null,['exception_id'=>$id,'job_id'=>(int)$x['job_id']]);
}

function adm_autopilot_manual_exception_ignore(int $id): void
{
    if(!adm_table_exists('autopilot_manual_exceptions')) throw new RuntimeException('Módulo de exceções indisponível.');
    $st=adm_db()->prepare("SELECT * FROM autopilot_manual_exceptions WHERE id=? LIMIT 1");$st->execute([$id]);$x=$st->fetch();
    if(!$x) throw new RuntimeException('Exceção não encontrada.');
    adm_db()->prepare("UPDATE autopilot_manual_exceptions SET status='ignored',resolved_at=NOW(),resolution='ignored_by_admin',updated_at=NOW() WHERE id=?")->execute([$id]);
    if((int)$x['page_id']>0) adm_autopilot_state_set((int)$x['page_id'],['state'=>'ignored','last_action'=>'manual_exception_ignored','last_action_at'=>adm_now()]);
    adm_autopilot_event('manual_exception_ignored','info','Exceção ignorada por enquanto','A página saiu da lista de revisão manual.',(int)$x['page_id']?:null,null,['exception_id'=>$id]);
}

function adm_autopilot_resolve_segment_manual_edit(int $segmentId): void
{
    if($segmentId<=0 || !adm_table_exists('autopilot_manual_exceptions')) return;
    try{
        $rows=adm_db()->prepare("SELECT * FROM autopilot_manual_exceptions WHERE segment_id=? AND status IN ('open','retrying')");
        $rows->execute([$segmentId]);$items=$rows->fetchAll();
        if(!$items) return;

        adm_db()->prepare("UPDATE autopilot_manual_exceptions SET status='resolved',resolved_at=NOW(),resolution='manual_edit',updated_at=NOW() WHERE segment_id=? AND status IN ('open','retrying')")->execute([$segmentId]);

        foreach($items as $x){
            $pageId=(int)($x['page_id']??0);
            if($pageId>0){
                adm_autopilot_state_set($pageId,['state'=>'manual_resolved','last_action'=>'manual_edit_saved','last_action_at'=>adm_now(),'last_error'=>null]);
                adm_autopilot_queue_inspection($pageId,true);
            }
            adm_autopilot_event('manual_exception_resolved','success','Revisão manual concluída','O segmento foi salvo manualmente e voltou ao acompanhamento automático.',$pageId?:null,null,['exception_id'=>(int)$x['id'],'segment_id'=>$segmentId]);
        }
    }catch(Throwable $e){adm_log('AUTOPILOT_MANUAL_RESOLVE_ERROR',['segment_id'=>$segmentId,'error'=>$e->getMessage()]);}
}

function adm_autopilot_mark_exception_job_done(int $jobId): void
{
    if($jobId<=0 || !adm_table_exists('autopilot_manual_exceptions')) return;
    try{
        $st=adm_db()->prepare("SELECT * FROM autopilot_manual_exceptions WHERE job_id=? AND status='retrying' LIMIT 1");$st->execute([$jobId]);$x=$st->fetch();
        if(!$x) return;
        adm_db()->prepare("UPDATE autopilot_manual_exceptions SET status='resolved',resolved_at=NOW(),resolution='retry_succeeded',updated_at=NOW() WHERE id=?")->execute([(int)$x['id']]);
        if((int)$x['page_id']>0) adm_autopilot_state_set((int)$x['page_id'],['state'=>'verified','last_action'=>'retry_succeeded','last_action_at'=>adm_now(),'last_error'=>null]);
        adm_autopilot_event('manual_exception_resolved','success','Exceção resolvida automaticamente','A nova tentativa concluída resolveu a exceção.',(int)$x['page_id']?:null,null,['exception_id'=>(int)$x['id'],'job_id'=>$jobId]);
    }catch(Throwable){}
}

function adm_autopilot_watch_rows(int $limit=80): array
{
    return adm_autopilot_intelligence_rows($limit);
}

function adm_view_autopilot(): void
{
    $st=adm_autopilot_stats();
    $rows=adm_autopilot_recent(60);
    $worker=adm_autopilot_worker_health();
    $queue=adm_autopilot_queue_summary();
    $watch=adm_autopilot_watch_rows(80);
    $events=adm_autopilot_recent_events(40);
    $breakdown=adm_autopilot_job_breakdown();
    $retries=adm_autopilot_retry_rows(20);
    $manualExceptions=adm_autopilot_manual_exceptions(50);
    $decisions=adm_autopilot_decisions_recent(30);
    $last=is_array(adm_setting('autopilot_last_scan_summary',[]))?adm_setting('autopilot_last_scan_summary',[]):[];
    $workerTone=in_array($worker['status'],['done','running'],true)?'on':($worker['status']==='stale'?'pending':'off');
    ?>
    <div class="autopilot-shell" data-autopilot-live>
      <section class="autopilot-hero">
        <div>
          <span class="eyebrow">Cotativa Intelligence · SEO Autopilot</span>
          <h2>Automação visível, controlada e reversível.</h2>
          <p>O Decision Router cruza GEO, Indexation Intelligence, SEO local e Search Console para escolher entre corrigir, reforçar descoberta, inspecionar, revisar com IA ou simplesmente aguardar.</p>
          <div class="form-actions">
            <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="run_autopilot_now"><button class="btn primary">Executar ciclo agora</button></form>
            <a class="btn ghost" href="<?=adm_e(adm_url('jobs'))?>">Abrir fila</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('ai-visibility'))?>">AI Readiness</a>
          </div>
        </div>
        <div class="autopilot-master <?=$st['enabled']?'is-on':'is-off'?>">
          <i></i><strong><?=$st['enabled']?'AUTOMAÇÃO TOTAL ATIVA':'AUTOPILOT PAUSADO'?></strong>
          <small>Último scan: <?=adm_e($st['last_scan']?:'ainda não executado')?></small>
        </div>
      </section>

      <div class="autopilot-kpis">
        <article><span>Detectadas</span><strong><?=$st['detected']?></strong><small><?=$st['exceptions']?> exceção(ões) editorial(is)</small></article>
        <article><span>Fila agora</span><strong><?=($queue['pending']+$queue['processing']+$queue['retry'])?></strong><small><?=$queue['processing']?> processando · <?=$queue['retry']?> retry</small></article>
        <article><span>Corrigidas</span><strong><?=$st['total']?></strong><small><?=$st['verified']?> verificadas · <?=$st['daily_changes']?> hoje</small></article>
        <article><span>Rollback</span><strong><?=$st['rolled_back']?></strong><small><?=$st['failed']?> falha(s)</small></article>
      </div>

      <div class="autopilot-grid">
        <section class="panel span-2">
          <div class="panel-head"><div><span class="eyebrow">Pipeline automático</span><h2>O que está acontecendo</h2></div><span class="pill <?=$workerTone?>"><?=adm_e(strtoupper((string)$worker['status']))?></span></div>
          <div class="autopilot-flow">
            <div><b>1</b><span><strong>Diagnosticar</strong><small>GEO + Indexação + SEO + SC</small></span></div>
            <div><b>2</b><span><strong>Enfileirar</strong><small><?=$queue['pending']?> aguardando</small></span></div>
            <div><b>3</b><span><strong>Corrigir</strong><small><?=$queue['processing']?> processando</small></span></div>
            <div><b>4</b><span><strong>Verificar</strong><small><?=$st['verified']?> validadas</small></span></div>
            <div><b>5</b><span><strong>Manter / reverter</strong><small><?=$st['rolled_back']?> rollback</small></span></div>
          </div>
          <div class="autopilot-cycle-note">
            <div><span>Último scan</span><strong><?=adm_e($st['last_scan']?:'—')?></strong></div>
            <div><span>Avaliadas</span><strong><?=(int)($last['evaluated']??$last['pages']??0)?></strong></div>
            <div><span>Ações criadas</span><strong><?=(int)($last['queued']??0)?></strong></div>
            <div><span>Técnicas</span><strong><?=(int)($last['technical']??0)?></strong></div>
            <div><span>Descoberta</span><strong><?=(int)($last['discovery']??0)?></strong></div>
            <div><span>Editorial / IA</span><strong><?=((int)($last['editorial']??0)+(int)($last['ai_reviews']??0))?></strong></div>
          </div>
        </section>

        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">Saúde operacional</span><h2>Worker central</h2></div></div>
          <div class="system-list">
            <div><span>Status</span><strong><?=adm_e((string)$worker['status'])?></strong></div>
            <div><span>Última execução</span><strong><?=adm_e((string)$worker['last'])?></strong></div>
            <div><span>Idade</span><strong><?=$worker['age']===null?'—':((int)$worker['age'].' min')?></strong></div>
            <div><span>Tarefas concluídas 24h</span><strong><?=$queue['done_24h']?></strong></div>
            <div><span>Falhas definitivas</span><strong><?=$queue['failed']?></strong></div>
          </div>
          <a class="mini-link" href="<?=adm_e(adm_url('cron'))?>">Abrir Cron / Worker →</a>
        </section>
      </div>

      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">Trabalho nas últimas 24h</span><h2>O que compõe o volume do Worker</h2></div><span class="soft-tag"><?=$queue['done_24h']?> tarefas concluídas</span></div>
        <div class="autopilot-workload">
          <?php foreach($breakdown as $type=>$b):?>
            <article>
              <span><?=adm_e((string)$b['label'])?></span>
              <strong><?=(int)$b['done_24h']?></strong>
              <small><?=(int)$b['pending']?> pend. · <?=(int)$b['processing']?> proc. · <?=(int)$b['retry']?> retry · <?=(int)$b['failed']?> falha</small>
            </article>
          <?php endforeach;?>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">Decision Router · v4.7.3</span><h2>Por que o Autopilot decidiu agir — ou não agir</h2></div><span class="soft-tag"><?=count($decisions)?> decisões</span></div>
        <p class="muted">Pouca descoberta não chama IA automaticamente. Problema técnico é corrigido primeiro. Persistência e oportunidade real no Search Console podem gerar revisão IA, com limite por ciclo e memória para evitar repetição.</p>
        <?php if(!$decisions):?><div class="empty-chart"><strong>O histórico começa no próximo ciclo</strong><p>As decisões ficarão registradas mesmo quando a ação correta for apenas observar.</p></div>
        <?php else:?><div class="table-wrap"><table class="data-table"><thead><tr><th>Quando</th><th>Página</th><th>Decisão</th><th>Ação</th><th>Executou?</th><th>Motivo</th></tr></thead><tbody>
        <?php foreach($decisions as $d):?>
          <tr>
            <td><?=adm_e((string)$d['created_at'])?></td>
            <td><strong><?=adm_e((string)($d['title']?:$d['route']?:('#'.(int)$d['page_id'])))?></strong><small><?=adm_e((string)($d['route']??''))?></small></td>
            <td><span class="soft-tag"><?=adm_e(str_replace('_',' ',(string)$d['decision_key']))?></span><small>prioridade <?=(int)$d['priority']?></small></td>
            <td><strong><?=adm_e(str_replace('_',' ',(string)$d['action_key']))?></strong></td>
            <td><?=((int)$d['queued']===1)?'<span class="pill on">Sim</span>':'<span class="pill pending">Observando</span>'?></td>
            <td><small><?=adm_e((string)$d['reason'])?></small></td>
          </tr>
        <?php endforeach;?></tbody></table></div><?php endif;?>
      </section>

      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">Cobertura</span><h2>O que o Autopilot verifica</h2></div><span class="soft-tag">contínuo</span></div>
        <div class="autopilot-checks">
          <div><b>✓</b><strong>Title & Description</strong><small>Tamanho, especificidade e duplicidade.</small></div>
          <div><b>✓</b><strong>Canonical</strong><small>URL principal e domínio correto.</small></div>
          <div><b>✓</b><strong>Sitemap & lastmod</strong><small>Descoberta e atualização real.</small></div>
          <div><b>✓</b><strong>Google Indexação</strong><small>Inspeção com cooldown.</small></div>
          <div><b>✓</b><strong>Motor Editorial</strong><small>Qualidade, similaridade e conteúdo.</small></div>
          <div><b>✓</b><strong>GEO / IA</strong><small>AI Readiness, crawlers e llms.txt.</small></div>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">Páginas em acompanhamento</span><h2>O que precisa de atenção</h2></div><span class="soft-tag"><?=count($watch)?> exibidas</span></div>
        <?php if(!$watch):?><div class="empty-chart"><strong>Nenhuma pendência visível</strong><p>Tudo ready ou a auditoria ainda não rodou.</p></div><?php else:?><div class="table-wrap"><table class="data-table"><thead><tr><th>Página</th><th>GEO</th><th>Indexação</th><th>SEO / problema</th><th>Autopilot</th><th>Search Console</th></tr></thead><tbody>
        <?php foreach($watch as $r):
          $issues=[];
          if((int)($r['geo_id']??0)>0){
            if((int)($r['title_ok']??1)!==1||(int)($r['description_ok']??1)!==1)$issues[]='metadata';
            if((int)($r['canonical_ok']??1)!==1)$issues[]='canonical';
            if((int)($r['in_sitemap']??1)!==1)$issues[]='sitemap';
          }
          if(in_array((string)($r['seo_status']??''),['revisar','prioridade_alta'],true))$issues[]='SEO '.(string)$r['seo_status'];
          if(!$issues)$issues[]='monitoramento';
          $idx=(string)($r['index_status']??'unknown');
        ?>
          <tr>
            <td><strong><?=adm_e((string)($r['title']?:$r['route']))?></strong><small><?=adm_e((string)$r['route'])?></small></td>
            <td><?php if((int)($r['geo_id']??0)>0):?><span class="pill <?=$r['status']==='critical'?'off':($r['status']==='ready'?'on':'pending')?>"><?=(int)$r['score']?>/100</span><small><?=adm_e((string)$r['status'])?></small><?php else:?><span class="soft-tag">sem auditoria</span><?php endif;?></td>
            <td><strong><?=adm_e(str_replace('_',' ',$idx))?></strong><small><?=adm_e((string)($r['index_reason']??''))?></small></td>
            <td><small><?=adm_e(implode(' · ',$issues))?></small></td>
            <td><strong><?=adm_e((string)($r['autopilot_state']?:'observing'))?></strong><small><?=adm_e((string)($r['last_action']?:'—'))?></small></td>
            <td><small><?=number_format((float)($r['impressions']??0),0,',','.')?> imp. · <?=number_format((float)($r['clicks']??0),0,',','.')?> cliques · pos. <?=number_format((float)($r['position']??0),1,',','.')?></small></td>
          </tr>
        <?php endforeach;?></tbody></table></div><?php endif;?>
      </section>

      <?php if($retries):?>
      <section class="panel ap-retry-panel">
        <div class="panel-head"><div><span class="eyebrow">Retries automáticos</span><h2>Novas tentativas agendadas</h2></div><span class="pill pending"><?=count($retries)?> aguardando</span></div>
        <div class="table-wrap"><table class="data-table"><thead><tr><th>Tarefa</th><th>Página</th><th>Tentativa</th><th>Próxima execução</th><th>Motivo</th><th>Modelo</th></tr></thead><tbody>
        <?php foreach($retries as $rr):?>
          <tr>
            <td><strong><?=adm_e((string)$rr['label'])?></strong><small>#<?=(int)$rr['id']?></small></td>
            <td><strong><?=adm_e((string)($rr['title']?:'—'))?></strong><small><?=adm_e((string)($rr['route']?:'—'))?></small></td>
            <td><span class="pill pending"><?=(int)$rr['attempt']?>/<?=max(1,(int)$rr['max_attempts'])?></span></td>
            <td><strong><?=adm_e((string)$rr['run_after'])?></strong></td>
            <td><strong><?=adm_e((string)$rr['reason'])?></strong><details><summary class="mini-link">detalhe técnico</summary><small><?=adm_e((string)$rr['error'])?></small></details></td>
            <td><small><?=adm_e((string)$rr['model'])?></small></td>
          </tr>
        <?php endforeach;?></tbody></table></div>
        <div class="inline-note"><strong>Importante:</strong> retry não é falha definitiva. A tarefa permanece viva e o Model Router escolhe automaticamente o próximo modelo disponível quando necessário.</div>
      </section>
      <?php endif;?>

      <?php if($manualExceptions):?>
      <section class="panel ap-manual-panel">
        <div class="panel-head"><div><span class="eyebrow">Exceções</span><h2>Revisão manual necessária</h2></div><span class="pill off"><?=count($manualExceptions)?> pendente(s)</span></div>
        <p class="muted">Essas páginas esgotaram as tentativas automáticas. São exceções: o restante do site continua no fluxo automático normalmente.</p>
        <div class="table-wrap"><table class="data-table"><thead><tr><th>Página</th><th>Origem</th><th>Tentativas</th><th>Motivo</th><th>Status</th><th>Ações</th></tr></thead><tbody>
        <?php foreach($manualExceptions as $mx):
          $editUrl=(int)$mx['segment_id']>0?adm_url('segment-edit',['id'=>(int)$mx['segment_id']]):'';
        ?>
          <tr>
            <td><strong><?=adm_e((string)($mx['page_title']?:$mx['segment_name']?:$mx['route']?:'Página'))?></strong><small><?=adm_e((string)($mx['route']?:($mx['segment_slug']?('/segmentos/'.$mx['segment_slug'].'/'):'—')))?></small></td>
            <td><strong><?=adm_e(adm_autopilot_job_type_label((string)$mx['job_type']))?></strong><small>#<?=(int)$mx['job_id']?></small></td>
            <td><span class="pill off"><?=(int)$mx['attempts']?>/<?=(int)$mx['max_attempts']?></span></td>
            <td><strong><?=adm_e((string)$mx['reason'])?></strong><details><summary class="mini-link">detalhe técnico</summary><small><?=adm_e((string)$mx['last_error'])?></small></details></td>
            <td><span class="pill <?=$mx['status']==='retrying'?'pending':'off'?>"><?=adm_e($mx['status']==='retrying'?'Tentando novamente':'Manual')?></span></td>
            <td><div class="ap-exception-actions">
              <?php if($editUrl):?><a class="btn primary" href="<?=adm_e($editUrl)?>">Editar manualmente</a><?php endif;?>
              <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="retry_autopilot_exception"><input type="hidden" name="exception_id" value="<?=(int)$mx['id']?>"><button class="btn ghost">Tentar novamente</button></form>
              <form method="post" onsubmit="return confirm('Ignorar esta exceção por enquanto?')"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="ignore_autopilot_exception"><input type="hidden" name="exception_id" value="<?=(int)$mx['id']?>"><button class="btn ghost">Ignorar</button></form>
            </div></td>
          </tr>
        <?php endforeach;?></tbody></table></div>
        <div class="inline-note"><strong>Fluxo de exceção:</strong> automático → retries → revisão manual. Ao salvar o segmento manualmente, a exceção é encerrada e a página volta ao acompanhamento do Autopilot.</div>
      </section>
      <?php endif;?>

      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">Atividade automática</span><h2>O que o sistema está fazendo</h2></div><a class="mini-link" href="<?=adm_e(adm_url('autopilot'))?>">Atualizar agora</a></div>
        <?php if(!$events):?><div class="empty-chart"><strong>Aguardando primeiro ciclo</strong><p>Detecções, filas, verificações e rollbacks aparecerão aqui.</p></div>
        <?php else:?><div class="autopilot-timeline"><?php foreach(array_slice($events,0,30) as $e):
          $legacyRetry=(string)($e['event_type']??'')==='job_failed' && preg_match('/Fallback do roteador agendado|timed out|timeout|0 bytes received/i',(string)($e['message']??''))===1;
          $eventSeverity=$legacyRetry?'warning':(string)$e['severity'];
          $eventTitle=$legacyRetry?'Nova tentativa agendada':(string)$e['title'];
          $eventMessage=$legacyRetry?'Timeout de rede/modelo tratado automaticamente pelo sistema. A tarefa permaneceu ativa para nova tentativa.':(string)($e['message']??'');
        ?><article class="ap-event <?=adm_e($eventSeverity)?>"><i></i><div><strong><?=adm_e($eventTitle)?></strong><p><?=adm_e($eventMessage)?></p><?php if(!empty($e['route'])):?><small><?=adm_e((string)$e['route'])?></small><?php endif;?></div><time><?=adm_e((string)$e['created_at'])?></time></article><?php endforeach;?></div><?php endif;?>
      </section>

      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">Alterações</span><h2>Antes × depois e rollback</h2></div><span class="soft-tag"><?=count($rows)?> recentes</span></div>
        <?php if(!$rows):?><div class="empty-chart"><strong>Nenhuma alteração ainda</strong><p>O histórico aparecerá após o primeiro ciclo.</p></div><?php else:?><div class="table-wrap"><table class="data-table"><thead><tr><th>Página</th><th>Alteração</th><th>Status</th><th>Score</th><th>Revisar</th><th></th></tr></thead><tbody>
        <?php foreach($rows as $r):$before=json_decode((string)$r['before_json'],true)?:[];$after=json_decode((string)$r['after_json'],true)?:[];?>
          <tr><td><strong><?=adm_e((string)($r['title']?:$r['route']))?></strong><small><?=adm_e((string)$r['route'])?></small></td><td><?=adm_e((string)$r['change_type'])?><small><?=adm_e((string)($r['model']?:'regra técnica'))?></small></td><td><span class="pill <?=$r['status']==='verified'?'on':($r['status']==='rolled_back'?'off':'pending')?>"><?=adm_e((string)$r['status'])?></span></td><td><?=(int)$r['before_score']?> → <?=$r['after_score']===null?'—':(int)$r['after_score']?></td><td><details><summary class="mini-link">Antes × depois</summary><div class="ap-before-after"><div><b>Antes</b><small><?=adm_e((string)($before['title']??''))?></small><small><?=adm_e((string)($before['description']??''))?></small></div><div><b>Depois</b><small><?=adm_e((string)($after['title']??''))?></small><small><?=adm_e((string)($after['description']??''))?></small></div></div></details></td><td><?php if(!in_array((string)$r['status'],['rolled_back','failed'],true)):?><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="rollback_autopilot_change"><input type="hidden" name="change_id" value="<?=(int)$r['id']?>"><button class="btn ghost">Rollback</button></form><?php endif;?></td></tr>
        <?php endforeach;?></tbody></table></div><?php endif;?>
      </section>

      <form method="post" class="panel autopilot-settings">
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="save_autopilot_settings">
        <div class="panel-head"><div><span class="eyebrow">Configuração</span><h2>Automação total</h2></div><span class="pill <?=$st['enabled']?'on':'off'?>"><?=$st['enabled']?'Ativa':'Pausada'?></span></div>
        <div class="field-grid">
          <label class="toggle-row"><span>Autopilot global</span><input type="checkbox" name="autopilot_enabled" value="1" <?=$st['enabled']?'checked':''?>></label>
          <label class="toggle-row"><span>Title e Description</span><input type="checkbox" name="autopilot_metadata_enabled" value="1" <?=$st['metadata']?'checked':''?>></label>
          <label class="toggle-row"><span>SEO técnico</span><input type="checkbox" name="autopilot_technical_enabled" value="1" <?=$st['technical']?'checked':''?>></label>
          <label class="toggle-row"><span>Motor Editorial</span><input type="checkbox" name="autopilot_editorial_enabled" value="1" <?=$st['editorial']?'checked':''?>></label>
          <label class="toggle-row"><span>Inspeção Google</span><input type="checkbox" name="autopilot_inspection_enabled" value="1" <?=$st['inspection']?'checked':''?>></label>
          <label class="toggle-row"><span>Rollback automático</span><input type="checkbox" name="autopilot_rollback_enabled" value="1" <?=$st['rollback']?'checked':''?>></label>
          <label><span>Páginas por ciclo</span><input type="number" min="1" max="50" name="autopilot_batch_size" value="<?=$st['batch']?>"></label>
          <label><span>Intervalo do scan (min)</span><input type="number" min="5" max="1440" name="autopilot_scan_interval_minutes" value="<?=$st['scan_minutes']?>"></label>
          <label><span>Cooldown Google (h)</span><input type="number" min="12" max="720" name="autopilot_inspection_cooldown_hours" value="<?=$st['inspection_cooldown_hours']?>"></label>
          <label><span>Máximo de alterações/dia</span><input type="number" min="5" max="500" name="autopilot_daily_change_limit" value="<?=$st['daily_limit']?>"></label>
          <label><span>Regenerações editoriais</span><input type="number" min="0" max="5" name="autopilot_editorial_regen_attempts" value="<?=$st['editorial_regen_attempts']?>"></label>
          <label class="toggle-row"><span>Decision Router multissinal</span><input type="checkbox" name="autopilot_intelligence_router_enabled" value="1" <?=$st['intelligence_router']?'checked':''?>></label>
          <label class="toggle-row"><span>Revisar oportunidades do Search Console com IA</span><input type="checkbox" name="autopilot_performance_review_enabled" value="1" <?=$st['performance_review']?'checked':''?>></label>
          <label class="toggle-row"><span>Revisar casos persistentes com IA</span><input type="checkbox" name="autopilot_persistent_ai_review_enabled" value="1" <?=$st['persistent_ai_review']?'checked':''?>></label>
          <label><span>Impressões mínimas para oportunidade</span><input type="number" min="5" max="5000" name="autopilot_performance_min_impressions" value="<?=$st['performance_min_impressions']?>"></label>
          <label><span>Intervalo entre revisões IA (dias)</span><input type="number" min="3" max="90" name="autopilot_performance_review_days" value="<?=$st['performance_review_days']?>"></label>
          <label><span>Máximo de jobs IA por ciclo</span><input type="number" min="1" max="10" name="autopilot_ai_jobs_per_cycle" value="<?=$st['ai_jobs_per_cycle']?>"></label>
        </div>
        <div class="inline-note"><strong>Decision Router:</strong> técnico primeiro; baixa descoberta recebe links/inspeção; espera normal não consome IA; persistência e oportunidade do Search Console entram em revisão IA com limite por ciclo. Reescrita editorial continua dependendo de sinal objetivo da auditoria SEO.</div>
        <div class="form-actions"><button class="btn primary">Salvar Autopilot</button></div>
      </form>
    </div>
    <?php
}
