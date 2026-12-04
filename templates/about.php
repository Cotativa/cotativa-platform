<?php

declare(strict_types=1);
$page=['title'=>'Sobre a Cotativa | Tecnologia para Negócios','description'=>'Conheça a Cotativa e a proposta de unir desenvolvimento, SEO, Google, mídia e identidade em uma estrutura digital orientada ao negócio.','canonical'=>url('sobre/'),'breadcrumbs'=>[['name'=>'Início','url'=>url()],['name'=>'Sobre','url'=>url('sobre/')]]];
require __DIR__ . '/../includes/header.php';
?>
<section class="inner-hero section-dark"><div class="container narrow-left"><span class="eyebrow">Sobre a Cotativa</span><h1>Tecnologia para negócios que querem aparecer e crescer.</h1><p>A Cotativa nasce para integrar desenvolvimento, presença no Google, SEO, anúncios e identidade em uma estrutura clara, mensurável e evolutiva.</p></div></section>
<section class="section section-light"><div class="container feature-grid"><div><span class="eyebrow eyebrow-dark">Como pensamos</span><h2>Ferramenta só faz sentido quando resolve uma necessidade do negócio.</h2><p>Não começamos pela tecnologia ou pela plataforma. Primeiro entendemos como a empresa vende, quem procura o serviço e qual etapa digital precisa ser organizada.</p><p>Depois estruturamos o que for necessário: site, páginas, SEO, presença local, anúncios, identidade e mensuração.</p></div><div class="strategy-box"><img src="<?= e(asset('img/simbolo-cotativa.webp')) ?>" width="674" height="356" alt="Símbolo Cotativa"><h3>Visão, direção e crescimento.</h3><p>O falcão da marca representa visão estratégica e movimento para frente — exatamente o que buscamos entregar aos negócios que atendemos.</p></div></div></section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
