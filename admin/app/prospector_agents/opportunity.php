<?php

declare(strict_types=1);

function adm_prospector_opportunity_agent_prepare(int $leadId, bool $markQualified = true): array
{
    $result=adm_prospector_prepare_outreach($leadId);
    if ($markQualified) {
        try {
            adm_db()->prepare("UPDATE prospector_leads
                SET status=CASE WHEN status IN ('new','analyzing') THEN 'qualified' ELSE status END,updated_at=NOW()
                WHERE id=?")->execute([$leadId]);
        } catch (Throwable) {}
    }
    if(function_exists('adm_prospector_contact_event')){
        adm_prospector_contact_event($leadId,'opportunity','opportunity_prepared','','',[
            'template'=>(string)($result['outreach']['template']??$result['template']??'professional_opportunity_v1')
        ]);
    }
    adm_log('PROSPECTOR_AGENT_OPPORTUNITY',[
        'lead_id'=>$leadId,
        'template'=>(string)($result['outreach']['template']??$result['template']??'professional_opportunity_v1'),
        'status'=>'done'
    ]);
    return $result;
}
