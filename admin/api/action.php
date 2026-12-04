<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require dirname(__DIR__).'/app/operations.php';
require dirname(__DIR__).'/app/deploy_center.php';
require dirname(__DIR__).'/app/social_media.php';
require dirname(__DIR__).'/app/social_media_library.php';
require dirname(__DIR__).'/app/social_youtube.php';
require dirname(__DIR__).'/app/search_console.php';
require dirname(__DIR__).'/app/sitemap.php';
require dirname(__DIR__).'/app/radar.php';
require dirname(__DIR__).'/app/radar_editorial.php';
require dirname(__DIR__).'/app/radar_social.php';
require dirname(__DIR__).'/app/radar_images.php';
require dirname(__DIR__).'/app/radar_video.php';
require dirname(__DIR__).'/app/billing.php';
require dirname(__DIR__).'/app/prospector.php';

adm_require_auth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
    http_response_code(405);
    echo json_encode(['ok'=>false,'message'=>'Método não permitido.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

if(strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH']??''))!=='xmlhttprequest'){
    http_response_code(400);
    echo json_encode(['ok'=>false,'message'=>'Requisição AJAX inválida.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}
adm_csrf_check();
$action=(string)($_POST['action']??'');

try{
    if($action==='prospector_whatsapp_open'){
        $leadId=(int)($_POST['lead_id']??0);
        if($leadId<=0) throw new RuntimeException('Empresa inválida para WhatsApp.');
        $result=adm_prospector_whatsapp_record($leadId,'whatsapp_sent');
        echo json_encode([
            'ok'=>true,
            'message'=>(string)($result['lead']['name']??'Empresa').' · WhatsApp registrado como enviado.',
            'url'=>(string)($result['url']??''),
            'lead_id'=>$leadId,
            'status'=>(string)($result['status']??'contacted'),
            'sent_at'=>adm_now(),
            'sent_at_label'=>date('H:i'),
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='prospector_whatsapp_followup_open'){
        $leadId=(int)($_POST['lead_id']??0);
        if($leadId<=0) throw new RuntimeException('Empresa inválida para follow-up.');
        $result=adm_prospector_whatsapp_record($leadId,'whatsapp_followup_sent');
        echo json_encode([
            'ok'=>true,
            'message'=>(string)($result['lead']['name']??'Empresa').' · follow-up de valor registrado como enviado.',
            'url'=>(string)($result['url']??''),
            'lead_id'=>$leadId,
            'status'=>(string)($result['status']??'contacted'),
            'sent_at'=>adm_now(),
            'sent_at_label'=>date('H:i'),
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }


    if(str_starts_with($action,'billing_')){
        $result=adm_billing_handle_post($action);
        echo json_encode(['ok'=>true,...$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;
    }

    if($action==='run_job_now'){
        $jobId=(int)($_POST['job_id']??0);
        if($jobId<=0)throw new RuntimeException('Tarefa inválida.');
        $before=adm_operation_job($jobId);
        if(!$before)throw new RuntimeException('Tarefa não encontrada.');
        if(!in_array((string)$before['status'],['pending','retry','failed'],true))throw new RuntimeException('Esta tarefa não pode ser iniciada manualmente neste estado.');
        $awake=adm_operation_run_now($jobId);
        $job=adm_operation_job($jobId);
        echo json_encode([
            'ok'=>true,
            'message'=>$awake?'Tarefa iniciada agora.':'Tarefa priorizada para agora; o Worker assumirá no próximo ciclo.',
            'job'=>$job,
            'worker_wake'=>$awake,
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='recover_stale_job'){
        $jobId=(int)($_POST['job_id']??0);
        if($jobId<=0)throw new RuntimeException('Tarefa inválida.');
        $st=adm_db()->prepare("SELECT status,locked_at,CASE WHEN locked_at IS NULL THEN NULL ELSE TIMESTAMPDIFF(MINUTE,locked_at,NOW()) END AS lock_age_minutes FROM jobs WHERE id=? LIMIT 1");
        $st->execute([$jobId]);$job=$st->fetch();
        if(!$job)throw new RuntimeException('Tarefa não encontrada.');
        if((string)$job['status']!=='processing')throw new RuntimeException('A tarefa não está em processamento.');
        $age=$job['lock_age_minutes']!==null?(int)$job['lock_age_minutes']:null;
        if($age===null||$age<10)throw new RuntimeException('A tarefa ainda está dentro da janela normal de processamento.');
        adm_db()->prepare("UPDATE jobs SET status='retry',run_after=NOW(),locked_at=NULL,last_error=CONCAT('Lock órfão liberado manualmente. ',COALESCE(last_error,'')),progress_stage='Nova tentativa agendada',progress_message='Lock órfão recuperado; aguardando Worker.',progress_updated_at=NOW(),updated_at=NOW() WHERE id=?")->execute([$jobId]);
        adm_db()->prepare("UPDATE job_runs SET status='failed',message='Lock órfão liberado manualmente pelo administrador.',finished_at=NOW() WHERE job_id=? AND status='running'")->execute([$jobId]);
        adm_audit('job_stale_lock_recovered','job',(string)$jobId);
        $awake=adm_operation_wake_worker($jobId);
        echo json_encode(['ok'=>true,'message'=>'Tarefa recuperada e recolocada na fila.','job'=>adm_operation_job($jobId),'worker_wake'=>$awake],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='radar_image_generate_pending'){
        $limit=(int)($_POST['limit']??1);
        $force=!empty($_POST['force']);
        $r=adm_radar_image_queue_pending($limit,$force);
        $first=(int)($r['job_ids'][0]??0);
        $awake=$first>0&&function_exists('adm_operation_wake_worker')?adm_operation_wake_worker($first):false;
        echo json_encode(['ok'=>true,'message'=>$r['queued'].' conteúdo(s) enviado(s) ao Radar Image Engine.','queued'=>$r['queued'],'job_ids'=>$r['job_ids'],'worker_wake'=>$awake],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='radar_image_upgrade_legacy'){
        $limit=(int)($_POST['limit']??1);
        $r=adm_radar_image_queue_legacy($limit);
        $first=(int)($r['job_ids'][0]??0);
        $awake=$first>0&&function_exists('adm_operation_wake_worker')?adm_operation_wake_worker($first):false;
        echo json_encode(['ok'=>true,'message'=>$r['queued'].' visual(is) legado(s) enviado(s) para regeneração FREE.','queued'=>$r['queued'],'job_ids'=>$r['job_ids'],'worker_wake'=>$awake],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='radar_video_generate_pending'){
        $cap=adm_radar_video_capability();
        if((string)($cap['provider']??'')==='github_actions'&&function_exists('adm_radar_video_manual_dispatch_pending')){
            $r=adm_radar_video_manual_dispatch_pending();
            echo json_encode([
                'ok'=>true,
                'message'=>(string)($r['message']??'Render enviado à Video Factory.'),
                'queued'=>(int)($r['queued']??0),
                'dispatched'=>(int)($r['dispatched']??0),
                'job_ids'=>$r['job_ids']??[],
                'provider'=>$r['provider']??'github_actions',
                'request_id'=>$r['request_id']??'',
                'master_template'=>$r['master_template']??'',
                'refresh'=>true,
            ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            exit;
        }

        $limit=(int)($_POST['limit']??1);
        $r=adm_radar_video_queue_pending($limit);
        $first=(int)($r['job_ids'][0]??0);
        $awake=$first>0&&function_exists('adm_operation_wake_worker')?adm_operation_wake_worker($first):false;
        echo json_encode(['ok'=>true,'message'=>$r['queued'].' vídeo(s) enviado(s) à Video Factory.','queued'=>$r['queued'],'job_ids'=>$r['job_ids'],'provider'=>$r['provider']??'','worker_wake'=>$awake],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='radar_video_reset'){
        $slug=trim((string)($_POST['slug']??''));
        $r=adm_radar_video_reset_slug($slug);
        echo json_encode(['ok'=>true,'message'=>$r['message']??'Processo resetado.','refresh'=>true],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='radar_video_reset_generate'){
        $slug=trim((string)($_POST['slug']??''));
        $r=adm_radar_video_reset_and_dispatch($slug);
        echo json_encode([
            'ok'=>true,
            'message'=>$r['message']??'Processo resetado e render enviado.',
            'request_id'=>$r['request_id']??'',
            'master_template'=>$r['master_template']??'',
            'refresh'=>true,
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='radar_video_retry_failed'){
        $slug=trim((string)($_POST['slug']??''));
        $r=adm_radar_video_retry_slug($slug);
        echo json_encode([
            'ok'=>true,
            'message'=>(string)($r['message']??'Retry enviado à Video Factory.'),
            'provider'=>$r['provider']??'github_actions',
            'request_id'=>$r['request_id']??'',
            'master_template'=>$r['master_template']??'',
            'refresh'=>true,
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='radar_video_sync_remote'){
        $r=adm_radar_video_github_poll_pending(3);
        echo json_encode(['ok'=>true,'message'=>'Video Factory GitHub: '.(int)$r['ready'].' pronto(s), '.(int)$r['waiting'].' aguardando, '.(int)$r['failed'].' falha(s).','result'=>$r,'refresh'=>true],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='radar_social_repair_assets'){
        $jobId=adm_radar_social_queue_asset_repair((int)($_POST['limit']??50));
        $awake=function_exists('adm_operation_wake_worker')?adm_operation_wake_worker($jobId):false;
        echo json_encode(['ok'=>true,'message'=>$awake?'Correção de mídia social iniciada.':'Correção de mídia social enviada para a fila.','job_id'=>$jobId,'worker_wake'=>$awake],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='radar_social_prepare_pending'){
        $r=adm_radar_social_queue_pending((int)($_POST['limit']??10));
        echo json_encode(['ok'=>true,'message'=>$r['queued'].' conteúdo(s) do Radar enviado(s) para preparação social.','queued'=>$r['queued'],'job_ids'=>$r['job_ids']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='radar_generate_article'){
        $topic=trim((string)($_POST['topic']??''));
        $category=trim((string)($_POST['category_slug']??''));
        $jobId=adm_radar_queue_generate($topic,$category);
        $awake=adm_operation_wake_worker($jobId);
        echo json_encode(['ok'=>true,'message'=>$awake?'Radar iniciou a geração agora.':'Radar colocou a pauta na fila.','job_id'=>$jobId,'worker_wake'=>$awake],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if(in_array($action,['rebuild_sitemap','submit_sitemap_google','sync_sitemap_google','save_sitemap_settings'],true)){
        if($action==='save_sitemap_settings'){
            adm_set_setting('sitemap_auto_rebuild',!empty($_POST['sitemap_auto_rebuild']),'bool');
            adm_set_setting('sitemap_google_auto_sync',!empty($_POST['sitemap_google_auto_sync']),'bool');
            adm_set_setting('sitemap_google_guardian_enabled',!empty($_POST['sitemap_google_guardian_enabled']),'bool');
            adm_set_setting('sitemap_google_sync_interval_hours',max(1,min(48,(int)($_POST['sitemap_google_sync_interval_hours']??6))),'int');
            adm_set_setting('sitemap_google_submit_cooldown_minutes',max(15,min(1440,(int)($_POST['sitemap_google_submit_cooldown_minutes']??60))),'int');
            adm_audit('sitemap_settings_saved','sitemap','settings',['ajax'=>true]);
            echo json_encode(['ok'=>true,'message'=>'Configurações do Sitemap Guardian atualizadas.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            exit;
        }

        if($action==='rebuild_sitemap'){
            $r=adm_sitemap_rebuild(true,'manual-ajax');
            $guardian=adm_sitemap_guardian_run(true,false,'manual-ajax');
            adm_audit('sitemap_rebuilt','sitemap','index',[
                'total'=>$r['total']??0,
                'files'=>$r['files']??0,
                'guardian_submitted'=>!empty($guardian['submitted']),
                'index_hash'=>$r['index_hash']??'',
                'ajax'=>true,
            ]);
            echo json_encode([
                'ok'=>empty($guardian['error']),
                'message'=>!empty($guardian['error'])
                    ? 'Sitemap regenerado, mas o Guardian retornou: '.(string)$guardian['error']
                    : 'Sitemap regenerado e Guardian verificado.',
                'result'=>['sitemap'=>$r,'guardian'=>$guardian],
                'refresh'=>true,
            ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            exit;
        }

        if($action==='submit_sitemap_google'){
            $r=adm_sitemap_rebuild(false,'manual-submit-ajax');
            $guardian=adm_sitemap_guardian_run(true,true,'manual-submit-ajax');
            $url=adm_sitemap_public_url('sitemap.xml');
            adm_audit('sitemap_submitted_google','sitemap',$url,[
                'submitted'=>!empty($guardian['submitted']),
                'reason'=>$guardian['submit_reason']??'manual_force',
                'hash'=>$guardian['local_hash']??'',
                'ajax'=>true,
            ]);
            if(!empty($guardian['error'])) throw new RuntimeException('Guardian não conseguiu enviar: '.(string)$guardian['error']);
            echo json_encode([
                'ok'=>true,
                'message'=>'Sitemap enviado ao Google e vinculado à versão local atual.',
                'result'=>['sitemap'=>$r,'guardian'=>$guardian],
                'refresh'=>true,
            ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            exit;
        }

        $guardian=adm_sitemap_guardian_run(true,false,'manual-status-ajax');
        $url=adm_sitemap_public_url('sitemap.xml');
        adm_audit('sitemap_google_status_synced','sitemap',$url,[
            'submitted'=>!empty($guardian['submitted']),
            'status_checked'=>!empty($guardian['status_checked']),
            'reason'=>$guardian['submit_reason']??'',
            'ajax'=>true,
        ]);
        if(!empty($guardian['error'])) throw new RuntimeException('Falha na verificação do Search Console: '.(string)$guardian['error']);
        echo json_encode([
            'ok'=>true,
            'message'=>!empty($guardian['submitted'])
                ? 'Guardian detectou divergência e enviou automaticamente a versão atual ao Google.'
                : 'Sitemap local e Search Console verificados.',
            'result'=>['guardian'=>$guardian],
            'refresh'=>true,
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if(in_array($action,['social_save_post','social_schedule_post','social_publish_now'],true)){
        $workspaceId=(int)($_POST['workspace_id']??0);
        $postId=(int)($_POST['post_id']??0);
        if(!adm_social_workspace($workspaceId))throw new RuntimeException('Workspace social inválido.');
        if($postId<=0)throw new RuntimeException('Post social inválido.');

        adm_social_post_save($workspaceId,$postId,$_POST);

        if($action==='social_save_post'){
            echo json_encode(['ok'=>true,'message'=>'Rascunho salvo sem recarregar a página.','post_id'=>$postId],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            exit;
        }

        $channels=array_keys(array_filter($_POST['channels']??[]));
        if($action==='social_schedule_post'){
            $jobId=adm_social_queue_publish($workspaceId,$postId,$channels,(string)($_POST['scheduled_at']??''),false);
            echo json_encode(['ok'=>true,'message'=>'Conteúdo aprovado/agendado. Acompanhe o progresso neste card.','post_id'=>$postId,'job_id'=>$jobId],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            exit;
        }

        $jobId=adm_social_queue_publish($workspaceId,$postId,$channels,'',true);
        $awake=adm_operation_wake_worker($jobId);
        adm_audit('social_publish_now_requested','social_post',(string)$postId,['job_id'=>$jobId,'worker_wake'=>$awake,'ajax'=>true]);
        echo json_encode([
            'ok'=>true,
            'message'=>$awake?'Publicação iniciada agora.':'Publicação priorizada; o Worker assumirá em seguida.',
            'post_id'=>$postId,
            'job_id'=>$jobId,
            'worker_wake'=>$awake,
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    throw new RuntimeException('Ação AJAX não reconhecida.');
}catch(Throwable $e){
    http_response_code(400);
    adm_log('AJAX_OPERATION_ERROR',['action'=>$action,'error'=>$e->getMessage()]);
    echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
