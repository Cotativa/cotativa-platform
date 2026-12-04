<?php

declare(strict_types=1);

/**
 * DOT Queue Ownership / Supervisor Multi-Agent Dispatcher v4.15.0
 *
 * The existing jobs table remains the single source of truth.
 * The dispatcher only assigns ownership and supervision metadata.
 * Workers still execute the jobs reliably in the background.
 */

function adm_dot_dispatch_agent_catalog(): array
{
    return [
        'dot-manager'=>[
            'name'=>'Gerente Dot',
            'role'=>'Gerência',
            'station'=>'manager',
            'specialty'=>'Supervisão, distribuição e controle da fila',
            'fallback'=>null,
        ],

        // Operações
        'dot-primary'=>[
            'name'=>'Dot Operações · Coordenação',
            'role'=>'Operações',
            'station'=>'operations',
            'specialty'=>'Coordenação operacional',
            'fallback'=>null,
        ],
        'dot-operations-monitor'=>[
            'name'=>'Dot Operações · Monitoramento',
            'role'=>'Operações',
            'station'=>'operations',
            'specialty'=>'Saúde, checks e observabilidade',
            'fallback'=>'dot-primary',
        ],
        'dot-operations-autopilot'=>[
            'name'=>'Dot Operações · Autopilot',
            'role'=>'Operações',
            'station'=>'operations',
            'specialty'=>'Autopilot e recuperação',
            'fallback'=>'dot-primary',
        ],

        // Social
        'dot-social'=>[
            'name'=>'Dot Social · Publicação',
            'role'=>'Social',
            'station'=>'social',
            'specialty'=>'Publicação e distribuição social',
            'fallback'=>'dot-primary',
        ],
        'dot-social-designer'=>[
            'name'=>'Dot Social · Design',
            'role'=>'Social',
            'station'=>'social',
            'specialty'=>'Criativos e assets sociais',
            'fallback'=>'dot-social',
        ],

        // Conteúdo
        'dot-content'=>[
            'name'=>'Dot Conteúdo · Editorial',
            'role'=>'Conteúdo',
            'station'=>'content',
            'specialty'=>'Redação, DNA e editorial',
            'fallback'=>'dot-primary',
        ],
        'dot-content-video'=>[
            'name'=>'Dot Conteúdo · Vídeo',
            'role'=>'Conteúdo',
            'station'=>'content',
            'specialty'=>'Produção de vídeo',
            'fallback'=>'dot-content',
        ],
        'dot-content-image'=>[
            'name'=>'Dot Conteúdo · Imagem',
            'role'=>'Conteúdo',
            'station'=>'content',
            'specialty'=>'Produção de imagens',
            'fallback'=>'dot-content',
        ],

        // SEO & Google
        'dot-seo'=>[
            'name'=>'Dot SEO · Indexação',
            'role'=>'SEO & Google',
            'station'=>'seo',
            'specialty'=>'Search Console, indexação e inspeção',
            'fallback'=>'dot-primary',
        ],
        'dot-seo-audit'=>[
            'name'=>'Dot SEO · Auditoria',
            'role'=>'SEO & Google',
            'station'=>'seo',
            'specialty'=>'Auditoria, schema e similaridade',
            'fallback'=>'dot-seo',
        ],
        'dot-seo-links'=>[
            'name'=>'Dot SEO · Links',
            'role'=>'SEO & Google',
            'station'=>'seo',
            'specialty'=>'Links internos e arquitetura',
            'fallback'=>'dot-seo',
        ],

        // Engenharia
        'dot-engineering'=>[
            'name'=>'Dot Engenharia · Deploy',
            'role'=>'Engenharia',
            'station'=>'engineering',
            'specialty'=>'Deploy, release e migração',
            'fallback'=>'dot-primary',
        ],
        'dot-engineering-infra'=>[
            'name'=>'Dot Engenharia · Infra',
            'role'=>'Engenharia',
            'station'=>'engineering',
            'specialty'=>'GitHub, backup e infraestrutura',
            'fallback'=>'dot-engineering',
        ],
    ];
}

function adm_dot_dispatch_owner_for_type(string $type): array
{
    $type=strtolower(trim($type));
    $agent='dot-primary';

    // Social
    if(
        $type==='social_image_autopilot'
        || str_contains($type,'social_assets_repair')
        || str_contains($type,'social_creative')
        || str_contains($type,'creative_asset')
    ){
        $agent='dot-social-designer';
    }elseif(
        $type==='social_publish'
        || str_contains($type,'social_distribute')
        || str_contains($type,'youtube')
        || str_contains($type,'instagram')
        || str_contains($type,'facebook')
        || str_starts_with($type,'social_')
    ){
        $agent='dot-social';

    // Conteúdo
    }elseif(
        $type==='radar_video_generate'
        || str_contains($type,'video_generate')
        || str_contains($type,'video_render')
    ){
        $agent='dot-content-video';
    }elseif(
        $type==='radar_image_generate'
        || str_contains($type,'image_generate')
    ){
        $agent='dot-content-image';
    }elseif(
        str_contains($type,'radar_generate')
        || str_contains($type,'editorial')
        || $type==='gemini_category_dna'
        || $type==='gemini_editorial_segment'
        || $type==='gemini_segment_review'
        || str_contains($type,'content')
    ){
        $agent='dot-content';

    // SEO & Google
    }elseif(
        str_contains($type,'internal_links')
        || str_contains($type,'internal_link')
    ){
        $agent='dot-seo-links';
    }elseif(
        $type==='seo_local_audit'
        || str_contains($type,'similarity')
        || str_contains($type,'schema')
        || str_contains($type,'seo_audit')
    ){
        $agent='dot-seo-audit';
    }elseif(
        str_contains($type,'seo')
        || str_contains($type,'url_inspection')
        || str_contains($type,'search_console')
        || str_contains($type,'sitemap')
        || str_contains($type,'index')
        || str_contains($type,'google_business')
        || str_contains($type,'gbp')
    ){
        $agent='dot-seo';

    // Engenharia
    }elseif(
        str_contains($type,'github')
        || str_contains($type,'backup')
        || str_contains($type,'infrastructure')
        || str_contains($type,'infra_')
    ){
        $agent='dot-engineering-infra';
    }elseif(
        str_contains($type,'deploy')
        || str_contains($type,'release')
        || str_contains($type,'migration')
    ){
        $agent='dot-engineering';

    // Operações
    }elseif(
        $type==='system_health'
        || $type==='gemini_healthcheck'
        || str_contains($type,'healthcheck')
        || str_contains($type,'watchdog')
        || str_contains($type,'observability')
    ){
        $agent='dot-operations-monitor';
    }elseif(
        str_starts_with($type,'autopilot_')
        || str_contains($type,'recovery')
        || str_contains($type,'repair_queue')
    ){
        $agent='dot-operations-autopilot';
    }

    $catalog=adm_dot_dispatch_agent_catalog();
    return ['agent_key'=>$agent]+($catalog[$agent]??$catalog['dot-primary']);
}

function adm_dot_dispatch_agent_enabled(string $agentKey): bool
{
    if($agentKey==='dot-primary') return true;
    try{
        $st=adm_db()->prepare("SELECT enabled FROM dot_agents WHERE agent_key=? LIMIT 1");
        $st->execute([$agentKey]);
        return (bool)$st->fetchColumn();
    }catch(Throwable){
        return false;
    }
}

function adm_dot_dispatch_resolve_owner(string $type): array
{
    $catalog=adm_dot_dispatch_agent_catalog();
    $owner=adm_dot_dispatch_owner_for_type($type);
    $key=(string)($owner['agent_key']??'dot-primary');
    $visited=[];

    while($key!=='' && !isset($visited[$key])){
        $visited[$key]=true;
        if($key==='dot-primary' || adm_dot_dispatch_agent_enabled($key)){
            return ['agent_key'=>$key]+($catalog[$key]??$catalog['dot-primary']);
        }
        $fallback=(string)($catalog[$key]['fallback']??'dot-primary');
        $key=$fallback!==''?$fallback:'dot-primary';
    }

    return ['agent_key'=>'dot-primary']+$catalog['dot-primary'];
}

function adm_dot_dispatch_assign_job(int $jobId): ?array
{
    if($jobId<=0) return null;

    try{
        $st=adm_db()->prepare("SELECT id,type,status,COALESCE(assigned_agent_key,'') assigned_agent_key
            FROM jobs WHERE id=? LIMIT 1");
        $st->execute([$jobId]);
        $job=$st->fetch();
        if(!$job) return null;

        $existing=trim((string)($job['assigned_agent_key']??''));
        if($existing!==''){
            $catalog=adm_dot_dispatch_agent_catalog();
            return ['agent_key'=>$existing]+($catalog[$existing]??[
                'name'=>$existing,'role'=>'Operações','station'=>'operations'
            ]);
        }

        $owner=adm_dot_dispatch_resolve_owner((string)$job['type']);
        $up=adm_db()->prepare("UPDATE jobs
            SET assigned_agent_key=?,assigned_by_agent_key='dot-manager',assigned_at=NOW(),updated_at=NOW()
            WHERE id=? AND (assigned_agent_key IS NULL OR assigned_agent_key='')");
        $up->execute([(string)$owner['agent_key'],$jobId]);

        if((int)$up->rowCount()>0){
            adm_log('DOT_JOB_ASSIGNED',[
                'job_id'=>$jobId,
                'type'=>(string)$job['type'],
                'agent_key'=>(string)$owner['agent_key'],
                'assigned_by'=>'dot-manager',
            ]);
        }
        return $owner;
    }catch(Throwable $e){
        adm_log('DOT_JOB_ASSIGN_ERROR',['job_id'=>$jobId,'error'=>$e->getMessage()]);
        return null;
    }
}

function adm_dot_dispatch_pending(int $limit=120,?string $lane=null): array
{
    $limit=max(1,min(500,$limit));
    $laneClause=match($lane){
        'social'=>" AND type='social_publish'",
        'media'=>" AND type IN ('radar_video_generate','radar_image_generate','social_image_autopilot')",
        'central'=>" AND type NOT IN ('social_publish','radar_video_generate','radar_image_generate','social_image_autopilot')",
        default=>'',
    };

    try{
        $rows=adm_db()->query("SELECT id,type
            FROM jobs
            WHERE status IN ('pending','retry','processing')
              AND (assigned_agent_key IS NULL OR assigned_agent_key='')
              ".$laneClause."
            ORDER BY
              CASE status WHEN 'processing' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END,
              priority ASC,id ASC
            LIMIT ".$limit)->fetchAll()?:[];
    }catch(Throwable $e){
        return ['assigned'=>0,'checked'=>0,'error'=>$e->getMessage()];
    }

    $assigned=0;$byAgent=[];
    foreach($rows as $row){
        $owner=adm_dot_dispatch_assign_job((int)$row['id']);
        if(!$owner) continue;
        $assigned++;
        $key=(string)$owner['agent_key'];
        $byAgent[$key]=(int)($byAgent[$key]??0)+1;
    }

    if($assigned>0){
        adm_log('DOT_MANAGER_DISPATCH',[
            'assigned'=>$assigned,
            'lane'=>$lane,
            'by_agent'=>$byAgent,
        ]);
    }

    return ['assigned'=>$assigned,'checked'=>count($rows),'by_agent'=>$byAgent];
}

function adm_dot_supervisor_action(string $operation,int $jobId=0): array
{
    $operation=strtolower(trim($operation));

    if($operation==='dispatch'){
        $result=adm_dot_dispatch_pending(120,null);
        adm_log('DOT_SUPERVISOR_ACTION',[
            'operation'=>'dispatch',
            'assigned'=>(int)($result['assigned']??0),
            'checked'=>(int)($result['checked']??0),
        ]);
        return [
            'ok'=>true,
            'message'=>'Gerente Dot revisou e distribuiu a fila.',
            'result'=>$result,
        ];
    }

    if($jobId<=0){
        return ['ok'=>false,'message'=>'Selecione uma tarefa válida.'];
    }

    try{
        $db=adm_db();
        $st=$db->prepare("SELECT id,type,status,priority,COALESCE(assigned_agent_key,'') assigned_agent_key
            FROM jobs WHERE id=? LIMIT 1");
        $st->execute([$jobId]);
        $job=$st->fetch();
        if(!$job) return ['ok'=>false,'message'=>'Tarefa não encontrada.'];

        $status=(string)($job['status']??'');
        $type=(string)($job['type']??'');

        if($operation==='prioritize'){
            if(!in_array($status,['pending','retry','processing'],true)){
                return ['ok'=>false,'message'=>'Esta tarefa não está em uma fila ativa.'];
            }
            $db->prepare("UPDATE jobs SET priority=0,updated_at=NOW() WHERE id=?")->execute([$jobId]);
            adm_log('DOT_SUPERVISOR_ACTION',[
                'operation'=>'prioritize','job_id'=>$jobId,'type'=>$type,'status'=>$status
            ]);
            return ['ok'=>true,'message'=>'Tarefa #'.$jobId.' colocada no topo da prioridade.'];
        }

        if($operation==='redistribute'){
            if(!in_array($status,['pending','retry'],true)){
                return ['ok'=>false,'message'=>'Só é seguro redistribuir tarefas aguardando ou em retry.'];
            }
            $db->prepare("UPDATE jobs
                SET assigned_agent_key=NULL,assigned_by_agent_key=NULL,assigned_at=NULL,updated_at=NOW()
                WHERE id=?")->execute([$jobId]);
            $owner=adm_dot_dispatch_assign_job($jobId);
            adm_log('DOT_SUPERVISOR_ACTION',[
                'operation'=>'redistribute','job_id'=>$jobId,'type'=>$type,
                'agent_key'=>(string)($owner['agent_key']??'')
            ]);
            return [
                'ok'=>true,
                'message'=>'Tarefa #'.$jobId.' redistribuída para '.(string)($owner['name']??'o especialista responsável').'.',
                'owner'=>$owner,
            ];
        }

        if($operation==='retry_now'){
            if(!in_array($status,['retry','failed'],true)){
                return ['ok'=>false,'message'=>'Esta tarefa não está em retry ou falha.'];
            }
            $db->prepare("UPDATE jobs
                SET status='retry',run_after=NOW(),updated_at=NOW()
                WHERE id=?")->execute([$jobId]);
            if(trim((string)($job['assigned_agent_key']??''))==='') adm_dot_dispatch_assign_job($jobId);
            adm_log('DOT_SUPERVISOR_ACTION',[
                'operation'=>'retry_now','job_id'=>$jobId,'type'=>$type,'from_status'=>$status
            ]);
            return ['ok'=>true,'message'=>'Tarefa #'.$jobId.' liberada para nova tentativa agora.'];
        }

        return ['ok'=>false,'message'=>'Ação do supervisor não reconhecida.'];
    }catch(Throwable $e){
        adm_log('DOT_SUPERVISOR_ACTION_ERROR',[
            'operation'=>$operation,'job_id'=>$jobId,'error'=>$e->getMessage()
        ]);
        return ['ok'=>false,'message'=>'Não foi possível executar a ação do supervisor.'];
    }
}

function adm_dot_dispatch_workloads(): array
{
    $catalog=adm_dot_dispatch_agent_catalog();
    $out=[];
    foreach($catalog as $key=>$agent){
        if($key==='dot-manager') continue;
        $out[$key]=[
            'agent_key'=>$key,
            'name'=>$agent['name'],
            'role'=>$agent['role'],
            'station'=>$agent['station'],
            'active_count'=>0,
            'processing_count'=>0,
            'pending_count'=>0,
            'retry_count'=>0,
            'current'=>null,
        ];
    }

    try{
        $rows=adm_db()->query("SELECT id,type,status,priority,run_after,last_error,
            COALESCE(progress_percent,0) progress_percent,
            COALESCE(progress_stage,'') progress_stage,
            COALESCE(progress_message,'') progress_message,
            COALESCE(assigned_agent_key,'') assigned_agent_key,
            assigned_by_agent_key,assigned_at,locked_at,updated_at
            FROM jobs
            WHERE assigned_agent_key IS NOT NULL
              AND assigned_agent_key<>''
              AND status IN ('processing','pending','retry')
            ORDER BY
              CASE status WHEN 'processing' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END,
              priority ASC,run_after ASC,id ASC")->fetchAll()?:[];

        foreach($rows as $row){
            $key=(string)$row['assigned_agent_key'];
            if(!isset($out[$key])){
                $base=$catalog[$key]??[
                    'name'=>$key,'role'=>'Operações','station'=>'operations'
                ];
                $out[$key]=[
                    'agent_key'=>$key,
                    'name'=>$base['name'],
                    'role'=>$base['role'],
                    'station'=>$base['station'],
                    'active_count'=>0,
                    'processing_count'=>0,
                    'pending_count'=>0,
                    'retry_count'=>0,
                    'current'=>null,
                ];
            }

            $status=(string)$row['status'];
            $out[$key]['active_count']++;
            if(isset($out[$key][$status.'_count'])) $out[$key][$status.'_count']++;

            if($out[$key]['current']===null){
                $label=function_exists('adm_operation_label')
                    ?adm_operation_label((string)$row['type'])
                    :ucwords(str_replace('_',' ',(string)$row['type']));
                $out[$key]['current']=[
                    'id'=>(int)$row['id'],
                    'type'=>(string)$row['type'],
                    'label'=>$label,
                    'status'=>$status,
                    'progress'=>(int)$row['progress_percent'],
                    'stage'=>(string)$row['progress_stage'],
                    'message'=>(string)$row['progress_message'],
                    'last_error'=>(string)$row['last_error'],
                    'run_after'=>(string)$row['run_after'],
                    'assigned_at'=>(string)($row['assigned_at']??''),
                    'assigned_by'=>(string)($row['assigned_by_agent_key']??'dot-manager'),
                ];
            }
        }
    }catch(Throwable $e){
        adm_log('DOT_WORKLOAD_SNAPSHOT_ERROR',['error'=>$e->getMessage()]);
    }

    return $out;
}

function adm_dot_dispatch_task_owner_label(string $agentKey): string
{
    $catalog=adm_dot_dispatch_agent_catalog();
    return (string)($catalog[$agentKey]['name']??$agentKey);
}
