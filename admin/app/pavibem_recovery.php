<?php
declare(strict_types=1);

/**
 * Recuperação dos dois envios de fotografias Pavibem.
 * Não apaga arquivos, não altera dias, pagamentos ou cadastro de funcionário.
 * Somente fichas "analyzed" integralmente cobertas por OUTRA foto conservada
 * ou por dias já aprovados podem mudar para "discarded".
 */
function pav_recovery_active(int $projectId): bool
{
    return $projectId>0 && (bool)adm_setting('pavibem_recovery_active_'.$projectId,false);
}

function pav_recovery_identity(array $left,array $right): bool
{
    $a=pav_dup_name((string)($left['name']??''));
    $b=pav_dup_name((string)($right['name']??''));
    if($a!==$b||!pav_oneclick_valid_name($a))return false;
    $ra=function_exists('pav_auto_canonical_role')
        ?pav_auto_canonical_role((string)($left['role_name']??'')):null;
    $rb=function_exists('pav_auto_canonical_role')
        ?pav_auto_canonical_role((string)($right['role_name']??'')):null;
    if($ra!==null && $rb!==null && $ra!==$rb)return false;
    foreach(['pix','phone'] as $field){
        $normalize=$field==='pix'?'pav_dup_pix':'pav_dup_phone';
        $v1=$normalize((string)($left[$field]??''));
        $v2=$normalize((string)($right[$field]??''));
        if($v1!=='' && $v2!=='' && $v1!==$v2)return false;
    }
    return true;
}

/** Leitura completa obrigatória: um único dia ilegível impede descarte automático. */
function pav_recovery_valid_days(array $ai,string $start,string $end): ?array
{
    if(!empty($ai['uncertainties']))return null;
    $raw=(array)($ai['days']??[]);
    if(!$raw || count($raw)>70)return null;
    $days=[];
    foreach($raw as $day){
        if(!is_array($day))return null;
        $date=pav_auto_normalize_date($day['date']??'',$start,$end);
        if($date===null||$date<$start||$date>$end||isset($days[$date]))return null;
        $class=pav_dup_day_class($date,(string)($day['day_type']??'normal'));
        $fraction=pav_dup_numeric($day['fraction']??1);
        $hours=pav_dup_numeric($day['extra_hours']??0);
        if($class===null||$fraction===null||$hours===null||
           $fraction<0||$fraction>2||$hours<0||$hours>24)return null;
        if($class==='absence'){$fraction=0.0;$hours=0.0;}
        $days[$date]=['date'=>$date,'day_type'=>$class,'fraction'=>$fraction,
            'extra_hours'=>$hours,'note'=>(string)($day['note']??'')];
    }
    ksort($days,SORT_STRING);
    return $days;
}

function pav_recovery_covers(array $keep,array $candidate,string $start,string $end): bool
{
    if(!pav_recovery_identity($keep,$candidate))return false;
    $main=pav_recovery_valid_days($keep,$start,$end);
    $other=pav_recovery_valid_days($candidate,$start,$end);
    if($main===null||$other===null)return false;
    if(count($other)>count($main))return false;
    foreach($other as $date=>$day){
        if(!isset($main[$date]))return false;
        $first=$main[$date];
        if($day['day_type']!==$first['day_type']||
           !pav_dup_number_equal($day['fraction'],$first['fraction'])||
           !pav_dup_number_equal($day['extra_hours'],$first['extra_hours']))return false;
        // Nunca descartar um comentário específico que só esteja na foto secundária.
        $note=pav_dup_text((string)$day['note']);
        if($note!==''&&$note!==pav_dup_text((string)$first['note']))return false;
    }
    foreach(['reported_days','reported_total','daily_rate'] as $field){
        $a=pav_dup_numeric($keep[$field]??null);
        $b=pav_dup_numeric($candidate[$field]??null);
        if($a!==null&&$b!==null&&abs($a-$b)>0.005)return false;
    }
    $note=pav_dup_text((string)($candidate['notes']??''));
    if($note!==''&&$note!==pav_dup_text((string)($keep['notes']??'')))return false;
    return true;
}

/** Apenas comparação local de dados lidos; não usa cota Gemini. */
function pav_recovery_plan(array $imports,array $ledger,string $start,string $end,
    array $verified=[]): array
{
    $docs=[];$groups=[];$ledgerByName=[];$ledgerIds=[];
    foreach($ledger as $day){
        $key=pav_dup_name((string)($day['name']??''));
        $date=(string)($day['work_date']??'');
        if($key!==''&&$date!=='')$ledgerByName[$key][$date]=true;
        if(isset($day['import_id'])&&(int)$day['import_id']>0)$ledgerIds[(int)$day['import_id']]=true;
    }
    foreach($imports as $row){
        if(!in_array((string)($row['status']??''),['analyzed','approved','discarded',
            'uploaded','processing','error'],true))continue;
        $ai=json_decode((string)($row['ai_json']??''),true);
        $ai=is_array($ai)?$ai:[];
        $name=trim((string)($ai['name']??''));
        $key=pav_dup_name($name);
        $id=(int)$row['id'];
        $valid=pav_oneclick_valid_name($name);
        $docs[$id]=['id'=>$id,'status'=>(string)$row['status'],
            'ai'=>$ai,'key'=>$key,'name'=>$name,'valid_name'=>$valid,
            'days'=>pav_recovery_valid_days($ai,$start,$end),
            'created_at'=>(string)($row['created_at']??''),
            'file_sha256'=>(string)($row['file_sha256']??'')];
        $group=$valid?$key:'__unidentified_'.$id;
        $groups[$group]['name']??=$valid?$name:'Ficha #'.$id.' · sem nome seguro';
        $groups[$group]['ids'][]=$id;
    }
    // Nomes iguais com dois contatos públicos incompatíveis não podem
    // resultar em descarte: podem ser homônimos ou leitura manuscrita incorreta.
    $ambiguous=[];
    $contacts=[];
    foreach($docs as $doc){
        if(!$doc['valid_name'])continue;
        foreach(['pix','phone'] as $field){
            $fn=$field==='pix'?'pav_dup_pix':'pav_dup_phone';
            $value=$fn((string)($doc['ai'][$field]??''));
            if($value!=='')$contacts[$doc['key']][$field][$value]=true;
        }
    }
    foreach($contacts as $key=>$values)
        if(count($values['pix']??[])>1||count($values['phone']??[])>1)
            $ambiguous[$key]=true;
    // Os mais completos são preservados, independentemente de qual envio vieram.
    $kept=array_values(array_filter($docs,static fn(array $r):bool=>$r['status']==='approved'));
    $candidates=array_values(array_filter($docs,static fn(array $r):bool=>$r['status']==='analyzed'));
    usort($candidates,static fn(array $a,array $b):int=>
        count($b['days']??[])<=>count($a['days']??[]) ?: $a['id']<=>$b['id']);
    $keeperRows=$kept;$archive=[];$new=[];$review=[];$coveredByLedger=[];
    foreach($candidates as $row){
        $id=$row['id'];$ai=$row['ai'];
        if(!$row['valid_name']||$row['days']===null||isset($ambiguous[$row['key']])){
            $review[$id]=['id'=>$id,'name'=>$row['name']?:'Não identificado',
                'reason'=>!$row['valid_name']?'Nome completo não identificado':
                  (isset($ambiguous[$row['key']])
                   ?'Nome igual com PIX ou telefone divergente: confira identidade'
                   :'Datas ilegíveis, fora do período ou leitura IA incerta'),
                'group'=>$row['key'],'created_at'=>$row['created_at']];
            $keeperRows[]=$row;continue;
        }
        // Cobertura aprovada é mais forte que a transcrição de uma das fotos.
        if(isset($verified[$id])){
            $match=$verified[$id];
            if(isset($ledgerIds[(int)($match['source_import_id']??0)])){
                $archive[$id]=['id'=>$id,'keep_id'=>(int)$match['source_import_id'],
                    'name'=>$row['name'],'days'=>count($row['days']),
                    'reason'=>'Todos os dias já estão aprovados','created_at'=>$row['created_at']];
                continue;
            }
        }
        $keeper=null;
        foreach($keeperRows as $other){
            if($other['key']!==$row['key'] || $other['id']===$id)continue;
            if(pav_recovery_covers($other['ai'],$ai,$start,$end)){
                $keeper=$other;break;
            }
        }
        if($keeper!==null){
            $archive[$id]=['id'=>$id,'keep_id'=>$keeper['id'],
                'name'=>$row['name'],'days'=>count($row['days']),
                'reason'=>'Mesmas datas e dados cobertos pela ficha principal',
                'created_at'=>$row['created_at']];
            continue;
        }
        $notOnLedger=array_values(array_diff(array_keys($row['days']),
            array_keys($ledgerByName[$row['key']]??[])));
        $new[$id]=['id'=>$id,'name'=>$row['name'],'dates'=>$notOnLedger,
            'days'=>count($row['days']),'created_at'=>$row['created_at'],
            'reason'=>$notOnLedger?'Possui datas ainda não cadastradas':
                'Não é cópia integral confirmada; manter para conferir'];
        $keeperRows[]=$row;
    }
    // A ficha que trazia os dias faltantes permanece; uma segunda foto mais
    // completa nunca é descartada apenas porque o nome é o mesmo.
    $groupsOut=[];
    foreach($groups as $key=>$grp){
        $ids=$grp['ids'];sort($ids,SORT_NUMERIC);
        $groupsOut[]=['key'=>$key,'name'=>$grp['name'],'ids'=>$ids,
            'photos'=>count($ids),'duplicates'=>count(array_intersect($ids,array_keys($archive))),
            'new'=>count(array_intersect($ids,array_keys($new))),
            'review'=>count(array_intersect($ids,array_keys($review)))];
    }
    usort($groupsOut,static fn(array $a,array $b):int=>
        $b['photos']<=>$a['photos'] ?:strcmp($a['name'],$b['name']));
    return ['archive'=>$archive,'new'=>$new,'review'=>$review,
        'groups'=>$groupsOut,'total_photos'=>count($docs),
        'safe_count'=>count($archive),'keep_count'=>count($new),
        'review_count'=>count($review),
        'new_unique_dates'=>count(array_unique(array_merge(...array_map(
            static fn(array $x):array=>array_map(
                static fn(string $d):string=>pav_dup_name($x['name']).'@'.$d,
                $x['dates']),array_values($new)))))];
}

/** Impressão digital do estado comparado; aplicação falha se algo mudou. */
function pav_recovery_fingerprint(array $imports,array $ledger,string $start,string $end): string
{
    $photos=[];
    foreach($imports as $row)$photos[]=[
        (int)$row['id'],(string)($row['status']??''),
        hash('sha256',(string)($row['ai_json']??'')),
        (string)($row['file_sha256']??''),(string)($row['created_at']??'')
    ];
    usort($photos,static fn(array $a,array $b):int=>$a[0]<=>$b[0]);
    $days=[];
    foreach($ledger as $r)$days[]=[
        (int)($r['id']??0),(int)($r['worker_id']??0),
        (int)($r['import_id']??0),(string)($r['work_date']??''),
        (string)($r['day_type']??''),(string)($r['fraction']??''),
        (string)($r['extra_hours']??'')
    ];
    usort($days,static fn(array $a,array $b):int=>$a[0]<=>$b[0]);
    return hash('sha256',json_encode([$start,$end,$photos,$days],
        JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}

function pav_recovery_preview(int $projectId,string $month): array
{
    pav_access();pav_require_project($projectId);
    [$start,$end,$month]=pav_period_range($projectId,$month);
    $imports=pav_imports($projectId,$month);
    $ledger=pav_all("SELECT d.*,w.name,w.phone,w.pix,w.role_name
        FROM pavibem_days d JOIN pavibem_workers w ON w.id=d.worker_id
        WHERE d.project_id=? AND d.work_date BETWEEN ? AND ?",
        [$projectId,$start,$end]);
    $verified=pav_dup_verified_preview($projectId,$month,$imports);
    $plan=pav_recovery_plan($imports,$ledger,$start,$end,$verified);
    $plan['snapshot']=pav_recovery_fingerprint($imports,$ledger,$start,$end);
    $plan['active']=pav_recovery_active($projectId);
    return $plan;
}

/** Congela a fila existente antes de preparar ou aplicar qualquer descarte. */
function pav_recovery_begin(int $projectId,string $month): array
{
    pav_access();pav_require_project($projectId);
    [$start,$end,$month]=pav_period_range($projectId,$month);
    if(pav_closing($projectId,$start,$end))
        throw new RuntimeException('Competência fechada. Reabra antes de recuperar fichas.');
    // Primeiro impede qualquer nova aprovação automática da obra.
    adm_set_setting('pavibem_recovery_active_'.$projectId,true,'bool');
    $db=adm_db();$db->beginTransaction();
    try{
        $st=$db->prepare("SELECT id FROM pavibem_projects WHERE id=? FOR UPDATE");
        $st->execute([$projectId]);
        if(!$st->fetchColumn())throw new RuntimeException('Obra não encontrada.');
        $st=$db->prepare("UPDATE pavibem_group_ai_jobs SET status='paused',
            reason='Pausada para recuperação dos uploads duplicados',
            updated_at=NOW() WHERE project_id=? AND status IN ('queued','processing')");
        $st->execute([$projectId]);
        $paused=(int)$st->rowCount();
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    adm_audit('pavibem_recovery_started','pavibem_project',(string)$projectId,
        ['reference_month'=>$month,'paused_jobs'=>$paused]);
    return ['paused'=>$paused,'active'=>true];
}

/** Arquiva APENAS repetições 100% verificadas em prévia recente. */
function pav_recovery_apply(int $projectId,string $month,string $snapshot,string $confirm): array
{
    pav_access();pav_require_project($projectId);
    if($confirm!=='ARQUIVAR_SOMENTE_COMPROVADAS')
        throw new RuntimeException('Confirmação de recuperação inválida.');
    if(!pav_recovery_active($projectId))
        throw new RuntimeException('Primeiro suspenda a fila e prepare a comparação.');
    [$start,$end,$month]=pav_period_range($projectId,$month);
    if(pav_closing($projectId,$start,$end))
        throw new RuntimeException('Competência fechada. Nenhuma ficha foi alterada.');
    $db=adm_db();$db->beginTransaction();$archived=[];
    try{
        $st=$db->prepare("SELECT id FROM pavibem_projects WHERE id=? FOR UPDATE");
        $st->execute([$projectId]);
        if(!$st->fetchColumn())throw new RuntimeException('Obra não encontrada.');
        $st=$db->prepare("SELECT * FROM pavibem_imports
            WHERE project_id=? AND reference_month=? AND status<>'reset' FOR UPDATE");
        $st->execute([$projectId,$month.'-01']);
        $imports=$st->fetchAll(PDO::FETCH_ASSOC);
        $ledger=pav_all("SELECT d.*,w.name,w.phone,w.pix,w.role_name
            FROM pavibem_days d JOIN pavibem_workers w ON w.id=d.worker_id
            WHERE d.project_id=? AND d.work_date BETWEEN ? AND ? FOR UPDATE",
            [$projectId,$start,$end]);
        if(!hash_equals(pav_recovery_fingerprint($imports,$ledger,$start,$end),$snapshot))
            throw new RuntimeException('As fichas ou diárias mudaram após a simulação. Atualize a prévia; nada foi arquivado.');
        $verified=pav_dup_verified_preview($projectId,$month,$imports);
        $plan=pav_recovery_plan($imports,$ledger,$start,$end,$verified);
        $byId=[];foreach($imports as $row)$byId[(int)$row['id']]=$row;
        $insert=$db->prepare("INSERT INTO pavibem_recovery_archives
            (project_id,reference_month,import_id,kept_import_id,ai_sha256,
             original_status,created_at)
            VALUES(?,?,?,?,?,'analyzed',NOW())");
        $update=$db->prepare("UPDATE pavibem_imports SET status='discarded',updated_at=NOW()
            WHERE id=? AND project_id=? AND reference_month=? AND status='analyzed'");
        foreach($plan['archive'] as $id=>$match){
            $source=$byId[(int)$id]??null;
            $keeper=$byId[(int)$match['keep_id']]??null;
            if(!$source || !$keeper || $keeper['status']==='discarded')
                throw new RuntimeException('A origem de uma ficha repetida mudou. Nenhum arquivo foi alterado.');
            if(pav_one("SELECT id FROM pavibem_days WHERE project_id=? AND import_id=? LIMIT 1",
                    [$projectId,(int)$id]))
                throw new RuntimeException('Ficha com diárias vinculadas nunca pode ser arquivada.');
            $insert->execute([$projectId,$month.'-01',(int)$id,(int)$match['keep_id'],
                hash('sha256',(string)($source['ai_json']??''))]);
            $update->execute([(int)$id,$projectId,$month.'-01']);
            if($update->rowCount()!==1)
                throw new RuntimeException('Uma ficha mudou durante o arquivamento.');
            $archived[]=['id'=>(int)$id,'kept_id'=>(int)$match['keep_id']];
        }
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    adm_audit('pavibem_recovery_duplicates_archived','pavibem_project',(string)$projectId,
        ['reference_month'=>$month,'pairs'=>$archived,'linked_days_deleted'=>0]);
    return ['archived'=>count($archived),'pairs'=>$archived,'new_preserved'=>count($plan['new']),
        'needs_review'=>count($plan['review']),'days_deleted'=>0];
}

/** Desfaz somente um arquivamento desta função, sem tocar no cadastro ou diárias. */
function pav_recovery_restore(int $projectId,string $month,int $id): void
{
    pav_access();pav_require_project($projectId);
    if($id<1)throw new RuntimeException('Ficha inválida.');
    [,,$month]=pav_period_range($projectId,$month);
    $db=adm_db();$db->beginTransaction();
    try{
        $st=$db->prepare("SELECT * FROM pavibem_recovery_archives
            WHERE project_id=? AND reference_month=? AND import_id=?
              AND restored_at IS NULL FOR UPDATE");
        $st->execute([$projectId,$month.'-01',$id]);
        $record=$st->fetch(PDO::FETCH_ASSOC);
        if(!$record)throw new RuntimeException('Não há arquivamento recuperável para esta ficha.');
        $st=$db->prepare("SELECT * FROM pavibem_imports WHERE id=? AND project_id=? FOR UPDATE");
        $st->execute([$id,$projectId]);
        $sheet=$st->fetch(PDO::FETCH_ASSOC);
        if(!$sheet || $sheet['status']!=='discarded' ||
           !hash_equals((string)$record['ai_sha256'],
                hash('sha256',(string)($sheet['ai_json']??''))))
            throw new RuntimeException('A ficha mudou desde o arquivamento. Restauração automática bloqueada.');
        if(pav_one("SELECT id FROM pavibem_days WHERE project_id=? AND import_id=? LIMIT 1",
                [$projectId,$id]))
            throw new RuntimeException('A ficha agora possui lançamentos; restauração bloqueada.');
        $db->prepare("UPDATE pavibem_imports SET status='analyzed',updated_at=NOW()
            WHERE id=? AND project_id=? AND status='discarded'")
            ->execute([$id,$projectId]);
        $db->prepare("UPDATE pavibem_recovery_archives SET restored_at=NOW() WHERE id=?")
            ->execute([(int)$record['id']]);
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    adm_audit('pavibem_recovery_duplicate_restored','pavibem_import',(string)$id,
        ['project_id'=>$projectId,'month'=>$month]);
}

function pav_recovery_archives(int $projectId,string $month): array
{
    pav_access();pav_require_project($projectId);
    return pav_all("SELECT import_id,kept_import_id,created_at FROM pavibem_recovery_archives
        WHERE project_id=? AND reference_month=? AND restored_at IS NULL
        ORDER BY id DESC LIMIT 100",[$projectId,$month.'-01']);
}
