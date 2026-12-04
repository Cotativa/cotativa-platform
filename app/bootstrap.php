<?php

declare(strict_types=1);

$config = require __DIR__ . '/../config/app.php';
require_once __DIR__ . '/runtime.php';

// Configurações administráveis pelo Cotativa Admin, com fallback para o arquivo original.
$config['name'] = (string) runtime_setting('site_name', $config['name']);
$config['base_url'] = rtrim((string) runtime_setting('site_url', $config['base_url']), '/');
$config['email'] = (string) runtime_setting('site_email', $config['email']);
$config['phone_e164'] = (string) runtime_setting('phone_e164', $config['phone_e164']);
$gtm = runtime_integration('gtm');
$ga4 = runtime_integration('ga4');
$ads = runtime_integration('google_ads');
$config['analytics']['gtm_id'] = !empty($gtm['enabled']) ? (string)($gtm['config']['id'] ?? '') : '';
$config['analytics']['ga4_id'] = !empty($ga4['enabled']) ? (string)($ga4['config']['id'] ?? '') : '';
$config['analytics']['google_ads_id'] = !empty($ads['enabled']) ? (string)($ads['config']['id'] ?? '') : '';
date_default_timezone_set((string) runtime_setting('timezone', $config['timezone']));

// Redirecionamentos SEO administráveis antes de qualquer saída HTML.
runtime_apply_redirects();

ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../storage/logs/php-error.log');

$sessionDir = __DIR__ . '/../storage/sessions';
if (!is_dir($sessionDir)) { @mkdir($sessionDir, 0755, true); }
if (is_dir($sessionDir) && is_writable($sessionDir)) { session_save_path($sessionDir); }

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('cotativa_session');
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'use_strict_mode' => true,
    ]);
}

require_once __DIR__ . '/helpers.php';

$services = runtime_content('services', true) ?? require __DIR__ . '/../data/services.php';
$articles = runtime_content('articles', true) ?? require __DIR__ . '/../data/articles.php';
$cases = runtime_content('case_studies', true) ?? require __DIR__ . '/../data/cases.php';
$segments = runtime_content('segments', false) ?? load_json(__DIR__ . '/../data/segments.json');
$categories = runtime_content('categories', false) ?? load_json(__DIR__ . '/../data/categories.json');
