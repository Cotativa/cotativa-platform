<?php

declare(strict_types=1);

/**
 * Per-mailbox Prospector transport. Separate from Finance Lab's SMTP and IMAP.
 * Only non-secret settings are stored in transport_json; passwords use adm_encrypt.
 */
function adm_prospector_mail_account_transport(array $sender): array
{
    $raw=trim((string)($sender['transport_json']??''));
    if($raw!==''){
        $configured=json_decode($raw,true);
        if(!is_array($configured) || empty($configured['smtp_host']) || empty($configured['imap_host'])){
            throw new RuntimeException('Configuração SMTP/IMAP inválida. Edite e teste a conta antes de enviar.');
        }
        return $configured;
    }
    require_once __DIR__.'/finance_mailer.php';
    $shared=finance_mailer_config();
    $email=(string)($sender['email']??'');
    return [
        'provider'=>'legacy',
        'smtp_host'=>(string)($shared['host']??'smtp.titan.email'),
        'smtp_port'=>(int)($shared['port']??465),
        'smtp_encryption'=>(string)($shared['encryption']??'ssl'),
        'smtp_username'=>$email,
        'from_name'=>(string)($shared['from_name']??'Cotativa'),
        'imap_host'=>(string)adm_setting('prospector_responses_imap_host','imap.titan.email'),
        'imap_port'=>(int)adm_setting('prospector_responses_imap_port',993),
        'imap_encryption'=>'ssl',
        'imap_username'=>$email,
    ];
}

function adm_prospector_mail_account_smtp_override(array $sender): array
{
    $t=adm_prospector_mail_account_transport($sender);
    return [
        'enabled'=>true,
        'host'=>(string)$t['smtp_host'],
        'port'=>(int)$t['smtp_port'],
        'encryption'=>(string)$t['smtp_encryption'],
        'username'=>(string)$t['smtp_username'],
        'from_email'=>(string)$sender['email'],
        'from_name'=>(string)$t['from_name'],
        'secret'=>(string)($sender['password']??''),
        'imap_host'=>(string)$t['imap_host'],
        'imap_port'=>(int)$t['imap_port'],
        'imap_encryption'=>(string)($t['imap_encryption']??'ssl'),
        'imap_username'=>(string)$t['imap_username'],
        'imap_secret'=>(string)($sender['imap_password']??$sender['password']??''),
    ];
}

function adm_prospector_mail_accounts_admin(): void
{
    $role=strtolower((string)(adm_user()['role']??''));
    if(!in_array($role,['administrator','admin','superadmin','owner'],true)){
        throw new RuntimeException('Apenas administradores podem alterar configurações de e-mail.');
    }
}

function adm_prospector_mail_account_host(string $host,string $label): string
{
    $host=strtolower(trim($host));
    if(strlen($host)>190 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\\.)+[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/D',$host)
        || !str_contains($host,'.') || preg_match('/(?:^|\.)(localhost|local|internal|test|invalid)$/i',$host)
        || filter_var($host,FILTER_VALIDATE_IP)){
        throw new RuntimeException('Informe um hostname válido para '.$label.'.');
    }
    return $host;
}

function adm_prospector_mail_account_save(array $input): array
{
    adm_prospector_mail_accounts_admin();
    if(!adm_table_exists('prospector_email_senders') || !adm_column_exists('prospector_email_senders','transport_json')){
        throw new RuntimeException('Atualize as tabelas do Prospector antes de cadastrar a conta.');
    }
    $id=(int)($input['sender_id']??0);
    $email=strtolower(trim((string)($input['sender_email']??'')));
    $provider=strtolower(trim((string)($input['sender_provider']??'custom')));
    if(!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>190) throw new RuntimeException('Endereço de e-mail inválido.');
    if(!in_array($provider,['titan','cpanel','gmail','microsoft365','custom'],true))throw new RuntimeException('Provedor inválido.');

    $host=adm_prospector_mail_account_host((string)($input['sender_smtp_host']??''),'SMTP');
    $imapHost=adm_prospector_mail_account_host((string)($input['sender_imap_host']??''),'IMAP');
    $smtpPort=(int)($input['sender_smtp_port']??0);
    $imapPort=(int)($input['sender_imap_port']??0);
    if($smtpPort<1 || $smtpPort>65535 || $imapPort<1 || $imapPort>65535)throw new RuntimeException('Porta SMTP ou IMAP inválida.');
    $smtpEnc=strtolower(trim((string)($input['sender_smtp_encryption']??'ssl')));
    $imapEnc=strtolower(trim((string)($input['sender_imap_encryption']??'ssl')));
    if(!in_array($smtpEnc,['ssl','tls'],true) || !in_array($imapEnc,['ssl','tls'],true)){
        throw new RuntimeException('Escolha SSL/TLS ou STARTTLS para cada conexão.');
    }
    $smtpUser=strtolower(trim((string)($input['sender_smtp_username']??$email)));
    $imapUser=strtolower(trim((string)($input['sender_imap_username']??$email)));
    if(!filter_var($smtpUser,FILTER_VALIDATE_EMAIL) || !filter_var($imapUser,FILTER_VALIDATE_EMAIL)){
        throw new RuntimeException('Usuário SMTP/IMAP deve ser um endereço de e-mail.');
    }
    $fromName=trim((string)($input['sender_from_name']??'Cotativa'));
    if($fromName==='')$fromName='Cotativa';
    if(mb_strlen($fromName)>120 || preg_match('/[\r\n]/',$fromName))throw new RuntimeException('Nome do remetente inválido.');
    $limit=(int)($input['sender_daily_limit']??adm_prospector_email_daily_limit());
    if($limit<1 || $limit>100) throw new RuntimeException('Limite da caixa deve ficar entre 1 e 100.');

    $smtpPassword=(string)($input['sender_password']??'');
    $imapPassword=(string)($input['sender_imap_password']??'');
    if(strlen($smtpPassword)>1024 || strlen($imapPassword)>1024)throw new RuntimeException('Senha muito longa.');
    $transport=[
        'provider'=>$provider,'smtp_host'=>$host,'smtp_port'=>$smtpPort,'smtp_encryption'=>$smtpEnc,
        'smtp_username'=>$smtpUser,'from_name'=>$fromName,
        'imap_host'=>$imapHost,'imap_port'=>$imapPort,'imap_encryption'=>$imapEnc,
        'imap_username'=>$imapUser
    ];
    $db=adm_db();
    $json=json_encode($transport,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $db->beginTransaction();
    try {
        if($id>0){
            $st=$db->prepare('SELECT * FROM prospector_email_senders WHERE id=? FOR UPDATE');
            $st->execute([$id]);$old=$st->fetch();
            if(!$old)throw new RuntimeException('Conta não encontrada.');
            if(strtolower((string)$old['email'])!==$email)throw new RuntimeException('Para alterar o endereço, cadastre uma nova conta. O histórico da conta antiga será preservado.');
            if($smtpPassword==='' && trim((string)($old['password_enc']??''))===''){
                throw new RuntimeException('Esta conta utilizava uma senha compartilhada. Informe uma senha SMTP individual para migrá-la ao novo provedor.');
            }
            $connectionChanged=(string)($old['transport_json']??'')!==$json
                || $smtpPassword!=='' || $imapPassword!=='';
            if($connectionChanged){
                $prev=adm_prospector_mail_account_transport($old);
                $sameImap=((string)($prev['imap_host']??'')===$imapHost && (int)($prev['imap_port']??0)===$imapPort
                    && (string)($prev['imap_username']??'')===$imapUser
                    && (string)($prev['imap_encryption']??'ssl')===$imapEnc && $imapPassword===''
                    && $smtpPassword==='');
                // Changed credentials or transport: require fresh tests and manual activation.
                $sql='UPDATE prospector_email_senders SET transport_json=?,daily_limit=?,
                    password_enc=COALESCE(?,password_enc),
                    imap_password_enc=COALESCE(?,imap_password_enc),
                    active=0,smtp_test_ok_at=NULL,imap_test_ok_at=NULL,
                    paused_until=NULL,last_error=NULL,last_imap_error=NULL,
                    last_uid=CASE WHEN ?=1 THEN last_uid ELSE 0 END,
                    last_sync_at=CASE WHEN ?=1 THEN last_sync_at ELSE NULL END,
                    updated_at=NOW() WHERE id=?';
                $db->prepare($sql)->execute([$json,$limit,$smtpPassword!==''?adm_encrypt($smtpPassword):null,
                    $imapPassword!==''?adm_encrypt($imapPassword):null,$sameImap?1:0,$sameImap?1:0,$id]);
            }else{
                // Repeated Save or a quota-only edit must not erase verified tests
                // or silently deactivate an account that is already valid.
                $db->prepare('UPDATE prospector_email_senders SET daily_limit=?,updated_at=NOW() WHERE id=?')
                    ->execute([$limit,$id]);
            }
        }else{
            if($smtpPassword==='')throw new RuntimeException('Informe a senha SMTP da nova conta.');
            $st=$db->prepare('SELECT COUNT(*) FROM prospector_email_senders WHERE LOWER(email)=LOWER(?)');
            $st->execute([$email]);
            if((int)$st->fetchColumn()>0)throw new RuntimeException('Endereço já cadastrado. Use Editar configurações na conta existente.');
            $sql='INSERT INTO prospector_email_senders
                (email,password_enc,imap_password_enc,transport_json,active,daily_limit,registered_at,last_uid,created_at,updated_at)
                VALUES(?,?,?,?,0,?,NOW(),0,NOW(),NOW())';
            $db->prepare($sql)->execute([$email,adm_encrypt($smtpPassword),
                $imapPassword!==''?adm_encrypt($imapPassword):null,$json,$limit]);
            $id=(int)$db->lastInsertId();
        }
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    $state=adm_prospector_mail_account_state($id);
    adm_audit('prospector_sender_transport_saved','prospector_email_sender',(string)$id,[
        'provider'=>$provider,'smtp_host'=>$host,'imap_host'=>$imapHost,
        'active'=>$state['active'],'credentials_updated'=>$smtpPassword!=='' || $imapPassword!==''
    ]);
    return ['id'=>$id,'email'=>$email]+$state;
}

function adm_prospector_mail_account_test(int $id,string $protocol): void
{
    adm_prospector_mail_accounts_admin();
    if(!in_array($protocol,['smtp','imap'],true))throw new RuntimeException('Tipo de teste inválido.');
    $st=adm_db()->prepare('SELECT id FROM prospector_email_senders WHERE id=?');
    $st->execute([$id]);
    if(!$st->fetchColumn())throw new RuntimeException('Conta não encontrada.');
    $sender=null;
    foreach(adm_prospector_email_senders(false) as $item){
        if((int)$item['id']===$id){$sender=$item;break;}
    }
    if(!$sender)throw new RuntimeException('Conta não encontrada.');
    $cfg=adm_prospector_mail_account_smtp_override($sender);
    $column=$protocol==='smtp'?'smtp_test_ok_at':'imap_test_ok_at';
    try{
        if($protocol==='smtp'){
            require_once __DIR__.'/finance_mailer.php';
            finance_mailer_smtp_auth_check((string)$cfg['username'],(string)$cfg['secret'],$cfg);
        }else{
            require_once __DIR__.'/prospector_agents/responses.php';
            adm_prospector_responses_mailbox_auth_check((string)$cfg['imap_username'],
                (string)$cfg['imap_secret'],$cfg);
        }
        adm_db()->prepare("UPDATE prospector_email_senders SET `$column`=NOW(),
            last_error=CASE WHEN ?='smtp' THEN NULL ELSE last_error END,
            last_imap_error=CASE WHEN ?='imap' THEN NULL ELSE last_imap_error END,
            updated_at=NOW() WHERE id=?")->execute([$protocol,$protocol,$id]);
        adm_audit('prospector_sender_connection_test','prospector_email_sender',(string)$id,['protocol'=>$protocol,'success'=>true]);
    }catch(Throwable $e){
        $error=mb_substr($e->getMessage(),0,1000);
        $field=$protocol==='smtp'?'last_error':'last_imap_error';
        adm_db()->prepare("UPDATE prospector_email_senders SET `$field`=?,`$column`=NULL,active=0,updated_at=NOW() WHERE id=?")
            ->execute([$error,$id]);
        adm_log('PROSPECTOR_SENDER_CONNECTION_FAILED',['sender_id'=>$id,'protocol'=>$protocol,'error'=>$error]);
        throw new RuntimeException('Falha na autenticação '.strtoupper($protocol).': '.$error);
    }
}

function adm_prospector_mail_account_state(int $id): array
{
    if($id<=0)throw new RuntimeException('Conta de e-mail inválida.');
    $st=adm_db()->prepare('SELECT id,active,email,smtp_test_ok_at,imap_test_ok_at,transport_json
        FROM prospector_email_senders WHERE id=? LIMIT 1');
    $st->execute([$id]);$row=$st->fetch();
    if(!$row)throw new RuntimeException('Conta de e-mail não encontrada.');
    $smtp=!empty($row['smtp_test_ok_at']);
    $imap=!empty($row['imap_test_ok_at']);
    $ready=$smtp&&$imap;
    $active=!empty($row['active']);
    $globalPaused=(bool)adm_setting('prospector_email_safety_paused',true);
    $activeCount=(int)(adm_db()->query('SELECT COUNT(*) FROM prospector_email_senders WHERE active=1')->fetchColumn()?:0);
    $why=[];
    if(!$smtp)$why[]='SMTP';
    if(!$imap)$why[]='IMAP';
    $reason=$ready?'':('Teste e confirme '.implode(' e ',$why).' para ativar esta conta.');
    return [
        'sender_id'=>$id,'email'=>(string)$row['email'],
        'smtp_tested'=>$smtp,'imap_tested'=>$imap,'ready'=>$ready,
        'active'=>$active,'active_senders'=>$activeCount,'global_paused'=>$globalPaused,'reason'=>$reason,
    ];
}

function adm_prospector_mail_account_assert_ready(int $id): void
{
    $state=adm_prospector_mail_account_state($id);
    if(!$state['ready'])throw new RuntimeException((string)$state['reason']);
}
