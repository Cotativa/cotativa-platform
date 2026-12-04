<?php

declare(strict_types=1);

require __DIR__.'/app/core.php';
if(!adm_installed()){http_response_code(404);exit;}
require __DIR__.'/app/migrations.php';
adm_run_migrations();
require __DIR__.'/app/search_console.php';
require __DIR__.'/app/social_media.php';
require __DIR__.'/app/social_media_library.php';

$assetId=(int)($_GET['id']??0);
$exp=(int)($_GET['exp']??0);
$sig=strtolower(trim((string)($_GET['sig']??'')));
if(!adm_social_media_verify_signature($assetId,$exp,$sig)){
    http_response_code(403);exit('Forbidden');
}

try{
    $asset=adm_social_media_asset($assetId);
    if(!$asset) throw new RuntimeException('Not found');
    $file=adm_social_media_ensure_local($assetId);
    $size=filesize($file);
    if($size===false||$size<=0) throw new RuntimeException('Empty');
    $mime=trim((string)($asset['mime_type']??'application/octet-stream'))?:'application/octet-stream';

    header('Content-Type: '.$mime);
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=900');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="'.str_replace(['"',"\r","\n"],'',basename((string)$asset['original_name'])).'"');

    $start=0;$end=$size-1;$status=200;
    $range=(string)($_SERVER['HTTP_RANGE']??'');
    if($range!==''&&preg_match('/bytes=(\d*)-(\d*)/',$range,$m)){
        if($m[1]===''&&$m[2]!==''){
            $suffix=(int)$m[2];
            $start=max(0,$size-$suffix);
        }else{
            $start=(int)$m[1];
            if($m[2]!=='')$end=min($end,(int)$m[2]);
        }
        if($start>$end||$start>=$size){header('Content-Range: bytes */'.$size);http_response_code(416);exit;}
        $status=206;
    }

    $length=$end-$start+1;
    http_response_code($status);
    if($status===206) header('Content-Range: bytes '.$start.'-'.$end.'/'.$size);
    header('Content-Length: '.$length);

    $fh=fopen($file,'rb');
    if(!$fh) throw new RuntimeException('Open failed');
    if($start>0) fseek($fh,$start);
    $remaining=$length;
    while($remaining>0&&!feof($fh)){
        $chunk=fread($fh,min(1024*1024,$remaining));
        if($chunk===false||$chunk==='') break;
        echo $chunk;
        $remaining-=strlen($chunk);
        if(function_exists('fastcgi_finish_request')){ /* do not call; streaming must continue */ }
        flush();
    }
    fclose($fh);
}catch(Throwable $e){
    if(!headers_sent()) http_response_code(404);
    adm_log('SOCIAL_MEDIA_PUBLIC_FILE_ERROR',['asset_id'=>$assetId,'error'=>$e->getMessage()]);
}
