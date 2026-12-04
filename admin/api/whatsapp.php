<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require dirname(__DIR__).'/app/whatsapp.php';
adm_require_auth();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try{
    $conversationId=max(0,(int)($_GET['conversation']??0));
    $payload=[
        'ok'=>true,
        'server_time'=>date('c'),
        'health'=>adm_whatsapp_health(),
        'conversations'=>adm_whatsapp_recent_conversations(80),
    ];
    if($conversationId>0){
        $payload['conversation_id']=$conversationId;
        $payload['messages']=adm_whatsapp_messages($conversationId,200);
    }
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){
    http_response_code(400);
    adm_log('WHATSAPP_API_ERROR',['error'=>$e->getMessage()]);
    echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
