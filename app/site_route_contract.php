<?php

declare(strict_types=1);

/**
 * Public, side-effect-free routing contract for the Cotativa website.
 *
 * This is NOT the root index.php and does not send mail, apply redirects,
 * connect to MySQL, mutate state or override any HostGator entrypoint.
 * It describes how the site's existing public templates can be selected.
 * Exact host rewrite and POST behavior still require comparison with the
 * original router before any production replacement.
 *
 * @return array{kind:string, template?:string, vars?:array<string,mixed>, path:string}
 */
function cot_site_resolve_route(
    string $requestUri,
    array $services,
    array $categories,
    array $segments,
    array $articles
): array {
    $rawPath=parse_url($requestUri,PHP_URL_PATH);
    if(!is_string($rawPath))return ['kind'=>'not-found','path'=>''];
    $path=rawurldecode($rawPath);
    if(strlen($path)>512 || str_contains($path,"\0")
        || preg_match('/[\\x00-\\x1F\\x7F]/',$path)
        || preg_match('#(?:^|/)\\.\\.?(?:/|$)#',$path)
        || str_contains($path,'\\')) {
        return ['kind'=>'not-found','path'=>''];
    }
    $path=trim(preg_replace('#/+#','/',$path) ?? $path,'/');
    if($path==='')return ['kind'=>'template','template'=>'home','vars'=>[],'path'=>''];
    // The front controller must not claim existing endpoints and protected
    // directories. Apache / HostGator owns these routes.
    $parts=explode('/',$path);
    $protected=['admin','api','assets','app','includes','templates',
        'config','storage','cron','webhooks','diagnostico-site',
        'pagamento.php','recibo.php','diagnostico-site.php',
        'site-intelligence-api.php','sitemap.php'];
    if(in_array($parts[0],$protected,true) || str_contains($path,'.php')) {
        return ['kind'=>'reserved','path'=>$path];
    }

    $fixed=[
        'solucoes'=>'services-hub',
        'segmentos'=>'segments-hub',
        'conteudos'=>'content-hub',
        'cases'=>'cases',
        'sobre'=>'about',
        'contato'=>'contact',
    ];
    if(isset($fixed[$path]))return ['kind'=>'template','template'=>$fixed[$path],
        'vars'=>[],'path'=>$path];

    $legal=[
        'politica-de-privacidade'=>[
            'title'=>'Política de Privacidade',
            'description'=>'Conheça como a Cotativa trata dados pessoais.',
        ],
        'termos-de-uso'=>[
            'title'=>'Termos de Uso',
            'description'=>'Condições gerais de utilização do site Cotativa.',
        ],
    ];
    if(isset($legal[$path])) {
        // The legal text itself is NOT versioned here, so its published
        // sections must be supplied and validated by the host controller.
        return ['kind'=>'host-data-required','template'=>'legal','path'=>$path,
            'vars'=>[
                'legalSlug'=>$path,
                'legalTitle'=>$legal[$path]['title'],
                'legalDescription'=>$legal[$path]['description'],
            ]];
    }
    if(!str_contains($path,'/')) {
        if(isset($services[$path]) && is_array($services[$path])) {
            return ['kind'=>'template','template'=>'service','path'=>$path,
                'vars'=>['slug'=>$path,'service'=>$services[$path]]];
        }
        return ['kind'=>'not-found','path'=>$path];
    }
    if(count($parts)===2 && $parts[0]==='segmentos') {
        foreach($categories as $category) {
            if(is_array($category) && ($category['slug']??null)===$parts[1]) {
                return ['kind'=>'template','template'=>'category','path'=>$path,
                    'vars'=>['category'=>$category]];
            }
        }
        foreach($segments as $segment) {
            if(is_array($segment) && ($segment['slug']??null)===$parts[1]) {
                return ['kind'=>'template','template'=>'segment','path'=>$path,
                    'vars'=>['segment'=>$segment]];
            }
        }
    }
    if(count($parts)===2 && $parts[0]==='conteudos'
        && isset($articles[$parts[1]]) && is_array($articles[$parts[1]])) {
        return ['kind'=>'template','template'=>'article','path'=>$path,
            'vars'=>['slug'=>$parts[1],'article'=>$articles[$parts[1]]]];
    }
    return ['kind'=>'not-found','path'=>$path];
}
