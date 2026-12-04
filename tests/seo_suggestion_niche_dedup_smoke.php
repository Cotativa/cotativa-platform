<?php

declare(strict_types=1);

/** In-memory, no-network regression for Cotativa SEO review deduplication. */
final class FakeSeoDb {
    public array $suggestions=[];
    public array $guards=[];
    public function prepare(string $sql): FakeSeoStatement{return new FakeSeoStatement($this,$sql);}
}
final class FakeSeoStatement {
    private mixed $value=null;
    private int $affected=0;
    public function __construct(private FakeSeoDb $db,private string $sql){}
    public function execute(array $params=[]): bool {
        $id=(int)($params[0]??0);
        $s=$this->sql;
        $this->affected=0;$this->value=null;
        if(str_contains($s,'FROM ai_suggestions')&&str_contains($s,'ORDER BY id DESC LIMIT 1')){
            $this->value=$this->db->suggestions[$id]??false;
        }elseif(str_contains($s,'INSERT IGNORE INTO ai_suggestion_niche_guards')){
            if(!isset($this->db->guards[$id])){
                $this->db->guards[$id]=['state'=>'generating','suggestion_id'=>null];
                $this->affected=1;
            }
        }elseif(str_contains($s,'DELETE FROM ai_suggestion_niche_guards')){
            if(isset($this->db->guards[$id])&&$this->db->guards[$id]['state']==='generating'
                &&$this->db->guards[$id]['suggestion_id']===null){
                unset($this->db->guards[$id]);$this->affected=1;
            }
        }elseif(str_contains($s,'UPDATE ai_suggestion_niche_guards')){
            $segmentId=(int)($params[1]??0);
            if(isset($this->db->guards[$segmentId])){
                $this->db->guards[$segmentId]=[
                    'state'=>'completed','suggestion_id'=>(int)$params[0]];
                $this->affected=1;
            }
        }elseif(str_contains($s,'SELECT COUNT(*) FROM ai_suggestion_niche_guards')){
            $this->value=isset($this->db->guards[$id])?1:0;
        }else throw new RuntimeException('Unexpected SQL in fake DB: '.$s);
        return true;
    }
    public function fetch(): array|false {return is_array($this->value)?$this->value:false;}
    public function fetchColumn(): mixed {return $this->value;}
    public function rowCount(): int {return $this->affected;}
}
$GLOBALS['seo_fake_db']=new FakeSeoDb();
function adm_db(): FakeSeoDb {return $GLOBALS['seo_fake_db'];}
function adm_table_exists(string $name): bool{return true;}
function adm_log(string $name,array $details=[]): void {}
function chk(bool $ok,string $message): void{
    if(!$ok)throw new RuntimeException($message);
}
require dirname(__DIR__).'/admin/app/seo_suggestion_guard.php';

chk(adm_seo_suggestion_niche_key(['segment_id'=>11,'page_id'=>800])==='s:11','Segment must be canonical niche identity.');
chk(adm_seo_suggestion_niche_key(['page_id'=>800])==='p:800','Legacy page-only history must remain separate.');
chk(adm_seo_suggestion_niche_key(['id'=>123])==='r:123','Unknown niche must not merge unrelated records.');
$first=adm_seo_suggestion_claim(11);
chk($first['created']===true,'First review should claim niche.');
$second=adm_seo_suggestion_claim(11);
chk($second['created']===false&&$second['reason']==='claimed','Concurrent duplicate should not claim.');
chk(adm_seo_suggestion_has_review(11),'Reserved niche must be blocked before AI.');
adm_seo_suggestion_complete(11,201);
chk($GLOBALS['seo_fake_db']->guards[11]['suggestion_id']===201,'Completed guard must reference original suggestion.');
$third=adm_seo_suggestion_claim(11);
chk($third['created']===false,'After completed review, no second call.');
$GLOBALS['seo_fake_db']->suggestions[21]=['id'=>505,'status'=>'approved','created_at'=>'2026-11-20 10:00:00'];
$old=adm_seo_suggestion_claim(21);
chk($old['created']===false&&$old['suggestion_id']===505,'Approved legacy review must prevent new Gemini calls.');
$GLOBALS['seo_fake_db']->suggestions[22]=['id'=>506,'status'=>'rejected','created_at'=>'2026-11-18 10:00:00'];
$rejected=adm_seo_suggestion_claim(22);
chk($rejected['created']===false,'Rejected legacy review must still count as already reviewed.');
chk(adm_seo_suggestion_claim(99)['created'],'Initial claim before recoverable error.');
adm_seo_suggestion_release(99);
chk(adm_seo_suggestion_claim(99)['created'],'After failed generation, a new claim is possible.');
$group=adm_seo_suggestions_group_sql();
chk(str_contains($group,"GROUP BY CASE WHEN segment_id>0"),'Grouped overview should use canonical segment id.');
chk(str_contains($group,"status='approved'"),'Canonical proposal should favor approved version.');

$root=dirname(__DIR__);
$files=[
    'admin/app/seo_engine.php'=>['adm_seo_suggestion_claim($segmentId)','adm_gemini_request(','duplicate_skipped'],
    'admin/app/autopilot.php'=>['adm_seo_suggestion_has_review($segmentId)','function adm_autopilot_recent_ai_review_exists'],
    'admin/index.php'=>['queue_gemini_segment','queue_top_gemini','adm_seo_suggestion_has_review($id)','FOR UPDATE'],
    'admin/app/views.php'=>['adm_view_ai_suggestions_premium()','seo-suggestions.css'],
    'admin/app/migrations.php'=>['CREATE TABLE IF NOT EXISTS ai_suggestion_niche_guards','INSERT IGNORE INTO ai_suggestion_niche_guards'],
    'cron/worker.php'=>['duplicate_skipped','sem nova chamada Gemini']
];
foreach($files as $path=>$needles){
    $source=file_get_contents($root.'/'.$path)?:'';
    foreach($needles as $needle)chk(str_contains($source,$needle),'Missing guard integration: '.$path.' -> '.$needle);
}
$engine=file_get_contents($root.'/admin/app/seo_engine.php')?:'';
chk(strpos($engine,'adm_seo_suggestion_claim($segmentId)')<
    strpos($engine,'$r=adm_gemini_request('),
    'Per-niche reservation MUST happen before AI request.');
echo "SEO_SUGGESTION_NICHE_DEDUP_OK\n";
