<?php

declare(strict_types=1);
$page = [
    'title' => 'Soluções Digitais para Empresas | Cotativa',
    'description' => 'Conheça as soluções da Cotativa em criação de sites, SEO, Google Ads, Meta Ads, Google Perfil da Empresa e identidade visual.',
    'canonical' => url('solucoes/'),
    'breadcrumbs' => [['name'=>'Início','url'=>url()],['name'=>'Soluções','url'=>url('solucoes/')]],
];
require __DIR__ . '/../includes/header.php';
?>
<section class="inner-hero section-dark"><div class="container premium-market-grid"><div data-reveal><span class="eyebrow">Soluções</span><h1>Uma estrutura digital completa para sua empresa crescer.</h1><p class="hero-lead">Sites, Google, SEO, anúncios e marca podem trabalhar como um sistema: ser encontrado, transmitir confiança e transformar atenção em oportunidades.</p><a class="btn btn-primary btn-lg" href="<?= e(url('contato/')) ?>">Quero estruturar meu projeto <?= icon('arrow','btn-icon') ?></a></div><div class="service-hero-orbit" aria-hidden="true" data-reveal><span><?= icon('target','service-orbit-icon') ?></span><strong>Ecossistema Cotativa</strong><small>Uma estratégia. Várias frentes.</small></div></div></section>
<?php $solutionsContext='sua empresa'; $solutionsActive='site'; require __DIR__ . '/../includes/components/solutions-tabs.php'; ?>
<section class="section section-light"><div class="container"><div class="section-heading center dark-text"><span class="eyebrow eyebrow-dark">Todas as soluções</span><h2>Escolha um ponto de partida.</h2></div><div class="service-grid light-grid"><?php foreach ($services as $slug=>$service): ?><a class="service-card light-card" href="<?= e(url($slug.'/')) ?>" data-reveal><span class="service-icon"><?= icon($service['icon']) ?></span><h2><?= e($service['name']) ?></h2><p><?= e($service['description']) ?></p><span class="card-link">Ver solução <?= icon('arrow','small-icon') ?></span></a><?php endforeach; ?></div></div></section>
<?php require __DIR__ . '/../includes/components/method.php'; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
