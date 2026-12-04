<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require dirname(__DIR__).'/app/operations.php';
adm_require_auth();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$workspaceId=(int)($_GET['workspace']??0);
try{
    if($workspaceId<=0)throw new RuntimeException('Workspace inválido.');
    $st=adm_db()->prepare('SELECT id FROM social_workspaces WHERE id=? AND active=1 LIMIT 1');
    $st->execute([$workspaceId]);
    if(!$st->fetchColumn())throw new RuntimeException('Workspace social não encontrado.');

    $st=adm_db()->prepare("SELECT p.id,p.status,p.scheduled_at,p.published_at,p.publish_job_id,p.last_error,p.updated_at,
        j.status job_status,COALESCE(j.progress_percent,0) progress_percent,COALESCE(j.progress_stage,'') progress_stage,
        COALESCE(j.progress_message,'') progress_message,j.run_after,j.updated_at job_updated_at
        FROM social_posts p
        LEFT JOIN jobs j ON j.id=p.publish_job_id
        WHERE p.workspace_id=?
        ORDER BY p.id DESC LIMIT 40");
    $st->execute([$workspaceId]);
    $rows=$st->fetchAll()?:[];

    $pub=adm_db()->prepare("SELECT channel,status,remote_permalink,last_error,published_at,updated_at FROM social_publications WHERE post_id=? ORDER BY id ASC");
    $posts=[];
    foreach($rows as $r){
        $postId=(int)$r['id'];
        $pub->execute([$postId]);$publications=$pub->fetchAll()?:[];
        $links=[];
        foreach($publications as $p){
            if((string)$p['status']==='published' && trim((string)$p['remote_permalink'])!==''){
                $links[]=['channel'=>(string)$p['channel'],'url'=>(string)$p['remote_permalink']];
            }
        }

        $status=(string)$r['status'];
        $pct=(int)($r['progress_percent']??0);
        if($status==='published')$pct=100;
        elseif($status==='publishing'&&$pct<10)$pct=10;
        elseif(in_array($status,['approved','scheduled'],true)&&$pct<5)$pct=5;

        $stage=trim((string)($r['progress_stage']??''));
        if($stage===''){
            $stage=match($status){
                'draft'=>'Rascunho',
                'approved'=>'Aguardando Worker',
                'scheduled'=>'Agendado',
                'publishing'=>'Publicando',
                'published'=>'Publicado',
                'failed'=>'Falhou',
                default=>ucfirst($status),
            };
        }
        $message=trim((string)($r['progress_message']??''));
        if($message==='' && $status==='scheduled')$message='Aguardando a data/hora programada.';
        elseif($message==='' && $status==='approved')$message='Aguardando o Worker.';
        elseif($message==='' && $status==='published')$message='Publicação concluída.';

        $posts[]=[
            'id'=>$postId,
            'status'=>$status,
            'status_label'=>match($status){
                'draft'=>'RASCUNHO','approved'=>'NA FILA','scheduled'=>'AGENDADO','publishing'=>'PUBLICANDO',
                'published'=>'PUBLICADO','failed'=>'FALHOU',default=>strtoupper($status)
            },
            'job_id'=>(int)($r['publish_job_id']??0),
            'job_status'=>(string)($r['job_status']??''),
            'percent'=>max(0,min(100,$pct)),
            'stage'=>$stage,
            'message'=>$message,
            'last_error'=>(string)($r['last_error']??''),
            'scheduled_at'=>(string)($r['scheduled_at']??''),
            'published_at'=>(string)($r['published_at']??''),
            'links'=>$links,
            'updated_at'=>(string)($r['job_updated_at']??$r['updated_at']??''),
        ];
    }

    echo json_encode(['ok'=>true,'server_time'=>adm_now(),'posts'=>$posts],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){
    http_response_code(400);
    adm_log('SOCIAL_STATUS_API_ERROR',['workspace_id'=>$workspaceId,'error'=>$e->getMessage()]);
    echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
