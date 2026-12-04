<?php
declare(strict_types=1);
require_once __DIR__.'/finance_communications.php';

/**
 * Dedicated, authenticated Finance Lab e-mail view. All GET operations here
 * are read-only; neither auto-dispatch nor queue preparation runs on opening.
 */
function finance_email_center_h(mixed $value): string
{
    return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}
function finance_email_center_date(mixed $value): string
{
    $raw=trim((string)$value);
    if($raw==='') return '—';
    $ts=strtotime($raw);
    return $ts===false?finance_email_center_h($raw):date('d/m/Y H:i',$ts);
}
function finance_email_center_types(): array
{
    return ['all'=>'Todas as etapas','reminder_3d'=>'3 dias antes','due_today'=>'Vence hoje','overdue'=>'Em atraso','payment_thanks'=>'Pagamento confirmado'];
}
function finance_email_center_filters(array $input): array
{
    $explicitStatus=isset($input['status']);
    $status=(string)($input['status']??'sent');
    $allowed=['pending','prepared','retry','exhausted','sent','snoozed','sending','resolved','superseded','dismissed','all'];
    if(!in_array($status,$allowed,true))$status='sent';
    $box=(string)($input['box']??'');
    if($box===''){
        $box=$explicitStatus?match($status){
            'pending','prepared'=>'queue','retry','exhausted'=>'errors',
            'sent'=>'outbox',default=>'history'
        }:'outbox';
    }
    if(!in_array($box,['inbox','outbox','queue','errors','history','settings'],true))$box='outbox';
    if(!$explicitStatus)$status=match($box){
        'queue'=>'pending','errors'=>'retry','history'=>'all',default=>'sent'
    };
    $type=(string)($input['type']??'all');
    if(!isset(finance_email_center_types()[$type])) $type='all';
    return [
        'status'=>$status,'type'=>$type,'box'=>$box,
        'q'=>mb_substr(trim((string)($input['q']??'')),0,90),
        'page'=>max(1,min(10000,(int)($input['page']??1)))
    ];
}
function finance_email_center_url(array $filters): string
{
    return '/admin/billing-email.php?'.http_build_query($filters);
}
function finance_email_center_data(array $filters): array
{
    $empty=['rows'=>[],'total'=>0,'pages'=>1,'counts'=>[],'smtp'=>finance_mailer_public_config(),
      'last_dispatch_at'=>(string)adm_setting('billing_email_last_dispatch_at',''),
      'last_dispatch_json'=>(string)adm_setting('billing_email_last_dispatch_json','{}'),
      'worker_last_start'=>(string)adm_setting('worker_lane_central_last_start_at',''),
      'worker_status'=>(string)adm_setting('worker_lane_central_last_status','indisponivel')];
    if(!adm_table_exists('billing_communications')) return $empty;

    $db=adm_db();
    $all=$db->query("SELECT
      COUNT(*) total,
      COALESCE(SUM(CASE WHEN status IN ('prepared','retry') THEN 1 ELSE 0 END),0) pending,
      COALESCE(SUM(CASE WHEN status='prepared' THEN 1 ELSE 0 END),0) prepared,
      COALESCE(SUM(CASE WHEN status='retry' THEN 1 ELSE 0 END),0) retry,
      COALESCE(SUM(CASE WHEN status='retry' AND COALESCE(send_attempts,0)>=5 THEN 1 ELSE 0 END),0) exhausted,
      COALESCE(SUM(CASE WHEN status='sent' THEN 1 ELSE 0 END),0) sent,
      COALESCE(SUM(CASE WHEN status='snoozed' THEN 1 ELSE 0 END),0) snoozed,
      COALESCE(SUM(CASE WHEN status='sending' THEN 1 ELSE 0 END),0) sending
      FROM billing_communications WHERE channel='email'")->fetch();
    $empty['counts']=$all?:[];

    $where=["bc.channel='email'"];
    $params=[];
    switch($filters['status']){
        case 'pending': $where[]="bc.status IN ('prepared','retry')";break;
        case 'exhausted': $where[]="bc.status='retry' AND COALESCE(bc.send_attempts,0)>=5";break;
        case 'all': break;
        default:
            $where[]='bc.status=?';
            $params[]=$filters['status'];
    }
    if($filters['type']!=='all'){$where[]='bc.communication_type=?';$params[]=$filters['type'];}
    if($filters['q']!==''){
        $term='%'.$filters['q'].'%';
        $where[]="(cl.name LIKE ? OR cl.company_name LIKE ? OR cl.email LIKE ?
            OR bc.recipient LIKE ? OR bc.subject LIKE ? OR bc.message LIKE ?)";
        for($i=0;$i<6;$i++)$params[]=$term;
    }
    $condition=implode(' AND ',$where);
    $from=" FROM billing_communications bc
        LEFT JOIN billing_clients cl ON cl.id=bc.client_id
        LEFT JOIN billing_charges c ON c.id=bc.charge_id
        LEFT JOIN billing_payments p ON p.id=bc.payment_id
        WHERE ".$condition;

    $count=$db->prepare('SELECT COUNT(*)'.$from);
    $count->execute($params);
    $total=(int)$count->fetchColumn();
    $perPage=20;
    $pages=max(1,(int)ceil($total/$perPage));
    $page=min($filters['page'],$pages);
    $offset=($page-1)*$perPage;

    $select=$db->prepare(
        'SELECT bc.*,cl.name client_name,cl.company_name client_company,
            cl.email client_email,c.amount charge_amount,c.due_date charge_due_date,
            c.status charge_status,p.amount payment_amount,p.paid_at payment_date,
            CASE WHEN bc.last_attempt_at IS NULL
                  OR bc.last_attempt_at<=DATE_SUB(NOW(),INTERVAL 15 MINUTE)
                 THEN 1 ELSE 0 END cooldown_ready'
        .$from.' ORDER BY bc.prepared_at DESC,bc.id DESC LIMIT '.$perPage.' OFFSET '.$offset
    );
    $select->execute($params);
    $empty['rows']=$select->fetchAll()?:[];
    $empty['total']=$total;
    $empty['pages']=$pages;
    $empty['page']=$page;
    return $empty;
}
function finance_email_center_status_label(string $value): string
{
    return [
        'prepared'=>'Preparado','retry'=>'Falhou · retry','sent'=>'Enviado',
        'snoozed'=>'Adiado','sending'=>'Em verificação',
        'resolved'=>'Encerrado','superseded'=>'Substituído',
        'dismissed'=>'Dispensado'
    ][$value]??ucfirst($value);
}
function finance_email_center_type_label(string $type): string
{
    return finance_email_center_types()[$type]??'Comunicação';
}
function finance_email_center_can_send(array $row,array $smtp): array
{
    $status=(string)($row['status']??'');
    $attempts=max(0,(int)($row['send_attempts']??0));
    if(!in_array($status,['prepared','retry'],true))return [false,'Esta comunicação não está pendente.'];
    if($attempts>=6)return [false,'Limite de 6 tentativas atingido. Revisão administrativa necessária.'];
    if(empty($smtp['enabled'])||empty($smtp['password_configured'])||
        trim((string)($smtp['last_test_ok_at']??''))===''){
        return [false,'SMTP desativado ou ainda não testado.'];
    }
    if(!filter_var((string)($row['recipient']??''),FILTER_VALIDATE_EMAIL)){
        return [false,'Destinatário inválido. Atualize o cadastro.'];
    }
    if(strtolower(trim((string)($row['client_email']??'')))!==strtolower(trim((string)($row['recipient']??'')))){
        return [false,'O e-mail do cadastro mudou. Gere uma comunicação atualizada.'];
    }
    // MySQL NOW() is authoritative for the cooldown because PHP and MySQL
    // can have different timezone settings on shared hosting.
    if((int)($row['cooldown_ready']??0)!==1){
        return [false,'Aguarde 15 minutos desde a última tentativa.'];
    }
    // Financial revalidation is authoritative only at the POST, after lock.
    return [true,$attempts===5?'5/5 tentativas: nova tentativa excepcional sujeita a confirmação.':'Revalidaremos a cobrança e o destinatário antes de enviar.'];
}
