<?php
declare(strict_types=1);
define('COTATIVA_ROOT',dirname(__DIR__));
require __DIR__.'/../admin/app/pavibem_diarias.php';
require __DIR__.'/../admin/app/pavibem_batch.php';
function adm_db(): PDO
{
    static $db;
    if($db)return $db;
    $db=new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $db->exec("CREATE TABLE pavibem_projects(id INTEGER PRIMARY KEY,name TEXT)");
    $db->exec("CREATE TABLE pavibem_imports(id INTEGER PRIMARY KEY,project_id INT,reference_month TEXT,status TEXT)");
    $db->exec("INSERT INTO pavibem_projects VALUES(1,'Obra teste')");
    $types=array_merge(array_fill(0,35,'uploaded'),['processing'],array_fill(0,36,'analyzed'),
        array_fill(0,2,'approved'),array_fill(0,5,'error'),['discarded']);
    $st=$db->prepare("INSERT INTO pavibem_imports(project_id,reference_month,status) VALUES(1,'2026-10-01',?)");
    foreach($types as $t)$st->execute([$t]);
    return $db;
}
$s=pav_batch_stats(1,'2026-10');
$expected=['total'=>80,'uploaded'=>35,'processing'=>1,'analyzed'=>36,
    'approved'=>2,'error'=>5,'discarded'=>1,'queued'=>35,'completed'=>38,'pending'=>36];
foreach($expected as $k=>$count)if($s[$k]!==$count)
    throw new RuntimeException("Batch stats $k: expected $count, got ".$s[$k]);
echo "80-sheet batch statistics OK\n";
