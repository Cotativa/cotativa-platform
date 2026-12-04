<?php

declare(strict_types=1);

$page = [
    'title'=>'Radar Cotativa | Google, SEO, Sites e Crescimento Digital',
    'description'=>'Conteúdos práticos da Cotativa sobre Google, SEO, sites, anúncios, presença digital e crescimento para empresas.',
    'canonical'=>url('conteudos/'),
    'breadcrumbs'=>[['name'=>'Início','url'=>url()],['name'=>'Radar Cotativa','url'=>url('conteudos/')]],
];

$radarItems=[];
$radarGroups=[];
foreach($articles as $slug=>$article){
    if(!is_array($article)) continue;
    $article['_slug']=$slug;
    $cat=trim((string)($article['category']??'Em destaque'));
    if($cat==='') $cat='Em destaque';
    $radarItems[]=$article;
    $radarGroups[$cat][]=$article;
}
usort($radarItems,static fn(array $a,array $b):int=>strcmp((string)($b['date']??''),(string)($a['date']??'')));
$radarCategoryNames=array_keys($radarGroups);
usort($radarCategoryNames,static fn(string $a,string $b):int=>strnatcasecmp($a,$b));
$radarQuickCategories=$radarCategoryNames;
usort($radarQuickCategories,static function(string $a,string $b) use ($radarGroups): int {
    $countCompare=count($radarGroups[$b]??[])<=>count($radarGroups[$a]??[]);
    return $countCompare!==0?$countCompare:strnatcasecmp($a,$b);
});
$radarQuickCategories=array_slice($radarQuickCategories,0,6);
$radarCategoryCount=count($radarCategoryNames);
$featured=$radarItems[0]??null;

$coverUrl=static function(array $article): string {
    $raw=trim((string)($article['image']??$article['cover']??$article['hero_image']??''));
    if($raw==='') return '';
    if(preg_match('#^https?://#i',$raw)) return $raw;
    return url(ltrim($raw,'/'));
};

require __DIR__ . '/../includes/header.php';
?>
<main class="radar-page radar-ds-v1" data-radar-design-system="radar-ds-1">
  <section class="radar-hero">
    <div class="container radar-hero-grid">
      <div class="radar-hero-copy">
        <span class="eyebrow">RADAR COTATIVA</span>
        <h1>Ideias úteis para empresas que querem aparecer, vender e crescer.</h1>
        <p>Google, SEO, sites, anúncios e presença digital explicados de forma prática, com conteúdo organizado para levar você do problema à próxima ação.</p>
        <div class="radar-hero-actions">
          <a class="btn btn-primary" href="#radar-explorar">Explorar conteúdos</a>
          <a class="btn btn-ghost" href="<?=e(whatsapp_url(whatsapp_interest_message('o Radar Cotativa','entender onde minha empresa pode melhorar no digital')))?>" target="_blank" rel="noopener noreferrer">Quero um diagnóstico</a>
        </div>
      </div>
      <?php if($featured): $featuredCover=$coverUrl($featured); ?>
      <article class="radar-featured-card radar-card-illustration" data-radar-searchable
        data-radar-search-category="<?=e((string)($featured['category']??'Destaque'))?>"
        data-radar-search-title="<?=e((string)($featured['title']??''))?>"
        data-radar-search-description="<?=e(text_excerpt((string)($featured['description']??''),180))?>"
        data-radar-search-url="<?=e(url('conteudos/'.$featured['_slug'].'/'))?>">
        <?php if($featuredCover!==''):?><a class="radar-featured-media" href="<?=e(url('conteudos/'.$featured['_slug'].'/'))?>"><img src="<?=e($featuredCover)?>" alt="<?=e((string)$featured['title'])?>" loading="eager"></a><?php endif;?>
        <div class="radar-featured-body">
          <span class="radar-kicker"><?=e((string)($featured['category']??'Destaque'))?></span>
          <h2><a href="<?=e(url('conteudos/'.$featured['_slug'].'/'))?>"><?=e((string)$featured['title'])?></a></h2>
          <p><?=e((string)($featured['description']??''))?></p>
          <div class="radar-card-meta"><span><?=e((string)($featured['reading_time']??'Leitura rápida'))?></span><a href="<?=e(url('conteudos/'.$featured['_slug'].'/'))?>">Ler agora →</a></div>
        </div>
      </article>
      <?php endif;?>
    </div>
  </section>

  <section class="radar-topics" aria-label="Explorar temas e conteúdos do Radar" data-radar-topic-nav>
    <div class="container">
      <div class="radar-topic-toolbar">
        <label class="radar-topic-searchbox" for="radar-topic-search">
          <span class="sr-only">Buscar tema ou conteúdo no Radar</span>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m21 21-4.35-4.35m2.35-5.65a8 8 0 1 1-16 0 8 8 0 0 1 16 0Z"/></svg>
          <input id="radar-topic-search" type="search" placeholder="Buscar tema ou conteúdo..." autocomplete="off" data-radar-topic-search aria-controls="radar-topic-search-results">
          <button type="button" class="radar-topic-clear" data-radar-search-clear aria-label="Limpar busca" hidden>×</button>
        </label>
        <button type="button" class="radar-topic-toggle" data-radar-topic-toggle aria-expanded="false" aria-controls="radar-topic-directory">
          <span>Todos os temas</span><b><?=$radarCategoryCount?></b>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
        </button>
      </div>

      <div class="radar-topic-quick" aria-label="Temas em destaque">
        <?php foreach($radarQuickCategories as $cat): $id='radar-'.substr(hash('sha1',$cat),0,8); $catCount=count($radarGroups[$cat]??[]); ?>
          <a href="#<?=e($id)?>" data-radar-topic-link data-radar-topic-name="<?=e($cat)?>">
            <span><?=e($cat)?></span><small><?=$catCount?></small>
          </a>
        <?php endforeach;?>
      </div>

      <div class="radar-topic-search-results" id="radar-topic-search-results" data-radar-search-results hidden aria-live="polite">
        <div class="radar-topic-result-head"><strong>Resultados da busca</strong><span data-radar-result-count></span></div>
        <div class="radar-topic-result-list" data-radar-search-list></div>
        <p class="radar-topic-empty" data-radar-search-empty hidden>Nenhum tema ou conteúdo encontrado. Tente outro termo.</p>
      </div>

      <div class="radar-topic-directory" id="radar-topic-directory" data-radar-topic-directory hidden>
        <div class="radar-topic-directory-head">
          <div><strong>Todos os temas</strong><span>Uma visão organizada que pode crescer junto com o Radar.</span></div>
          <small><?=$radarCategoryCount?> tema<?=$radarCategoryCount===1?'':'s'?></small>
        </div>
        <div class="radar-topic-directory-grid">
          <?php foreach($radarCategoryNames as $cat): $id='radar-'.substr(hash('sha1',$cat),0,8); $catCount=count($radarGroups[$cat]??[]); ?>
          <a href="#<?=e($id)?>" data-radar-directory-item data-radar-topic-name="<?=e($cat)?>">
            <span><?=e($cat)?></span>
            <small><?=$catCount?> conteúdo<?=$catCount===1?'':'s'?></small>
            <b>Ver trilha →</b>
          </a>
          <?php endforeach;?>
        </div>
      </div>
    </div>
  </section>

  <section class="section section-light" id="radar-explorar">
    <div class="container">
      <div class="radar-section-head">
        <div><span class="eyebrow">ÚLTIMAS PUBLICAÇÕES</span><h2>Novidades do Radar</h2></div>
        <p>Conteúdos recentes, organizados para você encontrar rápido o que precisa.</p>
      </div>
      <div class="radar-card-grid">
        <?php foreach(array_slice($radarItems,0,6) as $article): $cover=$coverUrl($article); ?>
        <article class="radar-card radar-card-illustration" data-radar-searchable
          data-radar-search-category="<?=e((string)($article['category']??'Radar'))?>"
          data-radar-search-title="<?=e((string)($article['title']??''))?>"
          data-radar-search-description="<?=e(text_excerpt((string)($article['description']??''),180))?>"
          data-radar-search-url="<?=e(url('conteudos/'.$article['_slug'].'/'))?>">
          <?php if($cover!==''):?><a class="radar-card-media" href="<?=e(url('conteudos/'.$article['_slug'].'/'))?>"><img src="<?=e($cover)?>" alt="<?=e((string)$article['title'])?>" loading="lazy"></a><?php else:?><a class="radar-card-media radar-card-fallback" href="<?=e(url('conteudos/'.$article['_slug'].'/'))?>"><span>RADAR COTATIVA</span><strong><?=e((string)($article['category']??'Insights'))?></strong><i></i></a><?php endif;?>
          <div class="radar-card-body">
            <span class="radar-kicker"><?=e((string)($article['category']??'Radar'))?></span>
            <h3><a href="<?=e(url('conteudos/'.$article['_slug'].'/'))?>"><?=e((string)$article['title'])?></a></h3>
            <p><?=e(text_excerpt((string)($article['description']??''),128))?></p>
            <div class="radar-card-meta"><span><?=e((string)($article['reading_time']??'Leitura rápida'))?></span><a href="<?=e(url('conteudos/'.$article['_slug'].'/'))?>">Abrir →</a></div>
          </div>
        </article>
        <?php endforeach;?>
      </div>
    </div>
  </section>

  <?php foreach($radarGroups as $cat=>$items): if(!$items) continue; $sectionId='radar-'.substr(hash('sha1',$cat),0,8); ?>
  <section class="section radar-rail-section" id="<?=e($sectionId)?>">
    <div class="container">
      <div class="radar-section-head">
        <div><span class="eyebrow">TRILHA</span><h2><?=e($cat)?></h2></div>
        <div class="radar-rail-controls" aria-label="Navegar em <?=e($cat)?>">
          <button type="button" data-radar-prev aria-label="Anterior">←</button>
          <button type="button" data-radar-next aria-label="Próximo">→</button>
        </div>
      </div>
      <div class="radar-rail" data-radar-rail>
        <?php foreach($items as $article): $cover=$coverUrl($article); ?>
        <article class="radar-mini-card radar-card-illustration" data-radar-searchable
            data-radar-search-category="<?=e($cat)?>"
            data-radar-search-title="<?=e((string)($article['title']??''))?>"
            data-radar-search-description="<?=e(text_excerpt((string)($article['description']??''),180))?>"
            data-radar-search-url="<?=e(url('conteudos/'.$article['_slug'].'/'))?>">
          <?php if($cover!==''):?><a class="radar-mini-media" href="<?=e(url('conteudos/'.$article['_slug'].'/'))?>"><img src="<?=e($cover)?>" alt="<?=e((string)$article['title'])?>" loading="lazy"></a><?php else:?><a class="radar-mini-media radar-mini-fallback" href="<?=e(url('conteudos/'.$article['_slug'].'/'))?>"><span>RADAR</span><i></i></a><?php endif;?>
          <div>
            <span class="radar-kicker"><?=e($cat)?></span>
            <h3><a href="<?=e(url('conteudos/'.$article['_slug'].'/'))?>"><?=e((string)$article['title'])?></a></h3>
            <p><?=e(text_excerpt((string)($article['description']??''),105))?></p>
            <a class="radar-mini-link" href="<?=e(url('conteudos/'.$article['_slug'].'/'))?>">Continuar lendo →</a>
          </div>
        </article>
        <?php endforeach;?>
      </div>
    </div>
  </section>
  <?php endforeach;?>

  <section class="section radar-value-section">
    <div class="container radar-value-grid">
      <div><span class="eyebrow">RADAR COTATIVA</span><h2>Não é conteúdo por volume. É conteúdo com propósito.</h2><p>Cada publicação é pensada para responder uma dúvida real, conectar assuntos relacionados e ajudar empresas a tomar decisões digitais melhores.</p></div>
      <a class="btn btn-primary" href="<?=e(whatsapp_url(whatsapp_interest_message('uma análise da presença digital da minha empresa','identificar prioridades e oportunidades de crescimento')))?>" target="_blank" rel="noopener noreferrer">Analisar minha empresa</a>
    </div>
  </section>
</main>
<?php require __DIR__ . '/../includes/footer.php'; ?>
