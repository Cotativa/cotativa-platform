<?php

declare(strict_types=1);

require_once __DIR__ . '/finance_payment_allocation.php';

function finance_mailer_now(): DateTimeImmutable
{
    return new DateTimeImmutable('now',new DateTimeZone('America/Sao_Paulo'));
}

function finance_mailer_config(): array
{
    $integration=adm_integration('finance_smtp');
    $cfg=is_array($integration['config']??null)?$integration['config']:[];
    $defaults=[
        'host'=>'smtp.titan.email',
        'port'=>465,
        'encryption'=>'ssl',
        'username'=>'contato@cotativa.com',
        'from_email'=>'contato@cotativa.com',
        'from_name'=>'Cotativa',
        'auto_enabled'=>false,
        'stage_reminder_3d'=>true,
        'stage_due_today'=>true,
        'stage_overdue'=>true,
        'stage_payment_thanks'=>true,
        'send_hour_start'=>9,
        'send_hour_end'=>18,
    ];
    $cfg=array_merge($defaults,$cfg);
    $cfg['enabled']=!empty($integration['enabled']);
    $cfg['password_configured']=trim((string)($integration['secret']??''))!=='';
    $cfg['last_test_ok_at']=(string)adm_setting('billing_smtp_last_test_ok_at','');
    $cfg['auto_started_at']=(string)adm_setting('billing_smtp_auto_started_at','');
    $cfg['secret']=(string)($integration['secret']??'');
    return $cfg;
}

function finance_mailer_public_config(): array
{
    $cfg=finance_mailer_config();
    unset($cfg['secret']);
    return $cfg;
}

function finance_mailer_bool_input(array $input,string $key,bool $default=false): bool
{
    if(!array_key_exists($key,$input)) return $default;
    $v=strtolower(trim((string)$input[$key]));
    return in_array($v,['1','true','on','yes','sim'],true);
}

function finance_mailer_save_config(array $input): array
{
    $host=trim((string)($input['smtp_host']??'smtp.titan.email'));
    $port=(int)($input['smtp_port']??465);
    $encryption=strtolower(trim((string)($input['smtp_encryption']??'ssl')));
    $username=trim((string)($input['smtp_username']??'contato@cotativa.com'));
    $fromEmail=trim((string)($input['smtp_from_email']??$username));
    $fromName=trim((string)($input['smtp_from_name']??'Cotativa'));
    $password=(string)($input['smtp_password']??'');
    $sendHourStart=(int)($input['smtp_send_hour_start']??9);
    $sendHourEnd=(int)($input['smtp_send_hour_end']??18);

    if($host===''||strlen($host)>190||!preg_match('/^[A-Za-z0-9.-]+$/',$host)) throw new RuntimeException('Informe um servidor SMTP valido.');
    if($port<1||$port>65535) throw new RuntimeException('Informe uma porta SMTP valida.');
    if(!in_array($encryption,['ssl','tls'],true)) throw new RuntimeException('Selecione SSL/TLS ou STARTTLS.');
    if(!filter_var($username,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Informe um usuario SMTP em formato de e-mail.');
    if(!filter_var($fromEmail,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Informe um e-mail remetente valido.');
    if($fromName==='') $fromName='Cotativa';
    if(strlen($fromName)>120) throw new RuntimeException('O nome do remetente e muito longo.');
    if($sendHourStart<0||$sendHourStart>23||$sendHourEnd<1||$sendHourEnd>24||$sendHourEnd<=$sendHourStart){
        throw new RuntimeException('Informe uma janela de envio valida. Exemplo: 09 ate 18.');
    }

    $enabled=finance_mailer_bool_input($input,'smtp_enabled',false);
    $autoRequested=$enabled&&finance_mailer_bool_input($input,'smtp_auto_enabled',false);
    $auto=$autoRequested;

    $current=adm_integration('finance_smtp');
    $currentCfg=is_array($current['config']??null)?$current['config']:[];
    $wasAuto=!empty($current['enabled'])&&!empty($currentCfg['auto_enabled']);
    $transportChanged=
        trim($password)!==''
        || (string)($currentCfg['host']??'')!==$host
        || (int)($currentCfg['port']??0)!==$port
        || (string)($currentCfg['encryption']??'')!==$encryption
        || (string)($currentCfg['username']??'')!==$username
        || (string)($currentCfg['from_email']??'')!==$fromEmail
        || (string)($currentCfg['from_name']??'')!==$fromName;
    $hasPassword=trim((string)($current['secret']??''))!=='' || trim($password)!=='';
    if(($enabled||$auto)&&!$hasPassword){
        throw new RuntimeException('Cadastre a senha SMTP antes de ativar o envio.');
    }
    $lastTestOk=(string)adm_setting('billing_smtp_last_test_ok_at','');
    // Allow saving changed sender credentials, even when the browser still has
    // "automatic" checked. Suspend auto until a fresh SMTP test succeeds.
    $needsTest=$autoRequested&&($transportChanged||$lastTestOk==='');
    if($needsTest)$auto=false;

    $config=[
        'host'=>$host,
        'port'=>$port,
        'encryption'=>$encryption,
        'username'=>$username,
        'from_email'=>$fromEmail,
        'from_name'=>$fromName,
        'auto_enabled'=>$auto,
        'stage_reminder_3d'=>finance_mailer_bool_input($input,'stage_reminder_3d',false),
        'stage_due_today'=>finance_mailer_bool_input($input,'stage_due_today',false),
        'stage_overdue'=>finance_mailer_bool_input($input,'stage_overdue',false),
        'stage_payment_thanks'=>finance_mailer_bool_input($input,'stage_payment_thanks',false),
        'send_hour_start'=>$sendHourStart,
        'send_hour_end'=>$sendHourEnd,
    ];
    adm_save_integration('finance_smtp','SMTP Financeiro',$enabled,$config,trim($password)!==''?$password:null);
    if($transportChanged) adm_set_setting('billing_smtp_last_test_ok_at','');
    if($auto&&!$wasAuto) adm_set_setting('billing_smtp_auto_started_at',adm_now());

    adm_audit('finance_smtp_config_updated','integration','finance_smtp',[
        'host'=>$host,'port'=>$port,'encryption'=>$encryption,'username'=>$username,
        'from_email'=>$fromEmail,'enabled'=>$enabled,'auto_enabled'=>$auto,
        'send_window'=>sprintf('%02d:00-%02d:00',$sendHourStart,$sendHourEnd),
        'stages'=>[
            'reminder_3d'=>$config['stage_reminder_3d'],
            'due_today'=>$config['stage_due_today'],
            'overdue'=>$config['stage_overdue'],
            'payment_thanks'=>$config['stage_payment_thanks'],
        ]
    ]);
    adm_log('FINANCE_SMTP_CONFIG_UPDATED',[
        'host'=>$host,'port'=>$port,'encryption'=>$encryption,'from_email'=>$fromEmail,
        'enabled'=>$enabled,'auto_enabled'=>$auto
    ]);

    // Important: NEVER reset retries merely because SMTP credentials changed.
    // Failed invoice reminders may be stale or have already reached a client;
    // preserve attempts/history for explicit operator review instead.
    if($enabled && adm_table_exists('billing_communications')){
        try{
            $pendingReview=(int)adm_db()->query("SELECT COUNT(*) FROM billing_communications
                WHERE channel='email' AND status='retry'")->fetchColumn();
            if($pendingReview>0){
                adm_log('FINANCE_SMTP_PENDING_RETRIES_PRESERVED',[
                    'count'=>$pendingReview,'reason'=>'manual_review_required',
                ]);
            }
        }catch(Throwable $e){
            adm_log('FINANCE_SMTP_PENDING_RETRIES_CHECK_ERROR',['error'=>$e->getMessage()]);
        }
    }

    $saved=finance_mailer_config();
    unset($saved['secret']);
    $saved['auto_needs_test']=$needsTest;
    $saved['sender_changed']=$transportChanged;
    return $saved;
}

function finance_mailer_stage_enabled(string $type): bool
{
    $cfg=finance_mailer_config();
    if(empty($cfg['enabled'])||empty($cfg['auto_enabled'])) return false;
    $map=[
        'reminder_3d'=>'stage_reminder_3d',
        'due_today'=>'stage_due_today',
        'overdue'=>'stage_overdue',
        'payment_thanks'=>'stage_payment_thanks',
    ];
    $key=$map[$type]??'';
    return $key!==''&&!empty($cfg[$key]);
}

function finance_mailer_read_reply($socket): array
{
    $lines=[];
    $code=0;
    while(!feof($socket)){
        $line=fgets($socket,2048);
        if($line===false) break;
        $line=rtrim($line,"\r\n");
        $lines[]=$line;
        if(preg_match('/^(\d{3})([ -])/', $line,$m)){
            $code=(int)$m[1];
            if($m[2]===' ') break;
        }elseif($lines){
            break;
        }
    }
    return ['code'=>$code,'message'=>implode("\n",$lines)];
}

function finance_mailer_expect($socket,array $allowed,string $context): array
{
    $reply=finance_mailer_read_reply($socket);
    if(!in_array((int)$reply['code'],$allowed,true)){
        throw new RuntimeException($context.' falhou: '.trim((string)$reply['message']));
    }
    return $reply;
}

function finance_mailer_command($socket,string $command,array $allowed,string $context): array
{
    $written=fwrite($socket,$command."\r\n");
    if($written===false) throw new RuntimeException('Falha ao enviar comando SMTP: '.$context);
    return finance_mailer_expect($socket,$allowed,$context);
}

function finance_mailer_smtp_auth_check(string $username,string $password='',?array $overrideConfig=null): bool
{
    $username=strtolower(trim($username));
    if(!filter_var($username,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Remetente SMTP inválido.');

    $cfg=$overrideConfig!==null?array_merge(finance_mailer_config(),$overrideConfig):finance_mailer_config();
    if($overrideConfig===null && empty($cfg['enabled'])) throw new RuntimeException('SMTP compartilhado está desativado.');
    $password=$password!==''?$password:(string)($cfg['secret']??'');
    if($password==='') throw new RuntimeException('Senha SMTP da caixa não configurada.');

    $host=(string)$cfg['host'];
    $port=(int)$cfg['port'];
    $encryption=(string)$cfg['encryption'];
    $transport=$encryption==='ssl'?'ssl://':'tcp://';
    $context=stream_context_create([
        'ssl'=>[
            'verify_peer'=>true,
            'verify_peer_name'=>true,
            'allow_self_signed'=>false,
            'peer_name'=>$host,
            'SNI_enabled'=>true,
        ]
    ]);
    $errno=0;$errstr='';
    $socket=@stream_socket_client($transport.$host.':'.$port,$errno,$errstr,15,STREAM_CLIENT_CONNECT,$context);
    if(!$socket) throw new RuntimeException('Não foi possível conectar ao SMTP compartilhado: '.$errstr.' ('.$errno.').');
    stream_set_timeout($socket,15);

    try{
        finance_mailer_expect($socket,[220],'Conexão SMTP');
        $ehlo='EHLO '.((string)($_SERVER['SERVER_NAME']??'cotativa.com'));
        finance_mailer_command($socket,$ehlo,[250],'EHLO');
        if($encryption==='tls'){
            finance_mailer_command($socket,'STARTTLS',[220],'STARTTLS');
            $crypto=@stream_socket_enable_crypto($socket,true,STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if($crypto!==true) throw new RuntimeException('Não foi possível iniciar STARTTLS.');
            finance_mailer_command($socket,$ehlo,[250],'EHLO após STARTTLS');
        }
        finance_mailer_command($socket,'AUTH LOGIN',[334],'AUTH LOGIN');
        finance_mailer_command($socket,base64_encode($username),[334],'Usuário SMTP');
        finance_mailer_command($socket,base64_encode($password),[235],'Senha SMTP');
        @fwrite($socket,"QUIT\r\n");
        return true;
    }finally{
        fclose($socket);
    }
}

function finance_mailer_header(string $value): string
{
    $value=str_replace(["\r","\n"],' ',trim($value));
    return '=?UTF-8?B?'.base64_encode($value).'?=';
}

function finance_mailer_context(array $mail): array
{
    $ctx=[
        'client'=>'Cliente',
        'company'=>'',
        'service'=>'Serviços Cotativa',
        'due_date'=>'',
        'amount_total'=>0.0,
        'amount_paid'=>0.0,
        'amount_open'=>0.0,
        'payment_amount'=>0.0,
        'paid_at'=>'',
        'installment'=>'',
    ];
    if(!function_exists('adm_db')) return $ctx;

    try{
        $paymentId=(int)($mail['payment_id']??0);
        $chargeId=(int)($mail['charge_id']??0);

        if($paymentId>0){
            $paidExpr=finance_payment_effective_paid_sql('c','cp');
            $st=adm_db()->prepare(
                "SELECT p.amount payment_amount,p.paid_at,
                        c.id charge_id,c.amount charge_amount,c.due_date,c.description,c.installment_number,c.installment_count,
                        ".$paidExpr." charge_paid,
                        cl.name client_name,cl.company_name,
                        ct.title contract_title,o.title one_off_title
                 FROM billing_payments p
                 JOIN billing_charges c ON c.id=p.charge_id
                 LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
                 JOIN billing_clients cl ON cl.id=p.client_id
                 LEFT JOIN billing_contracts ct ON ct.id=c.contract_id
                 LEFT JOIN billing_one_offs o ON o.id=c.one_off_id
                 WHERE p.id=? LIMIT 1"
            );
            $st->execute([$paymentId]);
            $row=$st->fetch();
        }elseif($chargeId>0){
            $paidExpr=finance_payment_effective_paid_sql('c','cp');
            $st=adm_db()->prepare(
                "SELECT c.id charge_id,c.amount charge_amount,c.due_date,c.description,c.installment_number,c.installment_count,
                        ".$paidExpr." charge_paid,
                        cl.name client_name,cl.company_name,
                        ct.title contract_title,o.title one_off_title
                 FROM billing_charges c
                 LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
                 JOIN billing_clients cl ON cl.id=c.client_id
                 LEFT JOIN billing_contracts ct ON ct.id=c.contract_id
                 LEFT JOIN billing_one_offs o ON o.id=c.one_off_id
                 WHERE c.id=? LIMIT 1"
            );
            $st->execute([$chargeId]);
            $row=$st->fetch();
        }else{
            $row=null;
        }

        if(is_array($row)){
            $client=trim((string)($row['client_name']??''));
            $company=trim((string)($row['company_name']??''));
            $service=trim((string)($row['one_off_title']??''));
            if($service==='') $service=trim((string)($row['contract_title']??''));
            if($service==='') $service=trim((string)($row['description']??''));
            if($service==='') $service='Serviços Cotativa';

            $total=max(0.0,(float)($row['charge_amount']??0));
            $paid=max(0.0,(float)($row['charge_paid']??0));
            $ctx=[
                'client'=>$client!==''?$client:'Cliente',
                'company'=>$company,
                'service'=>$service,
                'due_date'=>(string)($row['due_date']??''),
                'amount_total'=>$total,
                'amount_paid'=>$paid,
                'amount_open'=>max(0.0,$total-$paid),
                'payment_amount'=>max(0.0,(float)($row['payment_amount']??0)),
                'paid_at'=>(string)($row['paid_at']??''),
                'installment'=>((int)($row['installment_number']??0)>0)
                    ?('Parcela '.(int)$row['installment_number'].'/'.max(1,(int)($row['installment_count']??1)))
                    :'',
            ];
        }
    }catch(Throwable $e){
        if(function_exists('adm_log')) adm_log('FINANCE_EMAIL_CONTEXT_ERROR',['error'=>$e->getMessage()]);
    }
    return $ctx;
}

function finance_mailer_money(float $value): string
{
    return 'R$ '.number_format($value,2,',','.');
}

function finance_mailer_html(array $mail): string
{
    $type=(string)($mail['communication_type']??'');
    $ctx=finance_mailer_context($mail);
    $url=trim((string)($mail['related_url']??''));

    $statusMap=[
        'reminder_3d'=>['label'=>'Vence em 3 dias','bg'=>'#EAF2FF','fg'=>'#245A82','accent'=>'#2E6FA8'],
        'due_today'=>['label'=>'Vence hoje','bg'=>'#FFF4D8','fg'=>'#8A5A00','accent'=>'#D49317'],
        'overdue'=>['label'=>'Em atraso','bg'=>'#FDECEF','fg'=>'#A4384C','accent'=>'#C94B61'],
        'payment_thanks'=>['label'=>'Pagamento confirmado','bg'=>'#EAF8F0','fg'=>'#176C48','accent'=>'#25A36A'],
        'test'=>['label'=>'Teste SMTP','bg'=>'#EAF2FF','fg'=>'#245A82','accent'=>'#2E6FA8'],
    ];
    $status=$statusMap[$type]??['label'=>'Cotativa','bg'=>'#EEF3F7','fg'=>'#3C546D','accent'=>'#39D98A'];

    $client=htmlspecialchars((string)$ctx['client'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $company=htmlspecialchars((string)$ctx['company'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $service=htmlspecialchars((string)$ctx['service'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $installment=htmlspecialchars((string)$ctx['installment'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $due='';
    $daysUntilDue=null;
    if((string)$ctx['due_date']!==''){
        $ts=strtotime((string)$ctx['due_date']);
        if($ts!==false) $due=date('d/m/Y',$ts);
        $tz=new DateTimeZone('America/Sao_Paulo');
        $dueObj=DateTimeImmutable::createFromFormat('!Y-m-d',(string)$ctx['due_date'],$tz);
        if($dueObj){
            $todayObj=finance_mailer_now()->setTime(0,0,0);
            $daysUntilDue=(int)$todayObj->diff($dueObj)->format('%r%a');
        }
    }

    if($type==='payment_thanks'){
        $headline='Pagamento confirmado';
        $intro='Olá, '.$client.'. Recebemos e confirmamos o seu pagamento. Abaixo estão os dados registrados pela Cotativa.';
        $primaryLabel='Valor recebido';
        $primaryValue=finance_mailer_money((float)$ctx['payment_amount']);
        $ctaLabel='Abrir recibo';
    }elseif($type==='overdue'){
        $headline='Sua cobrança está em aberto';
        $intro='Olá, '.$client.'. Identificamos saldo pendente nesta cobrança. Você pode consultar os detalhes e realizar o pagamento pelo link seguro abaixo.';
        $primaryLabel='Saldo em aberto';
        $primaryValue=finance_mailer_money((float)$ctx['amount_open']);
        $ctaLabel='Ver cobrança';
    }elseif($type==='due_today'){
        $headline='Sua cobrança vence hoje';
        $intro='Olá, '.$client.'. Este é um lembrete de que sua cobrança Cotativa vence hoje. Confira abaixo os dados atualizados.';
        $primaryLabel='Saldo em aberto';
        $primaryValue=finance_mailer_money((float)$ctx['amount_open']);
        $ctaLabel='Ver cobrança';
    }elseif($type==='reminder_3d'){
        $headline='Lembrete de vencimento';
        if($daysUntilDue===1){
            $intro='Olá, '.$client.'. Sua cobrança Cotativa vence amanhã. Organizamos as informações abaixo para facilitar sua conferência.';
            $status['label']='Vence amanhã';
        }elseif(is_int($daysUntilDue)&&$daysUntilDue>1){
            $intro='Olá, '.$client.'. Sua cobrança Cotativa vence em '.$daysUntilDue.' dias. Organizamos as informações abaixo para facilitar sua conferência.';
            $status['label']='Vence em '.$daysUntilDue.' dias';
        }else{
            $intro='Olá, '.$client.'. Sua cobrança Cotativa está próxima do vencimento. Organizamos as informações abaixo para facilitar sua conferência.';
            $status['label']='Próximo vencimento';
        }
        $primaryLabel='Saldo em aberto';
        $primaryValue=finance_mailer_money((float)$ctx['amount_open']);
        $ctaLabel='Ver cobrança';
    }else{
        $headline=htmlspecialchars((string)($mail['subject']??'Cotativa'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $intro='Este e-mail confirma que o SMTP financeiro da Cotativa está configurado corretamente.';
        $primaryLabel='Status';
        $primaryValue='Conexão aprovada';
        $ctaLabel='Abrir';
    }

    $detailRows='';
    if($type!=='test'){
        $detailRows.='<tr><td style="padding:9px 0;color:#7A8999;font-size:12px">Serviço</td><td style="padding:9px 0;text-align:right;color:#17324C;font-size:12px;font-weight:700">'.$service.'</td></tr>';
        if($installment!=='') $detailRows.='<tr><td style="padding:9px 0;color:#7A8999;font-size:12px">Parcela</td><td style="padding:9px 0;text-align:right;color:#17324C;font-size:12px;font-weight:700">'.$installment.'</td></tr>';
        if($due!=='') $detailRows.='<tr><td style="padding:9px 0;color:#7A8999;font-size:12px">Vencimento</td><td style="padding:9px 0;text-align:right;color:#17324C;font-size:12px;font-weight:700">'.$due.'</td></tr>';
        if((float)$ctx['amount_total']>0){
            $detailRows.='<tr><td style="padding:9px 0;color:#7A8999;font-size:12px">Valor total</td><td style="padding:9px 0;text-align:right;color:#17324C;font-size:12px;font-weight:700">'.finance_mailer_money((float)$ctx['amount_total']).'</td></tr>';
        }
        if((float)$ctx['amount_paid']>0 && $type!=='payment_thanks'){
            $detailRows.='<tr><td style="padding:9px 0;color:#7A8999;font-size:12px">Já pago</td><td style="padding:9px 0;text-align:right;color:#176C48;font-size:12px;font-weight:800">'.finance_mailer_money((float)$ctx['amount_paid']).'</td></tr>';
        }
        if($type==='payment_thanks' && (string)$ctx['paid_at']!==''){
            $ts=strtotime((string)$ctx['paid_at']);
            if($ts!==false) $detailRows.='<tr><td style="padding:9px 0;color:#7A8999;font-size:12px">Pagamento</td><td style="padding:9px 0;text-align:right;color:#176C48;font-size:12px;font-weight:800">'.date('d/m/Y',$ts).'</td></tr>';
        }
    }

    $buttonHtml='';
    if($url!==''&&filter_var($url,FILTER_VALIDATE_URL)){
        $safe=htmlspecialchars($url,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $buttonHtml='<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:24px 0 0"><tr><td style="border-radius:12px;background:#0D2D4C"><a href="'.$safe.'" style="display:inline-block;padding:14px 24px;color:#FFFFFF;text-decoration:none;font-size:14px;font-weight:800">'.$ctaLabel.'</a></td></tr></table>';
    }

    $companyLine=$company!==''?'<div style="margin-top:3px;color:#8493A3;font-size:11px">'.$company.'</div>':'';

    return '<!doctype html><html><body style="margin:0;padding:0;background:#F3F6F9;font-family:Arial,Helvetica,sans-serif;color:#17324C">'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;background:#F3F6F9;border-collapse:collapse">'
        .'<tr><td align="center" style="padding:28px 14px">'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:640px;background:#FFFFFF;border:1px solid #E1E8EF;border-collapse:separate;border-spacing:0;border-radius:20px">'
        .'<tr>'
        .'<td style="padding:28px 0 28px 30px;background:#071A2B;border-radius:20px 0 0 0">'
        .'<div style="font-size:24px;font-weight:900;letter-spacing:.16em;color:#FFFFFF">COTATIVA<span style="color:#39D98A">.</span></div>'
        .'<div style="margin-top:5px;font-size:10px;font-weight:700;letter-spacing:.14em;color:#8FDDB7">TECNOLOGIA PARA NEGÓCIOS</div>'
        .'</td>'
        .'<td align="right" valign="middle" style="padding:28px 30px 28px 12px;background:#071A2B;border-radius:0 20px 0 0">'
        .'<span style="display:inline-block;padding:8px 11px;border-radius:999px;background:'.$status['bg'].';color:'.$status['fg'].';font-size:10px;font-weight:900">'.htmlspecialchars($status['label'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</span>'
        .'</td>'
        .'</tr>'
        .'<tr><td colspan="2" style="padding:30px">'
        .'<div style="font-size:25px;line-height:1.2;font-weight:900;color:#102A46">'.$headline.'</div>'
        .'<div style="margin-top:12px;font-size:14px;line-height:1.65;color:#526579">'.$intro.'</div>'
        .$companyLine
        .'<div style="margin-top:24px;padding:22px;border-radius:16px;background:#F7FAFC;border-left:5px solid '.$status['accent'].'">'
        .'<div style="font-size:10px;font-weight:900;letter-spacing:.08em;text-transform:uppercase;color:#7B8B9C">'.$primaryLabel.'</div>'
        .'<div style="margin-top:6px;font-size:32px;font-weight:900;letter-spacing:-.03em;color:#102A46">'.$primaryValue.'</div>'
        .'</div>'
        .($detailRows!==''?'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;margin-top:22px;border-collapse:collapse">'.$detailRows.'</table>':'')
        .$buttonHtml
        .'<div style="margin-top:28px;padding-top:20px;border-top:1px solid #E9EEF3;font-size:12px;line-height:1.6;color:#7C8B9A">Este e-mail foi enviado pela Cotativa. Em caso de dúvida, responda esta mensagem e fale com nossa equipe.</div>'
        .'</td></tr>'
        .'<tr><td colspan="2" style="padding:18px 30px;background:#F7FAFC;color:#8190A0;font-size:11px;border-radius:0 0 20px 20px">Cotativa · O meu negócio é vender o seu.</td></tr>'
        .'</table>'
        .'</td></tr>'
        .'</table>'
        .'</body></html>';
}
function finance_mailer_imap_quote(string $value): string
{
    return '"'.str_replace(['\\','"'],['\\\\','\\"'],$value).'"';
}

function finance_mailer_imap_read_tagged($socket,string $tag): array
{
    $lines=[];$status='';
    while(!feof($socket)){
        $line=fgets($socket,8192);
        if($line===false) break;
        $lines[]=$line;
        if(str_starts_with($line,$tag.' ')){
            $status=trim($line);
            break;
        }
    }
    return ['lines'=>$lines,'status'=>$status];
}

function finance_mailer_imap_command($socket,string $tag,string $command): array
{
    if(fwrite($socket,$tag.' '.$command."\r\n")===false){
        throw new RuntimeException('Falha ao enviar comando IMAP.');
    }
    $res=finance_mailer_imap_read_tagged($socket,$tag);
    if($res['status']===''||stripos($res['status'],$tag.' OK')!==0){
        throw new RuntimeException('IMAP rejeitou o comando: '.mb_substr(trim($res['status']!==''?$res['status']:implode('',$res['lines'])),0,500));
    }
    return $res;
}

function finance_mailer_imap_sent_mailbox(array $listLines): string
{
    foreach($listLines as $line){
        if(stripos($line,'\\Sent')===false) continue;
        if(preg_match('/\\)\\s+(?:"[^"]*"|NIL)\\s+(?:"((?:[^"\\\\]|\\\\.)*)"|([^\\r\\n]+))\\r?$/',$line,$m)){
            $name=trim((string)($m[1]!==''?$m[1]:$m[2]));
            $name=str_replace(['\\"','\\\\'],['"','\\'],$name);
            if($name!=='') return $name;
        }
    }
    return 'Sent';
}

function finance_mailer_imap_append_sent(string $rawMessage,?array $overrideConfig=null): bool
{
    $cfg=$overrideConfig!==null?array_merge(finance_mailer_config(),$overrideConfig):finance_mailer_config();
    $host=(string)($cfg['imap_host']??adm_setting('prospector_responses_imap_host','imap.titan.email'));
    $port=max(1,min(65535,(int)($cfg['imap_port']??adm_setting('prospector_responses_imap_port',993))));
    $encryption=(string)($cfg['imap_encryption']??'ssl');
    $username=trim((string)($cfg['imap_username']??$cfg['username']??''));
    $password=(string)($cfg['imap_secret']??$cfg['secret']??'');
    if($host===''||$username===''||$password===''||$rawMessage==='') return false;

    $ctx=stream_context_create([
        'ssl'=>[
            'verify_peer'=>true,
            'verify_peer_name'=>true,
            'allow_self_signed'=>false,
            'peer_name'=>$host,
            'SNI_enabled'=>true,
        ]
    ]);
    $errno=0;$errstr='';
    $socket=@stream_socket_client(($encryption==='tls'?'tcp://':'ssl://').$host.':'.$port,$errno,$errstr,15,STREAM_CLIENT_CONNECT,$ctx);
    if(!$socket) throw new RuntimeException('Não foi possível conectar ao IMAP para arquivar em Enviados: '.($errstr!==''?$errstr:'falha de conexão').' ('.$errno.').');
    stream_set_timeout($socket,15);

    try{
        $banner=fgets($socket,8192);
        if($banner===false||stripos($banner,'* OK')!==0){
            throw new RuntimeException('IMAP não iniciou corretamente ao arquivar em Enviados.');
        }
        if($encryption==='tls'){
            finance_mailer_imap_command($socket,'S000','STARTTLS');
            if(@stream_socket_enable_crypto($socket,true,STREAM_CRYPTO_METHOD_TLS_CLIENT)!==true){
                throw new RuntimeException('Não foi possível iniciar STARTTLS no IMAP de Enviados.');
            }
        }
        finance_mailer_imap_command($socket,'S001','LOGIN '.finance_mailer_imap_quote($username).' '.finance_mailer_imap_quote($password));
        $list=finance_mailer_imap_command($socket,'S002','LIST "" "*"');
        $mailbox=finance_mailer_imap_sent_mailbox((array)$list['lines']);

        $tag='S003';
        $literalBytes=strlen($rawMessage);
        $append=$tag.' APPEND '.finance_mailer_imap_quote($mailbox).' (\\Seen) {'.$literalBytes."}\r\n";
        if(fwrite($socket,$append)===false) throw new RuntimeException('Falha ao iniciar APPEND no IMAP.');

        $continuation=fgets($socket,8192);
        if($continuation===false||!str_starts_with($continuation,'+')){
            throw new RuntimeException('IMAP não aceitou o conteúdo para a pasta Enviados.');
        }
        if(fwrite($socket,$rawMessage."\r\n")===false){
            throw new RuntimeException('Falha ao gravar a cópia do e-mail na pasta Enviados.');
        }
        $res=finance_mailer_imap_read_tagged($socket,$tag);
        if($res['status']===''||stripos($res['status'],$tag.' OK')!==0){
            throw new RuntimeException('IMAP não confirmou o arquivamento em Enviados: '.mb_substr(trim($res['status']!==''?$res['status']:implode('',$res['lines'])),0,500));
        }
        try{finance_mailer_imap_command($socket,'S999','LOGOUT');}catch(Throwable $ignored){}
        return true;
    }finally{
        fclose($socket);
    }
}

/**
 * The cotativa.x10.mx mailbox has a provider ceiling of 100 messages/day.
 * Reserve a conservative 80 attempts per rolling 24h, including diagnostic
 * SMTP tests and notifications, but NEVER affect different mailboxes.
 * Attempts after successful AUTH are counted even if delivery is rejected;
 * this avoids accidentally overshooting the provider's submission allowance.
 */

/** Finance Lab-only rolling 24h limit. Other sending modules remain isolated. */
function finance_mailer_daily_quota_events(): array
{
    $st=adm_db()->prepare('SELECT setting_value FROM settings WHERE setting_key=? LIMIT 1');
    $st->execute(['billing_finance_email_quota_events']);
    $raw=$st->fetchColumn();
    $events=is_string($raw)?json_decode($raw,true):[];
    if(!is_array($events))$events=[];
    $now=time();
    return array_values(array_filter($events,static fn($ts):bool =>
        (is_int($ts)||ctype_digit((string)$ts))&&(int)$ts>$now-86400&&(int)$ts<=$now));
}
function finance_mailer_daily_quota_status(): array
{
    $limit=max(1,min(100,(int)adm_setting('billing_finance_email_daily_limit',30)));
    $used=count(finance_mailer_daily_quota_events());
    return ['limit'=>$limit,'used'=>$used,'remaining'=>max(0,$limit-$used)];
}
function finance_mailer_daily_quota_save(int $limit): void
{
    if($limit<1||$limit>100)throw new RuntimeException('O limite diário deve ficar entre 1 e 100 tentativas.');
    adm_set_setting('billing_finance_email_daily_limit',$limit,'int');
    adm_audit('finance_email_daily_limit_updated','setting','billing_finance_email_daily_limit',['limit'=>$limit]);
}
/** Reserve before SMTP, including failed attempts, under a DB advisory lock. */
function finance_mailer_daily_quota_reserve(): void
{
    $db=adm_db();
    $key=$db->quote('cotativa_finance_email_daily_quota_v1');
    if((int)$db->query('SELECT GET_LOCK('.$key.',10)')->fetchColumn()!==1){
        throw new RuntimeException('Não foi possível reservar uma tentativa de envio. Tente novamente.');
    }
    try{
        $limit=max(1,min(100,(int)adm_setting('billing_finance_email_daily_limit',30)));
        $events=finance_mailer_daily_quota_events();
        if(count($events)>=$limit){
            throw new RuntimeException('Limite do Finance Lab atingido: '.$limit.' tentativas nas últimas 24 horas.');
        }
        $events[]=time();
        adm_set_setting('billing_finance_email_quota_events',$events,'json');
    }finally{
        try{$db->query('SELECT RELEASE_LOCK('.$key.')');}
        catch(Throwable $e){adm_log('FINANCE_EMAIL_QUOTA_UNLOCK_ERROR',['error'=>$e->getMessage()]);}
    }
}

function finance_mailer_x10_quota_limit(): int
{
    return max(1,min(100,(int)adm_setting('cotativa_x10_smtp_daily_limit',80)));
}

function finance_mailer_x10_quota_sender(string $sender): bool
{
    return strtolower(trim($sender))==='contato@cotativa.x10.mx';
}

function finance_mailer_x10_quota_key(): string
{
    return 'cotativa_x10_smtp_rolling_24h';
}

function finance_mailer_x10_quota_clean(array $events,int $now): array
{
    return array_values(array_filter($events,static fn(mixed $ts):bool=>
        (is_int($ts)||ctype_digit((string)$ts))&&(int)$ts>$now-86400&&(int)$ts<=$now
    ));
}

function finance_mailer_x10_quota_status(): array
{
    $limit=finance_mailer_x10_quota_limit();
    $events=finance_mailer_x10_quota_clean((array)adm_setting(finance_mailer_x10_quota_key(),[]),time());
    return ['limit'=>$limit,'used'=>count($events),'remaining'=>max(0,$limit-count($events))];
}

function finance_mailer_x10_quota_reserve(string $sender): void
{
    if(!finance_mailer_x10_quota_sender($sender))return;
    $db=adm_db();
    $lockName='cotativa_smtp_x10_mailbox_limit';
    $lockValue=$db->quote($lockName);
    $locked=(int)($db->query('SELECT GET_LOCK('.$lockValue.',10)')->fetchColumn()?:0)===1;
    if(!$locked)throw new RuntimeException('Limite SMTP: outro envio está em processamento. Tente novamente.');
    try{
        // Read directly from the database after obtaining the lock; do not
        // use a potentially stale in-request settings cache for quota decisions.
        $key=finance_mailer_x10_quota_key();
        $q=$db->prepare('SELECT setting_value FROM settings WHERE setting_key=? LIMIT 1');
        $q->execute([$key]);
        $raw=$q->fetchColumn();
        $decoded=is_string($raw)?json_decode($raw,true):[];
        $events=finance_mailer_x10_quota_clean(is_array($decoded)?$decoded:[],time());
        $limit=finance_mailer_x10_quota_limit();
        if(count($events)>=$limit){
            throw new RuntimeException('Cota da caixa contato@cotativa.x10.mx atingida: '.$limit.' tentativas nas últimas 24 horas. Envio interrompido para proteger a conta.');
        }
        $events[]=time();
        adm_set_setting($key,$events,'json');
    }finally{
        try{$db->query('SELECT RELEASE_LOCK('.$lockValue.')');}catch(Throwable $e){
            adm_log('SMTP_X10_QUOTA_UNLOCK_ERROR',['error'=>$e->getMessage()]);
        }
    }
}

function finance_mailer_smtp_send(string $to,string $subject,string $html,string $text='',bool $allowDisabled=false,?array $overrideConfig=null): void
{
    if(!filter_var($to,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Destinatario de e-mail invalido.');

    // Titan/HostGator 4.29.63: block known bounced recipients across ALL
    // Cotativa SMTP flows before connecting to any provider or spending quota.
    // Hash-only blocklist does not interfere with unrelated business contacts.
    if(function_exists('adm_table_exists') && adm_table_exists('cotativa_titan_bounce_blocks')){
        $emailKey=hash('sha256',strtolower(trim($to)));
        $bounceCheck=adm_db()->prepare(
            'SELECT kind FROM cotativa_titan_bounce_blocks WHERE email_key=? AND active=1 LIMIT 1'
        );
        $bounceCheck->execute([$emailKey]);
        $blockedKind=$bounceCheck->fetchColumn();
        if($blockedKind!==false){
            adm_log('GLOBAL_SMTP_TITAN_BOUNCE_BLOCK',[
                'recipient_hash'=>$emailKey,'reason'=>(string)$blockedKind,
                'no_smtp_connection'=>true
            ]);
            throw new RuntimeException('Envio bloqueado: destinatário com rejeição comprovada pela Titan. Revise a supressão antes de qualquer nova tentativa.');
        }
    }

    $cfg=$overrideConfig!==null?array_merge(finance_mailer_config(),$overrideConfig):finance_mailer_config();
    if(empty($cfg['enabled'])&&!$allowDisabled) throw new RuntimeException('SMTP Financeiro esta desativado.');

    $password=(string)($cfg['secret']??'');
    if($password==='') throw new RuntimeException('Senha SMTP ainda nao configurada.');

    $host=(string)$cfg['host'];
    $port=(int)$cfg['port'];
    $encryption=(string)$cfg['encryption'];
    $transport=$encryption==='ssl'?'ssl://':'tcp://';
    $context=stream_context_create([
        'ssl'=>[
            'verify_peer'=>true,
            'verify_peer_name'=>true,
            'allow_self_signed'=>false,
            'peer_name'=>$host,
            'SNI_enabled'=>true,
        ]
    ]);
    $errno=0;$errstr='';
    $socket=@stream_socket_client($transport.$host.':'.$port,$errno,$errstr,15,STREAM_CLIENT_CONNECT,$context);
    if(!$socket) throw new RuntimeException('Nao foi possivel conectar ao SMTP: '.$errstr.' ('.$errno.').');
    stream_set_timeout($socket,15);

    try{
        finance_mailer_expect($socket,[220],'Conexao SMTP');
        $ehlo='EHLO '.((string)($_SERVER['SERVER_NAME']??'cotativa.com'));
        finance_mailer_command($socket,$ehlo,[250],'EHLO');

        if($encryption==='tls'){
            finance_mailer_command($socket,'STARTTLS',[220],'STARTTLS');
            $crypto=@stream_socket_enable_crypto($socket,true,STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if($crypto!==true) throw new RuntimeException('Nao foi possivel iniciar a criptografia STARTTLS.');
            finance_mailer_command($socket,$ehlo,[250],'EHLO apos STARTTLS');
        }

        finance_mailer_command($socket,'AUTH LOGIN',[334],'AUTH LOGIN');
        finance_mailer_command($socket,base64_encode((string)$cfg['username']),[334],'Usuario SMTP');
        finance_mailer_command($socket,base64_encode($password),[235],'Senha SMTP');
        // Reserve only after authentication, before submitting an email.
        // The mailbox allowance is shared by diagnostics and other app flows.
        finance_mailer_x10_quota_reserve((string)$cfg['username']);
        finance_mailer_command($socket,'MAIL FROM:<'.(string)$cfg['from_email'].'>',[250],'MAIL FROM');
        finance_mailer_command($socket,'RCPT TO:<'.$to.'>',[250,251],'RCPT TO');
        finance_mailer_command($socket,'DATA',[354],'DATA');

        $boundary='cotativa-'.bin2hex(random_bytes(12));
        $plain=$text!==''?$text:strip_tags(str_replace(['<br>','<br/>','<br />'],"\n",$html));
        $headers=[
            'From: '.finance_mailer_header((string)$cfg['from_name']).' <'.(string)$cfg['from_email'].'>',
            'To: <'.$to.'>',
            'Subject: '.finance_mailer_header($subject),
            'Date: '.date(DATE_RFC2822),
            'Message-ID: <'.bin2hex(random_bytes(12)).'@cotativa.com>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="'.$boundary.'"',
        ];
        $body=implode("\r\n",$headers)."\r\n\r\n"
            .'--'.$boundary."\r\n"
            ."Content-Type: text/plain; charset=UTF-8\r\n"
            ."Content-Transfer-Encoding: 8bit\r\n\r\n"
            .$plain."\r\n\r\n"
            .'--'.$boundary."\r\n"
            ."Content-Type: text/html; charset=UTF-8\r\n"
            ."Content-Transfer-Encoding: 8bit\r\n\r\n"
            .$html."\r\n\r\n"
            .'--'.$boundary.'--'."\r\n";

        $rawSentMessage=$body;
        $smtpBody=preg_replace('/(?m)^\\./','..',$body)??$body;
        if(fwrite($socket,$smtpBody."\r\n.\r\n")===false) throw new RuntimeException('Falha ao transmitir o corpo do e-mail.');
        finance_mailer_expect($socket,[250],'Envio da mensagem');
        @fwrite($socket,"QUIT\r\n");
    }finally{
        fclose($socket);
    }

    // A diagnostic SMTP test should validate SMTP only, without an unrelated IMAP login.
    // Normal Finance/Prospector sends retain their existing sent-copy behavior.
    if($overrideConfig!==null&&!empty($overrideConfig['skip_sent_archive']))return;

    try{
        if(finance_mailer_imap_append_sent($rawSentMessage,$overrideConfig)){
            adm_log('FINANCE_SMTP_SENT_COPY_SAVED',['recipient'=>$to,'subject'=>$subject]);
        }
    }catch(Throwable $e){
        adm_log('FINANCE_SMTP_SENT_COPY_ERROR',[
            'recipient'=>$to,
            'subject'=>$subject,
            'error'=>mb_substr($e->getMessage(),0,1000),
        ]);
    }
}

function finance_mailer_test(string $recipient): array
{
    $recipient=trim($recipient);
    if(!filter_var($recipient,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Informe um e-mail valido para o teste.');
    $subject='Teste SMTP Cotativa';
    $message='Este e-mail confirma que o SMTP financeiro da Cotativa foi configurado corretamente.';
    $mail=['subject'=>$subject,'message'=>$message,'related_url'=>'','communication_type'=>'test'];
    finance_mailer_daily_quota_reserve();
    finance_mailer_smtp_send($recipient,$subject,finance_mailer_html($mail),$message,true);
    adm_set_setting('billing_smtp_last_test_ok_at',adm_now());

    adm_audit('finance_smtp_test_sent','integration','finance_smtp',['recipient'=>$recipient]);
    adm_log('FINANCE_SMTP_TEST_SENT',['recipient'=>$recipient]);
    return ['ok'=>true,'recipient'=>$recipient,'sent_at'=>adm_now()];
}

function finance_mailer_communication_valid(array $row): bool
{
    $type=(string)($row['communication_type']??'');
    if(in_array($type,['reminder_3d','due_today','overdue'],true)){
        $chargeId=(int)($row['charge_id']??0);
        if($chargeId<=0) return false;
        $paidExpr=finance_payment_effective_paid_sql('c','cp');
        $st=adm_db()->prepare("SELECT c.amount,c.status,c.due_date,
            ".$paidExpr." paid_amount
            FROM billing_charges c
            LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
            WHERE c.id=? LIMIT 1");
        $st->execute([$chargeId]);
        $charge=$st->fetch();
        if(!$charge||(string)$charge['status']==='cancelled') return false;
        if(((float)$charge['amount']-(float)$charge['paid_amount'])<=0.001) return false;

        $due=(string)($charge['due_date']??'');
        $clock=finance_mailer_now();
        $today=$clock->format('Y-m-d');
        $plus3=$clock->modify('+3 days')->format('Y-m-d');
        if($type==='reminder_3d') return $due>$today&&$due<=$plus3;
        if($type==='due_today') return $due===$today;
        if($type==='overdue') return $due!==''&&$due<$today;
        return false;
    }
    if($type==='payment_thanks'){
        $paymentId=(int)($row['payment_id']??0);
        if($paymentId<=0) return false;
        $st=adm_db()->prepare("SELECT COUNT(*) FROM billing_payments WHERE id=?");
        $st->execute([$paymentId]);
        return (int)$st->fetchColumn()>0;
    }
    return false;
}

/**
 * Serialize Finance Lab SMTP sends between cron and single-message actions.
 * The MySQL advisory lock is connection-scoped and always released.
 */
function finance_mailer_queue_lock(callable $callback): mixed
{
    $db=adm_db();
    $lock='cotativa_finance_email_queue_v1';
    $quoted=$db->quote($lock);
    $acquired=(int)$db->query('SELECT GET_LOCK('.$quoted.',5)')->fetchColumn()===1;
    if(!$acquired) throw new RuntimeException('Outro envio financeiro esta em processamento. Aguarde e tente novamente.');
    try{
        return $callback();
    }finally{
        try{$db->query('SELECT RELEASE_LOCK('.$quoted.')');}
        catch(Throwable $e){adm_log('FINANCE_EMAIL_LOCK_RELEASE_ERROR',['error'=>$e->getMessage()]);}
    }
}

function finance_mailer_auto_dispatch(int $limit=8,bool $force=false): array
{
    $cfg=finance_mailer_config();
    if(empty($cfg['enabled'])||(!$force&&empty($cfg['auto_enabled']))){
        return ['ran'=>false,'sent'=>0,'failed'=>0,'resolved'=>0,'reason'=>'disabled'];
    }
    // Manual backlog recovery is allowed only for the configured and TESTED
    // sender. The routine still validates each outstanding charge/payment.
    if($force&&trim((string)($cfg['last_test_ok_at']??''))===''){
        return ['ran'=>false,'sent'=>0,'failed'=>0,'resolved'=>0,'reason'=>'smtp_test_required'];
    }
    if(trim((string)($cfg['secret']??''))===''){
        return ['ran'=>false,'sent'=>0,'failed'=>0,'resolved'=>0,'reason'=>'password_missing'];
    }
    if(!$force){
        $hour=(int)finance_mailer_now()->format('G');
        $start=(int)($cfg['send_hour_start']??9);
        $end=(int)($cfg['send_hour_end']??18);
        if($hour<$start||$hour>=$end){
            return ['ran'=>false,'sent'=>0,'failed'=>0,'resolved'=>0,'reason'=>'outside_send_window','window'=>sprintf('%02d:00-%02d:00',$start,$end)];
        }
    }


    return finance_mailer_queue_lock(static function() use ($limit,$force,$cfg): array {
        $limit=max(1,min(20,$limit));
    
        // Fresh auto-activation starts a NEW queue window. Do not silently resend
        // earlier reminders/thank-you emails from a failed or blocked SMTP account.
        // An explicit "Processar fila agora" action ($force) may review these after
        // the operator has tested the new sender.
        $autoStart=trim((string)($cfg['auto_started_at']??''));
        $autoWindow=!$force && preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/',$autoStart)===1;
        $sql="SELECT * FROM billing_communications
            WHERE channel='email'
              AND status IN ('prepared','retry')
              AND COALESCE(send_attempts,0)<5
              AND (last_attempt_at IS NULL OR last_attempt_at<=DATE_SUB(NOW(),INTERVAL 15 MINUTE))";
        if($autoWindow)$sql.=" AND prepared_at >= ?";
        $sql.=" ORDER BY prepared_at ASC,id ASC LIMIT ".$limit;
        $st=adm_db()->prepare($sql);
        $st->execute($autoWindow?[$autoStart]:[]);
        $rows=$st->fetchAll()?:[];
        $sent=0;$failed=0;$resolved=0;
    
        foreach($rows as $row){
            if(finance_mailer_daily_quota_status()['remaining']<1)break;
            $id=(int)$row['id'];
            // The authoritative financial state may change between preparing
            // a message and a worker cycle. Invalid entries never send.
            if(!finance_mailer_communication_valid($row)){
                $upd=adm_db()->prepare("UPDATE billing_communications
                    SET status='resolved',last_error=NULL,updated_at=NOW()
                    WHERE id=? AND status IN ('prepared','retry')");
                $upd->execute([$id]);
                if($upd->rowCount()>0)$resolved++;
                continue;
            }
            // Claim before sending; "sending" is deliberately excluded from
            // every automatic queue query. A crash cannot silently resend an
            // email that the SMTP provider may already have accepted.
            $db=adm_db();
            $claim=$db->prepare("UPDATE billing_communications
                SET status='sending',last_attempt_at=NOW(),
                    send_attempts=COALESCE(send_attempts,0)+1,
                    last_error=NULL,updated_at=NOW()
                WHERE id=? AND channel='email' AND status IN ('prepared','retry')
                  AND COALESCE(send_attempts,0)<5
                  AND (last_attempt_at IS NULL OR last_attempt_at<=DATE_SUB(NOW(),INTERVAL 15 MINUTE))");
            $claim->execute([$id]);
            if($claim->rowCount()!==1) continue;

            $smtpAccepted=false;
            try{
                $to=trim((string)($row['recipient']??''));
                $subject=(string)($row['subject']??'Cotativa');
                $html=finance_mailer_html($row);
                finance_mailer_daily_quota_reserve();
                finance_mailer_smtp_send($to,$subject,$html,(string)($row['message']??''));
                $smtpAccepted=true;
                $update=$db->prepare("UPDATE billing_communications
                    SET status='sent',sent_at=NOW(),last_error=NULL,updated_at=NOW()
                    WHERE id=? AND status='sending'");
                $update->execute([$id]);
                if($update->rowCount()!==1){
                    throw new RuntimeException('SMTP aceitou, mas o banco nao confirmou a entrega.');
                }
                try{
                    adm_audit('finance_email_auto_sent','billing_communication',(string)$id,[
                        'recipient'=>$to,'communication_type'=>(string)$row['communication_type']
                    ]);
                    adm_log('FINANCE_EMAIL_AUTO_SENT',['communication_id'=>$id,'recipient'=>$to,'type'=>$row['communication_type']]);
                }catch(Throwable $auditError){
                    try{adm_log('FINANCE_EMAIL_AUTO_AUDIT_ERROR',['communication_id'=>$id,'error'=>$auditError->getMessage()]);}catch(Throwable $ignored){}
                }
                $sent++;
            }catch(Throwable $e){
                $msg=mb_substr($e->getMessage(),0,1800);
                if($smtpAccepted){
                    // Never turn a potentially delivered SMTP message back to
                    // "retry". Leave "sending" for manual review instead.
                    try{adm_log('FINANCE_EMAIL_AUTO_DELIVERY_UNCERTAIN',['communication_id'=>$id,'error'=>$msg]);}catch(Throwable $ignored){}
                    $failed++;
                    continue;
                }
                $upd=$db->prepare("UPDATE billing_communications
                    SET status='retry',last_error=?,updated_at=NOW()
                    WHERE id=? AND status='sending'");
                try{$upd->execute([$msg,$id]);}
                catch(Throwable $dbError){
                    try{adm_log('FINANCE_EMAIL_AUTO_STATUS_ERROR',['communication_id'=>$id,'error'=>$dbError->getMessage()]);}catch(Throwable $ignored){}
                }
                adm_log('FINANCE_EMAIL_AUTO_ERROR',['communication_id'=>$id,'error'=>$msg]);
                $failed++;
            }
        }

        if($rows){
            adm_set_setting('billing_email_last_dispatch_at',adm_now());
            adm_set_setting('billing_email_last_dispatch_json',json_encode([
                'sent'=>$sent,'failed'=>$failed,'resolved'=>$resolved
            ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        }
    
        return ['ran'=>true,'sent'=>$sent,'failed'=>$failed,'resolved'=>$resolved,'checked'=>count($rows)];
    });
}


/**
 * Manual, one-message-at-a-time send. Called only by the authenticated
 * Finance Email Center POST handler after CSRF and explicit human consent.
 */
function finance_mailer_send_one(int $communicationId,bool $allowFinalAttempt=false): array
{
    if($communicationId<=0) throw new RuntimeException('E-mail financeiro invalido.');
    $cfg=finance_mailer_config();
    if(empty($cfg['enabled'])||trim((string)($cfg['secret']??''))===''){
        throw new RuntimeException('SMTP financeiro desativado ou senha nao configurada.');
    }
    if(trim((string)($cfg['last_test_ok_at']??''))===''){
        throw new RuntimeException('Execute um teste SMTP valido antes do envio individual.');
    }
    return finance_mailer_queue_lock(static function() use ($communicationId,$allowFinalAttempt): array {
        $db=adm_db();
        $st=$db->prepare("SELECT bc.*,cl.email client_email,cl.name client_name
            FROM billing_communications bc
            JOIN billing_clients cl ON cl.id=bc.client_id
            WHERE bc.id=? AND bc.channel='email' LIMIT 1");
        $st->execute([$communicationId]);
        $row=$st->fetch();
        if(!$row) throw new RuntimeException('E-mail nao encontrado na fila do Finance Lab.');
        if(!in_array((string)$row['status'],['prepared','retry'],true)){
            throw new RuntimeException('Este e-mail ja nao esta pendente. Estado atual: '.(string)$row['status'].'.');
        }

        $attempts=max(0,(int)($row['send_attempts']??0));
        if($attempts>=6) throw new RuntimeException('Limite de seguranca de 6 tentativas atingido. Revise o caso antes de qualquer outra acao.');
        if($attempts>=5&&!$allowFinalAttempt){
            throw new RuntimeException('Este e-mail atingiu 5/5 tentativas. Autorize expressamente uma unica tentativa adicional.');
        }
        if($attempts<5&&$allowFinalAttempt){
            throw new RuntimeException('Confirmacao de tentativa adicional nao se aplica a esta mensagem.');
        }
        if(!filter_var((string)$row['recipient'],FILTER_VALIDATE_EMAIL)){
            throw new RuntimeException('Destinatario invalido. Corrija o cadastro antes de enviar.');
        }
        $actual=strtolower(trim((string)($row['client_email']??'')));
        $recipient=strtolower(trim((string)$row['recipient']));
        if($actual===''||$actual!==$recipient){
            throw new RuntimeException('O e-mail do cliente foi alterado desde a criacao da fila. Revise o cadastro e gere uma nova comunicacao; nao e seguro enviar para o destinatario antigo.');
        }

        // Re-check charge/payment at the time of POST, not when rendering a card.
        if(!finance_mailer_communication_valid($row)){
            throw new RuntimeException('Cobranca paga/cancelada, etapa de vencimento desatualizada ou pagamento inexistente. O envio foi bloqueado, sem alterar a fila.');
        }
        $duplicate=$db->prepare("SELECT COUNT(*) FROM billing_communications
            WHERE id<>? AND channel='email' AND status='sent' AND fingerprint=?");
        $duplicate->execute([$communicationId,(string)$row['fingerprint']]);
        if((int)$duplicate->fetchColumn()>0){
            throw new RuntimeException('Ja existe envio confirmado para a mesma comunicacao. Envio duplicado bloqueado.');
        }
        // Cooldown is checked by the atomic UPDATE against MySQL NOW()
        // to avoid PHP/MySQL timezone differences and double-click races.

        if(finance_mailer_daily_quota_status()['remaining']<1){
            throw new RuntimeException('O limite diário de envios do Finance Lab foi atingido.');
        }

        // Claim before SMTP: a simultaneous worker or a double click cannot
        // send the same row. "sending" is excluded from cron's pending query.
        $claim=$db->prepare("UPDATE billing_communications
            SET status='sending',send_attempts=COALESCE(send_attempts,0)+1,
                last_attempt_at=NOW(),last_error=NULL,updated_at=NOW()
            WHERE id=? AND channel='email' AND status IN ('prepared','retry')
              AND COALESCE(send_attempts,0)=?
              AND (last_attempt_at IS NULL OR last_attempt_at<=DATE_SUB(NOW(),INTERVAL 15 MINUTE))");
        $claim->execute([$communicationId,$attempts]);
        if($claim->rowCount()!==1){
            throw new RuntimeException('Envio nao autorizado: fila alterada ou intervalo de 15 minutos ainda nao concluido. Atualize a pagina.');
        }

        $smtpAccepted=false;
        try{
            $subject=(string)($row['subject']??'Cotativa');
            $recipient=(string)$row['recipient'];
            finance_mailer_daily_quota_reserve();
            finance_mailer_smtp_send($recipient,$subject,finance_mailer_html($row),(string)($row['message']??''));
            $smtpAccepted=true;
            $upd=$db->prepare("UPDATE billing_communications
                SET status='sent',sent_at=NOW(),sent_by=?,last_error=NULL,updated_at=NOW()
                WHERE id=? AND status='sending'");
            $upd->execute([(int)(adm_user()['id']??0)?:null,$communicationId]);
            if($upd->rowCount()!==1){
                // SMTP may have accepted the email. Leave it as "sending"
                // rather than silently queueing a possible duplicate.
                adm_log('FINANCE_EMAIL_MANUAL_CONFIRM_UNCERTAIN',['communication_id'=>$communicationId]);
                throw new RuntimeException('O servidor SMTP pode ter aceitado o e-mail, mas nao houve confirmacao no banco. Nao reenvie: verifique a caixa Enviados e os logs.');
            }
            // Audit/log outages must never turn an accepted SMTP delivery
            // back into retry; status is already saved as sent.
            try{
                adm_audit('finance_email_manual_sent','billing_communication',(string)$communicationId,[
                    'client_id'=>(int)$row['client_id'],'recipient'=>$recipient,
                    'attempts'=>$attempts+1,'override_5_of_5'=>$allowFinalAttempt
                ]);
                adm_log('FINANCE_EMAIL_MANUAL_SENT',['communication_id'=>$communicationId,'attempts'=>$attempts+1]);
            }catch(Throwable $auditError){
                try{adm_log('FINANCE_EMAIL_MANUAL_AUDIT_ERROR',['communication_id'=>$communicationId,'error'=>$auditError->getMessage()]);}catch(Throwable $ignored){}
            }
            return ['ok'=>true,'id'=>$communicationId,'recipient'=>$recipient,'attempts'=>$attempts+1];
        }catch(Throwable $e){
            // If the SMTP attempt failed, make its exact error visible in the
            // review queue. Do not erase the attempts or old send history.
            $msg=mb_substr($e->getMessage(),0,1800);
            if($smtpAccepted){
                // The SMTP send returned successfully. A failed DB update
                // may leave an accepted delivery unconfirmed. Never auto
                // retry such a message; the "sending" status is intentional.
                try{adm_log('FINANCE_EMAIL_MANUAL_CONFIRM_UNCERTAIN',['communication_id'=>$communicationId,'error'=>$msg]);}catch(Throwable $ignored){}
                throw new RuntimeException('O SMTP pode ter aceitado o e-mail, mas o banco nao confirmou o estado. Nao reenvie: confira a caixa Enviados e os logs.',0,$e);
            }
            $upd=$db->prepare("UPDATE billing_communications
                SET status='retry',last_error=?,updated_at=NOW()
                WHERE id=? AND status='sending'");
            try{$upd->execute([$msg,$communicationId]);}
            catch(Throwable $dbError){
                adm_log('FINANCE_EMAIL_MANUAL_STATUS_ERROR',['communication_id'=>$communicationId,'error'=>$dbError->getMessage()]);
            }
            adm_log('FINANCE_EMAIL_MANUAL_FAILED',['communication_id'=>$communicationId,'error'=>$msg]);
            throw $e;
        }
    });
}
