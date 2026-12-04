<?php

declare(strict_types=1);

require dirname(__DIR__,2).'/app/bootstrap.php';
$page=[
    'title'=>'Seu diagnóstico foi recebido | Cotativa',
    'description'=>'Obrigado por solicitar seu diagnóstico digital. Confira soluções recomendadas para sua empresa.',
    'canonical'=>url('diagnostico-site/obrigado/'),
    'robots'=>'noindex,nofollow,noarchive',
    'body_class'=>'diagnostic-thankyou-page',
    'styles'=>['css/site-intelligence-public.css','css/site-intelligence-thanks.css'],
];
$hideFinalCta=true;
require dirname(__DIR__,2).'/includes/header.php';
?>
<div class="cot-thanks" data-si-thanks data-endpoint="<?=e(url('site-intelligence-api.php'))?>"
     data-whatsapp="<?=e(preg_replace('/\D+/','',(string)$config['phone_e164']))?>">
  <section class="cot-thanks-hero">
    <div class="container">
      <div class="cot-thanks-pill"><span class="cot-thanks-check">✓</span> Seu diagnóstico foi recebido</div>
      <h1>Obrigado por confiar na Cotativa.<br><span>O próximo passo pode começar agora.</span></h1>
      <p class="cot-thanks-lead">Analisamos seu site e preparamos caminhos iniciais para transformar os pontos encontrados em oportunidades reais de contato e crescimento.</p>
      <div class="cot-thanks-loading" data-thanks-loading aria-live="polite">Personalizando suas recomendações com o diagnóstico concluído…</div>
      <div class="cot-thanks-error" data-thanks-error hidden>
        Não encontramos o diagnóstico nesta aba. <a href="<?=e(url('diagnostico-site/'))?>">Voltar para a análise</a>.
      </div>
    </div>
  </section>

  <div class="container" data-thanks-content hidden>
    <section class="cot-thanks-summary" aria-labelledby="cot-thanks-summary-title">
      <div>
        <div class="cot-thanks-eyebrow">LEITURA COMERCIAL PERSONALIZADA</div>
        <h2 id="cot-thanks-summary-title">Uma proposta inicial para <span data-thanks-company>sua empresa</span></h2>
        <p>Site analisado: <strong data-thanks-host></strong> · Segmento: <strong data-thanks-sector></strong></p>
        <p class="cot-thanks-priority" data-thanks-priority></p>
      </div>
      <div class="cot-thanks-score"><span>Saúde digital</span><strong data-thanks-score>—</strong><small>de 100 pontos</small></div>
    </section>

    <section class="cot-thanks-next">
      <div class="cot-thanks-eyebrow">POR ONDE COMEÇAR</div>
      <h2>Prioridade: <span data-thanks-focus>converter melhor</span></h2>
      <p>Para negócios de <strong data-thanks-sector-goal>seu segmento</strong>, nossa proposta busca <strong data-thanks-goal>gerar mais contatos qualificados</strong>, com escopo adaptado ao diagnóstico.</p>
      <a class="cot-thanks-primary" data-thanks-whatsapp href="<?=e(whatsapp_url('Olá, Cotativa! Fiz o diagnóstico do meu site e quero conversar sobre uma proposta.'))?>" target="_blank" rel="noopener noreferrer">Conversar sobre meu diagnóstico no WhatsApp <span aria-hidden="true">↗</span></a>
    </section>

    <section class="cot-thanks-plans" aria-labelledby="cot-thanks-plans-title">
      <div class="cot-thanks-section-head">
        <div><div class="cot-thanks-eyebrow">ACOMPANHAMENTO CONTÍNUO</div><h2 id="cot-thanks-plans-title">Planos mensais para evoluir com consistência</h2><p>Escolha uma direção. A Cotativa confirma o escopo antes de qualquer contratação.</p></div>
      </div>
      <div class="cot-thanks-plan-grid" data-thanks-monthly></div>
    </section>

    <section class="cot-thanks-plans" aria-labelledby="cot-thanks-oneoff-title">
      <div class="cot-thanks-section-head">
        <div><div class="cot-thanks-eyebrow">PROJETOS PONTUAIS</div><h2 id="cot-thanks-oneoff-title">Prefere começar por um serviço avulso?</h2><p>Projetos freelance com entrega definida, sem exigir uma mensalidade.</p></div>
      </div>
      <div class="cot-thanks-once-grid" data-thanks-once></div>
    </section>

    <div class="cot-thanks-note" data-thanks-disclaimer></div>
    <section class="cot-thanks-final">
      <div><span>SEU PRÓXIMO PASSO</span><h2>Vamos transformar seu diagnóstico em um plano de ação?</h2><p>Envie uma mensagem. Nossa equipe avalia prioridades, investimento e o que realmente faz sentido para o seu negócio.</p></div>
      <a data-thanks-whatsapp href="<?=e(whatsapp_url('Olá, Cotativa! Quero receber uma proposta personalizada após meu diagnóstico.'))?>" target="_blank" rel="noopener noreferrer">Falar com um especialista ↗</a>
    </section>
  </div>
</div>
<script src="<?=e(asset('js/site-intelligence-thanks.js'))?>" defer></script>
<?php require dirname(__DIR__,2).'/includes/footer.php'; ?>
