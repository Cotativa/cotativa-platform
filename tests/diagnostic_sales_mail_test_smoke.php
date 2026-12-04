<?php

declare(strict_types=1);

/**
 * Regression for the admin-only diagnostic SMTP test.
 * No DB, no SMTP connections, no public lead, no worker and no pricing changes.
 * Run: php tests/diagnostic_sales_mail_test_smoke.php
 */
$_SESSION=[];
$GLOBALS['si_test_audits']=[];
$GLOBALS['si_test_cfg']=[
    'enabled'=>false, // Test must work BEFORE commercial notifications are enabled.
    'notify_to'=>'commercial@example.org',
    'username'=>'sender@example.org',
    'host'=>'mail.example.org',
    'port'=>465,
    'encryption'=>'ssl',
    'secret'=>'test-only-password',
    'from_name'=>'Cotativa Diagnóstico IA',
];

function cot_si_offer_mail_config(): array{return $GLOBALS['si_test_cfg'];}
function adm_audit(string $action,string $entity='',?string $id=null,array $meta=[]): void
{
    $GLOBALS['si_test_audits'][]=[$action,$meta];
}
require dirname(__DIR__).'/admin/app/diagnostic_sales.php';

$sent=[];
$fakeSender=static function(
    string $to,string $subject,string $html,string $plain,
    bool $allowDisabled,array $cfg
) use (&$sent):void {
    $sent=compact('to','subject','html','plain','allowDisabled','cfg');
};
$result=adm_si_sales_mail_test($fakeSender);
if(($result['accepted']??false)!==true||$result['recipient']!=='commercial@example.org'){
    throw new RuntimeException('Test did not report acceptance for saved recipient.');
}
if($sent['to']!=='commercial@example.org'
   ||$sent['cfg']['username']!=='sender@example.org'
   ||$sent['cfg']['host']!=='mail.example.org'
   ||$sent['cfg']['secret']!=='test-only-password'
   ||$sent['cfg']['enabled']!==true
   ||$sent['cfg']['skip_sent_archive']!==true){
    throw new RuntimeException('Test did not use the isolated saved diagnostic SMTP credentials.');
}
if(!str_contains($sent['subject'],'Teste SMTP')||!str_contains($sent['plain'],'Nenhum lead')){
    throw new RuntimeException('Test message should clearly be a synthetic diagnostic SMTP test.');
}
if($GLOBALS['si_test_audits'][0][0]!=='site_diagnostic_mail_test_sent'){
    throw new RuntimeException('Success audit was not registered.');
}
try{
    adm_si_sales_mail_test($fakeSender);
    throw new LogicException('Rate limiting did not prevent immediate retest.');
}catch(RuntimeException $e){
    if(!str_contains($e->getMessage(),'30 segundos'))throw $e;
}

$_SESSION['si_sales_mail_test_attempts']=[];
try{
    adm_si_sales_mail_test(static function():void{
        throw new RuntimeException('Senha SMTP falhou: 535 Authentication failed');
    });
    throw new LogicException('Authentication failure was accepted.');
}catch(RuntimeException $e){
    if(!str_contains($e->getMessage(),'Autenticação SMTP recusada'))throw $e;
}
if(end($GLOBALS['si_test_audits'])[0]!=='site_diagnostic_mail_test_failed'){
    throw new RuntimeException('Failure audit missing.');
}
$_SESSION['si_sales_mail_test_attempts']=[];
$GLOBALS['si_test_cfg']['secret']='';
try{
    adm_si_sales_mail_test($fakeSender);
    throw new LogicException('Unconfigured SMTP was accepted.');
}catch(RuntimeException $e){
    if(!str_contains($e->getMessage(),'Salve primeiro'))throw $e;
}

$view=file_get_contents(dirname(__DIR__).'/admin/app/diagnostic_sales.php')?:'';
$router=file_get_contents(dirname(__DIR__).'/admin/index.php')?:'';
if(!str_contains($view,'form="diagnostic-email-test-form"')
   ||!str_contains($view,'value="si_sales_mail_test"')
   ||!str_contains($router,"'si_sales_mail_test'")){
    throw new RuntimeException('Dedicated independent test form or admin action missing.');
}
echo "DIAGNOSTIC_SALES_MAIL_TEST_OK\n";
