<?php

declare(strict_types=1);

/**
 * AJAX mailbox checks used in Prospector. Does not send messages or auto-enable
 * prospecting; draft checks are intentionally not persisted as activation proof.
 */

function adm_prospector_mail_test_destination(string $host,int $port,string $protocol): void
{
    $host=adm_prospector_mail_account_host($host,strtoupper($protocol));
    $allowed=$protocol==='smtp'?[25,465,587,2525]:[143,993];
    if(!in_array($port,$allowed,true)){
        throw new RuntimeException('Porta '.strtoupper($protocol).' não autorizada para teste. Use '.implode(', ',$allowed).'.');
    }
    // Prevent internal-network and instance-metadata probing from the admin UI.
    $records=@dns_get_record($host,DNS_A|DNS_AAAA);
    if(!is_array($records) || !$records){
        throw new RuntimeException('O servidor '.strtoupper($protocol).' não possui DNS público válido.');
    }
    $valid=0;
    foreach($records as $record){
        $ip=(string)($record['ip']??$record['ipv6']??'');
        if($ip==='')continue;
        if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)){
            throw new RuntimeException('O hostname '.strtoupper($protocol).' resolve para uma rede privada ou reservada.');
        }
        $valid++;
    }
    if($valid<1){
        throw new RuntimeException('O servidor '.strtoupper($protocol).' não possui IP público válido.');
    }
}

function adm_prospector_mail_preview_config(array $input,string $protocol): array
{
    adm_prospector_mail_accounts_admin();
    if(!in_array($protocol,['smtp','imap'],true))throw new RuntimeException('Protocolo inválido.');

    $id=(int)($input['sender_id']??0);
    $email=strtolower(trim((string)($input['sender_email']??'')));
    if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Informe o endereço da conta.');

    $saved=null;
    if($id>0){
        $saved=adm_prospector_email_sender_find($email);
        if(!$saved || (int)$saved['id']!==$id)throw new RuntimeException('Conta não encontrada ou endereço alterado.');
    }
    $t=$saved?(array)adm_prospector_mail_account_transport($saved):[];
    $userField=$protocol==='smtp'?'sender_smtp_username':'sender_imap_username';
    $hostField=$protocol==='smtp'?'sender_smtp_host':'sender_imap_host';
    $portField=$protocol==='smtp'?'sender_smtp_port':'sender_imap_port';
    $encryptField=$protocol==='smtp'?'sender_smtp_encryption':'sender_imap_encryption';

    $hostname=adm_prospector_mail_account_host((string)($input[$hostField]??$t[$protocol.'_host']??''),strtoupper($protocol));
    $port=(int)($input[$portField]??$t[$protocol.'_port']??0);
    $encryption=strtolower(trim((string)($input[$encryptField]??$t[$protocol.'_encryption']??'ssl')));
    if(!in_array($encryption,['ssl','tls'],true))throw new RuntimeException('Criptografia inválida.');
    $username=strtolower(trim((string)($input[$userField]??$t[$protocol.'_username']??$email)));
    if(!filter_var($username,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Informe um usuário '.strtoupper($protocol).' válido.');
    adm_prospector_mail_test_destination($hostname,$port,$protocol);

    $smtpNew=(string)($input['sender_password']??'');
    $imapNew=(string)($input['sender_imap_password']??'');
    $smtpSaved=(string)($saved['password']??'');
    $imapSaved=(string)($saved['imap_password']??'');
    $smtpPassword=$smtpNew!==''?$smtpNew:$smtpSaved;
    $imapPassword=$imapNew!==''?$imapNew:($imapSaved!==''?$imapSaved:$smtpPassword);
    $password=$protocol==='smtp'?$smtpPassword:$imapPassword;
    if($password==='')throw new RuntimeException('Preencha a senha de autenticação '.strtoupper($protocol).' antes de testar.');

    return [
        'host'=>$hostname,'port'=>$port,'encryption'=>$encryption,
        'username'=>$username,'password'=>$password
    ];
}

function adm_prospector_mail_test_preview(array $input,string $protocol): array
{
    $cfg=adm_prospector_mail_preview_config($input,$protocol);
    if($protocol==='smtp'){
        require_once __DIR__.'/finance_mailer.php';
        finance_mailer_smtp_auth_check($cfg['username'],$cfg['password'],[
            'enabled'=>true,'host'=>$cfg['host'],'port'=>$cfg['port'],
            'encryption'=>$cfg['encryption'],'username'=>$cfg['username'],
            'secret'=>$cfg['password']
        ]);
    }else{
        require_once __DIR__.'/prospector_agents/responses.php';
        adm_prospector_responses_mailbox_auth_check($cfg['username'],$cfg['password'],[
            'imap_host'=>$cfg['host'],'imap_port'=>$cfg['port'],
            'imap_encryption'=>$cfg['encryption'],'imap_secret'=>$cfg['password']
        ]);
    }
    return [
        'protocol'=>$protocol,'persisted'=>false,
        'message'=>strtoupper($protocol).' autenticado com sucesso. Nenhuma mensagem foi enviada. Salve a conta e confirme novamente para liberar a ativação.'
    ];
}

/**
 * Safe detail for inline feedback. Never echo request passwords or binary data.
 */
function adm_prospector_mail_test_error(Throwable $error,array $input): string
{
    $message=trim($error->getMessage());
    foreach(['sender_password','sender_imap_password'] as $name){
        $secret=(string)($input[$name]??'');
        if($secret!=='')$message=str_replace($secret,'[oculto]',$message);
    }
    $message=preg_replace('/[\x00-\x1F\x7F]/u',' ',$message)??'Não foi possível validar a conexão.';
    return mb_substr($message,0,420);
}
