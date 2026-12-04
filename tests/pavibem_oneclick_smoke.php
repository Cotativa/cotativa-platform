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
$insert->execute([120,json_encode(['name'=>'Maria Silva','role_name'=>'Ajudante'])]);
$insert->execute([121,json_encode(['name'=>'Sem nome'])]);
$plan=pav_oneclick_plan(pav_imports(1,'2026-11'));
grp_check($plan['safe_candidates']===2,
    'Um clique deve incluir grupo Jose e ficha Maria mesmo com uma só foto');
grp_check($plan['initial_review']===1,'Nome incompleto precisa ir para as exceções');
$first=pav_oneclick_start(1,'2026-11');
grp_check($first['added']===3 && $first['planned']===3,
    'Esperado três jobs para todos os pendentes, incluindo identidade incerta');
grp_check(pav_oneclick_priority(1)===true,'Ativação de um clique não priorizou processamento em lote');
$initial=pav_oneclick_status(1,'2026-11');
grp_check($initial['total']===3 && $initial['queued']===2 && $initial['review']===1,
    'Fila inicial não corresponde a 2 grupos e 1 identidade ambígua');
$read=static function(array $sources,string $name,string $start,string $end):array {
    $out=[];
    foreach($sources as $source) {
        $id=(int)$source['id'];
        $days=match($id) {
            34=>[grp_day('2026-11-03'),grp_day('2026-11-09','normal',3)],
            107=>[grp_day('2026-11-03'),grp_day('2026-11-08','sunday',2)],
            112=>[grp_day('2026-11-03'),grp_day('2026-11-09','normal',3)],
            120=>[grp_day('2026-11-05')],
            default=>[]
        };
        $out[]=['import_id'=>$id,'name'=>$id===120?'Maria Silva':'Jose Francisco',
            'days'=>$days,'uncertainties'=>[]];
    }
    return ['sheets'=>$out,'uncertainties'=>[]];
};
define('COTATIVA_PAVIBEM_WORKER_AUTH',true);
$done1=pav_oneclick_process_next($read);
$done2=pav_oneclick_process_next($read);
grp_check($done1['status']==='done'&&$done2['status']==='done',
    'Dois grupos sem conflitos deveriam ser finalizados automaticamente');
grp_check(pav_oneclick_process_next($read)===null,'Fila processada não pode repetir execução');
$final=pav_oneclick_status(1,'2026-11');
grp_check($final['finished']===true && $final['done']===2 && $final['review']===1,
    'Progresso final inválido');
grp_check($final['new_days']===2 && $final['repeated_days']===2,
    'Deveria incluir dias 09 e 05, mantendo dois já existentes');
grp_check((int)$db->query('SELECT COUNT(*) FROM pavibem_days')->fetchColumn()===4,
    'Uma única diária por pessoa e obra deve ser preservada');
grp_check((int)$db->query("SELECT COUNT(*) FROM pavibem_days
    WHERE project_id=1 AND work_date='2026-11-03' AND worker_id=1")->fetchColumn()===1,
    'Dia 03/11 duplicado');
grp_check((string)$db->query("SELECT status FROM pavibem_imports WHERE id=107")->fetchColumn()==='approved',
    'A foto original aprovada não pode ser descartada');
grp_check((string)$db->query("SELECT status FROM pavibem_imports WHERE id=121")->fetchColumn()==='analyzed',
    'Nome insuficiente não pode ser aprovado automaticamente');
$repeat=pav_oneclick_start(1,'2026-11');
grp_check($repeat['added']===0,'Segundo clique não pode criar trabalhos duplicados');
grp_check((int)$db->query('SELECT COUNT(*) FROM pavibem_days')->fetchColumn()===4,
    'Segundo clique alterou lançamentos existentes');
$lost=pav_oneclick_lost_days([[
    'id'=>900,'status'=>'analyzed',
    'data'=>['days'=>[
        ['date'=>'2026-10-12','day_type'=>'holiday','fraction'=>1],
        ['date'=>'2026-10-13','day_type'=>'absence','fraction'=>0]
    ]]
]],['days'=>[
    ['date'=>'2026-10-13','day_type'=>'normal','fraction'=>1]
]],'2026-10-01','2026-11-30');
grp_check(count($lost)===2,'Se a IA perder uma diária ou trocar falta por presença, exige conferência');
grp_check(str_contains(implode(' ',$lost),'2026-10-12'),
    'A diária perdida deve aparecer com sua data no alerta');

grp_check(pav_oneclick_reason_category('Gemini HTTP 429: limite de requisições')['key']==='technical',
    'Gemini 429 deve ser classificado como erro técnico');
grp_check(pav_oneclick_reason_category('Datas fora do período real')['key']==='period',
    'Período errado não é um erro técnico');
grp_check(pav_oneclick_reason_category('As fichas têm telefones ou chaves PIX incompatíveis')['key']==='identity',
    'Contato incompatível deve exigir conferência de identidade');
grp_check(pav_oneclick_reason_category('Horas extras diferentes')['key']==='uncertain',
    'Divergência de horas exige atenção');
// Simula três grupos reais seguidos indo para revisão sem nenhuma conclusão,
// preservando os demais na fila para não desperdiçar a cota Gemini.
$db->exec("INSERT INTO pavibem_group_ai_jobs
 (project_id,reference_month,group_key,group_name,source_ids_json,source_hash,
  status,attempts,result_json,reason,created_at,updated_at,completed_at)
 VALUES
 (1,'2026-11-01','a teste','A Teste','[1001]','test-fail-1','review',1,NULL,
 'Gemini não retornou JSON válido',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
 (1,'2026-11-01','b teste','B Teste','[1002]','test-fail-2','review',1,NULL,
 'Gemini não retornou todas as fichas em formato estruturado',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
 (1,'2026-11-01','c teste','C Teste','[1003]','test-fail-3','review',1,NULL,
 'Gemini HTTP 500',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
 (1,'2026-11-01','d teste','D Teste','[1004]','test-queued-1','queued',0,NULL,
 NULL,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,NULL),
 (1,'2026-11-01','e teste','E Teste','[1005]','test-queued-2','queued',0,NULL,
 NULL,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,NULL)");
$guard=pav_oneclick_protect_repeated_failures();
grp_check($guard!==null && $guard['paused']===2,
    'Circuit breaker deve suspender somente os dois grupos ainda na fila');
$afterGuard=pav_oneclick_status(1,'2026-11');
grp_check($afterGuard['paused']===2 && $afterGuard['queued']===0 &&
    $afterGuard['technical_errors']===3,
    'Painel precisa diagnosticar erros técnicos e grupos suspensos separadamente');
grp_check($afterGuard['finished']===false,
    'Fila pausada não pode ser apresentada como concluída');
grp_check(pav_oneclick_protect_repeated_failures()===null,
    'Pausa repetida não pode alterar outros grupos');
$testId=pav_oneclick_resume_test(1,'2026-11');
grp_check($testId>0,'Deveria liberar somente um grupo de teste após falhas');
$afterProbe=pav_oneclick_status(1,'2026-11');
grp_check($afterProbe['paused']===1 && $afterProbe['queued']===1,
    'Não deve religar todos os grupos sem uma prova de sucesso');
grp_check(pav_oneclick_protect_repeated_failures()===null,
    'O grupo de teste não pode ser pausado por falhas anteriores à retomada');
echo "Pavibem safety guard: 3 technical failures pause only remaining group jobs; one-job probe OK\n";

echo "Pavibem one click: every pending grouped, 2 safe groups saved, 1 manual, ledger unchanged on retries OK\n";
