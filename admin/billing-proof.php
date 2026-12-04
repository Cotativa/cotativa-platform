<?php

require __DIR__ . '/app/core.php';

if (!adm_installed()) {
    http_response_code(404);
    exit;
}

adm_require_auth();

$proofId = (int)($_GET['id'] ?? 0);
if ($proofId <= 0 || !adm_table_exists('billing_proofs')) {
    http_response_code(404);
    exit('Comprovante nao encontrado.');
}

$st = adm_db()->prepare(
    "SELECT id,original_name,storage_path,mime_type,file_size
     FROM billing_proofs
     WHERE id=?
     LIMIT 1"
);
$st->execute(array($proofId));
$proof = $st->fetch();

if (!$proof) {
    http_response_code(404);
    exit('Comprovante nao encontrado.');
}

$relative = ltrim((string)$proof['storage_path'],'/');
if (strpos($relative,'storage/billing/proofs/') !== 0 || strpos($relative,'..') !== false) {
    http_response_code(403);
    exit('Caminho de comprovante invalido.');
}

$path = COTATIVA_ROOT . '/' . $relative;
if (!is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit('Arquivo de comprovante indisponivel.');
}

$mime = (string)($proof['mime_type'] ?? 'application/octet-stream');
$allowed = array('application/pdf','image/jpeg','image/png');
if (!in_array($mime,$allowed,true)) {
    $mime = 'application/octet-stream';
}

$name = trim((string)($proof['original_name'] ?? 'comprovante'));
$name = str_replace(array("\r","\n",'"'),'',$name);
if ($name === '') $name = 'comprovante';

header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($path));
header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($name));

readfile($path);
exit;
