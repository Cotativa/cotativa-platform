<?php

declare(strict_types=1);

require_once __DIR__ . '/finance_pdf.php';

function finance_documents_current_template(): string
{
    return (string)adm_setting('billing_pdf_template','cotativa-premium-v4');
}

function finance_documents_template_from_row(array $document): string
{
    $raw=(string)($document['metadata_json'] ?? '');
    if($raw==='') return '';
    $meta=json_decode($raw,true);
    if(!is_array($meta)) return '';
    return trim((string)($meta['template'] ?? ''));
}

function finance_documents_services(int $contractId): array
{
    if($contractId<=0 || !adm_table_exists('billing_contract_services')) return array();
    $st=adm_db()->prepare("SELECT service_name FROM billing_contract_services WHERE contract_id=? ORDER BY id ASC");
    $st->execute(array($contractId));
    $rows=$st->fetchAll() ?: array();
    $out=array();
    foreach($rows as $row){
        $name=trim((string)($row['service_name'] ?? ''));
        if($name!=='') $out[]=$name;
    }
    return $out;
}

function finance_documents_reference_meta(array $ctx): array
{
    $services=is_array($ctx['services'] ?? null)?array_values(array_filter(array_map('trim',$ctx['services']))):array();
    $oneOffTitle=trim((string)($ctx['one_off_title'] ?? ''));
    $contractTitle=trim((string)($ctx['contract_title'] ?? ''));
    $fallback=trim((string)($ctx['charge_description'] ?? $ctx['description'] ?? 'Servicos Cotativa'));

    $isOneOff=!empty($ctx['one_off_id']) || $oneOffTitle!=='';
    if(!$isOneOff && count($services)>1){
        $title='Pacote de Serviços Mensais';
    }else{
        $title=$oneOffTitle!==''?$oneOffTitle:($contractTitle!==''?$contractTitle:$fallback);
    }

    $installmentNumber=(int)($ctx['installment_number'] ?? 0);
    $installmentCount=(int)($ctx['installment_count'] ?? 0);
    $installmentLabel=($installmentNumber>0 && $installmentCount>0)
        ? 'Parcela '.$installmentNumber.'/'.$installmentCount
        : '';

    return array(
        'title'=>$title,
        'installment_label'=>$installmentLabel
    );
}

function finance_documents_status_label(array $charge,float $remaining): string
{
    $status=(string)($charge['status'] ?? 'open');
    if($status==='cancelled') return 'Cancelada';
    if($remaining<=0.001 || $status==='paid') return 'Paga';
    if($status==='partial') return 'Parcial';
    $due=(string)($charge['due_date'] ?? '');
    if($due!=='' && $due<date('Y-m-d')) return 'Vencida';
    if($due===date('Y-m-d')) return 'Vence hoje';
    return 'Em aberto';
}

function finance_documents_next_number(PDO $db,string $prefix,int $year): string
{
    $prefix=strtoupper(trim($prefix));
    if(!preg_match('/^[A-Z]{3,6}$/',$prefix)) throw new RuntimeException('Prefixo de documento invalido.');
    if($year<2000 || $year>2100) throw new RuntimeException('Ano de documento invalido.');

    $st=$db->prepare(
        "INSERT INTO billing_document_sequences(prefix,sequence_year,next_number,updated_at)
         VALUES (?,?,1,NOW())
         ON DUPLICATE KEY UPDATE updated_at=VALUES(updated_at)"
    );
    $st->execute(array($prefix,$year));

    $lock=$db->prepare(
        "SELECT next_number FROM billing_document_sequences
         WHERE prefix=? AND sequence_year=? FOR UPDATE"
    );
    $lock->execute(array($prefix,$year));
    $number=(int)$lock->fetchColumn();
    if($number<=0) $number=1;

    $up=$db->prepare(
        "UPDATE billing_document_sequences SET next_number=?,updated_at=NOW()
         WHERE prefix=? AND sequence_year=?"
    );
    $up->execute(array($number+1,$prefix,$year));

    return sprintf('%s-%04d-%04d',$prefix,$year,$number);
}

function finance_documents_context_for_charge(int $clientId,int $chargeId): array
{
    $st=adm_db()->prepare(
        "SELECT c.*,
                cl.name client_name,cl.company_name,cl.document client_document,
                cl.email client_email,cl.whatsapp client_whatsapp,cl.phone client_phone,
                cp.competence_date,cp.expected_amount,
                ct.title contract_title,ct.description contract_description,
                o.entry_type one_off_type,o.title one_off_title,o.description one_off_description,
                o.competence_date one_off_competence
         FROM billing_charges c
         JOIN billing_clients cl ON cl.id=c.client_id
         LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
         LEFT JOIN billing_contracts ct ON ct.id=c.contract_id
         LEFT JOIN billing_one_offs o ON o.id=c.one_off_id
         WHERE c.id=? AND c.client_id=?
         LIMIT 1"
    );
    $st->execute(array($chargeId,$clientId));
    $row=$st->fetch();
    if(!$row) throw new RuntimeException('Cobranca nao encontrada para este cliente.');

    $paid=adm_db()->prepare("SELECT COALESCE(SUM(amount),0) FROM billing_payments WHERE charge_id=?");
    $paid->execute(array($chargeId));
    $row['paid_amount']=(float)$paid->fetchColumn();
    $row['remaining_amount']=max(0.0,round((float)$row['amount']-(float)$row['paid_amount'],2));
    $row['services']=finance_documents_services((int)($row['contract_id'] ?? 0));
    return $row;
}

function finance_documents_context_for_payment(int $clientId,int $paymentId): array
{
    $st=adm_db()->prepare(
        "SELECT p.id payment_id,p.charge_id,p.client_id,p.amount payment_amount,p.method payment_method,
                p.reference payment_reference,p.notes payment_notes,p.paid_at,
                c.contract_id,c.competency_id,c.one_off_id,c.description charge_description,c.category,
                c.amount charge_amount,c.due_date,c.status charge_status,c.installment_number,c.installment_count,
                cl.name client_name,cl.company_name,cl.document client_document,
                cl.email client_email,cl.whatsapp client_whatsapp,cl.phone client_phone,
                cp.competence_date,
                ct.title contract_title,ct.description contract_description,
                o.entry_type one_off_type,o.title one_off_title,o.description one_off_description,
                o.competence_date one_off_competence
         FROM billing_payments p
         JOIN billing_charges c ON c.id=p.charge_id
         JOIN billing_clients cl ON cl.id=p.client_id
         LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
         LEFT JOIN billing_contracts ct ON ct.id=c.contract_id
         LEFT JOIN billing_one_offs o ON o.id=c.one_off_id
         WHERE p.id=? AND p.client_id=?
         LIMIT 1"
    );
    $st->execute(array($paymentId,$clientId));
    $row=$st->fetch();
    if(!$row) throw new RuntimeException('Pagamento nao encontrado para este cliente.');
    $row['services']=finance_documents_services((int)($row['contract_id'] ?? 0));
    return $row;
}

function finance_documents_payload_from_charge(array $ctx,string $number): array
{
    $reference=finance_documents_reference_meta($ctx);
    $service=(string)$reference['title'];

    $description=trim((string)($ctx['one_off_description'] ?? ''));
    if($description==='') $description=trim((string)($ctx['contract_description'] ?? ''));
    if($description==='') $description=trim((string)($ctx['notes'] ?? ''));

    $competence=(string)($ctx['one_off_competence'] ?? '');
    if($competence==='') $competence=(string)($ctx['competence_date'] ?? '');
    $competenceLabel=$competence!==''?date('m/Y',strtotime($competence)):'';

    return array(
        'document_type'=>'billing_statement',
        'document_number'=>$number,
        'issue_date'=>date('d/m/Y'),
        'client_name'=>(string)($ctx['client_name'] ?? ''),
        'company_name'=>(string)($ctx['company_name'] ?? ''),
        'client_document'=>(string)($ctx['client_document'] ?? ''),
        'client_email'=>(string)($ctx['client_email'] ?? ''),
        'client_phone'=>(string)(($ctx['client_whatsapp'] ?? '') ?: ($ctx['client_phone'] ?? '')),
        'competence'=>$competenceLabel,
        'due_date'=>!empty($ctx['due_date'])?date('d/m/Y',strtotime((string)$ctx['due_date'])):'',
        'service'=>$service,
        'reference_title'=>$service,
        'installment_label'=>(string)$reference['installment_label'],
        'services'=>$ctx['services'] ?? array(),
        'description'=>$description,
        'amount_total'=>(float)($ctx['amount'] ?? 0),
        'amount_paid'=>(float)($ctx['paid_amount'] ?? 0),
        'amount_due'=>(float)($ctx['remaining_amount'] ?? 0),
        'status_label'=>finance_documents_status_label($ctx,(float)($ctx['remaining_amount'] ?? 0)),
        'notes'=>'Documento para conferencia de cobranca. Utilize o link de pagamento enviado pela Cotativa quando disponivel.',
        'watermark'=>(bool)adm_setting('billing_pdf_watermark',true)
    );
}

function finance_documents_payload_from_payment(array $ctx,string $number): array
{
    $reference=finance_documents_reference_meta($ctx);
    $service=(string)$reference['title'];

    $description=trim((string)($ctx['one_off_description'] ?? ''));
    if($description==='') $description=trim((string)($ctx['contract_description'] ?? ''));
    if($description==='') $description=trim((string)($ctx['payment_notes'] ?? ''));

    $competence=(string)($ctx['one_off_competence'] ?? '');
    if($competence==='') $competence=(string)($ctx['competence_date'] ?? '');
    $competenceLabel=$competence!==''?date('m/Y',strtotime($competence)):'';

    $method=trim((string)($ctx['payment_method'] ?? ''));
    if($method==='') $method='Nao informada';

    return array(
        'document_type'=>'receipt',
        'document_number'=>$number,
        'issue_date'=>date('d/m/Y'),
        'client_name'=>(string)($ctx['client_name'] ?? ''),
        'company_name'=>(string)($ctx['company_name'] ?? ''),
        'client_document'=>(string)($ctx['client_document'] ?? ''),
        'client_email'=>(string)($ctx['client_email'] ?? ''),
        'client_phone'=>(string)(($ctx['client_whatsapp'] ?? '') ?: ($ctx['client_phone'] ?? '')),
        'competence'=>$competenceLabel,
        'service'=>$service,
        'reference_title'=>$service,
        'installment_label'=>(string)$reference['installment_label'],
        'services'=>$ctx['services'] ?? array(),
        'description'=>$description,
        'amount_received'=>(float)($ctx['payment_amount'] ?? 0),
        'payment_method'=>$method,
        'paid_at'=>!empty($ctx['paid_at'])?date('d/m/Y',strtotime((string)$ctx['paid_at'])):'',
        'status_label'=>'Recebido',
        'notes'=>trim((string)($ctx['payment_reference'] ?? '')),
        'watermark'=>(bool)adm_setting('billing_pdf_watermark',true)
    );
}

function finance_documents_write_pdf(array $payload,string $documentNumber): array
{
    $year=(int)date('Y');
    $month=date('m');
    $relativeDir='storage/billing/documents/'.$year.'/'.$month;
    $dir=COTATIVA_ROOT.'/'.$relativeDir;
    if(!is_dir($dir) && !@mkdir($dir,0755,true) && !is_dir($dir)){
        throw new RuntimeException('Nao foi possivel preparar o armazenamento dos documentos.');
    }

    $logo=COTATIVA_ROOT.'/assets/img/cotativa-logo-pdf-premium.png';
    $pdf=finance_pdf_render($payload,$logo);
    if(strncmp($pdf,'%PDF-1.4',8)!==0 || substr($pdf,-6)!=="%%EOF\n"){
        throw new RuntimeException('O PDF gerado nao passou na validacao estrutural.');
    }

    $safe=strtolower(preg_replace('/[^A-Za-z0-9-]+/','-', $documentNumber) ?? 'documento');
    $filename=$safe.'-'.bin2hex(random_bytes(5)).'.pdf';
    $relativePath=$relativeDir.'/'.$filename;
    $absolute=COTATIVA_ROOT.'/'.$relativePath;

    if(@file_put_contents($absolute,$pdf,LOCK_EX)===false){
        throw new RuntimeException('Nao foi possivel salvar o PDF.');
    }
    @chmod($absolute,0640);

    return array(
        'storage_path'=>$relativePath,
        'file_size'=>strlen($pdf),
        'sha256'=>hash('sha256',$pdf)
    );
}

function finance_documents_generate_statement(array $input): array
{
    if(!adm_table_exists('billing_documents') || !adm_table_exists('billing_document_sequences')){
        throw new RuntimeException('Documentos financeiros ainda nao estao disponiveis.');
    }

    $clientId=(int)($input['client_id'] ?? 0);
    $chargeId=(int)($input['charge_id'] ?? 0);
    if($clientId<=0 || $chargeId<=0) throw new RuntimeException('Cobranca invalida.');

    $ctx=finance_documents_context_for_charge($clientId,$chargeId);
    if((string)($ctx['status'] ?? '')==='cancelled') throw new RuntimeException('Nao e possivel gerar demonstrativo de uma cobranca cancelada.');

    $recent=adm_db()->prepare(
        "SELECT * FROM billing_documents
         WHERE client_id=? AND charge_id=? AND document_type='billing_statement' AND status='active'
           AND created_at>=DATE_SUB(NOW(),INTERVAL 20 SECOND)
         ORDER BY id DESC LIMIT 1"
    );
    $recent->execute(array($clientId,$chargeId));
    $existing=$recent->fetch();
    if($existing) return array('document'=>$existing,'existing'=>true);

    $db=adm_db();
    $storage=null;
    $db->beginTransaction();
    try{
        $number=finance_documents_next_number($db,'FAT',(int)date('Y'));
        $payload=finance_documents_payload_from_charge($ctx,$number);
        $storage=finance_documents_write_pdf($payload,$number);

        $title='Nota de Faturamento / Demonstrativo de Cobranca '.$number;
        $meta=array(
            'template'=>(string)finance_documents_current_template(),
            'snapshot'=>$payload,
            'source'=>'finance_lab_v4.25.27'
        );

        $st=$db->prepare(
            "INSERT INTO billing_documents
            (document_number,client_id,charge_id,payment_id,competency_id,one_off_id,document_type,amount,status,title,storage_path,mime_type,file_size,sha256,metadata_json,created_by,created_at)
            VALUES (?,?,?,NULL,?,?, 'billing_statement',?,'active',?,?, 'application/pdf',?,?,?,?,NOW())"
        );
        $st->execute(array(
            $number,$clientId,$chargeId,
            !empty($ctx['competency_id'])?(int)$ctx['competency_id']:null,
            !empty($ctx['one_off_id'])?(int)$ctx['one_off_id']:null,
            (float)($ctx['amount'] ?? 0),
            $title,$storage['storage_path'],$storage['file_size'],$storage['sha256'],
            json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            (int)(adm_user()['id'] ?? 0) ?: null
        ));
        $documentId=(int)$db->lastInsertId();
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction()) $db->rollBack();
        if(is_array($storage) && !empty($storage['storage_path'])) @unlink(COTATIVA_ROOT.'/'.$storage['storage_path']);
        throw $e;
    }

    adm_audit('finance_lab_document_created','billing_document',(string)$documentId,array(
        'document_type'=>'billing_statement','client_id'=>$clientId,'charge_id'=>$chargeId,'document_number'=>$number
    ));
    adm_log('FINANCE_LAB_DOCUMENT_CREATED',array(
        'document_id'=>$documentId,'document_type'=>'billing_statement','document_number'=>$number
    ));

    $doc=finance_documents_find($documentId,$clientId);
    return array('document'=>$doc,'existing'=>false);
}

function finance_documents_generate_receipt(array $input): array
{
    if(!adm_table_exists('billing_documents') || !adm_table_exists('billing_document_sequences')){
        throw new RuntimeException('Documentos financeiros ainda nao estao disponiveis.');
    }

    $clientId=(int)($input['client_id'] ?? 0);
    $paymentId=(int)($input['payment_id'] ?? 0);
    if($clientId<=0 || $paymentId<=0) throw new RuntimeException('Pagamento invalido.');

    $existingSt=adm_db()->prepare(
        "SELECT * FROM billing_documents
         WHERE client_id=? AND payment_id=? AND document_type='receipt' AND status='active'
         ORDER BY id DESC LIMIT 1"
    );
    $existingSt->execute(array($clientId,$paymentId));
    $existing=$existingSt->fetch();
    $supersedeDocument=null;
    $existingTemplate='';
    $currentTemplate=finance_documents_current_template();
    if($existing){
        $existingTemplate=finance_documents_template_from_row($existing);
        if($existingTemplate===$currentTemplate){
            return array('document'=>$existing,'existing'=>true);
        }
        $supersedeDocument=$existing;
    }

    $ctx=finance_documents_context_for_payment($clientId,$paymentId);

    $db=adm_db();
    $storage=null;
    $supersededId=0;
    $db->beginTransaction();
    try{
        if($supersedeDocument){
            $supersededId=(int)$supersedeDocument['id'];
            $db->prepare(
                "UPDATE billing_documents SET status='superseded'
                 WHERE id=? AND status='active'"
            )->execute(array($supersededId));
        }
        $year=!empty($ctx['paid_at'])?(int)date('Y',strtotime((string)$ctx['paid_at'])):(int)date('Y');
        $number=finance_documents_next_number($db,'REC',$year);
        $payload=finance_documents_payload_from_payment($ctx,$number);
        $storage=finance_documents_write_pdf($payload,$number);

        $title='Recibo de Pagamento '.$number;
        $meta=array(
            'template'=>(string)finance_documents_current_template(),
            'snapshot'=>$payload,
            'source'=>'finance_lab_v4.25.27'
        );

        $st=$db->prepare(
            "INSERT INTO billing_documents
            (document_number,client_id,charge_id,payment_id,competency_id,one_off_id,document_type,amount,status,title,storage_path,mime_type,file_size,sha256,metadata_json,created_by,created_at)
            VALUES (?,?,?,?,?,?, 'receipt',?,'active',?,?, 'application/pdf',?,?,?,?,NOW())"
        );
        $st->execute(array(
            $number,$clientId,(int)$ctx['charge_id'],$paymentId,
            !empty($ctx['competency_id'])?(int)$ctx['competency_id']:null,
            !empty($ctx['one_off_id'])?(int)$ctx['one_off_id']:null,
            (float)($ctx['payment_amount'] ?? 0),
            $title,$storage['storage_path'],$storage['file_size'],$storage['sha256'],
            json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            (int)(adm_user()['id'] ?? 0) ?: null
        ));
        $documentId=(int)$db->lastInsertId();
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction()) $db->rollBack();
        if(is_array($storage) && !empty($storage['storage_path'])) @unlink(COTATIVA_ROOT.'/'.$storage['storage_path']);
        throw $e;
    }

    if($supersededId>0){
        adm_audit('finance_lab_document_superseded','billing_document',(string)$supersededId,array(
            'reason'=>'template_upgrade',
            'old_template'=>$existingTemplate,
            'new_template'=>$currentTemplate,
            'replacement_document_id'=>$documentId,
            'source'=>'finance_lab_v4.25.27'
        ));
    }

    adm_audit('finance_lab_document_created','billing_document',(string)$documentId,array(
        'document_type'=>'receipt','client_id'=>$clientId,'payment_id'=>$paymentId,'document_number'=>$number
    ));
    adm_log('FINANCE_LAB_DOCUMENT_CREATED',array(
        'document_id'=>$documentId,'document_type'=>'receipt','document_number'=>$number
    ));

    $doc=finance_documents_find($documentId,$clientId);
    return array('document'=>$doc,'existing'=>false);
}

function finance_documents_find(int $documentId,int $clientId=0): ?array
{
    if($documentId<=0 || !adm_table_exists('billing_documents')) return null;
    $sql="SELECT d.*,c.name client_name,c.company_name,c.email,c.whatsapp,c.phone
          FROM billing_documents d
          JOIN billing_clients c ON c.id=d.client_id
          WHERE d.id=?";
    $params=array($documentId);
    if($clientId>0){
        $sql.=" AND d.client_id=?";
        $params[]=$clientId;
    }
    $sql.=" LIMIT 1";
    $st=adm_db()->prepare($sql);
    $st->execute($params);
    $row=$st->fetch();
    return $row?:null;
}

function finance_documents_safe_path(array $document): string
{
    $relative=ltrim((string)($document['storage_path'] ?? ''),'/');
    if($relative==='' || strpos($relative,'storage/billing/documents/')!==0 || strpos($relative,'..')!==false){
        throw new RuntimeException('Caminho de documento invalido.');
    }
    $path=COTATIVA_ROOT.'/'.$relative;
    if(!is_file($path) || !is_readable($path)) throw new RuntimeException('Arquivo de documento indisponivel.');
    return $path;
}

function finance_documents_download_name(array $document): string
{
    $number=trim((string)($document['document_number'] ?? 'documento-cotativa'));
    $safe=preg_replace('/[^A-Za-z0-9_-]+/','-', $number) ?? 'documento-cotativa';
    return $safe.'.pdf';
}

function finance_documents_create_share_link(array $input): array
{
    if(!adm_table_exists('billing_document_links')) throw new RuntimeException('Links de documentos ainda nao estao disponiveis.');

    $clientId=(int)($input['client_id'] ?? 0);
    $documentId=(int)($input['document_id'] ?? 0);
    $doc=finance_documents_find($documentId,$clientId);
    if(!$doc || (string)($doc['status'] ?? 'active')!=='active') throw new RuntimeException('Documento nao encontrado.');

    $days=max(1,min(90,(int)adm_setting('billing_document_share_days',30)));
    $token=bin2hex(random_bytes(32));
    $hash=hash('sha256',$token);
    $expiresAt=date('Y-m-d H:i:s',time()+($days*86400));

    $st=adm_db()->prepare(
        "INSERT INTO billing_document_links(document_id,token_hash,expires_at,first_viewed_at,last_viewed_at,revoked_at,created_at)
         VALUES (?,?,?,NULL,NULL,NULL,NOW())"
    );
    $st->execute(array($documentId,$hash,$expiresAt));

    $base=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/');
    $url=$base.'/pagamento.php?documento=1&t='.rawurlencode($token);

    adm_audit('finance_lab_document_share_created','billing_document',(string)$documentId,array(
        'client_id'=>$clientId,'expires_at'=>$expiresAt
    ));
    adm_log('FINANCE_LAB_DOCUMENT_SHARE_CREATED',array(
        'document_id'=>$documentId,'expires_at'=>$expiresAt
    ));

    return array(
        'document_id'=>$documentId,
        'client_id'=>$clientId,
        'document_number'=>(string)($doc['document_number'] ?? ''),
        'title'=>(string)($doc['title'] ?? 'Documento Cotativa'),
        'url'=>$url,
        'expires_at'=>$expiresAt,
        'whatsapp'=>(string)($doc['whatsapp'] ?? ''),
        'email'=>(string)($doc['email'] ?? '')
    );
}

function finance_documents_public_summary(array $document): array
{
    $summary=array(
        'client_name'=>trim((string)($document['client_name'] ?? '')),
        'company_name'=>trim((string)($document['company_name'] ?? '')),
        'service'=>'',
        'services'=>array(),
        'description'=>'',
        'competence'=>'',
        'due_date'=>'',
        'payment_date'=>'',
        'payment_method'=>'',
        'charge_total'=>0.0,
        'payment_amount'=>0.0,
        'total_paid'=>0.0,
        'remaining'=>0.0,
        'status_label'=>'',
        'is_receipt'=>(string)($document['document_type'] ?? '')==='receipt'
    );

    $clientId=(int)($document['client_id'] ?? 0);
    $chargeId=(int)($document['charge_id'] ?? 0);
    $paymentId=(int)($document['payment_id'] ?? 0);

    try{
        if($summary['is_receipt'] && $clientId>0 && $paymentId>0){
            $st=adm_db()->prepare(
                "SELECT p.id payment_id,p.amount payment_amount,p.method payment_method,p.paid_at,
                        c.id charge_id,c.amount charge_total,c.due_date,c.status charge_status,
                        c.contract_id,c.competency_id,c.one_off_id,c.description charge_description,
                        c.category,c.installment_number,c.installment_count,
                        cp.competence_date,
                        ct.title contract_title,ct.description contract_description,
                        o.title one_off_title,o.description one_off_description,o.competence_date one_off_competence,
                        COALESCE((SELECT SUM(p2.amount) FROM billing_payments p2 WHERE p2.charge_id=c.id),0) total_paid
                 FROM billing_payments p
                 JOIN billing_charges c ON c.id=p.charge_id
                 LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
                 LEFT JOIN billing_contracts ct ON ct.id=c.contract_id
                 LEFT JOIN billing_one_offs o ON o.id=c.one_off_id
                 WHERE p.id=? AND p.client_id=?
                 LIMIT 1"
            );
            $st->execute(array($paymentId,$clientId));
            $row=$st->fetch();
            if($row){
                $services=finance_documents_services((int)($row['contract_id'] ?? 0));
                $row['services']=$services;
                $reference=finance_documents_reference_meta($row);

                $description=trim((string)($row['one_off_description'] ?? ''));
                if($description==='') $description=trim((string)($row['contract_description'] ?? ''));
                if($description==='') $description=trim((string)($row['charge_description'] ?? ''));

                $competence=(string)($row['one_off_competence'] ?? '');
                if($competence==='') $competence=(string)($row['competence_date'] ?? '');

                $total=max(0.0,round((float)($row['charge_total'] ?? 0),2));
                $totalPaid=max(0.0,round((float)($row['total_paid'] ?? 0),2));
                $remaining=max(0.0,round($total-$totalPaid,2));

                $summary['service']=trim((string)($reference['title'] ?? ''));
                $summary['services']=$services;
                $summary['description']=$description;
                $summary['competence']=$competence!==''?date('m/Y',strtotime($competence)):'';
                $summary['due_date']=!empty($row['due_date'])?date('d/m/Y',strtotime((string)$row['due_date'])):'';
                $summary['payment_date']=!empty($row['paid_at'])?date('d/m/Y',strtotime((string)$row['paid_at'])):'';
                $summary['payment_method']=trim((string)($row['payment_method'] ?? ''));
                $summary['charge_total']=$total;
                $summary['payment_amount']=max(0.0,round((float)($row['payment_amount'] ?? 0),2));
                $summary['total_paid']=$totalPaid;
                $summary['remaining']=$remaining;
                $summary['status_label']=$remaining<=0.001?'Quitado':($totalPaid>0.001?'Pagamento parcial':'Em aberto');
                return $summary;
            }
        }

        if($clientId>0 && $chargeId>0){
            $ctx=finance_documents_context_for_charge($clientId,$chargeId);
            $reference=finance_documents_reference_meta($ctx);
            $summary['service']=trim((string)($reference['title'] ?? ''));
            $summary['services']=is_array($ctx['services'] ?? null)?$ctx['services']:array();
            $summary['description']=trim((string)(($ctx['one_off_description'] ?? '') ?: ($ctx['contract_description'] ?? '') ?: ($ctx['description'] ?? '')));
            $competence=(string)(($ctx['one_off_competence'] ?? '') ?: ($ctx['competence_date'] ?? ''));
            $summary['competence']=$competence!==''?date('m/Y',strtotime($competence)):'';
            $summary['due_date']=!empty($ctx['due_date'])?date('d/m/Y',strtotime((string)$ctx['due_date'])):'';
            $summary['charge_total']=max(0.0,round((float)($ctx['amount'] ?? 0),2));
            $summary['total_paid']=max(0.0,round((float)($ctx['paid_amount'] ?? 0),2));
            $summary['remaining']=max(0.0,round((float)($ctx['remaining_amount'] ?? 0),2));
            $summary['status_label']=finance_documents_status_label($ctx,$summary['remaining']);
        }
    }catch(Throwable $e){
        adm_log('FINANCE_PUBLIC_DOCUMENT_SUMMARY_ERROR',array(
            'document_id'=>(int)($document['id'] ?? 0),
            'payment_id'=>$paymentId,
            'charge_id'=>$chargeId,
            'error'=>$e->getMessage()
        ));
    }

    $metaRaw=(string)($document['metadata_json'] ?? '');
    if($metaRaw!==''){
        $meta=json_decode($metaRaw,true);
        $snap=is_array($meta['snapshot'] ?? null)?$meta['snapshot']:array();
        if($summary['service']==='') $summary['service']=trim((string)($snap['service'] ?? $snap['reference_title'] ?? ''));
        if(!$summary['services'] && is_array($snap['services'] ?? null)) $summary['services']=$snap['services'];
        if($summary['description']==='') $summary['description']=trim((string)($snap['description'] ?? ''));
        if($summary['competence']==='') $summary['competence']=trim((string)($snap['competence'] ?? ''));
        if($summary['payment_date']==='') $summary['payment_date']=trim((string)($snap['paid_at'] ?? ''));
        if($summary['payment_method']==='') $summary['payment_method']=trim((string)($snap['payment_method'] ?? ''));
        if($summary['payment_amount']<=0) $summary['payment_amount']=(float)($snap['amount_received'] ?? 0);
        if($summary['charge_total']<=0) $summary['charge_total']=(float)($snap['amount_total'] ?? 0);
        if($summary['total_paid']<=0) $summary['total_paid']=(float)($snap['amount_paid'] ?? $summary['payment_amount']);
        if($summary['remaining']<=0 && isset($snap['amount_due'])) $summary['remaining']=max(0.0,(float)$snap['amount_due']);
        if($summary['status_label']==='') $summary['status_label']=trim((string)($snap['status_label'] ?? ''));
    }

    return $summary;
}

function finance_documents_public_load(string $token): ?array
{
    $token=trim($token);
    if(!preg_match('/^[a-f0-9]{64}$/i',$token) || !adm_table_exists('billing_document_links')) return null;
    $hash=hash('sha256',$token);

    $st=adm_db()->prepare(
        "SELECT l.id link_id,l.document_id,l.expires_at,l.first_viewed_at,l.revoked_at,
                d.*,c.name client_name,c.company_name
         FROM billing_document_links l
         JOIN billing_documents d ON d.id=l.document_id
         JOIN billing_clients c ON c.id=d.client_id
         WHERE l.token_hash=? AND l.revoked_at IS NULL AND l.expires_at>=NOW() AND d.status='active'
         LIMIT 1"
    );
    $st->execute(array($hash));
    $row=$st->fetch();
    if(!$row) return null;

    adm_db()->prepare(
        "UPDATE billing_document_links
         SET first_viewed_at=COALESCE(first_viewed_at,NOW()),last_viewed_at=NOW()
         WHERE id=?"
    )->execute(array((int)$row['link_id']));

    return $row;
}
