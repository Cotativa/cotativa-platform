<?php

declare(strict_types=1);

/**
 * Offline regression for GitHub source selection.
 * No HTTP, token storage, production files, SQL or deployment.
 */
require dirname(__DIR__).'/admin/app/deploy_center.php';

function expect_public_deploy(bool $condition,string $message): void
{
    if(!$condition)throw new RuntimeException('DEPLOY_PUBLIC_SOURCE: '.$message);
}

$public=['repo'=>'Cotativa/cotativa-platform','token'=>'PRIVATE_TOKEN_MUST_NEVER_LEAVE_SERVER'];
expect_public_deploy(adm_deploy_source_auth_token($public)==='',
    'Public source must never forward an existing private token');

$publicCase=['repo'=>'cotativa/COTATIVA-PLATFORM','token'=>''];
expect_public_deploy(adm_deploy_source_auth_token($publicCase)==='',
    'Public allowlist may be matched case insensitively');

$private=['repo'=>'Cotativa/cotativa-admin','token'=>'SYNTHETIC_READ_ONLY_TOKEN'];
expect_public_deploy(adm_deploy_source_auth_token($private)==='SYNTHETIC_READ_ONLY_TOKEN',
    'Existing private source must still authenticate');

foreach([
    ['repo'=>'Cotativa/cotativa-admin','token'=>''],
    ['repo'=>'other/private-project','token'=>''],
    ['repo'=>'Cotativa/cotativa-platform/extra','token'=>''],
    ['repo'=>'','token'=>''],
] as $cfg){
    $blocked=false;
    try{adm_deploy_source_auth_token($cfg);}
    catch(RuntimeException){$blocked=true;}
    expect_public_deploy($blocked,'Unknown/private/invalid origin must never be anonymously trusted');
}

echo "DEPLOY_PUBLIC_SOURCE_SMOKE_OK\n";
