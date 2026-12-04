<?php

declare(strict_types=1);

require dirname(__DIR__) . '/admin/app/core.php';
if (!adm_installed()) { http_response_code(503); exit("Cotativa Admin não instalado.\n"); }
require dirname(__DIR__) . '/admin/app/migrations.php'; adm_run_migrations();
require dirname(__DIR__) . '/admin/app/operations.php';
require dirname(__DIR__) . '/admin/app/worker_watchdog.php';
require dirname(__DIR__) . '/admin/app/deploy_center.php';
require dirname(__DIR__) . '/admin/app/site_intelligence.php';
require dirname(__DIR__) . '/admin/app/gemini.php';
require dirname(__DIR__) . '/admin/app/prospector.php';
require dirname(__DIR__) . '/app/site_intelligence_offer.php';
require dirname(__DIR__) . '/app/site_intelligence_public.php';
require dirname(__DIR__) . '/admin/app/search_console.php';
require dirname(__DIR__) . '/admin/app/google_business.php';
require dirname(__DIR__) . '/admin/app/social_media.php';
require dirname(__DIR__) . '/admin/app/social_media_library.php';
require dirname(__DIR__) . '/admin/app/social_youtube.php';
require dirname(__DIR__) . '/admin/app/radar.php';
require dirname(__DIR__) . '/admin/app/radar_editorial.php';
require dirname(__DIR__) . '/admin/app/radar_social.php';
require dirname(__DIR__) . '/admin/app/radar_images.php';
require dirname(__DIR__) . '/admin/app/radar_video.php';
require dirname(__DIR__) . '/admin/app/social_image_autopilot.php';
require dirname(__DIR__) . '/admin/app/sitemap.php';
require dirname(__DIR__) . '/admin/app/geo.php';
require dirname(__DIR__) . '/admin/app/seo_engine.php';
require dirname(__DIR__) . '/admin/app/editorial_engine.php';
require dirname(__DIR__) . '/admin/app/autopilot.php';
require dirname(__DIR__) . '/admin/app/seo_infrastructure.php';
require dirname(__DIR__) . '/admin/app/indexation_intelligence.php';
require dirname(__DIR__) . '/admin/app/dot_dispatcher.php';
require dirname(__DIR__) . '/admin/app/finance_lab.php';
require dirname(__DIR__) . '/admin/app/finance_communications.php';
require dirname(__DIR__) . '/admin/app/pavibem_diarias.php';
require dirname(__DIR__) . '/admin/app/pavibem_calendar.php';
require dirname(__DIR__) . '/admin/app/pavibem_imports.php';
require dirname(__DIR__) . '/admin/app/pavibem_duplicates.php';
require dirname(__DIR__) . '/admin/app/pavibem_automerge.php';
require dirname(__DIR__) . '/admin/app/pavibem_review_assist.php';
require dirname(__DIR__) . '/admin/app/pavibem_group_review.php';
require dirname(__DIR__) . '/admin/app/pavibem_oneclick.php';
require dirname(__DIR__) . '/admin/app/pavibem_recovery.php';
require dirname(__DIR__) . '/admin/app/pavibem_batch.php';

$isCli = PHP_SAPI === 'cli';
$workerLane='central';
$laneExplicit=false;
if($isCli){
    foreach(($argv??[]) as $arg){
        if(preg_match('/^--lane=(central|social|media)$/',(string)$arg,$m)){
            $workerLane=(string)$m[1];
            $laneExplicit=true;
            break;
        }
    }
}else{
    $token=(string)($_GET['token']??''); $expected=(string)adm_setting('cron_token','');
    if(!$token || !$expected || !hash_equals($expected,$token)){http_response_code(403);exit('Forbidden');}
    $requestedLane=trim((string)($_GET['lane']??''));
    if(in_array($requestedLane,['central','social','media'],true)){
        $workerLane=$requestedLane;
        $laneExplicit=true;
    }
}
$fastWake=!$isCli && (string)($_GET['fast']??'')==='1';
$fastJobId=$fastWake?max(0,(int)($_GET['job_id']??0)):0;
$pdo=adm_db();
if(!$laneExplicit && $fastJobId>0 && function_exists('adm_operation_job_lane')){
    $workerLane=adm_operation_job_lane($fastJobId);
}

// v4.10.51: cada classe de carga possui seu próprio lock. Render de mídia nunca
// bloqueia publicação social, e publicação nunca bloqueia manutenção/SEO.
$workerLockName='cotativa_worker_'.$workerLane.'_v2';
$workerLockHeld=false;
try{
  $workerLockHeld=(int)$pdo->query("SELECT GET_LOCK(".$pdo->quote($workerLockName).",0)")->fetchColumn()===1;
}catch(Throwable){}
if(!$workerLockHeld){
  http_response_code(200);
  echo "Cotativa Cron BUSY - outro Worker já está ativo\n";
  exit;
}
// Autorização interna somente depois do token do cron e lock válidos.
if($workerLane==='central' && !defined('COTATIVA_PAVIBEM_WORKER_AUTH'))
    define('COTATIVA_PAVIBEM_WORKER_AUTH',true);
register_shutdown_function(static function() use ($pdo,$workerLockName,&$workerLockHeld): void {
  if(!$workerLockHeld) return;
  try{$pdo->query("SELECT RELEASE_LOCK(".$pdo->quote($workerLockName).")");}catch(Throwable){}
  $workerLockHeld=false;
});

$started=adm_now();
$workerLabel=($fastWake?'Worker rápido ':'Worker ').$workerLane.' iniciado';
$pdo->prepare("INSERT INTO cron_logs(status,message,jobs_processed,started_at) VALUES('running',?,0,?)")->execute([$workerLabel,$started]);
$cronId=(int)$pdo->lastInsertId();
$processed=0;
try{
  adm_set_setting('worker_lane_'.$workerLane.'_last_status','running');
  adm_set_setting('worker_lane_'.$workerLane.'_last_start_epoch',time(),'int');
  adm_set_setting('worker_lane_'.$workerLane.'_last_start_at',adm_now());
  if($workerLane==='central'){
    adm_set_setting('worker_watchdog_last_status','running');
    adm_set_setting('worker_watchdog_last_start_epoch',time(),'int');
  }
}catch(Throwable){}

$activeQueueCount=0;
$backpressureLimit=max(20,min(500,(int)adm_setting('worker_backpressure_limit',80)));
try{
  $activeQueueCount=(int)$pdo->query("SELECT COUNT(*) FROM jobs WHERE status IN ('pending','retry','processing')")->fetchColumn();
}catch(Throwable){}
$allowQueueGrowth=$activeQueueCount<$backpressureLimit;
if(!$allowQueueGrowth && $workerLane==='central'){
  adm_log('QUEUE_BACKPRESSURE_ACTIVE',['active'=>$activeQueueCount,'limit'=>$backpressureLimit]);
}

// Dedicated local risk-screening lane: runs in BOTH the full central cron
// and fast wakes, even if outbound Autopilot is suspended or disabled.
$mailIntelWorker=['processed'=>0,'reason'=>'not_central'];
if($workerLane==='central' && function_exists('adm_prospector_mail_intel_worker_cycle')){
  try{
    $mailIntelWorker=adm_prospector_mail_intel_worker_cycle();
    if((int)($mailIntelWorker['processed']??0)>0){
      adm_log('PROSPECTOR_MAIL_INTEL_WORKER_BATCH',$mailIntelWorker);
    }
  }catch(Throwable $e){
    adm_log('PROSPECTOR_MAIL_INTEL_WORKER_FATAL',['error'=>$e->getMessage()]);
    adm_set_setting('prospector_mail_intel_run_last_error',mb_substr($e->getMessage(),0,240));
  }
}

try{
  if(!$fastWake && $workerLane==='central'){
  // Site Intelligence: coleta artifacts do SiteOne já concluídos no GitHub Actions.
  try{
    $siteIntelligencePoll=adm_site_intelligence_poll_remote(4);
    if((int)($siteIntelligencePoll['ready']??0)>0 || (int)($siteIntelligencePoll['failed']??0)>0){
      adm_log('SITE_INTELLIGENCE_WORKER_POLL',$siteIntelligencePoll);
    }
  }catch(Throwable $e){
    adm_log('SITE_INTELLIGENCE_WORKER_POLL_ERROR',['error'=>$e->getMessage()]);
  }

  // Prospector Autopilot: caça oportunidades e envia primeiro contato por e-mail com limite diário.
  try{
    if(function_exists('adm_prospector_autopilot_cycle')){
      $prospectorAuto=adm_prospector_autopilot_cycle();
      if(!empty($prospectorAuto['enabled'])){
        adm_log('PROSPECTOR_AUTOPILOT_WORKER_CYCLE',$prospectorAuto);
      }
    }
  }catch(Throwable $e){
    adm_log('PROSPECTOR_AUTOPILOT_WORKER_ERROR',['error'=>$e->getMessage()]);
  }

  // Diagnóstico usa apenas a fila da Peneira e tem seu próprio ciclo.
  try {
    $diagnosis = adm_prospector_diagnosis_cycle();
    if (($diagnosis['done'] ?? 0) + ($diagnosis['retried'] ?? 0) + ($diagnosis['failed'] ?? 0) > 0) {
      adm_log('PROSPECTOR_DIAGNOSIS_WORKER_CYCLE', $diagnosis);
    }
  } catch (Throwable $e) {
    adm_log('PROSPECTOR_DIAGNOSIS_WORKER_ERROR', ['error' => $e->getMessage()]);
  }

  // Prepara abordagens internas em etapas independentes da fila SMTP.
  try {
    $approach = adm_prospector_approach_cycle();
    if (($approach['done'] ?? 0) + ($approach['waiting'] ?? 0) + ($approach['blocked'] ?? 0)
        + ($approach['retried'] ?? 0) + ($approach['failed'] ?? 0) > 0) {
      adm_log('PROSPECTOR_APPROACH_WORKER_CYCLE', $approach);
    }
  } catch (Throwable $e) {
    adm_log('PROSPECTOR_APPROACH_WORKER_ERROR', ['error' => $e->getMessage()]);
  }

  // Carteira de Interessados e rascunhos internos do Cotativa Remarketing.
  try {
    $relationship = adm_prospector_relationship_cycle();
    if (($relationship['interested'] ?? 0) + ($relationship['revoked'] ?? 0) + ($relationship['drafted'] ?? 0)
        + ($relationship['waiting_content'] ?? 0) > 0) {
      adm_log('PROSPECTOR_RELATIONSHIP_WORKER_CYCLE', $relationship);
    }
  } catch (Throwable $e) {
    adm_log('PROSPECTOR_RELATIONSHIP_WORKER_ERROR', ['error' => $e->getMessage()]);
  }

  // Finance Recurring: contratos mensais ativos geram a competência/cobrança do mês sem depender de ação manual.
  try{
    $financeRecurring=finance_lab_auto_generate_recurring(false,'worker');
    if(!empty($financeRecurring['ran']) || !empty($financeRecurring['created']) || !empty($financeRecurring['errors'])){
      adm_log('FINANCE_RECURRING_WORKER_CYCLE',$financeRecurring);
    }
  }catch(Throwable $e){
    adm_log('FINANCE_RECURRING_WORKER_ERROR',['error'=>$e->getMessage()]);
  }

  // A fila de cobrança é preparada pelo Worker. WhatsApp continua assistido;
  // e-mails SMTP aprovados pela régua financeira podem ser enviados automaticamente na janela comercial.
  try{
    $financeComms=finance_comms_auto_prepare();
    if(!empty($financeComms['ran']) || !empty($financeComms['created'])){
      adm_log('FINANCE_COMMS_WORKER_CYCLE',$financeComms);
    }
    if(function_exists('finance_mailer_auto_dispatch')){
      $financeEmail=finance_mailer_auto_dispatch(8);
      if(!empty($financeEmail['ran']) || !empty($financeEmail['sent']) || !empty($financeEmail['failed'])){
        adm_log('FINANCE_EMAIL_WORKER_CYCLE',$financeEmail);
      }
    }
  }catch(Throwable $e){
    adm_log('FINANCE_COMMS_WORKER_ERROR',['error'=>$e->getMessage()]);
  }

  // Sitemap Guardian: fingerprint real → rebuild → status remoto → auto-submit quando necessário.
  try{
    $sitemapRun=adm_sitemap_guardian_run(false,false,'worker');
    if(
      !empty($sitemapRun['rebuilt'])
      || !empty($sitemapRun['submitted'])
      || !empty($sitemapRun['error'])
    ){
      adm_log('SITEMAP_GUARDIAN_CYCLE',$sitemapRun);
    }
  }catch(Throwable $e){
    adm_log('SITEMAP_GUARDIAN_FATAL',['error'=>$e->getMessage()]);
    if(function_exists('adm_autopilot_event')){
      adm_autopilot_event('sitemap_guardian_fatal','error','Sitemap Guardian falhou',$e->getMessage());
    }
  }

  // Google Business Quota Guard: enquanto o acesso básico estiver com quota zero,
  // faz no máximo uma sondagem no intervalo configurado e retoma sozinho quando liberar.
  try{
    $gbpQuota=adm_gbp_quota_maintenance();
    if((int)($gbpQuota['checked']??0)>0 || (int)($gbpQuota['resumed']??0)>0){
      adm_log('GBP_QUOTA_MAINTENANCE',$gbpQuota);
    }
  }catch(Throwable $e){
    adm_log('GBP_QUOTA_MAINTENANCE_ERROR',['error'=>$e->getMessage()]);
  }

  // Social Media Hub: cataloga HostGator e sincroniza pastas Drive no intervalo configurado.
  if((bool)adm_setting('social_media_maintenance_enabled',true)){
    try{
      $sm=adm_social_media_maintenance();
      if((int)($sm['scanned']??0)>0 || (int)($sm['drive']??0)>0) adm_log('SOCIAL_MEDIA_MAINTENANCE',$sm);
    }catch(Throwable $e){
      adm_log('SOCIAL_MEDIA_MAINTENANCE_ERROR',['error'=>$e->getMessage()]);
    }
  }

  // Full Autopilot Sync: antes de gerar algo novo, acelera qualquer publicação
  // já pronta cuja janela Meta esteja liberada. Também recupera peça pronta sem job.
  try{
    $syncWorkspace=function_exists('adm_radar_social_workspace_id')?adm_radar_social_workspace_id():0;
    if($syncWorkspace>0 && function_exists('adm_social_autopilot_sync_promote_due')){
      $syncPromote=adm_social_autopilot_sync_promote_due($syncWorkspace);
      if((int)($syncPromote['promoted']??0)>0){
        adm_log('SOCIAL_AUTOPILOT_SYNC_PROMOTED',$syncPromote);
      }elseif(function_exists('adm_social_autopilot_sync_repair_ready')){
        $syncRepair=adm_social_autopilot_sync_repair_ready($syncWorkspace);
        if((int)($syncRepair['queued']??0)>0) adm_log('SOCIAL_AUTOPILOT_SYNC_REPAIRED',$syncRepair);
      }
    }
  }catch(Throwable $e){
    adm_log('SOCIAL_AUTOPILOT_SYNC_MAINTENANCE_ERROR',['error'=>$e->getMessage()]);
  }

  // v4.10.65: rascunho Radar é apenas estado técnico transitório. Quando mídia,
  // canais e Quality Gate estão prontos, o Worker aprova/agende automaticamente.
  // O lote usa slots escalonados para não disparar várias publicações juntas.
  if($allowQueueGrowth && ($syncWorkspace??0)>0 && function_exists('adm_radar_social_autopublish_backfill')){
    try{
      $radarSocialBackfill=adm_radar_social_autopublish_backfill((int)$syncWorkspace,8);
      if((int)($radarSocialBackfill['queued']??0)>0){
        adm_log('RADAR_SOCIAL_FULL_AUTOPILOT_BACKFILL',$radarSocialBackfill);
      }
    }catch(Throwable $e){
      adm_log('RADAR_SOCIAL_FULL_AUTOPILOT_BACKFILL_ERROR',['error'=>$e->getMessage()]);
    }
  }

  // Radar Image Retry Controller: primeiro drena retries já existentes.
  // Semantic Gate em quota usa o candidato já gerado; quotas de provider só
  // voltam quando algum provedor FREE estiver realmente disponível.
  if(function_exists('adm_radar_image_release_waiting_retries')){
    try{
      $imageRetryRelease=adm_radar_image_release_waiting_retries(100);
      if((int)($imageRetryRelease['released']??0)>0) adm_log('RADAR_IMAGE_RETRY_CONTROLLER',$imageRetryRelease);
    }catch(Throwable $e){
      adm_log('RADAR_IMAGE_RETRY_CONTROLLER_ERROR',['error'=>$e->getMessage()]);
    }
  }

  // Backfill visual com backpressure: não abre novas gerações enquanto já há
  // imagem pendente/processando/retry. Quando a fila antiga zerar, completa
  // automaticamente um conteúdo visual por ciclo.
  if($allowQueueGrowth && function_exists('adm_radar_image_queue_pending')){
    try{
      $activeImageJobs=(int)$pdo->query("SELECT COUNT(*) FROM jobs
        WHERE type='radar_image_generate' AND status IN ('pending','processing','retry')")->fetchColumn();
      if($activeImageJobs===0){
        $imageBackfill=adm_radar_image_queue_pending(1,false);
        if((int)($imageBackfill['queued']??0)>0) adm_log('RADAR_IMAGE_BACKFILL_QUEUED',$imageBackfill);
      }
    }catch(Throwable $e){
      adm_log('RADAR_IMAGE_BACKFILL_ERROR',['error'=>$e->getMessage()]);
    }
  }

  // Semantic Image Repair: corrige gradualmente capas antigas sem validação de relevância.
  // No máximo um job por ciclo; o cap diário é controlado pelo próprio Radar Image Engine.
  if($allowQueueGrowth && function_exists('adm_radar_image_semantic_repair_schedule_due')){
    try{
      $semanticRepair=adm_radar_image_semantic_repair_schedule_due();
      if((int)($semanticRepair['queued']??0)>0) adm_log('RADAR_IMAGE_SEMANTIC_REPAIR_QUEUED',$semanticRepair);
    }catch(Throwable $e){
      adm_log('RADAR_IMAGE_SEMANTIC_REPAIR_ERROR',['error'=>$e->getMessage()]);
    }
  }

  // Cotativa Auto-Recovery: resgata no máximo um Radar recente reprovado por
  // alta demanda Gemini, sem remover o histórico nem refazer artigos publicados.
  if($allowQueueGrowth && function_exists('adm_ai_recovery_rescue_radar_jobs')){
    $aiRescue=adm_ai_recovery_rescue_radar_jobs();
    if((int)($aiRescue['resumed']??0)>0)adm_log('AI_AUTO_RECOVERY_RADAR',$aiRescue);
  }

  // Radar Full Autopilot: cria novos conteúdos sozinho, com Quality Gate antes de publicar no site.
  if($allowQueueGrowth && function_exists('adm_radar_content_autopilot_schedule_due')){
    try{
      $radarContentAuto=adm_radar_content_autopilot_schedule_due();
      if((int)($radarContentAuto['queued']??0)>0) adm_log('RADAR_CONTENT_AUTOPILOT_QUEUED',$radarContentAuto);
    }catch(Throwable $e){
      adm_log('RADAR_CONTENT_AUTOPILOT_ERROR',['error'=>$e->getMessage()]);
    }
  }

  // Video Factory GitHub: coleta artifacts prontos e registra MP4 no Social Center.
  if((bool)adm_setting('radar_video_factory_enabled',true) && function_exists('adm_radar_video_github_poll_pending')){
    try{
      $vf=adm_radar_video_github_poll_pending(3);
      if((int)($vf['ready']??0)>0 || (int)($vf['failed']??0)>0) adm_log('RADAR_VIDEO_GITHUB_SYNC',$vf);
    }catch(Throwable $e){
      adm_log('RADAR_VIDEO_GITHUB_SYNC_ERROR',['error'=>$e->getMessage()]);
    }
  }
  // Corrige automaticamente nomes genéricos de MP4 antigos na Biblioteca Social.
  if(function_exists('adm_radar_video_library_identity_repair')){
    try{
      $identityRepair=adm_radar_video_library_identity_repair($syncWorkspace??0,100);
      if((int)($identityRepair['updated']??0)>0) adm_log('RADAR_VIDEO_LIBRARY_IDENTITY_REPAIRED',$identityRepair);
    }catch(Throwable $e){
      adm_log('RADAR_VIDEO_LIBRARY_IDENTITY_ERROR',['error'=>$e->getMessage()]);
    }
  }

  // Video First Backfill: publica MP4 Radar prontos com 0 usos, inclusive os que
  // já possuem rascunho social antigo. Sync + Social Quality Gate continuam ativos.
  if(function_exists('adm_radar_video_social_backfill_due')){
    try{
      $videoBackfill=adm_radar_video_social_backfill_due($syncWorkspace??0);
      if((int)($videoBackfill['queued']??0)>0) adm_log('RADAR_VIDEO_LIBRARY_BACKFILL_QUEUED',$videoBackfill);
    }catch(Throwable $e){
      adm_log('RADAR_VIDEO_LIBRARY_BACKFILL_ERROR',['error'=>$e->getMessage()]);
    }
  }

  // YouTube Autopilot: recupera também os vídeos Radar já prontos que ficaram
  // apenas em Instagram/Facebook nas versões anteriores.
  if(function_exists('adm_radar_video_youtube_backfill_due')){
    try{
      $ytBackfill=adm_radar_video_youtube_backfill_due($syncWorkspace??0);
      adm_set_setting('youtube_autopilot_last_checked_at',adm_now());
      adm_set_setting('youtube_autopilot_last_status',(string)($ytBackfill['status']??'unknown'));
      adm_set_setting('youtube_autopilot_last_detail_json',(string)(json_encode($ytBackfill,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}'));
      if((int)($ytBackfill['queued']??0)>0) adm_log('RADAR_VIDEO_YOUTUBE_BACKFILL_QUEUED',$ytBackfill);
      elseif((string)($ytBackfill['status']??'')!=='nothing_missing') adm_log('RADAR_VIDEO_YOUTUBE_GATE',$ytBackfill);
    }catch(Throwable $e){
      adm_set_setting('youtube_autopilot_last_checked_at',adm_now());
      adm_set_setting('youtube_autopilot_last_status','error');
      adm_set_setting('youtube_autopilot_last_detail_json',(string)(json_encode(['status'=>'error','error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}'));
      adm_log('RADAR_VIDEO_YOUTUBE_BACKFILL_ERROR',['error'=>$e->getMessage()]);
    }
  }

  // Video Autopilot Sync: só inicia render quando existe janela Meta livre.
  // Ao terminar e passar pelos Gates, o Reel segue direto para publicação automática.
  if($allowQueueGrowth && function_exists('adm_radar_video_auto_schedule_due')){
    try{
      $videoAuto=adm_radar_video_auto_schedule_due();
      if((int)($videoAuto['queued']??0)>0) adm_log('RADAR_VIDEO_AUTOPILOT_QUEUED',$videoAuto);
    }catch(Throwable $e){
      adm_log('RADAR_VIDEO_AUTOPILOT_ERROR',['error'=>$e->getMessage()]);
    }
  }
  // Social Image Autopilot: no Video First só entra como fallback de continuidade
  // quando não há vídeo publicável na janela social.
  try{
    $socialImageAuto=$allowQueueGrowth
      ?adm_social_image_autopilot_schedule_due()
      :['queued'=>0,'status'=>'backpressure'];
    if((int)($socialImageAuto['queued']??0)>0) adm_log('SOCIAL_IMAGE_AUTOPILOT_QUEUED',$socialImageAuto);
  }catch(Throwable $e){
    adm_log('SOCIAL_IMAGE_AUTOPILOT_SCHEDULE_ERROR',['error'=>$e->getMessage()]);
  }



  // Mantém recursos de descoberta por IA alinhados ao conteúdo público.
  try{
    $llms=adm_geo_generate_llms_if_changed();
    if(!empty($llms['changed'])) adm_log('GEO_LLMS_AUTO_UPDATED',['count'=>$llms['count']??0]);
  }catch(Throwable $e){
    adm_log('GEO_LLMS_AUTO_ERROR',['error'=>$e->getMessage()]);
  }

  if((bool)adm_setting('geo_auto_audit',true)){
    $geoHours=max(1,min(168,(int)adm_setting('geo_audit_interval_hours',12)));
    $geoLast=(string)adm_setting('geo_last_audit_at','');
    $geoDue=$geoLast==='' || strtotime($geoLast)===false || strtotime($geoLast)<=time()-($geoHours*3600);
    if($geoDue){
      try{
        $geoAudit=adm_geo_run_readiness_audit();
        adm_log('GEO_READINESS_AUTO_AUDIT',$geoAudit);
      }catch(Throwable $e){
        adm_log('GEO_READINESS_AUTO_ERROR',['error'=>$e->getMessage()]);
      }
    }
  }

  // Indexation Intelligence: acompanha a jornada de descoberta sem reescrever páginas apenas por demora do Google.
  try{
    $indexation=adm_indexation_intelligence_refresh(false);
    if(empty($indexation['throttled']) && empty($indexation['disabled'])) adm_log('INDEXATION_INTELLIGENCE_REFRESH',$indexation);
  }catch(Throwable $e){
    adm_log('INDEXATION_INTELLIGENCE_ERROR',['error'=>$e->getMessage()]);
    if(function_exists('adm_autopilot_event')) adm_autopilot_event('indexation_intelligence_error','error','Falha na inteligência de indexação',$e->getMessage());
  }

  // Google Discovery Boost: reforça descoberta com links vindos de páginas já indexadas.
  try{
    $discovery=adm_discovery_boost_refresh(false);
    if(empty($discovery['throttled']) && empty($discovery['disabled'])) adm_log('DISCOVERY_BOOST_REFRESH',$discovery);
  }catch(Throwable $e){
    adm_log('DISCOVERY_BOOST_ERROR',['error'=>$e->getMessage()]);
    if(function_exists('adm_autopilot_event')) adm_autopilot_event('discovery_boost_error','error','Falha no Google Discovery Boost',$e->getMessage());
  }

  // SEO Autopilot: detecta pendências e alimenta a fila continuamente.
  try{
    $auto=$allowQueueGrowth
      ?adm_autopilot_scan_and_queue(false)
      :['queued'=>0,'status'=>'backpressure'];
    if(!empty($auto['queued'])) adm_log('AUTOPILOT_QUEUED',$auto);
  }catch(Throwable $e){
    adm_log('AUTOPILOT_SCAN_ERROR',['error'=>$e->getMessage()]);
    if(function_exists('adm_autopilot_event')) adm_autopilot_event('scan_failed','error','Falha no ciclo automático',$e->getMessage());
  }

  // SEO Infrastructure: agenda auditorias pesadas sem bloquear o carregamento do Admin.
  try{
    $infraJobs=$allowQueueGrowth?adm_seo_infra_schedule_due():[];
    if($infraJobs) adm_log('SEO_INFRA_JOBS_QUEUED',['jobs'=>$infraJobs]);
  }catch(Throwable $e){
    adm_log('SEO_INFRA_SCHEDULE_ERROR',['error'=>$e->getMessage()]);
    if(function_exists('adm_autopilot_event')) adm_autopilot_event('seo_infra_schedule','error','Falha ao agendar SEO Infrastructure',$e->getMessage());
  }

  // Recupera tarefas presas em processing quando uma execução PHP/host é interrompida.
  // O timeout do roteador é menor que esta janela, então 10 minutos indica lock órfão.
  $stale=$pdo->prepare("UPDATE jobs
    SET status='retry',
        run_after=NOW(),
        locked_at=NULL,
        last_error=CONCAT('Lock órfão recuperado automaticamente. ',COALESCE(last_error,'')),
        updated_at=NOW()
    WHERE status='processing'
      AND locked_at IS NOT NULL
      AND locked_at<DATE_SUB(NOW(),INTERVAL 10 MINUTE)");
  $stale->execute();
  $staleCount=(int)$stale->rowCount();
  if($staleCount>0){
    $pdo->exec("UPDATE job_runs SET status='failed',message='Worker interrompido; lock órfão recuperado automaticamente.',finished_at=NOW(),
      duration_ms=GREATEST(0,FLOOR(TIMESTAMPDIFF(MICROSECOND,started_at,NOW())/1000))
      WHERE status='running' AND started_at<DATE_SUB(NOW(),INTERVAL 10 MINUTE)");
    adm_log('STALE_JOB_LOCKS_RECOVERED',['count'=>$staleCount]);
  }

  // Se o limite interno diário foi aumentado e ainda há margem, libera automaticamente
  // apenas as tarefas que estavam paradas pelo limite interno da Cotativa.
  // Quota/429 do provedor continua respeitando o agendamento para evitar chamadas agressivas.
  $internalLimit=max(1,(int)adm_setting('gemini_daily_limit',20));
  $internalUsed=adm_ai_daily_calls();
  if($internalUsed<$internalLimit){
    $release=$pdo->prepare("UPDATE jobs SET status='pending',run_after=NOW(),locked_at=NULL,last_error=NULL,updated_at=NOW()
      WHERE status='retry'
        AND type IN ('gemini_category_dna','gemini_editorial_segment','gemini_segment_review')
        AND last_error='Limite interno diário do Gemini atingido.'
        AND run_after>NOW()");
    $release->execute();
    $released=(int)$release->rowCount();
    if($released>0) adm_log('EDITORIAL_INTERNAL_LIMIT_RETRIES_RELEASED',['count'=>$released,'used'=>$internalUsed,'limit'=>$internalLimit]);
  }

  // Mantém a fila editorial abastecida somente quando existe capacidade real de drenagem.
  if($allowQueueGrowth) adm_editorial_autofill_queue();

  // Pavibem: fila de fichas manuscritas. Um documento por ciclo, com retomada e
  // limite de concorrência compartilhado com a interface administrativa.
  try{
    $pavResult=pav_batch_process_next();
    if($pavResult!==null && empty($pavResult['busy'])){
      adm_log('PAVIBEM_AI_WORKER_CYCLE',$pavResult);
    }
    // Um clique: um grupo por ciclo com até 6 fotos e salvo só quando seguro.
    // Fila persiste no banco e continua com o painel fechado.
    $pavGroup=pav_oneclick_process_next();
    if($pavGroup!==null)adm_log('PAVIBEM_ONECLICK_GROUP_WORKER',$pavGroup);
    // Legado por ficha só executa nas obras que não usam a fila agrupada.
    $pavAuto=pav_auto_reconcile_batch(null,null,8);
    if((int)$pavAuto['processed']>0 || (int)$pavAuto['errors']>0)
        adm_log('PAVIBEM_AUTO_CONSOLIDATION_WORKER',$pavAuto);
    // Limpa partes abandonadas sem tocar nos originais privados nem rascunhos.
    if(random_int(1,30)===1) pav_batch_cleanup();
  }catch(Throwable $e){
    adm_log('PAVIBEM_AI_WORKER_ERROR',['error'=>mb_substr($e->getMessage(),0,500)]);
  }

  }
  $laneJobSql=match($workerLane){
    'social'=>"type='social_publish'",
    'media'=>"type IN ('radar_video_generate','radar_image_generate','social_image_autopilot')",
    default=>"type NOT IN ('social_publish','radar_video_generate','radar_image_generate','social_image_autopilot')",
  };
  $laneOrderSql=$workerLane==='media'
    ?"CASE WHEN type='radar_video_generate' THEN 0 WHEN type='radar_image_generate' THEN 1 ELSE 2 END,priority ASC,id ASC"
    :"priority ASC,id ASC";

  // v4.10.66: o Gerente Dot distribui a fila existente antes do Worker reclamar o job.
  // Não existe fila paralela: jobs continua sendo a fonte única de verdade.
  try{
    if((bool)adm_setting('dot_manager_dispatcher_enabled',true)){
      $dotDispatch=adm_dot_dispatch_pending(120,$workerLane);
      if((int)($dotDispatch['assigned']??0)>0) adm_log('DOT_MANAGER_DISPATCH_WORKER',$dotDispatch);
      if($fastJobId>0) adm_dot_dispatch_assign_job($fastJobId);
    }
  }catch(Throwable $e){
    adm_log('DOT_MANAGER_DISPATCH_WORKER_ERROR',['lane'=>$workerLane,'error'=>$e->getMessage()]);
  }

  $pdo->beginTransaction();
  if($fastWake && $fastJobId>0){
    $pick=$pdo->prepare("SELECT * FROM jobs WHERE id=? AND status IN ('pending','retry') AND run_after<=NOW() AND ($laneJobSql) LIMIT 1 FOR UPDATE");
    $pick->execute([$fastJobId]);
    $rows=$pick->fetchAll()?:[];
  }else{
    // Um job por processo preserva segurança em hospedagem compartilhada.
    // O auto-drain acorda imediatamente o próximo job DESTE lane após liberar o lock.
    $rows=$pdo->query("SELECT * FROM jobs
      WHERE status IN ('pending','retry') AND run_after<=NOW()
        AND ($laneJobSql)
      ORDER BY $laneOrderSql
      LIMIT 1 FOR UPDATE")->fetchAll();
  }
  foreach($rows as &$job){
    $agentKey=trim((string)($job['assigned_agent_key']??''));
    if($agentKey===''){
      $owner=adm_dot_dispatch_assign_job((int)$job['id']);
      $agentKey=(string)($owner['agent_key']??'dot-primary');
      $job['assigned_agent_key']=$agentKey;
      $job['assigned_by_agent_key']='dot-manager';
      $job['assigned_at']=adm_now();
    }
    $agentLabel=adm_dot_dispatch_task_owner_label($agentKey);
    $pdo->prepare("UPDATE jobs SET status='processing',locked_at=NOW(),
      progress_percent=GREATEST(COALESCE(progress_percent,0),10),
      progress_stage=?,progress_message=?,progress_updated_at=NOW(),updated_at=NOW()
      WHERE id=?")
      ->execute(['Executando · '.$agentLabel,$agentLabel.' assumiu a tarefa.',(int)$job['id']]);
  }
  unset($job);
  $pdo->commit();
  foreach($rows as $job){
    $runStart=adm_now();
    $runContext=json_encode([
      'type'=>(string)$job['type'],
      'attempt'=>max(1,(int)$job['attempts']+1),
      'max_attempts'=>max(1,(int)$job['max_attempts']),
      'worker_mode'=>$fastWake?'fast':'scheduled',
      'worker_lane'=>$workerLane,
      'fast_job_id'=>$fastJobId>0?$fastJobId:null,
      'agent_key'=>(string)($job['assigned_agent_key']??'dot-primary'),
      'assigned_by'=>(string)($job['assigned_by_agent_key']??'dot-manager'),
    ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $pdo->prepare("INSERT INTO job_runs(job_id,agent_key,assigned_by_agent_key,status,release_version,context_json,started_at)
      VALUES(?,?,?,'running',?,?,?)")->execute([
        $job['id'],
        (string)($job['assigned_agent_key']??'dot-primary'),
        (string)($job['assigned_by_agent_key']??'dot-manager'),
        COTATIVA_ADMIN_VERSION,$runContext?:'{}',$runStart
      ]);
    $runId=(int)$pdo->lastInsertId();
    $runAgentLabel=adm_dot_dispatch_task_owner_label((string)($job['assigned_agent_key']??'dot-primary'));
    adm_operation_progress((int)$job['id'],10,'Executando · '.$runAgentLabel,adm_operation_label((string)$job['type']).' em andamento com '.$runAgentLabel.'.');
    try{
      $message='Tarefa concluída.'; $payload=json_decode((string)($job['payload_json']??'{}'),true)?:[];
      if($job['type']==='system_health'){$message='PHP '.PHP_VERSION.' · DB '.(string)$pdo->query('SELECT VERSION()')->fetchColumn();}
      elseif($job['type']==='site_intelligence_scan'){
        $scanId=(int)($payload['scan_id']??0);if($scanId<=0)throw new RuntimeException('scan_id do Site Intelligence ausente.');
        adm_operation_progress((int)$job['id'],18,'Site Intelligence','Validando o domínio e preparando o motor técnico.');
        $siConfig=adm_site_intelligence_config();
        if(($siConfig['execution_mode']??'local')==='local'){
          if(!adm_site_intelligence_local_available()){
            throw new RuntimeException('Cotativa Local indisponível: verifique PHP cURL, DOM e a configuração de fallback.');
          }
          $r=adm_site_intelligence_local_queue($scanId,'Modo local gratuito priorizado; GitHub Actions privado bloqueado.');
          adm_operation_progress((int)$job['id'],34,'Cotativa Local','Diagnóstico local encaminhado ao Worker sem usar runners do GitHub privado.');
          $message='Site Intelligence #'.$scanId.' encaminhado ao Cotativa Local (modo econômico).';
        }else try{
          $r=adm_site_intelligence_dispatch_remote($scanId);
          adm_operation_progress((int)$job['id'],30,'SiteOne remoto','Diagnóstico técnico enviado ao GitHub Actions.');
          $message='Site Intelligence #'.$scanId.' enviado ao SiteOne · request '.(string)($r['request_id']??'').'.';
        }catch(Throwable $remoteError){
          if(function_exists('adm_site_intelligence_local_available')
              && adm_site_intelligence_local_available()
              && function_exists('adm_site_intelligence_local_queue')){
            $r=adm_site_intelligence_local_queue($scanId,'Falha ao acionar SiteOne remoto: '.$remoteError->getMessage());
            adm_operation_progress((int)$job['id'],34,'Cotativa Local','GitHub indisponível; fallback técnico local acionado.');
            $message='Site Intelligence #'.$scanId.' encaminhado ao fallback técnico local.';
          }else{
            throw $remoteError;
          }
        }
      }
      elseif($job['type']==='site_intelligence_local_fallback'){
        $scanId=(int)($payload['scan_id']??0);if($scanId<=0)throw new RuntimeException('scan_id do fallback local ausente.');
        adm_operation_progress((int)$job['id'],18,'Cotativa Local','Iniciando auditoria HTTP/HTML de contingência.');
        $r=adm_site_intelligence_local_fallback_run($scanId);
        adm_operation_progress((int)$job['id'],92,'Cotativa Local','Auditoria local concluída e normalizada.');
        $message='Site Intelligence local #'.$scanId.' · '.(int)($r['pages']??0).' página(s) · score '.(int)($r['overall']??0).'/100.';
      }
      elseif($job['type']==='site_intelligence_ai'){
        $scanId=(int)($payload['scan_id']??0);if($scanId<=0)throw new RuntimeException('scan_id do Site Intelligence AI ausente.');
        adm_operation_progress((int)$job['id'],22,'IA Cotativa','Preparando sinais técnicos e comerciais.');
        $r=cot_si_public_run_ai($scanId);
        adm_operation_progress((int)$job['id'],92,'IA Cotativa','Priorização comercial concluída.');
        $message='Site Intelligence AI #'.$scanId.' · '.(string)($r['status']??'ok').'.';
      }
      elseif($job['type']==='site_intelligence_internal_briefing'){
        $scanId=(int)($payload['scan_id']??0);if($scanId<=0)throw new RuntimeException('scan_id do AI Briefing interno ausente.');
        adm_operation_progress((int)$job['id'],20,'AI Briefing','Organizando prioridades, evidências e comparativo.');
        $r=adm_site_intelligence_internal_briefing_run($scanId);
        adm_operation_progress((int)$job['id'],92,'AI Briefing','Leitura executiva interna concluída.');
        $message='Site Intelligence AI Briefing #'.$scanId.' · '.(string)($r['status']??'ok').'.';
      }
      elseif($job['type']==='gemini_healthcheck'){$r=adm_gemini_test();if(!$r['ok'])throw new RuntimeException($r['message']);$message=$r['message'];}
      elseif($job['type']==='seo_local_audit'){$r=adm_run_local_seo_audit();$message='Auditoria SEO local: '.$r['total'].' segmentos.';}
      elseif($job['type']==='search_console_sync'){$r=adm_sc_sync((int)($payload['days']??28));$message='Search Console sincronizado: '.$r['rows'].' páginas.';}
      elseif($job['type']==='url_inspection'){$pid=(int)($payload['page_id']??0);if(!$pid)throw new RuntimeException('page_id ausente.');$r=adm_sc_inspect_page($pid);$message='URL inspecionada: '.($r['coverageState']??'ok');if(function_exists('adm_autopilot_state_set'))adm_autopilot_state_set($pid,['state'=>'inspected','last_action'=>'url_inspection_done','last_action_at'=>adm_now(),'last_error'=>null]);}
      elseif($job['type']==='autopilot_page_fix'){
        $pid=(int)($payload['page_id']??0);if(!$pid)throw new RuntimeException('page_id ausente.');
        $r=adm_autopilot_apply_page_fix($pid);
        $message='Autopilot página #'.$pid.': '.(string)($r['status']??'ok').(!empty($r['fields'])?' · '.implode(', ',$r['fields']):'');
      }
      elseif($job['type']==='autopilot_verify'){
        $r=adm_autopilot_verify_changes();
        $message='Autopilot verificado: '.$r['verified'].' confirmado(s), '.$r['rolled_back'].' rollback(s).';
      }
      elseif($job['type']==='seo_internal_links_refresh'){
        $r=adm_internal_links_rebuild();
        $message='Links internos: '.$r['active'].' ativos · '.$r['observed'].' estruturais.';
      }
      elseif($job['type']==='seo_similarity_audit'){
        $r=adm_similarity_audit();
        $message='Similaridade: '.$r['pairs'].' pares · '.$r['duplicate'].' duplicação(ões) · '.$r['structural'].' estrutura(s) parecida(s) · '.((int)$r['queued']+(int)($r['structural_queued']??0)).' editorial.';
      }
      elseif($job['type']==='seo_schema_audit'){
        $r=adm_schema_audit();
        $message='Schema: '.$r['pages'].' páginas · '.$r['ready'].' ready · '.$r['review'].' revisão.';
      }
      elseif($job['type']==='gemini_segment_review'){
          $sid=(int)($payload['segment_id']??0);
          if(!$sid)throw new RuntimeException('segment_id ausente.');
          $r=adm_gemini_review_segment($sid);
          $message=!empty($r['duplicate_skipped'])
              ?'Nicho #'.$sid.' já analisado; tarefa concluída sem nova chamada Gemini ou sugestão duplicada.'
              :'Gemini revisou segmento #'.$sid.': '.mb_substr((string)($r['summary']??'OK'),0,180);
      }
      elseif($job['type']==='gemini_category_dna'){$slug=trim((string)($payload['category_slug']??''));if($slug==='')throw new RuntimeException('category_slug ausente.');$r=adm_generate_category_dna($slug);$message='DNA editorial gerado: '.$slug.'.';}
      elseif($job['type']==='gemini_editorial_segment'){
        $sid=(int)($payload['segment_id']??0);if(!$sid)throw new RuntimeException('segment_id ausente.');
        $regenAttempt=max(0,(int)($payload['regeneration_attempt']??0));
        $r=adm_generate_editorial_draft($sid,$payload);
        $message='Proposta editorial gerada para segmento #'.$sid.' · similaridade '.number_format((float)($r['similarity']['score']??0),1).'%.';
        $auto=null;
        if(!empty($r['draft_id']) && (bool)adm_setting('editorial_auto_publish_enabled',false)){
          $auto=adm_editorial_auto_publish_draft((int)$r['draft_id']);
          $message.=' · publicação automática: '.(string)($auto['status']??'indefinida').'.';
          if((string)($payload['reason']??'')==='structural_uniqueness' && (string)($auto['status']??'')==='applied'){
            // Força reauditoria no próximo ciclo para confirmar se a diferenciação estrutural funcionou.
            adm_set_setting('seo_similarity_last_run','');
            $message.=' · reauditoria estrutural preparada.';
          }
        }

        $needsRegen=(string)($r['status']??'')==='similarity_review' || (is_array($auto) && (string)($auto['status']??'')==='review');
        $maxRegen=max(0,min(5,(int)adm_setting('autopilot_editorial_regen_attempts',3)));
        if((bool)adm_setting('autopilot_enabled',true) && (bool)adm_setting('autopilot_editorial_enabled',true) && $needsRegen && $regenAttempt<$maxRegen){
          if(!empty($r['draft_id'])){
            $reason=(string)($auto['reason']??($r['status']??'review'));
            $pdo->prepare("UPDATE editorial_drafts SET status='rejected',reviewed_at=NOW(),updated_at=NOW(),notes_json=JSON_SET(COALESCE(notes_json,'{}'),'$.autopilot_regeneration_reason',?,'$.autopilot_regeneration_attempt',?) WHERE id=?")
                ->execute([$reason,$regenAttempt+1,(int)$r['draft_id']]);
          }
          $next=$regenAttempt+1;
          $regenPayload=$payload;
          $regenPayload['segment_id']=$sid;
          $regenPayload['regeneration_attempt']=$next;
          adm_editorial_queue_job('gemini_editorial_segment',$regenPayload,64);
          $message.=' · Autopilot regeneração '.$next.'/'.$maxRegen.' agendada.';
        }elseif($needsRegen && $regenAttempt>=$maxRegen){
          $message.=' · limite de regenerações atingido; exceção mantida para revisão manual.';
          adm_log('AUTOPILOT_EDITORIAL_EXCEPTION',['segment_id'=>$sid,'draft_id'=>(int)($r['draft_id']??0),'attempts'=>$regenAttempt,'status'=>$r['status']??null,'auto'=>$auto]);
        }
      }
      elseif($job['type']==='si_public_lead_mail'){
        $requestId=(int)($payload['request_id']??0);
        if($requestId<=0)throw new RuntimeException('Solicitação de diagnóstico comercial inválida.');
        adm_operation_progress((int)$job['id'],30,'Comercial · diagnóstico','Notificação comercial pelo SMTP dedicado.');
        $r=cot_si_offer_mail_dispatch($requestId);
        $message=!empty($r['sent'])?'Diagnóstico comercial #'.$requestId.' notificado ao destinatário configurado.':
            'Notificação comercial desativada ou conta dedicada não configurada.';
      }
      elseif($job['type']==='radar_generate_article'){
        if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],18,'Pauta Radar','Gerando conteúdo editorial com IA.');
        $r=adm_radar_generate_article((string)($payload['topic']??''),(string)($payload['category_slug']??''));
        if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],92,'Finalizando Radar','Artigo, capa e metadados preparados.');
        $message='Radar publicou “'.(string)($r['title']??'conteúdo').'” · capa '.(string)($r['image_status']??'').'.';
      }
      elseif($job['type']==='radar_image_generate'){
        $slug=trim((string)($payload['slug']??''));if($slug==='')throw new RuntimeException('slug do Radar ausente.');
        if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],18,'Radar Image Engine','Gerando ilustração premium da capa.');
        $coverOnlyRepair=!empty($payload['cover_only_repair']);
        $semanticRepair=!empty($payload['semantic_repair']);
        $r=adm_radar_image_article($slug,!empty($payload['force']),$coverOnlyRepair);
        if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],72,'Radar Image Engine',$coverOnlyRepair?'Capa semanticamente validada; preservando imagens internas.':'Capa pronta; processando imagens internas reais.');
        if($semanticRepair){
          adm_audit('radar_image_semantic_repair_done','article',$slug,[
            'job_id'=>(int)$job['id'],
            'semantic_score'=>(int)($r['semantic_score']??0),
            'semantic_version'=>(string)($r['semantic_version']??''),
          ]);
        }
        if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],94,'Radar Image Engine','Imagens salvas e Social Center sincronizado.');
        $message='Radar Image Engine: '.$slug.' · '.(string)($r['status']??'ok').' · '.(int)($r['internal_count']??0).' imagem(ns) interna(s).';
      }
      elseif($job['type']==='radar_video_generate'){
        $slug=trim((string)($payload['slug']??''));if($slug==='')throw new RuntimeException('slug do Radar ausente.');
        if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],16,'Cotativa Motion Director V2','Dirigindo composição, câmera, ritmo e continuidade das cenas.');
        $r=adm_radar_video_generate($slug,!empty($payload['force']));
        $remote=(string)($r['status']??'')==='remote_queued';
        if($remote){
          if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],24,'Motion Director V2','Coreografia enviada ao render · importação para a Biblioteca Social será automática.');
        }else{
          if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],84,'Video Factory','MP4 pronto; registrando na Biblioteca Social.');
          if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],96,'Video Factory','Criando rascunho para Reels e Shorts.');
        }
        $message='Video Factory: '.$slug.' · '.(string)($r['status']??'ok').' · '.(string)($r['provider']??'provider').' · '.((int)($r['asset_id']??0)>0?'asset #'.(int)$r['asset_id']:'render remoto solicitado').(!empty($r['creative_style'])?' · estilo '.(string)$r['creative_style']:'').'.';
      }
      elseif($job['type']==='radar_social_assets_repair'){
        if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],18,'Radar Social Media','Gerando capas PNG e corrigindo rascunhos.');
        $r=adm_radar_social_repair_assets((int)($payload['limit']??50));
        if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],92,'Radar Social Media','Capas e drafts corrigidos.');
        $message='Radar Social Media: '.(int)$r['generated'].' imagem(ns) gerada(s), '.(int)$r['repaired'].' draft(s) corrigido(s), '.(int)$r['failed'].' falha(s).';
      }
      elseif($job['type']==='radar_social_distribute'){
        $slug=trim((string)($payload['slug']??''));if($slug==='')throw new RuntimeException('slug do Radar ausente.');
        if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],18,'Radar → Social','Gerando copies adaptadas para Instagram e Facebook.');
        $r=adm_radar_social_distribute($slug,!empty($payload['force']));
        if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],92,'Social Center','Pacote social criado e vinculado ao conteúdo.');
        $message='Radar '.$slug.' distribuído ao Social Center · '.(string)($r['status']??'ok').'.';
      }
      elseif($job['type']==='social_image_autopilot'){
        $workspaceId=(int)($payload['workspace_id']??0);
        if($workspaceId<=0)throw new RuntimeException('workspace_id do Social Image Autopilot ausente.');
        if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],18,'Social Image Autopilot','Selecionando fonte e conceito para Instagram + Facebook.');
        $r=adm_social_image_autopilot_run($workspaceId,!empty($payload['force']));
        if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],78,'Social Image Autopilot','Arte premium e copy processadas; preparando destino social.');
        if(function_exists('adm_operation_progress'))adm_operation_progress((int)$job['id'],94,'Social Image Autopilot','Pacote social registrado com observabilidade.');
        $message='Social Image Autopilot: '.(string)($r['status']??'ok').' · fonte '.(string)($r['source_type']??'n/a').((int)($r['post_id']??0)>0?' · post #'.(int)$r['post_id']:'').'.';
      }

      elseif($job['type']==='social_publish'){
        $postId=(int)($payload['post_id']??0);
        if(!$postId) throw new RuntimeException('post_id social ausente.');
        $channel=trim((string)($payload['channel']??''));
        $r=adm_social_publish_post($postId,(int)$job['id'],$channel!==''?$channel:null);
        $message='Social #'.$postId.' publicado em '.implode(', ',(array)($r['channels']??[])).'.';
      }
      else{$message='Tipo de tarefa reservado para módulo futuro: '.$job['type'];}
      $doneAgentLabel=adm_dot_dispatch_task_owner_label((string)($job['assigned_agent_key']??'dot-primary'));
      $pdo->prepare("UPDATE jobs SET status='done',attempts=attempts+1,last_error=NULL,locked_at=NULL,completed_at=NOW(),
        progress_percent=100,progress_stage=?,progress_message=?,progress_updated_at=NOW(),updated_at=NOW() WHERE id=?")
        ->execute(['Concluído · '.$doneAgentLabel,mb_substr($message,0,500),$job['id']]);
      $pdo->prepare("UPDATE job_runs SET status='done',message=?,finished_at=NOW(),
        duration_ms=GREATEST(0,FLOOR(TIMESTAMPDIFF(MICROSECOND,started_at,NOW())/1000))
        WHERE id=?")->execute([$message,$runId]);
      adm_operation_progress((int)$job['id'],100,'Concluído',$message);
      if(function_exists('adm_autopilot_event') && in_array((string)$job['type'],['autopilot_page_fix','autopilot_verify','url_inspection','search_console_sync','gemini_editorial_segment','seo_internal_links_refresh','seo_similarity_audit','seo_schema_audit'],true)){
        $eventPage=(int)($payload['page_id']??0);
        adm_autopilot_event('job_done','success','Tarefa automática concluída',$message,$eventPage?:null,null,['job_id'=>(int)$job['id'],'type'=>(string)$job['type']]);
        if(function_exists('adm_autopilot_mark_exception_job_done')) adm_autopilot_mark_exception_job_done((int)$job['id']);
      }
      $processed++;
    }catch(Throwable $e){
      $msg=$e->getMessage();
      $routerDeferred=preg_match('/Fallback do roteador agendado:/i',$msg)===1;
      $quota=preg_match('/limite|quota|cota gratuita|trava zero-custo|free tier|resource[_ ]?exhausted|rate limit|HTTP 429|429/i',$msg)===1;
      $metadataTerminal=preg_match('/^METADATA_UNIQUENESS_TERMINAL:/i',$msg)===1;
      $typographyTerminal=preg_match('/^TYPOGRAPHY_LOCK_TERMINAL:/i',$msg)===1;
      $metaInstagramRestricted=(string)$job['type']==='social_publish'
        && ((string)($payload['channel']??'')==='instagram'
            || ((string)($payload['channel']??'')==='' && preg_match('/(?:^|\\|)\\s*instagram:/iu',$msg)===1))
        && preg_match('/2207051|application request limit reached|META_INSTAGRAM_PUBLISH_HOLD/iu',$msg)===1;
      $aiRecovery=function_exists('adm_ai_recovery_diagnose')
        ?adm_ai_recovery_diagnose($msg,(string)$job['type']):['action'=>'review','key'=>'unknown'];
      $radarAiTransient=(string)$job['type']==='radar_generate_article'
        && (bool)adm_setting('ai_auto_recovery_enabled',true)
        && ($aiRecovery['action']??'')==='retry'
        && in_array((string)($aiRecovery['key']??''),['gemini_overloaded','gemini_unavailable'],true);
      $finalStatus='retry';

      if($typographyTerminal){
        $cleanMsg=trim((string)preg_replace('/^TYPOGRAPHY_LOCK_TERMINAL:s*/i','',$msg));
        $attempt=(int)$job['attempts']+1;
        $finalStatus='done';
        $pdo->prepare("UPDATE jobs
          SET status='done',attempts=?,last_error=NULL,locked_at=NULL,completed_at=NOW(),
              progress_percent=100,progress_stage='Descartado com segurança',
              progress_message=?,progress_updated_at=NOW(),updated_at=NOW()
          WHERE id=?")->execute([$attempt,mb_substr($cleanMsg,0,500),$job['id']]);

        if((string)$job['type']==='social_publish'){
          $socialPostId=(int)($payload['post_id']??0);
          if($socialPostId>0){
            $pdo->prepare("UPDATE social_posts
              SET status=CASE
                    WHEN EXISTS(SELECT 1 FROM social_publications sp WHERE sp.post_id=social_posts.id AND sp.status='published')
                    THEN 'published' ELSE 'review' END,
                  scheduled_at=NULL,publish_job_id=NULL,last_error=?,updated_at=NOW()
              WHERE id=?")->execute([$cleanMsg,$socialPostId]);
          }
        }
        $msg=$cleanMsg;
      }elseif($metadataTerminal){
        $cleanMsg=trim((string)preg_replace('/^METADATA_UNIQUENESS_TERMINAL:\s*/i','',$msg));
        $attempt=(int)$job['attempts']+1;
        $finalStatus='failed';
        $pdo->prepare("UPDATE jobs SET status='failed',attempts=?,last_error=?,locked_at=NULL,updated_at=NOW() WHERE id=?")->execute([$attempt,$cleanMsg,$job['id']]);
        $msg=$cleanMsg;
      }elseif($metaInstagramRestricted){
        // Meta 2207051 may be an account/integrity restriction. Do NOT retry in
        // 2 minutes or turn a blocked account into repeated publication attempts.
        // The isolated Instagram hold schedules other pending items conservatively.
        $attempt=(int)$job['attempts']+1;
        $finalStatus='failed';
        $pdo->prepare("UPDATE jobs SET status='failed',attempts=?,last_error=?,locked_at=NULL,
          progress_stage='Meta Instagram · revisão necessária',
          progress_message='Publicação interrompida com segurança; não repetir automaticamente o erro 2207051.',
          progress_updated_at=NOW(),updated_at=NOW() WHERE id=?")
          ->execute([$attempt,$msg,$job['id']]);
      }elseif($radarAiTransient){
        // Transient Gemini overload: retry the same Radar job with exponential
        // backoff and a hard total of 4 attempts. Never publish a failed draft.
        $attempt=(int)$job['attempts']+1;
        $maxAttempts=max(4,(int)$job['max_attempts']);
        $finalStatus=$attempt>=$maxAttempts?'failed':'retry';
        if($finalStatus==='retry'){
          $delay=adm_ai_recovery_retry_seconds($attempt);
          $pdo->prepare("UPDATE jobs SET status='retry',attempts=?,max_attempts=?,
            last_error=?,run_after=DATE_ADD(NOW(),INTERVAL ? SECOND),locked_at=NULL,
            progress_stage='IA Auto-Recovery · Gemini',
            progress_message='Alta demanda externa. Próxima tentativa controlada e automática.',
            progress_updated_at=NOW(),updated_at=NOW() WHERE id=?")
            ->execute([$attempt,$maxAttempts,$msg,$delay,$job['id']]);
          adm_log('AI_AUTO_RECOVERY_RETRY',[
            'job_id'=>(int)$job['id'],'kind'=>(string)$aiRecovery['key'],
            'attempt'=>$attempt,'max_attempts'=>$maxAttempts,'retry_in_seconds'=>$delay,
          ]);
        }else{
          $pdo->prepare("UPDATE jobs SET status='failed',attempts=?,max_attempts=?,
            last_error=?,locked_at=NULL,progress_stage='IA · Revisão necessária',
            progress_message='Gemini indisponível após recuperação limitada; aguardar revisão.',
            progress_updated_at=NOW(),updated_at=NOW() WHERE id=?")
            ->execute([$attempt,$maxAttempts,$msg,$job['id']]);
        }
      }elseif($routerDeferred){
        // Timeout/fallback é condição transitória, não falha definitiva.
        $pdo->prepare("UPDATE jobs SET status='retry',last_error=?,run_after=DATE_ADD(NOW(),INTERVAL 1 MINUTE),locked_at=NULL,updated_at=NOW() WHERE id=?")->execute([$msg,$job['id']]);
      }elseif($quota){
        // Quota não é falha definitiva. Para imagem/social diferenciamos
        // esgotamento diário de rate-limit temporário; isso evita jogar todo 429
        // para o dia seguinte e formar uma fila crescente sem necessidade.
        $imageQuotaJob=in_array((string)$job['type'],['radar_image_generate','social_image_autopilot'],true);
        $dailyQuota=preg_match('/daily free allocation|used up your daily|limite di[aá]rio|cota gratuita|atingida hoje|internal_daily_cap/iu',$msg)===1;
        if($imageQuotaJob&&!$dailyQuota){
          $pdo->prepare("UPDATE jobs SET status='retry',last_error=?,run_after=DATE_ADD(NOW(),INTERVAL 2 HOUR),locked_at=NULL,updated_at=NOW() WHERE id=?")->execute([$msg,$job['id']]);
        }else{
          $retryAt='';
          if($imageQuotaJob && $dailyQuota && function_exists('adm_radar_image_daily_reset_at')){
            $provider=preg_match('/cloudflare|neurons/iu',$msg)?'cloudflare':'';
            if($provider!=='') $retryAt=adm_radar_image_daily_reset_at($provider);
          }
          if($retryAt!==''){
            $pdo->prepare("UPDATE jobs SET status='retry',last_error=?,run_after=?,locked_at=NULL,updated_at=NOW() WHERE id=?")
              ->execute([$msg,$retryAt,$job['id']]);
          }else{
            $pdo->prepare("UPDATE jobs SET status='retry',last_error=?,run_after=DATE_ADD(DATE_ADD(CURDATE(),INTERVAL 1 DAY),INTERVAL 15 MINUTE),locked_at=NULL,updated_at=NOW() WHERE id=?")
              ->execute([$msg,$job['id']]);
          }
        }
      }elseif((string)$job['type']==='social_publish'){
        // Retry por canal, rápido e independente. Um provedor indisponível não segura os demais.
        $attempt=(int)$job['attempts']+1;
        $finalStatus=$attempt>=(int)$job['max_attempts']?'failed':'retry';
        if($finalStatus==='retry'){
          $channelLabel=trim((string)($payload['channel']??'canal'));
          $pdo->prepare("UPDATE jobs SET status='retry',attempts=?,last_error=?,run_after=DATE_ADD(NOW(),INTERVAL 2 MINUTE),locked_at=NULL,
              progress_stage='Retry social · canal isolado',progress_message=?,progress_updated_at=NOW(),updated_at=NOW() WHERE id=?")
              ->execute([$attempt,$msg,mb_substr($channelLabel.': '.$msg,0,500),$job['id']]);
        }else{
          $pdo->prepare("UPDATE jobs SET status='failed',attempts=?,last_error=?,locked_at=NULL,updated_at=NOW() WHERE id=?")
              ->execute([$attempt,$msg,$job['id']]);
        }
      }else{
        $attempt=(int)$job['attempts']+1;
        $finalStatus=$attempt>=(int)$job['max_attempts']?'failed':'retry';
        $pdo->prepare("UPDATE jobs SET status=?,attempts=?,last_error=?,run_after=DATE_ADD(NOW(),INTERVAL 2 HOUR),locked_at=NULL,updated_at=NOW() WHERE id=?")->execute([$finalStatus,$attempt,$msg,$job['id']]);
      }

      if((string)$job['type']==='radar_video_generate'){
        $videoSlug=trim((string)($payload['slug']??''));
        if($videoSlug!==''){
          if($finalStatus==='failed'){
            $pdo->prepare("UPDATE radar_content_meta
              SET video_status='failed',video_last_error=?,
                  video_progress_stage='Falha no Video Autopilot',
                  video_progress_message=?,video_progress_updated_at=NOW(),updated_at=NOW()
              WHERE article_slug=?")
              ->execute([$msg,mb_substr($msg,0,500),$videoSlug]);
          }else{
            $pdo->prepare("UPDATE radar_content_meta
              SET video_status='queued',video_last_error=?,
                  video_progress_stage='Retry do Video Autopilot',
                  video_progress_message=?,video_progress_updated_at=NOW(),updated_at=NOW()
              WHERE article_slug=?")
              ->execute([$msg,mb_substr($msg,0,500),$videoSlug]);
          }
        }
      }

      if((string)$job['type']==='social_publish'){
        $socialPostId=(int)($payload['post_id']??0);
        $socialWorkspaceId=(int)($payload['workspace_id']??0);
        if($socialPostId>0){
          if($finalStatus==='retry'){
            $stNext=$pdo->prepare("SELECT run_after FROM jobs WHERE id=? LIMIT 1");
            $stNext->execute([(int)$job['id']]);$nextRetry=(string)($stNext->fetchColumn()?:'');
            $pdo->prepare("UPDATE social_posts
              SET status='scheduled',scheduled_at=?,last_error=?,updated_at=NOW()
              WHERE id=?")->execute([$nextRetry!==''?$nextRetry:null,$msg,$socialPostId]);
            if($socialWorkspaceId>0){
              adm_set_setting('social_autopilot_'.$socialWorkspaceId.'_sync_status','retry_meta');
              adm_set_setting('social_autopilot_'.$socialWorkspaceId.'_next_publish_at',$nextRetry);
            }
          }else{
            $pdo->prepare("UPDATE social_posts SET status='failed',last_error=?,updated_at=NOW() WHERE id=?")
              ->execute([$msg,$socialPostId]);
            if($socialWorkspaceId>0) adm_set_setting('social_autopilot_'.$socialWorkspaceId.'_sync_status','failed');
          }
        }
      }

      $runStatus=$typographyTerminal?'done':'failed';
      $pdo->prepare("UPDATE job_runs SET status=?,message=?,finished_at=NOW(),
        duration_ms=GREATEST(0,FLOOR(TIMESTAMPDIFF(MICROSECOND,started_at,NOW())/1000))
        WHERE id=?")->execute([$runStatus,$msg,$runId]);
      if($typographyTerminal){
        adm_operation_progress((int)$job['id'],100,'Descartado com segurança',mb_substr($msg,0,500));
      }elseif($finalStatus==='retry'){
        adm_operation_progress((int)$job['id'],max(10,(int)($job['progress_percent']??10)),$radarAiTransient?'IA Auto-Recovery · Gemini':'Nova tentativa agendada',mb_substr($msg,0,500));
      }else{
        adm_operation_progress((int)$job['id'],max(10,(int)($job['progress_percent']??10)),'Falhou',mb_substr($msg,0,500));
      }

      if(function_exists('adm_autopilot_event') && in_array((string)$job['type'],['autopilot_page_fix','autopilot_verify','url_inspection','search_console_sync','gemini_editorial_segment','seo_internal_links_refresh','seo_similarity_audit','seo_schema_audit'],true)){
        $eventPage=(int)($payload['page_id']??0);
        $stRetry=$pdo->prepare("SELECT status,attempts,max_attempts,run_after FROM jobs WHERE id=? LIMIT 1");
        $stRetry->execute([(int)$job['id']]);$retryInfo=$stRetry->fetch()?:[];
        $finalStatus=(string)($retryInfo['status']??$finalStatus);
        $displayAttempt=min(max(1,(int)($retryInfo['max_attempts']??3)),max(1,(int)($retryInfo['attempts']??0)+1));
        $maxAttempts=max(1,(int)($retryInfo['max_attempts']??3));
        $runAfter=(string)($retryInfo['run_after']??'');

        if($finalStatus==='retry'){
          $reason=$routerDeferred?'Timeout de rede/modelo':($quota?'Limite temporário do provedor':'Erro transitório');
          $friendly=$reason.'. Nova tentativa agendada para '.($runAfter?:'o próximo ciclo').'. Tentativa '.$displayAttempt.'/'.$maxAttempts.'. Próximo modelo: selecionado automaticamente pelo Model Router.';
          if($eventPage>0 && function_exists('adm_autopilot_state_set')) adm_autopilot_state_set($eventPage,['state'=>'retry','last_action'=>'retry_scheduled','last_action_at'=>adm_now(),'last_error'=>$msg]);
          adm_autopilot_event('retry_scheduled','warning','Nova tentativa agendada',$friendly,$eventPage?:null,null,[
            'job_id'=>(int)$job['id'],'type'=>(string)$job['type'],'attempt'=>$displayAttempt,'max_attempts'=>$maxAttempts,'run_after'=>$runAfter,'technical_error'=>$msg
          ]);
        }else{
          $manualEligible=in_array((string)$job['type'],['autopilot_page_fix','gemini_editorial_segment'],true);
          if($metadataTerminal && $eventPage>0 && function_exists('adm_autopilot_state_set')){
            adm_autopilot_state_set($eventPage,['state'=>'manual_review','last_action'=>'metadata_uniqueness_manual','last_action_at'=>adm_now(),'last_error'=>$msg]);
            adm_autopilot_event('metadata_manual_review','warning','Metadado enviado para revisão manual',$msg,$eventPage,null,[
              'job_id'=>(int)$job['id'],'type'=>(string)$job['type'],'ai_retry_blocked'=>true
            ]);
          }
          if($manualEligible && function_exists('adm_autopilot_manual_exception_upsert')){
            adm_autopilot_manual_exception_upsert($job,$payload,$msg);
          }else{
            if($eventPage>0 && function_exists('adm_autopilot_state_set')) adm_autopilot_state_set($eventPage,['state'=>'error','last_action'=>'job_failed','last_action_at'=>adm_now(),'last_error'=>$msg]);
            adm_autopilot_event('job_failed','error','Falha definitiva após tentativas',$msg,$eventPage?:null,null,[
              'job_id'=>(int)$job['id'],'type'=>(string)$job['type'],'attempt'=>$displayAttempt,'max_attempts'=>$maxAttempts
            ]);
          }
        }
      }
    }
  }
  $pdo->prepare("UPDATE cron_logs SET status='done',message=?,jobs_processed=?,finished_at=NOW() WHERE id=?")
    ->execute(['Worker '.$workerLane.' concluído',$processed,$cronId]);
  try{
    adm_set_setting('worker_lane_'.$workerLane.'_last_status','healthy');
    adm_set_setting('worker_lane_'.$workerLane.'_last_success_epoch',time(),'int');
    adm_set_setting('worker_lane_'.$workerLane.'_last_success_at',adm_now());
    if($workerLane==='central'){
      adm_set_setting('worker_watchdog_last_status','healthy');
      adm_set_setting('worker_watchdog_last_success_epoch',time(),'int');
      adm_set_setting('worker_watchdog_last_success_at',adm_now());
    }
  }catch(Throwable){}
  if($workerLockHeld){
    try{$pdo->query("SELECT RELEASE_LOCK(".$pdo->quote($workerLockName).")");}catch(Throwable){}
    $workerLockHeld=false;
  }

  // Continue the one-click Mail Intelligence run without waiting for the
  // regular full cron. This wakes a lightweight fast central Worker (no
  // prospection SMTP), with bounded per-run batches and a small pause between
  // chained requests to protect shared hosting resources.
  if($workerLane==='central'
      && (string)adm_setting('prospector_mail_intel_run_state','idle')==='running'
      && (int)($mailIntelWorker['processed']??0)>0
      && function_exists('adm_operation_wake_worker_lane')){
    try{
      $left=(int)adm_prospector_mail_intel_summary()['pending'];
      if($left>0){
        usleep(1500000);
        $sent=adm_operation_wake_worker_lane('central',0,false,'mail-intel-chain');
        if(!$sent){
          adm_set_setting('prospector_mail_intel_wake_error',
              'O servidor não conseguiu iniciar o próximo ciclo automático. Confira o cron central e a comunicação interna.');
          adm_log('PROSPECTOR_MAIL_INTEL_WAKE_FAILED',['pending'=>$left]);
        }else{
          adm_set_setting('prospector_mail_intel_wake_error','');
        }
      }
    }catch(Throwable $e){
      adm_log('PROSPECTOR_MAIL_INTEL_WAKE_ERROR',['error'=>$e->getMessage()]);
    }
  }

  // Auto-drain: após liberar o lock, encadeia uma nova execução somente se este
  // lane ainda possui trabalho vencido. Não marca vários jobs como processing.
  if(!empty($rows) && function_exists('adm_operation_wake_worker_lane')){
    try{
      $nextDue=(int)$pdo->query("SELECT COUNT(*) FROM jobs
        WHERE status IN ('pending','retry') AND run_after<=NOW() AND ($laneJobSql)")->fetchColumn();
      if($nextDue>0) adm_operation_wake_worker_lane($workerLane,0,false,'auto-drain');
    }catch(Throwable $e){
      adm_log('WORKER_AUTO_DRAIN_ERROR',['lane'=>$workerLane,'error'=>$e->getMessage()]);
    }
  }
  echo "Cotativa Cron ".$workerLane." OK - jobs: $processed\n";
}catch(Throwable $e){
  if($pdo->inTransaction())$pdo->rollBack();
  $workerFailure='Worker '.$workerLane.' falhou · '.$e->getMessage();
  $pdo->prepare("UPDATE cron_logs SET status='failed',message=?,jobs_processed=?,finished_at=NOW() WHERE id=?")->execute([$workerFailure,$processed,$cronId]);
  try{
    adm_set_setting('worker_lane_'.$workerLane.'_last_status','worker_failed');
    adm_set_setting('worker_lane_'.$workerLane.'_last_error',mb_substr($e->getMessage(),0,500));
    if($workerLane==='central') adm_set_setting('worker_watchdog_last_status','worker_failed');
  }catch(Throwable){}
  adm_log('CRON_ERROR',['lane'=>$workerLane,'error'=>$e->getMessage()]);
  if($workerLockHeld){
    try{$pdo->query("SELECT RELEASE_LOCK(".$pdo->quote($workerLockName).")");}catch(Throwable){}
    $workerLockHeld=false;
  }
  http_response_code(500);
  echo "Erro: ".$e->getMessage()."\n";
}
