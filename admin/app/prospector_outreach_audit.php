<?php

declare(strict_types=1);

require_once __DIR__.'/prospector_agents/approved_outreach.php';

/**
 * Somente leitura: explica falhas historicas e por que rascunhos V2 aprovados
 * ainda nao geraram uma fila. Nunca muda status, verifica caixa ou envia SMTP.
 */
function adm_prospector_outreach_audit_snapshot(int $maxDrafts=80): array
{
    $out=[
        'history_ok'=>false,'history_error'=>'','campaigns'=>[],
        'failure_families'=>[],'failure_total'=>0,
        'drafts_ok'=>false,'drafts_error'=>'','drafts'=>[],
        'draft_counts'=>[],'drafts_sampled'=>0,'drafts_truncated'=>false,
        'active_campaign'=>adm_prospector_active_campaign()
    ];
    if(!adm_table_exists('prospector_outreach_queue')){
        $out['history_error']='Tabela de histórico da fila indisponível.';
        $out['drafts_error']='Histórico da fila indisponível para comparar destinatários.';
        return $out;
    }

    try{
        $db=adm_db();
        // Contar o historico inteiro (sem emails ou mensagens confidenciais).
        $out['campaigns']=$db->query("SELECT campaign_key,COUNT(*) AS total,
                COALESCE(SUM(status='failed'),0) AS failed,
                COALESCE(SUM(status='sent'),0) AS sent,
                COALESCE(SUM(status='cancelled'),0) AS cancelled
              FROM prospector_outreach_queue WHERE channel='email'
              GROUP BY campaign_key ORDER BY failed DESC,total DESC LIMIT 20")
            ->fetchAll(PDO::FETCH_ASSOC)?:[];

        // Agrupamento indicativo; uma falha da fila pode ocorrer ANTES de SMTP.
        $familySql="CASE
            WHEN last_error IS NULL OR TRIM(last_error)='' THEN 'sem_detalhe'
            WHEN LOWER(last_error) LIKE '%rascunho%'
              OR LOWER(last_error) LIKE '%proposta%'
              OR LOWER(last_error) LIKE '%identidade%'
              OR LOWER(last_error) LIKE '%preflight%'
              OR LOWER(last_error) LIKE '%draft%' THEN 'proposta_ou_identidade'
            WHEN LOWER(last_error) LIKE '%smtp%'
              OR LOWER(last_error) LIKE '%connection%'
              OR LOWER(last_error) LIKE '%authentic%'
              OR LOWER(last_error) LIKE '%transport%'
              OR LOWER(last_error) LIKE '%timed out%' THEN 'transporte_ou_autenticacao'
            WHEN LOWER(last_error) LIKE '%verif%'
              OR LOWER(last_error) LIKE '%mailbox%'
              OR LOWER(last_error) LIKE '%destinat%'
              OR LOWER(last_error) LIKE '%endereco%'
              OR LOWER(last_error) LIKE '%endereço%' THEN 'validacao_do_contato'
            WHEN LOWER(last_error) LIKE '%quota%'
              OR LOWER(last_error) LIKE '%limite%'
              OR LOWER(last_error) LIKE '%capacity%'
              OR LOWER(last_error) LIKE '%cota%' THEN 'cotas_ou_limites'
            WHEN LOWER(last_error) LIKE '%guard%'
              OR LOWER(last_error) LIKE '%bounce%'
              OR LOWER(last_error) LIKE '%supress%'
              OR LOWER(last_error) LIKE '%bloquead%' THEN 'guardiao_ou_suppressao'
            ELSE 'outros_a_investigar' END";
        $out['failure_families']=$db->query("SELECT ".$familySql." AS family_code,
              COUNT(*) AS total
              FROM prospector_outreach_queue
              WHERE channel='email' AND status='failed'
              GROUP BY family_code ORDER BY total DESC")
            ->fetchAll(PDO::FETCH_ASSOC)?:[];
        foreach($out['failure_families'] as $family){
            $out['failure_total']+=(int)($family['total']??0);
        }
        $out['history_ok']=true;
    }catch(Throwable $e){
        $out['history_error']='Falha ao consolidar o histórico da fila.';
        adm_log('PROSPECTOR_OUTREACH_AUDIT_HISTORY_ERROR',['error'=>mb_substr($e->getMessage(),0,200)]);
    }

    $needed=['prospector_stage_jobs','prospector_screening_jobs','prospector_leads',
        'prospector_email_verifications','prospector_mail_intelligence','prospector_suppressions'];
    foreach($needed as $table){
        if(!adm_table_exists($table)){
            $out['drafts_error']='Etapas da qualificação ainda não estão disponíveis.';
            return $out;
        }
    }
    try{
        $maxDrafts=max(1,min(200,$maxDrafts));
        // EXPLICA, mas nao autoriza. O enfileirador ainda faz a revisao integral
        // do Guardian, historico global, provedor, score, quotas e identidade.
        $titanGate=adm_table_exists('cotativa_titan_bounce_blocks')
            ?"EXISTS(SELECT 1 FROM cotativa_titan_bounce_blocks t
                WHERE t.email_key=a.approach_recipient_key AND t.active=1)"
            :"0";
        $eventGate=adm_table_exists('prospector_contact_events')
            ?"EXISTS(SELECT 1 FROM prospector_contact_events e
                WHERE e.lead_id=l.id
                  AND e.event_type IN ('sent','sent_confirmed','reply','optout','not_interested','bounce'))"
            :"0";
        $sql="SELECT a.id AS approach_job_id,a.approach_recipient_key,
                a.stage_result_json AS draft_json,a.updated_at AS draft_at,
                s.company_json,s.segment,s.search_run_id,
                d.diagnosis_result_json,m.stage_result_json AS mail_result,
                l.id AS lead_id,l.email AS lead_email,l.status AS lead_status,
                l.source AS lead_source,l.source_type AS lead_source_type,l.source_id AS lead_source_id,
                v.status AS verification_status,v.checked_at AS verification_checked_at,
                mi.status AS risk_status,mi.risk_score,
                (SELECT q.status FROM prospector_outreach_queue q
                    WHERE q.channel='email' AND q.recipient_key=a.approach_recipient_key
                    ORDER BY q.updated_at DESC,q.id DESC LIMIT 1) AS previous_queue_status,
                EXISTS(SELECT 1 FROM prospector_suppressions su
                    WHERE su.email_key=a.approach_recipient_key AND su.active=1) AS suppressed,
                ".$titanGate." AS titan_blocked,
                ".$eventGate." AS prior_contact_event
              FROM prospector_stage_jobs a
              JOIN prospector_screening_jobs s ON s.id=a.screening_id AND s.status='approved'
              JOIN prospector_stage_jobs d ON d.screening_id=a.screening_id
                  AND d.stage='diagnosis' AND d.status='done'
              JOIN prospector_stage_jobs g ON g.screening_id=a.screening_id
                  AND g.stage='guardian' AND g.status='done'
              JOIN prospector_stage_jobs m ON m.screening_id=a.screening_id
                  AND m.stage='mail_intelligence' AND m.status='done'
              LEFT JOIN prospector_leads l ON l.id=CAST(
                  JSON_UNQUOTE(JSON_EXTRACT(d.diagnosis_result_json,'$.lead_id')) AS UNSIGNED)
              LEFT JOIN prospector_email_verifications v ON v.email_key=a.approach_recipient_key
              LEFT JOIN prospector_mail_intelligence mi ON mi.email_key=a.approach_recipient_key
              WHERE a.stage='approach' AND a.status='done'
                  AND a.approach_recipient_key IS NOT NULL
                  AND JSON_UNQUOTE(JSON_EXTRACT(d.diagnosis_result_json,'$.proposal.template'))='professional_opportunity_v2'
              ORDER BY a.updated_at DESC,a.id DESC LIMIT ".($maxDrafts+1);
        $rows=adm_db()->query($sql)->fetchAll(PDO::FETCH_ASSOC)?:[];
        $out['drafts_truncated']=count($rows)>$maxDrafts;
        $rows=array_slice($rows,0,$maxDrafts);
        $out['drafts_sampled']=count($rows);
        foreach($rows as $row){
            $company=json_decode((string)($row['company_json']??''),true);
            $company=is_array($company)?$company:[];
            $lead=[
                'id'=>(int)($row['lead_id']??0),
                'email'=>(string)($row['lead_email']??''),
                'status'=>(string)($row['lead_status']??''),
                'source'=>(string)($row['lead_source']??''),
                'source_type'=>(string)($row['lead_source_type']??''),
                'source_id'=>(string)($row['lead_source_id']??'')
            ];
            $reason=null;
            $payload=adm_prospector_approved_outreach_payload($row,$lead,[],$reason);
            $previous=(string)($row['previous_queue_status']??'');
            if($payload===null){
                $code='snapshot_'.(string)($reason??'incompleto');
                $label='Proposta ou identidade salva precisa de revisão';
            }elseif(!empty($row['suppressed'])||!empty($row['titan_blocked'])){
                $code='suprimido';$label='Endereço bloqueado pelo Guardião';
            }elseif($previous!==''){
                $code='historico_'.$previous;
                $label=$previous==='failed'
                    ?'Tentativa anterior com falha; não reenviar'
                    :($previous==='sent'?'Contato anterior enviado; não repetir'
                        :'Endereço já consta em outra fila; não duplicar');
            }elseif(!empty($row['prior_contact_event'])){
                $code='contato_anterior';$label='Histórico comercial anterior; conferir';
            }elseif((string)($row['verification_status']??'')!=='confirmed'){
                $code='caixa_nao_confirmada';$label='Caixa postal sem confirmação profissional';
            }elseif((strtotime((string)($row['verification_checked_at']??''))?:0)<time()-120*86400){
                $code='confirmacao_vencida';$label='Confirmação da caixa ultrapassou 120 dias';
            }elseif((int)($row['risk_score']??0)>=75||(string)($row['risk_status']??'')==='blocked'){
                $code='risco_alto';$label='Risco de endereço identificado';
            }else{
                $code='preflight_final';$label='Sem veto identificado aqui; depende do preflight';
            }
            $out['draft_counts'][$code]=($out['draft_counts'][$code]??0)+1;
            $out['drafts'][]=[
                'lead_id'=>$lead['id'],
                'company'=>mb_substr(trim((string)($company['name']??$company['display_name']??'Empresa sem nome')),0,130),
                'segment'=>mb_substr((string)($row['segment']??''),0,100),
                'reason_code'=>$code,'reason_label'=>$label,
                'updated_at'=>(string)($row['draft_at']??'')
            ];
        }
        $out['drafts_ok']=true;
    }catch(Throwable $e){
        $out['drafts_error']='Não foi possível auditar as propostas aprovadas.';
        adm_log('PROSPECTOR_OUTREACH_AUDIT_DRAFT_ERROR',['error'=>mb_substr($e->getMessage(),0,200)]);
    }
    return $out;
}
