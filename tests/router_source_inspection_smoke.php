<?php
declare(strict_types=1);

/** Synthetic-only router provenance check, no access to hosting or SMTP. */
require dirname(__DIR__) . '/scripts/router_source_inspection.php';

function router_expect(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException('ROUTER_SOURCE_INSPECTION: ' . $message);
    }
}

$root = sys_get_temp_dir() . '/cotativa-router-qa-' . bin2hex(random_bytes(7));
if (!mkdir($root, 0700, true)) {
    throw new RuntimeException('Could not initialize router test directory');
}
$index = $root . '/index.php';
$rules = $root . '/.htaccess';
try {
    $empty = cot_router_source_report($root);
    router_expect($empty['router']['status'] !== 'present'
        && in_array('root-index-unavailable', $empty['issues'], true),
        'Missing host router must be explicitly identified');
    router_expect($empty['host_behavior_verified'] === false
        && $empty['source_exported'] === false,
        'A static report is not a hosting acceptance test');

    $marker = 'DUMMY_PRIVATE_TEXT_MUST_NOT_APPEAR_IN_REPORT';
    $source = '<?php ' . "\n"
        . "/* $marker */\n"
        . 'require __DIR__ . "/app/bootstrap.php";' . "\n"
        . '$method=$_SERVER["REQUEST_METHOD"];' . "\n"
        . '$route=$_SERVER["REQUEST_URI"];' . "\n"
        . 'if (csrf_valid("")) send_contact_email([]);' . "\n"
        . 'render("home");' . "\n"
        . '// segmentos / conteudos / services' . "\n";
    file_put_contents($index, $source);
    $htaccess = "DirectoryIndex index.php\n"
        . "<IfModule mod_rewrite.c>\n"
        . "RewriteEngine On\nRewriteRule ^storage/ - [F,L]\n"
        . "RewriteRule ^(.+)$ index.php [L]\n</IfModule>\n"
        . "# $marker\n";
    file_put_contents($rules, $htaccess);
    $checked = cot_router_source_report($root);
    router_expect($checked['router']['status'] === 'present'
        && $checked['router']['php_parse'] === 'ok',
        'Synthetic PHP controller should parse correctly');
    router_expect($checked['router']['sha256'] === hash('sha256', $source)
        && $checked['apache_rules']['sha256'] === hash('sha256', $htaccess),
        'Report should fingerprint actual local content only');
    router_expect($checked['router']['indicators']['calls_template_renderer'] === true
        && $checked['router']['indicators']['mentions_form_csrf'] === true
        && $checked['apache_rules']['indicators']['apache_rewrite_enabled'] === true,
        'Route/rewrite indicators did not detect synthetic test signals');
    $json = json_encode($checked);
    router_expect(is_string($json)
        && !str_contains($json, $marker)
        && !str_contains($json, $root)
        && !str_contains($json, 'RewriteRule ^(.+)$ index.php [L]'),
        'Diagnostic must not emit source, rule content or absolute paths');

    file_put_contents($index, '<?php function bad( { }');
    $bad = cot_router_source_report($root);
    router_expect($bad['router']['php_parse'] === 'invalid'
        && in_array('root-index-php-parse-error', $bad['issues'], true),
        'Broken local PHP controller must be marked unparseable');

    @unlink($index);
    if (function_exists('symlink') && @symlink('/etc/passwd', $index)) {
        $linked = cot_router_source_report($root);
        router_expect($linked['router']['status'] !== 'present',
            'Symlink must never be traversed');
    }

    echo "ROUTER_SOURCE_INSPECTION_SMOKE_OK\n";
} finally {
    @unlink($index);
    @unlink($rules);
    @rmdir($root);
}
