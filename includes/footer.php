<?php

declare(strict_types=1);
?>
</main>
<?php if (empty($hideFinalCta)): ?>
<section class="final-cta">
    <div class="container final-cta-inner">
        <div>
            <span class="eyebrow">Próximo passo</span>
            <h2>Seu próximo cliente pode estar procurando sua empresa agora.</h2>
            <p>Vamos organizar sua presença digital para sua empresa aparecer, transmitir confiança e gerar novas oportunidades.</p>
        </div>
        <a class="btn btn-light btn-lg" href="<?= e(whatsapp_url()) ?>" target="_blank" rel="noopener noreferrer"><?= icon('whatsapp','btn-icon') ?> Falar no WhatsApp</a>
    </div>
</section>
<?php endif; ?>
<footer class="site-footer">
    <div class="container footer-grid">
        <div class="footer-brand">
            <picture>
                <source srcset="<?= e(asset('img/logo-cotativa-horizontal-claro.webp')) ?>" type="image/webp">
                <img loading="lazy" src="<?= e(asset('img/logo-cotativa-horizontal-claro.png')) ?>" width="463" height="105" alt="Cotativa — Tecnologia para Negócios">
            </picture>
            <p>Sites, Google, SEO, anúncios e identidade digital trabalhando para o crescimento do seu negócio.</p>
        </div>
        <div>
            <h2 class="footer-title">Navegação</h2>
            <a href="<?= e(url('solucoes/')) ?>">Soluções</a>
            <a href="<?= e(url('segmentos/')) ?>">Segmentos</a>
            <a href="<?= e(url('conteudos/')) ?>">Radar Cotativa</a>
            <a href="<?= e(url('cases/')) ?>">Cases</a>
        </div>
        <div>
            <h2 class="footer-title">Empresa</h2>
            <a href="<?= e(url('sobre/')) ?>">Sobre</a>
            <a href="<?= e(url('diagnostico-site/')) ?>">Diagnóstico de Site com IA</a>
            <a href="<?= e(url('contato/')) ?>">Contato</a>
            <a href="<?= e(url('politica-de-privacidade/')) ?>">Privacidade</a>
            <a href="<?= e(url('termos-de-uso/')) ?>">Termos</a>
        </div>
        <div>
            <h2 class="footer-title">Contato</h2>
            <a href="<?= e(whatsapp_url()) ?>" target="_blank" rel="noopener noreferrer"><?= e($config['phone_display']) ?></a>
            <a href="mailto:<?= e($config['email']) ?>"><?= e($config['email']) ?></a>
            <span>Atendimento digital para empresas e negócios.</span>
        </div>
    </div>
    <div class="container footer-bottom">
        <span>© <?= date('Y') ?> Cotativa. Todos os direitos reservados.</span>
        <span>PHP moderno · SEO técnico · Performance</span>
    </div>
</footer>
<a class="whatsapp-float" href="<?= e(whatsapp_url()) ?>" target="_blank" rel="noopener noreferrer" aria-label="Falar com a Cotativa pelo WhatsApp"><?= icon('whatsapp','float-icon') ?></a>
<?php if((bool)runtime_setting('cot_interest_tracking_enabled',true)):?>
<script src="<?= e(asset('js/interest.js')) ?>" defer></script>
<?php endif;?>
<script src="<?= e(asset('js/app.js')) ?>" defer></script>
</body>
</html>
