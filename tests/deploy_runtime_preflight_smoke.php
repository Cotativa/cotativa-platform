<?php
declare(strict_types=1);

/** Public upgrade prerequisites: offline only, no SMTP or real SQL. */
require dirname(__DIR__).'/admin/app/deploy_center.php';

function expect_runtime(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException('DEPLOY_RUNTIME_PREFLIGHT: '.$message);
}

$root=sys_get_temp_dir().'/cotativa_upgrade_'.bin2hex(random_bytes(7));
$public=['repo'=>'Cotativa/cotativa-platform'];
$private=['repo'=>'Cotativa/cotativa-admin'];
$tables=['services','articles','case_studies','segments','categories'];
$fakeDb=static fn(string $table):bool=>in_array($table,$tables,true);
$copy=static function(string $file,string $contents)use($root):void{
    $absolute=$root.'/'.$file;
    if(!is_dir(dirname($absolute)) && !mkdir(dirname($absolute),0755,true)){
        throw new RuntimeException('Cannot create synthetic fixture');
    }
    if(file_put_contents($absolute,$contents)===false){
        throw new RuntimeException('Cannot write synthetic fixture');
    }
};
try {
    $legacy=adm_deploy_public_upgrade_readiness($private,$root,false,'files');
    expect_runtime($legacy['ok']===true && $legacy['mode']==='private-legacy',
        'Private origin must keep existing authenticated behavior');

    $empty=adm_deploy_public_upgrade_readiness($public,$root,true,'database',$fakeDb);
    expect_runtime($empty['ok']===false
        && in_array('config/app.php',$empty['missing'],true)
        && in_array('storage/install.lock',$empty['missing'],true),
        'Public source must not install into an unconfigured directory');

    foreach([
        'config/app.php'=>"<?php return ['name'=>'Synthetic'];",
        'config/database.php'=>"<?php return [];",
        'config/mail.php'=>"<?php return ['to'=>'qa@example.invalid'];",
        'storage/install.lock'=>"fixture",
        'index.php'=>"<?php /* fixture root router */",
        'admin/index.php'=>"<?php /* fixture */",
    ] as $path=>$value)$copy($path,$value);

    @unlink($root.'/config/mail.php');
    $optionalMail=adm_deploy_public_upgrade_readiness($public,$root,true,'database',$fakeDb);
    expect_runtime($optionalMail['ok']
        && !in_array('config/mail.php',$optionalMail['missing'],true),
        'Public contact adapter must eliminate hard dependency on a private mail file');
    $copy('config/mail.php',"<?php return ['to'=>'qa@example.invalid'];");

    @unlink($root.'/index.php');
    $missingIndex=adm_deploy_public_upgrade_readiness($public,$root,true,'database',$fakeDb);
    expect_runtime(!$missingIndex['ok']
        && in_array('index.php',$missingIndex['missing'],true),
        'Missing site root controller must block public upgrade');
    $copy('index.php',"<?php /* fixture root router */");

    $ready=adm_deploy_public_upgrade_readiness($public,$root,true,'database',$fakeDb);
    expect_runtime($ready['ok']===true
        && $ready['mode']==='public-upgrade-only'
        && count($ready['missing'])===0,
        'Fully provisioned upgrade fixture with DB content must pass');

    $lostDatabase=adm_deploy_public_upgrade_readiness($public,$root,false,'database',$fakeDb);
    expect_runtime(!$lostDatabase['ok']
        && in_array('database:readable',$lostDatabase['missing'],true)
        && in_array('content:services',$lostDatabase['missing'],true),
        'Missing live DB must block even if a fixture callback would be ready');

    $fileMode=adm_deploy_public_upgrade_readiness($public,$root,true,'files',$fakeDb);
    expect_runtime(!$fileMode['ok']
        && in_array('content:services',$fileMode['missing'],true),
        'File-source mode cannot rely on database content without explicit configuration');

    $onlyFour=adm_deploy_public_upgrade_readiness($public,$root,true,'database',
        static fn(string $table):bool=>$table!=='services');
    expect_runtime(!$onlyFour['ok']&&in_array('content:services',$onlyFour['missing'],true),
        'A missing services table must block only that content requirement');

    foreach([
        'data/services.php','data/articles.php','data/cases.php',
        'data/segments.json','data/categories.json',
    ] as $f)$copy($f,'synthetic content');
    $fileReady=adm_deploy_public_upgrade_readiness($public,$root,true,'files');
    expect_runtime($fileReady['ok']===true,
        'Local content fallback may satisfy the requirements without database tables');

    $source=file_get_contents(dirname(__DIR__).'/admin/app/deploy_center.php');
    expect_runtime(is_string($source)
        && substr_count($source,'adm_deploy_require_public_upgrade_ready(adm_deploy_config());')===2
        && str_contains($source,"require_once __DIR__.'/deploy_runtime_preflight.php'"),
        'The guard must run before both public staging validation and apply');

    echo "DEPLOY_RUNTIME_PREFLIGHT_SMOKE_OK\n";
}finally{
    foreach([
        'config/app.php','config/database.php','config/mail.php','storage/install.lock','index.php','admin/index.php',
        'data/services.php','data/articles.php','data/cases.php',
        'data/segments.json','data/categories.json',
    ] as $f)@unlink($root.'/'.$f);
    foreach(['config','storage','admin','data'] as $dir)@rmdir($root.'/'.$dir);
    @rmdir($root);
}
