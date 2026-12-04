<?php

declare(strict_types=1);

// Contract smoke test: no SMTP, database, network, or actual email sending.
$path=dirname(__DIR__).'/admin/app/finance_mailer.php';
$mail=file_get_contents($path);
if($mail===false)throw new RuntimeException('Finance mailer not available.');
$checks=[
    'No automatic retry reset when saving SMTP'=>!str_contains($mail,"SET status='prepared',send_attempts=0,last_attempt_at=NULL,last_error=NULL"),
    'Explicit retry backlog preservation log'=>str_contains($mail,'FINANCE_SMTP_PENDING_RETRIES_PRESERVED'),
    'Automatic dispatch scoped to activation date'=>str_contains($mail,'AND prepared_at >= ?'),
    'Automatic dispatch bound using prepared statement'=>str_contains($mail,'$st->execute($autoWindow?[$autoStart]:[])'),
    'Manual force is separate from auto window'=>str_contains($mail,'$autoWindow=!$force'),
    'Maximum send retries still bounded'=>str_contains($mail,'COALESCE(send_attempts,0)<5'),
];
$ui=file_get_contents(dirname(__DIR__).'/admin/app/finance_communications.php');
$checks['Warns about old retries']=str_contains($ui,'e-mail(s) com falha anterior');
$checks['Manual dispatch confirms intent']=str_contains($ui,'confirm_pending')&&str_contains($ui,'Revalidar e retomar fila');
foreach($checks as $name=>$ok)if(!$ok)throw new RuntimeException('Finance guard: '.$name);
echo "FINANCE_SMTP_RETRY_GUARD_OK\n";
