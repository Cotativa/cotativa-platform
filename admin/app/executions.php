<?php

declare(strict_types=1);

/**
 * Cotativa Execution Center / Flight Recorder.
 *
 * Observability layer built on top of the existing jobs + job_runs engine.
 * It does not create a second queue and does not duplicate the Worker.
 */

function adm_execution_period_hours(int $hours): int
{
    return in_array($hours,[1,6,24,72,168,720],true)?$hours:24;
}

function adm_execution_column_exists(string $table,string $column): bool
{
    try{
        $st=adm_db()->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
        $st->execute([$table,$column]);
        return (int)$st->fetchColumn()>0;
    }catch(Throwable){return false;}
}

function adm_execution_status_label(string $status): string
{
    return match($status){
        'done'=>'Concluído',
        'failed'=>'Falhou',
        'running'=>'Executando',
        default=>ucfirst($status?:'desconhecido'),
    };
}

function adm_execution_module_label(string $type): string
{
    if(function_exists('adm_operation_label')){
        $label=trim((string)adm_operation_label($type));
        if($label!=='' && $label!==$type) return $label;
    }
    if(function_exists('adm_autopilot_job_type_label')){
        $label=trim((string)adm_autopilot_job_type_label($type));
        if($label!=='' && $label!==$type) return $label;
    }

    return match(true){
        str_starts_with($type,'radar_video')=>'DNA Video Factory',
        str_starts_with($type,'radar_image')=>'Radar Imagens',
        str_starts_with($type,'radar_')=>'Radar Editorial',
        str_starts_with($type,'social_image')=>'Social Image Studio',
        $type==='social_publish'=>'Publicação Social',
        str_starts_with($type,'social_')=>'Social Studio',
        str_starts_with($type,'search_console')=>'Search Console',
        str_starts_with($type,'seo_')=>'SEO',
        str_starts_with($type,'gemini_')=>'IA / Gemini',
        str_starts_with($type,'autopilot_')=>'SEO Autopilot',
        default=>ucwords(str_replace('_',' ',$type)),
    };
}

function adm_execution_group(string $type): string
{
    return match(true){
        str_starts_with($type,'social_')=>'Social',
        str_starts_with($type,'radar_video')=>'Vídeo',
        str_starts_with($type,'radar_image')=>'Imagem',
        str_starts_with($type,'radar_')=>'Radar',
        str_starts_with($type,'seo_'),str_starts_with($type,'autopilot_')=>'SEO',
        str_starts_with($type,'search_console'),str_starts_with($type,'url_inspection')=>'Google',
        str_starts_with($type,'gemini_')=>'IA',
        default=>'Sistema',
    };
}

function adm_execution_duration_label(?int $seconds): string
{
    if($seconds===null) return 'em andamento';
    if($seconds<1) return '<1s';
    if($seconds<60) return $seconds.'s';
    $m=intdiv($seconds,60);$s=$seconds%60;
    if($m<60) return $m.'m'.($s>0?' '.$s.'s':'');
    $h=intdiv($m,60);$m=$m%60;
    return $h.'h'.($m>0?' '.$m.'m':'');
}

function adm_execution_root_cause(string $message): array
{
    $m=trim($message);
    if($m==='') return ['key'=>'none','label'=>'Sem mensagem','tone'=>'neutral'];

    $tests=[
        ['gemini_overloaded','Gemini · alta demanda (Auto-Recovery)','/(gemini|modelo|model).*(high demand|spikes in demand|model is overloaded|temporarily overloaded)/iu'],
        ['gemini_unavailable','Gemini · serviço temporariamente indisponível','/(gemini|modelo|model).*(service unavailable|temporarily unavailable|\\b503\\b)/iu'],
        ['youtube_oauth','YouTube · OAuth / conexão','/youtube.*(oauth|token|refresh|conect|autoriza)|refresh_token|google não retornou token/iu'],
        ['youtube_upload','YouTube · upload/API','/youtube.*(upload|sessão|arquivo|vídeo|api)|upload.*youtube/iu'],
        ['meta','Meta · Instagram/Facebook','/(instagram|facebook|meta graph|graph api|canal meta)/iu'],
        ['quota','Quota / limite FREE','/(quota|cota gratuita|free tier|resource[_ ]?exhausted|rate limit|http\s*429|\b429\b|limite diário|trava zero-custo|zero-cost|zero-custo|internal_daily_cap|atingida hoje|\b\d+\/\d+\b)/iu'],
        ['semantic','Semantic Image Gate','/(semantic image gate|semantic_pending|validação semântica)/iu'],
        ['timeout','Timeout / rede','/(timeout|timed out|0 bytes received|network|rede|connection reset|could not resolve)/iu'],
        ['metadata','Metadados / unicidade','/(metadata|metadado|uniqueness|description|title bloqueado)/iu'],
        ['renderer','Render / mídia','/(ffmpeg|hyperframes|revideo|render|mp4|mídia.*inválid|media.*invalid)/iu'],
        ['worker','Worker / lock','/(worker|lock órfão|cron|stale)/iu'],
        ['router','AI Router / provider','/(fallback do roteador|router|roteador|provider|modelo indisponível)/iu'],
    ];
    foreach($tests as [$key,$label,$regex]){
        if(preg_match($regex,$m)) return ['key'=>$key,'label'=>$label,'tone'=>$key==='quota'||$key==='timeout'?'warn':'bad'];
    }
    return ['key'=>'other','label'=>'Outros erros','tone'=>'bad'];
}

function adm_execution_redact(mixed $value,int $depth=0): mixed
{
    if($depth>6) return '[profundidade limitada]';
    if(!is_array($value)) return $value;
    $out=[];
    foreach($value as $k=>$v){
        $key=(string)$k;
        if(preg_match('/token|secret|password|passwd|api[_-]?key|authorization|credential|cookie|session/iu',$key)){
            $out[$key]='*** protegido ***';
            continue;
        }
        $out[$key]=adm_execution_redact($v,$depth+1);
    }
    return $out;
}

function adm_execution_payload(array $row): array
{
    $p=json_decode((string)($row['payload_json']??'{}'),true);
    return is_array($p)?$p:[];
}

function adm_execution_subject(array $row): string
{
    $p=adm_execution_payload($row);
    $slug=trim((string)($p['slug']??$p['source_ref']??''));
    $postId=(int)($p['post_id']??0);
    $pageId=(int)($p['page_id']??0);
    $segmentId=(int)($p['segment_id']??0);

    try{
        if($postId>0 && adm_table_exists('social_posts')){
            $st=adm_db()->prepare("SELECT title,source_ref FROM social_posts WHERE id=? LIMIT 1");
            $st->execute([$postId]);$r=$st->fetch();
            if($r){
                $title=trim((string)($r['title']??''));
                $ref=trim((string)($r['source_ref']??''));
                return $title!==''?$title:($ref!==''?$ref:'Post social #'.$postId);
            }
        }
        if($slug!=='' && adm_table_exists('articles')){
            $st=adm_db()->prepare("SELECT title FROM articles WHERE slug=? LIMIT 1");
            $st->execute([$slug]);$v=$st->fetchColumn();
            if($v!==false && trim((string)$v)!=='') return trim((string)$v);
        }
        if($pageId>0 && adm_table_exists('pages')){
            $st=adm_db()->prepare("SELECT COALESCE(NULLIF(title,''),route) FROM pages WHERE id=? LIMIT 1");
            $st->execute([$pageId]);$v=$st->fetchColumn();
            if($v!==false) return (string)$v;
        }
        if($segmentId>0 && adm_table_exists('segments')){
            $st=adm_db()->prepare("SELECT name FROM segments WHERE id=? LIMIT 1");
            $st->execute([$segmentId]);$v=$st->fetchColumn();
            if($v!==false) return (string)$v;
        }
    }catch(Throwable){}

    foreach(['topic','title','route','url','source_url'] as $key){
        $v=trim((string)($p[$key]??''));
        if($v!=='') return $v;
    }
    if($slug!=='') return $slug;
    if($postId>0) return 'Post social #'.$postId;
    return '';
}

function adm_execution_social_pipeline(int $postId): array
{
    if($postId<=0 || !adm_table_exists('social_posts')) return [];
    try{
        $st=adm_db()->prepare("SELECT media_type,channels_json,status FROM social_posts WHERE id=? LIMIT 1");
        $st->execute([$postId]);$post=$st->fetch();
        if(!$post) return [];

        $channels=json_decode((string)($post['channels_json']??'[]'),true);
        if(!is_array($channels))$channels=[];
        $pub=[];
        if(adm_table_exists('social_publications')){
            $s=adm_db()->prepare("SELECT channel,status,last_error,remote_permalink FROM social_publications WHERE post_id=?");
            $s->execute([$postId]);
            foreach($s->fetchAll()?:[] as $r)$pub[(string)$r['channel']]=$r;
        }

        $steps=[[
            'key'=>'media',
            'label'=>in_array((string)$post['media_type'],['reel','video'],true)?'Vídeo':'Imagem Social',
            'status'=>'done',
            'detail'=>'Mídia preparada',
        ]];
        foreach(array_values(array_unique(array_intersect(['instagram','facebook','youtube'],$channels))) as $ch){
            $r=$pub[$ch]??[];
            $stt=(string)($r['status']??'pending');
            $steps[]=[
                'key'=>$ch,
                'label'=>match($ch){'instagram'=>'Instagram','facebook'=>'Facebook','youtube'=>'YouTube',default=>$ch},
                'status'=>$stt==='published'?'done':($stt==='failed'?'failed':'pending'),
                'detail'=>$stt==='published'?'Publicado':trim((string)($r['last_error']??'')),
                'url'=>trim((string)($r['remote_permalink']??'')),
            ];
        }
        return $steps;
    }catch(Throwable){return [];}
}

function adm_execution_pipeline(array $row): array
{
    $type=(string)($row['type']??'');
    $status=(string)($row['status']??'');
    $final=$status==='done'?'done':($status==='failed'?'failed':'running');
    $p=adm_execution_payload($row);

    if($type==='social_publish'){
        $social=adm_execution_social_pipeline((int)($p['post_id']??0));
        if($social) return $social;
    }

    if(str_starts_with($type,'radar_video')){
        return [
            ['key'=>'dna','label'=>'DNA / Conteúdo','status'=>'done','detail'=>'Fonte pronta'],
            ['key'=>'video','label'=>'Vídeo','status'=>$final,'detail'=>$status==='done'?'MP4 concluído':'Video Factory'],
            ['key'=>'library','label'=>'Biblioteca','status'=>$status==='done'?'done':'pending','detail'=>'Biblioteca Social'],
        ];
    }
    if(str_starts_with($type,'radar_image')){
        return [
            ['key'=>'content','label'=>'Conteúdo','status'=>'done','detail'=>'Artigo pronto'],
            ['key'=>'image','label'=>'Imagem editorial','status'=>$final,'detail'=>'Capa / imagens'],
        ];
    }
    if(str_starts_with($type,'social_image')){
        return [
            ['key'=>'source','label'=>'DNA / Fonte','status'=>'done','detail'=>'Briefing pronto'],
            ['key'=>'image','label'=>'Imagem Social','status'=>$final,'detail'=>'Peça social'],
            ['key'=>'library','label'=>'Biblioteca','status'=>$status==='done'?'done':'pending','detail'=>'Ativo social'],
        ];
    }

    return [[
        'key'=>$type,
        'label'=>adm_execution_module_label($type),
        'status'=>$final,
        'detail'=>adm_execution_status_label($status),
    ]];
}

function adm_execution_filters_from_request(): array
{
    $hours=adm_execution_period_hours((int)($_GET['period']??24));
    $status=trim((string)($_GET['run_status']??''));
    if(!in_array($status,['','done','failed','running'],true))$status='';
    $type=trim((string)($_GET['run_type']??''));
    $type=preg_replace('/[^a-zA-Z0-9_.:-]/','',$type)?:'';
    $q=mb_substr(trim((string)($_GET['run_q']??'')),0,120);
    return ['hours'=>$hours,'status'=>$status,'type'=>$type,'q'=>$q];
}

function adm_execution_image_router_health(): array
{
    $labels=[
        'cloudflare'=>'Cloudflare FLUX',
        'pollinations'=>'Pollinations',
        'huggingface'=>'Hugging Face',
        'aihorde'=>'AI Horde',
    ];
    $out=[];
    try{
        $cap=function_exists('adm_radar_image_engine_capacity')?adm_radar_image_engine_capacity():[];
        $states=is_array($cap['providers']??null)?$cap['providers']:[];
        foreach($labels as $provider=>$label){
            $s=is_array($states[$provider]??null)?$states[$provider]:[];
            $out[$provider]=[
                'provider'=>$provider,
                'label'=>$label,
                'ready'=>!empty($s['ready']),
                'connected'=>!empty($s['connected']),
                'enabled'=>!empty($s['enabled']),
                'reason'=>(string)($s['reason']??'unknown'),
                'daily_used'=>(int)($s['daily_used']??0),
                'daily_cap'=>(int)($s['daily_cap']??0),
                'cooldown_until'=>(string)($s['cooldown']['until']??''),
                'cooldown_reason'=>(string)($s['cooldown']['reason']??''),
                'legacy'=>$provider==='aihorde',
            ];
        }
    }catch(Throwable $e){
        $out['error']=['label'=>'Image Router','ready'=>false,'reason'=>$e->getMessage()];
    }
    return $out;
}

function adm_execution_social_channel_health(): array
{
    $workspaceId=0;
    try{
        if(adm_table_exists('social_workspaces')){
            $st=adm_db()->query("SELECT id FROM social_workspaces WHERE slug='cotativa' AND active=1 ORDER BY id LIMIT 1");
            $workspaceId=(int)($st->fetchColumn()?:0);
        }
    }catch(Throwable){}

    $out=[
        'workspace_id'=>$workspaceId,
        'instagram'=>['status'=>'unknown','ready'=>false,'name'=>'Instagram','detail'=>'Workspace não encontrado.','last_published'=>'','last_error'=>''],
        'facebook'=>['status'=>'unknown','ready'=>false,'name'=>'Facebook','detail'=>'Workspace não encontrado.','last_published'=>'','last_error'=>''],
        'youtube'=>['status'=>'unknown','ready'=>false,'name'=>'YouTube','detail'=>'Workspace não encontrado.','last_published'=>'','last_error'=>'','candidates'=>0,'gate_status'=>'','gate_checked_at'=>''],
    ];
    if($workspaceId<=0) return $out;

    foreach(['instagram','facebook'] as $platform){
        try{
            $channel=function_exists('adm_social_selected_channel')?adm_social_selected_channel($workspaceId,$platform):null;
            $token=$channel?trim((string)($channel['access_token']??'')):'';
            $ready=(bool)$channel && $token!=='';
            $out[$platform]['ready']=$ready;
            $out[$platform]['status']=$ready?'ready':($channel?'token_missing':'channel_missing');
            if($channel){
                $username=trim((string)($channel['username']??''));
                $out[$platform]['name']=$username!==''?'@'.ltrim($username,'@'):(string)($channel['name']??ucfirst($platform));
            }else{
                $out[$platform]['name']=ucfirst($platform);
            }
            $out[$platform]['detail']=$ready?'Canal selecionado e token disponível.':($channel?'Canal selecionado sem token disponível.':'Nenhum canal selecionado.');
        }catch(Throwable $e){
            $out[$platform]['status']='error';
            $out[$platform]['detail']=$e->getMessage();
        }
    }

    try{
        $readiness=function_exists('adm_radar_video_youtube_readiness')
            ?adm_radar_video_youtube_readiness($workspaceId)
            :['ready'=>false,'status'=>'module_missing','reason'=>'Diagnóstico do YouTube indisponível.'];
        $out['youtube']['ready']=!empty($readiness['ready']);
        $out['youtube']['status']=(string)($readiness['status']??'unknown');
        $out['youtube']['detail']=(string)($readiness['reason']??'');
        if(!empty($readiness['channel_name']))$out['youtube']['name']=(string)$readiness['channel_name'];
        if(!empty($readiness['last_error']))$out['youtube']['last_error']=(string)$readiness['last_error'];

        if(adm_table_exists('social_posts')){
            $st=adm_db()->prepare("SELECT COUNT(*) FROM social_posts p
                WHERE p.workspace_id=?
                  AND p.source_type='radar_video'
                  AND p.media_type IN ('reel','video')
                  AND COALESCE(p.media_asset_id,0)>0
                  AND p.created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY)
                  AND NOT EXISTS (
                    SELECT 1 FROM social_publications sp
                    WHERE sp.post_id=p.id AND sp.channel='youtube' AND sp.status='published'
                  )");
            $st->execute([$workspaceId]);
            $out['youtube']['candidates']=(int)$st->fetchColumn();
        }
        $out['youtube']['gate_status']=(string)adm_setting('youtube_autopilot_last_status','');
        $out['youtube']['gate_checked_at']=(string)adm_setting('youtube_autopilot_last_checked_at','');
    }catch(Throwable $e){
        $out['youtube']['status']='error';
        $out['youtube']['detail']=$e->getMessage();
    }

    if(adm_table_exists('social_publications')){
        foreach(['instagram','facebook','youtube'] as $platform){
            try{
                $st=adm_db()->prepare("SELECT sp.status,sp.published_at,sp.last_error,sp.remote_permalink
                    FROM social_publications sp
                    INNER JOIN social_posts p ON p.id=sp.post_id
                    WHERE p.workspace_id=? AND sp.channel=?
                    ORDER BY sp.updated_at DESC,sp.id DESC LIMIT 1");
                $st->execute([$workspaceId,$platform]);$r=$st->fetch();
                if($r){
                    if(trim((string)($r['last_error']??''))!=='')$out[$platform]['last_error']=(string)$r['last_error'];
                    $out[$platform]['last_url']=(string)($r['remote_permalink']??'');
                }
                // Last successful publication is independent from the last failed attempt.
                $last=adm_db()->prepare("SELECT MAX(sp.published_at) FROM social_publications sp
                    INNER JOIN social_posts p ON p.id=sp.post_id
                    WHERE p.workspace_id=? AND sp.channel=? AND sp.status='published'");
                $last->execute([$workspaceId,$platform]);
                $out[$platform]['last_published']=(string)($last->fetchColumn()?:'');
                if($platform==='instagram' && !empty($out[$platform]['ready'])){
                    $hold=function_exists('adm_social_meta_instagram_hold_state')
                        ?adm_social_meta_instagram_hold_state($workspaceId):['active'=>false];
                    $restricted=function_exists('adm_social_meta_instagram_restricted_error')
                        && adm_social_meta_instagram_restricted_error((string)($out[$platform]['last_error']??''));
                    if(!empty($hold['active'])){
                        $out[$platform]['ready']=false;
                        $out[$platform]['status']='meta_restricted';
                        $out[$platform]['detail']='Token conectado, mas publicações Instagram pausadas até '.(string)($hold['until']??'').' após restrição Meta. Facebook e YouTube independentes.';
                    }elseif($restricted){
                        $out[$platform]['ready']=false;
                        $out[$platform]['status']='meta_attention';
                        $out[$platform]['detail']='Token conectado, mas a última publicação foi restringida pela Meta. Verifique Status da Conta antes de reexecutar.';
                    }
                }
            }catch(Throwable){}
        }
    }

    return $out;
}

function adm_execution_stats(int $hours=24): array
{
    $hours=adm_execution_period_hours($hours);
    $out=['total'=>0,'done'=>0,'failed'=>0,'running'=>0,'success'=>0.0,'avg_seconds'=>0,'max_seconds'=>0,'failed_jobs'=>0,'retry_jobs'=>0];
    try{
        $st=adm_db()->query("SELECT COUNT(*) total,
          SUM(status='done') done_count,
          SUM(status='failed') failed_count,
          SUM(status='running') running_count,
          AVG(CASE WHEN finished_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND,started_at,finished_at) END) avg_seconds,
          MAX(CASE WHEN finished_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND,started_at,finished_at) END) max_seconds
          FROM job_runs WHERE started_at>=DATE_SUB(NOW(),INTERVAL ".$hours." HOUR)");
        $r=$st->fetch()?:[];
        $out['total']=(int)($r['total']??0);
        $out['done']=(int)($r['done_count']??0);
        $out['failed']=(int)($r['failed_count']??0);
        $out['running']=(int)($r['running_count']??0);
        $den=$out['done']+$out['failed'];
        $out['success']=$den>0?round(($out['done']/$den)*100,1):0.0;
        $out['avg_seconds']=(int)round((float)($r['avg_seconds']??0));
        $out['max_seconds']=(int)($r['max_seconds']??0);

        $q=adm_db()->query("SELECT
          SUM(status='failed') failed_jobs,
          SUM(status='retry') retry_jobs
          FROM jobs
          WHERE updated_at>=DATE_SUB(NOW(),INTERVAL ".$hours." HOUR)")->fetch()?:[];
        $out['failed_jobs']=(int)($q['failed_jobs']??0);
        $out['retry_jobs']=(int)($q['retry_jobs']??0);
    }catch(Throwable){}
    return $out;
}

function adm_execution_modules(int $hours=720): array
{
    try{
        $hours=adm_execution_period_hours($hours);
        $st=adm_db()->query("SELECT DISTINCT j.type
          FROM job_runs r JOIN jobs j ON j.id=r.job_id
          WHERE r.started_at>=DATE_SUB(NOW(),INTERVAL ".$hours." HOUR)
          ORDER BY j.type");
        return array_map('strval',$st->fetchAll(PDO::FETCH_COLUMN)?:[]);
    }catch(Throwable){return [];}
}

function adm_execution_root_causes(int $hours=168,int $limit=8): array
{
    $hours=adm_execution_period_hours($hours);
    $limit=max(1,min(20,$limit));
    $groups=[];
    try{
        $st=adm_db()->query("SELECT r.id run_id,r.job_id,r.message,r.started_at,j.type
          FROM job_runs r JOIN jobs j ON j.id=r.job_id
          WHERE r.status='failed' AND r.started_at>=DATE_SUB(NOW(),INTERVAL ".$hours." HOUR)
          ORDER BY r.id DESC LIMIT 500");
        foreach($st->fetchAll()?:[] as $r){
            $cause=adm_execution_root_cause((string)($r['message']??''));
            $key=$cause['key'];
            if(!isset($groups[$key]))$groups[$key]=[
                'key'=>$key,'label'=>$cause['label'],'tone'=>$cause['tone'],'count'=>0,
                'last_at'=>'','sample'=>'','types'=>[],
            ];
            $groups[$key]['count']++;
            if($groups[$key]['last_at']==='')$groups[$key]['last_at']=(string)$r['started_at'];
            if($groups[$key]['sample']==='')$groups[$key]['sample']=mb_substr(trim((string)$r['message']),0,220);
            $groups[$key]['types'][(string)$r['type']]=true;
        }
    }catch(Throwable){}
    foreach($groups as &$g)$g['types']=array_keys($g['types']);
    unset($g);
    usort($groups,static fn(array $a,array $b):int=>$b['count']<=>$a['count']);
    return array_slice($groups,0,$limit);
}

function adm_execution_release_breakdown(int $hours=168): array
{
    if(!adm_execution_column_exists('job_runs','release_version')) return [];
    try{
        $hours=adm_execution_period_hours($hours);
        $st=adm_db()->query("SELECT COALESCE(NULLIF(release_version,''),'legado') release_version,
          COUNT(*) total,SUM(status='done') done_count,SUM(status='failed') failed_count
          FROM job_runs
          WHERE started_at>=DATE_SUB(NOW(),INTERVAL ".$hours." HOUR)
          GROUP BY COALESCE(NULLIF(release_version,''),'legado')
          ORDER BY MAX(id) DESC LIMIT 8");
        $out=[];
        foreach($st->fetchAll()?:[] as $r){
            $done=(int)$r['done_count'];$failed=(int)$r['failed_count'];$den=$done+$failed;
            $out[]=[
                'version'=>(string)$r['release_version'],'total'=>(int)$r['total'],
                'done'=>$done,'failed'=>$failed,'success'=>$den>0?round(($done/$den)*100,1):0.0,
            ];
        }
        return $out;
    }catch(Throwable){return [];}
}

function adm_execution_rows(array $filters,int $page=1,int $perPage=25): array
{
    $page=max(1,$page);$perPage=max(10,min(100,$perPage));
    $hours=adm_execution_period_hours((int)($filters['hours']??24));
    $where=["r.started_at>=DATE_SUB(NOW(),INTERVAL ".$hours." HOUR)"];
    $args=[];

    if(($filters['status']??'')!==''){$where[]='r.status=?';$args[]=$filters['status'];}
    if(($filters['type']??'')!==''){$where[]='j.type=?';$args[]=$filters['type'];}
    if(($filters['q']??'')!==''){
        $where[]="(CAST(r.id AS CHAR) LIKE ? OR CAST(r.job_id AS CHAR) LIKE ? OR j.type LIKE ? OR COALESCE(r.message,'') LIKE ? OR COALESCE(j.payload_json,'') LIKE ?)";
        $like='%'.$filters['q'].'%';
        array_push($args,$like,$like,$like,$like,$like);
    }
    $sqlWhere=implode(' AND ',$where);

    try{
        $count=adm_db()->prepare("SELECT COUNT(*) FROM job_runs r JOIN jobs j ON j.id=r.job_id WHERE ".$sqlWhere);
        $count->execute($args);$total=(int)$count->fetchColumn();

        $offset=($page-1)*$perPage;
        $hasRelease=adm_execution_column_exists('job_runs','release_version');
        $releaseSql=$hasRelease?",r.release_version":",' ' release_version";
        $st=adm_db()->prepare("SELECT r.id run_id,r.job_id,r.status,r.message,r.started_at,r.finished_at".$releaseSql.",
          j.type,j.payload_json,j.status job_status,j.attempts,j.max_attempts,j.last_error,j.run_after,
          CASE WHEN r.finished_at IS NULL THEN NULL ELSE TIMESTAMPDIFF(SECOND,r.started_at,r.finished_at) END duration_seconds
          FROM job_runs r JOIN jobs j ON j.id=r.job_id
          WHERE ".$sqlWhere."
          ORDER BY r.id DESC LIMIT ".$perPage." OFFSET ".$offset);
        $st->execute($args);
        $rows=[];
        foreach($st->fetchAll()?:[] as $r){
            $r['subject']=adm_execution_subject($r);
            $r['cause']=adm_execution_root_cause((string)($r['message']??''));
            $r['pipeline']=adm_execution_pipeline($r);
            $r['payload_safe']=adm_execution_redact(adm_execution_payload($r));
            $rows[]=$r;
        }
        return ['items'=>$rows,'total'=>$total,'page'=>$page,'per_page'=>$perPage,'pages'=>max(1,(int)ceil($total/$perPage))];
    }catch(Throwable $e){
        adm_log('EXECUTION_CENTER_QUERY_ERROR',['error'=>$e->getMessage()]);
        return ['items'=>[],'total'=>0,'page'=>$page,'per_page'=>$perPage,'pages'=>1];
    }
}

function adm_execution_live_snapshot(int $hours=24,int $limit=20): array
{
    $filters=['hours'=>adm_execution_period_hours($hours),'status'=>'','type'=>'','q'=>''];
    $r=adm_execution_rows($filters,1,max(10,min(50,$limit)));
    $stats=adm_execution_stats($filters['hours']);
    return [
        'stats'=>$stats,
        'root_causes'=>adm_execution_root_causes(min(168,max(24,$filters['hours'])),6),
        'items'=>array_map(static function(array $row):array{
            return [
                'run_id'=>(int)$row['run_id'],'job_id'=>(int)$row['job_id'],
                'type'=>(string)$row['type'],'module'=>adm_execution_module_label((string)$row['type']),
                'status'=>(string)$row['status'],'subject'=>(string)$row['subject'],
                'message'=>mb_substr((string)($row['message']??''),0,260),
                'started_at'=>(string)$row['started_at'],'finished_at'=>(string)($row['finished_at']??''),
                'duration_seconds'=>$row['duration_seconds']===null?null:(int)$row['duration_seconds'],
                'release'=>(string)($row['release_version']??''),
                'cause'=>$row['cause'],'pipeline'=>$row['pipeline'],
            ];
        },$r['items']),
        'server_time'=>adm_now(),
    ];
}


function adm_view_runs(): void
{
    $filters=adm_execution_filters_from_request();
    $page=max(1,(int)($_GET['run_page']??1));
    $result=adm_execution_rows($filters,$page,25);
    $stats=adm_execution_stats((int)$filters['hours']);
    $causes=adm_execution_root_causes(min(168,max(24,(int)$filters['hours'])),8);
    $modules=adm_execution_modules(720);
    $releases=adm_execution_release_breakdown(168);
    $channels=adm_execution_social_channel_health();
    $imageRouter=adm_execution_image_router_health();

    $periodLabels=[1=>'1 hora',6=>'6 horas',24=>'24 horas',72=>'3 dias',168=>'7 dias',720=>'30 dias'];
    $success=(float)$stats['success'];
    $successTone=$success>=95?'good':($success>=80?'':'warn');
    ?>
    <div class="execution-center" data-execution-center data-live-endpoint="/admin/api/live.php?mode=executions&period=<?=(int)$filters['hours']?>">
      <section class="execution-hero">
        <div>
          <span class="eyebrow">COTATIVA OPERATIONS CENTER · FLIGHT RECORDER</span>
          <h2>Cada execução, cada etapa e cada falha em uma única linha do tempo.</h2>
          <p>O Execution Center correlaciona Worker, Radar, imagens, vídeo e publicações sociais. Falhas iguais são agrupadas por causa raiz e uma etapa pode ser reexecutada sem refazer o restante do fluxo.</p>
          <div class="execution-live-state" data-execution-live-state><i></i><span>Live · atualizando automaticamente</span><small data-execution-server-time><?=adm_e(adm_now())?></small></div>
        </div>
        <div class="execution-hero-mini">
          <span>PERÍODO ATUAL</span>
          <strong><?=adm_e($periodLabels[(int)$filters['hours']]??'24 horas')?></strong>
          <small><?=number_format((int)$stats['total'],0,',','.')?> execução(ões)</small>
        </div>
      </section>

      <div class="execution-kpis" data-execution-kpis>
        <article><span>Execuções</span><strong data-exec-kpi="total"><?=number_format((int)$stats['total'],0,',','.')?></strong><small>no período</small></article>
        <article class="<?=$successTone?>"><span>Sucesso</span><strong data-exec-kpi="success"><?=number_format($success,1,',','.')?>%</strong><small><?=number_format((int)$stats['done'],0,',','.')?> concluída(s)</small></article>
        <article class="<?=((int)$stats['failed']>0)?'warn':''?>"><span>Tentativas com erro</span><strong data-exec-kpi="failed"><?=number_format((int)$stats['failed'],0,',','.')?></strong><small>inclui retries transitórios</small></article>
        <article class="<?=((int)$stats['failed_jobs']>0)?'warn':''?>"><span>Falhas definitivas</span><strong><?=number_format((int)$stats['failed_jobs'],0,',','.')?></strong><small>jobs encerrados em failed</small></article>
        <article class="<?=((int)$stats['retry_jobs']>0)?'warn':''?>"><span>Retries atuais</span><strong><?=number_format((int)$stats['retry_jobs'],0,',','.')?></strong><small>jobs aguardando nova tentativa</small></article>
        <article><span>Executando</span><strong data-exec-kpi="running"><?=number_format((int)$stats['running'],0,',','.')?></strong><small>agora</small></article>
        <article><span>Tempo médio</span><strong><?=adm_e(adm_execution_duration_label((int)$stats['avg_seconds']))?></strong><small>por execução</small></article>
        <article><span>Mais longa</span><strong><?=adm_e(adm_execution_duration_label((int)$stats['max_seconds']))?></strong><small>no período</small></article>
      </div>

      <section class="panel execution-filters-panel">
        <form method="get" class="execution-filters">
          <input type="hidden" name="page" value="runs">
          <label><span>Período</span><select name="period">
            <?php foreach($periodLabels as $h=>$label):?><option value="<?=$h?>" <?=$h===(int)$filters['hours']?'selected':''?>><?=adm_e($label)?></option><?php endforeach;?>
          </select></label>
          <label><span>Status</span><select name="run_status">
            <option value="">Todos</option>
            <option value="done" <?=$filters['status']==='done'?'selected':''?>>Concluído</option>
            <option value="failed" <?=$filters['status']==='failed'?'selected':''?>>Falhou</option>
            <option value="running" <?=$filters['status']==='running'?'selected':''?>>Executando</option>
          </select></label>
          <label><span>Módulo</span><select name="run_type">
            <option value="">Todos</option>
            <?php foreach($modules as $type):?><option value="<?=adm_e($type)?>" <?=$filters['type']===$type?'selected':''?>><?=adm_e(adm_execution_module_label($type))?></option><?php endforeach;?>
          </select></label>
          <label class="execution-search"><span>Buscar</span><input name="run_q" value="<?=adm_e($filters['q'])?>" placeholder="ID, slug, título, erro…"></label>
          <button class="btn primary" type="submit">Filtrar</button>
          <?php if($filters['status']!==''||$filters['type']!==''||$filters['q']!==''):?><a class="btn ghost" href="<?=adm_e(adm_url('runs',['period'=>$filters['hours']]))?>">Limpar</a><?php endif;?>
        </form>
      </section>

      <div class="execution-grid">
        <section class="panel execution-root-panel">
          <div class="panel-head"><div><span class="eyebrow">ROOT CAUSE GROUPS</span><h2>Causas que mais afetaram execuções</h2></div><span class="soft-tag"><?=array_sum(array_map(static fn($x)=>(int)$x['count'],$causes))?> tentativa(s) com erro</span></div>
          <?php if(!$causes):?>
            <div class="execution-empty-good"><strong>Nenhuma causa recorrente encontrada.</strong><span>As execuções com erro aparecerão agrupadas aqui automaticamente.</span></div>
          <?php else:?>
            <div class="execution-causes" data-execution-causes>
              <?php foreach($causes as $cause):?>
                <article class="execution-cause <?=$cause['tone']==='warn'?'warn':'bad'?>">
                  <div><strong><?=adm_e($cause['label'])?></strong><small><?=adm_e(implode(' · ',array_map('adm_execution_module_label',$cause['types'])))?></small></div>
                  <b><?=number_format((int)$cause['count'],0,',','.')?></b>
                  <p><?=adm_e($cause['sample'])?></p>
                  <small>Última: <?=adm_e($cause['last_at'])?></small>
                </article>
              <?php endforeach;?>
            </div>
          <?php endif;?>
        </section>

        <section class="panel execution-release-panel">
          <div class="panel-head"><div><span class="eyebrow">RELEASE CORRELATION</span><h2>Saúde por versão</h2></div></div>
          <?php if(!$releases):?>
            <p class="muted">A correlação por release começa a ser registrada a partir desta versão do Operations Center.</p>
          <?php else:?>
            <div class="execution-release-list">
              <?php foreach($releases as $rel):?>
                <div><span><strong>v<?=adm_e($rel['version'])?></strong><small><?=number_format((int)$rel['total'],0,',','.')?> execuções</small></span><b class="<?=((float)$rel['success']>=95)?'good':(((float)$rel['success']<80)?'bad':'')?>"><?=number_format((float)$rel['success'],1,',','.')?>%</b></div>
              <?php endforeach;?>
            </div>
          <?php endif;?>
        </section>
      </div>

      <section class="panel execution-image-router-panel">
        <div class="panel-head">
          <div><span class="eyebrow">IMAGE ENGINE ROUTER</span><h2>Saúde dos provedores de imagem</h2><p class="muted">Cloudflare é o caminho principal. Pollinations e Hugging Face são fallback; AI Horde permanece apenas como legado.</p></div>
          <span class="soft-tag">ZERO-COST ROUTER</span>
        </div>
        <div class="execution-provider-grid">
          <?php foreach(['cloudflare','pollinations','huggingface','aihorde'] as $provider):
            $ps=$imageRouter[$provider]??[];
            $ready=!empty($ps['ready']);
            $legacy=!empty($ps['legacy']);
            $reason=(string)($ps['reason']??'unknown');
            $used=(int)($ps['daily_used']??0);$cap=(int)($ps['daily_cap']??0);
            $pct=$cap>0?min(100,(int)round(($used/$cap)*100)):0;
          ?>
            <article class="execution-provider-card <?=$ready?'ready':($legacy?'legacy':'blocked')?>">
              <header><strong><?=adm_e((string)($ps['label']??$provider))?></strong><b><?=$ready?'HEALTHY':($legacy?'LEGACY':'STANDBY')?></b></header>
              <p><?=adm_e(match($reason){
                'ready'=>'Disponível para novas gerações.',
                'disabled'=>'Integração desativada.',
                'token_missing'=>'Chave/token ainda não configurado.',
                'account_id_missing'=>'Account ID do Cloudflare ainda não configurado.',
                'cooldown'=>'Cooldown por quota/rate limit.',
                'internal_daily_cap'=>'Limite interno diário atingido.',
                'legacy_disabled'=>'Desativado para novas gerações.',
                default=>$reason,
              })?></p>
              <div class="execution-provider-budget"><span><i style="width:<?=$pct?>%"></i></span><small><?=$used?> / <?=$cap?> chamadas internas</small></div>
              <?php if(trim((string)($ps['cooldown_until']??''))!==''):?><small>Cooldown até <?=adm_e((string)$ps['cooldown_until'])?></small><?php endif;?>
            </article>
          <?php endforeach;?>
        </div>
      </section>

      <section class="panel execution-channel-panel">
        <div class="panel-head">
          <div><span class="eyebrow">SOCIAL CHANNEL READINESS</span><h2>Prontidão de publicação por canal</h2><p class="muted">Aqui aparece o bloqueio antes mesmo de existir um job de publicação. Isso evita o “canal não publicou e não deixou erro”.</p></div>
          <span class="soft-tag">Workspace #<?=(int)$channels['workspace_id']?></span>
        </div>
        <div class="execution-channel-grid">
          <?php foreach(['instagram'=>'Instagram','facebook'=>'Facebook','youtube'=>'YouTube'] as $platform=>$label):
            $ch=$channels[$platform]??[];
            $ready=!empty($ch['ready']);
            $tone=$ready?'ready':((string)($ch['status']??'')==='unknown'?'unknown':'blocked');
            $lastUrl=trim((string)($ch['last_url']??''));
          ?>
            <article class="execution-channel-card <?=$tone?>">
              <header>
                <div><span><?=adm_e($label)?></span><strong><?=adm_e((string)($ch['name']??$label))?></strong></div>
                <b><?=$ready?'PRONTO':'BLOQUEADO'?></b>
              </header>
              <p><?=adm_e((string)($ch['detail']??''))?></p>
              <dl>
                <div><dt>Status</dt><dd><?=adm_e((string)($ch['status']??'unknown'))?></dd></div>
                <?php if($platform==='youtube'):?>
                  <div><dt>Vídeos aguardando</dt><dd><?=number_format((int)($ch['candidates']??0),0,',','.')?></dd></div>
                  <div><dt>Último gate</dt><dd><?=adm_e((string)($ch['gate_status']??'—'))?></dd></div>
                  <div><dt>Gate verificado</dt><dd><?=adm_e((string)($ch['gate_checked_at']??'—'))?></dd></div>
                <?php endif;?>
                <div><dt>Última publicação</dt><dd><?=adm_e((string)($ch['last_published']??'—'))?></dd></div>
              </dl>
              <?php if(trim((string)($ch['last_error']??''))!==''):?>
                <div class="execution-channel-error"><?=adm_e(mb_substr((string)$ch['last_error'],0,260))?></div>
              <?php endif;?>
              <?php if($lastUrl!=='' && preg_match('#^https?://#i',$lastUrl)):?><a href="<?=adm_e($lastUrl)?>" target="_blank" rel="noopener">Abrir última publicação ↗</a><?php endif;?>
            </article>
          <?php endforeach;?>
        </div>
      </section>

      <section class="panel execution-timeline-panel">
        <div class="panel-head">
          <div><span class="eyebrow">EXECUTION TIMELINE</span><h2>Histórico operacional</h2><p class="muted"><?=number_format((int)$result['total'],0,',','.')?> resultado(s) encontrados.</p></div>
          <div class="execution-legend"><span class="done">Concluído</span><span class="running">Executando</span><span class="failed">Falhou</span></div>
        </div>

        <a class="execution-new-runs" data-execution-new-runs href="<?=adm_e(adm_url('runs',['period'=>$filters['hours'],'run_status'=>$filters['status'],'run_type'=>$filters['type'],'run_q'=>$filters['q']]))?>">Novas execuções disponíveis · atualizar</a>
        <div class="execution-timeline" data-execution-list>
          <?php if(!$result['items']):?>
            <div class="execution-empty"><strong>Nenhuma execução encontrada.</strong><span>Ajuste os filtros ou aguarde o próximo ciclo do Worker.</span></div>
          <?php endif;?>
          <?php foreach($result['items'] as $run):
            $status=(string)$run['status'];
            $cause=$run['cause'];
            $duration=$run['duration_seconds']===null?null:(int)$run['duration_seconds'];
            $release=trim((string)($run['release_version']??''));
            $canReplay=in_array((string)($run['job_status']??''),['failed','retry','pending'],true);
          ?>
            <article class="execution-run status-<?=adm_e($status)?>" data-execution-run-id="<?=(int)$run['run_id']?>">
              <div class="execution-run-rail"><i></i></div>
              <div class="execution-run-main">
                <header>
                  <div>
                    <span class="execution-module"><?=adm_e(adm_execution_group((string)$run['type']))?> · <?=adm_e(adm_execution_module_label((string)$run['type']))?></span>
                    <h3><?=adm_e((string)($run['subject']!==''?$run['subject']:'#'.(int)$run['job_id'].' · '.adm_execution_module_label((string)$run['type'])))?></h3>
                    <div class="execution-meta">
                      <span>Run #<?=(int)$run['run_id']?></span>
                      <span>Job #<?=(int)$run['job_id']?></span>
                      <span><?=adm_e((string)$run['started_at'])?></span>
                      <span><?=adm_e(adm_execution_duration_label($duration))?></span>
                      <?php if($release!==''):?><span>v<?=adm_e($release)?></span><?php endif;?>
                    </div>
                  </div>
                  <span class="pill <?=$status==='done'?'on':($status==='failed'?'off':'pending')?>"><?=adm_e(adm_execution_status_label($status))?></span>
                </header>

                <div class="execution-pipeline">
                  <?php foreach((array)$run['pipeline'] as $idx=>$step):
                    $stepStatus=(string)($step['status']??'pending');
                    $url=trim((string)($step['url']??''));
                  ?>
                    <?php if($idx>0):?><span class="execution-pipe-arrow">→</span><?php endif;?>
                    <div class="execution-step <?=$stepStatus?>">
                      <i></i>
                      <span><strong><?=adm_e((string)$step['label'])?></strong><small><?=adm_e(mb_substr((string)($step['detail']??''),0,120))?></small></span>
                      <?php if($url!=='' && preg_match('#^https?://#i',$url)):?><a href="<?=adm_e($url)?>" target="_blank" rel="noopener" title="Abrir publicação">↗</a><?php endif;?>
                    </div>
                  <?php endforeach;?>
                </div>

                <?php if($status==='failed'):?>
                  <div class="execution-error">
                    <span><?=adm_e($cause['label'])?></span>
                    <p><?=adm_e((string)($run['message']??'Falha sem mensagem registrada.'))?></p>
                  </div>
                <?php elseif(trim((string)($run['message']??''))!==''):?>
                  <p class="execution-result-message"><?=adm_e((string)$run['message'])?></p>
                <?php endif;?>

                <div class="execution-run-actions">
                  <details>
                    <summary>Diagnóstico técnico</summary>
                    <div class="execution-diagnostic">
                      <div><span>Tipo</span><code><?=adm_e((string)$run['type'])?></code></div>
                      <div><span>Status do job</span><code><?=adm_e((string)$run['job_status'])?></code></div>
                      <div><span>Tentativas</span><code><?=(int)$run['attempts']?> / <?=(int)$run['max_attempts']?></code></div>
                      <?php if(!empty($run['run_after'])):?><div><span>Próxima janela</span><code><?=adm_e((string)$run['run_after'])?></code></div><?php endif;?>
                      <div class="wide"><span>Payload protegido</span><pre><?=adm_e((string)json_encode($run['payload_safe'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))?></pre></div>
                    </div>
                  </details>
                  <?php if($canReplay):?>
                    <form method="post">
                      <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                      <input type="hidden" name="action" value="replay_execution">
                      <input type="hidden" name="run_id" value="<?=(int)$run['run_id']?>">
                      <button class="btn ghost" type="submit">Reexecutar esta etapa</button>
                    </form>
                  <?php endif;?>
                  <a class="btn ghost" href="<?=adm_e(adm_url('jobs'))?>#job-<?=(int)$run['job_id']?>">Abrir job</a>
                </div>
              </div>
            </article>
          <?php endforeach;?>
        </div>

        <?php if((int)$result['pages']>1):?>
          <nav class="execution-pagination" aria-label="Paginação de execuções">
            <?php
              $params=['period'=>$filters['hours'],'run_status'=>$filters['status'],'run_type'=>$filters['type'],'run_q'=>$filters['q']];
              $prev=max(1,$page-1);$next=min((int)$result['pages'],$page+1);
            ?>
            <a class="btn ghost <?=$page<=1?'disabled':''?>" href="<?=adm_e(adm_url('runs',array_merge($params,['run_page'=>$prev])))?>">← Anterior</a>
            <span>Página <?=$page?> de <?=(int)$result['pages']?></span>
            <a class="btn ghost <?=$page>=(int)$result['pages']?'disabled':''?>" href="<?=adm_e(adm_url('runs',array_merge($params,['run_page'=>$next])))?>">Próxima →</a>
          </nav>
        <?php endif;?>
      </section>
    </div>
    <?php
}
