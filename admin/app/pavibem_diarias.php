<?php
declare(strict_types=1);

/**
 * Pavibem · Diárias e Reembolsos.
 * Isolado do Finance Lab: não escreve em billing_* nem em finance_*.
 */

function pav_access(): void
{
    // O cron central autenticado por token pode executar a conciliação,
    // mas as requisições comuns continuam exigindo sessão administrativa.
    if(defined('COTATIVA_PAVIBEM_WORKER_AUTH') && COTATIVA_PAVIBEM_WORKER_AUTH===true)return;
    $u=adm_user();
    if(!$u){http_response_code(401);throw new RuntimeException('Sessão não autenticada.');}
    if(!in_array(strtolower((string)($u['role']??'')),['administrator','admin','superadmin','owner'],true)){
        http_response_code(403);
        throw new RuntimeException('Acesso restrito à administração financeira da Pavibem.');
    }
}
function pav_e(mixed $value): string {return adm_e((string)($value??''));}
function pav_money(float $value): string {return 'R$ '.number_format($value,2,',','.');}
/** Valores acordados para diárias de prestadores Pavibem; a hora-base usa 8 horas. */
function pav_role_defaults(string $role): ?array
{
    $key=mb_strtolower(trim($role),'UTF-8');
    $key=preg_replace('/\s+/u',' ',$key)??$key;
    $daily=match($key){
        'pedreiro'=>220.0,
        'pintor'=>200.0,
        'ajudante'=>150.0,
        'encarregado'=>350.0,
        default=>null
    };
    return $daily===null?null:['daily_rate'=>$daily,'base_hour'=>round($daily/8,2),
        'extra_hour'=>round(($daily/8)*1.20,2),'extra_percent'=>20];
}
function pav_extra_rate_for_worker(array $worker): ?float
{
    $defaults=pav_role_defaults((string)($worker['role_name']??''));
    if(!$defaults)return null;
    $daily=$worker['daily_rate']!==null?(float)$worker['daily_rate']:(float)$defaults['daily_rate'];
    return round(($daily/8)*1.20,2);
}
function pav_decimal(mixed $value): ?float
{
    if($value===null || trim((string)$value)==='') return null;
    if(is_int($value)||is_float($value)) return round((float)$value,2);
    $s=trim((string)$value);
    $s=preg_replace('/[^\d,.\-]/u','',$s)??'';
    if($s==='')return null;
    if(str_contains($s,','))$s=str_replace(',','. ',str_replace('.','',$s));
    $s=str_replace(' ','',$s);
    if(!is_numeric($s))throw new RuntimeException('Valor numérico inválido.');
    return round((float)$s,2);
}
function pav_date(mixed $value): string
{
    $v=trim((string)$value);
    if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$v))throw new RuntimeException('Data inválida: use dia/mês/ano do calendário.');
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$v);
    if(!$d||$d->format('Y-m-d')!==$v)throw new RuntimeException('Data inválida.');
    return $v;
}
function pav_month(string $month): array
{
    if(!preg_match('/^\d{4}-\d{2}$/',$month))$month=date('Y-m');
    $first=DateTimeImmutable::createFromFormat('!Y-m-d',$month.'-01');
    if(!$first||$first->format('Y-m')!==$month)$first=new DateTimeImmutable('first day of this month');
    return [$first->format('Y-m-d'),$first->format('Y-m-t'),$first->format('Y-m')];
}
function pav_all(string $sql,array $args=[]): array
{
    $st=adm_db()->prepare($sql);$st->execute($args);return $st->fetchAll()?:[];
}
function pav_one(string $sql,array $args=[]): ?array
{
    $st=adm_db()->prepare($sql);$st->execute($args);$row=$st->fetch();return $row?:null;
}
function pav_projects(): array {return pav_all("SELECT * FROM pavibem_projects ORDER BY active DESC,id DESC");}
function pav_workers(): array {return pav_all("SELECT * FROM pavibem_workers ORDER BY active DESC,COALESCE(name,''),id");}
function pav_project(int $id): ?array
{
    return $id>0?pav_one("SELECT * FROM pavibem_projects WHERE id=?",[$id]):null;
}
function pav_worker(int $id): ?array
{
    return $id>0?pav_one("SELECT * FROM pavibem_workers WHERE id=?",[$id]):null;
}
function pav_closing(int $projectId,string $start,string $end): ?array
{
    return pav_one("SELECT * FROM pavibem_closings WHERE project_id=? AND period_start=? AND period_end=? AND status='closed'",[$projectId,$start,$end]);
}
function pav_assert_open(int $projectId,string $date): void
{
    $lock=pav_one("SELECT id FROM pavibem_closings
        WHERE project_id=? AND period_start<=? AND period_end>=? AND status='closed' LIMIT 1",[$projectId,$date,$date]);
    if($lock)throw new RuntimeException('Este período está fechado. Reabra o fechamento antes de alterar lançamentos.');
}
function pav_require_project(int $id): array
{
    $p=pav_project($id);
    if(!$p)throw new RuntimeException('Cadastre ou selecione uma obra primeiro.');
    return $p;
}
function pav_save_project(array $in): int
{
    pav_access();
    $id=max(0,(int)($in['project_id']??0));
    $name=mb_substr(trim((string)($in['name']??'')),0,190);
    $contractor=mb_substr(trim((string)($in['contractor']??'')),0,190);
    $site=mb_substr(trim((string)($in['site_address']??'')),0,255);
    $notes=mb_substr(trim((string)($in['notes']??'')),0,3000);
    if($id>0){
        pav_require_project($id);
        adm_db()->prepare("UPDATE pavibem_projects SET name=?,contractor=?,site_address=?,notes=?,updated_at=NOW() WHERE id=?")
          ->execute([$name?:null,$contractor?:null,$site?:null,$notes?:null,$id]);
    }else{
        adm_db()->prepare("INSERT INTO pavibem_projects(name,contractor,site_address,notes,active,created_at,updated_at)
          VALUES(?,?,?,?,1,NOW(),NOW())")->execute([$name?:null,$contractor?:null,$site?:null,$notes?:null]);
        $id=(int)adm_db()->lastInsertId();
    }
    adm_audit('pavibem_project_saved','pavibem_project',(string)$id);
    return $id;
}
function pav_save_worker(array $in): int
{
    pav_access();
    $id=max(0,(int)($in['worker_id']??0));
    $name=mb_substr(trim((string)($in['name']??'')),0,190);
    $phone=mb_substr(trim((string)($in['phone']??'')),0,80);
    $pix=mb_substr(trim((string)($in['pix']??'')),0,190);
    $role=mb_substr(trim((string)($in['role_name']??'')),0,140);
    $notes=mb_substr(trim((string)($in['notes']??'')),0,2000);
    $rate=pav_decimal($in['daily_rate']??null);
    if($rate===null){$defaults=pav_role_defaults($role);if($defaults)$rate=$defaults['daily_rate'];}
    if($rate!==null&&$rate<0)throw new RuntimeException('Diária não pode ser negativa.');
    if($id===0 && function_exists('pav_dup_identity')){
        foreach(pav_workers() as $existing){
            $match=pav_dup_identity(['name'=>$name,'phone'=>$phone,'pix'=>$pix],$existing);
            if($match && !empty($match['strong']) && empty($in['confirm_separate_person'])){
                throw new RuntimeException('Cadastro semelhante já existente: funcionário #'.(int)$existing['id'].
                    ' — '.(string)($existing['name']??'Sem nome').
                    ' ('.implode(', ',$match['reasons']).'). Edite o cadastro existente ou confirme que são pessoas diferentes.');
            }
        }
    }
    if($id>0){
        if(!pav_worker($id))throw new RuntimeException('Funcionário não encontrado.');
        adm_db()->prepare("UPDATE pavibem_workers SET name=?,phone=?,pix=?,role_name=?,daily_rate=?,notes=?,updated_at=NOW() WHERE id=?")
         ->execute([$name?:null,$phone?:null,$pix?:null,$role?:null,$rate,$notes?:null,$id]);
    }else{
        adm_db()->prepare("INSERT INTO pavibem_workers(name,phone,pix,role_name,daily_rate,notes,created_at,updated_at)
          VALUES(?,?,?,?,?,?,NOW(),NOW())")->execute([$name?:null,$phone?:null,$pix?:null,$role?:null,$rate,$notes?:null]);
        $id=(int)adm_db()->lastInsertId();
    }
    $projectId=(int)($in['project_id']??0);
    if($projectId>0){
        pav_require_project($projectId);
        adm_db()->prepare("INSERT IGNORE INTO pavibem_project_workers(project_id,worker_id,created_at) VALUES(?,?,NOW())")
            ->execute([$projectId,$id]);
    }
    adm_audit('pavibem_worker_saved','pavibem_worker',(string)$id);
    return $id;
}
function pav_save_day(array $in,bool $insertOnly=false): void
{
    pav_access();
    $projectId=(int)($in['project_id']??0);pav_require_project($projectId);
    $workerId=(int)($in['worker_id']??0);$worker=pav_worker($workerId);
    if(!$worker)throw new RuntimeException('Selecione um funcionário válido.');
    $date=pav_date($in['work_date']??'');pav_assert_open($projectId,$date);
    if(!empty($in['month']) && function_exists('pav_period_range')){
        [$periodStart,$periodEnd]=pav_period_range($projectId,(string)$in['month']);
        if($date<$periodStart || $date>$periodEnd)
            throw new RuntimeException('A data está fora do período de trabalho: '.$periodStart.' a '.$periodEnd);
    }
    $type=(string)($in['day_type']??'normal');
    if(!in_array($type,['normal','sunday','holiday','absence'],true))throw new RuntimeException('Tipo de dia inválido.');
    $fraction=pav_decimal($in['fraction']??1);
    if($fraction===null)$fraction=1.0;
    if($fraction<0||$fraction>2)throw new RuntimeException('Fração trabalhada deve ficar entre 0 e 2.');
    $hours=pav_decimal($in['extra_hours']??0)??0.0;
    $rate=pav_decimal($in['extra_hour_rate']??null);
    if($hours>0&&$rate===null)$rate=pav_extra_rate_for_worker($worker);
    if($hours<0||$hours>24||($rate!==null&&$rate<0))throw new RuntimeException('Horas extras inválidas.');
    $note=mb_substr(trim((string)($in['note']??'')),0,500);
    if($type==='absence'){$fraction=0.0;$hours=0.0;$rate=null;}
    $insertSql="INSERT INTO pavibem_days(worker_id,project_id,work_date,day_type,fraction,extra_hours,extra_hour_rate,note,created_at,updated_at)
       VALUES(?,?,?,?,?,?,?,?,NOW(),NOW())";
    if(!$insertOnly)$insertSql.=" ON DUPLICATE KEY UPDATE day_type=VALUES(day_type),fraction=VALUES(fraction),
       extra_hours=VALUES(extra_hours),extra_hour_rate=VALUES(extra_hour_rate),
       note=VALUES(note),updated_at=NOW()";
    // Importações aprovadas usam INSERT estrito: nunca podem sobrescrever uma data existente.
    adm_db()->prepare($insertSql)->execute([$workerId,$projectId,$date,$type,$fraction,$hours,$rate,$note?:null]);
    adm_db()->prepare("INSERT IGNORE INTO pavibem_project_workers(project_id,worker_id,created_at) VALUES(?,?,NOW())")
        ->execute([$projectId,$workerId]);
    adm_audit('pavibem_day_saved','pavibem_worker',(string)$workerId,['project_id'=>$projectId,'date'=>$date]);
}
function pav_add_adjustment(array $in): void
{
    pav_access();
    $projectId=(int)($in['project_id']??0);pav_require_project($projectId);
    $workerId=(int)($in['worker_id']??0);if(!pav_worker($workerId))throw new RuntimeException('Funcionário não encontrado.');
    $date=pav_date($in['event_date']??'');pav_assert_open($projectId,$date);
    if(!empty($in['month']) && function_exists('pav_period_range')){
        [$periodStart,$periodEnd]=pav_period_range($projectId,(string)$in['month']);
        if($date<$periodStart || $date>$periodEnd)
            throw new RuntimeException('Este ajuste deve ficar dentro do período de trabalho '.$periodStart.' a '.$periodEnd);
    }
    $kind=(string)($in['kind']??'advance');
    if(!in_array($kind,['advance','discount','addition'],true))throw new RuntimeException('Tipo de ajuste inválido.');
    $amount=pav_decimal($in['amount']??null);
    if($amount===null||$amount<=0)throw new RuntimeException('Informe o valor do lançamento.');
    $note=mb_substr(trim((string)($in['note']??'')),0,500);
    $reimb=$kind!=='advance'&&!empty($in['reimbursable'])?1:0;
    adm_db()->prepare("INSERT INTO pavibem_adjustments(worker_id,project_id,event_date,kind,amount,reimbursable,note,created_at)
      VALUES(?,?,?,?,?,?,?,NOW())")->execute([$workerId,$projectId,$date,$kind,$amount,$reimb,$note?:null]);
    adm_db()->prepare("INSERT IGNORE INTO pavibem_project_workers(project_id,worker_id,created_at) VALUES(?,?,NOW())")
        ->execute([$projectId,$workerId]);
    adm_audit('pavibem_adjustment_added','pavibem_worker',(string)$workerId,['kind'=>$kind,'amount'=>$amount]);
}
function pav_add_payment(array $in): void
{
    pav_access();
    $projectId=(int)($in['project_id']??0);pav_require_project($projectId);
    $workerId=(int)($in['worker_id']??0);if(!pav_worker($workerId))throw new RuntimeException('Funcionário não encontrado.');
    $date=pav_date($in['paid_on']??'');
    [$periodStart]=pav_month((string)($in['month']??substr($date,0,7)));
    $amount=pav_decimal($in['amount']??null);
    if($amount===null||$amount<=0)throw new RuntimeException('Informe o valor pago.');
    $method=mb_substr(trim((string)($in['method']??'')),0,50);
    $note=mb_substr(trim((string)($in['note']??'')),0,500);
    adm_db()->prepare("INSERT INTO pavibem_payments(worker_id,project_id,period_start,paid_on,amount,method,note,created_at)
      VALUES(?,?,?,?,?,?,?,NOW())")->execute([$workerId,$projectId,$periodStart,$date,$amount,$method?:null,$note?:null]);
    adm_db()->prepare("INSERT IGNORE INTO pavibem_project_workers(project_id,worker_id,created_at) VALUES(?,?,NOW())")
      ->execute([$projectId,$workerId]);
    adm_audit('pavibem_payment_recorded','pavibem_worker',(string)$workerId,['amount'=>$amount,'paid_on'=>$date,'competence'=>$periodStart]);
}
function pav_add_reimbursement(array $in): void
{
    pav_access();
    $projectId=(int)($in['project_id']??0);pav_require_project($projectId);
    $reference=(string)($in['month']??date('Y-m'));
    [$start,$end]=function_exists('pav_period_range')
        ?pav_period_range($projectId,$reference) : pav_month($reference);
    $kind=(string)($in['kind']??'requested');
    if(!in_array($kind,['requested','received'],true))throw new RuntimeException('Tipo de reembolso inválido.');
    $amount=pav_decimal($in['amount']??null);
    if($amount===null||$amount<=0)throw new RuntimeException('Informe o valor do reembolso.');
    $date=pav_date($in['event_date']??date('Y-m-d'));
    $note=mb_substr(trim((string)($in['note']??'')),0,500);
    adm_db()->prepare("INSERT INTO pavibem_reimbursements(project_id,period_start,period_end,event_date,kind,amount,note,created_at)
      VALUES(?,?,?,?,?,?,?,NOW())")->execute([$projectId,$start,$end,$date,$kind,$amount,$note?:null]);
    adm_audit('pavibem_reimbursement_recorded','pavibem_project',(string)$projectId,['kind'=>$kind,'amount'=>$amount,'month'=>$start]);
}
function pav_delete_event(string $table,int $id,int $projectId): void
{
    pav_access();
    $map=['days'=>['pavibem_days','work_date'],'adjustments'=>['pavibem_adjustments','event_date'],
        'payments'=>['pavibem_payments','paid_on'],'reimbursements'=>['pavibem_reimbursements','event_date']];
    if(!isset($map[$table])||$id<1)throw new RuntimeException('Lançamento inválido.');
    [$real,$dateCol]=$map[$table];
    $row=pav_one("SELECT * FROM $real WHERE id=? AND project_id=?",[$id,$projectId]);
    if(!$row)throw new RuntimeException('Lançamento não encontrado.');
    if(!in_array($table,['reimbursements','payments'],true))pav_assert_open($projectId,(string)$row[$dateCol]);
    adm_db()->prepare("DELETE FROM $real WHERE id=? AND project_id=?")->execute([$id,$projectId]);
    adm_audit('pavibem_event_deleted',$real,(string)$id);
}

function pav_live_report(int $projectId,string $start,string $end): array
{
    pav_require_project($projectId);
    $dayRows=pav_all("SELECT d.*,w.name,w.daily_rate,w.role_name FROM pavibem_days d JOIN pavibem_workers w ON w.id=d.worker_id
      WHERE d.project_id=? AND d.work_date BETWEEN ? AND ? ORDER BY d.work_date",[$projectId,$start,$end]);
    $adjRows=pav_all("SELECT * FROM pavibem_adjustments WHERE project_id=? AND event_date BETWEEN ? AND ?",[$projectId,$start,$end]);
    $referenceStart=function_exists('pav_period_reference_date')
        ?pav_period_reference_date($projectId,$start,$end) : substr($start,0,7).'-01';
    $paidRows=pav_all("SELECT * FROM pavibem_payments WHERE project_id=? AND period_start=?",[$projectId,$referenceStart]);
    $workers=[];
    foreach(pav_workers() as $w){
        $id=(int)$w['id'];
        $workers[$id]=[
          'id'=>$id,'name'=>(string)($w['name']?:('Funcionário #'.$id)),
          'role'=>(string)($w['role_name']??''),'phone'=>(string)($w['phone']??''),
          'pix'=>(string)($w['pix']??''),'daily_rate'=>$w['daily_rate']!==null?(float)$w['daily_rate']:null,
          'normal_days'=>0.0,'premium_days'=>0.0,'normal_total'=>0.0,'premium_total'=>0.0,
          'extra_hours'=>0.0,'extra_total'=>0.0,'additions'=>0.0,'discounts'=>0.0,'advances'=>0.0,
          'payments'=>0.0,'gross'=>0.0,'net_due'=>0.0,'paid_by_pavibem'=>0.0,
          'reimbursable'=>0.0,'warnings'=>[],'days'=>[]
        ];
    }
    $touched=[];
    foreach(pav_all("SELECT worker_id FROM pavibem_project_workers WHERE project_id=?",[$projectId]) as $membership){
        $touched[(int)$membership['worker_id']]=true;
    }
    foreach($dayRows as $d){
        $id=(int)$d['worker_id'];if(!isset($workers[$id]))continue;
        $touched[$id]=true;$w=&$workers[$id];
        $fraction=(float)$d['fraction'];
        $type=(string)$d['day_type'];
        $calendar=function_exists('pav_day_meta')
            ?pav_day_meta((string)$d['work_date'],$type):null;
        $isSunday=(int)date('w',strtotime((string)$d['work_date']))===0;
        $premium=$calendar!==null?(bool)$calendar['premium']
            :($type==='sunday'||$type==='holiday'||$isSunday);
        $rate=$w['daily_rate'];
        $work=($type!=='absence'&&$fraction>0);
        if($work&&$rate===null)$w['warnings'][]='Diária não informada em '.(string)$d['work_date'];
        if($work){
            if($premium){$w['premium_days']+=$fraction;$w['premium_total']+=($rate??0)*2*$fraction;}
            else{$w['normal_days']+=$fraction;$w['normal_total']+=($rate??0)*$fraction;}
        }
        $hours=(float)$d['extra_hours'];
        if($hours>0){
            $w['extra_hours']+=$hours;
            $dayRate=$d['extra_hour_rate']!==null?(float)$d['extra_hour_rate']:
                pav_extra_rate_for_worker(['role_name'=>$w['role'],'daily_rate'=>$w['daily_rate']]);
            if($dayRate===null)$w['warnings'][]='Valor da hora extra pendente em '.(string)$d['work_date'];
            else $w['extra_total']+=$hours*$dayRate;
        }
        $w['days'][]=[
          'id'=>(int)$d['id'],'date'=>(string)$d['work_date'],'type'=>$type,
          'fraction'=>$fraction,'premium'=>$premium,
          'calendar_label'=>$calendar['label']??($premium?'Domingo / feriado':'Dia normal'),
          'hours'=>$hours,
          'hour_rate'=>$d['extra_hour_rate'],'note'=>(string)($d['note']??'')
        ];
        unset($w);
    }
    foreach($adjRows as $r){
        $id=(int)$r['worker_id'];if(!isset($workers[$id]))continue;
        $touched[$id]=true;$kind=(string)$r['kind'];$amount=(float)$r['amount'];
        if($kind==='advance')$workers[$id]['advances']+=$amount;
        elseif($kind==='discount'){$workers[$id]['discounts']+=$amount;if(!empty($r['reimbursable']))$workers[$id]['reimbursable']-=$amount;}
        else {$workers[$id]['additions']+=$amount;if(!empty($r['reimbursable']))$workers[$id]['reimbursable']+=$amount;}
    }
    foreach($paidRows as $r){
        $id=(int)$r['worker_id'];if(!isset($workers[$id]))continue;
        $touched[$id]=true;$workers[$id]['payments']+=(float)$r['amount'];
    }
    $totals=array_fill_keys(['normal_total','premium_total','extra_total','gross','paid_by_pavibem','net_due','reimbursable'],0.0);
    $result=[];
    foreach($workers as $id=>$w){
        if(!isset($touched[$id]))continue;
        $w['gross']=round($w['normal_total']+$w['premium_total']+$w['extra_total']+$w['additions'],2);
        $w['paid_by_pavibem']=round($w['payments']+$w['advances'],2);
        $w['net_due']=round($w['gross']-$w['discounts']-$w['paid_by_pavibem'],2);
        $w['reimbursable']=round($w['normal_total']+$w['premium_total']+$w['extra_total']+$w['reimbursable'],2);
        foreach($totals as $key=>$_)$totals[$key]+=round($w[$key],2);
        $w['warnings']=array_values(array_unique($w['warnings']));
        $result[]=$w;
    }
    foreach($totals as $key=>$val)$totals[$key]=round($val,2);
    $pending=0;foreach($result as $w)if($w['warnings'])$pending++;
    return ['project_id'=>$projectId,'period_start'=>$start,'period_end'=>$end,
       'workers'=>$result,'totals'=>$totals,'pending_workers'=>$pending,'generated_at'=>adm_now()];
}
function pav_reimbursement_balance(int $projectId,string $start,string $end): array
{
    $rows=pav_all("SELECT * FROM pavibem_reimbursements WHERE project_id=? AND period_start=? AND period_end=?
      ORDER BY event_date DESC,id DESC",[$projectId,$start,$end]);
    $requested=0.0;$received=0.0;
    foreach($rows as $r){if($r['kind']==='requested')$requested+=(float)$r['amount'];else $received+=(float)$r['amount'];}
    return ['requested'=>round($requested,2),'received'=>round($received,2),
      'outstanding'=>round($requested-$received,2),'rows'=>$rows];
}
function pav_report(int $projectId,string $start,string $end): array
{
    $closed=pav_closing($projectId,$start,$end);
    if($closed){
        $snapshot=json_decode((string)$closed['snapshot_json'],true);
        if(is_array($snapshot)&&isset($snapshot['workers'],$snapshot['totals'])){
            // Fechamento congela custos, mas pagamentos posteriores continuam vinculados à competência.
            $referenceStart=function_exists('pav_period_reference_date')
                ?pav_period_reference_date($projectId,$start,$end) : substr($start,0,7).'-01';
            $paidRows=pav_all("SELECT worker_id,SUM(amount) amount FROM pavibem_payments
                WHERE project_id=? AND period_start=? GROUP BY worker_id",[$projectId,$referenceStart]);
            $paidMap=[];foreach($paidRows as $p)$paidMap[(int)$p['worker_id']]=(float)$p['amount'];
            $paidTotal=0.0;$dueTotal=0.0;
            foreach($snapshot['workers'] as &$w){
                $w['payments']=round($paidMap[(int)$w['id']]??0,2);
                $w['paid_by_pavibem']=round((float)$w['payments']+(float)($w['advances']??0),2);
                $w['net_due']=round((float)$w['gross']-(float)($w['discounts']??0)-(float)$w['paid_by_pavibem'],2);
                $paidTotal+=(float)$w['paid_by_pavibem'];$dueTotal+=(float)$w['net_due'];
            }
            unset($w);
            $snapshot['totals']['paid_by_pavibem']=round($paidTotal,2);
            $snapshot['totals']['net_due']=round($dueTotal,2);
            $snapshot['closed']=true;$snapshot['closed_at']=$closed['closed_at'];
            return $snapshot;
        }
    }
    $report=pav_live_report($projectId,$start,$end);$report['closed']=false;
    return $report;
}
function pav_close_period(int $projectId,string $start,string $end): void
{
    pav_access();pav_require_project($projectId);
    $report=pav_live_report($projectId,$start,$end);
    if(!$report['workers'])throw new RuntimeException('Não é possível fechar uma competência sem funcionários vinculados à obra.');
    if((int)$report['pending_workers']>0)throw new RuntimeException('Há valores pendentes de conferência. Corrija antes de fechar.');
    $referenceStart=function_exists('pav_period_reference_date')
        ?pav_period_reference_date($projectId,$start,$end) : substr($start,0,7).'-01';
    $pending=pav_one("SELECT COUNT(*) n FROM pavibem_imports WHERE project_id=? AND reference_month=?
      AND status IN ('uploaded','processing','analyzed','error')",[$projectId,$referenceStart]);
    if((int)($pending['n']??0)>0)throw new RuntimeException('Há fichas ainda não aprovadas. Revise ou descarte antes de fechar.');
    $json=json_encode($report,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    adm_db()->prepare("INSERT INTO pavibem_closings(project_id,period_start,period_end,status,snapshot_json,reviewed_by,closed_at)
      VALUES(?,?,?,'closed',?,?,NOW())
      ON DUPLICATE KEY UPDATE status='closed',snapshot_json=VALUES(snapshot_json),
      reviewed_by=VALUES(reviewed_by),closed_at=NOW(),reopened_at=NULL")
      ->execute([$projectId,$start,$end,$json,(int)(adm_user()['id']??0)]);
    adm_audit('pavibem_period_closed','pavibem_project',(string)$projectId,['start'=>$start,'end'=>$end,'total'=>$report['totals']['reimbursable']]);
}
function pav_reopen_period(int $projectId,string $start,string $end): void
{
    pav_access();
    adm_db()->prepare("UPDATE pavibem_closings SET status='reopened',reopened_at=NOW()
      WHERE project_id=? AND period_start=? AND period_end=?")
      ->execute([$projectId,$start,$end]);
    adm_audit('pavibem_period_reopened','pavibem_project',(string)$projectId,['start'=>$start,'end'=>$end]);
}
