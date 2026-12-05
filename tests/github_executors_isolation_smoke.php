<?php
declare(strict_types=1);
$repoRoot=dirname(__DIR__);
$GLOBALS['fake_integrations']=[];
$GLOBALS['audit_actions']=[];
function adm_integration(string $slug): array {
    return $GLOBALS['fake_integrations'][$slug]??['enabled'=>false,'secret'=>'','config'=>[]];
}
function adm_save_integration(string $slug,string $name,bool $enabled,array $config,?string $secret=null): void{
    $old=adm_integration($slug);
    $GLOBALS['fake_integrations'][$slug]=[
        'enabled'=>$enabled,'config'=>$config,
        'secret'=>$secret??(string)($old['secret']??''),
    ];
}
function adm_user(): array {return ['role'=>'administrator'];}
function adm_audit(string $name,string $entity='',?string $id=null,array $data=[]):void{
    $GLOBALS['audit_actions'][]=$name;
}
function adm_deploy_config():array{throw new RuntimeException('Deploy Center must never be consulted by executor');}
function adm_deploy_http_api(string $method,string $url,string $token):array{
    if($method!=='GET'||!str_contains($url,'/actions/workflows/')||$token!=='private-executor-token'){
        throw new RuntimeException('Workflow check leaked or misrouted credentials.');
    }
    return ['json'=>['path'=>'.github/workflows/site-intelligence.yml','state'=>'active']];
}
require $repoRoot.'/admin/app/github_executors.php';
function expect(bool $condition,string $message):void{
    if(!$condition)throw new RuntimeException('EXECUTOR_ISOLATION: '.$message);
}
$a=adm_github_executor_config('site_intelligence');
$b=adm_github_executor_config('radar_video');
expect(!$a['ready']&&!$b['ready'],'disabled by default without credentials');
expect($a['repo']==='Cotativa/cotativa-admin','independent default source');
try{
    adm_github_executor_save('site_intelligence',[
        'enabled'=>'1','repo'=>'Cotativa/cotativa-platform','branch'=>'main','token'=>'bad'
    ]);
    throw new RuntimeException('Distribution repo was wrongly allowed');
}catch(InvalidArgumentException){}
try{
    adm_github_executor_save('site_intelligence',[
        'enabled'=>'1','repo'=>'Cotativa/cotativa-admin','branch'=>'main'
    ]);
    throw new RuntimeException('Missing token was accepted');
}catch(RuntimeException $e){
    expect(str_contains($e->getMessage(),'token exclusivo'),'missing token failed closed');
}
adm_github_executor_save('site_intelligence',[
    'enabled'=>'1','repo'=>'Cotativa/cotativa-admin','branch'=>'main',
    'token'=>'private-executor-token'
]);
$a=adm_github_executor_config('site_intelligence');
expect($a['ready']&&$a['token']==='private-executor-token','site executor configured');
expect(!adm_github_executor_config('radar_video')['ready'],'video remains separate');
adm_github_executor_check('site_intelligence');
adm_github_executor_save('site_intelligence',[
    'enabled'=>'1','repo'=>'Cotativa/cotativa-admin','branch'=>'main'
]);
expect(adm_github_executor_config('site_intelligence')['token']==='private-executor-token',
    'blank token preserves saved credential');
adm_github_executor_save('site_intelligence',[
    'enabled'=>'','repo'=>'Cotativa/cotativa-admin','branch'=>'main'
]);
expect(!adm_github_executor_config('site_intelligence')['ready'],'disabled executor cannot run');
foreach([
    'admin/app/site_intelligence.php'=>["adm_github_executor_config('site_intelligence')","adm_github_executor_render_panel('site_intelligence')"],
    'admin/app/radar_video.php'=>["adm_github_executor_config('radar_video')"],
    'admin/app/radar.php'=>["adm_github_executor_render_panel('radar_video')"],
    'admin/index.php'=>["radar_video_executor_save","radar_video_executor_check"],
] as $file=>$needles){
    $src=(string)file_get_contents($repoRoot.'/'.$file);
    foreach($needles as $needle)expect(str_contains($src,$needle),$file.' missing '.$needle);
}
echo "GITHUB_EXECUTORS_ISOLATION_OK site_and_video_separate=1 deploy_credentials_unused=1 workflow_check_readonly=1\n";
