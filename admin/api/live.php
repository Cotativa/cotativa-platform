<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
adm_require_auth();

require dirname(__DIR__).'/app/ai_router.php';
require dirname(__DIR__).'/app/seo_engine.php';
require dirname(__DIR__).'/app/operations.php';
require dirname(__DIR__).'/app/executions.php';
require dirname(__DIR__).'/app/live_ops.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$mode=(string)($_GET['mode']??'summary');

try{
    if($mode==='matrix'){
        $limit=max(20,min(200,(int)($_GET['limit']??80)));
        echo json_encode([
            'ok'=>true,
            'server_time'=>adm_now(),
            'events'=>adm_live_ops_matrix_events($limit)
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($mode==='executions'){
        $hours=adm_execution_period_hours((int)($_GET['period']??24));
        $limit=max(10,min(50,(int)($_GET['limit']??20)));
        echo json_encode([
            'ok'=>true,
            'executions'=>adm_execution_live_snapshot($hours,$limit)
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    echo json_encode([
        'ok'=>true,
        'summary'=>adm_live_ops_summary()
    ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){
    http_response_code(500);
    adm_log('LIVE_OPS_API_ERROR',['mode'=>$mode,'error'=>$e->getMessage()]);
    echo json_encode(['ok'=>false,'message'=>'Não foi possível atualizar o painel ao vivo.'],JSON_UNESCAPED_UNICODE);
}
