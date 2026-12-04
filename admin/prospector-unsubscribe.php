<?php

declare(strict_types=1);

define('COTATIVA_SKIP_SESSION',true);
require __DIR__.'/app/core.php';
require __DIR__.'/app/prospector_agents/portfolio.php';
require __DIR__.'/app/prospector_agents/guardian.php';

header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow, noarchive');

$id=max(0,(int)($_GET['id']??0));
$token=trim((string)($_GET['token']??''));
$ok=false;$company='';

try{
    if($id<=0||$token==='') throw new RuntimeException('Link inválido.');
    $st=adm_db()->prepare("SELECT id,name,email FROM prospector_leads WHERE id=? LIMIT 1");
    $st->execute([$id]);
    $lead=$st->fetch();
    if(!$lead) throw new RuntimeException('Contato não encontrado.');
    $email=strtolower(trim((string)$lead['email']));
    $expected=adm_prospector_unsubscribe_token((int)$lead['id'],$email);
    if(!hash_equals($expected,$token)) throw new RuntimeException('Link inválido.');

    $company=trim((string)$lead['name']);
    adm_prospector_suppress_email($email,'optout','unsubscribe_link',(int)$lead['id'],['public_unsubscribe'=>true]);
    adm_db()->prepare("UPDATE prospector_leads SET status='discarded',updated_at=NOW() WHERE id=?")->execute([$id]);
    $ok=true;
}catch(Throwable $e){
    http_response_code(400);
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive">
<title><?=$ok?'Contato removido':'Link inválido'?> | Cotativa</title>
</head>
<body style="margin:0;background:#f3f6f9;font-family:Arial,Helvetica,sans-serif;color:#17324c">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
<tr><td align="center" style="padding:48px 18px">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:620px;background:#fff;border:1px solid #e1e8ef;border-radius:22px;overflow:hidden">
<tr><td style="padding:26px 30px;background:#071a2b">
<div style="font-size:24px;font-weight:900;letter-spacing:.14em;color:#fff">COTATIVA<span style="color:#39d98a">.</span></div>
<div style="margin-top:5px;color:#8fddb7;font-size:10px;font-weight:700;letter-spacing:.12em">TECNOLOGIA PARA NEGÓCIOS</div>
</td></tr>
<tr><td style="padding:34px 30px">
<?php if($ok): ?>
<div style="display:inline-block;padding:6px 10px;border-radius:999px;background:#e9f8f0;color:#207a4d;font-size:10px;font-weight:900;letter-spacing:.08em">PREFERÊNCIA ATUALIZADA</div>
<h1 style="margin:14px 0 10px;font-size:28px;line-height:1.2;color:#14273a">Contato removido da prospecção</h1>
<p style="margin:0;color:#5e7183;font-size:14px;line-height:1.7">A Cotativa registrou sua preferência<?= $company!==''?' para '.htmlspecialchars($company,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'):'' ?>. Novos e-mails automáticos de prospecção para este endereço foram bloqueados.</p>
<?php else: ?>
<div style="display:inline-block;padding:6px 10px;border-radius:999px;background:#fff2f2;color:#9f3947;font-size:10px;font-weight:900;letter-spacing:.08em">LINK INVÁLIDO</div>
<h1 style="margin:14px 0 10px;font-size:28px;line-height:1.2;color:#14273a">Não foi possível atualizar</h1>
<p style="margin:0;color:#5e7183;font-size:14px;line-height:1.7">Este link não é válido ou já não corresponde a um contato da prospecção.</p>
<?php endif; ?>
</td></tr>
<tr><td style="padding:18px 30px;border-top:1px solid #edf1f4;color:#8b99a6;font-size:11px;text-align:center">Cotativa · O meu negócio é vender o seu.</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
