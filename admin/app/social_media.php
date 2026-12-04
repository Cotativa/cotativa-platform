<?php

declare(strict_types=1);

/**
 * Cotativa Social Center v1
 *
 * Meta/Facebook + Instagram foundation with strict workspace isolation.
 * Tokens are encrypted with the existing Cotativa application key.
 */

function adm_social_meta_integration(): array
{
    $int=adm_integration('meta_social');
    $cfg=is_array($int['config']??null)?$int['config']:[];
    $cfg=array_merge([
        'app_id'=>'',
        'graph_version'=>'v26.0',
    ],$cfg);
    $int['config']=$cfg;
    $int['configured']=trim((string)$cfg['app_id'])!=='' && trim((string)($int['secret']??''))!=='';
    return $int;
}

function adm_social_meta_graph_version(): string
{
    $v=trim((string)(adm_social_meta_integration()['config']['graph_version']??'v26.0'));
    return preg_match('/^v\d+\.\d+$/',$v)?$v:'v26.0';
}

function adm_social_callback_url(): string
{
    $https=(!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS'])!=='off');
    $scheme=$https?'https':'http';
    $host=(string)($_SERVER['HTTP_HOST']??'cotativa.com');
    return $scheme.'://'.$host.'/admin/?page=social-media&oauth=callback';
}

function adm_social_workspaces(): array
{
    if(!adm_table_exists('social_workspaces')) return [];
    return adm_db()->query("SELECT * FROM social_workspaces WHERE active=1 ORDER BY CASE WHEN workspace_type='internal' THEN 0 ELSE 1 END,name,id")->fetchAll()?:[];
}

function adm_social_workspace(int $id): ?array
{
    if($id<=0 || !adm_table_exists('social_workspaces')) return null;
    $st=adm_db()->prepare('SELECT * FROM social_workspaces WHERE id=? AND active=1 LIMIT 1');
    $st->execute([$id]);
    $r=$st->fetch();
    return $r?:null;
}

function adm_social_workspace_brand(array $workspace): array
{
    $brand=json_decode((string)($workspace['brand_json']??'{}'),true);
    return is_array($brand)?$brand:[];
}

function adm_social_slug(string $name): string
{
    $s=mb_strtolower(trim($name));
    if(function_exists('iconv')){
        $x=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$s);
        if(is_string($x)&&$x!=='') $s=$x;
    }
    $s=trim((string)preg_replace('/[^a-z0-9]+/','-',$s),'-');
    return $s!==''?$s:'empresa';
}

function adm_social_workspace_create(string $name,string $type='client'): int
{
    $name=trim($name);
    if($name==='') throw new RuntimeException('Informe o nome da empresa/cliente.');
    if(!in_array($type,['internal','client'],true)) $type='client';

    $base=adm_social_slug($name);$slug=$base;$n=2;
    while(true){
        $st=adm_db()->prepare('SELECT COUNT(*) FROM social_workspaces WHERE slug=?');
        $st->execute([$slug]);
        if((int)$st->fetchColumn()===0) break;
        $slug=$base.'-'.$n++;
    }

    $brand=[
        'brand_name'=>$name,
        'website'=>'',
        'instagram_handle'=>'',
        'facebook_url'=>'',
        'youtube_url'=>'',
        'services'=>'',
        'tone'=>'Profissional, claro e direto.',
        'cta'=>'',
    ];
    adm_db()->prepare("INSERT INTO social_workspaces(name,slug,workspace_type,brand_json,active,created_at,updated_at) VALUES(?,?,?,?,1,NOW(),NOW())")
        ->execute([$name,$slug,$type,json_encode($brand,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    $id=(int)adm_db()->lastInsertId();
    if(adm_table_exists('social_media_sources')){
        adm_db()->prepare("INSERT IGNORE INTO social_media_sources(workspace_id,source_type,enabled,config_json,created_at,updated_at) VALUES(?,'hostgator',1,'{}',NOW(),NOW())")->execute([$id]);
        adm_db()->prepare("INSERT IGNORE INTO social_media_sources(workspace_id,source_type,enabled,config_json,created_at,updated_at) VALUES(?,'upload',1,'{}',NOW(),NOW())")->execute([$id]);
    }
    return $id;
}

function adm_social_workspace_save_brand(int $workspaceId,array $brand): void
{
    if(!adm_social_workspace($workspaceId)) throw new RuntimeException('Workspace social inválido.');
    $clean=[
        'brand_name'=>trim((string)($brand['brand_name']??'')),
        'website'=>trim((string)($brand['website']??'')),
        'instagram_handle'=>trim((string)($brand['instagram_handle']??'')),
        'facebook_url'=>trim((string)($brand['facebook_url']??'')),
        'youtube_url'=>trim((string)($brand['youtube_url']??'')),
        'services'=>trim((string)($brand['services']??'')),
        'tone'=>trim((string)($brand['tone']??'')),
        'cta'=>trim((string)($brand['cta']??'')),
    ];
    adm_db()->prepare('UPDATE social_workspaces SET name=?,brand_json=?,updated_at=NOW() WHERE id=?')
        ->execute([$clean['brand_name']!==''?$clean['brand_name']:(string)adm_social_workspace($workspaceId)['name'],json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$workspaceId]);
}

function adm_social_connection(int $workspaceId): array
{
    $empty=[
        'workspace_id'=>$workspaceId,
        'provider'=>'meta',
        'status'=>'disconnected',
        'secret'=>[],
        'scopes'=>'',
        'connected_at'=>null,
        'last_sync_at'=>null,
        'last_error'=>null,
    ];
    if($workspaceId<=0 || !adm_table_exists('social_connections')) return $empty;
    $st=adm_db()->prepare("SELECT * FROM social_connections WHERE workspace_id=? AND provider='meta' LIMIT 1");
    $st->execute([$workspaceId]);$r=$st->fetch();
    if(!$r) return $empty;
    $secret=[];
    if(!empty($r['secret_enc'])){
        $x=json_decode(adm_decrypt((string)$r['secret_enc']),true);
        if(is_array($x)) $secret=$x;
    }
    $r['secret']=$secret;
    return array_merge($empty,$r);
}

function adm_social_connection_save(int $workspaceId,array $secret,string $status='connected',string $scopes='',?string $error=null): void
{
    $enc=adm_encrypt((string)json_encode($secret,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    $expires=null;
    if(!empty($secret['expires_at'])) $expires=date('Y-m-d H:i:s',(int)$secret['expires_at']);
    $sql="INSERT INTO social_connections(workspace_id,provider,status,secret_enc,scopes,connected_at,access_token_expires_at,last_error,created_at,updated_at)
          VALUES(?,'meta',?,?,?,NOW(),?,?,NOW(),NOW())
          ON DUPLICATE KEY UPDATE status=VALUES(status),secret_enc=VALUES(secret_enc),scopes=VALUES(scopes),
          connected_at=COALESCE(connected_at,VALUES(connected_at)),access_token_expires_at=VALUES(access_token_expires_at),
          last_error=VALUES(last_error),updated_at=NOW()";
    adm_db()->prepare($sql)->execute([$workspaceId,$status,$enc,$scopes,$expires,$error]);
}

function adm_social_connection_token(array $conn): string
{
    $secret=is_array($conn['secret']??null)?$conn['secret']:[];
    $system=trim((string)($secret['system_user_access_token']??''));
    if($system!=='') return $system;
    return trim((string)($secret['user_access_token']??''));
}

function adm_social_connection_mode(array $conn): string
{
    $secret=is_array($conn['secret']??null)?$conn['secret']:[];
    if(trim((string)($secret['system_user_access_token']??''))!=='' || (string)($secret['token_type']??'')==='system_user') return 'system_user';
    return adm_social_connection_token($conn)!==''?'oauth_user':'';
}

function adm_social_connect_system_token(int $workspaceId,string $token): array
{
    if(!adm_social_workspace($workspaceId)) throw new RuntimeException('Workspace social inválido.');
    $token=trim($token);
    if(strlen($token)<40) throw new RuntimeException('Cole o token permanente completo do usuário do sistema Meta.');

    adm_social_connection_save($workspaceId,[
        'system_user_access_token'=>$token,
        'token_type'=>'system_user',
        'expires_at'=>0,
    ],'validating','system_user',null);

    try{
        $result=adm_social_sync_channels($workspaceId);
        if((int)($result['facebook']??0)<1){
            throw new RuntimeException('Token aceito, mas nenhuma Página foi encontrada. Confirme se a Página está atribuída ao usuário do sistema na Meta.');
        }
    }catch(Throwable $e){
        adm_db()->prepare("UPDATE social_connections SET status='error',last_error=?,updated_at=NOW() WHERE workspace_id=? AND provider='meta'")
            ->execute([mb_substr($e->getMessage(),0,2000),$workspaceId]);
        adm_log('SOCIAL_META_SYSTEM_TOKEN_ERROR',['workspace_id'=>$workspaceId,'error'=>$e->getMessage()]);
        throw $e;
    }

    adm_audit('social_meta_system_token_connected','social_workspace',(string)$workspaceId,[
        'facebook'=>(int)($result['facebook']??0),
        'instagram'=>(int)($result['instagram']??0),
        'expires'=>'never',
    ]);
    return $result;
}

function adm_social_meta_scopes(): array
{
    return [
        'pages_show_list',
        'pages_read_engagement',
        'pages_manage_posts',
        'instagram_basic',
        'instagram_content_publish',
    ];
}

function adm_social_meta_auth_url(int $workspaceId): string
{
    if(!adm_social_workspace($workspaceId)) throw new RuntimeException('Empresa social inválida.');
    $int=adm_social_meta_integration();
    if(empty($int['configured'])) throw new RuntimeException('Configure o App ID e App Secret da Meta primeiro.');

    $state=bin2hex(random_bytes(24));
    $_SESSION['social_meta_oauth']=[
        'state'=>$state,
        'workspace_id'=>$workspaceId,
        'created_at'=>time(),
    ];
    $v=adm_social_meta_graph_version();
    return 'https://www.facebook.com/'.$v.'/dialog/oauth?'.http_build_query([
        'client_id'=>(string)$int['config']['app_id'],
        'redirect_uri'=>adm_social_callback_url(),
        'state'=>$state,
        'response_type'=>'code',
        'scope'=>implode(',',adm_social_meta_scopes()),
        'auth_type'=>'rerequest',
    ]);
}

function adm_social_http_json(string $method,string $url,array $params=[]): array
{
    if(!function_exists('curl_init')) throw new RuntimeException('A extensão cURL não está disponível.');
    $method=strtoupper($method);
    if($method==='GET' && $params){
        $url.=(str_contains($url,'?')?'&':'?').http_build_query($params);
    }
    $ch=curl_init($url);
    $opts=[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>10,
        CURLOPT_TIMEOUT=>60,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_HTTPHEADER=>['Accept: application/json'],
    ];
    if($method!=='GET'){
        $opts[CURLOPT_CUSTOMREQUEST]=$method;
        $opts[CURLOPT_POSTFIELDS]=http_build_query($params);
        $opts[CURLOPT_HTTPHEADER]=['Accept: application/json','Content-Type: application/x-www-form-urlencoded'];
    }
    curl_setopt_array($ch,$opts);
    $body=curl_exec($ch);$err=(string)curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($body===false) throw new RuntimeException('Falha de rede Meta: '.$err);
    $json=json_decode((string)$body,true);if(!is_array($json)) $json=[];
    if($code<200 || $code>=300 || isset($json['error'])){
        $msg=(string)($json['error']['message']??('HTTP '.$code));
        $type=(string)($json['error']['type']??'');
        $sub=(string)($json['error']['error_subcode']??'');
        throw new RuntimeException('Meta API: '.$msg.($type!==''?' · '.$type:'').($sub!==''?' · '.$sub:''));
    }
    return $json;
}

function adm_social_graph(string $method,string $path,string $token,array $params=[]): array
{
    $v=adm_social_meta_graph_version();
    $params['access_token']=$token;
    return adm_social_http_json($method,'https://graph.facebook.com/'.$v.'/'.ltrim($path,'/'),$params);
}

function adm_social_oauth_callback(string $code,string $state): int
{
    $session=$_SESSION['social_meta_oauth']??null;
    if(!is_array($session)||empty($session['state'])||!hash_equals((string)$session['state'],$state)) throw new RuntimeException('Estado OAuth da Meta inválido.');
    unset($_SESSION['social_meta_oauth']);
    if((int)($session['created_at']??0)<time()-900) throw new RuntimeException('A autorização da Meta expirou. Inicie novamente.');
    $workspaceId=(int)($session['workspace_id']??0);
    if(!adm_social_workspace($workspaceId)) throw new RuntimeException('Empresa da autorização não encontrada.');
    if(trim($code)==='') throw new RuntimeException('A Meta não retornou o código de autorização.');

    $int=adm_social_meta_integration();
    if(empty($int['configured'])) throw new RuntimeException('Credenciais Meta não configuradas.');
    $v=adm_social_meta_graph_version();
    $short=adm_social_http_json('GET','https://graph.facebook.com/'.$v.'/oauth/access_token',[
        'client_id'=>(string)$int['config']['app_id'],
        'client_secret'=>(string)$int['secret'],
        'redirect_uri'=>adm_social_callback_url(),
        'code'=>$code,
    ]);
    $token=(string)($short['access_token']??'');
    if($token==='') throw new RuntimeException('A Meta não retornou access token.');

    // Exchange for a long-lived user token when supported.
    try{
        $long=adm_social_http_json('GET','https://graph.facebook.com/'.$v.'/oauth/access_token',[
            'grant_type'=>'fb_exchange_token',
            'client_id'=>(string)$int['config']['app_id'],
            'client_secret'=>(string)$int['secret'],
            'fb_exchange_token'=>$token,
        ]);
        if(!empty($long['access_token'])) $short=$long;
    }catch(Throwable $e){
        adm_log('SOCIAL_META_LONG_TOKEN_FALLBACK',['workspace_id'=>$workspaceId,'error'=>$e->getMessage()]);
    }

    $token=(string)($short['access_token']??$token);
    $expiresIn=max(0,(int)($short['expires_in']??0));
    $secret=[
        'user_access_token'=>$token,
        'token_type'=>'oauth_user',
        'expires_at'=>$expiresIn>0?time()+$expiresIn:0,
    ];
    adm_social_connection_save($workspaceId,$secret,'connected',implode(',',adm_social_meta_scopes()),null);
    adm_social_sync_channels($workspaceId);
    return $workspaceId;
}

function adm_social_channels(int $workspaceId,?string $platform=null): array
{
    if(!adm_table_exists('social_channels')) return [];
    $sql='SELECT * FROM social_channels WHERE workspace_id=? AND active=1';
    $args=[$workspaceId];
    if($platform!==null && $platform!==''){$sql.=' AND platform=?';$args[]=$platform;}
    $sql.=' ORDER BY platform,selected DESC,name,id';
    $st=adm_db()->prepare($sql);$st->execute($args);
    return $st->fetchAll()?:[];
}

function adm_social_selected_channel(int $workspaceId,string $platform): ?array
{
    $st=adm_db()->prepare('SELECT * FROM social_channels WHERE workspace_id=? AND platform=? AND active=1 AND selected=1 ORDER BY id LIMIT 1');
    $st->execute([$workspaceId,$platform]);$r=$st->fetch();
    if(!$r) return null;
    if(!empty($r['access_token_enc'])) $r['access_token']=adm_decrypt((string)$r['access_token_enc']);
    else $r['access_token']='';
    return $r;
}

function adm_social_sync_channels(int $workspaceId): array
{
    $conn=adm_social_connection($workspaceId);
    $token=adm_social_connection_token($conn);
    if($token==='') throw new RuntimeException('Conecte a empresa à Meta primeiro.');

    $pages=adm_social_graph('GET','me/accounts',$token,[
        'fields'=>'name,access_token,tasks,instagram_business_account',
        'limit'=>100,
    ]);
    $foundFb=0;$foundIg=0;$seenFb=[];$seenIg=[];
    foreach(($pages['data']??[]) as $p){
        if(!is_array($p)||empty($p['id'])||empty($p['access_token'])) continue;
        $pageId=(string)$p['id'];$pageToken=(string)$p['access_token'];$name=(string)($p['name']??('Página '.$pageId));
        $seenFb[]=$pageId;
        $enc=adm_encrypt($pageToken);
        $meta=['tasks'=>$p['tasks']??[]];
        $sql="INSERT INTO social_channels(workspace_id,platform,remote_id,parent_remote_id,name,username,access_token_enc,meta_json,selected,active,last_sync_at,created_at,updated_at)
              VALUES(?,'facebook',?,NULL,?,NULL,?,?,0,1,NOW(),NOW(),NOW())
              ON DUPLICATE KEY UPDATE name=VALUES(name),access_token_enc=VALUES(access_token_enc),meta_json=VALUES(meta_json),active=1,last_sync_at=NOW(),updated_at=NOW()";
        adm_db()->prepare($sql)->execute([$workspaceId,$pageId,$name,$enc,json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
        $foundFb++;

        $igId=(string)($p['instagram_business_account']['id']??'');
        if($igId!==''){
            $seenIg[]=$igId;
            $igName='Instagram '.$igId;$username='';
            try{
                $profile=adm_social_graph('GET',$igId,$pageToken,['fields'=>'username,name,profile_picture_url']);
                $username=(string)($profile['username']??'');
                $igName=(string)($profile['name']??($username!==''?'@'.$username:$igName));
                $igMeta=['profile_picture_url'=>$profile['profile_picture_url']??''];
            }catch(Throwable $e){
                $igMeta=['profile_error'=>$e->getMessage()];
            }
            $sql="INSERT INTO social_channels(workspace_id,platform,remote_id,parent_remote_id,name,username,access_token_enc,meta_json,selected,active,last_sync_at,created_at,updated_at)
                  VALUES(?,'instagram',?,?,?,?,?,?,0,1,NOW(),NOW(),NOW())
                  ON DUPLICATE KEY UPDATE parent_remote_id=VALUES(parent_remote_id),name=VALUES(name),username=VALUES(username),
                  access_token_enc=VALUES(access_token_enc),meta_json=VALUES(meta_json),active=1,last_sync_at=NOW(),updated_at=NOW()";
            adm_db()->prepare($sql)->execute([$workspaceId,$igId,$pageId,$igName,$username,$enc,json_encode($igMeta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
            $foundIg++;
        }
    }

    // Auto-select only when there is exactly one option for a platform. This avoids
    // accidentally publishing a client's content on another Page managed by the same user.
    foreach(['facebook','instagram'] as $platform){
        $rows=adm_social_channels($workspaceId,$platform);
        if(count($rows)===1){
            adm_db()->prepare('UPDATE social_channels SET selected=1 WHERE id=?')->execute([(int)$rows[0]['id']]);
        }
    }

    adm_db()->prepare("UPDATE social_connections SET status='connected',last_sync_at=NOW(),last_error=NULL,updated_at=NOW() WHERE workspace_id=? AND provider='meta'")
        ->execute([$workspaceId]);
    adm_audit('social_channels_synced','social_workspace',(string)$workspaceId,['facebook'=>$foundFb,'instagram'=>$foundIg]);
    return ['facebook'=>$foundFb,'instagram'=>$foundIg];
}

function adm_social_select_channel(int $workspaceId,int $channelId): void
{
    $st=adm_db()->prepare('SELECT * FROM social_channels WHERE id=? AND workspace_id=? AND active=1 LIMIT 1');
    $st->execute([$channelId,$workspaceId]);$ch=$st->fetch();
    if(!$ch) throw new RuntimeException('Canal social inválido.');
    $platform=(string)$ch['platform'];
    adm_db()->beginTransaction();
    try{
        adm_db()->prepare('UPDATE social_channels SET selected=0,updated_at=NOW() WHERE workspace_id=? AND platform=?')->execute([$workspaceId,$platform]);
        adm_db()->prepare('UPDATE social_channels SET selected=1,updated_at=NOW() WHERE id=?')->execute([$channelId]);
        adm_db()->commit();
    }catch(Throwable $e){adm_db()->rollBack();throw $e;}
    adm_audit('social_channel_selected','social_channel',(string)$channelId,['workspace_id'=>$workspaceId,'platform'=>$platform]);
}

function adm_social_disconnect(int $workspaceId): void
{
    adm_db()->prepare("UPDATE social_connections SET status='disconnected',secret_enc='',last_error=NULL,updated_at=NOW() WHERE workspace_id=? AND provider='meta'")->execute([$workspaceId]);
    adm_db()->prepare("UPDATE social_channels SET access_token_enc='',selected=0,active=0,updated_at=NOW() WHERE workspace_id=?")->execute([$workspaceId]);
    adm_audit('social_meta_disconnected','social_workspace',(string)$workspaceId);
}

function adm_social_posts(int $workspaceId,int $limit=40): array
{
    $st=adm_db()->prepare('SELECT * FROM social_posts WHERE workspace_id=? ORDER BY id DESC LIMIT '.max(1,min(100,$limit)));
    $st->execute([$workspaceId]);return $st->fetchAll()?:[];
}

function adm_social_posts_page(int $workspaceId,array $filters=[],int $page=1,int $perPage=25): array
{
    $page=max(1,$page);$perPage=max(10,min(50,$perPage));
    $where=['workspace_id=?'];$params=[$workspaceId];

    $status=trim((string)($filters['status']??''));
    if($status==='attention'){
        $where[]="status IN ('draft','review','failed','publishing')";
    }elseif($status==='queue'){
        $where[]="status IN ('approved','scheduled','publishing')";
    }elseif(in_array($status,['draft','published','failed'],true)){
        $where[]='status=?';$params[]=$status;
    }

    $channel=trim((string)($filters['channel']??''));
    if(in_array($channel,['instagram','facebook','youtube'],true)){
        $where[]='JSON_CONTAINS(COALESCE(channels_json,\'[]\'),?)';
        $params[]=json_encode($channel);
    }

    $period=(int)($filters['period']??0);
    if(in_array($period,[7,30,90],true)){
        $where[]='created_at>=DATE_SUB(NOW(),INTERVAL '.$period.' DAY)';
    }

    $q=trim((string)($filters['q']??''));
    if($q!==''){
        if(ctype_digit($q)){
            $where[]='(id=? OR title LIKE ?)';$params[]=(int)$q;$params[]='%'.$q.'%';
        }else{
            $where[]='title LIKE ?';$params[]='%'.$q.'%';
        }
    }

    $sqlWhere=implode(' AND ',$where);
    $count=adm_db()->prepare('SELECT COUNT(*) FROM social_posts WHERE '.$sqlWhere);
    $count->execute($params);$total=(int)$count->fetchColumn();
    $pages=max(1,(int)ceil($total/$perPage));$page=min($page,$pages);$offset=($page-1)*$perPage;

    $st=adm_db()->prepare('SELECT * FROM social_posts WHERE '.$sqlWhere.' ORDER BY id DESC LIMIT '.$perPage.' OFFSET '.$offset);
    $st->execute($params);
    return ['items'=>$st->fetchAll()?:[],'total'=>$total,'page'=>$page,'pages'=>$pages,'per_page'=>$perPage];
}

function adm_social_post(int $id): ?array
{
    $st=adm_db()->prepare('SELECT * FROM social_posts WHERE id=? LIMIT 1');$st->execute([$id]);$r=$st->fetch();return $r?:null;
}

function adm_social_ai_schema(): array
{
    return [
        'type'=>'object',
        'properties'=>[
            'title'=>['type'=>'string'],
            'instagram_caption'=>['type'=>'string'],
            'facebook_caption'=>['type'=>'string'],
            'youtube_title'=>['type'=>'string'],
            'youtube_description'=>['type'=>'string'],
        ],
        'required'=>['title','instagram_caption','facebook_caption','youtube_title','youtube_description'],
    ];
}

function adm_social_generate_ai(int $workspaceId,string $topic,string $mediaType,string $mediaUrl,array $channels,int $mediaAssetId=0): int
{
    $workspace=adm_social_workspace($workspaceId);
    if(!$workspace) throw new RuntimeException('Workspace social inválido.');
    $topic=trim($topic);
    if($topic==='') throw new RuntimeException('Informe o assunto do conteúdo.');
    if(!in_array($mediaType,['text','image','reel','video'],true)) $mediaType='image';
    $brand=adm_social_workspace_brand($workspace);
    $channels=array_values(array_intersect(['instagram','facebook','youtube'],$channels));
    if(!$channels) $channels=adm_social_connected_meta_channels($workspaceId);
    if(in_array('youtube',$channels,true) && !in_array($mediaType,['reel','video'],true)) throw new RuntimeException('YouTube precisa de vídeo. Escolha Reel/vídeo ou desmarque YouTube.');

    $asset=null;
    if($mediaType!=='text' && $mediaAssetId<=0 && function_exists('adm_social_media_pick_asset')){
        $asset=adm_social_media_pick_asset($workspaceId,$mediaType);
        if($asset) $mediaAssetId=(int)$asset['id'];
    }
    if($mediaAssetId>0 && function_exists('adm_social_media_asset')){
        $asset=$asset?:adm_social_media_asset($mediaAssetId);
        if(!$asset||(int)$asset['workspace_id']!==$workspaceId) throw new RuntimeException('A mídia escolhida não pertence a este workspace.');
        $expected=in_array($mediaType,['reel','video'],true)?'video':'image';
        if((string)$asset['media_type']!==$expected) throw new RuntimeException('O formato escolhido não combina com a mídia do acervo.');
    }

    $mediaContext='';
    if($asset){
        $mediaContext="Mídia do acervo: ".(string)$asset['original_name'].". Tipo: ".(string)$asset['media_type'].". Não invente detalhes visuais que não estejam no briefing.\n";
    }elseif($mediaUrl!==''){
        $mediaContext="Existe uma mídia associada nesta URL: ".$mediaUrl.". Não diga que viu detalhes que não foram fornecidos.\n";
    }

    $prompt="Você é o Social Media da empresa abaixo. Crie copy em português do Brasil pronta para revisão humana.\n".
        "Não invente preços, números, certificações, resultados, endereços, elementos visuais ou promessas. Se o briefing não trouxer um fato, não crie.\n".
        "Instagram: texto natural, visual, CTA coerente e hashtags moderadas/relevantes.\n".
        "Facebook: adapte o texto; não apenas copie o Instagram. Pode ser um pouco mais explicativo.\n".
        "YouTube: gere título objetivo (até 100 caracteres) e descrição útil, sem clickbait enganoso.\n".
        "Marca: ".(string)($brand['brand_name']??$workspace['name'])."\n".
        "Site: ".(string)($brand['website']??'')."\n".
        "Instagram: ".(string)($brand['instagram_handle']??'')."\n".
        "Facebook: ".(string)($brand['facebook_url']??'')."\n".
        "YouTube: ".(string)($brand['youtube_url']??'')."\n".
        "Serviços/escopo: ".(string)($brand['services']??'')."\n".
        "Tom: ".(string)($brand['tone']??'Profissional, claro e direto.')."\n".
        "CTA preferencial: ".(string)($brand['cta']??'')."\n".
        "Formato de mídia: ".$mediaType."\n".
        "Canais desejados: ".implode(', ',$channels)."\n".
        "Briefing: ".$topic."\n".$mediaContext.
        "Retorne título interno, legenda Instagram, legenda Facebook, título YouTube e descrição YouTube.";

    $r=adm_gemini_request($prompt,null,null,adm_social_ai_schema(),null,'social_copy');
    if(empty($r['ok'])) throw new RuntimeException((string)($r['message']??'A IA não conseguiu gerar o conteúdo.'));
    $data=json_decode((string)($r['detail']??''),true);
    if(!is_array($data)) throw new RuntimeException('A IA respondeu em formato inválido. Tente novamente.');

    $title=trim((string)($data['title']??'Conteúdo social'));
    $ig=trim((string)($data['instagram_caption']??''));
    $fb=trim((string)($data['facebook_caption']??''));
    $ytTitle=trim((string)($data['youtube_title']??$title));
    $ytDesc=trim((string)($data['youtube_description']??''));
    if($ig===''&&$fb===''&&$ytDesc==='') throw new RuntimeException('A IA não retornou textos utilizáveis.');

    $sql="INSERT INTO social_posts(workspace_id,title,topic,media_type,media_url,media_asset_id,instagram_caption,facebook_caption,youtube_title,youtube_description,youtube_privacy,status,channels_json,ai_model,ai_meta_json,created_by,created_at,updated_at)
          VALUES(?,?,?,?,?,?,?,?,?,?,'private','draft',?,?,?,?,NOW(),NOW())";
    adm_db()->prepare($sql)->execute([
        $workspaceId,$title,$topic,$mediaType,$mediaUrl,$mediaAssetId?:null,$ig,$fb,$ytTitle,$ytDesc,
        json_encode($channels,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        (string)($r['model']??''),
        json_encode(['fallback_used'=>$r['fallback_used']??false,'attempted_models'=>$r['attempted_models']??[],'auto_media'=>(bool)$asset],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        (int)(adm_user()['id']??0)?:null,
    ]);
    $id=(int)adm_db()->lastInsertId();
    if($mediaAssetId>0&&function_exists('adm_social_media_mark_reserved')) adm_social_media_mark_reserved($mediaAssetId,$id);
    adm_audit('social_ai_draft_created','social_post',(string)$id,['workspace_id'=>$workspaceId,'channels'=>$channels,'media_type'=>$mediaType,'media_asset_id'=>$mediaAssetId]);
    return $id;
}

function adm_social_post_save(int $workspaceId,int $postId,array $data): void
{
    $post=adm_social_post($postId);
    if(!$post||(int)$post['workspace_id']!==$workspaceId) throw new RuntimeException('Post social inválido.');
    if(in_array((string)$post['status'],['publishing','published'],true)) throw new RuntimeException('Este post já está em publicação/publicado.');
    $title=trim((string)($data['title']??$post['title']));
    $ig=trim((string)($data['instagram_caption']??$post['instagram_caption']));
    $fb=trim((string)($data['facebook_caption']??$post['facebook_caption']));
    $ytTitle=trim((string)($data['youtube_title']??($post['youtube_title']??$title)));
    $ytDesc=trim((string)($data['youtube_description']??($post['youtube_description']??'')));
    $ytPrivacy=(string)($data['youtube_privacy']??($post['youtube_privacy']??'private'));
    if(!in_array($ytPrivacy,['private','unlisted','public'],true))$ytPrivacy='private';
    $mediaType=(string)($data['media_type']??$post['media_type']);
    if(!in_array($mediaType,['text','image','reel','video'],true)) $mediaType='image';
    $mediaUrl=trim((string)($data['media_url']??$post['media_url']));
    $mediaAssetId=(int)($data['media_asset_id']??($post['media_asset_id']??0));
    if($mediaAssetId>0&&function_exists('adm_social_media_asset')){
        $asset=adm_social_media_asset($mediaAssetId);
        if(!$asset||(int)$asset['workspace_id']!==$workspaceId)throw new RuntimeException('Mídia do acervo inválida.');
    }
    adm_db()->prepare("UPDATE social_posts SET title=?,instagram_caption=?,facebook_caption=?,youtube_title=?,youtube_description=?,youtube_privacy=?,media_type=?,media_url=?,media_asset_id=?,status=IF(status='failed','draft',status),last_error=NULL,updated_at=NOW() WHERE id=?")
        ->execute([$title,$ig,$fb,$ytTitle,$ytDesc,$ytPrivacy,$mediaType,$mediaUrl,$mediaAssetId?:null,$postId]);
    if($mediaAssetId>0&&function_exists('adm_social_media_mark_reserved'))adm_social_media_mark_reserved($mediaAssetId,$postId);
}

function adm_social_connected_meta_channels(int $workspaceId): array
{
    $out=[];
    foreach(['instagram','facebook'] as $platform){
        $ch=adm_social_selected_channel($workspaceId,$platform);
        if(!$ch) continue;
        if(trim((string)($ch['access_token']??''))==='') continue;
        $out[]=$platform;
    }
    return $out;
}

function adm_social_connected_publish_channels(int $workspaceId,bool $includeYoutube=true): array
{
    $out=adm_social_connected_meta_channels($workspaceId);
    if($includeYoutube && function_exists('adm_social_youtube_connection')){
        $yt=adm_social_selected_channel($workspaceId,'youtube');
        $conn=adm_social_youtube_connection($workspaceId);
        if($yt && (string)($conn['status']??'')==='connected') $out[]='youtube';
    }
    return array_values(array_unique($out));
}

function adm_social_autopilot_quality_gate(int $workspaceId,int $postId,array $channels): array
{
    $post=adm_social_post($postId);
    if(!$post||(int)$post['workspace_id']!==$workspaceId){
        return ['ok'=>false,'score'=>0,'message'=>'Post social inválido.'];
    }

    $channels=array_values(array_unique(array_intersect(['instagram','facebook','youtube'],$channels)));
    if(!$channels) return ['ok'=>false,'score'=>0,'message'=>'Nenhum canal elegível.'];

    $issues=[];$score=100;
    $mediaType=(string)($post['media_type']??'');
    $mediaAssetId=(int)($post['media_asset_id']??0);
    $mediaUrl=trim((string)($post['media_url']??''));
    $ig=trim((string)($post['instagram_caption']??''));
    $fb=trim((string)($post['facebook_caption']??''));

    if(!in_array($mediaType,['image','reel','video'],true)){ $issues[]='tipo de mídia'; $score-=35; }
    if($mediaAssetId<=0&&$mediaUrl===''){ $issues[]='mídia ausente'; $score-=45; }
    if(in_array('instagram',$channels,true)&&mb_strlen($ig)<60){ $issues[]='legenda Instagram curta'; $score-=15; }
    if(in_array('facebook',$channels,true)&&mb_strlen($fb)<60){ $issues[]='legenda Facebook curta'; $score-=15; }
    if(in_array('youtube',$channels,true)&&!in_array($mediaType,['reel','video'],true)){ $issues[]='YouTube exige vídeo'; $score-=45; }
    if(in_array('youtube',$channels,true)&&$mediaAssetId<=0){ $issues[]='vídeo da Biblioteca ausente para YouTube'; $score-=45; }

    $bad='/\b(lorem ipsum|texto de teste|undefined|null|placeholder|resultado garantido|primeiro lugar garantido|vendas garantidas)\b/iu';
    if(($ig!==''&&preg_match($bad,$ig))||($fb!==''&&preg_match($bad,$fb))){
        $issues[]='texto de baixa qualidade/promessa indevida';$score-=45;
    }

    foreach($channels as $platform){
        $ch=adm_social_selected_channel($workspaceId,$platform);
        if(!$ch){
            $issues[]='canal '.$platform.' desconectado';$score-=40;
            continue;
        }
        if(in_array($platform,['instagram','facebook'],true)&&trim((string)($ch['access_token']??''))===''){
            $issues[]='token '.$platform.' ausente';$score-=40;
        }
        if($platform==='youtube' && function_exists('adm_social_youtube_connection')){
            $conn=adm_social_youtube_connection($workspaceId);
            if((string)($conn['status']??'')!=='connected'){
                $issues[]='YouTube desconectado';$score-=40;
            }
        }
    }

    $metaChannels=array_values(array_intersect(['instagram','facebook'],$channels));
    if($metaChannels){
        try{
            $st=adm_db()->prepare("SELECT COUNT(*) FROM social_posts
                WHERE workspace_id=? AND id<>?
                  AND status IN ('approved','scheduled','publishing','published')
                  AND created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY)
                  AND ((?<>'' AND instagram_caption=?) OR (?<>'' AND facebook_caption=?))");
            $st->execute([$workspaceId,$postId,$ig,$ig,$fb,$fb]);
            if((int)$st->fetchColumn()>0){$issues[]='copy duplicada recente';$score-=35;}
        }catch(Throwable){}
    }

    $sourceType=(string)($post['source_type']??'');
    if($mediaType==='image' && in_array($sourceType,['social_image_autopilot','radar'],true)){
        $meta=json_decode((string)($post['ai_meta_json']??'{}'),true);
        if(!is_array($meta)) $meta=[];
        if(empty($meta['typography_lock_passed'])){
            $issues[]='Typography Lock ausente/não aprovado';
            $score-=100;
        }
    }

    if($mediaType==='image'
        && function_exists('adm_social_image_autopilot_post_local_path')
        && function_exists('adm_social_image_autopilot_recent_visual_match')){
        try{
            $path=adm_social_image_autopilot_post_local_path($post);
            if($path!==''){
                $bytes=@file_get_contents($path);
                if(is_string($bytes)&&strlen($bytes)>1000){
                    $visual=adm_social_image_autopilot_recent_visual_match($workspaceId,$bytes,$postId,100,false);
                    if(!empty($visual['duplicate'])){
                        $issues[]='imagem repetida/visualmente duplicada';
                        $score-=100;
                    }
                }
            }
        }catch(Throwable $e){
            adm_log('SOCIAL_VISUAL_GATE_CHECK_ERROR',[
                'workspace_id'=>$workspaceId,'post_id'=>$postId,'error'=>$e->getMessage()
            ]);
        }
    }

    $score=max(0,min(100,$score));
    return [
        'ok'=>$score>=80&&!$issues,
        'score'=>$score,
        'message'=>$issues?implode(', ',$issues):'Quality Gate aprovado',
        'issues'=>$issues,
    ];
}

function adm_social_autopilot_sync_enabled(): bool
{
    return (bool)adm_setting('social_autopilot_sync_enabled',true);
}

function adm_social_autopilot_last_meta_published_at(int $workspaceId): string
{
    try{
        if(adm_table_exists('social_publications')){
            $st=adm_db()->prepare("SELECT MAX(published_at) FROM social_publications
                WHERE workspace_id=? AND channel IN ('instagram','facebook')
                  AND status='published' AND published_at IS NOT NULL");
            $st->execute([$workspaceId]);
            $last=trim((string)($st->fetchColumn()?:''));
            if($last!=='') return $last;
        }
    }catch(Throwable){}
    try{
        $st=adm_db()->prepare("SELECT MAX(published_at) FROM social_posts
            WHERE workspace_id=? AND status='published' AND published_at IS NOT NULL");
        $st->execute([$workspaceId]);
        return trim((string)($st->fetchColumn()?:''));
    }catch(Throwable){
        return '';
    }
}

function adm_social_autopilot_active_publish_job(int $workspaceId): array
{
    try{
        $st=adm_db()->prepare("SELECT j.id,j.status,j.run_after,p.id post_id,p.status post_status
            FROM jobs j
            INNER JOIN social_posts p ON p.publish_job_id=j.id
            WHERE j.type='social_publish' AND p.workspace_id=?
              AND (
                j.status='processing'
                OR (j.status IN ('pending','retry') AND j.run_after<=DATE_ADD(NOW(),INTERVAL 5 MINUTE))
              )
            ORDER BY CASE j.status WHEN 'processing' THEN 0 ELSE 1 END,j.run_after ASC,j.id ASC
            LIMIT 1");
        $st->execute([$workspaceId]);
        return $st->fetch()?:[];
    }catch(Throwable){
        return [];
    }
}

function adm_social_autopilot_generation_inflight(int $workspaceId): array
{
    try{
        $st=adm_db()->prepare("SELECT id,status,run_after FROM jobs
            WHERE type='social_image_autopilot'
              AND status IN ('pending','processing','retry')
              AND CAST(JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.workspace_id')) AS UNSIGNED)=?
            ORDER BY id DESC LIMIT 1");
        $st->execute([$workspaceId]);
        $row=$st->fetch();
        if($row) return ['type'=>'image','id'=>(int)$row['id'],'status'=>(string)$row['status']];
    }catch(Throwable){}

    try{
        $workspace=adm_social_workspace($workspaceId);
        if((string)($workspace['slug']??'')==='cotativa'){
            $st=adm_db()->query("SELECT article_slug,video_status FROM radar_content_meta
                WHERE COALESCE(video_status,'') IN ('queued','generating','remote_queued','rendering_remote')
                ORDER BY updated_at DESC LIMIT 1");
            $row=$st->fetch();
            if($row) return ['type'=>'video','id'=>(string)$row['article_slug'],'status'=>(string)$row['video_status']];
        }
    }catch(Throwable){}

    return [];
}

function adm_social_publication_continuity_key(int $workspaceId,string $suffix): string
{
    return 'social_autopilot_'.$workspaceId.'_continuity_'.$suffix;
}

function adm_social_publication_continuity_mark(int $workspaceId,string $status,string $reason='',array $meta=[]): void
{
    adm_set_setting(adm_social_publication_continuity_key($workspaceId,'status'),$status);
    adm_set_setting(adm_social_publication_continuity_key($workspaceId,'reason'),mb_substr($reason,0,600));
    adm_set_setting(adm_social_publication_continuity_key($workspaceId,'updated_at'),adm_now());
    if($meta) adm_set_setting(adm_social_publication_continuity_key($workspaceId,'meta'),$meta,'json');
}

function adm_social_publication_continuity_state(int $workspaceId): array
{
    $mode=(string)adm_setting('social_autopilot_media_mode','video_first');
    if(!in_array($mode,['video_first','video_only','mixed'],true)) $mode='video_first';

    $grace=max(5,min(120,(int)adm_setting('social_publication_video_grace_minutes',20)));
    $silenceThreshold=max(30,min(1440,(int)adm_setting('social_publication_silence_minutes',180)));
    $gap=max(15,min(1440,(int)adm_setting('social_autopilot_publish_gap_minutes',90)));
    $last=adm_social_autopilot_last_meta_published_at($workspaceId);
    $lastTs=$last!==''?strtotime($last):false;
    $silenceMinutes=$lastTs!==false?(int)floor(max(0,time()-$lastTs)/60):999999;
    $windowOpen=$lastTs===false || $lastTs+($gap*60)<=time()+30;

    $videoReady=false;$videoReadyId=0;
    try{
        if(adm_table_exists('social_media_assets')){
            $st=adm_db()->prepare("SELECT s.id
                FROM social_media_assets s
                WHERE s.workspace_id=?
                  AND s.media_type='video'
                  AND s.source_key LIKE 'radar-video:%'
                  AND s.status IN ('ready','reserved')
                  AND COALESCE(s.use_count,0)=0
                  AND NOT EXISTS (
                    SELECT 1
                    FROM social_publications sp
                    INNER JOIN social_posts p ON p.id=sp.post_id
                    WHERE p.workspace_id=s.workspace_id
                      AND p.media_asset_id=s.id
                      AND sp.status='published'
                      AND sp.channel IN ('instagram','facebook')
                  )
                ORDER BY s.id DESC LIMIT 1");
            $st->execute([$workspaceId]);
            $videoReadyId=(int)($st->fetchColumn()?:0);
            $videoReady=$videoReadyId>0;
        }
    }catch(Throwable){}

    if(!$videoReady){
        try{
            $st=adm_db()->prepare("SELECT id FROM social_posts
                WHERE workspace_id=?
                  AND source_type='radar_video'
                  AND media_type IN ('reel','video')
                  AND status IN ('draft','review','approved','scheduled','failed')
                  AND (COALESCE(media_asset_id,0)>0 OR COALESCE(media_url,'')<>'')
                ORDER BY id DESC LIMIT 1");
            $st->execute([$workspaceId]);
            $videoReadyId=(int)($st->fetchColumn()?:0);
            $videoReady=$videoReadyId>0;
        }catch(Throwable){}
    }

    $videoInflight=false;$videoInflightSlug='';$videoInflightStatus='';$videoAgeMinutes=0;
    try{
        $st=adm_db()->query("SELECT article_slug,video_status,updated_at
            FROM radar_content_meta
            WHERE COALESCE(video_status,'') IN ('queued','generating','remote_queued','rendering_remote')
            ORDER BY updated_at DESC LIMIT 1");
        $row=$st->fetch();
        if($row){
            $videoInflight=true;
            $videoInflightSlug=(string)$row['article_slug'];
            $videoInflightStatus=(string)$row['video_status'];
            $updated=strtotime((string)($row['updated_at']??''))?:time();
            $videoAgeMinutes=(int)floor(max(0,time()-$updated)/60);
        }
    }catch(Throwable){}

    $circuitUntil=trim((string)adm_setting('radar_video_github_circuit_until',''));
    $circuitTs=$circuitUntil!==''?strtotime($circuitUntil):false;
    $circuitActive=$circuitTs!==false&&$circuitTs>time();
    $circuitReason=trim((string)adm_setting('radar_video_github_circuit_reason',''));

    $fallbackAllowed=false;$reason='video_primary';
    if($mode==='mixed'){
        $fallbackAllowed=true;$reason='mixed_mode';
    }elseif($mode==='video_only'){
        $fallbackAllowed=false;$reason='video_only';
    }elseif($videoReady){
        $fallbackAllowed=false;$reason='video_ready';
    }elseif($circuitActive){
        $fallbackAllowed=true;$reason='video_renderer_cooldown';
    }elseif(!$videoInflight){
        $fallbackAllowed=true;$reason='no_video_ready_or_inflight';
    }elseif($silenceMinutes>=$silenceThreshold){
        $fallbackAllowed=true;$reason='silence_watchdog';
    }elseif($videoAgeMinutes>=$grace){
        $fallbackAllowed=true;$reason='video_grace_expired';
    }else{
        $fallbackAllowed=false;$reason='waiting_video_grace';
    }

    return [
        'mode'=>$mode,
        'video_ready'=>$videoReady,
        'video_ready_id'=>$videoReadyId,
        'video_inflight'=>$videoInflight,
        'video_inflight_slug'=>$videoInflightSlug,
        'video_inflight_status'=>$videoInflightStatus,
        'video_age_minutes'=>$videoAgeMinutes,
        'video_grace_minutes'=>$grace,
        'circuit_active'=>$circuitActive,
        'circuit_until'=>$circuitUntil,
        'circuit_reason'=>$circuitReason,
        'fallback_allowed'=>$fallbackAllowed,
        'reason'=>$reason,
        'last_published_at'=>$last,
        'silence_minutes'=>$silenceMinutes,
        'silence_threshold_minutes'=>$silenceThreshold,
        'publish_window_open'=>$windowOpen,
        'gap_minutes'=>$gap,
    ];
}

function adm_social_publication_continuity_candidates(int $workspaceId,string $kind,int $limit=8): array
{
    $limit=max(1,min(20,$limit));
    try{
        if($kind==='video'){
            $st=adm_db()->prepare("SELECT p.id,p.source_type,p.source_ref,p.media_type,p.created_at
                FROM social_posts p
                WHERE p.workspace_id=?
                  AND p.status IN ('draft','review','failed')
                  AND p.source_type='radar_video'
                  AND p.media_type IN ('reel','video')
                  AND (COALESCE(p.media_asset_id,0)>0 OR COALESCE(p.media_url,'')<>'')
                  AND NOT EXISTS (
                    SELECT 1 FROM social_posts p2
                    INNER JOIN social_publications sp2 ON sp2.post_id=p2.id
                    WHERE p2.workspace_id=p.workspace_id
                      AND p2.id<>p.id
                      AND COALESCE(p2.source_ref,'')<>''
                      AND p2.source_ref=p.source_ref
                      AND sp2.status='published'
                      AND sp2.channel IN ('instagram','facebook')
                      AND sp2.published_at>=DATE_SUB(NOW(),INTERVAL 7 DAY)
                  )
                ORDER BY p.id ASC LIMIT ".$limit);
        }else{
            $st=adm_db()->prepare("SELECT p.id,p.source_type,p.source_ref,p.media_type,p.created_at
                FROM social_posts p
                WHERE p.workspace_id=?
                  AND p.status IN ('draft','review','failed')
                  AND p.source_type IN ('social_image_autopilot','radar')
                  AND p.media_type='image'
                  AND (COALESCE(p.media_asset_id,0)>0 OR COALESCE(p.media_url,'')<>'')
                  AND p.created_at>=DATE_SUB(NOW(),INTERVAL 7 DAY)
                  AND (
                    p.source_type='social_image_autopilot'
                    OR EXISTS (
                      SELECT 1 FROM radar_content_meta m
                      WHERE m.article_slug=p.source_ref
                        AND COALESCE(m.social_image_status,'')='ready'
                    )
                  )
                  AND NOT EXISTS (
                    SELECT 1 FROM social_posts p2
                    INNER JOIN social_publications sp2 ON sp2.post_id=p2.id
                    WHERE p2.workspace_id=p.workspace_id
                      AND p2.id<>p.id
                      AND COALESCE(p.source_ref,'')<>''
                      AND p2.source_ref=p.source_ref
                      AND sp2.status='published'
                      AND sp2.channel IN ('instagram','facebook')
                      AND sp2.published_at>=DATE_SUB(NOW(),INTERVAL 7 DAY)
                  )
                ORDER BY CASE p.source_type WHEN 'social_image_autopilot' THEN 0 ELSE 1 END,
                         p.id DESC LIMIT ".$limit);
        }
        $st->execute([$workspaceId]);
        return $st->fetchAll()?:[];
    }catch(Throwable $e){
        adm_log('SOCIAL_CONTINUITY_CANDIDATE_ERROR',['workspace_id'=>$workspaceId,'kind'=>$kind,'error'=>$e->getMessage()]);
        return [];
    }
}

function adm_social_publication_continuity_try_queue(int $workspaceId,array $candidates,string $role): array
{
    foreach($candidates as $row){
        $postId=(int)($row['id']??0);
        if($postId<=0) continue;
        try{
            $metaChannels=adm_social_connected_meta_channels($workspaceId);
            if(!$metaChannels) continue;
            $queued=adm_social_autopilot_queue_publish($workspaceId,$postId,$metaChannels);
            adm_social_publication_continuity_mark(
                $workspaceId,
                $role==='video_primary'?'video_queued':'image_fallback_queued',
                $role==='video_primary'
                    ?'Vídeo disponível → prioridade restaurada.'
                    :'Vídeo indisponível → fallback premium de imagem.',
                [
                    'post_id'=>$postId,
                    'source_type'=>(string)($row['source_type']??''),
                    'source_ref'=>(string)($row['source_ref']??''),
                    'job_id'=>(int)($queued['job_id']??0),
                    'role'=>$role,
                ]
            );
            return [
                'queued'=>1,'status'=>$role,'post_id'=>$postId,
                'job_id'=>(int)($queued['job_id']??0),
                'source_type'=>(string)($row['source_type']??''),
                'source_ref'=>(string)($row['source_ref']??''),
                'quality_score'=>(int)($queued['quality_score']??0),
            ];
        }catch(Throwable $e){
            adm_audit('social_continuity_candidate_skipped','social_post',(string)$postId,[
                'workspace_id'=>$workspaceId,'role'=>$role,'error'=>mb_substr($e->getMessage(),0,500),
            ]);
        }
    }
    return ['queued'=>0,'status'=>'no_valid_candidate'];
}

function adm_social_autopilot_sync_state(int $workspaceId): array
{
    $enabled=adm_social_autopilot_sync_enabled();
    $gap=max(15,min(1440,(int)adm_setting('social_autopilot_publish_gap_minutes',90)));
    $last=adm_social_autopilot_last_meta_published_at($workspaceId);
    $lastTs=$last!==''?strtotime($last):false;
    $nextTs=$lastTs!==false?$lastTs+($gap*60):time();
    $publishJob=adm_social_autopilot_active_publish_job($workspaceId);
    $generation=adm_social_autopilot_generation_inflight($workspaceId);
    $metaChannels=adm_social_connected_meta_channels($workspaceId);
    $channelsReady=count($metaChannels)>0;

    $windowByTime=$nextTs<=time()+30;
    $open=$enabled?$windowByTime && $channelsReady && !$publishJob && !$generation:true;
    $reason='ready';
    if(!$enabled) $reason='sync_disabled';
    elseif(!$channelsReady) $reason='channels_missing';
    elseif($publishJob) $reason='publish_inflight';
    elseif($generation) $reason='generation_inflight';
    elseif(!$windowByTime) $reason='waiting_publish_window';

    $continuity=function_exists('adm_social_publication_continuity_state')
        ?adm_social_publication_continuity_state($workspaceId):[];

    return [
        'enabled'=>$enabled,
        'open'=>$open,
        'reason'=>$reason,
        'channels_ready'=>(bool)$channelsReady,
        'meta_channels'=>$metaChannels,
        'gap_minutes'=>$gap,
        'last_published_at'=>$last,
        'next_publish_at'=>date('Y-m-d H:i:s',max(time(),$nextTs)),
        'seconds_until_open'=>max(0,$nextTs-time()),
        'publish_job'=>$publishJob,
        'generation'=>$generation,
        'continuity'=>$continuity,
        'continuity_status'=>(string)adm_setting(adm_social_publication_continuity_key($workspaceId,'status'),'idle'),
        'continuity_reason'=>(string)adm_setting(adm_social_publication_continuity_key($workspaceId,'reason'),''),
    ];
}

function adm_social_autopilot_sync_ready_for_generation(int $workspaceId): bool
{
    if(!adm_social_autopilot_sync_enabled()) return true;
    $state=adm_social_autopilot_sync_state($workspaceId);
    return !empty($state['open']);
}

function adm_social_autopilot_next_slot(int $workspaceId): string
{
    $gap=max(15,min(1440,(int)adm_setting('social_autopilot_publish_gap_minutes',90)));
    $last=adm_social_autopilot_last_meta_published_at($workspaceId);
    $lastTs=$last!==''?strtotime($last):false;
    $base=$lastTs!==false?max(time(),$lastTs+($gap*60)):time();

    // Considera toda a fila futura deste workspace, não apenas job que roda nos
    // próximos 5 minutos. Isso impede que vários rascunhos automáticos recebam
    // exatamente o mesmo horário quando são promovidos em lote.
    try{
        $st=adm_db()->prepare("SELECT MAX(j.run_after)
            FROM jobs j
            INNER JOIN social_posts p ON p.publish_job_id=j.id
            WHERE j.type='social_publish'
              AND p.workspace_id=?
              AND j.status IN ('pending','retry','processing')");
        $st->execute([$workspaceId]);
        $queuedAt=trim((string)($st->fetchColumn()?:''));
        $queuedTs=$queuedAt!==''?strtotime($queuedAt):false;
        if($queuedTs!==false) $base=max($base,$queuedTs+($gap*60));
    }catch(Throwable){}

    return date('Y-m-d H:i:s',$base);
}

function adm_social_autopilot_sync_promote_due(int $workspaceId): array
{
    if(!adm_social_autopilot_sync_enabled()) return ['promoted'=>0,'status'=>'disabled'];
    $metaChannels=adm_social_connected_meta_channels($workspaceId);
    if(!$metaChannels){
        return ['promoted'=>0,'status'=>'channels_missing'];
    }

    $gap=max(15,min(1440,(int)adm_setting('social_autopilot_publish_gap_minutes',90)));
    $last=adm_social_autopilot_last_meta_published_at($workspaceId);
    $lastTs=$last!==''?strtotime($last):false;
    $nextTs=$lastTs!==false?$lastTs+($gap*60):time();
    if($nextTs>time()+30){
        return ['promoted'=>0,'status'=>'waiting_window','next_publish_at'=>date('Y-m-d H:i:s',$nextTs)];
    }

    try{
        $st=adm_db()->prepare("SELECT j.id job_id,j.status job_status,p.id post_id,p.status post_status
            FROM jobs j
            INNER JOIN social_posts p ON p.publish_job_id=j.id
            WHERE j.type='social_publish' AND p.workspace_id=?
              AND j.status IN ('pending','retry','failed')
            ORDER BY j.run_after ASC,j.id ASC LIMIT 1");
        $st->execute([$workspaceId]);
        $row=$st->fetch();
        if(!$row) return ['promoted'=>0,'status'=>'idle'];

        $jobId=(int)$row['job_id'];$postId=(int)$row['post_id'];
        adm_db()->prepare("UPDATE jobs
            SET status='pending',priority=5,run_after=NOW(),locked_at=NULL,last_error=NULL,
                progress_percent=5,progress_stage='Sync · publicar agora',
                progress_message='Janela Meta liberada; publicação sincronizada.',progress_updated_at=NOW(),updated_at=NOW()
            WHERE id=?")->execute([$jobId]);
        adm_db()->prepare("UPDATE social_posts
            SET status='approved',scheduled_at=NULL,last_error=NULL,updated_at=NOW()
            WHERE id=?")->execute([$postId]);
        $workerWake=function_exists('adm_operation_wake_worker')?adm_operation_wake_worker($jobId):false;
        adm_audit('social_full_autopilot_sync_promoted','social_post',(string)$postId,[
            'workspace_id'=>$workspaceId,'job_id'=>$jobId,'mode'=>'generated_publish_sync','worker_wake'=>$workerWake
        ]);
        return ['promoted'=>1,'status'=>'publish_now','job_id'=>$jobId,'post_id'=>$postId,'worker_wake'=>$workerWake];
    }catch(Throwable $e){
        return ['promoted'=>0,'status'=>'error','error'=>$e->getMessage()];
    }
}

function adm_social_autopilot_sync_repair_ready(int $workspaceId): array
{
    if(!adm_social_autopilot_sync_enabled()) return ['queued'=>0,'status'=>'disabled'];
    $metaChannels=adm_social_connected_meta_channels($workspaceId);
    if(!$metaChannels){
        return ['queued'=>0,'status'=>'channels_missing'];
    }
    if(adm_social_autopilot_active_publish_job($workspaceId)) return ['queued'=>0,'status'=>'publish_inflight'];

    $last=adm_social_autopilot_last_meta_published_at($workspaceId);
    $gap=max(15,min(1440,(int)adm_setting('social_autopilot_publish_gap_minutes',90)));
    $lastTs=$last!==''?strtotime($last):false;
    if($lastTs!==false && $lastTs+($gap*60)>time()+30){
        return ['queued'=>0,'status'=>'waiting_window','next_publish_at'=>date('Y-m-d H:i:s',$lastTs+($gap*60))];
    }

    $state=adm_social_publication_continuity_state($workspaceId);
    $mediaMode=(string)($state['mode']??'video_first');

    // 1) Vídeo sempre tem a primeira chance. Um MP4 social pronto passa pelo
    // mesmo Quality Gate antes de entrar na fila Meta.
    $videoCandidates=adm_social_publication_continuity_candidates($workspaceId,'video',8);
    if($videoCandidates){
        $queued=adm_social_publication_continuity_try_queue($workspaceId,$videoCandidates,'video_primary');
        if(!empty($queued['queued'])){
            $queued['media_mode']=$mediaMode;
            return $queued;
        }
    }

    if($mediaMode==='video_only'){
        adm_social_publication_continuity_mark($workspaceId,'waiting_video','Modo legado video_only: imagem automática bloqueada.',$state);
        return ['queued'=>0,'status'=>'waiting_video','media_mode'=>$mediaMode,'continuity'=>$state];
    }

    // 2) No Video First há uma graça curta para um vídeo realmente em andamento.
    // Renderer em cooldown, silêncio excessivo ou render envelhecido libera imagem.
    if($mediaMode==='video_first'&&empty($state['fallback_allowed'])){
        adm_social_publication_continuity_mark(
            $workspaceId,'waiting_video_grace',
            'Aguardando vídeo dentro da janela de preferência antes do fallback.',
            $state
        );
        return ['queued'=>0,'status'=>'waiting_video_grace','media_mode'=>$mediaMode,'continuity'=>$state];
    }

    // 3) Continuidade: publica a melhor imagem aprovada disponível, priorizando
    // a peça premium do Social Image Autopilot e depois o Radar.
    $imageCandidates=adm_social_publication_continuity_candidates($workspaceId,'image',12);
    if($imageCandidates){
        $queued=adm_social_publication_continuity_try_queue($workspaceId,$imageCandidates,'image_fallback');
        if(!empty($queued['queued'])){
            $queued['media_mode']=$mediaMode;
            $queued['continuity']=$state;
            adm_audit('social_publication_continuity_fallback','workspace',(string)$workspaceId,[
                'reason'=>(string)($state['reason']??'fallback'),
                'post_id'=>(int)($queued['post_id']??0),
                'job_id'=>(int)($queued['job_id']??0),
                'silence_minutes'=>(int)($state['silence_minutes']??0),
                'video_inflight'=>(bool)($state['video_inflight']??false),
                'circuit_active'=>(bool)($state['circuit_active']??false),
            ]);
            return $queued;
        }
    }

    adm_social_publication_continuity_mark(
        $workspaceId,'need_image',
        'Janela social aberta, sem vídeo publicável e sem imagem premium aprovada; geração de fallback liberada.',
        $state
    );
    return ['queued'=>0,'status'=>'need_image','media_mode'=>$mediaMode,'continuity'=>$state];
}

function adm_social_autopilot_queue_publish(int $workspaceId,int $postId,array $channels): array
{
    $post=adm_social_post($postId);
    if(!$post||(int)$post['workspace_id']!==$workspaceId){
        throw new RuntimeException('Post social inválido.');
    }

    $mediaMode=(string)adm_setting('social_autopilot_media_mode','video_first');
    if(!in_array($mediaMode,['video_first','video_only','mixed'],true)) $mediaMode='video_first';
    $sourceType=(string)($post['source_type']??'');
    $mediaType=(string)($post['media_type']??'');
    $automatedSource=in_array($sourceType,['social_image_autopilot','radar','radar_video'],true);

    // video_only fica mantido apenas como modo legado/operacional. No novo
    // video_first, imagem é permitida somente quando o Continuity Guard a seleciona.
    if($mediaMode==='video_only'&&$automatedSource&&!in_array($mediaType,['reel','video'],true)){
        adm_audit('social_video_first_blocked','social_post',(string)$postId,[
            'workspace_id'=>$workspaceId,'source_type'=>$sourceType,'media_type'=>$mediaType,
        ]);
        throw new RuntimeException('Vídeo Only: publicação automática de imagem bloqueada.');
    }

    // Motion V2 Quantity Guard: vídeo pronto continua automático, mas não fura a cadência.
    // Uma peça publicada em vários canais conta como uma única publicação do Radar Video.
    $gate=adm_social_autopilot_quality_gate($workspaceId,$postId,$channels);
    $isReadyVideo=in_array($mediaType,['reel','video'],true) && (int)($post['media_asset_id']??0)>0;
    if(empty($gate['ok']) && !$isReadyVideo) throw new RuntimeException('Social Quality Gate: '.(string)$gate['message']);

    $slot=adm_social_autopilot_next_slot($workspaceId);
    if($isReadyVideo && $sourceType==='radar_video' && function_exists('adm_radar_video_quantity_guard')){
        $quantity=adm_radar_video_quantity_guard($workspaceId);
        if(empty($quantity['allowed'])){
            $slot=(string)($quantity['next_publish_at']??$slot);
        }
    }
    $slotTs=strtotime($slot)?:time();
    $active=adm_social_autopilot_active_publish_job($workspaceId);
    $immediate=!$active && $slotTs<=time()+60;
    $jobId=adm_social_queue_publish($workspaceId,$postId,$channels,$immediate?'':$slot,$immediate);
    $workerWake=$immediate && function_exists('adm_operation_wake_worker') ? adm_operation_wake_worker($jobId) : false;

    $syncStatus=$immediate?'generated_publish_now':'waiting_publish_window';
    $continuityRole=$mediaMode==='video_first'
        ?(in_array($mediaType,['reel','video'],true)?'video_primary':'image_fallback')
        :'standard';

    adm_set_setting('social_autopilot_'.$workspaceId.'_sync_status',$syncStatus);
    adm_set_setting('social_autopilot_'.$workspaceId.'_next_publish_at',$immediate?adm_now():$slot);

    adm_audit('social_full_autopilot_queued','social_post',(string)$postId,[
        'workspace_id'=>$workspaceId,
        'channels'=>$channels,
        'quality_score'=>(int)$gate['score'],
        'scheduled_at'=>$immediate?adm_now():$slot,
        'publish_mode'=>'generated_publish_sync',
        'sync_status'=>$syncStatus,
        'media_mode'=>$mediaMode,
        'continuity_role'=>$continuityRole,
        'worker_wake'=>$workerWake,
    ]);

    return [
        'job_id'=>$jobId,
        'quality_score'=>(int)$gate['score'],
        'scheduled_at'=>$immediate?adm_now():$slot,
        'immediate'=>$immediate,
        'sync_status'=>$syncStatus,
        'media_mode'=>$mediaMode,
        'continuity_role'=>$continuityRole,
        'worker_wake'=>$workerWake,
    ];
}

function adm_social_queue_publish(int $workspaceId,int $postId,array $channels,string $scheduledLocal='',bool $immediate=false): int
{
    $post=adm_social_post($postId);
    if(!$post||(int)$post['workspace_id']!==$workspaceId) throw new RuntimeException('Post social inválido.');

    $channels=array_values(array_unique(array_intersect(['instagram','facebook','youtube'],$channels)));
    if(!$channels) throw new RuntimeException('Escolha pelo menos um canal para publicar.');

    // Permite estender um post já publicado para um canal novo (ex.: YouTube),
    // preservando as publicações existentes. O publisher pula canais já concluídos.
    if((string)$post['status']==='published'){
        $missing=[];
        foreach($channels as $platform){
            $existing=function_exists('adm_social_publication')?adm_social_publication($postId,$platform):null;
            if(!$existing || (string)($existing['status']??'')!=='published') $missing[]=$platform;
        }
        if(!$missing) throw new RuntimeException('Este post já foi publicado nos canais solicitados.');
        $existingChannels=json_decode((string)($post['channels_json']??'[]'),true);
        if(!is_array($existingChannels)) $existingChannels=[];
        $channels=array_values(array_unique(array_merge(
            array_values(array_intersect(['instagram','facebook','youtube'],$existingChannels)),
            $missing
        )));
    }
    foreach($channels as $platform){
        $existing=function_exists('adm_social_publication')?adm_social_publication($postId,$platform):null;
        if($existing && (string)($existing['status']??'')==='published') continue;
        if(!adm_social_selected_channel($workspaceId,$platform)) throw new RuntimeException('Selecione/conecte '.$platform.' para esta empresa antes de agendar.');
    }
    if(in_array('instagram',$channels,true) && (string)$post['media_type']==='text') throw new RuntimeException('Instagram exige imagem ou vídeo/Reel.');
    if(in_array('youtube',$channels,true)){
        if(!in_array((string)$post['media_type'],['reel','video'],true))throw new RuntimeException('YouTube exige vídeo.');
        if((int)($post['media_asset_id']??0)<=0)throw new RuntimeException('YouTube precisa de um vídeo da Biblioteca Social.');
    }
    if((string)$post['media_type']!=='text' && (int)($post['media_asset_id']??0)<=0 && trim((string)$post['media_url'])==='') throw new RuntimeException('Associe uma mídia da Biblioteca Social ou informe uma URL pública.');

    $runAfter=date('Y-m-d H:i:s');
    $scheduledAt=null;
    if(!$immediate && trim($scheduledLocal)!==''){
        $ts=strtotime($scheduledLocal);
        if($ts===false) throw new RuntimeException('Data/hora de agendamento inválida.');
        $runAfter=date('Y-m-d H:i:s',$ts);
        $scheduledAt=$runAfter;
    }

    // Um job por canal: falha no YouTube nunca segura Instagram/Facebook e vice-versa.
    // O primeiro id continua em social_posts.publish_job_id por compatibilidade com o painel.
    if(count($channels)>1){
        $jobIds=[];
        foreach($channels as $platform){
            $existing=adm_social_publication($postId,$platform);
            if($existing && (string)($existing['status']??'')==='published') continue;
            $jobIds[$platform]=adm_social_queue_publish($workspaceId,$postId,[$platform],$scheduledLocal,$immediate);
        }
        if(!$jobIds) throw new RuntimeException('Este post já foi publicado nos canais solicitados.');
        $first=(int)reset($jobIds);
        $allChannels=array_values(array_unique(array_merge(
            json_decode((string)($post['channels_json']??'[]'),true)?:[],
            array_keys($jobIds)
        )));
        adm_db()->prepare('UPDATE social_posts SET channels_json=?,publish_job_id=?,updated_at=NOW() WHERE id=?')
            ->execute([json_encode($allChannels,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$first,$postId]);
        adm_audit('social_publish_split_jobs','social_post',(string)$postId,['workspace_id'=>$workspaceId,'jobs'=>$jobIds,'immediate'=>$immediate]);
        return $first;
    }

    $channel=(string)$channels[0];
    $payload=json_encode(['post_id'=>$postId,'workspace_id'=>$workspaceId,'channel'=>$channel],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $jobId=0;
    // Reutiliza somente job do mesmo post+canal. Nunca recicla job de outro canal.
    $st=adm_db()->prepare("SELECT id FROM jobs
        WHERE type='social_publish' AND status IN ('pending','retry','failed')
          AND CAST(JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.post_id')) AS UNSIGNED)=?
          AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.channel'))=?
        ORDER BY id DESC LIMIT 1");
    $st->execute([$postId,$channel]);$jobId=(int)($st->fetchColumn()?:0);
    $priority=$immediate?0:55;
    if($jobId>0){
        $st=adm_db()->prepare("SELECT status FROM jobs WHERE id=? LIMIT 1");$st->execute([$jobId]);$jobStatus=(string)($st->fetchColumn()?:'');
        if(in_array($jobStatus,['pending','retry','failed'],true)){
            adm_db()->prepare("UPDATE jobs SET payload_json=?,status='pending',priority=?,attempts=0,last_error=NULL,run_after=?,locked_at=NULL,progress_percent=5,progress_stage=?,progress_message=?,progress_updated_at=NOW(),updated_at=NOW() WHERE id=?")
                ->execute([$payload,$priority,$runAfter,$immediate?'Aguardando Worker':'Na fila',$immediate?'Publicação imediata solicitada.':'Conteúdo aprovado e aguardando o Worker.',$jobId]);
        }else $jobId=0;
    }
    if($jobId<=0){
        adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,progress_percent,progress_stage,progress_message,progress_updated_at,created_at,updated_at) VALUES('social_publish',?,'pending',?,0,3,?,5,?,?,NOW(),NOW(),NOW())")
            ->execute([$payload,$priority,$runAfter,$immediate?'Aguardando Worker':'Na fila',$immediate?'Publicação imediata solicitada.':'Conteúdo aprovado e aguardando o Worker.']);
        $jobId=(int)adm_db()->lastInsertId();
    }

    $status=$scheduledAt!==null && strtotime($scheduledAt)>time()+60?'scheduled':'approved';
    adm_db()->prepare('UPDATE social_posts SET channels_json=?,status=?,scheduled_at=?,approved_at=NOW(),publish_job_id=?,last_error=NULL,updated_at=NOW() WHERE id=?')
        ->execute([json_encode($channels,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$status,$scheduledAt,$jobId,$postId]);
    if((int)($post['media_asset_id']??0)>0&&function_exists('adm_social_media_mark_reserved'))adm_social_media_mark_reserved((int)$post['media_asset_id'],$postId);
    adm_audit($immediate?'social_post_publish_now':'social_post_approved','social_post',(string)$postId,['workspace_id'=>$workspaceId,'channels'=>$channels,'run_after'=>$runAfter,'job_id'=>$jobId]);
    return $jobId;
}

function adm_social_publication(int $postId,string $channel): ?array
{
    $st=adm_db()->prepare('SELECT * FROM social_publications WHERE post_id=? AND channel=? LIMIT 1');$st->execute([$postId,$channel]);$r=$st->fetch();return $r?:null;
}

function adm_social_publications(int $postId): array
{
    if($postId<=0||!adm_table_exists('social_publications'))return [];
    $st=adm_db()->prepare('SELECT channel,status,remote_id,remote_permalink,last_error,published_at,updated_at FROM social_publications WHERE post_id=? ORDER BY id ASC');
    $st->execute([$postId]);
    return $st->fetchAll()?:[];
}

function adm_social_publication_save(int $postId,int $workspaceId,string $channel,string $status,string $remoteId='',string $permalink='',string $error='',array $response=[]): void
{
    $sql="INSERT INTO social_publications(post_id,workspace_id,channel,status,remote_id,remote_permalink,last_error,response_json,published_at,created_at,updated_at)
          VALUES(?,?,?,?,?,?,?,?,IF(?='published',NOW(),NULL),NOW(),NOW())
          ON DUPLICATE KEY UPDATE status=VALUES(status),remote_id=VALUES(remote_id),remote_permalink=VALUES(remote_permalink),
          last_error=VALUES(last_error),response_json=VALUES(response_json),published_at=IF(VALUES(status)='published',COALESCE(published_at,NOW()),published_at),updated_at=NOW()";
    adm_db()->prepare($sql)->execute([$postId,$workspaceId,$channel,$status,$remoteId,$permalink,$error,json_encode($response,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$status]);
}


function adm_social_post_media_url(array $post): string
{
    $assetId=(int)($post['media_asset_id']??0);
    if($assetId>0&&function_exists('adm_social_media_signed_url')) return adm_social_media_signed_url($assetId,86400);
    return trim((string)($post['media_url']??''));
}

function adm_social_publish_facebook(array $post,array $channel): array
{
    $token=trim((string)($channel['access_token']??''));
    if($token==='') throw new RuntimeException('Token da Página do Facebook ausente. Reconecte a Meta.');
    $pageId=(string)$channel['remote_id'];$type=(string)$post['media_type'];$caption=(string)$post['facebook_caption'];
    if($type==='text') return adm_social_graph('POST',$pageId.'/feed',$token,['message'=>$caption]);
    $url=adm_social_post_media_url($post);
    if($url==='')throw new RuntimeException('Mídia do Facebook indisponível.');
    if($type==='image') return adm_social_graph('POST',$pageId.'/photos',$token,['url'=>$url,'caption'=>$caption,'published'=>'true']);
    return adm_social_graph('POST',$pageId.'/videos',$token,['file_url'=>$url,'description'=>$caption,'published'=>'true']);
}

/**
 * Meta's code 4 / subcode 2207051 may be a rate or integrity restriction.
 * Pause only Instagram publication, never disconnect Meta or block other channels.
 */
function adm_social_meta_instagram_restricted_error(string $message): bool
{
    return preg_match('/2207051|application request limit reached|META_INSTAGRAM_PUBLISH_HOLD/iu',$message)===1;
}

function adm_social_meta_instagram_hold_state(int $workspaceId): array
{
    if($workspaceId<=0)return ['active'=>false,'until'=>'','reason'=>''];
    $until=trim((string)adm_setting('social_meta_ig_hold_until_'.$workspaceId,''));
    $reason=trim((string)adm_setting('social_meta_ig_hold_reason_'.$workspaceId,''));
    $ts=$until!==''?strtotime($until):false;
    return ['active'=>$ts!==false&&$ts>time(),'until'=>$until,'reason'=>$reason];
}

function adm_social_meta_instagram_open_hold(int $workspaceId,string $reason): array
{
    if($workspaceId<=0)return ['active'=>false,'until'=>'','reason'=>''];
    $state=adm_social_meta_instagram_hold_state($workspaceId);
    if(!empty($state['active']))return $state;
    // Conservative 24h pause, not a promise that Meta will automatically restore access.
    $until=date('Y-m-d H:i:s',time()+86400);
    $reason=mb_substr(trim($reason),0,350);
    adm_set_setting('social_meta_ig_hold_until_'.$workspaceId,$until);
    adm_set_setting('social_meta_ig_hold_reason_'.$workspaceId,$reason);
    try{
        adm_audit('social_meta_instagram_hold_open','social_workspace',(string)$workspaceId,[
            'until'=>$until,'reason'=>$reason,
        ]);
    }catch(Throwable $e){
        adm_log('SOCIAL_META_INSTAGRAM_HOLD_AUDIT_ERROR',[
            'workspace_id'=>$workspaceId,'error'=>mb_substr($e->getMessage(),0,200),
        ]);
    }
    // Shift outstanding Instagram jobs; leave Facebook/YouTube and processed jobs untouched.
    try{
        $st=adm_db()->prepare("UPDATE jobs
            SET run_after=CASE WHEN run_after<? THEN ? ELSE run_after END,
                progress_stage='Pausa Meta Instagram',
                progress_message='Meta restringiu temporariamente publicações. Reavaliar após a janela de segurança.',
                progress_updated_at=NOW(),updated_at=NOW()
            WHERE type='social_publish' AND status IN ('pending','retry')
              AND CAST(JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.workspace_id')) AS UNSIGNED)=?
              AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.channel'))='instagram'");
        $st->execute([$until,$until,$workspaceId]);
    }catch(Throwable $e){
        adm_log('SOCIAL_META_INSTAGRAM_HOLD_QUEUE_ERROR',[
            'workspace_id'=>$workspaceId,'error'=>mb_substr($e->getMessage(),0,300),
        ]);
    }
    return ['active'=>true,'until'=>$until,'reason'=>$reason];
}

function adm_social_publish_instagram(array $post,array $channel): array
{
    $token=trim((string)($channel['access_token']??''));
    if($token==='') throw new RuntimeException('Token do Instagram ausente. Reconecte a Meta.');
    $workspaceId=(int)($post['workspace_id']??0);
    $hold=adm_social_meta_instagram_hold_state($workspaceId);
    if(!empty($hold['active'])){
        throw new RuntimeException('META_INSTAGRAM_PUBLISH_HOLD: restrição Meta 2207051 em observação até '.(string)$hold['until'].'. Verificar Status da Conta no Instagram e a qualidade do aplicativo antes de forçar novas publicações.');
    }
    $igId=(string)$channel['remote_id'];$type=(string)$post['media_type'];$caption=(string)$post['instagram_caption'];
    if($type==='text') throw new RuntimeException('Instagram não aceita publicação sem mídia neste fluxo.');
    $url=adm_social_post_media_url($post);
    if($url==='')throw new RuntimeException('Mídia do Instagram indisponível.');

    $params=['caption'=>$caption];
    if($type==='image') $params['image_url']=$url;
    else {$params['media_type']='REELS';$params['video_url']=$url;}
    $container=adm_social_graph('POST',$igId.'/media',$token,$params);
    $containerId=(string)($container['id']??'');
    if($containerId==='') throw new RuntimeException('Instagram não retornou o container da mídia.');

    if($type!=='image'){
        $ready=false;$lastStatus='';
        for($i=0;$i<15;$i++){
            sleep(2);
            $st=adm_social_graph('GET',$containerId,$token,['fields'=>'status_code,status']);
            $lastStatus=(string)($st['status_code']??'');
            if($lastStatus==='FINISHED'){$ready=true;break;}
            if(in_array($lastStatus,['ERROR','EXPIRED'],true)) throw new RuntimeException('Instagram recusou/processou com erro o vídeo: '.(string)($st['status']??$lastStatus));
        }
        if(!$ready) throw new RuntimeException('O vídeo do Instagram ainda não terminou de processar. O Worker tentará novamente.');
    }

    $published=adm_social_graph('POST',$igId.'/media_publish',$token,['creation_id'=>$containerId]);
    $mediaId=(string)($published['id']??'');$permalink='';
    if($mediaId!==''){
        try{$info=adm_social_graph('GET',$mediaId,$token,['fields'=>'permalink']);$permalink=(string)($info['permalink']??'');}catch(Throwable){}
    }
    $published['permalink']=$permalink;
    return $published;
}

function adm_social_publish_post(int $postId,int $jobId=0,?string $onlyChannel=null): array
{
    $post=adm_social_post($postId);
    if(!$post) throw new RuntimeException('Post social não encontrado.');
    $workspaceId=(int)$post['workspace_id'];
    $channels=json_decode((string)($post['channels_json']??'[]'),true);
    if(!is_array($channels)||!$channels) throw new RuntimeException('O post não possui canais aprovados.');
    $channels=array_values(array_filter($channels,fn($p)=>in_array($p,['facebook','instagram','youtube'],true)));
    if($onlyChannel!==null){
        if(!in_array($onlyChannel,['facebook','instagram','youtube'],true)) throw new RuntimeException('Canal social inválido.');
        $channels=[$onlyChannel];
    }
    if(!$channels) throw new RuntimeException('O post não possui canais publicáveis.');

    if((string)($post['media_type']??'')==='image'
        && in_array((string)($post['source_type']??''),['social_image_autopilot','radar'],true)){
        $meta=json_decode((string)($post['ai_meta_json']??'{}'),true);
        if(!is_array($meta)) $meta=[];
        if(empty($meta['typography_lock_passed'])){
            $msg='TYPOGRAPHY_LOCK_TERMINAL: esta imagem automática é anterior ao Typography Lock e não pode ser publicada com segurança. O job deve ser encerrado sem retry e a peça enviada para revisão/regeneração.';
            adm_db()->prepare("UPDATE social_posts SET status='review',last_error=?,updated_at=NOW() WHERE id=?")
                ->execute([$msg,$postId]);
            adm_audit('social_typography_publish_blocked','social_post',(string)$postId,[
                'workspace_id'=>$workspaceId,
                'source_type'=>(string)($post['source_type']??''),
                'reason'=>'typography_lock_missing',
            ]);
            throw new RuntimeException($msg);
        }
    }

    // Última barreira antes da API da Meta: mesmo jobs que já estavam agendados
    // antes do novo gate não podem repetir uma imagem já publicada no feed.
    if((string)($post['media_type']??'')==='image'
        && function_exists('adm_social_image_autopilot_post_local_path')
        && function_exists('adm_social_image_autopilot_recent_visual_match')){
        $path=adm_social_image_autopilot_post_local_path($post);
        if($path!==''){
            $bytes=@file_get_contents($path);
            if(is_string($bytes)&&strlen($bytes)>1000){
                $visual=adm_social_image_autopilot_recent_visual_match($workspaceId,$bytes,$postId,120,true);
                if(!empty($visual['duplicate'])){
                    $msg='Visual Diversity Gate: imagem repetida em relação ao post #'.(int)($visual['post_id']??0).'. Publicação bloqueada.';
                    adm_db()->prepare("UPDATE social_posts SET status='review',last_error=?,updated_at=NOW() WHERE id=?")
                        ->execute([$msg,$postId]);
                    adm_audit('social_visual_duplicate_publish_blocked','social_post',(string)$postId,[
                        'workspace_id'=>$workspaceId,
                        'duplicate_post_id'=>(int)($visual['post_id']??0),
                        'distance'=>(int)($visual['distance']??64),
                        'exact'=>(bool)($visual['exact']??false),
                    ]);
                    throw new RuntimeException($msg);
                }
            }
        }
    }

    adm_db()->prepare("UPDATE social_posts SET status='publishing',last_error=NULL,updated_at=NOW() WHERE id=?")->execute([$postId]);
    if($jobId>0&&function_exists('adm_operation_progress'))adm_operation_progress($jobId,15,'Preparando mídia','Validando canais e preparando arquivos.');

    $errors=[];$done=[];$total=count($channels);$index=0;
    foreach($channels as $platform){
        $existing=adm_social_publication($postId,$platform);
        if($existing && (string)$existing['status']==='published'){$done[]=$platform;$index++;continue;}
        $ch=adm_social_selected_channel($workspaceId,$platform);
        if(!$ch){$errors[]=$platform.': canal selecionado ausente';$index++;continue;}

        $startPct=20+(int)floor(($index/max(1,$total))*70);
        $endPct=20+(int)floor((($index+1)/max(1,$total))*70);
        $channelName=match($platform){'facebook'=>'Facebook','instagram'=>'Instagram','youtube'=>'YouTube',default=>$platform};
        if($jobId>0&&function_exists('adm_operation_progress'))adm_operation_progress($jobId,$startPct,'Enviando para '.$channelName,'Publicação em processamento pela API oficial.');

        try{
            if($platform==='facebook')$r=adm_social_publish_facebook($post,$ch);
            elseif($platform==='instagram')$r=adm_social_publish_instagram($post,$ch);
            else{
                if(!function_exists('adm_social_publish_youtube'))throw new RuntimeException('Módulo YouTube não carregado.');
                $span=max(1,$endPct-$startPct);
                $r=adm_social_publish_youtube($post,$ch,function(float $fraction,string $message='')use($jobId,$startPct,$span){
                    if($jobId<=0||!function_exists('adm_operation_progress'))return;
                    $fraction=max(0,min(1,$fraction));
                    adm_operation_progress($jobId,$startPct+(int)floor($span*$fraction),'Enviando para YouTube',$message!==''?$message:'Upload do vídeo em andamento.');
                });
            }
            $remote=(string)($r['id']??'');$permalink=(string)($r['permalink']??'');
            adm_social_publication_save($postId,$workspaceId,$platform,'published',$remote,$permalink,'',$r);
            if((int)($post['media_asset_id']??0)>0&&function_exists('adm_social_media_mark_usage'))adm_social_media_mark_usage((int)$post['media_asset_id'],$postId,$platform);
            $done[]=$platform;
            if($jobId>0&&function_exists('adm_operation_progress'))adm_operation_progress($jobId,$endPct,$channelName.' concluído',$permalink!==''?'Publicação confirmada pela plataforma.':'Canal concluído.');
        }catch(Throwable $e){
            if($platform==='instagram' && adm_social_meta_instagram_restricted_error($e->getMessage())){
                adm_social_meta_instagram_open_hold($workspaceId,$e->getMessage());
            }
            adm_social_publication_save($postId,$workspaceId,$platform,'failed','','',$e->getMessage(),[]);
            $errors[]=$platform.': '.$e->getMessage();
        }
        $index++;
    }

    if($errors){
        $msg=implode(' | ',$errors);
        // Falha é do canal atual; o post só fica failed se nenhum canal tiver publicado.
        $publishedCount=0;
        try{
            $st=adm_db()->prepare("SELECT COUNT(*) FROM social_publications WHERE post_id=? AND status='published'");
            $st->execute([$postId]);$publishedCount=(int)$st->fetchColumn();
        }catch(Throwable){}
        $postStatus=$publishedCount>0?'publishing':'failed';
        adm_db()->prepare("UPDATE social_posts SET status=?,last_error=?,updated_at=NOW() WHERE id=?")->execute([$postStatus,$msg,$postId]);
        if($jobId>0&&function_exists('adm_operation_progress'))adm_operation_progress($jobId,90,'Falha de publicação',mb_substr($msg,0,500));
        throw new RuntimeException($msg);
    }
    // Só marca o post global como published quando todos os canais solicitados já concluíram.
    $requested=json_decode((string)($post['channels_json']??'[]'),true);
    if(!is_array($requested))$requested=[];
    $missing=0;
    foreach(array_values(array_unique(array_intersect(['instagram','facebook','youtube'],$requested))) as $requestedChannel){
        $pub=adm_social_publication($postId,$requestedChannel);
        if(!$pub || (string)($pub['status']??'')!=='published')$missing++;
    }
    if($missing===0){
        adm_db()->prepare("UPDATE social_posts SET status='published',published_at=COALESCE(published_at,NOW()),last_error=NULL,updated_at=NOW() WHERE id=?")->execute([$postId]);
    }else{
        adm_db()->prepare("UPDATE social_posts SET status='publishing',last_error=NULL,updated_at=NOW() WHERE id=?")->execute([$postId]);
    }
    if((string)($post['source_type']??'')==='radar_video' && trim((string)($post['source_ref']??''))!==''){
        $permalink='';
        $yt=adm_social_publication($postId,'youtube');
        if($yt && (string)($yt['status']??'')==='published') $permalink=trim((string)($yt['remote_permalink']??''));
        adm_db()->prepare("UPDATE radar_content_meta SET video_status='published',video_permalink=COALESCE(NULLIF(?,''),video_permalink),updated_at=NOW() WHERE article_slug=?")
            ->execute([$permalink,trim((string)$post['source_ref'])]);
    }
    if($jobId>0&&function_exists('adm_operation_progress'))adm_operation_progress($jobId,100,'Publicado','Publicação concluída em '.implode(', ',$done).'.');
    adm_set_setting('social_autopilot_'.$workspaceId.'_last_published_at',adm_now());
    adm_set_setting('social_autopilot_'.$workspaceId.'_sync_status','published');
    adm_set_setting('social_autopilot_'.$workspaceId.'_next_publish_at',date('Y-m-d H:i:s',time()+(max(15,min(1440,(int)adm_setting('social_autopilot_publish_gap_minutes',90)))*60)));
    adm_audit('social_post_published','social_post',(string)$postId,['workspace_id'=>$workspaceId,'channels'=>$done,'sync_mode'=>adm_social_autopilot_sync_enabled()]);
    return ['channels'=>$done,'post_id'=>$postId];
}

function adm_social_stats(int $workspaceId): array
{
    $out=['draft'=>0,'scheduled'=>0,'published'=>0,'failed'=>0];
    $st=adm_db()->prepare("SELECT status,COUNT(*) n FROM social_posts WHERE workspace_id=? GROUP BY status");$st->execute([$workspaceId]);
    foreach($st->fetchAll()?:[] as $r){
        $s=(string)$r['status'];$n=(int)$r['n'];
        if(in_array($s,['draft','review'],true)) $out['draft']+=$n;
        elseif(in_array($s,['approved','scheduled','publishing'],true)) $out['scheduled']+=$n;
        elseif($s==='published') $out['published']+=$n;
        elseif($s==='failed') $out['failed']+=$n;
    }
    return $out;
}

function adm_social_page_url(int $workspaceId,array $extra=[]): string
{
    return adm_url('social-media',array_merge(['workspace'=>$workspaceId],$extra));
}

function adm_social_handle_post_action(string $action): bool
{
    if(!str_starts_with($action,'social_')) return false;

    if($action==='social_save_meta_config'){
        $appId=trim((string)($_POST['meta_app_id']??''));
        $secret=trim((string)($_POST['meta_app_secret']??''));
        $version=trim((string)($_POST['meta_graph_version']??'v26.0'));
        if($version!==''&&!preg_match('/^v\d+\.\d+$/',$version)) throw new RuntimeException('Versão da Graph API inválida. Ex.: v26.0');
        adm_save_integration('meta_social','Meta Social API',$appId!=='',['app_id'=>$appId,'graph_version'=>$version?:'v26.0'],$secret?:null);
        adm_audit('social_meta_config_saved','integration','meta_social',['graph_version'=>$version?:'v26.0']);
        adm_flash('success','Configuração da Meta salva.');
        header('Location: '.adm_url('social-media').'#social-config');exit;
    }

    $workspaceId=(int)($_POST['workspace_id']??0);
    if($action==='social_add_workspace'){
        $id=adm_social_workspace_create((string)($_POST['workspace_name']??''),'client');
        adm_audit('social_workspace_created','social_workspace',(string)$id);
        adm_flash('success','Cliente criado na Central de Redes.');
        header('Location: '.adm_social_page_url($id));exit;
    }
    if(!adm_social_workspace($workspaceId)) throw new RuntimeException('Workspace social inválido.');

    if($action==='social_connect_system_token'){
        $r=adm_social_connect_system_token($workspaceId,(string)($_POST['meta_system_token']??''));
        adm_flash('success','Meta produção conectada: '.(int)$r['facebook'].' Página(s) e '.(int)$r['instagram'].' Instagram(s). Token permanente salvo criptografado.');
    }elseif($action==='social_save_brand'){
        adm_social_workspace_save_brand($workspaceId,[
            'brand_name'=>$_POST['brand_name']??'',
            'website'=>$_POST['brand_website']??'',
            'instagram_handle'=>$_POST['brand_instagram']??'',
            'facebook_url'=>$_POST['brand_facebook']??'',
            'youtube_url'=>$_POST['brand_youtube']??'',
            'services'=>$_POST['brand_services']??'',
            'tone'=>$_POST['brand_tone']??'',
            'cta'=>$_POST['brand_cta']??'',
        ]);
        adm_flash('success','Perfil editorial salvo para esta empresa.');
    }elseif($action==='social_sync_channels'){
        $r=adm_social_sync_channels($workspaceId);
        adm_flash('success','Meta sincronizada: '.$r['facebook'].' Página(s) e '.$r['instagram'].' Instagram(s) encontrados.');
    }elseif($action==='social_select_channel'){
        adm_social_select_channel($workspaceId,(int)($_POST['channel_id']??0));
        adm_flash('success','Canal selecionado para esta empresa.');
    }elseif($action==='social_disconnect'){
        adm_social_disconnect($workspaceId);
        adm_flash('success','Conexão Meta removida deste workspace.');
    }elseif($action==='social_generate_ai'){
        $channels=array_keys(array_filter($_POST['channels']??[]));
        $id=adm_social_generate_ai($workspaceId,(string)($_POST['topic']??''),(string)($_POST['media_type']??'image'),trim((string)($_POST['media_url']??'')),$channels,(int)($_POST['media_asset_id']??0));
        adm_flash('success','A IA preparou o rascunho #'.$id.'. Revise antes de agendar.');
    }elseif($action==='social_save_post'){
        adm_social_post_save($workspaceId,(int)($_POST['post_id']??0),$_POST);
        adm_flash('success','Rascunho atualizado.');
    }elseif($action==='social_schedule_post'){
        $channels=array_keys(array_filter($_POST['channels']??[]));
        adm_social_post_save($workspaceId,(int)($_POST['post_id']??0),$_POST);
        adm_social_queue_publish($workspaceId,(int)($_POST['post_id']??0),$channels,(string)($_POST['scheduled_at']??''),false);
        adm_flash('success','Conteúdo aprovado e enviado para a fila do Worker.');
    }elseif($action==='social_publish_now'){
        $channels=array_keys(array_filter($_POST['channels']??[]));
        $postId=(int)($_POST['post_id']??0);
        adm_social_post_save($workspaceId,$postId,$_POST);
        $jobId=adm_social_queue_publish($workspaceId,$postId,$channels,'',true);
        $awake=function_exists('adm_operation_wake_worker')?adm_operation_wake_worker($jobId):false;
        adm_flash('success',$awake?'Publicação iniciada agora. Acompanhe o progresso nesta tela.':'Publicação priorizada para agora. O Worker assumirá no próximo ciclo.');
        adm_audit('social_publish_now_requested','social_post',(string)$postId,['job_id'=>$jobId,'worker_wake'=>$awake]);
    }else{
        throw new RuntimeException('Ação social não reconhecida.');
    }

    header('Location: '.adm_social_page_url($workspaceId));exit;
}

function adm_view_social_media(): void
{
    $workspaces=adm_social_workspaces();
    if(!$workspaces){
        $id=adm_social_workspace_create('Cotativa','internal');
        adm_social_workspace_save_brand($id,[
            'brand_name'=>'Cotativa',
            'website'=>'https://cotativa.com',
            'instagram_handle'=>'@cotativabrasil',
            'facebook_url'=>'https://facebook.com/cotativa',
            'youtube_url'=>'https://www.youtube.com/@Cotativa',
            'services'=>'Sites, SEO, Google Ads e marketing digital para empresas.',
            'tone'=>'Profissional, claro, moderno, premium e orientado a negócios. Sem exageros nem promessas vazias.',
            'cta'=>'Fale com a Cotativa.',
        ]);
        $workspaces=adm_social_workspaces();
    }
    $requested=(int)($_GET['workspace']??0);$workspace=null;
    foreach($workspaces as $w) if((int)$w['id']===$requested)$workspace=$w;
    if(!$workspace)$workspace=$workspaces[0];
    $workspaceId=(int)$workspace['id'];
    $brand=adm_social_workspace_brand($workspace);
    $meta=adm_social_meta_integration();
    $conn=adm_social_connection($workspaceId);
    $connected=(string)$conn['status']==='connected' && adm_social_connection_token($conn)!=='';
    $connectionMode=adm_social_connection_mode($conn);
    $channels=adm_social_channels($workspaceId);
    $metaChannels=array_values(array_filter($channels,fn($ch)=>(string)$ch['platform']!=='youtube'));
    $fb=adm_social_selected_channel($workspaceId,'facebook');
    $ig=adm_social_selected_channel($workspaceId,'instagram');
    $yt=adm_social_selected_channel($workspaceId,'youtube');
    $ytOptions=adm_social_channels($workspaceId,'youtube');
    $ytConn=function_exists('adm_social_youtube_connection')?adm_social_youtube_connection($workspaceId):[];
    $ytConnected=(string)($ytConn['status']??'')==='connected' && !empty($ytConn['secret']['refresh_token']);
    $ytCred=function_exists('adm_social_google_oauth_credentials')?adm_social_google_oauth_credentials():['configured'=>false,'client_id'=>''];
    $mediaStats=function_exists('adm_social_media_stats')?adm_social_media_stats($workspaceId):['total'=>0,'ready'=>0];
    $mediaAssets=function_exists('adm_social_media_assets')?adm_social_media_assets($workspaceId,60):[];
    $socialFilters=[
        'status'=>trim((string)($_GET['social_status']??'')),
        'channel'=>trim((string)($_GET['social_channel']??'')),
        'period'=>(int)($_GET['social_period']??30),
        'q'=>trim((string)($_GET['social_q']??'')),
    ];
    $socialPage=max(1,(int)($_GET['social_page']??1));
    $socialResult=adm_social_posts_page($workspaceId,$socialFilters,$socialPage,25);
    $posts=$socialResult['items'];
    $stats=adm_social_stats($workspaceId);
    ?>
    <div class="social-shell">
      <div class="social-workspace-bar">
        <div>
          <span class="eyebrow">REDES SOCIAIS · WORKSPACES</span>
          <div class="social-workspace-tabs">
            <?php foreach($workspaces as $w):?>
              <a class="<?=((int)$w['id']===$workspaceId)?'active':''?>" href="<?=adm_e(adm_social_page_url((int)$w['id']))?>">
                <span><?=adm_e((string)$w['name'])?></span>
                <small><?=($w['workspace_type']==='internal'?'COTATIVA':'CLIENTE')?></small>
              </a>
            <?php endforeach;?>
          </div>
        </div>
        <details class="social-add-client"><summary>+ Adicionar cliente</summary>
          <form method="post">
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <input type="hidden" name="action" value="social_add_workspace">
            <label><span>Empresa / cliente</span><input name="workspace_name" required placeholder="Ex.: Enriaquece"></label>
            <button class="btn primary">Criar workspace</button>
          </form>
        </details>
      </div>

      <section class="social-hero">
        <div>
          <span class="eyebrow">COTATIVA SOCIAL CENTER · IA + META + YOUTUBE</span>
          <h2><?=adm_e((string)$workspace['name'])?></h2>
          <p>Instagram, Facebook e YouTube separados por empresa, ligados à Biblioteca Social. A IA prepara o conteúdo, o Worker escolhe/cacheia a mídia e publica sem misturar clientes.</p>
          <div class="form-actions">
            <?php if(!$connected):?><a class="btn primary" href="#social-config">Conectar Meta</a>
            <?php else:?><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_sync_channels"><input type="hidden" name="workspace_id" value="<?=$workspaceId?>"><button class="btn primary">Sincronizar contas</button></form><?php endif;?>
            <a class="btn ghost" href="#social-ai">Preparar conteúdo com IA</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('social-media-library',['workspace'=>$workspaceId]))?>">Biblioteca Social · <?=$mediaStats['ready']?> disponíveis</a>
          </div>
        </div>
        <div class="social-status <?=$connected?'is-on':'is-off'?>">
          <i></i><span>META API</span><strong><?=$connected?'CONECTADA':'AGUARDANDO'?></strong>
          <small><?=$connected?($connectionMode==='system_user'?'Usuário do sistema · token permanente':'OAuth autorizado para este workspace'):'Configure e conecte a Meta'?></small>
          <?php if(!empty($conn['last_sync_at'])):?><em>Última sincronização<br><b><?=adm_e((string)$conn['last_sync_at'])?></b></em><?php endif;?>
        </div>
      </section>

      <div class="social-kpis">
        <article><span>Rascunhos</span><strong><?=$stats['draft']?></strong><small>aguardando revisão</small></article>
        <article><span>Fila / agenda</span><strong><?=$stats['scheduled']?></strong><small>aprovados ou agendados</small></article>
        <article class="good"><span>Publicados</span><strong><?=$stats['published']?></strong><small>histórico deste workspace</small></article>
        <article class="<?=$stats['failed']?'warn':''?>"><span>Falhas</span><strong><?=$stats['failed']?></strong><small>Worker tentará novamente quando aplicável</small></article>
      </div>

      <?php if(function_exists('adm_social_image_autopilot_panel')) adm_social_image_autopilot_panel($workspaceId,$ig,$fb); ?>

      <div class="social-grid">
        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">Canais ativos</span><h2>Instagram + Facebook</h2></div><span class="soft-tag"><?=count($metaChannels)?> Meta</span></div>
          <div class="social-channel-summary">
            <div class="<?=$ig?'connected':''?>"><b>IG</b><span><strong><?=adm_e($ig?('@'.((string)$ig['username']?:$ig['name'])):'Instagram')?></strong><small><?=$ig?'Selecionado':'Nenhuma conta selecionada'?></small></span></div>
            <div class="<?=$fb?'connected':''?>"><b>f</b><span><strong><?=adm_e($fb?(string)$fb['name']:'Facebook')?></strong><small><?=$fb?'Selecionado':'Nenhuma Página selecionada'?></small></span></div>
          </div>
          <?php if($connected):?>
            <div class="social-channel-list">
              <?php foreach($metaChannels as $ch):?>
                <form method="post" class="<?=!empty($ch['selected'])?'selected':''?>">
                  <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                  <input type="hidden" name="action" value="social_select_channel">
                  <input type="hidden" name="workspace_id" value="<?=$workspaceId?>">
                  <input type="hidden" name="channel_id" value="<?=(int)$ch['id']?>">
                  <span class="social-platform <?=adm_e((string)$ch['platform'])?>"><?=$ch['platform']==='instagram'?'IG':'f'?></span>
                  <div><strong><?=adm_e((string)$ch['name'])?></strong><small><?=adm_e($ch['username']?('@'.$ch['username']):$ch['remote_id'])?></small></div>
                  <button class="btn ghost" <?=!empty($ch['selected'])?'disabled':''?>><?=!empty($ch['selected'])?'Em uso':'Usar nesta empresa'?></button>
                </form>
              <?php endforeach;?>
            </div>
            <?php if(!$ig):?><div class="inline-note">Se o Instagram da empresa não aparecer, transforme-o em conta profissional e vincule-o à Página correta no ecossistema Meta antes de sincronizar novamente.</div><?php endif;?>
          <?php else:?><div class="empty-compact"><strong>Meta ainda não conectada</strong><small>A mesma autorização descobre as Páginas do Facebook e os Instagram profissionais vinculados. A seleção é feita por workspace para evitar mistura entre clientes.</small></div><?php endif;?>
        </section>

        <section class="panel" id="social-ai">
          <div class="panel-head"><div><span class="eyebrow">IA assistida</span><h2>Preparar novo conteúdo</h2></div><span class="pill pending">REVISÃO HUMANA</span></div>
          <form method="post" class="social-ai-form">
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <input type="hidden" name="action" value="social_generate_ai">
            <input type="hidden" name="workspace_id" value="<?=$workspaceId?>">
            <label><span>Assunto / briefing</span><textarea name="topic" rows="4" required placeholder="Ex.: Apresentar o serviço de SEO da Cotativa para empresas que dependem de indicação."></textarea></label>
            <div class="social-form-grid">
              <label><span>Formato</span><select name="media_type"><option value="image">Imagem</option><option value="reel">Reel / vídeo vertical</option><option value="video">Vídeo / YouTube</option><option value="text">Somente texto (Facebook)</option></select></label>
              <label><span>Mídia do acervo</span><select name="media_asset_id"><option value="0">Automática · IA usa a menos utilizada</option><?php foreach($mediaAssets as $ma):if(!in_array((string)$ma['status'],['ready','used'],true))continue;?><option value="<?=(int)$ma['id']?>">#<?=(int)$ma['id']?> · <?=adm_e(mb_strimwidth((string)$ma['original_name'],0,55,'…'))?></option><?php endforeach;?></select></label>
            </div>
            <label><span>URL pública externa (fallback opcional)</span><input name="media_url" placeholder="https://..."></label>
            <div class="inline-note"><strong><?=$mediaStats['ready']?> mídia(s) disponíveis.</strong> Se deixar “Automática”, a Cotativa escolhe a foto/vídeo menos usado do formato escolhido.</div>
            <div class="social-channel-checks">
              <label><input type="checkbox" name="channels[instagram]" value="1" checked><span>Instagram</span></label>
              <label><input type="checkbox" name="channels[facebook]" value="1" checked><span>Facebook</span></label>
              <label><input type="checkbox" name="channels[youtube]" value="1"><span>YouTube</span></label>
            </div>
            <button class="btn primary">Gerar rascunho com IA</button>
          </form>
        </section>
      </div>

      <section class="panel social-youtube-panel" id="youtube-channel">
        <div class="panel-head"><div><span class="eyebrow">CANAL DE VÍDEO</span><h2>YouTube</h2></div><span class="pill <?=$ytConnected?'on':'pending'?>"><?=$ytConnected?'CONECTADO':'PENDENTE'?></span></div>
        <div class="social-youtube-row">
          <div class="social-youtube-brand"><b>▶</b><div><strong><?=adm_e($yt?(string)$yt['name']:'YouTube ainda não conectado')?></strong><small><?=$yt?'Canal pronto para receber vídeos do Worker':'Use a mesma conta Google que administra o canal da empresa.'?></small></div></div>
          <div class="form-actions">
            <?php if(!$ytConnected):?>
              <?php if(!empty($ytCred['configured'])):?><button type="button" class="btn primary"
                data-youtube-popup-connect
                data-client-id="<?=adm_e((string)$ytCred['client_id'])?>"
                data-workspace-id="<?=$workspaceId?>"
                data-csrf="<?=adm_e(adm_csrf())?>">Conectar YouTube</button>
              <?php else:?><span class="btn ghost" aria-disabled="true">OAuth Google não configurado</span><?php endif;?>
            <?php else:?><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_youtube_sync"><input type="hidden" name="workspace_id" value="<?=$workspaceId?>"><button class="btn ghost">Sincronizar canal</button></form><?php endif;?>
          </div>
        </div>
        <?php if(!$ytConnected):?><div class="inline-note"><strong>Conexão sem callback:</strong> o modo principal usa Google Identity Services em popup, evitando o retorno por URL bloqueado pelo ModSecurity. No Google Cloud, mantenha <code><?=adm_e(adm_social_youtube_popup_origin())?></code> em <strong>Origens JavaScript autorizadas</strong>. O callback <code><?=adm_e(adm_social_youtube_callback_url())?></code> pode permanecer apenas como fallback.</div><?php endif;?>
        <?php if($ytConnected&&!$yt&&count($ytOptions)>1):?>
          <div class="social-channel-list social-youtube-options">
            <?php foreach($ytOptions as $ych):?><form method="post">
              <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
              <input type="hidden" name="action" value="social_select_channel">
              <input type="hidden" name="workspace_id" value="<?=$workspaceId?>">
              <input type="hidden" name="channel_id" value="<?=(int)$ych['id']?>">
              <span class="social-platform youtube">▶</span><div><strong><?=adm_e((string)$ych['name'])?></strong><small><?=adm_e((string)$ych['remote_id'])?></small></div><button class="btn ghost">Usar neste workspace</button>
            </form><?php endforeach;?>
          </div>
        <?php endif;?>
        <div class="inline-note">Vídeos aprovados usam upload resumível pela API oficial. O arquivo vem da Biblioteca Social/Drive e é baixado para o cache HostGator somente quando necessário. O YouTube pode manter uploads de projetos não auditados como privados até a auditoria do projeto.</div>
      </section>

      <?php if(!$ytConnected && !empty($ytCred['configured'])):?>
      <script src="https://accounts.google.com/gsi/client" async defer></script>
      <script>
      (() => {
        const button=document.querySelector('[data-youtube-popup-connect]');
        if(!button) return;
        const original=button.textContent;
        const setState=(label,disabled=true)=>{button.textContent=label;button.disabled=disabled;};

        button.addEventListener('click', () => {
          if(!window.google?.accounts?.oauth2){
            setState('Carregando Google...',true);
            setTimeout(()=>{button.textContent=original;button.disabled=false;},1200);
            return;
          }

          const client=google.accounts.oauth2.initCodeClient({
            client_id:button.dataset.clientId,
            scope:'https://www.googleapis.com/auth/youtube.upload https://www.googleapis.com/auth/youtube.readonly',
            ux_mode:'popup',
            prompt:'consent select_account',
            callback:async(response)=>{
              if(response.error){
                button.textContent=original;button.disabled=false;
                alert('Google OAuth: '+(response.error_description||response.error));
                return;
              }
              if(!response.code){
                button.textContent=original;button.disabled=false;
                alert('O Google não retornou o código de autorização do YouTube.');
                return;
              }

              setState('Conectando...',true);
              try{
                const res=await fetch('/admin/api/social-youtube-oauth.php',{
                  method:'POST',
                  credentials:'same-origin',
                  headers:{
                    'Content-Type':'application/json',
                    'X-Requested-With':'XmlHttpRequest'
                  },
                  body:JSON.stringify({
                    workspace_id:Number(button.dataset.workspaceId||0),
                    csrf:button.dataset.csrf||'',
                    code:response.code
                  })
                });
                const data=await res.json().catch(()=>({ok:false,message:'Resposta inválida do servidor.'}));
                if(!res.ok || !data.ok) throw new Error(data.message||('HTTP '+res.status));
                window.location.href=data.redirect||window.location.href;
              }catch(err){
                button.textContent=original;button.disabled=false;
                alert('Não foi possível concluir a conexão do YouTube: '+(err?.message||err));
              }
            },
            error_callback:(err)=>{
              button.textContent=original;button.disabled=false;
              if(err?.type!=='popup_closed') alert('Não foi possível abrir a autorização do Google.');
            }
          });
          setState('Aguardando Google...',true);
          client.requestCode();
        });
      })();
      </script>
      <?php endif;?>

      <section class="panel social-editorial">
        <div class="panel-head"><div><span class="eyebrow">Identidade separada por workspace</span><h2>Perfil editorial de <?=adm_e((string)$workspace['name'])?></h2></div><span class="soft-tag"><?=$workspace['workspace_type']==='internal'?'Conta interna':'Cliente'?></span></div>
        <form method="post">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_save_brand"><input type="hidden" name="workspace_id" value="<?=$workspaceId?>">
          <div class="social-form-grid three">
            <label><span>Marca</span><input name="brand_name" value="<?=adm_e((string)($brand['brand_name']??$workspace['name']))?>"></label>
            <label><span>Site</span><input name="brand_website" value="<?=adm_e((string)($brand['website']??''))?>"></label>
            <label><span>Instagram</span><input name="brand_instagram" value="<?=adm_e((string)($brand['instagram_handle']??''))?>"></label>
            <label><span>Facebook</span><input name="brand_facebook" value="<?=adm_e((string)($brand['facebook_url']??''))?>"></label>
            <label><span>YouTube</span><input name="brand_youtube" value="<?=adm_e((string)($brand['youtube_url']??''))?>"></label>
            <label><span>CTA preferencial</span><input name="brand_cta" value="<?=adm_e((string)($brand['cta']??''))?>"></label>
            <label><span>Tom de voz</span><input name="brand_tone" value="<?=adm_e((string)($brand['tone']??''))?>"></label>
          </div>
          <label><span>Serviços / assuntos permitidos para a IA</span><textarea name="brand_services" rows="3"><?=adm_e((string)($brand['services']??''))?></textarea></label>
          <button class="btn ghost">Salvar perfil editorial</button>
        </form>
      </section>

      <section class="panel social-content-center" data-social-operation-center data-social-status-endpoint="/admin/api/social-status.php?workspace=<?=$workspaceId?>">
        <div class="panel-head social-content-head"><div><span class="eyebrow">Aprovação, agenda e execução</span><h2>Conteúdos de <?=adm_e((string)$workspace['name'])?></h2></div><span class="soft-tag"><?=(int)$socialResult['total']?> resultado(s)</span></div>

        <form method="get" class="social-content-filters">
          <input type="hidden" name="page" value="social-media"><input type="hidden" name="workspace" value="<?=$workspaceId?>">
          <label><span>Buscar</span><input name="social_q" value="<?=adm_e($socialFilters['q'])?>" placeholder="Título ou ID"></label>
          <label><span>Status</span><select name="social_status">
            <option value="">Todos</option>
            <option value="attention" <?=$socialFilters['status']==='attention'?'selected':''?>>Precisa de atenção</option>
            <option value="draft" <?=$socialFilters['status']==='draft'?'selected':''?>>Rascunhos</option>
            <option value="queue" <?=$socialFilters['status']==='queue'?'selected':''?>>Fila / agenda</option>
            <option value="published" <?=$socialFilters['status']==='published'?'selected':''?>>Publicados</option>
            <option value="failed" <?=$socialFilters['status']==='failed'?'selected':''?>>Falhas</option>
          </select></label>
          <label><span>Canal</span><select name="social_channel">
            <option value="">Todos</option><option value="instagram" <?=$socialFilters['channel']==='instagram'?'selected':''?>>Instagram</option><option value="facebook" <?=$socialFilters['channel']==='facebook'?'selected':''?>>Facebook</option><option value="youtube" <?=$socialFilters['channel']==='youtube'?'selected':''?>>YouTube</option>
          </select></label>
          <label><span>Período</span><select name="social_period">
            <option value="7" <?=$socialFilters['period']===7?'selected':''?>>7 dias</option><option value="30" <?=$socialFilters['period']===30?'selected':''?>>30 dias</option><option value="90" <?=$socialFilters['period']===90?'selected':''?>>90 dias</option><option value="0" <?=$socialFilters['period']===0?'selected':''?>>Todo histórico</option>
          </select></label>
          <button class="btn ghost">Filtrar</button>
          <a class="btn ghost" href="<?=adm_e(adm_social_page_url($workspaceId))?>#social-content">Limpar</a>
        </form>

        <?php if(!$posts):?><div class="empty-chart"><strong>Nenhum conteúdo encontrado</strong><p>Ajuste os filtros ou prepare um novo conteúdo com IA.</p></div>
        <?php else:?><div class="social-compact-list" id="social-content">
          <?php foreach($posts as $post):
            $chs=json_decode((string)($post['channels_json']??'[]'),true);if(!is_array($chs))$chs=[];
            $locked=in_array((string)$post['status'],['publishing','published'],true);
            $postAsset=((int)($post['media_asset_id']??0)>0&&function_exists('adm_social_media_asset'))?adm_social_media_asset((int)$post['media_asset_id']):null;
            $postJob=((int)($post['publish_job_id']??0)>0&&function_exists('adm_operation_job'))?adm_operation_job((int)$post['publish_job_id']):null;
            $postPubs=adm_social_publications((int)$post['id']);
            $opPct=(int)($postJob['progress_percent']??((string)$post['status']==='published'?100:0));
            $opStage=trim((string)($postJob['progress_stage']??''));
            if($opStage==='')$opStage=match((string)$post['status']){'scheduled'=>'Agendado','approved'=>'Aguardando Worker','publishing'=>'Publicando','published'=>'Publicado','failed'=>'Falhou',default=>'Rascunho'};
            $opMsg=trim((string)($postJob['progress_message']??''));
            $autoSource=in_array((string)($post['source_type']??''),['radar','social_image_autopilot','radar_video'],true);
            $autoDraft=$autoSource
              && !(bool)adm_setting('social_manual_approval_required',false)
              && in_array((string)$post['status'],['draft','review'],true);
            if($autoDraft && empty($post['publish_job_id']) && $opStage==='Rascunho') $opStage='Autopilot preparando';
            $statusLabel=$autoDraft
              ?'AUTO'
              :match((string)$post['status']){'draft'=>'RASCUNHO','approved'=>'NA FILA','scheduled'=>'AGENDADO','publishing'=>'PUBLICANDO','published'=>'PUBLICADO','failed'=>'FALHOU',default=>strtoupper((string)$post['status'])};
            $needsAttention=in_array((string)$post['status'],['failed','publishing'],true)
              || (!$autoDraft && in_array((string)$post['status'],['draft','review'],true));
          ?>
            <details class="social-compact-row status-<?=adm_e((string)$post['status'])?> <?=$needsAttention?'needs-attention':''?>" data-social-post-id="<?=(int)$post['id']?>">
              <summary>
                <div class="social-row-status"><span class="pill <?=($post['status']==='published'?'on':($post['status']==='failed'?'off':'pending'))?>" data-social-post-status><?=adm_e($statusLabel)?></span></div>
                <div class="social-row-main"><strong><?=adm_e((string)$post['title'])?></strong><small>#<?=(int)$post['id']?> · <?=adm_e(date('d/m/Y H:i',strtotime((string)$post['created_at'])))?><?=!empty($post['scheduled_at'])?' · agenda '.adm_e(date('d/m H:i',strtotime((string)$post['scheduled_at']))):''?></small></div>
                <div class="social-row-channels"><?php foreach($chs as $c):?><span><?=adm_e(ucfirst((string)$c))?></span><?php endforeach;?><?php if(!$chs):?><span>Sem canal</span><?php endif;?></div>
                <div class="social-row-media"><span><?=adm_e(strtoupper((string)$post['media_type']))?></span></div>
                <div class="social-row-progress">
                  <?php if(!empty($post['publish_job_id'])):?><div><strong data-social-stage><?=adm_e($opStage)?></strong><b data-social-percent><?=$opPct?>%</b></div><div class="operation-track"><i data-social-progress-bar style="width:<?=max(0,min(100,$opPct))?>%"></i></div><?php else:?><small><?=adm_e($opStage)?></small><?php endif;?>
                </div>
                <span class="social-row-open">Detalhes</span>
              </summary>

              <div class="social-post-detail">
                <div class="social-operation-progress <?=empty($post['publish_job_id'])?'is-hidden':''?>" data-social-operation>
                  <div class="social-operation-top"><div><span>PROCESSO</span><strong data-social-stage><?=adm_e($opStage)?></strong></div><b data-social-percent><?=$opPct?>%</b></div>
                  <div class="operation-track"><i data-social-progress-bar style="width:<?=max(0,min(100,$opPct))?>%"></i></div>
                  <small data-social-message><?=adm_e($opMsg!==''?$opMsg:(!empty($post['scheduled_at'])?'Aguardando a data/hora programada.':'Acompanhe aqui sem sair da página.'))?></small>
                  <div class="social-publication-links" data-social-links><?php foreach($postPubs as $pp):if((string)$pp['status']!=='published'||empty($pp['remote_permalink']))continue;?><a href="<?=adm_e((string)$pp['remote_permalink'])?>" target="_blank" rel="noopener"><?=adm_e(ucfirst((string)$pp['channel']))?> ↗</a><?php endforeach;?></div>
                </div>

                <form method="post">
                  <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="workspace_id" value="<?=$workspaceId?>"><input type="hidden" name="post_id" value="<?=(int)$post['id']?>">
                  <?php if($postAsset):?><div class="social-post-media"><span><?=$postAsset['media_type']==='video'?'▶':'▧'?></span><div><strong>Biblioteca #<?=(int)$postAsset['id']?> · <?=adm_e((string)$postAsset['original_name'])?></strong><small><?=adm_e(strtoupper((string)$postAsset['source_type']))?> · <?=$postAsset['use_count']?> uso(s)</small></div><a href="<?=adm_e(adm_url('social-media-library',['workspace'=>$workspaceId]))?>">Abrir acervo →</a></div><?php endif;?>
                  <input type="hidden" name="media_asset_id" value="<?=(int)($post['media_asset_id']??0)?>">
                  <div class="social-form-grid"><label><span>Título interno</span><input name="title" value="<?=adm_e((string)$post['title'])?>" <?=$locked?'disabled':''?>></label><label><span>URL externa (fallback)</span><input name="media_url" value="<?=adm_e((string)$post['media_url'])?>" placeholder="Biblioteca Social tem prioridade" <?=$locked?'disabled':''?>></label></div>
                  <label><span>Instagram</span><textarea name="instagram_caption" rows="4" <?=$locked?'disabled':''?>><?=adm_e((string)$post['instagram_caption'])?></textarea></label>
                  <label><span>Facebook</span><textarea name="facebook_caption" rows="4" <?=$locked?'disabled':''?>><?=adm_e((string)$post['facebook_caption'])?></textarea></label>
                  <?php if(in_array((string)$post['media_type'],['reel','video'],true)):?><div class="social-youtube-copy"><div class="social-form-grid"><label><span>Título YouTube</span><input name="youtube_title" maxlength="100" value="<?=adm_e((string)($post['youtube_title']??$post['title']))?>" <?=$locked?'disabled':''?>></label><label><span>Privacidade YouTube</span><select name="youtube_privacy" <?=$locked?'disabled':''?>><option value="private" <?=$post['youtube_privacy']==='private'?'selected':''?>>Privado</option><option value="unlisted" <?=$post['youtube_privacy']==='unlisted'?'selected':''?>>Não listado</option><option value="public" <?=$post['youtube_privacy']==='public'?'selected':''?>>Público</option></select></label></div><label><span>Descrição YouTube</span><textarea name="youtube_description" rows="4" <?=$locked?'disabled':''?>><?=adm_e((string)($post['youtube_description']??''))?></textarea></label></div><?php endif;?>
                  <input type="hidden" name="media_type" value="<?=adm_e((string)$post['media_type'])?>">
                  <?php if(!$locked):?><div class="social-approval-row"><div class="social-channel-checks"><label><input type="checkbox" name="channels[instagram]" value="1" <?=in_array('instagram',$chs,true)?'checked':''?>><span>Instagram</span></label><label><input type="checkbox" name="channels[facebook]" value="1" <?=in_array('facebook',$chs,true)?'checked':''?>><span>Facebook</span></label><?php if(in_array((string)$post['media_type'],['reel','video'],true)):?><label><input type="checkbox" name="channels[youtube]" value="1" <?=in_array('youtube',$chs,true)?'checked':''?> <?=$ytConnected?'':'disabled'?>> <span>YouTube<?=$ytConnected?'':' · conectar'?></span></label><?php endif;?></div><label class="social-schedule"><span>Agendar (opcional)</span><input type="datetime-local" name="scheduled_at" value="<?=!empty($post['scheduled_at'])?adm_e(date('Y-m-d\TH:i',strtotime((string)$post['scheduled_at']))):''?>"></label><button class="btn ghost" name="action" value="social_save_post">Salvar</button><button class="btn ghost" name="action" value="social_schedule_post">Aprovar / agendar</button><button class="btn primary social-publish-now" name="action" value="social_publish_now">🚀 Publicar agora</button></div><?php endif;?>
                </form>
                <?php if(!empty($post['last_error'])):?><div class="flash error"><?=adm_e((string)$post['last_error'])?></div><?php endif;?>
              </div>
            </details>
          <?php endforeach;?>
        </div>

        <?php if((int)$socialResult['pages']>1):?><nav class="social-pagination" aria-label="Paginação de conteúdos">
          <?php $base=['social_status'=>$socialFilters['status'],'social_channel'=>$socialFilters['channel'],'social_period'=>$socialFilters['period'],'social_q'=>$socialFilters['q']]; ?>
          <a class="btn ghost <?=($socialResult['page']<=1?'disabled':'')?>" href="<?=adm_e(adm_social_page_url($workspaceId,array_merge($base,['social_page'=>max(1,$socialResult['page']-1)])))?>#social-content">← Anterior</a>
          <span>Página <strong><?=(int)$socialResult['page']?></strong> de <strong><?=(int)$socialResult['pages']?></strong> · <?=(int)$socialResult['total']?> conteúdo(s)</span>
          <a class="btn ghost <?=($socialResult['page']>=$socialResult['pages']?'disabled':'')?>" href="<?=adm_e(adm_social_page_url($workspaceId,array_merge($base,['social_page'=>min($socialResult['pages'],$socialResult['page']+1)])))?>#social-content">Próxima →</a>
        </nav><?php endif;?>
        <?php endif;?>
      </section>

      <section class="panel security-panel" id="social-config">
        <div class="panel-head"><div><span class="eyebrow">SEGURANÇA E INTEGRAÇÕES</span><h2>Configuração técnica protegida</h2></div><span class="pill <?=($connected&&$ytConnected)?'on':'pending'?>"><?=($connected&&$ytConnected)?'PROTEGIDA':'ATENÇÃO'?></span></div>
        <p class="muted">Na operação diária nenhuma credencial é exibida. Tokens, secrets e chaves continuam criptografados; esta área serve apenas para substituir, validar ou desconectar integrações.</p>
        <div class="security-status-grid">
          <div><span>Meta produção</span><strong><?=$connected?'Conectada':'Pendente'?></strong><small><?=$connectionMode==='system_user'?'Token permanente configurado · valor oculto':'OAuth / token não exposto'?></small></div>
          <div><span>Meta App Secret</span><strong><?=!empty($meta['secret'])?'Configurado':'Pendente'?></strong><small>O valor salvo nunca é mostrado novamente.</small></div>
          <div><span>YouTube OAuth</span><strong><?=$ytConnected?'Conectado':'Pendente'?></strong><small><?=$ytConnected?'Refresh token protegido e oculto':'Autorize pelo popup seguro'?></small></div>
        </div>

        <details class="security-vault">
          <summary><span>⚙ Configuração técnica / Segurança</span><small>Abrir somente para trocar credenciais ou desconectar</small></summary>
          <div class="security-vault-body">
            <section>
              <h3>Meta · token permanente</h3>
              <p class="muted">O token atual não pode ser visualizado. Para trocar, informe um novo token completo.</p>
              <form method="post" class="social-system-token-form">
                <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                <input type="hidden" name="action" value="social_connect_system_token">
                <input type="hidden" name="workspace_id" value="<?=$workspaceId?>">
                <label><span>Novo token permanente</span><input type="password" name="meta_system_token" required autocomplete="new-password" placeholder="<?=$connected?'Token atual protegido · digite somente para substituir':'Cole o token permanente'?>"></label>
                <div class="form-actions"><button class="btn primary"><?=$connectionMode==='system_user'?'Validar / substituir token':'Conectar token permanente'?></button><?php if(!empty($meta['configured'])):?><a class="btn ghost" href="<?=adm_e(adm_social_page_url($workspaceId,['oauth'=>'start']))?>">Usar OAuth</a><?php endif;?></div>
              </form>
            </section>

            <section>
              <h3>Meta App / OAuth</h3>
              <form method="post">
                <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_save_meta_config">
                <div class="social-form-grid three">
                  <label><span>Meta App ID</span><input name="meta_app_id" value="<?=adm_e((string)($meta['config']['app_id']??''))?>" placeholder="App ID"></label>
                  <label><span>Novo App Secret</span><input type="password" name="meta_app_secret" autocomplete="new-password" placeholder="<?=!empty($meta['secret'])?'Secret atual protegido · deixe vazio para manter':'App Secret'?>"></label>
                  <label><span>Graph API</span><input name="meta_graph_version" value="<?=adm_e(adm_social_meta_graph_version())?>"></label>
                </div>
                <label><span>OAuth Redirect URI</span><input value="<?=adm_e(adm_social_callback_url())?>" readonly></label>
                <div class="form-actions"><button class="btn primary">Salvar configuração técnica</button></div>
              </form>
            </section>

            <?php if($connected||$ytConnected):?>
            <section class="security-danger-zone">
              <h3>Ações sensíveis</h3>
              <p class="muted">Desconectar remove a autorização operacional deste workspace. As credenciais nunca são reveladas.</p>
              <div class="form-actions">
                <?php if($connected):?><form method="post" class="social-disconnect-form"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_disconnect"><input type="hidden" name="workspace_id" value="<?=$workspaceId?>"><button class="btn ghost">Desconectar Meta deste workspace</button></form><?php endif;?>
                <?php if($ytConnected):?><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="social_youtube_disconnect"><input type="hidden" name="workspace_id" value="<?=$workspaceId?>"><button class="btn ghost">Desconectar YouTube</button></form><?php endif;?>
              </div>
            </section>
            <?php endif;?>
          </div>
        </details>
      </section>
    </div>
    <?php
}
