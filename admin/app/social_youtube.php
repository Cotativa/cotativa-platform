<?php

declare(strict_types=1);

/**
 * YouTube channel connection and upload for Social Center.
 * OAuth is isolated per workspace; Google OAuth client credentials are reused
 * from the already configured Cotativa Google integrations when available.
 */

function adm_social_google_oauth_credentials(): array
{
    if(function_exists('adm_gbp_oauth_credentials')){
        $g=adm_gbp_oauth_credentials();
        if(!empty($g['configured'])) return $g;
    }
    $sc=adm_integration('search_console');
    $cfg=is_array($sc['config']??null)?$sc['config']:[];
    $secret=[];
    if(!empty($sc['secret'])){
        $x=json_decode((string)$sc['secret'],true);
        if(is_array($x))$secret=$x;
    }
    $id=trim((string)($cfg['client_id']??''));
    $cs=trim((string)($secret['client_secret']??''));
    return ['configured'=>$id!==''&&$cs!=='','client_id'=>$id,'client_secret'=>$cs,'source'=>'search_console'];
}

function adm_social_youtube_callback_url(): string
{
    return rtrim((string)adm_setting('site_url','https://cotativa.com'),'/').'/admin/oauth/social-youtube.php';
}

function adm_social_youtube_popup_origin(): string
{
    $site=(string)adm_setting('site_url','https://cotativa.com');
    $parts=parse_url($site);
    $scheme=(string)($parts['scheme']??'https');
    $host=(string)($parts['host']??'cotativa.com');
    $port=isset($parts['port'])?':'.(int)$parts['port']:'';
    return $scheme.'://'.$host.$port;
}

function adm_social_youtube_connection(int $workspaceId): array
{
    $empty=['workspace_id'=>$workspaceId,'provider'=>'youtube','status'=>'disconnected','secret'=>[],'scopes'=>'','connected_at'=>null,'access_token_expires_at'=>null,'last_sync_at'=>null,'last_error'=>null];
    if(!adm_table_exists('social_connections'))return $empty;
    $st=adm_db()->prepare("SELECT * FROM social_connections WHERE workspace_id=? AND provider='youtube' LIMIT 1");
    $st->execute([$workspaceId]);$r=$st->fetch();
    if(!$r)return $empty;
    $secret=[];
    if(!empty($r['secret_enc'])){
        $x=json_decode(adm_decrypt((string)$r['secret_enc']),true);
        if(is_array($x))$secret=$x;
    }
    $r['secret']=$secret;
    return array_merge($empty,$r);
}

function adm_social_youtube_connection_save(int $workspaceId,array $secret,string $status='connected',?string $error=null): void
{
    $enc=adm_encrypt((string)json_encode($secret,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    $expires=!empty($secret['expires_at'])?date('Y-m-d H:i:s',(int)$secret['expires_at']):null;
    $scopes='https://www.googleapis.com/auth/youtube.upload https://www.googleapis.com/auth/youtube.readonly';
    $sql="INSERT INTO social_connections(workspace_id,provider,status,secret_enc,scopes,connected_at,access_token_expires_at,last_error,created_at,updated_at)
          VALUES(?,'youtube',?,?,?,NOW(),?,?,NOW(),NOW())
          ON DUPLICATE KEY UPDATE status=VALUES(status),secret_enc=VALUES(secret_enc),scopes=VALUES(scopes),
          connected_at=COALESCE(connected_at,VALUES(connected_at)),access_token_expires_at=VALUES(access_token_expires_at),
          last_error=VALUES(last_error),updated_at=NOW()";
    adm_db()->prepare($sql)->execute([$workspaceId,$status,$enc,$scopes,$expires,$error]);
}

function adm_social_youtube_auth_url(int $workspaceId): string
{
    if(!adm_social_workspace($workspaceId))throw new RuntimeException('Workspace social inválido.');
    $cred=adm_social_google_oauth_credentials();
    if(empty($cred['configured']))throw new RuntimeException('OAuth Google não configurado. Configure Search Console ou Google Business primeiro.');
    $state=bin2hex(random_bytes(24));
    $_SESSION['social_youtube_oauth']=['state'=>$state,'workspace_id'=>$workspaceId,'created_at'=>time()];
    return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
        'client_id'=>(string)$cred['client_id'],
        'redirect_uri'=>adm_social_youtube_callback_url(),
        'response_type'=>'code',
        'scope'=>'https://www.googleapis.com/auth/youtube.upload https://www.googleapis.com/auth/youtube.readonly',
        'access_type'=>'offline',
        'prompt'=>'consent',
        'include_granted_scopes'=>'true',
        'state'=>$state,
    ]);
}

function adm_social_youtube_auth_failure(string $message): bool
{
    return preg_match('/expired|revoked|invalid[_ ]?grant|token has been expired|unauthorized|invalid credentials/i',$message)===1;
}

function adm_social_youtube_mark_reauth_required(int $workspaceId,string $error): void
{
    try{
        $conn=adm_social_youtube_connection($workspaceId);
        $secret=is_array($conn['secret']??null)?$conn['secret']:[];
        adm_social_youtube_connection_save(
            $workspaceId,
            $secret,
            'reauthorize',
            mb_substr($error,0,500)
        );
        adm_set_setting('social_youtube_'.$workspaceId.'_reauth_required',true,'bool');
        adm_set_setting('social_youtube_'.$workspaceId.'_reauth_error',mb_substr($error,0,500));
        adm_log('YOUTUBE_REAUTH_REQUIRED',['workspace_id'=>$workspaceId,'error'=>mb_substr($error,0,500)]);
    }catch(Throwable $e){
        adm_log('YOUTUBE_REAUTH_MARK_ERROR',['workspace_id'=>$workspaceId,'error'=>$e->getMessage()]);
    }
}

function adm_social_youtube_recover_auth_failures(int $workspaceId): array
{
    $out=['requeued'=>0,'failed'=>0,'post_ids'=>[]];
    if(!function_exists('adm_social_queue_publish') || !adm_table_exists('social_publications')) return $out;

    try{
        $st=adm_db()->prepare("SELECT p.id,sp.last_error
            FROM social_publications sp
            INNER JOIN social_posts p ON p.id=sp.post_id
            WHERE p.workspace_id=?
              AND sp.channel='youtube'
              AND sp.status='failed'
              AND (
                LOWER(COALESCE(sp.last_error,'')) LIKE '%expired%'
                OR LOWER(COALESCE(sp.last_error,'')) LIKE '%revoked%'
                OR LOWER(COALESCE(sp.last_error,'')) LIKE '%invalid_grant%'
                OR LOWER(COALESCE(sp.last_error,'')) LIKE '%unauthorized%'
              )
              AND p.created_at>=DATE_SUB(NOW(),INTERVAL 60 DAY)
            ORDER BY p.id ASC
            LIMIT 50");
        $st->execute([$workspaceId]);
        foreach($st->fetchAll()?:[] as $row){
            $postId=(int)$row['id'];
            if($postId<=0) continue;
            try{
                $post=function_exists('adm_social_post')?adm_social_post($postId):null;
                $originalChannels=is_array($post)
                    ?(json_decode((string)($post['channels_json']??'[]'),true)?:[])
                    :[];
                $jobId=adm_social_queue_publish($workspaceId,$postId,['youtube'],'',true);
                if($jobId>0){
                    $merged=array_values(array_unique(array_merge(
                        array_values(array_intersect(['instagram','facebook','youtube'],$originalChannels)),
                        ['youtube']
                    )));
                    adm_db()->prepare("UPDATE social_posts SET channels_json=?,updated_at=NOW() WHERE id=?")
                        ->execute([json_encode($merged,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$postId]);
                    $out['requeued']++;
                    $out['post_ids'][]=$postId;
                    if(function_exists('adm_operation_wake_worker')) adm_operation_wake_worker($jobId);
                }
            }catch(Throwable $e){
                $out['failed']++;
                adm_log('YOUTUBE_REAUTH_REQUEUE_ERROR',[
                    'workspace_id'=>$workspaceId,
                    'post_id'=>$postId,
                    'error'=>$e->getMessage()
                ]);
            }
        }
        if($out['requeued']>0){
            adm_log('YOUTUBE_REAUTH_REQUEUED',[
                'workspace_id'=>$workspaceId,
                'count'=>$out['requeued'],
                'post_ids'=>$out['post_ids']
            ]);
        }
    }catch(Throwable $e){
        adm_log('YOUTUBE_REAUTH_RECOVERY_ERROR',['workspace_id'=>$workspaceId,'error'=>$e->getMessage()]);
    }
    return $out;
}

function adm_social_youtube_token_post(array $params): array
{
    $ch=curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($params),CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded'],CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_SSL_VERIFYPEER=>true]);
    $body=curl_exec($ch);$err=(string)curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($body===false)throw new RuntimeException('YouTube OAuth: '.$err);
    $j=json_decode((string)$body,true);if(!is_array($j))$j=[];
    if($code<200||$code>=300)throw new RuntimeException('YouTube OAuth: '.(string)($j['error_description']??$j['error']??('HTTP '.$code)));
    return $j;
}

function adm_social_youtube_store_oauth_token(int $workspaceId,array $token): void
{
    if(!adm_social_workspace($workspaceId)) throw new RuntimeException('Workspace do YouTube não encontrado.');
    $existing=adm_social_youtube_connection($workspaceId);
    $old=is_array($existing['secret']??null)?$existing['secret']:[];
    $refresh=(string)($token['refresh_token']??($old['refresh_token']??''));
    if($refresh===''){
        throw new RuntimeException('O Google não retornou refresh_token do YouTube. Revogue o acesso anterior da Cotativa na Conta Google e autorize novamente.');
    }
    $secret=[
        'access_token'=>(string)($token['access_token']??''),
        'refresh_token'=>$refresh,
        'expires_at'=>time()+max(300,(int)($token['expires_in']??3600)-60),
    ];
    if($secret['access_token']==='') throw new RuntimeException('Google não retornou token do YouTube.');
    adm_social_youtube_connection_save($workspaceId,$secret,'connected',null);
    adm_set_setting('social_youtube_'.$workspaceId.'_reauth_required',false,'bool');
    adm_set_setting('social_youtube_'.$workspaceId.'_reauth_error','');
    adm_social_youtube_sync_channel($workspaceId);
    adm_social_youtube_recover_auth_failures($workspaceId);
}

function adm_social_youtube_popup_exchange(int $workspaceId,string $code,string $origin): void
{
    if(!adm_social_workspace($workspaceId)) throw new RuntimeException('Workspace social inválido.');
    if(trim($code)==='') throw new RuntimeException('O Google não retornou o código de autorização do YouTube.');

    $expected=adm_social_youtube_popup_origin();
    if($origin==='' || !hash_equals($expected,$origin)) throw new RuntimeException('Origem OAuth do YouTube inválida.');

    $cred=adm_social_google_oauth_credentials();
    if(empty($cred['configured'])) throw new RuntimeException('OAuth Google não configurado.');

    $token=adm_social_youtube_token_post([
        'code'=>$code,
        'client_id'=>(string)$cred['client_id'],
        'client_secret'=>(string)$cred['client_secret'],
        'redirect_uri'=>$expected,
        'grant_type'=>'authorization_code',
    ]);
    adm_social_youtube_store_oauth_token($workspaceId,$token);
    adm_audit('social_youtube_connected_popup','social_workspace',(string)$workspaceId,['flow'=>'gis_popup']);
}

function adm_social_youtube_oauth_callback(string $code,string $state): int
{
    $s=$_SESSION['social_youtube_oauth']??null;
    if(!is_array($s)||empty($s['state'])||!hash_equals((string)$s['state'],$state))throw new RuntimeException('Estado OAuth do YouTube inválido.');
    unset($_SESSION['social_youtube_oauth']);
    if((int)($s['created_at']??0)<time()-900)throw new RuntimeException('Autorização do YouTube expirada.');
    $wid=(int)($s['workspace_id']??0);
    if(!adm_social_workspace($wid))throw new RuntimeException('Workspace do YouTube não encontrado.');
    $cred=adm_social_google_oauth_credentials();
    $t=adm_social_youtube_token_post([
        'code'=>$code,'client_id'=>(string)$cred['client_id'],'client_secret'=>(string)$cred['client_secret'],
        'redirect_uri'=>adm_social_youtube_callback_url(),'grant_type'=>'authorization_code',
    ]);
    adm_social_youtube_store_oauth_token($wid,$t);
    return $wid;
}

function adm_social_youtube_access_token(int $workspaceId): string
{
    $conn=adm_social_youtube_connection($workspaceId);$s=is_array($conn['secret']??null)?$conn['secret']:[];
    if(!empty($s['access_token'])&&(int)($s['expires_at']??0)>time()+60)return (string)$s['access_token'];
    if(empty($s['refresh_token']))throw new RuntimeException('YouTube ainda não está conectado neste workspace.');
    $cred=adm_social_google_oauth_credentials();
    try{
        $t=adm_social_youtube_token_post([
            'client_id'=>(string)$cred['client_id'],
            'client_secret'=>(string)$cred['client_secret'],
            'refresh_token'=>(string)$s['refresh_token'],
            'grant_type'=>'refresh_token'
        ]);
    }catch(Throwable $e){
        if(adm_social_youtube_auth_failure($e->getMessage())){
            adm_social_youtube_mark_reauth_required($workspaceId,$e->getMessage());
            throw new RuntimeException('YouTube precisa de nova autorização Google. Reconecte o canal no Social Center.');
        }
        throw $e;
    }
    $s['access_token']=(string)($t['access_token']??'');
    $s['expires_at']=time()+max(300,(int)($t['expires_in']??3600)-60);
    if($s['access_token']==='')throw new RuntimeException('Não foi possível renovar o token do YouTube.');
    adm_social_youtube_connection_save($workspaceId,$s,'connected',null);
    return (string)$s['access_token'];
}

function adm_social_youtube_json(string $method,string $url,string $token,?array $payload=null): array
{
    $headers=['Authorization: Bearer '.$token,'Accept: application/json'];$opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>45,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_HTTPHEADER=>$headers];
    if($payload!==null){$headers[]='Content-Type: application/json';$opts[CURLOPT_HTTPHEADER]=$headers;$opts[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
    $ch=curl_init($url);curl_setopt_array($ch,$opts);$body=curl_exec($ch);$err=(string)curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($body===false)throw new RuntimeException('YouTube API: '.$err);
    $j=json_decode((string)$body,true);if(!is_array($j))$j=[];
    if($code<200||$code>=300)throw new RuntimeException('YouTube API: '.(string)($j['error']['message']??('HTTP '.$code)));
    return $j;
}

function adm_social_youtube_sync_channel(int $workspaceId): array
{
    $token=adm_social_youtube_access_token($workspaceId);
    $j=adm_social_youtube_json('GET','https://www.googleapis.com/youtube/v3/channels?'.http_build_query(['part'=>'id,snippet','mine'=>'true','maxResults'=>10]),$token);
    $items=is_array($j['items']??null)?$j['items']:[];
    if(!$items)throw new RuntimeException('Nenhum canal do YouTube foi encontrado nesta conta.');
    adm_db()->prepare("UPDATE social_channels SET selected=0,active=0,updated_at=NOW() WHERE workspace_id=? AND platform='youtube'")->execute([$workspaceId]);
    $count=0;
    foreach($items as $item){
        $id=(string)($item['id']??'');if($id==='')continue;
        $name=(string)($item['snippet']['title']??('YouTube '.$id));
        $meta=['description'=>$item['snippet']['description']??'','custom_url'=>$item['snippet']['customUrl']??'','thumbnails'=>$item['snippet']['thumbnails']??[]];
        $sql="INSERT INTO social_channels(workspace_id,platform,remote_id,parent_remote_id,name,username,access_token_enc,meta_json,selected,active,last_sync_at,created_at,updated_at)
              VALUES(?,'youtube',?,NULL,?,NULL,'',?,0,1,NOW(),NOW(),NOW())
              ON DUPLICATE KEY UPDATE name=VALUES(name),meta_json=VALUES(meta_json),selected=0,active=1,last_sync_at=NOW(),updated_at=NOW()";
        adm_db()->prepare($sql)->execute([$workspaceId,$id,$name,json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
        $count++;
    }
    if($count===1){
        adm_db()->prepare("UPDATE social_channels SET selected=1 WHERE workspace_id=? AND platform='youtube' AND active=1")->execute([$workspaceId]);
    }
    adm_db()->prepare("UPDATE social_connections SET status='connected',last_sync_at=NOW(),last_error=NULL,updated_at=NOW() WHERE workspace_id=? AND provider='youtube'")->execute([$workspaceId]);
    return ['channels'=>$count];
}

function adm_social_youtube_disconnect(int $workspaceId): void
{
    adm_db()->prepare("UPDATE social_connections SET status='disconnected',secret_enc='',last_error=NULL,updated_at=NOW() WHERE workspace_id=? AND provider='youtube'")->execute([$workspaceId]);
    adm_db()->prepare("UPDATE social_channels SET active=0,selected=0,updated_at=NOW() WHERE workspace_id=? AND platform='youtube'")->execute([$workspaceId]);
    adm_audit('social_youtube_disconnected','social_workspace',(string)$workspaceId);
}

function adm_social_youtube_upload(int $workspaceId,string $file,string $mime,string $title,string $description,string $privacy='private',?callable $progress=null): array
{
    if(!is_file($file))throw new RuntimeException('Arquivo do YouTube não encontrado.');
    if(!str_starts_with(strtolower($mime),'video/'))throw new RuntimeException('O YouTube exige um arquivo de vídeo.');
    $privacy=in_array($privacy,['private','unlisted','public'],true)?$privacy:'private';
    $title=trim($title);if($title==='')$title='Vídeo Cotativa';
    $title=mb_substr($title,0,100);
    $description=mb_substr(trim($description),0,5000);
    $size=filesize($file);if($size===false||$size<=0)throw new RuntimeException('Vídeo vazio.');

    if($progress)$progress(0.02,'Preparando sessão de upload no YouTube.');
    $token=adm_social_youtube_access_token($workspaceId);
    $metadata=['snippet'=>['title'=>$title,'description'=>$description,'categoryId'=>'22'],'status'=>['privacyStatus'=>$privacy,'selfDeclaredMadeForKids'=>false]];
    $location='';
    $url='https://www.googleapis.com/upload/youtube/v3/videos?'.http_build_query(['uploadType'=>'resumable','part'=>'snippet,status']);
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($metadata,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>45,CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Content-Type: application/json; charset=UTF-8','X-Upload-Content-Length: '.$size,'X-Upload-Content-Type: '.$mime],
        CURLOPT_HEADERFUNCTION=>function($ch,$header)use(&$location){if(stripos($header,'Location:')===0)$location=trim(substr($header,9));return strlen($header);},
    ]);
    $body=curl_exec($ch);$err=(string)curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($body===false||$code<200||$code>=300||$location==='')throw new RuntimeException('YouTube não abriu a sessão de upload'.($err!==''?': '.$err:' · HTTP '.$code));
    if($progress)$progress(0.08,'Sessão aberta. Enviando o arquivo para o YouTube.');

    $fh=fopen($file,'rb');if(!$fh)throw new RuntimeException('Não foi possível abrir o vídeo para upload.');
    $ch=curl_init($location);
    $lastProgress=-1;
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_UPLOAD=>true,CURLOPT_INFILE=>$fh,CURLOPT_INFILESIZE=>$size,
        CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>0,CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Content-Type: '.$mime,'Content-Length: '.$size],
        CURLOPT_NOPROGRESS=>false,
        CURLOPT_XFERINFOFUNCTION=>function($resource,$downloadTotal,$downloaded,$uploadTotal,$uploaded)use($progress,$size,&$lastProgress){
            if(!$progress)return 0;
            $total=$uploadTotal>0?$uploadTotal:$size;
            if($total<=0)return 0;
            $pct=(int)floor(($uploaded/$total)*100);
            if($pct===100||$pct>=$lastProgress+4){
                $lastProgress=$pct;
                $progress(0.08+(0.87*max(0,min(100,$pct))/100),'Upload do YouTube: '.$pct.'%.');
            }
            return 0;
        },
    ]);
    $response=curl_exec($ch);$err=(string)curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);fclose($fh);
    if($response===false)throw new RuntimeException('Falha no upload do YouTube: '.$err);
    $j=json_decode((string)$response,true);if(!is_array($j))$j=[];
    if($code<200||$code>=300)throw new RuntimeException('YouTube upload: '.(string)($j['error']['message']??('HTTP '.$code)));
    $id=(string)($j['id']??'');if($id==='')throw new RuntimeException('YouTube não retornou o ID do vídeo.');
    if($progress)$progress(1.0,'Upload confirmado pelo YouTube.');
    return ['id'=>$id,'permalink'=>'https://www.youtube.com/watch?v='.rawurlencode($id),'response'=>$j];
}

function adm_social_publish_youtube(array $post,array $channel,?callable $progress=null): array
{
    $assetId=(int)($post['media_asset_id']??0);
    if($assetId<=0)throw new RuntimeException('YouTube precisa de um vídeo da Biblioteca Social.');
    $asset=adm_social_media_asset($assetId);
    if(!$asset||(int)$asset['workspace_id']!==(int)$post['workspace_id'])throw new RuntimeException('Mídia do YouTube inválida.');
    if((string)$asset['media_type']!=='video')throw new RuntimeException('YouTube só pode publicar vídeo neste fluxo.');
    $file=adm_social_media_ensure_local($assetId);
    return adm_social_youtube_upload((int)$post['workspace_id'],$file,(string)$asset['mime_type'],(string)($post['youtube_title']?:$post['title']),(string)($post['youtube_description']??''),(string)($post['youtube_privacy']??'private'),$progress);
}


function adm_social_youtube_handle_post_action(string $action): bool
{
    if(!str_starts_with($action,'social_youtube_')) return false;
    $wid=(int)($_POST['workspace_id']??0);
    if(!adm_social_workspace($wid)) throw new RuntimeException('Workspace social inválido.');
    if($action==='social_youtube_sync'){
        $r=adm_social_youtube_sync_channel($wid);
        adm_flash('success','YouTube sincronizado: '.$r['channels'].' canal(is).');
    }elseif($action==='social_youtube_disconnect'){
        adm_social_youtube_disconnect($wid);
        adm_flash('success','YouTube desconectado deste workspace.');
    }else throw new RuntimeException('Ação do YouTube não reconhecida.');
    header('Location: '.adm_social_page_url($wid).'#youtube-channel');exit;
}
