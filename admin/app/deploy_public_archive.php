<?php

declare(strict_types=1);

/**
 * Read-only, commit-pinned ZIP transport for the explicitly configured
 * Cotativa public repository. Never extracts ZIP entries to the filesystem.
 * Only manifest-allowlisted files may be copied into the existing staging
 * flow, which retains its lint, backup, atomic write and rollback checks.
 */
function adm_deploy_public_archive_mode(array $cfg): bool
{
    return strcasecmp(trim((string)($cfg['repo']??'')), 'Cotativa/cotativa-platform') === 0;
}

function adm_deploy_public_archive_root(ZipArchive $archive, string $sourceSha): string
{
    if(!preg_match('/^[a-f0-9]{40}$/D', strtolower($sourceSha))){
        throw new RuntimeException('Commit da release pública inválido.');
    }
    $first=$archive->numFiles>0?$archive->getNameIndex(0):false;
    if(!is_string($first)
        || !preg_match('#^(cotativa-platform-([0-9a-f]{7,40})/)(?:$|.*)#iD',$first,$m)
        || !str_starts_with(strtolower($sourceSha),strtolower($m[2]))){
        throw new RuntimeException('Pacote ZIP não pertence ao commit público esperado.');
    }
    return $m[1];
}

/**
 * Download at most 64 MiB to a disposable file under the protected staging.
 * codeload serves a single immutable commit archive (not a mutable branch).
 * Failure is closed, never falling back to hundreds of unauthenticated calls.
 *
 * @return array{zip: ZipArchive, file: string, prefix: string}
 */
function adm_deploy_public_archive_open(string $sourceSha,string $stage): array
{
    $sha=strtolower(trim($sourceSha));
    if(!preg_match('/^[a-f0-9]{40}$/D',$sha)){
        throw new RuntimeException('source_ref inválida para ZIP público.');
    }
    if(!class_exists(ZipArchive::class)){
        throw new RuntimeException('Extensão PHP zip é necessária para o pacote público; deploy bloqueado.');
    }
    if(!function_exists('curl_init')){
        throw new RuntimeException('Extensão PHP curl é necessária para o pacote público; deploy bloqueado.');
    }
    if(!is_dir($stage) || is_link($stage)){
        throw new RuntimeException('Diretório de staging inválido.');
    }
    $file=tempnam($stage,'cotativa-source-');
    if($file===false)throw new RuntimeException('Não foi possível criar arquivo temporário de deploy.');
    $stream=@fopen($file,'wb');
    if($stream===false){@unlink($file);throw new RuntimeException('Falha ao abrir ZIP temporário.');}
    $maxBytes=64*1024*1024;
    $ch=null;
    try{
        $url='https://codeload.github.com/Cotativa/cotativa-platform/zip/'.$sha;
        $ch=curl_init($url);
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>false,
            CURLOPT_FILE=>$stream,
            CURLOPT_FOLLOWLOCATION=>true,
            CURLOPT_MAXREDIRS=>2,
            CURLOPT_CONNECTTIMEOUT=>15,
            CURLOPT_TIMEOUT=>150,
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_USERAGENT=>'Cotativa-Deploy/'.(defined('COTATIVA_ADMIN_VERSION')?COTATIVA_ADMIN_VERSION:'QA'),
            CURLOPT_NOPROGRESS=>false,
            CURLOPT_XFERINFOFUNCTION=>static function($handle,$total,$current,$uploadedTotal,$uploaded)use($maxBytes):int{
                return $current>$maxBytes?1:0;
            },
        ]);
        $ok=curl_exec($ch);
        $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
        if($ok!==true || $http!==200){
            throw new RuntimeException('Falha ao obter ZIP público imutável (HTTP '.$http.').');
        }
    }catch(Throwable $e){
        throw $e;
    }finally{
        if($ch!==null)curl_close($ch);
        fclose($stream);
        if(!isset($ok) || $ok!==true || !isset($http) || $http!==200)@unlink($file);
    }
    if(!is_file($file) || filesize($file)===0 || filesize($file)>$maxBytes){
        @unlink($file);
        throw new RuntimeException('ZIP público vazio ou acima do limite de 64 MiB.');
    }
    $zip=new ZipArchive();
    if($zip->open($file)!==true){
        @unlink($file);
        throw new RuntimeException('ZIP público inválido.');
    }
    try{
        $prefix=adm_deploy_public_archive_root($zip,$sha);
        return ['zip'=>$zip,'file'=>$file,'prefix'=>$prefix];
    }catch(Throwable $e){
        $zip->close();@unlink($file);throw $e;
    }
}

/**
 * Fetch only a file named in a validated manifest. No extractTo(), no symlinks
 * written from the ZIP, and no unverified bytes enter production staging.
 */
function adm_deploy_public_archive_file(array $archive,string $path,string $expectedGit,string $expected256=''): string
{
    if(!adm_deploy_path_allowed($path)){
        throw new RuntimeException('Arquivo ZIP fora da lista segura: '.$path);
    }
    $git=strtolower(trim($expectedGit));
    $sha256=strtolower(trim($expected256));
    if(!preg_match('/^[a-f0-9]{40}$/D',$git)){
        throw new RuntimeException('Hash Git obrigatório para pacote público: '.$path);
    }
    if($sha256!=='' && !preg_match('/^[a-f0-9]{64}$/D',$sha256)){
        throw new RuntimeException('SHA-256 de manifesto inválido: '.$path);
    }
    if(!($archive['zip']??null) instanceof ZipArchive || !is_string($archive['prefix']??null)){
        throw new RuntimeException('Pacote público não foi aberto corretamente.');
    }
    $entry=$archive['prefix'].$path;
    $stat=$archive['zip']->statName($entry);
    if(!is_array($stat) || !isset($stat['size']) || $stat['size']>24*1024*1024 || $stat['size']<0){
        throw new RuntimeException('Arquivo ausente ou acima do limite no ZIP: '.$path);
    }
    $bytes=$archive['zip']->getFromName($entry);
    if(!is_string($bytes) || strlen($bytes)!==(int)$stat['size']){
        throw new RuntimeException('Falha de leitura do conteúdo ZIP: '.$path);
    }
    $blob=adm_deploy_git_blob_sha($bytes);
    if(!hash_equals($git,$blob)){
        throw new RuntimeException('Integridade do ZIP público divergente: '.$path);
    }
    if($sha256!==''&&!hash_equals($sha256,hash('sha256',$bytes))){
        throw new RuntimeException('SHA-256 do ZIP público divergente: '.$path);
    }
    return $bytes;
}

function adm_deploy_public_archive_close(?array $archive): void
{
    if($archive===null)return;
    if(($archive['zip']??null) instanceof ZipArchive)$archive['zip']->close();
    if(is_string($archive['file']??null))@unlink($archive['file']);
}
