<?php

declare(strict_types=1);

/**
 * Cotativa / HostGator: CLI-only, read-only installation compatibility report.
 *
 * Offline (default): file presence, PHP capabilities and directory permission
 * indicators. Does NOT load config, query MySQL, access SMTP or write files.
 *
 * Optional --network-sha=<40-hex-commit> performs ONE public codeload download
 * into the system temporary directory, validates archive structure, deletes it.
 * Never reads private credentials or writes inside the Cotativa application.
 *
 * Usage (on the already-installed host):
 *   php scripts/hostgator_readiness.php
 *   php scripts/hostgator_readiness.php --network-sha=<public-commit-sha>
 *
 * This script is intentionally excluded from Deploy Center's install allowlist.
 * It must be copied manually to scripts/ in the target instance.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/** No absolute paths, file contents or secrets appear in these results. */
function cotativa_qa_host_report(string $root, ?array $caps = null): array
{
    $root = rtrim($root, DIRECTORY_SEPARATOR);
    $caps ??= [
        'php_version_id' => PHP_VERSION_ID,
        'zip' => class_exists(ZipArchive::class),
        'curl' => function_exists('curl_init'),
        'pdo_mysql' => extension_loaded('pdo_mysql'),
        'mbstring' => extension_loaded('mbstring'),
        'openssl' => extension_loaded('openssl'),
        'json' => extension_loaded('json'),
        'curl_ssl' => function_exists('curl_version')
            && ((int)(curl_version()['features'] ?? 0) & (defined('CURL_VERSION_SSL') ? CURL_VERSION_SSL : 0)) !== 0,
        'temp_writable' => is_dir(sys_get_temp_dir()) && is_writable(sys_get_temp_dir()),
    ];
    $checks=[];
    $blocked=[];
    $warnings=[];
    $add=static function(string $id, bool $passed, bool $essential, string $detail='')use(&$checks,&$blocked,&$warnings):void {
        $checks[$id]=['status'=>$passed?'ok':($essential?'blocked':'warning')];
        if($detail!=='')$checks[$id]['detail']=$detail;
        if(!$passed){
            if($essential)$blocked[]=$id;
            else $warnings[]=$id;
        }
    };

    $add('php:>=8.3',(int)($caps['php_version_id']??0)>=80300,true);
    foreach(['zip','curl','pdo_mysql','mbstring','openssl','json','curl_ssl','temp_writable'] as $cap) {
        $add('php:'.$cap,(bool)($caps[$cap]??false),
            !in_array($cap,['temp_writable'],true));
    }

    foreach([
        'config/app.php',
        'config/database.php',
        'storage/install.lock',
        'index.php',
        'admin/index.php',
        'admin/app/deploy_center.php',
    ] as $path) {
        $abs=$root.'/'.$path;
        $add('installed:'.$path,is_file($abs) && !is_link($abs) && is_readable($abs),true);
    }

    // Existing contact-mail adapter reads a local override when present,
    // but the public source can safely fall back to the site email from DB.
    $mailOverride=$root.'/config/mail.php';
    $checks['optional:config/mail.php']=[
        'status'=>(is_file($mailOverride) && is_readable($mailOverride))?'present':'optional-absent',
    ];

    // No mkdir, touch, chmod or write: examine the nearest existing ancestor.
    // symlinks in the target path are denied to avoid following arbitrary roots.
    foreach(['storage/deploy/staging','storage/deploy/backups','storage/logs'] as $part) {
        $segments=explode('/',$part);
        $probe=$root;
        $unsafe=false;
        foreach($segments as $segment) {
            $probe.='/'.$segment;
            if(is_link($probe)){$unsafe=true;break;}
        }
        $ancestor=$root.'/'.$part;
        while($ancestor!==$root && !is_dir($ancestor)){
            $ancestor=dirname($ancestor);
        }
        $canCreate=!$unsafe && is_dir($ancestor) && is_writable($ancestor)
            && !is_link($ancestor);
        $add('writable:'.$part,$canCreate,true);
    }

    // The site may read content from SQL instead of these runtime files.
    // Missing files are informational until content_source is verified in Admin.
    $contentFiles=[
        'data/services.php','data/articles.php','data/cases.php',
        'data/segments.json','data/categories.json',
    ];
    $present=0;
    foreach($contentFiles as $file) {
        if(is_file($root.'/'.$file) && is_readable($root.'/'.$file) && !is_link($root.'/'.$file))$present++;
    }
    $checks['content:fallback_files']=[
        'status'=>'not-tested',
        'detail'=>$present.'/5 local fallback files found; SQL content is not queried',
    ];
    $checks['database:select_1']=['status'=>'not-tested'];
    $checks['network:codeload']=['status'=>'not-tested'];
    $checks['runtime:web_php_sapi']=['status'=>'not-tested','detail'=>'CLI may differ from web PHP'];
    $checks['disk:hosting_quota']=['status'=>'not-tested','detail'=>'OS free space does not prove cPanel quota'];

    return [
        'schema'=>1,
        'probe'=>'cotativa-hostgator-readiness',
        'mode'=>'read-only-cli',
        'local_checks_passed'=>count($blocked)===0,
        'host_homologated'=>false,
        'blocking'=>$blocked,
        'warnings'=>$warnings,
        'checks'=>$checks,
    ];
}

/**
 * Opt-in outbound HTTPS test. Uses only /tmp and never extracts ZIP contents.
 * Error details deliberately use generic categories, not raw runtime messages.
 */
function cotativa_qa_host_public_network(string $sha): array
{
    if(!preg_match('/\A[a-f0-9]{40}\z/D',$sha)){
        return ['status'=>'blocked','reason'=>'invalid_commit_sha'];
    }
    if(!class_exists(ZipArchive::class) || !function_exists('curl_init')){
        return ['status'=>'blocked','reason'=>'missing_php_extensions'];
    }
    $file=@tempnam(sys_get_temp_dir(),'ctv-qa-');
    if(!is_string($file))return ['status'=>'blocked','reason'=>'temporary_directory_unavailable'];
    $handle=null;$ch=null;$zip=null;
    $limit=64*1024*1024;
    try {
        $handle=@fopen($file,'wb');
        if($handle===false)throw new RuntimeException('temp');
        $ch=curl_init('https://codeload.github.com/Cotativa/cotativa-platform/zip/'.$sha);
        if(!$ch)throw new RuntimeException('curl');
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>false,
            CURLOPT_FILE=>$handle,
            CURLOPT_FOLLOWLOCATION=>true,
            CURLOPT_MAXREDIRS=>2,
            CURLOPT_CONNECTTIMEOUT=>15,
            CURLOPT_TIMEOUT=>150,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_USERAGENT=>'Cotativa-Hostgator-Readiness/1.0',
            CURLOPT_NOPROGRESS=>false,
            CURLOPT_XFERINFOFUNCTION=>static function($h,$total,$current,$u,$ul)use($limit):int{
                return $current>$limit ? 1 : 0;
            },
        ]);
        if(curl_exec($ch)!==true || (int)curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200){
            throw new RuntimeException('transport');
        }
        fflush($handle);
        fclose($handle);$handle=null;
        $size=@filesize($file);
        if(!is_int($size) || $size<1024 || $size>$limit){
            throw new RuntimeException('size');
        }
        $zip=new ZipArchive();
        if($zip->open($file)!==true)throw new RuntimeException('zip');
        $prefix='cotativa-platform-'.$sha.'/';
        // The root naming differs across GitHub archive endpoints. Match the
        // same pinned SHA prefix rule enforced by the Deploy Center.
        $first=$zip->numFiles>0?$zip->getNameIndex(0):false;
        if(!is_string($first)
           || !preg_match('#\A(cotativa-platform-([a-f0-9]{7,40})/)(?:.*)\z#iD',$first,$m)
           || !str_starts_with($sha,strtolower($m[2]))){
            throw new RuntimeException('archive_identity');
        }
        $prefix=$m[1];
        foreach(['admin/app/deploy_center.php','admin/app/deploy_public_archive.php'] as $path){
            $entry=$zip->statName($prefix.$path);
            if(!is_array($entry) || (int)($entry['size']??0)<50){
                throw new RuntimeException('archive_structure');
            }
        }
        return [
            'status'=>'ok','transport'=>'public-github-codeload',
            'zip_bytes'=>$size,'files_checked'=>2,'download_count'=>1,
            'production_changed'=>false,
        ];
    }catch(Throwable $error){
        // Never expose remote/proxy, file-system or cURL internal errors.
        return ['status'=>'blocked','reason'=>'archive_transport_or_integrity_failed'];
    }finally{
        if($zip instanceof ZipArchive)$zip->close();
        if(is_resource($handle))fclose($handle);
        if($ch!==null)curl_close($ch);
        @unlink($file);
    }
}

function cotativa_qa_host_main(array $args): int
{
    $networkSha=null;
    foreach($args as $arg){
        if($arg==='--help'){
            echo "Read-only: php scripts/hostgator_readiness.php [--network-sha=40hex]\n";
            return 0;
        }
        if(str_starts_with($arg,'--network-sha=')){
            if($networkSha!==null){fwrite(STDERR,"DUPLICATE_NETWORK_FLAG\n");return 2;}
            $networkSha=substr($arg,14);
        }else{
            fwrite(STDERR,"UNRECOGNIZED_ARGUMENT\n");
            return 2;
        }
    }
    $root=dirname(__DIR__);
    $report=cotativa_qa_host_report($root);
    if($networkSha!==null){
        $report['network']=cotativa_qa_host_public_network($networkSha);
        $report['checks']['network:codeload']=[
            'status'=>$report['network']['status'],
        ];
    }
    $json=json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    echo ($json===false?'{"status":"serialization_error"}':$json)."\n";
    $ready=$report['local_checks_passed']
        && ($networkSha===null || ($report['network']['status']??'blocked')==='ok');
    return $ready ? 0 : 1;
}

if(realpath((string)($_SERVER['SCRIPT_FILENAME']??''))===__FILE__){
    exit(cotativa_qa_host_main(array_slice($argv,1)));
}
