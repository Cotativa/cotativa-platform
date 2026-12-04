<?php

declare(strict_types=1);

/**
 * Execute the REAL backup/apply/rollback functions in an isolated /tmp tree.
 * All DB statements are intercepted in an in-memory fake; no network/real DB.
 * The changed bytes are read from a synthetic commit-pinned ZIP fixture.
 */
final class SyntheticDeployStore
{
    public array $backups=[];
    public array $files=[];
    public array $events=[];
    public array $rolledBack=[];
    public function prepare(string $sql):SyntheticDeployStatement
    {
        return new SyntheticDeployStatement($this,$sql);
    }
}
final class SyntheticDeployStatement
{
    private array $params=[];
    public function __construct(private SyntheticDeployStore $db,private string $sql){}
    public function execute(array $params=[]):bool
    {
        $this->params=$params;
        if(str_contains($this->sql,'INSERT INTO deploy_backups')){
            $this->db->backups[]=[
                'id'=>count($this->db->backups)+1,'run_id'=>(int)$params[0],
                'path'=>(string)$params[1],'backup_path'=>$params[2],
                'existed_before'=>(int)$params[3],'sha256'=>(string)$params[4],
            ];
        } elseif(str_contains($this->sql,'INSERT INTO deploy_files')){
            $this->db->files[]=[
                'run_id'=>(int)$params[0],'path'=>(string)$params[1],
                'before_sha256'=>(string)$params[2],
                'after_sha256'=>(string)$params[3],
                'status'=>(string)$params[4],
            ];
        } elseif(str_contains($this->sql,'INSERT INTO deploy_events')){
            $this->db->events[]=$params;
        } elseif(str_contains($this->sql,'SELECT * FROM deploy_backups WHERE run_id=')){
            // Read-only query: fetchAll() returns the in-memory snapshots.
        } elseif(str_contains($this->sql,'UPDATE deploy_runs SET rolled_back_at')){
            $this->db->rolledBack[]=(int)$params[0];
        } else {
            throw new RuntimeException('Synthetic statement not modeled: '.$this->sql);
        }
        return true;
    }
    public function fetchAll():array
    {
        if(!str_contains($this->sql,'SELECT * FROM deploy_backups WHERE run_id=')){
            throw new RuntimeException('Synthetic query not modeled');
        }
        $rows=array_values(array_filter($this->db->backups,
            fn(array $item)=>$item['run_id']===(int)($this->params[0]??0)
        ));
        return array_reverse($rows);
    }
}
$fake=new SyntheticDeployStore();
function adm_db():SyntheticDeployStore
{
    global $fake;
    return $fake;
}
$root=sys_get_temp_dir().'/cotativa_rollback_'.bin2hex(random_bytes(8));
if(!mkdir($root.'/admin/app',0700,true) || !mkdir($root.'/storage/deploy/staging/901/admin/app',0700,true)){
    throw new RuntimeException('Cannot initialize temporary rollback fixture');
}
define('COTATIVA_ROOT',$root);
require dirname(__DIR__).'/admin/app/deploy_center.php';

function rb_assert(bool $value,string $message):void
{
    if(!$value)throw new RuntimeException('PUBLIC_ROLLBACK_SMOKE: '.$message);
}
function rb_write(string $path,string $value):void
{
    $dir=dirname($path);
    if(!is_dir($dir) && !mkdir($dir,0700,true)){
        throw new RuntimeException('Could not create temporary test path');
    }
    if(file_put_contents($path,$value)===false){
        throw new RuntimeException('Could not write temporary test fixture');
    }
}

$origin="<?php\n echo 'before';\n";
$changed="<?php\n echo 'after';\n";
$new="<?php\n echo 'new';\n";
$oldPath=$root.'/admin/app/original.php';
$newPath=$root.'/admin/app/added.php';
$failPath=$root.'/admin/app/broken.php';
$stage=$root.'/storage/deploy/staging/901';
rb_write($oldPath,$origin);

$tmp=tempnam($root,'synthetic_archive_');
if(!is_string($tmp))throw new RuntimeException('Cannot create ZIP fixture');
$zip=new ZipArchive();
$sha=str_repeat('a',40);
$prefix='cotativa-platform-'.substr($sha,0,12).'/';

try {
    rb_assert($zip->open($tmp,ZipArchive::CREATE|ZipArchive::OVERWRITE)===true,
        'Failed to create synthetic ZIP');
    $zip->addEmptyDir($prefix);
    $zip->addFromString($prefix.'admin/app/original.php',$changed);
    $zip->addFromString($prefix.'admin/app/added.php',$new);
    rb_assert($zip->close(),'Cannot close synthetic ZIP');
    $read=new ZipArchive();
    rb_assert($read->open($tmp)===true,'Cannot open synthetic ZIP');
    $archive=['zip'=>$read,'prefix'=>adm_deploy_public_archive_root($read,$sha),'file'=>$tmp];
    foreach(['admin/app/original.php'=>$changed,'admin/app/added.php'=>$new] as $name=>$contents){
        $bytes=adm_deploy_public_archive_file(
            $archive,$name,adm_deploy_git_blob_sha($contents),hash('sha256',$contents)
        );
        rb_write($stage.'/'.$name,$bytes);
        rb_assert(adm_deploy_lint_file($stage.'/'.$name)['ok'],
            'Staged synthetic PHP failed lint');
    }
    adm_deploy_public_archive_close($archive);
    rb_assert(!file_exists($tmp),'Temporary source ZIP must be removed');

    $items=[['path'=>'admin/app/original.php'],['path'=>'admin/app/added.php']];
    $written=adm_deploy_apply_staged(901,$items,$stage);
    rb_assert($written===2,'Expected two real changed-file operations');
    rb_assert(file_get_contents($oldPath)===$changed,'Changed file was not installed');
    rb_assert(file_get_contents($newPath)===$new,'New file was not installed');
    rb_assert(count($fake->backups)===2,'Every modified file must be backed up');
    rb_assert($fake->backups[0]['sha256']===hash('sha256',$origin),
        'Original file backup digest is incorrect');
    rb_assert($fake->backups[1]['existed_before']===0,
        'New files must be recorded as absent before deployment');
    rb_assert(file_get_contents($root.'/'.$fake->backups[0]['backup_path'])===$origin,
        'Original contents were not backed up');
    rb_assert(count($fake->files)===2,'Applied files must be tracked');

    $rollback=adm_deploy_rollback_run(901,902);
    rb_assert($rollback['files']===2,'Rollback should restore two file states');
    rb_assert(file_get_contents($oldPath)===$origin,'Original file not restored');
    rb_assert(!file_exists($newPath),'New file not deleted by rollback');
    rb_assert(in_array(901,$fake->rolledBack,true),'Rollback run was not recorded');

    // Induce a controlled partial apply, then invoke the exact rollback routine.
    $stage2=$root.'/storage/deploy/staging/903';
    rb_write($stage2.'/admin/app/original.php',$changed);
    $blocked=false;
    try {
        adm_deploy_apply_staged(903,[
            ['path'=>'admin/app/original.php'],
            ['path'=>'admin/app/broken.php'], // Absent from stage by design.
        ],$stage2);
    } catch(RuntimeException $e) {
        $blocked=str_contains($e->getMessage(),'Arquivo ausente no staging');
    }
    rb_assert($blocked,'Partial apply must stop on a missing staged file');
    rb_assert(file_get_contents($oldPath)===$changed,'Fault fixture did not apply first change');
    $partial=adm_deploy_rollback_run(903,903);
    rb_assert($partial['files']===1,'Partial apply must have one backup to restore');
    rb_assert(file_get_contents($oldPath)===$origin,
        'Rollback after partial apply must restore original contents');

    echo "PUBLIC_DEPLOY_BACKUP_ROLLBACK_SMOKE_OK applied=2 restored=2 partial=1\n";
}finally{
    // Only the isolated /tmp fixture created by this test is cleaned.
    $walk=function(string $dir)use(&$walk):void{
        if(!is_dir($dir))return;
        foreach(scandir($dir)?:[] as $item){
            if($item==='.'||$item==='..')continue;
            $path=$dir.'/'.$item;
            if(is_dir($path)&&!is_link($path))$walk($path);
            else @unlink($path);
        }
        @rmdir($dir);
    };
    $walk($root);
}
