<?php
declare(strict_types=1);
/** Synthetic website routes: no DB, SMTP, HostGator, admin session or network. */
require dirname(__DIR__).'/app/site_route_contract.php';

function route_assert(bool $condition,string $label):void{
    if(!$condition)throw new RuntimeException('PUBLIC_ROUTE_CONTRACT: '.$label);
}
$services=['google-ads'=>['name'=>'Google Ads','title'=>'Gestão de Google Ads']];
$categories=[['slug'=>'juridico','name'=>'Jurídico']];
$segments=[['slug'=>'advogados-licitacoes','category_slug'=>'juridico','name'=>'Licitações']];
$articles=['guia-seo'=>['title'=>'Guia SEO','description'=>'Artigo de teste','date'=>'2026-01-01']];
$resolve=static fn(string $uri):array=>cot_site_resolve_route(
    $uri,$services,$categories,$segments,$articles);
$matches=[
    '/'=>'home','/solucoes/'=>'services-hub',
    '/segmentos/'=>'segments-hub','/conteudos/'=>'content-hub',
    '/contato/?ref=ads'=>'contact','/sobre/'=>'about',
    '/cases/'=>'cases','/google-ads/'=>'service',
    '/segmentos/juridico/'=>'category',
    '/segmentos/advogados-licitacoes/'=>'segment',
    '/conteudos/guia-seo/'=>'article',
];
foreach($matches as $uri=>$template){
    $actual=$resolve($uri);
    route_assert($actual['kind']==='template' && $actual['template']===$template,
        $uri.' resolved incorrectly');
}
route_assert($resolve('/segmentos/juridico/') ['vars']['category']['name']==='Jurídico',
    'Category resolved with wrong data');
route_assert($resolve('/google-ads/') ['vars']['service']['name']==='Google Ads',
    'Service resolved with wrong data');
route_assert($resolve('/conteudos/guia-seo/') ['vars']['slug']==='guia-seo',
    'Article slug missing');
foreach(['/admin/','/admin/index.php','/assets/img/logo.png',
          '/config/database.php','/cron/worker.php','/webhooks/test',
          '/recibo.php','/pagamento.php','/site-intelligence-api.php',
          '/diagnostico-site/','/sitemap.php'] as $reserved){
    route_assert($resolve($reserved)['kind']==='reserved',
        'Must not take over existing endpoint: '.$reserved);
}
foreach(['/xxx','/conteudos/missing','/segmentos/missing','/wrong/juridico',
          '/segmentos/juridico/other','/%2e%2e/config/app.php',
          '/solucoes/%2e%2e/admin','/contato%00/inject',
          '/google-ads/extra','/another.php','/contato/%2E%2E/'] as $invalid){
    route_assert($resolve($invalid)['kind']!=='template',
        'Unsafe or nonexistent path treated as a template: '.$invalid);
}
$legal=$resolve('/politica-de-privacidade/');
route_assert($legal['kind']==='host-data-required' && $legal['template']==='legal',
    'Legal pages require original published legal text; no fabricated content');
$legal=$resolve('/termos-de-uso/');
route_assert($legal['kind']==='host-data-required',
    'Terms must require original published legal sections');
$source=(string)file_get_contents(dirname(__DIR__).'/app/site_route_contract.php');
route_assert(!str_contains($source,'send_contact_email(')
    && !str_contains($source,'runtime_db(')
    && !str_contains($source,'mail(')
    && !str_contains($source,'file_put_contents('),
    'Pure route resolver may not send or mutate');
route_assert(is_file(dirname(__DIR__).'/index.php'),
    'The reviewed HostGator root controller must be versioned and regression tested');
echo "PUBLIC_ROUTE_CONTRACT_SMOKE_OK routes=".count($matches)." reserved=11\n";
