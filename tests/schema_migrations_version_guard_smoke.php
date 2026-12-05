<?php
declare(strict_types=1);
const COTATIVA_ADMIN_VERSION='4.29.97';
const COTATIVA_SCHEMA_VERSION='4.29.96';
class AuditSchemaStmt {
    private string $value;
    public function __construct(string $value){$this->value=$value;}
    public function execute(array $args=[]):bool{return true;}
    public function fetchColumn():string{return $this->value;}
}
class AuditSchemaDb {
    public int $prepared=0;
    public int $executedDDL=0;
    public string $marker='4.29.96';
    public function prepare(string $sql): AuditSchemaStmt{
        if(!str_contains($sql,'cotativa_schema_version'))throw new RuntimeException('Unexpected schema query');
        $this->prepared++;
        return new AuditSchemaStmt($this->marker);
    }
    public function exec(string $sql):int{$this->executedDDL++;throw new RuntimeException('DDL ran on current schema');}
    public function query(string $sql):never{throw new RuntimeException('No lock needed for current schema');}
}
function adm_db(): AuditSchemaDb {static $db=null;return $db??=new AuditSchemaDb();}
function adm_user():?array{return ['id'=>1,'role'=>'administrator'];}
require dirname(__DIR__).'/admin/app/migrations.php';
if(!adm_schema_is_current(adm_db()))throw new RuntimeException('Version marker not recognized');
adm_run_migrations();
adm_run_migrations();
if(adm_db()->prepared!==2||adm_db()->executedDDL!==0)throw new RuntimeException('Schema gate did not skip expensive SQL');
$admin=(string)file_get_contents(dirname(__DIR__).'/admin/index.php');
$auth=strpos($admin,'adm_require_auth();');
$migration=strpos($admin,'adm_run_migrations();');
if($auth===false||$migration===false||$auth>=$migration){
    throw new RuntimeException('Admin migration still occurs before authentication');
}
$migrations=(string)file_get_contents(dirname(__DIR__).'/admin/app/migrations.php');
if(strpos($migrations,"adm_set_setting('cotativa_schema_version'")<
    strpos($migrations,"adm_set_setting('app_version'")){
    throw new RuntimeException('Schema version marker must be last');
}
echo "SCHEMA_MIGRATIONS_VERSION_GUARD_OK no_ddl_when_current=1 auth_first=1\n";
