<?php

declare(strict_types=1);

/**
 * Site Intelligence commercial reference plans copied from Finance Lab.
 *
 * Data boundary:
 * - Finance contracts, client names and client values are read only in Admin.
 * - Import creates a PRIVATE DRAFT, never a public plan.
 * - Public proposals use only an explicitly approved snapshot (no client ID/name).
 * - Future Finance Lab contract changes do not silently affect public prices.
 * - The six standard plans, the SMTP integration and billing data are untouched.
 */

function adm_si_finance_contracts_preview(int $limit=80): array
{
    $limit=max(1,min(120,$limit));
    if(!adm_table_exists('billing_contracts')
       ||!adm_table_exists('billing_contract_services')
       ||!adm_table_exists('billing_clients')){
        return ['available'=>false,'contracts'=>[],'count'=>0,'sum'=>0,'service_counts'=>[],
            'error'=>'As tabelas de contratos e serviços do Finance Lab ainda não estão disponíveis.'];
    }

    $db=adm_db();
    // The client identity is ADMIN-ONLY and never copied to the commercial
    // catalog or to the diagnosis API.
    $contracts=$db->query("SELECT c.id,c.title,c.monthly_amount,c.starts_on,c.status,
            b.name client_name,b.company_name
        FROM billing_contracts c
        JOIN billing_clients b ON b.id=c.client_id
        WHERE c.status='active'
        ORDER BY c.id DESC LIMIT ".$limit)->fetchAll()?:[];

    $ids=array_values(array_map(static fn(array $c):int=>(int)$c['id'],$contracts));
    $servicesByContract=[];
    $serviceCounts=[];
    if($ids){
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $q=$db->prepare("SELECT contract_id,service_name
            FROM billing_contract_services
            WHERE contract_id IN ($marks) ORDER BY id ASC");
        $q->execute($ids);
        foreach(($q->fetchAll()?:[]) as $row){
            $id=(int)$row['contract_id'];
            $name=mb_substr(trim((string)$row['service_name']),0,190);
            if($name==='')continue;
            if(!in_array($name,$servicesByContract[$id]??[],true)){
                $servicesByContract[$id][]=$name;
                $serviceCounts[$name]=($serviceCounts[$name]??0)+1;
            }
        }
    }
    arsort($serviceCounts,SORT_NUMERIC);
    $total=0.0;
    foreach($contracts as &$contract){
        $id=(int)$contract['id'];
        $contract['services']=$servicesByContract[$id]??[];
        $contract['monthly_amount']=(float)$contract['monthly_amount'];
        $total+=$contract['monthly_amount'];
    }
    unset($contract);

    return [
        'available'=>true,
        'contracts'=>$contracts,'count'=>count($contracts),
        'sum'=>round($total,2),'service_counts'=>$serviceCounts,
        'limited'=>count($contracts)>=$limit,'error'=>'',
    ];
}

/** Private drafts and approved publication snapshots in one settings JSON. */
function adm_si_finance_plans_load(): array
{
    $value=adm_setting('si_offer_finance_plan_drafts',[]);
    if(!is_array($value))return [];
    $plans=[];
    foreach($value as $row){
        if(!is_array($row))continue;
        $id=(string)($row['id']??'');
        if(!preg_match('/^fl_[a-f0-9]{16}$/D',$id))continue;
        $plans[$id]=$row;
    }
    return array_values($plans);
}

function adm_si_finance_plans_write(array $plans): void
{
    if(count($plans)>60)throw new RuntimeException('Limite de 60 planos personalizados atingido. Arquive ofertas antigas antes de importar outras.');
    adm_set_setting('si_offer_finance_plan_drafts',array_values($plans),'json');
}

function adm_si_finance_plan_import(int $contractId): array
{
    if($contractId<=0)throw new RuntimeException('Selecione um contrato ativo do Finance Lab.');
    if(!adm_table_exists('billing_contracts')||!adm_table_exists('billing_contract_services')){
        throw new RuntimeException('Finance Lab indisponível. Nenhum plano foi alterado.');
    }
    $db=adm_db();
    $q=$db->prepare("SELECT id,title,monthly_amount,status FROM billing_contracts WHERE id=? LIMIT 1");
    $q->execute([$contractId]);
    $contract=$q->fetch();
    if(!$contract||(string)$contract['status']!=='active'){
        throw new RuntimeException('Contrato não encontrado ou não está ativo.');
    }
    $amount=round((float)$contract['monthly_amount'],2);
    if($amount<=0||$amount>100000){
        throw new RuntimeException('O contrato precisa ter mensalidade positiva de até R$ 100.000,00 para importar uma referência.');
    }
    $q=$db->prepare("SELECT service_name FROM billing_contract_services WHERE contract_id=? ORDER BY id ASC");
    $q->execute([$contractId]);
    $services=[];
    foreach(($q->fetchAll()?:[]) as $row){
        $service=mb_substr(trim((string)$row['service_name']),0,160);
        if($service!==''&&!in_array($service,$services,true))$services[]=$service;
    }
    if(!$services)throw new RuntimeException('O contrato não possui serviços cadastrados para compor uma oferta.');

    $plans=adm_si_finance_plans_load();
    foreach($plans as $row){
        if((int)($row['source_contract_id']??0)===$contractId){
            throw new RuntimeException('Este contrato já foi importado como plano. Edite o rascunho existente.');
        }
    }
    $scopeServices=array_slice($services,0,5);
    $label=mb_substr(count($services)===1?'Plano de '.$services[0]
        :'Pacote '.implode(' + ',array_slice($services,0,2)),0,100);
    $id='fl_'.bin2hex(random_bytes(8));
    $plan=[
        'id'=>$id,'source_contract_id'=>$contractId,
        'source_services'=>$services,'status'=>'draft',
        'label'=>$label,'amount'=>$amount,'kind'=>'monthly',
        'summary'=>'Rascunho derivado de um contrato ativo. Revisar a proposta e o escopo comercial.',
        'included'=>$scopeServices,
        'limits'=>'Definir entregas, quantidade e canais de atendimento antes de publicar.',
        'not_included'=>'Definir exclusões, verba de mídia e despesas de terceiros antes de publicar.',
        'delivery'=>'Serviço recorrente mensal; detalhar as entregas antes da publicação.',
        'created_at'=>date('Y-m-d H:i:s'),'updated_at'=>date('Y-m-d H:i:s'),
    ];
    $plans[]=$plan;
    adm_si_finance_plans_write($plans);
    adm_audit('si_finance_plan_imported','si_custom_plan',$id,[
        'finance_contract_id'=>$contractId,'services'=>count($services),'status'=>'draft',
    ]);
    return $plan;
}

function adm_si_finance_plan_save(array $input): array
{
    $id=trim((string)($input['plan_id']??''));
    $operation=(string)($input['plan_operation']??'save');
    if(!preg_match('/^fl_[a-f0-9]{16}$/D',$id)){
        throw new RuntimeException('Plano personalizado inválido.');
    }
    if(!in_array($operation,['save','publish','unpublish','archive','restore'],true)){
        throw new RuntimeException('Operação inválida para o plano.');
    }
    $plans=adm_si_finance_plans_load();
    $index=null;
    foreach($plans as $i=>$row){
        if((string)$row['id']===$id){$index=$i;break;}
    }
    if($index===null)throw new RuntimeException('O plano não foi encontrado.');
    $old=$plans[$index];

    if(in_array($operation,['archive','unpublish','restore'],true)){
        if($operation==='restore' && (string)($old['status']??'')!=='archived'){
            throw new RuntimeException('Somente planos arquivados podem ser restaurados.');
        }
        $old['status']=$operation==='archive'?'archived':'draft';
        $old['updated_at']=date('Y-m-d H:i:s');
        $plans[$index]=$old;adm_si_finance_plans_write($plans);
        adm_audit('si_finance_plan_'.$operation,'si_custom_plan',$id,[]);
        return $old;
    }
    if(($old['status']??'')==='archived')throw new RuntimeException('Plano arquivado. Importe uma nova referência antes de reutilizá-lo.');

    $label=mb_substr(trim((string)($input['plan_label']??'')),0,101);
    if($label===''||mb_strlen($label)>100)throw new RuntimeException('Informe um nome de plano com até 100 caracteres.');
    $kind=(string)($input['plan_kind']??'monthly');
    if(!in_array($kind,['monthly','oneoff'],true))throw new RuntimeException('Selecione a modalidade mensal ou serviço pontual.');
    $rawAmount=trim((string)($input['plan_amount']??''));
    if(!preg_match('/^\\d{1,6}(?:[.,]\\d{1,2})?$/D',$rawAmount)){
        throw new RuntimeException('Informe o preço numérico, com até duas casas decimais.');
    }
    $amount=round((float)str_replace(',','.',$rawAmount),2);
    if($amount<0.01||$amount>100000)throw new RuntimeException('Preço fora do intervalo permitido.');

    $included=array_values(array_filter(array_map('trim',preg_split('/\\R/u',(string)($input['plan_included']??''))?:[]),static fn(string $v):bool=>$v!==''));
    if(count($included)<1||count($included)>5)throw new RuntimeException('Informe de 1 a 5 serviços/entregas por linha.');
    foreach($included as $item){
        if(mb_strlen($item)>160)throw new RuntimeException('Cada entrega deve ter até 160 caracteres.');
    }
    $fields=['summary'=>220,'limits'=>320,'not_included'=>320,'delivery'=>320];
    $scope=[];
    foreach($fields as $field=>$max){
        $value=trim((string)($input['plan_'.$field]??''));
        if($value===''||mb_strlen($value)>$max){
            throw new RuntimeException('Revise o campo '.$field.' (máximo '.$max.' caracteres).');
        }
        $scope[$field]=$value;
    }
    if($operation==='publish'){
        $publishedCount=0;
        foreach($plans as $planItem){
            if((string)($planItem['status']??'')==='published'
               &&(string)($planItem['id']??'')!==$id)$publishedCount++;
        }
        if($publishedCount>=10){
            throw new RuntimeException('Máximo de 10 planos personalizados públicos. Retire uma oferta antiga antes de publicar outra.');
        }
        if((string)($input['confirm_public']??'')!=='1'){
            throw new RuntimeException('Confirme que conferiu valores, entregas e exclusões antes de publicar.');
        }
        foreach(['summary','limits','not_included','delivery'] as $field){
            if(preg_match('/rascunho|revisar|antes de publicar|antes da publica[cç][aã]o|\\bdefinir\\b/iu',$scope[$field])){
                throw new RuntimeException('O plano ainda contém instruções de rascunho em '.$field.'. Revise antes de publicar.');
            }
        }
    }
    $new=$old;
    $new['label']=$label;
    $new['amount']=$amount;
    $new['kind']=$kind;
    $new['included']=$included;
    foreach($scope as $field=>$value)$new[$field]=$value;
    // Editing a live offer creates a draft, forcing renewed publication approval.
    $new['status']=$operation==='publish'?'published':'draft';
    $new['updated_at']=date('Y-m-d H:i:s');
    $plans[$index]=$new;
    adm_si_finance_plans_write($plans);
    adm_audit('si_finance_plan_'.$operation,'si_custom_plan',$id,[
        'status'=>$new['status'],'monthly_amount_reference'=>(float)($old['amount']??0),
    ]);
    return $new;
}
