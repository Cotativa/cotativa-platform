<?php

declare(strict_types=1);

/**
 * Read-only MIME access and safe forwarding of *new* commercial replies.
 * An existing inbound row is the authorization boundary: callers cannot pick
 * an arbitrary mailbox or UID. Original messages remain in the source mailbox.
 */

function adm_prospector_inbound_headers_body(string $raw): array
{
    $pos=strpos($raw,"

");
    $length=4;
    if($pos===false){$pos=strpos($raw,"

");$length=2;}
    if($pos===false) return [adm_prospector_parse_headers($raw),''];
    return [adm_prospector_parse_headers(substr($raw,0,$pos)),substr($raw,$pos+$length)];
}

function adm_prospector_inbound_param(string $header,string $key): string
{
    if(preg_match('/(?:^|;)\s*'.preg_quote($key,'/').'\*\s*=\s*(?:"([^"]*)"|([^;\s]+))/i',$header,$m)){
        $v=(string)($m[1]!==''?$m[1]:($m[2]??''));
        if(preg_match("/^[^']*'[^']*'(.*)$/",$v,$x)) $v=$x[1];
        return rawurldecode($v);
    }
    if(preg_match('/(?:^|;)\s*'.preg_quote($key,'/').'\s*=\s*(?:"([^"]*)"|([^;\s]+))/i',$header,$m)){
        return adm_prospector_decode_header_value((string)($m[1]!==''?$m[1]:($m[2]??'')));
    }
    return '';
}

function adm_prospector_inbound_filename(array $headers): string
{
    $filename=adm_prospector_inbound_param((string)($headers['content-disposition']??''),'filename');
    if($filename==='') $filename=adm_prospector_inbound_param((string)($headers['content-type']??''),'name');
    $filename=basename(str_replace('\\','/',$filename));
    $filename=trim((string)preg_replace('/[\x00-\x1f\x7f]+/','',$filename));
    return mb_substr($filename,0,150);
}

function adm_prospector_inbound_decode_part(string $raw,array $headers): string
{
    $encoding=strtolower(trim((string)($headers['content-transfer-encoding']??'')));
    if($encoding==='base64'){
        $decoded=base64_decode(preg_replace('/\s+/','',$raw)??'',true);
        if(is_string($decoded)) return $decoded;
    }
    if($encoding==='quoted-printable') return quoted_printable_decode($raw);
    return $raw;
}

function adm_prospector_inbound_text_utf8(string $body,array $headers): string
{
    $charset=adm_prospector_inbound_param((string)($headers['content-type']??''),'charset');
    if($charset!=='' && strcasecmp($charset,'UTF-8')!==0 && function_exists('iconv')){
        $converted=@iconv($charset,'UTF-8//IGNORE',$body);
        if(is_string($converted)) $body=$converted;
    }
    if(!mb_check_encoding($body,'UTF-8')) $body=mb_convert_encoding($body,'UTF-8','UTF-8');
    return $body;
}

function adm_prospector_inbound_html_to_text(string $html): string
{
    $html=preg_replace('~<(script|style|svg|iframe|object|template)[^>]*>.*?</\1>~is','',$html)??$html;
    $html=preg_replace('~<(br|hr)\s*/?>~i',"
",$html)??$html;
    $html=preg_replace('~</(p|div|h[1-6]|li|tr|blockquote|table)>~i',"
",$html)??$html;
    $html=strip_tags($html);
    return html_entity_decode($html,ENT_QUOTES|ENT_HTML5,'UTF-8');
}

function adm_prospector_inbound_collect_parts(string $raw,array &$textParts,array &$attachments,int $depth=0,string $partId='1'): void
{
    if($depth>8 || count($textParts)+count($attachments)>90) return;
    [$headers,$body]=adm_prospector_inbound_headers_body($raw);
    $contentType=strtolower((string)($headers['content-type']??'text/plain'));
    $boundary=adm_prospector_inbound_param((string)($headers['content-type']??''),'boundary');
    if(str_starts_with($contentType,'multipart/') && $boundary!==''){
        if(strlen($boundary)>160) return;
        $chunks=explode('--'.$boundary,$body);
        for($i=1;$i<count($chunks);$i++){
            $chunk=ltrim($chunks[$i],"
");
            if(str_starts_with($chunk,'--')) break;
            $chunk=rtrim($chunk,"
");
            if($chunk!=='') adm_prospector_inbound_collect_parts($chunk,$textParts,$attachments,$depth+1,$partId.'.'.$i);
        }
        return;
    }
    $data=adm_prospector_inbound_decode_part($body,$headers);
    $filename=adm_prospector_inbound_filename($headers);
    $disposition=strtolower((string)($headers['content-disposition']??''));
    $isAttachment=$filename!=='' || str_contains($disposition,'attachment')
        || !(str_starts_with($contentType,'text/plain') || str_starts_with($contentType,'text/html'));
    if($isAttachment){
        if($filename==='') $filename='Anexo '.$partId;
        $attachments[]=[
            'part_id'=>$partId,'filename'=>$filename,
            'content_type'=>trim(explode(';',$contentType)[0]),
            'bytes'=>strlen($data),'data'=>$data
        ];
        return;
    }
    $data=adm_prospector_inbound_text_utf8($data,$headers);
    if(str_starts_with($contentType,'text/html')) $data=adm_prospector_inbound_html_to_text($data);
    $data=str_replace(["
",""],"
",$data);
    $data=preg_replace("/[ 	]+
/","
",$data)??$data;
    $data=preg_replace("/
{4,}/","


",$data)??$data;
    $textParts[]=['format'=>str_starts_with($contentType,'text/plain')?'plain':'html','body'=>trim($data)];
}

function adm_prospector_inbound_parse_message(string $raw): array
{
    [$headers]=adm_prospector_inbound_headers_body($raw);
    $textParts=[];$attachments=[];
    adm_prospector_inbound_collect_parts($raw,$textParts,$attachments);
    $plain=[];
    $html=[];
    foreach($textParts as $part){
        if($part['body']==='') continue;
        if($part['format']==='plain') $plain[]=$part['body'];
        else $html[]=$part['body'];
    }
    $body=implode("

",count($plain)>0?$plain:$html);
    if($body==='') $body='[Mensagem sem texto legível; confira os anexos ou a caixa original.]';
    return [
        'headers'=>$headers,
        'body'=>$body,
        'attachments'=>$attachments,
    ];
}

function adm_prospector_inbound_connect(array $mailbox)
{
    $host=(string)($mailbox['host']??'');
    $port=(int)($mailbox['port']??993);
    $username=(string)($mailbox['username']??'');
    $password=(string)($mailbox['password']??'');
    if(!filter_var($username,FILTER_VALIDATE_EMAIL)||$password===''||$host===''||$port<1||$port>65535){
        throw new RuntimeException('A caixa original não está configurada para leitura.');
    }
    $ctx=stream_context_create(['ssl'=>[
        'verify_peer'=>true,'verify_peer_name'=>true,
        'allow_self_signed'=>false,'SNI_enabled'=>true,'peer_name'=>$host
    ]]);
    $errno=0;$errstr='';
    $socket=@stream_socket_client('ssl://'.$host.':'.$port,$errno,$errstr,12,STREAM_CLIENT_CONNECT,$ctx);
    if(!$socket) throw new RuntimeException('Não foi possível acessar a caixa de origem.');
    stream_set_timeout($socket,18);
    try{
        $greeting=fgets($socket,8192);
        if(!is_string($greeting)||stripos($greeting,'OK')===false) throw new RuntimeException('A caixa IMAP não respondeu corretamente.');
        adm_prospector_imap_command($socket,'D001','LOGIN '.adm_prospector_imap_quote($username).' '.adm_prospector_imap_quote($password));
        adm_prospector_imap_command($socket,'D002','SELECT INBOX');
        return $socket;
    }catch(Throwable $e){
        fclose($socket);
        throw $e;
    }
}

function adm_prospector_inbound_fetch_uid($socket,int $uid,int $maxBytes=2097152): array
{
    if($uid<=0) throw new RuntimeException('Identificador IMAP inválido.');
    $maxBytes=max(8192,min(2097152,$maxBytes));
    $result=adm_prospector_imap_command($socket,'D003',
        'UID FETCH '.$uid.' (UID BODY.PEEK[]<0.'.$maxBytes.'>)');
    $raw=(string)($result['literals'][0]??'');
    if($raw==='') throw new RuntimeException('O e-mail original não está mais disponível nesta caixa.');
    // A partial fetch can include the largest permitted chunk only.
    return ['raw'=>$raw,'truncated'=>strlen($raw)>=$maxBytes];
}

function adm_prospector_inbound_mailbox_for_row(array $row): array
{
    $target=strtolower(trim((string)($row['mailbox_key']??'')));
    foreach(adm_prospector_response_mailboxes(true) as $mailbox){
        if(strtolower((string)($mailbox['username']??''))===$target) return $mailbox;
    }
    throw new RuntimeException('A caixa original não está mais conectada. Confira os remetentes no Agente E-mail.');
}

function adm_prospector_inbound_row(int $id): array
{
    if($id<1 || !adm_table_exists('prospector_inbound_messages')) throw new RuntimeException('E-mail não encontrado.');
    $st=adm_db()->prepare("SELECT m.*,l.name lead_name
        FROM prospector_inbound_messages m
        LEFT JOIN prospector_leads l ON l.id=m.lead_id WHERE m.id=? LIMIT 1");
    $st->execute([$id]);
    $row=$st->fetch();
    if(!$row) throw new RuntimeException('E-mail não encontrado.');
    return $row;
}

function adm_prospector_inbound_original(int $id): array
{
    $row=adm_prospector_inbound_row($id);
    $mailbox=adm_prospector_inbound_mailbox_for_row($row);
    $socket=adm_prospector_inbound_connect($mailbox);
    try{
        $fetch=adm_prospector_inbound_fetch_uid($socket,(int)$row['mailbox_uid']);
        try{adm_prospector_imap_command($socket,'D999','LOGOUT');}catch(Throwable){}
    }finally{
        fclose($socket);
    }
    $parsed=adm_prospector_inbound_parse_message($fetch['raw']);
    $headers=$parsed['headers'];
    // A mailbox UID is not sufficient if the mailbox was recreated. Never show
    // a different message if its Message-ID does not match the stored record.
    $storedMessageId=trim((string)($row['message_id']??''));
    $fetchedMessageId=trim((string)($headers['message-id']??''));
    if($storedMessageId!=='' && ($fetchedMessageId==='' || $fetchedMessageId!==$storedMessageId)){
        throw new RuntimeException('A mensagem da caixa mudou. A leitura foi bloqueada para proteger o histórico.');
    }
    if($storedMessageId===''){
        $from=adm_prospector_email_from_header((string)($headers['from']??''));
        $subject=mb_substr((string)($headers['subject']??''),0,500);
        if($from!==strtolower((string)($row['from_email']??'')) ||
           $subject!==(string)($row['subject']??'')){
            throw new RuntimeException('A identidade do e-mail não corresponde ao histórico salvo.');
        }
    }
    return [
        'id'=>$id,
        'lead_name'=>(string)($row['lead_name']??'Não relacionado'),
        'mailbox'=>(string)$row['mailbox_key'],
        'from'=>(string)($headers['from']??$row['from_email']??''),
        'to'=>(string)($headers['to']??$row['mailbox_key']??''),
        'subject'=>(string)($headers['subject']??$row['subject']??'Sem assunto'),
        'date'=>(string)($headers['date']??$row['received_at']??''),
        'classification'=>(string)$row['classification'],
        'body'=>$parsed['body'],
        'headers'=>$headers,
        'attachments'=>$parsed['attachments'],
        'truncated'=>$fetch['truncated'],
    ];
}

function adm_prospector_inbound_detail(int $id): array
{
    $data=adm_prospector_inbound_original($id);
    $attachments=[];
    foreach($data['attachments'] as $file){
        $attachments[]=[
            'part_id'=>$file['part_id'],
            'filename'=>$file['filename'],
            'bytes'=>$file['bytes'],
            'available'=>!$data['truncated'] && $file['bytes']<=1500000
        ];
    }
    unset($data['attachments'],$data['headers']);
    $data['attachments']=$attachments;
    $data['body']=mb_substr((string)$data['body'],0,150000);
    return $data;
}

function adm_prospector_inbound_attachment(int $id,string $partId): array
{
    if(!preg_match('/^1(?:\.\d+){0,8}$/',$partId)) throw new RuntimeException('Anexo inválido.');
    $detail=adm_prospector_inbound_original($id);
    if($detail['truncated']) throw new RuntimeException('O e-mail é grande demais para disponibilizar este anexo pelo painel.');
    foreach($detail['attachments'] as $attachment){
        if($attachment['part_id']!==$partId) continue;
        if($attachment['bytes']>1500000) throw new RuntimeException('Anexo excede o limite seguro de leitura.');
        return $attachment;
    }
    throw new RuntimeException('Anexo não encontrado.');
}

function adm_prospector_inbound_after_cutover(string $receivedAt,string $startedAt): bool
{
    $received=$receivedAt!==''?strtotime($receivedAt):false;
    $started=$startedAt!==''?strtotime($startedAt):false;
    // No reliable date or no cutover marker: fail closed, never forward backlog.
    return $received!==false && $started!==false && $received>=$started;
}

function adm_prospector_inbound_should_forward(?array $lead,string $mailbox,string $from,string $classification,array $headers=[]): bool
{
    $recipient='contato@cotativa.com';
    if(!$lead || !filter_var($from,FILTER_VALIDATE_EMAIL)) return false;
    if(!in_array($classification,['reply','interested','later','not_interested','optout'],true)) return false;
    if($mailbox===$recipient || $from===$recipient || adm_prospector_is_sender_email($from)) return false;
    $auto=strtolower(trim((string)($headers['auto-submitted']??'')));
    if($auto!=='' && $auto!=='no') return false;
    $precedence=strtolower(trim((string)($headers['precedence']??'')));
    if(in_array($precedence,['bulk','junk','list'],true)) return false;
    if(!empty($headers['list-id']) || !empty($headers['x-autoreply']) || !empty($headers['x-autorespond'])) return false;
    return true;
}

function adm_prospector_inbound_forward_pending(int $max=5): array
{
    if(!(bool)adm_setting('prospector_inbound_forward_enabled',true)) return ['ran'=>false,'reason'=>'disabled'];
    if(!adm_table_exists('prospector_inbound_messages')) return ['ran'=>false,'reason'=>'missing_table'];
    require_once __DIR__.'/../finance_mailer.php';
    $mailCfg=finance_mailer_config();
    if(empty($mailCfg['enabled']) || empty($mailCfg['password_configured'])){
        return ['ran'=>false,'reason'=>'smtp_not_ready'];
    }
    $db=adm_db();

    // Never automatically retry an uncertain SMTP acceptance after a crash.
    $db->exec("UPDATE prospector_inbound_messages SET forward_state='review',
        forward_error='Envio interrompido; verificar manualmente antes de tentar novamente.'
        WHERE forward_state='sending'
          AND (forward_last_attempt_at IS NULL OR forward_last_attempt_at<DATE_SUB(NOW(),INTERVAL 30 MINUTE))");

    $max=max(1,min(10,$max));
    $st=$db->query("SELECT id FROM prospector_inbound_messages
        WHERE forward_state IN ('pending','failed')
          AND forward_attempts<3
          AND (forward_next_attempt_at IS NULL OR forward_next_attempt_at<=NOW())
        ORDER BY id ASC LIMIT ".$max);
    $ids=array_map('intval',$st->fetchAll(PDO::FETCH_COLUMN)?:[]);
    $sent=0;$failed=0;

    foreach($ids as $id){
        $claim=$db->prepare("UPDATE prospector_inbound_messages SET
            forward_state='sending',forward_attempts=forward_attempts+1,
            forward_last_attempt_at=NOW(),forward_error=NULL
            WHERE id=? AND forward_state IN ('pending','failed')
              AND forward_attempts<3
              AND (forward_next_attempt_at IS NULL OR forward_next_attempt_at<=NOW())");
        $claim->execute([$id]);
        if($claim->rowCount()!==1) continue;
        try{
            $original=adm_prospector_inbound_original($id);
            $from=adm_prospector_email_from_header((string)$original['from']);
            $row=adm_prospector_inbound_row($id);
            $lead=$row['lead_id']?['id'=>(int)$row['lead_id']]:null;
            if(!adm_prospector_inbound_should_forward($lead,strtolower($original['mailbox']),$from,(string)$row['classification'],$original['headers']??[])){
                // Refuse to forward messages reclassified or migrated mid-flight.
                throw new RuntimeException('A mensagem não está elegível para encaminhamento automático.');
            }

            $company=(string)$original['lead_name'];
            $originalSubject=(string)$original['subject'];
            $subject=mb_substr('[Cotativa · Resposta] '.$company.' — '.$originalSubject,0,180);
            $adminUrl='https://cotativa.com/admin/?page=prospector-responses&message='.$id;
            $body=mb_substr((string)$original['body'],0,80000);
            $summary="Empresa: ".$company."\nDe: ".$from."\nCaixa: ".$original['mailbox']
                ."\nAssunto: ".$originalSubject."\nRecebido: ".$original['date']
                ."\n\nMENSAGEM ORIGINAL\n\n".$body
                ."\n\nAbrir no painel: ".$adminUrl;
            if($original['attachments']){
                $names=array_map(static fn($a)=>(string)($a['filename']??'Anexo'),$original['attachments']);
                $summary.="\n\nAnexos no original: ".implode(', ',$names)
                    ."\n(Anexos não são reenviados; abra a mensagem original no painel.)";
            }
            if($original['truncated']) $summary.="\n\n[Mensagem grande: consulte a caixa original para verificar o restante.]";
            $safe=htmlspecialchars($summary,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $replyLink='mailto:'.$from.'?subject='.rawurlencode('Re: '.$originalSubject);
            $summary.="\n\nPara responder diretamente ao cliente, use: ".$replyLink;
            $safe=htmlspecialchars($summary,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $safeLink=htmlspecialchars($replyLink,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $html='<div style="font:15px/1.65 Arial,sans-serif;white-space:pre-wrap;color:#1c2937">'
                .$safe.'</div><p><a href="'.$safeLink.'">Responder diretamente ao cliente</a></p>';
            finance_mailer_smtp_send('contato@cotativa.com',$subject,$html,$summary);
            $db->prepare("UPDATE prospector_inbound_messages SET
                forward_state='sent',forwarded_at=NOW(),forward_error=NULL,
                forward_next_attempt_at=NULL WHERE id=? AND forward_state='sending'")->execute([$id]);
            adm_log('PROSPECTOR_INBOUND_FORWARDED',['id'=>$id,'mailbox'=>$original['mailbox'],'lead_id'=>$row['lead_id']]);
            $sent++;
        }catch(Throwable $e){
            $st=$db->prepare("SELECT forward_attempts FROM prospector_inbound_messages WHERE id=?");
            $st->execute([$id]);
            $attempts=(int)$st->fetchColumn();
            $minutes=min(360,$attempts*30);
            $db->prepare("UPDATE prospector_inbound_messages SET
                forward_state='failed',forward_error=?,
                forward_next_attempt_at=DATE_ADD(NOW(),INTERVAL ".$minutes." MINUTE)
                WHERE id=? AND forward_state='sending'")
                ->execute([mb_substr($e->getMessage(),0,500),$id]);
            adm_log('PROSPECTOR_INBOUND_FORWARD_ERROR',['id'=>$id,'error'=>$e->getMessage()]);
            $failed++;
        }
    }
    return ['ran'=>true,'sent'=>$sent,'failed'=>$failed];
}
