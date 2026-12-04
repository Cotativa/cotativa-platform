<?php

declare(strict_types=1);
$page = [
    'title' => $service['title'] . ' | Cotativa',
    'description' => $service['description'],
    'canonical' => url($slug . '/'),
    'breadcrumbs' => [['name'=>'Início','url'=>url()],['name'=>'Soluções','url'=>url('solucoes/')],['name'=>$service['name'],'url'=>url($slug.'/')]],
    'schema' => [
        '@context'=>'https://schema.org','@type'=>'Service','name'=>$service['name'],'description'=>$service['description'],
        'provider'=>['@id'=>url('#organization')],'areaServed'=>['@type'=>'Country','name'=>'Brasil'],'url'=>url($slug.'/')
    ],
];
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../app/service_hero_assets.php';
$desktopHeroFile = cotativa_service_hero_asset(
    is_string($service['hero_image'] ?? null) ? $service['hero_image'] : null,
    dirname(__DIR__)
);
$mobileHeroFile = cotativa_service_hero_asset(
    is_string($service['hero_image_mobile'] ?? null) ? $service['hero_image_mobile'] : null,
    dirname(__DIR__)
);
$heroImage = $desktopHeroFile !== null ? asset($desktopHeroFile) : null;
$heroMobileImage = $mobileHeroFile !== null ? asset($mobileHeroFile) : $heroImage;
$hasMobileHero = $heroImage !== null && $mobileHeroFile !== null;
$heroStyle = $heroImage ? '--service-hero-image:url(\'' . e($heroImage) . '\');--service-hero-image-mobile:url(\'' . e((string)$heroMobileImage) . '\')' : '';
?>
<section class="inner-hero section-dark service-premium-hero<?= $heroImage ? ' service-image-hero' : '' ?><?= $hasMobileHero ? ' service-has-mobile-hero' : '' ?>"<?= $heroImage ? ' style="' . $heroStyle . '"' : '' ?>>
    <div class="container service-hero-grid">
        <div class="service-hero-copy" data-reveal><span class="eyebrow"><?= e($service['eyebrow']) ?></span><h1><?= e($service['title']) ?></h1><p class="hero-lead"><?= e($service['description']) ?></p><div class="hero-actions"><a class="btn btn-primary btn-lg" href="<?= e(whatsapp_url(whatsapp_interest_message($service['name'], $service['whatsapp_goal'] ?? null))) ?>" target="_blank" rel="noopener noreferrer"><?= icon('whatsapp','btn-icon') ?> Quero falar sobre <?= e($service['name']) ?></a><a class="btn btn-outline btn-lg" href="#como-funciona">Como funciona <?= icon('arrow','btn-icon') ?></a></div></div>
        <?php if ($heroImage): ?>
            <div class="service-hero-image-space" aria-hidden="true"></div>
        <?php else: ?>
            <div class="service-hero-orbit" aria-hidden="true" data-reveal><span><?= icon($service['icon'],'service-orbit-icon') ?></span><strong><?= e($service['name']) ?></strong><small>Estratégia · Estrutura · Resultado</small></div>
        <?php endif; ?>
    </div>
</section>
<section class="section section-light" id="como-funciona"><div class="container"><div class="benefit-grid"><?php foreach ($service['benefits'] as $benefit): ?><div class="benefit-card" data-reveal><?= icon('check') ?><span><?= e($benefit) ?></span></div><?php endforeach; ?></div></div></section>

<?php $solutionsContext='sua empresa'; $solutionsActive=service_tab_key($slug); require __DIR__ . '/../includes/components/solutions-tabs.php'; ?>

<?php foreach ($service['sections'] as $i=>$section): ?><section class="section <?= $i%2===0?'section-white':'section-soft' ?>"><div class="container feature-grid <?= $i%2===1?'reverse':'' ?>"><div class="content-block" data-reveal><span class="eyebrow eyebrow-dark">0<?= $i+1 ?> · <?= e($service['name']) ?></span><h2><?= e($section['title']) ?></h2><p><?= e($section['text']) ?></p></div><div class="service-detail-visual" data-reveal><span><?= icon($service['icon'],'service-detail-icon') ?></span><strong><?= e($service['eyebrow']) ?></strong><small>Planejamento técnico e comercial trabalhando juntos.</small></div></div></section><?php endforeach; ?>

<?php require __DIR__ . '/../includes/components/method.php'; ?>

<section class="section section-dark"><div class="container"><div class="section-heading center"><span class="eyebrow">Soluções relacionadas</span><h2>Construa uma estratégia completa.</h2><p>Uma frente pode abrir a porta, mas a evolução acontece quando as peças compartilham objetivo, conteúdo e dados.</p></div><div class="service-grid related-grid"><?php $count=0; foreach($services as $relSlug=>$rel): if($relSlug===$slug) continue; if($count++>=6) break; ?><a class="service-card" href="<?= e(url($relSlug.'/')) ?>" data-reveal><span class="service-icon"><?= icon($rel['icon']) ?></span><h3><?= e($rel['name']) ?></h3><p><?= e($rel['description']) ?></p><span class="card-link">Ver solução <?= icon('arrow','small-icon') ?></span></a><?php endforeach; ?></div></div></section>
<?php if (!empty($service['faq'])): ?><section class="section section-light"><div class="container narrow"><div class="section-heading center dark-text"><span class="eyebrow eyebrow-dark">FAQ</span><h2>Perguntas sobre <?= e($service['name']) ?></h2></div><div class="faq-list light-faq"><?php foreach($service['faq'] as $faq): ?><details><summary><?= e($faq['q']) ?></summary><p><?= e($faq['a']) ?></p></details><?php endforeach; ?></div></div></section><?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
