<?php

declare(strict_types=1);

// Private, read-only export of Site Intelligence evidence for Codex review.
require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
adm_require_auth();

require dirname(__DIR__).'/app/migrations.php';
adm_run_migrations();
require dirname(__DIR__).'/app/deploy_center.php';
require dirname(__DIR__).'/app/site_intelligence.php';
require dirname(__DIR__).'/app/site_intelligence_export.php';

header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow, noarchive');

try{
    if((string)($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
        http_response_code(405);header('Allow: POST');throw new RuntimeException('Método não permitido.');
    }
    $csrf=(string)($_POST['csrf']??'');
    if($csrf===''||empty($_SESSION['admin_csrf'])||
        !hash_equals((string)$_SESSION['admin_csrf'],$csrf)){
        http_response_code(419);
        throw new RuntimeException('Sessão expirada. Recarregue o Site Intelligence e tente novamente.');
    }
    $scanId=(int)($_POST['scan_id']??0);
    if($scanId<=0)throw new RuntimeException('Diagnóstico inválido.');

    // Assemble from persistent evidence only; no Gemini, SiteOne, Cloudflare,
    // GitHub Actions or live website calls are triggered by the export.
    $data=adm_si_export_project($scanId);
    $base=adm_si_export_filename((array)$data['metadata']);
    $markdown=adm_si_export_markdown($data);
    $instructions=adm_si_export_codex_instructions($data);
    $json=json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|
        JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);

    $archive=null;
    if(class_exists('ZipArchive')){
        $path=tempnam(sys_get_temp_dir(),'cot-si-');
        if($path!==false){
            $zip=new ZipArchive();
            if($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)===true){
                $zip->addFromString('RELATORIO_COMPLETO.md',$markdown);
                $zip->addFromString('EVIDENCIAS.json',$json."\n");
                $zip->addFromString('INSTRUCOES_PARA_CODEX.md',$instructions);
                $zip->addFromString('LEIA-ME.txt',"Cotativa Site Intelligence — Scan #".$scanId."\n".
                    "1. Leia RELATORIO_COMPLETO.md para a leitura organizada.\n".
                    "2. Use EVIDENCIAS.json para URLs, fontes, achados e dados estruturados.\n".
                    "3. Entregue INSTRUCOES_PARA_CODEX.md ao Codex junto com o pacote.\n".
                    "4. Este material pode conter URLs e evidências do site analisado; compartilhe somente com destinatários autorizados.\n".
                    "5. Nenhuma alteração foi feita no site por esta exportação.\n");
                if($zip->close() && is_file($path) && filesize($path)>0)$archive=$path;
            }
            if($archive===null)@unlink($path);
        }
    }

    // If ZipArchive is unavailable on shared hosting, always provide an
    // immediately useful Markdown report instead of breaking the download.
    if($archive===null){
        // Keep all structured evidence available even without the zip extension.
        $fallback=$markdown."\n\n## ANEXO — Evidências estruturadas (JSON)\n\n".
            "```json\n".$json."\n```\n\n".$instructions;
        header('Content-Type: text/markdown; charset=utf-8');
        header('Content-Disposition: attachment; filename="'.$base.'.md"');
        header('Content-Length: '.strlen($fallback));
        echo $fallback;
        exit;
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="'.$base.'.zip"');
    header('Content-Length: '.(int)filesize($archive));
    readfile($archive);
    @unlink($archive);
    exit;
}catch(Throwable $e){
    // Do not leave a sensitive temporary archive on the hosting filesystem.
    if(isset($path) && is_string($path) && is_file($path))@unlink($path);
    adm_log('SITE_INTELLIGENCE_EXPORT_ERROR',[
        'scan_id'=>(int)($_POST['scan_id']??0),
        'error'=>mb_substr($e->getMessage(),0,450),
    ]);
    if(http_response_code()<400)http_response_code(422);
    header('Content-Type: text/plain; charset=utf-8');
    $safe=in_array($e->getMessage(),[
        'Diagnóstico não encontrado.',
        'O download completo ficará disponível após a conclusão do diagnóstico.',
        'Sessão expirada. Recarregue o Site Intelligence e tente novamente.',
        'Diagnóstico inválido.',
        'Método não permitido.',
    ],true);
    echo $safe?$e->getMessage():'Não foi possível gerar o relatório agora. Consulte o log do Site Intelligence.';
    exit;
}
