<?php

declare(strict_types=1);

require_once __DIR__ . '/finance_mailer.php';

function finance_comms_default_templates(): array
{
    return array(
        'reminder_3d'=>'Olá, {cliente}. Lembrando que sua cobrança Cotativa referente a {servico} vence em {vencimento}, no valor de {valor}. {link}',
        'due_today'=>'Olá, {cliente}. Sua cobrança Cotativa referente a {servico} vence hoje, no valor de {valor}. {link}',
        'overdue'=>'Olá, {cliente}. Identificamos que a cobrança Cotativa referente a {servico}, com vencimento em {vencimento}, ainda possui saldo de {valor}. {link}',
        'thanks'=>'Olá, {cliente}. Pagamento de {valor} confirmado. Obrigado! {documento}'
    );
}

function finance_comms_templates(): array
{
    $defaults=finance_comms_default_templates();
    return array(
        'reminder_3d'=>(string)adm_setting('billing_comm_template_reminder_3d',$defaults['reminder_3d']),
        'due_today'=>(string)adm_setting('billing_comm_template_due_today',$defaults['due_today']),
        'overdue'=>(string)adm_setting('billing_comm_template_overdue',$defaults['overdue']),
        'thanks'=>(string)adm_setting('billing_comm_template_thanks',$defaults['thanks'])
    );
}

function finance_comms_save_templates(array $input): void
{
    $map=array(
        'reminder_3d'=>'billing_comm_template_reminder_3d',
        'due_today'=>'billing_comm_template_due_today',
        'overdue'=>'billing_comm_template_overdue',
        'thanks'=>'billing_comm_template_thanks'
    );
    $defaults=finance_comms_default_templates();

    foreach($map as $field=>$setting){
        $value=trim((string)($input[$field] ?? ''));
        if($value==='') $value=$defaults[$field];
        if(strlen($value)>3000) throw new RuntimeException('Um dos modelos de mensagem excede o limite permitido.');
        adm_set_setting($setting,$value);
    }

    adm_audit('finance_lab_communication_templates_updated','billing_communication_templates','default',array(
        'source'=>'finance_lab_v4.25.18'
    ));
    adm_log('FINANCE_LAB_COMMUNICATION_TEMPLATES_UPDATED',array('source'=>'finance_lab_v4.25.18'));
}

function finance_comms_replace(string $template,array $vars): string
{
    $replace=array();
    foreach($vars as $key=>$value){
        $replace['{'.$key.'}']=(string)$value;
    }
    $message=strtr($template,$replace);
    $message=preg_replace('/\{[a-z_]+\}/i','',$message) ?? $message;
    $message=preg_replace('/[ \t]{2,}/',' ',$message) ?? $message;
    $message=preg_replace('/\s+([,.!?;:])/','$1',$message) ?? $message;
    return trim($message);
}

function finance_comms_charge_service(array $row): string
{
    $service=trim((string)($row['one_off_title'] ?? ''));
    if($service!=='') return $service;
    $service=trim((string)($row['contract_title'] ?? ''));
    if($service!=='') return $service;
    $service=trim((string)($row['description'] ?? ''));
    if($service!=='') return $service;
    return 'servicos Cotativa';
}

function finance_comms_fingerprint(string $type,string $entity,int $id,string $date='',string $channel='whatsapp'): string
{
    $base=$type.'|'.$entity.'|'.$id.'|'.$date;
    if($channel!=='whatsapp') $base.='|'.$channel;
    return hash('sha256',$base);
}

function finance_comms_exists(string $fingerprint): bool
{
    $st=adm_db()->prepare("SELECT COUNT(*) FROM billing_communications WHERE fingerprint=?");
    $st->execute(array($fingerprint));
    return (int)$st->fetchColumn()>0;
}

function finance_comms_charge_link(array $row): string
{
    $competencyId=(int)($row['competency_id'] ?? 0);
    $clientId=(int)($row['client_id'] ?? 0);
    if($competencyId<=0 || $clientId<=0) return '';

    try{
        $share=finance_lab_create_share_link(array(
            'client_id'=>$clientId,
            'competency_id'=>$competencyId
        ));
        return (string)($share['url'] ?? '');
    }catch(Throwable $e){
        adm_log('FINANCE_LAB_COMMUNICATION_LINK_SKIPPED',array(
            'client_id'=>$clientId,
            'competency_id'=>$competencyId,
            'reason'=>$e->getMessage()
        ));
        return '';
    }
}

function finance_comms_insert(array $row): int
{
    $channel=(string)($row['channel']??'whatsapp');
    if(!in_array($channel,['whatsapp','email'],true)) $channel='whatsapp';
    $st=adm_db()->prepare(
        "INSERT INTO billing_communications
        (client_id,charge_id,payment_id,document_id,communication_type,channel,fingerprint,recipient,subject,message,related_url,status,prepared_at,sent_at,sent_by,created_at,updated_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,'prepared',NOW(),NULL,NULL,NOW(),NOW())"
    );
    $st->execute(array(
        (int)$row['client_id'],
        !empty($row['charge_id'])?(int)$row['charge_id']:null,
        !empty($row['payment_id'])?(int)$row['payment_id']:null,
        !empty($row['document_id'])?(int)$row['document_id']:null,
        (string)$row['communication_type'],
        $channel,
        (string)$row['fingerprint'],
        (string)($row['recipient'] ?? ''),
        (string)($row['subject'] ?? ''),
        (string)$row['message'],
        (string)($row['related_url'] ?? '')
    ));
    return (int)adm_db()->lastInsertId();
}

function finance_comms_subject(string $type,string $service=''): string
{
    $suffix=$service!==''?' · '.$service:'';
    $map=array(
        'reminder_3d'=>'Lembrete de vencimento'.$suffix.' · Cotativa',
        'due_today'=>'Sua cobrança vence hoje'.$suffix.' · Cotativa',
        'overdue'=>'Cobrança em aberto'.$suffix.' · Cotativa',
        'payment_thanks'=>'Pagamento confirmado'.$suffix.' · Cotativa',
    );
    return isset($map[$type])?$map[$type]:'Cobranca Cotativa';
}

function finance_comms_prepare_charge(array $row,string $type,string $template,string $channel='whatsapp'): ?int
{
    $chargeId=(int)$row['charge_id'];
    finance_comms_supersede_charge($chargeId,$type);
    $fingerprint=finance_comms_fingerprint($type,'charge',$chargeId,(string)($row['due_date'] ?? ''),$channel);
    if(finance_comms_exists($fingerprint)) return null;

    $remaining=max(0.0,round((float)$row['amount']-(float)$row['paid_amount'],2));
    if($remaining<=0.001) return null;

    $recipient=$channel==='email'?trim((string)($row['email']??'')):trim((string)($row['whatsapp']??''));
    if($channel==='email'&&!filter_var($recipient,FILTER_VALIDATE_EMAIL)) return null;

    $url=finance_comms_charge_link($row);
    $company=trim((string)($row['company_name'] ?? ''));
    $client=trim((string)($row['client_name'] ?? 'Cliente'));
    $service=finance_comms_charge_service($row);

    $message=finance_comms_replace($template,array(
        'cliente'=>$client,
        'empresa'=>$company,
        'valor'=>finance_lab_money($remaining),
        'vencimento'=>!empty($row['due_date'])?date('d/m/Y',strtotime((string)$row['due_date'])):'',
        'servico'=>$service,
        'link'=>$url!==''?'Consulte e pague: '.$url:''
    ));

    return finance_comms_insert(array(
        'client_id'=>(int)$row['client_id'],
        'charge_id'=>$chargeId,
        'communication_type'=>$type,
        'channel'=>$channel,
        'fingerprint'=>$fingerprint,
        'recipient'=>$recipient,
        'subject'=>finance_comms_subject($type,$service),
        'message'=>$message,
        'related_url'=>$url
    ));
}

function finance_comms_prepare_thanks(array $row,string $template,string $channel='whatsapp'): ?int
{
    $paymentId=(int)$row['payment_id'];
    $chargeId=(int)($row['charge_id'] ?? 0);
    $chargeAmount=(float)($row['charge_amount'] ?? 0);
    $chargePaid=(float)($row['charge_paid_amount'] ?? 0);
    $chargeStatus=(string)($row['charge_status'] ?? '');
    $fullySettled=in_array($chargeStatus,array('paid','cancelled'),true)
        || ($chargeAmount>0 && $chargePaid+0.001>=$chargeAmount);
    if($chargeId>0 && $fullySettled){
        adm_db()->prepare(
            "UPDATE billing_communications
             SET status='resolved',snoozed_until=NULL,updated_at=NOW()
             WHERE charge_id=?
               AND status IN ('prepared','snoozed','retry')"
        )->execute(array($chargeId));
    }

    $fingerprint=finance_comms_fingerprint('payment_thanks','payment',$paymentId,(string)($row['paid_at'] ?? ''),$channel);
    if(finance_comms_exists($fingerprint)) return null;

    $recipient=$channel==='email'?trim((string)($row['email']??'')):trim((string)($row['whatsapp']??''));
    if($channel==='email'&&!filter_var($recipient,FILTER_VALIDATE_EMAIL)) return null;

    $documentId=null;
    $documentUrl='';
    try{
        $generated=finance_documents_generate_receipt(array(
            'client_id'=>(int)$row['client_id'],
            'payment_id'=>$paymentId
        ));
        $doc=$generated['document'] ?? null;
        if(is_array($doc) && !empty($doc['id'])){
            $documentId=(int)$doc['id'];
            $share=finance_documents_create_share_link(array(
                'client_id'=>(int)$row['client_id'],
                'document_id'=>$documentId
            ));
            $documentUrl=(string)($share['url'] ?? '');
        }
    }catch(Throwable $e){
        adm_log('FINANCE_LAB_COMMUNICATION_RECEIPT_SKIPPED',array(
            'payment_id'=>$paymentId,
            'reason'=>$e->getMessage()
        ));
    }

    $client=trim((string)($row['client_name'] ?? 'Cliente'));
    $company=trim((string)($row['company_name'] ?? ''));
    $service=finance_comms_charge_service($row);
    $message=finance_comms_replace($template,array(
        'cliente'=>$client,
        'empresa'=>$company,
        'valor'=>finance_lab_money($row['payment_amount'] ?? 0),
        'vencimento'=>'',
        'servico'=>$service,
        'link'=>'',
        'documento'=>$documentUrl!==''?'Seu recibo: '.$documentUrl:'Pagamento confirmado pela Cotativa.'
    ));

    return finance_comms_insert(array(
        'client_id'=>(int)$row['client_id'],
        'charge_id'=>$chargeId,
        'payment_id'=>$paymentId,
        'document_id'=>$documentId,
        'communication_type'=>'payment_thanks',
        'channel'=>$channel,
        'fingerprint'=>$fingerprint,
        'recipient'=>$recipient,
        'subject'=>finance_comms_subject('payment_thanks',$service),
        'message'=>$message,
        'related_url'=>$documentUrl
    ));
}
function finance_comms_release_snoozed(): int
{
    if(!adm_table_exists('billing_communications')) return 0;

    $st=adm_db()->prepare(
        "UPDATE billing_communications
         SET status='prepared',snoozed_until=NULL,updated_at=NOW()
         WHERE status='snoozed'
           AND snoozed_until IS NOT NULL
           AND snoozed_until<=NOW()"
    );
    $st->execute();
    return (int)$st->rowCount();
}

function finance_comms_resolve_closed_charges(): int
{
    if(!adm_table_exists('billing_communications')) return 0;

    $st=adm_db()->prepare(
        "UPDATE billing_communications bc
         JOIN billing_charges c ON c.id=bc.charge_id
         SET bc.status='resolved',bc.snoozed_until=NULL,bc.updated_at=NOW()
         WHERE bc.status IN ('prepared','snoozed','retry')
           AND c.status IN ('paid','cancelled')"
    );
    $st->execute();
    return (int)$st->rowCount();
}

function finance_comms_revalidate_pending_charge_stages(?DateTimeImmutable $clock=null): array
{
    if(!adm_table_exists('billing_communications')){
        return array('checked'=>0,'superseded'=>0,'resolved'=>0);
    }

    $clock=$clock ?: (function_exists('finance_mailer_now')
        ? finance_mailer_now()
        : new DateTimeImmutable('now',new DateTimeZone('America/Sao_Paulo')));
    $today=$clock->format('Y-m-d');
    $plus3=$clock->modify('+3 days')->format('Y-m-d');
    $paidExpr=finance_payment_effective_paid_sql('c','cp');

    $st=adm_db()->query(
        "SELECT bc.id communication_id,bc.charge_id,bc.communication_type,bc.channel,bc.fingerprint,
                c.status charge_status,c.amount,c.due_date,
                ".$paidExpr." paid_amount
         FROM billing_communications bc
         JOIN billing_charges c ON c.id=bc.charge_id
         LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
         WHERE bc.status IN ('prepared','snoozed','retry')
           AND bc.communication_type IN ('reminder_3d','due_today','overdue')
         ORDER BY bc.id ASC"
    );
    $rows=$st->fetchAll() ?: array();

    $superseded=0;
    $resolved=0;

    foreach($rows as $row){
        $communicationId=(int)($row['communication_id']??0);
        $chargeId=(int)($row['charge_id']??0);
        if($communicationId<=0||$chargeId<=0) continue;

        $status=(string)($row['charge_status']??'');
        $remaining=max(0.0,round((float)($row['amount']??0)-(float)($row['paid_amount']??0),2));
        if($status==='cancelled'||$remaining<=0.001){
            $upd=adm_db()->prepare(
                "UPDATE billing_communications
                 SET status='resolved',snoozed_until=NULL,last_error=NULL,updated_at=NOW()
                 WHERE id=? AND status IN ('prepared','snoozed','retry')"
            );
            $upd->execute(array($communicationId));
            if($upd->rowCount()>0) $resolved++;
            continue;
        }

        $due=(string)($row['due_date']??'');
        $expectedType=null;
        if($due!==''&&$due>$today&&$due<=$plus3) $expectedType='reminder_3d';
        elseif($due===$today) $expectedType='due_today';
        elseif($due!==''&&$due<$today) $expectedType='overdue';

        $channel=(string)($row['channel']??'whatsapp');
        $expectedFingerprint=$expectedType!==null
            ? finance_comms_fingerprint($expectedType,'charge',$chargeId,$due,$channel)
            : '';

        $typeChanged=$expectedType===null || (string)($row['communication_type']??'')!==$expectedType;
        $dateChanged=$expectedType!==null && (string)($row['fingerprint']??'')!==$expectedFingerprint;

        if($typeChanged||$dateChanged){
            $upd=adm_db()->prepare(
                "UPDATE billing_communications
                 SET status='superseded',snoozed_until=NULL,last_error=NULL,updated_at=NOW()
                 WHERE id=? AND status IN ('prepared','snoozed','retry')"
            );
            $upd->execute(array($communicationId));
            if($upd->rowCount()>0){
                $superseded++;
                adm_log('FINANCE_COMMUNICATION_STAGE_SUPERSEDED',array(
                    'communication_id'=>$communicationId,
                    'charge_id'=>$chargeId,
                    'from_type'=>(string)($row['communication_type']??''),
                    'to_type'=>$expectedType,
                    'due_date'=>$due,
                    'reason'=>$typeChanged?'stage_changed':'due_date_changed'
                ));
            }
        }
    }

    return array(
        'checked'=>count($rows),
        'superseded'=>$superseded,
        'resolved'=>$resolved
    );
}

function finance_comms_supersede_charge(int $chargeId,string $type): int
{
    if($chargeId<=0) return 0;

    $prior=array();
    if($type==='due_today') $prior=array('reminder_3d');
    if($type==='overdue') $prior=array('reminder_3d','due_today');
    if(!$prior) return 0;

    $marks=implode(',',array_fill(0,count($prior),'?'));
    $params=array_merge(array($chargeId),$prior);
    $st=adm_db()->prepare(
        "UPDATE billing_communications
         SET status='superseded',snoozed_until=NULL,updated_at=NOW()
         WHERE charge_id=?
           AND status IN ('prepared','snoozed','retry')
           AND communication_type IN (".$marks.")"
    );
    $st->execute($params);
    return (int)$st->rowCount();
}

function finance_comms_snooze(array $input): void
{
    $id=(int)($input['communication_id'] ?? 0);
    $days=max(1,min(7,(int)($input['days'] ?? 1)));
    if($id<=0) throw new RuntimeException('Comunicacao invalida.');

    $st=adm_db()->prepare("SELECT * FROM billing_communications WHERE id=? LIMIT 1");
    $st->execute(array($id));
    $row=$st->fetch();
    if(!$row) throw new RuntimeException('Comunicacao nao encontrada.');
    if(!in_array((string)$row['status'],array('prepared','retry'),true)) throw new RuntimeException('Somente comunicacoes pendentes podem ser adiadas.');

    $until=date('Y-m-d H:i:s',time()+($days*86400));
    adm_db()->prepare(
        "UPDATE billing_communications
         SET status='snoozed',snoozed_until=?,updated_at=NOW()
         WHERE id=?"
    )->execute(array($until,$id));

    adm_audit('finance_lab_communication_snoozed','billing_communication',(string)$id,array(
        'days'=>$days,
        'snoozed_until'=>$until,
        'source'=>'finance_lab_v4.25.18'
    ));
    adm_log('FINANCE_LAB_COMMUNICATION_SNOOZED',array('communication_id'=>$id,'days'=>$days));
}

function finance_comms_dismiss(array $input): void
{
    $id=(int)($input['communication_id'] ?? 0);
    if($id<=0) throw new RuntimeException('Comunicacao invalida.');

    $st=adm_db()->prepare("SELECT * FROM billing_communications WHERE id=? LIMIT 1");
    $st->execute(array($id));
    $row=$st->fetch();
    if(!$row) throw new RuntimeException('Comunicacao nao encontrada.');
    if(!in_array((string)$row['status'],array('prepared','snoozed','retry'),true)) return;

    adm_db()->prepare(
        "UPDATE billing_communications
         SET status='dismissed',snoozed_until=NULL,updated_at=NOW()
         WHERE id=?"
    )->execute(array($id));

    adm_audit('finance_lab_communication_dismissed','billing_communication',(string)$id,array(
        'client_id'=>(int)$row['client_id'],
        'communication_type'=>(string)$row['communication_type'],
        'source'=>'finance_lab_v4.25.18'
    ));
    adm_log('FINANCE_LAB_COMMUNICATION_DISMISSED',array('communication_id'=>$id,'client_id'=>(int)$row['client_id']));
}

function finance_comms_prepare_queue(string $source='manual'): array
{
    if(!adm_table_exists('billing_communications')) throw new RuntimeException('A Central de Comunicacoes ainda nao esta disponivel.');

    finance_comms_release_snoozed();
    finance_comms_resolve_closed_charges();

    $templates=finance_comms_templates();
    $created=0;
    $skipped=0;
    $clock=function_exists('finance_mailer_now')?finance_mailer_now():new DateTimeImmutable('now',new DateTimeZone('America/Sao_Paulo'));
    $revalidated=finance_comms_revalidate_pending_charge_stages($clock);
    $today=$clock->format('Y-m-d');
    $plus3=$clock->modify('+3 days')->format('Y-m-d');

    $paidExpr=finance_payment_effective_paid_sql('c','cp');
    $chargeSt=adm_db()->prepare(
        "SELECT c.id charge_id,c.client_id,c.competency_id,c.one_off_id,c.description,c.amount,c.due_date,c.status,
                ".$paidExpr." paid_amount,
                cl.name client_name,cl.company_name,cl.whatsapp,cl.email,
                ct.title contract_title,o.title one_off_title
         FROM billing_charges c
         LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
         JOIN billing_clients cl ON cl.id=c.client_id
         LEFT JOIN billing_contracts ct ON ct.id=c.contract_id
         LEFT JOIN billing_one_offs o ON o.id=c.one_off_id
         WHERE c.status<>'cancelled'
           AND GREATEST(c.amount-".$paidExpr.",0)>0.001
           AND c.due_date IS NOT NULL
           AND c.due_date<=?
         ORDER BY c.due_date ASC,c.id ASC"
    );
    $chargeSt->execute(array($plus3));
    $charges=$chargeSt->fetchAll() ?: array();

    foreach($charges as $row){
        $due=(string)($row['due_date'] ?? '');
        if($due==='') continue;

        $type=null;$template='';
        if($due>$today && $due<=$plus3){
            $type='reminder_3d';$template=$templates['reminder_3d'];
        }elseif($due===$today){
            $type='due_today';$template=$templates['due_today'];
        }elseif($due<$today){
            $type='overdue';$template=$templates['overdue'];
        }

        if($type!==null){
            $id=finance_comms_prepare_charge($row,$type,$template,'whatsapp');
            if($id) $created++; else $skipped++;
            if(function_exists('finance_mailer_stage_enabled')&&finance_mailer_stage_enabled($type)){
                $emailId=finance_comms_prepare_charge($row,$type,$template,'email');
                if($emailId) $created++; else $skipped++;
            }
        }
    }

    $thanksDays=max(1,min(30,(int)adm_setting('billing_comm_thanks_days',7)));
    $thanksSince=$clock->modify('-'.$thanksDays.' days')->format('Y-m-d H:i:s');
    $pay=adm_db()->prepare(
        "SELECT p.id payment_id,p.client_id,p.charge_id,p.amount payment_amount,p.paid_at,
                c.description,c.contract_id,c.one_off_id,c.amount charge_amount,c.status charge_status,
                COALESCE((SELECT SUM(p2.amount) FROM billing_payments p2 WHERE p2.charge_id=c.id),0) charge_paid_amount,
                cl.name client_name,cl.company_name,cl.whatsapp,cl.email,
                ct.title contract_title,o.title one_off_title
         FROM billing_payments p
         JOIN billing_charges c ON c.id=p.charge_id
         JOIN billing_clients cl ON cl.id=p.client_id
         LEFT JOIN billing_contracts ct ON ct.id=c.contract_id
         LEFT JOIN billing_one_offs o ON o.id=c.one_off_id
         WHERE p.paid_at>=?
         ORDER BY p.paid_at DESC,p.id DESC"
    );
    $pay->execute(array($thanksSince));
    foreach($pay->fetchAll() ?: array() as $row){
        $id=finance_comms_prepare_thanks($row,$templates['thanks'],'whatsapp');
        if($id) $created++; else $skipped++;
        if(function_exists('finance_mailer_stage_enabled')&&finance_mailer_stage_enabled('payment_thanks')){
            $autoStarted=(string)adm_setting('billing_smtp_auto_started_at','');
            $paidAt=(string)($row['paid_at']??'');
            if($autoStarted===''||$paidAt===''||strtotime($paidAt)>=strtotime($autoStarted)){
                $emailId=finance_comms_prepare_thanks($row,$templates['thanks'],'email');
                if($emailId) $created++; else $skipped++;
            }
        }
    }

    adm_audit('finance_lab_communications_prepared','billing_communications','queue',array(
        'created'=>$created,'skipped'=>$skipped,'source'=>'finance_lab_v4.25.18','trigger'=>$source
    ));
    adm_log('FINANCE_LAB_COMMUNICATIONS_PREPARED',array('created'=>$created,'skipped'=>$skipped,'trigger'=>$source));

    return array(
        'created'=>$created,
        'skipped'=>$skipped,
        'trigger'=>$source,
        'revalidated'=>$revalidated
    );
}

function finance_comms_auto_prepare(): array
{
    if(!adm_table_exists('billing_communications')) return array('ran'=>false,'reason'=>'table_missing');

    finance_comms_release_snoozed();
    finance_comms_resolve_closed_charges();

    $enabled=(string)adm_setting('billing_comm_auto_prepare','1');
    if(in_array(strtolower(trim($enabled)),array('0','false','off','no'),true)){
        return array('ran'=>false,'reason'=>'disabled');
    }

    $minutes=max(5,min(120,(int)adm_setting('billing_comm_auto_prepare_minutes',15)));
    $clock=finance_mailer_now();
    $last=(string)adm_setting('billing_comm_last_auto_prepare','');
    $lastTs=false;
    if($last!==''){
        $lastObj=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$last,new DateTimeZone('America/Sao_Paulo'));
        if($lastObj) $lastTs=$lastObj->getTimestamp();
    }
    if($lastTs!==false && $lastTs>($clock->getTimestamp()-($minutes*60))){
        return array('ran'=>false,'reason'=>'throttled','last_at'=>$last);
    }

    $result=finance_comms_prepare_queue('auto');
    $nowText=$clock->format('Y-m-d H:i:s');
    adm_set_setting('billing_comm_last_auto_prepare',$nowText);
    $result['ran']=true;
    $result['last_at']=$nowText;
    return $result;
}

function finance_comms_mark_sent(array $input): void
{
    $id=(int)($input['communication_id'] ?? 0);
    if($id<=0) throw new RuntimeException('Comunicacao invalida.');

    $st=adm_db()->prepare("SELECT * FROM billing_communications WHERE id=? LIMIT 1");
    $st->execute(array($id));
    $row=$st->fetch();
    if(!$row) throw new RuntimeException('Comunicacao nao encontrada.');
    if((string)$row['status']==='sent') return;

    $userId=(int)(adm_user()['id'] ?? 0);
    adm_db()->prepare(
        "UPDATE billing_communications
         SET status='sent',sent_at=NOW(),sent_by=?,updated_at=NOW()
         WHERE id=?"
    )->execute(array($userId?:null,$id));

    adm_audit('finance_lab_communication_sent','billing_communication',(string)$id,array(
        'client_id'=>(int)$row['client_id'],
        'communication_type'=>(string)$row['communication_type'],
        'channel'=>(string)$row['channel'],
        'source'=>'finance_lab_v4.25.18'
    ));
    adm_log('FINANCE_LAB_COMMUNICATION_SENT',array('communication_id'=>$id,'client_id'=>(int)$row['client_id']));
}

function finance_comms_heal_legacy_document_links(): int
{
    if(!adm_table_exists('billing_communications')) return 0;

    $total=0;
    $replacements=array(
        '/app/documento.php?t='=>'/pagamento.php?documento=1&t=',
        '/recibo.php?t='=>'/pagamento.php?documento=1&t='
    );

    foreach($replacements as $old=>$new){
        $st=adm_db()->prepare(
            "UPDATE billing_communications
             SET message=REPLACE(message,?,?),
                 related_url=REPLACE(related_url,?,?),
                 updated_at=NOW()
             WHERE communication_type='payment_thanks'
               AND status IN ('prepared','retry','snoozed')
               AND (message LIKE ? OR related_url LIKE ?)"
        );
        $like='%'.$old.'%';
        $st->execute(array($old,$new,$old,$new,$like,$like));
        $total+=(int)$st->rowCount();
    }

    if($total>0){
        adm_log('FINANCE_LAB_LEGACY_RECEIPT_LINKS_HEALED',array(
            'updated'=>$total,
            'source'=>'finance_lab_v4.26.50'
        ));
    }

    return $total;
}

function finance_comms_dashboard(): array
{
    $result=array(
        'counts'=>array('reminder_3d'=>0,'due_today'=>0,'overdue'=>0,'payment_thanks'=>0,'snoozed'=>0,'sent'=>0),
        'prepared'=>array(),
        'sent'=>array(),
        'templates'=>finance_comms_templates(),
        'smtp'=>function_exists('finance_mailer_public_config')?finance_mailer_public_config():array()
    );
    if(!adm_table_exists('billing_communications')) return $result;

    finance_comms_heal_legacy_document_links();

    $q=adm_db()->query(
        "SELECT bc.*,cl.name client_name,cl.company_name,cl.email client_email,cl.whatsapp client_whatsapp
         FROM billing_communications bc
         JOIN billing_clients cl ON cl.id=bc.client_id
         WHERE bc.status IN ('prepared','retry')
         ORDER BY FIELD(bc.communication_type,'due_today','overdue','reminder_3d','payment_thanks'),bc.prepared_at ASC,bc.id ASC"
    );
    $result['prepared']=$q->fetchAll() ?: array();
    foreach($result['prepared'] as $row){
        $type=(string)$row['communication_type'];
        $channel=(string)($row['channel']??'whatsapp');
        if($channel==='whatsapp'&&isset($result['counts'][$type])) $result['counts'][$type]++;
    }

    $q=adm_db()->query(
        "SELECT bc.*,cl.name client_name,cl.company_name,cl.email client_email,cl.whatsapp client_whatsapp
         FROM billing_communications bc
         JOIN billing_clients cl ON cl.id=bc.client_id
         WHERE bc.status='sent'
         ORDER BY bc.sent_at DESC,bc.id DESC
         LIMIT 40"
    );
    $result['sent']=$q->fetchAll() ?: array();
    $result['counts']['sent']=count($result['sent']);

    $st=adm_db()->query("SELECT COUNT(*) FROM billing_communications WHERE status='snoozed'");
    $result['counts']['snoozed']=(int)$st->fetchColumn();
    $st=adm_db()->query("SELECT COUNT(*) FROM billing_communications WHERE channel='email' AND status='retry'");
    $result['counts']['email_retry']=(int)$st->fetchColumn();
    $result['email_dispatch']=array(
        'last_at'=>(string)adm_setting('billing_email_last_dispatch_at',''),
        'last_json'=>(string)adm_setting('billing_email_last_dispatch_json','{}')
    );
    $result['auto_prepare']=array(
        'enabled'=>(string)adm_setting('billing_comm_auto_prepare','1'),
        'minutes'=>max(5,min(120,(int)adm_setting('billing_comm_auto_prepare_minutes',15))),
        'last_at'=>(string)adm_setting('billing_comm_last_auto_prepare','')
    );

    return $result;
}


function finance_comms_type_label(string $type): string
{
    $labels=array(
        'reminder_3d'=>'Pré-vencimento',
        'due_today'=>'Vence hoje',
        'overdue'=>'Em atraso',
        'payment_thanks'=>'Pagamento confirmado'
    );
    return $labels[$type] ?? 'Comunicacao';
}

function finance_comms_type_class(string $type): string
{
    $allowed=array('reminder_3d','due_today','overdue','payment_thanks');
    return in_array($type,$allowed,true)?$type:'other';
}

function finance_comms_metric_people(array $prepared,string $type,string $channel='whatsapp'): array
{
    $names=array();
    foreach($prepared as $row){
        if(!is_array($row)) continue;
        if((string)($row['communication_type']??'')!==$type) continue;
        if((string)($row['channel']??'whatsapp')!==$channel) continue;
        $client=trim((string)($row['company_name']??''));
        if($client==='') $client=trim((string)($row['client_name']??''));
        if($client===''||in_array($client,$names,true)) continue;
        $names[]=$client;
    }
    return $names;
}

function finance_comms_metric_recipients(array $names,string $singlePrefix='Para',string $pluralLabel='destinatários',string $emptyLabel=''): string
{
    $count=count($names);
    if($count===0){
        return $emptyLabel!==''?'<small class="fl-metric-empty">'.finance_lab_e($emptyLabel).'</small>':'';
    }
    if($count===1){
        return '<small class="fl-metric-single">'.finance_lab_e($singlePrefix).': '.finance_lab_e((string)$names[0]).'</small>';
    }

    $html='<details class="fl-metric-recipients"><summary>Ver '.$count.' '.finance_lab_e($pluralLabel).'</summary><div class="fl-metric-recipient-list">';
    foreach($names as $name){
        $html.='<span>'.finance_lab_e((string)$name).'</span>';
    }
    return $html.'</div></details>';
}

function finance_comms_render_dashboard(array $data): void
{
    $ready=is_array($_SESSION['finance_lab_comms_ready'] ?? null)?$_SESSION['finance_lab_comms_ready']:array();
    $error=(string)($_SESSION['finance_lab_comms_error'] ?? '');
    $sent=(int)($_SESSION['finance_lab_comms_sent'] ?? 0);
    $snoozed=(int)($_SESSION['finance_lab_comms_snoozed'] ?? 0);
    $dismissed=(int)($_SESSION['finance_lab_comms_dismissed'] ?? 0);
    $templatesSaved=(int)($_SESSION['finance_lab_comms_templates_saved'] ?? 0);
    $smtpSaved=is_array($_SESSION['finance_lab_smtp_saved'] ?? null)?$_SESSION['finance_lab_smtp_saved']:array();
    $smtpTest=is_array($_SESSION['finance_lab_smtp_test'] ?? null)?$_SESSION['finance_lab_smtp_test']:array();
    $smtpDispatch=is_array($_SESSION['finance_lab_smtp_dispatch'] ?? null)?$_SESSION['finance_lab_smtp_dispatch']:array();
    $smtpError=(string)($_SESSION['finance_lab_smtp_error'] ?? '');
    unset($_SESSION['finance_lab_comms_ready'],$_SESSION['finance_lab_comms_error'],$_SESSION['finance_lab_comms_sent'],$_SESSION['finance_lab_comms_snoozed'],$_SESSION['finance_lab_comms_dismissed'],$_SESSION['finance_lab_comms_templates_saved'],$_SESSION['finance_lab_smtp_saved'],$_SESSION['finance_lab_smtp_test'],$_SESSION['finance_lab_smtp_dispatch'],$_SESSION['finance_lab_smtp_error']);

    echo '<section class="fl-card fl-comms" id="finance-communications">';
    echo '<div class="fl-card-head"><div><span class="fl-kicker">CENTRAL DE COBRANCAS & COMUNICACOES</span><h2>WhatsApp assistido + e-mail automatico</h2><p>O WhatsApp continua assistido. O e-mail pode seguir automaticamente a regua D-3, vencimento, atraso e pagamento confirmado.</p></div>';
    echo '<form method="post"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_comms_prepare"><button type="submit" class="fl-comms-refresh">Atualizar agora</button></form></div>';
    $auto=$data['auto_prepare'] ?? array();
    $autoLast=(string)($auto['last_at'] ?? '');
    echo '<div class="fl-comms-auto"><strong>Automacao assistida ativa</strong><span>Verificacao a cada '.(int)($auto['minutes'] ?? 15).' min enquanto o Finance Lab e acessado'.($autoLast!==''?' · ultima '.finance_lab_e(date('d/m/Y H:i',strtotime($autoLast))):'').'.</span></div>';

    $smtp=is_array($data['smtp'] ?? null)?$data['smtp']:array();
    $smtpCredentials=!empty($smtp['password_configured']);
    $smtpTested=trim((string)($smtp['last_test_ok_at']??''))!=='';
    $smtpEnabled=!empty($smtp['enabled']);
    $smtpAuto=$smtpCredentials&&$smtpTested&&$smtpEnabled&&!empty($smtp['auto_enabled']);
    $smtpLabel=$smtpAuto?'Automatico ativo':($smtpCredentials?($smtpTested?($smtpEnabled?'Testado · automatico desligado':'Testado · SMTP desligado'):'Credenciais salvas · teste pendente'):'Configuracao pendente');
    $smtpOpen=$smtpError!==''||!$smtpCredentials;
    echo '<details class="fl-smtp" id="finance-smtp"'.($smtpOpen?' open':'').'>';
    echo '<summary><span><strong>E-mail financeiro exclusivo · cobranças e agradecimentos</strong><small>'.finance_lab_e($smtpLabel).'</small></span><em>'.finance_lab_e((string)($smtp['from_email']??'contato@cotativa.com')).' · configurar</em></summary>';
    echo '<div class="fl-smtp-body">';
    echo '<div class="fl-smtp-purpose"><strong>Conta exclusiva do financeiro</strong><p>Cadastre uma caixa real, por exemplo financeiro@cotativa.com. Ela será usada somente nos lembretes e agradecimentos de pagamento conforme as etapas abaixo. Para trocar a conta, atualize <strong>Usuário SMTP</strong>, <strong>E-mail remetente</strong> e a senha da nova caixa; salve e envie um novo teste. Os destinatários das cobranças continuam sendo os clientes originais. O Prospector e o Diagnóstico IA mantêm SMTPs independentes.</p></div>';
    $priorRetries=(int)($data['counts']['email_retry']??0);
    if($priorRetries>0){
        echo '<div class="fl-smtp-warning"><strong>'.(int)$priorRetries.' e-mail(s) com falha anterior</strong><p>Esses envios permanecem no histórico. Alterar o SMTP não vai zerar tentativas nem reenviá-los automaticamente como se fossem novos. Revise os destinatários, o vencimento e o pagamento antes de usar Processar fila agora.</p></div>';
    }
    if($smtpError!=='') echo '<div class="fl-errors"><p>'.finance_lab_e($smtpError).'</p></div>';
    if($smtpSaved){
        echo '<div class="fl-success">Configuração SMTP salva com segurança.'.(!empty($smtpSaved['auto_needs_test'])?' A nova conta foi registrada; o envio automático foi pausado até você enviar um novo teste e reativar.':'').'</div>';
    }
    if($smtpTest) echo '<div class="fl-success">E-mail de teste enviado para '.finance_lab_e((string)($smtpTest['recipient']??'')).'.</div>';
    if($smtpDispatch){
        if(!empty($smtpDispatch['ran'])){
            echo '<div class="fl-success">Fila revalidada: '.(int)($smtpDispatch['sent']??0).' enviado(s), '.(int)($smtpDispatch['failed']??0).' falha(s), '.(int)($smtpDispatch['resolved']??0).' inválido(s) encerrado(s). As demais pendências permanecem no histórico.</div>';
        }else{
            echo '<div class="fl-smtp-warning">A fila não foi processada: '.finance_lab_e((string)($smtpDispatch['reason']??'Conta não pronta')).'. Verifique a conta remetente e o teste SMTP.</div>';
        }
    }

    echo '<div class="fl-smtp-status">';
    echo '<article><span>Servidor</span><strong>'.finance_lab_e((string)($smtp['host']??'smtp.titan.email')).':'.(int)($smtp['port']??465).'</strong></article>';
    echo '<article><span>Seguranca</span><strong>'.finance_lab_e(strtoupper((string)($smtp['encryption']??'ssl'))).'</strong></article>';
    echo '<article><span>Senha</span><strong>'.($smtpCredentials?'Configurada':'Pendente').'</strong></article>';
    echo '<article><span>Teste SMTP</span><strong>'.($smtpTested?'OK · '.finance_lab_e(date('d/m/Y H:i',strtotime((string)$smtp['last_test_ok_at']))):'Pendente').'</strong></article>';
    echo '<article><span>Janela de envio</span><strong>'.sprintf('%02d:00–%02d:00',(int)($smtp['send_hour_start']??9),(int)($smtp['send_hour_end']??18)).'</strong></article>';
    echo '<article><span>Envio automatico</span><strong>'.($smtpAuto?'Ativo':'Desligado').'</strong></article>';
    echo '</div>';

    echo '<form method="post" class="fl-smtp-form">';
    echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_smtp_save">';
    echo '<label><span>Servidor SMTP</span><input name="smtp_host" value="'.finance_lab_e((string)($smtp['host']??'smtp.titan.email')).'" required></label>';
    echo '<label><span>Porta</span><input name="smtp_port" type="number" min="1" max="65535" value="'.(int)($smtp['port']??465).'" required></label>';
    echo '<label><span>Seguranca</span><select name="smtp_encryption"><option value="ssl"'.(((string)($smtp['encryption']??'ssl'))==='ssl'?' selected':'').'>SSL/TLS · recomendado 465</option><option value="tls"'.(((string)($smtp['encryption']??'ssl'))==='tls'?' selected':'').'>STARTTLS · porta 587</option></select></label>';
    echo '<label><span>Usuario SMTP</span><input name="smtp_username" type="email" value="'.finance_lab_e((string)($smtp['username']??'contato@cotativa.com')).'" required></label>';
    echo '<label><span>E-mail remetente</span><input name="smtp_from_email" type="email" value="'.finance_lab_e((string)($smtp['from_email']??'contato@cotativa.com')).'" required></label>';
    echo '<label><span>Nome do remetente</span><input name="smtp_from_name" value="'.finance_lab_e((string)($smtp['from_name']??'Cotativa')).'" required></label>';
    echo '<label><span>Enviar a partir de</span><input name="smtp_send_hour_start" type="number" min="0" max="23" value="'.(int)($smtp['send_hour_start']??9).'" required></label>';
    echo '<label><span>Enviar ate</span><input name="smtp_send_hour_end" type="number" min="1" max="24" value="'.(int)($smtp['send_hour_end']??18).'" required></label>';
    echo '<label class="fl-smtp-password"><span>Senha SMTP</span><input name="smtp_password" type="password" autocomplete="new-password" placeholder="'.(!empty($smtp['password_configured'])?'Senha ja salva · deixe em branco para manter':'Informe a senha da conta').'"><small>A senha e criptografada pelo Cotativa e nunca e exibida novamente.</small></label>';
    echo '<div class="fl-smtp-switches">';
    echo '<label><input type="checkbox" name="smtp_enabled" value="1"'.(!empty($smtp['enabled'])?' checked':'').'> SMTP habilitado</label>';
    echo '<label><input type="checkbox" name="smtp_auto_enabled" value="1"'.(!empty($smtp['auto_enabled'])?' checked':'').'> Envio automatico</label>';
    echo '</div>';
    echo '<div class="fl-smtp-stages"><strong>Regua automatica</strong>';
    foreach(array('reminder_3d'=>'3 dias antes','due_today'=>'No dia','overdue'=>'Apos vencer','payment_thanks'=>'Pagamento confirmado + recibo') as $stage=>$label){
        $key='stage_'.$stage;
        echo '<label><input type="checkbox" name="'.$key.'" value="1"'.(!empty($smtp[$key])?' checked':'').'> '.finance_lab_e($label).'</label>';
    }
    echo '</div>';
    echo '<button type="submit">Salvar SMTP</button></form>';

    // The test form and backlog recovery are separate, full-width sections.
    // Never place the recovery form inside .fl-smtp-tools (a flex row):
    // it becomes a shrinking flex item and squeezes the consent into a
    // near-vertical column on desktop.
    echo '<div class="fl-smtp-tools">';
    echo '<form method="post"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_smtp_test"><label><span>E-mail para teste</span><input type="email" name="test_recipient" value="'.finance_lab_e((string)($smtp['from_email']??'contato@cotativa.com')).'" required></label><button type="submit">Enviar e-mail de teste</button></form>';
    echo '</div>';

    $manualReady=$smtpEnabled&&$smtpCredentials&&$smtpTested;
    echo '<section class="fl-smtp-recovery-panel" aria-labelledby="fl-smtp-recovery-title">';
    echo '<div class="fl-smtp-recovery-head"><div><span class="fl-smtp-recovery-eyebrow">CONTROLE DE PENDÊNCIAS</span><h3 id="fl-smtp-recovery-title">Retomar e-mails da fila</h3>';
    echo '<p>Revalide cobranças e pagamentos antes do envio. Mensagens antigas não serão disparadas ao salvar o SMTP.</p></div>';
    echo '<span class="fl-smtp-recovery-count">'.(int)$priorRetries.' em retry</span></div>';
    echo '<p class="fl-smtp-center-link"><a href="/admin/billing-email.php?status=pending">Abrir Central de E-mails · consultar todos os destinatários, tentativas e erros individualmente</a></p>';
    if($manualReady){
        echo '<form method="post" class="fl-smtp-recover" onsubmit="return confirm(&quot;Retomar e-mails pendentes usando a conta financeira configurada? Os destinatários e cobranças foram revisados?&quot;)">';
        echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_smtp_dispatch_now">';
        echo '<label class="fl-recover-consent" for="fl-recover-consent"><input id="fl-recover-consent" type="checkbox" name="confirm_pending" value="1" required><span>Conferi destinatários, vencimentos e pagamentos. Autorizo revalidar e processar até 20 mensagens com esta conta.</span></label>';
        echo '<div class="fl-smtp-recovery-actions"><button type="submit" class="secondary">Revalidar e retomar fila</button><small>Até 20 mensagens por operação · envio após confirmação</small></div>';
        echo '</form>';
    }else{
        echo '<div class="fl-smtp-recovery-hint">Primeiro salve a conta SMTP e envie um e-mail de teste com sucesso. Em seguida, esta área permitirá retomar a fila mediante confirmação.</div>';
    }
    echo '</section>';
    echo '</div></details>';

    if($error!=='') echo '<div class="fl-errors"><p>'.finance_lab_e($error).'</p></div>';
    if($ready){
        echo '<div class="fl-success">'.(int)($ready['created'] ?? 0).' comunicacao(oes) nova(s) preparada(s). '.(int)($ready['skipped'] ?? 0).' item(ns) ja existente(s) ou fora do gatilho.</div>';
    }
    if($sent===1) echo '<div class="fl-success">Comunicacao marcada como enviada e adicionada ao historico.</div>';
    if($snoozed===1) echo '<div class="fl-success">Comunicacao adiada por 1 dia.</div>';
    if($dismissed===1) echo '<div class="fl-success">Comunicacao dispensada e mantida no historico.</div>';
    if($templatesSaved===1) echo '<div class="fl-success">Modelos de mensagem atualizados.</div>';

    $counts=$data['counts'] ?? array();
    $preparedRows=is_array($data['prepared']??null)?$data['prepared']:array();
    $metricPeople=array(
        'reminder_3d'=>finance_comms_metric_people($preparedRows,'reminder_3d'),
        'due_today'=>finance_comms_metric_people($preparedRows,'due_today'),
        'overdue'=>finance_comms_metric_people($preparedRows,'overdue'),
        'payment_thanks'=>finance_comms_metric_people($preparedRows,'payment_thanks')
    );
    echo '<div class="fl-comms-metrics">';
    echo '<article class="reminder_3d"><span>Até 3 dias</span><strong>'.(int)($counts['reminder_3d'] ?? 0).'</strong>'.finance_comms_metric_recipients($metricPeople['reminder_3d']).'</article>';
    echo '<article class="due_today"><span>Vence hoje</span><strong>'.(int)($counts['due_today'] ?? 0).'</strong>'.finance_comms_metric_recipients($metricPeople['due_today']).'</article>';
    echo '<article class="overdue"><span>Em atraso</span><strong>'.(int)($counts['overdue'] ?? 0).'</strong>'.finance_comms_metric_recipients($metricPeople['overdue']).'</article>';
    echo '<article class="payment_thanks" title="Agradecimentos preparados no WhatsApp. Depois de enviados, ficam no histórico recente."><span>Agradecimentos</span><strong>'.(int)($counts['payment_thanks'] ?? 0).'</strong>'.finance_comms_metric_recipients($metricPeople['payment_thanks'],'Pendente','pendentes','Nenhum pendente').'</article>';
    echo '<article class="snoozed"><span>Adiadas</span><strong>'.(int)($counts['snoozed'] ?? 0).'</strong></article>';
    echo '<article class="email_retry"><span>E-mail retry</span><strong>'.(int)($counts['email_retry'] ?? 0).'</strong><small><a href="/admin/billing-email.php?status=retry">Ver falhas na Central de E-mails</a></small></article>';
    echo '</div>';

    echo '<div class="fl-comms-list">';
    if(empty($data['prepared'])){
        echo '<div class="fl-empty">Nenhuma comunicacao pendente. Use <strong>Atualizar fila</strong> para verificar vencimentos e pagamentos recentes.</div>';
    }
    foreach($data['prepared'] ?? array() as $row){
        $type=(string)($row['communication_type'] ?? '');
        $client=trim((string)($row['company_name'] ?? ''));
        if($client==='') $client=(string)($row['client_name'] ?? 'Cliente');
        $channel=(string)($row['channel']??'whatsapp');
        $message=(string)($row['message'] ?? '');
        $phone=$channel==='whatsapp'?preg_replace('/\D+/','',(string)($row['recipient'] ?? '')):'';
        $wa=$phone!==''?'https://wa.me/'.$phone.'?text='.rawurlencode($message):'';

        echo '<article class="fl-comm-row '.finance_comms_type_class($type).'">';
        echo '<div class="fl-comm-head"><div><span class="fl-comm-type">'.finance_lab_e(finance_comms_type_label($type)).'</span><strong>'.finance_lab_e($client).'</strong><small>'.finance_lab_e(!empty($row['prepared_at'])?date('d/m/Y H:i',strtotime((string)$row['prepared_at'])):'').'</small></div><span class="fl-comm-channel">'.($channel==='email'?'E-mail':'WhatsApp').'</span></div>';
        echo '<textarea readonly data-comm-message>'.finance_lab_e($message).'</textarea>';
        if($channel==='email' && !empty($row['last_error'])) echo '<div class="fl-comm-error">Ultima tentativa: '.finance_lab_e((string)$row['last_error']).'</div>';
        echo '<div class="fl-comm-actions"><button type="button" data-copy-comm>Copiar mensagem</button>';
        if($channel==='whatsapp'){
            if($wa!=='') echo '<a target="_blank" rel="noopener" href="'.finance_lab_e($wa).'">Abrir WhatsApp</a>';
            else echo '<span class="fl-comm-no-phone">Sem WhatsApp cadastrado</span>';
            echo '<form method="post"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_comms_mark_sent"><input type="hidden" name="communication_id" value="'.(int)$row['id'].'"><button type="submit" class="sent">Marcar como enviado</button></form>';
        }else{
            echo '<span class="fl-comm-email-to">'.finance_lab_e((string)($row['recipient']??'')).' · tentativa '.(int)($row['send_attempts']??0).'/5</span>';
        }
        echo '<form method="post"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_comms_snooze"><input type="hidden" name="communication_id" value="'.(int)$row['id'].'"><input type="hidden" name="days" value="1"><button type="submit" class="snooze">Adiar 1 dia</button></form>';
        echo '<form method="post"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_comms_dismiss"><input type="hidden" name="communication_id" value="'.(int)$row['id'].'"><button type="submit" class="dismiss">Dispensar</button></form>';
        echo '</div></article>';
    }
    echo '</div>';

    $templates=$data['templates'] ?? finance_comms_templates();
    echo '<details class="fl-comms-templates"><summary>Editar modelos de mensagem</summary>';
    echo '<form method="post"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_comms_templates_save">';
    echo '<p>Variaveis: <code>{cliente}</code> <code>{empresa}</code> <code>{valor}</code> <code>{vencimento}</code> <code>{servico}</code> <code>{link}</code> <code>{documento}</code></p>';
    echo '<label><span>Vence em 3 dias</span><textarea name="reminder_3d" rows="3">'.finance_lab_e($templates['reminder_3d'] ?? '').'</textarea></label>';
    echo '<label><span>Vence hoje</span><textarea name="due_today" rows="3">'.finance_lab_e($templates['due_today'] ?? '').'</textarea></label>';
    echo '<label><span>Em atraso</span><textarea name="overdue" rows="3">'.finance_lab_e($templates['overdue'] ?? '').'</textarea></label>';
    echo '<label><span>Pagamento confirmado</span><textarea name="thanks" rows="3">'.finance_lab_e($templates['thanks'] ?? '').'</textarea></label>';
    echo '<button type="submit">Salvar modelos</button></form></details>';

    echo '<details class="fl-comms-history"><summary>Historico recente de envios</summary><div class="fl-comms-history-list">';
    if(empty($data['sent'])) echo '<div class="fl-empty">Nenhum envio marcado ainda.</div>';
    foreach($data['sent'] ?? array() as $row){
        $client=trim((string)($row['company_name'] ?? ''));
        if($client==='') $client=(string)($row['client_name'] ?? 'Cliente');
        echo '<div><span><strong>'.finance_lab_e($client).'</strong><small>'.finance_lab_e(finance_comms_type_label((string)$row['communication_type'])).' · '.finance_lab_e(((string)($row['channel']??'whatsapp'))==='email'?'E-mail':'WhatsApp').'</small></span><time>'.finance_lab_e(!empty($row['sent_at'])?date('d/m/Y H:i',strtotime((string)$row['sent_at'])):'').'</time></div>';
    }
    echo '</div></details>';
    echo '</section>';
}
