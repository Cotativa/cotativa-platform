<?php

declare(strict_types=1);

// Pure report tests: no SMTP, Gemini, GitHub, requests or DB connection.
require dirname(__DIR__).'/admin/app/site_intelligence_export.php';

function check(bool $condition,string $message): void
{
    if(!$condition)throw new RuntimeException($message);
}

$test=[
    'secret'=>'abcdef',
    'api_key'=>'sk-sensitive',
    'access_token'=>'some-token',
    'nested'=>[
        'Authorization'=>'Bearer abc.def',
        'header'=>'normal',
        'url'=>'https://my-user:my-password@example.org/api?token=abc&section=diagnostics',
        'raw_html'=>'<script>private token</script>',
    ],
];
$out=adm_si_export_scrub($test);
check($out['secret']==='[REDACTED]','Secret key must be redacted.');
check($out['api_key']==='[REDACTED]','API key must be redacted.');
check($out['access_token']==='[REDACTED]','Bearer tokens must be redacted.');
check($out['nested']['Authorization']==='[REDACTED]','Auth header must be redacted.');
check($out['nested']['raw_html']==='[OMITTED_RAW_PAGE_CONTENT]','Raw HTML must be excluded.');
check(!str_contains($out['nested']['url'],'my-password'),'URL basic auth must be scrubbed.');
check(!str_contains($out['nested']['url'],'token=abc'),'URL token must be scrubbed.');
check(str_contains($out['nested']['url'],'section=diagnostics'),'Normal technical URL query may survive.');

$data=[
    'metadata'=>['id'=>512,'scan_id'=>512,'host'=>'example.org','target_url'=>'https://example.org/',
        'provider'=>'cotativa_local','scope'=>'reduced_local_http_html'],
    'methodology'=>['scope_note'=>'Cobertura local reduzida.'],
    'scores'=>['overall'=>90,'seo'=>80,'performance'=>85,'security'=>72,
        'accessibility'=>88,'best_practices'=>90,'conversion'=>null,
        'critical'=>1,'warning'=>1,'info'=>0,'total_findings'=>2],
    'priority_groups'=>['now'=>['label'=>'Corrigir agora','count'=>1,'description'=>'Críticos','items'=>[
        ['code'=>'security','message'=>'Headers de segurança não identificados.','assessment'=>['impact'=>9,'effort'=>7,'confidence_label'=>'Baixa']]
    ]]],
    'briefing'=>['source'=>'rules_fallback','content'=>['headline'=>'Priorizar segurança']],
    'findings'=>[['code'=>'security','severity'=>'CRITICAL','message'=>'Headers ausentes na primeira resposta.',
        'assessment'=>['confidence_label'=>'Baixa'],'detail'=>[
            'source'=>'Cotativa Local','precision'=>'aggregate','rows'=>[],
            'note'=>'Validação por URL não comprovada.',
        ]]],
    'symptom_clusters'=>[['label'=>'Segurança','cause'=>'Servidor ou proxy','count'=>1,'max_impact'=>9,'url_count'=>0]],
    'recommended_actions'=>[['title'=>'Revisar headers','cluster_label'=>'Segurança',
        'action'=>'Inspecionar respostas','why'=>'Impacto alto','validation'=>'Recheck']],
    'corrections_for_domain'=>[],
    'comparison'=>['has_previous'=>false,'scope_note'=>'Primeira medição'],
    'crawled_pages'=>[['url'=>'https://example.org/','status_code'=>200]],
    'crawler_events'=>[],
];
$md=adm_si_export_markdown($data);
foreach(['# Relatório técnico completo','Cobertura local reduzida','Todos os achados e evidências',
    'Correções e histórico de verificação','Monitoramento','sem URL'] as $needle){
    check(str_contains($md,$needle),'Missing report section: '.$needle);
}
check(adm_si_export_filename(['id'=>512,'host'=>'evil/../example.org'])==='cotativa-site-intelligence-evil-..-example.org-scan-512','Safe filename must normalize path separators.');
$instructions=adm_si_export_codex_instructions($data);
check(str_contains($instructions,'não confiáveis'),'Codex must treat scanned content as untrusted data.');
check(str_contains($instructions,'modo Cotativa Local')||str_contains($instructions,'Cotativa Local'),'Codex instructions must discuss limited scope.');
echo "SITE_INTELLIGENCE_FULL_EXPORT_SMOKE_OK\n";
