<?php

declare(strict_types=1);

require_once __DIR__.'/deploy_public_archive.php';
require_once __DIR__.'/deploy_runtime_preflight.php';

/**
 * Cotativa Deploy Center / Remote v1
 * GitHub -> staging -> backup -> deploy -> healthcheck -> rollback.
 *
 * Security principles:
 * - GitHub token is encrypted through integrations, never committed.
 * - Only allowlisted project paths may be changed.
 * - config/, storage/, .git/, .github/ and secret files are blocked.
 * - Every deploy creates a file snapshot before writing.
 * - PHP files are linted before production is touched when CLI execution is available.
 */

function adm_deploy_config(): array
{
    $i=adm_integration('deploy_github');
    $cfg=is_array($i['config']??null)?$i['config']:[];
    return [
        'enabled'=>(bool)($i['enabled']??false),
        'repo'=>(string)($cfg['repo']??'vitapetoncologia/cotativa-admin'),
        'branch'=>(string)($cfg['branch']??'main'),
        'manifest_path'=>(string)($cfg['manifest_path']??'deploy/release.json'),
        'token'=>(string)($i['secret']??''),
    ];
}

/**
 * Public source is opt-in via an explicitly configured repository name.
 * Never forward a stored private-repository token to the public source.
 * All other GitHub origins remain private and require their own token.
 */
function adm_deploy_source_auth_token(array $cfg): string
{
    $repo=trim((string)($cfg['repo']??''));
    if(!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#D',$repo)){
        throw new RuntimeException('Repositório GitHub inválido.');
    }
    if(strcasecmp($repo,'Cotativa/cotativa-platform')===0){
        return ''; // Public GitHub Contents / Trees APIs support unauthenticated reads.
    }
    $token=(string)($cfg['token']??'');
    if($token===''){
        throw new RuntimeException('Informe um token GitHub com acesso de leitura ao repositório privado.');
    }
    return $token;
}

function adm_deploy_rate_limit(string $key,int $seconds=8): void
{
    $k='deploy_rl_'.$key;
    $last=(int)($_SESSION[$k]??0);
    if($last>0 && (time()-$last)<$seconds) throw new RuntimeException('Aguarde alguns segundos antes de repetir esta ação.');
    $_SESSION[$k]=time();
}

function adm_deploy_path_allowed(string $path): bool
{
    $path=str_replace('\\','/',$path);
    if($path==='' || str_starts_with($path,'/') || str_contains($path,'../') || str_contains($path,'/..') || str_contains($path,"\0")) return false;
    if(!preg_match('#^[A-Za-z0-9._/-]+$#',$path)) return false;

    foreach(['config/','storage/','.git/','.github/','vendor/','node_modules/'] as $blocked){
        if(str_starts_with($path,$blocked)) return false;
    }
    foreach(['secrets.php','database.php','.env','.htaccess'] as $blockedFile){
        if($path===$blockedFile || str_ends_with($path,'/'.$blockedFile)) return false;
    }

    $allowedPrefixes=['admin/','app/','cron/','includes/','templates/','assets/','diagnostico-site/','webhooks/'];
    $ok=in_array($path,[
        'index.php','robots.txt','sitemap.php','pagamento.php','recibo.php',
        'diagnostico-site.php','site-intelligence-api.php'
    ],true);
    foreach($allowedPrefixes as $prefix) if(str_starts_with($path,$prefix)) $ok=true;
    if(!$ok) return false;

    $ext=strtolower(pathinfo($path,PATHINFO_EXTENSION));
    if(in_array($ext,['php','js','css','json','svg','webp','png','jpg','jpeg','ico','txt','xml'],true)) return true;

    // DOT Office Living 3D assets are allowed only inside the dedicated
    // model directory. Do not open GLTF/GLB/BIN deployment globally.
    if(str_starts_with($path,'admin/assets/dot-office/models/')
        && in_array($ext,['gltf','glb','bin'],true)) return true;

    return false;
}

function adm_deploy_safe_abs(string $relative): string
{
    if(!adm_deploy_path_allowed($relative)) throw new RuntimeException('Caminho de deploy bloqueado: '.$relative);
    return COTATIVA_ROOT.'/'.ltrim($relative,'/');
}

function adm_deploy_http_retryable(int $code,string $error=''): bool
{
    $error=strtolower($error);
    if($code===0) return true;
    if($code===408||$code===425||$code===429) return true;
    if($code>=500&&$code<=599) return true;
    return str_contains($error,'timed out')
        || str_contains($error,'timeout')
        || str_contains($error,'could not resolve')
        || str_contains($error,'could not connect')
        || str_contains($error,'connection reset')
        || str_contains($error,'connection refused');
}

function adm_deploy_http_json(string $url,string $token=''): array
{
    if(!function_exists('curl_init')) throw new RuntimeException('A extensão cURL não está disponível neste servidor.');

    $headers=[
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: Cotativa-Deploy/'.COTATIVA_ADMIN_VERSION,
    ];
    if($token!=='') $headers[]='Authorization: Bearer '.$token;

    $lastCode=0;$lastErr='';$lastBody='';
    $attempts=3;
    for($attempt=1;$attempt<=$attempts;$attempt++){
        $ch=curl_init($url);
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_FOLLOWLOCATION=>true,
            CURLOPT_MAXREDIRS=>3,
            CURLOPT_CONNECTTIMEOUT=>$attempt===1?12:18,
            CURLOPT_TIMEOUT=>$attempt===1?35:55,
            CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_SSL_VERIFYPEER=>true,
        ]);
        $body=curl_exec($ch);
        $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
        $err=(string)curl_error($ch);
        curl_close($ch);

        $lastCode=$code;$lastErr=$err;$lastBody=is_string($body)?$body:'';
        if($body!==false&&$body!==''&&$code>=200&&$code<300){
            $json=json_decode((string)$body,true);
            if(!is_array($json)) throw new RuntimeException('Resposta inválida do GitHub.');
            if($attempt>1) adm_log('DEPLOY_GITHUB_RECOVERED',['attempt'=>$attempt,'endpoint'=>parse_url($url,PHP_URL_PATH)]);
            return $json;
        }

        $retryable=adm_deploy_http_retryable($code,$err);
        if(!$retryable||$attempt===$attempts) break;
        adm_log('DEPLOY_GITHUB_RETRY',[
            'attempt'=>$attempt,'code'=>$code,'error'=>mb_substr($err,0,300),
            'endpoint'=>parse_url($url,PHP_URL_PATH)
        ]);
        usleep($attempt===1?350000:850000);
    }

    if($lastBody!==''){
        $json=json_decode($lastBody,true);
        if($lastCode<200||$lastCode>=300){
            $msg=is_array($json)?(string)($json['message']??'HTTP '.$lastCode):'HTTP '.$lastCode;
            throw new RuntimeException('GitHub respondeu '.$lastCode.': '.$msg);
        }
    }
    throw new RuntimeException('GitHub indisponível após '.$attempts.' tentativas'.($lastErr!==''?': '.$lastErr:'.'));
}

function adm_deploy_http_api(string $method,string $url,string $token='',?array $payload=null,bool $binary=false): array
{
    if(!function_exists('curl_init')) throw new RuntimeException('A extensão cURL não está disponível neste servidor.');

    $baseHeaders=[
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: Cotativa-Deploy/'.COTATIVA_ADMIN_VERSION,
    ];
    if($token!=='') $baseHeaders[]='Authorization: Bearer '.$token;

    $lastCode=0;$lastErr='';$lastBody='';
    $attempts=3;
    for($attempt=1;$attempt<=$attempts;$attempt++){
        $headers=$baseHeaders;
        $ch=curl_init($url);
        $opts=[
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_FOLLOWLOCATION=>true,
            CURLOPT_MAXREDIRS=>5,
            CURLOPT_CONNECTTIMEOUT=>$attempt===1?12:18,
            CURLOPT_TIMEOUT=>$binary?90:70,
            CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_CUSTOMREQUEST=>strtoupper($method),
        ];
        if($payload!==null){
            $headers[]='Content-Type: application/json';
            $opts[CURLOPT_HTTPHEADER]=$headers;
            $opts[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        }
        curl_setopt_array($ch,$opts);
        $body=curl_exec($ch);
        $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
        $err=(string)curl_error($ch);
        curl_close($ch);

        $lastCode=$code;$lastErr=$err;$lastBody=is_string($body)?$body:'';
        if($body!==false&&$code>=200&&$code<300){
            if($attempt>1) adm_log('DEPLOY_GITHUB_API_RECOVERED',['attempt'=>$attempt,'endpoint'=>parse_url($url,PHP_URL_PATH)]);
            if($binary) return ['code'=>$code,'body'=>(string)$body,'json'=>null];
            $json=$body!==''?json_decode((string)$body,true):[];
            return ['code'=>$code,'body'=>(string)$body,'json'=>is_array($json)?$json:[]];
        }

        $retryable=adm_deploy_http_retryable($code,$err);
        if(!$retryable||$attempt===$attempts) break;
        adm_log('DEPLOY_GITHUB_API_RETRY',[
            'attempt'=>$attempt,'code'=>$code,'error'=>mb_substr($err,0,300),
            'endpoint'=>parse_url($url,PHP_URL_PATH)
        ]);
        usleep($attempt===1?350000:850000);
    }

    if($lastBody!==''){
        $json=json_decode($lastBody,true);
        $msg=is_array($json)?(string)($json['message']??('HTTP '.$lastCode)):('HTTP '.$lastCode);
        throw new RuntimeException('GitHub respondeu '.$lastCode.': '.$msg);
    }
    throw new RuntimeException('GitHub indisponível após '.$attempts.' tentativas'.($lastErr!==''?': '.$lastErr:'.'));
}

function adm_deploy_encode_path(string $path): string
{
    return implode('/',array_map('rawurlencode',explode('/',trim($path,'/'))));
}

function adm_deploy_github_file(string $path,string $ref): array
{
    $cfg=adm_deploy_config();
    if(!$cfg['enabled']) throw new RuntimeException('Deploy Center ainda não está habilitado.');
    $token=adm_deploy_source_auth_token($cfg);
    $url='https://api.github.com/repos/'.$cfg['repo'].'/contents/'.adm_deploy_encode_path($path).'?ref='.rawurlencode($ref);
    $row=adm_deploy_http_json($url,$token);
    if(($row['type']??'')!=='file') throw new RuntimeException('O caminho remoto não é um arquivo: '.$path);
    $content=base64_decode(str_replace(["\r","\n"],'',(string)($row['content']??'')),true);
    if($content===false) throw new RuntimeException('Não foi possível decodificar '.$path.'.');
    return [
        'path'=>$path,
        'content'=>$content,
        'git_sha'=>(string)($row['sha']??''),
        'size'=>strlen($content),
        'sha256'=>hash('sha256',$content),
    ];
}

function adm_deploy_remote_manifest(bool $record=true): array
{
    $cfg=adm_deploy_config();
    $row=adm_deploy_github_file($cfg['manifest_path'],$cfg['branch']);
    $m=json_decode($row['content'],true);
    if(!is_array($m)) throw new RuntimeException('Manifesto de release inválido.');
    if((int)($m['schema']??0)!==1) throw new RuntimeException('Schema do manifesto não suportado.');
    if((string)($m['product']??'')!=='cotativa-admin') throw new RuntimeException('Manifesto não pertence ao Cotativa Admin.');
    $version=trim((string)($m['version']??''));
    $source=trim((string)($m['source_ref']??''));
    $min=trim((string)($m['min_version']??'0.0.0'));
    $files=$m['files']??[];
    if($version==='' || $source==='' || !is_array($files) || !$files) throw new RuntimeException('Manifesto incompleto.');
    if(!preg_match('/^[A-Fa-f0-9]{40}$/',$source)) throw new RuntimeException('source_ref precisa ser um commit SHA imutável.');
    if(version_compare(COTATIVA_ADMIN_VERSION,$min,'<')) throw new RuntimeException('Esta release exige Cotativa Admin '.$min.' ou superior.');

    $normalized=[];
    $seen=[];
    foreach($files as $item){
        $path=is_array($item)?trim((string)($item['path']??'')):trim((string)$item);
        if(!adm_deploy_path_allowed($path)) throw new RuntimeException('Manifesto contém caminho bloqueado: '.$path);
        if(isset($seen[$path])) throw new RuntimeException('Manifesto contém arquivo duplicado: '.$path);
        $seen[$path]=true;
        $sha256=is_array($item)?strtolower(trim((string)($item['sha256']??''))):'';
        $gitSha=is_array($item)?strtolower(trim((string)($item['git_sha']??''))):'';
        if($sha256!=='' && !preg_match('/^[a-f0-9]{64}$/D',$sha256))
            throw new RuntimeException('SHA-256 inválido no manifesto: '.$path);
        if($gitSha!=='' && !preg_match('/^[a-f0-9]{40}$/D',$gitSha))
            throw new RuntimeException('Git SHA inválido no manifesto: '.$path);
        $normalized[]=['path'=>$path,'sha256'=>$sha256,'git_sha'=>$gitSha];
    }
    $m['version']=$version;$m['source_ref']=$source;$m['min_version']=$min;$m['files']=$normalized;
    $m['_manifest_sha256']=$row['sha256'];

    if($record){
        adm_set_setting('deploy_last_checked_at',adm_now());
        adm_set_setting('deploy_last_checked_version',$version);
        adm_set_setting('deploy_last_checked_ref',$source);
        try{
            adm_db()->prepare("INSERT INTO deploy_releases(version,source_ref,manifest_hash,status,manifest_json,discovered_at,updated_at)
                VALUES(?,?,?,?,?,NOW(),NOW())
                ON DUPLICATE KEY UPDATE source_ref=VALUES(source_ref),manifest_hash=VALUES(manifest_hash),status='available',manifest_json=VALUES(manifest_json),updated_at=NOW()")
                ->execute([$version,$source,$row['sha256'],'available',json_encode($m,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
        }catch(Throwable){}
        adm_deploy_event(null,'REMOTE_CHECK','info','Release remota verificada',['version'=>$version,'source_ref'=>$source,'files'=>count($normalized)]);
    }
    return $m;
}

function adm_deploy_event(?int $runId,string $type,string $severity,string $message,array $meta=[]): void
{
    try{
        adm_db()->prepare("INSERT INTO deploy_events(run_id,event_type,severity,message,meta_json,created_at) VALUES(?,?,?,?,?,NOW())")
            ->execute([$runId,$type,$severity,mb_substr($message,0,1000),json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }catch(Throwable){}
}

function adm_deploy_exec_available(): bool
{
    if(!function_exists('exec')) return false;
    $disabled=array_map('trim',explode(',',(string)ini_get('disable_functions')));
    return !in_array('exec',$disabled,true);
}

function adm_deploy_php_cli(): ?string
{
    if(!adm_deploy_exec_available()) return null;

    $candidates=[
        '/usr/local/bin/ea-php85',
        '/opt/cpanel/ea-php85/root/usr/bin/php',
        '/usr/local/bin/php',
        '/usr/bin/php',
    ];
    if(defined('PHP_BINDIR') && PHP_BINDIR!=='') $candidates[]=rtrim((string)PHP_BINDIR,'/').'/php';
    if(PHP_SAPI==='cli' && defined('PHP_BINARY') && PHP_BINARY!=='') $candidates[]=(string)PHP_BINARY;

    foreach(array_values(array_unique($candidates)) as $candidate){
        if($candidate==='' || !str_starts_with($candidate,'/')) continue;
        $out=[];$code=0;
        @exec(escapeshellarg($candidate).' -v 2>&1',$out,$code);
        $banner=trim(implode("\n",$out));
        if($code!==0 || stripos($banner,'PHP ')===false) continue;
        if(!preg_match('/PHP\\s+([0-9]+\\.[0-9]+(?:\\.[0-9]+)?)/i',$banner,$m)) continue;
        $version=(string)$m[1];
        // A CLI parser older than the actual web runtime can report false syntax
        // errors for supported features. Use only a CLI at least as new as the
        // production runtime; TOKEN_PARSE on the web runtime stays authoritative.
        $minimumCliVersion=PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.0';
        if(version_compare($version,$minimumCliVersion,'<')) continue;
        return $candidate;
    }
    return null;
}

function adm_deploy_lint_file(string $path): array
{
    if(strtolower(pathinfo($path,PATHINFO_EXTENSION))!=='php') return ['ok'=>true,'message'=>'não PHP'];

    $bytes=@file_get_contents($path);
    if($bytes===false) return ['ok'=>false,'message'=>'Não foi possível ler o arquivo para validação.'];
    $size=strlen($bytes);
    $sha=hash('sha256',$bytes);

    // Autoridade principal: o mesmo runtime PHP que executa o Admin/produção.
    if(defined('TOKEN_PARSE')){
        try{
            token_get_all($bytes,TOKEN_PARSE);
        }catch(ParseError $e){
            return [
                'ok'=>false,
                'message'=>'Runtime PHP '.PHP_VERSION.' rejeitou a sintaxe: '.$e->getMessage().' · sha256 '.$sha.' · '.$size.' bytes',
                'runtime'=>PHP_VERSION,
                'sha256'=>$sha,
                'size'=>$size,
            ];
        }catch(Throwable $e){
            return [
                'ok'=>false,
                'message'=>'Falha no parser do runtime PHP '.PHP_VERSION.': '.$e->getMessage().' · sha256 '.$sha.' · '.$size.' bytes',
                'runtime'=>PHP_VERSION,
                'sha256'=>$sha,
                'size'=>$size,
            ];
        }
    }

    // If an equally recent (or newer) CLI parser is available, its syntax
    // failure is authoritative too. The web runtime parser always runs first.
    $cli=null;$cliVersion='';$cliMessage='';
    if(adm_deploy_exec_available()){
        $cli=adm_deploy_php_cli();
        if($cli!==null){
            $vout=[];$vcode=0;
            @exec(escapeshellarg($cli).' -v 2>&1',$vout,$vcode);
            $cliVersion=trim(implode("\n",$vout));
            $out=[];$code=0;
            @exec(escapeshellarg($cli).' -l '.escapeshellarg($path).' 2>&1',$out,$code);
            $cliMessage=trim(implode("\n",$out));
            if($code!==0){
                adm_log('DEPLOY_CLI_LINT_BLOCKED',[
                    'path'=>$path,
                    'runtime_php'=>PHP_VERSION,
                    'cli'=>$cli,
                    'cli_version'=>$cliVersion,
                    'cli_message'=>$cliMessage,
                    'sha256'=>$sha,
                    'size'=>$size,
                ]);
                // A parser as recent as the web runtime rejected this file.
                // Never deploy a syntactically rejected PHP release.
                return [
                    'ok'=>false,
                    'message'=>'PHP CLI compatível rejeitou a sintaxe. '.$cliMessage.' · sha256 '.$sha.' · '.$size.' bytes',
                    'runtime'=>PHP_VERSION,
                    'cli'=>$cli,
                    'cli_version'=>$cliVersion,
                    'sha256'=>$sha,
                    'size'=>$size,
                ];
            }
        }
    }

    return [
        'ok'=>true,
        'message'=>'Runtime PHP '.PHP_VERSION.' validou a sintaxe'.($cliMessage!==''?' · CLI diagnóstico: '.$cliMessage:''),
        'runtime'=>PHP_VERSION,
        'cli'=>$cli,
        'cli_version'=>$cliVersion,
        'sha256'=>$sha,
        'size'=>$size,
    ];
}

/**
 * A GitHub blob SHA is SHA-1 of "blob <byte-length>\0<raw bytes>".
 * Comparing the local blob hash with the pinned remote tree allows a deploy
 * to skip network downloads without relying on timestamps or a previous run.
 */
function adm_deploy_git_blob_sha(string $content): string
{
    return sha1('blob '.strlen($content)."\0".$content);
}

function adm_deploy_local_blob_sha(string $path): ?string
{
    if(!is_file($path)||is_link($path))return null;
    $size=@filesize($path);
    if(!is_int($size)||$size<0)return null;
    $handle=@fopen($path,'rb');
    if(!$handle)return null;
    try{
        $context=hash_init('sha1');
        hash_update($context,'blob '.$size."\0");
        $read=hash_update_stream($context,$handle);
        if($read!==$size)return null;
        return hash_final($context);
    }finally{
        fclose($handle);
    }
}

/**
 * Legacy manifests may not contain per-file hashes. Resolve them with just
 * ONE GitHub tree request pinned to the immutable release SHA. A failure
 * degrades safely to downloading missing-hash files (the previous behavior).
 */
function adm_deploy_manifest_with_blob_shas(array $manifest): array
{
    $missing=false;
    foreach($manifest['files'] as $item){
        if(empty($item['git_sha'])){$missing=true;break;}
    }
    if(!$missing)return $manifest;
    try{
        $cfg=adm_deploy_config();
        if(!$cfg['enabled'])throw new RuntimeException('Deploy Center desabilitado.');
        $token=adm_deploy_source_auth_token($cfg);
        $source=(string)($manifest['source_ref']??'');
        if(!preg_match('/^[a-fA-F0-9]{40}$/D',$source))
            throw new RuntimeException('Referência da release inválida.');
        if(!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#',$cfg['repo']))
            throw new RuntimeException('Repositório GitHub inválido.');
        $url='https://api.github.com/repos/'.$cfg['repo'].'/git/trees/'.$source.'?recursive=1';
        $tree=adm_deploy_http_json($url,$token);
        if(!empty($tree['truncated'])||!is_array($tree['tree']??null))
            throw new RuntimeException('Árvore GitHub incompleta.');
        $hashes=[];
        foreach($tree['tree'] as $row){
            if(($row['type']??'')!=='blob')continue;
            $sha=strtolower((string)($row['sha']??''));
            if(preg_match('/^[a-f0-9]{40}$/D',$sha))$hashes[(string)($row['path']??'')]=$sha;
        }
        foreach($manifest['files'] as &$item){
            if(($item['git_sha']??'')==='')$item['git_sha']=$hashes[(string)$item['path']]??'';
        }
        unset($item);
    }catch(Throwable $e){
        adm_deploy_event(null,'INCREMENTAL','warning',
            'Hashes remotos indisponíveis. Arquivos sem hash serão baixados normalmente.',
            ['reason'=>mb_substr($e->getMessage(),0,240)]);
    }
    return $manifest;
}

/** Pure, read-only preflight: does not download files or modify production. */
function adm_deploy_plan_files(array $manifest,bool $forceFull=false): array
{
    $download=[];$unchanged=[];
    foreach($manifest['files'] as $item){
        $path=(string)($item['path']??'');
        $target=adm_deploy_safe_abs($path);
        $expected=strtolower(trim((string)($item['git_sha']??'')));
        if(!$forceFull && preg_match('/^[a-f0-9]{40}$/D',$expected)
            && adm_deploy_local_blob_sha($target)===$expected){
            $unchanged[]=$path;
        }else{
            $download[]=$item;
        }
    }
    return ['download'=>$download,'unchanged'=>$unchanged,
        'total'=>count($manifest['files']),'force_full'=>$forceFull];
}

function adm_deploy_validated_stage_root(int $runId,array $manifest): ?string
{
    if($runId<=0)return null;
    $stmt=adm_db()->prepare("SELECT action,status,target_version,source_ref
        FROM deploy_runs WHERE id=? LIMIT 1");
    $stmt->execute([$runId]);
    $row=$stmt->fetch(PDO::FETCH_ASSOC);
    if(!is_array($row)||$row['action']!=='validate'||$row['status']!=='validated'
        ||(string)$row['target_version']!==(string)$manifest['version']
        ||strtolower((string)$row['source_ref'])!==strtolower((string)$manifest['source_ref'])){
        return null;
    }
    $root=COTATIVA_ROOT.'/storage/deploy/staging/'.$runId;
    return is_dir($root)?$root:null;
}

function adm_deploy_stage_manifest(array $manifest,int $runId,bool $forceFull=false,?int $validatedRunId=null): array
{
    $manifest=adm_deploy_manifest_with_blob_shas($manifest);
    $plan=adm_deploy_plan_files($manifest,$forceFull);
    $stage=COTATIVA_ROOT.'/storage/deploy/staging/'.$runId;
    if(!is_dir($stage) && !@mkdir($stage,0755,true) && !is_dir($stage))
        throw new RuntimeException('Não foi possível criar staging do deploy.');

    // Only an authenticated, previously VALIDATED run for this same immutable
    // commit is reusable, and every reused file gets hash-checked again.
    $reuseRoot=(!$forceFull && $validatedRunId!==null)
        ?adm_deploy_validated_stage_root($validatedRunId,$manifest):null;
    $files=[];$downloaded=0;$reused=0;
    $publicSource=adm_deploy_public_archive_mode(adm_deploy_config());
    $archive=null;
    try{
    foreach($plan['download'] as $item){
        $path=(string)$item['path'];
        $expectedGit=strtolower((string)($item['git_sha']??''));
        $expected256=strtolower((string)($item['sha256']??''));
        $dest=$stage.'/'.$path;
        $dir=dirname($dest);
        if(!is_dir($dir) && !@mkdir($dir,0755,true) && !is_dir($dir))
            throw new RuntimeException('Não foi possível criar staging para '.$path.'.');
        $cache=$reuseRoot!==null?$reuseRoot.'/'.$path:'';
        $fromCache=$cache!=='' && is_file($cache) && !is_link($cache)
            && ($expectedGit!=='' && adm_deploy_local_blob_sha($cache)===$expectedGit);
        if($fromCache && $expected256!==''
            && hash_file('sha256',$cache)!==$expected256)$fromCache=false;
        if($fromCache){
            if(!@copy($cache,$dest))
                throw new RuntimeException('Não foi possível reaproveitar o staging de '.$path.'.');
            $reused++;
        }else{
            if($publicSource){
                // One pinned ZIP download, instead of a request for every file.
                // The ZIP itself is never extracted: only allowlisted, hash-
                // verified bytes may be written into the protected staging.
                if($archive===null){
                    $archive=adm_deploy_public_archive_open((string)$manifest['source_ref'],$stage);
                }
                $content=adm_deploy_public_archive_file($archive,$path,$expectedGit,$expected256);
            }else{
                // Preserve the existing authenticated private-repo transport.
                $remote=adm_deploy_github_file($path,(string)$manifest['source_ref']);
                $content=$remote['content'];
                $gitSha=adm_deploy_git_blob_sha($content);
                if(!hash_equals(strtolower((string)$remote['git_sha']),$gitSha)
                    ||($expectedGit!==''&&!hash_equals($expectedGit,$gitSha))){
                    throw new RuntimeException('Conteúdo divergente do commit GitHub: '.$path);
                }
                if($expected256!==''&&!hash_equals($expected256,(string)$remote['sha256']))
                    throw new RuntimeException('Hash SHA-256 divergente em '.$path.'.');
            }
            if(@file_put_contents($dest,$content,LOCK_EX)===false)
                throw new RuntimeException('Falha ao preparar '.$path.'.');
            $downloaded++;
        }
        if($expectedGit!=='' && adm_deploy_local_blob_sha($dest)!==$expectedGit)
            throw new RuntimeException('Integridade do staging não confirmada: '.$path);
        $lint=adm_deploy_lint_file($dest);
        if(!$lint['ok'])throw new RuntimeException('PHP inválido em '.$path.': '.$lint['message']);
        $files[]=['path'=>$path];
    }
    }finally{
        // Even failed validation must not leave a ZIP in the staging directory.
        adm_deploy_public_archive_close($archive);
    }
    $summary=['dir'=>$stage,'files'=>$files,'total'=>(int)$plan['total'],
        'changed'=>count($files),'unchanged'=>count($plan['unchanged']),
        'downloaded'=>$downloaded,'reused'=>$reused,'force_full'=>$forceFull];
    adm_deploy_event($runId,'INCREMENTAL','info','Pré-flight de conteúdo concluído',[
        'total'=>$summary['total'],'changed'=>$summary['changed'],
        'unchanged'=>$summary['unchanged'],'downloaded'=>$downloaded,'reused'=>$reused,
        'force_full'=>$forceFull]);
    return $summary;
}

function adm_deploy_create_run(string $action,array $manifest=[]): int
{
    $target=(string)($manifest['version']??COTATIVA_ADMIN_VERSION);
    $source=(string)($manifest['source_ref']??'');
    adm_db()->prepare("INSERT INTO deploy_runs(action,status,previous_version,target_version,source_ref,requested_by,started_at,created_at)
        VALUES(?,?,?,?,?,?,NOW(),NOW())")
        ->execute([$action,'running',COTATIVA_ADMIN_VERSION,$target,$source,adm_user()['id']??null]);
    return (int)adm_db()->lastInsertId();
}

function adm_deploy_finish_run(int $runId,string $status,string $message,array $health=[]): void
{
    adm_db()->prepare("UPDATE deploy_runs SET status=?,message=?,health_json=?,finished_at=NOW() WHERE id=?")
        ->execute([$status,mb_substr($message,0,1000),json_encode($health,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$runId]);
}

function adm_deploy_validate_remote(?array $manifest=null): array
{
    adm_deploy_rate_limit('validate',5);
    $manifest=$manifest??adm_deploy_remote_manifest(true);
    adm_deploy_require_public_upgrade_ready(adm_deploy_config());
    $runId=adm_deploy_create_run('validate',$manifest);
    try{
        $staged=adm_deploy_stage_manifest($manifest,$runId);
        $count=count($staged['files']);
        $summary=$staged['total'].' conferidos · '.$staged['unchanged'].' idênticos · '
            .$staged['downloaded'].' baixados e validados.';
        adm_deploy_finish_run($runId,'validated',$summary);
        adm_deploy_event($runId,'VALIDATE','success','Release validada sem tocar em produção',[
            'version'=>$manifest['version'],'files'=>$count,
            'total'=>$staged['total'],'downloaded'=>$staged['downloaded'],
            'unchanged'=>$staged['unchanged'],'reused'=>$staged['reused']]);
        return ['run_id'=>$runId,'version'=>$manifest['version'],'files'=>$count,
            'total'=>$staged['total'],'downloaded'=>$staged['downloaded'],
            'unchanged'=>$staged['unchanged'],'reused'=>$staged['reused']];
    }catch(Throwable $e){
        adm_deploy_finish_run($runId,'failed',$e->getMessage());
        adm_deploy_event($runId,'VALIDATE','error','Validação falhou',['error'=>$e->getMessage()]);
        throw $e;
    }
}

function adm_deploy_backup_one(int $runId,string $path): array
{
    $target=adm_deploy_safe_abs($path);
    $exists=is_file($target);
    $backupRel='storage/deploy/backups/'.$runId.'/'.$path;
    $backupAbs=COTATIVA_ROOT.'/'.$backupRel;
    $beforeSha=$exists?hash_file('sha256',$target):'';
    if($exists){
        $dir=dirname($backupAbs); if(!is_dir($dir)) @mkdir($dir,0755,true);
        if(!@copy($target,$backupAbs)) throw new RuntimeException('Falha ao criar backup de '.$path.'.');
    }
    adm_db()->prepare("INSERT INTO deploy_backups(run_id,path,backup_path,existed_before,sha256,created_at) VALUES(?,?,?,?,?,NOW())")
        ->execute([$runId,$path,$exists?$backupRel:null,$exists?1:0,$beforeSha]);
    return ['exists'=>$exists,'sha256'=>$beforeSha,'backup'=>$exists?$backupRel:''];
}

function adm_deploy_apply_staged(int $runId,array $files,string $stageDir): int
{
    $count=0;
    // Only changed files have staging entries and require backup/write.
    foreach($files as $item){
        $path=(string)$item['path'];
        $src=$stageDir.'/'.$path;
        if(!is_file($src)) throw new RuntimeException('Arquivo ausente no staging: '.$path);
        $backup=adm_deploy_backup_one($runId,$path);
        $target=adm_deploy_safe_abs($path);
        $dir=dirname($target); if(!is_dir($dir) && !@mkdir($dir,0755,true)) throw new RuntimeException('Não foi possível criar diretório de '.$path.'.');
        $tmp=$target.'.cotativa-deploy-'.bin2hex(random_bytes(4));
        if(!@copy($src,$tmp)) throw new RuntimeException('Falha ao preparar escrita de '.$path.'.');
        @chmod($tmp,0644);
        if(!@rename($tmp,$target)){@unlink($tmp);throw new RuntimeException('Falha ao aplicar '.$path.'.');}
        @chmod($target,0644);
        $after=hash_file('sha256',$target);
        $expected=hash_file('sha256',$src);
        if(!hash_equals($expected,$after)) throw new RuntimeException('Validação pós-escrita falhou em '.$path.'.');
        adm_db()->prepare("INSERT INTO deploy_files(run_id,path,before_sha256,after_sha256,status,created_at) VALUES(?,?,?,?,?,NOW())")
            ->execute([$runId,$path,$backup['sha256'],$after,'applied']);
        $count++;
    }
    return $count;
}

function adm_deploy_rollback_run(int $sourceRunId,?int $rollbackRunId=null): array
{
    $st=adm_db()->prepare("SELECT * FROM deploy_backups WHERE run_id=? ORDER BY id DESC");$st->execute([$sourceRunId]);
    $rows=$st->fetchAll(); if(!$rows) throw new RuntimeException('Este deploy não possui snapshot para rollback.');
    $restored=0;
    foreach($rows as $b){
        $path=(string)$b['path'];
        $target=adm_deploy_safe_abs($path);
        if((int)$b['existed_before']===1){
            $backup=COTATIVA_ROOT.'/'.(string)$b['backup_path'];
            if(!is_file($backup)) throw new RuntimeException('Backup ausente para '.$path.'.');
            $dir=dirname($target);if(!is_dir($dir))@mkdir($dir,0755,true);
            $tmp=$target.'.cotativa-rollback-'.bin2hex(random_bytes(4));
            if(!@copy($backup,$tmp)) throw new RuntimeException('Falha ao preparar restauracao de '.$path.'.');
            @chmod($tmp,0644);
            if(!@rename($tmp,$target)) throw new RuntimeException('Falha ao restaurar '.$path.'.');
            @chmod($target,0644);
        }else{
            if(is_file($target) && !@unlink($target)) throw new RuntimeException('Falha ao remover arquivo novo '.$path.'.');
        }
        $restored++;
    }
    adm_db()->prepare("UPDATE deploy_runs SET rolled_back_at=NOW() WHERE id=?")->execute([$sourceRunId]);
    adm_deploy_event($rollbackRunId,'ROLLBACK','warning','Snapshot anterior restaurado',['source_run'=>$sourceRunId,'files'=>$restored]);
    return ['files'=>$restored];
}

function adm_deploy_public_healthcheck(): array
{
    $checks=[
        'db'=>false,'root'=>is_dir(COTATIVA_ROOT),
        'admin_index'=>is_file(COTATIVA_ROOT.'/admin/index.php'),
        'public_index'=>is_file(COTATIVA_ROOT.'/index.php'),
        'public_http'=>null,'http_code'=>null,
        'storage_deploy_writable'=>is_dir(COTATIVA_ROOT.'/storage/deploy')
            &&is_writable(COTATIVA_ROOT.'/storage/deploy'),
        // These additional probes are read-only, never trigger workers, SMTP,
        // Meta, Google Ads, purchases or background scheduling.
        'schema_version'=>'','installed_version'=>'',
        'worker_central_last_success'=>'',
        'critical_modules'=>[],
        'functional_homologation'=>'pending_real_service_checks',
    ];
    try{$checks['db']=(bool)adm_db()->query('SELECT 1')->fetchColumn();}catch(Throwable){}
    try{
        $st=adm_db()->prepare("SELECT setting_value FROM settings WHERE setting_key='cotativa_schema_version' LIMIT 1");
        $st->execute();
        $checks['schema_version']=(string)($st->fetchColumn()?:'');
    }catch(Throwable){}
    $checks['worker_central_last_success']=(string)adm_setting('worker_lane_central_last_success_at','');
    $coreFile=COTATIVA_ROOT.'/admin/app/core.php';
    if(is_file($coreFile)){
        $coreSource=(string)file_get_contents($coreFile,false,null,0,1800);
        if(preg_match("/COTATIVA_ADMIN_VERSION\\s*=\\s*'([0-9.]+)'/",$coreSource,$versionMatch)){
            $checks['installed_version']=$versionMatch[1];
        }
    }
    foreach([
        'admin/app/deploy_center.php','admin/app/finance_mailer.php',
        'admin/app/prospector_recipient_policy.php',
        'admin/app/site_intelligence.php','cron/worker.php',
    ] as $name){
        $checks['critical_modules'][$name]=is_file(COTATIVA_ROOT.'/'.$name);
    }
    $site=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/').'/';
    if(function_exists('curl_init')){
        $ch=curl_init($site);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,CURLOPT_USERAGENT=>'Cotativa-Healthcheck/'.COTATIVA_ADMIN_VERSION]);
        curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        $checks['http_code']=$code;$checks['public_http']=$code>=200&&$code<400;
    }
    // The external HTTP probe is advisory: some shared hosts/WAFs block loopback requests.
    // Production integrity is determined locally by DB access, root and Admin entrypoint;
    // every deployed file has already been hash-verified after its atomic write.
    $checks['module_files_present']=!in_array(false,array_values($checks['critical_modules']),true);
    // Never claim real SMTP/cron/workflow or route acceptance from file checks.
    // Treat unavailable external HTTP probes as advisory (shared host WAF).
    $checks['ok']=$checks['db']&&$checks['root']&&$checks['admin_index']
        &&$checks['public_index']&&$checks['module_files_present'];
    return $checks;
}

function adm_deploy_execute(?array $manifest=null,bool $forceFull=false,?int $validatedRunId=null): array
{
    adm_deploy_rate_limit('deploy',10);
    $manifest=$manifest??adm_deploy_remote_manifest(true);
    $compare=version_compare((string)$manifest['version'],COTATIVA_ADMIN_VERSION);
    if($compare<0 || ($compare===0 && !$forceFull))
        throw new RuntimeException('Não há release mais nova para implantar. Use reinstalação completa apenas para a versão atual.');
    adm_deploy_require_public_upgrade_ready(adm_deploy_config());
    $runId=adm_deploy_create_run('deploy',$manifest);
    adm_deploy_event($runId,'DEPLOY','info','Implantação iniciada',[
        'from'=>COTATIVA_ADMIN_VERSION,'to'=>$manifest['version'],'force_full'=>$forceFull]);
    try{
        $staged=adm_deploy_stage_manifest($manifest,$runId,$forceFull,$validatedRunId);
        $count=adm_deploy_apply_staged($runId,$staged['files'],$staged['dir']);
        $health=adm_deploy_public_healthcheck();
        if(!$health['ok']) throw new RuntimeException('Healthcheck local falhou após a implantação.');
        $stats=[
            'total'=>$staged['total'],'downloaded'=>$staged['downloaded'],
            'unchanged'=>$staged['unchanged'],'reused'=>$staged['reused'],
            'applied'=>$count,'force_full'=>$forceFull];
        $health['deploy_stats']=$stats;
        $msg=$stats['total'].' conferidos · '.$stats['downloaded'].' baixados · '
            .$stats['reused'].' reutilizados do staging · '.$count.' atualizados · '
            .$stats['unchanged'].' idênticos ignorados.';
        adm_deploy_finish_run($runId,'done',$msg,$health);
        adm_deploy_event($runId,'HEALTHCHECK','success','Deploy aplicado e healthcheck aprovado',$health);
        adm_set_setting('deploy_last_success_at',adm_now());
        adm_set_setting('deploy_last_success_version',(string)$manifest['version']);
        return ['run_id'=>$runId,'version'=>$manifest['version'],'files'=>$count,
            'total'=>$stats['total'],'downloaded'=>$stats['downloaded'],
            'reused'=>$stats['reused'],'unchanged'=>$stats['unchanged'],
            'force_full'=>$forceFull,'health'=>$health];
    }catch(Throwable $e){
        $rollback=['files'=>0];
        try{
            $st=adm_db()->prepare('SELECT COUNT(*) FROM deploy_backups WHERE run_id=?');
            $st->execute([$runId]);
            if((int)$st->fetchColumn()>0)$rollback=adm_deploy_rollback_run($runId,$runId);
        }catch(Throwable $rb){
            adm_deploy_event($runId,'ROLLBACK','error',
                'Rollback automático falhou',['error'=>$rb->getMessage()]);
        }
        adm_deploy_finish_run($runId,'failed',$e->getMessage(),['auto_rollback'=>$rollback]);
        adm_deploy_event($runId,'DEPLOY','error','Implantação falhou; rollback automático acionado',['error'=>$e->getMessage(),'rollback'=>$rollback]);
        throw $e;
    }
}

function adm_deploy_manual_rollback(int $sourceRunId): array
{
    adm_deploy_rate_limit('rollback',10);
    $st=adm_db()->prepare("SELECT * FROM deploy_runs WHERE id=? AND action='deploy' LIMIT 1");$st->execute([$sourceRunId]);$src=$st->fetch();
    if(!$src) throw new RuntimeException('Deploy de origem não encontrado.');
    $runId=adm_deploy_create_run('rollback',['version'=>(string)$src['previous_version'],'source_ref'=>(string)$src['source_ref']]);
    try{
        $r=adm_deploy_rollback_run($sourceRunId,$runId);
        $health=adm_deploy_public_healthcheck();
        adm_deploy_finish_run($runId,$health['ok']?'done':'warning',$r['files'].' arquivo(s) restaurados.',$health);
        adm_audit('deploy_rollback','deploy_run',(string)$sourceRunId,['rollback_run'=>$runId,'files'=>$r['files']]);
        return ['run_id'=>$runId,'files'=>$r['files'],'health'=>$health];
    }catch(Throwable $e){
        adm_deploy_finish_run($runId,'failed',$e->getMessage());
        throw $e;
    }
}

function adm_deploy_status(): array
{
    $cfg=adm_deploy_config();
    $runs=[];
    try{$runs=adm_db()->query("SELECT id,action,status,previous_version,target_version,source_ref,message,started_at,finished_at,rolled_back_at FROM deploy_runs ORDER BY id DESC LIMIT 12")->fetchAll();}catch(Throwable){}
    $latestDeploy=null;
    foreach($runs as $r) if((string)$r['action']==='deploy' && (string)$r['status']==='done' && empty($r['rolled_back_at'])){$latestDeploy=$r;break;}
    return [
        'config'=>$cfg,
        'remote_version'=>(string)adm_setting('deploy_last_checked_version',''),
        'remote_ref'=>(string)adm_setting('deploy_last_checked_ref',''),
        'checked_at'=>(string)adm_setting('deploy_last_checked_at',''),
        'last_success'=>(string)adm_setting('deploy_last_success_at',''),
        'runs'=>$runs,
        'latest_deploy'=>$latestDeploy,
    ];
}

function adm_view_deploy_center(): void
{
    $s=adm_deploy_status();$cfg=$s['config'];$remote=$s['remote_version'];
    $newer=$remote!=='' && version_compare($remote,COTATIVA_ADMIN_VERSION,'>');
    $buttonLabel=$newer?'ATUALIZAR PARA V'.$remote:'VERIFICAR E ATUALIZAR';
    ?>
    <section class="deploy-hero deploy-hero-v2">
      <div>
        <span class="eyebrow">COTATIVA REMOTE · ONE-CLICK MATRIX</span>
        <h2>Um clique. Deploy incremental inteligente.</h2>
        <p>Compara o conteúdo com a release imutável, baixa apenas arquivos diferentes, reutiliza o staging validado e aplica somente alterações. Backup, healthcheck e rollback permanecem ativos.</p>
      </div>
      <div class="deploy-state">
        <span>Produção</span><strong>v<?=adm_e(COTATIVA_ADMIN_VERSION)?></strong>
        <small><?=adm_e($remote!==''?'GitHub conhecido: v'.$remote:'GitHub será verificado no clique')?></small>
      </div>
    </section>

    <div class="deploy-kpis">
      <article><span>Bridge</span><strong><?=$cfg['enabled']?'ATIVO':'OFF'?></strong><small><?=$cfg['enabled']?'origem GitHub configurada':'configure o GitHub em Diagnóstico avançado'?></small></article>
      <article class="<?=$newer?'warn':'good'?>"><span>Release conhecida</span><strong><?=adm_e($remote!==''?'v'.$remote:'—')?></strong><small><?=$newer?'atualização disponível':'o botão verifica novamente antes de agir'?></small></article>
      <article><span>Última verificação</span><strong><?=adm_e($s['checked_at']!==''?date('d/m H:i',strtotime($s['checked_at'])):'—')?></strong><small>manifesto remoto</small></article>
      <article><span>Último deploy</span><strong><?=adm_e($s['last_success']!==''?date('d/m H:i',strtotime($s['last_success'])):'—')?></strong><small>implantação concluída</small></article>
    </div>

    <section class="panel deploy-host-audit-panel" data-deploy-host-audit-panel>
      <div class="panel-head">
        <div><span class="eyebrow">ETAPA 16 · HOMOLOGAÇÃO</span><h2>Diagnóstico da HostGator</h2></div>
        <span class="soft-tag">Somente leitura</span>
      </div>
      <p class="muted">Confira PHP web, extensões, banco e presença do controlador de rotas antes de mudar a origem do GitHub. Não executa deploy, não altera SMTP e não mostra código-fonte ou senhas.</p>
      <div class="deploy-host-audit-actions">
        <button type="button" class="btn ghost" data-deploy-host-audit>Verificar esta instalação</button>
        <small>O diagnóstico não substitui a homologação com backup e rollback.</small>
      </div>
      <div class="deploy-host-audit-result" data-deploy-host-audit-result hidden role="status" aria-live="polite">
        <strong data-deploy-host-audit-head>Diagnóstico local</strong>
        <p data-deploy-host-audit-description></p>
        <pre data-deploy-host-audit-json></pre>
        <button type="button" class="btn ghost" data-deploy-host-audit-copy disabled>Copiar relatório seguro</button>
      </div>
    </section>

    <section id="deploy-quick" class="matrix-deploy-panel <?=$cfg['enabled']?'is-ready':'is-disabled'?>"
      data-deploy-one-click
      data-deploy-endpoint="/admin/api/deploy.php"
      data-deploy-csrf="<?=adm_e(adm_csrf())?>"
      data-production-version="<?=adm_e(COTATIVA_ADMIN_VERSION)?>">
      <div class="matrix-rain-layer" aria-hidden="true">
        <?php for($i=0;$i<16;$i++):?><span data-matrix-rain-col></span><?php endfor;?>
      </div>
      <div class="matrix-scan" aria-hidden="true"></div>

      <div class="matrix-deploy-copy">
        <span class="matrix-deploy-kicker"><i></i> SECURE UPDATE CHANNEL</span>
        <h2 data-deploy-title><?=$newer?'v'.adm_e($remote).' pronta para entrar em produção':'Cotativa Remote pronto'?></h2>
        <p data-deploy-detail><?=$cfg['enabled']?'O sistema fará todo o processo sozinho e abortará com segurança se qualquer etapa falhar.':'Ative o Deploy Bridge em Diagnóstico avançado para liberar o One-Click.'?></p>

        <div class="matrix-deploy-flow" aria-label="Etapas do deploy">
          <span data-deploy-stage="check"><b>01</b>GitHub</span>
          <span data-deploy-stage="validate"><b>02</b>Validar</span>
          <span data-deploy-stage="deploy"><b>03</b>Deploy</span>
          <span data-deploy-stage="done"><b>04</b>Healthcheck</span>
        </div>

        <div class="matrix-deploy-progress" aria-hidden="true"><i data-deploy-progress></i></div>
      </div>

      <div class="matrix-deploy-action">
        <button type="button" class="matrix-deploy-button" data-deploy-trigger <?=$cfg['enabled']?'':'disabled'?>>
          <span class="matrix-btn-noise" aria-hidden="true">01010100110101100101011010010110</span>
          <span class="matrix-btn-label" data-deploy-button-label><?=adm_e($buttonLabel)?></span>
          <small>ONE-CLICK DEPLOY</small>
        </button>
        <span class="matrix-deploy-status" data-deploy-status><?=$cfg['enabled']?'PRONTO · BACKUP + ROLLBACK ATIVOS':'BRIDGE OFF'?></span>
      </div>
    </section>

    <details class="deploy-advanced">
      <summary><span>Diagnóstico avançado</span><small>Conexão, pré-flight manual e controles técnicos</small></summary>
      <div class="deploy-grid deploy-advanced-grid">
        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">Conexão segura</span><h2>Origem GitHub</h2></div><span class="pill <?=$cfg['enabled']?'on':'off'?>"><?=$cfg['enabled']?'Ativo':'Pendente'?></span></div>
          <p class="muted">Para <strong>Cotativa/cotativa-platform</strong> (origem pública), a leitura de releases não envia token. Para repositórios privados, mantenha um token fine-grained com <strong>Contents: Read-only</strong>, armazenado criptografado. A origem continua a mesma até você alterar e salvar esta configuração; a migração pública ainda depende de manifesto validado e homologação.</p>
          <form method="post" class="form-grid">
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="save_deploy_github">
            <label><span>Repositório</span><input name="deploy_repo" value="<?=adm_e($cfg['repo'])?>" required></label>
            <label><span>Branch do manifesto</span><input name="deploy_branch" value="<?=adm_e($cfg['branch'])?>" required></label>
            <label class="span-2"><span>Token GitHub <?=($cfg['token']!==''?'(já salvo — deixe vazio para manter)':'')?></span><input type="password" name="deploy_token" autocomplete="new-password" placeholder="<?=$cfg['token']!==''?'••••••••••••':'github_pat_…'?>"></label>
            <label class="toggle"><input type="checkbox" name="deploy_enabled" value="1" <?=$cfg['enabled']?'checked':''?>><span>Habilitar Deploy Bridge</span></label>
            <div class="form-actions span-2"><button class="btn primary">Salvar conexão</button></div>
          </form>
        </section>

        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">Modo técnico</span><h2>Pré-flight manual</h2></div></div>
          <p class="muted">Estes controles ficam como diagnóstico e contingência. No fluxo normal, use apenas o botão Matrix acima, que identifica arquivos iguais e evita downloads e regravações desnecessárias.</p>
          <div class="deploy-actions">
            <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="deploy_check_remote"><button class="btn ghost" <?=$cfg['enabled']?'':'disabled'?>>Verificar GitHub</button></form>
            <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="deploy_validate_remote"><button class="btn ghost" <?=$cfg['enabled']?'':'disabled'?>>Validar release</button></form>
          </div>
          <?php if($newer):?>
            <div class="deploy-ready"><strong>v<?=adm_e($remote)?> pronta para implantação manual</strong><small>source <?=adm_e(substr($s['remote_ref'],0,12))?></small></div>
            <form method="post" class="deploy-confirm">
              <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="deploy_install">
              <label><span>Modo técnico: digite <b>IMPLANTAR</b></span><input name="confirm" autocomplete="off"></label>
              <button class="btn primary">Criar backup e implantar</button>
            </form>
          <?php else:?><div class="empty-state"><strong>Nenhuma release nova confirmada.</strong><span>O One-Click verifica isso automaticamente.</span></div><?php endif;?>
        </section>
        <section class="panel">
          <div class="panel-head"><div><span class="eyebrow">CONTINGÊNCIA</span><h2>Reinstalação completa</h2></div></div>
          <p class="muted">Em caso de arquivos corrompidos ou necessidade de recuperação, este modo baixa novamente todos os arquivos da release oficial, mesmo os idênticos. Mantém o backup e permite rollback. Não é executado pelo One-Click normal.</p>
          <form method="post" class="deploy-confirm">
            <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
            <input type="hidden" name="action" value="deploy_reinstall">
            <label><span>Para reinstalar tudo, digite <b>REINSTALAR</b></span>
              <input name="confirm" autocomplete="off" placeholder="REINSTALAR" required>
            </label>
            <button class="btn ghost" <?=$cfg['enabled']?'':'disabled'?>>Reinstalar versão oficial completa</button>
          </form>
        </section>
      </div>
    </details>

    <section class="panel deploy-history-panel">
      <div class="panel-head"><div><span class="eyebrow">Histórico imutável</span><h2>Deploys, validações e rollback</h2></div><span class="soft-tag"><?=count($s['runs'])?> recentes</span></div>
      <div class="table-wrap"><table class="data-table"><thead><tr><th>ID</th><th>Ação</th><th>Versão</th><th>Status</th><th>Início</th><th>Mensagem</th><th></th></tr></thead><tbody>
      <?php foreach($s['runs'] as $r):?><tr>
        <td>#<?=(int)$r['id']?></td><td><?=adm_e(strtoupper((string)$r['action']))?></td>
        <td><?=adm_e((string)$r['previous_version'])?> → <?=adm_e((string)$r['target_version'])?></td>
        <td><span class="pill <?=in_array((string)$r['status'],['done','validated'],true)?'on':'off'?>"><?=adm_e((string)$r['status'])?></span></td>
        <td><?=adm_e((string)($r['started_at']??'—'))?></td><td><?=adm_e(mb_substr((string)($r['message']??''),0,120))?></td>
        <td><?php if((string)$r['action']==='deploy' && (string)$r['status']==='done' && empty($r['rolled_back_at'])):?><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="deploy_rollback"><input type="hidden" name="run_id" value="<?=(int)$r['id']?>"><input name="confirm" size="9" placeholder="REVERTER"><button class="row-action">Rollback</button></form><?php endif;?></td>
      </tr><?php endforeach;?>
      <?php if(!$s['runs']):?><tr><td colspan="7"><div class="empty-state">Nenhuma execução registrada.</div></td></tr><?php endif;?>
      </tbody></table></div>
    </section>

    <section class="panel deploy-safety">
      <div class="panel-head"><div><span class="eyebrow">Travas One-Click</span><h2>Automático sem perder controle</h2></div></div>
      <div class="deploy-safety-grid">
        <div><strong>Credenciais bloqueadas</strong><small>config/, database.php, secrets.php e .env nunca entram no deploy.</small></div>
        <div><strong>Release imutável</strong><small>versão e source SHA precisam continuar iguais do check ao deploy.</small></div>
        <div><strong>Backup incremental</strong><small>somente arquivos efetivamente alterados são copiados antes da escrita.</small></div>
        <div><strong>Rollback automático</strong><small>falha após escrita aciona restauração antes de encerrar o fluxo.</small></div>
      </div>
    </section>
    <?php
}
