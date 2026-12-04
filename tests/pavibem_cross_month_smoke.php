<?php
declare(strict_types=1);
require __DIR__.'/../admin/app/pavibem_diarias.php';
require __DIR__.'/../admin/app/pavibem_calendar.php';
function adm_now(): string { return '2026-11-09 21:00:00'; }
function adm_db(): PDO
{
    static $db=null;
    if($db!==null)return $db;
    $db=new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $tables=[
      "CREATE TABLE pavibem_projects(id INTEGER PRIMARY KEY,name TEXT,contractor TEXT)",
      "CREATE TABLE pavibem_periods(project_id INT,reference_month TEXT,period_start TEXT,period_end TEXT)",
      "CREATE TABLE pavibem_workers(id INT PRIMARY KEY,name TEXT,phone TEXT,pix TEXT,role_name TEXT,daily_rate REAL,active INT)",
      "CREATE TABLE pavibem_project_workers(project_id INT,worker_id INT)",
      "CREATE TABLE pavibem_days(id INT,worker_id INT,project_id INT,work_date TEXT,day_type TEXT,fraction REAL,extra_hours REAL,extra_hour_rate REAL,note TEXT)",
      "CREATE TABLE pavibem_adjustments(id INT,worker_id INT,project_id INT,event_date TEXT,kind TEXT,amount REAL,reimbursable INT)",
      "CREATE TABLE pavibem_payments(id INT,worker_id INT,project_id INT,period_start TEXT,paid_on TEXT,amount REAL)",
      "CREATE TABLE pavibem_closings(id INT,project_id INT,period_start TEXT,period_end TEXT,status TEXT,snapshot_json TEXT,closed_at TEXT)"
    ];
    foreach($tables as $s)$db->exec($s);
    $db->exec("INSERT INTO pavibem_projects VALUES(1,'1114','Macor')");
    $db->exec("INSERT INTO pavibem_periods VALUES(1,'2026-11-01','2026-10-01','2026-11-04')");
    $db->exec("INSERT INTO pavibem_workers VALUES(1,'Funcionario teste','','','Pintor',200,1)");
    $db->exec("INSERT INTO pavibem_project_workers VALUES(1,1)");
    $rows=[
       [1,'2026-10-04','normal',1,0,null],  // Sunday automatically premium
       [2,'2026-10-12','normal',1,0,null],  // Holiday automatically premium
       [3,'2026-11-01','normal',1,0,null],  // Sunday of second month
       [4,'2026-11-02','normal',1,0,null],  // Finados in second month
       [5,'2026-11-03','normal',1,5,25],   // Normal day with paid extras
       [6,'2026-11-04','absence',0,0,null] // Absence on final day
    ];
    $stmt=$db->prepare("INSERT INTO pavibem_days(id,worker_id,project_id,work_date,day_type,fraction,extra_hours,extra_hour_rate)
      VALUES(?,1,1,?,?,?,?,?)");
    foreach($rows as $r)$stmt->execute($r);
    $db->exec("INSERT INTO pavibem_adjustments VALUES(1,1,1,'2026-10-10','advance',100,0)");
    $db->exec("INSERT INTO pavibem_payments VALUES(1,1,1,'2026-11-01','2026-11-09',150)");
    return $db;
}
function check(bool $ok,string $msg): void {if(!$ok)throw new RuntimeException($msg);}
function near(float $actual,float $expected,string $msg): void {check(abs($actual-$expected)<0.001,$msg.': '.$actual.' instead of '.$expected);}
[$start,$end,$month]=pav_period_range(1,'2026-11');
check($start==='2026-10-01'&&$end==='2026-11-04'&&$month==='2026-11','Cross-month range');
check(pav_period_reference_date(1,$start,$end)==='2026-11-01','November photo-batch competence');
$days=pav_period_special_days($start,$end);
check(count($days)===7,'Exactly five Sundays and two holidays between 01/10 and 04/11');
$dates=array_column($days,'date');
check($dates===['2026-10-04','2026-10-11','2026-10-12','2026-10-18','2026-10-25','2026-11-01','2026-11-02'],'Special date list');
check(pav_day_meta('2026-10-12','normal')['premium']===true,'12 Oct holiday must be premium');
check(pav_day_meta('2026-11-02','normal')['premium']===true,'2 Nov holiday must be premium');
check(pav_day_meta('2026-10-28','normal')['premium']===false,'28 Oct public-service optional date not auto holiday');
check(pav_day_meta('2026-11-15','normal')['premium']===true,'Holiday on Sunday must be premium only once');
check(pav_day_meta('2026-10-04','absence')['premium']===true,'Sunday is highlighted even on absence');
$r=pav_live_report(1,$start,$end);
check(count($r['workers'])===1,'Worker included');
$w=$r['workers'][0];
near((float)$w['normal_days'],1,'Normal days');
near((float)$w['premium_days'],4,'Premium work days');
near((float)$w['normal_total'],200,'Normal pay');
near((float)$w['premium_total'],1600,'Four double-rate days');
near((float)$w['extra_total'],125,'Five extra hours × R$25');
near((float)$w['gross'],1925,'Cross-month gross');
near((float)$w['paid_by_pavibem'],250,'Advance + November payment tied to reference month');
near((float)$w['net_due'],1675,'Remaining due');
near((float)$w['reimbursable'],1925,'Reimbursable not reduced by advance/payment');
echo "Pavibem 01/10–04/11: Sundays, holidays, absence and November payments OK\n";
