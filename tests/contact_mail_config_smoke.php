<?php

declare(strict_types=1);

/**
 * Public mail resolution contract. Does not call mail(), SMTP or MySQL.
 * Fixture local overrides return synthetic addresses only.
 */
require dirname(__DIR__) . '/app/contact_mail_config.php';

function contact_expect(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException('CONTACT_MAIL_CONFIG_SMOKE: '.$message);
}

$root=sys_get_temp_dir().'/cotativa_contact_mail_'.bin2hex(random_bytes(7));
if(!mkdir($root,0700,true))throw new RuntimeException('Cannot create fixture directory');
$site=['email'=>'contato@example.invalid','base_url'=>'https://cotativa.example.invalid'];
$mail=$root.'/mail.php';
function cot_test_db_email():string { return 'db-settings@example.invalid'; }
try {
    // No local host override; public adapter uses already available site config.
    $fallback=cot_contact_mail_config($site,$mail);
    contact_expect($fallback['source']==='site-default'
        && $fallback['to']==='contato@example.invalid'
        && $fallback['from']==='site@cotativa.example.invalid',
        'Absent override must safely use the public site address');
    contact_expect(!is_file($mail),'Public adapter may not generate a config file');

    // With an existing host file, preserve its to/from behavior.
    $raw="<?php return ['to'=>'suporte@example.invalid','from'=>'noreply@example.invalid'];";
    file_put_contents($mail,$raw);
    $local=cot_contact_mail_config($site,$mail);
    contact_expect($local['source']==='host-config'
        && $local['to']==='suporte@example.invalid'
        && $local['from']==='noreply@example.invalid',
        'Existing mail.php override must take priority');
    contact_expect(file_get_contents($mail)===$raw,
        'Loading the host override may not rewrite it');

    // File can return only to: preserve original fallback for from.
    file_put_contents($mail,"<?php return ['to'=>'destino@example.invalid'];");
    $partial=cot_contact_mail_config($site,$mail);
    contact_expect($partial['to']==='destino@example.invalid'
        && $partial['from']==='site@cotativa.example.invalid',
        'Missing from must use existing site-domain default');

    // A database-aware host override remains executable but no DB is used
    // in this smoke; it can read values already supplied by PHP scope.
    file_put_contents($mail,"<?php return ['to'=>cot_test_db_email()];");
    $dbLike=cot_contact_mail_config($site,$mail);
    contact_expect($dbLike['to']==='db-settings@example.invalid',
        'Pre-existing local PHP adapter behavior must remain available');

    $helpers=(string)file_get_contents(dirname(__DIR__).'/app/helpers.php');
    contact_expect(str_contains($helpers,"require_once __DIR__ . '/contact_mail_config.php'")
        && str_contains($helpers,'cot_contact_mail_config($config)')
        && !str_contains($helpers,"require __DIR__ . '/../config/mail.php'"),
        'Contact send function must consistently use public optional adapter');

    echo "CONTACT_MAIL_CONFIG_SMOKE_OK\n";
}finally{
    @unlink($mail);
    @rmdir($root);
}
