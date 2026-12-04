<?php

declare(strict_types=1);

/**
 * Cotativa Operations Core v4.8.0
 *
 * Shared operational language for every module:
 * waiting -> running -> external processing -> done / retry / failed.
 * No credentials are exposed here; only operational state.
 */

function adm_operation_progress(int $jobId,int $percent,string $stage,string $message=''): void
{
    if($jobId<=0) return;
    $percent=max(0,min(100,$percent));
    $stage=mb_substr(trim($stage),0,120);
    $message=mb_substr(trim($message),0,500);
    try{
        adm_db()->prepare("UPDATE jobs SET progress_percent=?,progress_stage=?,progress_message=?,progress_updated_at=NOW(),updated_at=NOW() WHERE id=?")
            ->execute([$percent,$stage,$message,$jobId]);
    }catch(Throwable $e){
        adm_log('OPERATION_PROGRESS_ERROR',['job_id'=>$jobId,'error'=>$e->getMessage()]);
    }
}

function adm_operation_job(int $jobId): ?array
{
    if($jobId<=0) return null;
    try{
        $st=adm_db()->prepare("SELECT id,type,status,priority,attempts,max_attempts,run_after,locked_at,last_error,
            COALESCE(progress_percent,0) progress_percent,COALESCE(progress_stage,'') progress_stage,
            COALESCE(progress_message,'') progress_message,progress_updated_at,
            COALESCE(assigned_agent_key,'') assigned_agent_key,
            COALESCE(assigned_by_agent_key,'') assigned_by_agent_key,
            assigned_at,completed_at,created_at,updated_at
            FROM jobs WHERE id=? LIMIT 1");
        $st->execute([$jobId]);
        $r=$st->fetch();
        return $r?:null;
    }catch(Throwable){return null;}
}

function adm_operation_label(string $type): string
{
    return match($type){
        'social_publish'=>'Publicação social',
        'social_image_autopilot'=>'Social Image Autopilot',
        'autopilot_page_fix'=>'Correção SEO',
        'autopilot_verify'=>'Verificação SEO',
        'url_inspection'=>'Inspeção Google',
        'search_console_sync'=>'Search Console',
        'gemini_editorial_segment'=>'Editorial com IA',
        'gemini_segment_review'=>'Revisão com IA',
        'gemini_category_dna'=>'DNA de categoria',
        'seo_internal_links_refresh'=>'Links internos',
        'seo_similarity_audit'=>'Similaridade',
        'seo_schema_audit'=>'Schema',
        'seo_local_audit'=>'Auditoria SEO',
        'site_intelligence_scan'=>'Site Intelligence',
        'site_intelligence_local_fallback'=>'Site Intelligence · Cotativa Local',
        'site_intelligence_ai'=>'Site Intelligence · IA',
        'site_intelligence_internal_briefing'=>'Site Intelligence · AI Briefing',
        'system_health'=>'Saúde do sistema',
        'gemini_healthcheck'=>'Saúde da IA',
        default=>ucwords(str_replace('_',' ',$type)),
    };
}

function adm_operation_recent(int $limit=12): array
{
    $limit=max(3,min(30,$limit));
    try{
        $rows=adm_db()->query("SELECT id,type,status,priority,attempts,max_attempts,run_after,locked_at,last_error,
          COALESCE(progress_percent,0) progress_percent,COALESCE(progress_stage,'') progress_stage,
          COALESCE(progress_message,'') progress_message,progress_updated_at,
          COALESCE(assigned_agent_key,'') assigned_agent_key,
          COALESCE(assigned_by_agent_key,'') assigned_by_agent_key,
          assigned_at,completed_at,created_at,updated_at
          FROM jobs
          WHERE status IN ('processing','pending','retry','failed')
             OR updated_at>=DATE_SUB(NOW(),INTERVAL 2 HOUR)
          ORDER BY
            CASE status WHEN 'processing' THEN 0 WHEN 'pending' THEN 1 WHEN 'retry' THEN 2 WHEN 'failed' THEN 3 ELSE 4 END,
            updated_at DESC,id DESC
          LIMIT ".$limit)->fetchAll()?:[];
    }catch(Throwable){return [];}

    $out=[];
    foreach($rows as $r){
        $status=(string)$r['status'];
        $pct=(int)($r['progress_percent']??0);
        if($status==='done')$pct=100;
        elseif($status==='processing'&&$pct<5)$pct=10;
        elseif(in_array($status,['pending','retry'],true)&&$pct<=0)$pct=5;

        $stage=trim((string)($r['progress_stage']??''));
        if($stage===''){
            $stage=match($status){
                'processing'=>'Executando',
                'pending'=>'Aguardando Worker',
                'retry'=>'Nova tentativa agendada',
                'failed'=>'Falhou',
                'done'=>'Concluído',
                default=>ucfirst($status),
            };
        }
        $out[]=[
            'id'=>(int)$r['id'],
            'type'=>(string)$r['type'],
            'label'=>adm_operation_label((string)$r['type']),
            'status'=>$status,
            'percent'=>$pct,
            'stage'=>$stage,
            'message'=>(string)($r['progress_message']??''),
            'last_error'=>(string)($r['last_error']??''),
            'run_after'=>(string)($r['run_after']??''),
            'assigned_agent_key'=>(string)($r['assigned_agent_key']??''),
            'assigned_by_agent_key'=>(string)($r['assigned_by_agent_key']??''),
            'assigned_at'=>(string)($r['assigned_at']??''),
            'completed_at'=>(string)($r['completed_at']??''),
            'updated_at'=>(string)($r['updated_at']??''),
        ];
    }
    return $out;
}

function adm_operation_integrations(): array
{
    $out=[
        'worker'=>['label'=>'Worker','status'=>'unknown','detail'=>'Sem leitura'],
        'meta'=>['label'=>'Meta','status'=>'pending','detail'=>'Não conectado'],
        'youtube'=>['label'=>'YouTube','status'=>'pending','detail'=>'Não conectado'],
        'drive'=>['label'=>'Drive','status'=>'pending','detail'=>'Não configurado'],
    ];

    try{
        $last=adm_db()->query("SELECT status,finished_at,started_at,
          GREATEST(0,TIMESTAMPDIFF(MINUTE,COALESCE(finished_at,started_at),NOW())) age_minutes
          FROM cron_logs ORDER BY id DESC LIMIT 1")->fetch();
        if($last){
            $age=(int)($last['age_minutes']??9999);
            $threshold=max(5,min(60,(int)adm_setting('worker_watchdog_stale_after_minutes',8)));
            $out['worker']=['label'=>'Worker','status'=>$age<=$threshold&&((string)$last['status']==='done')?'ok':($age<=$threshold?'running':'warn'),'detail'=>$age<9999?$age.' min atrás':'Sem execução'];
        }

        if(adm_table_exists('social_connections')){
            foreach(['meta','youtube'] as $provider){
                $st=adm_db()->prepare("SELECT status,last_sync_at,last_error FROM social_connections WHERE provider=? ORDER BY updated_at DESC LIMIT 1");
                $st->execute([$provider]);$r=$st->fetch();
                if($r){
                    $providerStatus=(string)($r['status']??'');
                    $ok=$providerStatus==='connected';
                    $reauth=$provider==='youtube' && $providerStatus==='reauthorize';
                    $out[$provider]=[
                        'label'=>$provider==='meta'?'Meta':'YouTube',
                        'status'=>$ok?'ok':($reauth||$providerStatus==='error'?'error':'pending'),
                        'detail'=>$ok?'Conectado':($reauth?'Reautorização necessária':((string)($r['last_error']??'')!==''?'Atenção necessária':'Não conectado'))
                    ];
                }
            }
        }

        if(adm_table_exists('social_media_sources')){
            $r=adm_db()->query("SELECT enabled,last_sync_at,last_error FROM social_media_sources WHERE source_type='drive' ORDER BY updated_at DESC LIMIT 1")->fetch();
            if($r){
                $enabled=!empty($r['enabled']);$err=trim((string)($r['last_error']??''));
                $out['drive']=[
                    'label'=>'Drive',
                    'status'=>$err!==''?'error':($enabled?'ok':'pending'),
                    'detail'=>$err!==''?'Falha na última sincronização':($enabled?'Automático':'Configurado, Worker desligado')
                ];
            }
        }
    }catch(Throwable $e){
        adm_log('OPERATION_INTEGRATIONS_ERROR',['error'=>$e->getMessage()]);
    }
    return array_values($out);
}

function adm_operation_worker_http_wake(string $url,string $mode='fast'): bool
{
    $parts=parse_url($url);
    if(!is_array($parts)||empty($parts['host'])) return false;
    $scheme=(string)($parts['scheme']??'https');
    $host=(string)$parts['host'];
    $port=(int)($parts['port']??($scheme==='https'?443:80));
    $path=(string)($parts['path']??'/').(!empty($parts['query'])?'?'.$parts['query']:'');
    $target=($scheme==='https'?'ssl://':'').$host;

    try{
        $errno=0;$errstr='';
        $fp=@stream_socket_client($target.':'.$port,$errno,$errstr,1,STREAM_CLIENT_CONNECT);
        if(is_resource($fp)){
            stream_set_blocking($fp,false);
            $req="GET ".$path." HTTP/1.1\r\nHost: ".$host."\r\nConnection: close\r\nUser-Agent: Cotativa-Operations/".COTATIVA_ADMIN_VERSION."\r\n\r\n";
            @fwrite($fp,$req);
            @fclose($fp);
            adm_log('WORKER_WAKE_SENT',['mode'=>$mode,'transport'=>'socket']);
            return true;
        }
    }catch(Throwable){}

    if(function_exists('curl_init')){
        try{
            $ch=curl_init($url);
            curl_setopt_array($ch,[
                CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_CONNECTTIMEOUT_MS=>900,
                CURLOPT_TIMEOUT_MS=>1800,
                CURLOPT_NOSIGNAL=>true,
                CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_HTTPHEADER=>['Accept: text/plain'],
            ]);
            @curl_exec($ch);
            $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
            @curl_close($ch);
            adm_log('WORKER_WAKE_SENT',['mode'=>$mode,'transport'=>'curl','http'=>$code]);
            return $code===0||($code>=200&&$code<500);
        }catch(Throwable){}
    }
    return false;
}

function adm_operation_job_lane(int $jobId): string
{
    if($jobId<=0) return 'central';
    try{
        $st=adm_db()->prepare("SELECT type FROM jobs WHERE id=? LIMIT 1");
        $st->execute([$jobId]);
        $type=(string)($st->fetchColumn()?:'');
        if($type==='social_publish') return 'social';
        if(in_array($type,['radar_video_generate','radar_image_generate','social_image_autopilot'],true)) return 'media';
    }catch(Throwable){}
    return 'central';
}

function adm_operation_wake_worker_lane(string $lane='central',int $jobId=0,bool $full=false,string $source='wake'): bool
{
    $lane=in_array($lane,['central','social','media'],true)?$lane:'central';
    $token=trim((string)adm_setting('cron_token',''));
    $site=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/');
    if($token===''||$site==='') return false;

    $query='token='.rawurlencode($token).'&lane='.rawurlencode($lane);
    if($full){
        $query.='&watchdog=1&source='.rawurlencode(mb_substr($source,0,40));
    }else{
        $query.='&fast=1'.($jobId>0?'&job_id='.$jobId:'');
    }
    return adm_operation_worker_http_wake($site.'/cron/worker.php?'.$query,$full?'full-'.$lane:'fast-'.$lane);
}

function adm_operation_wake_worker(int $jobId=0): bool
{
    return adm_operation_wake_worker_lane(adm_operation_job_lane($jobId),$jobId,false,'job');
}

function adm_operation_wake_worker_full(string $source='watchdog'): bool
{
    return adm_operation_wake_worker_lane('central',0,true,$source);
}

function adm_operation_run_now(int $jobId): bool
{
    if($jobId<=0)return false;
    try{
        $st=adm_db()->prepare("SELECT status,attempts,max_attempts FROM jobs WHERE id=? LIMIT 1");
        $st->execute([$jobId]);$job=$st->fetch();
        if(!$job)return false;
        if(!in_array((string)$job['status'],['pending','retry','failed'],true))return false;
        $attempts=(int)$job['attempts'];
        if((string)$job['status']==='failed' && $attempts>=(int)$job['max_attempts'])$attempts=0;
        $up=adm_db()->prepare("UPDATE jobs SET status='pending',priority=LEAST(priority,5),attempts=?,run_after=NOW(),locked_at=NULL,last_error=NULL,
            progress_percent=5,progress_stage='Aguardando Worker',progress_message='Execução imediata solicitada pelo administrador.',
            progress_updated_at=NOW(),updated_at=NOW()
            WHERE id=?");
        $up->execute([$attempts,$jobId]);
        adm_audit('job_run_now','job',(string)$jobId,['previous_status'=>(string)$job['status']]);
        return adm_operation_wake_worker($jobId);
    }catch(Throwable $e){
        adm_log('OPERATION_RUN_NOW_ERROR',['job_id'=>$jobId,'error'=>$e->getMessage()]);
        return false;
    }
}
