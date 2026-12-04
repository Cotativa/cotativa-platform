<?php

declare(strict_types=1);

function adm_prospector_agent_registry(): array
{
    return [
        'orchestrator'=>['label'=>'Orquestrador Comercial','description'=>'Coordena os agentes e decide a sequência do ciclo.'],
        'hunter'=>['label'=>'Agente Caçador','description'=>'Pesquisa nichos e regiões e traz novas empresas.'],
        'qualifier'=>['label'=>'Agente Qualificador','description'=>'Prioriza oportunidades por score, contato e elegibilidade.'],
        'screening'=>['label'=>'Peneira Inteligente','description'=>'Recebe buscas, filtra nichos e encaminha candidatas para diagnóstico sem gerar e-mails.'],
        'opportunity'=>['label'=>'Agente Oportunidade','description'=>'Transforma inteligência interna em abordagem comercial segura.'],
        'email'=>['label'=>'Agente E-mail','description'=>'Cuida da fila, template premium, prioridade Gmail e SMTP.'],
        'whatsapp'=>['label'=>'Agente WhatsApp','description'=>'Prepara, abre e registra o contato manual sem disparo automático.'],
        'followup'=>['label'=>'Agente Follow-up','description'=>'Controla D+3, D+7 e interrompe a régua quando o lead avança.'],
        'responses'=>['label'=>'Agente Respostas','description'=>'Lê as caixas do Prospector, identifica respostas, bounces e pedidos para parar.'],
        'portfolio'=>['label'=>'Agente Carteira','description'=>'Mantém histórico de contatos, estágio e próxima ação.'],
        'guardian'=>['label'=>'Agente Guardião','description'=>'Protege contra duplicidade, excesso de envio e contatos indevidos.'],
    ];
}

function adm_prospector_quota_snapshot(): array
{
    $auto=function_exists('adm_prospector_autopilot_summary')?adm_prospector_autopilot_summary():[];
    $gate=function_exists('adm_prospector_guardian_delivery_gate')?adm_prospector_guardian_delivery_gate():['allowed'=>true];
    $overtureCircuit=function_exists('adm_prospector_overture_circuit')?adm_prospector_overture_circuit():['paused'=>false,'until'=>'','seconds'=>0,'reason'=>''];

    $search=['calls'=>0,'cache'=>0,'avoided'=>0,'failures'=>0,'next'=>'Agora','note'=>'Cache-first por combinação nicho × região × raio.'];
    if(adm_table_exists('prospector_search_runs')){
        try{
            $row=adm_db()->query("SELECT
                SUM(cache_hit=0) calls,
                SUM(cache_hit=1) cache_hits,
                SUM(cache_hit=1) avoided,
                SUM(status='failed') failures
              FROM prospector_search_runs
              WHERE DATE(created_at)=CURDATE()")->fetch()?:[];
            $search['calls']=(int)($row['calls']??0);
            $search['cache']=(int)($row['cache_hits']??0);
            $search['avoided']=(int)($row['avoided']??0);
            $search['failures']=(int)($row['failures']??0);
        }catch(Throwable){}
    }
    $interval=max(15,min(1440,(int)($auto['search_interval_minutes']??45)));
    $lastSearch=(string)($auto['last_search_at']??'');
    $lastTs=$lastSearch!==''?(strtotime($lastSearch)?:0):0;
    if($lastTs>0 && ($lastTs+$interval*60)>time()){
        $search['next']=date('d/m H:i',$lastTs+$interval*60);
    }

    $overture=['calls'=>0,'cache'=>null,'avoided'=>0,'failures'=>0,'next'=>'Liberado','note'=>'Reuso de job/cache de 6h + recuperação rápida.'];
    if(adm_table_exists('prospector_remote_searches')){
        try{
            $row=adm_db()->query("SELECT
                COUNT(*) calls,
                SUM(status='failed') failures
              FROM prospector_remote_searches
              WHERE DATE(requested_at)=CURDATE()")->fetch()?:[];
            $overture['calls']=(int)($row['calls']??0);
            $overture['failures']=(int)($row['failures']??0);
        }catch(Throwable){}
    }
    $metricDay=(string)adm_setting('prospector_overture_metric_day','');
    if($metricDay===date('Y-m-d')){
        $overture['avoided']=max(0,(int)adm_setting('prospector_overture_avoided_today',0));
        $throttled=max(0,(int)adm_setting('prospector_overture_throttled_today',0));
        if($throttled>0) $overture['note'].=' '.$throttled.' tentativa(s) contida(s) pelo circuit breaker.';
    }
    if(!empty($overtureCircuit['paused'])){
        $overture['next']=(string)($overtureCircuit['until']??'');
        if($overture['next']!==''){
            $nextTs=strtotime($overture['next'])?:0;
            $overture['next']=$nextTs?date('d/m/Y H:i',$nextTs):'Recuperação rápida';
        }else $overture['next']='Recuperação rápida';
    }

    $email=['calls'=>0,'cache'=>null,'avoided'=>null,'failures'=>0,'next'=>'Liberado','note'=>'80 por remetente · janela individual de 24h + Guardião.'];
    if(adm_table_exists('prospector_contact_events')){
        try{
            $email['calls']=(int)(adm_db()->query("SELECT COUNT(*) FROM prospector_contact_events
                WHERE channel='email' AND event_type='sent' AND DATE(occurred_at)=CURDATE()")->fetchColumn()?:0);
        }catch(Throwable){}
    }
    if(adm_table_exists('prospector_outreach_queue')){
        try{
            $email['failures']=(int)(adm_db()->query("SELECT COUNT(*) FROM prospector_outreach_queue
                WHERE status='failed' AND DATE(updated_at)=CURDATE()")->fetchColumn()?:0);
        }catch(Throwable){}
    }
    $daily=80;
    $senderCapacity=function_exists('adm_prospector_email_sender_capacity')
        ?adm_prospector_email_sender_capacity()
        :['active_senders'=>0,'capacity_total'=>0,'remaining_total'=>0,'sent_current_windows'=>0];
    if(empty($auto['enabled'])){
        $email['next']='Autopiloto pausado';
    }elseif(empty($gate['allowed'])){
        $email['next']='Circuit breaker';
    }elseif((int)($senderCapacity['active_senders']??0)<=0){
        $email['next']='Cadastre um remetente';
    }elseif((int)($senderCapacity['remaining_total']??0)<=0){
        $email['next']='Aguardando reset de 24h';
    }

    $site=['calls'=>0,'cache'=>null,'avoided'=>null,'failures'=>0,'next'=>'Sob demanda','note'=>'Scan Prospect só quando a política de profundidade autoriza.'];
    if(adm_table_exists('site_intelligence_scans')){
        try{
            $row=adm_db()->query("SELECT
                COUNT(*) calls,
                SUM(status='failed') failures
              FROM site_intelligence_scans
              WHERE mode='prospect' AND DATE(created_at)=CURDATE()")->fetch()?:[];
            $site['calls']=(int)($row['calls']??0);
            $site['failures']=(int)($row['failures']??0);
        }catch(Throwable){}
    }

    return [
        'controls'=>[
            'enabled'=>!empty($auto['enabled']),
            'search_interval_minutes'=>$interval,
            'min_score'=>max(0,min(100,(int)($auto['min_score']??60))),
            'daily_email_limit'=>$daily,
            'email_cycle_limit'=>6,
            'active_senders'=>(int)($senderCapacity['active_senders']??0),
            'total_email_capacity'=>(int)($senderCapacity['capacity_total']??0),
            'remaining_email_capacity'=>(int)($senderCapacity['remaining_total']??0),
            'business_hours_only'=>false,
            'delivery_allowed'=>!empty($gate['allowed']),
        ],
        'sources'=>[
            'search'=>array_merge(['label'=>'Descoberta OSM / cache'],$search),
            'overture'=>array_merge(['label'=>'Overture / GitHub Actions'],$overture),
            'email'=>array_merge(['label'=>'E-mail / remetente configurado'],$email),
            'site'=>array_merge(['label'=>'Site Intelligence Prospect'],$site),
        ],
    ];
}

function adm_prospector_agent_runtime_snapshot(): array
{
    $registry=adm_prospector_agent_registry();
    $auto=function_exists('adm_prospector_autopilot_summary')?adm_prospector_autopilot_summary():[];
    $stats=function_exists('adm_prospector_stats')?adm_prospector_stats():[];
    $portfolio=function_exists('adm_prospector_contact_portfolio')?adm_prospector_contact_portfolio(300):[];
    $responses=function_exists('adm_prospector_responses_summary')?adm_prospector_responses_summary():[];
    $guardian=function_exists('adm_prospector_guardian_summary')?adm_prospector_guardian_summary():[];
    $screening=function_exists('adm_prospector_screening_summary')?adm_prospector_screening_summary(1):['counts'=>[],'diagnosis_pending'=>0];
    $whatsapp=function_exists('adm_prospector_whatsapp_summary')?adm_prospector_whatsapp_summary():[];
    $deliveryGate=function_exists('adm_prospector_guardian_delivery_gate')?adm_prospector_guardian_delivery_gate():['allowed'=>true];

    $queue=['pending'=>0,'sent_today'=>0,'failed'=>0,'cancelled'=>0,'followup_pending'=>0,'followup_due'=>0,'initial_pending'=>0];
    if(adm_table_exists('prospector_outreach_queue')){
        try{
            $row=adm_db()->query("SELECT
                SUM(status='pending') pending,
                SUM(status='sent' AND DATE(sent_at)=CURDATE()) sent_today,
                SUM(status='failed') failed,
                SUM(status='cancelled') cancelled,
                SUM(status='pending' AND campaign_key LIKE 'professional_opportunity_followup_%') followup_pending,
                SUM(status='pending' AND campaign_key LIKE 'professional_opportunity_followup_%' AND scheduled_at<=NOW()) followup_due,
                SUM(status='pending' AND campaign_key='".adm_prospector_active_campaign()."') initial_pending
              FROM prospector_outreach_queue")->fetch()?:[];
            foreach($queue as $k=>$v) $queue[$k]=(int)($row[$k]??0);
        }catch(Throwable){}
    }

    $search=['last_results'=>0,'last_status'=>'—','last_at'=>(string)($auto['last_search_at']??''),'runs_today'=>0];
    if(adm_table_exists('prospector_search_runs')){
        try{
            $row=adm_db()->query("SELECT status,result_count,created_at FROM prospector_search_runs ORDER BY id DESC LIMIT 1")->fetch()?:[];
            $search['last_results']=(int)($row['result_count']??0);
            $search['last_status']=(string)($row['status']??'—');
            if($search['last_at']==='') $search['last_at']=(string)($row['created_at']??'');
            $search['runs_today']=(int)(adm_db()->query("SELECT COUNT(*) FROM prospector_search_runs WHERE DATE(created_at)=CURDATE()")->fetchColumn()?:0);
        }catch(Throwable){}
    }

    $realEmail=['sent_today'=>0,'last_at'=>''];
    if(adm_table_exists('prospector_contact_events')){
        try{
            $row=adm_db()->query("SELECT
                SUM(event_type='sent' AND DATE(occurred_at)=CURDATE()) sent_today,
                MAX(CASE WHEN event_type='sent' THEN occurred_at ELSE NULL END) last_at
              FROM prospector_contact_events
              WHERE channel='email'")->fetch()?:[];
            $realEmail['sent_today']=(int)($row['sent_today']??0);
            $realEmail['last_at']=(string)($row['last_at']??'');
        }catch(Throwable){}
    }

    $opportunityPrepared=0;
    if(adm_table_exists('prospector_intelligence')){
        try{
            $opportunityPrepared=(int)(adm_db()->query("SELECT COUNT(*) FROM prospector_intelligence WHERE ai_analysis_json LIKE '%professional_opportunity_v2%' OR ai_analysis_json LIKE '%".adm_prospector_active_campaign()."%'")->fetchColumn()?:0);
        }catch(Throwable){}
    }

    $base=[
        'orchestrator'=>[
            'status'=>!empty($auto['enabled'])?'active':'paused',
            'metric'=>(string)($auto['last_cycle_at']??''),
            'metric_label'=>'último ciclo',
            'secondary'=>'Worker central',
        ],
        'hunter'=>[
            'status'=>!empty($auto['enabled'])?'active':'paused',
            'metric'=>$search['last_results'],
            'metric_label'=>'resultado da última busca',
            'secondary'=>$search['runs_today'].' busca(s) hoje',
            'last_at'=>$search['last_at'],
        ],
        'qualifier'=>[
            'status'=>'active',
            'metric'=>(int)($stats['qualified']??0),
            'metric_label'=>'qualificadas',
            'secondary'=>(int)($stats['total']??0).' na carteira total',
        ],
        'screening'=>[
            'status'=>(int)($screening['counts']['failed']??0)>0?'attention':'active',
            'metric'=>(int)($screening['counts']['pending']??0)+(int)($screening['counts']['processing']??0),
            'metric_label'=>'aguardando peneira',
            'secondary'=>(int)($screening['counts']['approved']??0).' selecionadas · '.(int)($screening['diagnosis_pending']??0).' para diagnóstico',
        ],
        'opportunity'=>[
            'status'=>'active',
            'metric'=>$opportunityPrepared,
            'metric_label'=>'abordagens preparadas',
            'secondary'=>'Template Profissional de Oportunidade',
        ],
        'email'=>[
            'status'=>!empty($auto['enabled'])?'active':'paused',
            'metric'=>$realEmail['sent_today'],
            'metric_label'=>'enviados hoje',
            'secondary'=>$queue['initial_pending'].' primeiro(s) contato(s) na fila',
            'last_at'=>$realEmail['last_at']!==''?$realEmail['last_at']:(string)($auto['last_email_at']??''),
        ],
        'whatsapp'=>[
            'status'=>'active',
            'metric'=>(int)($whatsapp['sent_today']??0),
            'metric_label'=>'WhatsApp confirmado(s) hoje',
            'secondary'=>(int)($whatsapp['pending_confirmation']??0).' aguardando confirmação manual',
        ],
        'followup'=>[
            'status'=>'active',
            'metric'=>$queue['followup_pending'],
            'metric_label'=>'follow-ups agendados',
            'secondary'=>$queue['followup_due'].' vencido(s)/prontos',
        ],
        'responses'=>[
            'status'=>!empty($responses['last_error'])?'attention':(!empty($responses['enabled'])?'active':'paused'),
            'metric'=>(int)($responses['replies_today']??0),
            'metric_label'=>'resposta(s) hoje',
            'secondary'=>(int)($responses['bounces_today']??0).' bounce(s) · '.(int)($responses['optouts_today']??0).' saída(s)',
            'last_at'=>(string)($responses['last_sync_at']??''),
        ],
        'portfolio'=>[
            'status'=>'active',
            'metric'=>count($portfolio),
            'metric_label'=>'empresas acompanhadas',
            'secondary'=>(int)($stats['won']??0).' cliente(s)',
        ],
        'guardian'=>[
            'status'=>(empty($deliveryGate['allowed'])||$queue['failed']>0)?'attention':'active',
            'metric'=>(int)($guardian['suppressed']??0),
            'metric_label'=>'contato(s) suprimido(s)',
            'secondary'=>!empty($deliveryGate['allowed'])
                ? ((int)($deliveryGate['bounce_hour']??0).' bounce(s) na última hora')
                : 'envio pausado pelo circuit breaker',
        ],
    ];

    foreach($registry as $slug=>$meta){
        $base[$slug]=array_merge($meta,$base[$slug]??[]);
    }
    return $base;
}
