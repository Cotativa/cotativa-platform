<?php
declare(strict_types=1);
define('COTATIVA_SKIP_SESSION',true);
require dirname(__DIR__).'/admin/app/core.php';
require dirname(__DIR__).'/admin/app/site_intelligence.php';
function audit_expect(bool $condition,string $message):void{
    if(!$condition)throw new RuntimeException('HARDENING_REGRESSION '.$message);
}
if(adm_secret_key()===''){
    $blocked=false;
    try{adm_encrypt('should-not-encrypt');}
    catch(RuntimeException $e){$blocked=str_contains($e->getMessage(),'Chave de criptografia');}
    audit_expect($blocked,'missing app key did not fail closed');
    $blocked=false;
    try{adm_decrypt(base64_encode(str_repeat('x',42)));}
    catch(RuntimeException $e){$blocked=true;}
    audit_expect($blocked,'missing app key did not block decryption');
}
foreach(['http://127.0.0.1/','http://192.168.0.20/',
    'http://8.8.8.8:8080/path','https://8.8.8.8:3306/'] as $url){
    $blocked=false;
    try{adm_site_intelligence_normalize_url($url);}
    catch(RuntimeException){$blocked=true;}
    audit_expect($blocked,'unsafe URL was accepted: '.$url);
}
$safe=adm_site_intelligence_normalize_url('https://8.8.8.8/');
audit_expect($safe['host']==='8.8.8.8','public DNS target rejected');
$local=(string)file_get_contents(dirname(__DIR__).'/admin/app/site_intelligence_local.php');
audit_expect(str_contains($local,'CURLOPT_RESOLVE') &&
    str_contains($local,'adm_site_intelligence_public_dns_ips($host)') &&
    str_contains($local,'CURLOPT_FOLLOWLOCATION=>false'),
    'crawler must pin verified DNS and reject implicit redirects');
$deploy=(string)file_get_contents(dirname(__DIR__).'/admin/app/deploy_center.php');
foreach(['functional_homologation','critical_modules','schema_version',
    'worker_central_last_success','module_files_present'] as $required){
    audit_expect(str_contains($deploy,$required),'missing readonly healthcheck: '.$required);
}
echo "COTATIVA_SECURITY_HARDENING_OK encryption=fail_closed ssrf=port_private_ip_blocked dns=pinned health=readonly\n";
