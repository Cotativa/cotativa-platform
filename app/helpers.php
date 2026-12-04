<?php

declare(strict_types=1);

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    global $config;
    $base = rtrim($config['base_url'], '/');
    if ($path === '' || $path === '/') {
        return $base . '/';
    }
    return $base . '/' . ltrim($path, '/');
}

function asset(string $path): string
{
    $clean = ltrim($path, '/');
    $assetUrl = url('assets/' . $clean);

    // Cache busting automático para arquivos locais. Isso evita que o navegador
    // continue usando CSS/JS antigos depois de uma atualização do site.
    $local = dirname(__DIR__) . '/assets/' . $clean;
    if (is_file($local)) {
        $version = (string) filemtime($local);
        return $assetUrl . '?v=' . rawurlencode($version);
    }

    return $assetUrl;
}

function current_path(): string
{
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    return trim(rawurldecode($uri), '/');
}

function normalize_route(string $route): string
{
    $route = trim($route, "/ \t\n\r\0\x0B");
    return preg_replace('#/+#', '/', $route) ?: '';
}

function route_starts_with(string $haystack, string $needle): bool
{
    return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
}


function text_lower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function text_len(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function text_substr(string $value, int $start, int $length): string
{
    return function_exists('mb_substr') ? mb_substr($value, $start, $length, 'UTF-8') : substr($value, $start, $length);
}

function text_excerpt(string $value, int $max = 145): string
{
    if (text_len($value) <= $max) return $value;
    return rtrim(text_substr($value, 0, max(1, $max - 1))) . '…';
}

function whatsapp_url(?string $message = null): string
{
    global $config;
    $text = $message ?: $config['whatsapp_message'];
    return 'https://wa.me/' . $config['phone_e164'] . '?text=' . rawurlencode($text);
}

function whatsapp_interest_message(string $topic, ?string $goal = null): string
{
    $topic = trim($topic);
    $goal = trim((string)($goal ?: 'melhorar a presença digital e conquistar mais clientes'));

    return 'Olá, Cotativa! Me interessei por ' . $topic
        . ' e gostaria de entender melhor como vocês podem ajudar minha empresa a ' . $goal . '.';
}

function whatsapp_segment_message(string $segment): string
{
    return 'Olá, Cotativa! Me interessei pela solução de marketing digital para ' . trim($segment)
        . ' e gostaria de entender melhor como vocês podem ajudar esse tipo de negócio a conquistar mais clientes.';
}

function load_json(string $file): array
{
    $raw = file_get_contents($file);
    if ($raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function find_by_slug(array $items, string $slug): ?array
{
    foreach ($items as $item) {
        if (($item['slug'] ?? '') === $slug) {
            return $item;
        }
    }
    return null;
}

function related_segments(array $segments, array $segment, int $limit = 6): array
{
    $out = [];
    foreach ($segments as $candidate) {
        if (($candidate['slug'] ?? '') === ($segment['slug'] ?? '')) {
            continue;
        }
        if (($candidate['category'] ?? '') === ($segment['category'] ?? '')) {
            $out[] = $candidate;
        }
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

function category_segments(array $segments, string $category, int $limit = 500): array
{
    return array_slice(array_values(array_filter(
        $segments,
        static fn(array $s): bool => ($s['category'] ?? '') === $category
    )), 0, $limit);
}

function service_slug_from_name(string $name): ?string
{
    $map = [
        'Criação de Sites' => 'criacao-de-sites',
        'SEO Local' => 'seo-local',
        'Google Perfil da Empresa' => 'google-perfil-da-empresa',
        'Google Ads' => 'google-ads',
        'Meta Ads' => 'meta-ads',
        'Identidade Visual' => 'identidade-visual',
        'Landing Pages' => 'landing-pages',
        'SEO' => 'seo',
        'Gestão de Tráfego' => 'gestao-de-trafego',
        'Criação de Logotipo' => 'criacao-de-logotipo',
        'Otimização de Sites' => 'otimizacao-de-sites',
        'Site Institucional' => 'site-institucional',
        'Sites em PHP' => 'sites-em-php',
        'Manutenção de Sites' => 'manutencao-de-sites',
    ];
    return $map[$name] ?? null;
}

function service_tab_key(string $serviceSlug): string
{
    $groups = [
        'site' => ['criacao-de-sites', 'sites-em-php', 'site-institucional', 'landing-pages', 'manutencao-de-sites', 'otimizacao-de-sites'],
        'google' => ['google-perfil-da-empresa', 'seo-local'],
        'seo' => ['seo'],
        'ads' => ['google-ads', 'meta-ads', 'gestao-de-trafego'],
        'brand' => ['criacao-de-logotipo', 'identidade-visual'],
    ];

    foreach ($groups as $key => $slugs) {
        if (in_array($serviceSlug, $slugs, true)) {
            return $key;
        }
    }

    return 'site';
}


function text_contains(string $haystack, string $needle): bool
{
    return $needle === '' || strpos($haystack, $needle) !== false;
}

function related_articles_for_segment(array $articles, array $segment, int $limit = 3): array
{
    $preferred = [];
    $names = $segment['services'] ?? [];
    foreach ($articles as $slug => $article) {
        $score = 0;
        $haystack = text_lower(($article['title'] ?? '') . ' ' . ($article['description'] ?? '') . ' ' . ($article['category'] ?? ''));
        foreach ($names as $service) {
            $needle = text_lower($service);
            if (text_contains($haystack, 'google') && text_contains($needle, 'google')) $score += 3;
            if (text_contains($haystack, 'site') && text_contains($needle, 'site')) $score += 3;
            if (text_contains($haystack, 'seo') && text_contains($needle, 'seo')) $score += 3;
            if (text_contains($haystack, 'anún') && (text_contains($needle, 'ads') || text_contains($needle, 'tráfego'))) $score += 2;
        }
        $preferred[] = ['slug' => $slug, 'article' => $article, 'score' => $score];
    }
    usort($preferred, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    return array_slice($preferred, 0, $limit);
}

function segment_faq(array $segment, array $category): array
{
    $name = $segment['name'];
    $categoryName = $category['name'] ?? $segment['category'];
    return [
        [
            'q' => "Qual estratégia digital costuma funcionar para {$name}?",
            'a' => "Não existe uma combinação universal. Para {$name}, avaliamos como o cliente pesquisa, a região atendida, a concorrência, o ticket e a estrutura atual. A partir disso priorizamos site, Google, SEO, anúncios e presença local na ordem que fizer mais sentido.",
        ],
        [
            'q' => "Vale a pena investir em Google Ads para {$name}?",
            'a' => "Pode valer quando existe procura com intenção comercial e capacidade de atendimento. Antes de ampliar orçamento, a Cotativa estrutura palavras, negativas, localização, página de destino e medição para reduzir cliques sem potencial.",
        ],
        [
            'q' => "SEO pode ajudar {$name} a conquistar clientes?",
            'a' => "Sim, principalmente quando há buscas recorrentes por serviços, especialidades ou localização. O SEO combina estrutura técnica, páginas úteis, conteúdo relacionado e autoridade; o crescimento é gradual e não há prazo universal de posicionamento.",
        ],
        [
            'q' => "A estratégia para {$categoryName} é igual para todas as empresas?",
            'a' => "Não. O segmento orienta a arquitetura, mas diferenciais, equipe, região, capacidade de atendimento e objetivos comerciais mudam o plano. A página é um ponto de partida específico para o mercado, não uma fórmula engessada.",
        ],
    ];
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
    }
    return (string)$_SESSION['csrf_token'];
}

function csrf_valid(?string $token): bool
{
    return is_string($token) && isset($_SESSION['csrf_token']) && hash_equals((string)$_SESSION['csrf_token'], $token);
}

function contact_submission_allowed(): bool
{
    $last = (int)($_SESSION['last_contact_submit'] ?? 0);
    return (time() - $last) >= 20;
}

function clean_text(string $value, int $max = 180): string
{
    $value = trim(preg_replace('/\s+/u', ' ', strip_tags($value)) ?? '');
    return text_substr($value, 0, $max);
}

function clean_multiline(string $value, int $max = 3000): string
{
    $value = trim(strip_tags($value));
    $value = preg_replace("/\r\n?|\n/u", "\n", $value) ?? '';
    return text_substr($value, 0, $max);
}

function send_contact_email(array $data): bool
{
    global $config;
    $mailConfig = require __DIR__ . '/../config/mail.php';
    $to = (string)($mailConfig['to'] ?? $config['email']);
    $from = (string)($mailConfig['from'] ?? ('site@' . parse_url($config['base_url'], PHP_URL_HOST)));
    $subject = 'Novo contato pelo site Cotativa — ' . ($data['service'] ?: 'Projeto digital');

    $body = "Novo contato recebido pelo cotativa.com\n\n";
    $body .= 'Nome: ' . $data['name'] . "\n";
    $body .= 'Empresa: ' . ($data['company'] ?: 'Não informado') . "\n";
    $body .= 'WhatsApp: ' . $data['phone'] . "\n";
    $body .= 'E-mail: ' . $data['email'] . "\n";
    $body .= 'Serviço: ' . ($data['service'] ?: 'Não definido') . "\n";
    $body .= 'Site atual: ' . ($data['website'] ?: 'Não informado') . "\n\n";
    $body .= "Mensagem:\n" . $data['message'] . "\n\n";
    $body .= 'IP: ' . ($_SERVER['REMOTE_ADDR'] ?? 'indisponível') . "\n";
    $body .= 'Data: ' . date('d/m/Y H:i:s') . "\n";

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'From: Cotativa Site <' . $from . '>',
        'Reply-To: ' . $data['name'] . ' <' . $data['email'] . '>',
        'X-Mailer: PHP/' . PHP_VERSION,
    ];

    $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, implode("\r\n", $headers));
    if (!$ok) {
        $logLine = '[' . date('c') . '] MAIL_FAIL ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        @file_put_contents(__DIR__ . '/../storage/logs/contact-fallback.log', $logLine, FILE_APPEND | LOCK_EX);
    }
    return $ok;
}

function icon(string $name, string $class = 'icon'): string
{
    $common = 'class="' . e($class) . '" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"';
    $paths = [
        'monitor' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
        'code' => '<path d="m8 9-3 3 3 3M16 9l3 3-3 3M14 5l-4 14"/>',
        'building' => '<path d="M4 21V5l8-2v18M12 8h8v13M7 8h1M7 12h1M7 16h1M15 11h2M15 15h2M15 19h2"/>',
        'target' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>',
        'wrench' => '<path d="M14.7 6.3a4 4 0 0 0-5 5L4 17l3 3 5.7-5.7a4 4 0 0 0 5-5l-2.5 2.5-3-3z"/>',
        'ads' => '<path d="M4 13V9l13-5v14L4 13zM4 13l2 7h4l-2-6"/><path d="M19 8a4 4 0 0 1 0 6"/>',
        'megaphone' => '<path d="M3 11v2l13 5V6L3 11zM7 15l1 5h3l-1-4M19 9a4 4 0 0 1 0 6"/>',
        'chart' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
        'map-pin' => '<path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0z"/><circle cx="12" cy="10" r="2"/>',
        'gauge' => '<path d="M4 17a8 8 0 1 1 16 0M12 13l4-4M7 17h10"/>',
        'store' => '<path d="M3 10h18l-2-6H5l-2 6zM5 10v10h14V10M9 20v-6h6v6"/>',
        'pen' => '<path d="m4 20 4-1 11-11-3-3L5 16l-1 4zM14 7l3 3"/>',
        'palette' => '<path d="M12 3a9 9 0 0 0 0 18h1.5a2 2 0 0 0 0-4H12a2 2 0 0 1 0-4h4a5 5 0 0 0 0-10h-4z"/><circle cx="7.5" cy="9" r=".8"/><circle cx="10" cy="6" r=".8"/>',
        'arrow' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'check' => '<path d="m5 12 4 4L19 6"/>',
        'whatsapp' => '<path d="M21 12a9 9 0 0 1-13.4 7.8L3 21l1.2-4.4A9 9 0 1 1 21 12z"/><path d="M8.5 8.5c.8 3 2.2 4.4 5 5"/>',
        'shield' => '<path d="M12 3 5 6v5c0 4.5 3 8 7 10 4-2 7-5.5 7-10V6l-7-3z"/><path d="m9 12 2 2 4-4"/>',
        'funnel' => '<path d="M3 5h18l-7 8v5l-4 2v-7L3 5z"/>',
        'paw' => '<circle cx="8" cy="8" r="2"/><circle cx="16" cy="8" r="2"/><circle cx="6" cy="13" r="1.7"/><circle cx="18" cy="13" r="1.7"/><path d="M9 17c.8-3 5.2-3 6 0 .4 1.8-1 3-3 3s-3.4-1.2-3-3z"/>',
        'heart' => '<path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1-1.1a5.5 5.5 0 0 0-7.8 7.8l1 1L12 21l7.8-7.6 1-1a5.5 5.5 0 0 0 0-7.8z"/>',
        'tooth' => '<path d="M7 3c-3 1-4 4-3 7 1 4 2 11 5 11 2 0 1-6 3-6s1 6 3 6c3 0 4-7 5-11 1-3 0-6-3-7-2-.7-3 1-5 1s-3-1.7-5-1z"/>',
        'scale' => '<path d="M12 3v18M5 6h14M7 6l-4 7h8L7 6zM17 6l-4 7h8l-4-7zM8 21h8"/>',
        'hard-hat' => '<path d="M4 14a8 8 0 0 1 16 0M3 14h18v4H3zM9 6v5M15 6v5"/>',
        'car' => '<path d="m5 11 2-5h10l2 5M3 12h18v6H3zM6 18v2M18 18v2"/><circle cx="7" cy="15" r="1"/><circle cx="17" cy="15" r="1"/>',
        'utensils' => '<path d="M7 3v8M4 3v5c0 2 1 3 3 3s3-1 3-3V3M7 11v10M16 3v18M16 3c3 2 4 5 4 8h-4"/>',
        'sparkles' => '<path d="m12 3 1.2 3.8L17 8l-3.8 1.2L12 13l-1.2-3.8L7 8l3.8-1.2L12 3zM5 15l.7 2.3L8 18l-2.3.7L5 21l-.7-2.3L2 18l2.3-.7L5 15zM19 13l.5 1.5L21 15l-1.5.5L19 17l-.5-1.5L17 15l1.5-.5L19 13z"/>',
        'shopping-bag' => '<path d="M5 8h14l1 13H4L5 8zM9 9V6a3 3 0 0 1 6 0v3"/>',
        'calculator' => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M8 7h8M8 11h2M12 11h2M16 11h.01M8 15h2M12 15h2M16 15h.01M8 19h2M12 19h4"/>',
        'graduation' => '<path d="m2 10 10-5 10 5-10 5L2 10zM6 12v5c3 2 9 2 12 0v-5M22 10v6"/>',
        'activity' => '<path d="M3 12h4l2-6 4 12 2-6h6"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18"/>',
        'home' => '<path d="m3 11 9-8 9 8v10H3zM9 21v-6h6v6"/>',
        'factory' => '<path d="M3 21V9l6 3V9l6 3V5h6v16H3zM7 16h2M12 16h2M17 16h2"/>',
        'truck' => '<path d="M3 6h11v10H3zM14 10h4l3 3v3h-7z"/><circle cx="7" cy="18" r="2"/><circle cx="18" cy="18" r="2"/>',
        'tool' => '<path d="M14.7 6.3a4 4 0 0 0-5 5L4 17l3 3 5.7-5.7a4 4 0 0 0 5-5l-2.5 2.5-3-3z"/>',
        'briefcase' => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5h8v2M3 12h18M10 12v2h4v-2"/>',
        'map' => '<path d="M3 6l6-3 6 3 6-3v15l-6 3-6-3-6 3V6zM9 3v15M15 6v15"/>',
        'flame' => '<path d="M12 3c2 4-1 5 2 8 1-2 2-3 3-4 2 3 3 5 3 8a8 8 0 0 1-16 0c0-4 3-7 6-10 0 3 1 5 2 6 1-3 0-5 0-8z"/>',
    ];
    return '<svg ' . $common . '>' . ($paths[$name] ?? $paths['arrow']) . '</svg>';
}

function schema_json(array $data): string
{
    return '<script type="application/ld+json">' . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>';
}

function render(string $template, array $vars = []): void
{
    global $config, $services, $articles, $cases, $segments, $categories;
    extract($vars, EXTR_SKIP);
    require __DIR__ . '/../templates/' . $template . '.php';
}
