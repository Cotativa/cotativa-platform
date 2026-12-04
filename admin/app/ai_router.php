<?php

declare(strict_types=1);

/**
 * Cotativa Auto-Recovery: deterministic, auditable incident classification.
 * AI/LLM failures must not depend on another AI request to diagnose themselves.
 * This helper suggests only allowlisted actions; it never changes application code.
 */
function adm_ai_recovery_diagnose(string $message,string $jobType=''): array
{
    $m=mb_strtolower(trim($message),'UTF-8');
    if($m==='')return ['key'=>'unknown','action'=>'review','reason'=>'Sem diagnóstico suficiente.'];
    if(preg_match('/(gemini|modelo|model|router).*(high demand|spikes in demand|model is overloaded|temporarily overloaded|currently overloaded)|(?:high demand|spikes in demand|model is overloaded).*(gemini|model|modelo)/iu',$m)){
        return [
            'key'=>'gemini_overloaded',
            'action'=>$jobType==='radar_generate_article'?'retry':'review',
            'reason'=>'Alta demanda temporária no modelo Gemini; preservar o job e respeitar o cooldown.',
        ];
    }
    if(preg_match('/(invalid api key|api key not valid|permission denied|unauthorized|authentication failed|token invalid|credencial inválida|chave inválida)/iu',$m)){
        return ['key'=>'authentication','action'=>'review','reason'=>'Credencial/permissão exige revisão humana; não tentar novamente automaticamente.'];
    }
    if(preg_match('/(resource[_ ]?exhausted|quota exceeded|quota|rate limit|429|limite di[aá]rio|cota gratuita)/iu',$m)){
        return ['key'=>'provider_quota','action'=>'review','reason'=>'Cota/limite do provedor: não reiniciar nem trocar para modo pago automaticamente.'];
    }
    if(preg_match('/(gemini|provider|roteador|router).*(service unavailable|503|502|504|temporarily unavailable)|(?:service unavailable|503|502|504).*(gemini|provider|router)/iu',$m)){
        return [
            'key'=>'gemini_unavailable',
            'action'=>$jobType==='radar_generate_article'?'retry':'review',
            'reason'=>'Indisponibilidade temporária de serviço externo; retry com espera progressiva.',
        ];
    }
    if(preg_match('/(timed out|timeout|connection reset|could not connect|falha de rede)/iu',$m)){
        return [
            'key'=>'network_transient',
            'action'=>$jobType==='radar_generate_article'?'retry':'review',
            'reason'=>'Rede temporariamente indisponível; repetir apenas tarefas idempotentes.',
        ];
    }
    if(preg_match('/(semantic quality gate|radar_quality_gate|typography_lock|meta_instagram_publish_hold|2207051|smtp|spam|blocked|bloqueado)/iu',$m)){
        return ['key'=>'quality_or_policy','action'=>'review','reason'=>'Falha de qualidade, política ou entrega: não liberar automaticamente.'];
    }
    return ['key'=>'unknown','action'=>'review','reason'=>'Falha não classificada: registrar para avaliação antes de agir.'];
}

/** Exponential backoff (5, 10, 20 minutes) with small jitter and a 30-min cap. */
function adm_ai_recovery_retry_seconds(int $attempt): int
{
    $exponent=min(3,max(0,$attempt-1));
    return min(1800,300*(2**$exponent)+random_int(0,45));
}

/**
 * One-time safe rescue of a recently failed Radar article whose Gemini call
 * failed BEFORE article creation. Never requeue quality/policy failures.
 * Existing attempts are preserved and capped at four total.
 */
function adm_ai_recovery_rescue_radar_jobs(): array
{
    if(!(bool)adm_setting('ai_auto_recovery_enabled',true))return ['resumed'=>0,'reason'=>'disabled'];
    try{
        $db=adm_db();
        $active=(int)($db->query("SELECT COUNT(*) FROM jobs
            WHERE type='radar_generate_article' AND status IN ('pending','processing','retry')")->fetchColumn()?:0);
        if($active>0)return ['resumed'=>0,'reason'=>'another_article_job_active'];
        $st=$db->query("SELECT id,attempts,last_error FROM jobs
            WHERE type='radar_generate_article' AND status='failed'
              AND attempts>=1 AND attempts<4
              AND updated_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)
              AND updated_at<=DATE_SUB(NOW(),INTERVAL 5 MINUTE)
              AND (last_error LIKE '%high demand%'
                   OR last_error LIKE '%spikes in demand%'
                   OR last_error LIKE '%model is overloaded%'
                   OR last_error LIKE '%temporarily overloaded%')
            ORDER BY updated_at DESC,id DESC LIMIT 1");
        $row=$st->fetch();
        if(!$row)return ['resumed'=>0,'reason'=>'no_eligible_failure'];
        $id=(int)$row['id'];$attempts=(int)$row['attempts'];
        $diagnosis=adm_ai_recovery_diagnose((string)$row['last_error'],'radar_generate_article');
        if($diagnosis['action']!=='retry')return ['resumed'=>0,'reason'=>'manual_review'];
        $delay=adm_ai_recovery_retry_seconds($attempts+1);
        $q=$db->prepare("UPDATE jobs SET status='retry',max_attempts=GREATEST(max_attempts,4),
            run_after=DATE_ADD(NOW(),INTERVAL ? SECOND),locked_at=NULL,
            progress_stage='IA Auto-Recovery · Gemini alta demanda',
            progress_message='Artigo preservado; retomada automática limitada a quatro tentativas.',
            progress_updated_at=NOW(),updated_at=NOW()
            WHERE id=? AND type='radar_generate_article' AND status='failed' AND attempts<4");
        $q->execute([$delay,$id]);
        if($q->rowCount()<1)return ['resumed'=>0,'reason'=>'already_changed'];
        adm_log('AI_AUTO_RECOVERY_RESCUED_RADAR',[
            'job_id'=>$id,'attempts'=>$attempts,'key'=>$diagnosis['key'],'delay_seconds'=>$delay,
        ]);
        return ['resumed'=>1,'job_id'=>$id,'delay_seconds'=>$delay,'reason'=>$diagnosis['key']];
    }catch(Throwable $e){
        adm_log('AI_AUTO_RECOVERY_RESCUE_ERROR',['error'=>mb_substr($e->getMessage(),0,400)]);
        return ['resumed'=>0,'reason'=>'db_error'];
    }
}

function adm_ai_router_catalog(): array
{
    return [
        'gemini-3.5-flash-lite' => [
            'label'=>'Gemini 3.5 Flash-Lite',
            'role'=>'volume',
            'badge'=>'Volume',
            'description'=>'Alto volume, baixa latência e ótimo custo para geração editorial em escala.',
        ],
        'gemini-3.7-flash' => [
            'label'=>'Gemini 3.7 Flash',
            'role'=>'balanced',
            'badge'=>'Equilíbrio',
            'description'=>'Modelo Flash rápido e forte para tarefas de várias etapas e otimização.',
        ],
        'gemini-3.8-flash' => [
            'label'=>'Gemini 3.8 Flash',
            'role'=>'quality',
            'badge'=>'Qualidade',
            'description'=>'Modelo Flash mais forte da rota para tarefas complexas e otimizações prioritárias.',
        ],
        'gemini-3.5-flash' => [
            'label'=>'Gemini 3.5 Flash',
            'role'=>'fallback',
            'badge'=>'Fallback',
            'description'=>'Flash estável para continuidade quando outro modelo estiver limitado.',
        ],
        'gemini-3.1-flash-lite' => [
            'label'=>'Gemini 3.1 Flash-Lite',
            'role'=>'fallback_lite',
            'badge'=>'Reserva',
            'description'=>'Reserva econômica para tarefas simples e contingência de volume.',
        ],
    ];
}

function adm_ai_router_default_model_config(): array
{
    return [
        'gemini-3.5-flash-lite'=>['enabled'=>true,'daily_limit'=>0],
        'gemini-3.7-flash'=>['enabled'=>true,'daily_limit'=>0],
        'gemini-3.8-flash'=>['enabled'=>true,'daily_limit'=>0],
        'gemini-3.5-flash'=>['enabled'=>true,'daily_limit'=>0],
        'gemini-3.1-flash-lite'=>['enabled'=>true,'daily_limit'=>0],
    ];
}

function adm_ai_router_settings(): array
{
    $catalog=adm_ai_router_catalog();
    $stored=adm_setting('ai_router_models',[]);
    if(!is_array($stored)) $stored=[];
    $defaults=adm_ai_router_default_model_config();
    $models=[];
    foreach($catalog as $id=>$meta){
        $row=is_array($stored[$id]??null)?$stored[$id]:[];
        $models[$id]=[
            'enabled'=>array_key_exists('enabled',$row)?(bool)$row['enabled']:(bool)($defaults[$id]['enabled']??true),
            'daily_limit'=>max(0,(int)($row['daily_limit']??($defaults[$id]['daily_limit']??0))),
        ]+$meta;
    }
    $strategy=(string)adm_setting('ai_router_strategy','automatic');
    if(!in_array($strategy,['automatic','economical','quality'],true)) $strategy='automatic';
    return [
        'enabled'=>(bool)adm_setting('ai_router_enabled',false),
        'strategy'=>$strategy,
        'models'=>$models,
    ];
}

function adm_ai_router_strategy_label(string $strategy): string
{
    return match($strategy){
        'economical'=>'Econômica',
        'quality'=>'Qualidade máxima',
        default=>'Automática',
    };
}

function adm_ai_router_usage_today(): array
{
    try{
        $rows=adm_db()->query("SELECT model,SUM(calls) calls,SUM(successes) successes,SUM(quota_hits) quota_hits,SUM(errors) errors,SUM(fallbacks) fallbacks,MAX(last_used_at) last_used_at
            FROM ai_model_usage WHERE usage_date=CURDATE() GROUP BY model")->fetchAll();
        $out=[];
        foreach($rows as $r)$out[(string)$r['model']]=$r;
        return $out;
    }catch(Throwable){return [];}
}

function adm_ai_router_recent_usage(int $days=7): array
{
    $days=max(1,min(30,$days));
    try{
        $offset=max(0,$days-1);
        return adm_db()->query("SELECT usage_date,model,SUM(calls) calls,SUM(successes) successes,SUM(quota_hits) quota_hits,SUM(errors) errors,SUM(fallbacks) fallbacks
            FROM ai_model_usage WHERE usage_date>=DATE_SUB(CURDATE(),INTERVAL ".$offset." DAY)
            GROUP BY usage_date,model ORDER BY usage_date DESC,model")->fetchAll();
    }catch(Throwable){return [];}
}

function adm_ai_router_states(): array
{
    try{
        $rows=adm_db()->query("SELECT * FROM ai_model_state ORDER BY model")->fetchAll();
        $out=[];foreach($rows as $r)$out[(string)$r['model']]=$r;return $out;
    }catch(Throwable){return [];}
}

function adm_ai_router_task_order(string $taskType,string $strategy): array
{
    if($strategy==='economical'){
        return ['gemini-3.5-flash-lite','gemini-3.1-flash-lite','gemini-3.5-flash','gemini-3.7-flash','gemini-3.8-flash'];
    }
    if($strategy==='quality'){
        return ['gemini-3.8-flash','gemini-3.7-flash','gemini-3.5-flash','gemini-3.5-flash-lite','gemini-3.1-flash-lite'];
    }
    return match($taskType){
        'category_dna'=>['gemini-3.7-flash','gemini-3.5-flash','gemini-3.8-flash','gemini-3.5-flash-lite','gemini-3.1-flash-lite'],
        'seo_optimization'=>['gemini-3.7-flash','gemini-3.8-flash','gemini-3.5-flash','gemini-3.5-flash-lite','gemini-3.1-flash-lite'],
        'complex'=>['gemini-3.8-flash','gemini-3.7-flash','gemini-3.5-flash','gemini-3.5-flash-lite','gemini-3.1-flash-lite'],
        default=>['gemini-3.5-flash-lite','gemini-3.7-flash','gemini-3.5-flash','gemini-3.8-flash','gemini-3.1-flash-lite'],
    };
}

function adm_ai_router_candidates(string $taskType,?string $overrideModel,array $integration): array
{
    if($overrideModel!==null && trim($overrideModel)!=='') return [trim($overrideModel)];

    $settings=adm_ai_router_settings();
    if(!$settings['enabled']) return [adm_gemini_model($integration)];

    $usage=adm_ai_router_usage_today();
    $states=adm_ai_router_states();
    $order=adm_ai_router_task_order($taskType,$settings['strategy']);
    $configured=adm_gemini_model($integration);
    if(!in_array($configured,$order,true)) $order[]=$configured;

    $out=[];
    $now=time();
    foreach($order as $model){
        $cfg=$settings['models'][$model]??['enabled'=>true,'daily_limit'=>0];
        if(empty($cfg['enabled'])) continue;
        $cool=(string)($states[$model]['cooldown_until']??'');
        if($cool!=='' && strtotime($cool)!==false && strtotime($cool)>$now) continue;
        $limit=max(0,(int)($cfg['daily_limit']??0));
        $calls=(int)($usage[$model]['calls']??0);
        if($limit>0 && $calls>=$limit) continue;
        if(!in_array($model,$out,true)) $out[]=$model;
    }
    return $out;
}

function adm_ai_router_retry_seconds(array $result): int
{
    $n=max(0,(int)($result['retry_after_seconds']??0));
    if($n>0) return min(21600,max(30,$n));
    $msg=mb_strtolower((string)($result['message']??''),'UTF-8');
    if(preg_match('/per day|daily|requests per day|rpd|por dia|di[aá]ri/u',$msg)) return max(60,strtotime('tomorrow 00:15')-time());
    return 900;
}

function adm_ai_router_should_fallback(array $result): bool
{
    $code=(int)($result['code']??0);
    $msg=mb_strtolower((string)($result['message']??''),'UTF-8');
    if(preg_match('/high demand|spikes in demand|model is overloaded|temporarily overloaded/u',$msg)) return true;
    if($code===429 || preg_match('/resource[_ ]?exhausted|quota|rate limit|limite de taxa|cota/u',$msg)) return true;
    if($code===404 || $code===408 || $code===409 || $code===425) return true;
    if($code>=500 && $code<=599) return true;
    if($code===0 && preg_match('/timed out|timeout|temporar|connection reset|connection refused|could not connect|falha de rede/u',$msg)) return true;
    return false;
}

function adm_ai_router_classify_failure(array $result): string
{
    $code=(int)($result['code']??0);
    $msg=mb_strtolower((string)($result['message']??''),'UTF-8');
    if($code===429 || preg_match('/resource[_ ]?exhausted|quota|rate limit|cota/u',$msg)) return 'limited';
    if(preg_match('/high demand|spikes in demand|model is overloaded|temporarily overloaded/u',$msg)) return 'degraded';
    if($code===404) return 'unavailable';
    if($code>=500 || $code===408 || ($code===0 && preg_match('/timed out|timeout|temporar|connection reset|connection refused|could not connect|falha de rede/u',$msg))) return 'degraded';
    return 'error';
}

function adm_ai_router_record(string $model,string $taskType,string $status,int $httpCode=0,string $error='',bool $fallback=false,int $retrySeconds=0,int $latencyMs=0,string $interactionId=''): void
{
    try{
        $calls=1;$success=$status==='success'?1:0;$quota=$status==='limited'?1:0;$errors=$success?0:1;$fallbacks=$fallback?1:0;
        $sql="INSERT INTO ai_model_usage(usage_date,model,task_type,calls,successes,quota_hits,errors,fallbacks,last_http_code,last_error,last_used_at,updated_at)
              VALUES(CURDATE(),?,?,?,?,?,?,?,?,?,NOW(),NOW())
              ON DUPLICATE KEY UPDATE calls=calls+1,successes=successes+VALUES(successes),quota_hits=quota_hits+VALUES(quota_hits),
              errors=errors+VALUES(errors),fallbacks=fallbacks+VALUES(fallbacks),last_http_code=VALUES(last_http_code),
              last_error=VALUES(last_error),last_used_at=NOW(),updated_at=NOW()";
        adm_db()->prepare($sql)->execute([$model,$taskType,$calls,$success,$quota,$errors,$fallbacks,$httpCode,$error!==''?mb_substr($error,0,500):null]);

        $cooldown=null;
        if($status==='limited') $cooldown=date('Y-m-d H:i:s',time()+max(60,$retrySeconds?:900));
        elseif($status==='unavailable') $cooldown=date('Y-m-d H:i:s',time()+21600);
        elseif($status==='degraded') $cooldown=date('Y-m-d H:i:s',time()+300);

        $stateSql="INSERT INTO ai_model_state(model,status,cooldown_until,last_http_code,last_error,last_tested_at,last_success_at,updated_at)
                   VALUES(?,?,?,?,?,NOW(),?,NOW())
                   ON DUPLICATE KEY UPDATE status=VALUES(status),cooldown_until=VALUES(cooldown_until),last_http_code=VALUES(last_http_code),
                   last_error=VALUES(last_error),last_tested_at=NOW(),
                   last_success_at=IF(VALUES(status)='available',NOW(),last_success_at),updated_at=NOW()";
        adm_db()->prepare($stateSql)->execute([
            $model,
            $success?'available':$status,
            $success?null:$cooldown,
            $httpCode,
            $error!==''?mb_substr($error,0,1000):null,
            $success?date('Y-m-d H:i:s'):null,
        ]);

        adm_db()->prepare("INSERT INTO ai_model_events(model,task_type,status,http_code,is_fallback,latency_ms,interaction_id,error_message,created_at)
            VALUES(?,?,?,?,?,?,?,?,NOW())")->execute([
                $model,$taskType,$success?'success':$status,$httpCode,$fallback?1:0,
                $latencyMs>0?$latencyMs:null,$interactionId!==''?$interactionId:null,
                $error!==''?mb_substr($error,0,1000):null
            ]);
    }catch(Throwable $e){
        adm_log('AI_ROUTER_USAGE_ERROR',['model'=>$model,'error'=>$e->getMessage()]);
    }
}

function adm_ai_router_clear_cooldown(string $model): void
{
    try{
        adm_db()->prepare("INSERT INTO ai_model_state(model,status,cooldown_until,updated_at) VALUES(?,'unknown',NULL,NOW())
            ON DUPLICATE KEY UPDATE status='unknown',cooldown_until=NULL,last_error=NULL,updated_at=NOW()")->execute([$model]);
    }catch(Throwable){}
}

function adm_ai_router_recent_events(int $limit=50): array
{
    $limit=max(1,min(200,$limit));
    try{
        return adm_db()->query("SELECT * FROM ai_model_events ORDER BY id DESC LIMIT ".$limit)->fetchAll();
    }catch(Throwable){return [];}
}

function adm_ai_router_health_summary(): array
{
    $settings=adm_ai_router_settings();$states=adm_ai_router_states();$usage=adm_ai_router_usage_today();
    $available=0;$limited=0;$enabled=0;
    foreach($settings['models'] as $id=>$cfg){
        if(empty($cfg['enabled'])) continue;$enabled++;
        $status=(string)($states[$id]['status']??'unknown');
        $cool=(string)($states[$id]['cooldown_until']??'');
        if($cool!=='' && strtotime($cool)!==false && strtotime($cool)>time()) $limited++;
        else $available++;
    }
    return ['enabled'=>$enabled,'available'=>$available,'limited'=>$limited,'usage'=>$usage,'states'=>$states,'settings'=>$settings];
}
