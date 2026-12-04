<?php

declare(strict_types=1);
$category = find_by_slug($categories,$segment['category_slug']);
$related = related_segments($segments,$segment,6);
$relatedArticles = related_articles_for_segment($articles,$segment,3);
$strategicLinks = runtime_internal_links_for_path('/segmentos/'.$segment['slug'].'/',2);
$editorialPreview = isset($editorialPreview) && is_array($editorialPreview) ? $editorialPreview : null;
$previewProposal = is_array($editorialPreview['proposal'] ?? null) ? $editorialPreview['proposal'] : [];
$isEditorialPreview = !empty($editorialPreview);
$publishedEditorial = is_array($segment['editorial'] ?? null) ? $segment['editorial'] : [];
$contentProposal = $isEditorialPreview ? array_replace($publishedEditorial,$previewProposal) : $publishedEditorial;
$heroSubtitle = (string)($contentProposal['hero_subtitle'] ?? $segment['hero_subtitle']);
$challengeTitle = (string)($contentProposal['challenge_title'] ?? 'Ser encontrado e transmitir confiança no momento da decisão.');
$challengeCopy = (string)($contentProposal['challenge_copy'] ?? $segment['challenge_copy']);
$opportunityTitle = (string)($contentProposal['opportunity_title'] ?? 'Transformar intenção de busca em uma jornada clara até o contato.');
$opportunityCopy = (string)($contentProposal['opportunity_copy'] ?? $segment['opportunity_copy']);
$strategyTitle = (string)($contentProposal['strategy_title'] ?? $segment['cluster']);
$strategyCopy = (string)($contentProposal['strategy_copy'] ?? $segment['strategy_copy']);
$ctaLine = (string)($contentProposal['cta_line'] ?? $segment['cta_line']);
$recognizedPains = is_array($contentProposal['recognized_pains'] ?? null) && $contentProposal['recognized_pains'] ? $contentProposal['recognized_pains'] : array_slice($category['pains'] ?? [],0,4);
$phasedPlan = is_array($contentProposal['phased_plan'] ?? null) ? $contentProposal['phased_plan'] : [];
$solutionPriorities = is_array($contentProposal['solution_priorities'] ?? null) ? $contentProposal['solution_priorities'] : [];
$faqItems = segment_faq($segment,$category ?? []);
if (is_array($contentProposal['faq'] ?? null) && $contentProposal['faq']) {
    $faqItems = array_values(array_filter(array_map(static function(array $faq): array {
        return ['q'=>(string)($faq['question'] ?? ''),'a'=>(string)($faq['answer'] ?? '')];
    }, $contentProposal['faq']), static fn(array $faq): bool => $faq['q'] !== '' && $faq['a'] !== ''));
}
$page = [
    'title' => (string)($contentProposal['title'] ?? ('Marketing Digital para ' . $segment['name'] . ' | Cotativa')),
    'description' => (string)($contentProposal['description'] ?? ('Estratégia digital para ' . $segment['name'] . ': site, SEO, Google e anúncios com foco em ' . text_lower($segment['objective']) . '.')),
    'canonical' => url('segmentos/'.$segment['slug'].'/'),
    'robots' => $isEditorialPreview ? 'noindex,nofollow' : (!empty($segment['indexable']) && (($segment['status'] ?? 'publicado') === 'publicado') ? 'index,follow,max-image-preview:large' : 'noindex,follow'),
    'disable_analytics' => $isEditorialPreview,
    'body_class' => $isEditorialPreview ? 'editorial-preview-page' : '',
    'breadcrumbs' => [
        ['name'=>'Início','url'=>url()],
        ['name'=>'Segmentos','url'=>url('segmentos/')],
        ['name'=>$segment['category'],'url'=>url('segmentos/'.$segment['category_slug'].'/')],
        ['name'=>$segment['name'],'url'=>url('segmentos/'.$segment['slug'].'/')]
    ],
    'schema' => [
        '@context'=>'https://schema.org',
        '@graph'=>[
            [
                '@type'=>'Service',
                '@id'=>url('segmentos/'.$segment['slug'].'/#service'),
                'name'=>'Marketing digital para '.$segment['name'],
                'description'=>$heroSubtitle,
                'provider'=>['@id'=>url('#organization')],
                'areaServed'=>['@type'=>'Country','name'=>'Brasil'],
                'url'=>url('segmentos/'.$segment['slug'].'/')
            ],
            [
                '@type'=>'FAQPage',
                'mainEntity'=>array_map(static fn(array $faq): array => [
                    '@type'=>'Question','name'=>$faq['q'],'acceptedAnswer'=>['@type'=>'Answer','text'=>$faq['a']]
                ],$faqItems)
            ]
        ]
    ],
];
require __DIR__ . '/../includes/header.php';
$marketVisualCategory = $category;
$marketVisualTitle = $segment['name'];
$marketVisualIcon = $category['icon'] ?? 'target';
$marketVisualPromise = $category['promise'] ?? $segment['objective'];
?>
<?php if ($isEditorialPreview): ?>
<div class="editorial-preview-bar" role="status">
    <div class="container editorial-preview-bar-inner">
        <div><strong>PREVIEW EDITORIAL</strong><span>Proposta #<?= (int)($editorialPreview['draft_id'] ?? 0) ?> · <?= e(($editorialPreview['status'] ?? '') === 'applied' ? 'já aplicada ao site' : 'não publicada') ?> · analytics desativado</span></div>
        <a href="<?= e('/admin/?page=editorial-drafts') ?>">Voltar às propostas</a>
    </div>
</div>
<?php endif; ?>
<section class="inner-hero premium-market-hero section-dark">
    <div class="container premium-market-grid">
        <div data-reveal>
            <span class="eyebrow"><?= e($segment['category']) ?></span>
            <h1>Marketing digital para <?= e($segment['name']) ?></h1>
            <p class="hero-lead"><?= e($heroSubtitle) ?></p>
            <div class="hero-actions">
                <a class="btn btn-primary btn-lg" href="<?= e(whatsapp_url(whatsapp_segment_message($segment['name']))) ?>" target="_blank" rel="noopener noreferrer"><?= icon('whatsapp','btn-icon') ?> Quero atrair mais clientes</a>
                <a class="btn btn-outline btn-lg" href="#estrategia">Ver estratégia <?= icon('arrow','btn-icon') ?></a>
            </div>
            <div class="market-proof-row">
                <span><?= icon('check') ?> Página específica do segmento</span>
                <span><?= icon('check') ?> SEO + mídia + presença local</span>
                <span><?= icon('check') ?> Foco em contato comercial</span>
            </div>
        </div>
        <?php require __DIR__ . '/../includes/components/market-visual.php'; ?>
    </div>
</section>

<section class="section section-light" id="estrategia">
    <div class="container">
        <div class="market-story-grid">
            <article class="market-story-card" data-reveal>
                <span class="story-number">01</span>
                <span class="eyebrow eyebrow-dark">O desafio</span>
                <h2><?= e($challengeTitle) ?></h2>
                <p><?= e($challengeCopy) ?></p>
                <ul class="check-list">
                    <?php foreach(array_slice($recognizedPains,0,6) as $pain): ?><li><?= icon('check') ?> <?= e($pain) ?></li><?php endforeach; ?>
                </ul>
            </article>
            <article class="market-story-card market-story-dark" data-reveal>
                <span class="story-number">02</span>
                <span class="eyebrow">A oportunidade</span>
                <h2><?= e($opportunityTitle) ?></h2>
                <p><?= e($opportunityCopy) ?></p>
                <div class="strategy-summary">
                    <small>Estratégia sugerida</small>
                    <strong><?= e($strategyTitle) ?></strong>
                    <p><?= e($strategyCopy) ?></p>
                </div>
            </article>
        </div>
    </div>
</section>

<?php if ($phasedPlan): ?>
<section class="section section-white editorial-preview-plan">
    <div class="container">
        <div class="section-heading center dark-text"><span class="eyebrow eyebrow-dark">Plano proposto</span><h2>Uma evolução por etapas para <?= e($segment['name']) ?>.</h2><p><?= e((string)($contentProposal['diagnosis'] ?? '')) ?></p></div>
        <div class="editorial-preview-phase-grid">
            <?php foreach($phasedPlan as $i=>$phase): ?>
                <article class="editorial-preview-phase" data-reveal>
                    <span class="step-number"><?= str_pad((string)($i+1),2,'0',STR_PAD_LEFT) ?></span>
                    <small><?= e((string)($phase['phase'] ?? 'Etapa')) ?></small>
                    <h3><?= e((string)($phase['title'] ?? '')) ?></h3>
                    <p><?= e((string)($phase['goal'] ?? '')) ?></p>
                    <?php if (!empty($phase['actions']) && is_array($phase['actions'])): ?><ul><?php foreach($phase['actions'] as $action): ?><li><?= icon('check') ?> <?= e((string)$action) ?></li><?php endforeach; ?></ul><?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($solutionPriorities): ?>
<section class="section section-soft editorial-preview-priorities">
    <div class="container">
        <div class="section-heading split-heading dark-text"><div><span class="eyebrow eyebrow-dark">Prioridades sugeridas</span><h2>Onde cada solução entra no plano.</h2></div><p><?= e($isEditorialPreview ? 'Esta área representa a proposta editorial aprovada; nada abaixo foi aplicado ao conteúdo público.' : 'Prioridades editoriais aplicadas ao plano desta página.') ?></p></div>
        <div class="editorial-preview-priority-grid">
            <?php foreach($solutionPriorities as $priority): ?>
                <article class="editorial-preview-priority" data-reveal>
                    <span><?= icon('target') ?></span>
                    <small><?= e((string)($priority['stage'] ?? '')) ?></small>
                    <h3><?= e((string)($priority['solution'] ?? '')) ?></h3>
                    <p><?= e((string)($priority['why'] ?? '')) ?></p>
                </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php
$solutionsContext = $segment['name'];
$solutionsActive = service_tab_key((string)(service_slug_from_name($segment['services'][0] ?? '') ?? 'criacao-de-sites'));
require __DIR__ . '/../includes/components/solutions-tabs.php';
?>

<?php require __DIR__ . '/../includes/components/method.php'; ?>

<section class="section section-dark">
    <div class="container">
        <div class="section-heading center">
            <span class="eyebrow">Soluções relacionadas</span>
            <h2>Uma combinação pensada para <?= e($segment['name']) ?>.</h2>
            <p>As frentes abaixo fazem parte da arquitetura sugerida para este mercado. A prioridade final depende do cenário real da empresa.</p>
        </div>
        <div class="service-grid related-grid">
            <?php foreach(array_slice($segment['services'],0,6) as $serviceName): $serviceSlug=service_slug_from_name($serviceName); if(!$serviceSlug || !isset($services[$serviceSlug])) continue; $service=$services[$serviceSlug]; ?>
                <a class="service-card" href="<?= e(url($serviceSlug.'/')) ?>" data-reveal>
                    <span class="service-icon"><?= icon($service['icon']) ?></span>
                    <h3><?= e($serviceName) ?></h3>
                    <p><?= e($service['description']) ?></p>
                    <span class="card-link">Conhecer solução <?= icon('arrow','small-icon') ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section section-white">
    <div class="container">
        <div class="section-heading split-heading dark-text">
            <div><span class="eyebrow eyebrow-dark">Conteúdos relacionados</span><h2>Informação que ajuda a tomar melhores decisões digitais.</h2></div>
            <a class="text-link" href="<?= e(url('conteudos/')) ?>">Central de conteúdo <?= icon('arrow','small-icon') ?></a>
        </div>
        <div class="article-grid">
            <?php foreach($relatedArticles as $item): $article=$item['article']; ?>
                <a class="article-card" href="<?= e(url('conteudos/'.$item['slug'].'/')) ?>" data-reveal>
                    <span class="article-category"><?= e($article['category']) ?></span>
                    <h3><?= e($article['title']) ?></h3>
                    <p><?= e($article['description']) ?></p>
                    <span class="card-link">Ler conteúdo <?= icon('arrow','small-icon') ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section section-soft">
    <div class="container">
        <div class="section-heading split-heading dark-text">
            <div><span class="eyebrow eyebrow-dark">Mercado relacionado</span><h2>Outras atividades de <?= e($segment['category']) ?>.</h2></div>
            <a class="text-link" href="<?= e(url('segmentos/'.$segment['category_slug'].'/')) ?>">Ver categoria completa <?= icon('arrow','small-icon') ?></a>
        </div>
        <div class="segment-link-grid compact">
            <?php foreach($related as $rel): ?><a href="<?= e(url('segmentos/'.$rel['slug'].'/')) ?>"><span><?= e($rel['name']) ?></span><small><?= e($rel['objective']) ?></small></a><?php endforeach; ?>
        </div>
    </div>
</section>

<?php
if ($strategicLinks) {
    $existingRelatedRoutes = array_map(static fn(array $r): string => '/segmentos/'.($r['slug'] ?? '').'/', $related);
    $strategicLinks = array_values(array_filter($strategicLinks, static fn(array $l): bool => !in_array((string)($l['route'] ?? ''), $existingRelatedRoutes, true)));
}
?>
<?php if ($strategicLinks): ?>
<section class="section section-white strategic-links-section">
    <div class="container">
        <div class="section-heading split-heading dark-text">
            <div><span class="eyebrow eyebrow-dark">Conexões estratégicas</span><h2>Mercados com desafios digitais relacionados.</h2></div>
            <p>Veja estratégias aplicadas a mercados que compartilham necessidades digitais semelhantes.</p>
        </div>
        <div class="strategic-link-grid">
            <?php foreach($strategicLinks as $link): ?>
                <a class="strategic-link-card" href="<?= e(url(ltrim((string)$link['route'],'/'))) ?>">
                    <small><?= e((string)($link['relation_type'] === 'auto_cross_service' ? 'Afinidade de soluções' : 'Relacionado')) ?></small>
                    <strong><?= e((string)$link['anchor_text']) ?></strong>
                    <span><?= e(text_excerpt((string)($link['description'] ?? ''),110)) ?></span>
                    <em>Ver estratégia <?= icon('arrow','small-icon') ?></em>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="section section-light">
    <div class="container narrow">
        <div class="section-heading center dark-text"><span class="eyebrow eyebrow-dark">Perguntas frequentes</span><h2>Marketing digital para <?= e($segment['name']) ?></h2></div>
        <div class="faq-list light-faq">
            <?php foreach($faqItems as $faq): ?><details><summary><?= e($faq['q']) ?></summary><p><?= e($faq['a']) ?></p></details><?php endforeach; ?>
        </div>
    </div>
</section>

<section class="segment-cta-band">
    <div class="container segment-cta-inner">
        <div><span class="eyebrow">Plano de ação</span><h2><?= e($ctaLine) ?></h2><p>Conte como sua empresa trabalha hoje. A Cotativa organiza as prioridades e indica a estrutura mais coerente para começar.</p></div>
        <a class="btn btn-light btn-lg" href="<?= e(whatsapp_url(whatsapp_segment_message($segment['name']))) ?>" target="_blank" rel="noopener noreferrer"><?= icon('whatsapp','btn-icon') ?> Falar com a Cotativa</a>
    </div>
</section>
<?php
$hideFinalCta = true;
require __DIR__ . '/../includes/footer.php';
?>
