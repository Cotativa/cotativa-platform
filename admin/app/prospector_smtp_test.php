<?php

declare(strict_types=1);

/**
 * Real SMTP self-test for Prospector administrators.
 *
 * This intentionally does NOT send to leads, use the outreach queue, confirm
 * recipient verification, or change the Guardian/provider safety pause.
 * Destinations are restricted to Prospector mailboxes already tested by the
 * operator. SMTP acceptance still requires checking the destination inbox.
 */
function adm_prospector_smtp_test_destinations(array $senders): array
{
    $out=[];
    foreach($senders as $sender){
        $address=strtolower(trim((string)($sender['email']??'')));
        if((int)($sender['id']??0)<1 ||
           !filter_var($address,FILTER_VALIDATE_EMAIL) ||
           empty($sender['smtp_test_ok_at']) || empty($sender['imap_test_ok_at']))continue;
        $out[$address]=$address;
    }
    return array_values($out);
}

function adm_prospector_smtp_test_last(): array
{
    $last=adm_setting('prospector_smtp_last_test',[]);
    return is_array($last)?$last:[];
}

function adm_prospector_smtp_test_send(int $senderId,string $recipient,bool $confirmed): array
{
    adm_prospector_mail_accounts_admin();
    if(!$confirmed)throw new RuntimeException('Confirme que o destino é uma caixa sua de teste.');
    if($senderId<1)throw new RuntimeException('Selecione uma conta remetente cadastrada.');
    $recipient=strtolower(trim($recipient));
    if(!filter_var($recipient,FILTER_VALIDATE_EMAIL) || strlen($recipient)>190){
        throw new RuntimeException('Destinatário de teste inválido.');
    }

    $senders=adm_prospector_email_senders(false);
    $destinations=adm_prospector_smtp_test_destinations($senders);
    if(!in_array($recipient,$destinations,true)){
        throw new RuntimeException('Por segurança, escolha uma caixa SMTP/IMAP já testada no próprio Prospector.');
    }
    $sender=null;
    foreach($senders as $row){
        if((int)($row['id']??0)===$senderId){$sender=$row;break;}
    }
    if(!$sender || empty($sender['active']) || empty($sender['smtp_test_ok_at']) ||
       empty($sender['imap_test_ok_at']) || empty($sender['password_configured']) ||
       empty($sender['available'])){
        throw new RuntimeException('O remetente precisa estar ativo, autenticado em SMTP/IMAP e dentro da sua cota.');
    }
    if(!adm_table_exists('prospector_email_sender_usage')){
        throw new RuntimeException('Histórico de cotas indisponível. Atualize a Cotativa antes de testar envios.');
    }

    // Separate lock serializes diagnostic tests, without weakening the global
    // Prospector quota lock used for real sends.
    $db=adm_db();
    $lockName='cotativa_prospector_smtp_self_test_v1';
    $lock=$db->quote($lockName);
    $locked=(int)($db->query('SELECT GET_LOCK('.$lock.',5)')->fetchColumn()?:0)===1;
    if(!$locked)throw new RuntimeException('Outro teste SMTP está em andamento. Verifique o resultado antes de repetir.');

    try{
        $st=$db->prepare("SELECT COUNT(*) FROM prospector_email_sender_usage
            WHERE LOWER(sender_email)=LOWER(?)
              AND send_type='smtp_test'
              AND sent_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)");
        $st->execute([(string)$sender['email']]);
        if((int)($st->fetchColumn()?:0)>=3){
            throw new RuntimeException('Limite de três testes de envio desta conta nas últimas 24 horas.');
        }

        $from=strtolower(trim((string)$sender['email']));
        $subject='Teste SMTP Prospector Cotativa';
        $text="Teste real de envio SMTP do Prospector Cotativa.\n\n"
            ."Remetente: ".$from."\n"
            ."Destinatário: ".$recipient."\n\n"
            ."A mensagem foi enviada exclusivamente para verificar entrega entre caixas administradas por você.\n"
            ."Este teste não libera a prospecção comercial nem altera o Guardião.";
        $fromHtml=htmlspecialchars($from,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $recipientHtml=htmlspecialchars($recipient,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<!doctype html><html lang="pt-BR"><head><meta charset="UTF-8"></head>'
            .'<body style="margin:0;background:#f3f7f9;padding:30px 12px;font-family:Arial,sans-serif;color:#143047">'
            .'<main style="max-width:620px;margin:auto;background:#fff;border-radius:16px;overflow:hidden;border:1px solid #e0ebf1">'
            .'<header style="padding:26px 30px;background:#061e2e;color:#fff">'
            .'<strong style="font-size:23px;letter-spacing:3px">COTATIVA<span style="color:#38c779">.</span></strong>'
            .'<p style="margin:8px 0 0;color:#a7c0ce;font-size:12px">PROSPECTOR · TESTE DE ENTREGA SMTP</p></header>'
            .'<section style="padding:30px"><h1 style="margin:0 0 18px;font-size:24px">Teste SMTP Prospector</h1>'
            .'<div style="padding:20px;border-left:4px solid #1b9b6a;background:#f1faf6;border-radius:9px">'
            .'<small style="font-weight:bold;color:#3b8061">TESTE CONTROLADO</small>'
            .'<h2 style="margin:9px 0 0;color:#155b42">Mensagem aceita para envio</h2></div>'
            .'<p style="line-height:1.7">Este e-mail foi gerado pelo módulo de testes do Prospector Cotativa.</p>'
            .'<p style="font-size:14px;line-height:1.8"><strong>Remetente:</strong> '.$fromHtml
            .'<br><strong>Destino:</strong> '.$recipientHtml.'</p>'
            .'<p style="color:#617889;font-size:13px;line-height:1.7">Esta mensagem não ativa a fila de prospecção, '
            .'não confirma outros destinatários e não altera os bloqueios de segurança.</p>'
            .'</section><footer style="padding:15px 30px;background:#f5f8fb;color:#728697;font-size:12px">'
            .'Cotativa · Tecnologia para negócios</footer></main></body></html>';

        // This shared function enforces the individual and global 24-hour
        // quotas, and records send_type=smtp_test after SMTP accepts data.
        $config=adm_prospector_mail_account_smtp_override($sender);
        adm_prospector_email_send_with_quota($recipient,$subject,$html,$text,
            $config,$from,0,'smtp_test');

        $when=adm_now();
        try{
            adm_set_setting('prospector_smtp_last_test',[
                'sender'=>$from,'recipient'=>$recipient,'sent_at'=>$when,
                'status'=>'smtp_accepted'
            ],'json');
        }catch(Throwable $e){
            adm_log('PROSPECTOR_SMTP_TEST_LAST_SAVE_ERROR',[
                'sender'=>$from,'error'=>mb_substr($e->getMessage(),0,160)
            ]);
        }
        adm_audit('prospector_smtp_self_test_sent','prospector_email_sender',(string)$senderId,[
            'sender'=>$from,'recipient'=>$recipient,'sent_at'=>$when,
            'purpose'=>'own_mailboxes_only','outreach_queue_unchanged'=>true
        ]);
        return ['ok'=>true,'sender'=>$from,'recipient'=>$recipient,
            'sent_at'=>$when,'status'=>'smtp_accepted'];
    }finally{
        try{$db->query('SELECT RELEASE_LOCK('.$lock.')');}
        catch(Throwable $e){
            adm_log('PROSPECTOR_SMTP_TEST_UNLOCK_ERROR',[
                'error'=>mb_substr($e->getMessage(),0,160)
            ]);
        }
    }
}
