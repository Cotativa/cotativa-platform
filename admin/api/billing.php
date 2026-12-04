<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require dirname(__DIR__).'/app/billing.php';
adm_require_auth();
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
try{
 $d=adm_billing_dashboard();$events=[];
 foreach(array_slice($d['payments'],0,5) as $p)$events[]=['type'=>'payment','client'=>$p['client_name'],'text'=>'Pagamento recebido','amount'=>(float)$p['amount'],'at'=>$p['paid_at']];
 foreach($d['charges'] as $c){if(count($events)>=10)break;if(in_array($c['computed_status'],['overdue','due_soon'],true))$events[]=['type'=>$c['computed_status'],'client'=>$c['client_name'],'text'=>adm_billing_status($c['computed_status']),'amount'=>(float)$c['amount'],'at'=>$c['due_date']];}
 echo json_encode(['ok'=>true,'sum'=>$d['sum'],'trend'=>$d['trend'],'events'=>$events,'updated_at'=>date('c')],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){http_response_code(500);echo json_encode(['ok'=>false,'message'=>'Financeiro indisponível no momento.'],JSON_UNESCAPED_UNICODE);}
