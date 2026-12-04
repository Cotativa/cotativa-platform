<?php

declare(strict_types=1);

/**
 * Cotativa Social Media Hub v1
 *
 * Google Drive = acervo/entrada.
 * HostGator = inbox + cache operacional.
 * Banco = memória de uso, origem e disponibilidade.
 *
 * O Drive usa a conta de serviço já protegida no Search Console.
 * Cada workspace aponta para uma pasta compartilhada explicitamente com essa conta.
 */

function adm_social_media_root(int $workspaceId): string
{
    $workspace=adm_social_workspace($workspaceId);
    if(!$workspace) throw new RuntimeException('Workspace social inválido.');
    $slug=preg_replace('/[^a-z0-9_-]+/','-',strtolower((string)$workspace['slug']));
    $root=COTATIVA_ROOT.'/storage/social/'.$slug;
    foreach([$root,$root.'/inbox',$root.'/uploads',$root.'/drive-cache',$root.'/processed',$root.'/thumbs',$root.'/trash'] as $dir){
        if(!is_dir($dir) && !@mkdir($dir,0755,true) && !is_dir($dir)) throw new RuntimeException('Não foi possível criar '.$dir);
    }
    return $root;
}

function adm_social_media_relative_path(string $absolute): string
{
    $root=rtrim(str_replace('\\','/',COTATIVA_ROOT),'/').'/';
    $path=str_replace('\\','/',$absolute);
    if(!str_starts_with($path,$root)) throw new RuntimeException('Arquivo fora da raiz Cotativa.');
    return substr($path,strlen($root));
}

function adm_social_media_safe_name(string $name): string
{
    $name=basename(str_replace(["\0","\r","\n"],'',$name));
    $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
    $base=pathinfo($name,PATHINFO_FILENAME);
    if(function_exists('iconv')){
        $x=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$base);
        if(is_string($x)&&$x!=='') $base=$x;
    }
    $base=trim((string)preg_replace('/[^A-Za-z0-9._-]+/','-',$base),'-_.');
    if($base==='') $base='midia';
    return substr($base,0,140).($ext!==''?'.'.preg_replace('/[^a-z0-9]+/','',$ext):'');
}

function adm_social_media_type_from_mime(string $mime): string
{
    $mime=strtolower(trim($mime));
    if(str_starts_with($mime,'image/')) return 'image';
    if(str_starts_with($mime,'video/')) return 'video';
    return 'other';
}

function adm_social_media_allowed_mime(string $mime): bool
{
    return adm_social_media_type_from_mime($mime)!=='other';
}

function adm_social_media_source(int $workspaceId,string $type): array
{
    $empty=['workspace_id'=>$workspaceId,'source_type'=>$type,'enabled'=>0,'config'=>[],'last_sync_at'=>null,'last_error'=>null];
    if(!adm_table_exists('social_media_sources')) return $empty;
    $st=adm_db()->prepare('SELECT * FROM social_media_sources WHERE workspace_id=? AND source_type=? LIMIT 1');
    $st->execute([$workspaceId,$type]);$r=$st->fetch();
    if(!$r) return $empty;
    $cfg=json_decode((string)($r['config_json']??'{}'),true);
    $r['config']=is_array($cfg)?$cfg:[];
    return array_merge($empty,$r);
}

function adm_social_media_source_save(int $workspaceId,string $type,bool $enabled,array $config): void
{
    if(!adm_social_workspace($workspaceId)) throw new RuntimeException('Workspace social inválido.');
    if(!in_array($type,['drive','hostgator','upload'],true)) throw new RuntimeException('Origem de mídia inválida.');
    $sql="INSERT INTO social_media_sources(workspace_id,source_type,enabled,config_json,created_at,updated_at)
          VALUES(?,?,?,?,NOW(),NOW())
          ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),config_json=VALUES(config_json),updated_at=NOW()";
    adm_db()->prepare($sql)->execute([$workspaceId,$type,$enabled?1:0,json_encode($config,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
}

function adm_social_media_drive_folder_id(string $value): string
{
    $value=trim($value);
    if($value==='') return '';
    if(preg_match('~/folders/([A-Za-z0-9_-]+)~',$value,$m)) return $m[1];
    if(preg_match('/[?&]id=([A-Za-z0-9_-]+)/',$value,$m)) return $m[1];
    if(preg_match('/^[A-Za-z0-9_-]{10,}$/',$value)) return $value;
    throw new RuntimeException('Cole a URL da pasta do Google Drive ou o ID da pasta.');
}

function adm_social_media_service_account(): array
{
    if(!function_exists('adm_sc_data')) throw new RuntimeException('Search Console não carregado.');
    $d=adm_sc_data();
    $sa=$d['secret']['service_account']??[];
    if(!is_array($sa)||empty($sa['client_email'])||empty($sa['private_key'])) {
        throw new RuntimeException('A conta de serviço do Google ainda não está configurada no Search Console.');
    }
    return $sa;
}

function adm_social_media_service_email(): string
{
    try{return trim((string)(adm_social_media_service_account()['client_email']??''));}catch(Throwable){return '';}
}

function adm_social_media_drive_token(): string
{
    static $cache=['token'=>'','expires'=>0];
    if($cache['token']!=='' && $cache['expires']>time()+60) return $cache['token'];

    $sa=adm_social_media_service_account();
    $iat=time();$tokenUrl=(string)($sa['token_uri']??'https://oauth2.googleapis.com/token');
    $header=adm_sc_b64url((string)json_encode(['alg'=>'RS256','typ'=>'JWT'],JSON_UNESCAPED_SLASHES));
    $claims=adm_sc_b64url((string)json_encode([
        'iss'=>(string)$sa['client_email'],
        'scope'=>'https://www.googleapis.com/auth/drive.readonly',
        'aud'=>$tokenUrl,
        'iat'=>$iat,
        'exp'=>$iat+3600,
    ],JSON_UNESCAPED_SLASHES));
    $unsigned=$header.'.'.$claims;$signature='';
    if(!openssl_sign($unsigned,$signature,(string)$sa['private_key'],OPENSSL_ALGO_SHA256)) throw new RuntimeException('Não foi possível assinar o JWT do Google Drive.');
    $assertion=$unsigned.'.'.adm_sc_b64url($signature);
    $t=adm_sc_token_post(['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$assertion],$tokenUrl);
    $token=(string)($t['access_token']??'');
    if($token==='') throw new RuntimeException('Google Drive não retornou access token.');
    $cache=['token'=>$token,'expires'=>time()+max(300,(int)($t['expires_in']??3600)-60)];
    return $token;
}

function adm_social_media_drive_json(string $url,string $token): array
{
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>3,
        CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>45,CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json'],
    ]);
    $body=curl_exec($ch);$err=(string)curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($body===false) throw new RuntimeException('Google Drive: '.$err);
    $j=json_decode((string)$body,true);if(!is_array($j))$j=[];
    if($code<200||$code>=300) throw new RuntimeException('Google Drive: '.(string)($j['error']['message']??('HTTP '.$code)));
    return $j;
}

function adm_social_media_drive_list_folder(string $folderId,string $token,int $depth=0): array
{
    if($depth>4) return [];
    $all=[];$pageToken='';
    do{
        $params=[
            'q'=>"'".$folderId."' in parents and trashed=false",
            'spaces'=>'drive',
            'pageSize'=>1000,
            'fields'=>'nextPageToken,files(id,name,mimeType,size,md5Checksum,modifiedTime,createdTime,imageMediaMetadata,videoMediaMetadata)',
            'supportsAllDrives'=>'true',
            'includeItemsFromAllDrives'=>'true',
        ];
        if($pageToken!=='')$params['pageToken']=$pageToken;
        $j=adm_social_media_drive_json('https://www.googleapis.com/drive/v3/files?'.http_build_query($params),$token);
        foreach(($j['files']??[]) as $f){
            if(!is_array($f)) continue;
            if((string)($f['mimeType']??'')==='application/vnd.google-apps.folder'){
                $all=array_merge($all,adm_social_media_drive_list_folder((string)$f['id'],$token,$depth+1));
                continue;
            }
            if(adm_social_media_allowed_mime((string)($f['mimeType']??''))) $all[]=$f;
        }
        $pageToken=(string)($j['nextPageToken']??'');
    }while($pageToken!=='');
    return $all;
}

function adm_social_media_upsert_drive(int $workspaceId,array $f): int
{
    $id=trim((string)($f['id']??''));if($id==='') return 0;
    $mime=(string)($f['mimeType']??'application/octet-stream');
    if(!adm_social_media_allowed_mime($mime)) return 0;
    $type=adm_social_media_type_from_mime($mime);
    $size=max(0,(int)($f['size']??0));
    $width=(int)($f['imageMediaMetadata']['width']??$f['videoMediaMetadata']['width']??0);
    $height=(int)($f['imageMediaMetadata']['height']??$f['videoMediaMetadata']['height']??0);
    $duration=max(0,(int)($f['videoMediaMetadata']['durationMillis']??0));
    $sourceHash=(string)($f['md5Checksum']??'');
    $meta=[
        'drive_created_at'=>$f['createdTime']??null,
        'drive_modified_at'=>$f['modifiedTime']??null,
        'md5'=>$sourceHash?:null,
    ];

    // Se o arquivo mudou no Drive, invalida o cache local para nunca publicar uma versão antiga.
    $st=adm_db()->prepare("SELECT id,source_hash,local_path FROM social_media_assets WHERE workspace_id=? AND source_type='drive' AND source_key=? LIMIT 1");
    $st->execute([$workspaceId,$id]);$existing=$st->fetch();
    if($existing && $sourceHash!=='' && (string)($existing['source_hash']??'')!=='' && !hash_equals((string)$existing['source_hash'],$sourceHash)){
        $rel=trim((string)($existing['local_path']??''));
        if($rel!==''){
            $abs=COTATIVA_ROOT.'/'.ltrim(str_replace('\\','/',$rel),'/');
            $real=realpath($abs);$root=realpath(adm_social_media_root($workspaceId));
            if($real&&$root&&str_starts_with(str_replace('\\','/',$real),str_replace('\\','/',$root).'/')) @unlink($real);
        }
        adm_db()->prepare('UPDATE social_media_assets SET local_path=NULL,content_hash=NULL,cached_at=NULL WHERE id=?')->execute([(int)$existing['id']]);
    }

    $sql="INSERT INTO social_media_assets(workspace_id,source_type,source_key,original_name,mime_type,media_type,file_size,width,height,duration_ms,source_hash,status,analysis_status,eligible_channels_json,meta_json,first_seen_at,last_sync_at,created_at,updated_at)
          VALUES(?,'drive',?,?,?,?,?,?,?,?,?,'ready','pending',?,?,NOW(),NOW(),NOW(),NOW())
          ON DUPLICATE KEY UPDATE original_name=VALUES(original_name),mime_type=VALUES(mime_type),media_type=VALUES(media_type),
          file_size=VALUES(file_size),width=VALUES(width),height=VALUES(height),duration_ms=VALUES(duration_ms),source_hash=VALUES(source_hash),
          status=IF(status='archived','ready',status),meta_json=VALUES(meta_json),last_sync_at=NOW(),updated_at=NOW()";
    $eligible=$type==='image'?['instagram','facebook']:['instagram','facebook','youtube'];
    adm_db()->prepare($sql)->execute([
        $workspaceId,$id,(string)($f['name']??('drive-'.$id)),$mime,$type,$size,$width?:null,$height?:null,$duration?:null,
        $sourceHash,json_encode($eligible,JSON_UNESCAPED_UNICODE),json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)
    ]);
    $st=adm_db()->prepare("SELECT id FROM social_media_assets WHERE workspace_id=? AND source_type='drive' AND source_key=? LIMIT 1");
    $st->execute([$workspaceId,$id]);return (int)$st->fetchColumn();
}

function adm_social_media_drive_sync(int $workspaceId): array
{
    $src=adm_social_media_source($workspaceId,'drive');
    $folderId=trim((string)($src['config']['folder_id']??''));
    if($folderId==='') throw new RuntimeException('Configure a pasta do Google Drive deste workspace.');
    $token=adm_social_media_drive_token();
    $files=adm_social_media_drive_list_folder($folderId,$token);
    $count=0;$seen=[];
    foreach($files as $f){
        $assetId=adm_social_media_upsert_drive($workspaceId,$f);
        if($assetId>0){$count++;$seen[]=(string)$f['id'];}
    }

    // Arquivos removidos da pasta deixam de ser candidatos, sem apagar histórico/uso.
    $st=adm_db()->prepare("SELECT id,source_key,status FROM social_media_assets WHERE workspace_id=? AND source_type='drive'");
    $st->execute([$workspaceId]);
    $seenMap=array_fill_keys($seen,true);
    foreach($st->fetchAll()?:[] as $row){
        if(!isset($seenMap[(string)$row['source_key']]) && (string)$row['status']!=='archived'){
            adm_db()->prepare("UPDATE social_media_assets SET status='archived',updated_at=NOW() WHERE id=?")->execute([(int)$row['id']]);
        }
    }

    adm_db()->prepare("UPDATE social_media_sources SET last_sync_at=NOW(),last_error=NULL,updated_at=NOW() WHERE workspace_id=? AND source_type='drive'")->execute([$workspaceId]);
    adm_audit('social_drive_synced','social_workspace',(string)$workspaceId,['files'=>$count,'folder_id'=>$folderId]);
    return ['files'=>$count];
}

function adm_social_media_register_local(int $workspaceId,string $absolute,string $sourceType='hostgator',?string $sourceKey=null): int
{
    $real=realpath($absolute);
    if($real===false||!is_file($real)) return 0;
    $root=realpath(adm_social_media_root($workspaceId));
    if($root===false||!str_starts_with(str_replace('\\','/',$real),str_replace('\\','/',$root).'/')) throw new RuntimeException('Arquivo local fora do workspace social.');

    $finfo=new finfo(FILEINFO_MIME_TYPE);$mime=(string)$finfo->file($real);
    if(!adm_social_media_allowed_mime($mime)) return 0;
    $mediaType=adm_social_media_type_from_mime($mime);
    $hash=hash_file('sha256',$real)?:'';
    $size=filesize($real)?:0;$width=null;$height=null;
    if($mediaType==='image'){
        $dim=@getimagesize($real);
        if(is_array($dim)){$width=(int)($dim[0]??0)?:null;$height=(int)($dim[1]??0)?:null;}
    }
    $rel=adm_social_media_relative_path($real);
    // Conteúdo é a identidade do arquivo local: renomear não cria duplicata e substituir
    // um arquivo pelo mesmo nome cria um novo ativo real.
    $sourceKey=$sourceKey?:($hash!==''?'sha256:'.$hash:$rel);
    $eligible=$mediaType==='image'?['instagram','facebook']:['instagram','facebook','youtube'];

    $sql="INSERT INTO social_media_assets(workspace_id,source_type,source_key,original_name,mime_type,media_type,file_size,width,height,content_hash,local_path,status,analysis_status,eligible_channels_json,first_seen_at,last_sync_at,created_at,updated_at)
          VALUES(?,?,?,?,?,?,?,?,?,?,?,'ready','pending',?,NOW(),NOW(),NOW(),NOW())
          ON DUPLICATE KEY UPDATE original_name=VALUES(original_name),mime_type=VALUES(mime_type),media_type=VALUES(media_type),file_size=VALUES(file_size),
          width=VALUES(width),height=VALUES(height),content_hash=VALUES(content_hash),local_path=VALUES(local_path),last_sync_at=NOW(),updated_at=NOW()";
    adm_db()->prepare($sql)->execute([
        $workspaceId,$sourceType,$sourceKey,basename($real),$mime,$mediaType,(int)$size,$width,$height,$hash,$rel,json_encode($eligible,JSON_UNESCAPED_UNICODE)
    ]);
    $st=adm_db()->prepare('SELECT id FROM social_media_assets WHERE workspace_id=? AND source_type=? AND source_key=? LIMIT 1');
    $st->execute([$workspaceId,$sourceType,$sourceKey]);return (int)$st->fetchColumn();
}

function adm_social_media_scan_hostgator(int $workspaceId): array
{
    $root=adm_social_media_root($workspaceId);$inbox=$root.'/inbox';$count=0;$skipped=0;
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($inbox,FilesystemIterator::SKIP_DOTS));
    foreach($it as $file){
        if(!$file->isFile()) continue;
        try{$id=adm_social_media_register_local($workspaceId,$file->getPathname(),'hostgator');if($id)$count++;else$skipped++;}catch(Throwable $e){$skipped++;adm_log('SOCIAL_MEDIA_SCAN_FILE_ERROR',['workspace_id'=>$workspaceId,'file'=>$file->getFilename(),'error'=>$e->getMessage()]);}
    }
    adm_social_media_source_save($workspaceId,'hostgator',true,['folder'=>adm_social_media_relative_path($inbox)]);
    adm_db()->prepare("UPDATE social_media_sources SET last_sync_at=NOW(),last_error=NULL,updated_at=NOW() WHERE workspace_id=? AND source_type='hostgator'")->execute([$workspaceId]);
    return ['files'=>$count,'skipped'=>$skipped,'folder'=>adm_social_media_relative_path($inbox)];
}

function adm_social_media_upload(int $workspaceId,array $up): int
{
    if((int)($up['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK) throw new RuntimeException('Falha no upload da mídia. Código '.(int)($up['error']??-1));
    $size=(int)($up['size']??0);
    $max=max(10,min(4096,(int)adm_setting('social_media_upload_max_mb',512)))*1024*1024;
    if($size<=0||$size>$max) throw new RuntimeException('Arquivo vazio ou acima do limite de '.round($max/1024/1024).' MB.');
    $tmp=(string)($up['tmp_name']??'');if(!is_uploaded_file($tmp)) throw new RuntimeException('Upload temporário inválido.');
    $finfo=new finfo(FILEINFO_MIME_TYPE);$mime=(string)$finfo->file($tmp);
    if(!adm_social_media_allowed_mime($mime)) throw new RuntimeException('Envie uma foto ou vídeo compatível.');
    $root=adm_social_media_root($workspaceId).'/uploads';
    $name=adm_social_media_safe_name((string)($up['name']??'midia'));
    $dest=$root.'/'.date('Ymd-His').'-'.substr(bin2hex(random_bytes(5)),0,8).'-'.$name;
    if(!move_uploaded_file($tmp,$dest)) throw new RuntimeException('Não foi possível mover o upload para o acervo.');
    $id=adm_social_media_register_local($workspaceId,$dest,'upload');
    if(!$id) throw new RuntimeException('A mídia foi recebida, mas não pôde ser catalogada.');
    adm_audit('social_media_uploaded','social_media_asset',(string)$id,['workspace_id'=>$workspaceId,'name'=>$name,'size'=>$size]);
    return $id;
}

function adm_social_media_asset(int $assetId): ?array
{
    if($assetId<=0||!adm_table_exists('social_media_assets')) return null;
    $st=adm_db()->prepare('SELECT * FROM social_media_assets WHERE id=? LIMIT 1');$st->execute([$assetId]);$r=$st->fetch();return $r?:null;
}

function adm_social_media_assets(int $workspaceId,int $limit=80,string $scope='active'): array
{
    $limit=max(1,min(200,$limit));
    $where="workspace_id=?";
    if($scope==='trash') $where.=" AND status='trashed'";
    elseif($scope==='all') $where.=" AND status<>'deleted'";
    else $where.=" AND status NOT IN ('trashed','deleted')";
    $st=adm_db()->prepare("SELECT * FROM social_media_assets WHERE ".$where." ORDER BY CASE status WHEN 'reserved' THEN 0 WHEN 'ready' THEN 1 WHEN 'used' THEN 2 WHEN 'trashed' THEN 3 ELSE 4 END,last_used_at IS NULL DESC,last_used_at ASC,id DESC LIMIT ".$limit);
    $st->execute([$workspaceId]);return $st->fetchAll()?:[];
}

function adm_social_media_trash_count(int $workspaceId): int
{
    $st=adm_db()->prepare("SELECT COUNT(*) FROM social_media_assets WHERE workspace_id=? AND status='trashed'");
    $st->execute([$workspaceId]);return (int)$st->fetchColumn();
}

function adm_social_media_reset_radar_asset_links(int $assetId): void
{
    if($assetId<=0) return;
    try{
        adm_db()->prepare("UPDATE radar_content_meta
            SET video_asset_id=NULL,video_status='not_generated',video_last_error=NULL,
                video_progress_percent=0,video_progress_stage='Removido da Biblioteca Social',
                video_progress_updated_at=NOW(),updated_at=NOW()
            WHERE video_asset_id=?")->execute([$assetId]);
    }catch(Throwable){}
    try{
        adm_db()->prepare("UPDATE social_posts
            SET media_asset_id=NULL,last_error='Mídia removida da Biblioteca Social.',updated_at=NOW()
            WHERE media_asset_id=? AND status<>'published'")->execute([$assetId]);
    }catch(Throwable){}
}

function adm_social_media_trash_asset(int $workspaceId,int $assetId): void
{
    $asset=adm_social_media_asset($assetId);
    if(!$asset||(int)$asset['workspace_id']!==$workspaceId) throw new RuntimeException('Mídia inválida.');
    if((string)$asset['status']==='deleted') throw new RuntimeException('Mídia já foi excluída definitivamente.');
    if((string)$asset['status']==='trashed') return;

    $meta=json_decode((string)($asset['meta_json']??'{}'),true);
    if(!is_array($meta)) $meta=[];
    $meta['trash_original_status']=(string)($asset['status']??'ready');
    $meta['trash_original_local_path']=$asset['local_path']??null;
    $meta['trashed_at']=adm_now();

    $newRel=(string)($asset['local_path']??'');
    $local=trim((string)($asset['local_path']??''));
    if($local!==''){
        $abs=COTATIVA_ROOT.'/'.ltrim(str_replace('\\','/',$local),'/');
        $real=realpath($abs);$root=realpath(adm_social_media_root($workspaceId));
        if($real&&$root&&is_file($real)&&str_starts_with(str_replace('\\','/',$real),str_replace('\\','/',$root).'/')){
            $trash=adm_social_media_root($workspaceId).'/trash';
            $dest=$trash.'/'.date('Ymd-His').'-'.$assetId.'-'.adm_social_media_safe_name((string)$asset['original_name']);
            if(@rename($real,$dest)) $newRel=adm_social_media_relative_path($dest);
            elseif((string)$asset['source_type']==='drive'){
                @unlink($real);$newRel='';
            }
        }
    }

    adm_db()->prepare("UPDATE social_media_assets
        SET status='trashed',local_path=?,trashed_at=NOW(),purged_at=NULL,meta_json=?,reserved_post_id=NULL,updated_at=NOW()
        WHERE id=?")->execute([
            $newRel!==''?$newRel:null,
            json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            $assetId
        ]);

    adm_social_media_reset_radar_asset_links($assetId);
    adm_audit('social_media_trashed','social_media_asset',(string)$assetId,['workspace_id'=>$workspaceId,'source_type'=>$asset['source_type']??'']);
}

function adm_social_media_restore_asset(int $workspaceId,int $assetId): void
{
    $asset=adm_social_media_asset($assetId);
    if(!$asset||(int)$asset['workspace_id']!==$workspaceId||(string)$asset['status']!=='trashed') throw new RuntimeException('Mídia não está na lixeira.');

    $meta=json_decode((string)($asset['meta_json']??'{}'),true);
    if(!is_array($meta)) $meta=[];
    $status=(string)($meta['trash_original_status']??'ready');
    if(!in_array($status,['ready','used','reserved','archived'],true)) $status='ready';

    $newRel=trim((string)($asset['local_path']??''));
    if($newRel!==''){
        $abs=COTATIVA_ROOT.'/'.ltrim(str_replace('\\','/',$newRel),'/');
        $real=realpath($abs);$root=realpath(adm_social_media_root($workspaceId));
        if($real&&$root&&is_file($real)&&str_starts_with(str_replace('\\','/',$real),str_replace('\\','/',$root).'/')){
            $restoreDir=adm_social_media_root($workspaceId).'/processed/restored';
            if(!is_dir($restoreDir)) @mkdir($restoreDir,0755,true);
            $dest=$restoreDir.'/'.date('Ymd-His').'-'.$assetId.'-'.adm_social_media_safe_name((string)$asset['original_name']);
            if(@rename($real,$dest)) $newRel=adm_social_media_relative_path($dest);
        }
    }

    unset($meta['trashed_at']);
    adm_db()->prepare("UPDATE social_media_assets SET status=?,local_path=?,trashed_at=NULL,purged_at=NULL,meta_json=?,updated_at=NOW() WHERE id=?")
        ->execute([$status,$newRel!==''?$newRel:null,json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$assetId]);
    $sourceKey=(string)($asset['source_key']??'');
    if(str_starts_with($sourceKey,'radar-video:')){
        $parts=explode(':',$sourceKey,3);
        $slug=trim((string)($parts[1]??''));
        if($slug!==''){
            try{
                adm_db()->prepare("UPDATE radar_content_meta
                    SET video_asset_id=?,video_status='ready',video_progress_percent=100,
                        video_progress_stage='Restaurado na Biblioteca Social',
                        video_progress_updated_at=NOW(),updated_at=NOW()
                    WHERE article_slug=?")->execute([$assetId,$slug]);
            }catch(Throwable){}
        }
    }
    adm_audit('social_media_restored','social_media_asset',(string)$assetId,['workspace_id'=>$workspaceId]);
}

function adm_social_media_purge_asset(int $workspaceId,int $assetId): void
{
    $asset=adm_social_media_asset($assetId);
    if(!$asset||(int)$asset['workspace_id']!==$workspaceId||(string)$asset['status']!=='trashed') throw new RuntimeException('Somente mídias da lixeira podem ser excluídas definitivamente.');

    $local=trim((string)($asset['local_path']??''));
    if($local!==''){
        $abs=COTATIVA_ROOT.'/'.ltrim(str_replace('\\','/',$local),'/');
        $real=realpath($abs);$root=realpath(adm_social_media_root($workspaceId));
        if($real&&$root&&is_file($real)&&str_starts_with(str_replace('\\','/',$real),str_replace('\\','/',$root).'/')) @unlink($real);
    }

    adm_db()->prepare("UPDATE social_media_assets
        SET status='deleted',local_path=NULL,purged_at=NOW(),reserved_post_id=NULL,updated_at=NOW()
        WHERE id=?")->execute([$assetId]);
    adm_social_media_reset_radar_asset_links($assetId);
    adm_audit('social_media_purged','social_media_asset',(string)$assetId,['workspace_id'=>$workspaceId]);
}

function adm_social_media_purge_old_trash(): int
{
    $days=max(1,min(90,(int)adm_setting('social_media_trash_retention_days',7)));
    $st=adm_db()->query("SELECT id,workspace_id FROM social_media_assets
        WHERE status='trashed' AND trashed_at IS NOT NULL AND trashed_at < DATE_SUB(NOW(),INTERVAL ".$days." DAY)
        ORDER BY trashed_at ASC LIMIT 50");
    $count=0;
    foreach($st->fetchAll()?:[] as $row){
        try{adm_social_media_purge_asset((int)$row['workspace_id'],(int)$row['id']);$count++;}catch(Throwable $e){adm_log('SOCIAL_MEDIA_TRASH_PURGE_ERROR',['asset_id'=>(int)$row['id'],'error'=>$e->getMessage()]);}
    }
    return $count;
}

function adm_social_media_download_drive(array $asset): string
{
    $workspaceId=(int)$asset['workspace_id'];$fileId=(string)$asset['source_key'];
    if($fileId==='') throw new RuntimeException('ID do arquivo do Drive ausente.');
    $root=adm_social_media_root($workspaceId).'/drive-cache';
    $name=adm_social_media_safe_name((string)$asset['original_name']);
    $dest=$root.'/'.$fileId.'-'.$name;
    if(is_file($dest)&&filesize($dest)>0) return $dest;

    $token=adm_social_media_drive_token();$tmp=$dest.'.part-'.bin2hex(random_bytes(4));$fh=fopen($tmp,'wb');
    if(!$fh) throw new RuntimeException('Não foi possível abrir o cache local.');
    $url='https://www.googleapis.com/drive/v3/files/'.rawurlencode($fileId).'?alt=media&supportsAllDrives=true';
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_FILE=>$fh,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>3,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>0,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token],
    ]);
    $ok=curl_exec($ch);$err=(string)curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);fclose($fh);
    if($ok===false||$code<200||$code>=300){@unlink($tmp);throw new RuntimeException('Falha ao baixar mídia do Drive'.($err!==''?': '.$err:' · HTTP '.$code));}
    if(!@rename($tmp,$dest)){@unlink($tmp);throw new RuntimeException('Não foi possível finalizar o cache da mídia.');}

    $rel=adm_social_media_relative_path($dest);$hash=hash_file('sha256',$dest)?:'';
    adm_db()->prepare('UPDATE social_media_assets SET local_path=?,content_hash=?,cached_at=NOW(),updated_at=NOW() WHERE id=?')->execute([$rel,$hash,(int)$asset['id']]);
    return $dest;
}

function adm_social_media_ensure_local(int $assetId): string
{
    $asset=adm_social_media_asset($assetId);if(!$asset) throw new RuntimeException('Mídia não encontrada.');
    $rel=trim((string)($asset['local_path']??''));
    if($rel!==''){
        $abs=COTATIVA_ROOT.'/'.ltrim(str_replace('\\','/',$rel),'/');
        $real=realpath($abs);$root=realpath(adm_social_media_root((int)$asset['workspace_id']));
        if($real&&$root&&is_file($real)&&str_starts_with(str_replace('\\','/',$real),str_replace('\\','/',$root).'/')) return $real;
    }
    if((string)$asset['source_type']==='drive') return adm_social_media_download_drive($asset);
    throw new RuntimeException('O arquivo local desta mídia não está mais disponível.');
}

function adm_social_media_signed_url(int $assetId,int $ttl=86400): string
{
    adm_social_media_ensure_local($assetId);
    $exp=time()+max(900,min(172800,$ttl));
    $payload=$assetId.'|'.$exp;
    $sig=hash_hmac('sha256',$payload,adm_secret_key());
    $site=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/');
    return $site.'/admin/social-media-file.php?'.http_build_query(['id'=>$assetId,'exp'=>$exp,'sig'=>$sig]);
}

function adm_social_media_verify_signature(int $assetId,int $exp,string $sig): bool
{
    if($assetId<=0||$exp<time()||$exp>time()+172800||!preg_match('/^[a-f0-9]{64}$/',$sig)) return false;
    return hash_equals(hash_hmac('sha256',$assetId.'|'.$exp,adm_secret_key()),$sig);
}

function adm_social_media_pick_asset(int $workspaceId,string $mediaType): ?array
{
    $wanted=in_array($mediaType,['reel','video'],true)?'video':($mediaType==='image'?'image':'');
    if($wanted==='') return null;
    $st=adm_db()->prepare("SELECT * FROM social_media_assets
        WHERE workspace_id=? AND media_type=? AND status IN ('ready','used')
        ORDER BY CASE WHEN last_used_at IS NULL THEN 0 ELSE 1 END ASC,use_count ASC,COALESCE(last_used_at,'1970-01-01') ASC,id ASC LIMIT 1");
    $st->execute([$workspaceId,$wanted]);$r=$st->fetch();return $r?:null;
}

function adm_social_media_mark_reserved(int $assetId,int $postId): void
{
    adm_db()->prepare("UPDATE social_media_assets SET status=IF(status='ready','reserved',status),reserved_post_id=?,updated_at=NOW() WHERE id=?")->execute([$postId,$assetId]);
}

function adm_social_media_mark_usage(int $assetId,int $postId,string $channel): void
{
    if($assetId<=0) return;
    $sql="INSERT INTO social_media_usage(asset_id,post_id,channel,used_at,created_at) VALUES(?,?,?,NOW(),NOW())
          ON DUPLICATE KEY UPDATE used_at=VALUES(used_at)";
    adm_db()->prepare($sql)->execute([$assetId,$postId,$channel]);
    $st=adm_db()->prepare('SELECT COUNT(DISTINCT post_id) FROM social_media_usage WHERE asset_id=?');$st->execute([$assetId]);$uses=(int)$st->fetchColumn();
    adm_db()->prepare("UPDATE social_media_assets SET status='used',use_count=?,last_used_at=NOW(),reserved_post_id=NULL,updated_at=NOW() WHERE id=?")->execute([$uses,$assetId]);
}

function adm_social_media_stats(int $workspaceId): array
{
    $out=['total'=>0,'ready'=>0,'reserved'=>0,'used'=>0,'drive'=>0,'hostgator'=>0,'video'=>0,'image'=>0];
    $st=adm_db()->prepare("SELECT status,source_type,media_type,COUNT(*) n FROM social_media_assets WHERE workspace_id=? AND status NOT IN ('trashed','deleted') GROUP BY status,source_type,media_type");
    $st->execute([$workspaceId]);
    foreach($st->fetchAll()?:[] as $r){
        $n=(int)$r['n'];$out['total']+=$n;
        foreach(['ready','reserved','used'] as $k)if((string)$r['status']===$k)$out[$k]+=$n;
        if((string)$r['source_type']==='drive')$out['drive']+=$n;
        if(in_array((string)$r['source_type'],['hostgator','upload'],true))$out['hostgator']+=$n;
        if((string)$r['media_type']==='video')$out['video']+=$n;
        if((string)$r['media_type']==='image')$out['image']+=$n;
    }
    return $out;
}

function adm_social_media_maintenance(): array
{
    if(!adm_table_exists('social_workspaces')||!adm_table_exists('social_media_sources')) return ['scanned'=>0,'drive'=>0,'purged'=>0];
    $scanned=0;$drive=0;$purged=0;
    foreach(adm_social_workspaces() as $w){
        $wid=(int)$w['id'];
        try{
            $host=adm_social_media_source($wid,'hostgator');
            if(!empty($host['enabled'])){$r=adm_social_media_scan_hostgator($wid);$scanned+=(int)$r['files'];}
        }catch(Throwable $e){adm_log('SOCIAL_MEDIA_HOST_MAINTENANCE_ERROR',['workspace_id'=>$wid,'error'=>$e->getMessage()]);}
        try{
            $src=adm_social_media_source($wid,'drive');
            if(empty($src['enabled'])) continue;
            $mins=max(15,min(1440,(int)($src['config']['sync_minutes']??60)));
            $last=strtotime((string)($src['last_sync_at']??''))?:0;
            if($last>0&&$last>time()-($mins*60)) continue;
            $r=adm_social_media_drive_sync($wid);$drive+=(int)$r['files'];
        }catch(Throwable $e){
            adm_db()->prepare("UPDATE social_media_sources SET last_error=?,updated_at=NOW() WHERE workspace_id=? AND source_type='drive'")->execute([mb_substr($e->getMessage(),0,1900),$wid]);
            adm_log('SOCIAL_MEDIA_DRIVE_MAINTENANCE_ERROR',['workspace_id'=>$wid,'error'=>$e->getMessage()]);
        }
    }
    try{$purged=adm_social_media_purge_old_trash();}catch(Throwable $e){adm_log('SOCIAL_MEDIA_TRASH_MAINTENANCE_ERROR',['error'=>$e->getMessage()]);}
    return ['scanned'=>$scanned,'drive'=>$drive,'purged'=>$purged];
}

function adm_social_media_handle_post_action(string $action): bool
{
    if(!str_starts_with($action,'social_media_')) return false;
    $workspaceId=(int)($_POST['workspace_id']??0);
    if(!adm_social_workspace($workspaceId)) throw new RuntimeException('Workspace social inválido.');

    if($action==='social_media_save_drive'){
        $folderId=adm_social_media_drive_folder_id((string)($_POST['drive_folder']??''));
        if($folderId==='') throw new RuntimeException('Informe a pasta do Google Drive.');
        adm_social_media_source_save($workspaceId,'drive',!empty($_POST['drive_enabled']),[
            'folder_id'=>$folderId,
            'sync_minutes'=>max(15,min(1440,(int)($_POST['drive_sync_minutes']??60))),
        ]);
        adm_flash('success','Pasta do Google Drive salva. Compartilhe-a com a conta de serviço e sincronize.');
    }elseif($action==='social_media_drive_sync'){
        $r=adm_social_media_drive_sync($workspaceId);
        adm_flash('success','Google Drive sincronizado: '.$r['files'].' foto(s)/vídeo(s) catalogados.');
    }elseif($action==='social_media_scan_hostgator'){
        $r=adm_social_media_scan_hostgator($workspaceId);

        // v4.10.47 — o botão principal também acorda a Video Factory.
        // Primeiro importa qualquer artifact pronto; se não houver render ativo,
        // dispara diretamente um novo vídeo no GitHub Actions, sem depender do cron.
        $videoNote='';
        try{
            if(function_exists('adm_radar_video_github_poll_pending')){
                $poll=adm_radar_video_github_poll_pending(5);
                if((int)($poll['ready']??0)>0){
                    $videoNote=' · '.(int)$poll['ready'].' vídeo(s) importado(s) agora.';
                }
            }
            $remoteActive=0;
            try{
                $remoteActive=(int)adm_db()->query("SELECT COUNT(*) FROM radar_content_meta
                    WHERE COALESCE(video_status,'') IN ('remote_queued','rendering_remote')")->fetchColumn();
            }catch(Throwable){}
            if($remoteActive===0 && function_exists('adm_radar_video_manual_dispatch_pending')){
                $dispatch=adm_radar_video_manual_dispatch_pending();
                if((int)($dispatch['dispatched']??0)>0){
                    $videoNote=' · Video Factory iniciada: render enviado ao GitHub Actions.';
                    adm_set_setting('radar_video_auto_last_status','Disparo manual assistido v4.10.47 · '.(string)($dispatch['slug']??'vídeo'));
                }elseif($videoNote===''){
                    $videoNote=' · Video Factory: '.(string)($dispatch['message']??'nenhum candidato novo.');
                }
            }elseif($remoteActive>0 && $videoNote===''){
                $videoNote=' · Video Factory já está processando '.(int)$remoteActive.' render(s) remoto(s).';
            }
        }catch(Throwable $e){
            $videoNote=' · Video Factory: '.mb_substr($e->getMessage(),0,220);
            adm_log('SOCIAL_MEDIA_VIDEO_WAKE_ERROR',['workspace_id'=>$workspaceId,'error'=>$e->getMessage()]);
        }

        adm_flash('success','HostGator verificada: '.$r['files'].' arquivo(s) catalogados.'.$videoNote);
    }elseif($action==='social_media_upload'){
        if(empty($_FILES['social_media_file'])||!is_array($_FILES['social_media_file'])) throw new RuntimeException('Selecione uma foto ou vídeo.');
        $id=adm_social_media_upload($workspaceId,$_FILES['social_media_file']);
        adm_flash('success','Mídia #'.$id.' enviada e catalogada.');
    }elseif($action==='social_media_set_status'){
        $assetId=(int)($_POST['asset_id']??0);$status=(string)($_POST['status']??'ready');
        if(!in_array($status,['ready','reserved','archived'],true)) throw new RuntimeException('Status inválido.');
        $asset=adm_social_media_asset($assetId);
        if(!$asset||(int)$asset['workspace_id']!==$workspaceId) throw new RuntimeException('Mídia inválida.');
        adm_db()->prepare('UPDATE social_media_assets SET status=?,updated_at=NOW() WHERE id=?')->execute([$status,$assetId]);
        adm_flash('success','Status da mídia atualizado.');
    }elseif($action==='social_media_trash'){
        $assetId=(int)($_POST['asset_id']??0);
        adm_social_media_trash_asset($workspaceId,$assetId);
        adm_flash('success','Mídia movida para a lixeira. Ela pode ser restaurada antes da exclusão definitiva.');
    }elseif($action==='social_media_restore'){
        $assetId=(int)($_POST['asset_id']??0);
        adm_social_media_restore_asset($workspaceId,$assetId);
        adm_flash('success','Mídia restaurada para o acervo.');
    }elseif($action==='social_media_purge'){
        $assetId=(int)($_POST['asset_id']??0);
        adm_social_media_purge_asset($workspaceId,$assetId);
        adm_flash('success','Arquivo excluído definitivamente do armazenamento local.');
    }else throw new RuntimeException('Ação da biblioteca social não reconhecida.');

    $showTrash=in_array($action,['social_media_trash','social_media_restore','social_media_purge'],true) && $action!=='social_media_restore';
    header('Location: '.adm_url('social-media-library',array_filter(['workspace'=>$workspaceId,'show'=>$showTrash?'trash':null])));exit;
}

function adm_social_media_size_label(int $bytes): string
{
    if($bytes<=0)return '—';
    if($bytes>=1073741824)return number_format($bytes/1073741824,1,',','.').' GB';
    if($bytes>=1048576)return number_format($bytes/1048576,1,',','.').' MB';
    return number_format($bytes/1024,0,',','.').' KB';
}

function adm_view_social_media_library(): void
{
    $workspaces=adm_social_workspaces();
    if(!$workspaces){?><section class="panel"><p>Abra Redes Sociais primeiro para criar o workspace Cotativa.</p></section><?php return;}
    $requested=(int)($_GET['workspace']??0);$workspace=null;
    foreach($workspaces as $w)if((int)$w['id']===$requested)$workspace=$w;
    if(!$workspace)$workspace=$workspaces[0];
    $wid=(int)$workspace['id'];$stats=adm_social_media_stats($wid);
    $showTrash=((string)($_GET['show']??''))==='trash';
    $trashCount=adm_social_media_trash_count($wid);
    $assets=adm_social_media_assets($wid,80,$showTrash?'trash':'active');
    $drive=adm_social_media_source($wid,'drive');$host=adm_social_media_source($wid,'hostgator');$serviceEmail=adm_social_media_service_email();
    $root=adm_social_media_root($wid);$inbox=adm_social_media_relative_path($root.'/inbox');
    ?>
    <div class="media-hub-shell">
      <div class="social-workspace-bar">
        <div><span class="eyebrow">SOCIAL MEDIA HUB · WORKSPACES</span><div class="social-workspace-tabs">
        <?php foreach($workspaces as $w):?><a class="<?=((int)$w['id']===$wid)?'active':''?>" href="<?=adm_e(adm_url('social-media-library',['workspace'=>(int)$w['id']]))?>"><span><?=adm_e((string)$w['name'])?></span><small><?=$w['workspace_type']==='internal'?'COTATIVA':'CLIENTE'?></small></a><?php endforeach;?>
        </div></div>
        <a class="btn ghost" href="<?=adm_e(adm_social_page_url($wid))?>">← Redes Sociais</a>
      </div>

      <section class="media-hub-hero">
        <div><span class="eyebrow">DRIVE + HOSTGATOR + IA</span><h2>Acervo automático de <?=adm_e((string)$workspace['name'])?></h2>
          <p>O Drive guarda o acervo. A HostGator mantém a caixa de entrada e o cache operacional. A Cotativa registra uso, evita repetição e entrega a mídia certa para Instagram, Facebook e YouTube.</p>
          <div class="form-actions"><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_media_scan_hostgator"><input type="hidden" name="workspace_id" value="<?=$wid?>"><button class="btn primary">⚡ Verificar mídias agora</button></form><a class="btn ghost" href="#media-upload">Enviar arquivo</a></div>
        </div>
        <div class="media-hub-flow"><span>ENTRADA</span><strong>Google Drive</strong><i>↓</i><strong>Cotativa Worker</strong><i>↓</i><strong>Cache HostGator</strong><i>↓</i><b>Publicação</b></div>
      </section>

      <div class="social-kpis media-hub-kpis">
        <article><span>Acervo</span><strong><?=$stats['total']?></strong><small><?=$stats['image']?> fotos · <?=$stats['video']?> vídeos</small></article>
        <article class="good"><span>Disponíveis</span><strong><?=$stats['ready']?></strong><small>prontas para a IA escolher</small></article>
        <article><span>Drive</span><strong><?=$stats['drive']?></strong><small>catalogadas no Google Drive</small></article>
        <article><span>HostGator</span><strong><?=$stats['hostgator']?></strong><small>locais / upload direto</small></article>
      </div>

      <div class="media-source-grid">
        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">ACERVO PRINCIPAL</span><h2>Google Drive</h2></div><span class="pill <?=!empty($drive['enabled'])?'on':'pending'?>"><?=!empty($drive['enabled'])?'AUTOMÁTICO':'PENDENTE'?></span></div>
          <p class="muted">Use uma pasta exclusiva do workspace. O Worker só enxerga a pasta que você compartilhar com a conta de serviço da Cotativa.</p>
          <?php if($serviceEmail!==''):?><div class="inline-note">Compartilhe a pasta com: <strong><?=adm_e($serviceEmail)?></strong></div><?php else:?><div class="flash warning">A conta de serviço do Search Console ainda não está disponível. Configure-a antes de ligar o Drive automático.</div><?php endif;?>
          <form method="post">
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_media_save_drive"><input type="hidden" name="workspace_id" value="<?=$wid?>">
            <label><span>URL ou ID da pasta</span><input name="drive_folder" value="<?=adm_e((string)($drive['config']['folder_id']??''))?>" placeholder="https://drive.google.com/drive/folders/..."></label>
            <div class="social-form-grid"><label><span>Sincronizar a cada</span><select name="drive_sync_minutes"><?php foreach([15,30,60,120,360,720] as $m):?><option value="<?=$m?>" <?=((int)($drive['config']['sync_minutes']??60)===$m)?'selected':''?>><?=$m<60?$m.' min':($m/60).' h'?></option><?php endforeach;?></select></label><label class="media-source-toggle"><span>Worker automático</span><input type="checkbox" name="drive_enabled" value="1" <?=!empty($drive['enabled'])?'checked':''?>></label></div>
            <div class="form-actions"><button class="btn primary">Salvar Drive</button></div>
          </form>
          <?php if(!empty($drive['config']['folder_id'])):?><form method="post" class="media-inline-action"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_media_drive_sync"><input type="hidden" name="workspace_id" value="<?=$wid?>"><button class="btn ghost">Sincronizar Drive agora</button></form><?php endif;?>
          <?php if(!empty($drive['last_sync_at'])):?><small class="media-source-foot">Última sincronização: <?=adm_e((string)$drive['last_sync_at'])?></small><?php endif;?>
          <?php if(!empty($drive['last_error'])):?><div class="flash error"><?=adm_e((string)$drive['last_error'])?></div><?php endif;?>
        </section>

        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">ÁREA OPERACIONAL</span><h2>HostGator</h2></div><span class="pill on">ATIVA</span></div>
          <p class="muted">Arquivos colocados nesta pasta entram automaticamente no catálogo. O Drive só é baixado para cache quando uma mídia realmente for utilizada.</p>
          <div class="code-box"><?=adm_e($inbox)?></div>
          <div class="media-source-points"><span>✓ Originais locais preservados</span><span>✓ Hash contra duplicidade</span><span>✓ Cache sob demanda para Drive</span><span>✓ URLs assinadas e temporárias para Meta</span></div>
          <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_media_scan_hostgator"><input type="hidden" name="workspace_id" value="<?=$wid?>"><button class="btn ghost">Varrer pasta agora</button></form>
        </section>

        <section class="panel" id="media-upload">
          <div class="panel-head"><div><span class="eyebrow">PLANO B / ENVIO RÁPIDO</span><h2>Upload pelo Admin</h2></div></div>
          <p class="muted">Para quando você quiser jogar uma foto ou vídeo direto no sistema. O arquivo entra no mesmo acervo do workspace.</p>
          <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_media_upload"><input type="hidden" name="workspace_id" value="<?=$wid?>">
            <label><span>Foto ou vídeo</span><input type="file" name="social_media_file" accept="image/*,video/*" required></label>
            <button class="btn primary">Enviar para o acervo</button>
          </form>
        </section>
      </div>

      <section class="panel">
        <div class="panel-head">
          <div><span class="eyebrow"><?=$showTrash?'LIXEIRA DE MÍDIA':'MEMÓRIA DE MÍDIA'?></span><h2><?=$showTrash?'Itens removidos':'Fotos e vídeos catalogados'?></h2></div>
          <div class="form-actions">
            <?php if($showTrash):?>
              <a class="btn ghost" href="<?=adm_e(adm_url('social-media-library',['workspace'=>$wid]))?>">← Voltar ao acervo</a>
            <?php else:?>
              <a class="btn ghost" href="<?=adm_e(adm_url('social-media-library',['workspace'=>$wid,'show'=>'trash']))?>">Lixeira<?=$trashCount>0?' ('.$trashCount.')':''?></a>
            <?php endif;?>
            <span class="soft-tag"><?=count($assets)?> exibidos</span>
          </div>
        </div>
        <?php if($showTrash):?><div class="inline-note"><strong>Lixeira segura:</strong> itens ficam recuperáveis por <?=max(1,(int)adm_setting('social_media_trash_retention_days',7))?> dia(s). Depois, o Worker remove o arquivo local automaticamente. Registros de histórico permanecem para observabilidade.</div><?php endif;?>
        <?php if(!$assets):?><div class="empty-chart"><strong><?=$showTrash?'Lixeira vazia':'Acervo vazio'?></strong><p><?=$showTrash?'Nenhuma mídia aguardando exclusão.':'Compartilhe a pasta do Drive, coloque arquivos na pasta HostGator ou faça um upload acima.'?></p></div>
        <?php else:?><div class="media-asset-grid">
        <?php foreach($assets as $a):
          $isImage=(string)$a['media_type']==='image';
          $isVideo=(string)$a['media_type']==='video';
          $local=trim((string)($a['local_path']??''));
          $preview='';
          if(($isImage||$isVideo)&&$local!==''){try{$preview=adm_social_media_signed_url((int)$a['id'],86400);}catch(Throwable){}}
          $videoMime=trim((string)($a['mime_type']??''))?:'video/mp4';
        ?>
          <article class="media-asset-card status-<?=adm_e((string)$a['status'])?>">
            <div class="media-asset-preview <?=$isVideo?'is-video':''?>" <?=$isVideo?'data-media-video-preview':''?>>
              <?php if($preview!==''&&$isImage):?>
                <img src="<?=adm_e($preview)?>" alt="">
              <?php elseif($preview!==''&&$isVideo):?>
                <video controls preload="metadata" playsinline webkit-playsinline data-media-video>
                  <source src="<?=adm_e($preview)?>" type="<?=adm_e($videoMime)?>">
                </video>
                <button type="button" class="media-video-play" data-media-video-play aria-label="Reproduzir vídeo" title="Reproduzir vídeo">▶</button>
              <?php else:?><span><?=$a['media_type']==='video'?'▶':'▧'?></span><?php endif;?>
              <b><?=adm_e(strtoupper((string)$a['source_type']))?></b>
            </div>
            <div class="media-asset-body"><strong title="<?=adm_e((string)$a['original_name'])?>"><?=adm_e(mb_strimwidth((string)$a['original_name'],0,42,'…'))?></strong>
              <small><?=adm_e(adm_social_media_size_label((int)$a['file_size']))?><?=$a['width']?' · '.(int)$a['width'].'×'.(int)$a['height']:''?></small>
              <div class="media-asset-meta"><span class="pill <?=($a['status']==='ready'?'on':($a['status']==='reserved'?'pending':''))?>"><?=adm_e((string)$a['status'])?></span><span><?=((int)$a['use_count'])?> uso(s)</span></div>
              <?php if(!$showTrash):?>
              <div class="media-asset-actions">
                <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_media_set_status"><input type="hidden" name="workspace_id" value="<?=$wid?>"><input type="hidden" name="asset_id" value="<?=(int)$a['id']?>"><select name="status"><option value="ready" <?=$a['status']==='ready'?'selected':''?>>Disponível</option><option value="reserved" <?=$a['status']==='reserved'?'selected':''?>>Reservada</option><option value="archived" <?=$a['status']==='archived'?'selected':''?>>Arquivada</option></select><button class="btn ghost">Salvar</button></form>
                <form method="post" onsubmit="return confirm('Mover esta mídia para a lixeira? Você poderá restaurá-la antes da exclusão automática.')"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_media_trash"><input type="hidden" name="workspace_id" value="<?=$wid?>"><input type="hidden" name="asset_id" value="<?=(int)$a['id']?>"><button class="btn media-delete-btn" type="submit">Apagar</button></form>
              </div>
              <?php else:?>
              <div class="media-asset-actions">
                <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_media_restore"><input type="hidden" name="workspace_id" value="<?=$wid?>"><input type="hidden" name="asset_id" value="<?=(int)$a['id']?>"><button class="btn ghost" type="submit">Restaurar</button></form>
                <form method="post" onsubmit="return confirm('Excluir definitivamente este arquivo do armazenamento? Esta ação não pode ser desfeita.')"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_media_purge"><input type="hidden" name="workspace_id" value="<?=$wid?>"><input type="hidden" name="asset_id" value="<?=(int)$a['id']?>"><button class="btn media-delete-btn" type="submit">Excluir definitivamente</button></form>
              </div>
              <?php endif;?>
            </div>
          </article>
        <?php endforeach;?></div><?php endif;?>
      </section>
    </div>
    <?php
}
