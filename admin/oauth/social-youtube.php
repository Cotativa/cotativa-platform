<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit('Cotativa Admin não instalado.');}
require dirname(__DIR__).'/app/migrations.php';adm_run_migrations();
require dirname(__DIR__).'/app/search_console.php';
require dirname(__DIR__).'/app/google_business.php';
require dirname(__DIR__).'/app/social_media.php';
require dirname(__DIR__).'/app/social_youtube.php';

adm_require_auth();

try{
    if(!empty($_GET['error']))throw new RuntimeException('YouTube OAuth: '.(string)($_GET['error_description']??$_GET['error']));
    $wid=adm_social_youtube_oauth_callback((string)($_GET['code']??''),(string)($_GET['state']??''));
    adm_audit('social_youtube_connected','social_workspace',(string)$wid);
    adm_flash('success','YouTube conectado ao workspace.');
    header('Location: '.adm_social_page_url($wid).'#youtube-channel');
}catch(Throwable $e){
    adm_log('SOCIAL_YOUTUBE_OAUTH_ERROR',['error'=>$e->getMessage()]);
    adm_flash('error',$e->getMessage());
    header('Location: '.adm_url('social-media'));
}
exit;
