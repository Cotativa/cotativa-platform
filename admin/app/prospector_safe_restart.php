<?php

declare(strict_types=1);

/**
 * Administrator-requested restart of DISCOVERY and QUALIFICATION only.
 * Never unlocks outbound SMTP, reuses the old campaign, confirms mailbox
 * existence, opens WhatsApp, or sends email. It requires the legacy queue
 * to have been cancelled through the separate, auditable safe reset.
 */
function adm_prospector_safe_discovery_restart(): array
{
    if(!in_array(strtolower((string)(adm_user()['role']??'')),
        ['administrator','admin','superadmin','owner'],true)){
        throw new RuntimeException('Somente administradores podem retomar o Caçador.');
    }

    $resetCompleted=(string)adm_setting('prospector_safe_reset_completed_at','');
    if($resetCompleted==='' ||
       adm_prospector_active_campaign()!=='professional_opportunity_v3_202612'){
        throw new RuntimeException(
            'Antes de retomar o Caçador, encerre a fila antiga no painel Reinicialização segura. Nenhum histórico será apagado.'
        );
    }

    // Do not enable outbound prospecting in any phase of this action.
    adm_set_setting('prospector_email_safety_paused',true,'bool');
    $db=adm_db();
    $lock=$db->quote('cotativa_prospector_safe_discovery_restart_v1');
    $locked=(int)($db->query('SELECT GET_LOCK('.$lock.',3)')->fetchColumn()?:0)===1;
    if(!$locked){
        throw new RuntimeException('Já existe uma retomada do Caçador em processamento. Confira a última execução.');
    }
    try{
        $last=(string)adm_setting('prospector_safe_discovery_last_requested_at','');
        $lastTs=$last!==''?(strtotime($last)?:0):0;
        if($lastTs>0 && time()-$lastTs<900){
            throw new RuntimeException('Busca manual limitada a uma execução a cada 15 minutos. A rotina automática continua ativa.');
        }
        adm_set_setting('prospector_autopilot_enabled',true,'bool');
        adm_set_setting('prospector_safe_discovery_last_requested_at',adm_now());
        $result=adm_prospector_autopilot_search_cycle(true);
        $ran=!empty($result['ran']);
        $error=trim((string)($result['error']??''));
        adm_audit('prospector_safe_discovery_restart','prospector','hunter',[
            'search_ran'=>$ran,
            'results'=>(int)($result['results']??0),
            'saved'=>(int)($result['saved']??0),
            'discarded_without_email'=>(int)($result['discarded_without_email']??0),
            'outbound_safety_paused'=>true,
            'error'=>$error!==''?mb_substr($error,0,180):'',
        ]);
        return [
            'enabled'=>true,'search_ran'=>$ran,
            'results'=>(int)($result['results']??0),
            'saved'=>(int)($result['saved']??0),
            'queued'=>(int)($result['queued']??0),
            'discarded_without_email'=>(int)($result['discarded_without_email']??0),
            'reason'=>(string)($result['reason']??''),
            'error'=>$error,
            'smtp_paused'=>true,
        ];
    }finally{
        try{$db->query('SELECT RELEASE_LOCK('.$lock.')');}
        catch(Throwable $e){
            adm_log('PROSPECTOR_SAFE_DISCOVERY_UNLOCK_ERROR',
                ['error'=>mb_substr($e->getMessage(),0,180)]);
        }
    }
}
