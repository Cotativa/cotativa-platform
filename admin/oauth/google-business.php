<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/core.php';
if (!adm_installed()) { header('Location: /admin/install/'); exit; }
require dirname(__DIR__) . '/app/migrations.php'; adm_run_migrations();
require dirname(__DIR__) . '/app/google_business.php';
adm_require_auth();

$companyId=0;
try {
    if (!empty($_GET['error'])) throw new RuntimeException('Google OAuth: '.(string)$_GET['error']);
    $companyId=adm_gbp_oauth_callback((string)($_GET['code']??''),(string)($_GET['state']??''));
    adm_audit('gbp_connected','google_business',(string)$companyId);
    adm_flash('success','Google Business conectado. A conexão está pronta e a sincronização inicial foi processada; use Sincronizar agora para validar os dados quando quiser.');
} catch (Throwable $e) {
    adm_log('GBP_OAUTH_ERROR',['company_id'=>$companyId,'error'=>$e->getMessage()]);
    adm_flash('error',$e->getMessage());
}
header('Location: '.adm_url('google-business',$companyId>0?['company'=>$companyId]:[])); exit;
