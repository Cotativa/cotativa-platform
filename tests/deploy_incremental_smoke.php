<?php

declare(strict_types=1);

/**
 * Offline deploy-incremental regression.
 * No GitHub API, SMTP, production database, writes outside a temporary root.
 */
$root=sys_get_temp_dir().'/cotativa_deploy_incremental_'.bin2hex(random_bytes(6));
if(!mkdir($root.'/admin/app',0770,true) || !mkdir($root.'/admin/assets',0770,true)){
    throw new RuntimeException('Test workspace unavailable');
}
define('COTATIVA_ROOT',$root);
require dirname(__DIR__).'/admin/app/deploy_center.php';

function expect_deploy(bool $condition,string $message): void
{
    if(!$condition)throw new RuntimeException('DEPLOY_INCREMENTAL: '.$message);
}

try{
    $php="<?php\n echo 'release A';\n";
    $css=".portal{color:#173f58}\n";
    $changed="<?php\n echo 'release B';\n";
    $missing="console.log('missing');\n";
    file_put_contents($root.'/admin/app/same.php',$php);
    file_put_contents($root.'/admin/app/changed.php',$php);
    file_put_contents($root.'/admin/assets/theme.css',$css);
    expect_deploy(adm_deploy_git_blob_sha($php)
        ===sha1('blob '.strlen($php)."\0".$php),'Git object SHA must follow canonical blob format');
    expect_deploy(adm_deploy_local_blob_sha($root.'/admin/app/same.php')
        ===adm_deploy_git_blob_sha($php),'Local streaming blob hash should match direct hash');

    $m=['files'=>[
        ['path'=>'admin/app/same.php','sha256'=>'','git_sha'=>adm_deploy_git_blob_sha($php)],
        ['path'=>'admin/app/changed.php','sha256'=>'','git_sha'=>adm_deploy_git_blob_sha($changed)],
        ['path'=>'admin/assets/theme.css','sha256'=>'','git_sha'=>adm_deploy_git_blob_sha($css)],
        ['path'=>'admin/assets/new.js','sha256'=>'','git_sha'=>adm_deploy_git_blob_sha($missing)],
        // Legacy packages omit git_sha: that file must still be downloaded.
        ['path'=>'admin/assets/no-hash.css','sha256'=>'','git_sha'=>''],
    ]];
    $plan=adm_deploy_plan_files($m);
    expect_deploy($plan['total']===5,'Must scan all manifest entries');
    expect_deploy($plan['unchanged']===['admin/app/same.php','admin/assets/theme.css'],
        'Identical files must not be downloaded or overwritten');
    expect_deploy(array_column($plan['download'],'path')===
        ['admin/app/changed.php','admin/assets/new.js','admin/assets/no-hash.css'],
        'Changed/missing/legacy files must be staged');
    $force=adm_deploy_plan_files($m,true);
    expect_deploy(count($force['download'])===5&&count($force['unchanged'])===0,
        'Explicit full reinstall must download and stage every file');

    // Local code modified outside deploy: never trust a prior installation's timestamp.
    file_put_contents($root.'/admin/app/same.php','<?php echo "tampered";');
    $tamper=adm_deploy_plan_files($m);
    expect_deploy(count($tamper['unchanged'])===1
        && in_array('admin/app/same.php',array_column($tamper['download'],'path'),true),
        'Hash mismatch must be repaired, even if the path and name are unchanged');

    $blocked=false;
    try{adm_deploy_plan_files(['files'=>[['path'=>'config/secrets.php','git_sha'=>'']]]);}
    catch(RuntimeException){$blocked=true;}
    expect_deploy($blocked,'Incremental preflight may not bypass deploy allowlist');
    expect_deploy(adm_deploy_path_allowed('recibo.php'),
        'Official receipt endpoint must be included in full platform releases');
    expect_deploy(!adm_deploy_path_allowed('config/database.php')
        && !adm_deploy_path_allowed('storage/deploy/backups/test.zip'),
        'Sensitive configuration and deployment backups must remain excluded');

    $src=file_get_contents(dirname(__DIR__).'/admin/app/deploy_center.php');
    $api=file_get_contents(dirname(__DIR__).'/admin/api/deploy.php');
    $js=file_get_contents(dirname(__DIR__).'/admin/assets/admin.js');
    $index=file_get_contents(dirname(__DIR__).'/admin/index.php');
    expect_deploy(str_contains($src,"adm_deploy_manifest_with_blob_shas(")
        && str_contains($src,"'/git/trees/'")
        && str_contains($src,"'truncated'"),
        'Missing manifest hashes must be populated from a single pinned GitHub tree');
    expect_deploy(str_contains($src,'adm_deploy_validated_stage_root(')
        && str_contains($src,'hash_equals($expectedGit,$gitSha)')
        && str_contains($src,'$reuseRoot'),
        'Source ref, hash and reusable staging must be checked before production');
    expect_deploy(str_contains($api,'validated_run_id')
        && str_contains($js,'validated_run_id: validate.run_id'),
        'One-Click deploy must reuse the validated staging instead of fetching again');
    expect_deploy(str_contains($src,'adm_deploy_apply_staged($runId,$staged[\'files\']')
        && str_contains($src,'adm_deploy_backup_one(')
        && str_contains($src,'adm_deploy_rollback_run('),
        'Only changed files are written with snapshot and rollback preserved');
    expect_deploy(str_contains($index,"'deploy_reinstall'")
        && str_contains($index,"'REINSTALAR'")
        && str_contains($src,'$forceFull')
        && str_contains($src,'data-deploy-one-click'),
        'Explicit full reinstall must be distinct from automatic incremental deploy');
    expect_deploy(str_contains($js,'idênticos ignorados')
        && str_contains($src,"'downloaded'=>".'$downloaded')
        && str_contains($src,"'unchanged'=>count(".'$plan'."['unchanged'])"),
        'Operator must see honest scanned, downloaded, unchanged and reused counts');

    echo "DEPLOY_INCREMENTAL_SMOKE_OK\n";
}finally{
    foreach(['admin/app/same.php','admin/app/changed.php','admin/assets/theme.css'] as $p)@unlink($root.'/'.$p);
    @rmdir($root.'/admin/app');
    @rmdir($root.'/admin/assets');
    @rmdir($root.'/admin');
    @rmdir($root);
}
