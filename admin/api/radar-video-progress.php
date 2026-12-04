<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
adm_require_auth();

require dirname(__DIR__).'/app/migrations.php';
adm_run_migrations();
require dirname(__DIR__).'/app/deploy_center.php';
require dirname(__DIR__).'/app/social_media.php';
require dirname(__DIR__).'/app/social_media_library.php';
require dirname(__DIR__).'/app/radar_social.php';
require dirname(__DIR__).'/app/radar_video.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

try{
    // Enquanto a tela do Radar estiver aberta, cada consulta de progresso também
    // tenta importar o artifact pronto. O cron continua como fallback quando o
    // administrador sair da página; não existe mais etapa manual de sincronização.
    if((bool)adm_setting('radar_video_auto_import',true) && function_exists('adm_radar_video_github_poll_pending')){
        try{ adm_radar_video_github_poll_pending(1); }catch(Throwable $e){
            adm_log('RADAR_VIDEO_AUTO_IMPORT_PROGRESS_ERROR',['error'=>$e->getMessage()]);
        }
    }
    $progress=adm_radar_video_remote_progress();
    echo json_encode([
        'ok'=>true,
        'server_time'=>adm_now(),
        'progress'=>$progress,
    ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){
    http_response_code(500);
    adm_log('RADAR_VIDEO_PROGRESS_API_ERROR',['error'=>$e->getMessage()]);
    echo json_encode([
        'ok'=>false,
        'message'=>'Não foi possível atualizar o andamento da Video Factory.',
    ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
