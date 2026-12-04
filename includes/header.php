<?php

declare(strict_types=1);

$page = $page ?? [];
$title = $page['title'] ?? 'Cotativa | Tecnologia para Negócios';
$description = $page['description'] ?? 'Sites, Google, SEO, anúncios e identidade digital para empresas que querem aparecer, conquistar clientes e crescer.';
$canonical = $page['canonical'] ?? url(current_path() ? current_path() . '/' : '');
$robots = $page['robots'] ?? 'index,follow,max-image-preview:large';
$ogImage = $page['og_image'] ?? asset('img/logo-cotativa.png');
$bodyClass = $page['body_class'] ?? '';
$breadcrumbs = $page['breadcrumbs'] ?? [];
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?></title>
    <meta name="description" content="<?= e($description) ?>">
    <meta name="robots" content="<?= e($robots) ?>">
    <link rel="canonical" href="<?= e($canonical) ?>">
    <meta name="theme-color" content="#08101c">
    <meta property="og:locale" content="pt_BR">
    <meta property="og:type" content="<?= e($page['og_type'] ?? 'website') ?>">
    <meta property="og:site_name" content="Cotativa">
    <meta property="og:title" content="<?= e($title) ?>">
    <meta property="og:description" content="<?= e($description) ?>">
    <meta property="og:url" content="<?= e($canonical) ?>">
    <meta property="og:image" content="<?= e($ogImage) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <link rel="icon" type="image/png" sizes="32x32" href="<?= e(asset('img/favicon-32.png')) ?>">
    <link rel="apple-touch-icon" href="<?= e(asset('img/apple-touch-icon.png')) ?>">
    <link rel="manifest" href="<?= e(url('manifest.webmanifest')) ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Manrope:wght@500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
    <?php foreach ((array)($page['styles'] ?? []) as $style): ?>
        <link rel="stylesheet" href="<?= e(asset(ltrim((string)$style,'/'))) ?>">
    <?php endforeach; ?>
    <?php
    $entityEnabled = (bool) runtime_setting('entity_seo_enabled', true);
    $entityName = (string) runtime_setting('entity_name', 'Cotativa');
    $entityAlternateName = (string) runtime_setting('entity_alternate_name', 'Cotativa Tecnologia para Negócios');
    $entityDescription = (string) runtime_setting('entity_description', 'A Cotativa é uma empresa de tecnologia e marketing digital especializada em sites, SEO, Google Ads, Google Perfil da Empresa, identidade digital e estrutura digital para negócios.');
    $entitySlogan = (string) runtime_setting('entity_slogan', 'O meu negócio é vender o seu');
    $entityKnowsAbout = runtime_setting('entity_knows_about', ['Criação de sites','SEO','Google Ads','Google Perfil da Empresa','Identidade visual','Tecnologia para negócios']);
    $entitySameAs = runtime_setting('entity_same_as', []);
    if (!is_array($entityKnowsAbout)) $entityKnowsAbout = [];
    if (!is_array($entitySameAs)) $entitySameAs = [];
    $entitySameAs = array_values(array_filter(array_map('strval', $entitySameAs), static fn(string $v): bool => filter_var($v, FILTER_VALIDATE_URL) !== false));
    ?>
    <?php if ($entityEnabled): ?>
    <?= schema_json(array_filter([
        '@context' => 'https://schema.org',
        '@type' => 'Organization',
        '@id' => url('#organization'),
        'name' => $entityName,
        'alternateName' => $entityAlternateName,
        'url' => url(),
        'email' => $config['email'],
        'telephone' => '+55 11 96644-4363',
        'logo' => asset('img/logo-cotativa.png'),
        'description' => $entityDescription,
        'slogan' => $entitySlogan,
        'knowsAbout' => array_values(array_filter(array_map('strval', $entityKnowsAbout))),
        'sameAs' => $entitySameAs ?: null,
    ], static fn(mixed $v): bool => $v !== null && $v !== '' && $v !== [])) ?>
    <?= schema_json([
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        '@id' => url('#website'),
        'url' => url(),
        'name' => $entityName,
        'alternateName' => $entityAlternateName,
        'description' => $entityDescription,
        'publisher' => ['@id' => url('#organization')],
        'about' => ['@id' => url('#organization')],
        'inLanguage' => 'pt-BR',
    ]) ?>
    <?php endif; ?>
    <?php if ($breadcrumbs): ?>
        <?= schema_json([
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(static fn(array $b, int $i): array => [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $b['name'],
                'item' => $b['url'],
            ], $breadcrumbs, array_keys($breadcrumbs)),
        ]) ?>
    <?php endif; ?>
    <?php if (!empty($page['schema'])): ?><?= schema_json($page['schema']) ?><?php endif; ?>
    <?php $analyticsDisabled = !empty($page['disable_analytics']); ?>
    <?php $gtmActive = !$analyticsDisabled && !empty($config['analytics']['gtm_id']); ?>
    <?php if ($gtmActive): ?>
        <script>window.COTATIVA_GTM_ACTIVE=true;</script>
        <script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','<?= e($config['analytics']['gtm_id']) ?>');</script>
    <?php endif; ?>
    <?php
    // Se o GTM estiver ativo, GA4/Google Ads ficam cadastrados no Admin,
    // mas não são injetados diretamente para evitar pageviews/eventos duplicados.
    $directGoogleIds = $gtmActive ? [] : array_values(array_filter([
        $config['analytics']['ga4_id'] ?? '',
        $config['analytics']['google_ads_id'] ?? '',
    ]));
    if ($directGoogleIds): $primaryGoogleId = $directGoogleIds[0]; ?>
        <script async src="https://www.googletagmanager.com/gtag/js?id=<?= e($primaryGoogleId) ?>"></script>
        <script>
        window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());
        <?php foreach($directGoogleIds as $googleId): ?>gtag('config','<?= e($googleId) ?>');<?php endforeach; ?>
        </script>
    <?php endif; ?>
</head>
<body class="<?= e($bodyClass) ?>">
<?php if (empty($page['disable_analytics']) && !empty($config['analytics']['gtm_id'])): ?>
<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=<?= e($config['analytics']['gtm_id']) ?>" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
<?php endif; ?>
<a class="skip-link" href="#conteudo">Ir para o conteúdo</a>
<header class="site-header" id="topo">
    <div class="container header-inner">
        <a class="brand" href="<?= e(url()) ?>" aria-label="Cotativa — página inicial">
            <picture>
                <source srcset="<?= e(asset('img/logo-cotativa-horizontal-claro.webp')) ?>" type="image/webp">
                <img src="<?= e(asset('img/logo-cotativa-horizontal-claro.png')) ?>" width="463" height="105" alt="Cotativa — Tecnologia para Negócios">
            </picture>
        </a>

        <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="menu-principal"><span></span><span></span><span></span><span class="sr-only">Abrir menu</span></button>

        <nav class="main-nav" id="menu-principal" aria-label="Navegação principal">
            <div class="mobile-nav-head">
                <div>
                    <span>MENU</span>
                    <strong>Navegação Cotativa</strong>
                </div>
                <button class="nav-close" type="button" aria-label="Fechar menu">×</button>
            </div>
            <div class="nav-item has-mega">
                <button class="nav-link mega-trigger" type="button" aria-expanded="false" aria-controls="mega-solucoes">Soluções <span class="nav-chevron" aria-hidden="true">⌄</span></button>
                <div class="mega-menu" id="mega-solucoes" aria-label="Menu de soluções">
                    <div class="mega-inner">
                        <div class="mega-column">
                            <span class="mega-label">Sites & tecnologia</span>
                            <a href="<?= e(url('criacao-de-sites/')) ?>"><?= icon('monitor','mega-icon') ?><span><strong>Criação de Sites</strong><small>Sites rápidos, responsivos e preparados para crescer.</small></span></a>
                            <a href="<?= e(url('sites-em-php/')) ?>"><?= icon('code','mega-icon') ?><span><strong>Sites em PHP</strong><small>Desenvolvimento sob medida e código organizado.</small></span></a>
                            <a href="<?= e(url('landing-pages/')) ?>"><?= icon('target','mega-icon') ?><span><strong>Landing Pages</strong><small>Páginas focadas em campanhas e conversão.</small></span></a>
                            <a href="<?= e(url('otimizacao-de-sites/')) ?>"><?= icon('gauge','mega-icon') ?><span><strong>Otimização</strong><small>Performance, experiência e SEO técnico.</small></span></a>
                        </div>
                        <div class="mega-column">
                            <span class="mega-label">Google & orgânico</span>
                            <a href="<?= e(url('seo/')) ?>"><?= icon('search','mega-icon') ?><span><strong>SEO</strong><small>Arquitetura, conteúdo e visibilidade orgânica.</small></span></a>
                            <a href="<?= e(url('seo-local/')) ?>"><?= icon('map-pin','mega-icon') ?><span><strong>SEO Local</strong><small>Relevância nas regiões em que sua empresa atende.</small></span></a>
                            <a href="<?= e(url('google-perfil-da-empresa/')) ?>"><?= icon('store','mega-icon') ?><span><strong>Google Perfil</strong><small>Presença local no Google e Maps.</small></span></a>
                            <a href="<?= e(url('conteudos/')) ?>"><?= icon('pen','mega-icon') ?><span><strong>Radar Cotativa</strong><small>Conteúdos práticos para decisões digitais melhores.</small></span></a>
                        </div>
                        <div class="mega-column">
                            <span class="mega-label">Aquisição & marca</span>
                            <a href="<?= e(url('google-ads/')) ?>"><?= icon('ads','mega-icon') ?><span><strong>Google Ads</strong><small>Busca com intenção e controle de desperdício.</small></span></a>
                            <a href="<?= e(url('meta-ads/')) ?>"><?= icon('megaphone','mega-icon') ?><span><strong>Meta Ads</strong><small>Instagram e Facebook para descoberta e contato.</small></span></a>
                            <a href="<?= e(url('gestao-de-trafego/')) ?>"><?= icon('chart','mega-icon') ?><span><strong>Gestão de Tráfego</strong><small>Mídia acompanhada por intenção e conversão.</small></span></a>
                            <a href="<?= e(url('identidade-visual/')) ?>"><?= icon('palette','mega-icon') ?><span><strong>Identidade Visual</strong><small>Marca consistente em todos os pontos de contato.</small></span></a>
                        </div>
                        <aside class="mega-feature">
                            <img src="<?= e(asset('img/simbolo-cotativa-claro.webp')) ?>" width="674" height="356" alt="" loading="lazy">
                            <span class="mega-label">Estrutura completa</span>
                            <strong>Não são serviços soltos.</strong>
                            <p>Site, Google, SEO, anúncios e marca podem trabalhar pelo mesmo objetivo: gerar oportunidades.</p>
                            <a class="btn btn-primary" href="<?= e(url('solucoes/')) ?>">Ver todas as soluções <?= icon('arrow','btn-icon') ?></a>
                        </aside>
                    </div>
                </div>
            </div>

            <div class="nav-item has-mega">
                <button class="nav-link mega-trigger" type="button" aria-expanded="false" aria-controls="mega-segmentos">Segmentos <span class="nav-chevron" aria-hidden="true">⌄</span></button>
                <div class="mega-menu mega-segments" id="mega-segmentos" aria-label="Menu de segmentos">
                    <div class="mega-inner">
                        <div class="mega-column">
                            <span class="mega-label">Saúde & cuidado</span>
                            <?php foreach (['saude-medica','odontologia','veterinaria-pet','beleza-estetica','esportes-bem-estar-lazer'] as $catSlug): $cat=find_by_slug($categories,$catSlug); if(!$cat) continue; ?>
                                <a href="<?= e(url('segmentos/'.$cat['slug'].'/')) ?>"><?= icon($cat['icon'] ?? 'target','mega-icon') ?><span><strong><?= e($cat['name']) ?></strong><small><?= e($cat['promise'] ?? $cat['headline']) ?></small></span></a>
                            <?php endforeach; ?>
                        </div>
                        <div class="mega-column">
                            <span class="mega-label">Serviços & negócios</span>
                            <?php foreach (['juridico','contabilidade-financeiro','construcao-engenharia','tecnologia-servicos-profissionais','imobiliario'] as $catSlug): $cat=find_by_slug($categories,$catSlug); if(!$cat) continue; ?>
                                <a href="<?= e(url('segmentos/'.$cat['slug'].'/')) ?>"><?= icon($cat['icon'] ?? 'target','mega-icon') ?><span><strong><?= e($cat['name']) ?></strong><small><?= e($cat['promise'] ?? $cat['headline']) ?></small></span></a>
                            <?php endforeach; ?>
                        </div>
                        <div class="mega-column">
                            <span class="mega-label">Comércio & operação</span>
                            <?php foreach (['automotivo-mobilidade','alimentacao-gastronomia','comercio-varejo','industria-b2b','manutencao-servicos-residenciais'] as $catSlug): $cat=find_by_slug($categories,$catSlug); if(!$cat) continue; ?>
                                <a href="<?= e(url('segmentos/'.$cat['slug'].'/')) ?>"><?= icon($cat['icon'] ?? 'target','mega-icon') ?><span><strong><?= e($cat['name']) ?></strong><small><?= e($cat['promise'] ?? $cat['headline']) ?></small></span></a>
                            <?php endforeach; ?>
                        </div>
                        <aside class="mega-feature mega-feature-segments">
                            <span class="mega-stat">500</span>
                            <span class="mega-label">segmentos mapeados</span>
                            <strong>Uma estratégia que fala a língua do seu mercado.</strong>
                            <p>Explore páginas específicas por atividade, com serviços, desafios, FAQ e conteúdos relacionados.</p>
                            <a class="btn btn-primary" href="<?= e(url('segmentos/')) ?>">Explorar todos os segmentos <?= icon('arrow','btn-icon') ?></a>
                        </aside>
                    </div>
                </div>
            </div>

            <a class="nav-link simple-link" href="<?= e(url('cases/')) ?>">Cases</a>
            <a class="nav-link simple-link" href="<?= e(url('conteudos/')) ?>">Radar</a>
            <a class="nav-link simple-link diagnostic-nav-link" href="<?= e(url('diagnostico-site/')) ?>">Diagnóstico IA</a>
            <a class="nav-link simple-link" href="<?= e(url('sobre/')) ?>">Sobre</a>
            <a class="nav-link simple-link" href="<?= e(url('contato/')) ?>">Contato</a>

            <div class="mobile-nav-footer">
                <a class="btn btn-primary mobile-nav-whatsapp" href="<?= e(whatsapp_url()) ?>" target="_blank" rel="noopener noreferrer"><?= icon('whatsapp','btn-icon') ?><span>Falar no WhatsApp</span></a>
                <small>Sites · SEO · Google · Anúncios · Presença Digital</small>
            </div>
        </nav>

        <a class="btn btn-primary header-cta" href="<?= e(whatsapp_url()) ?>" target="_blank" rel="noopener noreferrer"><?= icon('whatsapp','btn-icon') ?><span>Falar com especialista</span></a>
    </div>
</header>
<button class="nav-backdrop" type="button" aria-label="Fechar menu" tabindex="-1"></button>
<?php if ($breadcrumbs): ?>
<div class="breadcrumb-wrap">
    <div class="container">
        <nav class="breadcrumbs" aria-label="Navegação estrutural">
            <?php foreach ($breadcrumbs as $i => $crumb): ?>
                <?php if ($i > 0): ?><span aria-hidden="true">/</span><?php endif; ?>
                <?php if ($i === count($breadcrumbs) - 1): ?><span aria-current="page"><?= e($crumb['name']) ?></span><?php else: ?><a href="<?= e($crumb['url']) ?>"><?= e($crumb['name']) ?></a><?php endif; ?>
            <?php endforeach; ?>
        </nav>
    </div>
</div>
<?php endif; ?>
<main id="conteudo">
