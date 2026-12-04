<?php
declare(strict_types=1);
require __DIR__.'/../admin/app/pavibem_diarias.php';
require __DIR__.'/../admin/app/pavibem_calendar.php';
require __DIR__.'/../admin/app/pavibem_imports.php';
require __DIR__.'/../admin/app/pavibem_duplicates.php';
class PavMergePDO extends PDO {
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        $query=str_replace(' FOR UPDATE','',$query);
        $query=str_replace('NOW()','CURRENT_TIMESTAMP',$query);
        $query=str_replace('INSERT IGNORE','INSERT OR IGNORE',$query);
        return parent::prepare($query,$options);
    }
}
function adm_db(): PDO {
    static $db;
    if($db)return $db;
    $db=new PavMergePDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    foreach([
      "CREATE TABLE pavibem_projects (id INTEGER PRIMARY KEY,name TEXT)",
      "CREATE TABLE pavibem_workers (id INTEGER PRIMARY KEY,name TEXT,phone TEXT,pix TEXT,role_name TEXT,
         daily_rate REAL,notes TEXT,active INTEGER DEFAULT 1,created_at TEXT,updated_at TEXT)",
      "CREATE TABLE pavibem_project_workers (project_id INTEGER,worker_id INTEGER,created_at TEXT,
         PRIMARY KEY(project_id,worker_id))",
      "CREATE TABLE pavibem_closings (id INTEGER PRIMARY KEY,project_id INTEGER,period_start TEXT,period_end TEXT,status TEXT)",
      "CREATE TABLE pavibem_periods (project_id INTEGER,reference_month TEXT,period_start TEXT,period_end TEXT)",
      "CREATE TABLE pavibem_days (id INTEGER PRIMARY KEY,worker_id INTEGER,project_id INTEGER,
         work_date TEXT,day_type TEXT,fraction REAL,extra_hours REAL,extra_hour_rate REAL,note TEXT,
         import_id INTEGER,created_at TEXT,updated_at TEXT,UNIQUE(worker_id,project_id,work_date))",
      "CREATE TABLE pavibem_imports (id INTEGER PRIMARY KEY,project_id INTEGER,reference_month TEXT,status TEXT,
         ai_json TEXT,approved_by INTEGER,updated_at TEXT)"
    ] as $sql)$db->exec($sql);
    $db->exec("INSERT INTO pavibem_projects VALUES(1,'Obra 1114')");
    $db->exec("INSERT INTO pavibem_workers(id,name,phone,pix,role_name,daily_rate,created_at,updated_at)
        VALUES(1,'José Francisco','','','Pintor',200,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
    $db->exec("INSERT INTO pavibem_project_workers VALUES(1,1,CURRENT_TIMESTAMP)");
    $db->exec("INSERT INTO pavibem_days(id,worker_id,project_id,work_date,day_type,fraction,extra_hours,
       extra_hour_rate,note,import_id,created_at,updated_at) VALUES
       (1,1,1,'2026-11-03','normal',1,0,NULL,NULL,107,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
       (2,1,1,'2026-11-08','sunday',1,2,30,NULL,107,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
    $insert=$db->prepare("INSERT INTO pavibem_imports(id,project_id,reference_month,status,ai_json)
       VALUES(?,1,'2026-11-01',?,?)");
    $record=['name'=>'JOSE FRANCISCO','role_name'=>'Pintor'];
    foreach([
      [107,'approved',[]],
      [34,'analyzed',$record],
      [112,'analyzed',$record],
      [113,'analyzed',$record],
      [114,'analyzed',['name'=>'Maria Martins','role_name'=>'Ajudante']]
    ] as [$id,$status,$data])$insert->execute([$id,$status,json_encode($data)]);
    return $db;
}
function adm_user(): ?array {return ['id'=>1,'role'=>'admin'];}
function adm_audit(string $action,string $target,string $id,array $extras=[]):void{}
function check_merge(bool $ok,string $msg):void {
    if(!$ok)throw new RuntimeException($msg);
}
function import_days(int $id,array $rows,array $data=['name'=>'Jose Francisco','role_name'=>'Pintor']):array{
    $post=$data+['worker_id'=>0,'day_date'=>[],'day_type'=>[],'day_fraction'=>[],
       'day_extra_hours'=>[],'day_extra_rate'=>[],'day_note'=>[]];
    foreach($rows as $r){
        $post['day_date'][]=$r[0];$post['day_type'][]=$r[1];
        $post['day_fraction'][]=1;
        $post['day_extra_hours'][]=$r[2];
        $post['day_extra_rate'][]='';
        $post['day_note'][]='';
    }
    return pav_approve_import($id,$post);
}
$r=import_days(34,[['2026-11-03','normal',0],['2026-11-09','normal',3]]);
check_merge($r['worker_id']===1&&$r['new_days']===1&&$r['repeated_days']===1,'Ficha 34 deveria consolidar 1 dia novo');
check_merge((int)adm_db()->query('SELECT COUNT(*) FROM pavibem_workers')->fetchColumn()===1,'Criou funcionário duplicado');
check_merge((int)adm_db()->query('SELECT COUNT(*) FROM pavibem_days')->fetchColumn()===3,'Duplicou dia trabalhado');
check_merge((int)adm_db()->query("SELECT import_id FROM pavibem_days WHERE work_date='2026-11-03'")->fetchColumn()===107,'A data antiga perdeu a origem');
check_merge((float)adm_db()->query("SELECT extra_hour_rate FROM pavibem_days WHERE work_date='2026-11-09'")->fetchColumn()===30.0,
  'Hora extra nova não recebeu +20%');
$r=import_days(112,[['2026-11-03','normal',0]]);
check_merge($r['status']==='discarded'&&$r['new_days']===0&&$r['repeated_days']===1,'Ficha 112 não foi descartada como repetida');
check_merge((int)adm_db()->query('SELECT COUNT(*) FROM pavibem_days')->fetchColumn()===3,'Descarte duplicou dias');
try{
    import_days(113,[['2026-11-09','normal',5]]);
    throw new RuntimeException('Horas extras divergentes deveriam bloquear a aprovação');
}catch(RuntimeException $error){
    check_merge(str_contains($error->getMessage(),'informações diferentes'),'Erro inesperado: '.$error->getMessage());
}
check_merge((float)adm_db()->query("SELECT extra_hours FROM pavibem_days WHERE work_date='2026-11-09'")->fetchColumn()===3.0,
    'Divergência sobrescreveu horas extras aprovadas');
check_merge((string)adm_db()->query("SELECT status FROM pavibem_imports WHERE id=113")->fetchColumn()==='analyzed',
    'Divergência foi aprovada indevidamente');
$r=import_days(114,[['2026-11-05','normal',0]],['name'=>'Maria Martins','role_name'=>'Ajudante']);
check_merge($r['new_days']===1&&$r['worker_id']!==1,'Novo funcionário deveria ser criado');
check_merge((int)adm_db()->query('SELECT COUNT(*) FROM pavibem_workers')->fetchColumn()===2,'Novo funcionário ausente');
$insert=adm_db()->prepare("INSERT INTO pavibem_imports(id,project_id,reference_month,status,ai_json)
    VALUES(?,1,'2026-11-01','analyzed','{}')");
$insert->execute([115]);
try{
    import_days(115,[['','normal',0]]);
    throw new RuntimeException('Ficha com data vazia não pode ser aprovada');
}catch(RuntimeException $e){
    check_merge(str_contains($e->getMessage(),'sem data'),
        'Esperava bloqueio por data ausente: '.$e->getMessage());
}
check_merge((string)adm_db()->query("SELECT status FROM pavibem_imports WHERE id=115")->fetchColumn()==='analyzed',
    'Ficha com data em branco foi aprovada indevidamente');
$insert->execute([116]);
try{
    import_days(116,[]);
    throw new RuntimeException('Ficha sem qualquer dia não pode ser aprovada');
}catch(RuntimeException $e){
    check_merge(str_contains($e->getMessage(),'nenhuma data'),
        'Esperava bloqueio por ausência total de dias: '.$e->getMessage());
}
echo "Pavibem consolidation-by-name approval and no-duplicate dates OK\n";
