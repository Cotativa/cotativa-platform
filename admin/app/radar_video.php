<?php

declare(strict_types=1);

/**
 * Radar Video Factory v5.5.0 — Category DNA Video Director.
 * Business DNA → script/direction → template/theme/motion → HyperFrames/Revideo, preserving the free-quota guard.
 */

function adm_radar_video_enabled(): bool
{
    return (bool)adm_setting('radar_video_factory_enabled',true);
}

function adm_radar_video_exec_available(): bool
{
    if(!function_exists('exec')) return false;
    $disabled=array_map('trim',explode(',',(string)ini_get('disable_functions')));
    return !in_array('exec',$disabled,true);
}

function adm_radar_video_ffmpeg_path(): string
{
    static $cached=null;
    if($cached!==null) return $cached;

    $configured=trim((string)adm_setting('radar_video_ffmpeg_path',''));
    foreach(array_filter([$configured,'/usr/bin/ffmpeg','/usr/local/bin/ffmpeg','/opt/local/bin/ffmpeg']) as $candidate){
        if(is_file($candidate)&&is_executable($candidate)) return $cached=$candidate;
    }

    if(adm_radar_video_exec_available()){
        $lines=[];$code=1;
        @exec('command -v ffmpeg 2>/dev/null',$lines,$code);
        $found=trim((string)($lines[0]??''));
        if($code===0&&$found!==''&&is_file($found)&&is_executable($found)) return $cached=$found;
    }
    return $cached='';
}

function adm_radar_video_local_capability(): array
{
    $ffmpeg=adm_radar_video_ffmpeg_path();
    $gd=function_exists('imagecreatetruecolor')&&function_exists('imagejpeg')&&function_exists('imagettftext');
    $exec=adm_radar_video_exec_available();
    return ['ready'=>$ffmpeg!==''&&$gd&&$exec,'ffmpeg'=>$ffmpeg,'gd'=>$gd,'exec'=>$exec];
}

function adm_radar_video_github_config(): array
{
    $cfg=function_exists('adm_deploy_config')?adm_deploy_config():['enabled'=>false,'repo'=>'','branch'=>'main','token'=>''];
    return [
        'enabled'=>(bool)adm_setting('radar_video_github_enabled',true)&&(bool)($cfg['enabled']??false),
        'repo'=>(string)($cfg['repo']??'vitapetoncologia/cotativa-admin'),
        'branch'=>(string)($cfg['branch']??'main'),
        'token'=>(string)($cfg['token']??''),
        'workflow'=>trim((string)adm_setting('radar_video_github_workflow','radar-video-factory.yml'))?:'radar-video-factory.yml',
    ];
}

function adm_radar_video_github_capability(): array
{
    $cfg=adm_radar_video_github_config();
    $curl=function_exists('curl_init');
    $zip=class_exists('ZipArchive');
    $repoOk=preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#',(string)$cfg['repo'])===1;
    return [
        'ready'=>$cfg['enabled']&&$cfg['token']!==''&&$curl&&$zip&&$repoOk&&function_exists('adm_deploy_http_api'),
        'connected'=>$cfg['enabled']&&$cfg['token']!=='',
        'curl'=>$curl,
        'zip'=>$zip,
        'repo'=>$cfg['repo'],
        'branch'=>$cfg['branch'],
        'workflow'=>$cfg['workflow'],
        'last_dispatch_at'=>(string)adm_setting('radar_video_github_last_dispatch_at',''),
        'last_error'=>(string)adm_setting('radar_video_github_last_error',''),
    ];
}

function adm_radar_video_github_circuit_state(): array
{
    $until=trim((string)adm_setting('radar_video_github_circuit_until',''));
    $reason=trim((string)adm_setting('radar_video_github_circuit_reason',''));
    $ts=$until!==''?strtotime($until):false;
    $active=$ts!==false&&$ts>time();

    if(!$active&&$until!==''){
        adm_set_setting('radar_video_github_circuit_until','');
        adm_set_setting('radar_video_github_circuit_reason','');
        $until='';$reason='';
    }

    return ['active'=>$active,'until'=>$active?$until:'','reason'=>$active?$reason:''];
}

function adm_radar_video_github_open_circuit(string $reason,int $minutes=0): array
{
    if($minutes<=0){
        $minutes=max(30,min(1440,(int)adm_setting('radar_video_github_runner_cooldown_minutes',360)));
    }

    $reason=trim($reason);
    if($reason==='') $reason='GitHub Actions temporariamente indisponível para iniciar o renderizador.';
    $until=date('Y-m-d H:i:s',time()+($minutes*60));

    adm_set_setting('radar_video_github_circuit_until',$until);
    adm_set_setting('radar_video_github_circuit_reason',mb_substr($reason,0,800));
    adm_set_setting('radar_video_github_last_error',mb_substr($reason,0,1900));
    adm_log('RADAR_VIDEO_GITHUB_CIRCUIT_OPEN',[
        'until'=>$until,'minutes'=>$minutes,'reason'=>$reason
    ]);

    return ['active'=>true,'until'=>$until,'reason'=>$reason];
}

function adm_radar_video_github_close_circuit(): void
{
    $until=trim((string)adm_setting('radar_video_github_circuit_until',''));
    $reason=trim((string)adm_setting('radar_video_github_circuit_reason',''));
    adm_set_setting('radar_video_github_circuit_until','');
    adm_set_setting('radar_video_github_circuit_reason','');
    adm_set_setting('radar_video_github_last_error','');

    if($until!==''||$reason!==''){
        adm_log('RADAR_VIDEO_GITHUB_CIRCUIT_CLOSED',[
            'previous_until'=>$until,'previous_reason'=>$reason
        ]);
    }
}

function adm_radar_video_github_find_run(string $requestId): ?array
{
    $requestId=trim($requestId);
    if($requestId==='') return null;

    $cfg=adm_radar_video_github_config();
    $runsUrl='https://api.github.com/repos/'.$cfg['repo'].'/actions/workflows/'.rawurlencode($cfg['workflow']).'/runs?event=workflow_dispatch&per_page=20';
    $runs=(array)(adm_deploy_http_api('GET',$runsUrl,$cfg['token'])['json']['workflow_runs']??[]);

    foreach($runs as $candidate){
        if(!is_array($candidate)) continue;
        $title=(string)($candidate['display_title']??$candidate['name']??'');
        if(str_contains($title,$requestId)) return $candidate;
    }
    return null;
}

function adm_radar_video_github_run_health(array $run): array
{
    $runId=(int)($run['id']??0);
    $runStatus=(string)($run['status']??'');
    $conclusion=(string)($run['conclusion']??'');
    $jobs=[];$steps=[];$runnerId=0;

    if($runId>0){
        $cfg=adm_radar_video_github_config();
        $jobsUrl='https://api.github.com/repos/'.$cfg['repo'].'/actions/runs/'.$runId.'/jobs';
        $jobs=(array)(adm_deploy_http_api('GET',$jobsUrl,$cfg['token'])['json']['jobs']??[]);
        $first=is_array($jobs[0]??null)?$jobs[0]:[];
        $steps=(array)($first['steps']??[]);
        $runnerId=(int)($first['runner_id']??0);
    }

    $terminalFailure=$runStatus==='completed'&&$conclusion!==''&&$conclusion!=='success';
    $runnerBlocked=$terminalFailure&&$runnerId<=0&&empty($steps);

    return [
        'run_id'=>$runId,
        'status'=>$runStatus,
        'conclusion'=>$conclusion,
        'jobs'=>$jobs,
        'steps'=>$steps,
        'runner_id'=>$runnerId,
        'terminal_failure'=>$terminalFailure,
        'runner_blocked'=>$runnerBlocked,
    ];
}

function adm_radar_video_capability(): array
{
    $local=adm_radar_video_local_capability();
    $github=adm_radar_video_github_capability();
    $provider=$local['ready']?'local_ffmpeg':($github['ready']?'github_actions':'blocked');
    return [
        'ready'=>$local['ready']||$github['ready'],
        'provider'=>$provider,
        'provider_label'=>match($provider){
            'local_ffmpeg'=>'FFmpeg local',
            'github_actions'=>'GitHub Actions FREE',
            default=>'Bloqueado',
        },
        'local'=>$local,
        'github'=>$github,
        'ffmpeg'=>$local['ffmpeg'],
        'gd'=>$local['gd'],
        'exec'=>$local['exec'],
    ];
}

function adm_radar_video_bridge_secret(): string
{
    $secret=trim((string)adm_setting('radar_video_bridge_secret',''));
    if($secret===''){
        $secret=bin2hex(random_bytes(32));
        adm_set_setting('radar_video_bridge_secret',$secret);
    }
    return $secret;
}

function adm_radar_video_source_signature(string $slug,string $requestId,int $exp): string
{
    return hash_hmac('sha256',$slug.'|'.$requestId.'|'.$exp,adm_radar_video_bridge_secret());
}

function adm_radar_video_source_verify(string $slug,string $requestId,int $exp,string $sig): bool
{
    if($slug===''||$requestId===''||$sig===''||$exp<time()-30||$exp>time()+7200) return false;
    return hash_equals(adm_radar_video_source_signature($slug,$requestId,$exp),strtolower($sig));
}

function adm_radar_video_public_image(mixed $value): string
{
    $src=is_array($value)?trim((string)($value['src']??$value['url']??'')):trim((string)$value);
    if($src==='') return '';
    $site=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/');

    if(preg_match('#^https?://#i',$src)){
        $srcHost=strtolower((string)parse_url($src,PHP_URL_HOST));
        $siteHost=strtolower((string)parse_url($site,PHP_URL_HOST));
        return $srcHost!==''&&$srcHost===$siteHost?$src:'';
    }
    return $site.'/'.ltrim($src,'/');
}

function adm_radar_video_abs_image(mixed $value): string
{
    $src=is_array($value)?trim((string)($value['src']??$value['url']??'')):trim((string)$value);
    if($src===''||preg_match('#^https?://#i',$src)) return '';
    $candidate=COTATIVA_ROOT.'/'.ltrim($src,'/');
    $real=realpath($candidate);$root=realpath(COTATIVA_ROOT);
    if(!$real||!$root||!is_file($real)) return '';
    if(!str_starts_with(str_replace('\\','/',$real),rtrim(str_replace('\\','/',$root),'/').'/')) return '';
    return $real;
}

function adm_radar_video_storyboard(array $article,bool $public=false): array
{
    $title=trim((string)($article['title']??'Radar Cotativa'));
    $desc=trim(strip_tags((string)($article['description']??'')));
    $category=trim((string)($article['category']??'Radar Cotativa'));

    $coverRaw=$article['ai_cover_image']??$article['hero_image']??$article['image']??'';
    $cover=$public?adm_radar_video_public_image($coverRaw):adm_radar_video_abs_image($coverRaw);

    $images=[];
    foreach(array_values((array)($article['internal_images']??[])) as $img){
        $p=$public?adm_radar_video_public_image($img):adm_radar_video_abs_image($img);
        if($p!=='') $images[]=$p;
    }

    $scenes=[[
        'image'=>$cover,
        'eyebrow'=>'Radar Cotativa · '.$category,
        'headline'=>$title,
        'body'=>$desc!==''?$desc:'Insight para decisões digitais.',
    ]];

    foreach(array_slice((array)($article['content']??[]),0,3) as $i=>$block){
        if(!is_array($block)) continue;
        $h=trim((string)($block['h2']??''));
        $p=trim(strip_tags((string)($block['p']??'')));
        if($h==='') continue;
        $scenes[]=[
            'image'=>$images[$i]??($cover?:($images[0]??'')),
            'eyebrow'=>'Ponto '.str_pad((string)($i+1),2,'0',STR_PAD_LEFT),
            'headline'=>$h,
            'body'=>mb_substr($p,0,210),
        ];
    }

    $scenes[]=[
        'image'=>$cover,
        'eyebrow'=>'Cotativa · Tecnologia para negócios',
        'headline'=>'Transforme presença digital em oportunidade real.',
        'body'=>'Leia o conteúdo completo no Radar Cotativa e fale com um especialista quando fizer sentido para o seu negócio.',
    ];
    return array_slice($scenes,0,5);
}

function adm_radar_video_article(string $slug): array
{
    $st=adm_db()->prepare("SELECT payload_json FROM articles WHERE slug=? LIMIT 1");
    $st->execute([$slug]);$raw=$st->fetchColumn();
    if(!$raw) throw new RuntimeException('Conteúdo do Radar não encontrado.');
    $article=json_decode((string)$raw,true);
    if(!is_array($article)) throw new RuntimeException('Payload do Radar inválido.');
    return $article;
}

function adm_radar_video_dna_item_text(mixed $value): string
{
    if(is_string($value)||is_numeric($value)) return trim((string)$value);
    if(!is_array($value)) return '';

    $priority=['solution','business_problem','why','goal','intent','moment','channel','role','cluster','phase','relevance','when_to_prioritize'];
    $parts=[];
    foreach($priority as $key){
        if(!array_key_exists($key,$value)) continue;
        $v=$value[$key];
        if(is_string($v)||is_numeric($v)){
            $v=trim((string)$v);
            if($v!=='') $parts[]=$v;
        }elseif(is_array($v)){
            foreach($v as $x){
                if(is_string($x)||is_numeric($x)){
                    $x=trim((string)$x);
                    if($x!=='') $parts[]=$x;
                }
            }
        }
    }
    if(!$parts){
        foreach($value as $v){
            $text=adm_radar_video_dna_item_text($v);
            if($text!=='') $parts[]=$text;
            if(count($parts)>=3) break;
        }
    }
    return trim(implode(' · ',array_values(array_unique($parts))));
}

function adm_radar_video_dna_list(mixed $value): array
{
    if(!is_array($value)) return [];
    $out=[];
    foreach($value as $item){
        $text=adm_radar_video_dna_item_text($item);
        if($text!=='') $out[]=$text;
    }
    return array_values(array_unique($out));
}

function adm_radar_video_category_dna_by_slug(string $categorySlug): array
{
    $categorySlug=trim($categorySlug);
    if($categorySlug===''||!adm_table_exists('editorial_category_dna')) return [];

    try{
        $st=adm_db()->prepare("SELECT category_slug,category_name,status,model,profile_json,generated_at
            FROM editorial_category_dna
            WHERE category_slug=? AND status='ready' AND COALESCE(profile_json,'')<>''
            LIMIT 1");
        $st->execute([$categorySlug]);
        $row=$st->fetch()?:[];
        if(!$row) return [];

        $profile=json_decode((string)($row['profile_json']??''),true);
        if(!is_array($profile)||!$profile) return [];

        $quality=['valid'=>true,'score'=>100,'failed'=>[]];
        if(function_exists('adm_editorial_category_dna_quality')){
            try{$quality=adm_editorial_category_dna_quality($profile);}catch(Throwable){}
        }
        if(empty($quality['valid'])) return [];

        return [
            'ready'=>true,
            'category_slug'=>(string)$row['category_slug'],
            'category_name'=>(string)$row['category_name'],
            'profile'=>$profile,
            'quality_score'=>(int)($quality['score']??100),
            'model'=>(string)($row['model']??''),
            'generated_at'=>(string)($row['generated_at']??''),
        ];
    }catch(Throwable $e){
        adm_log('RADAR_VIDEO_DNA_READ_ERROR',['category_slug'=>$categorySlug,'error'=>$e->getMessage()]);
        return [];
    }
}

function adm_radar_video_ready_category_dnas(): array
{
    if(!adm_table_exists('editorial_category_dna')) return [];
    try{
        $rows=adm_db()->query("SELECT category_slug,category_name,profile_json
            FROM editorial_category_dna
            WHERE status='ready' AND COALESCE(profile_json,'')<>''
            ORDER BY category_name,category_slug")->fetchAll()?:[];
        $out=[];
        foreach($rows as $row){
            $slug=trim((string)($row['category_slug']??''));
            if($slug==='') continue;
            $profile=json_decode((string)($row['profile_json']??''),true);
            if(!is_array($profile)||!$profile) continue;
            if(function_exists('adm_editorial_category_dna_quality')){
                try{
                    $q=adm_editorial_category_dna_quality($profile);
                    if(empty($q['valid'])) continue;
                }catch(Throwable){}
            }
            $out[]=['category_slug'=>$slug,'category_name'=>(string)($row['category_name']??$slug)];
        }
        return $out;
    }catch(Throwable $e){
        adm_log('RADAR_VIDEO_DNA_LIST_ERROR',['error'=>$e->getMessage()]);
        return [];
    }
}

function adm_radar_video_choose_category_dna(string $seed): array
{
    if(!(bool)adm_setting('radar_video_category_dna_enabled',true)) return [];

    $forced=trim((string)adm_setting('radar_video_category_dna_mode','auto'));
    if($forced!==''&&$forced!=='auto'){
        $dna=adm_radar_video_category_dna_by_slug($forced);
        if($dna) return $dna;
    }

    $rows=adm_radar_video_ready_category_dnas();
    if(!$rows) return [];

    $recent=[];
    if(function_exists('adm_column_exists')&&adm_column_exists('radar_content_meta','video_dna_category_slug')){
        try{
            $recent=adm_db()->query("SELECT video_dna_category_slug FROM radar_content_meta
                WHERE COALESCE(video_dna_category_slug,'')<>'' AND video_requested_at IS NOT NULL
                ORDER BY video_requested_at DESC LIMIT 8")->fetchAll(PDO::FETCH_COLUMN)?:[];
        }catch(Throwable){}
    }

    $cursor=max(0,(int)adm_setting('radar_video_category_dna_cursor',0));
    $count=count($rows);
    $fallback=null;
    for($i=0;$i<$count;$i++){
        $row=$rows[($cursor+$i)%$count];
        $slug=(string)$row['category_slug'];
        if($fallback===null) $fallback=$slug;
        if(!in_array($slug,$recent,true)){
            adm_set_setting('radar_video_category_dna_cursor',($cursor+$i+1)%max(1,$count),'int');
            return adm_radar_video_category_dna_by_slug($slug);
        }
    }

    $slug=$fallback?:((string)$rows[abs((int)crc32($seed))%$count]['category_slug']);
    adm_set_setting('radar_video_category_dna_cursor',($cursor+1)%max(1,$count),'int');
    return adm_radar_video_category_dna_by_slug($slug);
}

function adm_radar_video_category_creative_director(array $dna,array $article,string $seed): array
{
    $profile=is_array($dna['profile']??null)?$dna['profile']:[];
    $categoryName=trim((string)($dna['category_name']??'Negócios'));
    $parts=[$categoryName,(string)($profile['category_summary']??'')];
    foreach(['business_goals','common_pains','digital_failures','business_impacts','search_intents','buyer_objections','priority_channels','solution_priorities','editorial_angles','variation_dimensions','language_guidance'] as $key){
        $parts=array_merge($parts,adm_radar_video_dna_list($profile[$key]??[]));
    }
    $text=mb_strtolower(implode(' ',array_filter($parts)));
    $score=static function(string $pattern,string $hay): int{
        $n=preg_match_all($pattern,$hay,$m);
        return is_int($n)?$n:0;
    };
    $scores=[
        'conversion'=>$score('/or[cç]amento|cota[cç][aã]o|lead|venda|pedido|contato|whatsapp|converter|convers[aã]o|aquisi[cç][aã]o/u',$text),
        'local_service'=>$score('/local|regi[aã]o|bairro|cidade|visita|atendimento|mapa|maps|perfil da empresa/u',$text),
        'authority_trust'=>$score('/confian[cç]a|credibilidade|autoridade|reputa[cç][aã]o|seguran[cç]a|qualidade|especialista/u',$text),
        'educational'=>$score('/entender|explicar|comparar|d[uú]vida|orienta[cç][aã]o|educa[cç][aã]o|como funciona|avalia[cç][aã]o/u',$text),
        'tech_product'=>$score('/tecnologia|software|sistema|automa[cç][aã]o|plataforma|dados|api|digitaliza[cç][aã]o/u',$text),
    ];
    arsort($scores);
    $archetype=(string)array_key_first($scores);
    if((int)reset($scores)<=0){
        $fallbacks=['growth_consultative','authority_trust','conversion','educational'];
        $archetype=$fallbacks[abs((int)crc32($categoryName.'|'.$seed))%count($fallbacks)];
    }

    $maps=[
        'conversion'=>[
            'styles'=>['performance_ad','enterprise_glow','ui_mockup_flow'],
            'templates'=>['performance_ads','case_before_after','social_cards','corporate_minimal'],
            'themes'=>['graphite_cyan','cotativa_navy','ocean_blue','emerald_green'],
            'energy'=>'high_controlled','seconds'=>3.9,'voice'=>'comercial_confiante','music'=>'modern_business_drive','bpm'=>118,
        ],
        'local_service'=>[
            'styles'=>['enterprise_glow','performance_ad','poster_glow'],
            'templates'=>['case_before_after','corporate_minimal','explainer_vertical','social_cards'],
            'themes'=>['clean_light','cotativa_navy','enterprise_blue','emerald_green'],
            'energy'=>'medium','seconds'=>4.2,'voice'=>'consultiva_proxima','music'=>'local_business_confidence','bpm'=>102,
        ],
        'authority_trust'=>[
            'styles'=>['poster_glow','enterprise_glow','ui_mockup_flow'],
            'templates'=>['editorial_light','corporate_minimal','case_before_after','explainer_vertical'],
            'themes'=>['clean_light','enterprise_blue','cotativa_navy','ocean_blue'],
            'energy'=>'calm_premium','seconds'=>4.35,'voice'=>'especialista_segura','music'=>'premium_corporate_warm','bpm'=>94,
        ],
        'educational'=>[
            'styles'=>['ui_mockup_flow','enterprise_glow','poster_glow'],
            'templates'=>['explainer_vertical','editorial_light','corporate_minimal','saas_dashboard'],
            'themes'=>['clean_light','enterprise_blue','ocean_blue','cotativa_navy'],
            'energy'=>'medium_clear','seconds'=>4.45,'voice'=>'didatica_consultiva','music'=>'explainer_modern','bpm'=>100,
        ],
        'tech_product'=>[
            'styles'=>['ui_mockup_flow','enterprise_glow','performance_ad'],
            'templates'=>['saas_dashboard','dark_neon_tech','explainer_vertical','corporate_minimal'],
            'themes'=>['graphite_cyan','ocean_blue','enterprise_blue','cotativa_navy'],
            'energy'=>'medium_tech','seconds'=>4.0,'voice'=>'tecnica_acessivel','music'=>'technology_pulse','bpm'=>112,
        ],
        'growth_consultative'=>[
            'styles'=>['enterprise_glow','poster_glow','ui_mockup_flow'],
            'templates'=>['corporate_minimal','editorial_light','case_before_after','saas_dashboard'],
            'themes'=>['cotativa_navy','clean_light','enterprise_blue','ocean_blue'],
            'energy'=>'medium','seconds'=>4.25,'voice'=>'consultiva_estrategica','music'=>'business_growth','bpm'=>104,
        ],
    ];
    $cfg=$maps[$archetype]??$maps['growth_consultative'];

    $goals=implode(' ',adm_radar_video_dna_list($profile['business_goals']??[]));
    $goalText=mb_strtolower($goals);
    $ctaGoal='conversation';
    $ctaHeadline='Transforme presença digital em oportunidade real.';
    if(preg_match('/agendar|agenda|consulta|reuni[aã]o/u',$goalText)){
        $ctaGoal='booking';$ctaHeadline='Crie um caminho mais claro até o agendamento.';
    }elseif(preg_match('/or[cç]amento|cota[cç][aã]o/u',$goalText)){
        $ctaGoal='quote';$ctaHeadline='Transforme procura em pedidos de orçamento melhores.';
    }elseif(preg_match('/venda|pedido|comprar|cliente/u',$goalText)){
        $ctaGoal='sales';$ctaHeadline='Transforme interesse em oportunidades de venda.';
    }elseif(preg_match('/autoridade|reputa[cç][aã]o|confian[cç]a/u',$goalText)){
        $ctaGoal='authority';$ctaHeadline='Construa uma presença que transmita confiança antes do contato.';
    }

    return [
        'version'=>'category-dna-video-director-1',
        'source'=>'editorial_category_dna',
        'category_slug'=>(string)($dna['category_slug']??''),
        'category_name'=>$categoryName,
        'dna_quality_score'=>(int)($dna['quality_score']??0),
        'motion_quality_tier'=>'premium_target',
        'archetype'=>$archetype,
        'energy'=>$cfg['energy'],
        'preferred_styles'=>$cfg['styles'],
        'preferred_templates'=>$cfg['templates'],
        'preferred_themes'=>$cfg['themes'],
        'seconds_per_scene'=>(float)$cfg['seconds'],
        'text_hold_ratio'=>0.82,
        'cta_goal'=>$ctaGoal,
        'cta_headline'=>$ctaHeadline,
        'audio'=>[
            'direction_enabled'=>true,
            'render_enabled'=>false,
            'profile'=>'dna_audio_direction_v1',
            'voice_profile'=>$cfg['voice'],
            'music_profile'=>$cfg['music'],
            'target_bpm'=>(int)$cfg['bpm'],
            'duck_music_under_voice'=>true,
            'sync_motion_to_beats'=>true,
            'sfx_profile'=>$archetype==='conversion'?'punch_clean':($archetype==='tech_product'?'digital_precision':'subtle_premium'),
            'render_status'=>'direction_ready_not_rendering',
        ],
    ];
}

function adm_radar_video_dna_pick(array $profile,string $key,string $seed,string $fallback=''): string
{
    $items=adm_radar_video_dna_list($profile[$key]??[]);
    if(!$items) return $fallback;
    return $items[abs((int)crc32($seed.'|'.$key))%count($items)];
}

function adm_radar_video_dna_storyboard(array $dna,array $director,array $article,string $seed): array
{
    $profile=is_array($dna['profile']??null)?$dna['profile']:[];
    $categoryName=trim((string)($dna['category_name']??'Negócios'));
    $summary=adm_radar_video_motion_excerpt((string)($profile['category_summary']??''),155);
    $goal=adm_radar_video_dna_pick($profile,'business_goals',$seed,'Crescer com uma presença digital mais forte.');
    $pain=adm_radar_video_dna_pick($profile,'common_pains',$seed,'A presença digital nem sempre acompanha a qualidade do negócio.');
    $failure=adm_radar_video_dna_pick($profile,'digital_failures',$seed,'Canais desconectados reduzem clareza e oportunidades.');
    $impact=adm_radar_video_dna_pick($profile,'business_impacts',$seed,'O cliente encontra mais atrito antes de entrar em contato.');
    $objection=adm_radar_video_dna_pick($profile,'buyer_objections',$seed,'Confiança e clareza influenciam a decisão.');
    $solution=adm_radar_video_dna_pick($profile,'solution_priorities',$seed,'Organizar site, busca, conteúdo e conversão por prioridade.');
    $articleAngle=trim((string)($article['social_angle']??''));
    $cta=(string)($director['cta_headline']??'Transforme presença digital em oportunidade real.');
    $hold=(float)($director['seconds_per_scene']??4.2);

    $raw=[
        ['kind'=>'hook','label'=>'DNA DO NICHO','headline'=>$goal,'body'=>$summary!==''?$summary:$articleAngle,'icon'=>'target','role'=>'business_goal'],
        ['kind'=>'friction','label'=>'DESAFIO','headline'=>$pain,'body'=>$failure,'icon'=>'search','role'=>'pain'],
        ['kind'=>'signal','label'=>'IMPACTO','headline'=>$impact,'body'=>$objection,'icon'=>'chart','role'=>'business_impact'],
        ['kind'=>'solution','label'=>'ESTRATÉGIA','headline'=>$solution,'body'=>$articleAngle!==''?$articleAngle:'A estratégia muda conforme o momento, a intenção e a prioridade comercial do negócio.','icon'=>'workflow','role'=>'solution'],
        ['kind'=>'cta','label'=>'COTATIVA','headline'=>$cta,'body'=>'Estratégia digital orientada pelo DNA de '.$categoryName.'.','icon'=>'rocket','role'=>'cta'],
    ];

    $scenes=[];
    foreach($raw as $i=>$scene){
        $headline=adm_radar_video_motion_excerpt((string)$scene['headline'],92);
        $body=adm_radar_video_motion_excerpt((string)$scene['body'],155);
        $words=preg_split('/\s+/u',$headline)?:[];
        $scenes[]=[
            'kind'=>$scene['kind'],
            'label'=>$scene['label'],
            'eyebrow'=>'DNA COTATIVA · '.$categoryName,
            'headline'=>$headline,
            'body'=>$body,
            'accent'=>implode(' ',array_slice($words,0,min(4,count($words)))),
            'icon'=>adm_radar_video_scene_icon($headline,$body,$categoryName)?:$scene['icon'],
            'dna_role'=>$scene['role'],
            'hold_seconds'=>$hold,
            'text_hold_ratio'=>(float)($director['text_hold_ratio']??0.82),
            'audio_cue'=>$i===0?'hook':($i===4?'brand_close':'beat_sync'),
        ];
    }
    return $scenes;
}

function adm_radar_video_motion_excerpt(string $text,int $limit=165): string
{
    $text=trim((string)preg_replace('/\s+/u',' ',$text));
    if($text===''||mb_strlen($text)<=$limit) return $text;

    $sentences=preg_split('/(?<=[.!?])\s+/u',$text)?:[];
    $out='';
    foreach($sentences as $sentence){
        $sentence=trim($sentence);
        if($sentence==='') continue;
        $candidate=$out===''?$sentence:$out.' '.$sentence;
        if(mb_strlen($candidate)>$limit) break;
        $out=$candidate;
    }
    if($out!=='') return $out;

    $cut=mb_substr($text,0,$limit);
    $space=mb_strrpos($cut,' ');
    if($space!==false&&$space>$limit*0.65) $cut=mb_substr($cut,0,$space);
    return rtrim($cut," ,;:-").'…';
}

function adm_radar_video_style_catalog(): array
{
    return [
        'enterprise_glow'=>['label'=>'Enterprise Glow','tone'=>'premium_corporate'],
        'poster_glow'=>['label'=>'Poster Glow','tone'=>'bold_editorial'],
        'performance_ad'=>['label'=>'Performance Ad','tone'=>'conversion'],
        'ui_mockup_flow'=>['label'=>'UI / Mockup Flow','tone'=>'product_interface'],
    ];
}

function adm_radar_video_master_template_catalog(): array
{
    return [
        'saas_dashboard'=>['label'=>'SaaS Dashboard','family'=>'product_ui','energy'=>'medium','structure'=>'browser_dashboard_integrations'],
        'editorial_light'=>['label'=>'Editorial Premium','family'=>'editorial','energy'=>'calm_bold','structure'=>'magazine_columns_quote_timeline'],
        'dark_neon_tech'=>['label'=>'Dark Neon Tech','family'=>'tech','energy'=>'medium_high','structure'=>'terminal_network_hud'],
        'corporate_minimal'=>['label'=>'Corporate Minimal','family'=>'corporate','energy'=>'calm','structure'=>'clean_services_metrics_process'],
        'performance_ads'=>['label'=>'Performance Ads','family'=>'performance','energy'=>'high','structure'=>'bold_ad_metrics_funnel'],
        'social_cards'=>['label'=>'Social Cards','family'=>'social','energy'=>'medium_high','structure'=>'stacked_feed_chat_cards'],
        'case_before_after'=>['label'=>'Case Before / After','family'=>'case','energy'=>'medium','structure'=>'split_before_after_results'],
        'explainer_vertical'=>['label'=>'Explainer Vertical','family'=>'educational','energy'=>'medium','structure'=>'numbered_steps_diagram_checklist'],
    ];
}

function adm_radar_video_theme_catalog(): array
{
    return [
        'enterprise_blue'=>[
            'label'=>'Enterprise Blue','mode'=>'dark',
            'colors'=>['bg'=>'#061625','bg2'=>'#0B263A','surface'=>'#102F46','surface2'=>'#173D58','primary'=>'#3B82F6','accent'=>'#7DD3FC','text'=>'#F7FBFF','muted'=>'#B6CBD9','line'=>'rgba(125,211,252,.20)'],
        ],
        'ocean_blue'=>[
            'label'=>'Ocean Blue','mode'=>'dark',
            'colors'=>['bg'=>'#041B2D','bg2'=>'#063653','surface'=>'#0A4567','surface2'=>'#0D587B','primary'=>'#00A3FF','accent'=>'#47D7FF','text'=>'#F4FBFF','muted'=>'#A9CEDF','line'=>'rgba(71,215,255,.22)'],
        ],
        'cotativa_navy'=>[
            'label'=>'Cotativa Navy','mode'=>'dark',
            'colors'=>['bg'=>'#071520','bg2'=>'#0A2233','surface'=>'#123247','surface2'=>'#19445F','primary'=>'#2E6D98','accent'=>'#4EDC84','text'=>'#F7FAFB','muted'=>'#AFC2CE','line'=>'rgba(78,220,132,.20)'],
        ],
        'emerald_green'=>[
            'label'=>'Emerald Green','mode'=>'dark',
            'colors'=>['bg'=>'#071B17','bg2'=>'#0D2B24','surface'=>'#123B31','surface2'=>'#195244','primary'=>'#38D996','accent'=>'#87F2C3','text'=>'#F5FFFB','muted'=>'#B2D5C8','line'=>'rgba(135,242,195,.20)'],
        ],
        'clean_light'=>[
            'label'=>'Clean Light','mode'=>'light',
            'colors'=>['bg'=>'#F4F7FB','bg2'=>'#EAF0F7','surface'=>'#FFFFFF','surface2'=>'#E5EEF8','primary'=>'#1E5AA8','accent'=>'#0EA5E9','text'=>'#0D1B2A','muted'=>'#5E7182','line'=>'rgba(13,27,42,.12)'],
        ],
        'graphite_cyan'=>[
            'label'=>'Graphite Cyan','mode'=>'dark',
            'colors'=>['bg'=>'#101317','bg2'=>'#171D23','surface'=>'#1D252D','surface2'=>'#26323C','primary'=>'#26C6DA','accent'=>'#8BE9FD','text'=>'#F8FAFC','muted'=>'#A7B1BC','line'=>'rgba(139,233,253,.18)'],
        ],
    ];
}

function adm_radar_video_icon_pack_catalog(): array
{
    return [
        'lucide'=>['label'=>'Lucide','repository'=>'lucide-icons/lucide'],
        'tabler'=>['label'=>'Tabler Icons','repository'=>'tabler/tabler-icons'],
        'phosphor'=>['label'=>'Phosphor','repository'=>'phosphor-icons/core'],
        'heroicons'=>['label'=>'Heroicons','repository'=>'tailwindlabs/heroicons'],
        'carbon'=>['label'=>'Carbon Icons','repository'=>'carbon-design-system/carbon'],
    ];
}

function adm_radar_video_choose_template(array $article,string $slug): string
{
    $catalog=adm_radar_video_master_template_catalog();
    $forced=trim((string)adm_setting('radar_video_master_template_mode','auto'));
    if($forced!==''&&$forced!=='auto'&&isset($catalog[$forced])) return $forced;

    $director=is_array($article['_video_dna']??null)?$article['_video_dna']:[];
    $pool=array_values(array_filter((array)($director['preferred_templates']??[]),static fn($x)=>isset($catalog[(string)$x])));

    if(!$pool){
        $text=mb_strtolower(trim(
            (string)($article['title']??'').' '.
            (string)($article['description']??'').' '.
            (string)($article['category']??'')
        ));
        $pool=['corporate_minimal','saas_dashboard','editorial_light','explainer_vertical'];
        if(preg_match('/an[uú]ncio|ads|campanha|lead|venda|convers[aã]o|oferta|aquisi[cç][aã]o/u',$text)){
            $pool=['performance_ads','case_before_after','saas_dashboard','social_cards'];
        }elseif(preg_match('/instagram|facebook|social|whatsapp|mensag|engaj|comunidade/u',$text)){
            $pool=['social_cards','performance_ads','editorial_light','explainer_vertical'];
        }elseif(preg_match('/case|resultado|antes|depois|crescimento|melhora|transforma[cç][aã]o/u',$text)){
            $pool=['case_before_after','corporate_minimal','performance_ads','editorial_light'];
        }elseif(preg_match('/como|guia|explica|aprenda|passo|erro|dica|entenda|checklist/u',$text)){
            $pool=['explainer_vertical','editorial_light','corporate_minimal','saas_dashboard'];
        }elseif(preg_match('/ia|intelig[eê]ncia artificial|automa[cç][aã]o|tecnologia|dados|api|sistema|software/u',$text)){
            $pool=['dark_neon_tech','saas_dashboard','explainer_vertical','corporate_minimal'];
        }elseif(preg_match('/google|seo|site|analytics|tr[aá]fego|busca|maps|perfil|landing/u',$text)){
            $pool=['saas_dashboard','corporate_minimal','explainer_vertical','case_before_after'];
        }elseif(preg_match('/marca|presen[cç]a|posicionamento|branding|autoridade|reputa[cç][aã]o|conte[uú]do/u',$text)){
            $pool=['editorial_light','corporate_minimal','social_cards','case_before_after'];
        }
    }

    $recent=[];
    try{
        $recent=adm_db()->query("SELECT video_template FROM radar_content_meta
            WHERE COALESCE(video_template,'')<>'' AND video_requested_at IS NOT NULL
            ORDER BY video_requested_at DESC LIMIT 4")->fetchAll(PDO::FETCH_COLUMN)?:[];
    }catch(Throwable){}

    $recentFamilies=[];
    foreach($recent as $used){
        $family=(string)($catalog[(string)$used]['family']??'');
        if($family!=='') $recentFamilies[]=$family;
    }

    $offset=abs((int)crc32($slug.'|'.date('Y-m-d-H')))%max(1,count($pool));
    $ordered=[];
    for($i=0;$i<count($pool);$i++) $ordered[]=$pool[($offset+$i)%count($pool)];

    foreach($ordered as $pick){
        $family=(string)($catalog[$pick]['family']??'');
        if(!in_array($pick,$recent,true)&&!in_array($family,$recentFamilies,true)) return $pick;
    }
    foreach($ordered as $pick){
        if(!in_array($pick,$recent,true)) return $pick;
    }
    return $ordered[0]??'corporate_minimal';
}

function adm_radar_video_choose_theme(array $article,string $slug,string $templateId): string
{
    $catalog=adm_radar_video_theme_catalog();
    $forced=trim((string)adm_setting('radar_video_theme_mode','auto'));
    if($forced!==''&&$forced!=='auto'&&isset($catalog[$forced])) return $forced;

    $director=is_array($article['_video_dna']??null)?$article['_video_dna']:[];
    $dnaPool=array_values(array_filter((array)($director['preferred_themes']??[]),static fn($x)=>isset($catalog[(string)$x])));

    $pools=[
        'saas_dashboard'=>['enterprise_blue','ocean_blue','cotativa_navy','graphite_cyan'],
        'editorial_light'=>['clean_light','enterprise_blue','ocean_blue'],
        'dark_neon_tech'=>['graphite_cyan','ocean_blue','enterprise_blue'],
        'corporate_minimal'=>['clean_light','enterprise_blue','cotativa_navy'],
        'performance_ads'=>['ocean_blue','graphite_cyan','cotativa_navy','emerald_green'],
        'social_cards'=>['ocean_blue','emerald_green','clean_light','cotativa_navy'],
        'case_before_after'=>['enterprise_blue','clean_light','cotativa_navy','ocean_blue'],
        'explainer_vertical'=>['clean_light','enterprise_blue','ocean_blue','emerald_green'],
    ];
    $pool=$dnaPool?:($pools[$templateId]??array_keys($catalog));

    $recent=[];
    try{
        $recent=adm_db()->query("SELECT video_theme FROM radar_content_meta
            WHERE COALESCE(video_theme,'')<>'' AND video_requested_at IS NOT NULL
            ORDER BY video_requested_at DESC LIMIT 3")->fetchAll(PDO::FETCH_COLUMN)?:[];
    }catch(Throwable){}

    $offset=abs((int)crc32($slug.'|'.$templateId.'|dna-theme'))%max(1,count($pool));
    for($i=0;$i<count($pool);$i++){
        $pick=$pool[($offset+$i)%count($pool)];
        if(isset($catalog[$pick])&&!in_array($pick,$recent,true)) return $pick;
    }
    return $pool[$offset]??'enterprise_blue';
}

function adm_radar_video_choose_icon_pack(string $slug,string $templateId): string
{
    $catalog=adm_radar_video_icon_pack_catalog();
    $forced=trim((string)adm_setting('radar_video_icon_pack_mode','auto'));
    if($forced!==''&&$forced!=='auto'&&isset($catalog[$forced])) return $forced;

    $pools=[
        'saas_dashboard'=>['lucide','tabler','carbon'],
        'editorial_light'=>['heroicons','lucide','tabler'],
        'dark_neon_tech'=>['carbon','lucide','tabler'],
        'corporate_minimal'=>['heroicons','tabler','lucide'],
        'performance_ads'=>['phosphor','carbon','tabler'],
        'social_cards'=>['phosphor','lucide','tabler'],
        'case_before_after'=>['heroicons','lucide','tabler'],
        'explainer_vertical'=>['tabler','lucide','phosphor'],
    ];
    $pool=$pools[$templateId]??array_keys($catalog);

    $recent=[];
    try{
        $recent=adm_db()->query("SELECT video_icon_pack FROM radar_content_meta
            WHERE COALESCE(video_icon_pack,'')<>'' AND video_requested_at IS NOT NULL
            ORDER BY video_requested_at DESC LIMIT 2")->fetchAll(PDO::FETCH_COLUMN)?:[];
    }catch(Throwable){}

    $offset=abs((int)crc32($slug.'|'.$templateId.'|icons'))%max(1,count($pool));
    for($i=0;$i<count($pool);$i++){
        $pick=$pool[($offset+$i)%count($pool)];
        if(isset($catalog[$pick])&&!in_array($pick,$recent,true)) return $pick;
    }
    return $pool[$offset]??'lucide';
}

function adm_radar_video_master_template_payload(string $id): array
{
    $catalog=adm_radar_video_master_template_catalog();
    if(!isset($catalog[$id])) $id='corporate_minimal';
    return ['id'=>$id,'version'=>'real-template-2']+$catalog[$id]+[
        'architecture'=>'independent_scene_dom',
        'adaptation'=>'cotativa_native',
        'third_party_brand_assets'=>false,
    ];
}

function adm_radar_video_theme_payload(string $id): array
{
    $catalog=adm_radar_video_theme_catalog();
    if(!isset($catalog[$id])) $id='enterprise_blue';
    return ['id'=>$id,'version'=>'real-theme-1']+$catalog[$id];
}

function adm_radar_video_icon_pack_payload(string $id): array
{
    $catalog=adm_radar_video_icon_pack_catalog();
    if(!isset($catalog[$id])) $id='lucide';
    return ['id'=>$id,'version'=>'icon-router-1']+$catalog[$id];
}

function adm_radar_video_watermark_payload(): array
{
    $enabled=(bool)adm_setting('radar_video_watermark_enabled',true);
    $mode=trim((string)adm_setting('radar_video_watermark_mode','subtle'));
    $variant=trim((string)adm_setting('radar_video_watermark_variant','auto'));
    if(!in_array($mode,['off','subtle','medium','brand_heavy'],true)) $mode='subtle';
    if(!in_array($variant,['auto','full_logo','symbol','wordmark'],true)) $variant='auto';
    return [
        'enabled'=>$enabled&&$mode!=='off',
        'mode'=>$enabled?$mode:'off',
        'variant'=>$variant,
        'position'=>'center',
        'version'=>'watermark-1',
        'brand'=>'cotativa',
        'asset'=>'assets/brand/cotativa-horizontal.webp',
        'adaptive_theme'=>true,
    ];
}

function adm_radar_video_choose_style(array $article,string $slug): string
{
    $catalog=adm_radar_video_style_catalog();
    $forced=trim((string)adm_setting('radar_video_creative_mode','auto'));
    if($forced!==''&&$forced!=='auto'&&isset($catalog[$forced])) return $forced;

    $director=is_array($article['_video_dna']??null)?$article['_video_dna']:[];
    $preferred=array_values(array_filter((array)($director['preferred_styles']??[]),static fn($x)=>isset($catalog[(string)$x])));
    $candidate=$preferred[0]??'';

    if($candidate===''){
        $text=mb_strtolower(trim(
            (string)($article['title']??'').' '.
            (string)($article['description']??'').' '.
            (string)($article['category']??'')
        ));
        $candidate='enterprise_glow';
        if(preg_match('/an[uú]ncio|ads|campanha|lead|venda|convers[aã]o|whatsapp|cliente/u',$text)) $candidate='performance_ad';
        elseif(preg_match('/google|seo|site|analytics|tr[aá]fego|busca|maps|perfil/u',$text)) $candidate='ui_mockup_flow';
        elseif(preg_match('/marca|presen[cç]a|posicionamento|branding|autoridade/u',$text)) $candidate='poster_glow';
    }

    $recent=[];
    try{
        $recent=adm_db()->query("SELECT video_style FROM radar_content_meta
            WHERE COALESCE(video_style,'')<>'' AND video_requested_at IS NOT NULL
            ORDER BY video_requested_at DESC LIMIT 2")->fetchAll(PDO::FETCH_COLUMN)?:[];
    }catch(Throwable){}

    if(in_array($candidate,$recent,true)){
        $pool=$preferred?:array_keys($catalog);
        $offset=abs((int)crc32($slug.'|dna-style'))%max(1,count($pool));
        for($i=0;$i<count($pool);$i++){
            $pick=(string)$pool[($offset+$i)%count($pool)];
            if(isset($catalog[$pick])&&!in_array($pick,$recent,true)){
                $candidate=$pick;break;
            }
        }
    }
    return isset($catalog[$candidate])?$candidate:'enterprise_glow';
}

function adm_radar_video_motion_profile(string $style,array $director=[]): array
{
    $allShaders=[
        'domain-warp','ridged-burn','whip-pan','sdf-iris','ripple-waves',
        'gravitational-lens','cinematic-zoom','chromatic-split','glitch',
        'swirl-vortex','thermal-distortion','flash-through-white',
        'cross-warp-morph','light-leak',
    ];

    $profiles=[
        'enterprise_glow'=>[
            'profile'=>'cinematic_enterprise','energy'=>'medium','packs'=>['cinematic','ambient'],
            'shaders'=>['cinematic-zoom','light-leak'],
            'recipes'=>['camera-rig-depth-stack','dolly-push','depth-parallax','light-sweep-pass','glass-refraction','grain-overlay','soft-vignette-pulse','logo-brand-close'],
        ],
        'poster_glow'=>[
            'profile'=>'editorial_premium','energy'=>'calm_bold','packs'=>['editorial','ambient'],
            'shaders'=>['cross-warp-morph','light-leak'],
            'recipes'=>['particle-text-dissolve','split-word-rise','tracking-expand','masked-wipe','editorial-slide','blur-reveal','chromatic-edge','grain-overlay','logo-brand-close'],
        ],
        'performance_ad'=>[
            'profile'=>'performance_punch','energy'=>'high','packs'=>['performance'],
            'shaders'=>['whip-pan','glitch'],
            'recipes'=>['kinetic-type-swap','headline-punch','flash-cut','speed-ramp-punch','scanlines','chromatic-edge','cta-magnetic','card-stagger','metric-pop'],
        ],
        'ui_mockup_flow'=>[
            'profile'=>'product_ui_depth','energy'=>'medium_tech','packs'=>['product','ambient'],
            'shaders'=>['gravitational-lens','cross-warp-morph'],
            'recipes'=>['browser-device-stage','multi-device-splay','perspective-tilt','chart-story','animated-bar-chart','ui-focus-pulse','chat-cascade','parallax-device-dive','glass-refraction','depth-parallax','grain-overlay'],
        ],
    ];

    $selected=$profiles[$style]??$profiles['enterprise_glow'];
    $directorEnergy=trim((string)($director['energy']??''));
    $energy=$directorEnergy!==''?$directorEnergy:$selected['energy'];
    $duration=str_contains($energy,'high')?0.30:0.52;
    $seconds=max(3.5,min(5.5,(float)($director['seconds_per_scene']??4.2)));
    $boundaries=[$seconds*3,$seconds*4];
    $transitions=[];
    foreach($boundaries as $i=>$boundary){
        $transitions[]=[
            'time'=>round($boundary-($duration/2),3),
            'shader'=>$selected['shaders'][$i]??$selected['shaders'][0],
            'duration'=>$duration,
        ];
    }

    return [
        'version'=>'premium-motion-3-dna',
        'profile'=>$selected['profile'],
        'energy'=>$energy,
        'packs'=>$selected['packs'],
        'available_shaders'=>$allShaders,
        'scene_ids'=>['scene-2','scene-3','scene-4'],
        'transitions'=>$transitions,
        'recipes'=>$selected['recipes'],
        'dna_directed'=>!empty($director),
        'category_archetype'=>(string)($director['archetype']??''),
        'seconds_per_scene'=>$seconds,
        'text_hold_ratio'=>(float)($director['text_hold_ratio']??0.82),
        'audio_sync'=>[
            'enabled'=>!empty($director['audio']['render_enabled']),
            'target_bpm'=>(int)($director['audio']['target_bpm']??0),
            'sync_motion_to_beats'=>!empty($director['audio']['sync_motion_to_beats']),
        ],
        'sources'=>[
            'category_dna_video_director',
            'hyperframes_registry','hyperframes_shader_transitions','inematds_hyperframes',
            'video_shotcraft','remotion_ui_reference_patterns','rve_templates_reference_patterns',
        ],
    ];
}

function adm_radar_video_scene_icon(string $headline,string $body,string $category=''): string
{
    $text=mb_strtolower($headline.' '.$body.' '.$category);
    if(preg_match('/whatsapp|mensag|contato|conversa|chat/u',$text)) return 'brand-whatsapp';
    if(preg_match('/google/u',$text)) return 'brand-google';
    if(preg_match('/seo|indexa|org[aâ]nic|ranking/u',$text)) return 'seo';
    if(preg_match('/map|local|regi[aã]o|perfil da empresa/u',$text)) return 'map';
    if(preg_match('/an[uú]ncio|ads|campanha|m[ií]dia paga|publicidade/u',$text)) return 'ad';
    if(preg_match('/lead|cliente|p[uú]blico|pessoa|audi[eê]ncia/u',$text)) return 'users';
    if(preg_match('/meta|convers[aã]o|objetivo|alvo/u',$text)) return 'target';
    if(preg_match('/analytics|dado|m[eé]trica|gr[aá]fico/u',$text)) return 'chart';
    if(preg_match('/crescimento|crescer|resultado|evolu[cç][aã]o/u',$text)) return 'growth';
    if(preg_match('/site|p[aá]gina|landing|web/u',$text)) return 'laptop';
    if(preg_match('/busca|pesquisa|procur|encontr/u',$text)) return 'search';
    if(preg_match('/automa[cç][aã]o|fluxo|processo|integra[cç][aã]o/u',$text)) return 'workflow';
    if(preg_match('/ia|intelig[eê]ncia artificial|bot|agente/u',$text)) return 'robot';
    if(preg_match('/c[oó]digo|api|desenvolvimento|software/u',$text)) return 'code';
    if(preg_match('/seguran[cç]a|confian[cç]a|prote[cç][aã]o/u',$text)) return 'shield';
    if(preg_match('/ideia|estrat[eé]gia|insight|oportunidade/u',$text)) return 'lightbulb';
    if(preg_match('/empresa|neg[oó]cio|corporativo|institucional/u',$text)) return 'building';
    if(preg_match('/lan[cç]amento|come[cç]ar|ativar|acelerar/u',$text)) return 'rocket';
    if(preg_match('/engaj|social|instagram|facebook|conte[uú]do/u',$text)) return 'sparkles';
    return 'world';
}

function adm_radar_video_motion_storyboard(array $article): array
{
    $base=adm_radar_video_storyboard($article,true);
    $kinds=['hook','friction','signal','solution','cta'];
    $labels=['ABERTURA','PROBLEMA','SINAL','SOLUÇÃO','COTATIVA'];
    $category=trim((string)($article['category']??''));
    $scenes=[];
    foreach(array_values($base) as $i=>$scene){
        $headline=trim((string)($scene['headline']??''));
        $body=trim((string)($scene['body']??''));
        if($headline==='') continue;
        $words=preg_split('/\s+/u',$headline)?:[];
        $accent=implode(' ',array_slice($words,0,min(4,count($words))));
        $scenes[]=[
            'kind'=>$kinds[$i]??'insight',
            'label'=>$labels[$i]??('PONTO '.str_pad((string)($i+1),2,'0',STR_PAD_LEFT)),
            'eyebrow'=>(string)($scene['eyebrow']??'RADAR COTATIVA'),
            'headline'=>$headline,
            'body'=>adm_radar_video_motion_excerpt($body,155),
            'accent'=>$accent,
            'icon'=>adm_radar_video_scene_icon($headline,$body,$category),
        ];
    }
    return array_slice($scenes,0,5);
}

function adm_radar_video_conversion_director(array $article,array $dna=[],string $seed=''): array
{
    $title=trim((string)($article['title']??''));
    $description=trim((string)($article['description']??''));
    $angle=trim((string)($article['social_angle']??''));
    $category=trim((string)($article['category']??'Negócios'));
    $dnaProfile=is_array($dna['profile']??null)?$dna['profile']:[];
    $dnaText='';
    foreach(['business_goals','common_pains','digital_failures','business_impacts','search_intents','buyer_objections','solution_priorities'] as $key){
        $dnaText.=' '.implode(' ',adm_radar_video_dna_list($dnaProfile[$key]??[]));
    }
    $text=mb_strtolower($title.' '.$description.' '.$angle.' '.$category.' '.$dnaText);
    $count=static function(string $pattern,string $hay): int{
        $n=preg_match_all($pattern,$hay,$m); return is_int($n)?$n:0;
    };
    $intent=min(30,8*$count('/or[cç]amento|cota[cç][aã]o|comprar|contratar|empresa|servi[cç]o|cliente|lead|venda|whatsapp|contato/u',$text));
    $pain=min(20,5*$count('/problema|perdendo|erro|falha|n[aã]o aparece|concorrente|desperd[ií]cio|baixo|fraco|sem resultado/u',$text));
    $solution=min(20,5*$count('/google|site|seo|ads|tr[aá]fego|automa[cç][aã]o|marketing|perfil da empresa|landing|convers[aã]o/u',$text));
    $proof=min(15,5*$count('/resultado|crescimento|aument|reduz|melhor|case|dados|m[eé]trica/u',$text));
    $urgency=min(15,5*$count('/agora|hoje|antes|urgente|oportunidade|prioridade|competitiv|perdendo/u',$text));
    $score=max(35,min(100,35+$intent+$pain+$solution+$proof+$urgency));
    $tier=$score>=80?'critical':($score>=65?'high':'standard');
    $hook=$title!==''?$title:'Seu digital está trazendo clientes ou só ocupando espaço?';
    $cta='Fale com a Cotativa no WhatsApp e descubra onde sua empresa pode converter mais.';
    return [
        'version'=>'conversion-director-2',
        'source'=>$dna?'hybrid_article_dna':'commercial_content',
        'category_slug'=>(string)($dna['category_slug']??''),
        'category_name'=>(string)($dna['category_name']??$category),
        'dna_quality_score'=>(int)($dna['quality_score']??0),
        'archetype'=>'conversion',
        'conversion_score'=>$score,
        'priority_tier'=>$tier,
        'hook'=>$hook,
        'cta_goal'=>'whatsapp_lead',
        'cta_headline'=>$cta,
        'energy'=>$score>=80?'high_controlled':'medium_high',
        'preferred_styles'=>['performance_ad','enterprise_glow','ui_mockup_flow'],
        'preferred_templates'=>['performance_ads','case_before_after','social_cards','corporate_minimal'],
        'preferred_themes'=>['cotativa_navy','graphite_cyan','ocean_blue','emerald_green'],
        'seconds_per_scene'=>4.4,
        'text_hold_ratio'=>0.86,
        'audio'=>[
            'direction_enabled'=>true,'render_enabled'=>false,'profile'=>'conversion_audio_v2',
            'voice_profile'=>'comercial_consultiva','music_profile'=>'modern_business_drive',
            'target_bpm'=>112,'duck_music_under_voice'=>true,'sync_motion_to_beats'=>true,
            'sfx_profile'=>'punch_clean','render_status'=>'direction_ready_not_rendering',
        ],
    ];
}

function adm_radar_video_conversion_storyboard(array $article,array $director,array $dna=[]): array
{
    $title=adm_radar_video_motion_excerpt((string)($director['hook']??$article['title']??''),86);
    $description=adm_radar_video_motion_excerpt((string)($article['description']??$article['social_angle']??''),145);
    $category=trim((string)($director['category_name']??$article['category']??'Negócios'));
    $score=(int)($director['conversion_score']??0);
    $raw=[
        ['kind'=>'hook','label'=>'ATENÇÃO','headline'=>$title,'body'=>'Se o digital não gera procura, existe espaço para melhorar a estratégia.','icon'=>'target'],
        ['kind'=>'friction','label'=>'OPORTUNIDADE','headline'=>'Seu cliente já está procurando uma solução.','body'=>$description!==''?$description:'A diferença está em ser encontrado, transmitir confiança e facilitar o próximo passo.','icon'=>'search'],
        ['kind'=>'signal','label'=>'CONVERSÃO','headline'=>'Presença digital precisa virar oportunidade comercial.','body'=>'Site, Google, conteúdo e mídia devem trabalhar juntos para levar pessoas certas até o contato.','icon'=>'chart'],
        ['kind'=>'solution','label'=>'ESTRATÉGIA','headline'=>'A Cotativa conecta tecnologia, marketing e aquisição.','body'=>'Identificamos os gargalos e priorizamos ações capazes de gerar procura, leads e vendas.','icon'=>'workflow'],
        ['kind'=>'cta','label'=>'FALE COM A COTATIVA','headline'=>(string)($director['cta_headline']??'Fale com a Cotativa no WhatsApp.'),'body'=>'Quer descobrir onde sua empresa pode converter mais? Vamos conversar.','icon'=>'whatsapp'],
    ];
    $out=[];$hold=(float)($director['seconds_per_scene']??4.4);
    foreach($raw as $i=>$s){
        $words=preg_split('/\s+/u',(string)$s['headline'])?:[];
        $out[]=$s+[
            'eyebrow'=>'COTATIVA · '.$category,
            'accent'=>implode(' ',array_slice($words,0,min(4,count($words)))),
            'hold_seconds'=>$hold,'text_hold_ratio'=>(float)($director['text_hold_ratio']??0.86),
            'audio_cue'=>$i===0?'hook':($i===4?'brand_close':'beat_sync'),
            'conversion_score'=>$score,
        ];
    }
    return $out;
}

function adm_radar_video_motion_director_v2(array $article,array $dna=[],string $seed=''): array
{
    $title=trim((string)($article['title']??''));
    $description=trim((string)($article['description']??$article['social_angle']??''));
    $category=trim((string)($dna['category_name']??$article['category']??'Negócios'));
    $text=mb_strtolower($title.' '.$description.' '.$category);

    $topic='general';
    if(preg_match('/site|landing|website|p[aá]gina|webdesign|web design/u',$text)) $topic='site';
    elseif(preg_match('/google|seo|busca|pesquisa|procur|ranking|maps|perfil da empresa/u',$text)) $topic='search';
    elseif(preg_match('/an[uú]ncio|ads|campanha|m[ií]dia paga|tr[aá]fego pago|clique|cpc/u',$text)) $topic='ads';
    elseif(preg_match('/instagram|facebook|social|conte[uú]do|post|reels|engaj/u',$text)) $topic='social';
    elseif(preg_match('/local|bairro|cidade|regi[aã]o|mapa|maps|perfil da empresa/u',$text)) $topic='local';
    elseif(preg_match('/automa[cç][aã]o|ia|intelig[eê]ncia artificial|agente|processo|fluxo/u',$text)) $topic='automation';
    elseif(preg_match('/marca|branding|identidade|logotipo|posicionamento|reputa[cç][aã]o/u',$text)) $topic='brand';

    $density=mb_strlen($title)+mb_strlen($description);
    $sceneCount=$density<55?3:($density<115?4:($density>240?6:5));
    if(in_array($topic,['site','search'],true)) $sceneCount=max(5,$sceneCount);
    $sceneCount=max(3,min(6,$sceneCount));

    $commercialSignals=preg_match_all('/or[cç]amento|cota[cç][aã]o|comprar|contratar|cliente|lead|venda|whatsapp|contato|google|site|seo|ads|marketing|convers[aã]o/u',$text,$m);
    $commercialSignals=is_int($commercialSignals)?$commercialSignals:0;
    $energy=$commercialSignals>=4?'high_controlled':'medium_high';

    $grammar=[
        ['role'=>'hook','composition'=>'direct_statement','entrance'=>'split_word_rise','action'=>'hold_focus','bridge'=>'accent_word_to_line','camera'=>'dolly_push'],
        ['role'=>'tension','composition'=>'direct_question','entrance'=>'clip_reveal','action'=>'question_hold','bridge'=>'accent_word_to_line','camera'=>'lateral_parallax'],
        ['role'=>'progression','composition'=>'direct_sequence','entrance'=>'split_word_rise','action'=>'sequence_build','bridge'=>'line_to_chart_axis','camera'=>'depth_stack'],
        ['role'=>'reveal','composition'=>'direct_reveal','entrance'=>'clip_reveal','action'=>'reveal_focus','bridge'=>'accent_word_to_line','camera'=>'dolly_push'],
        ['role'=>'action','composition'=>'direct_statement','entrance'=>'split_word_rise','action'=>'action_focus','bridge'=>'frame_to_brand_shape','camera'=>'orbit_micro'],
        ['role'=>'cta','composition'=>'brand_lockup','entrance'=>'brand_shape_reveal','action'=>'cta_magnetic','bridge'=>'logo_close','camera'=>'dolly_pull'],
    ];

    return [
        'version'=>'cotativa-motion-director-v2',
        'director'=>'cotativa_motion_director_v2',
        'status'=>'primary',
        'legacy_director'=>'retired',
        'source'=>$dna?'article_plus_business_dna':'article',
        'category_slug'=>(string)($dna['category_slug']??''),
        'category_name'=>$category,
        'dna_quality_score'=>(int)($dna['quality_score']??0),
        'direction_model'=>'motion_first',
        'narrative_model'=>'retention_ladder_v1',
        'topic'=>$topic,
        'scene_count'=>$sceneCount,
        'duration_range_seconds'=>[8,30],
        'continuity'=>'object_bridge',
        'energy'=>$energy,
        'seconds_per_scene'=>2.65,
        'cta_goal'=>'whatsapp_lead',
        'archetype'=>'retention_'.$topic,
        'audio'=>[
            'direction_enabled'=>true,'render_enabled'=>false,'profile'=>'motion_v2_audio_direction',
            'voice_profile'=>'comercial_consultiva','music_profile'=>'modern_business_drive',
            'target_bpm'=>112,'duck_music_under_voice'=>true,'sync_motion_to_beats'=>true,
            'render_status'=>'direction_ready_not_rendering',
        ],
        'scene_grammar'=>$grammar,
        'rules'=>[
            'template_is_not_director'=>true,
            'scene_owns_timeline'=>true,
            'relative_timing'=>true,
            'exclusive_scene_window'=>true,
            'continuous_visual_bridge'=>true,
            'motion_before_decoration'=>true,
            'typography_first'=>true,
            'support_visuals_only'=>true,
            'direct_message_before_metaphor'=>true,
            'avoid_slide_language'=>true,
            'avoid_fake_ui'=>true,
            'no_fake_metrics'=>true,
            'legacy_storyboard_allowed'=>false,
            'max_body_chars'=>76,
            'max_hook_chars'=>72,
            'min_scenes'=>3,
            'max_scenes'=>6,
            'min_duration_seconds'=>8,
            'max_duration_seconds'=>30,
            'social_safe_zone'=>'vertical_9_16',
        ],
    ];
}

function adm_radar_video_motion_director_v2_scenes(array $article,array $director,array $dna=[]): array
{
    $title=adm_radar_video_motion_excerpt((string)($article['title']??''),72);
    $description=adm_radar_video_motion_excerpt((string)($article['description']??$article['social_angle']??''),76);
    $category=trim((string)($director['category_name']??$article['category']??'Negócios'));
    $topic=(string)($director['topic']??'general');
    $sceneCount=max(3,min(6,(int)($director['scene_count']??5)));

    $patterns=[
        'site'=>[
            'hook'=>['headline'=>'Seu site está bonito.','body'=>''],
            'tension'=>['headline'=>'Mas ele conduz?','body'=>''],
            'progression'=>['headline'=>'Clareza. Confiança. Ação.','body'=>''],
            'reveal'=>['headline'=>'Visita sem caminho vira oportunidade perdida.','body'=>$description],
            'action'=>['headline'=>'Seu site precisa levar ao próximo passo.','body'=>''],
            'cta'=>['headline'=>'Transforme visitas em conversas.','body'=>'Fale com a Cotativa no WhatsApp.'],
        ],
        'search'=>[
            'hook'=>['headline'=>'Seu cliente pesquisou.','body'=>''],
            'tension'=>['headline'=>'Ele encontrou você?','body'=>''],
            'progression'=>['headline'=>'Ou encontrou o seu concorrente?','body'=>''],
            'reveal'=>['headline'=>'Se você não aparece, alguém ocupa esse espaço.','body'=>$description],
            'action'=>['headline'=>'Apareça onde a decisão começa.','body'=>''],
            'cta'=>['headline'=>'Transforme busca em conversa.','body'=>'Fale com a Cotativa no WhatsApp.'],
        ],
        'ads'=>[
            'hook'=>['headline'=>'Você pagou pelo clique.','body'=>''],
            'tension'=>['headline'=>'E depois?','body'=>''],
            'progression'=>['headline'=>'Clique sem caminho não vira conversa.','body'=>''],
            'reveal'=>['headline'=>'Anúncio precisa encontrar uma experiência preparada.','body'=>$description],
            'action'=>['headline'=>'Cada etapa deve conduzir ao próximo passo.','body'=>''],
            'cta'=>['headline'=>'Transforme mídia em oportunidade.','body'=>'Fale com a Cotativa no WhatsApp.'],
        ],
        'social'=>[
            'hook'=>['headline'=>'Postar não é o mesmo que ser lembrado.','body'=>''],
            'tension'=>['headline'=>'Seu conteúdo leva a algum lugar?','body'=>''],
            'progression'=>['headline'=>'Atenção sem direção acaba no próximo scroll.','body'=>''],
            'reveal'=>['headline'=>'Conteúdo precisa construir interesse e próximo passo.','body'=>$description],
            'action'=>['headline'=>'Faça cada peça trabalhar pela conversa.','body'=>''],
            'cta'=>['headline'=>'Transforme conteúdo em oportunidade.','body'=>'Fale com a Cotativa no WhatsApp.'],
        ],
        'local'=>[
            'hook'=>['headline'=>'Seu cliente está perto.','body'=>''],
            'tension'=>['headline'=>'Ele encontra sua empresa?','body'=>''],
            'progression'=>['headline'=>'Ou encontra outra primeiro?','body'=>''],
            'reveal'=>['headline'=>'Presença local começa antes do contato.','body'=>$description],
            'action'=>['headline'=>'Esteja visível quando a intenção aparece.','body'=>''],
            'cta'=>['headline'=>'Transforme busca local em conversa.','body'=>'Fale com a Cotativa no WhatsApp.'],
        ],
        'automation'=>[
            'hook'=>['headline'=>'Você ainda faz isso manualmente?','body'=>''],
            'tension'=>['headline'=>'Quanto da sua rotina se repete?','body'=>''],
            'progression'=>['headline'=>'Repetição ocupa tempo que poderia mover o negócio.','body'=>''],
            'reveal'=>['headline'=>'Automação deve tirar atrito do caminho.','body'=>$description],
            'action'=>['headline'=>'Tecnologia precisa liberar sua operação.','body'=>''],
            'cta'=>['headline'=>'Use tecnologia para vender melhor.','body'=>'Fale com a Cotativa no WhatsApp.'],
        ],
        'brand'=>[
            'hook'=>['headline'=>'Sua empresa pode ser boa.','body'=>''],
            'tension'=>['headline'=>'Mas ela parece boa antes do contato?','body'=>''],
            'progression'=>['headline'=>'Marca também comunica confiança.','body'=>''],
            'reveal'=>['headline'=>'Posicionamento começa antes da primeira conversa.','body'=>$description],
            'action'=>['headline'=>'Faça sua presença refletir o valor do negócio.','body'=>''],
            'cta'=>['headline'=>'Transforme percepção em oportunidade.','body'=>'Fale com a Cotativa no WhatsApp.'],
        ],
        'general'=>[
            'hook'=>['headline'=>$title!==''?$title:'Seu digital está trabalhando?','body'=>''],
            'tension'=>['headline'=>'Ou só está online?','body'=>''],
            'progression'=>['headline'=>'Presença sem direção ocupa espaço, mas não conduz.','body'=>''],
            'reveal'=>['headline'=>'Cada ponto de contato precisa levar ao próximo passo.','body'=>$description],
            'action'=>['headline'=>'Tecnologia só faz sentido quando ajuda o negócio a vender.','body'=>''],
            'cta'=>['headline'=>'Transforme presença digital em conversa.','body'=>'Fale com a Cotativa no WhatsApp.'],
        ],
    ];

    $pattern=$patterns[$topic]??$patterns['general'];
    $roleSets=[
        3=>['hook','reveal','cta'],
        4=>['hook','tension','reveal','cta'],
        5=>['hook','tension','progression','reveal','cta'],
        6=>['hook','tension','progression','reveal','action','cta'],
    ];
    $roles=$roleSets[$sceneCount]??$roleSets[5];

    $grammarByRole=[];
    foreach((array)($director['scene_grammar']??[]) as $g){
        if(is_array($g)&&!empty($g['role'])) $grammarByRole[(string)$g['role']]=$g;
    }

    $baseHold=[
        'hook'=>2.05,'tension'=>2.00,'progression'=>2.25,
        'reveal'=>2.55,'action'=>2.35,'cta'=>2.90,
    ];
    $out=[];
    foreach($roles as $i=>$role){
        $item=(array)($pattern[$role]??[]);
        $headline=adm_radar_video_motion_excerpt((string)($item['headline']??''),72);
        $body=adm_radar_video_motion_excerpt((string)($item['body']??''),76);
        $g=(array)($grammarByRole[$role]??[]);
        $length=mb_strlen($headline)+(int)round(mb_strlen($body)*0.45);
        $extra=max(0.0,min(0.85,($length-42)/95));
        $hold=max(1.8,min(4.6,(float)($baseHold[$role]??2.35)+$extra));
        $words=preg_split('/\\s+/u',$headline)?:[];

        $scene=[
            'kind'=>$role==='tension'?'friction':($role==='progression'?'signal':($role==='reveal'?'reveal':$role)),
            'role'=>$role,
            'label'=>$role==='hook'?'COTATIVA':($role==='cta'?'COTATIVA':''),
            'eyebrow'=>'',
            'headline'=>$headline,
            'body'=>$body,
            'accent'=>implode(' ',array_slice($words,0,min(4,count($words)))),
            'icon'=>$role==='cta'?'brand-whatsapp':adm_radar_video_scene_icon($headline,$body,$category),
            'hold_seconds'=>round($hold,2),
            'text_hold_ratio'=>0.88,
            'audio_cue'=>$role==='hook'?'hook':($role==='cta'?'brand_close':'beat_sync'),
            'motion_direction'=>[
                'composition'=>(string)($g['composition']??($role==='cta'?'brand_lockup':'direct_statement')),
                'entrance'=>(string)($g['entrance']??'split_word_rise'),
                'action'=>(string)($g['action']??'hold_focus'),
                'bridge'=>(string)($g['bridge']??'accent_word_to_line'),
                'camera'=>(string)($g['camera']??'dolly_push'),
                'timeline'=>'relative',
                'continuity_token'=>$role==='cta'?'brand_close':'retention_'.$role,
            ],
            'director'=>'cotativa_motion_director_v2',
        ];
        $out[]=$scene;
    }

    $total=array_sum(array_map(static fn($s)=>(float)($s['hold_seconds']??0),$out));
    if($total<8.0 && $out){
        $last=count($out)-1;
        $out[$last]['hold_seconds']=round((float)$out[$last]['hold_seconds']+(8.0-$total),2);
    }elseif($total>30.0 && $out){
        $factor=30.0/$total;
        foreach($out as &$scene){
            $scene['hold_seconds']=round(max(1.8,(float)$scene['hold_seconds']*$factor),2);
        }
        unset($scene);
    }

    return $out;
}

function adm_radar_video_motion_profile_v2(array $director,array $scenes=[]): array
{
    $ids=[];
    foreach(array_keys($scenes) as $i) $ids[]='scene-'.$i;
    $holds=array_map(static fn($s)=>(float)($s['hold_seconds']??0),$scenes);
    $avg=$holds?array_sum($holds)/count($holds):(float)($director['seconds_per_scene']??2.65);

    return [
        'version'=>'cotativa-motion-runtime-v2',
        'director'=>'cotativa_motion_director_v2',
        'profile'=>'motion_first_retention',
        'narrative_model'=>(string)($director['narrative_model']??'retention_ladder_v1'),
        'energy'=>(string)($director['energy']??'medium_high'),
        'timing'=>'scene_relative_variable',
        'continuity'=>'object_bridge',
        'seconds_per_scene'=>round($avg,3),
        'recipes'=>[],
        'packs'=>[],
        'runtime_policy'=>'director_exclusive',
        'scene_ids'=>$ids,
        'transitions'=>[],
        'shader_policy'=>'bridge_only',
        'template_role'=>'render_fallback_only',
        'legacy_global_timeline'=>false,
        'sources'=>['cotativa_motion_director_v2','retention_ladder_v1','gsap_timeline','hyperframes_render_runtime'],
    ];
}

function adm_radar_video_source_payload(string $slug,string $requestId): array
{
    $article=adm_radar_video_article($slug);
    $style='';$templateId='';$themeId='';$iconPack='';$dnaSlug='';
    try{
        $st=adm_db()->prepare("SELECT video_style,video_template,video_theme,video_icon_pack,video_dna_category_slug
            FROM radar_content_meta WHERE article_slug=? AND video_request_id=? LIMIT 1");
        $st->execute([$slug,$requestId]);
        $saved=$st->fetch()?:[];
        $style=trim((string)($saved['video_style']??''));
        $templateId=trim((string)($saved['video_template']??''));
        $themeId=trim((string)($saved['video_theme']??''));
        $iconPack=trim((string)($saved['video_icon_pack']??''));
        $dnaSlug=trim((string)($saved['video_dna_category_slug']??''));
    }catch(Throwable){}

    $dna=$dnaSlug!==''?adm_radar_video_category_dna_by_slug($dnaSlug):[];
    if(!$dna) $dna=adm_radar_video_choose_category_dna($slug.'|'.$requestId);
    $director=adm_radar_video_motion_director_v2($article,$dna,$slug.'|'.$requestId);
    $article['_video_dna']=$director;

    $style='motion_stage_v2';
    $templateId='dark_neon_tech';
    if(!isset(adm_radar_video_theme_catalog()[$themeId])) $themeId=adm_radar_video_choose_theme($article,$slug,$templateId);
    if(!isset(adm_radar_video_icon_pack_catalog()[$iconPack])) $iconPack=adm_radar_video_choose_icon_pack($slug,$templateId);

    $dnaMeta=[
        'mode'=>$dna?'business_niche_dna_v1':'article_fallback',
        'active'=>(bool)$dna,
        'category_slug'=>(string)($dna['category_slug']??''),
        'category_name'=>(string)($dna['category_name']??''),
        'schema_version'=>(string)($dna['profile']['schema_version']??''),
        'quality_score'=>(int)($dna['quality_score']??0),
        'source'=>$dna?'editorial_category_dna':'radar_article',
    ];

    $scenes=adm_radar_video_motion_director_v2_scenes($article,$director,$dna);
    $holds=array_map(static fn($s)=>(float)($s['hold_seconds']??0),$scenes);
    $duration=round(array_sum($holds),3);
    $seconds=$holds?round($duration/count($holds),3):2.65;

    return [
        'schema'=>10,
        'style'=>'cotativa_motion_director_v2',
        'engine'=>'hyperframes',
        'engine_version'=>'0.8.81',
        'fallback_engine'=>'revideo',
        'fallback_engine_version'=>'0.11.0',
        'content_origin'=>$dna?'hybrid_article_dna':'commercial_content',
        'category_dna'=>$dnaMeta,
        'creative_direction'=>$director,
        'motion_director'=>'cotativa_motion_director_v2',
        'legacy_director'=>'retired',
        'narrative_model'=>'retention_ladder_v1',
        'scene_count'=>count($scenes),
        'duration_target_seconds'=>$duration,
        'audio_direction'=>(array)($director['audio']??[
            'direction_enabled'=>false,'render_enabled'=>false,'profile'=>'none','render_status'=>'not_configured'
        ]),
        'creative_style'=>'motion_stage_v2',
        'motion_quality_tier'=>'premium_target',
        'master_template'=>array_merge(adm_radar_video_master_template_payload($templateId),['role'=>'technical_shell','creative_authority'=>false]),
        'theme'=>adm_radar_video_theme_payload($themeId),
        'icon_pack'=>$iconPack,
        'icon_pack_meta'=>adm_radar_video_icon_pack_payload($iconPack),
        'watermark'=>adm_radar_video_watermark_payload(),
        'slug'=>$slug,
        'request_id'=>$requestId,
        'fps'=>30,
        'seconds_per_scene'=>$seconds,
        'transition_seconds'=>str_contains((string)($director['energy']??''),'high')?0.24:0.36,
        'reuse_article_images'=>false,
        'motion'=>adm_radar_video_motion_profile_v2($director,$scenes),
        'effects'=>[
            'business_category_dna_input','motion_director_v2','retention_ladder_v1','motion_stage_v2',
            'director_exclusive_timeline','exclusive_scene_window','continuous_object_bridge',
            'scene_relative_camera','typography_first','direct_message_before_metaphor',
            'native_brand_lockup','cotativa_background_watermark',
        ],
        'brand'=>[
            'name'=>'COTATIVA',
            'site'=>'cotativa.com',
            'tagline'=>'TECNOLOGIA PARA NEGÓCIOS',
        ],
        'scenes'=>$scenes,
        'generated_at'=>gmdate('c'),
    ];
}

function adm_radar_video_source_url(string $slug,string $requestId): string
{
    $exp=time()+3600;
    $sig=adm_radar_video_source_signature($slug,$requestId,$exp);
    $site=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/');
    return $site.'/admin/api/radar-video-source.php?'.http_build_query([
        'slug'=>$slug,
        'request'=>$requestId,
        'exp'=>$exp,
        'sig'=>$sig,
    ],'','&',PHP_QUERY_RFC3986);
}

function adm_radar_video_github_daily_count(): int
{
    try{
        return (int)adm_db()->query("SELECT COUNT(*) FROM radar_content_meta WHERE video_provider='github_actions' AND video_requested_at>=CURDATE()")->fetchColumn();
    }catch(Throwable){
        return 0;
    }
}

function adm_radar_video_github_dispatch(string $slug): array
{
    $gh=adm_radar_video_github_capability();
    if(empty($gh['ready'])) throw new RuntimeException('Fallback GitHub indisponível. Verifique conexão do Deploy Center, cURL e ZIP.');

    $circuit=adm_radar_video_github_circuit_state();
    if(!empty($circuit['active'])){
        $until=(string)($circuit['until']??'');
        $reason=(string)($circuit['reason']??'GitHub Actions temporariamente indisponível.');
        throw new RuntimeException('Video Factory em cooldown automático'.($until!==''?' até '.$until:'').': '.$reason);
    }

    $dailyCap=max(1,min(30,(int)adm_setting('radar_video_github_daily_cap',30)));
    if(adm_radar_video_github_daily_count()>=$dailyCap){
        throw new RuntimeException('Limite local da Video Factory GitHub atingido: '.$dailyCap.' render(s) por dia.');
    }

    $article=adm_radar_video_article($slug);
    $dna=adm_radar_video_choose_category_dna($slug);
    $director=adm_radar_video_motion_director_v2($article,$dna,$slug);
    $article['_video_dna']=$director;

    $style='motion_stage_v2';
    $templateId='dark_neon_tech';
    $themeId=adm_radar_video_choose_theme($article,$slug,$templateId);
    $iconPack=adm_radar_video_choose_icon_pack($slug,$templateId);
    $requestId=date('YmdHis').'-'.substr(bin2hex(random_bytes(8)),0,16);

    adm_db()->prepare("UPDATE radar_content_meta
        SET video_status='remote_queued',video_provider='github_actions',
            video_style=?,video_template=?,video_theme=?,video_icon_pack=?,video_engine='hyperframes',
            video_dna_category_slug=?,video_dna_archetype=?,
            video_request_id=?,video_remote_run_id=NULL,video_remote_artifact_id=NULL,
            video_requested_at=NOW(),video_last_error=NULL,
            video_progress_percent=12,video_progress_stage='Cotativa Motion Director V2 → coreografia → render',
            video_progress_message=?,
            video_progress_updated_at=NOW(),updated_at=NOW()
        WHERE article_slug=?")
        ->execute([
            $style,$templateId,$themeId,$iconPack,
            (string)($dna['category_slug']??''),(string)($director['archetype']??'conversion'),
            $requestId,
            'Motion Director V2 · Retention Ladder · '.(string)($director['topic']??'general').' · '.(int)($director['scene_count']??5).' cenas.',
            $slug
        ]);

    $sourceUrl=adm_radar_video_source_url($slug,$requestId);
    $cfg=adm_radar_video_github_config();
    $url='https://api.github.com/repos/'.$cfg['repo'].'/actions/workflows/'.rawurlencode($cfg['workflow']).'/dispatches';

    try{
        adm_deploy_http_api('POST',$url,$cfg['token'],[
            'ref'=>$cfg['branch'],
            'inputs'=>[
                'slug'=>$slug,
                'request_id'=>$requestId,
                'source_url'=>$sourceUrl,
            ],
        ]);
        adm_set_setting('radar_video_github_last_dispatch_at',adm_now());
        adm_set_setting('radar_video_github_last_error','');
    }catch(Throwable $e){
        $msg=$e->getMessage();
        if(str_contains($msg,'403')||str_contains($msg,'404')){
            $msg.=' · O token conectado ao Deploy Center precisa permitir GitHub Actions: Read and write.';
        }
        adm_set_setting('radar_video_github_last_error',$msg);
        adm_db()->prepare("UPDATE radar_content_meta
            SET video_status='blocked',video_last_error=?,video_progress_stage='Falha no disparo',
                video_progress_updated_at=NOW(),updated_at=NOW()
            WHERE article_slug=?")->execute([mb_substr($msg,0,1900),$slug]);
        throw new RuntimeException($msg);
    }

    adm_audit('radar_video_github_dispatched','article',$slug,[
        'request_id'=>$requestId,
        'workflow'=>$cfg['workflow'],
        'dna_category_slug'=>(string)($dna['category_slug']??''),
        'dna_category_name'=>(string)($dna['category_name']??''),
        'dna_quality_score'=>(int)($dna['quality_score']??0),
        'creative_archetype'=>(string)($director['archetype']??''),
        'audio_profile'=>(string)($director['audio']['music_profile']??''),
        'creative_style'=>$style,
        'master_template'=>$templateId,
        'theme'=>$themeId,
        'icon_pack'=>$iconPack,
        'watermark'=>adm_radar_video_watermark_payload(),
        'engine'=>'hyperframes',
        'engine_version'=>'0.8.81',
        'fallback_engine'=>'revideo',
        'fallback_engine_version'=>'0.11.0',
        'cost_mode'=>'github_free_guarded',
    ]);

    return [
        'status'=>'remote_queued',
        'slug'=>$slug,
        'request_id'=>$requestId,
        'dna_category_slug'=>(string)($dna['category_slug']??''),
        'dna_category_name'=>(string)($dna['category_name']??''),
        'creative_archetype'=>(string)($director['archetype']??''),
        'audio_profile'=>(string)($director['audio']['music_profile']??''),
        'creative_style'=>$style,
        'master_template'=>$templateId,
        'theme'=>$themeId,
        'icon_pack'=>$iconPack,
        'provider'=>'github_actions',
        'engine'=>'hyperframes',
        'fallback_engine'=>'revideo',
        'asset_id'=>0,
    ];
}

function adm_radar_video_remote_progress(): array
{
    $row=null;
    try{
        $row=adm_db()->query("SELECT article_slug,video_status,video_request_id,video_style,video_template,video_theme,video_icon_pack,video_remote_run_id,
                video_progress_percent,video_progress_stage,video_requested_at,video_last_error
            FROM radar_content_meta
            WHERE COALESCE(video_request_id,'')<>''
            ORDER BY video_requested_at DESC LIMIT 1")->fetch()?:null;
    }catch(Throwable){}

    if(!$row){
        return ['active'=>false,'percent'=>0,'stage'=>'Aguardando vídeo','message'=>'Nenhum render recente.','style'=>''];
    }

    $status=(string)($row['video_status']??'');
    $templateId=(string)($row['video_template']??'');
    $themeId=(string)($row['video_theme']??'');
    $templateLabel=(string)(adm_radar_video_master_template_catalog()[$templateId]['label']??$templateId);
    $themeLabel=(string)(adm_radar_video_theme_catalog()[$themeId]['label']??$themeId);
    $visualLabel=trim($templateLabel.($themeLabel!==''?' · '.$themeLabel:''));
    if(in_array($status,['ready','published'],true)){
        return [
            'active'=>false,'done'=>true,'percent'=>100,'stage'=>'Vídeo pronto',
            'message'=>'MP4 importado para a Biblioteca Social.',
            'style'=>$visualLabel?:((string)($row['video_style']??'')),'slug'=>(string)$row['article_slug'],
        ];
    }
    if(in_array($status,['failed','blocked'],true)){
        return [
            'active'=>false,'failed'=>true,'percent'=>(int)($row['video_progress_percent']??0),
            'stage'=>(string)($row['video_progress_stage']??'Falha'),
            'message'=>(string)($row['video_last_error']??'Falha na Video Factory.'),
            'style'=>$visualLabel?:((string)($row['video_style']??'')),
            'creative_style'=>(string)($row['video_style']??''),
            'template'=>$templateLabel,
            'theme'=>$themeLabel,
            'icon_pack'=>(string)($row['video_icon_pack']??''),
            'slug'=>(string)$row['article_slug'],
        ];
    }

    $requestId=(string)($row['video_request_id']??'');
    $percent=max(12,(int)($row['video_progress_percent']??12));
    $stage=(string)($row['video_progress_stage']??'Aguardando GitHub');
    $message='GitHub Actions preparando o HyperFrames Real Template System.';
    $runId=(int)($row['video_remote_run_id']??0);

    try{
        $cfg=adm_radar_video_github_config();
        $runsUrl='https://api.github.com/repos/'.$cfg['repo'].'/actions/workflows/'.rawurlencode($cfg['workflow']).'/runs?event=workflow_dispatch&per_page=15';
        $runs=(array)(adm_deploy_http_api('GET',$runsUrl,$cfg['token'])['json']['workflow_runs']??[]);
        $run=null;
        foreach($runs as $candidate){
            $title=(string)($candidate['display_title']??$candidate['name']??'');
            if(str_contains($title,$requestId)){
                $run=$candidate;
                break;
            }
        }
        if($run){
            $runId=(int)($run['id']??0);
            $runStatus=(string)($run['status']??'');
            $conclusion=(string)($run['conclusion']??'');

            if($runId>0){
                $jobsUrl='https://api.github.com/repos/'.$cfg['repo'].'/actions/runs/'.$runId.'/jobs';
                $jobs=(array)(adm_deploy_http_api('GET',$jobsUrl,$cfg['token'])['json']['jobs']??[]);
                $steps=(array)($jobs[0]['steps']??[]);
                $runnerId=(int)($jobs[0]['runner_id']??0);
                $terminalFailure=$runStatus==='completed'&&$conclusion!==''&&$conclusion!=='success';
                $runnerBlocked=$terminalFailure&&$runnerId<=0&&empty($steps);

                if($terminalFailure){
                    $failureStatus=$runnerBlocked?'blocked':'failed';
                    $failureStage=$runnerBlocked?'GitHub Actions sem runner':'Falha no render';
                    $failureMessage=$runnerBlocked
                        ?'GitHub Actions não iniciou o runner. O Autopilot pausou novas tentativas para proteger a cota gratuita; verifique minutos/limite de uso do Actions.'
                        :'GitHub Actions concluiu o render com status '.$conclusion.'.';

                    if($runnerBlocked) adm_radar_video_github_open_circuit($failureMessage);

                    $percent=max($percent,20);$stage=$failureStage;$message=$failureMessage;
                    adm_db()->prepare("UPDATE radar_content_meta
                        SET video_status=?,video_remote_run_id=?,video_last_error=?,
                            video_progress_percent=?,video_progress_stage=?,
                            video_progress_updated_at=NOW(),updated_at=NOW()
                        WHERE article_slug=?")
                        ->execute([$failureStatus,$runId,mb_substr($failureMessage,0,1900),$percent,$stage,(string)$row['article_slug']]);

                    return [
                        'active'=>false,'done'=>false,'failed'=>true,'blocked'=>$runnerBlocked,
                        'percent'=>$percent,'stage'=>$stage,'message'=>$message,
                        'style'=>$visualLabel?:((string)($row['video_style']??'')),
                        'creative_style'=>(string)($row['video_style']??''),
                        'template'=>$templateLabel,'theme'=>$themeLabel,
                        'icon_pack'=>(string)($row['video_icon_pack']??''),
                        'slug'=>(string)$row['article_slug'],'request_id'=>$requestId,
                        'run_id'=>$runId,'status'=>$failureStatus,
                    ];
                }

                $current='';
                foreach($steps as $step){
                    if((string)($step['status']??'')==='in_progress'){
                        $current=(string)($step['name']??'');
                        break;
                    }
                }
                $map=[
                    'Checkout Cotativa video engines'=>[14,'Carregando engines de vídeo'],
                    'Setup Node 22'=>[18,'Preparando runtime'],
                    'Fetch signed creative brief'=>[24,'Criando creative brief'],
                    'Prepare FFmpeg'=>[30,'Preparando encoder'],
                    'Install HyperFrames'=>[38,'Carregando HyperFrames'],
                    'Build HyperFrames real-template composition'=>[48,'Montando template real'],
                    'Validate HyperFrames composition'=>[56,'Validando composição HyperFrames'],
                    'Render HyperFrames with Revideo fallback'=>[78,'Renderizando no HyperFrames'],
                    'Quality gate'=>[91,'Validando vídeo'],
                    'Upload MP4 artifact'=>[96,'Enviando MP4'],
                ];
                if(isset($map[$current])){
                    [$percent,$stage]=$map[$current];
                    $message=$current.'.';
                }elseif($runStatus==='queued'){
                    $percent=18;$stage='Aguardando runner';$message='Render entrou na fila do GitHub Actions.';
                }elseif($runStatus==='completed'&&$conclusion==='success'){
                    $percent=97;$stage='Render pronto';$message='MP4 pronto; importação automática para a Biblioteca Social em andamento.';
                }elseif($runStatus==='completed'&&$conclusion!=='success'){
                    $percent=max($percent,20);$stage='Falha no render';$message='GitHub concluiu com status '.$conclusion.'.';
                }
            }

            adm_db()->prepare("UPDATE radar_content_meta
                SET video_remote_run_id=?,video_progress_percent=?,video_progress_stage=?,
                    video_progress_updated_at=NOW(),updated_at=NOW()
                WHERE article_slug=?")
                ->execute([$runId,$percent,$stage,(string)$row['article_slug']]);
        }
    }catch(Throwable $e){
        $message='Acompanhamento temporariamente indisponível; o render continua no GitHub.';
    }

    return [
        'active'=>true,'done'=>false,'percent'=>$percent,'stage'=>$stage,'message'=>$message,
        'style'=>$visualLabel?:((string)($row['video_style']??'')),
        'creative_style'=>(string)($row['video_style']??''),
        'template'=>$templateLabel,
        'theme'=>$themeLabel,
        'icon_pack'=>(string)($row['video_icon_pack']??''),
        'slug'=>(string)$row['article_slug'],
        'request_id'=>$requestId,'run_id'=>$runId,'status'=>$status,
    ];
}

function adm_radar_video_font(bool $bold=false): string
{
    $candidates=$bold?[
        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/truetype/liberation2/LiberationSans-Bold.ttf',
        '/usr/local/share/fonts/DejaVuSans-Bold.ttf',
    ]:[
        '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        '/usr/share/fonts/dejavu/DejaVuSans.ttf',
        '/usr/share/fonts/truetype/liberation2/LiberationSans-Regular.ttf',
        '/usr/local/share/fonts/DejaVuSans.ttf',
    ];
    foreach($candidates as $f) if(is_file($f)&&is_readable($f)) return $f;
    return '';
}

function adm_radar_video_wrap(string $text,string $font,int $size,int $maxWidth,int $maxLines=5): array
{
    $text=trim((string)preg_replace('/\s+/u',' ',$text));
    if($text==='') return [];
    $words=preg_split('/\s+/u',$text)?:[];
    $lines=[];$current='';
    foreach($words as $word){
        $test=$current===''?$word:$current.' '.$word;
        $box=@imagettfbbox($size,0,$font,$test);
        $width=is_array($box)?abs((int)$box[2]-(int)$box[0]):mb_strlen($test)*$size;
        if($width>$maxWidth&&$current!==''){
            $lines[]=$current;$current=$word;
            if(count($lines)>=$maxLines) break;
        }else{
            $current=$test;
        }
    }
    if(count($lines)<$maxLines&&$current!=='') $lines[]=$current;
    return array_slice($lines,0,$maxLines);
}

function adm_radar_video_draw_crop($dst,string $source,int $dx,int $dy,int $dw,int $dh): void
{
    $bytes=@file_get_contents($source);
    $src=$bytes!==false?@imagecreatefromstring($bytes):false;
    if(!$src) return;

    $sw=imagesx($src);$sh=imagesy($src);
    if($sw<2||$sh<2){imagedestroy($src);return;}
    $target=$dw/$dh;$ratio=$sw/$sh;

    if($ratio>$target){
        $ch=$sh;$cw=(int)round($sh*$target);$sx=(int)(($sw-$cw)/2);$sy=0;
    }else{
        $cw=$sw;$ch=(int)round($sw/$target);$sx=0;$sy=(int)(($sh-$ch)/2);
    }
    imagecopyresampled($dst,$src,$dx,$dy,$sx,$sy,$dw,$dh,$cw,$ch);
    imagedestroy($src);
}

function adm_radar_video_scene(string $out,string $image,string $eyebrow,string $headline,string $body,string $indexLabel): void
{
    $w=1080;$h=1920;
    $im=imagecreatetruecolor($w,$h);
    $navy=imagecolorallocate($im,8,25,39);
    $navy2=imagecolorallocate($im,13,38,55);
    $white=imagecolorallocate($im,247,250,251);
    $muted=imagecolorallocate($im,184,201,211);
    $green=imagecolorallocate($im,78,220,132);

    imagefilledrectangle($im,0,0,$w,$h,$navy);
    if($image!==''){
        adm_radar_video_draw_crop($im,$image,0,0,$w,1160);
        imagefilledrectangle($im,0,1080,$w,1210,$navy2);
    }else{
        imagefilledrectangle($im,0,0,$w,1160,$navy2);
    }
    imagefilledrectangle($im,0,1160,$w,$h,$navy);
    imagefilledrectangle($im,72,1218,210,1226,$green);

    $bold=adm_radar_video_font(true);$regular=adm_radar_video_font(false);
    if($bold===''||$regular==='') throw new RuntimeException('Fonte TrueType não encontrada para a Video Factory.');

    imagettftext($im,27,0,72,1292,$green,$bold,mb_strtoupper($eyebrow));
    imagettftext($im,22,0,930,1288,$muted,$bold,$indexLabel);

    $y=1395;
    foreach(adm_radar_video_wrap($headline,$bold,66,930,5) as $line){
        imagettftext($im,66,0,72,$y,$white,$bold,$line);
        $y+=78;
    }
    $y+=24;
    foreach(adm_radar_video_wrap($body,$regular,30,920,4) as $line){
        imagettftext($im,30,0,72,$y,$muted,$regular,$line);
        $y+=43;
    }

    imagettftext($im,24,0,72,1845,$white,$bold,'COTATIVA');
    imagettftext($im,20,0,815,1845,$muted,$regular,'cotativa.com');

    if(!@imagejpeg($im,$out,91)){
        imagedestroy($im);
        throw new RuntimeException('Não foi possível salvar cena da Video Factory.');
    }
    imagedestroy($im);
}

function adm_radar_video_run_ffmpeg(array $sceneFiles,string $output,int $seconds=4): void
{
    $ffmpeg=adm_radar_video_ffmpeg_path();
    if($ffmpeg==='') throw new RuntimeException('FFmpeg local não encontrado.');

    $inputs=[];$filters=[];$labels=[];
    foreach(array_values($sceneFiles) as $i=>$file){
        $inputs[]='-loop 1 -t '.max(2,$seconds).' -i '.escapeshellarg($file);
        $filters[]='['.$i.':v]scale=1080:1920:force_original_aspect_ratio=decrease,pad=1080:1920:(ow-iw)/2:(oh-ih)/2,setsar=1,fps=30,fade=t=in:st=0:d=0.25,fade=t=out:st='.max(0.5,$seconds-0.25).':d=0.25[v'.$i.']';
        $labels[]='[v'.$i.']';
    }
    $filter=implode(';',$filters).';'.implode('',$labels).'concat=n='.count($sceneFiles).':v=1:a=0,format=yuv420p[v]';

    $cmd=escapeshellarg($ffmpeg).' -y -hide_banner -loglevel error '.implode(' ',$inputs).
        ' -filter_complex '.escapeshellarg($filter).' -map "[v]" -r 30 -c:v libx264 -preset veryfast -crf 23 -movflags +faststart -an '.escapeshellarg($output);

    $lines=[];$code=1;
    @exec($cmd.' 2>&1',$lines,$code);
    if($code!==0||!is_file($output)||filesize($output)<50000){
        throw new RuntimeException('FFmpeg não conseguiu renderizar o vídeo: '.mb_substr(implode(' | ',$lines),0,700));
    }
}

function adm_radar_video_final_quality_gate(string $output,string $provider,string $engine): array
{
    if(!is_file($output)) return ['ok'=>false,'score'=>0,'message'=>'MP4 ausente'];
    $size=(int)filesize($output);
    if($size<80000) return ['ok'=>false,'score'=>35,'message'=>'MP4 pequeno demais'];
    $head=@file_get_contents($output,false,null,0,64);
    if(!is_string($head)||!str_contains($head,'ftyp')) return ['ok'=>false,'score'=>45,'message'=>'container MP4 inválido'];

    $score=100;
    return [
        'ok'=>true,'score'=>$score,'bytes'=>$size,
        'provider'=>$provider,'engine'=>$engine,
        'remote_quality_gate'=>$provider==='github_actions'?'workflow_validated':'local_container_validated',
    ];
}

function adm_radar_video_youtube_autoselect_channel(int $workspaceId): ?array
{
    if(!function_exists('adm_social_selected_channel')) return null;
    $selected=adm_social_selected_channel($workspaceId,'youtube');
    if($selected) return $selected;

    try{
        $st=adm_db()->prepare("SELECT * FROM social_channels
            WHERE workspace_id=? AND platform='youtube' AND active=1
            ORDER BY id ASC");
        $st->execute([$workspaceId]);
        $rows=$st->fetchAll()?:[];
        if(count($rows)!==1) return null;

        $id=(int)$rows[0]['id'];
        adm_db()->prepare("UPDATE social_channels SET selected=CASE WHEN id=? THEN 1 ELSE 0 END,updated_at=NOW()
            WHERE workspace_id=? AND platform='youtube'")
            ->execute([$id,$workspaceId]);
        adm_log('YOUTUBE_CHANNEL_AUTOSELECTED',['workspace_id'=>$workspaceId,'channel_id'=>$id]);
        return adm_social_selected_channel($workspaceId,'youtube');
    }catch(Throwable $e){
        adm_log('YOUTUBE_CHANNEL_AUTOSELECT_ERROR',['workspace_id'=>$workspaceId,'error'=>$e->getMessage()]);
        return null;
    }
}

function adm_radar_video_youtube_readiness(int $workspaceId): array
{
    if($workspaceId<=0) return ['ready'=>false,'status'=>'workspace_missing','reason'=>'Workspace social ausente.'];
    if(!(bool)adm_setting('radar_video_youtube_auto_publish',true)){
        return ['ready'=>false,'status'=>'auto_publish_disabled','reason'=>'Publicação automática do YouTube está desativada.'];
    }
    if(!function_exists('adm_social_selected_channel')||!function_exists('adm_social_youtube_connection')){
        return ['ready'=>false,'status'=>'module_missing','reason'=>'Módulo YouTube não carregado.'];
    }

    $conn=adm_social_youtube_connection($workspaceId);
    $connStatus=(string)($conn['status']??'disconnected');
    $secret=is_array($conn['secret']??null)?$conn['secret']:[];
    $refresh=trim((string)($secret['refresh_token']??''));
    if($connStatus!=='connected'){
        return [
            'ready'=>false,'status'=>'oauth_disconnected',
            'reason'=>'OAuth do YouTube não está conectado.',
            'connection_status'=>$connStatus,
            'last_error'=>(string)($conn['last_error']??'')
        ];
    }
    if($refresh===''){
        return [
            'ready'=>false,'status'=>'refresh_token_missing',
            'reason'=>'OAuth conectado sem refresh_token persistente.',
            'connection_status'=>$connStatus,
            'last_error'=>(string)($conn['last_error']??'')
        ];
    }

    $channel=adm_radar_video_youtube_autoselect_channel($workspaceId);
    if(!$channel){
        $count=0;
        try{
            $st=adm_db()->prepare("SELECT COUNT(*) FROM social_channels WHERE workspace_id=? AND platform='youtube' AND active=1");
            $st->execute([$workspaceId]);$count=(int)$st->fetchColumn();
        }catch(Throwable){}
        return [
            'ready'=>false,'status'=>'channel_missing',
            'reason'=>$count>1?'Há mais de um canal YouTube ativo; selecione o canal correto.':'Canal YouTube ativo não encontrado.',
            'active_channels'=>$count,
            'connection_status'=>$connStatus
        ];
    }

    return [
        'ready'=>true,'status'=>'ready','reason'=>'OAuth, refresh token e canal selecionado estão prontos.',
        'connection_status'=>$connStatus,
        'channel_id'=>(int)($channel['id']??0),
        'channel_name'=>(string)($channel['name']??$channel['username']??'YouTube'),
        'remote_id'=>(string)($channel['remote_id']??'')
    ];
}

function adm_radar_video_youtube_ready(int $workspaceId): bool
{
    $r=adm_radar_video_youtube_readiness($workspaceId);
    return !empty($r['ready']);
}

function adm_radar_video_publish_channels(int $workspaceId): array
{
    if(function_exists('adm_social_connected_publish_channels')){
        return adm_social_connected_publish_channels($workspaceId,true);
    }

    $channels=[];
    foreach(['instagram','facebook'] as $platform){
        $ch=function_exists('adm_social_selected_channel')?adm_social_selected_channel($workspaceId,$platform):null;
        if($ch && trim((string)($ch['access_token']??''))!=='') $channels[]=$platform;
    }
    if(adm_radar_video_youtube_ready($workspaceId)) $channels[]='youtube';
    return array_values(array_unique($channels));
}

function adm_radar_video_quantity_guard(int $workspaceId): array
{
    $dailyLimit=max(1,min(8,(int)adm_setting('radar_video_daily_publish_limit',2)));
    $gapMinutes=max(60,min(1440,(int)adm_setting('radar_video_publish_gap_minutes',360)));
    try{
        $st=adm_db()->prepare("SELECT COUNT(DISTINCT p.source_ref)
            FROM social_posts p
            INNER JOIN social_publications sp ON sp.post_id=p.id
            WHERE p.workspace_id=? AND p.source_type='radar_video'
              AND sp.status='published' AND sp.published_at>=CURDATE()");
        $st->execute([$workspaceId]);
        $publishedToday=(int)$st->fetchColumn();

        $last=adm_db()->prepare("SELECT MAX(sp.published_at)
            FROM social_posts p
            INNER JOIN social_publications sp ON sp.post_id=p.id
            WHERE p.workspace_id=? AND p.source_type='radar_video' AND sp.status='published'");
        $last->execute([$workspaceId]);
        $lastAt=trim((string)($last->fetchColumn()?:''));
        $lastTs=$lastAt!==''?strtotime($lastAt):false;

        $tomorrow=strtotime('tomorrow 09:00')?:time()+86400;
        $gapNext=$lastTs!==false?$lastTs+($gapMinutes*60):time();
        $allowed=$publishedToday<$dailyLimit && $gapNext<=time()+60;
        $next=max(time(),$gapNext);
        if($publishedToday>=$dailyLimit) $next=max($next,$tomorrow);

        return [
            'allowed'=>$allowed,
            'published_today'=>$publishedToday,
            'daily_limit'=>$dailyLimit,
            'gap_minutes'=>$gapMinutes,
            'last_published_at'=>$lastAt,
            'next_publish_at'=>date('Y-m-d H:i:s',$next),
        ];
    }catch(Throwable $e){
        adm_log('RADAR_VIDEO_QUANTITY_GUARD_ERROR',['workspace_id'=>$workspaceId,'error'=>$e->getMessage()]);
        return ['allowed'=>false,'daily_limit'=>$dailyLimit,'gap_minutes'=>$gapMinutes,'next_publish_at'=>date('Y-m-d H:i:s',time()+$gapMinutes*60),'error'=>$e->getMessage()];
    }
}

function adm_radar_video_social_backfill_due(int $workspaceId): array
{
    if($workspaceId<=0) return ['queued'=>0,'status'=>'workspace_missing'];
    $mediaMode=(string)adm_setting('social_autopilot_media_mode','video_first');
    if(!in_array($mediaMode,['video_first','video_only','mixed'],true)) return ['queued'=>0,'status'=>'not_video_first'];
    if(!(bool)adm_setting('radar_video_auto_publish',true)) return ['queued'=>0,'status'=>'auto_publish_disabled'];

    if(function_exists('adm_social_autopilot_sync_state')){
        $sync=adm_social_autopilot_sync_state($workspaceId);
        $syncReason=(string)($sync['reason']??'ready');
        // Um render em andamento não bloqueia um MP4 que já está pronto para publicar.
        // O backfill só respeita canal, janela Meta e publicação já em andamento.
        if(in_array($syncReason,['publish_inflight','waiting_publish_window'],true)){
            return ['queued'=>0,'status'=>'sync_wait','reason'=>$syncReason,'next_publish_at'=>(string)($sync['next_publish_at']??'')];
        }
    }

    $publishChannels=adm_radar_video_publish_channels($workspaceId);
    if(!$publishChannels) return ['queued'=>0,'status'=>'channels_missing'];

    try{
        $busy=adm_db()->prepare("SELECT COUNT(*) FROM jobs j
            INNER JOIN social_posts p ON p.publish_job_id=j.id
            WHERE j.type='social_publish' AND p.workspace_id=?
              AND (
                j.status='processing'
                OR (j.status IN ('pending','retry') AND j.run_after<=DATE_ADD(NOW(),INTERVAL 5 MINUTE))
              )");
        $busy->execute([$workspaceId]);
        if((int)$busy->fetchColumn()>0) return ['queued'=>0,'status'=>'publish_busy'];

        // Search recent ready videos and publish only to channels still missing.
        // A previous publication on YouTube must never make the same MP4 invisible to Instagram/Facebook.
        $st=adm_db()->prepare("SELECT s.id asset_id,s.source_key,a.slug,a.title,a.description,
                (
                    SELECT p.id FROM social_posts p
                    WHERE p.workspace_id=s.workspace_id
                      AND p.media_asset_id=s.id
                    ORDER BY p.id DESC LIMIT 1
                ) existing_post_id
            FROM social_media_assets s
            INNER JOIN articles a ON a.slug=SUBSTRING_INDEX(SUBSTRING_INDEX(s.source_key,':',2),':',-1)
            WHERE s.workspace_id=?
              AND s.media_type='video'
              AND s.source_key LIKE 'radar-video:%'
              AND s.status IN ('ready','reserved')
            ORDER BY s.id DESC LIMIT 20");
        $st->execute([$workspaceId]);

        $row=null;$channels=[];
        foreach($st->fetchAll()?:[] as $candidate){
            $assetIdCandidate=(int)$candidate['asset_id'];
            $missing=[];
            foreach($publishChannels as $platform){
                $published=adm_db()->prepare("SELECT COUNT(*)
                    FROM social_publications sp
                    INNER JOIN social_posts p2 ON p2.id=sp.post_id
                    WHERE p2.workspace_id=? AND p2.media_asset_id=?
                      AND sp.channel=? AND sp.status='published'");
                $published->execute([$workspaceId,$assetIdCandidate,$platform]);
                if((int)$published->fetchColumn()===0) $missing[]=$platform;
            }
            if($missing){
                $row=$candidate;
                $channels=$missing;
                break;
            }
        }
        if(!$row) return ['queued'=>0,'status'=>'nothing_missing'];

        $assetId=(int)$row['asset_id'];$slug=trim((string)$row['slug']);
        $postId=(int)($row['existing_post_id']??0);

        if($postId>0){
            // Vídeos antigos normalmente já possuem rascunho social. Reutilizamos esse
            // rascunho em vez de ignorar o asset ou gerar copy duplicada.
            adm_db()->prepare("UPDATE social_posts
                SET media_type='reel',media_asset_id=?,source_type='radar_video',source_ref=?,
                    source_url=?,status=IF(status='failed','draft',status),last_error=NULL,updated_at=NOW()
                WHERE id=?")->execute([
                    $assetId,$slug,
                    rtrim((string)adm_setting('site_url','https://cotativa.com'),'/').'/conteudos/'.$slug.'/',
                    $postId
                ]);
        }else{
            $brief="Vídeo vertical premium do Radar Cotativa baseado no artigo: ".trim((string)($row['title']??'')).". ".
                trim((string)($row['description']??''))." Link: ".
                rtrim((string)adm_setting('site_url','https://cotativa.com'),'/')."/conteudos/{$slug}/";
            $postId=adm_social_generate_ai($workspaceId,$brief,'reel','',$channels,$assetId);
            if($postId<=0) throw new RuntimeException('Não foi possível criar o post social para o vídeo da Biblioteca.');
        }

        $privacy=(string)adm_setting('radar_video_youtube_privacy','public');
        if(!in_array($privacy,['public','unlisted','private'],true)) $privacy='public';
        adm_db()->prepare("UPDATE social_posts
            SET source_type='radar_video',source_ref=?,source_url=?,youtube_privacy=?,updated_at=NOW()
            WHERE id=?")->execute([
                $slug,
                rtrim((string)adm_setting('site_url','https://cotativa.com'),'/').'/conteudos/'.$slug.'/',
                $privacy,
                $postId
            ]);

        $queued=adm_social_autopilot_queue_publish($workspaceId,$postId,$channels);
        $jobId=(int)($queued['job_id']??0);
        adm_audit('radar_video_library_backfill_queued','social_post',(string)$postId,[
            'workspace_id'=>$workspaceId,'asset_id'=>$assetId,'slug'=>$slug,'channels'=>$channels,
            'job_id'=>$jobId,'quality_score'=>(int)($queued['quality_score']??0),'video_first'=>true,'missing_channels'=>$channels,
        ]);
        return ['queued'=>$jobId>0?1:0,'status'=>$jobId>0?'queued':'ready','post_id'=>$postId,'asset_id'=>$assetId,'slug'=>$slug,'channels'=>$channels,'job_id'=>$jobId];
    }catch(Throwable $e){
        adm_log('RADAR_VIDEO_LIBRARY_BACKFILL_ERROR',['workspace_id'=>$workspaceId,'error'=>$e->getMessage()]);
        return ['queued'=>0,'status'=>'error','error'=>$e->getMessage()];
    }
}

function adm_radar_video_youtube_backfill_due(int $workspaceId): array
{
    $readiness=adm_radar_video_youtube_readiness($workspaceId);
    if(empty($readiness['ready'])){
        return [
            'queued'=>0,
            'status'=>(string)($readiness['status']??'youtube_not_ready'),
            'reason'=>(string)($readiness['reason']??'YouTube não está pronto.'),
            'readiness'=>$readiness
        ];
    }

    try{
        $busy=adm_db()->prepare("SELECT COUNT(*) FROM jobs j
            INNER JOIN social_posts p ON p.publish_job_id=j.id
            WHERE j.type='social_publish' AND p.workspace_id=?
              AND (
                j.status='processing'
                OR (j.status IN ('pending','retry') AND j.run_after<=DATE_ADD(NOW(),INTERVAL 5 MINUTE))
              )");
        $busy->execute([$workspaceId]);
        if((int)$busy->fetchColumn()>0) return ['queued'=>0,'status'=>'publish_busy'];

        $st=adm_db()->prepare("SELECT p.id,p.source_ref
            FROM social_posts p
            WHERE p.workspace_id=?
              AND p.source_type='radar_video'
              AND p.media_type IN ('reel','video')
              AND COALESCE(p.media_asset_id,0)>0
              AND p.created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY)
              AND NOT EXISTS (
                SELECT 1 FROM social_publications sp
                WHERE sp.post_id=p.id AND sp.channel='youtube' AND sp.status='published'
              )
            ORDER BY p.id DESC LIMIT 1");
        $st->execute([$workspaceId]);
        $row=$st->fetch();
        if(!$row) return ['queued'=>0,'status'=>'nothing_missing'];

        $postId=(int)$row['id'];
        $privacy=(string)adm_setting('radar_video_youtube_privacy','public');
        if(!in_array($privacy,['public','unlisted','private'],true)) $privacy='public';
        adm_db()->prepare("UPDATE social_posts SET youtube_privacy=?,last_error=NULL,updated_at=NOW() WHERE id=?")
            ->execute([$privacy,$postId]);

        $jobId=adm_social_queue_publish($workspaceId,$postId,['youtube'],'',true);
        $wake=function_exists('adm_operation_wake_worker')?adm_operation_wake_worker($jobId):false;
        adm_audit('radar_video_youtube_backfill_queued','social_post',(string)$postId,[
            'workspace_id'=>$workspaceId,'job_id'=>$jobId,'source_ref'=>(string)($row['source_ref']??''),
            'privacy'=>$privacy,'worker_wake'=>$wake
        ]);
        return ['queued'=>1,'status'=>'queued','post_id'=>$postId,'job_id'=>$jobId,'worker_wake'=>$wake];
    }catch(Throwable $e){
        return ['queued'=>0,'status'=>'error','error'=>$e->getMessage()];
    }
}


function adm_radar_video_filename_part(string $value,int $max=64): string
{
    $value=trim($value);
    if($value==='') return '';
    if(function_exists('transliterator_transliterate')){
        $tmp=@transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $value);
        if(is_string($tmp)&&$tmp!=='') $value=$tmp;
    }elseif(function_exists('iconv')){
        $tmp=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$value);
        if(is_string($tmp)&&$tmp!=='') $value=$tmp;
        $value=strtolower($value);
    }else{
        $value=mb_strtolower($value);
    }
    $value=(string)preg_replace('/[^a-z0-9]+/','-',$value);
    $value=trim($value,'-');
    if($value==='') return '';
    return substr($value,0,$max);
}

function adm_radar_video_asset_filename(array $article,string $slug,string $fingerprint=''): string
{
    $title=trim((string)($article['title']??''));
    $categoryRaw=$article['category']??($article['pillar']??($article['topic']??''));
    $category=is_scalar($categoryRaw)?trim((string)$categoryRaw):'';

    $titlePart=adm_radar_video_filename_part($title!==''?$title:$slug,58);
    $themePart=adm_radar_video_filename_part($category,24);
    if($titlePart==='') $titlePart=adm_radar_video_filename_part($slug,58);
    if($titlePart==='') $titlePart='radar-video';

    $parts=[$titlePart];
    if($themePart!==''&&!str_contains($titlePart,$themePart)) $parts[]=$themePart;

    $fingerprint=trim($fingerprint);
    if($fingerprint==='') $fingerprint=hash('sha256',$slug.'|'.microtime(true));
    $parts[]=substr($fingerprint,0,8);
    return implode('-',array_filter($parts)).'.mp4';
}

function adm_radar_video_named_output(string $output,array $article,string $slug): string
{
    $hash=hash_file('sha256',$output)?:hash('sha256',$slug.'|'.filesize($output));
    $filename=adm_radar_video_asset_filename($article,$slug,$hash);
    $target=dirname($output).'/'.$filename;
    if($target===$output) return $output;
    if(is_file($target)) return $target;
    if(@rename($output,$target)) return $target;
    if(@copy($output,$target)){
        @unlink($output);
        return $target;
    }
    // O nome amigável também é salvo em original_name pela Biblioteca; não bloqueia o render.
    return $output;
}

function adm_radar_video_library_identity_repair(int $workspaceId,int $limit=80): array
{
    if($workspaceId<=0||!adm_table_exists('social_media_assets')) return ['updated'=>0,'status'=>'workspace_missing'];
    $limit=max(1,min(200,$limit));$updated=0;
    try{
        $st=adm_db()->prepare("SELECT id,source_key,content_hash,original_name
            FROM social_media_assets
            WHERE workspace_id=?
              AND media_type='video'
              AND source_key LIKE 'radar-video:%'
              AND (
                original_name='radar-short.mp4'
                OR original_name LIKE 'radar-short-%'
                OR original_name LIKE 'radar-%'
                OR original_name IS NULL
                OR original_name=''
              )
            ORDER BY id ASC LIMIT ".$limit);
        $st->execute([$workspaceId]);
        foreach($st->fetchAll()?:[] as $asset){
            $parts=explode(':',(string)$asset['source_key'],3);
            $slug=trim((string)($parts[1]??''));
            if($slug==='') continue;
            try{$article=adm_radar_video_article($slug);}catch(Throwable){$article=['title'=>$slug];}
            $fingerprint=trim((string)($asset['content_hash']??''));
            if($fingerprint==='') $fingerprint=hash('sha256',$slug.'|'.(int)$asset['id']);
            $name=adm_radar_video_asset_filename($article,$slug,$fingerprint);
            adm_db()->prepare("UPDATE social_media_assets SET original_name=?,updated_at=NOW() WHERE id=?")
                ->execute([$name,(int)$asset['id']]);
            $updated++;
        }
        if($updated>0) adm_audit('radar_video_library_identity_repaired','social_workspace',(string)$workspaceId,['updated'=>$updated]);
        return ['updated'=>$updated,'status'=>$updated>0?'updated':'nothing_to_fix'];
    }catch(Throwable $e){
        adm_log('RADAR_VIDEO_LIBRARY_IDENTITY_ERROR',['workspace_id'=>$workspaceId,'error'=>$e->getMessage()]);
        return ['updated'=>$updated,'status'=>'error','error'=>$e->getMessage()];
    }
}

function adm_radar_video_finalize_output(string $slug,string $output,string $provider,string $requestId='',int $artifactId=0,string $engine=''): array
{
    $motionV2Proof=false;
    if(!is_file($output)||filesize($output)<50000) throw new RuntimeException('MP4 da Video Factory ausente ou inválido.');
    if($engine==='') $engine=$provider==='github_actions'?'hyperframes':$provider;
    $videoGate=adm_radar_video_final_quality_gate($output,$provider,$engine);
    if(empty($videoGate['ok'])) throw new RuntimeException('Video Quality Gate: '.(string)$videoGate['message']);

    $workspaceId=function_exists('adm_radar_social_workspace_id')?adm_radar_social_workspace_id():0;
    if($workspaceId<=0) throw new RuntimeException('Workspace social Cotativa não encontrado.');

    $article=adm_radar_video_article($slug);
    $output=adm_radar_video_named_output($output,$article,$slug);
    $outputHash=hash_file('sha256',$output)?:hash('sha256',$slug.'|'.filesize($output));

    $assetId=adm_social_media_register_local(
        $workspaceId,
        $output,
        'hostgator',
        'radar-video:'.$slug.':'.$outputHash
    );
    if($assetId<=0) throw new RuntimeException('Vídeo pronto, mas não pôde ser registrado na Biblioteca Social.');

    // Garante que a Biblioteca mostre o nome editorial mesmo se o filesystem não aceitou rename.
    $friendlyName=adm_radar_video_asset_filename($article,$slug,$outputHash);
    adm_db()->prepare("UPDATE social_media_assets SET original_name=?,updated_at=NOW() WHERE id=?")
        ->execute([$friendlyName,$assetId]);
    $story=adm_radar_video_storyboard($article,false);
    $script=[];
    foreach($story as $scene) $script[]=(string)$scene['headline'];

    adm_db()->prepare("UPDATE radar_content_meta
        SET video_status='ready',video_asset_id=?,video_script=?,video_provider=?,video_engine=?,
            video_remote_artifact_id=COALESCE(NULLIF(?,0),video_remote_artifact_id),
            video_progress_percent=100,video_progress_stage='Pronto na Biblioteca Social',
            video_progress_updated_at=NOW(),video_last_error=NULL,updated_at=NOW()
        WHERE article_slug=?")
        ->execute([$assetId,implode("\n",$script),$provider,$engine,$artifactId,$slug]);

    $postId=0;$socialError='';
    try{
        $st=adm_db()->prepare("SELECT id FROM social_posts WHERE source_type='radar_video' AND source_ref=? AND status<>'published' ORDER BY id DESC LIMIT 1");
        $st->execute([$slug]);$postId=(int)($st->fetchColumn()?:0);

        if($postId>0){
            adm_db()->prepare("UPDATE social_posts SET media_type='reel',media_asset_id=?,status=IF(status='failed','draft',status),last_error=NULL,updated_at=NOW() WHERE id=?")
                ->execute([$assetId,$postId]);
        }elseif(function_exists('adm_social_generate_ai')){
            $brief="Vídeo curto do Radar Cotativa baseado no artigo: ".trim((string)($article['title']??'')).". ".
                trim((string)($article['description']??''))." Link: ".
                rtrim((string)adm_setting('site_url','https://cotativa.com'),'/')."/conteudos/{$slug}/";

            $publishChannels=adm_radar_video_publish_channels($workspaceId);
            $postId=adm_social_generate_ai(
                $workspaceId,
                $brief,
                'reel',
                '',
                $publishChannels,
                $assetId
            );
            $ytPrivacy=(string)adm_setting('radar_video_youtube_privacy','public');
            if(!in_array($ytPrivacy,['public','unlisted','private'],true)) $ytPrivacy='public';
            adm_db()->prepare("UPDATE social_posts SET youtube_privacy=? WHERE id=?")->execute([$ytPrivacy,$postId]);
            adm_db()->prepare("UPDATE social_posts SET source_type='radar_video',source_ref=?,source_url=?,updated_at=NOW() WHERE id=?")
                ->execute([
                    $slug,
                    rtrim((string)adm_setting('site_url','https://cotativa.com'),'/').'/conteudos/'.$slug.'/',
                    $postId
                ]);
        }
    }catch(Throwable $e){
        $socialError=$e->getMessage();
        adm_log('RADAR_VIDEO_SOCIAL_DRAFT_ERROR',['slug'=>$slug,'asset_id'=>$assetId,'error'=>$socialError]);
    }

    $publishJobId=0;$publishStatus='library_ready';$publishQuality=0;
    if($postId>0&&!$motionV2Proof&&(bool)adm_setting('radar_video_auto_publish',true)){
        try{
            $ytPrivacy=(string)adm_setting('radar_video_youtube_privacy','public');
            if(!in_array($ytPrivacy,['public','unlisted','private'],true)) $ytPrivacy='public';
            adm_db()->prepare("UPDATE social_posts SET youtube_privacy=?,updated_at=NOW() WHERE id=?")->execute([$ytPrivacy,$postId]);
            $publishChannels=adm_radar_video_publish_channels($workspaceId);
            $queued=adm_social_autopilot_queue_publish($workspaceId,$postId,$publishChannels);
            $publishJobId=(int)($queued['job_id']??0);
            $publishQuality=(int)($queued['quality_score']??0);
            $publishStatus=$publishJobId>0?(!empty($queued['immediate'])?'publish_now':'publish_queued'):'ready';
            adm_db()->prepare("UPDATE social_posts
                SET ai_meta_json=JSON_MERGE_PATCH(COALESCE(ai_meta_json,'{}'),?),updated_at=NOW()
                WHERE id=?")->execute([
                    json_encode([
                        'video_quality_gate'=>$videoGate,
                        'full_autopilot'=>true,
                        'publish_quality_score'=>$publishQuality,
                        'publish_job_id'=>$publishJobId,
                        'full_autopilot_sync'=>true,
                        'publish_sync_status'=>(string)($queued['sync_status']??$publishStatus),
                        'publish_channels'=>$publishChannels,
                        'youtube_auto_publish'=>in_array('youtube',$publishChannels,true),
                    ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                    $postId
                ]);
        }catch(Throwable $e){
            $socialError=trim($socialError.' | Full Autopilot: '.$e->getMessage(),' |');
            $publishStatus='quality_blocked';
            adm_log('RADAR_VIDEO_AUTO_PUBLISH_ERROR',['slug'=>$slug,'post_id'=>$postId,'error'=>$e->getMessage()]);
        }
    }

    if($motionV2Proof){
        $publishStatus='motion_v2_proof_review';
        adm_log('RADAR_VIDEO_MOTION_V2_PROOF_READY',['slug'=>$slug,'asset_id'=>$assetId,'post_id'=>$postId,'engine'=>$engine]);
    }

    adm_audit('radar_video_generated','article',$slug,[
        'provider'=>$provider,
        'cost_mode'=>$provider==='github_actions'?'github_free_guarded':'free_local',
        'asset_id'=>$assetId,
        'post_id'=>$postId,
        'request_id'=>$requestId,
        'artifact_id'=>$artifactId,
        'engine'=>$engine,
        'video_quality_gate'=>$videoGate,
        'publish_status'=>$publishStatus,
        'publish_job_id'=>$publishJobId,
        'publish_quality_score'=>$publishQuality,
        'publish_channels'=>isset($publishChannels)?$publishChannels:[],
        'youtube_auto_publish'=>isset($publishChannels)&&in_array('youtube',$publishChannels,true),
        'social_error'=>$socialError,
    ]);

    return [
        'status'=>'ready',
        'slug'=>$slug,
        'asset_id'=>$assetId,
        'post_id'=>$postId,
        'provider'=>$provider,
        'engine'=>$engine,
        'video_quality_gate'=>$videoGate,
        'publish_status'=>$publishStatus,
        'publish_job_id'=>$publishJobId,
        'publish_quality_score'=>$publishQuality,
        'social_error'=>$socialError,
    ];
}

function adm_radar_video_generate_local(string $slug): array
{
    $article=adm_radar_video_article($slug);
    $workspaceId=function_exists('adm_radar_social_workspace_id')?adm_radar_social_workspace_id():0;
    if($workspaceId<=0) throw new RuntimeException('Workspace social Cotativa não encontrado.');

    $root=adm_social_media_root($workspaceId).'/processed/radar-video/'.preg_replace('/[^a-z0-9-]/i','-',trim($slug));
    if(!is_dir($root)&&!@mkdir($root,0755,true)&&!is_dir($root)){
        throw new RuntimeException('Não foi possível criar a pasta da Video Factory.');
    }

    adm_db()->prepare("UPDATE radar_content_meta SET video_status='generating',video_provider='local_ffmpeg',video_last_error=NULL,updated_at=NOW() WHERE article_slug=?")
        ->execute([$slug]);

    $story=adm_radar_video_storyboard($article,false);
    if(count($story)<2) throw new RuntimeException('Conteúdo insuficiente para montar o vídeo.');

    $sceneFiles=[];
    foreach($story as $i=>$scene){
        $file=$root.'/scene-'.($i+1).'.jpg';
        adm_radar_video_scene(
            $file,
            (string)$scene['image'],
            (string)$scene['eyebrow'],
            (string)$scene['headline'],
            (string)$scene['body'],
            str_pad((string)($i+1),2,'0',STR_PAD_LEFT)
        );
        $sceneFiles[]=$file;
    }

    $output=$root.'/radar-short.mp4';
    adm_radar_video_run_ffmpeg(
        $sceneFiles,
        $output,
        max(3,min(6,(int)adm_setting('radar_video_seconds_per_scene',4)))
    );
    return adm_radar_video_finalize_output($slug,$output,'local_ffmpeg');
}

function adm_radar_video_generate(string $slug,bool $force=false): array
{
    if(!adm_radar_video_enabled()) throw new RuntimeException('Video Factory está desativada.');

    $meta=adm_db()->prepare("SELECT video_status,video_asset_id FROM radar_content_meta WHERE article_slug=? LIMIT 1");
    $meta->execute([$slug]);$mr=$meta->fetch()?:[];

    if(!$force&&in_array((string)($mr['video_status']??''),['ready','published'],true)&&(int)($mr['video_asset_id']??0)>0){
        return [
            'status'=>(string)$mr['video_status'],
            'asset_id'=>(int)$mr['video_asset_id'],
            'provider'=>'reused',
            'reused'=>true,
        ];
    }

    $cap=adm_radar_video_capability();
    if(!empty($cap['local']['ready'])) return adm_radar_video_generate_local($slug);
    if(!empty($cap['github']['ready'])) return adm_radar_video_github_dispatch($slug);

    $msg='Video Factory sem renderizador disponível. FFmpeg local indisponível e fallback GitHub não conectado/compatível.';
    adm_db()->prepare("UPDATE radar_content_meta SET video_status='blocked',video_last_error=?,updated_at=NOW() WHERE article_slug=?")
        ->execute([$msg,$slug]);
    throw new RuntimeException($msg);
}

function adm_radar_video_existing_job(string $slug): int
{
    try{
        $st=adm_db()->prepare("SELECT id FROM jobs
            WHERE type='radar_video_generate'
              AND status IN ('pending','processing','retry')
              AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.slug'))=?
            ORDER BY id DESC LIMIT 1");
        $st->execute([$slug]);
        return (int)($st->fetchColumn()?:0);
    }catch(Throwable){
        return 0;
    }
}

function adm_radar_video_queue(string $slug,bool $force=false): int
{
    $slug=trim($slug);
    if($slug==='') throw new RuntimeException('Slug do Radar ausente.');

    $existing=adm_radar_video_existing_job($slug);
    if($existing>0) return $existing;

    $provider=(string)(adm_radar_video_capability()['provider']??'blocked');
    $payload=json_encode(['slug'=>$slug,'force'=>$force],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

    adm_db()->prepare("INSERT INTO jobs(
        type,payload_json,status,priority,attempts,max_attempts,run_after,
        progress_percent,progress_stage,progress_message,progress_updated_at,created_at,updated_at
    ) VALUES('radar_video_generate',?,'pending',12,0,2,NOW(),5,'Video Factory',?,NOW(),NOW(),NOW())")
        ->execute([
            $payload,
            $provider==='github_actions'
                ?'Aguardando Worker · GitHub Actions FREE.'
                :'Aguardando Worker · FREE LOCAL.'
        ]);

    return (int)adm_db()->lastInsertId();
}

function adm_radar_video_reset_slug(string $slug): array
{
    $slug=trim($slug);
    if($slug==='') throw new RuntimeException('Slug do Radar ausente.');

    $st=adm_db()->prepare("SELECT video_status,video_request_id,video_asset_id FROM radar_content_meta WHERE article_slug=? LIMIT 1");
    $st->execute([$slug]);
    $meta=$st->fetch()?:[];
    $status=(string)($meta['video_status']??'');

    if(in_array($status,['ready','published'],true)){
        throw new RuntimeException('Este vídeo já está pronto/publicado e não pode ser resetado por este comando.');
    }

    try{
        adm_db()->prepare("UPDATE jobs
            SET status='done',locked_at=NULL,last_error='Encerrado por reset manual da Video Factory.',
                progress_percent=100,progress_stage='Resetado',
                progress_message='Tentativa antiga encerrada pelo administrador.',
                progress_updated_at=NOW(),updated_at=NOW()
            WHERE type='radar_video_generate'
              AND status IN ('pending','processing','retry','failed')
              AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.slug'))=?")
            ->execute([$slug]);
    }catch(Throwable){}

    adm_db()->prepare("UPDATE radar_content_meta
        SET video_status='not_generated',
            video_provider=NULL,
            video_style=NULL,
            video_template=NULL,
            video_theme=NULL,
            video_icon_pack=NULL,
            video_engine=NULL,
            video_dna_category_slug=NULL,
            video_dna_archetype=NULL,
            video_request_id=NULL,
            video_remote_run_id=NULL,
            video_remote_artifact_id=NULL,
            video_requested_at=NULL,
            video_last_error=NULL,
            video_progress_percent=0,
            video_progress_stage='Resetado · aguardando novo render',
            video_progress_updated_at=NOW(),
            updated_at=NOW()
        WHERE article_slug=?")->execute([$slug]);

    adm_audit('radar_video_reset','article',$slug,[
        'previous_status'=>$status,
        'previous_request_id'=>(string)($meta['video_request_id']??''),
        'asset_id'=>(int)($meta['video_asset_id']??0),
    ]);

    return [
        'ok'=>true,
        'slug'=>$slug,
        'previous_status'=>$status,
        'message'=>'Processo de vídeo resetado. A próxima geração será uma tentativa nova.',
    ];
}

function adm_radar_video_reset_and_dispatch(string $slug): array
{
    adm_radar_video_reset_slug($slug);
    $result=adm_radar_video_github_dispatch($slug);
    return $result+[
        'message'=>'Processo resetado e novo render enviado ao GitHub Actions.',
    ];
}

function adm_radar_video_retry_slug(string $slug): array
{
    $slug=trim($slug);
    if($slug==='') throw new RuntimeException('Slug do Radar ausente.');

    $cap=adm_radar_video_capability();
    if(empty($cap['github']['ready'])) throw new RuntimeException('GitHub Actions não está disponível para retry.');

    $st=adm_db()->prepare("SELECT video_status,video_request_id FROM radar_content_meta WHERE article_slug=? LIMIT 1");
    $st->execute([$slug]);
    $meta=$st->fetch()?:[];
    $status=(string)($meta['video_status']??'');

    if(in_array($status,['remote_queued','rendering_remote'],true)){
        return [
            'status'=>$status,
            'provider'=>'github_actions',
            'slug'=>$slug,
            'request_id'=>(string)($meta['video_request_id']??''),
            'reused_active'=>true,
            'message'=>'Este vídeo já possui um render ativo no GitHub Actions.',
        ];
    }

    try{
        adm_db()->prepare("UPDATE jobs
            SET status='done',locked_at=NULL,last_error='Encerrado por retry direto da Video Factory.',
                progress_percent=100,progress_stage='Substituído por retry direto',
                progress_message='Novo render disparado diretamente no GitHub Actions.',
                progress_updated_at=NOW(),updated_at=NOW()
            WHERE type='radar_video_generate'
              AND status IN ('pending','retry','failed')
              AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.slug'))=?")
            ->execute([$slug]);
    }catch(Throwable){}

    $result=adm_radar_video_github_dispatch($slug);
    adm_audit('radar_video_retry_direct','article',$slug,[
        'previous_status'=>$status,
        'previous_request_id'=>(string)($meta['video_request_id']??''),
        'request_id'=>(string)($result['request_id']??''),
        'master_template'=>(string)($result['master_template']??''),
        'theme'=>(string)($result['theme']??''),
        'icon_pack'=>(string)($result['icon_pack']??''),
        'creative_style'=>(string)($result['creative_style']??''),
    ]);

    return $result+[
        'slug'=>$slug,
        'message'=>'Retry enviado imediatamente ao GitHub Actions.',
    ];
}

function adm_radar_video_manual_dispatch_pending(): array
{
    $cap=adm_radar_video_capability();
    if(empty($cap['ready'])) throw new RuntimeException('Video Factory instalada, mas nenhum renderizador está disponível.');

    if((string)($cap['provider']??'')!=='github_actions'){
        return adm_radar_video_queue_pending(1);
    }

    $row=adm_db()->query("SELECT a.slug,COALESCE(m.video_status,'not_generated') video_status
        FROM articles a
        LEFT JOIN radar_content_meta m ON m.article_slug=a.slug
        WHERE COALESCE(m.content_visual_status,'prompt_ready')='ready'
          AND COALESCE(m.video_status,'not_generated') NOT IN (
            'ready','published','generating','remote_queued','rendering_remote'
          )
        ORDER BY
          CASE COALESCE(m.video_status,'not_generated')
            WHEN 'queued' THEN 0
            WHEN 'failed' THEN 1
            WHEN 'blocked' THEN 2
            ELSE 3
          END,
          a.id DESC
        LIMIT 1")->fetch()?:null;

    $isVariation=false;
    if(!$row){
        $row=adm_db()->query("SELECT a.slug,COALESCE(m.video_status,'not_generated') video_status
            FROM articles a
            LEFT JOIN radar_content_meta m ON m.article_slug=a.slug
            WHERE COALESCE(m.content_visual_status,'prompt_ready')='ready'
              AND COALESCE(m.video_status,'not_generated') IN ('ready','published')
            ORDER BY COALESCE(m.video_requested_at,m.updated_at,a.updated_at,a.created_at) DESC,a.id DESC
            LIMIT 1")->fetch()?:null;
        $isVariation=(bool)$row;
    }

    if(!$row){
        return ['queued'=>0,'job_ids'=>[],'provider'=>'github_actions','dispatched'=>0,'message'=>'Nenhum conteúdo visual pronto para gerar vídeo.'];
    }

    $slug=trim((string)$row['slug']);
    if($slug==='') throw new RuntimeException('Slug do Radar ausente.');

    $jobId=adm_radar_video_existing_job($slug);
    if($jobId>0){
        try{
            $st=adm_db()->prepare("SELECT status FROM jobs WHERE id=? LIMIT 1");
            $st->execute([$jobId]);
            $jobStatus=(string)($st->fetchColumn()?:'');
            if($jobStatus==='processing'){
                return [
                    'queued'=>1,'job_ids'=>[$jobId],'provider'=>'github_actions','dispatched'=>0,
                    'message'=>'O Worker já está processando este vídeo.'
                ];
            }
        }catch(Throwable){}
    }

    $result=adm_radar_video_github_dispatch($slug);

    if($jobId>0){
        try{
            adm_db()->prepare("UPDATE jobs
                SET status='done',attempts=attempts+1,last_error=NULL,locked_at=NULL,
                    progress_percent=100,progress_stage='Disparado',
                    progress_message='GitHub Actions disparado diretamente pelo Admin.',
                    progress_updated_at=NOW(),updated_at=NOW()
                WHERE id=? AND status IN ('pending','retry','failed')")
                ->execute([$jobId]);
        }catch(Throwable){}
    }

    adm_audit('radar_video_manual_instant_dispatch','article',$slug,[
        'job_id'=>$jobId,
        'new_variation'=>$isVariation,
        'request_id'=>(string)($result['request_id']??''),
        'master_template'=>(string)($result['master_template']??''),
        'creative_style'=>(string)($result['creative_style']??''),
    ]);

    return [
        'queued'=>0,
        'job_ids'=>$jobId>0?[$jobId]:[],
        'provider'=>'github_actions',
        'dispatched'=>1,
        'slug'=>$slug,
        'request_id'=>(string)($result['request_id']??''),
        'master_template'=>(string)($result['master_template']??''),
        'theme'=>(string)($result['theme']??''),
        'icon_pack'=>(string)($result['icon_pack']??''),
        'creative_style'=>(string)($result['creative_style']??''),
        'new_variation'=>$isVariation,
        'message'=>$isVariation
            ?'Sem pendentes: nova variação do último conteúdo pronto enviada ao GitHub Actions.'
            :'Render pendente enviado imediatamente ao GitHub Actions.',
    ];
}

function adm_radar_video_queue_pending(int $limit=1): array
{
    $cap=adm_radar_video_capability();
    if(empty($cap['ready'])) throw new RuntimeException('Video Factory instalada, mas nenhum renderizador está disponível.');

    $limit=max(1,min(3,$limit));
    $rows=adm_db()->query("SELECT a.slug
        FROM articles a
        LEFT JOIN radar_content_meta m ON m.article_slug=a.slug
        WHERE COALESCE(m.content_visual_status,'prompt_ready')='ready'
          AND COALESCE(m.video_status,'not_generated') NOT IN (
            'ready','published','generating','queued','remote_queued','rendering_remote'
          )
        ORDER BY a.id DESC
        LIMIT ".$limit)->fetchAll(PDO::FETCH_COLUMN)?:[];

    $jobs=[];
    foreach($rows as $slug){
        $slug=(string)$slug;
        if($slug==='') continue;
        $jobs[]=adm_radar_video_queue($slug,false);
        adm_db()->prepare("UPDATE radar_content_meta SET video_status='queued',video_provider=?,video_last_error=NULL,updated_at=NOW() WHERE article_slug=?")
            ->execute([$cap['provider'],$slug]);
    }

    return [
        'queued'=>count($jobs),
        'job_ids'=>$jobs,
        'provider'=>$cap['provider'],
    ];
}

function adm_radar_video_github_poll_pending(int $limit=3): array
{
    $gh=adm_radar_video_github_capability();
    if(empty($gh['ready'])) return ['ready'=>0,'waiting'=>0,'failed'=>0,'disabled'=>true];

    $limit=max(1,min(10,$limit));
    $rows=adm_db()->query("SELECT article_slug,video_request_id,video_requested_at
        FROM radar_content_meta
        WHERE video_provider='github_actions'
          AND video_status IN ('remote_queued','rendering_remote')
          AND COALESCE(video_request_id,'')<>''
        ORDER BY video_requested_at ASC
        LIMIT ".$limit)->fetchAll()?:[];

    $workspaceId=function_exists('adm_radar_social_workspace_id')?adm_radar_social_workspace_id():0;
    if($workspaceId<=0){
        return ['ready'=>0,'waiting'=>count($rows),'failed'=>0,'error'=>'workspace'];
    }

    $cfg=adm_radar_video_github_config();
    $ready=0;$waiting=0;$failed=0;

    foreach($rows as $row){
        $slug=(string)$row['article_slug'];
        $requestId=(string)$row['video_request_id'];

        try{
            $url='https://api.github.com/repos/'.$cfg['repo'].'/actions/artifacts?per_page=5&name='.rawurlencode('radar-video-'.$requestId);
            $resp=adm_deploy_http_api('GET',$url,$cfg['token']);
            $artifacts=(array)($resp['json']['artifacts']??[]);

            $artifact=null;
            foreach($artifacts as $candidate){
                if(empty($candidate['expired'])){
                    $artifact=$candidate;
                    break;
                }
            }

            if(!$artifact){
                $run=adm_radar_video_github_find_run($requestId);
                if(is_array($run)){
                    $health=adm_radar_video_github_run_health($run);
                    if(!empty($health['terminal_failure'])){
                        $runnerBlocked=!empty($health['runner_blocked']);
                        $runId=(int)($health['run_id']??0);
                        $conclusion=(string)($health['conclusion']??'failure');
                        $state=$runnerBlocked?'blocked':'failed';
                        $stage=$runnerBlocked?'GitHub Actions sem runner':'Falha no render';
                        $msg=$runnerBlocked
                            ?'GitHub Actions não iniciou o runner. O Autopilot pausou novas tentativas para proteger a cota gratuita; verifique minutos/limite de uso do Actions.'
                            :'GitHub Actions concluiu o render com status '.$conclusion.'.';

                        if($runnerBlocked){
                            adm_radar_video_github_open_circuit($msg);
                            // Continuity Guard: libera imediatamente o Image Autopilot.
                            // O vídeo continua preservado como blocked para retomada posterior.
                            adm_set_setting('radar_video_auto_last_status','GitHub Actions sem runner · fallback de imagem liberado');
                            adm_log('RADAR_VIDEO_CONTINUITY_FALLBACK',[
                                'slug'=>$slug,'request_id'=>$requestId,'run_id'=>$runId,
                                'fallback'=>'social_image_autopilot','video_preserved'=>true,
                            ]);
                        }

                        adm_db()->prepare("UPDATE radar_content_meta
                            SET video_status=?,video_remote_run_id=?,video_last_error=?,
                                video_progress_percent=20,video_progress_stage=?,
                                video_progress_message=?,video_progress_updated_at=NOW(),updated_at=NOW()
                            WHERE article_slug=?")
                            ->execute([$state,$runId,mb_substr($msg,0,1900),$stage,$msg,$slug]);
                        adm_log('RADAR_VIDEO_GITHUB_TERMINAL_FAILURE',[
                            'slug'=>$slug,'request_id'=>$requestId,'run_id'=>$runId,
                            'conclusion'=>$conclusion,'runner_blocked'=>$runnerBlocked,
                            'runner_id'=>(int)($health['runner_id']??0),
                            'steps'=>count((array)($health['steps']??[])),
                        ]);
                        $failed++;
                        continue;
                    }
                }

                $requested=strtotime((string)($row['video_requested_at']??''))?:time();
                if($requested<time()-2700){
                    $msg='GitHub Actions não entregou o artifact em até 45 minutos.';
                    adm_db()->prepare("UPDATE radar_content_meta SET video_status='failed',video_last_error=?,updated_at=NOW() WHERE article_slug=?")
                        ->execute([$msg,$slug]);
                    $failed++;
                }else{
                    adm_db()->prepare("UPDATE radar_content_meta SET video_status='rendering_remote',updated_at=NOW() WHERE article_slug=?")
                        ->execute([$slug]);
                    $waiting++;
                }
                continue;
            }

            $artifactId=(int)($artifact['id']??0);
            if($artifactId<=0) throw new RuntimeException('Artifact GitHub sem ID.');

            $downloadUrl=(string)($artifact['archive_download_url']??'');
            if($downloadUrl===''){
                $downloadUrl='https://api.github.com/repos/'.$cfg['repo'].'/actions/artifacts/'.$artifactId.'/zip';
            }
            $bin=adm_deploy_http_api('GET',$downloadUrl,$cfg['token'],null,true)['body'];
            if(strlen($bin)<1000) throw new RuntimeException('Artifact GitHub vazio.');

            $root=adm_social_media_root($workspaceId).'/processed/radar-video/'.preg_replace('/[^a-z0-9-]/i','-',$slug);
            if(!is_dir($root)&&!@mkdir($root,0755,true)&&!is_dir($root)){
                throw new RuntimeException('Não foi possível criar pasta de retorno da Video Factory.');
            }

            $zipPath=$root.'/remote-'.$requestId.'.zip';
            if(file_put_contents($zipPath,$bin)===false) throw new RuntimeException('Não foi possível salvar artifact ZIP.');

            $zip=new ZipArchive();
            if($zip->open($zipPath)!==true) throw new RuntimeException('Não foi possível abrir artifact ZIP.');

            $idx=$zip->locateName('radar-short.mp4',ZipArchive::FL_NODIR);
            if($idx===false){
                $zip->close();
                throw new RuntimeException('Artifact não contém radar-short.mp4.');
            }

            $engineUsed='hyperframes';
            $engineIdx=$zip->locateName('engine-used.txt',ZipArchive::FL_NODIR);
            if($engineIdx!==false){
                $engineRaw=trim((string)$zip->getFromIndex($engineIdx));
                if(in_array($engineRaw,['hyperframes','revideo','revideo-motion-v2-fallback'],true)) $engineUsed=$engineRaw;
            }
            $resultMeta=[];
            $resultIdx=$zip->locateName('result.json',ZipArchive::FL_NODIR);
            if($resultIdx!==false){
                $decoded=json_decode((string)$zip->getFromIndex($resultIdx),true);
                if(is_array($decoded)) $resultMeta=$decoded;
            }
            if(!$resultMeta){
                $zip->close();
                @unlink($zipPath);
                throw new RuntimeException('Artifact Motion V2 sem result.json de qualidade.');
            }
            if((string)($resultMeta['request_id']??'')!==$requestId){
                $zip->close();
                @unlink($zipPath);
                throw new RuntimeException('Artifact Motion V2 pertence a outro request_id.');
            }
            if((string)($resultMeta['style']??'')!=='cotativa_motion_director_v2'){
                $zip->close();
                @unlink($zipPath);
                throw new RuntimeException('Artifact não foi dirigido pelo Cotativa Motion Director V2.');
            }
            if((string)($resultMeta['narrative_model']??'')!=='retention_ladder_v1'){
                $zip->close();
                @unlink($zipPath);
                throw new RuntimeException('Artifact não possui o contrato Retention Ladder V1.');
            }

            $artifactGate=is_array($resultMeta['quality_gate']??null)?$resultMeta['quality_gate']:[];
            $sceneCount=(int)($resultMeta['scene_count']??0);
            $sceneRoles=array_values((array)($resultMeta['scene_roles']??[]));
            $duration=(float)($resultMeta['duration_seconds']??0);
            $gateOk=
                !empty($artifactGate['passed'])
                && !empty($artifactGate['retention_contract'])
                && !empty($artifactGate['hook_first'])
                && !empty($artifactGate['cta_last'])
                && !empty($artifactGate['variable_duration'])
                && !empty($artifactGate['typography_first'])
                && !empty($artifactGate['direct_message_before_metaphor'])
                && !empty($artifactGate['exclusive_scene_window'])
                && $sceneCount>=3 && $sceneCount<=6
                && count($sceneRoles)===$sceneCount
                && ($sceneRoles[0]??'')==='hook'
                && ($sceneRoles[$sceneCount-1]??'')==='cta'
                && $duration>=8.0 && $duration<=31.5;

            if(!empty($resultMeta['fallback_degraded'])||$engineUsed!=='hyperframes'||!$gateOk){
                $zip->close();
                adm_db()->prepare("UPDATE radar_content_meta
                    SET video_status='failed',video_last_error=?,
                        video_progress_stage='Motion V2 · quality gate bloqueado',
                        video_progress_message=?,video_progress_updated_at=NOW(),updated_at=NOW()
                    WHERE article_slug=?")
                    ->execute([
                        !empty($resultMeta['fallback_degraded'])
                            ? 'HyperFrames falhou e o fallback degradado foi bloqueado.'
                            : 'O vídeo não passou no Retention Quality Gate da Cotativa.',
                        'O MP4 não foi enviado para a Biblioteca nem para publicação automática.',
                        $slug
                    ]);
                adm_log('RADAR_VIDEO_RETENTION_GATE_BLOCKED',[
                    'slug'=>$slug,'request_id'=>$requestId,'artifact_id'=>$artifactId,'engine'=>$engineUsed,
                    'scene_count'=>$sceneCount,'scene_roles'=>$sceneRoles,'duration'=>$duration,'quality_gate'=>$artifactGate
                ]);
                @unlink($zipPath);
                $failed++;
                continue;
            }

            $name=$zip->getNameIndex($idx);
            $stream=$zip->getStream($name);
            if(!$stream){
                $zip->close();
                throw new RuntimeException('Não foi possível ler MP4 do artifact.');
            }

            $output=$root.'/radar-short.mp4';
            $out=fopen($output,'wb');
            if(!$out){
                fclose($stream);$zip->close();
                throw new RuntimeException('Não foi possível salvar MP4 retornado.');
            }

            stream_copy_to_stream($stream,$out);
            fclose($stream);fclose($out);$zip->close();@unlink($zipPath);

            adm_radar_video_finalize_output($slug,$output,'github_actions',$requestId,$artifactId,$engineUsed);
            adm_radar_video_github_close_circuit();
            $ready++;
        }catch(Throwable $e){
            $msg=mb_substr($e->getMessage(),0,1900);
            adm_db()->prepare("UPDATE radar_content_meta SET video_last_error=?,updated_at=NOW() WHERE article_slug=?")
                ->execute([$msg,$slug]);
            adm_log('RADAR_VIDEO_GITHUB_POLL_ERROR',[
                'slug'=>$slug,
                'request_id'=>$requestId,
                'error'=>$msg,
            ]);
            $waiting++;
        }
    }

    return [
        'ready'=>$ready,
        'waiting'=>$waiting,
        'failed'=>$failed,
        'checked'=>count($rows),
    ];
}

function adm_radar_video_auto_config(): array
{
    return [
        'enabled'=>(bool)adm_setting('radar_video_auto_create',true) && adm_radar_video_enabled(),
        'interval_minutes'=>max(30,min(1440,(int)adm_setting('radar_video_auto_interval_minutes',30))),
        'daily_cap'=>max(1,min(12,(int)adm_setting('radar_video_auto_daily_cap',12))),
        'rapid_test_mode'=>(bool)adm_setting('radar_video_rapid_test_mode',true),
        'max_active'=>max(1,min(3,(int)adm_setting('radar_video_auto_max_active',1))),
        'last_queue_at'=>(string)adm_setting('radar_video_auto_last_queue_at',''),
        'last_status'=>(string)adm_setting('radar_video_auto_last_status','Aguardando primeiro ciclo'),
    ];
}

function adm_radar_video_auto_daily_count(): int
{
    try{
        $rapid=(bool)adm_setting('radar_video_rapid_test_mode',true);
        $started=trim((string)adm_setting('radar_video_rapid_test_started_at',''));
        if($rapid&&$started!==''&&strtotime($started)!==false){
            $st=adm_db()->prepare("SELECT COUNT(*) FROM audit_logs
                WHERE action='radar_video_auto_queued'
                  AND created_at>=CURDATE()
                  AND created_at>=?");
            $st->execute([$started]);
        }else{
            $st=adm_db()->prepare("SELECT COUNT(*) FROM audit_logs
                WHERE action='radar_video_auto_queued' AND created_at>=CURDATE()");
            $st->execute();
        }
        return (int)$st->fetchColumn();
    }catch(Throwable){
        return 0;
    }
}

function adm_radar_video_auto_repair_stale(): array
{
    $repairedJobs=0;$repairedMeta=0;
    try{
        // Worker interrompido não pode deixar um job "processing" preso para sempre.
        $st=adm_db()->prepare("UPDATE jobs
            SET status='retry',locked_at=NULL,run_after=NOW(),
                progress_stage='Auto-Recovery · retry',
                progress_message='Job de vídeo recuperado automaticamente após ficar travado.',
                progress_updated_at=NOW(),updated_at=NOW()
            WHERE type='radar_video_generate'
              AND status='processing'
              AND COALESCE(locked_at,updated_at)<DATE_SUB(NOW(),INTERVAL 30 MINUTE)");
        $st->execute();$repairedJobs+=(int)$st->rowCount();
    }catch(Throwable){}

    try{
        // queued/generating sem job ativo é estado órfão.
        $st=adm_db()->prepare("UPDATE radar_content_meta m
            SET m.video_status=IF(COALESCE(m.video_asset_id,0)>0,'ready','not_generated'),
                m.video_last_error=NULL,
                m.video_progress_stage='Auto-Recovery · estado órfão liberado',
                m.video_progress_message='O Autopilot liberou um estado antigo sem job ativo.',
                m.video_progress_updated_at=NOW(),m.updated_at=NOW()
            WHERE m.video_status IN ('queued','generating')
              AND m.updated_at<DATE_SUB(NOW(),INTERVAL 35 MINUTE)
              AND NOT EXISTS (
                SELECT 1 FROM jobs j
                WHERE j.type='radar_video_generate'
                  AND j.status IN ('pending','processing','retry')
                  AND JSON_UNQUOTE(JSON_EXTRACT(j.payload_json,'$.slug'))=m.article_slug
              )");
        $st->execute();$repairedMeta+=(int)$st->rowCount();
    }catch(Throwable){}

    try{
        // GitHub Actions tem timeout muito menor que isso. Se ficou remoto por 45 min,
        // a tentativa é considerada órfã e o artigo volta a ser elegível.
        $st=adm_db()->prepare("UPDATE radar_content_meta
            SET video_status=IF(COALESCE(video_asset_id,0)>0,'ready','not_generated'),
                video_request_id=NULL,video_remote_run_id=NULL,video_remote_artifact_id=NULL,
                video_last_error='Auto-Recovery: render remoto expirado e liberado para nova tentativa.',
                video_progress_percent=0,
                video_progress_stage='Auto-Recovery · render remoto expirado',
                video_progress_message='Tentativa remota antiga liberada para um novo teste.',
                video_progress_updated_at=NOW(),updated_at=NOW()
            WHERE video_status IN ('remote_queued','rendering_remote')
              AND COALESCE(video_progress_updated_at,updated_at)<DATE_SUB(NOW(),INTERVAL 45 MINUTE)");
        $st->execute();$repairedMeta+=(int)$st->rowCount();
    }catch(Throwable){}

    if($repairedJobs>0||$repairedMeta>0){
        adm_audit('radar_video_auto_recovery','system','video_factory',[
            'jobs'=>$repairedJobs,'meta'=>$repairedMeta
        ]);
    }
    return ['jobs'=>$repairedJobs,'meta'=>$repairedMeta];
}

function adm_radar_video_auto_active_count(): int
{
    // Count logical active work once. Old behavior double-counted the same queued video
    // in radar_content_meta + jobs and treated far-future retries as active forever.
    $active=0;
    try{
        $active+=(int)adm_db()->query("SELECT COUNT(*) FROM jobs
            WHERE type='radar_video_generate'
              AND (
                status='processing'
                OR (status IN ('pending','retry') AND run_after<=DATE_ADD(NOW(),INTERVAL 5 MINUTE))
              )")->fetchColumn();
    }catch(Throwable){}
    try{
        // Remote renders no longer have an active local job, so count them separately.
        $active+=(int)adm_db()->query("SELECT COUNT(*) FROM radar_content_meta
            WHERE COALESCE(video_status,'') IN ('remote_queued','rendering_remote')")->fetchColumn();
    }catch(Throwable){}
    return $active;
}

function adm_radar_video_auto_candidate(bool $rapid=false): array
{
    try{
        // 1) Sempre prefere conteúdo que nunca teve vídeo.
        // Desde v4.10.20 o HyperFrames usa o DNA empresarial e não reutiliza as
        // imagens do artigo, então falha/cota do Image Engine não bloqueia o vídeo.
        $st=adm_db()->query("SELECT a.slug,COALESCE(m.video_status,'not_generated') video_status,
                COALESCE(m.video_asset_id,0) video_asset_id
            FROM articles a
            INNER JOIN radar_content_meta m ON m.article_slug=a.slug
            WHERE COALESCE(m.video_status,'not_generated') IN ('not_generated','')
              AND COALESCE(m.video_asset_id,0)=0
              AND NOT EXISTS (
                SELECT 1 FROM jobs j
                WHERE j.type='radar_video_generate'
                  AND j.status IN ('pending','processing','retry')
                  AND JSON_UNQUOTE(JSON_EXTRACT(j.payload_json,'$.slug'))=a.slug
              )
            ORDER BY
                CASE WHEN LOWER(CONCAT_WS(' ',a.title,a.description,a.category)) REGEXP 'orçamento|cotação|contratar|cliente|lead|venda|whatsapp|google|site|seo|ads|conversão' THEN 0 ELSE 1 END,
                a.id DESC
            LIMIT 1");
        $row=$st->fetch();
        if($row){
            return ['slug'=>trim((string)$row['slug']),'force'=>false,'reason'=>'new_content'];
        }

        if(!$rapid) return ['slug'=>'','force'=>false,'reason'=>'no_new_content'];

        // 2) No Rapid Test, quando o estoque "novo" termina, gera VARIAÇÕES de artigos
        // já prontos. Evita repetir o mesmo tema nas últimas 6 horas.
        $st=adm_db()->query("SELECT a.slug,COALESCE(m.video_status,'not_generated') video_status,
                COALESCE(m.video_asset_id,0) video_asset_id,
                (
                    SELECT MAX(al.created_at) FROM audit_logs al
                    WHERE al.action='radar_video_auto_queued'
                      AND al.entity='article'
                      AND al.entity_id=a.slug
                ) last_auto_at
            FROM articles a
            INNER JOIN radar_content_meta m ON m.article_slug=a.slug
            WHERE COALESCE(m.video_status,'not_generated') NOT IN ('queued','generating','remote_queued','rendering_remote')
              AND NOT EXISTS (
                SELECT 1 FROM jobs j
                WHERE j.type='radar_video_generate'
                  AND j.status IN ('pending','processing','retry')
                  AND JSON_UNQUOTE(JSON_EXTRACT(j.payload_json,'$.slug'))=a.slug
              )
              AND NOT EXISTS (
                SELECT 1 FROM audit_logs recent
                WHERE recent.action='radar_video_auto_queued'
                  AND recent.entity='article'
                  AND recent.entity_id=a.slug
                  AND recent.created_at>=DATE_SUB(NOW(),INTERVAL 6 HOUR)
              )
            ORDER BY last_auto_at IS NULL DESC,last_auto_at ASC,a.id DESC
            LIMIT 1");
        $row=$st->fetch();
        if($row){
            $status=(string)$row['video_status'];$asset=(int)$row['video_asset_id'];
            return [
                'slug'=>trim((string)$row['slug']),
                'force'=>$asset>0||in_array($status,['ready','published'],true),
                'reason'=>'rapid_variation',
            ];
        }

        // 3) Se todos já foram usados recentemente, escolhe o menos recente para o
        // laboratório não parar completamente.
        $st=adm_db()->query("SELECT a.slug,COALESCE(m.video_status,'not_generated') video_status,
                COALESCE(m.video_asset_id,0) video_asset_id,
                (
                    SELECT MAX(al.created_at) FROM audit_logs al
                    WHERE al.action='radar_video_auto_queued'
                      AND al.entity='article'
                      AND al.entity_id=a.slug
                ) last_auto_at
            FROM articles a
            INNER JOIN radar_content_meta m ON m.article_slug=a.slug
            WHERE COALESCE(m.video_status,'not_generated') NOT IN ('queued','generating','remote_queued','rendering_remote')
              AND NOT EXISTS (
                SELECT 1 FROM jobs j
                WHERE j.type='radar_video_generate'
                  AND j.status IN ('pending','processing','retry')
                  AND JSON_UNQUOTE(JSON_EXTRACT(j.payload_json,'$.slug'))=a.slug
              )
            ORDER BY last_auto_at IS NULL DESC,last_auto_at ASC,a.id DESC
            LIMIT 1");
        $row=$st->fetch();
        if(!$row) return ['slug'=>'','force'=>false,'reason'=>'no_eligible_content'];
        $status=(string)$row['video_status'];$asset=(int)$row['video_asset_id'];
        return [
            'slug'=>trim((string)$row['slug']),
            'force'=>$asset>0||in_array($status,['ready','published'],true),
            'reason'=>'rapid_rotation',
        ];
    }catch(Throwable $e){
        adm_log('RADAR_VIDEO_AUTO_CANDIDATE_ERROR',['error'=>$e->getMessage()]);
        return ['slug'=>'','force'=>false,'reason'=>'query_error'];
    }
}

function adm_radar_video_auto_schedule_due(): array
{
    $cfg=adm_radar_video_auto_config();
    if(!$cfg['enabled']) return ['queued'=>0,'status'=>'disabled'];

    $recovery=adm_radar_video_auto_repair_stale();

    // Em produção normal o render respeita a janela social. No Rapid Test a geração
    // fica desacoplada da publicação: continua criando amostras a cada 30 min enquanto
    // o Worker drena a Biblioteca em paralelo, sempre com os Quality Gates.
    $workspaceId=function_exists('adm_radar_social_workspace_id')?adm_radar_social_workspace_id():0;
    if(empty($cfg['rapid_test_mode']) && $workspaceId>0 && function_exists('adm_social_autopilot_sync_ready_for_generation')
       && !adm_social_autopilot_sync_ready_for_generation($workspaceId)){
        $sync=function_exists('adm_social_autopilot_sync_state')?adm_social_autopilot_sync_state($workspaceId):[];
        $next=(string)($sync['next_publish_at']??'');
        adm_set_setting('radar_video_auto_last_status','Sync aguardando janela Meta'.($next!==''?' · '.$next:''));
        return ['queued'=>0,'status'=>'sync_wait','next_publish_at'=>$next,'reason'=>(string)($sync['reason']??'waiting')];
    }

    $cap=adm_radar_video_capability();
    if(empty($cap['ready'])){
        adm_set_setting('radar_video_auto_last_status','Aguardando renderizador disponível');
        return ['queued'=>0,'status'=>'renderer_unavailable'];
    }

    $circuit=adm_radar_video_github_circuit_state();
    if(empty($cap['local']['ready'])&&!empty($cap['github']['ready'])&&!empty($circuit['active'])){
        $until=(string)($circuit['until']??'');
        $reason=(string)($circuit['reason']??'GitHub Actions temporariamente indisponível.');
        adm_set_setting('radar_video_auto_last_status','Video Factory em cooldown automático'.($until!==''?' até '.$until:''));
        return [
            'queued'=>0,'status'=>'renderer_cooldown','provider'=>'github_actions',
            'until'=>$until,'reason'=>$reason,
        ];
    }

    $today=adm_radar_video_auto_daily_count();
    if($today>=(int)$cfg['daily_cap']){
        adm_set_setting('radar_video_auto_last_status','Limite piloto diário atingido');
        return ['queued'=>0,'status'=>'daily_cap','today'=>$today,'daily_cap'=>(int)$cfg['daily_cap']];
    }

    $active=adm_radar_video_auto_active_count();
    if($active>=(int)$cfg['max_active']) return ['queued'=>0,'status'=>'busy','active'=>$active];

    $last=trim((string)$cfg['last_queue_at']);
    if($last!==''){
        $ts=strtotime($last);
        if($ts!==false && $ts>time()-((int)$cfg['interval_minutes']*60)){
            return ['queued'=>0,'status'=>'cadence','last_queue_at'=>$last];
        }
    }

    $candidate=adm_radar_video_auto_candidate(!empty($cfg['rapid_test_mode']));
    $slug=trim((string)($candidate['slug']??''));
    $force=!empty($candidate['force']);
    if($slug===''){
        adm_set_setting('radar_video_auto_last_status','Sem conteúdo elegível para o laboratório de vídeo');
        return ['queued'=>0,'status'=>'idle_no_source','candidate_reason'=>(string)($candidate['reason']??'none'),'recovery'=>$recovery];
    }

    $jobId=adm_radar_video_queue($slug,$force);
    adm_db()->prepare("UPDATE radar_content_meta
        SET video_status='queued',video_provider=?,video_last_error=NULL,
            video_progress_percent=5,video_progress_stage='Video Autopilot · na fila',
            video_progress_updated_at=NOW(),updated_at=NOW()
        WHERE article_slug=?")
        ->execute([(string)($cap['provider']??'auto'),$slug]);

    $now=adm_now();
    adm_set_setting('radar_video_auto_last_queue_at',$now);
    adm_set_setting('radar_video_auto_last_status','Vídeo automático enfileirado: '.$slug.' · '.(string)($candidate['reason']??'candidate'));
    adm_audit('radar_video_auto_queued','article',$slug,[
        'job_id'=>$jobId,
        'provider'=>(string)($cap['provider']??''),
        'daily_count'=>$today+1,
        'daily_cap'=>(int)$cfg['daily_cap'],
        'interval_minutes'=>(int)$cfg['interval_minutes'],
        'max_active'=>(int)$cfg['max_active'],
        'force_variation'=>$force,
        'candidate_reason'=>(string)($candidate['reason']??''),
        'recovery'=>$recovery,
        'publish_mode'=>!empty($cfg['rapid_test_mode'])?'rapid_test_generation':'generated_publish_sync',
        'cost_mode'=>(string)($cap['provider']??'')==='github_actions'?'github_free_guarded':'free_local',
    ]);

    return [
        'queued'=>1,'status'=>'queued','job_id'=>$jobId,'slug'=>$slug,
        'force_variation'=>$force,'candidate_reason'=>(string)($candidate['reason']??''),
        'today'=>$today+1,'daily_cap'=>(int)$cfg['daily_cap'],'recovery'=>$recovery,
        'publish_mode'=>!empty($cfg['rapid_test_mode'])?'rapid_test_generation':'generated_publish_sync',
    ];
}

function adm_radar_video_stats(): array
{
    $out=['ready'=>0,'pending'=>0,'failed'=>0,'blocked'=>0];
    try{
        foreach(adm_db()->query("SELECT COALESCE(video_status,'not_generated') s,COUNT(*) n
            FROM radar_content_meta
            GROUP BY COALESCE(video_status,'not_generated')")->fetchAll()?:[] as $r){
            $s=(string)$r['s'];$n=(int)$r['n'];
            if(in_array($s,['ready','published'],true)) $out['ready']+=$n;
            elseif($s==='blocked') $out['blocked']+=$n;
            elseif($s==='failed') $out['failed']+=$n;
            else $out['pending']+=$n;
        }
    }catch(Throwable){}
    return $out;
}
