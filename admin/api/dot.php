<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
adm_require_auth();

require dirname(__DIR__).'/app/migrations.php';
adm_run_migrations();
require dirname(__DIR__).'/app/ai_router.php';
require dirname(__DIR__).'/app/gemini.php';
require dirname(__DIR__).'/app/operations.php';
require dirname(__DIR__).'/app/executions.php';
require dirname(__DIR__).'/app/live_ops.php';
require dirname(__DIR__).'/app/dot_agent.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function dot_json(int $status,array $payload): never
{
    http_response_code($status);
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

try{
    $method=(string)($_SERVER['REQUEST_METHOD']??'GET');
    if($method==='GET'){
        dot_json(200,['ok'=>true,'snapshot'=>adm_dot_snapshot()]);
    }

    if($method!=='POST') dot_json(405,['ok'=>false,'message'=>'Método não permitido.']);

    $raw=file_get_contents('php://input');
    $data=json_decode((string)$raw,true);
    if(!is_array($data)) dot_json(400,['ok'=>false,'message'=>'Payload inválido.']);

    $csrf=(string)($data['csrf']??'');
    if($csrf==='' || empty($_SESSION['admin_csrf']) || !hash_equals((string)$_SESSION['admin_csrf'],$csrf)){
        dot_json(419,['ok'=>false,'message'=>'Sessão expirada. Recarregue o DOT Office.']);
    }

    $action=(string)($data['action']??'ask');

    if($action==='supervisor_action'){
        $result=adm_dot_supervisor_action(
            (string)($data['operation']??''),
            (int)($data['job_id']??0)
        );
        $result['snapshot']=adm_dot_snapshot();
        dot_json(!empty($result['ok'])?200:409,$result);
    }

    if($action!=='ask') dot_json(400,['ok'=>false,'message'=>'Ação do Dot não reconhecida.']);

    $result=adm_dot_ask((string)($data['message']??''));
    dot_json(!empty($result['ok'])?200:503,$result);
}catch(Throwable $e){
    adm_log('DOT_API_ERROR',['error'=>$e->getMessage()]);
    dot_json(500,['ok'=>false,'message'=>$e->getMessage()]);
}
