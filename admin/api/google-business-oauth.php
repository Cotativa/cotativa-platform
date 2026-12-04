<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require dirname(__DIR__).'/app/migrations.php'; adm_run_migrations();
require dirname(__DIR__).'/app/google_business.php';
adm_require_auth();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function gbp_popup_json(int $status,array $payload): never
{
    http_response_code($status);
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

try{
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST') gbp_popup_json(405,['ok'=>false,'message'=>'Método não permitido.']);
    if(strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH']??''))!=='xmlhttprequest'){
        gbp_popup_json(403,['ok'=>false,'message'=>'Requisição OAuth inválida.']);
    }

    $expectedOrigin=adm_gbp_popup_origin();
    $origin=rtrim((string)($_SERVER['HTTP_ORIGIN']??''),'/');
    if($origin==='' || !hash_equals($expectedOrigin,$origin)){
        gbp_popup_json(403,['ok'=>false,'message'=>'Origem da autorização inválida.']);
    }

    $raw=file_get_contents('php://input');
    $data=json_decode((string)$raw,true);
    if(!is_array($data)) gbp_popup_json(400,['ok'=>false,'message'=>'Payload OAuth inválido.']);

    $csrf=(string)($data['csrf']??'');
    if($csrf==='' || empty($_SESSION['admin_csrf']) || !hash_equals((string)$_SESSION['admin_csrf'],$csrf)){
        gbp_popup_json(419,['ok'=>false,'message'=>'Sessão expirada. Recarregue a página e tente novamente.']);
    }

    $companyId=(int)($data['company_id']??0);
    $code=(string)($data['code']??'');
    adm_gbp_oauth_popup_exchange($companyId,$code,$origin);

    adm_audit('gbp_connected_popup','google_business',(string)$companyId,['flow'=>'gis_popup']);
    gbp_popup_json(200,[
        'ok'=>true,
        'redirect'=>adm_url('google-business',['company'=>$companyId]),
    ]);
}catch(Throwable $e){
    adm_log('GBP_POPUP_OAUTH_ERROR',['error'=>$e->getMessage()]);
    gbp_popup_json(500,['ok'=>false,'message'=>$e->getMessage()]);
}
