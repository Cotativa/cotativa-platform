<?php

declare(strict_types=1);
http_response_code(404);
$page=['title'=>'Página não encontrada | Cotativa','description'=>'A página que você tentou acessar não foi encontrada.','canonical'=>url('404/'),'robots'=>'noindex,follow'];
require __DIR__ . '/../includes/header.php';
?>
<section class="not-found section-dark"><div class="container narrow center"><span class="error-code">404</span><h1>Esta página não foi encontrada.</h1><p>O endereço pode ter mudado ou não existir. Volte para a página inicial ou explore nossas soluções.</p><div class="hero-actions center"><a class="btn btn-primary" href="<?= e(url()) ?>">Ir para o início</a><a class="btn btn-outline" href="<?= e(url('solucoes/')) ?>">Ver soluções</a></div></div></section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
