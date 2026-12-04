<?php

declare(strict_types=1);

/**
 * Reproduces the original 23/11/2026 Master Aquecedor scan #512 regression.
 * No database, HTTP, third-party crawling, DNS or SMTP.
 */
require dirname(__DIR__).'/admin/app/site_intelligence.php';

function si512_check(bool $condition,string $reason): void
{
    if(!$condition)throw new RuntimeException($reason);
}

$root='https://masteraquecedor.com.br/';
$pathTitles=[
    '/'=>'Master Aquecedor | Aquecimento, Instalação e Assistência Técnica',
    '/produtos/'=>'Produtos | Master Aquecedor',
    '/produtos/categoria/acessorios/'=>'Acessórios para Sistemas de Aquecimento | Master Aquecedor',
    '/produtos/categoria/aquecedor-a-gas/'=>'Aquecedor a Gás para Água | Master Aquecedor',
    '/produtos/categoria/aquecimento-solar/'=>'Aquecimento Solar para Água | Master Aquecedor',
    '/produtos/categoria/boilers-e-reservatorios-termicos/'=>'Boilers e Reservatórios Térmicos para Aquecimento de Água',
    '/produtos/categoria/bombas-de-recirculacao/'=>'Bombas de Recirculação para Água Quente | Master Aquecedor',
    '/produtos/categoria/central-termica/'=>'Central Térmica para Água Quente | Master Aquecedor',
    '/produtos/categoria/coletor-solar-vacuo/'=>'Coletor Solar a Vácuo | Master Aquecedor',
    '/produtos/categoria/pressurizacao/'=>'Pressurização de Água | Master Aquecedor',
    '/servicos/'=>'Serviços | Master Aquecedor',
    '/marcas/'=>'Marcas de Aquecedores, Boilers e Pressurizadores | Master Aquecedor',
    '/projetos/'=>'Projetos realizados | Master Aquecedor',
    '/atendimento/'=>'Atendimento em São Paulo e Região | Master Aquecedor',
    '/orcamento/'=>'Solicitar orçamento | Master Aquecedor',
];
$seo=[];$results=[];
foreach($pathTitles as $path=>$title){
    $seo[]=['urlPathAndQuery'=>$path,'title'=>$title,
        'description'=>'Soluções em aquecimento de água, aquecedores a gás, boilers e sistemas solares com atendimento em São Paulo e Região.',
        'h1'=>'Master Aquecedor','robotsIndex'=>'1','deniedByRobotsTxt'=>'false'];
    $results[]=['url'=>rtrim($root,'/').$path,'status'=>200,'type'=>1,'elapsedTime'=>0.027,'size'=>9000,
        'extras'=>['CotCanonical'=>rtrim($root,'/').$path]];
}
$raw=[
    'qualityScores'=>['overall'=>['score'=>9],
        'categories'=>[
            ['code'=>'seo','score'=>9.8],['code'=>'performance','score'=>9.5],
            ['code'=>'security','score'=>6],['code'=>'accessibility','score'=>10],
            ['code'=>'best-practices','score'=>10],
        ]],
    'summary'=>['items'=>[
        ['aplCode'=>'seo-title-missing','status'=>'OK','text'=>'Titles presentes no escopo local.'],
        ['aplCode'=>'seo-title-length','status'=>'INFO','text'=>'2 página(s) com title fora da faixa de 10–60 caracteres.'],
        ['aplCode'=>'seo-meta-description-length','status'=>'INFO','text'=>'1 página(s) com meta description fora da faixa de 50–160 caracteres.'],
        ['aplCode'=>'external-urls','status'=>'INFO','text'=>'376 link(s) externos foram encontrados.'],
        ['aplCode'=>'security','status'=>'WARNING','text'=>'HTTPS está ativo, mas poucos headers de segurança foram identificados na resposta inicial.'],
    ]],
    'tables'=>['seo'=>['rows'=>$seo]],'results'=>$results,
];
$scan=['id'=>512,'host'=>'masteraquecedor.com.br','target_url'=>$root,
    'provider'=>'cotativa_local','status'=>'done','critical_count'=>1,
    'warning_count'=>1,'info_count'=>3,'overall_score'=>90,'seo_score'=>98,
    'security_score'=>60,'raw_json'=>json_encode($raw,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)];
$model=adm_site_intelligence_display_model($scan);
si512_check($model['critical']===0,'The crawler WARNING must never become a critical vulnerability.');
si512_check($model['warning']===1,'Only source WARNING must remain in results.');
si512_check($model['info']===3,'Three actual INFO items should remain.');
si512_check(count($model['findings'])===4,'The healthy title check must not appear as a problem.');
si512_check(!in_array('seo-title-missing',array_column($model['findings'],'code'),true),
    'Scan #512 false positive still present.');
si512_check(adm_site_intelligence_briefing_reinterpret($scan,$model),
    'Historical executive summary should be reinterpreted without rewriting raw scan.');

$findings=[];
foreach($model['findings'] as $finding){
    $finding['detail']=adm_site_intelligence_finding_detail($scan,$finding,$raw);
    $findings[]=$finding;
}
$security=array_values(array_filter($findings,fn(array $f):bool=>$f['code']==='security'))[0];
si512_check($security['severity']==='WARNING','Security verdict was inflated.');
si512_check($security['detail']['precision']==='aggregate','Legacy local scan has no per-header evidence.');
si512_check(str_contains($security['detail']['note'],'Recheck'),'Legacy security must request independent verification.');

$external=array_values(array_filter($findings,fn(array $f):bool=>$f['code']==='external-urls'))[0];
si512_check($external['severity']==='INFO','External reference must not be treated as broken links.');
si512_check($external['detail']['precision']==='aggregate',
    'Empty external-link table is not high-confidence exact evidence.');
si512_check(str_contains($external['message'],'ocorrência'),'External links need occurrence labeling.');

$groups=adm_site_intelligence_prioritize_findings($findings);
si512_check(empty($groups['now']['items']??[]),'An uncertain header finding cannot force Fix Now.');
si512_check(!empty($groups['next']['items']??[]),'Verification items must remain visible.');
$clusters=adm_site_intelligence_symptom_clusters($groups);
$actions=adm_site_intelligence_first_actions($clusters,5);
$nav=array_values(array_filter($actions,static fn(array $x):bool=>$x['cluster_key']==='navigation'));
si512_check($nav && str_contains($nav[0]['title'],'informativo'),
    'External-only navigation cluster should not recommend fixing nonexistent errors.');

// For new scans, exact home-response headers are available, but never assigned
// to every other page analyzed during the same run.
$raw['results'][0]['extras']['CotSecurityPresent']='x-content-type-options';
$raw['results'][0]['extras']['CotSecurityMissing']='content-security-policy, referrer-policy, x-frame-options';
$raw['results'][0]['extras']['CotSecurityChecked']='first_http_response_only';
$detail=adm_site_intelligence_finding_detail($scan,$security,$raw);
si512_check($detail['precision']==='exact'&&count($detail['rows'])===1,
    'New local scans should attach security evidence to one inspected URL.');
si512_check($detail['rows'][0]['url']===$root,'Security evidence must point to homepage only.');
si512_check(str_contains($detail['rows'][0]['evidence'],'content-security-policy'),
    'Home response missing-header name was lost.');

// Real no-HTTPS cases retain CRITICAL, unrelated to missing HTTPS-only headers.
$httpRisk=adm_site_intelligence_normalize_finding(
    ['aplCode'=>'security','status'=>'CRITICAL','text'=>'A página inicial foi observada sem HTTPS.'],$raw);
si512_check($httpRisk['severity']==='CRITICAL','Explicit HTTP-only response was downgraded.');
echo "SITE_INTELLIGENCE_EVIDENCE_512_SMOKE_OK\n";
