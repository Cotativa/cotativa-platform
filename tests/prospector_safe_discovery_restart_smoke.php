<?php
declare(strict_types=1);

/** Offline safety smoke: no network, SMTP, IMAP, or real database. */
$GLOBALS['test_discovery_settings']=[
    'prospector_safe_reset_completed_at'=>'',
    'prospector_autopilot_campaign'=>'professional_opportunity_v1',
    'prospector_autopilot_enabled'=>false,
    'prospector_email_safety_paused'=>true,
];
$GLOBALS['test_discovery_role']='administrator';
$GLOBALS['test_discovery_calls']=[];
$GLOBALS['test_discovery_audits']=[];
$GLOBALS['test_discovery_force_count']=0;

function adm_user():array{return ['role'=>$GLOBALS['test_discovery_role'],'id'=>8];}
function adm_setting(string $key,mixed $default=null):mixed{return $GLOBALS['test_discovery_settings'][$key]??$default;}
function adm_set_setting(string $key,mixed $val,string $type=''):void{
    $GLOBALS['test_discovery_settings'][$key]=$val;
}
function adm_prospector_active_campaign():string {
    return (string)adm_setting('prospector_autopilot_campaign','professional_opportunity_v1');
}
function adm_now():string{return date('Y-m-d H:i:s');} // Dynamic time: 15-minute throttle must remain testable.
function adm_audit(string $event,string $kind,string $ref,array $detail=[]):void{
    $GLOBALS['test_discovery_audits'][]=compact('event','kind','ref','detail');
}
function adm_log(string $message,array $detail=[]):void{
    $GLOBALS['test_discovery_logs'][]=compact('message','detail');
}
function adm_prospector_autopilot_search_cycle(bool $force=false):array {
    $GLOBALS['test_discovery_calls'][]=$force;
    return ['ran'=>true,'results'=>14,'saved'=>4,'discarded_without_email'=>7,'queued'=>0];
}
class RestartDbResult {
    public function __construct(private mixed $value){}
    public function fetchColumn():mixed{return $this->value;}
}
class RestartDb {
    public function quote(string $s):string{return "'".str_replace("'","''",$s)."'";}
    public function query(string $query):RestartDbResult {
        if(str_contains($query,'GET_LOCK'))return new RestartDbResult(1);
        if(str_contains($query,'RELEASE_LOCK'))return new RestartDbResult(1);
        throw new RuntimeException('Unexpected DB query: '.$query);
    }
}
function adm_db():RestartDb {static $db;return $db??=new RestartDb();}
function restart_assert(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
require dirname(__DIR__).'/admin/app/prospector_safe_restart.php';

try{adm_prospector_safe_discovery_restart();throw new RuntimeException('Unsafe restart allowed');}
catch(RuntimeException $e){restart_assert(str_contains($e->getMessage(),'encerre a fila antiga'),'Reset prerequisite');}
restart_assert(adm_setting('prospector_autopilot_enabled')===false,'Reset failure must leave disabled');
$GLOBALS['test_discovery_role']='viewer';
try{adm_prospector_safe_discovery_restart();throw new RuntimeException('Unauthorized restart');}
catch(RuntimeException $e){restart_assert(str_contains($e->getMessage(),'administradores'),'Admin permission required');}
$GLOBALS['test_discovery_role']='administrator';
$GLOBALS['test_discovery_settings']['prospector_safe_reset_completed_at']='2026-12-03 20:45:00';
$GLOBALS['test_discovery_settings']['prospector_autopilot_campaign']='professional_opportunity_v3_202612';
$ok=adm_prospector_safe_discovery_restart();
restart_assert($ok['enabled'] && $ok['search_ran'],'Discovery enabled');
restart_assert($ok['results']===14 && $ok['saved']===4,'Real search metrics returned');
restart_assert($ok['smtp_paused']===true && adm_setting('prospector_email_safety_paused')===true,'SMTP stays paused');
restart_assert(adm_setting('prospector_autopilot_enabled')===true,'Autopilot discovery enabled');
restart_assert($GLOBALS['test_discovery_calls']===[true],'Single forced search only');
restart_assert(count($GLOBALS['test_discovery_audits'])===1,'Audit written');
try{adm_prospector_safe_discovery_restart();throw new RuntimeException('Rate limit bypass');}
catch(RuntimeException $e){restart_assert(str_contains($e->getMessage(),'15 minutos'),'Manual throttle');}
restart_assert(count($GLOBALS['test_discovery_calls'])===1,'Throttle prevents extra search');
$source=file_get_contents(dirname(__DIR__).'/admin/app/prospector_safe_restart.php')?:'';
restart_assert(!str_contains($source,'adm_prospector_autopilot_dispatch_emails'),'Restart never dispatches SMTP');
restart_assert(!str_contains($source,'prospector_outreach_queue'),'Restart never changes old queue');
restart_assert(str_contains(file_get_contents(dirname(__DIR__).'/admin/app/prospector_modules.php')?:'',
    'prospector_safe_discovery_restart'),'UI action exists');
echo "PROSPECTOR_SAFE_DISCOVERY_RESTART_OK\n";
