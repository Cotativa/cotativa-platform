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
$insert2=$db->prepare("INSERT INTO pavibem_imports(id,project_id,reference_month,status,ai_json,
 mime_type,storage_path) VALUES(?,1,'2026-11-01',?,?,'image/jpeg','test.jpg')");
$approved=['name'=>'José Francisco','role_name'=>'Pintor','days'=>[
 grp_day('2026-11-03'),grp_day('2026-11-08','sunday',2)
]];
$duplicate=['name'=>'JOSE FRANCISCO','role_name'=>'Pintor','days'=>[
 grp_day('2026-11-03'),grp_day('2026-11-08','sunday',2)
]];
$missing=['name'=>'Jose Francisco','role_name'=>'Pintor','days'=>[
 grp_day('2026-11-03'),grp_day('2026-11-08','sunday',2),grp_day('2026-11-09')
]];
$maria=['name'=>'Maria Silva','role_name'=>'Ajudante','days'=>[
 grp_day('2026-10-20'),grp_day('2026-10-21')
]];
$insert2->execute([120,'analyzed',json_encode($maria,JSON_UNESCAPED_UNICODE)]);
$insert2->execute([121,'analyzed',json_encode($maria,JSON_UNESCAPED_UNICODE)]);
$insert2->execute([122,'analyzed',json_encode(['name'=>'Sem nome','days'=>[]])]);
$db->prepare("UPDATE pavibem_imports SET ai_json=? WHERE id=?")->execute([
 json_encode($approved,JSON_UNESCAPED_UNICODE),107
]);
$db->prepare("UPDATE pavibem_imports SET ai_json=? WHERE id=?")->execute([
 json_encode($duplicate,JSON_UNESCAPED_UNICODE),34
]);
$db->prepare("UPDATE pavibem_imports SET ai_json=? WHERE id=?")->execute([
 json_encode($missing,JSON_UNESCAPED_UNICODE),112
]);
$db->exec("INSERT INTO pavibem_group_ai_jobs
 (project_id,reference_month,group_key,group_name,source_ids_json,source_hash,
 status,attempts,created_at,updated_at)
 VALUES(1,'2026-11-01','jose francisco','José Francisco','[34,107,112]',
 'sha-queued','queued',0,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
$raw=pav_imports(1,'2026-11');
$one=pav_recovery_plan($raw,[],'2026-10-01','2026-11-30');
grp_check(count($one['archive'])===2,'Uma foto Jose e uma Maria devem ser duplicadas');
grp_check(isset($one['archive'][34]),'Ficha #34 deve ser descartável somente depois de preservar #107');
grp_check(isset($one['archive'][121]),'Segundo envio idêntico de Maria deve ser arquivável');
grp_check(isset($one['new'][112]),'Ficha #112 contém dia novo e precisa permanecer');
grp_check(isset($one['review'][122]),'Nome ilegível precisa permanecer');
grp_check($one['new_unique_dates']>=3,'Deveria preservar dias novos, inclusive de novo funcionário');
grp_check((int)$db->query("SELECT COUNT(*) FROM pavibem_days")->fetchColumn()===2,
 'Simulação não pode lançar ou apagar dias');
$started=pav_recovery_begin(1,'2026-11');
grp_check($started['paused']===1 && pav_recovery_active(1)===true,
 'Preparar comparação deve pausar fila antiga');
grp_check((string)$db->query("SELECT status FROM pavibem_group_ai_jobs")->fetchColumn()==='paused',
 'Fila não foi congelada');
$preview=pav_recovery_preview(1,'2026-11');
grp_check($preview['safe_count']===2 && isset($preview['new'][112]),
 'Prévia segura deve manter ficha do segundo envio com dia extra');
grp_check(count($preview['groups'])>=3,'Fotos não foram agrupadas por nome');
$before=$db->query("SELECT id,work_date,extra_hours,import_id FROM pavibem_days ORDER BY id")
 ->fetchAll(PDO::FETCH_ASSOC);
try{
 pav_recovery_apply(1,'2026-11',str_repeat('a',64),'ARQUIVAR_SOMENTE_COMPROVADAS');
 throw new RuntimeException('Snapshot desatualizado deveria bloquear');
}catch(RuntimeException $error){
 grp_check(str_contains($error->getMessage(),'mudaram'),'Esperava bloqueio de snapshot');
}
$done=pav_recovery_apply(1,'2026-11',$preview['snapshot'],
 'ARQUIVAR_SOMENTE_COMPROVADAS');
grp_check($done['archived']===2,'Somente #34 e #121 devem ser arquivadas');
foreach([34=>'discarded',107=>'approved',112=>'analyzed',120=>'analyzed',
 121=>'discarded',122=>'analyzed'] as $id=>$expected)
 grp_check((string)$db->query("SELECT status FROM pavibem_imports WHERE id=".$id)
    ->fetchColumn()===$expected,'Status inesperado em ficha #'.$id);
grp_check($before===$db->query("SELECT id,work_date,extra_hours,import_id
 FROM pavibem_days ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
 'Diárias originais foram modificadas');
grp_check((int)$db->query("SELECT COUNT(*) FROM pavibem_recovery_archives
 WHERE restored_at IS NULL")->fetchColumn()===2,'Histórico reversível não foi gravado');
$again=pav_recovery_preview(1,'2026-11');
grp_check($again['safe_count']===0,'Segundo clique não pode descartar mais fotos');
pav_recovery_restore(1,'2026-11',34);
grp_check((string)$db->query("SELECT status FROM pavibem_imports WHERE id=34")
 ->fetchColumn()==='analyzed','Desfazer arquivamento não restaurou ficha');
grp_check((int)$db->query("SELECT COUNT(*) FROM pavibem_days")->fetchColumn()===2,
 'Desfazer não pode alterar diárias');
// O grupo com dois PIX diferentes deve manter as fotos para conferência.
$conflicting=$raw;
foreach($conflicting as &$row){
 if((int)$row['id']===34)$row['ai_json']=json_encode(array_merge($duplicate,['pix'=>'pix-A']));
 if((int)$row['id']===112)$row['ai_json']=json_encode(array_merge($missing,['pix'=>'pix-B']));
}
unset($row);
$unsafe=pav_recovery_plan($conflicting,[],'2026-10-01','2026-11-30');
grp_check(isset($unsafe['review'][34])&&isset($unsafe['review'][112]),
 'Nome igual com PIX incompatível não deve ser descartado automaticamente');
echo "Pavibem recovery: two uploads compared, missing days retained, only verified copies archived, undo and ledger intact OK\n";
