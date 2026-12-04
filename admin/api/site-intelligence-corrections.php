<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
adm_require_auth();

require dirname(__DIR__).'/app/migrations.php';
adm_run_migrations();
require dirname(__DIR__).'/app/deploy_center.php';
require dirname(__DIR__).'/app/gemini.php';
require dirname(__DIR__).'/app/site_intelligence.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function si_correction_json(int $status,array $payload): never
{
    http_response_code($status);
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

try{
    if((string)($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
        si_correction_json(405,['ok'=>false,'message'=>'Método não permitido.']);
    }

    $raw=file_get_contents('php://input');
    $data=json_decode((string)$raw,true);
    if(!is_array($data)) si_correction_json(400,['ok'=>false,'message'=>'Payload inválido.']);

    $csrf=(string)($data['csrf']??'');
    if($csrf===''||empty($_SESSION['admin_csrf'])||!hash_equals((string)$_SESSION['admin_csrf'],$csrf)){
        si_correction_json(419,['ok'=>false,'message'=>'Sessão expirada. Recarregue o Site Intelligence.']);
    }

    $correctionId=max(0,(int)($data['correction_id']??0));
    $toState=(string)($data['to_state']??'');
    if($correctionId<=0||$toState==='') si_correction_json(400,['ok'=>false,'message'=>'Correção ou estado inválido.']);

    $correction=adm_site_intelligence_correction_transition($correctionId,$toState);
    si_correction_json(200,[
        'ok'=>true,
        'message'=>'Estado atualizado para '.(string)($correction['state_meta']['label']??$correction['state']??'').'.',
        'correction'=>[
            'id'=>(int)($correction['id']??0),
            'state'=>(string)($correction['state']??''),
            'state_label'=>(string)($correction['state_meta']['label']??''),
            'verification_status'=>(string)($correction['verification_status']??''),
            'verification_note'=>(string)($correction['verification_note']??''),
        ],
    ]);
}catch(RuntimeException $e){
    si_correction_json(400,['ok'=>false,'message'=>$e->getMessage()]);
}catch(Throwable $e){
    adm_log('SITE_INTELLIGENCE_CORRECTION_API_ERROR',['error'=>$e->getMessage()]);
    si_correction_json(500,['ok'=>false,'message'=>'Não foi possível atualizar a correção agora.']);
}
