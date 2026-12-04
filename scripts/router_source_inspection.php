<?php

declare(strict_types=1);

/**
 * Cotativa: forensic inspection of the EXISTING front controller and root
 * Apache rewrite rules, without publishing their source or executing them.
 *
 * CLI only. Default target is the current installation root (parent of
 * scripts/). No SQL, SMTP, HTTP, deploy, chmod, writes or shell commands.
 *
 * Usage on a host with authorized SSH access:
 *   php scripts/router_source_inspection.php
 *
 * The resulting JSON is deliberately a SAFE SUMMARY, never a source backup.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function cot_router_read(string $path, int $maxBytes): ?string
{
    if (!is_file($path) || is_link($path) || !is_readable($path)) {
        return null;
    }
    $size = @filesize($path);
    if (!is_int($size) || $size > $maxBytes || $size <= 0) {
        return null;
    }
    $value = @file_get_contents($path);
    return is_string($value) && strlen($value) === $size ? $value : null;
}

/**
 * Read-only, deterministic report. No raw code, URLs, directory paths,
 * credentials, comments or PHP string literals are returned.
 */
function cot_router_source_report(string $root): array
{
    $root = rtrim($root, '/');
    $routerFile = $root . '/index.php';
    $rewriteFile = $root . '/.htaccess';
    $issues = [];
    $router = [
        'status' => 'not-inspected',
        'sha256' => null,
        'size_bytes' => null,
        'php_parse' => 'not-tested',
        'indicators' => [],
    ];
    $source = cot_router_read($routerFile, 2 * 1024 * 1024);
    if ($source === null) {
        $router['status'] = 'absent-unreadable-or-out-of-size';
        $issues[] = 'root-index-unavailable';
    } else {
        $router['status'] = 'present';
        $router['sha256'] = hash('sha256', $source);
        $router['size_bytes'] = strlen($source);
        try {
            token_get_all($source, TOKEN_PARSE);
            $router['php_parse'] = 'ok';
        } catch (ParseError) {
            $router['php_parse'] = 'invalid';
            $issues[] = 'root-index-php-parse-error';
        }
        // Signals only. The existence of keywords does not prove behavior.
        $router['indicators'] = [
            'loads_site_bootstrap' => (bool)preg_match(
                '#(?:app/bootstrap\.php|bootstrap\.php)#i', $source
            ),
            'calls_template_renderer' => (bool)preg_match(
                '#\brender\s*\(|templates/[A-Za-z0-9._/-]+\.php#i', $source
            ),
            'reads_request_path' => str_contains($source, 'REQUEST_URI')
                || str_contains($source, 'current_path('),
            'reads_request_method' => str_contains($source, 'REQUEST_METHOD'),
            'mentions_contact_handler' => str_contains($source, 'send_contact_email('),
            'mentions_form_csrf' => str_contains($source, 'csrf_valid('),
            'mentions_segments' => str_contains($source, 'segments'),
            'mentions_articles' => str_contains($source, 'articles')
                || str_contains($source, 'conteudos'),
            'mentions_services' => str_contains($source, 'services')
                || str_contains($source, 'solucoes'),
        ];
    }

    $rewrite = [
        'status' => 'not-inspected',
        'sha256' => null,
        'size_bytes' => null,
        'indicators' => [],
    ];
    $htaccess = cot_router_read($rewriteFile, 256 * 1024);
    if ($htaccess === null) {
        $rewrite['status'] = 'absent-unreadable-or-out-of-size';
        $issues[] = 'root-rewrite-unverified';
    } else {
        $rewrite['status'] = 'present';
        $rewrite['sha256'] = hash('sha256', $htaccess);
        $rewrite['size_bytes'] = strlen($htaccess);
        $rewrite['indicators'] = [
            'apache_rewrite_enabled' => (bool)preg_match(
                '/^\s*RewriteEngine\s+On\b/im', $htaccess
            ),
            'has_rewrite_rules' => (bool)preg_match(
                '/^\s*RewriteRule\s+/im', $htaccess
            ),
            'has_front_controller_reference' => (bool)preg_match(
                '/^\s*(?:RewriteRule|DirectoryIndex)\b[^\r\n]*\bindex\.php\b/im',
                $htaccess
            ),
            'denies_storage_directory' => (bool)preg_match(
                '/^\s*RewriteRule\b[^\r\n]*storage\//im',
                $htaccess
            ),
            'denies_config_directory' => (bool)preg_match(
                '/^\s*RewriteRule\b[^\r\n]*config\//im',
                $htaccess
            ),
        ];
    }

    return [
        'schema' => 1,
        'probe' => 'cotativa-root-router-inspection',
        'mode' => 'read-only-cli',
        'source_exported' => false,
        'host_behavior_verified' => false,
        'router' => $router,
        'apache_rules' => $rewrite,
        'issues' => $issues,
        'notes' => [
            'Static indicators do not prove routing, form delivery or correct redirects.',
            'A working public URL does not reveal the source of its PHP front controller.',
            'No existing source can be replaced safely without separate review and staging.',
        ],
    ];
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (count($argv) !== 1) {
        fwrite(STDERR, "Usage: php scripts/router_source_inspection.php\n");
        exit(2);
    }
    $report = cot_router_source_report(dirname(__DIR__));
    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    echo ($json === false ? '{"error":"serialization_failed"}' : $json) . "\n";
    exit($report['router']['status'] === 'present'
        && $report['router']['php_parse'] === 'ok' ? 0 : 1);
}
