<?php

declare(strict_types=1);

define('COTATIVA_SKIP_SESSION',true);
require dirname(__DIR__).'/admin/app/core.php';
require dirname(__DIR__).'/admin/app/whatsapp.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function cotativa_whatsapp_webhook_headers(): array
{
    $headers=[];
    if(function_exists('getallheaders')){
        $raw=getallheaders();
        if(is_array($raw)){
            foreach($raw as $key=>$value) $headers[strtolower((string)$key)]=(string)$value;
        }
    }
    foreach($_SERVER as $key=>$value){
        if(strpos((string)$key,'HTTP_')!==0) continue;
        $name=strtolower(str_replace('_','-',substr((string)$key,5)));
        if(!isset($headers[$name])) $headers[$name]=(string)$value;
    }
    return $headers;
}

try{
    if(!adm_installed()){
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok'=>false,'message'=>'Cotativa Admin não instalado.']);
        exit;
    }

    $method=strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET'));

    if($method==='GET'){
        $mode=(string)($_GET['hub_mode']??$_GET['hub.mode']??'');
        $token=(string)($_GET['hub_verify_token']??$_GET['hub.verify_token']??'');
        $challenge=(string)($_GET['hub_challenge']??$_GET['hub.challenge']??'');
        if($mode==='subscribe' && adm_whatsapp_verify_token_matches($token)){
            http_response_code(200);
            header('Content-Type: text/plain; charset=utf-8');
            echo $challenge;
            exit;
        }
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        adm_log('WHATSAPP_WEBHOOK_VERIFY_DENIED',['mode'=>$mode,'token_present'=>$token!=='']);
        echo json_encode(['ok'=>false,'message'=>'Verificação do webhook recusada.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($method!=='POST'){
        http_response_code(405);
        header('Allow: GET, POST');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok'=>false,'message'=>'Método não permitido.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    $rawBody=(string)file_get_contents('php://input');
    $headers=cotativa_whatsapp_webhook_headers();
    $signature=(string)($headers['x-hub-signature-256']??'');

    if(!adm_whatsapp_signature_valid($rawBody,$signature)){
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        adm_log('WHATSAPP_WEBHOOK_INVALID_SIGNATURE',['signature_present'=>$signature!=='','bytes'=>strlen($rawBody)]);
        echo json_encode(['ok'=>false,'message'=>'Assinatura inválida.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    $payload=json_decode($rawBody,true);
    if(!is_array($payload)) throw new RuntimeException('Payload JSON inválido.');

    $result=adm_whatsapp_handle_webhook($payload);
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    adm_log('WHATSAPP_WEBHOOK_ERROR',['error'=>$e->getMessage()]);
    echo json_encode(['ok'=>false,'message'=>'Falha ao processar webhook.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
