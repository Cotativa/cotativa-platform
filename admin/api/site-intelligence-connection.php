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

function si_connection_json(int $status,array $payload): never
{
    http_response_code($status);
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

try{
    if((string)($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
        si_connection_json(405,['ok'=>false,'message'=>'Método não permitido.']);
    }

    $raw=file_get_contents('php://input');
    $data=json_decode((string)$raw,true);
    if(!is_array($data)) si_connection_json(400,['ok'=>false,'message'=>'Payload inválido.']);

    $csrf=(string)($data['csrf']??'');
    if($csrf===''||empty($_SESSION['admin_csrf'])||!hash_equals((string)$_SESSION['admin_csrf'],$csrf)){
        si_connection_json(419,['ok'=>false,'message'=>'Sessão expirada. Recarregue o Site Intelligence.']);
    }

    $action=(string)($data['action']??'');
    if($action==='connect'){
        $host=strtolower(trim((string)($data['host']??'')));
        $baseUrl=trim((string)($data['base_url']??''));
        $username=trim((string)($data['username']??''));
        $password=trim((string)($data['application_password']??''));
        $authorized=!empty($data['authorized']);
        $connection=adm_site_intelligence_connection_save_wordpress($host,$baseUrl,$username,$password,$authorized);
        si_connection_json(200,[
            'ok'=>true,
            'message'=>'WordPress autorizado e validado em modo somente leitura.',
            'connection'=>$connection,
        ]);
    }

    $connectionId=max(0,(int)($data['connection_id']??0));
    if($connectionId<=0) si_connection_json(400,['ok'=>false,'message'=>'Conexão inválida.']);

    if($action==='test'){
        $connection=adm_site_intelligence_connection_test($connectionId);
        si_connection_json(200,[
            'ok'=>true,
            'message'=>'Conexão WordPress validada novamente.',
            'connection'=>$connection,
        ]);
    }

    if($action==='inventory'){
        $scanId=max(0,(int)($data['scan_id']??0));
        $scan=$scanId>0?adm_site_intelligence_scan_row($scanId):null;
        if($scanId>0&&!$scan) si_connection_json(404,['ok'=>false,'message'=>'Diagnóstico não encontrado para cruzar o inventário.']);
        $connection=adm_site_intelligence_connection_inventory($connectionId,$scan ?: null);
        si_connection_json(200,[
            'ok'=>true,
            'message'=>'Leitura interna concluída em modo somente leitura. Nenhuma alteração foi enviada ao WordPress.',
            'connection'=>$connection,
        ]);
    }

    if($action==='revoke'){
        $connection=adm_site_intelligence_connection_revoke($connectionId);
        si_connection_json(200,[
            'ok'=>true,
            'message'=>'Autorização revogada e credencial removida.',
            'connection'=>$connection,
        ]);
    }

    si_connection_json(400,['ok'=>false,'message'=>'Ação inválida.']);
}catch(RuntimeException $e){
    si_connection_json(400,['ok'=>false,'message'=>$e->getMessage()]);
}catch(Throwable $e){
    adm_log('SITE_INTELLIGENCE_CONNECTION_API_ERROR',['error'=>$e->getMessage()]);
    si_connection_json(500,['ok'=>false,'message'=>'Não foi possível atualizar a conexão autorizada agora.']);
}
