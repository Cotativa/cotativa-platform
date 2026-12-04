<?php

declare(strict_types=1);

require_once __DIR__.'/dot_dispatcher.php';

/**
 * DOT — funcionário digital da Cotativa.
 *
 * Esta primeira camada é deliberadamente observável:
 * o escritório só exibe trabalho que existe de verdade no banco/logs.
 * O chat usa IA apenas quando o operador fala com o Dot.
 */

function adm_dot_role_for_type(string $type): string
{
    $type=strtolower(trim($type));
    if(str_contains($type,'social')||str_contains($type,'youtube')||str_contains($type,'instagram')||str_contains($type,'facebook')) return 'Social';
    if(str_contains($type,'radar_video')||str_contains($type,'radar_image')||str_contains($type,'radar_generate')||str_contains($type,'editorial')||str_contains($type,'content')||str_contains($type,'category_dna')) return 'Conteúdo';
    if(
        str_contains($type,'seo')||str_contains($type,'inspection')||str_contains($type,'search_console')||
        str_contains($type,'sitemap')||str_contains($type,'index')||str_contains($type,'schema')||
        str_contains($type,'similarity')||str_contains($type,'internal_links')||str_contains($type,'google_business')||
        str_contains($type,'gbp')
    ) return 'SEO & Google';
    if(str_contains($type,'deploy')||str_contains($type,'release')||str_contains($type,'github')||str_contains($type,'backup')||str_contains($type,'migration')) return 'Engenharia';
    if(str_contains($type,'gemini')||str_contains($type,'ai_')) return 'Inteligência';
    return 'Operações';
}

function adm_dot_role_label(string $role): string
{
    return match($role){
        'Social'=>'Dot · Social',
        'Conteúdo'=>'Dot · Conteúdo',
        'SEO & Google'=>'Dot · SEO & Google',
        'Engenharia'=>'Dot · Engenharia',
        'Inteligência'=>'Dot · Inteligência',
        default=>'Dot · Operações',
    };
}

function adm_dot_station_for_role(string $role): string
{
    return match($role){
        'Social'=>'social',
        'Conteúdo'=>'content',
        'SEO & Google'=>'seo',
        'Engenharia'=>'engineering',
        'Inteligência'=>'operations',
        default=>'operations',
    };
}

function adm_dot_station_label(string $station): string
{
    return match($station){
        'social'=>'Social',
        'content'=>'Conteúdo',
        'seo'=>'SEO & Google',
        'engineering'=>'Engenharia',
        default=>'Operações',
    };
}

function adm_dot_status_label(string $status): string
{
    return match($status){
        'working'=>'Trabalhando',
        'waiting_user'=>'Aguardando você',
        'monitoring'=>'Monitorando',
        default=>'Ocioso',
    };
}

function adm_dot_task_board(array $operations,array $attention,int $limit=8): array
{
    $limit=max(1,min(16,$limit));
    $items=[];
    foreach($operations as $op){
        $type=(string)($op['type']??'');
        $role=adm_dot_role_for_type($type);
        $status=(string)($op['status']??'pending');
        $label=trim((string)($op['stage']??$op['label']??$type));
        $message=trim((string)($op['message']??$op['last_error']??''));
        $progress=(int)($op['progress_percent']??$op['progress']??0);
        $agentKey=trim((string)($op['assigned_agent_key']??''));
        if($agentKey===''){
            $owner=adm_dot_dispatch_owner_for_type($type);
            $agentKey=(string)($owner['agent_key']??'dot-primary');
        }
        $items[]=[
            'id'=>(int)($op['id']??0),
            'type'=>$type,
            'role'=>$role,
            'agent_id'=>$agentKey,
            'agent_name'=>adm_dot_dispatch_task_owner_label($agentKey),
            'status'=>$status,
            'label'=>$label!==''?$label:($type!==''?$type:'Tarefa Cotativa'),
            'message'=>$message,
            'progress'=>max(0,min(100,$progress)),
            'priority'=>(int)($op['priority']??100),
        ];
        if(count($items)>=$limit) break;
    }

    if(count($items)<$limit){
        foreach($attention as $a){
            $items[]=[
                'id'=>0,
                'type'=>'attention',
                'role'=>'Gerência',
                'status'=>'attention',
                'label'=>trim((string)($a['label']??'Atenção')),
                'message'=>trim((string)($a['detail']??'')),
                'progress'=>0,
            ];
            if(count($items)>=$limit) break;
        }
    }
    return $items;
}

function adm_dot_behavior_for_status(string $status,string $station,string $role=''): array
{
    $status=strtolower(trim($status));
    $station=$station!==''?$station:'operations';

    if($status==='working'){
        return [
            'mode'=>'working',
            'destination'=>$station,
            'animation'=>'typing',
            'seat_lock'=>true,
            'label'=>'Executando tarefa',
        ];
    }
    if($status==='waiting_user'){
        return [
            'mode'=>'waiting',
            'destination'=>'director_wait',
            'animation'=>'waiting',
            'label'=>'Aguardando diretor',
        ];
    }
    if($status==='monitoring'){
        return [
            'mode'=>'working',
            'destination'=>$station,
            'animation'=>'desk-review',
            'seat_lock'=>true,
            'label'=>'Monitorando na estação',
        ];
    }
    if($role==='Gerência'&&$status!=='reserved'){
        return [
            'mode'=>'supervising',
            'destination'=>'manager',
            'animation'=>'review',
            'label'=>'Supervisionando equipe',
        ];
    }
    return [
        'mode'=>'idle',
        'destination'=>$station,
        'animation'=>'idle',
        'label'=>'Disponível',
    ];
}

function adm_dot_agents_registry(): array
{
    if(!adm_table_exists('dot_agents')){
        return [];
    }
    try{
        $rows=adm_db()->query("SELECT agent_key,name,role,station_key,supervisor_key,status,enabled,autonomy_level,
            capabilities_json,meta_json FROM dot_agents ORDER BY enabled DESC,id ASC")->fetchAll()?:[];
        $out=[];
        foreach($rows as $row){
            $out[]=[
                'id'=>(string)($row['agent_key']??''),
                'name'=>(string)($row['name']??''),
                'role'=>(string)($row['role']??''),
                'station'=>(string)($row['station_key']??'operations'),
                'supervisor_id'=>(string)($row['supervisor_key']??'')?:null,
                'status'=>(string)($row['status']??'reserved'),
                'enabled'=>(bool)($row['enabled']??false),
                'autonomy'=>(int)($row['autonomy_level']??1),
                'capabilities'=>json_decode((string)($row['capabilities_json']??'[]'),true)?:[],
                'meta'=>json_decode((string)($row['meta_json']??'[]'),true)?:[],
            ];
        }
        return $out;
    }catch(Throwable $e){
        adm_log('DOT_AGENTS_REGISTRY_ERROR',['error'=>$e->getMessage()]);
        return [];
    }
}

function adm_dot_office_blueprint(): array
{
    return [
        'version'=>'office-engine-3-cinematic',
        'zones'=>[
            ['key'=>'manager','label'=>'Gerência','capacity'=>1,'kind'=>'manager','reserved'=>false],
            ['key'=>'operations','label'=>'Operações','capacity'=>3,'kind'=>'department'],
            ['key'=>'social','label'=>'Social','capacity'=>2,'kind'=>'department'],
            ['key'=>'content','label'=>'Conteúdo','capacity'=>3,'kind'=>'department'],
            ['key'=>'seo','label'=>'SEO & Google','capacity'=>3,'kind'=>'department'],
            ['key'=>'engineering','label'=>'Engenharia','capacity'=>2,'kind'=>'department'],
            ['key'=>'control_tv','label'=>'Central de Tarefas','capacity'=>0,'kind'=>'control'],
        ],
        'circulation'=>[
            'central_aisle'=>true,
            'manager_access'=>true,
            'cross_aisle'=>true,
            'navmesh'=>'office-engine-2',
            'nodes'=>20,
            'main_corridor_m'=>1.2,
            'side_corridor_m'=>1.2,
            'access_corridor_m'=>[1.0,1.4],
            'spawn'=>'E1',
        ],
        'future_staffing'=>[
            ['id'=>'dot-manager','name'=>'Gerente Dot','role'=>'Gerência','station'=>'manager','status'=>'supervising','enabled'=>true,'supervisor_id'=>null,'meta'=>['seat_index'=>0,'tablet'=>true,'control_tv'=>true]],

            ['id'=>'dot-primary','name'=>'Dot Operações · Coordenação','role'=>'Operações','station'=>'operations','status'=>'active','enabled'=>true,'supervisor_id'=>'dot-manager','meta'=>['seat_index'=>0]],
            ['id'=>'dot-operations-monitor','name'=>'Dot Operações · Monitoramento','role'=>'Operações','station'=>'operations','status'=>'active','enabled'=>true,'supervisor_id'=>'dot-manager','meta'=>['seat_index'=>1]],
            ['id'=>'dot-operations-autopilot','name'=>'Dot Operações · Autopilot','role'=>'Operações','station'=>'operations','status'=>'active','enabled'=>true,'supervisor_id'=>'dot-manager','meta'=>['seat_index'=>2]],

            ['id'=>'dot-social','name'=>'Dot Social · Publicação','role'=>'Social','station'=>'social','status'=>'active','enabled'=>true,'supervisor_id'=>'dot-manager','meta'=>['seat_index'=>0]],
            ['id'=>'dot-social-designer','name'=>'Dot Social · Design','role'=>'Social','station'=>'social','status'=>'active','enabled'=>true,'supervisor_id'=>'dot-manager','meta'=>['seat_index'=>1]],

            ['id'=>'dot-content','name'=>'Dot Conteúdo · Editorial','role'=>'Conteúdo','station'=>'content','status'=>'active','enabled'=>true,'supervisor_id'=>'dot-manager','meta'=>['seat_index'=>0]],
            ['id'=>'dot-content-video','name'=>'Dot Conteúdo · Vídeo','role'=>'Conteúdo','station'=>'content','status'=>'active','enabled'=>true,'supervisor_id'=>'dot-manager','meta'=>['seat_index'=>1]],
            ['id'=>'dot-content-image','name'=>'Dot Conteúdo · Imagem','role'=>'Conteúdo','station'=>'content','status'=>'active','enabled'=>true,'supervisor_id'=>'dot-manager','meta'=>['seat_index'=>2]],

            ['id'=>'dot-seo','name'=>'Dot SEO · Indexação','role'=>'SEO & Google','station'=>'seo','status'=>'active','enabled'=>true,'supervisor_id'=>'dot-manager','meta'=>['seat_index'=>0]],
            ['id'=>'dot-seo-audit','name'=>'Dot SEO · Auditoria','role'=>'SEO & Google','station'=>'seo','status'=>'active','enabled'=>true,'supervisor_id'=>'dot-manager','meta'=>['seat_index'=>1]],
            ['id'=>'dot-seo-links','name'=>'Dot SEO · Links','role'=>'SEO & Google','station'=>'seo','status'=>'active','enabled'=>true,'supervisor_id'=>'dot-manager','meta'=>['seat_index'=>2]],

            ['id'=>'dot-engineering','name'=>'Dot Engenharia · Deploy','role'=>'Engenharia','station'=>'engineering','status'=>'active','enabled'=>true,'supervisor_id'=>'dot-manager','meta'=>['seat_index'=>0]],
            ['id'=>'dot-engineering-infra','name'=>'Dot Engenharia · Infra','role'=>'Engenharia','station'=>'engineering','status'=>'active','enabled'=>true,'supervisor_id'=>'dot-manager','meta'=>['seat_index'=>1]],
        ],
    ];
}

function adm_dot_current_operation(array $operations): ?array
{
    foreach($operations as $op){
        if((string)($op['status']??'')==='processing') return $op;
    }
    foreach($operations as $op){
        if(in_array((string)($op['status']??''),['pending','retry'],true)) return $op;
    }
    return $operations[0]??null;
}

function adm_dot_chat_history(int $limit=12): array
{
    if(!adm_table_exists('dot_messages')) return [];
    $limit=max(1,min(50,$limit));
    try{
        $rows=adm_db()->query("SELECT id,direction,message,intent,risk,model,created_at
          FROM dot_messages ORDER BY id DESC LIMIT ".$limit)->fetchAll()?:[];
        return array_reverse($rows);
    }catch(Throwable){
        return [];
    }
}

function adm_dot_store_message(string $direction,string $message,array $meta=[]): int
{
    if(!adm_table_exists('dot_messages')) return 0;
    $direction=in_array($direction,['user','dot','system'],true)?$direction:'system';
    $message=mb_substr(trim($message),0,20000);
    if($message==='') return 0;
    try{
        $u=adm_user();
        adm_db()->prepare("INSERT INTO dot_messages
          (user_id,direction,message,intent,risk,model,meta_json,created_at)
          VALUES(?,?,?,?,?,?,?,NOW())")->execute([
            (int)($u['id']??0)?:null,
            $direction,
            $message,
            mb_substr((string)($meta['intent']??''),0,80),
            mb_substr((string)($meta['risk']??''),0,24),
            mb_substr((string)($meta['model']??''),0,120),
            json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        ]);
        return (int)adm_db()->lastInsertId();
    }catch(Throwable $e){
        adm_log('DOT_MESSAGE_STORE_ERROR',['error'=>$e->getMessage()]);
        return 0;
    }
}

function adm_dot_snapshot(): array
{
    // The DOT snapshot is read-only. Task assignment belongs to cron/worker.php
    // or an explicitly authorized supervisor action, never a GET/poll request.

    $live=function_exists('adm_live_ops_summary')?adm_live_ops_summary():[];
    $automation=$live['automation']??[];
    $operations=$live['operations']??[];
    $integrations=$live['integrations']??[];
    $attention=$live['attention']??[];
    $workloads=adm_dot_dispatch_workloads();

    $manual=(int)($automation['manual_exceptions']??0);
    $pending=(int)($automation['pending']??0);
    $retry=(int)($automation['retry']??0);
    $hasRunning=false;
    foreach($operations as $op){
        if((string)($op['status']??'')==='processing'){$hasRunning=true;break;}
    }

    $timeline=[];
    if(function_exists('adm_live_ops_matrix_events')){
        try{$timeline=array_slice(adm_live_ops_matrix_events(24),0,12);}catch(Throwable){}
    }

    $doneToday=(int)($automation['done_24h']??0);
    $success=(float)($automation['success_24h']??0);
    $autonomy=max(1,min(5,(int)adm_setting('dot_autonomy_level',2)));
    $zeroCost=(bool)adm_setting('dot_zero_cost_mode',true);

    $taskBoard=adm_dot_task_board($operations,$attention,8);
    $office=adm_dot_office_blueprint();
    $registry=adm_dot_agents_registry();
    if(!$registry){
        $registry=$office['future_staffing']??[];
    }

    $agents=[];
    $processingAgents=0;
    $ownedActiveJobs=0;
    foreach($registry as $agent){
        $id=(string)($agent['id']??'');
        $enabled=(bool)($agent['enabled']??($id==='dot-primary'));
        $catalog=adm_dot_dispatch_agent_catalog();
        $catalogAgent=$catalog[$id]??null;

        if($id==='dot-manager'){
            $priorityCount=count($attention);
            $ownedActiveJobs=array_sum(array_map(
                static fn($w)=>(int)($w['active_count']??0),
                $workloads
            ));
            $processingAgents=count(array_filter($workloads,static fn($w)=>(int)($w['processing_count']??0)>0));

            $agent['name']='Gerente Dot';
            $agent['role']='Gerência';
            $agent['station']='manager';
            $agent['status']='supervising';
            $agent['active']=true;
            $agent['enabled']=true;
            $agent['supervisor_id']=null;
            $agent['task']=$manual>0
                ?'Revisando aprovações e bloqueios'
                :($ownedActiveJobs>0
                    ?'Supervisionando '.$ownedActiveJobs.' tarefa(s) da equipe'
                    :'Equipe em ordem · aguardando novas tarefas');
            $managerAtControl=($manual>0||$priorityCount>0||$ownedActiveJobs>0);
            $agent['behavior']=[
                'mode'=>$managerAtControl?'supervising':'working',
                'destination'=>$managerAtControl?'manager_control':'manager',
                'animation'=>$managerAtControl?'review':'desk-review',
                'seat_lock'=>!$managerAtControl,
                'label'=>$manual>0?'Revisando aprovações':($managerAtControl?'Distribuindo e supervisionando':'Monitorando na gerência'),
            ];
            $agent['queue_depth']=$ownedActiveJobs;
            $agent['current_job_id']=0;
            $agents[]=$agent;
            continue;
        }

        if($catalogAgent){
            $agent['name']=(string)$catalogAgent['name'];
            $agent['role']=(string)$catalogAgent['role'];
            $agent['station']=(string)$catalogAgent['station'];
            $agent['specialty']=(string)($catalogAgent['specialty']??'');
        }

        $agent['enabled']=$enabled;
        $agent['active']=$enabled;
        $agent['supervisor_id']='dot-manager';
        $agent['autonomy']=(int)($agent['autonomy']??1);

        if(!$enabled){
            $agent['status']='reserved';
            $agent['task']='Vaga preparada';
            $agent['queue_depth']=0;
            $agent['current_job_id']=0;
            $agent['behavior']=[
                'mode'=>'reserved',
                'destination'=>(string)($agent['station']??'operations'),
                'animation'=>'none',
                'label'=>'Vaga preparada',
            ];
            $agents[]=$agent;
            continue;
        }

        $workload=$workloads[$id]??[
            'active_count'=>0,'processing_count'=>0,'pending_count'=>0,'retry_count'=>0,'current'=>null
        ];
        $current=$workload['current']??null;
        $agent['queue_depth']=(int)($workload['active_count']??0);
        $agent['processing_count']=(int)($workload['processing_count']??0);
        $agent['pending_count']=(int)($workload['pending_count']??0);
        $agent['retry_count']=(int)($workload['retry_count']??0);

        if(is_array($current)){
            $jobStatus=(string)($current['status']??'pending');
            $visualStatus=$jobStatus==='processing'?'working':'monitoring';
            $agent['status']=$visualStatus;
            $agent['task']=trim((string)($current['stage']??''))!==''?
                trim((string)$current['stage']):
                (string)($current['label']??'Tarefa atribuída');
            $agent['task_detail']=trim((string)($current['message']??''))!==''?
                trim((string)$current['message']):
                trim((string)($current['last_error']??''));
            $agent['current_job_id']=(int)($current['id']??0);
            $agent['progress']=(int)($current['progress']??0);
            $agent['job_type']=(string)($current['type']??'');
            $agent['job_status']=$jobStatus;
            $agent['assigned_at']=(string)($current['assigned_at']??'');
            $agent['assigned_by']=(string)($current['assigned_by']??'dot-manager');
            $agent['behavior']=adm_dot_behavior_for_status(
                $visualStatus,
                (string)($agent['station']??'operations'),
                (string)($agent['role']??'Operações')
            );
        }else{
            $agent['status']='idle';
            $agent['task']='Aguardando tarefa do Gerente Dot';
            $agent['task_detail']='Nenhum job ativo atribuído a este funcionário.';
            $agent['current_job_id']=0;
            $agent['progress']=0;
            $agent['job_type']='';
            $agent['job_status']='idle';
            $agent['assigned_at']='';
            $agent['assigned_by']='dot-manager';
            $agent['behavior']=adm_dot_behavior_for_status(
                'idle',
                (string)($agent['station']??'operations'),
                (string)($agent['role']??'Operações')
            );
        }

        $agents[]=$agent;
    }

    $primary=null;
    foreach($agents as $a){
        if((string)($a['id']??'')==='dot-primary'){$primary=$a;break;}
    }
    $primary=$primary?:[
        'name'=>'Dot Operações','status'=>'idle','role'=>'Operações','station'=>'operations',
        'task'=>'Aguardando tarefa do Gerente Dot','task_detail'=>'','autonomy'=>$autonomy
    ];

    $status=(string)($primary['status']??'idle');
    $role=(string)($primary['role']??'Operações');
    $station=(string)($primary['station']??'operations');
    $task=(string)($primary['task']??'Aguardando tarefa do Gerente Dot');
    $taskDetail=(string)($primary['task_detail']??'');

    $stations=[
        [
            'key'=>'manager',
            'label'=>'Gerência',
            'status'=>$ownedActiveJobs>0?'working':'monitoring',
            'detail'=>$ownedActiveJobs.' tarefa(s) distribuída(s) · '.$processingAgents.' funcionário(s) executando',
            'url'=>adm_url('dot'),
            'metrics'=>[
                ['label'=>'Distribuídas','value'=>$ownedActiveJobs],
                ['label'=>'Executando','value'=>$processingAgents],
                ['label'=>'Supervisor','value'=>'Gerente Dot'],
            ],
        ],
        [
            'key'=>'control_tv',
            'label'=>'Central de Tarefas',
            'status'=>$hasRunning?'working':'monitoring',
            'detail'=>$pending.' na fila · '.count($taskBoard).' itens no painel',
            'url'=>adm_url('jobs'),
            'metrics'=>[
                ['label'=>'Fila','value'=>$pending],
                ['label'=>'Retry','value'=>$retry],
                ['label'=>'Com dono','value'=>$ownedActiveJobs],
            ],
        ],
    ];

    foreach([
        ['operations','Operações',adm_url('jobs')],
        ['social','Social',adm_url('social-media')],
        ['content','Conteúdo',adm_url('radar')],
        ['seo','SEO & Google',adm_url('indexation')],
        ['engineering','Engenharia',adm_url('deploy-center')],
    ] as [$stationKey,$label,$url]){
        $departmentAgents=array_values(array_filter(
            $agents,
            static fn($a)=>(string)($a['station']??'')===$stationKey && !empty($a['enabled'])
        ));
        $departmentKeys=array_map(static fn($a)=>(string)($a['id']??''),$departmentAgents);

        $activeCount=0;$processingCount=0;$pendingCount=0;$retryCount=0;$current=null;
        foreach($departmentKeys as $agentKey){
            $w=$workloads[$agentKey]??[];
            $activeCount+=(int)($w['active_count']??0);
            $processingCount+=(int)($w['processing_count']??0);
            $pendingCount+=(int)($w['pending_count']??0);
            $retryCount+=(int)($w['retry_count']??0);
            if($current===null && is_array($w['current']??null)) $current=$w['current'];
        }

        $stations[]=[
            'key'=>$stationKey,
            'label'=>$label,
            'status'=>$processingCount>0?'working':($activeCount>0?'monitoring':'standby'),
            'detail'=>$activeCount.' atribuída(s) · '.count($departmentAgents).' funcionário(s) · '.($current?(string)($current['label']??'Em fila'):'sem tarefa ativa'),
            'url'=>$url,
            'metrics'=>[
                ['label'=>'Funcionários','value'=>count($departmentAgents)],
                ['label'=>'Fila','value'=>$activeCount],
                ['label'=>'Executando','value'=>$processingCount],
                ['label'=>'Pendentes','value'=>$pendingCount],
                ['label'=>'Retry','value'=>$retryCount],
            ],
            'agents'=>array_map(static fn($a)=>[
                'id'=>(string)($a['id']??''),
                'name'=>(string)($a['name']??''),
                'status'=>(string)($a['status']??'idle'),
                'queue_depth'=>(int)($a['queue_depth']??0),
                'current_job_id'=>(int)($a['current_job_id']??0),
                'task'=>(string)($a['task']??''),
                'specialty'=>(string)($a['specialty']??''),
            ],$departmentAgents),
        ];
    }

    $teamSummary=[
        'total'=>count($agents),
        'enabled'=>count(array_filter($agents,fn($a)=>!empty($a['enabled']))),
        'reserved'=>count(array_filter($agents,fn($a)=>empty($a['enabled']))),
        'manager_ready'=>true,
        'manager_active'=>true,
        'owned_jobs'=>$ownedActiveJobs,
        'processing_agents'=>$processingAgents,
    ];

    return [
        'server_time'=>adm_now(),
        'employee'=>[
            'name'=>(string)($primary['name']??'Dot Operações'),
            'title'=>'Funcionário digital da Cotativa',
            'status'=>$status,
            'status_label'=>adm_dot_status_label($status),
            'role'=>$role,
            'role_label'=>adm_dot_role_label($role),
            'task'=>$task,
            'task_detail'=>$taskDetail,
            'autonomy'=>$autonomy,
            'zero_cost'=>$zeroCost,
            'station'=>$station,
            'station_label'=>adm_dot_station_label($station),
            'current_job_id'=>(int)($primary['current_job_id']??0),
        ],
        'simulation'=>[
            'engine'=>'three-pathfinding-1.3.0',
            'policy_version'=>'3.0',
            'map_version'=>'approved-navigation-v2',
            'states'=>['idle','walking','going_to_work','working','going_to_meeting','meeting','going_to_break','break','supervising','waiting','reserved'],
            'meeting_idle_after_seconds'=>12,
            'individual_break_after_seconds'=>22,
            'meeting_min_agents'=>2,
            'meeting_max_agents'=>3,
            'meeting_duration_seconds'=>24,
            'meeting_cooldown_seconds'=>60,
            'resource_reservations'=>true,
            'corridor_pathfinding'=>true,
            'proximity_braking'=>true,
            'jobs_interrupt_idle'=>true,
            'staffing_mode'=>'office-engine-3',
            'personal_workstations'=>true,
            'queue_per_employee'=>true,
            'supervisor_tv'=>true,
            'supervisor_tablet'=>true,
            'supervisor_actions'=>['dispatch','prioritize','redistribute','retry_now'],
            'circulation_nodes'=>20,
            'corridor_width_m'=>1.2,
            'blocked_geometry'=>true,
            'route_rejoin_guard'=>false,
            'navmesh_engine'=>'three-pathfinding-1.3.0',
            'duty_engine'=>'hermes-inspired-priority-v1',
            'settling_approach'=>true,
            'visual_engine'=>'office-engine-3-cinematic',
            'visual_foundation'=>'house-planner-plan-driven',
            'visual_plan'=>'cotativa-master-plan-v1.1',
            'legacy_renderer'=>'disabled',
        ],
        'metrics'=>[
            'pending'=>$pending,
            'retry'=>$retry,
            'done_24h'=>$doneToday,
            'success_24h'=>$success,
            'needs_user'=>$manual,
            'ai_calls'=>(int)($live['ai']['calls']??0),
            'owned_jobs'=>$ownedActiveJobs,
            'processing_agents'=>$processingAgents,
        ],
        'stations'=>$stations,
        'desks'=>$stations,
        'office'=>$office,
        'agents'=>$agents,
        'team'=>$teamSummary,
        'supervisor'=>[
            'agent_id'=>'dot-manager',
            'name'=>'Gerente Dot',
            'mode'=>$manual>0?'intervention':($retry>0?'recovery':($pending>0?'dispatch':'monitoring')),
            'action'=>$manual>0?'Revisando bloqueios':($retry>0?'Revisando retries':($pending>0?'Distribuindo fila':'Monitorando operação')),
            'at_control'=>($manual>0||$priorityCount>0||$ownedActiveJobs>0||$pending>0||$retry>0),
            'tablet'=>true,
            'tv'=>'control_tv',
            'selected_job_id'=>(int)($taskBoard[0]['id']??0),
            'queue_count'=>$pending,
            'retry_count'=>$retry,
            'needs_user'=>$manual,
        ],
        'task_board'=>$taskBoard,
        'attention'=>array_slice($attention,0,6),
        'timeline'=>$timeline,
        'integrations'=>$integrations,
        'chat'=>adm_dot_chat_history(14),
    ];
}

function adm_dot_context_text(array $snapshot): string
{
    $e=$snapshot['employee']??[];
    $m=$snapshot['metrics']??[];
    $attention=$snapshot['attention']??[];
    $attentionText=[];
    foreach($attention as $a){
        $attentionText[]=trim((string)($a['label']??'')).': '.(string)($a['value']??0).' · '.trim((string)($a['detail']??''));
    }
    $timeline=[];
    foreach(array_slice($snapshot['timeline']??[],0,8) as $ev){
        $timeline[]=trim((string)($ev['channel']??'SYSTEM')).' — '.trim((string)($ev['message']??''));
    }

    return "ESTADO REAL DA COTATIVA AGORA:\n".
      "Status do Dot: ".(string)($e['status_label']??'')."\n".
      "Função atual: ".(string)($e['role']??'')."\n".
      "Tarefa atual: ".(string)($e['task']??'')."\n".
      "Fila: ".(int)($m['pending']??0)." · retry: ".(int)($m['retry']??0)." · concluídos 24h: ".(int)($m['done_24h']??0)." · sucesso: ".(float)($m['success_24h']??0)."%\n".
      "Precisa do operador: ".(int)($m['needs_user']??0)."\n".
      "Prioridades: ".($attentionText?implode(" | ",$attentionText):'nenhuma crítica')."\n".
      "Eventos recentes: ".($timeline?implode(" | ",$timeline):'sem eventos recentes');
}

function adm_dot_ask(string $message): array
{
    $message=trim($message);
    if($message==='') throw new RuntimeException('Escreva uma mensagem para o Dot.');
    if(mb_strlen($message)>4000) throw new RuntimeException('Mensagem muito longa. Resuma o pedido em até 4.000 caracteres.');

    adm_dot_store_message('user',$message,['intent'=>'operator_request','risk'=>'unknown']);

    $snapshot=adm_dot_snapshot();
    $context=adm_dot_context_text($snapshot);
    $autonomy=(int)($snapshot['employee']['autonomy']??2);
    $zeroCost=!empty($snapshot['employee']['zero_cost']);

    $schema=[
        'type'=>'object',
        'properties'=>[
            'reply'=>['type'=>'string'],
            'intent'=>['type'=>'string'],
            'role'=>['type'=>'string','enum'=>['Operações','Social','Conteúdo','SEO & Google','Engenharia','Inteligência']],
            'risk'=>['type'=>'string','enum'=>['low','medium','high']],
            'requires_approval'=>['type'=>'boolean'],
            'suggested_action'=>['type'=>'string'],
        ],
        'required'=>['reply','intent','role','risk','requires_approval','suggested_action'],
    ];

    $prompt="Você é DOT, o único funcionário digital visível da Cotativa. ".
      "Responda em português do Brasil, curto, operacional e sem linguagem teatral. ".
      "Você recebe abaixo um snapshot real do sistema. Não invente estado, números, arquivos, commits ou ações. ".
      "NESTA CONVERSA do Office você está em modo de diagnóstico e orientação: não diga que executou algo que não foi realmente executado. ".
      "Quando a tarefa exigir mudança de código, deploy, exclusão, OAuth, Ads, pagamento ou ação irreversível, classifique o risco e diga se precisa aprovação. ".
      "A autonomia atual é nível ".$autonomy."/5. Zero Cost Mode: ".($zeroCost?'ATIVO':'INATIVO').". ".
      "Priorize soluções sem custo e use a IA apenas quando necessário.\n\n".
      $context."\n\n".
      "PEDIDO DO DIRETOR:\n".$message;

    $result=adm_gemini_request($prompt,null,null,$schema,1200,'dot_agent');
    if(empty($result['ok'])){
        $fallback='Estou acompanhando o sistema, mas a camada de IA do Dot não respondeu agora. O monitoramento do Office continua funcionando sem IA.';
        adm_dot_store_message('dot',$fallback,[
            'intent'=>'ai_unavailable','risk'=>'low','model'=>(string)($result['model']??''),
            'error'=>(string)($result['message']??''),
        ]);
        return ['ok'=>false,'reply'=>$fallback,'message'=>(string)($result['message']??'IA indisponível'),'snapshot'=>$snapshot];
    }

    $data=json_decode((string)($result['detail']??''),true);
    if(!is_array($data)){
        $data=[
            'reply'=>(string)($result['detail']??''),
            'intent'=>'general',
            'role'=>(string)($snapshot['employee']['role']??'Operações'),
            'risk'=>'low',
            'requires_approval'=>false,
            'suggested_action'=>'',
        ];
    }

    $reply=trim((string)($data['reply']??''));
    if($reply==='') $reply='Recebi. Vou manter isso no meu contexto operacional.';
    $meta=[
        'intent'=>(string)($data['intent']??'general'),
        'role'=>(string)($data['role']??'Operações'),
        'risk'=>(string)($data['risk']??'low'),
        'requires_approval'=>!empty($data['requires_approval']),
        'suggested_action'=>(string)($data['suggested_action']??''),
        'model'=>(string)($result['model']??''),
        'latency_ms'=>(int)($result['latency_ms']??0),
    ];
    adm_dot_store_message('dot',$reply,$meta);

    return ['ok'=>true,'reply'=>$reply,'meta'=>$meta,'snapshot'=>adm_dot_snapshot()];
}

function adm_view_dot_office(): void
{
    $s=adm_dot_snapshot();
    $e=$s['employee'];$m=$s['metrics'];$timeline=$s['timeline'];$attention=$s['attention'];$stations=$s['stations']??[];
    // The Dot Office visual source is developed/tested publicly but deployed
    // as audited same-origin assets. Never execute GitHub/CDN JS in this Admin.
    ?>
    <div class="dot-office-v4 status-<?=adm_e((string)$e['status'])?>"
         data-dot-office
         data-dot-visual-source="same-origin"
         data-dot-endpoint="/admin/api/dot.php"
         data-dot-csrf="<?=adm_e(adm_csrf())?>"
         data-dot-zone="<?=adm_e((string)($e['station']??'operations'))?>">

      <section class="dot-office-topbar">
        <div>
          <span class="eyebrow">DOT OFFICE · FUNCIONÁRIO DIGITAL</span>
          <h2><span>Dot</span> está <?=adm_e(mb_strtolower((string)$e['status_label']))?></h2>
          <p>Dot Office Premium Diorama: escritório virtual em miniatura 3D isométrica, com departamentos, luz natural, personagens animados e atividades reais da Cotativa.</p>
        </div>
        <div class="dot-office-badges">
          <span class="dot-live-pill" data-dot-status><?=adm_e((string)$e['status_label'])?></span>
          <span>Motor 3D <b data-dot-source-label>LOCAL</b></span>
          <span>Autonomia <b data-dot-autonomy><?=(int)$e['autonomy']?>/5</b></span>
          <span>Equipe <b><?= (int)($s['team']['enabled']??1) ?>/<?= (int)($s['team']['total']??1) ?></b></span>
          <span class="<?=!empty($e['zero_cost'])?'on':'off'?>">Zero Cost <b data-dot-zero-cost><?=!empty($e['zero_cost'])?'ON':'OFF'?></b></span>
        </div>
      </section>

      <section class="dot-workspace-shell dot-workspace-canvas-shell" data-dot-navmesh="off">
        <div class="dot-workspace dot-workspace-canvas" data-dot-workspace>
          <div data-dot-office-stage role="img" aria-label="Cotativa Office Engine 3 — escritório oficial em 3D"></div>
          <script type="application/json" data-dot-office-stations-json><?=json_encode([
              'employee'=>$e,
              'metrics'=>$m,
              'stations'=>$stations,
              'office'=>$s['office']??[],
              'agents'=>$s['agents']??[],
              'team'=>$s['team']??[],
              'supervisor'=>$s['supervisor']??[],
              'task_board'=>$s['task_board']??[],
          ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?></script>
          <div class="dot-canvas-help">
            <span><i class="green"></i> normal</span>
            <span><i class="amber"></i> atenção</span>
            <span><i class="blue"></i> trabalhando</span>
            <button type="button" data-dot-navmesh-toggle aria-pressed="false">Circulação: OFF</button>
            <button type="button" data-dot-camera-reset>Visão geral</button>
            <b>Arraste para girar · scroll para zoom · clique em uma estação</b>
          </div>
        </div>

        <aside class="dot-station-drawer" data-dot-station-drawer aria-live="polite">
          <div class="dot-drawer-empty" data-dot-drawer-empty>
            <span class="eyebrow">ESTAÇÕES</span>
            <h3>Clique em uma mesa</h3>
            <p>Veja o que está acontecendo naquela área e abra o módulo real da Cotativa.</p>
          </div>
          <div class="dot-drawer-content" data-dot-drawer-content hidden>
            <div class="dot-drawer-head">
              <div><span class="eyebrow">ESTAÇÃO</span><h3 data-dot-drawer-title></h3></div>
              <span class="pill pending" data-dot-drawer-status></span>
            </div>
            <p data-dot-drawer-detail></p>
            <div class="dot-drawer-metrics" data-dot-drawer-metrics></div>
            <div class="dot-supervisor-queue" data-dot-supervisor-queue hidden></div>
            <div class="dot-drawer-actions">
              <a class="btn primary" href="#" data-dot-drawer-open>Abrir módulo</a>
              <button type="button" class="btn ghost" data-dot-drawer-ask>Pedir ao Dot</button>
            </div>
          </div>
        </aside>
      </section>

      <section class="dot-control-strip">
        <article>
          <span>Função atual</span>
          <strong data-dot-function><?=adm_e((string)$e['role'])?></strong>
          <small data-dot-task-detail><?=adm_e((string)$e['task_detail'])?></small>
        </article>
        <article><span>Fila</span><strong data-dot-metric="pending"><?=(int)$m['pending']?></strong><small>jobs aguardando</small></article>
        <article><span>Retry</span><strong data-dot-metric="retry"><?=(int)$m['retry']?></strong><small>novas tentativas</small></article>
        <article><span>Concluídos 24h</span><strong data-dot-metric="done_24h"><?=(int)$m['done_24h']?></strong><small>tarefas reais</small></article>
        <article><span>Sucesso</span><strong data-dot-metric="success_24h"><?=number_format((float)$m['success_24h'],1,',','.')?>%</strong><small>últimas 24h</small></article>
        <article class="<?=((int)$m['needs_user']>0)?'warn':'good'?>"><span>Aguardando você</span><strong data-dot-metric="needs_user"><?=(int)$m['needs_user']?></strong><small>intervenções</small></article>
      </section>

      <div class="dot-office-lower">
        <section class="panel dot-director">
          <div class="panel-head"><div><span class="eyebrow">DIRETOR</span><h2>Falar com Dot</h2></div><span class="soft-tag">IA sob demanda</span></div>
          <div class="dot-chat" data-dot-chat>
            <div class="dot-chat-history" data-dot-chat-history>
              <?php if(!$s['chat']):?><div class="dot-chat-empty">Diga ao Dot o que você quer que ele acompanhe ou investigue.</div><?php else:foreach($s['chat'] as $msg):?>
                <div class="dot-message <?=adm_e((string)$msg['direction'])?>">
                  <span><?=($msg['direction']==='user')?'Você':'Dot'?></span>
                  <p><?=nl2br(adm_e((string)$msg['message']))?></p>
                  <small><?=adm_e((string)$msg['created_at'])?></small>
                </div>
              <?php endforeach;endif;?>
            </div>
            <form class="dot-chat-form" data-dot-chat-form>
              <textarea rows="3" maxlength="4000" placeholder="Ex.: Dot, investigue por que as publicações estão falhando."></textarea>
              <div><small data-dot-chat-state>O escritório não consome IA para se movimentar. IA só entra quando necessária.</small><button class="btn primary" type="submit">Enviar ao Dot</button></div>
            </form>
          </div>
        </section>

        <section class="panel dot-timeline">
          <div class="panel-head"><div><span class="eyebrow">EXPEDIENTE</span><h2>O que aconteceu</h2></div><a class="mini-link" href="<?=adm_e(adm_url('matrix'))?>">Matrix →</a></div>
          <div class="dot-event-list" data-dot-timeline>
            <?php if(!$timeline):?><div class="ops-empty">Nenhuma atividade recente.</div><?php else:foreach($timeline as $ev):?>
              <article class="level-<?=adm_e((string)($ev['level']??'info'))?>">
                <time><?=adm_e((string)($ev['at']??''))?></time>
                <b><?=adm_e((string)($ev['channel']??'SYSTEM'))?></b>
                <p><?=adm_e((string)($ev['message']??''))?></p>
              </article>
            <?php endforeach;endif;?>
          </div>
        </section>

        <section class="panel dot-attention">
          <div class="panel-head"><div><span class="eyebrow">SUA MESA</span><h2>Quando Dot precisa de você</h2></div></div>
          <div class="dot-attention-list" data-dot-attention>
            <?php if(!$attention):?><div class="dot-attention-clear"><b>Sem bloqueios</b><small>Dot não precisa de você agora.</small></div><?php else:foreach($attention as $a):?>
              <a class="tone-<?=adm_e((string)($a['tone']??'warn'))?>" href="<?=adm_e((string)($a['url']??'#'))?>">
                <span><?=adm_e((string)($a['label']??''))?></span><b><?=adm_e((string)($a['value']??0))?></b><small><?=adm_e((string)($a['detail']??''))?></small>
              </a>
            <?php endforeach;endif;?>
          </div>
        </section>
      </div>
<script type="importmap">
{"imports":{"three":"https://cdn.jsdelivr.net/npm/three@0.183.2/build/three.module.js","three/addons/":"https://cdn.jsdelivr.net/npm/three@0.183.2/examples/jsm/"}}
</script>
<script type="module" src="/admin/assets/dot-office-source-loader.js?v=4.29.48-public"></script>
    </div>
    <?php
}
