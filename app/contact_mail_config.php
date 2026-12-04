<?php

declare(strict_types=1);

/**
 * Public contact-mail settings adapter. Credentials are never included here.
 *
 * Preserve any existing host-side config/mail.php: it may query the local
 * database and can keep its original behavior. Without that optional file,
 * use the already configured site address and the site's own domain.
 *
 * This function only resolves settings. It does not send messages, query the
 * database directly, update settings, log secrets, or touch the filesystem.
 *
 * @return array{to:string,from:string,source:string}
 */
function cot_contact_mail_config(array $siteConfig, ?string $localFile = null): array
{
    $localFile ??= dirname(__DIR__) . '/config/mail.php';
    $mailConfig = [];
    $hasLocalConfig = is_file($localFile) && is_readable($localFile);
    if ($hasLocalConfig) {
        // Existing HostGator file is treated as configuration, never mirrored
        // to GitHub and never overwritten by the public deployment allowlist.
        $loaded = require $localFile;
        if (is_array($loaded)) {
            $mailConfig = $loaded;
        }
    }

    $host = (string)(parse_url((string)($siteConfig['base_url'] ?? ''), PHP_URL_HOST) ?: 'localhost');
    $to = (string)($mailConfig['to'] ?? ($siteConfig['email'] ?? ''));
    $from = (string)($mailConfig['from'] ?? ('site@' . $host));

    return [
        'to' => $to,
        'from' => $from,
        'source' => $hasLocalConfig ? 'host-config' : 'site-default',
    ];
}
