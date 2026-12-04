<?php

declare(strict_types=1);

require_once __DIR__.'/inbound_reader.php';

function adm_prospector_response_mailboxes(bool $includeInactive=false): array
{
    require_once __DIR__.'/../finance_mailer.php';
    $smtp=finance_mailer_config();
    $base=[
        'host'=>(string)adm_setting('prospector_responses_imap_host','imap.titan.email'),
        'port'=>max(1,min(65535,(int)adm_setting('prospector_responses_imap_port',993))),
        'password'=>(string)($smtp['secret']??''),
    ];

    $senders=function_exists('adm_prospector_email_senders')?adm_prospector_email_senders(false):[];
    $out=[];
    foreach($senders as $sender){
        if(!$includeInactive && empty($sender['active'])) continue;
        $email=strtolower(trim((string)($sender['email']??'')));
        if(!filter_var($email,FILTER_VALIDATE_EMAIL)) continue;
        $transport=adm_prospector_mail_account_transport($sender);
        $password=(string)($sender['imap_password']??$sender['password']??'');
        if($password==='') continue;
        $out[]=[
            'sender_id'=>(int)($sender['id']??0),
            'host'=>(string)($transport['imap_host']??$base['host']),
            'port'=>(int)($transport['imap_port']??$base['port']),
            'encryption'=>(string)($transport['imap_encryption']??'ssl'),
            'username'=>(string)($transport['imap_username']??$email),'password'=>$password,
            'last_uid'=>(int)($sender['last_uid']??0),
            'last_sync_at'=>(string)($sender['last_sync_at']??''),
            'last_error'=>(string)($sender['last_imap_error']??''),
        ];
    }

    if(!$out && !adm_table_exists('prospector_email_senders')){
        $email=strtolower(trim((string)($smtp['username']??$smtp['from_email']??'contato@cotativa.com')));
        if(filter_var($email,FILTER_VALIDATE_EMAIL)){
            $out[]=[
                'sender_id'=>0,'host'=>$base['host'],'port'=>$base['port'],
                'username'=>$email,'password'=>$base['password'],
                'last_uid'=>(int)adm_setting('prospector_responses_last_uid',0),
                'last_sync_at'=>(string)adm_setting('prospector_responses_last_sync_at',''),
                'last_error'=>(string)adm_setting('prospector_responses_last_error',''),
            ];
        }
    }
    return $out;
}

function adm_prospector_responses_config(): array
{
    $mailboxes=adm_prospector_response_mailboxes();
    $first=$mailboxes[0]??[];
    return [
        'enabled'=>(bool)adm_setting('prospector_responses_enabled',true),
        'host'=>(string)($first['host']??adm_setting('prospector_responses_imap_host','imap.titan.email')),
        'port'=>(int)($first['port']??max(1,min(65535,(int)adm_setting('prospector_responses_imap_port',993)))),
        'username'=>(string)($first['username']??''),
        'password'=>(string)($first['password']??''),
        'last_uid'=>(int)($first['last_uid']??0),
        'last_sync_at'=>(string)adm_setting('prospector_responses_last_sync_at',''),
        'last_error'=>(string)adm_setting('prospector_responses_last_error',''),
        'mailbox_count'=>count($mailboxes),
    ];
}

function adm_prospector_is_sender_email(string $email): bool
{
    $email=strtolower(trim($email));
    if($email==='') return false;
    foreach(adm_prospector_response_mailboxes() as $mailbox){
        if(strtolower((string)($mailbox['username']??''))===$email) return true;
    }
    return false;
}

function adm_prospector_imap_quote(string $value): string
{
    return '"'.str_replace(['\\','"'],['\\\\','\\"'],$value).'"';
}

function adm_prospector_imap_command($socket,string $tag,string $command): array
{
    $written=fwrite($socket,$tag.' '.$command."\r\n");
    if($written===false) throw new RuntimeException('Falha ao enviar comando IMAP.');

    $lines=[];$literals=[];$status='';
    while(!feof($socket)){
        $line=fgets($socket,8192);
        if($line===false) break;
        $lines[]=$line;
        if(preg_match('/\{(\d+)\}\r?\n$/',$line,$m)){
            $remaining=(int)$m[1];$data='';
            while($remaining>0 && !feof($socket)){
                $chunk=fread($socket,$remaining);
                if($chunk===false||$chunk==='') break;
                $data.=$chunk;$remaining-=strlen($chunk);
            }
            $literals[]=$data;
        }
        if(str_starts_with($line,$tag.' ')){
            $status=trim($line);
            break;
        }
    }
    if($status===''||stripos($status,$tag.' OK')!==0){
        throw new RuntimeException('IMAP rejeitou o comando: '.mb_substr(trim($status!==''?$status:implode('',$lines)),0,500));
    }
    return ['lines'=>$lines,'literals'=>$literals,'status'=>$status];
}

function adm_prospector_responses_mailbox_auth_check(string $username,string $password='',?array $overrideConfig=null): bool
{
    $username=strtolower(trim($username));
    if(!filter_var($username,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Remetente IMAP inválido.');

    require_once __DIR__.'/../finance_mailer.php';
    $smtp=finance_mailer_config();
    $password=$password!==''?$password:(string)($smtp['secret']??'');
    if($password==='') throw new RuntimeException('Senha IMAP da caixa não configurada.');

    $host=(string)($overrideConfig['imap_host']??adm_setting('prospector_responses_imap_host','imap.titan.email'));
    $port=max(1,min(65535,(int)($overrideConfig['imap_port']??adm_setting('prospector_responses_imap_port',993))));
    $encryption=(string)($overrideConfig['imap_encryption']??'ssl');
    $target=($encryption==='tls'?'tcp://':'ssl://').$host.':'.$port;
    $ctx=stream_context_create(['ssl'=>[
        'verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false,'SNI_enabled'=>true,'peer_name'=>$host
    ]]);
    $errno=0;$errstr='';
    $socket=@stream_socket_client($target,$errno,$errstr,12,STREAM_CLIENT_CONNECT,$ctx);
    if(!$socket) throw new RuntimeException('Não foi possível conectar ao IMAP compartilhado: '.($errstr!==''?$errstr:'falha de conexão').' ('.$errno.').');
    stream_set_timeout($socket,12);

    try{
        $banner=fgets($socket,8192);
        if(!is_string($banner)||stripos($banner,'OK')===false) throw new RuntimeException('IMAP não iniciou corretamente.');
        if($encryption==='tls'){
            adm_prospector_imap_command($socket,'T000','STARTTLS');
            if(@stream_socket_enable_crypto($socket,true,STREAM_CRYPTO_METHOD_TLS_CLIENT)!==true){
                throw new RuntimeException('Não foi possível iniciar STARTTLS no IMAP.');
            }
        }
        adm_prospector_imap_command($socket,'T001','LOGIN '.adm_prospector_imap_quote($username).' '.adm_prospector_imap_quote($password));
        try{adm_prospector_imap_command($socket,'T999','LOGOUT');}catch(Throwable){}
        return true;
    }finally{
        fclose($socket);
    }
}

function adm_prospector_decode_header_value(string $value): string
{
    $value=trim($value);
    if(function_exists('iconv_mime_decode')){
        $decoded=@iconv_mime_decode($value,ICONV_MIME_DECODE_CONTINUE_ON_ERROR,'UTF-8');
        if(is_string($decoded)&&$decoded!=='') return trim($decoded);
    }
    return $value;
}

function adm_prospector_parse_headers(string $raw): array
{
    $raw=preg_replace("/\r?\n[ \t]+/",' ',trim($raw));
    $out=[];
    foreach(preg_split("/\r?\n/",$raw)?:[] as $line){
        $pos=strpos($line,':');
        if($pos===false) continue;
        $key=strtolower(trim(substr($line,0,$pos)));
        $val=trim(substr($line,$pos+1));
        if($key!=='') $out[$key]=adm_prospector_decode_header_value($val);
    }
    return $out;
}

function adm_prospector_email_from_header(string $value): string
{
    if(preg_match('/<([^>]+)>/',$value,$m)) $value=$m[1];
    $value=trim($value," \t\n\r\0\x0B\"");
    return filter_var($value,FILTER_VALIDATE_EMAIL)?strtolower($value):'';
}

function adm_prospector_decode_body(string $body,array $headers): string
{
    $enc=strtolower((string)($headers['content-transfer-encoding']??''));
    if($enc==='base64'){
        $decoded=base64_decode(preg_replace('/\s+/','',$body),true);
        if(is_string($decoded)) $body=$decoded;
    }elseif($enc==='quoted-printable'){
        $body=quoted_printable_decode($body);
    }
    if(str_contains(strtolower((string)($headers['content-type']??'')),'text/html')){
        $body=html_entity_decode(strip_tags($body),ENT_QUOTES|ENT_HTML5,'UTF-8');
    }
    $body=preg_replace('/\s+/u',' ',trim($body));
    return mb_substr((string)$body,0,8000);
}

function adm_prospector_response_classify(string $from,string $subject,string $body,array $headers=[]): string
{
    $auto=strtolower(trim((string)($headers['auto-submitted']??'')));
    $precedence=strtolower(trim((string)($headers['precedence']??'')));
    $contentType=strtolower((string)($headers['content-type']??''));
    $text=mb_strtolower($subject.' '.$body,'UTF-8');
    $isDsn=str_contains($from,'mailer-daemon') || str_contains($from,'postmaster')
        ||str_contains($contentType,'delivery-status')
        ||preg_match('/undeliver|delivery status notification|mail delivery failed|falha na entrega|não foi entregue|nao foi entregue/u',$text);
    // Permanent Gmail 550 5.1.1 is not an automatic reply or temporary failure.
    // Parse DSNs BEFORE Auto-Submitted headers (delivery notices are themselves automatic).
    if($isDsn){
        if(preg_match('/(?:5\\.1\\.1|5\\.1\\.10|user unknown|does not exist|address not found|no such user|recipient rejected|destinat[aá]rio.*inexist)/u',$text))return 'bounce_hard';
        return 'bounce_soft';
    }
    if(($auto!==''&&$auto!=='no')||in_array($precedence,['bulk','junk','list'],true)
       ||!empty($headers['x-autoreply'])||!empty($headers['x-autorespond'])||!empty($headers['list-id']))return 'auto_reply';
    if(preg_match('/resposta autom[aá]tica|automatic reply|out of office|fora do escrit[oó]rio|auto.?reply/u',$text))return 'auto_reply';
    if(preg_match('/n[aã]o quero receber|nao quero receber|descadastr|unsubscribe|remover meu e.?mail|pare de enviar|não envie mais|nao envie mais/u',$text))return 'optout';
    if(preg_match('/n[aã]o tenho interesse|sem interesse|não interessa|nao interessa/u',$text))return 'not_interested';
    if(preg_match('/tenho interesse|quero saber|pode me ligar|podemos conversar|vamos conversar|me chama|whatsapp|orçamento|orcamento/u',$text))return 'interested';
    if(preg_match('/mais pra frente|mais para frente|semana que vem|m[eê]s que vem|depois eu vejo|falar depois/u',$text))return 'later';
    return 'reply';
}

function adm_prospector_find_lead_by_email(string $email): ?array
{
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)) return null;
    try{
        $st=adm_db()->prepare("SELECT * FROM prospector_leads WHERE LOWER(email)=LOWER(?) ORDER BY id DESC LIMIT 1");
        $st->execute([$email]);
        $row=$st->fetch();
        return $row?:null;
    }catch(Throwable){return null;}
}

function adm_prospector_bounce_target(string $subject,string $body): ?array
{
    // Prefer the recipient explicitly declared by the DSN, not an arbitrary
    // contact mentioned in an attached original message.
    if(preg_match('/(?:final|original)-recipient\\s*:\\s*(?:rfc822\\s*;\\s*)?([A-Z0-9._%+\\-]+@[A-Z0-9.\\-]+\\.[A-Z]{2,})/iu',$body,$dsn)){
        $mail=strtolower((string)$dsn[1]);
        if(!adm_prospector_is_sender_email($mail)){
            return adm_prospector_find_lead_by_email($mail);
        }
    }
    preg_match_all('/[A-Z0-9._%+\\-]+@[A-Z0-9.\\-]+\\.[A-Z]{2,}/iu',$subject.' '.$body,$m);
    foreach(array_unique(array_map('strtolower',$m[0]??[])) as $email){
        if(adm_prospector_is_sender_email($email)) continue;
        if($lead=adm_prospector_find_lead_by_email($email)) return $lead;
    }
    return null;
}

function adm_prospector_responses_store(
    string $mailboxKey,int $uid,?array $lead,string $from,string $subject,string $body,string $classification,string $messageId='',string $receivedAt='',bool $forwardable=false
): ?int {
    if(!adm_table_exists('prospector_inbound_messages')) return null;
    try{
        $st=adm_db()->prepare("INSERT IGNORE INTO prospector_inbound_messages
            (lead_id,mailbox_key,mailbox_uid,message_id,from_email,subject,body_preview,classification,received_at,processed_at,meta_json,forward_state)
            VALUES(?,?,?,?,?,?,?,?,?,NOW(),'{}',?)");
        $st->execute([
            $lead?(int)$lead['id']:null,mb_substr(strtolower(trim($mailboxKey)),0,160),$uid,
            mb_substr($messageId,0,255),mb_substr($from,0,190),mb_substr($subject,0,500),
            mb_substr($body,0,6000),$classification,$receivedAt!==''?$receivedAt:null,
            $forwardable?'pending':'skipped'
        ]);
        return $st->rowCount()===1?(int)adm_db()->lastInsertId():null;
    }catch(Throwable $e){
        adm_log('PROSPECTOR_INBOUND_STORE_ERROR',['uid'=>$uid,'error'=>$e->getMessage()]);
        throw $e;
    }
}

function adm_prospector_responses_apply(?array $lead,string $from,string $subject,string $body,string $classification,int $uid): void
{
    if(!$lead) return;
    $leadId=(int)$lead['id'];
    if($classification==='bounce_hard'){
        if(function_exists('adm_prospector_suppress_email')){
            adm_prospector_suppress_email((string)$lead['email'],'bounce_hard','responses_agent',$leadId,['uid'=>$uid,'subject'=>$subject]);
        }
        adm_prospector_contact_event($leadId,'email','bounce',(string)$lead['email'],$subject,['classification'=>$classification,'uid'=>$uid]);
        return;
    }
    if($classification==='bounce_soft'){
        $email=(string)$lead['email'];
        $softCount=1;
        if(adm_table_exists('prospector_inbound_messages')){
            try{
                $st=adm_db()->prepare("SELECT COUNT(*) FROM prospector_inbound_messages
                    WHERE lead_id=? AND classification='bounce_soft'
                      AND processed_at>=DATE_SUB(NOW(),INTERVAL 7 DAY)");
                $st->execute([$leadId]);
                $softCount=max(1,(int)($st->fetchColumn()?:0));
            }catch(Throwable){}
        }
        if($softCount>=2 && function_exists('adm_prospector_suppress_email')){
            adm_prospector_suppress_email($email,'bounce_soft_repeat','responses_agent',$leadId,[
                'uid'=>$uid,'subject'=>$subject,'soft_bounces_7d'=>$softCount
            ]);
            adm_log('PROSPECTOR_BLACKLIST_SOFT_BOUNCE_REPEAT',[
                'lead_id'=>$leadId,'email'=>$email,'soft_bounces_7d'=>$softCount
            ]);
        }
        adm_prospector_contact_event($leadId,'email','bounce_soft',$email,$subject,[
            'classification'=>$classification,'uid'=>$uid,'soft_bounces_7d'=>$softCount,
            'blacklisted'=>$softCount>=2
        ]);
        return;
    }
    if($classification==='auto_reply'){
        adm_prospector_contact_event($leadId,'email','auto_reply',$from,$subject,['uid'=>$uid]);
        return;
    }
    if(in_array($classification,['optout','not_interested'],true)){
        if(function_exists('adm_prospector_suppress_email')){
            adm_prospector_suppress_email((string)$lead['email'],$classification,'responses_agent',$leadId,['uid'=>$uid,'subject'=>$subject]);
        }
        adm_db()->prepare("UPDATE prospector_leads SET status='discarded',updated_at=NOW() WHERE id=?")->execute([$leadId]);
        adm_prospector_contact_event($leadId,'email',$classification,$from,$subject,['uid'=>$uid,'preview'=>mb_substr($body,0,700)]);
        if(function_exists('adm_prospector_autopilot_cancel_ineligible_followups')) adm_prospector_autopilot_cancel_ineligible_followups();
        return;
    }

    // A human reply is evidence that the mailbox exists; auto-replies are not evidence.
    if(function_exists('adm_prospector_email_store')&&in_array($classification,['reply','interested','later'],true)){
        try{adm_prospector_email_store((string)$lead['email'],'confirmed','inbound_reply','responses_agent',$leadId,'Resposta real via IMAP');}
        catch(Throwable $e){adm_log('PROSPECTOR_EMAIL_CONFIRM_ERROR',['lead_id'=>$leadId,'error'=>$e->getMessage()]);}
    }
    adm_db()->prepare("UPDATE prospector_leads SET status=CASE WHEN status IN ('new','analyzing','qualified','prospected','contacted') THEN 'replied' ELSE status END,updated_at=NOW() WHERE id=?")
        ->execute([$leadId]);
    adm_prospector_contact_event($leadId,'email','reply',$from,$subject,[
        'uid'=>$uid,'classification'=>$classification,'preview'=>mb_substr($body,0,1000)
    ]);
    if(function_exists('adm_prospector_autopilot_cancel_ineligible_followups')) adm_prospector_autopilot_cancel_ineligible_followups();
}

function adm_prospector_responses_mailbox_checkpoint(array $cfg,int $lastUid,string $error=''): void
{
    $senderId=(int)($cfg['sender_id']??0);
    if($senderId>0 && adm_table_exists('prospector_email_senders')){
        try{
            adm_db()->prepare("UPDATE prospector_email_senders
                SET last_uid=?,last_sync_at=NOW(),last_imap_error=?,updated_at=NOW() WHERE id=?")
                ->execute([$lastUid,$error!==''?mb_substr($error,0,1500):null,$senderId]);
        }catch(Throwable){}
    }else{
        adm_set_setting('prospector_responses_last_uid',$lastUid,'int');
    }
}

function adm_prospector_responses_mailbox_cycle(array $cfg,int $maxMessages=25): array
{
    $mailbox=strtolower(trim((string)($cfg['username']??'')));
    if($mailbox===''||trim((string)($cfg['password']??''))===''){
        return ['ran'=>false,'mailbox'=>$mailbox,'reason'=>'mail_credentials_missing'];
    }

    $encryption=(string)($cfg['encryption']??'ssl');
    $target=($encryption==='tls'?'tcp://':'ssl://').(string)$cfg['host'].':'.(int)$cfg['port'];
    $ctx=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'SNI_enabled'=>true]]);
    $errno=0;$errstr='';
    $socket=@stream_socket_client($target,$errno,$errstr,12,STREAM_CLIENT_CONNECT,$ctx);
    if(!$socket){
        $msg='IMAP indisponível: '.($errstr!==''?$errstr:'falha de conexão');
        adm_prospector_responses_mailbox_checkpoint($cfg,(int)($cfg['last_uid']??0),$msg);
        adm_log('PROSPECTOR_RESPONSES_IMAP_ERROR',['mailbox'=>$mailbox,'error'=>$msg]);
        return ['ran'=>false,'mailbox'=>$mailbox,'reason'=>'imap_connect_error','error'=>$msg];
    }
    stream_set_timeout($socket,12);
    $banner=fgets($socket,8192);
    if(!is_string($banner)||stripos($banner,'OK')===false){
        fclose($socket);
        $msg='IMAP não iniciou corretamente.';
        adm_prospector_responses_mailbox_checkpoint($cfg,(int)($cfg['last_uid']??0),$msg);
        return ['ran'=>false,'mailbox'=>$mailbox,'reason'=>'imap_banner_error','error'=>$msg];
    }

    try{
        if($encryption==='tls'){
            adm_prospector_imap_command($socket,'A000','STARTTLS');
            if(@stream_socket_enable_crypto($socket,true,STREAM_CRYPTO_METHOD_TLS_CLIENT)!==true){
                throw new RuntimeException('Não foi possível iniciar STARTTLS no IMAP.');
            }
        }
        adm_prospector_imap_command($socket,'A001','LOGIN '.adm_prospector_imap_quote($mailbox).' '.adm_prospector_imap_quote((string)$cfg['password']));
        adm_prospector_imap_command($socket,'A002','SELECT INBOX');

        $lastUid=(int)($cfg['last_uid']??0);
        $search=$lastUid>0
            ? 'UID SEARCH UID '.($lastUid+1).':*'
            : 'UID SEARCH SINCE '.date('d-M-Y',strtotime('-7 days'));
        $res=adm_prospector_imap_command($socket,'A003',$search);
        $uids=[];
        foreach($res['lines'] as $line){
            if(str_starts_with($line,'* SEARCH')){
                foreach(preg_split('/\s+/',trim(substr($line,8)))?:[] as $v){
                    if(ctype_digit($v)) $uids[]=(int)$v;
                }
            }
        }
        $uids=array_values(array_unique(array_filter($uids,static fn($uid)=>$uid>$lastUid)));
        sort($uids);
        if(count($uids)>$maxMessages) $uids=array_slice($uids,0,$maxMessages);

        $processed=0;$matched=0;$replies=0;$bounces=0;$suppressed=0;$highest=$lastUid;$tagNo=10;
        foreach($uids as $uid){
            $highest=max($highest,$uid);
            $tag='A'.str_pad((string)$tagNo++,3,'0',STR_PAD_LEFT);
            $h=adm_prospector_imap_command($socket,$tag,'UID FETCH '.$uid.' (BODY.PEEK[HEADER.FIELDS (FROM TO SUBJECT DATE MESSAGE-ID IN-REPLY-TO REFERENCES CONTENT-TYPE CONTENT-TRANSFER-ENCODING AUTO-SUBMITTED PRECEDENCE LIST-ID X-AUTOREPLY X-AUTORESPOND)])');
            $headers=adm_prospector_parse_headers((string)($h['literals'][0]??''));
            $from=adm_prospector_email_from_header((string)($headers['from']??''));
            $subject=(string)($headers['subject']??'');
            // Ignore our own notification forward in the destination inbox.
            if($from==='contato@cotativa.com' && str_starts_with($subject,'[Cotativa · Resposta]')){
                continue;
            }
            $messageId=(string)($headers['message-id']??'');
            $receivedAt='';
            if(!empty($headers['date'])){
                $ts=strtotime((string)$headers['date']);
                if($ts) $receivedAt=date('Y-m-d H:i:s',$ts);
            }

            $tag='A'.str_pad((string)$tagNo++,3,'0',STR_PAD_LEFT);
            $b=adm_prospector_imap_command($socket,$tag,'UID FETCH '.$uid.' (BODY.PEEK[]<0.262144>)');
            $raw=(string)($b['literals'][0]??'');
            if($raw==='') throw new RuntimeException('IMAP não retornou o conteúdo da mensagem #'.$uid.'.');
            $parsed=adm_prospector_inbound_parse_message($raw);
            $body=(string)$parsed['body'];
            $classification=adm_prospector_response_classify($from,$subject,$body,$headers);

            $lead=null;
            if(str_starts_with($classification,'bounce_')){
                $lead=adm_prospector_bounce_target($subject,$body);
                $bounces++;
            }elseif($from!==''){
                $lead=adm_prospector_find_lead_by_email($from);
            }
            if($lead) $matched++;
            $forwardable=(bool)adm_setting('prospector_inbound_forward_enabled',true)
                && adm_prospector_inbound_after_cutover(
                    $receivedAt,(string)adm_setting('prospector_inbound_forward_started_at','')
                )
                && adm_prospector_inbound_should_forward($lead,$mailbox,$from,$classification,$headers);
            $storedId=adm_prospector_responses_store(
                $mailbox,$uid,$lead,$from,$subject,$body,$classification,$messageId,$receivedAt,$forwardable
            );
            if($storedId!==null){
                adm_prospector_responses_apply($lead,$from,$subject,$body,$classification,$uid);
                if($lead && in_array($classification,['reply','interested','later'],true)) $replies++;
                if($lead && in_array($classification,['bounce_hard','optout','not_interested'],true)) $suppressed++;
                $processed++;
            }
        }

        adm_prospector_responses_mailbox_checkpoint($cfg,$highest,'');
        try{adm_prospector_imap_command($socket,'A999','LOGOUT');}catch(Throwable){}
        fclose($socket);

        return [
            'ran'=>true,'mailbox'=>$mailbox,'processed'=>$processed,'matched'=>$matched,
            'replies'=>$replies,'bounces'=>$bounces,'suppressed'=>$suppressed,'last_uid'=>$highest
        ];
    }catch(Throwable $e){
        fclose($socket);
        $msg=mb_substr($e->getMessage(),0,1200);
        adm_prospector_responses_mailbox_checkpoint($cfg,(int)($cfg['last_uid']??0),$msg);
        adm_log('PROSPECTOR_RESPONSES_IMAP_ERROR',['mailbox'=>$mailbox,'error'=>$msg]);
        return ['ran'=>false,'mailbox'=>$mailbox,'reason'=>'imap_error','error'=>$msg];
    }
}

function adm_prospector_responses_cycle(int $maxMessages=25,bool $force=false): array
{
    if(!(bool)adm_setting('prospector_responses_enabled',true)) return ['ran'=>false,'reason'=>'disabled'];

    $mailboxes=adm_prospector_response_mailboxes();
    if(!$mailboxes) return ['ran'=>false,'reason'=>'mail_credentials_missing'];

    $interval=max(1,min(60,(int)adm_setting('prospector_responses_interval_minutes',3)));
    $lastSync=(string)adm_setting('prospector_responses_last_sync_at','');
    $lastTs=$lastSync!==''?(strtotime($lastSync)?:0):0;
    if(!$force && $lastTs>0 && time()-$lastTs<($interval*60)){
        return ['ran'=>false,'reason'=>'interval','next_in'=>max(0,$interval*60-(time()-$lastTs))];
    }

    $perMailbox=max(5,(int)ceil(max(1,$maxMessages)/max(1,count($mailboxes))));
    $result=[
        'ran'=>true,'mailboxes'=>count($mailboxes),'processed'=>0,'matched'=>0,
        'replies'=>0,'bounces'=>0,'suppressed'=>0,'errors'=>[]
    ];

    foreach($mailboxes as $mailbox){
        $one=adm_prospector_responses_mailbox_cycle($mailbox,$perMailbox);
        foreach(['processed','matched','replies','bounces','suppressed'] as $key){
            $result[$key]+=(int)($one[$key]??0);
        }
        if(empty($one['ran'])){
            $result['errors'][]=[
                'mailbox'=>(string)($one['mailbox']??$mailbox['username']??''),
                'error'=>(string)($one['error']??$one['reason']??'erro')
            ];
        }
    }

    adm_set_setting('prospector_responses_last_sync_at',adm_now());
    if($result['errors']){
        $parts=[];
        foreach($result['errors'] as $error){
            $parts[]=(string)$error['mailbox'].': '.(string)$error['error'];
        }
        adm_set_setting('prospector_responses_last_error',mb_substr(implode(' | ',$parts),0,3000));
    }else{
        adm_set_setting('prospector_responses_last_error','');
    }

    try{
        $result['forwarding']=adm_prospector_inbound_forward_pending(5);
    }catch(Throwable $e){
        adm_log('PROSPECTOR_INBOUND_FORWARD_CYCLE_ERROR',['error'=>$e->getMessage()]);
        $result['forwarding']=['ran'=>false,'reason'=>'exception'];
    }
    adm_log('PROSPECTOR_RESPONSES_CYCLE',$result);
    return $result;
}

function adm_prospector_responses_summary(): array
{
    $cfg=adm_prospector_responses_config();
    $out=[
        'enabled'=>$cfg['enabled'],'last_sync_at'=>$cfg['last_sync_at'],'last_error'=>$cfg['last_error'],
        'mailbox_count'=>(int)($cfg['mailbox_count']??0),
        'replies_today'=>0,'bounces_today'=>0,'optouts_today'=>0,'matched_total'=>0,
        'forwarded_today'=>0,'forward_pending'=>0,'forward_failed'=>0,'forward_review'=>0
    ];
    if(adm_table_exists('prospector_inbound_messages')){
        try{
            $row=adm_db()->query("SELECT
                SUM(classification IN ('reply','interested','later') AND DATE(processed_at)=CURDATE()) replies_today,
                SUM(classification LIKE 'bounce_%' AND DATE(processed_at)=CURDATE()) bounces_today,
                SUM(classification IN ('optout','not_interested') AND DATE(processed_at)=CURDATE()) optouts_today,
                SUM(lead_id IS NOT NULL) matched_total,
                SUM(forward_state='sent' AND DATE(forwarded_at)=CURDATE()) forwarded_today,
                SUM(forward_state='pending') forward_pending,
                SUM(forward_state='failed') forward_failed,
                SUM(forward_state='review') forward_review
              FROM prospector_inbound_messages")->fetch()?:[];
            foreach(['replies_today','bounces_today','optouts_today','matched_total','forwarded_today','forward_pending','forward_failed','forward_review'] as $k)
                $out[$k]=(int)($row[$k]??0);
        }catch(Throwable){}
    }
    return $out;
}


function adm_prospector_recent_inbound(int $limit=100,int $offset=0): array
{
    if(!adm_table_exists('prospector_inbound_messages')) return [];
    $limit=max(1,min(300,$limit));
    $offset=max(0,min(1000000,$offset));
    try{
        return adm_db()->query("SELECT m.*,l.name lead_name,l.status lead_status
            FROM prospector_inbound_messages m
            LEFT JOIN prospector_leads l ON l.id=m.lead_id
            ORDER BY m.processed_at DESC,m.id DESC LIMIT ".$limit." OFFSET ".$offset)->fetchAll()?:[];
    }catch(Throwable $e){
        adm_log('PROSPECTOR_INBOUND_LIST_ERROR',['error'=>$e->getMessage()]);
        return [];
    }
}

function adm_prospector_inbound_total(): int
{
    if(!adm_table_exists('prospector_inbound_messages')) return 0;
    try{
        return (int)adm_db()->query("SELECT COUNT(*) FROM prospector_inbound_messages")->fetchColumn();
    }catch(Throwable){
        return 0;
    }
}
