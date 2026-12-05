<?php

declare(strict_types=1);

/**
 * Real front controller, synthetic fixtures. No hosting, network, SQL or SMTP.
 * Routes execute in child processes because the controller intentionally exits.
 */
function ct_assert(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('ROOT_ROUTER_SMOKE: ' . $message);
}

$original = dirname(__DIR__) . '/index.php';
ct_assert(is_file($original), 'Audited root controller is absent');
$root = sys_get_temp_dir() . '/cotativa-real-router-qa-' . bin2hex(random_bytes(6));
ct_assert(mkdir($root . '/app', 0700, true), 'Could not create sandbox');
$fake = <<<'BOOT'
<?php

declare(strict_types=1);

$services = [
    'google-ads' => ['name'=>'Google Ads'],
    'solucoes' => ['name'=>'Collision'],
    'contato' => ['name'=>'Collision'],
    'segmentos' => ['name'=>'Collision'],
    'conteudos' => ['name'=>'Collision'],
    'cases' => ['name'=>'Collision'],
    'sobre' => ['name'=>'Collision'],
    'politica-de-privacidade' => ['name'=>'Collision'],
    'termos-de-uso' => ['name'=>'Collision'],
    'segmentos/juridico' => ['name'=>'Collision'],
    'conteudos/guia' => ['name'=>'Collision'],
];
$articles = ['guia'=>['title'=>'Synthetic article']];
$cases = [];
$categories = [['slug'=>'juridico','name'=>'Jurídico']];
$segments = [['slug'=>'advogados','name'=>'Advogados']];
function current_path(): string {
    return trim(rawurldecode(parse_url($_SERVER['REQUEST_URI']??'/', PHP_URL_PATH)?:'/'), '/');
}
function normalize_route(string $route): string {
    return preg_replace('#/+#', '/', trim($route, "/ \t\n\r\0\x0B"))?:'';
}
function route_starts_with(string $value,string $prefix): bool {
    return str_starts_with($value,$prefix);
}
function find_by_slug(array $items,string $slug): ?array {
    foreach ($items as $item) if (($item['slug']??'')===$slug) return $item;
    return null;
}
function render(string $view,array $vars=[]): void {
    echo json_encode(['view'=>$view,'status'=>http_response_code(),
        'slug'=>$vars['slug']??null,'errors'=>count($vars['formErrors']??[])],JSON_UNESCAPED_UNICODE);
}
function clean_text(string $value,int $max): string { return substr(trim($value),0,$max); }
function clean_multiline(string $value,int $max): string { return substr(trim($value),0,$max); }
function csrf_valid($value): bool { return false; }
function contact_submission_allowed(): bool { return true; }
function text_len(string $value): int { return strlen($value); }
function send_contact_email(array $data): bool {
    throw new RuntimeException('SMTP must NEVER run during this fixture');
}
function url(string $path): string { return 'https://example.invalid/'.$path; }
BOOT;

try {
    ct_assert(copy($original, $root . '/index.php'), 'Copy failed');
    ct_assert(file_put_contents($root . '/app/bootstrap.php', $fake) !== false, 'Fixture failed');
    $execute = static function (string $uri, string $method = 'GET') use ($root): array {
        $code = '$_SERVER["REQUEST_URI"]=$argv[1];'
            .'$_SERVER["REQUEST_METHOD"]=$argv[2];require $argv[3];';
        $cmd = [PHP_BINARY, '-r', $code, $uri, $method, $root . '/index.php'];
        $pipes = [];
        $process = proc_open($cmd, [1=>['pipe','w'], 2=>['pipe','w']], $pipes, $root);
        ct_assert(is_resource($process), 'Unable to execute child PHP fixture');
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        ct_assert(proc_close($process)===0, 'PHP failed for '.$uri.': '.$err);
        $json = json_decode((string)$out, true);
        ct_assert(is_array($json), 'Non-JSON output for '.$uri);
        return $json;
    };
    $routes = [
        '/'=>'home','/index.php'=>'home',
        '/solucoes/'=>'services-hub','/google-ads/'=>'service',
        '/segmentos/'=>'segments-hub','/segmentos/juridico/'=>'category',
        '/segmentos/advogados/'=>'segment',
        '/conteudos/'=>'content-hub','/conteudos/guia/'=>'article',
        '/cases/'=>'cases','/sobre/'=>'about',
        '/contato/?source=qa'=>'contact',
        '/politica-de-privacidade/'=>'legal','/termos-de-uso/'=>'legal',
        '/does-not-exist/'=>'404','/contato/extra/'=>'404',
        '/segmentos/unknown/'=>'404','/conteudos/unknown/'=>'404',
    ];
    foreach ($routes as $uri=>$expected) {
        $actual=$execute($uri);
        ct_assert($actual['view']===$expected, "$uri => $expected, got ".$actual['view']);
        if ($expected==='404') ct_assert($actual['status']===404, "404 status absent for $uri");
    }
    $post=$execute('/contato/','POST');
    ct_assert($post['view']==='contact' && $post['errors']>0,
        'Invalid contact POST must reject without calling mail()');
    echo 'SITE_ROOT_ROUTER_SMOKE_OK routes='.count($routes).' post_invalid=1'.PHP_EOL;
} finally {
    @unlink($root.'/index.php');
    @unlink($root.'/app/bootstrap.php');
    @rmdir($root.'/app');
    @rmdir($root);
}
