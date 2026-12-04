<?php
declare(strict_types=1);

// Pure smoke tests, no DB, SMTP, IMAP or external network access.
function adm_user(): array {return ['role'=>'admin'];}
function adm_prospector_email_sender_find(string $email): ?array {return null;}

require dirname(__DIR__).'/admin/app/prospector_mail_accounts.php';
require dirname(__DIR__).'/admin/app/prospector_mail_async.php';

function must(bool $condition,string $why): void {
    if(!$condition)throw new RuntimeException($why);
}
function rejected(callable $f,string $why): void {
    $caught=false;
    try{$f();}catch(RuntimeException $e){$caught=true;}
    must($caught,$why);
}
rejected(static fn()=>adm_prospector_mail_test_destination('127.0.0.1',465,'smtp'),
    'Localhost must be rejected');
rejected(static fn()=>adm_prospector_mail_test_destination('mail.example.com',3389,'smtp'),
    'Non-mail ports must be rejected before DNS');
rejected(static fn()=>adm_prospector_mail_preview_config(['sender_email'=>'bad'],'smtp'),
    'Invalid sender must be rejected');
rejected(static fn()=>adm_prospector_mail_preview_config(['sender_email'=>'test@example.com'],'ftp'),
    'Unsupported protocol must be rejected');
rejected(static fn()=>adm_prospector_mail_preview_config([
    'sender_email'=>'test@example.com',
    'sender_smtp_host'=>'127.0.0.1',
    'sender_smtp_port'=>'465',
    'sender_smtp_username'=>'test@example.com',
    'sender_password'=>'secret'
], 'smtp'), 'Invalid SMTP target must fail without calling network');
$error=adm_prospector_mail_test_error(new RuntimeException('AUTH failed with secret'),['sender_password'=>'secret']);
must(!str_contains($error,'secret'),'Inline feedback must redact secret');
$markup=file_get_contents(dirname(__DIR__).'/admin/app/prospector_modules.php');
$script=file_get_contents(dirname(__DIR__).'/admin/assets/prospector-mail-accounts.js');
$api=file_get_contents(dirname(__DIR__).'/admin/api/prospector-mail-accounts.php');
must(substr_count((string)$markup,'data-mail-preview-test="smtp"')===1,'SMTP test control missing');
must(substr_count((string)$markup,'data-mail-preview-test="imap"')===1,'IMAP test control missing');
must(substr_count((string)$markup,'data-mail-form')>=2,'Create and edit forms must be AJAX');
must(str_contains((string)$script,'event.preventDefault()'),'Async handler must block page navigation');
must(str_contains((string)$script,"mode', 'test_draft'"),'Preview test transport absent');
must(str_contains((string)$script,"mode', 'test_saved'"),'Persisted test transport absent');
must(str_contains((string)$script,"mode', 'save'"),'AJAX save transport absent');
must(str_contains((string)$api,'hash_equals'),'API needs session CSRF validation');
must(str_contains((string)$api,"adm_prospector_mail_accounts_admin"),'API needs administrator check');
must(!str_contains((string)$api,'finance_mailer_smtp_send('),'Connection test must never send emails');
echo "PROSPECTOR_MAIL_AJAX_TESTS_OK\n";
