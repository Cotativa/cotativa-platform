<?php
declare(strict_types=1);
require __DIR__.'/app/core.php';

if(!adm_installed()){
    header('Location: /admin/install/');
    exit;
}
adm_require_auth();

require_once __DIR__.'/app/finance_email_center_view.php';

header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: SAMEORIGIN');

if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    // Explicit individual sending only; never enable bulk dispatch here.
    adm_csrf_check();
    $input=[
        'status'=>(string)($_POST['return_status']??'pending'),
        'type'=>(string)($_POST['return_type']??'all'),
        'q'=>(string)($_POST['return_q']??''),
        'page'=>(int)($_POST['return_page']??1),
        'box'=>(string)($_POST['return_box']??'settings')
    ];
    $filters=finance_email_center_filters($input);
    try{
        $action=(string)($_POST['action']??'');
        if($action==='save_daily_limit'){
            finance_mailer_daily_quota_save((int)($_POST['daily_limit']??0));
            $_SESSION['finance_email_center_notice']=['success'=>'Limite de envios do Finance Lab atualizado.'];
        }elseif($action==='save_imap'){
            finance_mailbox_save_config($_POST);
            $_SESSION['finance_email_center_notice']=['success'=>'Configuração IMAP salva. Faça o teste de conexão.'];
        }elseif($action==='test_imap'){
            finance_mailbox_test_connection();
            $_SESSION['finance_email_center_notice']=['success'=>'Conexão IMAP testada com sucesso.'];
        }elseif($action==='send_one'){
            if((string)($_POST['confirm_review']??'')!=='1'){
            throw new RuntimeException('Confira o destinatario e confirme a autorizacao do envio individual.');
        }
        $extra=(string)($_POST['manual_extra']??'')==='1';
        if($extra&&(string)($_POST['confirm_extra']??'')!=='1'){
            throw new RuntimeException('A sexta tentativa exige uma confirmacao adicional especifica.');
        }
        $id=(int)($_POST['communication_id']??0);
        $result=finance_mailer_send_one($id,$extra);
            $_SESSION['finance_email_center_notice']=[
                'success'=>'E-mail #'.(int)$result['id'].' aceito pelo SMTP e registrado como enviado. Destinatario: '.(string)$result['recipient'].'.'
            ];
        }else{
            throw new RuntimeException('Operação não permitida nesta central.');
        }
    }catch(Throwable $e){
        $_SESSION['finance_email_center_notice']=['error'=>$e->getMessage()];
        try{adm_log('FINANCE_EMAIL_CENTER_SEND_BLOCKED',['id'=>(int)($_POST['communication_id']??0),'reason'=>$e->getMessage()]);}
        catch(Throwable){}
    }
    header('Location: '.finance_email_center_url($filters).'#email-top',true,303);
    exit;
}

$filters=finance_email_center_filters($_GET);
$flash=is_array($_SESSION['finance_email_center_notice']??null)
    ?$_SESSION['finance_email_center_notice']:[];
unset($_SESSION['finance_email_center_notice']);

?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Central de E-mails | Finance Lab · Cotativa</title>
<script src="<?= adm_e(adm_asset('theme-init.js')) ?>"></script>
<link rel="stylesheet" href="<?= adm_e(adm_asset('admin.css')) ?>">
<link rel="stylesheet" href="<?= adm_e(adm_asset('themes.css')) ?>">
<link rel="stylesheet" href="<?= adm_e(adm_asset('finance-email-center.css')) ?>">
</head>
<body class="fec-body">
<?php
try{
    finance_email_center_render($filters,$flash);
}catch(Throwable $e){
    try{adm_log('FINANCE_EMAIL_CENTER_VIEW_ERROR',['error'=>$e->getMessage()]);}catch(Throwable){}
    echo '<main class="fec-fail"><h1>Não foi possível consultar a fila financeira.</h1>';
    echo '<p>A consulta não enviou nenhum e-mail. Confira a conexão com o Finance Lab e tente novamente.</p>';
    echo '<a href="/admin/billing-lab.php">Voltar ao Finance Lab</a></main>';
}
?>
</body>
</html>
