<?php

declare(strict_types=1);
$page = [
    'title' => 'Marketing Digital por Segmento | Cotativa',
    'description' => 'Explore soluções digitais organizadas por mercado: sites, SEO, Google, anúncios e presença digital para 500 segmentos.',
    'canonical' => url('segmentos/'),
    'breadcrumbs' => [['name'=>'Início','url'=>url()],['name'=>'Segmentos','url'=>url('segmentos/')]],
];
require __DIR__ . '/../includes/header.php';
?>
<section class="inner-hero section-dark"><div class="container premium-market-grid"><div data-reveal><span class="eyebrow">500 segmentos publicados</span><h1>Estratégias digitais que começam entendendo o seu mercado.</h1><p class="hero-lead">A forma como um paciente escolhe uma clínica é diferente da forma como uma indústria procura um fornecedor. Por isso, cada atividade tem página própria, linguagem específica e caminhos relacionados.</p><a class="btn btn-primary btn-lg" href="#categorias">Explorar categorias <?= icon('arrow','btn-icon') ?></a></div><div class="mega-feature mega-feature-segments standalone-stat" data-reveal><span class="mega-stat">500</span><span class="mega-label">páginas por atividade</span><strong>20 grandes mercados.</strong><p>SEO, serviços, FAQ, conteúdos relacionados e CTA organizados para cada segmento.</p></div></div></section>
<section class="section section-light" id="categorias"><div class="container"><div class="section-heading center dark-text"><span class="eyebrow eyebrow-dark">Mercados</span><h2>Encontre a categoria mais próxima do seu negócio.</h2></div><div class="category-list-grid"><?php foreach($categories as $cat): ?><a class="category-card premium-category-card" href="<?= e(url('segmentos/'.$cat['slug'].'/')) ?>" data-reveal><span class="category-icon"><?= icon($cat['icon'] ?? 'target') ?></span><span class="category-count"><?= (int)$cat['count'] ?> atividades</span><h2><?= e($cat['name']) ?></h2><p><?= e($cat['intro']) ?></p><span class="card-link">Explorar segmentos <?= icon('arrow','small-icon') ?></span></a><?php endforeach; ?></div></div></section>
<?php require __DIR__ . '/../includes/components/method.php'; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
