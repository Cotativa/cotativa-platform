<?php

declare(strict_types=1);

require __DIR__ . '/app/core.php';

if(!adm_installed()){
    http_response_code(404);
    exit;
}

adm_require_auth();
require_once __DIR__ . '/app/finance_documents.php';

$documentId=(int)($_GET['id'] ?? 0);
$document=finance_documents_find($documentId);
if(!$document || (string)($document['status'] ?? 'active')!=='active'){
    http_response_code(404);
    exit('Documento nao encontrado.');
}

try{
    $path=finance_documents_safe_path($document);
}catch(Throwable $e){
    http_response_code(404);
    exit('Arquivo de documento indisponivel.');
}

$download=(string)($_GET['download'] ?? '')==='1';
$name=finance_documents_download_name($document);

header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Content-Type: application/pdf');
header('Content-Length: '.(string)filesize($path));
header("Content-Disposition: ".($download?'attachment':'inline')."; filename*=UTF-8''".rawurlencode($name));

readfile($path);
exit;
