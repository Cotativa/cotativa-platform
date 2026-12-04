<?php

declare(strict_types=1);

function adm_nav(): array {
    return [
      ['label'=>'Dashboard','icon'=>'dashboard','items'=>[['dashboard','Command Center'],['dot','DOT Office']]],
      ['label'=>'Site','icon'=>'site','items'=>[['segments','Segmentos'],['categories','Categorias'],['services','Soluções'],['radar','Radar Cotativa'],['articles','Conteúdos'],['cases','Cases'],['media','Mídia']]],
      ['label'=>'SEO & Google','icon'=>'seo','items'=>[['site-intelligence','Site Intelligence'],['seo','Auditoria SEO'],['search-console','Search Console'],['google-business','Perfil da Empresa'],['indexation','Indexação'],['sitemap','Sitemap'],['ai-visibility','Visibilidade IA / GEO'],['autopilot','SEO Autopilot'],['internal-links','Links internos'],['similarity','Conteúdo similar'],['redirects','Redirecionamentos'],['schema','Schema']]],
      ['label'=>'Financeiro','icon'=>'marketing','items'=>[['billing','Faturamento Premium'],['expenses','Gastos']]],
      ['label'=>'Comercial','icon'=>'marketing','items'=>[[
        'slug'=>'prospector','label'=>'Prospector','children'=>[
          ['prospector','Visão Geral'],
          ['prospector-hunter','Caçador'],
          ['prospector-screening','Peneira'],
          ['prospector-diagnosis','Diagnóstico'],
          ['prospector-qualifier','Qualificador'],
          ['prospector-opportunity','Oportunidades'],
          ['prospector-sends','Central de Envios'],
          ['prospector-email','E-mails'],
          ['prospector-followup','Follow-up'],
          ['prospector-responses','Respostas'],
          ['prospector-portfolio','Carteira'],
          ['prospector-interested','Interessados'],
          ['prospector-remarketing','Remarketing'],
          ['prospector-guardian','Guardião'],
          ['prospector-matrix','Matrix Comercial']
        ]
      ],['diagnostic-sales','Diagnóstico Comercial'],['whatsapp','WhatsApp']]],
      ['label'=>'Marketing','icon'=>'marketing','items'=>[['social-media','Redes Sociais'],['social-media-library','Biblioteca Social'],['analytics','Analytics'],['conversions','Conversões'],['interest','Painel de Interesse'],['google-ads','Google Ads'],['utm','UTMs'],['leads','Leads']]],
      ['label'=>'Inteligência Artificial','icon'=>'ai','items'=>[['gemini','Central de IA'],['editorial-engine','Motor Editorial'],['category-dna','DNA das categorias'],['editorial-drafts','Propostas editoriais'],['ai-suggestions','Sugestões SEO'],['ai-pending','Melhorias pendentes'],['prompts','Prompts'],['ai-history','Histórico']]],
      ['label'=>'Automação','icon'=>'automation','items'=>[['matrix','Matrix Live'],['deploy-center','Deploy Center'],['jobs','Fila'],['cron','Cron'],['tasks','Tarefas'],['runs','Execuções']]],
      ['label'=>'Sistema','icon'=>'system','items'=>[['integrations','Integrações'],['users','Usuários'],['logs','Logs'],['backup','Backup'],['health','Saúde do sistema'],['settings','Configurações']]],
    ];
}

function adm_page_title(string $page): string {
    $map=['dashboard'=>'Command Center','dot'=>'DOT Office','segments'=>'Segmentos','categories'=>'Categorias','services'=>'Soluções','radar'=>'Radar Cotativa','articles'=>'Conteúdos','cases'=>'Cases','media'=>'Mídia','site-intelligence'=>'Site Intelligence','diagnostic-sales'=>'Diagnóstico Comercial','seo'=>'Auditoria SEO','search-console'=>'Search Console','google-business'=>'Perfil da Empresa','indexation'=>'Indexação','sitemap'=>'Sitemap','ai-visibility'=>'Visibilidade IA / GEO','autopilot'=>'SEO Autopilot','internal-links'=>'Links internos','similarity'=>'Conteúdo similar','redirects'=>'Redirecionamentos','schema'=>'Schema','social-media'=>'Redes Sociais','social-media-library'=>'Biblioteca Social','billing'=>'Faturamento Premium','expenses'=>'Área de Gastos','whatsapp'=>'WhatsApp Center','prospector'=>'Prospector · Visão Geral','prospector-hunter'=>'Prospector · Caçador','prospector-screening'=>'Peneira Inteligente','prospector-diagnosis'=>'Diagnóstico e Propostas','prospector-qualifier'=>'Prospector · Qualificador','prospector-opportunity'=>'Prospector · Oportunidades','prospector-sends'=>'Prospector · Central de Envios','prospector-email'=>'Prospector · E-mails','prospector-followup'=>'Prospector · Follow-up','prospector-responses'=>'Prospector · Respostas','prospector-portfolio'=>'Prospector · Carteira','prospector-interested'=>'Carteira de Interessados','prospector-remarketing'=>'Cotativa Remarketing','prospector-guardian'=>'Prospector · Guardião','prospector-matrix'=>'Prospector · Matrix','analytics'=>'Analytics','conversions'=>'Conversões','interest'=>'Painel de Interesse','google-ads'=>'Google Ads','utm'=>'UTMs','leads'=>'Central de Leads','gemini'=>'Central de IA','editorial-engine'=>'Motor Editorial','category-dna'=>'DNA das categorias','editorial-drafts'=>'Propostas editoriais','ai-suggestions'=>'Sugestões da IA','ai-pending'=>'Melhorias pendentes','prompts'=>'Prompts','ai-history'=>'Histórico da IA','matrix'=>'Matrix Live','deploy-center'=>'Deploy Center','jobs'=>'Fila de automação','cron'=>'Cron','tasks'=>'Tarefas','runs'=>'Execuções','integrations'=>'Integrações','users'=>'Usuários','logs'=>'Logs','backup'=>'Backup','health'=>'Saúde do sistema','settings'=>'Configurações','segment-edit'=>'Editar segmento'];
    return $map[$page] ?? 'Cotativa Admin';
}

function adm_layout(string $page, callable $body): void {
    $u=adm_user(); $title=adm_page_title($page); $flashes=adm_flashes();
    $canDeploy=in_array(strtolower((string)($u['role']??'')),['administrator','admin','superadmin','owner'],true);
    ?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title><?=adm_e($title)?> | Cotativa Admin</title><script src="<?=adm_e(adm_asset('theme-init.js'))?>"></script><link rel="stylesheet" href="<?=adm_e(adm_asset('admin.css'))?>"><link rel="stylesheet" href="<?=adm_e(adm_asset('themes.css'))?>"><?php if($page==='site-intelligence'):?><link rel="stylesheet" href="<?=adm_e(adm_asset('site-intelligence.css'))?>"><?php endif;?><?php if(in_array($page,['ai-suggestions','ai-pending'],true)):?><link rel="stylesheet" href="<?=adm_e(adm_asset('seo-suggestions.css'))?>"><?php endif;?><?php if(in_array($page,['interest','leads','conversions','utm'],true)):?><link rel="stylesheet" href="<?=adm_e(adm_asset('commercial.css'))?>"><?php endif;?><?php if(in_array($page,['conversions','utm'],true)):?><link rel="stylesheet" href="<?=adm_e(adm_asset('marketing.css'))?>"><?php endif;?><?php if($page==='utm'):?><script src="<?=adm_e(adm_asset('marketing.js'))?>" defer></script><?php endif;?><?php if($page==='expenses'):?><link rel="stylesheet" href="<?=adm_e(adm_asset('expenses.css'))?>"><?php endif;?></head><body class="admin-body">
    <div class="admin-shell">
      <aside class="sidebar" id="sidebar">
        <div class="side-brand"><div class="brand-mark">C</div><div><strong>COTATIVA</strong><small>ADMIN</small></div><button class="side-collapse" data-side-collapse aria-label="Recolher menu">‹</button></div>
        <nav class="side-nav"><?php foreach(adm_nav() as $group): ?>
          <div class="nav-group">
            <div class="nav-group-title"><?=adm_icon($group['icon'])?><span><?=adm_e($group['label'])?></span></div>
            <?php foreach($group['items'] as $item): ?>
              <?php if(isset($item['children']) && is_array($item['children'])):
                $parentSlug=(string)($item['slug']??'');
                $parentLabel=(string)($item['label']??$parentSlug);
                $childSlugs=array_map(static fn($child)=>(string)($child[0]??''),$item['children']);
                $open=in_array($page,$childSlugs,true);
              ?>
                <details class="nav-submenu" data-nav-page="<?=adm_e($parentSlug)?>" <?=$open?'open':''?>>
                  <summary class="<?=$open?'active':''?>"><span><?=adm_e($parentLabel)?></span><b aria-hidden="true">⌄</b></summary>
                  <div class="nav-submenu-items">
                    <?php foreach($item['children'] as [$slug,$label]): $active=$page===$slug; ?>
                      <a class="nav-link nav-sub-link <?=$active?'active':''?>" href="<?=adm_e(adm_url($slug))?>"><span><?=adm_e($label)?></span></a>
                    <?php endforeach; ?>
                  </div>
                </details>
              <?php else: [$slug,$label]=$item; $active=$page===$slug || ($page==='segment-edit'&&$slug==='segments'); ?>
                <a class="nav-link <?=$active?'active':''?>" href="<?=adm_e(adm_url($slug))?>"><span><?=adm_e($label)?></span><?php if($slug==='jobs' && ($c=adm_pending_jobs())>0):?><b class="badge"><?=$c?></b><?php endif;?></a>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?></nav>
        <div class="side-footer"><a href="<?=adm_e(adm_url('logout'))?>"><?=adm_icon('logout')?><span>Sair</span></a></div>
      </aside>
      <div class="main-wrap"><header class="topbar"><button class="mobile-menu" data-mobile-menu aria-label="Abrir menu">☰</button><div class="top-search"><span>⌕</span><input type="search" placeholder="Buscar no painel…" data-global-search></div><div class="top-actions"><?php if($canDeploy):?><button type="button" class="topbar-deploy-link" data-quick-deploy-trigger title="Executar a mesma atualização One-Click do Deploy Center, com validação, backup, healthcheck e rollback">⟳ Deploy rápido</button><?php endif;?><button type="button" class="ops-top-button" data-ops-toggle title="Atividade operacional"><span>Atividade</span><b><?=adm_pending_jobs()?></b></button><label class="theme-switcher" title="Aparência do painel"><span aria-hidden="true">◐</span><select data-theme-select aria-label="Tema do painel"><option value="original">Original</option><option value="clean">Clean Premium</option></select></label><a class="visit-site" href="/" target="_blank">Ver site ↗</a><div class="profile"><span><?=adm_e(strtoupper(substr((string)($u['name']??'A'),0,1)))?></span><div><strong><?=adm_e($u['name']??'Admin')?></strong><small><?=adm_e($u['role']??'Administrador')?></small></div></div></div></header>
      <main class="admin-main"><div class="page-head"><div><span class="kicker">Cotativa Admin · v<?=COTATIVA_ADMIN_VERSION?></span><h1><?=adm_e($title)?></h1></div><div class="head-status"><span class="status-dot"></span> Sistema online</div></div>
      <?php foreach($flashes as $f):?><div class="flash <?=adm_e($f['type'])?>"><?=adm_e($f['message'])?></div><?php endforeach;?>
      <?php try { $body(); } catch (Throwable $e) { $ref='ADM-'.date('Ymd-His').'-'.substr(hash('sha256',$e->getMessage().$e->getFile().$e->getLine()),0,8); adm_log('VIEW_ERROR',['ref'=>$ref,'page'=>$page,'error'=>$e->getMessage(),'file'=>$e->getFile(),'line'=>$e->getLine()]); ?>
      <section class="panel"><div class="panel-head"><div><span class="eyebrow">Diagnóstico</span><h2>Não foi possível carregar este módulo</h2></div><span class="pill off">Erro capturado</span></div><p class="muted">O painel registrou o erro sem derrubar a navegação. Referência: <strong><?=adm_e($ref)?></strong>.</p><p class="muted">Recarregue a página após aplicar a correção. Se persistir, consulte <code>storage/logs/admin.log</code>.</p></section>
      <?php } ?></main>
      <aside class="ops-drawer" data-ops-drawer data-ops-endpoint="/admin/api/live.php?mode=summary" aria-hidden="true">
        <div class="ops-drawer-head"><div><span class="eyebrow">CENTRAL DE ATIVIDADE</span><h2>Acontecendo agora</h2></div><button type="button" data-ops-close aria-label="Fechar">×</button></div>
        <p>Fila, processos, integrações e falhas sem precisar trocar de página.</p>
        <div class="ops-drawer-integrations" data-ops-integrations><span>Carregando integrações…</span></div>
        <div class="ops-drawer-list" data-ops-list><div class="ops-empty">Conectando ao Worker…</div></div>
        <div class="ops-drawer-foot"><a href="<?=adm_e(adm_url('jobs'))?>">Ver fila completa</a><a href="<?=adm_e(adm_url('matrix'))?>">Abrir Matrix</a></div>
      </aside>
      <div class="ops-drawer-backdrop" data-ops-backdrop></div>
      <?php if($page!=='deploy-center' && $canDeploy):
        $quickBridge=function_exists('adm_deploy_config')?adm_deploy_config():['enabled'=>false];
        $quickReady=!empty($quickBridge['enabled']);
      ?>
      <div class="cot-quick-deploy-modal" data-deploy-modal role="dialog" aria-modal="true" aria-label="Atualização rápida segura" hidden>
        <div class="cot-quick-deploy-backdrop" data-deploy-modal-close></div>
        <section class="cot-quick-deploy-dialog" aria-label="Cotativa One-Click">
          <header class="cot-quick-deploy-head">
            <div><span>DEPLOY CENTER · COTATIVA REMOTE</span><strong>Atualização rápida com segurança</strong></div>
            <button type="button" data-deploy-modal-close class="cot-quick-deploy-close" aria-label="Fechar painel de deploy">×</button>
          </header>
          <section class="matrix-deploy-panel cot-quick-deploy-matrix <?=$quickReady?'is-ready':'is-disabled'?>"
            data-deploy-one-click data-deploy-endpoint="/admin/api/deploy.php"
            data-deploy-csrf="<?=adm_e(adm_csrf())?>"
            data-production-version="<?=adm_e(COTATIVA_ADMIN_VERSION)?>">
            <div class="matrix-deploy-copy">
              <span class="matrix-deploy-kicker">SECURE UPDATE CHANNEL</span>
              <h2 data-deploy-title>Cotativa Remote pronto</h2>
              <p data-deploy-detail><?=$quickReady?'Verificando a release, validando arquivos e executando backup, implantação e healthcheck, como no botão principal.':'O Deploy Bridge está desativado. Configure primeiro o acesso ao GitHub no Deploy Center.'?></p>
              <div class="matrix-deploy-flow" aria-label="Etapas da atualização">
                <span data-deploy-stage="check"><b>01</b>GitHub</span>
                <span data-deploy-stage="validate"><b>02</b>Validar</span>
                <span data-deploy-stage="deploy"><b>03</b>Deploy</span>
                <span data-deploy-stage="done"><b>04</b>Healthcheck</span>
              </div>
              <div class="matrix-deploy-progress" aria-hidden="true"><i data-deploy-progress></i></div>
            </div>
            <div class="matrix-deploy-action">
              <button type="button" class="matrix-deploy-button" data-deploy-trigger <?=$quickReady?'':'disabled'?>>
                <span class="matrix-btn-label" data-deploy-button-label><?=$quickReady?'VERIFICAR E ATUALIZAR':'BRIDGE DESATIVADO'?></span>
                <small>ONE-CLICK DEPLOY</small>
              </button>
              <span class="matrix-deploy-status" data-deploy-status><?=$quickReady?'PRONTO · BACKUP + ROLLBACK ATIVOS':'BRIDGE OFF'?></span>
            </div>
          </section>
          <footer class="cot-quick-deploy-footer">
            <span>Deploy completo em uma ação, sem abrir outra página.</span>
            <a href="<?=adm_e(adm_url('deploy-center'))?>#deploy-quick">Diagnóstico avançado</a>
          </footer>
        </section>
      </div>
      <?php endif;?>
      </div></div><script src="<?=adm_e(adm_asset('admin.js'))?>" defer></script><?php if($page==='site-intelligence'):?><script src="<?=adm_e(adm_asset('site-intelligence.js'))?>" defer></script><?php endif;?><?php if($page==='expenses'):?><script src="<?=adm_e(adm_asset('expenses.js'))?>" defer></script><?php endif;?></body></html><?php
}

function adm_pending_jobs(): int { try{return (int)adm_db()->query("SELECT COUNT(*) FROM jobs WHERE status IN ('pending','retry')")->fetchColumn();}catch(Throwable){return 0;} }

function adm_view_dashboard(): void {
    $live=function_exists('adm_live_ops_summary')?adm_live_ops_summary():[];
    $a=$live['automation']??[];$ai=$live['ai']??[];$idx=$live['indexation']??[];$seo=$live['seo']??[];$today=$live['today']??[];$sc=$live['search_console']??[];$worker=$live['worker']??[];
    $attention=$live['attention']??[];
    $finance=$live['finance']??[];
    $financeItems=is_array($finance['items']??null)?$finance['items']:[];
    $operations=$live['operations']??[];$integrations=$live['integrations']??[];
    ?>
    <div class="command-center" data-live-dashboard data-live-endpoint="/admin/api/live.php?mode=summary">
      <section class="command-hero">
        <div class="command-hero-copy">
          <span class="eyebrow">COTATIVA COMMAND CENTER · LIVE OPS</span>
          <h2>O site trabalhando, enquanto você acompanha.</h2>
          <p>SEO, Google, IA, conteúdo e automações em uma única visão. Os números abaixo se atualizam automaticamente sem recarregar a página.</p>
          <div class="form-actions">
            <a class="btn primary" href="<?=adm_e(adm_url('matrix'))?>">Entrar na Matrix</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('jobs'))?>">Automation Control Center</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('autopilot'))?>">SEO Autopilot</a>
          </div>
        </div>
        <div class="command-live-status">
          <div class="command-live-dot"><i></i><span>LIVE</span></div>
          <small>WORKER CENTRAL</small>
          <strong data-live-key="worker.status"><?=adm_e(strtoupper((string)($worker['status']??'unknown')))?></strong>
          <span>Última execução <b data-live-key="worker.last"><?=adm_e((string)($worker['last']??'—'))?></b></span>
          <span><b data-live-key="worker.age"><?=is_null($worker['age']??null)?'—':(int)$worker['age']?></b> min desde o último ciclo</span>
          <em>Atualizado <b data-live-clock>agora</b></em>
        </div>
      </section>

      <div class="command-kpis">
        <article><span>Fila aguardando</span><strong data-live-key="automation.pending"><?=number_format((int)($a['pending']??0),0,',','.')?></strong><small>jobs prontos para o Worker</small></article>
        <article class="<?=((int)($a['retry']??0)>0)?'warn':''?>"><span>Retry</span><strong data-live-key="automation.retry"><?=number_format((int)($a['retry']??0),0,',','.')?></strong><small>novas tentativas automáticas</small></article>
        <article class="good"><span>Sucesso 24h</span><strong data-live-key="automation.success_24h" data-live-format="percent"><?=number_format((float)($a['success_24h']??0),1,',','.')?>%</strong><small><b data-live-key="automation.done_24h"><?=number_format((int)($a['done_24h']??0),0,',','.')?></b> jobs concluídos</small></article>
        <article><span>IA hoje</span><strong data-live-key="ai.calls"><?=number_format((int)($ai['calls']??0),0,',','.')?></strong><small><b data-live-key="ai.enabled_models"><?=(int)($ai['enabled_models']??0)?></b> modelos habilitados</small></article>
        <article class="<?=((int)($ai['limited_models']??0)>0)?'warn':''?>"><span>Modelos cooldown</span><strong data-live-key="ai.limited_models"><?=(int)($ai['limited_models']??0)?></strong><small>Router desvia a carga sozinho</small></article>
        <article class="good"><span>Indexadas</span><strong data-live-key="indexation.indexed"><?=number_format((int)($idx['indexed']??0),0,',','.')?></strong><small>de <b data-live-key="indexation.pages"><?=number_format((int)($idx['pages']??0),0,',','.')?></b> monitoradas</small></article>
        <article><span>Links estratégicos</span><strong data-live-key="seo.links_active"><?=number_format((int)($seo['links_active']??0),0,',','.')?></strong><small>autoridade interna ativa</small></article>
        <article class="<?=((int)($a['manual_exceptions']??0)>0)?'warn':''?>"><span>Precisa de você</span><strong data-live-key="automation.manual_exceptions"><?=(int)($a['manual_exceptions']??0)?></strong><small>exceções manuais</small></article>
      </div>

      <section class="panel command-finance-alerts" data-live-finance>
        <div class="panel-head">
          <div><span class="eyebrow">ALERTAS FINANCEIROS</span><h2>O que precisa de atenção no financeiro</h2></div>
          <a class="mini-link" href="/admin/billing-lab.php">Abrir Finance Lab →</a>
        </div>
        <div class="finance-alert-kpis">
          <a class="finance-alert-kpi info" href="/admin/billing-lab.php">
            <span>Vence em até <?=(int)($finance['alert_days']??3)?> dias</span><strong data-live-key="finance.due_soon"><?=(int)($finance['due_soon']??0)?></strong><small>cobranças próximas</small>
          </a>
          <a class="finance-alert-kpi warn" href="/admin/billing-lab.php">
            <span>Vence hoje</span><strong data-live-key="finance.due_today"><?=(int)($finance['due_today']??0)?></strong><small>pedem acompanhamento</small>
          </a>
          <a class="finance-alert-kpi danger" href="/admin/billing-lab.php">
            <span>Em atraso</span><strong data-live-key="finance.overdue"><?=(int)($finance['overdue']??0)?></strong><small>saldo vencido</small>
          </a>
          <a class="finance-alert-kpi proof" href="/admin/billing-lab.php">
            <span>Comprovantes</span><strong data-live-key="finance.pending_proofs"><?=(int)($finance['pending_proofs']??0)?></strong><small>aguardando conferência</small>
          </a>
          <a class="finance-alert-kpi good" href="/admin/billing-lab.php#finance-communications">
            <span>E-mails hoje</span><strong data-live-key="finance.email_sent_today"><?=(int)($finance['email_sent_today']??0)?></strong><small>enviados automaticamente</small>
          </a>
          <a class="finance-alert-kpi danger" href="/admin/billing-lab.php#finance-communications">
            <span>Falhas / retry</span><strong data-live-key="finance.email_retry"><?=(int)($finance['email_retry']??0)?></strong><small>precisam de nova tentativa</small>
          </a>
          <a class="finance-alert-kpi good" href="/admin/billing-lab.php">
            <span>Pagamentos hoje</span><strong data-live-key="finance.payments_confirmed_today"><?=(int)($finance['payments_confirmed_today']??0)?></strong><small>confirmados no financeiro</small>
          </a>
        </div>
        <div class="finance-alert-list" data-live-finance-alerts>
          <?php if(!$financeItems):?>
            <div class="finance-alert-empty"><strong>Financeiro em dia</strong><small>Nenhuma cobrança urgente ou comprovante aguardando conferência.</small></div>
          <?php else:foreach($financeItems as $item):?>
            <a href="<?=adm_e((string)($item['url']??'/admin/billing-lab.php'))?>" class="finance-alert-item <?=adm_e((string)($item['tone']??'warn'))?>">
              <i></i>
              <div><span><?=adm_e((string)($item['label']??'Alerta financeiro'))?></span><strong><?=adm_e((string)($item['client']??'Cliente'))?></strong><small><?=adm_e((string)($item['detail']??''))?></small></div>
              <time><?=adm_e((string)($item['date']??''))?></time>
            </a>
          <?php endforeach;endif;?>
        </div>
      </section>

      <div class="command-ops-grid">
        <section class="panel command-operations">
          <div class="panel-head"><div><span class="eyebrow">PROCESSOS PADRONIZADOS</span><h2>Acontecendo agora</h2></div><span class="soft-tag">LIVE</span></div>
          <div class="operation-live-list" data-live-operations>
            <?php if(!$operations):?><div class="ops-empty">Nenhuma operação ativa neste momento.</div><?php else:foreach($operations as $op):?>
              <article class="operation-live-item status-<?=adm_e((string)$op['status'])?>">
                <div class="operation-live-head"><span><?=adm_e((string)$op['label'])?> · #<?=(int)$op['id']?></span><b><?=(int)$op['percent']?>%</b></div>
                <strong><?=adm_e((string)$op['stage'])?></strong>
                <div class="operation-track"><i style="width:<?=max(0,min(100,(int)$op['percent']))?>%"></i></div>
                <small><?=adm_e((string)($op['message']?:$op['last_error']?:$op['updated_at']))?></small>
              </article>
            <?php endforeach;endif;?>
          </div>
        </section>
        <section class="panel command-integrations">
          <div class="panel-head"><div><span class="eyebrow">INTEGRAÇÕES</span><h2>Saúde operacional</h2></div></div>
          <div class="operation-integration-grid" data-live-integrations>
            <?php foreach($integrations as $int):?><div class="status-<?=adm_e((string)$int['status'])?>"><i></i><span><strong><?=adm_e((string)$int['label'])?></strong><small><?=adm_e((string)$int['detail'])?></small></span></div><?php endforeach;?>
          </div>
          <div class="inline-note"><strong>Credenciais protegidas:</strong> o painel mostra apenas o estado das integrações. Tokens e secrets ficam ocultos.</div>
        </section>
      </div>

      <div class="command-grid">
        <section class="panel command-activity span-2">
          <div class="panel-head">
            <div><span class="eyebrow">Atividade em tempo quase real</span><h2>A Cotativa está trabalhando agora</h2></div>
            <a class="mini-link" href="<?=adm_e(adm_url('matrix'))?>">Abrir Matrix completa →</a>
          </div>
          <div class="matrix-mini" data-matrix-feed data-matrix-compact="1" data-max-lines="11" data-matrix-endpoint="/admin/api/live.php?mode=matrix&limit=45">
            <div class="matrix-boot"><span>BOOT</span> conectando ao fluxo operacional...</div>
          </div>
        </section>

        <section class="panel command-attention">
          <div class="panel-head"><div><span class="eyebrow">Prioridades</span><h2>O que merece atenção</h2></div></div>
          <div class="attention-live-list" data-live-attention>
            <?php foreach($attention as $x):?>
              <a href="<?=adm_e((string)$x['url'])?>" class="attention-live-item <?=adm_e((string)$x['tone'])?>">
                <i></i><div><strong><?=adm_e((string)$x['label'])?></strong><small><?=adm_e((string)$x['detail'])?></small></div><b><?=number_format((int)$x['value'],0,',','.')?></b>
              </a>
            <?php endforeach;?>
          </div>
        </section>
      </div>

      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">Resultados e descoberta</span><h2>O que mudou e como o Google está respondendo</h2></div><span class="soft-tag">atualização automática</span></div>
        <div class="command-results">
          <div><span>Correções hoje</span><strong data-live-key="today.changes"><?=number_format((int)($today['changes']??0),0,',','.')?></strong><small>alterações aplicadas pelo Autopilot</small></div>
          <div><span>Editorial hoje</span><strong data-live-key="today.editorial_publications"><?=number_format((int)($today['editorial_publications']??0),0,',','.')?></strong><small>publicações editoriais</small></div>
          <div><span>Aguardando Google</span><strong data-live-key="indexation.waiting_google"><?=number_format((int)($idx['waiting_google']??0),0,',','.')?></strong><small>detectadas/rastreadas</small></div>
          <div><span>Pouco descobertas</span><strong data-live-key="indexation.low_discovery"><?=number_format((int)($idx['low_discovery']??0),0,',','.')?></strong><small>prioridade de descoberta</small></div>
          <div><span>Impressões</span><strong data-live-key="search_console.impressions"><?=number_format((float)($sc['impressions']??0),0,',','.')?></strong><small>Search Console · período sincronizado</small></div>
          <div><span>Cliques</span><strong data-live-key="search_console.clicks"><?=number_format((float)($sc['clicks']??0),0,',','.')?></strong><small>tráfego orgânico medido</small></div>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">Saúde dos módulos</span><h2>A infraestrutura da Cotativa em uma olhada</h2></div></div>
        <div class="module-health-grid">
          <a href="<?=adm_e(adm_url('jobs'))?>"><i class="good"></i><span><strong>Automação</strong><small><b data-live-key="automation.runs_24h"><?=number_format((int)($a['runs_24h']??0),0,',','.')?></b> execuções em 24h</small></span></a>
          <a href="<?=adm_e(adm_url('gemini'))?>"><i class="<?=((int)($ai['limited_models']??0)>0)?'warn':'good'?>"></i><span><strong>Central de IA</strong><small><b data-live-key="ai.successes"><?=number_format((int)($ai['successes']??0),0,',','.')?></b> chamadas bem-sucedidas hoje</small></span></a>
          <a href="<?=adm_e(adm_url('indexation'))?>"><i class="<?=((int)($idx['technical_issue']??0)>0)?'danger':'good'?>"></i><span><strong>Indexação</strong><small><b data-live-key="indexation.technical_issue"><?=(int)($idx['technical_issue']??0)?></b> problema(s) técnico(s)</small></span></a>
          <a href="<?=adm_e(adm_url('internal-links'))?>"><i class="good"></i><span><strong>Links internos</strong><small><b data-live-key="seo.links_active"><?=number_format((int)($seo['links_active']??0),0,',','.')?></b> estratégicos ativos</small></span></a>
          <a href="<?=adm_e(adm_url('similarity'))?>"><i class="<?=((int)($seo['duplicates']??0)>0)?'danger':'good'?>"></i><span><strong>Conteúdo similar</strong><small><b data-live-key="seo.duplicates"><?=(int)($seo['duplicates']??0)?></b> duplicação(ões) real(is)</small></span></a>
          <a href="<?=adm_e(adm_url('matrix'))?>"><i class="live"></i><span><strong>Matrix Live</strong><small>stream operacional conectado</small></span></a>
        </div>
      </section>
    </div>
    <?php
}

function adm_view_matrix(): void {
    ?>
    <section class="matrix-page" data-matrix-page>
      <div class="matrix-page-head">
        <div><span class="eyebrow">COTATIVA LIVE OPS · MATRIX CONSOLE</span><h2>Siga a máquina trabalhando.</h2><p>Eventos reais do Worker, Model Router, Autopilot, edições e auditorias. Nada aqui é animação simulada.</p></div>
        <div class="matrix-toolbar">
          <select data-matrix-filter>
            <option value="all">Todos os canais</option>
            <option value="ai">IA / Model Router</option>
            <option value="worker">Worker / Jobs</option>
            <option value="autopilot">Autopilot</option>
            <option value="edit">Edições</option>
            <option value="observe">Observação / próximos gatilhos</option>
            <option value="error">Somente erros</option>
          </select>
          <button class="btn ghost" type="button" data-matrix-pause>Pausar</button>
          <button class="btn ghost" type="button" data-matrix-clear>Limpar tela</button>
        </div>
      </div>
      <div class="matrix-terminal-shell">
        <div class="matrix-terminal-top">
          <div><i></i><i></i><i></i></div>
          <span>COTATIVA://LIVE-OPS</span>
          <b data-matrix-connection>CONNECTING</b>
        </div>
        <div class="matrix-terminal" data-matrix-feed data-max-lines="180" data-matrix-endpoint="/admin/api/live.php?mode=matrix&limit=120">
          <div class="matrix-boot"><span>BOOT</span> inicializando stream seguro...</div>
          <div class="matrix-boot"><span>AUTH</span> sessão administrativa validada</div>
          <div class="matrix-boot"><span>WAIT</span> aguardando eventos reais</div>
        </div>
        <div class="matrix-terminal-foot">
          <span><i class="matrix-led"></i> STREAM ATIVO</span>
          <span>Atualização ~3s</span>
          <span data-matrix-clock>—</span>
        </div>
      </div>
      <div class="matrix-explain">
        <div><strong>AI ROUTER</strong><small>modelo escolhido, fallback, cooldown e resposta do Gemini</small></div>
        <div><strong>WORKER</strong><small>tarefas iniciadas, concluídas, retries e ciclos do cron</small></div>
        <div><strong>AUTOPILOT</strong><small>detecções, verificações, indexação e exceções</small></div>
        <div><strong>EDIT</strong><small>alterações realmente aplicadas e verificadas no site</small></div>
      </div>
    </section>
    <?php
}

function adm_metric(string $label,string $value,string $sub,string $tone='neutral'): string { return '<section class="metric-card '.$tone.'"><span>'.$label.'</span><strong>'.$value.'</strong><small>'.$sub.'</small></section>'; }
function adm_status_row(string $label,bool $ok): string { return '<div class="status-row"><span>'.$label.'</span><b class="pill '.($ok?'on':'off').'">'.($ok?'Ativo':'Pendente').'</b></div>'; }

function adm_view_segments(): void {
    $q=trim((string)($_GET['q']??'')); $cat=trim((string)($_GET['cat']??''));
    $where=[];$params=[]; if($q!==''){ $where[]='(name LIKE ? OR slug LIKE ?)';$params[]='%'.$q.'%';$params[]='%'.$q.'%';} if($cat!==''){ $where[]='category_slug=?';$params[]=$cat; }
    $sql='SELECT id,name,slug,category,category_slug,priority,objective,status,indexable,updated_at FROM segments'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY category,name LIMIT 600';
    $st=adm_db()->prepare($sql);$st->execute($params);$rows=$st->fetchAll(); $cats=adm_db()->query('SELECT slug,name FROM categories ORDER BY name')->fetchAll();
    ?><section class="panel"><div class="toolbar"><form class="filters" method="get"><input type="hidden" name="page" value="segments"><input name="q" value="<?=adm_e($q)?>" placeholder="Buscar segmento…"><select name="cat"><option value="">Todas as categorias</option><?php foreach($cats as $c):?><option value="<?=adm_e($c['slug'])?>" <?=$cat===$c['slug']?'selected':''?>><?=adm_e($c['name'])?></option><?php endforeach;?></select><button class="btn primary">Filtrar</button><a class="btn ghost" href="<?=adm_e(adm_url('segments'))?>">Limpar</a></form><div class="toolbar-meta"><strong><?=count($rows)?></strong> resultados</div></div>
    <div class="table-wrap"><table class="data-table"><thead><tr><th>Segmento</th><th>Categoria</th><th>Objetivo</th><th>Prioridade</th><th>Indexação</th><th>Status</th><th></th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td><strong><?=adm_e($r['name'])?></strong><small>/segmentos/<?=adm_e($r['slug'])?>/</small></td><td><?=adm_e($r['category'])?></td><td><?=adm_e($r['objective'])?></td><td><span class="soft-tag"><?=adm_e($r['priority'])?></span></td><td><span class="pill <?=((int)$r['indexable']===1)?'on':'off'?>"><?=((int)$r['indexable']===1)?'Indexável':'Noindex'?></span></td><td><?=adm_e($r['status'])?></td><td><a class="row-action" href="<?=adm_e(adm_url('segment-edit',['id'=>$r['id']]))?>">Editar →</a></td></tr><?php endforeach;?></tbody></table></div></section><?php
}

function adm_view_segment_edit(): void {
    $id=(int)($_GET['id']??0);$st=adm_db()->prepare('SELECT * FROM segments WHERE id=?');$st->execute([$id]);$r=$st->fetch(); if(!$r){echo '<div class="flash error">Segmento não encontrado.</div>';return;}
    ?><form method="post" class="editor-grid"><input type="hidden" name="action" value="save_segment"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><section class="panel editor-main"><div class="field-grid"><label><span>Nome</span><input name="name" value="<?=adm_e($r['name'])?>" required></label><label><span>Slug</span><input value="<?=adm_e($r['slug'])?>" disabled></label><label><span>Categoria</span><input name="category" value="<?=adm_e($r['category'])?>"></label><label><span>Objetivo</span><input name="objective" value="<?=adm_e($r['objective'])?>"></label></div><label><span>Hero / introdução</span><textarea name="hero_subtitle" rows="4"><?=adm_e($r['hero_subtitle'])?></textarea></label><label><span>O desafio</span><textarea name="challenge_copy" rows="5"><?=adm_e($r['challenge_copy'])?></textarea></label><label><span>A oportunidade</span><textarea name="opportunity_copy" rows="5"><?=adm_e($r['opportunity_copy'])?></textarea></label><label><span>Estratégia</span><textarea name="strategy_copy" rows="5"><?=adm_e($r['strategy_copy'])?></textarea></label><label><span>CTA</span><input name="cta_line" value="<?=adm_e($r['cta_line'])?>"></label></section><aside class="editor-side"><section class="panel"><span class="eyebrow">Publicação</span><label class="toggle-row"><span>Indexável</span><input type="checkbox" name="indexable" value="1" <?=((int)$r['indexable']===1)?'checked':''?>></label><label><span>Status</span><select name="status"><option value="publicado" <?=$r['status']==='publicado'?'selected':''?>>Publicado</option><option value="rascunho" <?=$r['status']==='rascunho'?'selected':''?>>Rascunho</option></select></label><button class="btn primary wide" type="submit">Salvar alterações</button><a class="btn ghost wide" target="_blank" href="/segmentos/<?=adm_e($r['slug'])?>/">Visualizar página ↗</a></section><section class="panel"><span class="eyebrow">IA</span><h3>Análise Gemini</h3><p class="muted">A V1 já deixa a integração pronta. A fila de enriquecimento será processada pelo cron nas próximas releases.</p><a class="btn ghost wide" href="<?=adm_e(adm_url('gemini'))?>">Abrir Central Gemini</a></section></aside></form><?php
}

function adm_view_generic_table(string $type): void {
    $cfg=[
      'categories'=>['categories','name','slug','Categorias'], 'services'=>['services','name','slug','Soluções'], 'articles'=>['articles','title','slug','Conteúdos'], 'cases'=>['case_studies','title','slug','Cases']
    ][$type]??null; if(!$cfg)return; [$table,$namecol,$slugcol,$label]=$cfg; $rows=adm_db()->query("SELECT * FROM `$table` ORDER BY `$namecol` LIMIT 600")->fetchAll();
    ?><section class="panel"><div class="panel-head"><div><span class="eyebrow">Site</span><h2><?=adm_e($label)?></h2></div><span class="soft-tag"><?=count($rows)?> registros</span></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Nome</th><th>Slug / URL</th><th>Atualizado</th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td><strong><?=adm_e((string)$r[$namecol])?></strong></td><td><small><?=adm_e((string)$r[$slugcol])?></small></td><td><?=adm_e((string)($r['updated_at']??'—'))?></td></tr><?php endforeach;?></tbody></table></div></section><?php
}

function adm_view_integrations(): void {
    $gtm=adm_integration('gtm');$ga4=adm_integration('ga4');$ads=adm_integration('google_ads');$gem=adm_integration('gemini');$cf=adm_integration('cloudflare_ai');$poll=adm_integration('pollinations_image');$hf=adm_integration('huggingface_image');$horde=adm_integration('aihorde_image');
    ?><form method="post"><input type="hidden" name="action" value="save_integrations"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><div class="integration-grid">
    <?=adm_integration_card('gtm','Google Tag Manager','Centralize tags e eventos pelo GTM.','GTM-XXXXXXX',(string)($gtm['config']['id']??''),(bool)($gtm['enabled']??false))?>
    <?=adm_integration_card('ga4','Google Analytics 4','ID do GA4 associado ao site. Com GTM ativo, o painel não injeta o GA4 diretamente e evita duplicidade.','G-XXXXXXXXXX',(string)($ga4['config']['id']??''),(bool)($ga4['enabled']??false))?>
    <?=adm_integration_card('google_ads','Google Ads','Guarde o ID AW para conversões e remarketing. Com GTM ativo, a publicação fica centralizada no container.','AW-XXXXXXXXXX',(string)($ads['config']['id']??''),(bool)($ads['enabled']??false))?>
    <section class="panel integration-card"><div class="integration-title"><div class="integration-logo ai-logo">✦</div><div><h2>Gemini API</h2><p>IA do Cotativa Admin usando o Free Tier.</p></div><label class="switch"><input type="checkbox" name="gemini_enabled" value="1" <?=!empty($gem['enabled'])?'checked':''?>><i></i></label></div><label><span>Chave da API</span><input type="password" name="gemini_key" placeholder="<?=!empty($gem['secret'])?'Chave configurada · valor oculto':'Informe a chave da API'?>" autocomplete="new-password"></label><label><span>Modelo padrão</span><input name="gemini_model" value="<?=adm_e(adm_gemini_model($gem))?>"></label><div class="inline-note">A chave é criptografada antes de ser salva no banco. Deixe o campo vazio para manter a chave atual. Este é o modelo de compatibilidade usado quando o Model Router estiver desligado. Com o roteador ativo, a Central de IA escolhe automaticamente conforme a tarefa.</div></section>
    <section class="panel integration-card"><div class="integration-title"><div class="integration-logo ai-logo">☁</div><div><h2>Cloudflare Workers AI · Imagens</h2><p>Provedor principal do Radar no plano Free, com trava sem cobrança excedente.</p></div><label class="switch"><input type="checkbox" name="cloudflare_ai_enabled" value="1" <?=!empty($cf['enabled'])?'checked':''?>><i></i></label></div><label><span>Account ID</span><input name="cloudflare_ai_account_id" value="<?=adm_e((string)($cf['config']['account_id']??''))?>" placeholder="Cloudflare Account ID"></label><label><span>API Token</span><input type="password" name="cloudflare_ai_key" placeholder="<?=!empty($cf['secret'])?'Token configurado · valor oculto':'Token Workers AI'?>" autocomplete="new-password"></label><label><span>Modelo</span><input name="cloudflare_ai_model" value="<?=adm_e((string)($cf['config']['model']??adm_setting('radar_image_model_cf','@cf/black-forest-labs/flux-1-schnell')))?>"></label><div class="inline-note"><strong>ZERO-COST LOCK:</strong> no Workers Free, a Cotativa usa somente a alocação gratuita. Ao atingir o limite, a geração para; não há upgrade automático.</div></section>
    <section class="panel integration-card"><div class="integration-title"><div class="integration-logo ai-logo">P</div><div><h2>Pollinations · Imagens</h2><p>Fallback autenticado depois do Cloudflare. Use somente saldo/Pollen gratuito para manter ZERO-COST.</p></div><label class="switch"><input type="checkbox" name="pollinations_image_enabled" value="1" <?=!empty($poll['enabled'])?'checked':''?>><i></i></label></div><label><span>Secret Key</span><input type="password" name="pollinations_image_key" placeholder="<?=!empty($poll['secret'])?'Chave configurada · valor oculto':'sk_… de enter.pollinations.ai'?>" autocomplete="new-password"></label><label><span>Modelo</span><input name="pollinations_image_model" value="<?=adm_e((string)($poll['config']['model']??adm_setting('radar_image_model_pollinations','flux')))?>" placeholder="flux"></label><div class="inline-note"><strong>FALLBACK:</strong> a chave fica somente no servidor. A Cotativa limita chamadas internamente e nunca usa este provedor sem chave configurada.</div></section>
    <section class="panel integration-card"><div class="integration-title"><div class="integration-logo ai-logo">◈</div><div><h2>Hugging Face · Imagens</h2><p>Fallback opcional usando apenas a cota gratuita da conta.</p></div><label class="switch"><input type="checkbox" name="huggingface_image_enabled" value="1" <?=!empty($hf['enabled'])?'checked':''?>><i></i></label></div><label><span>Token HF</span><input type="password" name="huggingface_image_key" placeholder="<?=!empty($hf['secret'])?'Token configurado · valor oculto':'Informe o token do Hugging Face'?>" autocomplete="new-password"></label><label><span>Modelo</span><input name="huggingface_image_model" value="<?=adm_e((string)($hf['config']['model']??adm_setting('radar_image_model_hf','black-forest-labs/FLUX.1-schnell')))?>"></label><div class="inline-note">O token é criptografado. Use a conta Free sem créditos pagos; se a cota gratuita acabar, o Radar interrompe a geração em vez de chamar Gemini pago.</div></section>
    <section class="panel integration-card"><div class="integration-title"><div class="integration-logo ai-logo">H</div><div><h2>AI Horde · Legado</h2><p>Removido do caminho principal por excesso de fila e retries. Mantido apenas para histórico e compatibilidade.</p></div><span class="pill off">Desativado</span></div><div class="inline-note"><strong>LEGACY:</strong> novos jobs não são enviados ao AI Horde desde a v4.10.39. Backlog existente é preservado e redirecionado pelo novo Image Router.</div></section>
    </div><div class="form-actions"><button class="btn primary">Salvar integrações</button><a class="btn ghost" href="<?=adm_e(adm_url('gemini'))?>">Testar Gemini</a></div></form><?php
}
function adm_integration_card(string $slug,string $title,string $desc,string $placeholder,string $value,bool $enabled): string { ob_start(); ?><section class="panel integration-card"><div class="integration-title"><div class="integration-logo">G</div><div><h2><?=$title?></h2><p><?=$desc?></p></div><label class="switch"><input type="checkbox" name="<?=$slug?>_enabled" value="1" <?=$enabled?'checked':''?>><i></i></label></div><label><span>ID</span><input name="<?=$slug?>_id" value="<?=adm_e($value)?>" placeholder="<?=$placeholder?>"></label></section><?php return (string)ob_get_clean(); }

function adm_view_gemini(): void {
    $g=adm_integration('gemini');
    $calls=function_exists('adm_ai_daily_calls')?adm_ai_daily_calls():0;
    $limit=(int)adm_setting('gemini_daily_limit',20);
    $pending=adm_table_exists('ai_suggestions')?(int)adm_db()->query("SELECT COUNT(*) FROM ai_suggestions WHERE status='pending'")->fetchColumn():0;
    $health=adm_ai_router_health_summary();
    $cfg=$health['settings'];
    $usage=$health['usage'];
    $states=$health['states'];
    $catalog=adm_ai_router_catalog();
    $routerOn=(bool)$cfg['enabled'];
    $strategy=(string)$cfg['strategy'];
    $strategyLabel=adm_ai_router_strategy_label($strategy);
    $enabledCount=(int)$health['enabled'];
    $availableCount=(int)$health['available'];
    $limitedCount=(int)$health['limited'];
    $routeLabels=static function(string $task) use($strategy,$cfg,$catalog): string {
        $ids=adm_ai_router_task_order($task,$strategy);$labels=[];
        foreach($ids as $id){
            if(empty($cfg['models'][$id]['enabled'])) continue;
            $labels[]=(string)($catalog[$id]['label']??$id);
        }
        return implode(' → ',$labels);
    };
    ?>
    <div class="metric-grid">
      <?=adm_metric('Roteador IA',$routerOn?'Ativo':'Desligado',$routerOn?$strategyLabel:'Compatibilidade v3.4','good')?>
      <?=adm_metric('Modelos disponíveis',(string)$availableCount,$enabledCount.' habilitados'.($limitedCount?' · '.$limitedCount.' em cooldown':''),$limitedCount?'warn':'good')?>
      <?=adm_metric('Chamadas hoje',$calls.' / '.$limit,'Limite global interno',$calls>=$limit?'warn':'neutral')?>
      <?=adm_metric('Sugestões pendentes',(string)$pending,'Fila de otimização','neutral')?>
    </div>

    <div class="dash-grid">
      <section class="panel span-2">
        <div class="panel-head">
          <div><span class="eyebrow">Cotativa AI Router</span><h2>Central de IA com fallback inteligente.</h2></div>
          <span class="pill <?=$routerOn?'on':'pending'?>"><?=$routerOn?'Roteamento automático':'Modo compatível'?></span>
        </div>
        <div class="hero-panel">
          <div>
            <strong><?=$routerOn?adm_e($strategyLabel):adm_e(adm_gemini_model($g))?></strong>
            <p>O roteador escolhe o modelo conforme a tarefa. Em quota/429, indisponibilidade ou falha transitória, tenta o próximo modelo habilitado. Erros de prompt ou configuração não disparam fallback desnecessário.</p>
          </div>
          <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="test_ai_router_all"><button class="btn primary">Testar modelos habilitados</button></form>
        </div>
        <div class="check-grid" style="margin-top:16px">
          <div><b>1</b><span><strong>Produção editorial</strong><small><?=adm_e($routeLabels('editorial_generation'))?></small></span></div>
          <div><b>2</b><span><strong>Otimização SEO</strong><small><?=adm_e($routeLabels('seo_optimization'))?></small></span></div>
          <div><b>3</b><span><strong>Tarefas complexas</strong><small><?=adm_e($routeLabels('complex'))?></small></span></div>
          <div><b>✓</b><span><strong>Fallback seguro</strong><small>Não duplica publicação e mantém o modelo atual quando o roteador estiver desligado.</small></span></div>
        </div>
      </section>

      <section class="panel">
        <span class="eyebrow">Estratégia</span><h2>Como a Cotativa escolhe</h2>
        <div class="system-list">
          <div><span>Atual</span><strong><?=adm_e($strategyLabel)?></strong></div>
          <div><span>Principal legado</span><strong><?=adm_e(adm_gemini_model($g))?></strong></div>
          <div><span>Processamento</span><strong>Fila + cron</strong></div>
        </div>
        <p class="muted">O limite global continua valendo como trava geral. Cada modelo também pode receber um teto interno próprio.</p>
      </section>
    </div>

    <form method="post" class="panel" style="margin-top:14px">
      <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
      <input type="hidden" name="action" value="save_ai_router">
      <div class="panel-head"><div><span class="eyebrow">Configuração</span><h2>Model Router</h2></div><span class="soft-tag">v3.5.0</span></div>
      <div class="field-grid">
        <label class="toggle-row"><span>Ativar roteamento automático</span><input type="checkbox" name="ai_router_enabled" value="1" <?=$routerOn?'checked':''?>></label>
        <label><span>Estratégia de IA</span><select name="ai_router_strategy"><option value="automatic" <?=$strategy==='automatic'?'selected':''?>>Automática</option><option value="economical" <?=$strategy==='economical'?'selected':''?>>Econômica</option><option value="quality" <?=$strategy==='quality'?'selected':''?>>Qualidade máxima</option></select></label>
      </div>
      <p class="muted">Limite por modelo = 0 significa sem trava interna específica; continuam valendo as cotas reais do Google e o limite global da Cotativa.</p>
      <div class="table-wrap"><table class="data-table"><thead><tr><th>Usar</th><th>Modelo</th><th>Função</th><th>Limite interno/dia</th><th>Uso hoje</th></tr></thead><tbody>
      <?php foreach($catalog as $id=>$meta):
        $mcfg=$cfg['models'][$id]??['enabled'=>false,'daily_limit'=>0];
        $u=$usage[$id]??[];
      ?>
        <tr>
          <td><input type="checkbox" name="ai_model_enabled[<?=adm_e($id)?>]" value="1" <?=!empty($mcfg['enabled'])?'checked':''?>></td>
          <td><strong><?=adm_e((string)$meta['label'])?></strong><small><?=adm_e($id)?></small></td>
          <td><span class="soft-tag"><?=adm_e((string)$meta['badge'])?></span><small><?=adm_e((string)$meta['description'])?></small></td>
          <td><input type="number" min="0" max="100000" name="ai_model_limit[<?=adm_e($id)?>]" value="<?=adm_e((string)($mcfg['daily_limit']??0))?>" style="max-width:140px"></td>
          <td><strong><?=number_format((int)($u['calls']??0),0,',','.')?></strong><small><?=number_format((int)($u['successes']??0),0,',','.')?> OK · <?=number_format((int)($u['quota_hits']??0),0,',','.')?> quota · <?=number_format((int)($u['errors']??0),0,',','.')?> erro</small></td>
        </tr>
      <?php endforeach;?></tbody></table></div>
      <div class="form-actions"><button class="btn primary">Salvar Central de IA</button></div>
    </form>

    <section class="panel" style="margin-top:14px">
      <div class="panel-head"><div><span class="eyebrow">Saúde dos modelos</span><h2>Disponibilidade em tempo real do roteador</h2></div></div>
      <div class="table-wrap"><table class="data-table"><thead><tr><th>Modelo</th><th>Status</th><th>Último sucesso</th><th>Cooldown</th><th>Fallbacks hoje</th><th>Ações</th></tr></thead><tbody>
      <?php foreach($catalog as $id=>$meta):
        $state=$states[$id]??[];
        $u=$usage[$id]??[];
        $rawStatus=(string)($state['status']??'unknown');
        $cool=(string)($state['cooldown_until']??'');
        $coolActive=$cool!==''&&strtotime($cool)!==false&&strtotime($cool)>time();
        if($coolActive && $rawStatus==='available')$rawStatus='limited';
        $label=match($rawStatus){'available'=>'Disponível','limited'=>'Limitado','unavailable'=>'Indisponível','degraded'=>'Instável','error'=>'Erro',default=>'Não testado'};
        $tone=$rawStatus==='available'?'on':(in_array($rawStatus,['error','unavailable'],true)?'off':'pending');
      ?>
        <tr>
          <td><strong><?=adm_e((string)$meta['label'])?></strong><small><?=adm_e($id)?></small></td>
          <td><span class="pill <?=$tone?>"><?=adm_e($label)?></span><?php if(!empty($state['last_http_code'])):?><small>HTTP <?=adm_e((string)$state['last_http_code'])?></small><?php endif;?></td>
          <td><?=adm_e((string)($state['last_success_at']?:'—'))?></td>
          <td><?=adm_e($coolActive?$cool:'—')?></td>
          <td><?=number_format((int)($u['fallbacks']??0),0,',','.')?></td>
          <td><div class="form-actions">
            <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="test_ai_router_model"><input type="hidden" name="model" value="<?=adm_e($id)?>"><button class="btn ghost">Testar</button></form>
            <?php if($coolActive):?><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="clear_ai_router_cooldown"><input type="hidden" name="model" value="<?=adm_e($id)?>"><button class="btn ghost">Liberar</button></form><?php endif;?>
          </div></td>
        </tr>
        <?php if(!empty($state['last_error'])):?><tr><td colspan="6"><small class="muted"><strong>Último retorno:</strong> <?=adm_e(mb_substr((string)$state['last_error'],0,300))?></small></td></tr><?php endif;?>
      <?php endforeach;?></tbody></table></div>
    </section>

    <?php $recent=adm_ai_router_recent_usage(7); ?>
    <section class="panel" style="margin-top:14px">
      <div class="panel-head"><div><span class="eyebrow">Observabilidade</span><h2>Uso dos últimos 7 dias</h2></div><span class="soft-tag"><?=count($recent)?> registros</span></div>
      <?php if(!$recent):?><div class="empty-chart"><strong>Aguardando uso do roteador</strong><p>Os dados por modelo aparecem aqui após os primeiros testes ou chamadas da v3.5.</p></div>
      <?php else:?><div class="table-wrap"><table class="data-table"><thead><tr><th>Data</th><th>Modelo</th><th>Chamadas</th><th>Sucessos</th><th>Quota</th><th>Erros</th><th>Fallbacks</th></tr></thead><tbody><?php foreach($recent as $r):?><tr><td><?=adm_e((string)$r['usage_date'])?></td><td><strong><?=adm_e((string)($catalog[$r['model']]['label']??$r['model']))?></strong><small><?=adm_e((string)$r['model'])?></small></td><td><?=$r['calls']?></td><td><?=$r['successes']?></td><td><?=$r['quota_hits']?></td><td><?=$r['errors']?></td><td><?=$r['fallbacks']?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
    </section>

    <?php $events=adm_ai_router_recent_events(30); ?>
    <section class="panel" style="margin-top:14px">
      <div class="panel-head"><div><span class="eyebrow">Histórico do roteador</span><h2>Últimas chamadas e fallbacks</h2></div><span class="soft-tag"><?=count($events)?> eventos</span></div>
      <?php if(!$events):?><div class="empty-chart"><strong>Nenhum evento ainda</strong><p>O histórico começa a ser preenchido assim que os modelos forem testados ou usados.</p></div>
      <?php else:?><div class="table-wrap"><table class="data-table"><thead><tr><th>Quando</th><th>Tarefa</th><th>Modelo</th><th>Status</th><th>HTTP</th><th>Latência</th><th>Rota</th></tr></thead><tbody>
      <?php foreach($events as $e):
        $st=(string)$e['status'];$tone=$st==='success'?'on':(in_array($st,['error','unavailable'],true)?'off':'pending');
      ?><tr><td><?=adm_e((string)$e['created_at'])?></td><td><?=adm_e(str_replace('_',' ',(string)$e['task_type']))?></td><td><strong><?=adm_e((string)($catalog[$e['model']]['label']??$e['model']))?></strong><small><?=adm_e((string)$e['model'])?></small></td><td><span class="pill <?=$tone?>"><?=adm_e($st)?></span></td><td><?=adm_e((string)($e['http_code']?:'—'))?></td><td><?=!empty($e['latency_ms'])?number_format((int)$e['latency_ms'],0,',','.').' ms':'—'?></td><td><?=((int)$e['is_fallback']===1)?'<span class="soft-tag">fallback</span>':'principal'?></td></tr>
      <?php endforeach;?></tbody></table></div><?php endif;?>
    </section>
    <?php
}

function adm_view_search_console(): void {
    $d=adm_sc_data();
    $method=adm_sc_auth_method();
    $saEmail=adm_sc_service_account_email();
    $connected=$method==='service_account' ? $saEmail!=='' : !empty($d['secret']['refresh_token']);
    $sites=[];$siteError='';
    if($connected){try{$sites=adm_sc_sites();}catch(Throwable $e){$siteError=$e->getMessage();}}
    $sum=adm_table_exists('search_console_summary')?adm_db()->query('SELECT * FROM search_console_summary WHERE id=1')->fetch():false;
    $current=(string)($d['config']['site_url']??'sc-domain:cotativa.com');
    $methodLabel=$method==='service_account'?'Conta de serviço':'OAuth';
    ?>
    <div class="metric-grid">
      <?=adm_metric('Conexão',$connected?'Configurada':'Pendente',$connected?$methodLabel:'Configurar autenticação',$connected?'good':'warn')?>
      <?=adm_metric('Propriedade',$current?:'—','Search Console','neutral')?>
      <?=adm_metric('Última sincronização',(string)adm_setting('sc_last_sync','—'),'Desempenho','neutral')?>
      <?=adm_metric('URLs inspecionadas',(string)adm_count_indexed(),'Status salvo no banco','neutral')?>
    </div>
    <div class="dash-grid">
      <section class="panel span-2">
        <div class="panel-head"><div><span class="eyebrow">Plano B</span><h2>Conta de serviço · sem callback</h2></div><span class="pill <?=$method==='service_account'&&$connected?'on':'pending'?>"><?=$method==='service_account'&&$connected?'Configurada':'Configurar'?></span></div>
        <p class="muted">A autenticação acontece servidor a servidor. O JSON é criptografado antes de ser salvo e não passa pelo callback bloqueado pelo ModSecurity.</p>
        <?php if($saEmail!==''):?>
          <div class="inline-note"><strong>Conta de serviço:</strong> <?=adm_e($saEmail)?><br><small>Adicione este e-mail no Search Console em Configurações → Usuários e permissões, de preferência como Usuário pleno.</small></div>
        <?php endif;?>
        <form method="post" enctype="multipart/form-data" style="margin-top:16px">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="save_search_console_service_account">
          <label><span>Propriedade do Search Console</span><input name="sc_site_url" value="<?=adm_e($current)?>" placeholder="sc-domain:cotativa.com" required></label>
          <label><span>Arquivo JSON da conta de serviço</span><input type="file" name="sc_service_account_json" accept="application/json,.json" required></label>
          <div class="form-actions"><button class="btn primary">Salvar conta de serviço</button></div>
        </form>
        <?php if($saEmail!==''):?>
          <form method="post" style="margin-top:12px">
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <input type="hidden" name="action" value="test_search_console_access">
            <button class="btn ghost">Testar acesso ao Search Console</button>
          </form>
        <?php endif;?>
        <?php if($siteError):?><div class="flash error" style="margin-top:14px"><?=adm_e($siteError)?></div><?php endif;?>
        <?php if($sites):?><div class="mini-list" style="margin-top:14px"><b>Propriedades disponíveis para esta conta</b><?php foreach($sites as $site):?><span>• <?=adm_e((string)($site['siteUrl']??''))?> · <?=adm_e((string)($site['permissionLevel']??''))?></span><?php endforeach;?></div><?php endif;?>
      </section>

      <section class="panel">
        <span class="eyebrow">Sincronização</span><h2>Desempenho orgânico</h2>
        <p class="muted">Importa cliques, impressões, CTR e posição por página nos últimos 28 dias.</p>
        <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="search_console_sync"><button class="btn primary wide" <?=$connected?'':'disabled'?>>Sincronizar agora</button></form>
      </section>

      <section class="panel">
        <span class="eyebrow">Indexação</span><h2>URL Inspection</h2>
        <p class="muted">Coloca as páginas de segmentos na fila para consultar cobertura, canonical do Google e última rastreada.</p>
        <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="queue_url_inspections"><button class="btn ghost wide" <?=$connected?'':'disabled'?>>Enfileirar segmentos</button></form>
      </section>
    </div>

    <details class="panel" style="margin-top:14px">
      <summary><strong>OAuth antigo (fallback)</strong></summary>
      <p class="muted">Mantenha apenas como alternativa. Na HostGator o callback OAuth está sendo bloqueado pelo ModSecurity.</p>
      <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="save_search_console_config"><div class="field-grid"><label><span>OAuth Client ID</span><input name="sc_client_id" value="<?=adm_e((string)($d['config']['client_id']??''))?>" placeholder="...apps.googleusercontent.com"></label><label><span>OAuth Client Secret</span><input type="password" name="sc_client_secret" placeholder="<?=!empty($d['secret']['client_secret'])?'••••••••••••':'Informe o segredo'?>" autocomplete="new-password"></label></div><label><span>URI de redirecionamento</span><input value="<?=adm_e(adm_sc_callback_url())?>" readonly></label><label><span>Propriedade</span><input name="sc_site_url" value="<?=adm_e($current)?>"></label><div class="form-actions"><button class="btn ghost">Salvar OAuth</button><?php if(!empty($d['config']['client_id'])&&!empty($d['secret']['client_secret'])):?><a class="btn ghost" href="<?=adm_e(adm_url('search-console',['oauth'=>'start']))?>">Conectar com Google</a><?php endif;?></div></form>
    </details>

    <?php if($sum):?><section class="panel" style="margin-top:14px"><div class="panel-head"><div><span class="eyebrow">Últimos 28 dias</span><h2>Resumo de pesquisa orgânica</h2></div></div><div class="content-summary"><div><strong><?=number_format((float)$sum['clicks'],0,',','.')?></strong><span>Cliques</span></div><div><strong><?=number_format((float)$sum['impressions'],0,',','.')?></strong><span>Impressões</span></div><div><strong><?=number_format((float)$sum['ctr']*100,1,',','.')?>%</strong><span>CTR</span></div><div><strong><?=number_format((float)$sum['position'],1,',','.')?></strong><span>Posição média</span></div></div></section><?php endif;
}
function adm_count_indexed(): int { try{return (int)adm_db()->query('SELECT COUNT(*) FROM indexation_status')->fetchColumn();}catch(Throwable){return 0;} }

function adm_view_seo(): void {
    $rows=adm_latest_seo_rows(150);$last=(string)adm_setting('seo_last_audit','Nunca');$crit=0;$good=0;foreach($rows as $r){if($r['status']==='prioridade_alta')$crit++;if(in_array($r['status'],['excelente','bom'],true))$good++;}
    ?><div class="metric-grid"><?=adm_metric('Segmentos',(string)adm_count('segments'),'Monitorados','good')?><?=adm_metric('Auditorias recentes',(string)count($rows),'Última: '.$last,'neutral')?><?=adm_metric('Prioridade alta',(string)$crit,'Revisão editorial','warn')?><?=adm_metric('Bom/Excelente',(string)$good,'Amostra atual','good')?></div>
    <section class="panel"><div class="panel-head"><div><span class="eyebrow">Auditoria local</span><h2>SEO antes da IA</h2></div><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="run_local_seo_audit"><button class="btn primary">Auditar 500 segmentos</button></form></div><p class="muted">O PHP verifica estrutura, conteúdo, repetição editorial e relações internas sem consumir Gemini. A IA entra apenas nas páginas que realmente precisam de revisão.</p></section>
    <section class="panel" style="margin-top:14px"><div class="panel-head"><div><span class="eyebrow">Prioridades</span><h2>Páginas para trabalhar primeiro</h2></div><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="queue_top_gemini"><button class="btn ghost">Enviar top 10 para fila Gemini</button></form></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Página</th><th>SEO</th><th>Originalidade</th><th>Google</th><th>Indexação</th><th>Status</th><th></th></tr></thead><tbody><?php if(!$rows):?><tr><td colspan="7">Execute a primeira auditoria local.</td></tr><?php endif;foreach($rows as $r):?><tr><td><strong><?=adm_e($r['title']?:$r['route'])?></strong><small><?=adm_e($r['route'])?></small></td><td><strong><?=$r['score']?>/100</strong><small>Téc. <?=$r['technical_score']?> · Conteúdo <?=$r['content_score']?></small></td><td><strong><?=$r['originality_score']?>/100</strong><small>Risco similaridade <?=number_format((float)$r['similarity_score'],0)?>%</small></td><td><strong><?=number_format((float)($r['impressions']??0),0,',','.')?> imp.</strong><small><?=number_format((float)($r['clicks']??0),0,',','.')?> cliques · pos. <?=number_format((float)($r['position']??0),1,',','.')?></small></td><td><span class="soft-tag"><?=adm_e((string)($r['coverage_state']?:'—'))?></span></td><td><span class="pill <?=in_array($r['status'],['excelente','bom'],true)?'on':($r['status']==='prioridade_alta'?'off':'pending')?>"><?=adm_e($r['status']==='applied'?'aplicado':str_replace('_',' ',$r['status']))?></span></td><td><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="queue_gemini_segment"><input type="hidden" name="segment_slug" value="<?=adm_e((string)$r['entity_slug'])?>"><button class="btn ghost">Fila IA</button></form></td></tr><?php endforeach;?></tbody></table></div></section><?php
}

function adm_view_indexation(): void {
    if(function_exists('adm_view_indexation_intelligence')){
        adm_view_indexation_intelligence();
        return;
    }
    echo '<section class="panel"><div class="empty-chart"><strong>Indexation Intelligence indisponível</strong><p>Atualize o módulo de indexação.</p></div></section>';
}

function adm_view_ai_visibility(): void {
    $st=adm_geo_stats();
    $catalog=adm_geo_crawler_catalog();
    $rules=adm_geo_crawler_settings();
    $test=$st['crawler_test'];
    $rows=adm_table_exists('geo_page_audits')?adm_geo_readiness_rows(600):[];
    $llmsAuto=(bool)adm_setting('geo_llms_auto',true);
    $auditAuto=(bool)adm_setting('geo_auto_audit',true);
    $auditHours=(int)adm_setting('geo_audit_interval_hours',12);
    $lastAudit=(string)adm_setting('geo_last_audit_at','');
    $robotsApplied=(string)adm_setting('geo_robots_applied_at','');
    ?>
    <div class="metric-grid">
      <?=adm_metric('AI Readiness',$st['pages']?($st['average'].' / 100'):'—',$st['pages']?($st['pages'].' páginas auditadas'):'Execute a primeira auditoria',$st['average']>=85?'good':($st['average']>=70?'neutral':'warn'))?>
      <?=adm_metric('Páginas prontas',(string)$st['ready'],$st['critical'].' críticas · '.$st['review'].' para revisar',$st['critical']?'warn':'good')?>
      <?=adm_metric('Crawlers de busca',$st['search_allowed'].' / 3','OpenAI + Claude configurados',$st['search_allowed']>=3?'good':'warn')?>
      <?=adm_metric('llms.txt',$st['llms_exists']?'Ativo':'Pendente',$st['llms_exists']?($st['llms_count'].' URLs · '.$st['llms_generated_at']):'Compatibilidade opcional',$st['llms_exists']?'good':'warn')?>
    </div>

    <div class="dash-grid">
      <section class="panel span-2">
        <div class="panel-head"><div><span class="eyebrow">AI Discovery</span><h2>Controle de crawlers de IA.</h2></div><span class="pill <?=$st['robots_managed']?'on':'pending'?>"><?=$st['robots_managed']?'Bloco gerenciado ativo':'Ainda não aplicado'?></span></div>
        <p class="muted">Busca/visibilidade e treinamento são controles diferentes. A Cotativa recomenda permitir crawlers de busca e deixa crawlers de treinamento em “herdar” até você decidir.</p>
        <form method="post">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="save_geo_crawlers">
          <div class="table-wrap"><table class="data-table"><thead><tr><th>Crawler</th><th>Uso</th><th>Política</th><th>Último teste</th></tr></thead><tbody>
          <?php foreach($catalog as $agent=>$meta):
            $state=(string)($rules[$agent]??'inherit');
            $tr=is_array($test[$agent]??null)?$test[$agent]:null;
          ?>
            <tr>
              <td><strong><?=adm_e((string)$meta['label'])?></strong><small><?=adm_e($meta['provider'].' · '.$agent)?></small></td>
              <td><span class="soft-tag"><?=adm_e((string)$meta['kind'])?></span><small><?=adm_e((string)$meta['purpose'])?></small></td>
              <td><select name="geo_crawler_rule[<?=adm_e($agent)?>]">
                <option value="allow" <?=$state==='allow'?'selected':''?>>Permitir</option>
                <option value="inherit" <?=$state==='inherit'?'selected':''?>>Herdar robots atual</option>
                <option value="block" <?=$state==='block'?'selected':''?>>Bloquear</option>
              </select></td>
              <td><?php if($tr):?><span class="pill <?=!empty($tr['ok'])?'on':'off'?>"><?=!empty($tr['ok'])?'HTTP '.$tr['code']:'Falha '.$tr['code']?></span><small><?=number_format((int)($tr['latency_ms']??0),0,',','.')?> ms</small><?php else:?><span class="muted">Não testado</span><?php endif;?></td>
            </tr>
          <?php endforeach;?></tbody></table></div>
          <div class="inline-note">Permitir <strong>OAI-SearchBot</strong>, <strong>Claude-SearchBot</strong> e <strong>Claude-User</strong> ajuda a manter o site acessível a recursos de busca desses serviços. GPTBot e ClaudeBot são separados porque estão ligados a desenvolvimento/treinamento. Google-Extended também é um controle separado do Google Search.</div>
          <div class="form-actions"><button class="btn primary">Aplicar regras no robots.txt</button></div>
        </form>
        <form method="post" style="margin-top:10px"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="test_geo_crawlers"><button class="btn ghost">Testar acesso HTTP dos crawlers</button></form>
        <p class="muted">Última aplicação: <?=adm_e($robotsApplied?:'—')?> · último teste: <?=adm_e($st['crawler_test_at']?:'—')?>. O teste HTTP parte do servidor e é diagnóstico; firewall/CDN externo ainda pode aplicar regras próprias.</p>
      </section>

      <section class="panel">
        <span class="eyebrow">LLM discovery</span><h2>llms.txt automático</h2>
        <div class="system-list">
          <div><span>llms.txt</span><strong><?=$st['llms_exists']?'Disponível':'Pendente'?></strong></div>
          <div><span>llms-full.txt</span><strong><?=$st['llms_full_exists']?'Disponível':'Pendente'?></strong></div>
          <div><span>URLs indexadas no arquivo</span><strong><?=number_format((int)$st['llms_count'],0,',','.')?></strong></div>
          <div><span>Gerado em</span><strong><?=adm_e($st['llms_generated_at']?:'—')?></strong></div>
        </div>
        <p class="muted">Recurso complementar e experimental. Ele não substitui sitemap, indexação, canonical ou robots e não é tratado como fator de ranking.</p>
        <div class="form-actions">
          <?php if($st['llms_exists']):?><a class="btn ghost" href="/llms.txt" target="_blank" rel="noopener">Abrir llms.txt ↗</a><?php endif;?>
          <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="generate_llms"><button class="btn primary">Gerar / atualizar</button></form>
        </div>
      </section>
    </div>

    <section class="panel" style="margin-top:14px">
      <div class="panel-head"><div><span class="eyebrow">AI Readiness</span><h2>Prontidão técnica por página.</h2></div><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="run_geo_audit"><button class="btn primary">Auditar agora</button></form></div>
      <p class="muted">A nota mede sinais técnicos observáveis: indexabilidade, sitemap, canonical, title, description, lastmod, inspeção do Google e registro estrutural de conteúdo. Não é uma previsão de citação por IA.</p>
      <?php if(!$rows):?><div class="empty-chart"><strong>Aguardando primeira auditoria</strong><p>Execute “Auditar agora” para calcular a prontidão das páginas públicas.</p></div>
      <?php else:?><div class="table-wrap"><table class="data-table"><thead><tr><th>Página</th><th>Readiness</th><th>Google</th><th>Sitemap</th><th>Canonical</th><th>Metadados</th><th>Oportunidade</th></tr></thead><tbody>
      <?php foreach($rows as $r):
        $issues=json_decode((string)($r['issues_json']??'[]'),true)?:[];
        $tone=$r['status']==='ready'?'on':($r['status']==='critical'?'off':'pending');
      ?>
        <tr>
          <td><strong><?=adm_e((string)($r['title']?:$r['route']))?></strong><small><?=adm_e((string)$r['route'])?></small></td>
          <td><span class="pill <?=$tone?>"><?=(int)$r['score']?>/100</span><small><?=adm_e((string)$r['status'])?></small></td>
          <td><strong><?=((int)$r['google_indexed']===1)?'Indexada':'Pendente'?></strong><small><?=adm_e((string)($r['coverage_state']?:'Sem inspeção'))?></small></td>
          <td><?=((int)$r['in_sitemap']===1)?'<span class="pill on">OK</span>':'<span class="pill off">Fora</span>'?></td>
          <td><?=((int)$r['canonical_ok']===1)?'<span class="pill on">OK</span>':'<span class="pill off">Revisar</span>'?></td>
          <td><small>Title <?=((int)$r['title_ok']===1)?'✓':'×'?> · Desc <?=((int)$r['description_ok']===1)?'✓':'×'?> · Lastmod <?=((int)$r['lastmod_ok']===1)?'✓':'×'?></small></td>
          <td><small><?=adm_e((string)($issues[0]??'Sem pendência técnica relevante.'))?></small><?php if((float)($r['impressions']??0)>0):?><small><?=number_format((float)$r['impressions'],0,',','.')?> imp. · <?=number_format((float)($r['clicks']??0),0,',','.')?> cliques</small><?php endif;?></td>
        </tr>
      <?php endforeach;?></tbody></table></div><?php endif;?>
      <p class="muted">Última auditoria: <?=adm_e($lastAudit?:'—')?>.</p>
    </section>

    <section class="panel" style="margin-top:14px">
      <div class="panel-head"><div><span class="eyebrow">v3.8 · Full Automation</span><h2>SEO Autopilot.</h2></div><span class="pill on">Automático</span></div>
      <p class="muted">As páginas que saírem de “ready” podem entrar automaticamente na fila de correção, inspeção e revisão editorial. O histórico mantém Antes × Depois e rollback.</p>
      <div class="form-actions"><a class="btn primary" href="<?=adm_e(adm_url('autopilot'))?>">Abrir SEO Autopilot</a></div>
    </section>

    <form method="post" class="panel" style="margin-top:14px">
      <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
      <input type="hidden" name="action" value="save_geo_settings">
      <div class="panel-head"><div><span class="eyebrow">Automação</span><h2>Manutenção de visibilidade IA</h2></div></div>
      <div class="field-grid">
        <label class="toggle-row"><span>Atualizar llms.txt quando o conteúdo mudar</span><input type="checkbox" name="geo_llms_auto" value="1" <?=$llmsAuto?'checked':''?>></label>
        <label class="toggle-row"><span>Auditar AI Readiness automaticamente</span><input type="checkbox" name="geo_auto_audit" value="1" <?=$auditAuto?'checked':''?>></label>
        <label><span>Intervalo da auditoria (horas)</span><input type="number" min="1" max="168" name="geo_audit_interval_hours" value="<?=adm_e((string)$auditHours)?>"></label>
      </div>
      <div class="form-actions"><button class="btn primary">Salvar automação</button></div>
    </form>
    <?php
}

function adm_view_sitemap(): void {
    $st=adm_sitemap_stats();
    $files=$st['files'];
    $google=$st['google'];
    $versions=$st['versions']??[];
    $events=$st['guardian_events']??[];
    $auto=(bool)adm_setting('sitemap_auto_rebuild',true);
    $googleAuto=(bool)adm_setting('sitemap_google_auto_sync',true);
    $guardianEnabled=(bool)adm_setting('sitemap_google_guardian_enabled',true);
    $hours=(int)adm_setting('sitemap_google_sync_interval_hours',6);
    $cooldown=(int)adm_setting('sitemap_google_submit_cooldown_minutes',60);
    $lastGoogle=(string)adm_setting('sitemap_google_last_sync','');

    $googleState='Não enviado';
    $googleTone='warn';
    if($google){
        if((int)$google['errors']>0){$googleState='Com erros';$googleTone='warn';}
        elseif((int)$google['is_pending']===1){$googleState='Processando';$googleTone='warn';}
        else{$googleState='Ativo';$googleTone='good';}
    }

    $pendingLocal=(
        !empty($st['source_fingerprint'])
        && !empty($st['stored_fingerprint'])
        && !hash_equals((string)$st['source_fingerprint'],(string)$st['stored_fingerprint'])
    );
    $guardianState='Protegido';
    $guardianTone='on';
    if(!$guardianEnabled){$guardianState='Desligado';$guardianTone='pending';}
    elseif($pendingLocal){$guardianState='Mudança detectada';$guardianTone='pending';}
    elseif(empty($st['google_in_sync'])){$guardianState='Sincronização pendente';$guardianTone='pending';}

    $sentAt=(string)($google['last_submitted_at']??'');
    if($sentAt==='')$sentAt=(string)($st['last_submit_success']??'');
    $readAt=(string)($google['last_downloaded_at']??'');
    ?>
    <div class="metric-grid">
      <?=adm_metric('URLs publicadas',(string)$st['total'],'Somente páginas publicadas e indexáveis',$st['total']?'good':'warn')?>
      <?=adm_metric('Gerado pela Cotativa',$st['generated_at']?:'—',$pendingLocal?'Mudança no banco aguardando próximo ciclo':'Fingerprint local alinhado',$pendingLocal?'warn':'good')?>
      <?=adm_metric('Enviado ao Google',$sentAt?:'—',$st['google_in_sync']?'Mesma versão do sitemap local':'Guardian compara por hash',$st['google_in_sync']?'good':'warn')?>
      <?=adm_metric('Lido pelo Google',$readAt?:'—',$lastGoogle?'Status consultado: '.$lastGoogle:'Ainda não sincronizado',$readAt?'good':'neutral')?>
    </div>

    <div class="dash-grid">
      <section class="panel span-2">
        <div class="panel-head">
          <div><span class="eyebrow">Sitemap Guardian · v4.7.2</span><h2>Banco → fingerprint → sitemap → Google.</h2></div>
          <span class="pill <?=$guardianTone?>"><?=adm_e($guardianState)?></span>
        </div>
        <p class="muted">O Guardian não depende mais apenas do maior <code>updated_at</code>. Ele cria uma impressão digital do conjunto real de páginas, rotas, canonicals, indexabilidade e hashes de conteúdo. Quando essa versão muda, o sitemap é reconstruído e o Google é sincronizado automaticamente.</p>

        <div class="hero-panel">
          <div>
            <strong><?=adm_e($st['index_url'])?></strong>
            <p>Versão local <code><?=adm_e(substr((string)($st['index_hash']?:'—'),0,14))?><?=!empty($st['index_hash'])?'…':''?></code> · versão enviada <code><?=adm_e(substr((string)($st['submitted_hash']?:'—'),0,14))?><?=!empty($st['submitted_hash'])?'…':''?></code></p>
          </div>
          <div class="form-actions">
            <?php if($st['index_exists']):?><a class="btn ghost" href="<?=adm_e($st['index_url'])?>" target="_blank" rel="noopener">Abrir sitemap ↗</a><?php endif;?>
            <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="rebuild_sitemap"><button class="btn primary">Regerar + verificar</button></form>
          </div>
        </div>

        <div class="check-grid" style="margin-top:16px">
          <div><b>1</b><span><strong>Banco</strong><small>Qualquer mudança relevante altera o fingerprint real.</small></span></div>
          <div><b>2</b><span><strong>Gerado</strong><small>Sitemap é refeito somente quando a versão efetivamente muda.</small></span></div>
          <div><b>3</b><span><strong>Enviado</strong><small>Guardian envia se o hash local ainda não foi submetido ou se o sitemap sumiu do Google.</small></span></div>
          <div><b>4</b><span><strong>Lido</strong><small>Search Console informa quando o Google voltou a baixar o arquivo.</small></span></div>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">Google Search Console</span><h2>Auto-healing</h2></div><span class="pill <?=$googleTone==='good'?'on':'pending'?>"><?=adm_e($googleState)?></span></div>
        <div class="system-list">
          <div><span>Gerado Cotativa</span><strong><?=adm_e((string)($st['generated_at']?:'—'))?></strong></div>
          <div><span>Enviado Google</span><strong><?=adm_e($sentAt?:'—')?></strong></div>
          <div><span>Lido Google</span><strong><?=adm_e($readAt?:'—')?></strong></div>
          <div><span>Hash local × enviado</span><strong><?=$st['google_in_sync']?'<span class="pill on">IGUAIS</span>':'<span class="pill pending">DIFERENTES</span>'?></strong></div>
          <div><span>Erros / avisos</span><strong><?=(int)($google['errors']??0)?> / <?=(int)($google['warnings']??0)?></strong></div>
        </div>
        <?php if(!empty($st['last_submit_error'])):?><div class="flash error" style="margin-top:12px"><?=adm_e((string)$st['last_submit_error'])?></div><?php endif;?>
        <div class="form-actions" style="margin-top:14px">
          <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="submit_sitemap_google"><button class="btn primary wide">Forçar envio agora</button></form>
          <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="sync_sitemap_google"><button class="btn ghost wide">Executar Guardian agora</button></form>
        </div>
      </section>
    </div>

    <section class="panel" style="margin-top:14px">
      <div class="panel-head"><div><span class="eyebrow">Arquivos</span><h2>Mapa atual do site</h2></div><span class="soft-tag"><?=number_format((int)$st['total'],0,',','.')?> URLs</span></div>
      <?php if(!$files):?><div class="empty-chart"><strong>Sitemap ainda não gerado</strong><p>O próximo Worker gerará automaticamente ou você pode usar “Regerar + verificar”.</p></div>
      <?php else:?><div class="table-wrap"><table class="data-table"><thead><tr><th>Tipo</th><th>Arquivo</th><th>URLs</th><th>Último lastmod</th><th>Gerado em</th><th>Abrir</th></tr></thead><tbody>
      <?php $labels=array_map(static fn($x)=>(string)$x['label'],adm_sitemap_groups()); foreach($files as $r):?>
        <tr><td><strong><?=adm_e($labels[$r['sitemap_key']]??$r['sitemap_key'])?></strong></td><td><?=adm_e((string)$r['filename'])?></td><td><?=number_format((int)$r['url_count'],0,',','.')?></td><td><?=adm_e((string)($r['lastmod_max']?:'—'))?></td><td><?=adm_e((string)$r['generated_at'])?></td><td><a class="mini-link" href="<?=adm_e((string)$r['public_url'])?>" target="_blank" rel="noopener">Abrir ↗</a></td></tr>
      <?php endforeach;?></tbody></table></div><?php endif;?>
    </section>

    <div class="dash-grid" style="margin-top:14px">
      <section class="panel span-2">
        <div class="panel-head"><div><span class="eyebrow">Versões locais</span><h2>Histórico de gerações</h2></div><span class="soft-tag"><?=count($versions)?> recentes</span></div>
        <?php if(!$versions):?><div class="empty-chart"><strong>Histórico começa nesta versão</strong><p>A próxima reconstrução do sitemap será registrada aqui com fingerprint e hash do XML.</p></div>
        <?php else:?><div class="table-wrap"><table class="data-table"><thead><tr><th>Gerado</th><th>URLs</th><th>Arquivos</th><th>Origem</th><th>Fingerprint</th><th>Hash XML</th></tr></thead><tbody>
        <?php foreach($versions as $v):?><tr><td><?=adm_e((string)$v['generated_at'])?></td><td><?=(int)$v['total_urls']?></td><td><?=(int)$v['files_count']?></td><td><?=adm_e((string)$v['trigger_source'])?></td><td><code><?=adm_e(substr((string)$v['source_fingerprint'],0,12))?>…</code></td><td><code><?=adm_e(substr((string)$v['index_hash'],0,12))?>…</code></td></tr><?php endforeach;?>
        </tbody></table></div><?php endif;?>
      </section>

      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">Guardian</span><h2>Últimos eventos</h2></div></div>
        <?php if(!$events):?><div class="empty-chart"><strong>Sem eventos ainda</strong><p>O próximo ciclo do Worker iniciará o histórico do Guardian.</p></div>
        <?php else:?><div class="system-list"><?php foreach(array_slice($events,0,8) as $ev):?><div><span><?=adm_e((string)$ev['event_type'])?><small><?=adm_e((string)$ev['created_at'])?></small></span><strong class="<?=($ev['status']==='success'?'ok':'')?>"><?=adm_e((string)$ev['message'])?></strong></div><?php endforeach;?></div><?php endif;?>
      </section>
    </div>

    <form method="post" class="panel" style="margin-top:14px">
      <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
      <input type="hidden" name="action" value="save_sitemap_settings">
      <div class="panel-head"><div><span class="eyebrow">Automação</span><h2>Manutenção contínua</h2></div><span class="pill <?=$guardianEnabled?'on':'pending'?>"><?=$guardianEnabled?'GUARDIAN ATIVO':'GUARDIAN OFF'?></span></div>
      <div class="field-grid">
        <label class="toggle-row"><span>Reconstruir automaticamente quando o fingerprint mudar</span><input type="checkbox" name="sitemap_auto_rebuild" value="1" <?=$auto?'checked':''?>></label>
        <label class="toggle-row"><span>Sitemap Guardian: autocorrigir e enviar ao Google</span><input type="checkbox" name="sitemap_google_guardian_enabled" value="1" <?=$guardianEnabled?'checked':''?>></label>
        <label class="toggle-row"><span>Consultar status do Search Console automaticamente</span><input type="checkbox" name="sitemap_google_auto_sync" value="1" <?=$googleAuto?'checked':''?>></label>
        <label><span>Consulta de status (horas)</span><input type="number" min="1" max="48" name="sitemap_google_sync_interval_hours" value="<?=adm_e((string)$hours)?>"></label>
        <label><span>Cooldown entre reenvios (minutos)</span><input type="number" min="15" max="1440" name="sitemap_google_submit_cooldown_minutes" value="<?=adm_e((string)$cooldown)?>"></label>
      </div>
      <div class="inline-note">O Guardian não fica reenviando a cada 20 minutos. Ele só envia quando existe motivo objetivo: nova versão local ainda não submetida, sitemap ausente no Search Console, erro remoto ou ação manual. O cooldown protege a API contra repetição.</div>
      <div class="form-actions"><button class="btn primary">Salvar automação</button></div>
    </form>
    <?php
}

function adm_view_ai_suggestions(): void {
    adm_view_ai_suggestions_premium();
}

function adm_view_health(): void {
    $checks=[['PHP 8.5+',version_compare(PHP_VERSION,'8.5.0','>=')],['PDO MySQL',extension_loaded('pdo_mysql')],['cURL',extension_loaded('curl')],['OpenSSL',extension_loaded('openssl')],['Sessões locais',is_writable(COTATIVA_ROOT.'/storage/sessions')],['Logs graváveis',is_writable(COTATIVA_ROOT.'/storage/logs')],['Banco de dados',true],['Instalador bloqueado',is_file(COTATIVA_ROOT.'/storage/install.lock')]];
    ?><section class="panel"><div class="panel-head"><div><span class="eyebrow">Diagnóstico</span><h2>Servidor e aplicação</h2></div></div><div class="health-list"><?php foreach($checks as [$label,$ok]):?><div><span><?=$label?></span><b class="pill <?=$ok?'on':'off'?>"><?=$ok?'OK':'Atenção'?></b></div><?php endforeach;?></div></section><?php
}

function adm_view_jobs(): void {
    $stats=function_exists('adm_automation_control_stats')?adm_automation_control_stats():[];
    $breakdown=function_exists('adm_automation_breakdown_all')?adm_automation_breakdown_all():[];
    $recent=function_exists('adm_automation_recent_results')?adm_automation_recent_results(12):[];
    $next=function_exists('adm_automation_next_jobs')?adm_automation_next_jobs(10):[];
    $issues=function_exists('adm_automation_issue_summary')?adm_automation_issue_summary():[];
    $manual=function_exists('adm_autopilot_manual_exceptions')?adm_autopilot_manual_exceptions(6):[];
    $worker=$stats['worker']??[];
    $rows=adm_db()->query("SELECT *,CASE WHEN locked_at IS NULL THEN NULL ELSE TIMESTAMPDIFF(MINUTE,locked_at,NOW()) END AS lock_age_minutes FROM jobs ORDER BY id DESC LIMIT 100")->fetchAll();

    $success=(float)($stats['success_24h']??0);
    $workerStatus=(string)($worker['status']??'unknown');
    $workerTone=in_array($workerStatus,['done','success'],true)?'on':(in_array($workerStatus,['failed','error','stale'],true)?'off':'pending');
    $age=$worker['age']??null;
    $avg=(int)($stats['avg_seconds_24h']??0);
    $avgLabel=$avg>=60?floor($avg/60).'m '.($avg%60).'s':$avg.'s';
    ?>
    <div class="automation-shell">
      <section class="automation-hero">
        <div>
          <span class="eyebrow">COTATIVA AUTOMATION CONTROL CENTER</span>
          <h2>Fila, resultados e saúde operacional em uma única visão.</h2>
          <p>O painel acompanha o que está aguardando, processando, repetindo, concluindo e exigindo atenção. A tabela técnica continua disponível no final para diagnóstico detalhado.</p>
          <div class="form-actions">
            <a class="btn primary" href="<?=adm_e(adm_url('autopilot'))?>">Abrir SEO Autopilot</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('runs'))?>">Ver execuções</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('cron'))?>">Worker / Cron</a>
          </div>
        </div>
        <div class="automation-worker <?=$workerTone==='on'?'is-on':($workerTone==='off'?'is-off':'')?>">
          <i></i>
          <span>WORKER CENTRAL</span>
          <strong><?=adm_e(strtoupper($workerStatus))?></strong>
          <small>Última execução: <?=adm_e((string)($worker['last']??'—'))?></small>
          <small><?=($age===null?'Idade desconhecida':((int)$age.' min desde a última execução'))?></small>
          <small>Watchdog: <strong><?=((bool)adm_setting('worker_watchdog_enabled',true))?'AUTO-RECOVERY ATIVO':'OFF'?></strong></small>
        </div>
      </section>

      <div class="automation-kpis">
        <article><span>Aguardando</span><strong><?=number_format((int)($stats['pending']??0),0,',','.')?></strong><small>tarefas pending</small></article>
        <article><span>Processando</span><strong><?=number_format((int)($stats['processing']??0),0,',','.')?></strong><small>em execução agora</small></article>
        <article class="<?=((int)($stats['retry']??0)>0)?'warn':''?>"><span>Retry</span><strong><?=number_format((int)($stats['retry']??0),0,',','.')?></strong><small>novas tentativas agendadas</small></article>
        <article><span>Concluídas 24h</span><strong><?=number_format((int)($stats['done_24h']??0),0,',','.')?></strong><small>jobs finalizados</small></article>
        <article class="<?=$success>=95?'good':($success>=80?'':'warn')?>"><span>Sucesso 24h</span><strong><?=number_format($success,1,',','.')?>%</strong><small><?=number_format((int)($stats['runs_24h']??0),0,',','.')?> execuções · média <?=$avgLabel?></small></article>
        <article class="<?=((int)($stats['failed']??0)>0)?'warn':''?>"><span>Falhas definitivas</span><strong><?=number_format((int)($stats['failed']??0),0,',','.')?></strong><small>jobs que não voltarão sozinhos</small></article>
        <article class="<?=((int)($stats['manual_exceptions']??0)>0)?'warn':''?>"><span>Exceções manuais</span><strong><?=number_format((int)($stats['manual_exceptions']??0),0,',','.')?></strong><small>precisam de decisão humana</small></article>
        <article><span>Execuções 24h</span><strong><?=number_format((int)($stats['runs_24h']??0),0,',','.')?></strong><small><?=number_format((int)($stats['failed_runs_24h']??0),0,',','.')?> tentativa(s) com erro</small></article>
      </div>

      <div class="automation-grid">
        <section class="panel span-2">
          <div class="panel-head"><div><span class="eyebrow">Fluxo atual</span><h2>O que está acontecendo agora</h2></div><span class="soft-tag"><?=number_format((int)($stats['pending']??0)+(int)($stats['processing']??0)+(int)($stats['retry']??0),0,',','.')?> ativa(s)</span></div>
          <div class="automation-flow">
            <div><b>1</b><span><strong>Aguardando</strong><small><?=number_format((int)($stats['pending']??0),0,',','.')?> pronta(s) para o Worker</small></span></div>
            <div><b>2</b><span><strong>Processando</strong><small><?=number_format((int)($stats['processing']??0),0,',','.')?> em execução</small></span></div>
            <div><b>3</b><span><strong>Retry</strong><small><?=number_format((int)($stats['retry']??0),0,',','.')?> aguardando nova janela</small></span></div>
            <div><b>4</b><span><strong>Concluídas</strong><small><?=number_format((int)($stats['done_24h']??0),0,',','.')?> nas últimas 24h</small></span></div>
            <div><b>5</b><span><strong>Exceções</strong><small><?=number_format((int)($stats['manual_exceptions']??0),0,',','.')?> aguardando revisão</small></span></div>
          </div>
        </section>

        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">Saúde</span><h2>Motivos que estão travando</h2></div></div>
          <div class="automation-issue-list">
            <div><span>Timeout / rede</span><strong><?=number_format((int)($issues['timeout']??0),0,',','.')?></strong></div>
            <div><span>Quota / 429</span><strong><?=number_format((int)($issues['quota']??0),0,',','.')?></strong></div>
            <div><span>Metadados</span><strong><?=number_format((int)($issues['metadata']??0),0,',','.')?></strong></div>
            <div><span>Model Router</span><strong><?=number_format((int)($issues['router']??0),0,',','.')?></strong></div>
            <div><span>Outros</span><strong><?=number_format((int)($issues['other']??0),0,',','.')?></strong></div>
          </div>
          <div class="inline-note">Retries transitórios continuam automáticos. Colisões semânticas esgotadas e falhas definitivas sobem para exceção manual em vez de consumir tentativas indefinidamente.</div>
        </section>
      </div>

      <section class="panel">
        <div class="panel-head"><div><span class="eyebrow">Resultados por módulo</span><h2>Quem está produzindo, aguardando ou falhando</h2></div><span class="soft-tag"><?=count($breakdown)?> tipos</span></div>
        <div class="table-wrap"><table class="data-table automation-breakdown"><thead><tr><th>Módulo</th><th>Concluídas 24h</th><th>Aguardando</th><th>Processando</th><th>Retry</th><th>Falhas</th><th>Histórico concluído</th></tr></thead><tbody>
        <?php foreach($breakdown as $b):?>
          <tr>
            <td><strong><?=adm_e((string)$b['label'])?></strong><small><?=adm_e((string)$b['type'])?></small></td>
            <td><strong><?=number_format((int)$b['done_24h'],0,',','.')?></strong></td>
            <td><?=number_format((int)$b['pending'],0,',','.')?></td>
            <td><?=number_format((int)$b['processing'],0,',','.')?></td>
            <td><span class="<?=((int)$b['retry']>0)?'automation-number-warn':''?>"><?=number_format((int)$b['retry'],0,',','.')?></span></td>
            <td><span class="<?=((int)$b['failed']>0)?'automation-number-danger':''?>"><?=number_format((int)$b['failed'],0,',','.')?></span></td>
            <td><?=number_format((int)$b['done'],0,',','.')?></td>
          </tr>
        <?php endforeach;?></tbody></table></div>
      </section>

      <div class="automation-grid">
        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">Próximas tarefas</span><h2>O que o Worker fará em seguida</h2></div></div>
          <div class="automation-list">
          <?php foreach($next as $j):
            $subject=function_exists('adm_automation_job_subject')?adm_automation_job_subject($j):'';
            $status=(string)$j['status'];
          ?>
            <div>
              <span class="pill <?=$status==='processing'?'on':'pending'?>"><?=adm_e($status)?></span>
              <div><strong><?=adm_e(adm_autopilot_job_type_label((string)$j['type']))?></strong><?php if($subject!==''):?><small><?=adm_e($subject)?></small><?php endif;?><small>#<?=(int)$j['id']?> · <?=adm_e((string)$j['run_after'])?></small></div>
            </div>
          <?php endforeach;?>
          <?php if(!$next):?><div class="empty-compact"><strong>Fila operacional vazia</strong><small>Nenhuma tarefa pendente, retry ou processing.</small></div><?php endif;?>
          </div>
        </section>

        <section class="panel span-2">
          <div class="panel-head"><div><span class="eyebrow">Últimos resultados</span><h2>O que terminou recentemente</h2></div><a class="mini-link" href="<?=adm_e(adm_url('runs'))?>">Abrir todas as execuções →</a></div>
          <div class="automation-results">
          <?php foreach($recent as $r):
            $ok=(string)$r['status']==='done';
            $duration='';
            if(!empty($r['finished_at'])&&!empty($r['started_at'])){
              $a=strtotime((string)$r['started_at']);$b=strtotime((string)$r['finished_at']);
              if($a!==false&&$b!==false){$d=max(0,$b-$a);$duration=$d>=60?floor($d/60).'m '.($d%60).'s':$d.'s';}
            }
          ?>
            <div class="automation-result <?=$ok?'success':'error'?>">
              <i></i>
              <div><strong><?=adm_e(adm_autopilot_job_type_label((string)$r['type']))?></strong><p><?=adm_e((string)($r['message']?:($ok?'Concluída.':'Execução com erro.')))?></p><small>Job #<?=(int)$r['job_id']?> · <?=adm_e((string)$r['finished_at'])?><?=$duration!==''?' · '.$duration:''?></small></div>
              <span><?=$ok?'OK':'ERRO'?></span>
            </div>
          <?php endforeach;?>
          <?php if(!$recent):?><div class="empty-compact"><strong>Ainda sem execuções recentes</strong><small>O histórico aparecerá aqui conforme o Worker processar a fila.</small></div><?php endif;?>
          </div>
        </section>
      </div>

      <?php if($manual):?>
      <section class="panel automation-manual-panel">
        <div class="panel-head"><div><span class="eyebrow">Exceções manuais</span><h2>Itens que realmente precisam de você</h2></div><a class="mini-link" href="<?=adm_e(adm_url('autopilot'))?>">Abrir no Autopilot →</a></div>
        <div class="automation-manual-grid">
          <?php foreach($manual as $x):?>
          <article><span class="pill off"><?=adm_e((string)$x['status'])?></span><strong><?=adm_e((string)($x['page_title']?:$x['segment_name']?:$x['job_type']))?></strong><small><?=adm_e((string)$x['reason'])?></small><p><?=adm_e(mb_substr((string)$x['last_error'],0,240))?></p></article>
          <?php endforeach;?>
        </div>
      </section>
      <?php endif;?>

      <section class="panel automation-technical-panel">
        <div class="panel-head"><div><span class="eyebrow">Diagnóstico técnico</span><h2>Fila completa</h2></div><div class="form-actions"><form method="post" onsubmit="return confirm('Recuperar somente jobs sociais travados e priorizar retries? Itens concluídos serão preservados.')"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="recover_social_queue"><button class="btn primary">Recuperar fila social</button></form><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="queue_health_job"><button class="btn ghost">Criar tarefa de teste</button></form></div></div>
        <p class="muted">Use esta tabela para diagnóstico fino. “Tentar agora” deve ser usado somente após revisar o motivo da falha; a ação não duplica a tarefa.</p>
        <div class="table-wrap"><table class="data-table"><thead><tr><th>ID</th><th>Tipo</th><th>Status</th><th>Progresso</th><th>Tentativas</th><th>Próxima execução</th><th>Último erro</th><th>Ação</th></tr></thead><tbody>
        <?php foreach($rows as $r):
          $err=trim((string)($r['last_error']??''));
          $lockAge=$r['lock_age_minutes']!==null?(int)$r['lock_age_minutes']:null;
          $stale=(string)$r['status']==='processing' && $lockAge!==null && $lockAge>=10;
        ?>
          <tr>
            <td>#<?=$r['id']?></td>
            <td><strong><?=adm_e(adm_autopilot_job_type_label((string)$r['type']))?></strong><small><?=adm_e((string)$r['type'])?></small></td>
            <td><span class="pill <?=in_array($r['status'],['done'],true)?'on':(in_array($r['status'],['failed'],true)?'off':'pending')?>"><?=adm_e($r['status'])?></span></td>
            <td class="job-progress-cell">
              <?php $jp=(int)($r['progress_percent']??($r['status']==='done'?100:0));$js=trim((string)($r['progress_stage']??''));if($js==='')$js=ucfirst((string)$r['status']); ?>
              <div class="job-progress-top"><strong><?=adm_e($js)?></strong><b><?=$jp?>%</b></div>
              <div class="operation-track"><i style="width:<?=max(0,min(100,$jp))?>%"></i></div>
            </td>
            <td><?=$r['attempts']?> / <?=$r['max_attempts']?></td>
            <td><?=adm_e((string)$r['run_after'])?></td>
            <td><?php if($err):?><details><summary>Ver erro</summary><small style="display:block;max-width:520px;white-space:normal;word-break:break-word;margin-top:6px"><?=adm_e($err)?></small></details><?php else:?><span class="muted">—</span><?php endif;?></td>
            <td><?php if(in_array((string)$r['status'],['pending','retry','failed'],true)):?><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="run_job_now"><input type="hidden" name="job_id" value="<?=$r['id']?>"><button class="btn ghost">Executar agora</button></form><?php elseif($stale):?><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="recover_stale_job"><input type="hidden" name="job_id" value="<?=$r['id']?>"><button class="btn ghost">Recuperar</button></form><?php else:?><span class="muted">—</span><?php endif;?></td>
          </tr>
        <?php endforeach;?></tbody></table></div>
      </section>
    </div>
    <?php
}

function adm_view_cron(): void {
    $configured=trim((string)adm_setting('cron_token',''))!=='';
    $watchdog=(bool)adm_setting('worker_watchdog_enabled',true);
    $cronStatus=(string)adm_setting('worker_watchdog_cron_install_status','pending');
    $cronInterval=max(2,min(30,(int)adm_setting('worker_cron_expected_interval_minutes',5)));
    $staleAfter=max(5,min(60,(int)adm_setting('worker_watchdog_stale_after_minutes',8)));
    ?><section class="panel"><div class="panel-head"><div><span class="eyebrow">Cron · Auto-Recovery</span><h2>Worker central com Watchdog</h2></div><span class="pill <?=$watchdog?'on':'off'?>"><?=$watchdog?'AUTOMÁTICO':'OFF'?></span></div>
    <p class="muted">A Cotativa tenta manter o Cron nativo do host em <strong>cada <?=$cronInterval?> min</strong>. Se o host bloquear a instalação automática ou um ciclo deixar de rodar, o Watchdog detecta o atraso após <strong><?=$staleAfter?> min</strong> e acorda o Worker completo por uma rota protegida pelo próprio servidor.</p>
    <div class="health-list">
      <div><span>Watchdog</span><b class="pill <?=$watchdog?'on':'off'?>"><?=$watchdog?'ATIVO':'OFF'?></b></div>
      <div><span>Cron nativo</span><b class="pill <?=$cronStatus==='installed'?'on':'pending'?>"><?=adm_e(strtoupper($cronStatus))?></b></div>
      <div><span>Intervalo esperado</span><b><?=$cronInterval?> min</b></div>
      <div><span>Auto-recuperação</span><b>stale &gt; <?=$staleAfter?> min</b></div>
    </div>
    <div class="inline-note"><strong>Sem terminal:</strong> a instalação do Cron é tentada automaticamente. Se a HostGator não permitir <code>crontab</code> via PHP, o probe do site/Admin continua funcionando como camada de recuperação. <strong>Token HTTP:</strong> <?=$configured?'configurado e oculto':'não configurado'?>.</div>
    </section><?php
}

function adm_view_settings(): void { ?><form method="post" class="panel"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="save_settings"><div class="panel-head"><div><span class="eyebrow">Sistema</span><h2>Configurações gerais</h2></div></div><div class="field-grid"><label><span>Nome do site</span><input name="site_name" value="<?=adm_e((string)adm_setting('site_name','Cotativa'))?>"></label><label><span>URL principal</span><input name="site_url" value="<?=adm_e((string)adm_setting('site_url','https://cotativa.com'))?>"></label><label><span>WhatsApp</span><input name="phone_e164" value="<?=adm_e((string)adm_setting('phone_e164','5511966444363'))?>"></label><label><span>E-mail</span><input name="site_email" value="<?=adm_e((string)adm_setting('site_email','contato@cotativa.com'))?>"></label><label><span>Limite global de IA/dia</span><input type="number" min="1" max="5000" name="gemini_daily_limit" value="<?=adm_e((string)adm_setting('gemini_daily_limit',20))?>"></label><label><span>Fonte de conteúdo</span><select name="content_source"><option value="database" <?=adm_setting('content_source','database')==='database'?'selected':''?>>Banco de dados</option><option value="files" <?=adm_setting('content_source','database')==='files'?'selected':''?>>Arquivos originais</option></select></label></div><button class="btn primary">Salvar configurações</button></form><?php }

function adm_view_placeholder(string $page): void { ?><section class="panel placeholder"><div class="placeholder-icon">◇</div><span class="eyebrow">Módulo preparado</span><h2><?=adm_e(adm_page_title($page))?></h2><p>A fundação deste módulo já está prevista no banco e na navegação. Ele será ativado nas próximas etapas sem refazer a estrutura do painel.</p></section><?php }


function adm_view_editorial_engine(): void {
    $st=adm_editorial_stats();
    $calls=adm_ai_daily_calls();
    $limit=(int)adm_setting('gemini_daily_limit',20);
    $auto=(bool)adm_setting('editorial_auto_enabled',false);
    $autoPublish=(bool)adm_setting('editorial_auto_publish_enabled',false);
    $publishBatch=(int)adm_setting('editorial_auto_publish_batch',5);
    $threshold=(int)adm_setting('editorial_similarity_threshold',42);
    $target=(int)adm_setting('editorial_queue_target',10);
    $dbSource=(string)adm_setting('content_source','database')==='database';
    $q=(int)adm_db()->query("SELECT COUNT(*) FROM jobs WHERE type IN ('gemini_category_dna','gemini_editorial_segment') AND status IN ('pending','retry','processing')")->fetchColumn();
    ?>
    <div class="metric-grid">
      <?=adm_metric('DNA de categorias',$st['dnaReady'].' / '.$st['dnaTotal'],'Base estratégica compartilhada',$st['dnaReady']===$st['dnaTotal']?'good':'warn')?>
      <?=adm_metric('Páginas publicadas',(string)$st['applied'],'Aplicadas pelo Motor Editorial',$st['applied']?'good':'neutral')?>
      <?=adm_metric('Exceções',(string)$st['needsReview'],'Somente o que falhou nas travas',$st['needsReview']?'warn':'good')?>
      <?=adm_metric('Segmentos restantes',(string)$st['remaining'],'Até completar a primeira rodada',$st['remaining']?'warn':'good')?>
      <?=adm_metric('Gemini hoje',$calls.' / '.$limit,$q.' tarefas editoriais na fila',$calls>=$limit?'warn':'good')?>
    </div>
    <div class="dash-grid">
      <section class="panel span-2"><div class="panel-head"><div><span class="eyebrow">Motor Editorial Autônomo</span><h2>Gerar, validar, publicar e manter rollback.</h2></div><span class="pill <?=($auto&&$autoPublish)?'on':'pending'?>"><?=($auto&&$autoPublish)?'Pipeline automático':'Pipeline parcial'?></span></div>
        <div class="editorial-flow"><div><b>1</b><strong>Reconhecer</strong><span>O DNA da categoria e os dados do segmento orientam o problema real, o momento de busca e a prioridade comercial.</span></div><div><b>2</b><strong>Gerar</strong><span>O Gemini cria hero, desafio, oportunidade, estratégia, plano por etapas, FAQ, title, description e CTA específicos.</span></div><div><b>3</b><strong>Validar</strong><span>O sistema checa campos obrigatórios, blocos completos, artefatos técnicos, duplicidade interna e similaridade antes de liberar a página.</span></div><div><b>4</b><strong>Publicar</strong><span>Se passar nas travas, cria snapshot, aplica no banco e coloca a página online. Se falhar, envia somente a exceção para revisão.</span></div></div>
      </section>
      <form method="post" class="panel"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="save_editorial_settings"><div class="panel-head"><div><span class="eyebrow">Automação</span><h2>Ritmo do motor</h2></div></div>
        <label class="toggle-row"><span>Gerar automaticamente via cron</span><input type="checkbox" name="editorial_auto_enabled" value="1" <?=$auto?'checked':''?>></label>
        <label class="toggle-row"><span>Publicar automaticamente após validação</span><input type="checkbox" name="editorial_auto_publish_enabled" value="1" <?=$autoPublish?'checked':''?>></label>
        <label><span>Publicações por ciclo</span><input type="number" min="1" max="20" name="editorial_auto_publish_batch" value="<?=$publishBatch?>"></label>
        <label><span>Backlog editorial desejado</span><input type="number" min="2" max="30" name="editorial_queue_target" value="<?=$target?>"></label>
        <label><span>Limite de similaridade (%)</span><input type="number" min="5" max="95" name="editorial_similarity_threshold" value="<?=$threshold?>"></label>
        <p class="muted">A publicação automática só funciona com a Fonte de conteúdo em Banco de dados. Cada aplicação cria snapshot para rollback. O limite diário do Gemini continua em Configurações.</p>
        <?php if(!$dbSource):?><div class="flash error">Fonte de conteúdo atual: Arquivos originais. Troque para Banco de dados antes de ativar a publicação automática.</div><?php endif;?>
        <button class="btn primary">Salvar automação</button>
      </form>
      <section class="panel"><div class="panel-head"><div><span class="eyebrow">Operação</span><h2>Primeira rodada automática</h2></div></div>
        <p class="muted">Com os dois controles ativados, o cron mantém a fila abastecida. Cada nova proposta passa pela validação e, estando apta, é publicada sem clique humano.</p>
        <div class="form-actions"><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="queue_editorial_priority"><input type="hidden" name="limit" value="20"><button class="btn ghost" <?=$st['dnaReady']<$st['dnaTotal']?'disabled':''?>>Abastecer fila agora</button></form><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="run_editorial_auto_publish"><button class="btn primary" <?=(!$autoPublish||!$dbSource)?'disabled':''?>>Processar pendentes agora</button></form></div>
        <?php if($st['dnaReady']<$st['dnaTotal']):?><p class="muted">A geração de segmentos é liberada quando o DNA das categorias estiver pronto.</p><?php endif;?>
      </section>
    </div>
    <section class="panel"><div class="panel-head"><div><span class="eyebrow">Governança automática</span><h2>Publicação sem gargalo e com trava de segurança.</h2></div><a class="btn ghost" href="<?=adm_e(adm_url('editorial-drafts'))?>">Ver controle editorial</a></div><div class="check-grid"><div><b>✓</b><span><strong>Fluxo normal: 100% automático</strong><small>Prioriza, gera, valida, mede similaridade, cria snapshot e publica no site sem aprovação humana.</small></span></div><div><b>!</b><span><strong>Somente exceções param</strong><small>Similaridade alta, campos ausentes, blocos incompletos ou artefatos técnicos ficam em “Revisar” e não entram no site.</small></span></div></div></section>
    <?php
}

function adm_view_category_dna(): void {
    $rows=adm_db()->query("SELECT x.category_slug,x.category_name,d.status,d.model,d.profile_json,d.generated_at FROM (SELECT category_slug,MAX(category) category_name FROM segments GROUP BY category_slug) x LEFT JOIN editorial_category_dna d ON d.category_slug=x.category_slug ORDER BY x.category_name")->fetchAll();
    ?><section class="panel"><div class="panel-head"><div><span class="eyebrow">Base estratégica</span><h2>DNA das categorias</h2></div><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="queue_category_dna_all"><button class="btn primary">Gerar / completar DNA</button></form></div><p class="muted">Cada DNA mapeia objetivos do empresário, dores, intenções de busca, objeções, canais, prioridades e ângulos editoriais da categoria. A categoria funciona como guarda-chuva; os segmentos usam a base sem copiar o mesmo texto. DNAs incompletos ficam bloqueados para uso editorial até serem regenerados.</p><div class="dna-grid"><?php foreach($rows as $r):$p=json_decode((string)($r['profile_json']??'{}'),true)?:[];$q=$p?adm_editorial_category_dna_quality($p):['valid'=>false,'score'=>0,'failed'=>[]];$ready=(($r['status']??'')==='ready'&&$q['valid']);?><article class="dna-card"><div class="ai-review-head"><div><strong><?=adm_e($r['category_name'])?></strong><small><?=adm_e($r['category_slug'])?><?php if(!empty($p['schema_version'])):?> · DNA <?=adm_e((string)$p['schema_version'])?><?php endif;?><?php if($p):?> · Qualidade <?=$q['score']?>%<?php endif;?></small></div><span class="pill <?=$ready?'on':($p?'off':'pending')?>"><?=$ready?'Pronto':($p?'Revisar':'Pendente')?></span></div><?php if($p&&!$q['valid']):?><div class="flash error">DNA incompleto ou inconsistente. Não será usado para gerar páginas até ser regenerado. Revisar: <strong><?=adm_e(implode(', ',$q['failed']))?></strong>.</div><?php endif;?><?php if($p):?><p><?=adm_e((string)($p['category_summary']??''))?></p>
        <div class="mini-list"><b>Objetivos do empresário</b><?php foreach(array_slice($p['business_goals']??$p['customer_mindset']??[],0,4) as $x):?><span>• <?=adm_e((string)$x)?></span><?php endforeach;?></div>
        <div class="mini-list"><b>Dores-base</b><?php foreach(array_slice($p['common_pains']??[],0,4) as $x):?><span>• <?=adm_e((string)$x)?></span><?php endforeach;?></div>
        <?php if(!empty($p['search_intents'])):?><div class="mini-list"><b>Momentos de busca/contratação</b><?php foreach(array_slice($p['search_intents'],0,4) as $x):$txt=is_array($x)?trim((string)($x['intent']??'').(!empty($x['moment'])?' · '.(string)$x['moment']:'')):(string)$x;?><span>• <?=adm_e($txt)?></span><?php endforeach;?></div><?php endif;?>
        <div class="mini-list"><b>Ângulos editoriais</b><?php foreach(array_slice($p['editorial_angles']??[],0,4) as $x):?><span>• <?=adm_e((string)$x)?></span><?php endforeach;?></div>
        <details class="editorial-details"><summary>Ver DNA estratégico completo</summary><div class="editorial-detail-grid">
          <div><b>Escopo da categoria</b><?php foreach(($p['category_scope']??[]) as $x):?><p><strong><?=adm_e((string)($x['cluster']??''))?></strong><?php if(!empty($x['typical_needs'])):?><br><?=adm_e(implode(' · ',array_map('strval',(array)$x['typical_needs'])))?><?php endif;?></p><?php endforeach;?><b>Falhas digitais</b><ul><?php foreach(($p['digital_failures']??[]) as $x):?><li><?=adm_e((string)$x)?></li><?php endforeach;?></ul></div>
          <div><b>Impactos no negócio</b><ul><?php foreach(($p['business_impacts']??[]) as $x):?><li><?=adm_e((string)$x)?></li><?php endforeach;?></ul><b>Objeções do cliente final</b><ul><?php foreach(($p['buyer_objections']??[]) as $x):?><li><?=adm_e((string)$x)?></li><?php endforeach;?></ul></div>
          <div><b>Canais prioritários</b><?php foreach(($p['priority_channels']??[]) as $x):?><p><strong><?=adm_e((string)(is_array($x)?($x['channel']??''):$x))?></strong><?php if(is_array($x)&&!empty($x['role'])):?><br><?=adm_e((string)$x['role'])?><?php endif;?></p><?php endforeach;?><b>Soluções prioritárias</b><?php foreach(($p['solution_priorities']??[]) as $x):?><p><strong><?=adm_e((string)(is_array($x)?($x['solution']??''):$x))?></strong><?php if(is_array($x)&&!empty($x['business_problem'])):?><br><?=adm_e((string)$x['business_problem'])?><?php endif;?></p><?php endforeach;?></div>
          <div><b>Como variar os segmentos</b><ul><?php foreach(($p['variation_dimensions']??[]) as $x):?><li><?=adm_e((string)$x)?></li><?php endforeach;?></ul><b>Evitar afirmar sem evidência</b><ul><?php foreach(($p['unsafe_assumptions']??[]) as $x):?><li><?=adm_e((string)$x)?></li><?php endforeach;?></ul></div>
        </div></details>
        <?php else:?><p class="muted">Aguardando geração pelo Gemini.</p><?php endif;?><form method="post" class="dna-action"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="queue_category_dna_one"><input type="hidden" name="category_slug" value="<?=adm_e($r['category_slug'])?>"><button class="btn ghost"><?=$p?'Regenerar':'Gerar agora'?></button></form></article><?php endforeach;?></div></section><?php
}

function adm_view_editorial_drafts(): void {
    $dbSource=(string)adm_setting('content_source','database')==='database';
    $rows=adm_db()->query("SELECT d.*,s.name segment_name,s.slug,p.route FROM editorial_drafts d JOIN segments s ON s.id=d.segment_id LEFT JOIN pages p ON p.id=d.page_id ORDER BY FIELD(d.status,'needs_review','similarity_review','pending','approved','applied','rejected'),d.id DESC LIMIT 80")->fetchAll();
    ?><section class="panel"><div class="panel-head"><div><span class="eyebrow">Controle editorial</span><h2>Publicações e exceções</h2></div><span class="soft-tag"><?=count($rows)?> registros exibidos</span></div><p class="muted">No fluxo automático, propostas válidas são publicadas pelo cron com snapshot. Esta tela passa a servir principalmente para histórico, rollback e exceções que não passaram nas travas.</p><?php if(!$dbSource):?><div class="flash error"><strong>Publicação editorial bloqueada.</strong> Em Configurações, altere “Fonte de conteúdo” para Banco de dados antes de usar “Aplicar ao site”.</div><?php endif;?><?php if(!$rows):?><div class="empty-chart"><strong>Nenhuma proposta gerada ainda</strong><p>Gere o DNA das categorias e coloque os segmentos prioritários na fila do Motor Editorial.</p></div><?php endif;?><?php foreach($rows as $r):$cur=json_decode((string)$r['current_json'],true)?:[];$p=json_decode((string)$r['proposed_json'],true)?:[];$notes=json_decode((string)($r['notes_json']??'{}'),true)?:[];$validation=is_array($notes['auto_validation']??null)?$notes['auto_validation']:[];$risk=in_array($r['status'],['similarity_review','needs_review'],true);$statusLabel=match((string)$r['status']){'applied'=>'publicado','needs_review'=>'revisar','similarity_review'=>'similaridade alta','approved'=>'aprovado','pending'=>'pendente','rejected'=>'rejeitado',default=>(string)$r['status']};?><article class="editorial-review"><div class="ai-review-head"><div><strong><?=adm_e($r['segment_name'])?></strong><small><?=adm_e((string)($r['route']?:('/segmentos/'.$r['slug'].'/')))?> · <?=adm_e((string)$r['editorial_angle'])?></small></div><div class="review-badges"><span class="pill <?=$risk?'off':(in_array($r['status'],['approved','applied'],true)?'on':'pending')?>"><?=adm_e($statusLabel)?></span><span class="soft-tag">Similaridade <?=number_format((float)$r['similarity_score'],1,',','.')?>%</span></div></div><?php if($r['status']==='similarity_review'):?><div class="flash error">Similaridade acima do limite. Mais próximo de <strong><?=adm_e((string)($r['closest_segment_slug']?:'outro segmento'))?></strong>. A publicação automática bloqueou esta proposta.</div><?php elseif($r['status']==='needs_review'):?><div class="flash error"><strong>Validação automática bloqueou a publicação.</strong><?php if(!empty($validation['errors'])):?><ul><?php foreach($validation['errors'] as $err):?><li><?=adm_e((string)$err)?></li><?php endforeach;?></ul><?php endif;?></div><?php endif;?><div class="compare-grid"><div><span class="eyebrow">Atual</span><b>Hero</b><p><?=adm_e((string)($cur['hero_subtitle']??''))?></p><b>Desafio</b><p><?=adm_e((string)($cur['challenge_copy']??''))?></p><b>Estratégia</b><p><?=adm_e((string)($cur['strategy_copy']??''))?></p></div><div><span class="eyebrow">Proposta Gemini</span><b>Hero</b><p><?=adm_e((string)($p['hero_subtitle']??''))?></p><b>Desafio</b><p><?=adm_e((string)($p['challenge_copy']??''))?></p><b>Estratégia</b><p><?=adm_e((string)($p['strategy_copy']??''))?></p></div></div><details class="editorial-details"><summary>Ver diagnóstico, plano por etapas, FAQ e SEO</summary><div class="editorial-detail-grid"><div><b>Diagnóstico</b><p><?=adm_e((string)($p['diagnosis']??''))?></p><b>Dores reconhecidas</b><ul><?php foreach(($p['recognized_pains']??[]) as $x):?><li><?=adm_e((string)$x)?></li><?php endforeach;?></ul></div><div><b>Title sugerido</b><p><?=adm_e((string)($p['title']??''))?></p><b>Description sugerida</b><p><?=adm_e((string)($p['description']??''))?></p><b>CTA</b><p><?=adm_e((string)($p['cta_line']??''))?></p></div><div><b>Plano por etapas</b><?php foreach(($p['phased_plan']??[]) as $ph):?><p><strong><?=adm_e((string)($ph['title']??$ph['phase']??''))?></strong><br><?=adm_e((string)($ph['goal']??''))?></p><?php endforeach;?></div><div><b>FAQ sugerido</b><?php foreach(($p['faq']??[]) as $faq):?><p><strong><?=adm_e((string)($faq['question']??''))?></strong><br><?=adm_e((string)($faq['answer']??''))?></p><?php endforeach;?></div></div></details><div class="form-actions"><?php if(in_array($r['status'],['pending','similarity_review','needs_review'],true)):?><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="review_editorial_draft"><input type="hidden" name="id" value="<?=$r['id']?>"><input type="hidden" name="decision" value="approved"><button class="btn primary" <?=$risk?'disabled':''?>>Aprovar proposta</button></form><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="regenerate_editorial_draft"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="btn ghost">Regenerar</button></form><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="review_editorial_draft"><input type="hidden" name="id" value="<?=$r['id']?>"><input type="hidden" name="decision" value="rejected"><button class="btn ghost">Rejeitar</button></form><?php endif;?><?php if($r['status']==='approved'):?><a class="btn ghost" href="/admin/editorial-preview.php?id=<?=(int)$r['id']?>" target="_blank" rel="noopener">Visualizar nova página</a><form method="post" onsubmit="return confirm('Aplicar esta proposta ao site público? Um snapshot de segurança será criado para permitir reversão.')"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="apply_editorial_draft"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="btn primary" <?=$dbSource?'':'disabled'?>>Aplicar ao site</button></form><?php elseif($r['status']==='applied'):?><a class="btn primary" href="<?=adm_e((string)($r['route']?:('/segmentos/'.$r['slug'].'/')))?>" target="_blank" rel="noopener">Abrir página publicada</a><a class="btn ghost" href="/admin/editorial-preview.php?id=<?=(int)$r['id']?>" target="_blank" rel="noopener">Ver preview</a><form method="post" onsubmit="return confirm('Reverter esta aplicação e restaurar o conteúdo anterior?')"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="rollback_editorial_draft"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="btn ghost">Reverter aplicação</button></form><?php endif;?></div><p class="muted"><?php if($r['status']==='approved'):?>A proposta passou pela validação e aguarda aplicação. Com a publicação automática ativa, o cron tentará novamente no próximo ciclo.<?php elseif($r['status']==='applied'):?>Conteúdo publicado pelo Motor Editorial com snapshot de segurança. A reversão continua disponível.<?php elseif($risk):?>Esta é uma exceção. O fluxo automático não publica enquanto a trava permanecer.<?php else:?>Registro do Motor Editorial.<?php endif;?></p></article><?php endforeach;?></section><?php
}
