<?php
declare(strict_types=1);

/**
 * Pavibem upload único (várias fichas selecionadas no browser)
 * Transferência em blocos de 1 MiB, independente dos limites post_max_size/max_file_uploads.
 * A análise é feita pela fila existente em pavibem_imports, com reserva atômica.
 */

function pav_batch_stats(int $projectId,string $month): array
{
    pav_require_project($projectId);
    [$start]=pav_month($month);
    $rows=pav_all("SELECT status,COUNT(*) AS qty FROM pavibem_imports
        WHERE project_id=? AND reference_month=? AND status<>'reset' GROUP BY status",[$projectId,$start]);
    $out=['total'=>0,'uploaded'=>0,'processing'=>0,'analyzed'=>0,'approved'=>0,'error'=>0,'discarded'=>0,
        'queued'=>0,'completed'=>0,'pending'=>0,'needs_review'=>0];
    foreach($rows as $r){
        $key=(string)$r['status'];$count=(int)$r['qty'];
        if(array_key_exists($key,$out))$out[$key]=$count;
        $out['total']+=$count;
    }
    $out['queued']=$out['uploaded'];
    $out['completed']=$out['analyzed']+$out['approved'];
    $out['pending']=$out['uploaded']+$out['processing'];
    $out['needs_review']=$out['analyzed'];
    return $out;
}
function pav_batch_upload_root(): string
{
    $root=COTATIVA_ROOT.'/storage/pavibem';
    if(!is_dir($root)&&!@mkdir($root,0750,true)&&!is_dir($root))
        throw new RuntimeException('Não foi possível criar o armazenamento privado da Pavibem.');
    $deny=$root.'/.htaccess';
    if(!is_file($deny) && @file_put_contents($deny,"Require all denied\nDeny from all\n")===false)
        throw new RuntimeException('Falha na proteção dos arquivos privados.');
    if(!is_readable($deny))throw new RuntimeException('Proteção dos arquivos não pôde ser verificada.');
    $dir=$root.'/chunks';
    if(!is_dir($dir)&&!@mkdir($dir,0750,true)&&!is_dir($dir))
        throw new RuntimeException('Área de transferência indisponível.');
    return $dir;
}
function pav_batch_store(string $staged,int $projectId,string $month,string $originalName): array
{
    [$start]=pav_month($month);
    $bytes=(int)filesize($staged);
    if($bytes<=0||$bytes>12*1024*1024)throw new RuntimeException('A ficha deve ter até 12 MB.');
    $finfo=new finfo(FILEINFO_MIME_TYPE);
    $mime=(string)$finfo->file($staged);
    $ext=['image/jpeg'=>'jpg','image/png'=>'png','application/pdf'=>'pdf'][$mime]??'';
    if($ext==='')throw new RuntimeException('Formato não permitido: envie JPG, PNG ou PDF.');
    $sha=hash_file('sha256',$staged);
    $existing=pav_one("SELECT id FROM pavibem_imports WHERE project_id=? AND file_sha256=?",[$projectId,$sha]);
    if($existing){
        return ['uploaded'=>0,'duplicates'=>1,'id'=>(int)$existing['id'],'status'=>'duplicate'];
    }

    $rel='storage/pavibem/imports/'.date('Y').'/'.date('m');
    $dir=COTATIVA_ROOT.'/'.$rel;
    if(!is_dir($dir)&&!@mkdir($dir,0750,true)&&!is_dir($dir))
        throw new RuntimeException('Pasta privada não pôde ser criada.');
    $target=$rel.'/'.bin2hex(random_bytes(20)).'.'.$ext;
    $abs=COTATIVA_ROOT.'/'.$target;
    if(!@rename($staged,$abs))throw new RuntimeException('Falha ao armazenar a ficha.');
    @chmod($abs,0640);
    try{
        adm_db()->prepare("INSERT INTO pavibem_imports
            (project_id,reference_month,original_name,storage_path,mime_type,file_sha256,status,created_at,updated_at)
            VALUES(?,?,?,?,?,?,'uploaded',NOW(),NOW())")->execute([
                $projectId,$start,mb_substr($originalName,0,255),$target,$mime,$sha
            ]);
        $id=(int)adm_db()->lastInsertId();
        adm_audit('pavibem_sheet_uploaded','pavibem_import',(string)$id,['project_id'=>$projectId]);
        return ['uploaded'=>1,'duplicates'=>0,'id'=>$id,'status'=>'uploaded'];
    }catch(Throwable $e){
        @unlink($abs);
        if(($e instanceof PDOException)&&($e->getCode()==='23000')){
            return ['uploaded'=>0,'duplicates'=>1,'status'=>'duplicate'];
        }
        throw $e;
    }
}
function pav_batch_chunk(array $request,array $files): array
{
    pav_access();
    $pid=(int)($request['project_id']??0);pav_require_project($pid);
    $month=(string)($request['month']??'');pav_month($month);
    $token=strtolower(trim((string)($request['upload_id']??'')));
    if(!preg_match('/^[a-f0-9]{32}$/',$token))throw new RuntimeException('Identificador de upload inválido.');
    $index=filter_var($request['chunk_index']??null,FILTER_VALIDATE_INT);
    $total=filter_var($request['chunk_total']??null,FILTER_VALIDATE_INT);
    $size=filter_var($request['file_size']??null,FILTER_VALIDATE_INT);
    $limit=1024*1024;
    if($index===false||$total===false||$size===false||
        $size<1||$size>12*1024*1024||$total!== (int)ceil($size/$limit)||
        $total<1||$total>12||$index<0||$index>=$total)
        throw new RuntimeException('Tamanho ou posição do bloco de upload inválido.');
    $name=mb_substr(trim((string)($request['file_name']??'')),0,255);
    if($name==='')$name='Ficha sem nome';
    $f=$files['chunk']??null;
    if(!is_array($f)||($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||
        !is_uploaded_file((string)($f['tmp_name']??'')))
        throw new RuntimeException('O bloco do arquivo não chegou ao servidor.');
    $actualSize=(int)($f['size']??0);
    $expectedSize=($index===$total-1)?($size-$index*$limit):$limit;
    if($actualSize!==$expectedSize)throw new RuntimeException('O bloco está incompleto; tente novamente.');
    $root=pav_batch_upload_root();
    $stem=$root.'/'.$token;
    $done=$stem.'.done.json';
    if(is_file($done)){
        $saved=json_decode((string)file_get_contents($done),true);
        if(is_array($saved)&&($saved['project_id']??0)===$pid &&
           ($saved['month']??'')===$month && ($saved['file_name']??'')===$name &&
           ($saved['file_size']??0)===$size)
            return (array)$saved['result'];
        throw new RuntimeException('Esse identificador já foi utilizado por outro arquivo.');
    }
    $lock=fopen($stem.'.lock','c+');
    if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Falha ao reservar transferência.');
    try{
        // Recheck after lock: duplicate requests to the last chunk must be idempotent.
        if(is_file($done)){
            $saved=json_decode((string)file_get_contents($done),true);
            if(is_array($saved)&&($saved['project_id']??0)===$pid &&
                ($saved['month']??'')===$month && ($saved['file_name']??'')===$name &&
                ($saved['file_size']??0)===$size) return (array)$saved['result'];
            throw new RuntimeException('Identificador de upload incompatível.');
        }
        $metaPath=$stem.'.meta.json';
        if($index===0&&!is_file($metaPath)){
            $meta=['project_id'=>$pid,'month'=>$month,'file_name'=>$name,'file_size'=>$size,'chunk_total'=>$total];
            if(@file_put_contents($metaPath,json_encode($meta))===false)
                throw new RuntimeException('Não foi possível iniciar transferência.');
        }
        $meta=json_decode((string)@file_get_contents($metaPath),true);
        if(!is_array($meta)||$meta['project_id']!==$pid||$meta['month']!==$month||
            $meta['file_name']!==$name||$meta['file_size']!==$size||$meta['chunk_total']!==$total)
            throw new RuntimeException('Sequência de transferência inválida.');
        $part=$stem.'.part';
        $handle=fopen($part,'c+b');
        if(!$handle)throw new RuntimeException('Não foi possível abrir arquivo temporário.');
        try{
            if(!flock($handle,LOCK_EX))throw new RuntimeException('Bloco em uso; tente novamente.');
            $current=(int)filesize($part);
            $offset=$index*$limit;
            $payload=file_get_contents((string)$f['tmp_name']);
            if($payload===false||strlen($payload)!==$expectedSize)
                throw new RuntimeException('Bloco do arquivo inválido.');
            if($current===$offset){
                if(fseek($handle,$offset)!==0||fwrite($handle,$payload)!==$expectedSize)
                    throw new RuntimeException('Falha ao gravar arquivo temporário.');
                fflush($handle);
            }elseif($current>=$offset+$expectedSize){
                fseek($handle,$offset);
                if(fread($handle,$expectedSize)!==$payload)
                    throw new RuntimeException('Bloco repetido não corresponde ao arquivo.');
            }else throw new RuntimeException('Blocos fora de ordem. Reinicie o arquivo se necessário.');
        }finally{flock($handle,LOCK_UN);fclose($handle);}
        if($index===$total-1){
            clearstatcache(true,$part);
            if(filesize($part)!==$size)throw new RuntimeException('O arquivo recebido não está completo.');
            $result=pav_batch_store($part,$pid,$month,$name);
            $marker=['project_id'=>$pid,'month'=>$month,'file_name'=>$name,'file_size'=>$size,'result'=>$result];
            @file_put_contents($done,json_encode($marker));
            @unlink($metaPath);
            return $result;
        }
        return ['uploaded'=>0,'duplicates'=>0,'status'=>'chunk','chunk_index'=>$index];
    }finally{
        flock($lock,LOCK_UN);fclose($lock);
    }
}
function pav_batch_cleanup(): void
{
    $dir=COTATIVA_ROOT.'/storage/pavibem/chunks';
    if(!is_dir($dir))return;
    foreach(glob($dir.'/*')?:[] as $path){
        if(!is_file($path))continue;
        $age=time()-(int)@filemtime($path);
        if($age>172800)@unlink($path);
    }
}
function pav_batch_recover(): void
{
    // A execução anterior pode ter sido interrompida após reservar um documento.
    adm_db()->exec("UPDATE pavibem_imports
        SET status=IF(attempts>=4,'error','uploaded'),
            ai_error='A análise anterior foi interrompida; o sistema preservou a ficha para revisão ou nova tentativa.',
            next_attempt_at=IF(attempts>=4,NULL,NOW()),updated_at=NOW()
        WHERE status='processing' AND started_at<DATE_SUB(NOW(),INTERVAL 8 MINUTE)");
}
function pav_batch_claim(?int $projectId=null,?string $month=null,?int $id=null): ?int
{
    pav_batch_recover();
    $conditions=["((status='uploaded' AND attempts<4) OR (status='error' AND attempts<4))",
      "(next_attempt_at IS NULL OR next_attempt_at<=NOW())"];
    $args=[];
    if($projectId!==null){$conditions[]='project_id=?';$args[]=$projectId;}
    if($month!==null){[$start]=pav_month($month);$conditions[]='reference_month=?';$args[]=$start;}
    if($id!==null){$conditions[]='id=?';$args[]=$id;}
    $sql='SELECT id FROM pavibem_imports WHERE '.implode(' AND ',$conditions).' ORDER BY id ASC LIMIT 5';
    foreach(pav_all($sql,$args) as $row){
        $key=(int)$row['id'];
        $st=adm_db()->prepare("UPDATE pavibem_imports SET status='processing',attempts=attempts+1,
            started_at=NOW(),ai_error=NULL,updated_at=NOW()
            WHERE id=? AND ((status='uploaded' AND attempts<4) OR (status='error' AND attempts<4))
              AND (next_attempt_at IS NULL OR next_attempt_at<=NOW())");
        $st->execute([$key]);
        if($st->rowCount()===1)return $key;
    }
    return null;
}
function pav_batch_process_next(?int $projectId=null,?string $month=null,?int $id=null): ?array
{
    // Only one Gemini vision request at a time, even when browser and central Worker overlap.
    $db=adm_db();
    $lock='cotativa_pavibem_vision_4293';
    $held=false;
    try{
        $st=$db->query("SELECT GET_LOCK(".$db->quote($lock).",0)");
        $held=(int)$st->fetchColumn()===1;
        if(!$held)return ['busy'=>true];
        $claimed=pav_batch_claim($projectId,$month,$id);
        if($claimed===null)return null;
        return pav_analyze_import($claimed,true);
    }finally{
        if($held){
            try{$db->query("SELECT RELEASE_LOCK(".$db->quote($lock).")");}catch(Throwable){}
        }
    }
}
