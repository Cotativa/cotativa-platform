<?php

declare(strict_types=1);
$marketVisualCategory = $marketVisualCategory ?? null;
$marketVisualTitle = $marketVisualTitle ?? ($marketVisualCategory['name'] ?? 'Negócios');
$marketVisualIcon = $marketVisualCategory['icon'] ?? 'target';
$marketVisualPromise = $marketVisualCategory['promise'] ?? 'Estratégia · Visibilidade · Conversão';
?>
<div class="market-visual" aria-hidden="true" data-reveal>
    <?php if (!empty($marketVisualCategory['slug'])): ?><img class="market-visual-image" src="<?= e(asset('img/segmentos/'.$marketVisualCategory['slug'].'.svg')) ?>" alt="" loading="eager"><?php endif; ?>
    <div class="market-visual-grid"></div>
    <div class="market-visual-glow"></div>
    <span class="market-visual-icon"><?= icon($marketVisualIcon) ?></span>
    <div class="market-visual-copy">
        <small><?= e($marketVisualCategory['name'] ?? 'Soluções por segmento') ?></small>
        <strong><?= e($marketVisualTitle) ?></strong>
        <span><?= e($marketVisualPromise) ?></span>
    </div>
    <div class="market-visual-signal"><i></i><i></i><i></i><i></i><i></i></div>
</div>
