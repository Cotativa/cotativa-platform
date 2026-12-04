<?php

declare(strict_types=1);

/**
 * Authenticated, CSRF-protected 2-step Titan bounce import.
 * Preview never changes the database; apply requires an explicit second click.
 */
require dirname(__DIR__).'/app/core.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function adm_titan_import_reply(int $status,array $payload): never
{
    http_response_code($status);
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if(!adm_installed())adm_titan_import_reply(503,['ok'=>false,'message'=>'Painel não instalado.']);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){
    adm_titan_import_reply(405,['ok'=>false,'message'=>'Use POST.']);
}
$user=adm_user();
if(!$user)adm_titan_import_reply(401,['ok'=>false,'message'=>'Sessão expirada.']);
if(!in_array(strtolower((string)($user['role']??'')),['administrator','admin','superadmin','owner'],true)){
    adm_titan_import_reply(403,['ok'=>false,'message'=>'Somente administradores podem importar o relatório.']);
}
$token=(string)($_POST['csrf']??'');
if($token===''||empty($_SESSION['admin_csrf'])
    ||!hash_equals((string)$_SESSION['admin_csrf'],$token)){
    adm_titan_import_reply(419,['ok'=>false,'message'=>'CSRF inválido. Recarregue a página.']);
}
if((int)($_SERVER['CONTENT_LENGTH']??0)>1150000){
    adm_titan_import_reply(413,['ok'=>false,'message'=>'Arquivo excede 1 MB.']);
}
require dirname(__DIR__).'/app/migrations.php';
require dirname(__DIR__).'/app/prospector_email_verification.php';
require dirname(__DIR__).'/app/prospector_agents/guardian.php';
require dirname(__DIR__).'/app/prospector_titan_bounce_import.php';

try{
    $action=(string)($_POST['mode']??'');
    if($action==='preview'){
        $file=$_FILES['report']??null;
        if(!is_array($file)||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){
            throw new InvalidArgumentException('Escolha o CSV original fornecido pela Titan.');
        }
        $name=(string)($file['name']??'');
        $temp=(string)($file['tmp_name']??'');
        if(!preg_match('/\.csv$/i',$name)||!is_uploaded_file($temp)){
            throw new InvalidArgumentException('Envie apenas um arquivo .csv válido.');
        }
        $parsed=adm_prospector_titan_bounce_parse($temp);
        $summary=adm_prospector_titan_bounce_preview($parsed);
        $ticket=bin2hex(random_bytes(20));
        $_SESSION['cotativa_titan_bounce_preview']=[
            'token'=>$ticket,'created_at'=>time(),'parsed'=>$parsed
        ];
        adm_titan_import_reply(200,[
            'ok'=>true,'mode'=>'preview','summary'=>$summary,'preview_token'=>$ticket,
            'recipients'=>adm_prospector_titan_bounce_selection_rows($parsed),
            'message'=>'Prévia concluída. Marque todos e bloqueie o lote inteiro de uma vez. Nenhum contato foi bloqueado ainda.'
        ]);
    }
    if($action==='apply'){
        $pending=$_SESSION['cotativa_titan_bounce_preview']??null;
        $provided=(string)($_POST['preview_token']??'');
        if(!is_array($pending)||$provided===''||!hash_equals((string)$pending['token'],$provided)
            ||time()-(int)$pending['created_at']>900){
            throw new InvalidArgumentException('Prévia expirada. Selecione o CSV novamente.');
        }
        if((string)($_POST['confirm']??'')!=='1'){
            throw new InvalidArgumentException('Confirme os bloqueios antes de aplicar.');
        }
        $parsed=(array)$pending['parsed'];
        if((string)($_POST['selection_mode']??'')==='explicit'){
            $selected=$_POST['selected_keys']??null;
            if(!is_array($selected)){
                throw new InvalidArgumentException('Nenhum destinatário selecionado. Use Selecionar todos.');
            }
            $parsed=adm_prospector_titan_bounce_select($parsed,$selected);
        }
        $result=adm_prospector_titan_bounce_apply($parsed);
        unset($_SESSION['cotativa_titan_bounce_preview']);
        adm_titan_import_reply(200,[
            'ok'=>true,'mode'=>'apply','summary'=>$result,
            'message'=>'Bloqueio em lote concluído: '.(int)$result['unique'].' endereço(s) selecionado(s), '
                .(int)$result['new_suppressions'].' novos bloqueios, '
                .(int)$result['already_suppressed'].' já protegidos. Nenhuma mensagem foi enviada.'
        ]);
    }
    throw new InvalidArgumentException('Ação inválida.');
}catch(Throwable $e){
    adm_log('TITAN_BOUNCE_IMPORT_ERROR',['type'=>get_class($e),
        'error'=>mb_substr($e->getMessage(),0,250)]);
    adm_titan_import_reply($e instanceof InvalidArgumentException?422:400,[
        'ok'=>false,'message'=>$e->getMessage()
    ]);
}
