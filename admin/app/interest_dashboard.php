<?php

declare(strict_types=1);

require_once dirname(__DIR__,2).'/app/interest_analytics.php';

function adm_view_interest_dashboard(): void
{
    $days=cot_interest_period($_GET['period']??30);
    $report=null;$error='';
    if(adm_table_exists('cot_interest_events')){
        try{$report=cot_interest_report(adm_db(),$days);}
        catch(Throwable $e){
            adm_log('COT_INTEREST_DASHBOARD_ERROR',['error'=>$e->getMessage()]);
            $error='Não foi possível consultar a telemetria de interesse.';
        }
    }else{
        $error='A tabela de eventos será criada na atualização do banco. Nenhuma métrica foi inventada.';
    }

    $totals=(array)($report['totals']??[]);
    $sources=['google_ads'=>'Google Ads','google_organic'=>'Busca orgânica',
        'meta_ads'=>'Meta Ads','social'=>'Redes sociais','referral'=>'Referência',
        'direct'=>'Acesso direto','email'=>'E-mail','other'=>'Outros','unknown'=>'Não identificada'];
    $events=['page_view'=>'Visualização','whatsapp_click'=>'WhatsApp',
        'cta_click'=>'CTA','phone_click'=>'Telefone','email_click'=>'E-mail',
        'contact_start'=>'Início do contato','diagnostic_start'=>'Início do diagnóstico',
        'navigation_click'=>'Navegação'];
    // Verified public diagnostic requests, independent of anonymous click events.
    $confirmed=['available'=>false,'requests'=>0,'contacts'=>0,'linked_leads'=>0];
    if(adm_table_exists('site_intelligence_public_requests')){
        try{
            $since=date('Y-m-d H:i:s',time()-$days*86400);
            $q=adm_db()->prepare("SELECT COUNT(*) requests,
                COALESCE(SUM(captured_at IS NOT NULL),0) contacts,
                COALESCE(SUM(captured_at IS NOT NULL AND
                    (COALESCE(generic_lead_id,0)>0 OR COALESCE(prospector_lead_id,0)>0)),0) linked_leads
                FROM site_intelligence_public_requests WHERE created_at>=?");
            $q->execute([$since]);
            $value=$q->fetch()?:[];
            foreach(['requests','contacts','linked_leads'] as $field){
                $confirmed[$field]=(int)($value[$field]??0);
            }
            $confirmed['available']=true;
        }catch(Throwable $e){
            adm_log('COT_INTEREST_INBOUND_FUNNEL_ERROR',['error'=>$e->getMessage()]);
        }
    }
    $tracking=(bool)adm_setting('cot_interest_tracking_enabled',true);
    $daily=(array)($report['daily']??[]);
    $peak=1;
    foreach($daily as $dayRow){
        $peak=max($peak,(int)($dayRow['views']??0),(int)($dayRow['whatsapp']??0));
    }
    $sum=static fn(string $key):int=>(int)($totals[$key]??0);
    $totalViews=$sum('views');
    $waRate=$totalViews>0?round($sum('whatsapp')*100/$totalViews,1):0.0;
    ?>
    <div class="cot-commercial-shell cot-interest">
      <section class="cot-commercial-hero">
        <div>
          <span class="eyebrow">INTELIGÊNCIA COMERCIAL · COTATIVA</span>
          <h2>Painel de Interesse</h2>
          <p>Descubra quais soluções, segmentos e campanhas despertam atenção, quais botões recebem cliques e como o público avança até solicitar contato. Esta análise registra interações anônimas; leads identificados ficam no CRM.</p>
          <div class="cot-commercial-hero-actions">
            <a class="btn primary" href="<?=adm_e(adm_url('leads'))?>">Abrir gestão de Leads</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('site-intelligence'))?>">Diagnósticos públicos</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('conversions'))?>">Conversões</a>
          </div>
        </div>
        <span class="cot-commercial-live <?=$tracking?'on':'off'?>"><?=$tracking?'COLETA ATIVA':'COLETA PAUSADA'?></span>
      </section>

      <section class="panel cot-interest-toolbar" aria-label="Controles do painel">
        <div class="cot-periods">
          <strong>Período</strong>
          <?php foreach([7,30,90] as $period):?>
            <a class="<?=$days===$period?'active':''?>" href="<?=adm_e(adm_url('interest',['period'=>$period]))?>" <?=$days===$period?'aria-current="page"':''?>><?=$period?> dias</a>
          <?php endforeach;?>
        </div>
        <?php if(in_array(strtolower((string)(adm_user()['role']??'')),['administrator','admin','superadmin','owner'],true)):?>
          <form method="post" class="cot-interest-toggle">
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <input type="hidden" name="action" value="interest_tracking_toggle">
            <input type="hidden" name="enabled" value="<?=$tracking?'0':'1'?>">
            <button class="btn ghost" type="submit"><?=$tracking?'Pausar coleta anônima':'Ativar coleta anônima'?></button>
          </form>
        <?php endif;?>
      </section>
      <?php if($error!==''):?><div class="inline-note danger" role="alert"><?=adm_e($error)?></div><?php endif;?>

      <div class="cot-commercial-kpis">
        <?php foreach([
          ['Visualizações',$sum('views'),'Páginas visualizadas',''],
          ['WhatsApp',$sum('whatsapp'),'Cliques no canal principal','good'],
          ['CTAs',$sum('ctas'),'Ações em botões',''],
          ['Inícios de diagnóstico',$sum('diagnostic_starts'),'Intenção declarada, não lead',''],
          ['Cliques / 100 visualizações',number_format($waRate,1,',','.'),'Taxa de interação, não conversão','good']
        ] as [$label,$value,$note,$tone]):?>
          <article class="<?=$tone?>"><span><?=adm_e((string)$label)?></span><strong><?=adm_e((string)$value)?></strong><small><?=adm_e((string)$note)?></small></article>
        <?php endforeach;?>
      </div>

      <section class="panel cot-interest-verified">
        <div class="panel-head">
          <div>
            <span class="eyebrow">CONVERSÕES REAIS · DIAGNÓSTICO COM IA</span>
            <h2>Do interesse anônimo ao contato registrado</h2>
            <p>Solicitações reais e cadastros concluídos pelo diagnóstico público, no mesmo período selecionado. Diferente dos cliques acima, estes números vêm dos registros efetivos da Cotativa.</p>
          </div>
          <a class="btn ghost" href="<?=adm_e(adm_url('leads'))?>">Atender leads cadastrados</a>
        </div>
        <div class="cot-commercial-kpis cot-interest-verified-kpis">
          <article><span>Solicitações de diagnóstico</span><strong><?=$confirmed['available']?number_format($confirmed['requests'],0,',','.'):'—'?></strong><small>Pedidos realizados pelo público</small></article>
          <article class="good"><span>Contatos recebidos</span><strong><?=$confirmed['available']?number_format($confirmed['contacts'],0,',','.'):'—'?></strong><small>Formulários concluídos</small></article>
          <article><span>Leads vinculados</span><strong><?=$confirmed['available']?number_format($confirmed['linked_leads'],0,',','.'):'—'?></strong><small>Solicitações com cadastro no CRM/Prospector</small></article>
        </div>
        <?php if(!$confirmed['available']):?><p class="muted">Dados da jornada pública indisponíveis neste momento. Não foram estimados.</p><?php endif;?>
      </section>

      <section class="panel cot-interest-trend">
        <div class="panel-head">
          <div><span class="eyebrow">ATIVIDADE DIÁRIA</span><h2>Visualizações x interesse em WhatsApp</h2>
            <p>Eventos por dia nos últimos <?=$days?> dias registrados. O gráfico exibe até 30 dias recentes e não representa usuários únicos.</p>
          </div>
        </div>
        <?php if($daily):?>
          <div class="cot-interest-chart" role="img" aria-label="Gráfico de visualizações e cliques WhatsApp por dia">
            <?php foreach($daily as $point):?>
              <div class="cot-interest-chart-day" title="<?=adm_e((string)$point['day'])?>: <?=intval($point['views'])?> visualizações e <?=intval($point['whatsapp'])?> cliques WhatsApp">
                <div class="cot-interest-chart-bars">
                  <i class="views" style="height:<?=(int)$point['views']>0?max(2,(int)round(100*(int)$point['views']/$peak)):0?>%" aria-hidden="true"></i>
                  <i class="whatsapp" style="height:<?=(int)$point['whatsapp']>0?max(2,(int)round(100*(int)$point['whatsapp']/$peak)):0?>%" aria-hidden="true"></i>
                </div>
                <small><?=adm_e(date('d/m',strtotime((string)$point['day'])?:time()))?></small>
              </div>
            <?php endforeach;?>
          </div>
          <div class="cot-interest-legend"><span><i class="views"></i> Visualizações</span><span><i class="whatsapp"></i> WhatsApp</span></div>
        <?php else:?>
          <p class="muted">Sem eventos registrados no período. A coleta começa a partir da publicação e não recupera acessos anteriores.</p>
        <?php endif;?>
      </section>

      <div class="cot-interest-columns">
        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">CONTEÚDO QUE ATRAI</span><h2>Páginas de maior interesse</h2></div></div>
          <div class="cot-commercial-table-wrap"><table class="cot-commercial-table">
            <thead><tr><th>Página</th><th>Visualizações</th><th>WhatsApp</th><th>CTAs</th></tr></thead>
            <tbody>
              <?php foreach(($report['pages']??[]) as $row):?><tr>
                <td><strong><?=adm_e((string)($row['page_name']?:$row['page_path']))?></strong><small><?=adm_e((string)$row['page_path'])?></small></td>
                <td><?=intval($row['views'])?></td><td class="cot-interest-highlight"><?=intval($row['whatsapp'])?></td><td><?=intval($row['ctas'])?></td>
              </tr><?php endforeach;?>
              <?php if(empty($report['pages'])):?><tr><td colspan="4">Ainda não há páginas medidas.</td></tr><?php endif;?>
            </tbody>
          </table></div>
        </section>
        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">SERVIÇOS E SEGMENTOS</span><h2>O que despertou interesse</h2></div></div>
          <div class="cot-commercial-table-wrap"><table class="cot-commercial-table">
            <thead><tr><th>Solução / conteúdo</th><th>Visualizações</th><th>WhatsApp</th><th>CTAs</th></tr></thead>
            <tbody>
              <?php foreach(($report['content']??[]) as $row):?><tr>
                <td><strong><?=adm_e((string)$row['content_name'])?></strong><small><?=adm_e((string)$row['content_kind'])?></small></td>
                <td><?=intval($row['views'])?></td><td class="cot-interest-highlight"><?=intval($row['whatsapp'])?></td><td><?=intval($row['ctas'])?></td>
              </tr><?php endforeach;?>
              <?php if(empty($report['content'])):?><tr><td colspan="4">Sem interesse por serviço ou segmento registrado.</td></tr><?php endif;?>
            </tbody>
          </table></div>
        </section>
      </div>

      <div class="cot-interest-columns">
        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">AQUISIÇÃO</span><h2>De onde vem o interesse</h2></div></div>
          <div class="cot-commercial-table-wrap"><table class="cot-commercial-table">
            <thead><tr><th>Canal / campanha</th><th>Visualizações</th><th>WhatsApp</th><th>Diagnóstico</th></tr></thead>
            <tbody>
              <?php foreach(($report['sources']??[]) as $row):?><tr>
                <td><strong><?=adm_e($sources[(string)$row['source_channel']]??'Outros')?></strong><small><?=adm_e((string)($row['campaign']?:'Sem campanha'))?></small></td>
                <td><?=intval($row['views'])?></td><td class="cot-interest-highlight"><?=intval($row['whatsapp'])?></td><td><?=intval($row['diagnostics'])?></td>
              </tr><?php endforeach;?>
              <?php if(empty($report['sources'])):?><tr><td colspan="4">Sem campanhas identificadas no período.</td></tr><?php endif;?>
            </tbody>
          </table></div>
        </section>
        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">EFETIVIDADE DOS CTAs</span><h2>Botões que recebem cliques</h2></div></div>
          <div class="cot-commercial-table-wrap"><table class="cot-commercial-table">
            <thead><tr><th>Ação / botão</th><th>Local</th><th>Cliques</th></tr></thead>
            <tbody>
              <?php foreach(($report['actions']??[]) as $row):?><tr>
                <td><strong><?=adm_e((string)($row['click_label']?:($events[(string)$row['event_type']]??$row['event_type'])))?></strong><small><?=adm_e($events[(string)$row['event_type']]??(string)$row['event_type'])?></small></td>
                <td><?=adm_e((string)$row['placement'])?></td><td class="cot-interest-highlight"><?=intval($row['clicks'])?></td>
              </tr><?php endforeach;?>
              <?php if(empty($report['actions'])):?><tr><td colspan="3">Nenhum CTA medido ainda.</td></tr><?php endif;?>
            </tbody>
          </table></div>
        </section>
      </div>
      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">ÚLTIMAS INTERAÇÕES ANÔNIMAS</span><h2>O que aconteceu no site</h2></div></div>
        <div class="cot-commercial-table-wrap"><table class="cot-commercial-table">
          <thead><tr><th>Data</th><th>Interação</th><th>Página</th><th>Canal</th></tr></thead>
          <tbody>
            <?php foreach(($report['recent']??[]) as $row):?><tr>
              <td><?=adm_e((string)$row['created_at'])?></td>
              <td><strong><?=adm_e($events[(string)$row['event_type']]??(string)$row['event_type'])?></strong><small><?=adm_e((string)($row['click_label']?:$row['content_name']))?></small></td>
              <td><?=adm_e((string)$row['page_path'])?></td>
              <td><?=adm_e($sources[(string)$row['source_channel']]??'Outros')?></td>
            </tr><?php endforeach;?>
            <?php if(empty($report['recent'])):?><tr><td colspan="4">Aguardando interações do site.</td></tr><?php endif;?>
          </tbody>
        </table></div>
      </section>
      <p class="cot-commercial-disclaimer">Métricas de interação: não identificam pessoas, não medem automaticamente vendas e não substituem GA4. Um clique no WhatsApp não comprova mensagem enviada. Respeitamos as preferências de privacidade do navegador. Nenhum acesso histórico anterior à ativação é inventado.</p>
    </div>
    <?php
}
