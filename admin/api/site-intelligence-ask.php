<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
adm_require_auth();

require dirname(__DIR__).'/app/migrations.php';
adm_run_migrations();
require dirname(__DIR__).'/app/ai_router.php';
require dirname(__DIR__).'/app/gemini.php';
require dirname(__DIR__).'/app/deploy_center.php';
require dirname(__DIR__).'/app/site_intelligence.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function si_ask_json(int $status,array $payload): never
{
    http_response_code($status);
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

try{
    if((string)($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
        si_ask_json(405,['ok'=>false,'message'=>'Método não permitido.']);
    }

    $raw=file_get_contents('php://input');
    $data=json_decode((string)$raw,true);
    if(!is_array($data)) si_ask_json(400,['ok'=>false,'message'=>'Payload inválido.']);

    $csrf=(string)($data['csrf']??'');
    if($csrf===''||empty($_SESSION['admin_csrf'])||!hash_equals((string)$_SESSION['admin_csrf'],$csrf)){
        si_ask_json(419,['ok'=>false,'message'=>'Sessão expirada. Recarregue o Site Intelligence.']);
    }

    $scanId=max(0,(int)($data['scan_id']??0));
    $question=(string)($data['question']??'');
    $result=adm_site_intelligence_ask($scanId,$question);

    si_ask_json(200,[
        'ok'=>true,
        'answer'=>(string)($result['answer']??''),
        'confidence'=>(string)($result['confidence']??''),
        'evidence_note'=>(string)($result['evidence_note']??''),
        'follow_up_suggestions'=>(array)($result['follow_up_suggestions']??[]),
        'source'=>(string)($result['source']??''),
        'status'=>(string)($result['status']??''),
        'model'=>(string)($result['model']??''),
        'id'=>(int)($result['id']??0),
    ]);
}catch(RuntimeException $e){
    si_ask_json(400,['ok'=>false,'message'=>$e->getMessage()]);
}catch(Throwable $e){
    adm_log('SITE_INTELLIGENCE_ASK_API_ERROR',['error'=>$e->getMessage()]);
    si_ask_json(500,['ok'=>false,'message'=>'Não foi possível responder agora. Tente novamente.']);
}
