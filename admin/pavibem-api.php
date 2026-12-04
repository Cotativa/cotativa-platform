<?php
declare(strict_types=1);
require __DIR__.'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require __DIR__.'/app/migrations.php';
adm_run_migrations();
require __DIR__.'/app/gemini.php';
require __DIR__.'/app/pavibem_diarias.php';
require __DIR__.'/app/pavibem_calendar.php';
require __DIR__.'/app/pavibem_imports.php';
require __DIR__.'/app/pavibem_duplicates.php';
require __DIR__.'/app/pavibem_automerge.php';
require __DIR__.'/app/pavibem_review_assist.php';
require __DIR__.'/app/pavibem_group_review.php';
require __DIR__.'/app/pavibem_oneclick.php';
require __DIR__.'/app/pavibem_recovery.php';
require __DIR__.'/app/pavibem_visual.php';
require __DIR__.'/app/pavibem_consolidated.php';
require __DIR__.'/app/pavibem_batch.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
try{
    pav_access();
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('Método inválido.');
    adm_csrf_check();
    // Libera o lock de sessão: leitura Gemini pode demorar sem travar a consulta do painel.
    if(session_status()===PHP_SESSION_ACTIVE) session_write_close();
    $action=(string)($_POST['action']??'');
    $projectId=(int)($_POST['project_id']??0);pav_require_project($projectId);
    $month=(string)($_POST['month']??date('Y-m'));
    if($action==='upload_chunk'){
        $result=pav_batch_chunk($_POST,$_FILES);
        echo json_encode(['ok'=>true,'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }elseif($action==='batch_status'){
        $result=pav_batch_stats($projectId,$month);
        echo json_encode(['ok'=>true,'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }elseif($action==='analyze_next'){
        $result=pav_batch_process_next($projectId,$month);
        echo json_encode(['ok'=>true,'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }elseif($action==='recovery_visual_step'){
        $result=pav_visual_scan_step($projectId,$month,3);
        echo json_encode(['ok'=>true,'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }elseif($action==='recovery_visual_status'){
        $result=pav_visual_progress($projectId,$month);
        echo json_encode(['ok'=>true,'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }elseif($action==='oneclick_status'){
        $result=pav_oneclick_status($projectId,$month);
        echo json_encode(['ok'=>true,'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }elseif($action==='oneclick_proposal'){
        $result=pav_oneclick_review_proposal($projectId,$month,(int)($_POST['job_id']??0));
        echo json_encode(['ok'=>true,'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }elseif($action==='group_preview'){
        $key=mb_substr(trim((string)($_POST['group_key']??'')),0,190);
        if($key==='')throw new RuntimeException('Selecione o funcionário que deseja agrupar.');
        $result=pav_group_preview($projectId,$month,$key);
        echo json_encode(['ok'=>true,'result'=>$result],
            JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }elseif($action==='review_suggest'){
        $id=(int)($_POST['import_id']??0);
        $encoded=(string)($_POST['draft_json']??'');
        if($id<=0 || strlen($encoded)>40000)
            throw new RuntimeException('Dados da ficha inválidos para conferência.');
        $draft=json_decode($encoded,true,64,JSON_THROW_ON_ERROR);
        if(!is_array($draft))throw new RuntimeException('Dados de revisão inválidos.');
        $result=pav_review_assist($id,$projectId,$month,$draft);
        echo json_encode(['ok'=>true,'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }else throw new RuntimeException('Ação não permitida.');
}catch(Throwable $e){
    http_response_code(400);
    echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
