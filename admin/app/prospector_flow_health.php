<?php

declare(strict_types=1);

/**
 * End-to-end diagnostic for active niches and the central Prospector worker.
 * READ ONLY: no discovery requests, CRM changes, validation credits or SMTP.
 */
function adm_prospector_flow_health_snapshot(?array $strategy=null): array
{
    $strategy=$strategy??adm_prospector_strategy_snapshot();
    $activeNiches=array_values(array_filter((array)($strategy['niches']??[]),
        static fn($n)=>is_array($n)&&!empty($n['active'])));
    usort($activeNiches,static fn($a,$b)=>
        ((int)($a['priority']??3)<=>(int)($b['priority']??3))
        ?:strcasecmp((string)($a['name']??''),(string)($b['name']??'')));
    $activeRegions=array_values(array_filter((array)($strategy['regions']??[]),
        static fn($r)=>is_array($r)&&!empty($r['active'])));

    $interval=max(15,min(1440,(int)adm_setting('prospector_autopilot_search_interval_minutes',45)));
    $lastSearch=(string)adm_setting('prospector_autopilot_last_search_at','');
    $lastCycle=(string)adm_setting('prospector_autopilot_last_cycle_at','');
    $lastWorker=(string)adm_setting('worker_lane_central_last_success_at','');
    $autopilot=(bool)adm_setting('prospector_autopilot_enabled',true);
    $workerTs=$lastWorker!==''?(strtotime($lastWorker)?:0):0;
    $cycleTs=$lastCycle!==''?(strtotime($lastCycle)?:0):0;
    $searchTs=$lastSearch!==''?(strtotime($lastSearch)?:0):0;
    $workerRecent=$workerTs>0 && $cycleTs>0 && time()-$workerTs<=5400
        && time()-$cycleTs<=5400 && time()-$workerTs>=-300 && time()-$cycleTs>=-300;
    $searchRecent=$searchTs>0 && time()-$searchTs<=(max(90,$interval*2)*60)
        && time()-$searchTs>=-300;
    $out=[
        'active_niches'=>count($activeNiches),'active_regions'=>count($activeRegions),
        'combinations'=>count($activeNiches)*count($activeRegions),
        'autopilot_enabled'=>$autopilot,
        'screening_enabled'=>(bool)adm_setting('prospector_screening_enabled',true),
        'diagnosis_enabled'=>(bool)adm_setting('prospector_diagnosis_enabled',true),
        'outreach_released'=>(bool)adm_setting('prospector_pipeline_outreach_enabled',false),
        'worker_recent'=>$workerRecent,'search_recent'=>$searchRecent,
        'last_worker_at'=>$lastWorker,'last_cycle_at'=>$lastCycle,
        'last_search_attempt_at'=>$lastSearch,'interval_minutes'=>$interval,
        'next_search_at'=>$searchTs>0?date('Y-m-d H:i:s',$searchTs+$interval*60):'',
        'niches'=>[],'stages'=>[],'screening'=>[],'campaign_queue'=>[],
        'remote_searches'=>[],'errors'=>[],'last_actual_search'=>[],
        'campaign'=>adm_prospector_active_campaign()
    ];
    if(!$autopilot)$out['status']='paused';
    elseif(!$out['active_niches']||!$out['active_regions'])$out['status']='no_strategy';
    elseif(!$workerRecent)$out['status']='worker_stale';
    elseif(!$searchRecent)$out['status']='search_stale';
    else $out['status']='cycle_detected';

    $searchMetrics=[];
    if(adm_table_exists('prospector_search_runs')){
        try {
            $rows=adm_db()->query("SELECT niche_id,COUNT(*) AS searches,
                COALESCE(SUM(result_count),0) AS results,
                COALESCE(SUM(new_count),0) AS new_results,
                COALESCE(SUM(saved_count),0) AS linked_leads,
                COALESCE(SUM(cache_hit=1),0) AS cached,
                COALESCE(SUM(status='failed'),0) AS failed,
                COALESCE(SUM(status='enriching'),0) AS enriching,
                MAX(created_at) AS last_at
              FROM prospector_search_runs
              WHERE niche_id IS NOT NULL AND created_at>=DATE_SUB(NOW(),INTERVAL 7 DAY)
              GROUP BY niche_id")->fetchAll(PDO::FETCH_ASSOC)?:[];
            foreach($rows as $row)$searchMetrics[(int)$row['niche_id']]=$row;
            $out['last_actual_search']=adm_db()->query("SELECT segment,location_text,
                  status,result_count,new_count,cache_hit,created_at
                FROM prospector_search_runs ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC)?:[];
        }catch(Throwable $e){
            $out['errors'][]='Não foi possível consultar o histórico de buscas.';
            adm_log('PROSPECTOR_FLOW_HEALTH_SEARCH_READ_ERROR',['error'=>mb_substr($e->getMessage(),0,160)]);
        }
    }else $out['errors'][]='Tabela de execuções do Caçador não encontrada.';

    foreach($activeNiches as $n){
        $id=(int)($n['id']??0);
        $m=$searchMetrics[$id]??[];
        $out['niches'][]=[
            'id'=>$id,
            'name'=>(string)($n['name']??'Nicho'),
            'priority'=>(int)($n['priority']??3),
            'searches_7d'=>(int)($m['searches']??0),
            'results_7d'=>(int)($m['results']??0),
            'new_results_7d'=>(int)($m['new_results']??0),
            'linked_leads_7d'=>(int)($m['linked_leads']??0),
            'cached_7d'=>(int)($m['cached']??0),
            'failed_7d'=>(int)($m['failed']??0),
            'enriching_7d'=>(int)($m['enriching']??0),
            'last_at'=>(string)($m['last_at']??'')
        ];
    }

    if(adm_table_exists('prospector_screening_jobs')){
        try {
            foreach(adm_db()->query("SELECT status,COUNT(*) AS total
                  FROM prospector_screening_jobs GROUP BY status")->fetchAll(PDO::FETCH_ASSOC)?:[] as $row){
                $out['screening'][(string)$row['status']]=(int)$row['total'];
            }
        }catch(Throwable $e){$out['errors'][]='Erro de leitura da Peneira.';}
    }else $out['errors'][]='Fila da Peneira indisponível.';

    if(adm_table_exists('prospector_stage_jobs')){
        try {
            foreach(adm_db()->query("SELECT stage,status,COUNT(*) AS total
                  FROM prospector_stage_jobs GROUP BY stage,status")->fetchAll(PDO::FETCH_ASSOC)?:[] as $row){
                $stage=(string)$row['stage'];
                $status=(string)$row['status'];
                $out['stages'][$stage][$status]=(int)$row['total'];
            }
        }catch(Throwable $e){$out['errors'][]='Erro de leitura das etapas de diagnóstico e contato.';}
    }else $out['errors'][]='Tabela das etapas independentes indisponível.';

    if(adm_table_exists('prospector_outreach_queue')){
        try {
            $stmt=adm_db()->prepare("SELECT status,COUNT(*) AS total
                FROM prospector_outreach_queue
                WHERE channel='email' AND campaign_key=?
                GROUP BY status");
            $stmt->execute([$out['campaign']]);
            foreach($stmt->fetchAll(PDO::FETCH_ASSOC)?:[] as $row){
                $out['campaign_queue'][(string)$row['status']]=(int)$row['total'];
            }
        }catch(Throwable $e){$out['errors'][]='Erro de leitura da campanha atual.';}
    }else $out['errors'][]='Fila de envio indisponível.';

    if(adm_table_exists('prospector_remote_searches')){
        try {
            foreach(adm_db()->query("SELECT status,COUNT(*) AS total
                  FROM prospector_remote_searches
                  WHERE requested_at>=DATE_SUB(NOW(),INTERVAL 7 DAY)
                  GROUP BY status")->fetchAll(PDO::FETCH_ASSOC)?:[] as $row){
                $out['remote_searches'][(string)$row['status']]=(int)$row['total'];
            }
        }catch(Throwable $e){$out['errors'][]='Erro de leitura das buscas complementares Overture.';}
    }
    return $out;
}

function adm_prospector_flow_health_panel(?array $strategy=null): void
{
    $d=adm_prospector_flow_health_snapshot($strategy);
    $fmt=static function(string $v): string {
        $ts=$v!==''?(strtotime($v)?:0):0;
        return $ts?date('d/m/Y H:i',$ts):'—';
    };
    $statusLabels=[
        'paused'=>'Caçador desativado na configuração',
        'no_strategy'=>'Nenhuma combinação ativa de nicho e região',
        'worker_stale'=>'Worker central sem ciclo recente confirmado',
        'search_stale'=>'Busca automática sem tentativa recente',
        'cycle_detected'=>'Worker e tentativa de busca recentes; conferir resultados abaixo'
    ];
    ?>
    <section class="panel" id="prospector-saude-cacador">
      <div class="panel-head">
        <div>
          <span class="eyebrow">DIAGNÓSTICO EM PRODUÇÃO · SOMENTE LEITURA</span>
          <h2>Saúde da prospecção por nicho</h2>
          <p>Dados do banco sobre pesquisas e etapas independentes. Este painel não executa buscas, não utiliza IA ou Verifalia e não envia e-mails.</p>
        </div>
        <a class="btn ghost" href="<?=adm_e(adm_url('prospector-hunter'))?>#prospector-saude-cacador">Atualizar diagnóstico</a>
      </div>
      <p role="status"><strong><?=adm_e($statusLabels[(string)$d['status']]??'Condição desconhecida')?></strong>.
        O indicador "habilitado" isoladamente não comprova que o Caçador está pesquisando.</p>
      <div class="prospector-strategy-kpis">
        <article><span>Nichos ativos</span><strong><?=intval($d['active_niches'])?></strong></article>
        <article><span>Regiões ativas</span><strong><?=intval($d['active_regions'])?></strong></article>
        <article><span>Combinações a percorrer</span><strong><?=intval($d['combinations'])?></strong></article>
        <article><span>Intervalo entre buscas</span><strong><?=intval($d['interval_minutes'])?> min</strong></article>
      </div>
      <p class="muted">Worker central: <?=adm_e($fmt((string)$d['last_worker_at']))?>
        · Último ciclo Autopilot: <?=adm_e($fmt((string)$d['last_cycle_at']))?>
        · Última tentativa de busca: <?=adm_e($fmt((string)$d['last_search_attempt_at']))?>
        · Próxima janela prevista: <?=adm_e($fmt((string)$d['next_search_at']))?>.</p>
      <p class="muted">O agendamento rápido (fast=1) não executa o Caçador. A marca de tentativa não comprova sucesso; os resultados reais estão na tabela seguinte.</p>
      <h3>Seus nichos ativos · últimos 7 dias</h3>
      <div class="prospector-module-table-wrap">
        <table class="prospector-module-table">
          <thead><tr><th>Nicho / prioridade</th><th>Buscas</th><th>Resultados</th><th>Novos estimados</th><th>Vinculados à carteira</th><th>Falhas</th><th>Última busca</th></tr></thead>
          <tbody>
          <?php foreach(array_slice((array)$d['niches'],0,80) as $n): ?>
          <tr>
            <td><strong><?=adm_e((string)$n['name'])?></strong><small>Prioridade <?=intval($n['priority'])?><?=((int)$n['searches_7d']===0)?' · sem busca nos últimos 7 dias':''?></small></td>
            <td><?=intval($n['searches_7d'])?></td>
            <td><?=intval($n['results_7d'])?></td>
            <td><?=intval($n['new_results_7d'])?></td>
            <td><?=intval($n['linked_leads_7d'])?></td>
            <td><?=intval($n['failed_7d'])?><?=((int)$n['enriching_7d']>0)?' · '.intval($n['enriching_7d']).' aguardando complemento':''?></td>
            <td><?=adm_e($fmt((string)$n['last_at']))?></td>
          </tr>
          <?php endforeach; ?>
          <?php if(!$d['niches']): ?><tr><td colspan="7">Não há nichos ativos; confira a estratégia abaixo.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
      <p class="muted">Resultados incluem achados repetidos e caches; "novos estimados" não significa cliente qualificado. A lista mostra até 80 nichos ativos. Uma combinação nicho × região é pesquisada por vez.</p>
      <h3>Passagem entre os agentes · totais registrados</h3>
      <div class="prospector-module-table-wrap">
        <table class="prospector-module-table">
          <thead><tr><th>Etapa</th><th>Pendentes</th><th>Concluídas / aprovadas</th><th>Em revisão / espera</th><th>Falhas</th></tr></thead>
          <tbody>
          <?php
          $steps=[
            ['Peneira',(array)$d['screening'],'approved','review'],
            ['Diagnóstico',(array)($d['stages']['diagnosis']??[]),'done','waiting'],
            ['E-mail Inteligente',(array)($d['stages']['mail_intelligence']??[]),'done','waiting'],
            ['Guardião',(array)($d['stages']['guardian']??[]),'done','waiting'],
            ['Rascunhos / abordagem',(array)($d['stages']['approach']??[]),'done','waiting'],
            ['Fila de envio atual',(array)$d['campaign_queue'],'sent','cancelled'],
          ];
          foreach($steps as [$label,$counts,$done,$waiting]): ?>
          <tr>
            <td><strong><?=adm_e($label)?></strong></td>
            <td><?=intval(($counts['pending']??0)+($counts['processing']??0))?></td>
            <td><?=intval($counts[$done]??0)?></td>
            <td><?=intval($counts[$waiting]??0)?></td>
            <td><?=intval($counts['failed']??0)?></td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <p class="muted">Totais de etapa são históricos; "enviado" indica status de envio registrado, não entrega na caixa de entrada. A permissão do provedor, o Guardião e a confirmação independente da caixa continuam obrigatórios.</p>
      <?php if(!empty($d['remote_searches'])): ?>
        <p class="muted">Complemento Overture (7 dias):
        <?php foreach($d['remote_searches'] as $status=>$count): ?>
          <span><?=adm_e((string)$status)?>: <?=intval($count)?> · </span>
        <?php endforeach; ?></p>
      <?php endif; ?>
      <?php foreach((array)$d['errors'] as $error): ?><p class="muted"><?=adm_e((string)$error)?></p><?php endforeach; ?>
    </section>
    <?php
}
