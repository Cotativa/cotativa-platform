<?php

declare(strict_types=1);

$solutionsContext = $solutionsContext ?? 'sua empresa';
$solutionsActive = $solutionsActive ?? 'site';
$contextLower = text_lower($solutionsContext);
$solutionTabs = [
    'site' => [
        'label' => 'Site', 'icon' => 'monitor', 'href' => url('criacao-de-sites/'),
        'title' => 'Uma base própria para apresentar, convencer e converter',
        'text' => "Para {$contextLower}, o site organiza serviços, diferenciais, conteúdo e contato em uma experiência rápida e profissional.",
        'bullets' => ['PHP moderno e responsivo', 'SEO técnico desde a estrutura', 'Páginas por serviço e intenção', 'WhatsApp e formulários preparados para conversão'],
        'visual' => asset('img/heroes/websites-hero.webp'),
    ],
    'google' => [
        'label' => 'Google', 'icon' => 'store', 'href' => url('google-perfil-da-empresa/'),
        'title' => 'Presença no Google quando a decisão está acontecendo',
        'text' => "Estruturamos os sinais que ajudam {$contextLower} a ser encontrado na busca e no Maps, com informações claras e caminhos rápidos para contato.",
        'bullets' => ['Google Perfil da Empresa', 'Serviços e categorias organizados', 'SEO local e consistência de informações', 'Integração com páginas do site'],
        'visual' => asset('img/solutions/google-profile-visual.svg'),
    ],
    'seo' => [
        'label' => 'SEO', 'icon' => 'search', 'href' => url('seo/'),
        'title' => 'Conteúdo e estrutura para construir visibilidade orgânica',
        'text' => "O SEO transforma dúvidas e pesquisas ligadas a {$contextLower} em páginas úteis, conectadas por uma arquitetura preparada para crescer.",
        'bullets' => ['Arquitetura de páginas', 'HTML semântico e dados estruturados', 'Conteúdos relacionados e links internos', 'Search Console e evolução contínua'],
        'visual' => asset('img/heroes/seo-hero.webp'),
    ],
    'ads' => [
        'label' => 'Anúncios', 'icon' => 'ads', 'href' => url('google-ads/'),
        'title' => 'Mídia paga para acelerar a exposição com intenção comercial',
        'text' => "Campanhas para {$contextLower} devem conectar busca, anúncio, página e atendimento, evitando volume sem potencial de negócio.",
        'bullets' => ['Google Ads e Meta Ads', 'Palavras e públicos com intenção', 'Landing pages coerentes com a campanha', 'Medição de contatos e conversões'],
        'visual' => asset('img/heroes/google-ads-hero.webp'),
    ],
    'content' => [
        'label' => 'Conteúdo', 'icon' => 'pen', 'href' => url('conteudos/'),
        'title' => 'Conteúdo que responde dúvidas e fortalece autoridade',
        'text' => "Criamos temas que ajudam o público de {$contextLower} a entender serviços, comparar opções e avançar com mais confiança.",
        'bullets' => ['Guias e perguntas frequentes', 'Conteúdo por serviço e problema', 'Apoio a SEO e campanhas', 'Atualização e expansão por dados reais'],
        'visual' => asset('img/solutions/content-visual.svg'),
    ],
    'brand' => [
        'label' => 'Marca', 'icon' => 'palette', 'href' => url('identidade-visual/'),
        'title' => 'Uma presença visual coerente aumenta reconhecimento e confiança',
        'text' => "Logo, cores, tipografia e aplicações ajudam {$contextLower} a parecer tão profissional no digital quanto no atendimento real.",
        'bullets' => ['Logotipo e versões', 'Paleta e tipografia', 'Aplicações digitais', 'Consistência entre site, anúncios e redes'],
        'visual' => asset('img/solutions/brand-visual.svg'),
    ],
];
if (!isset($solutionTabs[$solutionsActive])) {
    $solutionsActive = 'site';
}
?>
<section class="solution-switcher-wrap section-dark" data-reveal>
    <div class="container">
        <div class="solution-switcher">
            <div class="solution-switcher-head">
                <div>
                    <span class="eyebrow">Ecossistema Cotativa</span>
                    <h2>Escolha uma frente. Veja como ela trabalha pelo mesmo objetivo.</h2>
                </div>
                <p>As soluções podem ser contratadas separadamente ou combinadas conforme o momento e a necessidade de <?= e($solutionsContext) ?>.</p>
            </div>
            <div class="solution-tabs" role="tablist" aria-label="Soluções digitais">
                <?php foreach ($solutionTabs as $key => $tab): ?>
                    <button class="solution-tab<?= $key === $solutionsActive ? ' is-active' : '' ?>" type="button" role="tab" aria-selected="<?= $key === $solutionsActive ? 'true' : 'false' ?>" aria-controls="solution-panel-<?= e($key) ?>" id="solution-tab-<?= e($key) ?>" data-tab-target="<?= e($key) ?>">
                        <span class="solution-tab-icon"><?= icon($tab['icon']) ?></span>
                        <span><?= e($tab['label']) ?></span>
                    </button>
                <?php endforeach; ?>
            </div>
            <div class="solution-panels">
                <?php foreach ($solutionTabs as $key => $tab): ?>
                    <article class="solution-panel<?= $key === $solutionsActive ? ' is-active' : '' ?>" role="tabpanel" tabindex="0" id="solution-panel-<?= e($key) ?>" aria-labelledby="solution-tab-<?= e($key) ?>" data-tab-panel="<?= e($key) ?>"<?= $key === $solutionsActive ? '' : ' hidden' ?>>
                        <div class="solution-panel-copy">
                            <span class="solution-panel-kicker">Solução <?= e($tab['label']) ?></span>
                            <h3><?= e($tab['title']) ?></h3>
                            <p><?= e($tab['text']) ?></p>
                            <ul class="solution-bullets">
                                <?php foreach ($tab['bullets'] as $bullet): ?><li><?= icon('check') ?><span><?= e($bullet) ?></span></li><?php endforeach; ?>
                            </ul>
                            <a class="btn btn-primary" href="<?= e($tab['href']) ?>">Conhecer <?= e($tab['label']) ?> <?= icon('arrow','btn-icon') ?></a>
                        </div>
                        <div class="solution-panel-visual solution-panel-visual-image" aria-hidden="true">
                            <img src="<?= e($tab['visual']) ?>" alt="" loading="lazy" decoding="async">
                            <div class="solution-visual-overlay"></div>
                            <div class="solution-visual-caption">
                                <span class="solution-visual-icon"><?= icon($tab['icon']) ?></span>
                                <strong><?= e($tab['label']) ?></strong>
                                <small>Estrutura · Visibilidade · Conversão</small>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</section>
