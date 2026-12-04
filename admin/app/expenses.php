<?php

declare(strict_types=1);

function expenses_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function expenses_money($value): string
{
    return 'R$ ' . number_format((float)$value, 2, ',', '.');
}

function expenses_parse_money($value): float
{
    $raw=trim((string)$value);
    if($raw==='') return 0.0;
    $raw=str_replace(['R$',' '],'',$raw);
    if(strpos($raw,',')!==false){
        $raw=str_replace('.','',$raw);
        $raw=str_replace(',','.',$raw);
    }
    if(!is_numeric($raw)) throw new RuntimeException('Informe um valor válido.');
    return round((float)$raw,2);
}

function expenses_valid_date(string $value): bool
{
    $d=DateTime::createFromFormat('Y-m-d',$value);
    return $d && $d->format('Y-m-d')===$value;
}

function expenses_normalize_key(string $value): string
{
    $value=trim($value);
    if(function_exists('iconv')){
        $ascii=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$value);
        if(is_string($ascii) && $ascii!=='') $value=$ascii;
    }
    if(function_exists('mb_strtolower')) $value=mb_strtolower($value,'UTF-8');
    else $value=strtolower($value);
    $value=preg_replace('/[^a-z0-9]+/','-',(string)$value);
    return trim((string)$value,'-');
}
function expenses_type_labels(): array
{
    return [
        'single'=>'Único',
        'daily'=>'Diário',
        'monthly'=>'Mensal',
        'installment'=>'Parcelado',
    ];
}

function expenses_month_names(): array
{
    return [1=>'Janeiro',2=>'Fevereiro',3=>'Março',4=>'Abril',5=>'Maio',6=>'Junho',7=>'Julho',8=>'Agosto',9=>'Setembro',10=>'Outubro',11=>'Novembro',12=>'Dezembro'];
}

function expenses_add_months(string $date,int $months): string
{
    $src=new DateTime($date);
    $day=(int)$src->format('d');
    $target=new DateTime($src->format('Y-m-01'));
    if($months!==0) $target->modify(($months>0?'+':'').$months.' month');
    $last=(int)$target->format('t');
    $target->setDate((int)$target->format('Y'),(int)$target->format('m'),min($day,$last));
    return $target->format('Y-m-d');
}

function expenses_tables_ready(): bool
{
    return adm_table_exists('finance_expense_categories')
        && adm_table_exists('finance_expenses')
        && adm_table_exists('finance_expense_occurrences');
}

function expenses_categories(bool $includeArchived=false): array
{
    if(!adm_table_exists('finance_expense_categories')) return [];
    $sql="SELECT c.*,
        (SELECT COUNT(*) FROM finance_expenses e WHERE e.category_id=c.id) usage_count
        FROM finance_expense_categories c";
    if(!$includeArchived) $sql.=" WHERE c.active=1";
    $sql.=" ORDER BY c.active DESC,c.name ASC";
    try{
        return adm_db()->query($sql)->fetchAll() ?: [];
    }catch(Throwable $e){
        adm_log('EXPENSE_CATEGORY_LIST_ERROR',['error'=>$e->getMessage()]);
        return [];
    }
}

function expenses_category(int $id): ?array
{
    if($id<=0 || !adm_table_exists('finance_expense_categories')) return null;
    $st=adm_db()->prepare("SELECT * FROM finance_expense_categories WHERE id=? LIMIT 1");
    $st->execute([$id]);
    $row=$st->fetch();
    return $row?:null;
}

function expenses_active_category_by_key(string $key,int $excludeId=0): ?array
{
    $sql="SELECT * FROM finance_expense_categories WHERE normalized_key=? AND active=1";
    $params=[$key];
    if($excludeId>0){$sql.=" AND id<>?";$params[]=$excludeId;}
    $sql.=" LIMIT 1";
    $st=adm_db()->prepare($sql);
    $st->execute($params);
    $row=$st->fetch();
    return $row?:null;
}

function expenses_save_category(array $input): int
{
    $name=trim((string)($input['name']??''));
    $id=(int)($input['category_id']??0);
    if($name==='' || strlen($name)>120) throw new RuntimeException('Informe um nome de categoria válido.');
    $key=expenses_normalize_key($name);
    if($key==='') throw new RuntimeException('Informe um nome de categoria válido.');
    if(expenses_active_category_by_key($key,$id)) throw new RuntimeException('Já existe uma categoria ativa com esse nome.');

    $db=adm_db();
    if($id<=0){
        $st=$db->prepare("INSERT INTO finance_expense_categories(name,normalized_key,active,system_seed,archived_at,created_at,updated_at)
            VALUES(?,?,1,0,NULL,NOW(),NOW())");
        $st->execute([$name,$key]);
        $newId=(int)$db->lastInsertId();
        adm_audit('expense_category_created','finance_expense_category',(string)$newId,['name'=>$name]);
        return $newId;
    }

    $current=expenses_category($id);
    if(!$current) throw new RuntimeException('Categoria não encontrada.');
    if((int)$current['active']!==1) throw new RuntimeException('Categoria arquivada não pode ser alterada.');

    $st=$db->prepare("SELECT COUNT(*) FROM finance_expenses WHERE category_id=?");
    $st->execute([$id]);
    $usage=(int)$st->fetchColumn();

    if($usage===0){
        $db->prepare("UPDATE finance_expense_categories SET name=?,normalized_key=?,updated_at=NOW() WHERE id=?")
            ->execute([$name,$key,$id]);
        adm_audit('expense_category_updated','finance_expense_category',(string)$id,['name'=>$name,'preserved_history'=>true]);
        return $id;
    }

    if((string)$current['name']===$name) return $id;

    $db->beginTransaction();
    try{
        $db->prepare("UPDATE finance_expense_categories SET active=0,archived_at=NOW(),updated_at=NOW() WHERE id=?")
            ->execute([$id]);
        $ins=$db->prepare("INSERT INTO finance_expense_categories(name,normalized_key,active,system_seed,archived_at,created_at,updated_at)
            VALUES(?,?,1,0,NULL,NOW(),NOW())");
        $ins->execute([$name,$key]);
        $newId=(int)$db->lastInsertId();
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    adm_audit('expense_category_versioned','finance_expense_category',(string)$id,[
        'new_category_id'=>$newId,'old_name'=>$current['name'],'new_name'=>$name,'historical_records'=>$usage
    ]);
    return $newId;
}

function expenses_archive_category(int $id): void
{
    $row=expenses_category($id);
    if(!$row) throw new RuntimeException('Categoria não encontrada.');
    adm_db()->prepare("UPDATE finance_expense_categories SET active=0,archived_at=NOW(),updated_at=NOW() WHERE id=?")
        ->execute([$id]);
    adm_audit('expense_category_archived','finance_expense_category',(string)$id,['name'=>$row['name']]);
}

function expenses_create_occurrence(PDO $db,int $expenseId,int $number,string $due,float $amount,bool $autoPaid=false): void
{
    $status=$autoPaid?'paid':'scheduled';
    $effective=$autoPaid?$due:null;
    $paid=$autoPaid?$amount:null;
    $kind=$autoPaid?'normal':null;
    $st=$db->prepare("INSERT INTO finance_expense_occurrences
        (expense_id,occurrence_no,original_due_date,effective_date,original_amount,paid_amount,status,payment_kind,paid_at,created_at,updated_at)
        VALUES(?,?,?,?,?,?,?,?,?,NOW(),NOW())");
    $st->execute([
        $expenseId,$number,$due,$effective,$amount,$paid,$status,$kind,
        $autoPaid?$due.' 12:00:00':null
    ]);
}

function expenses_save(array $input): int
{
    if(!expenses_tables_ready()) throw new RuntimeException('A estrutura da Área de Gastos ainda não está disponível.');

    $description=trim((string)($input['description']??''));
    $categoryId=(int)($input['category_id']??0);
    $amount=expenses_parse_money($input['amount']??'');
    $date=trim((string)($input['expense_date']??''));
    $type=trim((string)($input['entry_type']??'single'));
    $types=expenses_type_labels();

    if($description==='' || strlen($description)>190) throw new RuntimeException('Informe o que foi gasto.');
    $category=expenses_category($categoryId);
    if(!$category || (int)$category['active']!==1) throw new RuntimeException('Selecione uma categoria ativa.');
    if($amount<=0) throw new RuntimeException('O valor deve ser maior que zero.');
    if(!expenses_valid_date($date)) throw new RuntimeException('Informe uma data válida.');
    if(!isset($types[$type])) throw new RuntimeException('Selecione um tipo de gasto válido.');

    $quantity=1;
    $total=$amount;
    $recurringUntil=null;
    $installmentCount=null;
    $installmentAmount=null;

    if($type==='daily'){
        $quantity=max(1,min(366,(int)($input['quantity']??1)));
        $total=round($amount*$quantity,2);
    }elseif($type==='monthly'){
        $until=trim((string)($input['recurring_until']??''));
        if($until!==''){
            if(!expenses_valid_date($until) || $until<$date) throw new RuntimeException('A data final da recorrência é inválida.');
            $recurringUntil=$until;
        }
    }elseif($type==='installment'){
        $installmentCount=max(2,min(120,(int)($input['installment_count']??0)));
        if($installmentCount<2) throw new RuntimeException('Informe pelo menos 2 parcelas.');
        $installmentAmount=round($amount/$installmentCount,2);
        $total=$amount;
    }

    $db=adm_db();
    $db->beginTransaction();
    try{
        $st=$db->prepare("INSERT INTO finance_expenses
            (description,category_id,category_name_snapshot,entry_type,unit_amount,quantity,total_amount,start_date,
             recurring_until,installment_count,installment_amount,status,created_at,updated_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())");
        $st->execute([
            $description,$categoryId,(string)$category['name'],$type,$amount,$quantity,$total,$date,
            $recurringUntil,$installmentCount,$installmentAmount,'active'
        ]);
        $expenseId=(int)$db->lastInsertId();
        $today=date('Y-m-d');

        if($type==='single' || $type==='daily'){
            expenses_create_occurrence($db,$expenseId,1,$date,$total,$date<=$today);
        }elseif($type==='installment'){
            $base=round($amount/$installmentCount,2);
            $running=0.0;
            for($i=1;$i<=$installmentCount;$i++){
                $due=expenses_add_months($date,$i-1);
                $part=$i===$installmentCount?round($amount-$running,2):$base;
                $running=round($running+$part,2);
                expenses_create_occurrence($db,$expenseId,$i,$due,$part,$due<=$today);
            }
        }else{
            $through=expenses_add_months($today,13);
            if($recurringUntil!==null && $recurringUntil<$through) $through=$recurringUntil;
            $i=1;
            $due=$date;
            while($due<=$through && $i<=240){
                expenses_create_occurrence($db,$expenseId,$i,$due,$amount,$due<=$today);
                $i++;
                $due=expenses_add_months($date,$i-1);
            }
        }

        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    adm_audit('expense_created','finance_expense',(string)$expenseId,[
        'type'=>$type,'category'=>$category['name'],'total'=>$total,'date'=>$date
    ]);
    adm_log('EXPENSE_CREATED',['expense_id'=>$expenseId,'type'=>$type,'total'=>$total]);
    return $expenseId;
}

function expenses_ensure_recurring_occurrences(): void
{
    if(!expenses_tables_ready()) return;
    $db=adm_db();
    $rows=$db->query("SELECT * FROM finance_expenses WHERE entry_type='monthly' AND status='active' ORDER BY id ASC")->fetchAll() ?: [];
    $today=date('Y-m-d');
    $globalThrough=expenses_add_months($today,13);

    foreach($rows as $expense){
        $expenseId=(int)$expense['id'];
        $start=(string)$expense['start_date'];
        $through=$globalThrough;
        $until=(string)($expense['recurring_until']??'');
        if($until!=='' && $until<$through) $through=$until;

        $st=$db->prepare("SELECT COALESCE(MAX(occurrence_no),0) FROM finance_expense_occurrences WHERE expense_id=?");
        $st->execute([$expenseId]);
        $maxNo=(int)$st->fetchColumn();
        $next=$maxNo+1;
        $due=expenses_add_months($start,$next-1);
        while($due<=$through && $next<=240){
            try{
                expenses_create_occurrence($db,$expenseId,$next,$due,(float)$expense['unit_amount'],$due<=$today);
            }catch(Throwable $e){
                adm_log('EXPENSE_RECURRING_EXTEND_ERROR',['expense_id'=>$expenseId,'occurrence'=>$next,'error'=>$e->getMessage()]);
                break;
            }
            $next++;
            $due=expenses_add_months($start,$next-1);
        }
    }
}

function expenses_stop_recurring(array $input): void
{
    $expenseId=(int)($input['expense_id']??0);
    $stopOn=trim((string)($input['stop_on']??date('Y-m-d')));
    if($expenseId<=0 || !expenses_valid_date($stopOn)) throw new RuntimeException('Recorrência inválida.');

    $st=adm_db()->prepare("SELECT * FROM finance_expenses WHERE id=? AND entry_type='monthly' LIMIT 1");
    $st->execute([$expenseId]);
    $row=$st->fetch();
    if(!$row) throw new RuntimeException('Gasto mensal não encontrado.');

    $db=adm_db();
    $db->beginTransaction();
    try{
        $db->prepare("UPDATE finance_expenses SET recurring_until=?,status='completed',updated_at=NOW() WHERE id=?")
            ->execute([$stopOn,$expenseId]);
        $db->prepare("UPDATE finance_expense_occurrences
            SET status='cancelled',updated_at=NOW()
            WHERE expense_id=? AND original_due_date>? AND status='scheduled'")
            ->execute([$expenseId,$stopOn]);
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    adm_audit('expense_recurring_stopped','finance_expense',(string)$expenseId,['stop_on'=>$stopOn]);
}

function expenses_pay_installments(array $input): int
{
    $expenseId=(int)($input['expense_id']??0);
    $ids=$input['occurrence_ids']??[];
    if(!is_array($ids)) $ids=[];
    $ids=array_values(array_unique(array_filter(array_map('intval',$ids),static fn($v)=>$v>0)));
    if($expenseId<=0 || !$ids) throw new RuntimeException('Selecione pelo menos uma parcela.');

    $paymentDate=trim((string)($input['payment_date']??date('Y-m-d')));
    if(!expenses_valid_date($paymentDate)) throw new RuntimeException('Informe uma data de pagamento válida.');

    $st=adm_db()->prepare("SELECT * FROM finance_expenses WHERE id=? AND entry_type='installment' LIMIT 1");
    $st->execute([$expenseId]);
    $expense=$st->fetch();
    if(!$expense) throw new RuntimeException('Compra parcelada não encontrada.');

    $placeholders=implode(',',array_fill(0,count($ids),'?'));
    $params=array_merge([$expenseId],$ids);
    $q=adm_db()->prepare("SELECT * FROM finance_expense_occurrences
        WHERE expense_id=? AND id IN ($placeholders) AND status<>'cancelled' ORDER BY occurrence_no");
    $q->execute($params);
    $rows=$q->fetchAll() ?: [];
    if(!$rows) throw new RuntimeException('Nenhuma parcela válida foi selecionada.');

    $paidValues=is_array($input['paid_amount']??null)?$input['paid_amount']:[];
    $db=adm_db();
    $db->beginTransaction();
    $updated=0;
    try{
        $upd=$db->prepare("UPDATE finance_expense_occurrences
            SET effective_date=?,paid_amount=?,status='paid',payment_kind=?,paid_at=?,updated_at=NOW()
            WHERE id=? AND expense_id=?");
        foreach($rows as $row){
            if((string)$row['status']==='paid') continue;
            $id=(int)$row['id'];
            $paid=isset($paidValues[$id])?expenses_parse_money($paidValues[$id]):(float)$row['original_amount'];
            if($paid<0) throw new RuntimeException('O valor pago não pode ser negativo.');
            $kind=$paymentDate<(string)$row['original_due_date']?'anticipated':'normal';
            $upd->execute([$paymentDate,$paid,$kind,$paymentDate.' 12:00:00',$id,$expenseId]);
            $updated++;
        }
        $pending=$db->prepare("SELECT COUNT(*) FROM finance_expense_occurrences WHERE expense_id=? AND status='scheduled'");
        $pending->execute([$expenseId]);
        if((int)$pending->fetchColumn()===0){
            $db->prepare("UPDATE finance_expenses SET status='completed',updated_at=NOW() WHERE id=?")->execute([$expenseId]);
        }else{
            $db->prepare("UPDATE finance_expenses SET updated_at=NOW() WHERE id=?")->execute([$expenseId]);
        }
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    adm_audit('expense_installments_paid','finance_expense',(string)$expenseId,[
        'occurrence_ids'=>$ids,'payment_date'=>$paymentDate,'updated'=>$updated
    ]);
    return $updated;
}

function expenses_date_sql(string $alias='o'): string
{
    return "COALESCE($alias.effective_date,$alias.original_due_date)";
}

function expenses_amount_sql(string $alias='o'): string
{
    return "COALESCE($alias.paid_amount,$alias.original_amount)";
}

function expenses_sum_between(string $start,string $end,bool $realizedOnly=true): float
{
    if(!expenses_tables_ready()) return 0.0;
    $date=expenses_date_sql('o');
    $amount=expenses_amount_sql('o');
    $sql="SELECT COALESCE(SUM($amount),0)
        FROM finance_expense_occurrences o
        JOIN finance_expenses e ON e.id=o.expense_id
        WHERE o.status<>'cancelled' AND e.status<>'cancelled'
          AND $date>=? AND $date<?";
    $params=[$start,$end];
    if($realizedOnly){
        $sql.=" AND $date<=?";
        $params[]=date('Y-m-d');
    }
    $st=adm_db()->prepare($sql);
    $st->execute($params);
    return round((float)$st->fetchColumn(),2);
}

function expenses_gain_between(string $start,string $end): float
{
    if(!adm_table_exists('billing_payments')) return 0.0;
    try{
        $st=adm_db()->prepare("SELECT COALESCE(SUM(amount),0) FROM billing_payments WHERE paid_at>=? AND paid_at<?");
        $st->execute([$start.' 00:00:00',$end.' 00:00:00']);
        return round((float)$st->fetchColumn(),2);
    }catch(Throwable $e){
        adm_log('EXPENSE_GAIN_COMPARE_ERROR',['error'=>$e->getMessage()]);
        return 0.0;
    }
}

function expenses_period_bounds(int $year,int $month): array
{
    $month=max(1,min(12,$month));
    $year=max(2000,min(2100,$year));
    $start=sprintf('%04d-%02d-01',$year,$month);
    $d=new DateTime($start);
    $d->modify('+1 month');
    return [$start,$d->format('Y-m-d')];
}

function expenses_dashboard_metrics(): array
{
    $today=date('Y-m-d');
    $tomorrow=(new DateTime($today))->modify('+1 day')->format('Y-m-d');
    $monthStart=date('Y-m-01');
    $nextMonth=(new DateTime($monthStart))->modify('+1 month')->format('Y-m-d');
    $afterNext=(new DateTime($monthStart))->modify('+2 month')->format('Y-m-d');
    $yearStart=date('Y-01-01');
    $nextYear=((int)date('Y')+1).'-01-01';

    $monthSpent=expenses_sum_between($monthStart,$nextMonth,true);
    $gains=expenses_gain_between($monthStart,$nextMonth);
    return [
        'today'=>expenses_sum_between($today,$tomorrow,true),
        'month'=>$monthSpent,
        'year'=>expenses_sum_between($yearStart,$nextYear,true),
        'next_month'=>expenses_sum_between($nextMonth,$afterNext,false),
        'gains'=>$gains,
        'net'=>round($gains-$monthSpent,2),
    ];
}

function expenses_year_totals(int $year): array
{
    $out=array_fill(1,12,0.0);
    if(!expenses_tables_ready()) return $out;
    $date=expenses_date_sql('o');
    $amount=expenses_amount_sql('o');
    $start=sprintf('%04d-01-01',$year);
    $end=sprintf('%04d-01-01',$year+1);
    // The calendar shows all monthly entries (registered + scheduled),
    // including future commitments, matching the selected-month breakdown.
    // The current-period realized KPIs are calculated independently.
    $st=adm_db()->prepare("SELECT MONTH($date) m,COALESCE(SUM($amount),0) total
        FROM finance_expense_occurrences o
        JOIN finance_expenses e ON e.id=o.expense_id
        WHERE o.status<>'cancelled' AND e.status<>'cancelled'
          AND $date>=? AND $date<?
        GROUP BY MONTH($date)");
    $st->execute([$start,$end]);
    foreach($st->fetchAll()?:[] as $row) $out[(int)$row['m']]=(float)$row['total'];
    return $out;
}

function expenses_history(int $year,int $month): array
{
    [$start,$end]=expenses_period_bounds($year,$month);
    if(!expenses_tables_ready()) return [];
    $date=expenses_date_sql('o');
    $amount=expenses_amount_sql('o');
    $st=adm_db()->prepare("SELECT o.*,e.description,e.entry_type,e.category_name_snapshot,e.installment_count,
            $date display_date,$amount display_amount
        FROM finance_expense_occurrences o
        JOIN finance_expenses e ON e.id=o.expense_id
        WHERE o.status<>'cancelled' AND e.status<>'cancelled'
          AND $date>=? AND $date<?
        ORDER BY $date DESC,o.id DESC");
    $st->execute([$start,$end]);
    return $st->fetchAll()?:[];
}

function expenses_category_totals(int $year,int $month): array
{
    [$start,$end]=expenses_period_bounds($year,$month);
    if(!expenses_tables_ready()) return [];
    $date=expenses_date_sql('o');
    $amount=expenses_amount_sql('o');
    $st=adm_db()->prepare("SELECT e.category_name_snapshot category,COALESCE(SUM($amount),0) total
        FROM finance_expense_occurrences o
        JOIN finance_expenses e ON e.id=o.expense_id
        WHERE o.status<>'cancelled' AND e.status<>'cancelled'
          AND $date>=? AND $date<?
        GROUP BY e.category_name_snapshot
        ORDER BY total DESC,category ASC");
    $st->execute([$start,$end]);
    return $st->fetchAll()?:[];
}

function expenses_installment_groups(): array
{
    if(!expenses_tables_ready()) return [];
    $sql="SELECT e.*,
        SUM(CASE WHEN o.status='paid' THEN 1 ELSE 0 END) paid_count,
        SUM(CASE WHEN o.status='scheduled' THEN 1 ELSE 0 END) pending_count,
        COALESCE(SUM(CASE WHEN o.status='paid' THEN COALESCE(o.paid_amount,o.original_amount) ELSE 0 END),0) paid_total,
        COALESCE(SUM(CASE WHEN o.status='scheduled' THEN o.original_amount ELSE 0 END),0) pending_total
      FROM finance_expenses e
      JOIN finance_expense_occurrences o ON o.expense_id=e.id
      WHERE e.entry_type='installment' AND e.status<>'cancelled'
      GROUP BY e.id
      ORDER BY e.created_at DESC
      LIMIT 50";
    return adm_db()->query($sql)->fetchAll()?:[];
}

function expenses_installments(int $expenseId): array
{
    $st=adm_db()->prepare("SELECT * FROM finance_expense_occurrences WHERE expense_id=? AND status<>'cancelled' ORDER BY occurrence_no ASC");
    $st->execute([$expenseId]);
    return $st->fetchAll()?:[];
}

function expenses_recurring_groups(): array
{
    if(!expenses_tables_ready()) return [];
    $st=adm_db()->query("SELECT * FROM finance_expenses WHERE entry_type='monthly' AND status='active' ORDER BY created_at DESC LIMIT 50");
    return $st->fetchAll()?:[];
}

function expenses_status_label(array $row): string
{
    if((string)$row['status']==='paid'){
        return (string)($row['payment_kind']??'')==='anticipated'?'Antecipada':'Registrada';
    }
    $due=(string)($row['original_due_date']??'');
    if($due!=='' && $due<date('Y-m-d')) return 'Vencida';
    return 'Prevista';
}

function expenses_view(): void
{
    // Initial/full loads keep legacy recurring-maintenance behavior.
    // Month/year AJAX navigation is read-only and must not schedule or mark
    // additional occurrences every time the user clicks a calendar month.
    $isPeriodAjax=strcasecmp(trim((string)($_SERVER['HTTP_X_REQUESTED_WITH']??'')),'XMLHttpRequest')===0;
    if(!$isPeriodAjax) expenses_ensure_recurring_occurrences();

    $year=(int)($_GET['year']??date('Y'));
    $month=(int)($_GET['month']??date('n'));
    if($year<2000 || $year>2100) $year=(int)date('Y');
    if($month<1 || $month>12) $month=(int)date('n');

    $metrics=expenses_dashboard_metrics();
    $categories=expenses_categories();
    $allCategories=expenses_categories(true);
    $history=expenses_history($year,$month);
    $categoryTotals=expenses_category_totals($year,$month);
    $yearTotals=expenses_year_totals($year);
    $installmentGroups=expenses_installment_groups();
    $recurringGroups=expenses_recurring_groups();
    $months=expenses_month_names();
    $types=expenses_type_labels();
    $maxCategory=0.0;
    foreach($categoryTotals as $row) $maxCategory=max($maxCategory,(float)$row['total']);
    $periodTotal=0.0;$periodPaid=0.0;$periodScheduled=0.0;
    $periodPaidCount=0;$periodScheduledCount=0;
    foreach($history as $row){
        $value=(float)$row['display_amount'];
        $periodTotal+=$value;
        if((string)$row['status']==='paid'){
            $periodPaid+=$value;$periodPaidCount++;
        }else{
            $periodScheduled+=$value;$periodScheduledCount++;
        }
    }

    echo '<div class="expenses-shell">';

    echo '<section class="expenses-hero">';
    echo '<div><span class="expenses-kicker">FINANCEIRO · GASTOS</span><h2>Registre rápido. O sistema faz as contas.</h2>';
    echo '<p>Ganhos continuam separados. Aqui entram somente seus gastos, com histórico preservado e detalhes extras apenas quando necessários.</p></div>';
    echo '<div class="expenses-hero-badge"><span></span> Histórico ativo</div>';
    echo '</section>';

    echo '<section class="panel expenses-year-panel" id="expenses-calendar" data-expenses-calendar data-expenses-year="'.$year.'" data-expenses-month="'.$month.'" aria-label="Calendário e resumo mensal de gastos">';
    echo '<div class="expenses-calendar-head"><div><span class="expenses-kicker">CALENDÁRIO DE GASTOS</span><h2>Histórico mensal</h2>';
    echo '<p>Valores mensais somam lançamentos registrados e previstos. Clique para separar os detalhes de cada mês.</p></div>';
    echo '<form method="get" class="expenses-year-select" data-expenses-year-form>';
    echo '<input type="hidden" name="page" value="expenses"><input type="hidden" name="month" value="'.$month.'">';
    echo '<label for="expenses-calendar-year"><span>ANO</span><select id="expenses-calendar-year" name="year" data-expenses-year-select>';
    for($y=min((int)date('Y')-3,$year);$y<=max((int)date('Y')+2,$year);$y++){
        echo '<option value="'.$y.'"'.($y===$year?' selected':'').'>'.$y.'</option>';
    }
    echo '</select></label><button type="submit" class="expenses-year-apply">Ver ano</button></form></div>';
    echo '<nav class="expenses-month-grid" aria-label="Meses de '.$year.'">';
    foreach($months as $m=>$name){
        $active=$m===$month;
        $href=adm_url('expenses',['year'=>$year,'month'=>$m]);
        echo '<a class="expenses-month'.($active?' active':'').'" href="'.expenses_e($href).'" data-expenses-period-link'.($active?' aria-current="date"':'').'>';
        echo '<span>'.expenses_e(substr($name,0,3)).'</span><strong>'.expenses_money($yearTotals[$m]??0).'</strong></a>';
    }
    echo '</nav></section>';

    echo '<section class="expenses-selected-period" data-expenses-period-summary aria-live="polite">';
    echo '<div class="expenses-selected-header"><div><span class="expenses-kicker">MÊS SELECIONADO</span><h2>'.expenses_e($months[$month]).' de '.$year.'</h2>';
    echo '<p>Resumo dos gastos do período.</p></div>';
    echo '<a href="#expenses-history" class="expenses-view-history">Ver lançamentos</a></div>';
    echo '<div class="expenses-period-metrics">';
    echo '<article class="expenses-period-metric total"><span>Total lançado</span><strong>'.expenses_money($periodTotal).'</strong><small>'.count($history).' lançamento(s)</small></article>';
    echo '<article class="expenses-period-metric paid"><span>Registrados como pagos</span><strong>'.expenses_money($periodPaid).'</strong><small>'.$periodPaidCount.' registro(s)</small></article>';
    echo '<article class="expenses-period-metric scheduled"><span>Previstos / a pagar</span><strong>'.expenses_money($periodScheduled).'</strong><small>'.$periodScheduledCount.' compromisso(s)</small></article>';
    echo '</div></section>';

    echo '<section class="expenses-kpis">';
    $cards=[
        ['Hoje',$metrics['today'],'O que saiu hoje'],
        ['Este mês',$metrics['month'],'Acumulado realizado'],
        ['Este ano',$metrics['year'],'Histórico do ano'],
        ['Próximo mês',$metrics['next_month'],'Já comprometido'],
    ];
    foreach($cards as $i=>$card){
        echo '<article class="expenses-kpi expenses-kpi-'.($i+1).'"><span>'.expenses_e($card[0]).'</span><strong>'.expenses_money($card[1]).'</strong><small>'.expenses_e($card[2]).'</small></article>';
    }
    echo '</section>';

    echo '<section class="expenses-compare">';
    echo '<div><span>Ganhos do mês</span><strong>'.expenses_money($metrics['gains']).'</strong></div>';
    echo '<div><span>Gastos do mês</span><strong>'.expenses_money($metrics['month']).'</strong></div>';
    echo '<div class="'.($metrics['net']>=0?'positive':'negative').'"><span>Ganhos − Gastos</span><strong>'.expenses_money($metrics['net']).'</strong></div>';
    echo '</section>';


    echo '<section class="panel expenses-entry-card">';
    echo '<div class="panel-head"><div><span class="eyebrow">LANÇAMENTO RÁPIDO</span><h2>Novo gasto</h2><p class="muted">Só cinco campos no começo. O restante aparece se precisar.</p></div></div>';
    echo '<form method="post" class="expenses-form" data-expense-form>';
    echo '<input type="hidden" name="csrf" value="'.expenses_e(adm_csrf()).'">';
    echo '<input type="hidden" name="action" value="expense_save">';
    echo '<div class="expenses-base-grid">';
    echo '<label><span>O que foi *</span><input name="description" maxlength="190" required placeholder="Ex.: Gasolina"></label>';
    echo '<label><span>Categoria *</span><select name="category_id" required><option value="">Selecione</option>';
    foreach($categories as $category) echo '<option value="'.(int)$category['id'].'">'.expenses_e($category['name']).'</option>';
    echo '</select></label>';
    echo '<label><span>Valor *</span><input name="amount" inputmode="decimal" required placeholder="50,00" data-expense-amount></label>';
    echo '<label><span>Data *</span><input type="date" name="expense_date" value="'.expenses_e(date('Y-m-d')).'" required></label>';
    echo '<label><span>Tipo *</span><select name="entry_type" data-expense-type>';
    foreach($types as $key=>$label) echo '<option value="'.expenses_e($key).'">'.expenses_e($label).'</option>';
    echo '</select></label>';
    echo '</div>';

    echo '<div class="expenses-dynamic" data-expense-dynamic="daily" hidden>';
    echo '<label><span>Quantos dias / vezes?</span><input type="number" min="1" max="366" name="quantity" value="1" data-expense-quantity></label>';
    echo '<div class="expenses-preview"><span>Total calculado</span><strong data-expense-daily-total>R$ 0,00</strong></div>';
    echo '</div>';

    echo '<div class="expenses-dynamic" data-expense-dynamic="monthly" hidden>';
    echo '<label><span>Repetir até</span><input type="date" name="recurring_until"></label>';
    echo '<p>Opcional. Se deixar vazio, continua mensalmente até você encerrar.</p>';
    echo '</div>';

    echo '<div class="expenses-dynamic expenses-installment-fields" data-expense-dynamic="installment" hidden>';
    echo '<label><span>Número de parcelas</span><input type="number" min="2" max="120" name="installment_count" value="12" data-expense-installment-count></label>';
    echo '<div class="expenses-preview"><span>Parcela aproximada</span><strong data-expense-installment-value>R$ 0,00</strong></div>';
    echo '<p>A data acima será a 1ª parcela. O cronograma pode atravessar anos normalmente.</p>';
    echo '</div>';

    echo '<div class="form-actions"><button class="btn primary expenses-save">Registrar gasto</button></div>';
    echo '</form>';
    echo '</section>';

    echo '<div class="expenses-two-col">';
    echo '<section class="panel expenses-category-chart" data-expenses-category-period>';
    echo '<div class="panel-head"><div><span class="eyebrow">POR CATEGORIA</span><h2>'.expenses_e($months[$month]).' / '.$year.'</h2></div><strong>'.expenses_money($periodTotal).'</strong></div>';
    if(!$categoryTotals){
        echo '<div class="expenses-empty">Ainda não há gastos neste período.</div>';
    }else{
        foreach($categoryTotals as $row){
            $pct=$maxCategory>0?max(4,min(100,round(((float)$row['total']/$maxCategory)*100,1))):0;
            echo '<div class="expenses-bar-row"><div><span>'.expenses_e($row['category']).'</span><strong>'.expenses_money($row['total']).'</strong></div><i><b style="width:'.$pct.'%"></b></i></div>';
        }
    }
    echo '</section>';

    echo '<section class="panel expenses-commitments">';
    echo '<div class="panel-head"><div><span class="eyebrow">COMPROMISSOS</span><h2>Parcelados e mensais</h2><p class="muted">Detalhes ficam recolhidos até você precisar.</p></div></div>';
    echo '<div class="expenses-commitment-summary"><div><span>Parcelamentos</span><strong>'.count($installmentGroups).'</strong></div><div><span>Mensais ativos</span><strong>'.count($recurringGroups).'</strong></div></div>';
    echo '<a class="btn ghost small" href="#expenses-installments">Gerenciar</a>';
    echo '</section>';
    echo '</div>';

    echo '<section class="panel expenses-history" id="expenses-history" data-expenses-history-period>';
    echo '<div class="panel-head"><div><span class="eyebrow">LANÇAMENTOS</span><h2>'.expenses_e($months[$month]).' / '.$year.'</h2></div><strong>'.count($history).' registro(s)</strong></div>';
    if(!$history){
        echo '<div class="expenses-empty">Nenhum gasto registrado neste mês.</div>';
    }else{
        echo '<div class="expenses-table-wrap"><table class="expenses-table"><thead><tr><th>Data</th><th>Gasto</th><th>Categoria</th><th>Tipo</th><th>Status</th><th>Valor</th></tr></thead><tbody>';
        foreach($history as $row){
            $typeLabel=$types[(string)$row['entry_type']]??(string)$row['entry_type'];
            $typeDetail=$typeLabel;
            if((string)$row['entry_type']==='installment') $typeDetail.=' '.(int)$row['occurrence_no'].'/'.(int)$row['installment_count'];
            $status=expenses_status_label($row);
            $statusClass=(string)$row['status']==='paid'?'done':'planned';
            if($status==='Vencida') $statusClass='late';
            echo '<tr>';
            echo '<td data-label="Data">'.expenses_e(date('d/m/Y',strtotime((string)$row['display_date']))).'</td>';
            echo '<td data-label="Gasto"><strong>'.expenses_e($row['description']).'</strong></td>';
            echo '<td data-label="Categoria">'.expenses_e($row['category_name_snapshot']).'</td>';
            echo '<td data-label="Tipo">'.expenses_e($typeDetail).'</td>';
            echo '<td data-label="Status"><span class="expenses-status '.$statusClass.'">'.expenses_e($status).'</span></td>';
            echo '<td data-label="Valor"><strong>'.expenses_money($row['display_amount']).'</strong></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';

    echo '<section class="panel expenses-installments" id="expenses-installments">';
    echo '<div class="panel-head"><div><span class="eyebrow">PARCELAMENTOS</span><h2>Compras parceladas</h2><p class="muted">Antecipe só quando quiser. Atual + última, parcelas específicas ou quitação total.</p></div></div>';
    if(!$installmentGroups){
        echo '<div class="expenses-empty">Nenhuma compra parcelada registrada.</div>';
    }else{
        foreach($installmentGroups as $group){
            $expenseId=(int)$group['id'];
            $parts=expenses_installments($expenseId);
            echo '<details class="expenses-installment-card" data-installment-card>';
            echo '<summary><div><strong>'.expenses_e($group['description']).'</strong><span>'.expenses_e($group['category_name_snapshot']).' · '.(int)$group['installment_count'].'x</span></div>';
            echo '<div><strong>'.expenses_money($group['pending_total']).' restante</strong><span>'.(int)$group['paid_count'].'/'.(int)$group['installment_count'].' registradas</span></div></summary>';
            echo '<form method="post" class="expenses-installment-form">';
            echo '<input type="hidden" name="csrf" value="'.expenses_e(adm_csrf()).'"><input type="hidden" name="action" value="expense_installments_pay"><input type="hidden" name="expense_id" value="'.$expenseId.'">';
            echo '<div class="expenses-installment-actions"><button type="button" class="btn ghost small" data-installment-shortcut="current-last">Atual + última</button><label>Últimas <input type="number" min="1" max="24" value="2" data-last-n></label><button type="button" class="btn ghost small" data-installment-shortcut="last-n">Selecionar</button><button type="button" class="btn ghost small" data-installment-shortcut="all">Quitar saldo</button></div>';
            echo '<div class="expenses-installment-list">';
            foreach($parts as $part){
                $paid=(string)$part['status']==='paid';
                $anticipated=(string)($part['payment_kind']??'')==='anticipated';
                echo '<label class="expenses-installment-row'.($paid?' paid':'').'">';
                if(!$paid) echo '<input type="checkbox" name="occurrence_ids[]" value="'.(int)$part['id'].'" data-installment-check>';
                else echo '<span class="expenses-check-done">✓</span>';
                echo '<span><strong>'.(int)$part['occurrence_no'].'/'.(int)$group['installment_count'].'</strong><small>Venc. '.expenses_e(date('d/m/Y',strtotime((string)$part['original_due_date']))).'</small></span>';
                echo '<span><strong>'.expenses_money($part['original_amount']).'</strong><small>'.($anticipated?'Antecipada':($paid?'Registrada':'Pendente')).'</small></span>';
                if(!$paid) echo '<input class="expenses-paid-input" name="paid_amount['.(int)$part['id'].']" value="'.expenses_e(number_format((float)$part['original_amount'],2,',','.')).'" inputmode="decimal" aria-label="Valor pago">';
                echo '</label>';
            }
            echo '</div>';
            echo '<div class="expenses-pay-footer"><label><span>Data do pagamento</span><input type="date" name="payment_date" value="'.expenses_e(date('Y-m-d')).'"></label><button class="btn primary expenses-save">Registrar selecionadas</button></div>';
            echo '</form></details>';
        }
    }
    echo '</section>';

    echo '<section class="panel expenses-recurring" id="expenses-recurring">';
    echo '<div class="panel-head"><div><span class="eyebrow">MENSAIS</span><h2>Gastos recorrentes</h2></div></div>';
    if(!$recurringGroups){
        echo '<div class="expenses-empty">Nenhum gasto mensal ativo.</div>';
    }else{
        echo '<div class="expenses-recurring-list">';
        foreach($recurringGroups as $row){
            echo '<article><div><strong>'.expenses_e($row['description']).'</strong><span>'.expenses_e($row['category_name_snapshot']).' · '.expenses_money($row['unit_amount']).'/mês</span></div>';
            echo '<form method="post" onsubmit="return confirm(\'Encerrar esta recorrência? O histórico anterior será preservado.\')">';
            echo '<input type="hidden" name="csrf" value="'.expenses_e(adm_csrf()).'"><input type="hidden" name="action" value="expense_recurring_stop"><input type="hidden" name="expense_id" value="'.(int)$row['id'].'"><input type="hidden" name="stop_on" value="'.expenses_e(date('Y-m-d')).'"><button class="btn ghost small">Encerrar</button></form>';
            echo '</article>';
        }
        echo '</div>';
    }
    echo '</section>';

    echo '<section class="panel expenses-categories" id="expenses-categories">';
    echo '<details><summary><div><span class="eyebrow">ORGANIZAÇÃO</span><strong>Gerenciar categorias</strong></div><span>'.count($categories).' ativas</span></summary>';
    echo '<div class="expenses-category-manager">';
    echo '<form method="post" class="expenses-new-category"><input type="hidden" name="csrf" value="'.expenses_e(adm_csrf()).'"><input type="hidden" name="action" value="expense_category_save"><input name="name" maxlength="120" required placeholder="Nova categoria"><button class="btn primary small">Adicionar</button></form>';
    echo '<div class="expenses-category-list">';
    foreach($allCategories as $category){
        $active=(int)$category['active']===1;
        echo '<article class="'.($active?'':'archived').'">';
        if($active){
            echo '<form method="post" class="expenses-category-edit"><input type="hidden" name="csrf" value="'.expenses_e(adm_csrf()).'"><input type="hidden" name="action" value="expense_category_save"><input type="hidden" name="category_id" value="'.(int)$category['id'].'"><input name="name" maxlength="120" value="'.expenses_e($category['name']).'"><button class="btn ghost small">Salvar</button></form>';
            echo '<form method="post" onsubmit="return confirm(\'Arquivar esta categoria? Os lançamentos antigos continuam intactos.\')"><input type="hidden" name="csrf" value="'.expenses_e(adm_csrf()).'"><input type="hidden" name="action" value="expense_category_archive"><input type="hidden" name="category_id" value="'.(int)$category['id'].'"><button class="expenses-archive-button">Arquivar</button></form>';
        }else{
            echo '<div><strong>'.expenses_e($category['name']).'</strong><small>Arquivada · '.(int)$category['usage_count'].' lançamento(s)</small></div>';
        }
        echo '</article>';
    }
    echo '</div></div></details>';
    echo '</section>';

    echo '</div>';
}
