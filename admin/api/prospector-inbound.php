<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
adm_require_auth();

require dirname(__DIR__).'/app/prospector_agents/email.php';
require dirname(__DIR__).'/app/prospector_agents/responses.php';

header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT);
$part=(string)($_GET['part']??'');

if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok'=>false,'message'=>'Método não permitido.'],JSON_UNESCAPED_UNICODE);
    exit;
}

try{
    if(!$id || $id<1) throw new RuntimeException('Mensagem inválida.');
    if($part!==''){
        $file=adm_prospector_inbound_attachment((int)$id,$part);
        $filename=(string)$file['filename'];
        $fallback=preg_replace('/[^A-Za-z0-9_.-]+/','_',iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$filename)?:'anexo');
        $fallback=substr((string)$fallback,0,100);
        if($fallback==='' || $fallback==='.' || $fallback==='..') $fallback='anexo';
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($filename));
        header('Content-Length: '.strlen((string)$file['data']));
        echo $file['data'];
        exit;
    }
    $detail=adm_prospector_inbound_detail((int)$id);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok'=>true,'message'=>$detail],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $e){
    adm_log('PROSPECTOR_INBOUND_DETAIL_ERROR',['id'=>(int)$id,'error'=>mb_substr($e->getMessage(),0,250)]);
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
}
