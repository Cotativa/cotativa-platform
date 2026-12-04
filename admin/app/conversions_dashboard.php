<?php

declare(strict_types=1);

/**
 * Cotativa conversions: observed inbound CRM records vs anonymous interest.
 * Never invent GA4/Google Ads conversions or treat WhatsApp clicks as messages.
 * The same public request may create a CRM and Prospector record: do not add
 * those two counts; use request-level linked_leads for the public funnel.
 */
function adm_cot_conversion_days(mixed $value): int
{
    $days=(int)$value;
    return in_array($days,[7,30,90],true)?$days:30;
}

function adm_cot_conversion_report(int $days=30): array
{
    $days=adm_cot_conversion_days($days);
    $from=date('Y-m-d H:i:s',time()-$days*86400);
    $out=[
        'days'=>$days,'leads_available'=>false,'public_available'=>false,
        'interest_available'=>false,
        'leads'=>['total'=>0,'won'=>0,'lost'=>0,'open'=>0,'proposal'=>0,'new'=>0],
        'public'=>['requests'=>0,'contacts'=>0,'linked'=>0],
        'interest'=>['views'=>0,'whatsapp'=>0,'ctas'=>0,'form_starts'=>0],
        'stages'=>[],'sources'=>[],'daily'=>[],'campaigns'=>[],
        'errors'=>[]
    ];
    $db=adm_db();

    if(adm_table_exists('leads')){
        try{
            $q=$db->prepare("SELECT COUNT(*) total,
                COALESCE(SUM(status='won'),0) won,
                COALESCE(SUM(status='lost'),0) lost,
                COALESCE(SUM(status NOT IN ('won','lost','archived')),0) open,
                COALESCE(SUM(status='proposal'),0) proposal,
                COALESCE(SUM(status='new'),0) new
                FROM leads WHERE created_at>=?");
            $q->execute([$from]);$r=$q->fetch()?:[];
            foreach($out['leads'] as $key=>$ignored)$out['leads'][$key]=(int)($r[$key]??0);
            $q=$db->prepare("SELECT status,COUNT(*) total
                FROM leads WHERE created_at>=?
                GROUP BY status ORDER BY total DESC LIMIT 25");
            $q->execute([$from]);$out['stages']=$q->fetchAll()?:[];
            $q=$db->prepare("SELECT COALESCE(NULLIF(TRIM(source),''),'unknown') source,
                COUNT(*) leads,COALESCE(SUM(status='won'),0) won
                FROM leads WHERE created_at>=?
                GROUP BY COALESCE(NULLIF(TRIM(source),''),'unknown')
                ORDER BY leads DESC LIMIT 40");
            $q->execute([$from]);$out['sources']=$q->fetchAll()?:[];
            $q=$db->prepare("SELECT DATE(created_at) day,COUNT(*) leads,
                COALESCE(SUM(status='won'),0) won
                FROM leads WHERE created_at>=?
                GROUP BY DATE(created_at) ORDER BY day DESC LIMIT 30");
            $q->execute([$from]);$out['daily']=array_reverse($q->fetchAll()?:[]);
            // Bounded campaign attribution from actual lead UTM metadata,
            // no phone, email, names or direct identifier is selected.
            $q=$db->prepare("SELECT utm_json,status FROM leads
                WHERE created_at>=? AND utm_json IS NOT NULL
                AND utm_json<>'' AND utm_json<>'{}'
                ORDER BY id DESC LIMIT 5000");
            $q->execute([$from]);
            $campaigns=[];
            foreach($q->fetchAll()?:[] as $row){
                $meta=json_decode((string)($row['utm_json']??''),true);
                if(!is_array($meta))continue;
                $campaign=trim((string)($meta['utm_campaign']??$meta['campaign']??''));
                $source=trim((string)($meta['utm_source']??$meta['source']??''));
                if($campaign==='')continue;
                $key=mb_substr($campaign,0,100).'|'.mb_substr($source,0,60);
                if(!isset($campaigns[$key])){
                    $campaigns[$key]=['campaign'=>mb_substr($campaign,0,100),
                        'source'=>mb_substr($source,0,60),'leads'=>0,'won'=>0];
                }
                $campaigns[$key]['leads']++;
                if((string)$row['status']==='won')$campaigns[$key]['won']++;
            }
            usort($campaigns,static fn(array $a,array $b):int=>
                ($b['leads']<=>$a['leads'])?:strcmp($a['campaign'],$b['campaign']));
            $out['campaigns']=array_slice($campaigns,0,25);
            $out['leads_available']=true;
        }catch(Throwable $e){
            $out['errors'][]='Não foi possível consultar os leads.';
            adm_log('COT_CONVERSIONS_LEADS_ERROR',['error'=>$e->getMessage()]);
        }
    }else $out['errors'][]='A tabela Leads não está disponível.';

    if(adm_table_exists('site_intelligence_public_requests')){
        try{
            $q=$db->prepare("SELECT COUNT(*) requests,
              COALESCE(SUM(captured_at IS NOT NULL),0) contacts,
              COALESCE(SUM(captured_at IS NOT NULL AND
                (COALESCE(generic_lead_id,0)>0 OR COALESCE(prospector_lead_id,0)>0)),0) linked
              FROM site_intelligence_public_requests WHERE created_at>=?");
            $q->execute([$from]);$r=$q->fetch()?:[];
            foreach($out['public'] as $key=>$ignored)$out['public'][$key]=(int)($r[$key]??0);
            $out['public_available']=true;
        }catch(Throwable $e){
            $out['errors'][]='Não foi possível consultar os diagnósticos públicos.';
            adm_log('COT_CONVERSIONS_PUBLIC_ERROR',['error'=>$e->getMessage()]);
        }
    }

    if(adm_table_exists('cot_interest_events')){
        try{
            $q=$db->prepare("SELECT
                COALESCE(SUM(event_type='page_view'),0) views,
                COALESCE(SUM(event_type='whatsapp_click'),0) whatsapp,
                COALESCE(SUM(event_type='cta_click'),0) ctas,
                COALESCE(SUM(event_type IN ('contact_start','diagnostic_start')),0) form_starts
                FROM cot_interest_events WHERE created_at>=?");
            $q->execute([$from]);$r=$q->fetch()?:[];
            foreach($out['interest'] as $key=>$ignored)$out['interest'][$key]=(int)($r[$key]??0);
            $out['interest_available']=true;
        }catch(Throwable $e){
            $out['errors'][]='Não foi possível consultar as interações anônimas.';
            adm_log('COT_CONVERSIONS_SIGNALS_ERROR',['error'=>$e->getMessage()]);
        }
    }
    return $out;
}

function adm_view_conversions(): void
{
    $days=adm_cot_conversion_days($_GET['period']??30);
    $data=adm_cot_conversion_report($days);
    $leads=$data['leads'];$public=$data['public'];$interest=$data['interest'];
    $leadReady=$data['leads_available'];$publicReady=$data['public_available'];
    $interestReady=$data['interest_available'];
    $closeRate=$leadReady&&$leads['total']>0
        ?number_format(100*$leads['won']/$leads['total'],1,',','.').'%':'—';
    $captureRate=$publicReady&&$public['requests']>0
        ?number_format(100*$public['contacts']/$public['requests'],1,',','.').'%':'—';
    $format=static fn(bool $ready,int $value):string=>
        $ready?number_format($value,0,',','.'):'—';
    $stages=function_exists('adm_crm_stages')?adm_crm_stages():[];
    $sourceLabels=['site_intelligence_public'=>'Diagnóstico público',
        'manual'=>'Cadastro manual','contact'=>'Formulário de contato',
        'unknown'=>'Origem não identificada'];
    $peak=1;
    foreach($data['daily'] as $point)$peak=max($peak,(int)$point['leads'],(int)$point['won']);
    ?>
    <div class="cot-commercial-shell cot-marketing cot-conversions">
      <section class="cot-commercial-hero">
        <div>
          <span class="eyebrow">COTATIVA · INTELIGÊNCIA DE RESULTADOS</span>
          <h2>Conversões e oportunidades</h2>
          <p>Uma visão consistente do que realmente virou contato, proposta e cliente — separada dos cliques que indicam interesse. Dados reais da Cotativa, sem misturar cadastros do Prospector com conversões confirmadas.</p>
          <div class="cot-commercial-hero-actions">
            <a class="btn primary" href="<?=adm_e(adm_url('leads'))?>">Atender leads</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('interest'))?>">Ver interesse do público</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('utm'))?>">Campanhas UTM</a>
          </div>
        </div>
        <span class="cot-commercial-live on">RESULTADOS REGISTRADOS</span>
      </section>
      <section class="panel cot-interest-toolbar">
        <div class="cot-periods"><strong>Período de entrada</strong>
          <?php foreach([7,30,90] as $period):?>
          <a href="<?=adm_e(adm_url('conversions',['period'=>$period]))?>" class="<?=$days===$period?'active':''?>" <?=$days===$period?'aria-current="page"':''?>><?=$period?> dias</a>
          <?php endforeach;?>
        </div>
        <span class="cot-marketing-note">Os status refletem a situação atual dos contatos criados no período.</span>
      </section>
      <?php foreach($data['errors'] as $error):?>
        <div class="inline-note" role="status"><?=adm_e($error)?> Nenhum valor ausente foi estimado.</div>
      <?php endforeach;?>
      <div class="cot-commercial-kpis">
        <?php foreach([
          ['Leads cadastrados',$format($leadReady,$leads['total']),'Contatos registrados no CRM',''],
          ['Clientes fechados',$format($leadReady,$leads['won']),'Status atual: fechado','good'],
          ['Propostas',$format($leadReady,$leads['proposal']),'Em negociação',''],
          ['Solicitações de diagnóstico',$format($publicReady,$public['requests']),'Pedidos públicos registrados',''],
          ['Contatos recebidos',$format($publicReady,$public['contacts']),'Pedidos públicos com formulário enviado','good']
        ] as [$label,$value,$detail,$tone]):?><article class="<?=$tone?>">
          <span><?=adm_e($label)?></span><strong><?=adm_e($value)?></strong><small><?=adm_e($detail)?></small>
        </article><?php endforeach;?>
      </div>
      <section class="panel cot-marketing-rates">
        <div>
          <span class="eyebrow">TAXA DE CAPTURA DO DIAGNÓSTICO</span>
          <strong><?=$captureRate?></strong>
          <p>Solicitações feitas no período que já têm contato cadastrado ÷ solicitações do mesmo período.</p>
        </div>
        <div>
          <span class="eyebrow">FECHAMENTO DO CRM</span>
          <strong><?=$closeRate?></strong>
          <p>Contatos criados no período atualmente marcados como fechados ÷ total de contatos criados nesse período.</p>
        </div>
        <div>
          <span class="eyebrow">LEADS PÚBLICOS VINCULADOS</span>
          <strong><?=$format($publicReady,$public['linked'])?></strong>
          <p>Cada solicitação pública conta uma única vez, mesmo que também exista um cadastro no Prospector.</p>
        </div>
      </section>

      <div class="cot-interest-columns">
        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">ENTRADAS POR DIA</span><h2>Novos contatos e fechamentos</h2>
            <p>Coorte de entrada dos leads. Um fechamento é mostrado no dia em que o lead foi criado, não necessariamente no dia da venda.</p></div></div>
          <?php if($data['daily']):?>
            <div class="cot-interest-chart" role="img" aria-label="Leads criados por dia e quantos estão fechados">
            <?php foreach($data['daily'] as $point):?>
              <div class="cot-interest-chart-day" title="<?=adm_e((string)$point['day'])?>: <?=intval($point['leads'])?> leads e <?=intval($point['won'])?> fechados">
                <div class="cot-interest-chart-bars">
                  <i class="views" style="height:<?=(int)$point['leads']>0?round(100*(int)$point['leads']/$peak):0?>%"></i>
                  <i class="whatsapp" style="height:<?=(int)$point['won']>0?round(100*(int)$point['won']/$peak):0?>%"></i>
                </div><small><?=adm_e(date('d/m',strtotime((string)$point['day'])?:time()))?></small>
              </div>
            <?php endforeach;?>
            </div>
            <div class="cot-interest-legend"><span><i class="views"></i> Leads</span><span><i class="whatsapp"></i> Fechados</span></div>
          <?php else:?><p class="muted">Nenhum contato cadastrado no período selecionado.</p><?php endif;?>
        </section>
        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">ETAPAS COMERCIAIS</span><h2>Onde estão as oportunidades</h2></div></div>
          <div class="cot-commercial-table-wrap"><table class="cot-commercial-table">
            <thead><tr><th>Etapa</th><th>Contatos</th><th>Participação</th></tr></thead><tbody>
            <?php foreach($data['stages'] as $row):
              $count=(int)$row['total'];$ratio=$leads['total']>0?100*$count/$leads['total']:0;
            ?><tr><td><strong><?=adm_e($stages[(string)$row['status']]??(string)$row['status'])?></strong></td>
              <td><?=$count?></td>
              <td><div class="cot-marketing-bar"><i style="width:<?=round($ratio,1)?>%"></i></div><small><?=number_format($ratio,1,',','.')?>%</small></td></tr><?php endforeach;?>
            <?php if(!$data['stages']):?><tr><td colspan="3">Ainda não há etapas para exibir.</td></tr><?php endif;?>
            </tbody></table></div>
        </section>
      </div>
      <div class="cot-interest-columns">
        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">ORIGEM DOS LEADS</span><h2>De onde chegaram os contatos</h2>
            <p>Origem registrada no CRM; não é atribuição automática a Google Ads.</p></div></div>
          <div class="cot-commercial-table-wrap"><table class="cot-commercial-table">
            <thead><tr><th>Origem</th><th>Leads</th><th>Fechados</th></tr></thead><tbody>
            <?php foreach($data['sources'] as $row):?><tr>
              <td><strong><?=adm_e($sourceLabels[(string)$row['source']]??(string)$row['source'])?></strong></td>
              <td><?=intval($row['leads'])?></td><td class="cot-interest-highlight"><?=intval($row['won'])?></td>
            </tr><?php endforeach;?>
            <?php if(!$data['sources']):?><tr><td colspan="3">Nenhum lead por origem no período.</td></tr><?php endif;?>
            </tbody></table></div>
          </section>
          <section class="panel">
            <div class="panel-head"><div><span class="eyebrow">ORIGEM IDENTIFICADA POR UTM</span><h2>Campanhas com leads rastreados</h2>
              <p>Somente cadastros com parâmetros UTM efetivamente salvos. Sem campanha gravada, não há atribuição.</p></div></div>
            <div class="cot-commercial-table-wrap"><table class="cot-commercial-table">
              <thead><tr><th>Campanha / fonte</th><th>Leads</th><th>Fechados</th></tr></thead><tbody>
              <?php foreach($data['campaigns'] as $row):?><tr>
                <td><strong><?=adm_e((string)$row['campaign'])?></strong><small><?=adm_e((string)$row['source'])?></small></td>
                <td><?=intval($row['leads'])?></td><td class="cot-interest-highlight"><?=intval($row['won'])?></td>
              </tr><?php endforeach;?>
              <?php if(!$data['campaigns']):?><tr><td colspan="3">Nenhum cadastro com UTM reconhecida. Gerar um link não comprova que ele trouxe leads.</td></tr><?php endif;?>
              </tbody></table></div>
            </section>
      </div>
      <section class="panel cot-marketing-signals">
        <div class="panel-head"><div><span class="eyebrow">INDICADORES DE INTERESSE · NÃO SÃO VENDAS</span><h2>O que as pessoas fizeram no site</h2></div></div>
        <div class="cot-commercial-kpis cot-marketing-small-kpis">
          <?php foreach([
            ['Visualizações',$format($interestReady,$interest['views']),'Páginas vistas'],
            ['Cliques WhatsApp',$format($interestReady,$interest['whatsapp']),'Não comprova conversa'],
            ['Cliques em botões',$format($interestReady,$interest['ctas']),'Não comprova contato'],
            ['Inícios de formulário',$format($interestReady,$interest['form_starts']),'Não comprova envio']
          ] as [$label,$value,$note]):?><article><span><?=adm_e($label)?></span><strong><?=adm_e($value)?></strong><small><?=adm_e($note)?></small></article><?php endforeach;?>
        </div>
      </section>
      <p class="cot-commercial-disclaimer">Fonte: banco local da Cotativa. Leads de prospecção ativa não contam como conversões de inbound. Leads criados manualmente não são atribuídos a campanhas. O painel não estima ROAS, faturamento, mensagens WhatsApp nem vendas do Google Ads sem evidências integradas.</p>
    </div>
    <?php
}
