<?php
declare(strict_types=1);
require __DIR__.'/../admin/app/pavibem_diarias.php';
require __DIR__.'/../admin/app/pavibem_calendar.php';
require __DIR__.'/../admin/app/pavibem_imports.php';
require __DIR__.'/../admin/app/pavibem_duplicates.php';
require __DIR__.'/../admin/app/pavibem_automerge.php';
require __DIR__.'/../admin/app/pavibem_review_assist.php';
require __DIR__.'/../admin/app/pavibem_group_review.php';
require __DIR__.'/../admin/app/pavibem_oneclick.php';
require __DIR__.'/../admin/app/pavibem_recovery.php';
require __DIR__.'/../admin/app/pavibem_visual.php';

class PavGroupPdo extends PDO {
    public function exec(string $statement): int|false {
        if(str_contains($statement,'DATE_SUB(NOW(),INTERVAL 12 MINUTE)'))return 0;
        return parent::exec($statement);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        return parent::query(str_replace(' FOR UPDATE','',$query));
    }
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        $query=str_replace(' FOR UPDATE','',$query);
        $query=str_replace('NOW()','CURRENT_TIMESTAMP',$query);
        $query=str_replace('INSERT IGNORE','INSERT OR IGNORE',$query);
        if(str_contains($query,'ON DUPLICATE KEY UPDATE kept_import_id=')){
            $query="INSERT INTO pavibem_recovery_archives
                (project_id,reference_month,import_id,kept_import_id,ai_sha256,
                 original_status,created_at,restored_at)
                VALUES(?,?,?,?,?,'analyzed',CURRENT_TIMESTAMP,NULL)
                ON CONFLICT(project_id,reference_month,import_id)
                DO UPDATE SET kept_import_id=excluded.kept_import_id,
                    ai_sha256=excluded.ai_sha256,
                    original_status='analyzed',created_at=CURRENT_TIMESTAMP,restored_at=NULL";
        }
        $query=str_replace("ORDER BY FIELD(status,'analyzed','uploaded','error','approved','discarded'),id DESC",
            'ORDER BY id DESC',$query);
        return parent::prepare($query,$options);
    }
}
function adm_db(): PDO {
    static $db;
    if($db)return $db;
    $db=new PavGroupPdo('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    foreach([
        "CREATE TABLE pavibem_projects(id INTEGER PRIMARY KEY,name TEXT,active INTEGER DEFAULT 1)",
        "CREATE TABLE pavibem_periods(project_id INTEGER,reference_month TEXT,period_start TEXT,period_end TEXT)",
        "CREATE TABLE pavibem_closings(id INTEGER PRIMARY KEY,project_id INTEGER,period_start TEXT,period_end TEXT,status TEXT)",
        "CREATE TABLE pavibem_workers(id INTEGER PRIMARY KEY,name TEXT,phone TEXT,pix TEXT,role_name TEXT,
            daily_rate REAL,notes TEXT,active INTEGER DEFAULT 1,created_at TEXT,updated_at TEXT)",
        "CREATE TABLE pavibem_project_workers(project_id INTEGER,worker_id INTEGER,created_at TEXT,
            PRIMARY KEY(project_id,worker_id))",
        "CREATE TABLE pavibem_imports(id INTEGER PRIMARY KEY,project_id INTEGER,reference_month TEXT,
            status TEXT,ai_json TEXT,approved_by INTEGER,updated_at TEXT,mime_type TEXT,storage_path TEXT)",
        "CREATE TABLE pavibem_days(id INTEGER PRIMARY KEY,worker_id INTEGER,project_id INTEGER,work_date TEXT,
            day_type TEXT,fraction REAL,extra_hours REAL,extra_hour_rate REAL,note TEXT,import_id INTEGER,
            created_at TEXT,updated_at TEXT,UNIQUE(worker_id,project_id,work_date))"
    ] as $sql)$db->exec($sql);
    $db->exec("INSERT INTO pavibem_projects(id,name) VALUES(1,'Obra teste')");
    $db->exec("INSERT INTO pavibem_periods VALUES(1,'2026-11-01','2026-10-01','2026-11-30')");
    $db->exec("INSERT INTO pavibem_workers(id,name,phone,pix,role_name,daily_rate,created_at,updated_at)
        VALUES(1,'José Francisco','','','Pintor',200,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
    $db->exec("INSERT INTO pavibem_project_workers VALUES(1,1,CURRENT_TIMESTAMP)");
    $db->exec("INSERT INTO pavibem_days(id,worker_id,project_id,work_date,day_type,fraction,extra_hours,
        extra_hour_rate,note,import_id,created_at,updated_at)
        VALUES(1,1,1,'2026-11-03','normal',1,0,NULL,NULL,107,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
              (2,1,1,'2026-11-08','sunday',1,2,30,NULL,107,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
    $insert=$db->prepare("INSERT INTO pavibem_imports
        (id,project_id,reference_month,status,ai_json,mime_type,storage_path)
        VALUES(?,1,'2026-11-01',?,?,'image/jpeg','test.jpg')");
    foreach([
       [34,'analyzed',['name'=>'JOSE FRANCISCO','role_name'=>'Pintor']],
       [107,'approved',['name'=>'José Francisco','role_name'=>'Pintor']],
       [112,'analyzed',['name'=>'Jose Francisco','role_name'=>'Pintor']]
    ] as [$id,$status,$data])$insert->execute([$id,$status,json_encode($data)]);
    return $db;
}
function adm_user(): ?array {return ['id'=>1,'role'=>'admin'];}
$GLOBALS['audit_group']=[];
function adm_audit(string $action,string $target,string $id,array $metadata=[]):void {
    $GLOBALS['audit_group'][]=['action'=>$action,'target'=>$target,'id'=>$id,'metadata'=>$metadata];
}
function grp_check(bool $condition,string $message):void {
    if(!$condition)throw new RuntimeException($message);
}
function grp_day(string $date,string $type='normal',float $hours=0):array {
    return ['date'=>$date,'day_type'=>$type,'fraction'=>1,'extra_hours'=>$hours,
        'extra_hour_rate'=>null,'note'=>''];
}

$GLOBALS['test_settings']=[];
function adm_setting(string $key,mixed $default=null):mixed {
    return $GLOBALS['test_settings'][$key]??$default;
}
function adm_set_setting(string $key,mixed $value,string $type='string'):void {
    $GLOBALS['test_settings'][$key]=$value;
}
$db=adm_db();
$db->exec("CREATE TABLE pavibem_group_ai_jobs(
    id INTEGER PRIMARY KEY AUTOINCREMENT,project_id INTEGER,reference_month TEXT,
    group_key TEXT,group_name TEXT,source_ids_json TEXT,source_hash TEXT,
    status TEXT,attempts INTEGER DEFAULT 0,result_json TEXT,reason TEXT,
    new_days INTEGER DEFAULT 0,repeated_days INTEGER DEFAULT 0,
    started_at TEXT,completed_at TEXT,created_at TEXT,updated_at TEXT,
    UNIQUE(project_id,reference_month,source_hash))");
$insert=$db->prepare("INSERT INTO pavibem_imports(id,project_id,reference_month,status,ai_json,
    mime_type,storage_path) VALUES(?,1,'2026-11-01','analyzed',?,'image/jpeg','test.jpg')");


$db->exec("CREATE TABLE pavibem_recovery_archives(
 id INTEGER PRIMARY KEY AUTOINCREMENT,project_id INTEGER,reference_month TEXT,
 import_id INTEGER,kept_import_id INTEGER,ai_sha256 TEXT,original_status TEXT,
 created_at TEXT,restored_at TEXT,UNIQUE(project_id,reference_month,import_id))");

$db->exec("ALTER TABLE pavibem_imports ADD COLUMN file_sha256 TEXT");
$db->exec("CREATE TABLE pavibem_photo_signatures(
  import_id INTEGER PRIMARY KEY,project_id INTEGER,file_sha256 TEXT,status TEXT,
  full_hash TEXT,center_hash TEXT,created_at TEXT,updated_at TEXT)");
$db->exec("UPDATE pavibem_imports SET file_sha256=printf('%064d',id)");
$db->prepare("UPDATE pavibem_imports SET ai_json=? WHERE id=34")->execute([
 json_encode(['name'=>'Jose Francisco','days'=>[['date'=>'','day_type'=>'normal']]])
]);
$db->prepare("UPDATE pavibem_imports SET ai_json=? WHERE id=107")->execute([
 json_encode(['name'=>'José Francisco','days'=>[['date'=>'2026-11-03','day_type'=>'normal']]],JSON_UNESCAPED_UNICODE)
]);
$db->prepare("UPDATE pavibem_imports SET ai_json=? WHERE id=112")->execute([
 json_encode(['name'=>'Outra Pessoa','days'=>[['date'=>'','day_type'=>'normal']]])
]);
$ins=$db->prepare("INSERT INTO pavibem_photo_signatures
(import_id,project_id,file_sha256,status,full_hash,center_hash,created_at,updated_at)
VALUES(?,1,?,'ready',?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
foreach([[34,str_repeat('f',64),str_repeat('f',64)],
         [107,str_repeat('f',64),str_repeat('f',64)],
         [112,str_repeat('0',64),str_repeat('0',64)]] as [$id,$full,$center]){
    $sha=(string)$db->query("SELECT file_sha256 FROM pavibem_imports WHERE id=".$id)->fetchColumn();
    $ins->execute([$id,$sha,$full,$center]);
}
grp_check(pav_visual_distance(str_repeat('0',64),str_repeat('0',64))===0,
    'Fotos idênticas precisam de distância zero');
grp_check(pav_visual_distance(str_repeat('f',64),str_repeat('0',64))===256,
    'Fotos muito diferentes não podem ser tratadas como iguais');
grp_check(pav_visual_score(['status'=>'ready','full_hash'=>str_repeat('f',64),
    'center_hash'=>str_repeat('f',64)],['status'=>'ready',
    'full_hash'=>str_repeat('f',64),'center_hash'=>str_repeat('f',64)])===100.0,
    'Assinatura local idêntica deve ter nota 100');
$visual=pav_visual_candidates(1,'2026-11');
grp_check(count($visual)===1 && $visual[0]['photo_id']===34 &&
    $visual[0]['reference_id']===107,
    'Fotos antigas e novas da mesma pessoa precisam ser propostas mesmo com datas ilegíveis');
grp_check((int)$db->query("SELECT COUNT(*) FROM pavibem_days")->fetchColumn()===2,
    'Similaridade visual não pode criar ou alterar diárias');
grp_check((string)$db->query("SELECT status FROM pavibem_imports WHERE id=34")->fetchColumn()==='analyzed',
    'Similaridade visual não pode arquivar fotos');
$prog=pav_visual_progress(1,'2026-11');
grp_check($prog['total']===3 && $prog['completed']===3 && $prog['pending']===0,
    'Progresso visual precisa contar apenas fotos realmente verificadas');
if(pav_visual_supported()){
    $img=imagecreatetruecolor(160,180);
    imagefilledrectangle($img,0,0,159,179,imagecolorallocate($img,255,255,255));
    imageline($img,15,20,142,156,imagecolorallocate($img,0,0,0));
    $hash=pav_visual_feature($img,0.07,0.07,0.86,0.86);
    grp_check(strlen($hash)===64 && ctype_xdigit($hash),
        'Extração local de hash GD precisa gerar 256 bits');
    imagedestroy($img);
}

$started=pav_recovery_begin(1,'2026-11');
grp_check(pav_recovery_active(1)===true,'Recuperação precisa estar ativa para confirmação visual');
$preview=pav_recovery_preview(1,'2026-11');
try{
    pav_visual_archive_confirmed(1,'2026-11',['112:107'],
        $preview['snapshot'],'CONFIRMEI_MESMA_FOLHA');
    throw new RuntimeException('Nome divergente não pode ser aceito como cópia');
}catch(RuntimeException $e){
    grp_check(str_contains($e->getMessage(),'elegível'),
        'Outro funcionário não deveria ser arquivável: '.$e->getMessage());
}
try{
    pav_visual_archive_confirmed(1,'2026-11',['34:107'],
        str_repeat('a',64),'CONFIRMEI_MESMA_FOLHA');
    throw new RuntimeException('Prévia alterada não pode permitir arquivamento');
}catch(RuntimeException $e){
    grp_check(str_contains($e->getMessage(),'mudaram'),
        'Snapshot de fotos divergente não foi verificado: '.$e->getMessage());
}
$confirmed=pav_visual_archive_confirmed(1,'2026-11',['34:107'],
    $preview['snapshot'],'CONFIRMEI_MESMA_FOLHA');
grp_check($confirmed['archived']===1&&$confirmed['days_deleted']===0,
    'Confirmar a mesma folha deveria arquivar apenas uma foto, sem apagar diárias');
grp_check((string)$db->query("SELECT status FROM pavibem_imports WHERE id=34")->fetchColumn()==='discarded',
    'Foto do novo envio não foi marcada como repetida');
grp_check((string)$db->query("SELECT status FROM pavibem_imports WHERE id=107")->fetchColumn()==='approved',
    'Foto principal aprovada não pode ser alterada');
grp_check((int)$db->query("SELECT COUNT(*) FROM pavibem_days")->fetchColumn()===2,
    'Confirmação visual alterou o financeiro');
pav_recovery_restore(1,'2026-11',34);
grp_check((string)$db->query("SELECT status FROM pavibem_imports WHERE id=34")->fetchColumn()==='analyzed',
    'Arquivamento visual deveria ser reversível');
grp_check((int)$db->query("SELECT COUNT(*) FROM pavibem_days")->fetchColumn()===2,
    'Desfazer arquivamento alterou lançamentos');
echo "Pavibem photo visual matching: broken OCR similarity, confirmed archive, rollback and no payments changed OK\n";

