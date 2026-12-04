<?php

declare(strict_types=1);

/**
 * Cotativa Peneira Inteligente — fase 1.
 * Descoberta, triagem e diagnóstico usam filas separadas. Nenhuma função
 * deste módulo faz envio SMTP, aprova consentimento ou confirma caixas.
 */

function adm_prospector_screening_identity(string $segment,array $company): string
{
    $source=strtolower(trim((string)($company['source']??'osm')));
    $type=strtolower(trim((string)($company['source_type']??'')));
    $id=trim((string)($company['source_id']??''));
    return hash('sha256',adm_prospector_normalize($segment).'|'.$source.'|'.$type.'|'.$id);
}

function adm_prospector_screening_enqueue_payload(array $payload,int $searchRunId=0): array
{
    $companies=is_array($payload['results']??null)?$payload['results']:[];
    if(!adm_table_exists('prospector_screening_jobs')){
        return ['considered'=>count($companies),'screening_queued'=>0,'screening_reused'=>0,
            'screening_invalid'=>0,'reason'=>'screening_schema_missing'];
    }
    $segment=trim((string)($payload['segment']??''));
    $queued=0;$reused=0;$invalid=0;
    $stmt=adm_db()->prepare("INSERT INTO prospector_screening_jobs
      (identity_key,segment,company_name,company_json,search_run_id,status,created_at,updated_at)
      VALUES(?,?,?,?,?,'pending',NOW(),NOW())
      ON DUPLICATE KEY UPDATE
        search_run_id=VALUES(search_run_id),updated_at=NOW()");
    foreach(array_slice($companies,0,500) as $company){
        if(!is_array($company)
           || trim((string)($company['source_type']??''))===''
           || trim((string)($company['source_id']??''))===''
           || trim((string)($company['name']??''))===''
           || $segment===''){
            $invalid++;continue;
        }
        $json=json_encode($company,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
        if($json===false){$invalid++;continue;}
        try{
            $stmt->execute([
                adm_prospector_screening_identity($segment,$company),
                mb_substr($segment,0,190),
                mb_substr((string)$company['name'],0,255),
                $json,$searchRunId>0?$searchRunId:null,
            ]);
            // INSERT=1, UPDATE without changing actual payload=0 or 2.
            if($stmt->rowCount()===1)$queued++;else $reused++;
        }catch(Throwable $e){
            $invalid++;
            adm_log('PROSPECTOR_SCREENING_ENQUEUE_ERROR',[
                'company'=>(string)($company['name']??''),'error'=>$e->getMessage()
            ]);
        }
    }
    return ['considered'=>count($companies),'screening_queued'=>$queued,
        'screening_reused'=>$reused,'screening_invalid'=>$invalid];
}

/**
 * Explainable early ranking: this is NOT likelihood of buying and does not
 * authorize contact. Existing sites need a later real audit to establish gaps.
 */
function adm_prospector_screening_assess(string $segment,array $company): array
{
    // Search terms are not evidence of what this specific business sells.
    // Hold explicit heating/HVAC mismatches before any paid mailbox validation.
    $nicheGate=adm_prospector_niche_send_gate($segment,$company);
    if(empty($nicheGate['allowed'])){
        // A confirmed off-topic company is rejected; ambiguous evidence
        // remains in review. Neither state authorizes mailbox checks or SMTP.
        $relevance=adm_prospector_niche_relevance_assess($segment,$company);
        $offTopic=($relevance['status']??'')==='off_topic';
        return ['status'=>$offTopic?'rejected':'review','score'=>0,
            'reason'=>(string)($nicheGate['detail']??'Nicho não confirmado.'),
            'evidence'=>[(string)($nicheGate['reason']??'niche_review_required')]];
    }
    $local=adm_prospector_local_assess($segment,$company,[]);
    $status=(string)($local['status']??'review');
    $evidence=(array)($local['evidence']??[]);
    $reason=(string)($local['reason']??'Evidências insuficientes.');
    if($status==='off_topic')return ['status'=>'rejected','score'=>0,'reason'=>$reason,'evidence'=>$evidence];
    if($status!=='relevant')return ['status'=>'review','score'=>0,'reason'=>$reason,'evidence'=>$evidence];

    $email=strtolower(trim((string)($company['email']??'')));
    $hasEmail=filter_var($email,FILTER_VALIDATE_EMAIL)!==false;
    if(!$hasEmail){
        return ['status'=>'review','score'=>25,'reason'=>'Nicho pertinente, mas nenhum e-mail utilizável foi identificado.',
            'evidence'=>array_merge($evidence,['E-mail ausente ou com formato inválido.'])];
    }

    $website=trim((string)($company['website']??''));
    $phone=trim((string)($company['phone']??''));
    $address=trim((string)($company['address']??''));
    $context=adm_prospector_normalize(implode(' ',[
        (string)($company['category']??''),
        (string)($company['name']??''),
        (string)(($company['tags']['service']??'')?:''),
        (string)(($company['tags']['services']??'')?:''),
        (string)(($company['tags']['description']??'')?:''),
    ]));
    $serviceSignals=['instalac','manutenc','assistencia','servicos','repar','montagem',
        'atendimento','projeto','comercial','residencial','consultoria','service','repair'];
    $hasService=false;
    foreach($serviceSignals as $signal){
        if(str_contains($context,$signal)){$hasService=true;break;}
    }
    // Site unknown: 8 points for triage, not a fabricated audit finding.
    $score=25+($website===''?30:8)+($hasService?20:0)
        +($phone!==''?8:0)+($address!==''?7:0)+10;
    $score=min(100,$score);
    $evidence[]=$website===''?'Cadastro não informou website próprio.':'Website informado; qualidade ainda não auditada.';
    if($hasService)$evidence[]='Serviço identificado no cadastro público.';
    if($phone!=='')$evidence[]='Telefone público informado.';
    if($address!=='')$evidence[]='Endereço público informado.';
    $evidence[]='Formato do e-mail válido; existência da caixa ainda não confirmada.';

    $threshold=max(50,min(95,(int)adm_setting('prospector_screening_min_score',65)));
    return [
        'status'=>$score>=$threshold?'approved':'review','score'=>$score,
        'reason'=>$score>=$threshold
            ?'Perfil selecionado para diagnóstico. Ainda sem autorização de envio.'
            :'Sinais comerciais preliminares insuficientes para diagnóstico automático.',
        'evidence'=>array_slice($evidence,0,9),
    ];
}

function adm_prospector_screening_prior_contact(array $company): bool
{
    $email=adm_prospector_email_normalize((string)($company['email']??''));
    if(!filter_var($email,FILTER_VALIDATE_EMAIL))return false;
    try{
        return adm_prospector_guardian_contact_block($email)!=='';
    }catch(Throwable $e){
        // Fail closed when historical-contact checks are unavailable.
        adm_log('PROSPECTOR_SCREENING_HISTORY_ERROR',['error'=>$e->getMessage()]);
        return true;
    }
}

function adm_prospector_screening_cycle(int $limit=12): array
{
    if(!(bool)adm_setting('prospector_screening_enabled',true))
        return ['ran'=>false,'reason'=>'paused'];
    if(!adm_table_exists('prospector_screening_jobs')
       ||!adm_table_exists('prospector_stage_jobs'))
        return ['ran'=>false,'reason'=>'schema_missing'];
    $limit=max(1,min(30,$limit));
    $db=adm_db();
    $db->exec("UPDATE prospector_screening_jobs SET status='pending',next_at=NOW(),updated_at=NOW()
      WHERE status='processing' AND attempts<3
        AND updated_at<DATE_SUB(NOW(),INTERVAL 20 MINUTE)");
    $db->exec("UPDATE prospector_screening_jobs
      SET status='failed',reason='Tentativas esgotadas.',updated_at=NOW()
      WHERE status='processing' AND attempts>=3
        AND updated_at<DATE_SUB(NOW(),INTERVAL 20 MINUTE)");
    $rows=$db->query("SELECT id,segment,company_json FROM prospector_screening_jobs
      WHERE status='pending' AND (next_at IS NULL OR next_at<=NOW()) ORDER BY id ASC LIMIT ".$limit)->fetchAll()?:[];
    $stats=['ran'=>true,'considered'=>0,'approved'=>0,'review'=>0,'rejected'=>0,'failed'=>0,'diagnosis_queued'=>0];
    foreach($rows as $row){
        $id=(int)$row['id'];
        $claim=$db->prepare("UPDATE prospector_screening_jobs
          SET status='processing',attempts=attempts+1,updated_at=NOW()
          WHERE id=? AND status='pending'");
        $claim->execute([$id]);
        if($claim->rowCount()!==1)continue;
        $stats['considered']++;
        try{
            $company=json_decode((string)$row['company_json'],true);
            if(!is_array($company))throw new RuntimeException('Cadastro não pode ser decodificado.');
            $decision=adm_prospector_screening_assess((string)$row['segment'],$company);
            if($decision['status']==='approved'
               && adm_prospector_screening_prior_contact($company)){
                $decision['status']='review';
                $decision['reason']='Contato já abordado, suprimido ou com histórico anterior; não reciclar.';
                $decision['evidence'][]='Histórico existente impede nova abordagem automática.';
            }
            $status=(string)$decision['status'];
            $db->beginTransaction();
            try{
                $save=$db->prepare("UPDATE prospector_screening_jobs
                  SET status=?,score=?,reason=?,evidence_json=?,next_at=NULL,updated_at=NOW()
                  WHERE id=? AND status='processing'");
                $save->execute([$status,(int)$decision['score'],
                    mb_substr((string)$decision['reason'],0,500),
                    json_encode($decision['evidence'],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),$id]);
                if($status==='approved'){
                    $next=$db->prepare("INSERT IGNORE INTO prospector_stage_jobs
                       (screening_id,stage,status,attempts,created_at,updated_at)
                       VALUES(?,'diagnosis','pending',0,NOW(),NOW())");
                    $next->execute([$id]);
                    $stats['diagnosis_queued']+=$next->rowCount()===1?1:0;
                }
                $db->commit();
            }catch(Throwable $e){$db->rollBack();throw $e;}
            $stats[$status]++;
        }catch(Throwable $e){
            $attemptsQuery=$db->prepare("SELECT attempts FROM prospector_screening_jobs WHERE id=?");
            $attemptsQuery->execute([$id]);
            $attempts=(int)($attemptsQuery->fetchColumn()?:0);
            $retry=$attempts<3;
            $db->prepare("UPDATE prospector_screening_jobs
              SET status=?,reason=?,next_at=".
              ($retry?"DATE_ADD(NOW(),INTERVAL 5 MINUTE)":"NULL").
              ",updated_at=NOW() WHERE id=?")
              ->execute([$retry?'pending':'failed',mb_substr($e->getMessage(),0,500),$id]);
            $stats['failed']++;
            adm_log('PROSPECTOR_SCREENING_PROCESS_ERROR',['id'=>$id,'error'=>$e->getMessage()]);
        }
    }
    return $stats;
}

function adm_prospector_screening_summary(int $limit=80): array
{
    if(!adm_table_exists('prospector_screening_jobs'))
        return ['counts'=>[],'rows'=>[],'diagnosis_pending'=>0];
    try{
        $counts=['pending'=>0,'processing'=>0,'approved'=>0,'review'=>0,'rejected'=>0,'failed'=>0];
        foreach(adm_db()->query("SELECT status,COUNT(*) qty FROM prospector_screening_jobs GROUP BY status")->fetchAll()?:[] as $item){
            $counts[(string)$item['status']]=(int)$item['qty'];
        }
        $rows=adm_db()->query("SELECT id,segment,company_name,status,score,reason,search_run_id,updated_at
          FROM prospector_screening_jobs ORDER BY
          CASE status WHEN 'pending' THEN 0 WHEN 'processing' THEN 1
            WHEN 'approved' THEN 2 WHEN 'review' THEN 3 ELSE 4 END,updated_at DESC
          LIMIT ".max(1,min(160,$limit)))->fetchAll()?:[];
        $diagnosis=(int)(adm_db()->query("SELECT COUNT(*) FROM prospector_stage_jobs
          WHERE stage='diagnosis' AND status='pending'")->fetchColumn()?:0);
        return ['counts'=>$counts,'rows'=>$rows,'diagnosis_pending'=>$diagnosis];
    }catch(Throwable $e){
        adm_log('PROSPECTOR_SCREENING_SUMMARY_ERROR',['error'=>$e->getMessage()]);
        return ['counts'=>[],'rows'=>[],'diagnosis_pending'=>0,'error'=>'Consulta indisponível.'];
    }
}
