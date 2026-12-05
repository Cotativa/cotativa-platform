<?php

declare(strict_types=1);

function adm_prospector_autopilot_next_strategy(): ?array
{
    if(!adm_table_exists('prospector_strategy_niches')||!adm_table_exists('prospector_strategy_regions')) return null;
    $sql="SELECT
        n.id niche_id,n.name niche_name,n.priority niche_priority,
        r.id region_id,r.name region_name,r.location_text,r.radius_km,r.priority region_priority,
        (SELECT MAX(sr.created_at) FROM prospector_search_runs sr
          WHERE sr.niche_id=n.id AND sr.region_id=r.id) last_run_at
      FROM prospector_strategy_niches n
      CROSS JOIN prospector_strategy_regions r
      WHERE n.active=1 AND r.active=1
      ORDER BY
        CASE WHEN last_run_at IS NULL THEN 0 ELSE 1 END ASC,
        last_run_at ASC,
        n.priority ASC,r.priority ASC,
        n.id ASC,r.id ASC
      LIMIT 1";
    try{
        $row=adm_db()->query($sql)->fetch();
        return $row?:null;
    }catch(Throwable $e){
        adm_log('PROSPECTOR_AUTOPILOT_STRATEGY_ERROR',['error'=>$e->getMessage()]);
        return null;
    }
}

function adm_prospector_autopilot_reconcile_remote(int $limit=2): array
{
    if(!adm_table_exists('prospector_remote_searches')) return ['checked'=>0,'completed'=>0,'queued'=>0];
    $limit=max(1,min(5,$limit));
    $checked=0;$completed=0;$queued=0;

    try{
        // Sempre dá prioridade ao resultado mais recente sem abandonar a fila antiga:
        // 1 vaga para o newest e as demais para os oldest ainda pendentes.
        $rows=[];
        $latest=adm_db()->query("SELECT request_id FROM prospector_remote_searches
            WHERE status IN ('queued','running')
            ORDER BY id DESC LIMIT 1")->fetch();
        if($latest) $rows[]=$latest;

        if($limit>1){
            $exclude=is_array($latest)?trim((string)($latest['request_id']??'')):'';
            if($exclude!==''){
                $stOld=adm_db()->prepare("SELECT request_id FROM prospector_remote_searches
                    WHERE status IN ('queued','running') AND request_id<>?
                    ORDER BY id ASC LIMIT ".($limit-1));
                $stOld->execute([$exclude]);
                $rows=array_merge($rows,$stOld->fetchAll()?:[]);
            }else{
                $old=adm_db()->query("SELECT request_id FROM prospector_remote_searches
                    WHERE status IN ('queued','running')
                    ORDER BY id ASC LIMIT ".($limit-1))->fetchAll()?:[];
                $rows=array_merge($rows,$old);
            }
        }

        foreach($rows as $row){
            $requestId=(string)($row['request_id']??'');
            if($requestId==='') continue;
            $checked++;
            try{
                $res=adm_prospector_overture_poll($requestId);
                if((string)($res['status']??'')==='done' && is_array($res['data']??null)){
                    $payload=(array)$res['data'];
                    $runId=0;
                    try{
                        $st=adm_db()->prepare("SELECT id FROM prospector_search_runs
                            WHERE segment=? AND location_text=? AND radius_km=?
                            ORDER BY CASE WHEN status='enriching' THEN 0 ELSE 1 END ASC,id DESC LIMIT 1");
                        $st->execute([
                            (string)($payload['segment']??''),
                            (string)($payload['location']??''),
                            (int)($payload['radius_km']??0)
                        ]);
                        $runId=(int)($st->fetchColumn()?:0);
                    }catch(Throwable){}

                    // O histórico deve refletir o resultado final do Overture, não o zero
                    // registrado enquanto a coleta remota ainda estava em andamento.
                    if($runId>0 && function_exists('adm_prospector_search_run_update')){
                        adm_prospector_search_run_update($runId,$payload);
                    }

                    $p=adm_prospector_autopilot_process_payload($payload,$runId);
                    $queued+=(int)($p['queued']??0);
                    $completed++;
                    adm_log('PROSPECTOR_AUTOPILOT_REMOTE_COMPLETED',[
                        'request_id'=>$requestId,
                        'search_run_id'=>$runId,
                        'results'=>(int)($payload['count']??count((array)($payload['results']??[]))),
                        'saved'=>(int)($p['saved']??0),
                        'screening_queued'=>(int)($p['screening_queued']??0),
                        'screening_reused'=>(int)($p['screening_reused']??0),
                        'queued'=>(int)($p['queued']??0),
                    ]);
                }
            }catch(Throwable $e){
                adm_log('PROSPECTOR_AUTOPILOT_REMOTE_POLL_ERROR',['request_id'=>$requestId,'error'=>$e->getMessage()]);
            }
        }
    }catch(Throwable $e){
        adm_log('PROSPECTOR_AUTOPILOT_REMOTE_QUERY_ERROR',['error'=>$e->getMessage()]);
    }
    return ['checked'=>$checked,'completed'=>$completed,'queued'=>$queued];
}

function adm_prospector_autopilot_search_cycle(bool $force=false): array
{
    if(!(bool)adm_setting('prospector_autopilot_enabled',true)) return ['ran'=>false,'reason'=>'disabled'];

    $interval=max(15,min(1440,(int)adm_setting('prospector_autopilot_search_interval_minutes',45)));
    $last=(string)adm_setting('prospector_autopilot_last_search_at','');
    $lastTs=$last!==''?(strtotime($last)?:0):0;
    if(!$force && $lastTs>0 && time()-$lastTs<($interval*60)){
        return ['ran'=>false,'reason'=>'interval','next_in'=>max(0,$interval*60-(time()-$lastTs))];
    }

    // Prioritize closing the approved diagnosis queue over discovering more
    // companies indefinitely. Explicit manual searches remain available.
    if(!$force && function_exists('adm_prospector_diagnosis_backlog')){
        $pending=adm_prospector_diagnosis_backlog();
        $threshold=max(20,min(500,(int)adm_setting('prospector_hunter_diagnosis_backpressure',40)));
        if($pending >=$threshold){
            return [
                'ran'=>false,'reason'=>'diagnosis_backpressure',
                'pending_diagnoses'=>$pending,'threshold'=>$threshold,
            ];
        }
    }

    $strategy=adm_prospector_autopilot_next_strategy();
    if(!$strategy) return ['ran'=>false,'reason'=>'no_strategy'];

    adm_set_setting('prospector_autopilot_last_search_at',adm_now());
    try{
        $payload=adm_prospector_search(
            (string)$strategy['niche_name'],
            (string)$strategy['location_text'],
            (int)$strategy['radius_km'],
            (int)$strategy['niche_id'],
            (int)$strategy['region_id']
        );
        $runId=(int)($payload['search_run_id']??0);
        $processed=adm_prospector_autopilot_process_payload($payload,$runId);
        adm_log('PROSPECTOR_AUTOPILOT_SEARCH',[
            'niche'=>(string)$strategy['niche_name'],
            'region'=>(string)$strategy['region_name'],
            'radius_km'=>(int)$strategy['radius_km'],
            'results'=>(int)($payload['count']??0),
            // Caçador entrega para a Peneira; queued permanece 0 para SMTP.
            'screening_queued'=>(int)($processed['screening_queued']??0),
            'screening_reused'=>(int)($processed['screening_reused']??0),
            'queued'=>(int)($processed['queued']??0),
            'discarded_irrelevant'=>(int)($processed['discarded_irrelevant']??0),
            'needs_relevance_review'=>(int)($processed['needs_relevance_review']??0),
            'search_run_id'=>$runId
        ]);
        return ['ran'=>true,'strategy'=>$strategy,'results'=>(int)($payload['count']??0)]+$processed;
    }catch(Throwable $e){
        adm_log('PROSPECTOR_AUTOPILOT_SEARCH_ERROR',[
            'niche'=>(string)$strategy['niche_name'],
            'region'=>(string)$strategy['region_name'],
            'error'=>$e->getMessage()
        ]);
        return ['ran'=>true,'error'=>$e->getMessage(),'strategy'=>$strategy];
    }
}
