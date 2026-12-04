<?php

declare(strict_types=1);

/**
 * Regression: a valid authenticated /admin/api/prospector-mail-accounts.php
 * request must reach JSON response. Requiring mail-intelligence after
 * prospector.php previously triggered a fatal "Cannot redeclare" before
 * mode=diagnose or pipeline_enable had a chance to run.
 */
function ensure(bool $ok,string $message): void {
    if(!$ok)throw new RuntimeException($message);
}
$root=dirname(__DIR__);
$api=file_get_contents($root.'/admin/api/prospector-mail-accounts.php');
$main=file_get_contents($root.'/admin/app/prospector.php');
$module=file_get_contents($root.'/admin/app/prospector_mail_intelligence.php');
$js=file_get_contents($root.'/admin/assets/prospector-mail-accounts.js');
ensure(is_string($api)&&is_string($main)&&is_string($module)&&is_string($js),'Could not load source');
ensure(str_contains($main,"require_once __DIR__ . '/prospector_mail_intelligence.php';"),
    'Prospector master file must declare one idempotent Mail Intelligence include');
ensure(!str_contains($api,"require dirname(__DIR__).'/app/prospector_mail_intelligence.php';"),
    'Unconditional repeated include would produce PHP fatal and non-JSON AJAX response');
ensure(str_contains($api,"require_once dirname(__DIR__).'/app/prospector_mail_intelligence.php';"),
    'API must use idempotent include to avoid fatal redeclaration');
ensure(str_contains($api,"require_once dirname(__DIR__).'/app/prospector.php';"),
    'Master dependency must remain loaded for new campaign');
ensure(str_contains($api,"require_once dirname(__DIR__).'/app/prospector_agents/approved_outreach.php';"),
    'Premium approved-outreach functionality must remain intact');
ensure(str_contains($api,'if($mode===\'diagnose\'){'),
    'Read-only diagnostics endpoint must remain available');
ensure(str_contains($api,"'pipeline_enable','pipeline_pause'"),
    'Activation/pause routes must remain exposed');
ensure(str_contains($js,'O servidor retornou uma resposta inesperada.'),
    'Frontend regression context changed; review error decoding contract');
echo "PROSPECTOR_MAIL_AJAX_BOOTSTRAP_OK\n";
