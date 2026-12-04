<?php
declare(strict_types=1);
define('COTATIVA_ROOT',(string)getenv('PAVIBEM_TEST_STORAGE'));
function pav_access(): void {}
function pav_require_project(int $id): array {
  if($id!==1)throw new RuntimeException('Projeto inválido.');
  return ['id'=>1];
}
function pav_month(string $month): array {
  $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$month.'-01');
  if(!$dt||$dt->format('Y-m')!==$month)throw new RuntimeException('Mês inválido.');
  return [$dt->format('Y-m-d'),$dt->format('Y-m-t'),$month];
}
function adm_db(): PDO {
  static $db;
  if($db)return $db;
  $path=COTATIVA_ROOT.'/test.sqlite';
  $db=new PDO('sqlite:'.$path);
  $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
  $db->sqliteCreateFunction('NOW',static fn()=>date('Y-m-d H:i:s'),0);
  $db->exec("CREATE TABLE IF NOT EXISTS pavibem_imports(
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER,reference_month TEXT,original_name TEXT,
    storage_path TEXT,mime_type TEXT,file_sha256 TEXT,status TEXT,
    created_at TEXT,updated_at TEXT,
    UNIQUE(project_id,file_sha256))");
  return $db;
}
function pav_one(string $sql,array $args=[]): ?array {
  $st=adm_db()->prepare($sql);$st->execute($args);
  $row=$st->fetch(PDO::FETCH_ASSOC);return $row?:null;
}
function adm_audit(mixed ...$args): void {}
require __DIR__.'/../admin/app/pavibem_batch.php';
header('Content-Type: application/json');
try{
 $result=pav_batch_chunk($_POST,$_FILES);
 echo json_encode(['ok'=>true,'result'=>$result],JSON_THROW_ON_ERROR);
}catch(Throwable $e){
 http_response_code(400);
 echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_THROW_ON_ERROR);
}
