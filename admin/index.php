<?php

declare(strict_types=1);

require __DIR__ . '/app/core.php';
if (!adm_installed()) { header('Location: /admin/install/'); exit; }
require __DIR__ . '/app/migrations.php';
require __DIR__ . '/app/gemini.php';
require __DIR__ . '/app/search_console.php';
require __DIR__ . '/app/google_business.php';
require __DIR__ . '/app/analytics.php';
require __DIR__ . '/app/google_ads_intelligence.php';
require __DIR__ . '/app/google_ads_view.php';
require __DIR__ . '/app/social_media.php';
require __DIR__ . '/app/social_media_library.php';
require __DIR__ . '/app/social_youtube.php';
require __DIR__ . '/app/sitemap.php';
require __DIR__ . '/app/geo.php';
require __DIR__ . '/app/seo_engine.php';
require __DIR__ . '/app/editorial_engine.php';
require __DIR__ . '/app/radar.php';
require __DIR__ . '/app/radar_editorial.php';
require __DIR__ . '/app/radar_social.php';
require __DIR__ . '/app/radar_images.php';
require __DIR__ . '/app/radar_video.php';
require __DIR__ . '/app/social_image_autopilot.php';
require __DIR__ . '/app/autopilot.php';
require __DIR__ . '/app/seo_infrastructure.php';
require __DIR__ . '/app/indexation_intelligence.php';
require __DIR__ . '/app/operations.php';
require __DIR__ . '/app/executions.php';
require __DIR__ . '/app/live_ops.php';
require __DIR__ . '/app/intelligence_ops.php';
require __DIR__ . '/app/deploy_center.php';
require __DIR__ . '/../app/site_intelligence_offer.php';
require __DIR__ . '/app/diagnostic_finance_plans.php';
require __DIR__ . '/app/diagnostic_sales.php';
require __DIR__ . '/app/site_intelligence.php';
require __DIR__ . '/app/billing.php';
require __DIR__ . '/app/expenses.php';
require __DIR__ . '/app/prospector.php';
require __DIR__ . '/app/prospector_modules.php';
require __DIR__ . '/app/prospector_pipeline_views.php';
require __DIR__ . '/app/prospector_relationship_views.php';
require __DIR__ . '/app/interest_dashboard.php';
require __DIR__ . '/app/leads_crm.php';
require __DIR__ . '/app/conversions_dashboard.php';
require __DIR__ . '/app/utm_manager.php';
require __DIR__ . '/app/whatsapp.php';
require __DIR__ . '/app/dot_agent.php';
require __DIR__ . '/app/views.php';

$page=(string)($_GET['page']??'dashboard');

if ($page==='logout') { adm_audit('logout','user',(string)(adm_user()['id']??'')); $_SESSION=[]; session_destroy(); header('Location: /admin/?page=login'); exit; }

if ($page==='login') {
    if (adm_user()) { header('Location: /admin/'); exit; }
    $error='';
    if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        $email=trim((string)($_POST['email']??''));$pass=(string)($_POST['password']??'');
        $st=adm_db()->prepare('SELECT * FROM users WHERE email=? AND active=1 LIMIT 1');$st->execute([$email]);$u=$st->fetch();
        if($u && password_verify($pass,(string)$u['password_hash'])){
            session_regenerate_id(true); $_SESSION['admin_user']=['id'=>(int)$u['id'],'name'=>$u['name'],'email'=>$u['email'],'role'=>$u['role']];
            adm_db()->prepare('UPDATE users SET last_login_at=NOW() WHERE id=?')->execute([$u['id']]); adm_audit('login','user',(string)$u['id']); header('Location: /admin/'); exit;
        }
        $error='E-mail ou senha inválidos.'; usleep(350000);
    }
    ?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Entrar | Cotativa Admin</title><script src="<?=adm_e(adm_asset('theme-init.js'))?>"></script><link rel="stylesheet" href="<?=adm_e(adm_asset('admin.css'))?>"><link rel="stylesheet" href="<?=adm_e(adm_asset('themes.css'))?>"></head><body class="login-body"><div class="login-shell"><section class="login-brand"><div class="brand-mark big">C</div><span>COTATIVA ADMIN</span><h1>Controle o crescimento digital em um só lugar.</h1><p>SEO, conteúdo, Analytics, automações e inteligência artificial em uma plataforma própria.</p><div class="login-points"><span>✓ PHP 8.5 + MySQL</span><span>✓ Gemini + Cron</span><span>✓ SEO e conversões</span></div></section><section class="login-card"><span class="eyebrow">Acesso seguro</span><h2>Bem-vindo de volta</h2><p>Entre com o administrador criado na instalação.</p><?php if($error):?><div class="flash error"><?=adm_e($error)?></div><?php endif;?><form method="post"><label><span>E-mail</span><input type="email" name="email" required autofocus></label><label><span>Senha</span><input type="password" name="password" required></label><button class="btn primary wide">Entrar no painel</button></form><small class="login-foot">Cotativa Admin v<?=COTATIVA_ADMIN_VERSION?></small></section></div></body></html><?php exit;
}

adm_require_auth();
adm_run_migrations();
// Retired from Cotativa. Historical accounting remains stored for recovery.
if($page==='pavibem'){
    adm_flash('warning','O módulo Pavibem foi retirado da Cotativa. Dados históricos preservados.');
    header('Location: '.adm_url('dashboard')); exit;
}

// OAuth do Google Business Profile (sempre exige sessão administrativa ativa).
if ($page==='google-business' && (string)($_GET['oauth']??'')==='start') {
    try {
        $companyId=(int)($_GET['company']??0);
        header('Location: '.adm_gbp_auth_url($companyId)); exit;
    } catch(Throwable $e) {
        adm_flash('error',$e->getMessage());
        header('Location: '.adm_url('google-business',['company'=>(int)($_GET['company']??0)])); exit;
    }
}

// OAuth da Central de Redes (Meta/Facebook Login).
if ($page==='social-media' && isset($_GET['oauth'])) {
    try {
        $oauth=(string)$_GET['oauth'];
        if ($oauth==='start') {
            $workspaceId=(int)($_GET['workspace']??0);
            header('Location: '.adm_social_meta_auth_url($workspaceId)); exit;
        }
        if ($oauth==='callback') {
            if (!empty($_GET['error'])) throw new RuntimeException('Meta OAuth: '.(string)($_GET['error_description']??$_GET['error']));
            $workspaceId=adm_social_oauth_callback((string)($_GET['code']??''),(string)($_GET['state']??''));
            adm_audit('social_meta_connected','social_workspace',(string)$workspaceId);
            adm_flash('success','Meta conectada. Agora escolha quais contas pertencem a este workspace.');
            header('Location: '.adm_social_page_url($workspaceId)); exit;
        }
    } catch(Throwable $e) {
        adm_log('SOCIAL_OAUTH_ERROR',['error'=>$e->getMessage()]);
        adm_flash('error',$e->getMessage());
        header('Location: '.adm_url('social-media')); exit;
    }
}

// OAuth do YouTube por workspace.
if ($page==='social-media' && (string)($_GET['youtube_oauth']??'')==='start') {
    try {
        $workspaceId=(int)($_GET['workspace']??0);
        header('Location: '.adm_social_youtube_auth_url($workspaceId)); exit;
    } catch(Throwable $e) {
        adm_flash('error',$e->getMessage());
        header('Location: '.adm_url('social-media',['workspace'=>(int)($_GET['workspace']??0)])); exit;
    }
}

// OAuth do Search Console (sempre exige sessão administrativa ativa).
if ($page==='search-console' && isset($_GET['oauth'])) {
    try {
        if ($_GET['oauth']==='start') { header('Location: '.adm_sc_auth_url()); exit; }
        if ($_GET['oauth']==='callback') {
            if (!empty($_GET['error'])) throw new RuntimeException('Google OAuth: '.(string)$_GET['error']);
            adm_sc_oauth_callback((string)($_GET['code']??''),(string)($_GET['state']??''));
            adm_audit('search_console_connected','integration','search_console'); adm_flash('success','Search Console conectado com sucesso.');
            header('Location: '.adm_url('search-console')); exit;
        }
    } catch(Throwable $e) { adm_flash('error',$e->getMessage()); header('Location: '.adm_url('search-console')); exit; }
}

if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    adm_csrf_check(); $action=(string)($_POST['action']??'');
    try {
        if ($action==='prospector_send_prepared_now') {
            if (!in_array(strtolower((string)(adm_user()['role'] ?? '')),
                ['administrator','admin','superadmin','owner'],true)) {
                throw new RuntimeException('Somente administradores podem liberar o disparo de propostas.');
            }
            $approachId=(int)($_POST['approach_job_id']??0);
            if($approachId<=0)throw new InvalidArgumentException('Rascunho não identificado.');
            // Identify exactly one already-completed draft. No Hunter,
            // discovery, AI generation or paid mailbox API on this action.
            $lookup=adm_db()->prepare("SELECT d.diagnosis_result_json,a.approach_recipient_key
                FROM prospector_stage_jobs a
                JOIN prospector_stage_jobs d ON d.screening_id=a.screening_id
                    AND d.stage='diagnosis' AND d.status='done'
                WHERE a.id=? AND a.stage='approach' AND a.status='done'
                LIMIT 1");
            $lookup->execute([$approachId]);
            $approvedRow=$lookup->fetch(PDO::FETCH_ASSOC)?:[];
            $diagnosis=json_decode((string)($approvedRow['diagnosis_result_json']??''),true);
            $leadId=(int)($diagnosis['lead_id']??0);
            $approvedKey=(string)($approvedRow['approach_recipient_key']??'');
            if($leadId<=0)throw new RuntimeException('Rascunho já não está aprovado para envio.');

            require_once __DIR__.'/app/prospector_agents/approved_outreach.php';
            require_once __DIR__.'/app/prospector_agents/email.php';
            $seed=adm_prospector_approved_outreach_cycle(1,$approachId);
            if(empty($seed['ran'])) {
                throw new RuntimeException('Envio automático está pausado ou o Guardião bloqueou a liberação.');
            }
            // This was a pipeline-only preflight error, not an SMTP failure.
            // On explicit admin click, allow exactly that same pending queue
            // record to retry now without rewriting recipient, proposal or
            // attempts. Transport failure cooldowns remain untouched.
            $resumeCount=0;
            if($approvedKey!=='' && preg_match('/^[a-f0-9]{64}$/D',$approvedKey)){
                $resume=adm_db()->prepare("UPDATE prospector_outreach_queue
                    SET scheduled_at=NOW(),updated_at=NOW()
                    WHERE lead_id=? AND recipient_key=?
                      AND channel='email' AND campaign_key='professional_opportunity_v3_202612'
                      AND status='pending' AND attempts<3
                      AND last_error='Rascunho V2 ou identidade da empresa ficou desatualizado.'");
                $resume->execute([$leadId,$approvedKey]);
                $resumeCount=$resume->rowCount();
            }
            // Scoped dispatcher will not touch any other pending company.
            $sent=adm_prospector_autopilot_dispatch_emails(1,$leadId);
            $actualSent=(int)($sent['sent']??0);
            adm_audit('prospector_single_premium_send_attempt','prospector_lead',(string)$leadId,[
                'approach_job_id'=>$approachId,'queue_created'=>(int)($seed['queued']??0),
                'smtp_sent'=>$actualSent,'smtp_failed'=>(int)($sent['failed']??0),
                'new_mailbox_api_checks'=>0,'scope'=>'one_lead_only',
                'older_draft_retry_rescheduled'=>$resumeCount
            ]);
            if($actualSent===1){
                adm_flash('success','Proposta premium enviada para esta empresa pelo SMTP. Verifique o registro em Envios realizados.');
            }else{
                adm_flash('warning','A proposta não foi enviada. Verifique se este destinatário já está confirmado, sem supressão, e se SMTP/Guardião/cota estão liberados. Nenhuma consulta Verifalia foi realizada.');
            }
            header('Location: '.adm_url('prospector-opportunity').'#prospector-approach');
            exit;
        }
        if ($action==='prospector_validate_now') {
            if (!in_array(strtolower((string)(adm_user()['role'] ?? '')), ['administrator','admin','superadmin','owner'], true)) {
                throw new RuntimeException('Somente administradores podem consultar o validador agora.');
            }
            $result = adm_prospector_approach_cycle(2, null, true);
            if (empty($result['ran'])) {
                adm_flash('warning', 'A validação já está em andamento ou indisponível.');
            } else {
                adm_flash('success', 'Verificação solicitada. Confira o resultado de cada empresa na preparação da abordagem.');
            }
            header('Location: '.adm_url('prospector-opportunity').'#prospector-approach');
            exit;
        }
        if(str_starts_with($action,'pavibem_')){
            throw new RuntimeException('Módulo Pavibem desativado na Cotativa.');
        }
        if (in_array($action, ['prospector_interest_confirm','prospector_interest_revoke'], true)) {
            $user = adm_user();
            if (!in_array(strtolower((string)($user['role'] ?? '')), ['administrator','admin','superadmin','owner'], true)) {
                throw new RuntimeException('Somente administradores podem registrar ou encerrar inscrições.');
            }
            $id = (int)($_POST['interest_id'] ?? 0);
            if ($action==='prospector_interest_confirm') {
                if (($_POST['recipient_confirmed'] ?? '')!=='1') {
                    throw new RuntimeException('Registre apenas confirmações explícitas recebidas do destinatário.');
                }
                $changed = adm_prospector_interest_confirm($id, (int)($user['id'] ?? 0), (string)($_POST['consent_evidence'] ?? ''));
                if ($changed) {
                    adm_audit('prospector_interest_confirmed','prospector_interest',(string)$id);
                }
                adm_flash('success', $changed?'Inscrição registrada. A sequência interna foi programada.':'Esta inscrição já está confirmada.');
            } else {
                $changed = adm_prospector_interest_revoke($id);
                if ($changed) {
                    adm_audit('prospector_interest_revoked','prospector_interest',(string)$id);
                }
                adm_flash('success', $changed?'Inscrição encerrada. A sequência foi cancelada.':'Não há inscrição ativa para encerrar.');
            }
            header('Location: '.adm_url('prospector-interested'));
            exit;
        }
        if(in_array($action,['interest_tracking_toggle','cot_crm_lead_create','cot_crm_lead_update'],true)){
            if(!in_array(strtolower((string)(adm_user()['role']??'')),['administrator','admin','superadmin','owner'],true)){
                throw new RuntimeException('Somente administradores podem alterar o CRM e a coleta de interesse.');
            }
            if($action==='interest_tracking_toggle'){
                $enabled=(string)($_POST['enabled']??'0')==='1';
                adm_set_setting('cot_interest_tracking_enabled',$enabled,'bool');
                adm_audit('cot_interest_tracking_changed','setting','cot_interest_tracking_enabled',['enabled'=>$enabled]);
                adm_flash('success',$enabled?'Coleta anônima de interesse ativada.':'Coleta anônima pausada. Histórico preservado.');
                header('Location: '.adm_url('interest'));exit;
            }
            if($action==='cot_crm_lead_create'){
                $id=adm_crm_lead_create($_POST);
                adm_flash('success','Lead #'.$id.' cadastrado com sucesso. A ficha já está disponível para acompanhamento.');
                header('Location: '.adm_url('leads',['lead'=>$id]).'#cot-crm-detail');exit;
            }
            $id=(int)($_POST['lead_id']??0);
            adm_crm_lead_update($id,$_POST);
            adm_flash('success','Ficha comercial #'.$id.' salva e histórico atualizado. Nenhum e-mail foi disparado.');
            header('Location: '.adm_url('leads',['lead'=>$id]).'#cot-crm-detail');exit;
        }

        if(in_array($action,['cot_utm_campaign_create','cot_utm_campaign_toggle'],true)){
            $role=strtolower((string)(adm_user()['role']??''));
            if(!in_array($role,['administrator','admin','superadmin','owner'],true))
                throw new RuntimeException('Somente administradores podem gerenciar campanhas UTM.');
            if($action==='cot_utm_campaign_create'){
                $result=adm_cot_utm_create($_POST);
                adm_flash($result['created']?'success':'warning',
                    $result['created']?'Link UTM gerado e salvo com sucesso.':'Este link já estava cadastrado; histórico preservado.');
                header('Location: '.adm_url('utm',['campaign'=>$result['id']]).'#cot-utm-generated');
                exit;
            }
            $id=max(0,(int)($_POST['campaign_id']??0));
            $active=(string)($_POST['enabled']??'0')==='1';
            adm_cot_utm_toggle($id,$active);
            adm_flash('success',$active?'Campanha UTM reativada.':'Campanha UTM arquivada, sem apagar o histórico de eventos.');
            header('Location: '.adm_url('utm').'#cot-utm-library');
            exit;
        }

        if($action==='expense_save'){
            expenses_save($_POST);
            adm_flash('success','Gasto registrado com sucesso.');
            header('Location: '.adm_url('expenses',['year'=>(int)date('Y'),'month'=>(int)date('n')])); exit;
        }
        if($action==='expense_category_save'){
            expenses_save_category($_POST);
            adm_flash('success','Categoria salva. O histórico anterior foi preservado.');
            header('Location: '.adm_url('expenses').'#expenses-categories'); exit;
        }
        if($action==='expense_category_archive'){
            expenses_archive_category((int)($_POST['category_id']??0));
            adm_flash('success','Categoria arquivada. Os lançamentos antigos continuam intactos.');
            header('Location: '.adm_url('expenses').'#expenses-categories'); exit;
        }
        if($action==='expense_installments_pay'){
            $updated=expenses_pay_installments($_POST);
            adm_flash('success',$updated.' parcela(s) registrada(s).');
            header('Location: '.adm_url('expenses').'#expenses-installments'); exit;
        }
        if($action==='expense_recurring_stop'){
            expenses_stop_recurring($_POST);
            adm_flash('success','Recorrência encerrada. O histórico foi preservado.');
            header('Location: '.adm_url('expenses').'#expenses-recurring'); exit;
        }

        if($action==='whatsapp_save_account'){
            adm_whatsapp_save_account([
                'business_name'=>(string)($_POST['business_name']??'Cotativa'),
                'graph_version'=>(string)($_POST['graph_version']??'v26.0'),
                'app_id'=>(string)($_POST['app_id']??''),
                'config_id'=>(string)($_POST['config_id']??''),
                'waba_id'=>(string)($_POST['waba_id']??''),
                'phone_number_id'=>(string)($_POST['phone_number_id']??''),
                'display_phone'=>(string)($_POST['display_phone']??''),
                'access_token'=>(string)($_POST['access_token']??''),
                'app_secret'=>(string)($_POST['app_secret']??''),
                'verify_token'=>(string)($_POST['verify_token']??''),
            ]);
            adm_flash('success','Conexão WhatsApp salva. O envio automático continua desligado.');
            header('Location: '.adm_url('whatsapp',['tab'=>'settings'])); exit;
        }

        if($action==='whatsapp_finalize_coexistence'){
            $result=adm_whatsapp_finalize_coexistence();
            $warnings=is_array($result['warnings']??null)?$result['warnings']:[];
            adm_flash($warnings?'warning':'success',$warnings
                ?'Conexão revalidada, mas a sincronização retornou: '.implode(' | ',$warnings)
                :'Assinatura do WABA e sincronização inicial validadas.');
            header('Location: '.adm_url('whatsapp',['tab'=>'settings'])); exit;
        }

        if($action==='whatsapp_check_connection'){
            $check=adm_whatsapp_check_remote();
            $label=trim((string)($check['verified_name']??''));
            adm_flash('success','Meta respondeu com sucesso'.($label!==''?' · '.$label:'').'.');
            header('Location: '.adm_url('whatsapp',['tab'=>'settings'])); exit;
        }
        if($action==='prospector_crm_whatsapp_outcome'){
            $leadId=(int)($_POST['lead_id']??0);
            $decision=trim((string)($_POST['decision']??''));
            $note=trim((string)($_POST['note']??''));
            $result=adm_prospector_crm_whatsapp_outcome($leadId,$decision,$note);
            $query=trim(mb_substr((string)($_POST['return_query']??''),0,120));
            $view=trim((string)($_POST['return_view']??'all'));
            if(!in_array($view,['all','emailed','responded','interested','won'],true))$view='all';
            $return=['lead'=>$leadId];
            if($query!=='')$return['q']=$query;
            if($view!=='all')$return['stage']=$view;
            adm_flash('success',
                $decision==='won'
                    ?'Cliente registrado: '.(string)$result['name'].'. Histórico mantido e novas abordagens por e-mail interrompidas.'
                    :'Interesse no WhatsApp registrado: '.(string)$result['name'].'. A fila automática deste contato foi interrompida.');
            header('Location: '.adm_url('prospector-portfolio',$return).'#crm-whatsapp-results'); exit;
        }

        if($action==='prospector_safe_discovery_restart'){
            $result=adm_prospector_safe_discovery_restart();
            if(trim((string)($result['error']??''))!==''){
                adm_flash('warning','Caçador ativado, mas a busca retornou um erro: '.mb_substr((string)$result['error'],0,180).'. Os envios SMTP continuam pausados.');
            }elseif(empty($result['search_ran'])){
                adm_flash('warning','Caçador ativado. A busca ainda não foi iniciada: '.(string)($result['reason']??'sem estratégia ativa').'. Verifique nichos, regiões e logs.');
            }else{
                adm_flash('success','Caçador reativado com segurança: '.(int)$result['results'].' empresa(s) encontrada(s), '.(int)$result['saved'].' salva(s) e '.(int)$result['discarded_without_email'].' descartada(s) sem e-mail. Envios de prospecção continuam pausados.');
            }
            header('Location: '.adm_url('prospector').'#safe-restart');exit;
        }

        if($action==='prospector_safe_reset'){
            $done=adm_prospector_safe_reset_apply((string)($_POST['confirmation']??''));
            adm_flash('success','Fila antiga encerrada: '.number_format((int)$done['cancelled'],0,',','.')
                .' agendamentos cancelados. Clientes e histórico preservados. O envio de prospecção permanece pausado.');
            header('Location: '.adm_url('prospector').'#safe-restart');exit;
        }

        if($action==='prospector_whatsapp_open'){
            $leadId=(int)($_POST['lead_id']??0);
            $result=adm_prospector_whatsapp_record($leadId,'whatsapp_sent');
            $url=(string)($result['url']??'');
            if($url==='') throw new RuntimeException('Não foi possível abrir o WhatsApp desta empresa.');
            header('Location: '.$url); exit;
        }

        if($action==='prospector_whatsapp_sent'){
            $leadId=(int)($_POST['lead_id']??0);
            $result=adm_prospector_whatsapp_record($leadId,'whatsapp_sent');
            adm_flash('success',(string)($result['lead']['name']??'Empresa').' · WhatsApp confirmado como enviado e registrado na Timeline.');
            header('Location: '.adm_url('prospector-sends')); exit;
        }

        if($action==='prospector_whatsapp_followup_open'){
            $leadId=(int)($_POST['lead_id']??0);
            $result=adm_prospector_whatsapp_record($leadId,'whatsapp_followup_sent');
            $url=(string)($result['url']??'');
            if($url==='') throw new RuntimeException('Não foi possível abrir o follow-up no WhatsApp desta empresa.');
            header('Location: '.$url); exit;
        }


        if($action==='prospector_guardian_force_release'){
            $until=date('Y-m-d H:i:s',time()+3600);
            adm_set_setting('prospector_guardian_force_release_until',$until);
            adm_audit('prospector_guardian_force_release','prospector','guardian',['until'=>$until]);
            adm_log('PROSPECTOR_GUARDIAN_FORCE_RELEASE',['until'=>$until,'user_id'=>(int)(adm_user()['id']??0)]);
            adm_flash('success','Guardião liberado manualmente por 1 hora. Os bounces continuam preservados no histórico.');
            header('Location: '.adm_url('prospector-guardian')); exit;
        }

        if($action==='prospector_inbound_forward_toggle'){
            $enabled=(string)($_POST['enabled']??'0')==='1';
            adm_set_setting('prospector_inbound_forward_enabled',$enabled,'bool');
            adm_audit('prospector_inbound_forward_toggle','prospector','inbound',[
                'enabled'=>$enabled,'destination'=>'contato@cotativa.com'
            ]);
            adm_flash('success',$enabled
                ?'Encaminhamento de novas respostas ativado.'
                :'Encaminhamento pausado; o histórico continua disponível.');
            header('Location: '.adm_url('prospector-responses')); exit;
        }

        if($action==='prospector_responses_sync_now'){
            if(!function_exists('adm_prospector_responses_cycle')) throw new RuntimeException('Agente Respostas indisponível.');
            $sync=adm_prospector_responses_cycle(50,true);
            if(!empty($sync['ran'])){
                adm_flash('success','Caixas sincronizadas: '.(int)($sync['mailboxes']??1).' caixa(s), '.(int)($sync['processed']??0).' mensagem(ns), '.(int)($sync['replies']??0).' resposta(s), '.(int)($sync['bounces']??0).' bounce(s).');
            }else{
                adm_flash('error','Não foi possível sincronizar a caixa: '.(string)($sync['error']??$sync['reason']??'indisponível').'.');
            }
            header('Location: '.adm_url('prospector-responses')); exit;
        }

        if(in_array($action,[
            'prospector_email_hygiene_scan','prospector_email_hygiene_pause',
            'prospector_email_hygiene_import','prospector_email_hygiene_decide',
            'prospector_email_verifier_save','prospector_verifalia_save',
            'prospector_verifalia_balance','prospector_mail_intel_scan',
            'prospector_mail_intel_settings'
        ],true)){
            if(!in_array(strtolower((string)(adm_user()['role']??'')),['administrator','admin','superadmin','owner'],true)){
                throw new RuntimeException('Somente administradores podem alterar a política de e-mails.');
            }
            if($action==='prospector_mail_intel_scan'){
                $done=adm_prospector_mail_intel_cycle(20);
                adm_flash('success','Mail Intelligence: '.(int)($done['processed']??0)
                    .' analisados; '.(int)($done['review']??0).' para revisão; '
                    .(int)($done['blocked']??0).' bloqueio(s) técnicos. Nenhum e-mail enviado.');
                header('Location: '.adm_url('prospector-guardian').'#mail-intelligence'); exit;
            }
            if($action==='prospector_mail_intel_settings'){
                adm_prospector_mail_intel_settings_save(
                    (string)($_POST['enabled']??'')==='1',(int)($_POST['batch_size']??25)
                );
                adm_flash('success','Mail Intelligence atualizado. A proteção de envio não foi alterada.');
                header('Location: '.adm_url('prospector-guardian').'#mail-intelligence'); exit;
            }
            if($action==='prospector_verifalia_save'){
                $enable=(string)($_POST['verifalia_enabled']??'')==='1';
                adm_prospector_verifalia_save(
                    $enable,(string)($_POST['verifalia_username']??''),
                    (string)($_POST['verifalia_password']??''),
                    (int)($_POST['verifalia_daily_cap']??20)
                );
                adm_flash('success',$enable
                    ?'Verifalia ativada como validador principal com créditos diários gratuitos. O Guardião mantém todas as proteções; ZeroBounce não será acionado enquanto Verifalia estiver ativa.'
                    :'Verifalia desativada. Configuração e histórico preservados; não houve envio SMTP.');
                header('Location: '.adm_url('prospector-guardian').'#verifalia-config');exit;
            }
            if($action==='prospector_verifalia_balance'){
                $balance=adm_prospector_verifalia_check_balance_now();
                adm_flash(!empty($balance['ok'])?'success':'warning',
                    !empty($balance['ok'])
                        ?'Saldo Verifalia: '.number_format((float)$balance['free_credits'],1,',','.')
                          .' créditos gratuitos; renovação em '.(string)($balance['reset_in']?:'horário não informado').'. Nenhum e-mail enviado.'
                        :'Não foi possível consultar créditos gratuitos com este usuário. Confira as permissões credits:read e as credenciais; nenhuma validação foi disparada.');
                header('Location: '.adm_url('prospector-guardian').'#verifalia-config');exit;
            }
            if($action==='prospector_email_verifier_save'){
                $enabled=(string)($_POST['enabled']??'')==='1';
                adm_prospector_email_verifier_save(
                    $enabled,(string)($_POST['api_key']??''),(int)($_POST['daily_cap']??5)
                );
                adm_flash('success',$enabled
                    ?'Verificação profissional ativada com limite diário. Endereços são enviados à ZeroBounce em pequenos lotes; SMTP continua pausado até liberação do provedor.'
                    :'Verificação profissional desativada. Nenhum novo dado será enviado à ZeroBounce.');
            }elseif($action==='prospector_email_hygiene_scan'){
                $result=adm_prospector_email_backfill(40);
                adm_flash('success','Peneira concluída: '.(int)$result['processed'].' avaliados; '.(int)($result['invalid']??0).' inválidos bloqueados; '.(int)($result['review']??0).' aguardando confirmação. Nenhum contato apagado ou e-mail enviado.');
            }elseif($action==='prospector_email_hygiene_pause'){
                $pause=(string)($_POST['pause']??'1')==='1';
                if(!$pause && (string)($_POST['provider_released']??'')!=='1'){
                    throw new RuntimeException('Confirme a liberação formal do envio pelo provedor.');
                }
                adm_set_setting('prospector_email_safety_paused',$pause,'bool');
                adm_audit('prospector_email_safety_pause','setting','prospector_email_safety_paused',['paused'=>$pause]);
                adm_flash('success',$pause
                    ?'Envios da prospecção pausados imediatamente; recebimento e análises continuam.'
                    :'Pausa administrativa retirada. Endereços não confirmados, inválidos ou suprimidos continuam bloqueados.');
            }elseif($action==='prospector_email_hygiene_import'){
                $result=adm_prospector_email_import_hard_bounces((string)($_POST['emails']??''));
                adm_flash('success','HostGator: '.(int)$result['blocked'].' e-mail(s) bloqueados pela lista de supressão; '.(int)$result['ignored'].' entrada(s) ignoradas. Nenhum lead excluído.');
            }else{
                $email=trim((string)($_POST['email']??''));
                $decision=(string)($_POST['decision']??'');
                $result=adm_prospector_email_hygiene_decide($email,$decision,(string)($_POST['evidence']??''));
                adm_flash('success',$decision==='confirmed'
                    ?'Confirmação manual registrada com evidência. A entrega SMTP continua sujeita à liberação global do provedor.'
                    :'Endereço bloqueado e histórico preservado.');
            }
            header('Location: '.adm_url('prospector-guardian').'#higiene-emails'); exit;
        }

        if($action==='prospector_email_global_limit_save'){
            if(!in_array(strtolower((string)(adm_user()['role']??'')),['administrator','admin','superadmin','owner'],true)){
                throw new RuntimeException('Somente administradores podem alterar o limite conjunto de e-mails.');
            }
            $raw=trim((string)($_POST['global_limit']??''));
            if(!preg_match('/^[0-9]{1,3}$/D',$raw) || (int)$raw<1 || (int)$raw>100){
                throw new InvalidArgumentException('Informe um limite geral de 1 a 100 e-mails por 24 horas.');
            }
            adm_prospector_email_global_set_daily_limit((int)$raw);
            adm_flash('success','Limite geral da prospecção ajustado para '.(int)$raw.' e-mails nas últimas 24h, somando todas as caixas. Histórico e pausa de segurança preservados.');
            header('Location: '.adm_url('prospector-email').'#limite-envios'); exit;
        }

        if($action==='prospector_email_limit_save'){
            if(!function_exists('adm_prospector_email_sender_set_daily_limit')) throw new RuntimeException('Controle do limite de e-mails indisponível.');
            $rawLimit=trim((string)($_POST['daily_limit']??''));
            if(!preg_match('/^[0-9]{1,3}$/D',$rawLimit)) throw new InvalidArgumentException('Informe uma quantidade inteira entre 1 e 100.');
            $dailyLimit=(int)$rawLimit;
            adm_prospector_email_sender_set_daily_limit($dailyLimit);
            adm_flash('success','Limite individual atualizado para '.$dailyLimit.' e-mails por remetente / 24h (teto 100). Limite geral e Guardião preservados.');
            header('Location: '.adm_url('prospector-email').'#limite-envios'); exit;
        }

        if($action==='prospector_email_sender_add'){
            throw new RuntimeException('Utilize o cadastro completo de contas SMTP/IMAP no agente E-mails.');
        }
        if($action==='prospector_email_sender_save'){
            $saved=adm_prospector_mail_account_save($_POST);
            adm_flash('success','Configurações de '.(string)$saved['email'].' salvas. A conta está pausada até testar SMTP/IMAP e ativar manualmente.');
            header('Location: '.adm_url('prospector-email').'#caixas'); exit;
        }
        if($action==='prospector_email_sender_test'){
            $senderId=(int)($_POST['sender_id']??0);
            $protocol=(string)($_POST['protocol']??'');
            adm_prospector_mail_account_test($senderId,$protocol);
            adm_flash('success','Autenticação '.strtoupper($protocol).' validada. Nenhuma mensagem foi enviada.');
            header('Location: '.adm_url('prospector-email').'#caixas'); exit;
        }

        if($action==='prospector_smtp_self_test_send'){
            $senderId=(int)($_POST['sender_id']??0);
            $destination=trim((string)($_POST['recipient']??''));
            $confirmed=(string)($_POST['confirm_test']??'0')==='1';
            $result=adm_prospector_smtp_test_send($senderId,$destination,$confirmed);
            adm_flash('success','Teste SMTP aceito pelo servidor: '.(string)$result['sender'].' → '
                .(string)$result['recipient'].'. Abra a caixa de destino para confirmar o recebimento. A fila de prospecção continua bloqueada.');
            header('Location: '.adm_url('prospector-email').'#teste-smtp-real');exit;
        }

        if($action==='prospector_email_sender_toggle'){
            if(!function_exists('adm_prospector_email_sender_set_active')) throw new RuntimeException('Controle de remetentes indisponível.');
            $senderId=(int)($_POST['sender_id']??0);
            $active=(string)($_POST['sender_active']??'0')==='1';
            adm_prospector_email_sender_set_active($senderId,$active);
            adm_flash('success',$active?'Remetente ativado.':'Remetente pausado.');
            header('Location: '.adm_url('prospector-email')); exit;
        }

        if($action==='radar_autopilot_save'){
            $saved=adm_radar_autopilot_save_settings($_POST);
            adm_flash('success','Full Autopilot atualizado: Radar '.(int)$saved['radar_daily_cap'].'/dia · Imagens '.(int)$saved['image_daily_cap'].'/dia · Vídeos '.(int)$saved['video_daily_cap'].'/dia · Gate ≥ '.(int)$saved['editorial_quality_min_score'].'/100.');
            header('Location: '.adm_url('radar').'#full-autopilot-config'); exit;
        }

        // Video Factory server-side fallback: manual actions must work even if Admin JS is stale or blocked.
        if($action==='radar_video_reset'){
            $slug=trim((string)($_POST['slug']??''));
            $r=adm_radar_video_reset_slug($slug);
            adm_flash('success',(string)($r['message']??'Processo resetado.'));
            header('Location: '.adm_url('radar')); exit;
        }
        if($action==='radar_video_reset_generate'){
            $slug=trim((string)($_POST['slug']??''));
            $r=adm_radar_video_reset_and_dispatch($slug);
            adm_flash('success',(string)($r['message']??'Processo resetado e render enviado.'));
            header('Location: '.adm_url('radar')); exit;
        }
        if($action==='radar_video_retry_failed'){
            $slug=trim((string)($_POST['slug']??''));
            $r=adm_radar_video_retry_slug($slug);
            adm_flash('success',(string)($r['message']??'Retry enviado ao GitHub Actions.'));
            header('Location: '.adm_url('radar')); exit;
        }
        if($action==='radar_video_generate_pending'){
            $cap=adm_radar_video_capability();
            if((string)($cap['provider']??'')==='github_actions'&&function_exists('adm_radar_video_manual_dispatch_pending')){
                $r=adm_radar_video_manual_dispatch_pending();
                adm_flash('success',(string)($r['message']??'Render enviado ao GitHub Actions.'));
            }else{
                $limit=(int)($_POST['limit']??1);
                $r=adm_radar_video_queue_pending($limit);
                $first=(int)($r['job_ids'][0]??0);
                $awake=$first>0&&function_exists('adm_operation_wake_worker')?adm_operation_wake_worker($first):false;
                adm_flash('success',(int)($r['queued']??0).' vídeo(s) enviado(s) à Video Factory'.($awake?' e Worker acionado.':'.'));
            }
            header('Location: '.adm_url('radar')); exit;
        }
        if(in_array($action,['radar_video_executor_save','radar_video_executor_check'],true)){
            if($action==='radar_video_executor_save'){
                adm_github_executor_save('radar_video',$_POST);
                adm_flash('success','Executor de vídeo salvo separadamente do Deploy Center.');
            }else{
                adm_github_executor_check('radar_video');
                adm_flash('success','Workflow de vídeo encontrado e ativo. Nenhum render foi iniciado.');
            }
            header('Location: '.adm_url('radar'));exit;
        }
        if($action==='radar_video_sync_remote'){
            $r=adm_radar_video_github_poll_pending(3);
            adm_flash('success','Video Factory GitHub: '.(int)$r['ready'].' pronto(s), '.(int)$r['waiting'].' aguardando, '.(int)$r['failed'].' falha(s).');
            header('Location: '.adm_url('radar')); exit;
        }
        if(str_starts_with($action,'site_intelligence_')) adm_site_intelligence_handle_post_action($action);
        if(str_starts_with($action,'analytics_')) adm_analytics_handle_post_action($action);
        if(str_starts_with($action,'google_ads_')) adm_ads_handle_post_action($action);
        if(str_starts_with($action,'iops_')) adm_iops_handle_post_action($action);
        if(str_starts_with($action,'social_media_')) adm_social_media_handle_post_action($action);
        if(str_starts_with($action,'social_image_')) adm_social_image_autopilot_handle_post_action($action);
        if(str_starts_with($action,'social_youtube_')) adm_social_youtube_handle_post_action($action);
        if(str_starts_with($action,'social_')) adm_social_handle_post_action($action);
        if($action==='save_integrations'){
            foreach([['gtm','Google Tag Manager'],['ga4','Google Analytics 4'],['google_ads','Google Ads']] as [$slug,$name]){
                $id=trim((string)($_POST[$slug.'_id']??'')); $enabled=!empty($_POST[$slug.'_enabled']); adm_save_integration($slug,$name,$enabled,['id'=>$id]);
            }
            $model=trim((string)($_POST['gemini_model']??'gemini-3.5-flash-lite')); $key=trim((string)($_POST['gemini_key']??'')); adm_save_integration('gemini','Gemini API',!empty($_POST['gemini_enabled']),['model'=>$model],$key?:null);
            $cfAccount=trim((string)($_POST['cloudflare_ai_account_id']??'')); $cfModel=trim((string)($_POST['cloudflare_ai_model']??'@cf/black-forest-labs/flux-1-schnell')); $cfKey=trim((string)($_POST['cloudflare_ai_key']??'')); adm_save_integration('cloudflare_ai','Cloudflare Workers AI',!empty($_POST['cloudflare_ai_enabled']),['account_id'=>$cfAccount,'model'=>$cfModel],$cfKey?:null); if($cfModel!=='') adm_set_setting('radar_image_model_cf',$cfModel); if(!empty($_POST['cloudflare_ai_enabled']) && $cfAccount!=='') adm_set_setting('radar_image_provider','cloudflare');
            $pollModel=trim((string)($_POST['pollinations_image_model']??'flux'))?:'flux'; $pollKey=trim((string)($_POST['pollinations_image_key']??'')); adm_save_integration('pollinations_image','Pollinations Image',!empty($_POST['pollinations_image_enabled']),['model'=>$pollModel,'zero_cost_only'=>true],$pollKey?:null); adm_set_setting('radar_image_model_pollinations',$pollModel);
            $hfModel=trim((string)($_POST['huggingface_image_model']??'black-forest-labs/FLUX.1-schnell')); $hfKey=trim((string)($_POST['huggingface_image_key']??'')); adm_save_integration('huggingface_image','Hugging Face Image',!empty($_POST['huggingface_image_enabled']),['model'=>$hfModel],$hfKey?:null); if($hfModel!=='') adm_set_setting('radar_image_model_hf',$hfModel);
            $hordeExisting=adm_integration('aihorde_image'); adm_save_integration('aihorde_image','AI Horde Image',false,['model'=>(string)($hordeExisting['config']['model']??''),'legacy_only'=>true,'disabled_reason'=>'Substituído pelo Image Router v4.10.39.'],null);
            adm_audit('integrations_saved','system'); adm_flash('success','Integrações salvas com sucesso.'); header('Location: '.adm_url('integrations')); exit;
        }
        if($action==='save_google_business_oauth'){
            $companyId=(int)($_POST['company_id']??0);
            adm_gbp_save_oauth((string)($_POST['gbp_client_id']??''),(string)($_POST['gbp_client_secret']??''));
            adm_audit('gbp_oauth_settings_saved','integration','google_business',['company_id'=>$companyId]);
            adm_flash('success','OAuth do Google Business salvo com sucesso.');
            header('Location: '.adm_url('google-business',['company'=>$companyId])); exit;
        }
        if($action==='gbp_add_company'){
            $companyId=adm_gbp_company_create((string)($_POST['gbp_company_name']??''),(string)($_POST['gbp_connection_mode']??'COTATIVA_MANAGED'));
            adm_audit('gbp_company_created','google_business_company',(string)$companyId);
            adm_flash('success','Empresa adicionada à central Google Business.');
            header('Location: '.adm_url('google-business',['company'=>$companyId])); exit;
        }
        if($action==='gbp_sync'){
            $companyId=(int)($_POST['company_id']??0);
            $result=adm_gbp_sync($companyId);
            adm_flash('success','Google Business sincronizado: '.(int)$result['accounts'].' conta(s) e '.(int)$result['locations'].' localização(ões).');
            header('Location: '.adm_url('google-business',['company'=>$companyId])); exit;
        }
        if($action==='gbp_set_primary_location'){
            $companyId=(int)($_POST['company_id']??0);
            adm_gbp_set_primary_location($companyId,(int)($_POST['location_id']??0));
            adm_flash('success','Localização principal atualizada.');
            header('Location: '.adm_url('google-business',['company'=>$companyId])); exit;
        }
        if($action==='gbp_disconnect'){
            $companyId=(int)($_POST['company_id']??0);
            adm_gbp_disconnect($companyId);
            adm_flash('success','Empresa desconectada do Google Business.');
            header('Location: '.adm_url('google-business',['company'=>$companyId])); exit;
        }
        if($action==='test_gemini'){
            $r=adm_gemini_test(); adm_flash($r['ok']?'success':'error',$r['message'].(!empty($r['detail'])?' · '.$r['detail']:'')); adm_audit('gemini_test','integration','gemini',['ok'=>$r['ok']]); header('Location: '.adm_url('gemini')); exit;
        }
        if($action==='save_ai_router'){
            $strategy=(string)($_POST['ai_router_strategy']??'automatic');
            if(!in_array($strategy,['automatic','economical','quality'],true)) $strategy='automatic';
            $catalog=adm_ai_router_catalog(); $models=[];
            foreach($catalog as $id=>$meta){
                $models[$id]=[
                    'enabled'=>!empty($_POST['ai_model_enabled'][$id]),
                    'daily_limit'=>max(0,min(100000,(int)($_POST['ai_model_limit'][$id]??0))),
                ];
            }
            adm_set_setting('ai_router_enabled',!empty($_POST['ai_router_enabled']),'bool');
            adm_set_setting('ai_router_strategy',$strategy);
            adm_set_setting('ai_router_models',$models,'json');
            adm_audit('ai_router_settings_saved','ai_router','gemini',['enabled'=>!empty($_POST['ai_router_enabled']),'strategy'=>$strategy,'models'=>$models]);
            adm_flash('success','Central de IA atualizada. O roteador usará as novas regras nas próximas chamadas.');
            header('Location: '.adm_url('gemini')); exit;
        }
        if($action==='test_ai_router_model'){
            $model=trim((string)($_POST['model']??''));
            if(!isset(adm_ai_router_catalog()[$model])) throw new RuntimeException('Modelo não reconhecido pelo roteador.');
            $r=adm_gemini_test(null,$model);
            $detail=!empty($r['detail'])?' · '.mb_substr((string)$r['detail'],0,120):'';
            adm_audit('ai_router_model_test','ai_router',$model,['ok'=>(bool)($r['ok']??false),'code'=>(int)($r['code']??0)]);
            adm_flash(!empty($r['ok'])?'success':'error',(!empty($r['ok'])?'Modelo disponível: ':'Falha no modelo: ').$model.$detail.(empty($r['ok'])?' · '.(string)($r['message']??''):''));
            header('Location: '.adm_url('gemini')); exit;
        }
        if($action==='clear_ai_router_cooldown'){
            $model=trim((string)($_POST['model']??''));
            if(!isset(adm_ai_router_catalog()[$model])) throw new RuntimeException('Modelo não reconhecido pelo roteador.');
            adm_ai_router_clear_cooldown($model);
            adm_audit('ai_router_cooldown_cleared','ai_router',$model);
            adm_flash('success','Cooldown liberado para '.$model.'.');
            header('Location: '.adm_url('gemini')); exit;
        }
        if($action==='test_ai_router_all'){
            $cfg=adm_ai_router_settings();$ok=0;$fail=0;$parts=[];
            foreach($cfg['models'] as $model=>$mcfg){
                if(empty($mcfg['enabled'])) continue;
                $r=adm_gemini_test(null,$model);
                if(!empty($r['ok'])){$ok++;$parts[]=$model.' OK';}else{$fail++;$parts[]=$model.' falhou';}
            }
            adm_audit('ai_router_all_models_tested','ai_router','gemini',['ok'=>$ok,'fail'=>$fail]);
            adm_flash($fail===0?'success':'error','Teste dos modelos: '.$ok.' disponíveis, '.$fail.' com falha. '.implode(' · ',$parts));
            header('Location: '.adm_url('gemini')); exit;
        }
        if($action==='save_segment'){
            $id=(int)($_POST['id']??0); $fields=['name','category','objective','hero_subtitle','challenge_copy','opportunity_copy','strategy_copy','cta_line','status'];
            $vals=[]; foreach($fields as $f)$vals[$f]=trim((string)($_POST[$f]??'')); $indexable=!empty($_POST['indexable'])?1:0;
            $st=adm_db()->prepare('SELECT payload_json FROM segments WHERE id=?');$st->execute([$id]);$old=$st->fetch(); $payload=json_decode((string)($old['payload_json']??'{}'),true)?:[];
            foreach($vals as $k=>$v)$payload[$k]=$v; $payload['indexable']=(bool)$indexable;
            $hash=hash('sha256',implode('|',[$vals['hero_subtitle'],$vals['challenge_copy'],$vals['opportunity_copy'],$vals['strategy_copy']]));
            adm_db()->prepare('UPDATE segments SET name=?,category=?,objective=?,hero_subtitle=?,challenge_copy=?,opportunity_copy=?,strategy_copy=?,cta_line=?,status=?,indexable=?,payload_json=?,content_hash=?,updated_at=NOW() WHERE id=?')->execute([$vals['name'],$vals['category'],$vals['objective'],$vals['hero_subtitle'],$vals['challenge_copy'],$vals['opportunity_copy'],$vals['strategy_copy'],$vals['cta_line'],$vals['status'],$indexable,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$hash,$id]);
            adm_sitemap_rebuild_if_changed();
            if(function_exists('adm_autopilot_resolve_segment_manual_edit')) adm_autopilot_resolve_segment_manual_edit($id);
            adm_audit('segment_updated','segment',(string)$id); adm_flash('success','Segmento atualizado. Se havia exceção manual do Autopilot, ela foi encerrada e a página voltou ao acompanhamento automático.'); header('Location: '.adm_url('segment-edit',['id'=>$id])); exit;
        }
        if($action==='save_search_console_config'){
            $d=adm_sc_data(); $cfg=$d['config']; $sec=$d['secret'];
            $cfg['client_id']=trim((string)($_POST['sc_client_id']??'')); $cfg['site_url']=trim((string)($_POST['sc_site_url']??'sc-domain:cotativa.com')); $cfg['auth_method']='oauth';
            $cs=trim((string)($_POST['sc_client_secret']??'')); if($cs!=='')$sec['client_secret']=$cs;
            adm_sc_save($cfg,$sec,true); adm_audit('search_console_config_saved','integration','search_console'); adm_flash('success','Configuração do Search Console salva.'); header('Location: '.adm_url('search-console')); exit;
        }
        if($action==='save_search_console_service_account'){
            if(empty($_FILES['sc_service_account_json']) || !is_array($_FILES['sc_service_account_json'])) throw new RuntimeException('Selecione o arquivo JSON da conta de serviço.');
            $up=$_FILES['sc_service_account_json'];
            $err=(int)($up['error']??UPLOAD_ERR_NO_FILE);
            if($err!==UPLOAD_ERR_OK) throw new RuntimeException('Falha no upload do JSON da conta de serviço. Código: '.$err);
            if((int)($up['size']??0)>200000) throw new RuntimeException('O arquivo JSON da conta de serviço é maior que o esperado.');
            $raw=@file_get_contents((string)$up['tmp_name']);
            if(!is_string($raw)||$raw==='') throw new RuntimeException('Não foi possível ler o JSON da conta de serviço.');
            $sa=json_decode($raw,true);
            if(!is_array($sa)) throw new RuntimeException('JSON da conta de serviço inválido.');
            foreach(['type','project_id','private_key','client_email','token_uri'] as $k) if(empty($sa[$k])) throw new RuntimeException('JSON incompleto: campo '.$k.' ausente.');
            if((string)$sa['type']!=='service_account') throw new RuntimeException('O arquivo enviado não é uma conta de serviço do Google.');

            $d=adm_sc_data(); $cfg=$d['config']; $sec=$d['secret'];
            $cfg['auth_method']='service_account';
            $cfg['service_account_email']=(string)$sa['client_email'];
            $site=trim((string)($_POST['sc_site_url']??($cfg['site_url']??'sc-domain:cotativa.com')));
            if($site!=='') $cfg['site_url']=$site;
            $sec['service_account']=[
                'type'=>'service_account',
                'project_id'=>(string)$sa['project_id'],
                'private_key_id'=>(string)($sa['private_key_id']??''),
                'private_key'=>(string)$sa['private_key'],
                'client_email'=>(string)$sa['client_email'],
                'client_id'=>(string)($sa['client_id']??''),
                'auth_uri'=>(string)($sa['auth_uri']??'https://accounts.google.com/o/oauth2/auth'),
                'token_uri'=>(string)$sa['token_uri'],
            ];
            unset($sec['sa_access_token'],$sec['sa_expires_at']);
            adm_sc_save($cfg,$sec,true);
            adm_audit('search_console_service_account_saved','integration','search_console',['project_id'=>$sa['project_id'],'client_email'=>$sa['client_email']]);
            adm_flash('success','Conta de serviço salva com segurança. Agora conceda acesso no Search Console para: '.$sa['client_email']);
            header('Location: '.adm_url('search-console')); exit;
        }
        if($action==='test_search_console_access'){
            $r=adm_sc_test_access();
            adm_audit('search_console_access_test','integration','search_console',['method'=>$r['auth_method'],'site'=>$r['site'],'permission'=>$r['permission']]);
            adm_flash('success','Acesso confirmado em '.$r['site'].' · permissão '.$r['permission'].'.');
            header('Location: '.adm_url('search-console')); exit;
        }
        if($action==='save_geo_crawlers'){
            $catalog=adm_geo_crawler_catalog();$rules=[];
            foreach($catalog as $agent=>$meta){
                $state=(string)($_POST['geo_crawler_rule'][$agent]??'inherit');
                if(!in_array($state,['allow','block','inherit'],true)) $state='inherit';
                $rules[$agent]=$state;
            }
            $r=adm_geo_apply_robots($rules);
            adm_audit('geo_crawlers_saved','geo','robots',['rules'=>$rules]);
            adm_flash('success','Regras de crawlers de IA aplicadas ao robots.txt sem alterar os demais blocos.');
            header('Location: '.adm_url('ai-visibility')); exit;
        }
        if($action==='test_geo_crawlers'){
            $r=adm_geo_test_crawlers();$ok=0;$fail=0;
            foreach($r as $row){if(!empty($row['ok']))$ok++;else$fail++;}
            adm_audit('geo_crawlers_tested','geo','crawlers',['ok'=>$ok,'fail'=>$fail]);
            adm_flash($fail===0?'success':'error','Teste de acesso: '.$ok.' crawlers responderam, '.$fail.' com falha.');
            header('Location: '.adm_url('ai-visibility')); exit;
        }
        if($action==='generate_llms'){
            $r=adm_geo_generate_llms(true);
            adm_set_setting('geo_llms_source_hash',adm_geo_llms_source_hash());
            adm_audit('geo_llms_generated','geo','llms',['count'=>$r['count']??0]);
            adm_flash('success','llms.txt e llms-full.txt gerados com '.(int)($r['count']??0).' URLs públicas.');
            header('Location: '.adm_url('ai-visibility')); exit;
        }
        if($action==='run_geo_audit'){
            $r=adm_geo_run_readiness_audit();
            adm_audit('geo_readiness_audit','geo','pages',$r);
            adm_flash('success','AI Readiness auditado: '.$r['pages'].' páginas · média '.$r['average'].'/100.');
            header('Location: '.adm_url('ai-visibility')); exit;
        }
        if($action==='save_geo_settings'){
            adm_set_setting('geo_llms_auto',!empty($_POST['geo_llms_auto']),'bool');
            adm_set_setting('geo_auto_audit',!empty($_POST['geo_auto_audit']),'bool');
            adm_set_setting('geo_audit_interval_hours',max(1,min(168,(int)($_POST['geo_audit_interval_hours']??12))),'int');
            adm_audit('geo_settings_saved','geo','settings');
            adm_flash('success','Automação de visibilidade IA atualizada.');
            header('Location: '.adm_url('ai-visibility')); exit;
        }
        if($action==='rebuild_sitemap'){
            $r=adm_sitemap_rebuild(true,'manual');
            $guardian=adm_sitemap_guardian_run(true,false,'manual');
            adm_audit('sitemap_rebuilt','sitemap','index',[
                'total'=>$r['total']??0,
                'files'=>$r['files']??0,
                'guardian_submitted'=>!empty($guardian['submitted']),
                'index_hash'=>$r['index_hash']??'',
            ]);
            adm_flash('success','Sitemap atualizado: '.(int)($r['total']??0).' URLs. '.(!empty($guardian['submitted'])?'Guardian também enviou a nova versão ao Google.':'Guardian verificará/sincronizará automaticamente.'));
            header('Location: '.adm_url('sitemap')); exit;
        }
        if($action==='save_sitemap_settings'){
            adm_set_setting('sitemap_auto_rebuild',!empty($_POST['sitemap_auto_rebuild']),'bool');
            adm_set_setting('sitemap_google_auto_sync',!empty($_POST['sitemap_google_auto_sync']),'bool');
            adm_set_setting('sitemap_google_guardian_enabled',!empty($_POST['sitemap_google_guardian_enabled']),'bool');
            adm_set_setting('sitemap_google_sync_interval_hours',max(1,min(48,(int)($_POST['sitemap_google_sync_interval_hours']??6))),'int');
            adm_set_setting('sitemap_google_submit_cooldown_minutes',max(15,min(1440,(int)($_POST['sitemap_google_submit_cooldown_minutes']??60))),'int');
            adm_audit('sitemap_settings_saved','sitemap','settings',[
                'auto_rebuild'=>!empty($_POST['sitemap_auto_rebuild']),
                'google_auto_sync'=>!empty($_POST['sitemap_google_auto_sync']),
                'guardian'=>!empty($_POST['sitemap_google_guardian_enabled']),
            ]);
            adm_flash('success','Configurações do Sitemap Guardian atualizadas.');
            header('Location: '.adm_url('sitemap')); exit;
        }
        if($action==='submit_sitemap_google'){
            $r=adm_sitemap_rebuild(false,'manual-submit');
            $guardian=adm_sitemap_guardian_run(true,true,'manual-submit');
            $url=adm_sitemap_public_url('sitemap.xml');
            adm_audit('sitemap_submitted_google','sitemap',$url,[
                'submitted'=>!empty($guardian['submitted']),
                'reason'=>$guardian['submit_reason']??'manual_force',
                'hash'=>$guardian['local_hash']??'',
            ]);
            if(!empty($guardian['error'])) adm_flash('error','Guardian não conseguiu enviar: '.(string)$guardian['error']);
            else adm_flash('success','Sitemap enviado ao Google e vinculado à versão local atual.');
            header('Location: '.adm_url('sitemap')); exit;
        }
        if($action==='sync_sitemap_google'){
            $guardian=adm_sitemap_guardian_run(true,false,'manual-status');
            $url=adm_sitemap_public_url('sitemap.xml');
            adm_audit('sitemap_google_status_synced','sitemap',$url,[
                'submitted'=>!empty($guardian['submitted']),
                'status_checked'=>!empty($guardian['status_checked']),
                'reason'=>$guardian['submit_reason']??'',
            ]);
            if(!empty($guardian['error'])) adm_flash('error','Falha na verificação do Search Console: '.(string)$guardian['error']);
            elseif(!empty($guardian['submitted'])) adm_flash('success','Guardian detectou divergência e enviou automaticamente a versão atual ao Google.');
            else adm_flash('success','Sitemap local e Search Console verificados.');
            header('Location: '.adm_url('sitemap')); exit;
        }
        if($action==='search_console_sync'){
            $r=adm_sc_sync(28); adm_audit('search_console_synced','integration','search_console',$r); adm_flash('success','Search Console sincronizado: '.$r['rows'].' páginas com dados de desempenho.'); header('Location: '.adm_url('search-console')); exit;
        }
        if($action==='queue_url_inspections'){
            $ids=adm_db()->query("SELECT id FROM pages WHERE page_type='segment' AND status='published' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN); $check=adm_db()->prepare("SELECT COUNT(*) FROM jobs WHERE type='url_inspection' AND status IN ('pending','retry','processing') AND payload_json LIKE ?"); $ins=adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,created_at,updated_at) VALUES('url_inspection',?,'pending',30,0,3,NOW(),NOW(),NOW())");$n=0;
            foreach($ids as $id){$check->execute(['%\"page_id\":'.(int)$id.'%']);if((int)$check->fetchColumn()>0)continue;$ins->execute([json_encode(['page_id'=>(int)$id])]);$n++;}
            adm_flash('success',$n.' inspeções de URL adicionadas à fila.'); header('Location: '.adm_url('jobs')); exit;
        }
        if($action==='refresh_indexation_intelligence'){
            $r=adm_indexation_intelligence_refresh(true);
            adm_audit('indexation_intelligence_refreshed','indexation','segments',$r);
            adm_flash('success',($r['indexed']??0).' indexada(s) · '.($r['waiting_google']??0).' aguardando Google · '.($r['low_discovery']??0).' pouco descoberta(s) · '.($r['technical_issue']??0).' problema(s) técnico(s) · '.($r['queued']??0).' inspeção(ões) enfileirada(s).');
            header('Location: '.adm_url('indexation')); exit;
        }
        if($action==='refresh_discovery_boost'){
            $r=adm_discovery_boost_refresh(true);
            adm_audit('discovery_boost_refreshed','indexation','segments',$r);
            adm_flash('success',($r['created']??0).' novo(s) caminho(s) forte(s) · '.($r['reinforced']??0).' página(s) com fonte indexada · '.($r['hub_candidates']??0).' candidata(s) a hub.');
            header('Location: '.adm_url('indexation')); exit;
        }
        if($action==='force_indexation_inspection'){
            $pageId=(int)($_POST['page_id']??0); if(!$pageId) throw new RuntimeException('Página inválida.');
            $queued=adm_autopilot_queue_inspection($pageId,true);
            adm_audit('indexation_force_inspection','page',(string)$pageId,['queued'=>$queued]);
            adm_flash($queued?'success':'error',$queued?'Inspeção adicionada à fila.':'Já existe uma inspeção ativa para esta URL.');
            header('Location: '.adm_url('indexation',['detail'=>$pageId])); exit;
        }
        if($action==='run_local_seo_audit'){
            $r=adm_run_local_seo_audit(); adm_audit('seo_local_audit','seo','segments',$r); adm_flash('success','Auditoria local concluída em '.$r['total'].' segmentos sem consumir Gemini.'); header('Location: '.adm_url('seo')); exit;
        }
        if($action==='queue_gemini_segment'){
            $slug=trim((string)($_POST['segment_slug']??''));
            $st=adm_db()->prepare('SELECT id FROM segments WHERE slug=?');
            $st->execute([$slug]);$id=(int)$st->fetchColumn();
            if(!$id)throw new RuntimeException('Segmento não encontrado.');
            if(adm_seo_suggestion_has_review($id))
                throw new RuntimeException('Este nicho já possui uma sugestão SEO ou revisão em geração. Consulte o histórico no painel de sugestões; não será consumida nova cota Gemini.');
            $queued=adm_autopilot_enqueue_segment_job('gemini_segment_review',$id,60,['reason'=>'manual_seo']);
            adm_flash($queued?'success':'warning',$queued?'Nicho enviado para a fila Gemini.':'Este nicho já possui uma revisão Gemini na fila.');
            header('Location: '.adm_url('seo'));exit;
        }
        if($action==='queue_top_gemini'){
            $rows=adm_latest_seo_rows(10);
            $find=adm_db()->prepare('SELECT id FROM segments WHERE slug=?');
            $n=0;$skipped=0;
            foreach($rows as $row){
                $find->execute([(string)($row['entity_slug']??'')]);
                $id=(int)$find->fetchColumn();
                if($id<=0||adm_seo_suggestion_has_review($id)){$skipped++;continue;}
                if(adm_autopilot_enqueue_segment_job('gemini_segment_review',$id,60,['reason'=>'manual_top_seo']))$n++;
                else $skipped++;
            }
            adm_flash('success',$n.' nicho(s) novo(s) enfileirado(s); '.$skipped.' repetição(ões) ignorada(s), sem gastar Gemini.');
            header('Location: '.adm_url('jobs'));exit;
        }
        if($action==='review_ai_suggestion'){
            $id=(int)($_POST['id']??0);
            $decision=(string)($_POST['decision']??'');
            if($id<=0||!in_array($decision,['approved','rejected'],true))
                throw new RuntimeException('Decisão ou sugestão inválida.');
            $db=adm_db();
            $db->beginTransaction();
            try{
                $st=$db->prepare("SELECT id,segment_id,status FROM ai_suggestions WHERE id=? FOR UPDATE");
                $st->execute([$id]);$suggestion=$st->fetch();
                if(!$suggestion)throw new RuntimeException('Sugestão não encontrada.');
                if((string)$suggestion['status']!=='pending')
                    throw new RuntimeException('Esta sugestão já foi revisada.');
                $segmentId=(int)($suggestion['segment_id']??0);
                if($decision==='approved'&&$segmentId>0){
                    // Serialize concurrent review decisions for this niche.
                    $lock=$db->prepare('SELECT id FROM segments WHERE id=? FOR UPDATE');
                    $lock->execute([$segmentId]);$lock->fetchColumn();
                    $check=$db->prepare("SELECT COUNT(*) FROM ai_suggestions WHERE segment_id=?
                        AND suggestion_type='seo_review' AND status='approved' AND id<>?");
                    $check->execute([$segmentId,$id]);
                    if((int)$check->fetchColumn()>0)
                        throw new RuntimeException('Este nicho já possui sugestão aprovada. Consulte as versões históricas antes de revisar outra.');
                }
                $update=$db->prepare("UPDATE ai_suggestions SET status=?,reviewed_at=NOW(),reviewed_by=?
                    WHERE id=? AND status='pending'");
                $update->execute([$decision,adm_user()['id']??null,$id]);
                if($update->rowCount()!==1)throw new RuntimeException('Sugestão alterada por outra sessão; atualize a página.');
                $db->commit();
            }catch(Throwable $e){
                if($db->inTransaction())$db->rollBack();
                throw $e;
            }
            adm_audit('ai_suggestion_'.$decision,'ai_suggestion',(string)$id);
            adm_flash('success','Sugestão '.($decision==='approved'?'aprovada':'rejeitada').'; histórico do nicho preservado.');
            header('Location: '.adm_url('ai-suggestions'));exit;
        }
        if($action==='save_editorial_settings'){
            adm_set_setting('editorial_auto_enabled',!empty($_POST['editorial_auto_enabled']),'bool');
            adm_set_setting('editorial_auto_publish_enabled',!empty($_POST['editorial_auto_publish_enabled']),'bool');
            adm_set_setting('editorial_auto_publish_batch',max(1,min(20,(int)($_POST['editorial_auto_publish_batch']??5))),'int');
            adm_set_setting('editorial_queue_target',max(2,min(30,(int)($_POST['editorial_queue_target']??10))),'int');
            adm_set_setting('editorial_similarity_threshold',max(5,min(95,(int)($_POST['editorial_similarity_threshold']??42))),'int');
            adm_audit('editorial_settings_saved','editorial'); adm_flash('success','Configurações do Motor Editorial atualizadas.'); header('Location: '.adm_url('editorial-engine')); exit;
        }
        if($action==='run_editorial_auto_publish'){
            $limit=max(1,min(20,(int)adm_setting('editorial_auto_publish_batch',5)));
            $r=adm_editorial_auto_publish_ready($limit);
            adm_audit('editorial_auto_publish_run','editorial','batch',$r);
            adm_flash('success','Publicação automática: '.$r['applied'].' aplicada(s), '.$r['review'].' para revisar, '.$r['deferred'].' adiada(s).');
            header('Location: '.adm_url('editorial-engine')); exit;
        }
        if($action==='queue_category_dna_all'){
            $n=adm_editorial_queue_missing_dna(); adm_audit('editorial_dna_queued','editorial','categories',['queued'=>$n]); adm_flash('success',$n.' categorias adicionadas à fila de DNA.'); header('Location: '.adm_url('category-dna')); exit;
        }
        if($action==='queue_category_dna_one'){
            $slug=trim((string)($_POST['category_slug']??'')); if($slug==='')throw new RuntimeException('Categoria inválida.');
            $ok=adm_editorial_queue_job('gemini_category_dna',['category_slug'=>$slug],40); adm_flash('success',$ok?'Categoria adicionada à fila Gemini.':'Essa categoria já está na fila.'); header('Location: '.adm_url('category-dna')); exit;
        }
        if($action==='queue_editorial_priority'){
            $limit=max(1,min(100,(int)($_POST['limit']??20)));$n=adm_editorial_queue_priority($limit);adm_audit('editorial_segments_queued','editorial','segments',['queued'=>$n]);adm_flash('success',$n.' segmentos prioritários adicionados à fila editorial.');header('Location: '.adm_url('editorial-engine'));exit;
        }
        if($action==='review_editorial_draft'){
            $id=(int)($_POST['id']??0);$decision=(string)($_POST['decision']??'');if(!in_array($decision,['approved','rejected'],true))throw new RuntimeException('Decisão inválida.');
            $st=adm_db()->prepare('SELECT status FROM editorial_drafts WHERE id=?');$st->execute([$id]);$old=(string)$st->fetchColumn();if(in_array($old,['similarity_review','needs_review'],true)&&$decision==='approved')throw new RuntimeException('Esta proposta foi bloqueada pelas travas automáticas. Regenere antes de aprovar.');
            adm_db()->prepare('UPDATE editorial_drafts SET status=?,reviewed_at=NOW(),reviewed_by=?,updated_at=NOW() WHERE id=?')->execute([$decision,adm_user()['id']??null,$id]);adm_audit('editorial_draft_'.$decision,'editorial_draft',(string)$id);adm_flash('success','Proposta '.($decision==='approved'?'aprovada':'rejeitada').'. Nenhuma alteração foi publicada.');header('Location: '.adm_url('editorial-drafts'));exit;
        }
        if($action==='apply_editorial_draft'){
            $id=(int)($_POST['id']??0); if(!$id)throw new RuntimeException('Proposta inválida.');
            $r=adm_editorial_apply_draft($id);
            adm_flash('success','Proposta aplicada ao site com snapshot de segurança. Página: /segmentos/'.$r['slug'].'/');
            header('Location: '.adm_url('editorial-drafts'));exit;
        }
        if($action==='rollback_editorial_draft'){
            $id=(int)($_POST['id']??0); if(!$id)throw new RuntimeException('Proposta inválida.');
            $r=adm_editorial_rollback_draft($id);
            adm_flash('success','Aplicação revertida. O conteúdo anterior foi restaurado para /segmentos/'.$r['slug'].'/.');
            header('Location: '.adm_url('editorial-drafts'));exit;
        }
        if($action==='regenerate_editorial_draft'){
            $id=(int)($_POST['id']??0);$st=adm_db()->prepare('SELECT segment_id FROM editorial_drafts WHERE id=?');$st->execute([$id]);$sid=(int)$st->fetchColumn();if(!$sid)throw new RuntimeException('Proposta não encontrada.');
            adm_db()->prepare("UPDATE editorial_drafts SET status='rejected',reviewed_at=NOW(),reviewed_by=?,updated_at=NOW() WHERE id=?")->execute([adm_user()['id']??null,$id]);
            adm_editorial_queue_job('gemini_editorial_segment',['segment_id'=>$sid],65);adm_flash('success','Nova versão adicionada à fila Gemini.');header('Location: '.adm_url('editorial-drafts'));exit;
        }
        if($action==='save_autopilot_settings'){
            adm_set_setting('autopilot_enabled',!empty($_POST['autopilot_enabled']),'bool');
            adm_set_setting('autopilot_metadata_enabled',!empty($_POST['autopilot_metadata_enabled']),'bool');
            adm_set_setting('autopilot_technical_enabled',!empty($_POST['autopilot_technical_enabled']),'bool');
            adm_set_setting('autopilot_editorial_enabled',!empty($_POST['autopilot_editorial_enabled']),'bool');
            adm_set_setting('autopilot_inspection_enabled',!empty($_POST['autopilot_inspection_enabled']),'bool');
            adm_set_setting('autopilot_rollback_enabled',!empty($_POST['autopilot_rollback_enabled']),'bool');
            adm_set_setting('autopilot_batch_size',max(1,min(100,(int)($_POST['autopilot_batch_size']??25))),'int');
            adm_set_setting('autopilot_scan_interval_minutes',max(5,min(1440,(int)($_POST['autopilot_scan_interval_minutes']??15))),'int');
            adm_set_setting('autopilot_inspection_cooldown_hours',max(12,min(720,(int)($_POST['autopilot_inspection_cooldown_hours']??72))),'int');
            adm_set_setting('autopilot_daily_change_limit',max(5,min(500,(int)($_POST['autopilot_daily_change_limit']??80))),'int');
            adm_set_setting('autopilot_editorial_regen_attempts',max(0,min(5,(int)($_POST['autopilot_editorial_regen_attempts']??3))),'int');
            adm_set_setting('autopilot_intelligence_router_enabled',!empty($_POST['autopilot_intelligence_router_enabled']),'bool');
            adm_set_setting('autopilot_performance_review_enabled',!empty($_POST['autopilot_performance_review_enabled']),'bool');
            adm_set_setting('autopilot_performance_min_impressions',max(5,min(5000,(int)($_POST['autopilot_performance_min_impressions']??30))),'int');
            adm_set_setting('autopilot_performance_review_days',max(3,min(90,(int)($_POST['autopilot_performance_review_days']??14))),'int');
            adm_set_setting('autopilot_persistent_ai_review_enabled',!empty($_POST['autopilot_persistent_ai_review_enabled']),'bool');
            adm_set_setting('autopilot_ai_jobs_per_cycle',max(1,min(10,(int)($_POST['autopilot_ai_jobs_per_cycle']??3))),'int');
            // Full automation: editorial generation and publication follow the same master switch.
            adm_set_setting('editorial_auto_enabled',!empty($_POST['autopilot_enabled']) && !empty($_POST['autopilot_editorial_enabled']),'bool');
            adm_set_setting('editorial_auto_publish_enabled',!empty($_POST['autopilot_enabled']) && !empty($_POST['autopilot_editorial_enabled']),'bool');
            adm_audit('autopilot_settings_saved','autopilot','settings');
            adm_flash('success','SEO Autopilot atualizado. As próximas varreduras usarão as novas regras.');
            header('Location: '.adm_url('autopilot')); exit;
        }
        if($action==='run_autopilot_now'){
            $r=adm_autopilot_scan_and_queue(true);
            adm_audit('autopilot_run_now','autopilot','scan',$r);
            adm_flash('success',(int)($r['queued']??0).' tarefa(s) automática(s) adicionadas à fila.');
            header('Location: '.adm_url('autopilot')); exit;
        }
        if($action==='verify_autopilot_now'){
            $r=adm_autopilot_verify_changes();
            adm_audit('autopilot_verify_now','autopilot','verify',$r);
            adm_flash('success','Verificação concluída: '.(int)$r['verified'].' confirmada(s), '.(int)$r['rolled_back'].' rollback(s).');
            header('Location: '.adm_url('autopilot')); exit;
        }
        if($action==='rollback_autopilot_change'){
            $id=(int)($_POST['change_id']??0); if(!$id) throw new RuntimeException('Alteração inválida.');
            adm_autopilot_restore_snapshot($id,'manual pelo administrador');
            adm_flash('success','Rollback concluído e snapshot anterior restaurado.');
            header('Location: '.adm_url('autopilot')); exit;
        }
        if($action==='retry_autopilot_exception'){
            $id=(int)($_POST['exception_id']??0); if(!$id) throw new RuntimeException('Exceção inválida.');
            adm_autopilot_manual_exception_retry($id);
            adm_audit('autopilot_exception_retry','autopilot_exception',(string)$id);
            adm_flash('success','Exceção devolvida à fila. O Autopilot tentará novamente no próximo ciclo.');
            header('Location: '.adm_url('autopilot')); exit;
        }
        if($action==='ignore_autopilot_exception'){
            $id=(int)($_POST['exception_id']??0); if(!$id) throw new RuntimeException('Exceção inválida.');
            adm_autopilot_manual_exception_ignore($id);
            adm_audit('autopilot_exception_ignored','autopilot_exception',(string)$id);
            adm_flash('success','Exceção removida da lista de revisão manual por enquanto.');
            header('Location: '.adm_url('autopilot')); exit;
        }

        if($action==='rebuild_internal_links'){
            $r=adm_internal_links_rebuild();
            adm_audit('internal_links_rebuilt','seo_infrastructure','internal_links',$r);
            adm_flash('success',$r['active'].' links estratégicos ativos e '.$r['observed'].' relações estruturais mapeadas.');
            header('Location: '.adm_url('internal-links')); exit;
        }
        if($action==='run_similarity_audit'){
            $r=adm_similarity_audit();
            adm_audit('similarity_audited','seo_infrastructure','similarity',$r);
            adm_flash('success',$r['pairs'].' pares analisados · '.$r['duplicate'].' duplicação(ões) real(is) · '.$r['structural'].' estrutura(s) parecida(s) · '.($r['structural_candidates']??0).' candidata(s) à diferenciação · '.((int)$r['queued']+(int)($r['structural_queued']??0)).' enviado(s) ao Motor Editorial.');
            header('Location: '.adm_url('similarity')); exit;
        }
        if($action==='save_seo_redirect'){
            $id=adm_redirect_save((string)($_POST['source_path']??''),(string)($_POST['target_url']??''),(int)($_POST['http_code']??301));
            adm_flash('success','Redirecionamento salvo com segurança.');
            header('Location: '.adm_url('redirects')); exit;
        }
        if($action==='toggle_seo_redirect'){
            $id=(int)($_POST['redirect_id']??0); if(!$id) throw new RuntimeException('Redirecionamento inválido.');
            adm_redirect_set_status($id,(string)($_POST['redirect_status']??'disabled'));
            adm_flash('success','Status do redirecionamento atualizado.');
            header('Location: '.adm_url('redirects')); exit;
        }
        if($action==='delete_seo_redirect'){
            $id=(int)($_POST['redirect_id']??0); if(!$id) throw new RuntimeException('Redirecionamento inválido.');
            adm_redirect_delete($id);
            adm_flash('success','Redirecionamento removido.');
            header('Location: '.adm_url('redirects')); exit;
        }
        if($action==='run_schema_audit'){
            $r=adm_schema_audit();
            adm_audit('schema_audited','seo_infrastructure','schema',$r);
            adm_flash('success',$r['pages'].' páginas auditadas · '.$r['ready'].' ready · '.$r['review'].' para revisar.');
            header('Location: '.adm_url('schema')); exit;
        }
        if(in_array($action,['si_sales_finance_plan_import','si_sales_finance_plan_save'],true)){
            if(!in_array(strtolower((string)(adm_user()['role']??'')),['administrator','admin','superadmin','owner'],true)){
                throw new RuntimeException('Somente administradores podem importar ou publicar planos do Finance Lab.');
            }
            try{
                if($action==='si_sales_finance_plan_import'){
                    $draft=adm_si_finance_plan_import((int)($_POST['contract_id']??0));
                    $message='Contrato importado como rascunho privado. Referência de R$ '.
                        number_format((float)$draft['amount'],2,',','.').
                        ' por mês. Revise o escopo antes de publicar; o Finance Lab não foi modificado.';
                }else{
                    $updated=adm_si_finance_plan_save($_POST);
                    $status=(string)$updated['status'];
                    $message=match($status){
                        'published'=>'Plano publicado na proposta pública com aprovação explícita. Contrato original preservado.',
                        'archived'=>'Plano arquivado; dados do Finance Lab preservados.',
                        default=>(string)($_POST['plan_operation']??'')==='restore'
                            ?'Plano restaurado como rascunho privado. Revise antes de publicar.'
                            :'Plano salvo como rascunho privado. Outros planos, SMTP e Finance Lab preservados.',
                    };
                }
                $_SESSION['si_sales_feedback']=['section'=>'finance-plans','type'=>'success','message'=>$message];
            }catch(Throwable $e){
                adm_log('SI_FINANCE_PLANS_ERROR',['action'=>$action,'error'=>$e->getMessage()]);
                $_SESSION['si_sales_feedback']=['section'=>'finance-plans','type'=>'error','message'=>$e->getMessage()];
            }
            header('Location: '.adm_url('diagnostic-sales').'#diagnostic-finance-plans');exit;
        }

        if(in_array($action,['si_sales_mail_save','si_sales_mail_test','si_sales_prices_save'],true)){
            if(!in_array(strtolower((string)(adm_user()['role']??'')),['administrator','admin','superadmin','owner'],true)){
                throw new RuntimeException('Somente administradores podem gerenciar o e-mail comercial ou os preços.');
            }
            $section=$action==='si_sales_prices_save'?'prices':'email';
            try{
                if($action==='si_sales_mail_save'){
                    $saved=adm_si_sales_mail_save($_POST);
                    $message='Configuração do e-mail salva com sucesso. Notificações '.(!empty($saved['enabled'])?'ativadas':'desativadas').'. A tabela de preços não foi alterada.';
                }elseif($action==='si_sales_mail_test'){
                    $tested=adm_si_sales_mail_test();
                    $message='Teste enviado para '.$tested['recipient'].'. O servidor SMTP aceitou a mensagem. Confira a caixa de entrada e o spam para confirmar a entrega. Nenhum lead ou preço foi alterado.';
                }else{
                    $saved=adm_si_sales_prices_save($_POST);
                    $message='Tabela comercial salva: '.(int)$saved['updated'].' preços e '.(int)($saved['scopes_updated']??0).' escopos atualizados. Configurações do e-mail preservadas.';
                }
                $_SESSION['si_sales_feedback']=['section'=>$section,'type'=>'success','message'=>$message];
            }catch(Throwable $e){
                adm_log('SI_SALES_ACTION_ERROR',['action'=>$action,'section'=>$section,'error'=>$e->getMessage()]);
                $_SESSION['si_sales_feedback']=['section'=>$section,'type'=>'error','message'=>$e->getMessage()];
            }
            header('Location: '.adm_url('diagnostic-sales').'#diagnostic-'.$section);exit;
        }
        if(in_array($action,[
            'save_deploy_github','deploy_check_remote','deploy_validate_remote',
            'deploy_install','deploy_reinstall','deploy_rollback'
        ],true) && !in_array(strtolower((string)(adm_user()['role']??'')),['administrator','admin','superadmin','owner'],true)){
            throw new RuntimeException('Somente administradores podem gerenciar implantações.');
        }
        if($action==='save_deploy_github'){
            $repo=trim((string)($_POST['deploy_repo']??'vitapetoncologia/cotativa-admin'));
            $branch=trim((string)($_POST['deploy_branch']??'main'));
            $token=trim((string)($_POST['deploy_token']??''));
            if(!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#',$repo)) throw new RuntimeException('Repositório GitHub inválido.');
            if($branch==='' || strlen($branch)>190) throw new RuntimeException('Branch inválida.');
            $publicSource=strcasecmp($repo,'Cotativa/cotativa-platform')===0;
            if(!$publicSource && !empty($_POST['deploy_enabled']) && $token===''){
                $previous=adm_integration('deploy_github');
                if((string)($previous['secret']??'')===''){
                    throw new RuntimeException('Repositório privado requer token GitHub com Contents: Read-only.');
                }
            }
            adm_save_integration('deploy_github','Cotativa Deploy GitHub',!empty($_POST['deploy_enabled']),[
                'repo'=>$repo,'branch'=>$branch,'manifest_path'=>'deploy/release.json'
            ],$token!==''?$token:null);
            adm_set_setting('deploy_remote_enabled',!empty($_POST['deploy_enabled']),'bool');
            adm_audit('deploy_github_saved','deploy','github',['repo'=>$repo,'branch'=>$branch,'enabled'=>!empty($_POST['deploy_enabled'])]);
            adm_flash('success',$publicSource
                ? 'Origem pública salva. Nenhum token será enviado ao GitHub público. O One-Click exige release validada antes de implantar.'
                : 'Conexão privada salva. O token permanece protegido no servidor.');
            header('Location: '.adm_url('deploy-center')); exit;
        }
        if($action==='deploy_check_remote'){
            adm_deploy_rate_limit('check',5);
            $m=adm_deploy_remote_manifest(true);
            adm_audit('deploy_remote_checked','deploy','release',['version'=>$m['version'],'source_ref'=>$m['source_ref'],'files'=>count($m['files'])]);
            adm_flash('success','GitHub verificado: release v'.$m['version'].' · '.count($m['files']).' arquivo(s) no manifesto.');
            header('Location: '.adm_url('deploy-center')); exit;
        }
        if($action==='deploy_validate_remote'){
            $r=adm_deploy_validate_remote();
            adm_audit('deploy_release_validated','deploy',(string)$r['run_id'],[
                'version'=>$r['version'],'total'=>$r['total'],'downloaded'=>$r['downloaded'],
                'unchanged'=>$r['unchanged']]);
            adm_flash('success','Release v'.$r['version'].' validada: '.$r['total']
                .' conferidos · '.$r['downloaded'].' baixados · '.$r['unchanged']
                .' idênticos ignorados. Produção intacta.');
            header('Location: '.adm_url('deploy-center')); exit;
        }
        if($action==='deploy_install'){
            if(trim((string)($_POST['confirm']??''))!=='IMPLANTAR') throw new RuntimeException('Confirmação inválida. Digite IMPLANTAR.');
            $r=adm_deploy_execute();
            adm_audit('deploy_release_installed','deploy',(string)$r['run_id'],[
                'version'=>$r['version'],'applied'=>$r['files'],'downloaded'=>$r['downloaded'],
                'unchanged'=>$r['unchanged'],'reused'=>$r['reused']]);
            adm_flash('success','Deploy v'.$r['version'].' concluído: '.$r['total']
                .' conferidos · '.$r['files'].' atualizados · '.$r['unchanged']
                .' idênticos ignorados. Backup e healthcheck concluídos.');
            header('Location: '.adm_url('deploy-center')); exit;
        }
        if($action==='deploy_reinstall'){
            if(trim((string)($_POST['confirm']??''))!=='REINSTALAR')
                throw new RuntimeException('Para reinstalar todos os arquivos, digite REINSTALAR.');
            // Explicit rescue mode, never used by automatic One-Click.
            $m=adm_deploy_remote_manifest(true);
            $r=adm_deploy_execute($m,true);
            adm_audit('deploy_release_reinstalled','deploy',(string)$r['run_id'],[
                'version'=>$r['version'],'total'=>$r['total'],
                'downloaded'=>$r['downloaded'],'applied'=>$r['files'],
                'forced'=>true]);
            adm_flash('success','Reinstalação completa v'.$r['version'].' concluída: '
                .$r['files'].' arquivos reaplicados com backup e rollback.');
            header('Location: '.adm_url('deploy-center'));exit;
        }
        if($action==='deploy_rollback'){
            if(trim((string)($_POST['confirm']??''))!=='REVERTER') throw new RuntimeException('Confirmação inválida. Digite REVERTER.');
            $sourceRun=(int)($_POST['run_id']??0); if(!$sourceRun) throw new RuntimeException('Deploy de origem inválido.');
            $r=adm_deploy_manual_rollback($sourceRun);
            adm_flash('success','Rollback concluído: '.$r['files'].' arquivo(s) restaurados.');
            header('Location: '.adm_url('deploy-center')); exit;
        }

        if($action==='save_settings'){
            foreach(['site_name','site_url','phone_e164','site_email','content_source'] as $k) adm_set_setting($k,trim((string)($_POST[$k]??'')));
            adm_set_setting('gemini_daily_limit',max(1,(int)($_POST['gemini_daily_limit']??20)),'int'); adm_audit('settings_saved','system'); adm_flash('success','Configurações atualizadas.'); header('Location: '.adm_url('settings')); exit;
        }
        if($action==='queue_health_job'){
            adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,created_at,updated_at) VALUES('system_health','{}','pending',10,0,3,NOW(),NOW(),NOW())")->execute(); adm_flash('success','Tarefa de teste adicionada à fila.'); header('Location: '.adm_url('jobs')); exit;
        }
        if($action==='recover_social_queue'){
            $types=['radar_video_generate','radar_image_generate','social_publish'];
            $ph=implode(',',array_fill(0,count($types),'?'));
            $db=adm_db();$db->beginTransaction();
            try{
                // Peças automáticas antigas, criadas antes do Typography Lock, não podem
                // voltar para retry infinito. Encerramos o job e preservamos o post em revisão.
                $legacy=$db->query("SELECT j.id job_id,p.id post_id
                    FROM jobs j
                    JOIN social_posts p
                      ON p.id=CAST(JSON_UNQUOTE(JSON_EXTRACT(j.payload_json,'$.post_id')) AS UNSIGNED)
                    WHERE j.type='social_publish'
                      AND j.status IN ('pending','retry','processing')
                      AND p.media_type='image'
                      AND p.source_type IN ('social_image_autopilot','radar')
                      AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(p.ai_meta_json,'$.typography_lock_passed')),'') NOT IN ('1','true')
                    FOR UPDATE")->fetchAll()?:[];
                $quarantined=0;
                foreach($legacy as $row){
                    $jobId=(int)$row['job_id'];$postId=(int)$row['post_id'];
                    $msg='Imagem legada anterior ao Typography Lock. Job encerrado para evitar retry infinito; peça preservada para revisão/regeneração.';
                    $db->prepare("UPDATE jobs SET status='done',last_error=NULL,locked_at=NULL,completed_at=NOW(),
                        progress_percent=100,progress_stage='Descartado com segurança',progress_message=?,
                        progress_updated_at=NOW(),updated_at=NOW() WHERE id=?")->execute([$msg,$jobId]);
                    $db->prepare("UPDATE job_runs SET status='done',message=?,finished_at=COALESCE(finished_at,NOW())
                        WHERE job_id=? AND status='running'")->execute([$msg,$jobId]);
                    $db->prepare("UPDATE social_posts
                        SET status=CASE
                              WHEN EXISTS(SELECT 1 FROM social_publications sp WHERE sp.post_id=social_posts.id AND sp.status='published')
                              THEN 'published' ELSE 'review' END,
                            scheduled_at=NULL,publish_job_id=NULL,last_error=?,updated_at=NOW()
                        WHERE id=?")->execute([$msg,$postId]);
                    $quarantined++;
                }

                $st=$db->prepare("SELECT id FROM jobs WHERE type IN ($ph) AND status='processing' AND locked_at IS NOT NULL AND TIMESTAMPDIFF(MINUTE,locked_at,NOW())>=10 FOR UPDATE");
                $st->execute($types);$ids=array_map('intval',$st->fetchAll(PDO::FETCH_COLUMN)?:[]);
                if($ids){
                    $idph=implode(',',array_fill(0,count($ids),'?'));
                    $up=$db->prepare("UPDATE jobs SET status='retry',run_after=NOW(),locked_at=NULL,last_error=CONCAT('Recovery seguro da fila social. ',COALESCE(last_error,'')),updated_at=NOW() WHERE id IN ($idph)");
                    $up->execute($ids);
                    $run=$db->prepare("UPDATE job_runs SET status='failed',message='Lock órfão recuperado pelo Recovery seguro da fila social.',finished_at=NOW() WHERE status='running' AND job_id IN ($idph)");
                    $run->execute($ids);
                }
                $due=$db->prepare("UPDATE jobs SET run_after=NOW(),updated_at=NOW() WHERE type IN ($ph) AND status='retry' AND run_after>NOW()");
                $due->execute($types);$prioritized=$due->rowCount();
                $db->commit();
            }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
            $awake=false;
            if(function_exists('adm_operation_wake_worker')){
                $q=$db->prepare("SELECT id FROM jobs WHERE type IN ($ph) AND status IN ('pending','retry') AND run_after<=NOW() ORDER BY priority DESC,id ASC LIMIT 1");
                $q->execute($types);$first=(int)($q->fetchColumn()?:0);if($first>0)$awake=adm_operation_wake_worker($first);
            }
            adm_audit('social_queue_safe_recovery','jobs','social',['recovered'=>count($ids),'quarantined_legacy'=>$quarantined,'prioritized'=>$prioritized,'worker_awake'=>$awake]);
            adm_flash('success','Recovery concluído: '.$quarantined.' peça(s) legada(s) retirada(s) do retry, '.count($ids).' órfão(s) recuperado(s), '.$prioritized.' retry(s) priorizado(s)'.($awake?' e Worker acionado.':'.'));
            header('Location: '.adm_url('jobs')); exit;
        }
        if($action==='recover_stale_job'){
            $id=(int)($_POST['job_id']??0); if(!$id) throw new RuntimeException('Tarefa inválida.');
            $st=adm_db()->prepare("SELECT status,locked_at,CASE WHEN locked_at IS NULL THEN NULL ELSE TIMESTAMPDIFF(MINUTE,locked_at,NOW()) END AS lock_age_minutes FROM jobs WHERE id=? LIMIT 1"); $st->execute([$id]); $job=$st->fetch();
            if(!$job) throw new RuntimeException('Tarefa não encontrada.');
            if((string)$job['status']!=='processing') throw new RuntimeException('A tarefa não está em processamento.');
            $lockAge=$job['lock_age_minutes']!==null?(int)$job['lock_age_minutes']:null;
            if($lockAge===null || $lockAge<10) throw new RuntimeException('A tarefa ainda está dentro da janela normal de processamento.');
            adm_db()->prepare("UPDATE jobs SET status='retry',run_after=NOW(),locked_at=NULL,last_error=CONCAT('Lock órfão liberado manualmente. ',COALESCE(last_error,'')),updated_at=NOW() WHERE id=?")->execute([$id]);
            adm_db()->prepare("UPDATE job_runs SET status='failed',message='Lock órfão liberado manualmente pelo administrador.',finished_at=NOW() WHERE job_id=? AND status='running'")->execute([$id]);
            adm_audit('job_stale_lock_recovered','job',(string)$id);
            adm_flash('success','Tarefa #'.$id.' recuperada e liberada para o próximo ciclo do cron.');
            header('Location: '.adm_url('jobs')); exit;
        }
        if($action==='replay_execution'){
            $runId=(int)($_POST['run_id']??0);
            if($runId<=0) throw new RuntimeException('Execução inválida.');
            $st=adm_db()->prepare("SELECT r.job_id,r.status run_status,j.status job_status,j.type
                FROM job_runs r JOIN jobs j ON j.id=r.job_id WHERE r.id=? LIMIT 1");
            $st->execute([$runId]);$run=$st->fetch();
            if(!$run) throw new RuntimeException('Execução não encontrada.');
            if(!function_exists('adm_operation_run_now')) throw new RuntimeException('Operations Core indisponível.');
            $jobId=(int)$run['job_id'];
            $awake=adm_operation_run_now($jobId);
            adm_audit('execution_replay_requested','job_run',(string)$runId,[
                'job_id'=>$jobId,'type'=>(string)$run['type'],
                'run_status'=>(string)$run['run_status'],'job_status'=>(string)$run['job_status'],
                'worker_wake'=>$awake
            ]);
            adm_flash('success',$awake
                ?'Etapa reexecutada: Job #'.$jobId.' foi enviado ao Worker agora.'
                :'Etapa priorizada: Job #'.$jobId.' será assumido no próximo ciclo do Worker.');
            header('Location: '.adm_url('runs')); exit;
        }
        if($action==='run_job_now' || $action==='retry_job_now'){
            $id=(int)($_POST['job_id']??0); if(!$id) throw new RuntimeException('Tarefa inválida.');
            if(!function_exists('adm_operation_run_now')) throw new RuntimeException('Operations Core indisponível.');
            $awake=adm_operation_run_now($id);
            adm_flash('success',$awake?'Tarefa #'.$id.' iniciada agora. Acompanhe pela Central de Atividade.':'Tarefa #'.$id.' priorizada para agora. O Worker assumirá no próximo ciclo.');
            header('Location: '.adm_url('jobs')); exit;
        }
    } catch(Throwable $e){ adm_log('POST_ERROR',['action'=>$action,'error'=>$e->getMessage()]); adm_flash('error','Não foi possível concluir: '.$e->getMessage()); header('Location: '.$_SERVER['REQUEST_URI']); exit; }
}

adm_layout($page,function()use($page){
    switch($page){
      case 'dashboard': adm_view_dashboard(); break;
      case 'billing': adm_view_billing(); break;
      case 'expenses': expenses_view(); break;
      case 'whatsapp': adm_view_whatsapp(); break;
      case 'prospector': adm_view_prospector_overview(); break;
      case 'prospector-hunter': adm_view_prospector(); break;
      case 'prospector-qualifier': adm_view_prospector_qualifier(); break;
      case 'prospector-screening': adm_view_prospector_screening(); break;
      case 'prospector-diagnosis': adm_view_prospector_diagnosis(); break;
      case 'prospector-opportunity': adm_view_prospector_opportunity(); break;
      case 'prospector-sends': adm_view_prospector_sends(); break;
      case 'prospector-email': adm_view_prospector_email(); break;
      case 'prospector-followup': adm_view_prospector_followup(); break;
      case 'prospector-responses': adm_view_prospector_responses(); break;
      case 'prospector-portfolio': adm_view_prospector_portfolio(); break;
      case 'prospector-interested': adm_view_prospector_interested(); break;
      case 'prospector-remarketing': adm_view_prospector_remarketing(); break;
      case 'prospector-guardian': adm_view_prospector_guardian(); break;
      case 'prospector-matrix': adm_view_prospector_matrix(); break;
      case 'site-intelligence': adm_view_site_intelligence(); break;
      case 'diagnostic-sales': adm_view_diagnostic_sales(); break;
      case 'dot': adm_view_dot_office(); break;
      case 'segments': adm_view_segments(); break;
      case 'segment-edit': adm_view_segment_edit(); break;
      case 'categories': case 'services': case 'articles': case 'cases': adm_view_generic_table($page); break;
      case 'radar': adm_view_radar(); break;
      case 'integrations': adm_view_integrations(); break;
      case 'gemini': adm_view_gemini(); break;
      case 'editorial-engine': adm_view_editorial_engine(); break;
      case 'category-dna': adm_view_category_dna(); break;
      case 'editorial-drafts': adm_view_editorial_drafts(); break;
      case 'search-console': adm_view_search_console(); break;
      case 'google-business': adm_view_google_business(); break;
      case 'analytics': adm_view_analytics(); break;
      case 'interest': adm_view_interest_dashboard(); break;
      case 'conversions': adm_view_conversions(); break;
      case 'utm': adm_view_utm(); break;
      case 'leads': adm_view_leads(); break;
      case 'google-ads': adm_view_google_ads(); break;
      case 'social-media': adm_view_social_media(); break;
      case 'social-media-library': adm_view_social_media_library(); break;
      case 'seo': adm_view_seo(); break;
      case 'indexation': adm_view_indexation(); break;
      case 'sitemap': adm_view_sitemap(); break;
      case 'ai-visibility': adm_view_ai_visibility(); break;
      case 'autopilot': adm_view_autopilot(); break;
      case 'internal-links': adm_view_internal_links(); break;
      case 'similarity': adm_view_similarity(); break;
      case 'redirects': adm_view_redirects(); break;
      case 'schema': adm_view_schema(); break;
      case 'ai-suggestions': case 'ai-pending': adm_view_ai_suggestions(); break;
      case 'health': adm_view_health(); break;
      case 'matrix': adm_view_matrix(); break;
      case 'deploy-center': adm_view_deploy_center(); break;
      case 'ai-history': adm_view_ai_history(); break;
      case 'prompts': adm_view_prompts(); break;
      case 'tasks': adm_view_tasks(); break;
      case 'logs': adm_view_logs(); break;
      case 'jobs': adm_view_jobs(); break;
      case 'runs': adm_view_runs(); break;
      case 'cron': adm_view_cron(); break;
      case 'settings': adm_view_settings(); break;
      default: adm_view_placeholder($page);
    }
});
