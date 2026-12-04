<?php
declare(strict_types=1);

/**
 * Finance Lab read-only IMAP inbox. This is intentionally independent from
 * Prospector/marketing mailboxes and never mutates IMAP flags or sends mail.
 */
function finance_mailbox_config(): array
{
    $integration=adm_integration('finance_imap');
    $saved=is_array($integration['config']??null)?$integration['config']:[];
    return array_merge([
        'host'=>'imap.titan.email','port'=>993,'username'=>'',
    ],$saved,[
        'enabled'=>!empty($integration['enabled']),
        'password_configured'=>trim((string)($integration['secret']??''))!=='',
        'secret'=>(string)($integration['secret']??''),
        'last_test_ok_at'=>(string)adm_setting('finance_imap_last_test_ok_at',''),
    ]);
}

function finance_mailbox_public_config(): array
{
    $cfg=finance_mailbox_config();
    unset($cfg['secret']);
    return $cfg;
}

function finance_mailbox_save_config(array $input): void
{
    $host=strtolower(trim((string)($input['imap_host']??'')));
    $port=(int)($input['imap_port']??993);
    $username=strtolower(trim((string)($input['imap_username']??'')));
    $password=(string)($input['imap_password']??'');
    $enabled=isset($input['imap_enabled'])&&(string)$input['imap_enabled']==='1';
    if($host===''||strlen($host)>190||!preg_match('/^[a-z0-9.-]+$/D',$host) ||
       filter_var($host,FILTER_VALIDATE_IP)){
        throw new RuntimeException('Informe um nome de servidor IMAP válido.');
    }
    if($port<1||$port>65535)throw new RuntimeException('Informe uma porta IMAP válida.');
    if(!filter_var($username,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Informe o e-mail da caixa IMAP.');
    $old=finance_mailbox_config();
    if($enabled&&trim($password)===''&&!$old['password_configured']){
        throw new RuntimeException('Cadastre a senha da caixa IMAP antes de ativar.');
    }
    $changed=$host!==(string)$old['host']||$port!==(int)$old['port']||
        $username!==(string)$old['username']||$password!=='';
    adm_save_integration('finance_imap','IMAP Financeiro',$enabled,[
        'host'=>$host,'port'=>$port,'username'=>$username
    ],$password!==''?$password:null);
    if($changed)adm_set_setting('finance_imap_last_test_ok_at','');
    adm_audit('finance_imap_config_updated','integration','finance_imap',[
        'enabled'=>$enabled,'host'=>$host,'port'=>$port,'username'=>$username
    ]);
}

/** Enforce TLS peer/hostname verification; do not use the IMAP extension. */
function finance_mailbox_connect(array $cfg)
{
    if(empty($cfg['enabled'])||empty($cfg['password_configured'])){
        throw new RuntimeException('Configure e ative o IMAP financeiro para visualizar recebidos.');
    }
    $host=(string)$cfg['host'];
    $ctx=stream_context_create(['ssl'=>[
        'verify_peer'=>true,'verify_peer_name'=>true,
        'allow_self_signed'=>false,'peer_name'=>$host,'SNI_enabled'=>true,
    ]]);
    $errno=0;$errstr='';
    $socket=@stream_socket_client('ssl://'.$host.':'.(int)$cfg['port'],
        $errno,$errstr,12,STREAM_CLIENT_CONNECT,$ctx);
    if($socket===false)throw new RuntimeException('Não foi possível conectar ao IMAP. Verifique servidor, porta e TLS.');
    stream_set_timeout($socket,12);
    try{
        $greeting=fgets($socket,4096);
        if(!is_string($greeting)||stripos($greeting,'* OK')!==0){
            throw new RuntimeException('O servidor IMAP não apresentou saudação válida.');
        }
        finance_mailbox_command($socket,'M001','LOGIN '.
            finance_mailer_imap_quote((string)$cfg['username']).' '.
            finance_mailer_imap_quote((string)$cfg['secret']),20000);
        finance_mailbox_command($socket,'M002','EXAMINE "INBOX"',20000);
        return $socket;
    }catch(Throwable $e){
        fclose($socket);
        throw $e;
    }
}

/**
 * Reads exact IMAP literals, bounded by max bytes. BODY.PEEK and EXAMINE
 * guarantee that a visual inspection never marks messages as read.
 */
function finance_mailbox_command($socket,string $tag,string $command,int $maxBytes=180000): array
{
    if(fwrite($socket,$tag.' '.$command."\r\n")===false)throw new RuntimeException('Falha ao consultar o IMAP.');
    $lines=[];$literals=[];$total=0;$ok=false;
    for($i=0;$i<12000&&!feof($socket);$i++){
        $line=fgets($socket,8192);
        if(!is_string($line))break;
        $total+=strlen($line);
        if($total>$maxBytes)throw new RuntimeException('Resposta IMAP excedeu o limite de leitura segura.');
        $lines[]=$line;
        if(preg_match('/\{([0-9]+)\}\r?\n$/',$line,$match)){
            $size=(int)$match[1];
            if($size>$maxBytes-$total)throw new RuntimeException('E-mail maior que o limite de leitura segura.');
            $data='';
            while(strlen($data)<$size){
                $block=fread($socket,min(8192,$size-strlen($data)));
                if(!is_string($block)||$block==='')throw new RuntimeException('Conexão interrompida durante leitura IMAP.');
                $data.=$block;
            }
            $total+=$size;
            $literals[]=$data;
        }
        if(str_starts_with($line,$tag.' ')){
            $ok=(bool)preg_match('/^'.preg_quote($tag,'/').'\s+OK\b/i',$line);
            break;
        }
    }
    if(!$ok)throw new RuntimeException('Consulta IMAP não concluída. Revise as credenciais e permissões da caixa.');
    return ['lines'=>$lines,'literals'=>$literals];
}

function finance_mailbox_disconnect($socket): void
{
    try{finance_mailbox_command($socket,'M999','LOGOUT',10000);}catch(Throwable){}
    if(is_resource($socket))fclose($socket);
}

function finance_mailbox_test_connection(): void
{
    $socket=finance_mailbox_connect(finance_mailbox_config());
    finance_mailbox_disconnect($socket);
    adm_set_setting('finance_imap_last_test_ok_at',adm_now());
    adm_audit('finance_imap_connection_tested','integration','finance_imap');
}

function finance_mailbox_decode_header(string $value): string
{
    $value=trim(preg_replace("/\r?\n[ \t]+/"," ",$value)??$value);
    if(function_exists('iconv_mime_decode')){
        $decoded=@iconv_mime_decode($value,ICONV_MIME_DECODE_CONTINUE_ON_ERROR,'UTF-8');
        if(is_string($decoded))return $decoded;
    }
    return $value;
}

function finance_mailbox_headers(string $raw): array
{
    $unfold=preg_replace("/\r?\n[ \t]+/"," ",$raw)??$raw;
    $fields=[];
    foreach(preg_split("/\r?\n/",$unfold)?:[] as $line){
        if(preg_match('/^([A-Za-z0-9-]+):[ \t]*(.*)$/',$line,$m)){
            $key=strtolower($m[1]);
            if(in_array($key,['from','to','subject','date','content-type','content-transfer-encoding'],true))
                $fields[$key]=finance_mailbox_decode_header($m[2]);
        }
    }
    return $fields;
}

/** Recent inbound messages only; no database writes and no automatic sync. */
function finance_mailbox_inbox(int $max=20,int $page=1): array
{
    $socket=finance_mailbox_connect(finance_mailbox_config());
    try{
        $search=finance_mailbox_command($socket,'M003','UID SEARCH ALL',1500000);
        $ids=[];
        foreach($search['lines'] as $line){
            if(preg_match('/^\* SEARCH(.*)$/i',$line,$m)){
                foreach(preg_split('/\s+/',trim($m[1]))?:[] as $candidate){
                    if(ctype_digit($candidate)&&((int)$candidate)>0)$ids[]=(int)$candidate;
                }
            }
        }
        rsort($ids,SORT_NUMERIC);
        $ids=array_values(array_unique($ids));
        $max=max(1,min(30,$max));
        $total=count($ids);
        $pages=max(1,(int)ceil($total/$max));
        $page=max(1,min($pages,$page));
        $ids=array_slice($ids,($page-1)*$max,$max);
        $rows=[];
        foreach($ids as $index=>$uid){
            $response=finance_mailbox_command($socket,'H'.str_pad((string)$index,3,'0',STR_PAD_LEFT),
                'UID FETCH '.$uid.' (BODY.PEEK[HEADER.FIELDS (FROM TO SUBJECT DATE)])',32000);
            $header=finance_mailbox_headers((string)($response['literals'][0]??''));
            $rows[]=['uid'=>$uid,'from'=>$header['from']??'(remetente desconhecido)',
                'subject'=>$header['subject']??'(sem assunto)','date'=>$header['date']??'',
                'to'=>$header['to']??''];
        }
        return ['rows'=>$rows,'total'=>$total,'page'=>$page,'pages'=>$pages];
    }finally{finance_mailbox_disconnect($socket);}
}

function finance_mailbox_decode_body(string $raw,array $headers): string
{
    $body=preg_split("/\r?\n\r?\n/",$raw,2)[1]??'';
    $partHeaders=$headers;
    $type=strtolower((string)($headers['content-type']??''));
    if(str_contains($type,'multipart/')){
        $plain='/(?:^|\r?\n)(Content-Type:\s*text\/plain\b.*?)\r?\n\r?\n(.*?)(?=\r?\n--|\z)/is';
        $html='/(?:^|\r?\n)(Content-Type:\s*text\/html\b.*?)\r?\n\r?\n(.*?)(?=\r?\n--|\z)/is';
        if(preg_match($plain,$body,$m) || preg_match($html,$body,$m)){
            $partHeaders=finance_mailbox_headers($m[2]);
            $body=$m[3];
            $type=strtolower((string)($partHeaders['content-type']??'text/plain'));
        }else{
            return 'Mensagem multipartes. Consulte o webmail original para visualizar o conteúdo completo e os anexos.';
        }
    }
    $encoding=strtolower((string)($partHeaders['content-transfer-encoding']??''));
    if(str_contains($encoding,'base64')){
        $decoded=base64_decode(preg_replace('/\s+/','',$body)??$body,true);
        if($decoded!==false)$body=$decoded;
    }elseif(str_contains($encoding,'quoted-printable')){
        $body=quoted_printable_decode($body);
    }
    if(str_contains($type,'text/html'))$body=strip_tags($body);
    if(preg_match('/charset\s*=\s*"?([A-Za-z0-9_-]+)/i',$type,$match) && function_exists('mb_convert_encoding')){
        $charset=strtoupper($match[1]);
        if($charset!=='UTF-8'){
            try{$body=mb_convert_encoding($body,'UTF-8',$charset);}catch(Throwable){}
        }
    }
    return mb_substr(trim(html_entity_decode($body,ENT_QUOTES|ENT_HTML5,'UTF-8')),0,50000);
}

function finance_mailbox_message(int $uid): array
{
    if($uid<=0)throw new RuntimeException('Mensagem inválida.');
    $socket=finance_mailbox_connect(finance_mailbox_config());
    try{
        $result=finance_mailbox_command($socket,'M004','UID FETCH '.$uid.' (BODY.PEEK[]<0.98304>)',130000);
        $raw=(string)($result['literals'][0]??'');
        if($raw==='')throw new RuntimeException('Mensagem não encontrada na caixa de entrada.');
        $headers=finance_mailbox_headers(preg_split("/\r?\n\r?\n/",$raw,2)[0]??'');
        return ['uid'=>$uid,'subject'=>$headers['subject']??'(sem assunto)',
            'from'=>$headers['from']??'','to'=>$headers['to']??'',
            'date'=>$headers['date']??'',
            'body'=>finance_mailbox_decode_body($raw,$headers),
            'truncated'=>strlen($raw)>=98304];
    }finally{finance_mailbox_disconnect($socket);}
}
