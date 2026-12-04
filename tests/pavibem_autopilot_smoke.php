<?php
declare(strict_types=1);
require __DIR__.'/../admin/app/pavibem_diarias.php';
require __DIR__.'/../admin/app/pavibem_calendar.php';
require __DIR__.'/../admin/app/pavibem_imports.php';
require __DIR__.'/../admin/app/pavibem_duplicates.php';
require __DIR__.'/../admin/app/pavibem_automerge.php';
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
      "CREATE TABLE pavibem_projects (id INTEGER PRIMARY KEY,name TEXT,active INTEGER DEFAULT 1)",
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
         ai_json TEXT,ai_error TEXT,approved_by INTEGER,updated_at TEXT)"
    ] as $sql)$db->exec($sql);
    $db->exec("INSERT INTO pavibem_projects(id,name) VALUES(1,'Obra 1114')");
    $db->exec("INSERT INTO pavibem_workers(id,name,phone,pix,role_name,daily_rate,created_at,updated_at)
        VALUES(1,'José Francisco','11999991234','','Pintor',200,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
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

function adm_setting(string $key,mixed $default=null):mixed {
    return str_starts_with($key,'pavibem_auto_consolidate_')?true:$default;
}
function adm_log(string $message,array $data=[]):void {}
function check_auto(bool $ok,string $reason):void {
    if(!$ok)throw new RuntimeException($reason);
}
$db=adm_db();
$set=$db->prepare("UPDATE pavibem_imports SET ai_json=? WHERE id=?");
function auto_set(PDOStatement $stmt,int $id,string $name,string $role,array $days,array $extra=[]):void {
    $data=['name'=>$name,'role_name'=>$role,'phone'=>'','pix'=>'',
        'daily_rate'=>null,'uncertainties'=>[],'days'=>$days]+$extra;
    $stmt->execute([json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$id]);
}
$d3=['date'=>'2026-11-03','day_type'=>'normal','fraction'=>1,'extra_hours'=>0];
$d9=['date'=>'2026-11-09','day_type'=>'normal','fraction'=>1,'extra_hours'=>3];
auto_set($set,34,'JOSE FRANCISCO','Pintor',[$d3,$d9]);
auto_set($set,112,'José Francisco','Pintor',[$d3]);
auto_set($set,113,'Jose Francisco','Pintor',[
    ['date'=>'2026-11-09','day_type'=>'normal','fraction'=>1,'extra_hours'=>5],
    ['date'=>'2026-11-10','day_type'=>'normal','fraction'=>1,'extra_hours'=>0]
]);
auto_set($set,114,'Maria Martins','Ajudante',[
    ['date'=>'2026-11-05','day_type'=>'normal','fraction'=>1,'extra_hours'=>0]
]);
$add=$db->prepare("INSERT INTO pavibem_imports(id,project_id,reference_month,status,ai_json)
    VALUES(?,1,'2026-11-01','analyzed',?)");
function add_auto(PDOStatement $insert,int $id,string $name,array $days,array $more=[]):void {
    $data=['name'=>$name,'role_name'=>$more['role_name']??'Pintor',
        'phone'=>$more['phone']??'','uncertainties'=>$more['uncertainties']??[],
        'days'=>$days];
    $insert->execute([$id,json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
}
add_auto($add,115,'Jose Francisco',[$d3],['uncertainties'=>['Nome do funcionário ilegível']]);
add_auto($add,116,'Jose Francisco',[
    ['date'=>'data ilegível','day_type'=>'normal','fraction'=>1,'extra_hours'=>0]
]);
add_auto($add,117,'Jose Francisco',[$d3],['phone'=>'11911112222']);
add_auto($add,118,'Jose Francisco',[$d3],['uncertainties'=>['Valor manuscrito parcial']]);
$run=pav_auto_reconcile_batch(1,'2026-11',20);
check_auto($run['processed']===8,'Esperado processar 7 fichas, foram '.json_encode($run));
check_auto($run['new_days']===3,'Deveria inserir dias 09,10 e 05: '.json_encode($run));
check_auto($run['repeated_days']===3,'Deveria manter dois registros repetidos: '.json_encode($run));
check_auto($run['attention']===3,'Deveria registrar três pendências: '.json_encode($run));
check_auto((int)$db->query("SELECT COUNT(*) FROM pavibem_workers")->fetchColumn()===2,
    'Funcionário duplicado criado');
check_auto((int)$db->query("SELECT COUNT(*) FROM pavibem_days")->fetchColumn()===5,
    'Uma data foi duplicada ou perdida');
check_auto((int)$db->query("SELECT COUNT(*) FROM pavibem_days
    WHERE project_id=1 AND worker_id=1 AND work_date='2026-11-03'")->fetchColumn()===1,
    'Dia 03 duplicado');
check_auto((float)$db->query("SELECT extra_hours FROM pavibem_days
    WHERE project_id=1 AND worker_id=1 AND work_date='2026-11-09'")->fetchColumn()===3.0,
    'Conflito de HE apagou a informação anterior');
check_auto((int)$db->query("SELECT import_id FROM pavibem_days
    WHERE project_id=1 AND worker_id=1 AND work_date='2026-11-03'")->fetchColumn()===107,
    'A origem do dia antigo foi substituída');
foreach([34=>'approved',112=>'discarded',113=>'approved',114=>'approved',
    115=>'analyzed',116=>'analyzed',117=>'analyzed',118=>'discarded'] as $id=>$status)
    check_auto((string)$db->query('SELECT status FROM pavibem_imports WHERE id='.(int)$id)->fetchColumn()===$status,
        'Status incorreto para ficha #'.$id);
check_auto(str_starts_with((string)$db->query('SELECT ai_error FROM pavibem_imports WHERE id=113')->fetchColumn(),'AUTO_ALERTA:'),
    'Conflito de horas não ficou no resumo');
check_auto(str_starts_with((string)$db->query('SELECT ai_error FROM pavibem_imports WHERE id=115')->fetchColumn(),'AUTO_PENDENTE:'),
    'Dúvida da IA não foi registrada');
check_auto(pav_auto_reconcile_batch(1,'2026-11',20)['processed']===0,
    'Uma segunda execução não pode recriar as fichas finalizadas');
echo "Pavibem autopilot: 8 fichas; 3 dias novos, 3 repetidos, divergências preservadas e sem duplicação OK\n";

$rangeStart='2026-10-01';$rangeEnd='2026-11-30';
check_auto(pav_auto_normalize_date('20-10',$rangeStart,$rangeEnd)==='2026-10-20',
    'Dia/mês de outubro deveria ser interpretado quando período real contém outubro');
check_auto(pav_auto_normalize_date('19/10/2026',$rangeStart,$rangeEnd)==='2026-10-19',
    'Formato brasileiro explícito não normalizado');
check_auto(pav_auto_normalize_date('2026-10-16',$rangeStart,$rangeEnd)==='2026-10-16',
    'Data ISO não foi preservada');
check_auto(pav_auto_normalize_date('20',$rangeStart,$rangeEnd)===null,
    'Dia isolado não deve ganhar mês ou ano imaginado');
check_auto(pav_auto_normalize_date('31/02/2026',$rangeStart,$rangeEnd)===null,
    'Data impossível não pode ser aceita');
check_auto(pav_auto_canonical_role('Ajudante de Obras')==='Ajudante',
    'Função composta de ajudante não foi normalizada');
check_auto(pav_auto_canonical_role('ENCARREGADO DE OBRAS')==='Encarregado',
    'Função de encarregado não foi normalizada');
check_auto(pav_auto_canonical_role('Não informado')===null,
    'Não se pode inventar função a partir de nome genérico');
$partial=pav_auto_reconcile_days([
    ['date'=>'2026-10-20','day_type'=>'normal','fraction'=>1,'extra_hours'=>0],
    ['date'=>'2026-10-21','day_type'=>'normal','fraction'=>1,'extra_hours'=>0]
],[],'Ajudante','2026-11-01','2026-11-30');
check_auto($partial['new']===0&&count($partial['warnings'])===2,
    'Datas de outubro não podem entrar na competência apenas de novembro');
check_auto(str_contains(pav_auto_attention_message($partial['warnings'],'2026-11-01','2026-11-30'),
    'Configurar datas reais da obra'), 'Alerta de período não explica a correção');
$add->execute([119,json_encode(['name'=>'Maria Martins','role_name'=>'Ajudante de Obras',
    'days'=>[['date'=>'20-10','day_type'=>'normal','fraction'=>1,'extra_hours'=>0]]])]);
$before=pav_auto_reconcile_batch(1,'2026-11',25);
check_auto($before['attention']>=1,'Ficha de outubro fora do período devia ficar pendente');
check_auto((string)$db->query("SELECT status FROM pavibem_imports WHERE id=119")->fetchColumn()==='analyzed',
    'Ficha fora do período foi aprovada incorretamente');
$db->exec("INSERT INTO pavibem_periods
    (project_id,reference_month,period_start,period_end)
    VALUES(1,'2026-11-01','2026-10-01','2026-11-30')");
$retry=pav_auto_retry_pending(1,'2026-11');
check_auto($retry>=4,'Pendências automáticas não foram reabertas');
$again=pav_auto_reconcile_batch(1,'2026-11',25);
check_auto($again['new_days']===1,'Não recuperou dia de outubro do funcionário existente');
check_auto((string)$db->query("SELECT status FROM pavibem_imports WHERE id=119")->fetchColumn()==='approved',
    'Ficha que passou a estar dentro do período não foi aprovada');
check_auto((int)$db->query("SELECT COUNT(*) FROM pavibem_days
    WHERE worker_id=2 AND project_id=1 AND work_date='2026-10-20'")->fetchColumn()===1,
    'Outubro duplicou ou perdeu presença');
$oldAi=['name'=>'José Francisco','role_name'=>'Pintor',
    'days'=>[['date'=>'22/10/2026','day_type'=>'normal',
              'fraction'=>1,'extra_hours'=>2]]];
$set->execute([json_encode($oldAi,JSON_UNESCAPED_UNICODE),107]);
$db->exec("UPDATE pavibem_imports SET ai_error='AUTO_ALERTA: data de outubro antes fora do período'
    WHERE id=107");
$recovered=pav_auto_recover_approved_batch(1,'2026-11',25);
check_auto($recovered['added_days']===1,'Não recuperou dia omitido de ficha aprovada');
check_auto((string)$db->query("SELECT status FROM pavibem_imports WHERE id=107")->fetchColumn()==='approved',
    'Recuperação não pode mudar o status aprovado');
check_auto((int)$db->query("SELECT COUNT(*) FROM pavibem_days
    WHERE worker_id=1 AND project_id=1 AND work_date='2026-10-22'")->fetchColumn()===1,
    'Recuperação não deve duplicar dia');
check_auto((int)$db->query("SELECT COUNT(*) FROM pavibem_days
    WHERE worker_id=1 AND project_id=1 AND work_date='2026-11-03'")->fetchColumn()===1,
    'Recuperação de ficha antiga afetou dia original');
check_auto(pav_auto_recover_approved_batch(1,'2026-11',25)['added_days']===0,
    'Recuperação de ficha aprovada deve ser idempotente');
echo "Pavibem period recovery: October/November, pending and approved days, no duplicates OK\n";

