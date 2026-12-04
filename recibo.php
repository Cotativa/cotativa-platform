<?php

declare(strict_types=1);

define('COTATIVA_SKIP_SESSION',true);
require __DIR__ . '/admin/app/core.php';
require_once __DIR__ . '/admin/app/finance_documents.php';

header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow, noarchive',true);
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

function cotativa_document_e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$token=trim((string)($_GET['t'] ?? ''));

try{
    $document=finance_documents_public_load($token);
}catch(Throwable $e){
    adm_log('FINANCE_PUBLIC_DOCUMENT_LOAD_ERROR',array('error'=>$e->getMessage()));
    $document=null;
}

if(!$document){
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Documento indisponivel | Cotativa</title><body style="margin:0;background:#f4f7fa;font-family:Arial,sans-serif;color:#18324a"><main style="max-width:560px;margin:56px auto;padding:0 20px"><section style="background:#fff;border:1px solid #dce5ed;border-radius:18px;padding:28px;box-shadow:0 12px 36px rgba(19,47,73,.08)"><strong style="display:block;font-size:12px;letter-spacing:.08em;color:#63778b">COTATIVA</strong><h1 style="font-size:24px;margin:10px 0 8px">Documento indisponivel</h1><p style="line-height:1.55;color:#5d7082">Este link e invalido, expirou ou nao esta mais disponivel. Solicite um novo recibo a Cotativa.</p></section></main></body></html>';
    exit;
}

try{
    $path=finance_documents_safe_path($document);
}catch(Throwable $e){
    adm_log('FINANCE_PUBLIC_DOCUMENT_FILE_ERROR',array(
        'document_id'=>(int)($document['id'] ?? 0),
        'error'=>$e->getMessage()
    ));
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Documento indisponivel | Cotativa</title><body style="margin:0;background:#f4f7fa;font-family:Arial,sans-serif;color:#18324a"><main style="max-width:560px;margin:56px auto;padding:0 20px"><section style="background:#fff;border:1px solid #dce5ed;border-radius:18px;padding:28px;box-shadow:0 12px 36px rgba(19,47,73,.08)"><strong style="display:block;font-size:12px;letter-spacing:.08em;color:#63778b">COTATIVA</strong><h1 style="font-size:24px;margin:10px 0 8px">Documento indisponivel</h1><p style="line-height:1.55;color:#5d7082">O recibo foi localizado, mas o arquivo PDF nao esta disponivel neste momento. Entre em contato com a Cotativa para receber uma nova copia.</p></section></main></body></html>';
    exit;
}

$name=finance_documents_download_name($document);
$view=!empty($_GET['view']);
$download=!empty($_GET['download']);

if($view || $download){
    header('Content-Type: application/pdf');
    header('Content-Length: '.(string)filesize($path));
    header('Accept-Ranges: bytes');
    $disposition=$download?'attachment':'inline';
    header("Content-Disposition: ".$disposition."; filename*=UTF-8''".rawurlencode($name));
    readfile($path);
    exit;
}

$type=(string)($document['document_type'] ?? '');
$typeLabel=$type==='receipt'?'Recibo de pagamento':'Documento financeiro';
$number=trim((string)($document['document_number'] ?? ''));
$title=trim((string)($document['title'] ?? ''));
if($title==='') $title=$typeLabel;
$issued=!empty($document['created_at'])?date('d/m/Y H:i',strtotime((string)$document['created_at'])):'';
$base='?t='.rawurlencode($token);
$viewUrl=$base.'&view=1';
$downloadUrl=$base.'&download=1';

header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light">
<title><?php echo cotativa_document_e($typeLabel); ?> | Cotativa</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f4f7fa;color:#18324a;font-family:Arial,Helvetica,sans-serif}.wrap{max-width:620px;margin:0 auto;padding:42px 18px}.card{background:#fff;border:1px solid #dce5ed;border-radius:20px;padding:28px;box-shadow:0 16px 44px rgba(19,47,73,.09)}.brand{font-size:12px;font-weight:800;letter-spacing:.1em;color:#60768b}.ok{display:inline-flex;margin-top:20px;padding:7px 10px;border-radius:999px;background:#edf8f2;color:#23734a;font-size:11px;font-weight:800}.card h1{margin:12px 0 8px;font-size:28px;line-height:1.15}.meta{margin:0;color:#6a7d90;line-height:1.5}.number{margin-top:18px;padding:14px 16px;border:1px solid #e1e8ef;border-radius:13px;background:#f9fbfd}.number span,.number strong{display:block}.number span{font-size:10px;font-weight:800;letter-spacing:.07em;color:#718397}.number strong{margin-top:4px;font-size:17px}.actions{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:24px}.btn{display:flex;align-items:center;justify-content:center;min-height:48px;padding:11px 14px;border-radius:12px;text-decoration:none;font-weight:800;text-align:center}.primary{background:#183f70;color:#fff}.secondary{border:1px solid #cbd9e5;color:#183f70;background:#fff}.hint{margin:18px 0 0;padding-top:16px;border-top:1px solid #edf1f5;color:#708295;font-size:12px;line-height:1.5}@media(max-width:520px){.wrap{padding:24px 14px}.card{padding:22px}.card h1{font-size:24px}.actions{grid-template-columns:1fr}}</style>
</head>
<body>
<main class="wrap">
<section class="card">
<div class="brand">COTATIVA · DOCUMENTO SEGURO</div>
<div class="ok">Documento localizado</div>
<h1><?php echo cotativa_document_e($title); ?></h1>
<p class="meta"><?php echo cotativa_document_e($typeLabel); ?><?php echo $issued!==''?' · emitido em '.cotativa_document_e($issued):''; ?></p>
<?php if($number!==''): ?><div class="number"><span>NUMERO DO DOCUMENTO</span><strong><?php echo cotativa_document_e($number); ?></strong></div><?php endif; ?>
<div class="actions">
<a class="btn primary" href="<?php echo cotativa_document_e($viewUrl); ?>" target="_blank" rel="noopener">Abrir PDF</a>
<a class="btn secondary" href="<?php echo cotativa_document_e($downloadUrl); ?>">Baixar PDF</a>
</div>
<p class="hint">Se o navegador interno do WhatsApp nao exibir PDFs, use <strong>Baixar PDF</strong>. O link continua protegido e nao aparece em mecanismos de busca.</p>
</section>
</main>
</body>
</html>
