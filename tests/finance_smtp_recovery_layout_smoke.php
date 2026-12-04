<?php

declare(strict_types=1);

// Isolated regression test for the Finance Lab SMTP recovery layout.
// No database access, SMTP, API calls, or payment mutations.
$root=dirname(__DIR__);
$html=file_get_contents($root.'/admin/app/finance_communications.php');
$css=file_get_contents($root.'/admin/assets/finance-lab.css');
if(!is_string($html)||!is_string($css))throw new RuntimeException('Missing Finance Lab assets.');

$start=strpos($html,"    echo '<div class=\"fl-smtp-tools\">';");
$end=strpos($html,"    echo '</div></details>';",(int)$start);
if($start===false||$end===false||$end<=$start)throw new RuntimeException('Finance SMTP markup not found.');
$block=substr($html,$start,$end-$start);

// The testing toolbar is closed BEFORE any retry/recovery form is generated.
// Previously, the recovery form became a shrinking flex item of this toolbar.
$toolbarClose=strpos($block,"    echo '</div>';\n\n    \$manualReady=");
$recoveryStart=strpos($block,"    echo '<section class=\"fl-smtp-recovery-panel\"");
$recoverForm=strpos($block,"    if(\$manualReady){");
if($toolbarClose===false||$recoveryStart===false||$recoverForm===false||
   $toolbarClose>=$recoveryStart||$recoveryStart>=$recoverForm){
    throw new RuntimeException('Recovery form is not isolated from SMTP test flex toolbar.');
}
$checks=[
  'Separate accessible recovery heading'=>str_contains($block,'aria-labelledby=\"fl-smtp-recovery-title\"'),
  'Own recovery section'=>str_contains($block,'fl-smtp-recovery-panel'),
  'Consent has a matching checkbox ID'=>str_contains($block,'for=\"fl-recover-consent\"')
      &&str_contains($block,'id=\"fl-recover-consent\"'),
  'Manual action still protected'=>str_contains($block,'name=\"confirm_pending\"')
      &&str_contains($block,'onsubmit=\"return confirm('),
  'Normal font and readable text'=>str_contains($css,'.fl-smtp-recovery-head p{')
      &&str_contains($css,'.fl-recover-consent>span{'),
  'Checkbox dimensions bounded'=>str_contains($css,'.fl-recover-consent input[type=\"checkbox\"]')
      &&str_contains($css,'width:18px;height:18px;'),
  'Recovery form always fills the available width'=>str_contains($css,'.fl-smtp-body .fl-smtp-recover{')
      &&str_contains($css,'width:100%;max-width:100%;min-width:0;'),
  'Mobile layout collapses correctly'=>str_contains($css,'@media(max-width:800px)')
      &&str_contains($css,'flex-direction:column;align-items:stretch;gap:13px'),
];
foreach($checks as $name=>$ok){
    if(!$ok)throw new RuntimeException('SMTP recovery layout regression: '.$name);
}
echo "FINANCE_SMTP_RECOVERY_LAYOUT_OK\n";
