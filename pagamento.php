<?php

declare(strict_types=1);

/**
 * Public payment portal entrypoint.
 * Kept at the site root so hosting security rules do not block internal paths.
 *
 * Mercado Pago Webhook also enters through this root file when mp_webhook=1,
 * avoiding hosting/WAF conflicts seen on /admin/api paths.
 */

if ((string)($_GET['documento'] ?? '') === '1') {
    define('COTATIVA_SKIP_SESSION', true);
    require __DIR__ . '/admin/app/core.php';
    require_once __DIR__ . '/admin/app/finance_documents.php';

    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('X-Robots-Tag: noindex, nofollow, noarchive', true);
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

    $documentEscape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $token = trim((string)($_GET['t'] ?? ''));

    try {
        $document = finance_documents_public_load($token);
    } catch (Throwable $e) {
        adm_log('FINANCE_PUBLIC_DOCUMENT_LOAD_ERROR', array('error'=>$e->getMessage()));
        $document = null;
    }

    if (!$document) {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Documento indisponivel | Cotativa</title><body style="margin:0;background:#f4f7fa;font-family:Arial,sans-serif;color:#18324a"><main style="max-width:560px;margin:56px auto;padding:0 20px"><section style="background:#fff;border:1px solid #dce5ed;border-radius:18px;padding:28px;box-shadow:0 12px 36px rgba(19,47,73,.08)"><strong style="display:block;font-size:12px;letter-spacing:.08em;color:#63778b">COTATIVA</strong><h1 style="font-size:24px;margin:10px 0 8px">Documento indisponivel</h1><p style="line-height:1.55;color:#5d7082">Este link e invalido, expirou ou nao esta mais disponivel. Solicite um novo recibo a Cotativa.</p></section></main></body></html>';
        exit;
    }

    try {
        $path = finance_documents_safe_path($document);
    } catch (Throwable $e) {
        adm_log('FINANCE_PUBLIC_DOCUMENT_FILE_ERROR', array(
            'document_id'=>(int)($document['id'] ?? 0),
            'error'=>$e->getMessage()
        ));
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Documento indisponivel | Cotativa</title><body style="margin:0;background:#f4f7fa;font-family:Arial,sans-serif;color:#18324a"><main style="max-width:560px;margin:56px auto;padding:0 20px"><section style="background:#fff;border:1px solid #dce5ed;border-radius:18px;padding:28px;box-shadow:0 12px 36px rgba(19,47,73,.08)"><strong style="display:block;font-size:12px;letter-spacing:.08em;color:#63778b">COTATIVA</strong><h1 style="font-size:24px;margin:10px 0 8px">Documento indisponivel</h1><p style="line-height:1.55;color:#5d7082">O recibo foi localizado, mas o arquivo PDF nao esta disponivel neste momento. Entre em contato com a Cotativa para receber uma nova copia.</p></section></main></body></html>';
        exit;
    }

    $name = finance_documents_download_name($document);
    $view = !empty($_GET['view']);
    $download = !empty($_GET['download']);

    if ($view || $download) {
        header('Content-Type: application/pdf');
        header('Content-Length: '.(string)filesize($path));
        header('Accept-Ranges: bytes');
        $disposition = $download ? 'attachment' : 'inline';
        header("Content-Disposition: ".$disposition."; filename*=UTF-8''".rawurlencode($name));
        readfile($path);
        exit;
    }

    $type = (string)($document['document_type'] ?? '');
    $typeLabel = $type === 'receipt' ? 'Recibo de pagamento' : 'Documento financeiro';
    $number = trim((string)($document['document_number'] ?? ''));
    $title = trim((string)($document['title'] ?? ''));
    if ($title === '') $title = $typeLabel;
    $issued = !empty($document['created_at']) ? date('d/m/Y H:i', strtotime((string)$document['created_at'])) : '';
    $summary = finance_documents_public_summary($document);
    $documentMoney = static fn(float $value): string => 'R$ '.number_format($value,2,',','.');
    $clientDisplay = trim((string)($summary['company_name'] ?? ''));
    if ($clientDisplay === '') $clientDisplay = trim((string)($summary['client_name'] ?? ''));
    $personDisplay = trim((string)($summary['client_name'] ?? ''));
    if ($personDisplay === $clientDisplay) $personDisplay = '';
    $serviceDisplay = trim((string)($summary['service'] ?? ''));
    $serviceItems = is_array($summary['services'] ?? null) ? array_values(array_filter(array_map('trim',$summary['services']))) : array();
    $remaining = max(0.0,(float)($summary['remaining'] ?? 0));
    $statusClass = $remaining <= 0.001 ? 'settled' : (((float)($summary['total_paid'] ?? 0)) > 0.001 ? 'partial' : 'open');
    $base = '/pagamento.php?documento=1&t='.rawurlencode($token);
    $viewUrl = $base.'&view=1';
    $downloadUrl = $base.'&download=1';

    header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html>
    <html lang="pt-BR">
    <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="color-scheme" content="light">
    <title><?php echo $documentEscape($typeLabel); ?> | Cotativa</title>
    <style>
    *{box-sizing:border-box}body{margin:0;background:#f4f7fa;color:#18324a;font-family:Arial,Helvetica,sans-serif}.wrap{max-width:760px;margin:0 auto;padding:42px 18px}.card{background:#fff;border:1px solid #dce5ed;border-radius:20px;padding:28px;box-shadow:0 16px 44px rgba(19,47,73,.09)}.brand{font-size:12px;font-weight:800;letter-spacing:.1em;color:#60768b}.ok{display:inline-flex;margin-top:20px;padding:7px 10px;border-radius:999px;background:#edf8f2;color:#23734a;font-size:11px;font-weight:800}.card h1{margin:12px 0 8px;font-size:28px;line-height:1.15}.meta{margin:0;color:#6a7d90;line-height:1.5}.number{margin-top:18px;padding:14px 16px;border:1px solid #e1e8ef;border-radius:13px;background:#f9fbfd}.number span,.number strong{display:block}.number span,.section-label,.detail span,.money-card span{font-size:10px;font-weight:800;letter-spacing:.07em;color:#718397;text-transform:uppercase}.number strong{margin-top:4px;font-size:17px}.client-service{display:grid;grid-template-columns:.8fr 1.4fr;gap:12px;margin-top:14px}.info-box{padding:15px 16px;border:1px solid #e1e8ef;border-radius:13px;background:#fff}.info-box strong{display:block;margin-top:6px;font-size:15px;line-height:1.4}.info-box small{display:block;margin-top:4px;color:#718397}.service-list{margin:8px 0 0;padding-left:18px;color:#29445e;font-size:13px;line-height:1.55}.details{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-top:12px}.detail{padding:12px 13px;border-radius:12px;background:#f7f9fc;border:1px solid #e5ebf1}.detail strong{display:block;margin-top:5px;font-size:13px}.balance-title{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:20px}.balance-title h2{margin:0;font-size:17px}.status-pill{display:inline-flex;padding:7px 10px;border-radius:999px;font-size:11px;font-weight:800}.status-pill.partial{background:#fff4dd;color:#916200}.status-pill.settled{background:#e9f8ef;color:#1f7548}.status-pill.open{background:#eef2f7;color:#53667a}.money-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-top:10px}.money-card{padding:14px;border:1px solid #dfe7ee;border-radius:13px;background:#fff}.money-card strong{display:block;margin-top:6px;font-size:18px;line-height:1.2}.money-card.received{border-color:#cfe8d9;background:#f7fcf9}.money-card.remaining{border-color:#f0d9a7;background:#fffaf0}.money-card.remaining.zero{border-color:#cfe8d9;background:#f7fcf9}.explain{margin:12px 0 0;color:#65788b;font-size:12px;line-height:1.5}.actions{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:24px}.btn{display:flex;align-items:center;justify-content:center;min-height:48px;padding:11px 14px;border-radius:12px;text-decoration:none;font-weight:800;text-align:center}.primary{background:#183f70;color:#fff}.secondary{border:1px solid #cbd9e5;color:#183f70;background:#fff}.hint{margin:18px 0 0;padding-top:16px;border-top:1px solid #edf1f5;color:#708295;font-size:12px;line-height:1.5}@media(max-width:700px){.details,.money-grid{grid-template-columns:1fr 1fr}.client-service{grid-template-columns:1fr}}@media(max-width:520px){.wrap{padding:24px 14px}.card{padding:22px}.card h1{font-size:24px}.actions,.details,.money-grid{grid-template-columns:1fr}.balance-title{align-items:flex-start;flex-direction:column}}
    </style>
    </head>
    <body>
    <main class="wrap">
    <section class="card">
    <div class="brand">COTATIVA · DOCUMENTO SEGURO</div>
    <div class="ok">Documento localizado</div>
    <h1><?php echo $documentEscape($title); ?></h1>
    <p class="meta"><?php echo $documentEscape($typeLabel); ?><?php echo $issued!==''?' · emitido em '.$documentEscape($issued):''; ?></p>
    <?php if($number!==''): ?><div class="number"><span>NUMERO DO DOCUMENTO</span><strong><?php echo $documentEscape($number); ?></strong></div><?php endif; ?>

    <?php if($clientDisplay!=='' || $serviceDisplay!=='' || $serviceItems): ?>
    <div class="client-service">
      <?php if($clientDisplay!==''): ?>
      <div class="info-box">
        <span class="section-label">Cliente</span>
        <strong><?php echo $documentEscape($clientDisplay); ?></strong>
        <?php if($personDisplay!==''): ?><small><?php echo $documentEscape($personDisplay); ?></small><?php endif; ?>
      </div>
      <?php endif; ?>
      <?php if($serviceDisplay!=='' || $serviceItems): ?>
      <div class="info-box">
        <span class="section-label">Servicos referentes a cobranca</span>
        <?php if($serviceDisplay!==''): ?><strong><?php echo $documentEscape($serviceDisplay); ?></strong><?php endif; ?>
        <?php if(count($serviceItems)>1): ?><ul class="service-list"><?php foreach($serviceItems as $serviceItem): ?><li><?php echo $documentEscape($serviceItem); ?></li><?php endforeach; ?></ul><?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="details">
      <?php if(!empty($summary['competence'])): ?><div class="detail"><span>Competencia</span><strong><?php echo $documentEscape((string)$summary['competence']); ?></strong></div><?php endif; ?>
      <?php if(!empty($summary['due_date'])): ?><div class="detail"><span>Vencimento</span><strong><?php echo $documentEscape((string)$summary['due_date']); ?></strong></div><?php endif; ?>
      <?php if(!empty($summary['payment_date'])): ?><div class="detail"><span>Pagamento recebido em</span><strong><?php echo $documentEscape((string)$summary['payment_date']); ?></strong></div><?php endif; ?>
      <?php if(!empty($summary['payment_method'])): ?><div class="detail"><span>Forma de pagamento</span><strong><?php echo $documentEscape((string)$summary['payment_method']); ?></strong></div><?php endif; ?>
    </div>

    <?php if($type==='receipt'): ?>
    <div class="balance-title">
      <h2>Resumo financeiro da cobranca</h2>
      <span class="status-pill <?php echo $documentEscape($statusClass); ?>"><?php echo $documentEscape((string)($summary['status_label'] ?? '')); ?></span>
    </div>
    <div class="money-grid">
      <div class="money-card"><span>Valor da cobranca</span><strong><?php echo $documentEscape($documentMoney((float)($summary['charge_total'] ?? 0))); ?></strong></div>
      <div class="money-card received"><span>Este pagamento</span><strong><?php echo $documentEscape($documentMoney((float)($summary['payment_amount'] ?? 0))); ?></strong></div>
      <div class="money-card"><span>Total pago</span><strong><?php echo $documentEscape($documentMoney((float)($summary['total_paid'] ?? 0))); ?></strong></div>
      <div class="money-card remaining<?php echo $remaining<=0.001?' zero':''; ?>"><span>Saldo em aberto</span><strong><?php echo $documentEscape($documentMoney($remaining)); ?></strong></div>
    </div>
    <p class="explain"><?php echo $remaining>0.001
        ? 'Este recibo comprova o pagamento acima. Ainda existe saldo de '.$documentEscape($documentMoney($remaining)).' referente a esta cobranca.'
        : 'Este recibo comprova o pagamento acima. Neste momento, esta cobranca esta totalmente quitada.'; ?></p>
    <?php endif; ?>

    <div class="actions">
    <a class="btn primary" href="<?php echo $documentEscape($viewUrl); ?>" target="_blank" rel="noopener">Abrir PDF</a>
    <a class="btn secondary" href="<?php echo $documentEscape($downloadUrl); ?>">Baixar PDF</a>
    </div>
    <p class="hint">Se o navegador interno do WhatsApp nao exibir PDFs, use <strong>Baixar PDF</strong>. O link continua protegido e nao aparece em mecanismos de busca.</p>
    </section>
    </main>
    </body>
    </html><?php
    exit;
}

if ((string)($_GET['mp_relay'] ?? '') === '1') {
    define('COTATIVA_SKIP_SESSION', true);
    require __DIR__ . '/admin/app/core.php';
    require __DIR__ . '/admin/app/finance_mercado_pago.php';

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');

    try {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            echo json_encode(array('ok'=>false,'message'=>'Metodo nao permitido.'), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            exit;
        }

        $dataId=trim((string)($_POST['data_id']??''));
        $signatureB64=trim((string)($_POST['x_signature_b64']??''));
        $requestId=trim((string)($_POST['x_request_id']??''));
        $type=trim((string)($_POST['type']??'order'));
        $action=trim((string)($_POST['action']??''));
        $notificationId=trim((string)($_POST['notification_id']??''));
        $liveMode=((string)($_POST['live_mode']??'0'))==='1';

        $signature=base64_decode($signatureB64,true);
        if($dataId==='' || $requestId==='' || !is_string($signature) || $signature===''){
            throw new RuntimeException('Relay incompleto.');
        }

        $payload=array(
            'id'=>$notificationId,
            'type'=>$type!==''?$type:'order',
            'action'=>$action,
            'live_mode'=>$liveMode,
            'data'=>array('id'=>$dataId),
        );

        $result=finance_mp_webhook_handle(
            array('data.id'=>$dataId,'type'=>$type!==''?$type:'order'),
            array('x-signature'=>$signature,'x-request-id'=>$requestId),
            json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)
        );

        http_response_code(200);
        echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        $message=$e->getMessage();
        $invalidSignature=stripos($message,'assinatura')!==false;
        http_response_code($invalidSignature?401:500);
        adm_log('FINANCE_MP_RELAY_ERROR',array(
            'status'=>$invalidSignature?401:500,
            'error'=>$message
        ));
        echo json_encode(array(
            'ok'=>false,
            'message'=>$invalidSignature?'Relay nao autorizado.':'Falha ao processar relay.'
        ),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if ((string)($_GET['mp_webhook'] ?? '') === '1') {
    define('COTATIVA_SKIP_SESSION', true);
    require __DIR__ . '/admin/app/core.php';
    require __DIR__ . '/admin/app/finance_mercado_pago.php';

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');

    $headers = array();
    if (function_exists('getallheaders')) {
        $rawHeaders = getallheaders();
        if (is_array($rawHeaders)) {
            foreach ($rawHeaders as $key => $value) {
                $headers[strtolower((string)$key)] = (string)$value;
            }
        }
    }
    foreach ($_SERVER as $key => $value) {
        if (strpos((string)$key, 'HTTP_') !== 0) continue;
        $name = strtolower(str_replace('_', '-', substr((string)$key, 5)));
        if (!isset($headers[$name])) $headers[$name] = (string)$value;
    }

    $query = $_GET;
    $rawQuery = (string)($_SERVER['QUERY_STRING'] ?? '');
    if ($rawQuery !== '') {
        foreach (explode('&', $rawQuery) as $part) {
            if ($part === '') continue;
            $pair = explode('=', $part, 2);
            $key = urldecode((string)($pair[0] ?? ''));
            $value = urldecode((string)($pair[1] ?? ''));
            if ($key === 'data.id') $query['data.id'] = $value;
        }
    }
    if (!isset($query['data.id']) && isset($query['data_id'])) {
        $query['data.id'] = (string)$query['data_id'];
    }

    try {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            echo json_encode(array('ok'=>false,'message'=>'Metodo nao permitido.'), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            exit;
        }

        $rawBody = (string)file_get_contents('php://input');
        $result = finance_mp_webhook_handle($query, $headers, $rawBody);

        http_response_code(200);
        echo json_encode($result, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        $message = $e->getMessage();
        $invalidSignature = stripos($message, 'assinatura') !== false;
        http_response_code($invalidSignature ? 401 : 500);
        adm_log('FINANCE_MP_WEBHOOK_ERROR', array(
            'status'=>$invalidSignature ? 401 : 500,
            'error'=>$message,
            'entrypoint'=>'root_pagamento'
        ));
        echo json_encode(array(
            'ok'=>false,
            'message'=>$invalidSignature ? 'Webhook nao autorizado.' : 'Falha ao processar notificacao.'
        ), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }
    exit;
}

require __DIR__ . '/app/pagamento.php';
