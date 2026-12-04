<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require dirname(__DIR__).'/app/migrations.php'; adm_run_migrations();
require dirname(__DIR__).'/app/search_console.php';
require dirname(__DIR__).'/app/google_business.php';
require dirname(__DIR__).'/app/analytics.php';
adm_require_auth();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function analytics_popup_json(int $status,array $payload): never
{
    http_response_code($status);
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

try{
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
        analytics_popup_json(405,['ok'=>false,'message'=>'Método não permitido.']);
    }
    if(strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH']??''))!=='xmlhttprequest'){
        analytics_popup_json(403,['ok'=>false,'message'=>'Requisição OAuth inválida.']);
    }

    $expectedOrigin=adm_analytics_popup_origin();
    $origin=rtrim((string)($_SERVER['HTTP_ORIGIN']??''),'/');
    if($origin==='' || !hash_equals($expectedOrigin,$origin)){
        analytics_popup_json(403,['ok'=>false,'message'=>'Origem da autorização inválida.']);
    }

    $raw=file_get_contents('php://input');
    $data=json_decode((string)$raw,true);
    if(!is_array($data)){
        analytics_popup_json(400,['ok'=>false,'message'=>'Payload OAuth inválido.']);
    }

    $csrf=(string)($data['csrf']??'');
    if($csrf==='' || empty($_SESSION['admin_csrf']) || !hash_equals((string)$_SESSION['admin_csrf'],$csrf)){
        analytics_popup_json(419,['ok'=>false,'message'=>'Sessão expirada. Recarregue a página e tente novamente.']);
    }

    $code=(string)($data['code']??'');
    $result=adm_analytics_popup_exchange($code,$origin);

    analytics_popup_json(200,[
        'ok'=>true,
        'properties'=>(int)($result['properties']??0),
        'redirect'=>adm_url('analytics'),
    ]);
}catch(Throwable $e){
    adm_log('ANALYTICS_POPUP_OAUTH_ERROR',['error'=>$e->getMessage()]);
    analytics_popup_json(500,['ok'=>false,'message'=>$e->getMessage()]);
}
