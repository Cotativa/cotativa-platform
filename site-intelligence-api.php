<?php

declare(strict_types=1);

define('COTATIVA_SKIP_SESSION',true);
require __DIR__.'/app/bootstrap.php';
require __DIR__.'/admin/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require __DIR__.'/admin/app/migrations.php';
adm_run_migrations();
require __DIR__.'/admin/app/operations.php';
require __DIR__.'/admin/app/deploy_center.php';
require __DIR__.'/admin/app/ai_router.php';
require __DIR__.'/admin/app/gemini.php';
require __DIR__.'/admin/app/site_intelligence.php';
require __DIR__.'/app/site_intelligence_offer.php';
require __DIR__.'/app/site_intelligence_public.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow, noarchive');

function cot_si_api_body(): array
{
    $type=strtolower((string)($_SERVER['CONTENT_TYPE']??''));
    if(str_contains($type,'application/json')){
        $raw=(string)file_get_contents('php://input');
        $json=json_decode($raw,true);
        return is_array($json)?$json:[];
    }
    return $_POST;
}

try{
    $action=trim((string)($_GET['action']??$_POST['action']??'status'));

    if($action==='start'){
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST') throw new RuntimeException('Método inválido.');
        $body=cot_si_api_body();
        $target=trim((string)($body['url']??''));
        $honeypot=(string)($body['company_site']??'');
        $r=cot_si_public_start($target,$honeypot);
        echo json_encode(['ok'=>true]+$r,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='proposal'){
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST') throw new RuntimeException('Método inválido.');
        cot_si_public_origin_guard();
        $body=cot_si_api_body();
        $token=trim((string)($body['token']??''));
        if($token==='')throw new RuntimeException('Token ausente.');
        echo json_encode(cot_si_public_proposal($token),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='capture'){
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST') throw new RuntimeException('Método inválido.');
        $body=cot_si_api_body();
        $token=trim((string)($body['token']??''));
        if($token==='') throw new RuntimeException('Token do diagnóstico ausente.');
        $r=cot_si_public_capture($token,$body);
        echo json_encode($r,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    $token=trim((string)($_GET['token']??''));
    if($token==='') throw new RuntimeException('Token do diagnóstico ausente.');
    echo json_encode(cot_si_public_status($token,false),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){
    $code=(int)$e->getCode();
    if($code<400||$code>599)$code=400;
    http_response_code($code);
    echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
