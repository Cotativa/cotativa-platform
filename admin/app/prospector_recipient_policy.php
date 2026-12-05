<?php

declare(strict_types=1);

/**
 * Cotativa Prospector — recipient-only commercial policy.
 *
 * These are explicit business preferences, NOT disposable-domain findings.
 * Do not apply to Finance Lab, system alerts, inbound mail, or sender accounts.
 * Only exact recipient domains are excluded (no parent/subdomain wildcard).
 */
function adm_prospector_recipient_domain_excluded(string $address): bool
{
    $email=strtolower(trim($address));
    if(!filter_var($email,FILTER_VALIDATE_EMAIL))return false;
    $at=strrpos($email,'@');
    return $at!==false && in_array(substr($email,$at+1),[
        'bol.com.br',
        'hotmail.com',
    ],true);
}

/** Fail closed before every Prospector SMTP handoff, including manual sends. */
function adm_prospector_recipient_domain_assert_allowed(string $address): void
{
    if(adm_prospector_recipient_domain_excluded($address)){
        throw new RuntimeException(
            'Prospector: envio bloqueado pela regra comercial para @bol.com.br e @hotmail.com.'
        );
    }
}

/** The same policy for SQL queue/counter filters, with validated identifier. */
function adm_prospector_recipient_domain_allowed_sql(string $queueAlias='q'): string
{
    if(!preg_match('/^[a-z][a-z0-9_]*$/iD',$queueAlias)){
        throw new InvalidArgumentException('Alias SQL inválido no filtro comercial de destinatários.');
    }
    return "LOWER(SUBSTRING_INDEX(TRIM(".$queueAlias.".recipient),'@',-1)) "
        ."NOT IN ('bol.com.br','hotmail.com')";
}

/**
 * Cancel already-scheduled commercial emails, never delete history.
 * Idempotent; no other queue, lead records, providers or account settings.
 * Send-level assertion remains mandatory even if DB is offline.
 */
function adm_prospector_recipient_domain_cancel_pending(): int
{
    if(!function_exists('adm_table_exists') || !adm_table_exists('prospector_outreach_queue'))return 0;
    try{
        $db=adm_db();
        $sql="UPDATE prospector_outreach_queue q
            SET q.status='cancelled',
                q.last_error='Regra comercial: domínio de destinatário excluído.',
                q.updated_at=NOW()
            WHERE q.status='pending' AND q.channel='email'
              AND NOT (".adm_prospector_recipient_domain_allowed_sql('q').")";
        $stmt=$db->prepare($sql);
        $stmt->execute();
        $count=$stmt->rowCount();
        if($count>0 && function_exists('adm_log')){
            adm_log('PROSPECTOR_EXCLUDED_RECIPIENTS_CANCELLED',[
                'pending_cancelled'=>$count,'email_sent'=>false,
                'reason'=>'recipient_domain_excluded',
            ]);
        }
        return $count;
    }catch(Throwable $e){
        if(function_exists('adm_log'))adm_log('PROSPECTOR_EXCLUDED_RECIPIENTS_CANCEL_ERROR',[
            'error'=>mb_substr($e->getMessage(),0,180),'email_sent'=>false,
        ]);
        return 0;
    }
}
