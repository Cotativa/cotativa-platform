<?php

declare(strict_types=1);

// Read-only structural and pure export regression test. No network, DB, email,
// external API calls, or deployment.
$root=dirname(__DIR__);
$read=static function(string $p) use($root):string {
    $s=file_get_contents($root.'/'.$p);
    if($s===false)throw new RuntimeException('Missing '.$p);
    return $s;
};
require $root.'/admin/app/site_intelligence_export.php';
$filename=adm_si_export_filename(['host'=>'masteraquecedor.com.br','scan_id'=>512]);
if($filename!=='cotativa-site-intelligence-masteraquecedor.com.br-scan-512'){
    throw new RuntimeException('Incorrect scan export filename: '.$filename);
}
$files=[
    'history'=>$read('admin/app/site_intelligence.php'),
    'history_js'=>$read('admin/assets/site-intelligence.js'),
    'history_css'=>$read('admin/assets/site-intelligence.css'),
    'finance'=>$read('admin/app/finance_mailer.php'),
    'finance_ui'=>$read('admin/app/finance_communications.php'),
    'finance_endpoint'=>$read('admin/billing-lab.php'),
];
$checks=[
    'All-scans lightweight pagination'=>str_contains($files['history'],'function adm_site_intelligence_history_page(')
        &&str_contains($files['history'],'SELECT id,host,target_url,status,mode,origin,provider,overall_score,'),
    'Host search queries DB'=>str_contains($files['history'],'host LIKE ?'),
    'All scans have a page navigator'=>str_contains($files['history'],'si-history-pagination'),
    'ZIP button per completed scan'=>str_contains($files['history'],'si-history-zip-form')
        &&str_contains($files['history'],"if(\$rowStatus==='done')"),
    'Direct dedicated sales SMTP link'=>str_contains($files['history'],"adm_url('diagnostic-sales')"),
    'Global DB filtering JS'=>str_contains($files['history_js'],'siHistoryFilterUrl'),
    'Empty placeholder hidden'=>str_contains($files['history_css'],'.si-history-empty-filter[hidden]'),
    'Financial sender saved before retest'=>str_contains($files['finance'],'$needsTest=$autoRequested')
        &&str_contains($files['finance'],'if($needsTest)$auto=false;'),
    'Finance backlog allowed after SMTP test'=>str_contains($files['finance'],'if($force&&trim(')
        &&str_contains($files['finance'],'if(empty($cfg[\'enabled\'])||(!$force'),
    'Queue consent on server'=>str_contains($files['finance_endpoint'],'confirm_pending'),
    'Queue consent in UI'=>str_contains($files['finance_ui'],'Revalidar e retomar fila')
        &&str_contains($files['finance_ui'],'fl-recover-consent'),
];
foreach($checks as $name=>$ok)if(!$ok)throw new RuntimeException('Regression guard: '.$name);
echo "COTATIVA_SI_HISTORY_FINANCE_SMOKE_OK\n";
