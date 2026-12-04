<?php

declare(strict_types=1);
?>
<section class="section method-section section-light" data-reveal>
    <div class="container">
        <div class="section-heading center dark-text">
            <span class="eyebrow eyebrow-dark">Método Cotativa</span>
            <h2>Da presença digital ao crescimento em cinco etapas.</h2>
            <p>Não começamos escolhendo uma ferramenta. Primeiro entendemos como o cliente compra e depois estruturamos os canais para trabalhar juntos.</p>
        </div>
        <div class="method-grid">
            <?php foreach ([
                ['01','Estratégia','target','Entendemos o negócio, oferta, região, público e prioridade comercial.'],
                ['02','Estrutura','code','Organizamos site, páginas, conteúdo, marca e mensuração.'],
                ['03','Visibilidade','search','Construímos presença em Google, SEO, mídia e canais relevantes.'],
                ['04','Conversão','funnel','Reduzimos atrito entre descoberta, confiança e contato.'],
                ['05','Crescimento','chart','Acompanhamos dados, aprendemos com o mercado e evoluímos.'],
            ] as $step): ?>
                <article class="method-card">
                    <span class="method-number"><?= e($step[0]) ?></span>
                    <span class="method-icon"><?= icon($step[2]) ?></span>
                    <h3><?= e($step[1]) ?></h3>
                    <p><?= e($step[3]) ?></p>
                </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>
