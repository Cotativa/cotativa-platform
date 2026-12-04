<?php

declare(strict_types=1);

$page = [
    'title' => 'Cotativa | Sites, SEO, Google e Tecnologia para Negócios',
    'description' => 'Estrutura digital para empresas que querem aparecer, conquistar clientes e crescer: sites, Google Ads, SEO, Google Perfil da Empresa e identidade visual.',
    'canonical' => url(),
    'body_class' => 'home-page',
];
require __DIR__ . '/../includes/header.php';
$featuredServices = ['criacao-de-sites','google-ads','seo','google-perfil-da-empresa','meta-ads','identidade-visual'];
$featuredCats = array_slice($categories, 0, 12);
$featuredArticles = array_slice($articles, 0, 4, true);
?>
<section class="hero section-dark">
    <div class="container hero-grid">
        <div class="hero-copy">
            <span class="eyebrow">Tecnologia para negócios</span>
            <h1>Sua empresa precisa ser encontrada. <span>Nós criamos a estrutura para ela crescer.</span></h1>
            <p>Sites profissionais, Google, SEO, anúncios e identidade digital trabalhando juntos para transformar presença online em novas oportunidades.</p>
            <div class="hero-actions">
                <a class="btn btn-primary btn-lg" href="<?= e(whatsapp_url(whatsapp_interest_message('as soluções da Cotativa'))) ?>" target="_blank" rel="noopener noreferrer"><?= icon('whatsapp','btn-icon') ?> Quero conquistar mais clientes</a>
                <a class="btn btn-outline btn-lg" href="<?= e(url('diagnostico-site/')) ?>"><?= icon('gauge','btn-icon') ?> Diagnóstico gratuito com IA</a>
            </div>
            <div class="trust-row" aria-label="Pilares da Cotativa">
                <span><?= icon('check') ?> SEO desde a estrutura</span>
                <span><?= icon('check') ?> Responsivo</span>
                <span><?= icon('check') ?> Foco em conversão</span>
            </div>
        </div>
        <div class="hero-visual" aria-hidden="true">
            <div class="growth-orbit orbit-one"></div>
            <div class="growth-orbit orbit-two"></div>
            <div class="hero-panel">
                <img src="<?= e(asset('img/simbolo-cotativa-claro.webp')) ?>" width="674" height="356" alt="" fetchpriority="high">
                <p>Mais visibilidade.<br>Mais oportunidades.<br><strong>Mais crescimento.</strong></p>
                <div class="mini-chart"><span style="height:22%"></span><span style="height:34%"></span><span style="height:43%"></span><span style="height:58%"></span><span style="height:72%"></span><span style="height:91%"></span></div>
            </div>
        </div>
    </div>
</section>

<section class="problem-strip section-light">
    <div class="container problem-grid">
        <div class="problem-title">
            <span class="eyebrow eyebrow-dark">O problema</span>
            <h2>Ter uma boa empresa não basta se seus clientes não encontram você.</h2>
        </div>
        <div class="problem-items">
            <?php foreach ([['search','Não aparece bem no Google'],['monitor','Site antigo ou inexistente'],['chart','Poucos contatos pelo digital'],['megaphone','Anúncios sem estratégia'],['building','Presença digital desorganizada']] as $item): ?>
                <div class="problem-item"><?= icon($item[0]) ?><span><?= e($item[1]) ?></span></div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section section-dark services-section">
    <div class="container">
        <div class="section-heading center">
            <span class="eyebrow">Uma estrutura digital completa</span>
            <h2>Serviços que trabalham para o mesmo objetivo.</h2>
            <p>Não tratamos site, Google, SEO e anúncios como peças isoladas. A estrutura é pensada para gerar oportunidades para o seu negócio.</p>
        </div>
        <div class="service-grid">
            <?php foreach ($featuredServices as $slug): $service = $services[$slug]; ?>
                <a class="service-card" href="<?= e(url($slug . '/')) ?>">
                    <span class="service-icon"><?= icon($service['icon']) ?></span>
                    <h3><?= e($service['name']) ?></h3>
                    <p><?= e($service['description']) ?></p>
                    <span class="card-link">Conhecer <?= icon('arrow','small-icon') ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section process-section section-light">
    <div class="container">
        <div class="section-heading center">
            <span class="eyebrow eyebrow-dark">Método Cotativa</span>
            <h2>Estratégia, estrutura, visibilidade, conversão e crescimento.</h2>
        </div>
        <div class="process-grid">
            <?php foreach ([
                ['01','Estratégia','Entendemos o negócio, o cliente e as oportunidades antes de escolher a ferramenta.','target'],
                ['02','Estrutura','Organizamos site, páginas, tecnologia, identidade e mensuração.','code'],
                ['03','Visibilidade','SEO, Google e mídia ampliam a presença onde existe intenção.','search'],
                ['04','Conversão','A experiência orienta o visitante para contato, orçamento ou agendamento.','chart'],
                ['05','Crescimento','Acompanhamos dados e priorizamos melhorias com base no que acontece.','gauge'],
            ] as $step): ?>
                <article class="process-card">
                    <span class="step-number"><?= e($step[0]) ?></span>
                    <span class="process-icon"><?= icon($step[3]) ?></span>
                    <h3><?= e($step[1]) ?></h3>
                    <p><?= e($step[2]) ?></p>
                </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section section-dark segment-section">
    <div class="container">
        <div class="section-heading split-heading">
            <div><span class="eyebrow">Soluções por segmento</span><h2>Estratégias digitais feitas para o seu mercado.</h2></div>
            <p>A estrutura muda conforme a forma como cada cliente pesquisa, compara e contrata. Por isso, organizamos soluções por atividade e intenção comercial.</p>
        </div>
        <div class="category-grid">
            <?php foreach ($featuredCats as $cat): ?>
                <a class="category-chip" href="<?= e(url('segmentos/' . $cat['slug'] . '/')) ?>">
                    <span><?= e($cat['name']) ?></span><small><?= (int)$cat['count'] ?> segmentos</small>
                </a>
            <?php endforeach; ?>
        </div>
        <div class="center top-gap"><a class="btn btn-primary" href="<?= e(url('segmentos/')) ?>">Explorar todos os segmentos <?= icon('arrow','btn-icon') ?></a></div>
    </div>
</section>

<section class="section section-light website-feature">
    <div class="container feature-grid">
        <div class="feature-visual" aria-hidden="true">
            <div class="browser-frame">
                <div class="browser-bar"><span></span><span></span><span></span></div>
                <div class="browser-body">
                    <span class="mini-label">cotativa.com</span>
                    <strong>Sua empresa em outro nível.</strong>
                    <div class="wire-line w80"></div><div class="wire-line w55"></div>
                    <div class="wire-cards"><i></i><i></i><i></i></div>
                </div>
            </div>
            <div class="phone-frame"><span></span><strong>Mobile first</strong><i></i><i></i><i></i></div>
        </div>
        <div>
            <span class="eyebrow eyebrow-dark">Criação de sites</span>
            <h2>Sites desenvolvidos para trabalhar pela sua empresa.</h2>
            <p>Projetos modernos, organizados e preparados para crescer junto com a estratégia de aquisição de clientes.</p>
            <ul class="check-list two-cols">
                <?php foreach (['PHP moderno e seguro','SEO técnico desde a estrutura','Responsivo em todos os dispositivos','Alta performance e velocidade','Foco em conversão para WhatsApp','Código limpo e organizado'] as $item): ?>
                    <li><?= icon('check') ?> <?= e($item) ?></li>
                <?php endforeach; ?>
            </ul>
            <a class="btn btn-dark" href="<?= e(url('criacao-de-sites/')) ?>">Conhecer criação de sites <?= icon('arrow','btn-icon') ?></a>
        </div>
    </div>
</section>

<section class="section section-dark seo-band">
    <div class="container seo-grid">
        <div><span class="eyebrow">Google + SEO</span><h2>Apareça quando alguém estiver procurando o que sua empresa oferece.</h2></div>
        <?php foreach ([['ads','Google Ads','Anúncios de pesquisa orientados à intenção comercial.'],['search','SEO','Presença orgânica construída com arquitetura e conteúdo.'],['map-pin','SEO Local','Relevância regional para negócios com área de atendimento.'],['store','Google Perfil','Presença local organizada para Busca e Maps.']] as $item): ?>
            <div class="seo-item"><?= icon($item[0]) ?><h3><?= e($item[1]) ?></h3><p><?= e($item[2]) ?></p></div>
        <?php endforeach; ?>
    </div>
</section>

<section class="section section-light">
    <div class="container">
        <div class="section-heading center">
            <span class="eyebrow eyebrow-dark">Cases e metodologia</span>
            <h2>Projetos construídos com foco em resultado real.</h2>
            <p>Números só entram quando são comprovados. Enquanto os cases públicos são consolidados, mostramos a metodologia aplicada nos projetos.</p>
        </div>
        <div class="case-grid">
            <?php foreach ($cases as $case): ?>
                <article class="case-card"><span class="case-tag"><?= e($case['status']) ?></span><h3><?= e($case['title']) ?></h3><p><?= e($case['summary']) ?></p></article>
            <?php endforeach; ?>
        </div>
        <div class="center top-gap"><a class="btn btn-outline-dark" href="<?= e(url('cases/')) ?>">Ver cases e metodologia</a></div>
    </div>
</section>

<section class="section why-section section-dark">
    <div class="container">
        <div class="section-heading center"><span class="eyebrow">Por que Cotativa</span><h2>Estrutura para crescer sem improviso.</h2></div>
        <div class="why-grid">
            <?php foreach ([['code','Código próprio e tecnologia moderna'],['target','Estratégia integrada e personalizada'],['search','SEO desde a estrutura'],['chart','Mensuração e acompanhamento'],['gauge','Performance e experiência'],['shield','Boas práticas e organização']] as $item): ?>
                <div class="why-item"><?= icon($item[0]) ?><span><?= e($item[1]) ?></span></div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section section-light content-preview">
    <div class="container">
        <div class="section-heading split-heading dark-text">
            <div><span class="eyebrow eyebrow-dark">Conteúdo</span><h2>Aprenda a melhorar sua presença digital.</h2></div>
            <a class="text-link" href="<?= e(url('conteudos/')) ?>">Acessar central de conteúdo <?= icon('arrow','small-icon') ?></a>
        </div>
        <div class="article-grid">
            <?php foreach ($featuredArticles as $slug => $article): ?>
                <article class="article-card">
                    <span class="article-category"><?= e($article['category']) ?></span>
                    <h3><a href="<?= e(url('conteudos/' . $slug . '/')) ?>"><?= e($article['title']) ?></a></h3>
                    <p><?= e($article['description']) ?></p>
                    <span class="article-meta"><?= e($article['reading_time']) ?> de leitura</span>
                </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section section-dark faq-section">
    <div class="container narrow">
        <div class="section-heading center"><span class="eyebrow">Dúvidas frequentes</span><h2>Antes de começar, é normal ter perguntas.</h2></div>
        <div class="faq-list">
            <?php foreach ([
                ['Quanto custa criar um site?','O investimento depende do objetivo, quantidade e profundidade das páginas, design, conteúdo, integrações e estratégia. A proposta é definida depois de entender o projeto.'],
                ['Quanto preciso investir no Google Ads?','O orçamento depende do mercado, região, custo por clique e capacidade de atendimento. Não usamos um valor universal para todos os negócios.'],
                ['Quanto tempo leva para aparecer organicamente?','SEO é gradual e depende de concorrência, histórico do domínio, conteúdo, técnica e autoridade. A estrutura correta melhora as condições para crescer, mas não existe prazo garantido.'],
                ['A Cotativa atende qualquer segmento?','A arquitetura foi planejada para diferentes mercados. Antes de propor uma estratégia, avaliamos como o cliente daquele segmento pesquisa e contrata.'],
                ['Vocês fazem toda a estrutura digital?','Sim. O projeto pode combinar site, SEO, Google Perfil da Empresa, mídia paga, identidade e mensuração conforme a necessidade.'],
            ] as $faq): ?>
                <details><summary><?= e($faq[0]) ?></summary><p><?= e($faq[1]) ?></p></details>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
