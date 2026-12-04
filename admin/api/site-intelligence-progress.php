<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require dirname(__DIR__).'/app/site_intelligence.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function si_progress_json(int $status,array $payload): never
{
    http_response_code($status);
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

try{
    if((string)($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
        si_progress_json(405,['ok'=>false,'message'=>'Método não permitido.']);
    }

    $length=(int)($_SERVER['CONTENT_LENGTH']??0);
    if($length>524288) si_progress_json(413,['ok'=>false,'message'=>'Payload de telemetria excedeu o limite.']);

    $raw=file_get_contents('php://input');
    if(!is_string($raw)||$raw==='') si_progress_json(400,['ok'=>false,'message'=>'Payload vazio.']);
    $data=json_decode($raw,true);
    if(!is_array($data)) si_progress_json(400,['ok'=>false,'message'=>'Payload inválido.']);

    $scanId=max(0,(int)($data['scan_id']??0));
    $requestId=trim((string)($data['request_id']??''));
    $token=trim((string)($data['token']??''));
    $events=is_array($data['events']??null)?$data['events']:[];

    if($scanId<=0||$requestId===''||$token===''||!$events){
        si_progress_json(400,['ok'=>false,'message'=>'Telemetria incompleta.']);
    }
    if(!adm_site_intelligence_progress_token_valid($scanId,$requestId,$token)){
        adm_log('SITE_INTELLIGENCE_TELEMETRY_REJECTED',['scan_id'=>$scanId,'request_id'=>mb_substr($requestId,0,80)]);
        si_progress_json(403,['ok'=>false,'message'=>'Assinatura inválida.']);
    }

    $result=adm_site_intelligence_ingest_events($scanId,$requestId,array_slice($events,0,100));
    si_progress_json(200,[
        'ok'=>true,
        'inserted'=>(int)($result['inserted']??0),
    ]);
}catch(RuntimeException $e){
    si_progress_json(400,['ok'=>false,'message'=>$e->getMessage()]);
}catch(Throwable $e){
    adm_log('SITE_INTELLIGENCE_TELEMETRY_API_ERROR',['error'=>$e->getMessage()]);
    si_progress_json(500,['ok'=>false,'message'=>'Falha ao registrar telemetria.']);
}
