<?php

declare(strict_types=1);

/**
 * Backlog-aware bounded processing. The Hunter can approve up to 12 companies
 * per screening pass; a fixed 2-per-cron diagnosis rate may grow indefinitely.
 * Keep a hard ceiling to protect shared-host PHP/AI and avoid bursts.
 */
function adm_prospector_diagnosis_batch_limit(int $pending, int $base=2): int
{
    $base=max(1,min(5,$base));
    if($pending>=25)return min(5,max($base,4));
    if($pending>=8)return min(5,max($base,3));
    return $base;
}

/** SELECT only; never wakes the worker, contacts APIs or dispatches mail. */
function adm_prospector_diagnosis_backlog(): int
{
    if(!function_exists('adm_table_exists')
        ||!adm_table_exists('prospector_stage_jobs')
        ||!adm_table_exists('prospector_screening_jobs'))return 0;
    try{
        return max(0,(int)(adm_db()->query("SELECT COUNT(*)
            FROM prospector_stage_jobs j
            JOIN prospector_screening_jobs s ON s.id=j.screening_id AND s.status='approved'
            WHERE j.stage='diagnosis' AND j.status='pending' AND j.attempts<3")->fetchColumn()?:0));
    }catch(Throwable $e){
        if(function_exists('adm_log'))adm_log('PROSPECTOR_DIAGNOSIS_BACKLOG_READ_ERROR',[
            'error'=>mb_substr($e->getMessage(),0,200)
        ]);
        return 0;
    }
}

function adm_prospector_diagnosis_cycle(int $limit = 2): array
{
    if (!(bool)adm_setting('prospector_diagnosis_enabled', true)) {
        return ['ran' => false, 'reason' => 'paused'];
    }
    if (!adm_table_exists('prospector_stage_jobs') || !adm_table_exists('prospector_screening_jobs')
        || !adm_column_exists('prospector_stage_jobs', 'diagnosis_result_json')) {
        return ['ran' => false, 'reason' => 'schema_missing'];
    }

    $db = adm_db();
    $lock = 'prospector_diagnosis:' . sha1((string)$db->query('SELECT DATABASE()')->fetchColumn());
    $lockQuery = $db->prepare('SELECT GET_LOCK(?, 0)');
    $lockQuery->execute([$lock]);
    if ((int)$lockQuery->fetchColumn() !== 1) {
        return ['ran' => false, 'reason' => 'busy'];
    }

    try {
        $base=max(1,min(5,(int)adm_setting('prospector_diagnosis_batch_size',$limit)));
        $pending=adm_prospector_diagnosis_backlog();
        $batch=adm_prospector_diagnosis_batch_limit($pending,$base);
        $result=adm_prospector_diagnosis_process($db,$batch);
        $result['batch_limit']=$batch;
        $result['pending_before']=$pending;
        $result['pending_after']=adm_prospector_diagnosis_backlog();
        return $result;
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}

function adm_prospector_diagnosis_process(PDO $db, int $limit): array
{
    // Any processing row left behind belongs to a worker that lost the lock.
    $db->exec("UPDATE prospector_stage_jobs
        SET status=IF(attempts<3,'pending','failed'),
            next_at=IF(attempts<3,DATE_ADD(NOW(),INTERVAL 5 MINUTE),NULL),
            last_error='Execução interrompida.', updated_at=NOW()
        WHERE stage='diagnosis' AND status='processing'");

    $jobs = $db->prepare("SELECT j.id, j.attempts, s.company_json, s.search_run_id
        FROM prospector_stage_jobs j
        INNER JOIN prospector_screening_jobs s ON s.id=j.screening_id AND s.status='approved'
        WHERE j.stage='diagnosis' AND j.status='pending' AND j.attempts<3
          AND (j.next_at IS NULL OR j.next_at<=NOW())
        ORDER BY s.score DESC,j.id LIMIT ?");
    $jobs->bindValue(1, $limit, PDO::PARAM_INT);
    $jobs->execute();

    $claim = $db->prepare("UPDATE prospector_stage_jobs j
        INNER JOIN prospector_screening_jobs s ON s.id=j.screening_id AND s.status='approved'
        SET j.status='processing', j.attempts=j.attempts+1, j.updated_at=NOW()
        WHERE j.id=? AND j.stage='diagnosis' AND j.status='pending'");
    $complete = $db->prepare("UPDATE prospector_stage_jobs
        SET status='done', diagnosis_key=?, diagnosis_result_json=?, diagnosis_cached_at=COALESCE(?,NOW()), next_at=NULL,
            last_error=NULL, updated_at=NOW()
        WHERE id=? AND status='processing'");
    $failure = $db->prepare("UPDATE prospector_stage_jobs
        SET status=?, next_at=IF(?=1,DATE_ADD(NOW(),INTERVAL 5 MINUTE),NULL),
            last_error=?, updated_at=NOW()
        WHERE id=? AND status='processing'");
    $cache = $db->prepare("SELECT j.diagnosis_result_json, j.diagnosis_cached_at FROM prospector_stage_jobs j
        INNER JOIN prospector_screening_jobs s ON s.id=j.screening_id AND s.status='approved'
        WHERE j.stage='diagnosis' AND j.status='done' AND j.diagnosis_key=?
          AND j.diagnosis_cached_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)
        ORDER BY j.diagnosis_cached_at DESC, j.id DESC LIMIT 1");

    $stats = ['ran' => true, 'done' => 0, 'cached' => 0, 'retried' => 0, 'failed' => 0, 'deferred' => 0];
    $candidates=$jobs->fetchAll();
    $started=microtime(true);
    $budget=max(15,min(90,(int)adm_setting('prospector_diagnosis_time_budget_seconds',50)));
    foreach ($candidates as $job) {
        // Avoid starting another costly diagnosis after the shared-host cron
        // budget has elapsed. Untouched rows remain pending for the next run.
        if(microtime(true)-$started >=$budget){
            $stats['deferred']=max(0,count($candidates)-($stats['done']+$stats['retried']+$stats['failed']));
            break;
        }
        $id = (int)$job['id'];
        $claim->execute([$id]);
        if ($claim->rowCount() !== 1) {
            continue;
        }

        try {
            $company = json_decode((string)$job['company_json'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($company)) {
                throw new RuntimeException('Cadastro inválido.');
            }
            // Search history is linked separately and does not invalidate analysis.
            unset($company['search_run_id']);
            ksort($company);
            if (is_array($company['tags'] ?? null)) {
                ksort($company['tags']);
            }
            $key = hash('sha256', json_encode($company, JSON_THROW_ON_ERROR));
            $cache->execute([$key]);
            $cacheRow = $cache->fetch(PDO::FETCH_ASSOC);
            $cached = json_decode((string)($cacheRow['diagnosis_result_json'] ?? ''), true);
            $cacheHit = is_array($cached) && !empty($cached['lead_id']);
            $searchRunId = (int)$job['search_run_id'];
            if ($cacheHit) {
                $result = $cached;
                adm_prospector_search_run_link_lead($searchRunId, (int)$result['lead_id']);
            } else {
                $company['search_run_id'] = $searchRunId;
                $lead = adm_prospector_analyze($company, false);
                $leadId = (int)$lead['id'];
                $prepared = adm_prospector_opportunity_agent_prepare($leadId, false);
                $result = [
                    'lead_id' => $leadId,
                    'site_intelligence' => $lead['intelligence']['site_intelligence'] ?? [],
                    'website_audit' => $lead['intelligence']['website_audit'] ?? [],
                    'analysis' => $lead['intelligence']['analysis'] ?? [],
                    'proposal' => $prepared['outreach'],
                ];
            }
            $complete->execute([
                $key, json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                $cacheHit ? $cacheRow['diagnosis_cached_at'] : null, $id,
            ]);
            $stats['done']++;
            $stats['cached'] += (int)$cacheHit;
        } catch (Throwable $e) {
            $retry = (int)$job['attempts'] + 1 < 3;
            $failure->execute([$retry ? 'pending' : 'failed', (int)$retry, mb_substr($e->getMessage(), 0, 1000), $id]);
            $stats[$retry ? 'retried' : 'failed']++;
            adm_log('PROSPECTOR_DIAGNOSIS_JOB_ERROR', ['id' => $id, 'error' => $e->getMessage()]);
        }
    }
    return $stats;
}
