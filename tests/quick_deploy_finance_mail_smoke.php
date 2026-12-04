<?php

declare(strict_types=1);

// Structural smoke test: no network, DB access, SMTP send or deployment.
$root=dirname(__DIR__);
$read=static function(string $p) use ($root): string{
    $s=file_get_contents($root.'/'.$p);
    if($s===false)throw new RuntimeException('Arquivo indisponível: '.$p);
    return $s;
};
$view=$read('admin/app/views.php');
$js=$read('admin/assets/admin.js');
$api=$read('admin/api/deploy.php');
$si=$read('admin/app/site_intelligence.php');
$finance=$read('admin/app/finance_lab.php');
$comms=$read('admin/app/finance_communications.php');
$mailer=$read('admin/app/finance_mailer.php');
$required=[
 'Botão da barra dispara ação'=>str_contains($view,'data-quick-deploy-trigger')&&!str_contains($view,'class="topbar-deploy-link" href='),
 'Modal reutiliza API de deploy'=>str_contains($view,'data-deploy-one-click data-deploy-endpoint="/admin/api/deploy.php"'),
 'Cliente reutiliza o gatilho One-Click'=>str_contains($js,'trigger.click()')&&str_contains($js,"const check = await postStep('check')")&&str_contains($js,"const validate = await postStep('validate', pin)")&&str_contains($js,"const deploy = await postStep('deploy', {...pin, validated_run_id: validate.run_id})"),
 'Deploy mantém CSRF'=>str_contains($api,'adm_csrf_check();'),
 'Deploy exige administrador'=>str_contains($api,"'administrator','admin','superadmin','owner'"),
 'Site Intelligence expõe e-mail comercial'=>str_contains($si,"adm_url('diagnostic-sales')"),
 'Finance Lab expõe SMTP próprio'=>str_contains($finance,'#finance-smtp'),
 'Financeiro usa integração separada'=>str_contains($mailer,"adm_integration('finance_smtp')"),
 'Financeiro controla lembretes e agradecimento'=>str_contains($comms,"'payment_thanks'")&&str_contains($comms,"'reminder_3d'"),
];
foreach($required as $label=>$ok)if(!$ok)throw new RuntimeException('Falha: '.$label);
echo "COTATIVA_QUICK_DEPLOY_FINANCE_SMOKE_OK\n";
