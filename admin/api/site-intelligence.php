<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require dirname(__DIR__).'/app/migrations.php';
adm_run_migrations();
require dirname(__DIR__).'/app/operations.php';
require dirname(__DIR__).'/app/deploy_center.php';
require dirname(__DIR__).'/app/site_intelligence.php';

adm_require_auth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try{
    $scanId=max(0,(int)($_GET['scan']??0));
    if($scanId<=0) throw new RuntimeException('Scan inválido.');

    // A leitura também aproveita para sincronizar um scan remoto quando necessário.
    $scan=adm_site_intelligence_scan_row($scanId);
    if(!$scan) throw new RuntimeException('Scan não encontrado.');
    if((string)($scan['provider']??'')==='cotativa_local' && (string)$scan['status']==='running'){
        $updated=strtotime((string)($scan['updated_at']??''))?:0;
        if($updated===0 || time()-$updated>=6){
            adm_site_intelligence_local_watchdog($scanId);
        }
    }elseif(in_array((string)$scan['status'],['remote_queued','running'],true)){
        adm_site_intelligence_poll_remote(1,$scanId);
    }

    echo json_encode([
        'ok'=>true,
        'scan'=>adm_site_intelligence_status_payload($scanId)
    ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){
    http_response_code(400);
    echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
