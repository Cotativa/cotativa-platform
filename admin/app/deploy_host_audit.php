<?php

declare(strict_types=1);

/**
 * Authenticated Admin's read-only compatibility report.
 *
 * The caller must enforce admin auth + POST + CSRF before using this function.
 * It deliberately receives the public-upgrade preflight result as an argument
 * so fixtures never touch database, sessions, network or the hosting account.
 *
 * It reads a maximum of 2 MiB of index.php and 256 KiB of .htaccess, never
 * executes either file, and returns ONLY booleans, sizes and file hashes.
 *
 * The report is NOT a deploy authorization or proof of host route parity.
 */
function adm_deploy_host_audit_report(string $root, array $upgradePreflight): array
{
    $root=rtrim($root,'/');
    $read=static function(string $path,int $maxBytes): ?string {
        if(is_link($path) || !is_file($path) || !is_readable($path))return null;
        $size=@filesize($path);
        if(!is_int($size) || $size<1 || $size>$maxBytes)return null;
        $bytes=@file_get_contents($path);
        return is_string($bytes) && strlen($bytes)===$size ? $bytes : null;
    };

    $issues=[];
    $router=['state'=>'unavailable','php_parse'=>'not-tested',
        'sha256'=>null,'size_bytes'=>null,'indicators'=>[]];
    $source=$read($root.'/index.php',2*1024*1024);
    if($source===null){
        $issues[]='root_index_unavailable';
    }else{
        $router['state']='present';
        $router['sha256']=hash('sha256',$source);
        $router['size_bytes']=strlen($source);
        try{
            token_get_all($source,TOKEN_PARSE);
            $router['php_parse']='ok';
        }catch(ParseError){
            $router['php_parse']='invalid';
            $issues[]='root_index_php_parse_invalid';
        }
        $router['indicators']=[
            'bootstrap_reference'=>str_contains($source,'bootstrap.php'),
            'request_uri_reference'=>str_contains($source,'REQUEST_URI')
                || str_contains($source,'current_path('),
            'request_method_reference'=>str_contains($source,'REQUEST_METHOD'),
            'contact_handler_reference'=>str_contains($source,'send_contact_email('),
            'csrf_reference'=>str_contains($source,'csrf_valid('),
            'template_reference'=>str_contains($source,'templates/')
                || str_contains($source,'render('),
        ];
    }

    $apache=['state'=>'unavailable','sha256'=>null,'size_bytes'=>null,
        'indicators'=>[]];
    $rewrite=$read($root.'/.htaccess',256*1024);
    if($rewrite===null){
        $issues[]='root_htaccess_unavailable';
    }else{
        $apache['state']='present';
        $apache['sha256']=hash('sha256',$rewrite);
        $apache['size_bytes']=strlen($rewrite);
        $apache['indicators']=[
            'rewrite_engine_on'=>(bool)preg_match('/^\s*RewriteEngine\s+On\b/im',$rewrite),
            'rewrite_rule_present'=>(bool)preg_match('/^\s*RewriteRule\s+/im',$rewrite),
            'front_controller_named'=>(bool)preg_match(
                '/^\s*(?:RewriteRule|DirectoryIndex)\b[^\r\n]*\bindex\.php\b/im',$rewrite
            ),
            'storage_protection_signal'=>str_contains($rewrite,'storage/'),
            'app_protection_signal'=>str_contains($rewrite,'app/'),
            'config_protection_signal'=>str_contains($rewrite,'config/'),
        ];
    }

    // The preflight is a separate, SELECT-only check performed by the
    // authenticated caller. Never return its database row or config values.
    $missing=[];
    foreach((array)($upgradePreflight['missing']??[]) as $item){
        if(is_string($item) && preg_match('/^[a-z0-9:._\/-]{1,90}$/D',$item)){
            $missing[]=$item;
        }
    }
    $localOk=($upgradePreflight['ok']??false)===true;
    if(!$localOk)$issues[]='public_upgrade_preflight_incomplete';

    return [
        'schema'=>1,
        'probe'=>'cotativa-hostgator-admin-readiness',
        'mode'=>'authenticated-read-only',
        'source_exported'=>false,
        'host_route_parity_verified'=>false,
        'smtp_delivery_verified'=>false,
        'staging_rollback_verified'=>false,
        'production_deploy_authorized'=>false,
        'local_checks_ok'=>$localOk && count($issues)===0,
        'php_web'=>[
            'version'=>PHP_VERSION,
            'sapi'=>PHP_SAPI,
            'zip'=>class_exists(ZipArchive::class),
            'curl'=>function_exists('curl_init'),
            'pdo_mysql'=>extension_loaded('pdo_mysql'),
        ],
        'root_controller'=>$router,
        'apache_rewrite'=>$apache,
        'public_upgrade'=>[
            'local_preflight_ok'=>$localOk,
            'missing'=>$missing,
        ],
        'issues'=>array_values(array_unique($issues)),
        'next_action'=>'Auditar roteador e regras reais em ambiente privado e homologar com backup/rollback antes de autorizar o One-Click publico.',
    ];
}
