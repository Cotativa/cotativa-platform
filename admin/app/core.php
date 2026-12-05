<?php

declare(strict_types=1);

const COTATIVA_ADMIN_VERSION = '4.29.97';
// Only bump when database DDL actually changes. Do not rerun 7k-line migrations
// for every code-only patch; this release changes no table or index.
const COTATIVA_SCHEMA_VERSION = '4.29.96'; // Finance Lab: caixas IMAP, saída, quota e navegação. // Finance Lab: central premium de e-mails com envio seguro individual e auditoria. // Gastos: resumo mensal e indicadores compactos em uma faixa no desktop. // Gastos: posiciona calendário mensal entre banner e indicadores principais. // Gastos: calendário mensal premium, filtro por ano/mês sem reload e totais pagos/previstos.

define('COTATIVA_ROOT', dirname(__DIR__, 2));
define('COTATIVA_ADMIN_ROOT', dirname(__DIR__));

function adm_session_boot(): void
{
    $sessionDir = COTATIVA_ROOT . '/storage/sessions';
    if (!is_dir($sessionDir)) @mkdir($sessionDir, 0755, true);
    if (is_dir($sessionDir) && is_writable($sessionDir)) session_save_path($sessionDir);
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('cotativa_admin');
        session_start([
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            'use_strict_mode' => true,
            'gc_maxlifetime' => 7200,
        ]);
    }
}

if(!defined('COTATIVA_SKIP_SESSION') || COTATIVA_SKIP_SESSION!==true) adm_session_boot();

function adm_installed(): bool { return is_file(COTATIVA_ROOT . '/storage/install.lock') && is_file(COTATIVA_ROOT . '/config/database.php'); }

function adm_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $file = COTATIVA_ROOT . '/config/database.php';
    if (!is_file($file)) throw new RuntimeException('Cotativa Admin ainda não foi instalado.');
    $cfg = require $file;
    $dsn = 'mysql:host=' . $cfg['host'] . ';port=' . ($cfg['port'] ?? 3306) . ';dbname=' . $cfg['database'] . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $cfg['username'], $cfg['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function adm_e(?string $v): string { return htmlspecialchars($v ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function adm_now(): string { return date('Y-m-d H:i:s'); }
function adm_url(string $page = 'dashboard', array $params = []): string {
    $params = array_merge(['page' => $page], $params);
    return '/admin/?' . http_build_query($params);
}
function adm_asset(string $file): string {
    $local = COTATIVA_ADMIN_ROOT . '/assets/' . ltrim($file, '/');
    $v = is_file($local) ? (string)filemtime($local) : COTATIVA_ADMIN_VERSION;
    return '/admin/assets/' . ltrim($file, '/') . '?v=' . rawurlencode($v);
}
function adm_csrf(): string {
    if (empty($_SESSION['admin_csrf'])) $_SESSION['admin_csrf'] = bin2hex(random_bytes(24));
    return (string)$_SESSION['admin_csrf'];
}
function adm_csrf_check(): void {
    $token = (string)($_POST['csrf'] ?? '');
    if (!$token || empty($_SESSION['admin_csrf']) || !hash_equals((string)$_SESSION['admin_csrf'], $token)) {
        http_response_code(419); exit('Sessão expirada. Recarregue a página e tente novamente.');
    }
}
function adm_user(): ?array { return $_SESSION['admin_user'] ?? null; }
function adm_require_auth(): void { if (!adm_user()) { header('Location: /admin/?page=login'); exit; } }
function adm_flash(string $type, string $message): void { $_SESSION['admin_flash'][] = ['type'=>$type,'message'=>$message]; }
function adm_flashes(): array { $f = $_SESSION['admin_flash'] ?? []; unset($_SESSION['admin_flash']); return $f; }

function adm_setting(string $key, mixed $default = null): mixed {
    $cache =& $GLOBALS['cotativa_setting_cache'];
    if (!is_array($cache)) $cache = [];
    if (array_key_exists($key, $cache)) return $cache[$key];
    try {
        $st = adm_db()->prepare('SELECT setting_value, value_type FROM settings WHERE setting_key=? LIMIT 1');
        $st->execute([$key]); $r = $st->fetch();
        if (!$r) return $default;
        $v = $r['setting_value'];
        if ($r['value_type'] === 'bool') $v = $v === '1';
        elseif ($r['value_type'] === 'int') $v = (int)$v;
        elseif ($r['value_type'] === 'json') $v = json_decode((string)$v, true) ?? $default;
        return $cache[$key] = $v;
    } catch (Throwable) { return $default; }
}
function adm_set_setting(string $key, mixed $value, string $type = 'string'): void {
    $runtimeValue=$value;
    if ($type === 'bool') { $runtimeValue=(bool)$value; $stored=$runtimeValue ? '1' : '0'; }
    elseif ($type === 'int') { $runtimeValue=(int)$value; $stored=(string)$runtimeValue; }
    elseif ($type === 'json') { $runtimeValue=is_array($value)?$value:$value; $stored=json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    else { $runtimeValue=(string)$value; $stored=(string)$value; }
    $sql = 'INSERT INTO settings(setting_key,setting_value,value_type,updated_at) VALUES(?,?,?,NOW()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),value_type=VALUES(value_type),updated_at=NOW()';
    adm_db()->prepare($sql)->execute([$key,(string)$stored,$type]);
    if (!isset($GLOBALS['cotativa_setting_cache']) || !is_array($GLOBALS['cotativa_setting_cache'])) $GLOBALS['cotativa_setting_cache']=[];
    $GLOBALS['cotativa_setting_cache'][$key]=$runtimeValue;
}

function adm_secret_key(): string {
    $file = COTATIVA_ROOT . '/config/secrets.php';
    if (!is_file($file)) return '';
    $s = require $file;
    return (string)($s['app_key'] ?? '');
}
/**
 * Never derive a predictable AES key when config/secrets.php is missing.
 * Installer-created app keys are 64 hex characters. Legacy deployments may
 * use other 32+ byte random strings; do not rewrite or rotate existing keys.
 */
function adm_secret_key_required(): string {
    $secret=adm_secret_key();
    if(strlen($secret)<32 || $secret==='GERAR_NO_SERVIDOR_E_NAO_VERSIONAR'){
        throw new RuntimeException('Chave de criptografia indisponível. Restaurar config/secrets.php antes de usar integrações.');
    }
    return $secret;
}
function adm_encrypt(string $plain): string {
    if ($plain === '') return '';
    $key = hash('sha256', adm_secret_key_required(), true); $iv = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $cipher);
}
function adm_decrypt(string $enc): string {
    if ($enc === '') return '';
    $raw = base64_decode($enc, true); if ($raw === false || strlen($raw) < 28) return '';
    $iv = substr($raw,0,12); $tag = substr($raw,12,16); $cipher = substr($raw,28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', hash('sha256', adm_secret_key_required(), true), OPENSSL_RAW_DATA, $iv, $tag);
    return is_string($plain) ? $plain : '';
}
function adm_integration(string $slug): array {
    $st = adm_db()->prepare('SELECT * FROM integrations WHERE slug=? LIMIT 1'); $st->execute([$slug]); $r = $st->fetch();
    if (!$r) return ['slug'=>$slug,'enabled'=>0,'config'=>[],'secret'=>''];
    $r['config'] = json_decode((string)($r['config_json'] ?? '{}'), true) ?: [];
    $r['secret'] = adm_decrypt((string)($r['secret_enc'] ?? ''));
    return $r;
}
function adm_save_integration(string $slug, string $name, bool $enabled, array $config, ?string $secret = null): void {
    $existing = adm_integration($slug);
    $secretEnc = $secret === null || $secret === '' ? (string)($existing['secret_enc'] ?? '') : adm_encrypt($secret);
    $sql='INSERT INTO integrations(slug,name,enabled,config_json,secret_enc,updated_at) VALUES(?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE name=VALUES(name),enabled=VALUES(enabled),config_json=VALUES(config_json),secret_enc=VALUES(secret_enc),updated_at=NOW()';
    adm_db()->prepare($sql)->execute([$slug,$name,$enabled?1:0,json_encode($config,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$secretEnc]);
}
function adm_audit(string $action, string $entity = '', ?string $entityId = null, array $meta = []): void {
    try { adm_db()->prepare('INSERT INTO audit_logs(user_id,action,entity,entity_id,meta_json,ip_address,created_at) VALUES(?,?,?,?,?,?,NOW())')->execute([adm_user()['id'] ?? null,$action,$entity,$entityId,json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$_SERVER['REMOTE_ADDR'] ?? '']); } catch(Throwable) {}
}
function adm_count(string $table): int {
    $allowed=['segments','categories','services','articles','case_studies','pages','jobs','leads','events','seo_audits','redirects'];
    if (!in_array($table,$allowed,true)) return 0;
    try { return (int)adm_db()->query("SELECT COUNT(*) FROM `$table`")->fetchColumn(); } catch(Throwable) { return 0; }
}
function adm_table_exists(string $table): bool {
    // Native PDO/MySQL prepared statements do not reliably accept placeholders
    // in SHOW TABLES ... LIKE on MySQL 5.7. Query information_schema instead.
    if ($table === '' || !preg_match('/^[A-Za-z0-9_]+$/', $table)) return false;
    try {
        $st = adm_db()->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $st->execute([$table]);
        return (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) {
        adm_log('TABLE_EXISTS_ERROR', ['table'=>$table, 'error'=>$e->getMessage()]);
        return false;
    }
}
function adm_log(string $message, array $ctx=[]): void {
    $line='['.date('c').'] '.$message.($ctx?' '.json_encode($ctx,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES):'').PHP_EOL;
    @file_put_contents(COTATIVA_ROOT.'/storage/logs/admin.log',$line,FILE_APPEND|LOCK_EX);
}
function adm_mask(string $value): string { if ($value==='') return ''; $n=strlen($value); return $n<=8?str_repeat('•',$n):substr($value,0,4).str_repeat('•',max(4,$n-8)).substr($value,-4); }

function adm_icon(string $name): string {
    $icons=[
      'dashboard'=>'<path d="M3 13h8V3H3v10Zm10 8h8V11h-8v10ZM3 21h8v-6H3v6Zm10-12h8V3h-8v6Z"/>',
      'site'=>'<path d="M3 5h18v14H3zM3 9h18M7 7h.01M10 7h.01"/>',
      'seo'=>'<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4M8 11l2 2 4-4"/>',
      'marketing'=>'<path d="M4 13V9l13-5v14L4 13zM4 13l2 7h4l-2-6M19 8a4 4 0 0 1 0 6"/>',
      'ai'=>'<path d="m12 3 1.2 3.8L17 8l-3.8 1.2L12 13l-1.2-3.8L7 8l3.8-1.2L12 3zM5 15l.7 2.3L8 18l-2.3.7L5 21l-.7-2.3L2 18l2.3-.7L5 15zM19 13l.5 1.5L21 15l-1.5.5L19 17l-.5-1.5L17 15l1.5-.5L19 13z"/>',
      'automation'=>'<path d="M4 12a8 8 0 0 1 14-5M20 12a8 8 0 0 1-14 5M18 3v4h-4M6 21v-4h4"/>',
      'deploy'=>'<path d="M12 3v12M7 10l5 5 5-5M4 18v3h16v-3"/>',
      'system'=>'<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-2.8 2.8-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.6v.2h-4V21a1.7 1.7 0 0 0-1-1.6 1.7 1.7 0 0 0-1.9.3l-.1.1L4.2 17l.1-.1a1.7 1.7 0 0 0 .3-1.9A1.7 1.7 0 0 0 3 14H2.8v-4H3a1.7 1.7 0 0 0 1.6-1 1.7 1.7 0 0 0-.3-1.9L4.2 7 7 4.2l.1.1A1.7 1.7 0 0 0 9 4.6a1.7 1.7 0 0 0 1-1.6v-.2h4V3a1.7 1.7 0 0 0 1 1.6 1.7 1.7 0 0 0 1.9-.3l.1-.1L19.8 7l-.1.1a1.7 1.7 0 0 0-.3 1.9 1.7 1.7 0 0 0 1.6 1h.2v4H21a1.7 1.7 0 0 0-1.6 1Z"/>',
      'logout'=>'<path d="M10 17l5-5-5-5M15 12H3M14 3h6a1 1 0 0 1 1 1v16a1 1 0 0 1-1 1h-6"/>',
    ];
    return '<svg viewBox="0 0 24 24" aria-hidden="true">'.($icons[$name]??$icons['site']).'</svg>';
}
