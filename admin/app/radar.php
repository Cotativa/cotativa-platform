<?php

declare(strict_types=1);

/**
 * Radar Cotativa — editorial intelligence foundation.
 * v4.9.0: taxonomy governance, article metadata, future video-ready fields
 * and a control-room view without exposing internal automation recipes publicly.
 */

function adm_radar_categories(): array
{
    if(!adm_table_exists('radar_categories')) return [];
    try{
        return adm_db()->query("SELECT * FROM radar_categories WHERE active=1 ORDER BY sort_order,id")->fetchAll()?:[];
    }catch(Throwable){return [];}
}

function adm_radar_article_rows(): array
{
    if(!adm_table_exists('articles')) return [];
    try{
        return adm_db()->query("SELECT id,slug,payload_json,updated_at FROM articles ORDER BY id DESC LIMIT 500")->fetchAll()?:[];
    }catch(Throwable){return [];}
}

function adm_radar_snapshot(): array
{
    $rows=adm_radar_article_rows();
    $published=0;$withCover=0;$videoReady=0;$categories=[];
    $meta=[];
    if(adm_table_exists('radar_content_meta')){
        try{
            foreach(adm_db()->query("SELECT * FROM radar_content_meta")->fetchAll()?:[] as $m){
                $meta[(string)$m['article_slug']]=$m;
            }
        }catch(Throwable){}
    }

    foreach($rows as $row){
        $payload=json_decode((string)($row['payload_json']??''),true);
        if(!is_array($payload)) continue;
        $published++;
        $cat=trim((string)($payload['category']??'Sem categoria'));
        if($cat==='') $cat='Sem categoria';
        $categories[$cat]=($categories[$cat]??0)+1;
        $cover=trim((string)($payload['image']??$payload['cover']??$payload['hero_image']??''));
        if($cover!=='') $withCover++;
        $m=$meta[(string)$row['slug']]??[];
        if(in_array((string)($m['video_status']??''),['script_ready','queued','generating','ready','published'],true)) $videoReady++;
    }
    arsort($categories);
    $dist=['draft_ready'=>0,'publish_queued'=>0,'not_distributed'=>0];
    if(adm_table_exists('radar_content_meta')){
        try{
            foreach(adm_db()->query("SELECT distribution_status,COUNT(*) n FROM radar_content_meta GROUP BY distribution_status")->fetchAll()?:[] as $d){
                $key=(string)$d['distribution_status'];$dist[$key]=(int)$d['n'];
            }
        }catch(Throwable){}
    }
    $socialAssets=['ready'=>0,'pending'=>0,'draft_image'=>0,'draft_text'=>0];
    if(adm_table_exists('radar_content_meta')){
        try{
            foreach(adm_db()->query("SELECT COALESCE(social_image_status,'pending') s,COUNT(*) n FROM radar_content_meta GROUP BY COALESCE(social_image_status,'pending')")->fetchAll()?:[] as $m){
                $key=(string)$m['s'];
                if($key==='ready')$socialAssets['ready']+=(int)$m['n']; else $socialAssets['pending']+=(int)$m['n'];
            }
        }catch(Throwable){}
    }
    if(adm_table_exists('social_posts')){
        try{
            $q=adm_db()->query("SELECT media_type,COUNT(*) n FROM social_posts WHERE source_type='radar' AND status NOT IN ('published','publishing') GROUP BY media_type")->fetchAll()?:[];
            foreach($q as $r){
                if((string)$r['media_type']==='image')$socialAssets['draft_image']+=(int)$r['n'];
                elseif((string)$r['media_type']==='text')$socialAssets['draft_text']+=(int)$r['n'];
            }
        }catch(Throwable){}
    }
    return [
        'articles'=>$published,
        'categories'=>count($categories),
        'with_cover'=>$withCover,
        'video_ready'=>$videoReady,
        'distribution_ready'=>adm_table_exists('social_posts'),
        'distribution'=>$dist,
        'social_assets'=>$socialAssets,
        'category_counts'=>$categories,
    ];
}

function adm_radar_autopilot_control_settings(): array
{
    $workspaceId=function_exists('adm_radar_social_workspace_id')?adm_radar_social_workspace_id():0;
    $imagePrefix=$workspaceId>0?'social_image_autopilot_'.$workspaceId.'_':'';

    return [
        'workspace_id'=>$workspaceId,
        'social_media_mode'=>in_array((string)adm_setting('social_autopilot_media_mode','video_only'),['video_only','mixed'],true)?(string)adm_setting('social_autopilot_media_mode','video_only'):'video_only',
        'radar_daily_cap'=>max(1,min(24,(int)adm_setting('radar_content_autopilot_daily_cap',6))),
        'radar_interval_minutes'=>max(30,min(1440,(int)adm_setting('radar_content_autopilot_interval_minutes',90))),
        'image_daily_cap'=>$imagePrefix!==''?max(1,min(30,(int)adm_setting($imagePrefix.'daily_cap',10))):10,
        'image_interval_minutes'=>$imagePrefix!==''?max(15,min(1440,(int)adm_setting($imagePrefix.'interval_minutes',60))):60,
        'video_daily_cap'=>max(1,min(12,(int)adm_setting('radar_video_auto_daily_cap',12))),
        'video_interval_minutes'=>max(30,min(1440,(int)adm_setting('radar_video_auto_interval_minutes',30))),
        'rapid_test_mode'=>(bool)adm_setting('radar_video_rapid_test_mode',true),
        'social_publish_gap_minutes'=>max(15,min(1440,(int)adm_setting('social_autopilot_publish_gap_minutes',30))),
        'editorial_quality_min_score'=>max(70,min(95,(int)adm_setting('radar_editorial_quality_min_score',82))),
        'ai_auto_recovery_enabled'=>(bool)adm_setting('ai_auto_recovery_enabled',true),
        'sync_enabled'=>function_exists('adm_social_autopilot_sync_enabled')?adm_social_autopilot_sync_enabled():(bool)adm_setting('social_autopilot_sync_enabled',true),
        'video_max_active'=>1,
    ];
}

function adm_radar_autopilot_save_settings(array $input): array
{
    $current=adm_radar_autopilot_control_settings();
    $workspaceId=(int)$current['workspace_id'];
    if($workspaceId<=0) throw new RuntimeException('Workspace Cotativa não encontrado para configurar o Full Autopilot.');

    $socialMediaMode=(string)($input['social_media_mode']??$current['social_media_mode']??'video_only');
    if(!in_array($socialMediaMode,['video_only','mixed'],true)) $socialMediaMode='video_only';

    $radarDaily=max(1,min(24,(int)($input['radar_daily_cap']??$current['radar_daily_cap'])));
    $radarInterval=max(30,min(1440,(int)($input['radar_interval_minutes']??$current['radar_interval_minutes'])));
    $imageDaily=max(1,min(30,(int)($input['image_daily_cap']??$current['image_daily_cap'])));
    $imageInterval=max(15,min(1440,(int)($input['image_interval_minutes']??$current['image_interval_minutes'])));
    $videoDaily=max(1,min(12,(int)($input['video_daily_cap']??$current['video_daily_cap'])));
    $videoInterval=max(30,min(1440,(int)($input['video_interval_minutes']??$current['video_interval_minutes'])));
    $publishGap=max(15,min(1440,(int)($input['social_publish_gap_minutes']??$current['social_publish_gap_minutes'])));
    $quality=max(70,min(95,(int)($input['editorial_quality_min_score']??$current['editorial_quality_min_score'])));
    $aiRecovery=(string)($input['ai_auto_recovery_enabled']??(!empty($current['ai_auto_recovery_enabled'])?'1':'0'))==='1';

    adm_set_setting('radar_content_autopilot_enabled',true,'bool');
    adm_set_setting('radar_content_autopilot_daily_cap',$radarDaily,'int');
    adm_set_setting('radar_content_autopilot_interval_minutes',$radarInterval,'int');
    adm_set_setting('radar_editorial_quality_min_score',$quality,'int');
    adm_set_setting('ai_auto_recovery_enabled',$aiRecovery,'bool');

    adm_set_setting('social_autopilot_media_mode',$socialMediaMode);
    $prefix='social_image_autopilot_'.$workspaceId.'_';
    $imagesAutomatic=$socialMediaMode==='mixed';
    adm_set_setting($prefix.'enabled',$imagesAutomatic,'bool');
    adm_set_setting($prefix.'mode',$imagesAutomatic?'automatic':'paused');
    adm_set_setting($prefix.'source_mode',(string)adm_setting($prefix.'source_mode','mixed'));
    adm_set_setting($prefix.'daily_cap',$imageDaily,'int');
    adm_set_setting($prefix.'interval_minutes',$imageInterval,'int');

    adm_set_setting('radar_video_auto_create',true,'bool');
    adm_set_setting('radar_video_auto_publish',true,'bool');
    adm_set_setting('radar_video_auto_daily_cap',$videoDaily,'int');
    adm_set_setting('radar_video_auto_interval_minutes',$videoInterval,'int');
    adm_set_setting('radar_video_auto_max_active',1,'int');
    adm_set_setting('radar_video_youtube_auto_publish',true,'bool');

    adm_set_setting('social_autopilot_publish_gap_minutes',$publishGap,'int');
    adm_set_setting('social_autopilot_sync_enabled',true,'bool');
    adm_set_setting('full_autopilot_profile',$socialMediaMode==='video_only'?'video_first_sync':'custom_sync');

    $saved=[
        'social_media_mode'=>$socialMediaMode,
        'radar_daily_cap'=>$radarDaily,
        'radar_interval_minutes'=>$radarInterval,
        'image_daily_cap'=>$imageDaily,
        'image_interval_minutes'=>$imageInterval,
        'video_daily_cap'=>$videoDaily,
        'video_interval_minutes'=>$videoInterval,
        'social_publish_gap_minutes'=>$publishGap,
        'editorial_quality_min_score'=>$quality,
        'ai_auto_recovery_enabled'=>$aiRecovery,
        'sync_enabled'=>true,
        'video_max_active'=>1,
    ];

    adm_audit('radar_full_autopilot_settings_saved','system','full-autopilot',$saved);
    return $saved;
}

function adm_view_radar(): void
{
    $s=adm_radar_snapshot();
    $imageStats=function_exists('adm_radar_image_stats')?adm_radar_image_stats():['ready'=>0,'partial'=>0,'pending'=>0,'failed'=>0];
    $lastImage=function_exists('adm_radar_image_last_generated')?adm_radar_image_last_generated():[];
    $videoStats=function_exists('adm_radar_video_stats')?adm_radar_video_stats():['ready'=>0,'pending'=>0,'failed'=>0,'blocked'=>0];
    $videoCap=function_exists('adm_radar_video_capability')?adm_radar_video_capability():['ready'=>false,'ffmpeg'=>'','gd'=>false,'exec'=>false];
    $videoDailyUsed=function_exists('adm_radar_video_github_daily_count')?adm_radar_video_github_daily_count():0;
    $videoAuto=function_exists('adm_radar_video_auto_config')?adm_radar_video_auto_config():['enabled'=>false,'interval_minutes'=>180,'daily_cap'=>4,'max_active'=>1,'last_status'=>''];
    $videoAutoToday=function_exists('adm_radar_video_auto_daily_count')?adm_radar_video_auto_daily_count():0;
    $contentAuto=function_exists('adm_radar_content_autopilot_config')?adm_radar_content_autopilot_config():['enabled'=>false,'daily_cap'=>3,'interval_minutes'=>360,'last_status'=>''];
    $contentAutoToday=function_exists('adm_radar_content_autopilot_daily_count')?adm_radar_content_autopilot_daily_count():0;
    $autopilotControl=adm_radar_autopilot_control_settings();
    $syncState=((int)($autopilotControl['workspace_id']??0)>0 && function_exists('adm_social_autopilot_sync_state'))
        ?adm_social_autopilot_sync_state((int)$autopilotControl['workspace_id'])
        :['enabled'=>false,'open'=>false,'reason'=>'indisponível','next_publish_at'=>'','last_published_at'=>'','generation'=>[],'publish_job'=>[]];
    $youtubeReady=((int)($autopilotControl['workspace_id']??0)>0 && function_exists('adm_radar_video_youtube_ready'))
        ?adm_radar_video_youtube_ready((int)$autopilotControl['workspace_id'])
        :false;
    $youtubePrivacy=(string)adm_setting('radar_video_youtube_privacy','public');
    $videoProgress=['percent'=>0,'stage'=>'Aguardando vídeo','style'=>'','status'=>'','slug'=>''];
    try{
        $vp=adm_db()->query("SELECT article_slug,video_progress_percent,video_progress_stage,video_style,video_template,video_theme,video_status
            FROM radar_content_meta WHERE COALESCE(video_request_id,'')<>''
            ORDER BY video_requested_at DESC LIMIT 1")->fetch()?:[];
        $tpl=(string)($vp['video_template']??'');
        $theme=(string)($vp['video_theme']??'');
        $tplLabel=function_exists('adm_radar_video_master_template_catalog')?(string)(adm_radar_video_master_template_catalog()[$tpl]['label']??$tpl):$tpl;
        $themeLabel=function_exists('adm_radar_video_theme_catalog')?(string)(adm_radar_video_theme_catalog()[$theme]['label']??$theme):$theme;
        $visualLabel=trim($tplLabel.($themeLabel!==''?' · '.$themeLabel:''));
        $videoProgress=[
            'percent'=>(int)($vp['video_progress_percent']??0),
            'stage'=>(string)($vp['video_progress_stage']??'Aguardando vídeo'),
            'style'=>$visualLabel!==''?$visualLabel:(string)($vp['video_style']??''),
            'status'=>(string)($vp['video_status']??''),
            'slug'=>(string)($vp['article_slug']??''),
        ];
    }catch(Throwable){}
    $cats=adm_radar_categories();
    $rows=adm_radar_article_rows();
    ?>
    <section class="command-hero">
      <div class="command-hero-copy">
        <span class="eyebrow">RADAR COTATIVA · EDITORIAL INTELLIGENCE</span>
        <h2>Conteúdo que cresce organizado e trabalha em vários canais.</h2>
        <p>O Radar nasce como uma central editorial premium: categorias governadas, clusters, capas, distribuição social e estrutura pronta para vídeo com IA — sem expor a engenharia interna da Cotativa.</p>
        <div class="form-actions">
          <a class="btn primary" href="/conteudos/" target="_blank" rel="noopener">Abrir Radar público ↗</a>
          <a class="btn ghost" href="<?=adm_e(adm_url('articles'))?>">Gerenciar conteúdos</a>
          <a class="btn ghost" href="<?=adm_e(adm_url('social-media'))?>">Distribuição social</a>
        </div>
      </div>
      <div class="command-live-status">
        <small>ESTRUTURA</small>
        <strong>RADAR ATIVO</strong>
        <span>Conteúdo + social + vídeo em Full Autopilot</span>
        <span>Vídeo IA: criação automática ativa</span>
        <em>v<?=COTATIVA_ADMIN_VERSION?></em>
      </div>
    </section>
    <?php if(in_array(strtolower((string)(adm_user()['role']??'')),['administrator','admin','superadmin','owner'],true)) adm_github_executor_render_panel('radar_video');?>

    <div class="command-kpis">
      <article><span>Conteúdos</span><strong><?=number_format((int)$s['articles'],0,',','.')?></strong><small>registros editoriais</small></article>
      <article><span>Categorias em uso</span><strong><?=number_format((int)$s['categories'],0,',','.')?></strong><small>crescimento controlado</small></article>
      <article class="<?=((int)$s['with_cover']<(int)$s['articles'])?'warn':'good'?>"><span>Com capa</span><strong><?=number_format((int)$s['with_cover'],0,',','.')?></strong><small>capa visual pronta</small></article>
      <article><span>Vídeo preparado</span><strong><?=number_format((int)$s['video_ready'],0,',','.')?></strong><small>roteiro/geração/publicação futura</small></article>
    </div>

    <section class="panel" id="full-autopilot-config" style="margin-top:14px">
      <div class="panel-head">
        <div><span class="eyebrow">FULL AUTOPILOT · SYNC</span><h2>Você define o ritmo. O sistema gera quando puder publicar.</h2></div>
        <span class="pill on">CONFIGURÁVEL</span>
      </div>
      <p class="muted">Modo sincronizado: <strong>GEROU → QUALITY GATE → PUBLICA</strong>. A estratégia padrão da Cotativa agora é <strong>VÍDEO FIRST</strong>: a Video Factory abastece Instagram Reels + Facebook Reels + YouTube com os vídeos verticais premium; cards estáticos automáticos ficam pausados. Se você quiser voltar a misturar vídeo + imagem, basta alterar a estratégia abaixo.</p>
      <form method="post" class="field-grid">
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
        <input type="hidden" name="action" value="radar_autopilot_save">

        <label><span>Estratégia social</span><select name="social_media_mode">
          <option value="video_only" <?=$autopilotControl['social_media_mode']==='video_only'?'selected':''?>>Vídeo First · Reels + YouTube</option>
          <option value="mixed" <?=$autopilotControl['social_media_mode']==='mixed'?'selected':''?>>Mista · vídeos + imagens</option>
        </select></label>
        <label><span>Destino preferido</span><input type="text" value="Instagram Reels + Facebook Reels + YouTube" disabled></label>

        <label><span>Radar · conteúdos por dia</span><input type="number" name="radar_daily_cap" min="1" max="24" step="1" value="<?=(int)$autopilotControl['radar_daily_cap']?>"></label>
        <label><span>Radar · intervalo mínimo</span><select name="radar_interval_minutes">
          <?php foreach([30,45,60,90,120,180,240,360,480,720,1440] as $m):?><option value="<?=$m?>" <?=(int)$autopilotControl['radar_interval_minutes']===$m?'selected':''?>><?=$m<60?$m.' min':number_format($m/60,1,',','').' h'?></option><?php endforeach;?>
        </select></label>

        <label><span>Imagens sociais · por dia (modo misto)</span><input type="number" name="image_daily_cap" min="1" max="30" step="1" value="<?=(int)$autopilotControl['image_daily_cap']?>"></label>
        <label><span>Imagens sociais · intervalo (modo misto)</span><select name="image_interval_minutes">
          <?php foreach([15,30,45,60,90,120,180,240,360,720,1440] as $m):?><option value="<?=$m?>" <?=(int)$autopilotControl['image_interval_minutes']===$m?'selected':''?>><?=$m<60?$m.' min':number_format($m/60,1,',','').' h'?></option><?php endforeach;?>
        </select></label>

        <label><span>Vídeos · por dia</span><input type="number" name="video_daily_cap" min="1" max="12" step="1" value="<?=(int)$autopilotControl['video_daily_cap']?>"></label>
        <label><span>Vídeos · intervalo mínimo</span><select name="video_interval_minutes">
          <?php foreach([30,60,90,120,180,240,360,480,720,1440] as $m):?><option value="<?=$m?>" <?=(int)$autopilotControl['video_interval_minutes']===$m?'selected':''?>><?=$m<60?$m.' min':number_format($m/60,1,',','').' h'?></option><?php endforeach;?>
        </select></label>

        <label><span>Instagram/Facebook · intervalo entre publicações</span><select name="social_publish_gap_minutes">
          <?php foreach([15,30,45,60,90,120,180,240,360,720] as $m):?><option value="<?=$m?>" <?=(int)$autopilotControl['social_publish_gap_minutes']===$m?'selected':''?>><?=$m<60?$m.' min':number_format($m/60,1,',','').' h'?></option><?php endforeach;?>
        </select></label>
        <label><span>Editorial Quality Gate · score mínimo</span><input type="number" name="editorial_quality_min_score" min="70" max="95" step="1" value="<?=(int)$autopilotControl['editorial_quality_min_score']?>"></label>

        <label><span>Auto-Recovery Gemini (Radar)</span><select name="ai_auto_recovery_enabled">
          <option value="1" <?=!empty($autopilotControl['ai_auto_recovery_enabled'])?'selected':''?>>Ativado · até 4 tentativas com espera progressiva</option>
          <option value="0" <?=empty($autopilotControl['ai_auto_recovery_enabled'])?'selected':''?>>Desativado · erros ficam para revisão</option>
        </select></label>
        <label><span>Renders de vídeo simultâneos</span><input type="number" value="1" disabled></label>
        <div class="form-actions"><button class="btn primary" type="submit">Salvar configuração do Full Autopilot</button></div>
      </form>
      <div class="system-list" style="margin-top:14px">
        <div><span>Estratégia social</span><strong class="ok"><?=$autopilotControl['social_media_mode']==='video_only'?'VÍDEO FIRST · REELS + YOUTUBE':'MISTA · VÍDEO + IMAGEM'?></strong></div>
        <div><span>Recuperação Gemini</span><strong class="<?=!empty($autopilotControl['ai_auto_recovery_enabled'])?'ok':'warn'?>"><?=!empty($autopilotControl['ai_auto_recovery_enabled'])?'ATIVA · RETRY SEGURO':'DESLIGADA'?></strong></div>
        <div><span>Teste rápido de vídeo</span><strong class="<?=!empty($autopilotControl['rapid_test_mode'])?'ok':''?>"><?=!empty($autopilotControl['rapid_test_mode'])?'ATIVO · 30 MIN · ATÉ 12/DIA':'DESLIGADO'?></strong></div>
        <div><span>Sincronismo gerar → publicar</span><strong class="<?=!empty($syncState['enabled'])?'ok':'warn'?>"><?=!empty($syncState['enabled'])?'ATIVO':'DESLIGADO'?></strong></div>
        <div><span>Status agora</span><strong class="<?=!empty($syncState['open'])?'ok':''?>"><?php
          $syncReason=(string)($syncState['reason']??'');
          echo adm_e(match($syncReason){
            'ready'=>'JANELA LIVRE · PODE GERAR',
            'publish_inflight'=>'PUBLICANDO AGORA',
            'generation_inflight'=>'GERANDO · PUBLICA AO CONCLUIR',
            'waiting_publish_window'=>'AGUARDANDO JANELA META',
            'channels_missing'=>'META NÃO PRONTA · VERIFICAR CANAIS',
            default=>mb_strtoupper($syncReason?:'AGUARDANDO')
          });
        ?></strong></div>
        <div><span>Canais Meta</span><strong class="<?=!empty($syncState['channels_ready'])?'ok':'warn'?>"><?=!empty($syncState['channels_ready'])?'PRONTOS':'ATENÇÃO'?></strong></div>
        <div><span>YouTube Autopilot</span><strong class="<?=$youtubeReady?'ok':'warn'?>"><?=$youtubeReady?'PRONTO · '.mb_strtoupper($youtubePrivacy):'NÃO CONECTADO/SELECIONADO'?></strong></div>
        <div><span>Próxima janela Meta</span><strong><?=adm_e((string)($syncState['next_publish_at']??'')?:'agora')?></strong></div>
        <div><span>Última publicação confirmada</span><strong><?=adm_e((string)($syncState['last_published_at']??'')?:'nenhuma ainda')?></strong></div>
      </div>
      <div class="inline-note"><strong>Configuração atual:</strong> <?=$autopilotControl['social_media_mode']==='video_only'?'<strong>VÍDEO FIRST</strong> · imagens sociais automáticas pausadas · ':'Modo misto · Imagens '.(int)$autopilotControl['image_daily_cap'].'/dia · '?>Radar <?=(int)$autopilotControl['radar_daily_cap']?>/dia · Vídeos <?=(int)$autopilotControl['video_daily_cap']?>/dia · Publicações a cada <?=number_format((int)$autopilotControl['social_publish_gap_minutes']/60,1,',','')?>h · Gate editorial ≥ <?=(int)$autopilotControl['editorial_quality_min_score']?>/100. <strong>Regra Sync:</strong> não gerar mídia para deixá-la parada; o vídeo aprovado entra na fila dos canais assim que a janela está livre.</div>
    </section>

    <div class="dash-grid">
      <section class="panel span-2">
        <div class="panel-head"><div><span class="eyebrow">TAXONOMIA GOVERNADA</span><h2>Pilares do Radar</h2></div><span class="soft-tag"><?=count($cats)?> pilares base</span></div>
        <p class="muted">Categorias podem crescer, mas não nascem por impulso. O motor poderá sugerir uma nova categoria somente quando houver volume, identidade temática e necessidade real de navegação.</p>
        <div class="radar-category-grid">
          <?php foreach($cats as $c):?>
            <article>
              <span class="eyebrow">PILAR</span>
              <strong><?=adm_e((string)$c['name'])?></strong>
              <p><?=adm_e((string)$c['description'])?></p>
              <small>slug: <?=adm_e((string)$c['slug'])?> · promoção com <?=(int)$c['min_articles_to_promote']?>+ conteúdos</small>
            </article>
          <?php endforeach;?>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">DISTRIBUIÇÃO</span><h2>Um conteúdo, vários destinos</h2></div></div>
        <div class="system-list">
          <div><span>Radar público</span><strong class="ok">BASE</strong></div>
          <div><span>Instagram</span><strong class="ok">Reels automáticos</strong></div>
          <div><span>Facebook</span><strong class="ok">Reels automáticos</strong></div>
          <div><span>Prontos no Social</span><strong><?=number_format((int)($s['distribution']['draft_ready']??0),0,',','.')?></strong></div>
          <div><span>YouTube</span><strong class="<?=$youtubeReady?'ok':'warn'?>"><?=$youtubeReady?'Publicação automática':'Conectar/selecionar canal'?></strong></div>
          <div><span>Google Perfil</span><strong>Aguardando API</strong></div>
        </div>
      </section>
    </div>

    <div class="dash-grid" style="margin-top:14px">
      <section class="panel span-2">
        <div class="panel-head"><div><span class="eyebrow">PIPELINE</span><h2>Conteúdo → capa → social → vídeo</h2></div><span class="soft-tag">FOUNDATION</span></div>
        <div class="check-grid">
          <div><b>1</b><span><strong>Pauta</strong><small>tema, intenção, cluster e jornada</small></span></div>
          <div><b>2</b><span><strong>Artigo</strong><small>conteúdo, SEO, FAQ e links internos</small></span></div>
          <div><b>3</b><span><strong>Capa</strong><small>hero + social sem imagem fictícia</small></span></div>
          <div><b>4</b><span><strong>Distribuição</strong><small>Instagram, Facebook e YouTube</small></span></div>
          <div><b>5</b><span><strong>Vídeo IA</strong><small>campos e estados já previstos para futura Video Factory</small></span></div>
          <div><b>6</b><span><strong>Resultado</strong><small>indexação, tráfego, cliques e leads</small></span></div>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">CATEGORIAS ATUAIS</span><h2>Distribuição editorial</h2></div></div>
        <div class="system-list">
          <?php if(!$s['category_counts']):?><div><span>Sem conteúdo ainda</span><strong>—</strong></div><?php else: foreach(array_slice($s['category_counts'],0,8,true) as $name=>$count):?>
            <div><span><?=adm_e((string)$name)?></span><strong><?=number_format((int)$count,0,',','.')?></strong></div>
          <?php endforeach; endif;?>
        </div>
      </section>
    </div>

    <section class="panel" style="margin-top:14px">
      <div class="panel-head"><div><span class="eyebrow">DESIGN SYSTEM</span><h2>Radar DS v1</h2></div><span class="pill on">ATIVO</span></div>
      <p class="muted">Direção técnica oficial: cards e capas com ilustração premium; páginas internas com fotografia real/contextual, hierarquia forte, respiro, cenas modulares e motion discreto.</p>
      <div class="system-list">
        <div><span>Card / capa</span><strong>Ilustração premium</strong></div>
        <div><span>Conteúdo interno</span><strong>Imagem real</strong></div>
        <div><span>Layout</span><strong>Editorial landing page</strong></div>
        <div><span>Motion</span><strong>Discreto + acessível</strong></div>
      </div>
      <div class="inline-note"><strong>Guardrail:</strong> sem pixel art, terminal/hacker, neon gamer, banco genérico ou paredes de texto.</div>
    </section>

    <section class="panel" style="margin-top:14px">
      <div class="panel-head"><div><span class="eyebrow">RADAR IMAGE ENGINE · v4.9.12</span><h2>Ilustração no card. Imagem realista no conteúdo.</h2></div><span class="pill on">FREE ONLY</span></div>
      <p class="muted">ZERO-COST LOCK ativo: Cloudflare Workers AI Free é o provedor principal; Hugging Face Free pode atuar como fallback. Nenhum modelo pago é chamado automaticamente. Gera capa ilustrada 16:9, derivado social vertical e até <?=number_format((int)adm_setting('radar_internal_images_per_article',2),0,',','.')?> imagens internas realistas por conteúdo. Artigos antigos sem prompts internos agora recebem direção visual contextual automaticamente, sem consumir uma chamada extra de IA de texto. Limite local calibrado em 150 requisições/dia para trabalhar dentro da franquia gratuita oficial do Cloudflare Workers AI com margem de segurança.</p>
      <div class="system-list" style="margin:14px 0">
        <div><span>Prontos</span><strong class="ok"><?=number_format((int)$imageStats['ready'],0,',','.')?></strong></div>
        <div><span>Parciais</span><strong><?=number_format((int)$imageStats['partial'],0,',','.')?></strong></div>
        <div><span>Pendentes</span><strong><?=number_format((int)$imageStats['pending'],0,',','.')?></strong></div>
        <div><span>Falhas</span><strong class="<?=((int)$imageStats['failed']>0)?'warn':'ok'?>"><?=number_format((int)$imageStats['failed'],0,',','.')?></strong></div>
      </div>
      <?php if(!empty($lastImage['created_at'])):
        $lastModel=(string)($lastImage['model']??'');
        $lastModelShort=$lastModel!==''?basename($lastModel):'modelo não informado';
        $lastWhen=strtotime((string)$lastImage['created_at']);
      ?>
      <div class="inline-note" style="margin:0 0 14px">
        <strong>Última imagem gerada</strong><br>
        <?=adm_e((string)($lastImage['provider_label']??$lastImage['provider']??'Provedor'))?> ·
        <?=adm_e($lastModelShort)?> ·
        <?=adm_e($lastWhen?date('H:i',$lastWhen):(string)$lastImage['created_at'])?> ·
        <strong>FREE</strong>
        <?php if(!empty($lastImage['slug'])):?><span class="muted"> · <?=adm_e((string)$lastImage['slug'])?></span><?php endif;?>
      </div>
      <?php else:?>
      <div class="inline-note" style="margin:0 0 14px"><strong>Última imagem gerada</strong><br><span class="muted">Ainda não há geração registrada pelo Radar Image Engine.</span></div>
      <?php endif;?>
      <div class="form-actions">
        <form method="post" style="margin:0">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="radar_image_generate_pending">
          <input type="hidden" name="limit" value="1">
          <button class="btn primary" type="submit">Completar 1 conteúdo visual</button>
        </form>
        <form method="post" style="margin:0">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="radar_image_upgrade_legacy">
          <input type="hidden" name="limit" value="1">
          <button class="btn ghost" type="submit">Melhorar 1 visual antigo</button>
        </form>
      </div>
      <p class="muted" style="margin-top:10px">Modo: <strong>FREE ONLY</strong> · Provedor principal: <strong><?=adm_e(function_exists('adm_radar_image_provider')?adm_radar_image_provider():'cloudflare')?></strong> · Uso local hoje: <strong><?=function_exists('adm_radar_image_daily_requests')?adm_radar_image_daily_requests():0?> / <?=function_exists('adm_radar_image_daily_cap')?adm_radar_image_daily_cap():150?></strong>. CAPA = ilustração · EDITORIAL = imagem realista · SOCIAL = derivado 4:5. Quality Gate, retry de parcial e trava anti-job duplicado ativos.</p>
    </section>

    <section class="panel" style="margin-top:14px">
      <div class="panel-head"><div><span class="eyebrow">VIDEO FACTORY · v5.5.0</span><h2>Real Template System · Template + Theme + Icon Pack + Motion.</h2></div><span class="pill on">AUTOPILOT → BIBLIOTECA</span></div>
      <p class="muted">A Video Factory roda em <strong>Full Autopilot</strong>: conteúdos do Radar com pacote visual pronto entram sozinhos na fila, um render por vez. Primeiro escolhe 1 de <strong>8 templates estruturais</strong>, depois 1 de <strong>6 themes</strong>, 1 de <strong>5 packs de ícones</strong> e só então aplica motion/shaders. O MP4 passa pelo Video Quality Gate e pelo Social Quality Gate antes de seguir automaticamente para Instagram + Facebook.</p>
      <div class="system-list" style="margin:14px 0">
        <div><span>FFmpeg local</span><strong class="<?=!empty($videoCap['local']['ready'])?'ok':'warn'?>"><?=!empty($videoCap['local']['ready'])?'PRONTO':'INDISPONÍVEL'?></strong></div>
        <div><span>GD no servidor</span><strong class="<?=!empty($videoCap['local']['gd'])?'ok':'warn'?>"><?=!empty($videoCap['local']['gd'])?'OK':'NÃO CONFIRMADO'?></strong></div>
        <div><span>GitHub Actions</span><strong class="<?=!empty($videoCap['github']['ready'])?'ok':'warn'?>"><?=!empty($videoCap['github']['ready'])?'CONECTADO':'NÃO DISPONÍVEL'?></strong></div>
        <div><span>Templates reais</span><strong class="ok">8 · DOM INDEPENDENTE</strong></div>
        <div><span>Themes</span><strong class="ok">6 · BLUE / LIGHT / NAVY / GREEN / GRAPHITE</strong></div>
        <div><span>Icon packs</span><strong class="ok">5 · LUCIDE / TABLER / PHOSPHOR / HEROICONS / CARBON</strong></div>
        <div><span>Marca d'água Cotativa</span><strong class="<?=((bool)adm_setting('radar_video_watermark_enabled',true))?'ok':'warn'?>"><?=((bool)adm_setting('radar_video_watermark_enabled',true))?strtoupper((string)adm_setting('radar_video_watermark_mode','subtle')).' · '.strtoupper((string)adm_setting('radar_video_watermark_variant','auto')):'OFF'?></strong></div>
        <div><span>Motion engine</span><strong class="ok">HYPERFRAMES 0.8.81 · 45 MOTIONS</strong></div>
        <div><span>Fallback</span><strong>REVIDEO 0.11.0</strong></div>
        <div><span>Auto-importação</span><strong class="<?=((bool)adm_setting('radar_video_auto_import',true))?'ok':'warn'?>"><?=((bool)adm_setting('radar_video_auto_import',true))?'ATIVA':'DESLIGADA'?></strong></div>
        <div><span>Criação automática</span><strong class="<?=!empty($videoAuto['enabled'])?'ok':'warn'?>"><?=!empty($videoAuto['enabled'])?'ATIVA · '.(int)$videoAutoToday.'/'.(int)$videoAuto['daily_cap'].' HOJE':'DESLIGADA'?></strong></div>
        <div><span>Cadência piloto</span><strong><?=number_format((int)$videoAuto['interval_minutes']/60,1,',','')?>h · 1 POR VEZ</strong></div>
        <div><span>Publicação automática</span><strong class="<?=((bool)adm_setting('radar_video_auto_publish',true))?'ok':'warn'?>"><?=((bool)adm_setting('radar_video_auto_publish',true))?'ATIVA · QUALITY GATE':'DESLIGADA'?></strong></div>
        <div><span>Provedor ativo</span><strong><?=adm_e((string)($videoCap['provider_label']??'Bloqueado'))?></strong></div>
        <div><span>Vídeos prontos</span><strong class="ok"><?=number_format((int)$videoStats['ready'],0,',','.')?></strong></div>
        <div><span>Pendentes</span><strong><?=number_format((int)$videoStats['pending'],0,',','.')?></strong></div>
      </div>
      <div class="video-factory-progress" data-radar-video-progress data-endpoint="/admin/api/radar-video-progress.php">
        <div class="video-factory-progress-head">
          <span><strong data-radar-video-stage><?=adm_e((string)$videoProgress['stage'])?></strong><small data-radar-video-style><?=adm_e((string)($videoProgress['style']?:'Automático inteligente'))?></small></span>
          <b data-radar-video-percent><?=max(0,min(100,(int)$videoProgress['percent']))?>%</b>
        </div>
        <div class="operation-track"><i data-radar-video-bar style="width:<?=max(0,min(100,(int)$videoProgress['percent']))?>%"></i></div>
        <p data-radar-video-message>Radar → fila automática → Template + Theme → HyperFrames → Video Quality Gate → Social Quality Gate → Instagram + Facebook.</p>
      </div>
      <div class="video-style-chips" aria-label="Templates reais da Video Factory">
        <span>SaaS Dashboard</span><span>Editorial Premium</span><span>Dark Neon Tech</span><span>Corporate Minimal</span>
        <span>Performance Ads</span><span>Social Cards</span><span>Case Before / After</span><span>Explainer Vertical</span>
      </div>
      <div class="form-actions">
        <form method="post" style="margin:0">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="radar_video_generate_pending">
          <input type="hidden" name="limit" value="1">
          <button class="btn primary" type="submit">Gerar 1 vídeo agora</button>
        </form>
        <?php if(in_array((string)$videoProgress['status'],['failed','blocked'],true)&&trim((string)$videoProgress['slug'])!==''):?>
        <form method="post" style="margin:0">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="radar_video_reset_generate">
          <input type="hidden" name="slug" value="<?=adm_e((string)$videoProgress['slug'])?>">
          <button class="btn primary" type="submit">Resetar + gerar novamente</button>
        </form>
        <form method="post" style="margin:0">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="radar_video_reset">
          <input type="hidden" name="slug" value="<?=adm_e((string)$videoProgress['slug'])?>">
          <button class="btn ghost" type="submit">Só resetar processo</button>
        </form>
        <?php endif;?>
        <a class="btn ghost" href="<?=adm_e(adm_url('social-media-library'))?>">Abrir Biblioteca Social</a>
      </div>
      <p class="muted" style="margin-top:10px"><strong>Modo Observação:</strong> cria até <strong><?=(int)$videoAuto['daily_cap']?> vídeos/dia</strong>, com intervalo mínimo de <strong><?=number_format((int)$videoAuto['interval_minutes']/60,1,',','')?>h</strong> e somente <strong>1 render ativo</strong>. Depois do Quality Gate, Instagram e Facebook entram automaticamente na fila de publicação. O botão continua disponível para testes manuais e variações.</p>
      <p class="muted" style="margin-top:10px">Formato: <strong>1080×1920</strong> · <strong>30 fps</strong> · cerca de <strong>17 s</strong> · <strong>HyperFrames 0.8.81</strong> como principal · <strong>Revideo 0.11.0</strong> como fallback · 8 templates reais + 6 themes + Iconify multipack + watermark Cotativa adaptativa + GSAP + kinetic typography + parallax + shaders · importação automática para a Biblioteca Social · <strong><?=number_format((int)$videoDailyUsed,0,',','.')?>/<?=number_format((int)adm_setting('radar_video_github_daily_cap',30),0,',','.')?> renders usados hoje</strong> · ZERO API paga de vídeo.</p>
    </section>

    <section class="panel" style="margin-top:14px">
      <div class="panel-head"><div><span class="eyebrow">RADAR CONTENT AUTOPILOT</span><h2>Conteúdo novo sem perder o padrão editorial.</h2></div><span class="pill on">FULL AUTO · QUALITY FIRST · CONFIGURÁVEL</span></div>
      <p class="muted">O Radar cria sozinho até <strong><?=(int)$contentAuto['daily_cap']?> conteúdos/dia</strong>, com rotação dos pilares e intervalo mínimo de <strong><?=number_format((int)$contentAuto['interval_minutes']/60,1,',','')?>h</strong>. Os limites acima podem ser alterados a qualquer momento no painel Full Autopilot. Antes de entrar no site, cada artigo precisa passar pelo <strong>Editorial Quality Gate</strong> com score mínimo de <strong><?=(int)adm_setting('radar_editorial_quality_min_score',82)?>/100</strong>, estrutura, profundidade, FAQ, originalidade e antirrepetição.</p>
      <div class="system-list" style="margin:14px 0">
        <div><span>Criação automática</span><strong class="<?=!empty($contentAuto['enabled'])?'ok':'warn'?>"><?=!empty($contentAuto['enabled'])?'ATIVA':'DESLIGADA'?></strong></div>
        <div><span>Gerados hoje</span><strong><?=number_format($contentAutoToday,0,',','.')?> / <?=(int)$contentAuto['daily_cap']?></strong></div>
        <div><span>Quality Gate</span><strong class="ok">≥ <?=(int)adm_setting('radar_editorial_quality_min_score',82)?>/100</strong></div>
        <div><span>Último estado</span><strong><?=adm_e((string)($contentAuto['last_status']??''))?></strong></div>
      </div>
      <p class="muted">O formulário abaixo continua apenas como atalho opcional para quando você quiser forçar um tema específico; ele não é necessário para o Autopilot funcionar.</p>
      <form method="post" class="field-grid">
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
        <input type="hidden" name="action" value="radar_generate_article">
        <label><span>Tema opcional</span><input type="text" name="topic" placeholder="Ex.: por que minha empresa não aparece no Google"></label>
        <label><span>Pilar</span><select name="category_slug"><option value="">Deixar a IA escolher</option><?php foreach($cats as $c):?><option value="<?=adm_e((string)$c['slug'])?>"><?=adm_e((string)$c['name'])?></option><?php endforeach;?></select></label>
        <div class="form-actions"><button class="btn primary" type="submit">Gerar conteúdo agora</button></div>
      </form>
    </section>

    <section class="panel" style="margin-top:14px">
      <div class="panel-head"><div><span class="eyebrow">RADAR → SOCIAL CENTER</span><h2>Preparar conteúdos já existentes</h2></div><span class="pill on">AUTOMÁTICO</span></div>
      <p class="muted">Novos conteúdos já criam automaticamente o pacote para Instagram e Facebook. Este botão prepara também os conteúdos anteriores que ainda não foram distribuídos.</p>
      <form method="post" class="form-actions">
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
        <input type="hidden" name="action" value="radar_social_prepare_pending">
        <input type="hidden" name="limit" value="20">
        <button class="btn primary" type="submit">Preparar pendentes no Social Center</button>
        <a class="btn ghost" href="<?=adm_e(adm_url('social-media'))?>">Abrir Social Center</a>
      </form>
    </section>

    <section class="panel" style="margin-top:14px">
      <div class="panel-head"><div><span class="eyebrow">FULL AUTOPILOT</span><h2>Cria, valida, agenda e publica sozinho.</h2></div><span class="pill on">QUALITY FIRST</span></div>
      <p class="muted">Não existe etapa de aprovação manual. Conteúdo, imagem e vídeo só avançam quando passam pelos gates automáticos. A publicação no Instagram e Facebook respeita um espaçamento mínimo de <strong><?=number_format((int)adm_setting('social_autopilot_publish_gap_minutes',120)/60,1,',','')?>h</strong> para evitar colisões e excesso de posts.</p>
      <div class="system-list" style="margin:14px 0">
        <div><span>Mídia social pronta</span><strong class="ok"><?=number_format((int)($s['social_assets']['ready']??0),0,',','.')?></strong></div>
        <div><span>Pendente de mídia</span><strong><?=number_format((int)($s['social_assets']['pending']??0),0,',','.')?></strong></div>
        <div><span>Drafts IMAGE</span><strong class="ok"><?=number_format((int)($s['social_assets']['draft_image']??0),0,',','.')?></strong></div>
        <div><span>Drafts TEXT</span><strong class="<?=((int)($s['social_assets']['draft_text']??0)>0)?'warn':'ok'?>"><?=number_format((int)($s['social_assets']['draft_text']??0),0,',','.')?></strong></div>
      </div>
      <form method="post" class="form-actions">
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
        <input type="hidden" name="action" value="radar_social_repair_assets">
        <input type="hidden" name="limit" value="100">
        <button class="btn primary" type="submit">Gerar mídia e corrigir rascunhos</button>
      </form>
      <div class="inline-note"><strong>Regra:</strong> temas internos sobre a arquitetura proprietária de “sites inteligentes com IA” permanecem fora das pautas públicas até decisão explícita.</div>
    </section>
    <?php
}
