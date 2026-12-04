<?php
declare(strict_types=1);

/**
 * PAVIBEM · UM CLIQUE.
 * Cada solicitação entra em fila persistente; o worker lê as imagens do mesmo
 * nome como um conjunto, inclui apenas lançamentos seguros e deixa as demais
 * propostas agrupadas para conferência. Nunca apaga fotografias ou pagamentos.
 */

/** Impede cadastros fictícios vindos de falha na leitura do nome. */
function pav_oneclick_valid_name(string $value): bool
{
    $key=pav_dup_name($value);
    if(strlen($key)<8||count(explode(' ',$key))<2)return false;
    if(preg_match('/^(sem|nao|nome|funcionario|pessoa|desconhecid|ilegivel|nao identificado|nao informado)\b/u',$key))
        return false;
    return true;
}

function pav_oneclick_plan(array $imports): array
{
    $people=[];$needsReview=[];
    foreach($imports as $r){
        $status=(string)($r['status']??'');
        if(!in_array($status,['analyzed','approved','discarded'],true))continue;
        $ai=json_decode((string)($r['ai_json']??''),true);
        if(!is_array($ai))continue;
        $name=trim((string)($ai['name']??''));
        $key=pav_dup_name($name);
        if(!pav_oneclick_valid_name($name)){
            if($status==='analyzed')$needsReview[]=[
                'name'=>$name?:'Nome não identificado · ficha #'.(int)$r['id'],
                'key'=>'incompleto-'.(int)$r['id'],'ids'=>[(int)$r['id']],
                'reason'=>'Nome completo não foi identificado com segurança na leitura inicial.'
            ];
            continue;
        }
        $row=['id'=>(int)$r['id'],'status'=>$status,'name'=>$name,
            'phone'=>pav_dup_phone((string)($ai['phone']??'')),
            'pix'=>pav_dup_pix((string)($ai['pix']??''))];
        $people[$key]['name']??=$name;
        $people[$key]['key']=$key;
        $people[$key]['photos'][]=$row;
    }
    $jobs=[];
    foreach($people as $person){
        $pending=[];$references=[];
        foreach($person['photos'] as $photo){
            if($photo['status']==='analyzed')$pending[]=$photo;
            else $references[]=$photo;
        }
        if(!$pending)continue;
        usort($pending,static fn(array $a,array $b):int=>$a['id']<=>$b['id']);
        usort($references,static fn(array $a,array $b):int=>
            (($a['status']==='approved'?0:1)<=>($b['status']==='approved'?0:1))
            ?:($a['id']<=>$b['id']));
        $all=array_merge($pending,$references);
        $uniquePix=array_values(array_unique(array_filter(array_column($all,'pix'))));
        $uniquePhone=array_values(array_unique(array_filter(array_column($all,'phone'))));
        if(count($uniquePix)>1||count($uniquePhone)>1){
            $needsReview[]=[
                'name'=>$person['name'],'key'=>$person['key'],
                'ids'=>array_column($pending,'id'),
                'reason'=>'As fichas têm telefones ou chaves PIX incompatíveis; possível homônimo.'
            ];
            continue;
        }
        // Nunca deixa uma pendência para trás: grupos com mais de 6 fotos
        // são divididos em partes, reaproveitando uma foto já concluída
        // como referência quando disponível.
        $reference=$references[0]['id']??null;
        $size=$reference!==null?5:6;
        foreach(array_chunk($pending,$size) as $chunk){
            $ids=array_column($chunk,'id');
            if($reference!==null && !in_array($reference,$ids,true))$ids[]=$reference;
            sort($ids,SORT_NUMERIC);
            $jobs[]=['name'=>$person['name'],'key'=>$person['key'],
                'ids'=>$ids,'reason'=>null];
        }
    }
    return ['jobs'=>array_merge($jobs,$needsReview),'safe_candidates'=>count($jobs),
        'initial_review'=>count($needsReview)];
}

/** Botão único: enfileira todos os pendentes, sem executar IA no POST. */
function pav_oneclick_start(int $projectId,string $month): array
{
    pav_access();pav_require_project($projectId);
    if(function_exists('pav_recovery_active')&&pav_recovery_active($projectId))
        throw new RuntimeException('A recuperação dos dois envios está ativa. A fila antiga permanece suspensa.');
    [$start,$end,$month]=pav_period_range($projectId,$month);
    if(pav_closing($projectId,$start,$end))
        throw new RuntimeException('A competência está fechada. Reabra antes de consolidar.');
    $plan=pav_oneclick_plan(pav_imports($projectId,$month));
    $db=adm_db();$added=0;
    foreach($plan['jobs'] as $item){
        $ids=array_values(array_unique(array_map('intval',$item['ids'])));
        sort($ids,SORT_NUMERIC);
        $fingerprint=hash('sha256',implode('|',[$item['key'],$start,$end,implode(',',$ids)]));
        $initial=$item['reason']===null?'queued':'review';
        $stmt=$db->prepare("INSERT IGNORE INTO pavibem_group_ai_jobs
            (project_id,reference_month,group_key,group_name,source_ids_json,source_hash,
             status,reason,created_at,updated_at)
            VALUES(?,?,?,?,?,?,?,?,NOW(),NOW())");
        $stmt->execute([$projectId,$month.'-01',$item['key'],$item['name'],
            json_encode($ids,JSON_THROW_ON_ERROR),$fingerprint,$initial,$item['reason']]);
        $added+=(int)$stmt->rowCount();
    }
    // Evita concorrência entre a antiga aprovação por ficha e a reanálise
    // por pessoa. Não altera o estado das fichas nem dos pagamentos.
    adm_set_setting('pavibem_oneclick_priority_'.$projectId,true,'bool');
    adm_audit('pavibem_oneclick_batch_started','pavibem_project',(string)$projectId,
        ['month'=>$month,'new_jobs'=>$added,'planned'=>count($plan['jobs']),
         'initial_review'=>$plan['initial_review']]);
    return ['added'=>$added,'planned'=>count($plan['jobs']),
        'initial_review'=>$plan['initial_review']];
}

function pav_oneclick_priority(int $projectId): bool
{
    return $projectId>0 && adm_setting('pavibem_oneclick_priority_'.$projectId,false)===true;
}

/** Identifica a causa real da não consolidação, sem expor PIX ou telefone. */
function pav_oneclick_reason_category(string $reason,bool $proposal=false): array
{
    $reason=trim($reason);
    if(preg_match('/telefone|chaves? PIX|hom[oô]nimo|identidade|outro nome|nome completo/ui',$reason))
        return ['key'=>'identity','label'=>'Identidade ou contato divergente'];
    if(preg_match('/per[ií]odo|fora do intervalo|fora do per[ií]odo|compet[eê]ncia fechada/ui',$reason))
        return ['key'=>'period','label'=>'Período de trabalho incompatível'];
    if(preg_match('/Gemini|HTTP \d+|cURL|modelo|JSON|estruturad|não retornou|n[aã]o conseguiu reanalisar|API |timeout|imagem|fotografia|arquivo|limite de 22 MB/ui',$reason))
        return ['key'=>'technical','label'=>'Erro na releitura da IA ou do arquivo'];
    if(preg_match('/lan[cç]amentos DIFERENTES|j[aá] possui|di[aá]ria j[aá] registrada/ui',$reason))
        return ['key'=>'ledger','label'=>'Diferença com lançamento já aprovado'];
    if(preg_match('/fun[cç][aã]o|cargo|di[aá]ria tabelada/ui',$reason))
        return ['key'=>'role','label'=>'Função não identificada'];
    if(preg_match('/conflit|divergen|horas extras|presen[cç]a|falta|n[aã]o confirmou|incert|d[uú]vida|nenhuma data|n[aã]o identificou|n[aã]o foi encontrado antes/ui',$reason))
        return ['key'=>'uncertain','label'=>'Datas ou presença exigem conferência'];
    return ['key'=>$proposal?'uncertain':'technical',
        'label'=>$proposal?'Leitura com observações para conferir':'Erro sem proposta de IA'];
}

/**
 * Proteção contra desperdiçar a cota da IA: após três grupos processados
 * consecutivos sem nenhum sucesso na mesma obra e competência, suspende
 * SOMENTE as tarefas Pavibem em fila. Não afeta outros módulos ou o cron.
 */
function pav_oneclick_protect_repeated_failures(): ?array
{
    $recent=pav_all("SELECT project_id,reference_month,status,result_json,reason,completed_at
        FROM pavibem_group_ai_jobs
        WHERE attempts>0 AND status IN ('done','review')
        ORDER BY completed_at DESC,id DESC LIMIT 3");
    if(count($recent)!==3)return null;
    $pid=(int)$recent[0]['project_id'];
    $month=(string)$recent[0]['reference_month'];
    foreach($recent as $row){
        if((int)$row['project_id']!==$pid ||
           (string)$row['reference_month']!==$month ||
           (string)$row['status']!=='review')return null;
    }
    $lastReset=(string)adm_setting('pavibem_oneclick_guard_reset_'.$pid.'_'.substr($month,0,7),'1970-01-01 00:00:00');
    if($lastReset!=='1970-01-01 00:00:00'){
        foreach($recent as $row){
            if((string)$row['completed_at']<=$lastReset)return null;
        }
    }
    $stmt=adm_db()->prepare("UPDATE pavibem_group_ai_jobs SET status='paused',
        reason='Pausa de segurança: três grupos seguidos sem conclusão. Consulte o diagnóstico do lote.',
        updated_at=NOW()
        WHERE project_id=? AND reference_month=? AND status='queued'");
    $stmt->execute([$pid,$month]);
    if($stmt->rowCount()===0)return null;
    $out=['project_id'=>$pid,'month'=>substr($month,0,7),'paused'=>(int)$stmt->rowCount(),
        'reason'=>(string)$recent[0]['reason']];
    adm_audit('pavibem_oneclick_safety_pause','pavibem_project',(string)$pid,$out);
    return $out;
}

/** Testa um grupo suspenso após conferir/corrigir a causa da falha. */
function pav_oneclick_resume_test(int $projectId,string $month): int
{
    pav_access();pav_require_project($projectId);
    [,,$normalized]=pav_period_range($projectId,$month);
    $db=adm_db();$db->beginTransaction();
    try{
        $row=pav_one("SELECT id FROM pavibem_group_ai_jobs WHERE project_id=?
            AND reference_month=? AND status='paused' ORDER BY id LIMIT 1 FOR UPDATE",
            [$projectId,$normalized.'-01']);
        if(!$row){$db->commit();return 0;}
        $db->prepare("UPDATE pavibem_group_ai_jobs SET status='queued',
            reason=NULL,updated_at=NOW() WHERE id=? AND status='paused'")
            ->execute([(int)$row['id']]);
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    adm_set_setting('pavibem_oneclick_guard_reset_'.$projectId.'_'.$normalized,
        date('Y-m-d H:i:s'));
    return (int)$row['id'];
}

/** Contadores e exceções somente desta obra/competência. */
function pav_oneclick_status(int $projectId,string $month): array
{
    pav_access();pav_require_project($projectId);
    [,,$month]=pav_period_range($projectId,$month);
    $rows=pav_all("SELECT id,group_name,group_key,status,reason,new_days,repeated_days,
        source_ids_json,CASE WHEN result_json IS NULL THEN 0 ELSE 1 END AS has_proposal,
        updated_at FROM pavibem_group_ai_jobs
        WHERE project_id=? AND reference_month=? ORDER BY id DESC",
        [$projectId,$month.'-01']);
    $status=['total'=>count($rows),'queued'=>0,'paused'=>0,'processing'=>0,'done'=>0,'review'=>0,
        'new_days'=>0,'repeated_days'=>0,'issues'=>[],'groups'=>[],
        'diagnostics'=>[],'processed_reviews'=>0,'technical_errors'=>0];
    foreach($rows as $row){
        $key=(string)$row['status'];if(isset($status[$key]))$status[$key]++;
        $status['new_days']+=(int)$row['new_days'];
        $status['repeated_days']+=(int)$row['repeated_days'];
        if($key==='review'){
            $category=pav_oneclick_reason_category((string)($row['reason']??''),(bool)$row['has_proposal']);
            $code=$category['key'];
            if(!isset($status['diagnostics'][$code]))
                $status['diagnostics'][$code]=['label'=>$category['label'],'count'=>0,'example'=>''];
            $status['diagnostics'][$code]['count']++;
            if($status['diagnostics'][$code]['example']==='')
                $status['diagnostics'][$code]['example']=mb_substr((string)$row['reason'],0,180);
            if($code==='technical')$status['technical_errors']++;
        }
        if($key==='review'&&count($status['issues'])<45){
            $ids=(array)json_decode((string)$row['source_ids_json'],true);
            $status['issues'][]=['id'=>(int)$row['id'],'name'=>(string)$row['group_name'],
                'reason'=>(string)$row['reason'],'photos'=>count($ids),
                'first_photo'=>(int)($ids[0]??0),
                'has_proposal'=>(bool)$row['has_proposal']];
        }
    }
    $status['finished']=$status['total']>0&&$status['queued']===0&&$status['processing']===0&&$status['paused']===0;
    $status['diagnostics']=array_values($status['diagnostics']);
    usort($status['diagnostics'],static fn(array $a,array $b):int=>$b['count']<=>$a['count']);
    return $status;
}

function pav_oneclick_review_proposal(int $projectId,string $month,int $jobId): array
{
    pav_access();pav_require_project($projectId);
    [,,$month]=pav_period_range($projectId,$month);
    $job=pav_one("SELECT * FROM pavibem_group_ai_jobs
        WHERE id=? AND project_id=? AND reference_month=?",[$jobId,$projectId,$month.'-01']);
    if(!$job || (string)$job['status']!=='review')
        throw new RuntimeException('A proposta não está disponível para revisão.');
    $result=json_decode((string)($job['result_json']??''),true);
    if(!is_array($result)||empty($result['days']))
        throw new RuntimeException('Este grupo não tem proposta segura para edição. Verifique as fotos originais.');
    $result['job_id']=$jobId;
    return $result;
}

/**
 * Não permite que a nova leitura apague datas válidas da leitura anterior
 * ainda PENDENTE. A IA pode corrigir formatos e repetições, mas diferenças
 * sobre datas ou presença ficam para a conferência humana.
 */
function pav_oneclick_lost_days(array $sources,array $proposal,string $start,string $end): array
{
    $new=[];
    foreach((array)($proposal['days']??[]) as $day)
        if(is_array($day)&&isset($day['date']))$new[(string)$day['date']]=$day;
    $warnings=[];
    foreach($sources as $source){
        if((string)($source['status']??'')!=='analyzed')continue;
        $id=(int)$source['id'];
        $seen=[];
        foreach((array)($source['data']['days']??[]) as $day){
            if(!is_array($day))continue;
            $date=pav_auto_normalize_date((string)($day['date']??''),$start,$end);
            if(!$date||$date<$start||$date>$end||isset($seen[$date]))continue;
            $seen[$date]=true;
            if(!isset($new[$date])){
                $warnings[]='Ficha #'.$id.': o dia '.$date.
                    ' foi encontrado antes, mas a nova IA não o confirmou. Conferir para não perder diária.';
                continue;
            }
            $oldAbsent=(string)($day['day_type']??'normal')==='absence';
            $newAbsent=(string)($new[$date]['day_type']??'normal')==='absence';
            if($oldAbsent!==$newAbsent)
                $warnings[]='Ficha #'.$id.': a presença/falta de '.$date.
                    ' mudou entre as leituras. Conferir antes de contabilizar.';
        }
    }
    return array_values(array_unique($warnings));
}

/**
 * Tarefa por ciclo de cron (até 6 fotografias).
 * Só aplica um grupo quando a releitura NÃO contém dúvidas ou conflitos e
 * todas as imagens têm datas legíveis. Outros grupos ficam em revisão pronta.
 */
function pav_oneclick_process_next(?callable $reader=null): ?array
{
    pav_access();
    $db=adm_db();
    // Detecção de falhas repetidas antes de consumir a próxima chamada Gemini.
    $guard=pav_oneclick_protect_repeated_failures();
    if($guard!==null)
        return ['status'=>'paused','reason'=>'Três grupos consecutivos sem conclusão',
            'paused'=>(int)$guard['paused']];
    // Recuperação de interrupções: o cron central é protegido por GET_LOCK.
    $db->exec("UPDATE pavibem_group_ai_jobs SET status=IF(attempts<2,'queued','review'),
        reason='A análise foi interrompida. Execute novamente ou confira o grupo.',
        updated_at=NOW()
        WHERE status='processing' AND started_at<DATE_SUB(NOW(),INTERVAL 12 MINUTE)");
    $db->beginTransaction();
    try{
        $st=$db->query("SELECT * FROM pavibem_group_ai_jobs
            WHERE status='queued' ORDER BY id ASC LIMIT 1 FOR UPDATE");
        $job=$st->fetch(PDO::FETCH_ASSOC);
        if(!$job){$db->commit();return null;}
        $db->prepare("UPDATE pavibem_group_ai_jobs
            SET status='processing',attempts=attempts+1,started_at=NOW(),updated_at=NOW()
            WHERE id=? AND status='queued'")->execute([(int)$job['id']]);
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    $id=(int)$job['id'];$pid=(int)$job['project_id'];
    $month=substr((string)$job['reference_month'],0,7);
    $selected=(array)json_decode((string)$job['source_ids_json'],true);
    $proposal=null;$saved=null;$reason=null;$review=false;
    try{
        $source=pav_group_sources($pid,$month,(string)$job['group_key'],$selected,true);
        $proposal=pav_group_preview($pid,$month,(string)$job['group_key'],
            $reader,$selected,true);
        $warnings=array_values(array_filter((array)($proposal['warnings']??[]),
            static fn(string $message):bool=>
                !str_contains($message,'repetida na leitura; mantida uma única vez')));
        $lost=pav_oneclick_lost_days($source['sources'],$proposal,
            $source['period_start'],$source['period_end']);
        if($lost){
            $warnings=array_merge($warnings,$lost);
            $proposal['warnings']=array_values(array_unique(array_merge(
                (array)$proposal['warnings'],$lost)));
        }
        if(empty($proposal['days']))$reason='A IA não confirmou nenhuma data com segurança.';
        elseif($warnings)$reason=implode(' | ',array_slice($warnings,0,3));
        elseif((int)($proposal['conflicts']??0)>0)$reason='Fotografias com dias ou horas divergentes.';
        else{
            $post=[
                'group_confirm'=>'AUTOMATICO_SEGURO',
                'group_key'=>(string)$job['group_key'],
                'source_ids'=>$selected,
                'day_date'=>[],'day_type'=>[],'day_fraction'=>[],
                'day_extra_hours'=>[],'day_note'=>[]
            ];
            foreach($proposal['days'] as $day){
                $post['day_date'][]=(string)$day['date'];
                $post['day_type'][]=(string)($day['day_type']??'normal');
                $post['day_fraction'][]=$day['fraction']??1;
                $post['day_extra_hours'][]=$day['extra_hours']??0;
                $post['day_note'][]=(string)($day['note']??'');
            }
            $saved=pav_group_save($pid,$month,$post);
        }
    }catch(Throwable $e){
        $reason=$e->getMessage();
    }
    $review=$saved===null;
    // Falhas temporárias de API não exigem novo clique: o próximo ciclo
    // faz no máximo uma tentativa adicional, sem novo lançamento prematuro.
    $retry=$review && (int)($job['attempts']??0)<2 &&
        preg_match('/HTTP (429|500|502|503|504)|tempo esgotado|timeout/ui',(string)$reason);
    $finalStatus=$retry?'queued':($review?'review':'done');
    $resultJson=$proposal===null?null:json_encode($proposal,
        JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    $stmt=$db->prepare("UPDATE pavibem_group_ai_jobs SET status=?,reason=?,result_json=?,
        new_days=?,repeated_days=?,completed_at=NOW(),updated_at=NOW()
        WHERE id=? AND status='processing'");
    $stmt->execute([$finalStatus,($review?mb_substr((string)$reason,0,980):null),
        $resultJson,(int)($saved['new_days']??0),(int)($saved['repeated_days']??0),$id]);
    // Uma prova de conclusão confirma o funcionamento, liberando os grupos
    // parados automaticamente para seguir a mesma fila, sem outro clique.
    if($finalStatus==='done'){
        $db->prepare("UPDATE pavibem_group_ai_jobs SET status='queued',
            reason=NULL,updated_at=NOW()
            WHERE project_id=? AND reference_month=? AND status='paused'")
            ->execute([$pid,$month.'-01']);
    }
    $summary=['id'=>$id,'status'=>$finalStatus,
        'images'=>count($selected),'new_days'=>(int)($saved['new_days']??0),
        'repeated_days'=>(int)($saved['repeated_days']??0),
        'reason'=>$review?mb_substr((string)$reason,0,150):null];
    adm_audit('pavibem_oneclick_group_processed','pavibem_group_ai_job',(string)$id,$summary);
    return $summary;
}

/** Marca exceção concluída quando usuário salva proposta pelo fluxo manual. */
function pav_oneclick_mark_review_saved(int $projectId,string $month,int $jobId,
    string $groupKey,array $sourceIds): void
{
    pav_access();pav_require_project($projectId);
    if($jobId<1)return;
    [,,$month]=pav_period_range($projectId,$month);
    $job=pav_one("SELECT id,group_key,source_ids_json FROM pavibem_group_ai_jobs
        WHERE id=? AND project_id=? AND reference_month=? AND status='review'",
        [$jobId,$projectId,$month.'-01']);
    if(!$job)return;
    $expected=(array)json_decode((string)$job['source_ids_json'],true);
    $actual=array_values(array_unique(array_map('intval',$sourceIds)));
    sort($expected,SORT_NUMERIC);sort($actual,SORT_NUMERIC);
    if(pav_dup_name($groupKey)!==(string)$job['group_key'] || $expected!==$actual)
        return; // Nunca falhar DEPOIS do salvamento transacional já concluído.
    adm_db()->prepare("UPDATE pavibem_group_ai_jobs
        SET status='done',reason=NULL,completed_at=NOW(),updated_at=NOW()
        WHERE id=? AND project_id=? AND reference_month=? AND status='review'")
        ->execute([$jobId,$projectId,$month.'-01']);
}
