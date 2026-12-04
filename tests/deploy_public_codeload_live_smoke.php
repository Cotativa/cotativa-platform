<?php

declare(strict_types=1);

/**
 * Networked CI-only probe for the *public* source ZIP.
 * Run with COTATIVA_LIVE_ZIP_QA=1 and one pinned checkout SHA.
 * No SQL, SMTP, production domains, external scripts, deployments or secrets.
 */
if (getenv('COTATIVA_LIVE_ZIP_QA') !== '1') {
    fwrite(STDERR, "PUBLIC_ZIP_LIVE_QA_DISABLED\n");
    exit(2);
}
$sha = strtolower(trim((string)($argv[1] ?? '')));
if (!preg_match('/^[0-9a-f]{40}$/D', $sha)) {
    fwrite(STDERR, "PUBLIC_ZIP_LIVE_INVALID_SHA\n");
    exit(2);
}
$checkout = trim((string)shell_exec('git rev-parse --verify HEAD 2>/dev/null'));
if (!hash_equals($sha, $checkout)) {
    fwrite(STDERR, "PUBLIC_ZIP_LIVE_SHA_MISMATCH\n");
    exit(2);
}

require dirname(__DIR__).'/admin/app/deploy_center.php';
function public_zip_assert(bool $condition, string $message):void
{
    if (!$condition)throw new RuntimeException('PUBLIC_ZIP_LIVE: '.$message);
}
$base = sys_get_temp_dir().'/cotativa_live_zip_'.bin2hex(random_bytes(8));
if (!mkdir($base,0700,true))throw new RuntimeException('Cannot create temporary QA staging');
$archive = null;
try {
    $archive=adm_deploy_public_archive_open($sha,$base);
    public_zip_assert(is_file($archive['file']), 'Download produced no local temporary ZIP');
    public_zip_assert(!is_link($archive['file']), 'Downloaded ZIP must not be a symlink');
    $root=dirname(__DIR__);
    $cases=[
        'admin/app/deploy_center.php',
        'admin/app/deploy_public_archive.php',
        'admin/assets/dot-office/models/furniture/desk.glb',
        'assets/img/logo-cotativa.webp',
    ];
    foreach ($cases as $path) {
        $source=file_get_contents($root.'/'.$path);
        public_zip_assert(is_string($source),'Checkout source is missing: '.$path);
        $bytes=adm_deploy_public_archive_file(
            $archive,$path,adm_deploy_git_blob_sha($source),hash('sha256',$source)
        );
        public_zip_assert(hash_equals($source,$bytes),'Pinned ZIP bytes do not match checkout: '.$path);
    }
    $wrongBlocked=false;
    try {
        adm_deploy_public_archive_file($archive,'admin/app/deploy_center.php',
            str_repeat('0',40));
    } catch(RuntimeException) { $wrongBlocked=true; }
    public_zip_assert($wrongBlocked,'Tampered manifest hash was not rejected');
    $privateBlocked=false;
    try {
        adm_deploy_public_archive_file($archive,'config/database.php',
            str_repeat('0',40));
    } catch(RuntimeException) { $privateBlocked=true; }
    public_zip_assert($privateBlocked,'A private configuration path escaped the allowlist');
    $badShaBlocked=false;
    try {
        adm_deploy_public_archive_root($archive['zip'],str_repeat('0',40));
    } catch(RuntimeException) { $badShaBlocked=true; }
    public_zip_assert($badShaBlocked,'ZIP was accepted for an unrelated commit');
    $file=$archive['file'];
    $zipSize=filesize($file);
    adm_deploy_public_archive_close($archive);
    $archive=null;
    public_zip_assert(!is_file($file),'Temporary ZIP was not erased');
    public_zip_assert(count(glob($base.'/*') ?: [])===0,
        'Temporary staging contains files after safe closure');
    echo 'PUBLIC_ZIP_LIVE_QA_OK commit='.$sha.' compared='.count($cases).
        ' zip_bytes='.$zipSize." downloads=1\n";
} finally {
    if($archive!==null)adm_deploy_public_archive_close($archive);
    @rmdir($base);
}
