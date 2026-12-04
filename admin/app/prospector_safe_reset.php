<?php

declare(strict_types=1);

/**
 * Close historical prospecting safely, without deleting contacts or lifting
 * SMTP/Guardian restrictions. Only an administrator can execute this action.
 *
 * A "sending" row may have been abandoned by a worker weeks ago. Such rows
 * must not permanently block the reset. We distinguish stale (>2 hours)
 * from recent attempts, whose outcome is still uncertain.
 */
function adm_prospector_safe_reset_cutoff(): string
{
    return date('Y-m-d H:i:s',time()-7200);
}

function adm_prospector_safe_reset_preview(): array
{
    $base=[
        'pending'=>0,'pending_recipients'=>0,'sending'=>0,
        'sending_recent'=>0,'sending_stale'=>0,'sending_unknown'=>0,
        'oldest_sending'=>'','sent'=>0,'failed'=>0,'cancelled'=>0,'won'=>0,
        'old_campaign'=>'professional_opportunity_v1','ready'=>false,
        'already_reset'=>false,'error'=>'',
    ];
    $base['old_campaign']=adm_prospector_active_campaign();
    $base['already_reset']=(string)adm_setting('prospector_safe_reset_completed_at','')!=='';
    if(!adm_table_exists('prospector_outreach_queue') || !adm_table_exists('prospector_leads')){
        $base['error']='Tabelas do Prospector indisponíveis. Confira as migrações.';
        return $base;
    }

    try{
        $cutoff=adm_prospector_safe_reset_cutoff();
        $st=adm_db()->prepare("SELECT
            COUNT(CASE WHEN channel='email' AND status='pending' THEN 1 END) pending,
            COUNT(DISTINCT CASE WHEN channel='email' AND status='pending' THEN recipient_key END) pending_recipients,
            COUNT(CASE WHEN channel='email' AND status='sending' THEN 1 END) sending,
            COUNT(CASE WHEN channel='email' AND status='sending' AND updated_at<? THEN 1 END) sending_stale,
            COUNT(CASE WHEN channel='email' AND status='sending' AND updated_at>=? THEN 1 END) sending_recent,
            MIN(CASE WHEN channel='email' AND status='sending' THEN updated_at END) oldest_sending,
            COUNT(CASE WHEN channel='email' AND status='sent' THEN 1 END) sent,
            COUNT(CASE WHEN channel='email' AND status='failed' THEN 1 END) failed,
            COUNT(CASE WHEN channel='email' AND status='cancelled' THEN 1 END) cancelled
            FROM prospector_outreach_queue");
        $st->execute([$cutoff,$cutoff]);
        $row=$st->fetch()?:[];
        foreach(['pending','pending_recipients','sending','sending_recent','sending_stale',
                 'sent','failed','cancelled'] as $key){
            $base[$key]=(int)($row[$key]??0);
        }
        $base['sending_unknown']=max(0,$base['sending']-$base['sending_recent']-$base['sending_stale']);
        $base['oldest_sending']=(string)($row['oldest_sending']??'');
        $base['won']=(int)(adm_db()->query(
            "SELECT COUNT(*) FROM prospector_leads WHERE status='won'"
        )->fetchColumn()?:0);
        // Recent or ambiguous in-flight deliveries cannot be finalized safely.
        // Old, abandoned attempts can be archived as "outcome not confirmed".
        $base['ready']=!$base['already_reset'] && $base['sending_recent']===0
            && $base['sending_unknown']===0;
    }catch(Throwable $e){
        $base['error']='Não foi possível consultar a fila de maneira confiável.';
        $base['ready']=false;
        adm_log('PROSPECTOR_SAFE_RESET_PREVIEW_ERROR',[
            'error'=>mb_substr($e->getMessage(),0,300)
        ]);
    }
    return $base;
}

function adm_prospector_safe_reset_apply(string $confirmation): array
{
    if(!in_array(strtolower((string)(adm_user()['role']??'')),
        ['administrator','admin','superadmin','owner'],true)){
        throw new RuntimeException('Somente administradores podem encerrar a fila antiga.');
    }
    if($confirmation!=='ENCERRAR FILA ANTIGA'){
        throw new RuntimeException('Confirmação obrigatória para encerrar a fila antiga.');
    }
    if(!adm_table_exists('prospector_outreach_queue') || !adm_table_exists('prospector_leads')){
        throw new RuntimeException('Tabelas de prospecção indisponíveis.');
    }
    if((string)adm_setting('prospector_safe_reset_completed_at','')!==''){
        throw new RuntimeException('O reset seguro já foi executado. Não será repetido.');
    }

    // Fail closed: pause SMTP immediately and never release it in this action.
    adm_set_setting('prospector_email_safety_paused',true,'bool');
    $db=adm_db();
    $lockName='cotativa_prospector_outreach_reset_guard_v1';
    $usingMysql=$db instanceof PDO
        && (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $quoted=$usingMysql?$db->quote($lockName):'';
    $locked=false;
    if($usingMysql){
        $locked=(int)($db->query('SELECT GET_LOCK('.$quoted.',10)')->fetchColumn()?:0)===1;
        if(!$locked){
            throw new RuntimeException('Worker de e-mail em processamento. A pausa foi mantida; tente novamente.');
        }
    }

    try{
        $before=adm_prospector_safe_reset_preview();
        if($before['error']!==''){
            throw new RuntimeException('A consulta de segurança falhou. Consulte os logs antes de encerrar a fila.');
        }
        if(!$before['ready']){
            if($before['sending_recent']>0 || $before['sending_unknown']>0){
                throw new RuntimeException(
                    'Ainda há '.($before['sending_recent']+$before['sending_unknown'])
                    .' tentativa(s) de envio recente(s) ou sem horário confiável. '
                    .'O SMTP segue pausado. Revise o diagnóstico novamente.'
                );
            }
            throw new RuntimeException('Reset indisponível ou já concluído.');
        }

        $db->beginTransaction();
        try{
            $cutoff=adm_prospector_safe_reset_cutoff();
            // Preserve row, campaign, recipient hash and sent_at for audit;
            // cancelled means "do not retry", NOT proof of non-delivery.
            $stale=$db->prepare("UPDATE prospector_outreach_queue
                SET status='cancelled',last_error=?,updated_at=NOW()
                WHERE channel='email' AND status='sending' AND updated_at<?");
            $stale->execute([
                'Tentativa antiga encerrada com resultado de entrega incerto. '
                .'Não reenviar; consultar histórico SMTP se necessário.',
                $cutoff
            ]);
            $staleCount=(int)$stale->rowCount();

            $pending=$db->prepare("UPDATE prospector_outreach_queue
                SET status='cancelled',last_error=?,updated_at=NOW()
                WHERE channel='email' AND status='pending'");
            $pending->execute([
                'Fila antiga encerrada pelo reset seguro; não reenviar.'
            ]);
            $cancelled=(int)$pending->rowCount();

            // Check for new in-flight work before committing the campaign
            // rotation. The shared worker/reset lock protects modern workers.
            $remaining=(int)($db->query("SELECT COUNT(*) FROM prospector_outreach_queue
                WHERE channel='email' AND status='sending'")->fetchColumn()?:0);
            if($remaining!==0){
                throw new RuntimeException(
                    'Foi detectado envio ainda em processamento. Cancelamento revertido; pausa SMTP mantida.'
                );
            }

            adm_set_setting('prospector_autopilot_campaign','professional_opportunity_v3_202612');
            adm_set_setting('prospector_safe_reset_completed_at',adm_now());
            adm_set_setting('prospector_safe_reset_cancelled_total',$cancelled+$staleCount,'int');
            $db->commit();
        }catch(Throwable $e){
            if($db->inTransaction())$db->rollBack();
            unset($GLOBALS['cotativa_setting_cache']['prospector_safe_reset_completed_at']);
            unset($GLOBALS['cotativa_setting_cache']['prospector_autopilot_campaign']);
            throw $e;
        }

        adm_audit('prospector_safe_reset','prospector','outreach_queue',[
            'cancelled_pending'=>$cancelled,
            'cancelled_stale_sending'=>$staleCount,
            'old_campaign'=>$before['old_campaign'],
            'new_campaign'=>'professional_opportunity_v3_202612',
            'historical_sent_preserved'=>$before['sent'],
            'historical_failed_preserved'=>$before['failed'],
            'won_preserved'=>$before['won'],
            'smtp_safety_paused'=>true
        ]);
        adm_log('PROSPECTOR_SAFE_RESET_APPLIED',[
            'cancelled_pending'=>$cancelled,
            'cancelled_stale_sending'=>$staleCount,
            'clients_preserved'=>$before['won'],
            'smtp_paused'=>true
        ]);
        return ['cancelled'=>$cancelled+$staleCount,'pending_cancelled'=>$cancelled,
            'stale_cancelled'=>$staleCount,
            'campaign'=>'professional_opportunity_v3_202612',
            'provider_paused'=>true,'history_preserved'=>true];
    }finally{
        if($locked){
            try{$db->query('SELECT RELEASE_LOCK('.$quoted.')');}
            catch(Throwable $e){
                adm_log('PROSPECTOR_SAFE_RESET_LOCK_RELEASE_ERROR',[
                    'error'=>mb_substr($e->getMessage(),0,180)
                ]);
            }
        }
    }
}
