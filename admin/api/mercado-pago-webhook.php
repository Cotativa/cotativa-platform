<?php

declare(strict_types=1);

define('COTATIVA_SKIP_SESSION', true);
require dirname(__DIR__) . '/app/core.php';
require dirname(__DIR__) . '/app/finance_mercado_pago.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function cotativa_mp_webhook_headers(): array
{
    $headers=array();
    if(function_exists('getallheaders')){
        $raw=getallheaders();
        if(is_array($raw)){
            foreach($raw as $key=>$value){
                $headers[strtolower((string)$key)]=(string)$value;
            }
        }
    }
    foreach($_SERVER as $key=>$value){
        if(strpos((string)$key,'HTTP_')!==0) continue;
        $name=strtolower(str_replace('_','-',substr((string)$key,5)));
        if(!isset($headers[$name])) $headers[$name]=(string)$value;
    }
    return $headers;
}

function cotativa_mp_webhook_query(): array
{
    $query=$_GET;
    $raw=(string)($_SERVER['QUERY_STRING']??'');
    if($raw!==''){
        foreach(explode('&',$raw) as $part){
            if($part==='') continue;
            $pair=explode('=',$part,2);
            $key=urldecode((string)($pair[0]??''));
            $value=urldecode((string)($pair[1]??''));
            if($key==='data.id') $query['data.id']=$value;
        }
    }
    if(!isset($query['data.id']) && isset($query['data_id'])){
        $query['data.id']=(string)$query['data_id'];
    }
    return $query;
}

try{
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(array('ok'=>false,'message'=>'Metodo nao permitido.'),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    $rawBody=(string)file_get_contents('php://input');
    $result=finance_mp_webhook_handle(
        cotativa_mp_webhook_query(),
        cotativa_mp_webhook_headers(),
        $rawBody
    );

    http_response_code(200);
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){
    $message=$e->getMessage();
    $invalidSignature=stripos($message,'assinatura')!==false;
    http_response_code($invalidSignature?401:500);
    adm_log('FINANCE_MP_WEBHOOK_ERROR',array(
        'status'=>$invalidSignature?401:500,
        'error'=>$message
    ));
    echo json_encode(array(
        'ok'=>false,
        'message'=>$invalidSignature?'Webhook nao autorizado.':'Falha ao processar notificacao.'
    ),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
