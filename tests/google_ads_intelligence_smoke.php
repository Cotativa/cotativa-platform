<?php

declare(strict_types=1);

require dirname(__DIR__) . '/admin/app/google_ads_intelligence.php';

// Stubs for exercising the feature gate without loading a production DB/session.
function adm_user(): ?array { return ['id' => 1, 'role' => 'admin']; }
function adm_setting(string $key, mixed $default = null): mixed { return $default; }

function check(bool $valid, string $message): void
{
    if (!$valid) throw new RuntimeException($message);
}

check(ADM_ADS_API_VERSION === 'v26', 'Versão da API inesperada');
check(adm_ads_redirect_uri() === 'https://cotativa.com/admin/oauth/google-ads.php', 'Callback não está fixado à Cotativa');
check(!adm_ads_pilot_enabled(), 'Piloto deveria iniciar desativado');
$blockedByFlag = false;
try {
    adm_ads_http('POST', 'customers/1234567890/googleAds:searchStream',
        ['query' => 'SELECT customer.id FROM customer']);
} catch (RuntimeException $e) {
    $blockedByFlag = str_contains($e->getMessage(), 'desativado');
}
check($blockedByFlag, 'Feature flag desligado não bloqueou consulta real');
check(adm_ads_days(7) === 7, 'Período de 7 dias não aceito');
check(adm_ads_days(30) === 30, 'Período de 30 dias não aceito');
check(adm_ads_days(999) === 30, 'Período não autorizado não bloqueado');
check(adm_ads_customer_id('123-456-7890') === '1234567890', 'Normalização de customer ID inválida');
$invalid = false;
try {
    adm_ads_customer_id('../../1234567890');
} catch (InvalidArgumentException) {
    $invalid = true;
}
check($invalid, 'Customer ID malicioso aceito');
$invalid = false;
try {
    adm_ads_customer_id('123456789');
} catch (InvalidArgumentException) {
    $invalid = true;
}
check($invalid, 'Customer ID de 9 dígitos aceito');

check(adm_ads_pilot_matches('123-456-7890', '1234567890'), 'Conta piloto legítima foi bloqueada');
check(!adm_ads_pilot_matches('1234567891', '1234567890'), 'Conta de outro cliente foi liberada');
check(!adm_ads_pilot_matches('1234567890', ''), 'Conta piloto vazia foi aceita');

// O P0 nunca permite endpoints de mutação nem descoberta ampla de outras contas.
foreach ([
    ['GET', 'customers:listAccessibleCustomers'],
    ['POST', 'customers/1234567890/campaigns:mutate'],
    ['GET', 'customers/1234567890/googleAds:searchStream'],
] as [$method, $endpoint]) {
    $rejected = false;
    try {
        adm_ads_http($method, $endpoint);
    } catch (RuntimeException $e) {
        $rejected = str_contains($e->getMessage(), 'modo leitura');
    }
    check($rejected, 'Operação não autorizada: ' . $method . ' ' . $endpoint);
}

echo "Google Ads P0 helpers: OK\n";
