<?php

declare(strict_types=1);

require __DIR__.'/app/bootstrap.php';

if(PHP_SAPI!=='cli'){
    $requestPath=(string)(parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH)?:'');
    if(preg_match('#/(?:diagnostico-site\.php|diagnostico-site/index\.php)$#',$requestPath)){
        $target=url('diagnostico-site/');
        $query=(string)($_SERVER['QUERY_STRING']??'');
        if($query!=='') $target.='?'.$query;
        header('Location: '.$target,true,301);
        exit;
    }
}


$page=[
    'title'=>'Diagnóstico Gratuito de Site com IA | Cotativa',
    'description'=>'Analise gratuitamente SEO técnico, performance, segurança, acessibilidade, conversão e mensuração do seu site com o Cotativa Site Intelligence.',
    'canonical'=>url('diagnostico-site/'),
    'body_class'=>'diagnostic-public-page',
    'styles'=>['css/site-intelligence-public.css'],
    'schema'=>[
        '@context'=>'https://schema.org',
        '@type'=>'WebApplication',
        'name'=>'Cotativa Site Intelligence',
        'applicationCategory'=>'BusinessApplication',
        'operatingSystem'=>'Web',
        'url'=>url('diagnostico-site/'),
        'description'=>'Ferramenta pública da Cotativa para diagnóstico técnico e interpretação assistida por IA de sites.',
        'offers'=>[
            '@type'=>'Offer',
            'price'=>'0',
            'priceCurrency'=>'BRL',
        ],
        'provider'=>[
            '@type'=>'Organization',
            'name'=>'Cotativa',
            'url'=>url(),
        ],
    ],
];
$hideFinalCta=true;
require __DIR__.'/includes/header.php';
?>
<div data-si-public-app data-endpoint="<?= e(url('site-intelligence-api.php')) ?>">
<section class="si-public-hero">
    <div class="container si-public-hero-grid">
        <div class="si-public-copy">
            <div class="si-public-kicker"><i></i>Cotativa Site Intelligence</div>
            <h1>Seu site está preparado para <span>ser encontrado e gerar oportunidades?</span></h1>
            <p>Digite o endereço do seu site. O Cotativa Technical Engine rastreia a estrutura real, analisa SEO, performance, segurança, acessibilidade, conversão e mensuração — e a IA Cotativa organiza o que realmente merece prioridade.</p>

            <form class="si-public-form" data-si-start-form novalidate>
                <label class="sr-only" for="si-public-url">Endereço do seu site</label>
                <input id="si-public-url" type="url" name="url" inputmode="url" autocomplete="url" placeholder="https://suaempresa.com.br" required>
                <label class="si-hp" aria-hidden="true">Não preencha <input type="text" name="company_site" tabindex="-1" autocomplete="off"></label>
                <button type="submit">Analisar meu site</button>
            </form>
            <div class="si-public-error" data-si-start-error hidden></div>
            <div class="si-public-note">
                <span><b>✓</b> Análise gratuita</span>
                <span><b>✓</b> Sem instalar nada</span>
                <span><b>✓</b> Diagnóstico técnico real</span>
                <span><b>✓</b> IA entra somente após os dados serem coletados</span>
            </div>
        </div>

        <div class="si-public-visual" aria-hidden="true">
            <div class="si-public-radar">
                <span class="ring r1"></span><span class="ring r2"></span><span class="ring r3"></span><span class="ring r4"></span>
                <span class="si-public-radar-sweep"></span>
                <img class="si-public-radar-logo" src="<?= e(asset('img/simbolo-cotativa-claro.webp')) ?>" width="674" height="356" alt="">
            </div>
            <div class="si-public-float one"><small><i></i>Technical Engine</small><strong>Rastreamento real</strong></div>
            <div class="si-public-float two"><small><i></i>Cotativa Intelligence</small><strong>IA + priorização</strong></div>
            <div class="si-public-float three"><small><i></i>7 núcleos</small><strong>Um diagnóstico</strong></div>
        </div>
    </div>
</section>

<section class="si-public-workspace" data-si-workspace hidden>
    <div class="container si-workspace-shell">
        <div class="si-live-head">
            <div>
                <span class="eyebrow">ANÁLISE AO VIVO</span>
                <h2>Estamos analisando <span data-si-host>seu site</span>.</h2>
                <p>As barras abaixo acompanham etapas reais do motor técnico e da interpretação da Cotativa.</p>
            </div>
            <button class="si-new-scan" type="button" data-si-new-scan>Nova análise</button>
        </div>

        <div class="si-master">
            <div class="si-master-top">
                <div><span>Progresso total</span><strong data-si-total-stage>Preparando diagnóstico</strong></div>
                <b data-si-total-percent>1%</b>
            </div>
            <div class="si-master-track"><i data-si-total-bar style="width:1%"></i></div>
            <p class="si-master-message" data-si-total-message>Conectando o Cotativa Technical Engine…</p>
        </div>

        <div class="si-module-grid">
            <?php foreach ([
                ['infra','Infraestrutura & domínio','DNS, HTTPS, TLS e resposta'],
                ['architecture','Rastreamento & arquitetura','Páginas, links, sitemap e profundidade'],
                ['seo','SEO técnico','Titles, descriptions, H1, canonical e indexabilidade'],
                ['performance','Performance','Resposta, peso, cache e compressão'],
                ['security','Segurança & acessibilidade','Headers, TLS, estrutura, ALT e labels'],
                ['conversion','Conversão & mensuração','WhatsApp, formulários e sinais de Analytics/Ads'],
                ['ai','IA Cotativa','Prioridade, impacto e leitura comercial'],
            ] as $module): ?>
                <article class="si-module" data-si-module="<?= e($module[0]) ?>">
                    <div class="si-module-head">
                        <div><h3><?= e($module[1]) ?></h3><p><?= e($module[2]) ?></p></div>
                        <span class="si-module-state" data-si-module-state>Aguardando</span>
                    </div>
                    <div class="si-module-track"><i data-si-module-bar></i></div>
                    <div class="si-module-foot"><span>Processamento</span><b data-si-module-percent>0%</b></div>
                </article>
            <?php endforeach; ?>
        </div>

        <div class="si-live-grid">
            <div class="si-live-panel">
                <div class="si-live-panel-head"><span>Feed inteligente</span><b>LIVE</b></div>
                <div class="si-event-feed" data-si-feed>
                    <div class="si-event live"><i></i><span>Preparando o Cotativa Technical Engine…</span></div>
                </div>
            </div>
            <div class="si-live-panel">
                <div class="si-live-panel-head"><span>Leitura do diagnóstico</span><b>COTATIVA</b></div>
                <div class="si-metric-grid">
                    <div class="si-metric"><span>URLs processadas</span><strong data-si-metric-urls>0</strong><small>escopo seguro</small></div>
                    <div class="si-metric"><span>Sinais relevantes</span><strong data-si-metric-signals>—</strong><small>após consolidação</small></div>
                    <div class="si-metric ai"><span>Inteligência</span><strong data-si-metric-ai>Aguardando dados</strong><small>A IA só entra depois que o motor técnico tiver evidências reais.</small></div>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="si-public-result" data-si-result hidden>
    <div class="container si-result-shell">
        <div class="si-result-top">
            <article class="si-score-card">
                <small>Saúde Digital</small>
                <div class="si-score-ring" data-si-score-ring>
                    <div class="si-score-value"><strong data-si-score>0</strong><small>/100</small></div>
                </div>
                <small>Resultado consolidado</small>
            </article>

            <article class="si-ai-result">
                <span class="si-ai-result-badge"><i></i><span data-si-ai-badge>Cotativa Intelligence</span></span>
                <h2 data-si-ai-headline>Diagnóstico concluído</h2>
                <p data-si-ai-summary>Consolidamos os sinais técnicos mais importantes do seu site.</p>
                <div class="si-ai-priority"><span>Prioridade Cotativa</span><strong data-si-ai-priority>Organizando o próximo passo…</strong></div>
            </article>
        </div>

        <div class="si-result-score-grid">
            <article><span>SEO</span><strong data-si-score-seo>0</strong><small>/100</small></article>
            <article><span>Performance</span><strong data-si-score-performance>0</strong><small>/100</small></article>
            <article><span>Segurança</span><strong data-si-score-security>0</strong><small>/100</small></article>
            <article><span>Acessibilidade</span><strong data-si-score-accessibility>0</strong><small>/100</small></article>
            <article><span>Boas práticas</span><strong data-si-score-best-practices>0</strong><small>/100</small></article>
            <article><span>Conversão</span><strong data-si-score-conversion>0</strong><small>/100</small></article>
        </div>

        <div class="si-result-columns">
            <article class="si-result-panel">
                <h3>Oportunidades prioritárias</h3>
                <ul class="si-result-list" data-si-opportunities></ul>
                <div class="si-ai-priority"><span>Impacto no negócio</span><strong data-si-business-impact>Priorizando sinais…</strong></div>
            </article>
            <article class="si-result-panel">
                <h3>Pontos saudáveis</h3>
                <ul class="si-result-list" data-si-healthy></ul>
            </article>
        </div>

        <article class="si-result-panel">
            <h3>Achados do diagnóstico</h3>
            <div class="si-findings-public" data-si-findings></div>
        </article>

        <section class="si-unlock" data-si-unlock>
            <div class="si-unlock-grid">
                <div>
                    <span class="si-unlock-count" data-si-hidden-count>Diagnóstico completo disponível</span>
                    <h3>Seu diagnóstico está pronto. Descubra o melhor próximo passo para sua empresa.</h3>
                    <p>Informe seus dados e o segmento do negócio. Vamos liberar os achados e apresentar planos e serviços adequados às prioridades do seu site, com valores iniciais transparentes.</p>
                </div>
                <form class="si-lead-form" data-si-lead-form novalidate>
                    <label><span>Nome *</span><input type="text" name="name" maxlength="120" autocomplete="name" required></label>
                    <label><span>Empresa</span><input type="text" name="company" maxlength="160" autocomplete="organization"></label>
                    <label class="wide"><span>Segmento da empresa (opcional)</span><select name="sector">
                        <option value="" selected>Detectar automaticamente pelo site</option>
                        <option value="aquecimento">Aquecimento, energia e climatização</option>
                        <option value="construcao">Construção, obras e engenharia</option>
                        <option value="saude">Saúde, clínicas e bem-estar</option>
                        <option value="juridico">Advocacia e serviços jurídicos</option>
                        <option value="varejo">Comércio e e-commerce</option>
                        <option value="industria">Indústria e negócios B2B</option>
                        <option value="imobiliario">Imobiliário e serviços patrimoniais</option>
                        <option value="servicos">Serviços locais</option>
                        <option value="outros">Outro segmento</option>
                    </select></label>
                    <label><span>WhatsApp *</span><input type="tel" name="phone" maxlength="40" autocomplete="tel" required></label>
                    <label><span>E-mail *</span><input type="email" name="email" maxlength="180" autocomplete="email" required></label>
                    <label class="si-hp" aria-hidden="true">Não preencha <input type="text" name="company_site" tabindex="-1" autocomplete="off"></label>
                    <button type="submit">Ver meu plano personalizado →</button>
                    <div class="si-public-error wide" data-si-lead-error hidden></div>
                    <small>Usaremos seus dados para liberar a análise, personalizar a proposta inicial e permitir o contato comercial solicitado. <a href="<?= e(url('politica-de-privacidade/')) ?>" target="_blank" rel="noopener">Política de Privacidade</a>.</small>
                </form>
            </div>
        </section>

        <div class="si-unlocked-cta" data-si-unlocked>
            <div><strong>Diagnóstico completo liberado.</strong><span>Seu site e esta análise já foram vinculados ao atendimento da Cotativa.</span></div>
            <a class="btn btn-dark" href="<?= e(whatsapp_url('Olá, Cotativa! Acabei de fazer o diagnóstico do meu site e quero conversar sobre as prioridades encontradas.')) ?>" target="_blank" rel="noopener noreferrer"><?= icon('whatsapp','btn-icon') ?> Falar com a Cotativa</a>
        </div>
    </div>
</section>

<section class="si-public-explain">
    <div class="container">
        <div class="section-heading">
            <span class="eyebrow eyebrow-dark">O que o Site Intelligence analisa</span>
            <h2>Mais que uma nota: uma leitura técnica organizada para decisão.</h2>
            <p>O crawler encontra sinais. A Cotativa normaliza falsos positivos, cruza diferentes áreas do site e usa IA somente depois da coleta técnica para transformar dados em prioridades compreensíveis.</p>
        </div>
        <div class="si-explain-grid">
            <?php foreach ([
                ['01','SEO técnico','Titles, descriptions, headings, canonicals, indexabilidade e sinais que ajudam mecanismos de busca a entender o site.'],
                ['02','Estrutura','URLs, links, sitemap, redirects e a forma como as páginas se conectam.'],
                ['03','Performance','Tempo de resposta, peso, cache, compressão e outros sinais técnicos de entrega.'],
                ['04','Segurança','HTTPS, TLS e headers importantes para uma base digital mais consistente.'],
                ['05','Acessibilidade','ALT, labels, landmarks e estrutura que melhora a experiência para mais pessoas.'],
                ['06','Conversão','WhatsApp, formulários e sinais públicos de Analytics, Tag Manager, Ads e mensuração.'],
            ] as $item): ?>
                <article class="si-explain-card"><span><?= e($item[0]) ?></span><h3><?= e($item[1]) ?></h3><p><?= e($item[2]) ?></p></article>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="si-public-faq">
    <div class="container narrow">
        <div class="section-heading center">
            <span class="eyebrow eyebrow-dark">Dúvidas sobre o diagnóstico</span>
            <h2>O que acontece quando você analisa um site?</h2>
        </div>
        <div class="faq-list light-faq">
            <details><summary>A análise é realmente gratuita?</summary><p>Sim. O modo público usa um escopo limitado para manter o processamento controlado. Clientes da Cotativa podem receber diagnósticos mais amplos, histórico e reanálises.</p></details>
            <details><summary>A IA inventa o diagnóstico?</summary><p>Não. Primeiro o motor técnico coleta os sinais reais do site. A IA entra depois para organizar prioridades e traduzir o que foi encontrado. Quando não há evidência, a ferramenta não deve afirmar.</p></details>
            <details><summary>O diagnóstico altera meu site?</summary><p>Não. A ferramenta pública apenas lê recursos acessíveis na web e faz uma análise técnica limitada. Nenhuma correção é aplicada ao site analisado.</p></details>
            <details><summary>Por que nem todos os detalhes aparecem imediatamente?</summary><p>A versão pública mostra um resumo útil sem entregar uma consultoria completa. Ao solicitar o diagnóstico completo, mais achados são liberados e a análise entra no atendimento da Cotativa.</p></details>
        </div>
    </div>
</section>
</div>
<script src="<?= e(asset('js/site-intelligence-public.js')) ?>" defer></script>
<?php require __DIR__.'/includes/footer.php'; ?>
