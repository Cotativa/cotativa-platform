<?php

declare(strict_types=1);

$coverRaw=trim((string)($article['image']??$article['cover']??$article['hero_image']??''));
$cover=$coverRaw!==''?(preg_match('#^https?://#i',$coverRaw)?$coverRaw:url(ltrim($coverRaw,'/'))):'';
$blocks=array_values(array_filter((array)($article['content']??[]),static fn($b)=>is_array($b)&&trim((string)($b['h2']??''))!==''&&trim((string)($b['p']??''))!==''));
$faq=array_values(array_filter((array)($article['faq']??[]),static fn($b)=>is_array($b)&&trim((string)($b['h2']??$b['q']??''))!==''));
$category=(string)($article['category']??'Radar Cotativa');
$reading=(string)($article['reading_time']??'Leitura rápida');

$page = [
    'title'=>$article['title'].' | Radar Cotativa',
    'description'=>$article['description'],
    'canonical'=>url('conteudos/'.$slug.'/'),
    'og_type'=>'article',
    'og_image'=>$cover!==''?$cover:asset('img/logo-cotativa.png'),
    'body_class'=>'radar-experience-body',
    'breadcrumbs'=>[
        ['name'=>'Início','url'=>url()],
        ['name'=>'Radar Cotativa','url'=>url('conteudos/')],
        ['name'=>$article['title'],'url'=>url('conteudos/'.$slug.'/')],
    ],
    'schema'=>[
        '@context'=>'https://schema.org','@type'=>'Article','headline'=>$article['title'],
        'description'=>$article['description'],'datePublished'=>$article['date'],'dateModified'=>$article['date'],
        'author'=>['@type'=>'Organization','name'=>'Cotativa'],'publisher'=>['@id'=>url('#organization')],
        'mainEntityOfPage'=>url('conteudos/'.$slug.'/'),
    ],
];

$related=[];
foreach($articles as $relatedSlug=>$candidate){
    if($relatedSlug===$slug || !is_array($candidate)) continue;
    $same=(string)($candidate['category']??'')===$category;
    $related[]=['slug'=>$relatedSlug,'article'=>$candidate,'same'=>$same?1:0];
}
usort($related,static function(array $a,array $b):int{
    if($a['same']!==$b['same']) return $b['same']<=>$a['same'];
    return strcmp((string)($b['article']['date']??''),(string)($a['article']['date']??''));
});
$related=array_slice($related,0,8);

$firstBlock=$blocks[0]??null;
$keyCards=array_slice($blocks,1,3);
$remaining=array_slice($blocks,4);
$internalImages=array_values(array_filter((array)($article['internal_images']??[]),static function($item){
    if(is_string($item)) return trim($item)!=='';
    return is_array($item)&&trim((string)($item['src']??$item['url']??''))!=='';
}));
$internalImageUrl=static function($item): string {
    $raw=is_string($item)?trim($item):trim((string)($item['src']??$item['url']??''));
    if($raw==='') return '';
    if(preg_match('#^https?://#i',$raw)) return $raw;
    return url(ltrim($raw,'/'));
};
$internalImageAlt=static function($item,string $fallback): string {
    return is_array($item)&&trim((string)($item['alt']??''))!==''?trim((string)$item['alt']):$fallback;
};
$internalImageCaption=static function($item): string {
    return is_array($item)?trim((string)($item['caption']??'')):'';
};

require __DIR__ . '/../includes/header.php';
?>
<article class="radar-story radar-ds-v1" data-radar-story data-radar-design-system="radar-ds-1">
  <div class="radar-story-progress" aria-hidden="true"><i data-radar-story-progress></i></div>

  <header class="radar-story-hero">
    <div class="container radar-story-hero-grid">
      <div class="radar-story-copy" data-radar-reveal>
        <a class="radar-back-link" href="<?=e(url('conteudos/'))?>">← Radar Cotativa</a>
        <span class="radar-story-kicker"><?=e($category)?></span>
        <h1><?=e((string)$article['title'])?></h1>
        <p class="radar-story-lead"><?=e((string)$article['description'])?></p>
        <div class="radar-story-meta">
          <span><?=e(date('d/m/Y',strtotime((string)$article['date'])))?></span>
          <span><?=e($reading)?> de leitura</span>
          <span>Conteúdo Cotativa</span>
        </div>
        <div class="radar-story-actions">
          <a class="btn btn-primary" href="#radar-conteudo">Explorar</a>
          <a class="btn btn-ghost" href="<?=e(whatsapp_url(whatsapp_interest_message('o tema “'.$article['title'].'”','entender como aplicar isso no meu negócio')))?>" target="_blank" rel="noopener noreferrer">Falar com a Cotativa</a>
        </div>
      </div>

      <div class="radar-story-visual" data-radar-reveal>
        <?php if($cover!==''):?>
          <figure class="radar-story-cover"><img src="<?=e($cover)?>" alt="<?=e((string)$article['title'])?>" loading="eager"></figure>
        <?php else:?>
          <div class="radar-story-art" role="img" aria-label="Identidade visual Radar Cotativa">
            <span>RADAR COTATIVA</span><strong><?=e($category)?></strong><i></i><b></b>
          </div>
        <?php endif;?>
      </div>
    </div>
  </header>

  <main id="radar-conteudo" class="radar-story-main">
    <?php if($firstBlock):?>
    <section class="radar-scene radar-scene-intro">
      <div class="container radar-scene-grid">
        <div class="radar-scene-label" data-radar-reveal><span>01</span><small>O ponto central</small></div>
        <div class="radar-scene-copy" data-radar-reveal>
          <h2><?=e((string)$firstBlock['h2'])?></h2>
          <p><?=e((string)$firstBlock['p'])?></p>
        </div>
      </div>
    </section>
    <?php endif;?>

    <?php $primaryInternalImage=$internalImages[0]??null; $primaryInternalImageUrl=$primaryInternalImage!==null?$internalImageUrl($primaryInternalImage):''; ?>
    <?php if($primaryInternalImageUrl!==''):?>
    <section class="radar-scene radar-editorial-media-scene">
      <div class="container">
        <figure class="radar-real-media radar-editorial-media" data-radar-reveal>
          <img src="<?=e($primaryInternalImageUrl)?>" alt="<?=e($internalImageAlt($primaryInternalImage,(string)$article['title'].' — contexto editorial'))?>" width="1200" height="800" loading="lazy">
          <?php $primaryCaption=$internalImageCaption($primaryInternalImage); if($primaryCaption!==''):?><figcaption><?=e($primaryCaption)?></figcaption><?php endif;?>
        </figure>
      </div>
    </section>
    <?php endif;?>

    <?php if($keyCards):?>
    <section class="radar-scene radar-scene-dark">
      <div class="container">
        <div class="radar-scene-heading" data-radar-reveal>
          <span class="eyebrow">SINAIS PARA OBSERVAR</span>
          <h2>Onde a oportunidade costuma aparecer.</h2>
        </div>
        <div class="radar-insight-grid">
          <?php foreach($keyCards as $i=>$block):?>
          <article class="radar-insight-card" data-radar-reveal>
            <span><?=str_pad((string)($i+1),2,'0',STR_PAD_LEFT)?></span>
            <h3><?=e((string)$block['h2'])?></h3>
            <p><?=e((string)$block['p'])?></p>
          </article>
          <?php endforeach;?>
        </div>
      </div>
    </section>
    <?php endif;?>

    <?php if($remaining):?>
      <?php foreach($remaining as $i=>$block): $reverse=$i%2===1; ?>
      <section class="radar-scene radar-scene-feature <?=$reverse?'is-reverse':''?>">
        <div class="container radar-feature-grid">
          <div class="radar-feature-copy" data-radar-reveal>
            <span class="radar-story-kicker"><?=e($category)?></span>
            <h2><?=e((string)$block['h2'])?></h2>
            <p><?=e((string)$block['p'])?></p>
          </div>
          <?php $sceneImage=$internalImages[$i+1]??null; $sceneImageUrl=$sceneImage!==null?$internalImageUrl($sceneImage):''; ?>
          <?php if($sceneImageUrl!==''):?>
          <figure class="radar-feature-visual radar-real-media" data-radar-reveal>
            <img src="<?=e($sceneImageUrl)?>" alt="<?=e($internalImageAlt($sceneImage,(string)$block['h2']))?>" width="1200" height="800" loading="lazy">
            <?php $caption=$internalImageCaption($sceneImage); if($caption!==''):?><figcaption><?=e($caption)?></figcaption><?php endif;?>
          </figure>
          <?php else:?>
          <div class="radar-feature-visual radar-feature-placeholder" data-radar-reveal aria-hidden="true">
            <div class="radar-feature-orbit"><i></i><i></i><b></b></div>
            <span><?=e(text_excerpt((string)$block['h2'],52))?></span>
          </div>
          <?php endif;?>
        </div>
      </section>
      <?php endforeach;?>
    <?php endif;?>

    <section class="radar-scene radar-conversion-scene">
      <div class="container radar-conversion-card" data-radar-reveal>
        <div>
          <span class="eyebrow">PRÓXIMO PASSO</span>
          <h2>Seu site pode comunicar melhor e conduzir melhor.</h2>
          <p>A Cotativa conecta presença digital, conteúdo, Google e conversão em uma estrutura coerente com o objetivo do negócio.</p>
        </div>
        <a class="btn btn-light btn-lg" href="<?=e(whatsapp_url(whatsapp_interest_message('uma análise baseada no conteúdo “'.$article['title'].'”','identificar onde minha presença digital pode evoluir')))?>" target="_blank" rel="noopener noreferrer">Quero analisar meu negócio</a>
      </div>
    </section>

    <?php if($faq):?>
    <section class="radar-scene radar-faq-scene">
      <div class="container radar-faq-grid">
        <div class="radar-scene-heading" data-radar-reveal>
          <span class="eyebrow">PERGUNTAS IMPORTANTES</span>
          <h2>Antes de tomar uma decisão.</h2>
        </div>
        <div class="radar-faq-list" data-radar-reveal>
          <?php foreach($faq as $item): $q=(string)($item['h2']??$item['q']??''); $a=(string)($item['p']??$item['a']??''); ?>
          <details><summary><?=e($q)?><span>+</span></summary><p><?=e($a)?></p></details>
          <?php endforeach;?>
        </div>
      </div>
    </section>
    <?php endif;?>

    <?php if($related):?>
    <section class="radar-scene radar-related-section">
      <div class="container">
        <div class="radar-section-head" data-radar-reveal>
          <div><span class="eyebrow">CONTINUE EXPLORANDO</span><h2>Próximos caminhos no Radar</h2></div>
          <div class="radar-rail-controls">
            <button type="button" data-radar-prev aria-label="Anterior">←</button>
            <button type="button" data-radar-next aria-label="Próximo">→</button>
          </div>
        </div>
        <div class="radar-rail radar-related-rail" data-radar-rail>
          <?php foreach($related as $item): $candidate=$item['article']; $candidateCover=trim((string)($candidate['image']??$candidate['cover']??$candidate['hero_image']??'')); $candidateCover=$candidateCover!==''?(preg_match('#^https?://#i',$candidateCover)?$candidateCover:url(ltrim($candidateCover,'/'))):'';?>
          <article class="radar-mini-card" data-radar-reveal>
            <?php if($candidateCover!==''):?><a class="radar-mini-media" href="<?=e(url('conteudos/'.$item['slug'].'/'))?>"><img src="<?=e($candidateCover)?>" alt="<?=e((string)$candidate['title'])?>" loading="lazy"></a><?php else:?><a class="radar-mini-media radar-mini-fallback" href="<?=e(url('conteudos/'.$item['slug'].'/'))?>"><span>RADAR</span><i></i></a><?php endif;?>
            <div>
              <span class="radar-kicker"><?=e((string)($candidate['category']??'Radar'))?></span>
              <h3><a href="<?=e(url('conteudos/'.$item['slug'].'/'))?>"><?=e((string)$candidate['title'])?></a></h3>
              <p><?=e(text_excerpt((string)($candidate['description']??''),105))?></p>
              <a class="radar-mini-link" href="<?=e(url('conteudos/'.$item['slug'].'/'))?>">Explorar →</a>
            </div>
          </article>
          <?php endforeach;?>
        </div>
      </div>
    </section>
    <?php endif;?>
  </main>
</article>
<?php require __DIR__ . '/../includes/footer.php'; ?>
