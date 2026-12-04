<?php

declare(strict_types=1);
$page=['title'=>$legalTitle.' | Cotativa','description'=>$legalDescription,'canonical'=>url($legalSlug.'/'),'breadcrumbs'=>[['name'=>'Início','url'=>url()],['name'=>$legalTitle,'url'=>url($legalSlug.'/')]]];
require __DIR__ . '/../includes/header.php';
?>
<section class="inner-hero section-dark"><div class="container narrow-left"><span class="eyebrow">Informações legais</span><h1><?= e($legalTitle) ?></h1><p><?= e($legalDescription) ?></p></div></section>
<section class="section section-white"><div class="container article-width prose"><?php foreach($legalSections as $section): ?><section><h2><?= e($section['title']) ?></h2><p><?= e($section['text']) ?></p></section><?php endforeach; ?></div></section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
