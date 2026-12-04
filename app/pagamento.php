<?php

define('COTATIVA_SKIP_SESSION', true);
require dirname(__DIR__) . '/admin/app/core.php';
require dirname(__DIR__) . '/admin/app/payment_portal.php';
require_once dirname(__DIR__) . '/admin/app/finance_mercado_pago.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: DENY");
header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");

$token = trim((string)($_GET['t'] ?? $_POST['t'] ?? ''));
$message = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'select_method') {
            payment_portal_select_method($token,(int)($_POST['payment_method_id'] ?? 0));
            header('Location: /pagamento.php?t=' . rawurlencode($token) . '&selected=1');
            exit;
        }
        if ($action === 'submit_proof') {
            payment_portal_submit_proof($token,$_POST,$_FILES['proof'] ?? null);
            header('Location: /pagamento.php?t=' . rawurlencode($token) . '&proof_sent=1');
            exit;
        }
        if ($action === 'mercado_pago_checkout') {
            $portal=payment_portal_load($token);
            if(!$portal) throw new RuntimeException('Este link de cobrança é inválido ou expirou.');
            $checkout=finance_mp_create_checkout($portal,$token,(int)($_POST['charge_id']??0));
            $orderId=trim((string)($checkout['order_id']??''));
            if($orderId==='') throw new RuntimeException('Mercado Pago nao retornou a Order do checkout.');
            // Primeiro volta para uma navegacao GET interna. Isso evita que navegadores
            // apliquem a politica form-action ao redirecionamento externo do POST.
            header('Location: /pagamento.php?t='.rawurlencode($token).'&mp_checkout='.rawurlencode($orderId), true, 303);
            exit;
        }
        throw new RuntimeException('Ação inválida.');
    } catch (Throwable $e) {
        $message = $e->getMessage();
    }
}

if ((string)($_GET['proof_sent'] ?? '') === '1') {
    $message = 'Comprovante enviado com sucesso. A Cotativa fará a conferência antes da baixa.';
}
$mpReturn=(string)($_GET['mp']??'');
if($mpReturn==='pending'){
    $message='Pagamento pendente no Mercado Pago. O Financeiro será atualizado automaticamente quando houver confirmação.';
}elseif($mpReturn==='failure'){
    $message='O pagamento não foi concluído no Mercado Pago. Você pode tentar novamente.';
}

$portal = payment_portal_load($token);
if (!$portal) {
    http_response_code(404);
}

if($portal && $mpReturn==='success'){
    try{
        $sync=finance_mp_sync_latest_for_portal($portal);
        $order=is_array($sync['order']??null)?$sync['order']:array();
        $status=(string)($order['status']??'');
        $detail=(string)($order['status_detail']??'');
        if($status==='processed' && $detail==='accredited'){
            $message='Pagamento confirmado pelo Mercado Pago. A baixa foi registrada automaticamente.';
        }else{
            $message='Pagamento recebido pelo Mercado Pago e em validação. A Cotativa atualizará a cobrança assim que houver confirmação.';
        }
        // Recarrega os saldos locais depois da conciliacao autoritativa via API.
        $portal=payment_portal_load($token);
    }catch(Throwable $e){
        adm_log('FINANCE_MP_RETURN_SYNC_ERROR',array('error'=>$e->getMessage()));
        $message='Pagamento enviado ao Mercado Pago. A confirmacao sera atualizada automaticamente.';
    }
}

$mpCheckoutOrder=trim((string)($_GET['mp_checkout']??''));
$mpLaunchUrl='';
if($portal && $mpCheckoutOrder!==''){
    $checkoutUrl=finance_mp_checkout_url_for_portal($portal,$mpCheckoutOrder);
    if($checkoutUrl===''){
        $message='Nao foi possivel localizar o checkout do Mercado Pago para esta cobranca.';
    }else{
        $mpLaunchUrl=$checkoutUrl;
        $message='Checkout do Mercado Pago pronto. Abra o ambiente seguro para continuar o teste.';
        adm_log('FINANCE_MP_CHECKOUT_READY',array(
            'mp_order_id'=>$mpCheckoutOrder,
            'share_id'=>(int)($portal['share']['id']??0)
        ));
    }
}

?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive">
<title><?php echo $portal ? 'Cobrança segura | Cotativa' : 'Link indisponível | Cotativa'; ?></title>
<link rel="stylesheet" href="/admin/assets/payment-portal.css?v=<?php echo rawurlencode(COTATIVA_ADMIN_VERSION); ?>">
</head>
<body class="payment-portal-body">
<?php
if ($portal) {
    payment_portal_render($portal,$token,$message,$mpLaunchUrl);
} else {
    echo '<main class="pp-shell"><header class="pp-header"><div><span class="pp-brand">COTATIVA</span><small>TECNOLOGIA PARA NEGOCIOS</small></div></header><section class="pp-card pp-not-found"><span class="pp-eyebrow">LINK INDISPONIVEL</span><h1>Esta cobranca nao esta mais disponivel.</h1><p>O link pode ter expirado ou sido substituido. Solicite um novo link diretamente a Cotativa.</p></section></main>';
}
?>
<script src="/admin/assets/payment-portal.js?v=<?php echo rawurlencode(COTATIVA_ADMIN_VERSION); ?>" defer></script>
</body>
</html>
