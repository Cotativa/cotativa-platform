<?php

declare(strict_types=1);

/**
 * Offline security regression for the public GitHub archive transport.
 * Creates a synthetic ZIP in /tmp and never performs HTTP, SQL or SMTP.
 */
require dirname(__DIR__).'/admin/app/deploy_center.php';

function archive_expect(bool $pass,string $reason): void
{
    if(!$pass)throw new RuntimeException('PUBLIC_ARCHIVE_SMOKE: '.$reason);
}
function archive_reject(callable $fn,string $reason): void
{
    $blocked=false;
    try{$fn();}catch(RuntimeException){$blocked=true;}
    archive_expect($blocked,$reason);
}

archive_expect(adm_deploy_public_archive_mode(['repo'=>'Cotativa/cotativa-platform']),
    'Public source must opt in to archive mode');
archive_expect(!adm_deploy_public_archive_mode(['repo'=>'Cotativa/cotativa-admin']),
    'Private source must keep authenticated file transport');

if(!class_exists(ZipArchive::class)){
    throw new RuntimeException('PUBLIC_ARCHIVE_SMOKE: PHP zip extension is required in CI');
}
$tmp=tempnam(sys_get_temp_dir(),'cot_archive_');
archive_expect(is_string($tmp),'Temporary fixture unavailable');
$sha=str_repeat('a',40);
$prefix='cotativa-platform-'.substr($sha,0,12).'/';
$php="<?php\n echo 'synthetic content';\n";
$zip=new ZipArchive();
try{
    archive_expect($zip->open($tmp,ZipArchive::OVERWRITE|ZipArchive::CREATE)===true,
        'Cannot initialize ZIP fixture');
    archive_expect($zip->addEmptyDir($prefix),'Cannot create root');
    archive_expect($zip->addFromString($prefix.'admin/app/demo.php',$php),'Cannot create test entry');
    archive_expect($zip->addFromString($prefix.'config/secrets.php','not a secret'),
        'Cannot create blocked test entry');
    archive_expect($zip->close(),'Could not close fixture');
    $read=new ZipArchive();
    archive_expect($read->open($tmp)===true,'Cannot reopen ZIP fixture');
    $archive=['zip'=>$read,'prefix'=>adm_deploy_public_archive_root($read,$sha),'file'=>$tmp];
    $git=adm_deploy_git_blob_sha($php);
    $result=adm_deploy_public_archive_file($archive,'admin/app/demo.php',$git,hash('sha256',$php));
    archive_expect(hash_equals($result,$php),'Expected verified content');
    archive_reject(static fn()=>adm_deploy_public_archive_file($archive,'config/secrets.php',
        adm_deploy_git_blob_sha('not a secret')),'Forbidden path was not rejected');
    archive_reject(static fn()=>adm_deploy_public_archive_file($archive,'admin/app/missing.php',$git),
        'Missing archive entry was not rejected');
    archive_reject(static fn()=>adm_deploy_public_archive_file($archive,'admin/app/demo.php',
        str_repeat('0',40)),'Wrong Git blob SHA was accepted');
    archive_reject(static fn()=>adm_deploy_public_archive_file($archive,'admin/app/demo.php',$git,
        str_repeat('0',64)),'Wrong SHA-256 was accepted');
    archive_reject(static fn()=>adm_deploy_public_archive_root($read,str_repeat('b',40)),
        'Wrong source commit was accepted');
    adm_deploy_public_archive_close($archive);
    $archiveClosed=true;
    archive_expect(!is_file($tmp),'Archive must be erased after validation');

    $src=(string)file_get_contents(dirname(__DIR__).'/admin/app/deploy_center.php');
    archive_expect(str_contains($src,'adm_deploy_public_archive_open(')
        && str_contains($src,'adm_deploy_public_archive_file(')
        && str_contains($src,'adm_deploy_public_archive_close(')
        && str_contains($src,'adm_deploy_github_file($path,'),
        'Public transport must be integrated without removing private transport');
    echo "DEPLOY_PUBLIC_ARCHIVE_SMOKE_OK\n";
}finally{
    if(!($archiveClosed??false) && isset($read) && $read instanceof ZipArchive) $read->close();
    if(is_file($tmp))@unlink($tmp);
}
