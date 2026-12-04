<?php

declare(strict_types=1);

/**
 * HostGator compatibility report: fake files only, no network/DB/SMTP.
 */
require dirname(__DIR__).'/scripts/hostgator_readiness.php';

function host_expect(bool $ok,string $msg):void
{
    if(!$ok)throw new RuntimeException('HOSTGATOR_READINESS_SMOKE: '.$msg);
}

$root=sys_get_temp_dir().'/cotativa-host-'.bin2hex(random_bytes(6));
if(!mkdir($root,0700,true))throw new RuntimeException('Cannot create fixture root');
$caps=[
    'php_version_id'=>80300,
    'zip'=>true,'curl'=>true,'pdo_mysql'=>true,'mbstring'=>true,
    'openssl'=>true,'json'=>true,'curl_ssl'=>true,'temp_writable'=>true,
];

$create=static function(string $relative,string $contents)use($root):void {
    $path=$root.'/'.$relative;
    if(!is_dir(dirname($path)) && !mkdir(dirname($path),0700,true)){
        throw new RuntimeException('Cannot create test fixture folder');
    }
    if(file_put_contents($path,$contents)===false)throw new RuntimeException('Cannot write fixture');
};
try{
    $empty=cotativa_qa_host_report($root,$caps);
    host_expect($empty['local_checks_passed']===false
        && in_array('installed:config/app.php',$empty['blocking'],true),
        'Unconfigured installation cannot be reported as ready');
    host_expect($empty['host_homologated']===false,
        'Offline tests must never declare hosting homologation');

    foreach([
        'config/app.php'=>"<?php return ['fake'=>'SENSITIVE_FIXTURE_STRING'];",
        'config/database.php'=>"<?php return ['password'=>'SENSITIVE_FIXTURE_STRING'];",
        'config/mail.php'=>"<?php return ['to'=>'SENSITIVE_FIXTURE_STRING'];",
        'storage/install.lock'=>'fake-install',
        'index.php'=>'<?php /* synthetic root router */',
        'admin/index.php'=>'<?php /* synthetic admin */',
        'admin/app/deploy_center.php'=>'<?php /* synthetic deployment */',
    ] as $path=>$contents)$create($path,$contents);

    @unlink($root.'/index.php');
    $missingRouter=cotativa_qa_host_report($root,$caps);
    host_expect(in_array('installed:index.php',$missingRouter['blocking'],true),
        'Public web root router must be included as a host-only prerequisite');
    $create('index.php','<?php /* synthetic root router */');

    @unlink($root.'/config/mail.php');
    $missingMail=cotativa_qa_host_report($root,$caps);
    host_expect($missingMail['checks']['optional:config/mail.php']['status']==='optional-absent'
        && !in_array('installed:config/mail.php',$missingMail['blocking'],true),
        'Absent host-only mail override must be informational with public fallback');
    $create('config/mail.php',"<?php return ['to'=>'SENSITIVE_FIXTURE_STRING'];");

    $okay=cotativa_qa_host_report($root,$caps);
    host_expect($okay['checks']['optional:config/mail.php']['status']==='present',
        'Host-owned mail config should remain visible as optional presence');
    host_expect($okay['local_checks_passed']===true
        && count($okay['blocking'])===0,
        'Configured temporary fixture should pass offline compatibility');
    host_expect($okay['checks']['network:codeload']['status']==='not-tested'
        && $okay['checks']['database:select_1']['status']==='not-tested',
        'Offline report must label network and SQL as untested');

    $json=json_encode($okay);
    host_expect(is_string($json) && !str_contains($json,'SENSITIVE_FIXTURE_STRING')
        && !str_contains($json,$root),
        'Report may not expose credentials or local absolute paths');

    $outdated=$caps;$outdated['php_version_id']=80299;
    $bad=cotativa_qa_host_report($root,$outdated);
    host_expect(!$bad['local_checks_passed']
        && in_array('php:>=8.3',$bad['blocking'],true),
        'PHP older than 8.3 must be rejected');

    $withoutZip=$caps;$withoutZip['zip']=false;
    $bad=cotativa_qa_host_report($root,$withoutZip);
    host_expect(in_array('php:zip',$bad['blocking'],true),
        'Missing ZipArchive must be blocking');

    $withoutSSL=$caps;$withoutSSL['curl_ssl']=false;
    $bad=cotativa_qa_host_report($root,$withoutSSL);
    host_expect(in_array('php:curl_ssl',$bad['blocking'],true),
        'TLS-capable cURL is required to fetch public GitHub ZIPs');

    host_expect(cotativa_qa_host_public_network('invalid-sha')['reason']==='invalid_commit_sha',
        'Invalid SHA must be rejected before any HTTP request');

    if(function_exists('symlink') && @symlink($root.'/config/app.php',$root.'/config/fake-link.php')){
        // Link rejection for private config must not depend on readable bytes.
        @unlink($root.'/config/app.php');
        symlink($root.'/config/fake-link.php',$root.'/config/app.php');
        $bad=cotativa_qa_host_report($root,$caps);
        host_expect(!$bad['local_checks_passed']
            && in_array('installed:config/app.php',$bad['blocking'],true),
            'Symlink config path cannot count as a provisioned local installation');
    }

    echo "HOSTGATOR_READINESS_SMOKE_OK\n";
}finally{
    $remove=static function(string $dir)use(&$remove):void {
        if(!is_dir($dir))return;
        foreach(scandir($dir)?:[] as $name){
            if($name==='.'||$name==='..')continue;
            $path=$dir.'/'.$name;
            if(is_dir($path) && !is_link($path))$remove($path);
            else @unlink($path);
        }
        @rmdir($dir);
    };
    $remove($root);
}
