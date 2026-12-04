<?php

declare(strict_types=1);

/**
 * First-party campaign URL management for Cotativa.
 * UTM links do not send messages, redirect externally or prove conversion.
 * Keep actual CRM attribution separate from anonymous page/click events.
 */
function adm_cot_utm_slug(mixed $value,int $max=100): string
{
    $v=mb_strtolower(trim((string)$value),'UTF-8');
    if(function_exists('iconv')){
        $ascii=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$v);
        if(is_string($ascii)&&$ascii!=='')$v=$ascii;
    }
    $v=preg_replace('/[^a-z0-9_-]+/','-',$v)??'';
    return mb_substr(trim(preg_replace('/-+/','-',$v)??'', '-_'),0,$max);
}

function adm_cot_utm_path(mixed $value): string
{
    $path=trim((string)$value);
    if($path==='')$path='/';
    if(strlen($path)>220||!preg_match('~^/(?!/)[a-zA-Z0-9/_.-]*$~D',$path)
        ||str_contains($path,'..')
        ||preg_match('~^/(?:admin|webhooks|api|storage|config|vendor)(?:/|$)~i',$path)){
        throw new RuntimeException('Informe um caminho público da Cotativa, iniciando por / e sem parâmetros. Ex.: /segmentos/aquecedores/');
    }
    return $path;
}

function adm_cot_utm_build(array $fields): array
{
    $source=adm_cot_utm_slug($fields['utm_source']??'',45);
    $medium=adm_cot_utm_slug($fields['utm_medium']??'',45);
    $campaign=adm_cot_utm_slug($fields['utm_campaign']??'',100);
    $content=adm_cot_utm_slug($fields['utm_content']??'',80);
    $term=adm_cot_utm_slug($fields['utm_term']??'',80);
    $path=adm_cot_utm_path($fields['landing_path']??'/');
    if($source===''||$medium===''||$campaign===''){
        throw new RuntimeException('Origem, mídia e campanha são obrigatórias para gerar o link.');
    }
    $params=['utm_source'=>$source,'utm_medium'=>$medium,'utm_campaign'=>$campaign];
    if($content!=='')$params['utm_content']=$content;
    if($term!=='')$params['utm_term']=$term;
    $url='https://cotativa.com'.$path.'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986);
    return [
        'source'=>$source,'medium'=>$medium,'campaign'=>$campaign,
        'content'=>$content,'term'=>$term,'landing_path'=>$path,
        'url'=>$url,'campaign_key'=>hash('sha256',$url)
    ];
}

function adm_cot_utm_create(array $fields): array
{
    if(!adm_table_exists('cot_utm_campaigns'))
        throw new RuntimeException('A tabela de campanhas UTM ainda não está instalada.');
    $data=adm_cot_utm_build($fields);
    $db=adm_db();
    $q=$db->prepare("INSERT IGNORE INTO cot_utm_campaigns
        (campaign_key,source,medium,campaign,content,term,landing_path,url,active,created_by,created_at,updated_at)
        VALUES(?,?,?,?,?,?,?,?,1,?,NOW(),NOW())");
    $q->execute([
        $data['campaign_key'],$data['source'],$data['medium'],$data['campaign'],
        $data['content'],$data['term'],$data['landing_path'],$data['url'],
        (int)(adm_user()['id']??0)?:null
    ]);
    $created=$q->rowCount()===1;
    $q=$db->prepare("SELECT id,active FROM cot_utm_campaigns WHERE campaign_key=? LIMIT 1");
    $q->execute([$data['campaign_key']]);
    $item=$q->fetch()?:null;
    if(!$item)throw new RuntimeException('Falha ao localizar o link UTM após o cadastro.');
    if($created)adm_audit('cot_utm_campaign_created','utm_campaign',(string)$item['id'],
        ['campaign'=>$data['campaign'],'source'=>$data['source']]);
    return ['id'=>(int)$item['id'],'created'=>$created,
        'active'=>(bool)$item['active'],'url'=>$data['url']];
}

function adm_cot_utm_toggle(int $id,bool $active): void
{
    if($id<=0||!adm_table_exists('cot_utm_campaigns'))
        throw new RuntimeException('Campanha UTM não encontrada.');
    $q=adm_db()->prepare("UPDATE cot_utm_campaigns SET active=?,updated_at=NOW() WHERE id=?");
    $q->execute([$active?1:0,$id]);
    adm_audit($active?'cot_utm_campaign_reactivated':'cot_utm_campaign_archived',
        'utm_campaign',(string)$id);
}

function adm_cot_utm_report(int $days=30): array
{
    $days=adm_cot_conversion_days($days);
    $from=date('Y-m-d H:i:s',time()-$days*86400);
    $out=['days'=>$days,'available'=>false,'events_available'=>false,
        'rows'=>[],'totals'=>['saved'=>0,'active'=>0],
        'event_campaigns'=>[],'errors'=>[]];
    if(!adm_table_exists('cot_utm_campaigns')){
        $out['errors'][]='O gerenciador UTM será ativado após a migração do banco.';
        return $out;
    }
    try{
        $db=adm_db();
        $r=$db->query("SELECT COUNT(*) saved,COALESCE(SUM(active=1),0) active FROM cot_utm_campaigns")->fetch()?:[];
        $out['totals']=['saved'=>(int)($r['saved']??0),'active'=>(int)($r['active']??0)];
        $out['rows']=$db->query("SELECT id,source,medium,campaign,content,term,
            landing_path,url,active,created_at,updated_at
            FROM cot_utm_campaigns ORDER BY active DESC,id DESC LIMIT 200")->fetchAll()?:[];
        $out['available']=true;
    }catch(Throwable $e){
        adm_log('COT_UTM_LIST_ERROR',['error'=>$e->getMessage()]);
        $out['errors'][]='Não foi possível consultar os links UTM cadastrados.';
    }
    if(adm_table_exists('cot_interest_events')){
        try{
            $q=adm_db()->prepare("SELECT campaign,
                COALESCE(SUM(event_type='page_view'),0) views,
                COALESCE(SUM(event_type='whatsapp_click'),0) whatsapp,
                COALESCE(SUM(event_type='cta_click'),0) ctas
                FROM cot_interest_events
                WHERE created_at>=? AND campaign<>''
                GROUP BY campaign ORDER BY views DESC LIMIT 1000");
            $q->execute([$from]);
            foreach($q->fetchAll()?:[] as $row){
                $campaign=(string)$row['campaign'];
                $out['event_campaigns'][$campaign]=[
                    'views'=>(int)$row['views'],
                    'whatsapp'=>(int)$row['whatsapp'],
                    'ctas'=>(int)$row['ctas']
                ];
            }
            $out['events_available']=true;
        }catch(Throwable $e){
            adm_log('COT_UTM_EVENTS_ERROR',['error'=>$e->getMessage()]);
            $out['errors'][]='Eventos atribuídos às campanhas não estão disponíveis.';
        }
    }
    return $out;
}

function adm_view_utm(): void
{
    $days=adm_cot_conversion_days($_GET['period']??30);
    $data=adm_cot_utm_report($days);
    $saved=$data['available'];$events=$data['events_available'];
    $rows=$data['rows'];$focus=max(0,(int)($_GET['campaign']??0));
    $selected=null;
    foreach($rows as $row)if((int)$row['id']===$focus)$selected=$row;
    $admin=in_array(strtolower((string)(adm_user()['role']??'')),
        ['administrator','admin','superadmin','owner'],true);
    ?>
    <div class="cot-commercial-shell cot-marketing cot-utm">
      <section class="cot-commercial-hero">
        <div>
          <span class="eyebrow">COTATIVA · CAMPANHAS E RASTREABILIDADE</span>
          <h2>Gerenciador de UTMs</h2>
          <p>Crie links profissionais e padronizados para Google Ads, Instagram, Facebook, e-mails, WhatsApp e parcerias. Compare a campanha com os sinais realmente registrados pelo Painel de Interesse, sem atribuir vendas que não foram comprovadas.</p>
          <div class="cot-commercial-hero-actions">
            <a class="btn primary" href="#cot-utm-builder">Criar link rastreável</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('conversions'))?>">Ver conversões</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('interest'))?>">Painel de Interesse</a>
          </div>
        </div>
        <span class="cot-commercial-live on">LINKS PADRONIZADOS</span>
      </section>
      <?php foreach($data['errors'] as $error):?><div class="inline-note"><?=adm_e($error)?> Nenhum valor indisponível foi estimado.</div><?php endforeach;?>
      <div class="cot-commercial-kpis cot-utm-kpis">
        <article><span>Links cadastrados</span><strong><?=$saved?number_format($data['totals']['saved'],0,',','.'):'—'?></strong><small>Total histórico salvo</small></article>
        <article class="good"><span>Links ativos</span><strong><?=$saved?number_format($data['totals']['active'],0,',','.'):'—'?></strong><small>Links marcados como ativos no painel</small></article>
        <article><span>Campanhas com eventos</span><strong><?=$events?number_format(count($data['event_campaigns']),0,',','.'):'—'?></strong><small>Nomes de campanha com eventos medidos em <?=$days?> dias</small></article>
      </div>
      <?php if($selected):?>
        <section class="panel cot-utm-result" id="cot-utm-generated" role="status">
          <span class="eyebrow">LINK RASTREÁVEL · CAMPANHA #<?=(int)$selected['id']?></span>
          <h2><?=adm_e((string)$selected['campaign'])?></h2>
          <p class="muted">URL gerada e salva. Copie o link completo para utilizar na campanha.</p>
          <div class="cot-utm-copy-row">
            <input type="text" readonly value="<?=adm_e((string)$selected['url'])?>" aria-label="Link UTM completo">
            <button type="button" class="btn primary" data-cot-utm-copy="<?=adm_e((string)$selected['url'])?>">Copiar URL</button>
          </div>
          <small data-cot-utm-feedback aria-live="polite"></small>
        </section>
      <?php endif;?>
      <section class="panel cot-utm-builder" id="cot-utm-builder">
        <div class="panel-head"><div><span class="eyebrow">CRIADOR DE CAMPANHAS</span><h2>Novo link com rastreamento UTM</h2>
          <p>O destino é sempre uma página pública da Cotativa. A campanha usa nomes normalizados para facilitar comparações.</p></div></div>
        <?php if($admin&&$saved):?>
        <form method="post" class="cot-crm-form-grid cot-utm-form">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="cot_utm_campaign_create">
          <label><span>Origem (utm_source) *</span><select name="utm_source" required>
            <?php foreach(['google'=>'Google','instagram'=>'Instagram','facebook'=>'Facebook',
                'linkedin'=>'LinkedIn','whatsapp'=>'WhatsApp','email'=>'E-mail',
                'parceiros'=>'Parceiros','youtube'=>'YouTube','direct'=>'Direto'] as $key=>$name):?>
              <option value="<?=adm_e($key)?>"><?=adm_e($name)?></option>
            <?php endforeach;?>
          </select></label>
          <label><span>Meio (utm_medium) *</span><select name="utm_medium" required>
            <?php foreach(['cpc'=>'Pago / CPC','organic'=>'Orgânico','social'=>'Social',
                'email'=>'E-mail','referral'=>'Referência','whatsapp'=>'WhatsApp',
                'qr'=>'QR Code'] as $key=>$name):?>
              <option value="<?=adm_e($key)?>"><?=adm_e($name)?></option>
            <?php endforeach;?>
          </select></label>
          <label><span>Campanha (utm_campaign) *</span>
            <input name="utm_campaign" required maxlength="100" placeholder="ex.: google-ads-advogados-licitacoes"></label>
          <label><span>Destino no site</span>
            <input name="landing_path" value="/" required maxlength="220" placeholder="/segmentos/aquecedores/"></label>
          <label><span>Conteúdo (utm_content)</span>
            <input name="utm_content" maxlength="80" placeholder="ex.: anuncio-a"></label>
          <label><span>Termo (utm_term)</span>
            <input name="utm_term" maxlength="80" placeholder="ex.: campanha-pesquisa"></label>
          <button type="submit" class="btn primary">Gerar e salvar link</button>
        </form>
        <?php else:?>
          <p class="muted"><?=$admin?'A criação de links será liberada quando a tabela UTM estiver instalada.':'Somente administradores podem cadastrar ou arquivar campanhas UTM.'?></p>
        <?php endif;?>
      </section>
      <section class="panel cot-utm-library" id="cot-utm-library">
        <div class="panel-head"><div><span class="eyebrow">BIBLIOTECA DE LINKS</span><h2>Campanhas cadastradas</h2>
          <p>Visualizações e cliques são eventos de interesse atribuídos ao nome da campanha, não visitas únicas, leads ou vendas.</p></div>
          <div class="cot-periods"><?php foreach([7,30,90] as $period):?>
            <a href="<?=adm_e(adm_url('utm',['period'=>$period]))?>" class="<?=$days===$period?'active':''?>" <?=$days===$period?'aria-current="page"':''?>><?=$period?> dias</a>
          <?php endforeach;?></div>
        </div>
        <div class="cot-commercial-table-wrap"><table class="cot-commercial-table cot-utm-table">
          <thead><tr><th>Campanha / destino</th><th>Fonte / meio</th><th>Visualizações</th><th>WhatsApp</th><th>Status</th><th>Ações</th></tr></thead><tbody>
          <?php foreach($rows as $row):
            $campaign=(string)$row['campaign'];
            $metric=$data['event_campaigns'][$campaign]??null;
          ?><tr>
            <td><strong><?=adm_e($campaign)?></strong><small><?=adm_e((string)$row['landing_path'])?></small>
              <small><?=adm_e((string)$row['url'])?></small></td>
            <td><?=adm_e((string)$row['source'])?> / <?=adm_e((string)$row['medium'])?></td>
            <td class="cot-interest-highlight"><?=$events?number_format((int)($metric['views']??0),0,',','.'):'—'?></td>
            <td><?=$events?number_format((int)($metric['whatsapp']??0),0,',','.'):'—'?></td>
            <td><span class="pill <?=$row['active']?'on':'off'?>"><?=$row['active']?'Ativa':'Arquivada'?></span></td>
            <td><div class="cot-utm-row-actions">
              <button type="button" class="btn ghost" data-cot-utm-copy="<?=adm_e((string)$row['url'])?>">Copiar</button>
              <?php if($admin):?><form method="post">
                <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                <input type="hidden" name="action" value="cot_utm_campaign_toggle">
                <input type="hidden" name="campaign_id" value="<?=(int)$row['id']?>">
                <input type="hidden" name="enabled" value="<?=$row['active']?'0':'1'?>">
                <button class="btn ghost" type="submit"><?=$row['active']?'Arquivar':'Reativar'?></button>
              </form><?php endif;?>
              </div></td>
          </tr><?php endforeach;?>
          <?php if(!$rows):?><tr><td colspan="6">Nenhum link UTM cadastrado. Use o criador acima para iniciar o controle das campanhas.</td></tr><?php endif;?>
          </tbody></table></div>
        <p class="cot-commercial-disclaimer">Um link criado não é uma campanha publicada. Arquivar organiza a biblioteca, mas não invalida URLs que já foram publicadas. O histórico de visualizações depende da coleta anônima ativada na Cotativa; métricas de campanhas com o mesmo nome podem se somar e não são separadas por anúncio individual. Para leads atribuídos, confira Conversões, que utiliza somente parâmetros realmente salvos no cadastro.</p>
      </section>
    </div>
    <?php
}
