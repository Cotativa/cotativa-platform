<?php
declare(strict_types=1);

// Isolated contract test: does not access network, database, Gemini, SMTP,
// GitHub Actions or modify production.
$GLOBALS['settings']=[];
$GLOBALS['writes']=[];
$GLOBALS['integration_writes']=[];
final class OfferPricingFakeDb
{
    public int $commits=0;
    private bool $open=false;
    public function beginTransaction(): void {$this->open=true;}
    public function commit(): void {$this->commits++;$this->open=false;}
    public function inTransaction(): bool {return $this->open;}
    public function rollBack(): void {$this->open=false;}
}
$GLOBALS['fake_db']=new OfferPricingFakeDb();
function adm_db(): OfferPricingFakeDb{return $GLOBALS['fake_db'];}
function adm_setting(string $key,mixed $default=null): mixed{return $GLOBALS['settings'][$key]??$default;}
function adm_set_setting(string $key,mixed $value,string $type='string'): void
{
    $GLOBALS['settings'][$key]=$value;
    $GLOBALS['writes'][]=['key'=>$key,'value'=>$value,'type'=>$type];
}
function adm_audit(string $action,string $entity='',?string $entityId=null,array $meta=[]): void {}
require dirname(__DIR__).'/app/site_intelligence_offer.php';
require dirname(__DIR__).'/admin/app/diagnostic_sales.php';

$expected=[
    'monthly_start'=>490,
    'monthly_growth'=>890,
    'monthly_performance'=>1490,
    'oneoff_audit'=>890,
    'oneoff_landing'=>1400,
    'oneoff_site'=>3490,
];
$catalog=cot_si_offer_catalog();
if(count($catalog)!==6)throw new RuntimeException('Expected six launch offers.');
foreach($expected as $key=>$price){
    if((int)($catalog[$key]['amount']??0)!==$price)throw new RuntimeException('Unexpected launch price: '.$key);
    $scope=cot_si_offer_scope($key);
    if(count($scope['included']??[])<1)throw new RuntimeException('No included work: '.$key);
    foreach(['summary','limits','not_included','delivery'] as $field){
        if(empty($scope[$field]))throw new RuntimeException('Missing '.$field.' for '.$key);
    }
}
if($catalog['monthly_start']['kind']!=='monthly'||$catalog['oneoff_site']['kind']!=='oneoff')throw new RuntimeException('Service kinds mixed.');

$offer=cot_si_offer_build('servicos',[
    'overall'=>57,'seo'=>42,'performance'=>78,'security'=>95,'conversion'=>35,
],[],[],'example.org');
if(count($offer['plans'])!==6)throw new RuntimeException('Offer builder did not return the six plans.');
foreach($offer['plans'] as $p){
    if($p['price']!==$expected[$p['id']])throw new RuntimeException('Public offer wrong price.');
    if(empty($p['scope']['not_included']))throw new RuntimeException('Public scope lacks exclusion.');
}

// Price-only callers must stay compatible and must never mutate SMTP.
$input=[];
foreach($expected as $key=>$price)$input['price_'.$key]=(string)$price;
$r=adm_si_sales_prices_save($input);
if(($r['updated']??0)!==6||($r['scopes_updated']??-1)!==0)throw new RuntimeException('Price-only saving failed.');
if($GLOBALS['fake_db']->commits!==1)throw new RuntimeException('Transaction did not commit once.');
if($GLOBALS['integration_writes']!==[])throw new RuntimeException('Pricing modified integrations.');

$input['scope_monthly_start_summary']='Presença digital essencial com escopo limitado';
$input['scope_monthly_start_included']="Monitoramento mensal\nUm ajuste simples por mês";
$input['scope_monthly_start_limits']='1 site e uma alteração simples de até 30 minutos.';
$input['scope_monthly_start_not_included']='Não inclui campanhas nem redesign.';
$input['scope_monthly_start_delivery']='Resumo mensal entregue no período.';
$r=adm_si_sales_prices_save($input);
if(($r['scopes_updated']??0)!==1)throw new RuntimeException('Custom scope was not saved.');
$scope=cot_si_offer_scope('monthly_start');
if($scope['summary']!==$input['scope_monthly_start_summary']||count($scope['included'])!==2)throw new RuntimeException('Custom scope ignored.');

$writes=count($GLOBALS['writes']);
$bad=$input;$bad['scope_monthly_start_included']='';
try{
    adm_si_sales_prices_save($bad);
    throw new RuntimeException('Invalid empty inclusions unexpectedly accepted.');
}catch(RuntimeException $e){
    if(str_contains($e->getMessage(),'unexpectedly accepted'))throw $e;
}
if(count($GLOBALS['writes'])!==$writes)throw new RuntimeException('Invalid scope partially saved.');

$mig=file_get_contents(dirname(__DIR__).'/admin/app/migrations.php')?:'';
if(!str_contains($mig,'si_offer_launch_prices_42937_done')
    ||!str_contains($mig,'si_offer_launch_prices_42937_backup')
    ||!str_contains($mig,"'monthly_start'=>490")
    ||!str_contains($mig,"'monthly_performance'=>1490")){
    throw new RuntimeException('One-time launch-price update is missing or unguarded.');
}
$js=file_get_contents(dirname(__DIR__).'/assets/js/site-intelligence-thanks.js')?:'';
if(!str_contains($js,'cot-thanks-included')||!str_contains($js,'cot-thanks-plan-details')){
    throw new RuntimeException('Public commercial proposal does not show deliverables and limits.');
}
echo "COTATIVA_LAUNCH_PRICING_SCOPE_42937_OK\n";
