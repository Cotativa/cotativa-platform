<?php

declare(strict_types=1);

/**
 * Isolated tests: Finance Lab values are simulated, not fetched from any
 * customer database. No external API, SMTP, charge writes or network requests.
 */
$GLOBALS['si_finance_mock_settings']=[];
$GLOBALS['si_finance_mock_audits']=[];
function adm_setting(string $key,mixed $default=null): mixed
{
    return $GLOBALS['si_finance_mock_settings'][$key]??$default;
}
function adm_set_setting(string $key,mixed $value,string $type='string'): void
{
    $GLOBALS['si_finance_mock_settings'][$key]=$value;
}
function adm_audit(string $action,string $entity='',?string $entityId=null,array $meta=[]): void
{
    $GLOBALS['si_finance_mock_audits'][]=[$action,$entityId];
}
function adm_table_exists(string $table): bool
{
    return in_array($table,['billing_contracts','billing_contract_services','billing_clients'],true);
}
function si_check(bool $ok,string $why): void
{
    if(!$ok)throw new RuntimeException($why);
}
final class SiFinanceFakeStatement
{
    public function __construct(private string $query){}
    public function execute(array $params=[]): bool{return true;}
    public function fetch(): array|false
    {
        if(str_contains($this->query,'FROM billing_contracts WHERE id=')){
            return ['id'=>42,'title'=>'Google Ads + SEO','monthly_amount'=>'799.90','status'=>'active'];
        }
        return false;
    }
    public function fetchAll(): array
    {
        if(str_contains($this->query,'SELECT service_name FROM billing_contract_services')){
            return [['service_name'=>'Google Ads'],['service_name'=>'SEO']];
        }
        return [];
    }
}
final class SiFinanceFakeDb
{
    public function prepare(string $query): SiFinanceFakeStatement{return new SiFinanceFakeStatement($query);}
    public function query(string $query): SiFinanceFakeStatement{return new SiFinanceFakeStatement($query);}
}
function adm_db(): SiFinanceFakeDb{return new SiFinanceFakeDb();}

require dirname(__DIR__).'/app/site_intelligence_offer.php';
require dirname(__DIR__).'/admin/app/diagnostic_finance_plans.php';

si_check(count(cot_si_offer_catalog())===6,'Six launch offers must stay intact.');
$draft=adm_si_finance_plan_import(42);
si_check($draft['status']==='draft'&&$draft['amount']===799.90,'Finance Lab amount or draft status incorrect.');
si_check($draft['included']===['Google Ads','SEO'],'Actual recorded service names not preserved.');
si_check(count(cot_si_offer_catalog())===6,'Import must NEVER immediately publish a private contract.');
si_check(count(adm_si_finance_plans_load())===1,'Draft was not persisted.');

try{
    adm_si_finance_plan_import(42);
    throw new RuntimeException('Duplicate Finance Lab contract was imported.');
}catch(RuntimeException $e){
    si_check(str_contains($e->getMessage(),'já foi importado'),'Duplicate not safely blocked');
}

$input=[
    'plan_id'=>$draft['id'],'plan_operation'=>'publish','confirm_public'=>'1',
    'plan_label'=>'Presença Google + SEO',
    'plan_amount'=>'799.90','plan_kind'=>'monthly',
    'plan_summary'=>'Gestão mensal dos canais de pesquisa e visibilidade.',
    'plan_included'=>"Google Ads\nSEO",
    'plan_limits'=>'Uma conta Google Ads, até duas otimizações mensais, sem campanhas adicionais.',
    'plan_not_included'=>'Verba publicitária, hospedagem e serviços adicionais.',
    'plan_delivery'=>'Acompanhamento mensal em horário comercial.',
];
try{
    $default=$input;
    $default['plan_summary']=$draft['summary'];
    adm_si_finance_plan_save($default);
    throw new RuntimeException('Draft placeholder was incorrectly published.');
}catch(RuntimeException $e){
    si_check(str_contains($e->getMessage(),'rascunho'),'Placeholder not rejected');
}
$published=adm_si_finance_plan_save($input);
si_check($published['status']==='published','Explicit publication failed.');
$catalog=cot_si_offer_catalog();
si_check(count($catalog)===7 && isset($catalog[$draft['id']]),'Approved custom plan missing from public catalog.');
si_check(cot_si_offer_price($draft['id'])===799.90,'Decimal price lost from Finance Lab reference.');
$scope=cot_si_offer_scope($draft['id']);
si_check($scope['included']===['Google Ads','SEO'],'Approved scope missing.');
$publicOffer=cot_si_offer_build('juridico',['overall'=>76,'seo'=>63,'conversion'=>83],[],[], 'empresa.example');
si_check(count($publicOffer['plans'])===7,'Custom plan missing from client-facing proposal.');
si_check(!str_contains(json_encode($publicOffer,JSON_UNESCAPED_UNICODE)?:'','source_contract_id')
    && !str_contains(json_encode($publicOffer,JSON_UNESCAPED_UNICODE)?:'','client_name'),
    'Private Finance Lab identifiers leaked in public API.');

$input['plan_operation']='save';$input['plan_amount']='899.50';
$again=adm_si_finance_plan_save($input);
si_check($again['status']==='draft','Editing a live plan must require renewed publication.');
si_check(count(cot_si_offer_catalog())===6,'Saving draft leaked unapproved new pricing.');
$input['plan_operation']='publish';
$input['confirm_public']='1';
$again=adm_si_finance_plan_save($input);
si_check($again['status']==='published' && cot_si_offer_price($draft['id'])===899.5,
    'New explicitly approved value was not published.');
$archived=adm_si_finance_plan_save(['plan_id'=>$draft['id'],'plan_operation'=>'archive']);
si_check($archived['status']==='archived' && count(cot_si_offer_catalog())===6,
    'Archive should remove public plan without affecting standard offers.');
$restored=adm_si_finance_plan_save(['plan_id'=>$draft['id'],'plan_operation'=>'restore']);
si_check($restored['status']==='draft'&&count(cot_si_offer_catalog())===6,
    'Restoring an archive must create a private draft, never auto-publish.');

$ui=file_get_contents(dirname(__DIR__).'/admin/app/diagnostic_sales.php')?:'';
$route=file_get_contents(dirname(__DIR__).'/admin/index.php')?:'';
si_check(str_contains($ui,'Criar rascunho deste contrato') && str_contains($ui,'Salvar e publicar'),
    'Finance Lab review or publication UI missing');
si_check(str_contains($route,'si_sales_finance_plan_import') && str_contains($route,'si_sales_finance_plan_save'),
    'Admin-only actions missing');
echo "SITE_INTELLIGENCE_FINANCE_PLANS_SMOKE_OK\n";
