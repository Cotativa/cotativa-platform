<?php

declare(strict_types=1);

/**
 * Cotativa Ads Intelligence P0.
 * Separate OAuth integration from the legacy google_ads AW conversion tag.
 * This module NEVER sends mutate operations to the Google Ads API.
 */
const ADM_ADS_API_VERSION = 'v26';

function adm_ads_require_admin(): void
{
    $role = strtolower((string)(adm_user()['role'] ?? ''));
    if (!in_array($role, ['admin', 'administrator', 'superadmin', 'owner'], true)) {
        throw new RuntimeException('Acesso reservado ao administrador da Cotativa.');
    }
}

function adm_ads_pilot_enabled(): bool
{
    return adm_setting('google_ads_p0_enabled', false) === true;
}

function adm_ads_require_enabled(): void
{
    adm_ads_require_admin();
    if (!adm_ads_pilot_enabled()) {
        throw new RuntimeException('Piloto Google Ads desativado nas configurações da Cotativa.');
    }
}

function adm_ads_set_pilot_enabled(bool $enabled): void
{
    adm_ads_require_admin();
    adm_set_setting('google_ads_p0_enabled', $enabled, 'bool');
    unset($_SESSION['google_ads_oauth_state']);
    adm_audit($enabled ? 'google_ads_pilot_enabled' : 'google_ads_pilot_disabled',
        'integration', 'google_ads_api');
}

function adm_ads_customer_id(string $value): string
{
    $id = str_replace('-', '', trim($value));
    if (!preg_match('/^[0-9]{10}$/', $id)) {
        throw new InvalidArgumentException('ID da conta Google Ads inválido.');
    }
    return $id;
}

function adm_ads_days(mixed $value): int
{
    return in_array((int)$value, [7, 30], true) ? (int)$value : 30;
}

function adm_ads_pilot_id(): string
{
    return (string)(adm_ads_config()['pilot_customer_id'] ?? '');
}

function adm_ads_pilot_matches(string $customerId, string $pilot): bool
{
    return $pilot !== '' && hash_equals($pilot, adm_ads_customer_id($customerId));
}

function adm_ads_assert_pilot(string $customerId): void
{
    $pilot = adm_ads_pilot_id();
    if (!adm_ads_pilot_matches($customerId, $pilot)) {
        throw new RuntimeException('Conta não autorizada para esta homologação. Configure a conta piloto Enriaquece.');
    }
}

function adm_ads_save_pilot(string $customerId, string $managerId): void
{
    adm_ads_require_admin();
    $customerId = adm_ads_customer_id($customerId);
    $managerId = trim($managerId) === '' ? '' : adm_ads_customer_id($managerId);
    if ($managerId === $customerId) $managerId = '';
    $cfg = adm_ads_config();
    $changed = (string)($cfg['pilot_customer_id'] ?? '') !== $customerId
        || (string)($cfg['pilot_login_customer_id'] ?? '') !== $managerId;
    $cfg['pilot_customer_id'] = $customerId;
    $cfg['pilot_login_customer_id'] = $managerId;
    $cfg['mode'] = 'read_only';
    adm_ads_save($cfg, adm_ads_secrets());
    if ($changed) {
        adm_db()->exec('DELETE FROM google_ads_report_cache');
        adm_db()->exec('DELETE FROM google_ads_accounts');
    }
    adm_audit('google_ads_pilot_configured', 'integration', 'google_ads_api',
        ['customer_id' => $customerId, 'has_manager' => $managerId !== '']);
}

function adm_ads_integration(): array
{
    return adm_integration('google_ads_api');
}

function adm_ads_secrets(?array $integration = null): array
{
    $integration ??= adm_ads_integration();
    $data = json_decode((string)($integration['secret'] ?? ''), true);
    return is_array($data) ? $data : [];
}

function adm_ads_config(): array
{
    $r = adm_ads_integration();
    return is_array($r['config'] ?? null) ? $r['config'] : [];
}

function adm_ads_save(array $config, array $secrets): void
{
    if (trim(adm_secret_key()) === '') {
        throw new RuntimeException('Chave de criptografia do Admin não configurada.');
    }
    adm_save_integration(
        'google_ads_api',
        'Google Ads API — somente leitura',
        true,
        $config,
        (string)json_encode($secrets, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
    );
}

function adm_ads_save_credentials(string $clientId, string $clientSecret): void
{
    adm_ads_require_admin();
    $clientId = trim($clientId);
    $clientSecret = trim($clientSecret);
    if ($clientId === '' || strlen($clientId) > 250 || !str_ends_with($clientId, '.apps.googleusercontent.com')) {
        throw new InvalidArgumentException('Informe um Client ID OAuth válido do Google Cloud.');
    }
    $old = adm_ads_integration();
    $oldConfig = is_array($old['config'] ?? null) ? $old['config'] : [];
    $oldSecrets = adm_ads_secrets($old);
    $changed = (string)($oldConfig['client_id'] ?? '') !== $clientId;
    if ($clientSecret === '' && ($changed || empty($oldSecrets['client_secret']))) {
        throw new InvalidArgumentException('Informe o Client Secret do mesmo projeto Google Cloud.');
    }
    if (strlen($clientSecret) > 600) {
        throw new InvalidArgumentException('Client Secret fora do limite esperado.');
    }
    $secret = $clientSecret !== '' ? $clientSecret : (string)$oldSecrets['client_secret'];
    $tokens = (!$changed && $clientSecret === '') ? $oldSecrets : [];
    $tokens['client_secret'] = $secret;
    $oldConfig['client_id'] = $clientId;
    $oldConfig['mode'] = 'read_only';
    adm_ads_save($oldConfig, $tokens);
    if ($changed || $clientSecret !== '') {
        adm_db()->exec('DELETE FROM google_ads_accounts');
        adm_db()->exec('DELETE FROM google_ads_report_cache');
    }
    adm_audit('google_ads_credentials_saved', 'integration', 'google_ads_api', ['reconnected_required' => $changed || $clientSecret !== '']);
}

function adm_ads_redirect_uri(): string
{
    // URI EXATA cadastrada no OAuth Client "Cotativa Ads Intelligence".
    // Não deriva de entradas do usuário ou de configurações de outro projeto.
    return 'https://cotativa.com/admin/oauth/google-ads.php';
}

function adm_ads_auth_url(): string
{
    adm_ads_require_enabled();
    $cfg = adm_ads_config();
    $secrets = adm_ads_secrets();
    if (adm_ads_pilot_id() === '') throw new RuntimeException('Configure a conta piloto da Enriaquece antes do OAuth.');
    if (empty($cfg['client_id']) || empty($secrets['client_secret'])) {
        throw new RuntimeException('Configure primeiro o Client ID e o Client Secret da Google Ads API.');
    }
    $state = bin2hex(random_bytes(24));
    $_SESSION['google_ads_oauth_state'] = [
        'hash' => hash('sha256', $state),
        'at' => time(),
        'user_id' => (int)(adm_user()['id'] ?? 0)
    ];
    $params = [
        'client_id' => (string)$cfg['client_id'],
        'redirect_uri' => adm_ads_redirect_uri(),
        'response_type' => 'code',
        'scope' => 'https://www.googleapis.com/auth/adwords',
        'access_type' => 'offline',
        'prompt' => 'consent',
        'include_granted_scopes' => 'false',
        'state' => $state
    ];
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
}

function adm_ads_oauth_token(array $params): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('cURL não está disponível na hospedagem.');
    }
    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($params),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = is_string($response) ? json_decode($response, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($json)) {
        throw new RuntimeException('A autorização do Google falhou (HTTP ' . $status . '). Verifique as credenciais e tente novamente.');
    }
    return $json;
}

function adm_ads_oauth_complete(string $code, string $state): void
{
    adm_ads_require_enabled();
    $expected = $_SESSION['google_ads_oauth_state'] ?? null;
    unset($_SESSION['google_ads_oauth_state']);
    if (!is_array($expected) || $state === ''
        || !hash_equals((string)($expected['hash'] ?? ''), hash('sha256', $state))
        || time() - (int)($expected['at'] ?? 0) > 600
        || (int)($expected['user_id'] ?? 0) !== (int)(adm_user()['id'] ?? 0)) {
        throw new RuntimeException('Autorização OAuth expirada ou inválida. Conecte novamente.');
    }
    if ($code === '') {
        throw new RuntimeException('O Google não forneceu código OAuth.');
    }
    $cfg = adm_ads_config();
    $secrets = adm_ads_secrets();
    $token = adm_ads_oauth_token([
        'grant_type' => 'authorization_code',
        'code' => $code,
        'client_id' => (string)$cfg['client_id'],
        'client_secret' => (string)$secrets['client_secret'],
        'redirect_uri' => adm_ads_redirect_uri()
    ]);
    $refresh = (string)($token['refresh_token'] ?? '');
    if ($refresh === '' || empty($token['access_token'])) {
        throw new RuntimeException('Não foi possível obter um token de acesso renovável. Revise a autorização no Google.');
    }
    $secrets['refresh_token'] = $refresh;
    $secrets['access_token'] = (string)$token['access_token'];
    $secrets['expires_at'] = time() + max(60, (int)($token['expires_in'] ?? 3600) - 90);
    $cfg['connected_at'] = date('Y-m-d H:i:s');
    adm_ads_save($cfg, $secrets);
    adm_audit('google_ads_oauth_connected', 'integration', 'google_ads_api');
}

function adm_ads_access_token(): string
{
    $cfg = adm_ads_config();
    $secrets = adm_ads_secrets();
    if (empty($cfg['client_id']) || empty($secrets['client_secret']) || empty($secrets['refresh_token'])) {
        throw new RuntimeException('Google Ads ainda não conectado. Faça a autorização OAuth.');
    }
    if (!empty($secrets['access_token']) && (int)($secrets['expires_at'] ?? 0) > time() + 90) {
        return (string)$secrets['access_token'];
    }
    $token = adm_ads_oauth_token([
        'grant_type' => 'refresh_token',
        'refresh_token' => (string)$secrets['refresh_token'],
        'client_id' => (string)$cfg['client_id'],
        'client_secret' => (string)$secrets['client_secret']
    ]);
    if (empty($token['access_token'])) throw new RuntimeException('Google não retornou access token.');
    $secrets['access_token'] = (string)$token['access_token'];
    $secrets['expires_at'] = time() + max(60, (int)($token['expires_in'] ?? 3600) - 90);
    adm_ads_save($cfg, $secrets);
    return (string)$secrets['access_token'];
}

function adm_ads_http(string $method, string $endpoint, ?array $payload = null, ?string $managerId = null): array
{
    // Validation of forbidden endpoints happens before any network/API/DB access.
    $allowed = (bool)preg_match('/^customers\/([0-9]{10})\/googleAds:searchStream$/', $endpoint, $match);
    if (!$allowed || $method !== 'POST') {
        throw new RuntimeException('Operação Google Ads não autorizada no modo leitura.');
    }
    adm_ads_require_enabled();
    adm_ads_assert_pilot($match[1]);
    $url = 'https://googleads.googleapis.com/' . ADM_ADS_API_VERSION . '/' . $endpoint;
    $headers = [
        'Authorization: Bearer ' . adm_ads_access_token(),
        'Accept: application/json'
    ];
    if ($managerId !== null && $managerId !== '') $headers[] = 'login-customer-id: ' . adm_ads_customer_id($managerId);
    if ($method === 'POST') $headers[] = 'Content-Type: application/json';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 40,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_CUSTOMREQUEST => $method
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload ?? [], JSON_THROW_ON_ERROR));
    }
    $raw = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    if ($http < 200 || $http >= 300 || !is_array($decoded)) {
        $kind = is_array($decoded) ? (string)($decoded['error']['status'] ?? 'API_ERROR') : 'NETWORK_ERROR';
        throw new RuntimeException('Google Ads API: ' . preg_replace('/[^A-Z_]/', '', strtoupper($kind)) . ' (HTTP ' . $http . '). Verifique acesso e permissões no Google Cloud.');
    }
    return $decoded;
}

function adm_ads_search(string $customerId, string $gaql, ?string $managerId = null): array
{
    $id = adm_ads_customer_id($customerId);
    $json = adm_ads_http('POST', 'customers/' . $id . '/googleAds:searchStream', ['query' => $gaql], $managerId);
    $rows = [];
    $batches = array_is_list($json) ? $json : [$json];
    foreach ($batches as $batch) {
        foreach (($batch['results'] ?? []) as $row) {
            if (is_array($row)) $rows[] = $row;
        }
    }
    return $rows;
}

function adm_ads_store_account(string $id, string $name, string $currency, string $tz, bool $manager, ?string $via): void
{
    $id = adm_ads_customer_id($id);
    $via = $via !== null ? adm_ads_customer_id($via) : null;
    $stmt = adm_db()->prepare(
        'INSERT INTO google_ads_accounts(customer_id,login_customer_id,descriptive_name,currency_code,time_zone,is_manager,last_seen_at)
         VALUES(?,?,?,?,?,?,NOW())
         ON DUPLICATE KEY UPDATE login_customer_id=VALUES(login_customer_id),descriptive_name=VALUES(descriptive_name),
         currency_code=VALUES(currency_code),time_zone=VALUES(time_zone),is_manager=VALUES(is_manager),last_seen_at=NOW()'
    );
    $stmt->execute([$id, $via, mb_substr($name ?: ('Conta ' . $id), 0, 190), substr($currency ?: 'BRL', 0, 10), substr($tz ?: 'America/Sao_Paulo', 0, 80), $manager ? 1 : 0]);
}

function adm_ads_discover(): int
{
    adm_ads_require_admin();
    $cfg = adm_ads_config();
    $pilot = adm_ads_pilot_id();
    if ($pilot === '') throw new RuntimeException('Cadastre o ID Google Ads da Enriaquece antes de consultar.');
    $via = (string)($cfg['pilot_login_customer_id'] ?? '');
    $self = adm_ads_search($pilot,
        'SELECT customer.id, customer.descriptive_name, customer.currency_code, customer.time_zone, customer.manager FROM customer LIMIT 1',
        $via !== '' ? $via : null);
    $customer = (array)($self[0]['customer'] ?? []);
    if (!$customer || (string)($customer['id'] ?? '') !== $pilot) {
        throw new RuntimeException('O Google não confirmou os dados da conta piloto informada.');
    }
    if ((bool)($customer['manager'] ?? false)) {
        throw new RuntimeException('O ID piloto precisa ser de uma conta anunciante, não MCC.');
    }
    adm_ads_store_account($pilot, (string)($customer['descriptiveName'] ?? ''),
        (string)($customer['currencyCode'] ?? 'BRL'), (string)($customer['timeZone'] ?? ''),
        false, $via !== '' ? $via : null);
    $cfg['last_discovery_at'] = date('Y-m-d H:i:s');
    adm_ads_save($cfg, adm_ads_secrets());
    adm_audit('google_ads_pilot_discovered', 'integration', 'google_ads_api',
        ['customer_id' => $pilot]);
    return 1;
}

function adm_ads_accounts(): array
{
    return adm_db()->query('SELECT customer_id,login_customer_id,descriptive_name,currency_code,time_zone,is_manager,last_seen_at
        FROM google_ads_accounts ORDER BY is_manager ASC,descriptive_name ASC,customer_id ASC')->fetchAll() ?: [];
}

function adm_ads_selected_account(string $id): array
{
    $id = adm_ads_customer_id($id);
    adm_ads_assert_pilot($id);
    $stmt = adm_db()->prepare('SELECT * FROM google_ads_accounts WHERE customer_id=? AND is_manager=0 LIMIT 1');
    $stmt->execute([$id]);
    $account = $stmt->fetch();
    if (!is_array($account)) throw new RuntimeException('Conta não disponível ou não elegível. Sincronize novamente.');
    return $account;
}

function adm_ads_campaign_report(string $id, int $days): array
{
    $account = adm_ads_selected_account($id);
    $days = adm_ads_days($days);
    $stmt = adm_db()->prepare('SELECT payload_json,fetched_at FROM google_ads_report_cache
        WHERE customer_id=? AND period_days=? AND fetched_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE) LIMIT 1');
    $stmt->execute([$account['customer_id'], $days]);
    $cached = $stmt->fetch();
    if ($cached) {
        $data = json_decode((string)$cached['payload_json'], true);
        if (is_array($data)) return ['rows' => $data, 'fetched_at' => (string)$cached['fetched_at'], 'cached' => true];
    }
    $period = $days === 7 ? 'LAST_7_DAYS' : 'LAST_30_DAYS';
    $rows = adm_ads_search((string)$account['customer_id'],
        "SELECT campaign.id, campaign.name, campaign.status, metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions
         FROM campaign WHERE campaign.status != 'REMOVED' AND segments.date DURING " . $period . " LIMIT 1000",
        (string)($account['login_customer_id'] ?? '') ?: null
    );
    $stmt = adm_db()->prepare('INSERT INTO google_ads_report_cache(customer_id,period_days,payload_json,fetched_at)
        VALUES(?,?,?,NOW()) ON DUPLICATE KEY UPDATE payload_json=VALUES(payload_json),fetched_at=NOW()');
    $stmt->execute([$account['customer_id'], $days, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    return ['rows' => $rows, 'fetched_at' => date('Y-m-d H:i:s'), 'cached' => false];
}

function adm_ads_disconnect(): void
{
    adm_ads_require_admin();
    $old = adm_ads_integration();
    $cfg = is_array($old['config'] ?? null) ? $old['config'] : [];
    $secrets = adm_ads_secrets($old);
    unset($cfg['connected_at'], $cfg['last_discovery_at']);
    unset($secrets['refresh_token'], $secrets['access_token'], $secrets['expires_at']);
    adm_ads_save($cfg, $secrets);
    adm_db()->exec('DELETE FROM google_ads_report_cache');
    adm_db()->exec('DELETE FROM google_ads_accounts');
    adm_audit('google_ads_disconnected', 'integration', 'google_ads_api');
}

function adm_ads_handle_post_action(string $action): never
{
    adm_ads_require_admin();
    if ($action === 'google_ads_enable_pilot' || $action === 'google_ads_disable_pilot') {
        $enabled = $action === 'google_ads_enable_pilot';
        adm_ads_set_pilot_enabled($enabled);
        adm_flash('success', $enabled ? 'Piloto Enriaquece ativado para administradores.' :
            'Piloto Google Ads desativado. Nenhuma nova consulta à API será feita.');
        header('Location: ' . adm_url('google-ads')); exit;
    }
    adm_ads_require_enabled();
    if ($action === 'google_ads_save_pilot') {
        adm_ads_save_pilot((string)($_POST['pilot_customer_id'] ?? ''), (string)($_POST['pilot_login_customer_id'] ?? ''));
        adm_flash('success', 'Conta piloto Enriaquece configurada. Nenhuma outra conta será consultada.');
    } elseif ($action === 'google_ads_save_credentials') {
        adm_ads_save_credentials((string)($_POST['client_id'] ?? ''), (string)($_POST['client_secret'] ?? ''));
        adm_flash('success', 'Credenciais Google Ads salvas de forma criptografada.');
    } elseif ($action === 'google_ads_connect') {
        header('Location: ' . adm_ads_auth_url()); exit;
    } elseif ($action === 'google_ads_discover') {
        $count = adm_ads_discover();
        adm_flash('success', 'Conta piloto Enriaquece identificada e autorizada (' . $count . ').');
    } elseif ($action === 'google_ads_disconnect') {
        adm_ads_disconnect();
        adm_flash('success', 'Conexão Google Ads desconectada deste painel.');
    } else {
        throw new RuntimeException('Ação Google Ads desconhecida.');
    }
    header('Location: ' . adm_url('google-ads')); exit;
}
