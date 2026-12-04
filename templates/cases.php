<?php

declare(strict_types=1);
$page=['title'=>'Cases e Metodologia | Cotativa','description'=>'Conheça como a Cotativa estrutura projetos de site, SEO, Google e aquisição digital. Resultados numéricos só são publicados quando comprovados.','canonical'=>url('cases/'),'breadcrumbs'=>[['name'=>'Início','url'=>url()],['name'=>'Cases','url'=>url('cases/')]]];
require __DIR__ . '/../includes/header.php';
?>
<section class="inner-hero section-dark"><div class="container narrow-left"><span class="eyebrow">Cases</span><h1>Projetos reais, sem números inventados.</h1><p>Esta área foi preparada para receber estudos de caso com contexto, trabalho realizado e resultados comprovados. Enquanto isso, mostramos a metodologia aplicada.</p></div></section>
<section class="section section-light"><div class="container"><div class="case-grid"><?php foreach($cases as $case): ?><article class="case-card"><span class="case-tag"><?= e($case['status']) ?></span><h2><?= e($case['title']) ?></h2><p><?= e($case['summary']) ?></p></article><?php endforeach; ?></div></div></section>
<section class="section section-dark"><div class="container narrow content-block"><span class="eyebrow">Padrão de publicação</span><h2>O que um case público deverá mostrar.</h2><ul class="check-list"><li><?= icon('check') ?> Situação inicial e objetivo do projeto</li><li><?= icon('check') ?> Estrutura, páginas e canais trabalhados</li><li><?= icon('check') ?> Período analisado e fonte dos dados</li><li><?= icon('check') ?> Resultados com contexto, sem promessas genéricas</li></ul></div></section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
