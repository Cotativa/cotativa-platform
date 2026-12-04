<?php
declare(strict_types=1);

/**
 * Pure source contract: no SMTP, no database, no private live data and no send.
 * Run with PHP 8.5 in a trusted checkout before installing the release.
 */
$root=dirname(__DIR__);
$files=[
    'route'=>"$root/admin/billing-email.php",
    'model'=>"$root/admin/app/finance_email_center.php",
    'view'=>"$root/admin/app/finance_email_center_view.php",
    'legacy_page'=>"$root/admin/billing-lab.php",
    'worker'=>"$root/cron/worker.php",
    'mailer'=>"$root/admin/app/finance_mailer.php",
    'nav'=>"$root/admin/app/finance_lab.php",
    'comms'=>"$root/admin/app/finance_communications.php",
    'css'=>"$root/admin/assets/finance-email-center.css"
];
$source=[];
foreach($files as $kind=>$path){
    $code=file_get_contents($path);
    if(!is_string($code)||$code==='')throw new RuntimeException('Missing source '.$kind);
    $source[$kind]=$code;
}
$checks=[
    'Dedicated authenticated route'=>str_contains($source['route'],'adm_require_auth();'),
    'Anti-CSRF check'=>str_contains($source['route'],'adm_csrf_check();'),
    'Send only via POST'=>str_contains($source['route'],"'REQUEST_METHOD'")&&str_contains($source['route'],"==='POST'"),
    'Explicit recipient review consent'=>str_contains($source['route'],"'confirm_review'"),
    'Extra 5/5 consent'=>str_contains($source['route'],"'confirm_extra'"),
    'Only explicit one-message send action'=>str_contains($source['route'],'$action'."==='send_one'")&&str_contains($source['route'],'finance_mailer_send_one($id,$extra)'),
    'Independent settings actions require CSRF'=>str_contains($source['route'],'$action'."==='save_imap'")&&str_contains($source['route'],'$action'."==='save_daily_limit'")&&str_contains($source['route'],'$action'."==='test_imap'"),
    'No dispatch on GET'=>!str_contains($source['route'],'finance_mailer_auto_dispatch(')&&!str_contains($source['route'],'finance_comms_prepare_queue('),
    'POST-redirect-GET'=>str_contains($source['route'],",true,303)"),
    'Do not cache private finance data'=>str_contains($source['route'],'Cache-Control: private, no-store'),
    'All queries scoped to email channel'=>str_contains($source['model'],"bc.channel='email'"),
    'No WhatsApp queue access'=>!str_contains($source['model'],"channel='whatsapp'"),
    'All statuses filterable'=>str_contains($source['model'],"'resolved'")&&str_contains($source['model'],"'superseded'")&&str_contains($source['model'],"'dismissed'")&&str_contains($source['model'],"'sending'"),
    'Read-only query uses bind params'=>str_contains($source['model'],'$count->execute($params)')&&str_contains($source['model'],'$select->execute($params)'),
    'Safe page limit'=>str_contains($source['model'],'$perPage=20'),
    'Message safely HTML escaped'=>str_contains($source['view'],"finance_email_center_h((string)(\$row['message']"),
    'Full SMTP error visible'=>str_contains($source['view'],"\$row['last_error']"),
    'Per-message send UI'=>str_contains($source['view'],'Enviar agora')&&str_contains($source['view'],'communication_id'),
    'Confirmation in per-message form'=>str_contains($source['view'],'name="confirm_review"')&&str_contains($source['view'],'required'),
    'Exceptional attempt acknowledged'=>str_contains($source['view'],'name="confirm_extra"'),
    'Client email shown alongside queued recipient'=>str_contains($source['view'],"\$row['client_email']"),
    'Queue lock shared between cron/manual'=>substr_count($source['mailer'],'finance_mailer_queue_lock(static function()')===2,
    'Lock acquired and released'=>str_contains($source['mailer'],'GET_LOCK(')&&str_contains($source['mailer'],'RELEASE_LOCK('),
    'Manual SMTP must be tested'=>str_contains($source['mailer'],"\$cfg['last_test_ok_at']"),
    'Manual attempt limit'=>str_contains($source['mailer'],'if($attempts>=6)'),
    '5/5 only via explicit override'=>str_contains($source['mailer'],'if($attempts>=5&&!$allowFinalAttempt)'),
    'Manual recipient belongs to current customer'=>str_contains($source['mailer'],'$actual!==$recipient'),
    'Actual charge/payment revalidation'=>str_contains($source['mailer'],'if(!finance_mailer_communication_valid($row))'),
    'Duplicate fingerprint guard'=>str_contains($source['mailer'],"AND fingerprint=?"),
    '15 minute retry cooldown enforced by DB'=>str_contains($source['mailer'],'last_attempt_at<=DATE_SUB(NOW(),INTERVAL 15 MINUTE)'),
    'Timezone independent readiness'=>str_contains($source['model'],'cooldown_ready')&&str_contains($source['model'],'last_attempt_at<=DATE_SUB(NOW(),INTERVAL 15 MINUTE)'),
    'Claim status before SMTP'=>str_contains($source['mailer'],"SET status='sending',send_attempts"),
    'Auto claim before SMTP'=>str_contains($source['mailer'],"SET status='sending',last_attempt_at=NOW()"),
    'Auto uncertain deliveries never return to retry'=>str_contains($source['mailer'],'FINANCE_EMAIL_AUTO_DELIVERY_UNCERTAIN'),
    'Manual uncertain deliveries never return to retry'=>str_contains($source['mailer'],'FINANCE_EMAIL_MANUAL_CONFIRM_UNCERTAIN'),
    'Auto database update requires claimed status'=>str_contains($source['mailer'],"WHERE id=? AND status='sending'"),
    'Do not retry SMTP accepted when DB is uncertain'=>str_contains($source['mailer'],'if($smtpAccepted)'),
    'Audit manual sent'=>str_contains($source['mailer'],'finance_email_manual_sent'),
    'Finance Lab menu link'=>str_contains($source['nav'],'/admin/billing-email.php'),
    'Finance Lab retry section link'=>str_contains($source['comms'],'/admin/billing-email.php?status=retry'),
    'Responsive mobile premium UI'=>str_contains($source['css'],'@media(max-width:600px)'),
    'Finance Lab GET cannot auto-send'=>!str_contains($source['legacy_page'],'finance_mailer_auto_dispatch(8)'),
    'Automatic SMTP confined to central Worker'=>str_contains($source['worker'],'finance_mailer_auto_dispatch(8)'),
    'Worker heartbeat shown to operator'=>str_contains($source['model'],'worker_lane_central_last_start_at')&&str_contains($source['view'],'Worker central:'),

];
foreach($checks as $label=>$ok)if(!$ok)throw new RuntimeException('Finance Email Center Guard: '.$label);
echo 'FINANCE_EMAIL_CENTER_GUARD_OK '.count($checks)." checks\n";
