<?php

declare(strict_types=1);

/**
 * Overture Places fallback for Cotativa Prospector.
 * Uses the existing GitHub Actions FREE bridge to query the open Overture dataset.
 */

function adm_prospector_overture_config(): array
{
    $deploy=function_exists('adm_deploy_config')?adm_deploy_config():['enabled'=>false,'repo'=>'','branch'=>'main','token'=>''];
    $release=trim((string)adm_setting('prospector_overture_release','2026-09-23.1'));
    // v4.27.10 saved a speculative release path. Keep old installs self-healing
    // and use the currently verified Overture release until STAC auto-discovery lands.
    if($release===''||$release==='2026-10-21.0') $release='2026-09-23.1';

    // Overture runs in a small public worker repo so standard GitHub-hosted
    // runners do not consume the private Cotativa Actions allowance.
    $repo=trim((string)adm_setting('prospector_overture_repo','Cotativa/cotativa-overture-worker'));
    if($repo===''||in_array($repo,['vitapetoncologia/cotativa-admin','Cotativa/cotativa-admin'],true)){
        $repo='Cotativa/cotativa-overture-worker';
    }
    $branch=trim((string)adm_setting('prospector_overture_branch','main'));
    if($branch==='') $branch='main';

    return [
        'enabled'=>(bool)adm_setting('prospector_overture_enabled',true),
        'repo'=>$repo,
        'branch'=>$branch,
        'token'=>(string)($deploy['token']??''),
        'workflow'=>(string)adm_setting('prospector_overture_workflow','prospector-overture.yml'),
        'release'=>$release,
        'min_results'=>max(1,min(20,(int)adm_setting('prospector_overture_min_results',5))),
    ];
}

function adm_prospector_overture_metric_bump(string $metric): void
{
    $metric=preg_replace('/[^a-z_]/','',$metric)??'';
    if(!in_array($metric,['avoided','throttled'],true)) return;
    $today=date('Y-m-d');
    $savedDay=(string)adm_setting('prospector_overture_metric_day','');
    if($savedDay!==$today){
        adm_set_setting('prospector_overture_metric_day',$today);
        adm_set_setting('prospector_overture_avoided_today',0,'int');
        adm_set_setting('prospector_overture_throttled_today',0,'int');
    }
    $key='prospector_overture_'.$metric.'_today';
    adm_set_setting($key,max(0,(int)adm_setting($key,0))+1,'int');
}

function adm_prospector_overture_ready(): bool
{
    $cfg=adm_prospector_overture_config();
    return $cfg['enabled']
        && $cfg['token']!==''
        && preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#',$cfg['repo'])===1
        && function_exists('adm_deploy_http_api')
        && class_exists('ZipArchive');
}

function adm_prospector_overture_circuit(): array
{
    $until=trim((string)adm_setting('prospector_overture_circuit_until',''));
    $reason=trim((string)adm_setting('prospector_overture_circuit_reason',''));
    $paused=false;$seconds=0;
    if($until!==''){
        $ts=strtotime($until);
        if($ts!==false && $ts>time()){
            $seconds=max(1,$ts-time());
            // v4.27.19: legacy circuit breakers could persist for 15-60 minutes.
            // They must not keep Prospector blind after the fast-recovery policy was deployed.
            if($seconds>180){
                adm_set_setting('prospector_overture_circuit_until','');
                adm_set_setting('prospector_overture_circuit_reason','');
                adm_log('PROSPECTOR_OVERTURE_LEGACY_CIRCUIT_CLEARED',[
                    'remaining_seconds'=>$seconds,
                    'reason'=>mb_substr($reason,0,500),
                ]);
                return ['paused'=>false,'until'=>'','seconds'=>0,'reason'=>''];
            }
            $paused=true;
        }
    }
    return ['paused'=>$paused,'until'=>$until,'seconds'=>$seconds,'reason'=>$reason];
}

function adm_prospector_overture_pause(string $reason,int $minutes=3): void
{
    $minutes=max(1,min(15,$minutes));
    adm_set_setting('prospector_overture_circuit_until',date('Y-m-d H:i:s',time()+($minutes*60)));
    adm_set_setting('prospector_overture_circuit_reason',mb_substr(trim($reason),0,1000));
    adm_set_setting('prospector_overture_last_error',mb_substr(trim($reason),0,1900));
}

function adm_prospector_overture_resume(): void
{
    adm_set_setting('prospector_overture_circuit_until','');
    adm_set_setting('prospector_overture_circuit_reason','');
}


function adm_prospector_overture_row_by_request(string $requestId): ?array
{
    if(!adm_table_exists('prospector_remote_searches')) return null;
    $st=adm_db()->prepare('SELECT * FROM prospector_remote_searches WHERE request_id=? LIMIT 1');
    $st->execute([$requestId]);
    $row=$st->fetch();
    return $row?:null;
}

function adm_prospector_overture_dispatch(
    string $cacheKey,
    string $segment,
    string $location,
    int $radiusKm,
    float $lat,
    float $lng,
    array $searchTerms=[]
): array {
    $cfg=adm_prospector_overture_config();
    $cleanTerms=[];$seenTerms=[];
    foreach($searchTerms as $term){
        $term=mb_substr(trim((string)$term),0,190);
        if($term==='') continue;
        $key=function_exists('adm_prospector_normalize')?adm_prospector_normalize($term):mb_strtolower($term,'UTF-8');
        if($key===''||isset($seenTerms[$key])) continue;
        $seenTerms[$key]=true;$cleanTerms[]=$term;
        if(count($cleanTerms)>=14) break;
    }
    if(!$cleanTerms) $cleanTerms=[$segment];
    $termsJson=json_encode($cleanTerms,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'[]';

    $circuit=adm_prospector_overture_circuit();
    if(!empty($circuit['paused'])){
        adm_prospector_overture_metric_bump('throttled');
        $mins=max(1,(int)ceil(((int)$circuit['seconds'])/60));
        return [
            'status'=>'paused',
            'provider'=>'Overture Places',
            'message'=>'Overture em recuperação rápida após falha do GitHub Actions. Nova tentativa em aproximadamente '.$mins.' min.',
            'retry_after_seconds'=>(int)$circuit['seconds'],
            'reason'=>(string)$circuit['reason'],
        ];
    }

    if(!adm_prospector_overture_ready()){
        return ['status'=>'unavailable','message'=>'Overture aguardando GitHub Actions configurado.'];
    }
    if(!adm_table_exists('prospector_remote_searches')){
        return ['status'=>'unavailable','message'=>'Base remota do Prospector ainda nao inicializada.'];
    }

    $st=adm_db()->prepare("SELECT * FROM prospector_remote_searches
        WHERE cache_key=? AND status IN ('queued','running')
          AND created_at>=DATE_SUB(NOW(),INTERVAL 30 MINUTE)
        ORDER BY id DESC LIMIT 1");
    $st->execute([$cacheKey]);
    $existing=$st->fetch();
    if($existing){
        adm_prospector_overture_metric_bump('avoided');
        $requestId=(string)$existing['request_id'];
        // Do not depend exclusively on the browser poll. If GitHub already
        // finished this request, reconcile the artifact immediately.
        try{
            $reconciled=adm_prospector_overture_poll($requestId);
            if((string)($reconciled['status']??'')==='done' && is_array($reconciled['data']??null)){
                return [
                    'status'=>'done',
                    'request_id'=>$requestId,
                    'provider'=>'Overture Places',
                    'message'=>(string)($reconciled['message']??'Busca complementar Overture concluida.'),
                    'data'=>$reconciled['data'],
                ];
            }
            if((string)($reconciled['status']??'')==='failed'){
                return [
                    'status'=>'failed',
                    'request_id'=>$requestId,
                    'provider'=>'Overture Places',
                    'message'=>(string)($reconciled['message']??'Busca Overture falhou.'),
                ];
            }
        }catch(Throwable $e){
            // Keep the request alive; the normal browser polling can retry.
        }
        return [
            'status'=>(string)$existing['status'],
            'request_id'=>$requestId,
            'provider'=>'Overture Places',
            'message'=>'Ampliando a busca na base Overture Places...',
        ];
    }

    $done=adm_db()->prepare("SELECT * FROM prospector_remote_searches
        WHERE cache_key=? AND status='done'
          AND updated_at>=DATE_SUB(NOW(),INTERVAL 6 HOUR)
        ORDER BY id DESC LIMIT 1");
    $done->execute([$cacheKey]);
    if($row=$done->fetch()){
        adm_prospector_overture_metric_bump('avoided');
        $requestId=(string)$row['request_id'];
        try{
            $reconciled=adm_prospector_overture_poll($requestId);
            if((string)($reconciled['status']??'')==='done' && is_array($reconciled['data']??null)){
                return [
                    'status'=>'done',
                    'request_id'=>$requestId,
                    'provider'=>'Overture Places',
                    'message'=>'Busca complementar Overture ja concluida.',
                    'data'=>$reconciled['data'],
                ];
            }
        }catch(Throwable $e){}
        return [
            'status'=>'done',
            'request_id'=>$requestId,
            'provider'=>'Overture Places',
            'message'=>'Busca complementar Overture ja concluida.',
        ];
    }

    $requestId=date('YmdHis').'-'.substr(bin2hex(random_bytes(8)),0,16);
    $sql="INSERT INTO prospector_remote_searches(
            request_id,cache_key,segment,location_text,radius_km,center_lat,center_lng,provider,status,
            requested_at,created_at,updated_at
          ) VALUES(?,?,?,?,?,?,?,'overture','queued',NOW(),NOW(),NOW())";
    adm_db()->prepare($sql)->execute([$requestId,$cacheKey,$segment,$location,$radiusKm,$lat,$lng]);

    $url='https://api.github.com/repos/'.$cfg['repo'].'/actions/workflows/'.rawurlencode($cfg['workflow']).'/dispatches';
    try{
        adm_deploy_http_api('POST',$url,$cfg['token'],[
            'ref'=>$cfg['branch'],
            'inputs'=>[
                'request_id'=>$requestId,
                'segment'=>$segment,
                'search_terms_json'=>$termsJson,
                'lat'=>(string)$lat,
                'lng'=>(string)$lng,
                'radius_km'=>(string)$radiusKm,
                'release'=>$cfg['release'],
            ],
        ]);
        adm_set_setting('prospector_overture_last_dispatch_at',adm_now());
        adm_set_setting('prospector_overture_last_error','');
        adm_audit('prospector_overture_dispatched','prospector_remote_search',$requestId,[
            'segment'=>$segment,'location'=>$location,'radius_km'=>$radiusKm,'release'=>$cfg['release'],'search_terms'=>$cleanTerms,'worker_mode'=>'known_working_v4261'
        ]);
    }catch(Throwable $e){
        $msg=$e->getMessage();
        if(str_contains($msg,'403')||str_contains($msg,'404')){
            $msg.=' · O token do Deploy Center precisa permitir GitHub Actions: Read and write.';
        }
        adm_db()->prepare("UPDATE prospector_remote_searches SET status='failed',error_message=?,updated_at=NOW() WHERE request_id=?")
            ->execute([mb_substr($msg,0,1900),$requestId]);
        adm_set_setting('prospector_overture_last_error',mb_substr($msg,0,1900));
        return ['status'=>'failed','request_id'=>$requestId,'provider'=>'Overture Places','message'=>$msg];
    }

    return [
        'status'=>'queued',
        'request_id'=>$requestId,
        'provider'=>'Overture Places',
        'message'=>'OpenStreetMap trouxe poucos resultados. Ampliando gratuitamente no Overture Places...',
    ];
}

function adm_prospector_overture_find_run(string $requestId): ?array
{
    $cfg=adm_prospector_overture_config();
    $url='https://api.github.com/repos/'.$cfg['repo'].'/actions/workflows/'.rawurlencode($cfg['workflow']).'/runs?event=workflow_dispatch&per_page=30';
    $runs=(array)(adm_deploy_http_api('GET',$url,$cfg['token'])['json']['workflow_runs']??[]);
    foreach($runs as $run){
        if(!is_array($run)) continue;
        $title=(string)($run['display_title']??$run['name']??'');
        if(str_contains($title,$requestId)) return $run;
    }
    return null;
}

function adm_prospector_overture_failure_detail(int $runId): array
{
    $out=['message'=>'','job'=>'','step'=>'','jobs'=>0,'steps'=>0];
    if($runId<=0) return $out;
    $cfg=adm_prospector_overture_config();
    try{
        $url='https://api.github.com/repos/'.$cfg['repo'].'/actions/runs/'.$runId.'/jobs?filter=latest&per_page=20';
        $resp=adm_deploy_http_api('GET',$url,$cfg['token']);
        $jobs=(array)($resp['json']['jobs']??[]);
        $out['jobs']=count($jobs);
        foreach($jobs as $job){
            if(!is_array($job)) continue;
            $jobName=trim((string)($job['name']??''));
            $steps=(array)($job['steps']??[]);
            $out['steps']+=count($steps);
            foreach($steps as $step){
                if(!is_array($step)) continue;
                $conclusion=(string)($step['conclusion']??'');
                if(in_array($conclusion,['failure','cancelled','timed_out','action_required','startup_failure'],true)){
                    $out['job']=$jobName;
                    $out['step']=trim((string)($step['name']??''));
                    $out['message']='Falha em '.($out['step']!==''?'“'.$out['step'].'”':'uma etapa do job')
                        .($jobName!==''?' · job '.$jobName:'').'.';
                    return $out;
                }
            }
            $jobConclusion=(string)($job['conclusion']??'');
            if(in_array($jobConclusion,['failure','cancelled','timed_out','action_required','startup_failure'],true)){
                $out['job']=$jobName;
                $out['message']=$steps
                    ?'O job '.($jobName!==''?'“'.$jobName.'” ':'').'falhou sem indicar uma etapa específica.'
                    :'O GitHub Actions falhou antes de executar etapas do job'.($jobName!==''?' “'.$jobName.'”':'').'; possível indisponibilidade/runner.';
                return $out;
            }
        }
        if(!$jobs){
            $out['message']='O GitHub Actions não retornou jobs/etapas para esse run; possível falha de infraestrutura ou runner.';
        }
    }catch(Throwable $e){
        $out['message']='Não foi possível detalhar o workflow: '.mb_substr($e->getMessage(),0,700);
    }
    return $out;
}

function adm_prospector_overture_result_key(array $company): string
{
    $phone=preg_replace('/D+/','',(string)($company['phone']??''));
    if(strlen((string)$phone)>=8) return 'p:'.$phone;

    $website=trim((string)($company['website']??''));
    if($website!==''){
        $host=strtolower((string)parse_url(preg_match('#^https?://#i',$website)?$website:'https://'.$website,PHP_URL_HOST));
        $host=preg_replace('/^www./','',$host);
        if($host!=='') return 'w:'.$host;
    }

    $name=function_exists('adm_prospector_normalize')
        ?adm_prospector_normalize((string)($company['name']??''))
        :strtolower(trim((string)($company['name']??'')));
    $lat=round((float)($company['lat']??0),3);
    $lng=round((float)($company['lng']??0),3);
    return 'n:'.$name.'|'.$lat.'|'.$lng;
}

function adm_prospector_overture_merge(array $base,array $extra): array
{
    $all=array_merge($base,$extra);
    foreach($all as &$company){
        if(!is_array($company)) continue;
        $company['category']=function_exists('adm_prospector_category_label')
            ?adm_prospector_category_label((string)($company['category']??''))
            :(string)($company['category']??'Empresa local');
        $company['score']=function_exists('adm_prospector_commercial_score')
            ?adm_prospector_commercial_score($company,null)
            :(int)($company['score']??60);
    }
    unset($company);
    $out=function_exists('adm_prospector_dedupe')?adm_prospector_dedupe($all):$all;
    usort($out,static function($a,$b){
        $d=((int)($b['score']??0))<=>((int)($a['score']??0));
        return $d!==0?$d:strcasecmp((string)($a['name']??''),(string)($b['name']??''));
    });
    return array_slice($out,0,max(20,min(500,(int)adm_setting('prospector_max_results',500))));
}

function adm_prospector_overture_cache_complete(array $remote,array $overturePayload): array
{
    $cacheKey=(string)$remote['cache_key'];
    $st=adm_db()->prepare('SELECT * FROM prospector_searches WHERE cache_key=? LIMIT 1');
    $st->execute([$cacheKey]);
    $search=$st->fetch();

    $base=[];
    $payload=[];
    if($search){
        $payload=json_decode((string)$search['payload_json'],true);
        if(!is_array($payload)) $payload=[];
        $base=is_array($payload['results']??null)?$payload['results']:[];
    }

    $extra=is_array($overturePayload['results']??null)?$overturePayload['results']:[];
    foreach($extra as &$company){
        if(!is_array($company)) continue;
        $company['source']='overture';
        $company['source_type']='place';
        $company['category']=function_exists('adm_prospector_category_label')
            ?adm_prospector_category_label((string)($company['category']??''))
            :(string)($company['category']??'Empresa local');
        $company['score']=function_exists('adm_prospector_commercial_score')
            ?adm_prospector_commercial_score($company,null)
            :(function_exists('adm_prospector_initial_score')?adm_prospector_initial_score($company):60);
    }
    unset($company);

    $merged=adm_prospector_overture_merge($base,$extra);
    $payload=array_merge($payload,[
        'segment'=>(string)$remote['segment'],
        'location'=>(string)$remote['location_text'],
        'radius_km'=>(int)$remote['radius_km'],
        'search_terms'=>array_values((array)($overturePayload['search_terms']??($payload['search_terms']??[]))),
        'center'=>[
            'lat'=>(float)$remote['center_lat'],
            'lng'=>(float)$remote['center_lng'],
            'label'=>(string)($payload['center']['label']??$remote['location_text']),
        ],
        'results'=>$merged,
        'count'=>count($merged),
        'cached'=>false,
        'source'=>count($base)>0?'OpenStreetMap + Overture Places':'Overture Places',
        'enrichment'=>[
            'status'=>'done',
            'provider'=>'Overture Places',
            'request_id'=>(string)$remote['request_id'],
            'release'=>(string)($overturePayload['release']??''),
            'added'=>count($extra),
        ],
    ]);

    $json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($json===false) throw new RuntimeException('Nao foi possivel salvar o resultado Overture.');

    if($search){
        adm_db()->prepare('UPDATE prospector_searches SET result_count=?,payload_json=?,fetched_at=NOW(),updated_at=NOW() WHERE id=?')
            ->execute([count($merged),$json,(int)$search['id']]);
        $payload['search_id']=(int)$search['id'];
    }else{
        $sql="INSERT INTO prospector_searches(cache_key,segment,location_text,radius_km,center_lat,center_lng,result_count,payload_json,fetched_at,created_by,created_at,updated_at)
              VALUES(?,?,?,?,?,?,?,?,NOW(),?,NOW(),NOW())";
        adm_db()->prepare($sql)->execute([
            $cacheKey,(string)$remote['segment'],(string)$remote['location_text'],(int)$remote['radius_km'],
            (float)$remote['center_lat'],(float)$remote['center_lng'],count($merged),$json,(int)(adm_user()['id']??0)?:null
        ]);
        $payload['search_id']=(int)adm_db()->lastInsertId();
    }

    return function_exists('adm_prospector_attach_saved')?adm_prospector_attach_saved($payload):$payload;
}

function adm_prospector_overture_poll(string $requestId): array
{
    $requestId=trim($requestId);
    if($requestId===''||!preg_match('/^[0-9]{14}-[a-f0-9]{16}$/',$requestId)) throw new RuntimeException('Busca complementar invalida.');
    $remote=adm_prospector_overture_row_by_request($requestId);
    if(!$remote) throw new RuntimeException('Busca complementar nao encontrada.');

    if((string)$remote['status']==='done'){
        $st=adm_db()->prepare('SELECT payload_json FROM prospector_searches WHERE cache_key=? LIMIT 1');
        $st->execute([(string)$remote['cache_key']]);
        $payload=json_decode((string)($st->fetchColumn()?:'{}'),true);
        return ['status'=>'done','progress'=>100,'phase'=>'Concluído','message'=>'Resultado Overture concluído.','data'=>is_array($payload)?adm_prospector_attach_saved($payload):[]];
    }
    if((string)$remote['status']==='failed'){
        return ['status'=>'failed','progress'=>100,'phase'=>'Falha','message'=>(string)($remote['error_message']??'Busca Overture falhou.')];
    }
    if(!adm_prospector_overture_ready()){
        return ['status'=>'failed','progress'=>100,'phase'=>'Falha','message'=>'GitHub Actions indisponivel para a busca complementar.'];
    }

    $cfg=adm_prospector_overture_config();
    $artifactName='prospector-'.$requestId;
    $artifact=null;

    // Fast path: repository artifact index. This can lag a few seconds after a run completes.
    $artUrl='https://api.github.com/repos/'.$cfg['repo'].'/actions/artifacts?per_page=30&name='.rawurlencode($artifactName);
    try{
        $resp=adm_deploy_http_api('GET',$artUrl,$cfg['token']);
        foreach((array)($resp['json']['artifacts']??[]) as $candidate){
            if(!is_array($candidate)||!empty($candidate['expired'])) continue;
            if((string)($candidate['name']??'')!==$artifactName) continue;
            $artifact=$candidate;
            break;
        }
    }catch(Throwable $e){
        // Continue through the run-specific path below. The worker may already be finished.
    }

    $run=null;
    $runId=0;
    if(!$artifact){
        $run=adm_prospector_overture_find_run($requestId);
        if($run){
            $runId=(int)($run['id']??0);
            $status=(string)($run['status']??'');
            $conclusion=(string)($run['conclusion']??'');
            $remoteStatus=$status==='in_progress'?'running':'queued';
            adm_db()->prepare("UPDATE prospector_remote_searches SET status=?,run_id=?,updated_at=NOW() WHERE request_id=?")
                ->execute([$remoteStatus,$runId,$requestId]);

            if($status==='completed'&&$conclusion!==''&&$conclusion!=='success'){
                $detail=adm_prospector_overture_failure_detail($runId);
                $msg='GitHub Actions concluiu a busca Overture com status '.$conclusion.'.';
                if(trim((string)($detail['message']??''))!=='') $msg.=' '.trim((string)$detail['message']);

                $startupFailure=((int)($detail['steps']??0)===0);
                if($startupFailure){
                    adm_prospector_overture_pause($msg,3);
                    $msg.=' Recuperação rápida ativada; nova tentativa liberada em até 3 min.';
                }

                adm_db()->prepare("UPDATE prospector_remote_searches SET status='failed',error_message=?,updated_at=NOW() WHERE request_id=?")
                    ->execute([mb_substr($msg,0,1900),$requestId]);
                adm_audit('prospector_overture_failed','prospector_remote_search',$requestId,[
                    'run_id'=>$runId,
                    'conclusion'=>$conclusion,
                    'job'=>(string)($detail['job']??''),
                    'step'=>(string)($detail['step']??''),
                    'jobs'=>(int)($detail['jobs']??0),
                    'steps'=>(int)($detail['steps']??0),
                    'startup_failure'=>$startupFailure,
                    'circuit_paused'=>$startupFailure,
                    'message'=>$msg,
                ]);
                return ['status'=>'failed','progress'=>100,'phase'=>'Falha','message'=>$msg,'diagnostic'=>$detail,'circuit_paused'=>$startupFailure];
            }

            // GitHub's repository-wide artifact index can lag behind the completed run.
            // As soon as the workflow succeeds, ask that exact run for its artifacts.
            if($status==='completed'&&$conclusion==='success'&&$runId>0){
                try{
                    $runArtifactsUrl='https://api.github.com/repos/'.$cfg['repo'].'/actions/runs/'.$runId.'/artifacts?per_page=30';
                    $runArtifactsResp=adm_deploy_http_api('GET',$runArtifactsUrl,$cfg['token']);
                    foreach((array)($runArtifactsResp['json']['artifacts']??[]) as $candidate){
                        if(!is_array($candidate)||!empty($candidate['expired'])) continue;
                        if((string)($candidate['name']??'')!==$artifactName) continue;
                        $artifact=$candidate;
                        break;
                    }
                }catch(Throwable $e){
                    // Artifact may still be propagating; next browser poll will retry.
                }
            }
        }
    }

    if(!$artifact){
        $progress=15;
        $phase='Preparando busca';
        $pollStatus='queued';
        $message='Aguardando o worker público do GitHub…';
        if($run){
            $runStatus=(string)($run['status']??'');
            $runConclusion=(string)($run['conclusion']??'');
            if($runStatus==='queued'){
                $progress=30;
                $phase='Aguardando runner';
                $message='Busca na fila do worker público…';
            }elseif($runStatus==='in_progress'){
                $progress=65;
                $phase='Consultando Overture';
                $pollStatus='running';
                $message='Consultando Overture Places…';
            }elseif($runStatus==='completed'&&$runConclusion==='success'){
                $progress=88;
                $phase='Processando resultado';
                $pollStatus='running';
                $message='Busca concluída. Preparando as empresas encontradas…';
            }
        }
        return ['status'=>$pollStatus,'progress'=>$progress,'phase'=>$phase,'message'=>$message];
    }

    $artifactId=(int)($artifact['id']??0);
    $download=(string)($artifact['archive_download_url']??'');
    if($artifactId<=0||$download==='') throw new RuntimeException('Artifact Overture invalido.');

    $bin=adm_deploy_http_api('GET',$download,$cfg['token'],null,true)['body'];
    if(strlen($bin)<100) throw new RuntimeException('Artifact Overture vazio.');

    $dir=COTATIVA_ROOT.'/storage/cache/prospector';
    if(!is_dir($dir)&&!@mkdir($dir,0755,true)&&!is_dir($dir)) throw new RuntimeException('Nao foi possivel preparar cache do Prospector.');
    $zipPath=$dir.'/'.preg_replace('/[^a-z0-9-]/i','-',$requestId).'.zip';
    if(file_put_contents($zipPath,$bin)===false) throw new RuntimeException('Nao foi possivel salvar o retorno Overture.');

    $zip=new ZipArchive();
    if($zip->open($zipPath)!==true){@unlink($zipPath);throw new RuntimeException('Nao foi possivel abrir o retorno Overture.');}
    $idx=$zip->locateName('prospector-results.json',ZipArchive::FL_NODIR);
    if($idx===false){$zip->close();@unlink($zipPath);throw new RuntimeException('Artifact Overture sem resultado JSON.');}
    $raw=$zip->getFromIndex($idx);
    $zip->close();@unlink($zipPath);
    $payload=json_decode((string)$raw,true);
    if(!is_array($payload)||empty($payload['ok'])) throw new RuntimeException('Resultado Overture invalido.');

    $final=adm_prospector_overture_cache_complete($remote,$payload);
    adm_prospector_overture_resume();
    adm_db()->prepare("UPDATE prospector_remote_searches
        SET status='done',artifact_id=?,result_count=?,completed_at=NOW(),updated_at=NOW(),error_message=NULL
        WHERE request_id=?")->execute([$artifactId,(int)($payload['count']??0),$requestId]);

    adm_audit('prospector_overture_completed','prospector_remote_search',$requestId,[
        'artifact_id'=>$artifactId,'results'=>(int)($payload['count']??0),'release'=>(string)($payload['release']??'')
    ]);

    return ['status'=>'done','progress'=>100,'phase'=>'Concluído','message'=>count($final['results']??[]).' empresa(s) encontradas com a busca ampliada.','data'=>$final];
}
