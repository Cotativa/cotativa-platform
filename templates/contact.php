<?php

declare(strict_types=1);
$formErrors = $formErrors ?? [];
$formData = $formData ?? ['name'=>'','company'=>'','phone'=>'','email'=>'','service'=>'','website'=>'','message'=>''];
$formSuccess = $formSuccess ?? (($_GET['status'] ?? '') === 'success');
$page=[
    'title'=>'Contato | Cotativa',
    'description'=>'Fale com a Cotativa sobre desenvolvimento de sites, SEO, Google Ads, presença digital e identidade visual.',
    'canonical'=>url('contato/'),
    'breadcrumbs'=>[['name'=>'Início','url'=>url()],['name'=>'Contato','url'=>url('contato/')]],
];
require __DIR__ . '/../includes/header.php';
?>
<section class="inner-hero section-dark contact-hero">
    <div class="container premium-market-grid">
        <div data-reveal>
            <span class="eyebrow">Contato</span>
            <h1>Conte o que sua empresa precisa melhorar no digital.</h1>
            <p class="hero-lead">Você não precisa saber qual serviço contratar. Conte o cenário, a prioridade e o que espera melhorar. A Cotativa organiza o próximo passo.</p>
            <div class="contact-direct-list">
                <a href="<?= e(whatsapp_url()) ?>" target="_blank" rel="noopener noreferrer"><?= icon('whatsapp') ?><span><small>WhatsApp</small><strong><?= e($config['phone_display']) ?></strong></span></a>
                <a href="mailto:<?= e($config['email']) ?>"><?= icon('pen') ?><span><small>E-mail</small><strong><?= e($config['email']) ?></strong></span></a>
            </div>
        </div>
        <div class="contact-hero-card" data-reveal>
            <span><?= icon('target','service-orbit-icon') ?></span>
            <strong>Primeiro entendemos.</strong>
            <p>Depois indicamos a combinação de site, Google, SEO, anúncios e marca que faça sentido para o momento da empresa.</p>
        </div>
    </div>
</section>

<section class="section section-light">
    <div class="container contact-form-layout">
        <div class="contact-form-intro" data-reveal>
            <span class="eyebrow eyebrow-dark">Vamos conversar</span>
            <h2>Fale um pouco sobre o seu projeto.</h2>
            <p>O formulário envia os dados diretamente para <strong><?= e($config['email']) ?></strong>. Campos marcados com * são obrigatórios.</p>
            <ul class="check-list">
                <li><?= icon('check') ?> Site, SEO, Google Ads e presença local</li>
                <li><?= icon('check') ?> Identidade visual e logotipo</li>
                <li><?= icon('check') ?> Projetos completos ou necessidades específicas</li>
                <li><?= icon('check') ?> Atendimento direto com Victor Pelegrini</li>
            </ul>
        </div>

        <div class="contact-form-card" data-reveal>
            <?php if ($formSuccess): ?>
                <div class="form-notice success" role="status"><strong>Mensagem enviada.</strong><span>Recebemos seus dados. Se preferir agilizar, você também pode falar pelo WhatsApp.</span></div>
            <?php endif; ?>
            <?php if ($formErrors): ?>
                <div class="form-notice error" role="alert"><strong>Revise o formulário.</strong><ul><?php foreach($formErrors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>

            <form class="contact-form" action="<?= e(url('contato/')) ?>" method="post" novalidate>
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <div class="hp-field" aria-hidden="true"><label>Não preencha este campo <input type="text" name="company_site" tabindex="-1" autocomplete="off"></label></div>

                <div class="form-grid two">
                    <label><span>Nome *</span><input type="text" name="name" maxlength="120" autocomplete="name" required value="<?= e($formData['name']) ?>"></label>
                    <label><span>Empresa</span><input type="text" name="company" maxlength="160" autocomplete="organization" value="<?= e($formData['company']) ?>"></label>
                </div>
                <div class="form-grid two">
                    <label><span>WhatsApp *</span><input type="tel" name="phone" maxlength="40" autocomplete="tel" required inputmode="tel" value="<?= e($formData['phone']) ?>"></label>
                    <label><span>E-mail *</span><input type="email" name="email" maxlength="180" autocomplete="email" required value="<?= e($formData['email']) ?>"></label>
                </div>
                <div class="form-grid two">
                    <label><span>Qual serviço você procura? *</span><select name="service" required><option value="">Selecione</option><?php foreach(['Criação de Site','Google Ads','SEO / SEO Local','Google Perfil da Empresa','Meta Ads','Identidade Visual / Logotipo','Manutenção / Otimização','Projeto completo','Ainda não sei'] as $option): ?><option value="<?= e($option) ?>"<?= $formData['service']===$option?' selected':'' ?>><?= e($option) ?></option><?php endforeach; ?></select></label>
                    <label><span>Site atual</span><input type="url" name="website" maxlength="220" placeholder="https://" value="<?= e($formData['website']) ?>"></label>
                </div>
                <label><span>Mensagem *</span><textarea name="message" rows="7" maxlength="3000" required placeholder="Conte o que sua empresa faz, onde atende e o que você gostaria de melhorar."><?= e($formData['message']) ?></textarea></label>
                <div class="form-submit-row">
                    <button class="btn btn-primary btn-lg" type="submit">Quero falar sobre meu projeto <?= icon('arrow','btn-icon') ?></button>
                    <small>Ao enviar, você autoriza o uso dos dados apenas para responder ao seu contato e preparar o atendimento.</small>
                </div>
            </form>
        </div>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
