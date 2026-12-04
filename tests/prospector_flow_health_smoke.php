<?php

declare(strict_types=1);

/** Offline read-only diagnostic: fake DB, no network, validation credits or SMTP. */
function health_assert(bool $test,string $message): void
{
    if(!$test)throw new RuntimeException('PROSPECTOR_FLOW_HEALTH: '.$message);
}
function adm_setting(string $key,mixed $default=null): mixed {
    $set=[
      'prospector_autopilot_enabled'=>true,
      'prospector_screening_enabled'=>true,
      'prospector_diagnosis_enabled'=>true,
      'prospector_pipeline_outreach_enabled'=>false,
      'prospector_autopilot_search_interval_minutes'=>45,
      'prospector_autopilot_last_cycle_at'=>date('Y-m-d H:i:s'),
      'prospector_autopilot_last_search_at'=>date('Y-m-d H:i:s'),
      'worker_lane_central_last_success_at'=>date('Y-m-d H:i:s')
    ];
    return $set[$key]??$default;
}
function adm_table_exists(string $table): bool {return true;}
function adm_prospector_active_campaign(): string {return 'professional_opportunity_v3_202612';}
function adm_log(string $event,array $meta=[]): void {
    throw new RuntimeException('Unexpected diagnostic logging '.$event);
}
function adm_prospector_strategy_snapshot(): array {
    return ['niches'=>[
        ['id'=>3,'name'=>'Estacionamentos','priority'=>1,'active'=>true],
        ['id'=>4,'name'=>'Aquecedores','priority'=>3,'active'=>true],
        ['id'=>5,'name'=>'Outro pausado','priority'=>1,'active'=>false],
    ],'regions'=>[
        ['id'=>1,'name'=>'Barueri','priority'=>1,'active'=>true],
        ['id'=>2,'name'=>'Cotia','priority'=>1,'active'=>true],
        ['id'=>3,'name'=>'Zona desativada','priority'=>1,'active'=>false],
    ]];
}
class HealthFakeResult {
    public function __construct(private array $rows){}
    public function fetchAll(int $mode=PDO::FETCH_ASSOC): array {return $this->rows;}
    public function fetch(int $mode=PDO::FETCH_ASSOC): mixed {return $this->rows[0]??false;}
}
class HealthFakeDB {
    public array $queries=[];
    public function query(string $sql): HealthFakeResult {
        health_assert((bool)preg_match('/^\s*SELECT\s/i',$sql),'only SELECT queries allowed');
        $this->queries[]=$sql;
        if(str_contains($sql,'GROUP BY niche_id'))return new HealthFakeResult([
            ['niche_id'=>4,'searches'=>5,'results'=>22,'new_results'=>8,'linked_leads'=>2,
                'cached'=>1,'failed'=>1,'enriching'=>0,'last_at'=>'2026-12-04 10:00:00']
        ]);
        if(str_contains($sql,'ORDER BY id DESC LIMIT 1'))return new HealthFakeResult([
            ['segment'=>'Aquecedores','location_text'=>'Cotia','status'=>'done',
                'result_count'=>5,'new_count'=>2,'cache_hit'=>0,'created_at'=>'2026-12-04 10:00:00']
        ]);
        if(str_contains($sql,'FROM prospector_screening_jobs'))return new HealthFakeResult([
            ['status'=>'approved','total'=>2],['status'=>'review','total'=>6]
        ]);
        if(str_contains($sql,'FROM prospector_stage_jobs'))return new HealthFakeResult([
            ['stage'=>'diagnosis','status'=>'done','total'=>2],
            ['stage'=>'guardian','status'=>'waiting','total'=>1]
        ]);
        if(str_contains($sql,'FROM prospector_remote_searches'))return new HealthFakeResult([
            ['status'=>'failed','total'=>1],['status'=>'done','total'=>2]
        ]);
        throw new RuntimeException('Unexpected SELECT query');
    }
    public function prepare(string $sql): HealthFakePrepared {
        health_assert((bool)preg_match('/^\s*SELECT\s/i',$sql),'only SELECT prepared');
        health_assert(str_contains($sql,'campaign_key=?'),'campaign must be parameterized');
        $this->queries[]=$sql;
        return new HealthFakePrepared();
    }
}
class HealthFakePrepared {
    public function execute(array $params=[]): bool {
        health_assert($params===['professional_opportunity_v3_202612'],'active campaign bound');
        return true;
    }
    public function fetchAll(int $mode=PDO::FETCH_ASSOC): array {
        return [['status'=>'failed','total'=>1],['status'=>'pending','total'=>0]];
    }
}
$GLOBALS['flow_health_db']=new HealthFakeDB();
function adm_db(): HealthFakeDB {return $GLOBALS['flow_health_db'];}
require dirname(__DIR__).'/admin/app/prospector_flow_health.php';
$health=adm_prospector_flow_health_snapshot();
health_assert($health['active_niches']===2 && $health['active_regions']===2
    && $health['combinations']===4,'only active configurations must be counted');
health_assert($health['status']==='cycle_detected' && $health['worker_recent'],
    'recent central worker plus search attempt yields observed-cycle indicator');
health_assert($health['niches'][0]['name']==='Estacionamentos'
    && $health['niches'][0]['searches_7d']===0,
    'active top-priority niche without searches must stay visibly absent');
health_assert($health['niches'][1]['name']==='Aquecedores'
    && $health['niches'][1]['new_results_7d']===8
    && $health['niches'][1]['failed_7d']===1,
    'search stats must reflect 7 day database rows');
health_assert(($health['screening']['approved']??0)===2
    && ($health['stages']['guardian']['waiting']??0)===1,
    'screening and Guardian independent counts must be retained');
health_assert(($health['campaign_queue']['failed']??0)===1
    && !$health['outreach_released'],
    'current campaign failures are informational and release remains off');
health_assert(count(adm_db()->queries)===6,'only bounded read-only source queries');
$src=file_get_contents(dirname(__DIR__).'/admin/app/prospector_flow_health.php');
$hunter=file_get_contents(dirname(__DIR__).'/admin/app/prospector_agents/hunter.php');
$view=file_get_contents(dirname(__DIR__).'/admin/app/prospector.php');
health_assert(!str_contains($src,'adm_prospector_search(')
    && !str_contains($src,'adm_prospector_autopilot_dispatch_emails(')
    && !str_contains($src,'adm_set_setting('),
    'health snapshot must never search, send, or change settings');
health_assert(str_contains($hunter,'last_run_at ASC,')
    && strpos($hunter,'last_run_at ASC,')<strpos($hunter,'n.priority ASC')
    && !str_contains($hunter,'CASE WHEN LOWER(n.name) REGEXP'),
    'fair rotation must use age before configurable priorities without hardcoded niche bias');
health_assert(str_contains($hunter,"'screening_queued'=>(int)(")
    && str_contains($hunter,"'screening_reused'=>(int)("),
    'Hunter logs must explicitly report Peneira intake');
health_assert(str_contains($view,'adm_prospector_flow_health_panel($strategy)')
    && str_contains($view,"require_once __DIR__.'/prospector_flow_health.php'"),
    'Hunter page must display the new operational readout');
echo "PROSPECTOR_FLOW_HEALTH_OK\n";
