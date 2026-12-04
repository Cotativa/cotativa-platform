<?php

declare(strict_types=1);

/**
 * Cotativa Worker Watchdog v4.10.51
 *
 * Três lanes independentes:
 * - central: SEO, IA, manutenção e tarefas gerais;
 * - social: publicação Instagram/Facebook/YouTube;
 * - media: render de vídeo/imagem.
 *
 * Cada lane possui heartbeat, lock, cron e wake independentes.
 */

function adm_worker_watchdog_config(): array
{
    return [
        'enabled'=>(bool)adm_setting('worker_watchdog_enabled',true),
        'stale_after_minutes'=>max(5,min(60,(int)adm_setting('worker_watchdog_stale_after_minutes',8))),
        'wake_cooldown_minutes'=>max(2,min(30,(int)adm_setting('worker_watchdog_wake_cooldown_minutes',4))),
        'probe_cooldown_seconds'=>max(20,min(300,(int)adm_setting('worker_watchdog_probe_cooldown_seconds',45))),
        'cron_interval_minutes'=>max(2,min(30,(int)adm_setting('worker_cron_expected_interval_minutes',5))),
        'lane_cron_interval_minutes'=>max(1,min(10,(int)adm_setting('worker_lane_cron_interval_minutes',2))),
        'auto_install_cron'=>(bool)adm_setting('worker_watchdog_auto_install_cron',true),
    ];
}

function adm_worker_watchdog_lane_sql(string $lane): string
{
    return match($lane){
        'social'=>"type='social_publish'",
        'media'=>"type IN ('radar_video_generate','radar_image_generate','social_image_autopilot')",
        default=>"type NOT IN ('social_publish','radar_video_generate','radar_image_generate','social_image_autopilot')",
    };
}

function adm_worker_watchdog_lane_pending(string $lane): int
{
    $lane=in_array($lane,['central','social','media'],true)?$lane:'central';
    try{
        $where=adm_worker_watchdog_lane_sql($lane);
        return (int)adm_db()->query("SELECT COUNT(*) FROM jobs
            WHERE status IN ('pending','retry') AND run_after<=NOW() AND ($where)")->fetchColumn();
    }catch(Throwable){
        return 0;
    }
}

function adm_worker_watchdog_status(string $lane='central'): array
{
    $lane=in_array($lane,['central','social','media'],true)?$lane:'central';
    $cfg=adm_worker_watchdog_config();
    $prefix='worker_lane_'.$lane.'_';
    $lastEpoch=max(
        (int)adm_setting($prefix.'last_success_epoch',0),
        (int)adm_setting($prefix.'last_start_epoch',0)
    );
    $status=(string)adm_setting($prefix.'last_status','unknown');
    $last=(string)adm_setting($prefix.'last_success_at','');
    if($last==='') $last=(string)adm_setting($prefix.'last_start_at','');

    // Compatibilidade com instalações anteriores: central pode usar o último cron_log.
    if($lane==='central' && $lastEpoch<=0){
        try{
            $row=adm_db()->query("SELECT status,message,started_at,finished_at,
                UNIX_TIMESTAMP(COALESCE(finished_at,started_at)) last_epoch
              FROM cron_logs ORDER BY id DESC LIMIT 1")->fetch()?:[];
            $lastEpoch=(int)($row['last_epoch']??0);
            $status=(string)($row['status']??$status);
            $last=(string)($row['finished_at']??$row['started_at']??$last);
        }catch(Throwable){}
    }

    $age=$lastEpoch>0?max(0,(int)floor((time()-$lastEpoch)/60)):null;
    $pending=adm_worker_watchdog_lane_pending($lane);
    $stale=$age===null || $age>$cfg['stale_after_minutes'];
    if($lane!=='central' && $pending===0 && $status!=='worker_failed') $stale=false;
    if($stale) $status='stale';

    return [
        'lane'=>$lane,
        'status'=>$status,
        'last'=>$last,
        'age_minutes'=>$age,
        'pending_due'=>$pending,
        'stale'=>$stale,
        'threshold_minutes'=>$cfg['stale_after_minutes'],
        'last_wake_epoch'=>(int)adm_setting($prefix.'last_wake_epoch',0),
        'last_wake_source'=>(string)adm_setting($prefix.'last_wake_source',''),
        'cron_install_status'=>(string)adm_setting('worker_watchdog_cron_install_status','unknown'),
    ];
}

function adm_worker_watchdog_exec_available(): bool
{
    if(!function_exists('exec')) return false;
    $disabled=array_map('trim',explode(',',(string)ini_get('disable_functions')));
    return !in_array('exec',$disabled,true);
}

function adm_worker_watchdog_php_cli(): string
{
    if(!adm_worker_watchdog_exec_available()) return '';

    $candidates=[
        '/usr/local/bin/ea-php85',
        '/opt/cpanel/ea-php85/root/usr/bin/php',
        '/usr/local/bin/php',
        '/usr/bin/php',
    ];
    foreach(array_values(array_unique($candidates)) as $candidate){
        if(!is_file($candidate) || !is_executable($candidate)) continue;
        $out=[];$code=1;
        @exec(escapeshellarg($candidate).' -v 2>&1',$out,$code);
        if($code===0 && stripos(implode("\n",$out),'PHP ')!==false) return $candidate;
    }
    return '';
}

function adm_worker_watchdog_install_host_cron(bool $force=false): array
{
    $cfg=adm_worker_watchdog_config();
    if(!$cfg['auto_install_cron']) return ['ok'=>false,'status'=>'disabled'];
    if(!adm_worker_watchdog_exec_available()){
        adm_set_setting('worker_watchdog_cron_install_status','exec_unavailable');
        return ['ok'=>false,'status'=>'exec_unavailable'];
    }

    $now=time();
    $last=(int)adm_setting('worker_watchdog_cron_install_attempt_epoch',0);
    if(!$force && $last>0 && ($now-$last)<86400){
        return [
            'ok'=>(string)adm_setting('worker_watchdog_cron_install_status','')==='installed',
            'status'=>(string)adm_setting('worker_watchdog_cron_install_status','cooldown'),
        ];
    }
    adm_set_setting('worker_watchdog_cron_install_attempt_epoch',$now,'int');

    $php=adm_worker_watchdog_php_cli();
    if($php===''){
        adm_set_setting('worker_watchdog_cron_install_status','php_cli_unavailable');
        return ['ok'=>false,'status'=>'php_cli_unavailable'];
    }

    $which=[];$whichCode=1;
    @exec('command -v crontab 2>/dev/null',$which,$whichCode);
    $crontab=trim((string)($which[0]??''));
    if($whichCode!==0 || $crontab===''){
        adm_set_setting('worker_watchdog_cron_install_status','crontab_unavailable');
        return ['ok'=>false,'status'=>'crontab_unavailable'];
    }

    $existing=[];$readCode=0;
    @exec(escapeshellarg($crontab).' -l 2>/dev/null',$existing,$readCode);
    if(!in_array($readCode,[0,1],true)){
        adm_set_setting('worker_watchdog_cron_install_status','crontab_read_failed');
        return ['ok'=>false,'status'=>'crontab_read_failed'];
    }

    $clean=[];
    foreach($existing as $line){
        $line=(string)$line;
        if(str_contains($line,'COTATIVA_WORKER')) continue;
        if(str_contains($line,'/cron/worker.php')) continue;
        $clean[]=$line;
    }

    $centralInterval=(int)$cfg['cron_interval_minutes'];
    $laneInterval=(int)$cfg['lane_cron_interval_minutes'];
    $worker=COTATIVA_ROOT.'/cron/worker.php';
    $base=escapeshellarg($php).' -q '.escapeshellarg($worker);
    $clean[]='*/'.$centralInterval.' * * * * '.$base.' --lane=central >/dev/null 2>&1 # COTATIVA_WORKER_CENTRAL';
    $clean[]='*/'.$laneInterval.' * * * * '.$base.' --lane=social >/dev/null 2>&1 # COTATIVA_WORKER_SOCIAL';
    $clean[]='*/'.$laneInterval.' * * * * '.$base.' --lane=media >/dev/null 2>&1 # COTATIVA_WORKER_MEDIA';

    $tmpDir=COTATIVA_ROOT.'/storage/cron';
    if(!is_dir($tmpDir) && !@mkdir($tmpDir,0755,true) && !is_dir($tmpDir)){
        adm_set_setting('worker_watchdog_cron_install_status','temp_dir_failed');
        return ['ok'=>false,'status'=>'temp_dir_failed'];
    }

    $tmp=$tmpDir.'/cotativa-worker-'.bin2hex(random_bytes(5)).'.txt';
    if(@file_put_contents($tmp,implode("\n",$clean)."\n",LOCK_EX)===false){
        adm_set_setting('worker_watchdog_cron_install_status','temp_write_failed');
        return ['ok'=>false,'status'=>'temp_write_failed'];
    }

    $applyOut=[];$applyCode=1;
    @exec(escapeshellarg($crontab).' '.escapeshellarg($tmp).' 2>&1',$applyOut,$applyCode);
    @unlink($tmp);

    if($applyCode!==0){
        adm_set_setting('worker_watchdog_cron_install_status','install_failed');
        adm_log('WORKER_CRON_AUTO_INSTALL_FAILED',['output'=>mb_substr(implode("\n",$applyOut),0,1000)]);
        return ['ok'=>false,'status'=>'install_failed'];
    }

    adm_set_setting('worker_watchdog_cron_install_status','installed');
    adm_set_setting('worker_watchdog_cron_installed_at',adm_now());
    adm_set_setting('worker_watchdog_cron_command','central '.$centralInterval.'m · social/media '.$laneInterval.'m');
    adm_log('WORKER_CRON_AUTO_INSTALLED',[
        'central_interval_minutes'=>$centralInterval,
        'lane_interval_minutes'=>$laneInterval,
        'php'=>$php
    ]);
    try{adm_audit('worker_cron_auto_installed','system','worker',[
        'central_interval_minutes'=>$centralInterval,'lane_interval_minutes'=>$laneInterval
    ]);}catch(Throwable){}
    return ['ok'=>true,'status'=>'installed','interval_minutes'=>$centralInterval,'lane_interval_minutes'=>$laneInterval];
}

function adm_worker_watchdog_tick(string $source='probe'): array
{
    $cfg=adm_worker_watchdog_config();
    if(!$cfg['enabled']) return ['ok'=>true,'status'=>'disabled','woke'=>false];

    $now=time();
    $lastProbe=(int)adm_setting('worker_watchdog_last_probe_epoch',0);
    if($lastProbe>0 && ($now-$lastProbe)<$cfg['probe_cooldown_seconds']){
        return [
            'ok'=>true,'status'=>'probe_cooldown','woke'=>false,
            'worker'=>adm_worker_watchdog_status('central')
        ];
    }
    adm_set_setting('worker_watchdog_last_probe_epoch',$now,'int');

    $cronStatus=(string)adm_setting('worker_watchdog_cron_install_status','');
    if($cronStatus!=='installed'){
        try{adm_worker_watchdog_install_host_cron(false);}catch(Throwable $e){
            adm_log('WORKER_CRON_AUTO_INSTALL_ERROR',['error'=>$e->getMessage()]);
        }
    }

    $states=[];$wokeAny=false;$wakeFailed=false;
    foreach(['central','social','media'] as $lane){
        $state=adm_worker_watchdog_status($lane);
        $states[$lane]=$state;

        $due=(int)($state['pending_due']??0);
        $age=$state['age_minutes'];
        $needsMaintenance=$lane==='central' && !empty($state['stale']);
        $needsDrain=$due>0 && ($age===null || $age>=2 || !empty($state['stale']));
        if(!$needsMaintenance && !$needsDrain) continue;

        $startEpoch=(int)adm_setting('worker_lane_'.$lane.'_last_start_epoch',0);
        $laneStatus=(string)adm_setting('worker_lane_'.$lane.'_last_status','');
        $recentlyRunning=$laneStatus==='running' && $startEpoch>0 && ($now-$startEpoch)<($cfg['stale_after_minutes']*60);
        if($recentlyRunning) continue;

        $wakeKey='worker_lane_'.$lane.'_last_wake_epoch';
        $lastWake=(int)adm_setting($wakeKey,0);
        if($lastWake>0 && ($now-$lastWake)<($cfg['wake_cooldown_minutes']*60)) continue;

        adm_set_setting($wakeKey,$now,'int');
        adm_set_setting('worker_lane_'.$lane.'_last_wake_source',mb_substr($source,0,50));
        adm_set_setting('worker_lane_'.$lane.'_last_status','waking');
        if($lane==='central'){
            adm_set_setting('worker_watchdog_last_wake_epoch',$now,'int');
            adm_set_setting('worker_watchdog_last_wake_source',mb_substr($source,0,50));
            adm_set_setting('worker_watchdog_last_status','waking');
        }

        $woke=function_exists('adm_operation_wake_worker_lane')
            ?adm_operation_wake_worker_lane($lane,0,true,'watchdog:'.$source)
            :($lane==='central' && function_exists('adm_operation_wake_worker_full')
                ?adm_operation_wake_worker_full('watchdog:'.$source):false);

        adm_set_setting('worker_lane_'.$lane.'_last_status',$woke?'wake_sent':'wake_failed');
        if($lane==='central') adm_set_setting('worker_watchdog_last_status',$woke?'wake_sent':'wake_failed');

        if($woke){
            $wokeAny=true;
            adm_log('WORKER_WATCHDOG_WAKE_SENT',[
                'lane'=>$lane,'source'=>$source,'age_minutes'=>$age,'pending_due'=>$due
            ]);
        }else{
            $wakeFailed=true;
            adm_log('WORKER_WATCHDOG_WAKE_FAILED',[
                'lane'=>$lane,'source'=>$source,'age_minutes'=>$age,'pending_due'=>$due
            ]);
        }
    }

    $central=$states['central']??adm_worker_watchdog_status('central');
    $status=$wakeFailed?'wake_failed':($wokeAny?'wake_sent':(!empty($central['stale'])?'stale':'healthy'));
    return ['ok'=>true,'status'=>$status,'woke'=>$wokeAny,'worker'=>$central,'lanes'=>$states];
}
