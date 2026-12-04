<?php
declare(strict_types=1);
require __DIR__.'/../admin/app/pavibem_diarias.php';
function adm_now(): string {return '2026-11-09 12:00:00';}
function adm_db(): PDO {
    static $db;
    if($db)return $db;
    $db=new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $schemas=[
      "CREATE TABLE pavibem_projects(id INTEGER PRIMARY KEY,name TEXT)",
      "CREATE TABLE pavibem_workers(id INTEGER PRIMARY KEY,name TEXT,phone TEXT,pix TEXT,role_name TEXT,daily_rate REAL,active INTEGER)",
      "CREATE TABLE pavibem_project_workers(project_id INTEGER,worker_id INTEGER)",
      "CREATE TABLE pavibem_days(id INTEGER PRIMARY KEY,worker_id INTEGER,project_id INTEGER,work_date TEXT,day_type TEXT,fraction REAL,extra_hours REAL,extra_hour_rate REAL,note TEXT)",
      "CREATE TABLE pavibem_adjustments(id INTEGER PRIMARY KEY,worker_id INTEGER,project_id INTEGER,event_date TEXT,kind TEXT,amount REAL,reimbursable INTEGER)",
      "CREATE TABLE pavibem_payments(id INTEGER PRIMARY KEY,worker_id INTEGER,project_id INTEGER,period_start TEXT,paid_on TEXT,amount REAL)"
    ];
    foreach($schemas as $sql)$db->exec($sql);
    $db->exec("INSERT INTO pavibem_projects VALUES(1,'Obra teste')");
    $db->exec("INSERT INTO pavibem_workers VALUES(1,'Fernando','','','Pintor',200,1)");
    $db->exec("INSERT INTO pavibem_project_workers VALUES(1,1)");
    $rows=[
      [1,'2026-10-01','normal',1,13,25],
      [2,'2026-10-04','normal',1,0,null], // Domingo é automaticamente premium
      [3,'2026-10-12','holiday',1,0,null],
      [4,'2026-10-18','holiday',1,0,null], // Domingo + feriado NÃO quadruplica
    ];
    $ins=$db->prepare("INSERT INTO pavibem_days(id,worker_id,project_id,work_date,day_type,fraction,extra_hours,extra_hour_rate)
      VALUES(?,1,1,?,?,?,?,?)");
    foreach($rows as $r)$ins->execute($r);
    $db->exec("INSERT INTO pavibem_adjustments VALUES(1,1,1,'2026-10-10','advance',200,0)");
    $db->exec("INSERT INTO pavibem_adjustments VALUES(2,1,1,'2026-10-10','addition',100,1)");
    $db->exec("INSERT INTO pavibem_adjustments VALUES(3,1,1,'2026-10-10','discount',50,0)");
    $db->exec("INSERT INTO pavibem_payments VALUES(1,1,1,'2026-10-01','2026-11-05',150)");
    return $db;
}
function near(float $expected,float $actual,string $label): void {
    if(abs($expected-$actual)>0.01)throw new RuntimeException("$label: expected $expected, actual $actual");
}
$r=pav_live_report(1,'2026-10-01','2026-10-31');
if(count($r['workers'])!==1)throw new RuntimeException('Employee count incorrect');
$w=$r['workers'][0];
near(200,(float)$w['normal_total'],'Normal day');
near(1200,(float)$w['premium_total'],'Sundays/holidays 100%');
near(325,(float)$w['extra_total'],'Extra 13h × 25');
near(1825,(float)$w['gross'],'Gross');
near(350,(float)$w['paid_by_pavibem'],'Advance + payment made in November');
near(1425,(float)$w['net_due'],'Balance to pay');
near(1825,(float)$w['reimbursable'],'Reimbursement not reduced by advance/discount');
if($w['warnings'])throw new RuntimeException('Unexpected warnings');
echo "Pavibem financial calculation smoke OK\n";
