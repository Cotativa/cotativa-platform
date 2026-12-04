<?php

declare(strict_types=1);

/**
 * Read-only readiness gate for upgrading an EXISTING Cotativa installation
 * from the opt-in public source. Never prints credentials or stored content.
 * It is not an installer and must never create a database, config or seed.
 *
 * Pure fixture parameters are injected by the offline smoke test. Production
 * uses the established encrypted admin settings and a SELECT-only query.
 */
function adm_deploy_public_upgrade_readiness(
    array $cfg,
    string $root,
    ?bool $dbAvailable=null,
    ?string $contentSource=null,
    ?callable $databaseContentAvailable=null
): array {
    if(!adm_deploy_public_archive_mode($cfg)){
        return ['ok'=>true,'mode'=>'private-legacy','missing'=>[],'checked'=>[]];
    }
    $missing=[];
    $checked=[];
    foreach([
        // Untracked host-owned configuration and route entrypoints must survive the upgrade.
        'config/app.php',
        'config/database.php',
        'config/mail.php',
        'storage/install.lock',
        'index.php',
        'admin/index.php',
    ] as $file){
        $location=rtrim($root,'/').'/'.$file;
        $exists=is_file($location) && is_readable($location);
        $checked[$file]=$exists;
        if(!$exists)$missing[]=$file;
    }
    $zipOk=class_exists(ZipArchive::class);
    $curlOk=function_exists('curl_init');
    $checked['php:zip']=$zipOk;
    $checked['php:curl']=$curlOk;
    if(!$zipOk)$missing[]='php:zip';
    if(!$curlOk)$missing[]='php:curl';

    if($dbAvailable===null){
        try{$dbAvailable=(bool)adm_db()->query('SELECT 1')->fetchColumn();}
        catch(Throwable){$dbAvailable=false;}
    }
    $checked['database:readable']=$dbAvailable;
    if(!$dbAvailable)$missing[]='database:readable';

    $contentSource=$contentSource??(string)adm_setting('content_source','files');
    $checked['content_source:database']=$contentSource==='database';

    $fallback=[
        'services'=>'data/services.php',
        'articles'=>'data/articles.php',
        'case_studies'=>'data/cases.php',
        'segments'=>'data/segments.json',
        'categories'=>'data/categories.json',
    ];
    foreach($fallback as $table=>$path){
        $absolute=rtrim($root,'/').'/'.$path;
        $fileReady=is_file($absolute) && is_readable($absolute)
            && is_int(@filesize($absolute)) && @filesize($absolute)>0;
        $databaseReady=false;
        if(!$fileReady && $dbAvailable && $contentSource==='database'){
            if($databaseContentAvailable!==null){
                $databaseReady=(bool)$databaseContentAvailable($table);
            }else{
                // Table name is a hardcoded constant from the allowlist above.
                try{
                    $row=adm_db()->query('SELECT slug,payload_json FROM `'.$table.'` LIMIT 1')->fetch(PDO::FETCH_ASSOC);
                    $databaseReady=is_array($row)
                        && trim((string)($row['slug']??''))!==''
                        && is_array(json_decode((string)($row['payload_json']??''),true));
                }catch(Throwable){$databaseReady=false;}
            }
        }
        $checked['content:'.$table]=$fileReady||$databaseReady;
        if(!$fileReady&&!$databaseReady)$missing[]='content:'.$table;
    }
    return ['ok'=>count($missing)===0,'mode'=>'public-upgrade-only',
        'missing'=>$missing,'checked'=>$checked];
}

/** Called before any public-source staging or application; private unaffected. */
function adm_deploy_require_public_upgrade_ready(array $cfg): void
{
    if(!adm_deploy_public_archive_mode($cfg))return;
    $report=adm_deploy_public_upgrade_readiness($cfg,COTATIVA_ROOT);
    if(!$report['ok']){
        // Only safe requirement identifiers, never database contents/secrets.
        throw new RuntimeException('Atualização pública bloqueada: pré-requisitos locais ausentes ('
            .implode(', ',$report['missing']).'). Execute a homologação de upgrade primeiro.');
    }
}
