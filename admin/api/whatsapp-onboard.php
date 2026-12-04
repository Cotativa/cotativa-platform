<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require dirname(__DIR__).'/app/whatsapp.php';
adm_require_auth();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try{
    if(strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET'))!=='POST'){
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(['ok'=>false,'message'=>'Método não permitido.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    $raw=(string)file_get_contents('php://input');
    $input=json_decode($raw,true);
    if(!is_array($input)) throw new RuntimeException('Payload JSON inválido.');

    $_POST['csrf']=(string)($input['csrf']??'');
    adm_csrf_check();

    $code=trim((string)($input['code']??''));
    $wabaId=trim((string)($input['waba_id']??''));
    $phoneId=trim((string)($input['phone_number_id']??''));

    $result=adm_whatsapp_complete_embedded_signup($code,$wabaId,$phoneId);
    http_response_code(200);
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){
    $message=$e->getMessage();
    adm_log('WHATSAPP_EMBEDDED_SIGNUP_ERROR',['error'=>$message]);
    http_response_code(400);
    echo json_encode(['ok'=>false,'message'=>$message],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
