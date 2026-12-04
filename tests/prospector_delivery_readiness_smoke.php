<?php

declare(strict_types=1);

/** Read-only regression: no SMTP, real queue mutation or external network. */
$GLOBALS['delivery_settings']=[
    'prospector_autopilot_enabled'=>true,
    'prospector_pipeline_outreach_enabled'=>true,
    'prospector_autopilot_last_cycle_at'=>date('Y-m-d H:i:s'),
    'worker_lane_central_last_success_at'=>date('Y-m-d H:i:s'),
    'worker_lane_central_last_status'=>'healthy',
    'prospector_autopilot_last_email_at'=>'',
];
$GLOBALS['delivery_gate']=[
    'allowed'=>false,'reason'=>'provider_safety_pause','safety_paused'=>true,
    'bounce_hour'=>0,'bounce_day'=>0
];
$GLOBALS['delivery_eligible']=2;
$GLOBALS['delivery_pending']=5;
$GLOBALS['delivery_due_override']=null;
$GLOBALS['delivery_failed_total']=0;
$GLOBALS['delivery_failed_current']=0;
$GLOBALS['delivery_statements']=[];

function adm_setting(string $key,mixed $default=null): mixed {
    return $GLOBALS['delivery_settings'][$key]??$default;
}
function adm_prospector_guardian_delivery_gate(): array {
    return $GLOBALS['delivery_gate'];
}
function adm_prospector_email_sender_capacity(): array {
    return ['active_senders'=>1,'available_senders'=>1,'global_remaining'=>70,
        'global_limit'=>80,'global_sent'=>10,'remaining_total'=>70,'global_reason'=>''];
}
function adm_table_exists(string $table): bool { return true; }
function adm_now(): string { return date('Y-m-d H:i:s'); }
function adm_prospector_active_campaign(): string { return 'professional_opportunity_v1'; }
function adm_log(string $event,array $meta=[]): void {
    throw new RuntimeException('Unexpected diagnostic logging: '.$event);
}
class DeliveryResult {
    public function __construct(private mixed $payload){}
    public function execute(array $params=[]): bool {
        if($params!==[] && $params!==[adm_prospector_active_campaign(),adm_prospector_active_campaign(),adm_prospector_active_campaign()]){
            throw new RuntimeException('Campaign failure query must bind the active campaign');
        }
        return true;
    }
    public function fetch(): array {return is_array($this->payload)?$this->payload:[];}
    public function fetchColumn(): mixed {return $this->payload;}
}
class DeliveryDatabase {
    public function prepare(string $sql): DeliveryResult {
        if(!str_contains($sql,'campaign_key=?')){
            throw new RuntimeException('Campaign failure count must use bound SQL');
        }
        return $this->query($sql);
    }
    public function query(string $sql): DeliveryResult {
        if(!preg_match('/^SELECT\s/i',trim($sql)))throw new RuntimeException('Readiness must execute SELECT only');
        $GLOBALS['delivery_statements'][]=$sql;
        if(str_contains($sql,'COALESCE(SUM(status=')){
            return new DeliveryResult([
                'pending'=>$GLOBALS['delivery_pending'],
                'due'=>$GLOBALS['delivery_due_override']??min(3,$GLOBALS['delivery_pending']),
                'failed'=>$GLOBALS['delivery_failed_total'],
                'failed_current'=>$GLOBALS['delivery_failed_current']
            ]);
        }
        if(str_contains($sql,'FROM prospector_outreach_queue q')){
            if(!str_contains($sql,"JSON_EXTRACT(d.diagnosis_result_json,'$.proposal.template')")
                || !str_contains($sql,"v.status='confirmed'")
                || !str_contains($sql,"v.checked_at>=DATE_SUB(NOW(),INTERVAL 120 DAY)")
                || !str_contains($sql,'prospector_suppressions')
                || str_contains($sql,'pi.ai_analysis_json LIKE')){
                throw new RuntimeException('Eligible count must match actual dispatcher filters');
            }
            return new DeliveryResult($GLOBALS['delivery_eligible']);
        }
        if(str_contains($sql,'FROM prospector_email_verifications')){
            return new DeliveryResult(3);
        }
        if(str_contains($sql,'FROM prospector_email_sender_usage')){
            return new DeliveryResult('2026-12-02 12:00:00');
        }
        throw new RuntimeException('Unexpected diagnostic SQL: '.$sql);
    }
}
function adm_db(): DeliveryDatabase {
    static $db;
    return $db??=new DeliveryDatabase();
}
require dirname(__DIR__).'/admin/app/prospector_delivery_readiness.php';
function ensure(bool $value,string $message): void {
    if(!$value)throw new RuntimeException($message);
}
$blocked=adm_prospector_delivery_readiness();
ensure($blocked['ok']===true && $blocked['ready']===false,'Guardian pause must block automatic delivery');
ensure(count($blocked['checks'])===7,'All seven independent checks must appear');
ensure($blocked['guardian']['safety_paused']===true,'Explicit provider pause must remain visible');
ensure($blocked['queue']['eligible']===2,'Confirmed, qualified queue count incorrect');
ensure($blocked['queue']['pending']===5,'Queued count incorrect');
ensure($blocked['capacity']['available']===1,'Sender readiness incorrect');
ensure(str_contains((string)$blocked['last_sent_label'],'2026-12-02'),'Last recorded send missing');

$GLOBALS['delivery_gate']=['allowed'=>true,'reason'=>'','safety_paused'=>false,'bounce_hour'=>0,'bounce_day'=>0];
$ready=adm_prospector_delivery_readiness();
ensure($ready['ready']===true,'All verified conditions should be ready without sending');
unset($GLOBALS['delivery_settings']['prospector_pipeline_outreach_enabled']);
$releaseOff=adm_prospector_delivery_readiness();
ensure(!$releaseOff['ready'] && in_array('Liberação da prospecção automática',$releaseOff['blockers'],true),
    'The automatic release flag must be off by default and reported as a blocker');
$GLOBALS['delivery_settings']['prospector_pipeline_outreach_enabled']=true;
$GLOBALS['delivery_eligible']=0;
$noRecipients=adm_prospector_delivery_readiness();
ensure($noRecipients['ready']===false,'No eligible recipients must be a blocker');
ensure(in_array('Fila elegível',$noRecipients['blockers'],true),'Queue block reason missing');
ensure(empty($noRecipients['waiting']),'Pending unverified emails cannot be treated as an idle queue');
// Pending but not yet scheduled is not an SMTP or Guardian failure.
$GLOBALS['delivery_pending']=1;
$GLOBALS['delivery_due_override']=0;
$scheduled=adm_prospector_delivery_readiness();
ensure($scheduled['checks'][6]['status']==='waiting'
    && str_contains($scheduled['checks'][6]['detail'],'horário programado'),
    'A future schedule should display neutral waiting, never misleading blocked');
$GLOBALS['delivery_due_override']=null;
// A completed send drains the queue. Historical failures may still remain.
$GLOBALS['delivery_pending']=0;
$GLOBALS['delivery_failed_total']=4;
$GLOBALS['delivery_failed_current']=0;
$awaiting=adm_prospector_delivery_readiness();
ensure($awaiting['ready']===true && $awaiting['waiting']===true,
    'A fully processed queue must be healthy and awaiting new proposals');
ensure($awaiting['checks'][6]['status']==='waiting','Empty queue should show waiting, not orange blocked');
ensure($awaiting['blockers']===[],'No delivery blockers expected for empty healthy queue');
ensure(str_contains($awaiting['summary'],'aguardando novas empresas'),
    'Idle summary must explain awaiting the next qualified company');
ensure(str_contains($awaiting['checks'][6]['detail'],'4 falha(s) de outras campanhas')
    && $awaiting['queue']['failed_current']===0,
    'Historical errors must stay visible without blocking the active campaign');
// An isolated terminal error must not poison readiness or prevent new leads.
$GLOBALS['delivery_failed_current']=1;
$failedNow=adm_prospector_delivery_readiness();
ensure($failedNow['ready']===true && $failedNow['waiting']===true,
    'A failed recipient must not block an otherwise idle delivery queue');
ensure(!in_array('Fila elegível',$failedNow['blockers'],true),
    'A terminal per-recipient failure must remain an audit event, not a global gate');
ensure(str_contains($failedNow['checks'][6]['detail'],'1 falha(s) individual(is) arquivada(s)')
    && $failedNow['queue']['failed_current']===1,
    'Current campaign failure must be visible, isolated and never silently dropped');
$GLOBALS['delivery_pending']=1;
$GLOBALS['delivery_due_override']=0;
$futureWithFailure=adm_prospector_delivery_readiness();
ensure($futureWithFailure['ready']===true && $futureWithFailure['waiting']===true
    && $futureWithFailure['checks'][6]['status']==='waiting',
    'A failed recipient must not block another recipient scheduled for later');
$GLOBALS['delivery_pending']=0;
$GLOBALS['delivery_due_override']=null;
// A real Guardian/provider pause still blocks even if the queue has no pending mail.
$GLOBALS['delivery_gate']=['allowed'=>false,'reason'=>'provider_safety_pause','safety_paused'=>true,'bounce_hour'=>0,'bounce_day'=>0];
$guardianStillBlocked=adm_prospector_delivery_readiness();
ensure(!$guardianStillBlocked['ready']
    && in_array('Guardião e reputação',$guardianStillBlocked['blockers'],true),
    'Isolating terminal failures must not bypass real Guardian or provider gates');
$GLOBALS['delivery_gate']=['allowed'=>true,'reason'=>'','safety_paused'=>false,'bounce_hour'=>0,'bounce_day'=>0];
// A failure for company A must not hide eligible company B from the dispatcher.
$GLOBALS['delivery_pending']=2;
$GLOBALS['delivery_eligible']=1;
$anotherRecipientReady=adm_prospector_delivery_readiness();
ensure($anotherRecipientReady['ready']===true
    && $anotherRecipientReady['queue']['eligible']===1
    && $anotherRecipientReady['queue']['failed_current']===1,
    'A failed recipient must not prevent processing another confirmed approved proposal');
ensure($anotherRecipientReady['blockers']===[],
    'Terminal failure must not create global delivery blockers when another lead is eligible');
$GLOBALS['delivery_eligible']=0;
$GLOBALS['delivery_pending']=0;
$GLOBALS['delivery_failed_current']=0;
$GLOBALS['delivery_failed_total']=0;
$GLOBALS['delivery_pending']=5;
$GLOBALS['delivery_eligible']=2;
$GLOBALS['delivery_settings']['prospector_autopilot_enabled']=false;
$off=adm_prospector_delivery_readiness();
ensure(in_array('Automação',$off['blockers'],true),'Disabled autopilot must be blocked');
$GLOBALS['delivery_settings']['prospector_autopilot_enabled']=true;
$GLOBALS['delivery_settings']['worker_lane_central_last_success_at']='';
$noCron=adm_prospector_delivery_readiness();
ensure(in_array('Worker central e último ciclo',$noCron['blockers'],true),'Missing cron must be reported');
ensure(count($GLOBALS['delivery_statements'])>8,'Expected live database reads');

$emailAgent=file_get_contents(dirname(__DIR__).'/admin/app/prospector_agents/email.php');
ensure(str_contains((string)$emailAgent,"SET status='failed',last_error=?,updated_at=NOW()")
    && str_contains((string)$emailAgent,"WHERE id=? AND status='sending'")
    && !str_contains((string)$emailAgent,'$nextStatus'),
    'Failed send attempt must be terminal, with audit history and no automatic retry');
$module=file_get_contents(dirname(__DIR__).'/admin/app/prospector_modules.php');
$script=file_get_contents(dirname(__DIR__).'/admin/assets/prospector-mail-accounts.js');
$api=file_get_contents(dirname(__DIR__).'/admin/api/prospector-mail-accounts.php');
$diagnostic=file_get_contents(dirname(__DIR__).'/admin/app/prospector_delivery_readiness.php');
$css=file_get_contents(dirname(__DIR__).'/admin/assets/prospector.css');
ensure(str_contains((string)$module,'is-waiting') && str_contains((string)$module,'◷ AGUARDANDO'),
    'Initial panel must render a neutral waiting badge');
ensure(str_contains((string)$script,"check.status === 'waiting'")
    && str_contains((string)$script,"data.waiting ? 'AGUARDANDO PROPOSTAS'"),
    'AJAX refresh must preserve waiting UI state');
ensure(str_contains((string)$css,'.prospector-delivery-item.is-waiting'),
    'Waiting state must have dedicated neutral styling');
ensure(str_contains((string)$module,'data-prospector-delivery'),'Diagnostic UI must be present');
$helperStart=strpos((string)$module,'function adm_prospector_delivery_status_panel(): void');
$oppStart=strpos((string)$module,'function adm_view_prospector_opportunity(): void');
$emailStart=strpos((string)$module,'function adm_view_prospector_email(): void');
$emailEnd=strpos((string)$module,'function adm_view_prospector_followup(): void');
$panelAt=strpos((string)$module,'data-prospector-delivery');
ensure($helperStart!==false && $oppStart!==false && $emailStart!==false
 && $emailEnd!==false && $panelAt!==false,'Expected shared diagnostic and both pages');
ensure($helperStart<$panelAt && $panelAt<$oppStart,
 'Readiness must be rendered by the shared reusable helper before both views');
ensure(substr_count((string)$module,'data-prospector-delivery')===1,
 'Diagnostic markup should be centralized exactly once');
$opportunityBody=substr((string)$module,$oppStart,$emailStart-$oppStart);
$emailBody=substr((string)$module,$emailStart,$emailEnd-$emailStart);
ensure(str_contains($opportunityBody,'adm_prospector_delivery_status_panel();'),
 'Oportunidades must render the delivery diagnostic');
ensure(str_contains($emailBody,'adm_prospector_delivery_status_panel();'),
 'E-mails must render the delivery diagnostic');
ensure(str_contains((string)$module,'data-delivery-release-form'),
 'Safe reactivation action should be visible on both dashboards');
ensure(str_contains((string)$module,'name="provider_released"'),
 'Do not permit reactivation without provider confirmation');
ensure(str_contains((string)$module,'data-delivery-zero-warning'),
 'Must explain why zero confirmed recipients still prevents sending');
ensure(str_contains((string)$script,"data.set('mode', 'guardian_release')"),
 'Guardião release must use authenticated AJAX with no navigation');
ensure(str_contains((string)$api,"(string)(&#36;_POST['provider_released']??'')!=='1'")===false,
 'Guardião form should not use HTML-escaped PHP variables');
ensure(str_contains((string)$api,'provider_released'),
 'API must require explicit provider release confirmation');
ensure(str_contains((string)$api,"adm_audit('prospector_provider_release_confirmed'"),
 'Provider release must be auditable');
ensure(str_contains((string)$api,"adm_set_setting('prospector_email_safety_paused',false,'bool')"),
 'Only explicit authorized release may clear the safety pause');
ensure(str_contains((string)$script,"data.set('mode', 'diagnose')"),'AJAX readiness mode must be present');
ensure(str_contains((string)$api,"adm_prospector_delivery_readiness()"),'API must expose diagnostic');
ensure(str_contains((string)$api,'hash_equals'),'Endpoint must remain protected by CSRF');
ensure(!str_contains((string)$diagnostic,'autopilot_dispatch_emails('),'Diagnostic must not send messages');
ensure(!str_contains((string)$diagnostic,'adm_set_setting('),'Diagnostic must not change sending settings');
ensure(str_contains((string)$diagnostic,'$approvedV2Sql=adm_prospector_saved_v2_draft_exists_sql')
    && str_contains((string)$diagnostic,'campaign_key=?'),
    'Readiness must use saved approved drafts and current campaign counters');
ensure(!str_contains((string)$diagnostic,"pi.ai_analysis_json LIKE '%professional_opportunity_v2%'"),
    'Readiness must not use a mutable live AI copy for V3 readiness');
echo "PROSPECTOR_DELIVERY_READINESS_OK\n";
