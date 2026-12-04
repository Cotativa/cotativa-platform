<?php

declare(strict_types=1);

/**
 * Cotativa Social Image Autopilot v4.10.9
 *
 * Orquestra o que já existe no projeto:
 * fonte Radar/Segmentos -> conceito -> imagem premium FREE -> copy IG/FB
 * -> Quality Gate -> publicação sincronizada imediata quando a janela Meta abre -> logs/auditoria.
 *
 * Sem novo banco paralelo: usa settings, jobs, social_posts, audit_logs
 * e os providers do Radar Image Engine.
 */

function adm_social_image_autopilot_key(int $workspaceId,string $suffix): string
{
    return 'social_image_autopilot_'.$workspaceId.'_'.$suffix;
}

function adm_social_image_autopilot_config(int $workspaceId): array
{
    $workspace=adm_social_workspace($workspaceId);
    $isCotativa=(string)($workspace['slug']??'')==='cotativa';

    $mediaMode=(string)adm_setting('social_autopilot_media_mode',$isCotativa?'video_first':'mixed');
    if(!in_array($mediaMode,['video_first','video_only','mixed'],true)) $mediaMode=$isCotativa?'video_first':'mixed';

    $mode=(string)adm_setting(adm_social_image_autopilot_key($workspaceId,'mode'),$isCotativa?'automatic':'approval');
    if(!in_array($mode,['automatic','approval','paused'],true)) $mode='approval';

    $source=(string)adm_setting(adm_social_image_autopilot_key($workspaceId,'source_mode'),'mixed');
    if(!in_array($source,['mixed','radar','segments'],true)) $source='mixed';

    $enabled=(bool)adm_setting(adm_social_image_autopilot_key($workspaceId,'enabled'),$isCotativa);
    if($isCotativa&&$mediaMode==='video_only'){
        $enabled=false;
        $mode='paused';
    }

    return [
        'enabled'=>$enabled,
        'mode'=>$mode,
        'media_mode'=>$mediaMode,
        'source_mode'=>$source,
        'interval_minutes'=>max(15,min(10080,(int)adm_setting(adm_social_image_autopilot_key($workspaceId,'interval_minutes'),$isCotativa?60:1440))),
        'daily_cap'=>max(1,min(30,(int)adm_setting(adm_social_image_autopilot_key($workspaceId,'daily_cap'),$isCotativa?10:1))),
        'last_run_at'=>(string)adm_setting(adm_social_image_autopilot_key($workspaceId,'last_run_at'),''),
        'last_status'=>(string)adm_setting(adm_social_image_autopilot_key($workspaceId,'last_status'),'Nunca executado'),
        'last_post_id'=>(int)adm_setting(adm_social_image_autopilot_key($workspaceId,'last_post_id'),0),
        'last_source_type'=>(string)adm_setting(adm_social_image_autopilot_key($workspaceId,'last_source_type'),''),
    ];
}

function adm_social_image_autopilot_video_priority_state(int $workspaceId): array
{
    $workspace=adm_social_workspace($workspaceId);
    $isCotativa=(string)($workspace['slug']??'')==='cotativa';
    if(!$isCotativa) return ['active'=>false,'ready_missing'=>0,'rendering'=>0,'reason'=>'not_cotativa'];

    $readyMissing=0;$rendering=0;
    try{
        $metaChannels=function_exists('adm_social_connected_meta_channels')
            ?adm_social_connected_meta_channels($workspaceId):[];
        if($metaChannels){
            $st=adm_db()->prepare("SELECT s.id
                FROM social_media_assets s
                WHERE s.workspace_id=?
                  AND s.media_type='video'
                  AND s.source_key LIKE 'radar-video:%'
                  AND s.status IN ('ready','reserved')
                ORDER BY s.id DESC LIMIT 30");
            $st->execute([$workspaceId]);
            foreach($st->fetchAll(PDO::FETCH_COLUMN)?:[] as $assetId){
                foreach($metaChannels as $platform){
                    $pub=adm_db()->prepare("SELECT COUNT(*)
                        FROM social_publications sp
                        INNER JOIN social_posts p ON p.id=sp.post_id
                        WHERE p.workspace_id=? AND p.media_asset_id=?
                          AND sp.channel=? AND sp.status='published'");
                    $pub->execute([$workspaceId,(int)$assetId,$platform]);
                    if((int)$pub->fetchColumn()===0){
                        $readyMissing++;
                        break;
                    }
                }
            }
        }
    }catch(Throwable $e){
        adm_log('SOCIAL_IMAGE_VIDEO_PRIORITY_READY_ERROR',['workspace_id'=>$workspaceId,'error'=>$e->getMessage()]);
    }

    try{
        $rendering=(int)adm_db()->query("SELECT COUNT(*) FROM radar_content_meta
            WHERE COALESCE(video_status,'') IN ('queued','generating','remote_queued','rendering_remote')")->fetchColumn();
        $rendering+=(int)adm_db()->query("SELECT COUNT(*) FROM jobs
            WHERE type='radar_video_generate'
              AND (
                status='processing'
                OR (status IN ('pending','retry') AND run_after<=DATE_ADD(NOW(),INTERVAL 5 MINUTE))
              )")->fetchColumn();
    }catch(Throwable){}

    $active=$readyMissing>0||$rendering>0;
    return [
        'active'=>$active,
        'ready_missing'=>$readyMissing,
        'rendering'=>$rendering,
        'reason'=>$readyMissing>0?'ready_video_waiting':($rendering>0?'video_rendering':'no_video_pressure'),
    ];
}


function adm_social_image_autopilot_daily_count(int $workspaceId): int
{
    try{
        $st=adm_db()->prepare("SELECT COUNT(*) FROM audit_logs
          WHERE action='social_image_autopilot_completed'
            AND created_at>=CURDATE()
            AND JSON_UNQUOTE(JSON_EXTRACT(COALESCE(meta_json,'{}'),'$.workspace_id'))=?");
        $st->execute([(string)$workspaceId]);
        return (int)$st->fetchColumn();
    }catch(Throwable){return 0;}
}

function adm_social_image_autopilot_existing_job(int $workspaceId): int
{
    try{
        $st=adm_db()->prepare("SELECT id FROM jobs
          WHERE type='social_image_autopilot'
            AND status IN ('pending','processing','retry')
            AND CAST(JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.workspace_id')) AS UNSIGNED)=?
          ORDER BY id DESC LIMIT 1");
        $st->execute([$workspaceId]);
        return (int)($st->fetchColumn()?:0);
    }catch(Throwable){return 0;}
}

function adm_social_image_autopilot_due(int $workspaceId): bool
{
    $cfg=adm_social_image_autopilot_config($workspaceId);
    if(!$cfg['enabled']||$cfg['mode']==='paused') return false;
    if(adm_social_image_autopilot_existing_job($workspaceId)>0) return false;
    if(adm_social_image_autopilot_daily_count($workspaceId)>=$cfg['daily_cap']) return false;

    // Cotativa Video First: if a Reel is rendering or a ready MP4 is still missing
    // Instagram/Facebook publication, static cards wait. This prevents image floods.
    if($cfg['media_mode']==='video_first'){
        $videoPriority=adm_social_image_autopilot_video_priority_state($workspaceId);
        if(!empty($videoPriority['active'])){
            adm_set_setting(
                adm_social_image_autopilot_key($workspaceId,'last_status'),
                'video_priority: '.(string)$videoPriority['reason'].
                ' · ready_missing '.(int)$videoPriority['ready_missing'].
                ' · rendering '.(int)$videoPriority['rendering']
            );
            return false;
        }
    }

    if($cfg['mode']==='automatic' && function_exists('adm_social_autopilot_sync_ready_for_generation')){
        if(!adm_social_autopilot_sync_ready_for_generation($workspaceId)){
            // No Video First, uma geração de vídeo em andamento não pode bloquear
            // o fallback para sempre. O Continuity Guard decide se a imagem já pode assumir.
            if($cfg['media_mode']==='video_first' && function_exists('adm_social_publication_continuity_state')){
                $continuity=adm_social_publication_continuity_state($workspaceId);
                $canFallback=!empty($continuity['fallback_allowed'])
                    && !empty($continuity['publish_window_open'])
                    && !adm_social_autopilot_active_publish_job($workspaceId);
                if(!$canFallback){
                    adm_set_setting(adm_social_image_autopilot_key($workspaceId,'last_status'),
                        'video_first_wait: '.(string)($continuity['reason']??'waiting'));
                    return false;
                }
            }else{
                if(function_exists('adm_social_autopilot_sync_state')){
                    $sync=adm_social_autopilot_sync_state($workspaceId);
                    adm_set_setting(adm_social_image_autopilot_key($workspaceId,'last_status'),
                        'sync_wait: '.(string)($sync['reason']??'waiting'));
                }
                return false;
            }
        }
    }

    $last=(string)$cfg['last_run_at'];
    if($last==='') return true;
    $ts=strtotime($last);
    return $ts===false || $ts<=time()-((int)$cfg['interval_minutes']*60);
}

function adm_social_image_autopilot_queue(int $workspaceId,bool $force=false): int
{
    if(!adm_social_workspace($workspaceId)) throw new RuntimeException('Workspace social inválido.');
    $existing=adm_social_image_autopilot_existing_job($workspaceId);
    if($existing>0) return $existing;

    $payload=json_encode([
        'workspace_id'=>$workspaceId,
        'force'=>$force,
        'cost_mode'=>'free_only',
    ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

    adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,progress_percent,progress_stage,progress_message,progress_updated_at,created_at,updated_at)
      VALUES('social_image_autopilot',?,'pending',58,0,2,NOW(),5,'Social Image Autopilot','Aguardando Worker · ZERO-COST LOCK.',NOW(),NOW(),NOW())")
      ->execute([$payload]);

    return (int)adm_db()->lastInsertId();
}

function adm_social_image_autopilot_schedule_due(): array
{
    if(!adm_table_exists('social_workspaces')) return ['queued'=>0,'job_ids'=>[]];
    $rows=adm_db()->query("SELECT id FROM social_workspaces WHERE active=1 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN)?:[];
    $jobs=[];
    foreach($rows as $id){
        $workspaceId=(int)$id;
        if($workspaceId<=0||!adm_social_image_autopilot_due($workspaceId)) continue;
        $jobs[]=adm_social_image_autopilot_queue($workspaceId,false);
    }
    return ['queued'=>count($jobs),'job_ids'=>$jobs];
}

function adm_social_image_autopilot_creative_schema(): array
{
    return [
        'type'=>'object',
        'properties'=>[
            'headline'=>['type'=>'string'],
            'visual_concept'=>['type'=>'string'],
            'caption_brief'=>['type'=>'string'],
            'cta'=>['type'=>'string'],
        ],
        'required'=>['headline','visual_concept','caption_brief','cta'],
    ];
}

function adm_social_image_autopilot_creative(array $source): array
{
    require_once __DIR__.'/gemini.php';

    $name=trim((string)($source['name']??$source['title']??'Negócios digitais'));
    $category=trim((string)($source['category']??'Marketing digital'));
    $objective=trim((string)($source['objective']??''));
    $challenge=trim((string)($source['challenge_copy']??$source['description']??''));
    $opportunity=trim((string)($source['opportunity_copy']??''));
    $cta=trim((string)($source['cta_line']??'Fale com a Cotativa.'));

    $prompt="Você é diretor criativo da Cotativa. Crie o conceito de UMA peça publicitária premium para Instagram e Facebook em português do Brasil.\n".
        "Fonte real: {$name}\nCategoria: {$category}\nObjetivo: {$objective}\nDesafio: ".mb_substr($challenge,0,500)."\nOportunidade: ".mb_substr($opportunity,0,500)."\nCTA disponível: {$cta}\n".
        "Regras: não invente preços, números, resultados, clientes, certificações ou promessas. Headline curta, forte e natural, idealmente até 58 caracteres. ".
        "visual_concept deve descrever uma cena sofisticada e específica relacionada ao negócio, visual-first. A cena-base deve ser completamente SEM TEXTO. ".
        "Não peça placas, letreiros, legendas, interfaces legíveis, palavras em telas, nomes de lojas, embalagens rotuladas, documentos escritos, números, slogans ou logotipos. ".
        "Quando houver tela, placa, papel ou embalagem, descreva como blank/unlabeled, sem caracteres visíveis. ".
        "Evite banco de imagens genérico, mãos aleatórias, equipes sorrindo para câmera, terminal/hacker, cyberpunk e clichês de IA. ".
        "A headline, categoria, CTA e logotipo serão aplicados depois pelo compositor determinístico da Cotativa, então preserve respiro no terço inferior.";

    $r=adm_gemini_request($prompt,null,null,adm_social_image_autopilot_creative_schema(),null,'social_image_creative');
    if(!empty($r['ok'])){
        $data=json_decode((string)($r['detail']??''),true);
        if(is_array($data)&&trim((string)($data['headline']??''))!==''){
            return [
                'headline'=>mb_strimwidth(trim((string)$data['headline']),0,72,'…'),
                'visual_concept'=>trim((string)($data['visual_concept']??'')),
                'caption_brief'=>trim((string)($data['caption_brief']??'')),
                'cta'=>mb_strimwidth(trim((string)($data['cta']??$cta)),0,80,'…'),
                'model'=>(string)($r['model']??''),
                'fallback'=>false,
            ];
        }
    }

    return [
        'headline'=>mb_strimwidth($name.' no digital',0,72,'…'),
        'visual_concept'=>"Cena editorial premium e realista representando {$name} no contexto de crescimento digital, com ambiente brasileiro contemporâneo, foco em decisão de negócio e presença digital profissional.",
        'caption_brief'=>$objective!==''?$objective:'Mostrar como uma presença digital profissional apoia decisões e geração de oportunidades.',
        'cta'=>$cta!==''?$cta:'Fale com a Cotativa.',
        'model'=>'fallback_local',
        'fallback'=>true,
    ];
}

function adm_social_image_autopilot_visual_prompt(array $source,array $creative): string
{
    $name=trim((string)($source['name']??$source['title']??'empresa'));
    $category=trim((string)($source['category']??'negócios digitais'));
    $concept=trim((string)($creative['visual_concept']??''));
    return "Create a premium vertical 4:5 advertising editorial image for a Brazilian business audience. ".
        "Business context: {$name}. Category: {$category}. Creative concept: {$concept}. ".
        "Art direction: high-end Brazilian magazine campaign, cinematic but believable, refined contemporary materials, sophisticated depth, polished natural light, one unmistakable focal point and sector-specific visual cues. ".
        "The image must tell a concrete business story at first glance; avoid empty decor-only rooms and generic stock-photo staging. ".
        "Keep the main subject in the upper and middle zones and preserve intentional clean negative space in the lower third for a branded typography layer. ".
        "The scene must feel specific to the business context and premium enough for an agency campaign. ".
        "Feed diversity rule: create a visibly different composition, camera angle, dominant subject and environment from common recent agency posts. ".
        "Do not default to a giant map pin over a storefront, a laptop dominated by a chat/WhatsApp-style screen, a hand holding a phone, or a generic analytics dashboard unless that exact motif is indispensable to the source topic. ".
        "Prefer concrete sector-specific scenes and alternate between people-led, environment-led, object-led and process-led visual storytelling. ".
        "TYPOGRAPHY LOCK: the generated base image must contain ZERO text. No alphabetic characters from any language, no numbers, no pseudo-text, no gibberish, no signage, no captions, no labels, no readable buttons, no menus, no fake UI copy and no invented brand marks. ".
        "Any screen must use unlabeled abstract shapes only; any storefront sign, paper, package, badge or wall plaque must be blank and unbranded. ".
        "Cotativa will add all real Portuguese typography later in a deterministic code layer. ".
        "Strict exclusions: no words, no letters, no logos, no readable UI, no fake brands, no watermark, no cyberpunk, no hacker terminal, no generic smiling team, no plastic skin, no text artifacts, no retro/pixel aesthetic.";
}

function adm_social_image_autopilot_typography_gate_daily_count(): int
{
    try{
        return (int)adm_db()->query("SELECT COUNT(*) FROM audit_logs
            WHERE action='social_typography_gate' AND created_at>=CURDATE()")->fetchColumn();
    }catch(Throwable){return 0;}
}

function adm_social_image_autopilot_typography_gate_schema(): array
{
    return [
        'type'=>'object',
        'properties'=>[
            'has_text_artifacts'=>['type'=>'boolean'],
            'has_readable_text'=>['type'=>'boolean'],
            'has_pseudo_text'=>['type'=>'boolean'],
            'has_numbers'=>['type'=>'boolean'],
            'has_logo_or_brand_mark'=>['type'=>'boolean'],
            'artifact_locations'=>['type'=>'array','items'=>['type'=>'string']],
            'confidence'=>['type'=>'integer'],
            'reason'=>['type'=>'string'],
        ],
        'required'=>[
            'has_text_artifacts','has_readable_text','has_pseudo_text','has_numbers',
            'has_logo_or_brand_mark','artifact_locations','confidence','reason'
        ],
    ];
}

function adm_social_image_autopilot_typography_gate(string $bytes,string $context='social'): array
{
    $cap=max(1,min(50,(int)adm_setting('social_typography_gate_daily_cap',18)));
    $used=adm_social_image_autopilot_typography_gate_daily_count();
    if($used>=$cap){
        return [
            'ok'=>false,'passed'=>false,'deferred'=>true,'quota'=>true,'code'=>429,
            'message'=>'Typography Lock aguardando cota FREE do verificador visual ('.$used.'/'.$cap.').'
        ];
    }

    if(!function_exists('adm_ai_router_candidates')||!function_exists('adm_gemini_model')){
        require_once __DIR__.'/gemini.php';
    }
    $int=adm_integration('gemini');
    $key=trim((string)($int['secret']??''));
    if($key===''){
        return ['ok'=>false,'passed'=>false,'deferred'=>true,'quota'=>true,'code'=>429,'message'=>'Typography Lock aguardando Gemini FREE conectado.'];
    }

    $mime='image/jpeg';
    if(function_exists('getimagesizefromstring')){
        $info=@getimagesizefromstring($bytes);
        $detected=is_array($info)?trim((string)($info['mime']??'')):'';
        if(in_array($detected,['image/jpeg','image/png','image/webp'],true)) $mime=$detected;
    }

    $candidates=function_exists('adm_ai_router_candidates')
        ?adm_ai_router_candidates('image_semantic_gate',null,$int)
        :[adm_gemini_model($int)];
    $candidates=array_slice(array_values(array_unique(array_filter(array_map('strval',$candidates)))),0,2);
    if(!$candidates){
        return ['ok'=>false,'passed'=>false,'deferred'=>true,'quota'=>false,'code'=>503,'message'=>'Typography Lock aguardando modelo visual FREE disponível.'];
    }

    $prompt="Você é o Typography Lock da Cotativa. Analise APENAS a imagem-base antes da tipografia oficial ser aplicada. ".
        "A imagem deve conter ZERO texto gerado pela IA. Marque has_text_artifacts=true se existir qualquer letra, palavra, pseudo-palavra, gibberish, número, etiqueta, placa, legenda, nome de loja, texto em tela, botão legível, documento escrito, marca inventada ou símbolo que imite tipografia. ".
        "Mesmo texto pequeno, parcialmente cortado, borrado ou sem sentido deve reprovar. ".
        "Não reprove ícones puramente gráficos sem letras/números. ".
        "has_logo_or_brand_mark deve ser true para logotipo/marca inventada ou não autorizada visível na cena-base. ".
        "confidence deve ir de 0 a 100. Contexto: ".$context.".";

    $last=null;
    foreach($candidates as $index=>$model){
        $payload=[
            'model'=>$model,
            'input'=>[
                ['type'=>'text','text'=>$prompt],
                ['type'=>'image','data'=>base64_encode($bytes),'mime_type'=>$mime],
            ],
            'store'=>false,
            'response_format'=>[
                'type'=>'text',
                'mime_type'=>'application/json',
                'schema'=>adm_social_image_autopilot_typography_gate_schema(),
            ],
        ];
        $encoded=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if($encoded===false) continue;

        $started=microtime(true);
        $ch=curl_init('https://generativelanguage.googleapis.com/v1beta/interactions');
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_POST=>true,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-goog-api-key: '.$key],
            CURLOPT_POSTFIELDS=>$encoded,
            CURLOPT_CONNECTTIMEOUT=>12,
            CURLOPT_TIMEOUT=>55,
        ]);
        $body=curl_exec($ch);$err=(string)curl_error($ch);
        $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
        curl_close($ch);
        $latency=(int)round((microtime(true)-$started)*1000);

        if($body===false){
            $last=['ok'=>false,'code'=>0,'message'=>'Falha de rede no Typography Lock: '.$err,'model'=>$model,'latency_ms'=>$latency];
            continue;
        }
        $json=json_decode((string)$body,true);
        if(!is_array($json)) $json=[];
        if($code<200||$code>=300){
            $last=['ok'=>false,'code'=>$code,'message'=>'Typography Lock: '.(string)($json['error']['message']??('HTTP '.$code)),'model'=>$model,'latency_ms'=>$latency];
            $fallback=function_exists('adm_ai_router_should_fallback')?adm_ai_router_should_fallback($last):($code===429||$code>=500);
            if($fallback) continue;
            break;
        }

        $text=function_exists('adm_gemini_extract_text')?adm_gemini_extract_text($json):trim((string)($json['output_text']??''));
        $data=json_decode($text,true);
        if(!is_array($data)){
            $last=['ok'=>false,'code'=>$code,'message'=>'Typography Lock retornou JSON inválido.','model'=>$model,'latency_ms'=>$latency];
            continue;
        }

        $hasText=!empty($data['has_text_artifacts'])
            ||!empty($data['has_readable_text'])
            ||!empty($data['has_pseudo_text'])
            ||!empty($data['has_numbers'])
            ||!empty($data['has_logo_or_brand_mark']);
        $confidence=max(0,min(100,(int)($data['confidence']??0)));
        $passed=!$hasText && $confidence>=70;

        if(function_exists('adm_ai_router_record')){
            adm_ai_router_record($model,'image_semantic_gate','success',$code,'',$index>0,0,$latency,'');
        }
        adm_audit('social_typography_gate','social_image',$context,[
            'passed'=>$passed,
            'has_text_artifacts'=>(bool)($data['has_text_artifacts']??false),
            'has_readable_text'=>(bool)($data['has_readable_text']??false),
            'has_pseudo_text'=>(bool)($data['has_pseudo_text']??false),
            'has_numbers'=>(bool)($data['has_numbers']??false),
            'has_logo_or_brand_mark'=>(bool)($data['has_logo_or_brand_mark']??false),
            'artifact_locations'=>(array)($data['artifact_locations']??[]),
            'confidence'=>$confidence,
            'reason'=>(string)($data['reason']??''),
            'model'=>$model,
        ]);

        return [
            'ok'=>true,'passed'=>$passed,'code'=>$code,'model'=>$model,
            'confidence'=>$confidence,
            'has_text_artifacts'=>$hasText,
            'artifact_locations'=>array_values(array_filter(array_map('strval',(array)($data['artifact_locations']??[])))),
            'reason'=>trim((string)($data['reason']??'')),
            'message'=>$passed?'Typography Lock aprovado.':'Typography Lock reprovou texto/artefato gerado pela IA.',
        ];
    }

    $msg=(string)($last['message']??'Typography Lock temporariamente indisponível.');
    $code=(int)($last['code']??0);
    $quota=$code===429||preg_match('/quota|cota|rate limit|resource[_ ]?exhausted/iu',$msg)===1;
    return [
        'ok'=>false,'passed'=>false,'deferred'=>true,'quota'=>$quota,'code'=>$code,
        'message'=>$quota?'Typography Lock em quota/cooldown FREE: '.$msg:$msg,
    ];
}

function adm_social_image_autopilot_premium_contract(): array
{
    $regular=function_exists('adm_radar_social_font')?adm_radar_social_font(false):'';
    $bold=function_exists('adm_radar_social_font')?adm_radar_social_font(true):'';
    $logo=COTATIVA_ROOT.'/assets/img/logo-cotativa-horizontal-claro.png';
    if(!is_file($logo)) $logo=COTATIVA_ROOT.'/assets/img/logo-cotativa-claro.png';

    $ok=function_exists('imagettftext')
        && function_exists('imagettfbbox')
        && function_exists('imagecreatefrompng')
        && $regular!=='' && is_readable($regular)
        && $bold!=='' && is_readable($bold)
        && is_file($logo) && is_readable($logo);

    return [
        'ok'=>$ok,
        'font_regular'=>$regular,
        'font_bold'=>$bold,
        'font_family'=>'Montserrat',
        'logo'=>$logo,
        'template_version'=>'cotativa-social-premium-v3-typography-lock',
    ];
}

function adm_social_image_autopilot_text_width(string $text,string $font,int $size): int
{
    $box=@imagettfbbox($size,0,$font,$text);
    if(!is_array($box)) return mb_strlen($text)*max(8,(int)round($size*.55));
    return (int)max(abs($box[2]-$box[0]),abs($box[4]-$box[6]));
}

function adm_social_image_autopilot_wrap_pixels(string $text,string $font,int $size,int $maxWidth,int $maxLines=0): array
{
    $words=preg_split('/\s+/u',trim($text))?:[];
    $lines=[];$line='';$consumed=0;$total=count($words);
    foreach($words as $word){
        $test=trim($line.' '.$word);
        if($line!=='' && adm_social_image_autopilot_text_width($test,$font,$size)>$maxWidth){
            $lines[]=$line;$line=$word;
            if($maxLines>0 && count($lines)>=$maxLines){break;}
        }else{
            $line=$test;
        }
        $consumed++;
    }
    if($line!=='' && ($maxLines<=0 || count($lines)<$maxLines)) $lines[]=$line;

    if($maxLines>0 && count($lines)>$maxLines) $lines=array_slice($lines,0,$maxLines);
    if($maxLines>0 && $consumed<$total && $lines){
        $last=count($lines)-1;
        $base=rtrim($lines[$last]," .…");
        while($base!=='' && adm_social_image_autopilot_text_width($base.'…',$font,$size)>$maxWidth){
            $base=mb_substr($base,0,-1);
        }
        $lines[$last]=rtrim($base).'…';
    }
    return $lines;
}

function adm_social_image_autopilot_fit_headline(string $headline,string $font,int $maxWidth): array
{
    for($size=58;$size>=38;$size-=2){
        $lines=adm_social_image_autopilot_wrap_pixels($headline,$font,$size,$maxWidth,0);
        if(count($lines)<=3) return ['size'=>$size,'lines'=>$lines];
    }
    return [
        'size'=>38,
        'lines'=>adm_social_image_autopilot_wrap_pixels($headline,$font,38,$maxWidth,3),
    ];
}

function adm_social_image_autopilot_draw_lines($im,array $lines,string $font,int $size,int $x,int $top,int $color,int $gap=14): int
{
    $y=$top+$size;
    foreach($lines as $line){
        @imagettftext($im,$size,0,$x,$y,$color,$font,$line);
        $y+=$size+$gap;
    }
    return $y-$gap;
}

function adm_social_image_autopilot_place_logo($im,string $logoPath,int $x,int $y,int $maxW=250,int $maxH=62): bool
{
    $logo=@imagecreatefrompng($logoPath);
    if(!$logo) return false;
    $sw=imagesx($logo);$sh=imagesy($logo);
    if($sw<2||$sh<2){imagedestroy($logo);return false;}
    $scale=min($maxW/$sw,$maxH/$sh,1.0);
    $dw=max(1,(int)round($sw*$scale));$dh=max(1,(int)round($sh*$scale));
    imagealphablending($im,true);
    imagecopyresampled($im,$logo,$x,$y,0,0,$dw,$dh,$sw,$sh);
    imagedestroy($logo);
    return true;
}

function adm_social_image_autopilot_compose(string $bytes,string $headline,string $category,string $cta): string
{
    if(!function_exists('imagecreatefromstring')||!function_exists('imagejpeg')||!function_exists('imagecreatetruecolor')) return $bytes;
    $contract=adm_social_image_autopilot_premium_contract();
    if(empty($contract['ok'])) throw new RuntimeException('Premium Gate: tipografia Montserrat ou logotipo oficial indisponível. A arte não será publicada com fallback pixelado.');

    $src=@imagecreatefromstring($bytes);
    if(!$src) return $bytes;
    $sw=imagesx($src);$sh=imagesy($src);
    if($sw<2||$sh<2){imagedestroy($src);return $bytes;}

    $w=1080;$h=1350;$targetRatio=$w/$h;$srcRatio=$sw/$sh;
    if($srcRatio>$targetRatio){
        $cropH=$sh;$cropW=(int)round($sh*$targetRatio);$sx=(int)(($sw-$cropW)/2);$sy=0;
    }else{
        $cropW=$sw;$cropH=(int)round($sw/$targetRatio);$sx=0;$sy=(int)(($sh-$cropH)/2);
    }
    $im=imagecreatetruecolor($w,$h);
    if(!$im){imagedestroy($src);return $bytes;}
    imagecopyresampled($im,$src,0,0,$sx,$sy,$w,$h,$cropW,$cropH);
    imagedestroy($src);
    imagealphablending($im,true);

    $white=imagecolorallocate($im,249,251,252);
    $muted=imagecolorallocate($im,210,221,228);
    $green=imagecolorallocate($im,103,225,179);
    $navyGlass=imagecolorallocatealpha($im,5,15,24,32);
    $panel=imagecolorallocatealpha($im,5,14,22,24);
    $chip=imagecolorallocatealpha($im,5,15,24,35);

    // Cinematic readability gradient: soft at mid-frame, dense only where typography lives.
    for($y=500;$y<$h;$y+=4){
        $p=max(0,min(1,($y-500)/850));
        $alpha=(int)round(118-(104*pow($p,1.25)));
        $shade=imagecolorallocatealpha($im,3,10,17,max(10,min(120,$alpha)));
        imagefilledrectangle($im,0,$y,$w,min($h,$y+5),$shade);
    }

    if(function_exists('adm_radar_social_rounded_rect')){
        adm_radar_social_rounded_rect($im,58,54,1022,158,30,$navyGlass);
        adm_radar_social_rounded_rect($im,60,630,510,694,22,$chip);
        adm_radar_social_rounded_rect($im,58,1032,1022,1288,32,$panel);
    }

    adm_social_image_autopilot_place_logo($im,(string)$contract['logo'],82,76,258,56);

    $regular=(string)$contract['font_regular'];$bold=(string)$contract['font_bold'];
    $cat=mb_strtoupper(mb_strimwidth(trim($category),0,34,'…'));
    @imagettftext($im,17,0,86,672,$green,$bold,$cat);

    $fit=adm_social_image_autopilot_fit_headline(trim($headline),$bold,936);
    $headlineBottom=adm_social_image_autopilot_draw_lines(
        $im,(array)$fit['lines'],$bold,(int)$fit['size'],72,728,$white,14
    );

    // Small brand accent establishes hierarchy without turning the image into a terminal/card UI.
    imagefilledrectangle($im,72,max(996,$headlineBottom+24),216,max(999,$headlineBottom+28),$green);

    $cta=trim($cta);
    if($cta==='') $cta='Fale com a Cotativa.';
    $ctaLines=adm_social_image_autopilot_wrap_pixels($cta,$regular,20,860,2);
    adm_social_image_autopilot_draw_lines($im,$ctaLines,$regular,20,86,1090,$muted,10);
    @imagettftext($im,17,0,86,1250,$green,$bold,'cotativa.com');

    ob_start();$ok=@imagejpeg($im,null,93);$out=(string)ob_get_clean();
    imagedestroy($im);
    return $ok&&strlen($out)>25000?$out:$bytes;
}

function adm_social_image_autopilot_quality_gate(string $bytes): array
{
    $contract=adm_social_image_autopilot_premium_contract();
    if(empty($contract['ok'])) return ['ok'=>false,'message'=>'Premium Gate indisponível: Montserrat/logotipo oficial não carregados.'];
    if(strlen($bytes)<25000) return ['ok'=>false,'message'=>'arquivo visual muito pequeno'];
    $info=@getimagesizefromstring($bytes);
    if(!$info) return ['ok'=>false,'message'=>'imagem inválida'];
    $w=(int)$info[0];$h=(int)$info[1];
    if($w<1000||$h<1200) return ['ok'=>false,'message'=>'resolução abaixo do padrão social premium'];
    $ratio=$h>0?$w/$h:0;
    if(abs($ratio-0.8)>0.035) return ['ok'=>false,'message'=>'proporção 4:5 inválida'];
    return [
        'ok'=>true,'width'=>$w,'height'=>$h,'bytes'=>strlen($bytes),
        'template_version'=>(string)$contract['template_version'],
        'font_family'=>(string)$contract['font_family'],
        'brand_asset'=>basename((string)$contract['logo']),
        'safe_area'=>'passed',
    ];
}

function adm_social_image_autopilot_save(string $slug,string $bytes): string
{
    $month=date('Y-m');
    $dir=COTATIVA_ROOT.'/assets/img/social-autopilot/'.$month;
    if(!is_dir($dir)&&!@mkdir($dir,0755,true)&&!is_dir($dir)) throw new RuntimeException('Não foi possível criar a pasta do Social Image Autopilot.');
    if(!is_writable($dir)) throw new RuntimeException('Pasta do Social Image Autopilot sem permissão de escrita.');

    $safe=function_exists('adm_radar_slugify')?adm_radar_slugify($slug):trim((string)preg_replace('/[^a-z0-9]+/i','-',strtolower($slug)),'-');
    if($safe==='')$safe='social';
    $name=date('Ymd-His').'-'.$safe.'.jpg';
    $file=$dir.'/'.$name;
    if(@file_put_contents($file,$bytes,LOCK_EX)===false) throw new RuntimeException('Falha ao salvar a arte social.');
    return 'assets/img/social-autopilot/'.$month.'/'.$name;
}

function adm_social_image_autopilot_visual_fingerprint(string $bytes): array
{
    $sha=hash('sha256',$bytes);
    $dhash='';
    if(!function_exists('imagecreatefromstring')||!function_exists('imagecreatetruecolor')||!function_exists('imagecopyresampled')){
        return ['sha256'=>$sha,'dhash'=>''];
    }

    $src=@imagecreatefromstring($bytes);
    if(!$src) return ['sha256'=>$sha,'dhash'=>''];
    $sw=imagesx($src);$sh=imagesy($src);
    if($sw<9||$sh<8){imagedestroy($src);return ['sha256'=>$sha,'dhash'=>''];}

    // Só o topo/mio da peça entra no hash. A tipografia Cotativa vive no rodapé
    // e não deve mascarar a repetição da cena principal.
    $cropH=max(8,(int)round($sh*0.72));
    $small=imagecreatetruecolor(9,8);
    if(!$small){imagedestroy($src);return ['sha256'=>$sha,'dhash'=>''];}
    imagecopyresampled($small,$src,0,0,0,0,9,8,$sw,$cropH);
    imagedestroy($src);

    $bits='';
    for($y=0;$y<8;$y++){
        for($x=0;$x<8;$x++){
            $a=imagecolorat($small,$x,$y);
            $b=imagecolorat($small,$x+1,$y);
            $ar=($a>>16)&255;$ag=($a>>8)&255;$ab=$a&255;
            $br=($b>>16)&255;$bg=($b>>8)&255;$bb=$b&255;
            $ga=(int)round(($ar*299+$ag*587+$ab*114)/1000);
            $gb=(int)round(($br*299+$bg*587+$bb*114)/1000);
            $bits.=$ga>$gb?'1':'0';
        }
    }
    imagedestroy($small);

    for($i=0;$i<64;$i+=4) $dhash.=dechex(bindec(substr($bits,$i,4)));
    return ['sha256'=>$sha,'dhash'=>$dhash];
}

function adm_social_image_autopilot_hash_distance(string $a,string $b): int
{
    $a=strtolower(trim($a));$b=strtolower(trim($b));
    if(strlen($a)!==16||strlen($b)!==16) return 64;
    static $pop=[0,1,1,2,1,2,2,3,1,2,2,3,2,3,3,4];
    $distance=0;
    for($i=0;$i<16;$i++){
        $x=hexdec($a[$i])^hexdec($b[$i]);
        $distance+=$pop[$x]??4;
    }
    return $distance;
}

function adm_social_image_autopilot_post_local_path(array $post): string
{
    $candidates=[];
    $meta=json_decode((string)($post['ai_meta_json']??'{}'),true);
    if(is_array($meta)&&!empty($meta['image_path'])) $candidates[]=(string)$meta['image_path'];

    $mediaUrl=trim((string)($post['media_url']??''));
    if($mediaUrl!==''){
        if(preg_match('#^https?://#i',$mediaUrl)){
            $parts=parse_url($mediaUrl);
            $host=strtolower((string)($parts['host']??''));
            $siteHost=strtolower((string)(parse_url((string)adm_setting('site_url','https://cotativa.com'),PHP_URL_HOST)??'cotativa.com'));
            if($host===$siteHost && !empty($parts['path'])) $candidates[]=(string)$parts['path'];
        }else{
            $candidates[]=$mediaUrl;
        }
    }

    if((string)($post['source_type']??'')==='radar' && trim((string)($post['source_ref']??''))!==''){
        try{
            $st=adm_db()->prepare("SELECT payload_json FROM articles WHERE slug=? LIMIT 1");
            $st->execute([trim((string)$post['source_ref'])]);
            $payload=json_decode((string)($st->fetchColumn()?:''),true);
            if(is_array($payload)){
                foreach(['social_image','ai_cover_image','hero_image','image'] as $key){
                    if(!empty($payload[$key])) $candidates[]=(string)$payload[$key];
                }
            }
        }catch(Throwable){}
    }

    $root=realpath(COTATIVA_ROOT);
    foreach($candidates as $candidate){
        $candidate=trim(str_replace('\\','/',$candidate));
        if($candidate===''||str_contains($candidate,'..')) continue;
        $abs=COTATIVA_ROOT.'/'.ltrim($candidate,'/');
        $real=realpath($abs);
        if(!$real||!is_file($real)||!is_readable($real)||!$root) continue;
        $normalized=str_replace('\\','/',$real);
        $normalizedRoot=rtrim(str_replace('\\','/',$root),'/');
        if($normalized===$normalizedRoot||!str_starts_with($normalized,$normalizedRoot.'/')) continue;
        return $real;
    }
    return '';
}

function adm_social_image_autopilot_recent_visual_match(int $workspaceId,string $bytes,int $ignorePostId=0,int $limit=90,bool $publishedOnly=false): array
{
    $candidate=adm_social_image_autopilot_visual_fingerprint($bytes);
    $threshold=max(0,min(16,(int)adm_setting('social_visual_similarity_threshold',6)));
    $limit=max(20,min(180,$limit));

    try{
        $statusSql=$publishedOnly?" AND status='published'":" AND status NOT IN ('failed')";
        $st=adm_db()->prepare("SELECT id,media_url,source_type,source_ref,ai_meta_json,status,created_at,published_at
            FROM social_posts
            WHERE workspace_id=? AND media_type='image'
              AND created_at>=DATE_SUB(NOW(),INTERVAL 180 DAY)".
              $statusSql."
            ORDER BY COALESCE(published_at,created_at) DESC,id DESC
            LIMIT ".$limit);
        $st->execute([$workspaceId]);
        $rows=$st->fetchAll()?:[];
    }catch(Throwable $e){
        return ['duplicate'=>false,'fingerprint'=>$candidate,'error'=>$e->getMessage()];
    }

    foreach($rows as $post){
        $postId=(int)($post['id']??0);
        if($postId<=0||$postId===$ignorePostId) continue;

        $meta=json_decode((string)($post['ai_meta_json']??'{}'),true);
        if(!is_array($meta)) $meta=[];
        $knownSha=trim((string)($meta['visual_sha256']??''));
        $knownDhash=trim((string)($meta['visual_dhash']??''));

        if($knownSha===''||$knownDhash===''){
            $path=adm_social_image_autopilot_post_local_path($post);
            if($path!==''){
                $oldBytes=@file_get_contents($path);
                if(is_string($oldBytes)&&strlen($oldBytes)>1000){
                    $fp=adm_social_image_autopilot_visual_fingerprint($oldBytes);
                    if($knownSha==='') $knownSha=(string)$fp['sha256'];
                    if($knownDhash==='') $knownDhash=(string)$fp['dhash'];
                    try{
                        $patch=json_encode([
                            'visual_sha256'=>$knownSha,
                            'visual_dhash'=>$knownDhash,
                            'visual_fingerprint_version'=>'dhash-top72-v1',
                        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                        if($patch!==false){
                            adm_db()->prepare("UPDATE social_posts
                                SET ai_meta_json=JSON_MERGE_PATCH(COALESCE(ai_meta_json,'{}'),?),updated_at=updated_at
                                WHERE id=?")->execute([$patch,$postId]);
                        }
                    }catch(Throwable){}
                }
            }
        }

        $exact=$knownSha!==''&&hash_equals($knownSha,(string)$candidate['sha256']);
        $distance=64;
        if($knownDhash!==''&&(string)$candidate['dhash']!==''){
            $distance=adm_social_image_autopilot_hash_distance((string)$candidate['dhash'],$knownDhash);
        }
        if($exact||$distance<=$threshold){
            return [
                'duplicate'=>true,
                'post_id'=>$postId,
                'exact'=>$exact,
                'distance'=>$distance,
                'threshold'=>$threshold,
                'fingerprint'=>$candidate,
            ];
        }
    }

    return ['duplicate'=>false,'fingerprint'=>$candidate,'threshold'=>$threshold];
}

function adm_social_image_autopilot_segment_candidate(int $workspaceId): ?array
{
    try{
        $st=adm_db()->prepare("SELECT s.*,
          (SELECT MAX(p.created_at) FROM social_posts p
            WHERE p.workspace_id=? AND p.source_type='social_image_autopilot' AND p.source_ref=CONCAT('segment:',s.id)) AS last_social_at
          FROM segments s
          WHERE s.indexable=1 AND s.status='publicado'
          HAVING last_social_at IS NULL OR last_social_at<DATE_SUB(NOW(),INTERVAL 120 DAY)
          ORDER BY (last_social_at IS NULL) DESC,
            CASE LOWER(COALESCE(s.priority,'')) WHEN 'alta' THEN 0 WHEN 'high' THEN 0 WHEN 'média' THEN 1 WHEN 'media' THEN 1 ELSE 2 END,
            MOD(s.id+DAYOFYEAR(CURDATE()),997) ASC
          LIMIT 1");
        $st->execute([$workspaceId]);
        $row=$st->fetch();
        return $row?:null;
    }catch(Throwable){return null;}
}

function adm_social_image_autopilot_pending_radar_post(int $workspaceId): ?array
{
    try{
        $st=adm_db()->prepare("SELECT * FROM social_posts
          WHERE workspace_id=?
            AND source_type='radar'
            AND status IN ('draft','review','failed')
            AND media_type='image'
            AND COALESCE(source_ref,'')<>''
            AND JSON_EXTRACT(COALESCE(ai_meta_json,'{}'),'$.social_image_autopilot_processed_at') IS NULL
          ORDER BY id DESC LIMIT 1");
        $st->execute([$workspaceId]);$row=$st->fetch();
        return $row?:null;
    }catch(Throwable){return null;}
}

function adm_social_image_autopilot_new_radar_slug(int $workspaceId): string
{
    try{
        $st=adm_db()->prepare("SELECT a.slug FROM articles a
          WHERE NOT EXISTS (
            SELECT 1 FROM social_posts p
            WHERE p.workspace_id=? AND p.source_type='radar' AND p.source_ref=a.slug
          )
          ORDER BY a.id DESC LIMIT 1");
        $st->execute([$workspaceId]);
        return (string)($st->fetchColumn()?:'');
    }catch(Throwable){return '';}
}

function adm_social_image_autopilot_mark_meta(int $postId,array $meta): void
{
    $json=json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($json===false) return;
    adm_db()->prepare("UPDATE social_posts
      SET ai_meta_json=JSON_MERGE_PATCH(COALESCE(ai_meta_json,'{}'),?),last_error=NULL,updated_at=NOW()
      WHERE id=?")->execute([$json,$postId]);
}

function adm_social_image_autopilot_publish_or_hold(int $workspaceId,int $postId,string $mode): array
{
    $post=adm_social_post($postId);
    if(!$post) throw new RuntimeException('Post social não encontrado após geração.');

    $status=(string)$post['status'];
    if($status==='published') return ['status'=>'published','publish_job_id'=>(int)($post['publish_job_id']??0)];
    if(in_array($status,['approved','scheduled','publishing'],true)) return ['status'=>'publish_queued','publish_job_id'=>(int)($post['publish_job_id']??0)];
    if($mode!=='automatic') return ['status'=>'approval_required','publish_job_id'=>0];

    $metaChannels=function_exists('adm_social_connected_meta_channels')
        ?adm_social_connected_meta_channels($workspaceId):[];
    if(!$metaChannels) return ['status'=>'draft_channels_missing','publish_job_id'=>0];

    $mediaMode=(string)adm_setting('social_autopilot_media_mode','video_first');
    if($mediaMode==='video_first'){
        $videoPriority=adm_social_image_autopilot_video_priority_state($workspaceId);
        if(!empty($videoPriority['active'])){
            adm_social_publication_continuity_mark(
                $workspaceId,'image_held_for_video',
                'Imagem pronta, mas existe Reel em renderização ou MP4 aguardando Meta.',
                ['post_id'=>$postId]+$videoPriority
            );
            return [
                'status'=>'held_for_video',
                'publish_job_id'=>0,
                'sync_status'=>'video_priority',
            ];
        }
    }
    if($mediaMode==='video_first'&&function_exists('adm_social_publication_continuity_state')){
        $continuity=adm_social_publication_continuity_state($workspaceId);
        if(empty($continuity['fallback_allowed'])){
            adm_social_publication_continuity_mark(
                $workspaceId,'image_held_for_video',
                'Imagem premium pronta, mas o vídeo ainda está dentro da janela de prioridade.',
                ['post_id'=>$postId]+$continuity
            );
            return [
                'status'=>'held_for_video',
                'publish_job_id'=>0,
                'sync_status'=>'video_priority',
            ];
        }
    }

    $queued=adm_social_autopilot_queue_publish($workspaceId,$postId,$metaChannels);
    return [
        'status'=>!empty($queued['immediate'])?'publish_now':'publish_queued',
        'publish_job_id'=>(int)$queued['job_id'],
        'quality_score'=>(int)$queued['quality_score'],
        'scheduled_at'=>(string)$queued['scheduled_at'],
        'sync_status'=>(string)($queued['sync_status']??''),
    ];
}

function adm_social_image_autopilot_complete(int $workspaceId,int $postId,string $sourceType,string $sourceRef,array $extra=[]): array
{
    $cfg=adm_social_image_autopilot_config($workspaceId);
    $now=adm_now();

    // Quality/Publish Gates precisam enxergar Typography Lock, fingerprint e premium gate
    // ANTES de qualquer job ser liberado para Meta.
    adm_social_image_autopilot_mark_meta($postId,[
        'social_image_autopilot'=>true,
        'social_image_autopilot_processed_at'=>$now,
        'social_image_autopilot_mode'=>$cfg['mode'],
        'social_image_autopilot_source'=>$sourceType,
        'full_autopilot_sync'=>true,
        'publish_sync_status'=>'pre_publish_validation',
    ]+$extra);

    $publish=adm_social_image_autopilot_publish_or_hold($workspaceId,$postId,(string)$cfg['mode']);

    adm_social_image_autopilot_mark_meta($postId,[
        'publish_sync_status'=>(string)($publish['sync_status']??$publish['status']??''),
    ]);

    adm_set_setting(adm_social_image_autopilot_key($workspaceId,'last_run_at'),$now);
    adm_set_setting(adm_social_image_autopilot_key($workspaceId,'last_status'),(string)$publish['status']);
    adm_set_setting(adm_social_image_autopilot_key($workspaceId,'last_post_id'),$postId,'int');
    adm_set_setting(adm_social_image_autopilot_key($workspaceId,'last_source_type'),$sourceType);

    $meta=[
        'workspace_id'=>$workspaceId,
        'post_id'=>$postId,
        'source_type'=>$sourceType,
        'source_ref'=>$sourceRef,
        'status'=>$publish['status'],
        'publish_job_id'=>(int)($publish['publish_job_id']??0),
        'mode'=>$cfg['mode'],
        'cost_mode'=>'free_only',
    ]+$extra;
    adm_audit('social_image_autopilot_completed','social_post',(string)$postId,$meta);

    return [
        'status'=>(string)$publish['status'],
        'post_id'=>$postId,
        'source_type'=>$sourceType,
        'source_ref'=>$sourceRef,
        'publish_job_id'=>(int)($publish['publish_job_id']??0),
    ]+$extra;
}

function adm_social_image_autopilot_radar_payload(string $slug): ?array
{
    try{
        $st=adm_db()->prepare("SELECT payload_json FROM articles WHERE slug=? LIMIT 1");
        $st->execute([$slug]);$raw=(string)($st->fetchColumn()?:'');
        $article=$raw!==''?json_decode($raw,true):null;
        return is_array($article)?$article:null;
    }catch(Throwable){return null;}
}

function adm_social_image_autopilot_radar_premium_media(string $slug,int $workspaceId=0,int $ignorePostId=0): array
{
    $article=[];
    $bytes='';
    $candidate='';

    for($attempt=1;$attempt<=3;$attempt++){
        $article=adm_social_image_autopilot_radar_payload($slug)??[];
        if(!$article) throw new RuntimeException('Payload Radar indisponível para compor a peça premium.');

        $candidate='';
        foreach(['social_image','ai_cover_image','hero_image','image'] as $key){
            $path=trim((string)($article[$key]??''));
            if($path===''||preg_match('#^https?://#i',$path)) continue;
            $abs=COTATIVA_ROOT.'/'.ltrim($path,'/');
            if(is_file($abs)&&is_readable($abs)){ $candidate=$abs; break; }
        }
        if($candidate==='') throw new RuntimeException('Radar sem imagem local pronta para o Premium Social Gate.');

        $bytes=@file_get_contents($candidate);
        if(!is_string($bytes)||strlen($bytes)<1000) throw new RuntimeException('Imagem Radar não pôde ser lida para composição premium.');

        $semanticValidated=(string)($article['image_semantic_status']??'')==='validated';
        $typography=$semanticValidated
            ?[
                'ok'=>true,'passed'=>true,'model'=>(string)($article['image_semantic_model']??'semantic-gate'),
                'confidence'=>100,'has_text_artifacts'=>false,'artifact_locations'=>[],
                'reason'=>'Semantic Image Gate já validou ausência de artefatos de texto.'
            ]
            :adm_social_image_autopilot_typography_gate($bytes,'radar:'.$slug);

        if(empty($typography['ok'])||!empty($typography['deferred'])){
            throw new RuntimeException((string)($typography['message']??'Typography Lock indisponível. A publicação foi bloqueada.'));
        }

        $duplicate=$workspaceId>0
            ?adm_social_image_autopilot_recent_visual_match($workspaceId,$bytes,$ignorePostId,100)
            :['duplicate'=>false];

        $textRejected=empty($typography['passed'])||!empty($typography['has_text_artifacts']);
        $visualRejected=!empty($duplicate['duplicate']);
        if(!$textRejected&&!$visualRejected) break;

        if($textRejected){
            adm_audit('social_typography_rejected','article',$slug,[
                'workspace_id'=>$workspaceId,
                'attempt'=>$attempt,
                'reason'=>(string)($typography['reason']??'texto/artefato detectado'),
                'artifact_locations'=>(array)($typography['artifact_locations']??[]),
                'confidence'=>(int)($typography['confidence']??0),
                'source'=>'radar',
            ]);
        }
        if($visualRejected){
            adm_audit('social_visual_duplicate_rejected','article',$slug,[
                'workspace_id'=>$workspaceId,
                'duplicate_post_id'=>(int)($duplicate['post_id']??0),
                'distance'=>(int)($duplicate['distance']??64),
                'exact'=>(bool)($duplicate['exact']??false),
                'attempt'=>$attempt,
                'source'=>'radar',
            ]);
        }

        if($attempt>=3){
            $reason=$textRejected
                ?'Typography Lock: a imagem Radar continuou trazendo texto/artefatos após 3 tentativas.'
                :'Visual Diversity Gate: a imagem Radar repetiu uma peça recente após 3 tentativas.';
            throw new RuntimeException($reason.' Publicação bloqueada para proteger o feed.');
        }
        if(!function_exists('adm_radar_image_article')){
            throw new RuntimeException('Gate visual detectou reprovação e o regenerador Radar não está disponível.');
        }

        adm_radar_image_article($slug,true,true);
    }

    $headline=trim((string)($article['social_headline']??$article['title']??'Radar Cotativa'));
    $category=trim((string)($article['category']??'Radar Cotativa'));
    $cta='Leia o conteúdo completo no Radar Cotativa';
    $final=adm_social_image_autopilot_compose($bytes,$headline,$category,$cta);
    $gate=adm_social_image_autopilot_quality_gate($final);
    if(empty($gate['ok'])) throw new RuntimeException('Premium Social Gate Radar: '.(string)($gate['message']??'reprovado'));

    $fingerprint=adm_social_image_autopilot_visual_fingerprint($final);
    $path=adm_social_image_autopilot_save($slug.'-radar',$final);
    return [
        'path'=>$path,'gate'=>$gate,'headline'=>$headline,'category'=>$category,
        'visual_sha256'=>(string)($fingerprint['sha256']??''),
        'visual_dhash'=>(string)($fingerprint['dhash']??''),
        'visual_fingerprint_version'=>'dhash-top72-v1',
        'typography_lock_passed'=>true,
        'typography_lock_model'=>(string)($typography['model']??'semantic-gate'),
        'typography_lock_confidence'=>(int)($typography['confidence']??100),
        'typography_lock_version'=>'no-ai-text-v1',
    ];
}

function adm_social_image_autopilot_run_radar(int $workspaceId): ?array
{
    $post=adm_social_image_autopilot_pending_radar_post($workspaceId);
    if($post){
        $slug=trim((string)$post['source_ref']);
        $provider='';$model='';
        if($slug!==''&&function_exists('adm_radar_image_article')){
            $img=adm_radar_image_article($slug,false);
            $provider=(string)($img['provider']??'');
            $model=(string)($img['model']??'');
        }
        $premium=adm_social_image_autopilot_radar_premium_media($slug,$workspaceId,(int)$post['id']);
        $socialPath=(string)$premium['path'];
        if(function_exists('adm_radar_social_repair_draft')){
            adm_radar_social_repair_draft($slug,(int)$post['id'],adm_radar_social_absolute_url($socialPath));
        }
        return adm_social_image_autopilot_complete($workspaceId,(int)$post['id'],'radar',$slug,[
            'image_provider'=>$provider,
            'image_model'=>$model,
            'image_path'=>$socialPath,
            'visual_sha256'=>(string)($premium['visual_sha256']??''),
            'visual_dhash'=>(string)($premium['visual_dhash']??''),
            'visual_fingerprint_version'=>(string)($premium['visual_fingerprint_version']??'dhash-top72-v1'),
            'typography_lock_passed'=>(bool)($premium['typography_lock_passed']??false),
            'typography_lock_model'=>(string)($premium['typography_lock_model']??''),
            'typography_lock_confidence'=>(int)($premium['typography_lock_confidence']??0),
            'typography_lock_version'=>(string)($premium['typography_lock_version']??'no-ai-text-v1'),
            'premium_ready'=>true,
            'premium_template_version'=>(string)($premium['gate']['template_version']??'cotativa-social-premium-v3-typography-lock'),
            'premium_quality_gate'=>$premium['gate'],
        ]);
    }

    $slug=adm_social_image_autopilot_new_radar_slug($workspaceId);
    if($slug==='') return null;

    $img=adm_radar_image_article($slug,false);
    $dist=adm_radar_social_distribute($slug,false);
    $postId=(int)($dist['post_id']??0);
    if($postId<=0) return null;

    $premium=adm_social_image_autopilot_radar_premium_media($slug,$workspaceId,$postId);
    $socialPath=(string)$premium['path'];
    if(function_exists('adm_radar_social_repair_draft')){
        adm_radar_social_repair_draft($slug,$postId,adm_radar_social_absolute_url($socialPath));
    }

    return adm_social_image_autopilot_complete($workspaceId,$postId,'radar',$slug,[
        'image_provider'=>(string)($img['provider']??''),
        'image_model'=>(string)($img['model']??''),
        'image_path'=>$socialPath,
        'visual_sha256'=>(string)($premium['visual_sha256']??''),
        'visual_dhash'=>(string)($premium['visual_dhash']??''),
        'visual_fingerprint_version'=>(string)($premium['visual_fingerprint_version']??'dhash-top72-v1'),
            'typography_lock_passed'=>(bool)($premium['typography_lock_passed']??false),
            'typography_lock_model'=>(string)($premium['typography_lock_model']??''),
            'typography_lock_confidence'=>(int)($premium['typography_lock_confidence']??0),
            'typography_lock_version'=>(string)($premium['typography_lock_version']??'no-ai-text-v1'),
        'premium_ready'=>true,
        'premium_template_version'=>(string)($premium['gate']['template_version']??'cotativa-social-premium-v3-typography-lock'),
        'premium_quality_gate'=>$premium['gate'],
    ]);
}

function adm_social_image_autopilot_run_segment(int $workspaceId): ?array
{
    $segment=adm_social_image_autopilot_segment_candidate($workspaceId);
    if(!$segment) return null;

    $creative=adm_social_image_autopilot_creative($segment);
    $basePrompt=adm_social_image_autopilot_visual_prompt($segment,$creative);
    $image=[];
    $rawBytes='';
    $duplicateAttempts=0;
    $typographyAttempts=0;
    $typography=[];
    $variations=[
        '',
        ' Diversity retry: change the dominant subject, environment and camera angle completely. Use a different visual storytelling mode than the previous result and avoid repeating the same iconography or composition.',
        ' Diversity retry: radically change the scene language. Prefer an unexpected but realistic sector-specific process or environment, with different perspective, scale, geometry and focal subject. Do not reuse storefront-pin, chat-laptop, phone-in-hand or generic dashboard motifs.',
    ];

    for($attempt=1;$attempt<=3;$attempt++){
        $candidateImage=adm_radar_image_request($basePrompt.$variations[$attempt-1],'4:5','1K');
        if(empty($candidateImage['ok'])){
            throw new RuntimeException((string)($candidateImage['message']??'Falha ao gerar arte social FREE.'));
        }

        $candidateBytes=adm_radar_image_crop_bytes((string)$candidateImage['bytes'],1080,1350,92);
        $typography=adm_social_image_autopilot_typography_gate(
            $candidateBytes,
            'segment:'.(string)($segment['id']??0)
        );
        if(empty($typography['ok'])||!empty($typography['deferred'])){
            throw new RuntimeException((string)($typography['message']??'Typography Lock indisponível. A publicação foi bloqueada.'));
        }

        $duplicate=adm_social_image_autopilot_recent_visual_match($workspaceId,$candidateBytes,0,100);
        $textRejected=empty($typography['passed'])||!empty($typography['has_text_artifacts']);
        $visualRejected=!empty($duplicate['duplicate']);

        if(!$textRejected&&!$visualRejected){
            $image=$candidateImage;
            $rawBytes=$candidateBytes;
            break;
        }

        if($textRejected){
            $typographyAttempts++;
            adm_audit('social_typography_rejected','segment',(string)($segment['id']??0),[
                'workspace_id'=>$workspaceId,
                'attempt'=>$attempt,
                'reason'=>(string)($typography['reason']??'texto/artefato detectado'),
                'artifact_locations'=>(array)($typography['artifact_locations']??[]),
                'confidence'=>(int)($typography['confidence']??0),
                'source'=>'segment',
            ]);
        }
        if($visualRejected){
            $duplicateAttempts++;
            adm_audit('social_visual_duplicate_rejected','segment',(string)($segment['id']??0),[
                'workspace_id'=>$workspaceId,
                'duplicate_post_id'=>(int)($duplicate['post_id']??0),
                'distance'=>(int)($duplicate['distance']??64),
                'exact'=>(bool)($duplicate['exact']??false),
                'attempt'=>$attempt,
                'source'=>'segment',
            ]);
        }
    }

    if(!$image||$rawBytes===''){
        $reason=$typographyAttempts>0
            ?'Typography Lock: as tentativas continuaram trazendo texto/artefatos gerados pela IA.'
            :'Visual Diversity Gate: as tentativas repetiram peças recentes.';
        throw new RuntimeException($reason.' O post foi bloqueado em vez de publicar uma arte ruim.');
    }

    $bytes=adm_social_image_autopilot_compose(
        $rawBytes,
        (string)$creative['headline'],
        (string)($segment['category']??'Marketing digital'),
        (string)$creative['cta']
    );
    $gate=adm_social_image_autopilot_quality_gate($bytes);
    if(empty($gate['ok'])) throw new RuntimeException('Quality Gate social: '.(string)($gate['message']??'reprovado'));

    $fingerprint=adm_social_image_autopilot_visual_fingerprint($bytes);
    $path=adm_social_image_autopilot_save((string)($segment['slug']??('segment-'.$segment['id'])),$bytes);
    $url=adm_radar_social_absolute_url($path);
    $sourceUrl=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/').'/segmentos/'.trim((string)$segment['slug'],'/').'/';

    $brief="Fonte: base de Segmentos Cotativa\n".
        "Segmento: ".(string)$segment['name']."\n".
        "Categoria: ".(string)$segment['category']."\n".
        "Objetivo: ".(string)$segment['objective']."\n".
        "Desafio: ".mb_substr((string)$segment['challenge_copy'],0,800)."\n".
        "Oportunidade: ".mb_substr((string)$segment['opportunity_copy'],0,800)."\n".
        "Estratégia: ".mb_substr((string)$segment['strategy_copy'],0,800)."\n".
        "Headline da arte: ".(string)$creative['headline']."\n".
        "Ângulo da legenda: ".(string)$creative['caption_brief']."\n".
        "CTA: ".(string)$creative['cta']."\n".
        "Link: {$sourceUrl}\n".
        "Use somente essas informações. Não invente números, cases, preços, garantias ou resultados.";

    $postId=adm_social_generate_ai($workspaceId,$brief,'image',$url,['instagram','facebook'],0);
    $sourceRef='segment:'.(int)$segment['id'];
    $meta=[
        'source'=>'social_image_autopilot',
        'source_kind'=>'segment',
        'source_ref'=>$sourceRef,
        'source_url'=>$sourceUrl,
        'image_provider'=>(string)($image['provider']??'free-tier'),
        'image_model'=>(string)($image['model']??''),
        'creative_model'=>(string)($creative['model']??''),
        'creative_fallback'=>(bool)($creative['fallback']??false),
        'image_path'=>$path,
        'visual_sha256'=>(string)($fingerprint['sha256']??''),
        'visual_dhash'=>(string)($fingerprint['dhash']??''),
        'visual_fingerprint_version'=>'dhash-top72-v1',
        'visual_duplicate_retries'=>$duplicateAttempts,
        'typography_lock_passed'=>true,
        'typography_lock_model'=>(string)($typography['model']??''),
        'typography_lock_confidence'=>(int)($typography['confidence']??0),
        'typography_lock_retries'=>$typographyAttempts,
        'typography_lock_version'=>'no-ai-text-v1',
        'quality_gate'=>$gate,
        'cost_mode'=>'free_only',
    ];
    adm_db()->prepare("UPDATE social_posts
      SET source_type='social_image_autopilot',source_ref=?,source_url=?,
          ai_meta_json=JSON_MERGE_PATCH(COALESCE(ai_meta_json,'{}'),?),updated_at=NOW()
      WHERE id=?")
      ->execute([$sourceRef,$sourceUrl,json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$postId]);

    return adm_social_image_autopilot_complete($workspaceId,$postId,'segment',$sourceRef,[
        'image_provider'=>(string)($image['provider']??'free-tier'),
        'image_model'=>(string)($image['model']??''),
        'image_path'=>$path,
        'visual_sha256'=>(string)($fingerprint['sha256']??''),
        'visual_dhash'=>(string)($fingerprint['dhash']??''),
        'visual_fingerprint_version'=>'dhash-top72-v1',
        'visual_duplicate_retries'=>$duplicateAttempts,
        'typography_lock_passed'=>true,
        'typography_lock_model'=>(string)($typography['model']??''),
        'typography_lock_confidence'=>(int)($typography['confidence']??0),
        'typography_lock_retries'=>$typographyAttempts,
        'typography_lock_version'=>'no-ai-text-v1',
        'headline'=>(string)$creative['headline'],
        'premium_ready'=>true,
        'premium_template_version'=>(string)($gate['template_version']??'cotativa-social-premium-v3-typography-lock'),
        'premium_quality_gate'=>$gate,
    ]);
}

function adm_social_image_autopilot_run(int $workspaceId,bool $force=false): array
{
    $cfg=adm_social_image_autopilot_config($workspaceId);
    if(!$force && (!$cfg['enabled']||$cfg['mode']==='paused')) return ['status'=>'paused','workspace_id'=>$workspaceId];
    if(!$force && adm_social_image_autopilot_daily_count($workspaceId)>=$cfg['daily_cap']) return ['status'=>'daily_cap','workspace_id'=>$workspaceId];

    try{
        $order=[];
        if($cfg['source_mode']==='radar') $order=['radar'];
        elseif($cfg['source_mode']==='segments') $order=['segment'];
        elseif($cfg['last_source_type']==='radar') $order=['segment','radar'];
        else $order=['radar','segment'];

        foreach($order as $source){
            $r=$source==='radar'?adm_social_image_autopilot_run_radar($workspaceId):adm_social_image_autopilot_run_segment($workspaceId);
            if(is_array($r)) return $r;
        }

        $now=adm_now();
        adm_set_setting(adm_social_image_autopilot_key($workspaceId,'last_run_at'),$now);
        adm_set_setting(adm_social_image_autopilot_key($workspaceId,'last_status'),'idle_no_source');
        adm_audit('social_image_autopilot_idle','social_workspace',(string)$workspaceId,['workspace_id'=>$workspaceId,'reason'=>'no_source']);
        return ['status'=>'idle_no_source','workspace_id'=>$workspaceId,'source_type'=>'none'];
    }catch(Throwable $e){
        adm_set_setting(adm_social_image_autopilot_key($workspaceId,'last_status'),'failed: '.mb_substr($e->getMessage(),0,300));
        adm_audit('social_image_autopilot_failed','social_workspace',(string)$workspaceId,[
            'workspace_id'=>$workspaceId,
            'error'=>$e->getMessage(),
            'cost_mode'=>'free_only',
        ]);
        throw $e;
    }
}

function adm_social_image_autopilot_stats(int $workspaceId): array
{
    $cfg=adm_social_image_autopilot_config($workspaceId);
    $out=[
        'today'=>adm_social_image_autopilot_daily_count($workspaceId),
        'pending_job'=>adm_social_image_autopilot_existing_job($workspaceId),
        'last_run_at'=>$cfg['last_run_at'],
        'last_status'=>$cfg['last_status'],
        'last_post_id'=>$cfg['last_post_id'],
    ];
    try{
        $st=adm_db()->prepare("SELECT COUNT(*) FROM social_posts WHERE workspace_id=? AND source_type='social_image_autopilot'");
        $st->execute([$workspaceId]);$out['segment_posts']=(int)$st->fetchColumn();
    }catch(Throwable){$out['segment_posts']=0;}
    return $out;
}

function adm_social_image_autopilot_handle_post_action(string $action): bool
{
    if(!str_starts_with($action,'social_image_')) return false;
    $workspaceId=(int)($_POST['workspace_id']??0);
    if($workspaceId<=0||!adm_social_workspace($workspaceId)) throw new RuntimeException('Workspace social inválido.');

    if($action==='social_image_save_autopilot'){
        $mode=(string)($_POST['social_image_mode']??'approval');
        if(!in_array($mode,['automatic','approval','paused'],true))$mode='approval';
        $source=(string)($_POST['social_image_source']??'mixed');
        if(!in_array($source,['mixed','radar','segments'],true))$source='mixed';

        adm_set_setting(adm_social_image_autopilot_key($workspaceId,'enabled'),!empty($_POST['social_image_enabled']),'bool');
        adm_set_setting(adm_social_image_autopilot_key($workspaceId,'mode'),$mode);
        adm_set_setting(adm_social_image_autopilot_key($workspaceId,'source_mode'),$source);
        adm_set_setting(adm_social_image_autopilot_key($workspaceId,'interval_minutes'),max(15,min(10080,(int)($_POST['social_image_interval_minutes']??60))),'int');
        adm_set_setting(adm_social_image_autopilot_key($workspaceId,'daily_cap'),max(1,min(30,(int)($_POST['social_image_daily_cap']??10))),'int');

        adm_audit('social_image_autopilot_settings_saved','social_workspace',(string)$workspaceId,[
            'workspace_id'=>$workspaceId,'mode'=>$mode,'source_mode'=>$source,
            'enabled'=>!empty($_POST['social_image_enabled']),
        ]);
        adm_flash('success','Social Image Autopilot atualizado.');
    }elseif($action==='social_image_run_now'){
        $jobId=adm_social_image_autopilot_queue($workspaceId,true);
        $awake=function_exists('adm_operation_wake_worker')?adm_operation_wake_worker($jobId):false;
        adm_flash('success',$awake?'Social Image Autopilot iniciado agora.':'Social Image Autopilot priorizado; o Worker assumirá no próximo ciclo.');
    }elseif($action==='social_image_pause'){
        adm_set_setting(adm_social_image_autopilot_key($workspaceId,'mode'),'paused');
        adm_set_setting(adm_social_image_autopilot_key($workspaceId,'enabled'),false,'bool');
        adm_audit('social_image_autopilot_paused','social_workspace',(string)$workspaceId,['workspace_id'=>$workspaceId]);
        adm_flash('success','Social Image Autopilot pausado.');
    }else{
        throw new RuntimeException('Ação do Social Image Autopilot não reconhecida.');
    }

    header('Location: '.adm_social_page_url($workspaceId).'#social-image-autopilot');exit;
}

function adm_social_image_autopilot_interval_label(int $minutes): string
{
    if($minutes<60) return $minutes.' min';
    if($minutes%1440===0) return ($minutes/1440).' dia'.($minutes===1440?'':'s');
    if($minutes%60===0) return ($minutes/60).'h';
    return floor($minutes/60).'h '.($minutes%60).'min';
}

function adm_social_image_autopilot_panel(int $workspaceId,?array $ig,?array $fb): void
{
    $cfg=adm_social_image_autopilot_config($workspaceId);
    $stats=adm_social_image_autopilot_stats($workspaceId);
    $active=$cfg['enabled']&&$cfg['mode']!=='paused';
    $ready=$ig&&$fb;
    $modeLabel=['automatic'=>'AUTOMÁTICO','approval'=>'APROVAÇÃO','paused'=>'PAUSADO'][$cfg['mode']]??'APROVAÇÃO';
    $videoOnly=(string)($cfg['media_mode']??'mixed')==='video_only';
    $videoFirst=(string)($cfg['media_mode']??'mixed')==='video_first';
    ?>
    <section class="panel" id="social-image-autopilot">
      <div class="panel-head">
        <div><span class="eyebrow">SOCIAL IMAGE AUTOPILOT · FREE-FIRST</span><h2><?=$videoOnly?'Imagens automáticas pausadas · estratégia Vídeo Only':($videoFirst?'Imagens em fallback · vídeos têm prioridade':'Fábrica automática de imagens para Instagram + Facebook')?></h2></div>
        <span class="pill <?=$active?'on':'pending'?>"><?=$active?$modeLabel:'PAUSADO'?></span>
      </div>

      <p class="muted"><?php if($videoOnly):?><strong>Vídeo Only ativo:</strong> o Full Autopilot não cria nem publica cards estáticos automaticamente.<?php elseif($videoFirst):?><strong>Vídeo First ativo:</strong> enquanto houver Reel sendo criado ou MP4 pronto aguardando Instagram/Facebook, o motor de imagens fica em espera. Cards entram somente como fallback de continuidade.<?php else:?>Radar / Segmentos → conceito criativo → imagem 4:5 → composição Premium Social v2 com logotipo oficial, Montserrat, safe area e hierarquia editorial → Quality Gate → legenda adaptada → Instagram + Facebook. O Worker só libera publicação quando a peça final está pronta.<?php endif;?></p>

      <div class="social-kpis">
        <article><span>Hoje</span><strong><?=(int)$stats['today']?> / <?=(int)$cfg['daily_cap']?></strong><small>posts processados pelo autopilot</small></article>
        <article><span>Cadência</span><strong><?=adm_e(adm_social_image_autopilot_interval_label((int)$cfg['interval_minutes']))?></strong><small>mínimo entre novas peças</small></article>
        <article class="<?=$ready?'good':'warn'?>"><span>Destino Meta</span><strong><?=$ready?'IG + FB':'PENDENTE'?></strong><small><?=$ready?'ambos selecionados':'selecione Instagram e Facebook'?></small></article>
        <article><span>Último post</span><strong><?=$stats['last_post_id']?'#'.(int)$stats['last_post_id']:'—'?></strong><small><?=adm_e((string)$stats['last_status'])?></small></article>
      </div>

      <form method="post" class="social-ai-form">
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
        <input type="hidden" name="action" value="social_image_save_autopilot">
        <input type="hidden" name="workspace_id" value="<?=$workspaceId?>">
        <div class="social-form-grid three">
          <label><span>Modo</span><select name="social_image_mode">
            <option value="automatic" <?=$cfg['mode']==='automatic'?'selected':''?>>Automático · cria e publica</option>
            <option value="approval" <?=$cfg['mode']==='approval'?'selected':''?>>Aprovação · cria e aguarda</option>
            <option value="paused" <?=$cfg['mode']==='paused'?'selected':''?>>Pausado</option>
          </select></label>
          <label><span>Fonte dos temas</span><select name="social_image_source">
            <option value="mixed" <?=$cfg['source_mode']==='mixed'?'selected':''?>>Mista · Radar + Segmentos</option>
            <option value="radar" <?=$cfg['source_mode']==='radar'?'selected':''?>>Radar Cotativa</option>
            <option value="segments" <?=$cfg['source_mode']==='segments'?'selected':''?>>Segmentos / nichos</option>
          </select></label>
          <label><span>Cadência mínima</span><select name="social_image_interval_minutes">
            <?php foreach([30,45,60,90,120,180,360,720,1440] as $minutes):?><option value="<?=$minutes?>" <?=$cfg['interval_minutes']===$minutes?'selected':''?>><?=adm_e(adm_social_image_autopilot_interval_label($minutes))?></option><?php endforeach;?>
          </select></label>
          <label><span>Limite diário</span><select name="social_image_daily_cap">
            <?php foreach([1,2,3,4,5,6,8,10,15,20,25,30] as $n):?><option value="<?=$n?>" <?=$cfg['daily_cap']===$n?'selected':''?>><?=$n?> peça(s) / dia</option><?php endforeach;?>
          </select></label>
          <label class="toggle-row"><span>Motor automático</span><input type="checkbox" name="social_image_enabled" value="1" <?=$cfg['enabled']?'checked':''?>></label>
        </div>
        <div class="inline-note"><strong>FULL AUTOPILOT · QUALITY FIRST.</strong> Modo Observação Cotativa: até <strong>10 peças/dia</strong>, cadência mínima de <strong>1 h</strong>, Premium Social Gate + Social Quality Gate e espaçamento automático de publicação. A geração continua FREE ONLY; se a cota gratuita acabar, a tarefa espera/reagenda sem upgrade pago.</div>
        <div class="form-actions">
          <button class="btn primary" type="submit">Salvar automação</button>
        </div>
      </form>

      <div class="form-actions">
        <form method="post">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="social_image_run_now">
          <input type="hidden" name="workspace_id" value="<?=$workspaceId?>">
          <button class="btn primary" type="submit">Gerar + processar 1 agora</button>
        </form>
        <?php if($active):?><form method="post">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="social_image_pause">
          <input type="hidden" name="workspace_id" value="<?=$workspaceId?>">
          <button class="btn ghost" type="submit">Pausar motor</button>
        </form><?php endif;?>
        <?php if((int)$stats['pending_job']>0):?><a class="btn ghost" href="<?=adm_e(adm_url('jobs'))?>">Ver job #<?=(int)$stats['pending_job']?></a><?php endif;?>
        <a class="btn ghost" href="<?=adm_e(adm_url('social-media-library',['workspace'=>$workspaceId]))?>">Abrir Biblioteca Social</a>
      </div>
      <?php if($cfg['last_run_at']!==''):?><p class="muted">Última execução: <?=adm_e($cfg['last_run_at'])?> · fonte anterior: <?=adm_e($cfg['last_source_type']?:'—')?>.</p><?php endif;?>
    </section>
    <?php
}
