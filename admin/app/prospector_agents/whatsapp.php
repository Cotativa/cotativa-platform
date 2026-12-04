<?php

declare(strict_types=1);

function adm_prospector_whatsapp_phone(string $value): string
{
    $digits=preg_replace('/\D+/','',$value)?:'';
    $digits=ltrim($digits,'0');
    if($digits==='' ) return '';
    if((strlen($digits)===10||strlen($digits)===11) && !str_starts_with($digits,'55')) $digits='55'.$digits;
    return $digits;
}

function adm_prospector_whatsapp_lead(int $leadId): array
{
    if($leadId<=0) throw new RuntimeException('Oportunidade inválida.');
    $st=adm_db()->prepare("SELECT * FROM prospector_leads WHERE id=? LIMIT 1");
    $st->execute([$leadId]);
    $row=$st->fetch();
    if(!$row) throw new RuntimeException('Oportunidade não encontrada.');
    return adm_prospector_public_lead($row);
}

function adm_prospector_whatsapp_message_for_lead(array $lead): string
{
    $outreach=(array)($lead['intelligence']['analysis']['outreach']??[]);
    $message=trim((string)($outreach['whatsapp_message']??''));
    if($message===''){
        $analysis=(array)($lead['intelligence']['analysis']??[]);
        $technical=(array)($lead['intelligence']['technical_overlay']??[]);
        $fallback=adm_prospector_outreach_fallback($lead,$analysis,$technical);
        $message=trim((string)($fallback['whatsapp_message']??''));
    }
    $message=adm_prospector_naturalize_category_copy($message,(string)($lead['category']??''));
    return mb_substr($message,0,1600);
}

function adm_prospector_whatsapp_followup_message_for_lead(array $lead): string
{
    $message="Oi! Passando só para complementar uma ideia que pode fazer bastante sentido para vocês.

Ter um site bem estruturado não é apenas estar na internet. Ele pode funcionar como uma base para campanhas no Google, levando até vocês pessoas que já estão procurando pelo serviço e têm uma intenção muito mais clara de pedir orçamento e contratar.

E não precisa começar com um investimento alto. É possível iniciar as campanhas com cerca de R$ 18 por dia em mídia e ir aumentando gradualmente conforme os contatos e novas oportunidades de negócio forem surgindo.

A proposta da Cotativa não é simplesmente conquistar mais um cliente, mas construir uma parceria e crescer junto com a empresa.

Fique tranquilo, não vamos ficar insistindo com mensagens. Quero apenas deixar essa oportunidade aberta para vocês.

Se ficou alguma dúvida ou quiser entender melhor como eu faria isso para a sua empresa, podemos conversar por telefone. Tenho o maior prazer em explicar de forma simples e sem compromisso.

Equipe Cotativa
www.cotativa.com";
    return mb_substr($message,0,2200);
}

function adm_prospector_whatsapp_url_for_lead(array $lead,string $message=''): string
{
    $phone=adm_prospector_whatsapp_phone((string)($lead['phone']??''));
    if($phone==='') return '';
    if($message==='') $message=adm_prospector_whatsapp_message_for_lead($lead);
    return 'whatsapp://send?phone='.$phone.($message!==''?'&text='.rawurlencode($message):'');
}

function adm_prospector_whatsapp_record(int $leadId,string $eventType,string $message='manual'): array
{
    if(!in_array($eventType,['whatsapp_opened','whatsapp_sent','whatsapp_followup_sent'],true)){
        throw new RuntimeException('Evento de WhatsApp inválido.');
    }
    $lead=adm_prospector_whatsapp_lead($leadId);
    $phone=adm_prospector_whatsapp_phone((string)($lead['phone']??''));
    if($phone==='') throw new RuntimeException('Esta empresa não possui telefone válido para WhatsApp.');

    if(in_array((string)($lead['status']??''),['won','lost','discarded'],true)){
        throw new RuntimeException('Esta oportunidade está encerrada e não deve receber nova abordagem.');
    }

    $prepared=$eventType==='whatsapp_followup_sent'
        ?adm_prospector_whatsapp_followup_message_for_lead($lead)
        :adm_prospector_whatsapp_message_for_lead($lead);
    if($message==='manual'||trim($message)==='') $message=$prepared;
    $message=mb_substr(trim($message),0,1600);

    $user=adm_user();
    $meta=[
        'message'=>$message,
        'responsible_user_id'=>(int)($user['id']??0),
        'responsible_name'=>(string)($user['name']??''),
        'source'=>'prospector_manual_whatsapp',
    ];

    if(function_exists('adm_prospector_contact_event')){
        adm_prospector_contact_event(
            $leadId,'whatsapp',$eventType,
            $phone,
            $eventType==='whatsapp_opened'
                ?'WhatsApp aberto'
                :($eventType==='whatsapp_followup_sent'?'Follow-up de valor enviado pelo WhatsApp':'WhatsApp enviado pelo fluxo manual'),
            $meta
        );
    }

    $nextStatus=$eventType==='whatsapp_opened'?'prospected':'contacted';
    if($eventType==='whatsapp_opened'){
        adm_db()->prepare("UPDATE prospector_leads
            SET status=CASE WHEN status IN ('new','analyzing','qualified') THEN 'prospected' ELSE status END,
                updated_at=NOW()
            WHERE id=?")->execute([$leadId]);
    }else{
        adm_db()->prepare("UPDATE prospector_leads
            SET status=CASE WHEN status IN ('new','analyzing','qualified','prospected') THEN 'contacted' ELSE status END,
                updated_at=NOW()
            WHERE id=?")->execute([$leadId]);
    }

    adm_audit(
        $eventType==='whatsapp_opened'
            ?'prospector_whatsapp_opened'
            :($eventType==='whatsapp_followup_sent'?'prospector_whatsapp_followup_sent':'prospector_whatsapp_sent'),
        'prospector_lead',(string)$leadId,
        ['phone'=>$phone,'responsible_user_id'=>(int)($user['id']??0)]
    );
    adm_log(strtoupper('PROSPECTOR_'.$eventType),[
        'lead_id'=>$leadId,'phone'=>$phone,'responsible_user_id'=>(int)($user['id']??0)
    ]);

    $fresh=adm_prospector_whatsapp_lead($leadId);
    return [
        'lead'=>$fresh,
        'url'=>adm_prospector_whatsapp_url_for_lead($fresh,$message),
        'message'=>$message,
        'event'=>$eventType,
        'status'=>(string)($fresh['status']??$nextStatus),
    ];
}

function adm_prospector_whatsapp_summary(): array
{
    $out=['opened_today'=>0,'sent_today'=>0,'followup_sent_today'=>0,'pending_confirmation'=>0,'sent_total'=>0];
    if(!adm_table_exists('prospector_contact_events')) return $out;
    try{
        $row=adm_db()->query("SELECT
            SUM(channel='whatsapp' AND event_type='whatsapp_opened' AND DATE(occurred_at)=CURDATE()) opened_today,
            SUM(channel='whatsapp' AND event_type='whatsapp_sent' AND DATE(occurred_at)=CURDATE()) sent_today,
            SUM(channel='whatsapp' AND event_type='whatsapp_followup_sent' AND DATE(occurred_at)=CURDATE()) followup_sent_today,
            SUM(channel='whatsapp' AND event_type='whatsapp_sent') sent_total
          FROM prospector_contact_events")->fetch()?:[];
        $out['opened_today']=(int)($row['opened_today']??0);
        $out['sent_today']=(int)($row['sent_today']??0);
        $out['followup_sent_today']=(int)($row['followup_sent_today']??0);
        $out['sent_total']=(int)($row['sent_total']??0);

        $out['pending_confirmation']=(int)(adm_db()->query("SELECT COUNT(*) FROM (
            SELECT lead_id,
              MAX(CASE WHEN event_type='whatsapp_opened' THEN occurred_at END) last_opened,
              MAX(CASE WHEN event_type='whatsapp_sent' THEN occurred_at END) last_sent
            FROM prospector_contact_events
            WHERE channel='whatsapp' AND event_type IN ('whatsapp_opened','whatsapp_sent')
            GROUP BY lead_id
            HAVING last_opened IS NOT NULL AND (last_sent IS NULL OR last_opened>last_sent)
          ) x")->fetchColumn()?:0);
    }catch(Throwable){}
    return $out;
}

function adm_prospector_whatsapp_pending(int $limit=80): array
{
    if(!adm_table_exists('prospector_contact_events')||!adm_table_exists('prospector_leads')) return [];
    $limit=max(1,min(200,$limit));
    try{
        return adm_db()->query("SELECT l.id,l.name,l.phone,l.email,l.status,l.score,l.category,l.city,
            x.last_opened,x.last_sent
          FROM prospector_leads l
          JOIN (
            SELECT lead_id,
              MAX(CASE WHEN event_type='whatsapp_opened' THEN occurred_at END) last_opened,
              MAX(CASE WHEN event_type='whatsapp_sent' THEN occurred_at END) last_sent
            FROM prospector_contact_events
            WHERE channel='whatsapp' AND event_type IN ('whatsapp_opened','whatsapp_sent')
            GROUP BY lead_id
            HAVING last_opened IS NOT NULL AND (last_sent IS NULL OR last_opened>last_sent)
          ) x ON x.lead_id=l.id
          WHERE l.status NOT IN ('won','lost','discarded')
          ORDER BY x.last_opened ASC,l.score DESC
          LIMIT ".$limit)->fetchAll()?:[];
    }catch(Throwable $e){
        adm_log('PROSPECTOR_WHATSAPP_PENDING_ERROR',['error'=>$e->getMessage()]);
        return [];
    }
}

function adm_prospector_whatsapp_ready(int $limit=120): array
{
    if(!adm_table_exists('prospector_leads')) return [];
    $limit=max(1,min(300,$limit));
    try{
        $blacklistFilter='';
        if(adm_table_exists('prospector_suppressions')){
            $blacklistFilter=" AND NOT EXISTS (
              SELECT 1 FROM prospector_suppressions s
              WHERE s.active=1
                AND prospector_leads.email IS NOT NULL
                AND prospector_leads.email<>''
                AND s.email_key=SHA2(LOWER(TRIM(prospector_leads.email)),256)
            )";
        }
        $rows=adm_db()->query("SELECT * FROM prospector_leads
          WHERE phone IS NOT NULL AND phone<>''
            AND status IN ('analyzing','qualified','prospected','contacted')
            AND NOT EXISTS (
              SELECT 1
              FROM prospector_contact_events ws
              WHERE ws.lead_id=prospector_leads.id
                AND ws.channel='whatsapp'
                AND ws.event_type='whatsapp_sent'
            )
            ".$blacklistFilter."
          ORDER BY
            CASE status
              WHEN 'qualified' THEN 0
              WHEN 'analyzing' THEN 1
              WHEN 'prospected' THEN 2
              WHEN 'contacted' THEN 3
              ELSE 4
            END,
            score DESC,updated_at DESC
          LIMIT ".$limit)->fetchAll()?:[];
        return array_map('adm_prospector_public_lead',$rows);
    }catch(Throwable $e){
        adm_log('PROSPECTOR_WHATSAPP_READY_ERROR',['error'=>$e->getMessage()]);
        return [];
    }
}

function adm_prospector_whatsapp_followup_ready(int $limit=120): array
{
    if(!adm_table_exists('prospector_leads')||!adm_table_exists('prospector_contact_events')) return [];
    $limit=max(1,min(300,$limit));
    try{
        $blacklistFilter='';
        if(adm_table_exists('prospector_suppressions')){
            $blacklistFilter=" AND NOT EXISTS (
              SELECT 1 FROM prospector_suppressions s
              WHERE s.active=1
                AND l.email IS NOT NULL
                AND l.email<>''
                AND s.email_key=SHA2(LOWER(TRIM(l.email)),256)
            )";
        }
        $rows=adm_db()->query("SELECT l.*,x.first_whatsapp_sent_at
          FROM prospector_leads l
          JOIN (
            SELECT lead_id,MIN(occurred_at) first_whatsapp_sent_at
            FROM prospector_contact_events
            WHERE channel='whatsapp' AND event_type='whatsapp_sent'
            GROUP BY lead_id
          ) x ON x.lead_id=l.id
          WHERE l.phone IS NOT NULL AND l.phone<>''
            AND l.status IN ('analyzing','qualified','prospected','contacted')
            AND NOT EXISTS (
              SELECT 1 FROM prospector_contact_events wf
              WHERE wf.lead_id=l.id
                AND wf.channel='whatsapp'
                AND wf.event_type='whatsapp_followup_sent'
            )
            ".$blacklistFilter."
          ORDER BY x.first_whatsapp_sent_at ASC,l.score DESC
          LIMIT ".$limit)->fetchAll()?:[];
        $out=[];
        foreach($rows as $row){
            $lead=adm_prospector_public_lead($row);
            $lead['first_whatsapp_sent_at']=(string)($row['first_whatsapp_sent_at']??'');
            $out[]=$lead;
        }
        return $out;
    }catch(Throwable $e){
        adm_log('PROSPECTOR_WHATSAPP_FOLLOWUP_READY_ERROR',['error'=>$e->getMessage()]);
        return [];
    }
}

