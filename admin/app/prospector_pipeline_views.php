<?php

declare(strict_types=1);

function adm_prospector_pipeline_nav(string $active): void
{
    $pages = [
        'prospector'=>'Visão geral', 'prospector-hunter'=>'Caçador', 'prospector-screening'=>'Peneira',
        'prospector-diagnosis'=>'Diagnóstico', 'prospector-opportunity'=>'Abordagem',
        'prospector-interested'=>'Interessados', 'prospector-remarketing'=>'Remarketing',
    ];
    ?>
    <nav class="prospector-pipeline-nav" aria-label="Etapas do Prospector">
      <?php foreach ($pages as $page => $label):
          $url = adm_url($page) . ($page==='prospector-opportunity'?'#prospector-approach':'');
      ?>
        <a href="<?=adm_e($url)?>"<?=$page===$active?' aria-current="page"':''?>><?=adm_e($label)?></a>
      <?php endforeach; ?>
    </nav>
    <?php
}

/** Each result comes from the full queue, independent of the page limits. */
function adm_prospector_pipeline_metrics(): array
{
    $hold = adm_prospector_relationship_hold_sql();
    $queries = [
        'prospector-screening' => [
            ['prospector_screening_jobs'],
            "SELECT SUM(status IN ('pending','processing')) AS queueing,SUM(status='approved') AS approved,
                SUM(status='review') AS review_needed,SUM(status='failed') AS failed
             FROM prospector_screening_jobs",
        ],
        'prospector-diagnosis' => [
            ['prospector_screening_jobs','prospector_stage_jobs'],
            "SELECT SUM(j.status='pending') AS queueing,SUM(j.status='processing') AS processing,
                SUM(j.status='done') AS completed,SUM(j.status='failed') AS failed
             FROM prospector_stage_jobs j JOIN prospector_screening_jobs s ON s.id=j.screening_id
             WHERE j.stage='diagnosis' AND s.status='approved'",
        ],
        'prospector-opportunity' => [
            ['prospector_screening_jobs','prospector_stage_jobs'],
            "SELECT COUNT(DISTINCT CASE WHEN j.stage='approach' AND j.status='done' THEN j.screening_id END) AS drafts,
                COUNT(DISTINCT CASE WHEN j.status='waiting' THEN j.screening_id END) AS awaiting,
                COUNT(DISTINCT CASE WHEN j.status IN ('blocked','failed') THEN j.screening_id END) AS retained
             FROM prospector_stage_jobs j JOIN prospector_screening_jobs s ON s.id=j.screening_id
             WHERE s.status='approved' AND j.stage IN ('mail_intelligence','guardian','approach')",
        ],
        'prospector-interested' => [
            ['prospector_interested_contacts'],
            "SELECT SUM(i.consent_status='pending' AND ({$hold})='') AS awaiting,
                SUM(i.consent_status='confirmed' AND ({$hold})='') AS active,
                SUM(i.consent_status='revoked' OR ({$hold})<>'') AS retained
             FROM prospector_interested_contacts i LEFT JOIN prospector_leads l ON l.id=i.lead_id",
        ],
        'prospector-remarketing' => [
            ['prospector_interested_contacts','prospector_remarketing_jobs'],
            "SELECT SUM(j.status='pending' AND j.next_at IS NULL AND i.consent_status='confirmed' AND ({$hold})='') AS scheduled,
                SUM(j.status='pending' AND j.next_at IS NOT NULL AND i.consent_status='confirmed' AND ({$hold})='') AS waiting_content,
                SUM(j.status='draft' AND i.consent_status='confirmed' AND ({$hold})='') AS drafts,
                SUM(j.status='cancelled' OR i.consent_status<>'confirmed' OR ({$hold})<>'') AS cancelled
             FROM prospector_remarketing_jobs j JOIN prospector_interested_contacts i ON i.id=j.interest_id
             LEFT JOIN prospector_leads l ON l.id=i.lead_id",
        ],
    ];

    $metrics = [];
    foreach ($queries as $page => [$tables, $sql]) {
        $metrics[$page] = null;
        if (count(array_filter($tables, 'adm_table_exists')) !== count($tables)) {
            continue;
        }
        try {
            $row = adm_db()->query($sql)->fetch(PDO::FETCH_ASSOC);
            $metrics[$page] = array_map('intval', $row ?: []);
        } catch (Throwable $e) {
            adm_log('PROSPECTOR_PIPELINE_METRICS_ERROR', ['page'=>$page,'error'=>$e->getMessage()]);
        }
    }
    return $metrics;
}

function adm_prospector_pipeline_panel(): void
{
    $totals = adm_prospector_pipeline_metrics();
    $cards = [
        'prospector-screening'=>['Peneira Inteligente', ['queueing'=>'Em triagem','approved'=>'Aprovadas','review_needed'=>'Em revisão','failed'=>'Falhas']],
        'prospector-diagnosis'=>['Diagnóstico e Propostas', ['queueing'=>'Na fila','processing'=>'Em análise','completed'=>'Concluídos','failed'=>'Falhas']],
        'prospector-opportunity'=>['Abordagem', ['drafts'=>'Rascunhos internos','awaiting'=>'Aguardando confirmação','retained'=>'Retidas ou com falha']],
        'prospector-interested'=>['Carteira de Interessados', ['awaiting'=>'Aguardando inscrição','active'=>'Inscrições ativas','retained'=>'Retidas ou encerradas']],
        'prospector-remarketing'=>['Cotativa Remarketing', ['scheduled'=>'Etapas programadas','waiting_content'=>'Aguardando artigo','drafts'=>'Rascunhos internos','cancelled'=>'Etapas canceladas']],
    ];
    $released = (bool)adm_setting('prospector_pipeline_outreach_enabled',false);
    ?>
    <section class="panel prospector-pipeline" aria-labelledby="prospector-pipeline-title">
      <div class="panel-head">
        <h2 id="prospector-pipeline-title">Funil de prospecção e relacionamento</h2>
        <a class="prospector-pipeline-safety" href="<?=adm_e(adm_url('prospector-guardian'))?>">
          <?=$released?'Consultar condições de envio':'Envio automático bloqueado'?>
        </a>
      </div>
      <div class="prospector-pipeline-grid">
        <?php foreach ($cards as $page => [$title, $labels]):
            $counts = $totals[$page];
            $url = adm_url($page) . ($page==='prospector-opportunity'?'#prospector-approach':'');
        ?>
          <article class="prospector-pipeline-card">
            <h3><a href="<?=adm_e($url)?>"><?=adm_e($title)?><span aria-hidden="true">↗</span></a></h3>
            <?php if ($counts===null): ?>
              <p>Indicadores indisponíveis.</p>
            <?php else: ?>
              <dl>
              <?php foreach ($labels as $key => $label): ?>
                <div><dt><?=adm_e($label)?></dt><dd><?=number_format($counts[$key] ?? 0,0,',','.')?></dd></div>
              <?php endforeach; ?>
              </dl>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php
}

function adm_prospector_diagnosis_page(string $state, int $offset): array
{
    if (!adm_table_exists('prospector_stage_jobs') || !adm_table_exists('prospector_screening_jobs')
        || !adm_column_exists('prospector_stage_jobs','diagnosis_result_json')) {
        return ['rows'=>[],'more'=>false,'available'=>false];
    }
    $query = adm_db()->prepare("SELECT j.status,j.attempts,j.next_at,j.updated_at,
            j.diagnosis_result_json,s.company_name,s.segment,s.score
        FROM prospector_stage_jobs j JOIN prospector_screening_jobs s ON s.id=j.screening_id
        WHERE j.stage='diagnosis' AND s.status='approved' AND (?='' OR j.status=?)
        ORDER BY j.updated_at DESC,j.id DESC LIMIT 41 OFFSET ?");
    $query->bindValue(1,$state);
    $query->bindValue(2,$state);
    $query->bindValue(3,$offset,PDO::PARAM_INT);
    $query->execute();
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    return ['rows'=>array_slice($rows,0,40),'more'=>count($rows)>40,'available'=>true];
}

function adm_view_prospector_diagnosis(): void
{
    adm_prospector_module_assets();
    adm_prospector_module_header('PROSPECÇÃO COTATIVA','Diagnóstico e Propostas',
        'Acompanhe a fila das empresas aprovadas pela Peneira e consulte as propostas internas e as auditorias vinculadas.');
    adm_prospector_pipeline_nav('prospector-diagnosis');
    $labels = ['pending'=>'Na fila','processing'=>'Em análise','done'=>'Concluído','failed'=>'Falha'];
    $state = (string)($_GET['state'] ?? '');
    if (!isset($labels[$state])) {
        $state = '';
    }
    $page = max(1,min(100000,(int)($_GET['p'] ?? 1)));
    try {
        $data = adm_prospector_diagnosis_page($state,($page-1)*40);
    } catch (Throwable $e) {
        adm_log('PROSPECTOR_DIAGNOSIS_PANEL_ERROR',['error'=>$e->getMessage()]);
        $data = ['rows'=>[],'more'=>false,'available'=>false];
    }
    ?>
    <section class="panel">
      <div class="panel-head">
        <h2>Fila de diagnóstico</h2>
        <form method="get" class="prospector-diagnosis-filter">
          <input type="hidden" name="page" value="prospector-diagnosis">
          <label for="prospector-diagnosis-state">Situação</label>
          <select id="prospector-diagnosis-state" name="state">
            <option value="">Todas</option>
            <?php foreach ($labels as $key => $label): ?>
              <option value="<?=adm_e($key)?>"<?=$state===$key?' selected':''?>><?=adm_e($label)?></option>
            <?php endforeach; ?>
          </select>
          <button type="submit" class="btn ghost">Filtrar</button>
        </form>
      </div>
      <?php if (!$data['available']): ?>
        <p role="status">A fila de diagnóstico está indisponível.</p>
      <?php elseif (!$data['rows']): ?>
        <p>Nenhum diagnóstico nesta seleção.</p>
      <?php else: ?>
        <ul class="prospector-diagnosis-results">
        <?php foreach ($data['rows'] as $row):
            $status = (string)$row['status'];
            $result = json_decode((string)$row['diagnosis_result_json'],true);
            $proposal = $result['proposal'] ?? [];
            $scan = (int)($result['site_intelligence']['scan_id'] ?? 0);
            $tag = $status==='done'?'ready':($status==='failed'?'failed':'waiting');
        ?>
          <li>
            <div class="prospector-diagnosis-result-head">
              <div>
                <h3><?=adm_e((string)$row['company_name'])?></h3>
                <p><?=adm_e((string)$row['segment'])?><?php if ($row['score']!==null): ?> · Peneira <?=intval($row['score'])?>/100<?php endif; ?></p>
              </div>
              <span class="prospector-stage-tag <?=$tag?>"><?=adm_e($labels[$status] ?? $status)?></span>
            </div>
            <p>Atualizado em <?=adm_e(adm_prospector_fmt_dt((string)$row['updated_at']))?>
              <?php if ($status==='pending' && $row['next_at']): ?> · Próxima tentativa a partir de <?=adm_e(adm_prospector_fmt_dt((string)$row['next_at']))?>
              <?php elseif ($status==='failed'): ?> · <?=intval($row['attempts'])?> tentativa(s)
              <?php endif; ?>
            </p>
            <?php if ($status==='done' && !empty($proposal['proposal_title'])): ?>
              <details><summary><?=adm_e((string)$proposal['proposal_title'])?></summary>
                <?php if (!empty($proposal['proposal_body'])): ?><p><?=nl2br(adm_e((string)$proposal['proposal_body']))?></p><?php endif; ?>
              </details>
            <?php endif; ?>
            <?php if ($status==='done' && $scan>0): ?>
              <a href="<?=adm_e(adm_url('site-intelligence',['scan'=>$scan]))?>">Abrir auditoria do site</a>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <div class="prospector-pagination">
        <?php if ($page>1): ?><a class="btn ghost" href="<?=adm_e(adm_url('prospector-diagnosis',['state'=>$state,'p'=>$page-1]))?>">Anterior</a><?php endif; ?>
        <?php if ($data['more']): ?><a class="btn ghost" href="<?=adm_e(adm_url('prospector-diagnosis',['state'=>$state,'p'=>$page+1]))?>">Próxima</a><?php endif; ?>
      </div>
    </section>
    <?php
}
