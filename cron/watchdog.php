<?php

declare(strict_types=1);

define('COTATIVA_SKIP_SESSION',true);
require dirname(__DIR__).'/admin/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require dirname(__DIR__).'/admin/app/operations.php';
require dirname(__DIR__).'/admin/app/worker_watchdog.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','POST'],true)){
    http_response_code(405);
    echo json_encode(['ok'=>false,'status'=>'method_not_allowed'],JSON_UNESCAPED_UNICODE);
    exit;
}

$source=trim((string)($_GET['source']??$_POST['source']??'public'));
$source=preg_replace('/[^a-zA-Z0-9_.:-]+/','',mb_substr($source,0,40))?:'public';

try{
    $r=adm_worker_watchdog_tick($source);
    echo json_encode([
        'ok'=>true,
        'status'=>(string)($r['status']??'ok'),
        'woke'=>(bool)($r['woke']??false),
    ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){
    adm_log('WORKER_WATCHDOG_ENDPOINT_ERROR',['error'=>$e->getMessage()]);
    http_response_code(200);
    echo json_encode(['ok'=>false,'status'=>'watchdog_error'],JSON_UNESCAPED_UNICODE);
}
