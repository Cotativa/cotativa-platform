<?php

declare(strict_types=1);

require_once __DIR__ . '/finance_payment_allocation.php';

function finance_mp_bool(array $input,string $key,bool $default=false): bool
{
    if(!array_key_exists($key,$input)) return $default;
    $v=strtolower(trim((string)$input[$key]));
    return in_array($v,array('1','true','on','yes','sim'),true);
}

function finance_mp_config(): array
{
    $integration=adm_integration('finance_mercado_pago');
    $tokenTestIntegration=adm_integration('finance_mercado_pago_token_test');
    $tokenProductionIntegration=adm_integration('finance_mercado_pago_token_production');
    $webhook=adm_integration('finance_mercado_pago_webhook');
    $webhookProduction=adm_integration('finance_mercado_pago_webhook_production');
    $cfg=is_array($integration['config']??null)?$integration['config']:array();
    $cfg=array_merge(array(
        'mode'=>'test',
        'checkout_enabled'=>true,
        'auto_confirm'=>false,
        'return_base_url'=>'https://cotativa.com',
        'test_buyer_email'=>'',
        'relay_public_url'=>'',
    ),$cfg);

    $mode=(string)($cfg['mode']??'test');
    if(!in_array($mode,array('test','production'),true)) $mode='test';

    // Environment-specific Access Tokens. The legacy integration secret is used
    // only as a compatibility fallback for the currently saved environment.
    $legacyToken=trim((string)($integration['secret']??''));
    $testToken=trim((string)($tokenTestIntegration['secret']??''));
    $productionToken=trim((string)($tokenProductionIntegration['secret']??''));
    // Never infer environment from token prefix: Mercado Pago documents that
    // test credentials may also use APP_USR. The saved application mode is the
    // only compatibility signal for a legacy token.
    if($testToken==='' && $mode==='test') $testToken=$legacyToken;
    if($productionToken==='' && $mode==='production') $productionToken=$legacyToken;
    $activeToken=$mode==='production'?$productionToken:$testToken;

    return array(
        'enabled'=>!empty($integration['enabled']),
        'mode'=>$mode,
        'checkout_enabled'=>!empty($cfg['checkout_enabled']),
        'auto_confirm'=>!empty($cfg['auto_confirm']),
        'return_base_url'=>rtrim((string)($cfg['return_base_url']??'https://cotativa.com'),'/'),
        'test_buyer_email'=>trim((string)($cfg['test_buyer_email']??'')),
        'relay_public_url'=>trim((string)($cfg['relay_public_url']??'')),
        'access_token'=>$activeToken,
        'access_token_test'=>$testToken,
        'access_token_production'=>$productionToken,
        'access_token_configured'=>$activeToken!=='',
        'access_token_test_configured'=>$testToken!=='',
        'access_token_production_configured'=>$productionToken!=='',
        // Backward compatibility: the original webhook integration stores TESTE.
        'webhook_secret'=>(string)($webhook['secret']??''),
        'webhook_secret_test'=>(string)($webhook['secret']??''),
        'webhook_secret_production'=>(string)($webhookProduction['secret']??''),
        'webhook_secret_configured'=>trim((string)($webhook['secret']??''))!=='',
        'webhook_secret_test_configured'=>trim((string)($webhook['secret']??''))!=='',
        'webhook_secret_production_configured'=>trim((string)($webhookProduction['secret']??''))!=='',
        'last_test_at'=>(string)adm_setting('billing_mp_last_test_at',''),
        'last_webhook_at'=>(string)adm_setting('billing_mp_last_webhook_at',''),
        'last_webhook_status'=>(string)adm_setting('billing_mp_last_webhook_status',''),
        'webhook_url'=>trim((string)($cfg['relay_public_url']??''))!=='' ? trim((string)$cfg['relay_public_url']) : 'https://cotativa.com/pagamento.php?mp_webhook=1',
        'direct_webhook_url'=>'https://cotativa.com/pagamento.php?mp_webhook=1',
    );
}

function finance_mp_public_config(): array
{
    $cfg=finance_mp_config();
    unset(
        $cfg['access_token'],
        $cfg['access_token_test'],
        $cfg['access_token_production'],
        $cfg['webhook_secret'],
        $cfg['webhook_secret_test'],
        $cfg['webhook_secret_production']
    );
    return $cfg;
}

function finance_mp_enabled(): bool
{
    $cfg=finance_mp_config();
    return !empty($cfg['enabled']) && !empty($cfg['checkout_enabled']) && !empty($cfg['access_token_configured']);
}

function finance_mp_save_config(array $input): array
{
    $mode=strtolower(trim((string)($input['mp_mode']??'test')));
    if(!in_array($mode,array('test','production'),true)) throw new RuntimeException('Selecione um modo valido.');

    $enabled=finance_mp_bool($input,'mp_enabled',false);
    $checkoutEnabled=finance_mp_bool($input,'mp_checkout_enabled',true);
    $autoConfirm=finance_mp_bool($input,'mp_auto_confirm',true);
    $accessTokenTest=trim((string)($input['mp_access_token_test']??''));
    $accessTokenProduction=trim((string)($input['mp_access_token_production']??''));
    $webhookSecret=trim((string)($input['mp_webhook_secret']??''));
    $webhookSecretProduction=trim((string)($input['mp_webhook_secret_production']??''));
    $testBuyerEmail=trim((string)($input['mp_test_buyer_email']??''));
    $relayPublicUrl=trim((string)($input['mp_relay_public_url']??''));

    $current=adm_integration('finance_mercado_pago');
    $currentTokenTest=adm_integration('finance_mercado_pago_token_test');
    $currentTokenProduction=adm_integration('finance_mercado_pago_token_production');
    $currentWebhook=adm_integration('finance_mercado_pago_webhook');
    $currentWebhookProduction=adm_integration('finance_mercado_pago_webhook_production');
    $currentCfg=is_array($current['config']??null)?$current['config']:array();
    $currentMode=(string)($currentCfg['mode']??'test');
    $currentTestBuyerEmail=trim((string)($currentCfg['test_buyer_email']??''));
    if($testBuyerEmail==='') $testBuyerEmail=$currentTestBuyerEmail;
    $currentRelayPublicUrl=trim((string)($currentCfg['relay_public_url']??''));
    if($relayPublicUrl==='') $relayPublicUrl=$currentRelayPublicUrl;
    $modeChanged=$currentMode!==$mode;
    $legacyToken=trim((string)($current['secret']??''));
    $existingTestToken=trim((string)($currentTokenTest['secret']??''));
    $existingProductionToken=trim((string)($currentTokenProduction['secret']??''));
    if($existingTestToken==='' && $currentMode==='test') $existingTestToken=$legacyToken;
    if($existingProductionToken==='' && $currentMode==='production') $existingProductionToken=$legacyToken;

    $hasTestToken=$accessTokenTest!=='' || $existingTestToken!=='';
    $hasProductionToken=$accessTokenProduction!=='' || $existingProductionToken!=='';
    $hasWebhookSecret=$webhookSecret!=='' || trim((string)($currentWebhook['secret']??''))!=='';
    $hasWebhookSecretProduction=$webhookSecretProduction!=='' || trim((string)($currentWebhookProduction['secret']??''))!=='';

    if($enabled && $mode==='test' && !$hasTestToken){
        throw new RuntimeException('Informe o Access Token de TESTE do Mercado Pago.');
    }
    if($enabled && $mode==='production' && !$hasProductionToken){
        throw new RuntimeException('Informe o Access Token de PRODUCAO do Mercado Pago.');
    }
    if($enabled && $autoConfirm && $mode==='test' && !$hasWebhookSecret){
        throw new RuntimeException('Informe a chave secreta do Webhook de TESTE para ativar a baixa automatica.');
    }
    if($enabled && $autoConfirm && $mode==='production' && !$hasWebhookSecretProduction){
        throw new RuntimeException('Informe a chave secreta do Webhook de PRODUCAO para ativar a baixa automatica.');
    }
    if($accessTokenTest!=='' && (strlen($accessTokenTest)<20 || preg_match('/\s/',$accessTokenTest))){
        throw new RuntimeException('O Access Token de TESTE parece invalido.');
    }
    if($accessTokenProduction!=='' && (strlen($accessTokenProduction)<20 || preg_match('/\s/',$accessTokenProduction))){
        throw new RuntimeException('O Access Token de PRODUCAO parece invalido.');
    }
    if($webhookSecret!=='' && strlen($webhookSecret)<16){
        throw new RuntimeException('A chave secreta do Webhook de TESTE parece invalida.');
    }
    if($webhookSecretProduction!=='' && strlen($webhookSecretProduction)<16){
        throw new RuntimeException('A chave secreta do Webhook de PRODUCAO parece invalida.');
    }
    if($testBuyerEmail!=='' && (!filter_var($testBuyerEmail,FILTER_VALIDATE_EMAIL) || !preg_match('/@testuser\.com$/i',$testBuyerEmail))){
        throw new RuntimeException('O e-mail do Comprador de teste deve terminar em @testuser.com.');
    }
    if($mode==='test' && $enabled && $testBuyerEmail===''){
        throw new RuntimeException('Informe o e-mail exato da conta Comprador de teste do Mercado Pago.');
    }
    if($relayPublicUrl!=='' && (!filter_var($relayPublicUrl,FILTER_VALIDATE_URL) || stripos($relayPublicUrl,'https://')!==0)){
        throw new RuntimeException('A URL publica do Relay deve ser HTTPS.');
    }

    $config=array(
        'mode'=>$mode,
        'checkout_enabled'=>$checkoutEnabled,
        'auto_confirm'=>$autoConfirm,
        'return_base_url'=>'https://cotativa.com',
        'test_buyer_email'=>$testBuyerEmail,
        'relay_public_url'=>$relayPublicUrl,
    );
    // Main integration now keeps configuration only; environment credentials live separately.
    adm_save_integration('finance_mercado_pago','Mercado Pago Checkout Pro',$enabled,$config,null);

    if($existingTestToken!=='' || $accessTokenTest!==''){
        adm_save_integration(
            'finance_mercado_pago_token_test',
            'Mercado Pago Access Token TESTE',
            $enabled,
            array('mode'=>'test'),
            $accessTokenTest!==''?$accessTokenTest:$existingTestToken
        );
    }
    if($existingProductionToken!=='' || $accessTokenProduction!==''){
        adm_save_integration(
            'finance_mercado_pago_token_production',
            'Mercado Pago Access Token PRODUCAO',
            $enabled,
            array('mode'=>'production'),
            $accessTokenProduction!==''?$accessTokenProduction:$existingProductionToken
        );
    }

    adm_save_integration(
        'finance_mercado_pago_webhook',
        'Mercado Pago Webhook TESTE',
        $enabled&&$autoConfirm,
        array('mode'=>'test'),
        $webhookSecret!==''?$webhookSecret:null
    );
    adm_save_integration(
        'finance_mercado_pago_webhook_production',
        'Mercado Pago Webhook PRODUCAO',
        $enabled&&$autoConfirm,
        array('mode'=>'production'),
        $webhookSecretProduction!==''?$webhookSecretProduction:null
    );
    if($modeChanged || $accessTokenTest!=='' || $accessTokenProduction!==''){
        adm_set_setting('billing_mp_last_test_at','');
    }
    if($modeChanged || $webhookSecret!=='' || $webhookSecretProduction!==''){
        adm_set_setting('billing_mp_last_webhook_at','');
        adm_set_setting('billing_mp_last_webhook_status','');
    }

    adm_audit('finance_lab_mercado_pago_config_updated','integration','finance_mercado_pago',array(
        'enabled'=>$enabled,'mode'=>$mode,'checkout_enabled'=>$checkoutEnabled,'auto_confirm'=>$autoConfirm
    ));
    adm_log('FINANCE_MP_CONFIG_UPDATED',array(
        'enabled'=>$enabled,'mode'=>$mode,'checkout_enabled'=>$checkoutEnabled,'auto_confirm'=>$autoConfirm
    ));

    return finance_mp_public_config();
}

function finance_mp_api(string $method,string $path,?array $body=null,?string $idempotencyKey=null): array
{
    $cfg=finance_mp_config();
    $token=trim((string)($cfg['access_token']??''));
    if($token==='') throw new RuntimeException('Access Token do Mercado Pago nao configurado.');
    if(!function_exists('curl_init')) throw new RuntimeException('cURL nao esta disponivel no servidor.');

    $url='https://api.mercadopago.com'.($path[0]==='/'?$path:'/'.$path);
    $headers=array(
        'Accept: application/json',
        'Authorization: Bearer '.$token,
    );
    if($body!==null) $headers[]='Content-Type: application/json';
    if($idempotencyKey!==null && $idempotencyKey!=='') $headers[]='X-Idempotency-Key: '.$idempotencyKey;

    $ch=curl_init($url);
    curl_setopt($ch,CURLOPT_RETURNTRANSFER,true);
    curl_setopt($ch,CURLOPT_CONNECTTIMEOUT,8);
    curl_setopt($ch,CURLOPT_TIMEOUT,20);
    curl_setopt($ch,CURLOPT_HTTPHEADER,$headers);
    curl_setopt($ch,CURLOPT_CUSTOMREQUEST,strtoupper($method));
    if($body!==null){
        curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }
    $raw=curl_exec($ch);
    if($raw===false){
        $err=curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('Falha ao conectar ao Mercado Pago: '.$err);
    }
    $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);

    $json=json_decode((string)$raw,true);
    if(!is_array($json)) $json=array('raw'=>(string)$raw);
    if($status<200 || $status>=300){
        $parts=array();
        if(!empty($json['message'])) $parts[]=(string)$json['message'];
        if(!empty($json['error']) && (string)$json['error']!==(string)($json['message']??'')) $parts[]=(string)$json['error'];
        if(!empty($json['errors']) && is_array($json['errors'])){
            foreach($json['errors'] as $item){
                if(!is_array($item)) continue;
                $code=trim((string)($item['code']??$item['error']??''));
                $detail=trim((string)($item['message']??$item['detail']??$item['description']??''));
                $line=trim(($code!==''?$code.': ':'').$detail);
                if($line!=='') $parts[]=$line;
            }
        }
        if(!empty($json['details']) && is_array($json['details'])){
            foreach($json['details'] as $item){
                if(is_string($item)){
                    $line=trim($item);
                }elseif(is_array($item)){
                    $field=trim((string)($item['field']??$item['property']??$item['path']??''));
                    $code=trim((string)($item['code']??$item['error']??''));
                    $detail=trim((string)($item['message']??$item['detail']??$item['description']??''));
                    $prefix=array_filter(array($field,$code),static function($v){return $v!=='';});
                    $line=trim(($prefix?implode(' · ',$prefix).': ':'').$detail);
                }else{
                    $line='';
                }
                if($line!=='') $parts[]=$line;
            }
        }
        if(!$parts && !empty($json['cause']) && is_array($json['cause'])){
            foreach($json['cause'] as $item){
                if(!is_array($item)) continue;
                $code=trim((string)($item['code']??''));
                $detail=trim((string)($item['description']??$item['message']??''));
                $line=trim(($code!==''?$code.': ':'').$detail);
                if($line!=='') $parts[]=$line;
            }
        }
        $message=$parts?implode(' | ',array_values(array_unique($parts))):'Erro HTTP '.$status;
        adm_log('FINANCE_MP_API_ERROR',array(
            'http_status'=>$status,
            'method'=>strtoupper($method),
            'path'=>$path,
            'response'=>$json
        ));
        throw new RuntimeException('Mercado Pago: '.$message);
    }
    return $json;
}

function finance_mp_test_connection(): array
{
    $methods=finance_mp_api('GET','/v1/payment_methods');
    if(!is_array($methods)) throw new RuntimeException('Resposta inesperada do Mercado Pago.');
    $now=(new DateTimeImmutable('now',new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
    adm_set_setting('billing_mp_last_test_at',$now);
    adm_audit('finance_lab_mercado_pago_test_ok','integration','finance_mercado_pago',array('at'=>$now));
    adm_log('FINANCE_MP_TEST_OK',array('at'=>$now,'methods'=>count($methods)));
    return array('ok'=>true,'at'=>$now,'methods'=>count($methods));
}

function finance_mp_uuid(): string
{
    $data=random_bytes(16);
    $data[6]=chr((ord($data[6])&0x0f)|0x40);
    $data[8]=chr((ord($data[8])&0x3f)|0x80);
    $hex=bin2hex($data);
    return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
}

function finance_mp_find_charge_in_portal(array $portal,int $chargeId): ?array
{
    foreach(($portal['charges']??array()) as $charge){
        if((int)($charge['id']??0)===$chargeId) return $charge;
    }
    return null;
}

function finance_mp_checkout_url_for_portal(array $portal,string $orderId): string
{
    $orderId=trim($orderId);
    $shareId=(int)($portal['share']['id']??0);
    if($orderId==='' || $shareId<=0 || !adm_table_exists('billing_mp_orders')) return '';

    $cfg=finance_mp_config();
    $st=adm_db()->prepare(
        "SELECT checkout_url FROM billing_mp_orders
         WHERE mp_order_id=? AND share_link_id=? AND environment=?
         ORDER BY id DESC LIMIT 1"
    );
    $st->execute(array($orderId,$shareId,(string)$cfg['mode']));
    $url=trim((string)($st->fetchColumn()?:''));
    if($url==='' || !filter_var($url,FILTER_VALIDATE_URL)) return '';

    $parts=parse_url($url);
    $scheme=strtolower((string)($parts['scheme']??''));
    $host=strtolower((string)($parts['host']??''));
    if($scheme!=='https' || !preg_match('/(^|\.)mercadopago\.[a-z.]+$/i',$host)) return '';
    return $url;
}

function finance_mp_create_checkout(array $portal,string $token,int $chargeId): array
{
    if(!finance_mp_enabled()) throw new RuntimeException('Mercado Pago ainda nao esta habilitado.');

    $selected=$portal['selected']??null;
    if(!is_array($selected) || (string)($selected['method_type']??'')!=='mercado_pago'){
        throw new RuntimeException('Selecione Mercado Pago como forma de pagamento.');
    }

    $charge=finance_mp_find_charge_in_portal($portal,$chargeId);
    if(!$charge) throw new RuntimeException('Parcela invalida.');

    $remaining=max(0.0,round((float)($charge['amount']??0)-(float)($charge['paid_amount']??0),2));
    if($remaining<=0.001) throw new RuntimeException('Esta parcela ja esta quitada.');

    $cfg=finance_mp_config();
    $existing=null;
    // Em TESTE, sempre crie uma Order nova. Checkouts sandbox podem ficar
    // associados ao contexto/sessao em que foram abertos, o que atrapalha
    // validacoes em janela anonima ou com outro comprador de teste.
    // Em PRODUCAO, reaproveitar uma Order recente evita duplicidade por clique duplo.
    if((string)$cfg['mode']==='production' && adm_table_exists('billing_mp_orders')){
        $st=adm_db()->prepare(
            "SELECT * FROM billing_mp_orders
             WHERE charge_id=? AND amount=? AND environment=? AND status IN ('created','action_required')
               AND created_at>=DATE_SUB(NOW(),INTERVAL 20 HOUR)
             ORDER BY id DESC LIMIT 1"
        );
        $st->execute(array($chargeId,$remaining,(string)$cfg['mode']));
        $existing=$st->fetch();
    }
    if($existing && !empty($existing['checkout_url'])){
        return array(
            'order_id'=>(string)$existing['mp_order_id'],
            'checkout_url'=>(string)$existing['checkout_url'],
            'reused'=>true
        );
    }

    $share=$portal['share'];
    $shareId=(int)($share['id']??0);
    $clientId=(int)($share['client_id']??0);
    $payerEmail=trim((string)($share['email']??''));
    $service=trim((string)($share['contract_title']??''));
    if($service==='') $service=trim((string)($charge['description']??'Servicos Cotativa'));
    $title='Cotativa - '.$service;
    if(function_exists('mb_substr')) $title=mb_substr($title,0,120,'UTF-8');
    else $title=substr($title,0,120);

    $external='cotativa_c'.$chargeId.'_s'.$shareId.'_'.substr(bin2hex(random_bytes(8)),0,12);
    $external=substr($external,0,64);
    $idempotency=finance_mp_uuid();
    $amount=number_format($remaining,2,'.','');

    $return='/pagamento.php?t='.rawurlencode($token);
    $base=rtrim((string)$cfg['return_base_url'],'/');
    // Payload deliberadamente enxuto: usa apenas o nucleo documentado da
    // Orders API para Checkout Pro e as URLs oficiais de retorno.
    $body=array(
        'type'=>'online',
        'processing_mode'=>'manual',
        'total_amount'=>$amount,
        'external_reference'=>$external,
        'description'=>$title,
        'items'=>array(array(
            'external_code'=>'COTATIVA-'.$chargeId,
            'title'=>$title,
            'description'=>$service!==''?$service:'Servicos Cotativa',
            'quantity'=>1,
            'unit_price'=>$amount,
        )),
        'config'=>array(
            'statement_descriptor'=>'COTATIVA',
            'online'=>array(
                'success_url'=>$base.$return.'&mp=success',
                'pending_url'=>$base.$return.'&mp=pending',
                'failure_url'=>$base.$return.'&mp=failure',
                'auto_return'=>'all',
            )
        ),
    );
    if((string)$cfg['mode']==='test'){
        $testBuyerEmail=trim((string)($cfg['test_buyer_email']??''));
        if($testBuyerEmail==='' || !filter_var($testBuyerEmail,FILTER_VALIDATE_EMAIL) || !preg_match('/@testuser\.com$/i',$testBuyerEmail)){
            throw new RuntimeException('Configure o e-mail exato da conta Comprador de teste antes de criar a Order.');
        }
        $body['payer']=array('email'=>$testBuyerEmail);
    }elseif(filter_var($payerEmail,FILTER_VALIDATE_EMAIL)){
        $body['payer']=array('email'=>$payerEmail);
    }

    $result=finance_mp_api('POST','/v1/orders',$body,$idempotency);
    $orderId=trim((string)($result['id']??''));
    $checkoutUrl=trim((string)($result['checkout_url']??''));
    if($orderId===''||$checkoutUrl==='') throw new RuntimeException('Mercado Pago nao retornou a URL do checkout.');

    adm_db()->prepare(
        "INSERT INTO billing_mp_orders
         (charge_id,client_id,share_link_id,mp_order_id,external_reference,checkout_url,idempotency_key,environment,amount,status,status_detail,total_paid_amount,payload_json,last_synced_at,paid_at,created_at,updated_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NULL,NOW(),NOW())"
    )->execute(array(
        $chargeId,$clientId,$shareId,$orderId,$external,$checkoutUrl,$idempotency,(string)$cfg['mode'],$remaining,
        (string)($result['status']??'created'),(string)($result['status_detail']??''),(float)($result['total_paid_amount']??0),
        json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)
    ));

    adm_log('FINANCE_MP_ORDER_CREATED',array(
        'mp_order_id'=>$orderId,'charge_id'=>$chargeId,'client_id'=>$clientId,'amount'=>$remaining,'mode'=>$cfg['mode']
    ));
    return array('order_id'=>$orderId,'checkout_url'=>$checkoutUrl,'reused'=>false);
}

function finance_mp_sync_latest_for_portal(array $portal): ?array
{
    if(!adm_table_exists('billing_mp_orders')) return null;
    $shareId=(int)($portal['share']['id']??0);
    if($shareId<=0) return null;

    $cfg=finance_mp_config();
    $st=adm_db()->prepare(
        "SELECT mp_order_id
         FROM billing_mp_orders
         WHERE share_link_id=? AND environment=?
         ORDER BY id DESC
         LIMIT 1"
    );
    $st->execute(array($shareId,(string)$cfg['mode']));
    $orderId=trim((string)($st->fetchColumn()?:''));
    if($orderId==='') return null;

    return finance_mp_sync_order($orderId);
}

function finance_mp_parse_paid_at(array $order): string
{
    foreach(array('last_updated_date','date_created') as $key){
        $raw=trim((string)($order[$key]??''));
        if($raw==='') continue;
        try{
            $dt=new DateTimeImmutable($raw);
            return $dt->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('Y-m-d H:i:s');
        }catch(Throwable $e){}
    }
    return (new DateTimeImmutable('now',new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
}

function finance_mp_reconcile_charge(int $chargeId): void
{
    $paidExpr=finance_payment_effective_paid_sql('c','cp');
    $st=adm_db()->prepare(
        "SELECT c.id,c.amount,c.status,c.competency_id,c.one_off_id,".$paidExpr." paid_amount
         FROM billing_charges c
         LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
         WHERE c.id=? LIMIT 1"
    );
    $st->execute(array($chargeId));
    $charge=$st->fetch();
    if(!$charge) return;

    $total=(float)($charge['amount']??0);
    $paid=(float)($charge['paid_amount']??0);
    $status=$paid<=0.001?'open':(($paid+0.001>=$total)?'paid':'partial');
    $paidAt=$status==='paid'
        ?(string)(adm_db()->query("SELECT MAX(paid_at) FROM billing_payments WHERE charge_id=".(int)$chargeId)->fetchColumn()?:'')
        :null;
    adm_db()->prepare("UPDATE billing_charges SET status=?,paid_at=?,updated_at=NOW() WHERE id=?")
        ->execute(array($status,$paidAt!==''?$paidAt:null,$chargeId));

    $competencyId=(int)($charge['competency_id']??0);
    if($competencyId>0){
        $rows=adm_db()->prepare("SELECT status FROM billing_charges WHERE competency_id=? AND status<>'cancelled'");
        $rows->execute(array($competencyId));
        $statuses=$rows->fetchAll(PDO::FETCH_COLUMN)?:array();
        if($statuses){
            $allPaid=count(array_filter($statuses,static function($s){return $s==='paid';}))===count($statuses);
            $anyPaid=count(array_filter($statuses,static function($s){return $s==='paid'||$s==='partial';}))>0;
            $cpStatus=$allPaid?'paid':($anyPaid?'partial':'open');
            adm_db()->prepare("UPDATE billing_competencies SET status=?,updated_at=NOW() WHERE id=?")
                ->execute(array($cpStatus,$competencyId));
        }
    }

    $oneOffId=(int)($charge['one_off_id']??0);
    if($oneOffId>0){
        adm_db()->prepare("UPDATE billing_one_offs SET status=?,updated_at=NOW() WHERE id=?")
            ->execute(array($status,$oneOffId));
    }
}

function finance_mp_register_paid_order(array $local,array $order): ?int
{
    $mpOrderId=(string)$local['mp_order_id'];
    $reference='Mercado Pago Order '.$mpOrderId;

    $check=adm_db()->prepare("SELECT id FROM billing_payments WHERE reference=? LIMIT 1");
    $check->execute(array($reference));
    $existing=(int)($check->fetchColumn()?:0);
    if($existing>0) return $existing;

    $chargeId=(int)$local['charge_id'];
    $clientId=(int)$local['client_id'];
    $st=adm_db()->prepare(
        "SELECT c.*,cp.competence_date
         FROM billing_charges c
         LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
         WHERE c.id=? LIMIT 1"
    );
    $st->execute(array($chargeId));
    $charge=$st->fetch();
    if(!$charge) throw new RuntimeException('Cobranca local nao encontrada para a order.');

    $paidExpr=finance_payment_effective_paid_sql('c','cp');
    $balanceSt=adm_db()->prepare(
        "SELECT GREATEST(c.amount-".$paidExpr.",0) remaining
         FROM billing_charges c
         LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
         WHERE c.id=?"
    );
    $balanceSt->execute(array($chargeId));
    $remaining=max(0.0,(float)$balanceSt->fetchColumn());
    if($remaining<=0.001) return null;

    $reported=(float)($order['total_paid_amount']??0);
    if($reported<=0.001) $reported=(float)($order['total_amount']??$local['amount']??0);
    $amount=min($remaining,max(0.0,$reported));
    if($amount<=0.001) throw new RuntimeException('A order processada nao informou valor pago.');

    $methodId=null;
    $m=adm_db()->query("SELECT id FROM billing_payment_methods WHERE method_type='mercado_pago' ORDER BY active DESC,id ASC LIMIT 1")->fetchColumn();
    if($m!==false) $methodId=(int)$m;
    $paidAt=finance_mp_parse_paid_at($order);

    adm_db()->prepare(
        "INSERT INTO billing_payments
         (charge_id,client_id,proof_id,payment_method_id,amount,method,reference,notes,paid_at,created_at)
         VALUES (?,?,NULL,?,?,?,?,?,?,NOW())"
    )->execute(array(
        $chargeId,$clientId,$methodId,$amount,'Mercado Pago',$reference,
        'Baixa automatica via Webhook Mercado Pago.',$paidAt
    ));
    $paymentId=(int)adm_db()->lastInsertId();

    finance_mp_reconcile_charge($chargeId);
    adm_audit('finance_mercado_pago_payment_confirmed','billing_payment',(string)$paymentId,array(
        'mp_order_id'=>$mpOrderId,'charge_id'=>$chargeId,'client_id'=>$clientId,'amount'=>$amount
    ));
    adm_log('FINANCE_MP_PAYMENT_CONFIRMED',array(
        'payment_id'=>$paymentId,'mp_order_id'=>$mpOrderId,'charge_id'=>$chargeId,'client_id'=>$clientId,'amount'=>$amount
    ));
    return $paymentId;
}

function finance_mp_sync_order(string $orderId): array
{
    $orderId=trim($orderId);
    if($orderId==='') throw new RuntimeException('Order Mercado Pago invalida.');
    $order=finance_mp_api('GET','/v1/orders/'.rawurlencode($orderId));

    $st=adm_db()->prepare("SELECT * FROM billing_mp_orders WHERE mp_order_id=? LIMIT 1");
    $st->execute(array($orderId));
    $local=$st->fetch();
    if(!$local){
        adm_log('FINANCE_MP_ORDER_NOT_LOCAL',array('mp_order_id'=>$orderId,'status'=>(string)($order['status']??'')));
        return array('local'=>false,'order'=>$order,'payment_id'=>null);
    }

    $status=(string)($order['status']??'');
    $detail=(string)($order['status_detail']??'');
    $totalPaid=(float)($order['total_paid_amount']??0);
    $isPaid=in_array($status,array('processed','approved'),true)
        && $totalPaid+0.001>=(float)($local['amount']??0);

    $paidAt=$isPaid?finance_mp_parse_paid_at($order):null;
    adm_db()->prepare(
        "UPDATE billing_mp_orders
         SET status=?,status_detail=?,total_paid_amount=?,payload_json=?,last_synced_at=NOW(),paid_at=?,updated_at=NOW()
         WHERE id=?"
    )->execute(array(
        $status,$detail,$totalPaid,json_encode($order,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        $paidAt,(int)$local['id']
    ));

    $paymentId=null;
    if($isPaid && !empty(finance_mp_config()['auto_confirm'])){
        $paymentId=finance_mp_register_paid_order($local,$order);
    }
    return array('local'=>true,'order'=>$order,'payment_id'=>$paymentId);
}

function finance_mp_signature_manifest(string $dataId,string $requestId,string $timestamp): string
{
    // Checkout Pro via Orders API: use data.id exactly as received.
    // The official validator builds the manifest with the original query value.
    $exactId=trim($dataId);
    return 'id:'.$exactId.';request-id:'.$requestId.';ts:'.$timestamp.';';
}

function finance_mp_signature_expected(string $dataId,string $requestId,string $timestamp,string $secret): string
{
    return hash_hmac('sha256',finance_mp_signature_manifest($dataId,$requestId,$timestamp),$secret);
}

function finance_mp_validate_signature(string $dataId,string $xSignature,string $xRequestId): bool
{
    $cfg=finance_mp_config();
    if($xSignature===''||$xRequestId===''||$dataId==='') return false;

    $ts='';$v1='';
    foreach(explode(',',$xSignature) as $part){
        $pair=explode('=',$part,2);
        if(count($pair)!==2) continue;
        $key=trim($pair[0]);$value=trim($pair[1]);
        if($key==='ts') $ts=$value;
        elseif($key==='v1') $v1=$value;
    }
    if($ts===''||$v1==='') return false;

    $secrets=array();
    $productionSecret=trim((string)($cfg['webhook_secret_production']??''));
    $testSecret=trim((string)($cfg['webhook_secret_test']??''));

    if((string)($cfg['mode']??'test')==='production'){
        if($productionSecret!=='') $secrets[]=$productionSecret;
    }else{
        // During homologation both Mercado Pago simulators may call the same Relay.
        if($testSecret!=='') $secrets[]=$testSecret;
        if($productionSecret!=='') $secrets[]=$productionSecret;
    }

    foreach(array_values(array_unique($secrets)) as $secret){
        // Current SDKs preserve data.id exactly as received.
        $expectedExact=finance_mp_signature_expected($dataId,$xRequestId,$ts,$secret);
        if(hash_equals($expectedExact,$v1)) return true;

        // Mercado Pago documentation still instructs lowercasing alphanumeric
        // order IDs for signature validation. Accept that documented canonical
        // form too, while keeping the same secret/request-id/timestamp checks.
        $lowerId=strtolower($dataId);
        if($lowerId!==$dataId){
            $expectedLower=finance_mp_signature_expected($lowerId,$xRequestId,$ts,$secret);
            if(hash_equals($expectedLower,$v1)){
                adm_log('FINANCE_MP_WEBHOOK_SIGNATURE_COMPAT',array(
                    'strategy'=>'lowercase_data_id',
                    'order_id'=>$dataId
                ));
                return true;
            }
        }
    }
    return false;
}

function finance_mp_rollback_test_payment(int $paymentId,int $clientId): array
{
    if($paymentId<=0 || $clientId<=0){
        throw new RuntimeException('Pagamento de teste invalido.');
    }

    $cfg=finance_mp_config();
    if((string)$cfg['mode']!=='test'){
        throw new RuntimeException('A limpeza de pagamentos de teste so pode ser executada em modo TESTE.');
    }
    if(!adm_table_exists('billing_payments') || !adm_table_exists('billing_charges')){
        throw new RuntimeException('Estrutura financeira indisponivel.');
    }

    $db=adm_db();
    $filesToDelete=array();
    $db->beginTransaction();
    try{
        $st=$db->prepare(
            "SELECT p.*,c.id charge_id,c.competency_id,c.one_off_id
             FROM billing_payments p
             JOIN billing_charges c ON c.id=p.charge_id
             WHERE p.id=? AND p.client_id=?
             LIMIT 1 FOR UPDATE"
        );
        $st->execute(array($paymentId,$clientId));
        $payment=$st->fetch();
        if(!$payment) throw new RuntimeException('Pagamento nao encontrado.');

        $reference=trim((string)($payment['reference']??''));
        if(!preg_match('/^Mercado Pago Order (ORDTST[A-Z0-9]+)$/',$reference,$m)){
            throw new RuntimeException('Somente pagamentos sandbox ORDTST podem ser removidos por esta acao.');
        }
        $orderId=(string)$m[1];
        $chargeId=(int)$payment['charge_id'];
        $amount=(float)($payment['amount']??0);

        if(adm_table_exists('billing_documents')){
            $docs=$db->prepare(
                "SELECT id,storage_path
                 FROM billing_documents
                 WHERE payment_id=? AND document_type='receipt'"
            );
            $docs->execute(array($paymentId));
            foreach(($docs->fetchAll()?:array()) as $doc){
                $path=trim((string)($doc['storage_path']??''));
                if($path!=='' && strpos($path,'storage/billing/documents/')===0 && strpos($path,'..')===false){
                    $filesToDelete[]=$path;
                }
            }

            if(adm_table_exists('billing_document_links')){
                $db->prepare(
                    "UPDATE billing_document_links
                     SET revoked_at=COALESCE(revoked_at,NOW())
                     WHERE document_id IN (
                         SELECT id FROM billing_documents WHERE payment_id=?
                     )"
                )->execute(array($paymentId));
            }

            $db->prepare(
                "UPDATE billing_documents
                 SET status='superseded'
                 WHERE payment_id=? AND status='active'"
            )->execute(array($paymentId));
        }

        $db->prepare("DELETE FROM billing_payments WHERE id=? AND client_id=?")
            ->execute(array($paymentId,$clientId));

        if(adm_table_exists('billing_mp_webhooks')){
            $db->prepare("DELETE FROM billing_mp_webhooks WHERE mp_order_id=?")
                ->execute(array($orderId));
        }
        if(adm_table_exists('billing_mp_orders')){
            $db->prepare("DELETE FROM billing_mp_orders WHERE mp_order_id=? AND environment='test'")
                ->execute(array($orderId));
        }

        $db->commit();

        foreach($filesToDelete as $relative){
            $absolute=COTATIVA_ROOT.'/'.ltrim($relative,'/');
            if(is_file($absolute)) @unlink($absolute);
        }

        finance_mp_reconcile_charge($chargeId);

        adm_audit('finance_mp_test_payment_cleaned','billing_charge',(string)$chargeId,array(
            'payment_id'=>$paymentId,
            'mp_order_id'=>$orderId,
            'client_id'=>$clientId,
            'amount'=>$amount,
            'source'=>'finance_lab_sandbox_cleanup'
        ));
        adm_log('FINANCE_MP_TEST_PAYMENT_CLEANED',array(
            'payment_id'=>$paymentId,
            'mp_order_id'=>$orderId,
            'charge_id'=>$chargeId,
            'client_id'=>$clientId,
            'amount'=>$amount
        ));

        return array(
            'ok'=>true,
            'payment_id'=>$paymentId,
            'mp_order_id'=>$orderId,
            'charge_id'=>$chargeId,
            'client_id'=>$clientId,
            'amount'=>$amount
        );
    }catch(Throwable $e){
        if($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function finance_mp_rollback_test_order(string $orderId): array
{
    $orderId=trim($orderId);
    if($orderId==='') throw new RuntimeException('Order de teste invalida.');

    $cfg=finance_mp_config();
    if((string)$cfg['mode']!=='test'){
        throw new RuntimeException('A limpeza de pagamentos de teste so pode ser executada em modo TESTE.');
    }
    if(!adm_table_exists('billing_mp_orders') || !adm_table_exists('billing_payments')){
        throw new RuntimeException('Estrutura financeira do Mercado Pago indisponivel.');
    }

    $db=adm_db();
    $db->beginTransaction();
    try{
        $st=$db->prepare(
            "SELECT * FROM billing_mp_orders
             WHERE mp_order_id=? AND environment='test'
             LIMIT 1 FOR UPDATE"
        );
        $st->execute(array($orderId));
        $local=$st->fetch();
        if(!$local) throw new RuntimeException('Order TESTE nao encontrada no Financeiro.');

        $chargeId=(int)($local['charge_id']??0);
        $clientId=(int)($local['client_id']??0);
        if($chargeId<=0 || $clientId<=0){
            throw new RuntimeException('Order de teste sem vinculo financeiro valido.');
        }

        $reference='Mercado Pago Order '.$orderId;
        $pay=$db->prepare(
            "SELECT id,amount,paid_at
             FROM billing_payments
             WHERE charge_id=? AND client_id=? AND reference=?
             LIMIT 1 FOR UPDATE"
        );
        $pay->execute(array($chargeId,$clientId,$reference));
        $payment=$pay->fetch();

        $paymentId=(int)($payment['id']??0);
        $amount=(float)($payment['amount']??0);

        if($paymentId>0){
            if(adm_table_exists('billing_documents')){
                $db->prepare(
                    "UPDATE billing_documents
                     SET status='superseded'
                     WHERE payment_id=? AND status='active'"
                )->execute(array($paymentId));
            }
            $db->prepare("DELETE FROM billing_payments WHERE id=?")->execute(array($paymentId));
        }

        if(adm_table_exists('billing_mp_webhooks')){
            $db->prepare("DELETE FROM billing_mp_webhooks WHERE mp_order_id=?")->execute(array($orderId));
        }

        $db->prepare("DELETE FROM billing_mp_orders WHERE mp_order_id=? AND environment='test'")
            ->execute(array($orderId));

        $db->commit();

        // Recalcula cobranca/competencia depois que o recebimento foi removido.
        finance_mp_reconcile_charge($chargeId);

        adm_audit('finance_mp_test_payment_rolled_back','billing_charge',(string)$chargeId,array(
            'mp_order_id'=>$orderId,
            'payment_id'=>$paymentId?:null,
            'client_id'=>$clientId,
            'amount'=>$amount,
            'source'=>'finance_lab_test_cleanup'
        ));
        adm_log('FINANCE_MP_TEST_PAYMENT_ROLLED_BACK',array(
            'mp_order_id'=>$orderId,
            'payment_id'=>$paymentId?:null,
            'charge_id'=>$chargeId,
            'client_id'=>$clientId,
            'amount'=>$amount
        ));

        return array(
            'ok'=>true,
            'mp_order_id'=>$orderId,
            'payment_id'=>$paymentId,
            'charge_id'=>$chargeId,
            'client_id'=>$clientId,
            'amount'=>$amount
        );
    }catch(Throwable $e){
        if($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function finance_mp_create_quality_test_order(): array
{
    $cfg=finance_mp_config();
    if((string)$cfg['mode']!=='test'){
        throw new RuntimeException('A Order de qualidade so pode ser criada em modo TESTE.');
    }
    if(!finance_mp_enabled()){
        throw new RuntimeException('Ative e valide a integracao do Mercado Pago antes do teste de qualidade.');
    }

    $buyer=trim((string)($cfg['test_buyer_email']??''));
    if($buyer==='' || !filter_var($buyer,FILTER_VALIDATE_EMAIL)){
        throw new RuntimeException('Configure o Comprador de teste antes de gerar a Order de qualidade.');
    }

    $idempotency=finance_mp_uuid();
    $external='cotativa_quality_'.substr(bin2hex(random_bytes(10)),0,20);
    $base=rtrim((string)$cfg['return_base_url'],'/');

    $body=array(
        'type'=>'online',
        'processing_mode'=>'manual',
        'total_amount'=>'1.00',
        'external_reference'=>$external,
        'description'=>'Teste de qualidade da integracao Cotativa',
        'payer'=>array('email'=>$buyer),
        'items'=>array(array(
            'external_code'=>'COTATIVA-QUALITY-001',
            'title'=>'Teste de integracao Cotativa',
            'description'=>'Validacao do Checkout Pro via Orders API, Webhook e conciliacao.',
            'quantity'=>1,
            'unit_price'=>'1.00',
        )),
        'config'=>array(
            'statement_descriptor'=>'COTATIVA',
            'online'=>array(
                'success_url'=>$base.'/',
                'pending_url'=>$base.'/',
                'failure_url'=>$base.'/',
                'auto_return'=>'all',
            )
        ),
    );

    $result=finance_mp_api('POST','/v1/orders',$body,$idempotency);
    $orderId=trim((string)($result['id']??''));
    $checkoutUrl=trim((string)($result['checkout_url']??''));
    if($orderId==='' || $checkoutUrl===''){
        throw new RuntimeException('Mercado Pago nao retornou a Order de qualidade.');
    }

    $now=(new DateTimeImmutable('now',new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
    adm_set_setting('billing_mp_quality_order_id',$orderId);
    adm_set_setting('billing_mp_quality_checkout_url',$checkoutUrl);
    adm_set_setting('billing_mp_quality_created_at',$now);

    adm_log('FINANCE_MP_QUALITY_ORDER_CREATED',array(
        'mp_order_id'=>$orderId,
        'amount'=>'1.00',
        'created_at'=>$now
    ));

    return array(
        'order_id'=>$orderId,
        'checkout_url'=>$checkoutUrl,
        'amount'=>'1.00',
        'created_at'=>$now
    );
}

function finance_mp_webhook_handle(array $query,array $headers,string $rawBody): array
{
    $payload=json_decode($rawBody,true);
    if(!is_array($payload)) $payload=array();

    $type=(string)($payload['type']??($query['type']??''));
    $dataId=trim((string)($query['data.id']??($payload['data']['id']??'')));
    $signature=(string)($headers['x-signature']??$headers['X-Signature']??'');
    $requestId=(string)($headers['x-request-id']??$headers['X-Request-Id']??'');
    $notificationId=trim((string)($payload['id']??''));
    $action=(string)($payload['action']??'');
    $liveMode=!empty($payload['live_mode']);

    if($type!=='' && $type!=='order') return array('ok'=>true,'ignored'=>'type');
    if($dataId==='') throw new RuntimeException('Webhook sem data.id.');
    if(!finance_mp_validate_signature($dataId,$signature,$requestId)){
        throw new RuntimeException('Assinatura do Webhook Mercado Pago invalida.');
    }

    $cfg=finance_mp_config();
    if($cfg['mode']==='production' && !$liveMode){
        throw new RuntimeException('Webhook de teste recebido com integracao em producao.');
    }

    $webhookRowId=null;
    if(adm_table_exists('billing_mp_webhooks')){
        if($notificationId!==''){
            $exists=adm_db()->prepare("SELECT id,status FROM billing_mp_webhooks WHERE notification_id=? LIMIT 1");
            $exists->execute(array($notificationId));
            $existing=$exists->fetch();
            if($existing && (string)$existing['status']==='processed'){
                return array('ok'=>true,'duplicate'=>true,'order_id'=>$dataId);
            }
        }

        $st=adm_db()->prepare(
            "INSERT INTO billing_mp_webhooks
             (notification_id,mp_order_id,action,live_mode,signature_valid,request_id,payload_json,status,error_message,received_at,processed_at)
             VALUES (?,?,?,?,1,?,?,'received',NULL,NOW(),NULL)
             ON DUPLICATE KEY UPDATE
                mp_order_id=VALUES(mp_order_id),action=VALUES(action),live_mode=VALUES(live_mode),
                signature_valid=1,request_id=VALUES(request_id),payload_json=VALUES(payload_json),
                status='received',error_message=NULL,received_at=NOW(),processed_at=NULL"
        );
        $st->execute(array(
            $notificationId!==''?$notificationId:null,$dataId,$action,$liveMode?1:0,$requestId,
            json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)
        ));
        if($notificationId!==''){
            $find=adm_db()->prepare("SELECT id FROM billing_mp_webhooks WHERE notification_id=? LIMIT 1");
            $find->execute(array($notificationId));
            $webhookRowId=(int)($find->fetchColumn()?:0);
        }
    }

    try{
        $sync=finance_mp_sync_order($dataId);
        if($webhookRowId){
            adm_db()->prepare("UPDATE billing_mp_webhooks SET status='processed',processed_at=NOW() WHERE id=?")
                ->execute(array($webhookRowId));
        }
        $now=(new DateTimeImmutable('now',new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
        adm_set_setting('billing_mp_last_webhook_at',$now);
        adm_set_setting('billing_mp_last_webhook_status','ok');
        adm_log('FINANCE_MP_WEBHOOK_PROCESSED',array(
            'notification_id'=>$notificationId,'mp_order_id'=>$dataId,'action'=>$action,
            'payment_id'=>$sync['payment_id']??null
        ));
        return array('ok'=>true,'order_id'=>$dataId,'payment_id'=>$sync['payment_id']??null);
    }catch(Throwable $e){
        if($webhookRowId){
            adm_db()->prepare("UPDATE billing_mp_webhooks SET status='error',error_message=?,processed_at=NOW() WHERE id=?")
                ->execute(array($e->getMessage(),$webhookRowId));
        }
        adm_set_setting('billing_mp_last_webhook_status','error');
        throw $e;
    }
}

function finance_mp_relay_worker_code(): string
{
    return <<<'JS'
const RELAY_URL = 'https://cotativa.com/pagamento.php?mp_relay=1';

export default {
  async fetch(request) {
    if (request.method !== 'POST') {
      return new Response('Method Not Allowed', { status: 405 });
    }

    const url = new URL(request.url);
    const rawBody = await request.text();
    let payload = {};
    try { payload = JSON.parse(rawBody || '{}'); } catch (_) {}

    const dataId =
      url.searchParams.get('data.id') ||
      url.searchParams.get('data_id') ||
      String(payload?.data?.id || '');

    const xSignature = request.headers.get('x-signature') || '';
    const xRequestId = request.headers.get('x-request-id') || '';

    if (!dataId || !xSignature || !xRequestId) {
      return new Response('Missing Mercado Pago signature data', { status: 400 });
    }

    const form = new URLSearchParams();
    form.set('data_id', dataId);
    form.set('x_signature_b64', btoa(xSignature));
    form.set('x_request_id', xRequestId);
    form.set('type', String(payload?.type || url.searchParams.get('type') || 'order'));
    form.set('action', String(payload?.action || ''));
    form.set('live_mode', payload?.live_mode ? '1' : '0');
    form.set('notification_id', String(payload?.id || ''));

    const upstream = await fetch(RELAY_URL, {
      method: 'POST',
      headers: {
        'content-type': 'application/x-www-form-urlencoded;charset=UTF-8',
        'user-agent': 'Cotativa-MercadoPago-Relay/1.0'
      },
      body: form.toString(),
      redirect: 'manual'
    });

    const responseText = await upstream.text();
    const headers = { 'content-type': 'application/json; charset=utf-8' };

    if (upstream.status >= 200 && upstream.status < 300) {
      return new Response(responseText || '{"ok":true}', { status: 200, headers });
    }

    return new Response(
      responseText || JSON.stringify({ ok:false, upstream_status: upstream.status }),
      { status: upstream.status >= 400 && upstream.status < 600 ? upstream.status : 502, headers }
    );
  }
};
JS;
}

function finance_mp_render_config(): void
{
    $cfg=finance_mp_public_config();

    // Durable fallback for observability: if the lightweight settings marker is
    // empty, derive the latest Webhook state from the Webhook history table.
    if((string)($cfg['last_webhook_status']??'')==='' && adm_table_exists('billing_mp_webhooks')){
        try{
            $last=adm_db()->query(
                "SELECT status,received_at,processed_at
                 FROM billing_mp_webhooks
                 ORDER BY COALESCE(processed_at,received_at) DESC,id DESC
                 LIMIT 1"
            )->fetch();
            if(is_array($last)){
                $rawStatus=strtolower(trim((string)($last['status']??'')));
                $cfg['last_webhook_status']=$rawStatus==='processed'?'ok':($rawStatus!==''?$rawStatus:'');
                $cfg['last_webhook_at']=(string)($last['processed_at']??$last['received_at']??'');
            }
        }catch(Throwable $e){
            adm_log('FINANCE_MP_WEBHOOK_OBSERVABILITY_ERROR',array('error'=>$e->getMessage()));
        }
    }
    $saved=is_array($_SESSION['finance_lab_mp_saved']??null)?$_SESSION['finance_lab_mp_saved']:array();
    $test=is_array($_SESSION['finance_lab_mp_test']??null)?$_SESSION['finance_lab_mp_test']:array();
    $error=(string)($_SESSION['finance_lab_mp_error']??'');
    unset($_SESSION['finance_lab_mp_saved'],$_SESSION['finance_lab_mp_test'],$_SESSION['finance_lab_mp_error']);

    echo '<section class="fl-card fl-mp" id="finance-mercado-pago">';
    echo '<div class="fl-card-head"><div><span class="fl-kicker">MERCADO PAGO · CHECKOUT PRO</span><h2>Pix, boleto e cartao com baixa automatica</h2><p>Orders API + Checkout hospedado pelo Mercado Pago. O Cotativa nao recebe dados de cartao.</p></div><strong class="fl-count">'.(!empty($cfg['enabled'])?'ATIVO':'OFF').'</strong></div>';

    if($error!=='') echo '<div class="fl-comm-error">'.finance_lab_e($error).'</div>';
    if($saved) echo '<div class="fl-comms-ok">Configuracao do Mercado Pago salva.</div>';
    if($test) echo '<div class="fl-comms-ok">Conexao validada · '.(int)($test['methods']??0).' meios de pagamento retornados.</div>';

    $activeMode=(string)$cfg['mode'];
    $activeModeLabel=$activeMode==='production'?'PRODUCAO':'TESTE';
    $activeWebhookConfigured=$activeMode==='production'
        ?!empty($cfg['webhook_secret_production_configured'])
        :!empty($cfg['webhook_secret_test_configured']);

    echo '<div class="fl-mp-status">';
    echo '<article><span>Ambiente ativo</span><strong>'.finance_lab_e($activeModeLabel).'</strong></article>';
    echo '<article><span>Access Token · '.finance_lab_e($activeModeLabel).'</span><strong>'.(!empty($cfg['access_token_configured'])?'Protegido':'Pendente').'</strong></article>';
    echo '<article><span>Webhook · '.finance_lab_e($activeModeLabel).'</span><strong>'.($activeWebhookConfigured?'Protegido':'Pendente').'</strong></article>';
    if($activeMode==='test'){
        echo '<article><span>Comprador TESTE</span><strong>'.(!empty($cfg['test_buyer_email'])?'Configurado':'Pendente').'</strong></article>';
    }
    echo '<article><span>Ultima conexao</span><strong>'.finance_lab_e((string)($cfg['last_test_at']?:'—')).'</strong></article>';
    $lastWebhookLabel=(string)($cfg['last_webhook_status']??'');
    if($lastWebhookLabel!==''){
        $lastWebhookLabel=strtoupper($lastWebhookLabel);
        if(!empty($cfg['last_webhook_at'])) $lastWebhookLabel.=' · '.date('d/m/Y H:i',strtotime((string)$cfg['last_webhook_at']));
    }else{
        $lastWebhookLabel='—';
    }
    echo '<article><span>Ultimo webhook</span><strong>'.finance_lab_e($lastWebhookLabel).'</strong></article>';
    echo '</div>';

    echo '<div class="fl-mp-diagnostics">';
    echo '<div><strong>Diagnóstico do ambiente</strong><small>Valida o Access Token do ambiente ativo sem criar cobrança.</small></div>';
    echo '<form method="post"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_mp_test"><button type="submit">Testar conexão</button></form>';
    echo '</div>';

    echo '<form method="post" class="fl-mp-form" data-mp-settings-form>';
    echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_mp_save">';
    echo '<label class="fl-mp-mode-field"><span>Ambiente</span><select name="mp_mode" data-mp-mode><option value="test"'.($cfg['mode']==='test'?' selected':'').'>Teste</option><option value="production"'.($cfg['mode']==='production'?' selected':'').'>Producao</option></select><small data-mp-mode-note>Mostrando somente as credenciais do ambiente selecionado.</small></label>';

    echo '<div class="fl-mp-environment-panel" data-mp-environment-panel="test"'.($cfg['mode']==='test'?'':' hidden').'>';
    echo '<label><span>Access Token · TESTE</span><input type="password" name="mp_access_token_test" autocomplete="new-password" placeholder="'.(!empty($cfg['access_token_test_configured'])?'Ja salvo · deixe em branco para manter':'Cole o Access Token de TESTE').'"></label>';
    echo '<label><span>Chave Webhook · TESTE</span><input type="password" name="mp_webhook_secret" autocomplete="new-password" placeholder="'.(!empty($cfg['webhook_secret_test_configured'])?'Ja salva · deixe em branco para manter':'Cole a chave secreta de TESTE').'"></label>';
    echo '<label class="fl-mp-buyer-field"><span>E-mail do Comprador de teste</span><input type="email" name="mp_test_buyer_email" value="'.finance_lab_e((string)($cfg['test_buyer_email']??'')).'" placeholder="test_user_...@testuser.com"><small>Usado somente no ambiente TESTE.</small></label>';
    echo '</div>';

    echo '<div class="fl-mp-environment-panel" data-mp-environment-panel="production"'.($cfg['mode']==='production'?'':' hidden').'>';
    echo '<label><span>Access Token · PRODUCAO</span><input type="password" name="mp_access_token_production" autocomplete="new-password" placeholder="'.(!empty($cfg['access_token_production_configured'])?'Ja salvo · deixe em branco para manter':'Cole o Access Token de PRODUCAO').'"></label>';
    echo '<label><span>Chave Webhook · PRODUCAO</span><input type="password" name="mp_webhook_secret_production" autocomplete="new-password" placeholder="'.(!empty($cfg['webhook_secret_production_configured'])?'Ja salva · deixe em branco para manter':'Cole a chave secreta de PRODUCAO').'"><small>Use a chave do Mercado Pago → Webhooks → Modo de produção.</small></label>';
    echo '</div>';

    echo '<label class="fl-mp-relay-field"><span>URL publica do Relay</span><input type="url" name="mp_relay_public_url" value="'.finance_lab_e((string)($cfg['relay_public_url']??'')).'" placeholder="https://seu-worker.seu-subdominio.workers.dev"><small>Compartilhada pelos dois ambientes. O Relay nao armazena segredos.</small></label>';
    echo '<div class="fl-mp-switches"><label><input type="checkbox" name="mp_enabled" value="1"'.(!empty($cfg['enabled'])?' checked':'').'> Integracao habilitada</label><label><input type="checkbox" name="mp_checkout_enabled" value="1"'.(!empty($cfg['checkout_enabled'])?' checked':'').'> Checkout no portal</label><label><input type="checkbox" name="mp_auto_confirm" value="1"'.(!empty($cfg['auto_confirm'])?' checked':'').'> Baixa automatica por Webhook</label></div>';
    echo '<div class="fl-mp-actions">';
    echo '<button type="submit" class="fl-mp-save-button"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg><span>Salvar configurações</span></button>';
    echo '<small>As credenciais ficam protegidas e separadas por ambiente.</small>';
    echo '</div>';
    echo '</form>';

    echo '<div class="fl-mp-webhook"><span>URL ativa do Webhook</span><div><input readonly value="'.finance_lab_e((string)$cfg['webhook_url']).'" data-share-url><button type="button" data-copy-share>Copiar URL</button></div><small>'.(!empty($cfg['relay_public_url'])?'Cloudflare Relay ativo. Esta e a URL que deve ficar configurada no Mercado Pago. Rota direta da hospedagem mantida apenas como fallback técnico.':'Configure esta URL no Mercado Pago e selecione <b>Order (Mercado Pago)</b>.').'</small></div>';
    echo '<details class="fl-mp-history"><summary>Plano B · Cloudflare Relay</summary><div>';
    echo '<p><strong>Objetivo:</strong> receber o Webhook fora da hospedagem e repassar para a Cotativa em formato simples, contornando bloqueios 409 do WAF.</p>';
    echo '<p>A assinatura do Mercado Pago continua sendo validada pela propria Cotativa. O Worker nao recebe Access Token nem chave secreta.</p>';
    echo '<div class="fl-share-ready"><textarea readonly data-share-url rows="24" style="width:100%;font:12px/1.45 monospace;white-space:pre">'.finance_lab_e(finance_mp_relay_worker_code()).'</textarea><button type="button" data-copy-share>Copiar codigo do Worker</button></div>';
    echo '<small>Cloudflare: Workers & Pages → Create application → Create Worker → Deploy → Edit code → cole este codigo → Deploy. Depois use a URL workers.dev como URL do Webhook no Mercado Pago.</small>';
    echo '</div></details>';

    $quality=is_array($_SESSION['finance_lab_mp_quality']??null)?$_SESSION['finance_lab_mp_quality']:array();
    unset($_SESSION['finance_lab_mp_quality']);
    $qualityOrder=(string)($quality['order_id']??adm_setting('billing_mp_quality_order_id',''));
    $qualityUrl=(string)($quality['checkout_url']??adm_setting('billing_mp_quality_checkout_url',''));
    $qualityAt=(string)($quality['created_at']??adm_setting('billing_mp_quality_created_at',''));

    if($cfg['mode']==='test'){
    echo '<details class="fl-mp-history" data-mp-test-only><summary>Teste de qualidade isolado</summary><div>';
    echo '<p>Gera uma Order TESTE de R$ 1,00 sem vinculo com clientes, cobrancas ou movimentos do Financeiro. Use esta Order para medir a qualidade sem alterar os numeros reais da Cotativa.</p>';
    echo '<form method="post" class="fl-mp-test"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_mp_quality_create"><button type="submit">Gerar nova Order de qualidade</button></form>';
    if($qualityOrder!==''){
        echo '<div class="fl-share-ready"><span>Order ID</span><input readonly data-share-url value="'.finance_lab_e($qualityOrder).'"><button type="button" data-copy-share>Copiar Order ID</button></div>';
        if($qualityUrl!=='' && filter_var($qualityUrl,FILTER_VALIDATE_URL)){
            echo '<div class="fl-quality-checkout">';
            echo '<span>Link de pagamento TESTE</span>';
            echo '<div class="fl-quality-checkout-url"><input readonly data-share-url value="'.finance_lab_e($qualityUrl).'"><button type="button" data-copy-share>Copiar link</button></div>';
            echo '<a class="fl-quality-checkout-btn" target="_blank" rel="noopener" href="'.finance_lab_e($qualityUrl).'">Abrir pagamento de R$ 1,00</a>';
            echo '</div>';
        }
        if($qualityAt!=='') echo '<small>Criada em '.finance_lab_e($qualityAt).' · valor de teste R$ 1,00.</small>';
    }
    echo '</div></details>';
    }

    if(adm_table_exists('billing_mp_orders')){
        $orderSt=adm_db()->prepare(
            "SELECT o.*,cl.name client_name,cl.company_name
             FROM billing_mp_orders o
             JOIN billing_clients cl ON cl.id=o.client_id
             WHERE o.environment=?
             ORDER BY o.id DESC
             LIMIT 8"
        );
        $orderSt->execute(array((string)$cfg['mode']));
        $rows=$orderSt->fetchAll()?:array();
        echo '<details class="fl-mp-history"><summary>Ultimas Orders Mercado Pago</summary><div>';
        if(!$rows){
            echo '<p>Nenhuma order criada ainda.</p>';
        }else{
            foreach($rows as $row){
                $client=trim((string)($row['company_name']??''));
                if($client==='') $client=trim((string)($row['client_name']??'Cliente'));
                $status=(string)($row['status']??'created');
                echo '<article class="status-'.finance_lab_e(preg_replace('/[^a-z_]/','',strtolower($status))).'">';
                echo '<span><strong>'.finance_lab_e($client).'</strong><small>'.finance_lab_e((string)$row['mp_order_id']).'</small></span>';
                echo '<b>'.finance_lab_money((float)($row['amount']??0)).'</b>';
                echo '<em>'.finance_lab_e(strtoupper($status)).'</em>';
                echo '<time>'.finance_lab_e(!empty($row['last_synced_at'])?date('d/m/Y H:i',strtotime((string)$row['last_synced_at'])):date('d/m/Y H:i',strtotime((string)$row['created_at']))).'</time>';
                if((string)($row['environment']??'')==='test'){
                    $ref='Mercado Pago Order '.(string)$row['mp_order_id'];
                    $p=adm_db()->prepare("SELECT id FROM billing_payments WHERE reference=? LIMIT 1");
                    $p->execute(array($ref));
                    if((int)($p->fetchColumn()?:0)>0){
                        echo '<form method="post" onsubmit="return confirm(\'Remover este pagamento TESTE e reabrir a cobranca?\');">';
                        echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'">';
                        echo '<input type="hidden" name="action" value="finance_lab_mp_test_rollback">';
                        echo '<input type="hidden" name="mp_order_id" value="'.finance_lab_e((string)$row['mp_order_id']).'">';
                        echo '<button type="submit">Remover pagamento TESTE</button>';
                        echo '</form>';
                    }
                }
                echo '</article>';
            }
        }
        echo '</div></details>';
    }
    echo '</section>';
}
