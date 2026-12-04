<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$paths=[
    'route'=>"$root/admin/billing-email.php",
    'model'=>"$root/admin/app/finance_email_center.php",
    'view'=>"$root/admin/app/finance_email_center_view.php",
    'inbox'=>"$root/admin/app/finance_mailbox.php",
    'inbox_view'=>"$root/admin/app/finance_mailbox_view.php",
    'mailer'=>"$root/admin/app/finance_mailer.php",
];
$s=[];
foreach($paths as $k=>$path){
    $content=file_get_contents($path);
    if(!is_string($content)||$content==='')throw new RuntimeException("File missing: $k");
    $s[$k]=$content;
}
$checks=[
    'Authenticated finance-only route'=>str_contains($s['route'],'adm_require_auth();'),
    'CSRF for settings and dispatch'=>str_contains($s['route'],'adm_csrf_check();'),
    'Independent IMAP configuration'=>str_contains($s['inbox'],"adm_integration('finance_imap')"),
    'Secrets encrypted via existing integration'=>str_contains($s['inbox'],"adm_save_integration('finance_imap'"),
    'IMAP TLS peer verification'=>str_contains($s['inbox'],"'verify_peer'=>true")&&str_contains($s['inbox'],"'verify_peer_name'=>true"),
    'Read-only IMAP EXAMINE'=>str_contains($s['inbox'],"EXAMINE \"INBOX\""),
    'Read-only IMAP BODY PEEK'=>str_contains($s['inbox'],'BODY.PEEK[]')&&str_contains($s['inbox'],'BODY.PEEK[HEADER.FIELDS'),
    'No IMAP flag or delete commands'=>!preg_match('/\b(STORE|EXPUNGE|DELETE|COPY|MOVE)\s/i',$s['inbox']),
    'Inbox does not send'=>!str_contains($s['inbox'],'finance_mailer_smtp_send'),
    'Inbox not auto fetched with outbox'=>str_contains($s['view'],"$"."filters['box']==='inbox'"),
    'Outbox and settings navigation'=>str_contains($s['view'],'Caixa de saída')&&str_contains($s['view'],'Configurações'),
    'Click-through KPI navigation'=>str_contains($s['view'],'class="fec-kpi-link"')&&str_contains($s['view'],'box=queue')&&str_contains($s['view'],'box=outbox'),
    'Limit configured by independent POST'=>str_contains($s['route'],"$"."action==='save_daily_limit'"),
    'IMAP separate save and test actions'=>str_contains($s['route'],"$"."action==='save_imap'")&&str_contains($s['route'],"$"."action==='test_imap'"),
    'Quota rolling 24-hour events'=>str_contains($s['mailer'],'billing_finance_email_quota_events')&&str_contains($s['mailer'],'$now-86400'),
    'Quota uses independent MySQL advisory lock'=>str_contains($s['mailer'],'cotativa_finance_email_daily_quota_v1'),
    'Automatic and manual quota reservations'=>substr_count($s['mailer'],'finance_mailer_daily_quota_reserve();')>=3,
    'Quota cannot expand Prospector limits'=>!str_contains($s['mailer'],'prospector_autopilot_daily_email_limit'),
    'No automatic dispatch in route'=>!str_contains($s['route'],'finance_mailer_auto_dispatch('),
    'No public IMAP route'=>!str_contains($s['inbox_view'],'?page='),
];
foreach($checks as $name=>$ok){
    if(!$ok)throw new RuntimeException('Finance Mailbox Modules Guard failed: '.$name);
}
require $paths['inbox'];
$h=finance_mailbox_headers("From: =?UTF-8?Q?Jo=C3=A3o?= <joao@example.com>\r\nSubject: Fatura de novembro\r\nDate: Mon, 30 Nov 2026 10:00:00 -0300\r\n\r\n");
if(($h['subject']??'')!=='Fatura de novembro')throw new RuntimeException('Header subject parsing failed');
$plain=finance_mailbox_decode_body("Content-Type: text/plain\r\n\r\nMensagem de teste",['content-type'=>'text/plain']);
if($plain!=='Mensagem de teste')throw new RuntimeException('Plain text parsing failed');
$html=finance_mailbox_decode_body("Content-Type: text/html\r\n\r\n<p>Mensagem de teste</p>",['content-type'=>'text/html']);
if($html!=='Mensagem de teste')throw new RuntimeException('HTML text conversion failed');
echo 'FINANCE_MAILBOX_MODULES_GUARD_OK '.count($checks)." checks + 3 runtime parsers\n";
