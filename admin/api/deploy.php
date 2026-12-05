<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
adm_require_auth();
if(!in_array(strtolower((string)(adm_user()['role']??'')),['administrator','admin','superadmin','owner'],true)){
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok'=>false,'message'=>'Somente administradores podem executar deploy.'],JSON_UNESCAPED_UNICODE);
    exit;
}
require dirname(__DIR__).'/app/deploy_center.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
    http_response_code(405);
    echo json_encode(['ok'=>false,'message'=>'Método não permitido.'],JSON_UNESCAPED_UNICODE);
    exit;
}

try{
    adm_csrf_check();
    $step=trim((string)($_POST['step']??''));
    $expectedVersion=trim((string)($_POST['expected_version']??''));
    $expectedRef=trim((string)($_POST['expected_ref']??''));

    // Explicit read-only host diagnosis, independent from the saved GitHub
    // source, remote manifest, One-Click validation and production release.
    if($step==='host-readiness'){
        require_once dirname(__DIR__).'/app/deploy_host_audit.php';
        $publicCfg=['repo'=>'Cotativa/cotativa-platform'];
        $localPreflight=adm_deploy_public_upgrade_readiness($publicCfg,COTATIVA_ROOT);
        $report=adm_deploy_host_audit_report(COTATIVA_ROOT,$localPreflight);
        echo json_encode([
            'ok'=>true,
            'step'=>'host-readiness',
            'report'=>$report,
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($step==='check'){
        adm_deploy_rate_limit('one_click_check',3);
        $m=adm_deploy_remote_manifest(true);
        $newer=version_compare((string)$m['version'],COTATIVA_ADMIN_VERSION,'>');
        adm_deploy_event(null,'ONE_CLICK','info',$newer?'Atualização detectada pelo modo One-Click':'One-Click verificou o GitHub; produção já está atualizada',[
            'production'=>COTATIVA_ADMIN_VERSION,
            'remote'=>$m['version'],
            'source_ref'=>$m['source_ref'],
            'files'=>count($m['files']),
        ]);
        echo json_encode([
            'ok'=>true,
            'step'=>'check',
            'production_version'=>COTATIVA_ADMIN_VERSION,
            'remote_version'=>$m['version'],
            'source_ref'=>$m['source_ref'],
            'files'=>count($m['files']),
            'update_available'=>$newer,
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if(!in_array($step,['validate','deploy'],true)) throw new RuntimeException('Etapa One-Click inválida.');
    if($expectedVersion==='' || !preg_match('/^[A-Fa-f0-9]{40}$/',$expectedRef)) throw new RuntimeException('Release esperada inválida.');

    $m=adm_deploy_remote_manifest(true);
    if(!hash_equals($expectedVersion,(string)$m['version']) || !hash_equals(strtolower($expectedRef),strtolower((string)$m['source_ref']))){
        throw new RuntimeException('A release mudou durante o processo. Nada foi implantado. Execute o One-Click novamente.');
    }

    if($step==='validate'){
        $r=adm_deploy_validate_remote($m);
        adm_audit('deploy_release_validated_one_click','deploy',(string)$r['run_id'],[
            'version'=>$r['version'],
            'files'=>$r['files'],
            'source_ref'=>$expectedRef,
        ]);
        echo json_encode([
            'ok'=>true,
            'step'=>'validate',
            'version'=>$r['version'],
            'files'=>$r['files'],
            'total'=>$r['total'],'downloaded'=>$r['downloaded'],
            'unchanged'=>$r['unchanged'],'reused'=>$r['reused'],
            'run_id'=>$r['run_id'],
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if(version_compare($expectedVersion,COTATIVA_ADMIN_VERSION,'<=')){
        throw new RuntimeException('A produção já está nesta versão ou em uma versão mais nova.');
    }

    $validatedRun=(int)($_POST['validated_run_id']??0);
    $r=adm_deploy_execute($m,false,$validatedRun>0?$validatedRun:null);
    adm_audit('deploy_release_installed_one_click','deploy',(string)$r['run_id'],[
        'version'=>$r['version'],
        'files'=>$r['files'],'total'=>$r['total'],
        'downloaded'=>$r['downloaded'],'unchanged'=>$r['unchanged'],
        'reused'=>$r['reused'],
        'source_ref'=>$expectedRef,
        'health'=>$r['health'],
    ]);
    adm_deploy_event((int)$r['run_id'],'ONE_CLICK','success','Atualização One-Click concluída com sucesso',[
        'version'=>$r['version'],
        'files'=>$r['files'],'downloaded'=>$r['downloaded'],
        'unchanged'=>$r['unchanged'],'reused'=>$r['reused'],
    ]);
    echo json_encode([
        'ok'=>true,
        'step'=>'deploy',
        'version'=>$r['version'],
        'files'=>$r['files'],
        'total'=>$r['total'],'downloaded'=>$r['downloaded'],
        'unchanged'=>$r['unchanged'],'reused'=>$r['reused'],
        'run_id'=>$r['run_id'],
        'health'=>$r['health'],
        'reload'=>true,
    ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){
    http_response_code(422);
    adm_log('DEPLOY_ONE_CLICK_ERROR',['error'=>$e->getMessage()]);
    try{adm_deploy_event(null,'ONE_CLICK','error','One-Click interrompido com segurança',['error'=>$e->getMessage()]);}catch(Throwable){}
    echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
