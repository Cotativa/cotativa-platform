<?php

declare(strict_types=1);

/** Phase 16 fixture: no server credentials, SQL, SMTP, browser or deploy. */
require dirname(__DIR__) . '/admin/app/deploy_host_audit.php';

function cot_host_assert(bool $yes,string $message): void
{
    if(!$yes)throw new RuntimeException('DEPLOY_HOST_AUDIT_SMOKE: '.$message);
}

$root=sys_get_temp_dir().'/cotativa-host-audit-fixture-'.bin2hex(random_bytes(6));
if(!mkdir($root,0700,true))throw new RuntimeException('Fixture initialization failed');
$router=$root.'/index.php';
$rewrite=$root.'/.htaccess';
$secret='TEST_ONLY_PRIVATE_PHP_STRING_MUST_NOT_LEAK_IN_REPORT';
try{
    $missing=adm_deploy_host_audit_report($root,['ok'=>false,
        'missing'=>['index.php','config/app.php','config/database.php']]);
    cot_host_assert(!$missing['local_checks_ok']
        && in_array('root_index_unavailable',$missing['issues'],true)
        && in_array('root_htaccess_unavailable',$missing['issues'],true)
        && in_array('public_upgrade_preflight_incomplete',$missing['issues'],true),
        'Missing host files or preflight may not appear ready');
    cot_host_assert($missing['production_deploy_authorized']===false
        && $missing['source_exported']===false,
        'Source must be redacted and deploy must remain unauthorized');

    $php="<?php\n/* $secret */\nrequire __DIR__.'/app/bootstrap.php';\n"
        .'$path=$_SERVER["REQUEST_URI"]; $method=$_SERVER["REQUEST_METHOD"];'."\n"
        .'if (csrf_valid("")) send_contact_email([]);'."\n"
        .'require __DIR__."/templates/home.php";'."\n";
    $apache="DirectoryIndex index.php\nRewriteEngine On\n"
        ."RewriteRule ^storage/ - [F,L]\nRewriteRule ^app/ - [F,L]\n"
        ."RewriteRule ^(.*)$ index.php [L]\n# $secret\n";
    file_put_contents($router,$php);
    file_put_contents($rewrite,$apache);

    $ok=adm_deploy_host_audit_report($root,['ok'=>true,'missing'=>[]]);
    cot_host_assert($ok['local_checks_ok']
        && $ok['root_controller']['php_parse']==='ok'
        && $ok['root_controller']['sha256']===hash('sha256',$php)
        && $ok['apache_rewrite']['sha256']===hash('sha256',$apache)
        && $ok['apache_rewrite']['indicators']['rewrite_engine_on']===true,
        'Synthetic host assets should produce valid local-only report');
    cot_host_assert($ok['root_controller']['indicators']['csrf_reference']===true
        && $ok['root_controller']['indicators']['contact_handler_reference']===true,
        'Static signals must detect route and CSRF source references');
    cot_host_assert($ok['host_route_parity_verified']===false
        && $ok['staging_rollback_verified']===false
        && $ok['smtp_delivery_verified']===false
        && $ok['production_deploy_authorized']===false,
        'Passing the local fixture must never imply release authorization');

    $raw=json_encode($ok,JSON_UNESCAPED_SLASHES);
    cot_host_assert(is_string($raw)
        && !str_contains($raw,$secret)
        && !str_contains($raw,$root)
        && !str_contains($raw,"RewriteRule ^(.*)$ index.php")
        && !str_contains($raw,'config/database.php'),
        'Report must never export contents, paths or credentials');

    file_put_contents($router,'<?php function broken( { }');
    $broken=adm_deploy_host_audit_report($root,['ok'=>true,'missing'=>[]]);
    cot_host_assert(!$broken['local_checks_ok']
        && $broken['root_controller']['php_parse']==='invalid',
        'Invalid PHP controller must block local checks');

    @unlink($router);
    if(function_exists('symlink') && @symlink('/etc/passwd',$router)){
        $linked=adm_deploy_host_audit_report($root,['ok'=>true,'missing'=>[]]);
        cot_host_assert($linked['root_controller']['state']!=='present',
            'A symlink must never be dereferenced');
    }
    $api=(string)file_get_contents(dirname(__DIR__).'/admin/api/deploy.php');
    $ui=(string)file_get_contents(dirname(__DIR__).'/admin/app/deploy_center.php');
    $js=(string)file_get_contents(dirname(__DIR__).'/admin/assets/admin.js');
    cot_host_assert(str_contains($api,'adm_require_auth();')
        && str_contains($api,'adm_csrf_check();')
        && str_contains($api,"if(\$step==='host-readiness')")
        && str_contains($api,'adm_deploy_host_audit_report(')
        && str_contains($api,'COTATIVA_ROOT'),
        'New diagnostic API must remain authenticated, CSRF protected and host scoped');
    cot_host_assert(str_contains($ui,'data-deploy-host-audit')
        && str_contains($js,"postStep('host-readiness')")
        && str_contains($js,'textContent = JSON.stringify(report, null, 2)')
        && !str_contains($js,"innerHTML = JSON.stringify(report"),
        'Admin must expose a read-only action and render JSON as escaped text');
    // Before the initial public release this file was forbidden entirely.
    // After publication a manifest is allowed ONLY as a separate, immutable,
    // source-pinned artifact. The publication-safety CI separately verifies
    // every blob SHA, SHA-256, media rights/exclusions and manifest equality.
    $manifestFile=dirname(__DIR__).'/deploy/release.json';
    if(is_file($manifestFile)){
        $manifest=json_decode((string)file_get_contents($manifestFile),true);
        $valid=is_array($manifest)
            && ($manifest['schema']??null)===1
            && ($manifest['product']??null)==='cotativa-admin'
            && preg_match('/^[0-9]+[.][0-9]+[.][0-9]+$/D',(string)($manifest['version']??''))===1
            && preg_match('/^[a-f0-9]{40}$/D',(string)($manifest['source_ref']??''))===1
            && is_array($manifest['files']??null)
            && count($manifest['files'])>0;
        cot_host_assert($valid,'Public manifest must have a pinned commit and valid schema');
        foreach($manifest['files'] as $file){
            $path=(string)($file['path']??'');
            cot_host_assert(!str_starts_with($path,'config/')
                && !str_starts_with($path,'storage/')
                && !str_starts_with($path,'assets/img/heroes/')
                && $path!=='.htaccess'
                && preg_match('/^[a-f0-9]{64}$/D',(string)($file['sha256']??''))===1,
                'Manifest must never include excluded images, secrets or unverifiable files');
        }
    }

    echo "DEPLOY_HOST_AUDIT_SMOKE_OK\n";
}finally{
    @unlink($router);
    @unlink($rewrite);
    @rmdir($root);
}
