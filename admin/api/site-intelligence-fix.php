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

function si_fix_json(int $status,array $payload): never
{
    http_response_code($status);
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

try{
    if((string)($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
        si_fix_json(405,['ok'=>false,'message'=>'Método não permitido.']);
    }

    $raw=file_get_contents('php://input');
    $data=json_decode((string)$raw,true);
    if(!is_array($data)) si_fix_json(400,['ok'=>false,'message'=>'Payload inválido.']);

    $csrf=(string)($data['csrf']??'');
    if($csrf===''||empty($_SESSION['admin_csrf'])||!hash_equals((string)$_SESSION['admin_csrf'],$csrf)){
        si_fix_json(419,['ok'=>false,'message'=>'Sessão expirada. Recarregue o Site Intelligence.']);
    }

    $correctionId=max(0,(int)($data['correction_id']??0));
    $force=!empty($data['force']);
    if($correctionId<=0) si_fix_json(400,['ok'=>false,'message'=>'Correção inválida.']);

    $result=adm_site_intelligence_fix_generate($correctionId,$force);
    $proposal=(array)($result['proposal']??[]);
    $row=(array)($result['proposal_row']??[]);

    si_fix_json(200,[
        'ok'=>true,
        'cached'=>(bool)($result['cached']??false),
        'message'=>!empty($result['cached'])
            ?'Proposta existente reaproveitada.'
            :'Proposta de correção gerada sem executar alterações.',
        'proposal'=>[
            'id'=>(int)($row['id']??0),
            'revision'=>(int)($row['revision_no']??1),
            'source'=>(string)($row['source']??$proposal['source']??'rules'),
            'model'=>(string)($row['model']??''),
            'risk'=>(string)($proposal['risk']??'medium'),
            'requires_approval'=>!empty($proposal['requires_approval']),
            'headline'=>(string)($proposal['headline']??''),
            'summary'=>(string)($proposal['summary']??''),
        ],
    ]);
}catch(RuntimeException $e){
    si_fix_json(400,['ok'=>false,'message'=>$e->getMessage()]);
}catch(Throwable $e){
    adm_log('SITE_INTELLIGENCE_FIX_API_ERROR',['error'=>$e->getMessage()]);
    si_fix_json(500,['ok'=>false,'message'=>'Não foi possível gerar a proposta de correção agora.']);
}
