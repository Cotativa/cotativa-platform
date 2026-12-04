<?php

declare(strict_types=1);

/** Audit fixture: read-only, no network, SMTP, commercial writes or API credits. */
function audit_expect(bool $truth,string $message): void
{
    if(!$truth)throw new RuntimeException('OUTREACH_AUDIT: '.$message);
}
function adm_prospector_active_campaign(): string { return 'professional_opportunity_v3_202612'; }
function adm_table_exists(string $table): bool { return true; }
function adm_prospector_email_normalize(string $email): string { return strtolower(trim($email)); }
function adm_prospector_email_key(string $email): string { return hash('sha256',strtolower(trim($email))); }
function adm_log(string $event,array $meta=[]): void { throw new RuntimeException('Unexpected audit logging: '.$event); }

function audit_row(string $company,int $id,string $previous='',string $verified='confirmed',bool $suppressed=false): array
{
    $email='company'.$id.'@example.test';
    $key=adm_prospector_email_key($email);
    $origin=['source'=>'osm','source_type'=>'node','source_id'=>'test-'.$id];
    $subject='Proposta de crescimento';
    $body='Conteudo premium V2 salvo';
    $companyJson=['name'=>$company,'email'=>$email]+$origin;
    return [
        'approach_job_id'=>$id,'approach_recipient_key'=>$key,
        'company_json'=>json_encode($companyJson,JSON_THROW_ON_ERROR),
        'segment'=>'Servicos locais','search_run_id'=>1,
        'draft_json'=>json_encode(['status'=>'done','reason'=>'internal_draft',
            'lead_id'=>$id,'recipient_key'=>$key,'subject'=>$subject,'body'=>$body],JSON_THROW_ON_ERROR),
        'diagnosis_result_json'=>json_encode(['lead_id'=>$id,'proposal'=>[
            'template'=>'professional_opportunity_v2','email_subject'=>$subject,'email_body'=>$body]],JSON_THROW_ON_ERROR),
        'mail_result'=>json_encode(['recipient_key'=>$key,'risk'=>[
            'risk'=>20,'status'=>'screened']],JSON_THROW_ON_ERROR),
        'draft_at'=>date('Y-m-d H:i:s'),
        'lead_id'=>$id,'lead_email'=>$email,'lead_status'=>'new',
        'lead_source'=>'osm','lead_source_type'=>'node','lead_source_id'=>'test-'.$id,
        'verification_status'=>$verified,'verification_checked_at'=>date('Y-m-d H:i:s'),
        'risk_status'=>'screened','risk_score'=>20,
        'previous_queue_status'=>$previous,'suppressed'=>$suppressed?1:0,
        'titan_blocked'=>0,'prior_contact_event'=>0
    ];
}
function audit_identity_changed_row(): array
{
    $row=audit_row('Empresa Identidade Divergente',16);
    $row['lead_email']='contato-alterado@example.test';
    return $row;
}
class AuditFakeResult {
    public function __construct(private array $rows){}
    public function fetchAll(int $mode=PDO::FETCH_ASSOC): array {return $this->rows;}
}
class AuditFakeDatabase {
    public array $statements=[];
    public function query(string $sql): AuditFakeResult {
        audit_expect(preg_match('/^\s*SELECT\s/i',$sql)===1,'audit must use SELECT only');
        $this->statements[]=$sql;
        if(str_contains($sql,'GROUP BY campaign_key')){
            return new AuditFakeResult([
                ['campaign_key'=>'professional_opportunity_v1','total'=>900,
                  'failed'=>759,'sent'=>10,'cancelled'=>131],
                ['campaign_key'=>'professional_opportunity_v3_202612','total'=>2,
                  'failed'=>1,'sent'=>0,'cancelled'=>0]
            ]);
        }
        if(str_contains($sql,'GROUP BY family_code')){
            return new AuditFakeResult([
                ['family_code'=>'proposta_ou_identidade','total'=>700],
                ['family_code'=>'outros_a_investigar','total'=>60]
            ]);
        }
        if(str_contains($sql,'FROM prospector_stage_jobs a')){
            audit_expect(str_contains($sql,"a.stage='approach' AND a.status='done'"),'only approved stored drafts');
            audit_expect(str_contains($sql,'prospector_email_verifications'),'email confirmation must be visible');
            audit_expect(str_contains($sql,'prospector_suppressions'),'suppressions must be visible');
            audit_expect(str_contains($sql,'JSON_EXTRACT(d.diagnosis_result_json'),'identity must be linked');
            return new AuditFakeResult([
                audit_row('Empresa Falhou',11,'failed'),
                audit_row('Empresa Nova',12),
                audit_row('Empresa Sem Confirmacao',13,'','review'),
                audit_row('Empresa Suprimida',14,'','confirmed',true),
                audit_row('Empresa Ja Enviada',15,'sent'),
                audit_identity_changed_row()
            ]);
        }
        throw new RuntimeException('Unexpected audit query.');
    }
}
$GLOBALS['audit_db']=new AuditFakeDatabase();
function adm_db(): AuditFakeDatabase {return $GLOBALS['audit_db'];}
require dirname(__DIR__).'/admin/app/prospector_outreach_audit.php';

$out=adm_prospector_outreach_audit_snapshot();
audit_expect($out['history_ok'] && $out['failure_total']===760,'history must count all failed rows');
audit_expect($out['drafts_ok'] && $out['drafts_sampled']===6,'six approved snapshots must be inspected');
$codes=array_column($out['drafts'],'reason_code');
audit_expect($codes[0]==='historico_failed','old failed recipient never requeued');
audit_expect($codes[1]==='preflight_final','new confirmed recipient reaches the final preflight category');
audit_expect($codes[2]==='caixa_nao_confirmada','review mailbox must never be deemed confirmed');
audit_expect($codes[3]==='suprimido','suppressed recipient must be vetoed');
audit_expect($codes[4]==='historico_sent','previously sent recipient never requeued');
audit_expect(str_starts_with($codes[5],'snapshot_'),
    'Changed lead mailbox must invalidate the saved approved identity');
audit_expect($out['draft_counts']['historico_failed']===1
    && $out['draft_counts']['preflight_final']===1,'reasons must be grouped without a send');
$sample=adm_prospector_outreach_audit_snapshot(1);
audit_expect($sample['drafts_truncated'] && $sample['drafts_sampled']===1,
    'sample must be labelled truncated, not presented as a global total');
audit_expect(count(adm_db()->statements)===6,'two history queries and one draft query per audit');
$src=file_get_contents(dirname(__DIR__).'/admin/app/prospector_outreach_audit.php');
$ui=file_get_contents(dirname(__DIR__).'/admin/app/prospector_modules.php');
audit_expect(!str_contains($src,'adm_prospector_send_outreach_email(')
    && !str_contains($src,'adm_prospector_autopilot_dispatch_emails(')
    && !str_contains($src,'adm_set_setting('),'audit must be read-only');
audit_expect(substr_count($ui,'adm_prospector_outreach_audit_panel();')===2
    && str_contains($ui,'id="prospector-auditoria-fila"'),
    'audit panel must be displayed on both prospects and email dashboards');
echo "PROSPECTOR_OUTREACH_AUDIT_OK\n";
