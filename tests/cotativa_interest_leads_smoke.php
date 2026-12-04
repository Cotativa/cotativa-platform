<?php

declare(strict_types=1);

/**
 * Zero-network regression for Cotativa commercial interest & CRM.
 * Does not execute SMTP, payment, Prospector, or modify customer data.
 */
$GLOBALS['cot_crm_test_user']=['id'=>1,'role'=>'administrator'];
function adm_user(): array{return $GLOBALS['cot_crm_test_user'];}
function cot_check(bool $condition,string $message): void
{
    if(!$condition)throw new RuntimeException($message);
}

require dirname(__DIR__).'/app/interest_analytics.php';
require dirname(__DIR__).'/admin/app/leads_crm.php';

$event=cot_interest_normalize([
    'event_type'=>'whatsapp_click','page_path'=>'/solucoes/google-ads/',
    'page_kind'=>'service','page_name'=>'Google Ads Cotativa',
    'content_kind'=>'service','content_name'=>'Google Ads',
    'click_label'=>'Falar no WhatsApp','placement'=>'final_cta',
    'source_channel'=>'google_ads','campaign'=>'Campanha de busca',
    // These must be silently ignored, not leaked into the event.
    'ip'=>'203.0.113.42','email'=>'someone@example.com','phone'=>'11988888888',
    'gclid'=>'secret-click-id','visitor_id'=>'private-id','session_key'=>'session-secret'
]);
cot_check(is_array($event)&&$event['event_type']==='whatsapp_click','WhatsApp event normalization failed.');
cot_check($event['source_channel']==='google_ads'&&$event['content_kind']==='service',
    'Campaign and service context missing.');
foreach(['ip','email','phone','gclid','visitor_id','session_key','client_id'] as $private){
    cot_check(!array_key_exists($private,$event),'Private field leaked: '.$private);
}
cot_check(cot_interest_normalize([
    'event_type'=>'lead','page_path'=>'/solucoes/'
])===null,'Anonymous endpoint must not create identifiable leads.');
cot_check(cot_interest_normalize([
    'event_type'=>'page_view','page_path'=>'/admin/?q=someone'
])===null,'Private or query URLs must be ignored.');
cot_check(cot_interest_normalize([
    'event_type'=>'page_view','page_path'=>'//malicious.com/path'
])===null,'Cross-site path spoofing must be rejected.');
cot_check(cot_interest_period(7)===7 && cot_interest_period(90)===90
    && cot_interest_period(14)===30,'Only supported periods are allowed.');
$redacted=cot_interest_clean('email@example.org - +55 (11) 99999-0000');
cot_check(!str_contains($redacted,'email@example.org')&&!str_contains($redacted,'99999'),
    'Contact data was not scrubbed from interest labels.');

cot_check(count(adm_crm_stages())===8,'CRM stage pipeline must be explicit.');
cot_check(adm_crm_whatsapp('11 98765-4321')==='https://wa.me/5511987654321',
    'Local WhatsApp must use Brazilian E.164.');
cot_check(adm_crm_whatsapp('123')==='', 'Short phone must not generate invalid WhatsApp links.');
cot_check(adm_crm_can_edit()===true,'Authorized admin must edit CRM.');
$GLOBALS['cot_crm_test_user']['role']='viewer';
cot_check(adm_crm_can_edit()===false,'Read-only user must not modify CRM.');
try{
    adm_crm_followup_parse('not-a-date');
    throw new RuntimeException('Invalid follow-up date accepted.');
}catch(RuntimeException $e){
    cot_check(str_contains($e->getMessage(),'Data'),'Date validation incorrect.');
}

$root=dirname(__DIR__);
$files=[
    'includes/footer.php'=>'js/interest.js',
    'admin/app/views.php'=>'Painel de Interesse',
    'admin/index.php'=>'cot_crm_lead_update',
    'admin/app/interest_dashboard.php'=>'Painel de Interesse',
    'admin/app/leads_crm.php'=>'Histórico comercial',
    'admin/app/migrations.php'=>'CREATE TABLE IF NOT EXISTS cot_interest_events',
    'assets/js/interest.js'=>'navigator.globalPrivacyControl',
    'webhooks/interest.php'=>'cot_interest_insert',
];
foreach($files as $path=>$needle){
    $source=file_get_contents($root.'/'.$path)?:'';
    cot_check(str_contains($source,$needle),'Missing integration: '.$path);
}
$interestUi=file_get_contents($root.'/admin/app/interest_dashboard.php')?:'';
cot_check(!str_contains($interestUi,'max(1,...array_map'),
    'Empty interest charts must not throw max() TypeError.');
cot_check(str_contains($interestUi,'CONVERSÕES REAIS'),
    'Verified public diagnostic leads should be separate from anonymous interest.');
$schema=file_get_contents($root.'/admin/app/migrations.php')?:'';
cot_check(str_contains($schema,'CREATE TABLE IF NOT EXISTS crm_lead_activities'),
    'CRM timeline migration missing.');
$endpoint=file_get_contents($root.'/webhooks/interest.php')?:'';
cot_check(str_contains($endpoint,"http_response_code(429)"),
    'Public endpoint must rate-limit anonymous traffic.');
cot_check(!str_contains($endpoint,'INSERT INTO leads'),
    'Anonymous events must never create fake CRM leads.');
echo "COTATIVA_INTEREST_LEADS_CRM_SMOKE_OK\n";
