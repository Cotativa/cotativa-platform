<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(404);exit;}
require dirname(__DIR__).'/app/migrations.php';
adm_run_migrations();
require dirname(__DIR__).'/app/radar_video.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$slug=trim((string)($_GET['slug']??''));
$requestId=trim((string)($_GET['request']??''));
$exp=(int)($_GET['exp']??0);
$sig=strtolower(trim((string)($_GET['sig']??'')));

if(!adm_radar_video_source_verify($slug,$requestId,$exp,$sig)){
    http_response_code(403);
    echo json_encode(['ok'=>false,'message'=>'Assinatura inválida ou expirada.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

try{
    echo json_encode(
        adm_radar_video_source_payload($slug,$requestId),
        JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE
    );
}catch(Throwable $e){
    http_response_code(404);
    echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
