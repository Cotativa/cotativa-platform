<?php

declare(strict_types=1);

/**
 * Pure regression test: independent diagnostic SMTP / price actions.
 * Runs without DB, SMTP, external APIs, GitHub Actions or application bootstrap.
 */

final class DiagnosticSalesFakeDb
{
    private bool $active=false;
    public int $commits=0;
    public int $rollbacks=0;
    public function beginTransaction(): bool {$this->active=true;return true;}
    public function commit(): bool {$this->active=false;$this->commits++;return true;}
    public function inTransaction(): bool{return $this->active;}
    public function rollBack(): bool{$this->active=false;$this->rollbacks++;return true;}
}

$GLOBALS['si_sales_db']=new DiagnosticSalesFakeDb();
$GLOBALS['si_sales_setting_writes']=[];
$GLOBALS['si_sales_integration_writes']=[];
$GLOBALS['si_sales_audit_actions']=[];

function adm_db(): DiagnosticSalesFakeDb{return $GLOBALS['si_sales_db'];}
function cot_si_offer_catalog(): array
{
    return [
        'monthly_start'=>['label'=>'Essencial Digital','amount'=>990],
        'monthly_growth'=>['label'=>'Crescimento Local','amount'=>1890],
        'monthly_performance'=>['label'=>'Performance & Leads','amount'=>3290],
        'oneoff_audit'=>['label'=>'Sprint técnico','amount'=>890],
        'oneoff_landing'=>['label'=>'Landing page','amount'=>1690],
        'oneoff_site'=>['label'=>'Site institucional','amount'=>3490],
    ];
}
function cot_si_offer_base_catalog(): array{return cot_si_offer_catalog();}
function cot_si_offer_mail_integration(): array{return ['secret'=>'previous-password'];}
function adm_set_setting(string $key,mixed $value,string $type='string'): void
{
    $GLOBALS['si_sales_setting_writes'][]=[$key,$value,$type];
}
function adm_save_integration(string $slug,string $name,bool $enabled,array $config,?string $secret=null): void
{
    $GLOBALS['si_sales_integration_writes'][]=[$slug,$name,$enabled,$config,$secret];
}
function adm_audit(string $action,string $entity='',?string $entityId=null,array $meta=[]): void
{
    $GLOBALS['si_sales_audit_actions'][]=$action;
}
require dirname(__DIR__).'/admin/app/diagnostic_sales.php';

$mail=adm_si_sales_mail_save([
    'notify_to'=>'leads@example.org',
    'sender_username'=>'leads@example.org',
    'smtp_host'=>'smtp.titan.email',
    'smtp_port'=>'465',
    'smtp_encryption'=>'ssl',
    'mail_enabled'=>'1',
    'smtp_password'=>'',
    'price_monthly_start'=>'99999',
]);
if(count($GLOBALS['si_sales_integration_writes'])!==1 || count($GLOBALS['si_sales_setting_writes'])!==0){
    throw new RuntimeException('SMTP action unexpectedly touched pricing or failed to save mail.');
}
if($GLOBALS['si_sales_integration_writes'][0][4]!==null){
    throw new RuntimeException('Saving SMTP without a new password should preserve encrypted secret.');
}
if(!$mail['enabled'])throw new RuntimeException('SMTP enabled setting not saved.');

$input=[];
foreach(cot_si_offer_catalog() as $key=>$item)$input['price_'.$key]=(string)$item['amount'];
$input['notify_to']='should-not-change@example.org';
$prices=adm_si_sales_prices_save($input);
if($prices['updated']!==6||count($GLOBALS['si_sales_setting_writes'])!==6){
    throw new RuntimeException('Price action failed to save all six settings.');
}
if(count($GLOBALS['si_sales_integration_writes'])!==1){
    throw new RuntimeException('Price action modified SMTP integration.');
}
if($GLOBALS['si_sales_db']->commits!==1){
    throw new RuntimeException('Price action did not commit the six values together.');
}

$before=count($GLOBALS['si_sales_setting_writes']);
$bad=$input;$bad['price_oneoff_landing']='16oops';
try{
    adm_si_sales_prices_save($bad);
    throw new RuntimeException('Invalid price was incorrectly accepted.');
}catch(RuntimeException $e){
    if(str_contains($e->getMessage(),'incorrectly accepted'))throw $e;
}
if(count($GLOBALS['si_sales_setting_writes'])!==$before){
    throw new RuntimeException('Invalid price caused a partial save.');
}

$html=file_get_contents(dirname(__DIR__).'/admin/app/diagnostic_sales.php')?:'';
$checks=[
    'two independent forms'=>substr_count($html,'<form method="post" class="panel si-sales-card"')===2,
    'dedicated actions'=>str_contains($html,'value="si_sales_mail_save"')&&str_contains($html,'value="si_sales_prices_save"'),
    'distinct save buttons'=>str_contains($html,'Salvar configurações do e-mail')&&str_contains($html,'Salvar tabela de preços'),
    'localized feedback'=>str_contains($html,"\$feedback['section']"),
    'no legacy bundled action'=>!str_contains($html,'si_sales_settings_save'),
];
foreach($checks as $name=>$pass)if(!$pass)throw new RuntimeException('Settings form regression: '.$name);

echo "DIAGNOSTIC_SALES_ISOLATED_SETTINGS_OK\n";
