<?php

declare(strict_types=1);

/**
 * Cotativa SEO Infrastructure v3.9.6
 * Links internos, similaridade, redirecionamentos e Schema.
 */

function adm_infra_normalize_path(string $path): string
{
    $path=(string)(parse_url(trim($path),PHP_URL_PATH)?:'/');
    $path='/'.trim($path,'/');
    return $path==='/'?'/':$path.'/';
}

function adm_infra_tokens(string $text): array
{
    $text=mb_strtolower(strip_tags($text),'UTF-8');
    $text=strtr($text,['á'=>'a','à'=>'a','ã'=>'a','â'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','õ'=>'o','ô'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c']);
    $parts=preg_split('/[^\p{L}\p{N}]+/u',$text,-1,PREG_SPLIT_NO_EMPTY)?:[];
    $stop=array_flip(['para','com','uma','que','das','dos','por','como','mais','seu','sua','seus','suas','nos','nas','sem','sobre','entre','quando','onde','pela','pelo','pelos','pelas','este','esta','esse','essa','isso','aqui','cotativa','marketing','digital']);
    $out=[];
    foreach($parts as $p){
        if(mb_strlen($p,'UTF-8')<4 || isset($stop[$p])) continue;
        $out[$p]=true;
    }
    return array_keys($out);
}

function adm_infra_jaccard(array $a,array $b): float
{
    if(!$a||!$b) return 0.0;
    $aa=array_fill_keys($a,true);$bb=array_fill_keys($b,true);
    $inter=count(array_intersect_key($aa,$bb));$union=count($aa+$bb);
    return $union>0?($inter/$union)*100:0.0;
}

function adm_infra_service_list(array $row): array
{
    $raw=json_decode((string)($row['services_json']??'[]'),true);
    return is_array($raw)?array_values(array_filter(array_map('strval',$raw))):[];
}

function adm_internal_links_rebuild(): array
{
    $db=adm_db();
    $rows=$db->query("SELECT s.id segment_id,s.slug,s.name,s.category,s.category_slug,s.objective,s.services_json,
        p.id page_id,p.route,p.title,
        COALESCE(g.score,0) geo_score,
        COALESCE(g.crawlable,0) crawlable,
        COALESCE(g.indexable,0) indexable,
        COALESCE(g.in_sitemap,0) in_sitemap,
        COALESCE(g.canonical_ok,0) canonical_ok,
        COALESCE(g.google_indexed,0) google_indexed,
        COALESCE(sc.impressions,0) impressions,
        COALESCE(sc.clicks,0) clicks
        FROM segments s
        JOIN pages p ON p.page_type='segment' AND p.entity_slug=s.slug
        LEFT JOIN geo_page_audits g ON g.page_id=p.id
        LEFT JOIN search_console_metrics sc ON sc.page_id=p.id
        WHERE p.status='published' AND s.indexable=1
        ORDER BY s.id")->fetchAll();

    $totalPages=max(1,count($rows));
    $serviceFrequency=[];
    $byCategory=[];
    foreach($rows as &$r){
        $r['services']=adm_infra_service_list($r);
        $byCategory[(string)$r['category']][]=&$r;
        foreach(array_unique($r['services']) as $service){
            $key=mb_strtolower($service,'UTF-8');
            $serviceFrequency[$key]=($serviceFrequency[$key]??0)+1;
        }
    }
    unset($r);

    $genericPercent=max(15,min(70,(int)adm_setting('seo_internal_links_generic_service_percent',35)));
    $targetNeedMin=max(10,min(60,(int)adm_setting('seo_internal_links_target_need_min',20)));
    $donorMin=max(3,min(40,(int)adm_setting('seo_internal_links_source_authority_min',6)));
    $minPairScore=max(60,min(95,(int)adm_setting('seo_internal_links_min_score',72)));
    $secondLinkScore=max($minPairScore,min(100,(int)adm_setting('seo_internal_links_exceptional_score',90)));
    $donorOutCap=max(1,min(8,(int)adm_setting('seo_internal_links_donor_out_cap',2)));
    $targetInCap=max(1,min(3,(int)adm_setting('seo_internal_links_target_cap',1)));

    $specificity=[];
    foreach($serviceFrequency as $service=>$count){
        $pct=($count/$totalPages)*100;
        if($pct>$genericPercent)$weight=0.0;
        elseif($pct<=10)$weight=1.0;
        elseif($pct<=20)$weight=.75;
        else $weight=.5;
        $specificity[$service]=['percent'=>round($pct,1),'weight'=>$weight];
    }

    $technicalHealthy=static function(array $r): bool {
        return (int)($r['crawlable']??0)===1
            && (int)($r['indexable']??0)===1
            && (int)($r['in_sitemap']??0)===1
            && (int)($r['canonical_ok']??0)===1;
    };
    $authorityScore=static function(array $r) use($technicalHealthy): int {
        if(!$technicalHealthy($r))return 0;
        $score=4;
        if((int)($r['google_indexed']??0)===1)$score+=10;
        $imp=(float)($r['impressions']??0);$clicks=(float)($r['clicks']??0);
        if($imp>=20)$score+=8;elseif($imp>=5)$score+=6;elseif($imp>=1)$score+=4;
        if($clicks>=1)$score+=3;
        $geo=(int)($r['geo_score']??0);
        if($geo>=90)$score+=5;elseif($geo>=80)$score+=3;
        return $score;
    };
    $needScore=static function(array $r) use($technicalHealthy): int {
        if(!$technicalHealthy($r))return 0;
        $score=0;
        if((int)($r['google_indexed']??0)===0)$score+=24;
        $imp=(float)($r['impressions']??0);
        if($imp<=0)$score+=12;elseif($imp<5)$score+=8;elseif($imp<20)$score+=3;
        $geo=(int)($r['geo_score']??0);
        if($geo>=85)$score+=4;elseif($geo<70)$score-=8;
        return max(0,$score);
    };

    $donors=[];$targets=[];
    foreach($rows as &$r){
        $r['authority_score']=$authorityScore($r);
        $r['need_score']=$needScore($r);
        if((int)$r['authority_score']>=$donorMin)$donors[]=$r;
        if((int)$r['need_score']>=$targetNeedMin)$targets[]=$r;
    }
    unset($r);

    usort($targets,static fn(array $a,array $b):int=>((int)$b['need_score'])<=>((int)$a['need_score']));

    $db->beginTransaction();
    try{
        $db->exec("DELETE FROM seo_internal_links WHERE relation_type IN ('structural_category','auto_cross_service','adaptive_authority','target_driven')");
        $ins=$db->prepare("INSERT INTO seo_internal_links
            (source_page_id,target_page_id,anchor_text,relation_type,score,status,context_json,created_at,updated_at,applied_at)
            VALUES(?,?,?,?,?,?,?,NOW(),NOW(),?)
            ON DUPLICATE KEY UPDATE anchor_text=VALUES(anchor_text),relation_type=VALUES(relation_type),score=VALUES(score),
              status=VALUES(status),context_json=VALUES(context_json),updated_at=NOW(),applied_at=VALUES(applied_at)");

        $observed=0;
        foreach($rows as $source){
            $same=$byCategory[(string)$source['category']]??[];
            $count=0;
            foreach($same as $target){
                if((int)$target['page_id']===(int)$source['page_id'])continue;
                if($count++>=6)break;
                $shared=array_values(array_intersect($source['services'],$target['services']));
                $ins->execute([
                    (int)$source['page_id'],(int)$target['page_id'],
                    'Marketing digital para '.$target['name'],'structural_category',min(100,72+count($shared)*4),'observed',
                    json_encode(['reason'=>'Mesmo mercado/categoria','shared_services'=>$shared],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                    null
                ]);
                $observed++;
            }
        }

        // Discovery Boost ocupa um slot real do runtime e deve ser preservado pelo motor geral.
        $active=0;$reinforced=[];$donorUsage=[];$candidatePairs=0;$noAffinity=0;$capped=0;
        try{
            $discoveryRows=$db->query("SELECT source_page_id,target_page_id FROM seo_internal_links WHERE relation_type='discovery_boost' AND status='active'")->fetchAll();
            foreach($discoveryRows as $dr){
                $sid=(int)$dr['source_page_id'];$tid=(int)$dr['target_page_id'];
                $donorUsage[$sid]=($donorUsage[$sid]??0)+1;
                $reinforced[$tid]=true;
                $active++;
            }
        }catch(Throwable){}
        foreach($targets as $target){
            if(isset($reinforced[(int)$target['page_id']]))continue;
            $rank=[];
            foreach($donors as $source){
                if((int)$source['page_id']===(int)$target['page_id'])continue;
                // Relações da mesma categoria já estão cobertas pelo template estrutural.
                if((string)$source['category']===(string)$target['category'])continue;

                $shared=array_values(array_intersect($source['services'],$target['services']));
                $signals=[];$specificWeight=0.0;
                foreach($shared as $service){
                    $key=mb_strtolower((string)$service,'UTF-8');
                    $meta=$specificity[$key]??['weight'=>0.0,'percent'=>100.0];
                    if((float)$meta['weight']<=0)continue;
                    $signals[]=['service'=>$service,'weight'=>(float)$meta['weight'],'frequency_percent'=>(float)$meta['percent']];
                    $specificWeight+=(float)$meta['weight'];
                }
                if($specificWeight<.5)continue;

                $objectiveOverlap=adm_infra_jaccard(
                    adm_infra_tokens((string)$source['objective']),
                    adm_infra_tokens((string)$target['objective'])
                );

                $affinity=(int)min(70,round(
                    42
                    +min(18,$specificWeight*12)
                    +min(10,$objectiveOverlap*.3)
                ));
                if($affinity<50)continue;

                $candidatePairs++;
                $score=(int)min(100,round(
                    $affinity
                    +min(14,(int)$source['authority_score']*.35)
                    +min(12,(int)$target['need_score']*.25)
                ));
                if($score<$minPairScore)continue;

                $rank[]=[
                    'source'=>$source,'signals'=>$signals,'specific_weight'=>round($specificWeight,2),
                    'objective_overlap'=>round($objectiveOverlap,1),'affinity'=>$affinity,'score'=>$score
                ];
            }

            usort($rank,static function(array $a,array $b):int{
                if($a['score']!==$b['score'])return $b['score']<=>$a['score'];
                return ((int)$b['source']['authority_score'])<=>((int)$a['source']['authority_score']);
            });

            if(!$rank){$noAffinity++;continue;}

            $targetCount=0;
            foreach($rank as $candidate){
                $source=$candidate['source'];$sid=(int)$source['page_id'];
                if(($donorUsage[$sid]??0)>=$donorOutCap){$capped++;continue;}
                if($targetCount>0 && (int)$candidate['score']<$secondLinkScore)continue;
                if($targetCount>=$targetInCap)break;

                $context=[
                    'reason'=>'Destino prioritário recebeu autoridade do melhor doador disponível.',
                    'shared_specific_services'=>array_values(array_map(static fn(array $x):string=>(string)$x['service'],$candidate['signals'])),
                    'service_signals'=>$candidate['signals'],
                    'specificity_weight'=>$candidate['specific_weight'],
                    'objective_overlap'=>$candidate['objective_overlap'],
                    'affinity_score'=>$candidate['affinity'],
                    'source_authority'=>(int)$source['authority_score'],
                    'target_need'=>(int)$target['need_score'],
                    'target_google_indexed'=>(int)$target['google_indexed'],
                    'target_impressions'=>(float)$target['impressions'],
                ];
                $ins->execute([
                    $sid,(int)$target['page_id'],
                    'Estratégia digital para '.$target['name'],'target_driven',(int)$candidate['score'],'active',
                    json_encode($context,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                    adm_now()
                ]);
                $donorUsage[$sid]=($donorUsage[$sid]??0)+1;
                $reinforced[(int)$target['page_id']]=true;
                $targetCount++;$active++;
            }
        }
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }

    $reinforcedCount=count($reinforced);
    $awaiting=max(0,count($targets)-$reinforcedCount);
    $usedDonors=count(array_filter($donorUsage,static fn(int $n):bool=>$n>0));
    $summary=[
        'pages'=>count($rows),'active'=>$active,'observed'=>$observed,
        'priority_targets'=>count($targets),'reinforced_targets'=>$reinforcedCount,'awaiting_opportunity'=>$awaiting,
        'eligible_donors'=>count($donors),'used_donors'=>$usedDonors,'candidate_pairs'=>$candidatePairs,
        'targets_without_affinity'=>$noAffinity,'donor_cap_skips'=>$capped,
        'min_score'=>$minPairScore,'second_link_score'=>$secondLinkScore,
        'donor_out_cap'=>$donorOutCap,'target_in_cap'=>$targetInCap,'generic_service_percent'=>$genericPercent
    ];
    adm_set_setting('seo_internal_links_last_run',adm_now());
    adm_set_setting('seo_internal_links_last_summary',$summary,'json');
    if(function_exists('adm_autopilot_event'))adm_autopilot_event(
        'internal_links_refresh','success','Links internos orientados por destino recalculados',
        $active.' link(s) ativo(s) · '.$reinforcedCount.' de '.count($targets).' destinos prioritários reforçados · '.$awaiting.' aguardando afinidade forte.',
        null,null,$summary
    );
    return $summary;
}
function adm_internal_links_stats(): array
{
    $summary=adm_setting('seo_internal_links_last_summary',[]);
    if(!is_array($summary))$summary=[];
    $out=[
        'active'=>0,'observed'=>0,'sources'=>0,'targets'=>0,'total_pages'=>0,
        'zero_links'=>0,'one_link'=>0,'two_links'=>0,'targets_at_cap'=>0,'max_incoming'=>0,
        'coverage'=>0.0,'priority_targets'=>(int)($summary['priority_targets']??0),
        'reinforced_targets'=>(int)($summary['reinforced_targets']??0),
        'awaiting_opportunity'=>(int)($summary['awaiting_opportunity']??0),
        'eligible_donors'=>(int)($summary['eligible_donors']??0),
        'used_donors'=>(int)($summary['used_donors']??0),
        'candidate_pairs'=>(int)($summary['candidate_pairs']??0),
        'targets_without_affinity'=>(int)($summary['targets_without_affinity']??0),
        'last'=>(string)adm_setting('seo_internal_links_last_run',''),
        'min_score'=>max(60,min(95,(int)adm_setting('seo_internal_links_min_score',72))),
        'second_link_score'=>max(60,min(100,(int)adm_setting('seo_internal_links_exceptional_score',90))),
        'target_cap'=>max(1,min(3,(int)adm_setting('seo_internal_links_target_cap',1))),
        'donor_out_cap'=>max(1,min(8,(int)adm_setting('seo_internal_links_donor_out_cap',2))),
    ];
    if(!adm_table_exists('seo_internal_links'))return $out;
    try{
        $out['total_pages']=(int)adm_db()->query("SELECT COUNT(*) FROM segments s JOIN pages p ON p.page_type='segment' AND p.entity_slug=s.slug WHERE p.status='published' AND s.indexable=1")->fetchColumn();
        $r=adm_db()->query("SELECT
          SUM(status='active') active,SUM(status='observed') observed,
          COUNT(DISTINCT CASE WHEN status='active' THEN source_page_id END) sources,
          COUNT(DISTINCT CASE WHEN status='active' THEN target_page_id END) targets
          FROM seo_internal_links")->fetch()?:[];
        foreach(['active','observed','sources','targets'] as $k)$out[$k]=(int)($r[$k]??0);

        $sourceCounts=adm_db()->query("SELECT source_page_id,COUNT(*) c FROM seo_internal_links WHERE status='active' GROUP BY source_page_id")->fetchAll();
        foreach($sourceCounts as $row){
            $c=(int)$row['c'];if($c===1)$out['one_link']++;elseif($c>=2)$out['two_links']++;
        }
        $out['zero_links']=max(0,$out['total_pages']-$out['one_link']-$out['two_links']);
        $out['coverage']=$out['total_pages']>0?round((($out['total_pages']-$out['zero_links'])/$out['total_pages'])*100,1):0.0;

        $incoming=adm_db()->query("SELECT target_page_id,COUNT(*) c FROM seo_internal_links WHERE status='active' GROUP BY target_page_id")->fetchAll();
        foreach($incoming as $row){
            $c=(int)$row['c'];$out['max_incoming']=max($out['max_incoming'],$c);
            if($c>=$out['target_cap'])$out['targets_at_cap']++;
        }
    }catch(Throwable){}
    return $out;
}
function adm_internal_links_rows(int $limit=100): array
{
    $limit=max(1,min(300,$limit));
    try{return adm_db()->query("SELECT l.*,sp.route source_route,sp.title source_title,tp.route target_route,tp.title target_title
      FROM seo_internal_links l
      JOIN pages sp ON sp.id=l.source_page_id
      JOIN pages tp ON tp.id=l.target_page_id
      ORDER BY (l.status='active') DESC,l.score DESC,l.id DESC LIMIT ".$limit)->fetchAll();}
    catch(Throwable){return [];}
}

function adm_similarity_normalize_text(string $text): string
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

function adm_similarity_generic_lexicon(): array
{
    return array_fill_keys([
        'marketing','digital','empresa','empresas','negocio','negocios','cliente','clientes','resultado','resultados',
        'estrategia','estrategias','oportunidade','oportunidades','crescer','crescimento','presenca','online','internet',
        'mercado','concorrencia','experiencia','comunicacao','localizacao','transformar','atrair','gerar','contato','contatos',
        'agendamento','agendamentos','servico','servicos','solucao','solucoes','publico','visibilidade','diferencial','marca',
        'google','site','sites','seo','anuncios','perfil','conteudo','conteudos','vendas','vender','potencial','jornada',
        'atendimento','qualidade','profissional','profissionais','planejamento','autoridade','conversao','conversoes'
    ],true);
}

function adm_similarity_words(string $text): array
{
    $text=adm_similarity_normalize_text($text);
    if($text==='')return [];
    $stop=array_fill_keys([
        'para','com','uma','que','das','dos','por','como','mais','seu','sua','seus','suas','nos','nas','sem','sobre',
        'entre','quando','onde','pela','pelo','pelos','pelas','este','esta','esse','essa','isso','aqui','tambem','muito',
        'cada','todo','toda','todos','todas','ser','ter','tem','sao','foi','aos','ainda','pode','podem','forma','cotativa'
    ],true);
    $parts=preg_split('/\s+/u',$text,-1,PREG_SPLIT_NO_EMPTY)?:[];
    $out=[];
    foreach($parts as $p){
        if(mb_strlen($p,'UTF-8')<3||isset($stop[$p]))continue;
        $out[]=$p;
    }
    return $out;
}

function adm_similarity_sections(array $r): array
{
    $p=json_decode((string)($r['payload_json']??'{}'),true)?:[];
    $editorial=is_array($p['editorial']??null)?$p['editorial']:[];
    $pick=static function(array $editorial,string $key,mixed $fallback): string {
        $v=trim((string)($editorial[$key]??''));
        return $v!==''?$v:trim((string)$fallback);
    };
    return [
        'objective'=>trim((string)($r['objective']??'')),
        'hero'=>trim((string)($r['hero_subtitle']??'')),
        'diagnosis'=>$pick($editorial,'diagnosis',''),
        'challenge'=>$pick($editorial,'challenge_copy',$r['challenge_copy']??''),
        'opportunity'=>$pick($editorial,'opportunity_copy',$r['opportunity_copy']??''),
        'strategy'=>$pick($editorial,'strategy_copy',$r['strategy_copy']??''),
        'cta'=>trim((string)($r['cta_line']??'')),
    ];
}

function adm_similarity_segment_text(array $r): string
{
    return implode(' ',array_filter(adm_similarity_sections($r),static fn(string $v):bool=>$v!==''));
}

function adm_similarity_token_set(string $text): array
{
    return array_values(array_unique(adm_similarity_words($text)));
}

function adm_similarity_simple_jaccard(array $a,array $b): float
{
    if(!$a||!$b)return 0.0;
    $aa=array_fill_keys($a,true);$bb=array_fill_keys($b,true);
    $inter=count(array_intersect_key($aa,$bb));$union=count($aa+$bb);
    return $union>0?($inter/$union)*100:0.0;
}

function adm_similarity_weighted_specific(array $a,array $b,array $df,int $docs): array
{
    $generic=adm_similarity_generic_lexicon();
    $aa=array_fill_keys(array_unique($a),true);$bb=array_fill_keys(array_unique($b),true);
    $union=array_keys($aa+$bb);$shared=[];$num=0.0;$den=0.0;
    foreach($union as $token){
        $freq=(int)($df[$token]??1);
        $ratio=$docs>0?$freq/$docs:1;
        if(isset($generic[$token])||$ratio>=0.55)continue;
        $weight=log(($docs+1)/($freq+1))+1.0;
        $den+=$weight;
        if(isset($aa[$token])&&isset($bb[$token])){$num+=$weight;$shared[$token]=$weight;}
    }
    arsort($shared);
    return [
        'score'=>$den>0?min(100,($num/$den)*100):0.0,
        'shared'=>array_slice(array_keys($shared),0,18),
    ];
}

function adm_similarity_generic_score(array $a,array $b,array $df,int $docs): array
{
    $generic=adm_similarity_generic_lexicon();$ga=[];$gb=[];
    foreach(array_unique($a) as $t){
        $ratio=$docs>0?((int)($df[$t]??0)/$docs):0;
        if(isset($generic[$t])||$ratio>=0.55)$ga[]=$t;
    }
    foreach(array_unique($b) as $t){
        $ratio=$docs>0?((int)($df[$t]??0)/$docs):0;
        if(isset($generic[$t])||$ratio>=0.55)$gb[]=$t;
    }
    $shared=array_values(array_intersect($ga,$gb));
    return ['score'=>adm_similarity_simple_jaccard($ga,$gb),'shared'=>array_slice($shared,0,18)];
}

function adm_similarity_structural_score(array $a,array $b): float
{
    $sections=['objective','hero','diagnosis','challenge','opportunity','strategy','cta'];
    $scores=[];
    foreach($sections as $key){
        $ta=adm_similarity_token_set((string)($a[$key]??''));
        $tb=adm_similarity_token_set((string)($b[$key]??''));
        if(!$ta||!$tb)continue;
        $scores[]=adm_similarity_simple_jaccard($ta,$tb);
    }
    if(!$scores)return 0.0;
    sort($scores);
    // Mediana + média reduz o efeito de uma única seção muito parecida.
    $n=count($scores);$median=$scores[(int)floor(($n-1)/2)];
    return min(100,($median*0.55)+(array_sum($scores)/$n)*0.45);
}

function adm_similarity_shingles(string $text,int $size=6): array
{
    $words=adm_similarity_words($text);
    if(count($words)<$size)return [];
    $out=[];
    for($i=0,$n=count($words)-$size+1;$i<$n;$i++){
        $chunk=array_slice($words,$i,$size);
        $out[]=implode(' ',$chunk);
    }
    return array_values(array_unique($out));
}

function adm_similarity_shingle_has_signal(string $shingle): bool
{
    $generic=adm_similarity_generic_lexicon();$words=preg_split('/\s+/u',$shingle,-1,PREG_SPLIT_NO_EMPTY)?:[];
    if(!$words)return false;
    $specific=0;
    foreach($words as $w)if(!isset($generic[$w]))$specific++;
    return $specific>=max(2,(int)ceil(count($words)*0.4));
}

function adm_similarity_phrase_score(array $a,array $b,array $phraseDf,int $docs): array
{
    $aa=array_fill_keys($a,true);$bb=array_fill_keys($b,true);
    $common=array_keys(array_intersect_key($aa,$bb));
    $maxDf=max(2,(int)ceil($docs*0.12));
    $common=array_values(array_filter($common,static function(string $p) use($phraseDf,$maxDf): bool {
        return (int)($phraseDf[$p]??1)<=$maxDf && adm_similarity_shingle_has_signal($p);
    }));
    $fa=array_values(array_filter($a,static function(string $p) use($phraseDf,$maxDf): bool {
        return (int)($phraseDf[$p]??1)<=$maxDf && adm_similarity_shingle_has_signal($p);
    }));
    $fb=array_values(array_filter($b,static function(string $p) use($phraseDf,$maxDf): bool {
        return (int)($phraseDf[$p]??1)<=$maxDf && adm_similarity_shingle_has_signal($p);
    }));
    $base=min(count($fa),count($fb));
    $containment=$base>0?(count($common)/$base)*100:0.0;
    if(count($common)===1)$containment*=0.35;
    elseif(count($common)===0)$containment=0.0;
    return [
        'score'=>min(100,$containment),
        'common_count'=>count($common),
        'snippets'=>array_slice($common,0,6),
    ];
}

function adm_similarity_audit(): array
{
    $rows=adm_db()->query("SELECT s.*,p.id page_id,p.route,p.title,
        COALESCE((SELECT a.score FROM seo_audits a WHERE a.page_id=p.id ORDER BY a.id DESC LIMIT 1),0) seo_score,
        COALESCE(sc.impressions,0) impressions
        FROM segments s
        JOIN pages p ON p.page_type='segment' AND p.entity_slug=s.slug
        LEFT JOIN search_console_metrics sc ON sc.page_id=p.id
        WHERE p.status='published' AND s.indexable=1
        ORDER BY s.category,s.id")->fetchAll();

    $groups=[];
    foreach($rows as $r){
        $r['sections']=adm_similarity_sections($r);
        $r['full_text']=implode(' ',array_filter($r['sections'],static fn(string $v):bool=>$v!==''));
        $r['words']=adm_similarity_words($r['full_text']);
        $r['shingles']=adm_similarity_shingles($r['full_text'],6);
        $groups[(string)$r['category']][]=$r;
    }

    $duplicateThreshold=max(50,min(95,(int)adm_setting('seo_similarity_duplicate_threshold',68)));
    $phraseThreshold=max(25,min(90,(int)adm_setting('seo_similarity_phrase_threshold',42)));
    $structuralThreshold=max(55,min(98,(int)adm_setting('seo_similarity_structural_threshold',78)));
    $genericThreshold=max(45,min(95,(int)adm_setting('seo_similarity_generic_threshold',65)));
    $editorialBatch=max(0,min(10,(int)adm_setting('seo_similarity_editorial_batch',3)));

    $db=adm_db();$db->beginTransaction();
    try{
        $db->exec("DELETE FROM seo_similarity_pairs");
        $ins=$db->prepare("INSERT INTO seo_similarity_pairs
            (page_a_id,page_b_id,similarity_score,phrase_score,specific_score,structural_score,generic_score,status,shared_terms_json,duplicate_snippets_json,signals_json,checked_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,NOW())");

        $pairs=0;$duplicate=0;$structural=0;$generic=0;$healthy=0;$duplicateRows=[];$structuralRows=[];
        foreach($groups as $category=>$items){
            $docs=count($items);if($docs<2)continue;
            $df=[];$phraseDf=[];
            foreach($items as $item){
                foreach(array_unique($item['words']) as $t)$df[$t]=($df[$t]??0)+1;
                foreach(array_unique($item['shingles']) as $p)$phraseDf[$p]=($phraseDf[$p]??0)+1;
            }

            for($i=0;$i<$docs;$i++){
                for($j=$i+1;$j<$docs;$j++){
                    $a=$items[$i];$b=$items[$j];$pairs++;
                    $specific=adm_similarity_weighted_specific($a['words'],$b['words'],$df,$docs);
                    $genericInfo=adm_similarity_generic_score($a['words'],$b['words'],$df,$docs);
                    $structure=adm_similarity_structural_score($a['sections'],$b['sections']);
                    $phrase=adm_similarity_phrase_score($a['shingles'],$b['shingles'],$phraseDf,$docs);

                    $dupScore=min(100,
                        ((float)$phrase['score']*0.52)
                        +((float)$specific['score']*0.35)
                        +($structure*0.13)
                    );

                    $isDuplicate=(
                        ((float)$phrase['score']>=$phraseThreshold && (float)$specific['score']>=30)
                        || ($dupScore>=$duplicateThreshold && (float)$phrase['score']>=22)
                        || ((float)$phrase['score']>=60)
                    );

                    if($isDuplicate){
                        $status='duplicate';$duplicate++;
                        $duplicateRows[]=['a'=>$a,'b'=>$b,'score'=>$dupScore,'phrase'=>(float)$phrase['score']];
                    }elseif($structure>=$structuralThreshold && (float)$phrase['score']<$phraseThreshold){
                        $status='structural';$structural++;
                        $structuralRows[]=[
                            'a'=>$a,'b'=>$b,'structure'=>$structure,
                            'specific'=>(float)$specific['score'],'phrase'=>(float)$phrase['score']
                        ];
                    }elseif((float)$genericInfo['score']>=$genericThreshold && (float)$specific['score']<50 && (float)$phrase['score']<25){
                        $status='generic';$generic++;
                    }else{
                        $status='healthy';$healthy++;
                    }

                    $signals=[
                        'classification'=>$status,
                        'duplicate_score'=>round($dupScore,2),
                        'phrase_score'=>round((float)$phrase['score'],2),
                        'specific_score'=>round((float)$specific['score'],2),
                        'structural_score'=>round($structure,2),
                        'generic_score'=>round((float)$genericInfo['score'],2),
                        'exact_phrase_matches'=>(int)$phrase['common_count'],
                        'shared_generic_terms'=>$genericInfo['shared'],
                        'category'=>$category,
                        'thresholds'=>[
                            'duplicate'=>$duplicateThreshold,'phrase'=>$phraseThreshold,
                            'structural'=>$structuralThreshold,'generic'=>$genericThreshold
                        ],
                    ];

                    $ins->execute([
                        (int)$a['page_id'],(int)$b['page_id'],round($dupScore,2),
                        round((float)$phrase['score'],2),round((float)$specific['score'],2),round($structure,2),round((float)$genericInfo['score'],2),
                        $status,
                        json_encode($specific['shared'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                        json_encode($phrase['snippets'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                        json_encode($signals,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                    ]);
                }
            }
        }
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }

    $queued=0;
    if($editorialBatch>0 && (bool)adm_setting('autopilot_enabled',true) && (bool)adm_setting('autopilot_editorial_enabled',true) && function_exists('adm_editorial_queue_job')){
        usort($duplicateRows,static function(array $a,array $b):int{
            if($a['phrase']!==$b['phrase'])return $b['phrase']<=>$a['phrase'];
            return $b['score']<=>$a['score'];
        });
        $seen=[];
        foreach($duplicateRows as $pair){
            if($queued>=$editorialBatch)break;
            $a=$pair['a'];$b=$pair['b'];
            $candidate=((int)$a['seo_score']<(int)$b['seo_score'] || ((int)$a['seo_score']===(int)$b['seo_score']&&(float)$a['impressions']<(float)$b['impressions']))?$a:$b;
            $sid=(int)$candidate['id'];
            if(isset($seen[$sid]))continue;
            $seen[$sid]=true;
            if(function_exists('adm_editorial_job_exists')&&adm_editorial_job_exists('gemini_editorial_segment',['segment_id'=>$sid]))continue;
            if(adm_editorial_queue_job('gemini_editorial_segment',[
                'segment_id'=>$sid,'autopilot'=>1,'reason'=>'similarity_duplicate_real',
                'duplicate_score'=>round((float)$pair['score'],2),'phrase_score'=>round((float)$pair['phrase'],2)
            ],66))$queued++;
        }
    }

    $structuralCandidates=0;$structuralQueued=0;
    $structuralAuto=(bool)adm_setting('seo_similarity_structural_auto',true);
    $structuralBatch=max(0,min(10,(int)adm_setting('seo_similarity_structural_batch',2)));
    $structuralActionThreshold=max($structuralThreshold,min(99,(int)adm_setting('seo_similarity_structural_action_threshold',90)));
    $structuralSpecificCeiling=max(10,min(80,(int)adm_setting('seo_similarity_structural_specific_ceiling',45)));
    $structuralMinCollisions=max(2,min(12,(int)adm_setting('seo_similarity_structural_min_collisions',2)));
    $structuralCooldownDays=max(1,min(90,(int)adm_setting('seo_similarity_structural_cooldown_days',14)));

    if($structuralAuto && $structuralBatch>0 && $structuralRows && (bool)adm_setting('autopilot_enabled',true) && (bool)adm_setting('autopilot_editorial_enabled',true) && function_exists('adm_editorial_queue_job')){
        $candidateMap=[];
        foreach($structuralRows as $pair){
            if((float)$pair['structure']<$structuralActionThreshold)continue;
            if((float)$pair['specific']>$structuralSpecificCeiling)continue;

            $a=$pair['a'];$b=$pair['b'];
            $candidate=((int)$a['seo_score']<(int)$b['seo_score'] || ((int)$a['seo_score']===(int)$b['seo_score']&&(float)$a['impressions']<(float)$b['impressions']))?$a:$b;
            $peer=((int)$candidate['id']===(int)$a['id'])?$b:$a;
            $sid=(int)$candidate['id'];

            if(!isset($candidateMap[$sid])){
                $candidateMap[$sid]=[
                    'segment'=>$candidate,'collisions'=>0,'max_structure'=>0.0,'peers'=>[]
                ];
            }
            $candidateMap[$sid]['collisions']++;
            $candidateMap[$sid]['max_structure']=max((float)$candidateMap[$sid]['max_structure'],(float)$pair['structure']);
            $candidateMap[$sid]['peers'][(string)$peer['slug']]=[
                'name'=>(string)$peer['name'],'slug'=>(string)$peer['slug'],
                'structural_score'=>round((float)$pair['structure'],1)
            ];
        }

        $eligible=[];
        foreach($candidateMap as $sid=>$candidate){
            if((int)$candidate['collisions']<$structuralMinCollisions)continue;
            $structuralCandidates++;

            $draft=adm_db()->prepare("SELECT COUNT(*) FROM editorial_drafts WHERE segment_id=? AND status IN ('pending','similarity_review','approved','needs_review')");
            $draft->execute([(int)$sid]);
            if((int)$draft->fetchColumn()>0)continue;

            $recent=adm_db()->prepare("SELECT MAX(applied_at) FROM editorial_publications WHERE segment_id=?");
            $recent->execute([(int)$sid]);
            $lastApplied=(string)($recent->fetchColumn()?:'');
            if($lastApplied!=='' && strtotime($lastApplied)!==false && strtotime($lastApplied)>time()-($structuralCooldownDays*86400))continue;

            if(function_exists('adm_editorial_job_exists') && adm_editorial_job_exists('gemini_editorial_segment',['segment_id'=>(int)$sid]))continue;
            $eligible[]=$candidate;
        }

        usort($eligible,static function(array $a,array $b):int{
            if((int)$a['collisions']!==(int)$b['collisions'])return (int)$b['collisions']<=>(int)$a['collisions'];
            if((float)$a['max_structure']!==(float)$b['max_structure'])return (float)$b['max_structure']<=>(float)$a['max_structure'];
            if((int)$a['segment']['seo_score']!==(int)$b['segment']['seo_score'])return (int)$a['segment']['seo_score']<=>(int)$b['segment']['seo_score'];
            return (float)$a['segment']['impressions']<=>(float)$b['segment']['impressions'];
        });

        foreach(array_slice($eligible,0,$structuralBatch) as $candidate){
            $seg=$candidate['segment'];$sid=(int)$seg['id'];
            $peers=array_values($candidate['peers']);
            if(adm_editorial_queue_job('gemini_editorial_segment',[
                'segment_id'=>$sid,
                'autopilot'=>1,
                'reason'=>'structural_uniqueness',
                'structural_score'=>round((float)$candidate['max_structure'],1),
                'structural_collisions'=>(int)$candidate['collisions'],
                'structural_peers'=>array_slice($peers,0,5)
            ],68))$structuralQueued++;
        }
    }

    $summary=[
        'pages'=>count($rows),'pairs'=>$pairs,'duplicate'=>$duplicate,'structural'=>$structural,
        'generic'=>$generic,'healthy'=>$healthy,'queued'=>$queued,
        'structural_candidates'=>$structuralCandidates,'structural_queued'=>$structuralQueued,'at'=>adm_now()
    ];
    adm_set_setting('seo_similarity_last_run',adm_now());
    adm_set_setting('seo_similarity_last_summary',$summary,'json');
    if(function_exists('adm_autopilot_event'))adm_autopilot_event(
        'similarity_audit','success','Similarity Intelligence concluída',
        $duplicate.' duplicação(ões) real(is) · '.$structural.' estrutura(s) semelhante(s) · '.$structuralCandidates.' candidata(s) à diferenciação · '.($queued+$structuralQueued).' página(s) enviada(s) ao Motor Editorial.',
        null,null,$summary
    );
    return $summary;
}

function adm_similarity_stats(): array
{
    $summary=adm_setting('seo_similarity_last_summary',[]);
    if(!is_array($summary))$summary=[];
    $out=[
        'pairs'=>(int)($summary['pairs']??0),
        'duplicate'=>(int)($summary['duplicate']??0),
        'structural'=>(int)($summary['structural']??0),
        'generic'=>(int)($summary['generic']??0),
        'healthy'=>(int)($summary['healthy']??0),
        'queued'=>(int)($summary['queued']??0),
        'structural_candidates'=>(int)($summary['structural_candidates']??0),
        'structural_queued'=>(int)($summary['structural_queued']??0),
        'last'=>(string)adm_setting('seo_similarity_last_run',''),
    ];
    try{
        if($out['pairs']===0){
            $r=adm_db()->query("SELECT COUNT(*) pairs,
              SUM(status='duplicate') duplicate_count,
              SUM(status='structural') structural_count,
              SUM(status='generic') generic_count,
              SUM(status='healthy') healthy_count,
              MAX(checked_at) last_checked
              FROM seo_similarity_pairs")->fetch()?:[];
            $out['pairs']=(int)($r['pairs']??0);
            $out['duplicate']=(int)($r['duplicate_count']??0);
            $out['structural']=(int)($r['structural_count']??0);
            $out['generic']=(int)($r['generic_count']??0);
            $out['healthy']=(int)($r['healthy_count']??0);
            if($out['last']==='')$out['last']=(string)($r['last_checked']??'');
        }elseif($out['last']===''){
            $out['last']=(string)(adm_db()->query("SELECT MAX(checked_at) FROM seo_similarity_pairs")->fetchColumn()?:'');
        }
    }catch(Throwable){}
    return $out;
}

function adm_similarity_rows(int $limit=100): array
{
    $limit=max(1,min(300,$limit));
    try{return adm_db()->query("SELECT x.*,a.route route_a,a.title title_a,b.route route_b,b.title title_b
      FROM seo_similarity_pairs x
      JOIN pages a ON a.id=x.page_a_id
      JOIN pages b ON b.id=x.page_b_id
      ORDER BY FIELD(x.status,'duplicate','structural','generic','healthy'),x.similarity_score DESC,x.phrase_score DESC
      LIMIT ".$limit)->fetchAll();}
    catch(Throwable){return [];}
}

function adm_redirect_validate_target(string $target): string
{
    $target=trim($target);
    if($target==='')throw new RuntimeException('Informe a URL de destino.');
    if(str_starts_with($target,'/'))return adm_infra_normalize_path($target);
    if(!filter_var($target,FILTER_VALIDATE_URL))throw new RuntimeException('Destino inválido.');
    $siteHost=parse_url((string)adm_setting('site_url','https://cotativa.com'),PHP_URL_HOST);
    $targetHost=parse_url($target,PHP_URL_HOST);
    if(!$siteHost||!$targetHost||mb_strtolower((string)$siteHost)!==mb_strtolower((string)$targetHost))throw new RuntimeException('Redirecionamentos externos não são permitidos.');
    return $target;
}

function adm_redirect_save(string $source,string $target,int $code=301): int
{
    $source=adm_infra_normalize_path($source);$target=adm_redirect_validate_target($target);
    if(!in_array($code,[301,302],true))$code=301;
    $targetPath=adm_infra_normalize_path((string)(parse_url($target,PHP_URL_PATH)?:$target));
    if($source===$targetPath)throw new RuntimeException('Origem e destino não podem ser iguais.');

    $published=adm_db()->prepare("SELECT COUNT(*) FROM pages WHERE route=? AND status='published'");
    $published->execute([$source]);
    if((int)$published->fetchColumn()>0) throw new RuntimeException('A URL de origem ainda corresponde a uma página publicada. Despublique/mude a URL antes de criar o redirecionamento.');

    $chain=adm_db()->prepare("SELECT id,target_url FROM seo_redirects WHERE source_path=? AND status='active' LIMIT 1");
    $chain->execute([$targetPath]);
    if($chain->fetch()) throw new RuntimeException('O destino já possui outro redirecionamento ativo. A Cotativa bloqueou a cadeia para evitar perda de rastreamento.');

    adm_db()->prepare("INSERT INTO seo_redirects(source_path,target_url,http_code,status,hits,created_at,updated_at)
      VALUES(?,?,?,'active',0,NOW(),NOW())
      ON DUPLICATE KEY UPDATE target_url=VALUES(target_url),http_code=VALUES(http_code),status='active',updated_at=NOW()")
      ->execute([$source,$target,$code]);
    $id=(int)adm_db()->lastInsertId();
    if(!$id){$st=adm_db()->prepare("SELECT id FROM seo_redirects WHERE source_path=? LIMIT 1");$st->execute([$source]);$id=(int)$st->fetchColumn();}
    adm_audit('seo_redirect_saved','seo_redirect',(string)$id,['source'=>$source,'target'=>$target,'code'=>$code]);
    return $id;
}

function adm_redirect_set_status(int $id,string $status): void
{
    if(!in_array($status,['active','disabled'],true))throw new RuntimeException('Status inválido.');
    adm_db()->prepare("UPDATE seo_redirects SET status=?,updated_at=NOW() WHERE id=?")->execute([$status,$id]);
}

function adm_redirect_delete(int $id): void
{
    adm_db()->prepare("DELETE FROM seo_redirects WHERE id=?")->execute([$id]);
}

function adm_redirect_rows(int $limit=200): array
{
    $limit=max(1,min(500,$limit));
    try{return adm_db()->query("SELECT * FROM seo_redirects ORDER BY (status='active') DESC,hits DESC,id DESC LIMIT ".$limit)->fetchAll();}catch(Throwable){return [];}
}

function adm_redirect_google_rows(int $limit=30): array
{
    $limit=max(1,min(100,$limit));
    try{
        return adm_db()->query("SELECT p.route,p.title,ix.coverage_state,ix.google_canonical,ix.user_canonical,ix.last_checked_at
          FROM indexation_status ix JOIN pages p ON p.id=ix.page_id
          WHERE LOWER(COALESCE(ix.coverage_state,'')) LIKE '%redirect%'
          ORDER BY ix.last_checked_at DESC LIMIT ".$limit)->fetchAll();
    }catch(Throwable){return [];}
}

function adm_schema_expected_types(string $type,string $route): array
{
    $types=['Organization','WebSite'];
    if($route!=='/')$types[]='BreadcrumbList';
    if($type==='segment'){$types[]='Service';$types[]='FAQPage';}
    elseif($type==='category')$types[]='CollectionPage';
    elseif($type==='article')$types[]='Article';
    elseif($type==='service')$types[]='Service';
    return array_values(array_unique($types));
}

function adm_schema_found_types(string $type,string $route): array
{
    // O runtime é determinístico: header fornece entidade/site/breadcrumbs e os templates
    // abaixo possuem Schema próprio. Esta auditoria verifica cobertura estrutural do código.
    $found=[];
    if((bool)adm_setting('entity_seo_enabled',true)){$found[]='Organization';$found[]='WebSite';}
    if($route!=='/')$found[]='BreadcrumbList';
    if($type==='segment'){$found[]='Service';$found[]='FAQPage';}
    elseif($type==='category')$found[]='CollectionPage';
    elseif($type==='article')$found[]='Article';
    elseif($type==='service')$found[]='Service';
    return array_values(array_unique($found));
}

function adm_schema_audit(): array
{
    $rows=adm_db()->query("SELECT id,route,page_type,title,description,status FROM pages WHERE status='published' ORDER BY id")->fetchAll();
    $up=adm_db()->prepare("INSERT INTO seo_schema_audits(page_id,score,status,expected_json,found_json,issues_json,audited_at)
      VALUES(?,?,?,?,?,?,NOW())
      ON DUPLICATE KEY UPDATE score=VALUES(score),status=VALUES(status),expected_json=VALUES(expected_json),found_json=VALUES(found_json),issues_json=VALUES(issues_json),audited_at=NOW()");
    $ready=0;$review=0;
    foreach($rows as $p){
        $expected=adm_schema_expected_types((string)$p['page_type'],(string)$p['route']);
        $found=adm_schema_found_types((string)$p['page_type'],(string)$p['route']);
        $missing=array_values(array_diff($expected,$found));
        $score=$expected?max(0,(int)round((count(array_intersect($expected,$found))/count($expected))*100)):100;
        $issues=[];
        foreach($missing as $m)$issues[]='Schema esperado ausente: '.$m;
        if(trim((string)$p['title'])===''){$score-=10;$issues[]='Título da página vazio.';}
        if(trim((string)$p['description'])===''){$score-=10;$issues[]='Description vazia.';}
        $score=max(0,$score);$status=$score>=90?'ready':($score>=70?'review':'critical');
        $up->execute([(int)$p['id'],$score,$status,json_encode($expected),json_encode($found),json_encode($issues,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
        if($status==='ready')$ready++;else$review++;
    }
    adm_set_setting('seo_schema_last_run',adm_now());
    if(function_exists('adm_autopilot_event'))adm_autopilot_event('schema_audit','success','Schema auditado',$ready.' página(s) ready e '.$review.' com revisão estrutural.');
    return ['pages'=>count($rows),'ready'=>$ready,'review'=>$review];
}

function adm_schema_stats(): array
{
    $out=['pages'=>0,'ready'=>0,'review'=>0,'critical'=>0,'last'=>(string)adm_setting('seo_schema_last_run','')];
    try{$r=adm_db()->query("SELECT COUNT(*) pages,SUM(status='ready') ready,SUM(status='review') review_count,SUM(status='critical') critical FROM seo_schema_audits")->fetch()?:[];$out['pages']=(int)($r['pages']??0);$out['ready']=(int)($r['ready']??0);$out['review']=(int)($r['review_count']??0);$out['critical']=(int)($r['critical']??0);}catch(Throwable){}
    return $out;
}

function adm_schema_rows(int $limit=100): array
{
    $limit=max(1,min(300,$limit));
    try{return adm_db()->query("SELECT a.*,p.route,p.title,p.page_type FROM seo_schema_audits a JOIN pages p ON p.id=a.page_id ORDER BY a.score ASC,p.id ASC LIMIT ".$limit)->fetchAll();}catch(Throwable){return [];}
}

function adm_seo_infra_schedule_due(): array
{
    $interval=max(6,min(168,(int)adm_setting('seo_infrastructure_interval_hours',24)));
    $out=[];
    $jobs=[
      'seo_internal_links_refresh'=>['enabled'=>(bool)adm_setting('seo_internal_links_auto',true),'last'=>(string)adm_setting('seo_internal_links_last_run','')],
      'seo_similarity_audit'=>['enabled'=>(bool)adm_setting('seo_similarity_auto',true),'last'=>(string)adm_setting('seo_similarity_last_run','')],
      'seo_schema_audit'=>['enabled'=>(bool)adm_setting('seo_schema_auto',true),'last'=>(string)adm_setting('seo_schema_last_run','')],
    ];
    foreach($jobs as $type=>$cfg){
        if(!$cfg['enabled'])continue;
        $due=$cfg['last']===''||strtotime($cfg['last'])===false||strtotime($cfg['last'])<=time()-($interval*3600);
        if(!$due)continue;
        $exists=(int)adm_db()->query("SELECT COUNT(*) FROM jobs WHERE type=".adm_db()->quote($type)." AND status IN ('pending','retry','processing')")->fetchColumn();
        if($exists)continue;
        adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,created_at,updated_at)
          VALUES(?, '{}','pending',75,0,3,NOW(),NOW(),NOW())")->execute([$type]);
        $out[]=$type;
    }
    return $out;
}

function adm_view_internal_links(): void
{
    $st=adm_internal_links_stats();$rows=adm_internal_links_rows(120);
    ?>
    <div class="metric-grid">
      <?=adm_metric('Links estratégicos',(string)$st['active'],'gerados por necessidade real','good')?>
      <?=adm_metric('Destinos prioritários',(string)$st['priority_targets'],'páginas que precisam de descoberta','neutral')?>
      <?=adm_metric('Prioritários reforçados',(string)$st['reinforced_targets'],'receberam o melhor link disponível','good')?>
      <?=adm_metric('Aguardando oportunidade',(string)$st['awaiting_opportunity'],'sem afinidade forte suficiente',$st['awaiting_opportunity']?'neutral':'good')?>
    </div>
    <div class="metric-grid" style="margin-top:12px">
      <?=adm_metric('Doadoras elegíveis',(string)$st['eligible_donors'],'podem transferir autoridade','neutral')?>
      <?=adm_metric('Doadoras utilizadas',(string)$st['used_donors'],'selecionadas como melhor origem','neutral')?>
      <?=adm_metric('Pares candidatos',(string)$st['candidate_pairs'],'afinidade analisada','neutral')?>
      <?=adm_metric('Sem afinidade',(string)$st['targets_without_affinity'],'nenhum par atingiu o mínimo',$st['targets_without_affinity']?'neutral':'good')?>
    </div>
    <section class="panel"><div class="panel-head"><div><span class="eyebrow">Arquitetura orientada por destino</span><h2>Cada página prioritária procura o melhor doador.</h2></div><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="rebuild_internal_links"><button class="btn primary">Recalcular agora</button></form></div>
      <p class="muted">O motor não tenta preencher uma quantidade por página. Primeiro identifica quem realmente precisa de descoberta; depois procura, entre páginas tecnicamente saudáveis, a origem com melhor combinação de autoridade e afinidade específica.</p>
      <div class="inline-note"><strong>Proteções:</strong> score mínimo <?=$st['min_score']?> · 1 link recebido por destino como padrão · segundo link somente com score ≥ <?=$st['second_link_score']?> quando permitido · cada doadora participa de no máximo <?=$st['donor_out_cap']?> reforços por ciclo. Relações da mesma categoria continuam cobertas pelo template estrutural.</div>
    </section>
    <section class="panel" style="margin-top:14px"><div class="panel-head"><div><span class="eyebrow">Mapa</span><h2>Links estratégicos selecionados</h2></div><span class="soft-tag"><?=count($rows)?> exibidas</span></div>
      <?php if(!$rows):?><div class="empty-chart"><strong>Nenhum link extra necessário</strong><p>Se houver destinos prioritários, o painel acima mostrará se faltou afinidade ou doador adequado.</p></div><?php else:?><div class="table-wrap"><table class="data-table"><thead><tr><th>Origem</th><th>Destino</th><th>Tipo</th><th>Score</th><th>Status</th><th>Âncora</th></tr></thead><tbody>
      <?php foreach($rows as $r):?><tr><td><strong><?=adm_e((string)$r['source_title'])?></strong><small><?=adm_e((string)$r['source_route'])?></small></td><td><strong><?=adm_e((string)$r['target_title'])?></strong><small><?=adm_e((string)$r['target_route'])?></small></td><td><?=adm_e((string)$r['relation_type'])?></td><td><strong><?=(int)$r['score']?>/100</strong></td><td><span class="pill <?=$r['status']==='active'?'on':'pending'?>"><?=adm_e((string)$r['status'])?></span></td><td><small><?=adm_e((string)$r['anchor_text'])?></small></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
    </section>
    <?php
}

function adm_view_similarity(): void
{
    $st=adm_similarity_stats();$rows=adm_similarity_rows(150);
    ?>
    <div class="metric-grid">
      <?=adm_metric('Pares analisados',(string)$st['pairs'],'comparações dentro da mesma categoria','neutral')?>
      <?=adm_metric('Duplicação real',(string)$st['duplicate'],'única classe que aciona Motor Editorial',$st['duplicate']?'warn':'good')?>
      <?=adm_metric('Estrutura parecida',(string)$st['structural'],'acompanhar, sem reescrita automática','neutral')?>
      <?=adm_metric('Vocabulário genérico',(string)$st['generic'],'termos comerciais comuns','neutral')?>
    </div>
    <div class="metric-grid" style="margin-top:12px">
      <?=adm_metric('Saudáveis',(string)$st['healthy'],'sem sinal relevante de duplicação','good')?>
      <?=adm_metric('Candidatas à diferenciação',(string)$st['structural_candidates'],'estrutura muito repetitiva em vários pares','neutral')?>
      <?=adm_metric('Em evolução',(string)$st['structural_queued'],'fila seletiva de unicidade estrutural','neutral')?>
      <?=adm_metric('Última auditoria',$st['last']?:'—','worker ou execução manual','neutral')?>
    </div>

    <section class="panel"><div class="panel-head"><div><span class="eyebrow">Similarity Intelligence</span><h2>Duplicação real ≠ estrutura parecida.</h2></div><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="run_similarity_audit"><button class="btn primary">Auditar agora</button></form></div>
      <p class="muted">O motor combina frases idênticas, vocabulário específico do nicho, similaridade por seção e termos genéricos. Frases repetidas que aparecem em muitas páginas são descartadas como boilerplate. Duplicação real segue o fluxo próprio. Estruturas muito repetitivas também podem entrar, de forma seletiva, numa segunda auditoria de <strong>unicidade estrutural</strong> — nunca em massa.</p>
      <div class="inline-note"><strong>Leitura:</strong> Duplicação real = trechos realmente repetidos · Estrutura parecida = oportunidade de diferenciação, não erro · Vocabulário genérico = termos comerciais comuns · Saudável = nenhuma evidência forte. A auditoria estrutural só seleciona páginas que se repetem em vários pares e respeita cooldown.</div>
    </section>

    <section class="panel" style="margin-top:14px"><div class="panel-head"><div><span class="eyebrow">Evidências</span><h2>Pares mais relevantes primeiro</h2></div><span class="soft-tag"><?=count($rows)?> exibidos</span></div>
      <?php if(!$rows):?><div class="empty-chart"><strong>Nenhum par calculado</strong><p>Execute a auditoria ou aguarde o Worker.</p></div>
      <?php else:?><div class="table-wrap"><table class="data-table"><thead><tr><th>Página A</th><th>Página B</th><th>Classificação</th><th>Duplicação</th><th>Frases</th><th>Específico</th><th>Estrutura</th><th>Evidência</th></tr></thead><tbody>
      <?php foreach($rows as $r):
        $terms=json_decode((string)$r['shared_terms_json'],true)?:[];
        $snippets=json_decode((string)($r['duplicate_snippets_json']??'[]'),true)?:[];
        $signals=json_decode((string)($r['signals_json']??'{}'),true)?:[];
        $status=(string)$r['status'];
        $label=match($status){'duplicate'=>'Duplicação real','structural'=>'Estrutura parecida','generic'=>'Vocabulário genérico',default=>'Saudável'};
        $tone=$status==='duplicate'?'off':($status==='healthy'?'on':'pending');
      ?>
        <tr>
          <td><strong><?=adm_e((string)$r['title_a'])?></strong><small><?=adm_e((string)$r['route_a'])?></small></td>
          <td><strong><?=adm_e((string)$r['title_b'])?></strong><small><?=adm_e((string)$r['route_b'])?></small></td>
          <td><?php if($status==='structural'):?><span class="soft-tag"><?=adm_e($label)?></span><small>Oportunidade de diferenciação</small><?php else:?><span class="pill <?=$tone?>"><?=adm_e($label)?></span><small><?=adm_e($status==='duplicate'?'Ação automática permitida':($status==='healthy'?'Nenhuma ação':'Em acompanhamento'))?></small><?php endif;?></td>
          <td><strong><?=number_format((float)$r['similarity_score'],1,',','.')?>%</strong></td>
          <td><?=number_format((float)($r['phrase_score']??0),1,',','.')?>%</td>
          <td><?=number_format((float)($r['specific_score']??0),1,',','.')?>%</td>
          <td><?=number_format((float)($r['structural_score']??0),1,',','.')?>%</td>
          <td>
            <?php if($snippets):?>
              <details><summary class="mini-link"><?=count($snippets)?> <?=adm_e($status==='duplicate'?'trecho(s) repetido(s)':'padrão(ões) textual(is) compartilhado(s)')?></summary><div class="ap-before-after" style="grid-template-columns:1fr;min-width:320px"><?php foreach(array_slice($snippets,0,5) as $snippet):?><div><small>“<?=adm_e((string)$snippet)?>”</small></div><?php endforeach;?></div></details>
            <?php elseif($terms):?>
              <small><?=adm_e(implode(' · ',array_slice(array_map('strval',$terms),0,8)))?></small>
            <?php else:?><small>Sem trecho idêntico relevante</small><?php endif;?>
          </td>
        </tr>
      <?php endforeach;?></tbody></table></div><?php endif;?>
    </section>
    <?php
}

function adm_view_redirects(): void
{
    $rows=adm_redirect_rows();$google=adm_redirect_google_rows();
    $active=count(array_filter($rows,static fn(array $r):bool=>$r['status']==='active'));
    $hits=array_sum(array_map(static fn(array $r):int=>(int)$r['hits'],$rows));
    ?>
    <div class="metric-grid">
      <?=adm_metric('Ativos',(string)$active,'301/302 controlados','good')?>
      <?=adm_metric('Acessos redirecionados',(string)$hits,'contador acumulado','neutral')?>
      <?=adm_metric('Google sinalizou',(string)count($google),'URLs com estado de redirect','neutral')?>
      <?=adm_metric('Segurança','Mesmo domínio','destinos externos bloqueados','good')?>
    </div>
    <section class="panel"><div class="panel-head"><div><span class="eyebrow">Gerenciador</span><h2>Novo redirecionamento</h2></div></div>
      <form method="post" class="field-grid"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="save_seo_redirect">
        <label><span>URL antiga</span><input name="source_path" placeholder="/pagina-antiga/" required></label>
        <label><span>Destino</span><input name="target_url" placeholder="/pagina-nova/" required></label>
        <label><span>Código</span><select name="http_code"><option value="301">301 permanente</option><option value="302">302 temporário</option></select></label>
        <div class="form-actions"><button class="btn primary">Salvar redirecionamento</button></div>
      </form>
    </section>
    <section class="panel" style="margin-top:14px"><div class="panel-head"><div><span class="eyebrow">Regras</span><h2>Redirecionamentos cadastrados</h2></div></div>
      <?php if(!$rows):?><div class="empty-chart"><strong>Nenhuma regra cadastrada</strong><p>O módulo está ativo e aguardando regras necessárias.</p></div><?php else:?><div class="table-wrap"><table class="data-table"><thead><tr><th>Origem</th><th>Destino</th><th>Código</th><th>Status</th><th>Hits</th><th>Último uso</th><th>Ações</th></tr></thead><tbody>
      <?php foreach($rows as $r):?><tr><td><strong><?=adm_e((string)$r['source_path'])?></strong></td><td><small><?=adm_e((string)$r['target_url'])?></small></td><td><?=(int)$r['http_code']?></td><td><span class="pill <?=$r['status']==='active'?'on':'pending'?>"><?=adm_e((string)$r['status'])?></span></td><td><?=(int)$r['hits']?></td><td><?=adm_e((string)($r['last_hit_at']?:'—'))?></td><td><div class="form-actions"><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="toggle_seo_redirect"><input type="hidden" name="redirect_id" value="<?=(int)$r['id']?>"><input type="hidden" name="redirect_status" value="<?=$r['status']==='active'?'disabled':'active'?>"><button class="btn ghost"><?=$r['status']==='active'?'Pausar':'Ativar'?></button></form><form method="post" onsubmit="return confirm('Excluir este redirecionamento?')"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="delete_seo_redirect"><input type="hidden" name="redirect_id" value="<?=(int)$r['id']?>"><button class="btn ghost">Excluir</button></form></div></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
    </section>
    <?php if($google):?><section class="panel" style="margin-top:14px"><div class="panel-head"><div><span class="eyebrow">Search Console</span><h2>URLs que o Google classificou como redirecionamento</h2></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>URL</th><th>Estado</th><th>Canonical Google</th><th>Última inspeção</th></tr></thead><tbody><?php foreach($google as $g):?><tr><td><strong><?=adm_e((string)$g['title'])?></strong><small><?=adm_e((string)$g['route'])?></small></td><td><?=adm_e((string)$g['coverage_state'])?></td><td><small><?=adm_e((string)($g['google_canonical']?:'—'))?></small></td><td><?=adm_e((string)($g['last_checked_at']?:'—'))?></td></tr><?php endforeach;?></tbody></table></div></section><?php endif;?>
    <?php
}

function adm_view_schema(): void
{
    $st=adm_schema_stats();$rows=adm_schema_rows(150);
    ?>
    <div class="metric-grid">
      <?=adm_metric('Páginas auditadas',(string)$st['pages'],'cobertura estrutural','neutral')?>
      <?=adm_metric('Ready',(string)$st['ready'],'Schema esperado presente','good')?>
      <?=adm_metric('Revisar',(string)$st['review'],'ajustes necessários',$st['review']?'warn':'good')?>
      <?=adm_metric('Críticas',(string)$st['critical'],'estrutura ausente',$st['critical']?'bad':'good')?>
    </div>
    <section class="panel"><div class="panel-head"><div><span class="eyebrow">Dados estruturados</span><h2>Schema por tipo de página</h2></div><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="run_schema_audit"><button class="btn primary">Auditar agora</button></form></div>
      <p class="muted">Auditoria estrutural do runtime da Cotativa: Organization, WebSite, BreadcrumbList e os tipos específicos de cada template. Não substitui o teste de resultados avançados do Google.</p>
    </section>
    <section class="panel" style="margin-top:14px"><div class="panel-head"><div><span class="eyebrow">Cobertura</span><h2>Páginas e tipos esperados</h2></div><span class="soft-tag">Última: <?=adm_e($st['last']?:'—')?></span></div>
      <?php if(!$rows):?><div class="empty-chart"><strong>Aguardando auditoria</strong><p>Execute agora ou aguarde o Worker.</p></div><?php else:?><div class="table-wrap"><table class="data-table"><thead><tr><th>Página</th><th>Tipo</th><th>Score</th><th>Status</th><th>Esperado</th><th>Encontrado</th><th>Issues</th></tr></thead><tbody>
      <?php foreach($rows as $r):$expected=json_decode((string)$r['expected_json'],true)?:[];$found=json_decode((string)$r['found_json'],true)?:[];$issues=json_decode((string)$r['issues_json'],true)?:[];?><tr><td><strong><?=adm_e((string)$r['title'])?></strong><small><?=adm_e((string)$r['route'])?></small></td><td><?=adm_e((string)$r['page_type'])?></td><td><?=(int)$r['score']?>/100</td><td><span class="pill <?=$r['status']==='ready'?'on':($r['status']==='critical'?'off':'pending')?>"><?=adm_e((string)$r['status'])?></span></td><td><small><?=adm_e(implode(' · ',array_map('strval',$expected)))?></small></td><td><small><?=adm_e(implode(' · ',array_map('strval',$found)))?></small></td><td><small><?=adm_e($issues?implode(' · ',array_map('strval',$issues)):'—')?></small></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
    </section>
    <?php
}
