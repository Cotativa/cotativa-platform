<?php
declare(strict_types=1);
require __DIR__.'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require __DIR__.'/app/pavibem_diarias.php';
require __DIR__.'/app/pavibem_imports.php';
try{
    pav_access();
    $id=(int)($_GET['id']??0);
    $import=pav_import($id);
    $path=pav_import_path($import);
    $type=(string)$import['mime_type'];
    if(!in_array($type,['image/jpeg','image/png','application/pdf'],true))throw new RuntimeException('Tipo de arquivo inválido.');
    header('Content-Type: '.$type);
    header('Content-Disposition: inline; filename="ficha-pavibem-'.$id.'.'.($type==='application/pdf'?'pdf':($type==='image/png'?'png':'jpg')).'"');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: private, no-store, max-age=0');
    header('Content-Length: '.filesize($path));
    readfile($path);
}catch(Throwable $e){
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Ficha não disponível.';
}
