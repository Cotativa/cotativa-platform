<?php
declare(strict_types=1);

/** CI-only integration of the same optional outbound probe used on hosting. */
if(getenv('COTATIVA_LIVE_ZIP_QA')!=='1')exit(2);
$sha=(string)($argv[1]??'');
if(!preg_match('/\A[a-f0-9]{40}\z/D',$sha))exit(2);
$head=trim((string)shell_exec('git rev-parse HEAD 2>/dev/null'));
if(!hash_equals($head,$sha))exit(2);
require dirname(__DIR__).'/scripts/hostgator_readiness.php';
$result=cotativa_qa_host_public_network($sha);
if(($result['status']??null)!=='ok'
    || ($result['download_count']??0)!==1
    || ($result['files_checked']??0)!==2){
    fwrite(STDERR,"HOSTGATOR_NETWORK_LIVE_QA_FAILED\n");
    exit(1);
}
echo "HOSTGATOR_NETWORK_LIVE_QA_OK files=2 downloads=1\n";
