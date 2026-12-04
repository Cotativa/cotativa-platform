<?php

declare(strict_types=1);

/**
 * Same-origin AJAX endpoint: no full-page redirects, no unsolicited mail.
 * CSRF and administrator checks apply to EVERY request.
 */
require dirname(__DIR__).'/app/core.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function adm_prospector_mail_ajax_response(int $status,array $payload): never
{
    http_response_code($status);
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if(!adm_installed())adm_prospector_mail_ajax_response(503,['ok'=>false,'message'=>'Painel ainda não instalado.']);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')adm_prospector_mail_ajax_response(405,['ok'=>false,'message'=>'Somente POST é permitido.']);
if(!adm_user())adm_prospector_mail_ajax_response(401,['ok'=>false,'message'=>'Sessão expirada. Entre novamente no painel.']);
if(!in_array(strtolower((string)(adm_user()['role']??'')),['administrator','admin','superadmin','owner'],true)){
    adm_prospector_mail_ajax_response(403,['ok'=>false,'message'=>'Acesso permitido apenas a administradores.']);
}
if((int)($_SERVER['CONTENT_LENGTH']??0)>16000){
    adm_prospector_mail_ajax_response(413,['ok'=>false,'message'=>'Formulário excede o tamanho permitido.']);
}
$token=(string)($_POST['csrf']??'');
if($token==='' || empty($_SESSION['admin_csrf']) || !hash_equals((string)$_SESSION['admin_csrf'],$token)){
    adm_prospector_mail_ajax_response(419,['ok'=>false,'message'=>'Sessão expirada. Recarregue a página para continuar.']);
}

require dirname(__DIR__).'/app/migrations.php';
require dirname(__DIR__).'/app/prospector_agents/email.php';
require dirname(__DIR__).'/app/prospector_mail_async.php';
require dirname(__DIR__).'/app/prospector_agents/guardian.php';
require dirname(__DIR__).'/app/prospector_delivery_readiness.php';
require_once dirname(__DIR__).'/app/prospector.php';
require_once dirname(__DIR__).'/app/prospector_agents/approved_outreach.php';
// prospector.php already loads Mail Intelligence. Keep this idempotent.
require_once dirname(__DIR__).'/app/prospector_mail_intelligence.php';

$mode=(string)($_POST['mode']??'');
$protocol=(string)($_POST['protocol']??'');
try{
    adm_prospector_mail_accounts_admin();
    if(!in_array($mode,['save','test_draft','test_saved','toggle','status','diagnose','guardian_release','pipeline_enable','pipeline_pause','mail_intel_scan','mail_intel_settings','mail_intel_status','mail_intel_start','mail_intel_pause','mail_intel_resume','mail_intel_tick','mail_intel_test'],true)){
        throw new InvalidArgumentException('Ação inválida.');
    }
    if(in_array($mode,['test_draft','test_saved'],true) && !in_array($protocol,['smtp','imap'],true)){
        throw new InvalidArgumentException('Protocolo inválido.');
    }

    if($mode==='diagnose'){
        // No email sent, no queue mutated, no safety gate overridden.
        adm_prospector_mail_ajax_response(200,adm_prospector_delivery_readiness());
    }
    if($mode==='mail_intel_test'){
        // Stateless, free local diagnostics only: no queue changes, SMTP or
        // sending credentials. Never log or store the test address.
        $testEmail=trim((string)($_POST['test_email']??''));
        $test=adm_prospector_mail_intel_diagnose_email($testEmail);
        adm_prospector_mail_ajax_response(200,[
            'ok'=>true,'mode'=>$mode,'result'=>$test,
            'capabilities'=>adm_prospector_mail_intel_capabilities(),
            'message'=>'Diagnóstico local concluído sem enviar e-mail. Resultado não comprova existência da caixa.'
        ]);
    }
    if(in_array($mode,['mail_intel_scan','mail_intel_settings','mail_intel_status',
        'mail_intel_start','mail_intel_pause','mail_intel_resume','mail_intel_tick','mail_intel_test'],true)){
        // Safe local analysis: never sends mail or changes verified statuses.
        $actionText=[
            'mail_intel_start'=>'start','mail_intel_pause'=>'pause',
            'mail_intel_resume'=>'resume'
        ];
        $batch=null;
        $wakeSent=null;
        if(isset($actionText[$mode])){
            adm_prospector_mail_intel_control($actionText[$mode]);
            if($mode!=='mail_intel_pause'){
                // Small first chunk gives immediate feedback. The central fast
                // worker now supports subsequent isolated screening cycles.
                $batch=adm_prospector_mail_intel_worker_cycle(20);
                $preStatus=adm_prospector_mail_intel_summary();
                if((int)($preStatus['pending']??0)>0
                    && ($preStatus['run_state']??'')==='running'){
                    require_once dirname(__DIR__).'/app/operations.php';
                    $wakeSent=adm_operation_wake_worker_lane('central',0,false,'mail-intel-start');
                    if(!$wakeSent){
                        adm_set_setting('prospector_mail_intel_wake_error',
                            'Não foi possível despertar o Worker pelo servidor. A análise também avançará enquanto o painel estiver aberto.');
                    }else{
                        adm_set_setting('prospector_mail_intel_wake_error','');
                    }
                }
            }
        }
        if($mode==='mail_intel_tick' && adm_prospector_mail_intel_run_state()==='running'){
            // Browser-visible fallback when a provider prevents loopback
            // requests. Limit to one small batch every 12 seconds on server,
            // even if multiple tabs poll concurrently.
            $last=(string)adm_setting('prospector_mail_intel_run_last_batch_at','');
            $since=$last!==''?(strtotime($last)?:0):0;
            if($since<=0 || time()-$since>=12){
                $batch=adm_prospector_mail_intel_worker_cycle(20);
            }
        }
        if($mode==='mail_intel_settings'){
            $raw=(string)($_POST['batch_size']??'25');
            if(!ctype_digit($raw))throw new InvalidArgumentException('Tamanho do lote inválido.');
            adm_prospector_mail_intel_settings_save(
                (string)($_POST['enabled']??'')==='1',(int)$raw
            );
        }
        if($mode==='mail_intel_scan'){
            // Legacy one-batch action remains bounded for compatibility.
            $batch=adm_prospector_mail_intel_cycle(20);
        }
        $stats=adm_prospector_mail_intel_summary();
        adm_prospector_mail_ajax_response(200,[
            'ok'=>true,'mode'=>$mode,'stats'=>$stats,'batch'=>$batch,'wake_sent'=>$wakeSent,
            'message'=>match($mode){
                'mail_intel_start','mail_intel_resume'=>
                    $wakeSent===false
                      ?'Análise iniciada, mas a hospedagem não confirmou o despertar automático do Worker. Mantenha o painel aberto para a recuperação por lotes e confira o agendamento central.'
                      :'Análise iniciada. Os lotes serão processados pelo Worker quando estiver ativo; o painel também oferece recuperação automática. Nenhum e-mail será enviado.',
                'mail_intel_pause'=>'Análise pausada. O lote já iniciado pode terminar; os próximos não serão executados.',
                'mail_intel_tick'=>'Progresso atualizado; execução local segura, sem SMTP.',
                'mail_intel_settings'=>'Configuração salva. O SMTP e o Guardião não foram alterados.',
                'mail_intel_scan'=>'Lote concluído: '.(int)($batch['processed']??0).' endereço(s) analisado(s); nenhum e-mail enviado.',
                default=>'Progresso atualizado.'
            }
        ]);
    }
    if(in_array($mode,['pipeline_enable','pipeline_pause'],true)){
        if($mode==='pipeline_pause'){
            adm_set_setting('prospector_pipeline_outreach_enabled',false,'bool');
            adm_audit('prospector_pipeline_paused','setting','prospector_pipeline_outreach_enabled',[
                'source'=>'prospector_delivery_readiness','preserve_queue'=>true
            ]);
            $diagnostic=adm_prospector_delivery_readiness();
            adm_prospector_mail_ajax_response(200,$diagnostic+[
                'mode'=>$mode,'message'=>'Propostas automáticas pausadas. Rascunhos e histórico preservados.'
            ]);
        }
        if((string)($_POST['provider_released']??'')!=='1'
           || (string)($_POST['contact_eligibility']??'')!=='1'){
            throw new InvalidArgumentException(
                'Confirme a autorização do provedor e a elegibilidade dos contatos antes da ativação.'
            );
        }
        $gate=adm_prospector_guardian_delivery_gate();
        if(empty($gate['allowed'])){
            throw new RuntimeException('Guardião bloqueado. Resolva a pausa ou o circuito de bounces antes de ativar.');
        }
        $senders=adm_prospector_email_sender_capacity();
        if((int)($senders['available_senders']??0)<1
            || (int)($senders['remaining_total']??0)<1){
            throw new RuntimeException('Nenhuma conta remetente ativa e com cota disponível.');
        }
        // Isolate vNext; old queued, failed or cancelled messages never restart.
        adm_set_setting('prospector_autopilot_campaign','professional_opportunity_v3_202612');
        adm_set_setting('prospector_pipeline_outreach_enabled',true,'bool');
        try{
            // This only creates pending rows. SMTP is owned by the central Worker.
            $seed=adm_prospector_approved_outreach_cycle(12);
        }catch(Throwable $e){
            adm_set_setting('prospector_pipeline_outreach_enabled',false,'bool');
            throw $e;
        }
        adm_audit('prospector_pipeline_enabled','setting','prospector_pipeline_outreach_enabled',[
            'provider_released_attested'=>true,'contact_eligibility_attested'=>true,
            'campaign'=>'professional_opportunity_v3_202612',
            'queued_now'=>(int)($seed['queued']??0),'automatic_dispatch_now'=>false
        ]);
        $diagnostic=adm_prospector_delivery_readiness();
        adm_prospector_mail_ajax_response(200,$diagnostic+[
            'mode'=>$mode,'seed'=>$seed,
            'message'=>'Propostas automáticas V2 ativadas. '
                .(int)($seed['queued']??0).' proposta(s) elegível(is) inserida(s) na fila. '
                .'O Worker enviará somente após reconfirmar as proteções e cotas.'
        ]);
    }
    if($mode==='guardian_release'){
        // A prior suspension is NEVER auto-removed based on its age or SMTP login alone.
        // A logged-in administrator must explicitly confirm release by the active provider.
        if((string)($_POST['provider_released']??'')!=='1'){
            throw new InvalidArgumentException('Confirme primeiro a liberação dos envios pelo provedor atual.');
        }
        $before=adm_prospector_guardian_delivery_gate();
        if(!empty($before['safety_paused'])){
            adm_audit('prospector_provider_release_confirmed','setting','prospector_email_safety_paused',[
                'provider_released_attested'=>true,'previous_pause'=>true,
                'source'=>'prospector_delivery_readiness','automatic_dispatch'=>false
            ]);
            adm_set_setting('prospector_email_safety_paused',false,'bool');
        }
        $diagnostic=adm_prospector_delivery_readiness();
        $message='Confirmação registrada. A pausa administrativa do Guardião foi reavaliada.'
            .' Apenas destinatários verificados e não suprimidos poderão ser contatados.';
        if((int)($diagnostic['queue']['confirmed']??0)===0){
            $message.=' Atenção: há zero endereços confirmados; nenhum envio automático será liberado para a fila atual.';
        }
        if(!empty($diagnostic['guardian']['safety_paused'])){
            $message='A pausa do Guardião continua ativa. Confira os logs de configuração do servidor.';
        }elseif(empty($diagnostic['guardian']['allowed'])){
            $message.=' O circuito de proteção por bounce ainda está bloqueando os envios.';
        }
        adm_prospector_mail_ajax_response(200,$diagnostic+['mode'=>'guardian_release','message'=>$message]);
    }
    $id=(int)($_POST['sender_id']??0);
    $key='cot_prospector_ajax_'.hash('sha256',$mode.'|'.$protocol.'|'.($id>0?$id:(string)($_POST['sender_email']??'')));
    $last=(int)($_SESSION[$key]??0);
    if($last>0 && (time()-$last)<3){
        adm_prospector_mail_ajax_response(429,[
            'ok'=>false,'protocol'=>$protocol,
            'message'=>'Aguarde alguns segundos antes de tentar novamente.'
        ]);
    }
    $_SESSION[$key]=time();

    if($mode==='save'){
        $saved=adm_prospector_mail_account_save($_POST);
        adm_prospector_mail_ajax_response(200,[
            'ok'=>true,'mode'=>'save','sender_id'=>(int)$saved['id'],
            'email'=>(string)$saved['email'],
            'message'=>!empty($saved['active'])
                ? 'Configurações salvas. A conta continua ativa; os testes anteriores foram preservados.'
                : (!empty($saved['ready'])
                    ? 'Conta salva e validada. Use Ativar conta nesta tela.'
                    : 'Conta salva e pausada. '.(string)($saved['reason']??'Confirme SMTP e IMAP para ativar.')),
            'active'=>(bool)($saved['active']??false),
            'ready'=>(bool)($saved['ready']??false),
            'smtp_tested'=>(bool)($saved['smtp_tested']??false),
            'imap_tested'=>(bool)($saved['imap_tested']??false),
            'global_paused'=>(bool)($saved['global_paused']??true)
        ]);
    }
    if($mode==='status' || $mode==='toggle'){
        if($id<=0)throw new InvalidArgumentException('Salve a conta antes de ativá-la.');
        if($mode==='toggle'){
            if(!in_array((string)($_POST['active']??''),['0','1'],true)){
                throw new InvalidArgumentException('Estado solicitado inválido.');
            }
            $enable=(string)$_POST['active']==='1';
            adm_prospector_email_sender_set_active($id,$enable);
        }
        $state=adm_prospector_mail_account_state($id);
        $message=$state['active']
            ? ($state['global_paused']
                ? 'Conta ativada. Atenção: os envios de prospecção continuam bloqueados pelo Guardião até a liberação geral.'
                : 'Conta ativada e disponível para os fluxos autorizados do Prospector.')
            : ($state['ready']
                ? 'Conta pausada. Os testes SMTP e IMAP foram preservados; você pode ativá-la.'
                : 'Conta pausada. '.$state['reason']);
        adm_prospector_mail_ajax_response(200,['ok'=>true,'mode'=>$mode,'message'=>$message]+$state);
    }
    if($mode==='test_draft'){
        $result=adm_prospector_mail_test_preview($_POST,$protocol);
        adm_prospector_mail_ajax_response(200,[
            'ok'=>true,'mode'=>'test_draft','protocol'=>$protocol,
            'persisted'=>false,'message'=>$result['message']
        ]);
    }
    if($id<=0)throw new InvalidArgumentException('Salve a conta antes de registrar o teste.');

    $sender=null;
    foreach(adm_prospector_email_senders(false) as $row){
        if((int)($row['id']??0)===$id){$sender=$row;break;}
    }
    if(!$sender)throw new InvalidArgumentException('Conta não encontrada.');
    $cfg=adm_prospector_mail_account_smtp_override($sender);
    $host=$protocol==='smtp'?(string)$cfg['host']:(string)$cfg['imap_host'];
    $port=$protocol==='smtp'?(int)$cfg['port']:(int)$cfg['imap_port'];
    adm_prospector_mail_test_destination($host,$port,$protocol);
    adm_prospector_mail_account_test($id,$protocol);
    $state=adm_prospector_mail_account_state($id);
    adm_prospector_mail_ajax_response(200,[
        'ok'=>true,'mode'=>'test_saved','protocol'=>$protocol,'persisted'=>true,
        'message'=>strtoupper($protocol).' autenticado e registrado com sucesso, sem enviar e-mail.'
          .($state['ready']?' Os dois protocolos estão prontos. Clique em Ativar conta.':' Falta confirmar o outro protocolo.')
    ]+$state);
}catch(Throwable $e){
    $status=$e instanceof InvalidArgumentException?422:400;
    adm_prospector_mail_ajax_response($status,[
        'ok'=>false,'mode'=>$mode,'protocol'=>$protocol,
        'message'=>adm_prospector_mail_test_error($e,$_POST)
    ]);
}
