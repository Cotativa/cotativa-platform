<?php

declare(strict_types=1);
$catSegments = category_segments($segments,$category['name']);
$page = [
    'title' => 'Marketing Digital para ' . $category['name'] . ' | Cotativa',
    'description' => $category['headline'] . ' Conheça estratégias digitais e atividades atendidas pela Cotativa.',
    'canonical' => url('segmentos/'.$category['slug'].'/'),
    'breadcrumbs' => [['name'=>'Início','url'=>url()],['name'=>'Segmentos','url'=>url('segmentos/')],['name'=>$category['name'],'url'=>url('segmentos/'.$category['slug'].'/')]],
    'schema' => [
        '@context'=>'https://schema.org','@type'=>'CollectionPage','name'=>'Marketing digital para '.$category['name'],
        'description'=>$category['intro'],'url'=>url('segmentos/'.$category['slug'].'/')
    ],
];
require __DIR__ . '/../includes/header.php';
$marketVisualCategory=$category;
$marketVisualTitle=$category['name'];
$marketVisualIcon=$category['icon'] ?? 'target';
$marketVisualPromise=$category['promise'] ?? $category['headline'];
?>
<section class="inner-hero premium-market-hero section-dark">
    <div class="container premium-market-grid">
        <div data-reveal>
            <span class="eyebrow">Soluções por mercado</span>
            <h1><?= e($category['headline']) ?></h1>
            <p class="hero-lead"><?= e($category['intro']) ?></p>
            <div class="hero-actions">
                <a class="btn btn-primary btn-lg" href="<?= e(whatsapp_url(whatsapp_interest_message('soluções digitais para ' . $category['name'], 'fortalecer a presença digital e atrair mais clientes'))) ?>" target="_blank" rel="noopener noreferrer"><?= icon('whatsapp','btn-icon') ?> Quero atrair mais clientes</a>
                <a class="btn btn-outline btn-lg" href="#segmentos-categoria">Ver atividades <?= icon('arrow','btn-icon') ?></a>
            </div>
        </div>
        <?php require __DIR__ . '/../includes/components/market-visual.php'; ?>
    </div>
</section>

<section class="section section-light">
    <div class="container feature-grid">
        <div data-reveal><span class="eyebrow eyebrow-dark">O que muda neste mercado</span><h2><?= e($category['promise']) ?></h2><p><?= e($category['opportunity']) ?></p><p>A estratégia precisa respeitar a forma como o cliente pesquisa, compara opções e decide entrar em contato. Por isso, a Cotativa não trata todos os segmentos com o mesmo texto ou a mesma campanha.</p></div>
        <div class="pain-panel" data-reveal><span class="eyebrow eyebrow-dark">Pontos de atenção</span><ul class="check-list"><?php foreach($category['pains'] as $pain): ?><li><?= icon('check') ?> <?= e($pain) ?></li><?php endforeach; ?></ul></div>
    </div>
</section>

<?php $solutionsContext = $category['name']; $solutionsActive='site'; require __DIR__ . '/../includes/components/solutions-tabs.php'; ?>

<?php require __DIR__ . '/../includes/components/method.php'; ?>

<section class="section section-white" id="segmentos-categoria">
    <div class="container">
        <div class="section-heading split-heading dark-text">
            <div><span class="eyebrow eyebrow-dark"><?= e($category['name']) ?></span><h2><?= count($catSegments) ?> atividades com páginas próprias.</h2></div>
            <p>Cada página aprofunda desafios, serviços indicados, conteúdos relacionados e perguntas específicas da atividade.</p>
        </div>
        <div class="segment-premium-grid">
            <?php foreach($catSegments as $segment): ?>
                <a class="segment-premium-card" href="<?= e(url('segmentos/'.$segment['slug'].'/')) ?>" data-reveal>
                    <span class="segment-card-icon"><?= icon($category['icon'] ?? 'target') ?></span>
                    <small><?= e($segment['objective']) ?></small>
                    <h3><?= e($segment['name']) ?></h3>
                    <p><?= e(text_excerpt($segment['hero_subtitle'],145)) ?></p>
                    <span class="card-link">Ver estratégia <?= icon('arrow','small-icon') ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section section-soft">
    <div class="container narrow content-block center">
        <span class="eyebrow eyebrow-dark">Pronto para começar?</span>
        <h2>Uma estratégia para <?= e($category['name']) ?> precisa partir do negócio real.</h2>
        <p>Segmento, localização, capacidade de atendimento, ticket e concorrência mudam a prioridade. Use as páginas como ponto de partida e fale com a Cotativa para definir a estrutura certa.</p>
        <a class="btn btn-dark btn-lg" href="<?= e(url('contato/')) ?>">Quero conversar sobre meu projeto <?= icon('arrow','btn-icon') ?></a>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
