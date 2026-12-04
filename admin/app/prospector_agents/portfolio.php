<?php

declare(strict_types=1);

function adm_prospector_contact_event(
    int $leadId,
    string $channel,
    string $eventType,
    string $recipient='',
    string $subject='',
    array $meta=[]
): void {
    if($leadId<=0 || !adm_table_exists('prospector_contact_events')) return;
    $channel=mb_substr(trim($channel),0,30);
    $eventType=mb_substr(trim($eventType),0,40);
    if($channel===''||$eventType==='') return;
    try{
        adm_db()->prepare("INSERT INTO prospector_contact_events
            (lead_id,channel,event_type,recipient,subject,meta_json,occurred_at,created_at)
            VALUES(?,?,?,?,?,?,NOW(),NOW())")
            ->execute([
                $leadId,$channel,$eventType,
                mb_substr(trim($recipient),0,190),
                mb_substr(trim($subject),0,255),
                json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}'
            ]);
    }catch(Throwable $e){
        adm_log('PROSPECTOR_CONTACT_EVENT_ERROR',['lead_id'=>$leadId,'channel'=>$channel,'event'=>$eventType,'error'=>$e->getMessage()]);
    }
}

function adm_prospector_contact_portfolio(int $limit=120): array
{
    if(!adm_table_exists('prospector_leads')||!adm_table_exists('prospector_outreach_queue')) return [];
    $limit=max(1,min(300,$limit));
    $sql="SELECT
        l.id,l.name,l.email,l.phone,l.status,l.score,l.category,l.city,
        e.first_sent_at,e.last_sent_at,e.sent_count,
        q.next_followup_at,COALESCE(q.pending_count,0) pending_count,
        COALESCE(s.suppressed,0) suppressed
      FROM prospector_leads l
      JOIN (
        SELECT lead_id,MIN(occurred_at) first_sent_at,MAX(occurred_at) last_sent_at,COUNT(*) sent_count
        FROM prospector_contact_events
        WHERE (channel='email' AND event_type IN ('sent','followup_sent'))
           OR (channel='whatsapp' AND event_type IN ('whatsapp_sent','whatsapp_followup_sent'))
        GROUP BY lead_id
      ) e ON e.lead_id=l.id
      LEFT JOIN (
        SELECT lead_id,MIN(scheduled_at) next_followup_at,COUNT(*) pending_count
        FROM prospector_outreach_queue
        WHERE channel='email' AND status='pending'
        GROUP BY lead_id
      ) q ON q.lead_id=l.id
      LEFT JOIN (
        SELECT lead_id,MAX(active=1) suppressed
        FROM prospector_suppressions
        GROUP BY lead_id
      ) s ON s.lead_id=l.id
      ORDER BY
        CASE WHEN l.status IN ('replied','proposal','won') THEN 0 ELSE 1 END,
        COALESCE(q.next_followup_at,'2999-12-31') ASC,
        e.last_sent_at DESC
      LIMIT ".$limit;
    try{
        $rows=adm_db()->query($sql)->fetchAll()?:[];
    }catch(Throwable $e){
        adm_log('PROSPECTOR_CONTACT_PORTFOLIO_ERROR',['error'=>$e->getMessage()]);
        return [];
    }
    foreach($rows as &$row){
        $row['id']=(int)$row['id'];
        $row['score']=(int)$row['score'];
        $row['sent_count']=(int)$row['sent_count'];
        $row['pending_count']=(int)$row['pending_count'];
        $row['suppressed']=(bool)($row['suppressed']??false);
        $row['gmail']=adm_prospector_email_is_gmail((string)$row['email']);
        $status=(string)$row['status'];
        if($row['suppressed']){
            $row['next_action']='E-mail bloqueado pelo Guardião';
        }elseif(in_array($status,['replied','proposal','won','discarded'],true)){
            $row['next_action']='Encerrado/avançou';
        }elseif(!empty($row['next_followup_at'])){
            $row['next_action']='Follow-up agendado';
        }else{
            $row['next_action']='Aguardando retorno';
        }
    }
    unset($row);
    return $rows;
}


function adm_prospector_lead_timeline(int $leadId,int $limit=120): array
{
    if($leadId<=0||!adm_table_exists('prospector_leads')) return [];
    $limit=max(10,min(300,$limit));
    try{
        $st=adm_db()->prepare("SELECT id,name,email,status,created_at,updated_at FROM prospector_leads WHERE id=? LIMIT 1");
        $st->execute([$leadId]);
        $lead=$st->fetch();
        if(!$lead) return [];
    }catch(Throwable){return [];}

    $items=[[
        'at'=>(string)($lead['created_at']??''),
        'type'=>'lead_created','channel'=>'system',
        'title'=>'Empresa adicionada à carteira',
        'detail'=>'Oportunidade criada no Prospector.',
        'meta'=>[]
    ]];

    if(adm_table_exists('prospector_contact_events')){
        try{
            $st=adm_db()->prepare("SELECT channel,event_type,recipient,subject,meta_json,occurred_at
                FROM prospector_contact_events WHERE lead_id=? ORDER BY occurred_at ASC,id ASC LIMIT ".$limit);
            $st->execute([$leadId]);
            $labels=[
                'queued'=>'Primeiro contato entrou na fila',
                'sent'=>'E-mail enviado',
                'followup_scheduled'=>'Follow-up agendado',
                'followup_sent'=>'Follow-up enviado',
                'reply'=>'Resposta recebida',
                'auto_reply'=>'Resposta automática recebida',
                'bounce'=>'Bounce definitivo',
                'bounce_soft'=>'Bounce temporário',
                'optout'=>'Pedido para não receber novos contatos',
                'not_interested'=>'Empresa informou que não tem interesse',
                'suppressed'=>'Guardião bloqueou novos envios',
                'failed'=>'Falha no envio',
                'status_changed'=>'Estágio comercial atualizado',
                'analyzed'=>'Empresa analisada',
                'opportunity_prepared'=>'Oportunidade comercial preparada',
                'whatsapp_opened'=>'WhatsApp aberto',
                'whatsapp_sent'=>'WhatsApp confirmado como enviado',
                'whatsapp_followup_sent'=>'Follow-up de valor enviado no WhatsApp',
                'whatsapp_interested'=>'Cliente demonstrou interesse no WhatsApp',
                'whatsapp_won'=>'Cliente fechado pelo WhatsApp',
            ];
            foreach($st->fetchAll()?:[] as $row){
                $meta=json_decode((string)($row['meta_json']??'{}'),true);
                if(!is_array($meta)) $meta=[];
                $type=(string)$row['event_type'];
                $detail=(string)($row['subject']??'');
                if(!empty($meta['preview'])) $detail=(string)$meta['preview'];
                elseif(!empty($meta['reason'])) $detail='Motivo: '.(string)$meta['reason'];
                elseif(!empty($meta['status'])) $detail='Novo estágio: '.(string)$meta['status'];
                elseif(!empty($meta['days'])) $detail='Régua D+'.(int)$meta['days'];
                $items[]=[
                    'at'=>(string)$row['occurred_at'],
                    'type'=>$type,'channel'=>(string)$row['channel'],
                    'title'=>$labels[$type]??ucfirst(str_replace('_',' ',$type)),
                    'detail'=>mb_substr(trim($detail),0,1200),
                    'meta'=>$meta
                ];
            }
        }catch(Throwable $e){
            adm_log('PROSPECTOR_TIMELINE_ERROR',['lead_id'=>$leadId,'error'=>$e->getMessage()]);
        }
    }

    usort($items,static fn($a,$b)=>strcmp((string)$b['at'],(string)$a['at']));
    return array_slice($items,0,$limit);
}


/**
 * WhatsApp return search: search the entire lead table, not the capped
 * "already contacted" portfolio. No email is sent by these queries.
 */
function adm_prospector_crm_search(string $query='',string $view='all',int $limit=80): array
{
    $query=trim(mb_substr($query,0,120));
    $view=in_array($view,['all','emailed','responded','interested','won'],true)?$view:'all';
    $empty=['query'=>$query,'view'=>$view,'rows'=>[],'matching'=>0,
        'total'=>0,'emailed'=>0,'responded'=>0,'contacted'=>0,
        'interested'=>0,'won'=>0];
    if(!adm_table_exists('prospector_leads') || !adm_table_exists('prospector_contact_events'))return $empty;

    $db=adm_db();
    $interestClause="EXISTS(SELECT 1 FROM prospector_contact_events ce
        WHERE ce.lead_id=l.id AND ce.channel='whatsapp'
          AND ce.event_type='whatsapp_interested')";
    $emailedClause="EXISTS(SELECT 1 FROM prospector_contact_events se
        WHERE se.lead_id=l.id AND se.channel='email' AND se.event_type='sent')";
    $responseClause="EXISTS(SELECT 1 FROM prospector_contact_events re
        WHERE re.lead_id=l.id AND (
          (re.channel='email' AND re.event_type='reply')
          OR (re.channel='whatsapp' AND re.event_type='whatsapp_interested')))";
    $where=[];$params=[];
    if($view==='emailed')$where[]=$emailedClause;
    if($view==='responded')$where[]=$responseClause;
    if($view==='won')$where[]="l.status='won'";
    if($view==='interested'){
        $where[]="l.status NOT IN ('won','lost','discarded')";
        $where[]=$interestClause;
    }

    if($query!==''){
        // Escape LIKE wildcards: a customer name must be treated as text.
        $needle='%'.str_replace(['!','%','_'],['!!','!%','!_'],$query).'%';
        $parts=[
            "l.name LIKE ? ESCAPE '!'",
            "l.email LIKE ? ESCAPE '!'",
            "l.phone LIKE ? ESCAPE '!'",
            "l.city LIKE ? ESCAPE '!'",
        ];
        $terms=[$needle,$needle,$needle,$needle];
        if(ctype_digit($query)){
            $parts[]='l.id=?';
            $terms[]=(int)$query;
        }
        $digits=preg_replace('/\\D+/','',$query)?:'';
        if(strlen($digits)>=4){
            $parts[]="REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(l.phone,''),' ',''),'-',''),'(',''),')',''),'+','') LIKE ?";
            $terms[]='%'.$digits.'%';
        }
        $where[]='('.implode(' OR ',$parts).')';
        $params=array_merge($params,$terms);
    }

    $filter=$where?' WHERE '.implode(' AND ',$where):'';
    $limit=max(1,min(150,$limit));
    $count=$db->prepare("SELECT COUNT(*) FROM prospector_leads l".$filter);
    $count->execute($params);
    $matching=(int)$count->fetchColumn();

    $sql="SELECT l.id,l.name,l.email,l.phone,l.category,l.city,l.status,l.score,
        l.updated_at,l.billing_client_id,l.client_sync_status,
        ".$interestClause." AS whatsapp_interested,
        ".$emailedClause." AS email_sent_recorded,
        ".$responseClause." AS response_recorded
        FROM prospector_leads l".$filter."
        ORDER BY
          CASE WHEN l.status='won' THEN 0
               WHEN ".$interestClause." THEN 1 ELSE 2 END,
          l.updated_at DESC,l.score DESC,l.id DESC
        LIMIT ".$limit;
    $st=$db->prepare($sql);
    $st->execute($params);
    $rows=$st->fetchAll()?:[];

    $total=(int)$db->query('SELECT COUNT(*) FROM prospector_leads')->fetchColumn();
    $won=(int)$db->query("SELECT COUNT(*) FROM prospector_leads WHERE status='won'")->fetchColumn();
    $interested=(int)$db->query("SELECT COUNT(*) FROM prospector_leads l
        WHERE l.status NOT IN ('won','lost','discarded') AND ".$interestClause)->fetchColumn();
    // Distinct lead IDs, not sent message count. All funnel metrics are based
    // on recorded contact events, never inferred from score or prospect count.
    $eventStats=$db->query("SELECT
        COUNT(DISTINCT CASE WHEN channel='email' AND event_type='sent'
            THEN lead_id END) emailed,
        COUNT(DISTINCT CASE WHEN (channel='email' AND event_type='reply')
            OR (channel='whatsapp' AND event_type='whatsapp_interested')
            THEN lead_id END) responded,
        COUNT(DISTINCT CASE WHEN (channel='email' AND event_type='sent')
            OR (channel='whatsapp' AND event_type IN ('whatsapp_sent','whatsapp_followup_sent'))
            THEN lead_id END) contacted
        FROM prospector_contact_events
        WHERE (channel='email' AND event_type IN ('sent','reply'))
           OR (channel='whatsapp' AND event_type IN
              ('whatsapp_sent','whatsapp_followup_sent','whatsapp_interested'))")->fetch()?:[];
    foreach($rows as &$row){
        $row['id']=(int)$row['id'];
        $row['score']=(int)$row['score'];
        $row['whatsapp_interested']=(bool)$row['whatsapp_interested'];
        $row['email_sent_recorded']=(bool)($row['email_sent_recorded']??false);
        $row['response_recorded']=(bool)($row['response_recorded']??false);
    }
    unset($row);

    return ['query'=>$query,'view'=>$view,'rows'=>$rows,'matching'=>$matching,
        'total'=>$total,'emailed'=>(int)($eventStats['emailed']??0),
        'responded'=>(int)($eventStats['responded']??0),
        'contacted'=>(int)($eventStats['contacted']??0),
        'interested'=>$interested,'won'=>$won];
}

/**
 * Administrator-reported WhatsApp outcome. Existing leads are updated; no
 * duplicate leads, SMTP messages, or automatic WhatsApp sends are created.
 */
function adm_prospector_crm_whatsapp_outcome(int $leadId,string $decision,string $note=''): array
{
    if(!in_array(strtolower((string)(adm_user()['role']??'')),
        ['administrator','admin','superadmin','owner'],true)){
        throw new RuntimeException('Somente administradores podem registrar a conversão comercial.');
    }
    if($leadId<=0 || !in_array($decision,['interested','won'],true)){
        throw new InvalidArgumentException('Contato ou resultado comercial inválido.');
    }
    if(!adm_table_exists('prospector_leads') || !adm_table_exists('prospector_contact_events')){
        throw new RuntimeException('As tabelas do Prospector não estão disponíveis.');
    }

    $note=trim($note);
    if(mb_strlen($note)>700)throw new InvalidArgumentException('Observação limitada a 700 caracteres.');
    $db=adm_db();
    $st=$db->prepare('SELECT id,name,email,phone,status FROM prospector_leads WHERE id=? LIMIT 1');
    $st->execute([$leadId]);
    $lead=$st->fetch();
    if(!$lead)throw new RuntimeException('Empresa não encontrada na carteira.');

    if($decision==='interested' && (string)$lead['status']==='won'){
        throw new RuntimeException('Este contato já está marcado como cliente. O histórico foi preservado.');
    }

    if($decision==='won'){
        // Existing conversion also links the Billing client without creating
        // a duplicate and records sync errors for operator review.
        if((string)$lead['status']!=='won')adm_prospector_status($leadId,'won');
        elseif(function_exists('adm_prospector_convert_to_client')){
            // A second confirmation may retry a Billing sync that previously
            // failed without creating another client (existing link is checked).
            $linked=$db->prepare("SELECT client_sync_status FROM prospector_leads WHERE id=? LIMIT 1");
            $linked->execute([$leadId]);
            if((string)$linked->fetchColumn()!=='linked')adm_prospector_convert_to_client($leadId);
        }
    }else{
        $db->prepare("UPDATE prospector_leads
            SET status=CASE
                WHEN status IN ('new','analyzing','qualified','prospected','contacted') THEN 'replied'
                ELSE status END,updated_at=NOW()
            WHERE id=?")->execute([$leadId]);
    }

    // Stop pending first contact AND follow-ups for a customer who answered
    // via WhatsApp. Sent/failed history stays untouched and auditable.
    $cancelled=0;
    if(adm_table_exists('prospector_outreach_queue')){
        $st=$db->prepare("UPDATE prospector_outreach_queue
            SET status='cancelled',last_error=?,updated_at=NOW()
            WHERE lead_id=? AND channel='email' AND status='pending'");
        $st->execute([
            $decision==='won'?'Cliente fechado por WhatsApp: interromper prospecção.'
                :'Interesse confirmado por WhatsApp: aguardar atendimento humano.',
            $leadId
        ]);
        $cancelled=$st->rowCount();
    }

    $event=$decision==='won'?'whatsapp_won':'whatsapp_interested';
    $title=$decision==='won'?'Cliente fechado após retorno pelo WhatsApp'
        :'Empresa demonstrou interesse no WhatsApp';
    $user=adm_user();
    adm_prospector_contact_event($leadId,'whatsapp',$event,
        (string)($lead['phone']??''),$title,
        ['preview'=>$note!==''?$note:$title,'source'=>'crm_manual',
         'responsible_user_id'=>(int)($user['id']??0)]);
    adm_audit('prospector_whatsapp_crm_outcome','prospector_lead',(string)$leadId,
        ['outcome'=>$decision,'pending_emails_cancelled'=>$cancelled,
         'user_id'=>(int)($user['id']??0)]);
    return ['lead_id'=>$leadId,'name'=>(string)$lead['name'],
        'decision'=>$decision,'cancelled'=>$cancelled];
}
