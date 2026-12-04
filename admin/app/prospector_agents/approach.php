<?php

declare(strict_types=1);

require_once __DIR__.'/priority.php';

/** Process internal contact preparation even while outbound delivery is paused. */
function adm_prospector_approach_cycle(int $limit = 4, ?callable $mxResolver = null, bool $checkNow = false, ?callable $verify = null): array
{
    if (!adm_table_exists('prospector_stage_jobs') || !adm_table_exists('prospector_screening_jobs')
        || !adm_column_exists('prospector_stage_jobs', 'stage_result_json')
        || !adm_column_exists('prospector_stage_jobs', 'approach_recipient_key')) {
        return ['ran' => false, 'reason' => 'schema_missing'];
    }

    $db = adm_db();
    $lock = 'prospector_approach:' . sha1((string)$db->query('SELECT DATABASE()')->fetchColumn());
    $acquire = $db->prepare('SELECT GET_LOCK(?, 0)');
    $acquire->execute([$lock]);
    if ((int)$acquire->fetchColumn() !== 1) {
        return ['ran' => false, 'reason' => 'busy'];
    }

    try {
        // A processing row can only remain here after a worker lost this lock.
        $db->exec("UPDATE prospector_stage_jobs
            SET status=IF(attempts<3,'pending','failed'),
                next_at=IF(attempts<3,DATE_ADD(NOW(),INTERVAL 5 MINUTE),NULL),
                last_error='Execução interrompida.', updated_at=NOW()
            WHERE stage IN ('mail_intelligence','guardian','approach') AND status='processing'");
        $limit = max(1, min(12, $limit));
        $counts = ['ran' => true, 'done' => 0, 'waiting' => 0, 'blocked' => 0, 'retried' => 0, 'failed' => 0];
        foreach (['mail_intelligence' => 'diagnosis', 'guardian' => 'mail_intelligence', 'approach' => 'guardian'] as $stage => $previous) {
            if ($stage === 'mail_intelligence' && !adm_prospector_mail_intel_settings()['enabled']) {
                continue;
            }
            adm_prospector_approach_stage_cycle($db, $stage, $previous, $limit, $mxResolver, $counts, $checkNow, $verify ?? 'adm_prospector_email_verify_selected');
        }
        return $counts;
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}

function adm_prospector_approach_stage_cycle(
    PDO $db, string $stage, string $previous, int $limit, ?callable $mxResolver, array &$counts, bool $checkNow, callable $verify
): void {
    // Reconcile explicit handoffs, including diagnoses already done before this phase.
    // The unique screening/stage key makes this safe to repeat after interruption.
    $seed = $db->prepare("INSERT INTO prospector_stage_jobs (screening_id,stage,status,created_at,updated_at)
        SELECT predecessor.screening_id,?,'pending',NOW(),NOW()
        FROM prospector_stage_jobs predecessor
        JOIN prospector_screening_jobs s ON s.id=predecessor.screening_id AND s.status='approved'
        LEFT JOIN prospector_stage_jobs current_job
          ON current_job.screening_id=predecessor.screening_id AND current_job.stage=?
        WHERE predecessor.stage=? AND predecessor.status='done' AND current_job.id IS NULL
        ORDER BY s.score DESC,predecessor.id LIMIT ?
        ON DUPLICATE KEY UPDATE id=prospector_stage_jobs.id");
    $seed->bindValue(1, $stage);
    $seed->bindValue(2, $stage);
    $seed->bindValue(3, $previous);
    $seed->bindValue(4, $limit, PDO::PARAM_INT);
    $seed->execute();

    // Compare a bounded pool of eligible, previously diagnosed businesses
    // before spending any provider credit. Existing Verifalia jobs win the
    // first polling slots because they never require new paid submissions.
    $smartSelection=$stage==='guardian' && adm_prospector_verifalia_config()['enabled'];
    $poolLimit=$smartSelection?min(600,max(180,$limit*90)):$limit;
    $order=$smartSelection
        ? "CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(j.stage_result_json,'$.verification_reason'))
                    ='verifalia_pending' THEN 0 ELSE 1 END,
           s.score DESC,j.id"
        : 'COALESCE(j.next_at,j.created_at),j.id';
    $jobs = $db->prepare("SELECT j.id,j.attempts,j.stage_result_json AS previous_result_json,
          s.company_json,s.segment,s.score AS screening_score,
          d.diagnosis_result_json,m.stage_result_json AS mail_result
        FROM prospector_stage_jobs j
        JOIN prospector_screening_jobs s ON s.id=j.screening_id AND s.status='approved'
        JOIN prospector_stage_jobs p ON p.screening_id=j.screening_id AND p.stage=? AND p.status='done'
        JOIN prospector_stage_jobs d ON d.screening_id=j.screening_id AND d.stage='diagnosis' AND d.status='done'
        LEFT JOIN prospector_stage_jobs m ON m.screening_id=j.screening_id AND m.stage='mail_intelligence' AND m.status='done'
        WHERE j.stage=? AND j.status IN ('pending','waiting') AND j.attempts<3
          AND (j.next_at IS NULL OR j.next_at<=NOW()
            OR (?=1 AND j.status='waiting')
            OR (j.status='waiting' AND JSON_EXTRACT(j.stage_result_json,'$.verification_reason') IS NULL))
        ORDER BY ".$order." LIMIT ?");
    $jobs->bindValue(1, $previous);
    $jobs->bindValue(2, $stage);
    $jobs->bindValue(3, (int)$checkNow, PDO::PARAM_INT);
    $jobs->bindValue(4, $poolLimit, PDO::PARAM_INT);
    $jobs->execute();

    $claim = $db->prepare("UPDATE prospector_stage_jobs j
        JOIN prospector_screening_jobs s ON s.id=j.screening_id AND s.status='approved'
        SET j.status='processing',j.attempts=j.attempts+1,j.updated_at=NOW()
        WHERE j.id=? AND j.status IN ('pending','waiting')");
    $finish = $db->prepare("UPDATE prospector_stage_jobs j
        JOIN prospector_screening_jobs s ON s.id=j.screening_id AND s.status='approved'
        SET j.status=?,j.stage_result_json=?,j.approach_recipient_key=?,
            j.next_at=CASE WHEN ? IN ('daily_cap','provider_no_credits') THEN DATE_ADD(CURDATE(),INTERVAL 1 DAY)
                           WHEN ? IN ('verifalia_no_free_credits','balance_unavailable','verifalia_api_unavailable','provider_unavailable') THEN DATE_ADD(NOW(),INTERVAL 30 MINUTE)
                           WHEN ?='verifalia_pending' THEN DATE_ADD(NOW(),INTERVAL 3 MINUTE)
                           WHEN ?='verifier_busy' THEN DATE_ADD(NOW(),INTERVAL 1 MINUTE)
                           WHEN ?='commercial_priority_low' THEN DATE_ADD(NOW(),INTERVAL 1 DAY)
                           ELSE NULL END,
            j.attempts=0,j.last_error=NULL,j.updated_at=NOW()
        WHERE j.id=? AND j.status='processing'");
    $fail = $db->prepare("UPDATE prospector_stage_jobs
        SET status=?,last_error=?,next_at=IF(?=1,DATE_ADD(NOW(),INTERVAL 5 MINUTE),NULL),updated_at=NOW()
        WHERE id=? AND status='processing'");

    $candidates=$jobs->fetchAll(PDO::FETCH_ASSOC);
    if($smartSelection){
        $candidates=adm_prospector_verification_rank_jobs($candidates,$limit);
    }
    foreach ($candidates as $job) {
        $id = (int)$job['id'];
        $claim->execute([$id]);
        if ($claim->rowCount() !== 1) {
            continue;
        }

        try {
            $result = adm_prospector_approach_evaluate($db, $stage, $job, $mxResolver, $verify);
            $status = $result['status'];
            $draftKey = $stage === 'approach' && $status === 'done' ? $result['recipient_key'] : null;
            $finish->execute([
                $status, json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                $draftKey,
                $result['verification_reason'] ?? '',$result['verification_reason'] ?? '',
                $result['verification_reason'] ?? '',$result['verification_reason'] ?? '',
                $result['verification_reason'] ?? '',
                $id,
            ]);
            $counts[$status] += $finish->rowCount();
        } catch (Throwable $e) {
            $retry = (int)$job['attempts'] + 1 < 3;
            $fail->execute([$retry ? 'pending' : 'failed', mb_substr($e->getMessage(), 0, 1000), (int)$retry, $id]);
            $counts[$retry ? 'retried' : 'failed'] += $fail->rowCount();
            adm_log('PROSPECTOR_APPROACH_JOB_ERROR', ['stage' => $stage, 'id' => $id, 'error' => $e->getMessage()]);
        }
    }
}

function adm_prospector_approach_evaluate(PDO $db, string $stage, array $job, ?callable $mxResolver, callable $verify): array
{
    $company = json_decode((string)$job['company_json'], true, 512, JSON_THROW_ON_ERROR);
    $diagnosis = json_decode((string)$job['diagnosis_result_json'], true, 512, JSON_THROW_ON_ERROR);
    $leadId = (int)($diagnosis['lead_id'] ?? 0);
    $email = adm_prospector_email_normalize((string)($company['email'] ?? ''));
    if ($leadId <= 0 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        return ['status' => 'blocked', 'reason' => 'invalid_diagnosis_contact'];
    }

    $read = $db->prepare('SELECT source,source_type,source_id,email,status FROM prospector_leads WHERE id=?');
    $read->execute([$leadId]);
    $lead = $read->fetch(PDO::FETCH_ASSOC);
    if (!$lead || $email !== adm_prospector_email_normalize((string)$lead['email'])
        || (string)$lead['source'] !== (string)($company['source'] ?? 'osm')
        || (string)$lead['source_type'] !== (string)($company['source_type'] ?? '')
        || (string)$lead['source_id'] !== (string)($company['source_id'] ?? '')) {
        return ['status' => 'blocked', 'reason' => 'contact_changed'];
    }
    if (!in_array($lead['status'], ['new', 'analyzing', 'qualified'], true)) {
        return ['status' => 'blocked', 'reason' => 'prior_contact'];
    }

    $key = adm_prospector_email_key($email);
    if ($stage === 'mail_intelligence') {
        $risk = adm_prospector_mail_intel_candidate($email, $mxResolver);
        return ['status' => 'done', 'recipient_key' => $key, 'risk' => $risk];
    }

    $mail = json_decode((string)$job['mail_result'], true, 512, JSON_THROW_ON_ERROR);
    if (($mail['recipient_key'] ?? '') !== $key || !is_array($mail['risk'] ?? null)) {
        return ['status' => 'blocked', 'reason' => 'contact_changed'];
    }

    // Check again before writing the draft: a bounce, reply, or opt-out can arrive
    // after Guardian's initial pass.
    $decision = adm_prospector_guardian_review_candidate($email, $leadId, $mail['risk']);
    if ($decision['status'] === 'waiting') {
        // Do not consume credits for the next job just because it arrived
        // earlier. Priority is measured from free business/niche evidence.
        // Ongoing jobs must always be polled, even if the ranking changed.
        if(adm_prospector_verifalia_config()['enabled']){
            $priority=is_array($job['verification_priority']??null)
                ?$job['verification_priority']
                :adm_prospector_verification_priority($job);
            $previous=json_decode((string)($job['previous_result_json']??''),true);
            $isPending=!empty($job['verifalia_resuming']) ||
                (is_array($previous)&&($previous['verification_reason']??'')==='verifalia_pending');
            if(empty($priority['eligible']) && !$isPending){
                $decision['verification_reason']='commercial_priority_low';
                $decision['priority_score']=(int)$priority['score'];
                $decision['priority_evidence']=$priority['evidence']??[];
                return $decision;
            }
        }
        $attempt = $verify($email);
        $reason = (string)($attempt['reason'] ?? '');
        if (in_array($reason, ['provider_unavailable','invalid_response'], true)) {
            throw new RuntimeException($reason);
        }
        $decision = adm_prospector_guardian_review_candidate($email, $leadId, $mail['risk']);
        $decision['verification_reason'] = $reason;
        if(isset($priority)){
            $decision['priority_score']=(int)$priority['score'];
            $decision['priority_evidence']=$priority['evidence']??[];
        }
    }
    if ($decision['status'] !== 'done' || $stage === 'guardian') {
        return $decision;
    }

    $existing = $db->prepare("SELECT 1 FROM prospector_stage_jobs WHERE approach_recipient_key=? LIMIT 1");
    $existing->execute([$key]);
    if ($existing->fetchColumn()) {
        return ['status' => 'blocked', 'reason' => 'duplicate_draft'];
    }

    $proposal = $diagnosis['proposal'] ?? [];
    $subject = trim((string)($proposal['email_subject'] ?? ''));
    $body = trim((string)($proposal['email_body'] ?? ''));
    if (($proposal['template'] ?? '') !== 'professional_opportunity_v2' || $subject === '' || $body === '') {
        return ['status' => 'blocked', 'reason' => 'draft_unavailable'];
    }

    return [
        'status' => 'done',
        'reason' => 'internal_draft',
        'recipient_key' => $key,
        'lead_id' => $leadId,
        'subject' => $subject,
        'body' => $body,
    ];
}

function adm_prospector_approach_recent(int $limit = 40): array
{
    if (!adm_table_exists('prospector_stage_jobs') || !adm_table_exists('prospector_screening_jobs')
        || !adm_column_exists('prospector_stage_jobs', 'stage_result_json')) {
        return [];
    }

    $query = adm_db()->prepare("SELECT s.company_name,s.segment,s.company_json,
          a.id AS approach_job_id,
          COALESCE(a.stage,g.stage,m.stage,'mail_intelligence') AS step_name,
          COALESCE(a.status,g.status,m.status,'pending') AS step_status,
          COALESCE(a.stage_result_json,g.stage_result_json,m.stage_result_json) AS result_json,
          COALESCE(a.next_at,g.next_at,m.next_at) AS next_at,
          COALESCE(a.last_error,g.last_error,m.last_error) AS last_error
        FROM prospector_stage_jobs d
        JOIN prospector_screening_jobs s ON s.id=d.screening_id AND s.status='approved'
        LEFT JOIN prospector_stage_jobs m ON m.screening_id=d.screening_id AND m.stage='mail_intelligence'
        LEFT JOIN prospector_stage_jobs g ON g.screening_id=d.screening_id AND g.stage='guardian'
        LEFT JOIN prospector_stage_jobs a ON a.screening_id=d.screening_id AND a.stage='approach'
        WHERE d.stage='diagnosis' AND d.status='done'
        ORDER BY COALESCE(a.updated_at,g.updated_at,m.updated_at,d.updated_at) DESC,d.id DESC
        LIMIT ?");
    $query->bindValue(1, max(1, min(80, $limit)), PDO::PARAM_INT);
    $query->execute();
    return $query->fetchAll(PDO::FETCH_ASSOC);
}
