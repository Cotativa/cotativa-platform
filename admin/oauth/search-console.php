<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/core.php';
if (!adm_installed()) { header('Location: /admin/install/'); exit; }
require dirname(__DIR__) . '/app/migrations.php'; adm_run_migrations();
require dirname(__DIR__) . '/app/search_console.php';
adm_require_auth();

try {
    if (!empty($_GET['error'])) throw new RuntimeException('Google OAuth: '.(string)$_GET['error']);
    adm_sc_oauth_callback((string)($_GET['code']??''),(string)($_GET['state']??''));
    adm_audit('search_console_connected','integration','search_console');
    adm_flash('success','Search Console conectado com sucesso.');
} catch (Throwable $e) {
    adm_log('SEARCH_CONSOLE_OAUTH_ERROR',['error'=>$e->getMessage()]);
    adm_flash('error',$e->getMessage());
}
header('Location: '.adm_url('search-console')); exit;
