<?php

declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';
$route = normalize_route(current_path());

if ($route === '' || $route === 'index.php') {
    render('home', compact('services', 'articles', 'cases', 'segments', 'categories'));
    exit;
}

if ($route === 'solucoes') {
    render('services-hub', compact('services'));
    exit;
}

if ($route === 'segmentos') {
    render('segments-hub', compact('segments', 'categories'));
    exit;
}

if (route_starts_with($route, 'segmentos/')) {
    $slug = substr($route, strlen('segmentos/'));
    if ($slug !== '' && strpos($slug, '/') === false) {
        $category = find_by_slug($categories, $slug);
        if ($category !== null) {
            render('category', compact('category', 'segments'));
            exit;
        }
        $segment = find_by_slug($segments, $slug);
        if ($segment !== null) {
            render('segment', compact('segment', 'segments', 'categories', 'services', 'articles'));
            exit;
        }
    }
}

if ($route === 'conteudos') {
    render('content-hub', compact('articles'));
    exit;
}

if (route_starts_with($route, 'conteudos/')) {
    $slug = substr($route, strlen('conteudos/'));
    if ($slug !== '' && strpos($slug, '/') === false && isset($articles[$slug])) {
        $article = $articles[$slug];
        render('article', compact('slug', 'article'));
        exit;
    }
}

if ($route === 'cases') {
    render('cases', compact('cases'));
    exit;
}

if ($route === 'sobre') {
    render('about');
    exit;
}

if ($route === 'contato') {
    $formErrors = [];
    $formData = ['name'=>'','company'=>'','phone'=>'','email'=>'','service'=>'','website'=>'','message'=>''];

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $formData = [
            'name' => clean_text((string)($_POST['name'] ?? ''),120),
            'company' => clean_text((string)($_POST['company'] ?? ''),160),
            'phone' => clean_text((string)($_POST['phone'] ?? ''),40),
            'email' => clean_text((string)($_POST['email'] ?? ''),180),
            'service' => clean_text((string)($_POST['service'] ?? ''),120),
            'website' => clean_text((string)($_POST['website'] ?? ''),220),
            'message' => clean_multiline((string)($_POST['message'] ?? ''),3000),
        ];

        if (!csrf_valid($_POST['csrf_token'] ?? null)) $formErrors[] = 'A sessão do formulário expirou. Recarregue a página e tente novamente.';
        if (!empty($_POST['company_site'])) $formErrors[] = 'Não foi possível validar o envio.';
        if (!contact_submission_allowed()) $formErrors[] = 'Aguarde alguns segundos antes de enviar outra mensagem.';
        if (text_len($formData['name']) < 2) $formErrors[] = 'Informe seu nome.';
        if (text_len($formData['phone']) < 8) $formErrors[] = 'Informe um WhatsApp válido.';
        if (!filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) $formErrors[] = 'Informe um e-mail válido.';
        if ($formData['service'] === '') $formErrors[] = 'Selecione o serviço de interesse.';
        if (text_len($formData['message']) < 12) $formErrors[] = 'Conte um pouco mais sobre o que você precisa.';
        if ($formData['website'] !== '' && !filter_var($formData['website'], FILTER_VALIDATE_URL)) $formErrors[] = 'Informe o site atual com endereço completo, começando por https://.';

        if (!$formErrors) {
            $_SESSION['last_contact_submit'] = time();
            if (send_contact_email($formData)) {
                $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
                header('Location: ' . url('contato/?status=success'), true, 303);
                exit;
            }
            $formErrors[] = 'O servidor não confirmou o envio por e-mail. Você pode falar agora pelo WhatsApp enquanto verificamos a configuração de e-mail da hospedagem.';
        }
    }

    render('contact', compact('formErrors','formData'));
    exit;
}

if ($route === 'politica-de-privacidade') {
    $legalTitle = 'Política de Privacidade';
    $legalSlug = 'politica-de-privacidade';
    $legalDescription = 'Como a Cotativa trata informações recebidas por seus canais digitais.';
    $legalSections = [
        ['title' => 'Dados fornecidos voluntariamente', 'text' => 'Podemos receber dados enviados pelo próprio usuário por formulário, e-mail, WhatsApp ou outros canais de contato, como nome, empresa, telefone e informações sobre a necessidade comercial.'],
        ['title' => 'Finalidade', 'text' => 'As informações recebidas são utilizadas para responder solicitações, elaborar propostas, prestar serviços e manter comunicação relacionada ao atendimento.'],
        ['title' => 'Medição e cookies', 'text' => 'Ferramentas de análise ou publicidade podem ser ativadas futuramente. Quando utilizadas, a configuração deve ser revisada de acordo com as obrigações aplicáveis e com a política de cookies do projeto.'],
        ['title' => 'Contato', 'text' => 'Dúvidas relacionadas à privacidade podem ser encaminhadas para contato@cotativa.com.'],
    ];
    render('legal', compact('legalTitle', 'legalSlug', 'legalDescription', 'legalSections'));
    exit;
}

if ($route === 'termos-de-uso') {
    $legalTitle = 'Termos de Uso';
    $legalSlug = 'termos-de-uso';
    $legalDescription = 'Condições gerais de utilização do site cotativa.com.';
    $legalSections = [
        ['title' => 'Conteúdo informativo', 'text' => 'O conteúdo do site apresenta serviços, metodologia e informações gerais. Propostas, prazos, preços e entregas são definidos em documento comercial específico para cada projeto.'],
        ['title' => 'Resultados', 'text' => 'A Cotativa não apresenta garantia universal de posicionamento, quantidade de leads ou vendas. Resultados dependem de mercado, concorrência, investimento, oferta, atendimento e outros fatores.'],
        ['title' => 'Propriedade intelectual', 'text' => 'Textos, identidade, layout e materiais da Cotativa não devem ser reproduzidos comercialmente sem autorização, salvo quando houver licença ou acordo específico.'],
    ];
    render('legal', compact('legalTitle', 'legalSlug', 'legalDescription', 'legalSections'));
    exit;
}

// Preserve fixed pages, legal text and contact POST over conflicting service slugs.
if (!str_contains($route, '/') && isset($services[$route])) {
    $slug = $route;
    $service = $services[$slug];
    render('service', compact('slug', 'service', 'services'));
    exit;
}

http_response_code(404);
render('404');
