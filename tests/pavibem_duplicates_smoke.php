<?php
declare(strict_types=1);
require __DIR__.'/../admin/app/pavibem_duplicates.php';

function pav_month(string $month): array {
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$month.'-01');
    return [$d->format('Y-m-d'),$d->format('Y-m-t'),$month];
}
function adm_db(): PDO {
    static $db=null;
    if($db!==null)return $db;
    $db=new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $db->exec("CREATE TABLE pavibem_workers(id INT PRIMARY KEY,name TEXT,phone TEXT,pix TEXT,role_name TEXT)");
    $db->exec("CREATE TABLE pavibem_days(worker_id INT,project_id INT,work_date TEXT,import_id INT)");
    $db->exec("CREATE TABLE pavibem_imports(id INT PRIMARY KEY,project_id INT,reference_month TEXT,status TEXT,ai_json TEXT)");
    $db->exec("INSERT INTO pavibem_workers VALUES
      (1,'Jose de Souza Pereira','11 99999-1234','joao@example.com','Pintor'),
      (2,'Maria Martins','11 98888-4343','chave-maria-123456','Pedreiro')");
    $db->exec("INSERT INTO pavibem_days VALUES(1,8,'2026-10-06',19)");
    $insert=$db->prepare("INSERT INTO pavibem_imports VALUES(?,8,'2026-10-01',?,?)");
    $insert->execute([19,'approved',json_encode([
      'name'=>'José de Souza Pereira','phone'=>'(11) 99999-1234','pix'=>'joao@example.com',
      'days'=>[['date'=>'2026-10-06']]
    ])]);
    $insert->execute([20,'analyzed',json_encode([
      'name'=>'Jose Souza Pereira','phone'=>'11999991234','pix'=>'joao@example.com',
      'days'=>[['date'=>'2026-10-06'],['date'=>'2026-10-07']]
    ])]);
    $insert->execute([21,'analyzed',json_encode([
      'name'=>'Maria Martins','phone'=>'11988884343','days'=>[['date'=>'2026-10-08']]
    ])]);
    $insert->execute([22,'analyzed',json_encode([
      'name'=>'','phone'=>'','pix'=>'','days'=>[['date'=>'2026-10-09']]
    ])]);
    return $db;
}
function pav_all(string $sql,array $args=[]): array {
    $sql=str_replace(' FOR UPDATE','',$sql);
    $st=adm_db()->prepare($sql);$st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function pav_one(string $sql,array $args=[]): ?array {
    $rows=pav_all($sql,$args);return $rows[0]??null;
}
function pav_workers(): array {return pav_all("SELECT * FROM pavibem_workers");}
function pav_worker(int $id): ?array {return pav_one("SELECT * FROM pavibem_workers WHERE id=?",[$id]);}
function pav_imports(int $projectId,string $month): array {
    return pav_all("SELECT * FROM pavibem_imports WHERE project_id=? AND reference_month=?",
        [$projectId,$month.'-01']);
}
function pav_import(int $id): array {return pav_one("SELECT * FROM pavibem_imports WHERE id=?",[$id])??[];}
function check(bool $okay,string $why): void {if(!$okay)throw new RuntimeException($why);}

check(pav_dup_name(' José  de Souza PEREIRA ')===pav_dup_name('Jose Souza Pereira'),'Name normalization');
check(pav_dup_phone('+55 (11) 99999-1234')==='11999991234','Phone normalization');
check(pav_dup_identity(['name'=>'José Souza Pereira'],['name'=>'JOSE DE SOUZA PEREIRA'])['score']===90,'Exact names');
check(pav_dup_identity(['pix'=>'JOAO@example.com'],['pix'=>'joao@example.com'])['score']===100,'Pix match');
check(pav_dup_identity(['name'=>''],['name'=>''])===null,'Blank identity must not match');

$ctx=pav_dup_context(8,'2026-10');
$all=pav_dup_overview($ctx);
check((int)$all['count']===2,'Two analyzed sheets should get identity warnings');
$match=$all['by_import'][20];
check(count($match)>=2,'Second sheet must match existing worker and first approved sheet');
check((int)$match[0]['overlap_count']===1,'Already registered date must be detected');
check(empty($all['by_import'][22]),'Anonymous sheet should not be identified as duplicate');

$subject=['name'=>'Jose Souza Pereira','phone'=>'11999991234','pix'=>'joao@example.com'];
try{
    pav_dup_guard_approval(8,20,0,$subject,['2026-10-07'=>[]]);
    throw new RuntimeException('Expected duplicate employee rejection');
}catch(RuntimeException $e){
    check(str_contains($e->getMessage(),'Possível funcionário duplicado'),'Unexpected duplicate error');
}
pav_dup_guard_approval(8,20,0,$subject+['confirm_separate_person'=>1],['2026-10-07'=>[]]);

try{
    pav_dup_guard_approval(8,20,1,$subject,['2026-10-06'=>[]]);
    throw new RuntimeException('Expected overlapping day rejection');
}catch(RuntimeException $e){
    check(str_contains($e->getMessage(),'Diárias já registradas'),'Overlapping date not rejected');
}
pav_dup_guard_approval(8,20,1,$subject,['2026-10-07'=>[]]);
try{
    pav_dup_guard_approval(8,20,2,$subject,['2026-10-07'=>[]]);
    throw new RuntimeException('Expected wrong employee rejection');
}catch(RuntimeException $e){
    check(str_contains($e->getMessage(),'não corresponde'),'Wrong employee was not blocked');
}
try{
    pav_dup_guard_approval(8,20,2,$subject+['confirm_separate_person'=>1],['2026-10-07'=>[]]);
    throw new RuntimeException('Wrong worker must never be overwritten even with distinct-person checkbox');
}catch(RuntimeException $e){
    check(str_contains($e->getMessage(),'não corresponde'),'Incorrect override allowed');
}
$mainSheet=[
    'name'=>'José Francisco','role_name'=>'Pintor','phone'=>'11987654321',
    'days'=>[
        ['date'=>'2026-11-03','day_type'=>'normal','fraction'=>1,'extra_hours'=>0],
        ['date'=>'2026-11-08','day_type'=>'sunday','fraction'=>1,'extra_hours'=>2]
    ]
];
$repeated=['name'=>'JOSE FRANCISCO','role_name'=>'Pintor',
    'days'=>[['date'=>'2026-11-03','day_type'=>'normal','fraction'=>1,'extra_hours'=>0]]];
check(pav_dup_confirm_same_days($mainSheet,$repeated),
    'Repeated sheet with identical day must be eligible for quick discard');
$extraDay=$repeated;
$extraDay['days'][0]['date']='2026-11-09';
check(!pav_dup_confirm_same_days($mainSheet,$extraDay),
    'Sheet with exclusive day must NOT be quick-discarded');
$differentHours=$repeated;
$differentHours['days'][0]['extra_hours']=3;
check(!pav_dup_confirm_same_days($mainSheet,$differentHours),
    'Sheet with different overtime must NOT be quick-discarded');
$otherPerson=$repeated;$otherPerson['name']='José Pereira';
check(!pav_dup_confirm_same_days($mainSheet,$otherPerson),
    'Different worker must NOT be quick-discarded');
$uncertain=$repeated;$uncertain['uncertainties']=['A data está ilegível'];
check(!pav_dup_confirm_same_days($mainSheet,$uncertain),
    'Uncertain sheet must NOT be quick-discarded');
$noDays=$repeated;$noDays['days']=[];
check(!pav_dup_confirm_same_days($mainSheet,$noDays),
    'Sheet without dates must NOT be quick-discarded');
echo "Pavibem duplicate checks: file identities, workers, and dates OK\n";
