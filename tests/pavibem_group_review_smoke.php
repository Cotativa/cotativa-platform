<?php
declare(strict_types=1);
require __DIR__.'/../admin/app/pavibem_diarias.php';
require __DIR__.'/../admin/app/pavibem_calendar.php';
require __DIR__.'/../admin/app/pavibem_imports.php';
require __DIR__.'/../admin/app/pavibem_duplicates.php';
require __DIR__.'/../admin/app/pavibem_automerge.php';
require __DIR__.'/../admin/app/pavibem_review_assist.php';
require __DIR__.'/../admin/app/pavibem_group_review.php';

class PavGroupPdo extends PDO {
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
$json='{"sheets":[{"import_id":34,"name":"José Francisco","days":[],"uncertainties":[]}]}';
$plain=pav_group_decode_response($json);
grp_check(count($plain['sheets'])===1,'Resposta JSON pura não foi aceita');
$wrapped=pav_group_decode_response("Aqui está a leitura da foto:\n"."\x60\x60\x60json\n".$json."\n\x60\x60\x60");
grp_check(count($wrapped['sheets'])===1,'Resposta cercada por texto e bloco Markdown não foi aceita');
$nested=pav_group_decode_response('{"result":'.$json.'}');
grp_check(count($nested['sheets'])===1,'Objeto result do Gemini não foi recuperado');
try{
    pav_group_decode_response('A foto está incompreensível.');
    throw new RuntimeException('Texto sem JSON não pode ser aceito');
}catch(RuntimeException $e){
    grp_check(str_contains($e->getMessage(),'JSON estruturado'),
        'Erro de resposta não estruturada não foi classificado');
}
$original=adm_db()->query("SELECT COUNT(*) FROM pavibem_days")->fetchColumn();
$reader=static function(array $sources,string $name,string $start,string $end):array {
    $sheets=[];
    foreach($sources as $photo){
        $id=(int)$photo['id'];
        $days=match($id){
            34=>[grp_day('2026-11-03'),grp_day('2026-11-09','normal',3),
                grp_day('2026-11-02','holiday'),grp_day('2026-11-08','sunday',2)],
            112=>[grp_day('2026-11-03'),grp_day('2026-11-09','normal',3),
                grp_day('2026-11-01','sunday')],
            107=>[grp_day('2026-11-03'),grp_day('2026-11-08','sunday',2)],
            default=>[]
        };
        $sheets[]=['import_id'=>$id,'name'=>'José Francisco','days'=>$days,'uncertainties'=>[]];
    }
    return ['sheets'=>$sheets,'uncertainties'=>[]];
};
$preview=pav_group_preview(1,'2026-11','JOSE FRANCISCO',$reader);
grp_check($preview['saved']===false && count($preview['images'])===3,'Releitura deveria examinar três imagens originais');
grp_check(count($preview['days'])===5,'Esperava cinco datas únicas na combinação de três fotos');
grp_check(count(array_unique(array_column($preview['days'],'date')))===5,'Feriado ou domingo entrou duplicado');
grp_check($preview['duplicates']>=3 && $preview['conflicts']===0,
    'Sobreposição de datas iguais deve ser tratada como repetição, não conflito');
$byDate=[];foreach($preview['days'] as $day)$byDate[$day['date']]=$day;
grp_check($byDate['2026-11-01']['day_type']==='sunday','Domingo perdeu a classificação');
grp_check($byDate['2026-11-02']['day_type']==='holiday','Finados perdeu o destaque de feriado');
grp_check(count($byDate['2026-11-09']['sources'])===2,'Dia deve indicar ambas as fotos de origem');
grp_check((int)adm_db()->query('SELECT COUNT(*) FROM pavibem_days')->fetchColumn()===(int)$original,
    'Reanálise do grupo não pode cadastrar nenhum dia antes de salvar');

$badName=static function(array $sources):array {
    return ['sheets'=>array_map(static fn(array $s):array=>[
        'import_id'=>(int)$s['id'],'name'=>(int)$s['id']===112?'Outra Pessoa':'José Francisco',
        'days'=>[grp_day('2026-11-03')],'uncertainties'=>[]
    ],$sources)];
};
try{
    pav_group_preview(1,'2026-11','Jose Francisco',$badName);
    throw new RuntimeException('A leitura de outra pessoa não foi bloqueada');
}catch(RuntimeException $e){
    grp_check(str_contains($e->getMessage(),'outro nome'),'Bloqueio de identidade errado: '.$e->getMessage());
}
$conflicted=pav_group_preview(1,'2026-11','Jose Francisco',
    static function(array $sources)use($reader):array {
        $result=$reader($sources,'Jose Francisco','2026-10-01','2026-11-30');
        foreach($result['sheets'] as &$sheet){
            if((int)$sheet['import_id']===34)
                $sheet['days'][1]['extra_hours']=5;
        }
        unset($sheet);
        return $result;
    });
grp_check($conflicted['conflicts']===1,'Conflito real de horas extras deveria aparecer no resultado');
grp_check(count($conflicted['days'])===5,'Conflito não pode duplicar a data');

$save=[
    'group_confirm'=>'CONFERI','group_key'=>'jose francisco',
    'source_ids'=>$preview['source_ids'],
    'day_date'=>[],'day_type'=>[],'day_fraction'=>[],
    'day_extra_hours'=>[],'day_note'=>[]
];
foreach($preview['days'] as $day){
    $save['day_date'][]=$day['date'];$save['day_type'][]=$day['day_type'];
    $save['day_fraction'][]=$day['fraction'];
    $save['day_extra_hours'][]=$day['extra_hours'];
    $save['day_note'][]='';
}
$before=adm_db()->query('SELECT COUNT(*) FROM pavibem_days')->fetchColumn();
$wrongHours=$save;
$key=array_search('2026-11-08',$wrongHours['day_date'],true);
$wrongHours['day_extra_hours'][$key]=9;
try{
    pav_group_save(1,'2026-11',$wrongHours);
    throw new RuntimeException('Tentativa de sobrescrever horas extras antigas foi aceita');
}catch(RuntimeException $e){
    grp_check(str_contains($e->getMessage(),'DIFERENTES'),'Conflito antigo não foi identificado');
}
grp_check((int)adm_db()->query('SELECT COUNT(*) FROM pavibem_days')->fetchColumn()===(int)$before,
    'Falha transacional não deve gravar novos dias');
grp_check((string)adm_db()->query("SELECT status FROM pavibem_imports WHERE id=34")->fetchColumn()==='analyzed',
    'Não pode descartar fotos se a tentativa de salvar falhou');
$result=pav_group_save(1,'2026-11',$save);
grp_check($result['worker_id']===1 && $result['new_days']===3 && $result['repeated_days']===2,
    'Salvamento deveria incluir três datas novas e ignorar duas antigas');
grp_check((int)adm_db()->query('SELECT COUNT(*) FROM pavibem_days')->fetchColumn()===5,
    'Datas repetidas foram lançadas novamente');
grp_check((float)adm_db()->query("SELECT extra_hours FROM pavibem_days
    WHERE project_id=1 AND worker_id=1 AND work_date='2026-11-08'")->fetchColumn()===2.0,
    'Horas antigas deveriam continuar em duas horas');
grp_check((int)adm_db()->query("SELECT import_id FROM pavibem_days
    WHERE project_id=1 AND worker_id=1 AND work_date='2026-11-03'")->fetchColumn()===107,
    'A fonte do lançamento aprovado foi alterada');
grp_check((string)adm_db()->query("SELECT status FROM pavibem_imports WHERE id=34")->fetchColumn()==='approved',
    'A primeira ficha analisada deveria ficar aprovada e identificada');
grp_check((string)adm_db()->query("SELECT status FROM pavibem_imports WHERE id=112")->fetchColumn()==='discarded',
    'A segunda foto analisada deveria ser descartada sem apagar');
grp_check((string)adm_db()->query("SELECT status FROM pavibem_imports WHERE id=107")->fetchColumn()==='approved',
    'A foto já aprovada não pode mudar');
$result2=pav_group_save(1,'2026-11',$save);
grp_check($result2['new_days']===0 && $result2['repeated_days']===5,
    'Repetir o salvamento não pode duplicar nenhuma data');
grp_check((int)adm_db()->query('SELECT COUNT(*) FROM pavibem_days')->fetchColumn()===5,
    'Segunda execução alterou número de diárias');

echo "Pavibem group reanalysis: 3 photos, 5 unique dates, holiday/Sunday, conflict guards, idempotence OK\n";
