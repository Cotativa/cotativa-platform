<?php
declare(strict_types=1);

/**
 * Comparação LOCAL de fotografias Pavibem.
 * A nova foto da mesma folha tem SHA256 diferente, portanto um hash visual
 * é útil para sugerir PARES. Similaridade visual NÃO prova duplicidade,
 * nunca altera diárias ou status de importação.
 */
function pav_visual_supported(): bool
{
    return function_exists('imagecreatetruecolor') &&
        function_exists('imagecopyresampled') &&
        function_exists('imagecreatefromjpeg') &&
        function_exists('imagecreatefrompng');
}

function pav_visual_feature(\GdImage $img,float $x,float $y,float $width,float $height): string
{
    $w=imagesx($img);$h=imagesy($img);
    $thumb=imagecreatetruecolor(17,16);
    if(!$thumb)throw new RuntimeException('Imagem temporária indisponível.');
    imagecopyresampled($thumb,$img,0,0,
        max(0,(int)floor($x*$w)),max(0,(int)floor($y*$h)),
        17,16,max(1,(int)floor($width*$w)),max(1,(int)floor($height*$h)));
    $bits='';
    for($row=0;$row<16;$row++){
        for($col=0;$col<16;$col++){
            $a=imagecolorat($thumb,$col,$row);
            $b=imagecolorat($thumb,$col+1,$row);
            $lumA=(($a>>16)&255)*3+(($a>>8)&255)*6+($a&255);
            $lumB=(($b>>16)&255)*3+(($b>>8)&255)*6+($b&255);
            $bits.=($lumA>$lumB)?'1':'0';
        }
    }
    imagedestroy($thumb);
    $hex='';
    for($i=0;$i<256;$i+=4)$hex.=dechex(bindec(substr($bits,$i,4)));
    return $hex;
}

/** Apenas 2 miniaturas 17x16 de cada foto; não guarda imagem ou rosto no banco. */
function pav_visual_image_hash(array $sheet): array
{
    if(!pav_visual_supported())
        throw new RuntimeException('A extensão GD não está habilitada no servidor. Nenhuma foto foi alterada.');
    $mime=(string)($sheet['mime_type']??'');
    if(!in_array($mime,['image/jpeg','image/png'],true))return ['status'=>'unsupported'];
    $file=pav_import_path($sheet);
    if(filesize($file)>12*1024*1024)return ['status'=>'error'];
    $info=@getimagesize($file);
    if(!$info || (int)$info[0]<160||(int)$info[1]<160 ||
       (int)$info[0]*(int)$info[1]>24*1000000)return ['status'=>'error'];
    $image=$mime==='image/png'?@imagecreatefrompng($file):@imagecreatefromjpeg($file);
    if(!$image instanceof \GdImage)return ['status'=>'error'];
    try{
        if($mime==='image/jpeg' && function_exists('exif_read_data')){
            $exif=@exif_read_data($file,'IFD0',true,false);
            $orientation=(int)($exif['IFD0']['Orientation']??$exif['Orientation']??1);
            if(in_array($orientation,[3,6,8],true)){
                $degrees=match($orientation){3=>180,6=>270,8=>90};
                $rotated=imagerotate($image,$degrees,0);
                if($rotated instanceof \GdImage){
                    imagedestroy($image);$image=$rotated;
                }
            }
        }
        return ['status'=>'ready',
            'full_hash'=>pav_visual_feature($image,0.07,0.07,0.86,0.86),
            'center_hash'=>pav_visual_feature($image,0.20,0.17,0.60,0.66)];
    }finally{
        imagedestroy($image);
    }
}

function pav_visual_distance(string $a,string $b): int
{
    if(strlen($a)!==64||strlen($b)!==64)return 256;
    $weights=[0,1,1,2,1,2,2,3,1,2,2,3,2,3,3,4];
    $count=0;
    for($i=0;$i<64;$i++){
        $v=hexdec($a[$i])^hexdec($b[$i]);
        $count+=$weights[$v];
    }
    return $count;
}

function pav_visual_score(array $a,array $b): float
{
    if(($a['status']??'')!=='ready'||($b['status']??'')!=='ready')return 0;
    $all=pav_visual_distance((string)$a['full_hash'],(string)$b['full_hash']);
    $center=pav_visual_distance((string)$a['center_hash'],(string)$b['center_hash']);
    return round(100*(1-(0.40*$all+0.60*$center)/256),1);
}

function pav_visual_progress(int $projectId,string $month): array
{
    pav_access();pav_require_project($projectId);
    [,,$month]=pav_period_range($projectId,$month);
    $rows=pav_all("SELECT i.id,i.mime_type,i.file_sha256,
        f.status AS visual_status,f.file_sha256 AS visual_sha
        FROM pavibem_imports i
        LEFT JOIN pavibem_photo_signatures f ON f.import_id=i.id
        WHERE i.project_id=? AND i.reference_month=? AND i.status<>'reset'",
        [$projectId,$month.'-01']);
    $completed=0;$supported=0;
    foreach($rows as $row){
        if(in_array($row['mime_type'],['image/jpeg','image/png'],true))$supported++;
        if($row['visual_status']!==null &&
           hash_equals((string)$row['file_sha256'],(string)$row['visual_sha']))$completed++;
    }
    return ['total'=>count($rows),'completed'=>$completed,
        'pending'=>count($rows)-$completed,'supported_images'=>$supported,
        'gd_available'=>pav_visual_supported()];
}

/** Pequenos lotes síncronos, retomáveis ao reabrir a página. Sem chamada à IA. */
function pav_visual_scan_step(int $projectId,string $month,int $limit=3): array
{
    pav_access();pav_require_project($projectId);
    if(!pav_recovery_active($projectId))
        throw new RuntimeException('Inicie primeiro a recuperação dos dois envios.');
    if(!pav_visual_supported())
        throw new RuntimeException('A extensão GD não está disponível para comparação local de fotos.');
    [,,$month]=pav_period_range($projectId,$month);
    $limit=max(1,min(4,$limit));
    $queue=pav_all("SELECT i.* FROM pavibem_imports i
        LEFT JOIN pavibem_photo_signatures f ON f.import_id=i.id
        WHERE i.project_id=? AND i.reference_month=? AND i.status<>'reset'
          AND (f.import_id IS NULL OR f.file_sha256<>i.file_sha256)
        ORDER BY i.id LIMIT ".$limit,[$projectId,$month.'-01']);
    $db=adm_db();
    $save=$db->prepare("INSERT INTO pavibem_photo_signatures
        (import_id,project_id,file_sha256,status,full_hash,center_hash,created_at,updated_at)
        VALUES(?,?,?,?,?,?,NOW(),NOW())
        ON DUPLICATE KEY UPDATE project_id=VALUES(project_id),
          file_sha256=VALUES(file_sha256),status=VALUES(status),
          full_hash=VALUES(full_hash),center_hash=VALUES(center_hash),updated_at=NOW()");
    foreach($queue as $sheet){
        try{$feature=pav_visual_image_hash($sheet);}
        catch(Throwable){$feature=['status'=>'error'];}
        $save->execute([(int)$sheet['id'],$projectId,(string)$sheet['file_sha256'],
            $feature['status'],(string)($feature['full_hash']??''),
            (string)($feature['center_hash']??'')]);
    }
    $progress=pav_visual_progress($projectId,$month);
    $progress['step_processed']=count($queue);
    return $progress;
}

/**
 * Sugestões de dupla fotografia do MESMO nome (não comprovadas).
 * Para identidade ilegível, só exibe par se similaridade visual for extrema.
 * Não marca ninguém como repetido e não altera valores.
 */
function pav_visual_candidates(int $projectId,string $month,int $limit=60): array
{
    pav_access();pav_require_project($projectId);
    [,,$month]=pav_period_range($projectId,$month);
    $rows=pav_all("SELECT i.id,i.status,i.ai_json,
        f.status AS visual_status,f.full_hash,f.center_hash
        FROM pavibem_imports i
        JOIN pavibem_photo_signatures f ON f.import_id=i.id
          AND f.file_sha256=i.file_sha256 AND f.status='ready'
        WHERE i.project_id=? AND i.reference_month=? AND i.status<>'reset'",
        [$projectId,$month.'-01']);
    $all=[];$pending=[];
    foreach($rows as $row){
        $ai=json_decode((string)($row['ai_json']??''),true);
        $name=trim((string)($ai['name']??''));
        $row['name']=$name;
        $row['key']=pav_dup_name($name);
        $row['named']=pav_oneclick_valid_name($name);
        $all[]=$row;
        if($row['status']==='analyzed')$pending[]=$row;
    }
    $matches=[];
    foreach($pending as $candidate){
        $best=null;$bestScore=0;
        foreach($all as $reference){
            if((int)$candidate['id']===(int)$reference['id']||
               $reference['status']==='discarded')continue;
            if($reference['status']==='analyzed' &&
               (int)$reference['id']>(int)$candidate['id'])continue;
            $sameName=$candidate['named'] && $reference['named']
                && $candidate['key']===$reference['key'];
            $score=pav_visual_score([
                'status'=>'ready','full_hash'=>$candidate['full_hash'],
                'center_hash'=>$candidate['center_hash']
            ],[
                'status'=>'ready','full_hash'=>$reference['full_hash'],
                'center_hash'=>$reference['center_hash']
            ]);
            if(!$sameName && $score<97)continue;
            if($sameName && $score<50)continue;
            if($score>$bestScore){
                $bestScore=$score;$best=['photo_id'=>(int)$candidate['id'],
                    'reference_id'=>(int)$reference['id'],
                    'name'=>$candidate['name']?:'Nome da foto não identificado',
                    'score'=>$score,'identity_confirmed'=>$sameName,
                    'reference_status'=>(string)$reference['status']];
            }
        }
        if($best!==null)$matches[]=$best;
    }
    usort($matches,static fn(array $a,array $b):int=>$b['score']<=>$a['score']
        ?:($a['photo_id']<=>$b['photo_id']));
    return array_slice($matches,0,max(1,min(100,$limit)));
}


/**
 * Arquiva somente as duplas MARCADAS pelo administrador após ver as duas
 * fotografias. A semelhança automática nunca é considerada prova isolada.
 * Todo o histórico é reversível pelo recurso de recuperação já existente.
 */
function pav_visual_archive_confirmed(int $projectId,string $month,array $pairs,
    string $snapshot,string $confirm): array
{
    pav_access();pav_require_project($projectId);
    if(!pav_recovery_active($projectId))
        throw new RuntimeException('A recuperação deve estar ativa para arquivar imagens.');
    if($confirm!=='CONFIRMEI_MESMA_FOLHA')
        throw new RuntimeException('Confirmação visual das fotografias inválida.');
    if(!$pairs||count($pairs)>45)
        throw new RuntimeException('Marque ao menos uma fotografia, no máximo 45 por vez.');
    [$start,$end,$month]=pav_period_range($projectId,$month);
    if(pav_closing($projectId,$start,$end))
        throw new RuntimeException('Período fechado: nenhuma foto será arquivada.');
    $allowed=[];
    foreach(pav_visual_candidates($projectId,$month,100) as $match){
        if(!$match['identity_confirmed']||$match['score']<85)continue;
        $allowed[$match['photo_id'].':'.$match['reference_id']]=$match;
    }
    $chosen=[];$used=[];$references=[];
    foreach($pairs as $pair){
        $pair=trim((string)$pair);
        if(!preg_match('/^[1-9]\d*:[1-9]\d*$/',$pair)||!isset($allowed[$pair]))
            throw new RuntimeException('Um dos pares marcados não é elegível. Atualize a comparação visual.');
        [$id,$keeper]=array_map('intval',explode(':',$pair));
        if(isset($used[$id]))
            throw new RuntimeException('A mesma fotografia foi marcada mais de uma vez.');
        $used[$id]=true;$references[$keeper]=true;
        $chosen[]=['id'=>$id,'keep_id'=>$keeper];
    }
    foreach($used as $id=>$_)
        if(isset($references[$id]))
            throw new RuntimeException('A foto que será mantida não pode ser arquivada no mesmo lote.');
    $db=adm_db();$db->beginTransaction();$saved=[];
    try{
        $lock=$db->prepare("SELECT id FROM pavibem_projects WHERE id=? FOR UPDATE");
        $lock->execute([$projectId]);
        if(!$lock->fetchColumn())throw new RuntimeException('Obra não encontrada.');
        $raw=pav_all("SELECT * FROM pavibem_imports WHERE project_id=?
            AND reference_month=? AND status<>'reset' FOR UPDATE",[$projectId,$month.'-01']);
        $ledger=pav_all("SELECT d.*,w.name,w.phone,w.pix,w.role_name
            FROM pavibem_days d JOIN pavibem_workers w ON w.id=d.worker_id
            WHERE d.project_id=? AND d.work_date BETWEEN ? AND ? FOR UPDATE",
            [$projectId,$start,$end]);
        if(!hash_equals(pav_recovery_fingerprint($raw,$ledger,$start,$end),$snapshot))
            throw new RuntimeException('Os dados mudaram desde a comparação. Atualize a página antes de arquivar.');
        $byId=[];
        foreach($raw as $photo)$byId[(int)$photo['id']]=$photo;
        $record=$db->prepare("INSERT INTO pavibem_recovery_archives
            (project_id,reference_month,import_id,kept_import_id,ai_sha256,
             original_status,created_at,restored_at)
            VALUES(?,?,?,?,?,'analyzed',NOW(),NULL)
            ON DUPLICATE KEY UPDATE kept_import_id=VALUES(kept_import_id),
              ai_sha256=VALUES(ai_sha256),original_status='analyzed',
              created_at=NOW(),restored_at=NULL");
        $update=$db->prepare("UPDATE pavibem_imports SET status='discarded',
            updated_at=NOW() WHERE id=? AND project_id=? AND reference_month=?
            AND status='analyzed'");
        foreach($chosen as $pair){
            $id=$pair['id'];$keeper=$pair['keep_id'];
            if(!isset($byId[$id],$byId[$keeper]) ||
               (string)$byId[$id]['status']!=='analyzed' ||
               !in_array((string)$byId[$keeper]['status'],['approved','analyzed'],true))
                throw new RuntimeException('O par de fotografias mudou; nada foi arquivado.');
            if(pav_one("SELECT id FROM pavibem_days WHERE project_id=? AND import_id=? LIMIT 1",
                [$projectId,$id]))
                throw new RuntimeException('A fotografia #'.$id.' possui diárias vinculadas e não pode ser arquivada.');
            $record->execute([$projectId,$month.'-01',$id,$keeper,
                hash('sha256',(string)$byId[$id]['ai_json'])]);
            $update->execute([$id,$projectId,$month.'-01']);
            if($update->rowCount()!==1)
                throw new RuntimeException('O status de uma foto mudou. Nenhuma alteração foi concluída.');
            $saved[]=['id'=>$id,'kept_id'=>$keeper];
        }
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    adm_audit('pavibem_visual_photo_confirmed','pavibem_project',(string)$projectId,
        ['month'=>$month,'photos'=>$saved,'deleted_days'=>0]);
    return ['archived'=>count($saved),'pairs'=>$saved,'days_deleted'=>0];
}
