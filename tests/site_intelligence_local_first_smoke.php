<?php

declare(strict_types=1);

// Pure config/availability test; does not connect to MySQL or the live website.
// Execute: php tests/site_intelligence_local_first_smoke.php

$siSettings=[];

function adm_setting(string $key, mixed $default=null): mixed
{
    global $siSettings;
    return array_key_exists($key,$siSettings) ? $siSettings[$key] : $default;
}

function adm_deploy_config(): array
{
    return [
        'enabled'=>true,
        'repo'=>'Cotativa/cotativa-admin',
        'branch'=>'main',
        'token'=>'smoke-test-placeholder-not-an-actual-secret',
    ];
}

require_once dirname(__DIR__).'/admin/app/site_intelligence.php';
// site_intelligence.php itself require_once's the local engine.

function si_assert(bool $ok,string $message): void
{
    if(!$ok) throw new RuntimeException('Site Intelligence smoke falhou: '.$message);
}

$config=adm_site_intelligence_config();
si_assert($config['execution_mode']==='local','Local deve ser o modo padrão.');
si_assert($config['repo']==='Cotativa/cotativa-admin','Deve preservar o repo configurado.');
$capability=adm_site_intelligence_capability();
si_assert($capability['remote_ready']===false,'O modo local não deve alocar runners privados.');
si_assert($capability['execution_mode']==='local','A UI deve identificar o modo local.');

$siSettings['site_intelligence_execution_mode']='invalid-value';
si_assert(adm_site_intelligence_config()['execution_mode']==='local','Valores inválidos devem cair em modo seguro.');

$siSettings['site_intelligence_execution_mode']='hybrid';
si_assert(adm_site_intelligence_config()['execution_mode']==='hybrid','É possível reativar o modo híbrido.');
$hybrid=adm_site_intelligence_capability();
si_assert($hybrid['execution_mode']==='hybrid','A UI deve identificar o modo híbrido.');

$siSettings['site_intelligence_execution_mode']='local';
$siSettings['site_intelligence_local_fallback_enabled']=false;
si_assert(adm_site_intelligence_local_available()===false,'Fallback local desativado não pode ser anunciado como disponível.');

echo "Site Intelligence local-first smoke OK\n";
