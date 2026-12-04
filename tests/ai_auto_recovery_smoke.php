<?php

declare(strict_types=1);

// Isolated smoke test. No provider calls, no production DB or credentials.
require dirname(__DIR__).'/admin/app/ai_router.php';

function verify(bool $ok,string $message): void
{
    if(!$ok)throw new RuntimeException($message);
}

$busy="Gemini respondeu com erro: gemini-3.1-flash-lite is currently experiencing high demand, spikes in demand are usually temporary. Please try again later.";
$diagnosis=adm_ai_recovery_diagnose($busy,'radar_generate_article');
verify($diagnosis['key']==='gemini_overloaded'&&$diagnosis['action']==='retry','Gemini overload must be retryable in Radar.');
verify(adm_ai_recovery_diagnose($busy,'social_publish')['action']==='review','Only allowlisted Radar jobs may self-heal.');
verify(adm_ai_recovery_diagnose('Gemini quota exceeded 429','radar_generate_article')['action']==='review','Quota must not be bypassed.');
verify(adm_ai_recovery_diagnose('API key not valid','radar_generate_article')['action']==='review','Credentials require manual review.');
verify(adm_ai_recovery_diagnose('Semantic Quality Gate reprovou','radar_generate_article')['action']==='review','Quality Gate must never auto-release.');
verify(adm_ai_router_should_fallback(['code'=>503,'message'=>$busy]),'A transient Gemini 503 should allow a configured model fallback.');
verify(adm_ai_router_classify_failure(['code'=>503,'message'=>$busy])==='degraded','503 is degraded provider, not a daily quota.');

foreach([1=>300,2=>600,3=>1200,4=>1800] as $attempt=>$minimum){
    $seconds=adm_ai_recovery_retry_seconds($attempt);
    verify($seconds>=$minimum && $seconds<=$minimum+45,'Backoff outside bounded window for attempt '.$attempt);
}
verify(adm_ai_recovery_retry_seconds(100)<=1800,'Backoff must be capped.');

// Pure fake of a recently failed Radar job to verify single safe requeue.
$GLOBALS['ai_recovery_queries']=[];
function adm_setting(string $key,mixed $default=null): mixed{return $default;}
function adm_log(string $type,array $data=[]): void {}
class RecoveryFakeQuery {
    public function __construct(public string $sql){}
    public function fetchColumn(): int{return 0;}
    public function fetch(): array {
        return ['id'=>6048,'attempts'=>2,'last_error'=>"Gemini respondeu com erro: gemini-3.1-flash-lite is currently experiencing high demand."];
    }
    public function execute(array $args=[]): bool {
        $GLOBALS['ai_recovery_queries'][]=[$this->sql,$args];
        return true;
    }
    public function rowCount(): int{return 1;}
}
class RecoveryFakeDatabase {
    public function query(string $sql): RecoveryFakeQuery {return new RecoveryFakeQuery($sql);}
    public function prepare(string $sql): RecoveryFakeQuery {return new RecoveryFakeQuery($sql);}
}
function adm_db(): RecoveryFakeDatabase{return new RecoveryFakeDatabase();}
$r=adm_ai_recovery_rescue_radar_jobs();
verify((int)($r['job_id']??0)===6048 && (int)($r['resumed']??0)===1,'Previously failed Radar job must be rescued.');
verify(count($GLOBALS['ai_recovery_queries'])===1,'Only one SQL recovery update allowed.');
$sql=$GLOBALS['ai_recovery_queries'][0][0];
verify(str_contains($sql,"type='radar_generate_article'")&&str_contains($sql,"status='failed'")&&str_contains($sql,"attempts<4"),'Rescue must not touch unrelated jobs or unbounded attempts.');
echo "AI_AUTO_RECOVERY_SMOKE_OK\n";
