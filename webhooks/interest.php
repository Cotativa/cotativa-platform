<?php

declare(strict_types=1);

/**
 * First-party, anonymous interest telemetry. No mail, no leads, no IPs,
 * no fingerprint, no full URLs, no user identifiers, no cookies in DB.
 * Receives only a strict allowlist of CTA/page-interest event fields.
 */
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){http_response_code(405);exit;}
if(($_SERVER['HTTP_SEC_GPC']??'')==='1'||($_SERVER['HTTP_DNT']??'')==='1'){
    http_response_code(204);exit;
}
$secSite=strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE']??''));
if($secSite!==''&&!in_array($secSite,['same-origin','same-site','none'],true)){
    http_response_code(403);exit;
}
$origin=trim((string)($_SERVER['HTTP_ORIGIN']??''));
if($origin!==''){
    $originHost=strtolower((string)(parse_url($origin,PHP_URL_HOST)?:''));
    $host=strtolower((string)($_SERVER['HTTP_HOST']??''));
    $host=preg_replace('/:\\d+$/','',$host)??$host;
    if($originHost===''||$originHost!==$host){http_response_code(403);exit;}
}
$type=strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''))[0]));
if(!in_array($type,['text/plain','application/json'],true)){http_response_code(415);exit;}
$length=(int)($_SERVER['CONTENT_LENGTH']??0);
if($length>3500){http_response_code(413);exit;}
$body=file_get_contents('php://input',false,null,0,3501);
if(!is_string($body)||strlen($body)>3500){http_response_code(413);exit;}
$data=json_decode($body,true);
if(!is_array($data)){http_response_code(400);exit;}

require_once dirname(__DIR__).'/app/interest_analytics.php';
$event=cot_interest_normalize($data);
if($event===null){http_response_code(400);exit;}

// Match the existing site's session name, but never persist its ID in telemetry.
if(session_status()!==PHP_SESSION_ACTIVE){
    $sessionDir=dirname(__DIR__).'/storage/sessions';
    if(is_dir($sessionDir)&&is_writable($sessionDir))session_save_path($sessionDir);
    session_name('cotativa_session');
    session_start(['cookie_httponly'=>true,'cookie_samesite'=>'Lax',
        'cookie_secure'=>(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'),
        'use_strict_mode'=>true]);
}
$now=time();
$limits=(array)($_SESSION['cot_interest_rate']??[]);
if((int)($limits['from']??0)<$now-3600){
    $limits=['from'=>$now,'count'=>0,'last_key'=>'','last_at'=>0];
}
if((int)($limits['count']??0)>=100){session_write_close();http_response_code(429);exit;}
$key=hash('sha256',$event['event_type'].'|'.$event['page_path'].'|'.$event['click_label']);
if((string)($limits['last_key']??'')===$key && (int)($limits['last_at']??0)>$now-2){
    session_write_close();http_response_code(204);exit;
}
$limits['count']=(int)($limits['count']??0)+1;
$limits['last_key']=$key;$limits['last_at']=$now;
$_SESSION['cot_interest_rate']=$limits;
session_write_close();

require_once dirname(__DIR__).'/app/runtime.php';
// Server-side switch also applies to already-loaded browser tabs.
if(!(bool)runtime_setting('cot_interest_tracking_enabled',true)){
    http_response_code(204);exit;
}
try{
    $db=runtime_db();
    if($db instanceof PDO){
        cot_interest_insert($db,$event);
    }
}catch(Throwable $e){
    error_log('Cotativa interest insertion unavailable ['.$e->getCode().']');
}
http_response_code(204);
exit;
