<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/core.php';
if (!adm_installed()) { http_response_code(503); exit; }
require dirname(__DIR__) . '/app/migrations.php';
adm_run_migrations();
require dirname(__DIR__) . '/app/google_ads_intelligence.php';
adm_require_auth();
header('Cache-Control: no-store, private');

try {
    adm_ads_require_admin();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        throw new RuntimeException('Método OAuth inválido.');
    }
    if (!empty($_GET['error'])) {
        unset($_SESSION['google_ads_oauth_state']);
        throw new RuntimeException('O acesso ao Google Ads não foi autorizado.');
    }
    adm_ads_oauth_complete((string)($_GET['code'] ?? ''), (string)($_GET['state'] ?? ''));
    try {
        $accounts = adm_ads_discover();
        adm_flash('success', 'Google Ads conectado e ' . $accounts . ' conta(s) identificada(s).');
    } catch (Throwable $syncError) {
        adm_flash('success', 'Autorização concluída. Use Sincronizar contas após validar as permissões de API.');
        adm_log('GOOGLE_ADS_DISCOVERY_AFTER_OAUTH', ['reason' => get_class($syncError)]);
    }
} catch (Throwable $e) {
    adm_log('GOOGLE_ADS_OAUTH_ERROR', ['reason' => get_class($e)]);
    adm_flash('error', $e->getMessage());
}
header('Location: ' . adm_url('google-ads'), true, 303);
exit;
