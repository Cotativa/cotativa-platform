<?php

require __DIR__ . '/app/core.php';

if (!adm_installed()) {
    header('Location: /admin/install/');
    exit;
}

adm_require_auth();

require_once __DIR__ . '/app/finance_documents.php';
require __DIR__ . '/app/finance_lab.php';
require_once __DIR__ . '/app/finance_communications.php';
require_once __DIR__ . '/app/gemini.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        adm_csrf_check();
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'finance_lab_client_create') {
            $clientId = finance_lab_save_client($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&saved=1');
            exit;
        }
        if ($action === 'finance_lab_client_update') {
            $clientId = finance_lab_update_client($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&client_updated=1#client-contact');
            exit;
        }
        if ($action === 'finance_lab_contract_create') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            finance_lab_save_contract($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&contract_saved=1');
            exit;
        }
        if ($action === 'finance_lab_contract_update') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            finance_lab_update_contract($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&contract_updated=1');
            exit;
        }
        if ($action === 'finance_lab_ai_description') {
            $generated = finance_lab_generate_contract_description($_POST);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array(
                'ok'=>true,
                'description'=>$generated['description'] ?? '',
                'model'=>$generated['model'] ?? '',
                'fallback_used'=>!empty($generated['fallback_used'])
            ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        if ($action === 'finance_lab_competency_create') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            finance_lab_save_competency($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&charge_saved=1');
            exit;
        }
        if ($action === 'finance_lab_payment_method_save') {
            finance_lab_save_payment_method($_POST);
            header('Location: /admin/billing-lab.php?method_saved=1');
            exit;
        }
        if ($action === 'finance_lab_share_create') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $_SESSION['finance_lab_share_ready'] = finance_lab_create_share_link($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&share_ready=1');
            exit;
        }
        if ($action === 'finance_lab_payment_confirm') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            finance_lab_confirm_proof($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&payment_confirmed=1');
            exit;
        }
        if ($action === 'finance_lab_proof_reject') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            finance_lab_reject_proof($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&proof_rejected=1');
            exit;
        }
        if ($action === 'finance_lab_one_off_create') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            finance_lab_save_one_off($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&one_off_saved=1');
            exit;
        }
        if ($action === 'finance_lab_one_off_update') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $oneOffId = (int)($_POST['one_off_id'] ?? 0);
            finance_lab_update_one_off($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&one_off_updated=1#one-off-' . $oneOffId);
            exit;
        }
        if ($action === 'finance_lab_one_off_receive') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            finance_lab_receive_one_off($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&one_off_received=1');
            exit;
        }
        if ($action === 'finance_lab_manual_payment_create') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            finance_lab_register_manual_payment($_POST,$_FILES['payment_proof'] ?? null);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&manual_payment_saved=1');
            exit;
        }
        if ($action === 'finance_lab_movement_update') {
            $result = finance_lab_update_movement($_POST);
            header('Location: /admin/billing-lab.php?year=' . (int)$result['year'] . '&month=' . (int)$result['month'] . '&movement_updated=1#finance-movements');
            exit;
        }
        if ($action === 'finance_lab_document_statement_create') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $_SESSION['finance_lab_document_ready'] = finance_documents_generate_statement($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&document_saved=1');
            exit;
        }
        if ($action === 'finance_lab_document_receipt_create') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $_SESSION['finance_lab_document_ready'] = finance_documents_generate_receipt($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&document_saved=1');
            exit;
        }
        if ($action === 'finance_lab_document_share_create') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $_SESSION['finance_lab_document_share_ready'] = finance_documents_create_share_link($_POST);
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&document_share_ready=1');
            exit;
        }
        if ($action === 'finance_lab_comms_prepare') {
            $_SESSION['finance_lab_comms_ready'] = finance_comms_prepare_queue();
            header('Location: /admin/billing-lab.php#finance-communications');
            exit;
        }
        if ($action === 'finance_lab_comms_mark_sent') {
            finance_comms_mark_sent($_POST);
            $_SESSION['finance_lab_comms_sent'] = 1;
            header('Location: /admin/billing-lab.php#finance-communications');
            exit;
        }
        if ($action === 'finance_lab_comms_snooze') {
            finance_comms_snooze($_POST);
            $_SESSION['finance_lab_comms_snoozed'] = 1;
            header('Location: /admin/billing-lab.php#finance-communications');
            exit;
        }
        if ($action === 'finance_lab_comms_dismiss') {
            finance_comms_dismiss($_POST);
            $_SESSION['finance_lab_comms_dismissed'] = 1;
            header('Location: /admin/billing-lab.php#finance-communications');
            exit;
        }
        if ($action === 'finance_lab_comms_templates_save') {
            finance_comms_save_templates($_POST);
            $_SESSION['finance_lab_comms_templates_saved'] = 1;
            header('Location: /admin/billing-lab.php#finance-communications');
            exit;
        }
        if ($action === 'finance_lab_smtp_save') {
            $_SESSION['finance_lab_smtp_saved'] = finance_mailer_save_config($_POST);
            header('Location: /admin/billing-lab.php#finance-smtp');
            exit;
        }
        if ($action === 'finance_lab_smtp_test') {
            $_SESSION['finance_lab_smtp_test'] = finance_mailer_test((string)($_POST['test_recipient'] ?? ''));
            header('Location: /admin/billing-lab.php#finance-smtp');
            exit;
        }
        if ($action === 'finance_lab_mp_save') {
            $_SESSION['finance_lab_mp_saved'] = finance_mp_save_config($_POST);
            header('Location: /admin/billing-lab.php#finance-mercado-pago');
            exit;
        }
        if ($action === 'finance_lab_mp_test') {
            $_SESSION['finance_lab_mp_test'] = finance_mp_test_connection();
            header('Location: /admin/billing-lab.php#finance-mercado-pago');
            exit;
        }
        if ($action === 'finance_lab_mp_quality_create') {
            $_SESSION['finance_lab_mp_quality'] = finance_mp_create_quality_test_order();
            header('Location: /admin/billing-lab.php#finance-mercado-pago');
            exit;
        }
        if ($action === 'finance_lab_mp_test_rollback') {
            $_SESSION['finance_lab_mp_rollback'] = finance_mp_rollback_test_order((string)($_POST['mp_order_id'] ?? ''));
            header('Location: /admin/billing-lab.php#finance-mercado-pago');
            exit;
        }
        if ($action === 'finance_lab_mp_test_payment_cleanup') {
            $clientId=(int)($_POST['client_id'] ?? 0);
            $_SESSION['finance_lab_mp_sandbox_cleaned'] = finance_mp_rollback_test_payment(
                (int)($_POST['payment_id'] ?? 0),
                $clientId
            );
            header('Location: /admin/billing-lab.php?client=' . $clientId . '#finance-payments');
            exit;
        }
        if ($action === 'finance_lab_smtp_dispatch_now') {
            if((string)($_POST['confirm_pending']??'')!=='1'){
                throw new RuntimeException('Confirme a revisão de destinatários e cobranças antes de retomar os e-mails pendentes.');
            }
            $cfg=finance_mailer_config();
            if(empty($cfg['enabled'])||empty($cfg['password_configured'])||
                empty($cfg['last_test_ok_at'])){
                throw new RuntimeException('Salve a nova conta e envie um e-mail de teste com sucesso antes de retomar a fila.');
            }
            $_SESSION['finance_lab_smtp_dispatch'] = finance_mailer_auto_dispatch(20,true);
            header('Location: /admin/billing-lab.php#finance-smtp');
            exit;
        }
        throw new RuntimeException('Acao nao permitida no Finance Lab.');
    } catch (Throwable $e) {
        $failedAction = (string)($_POST['action'] ?? '');
        adm_log('FINANCE_LAB_ACTION_ERROR',array('action'=>$failedAction,'error'=>$e->getMessage()));
        if (in_array($failedAction,array('finance_lab_mp_save','finance_lab_mp_test','finance_lab_mp_quality_create','finance_lab_mp_test_rollback','finance_lab_mp_test_payment_cleanup'),true)) {
            $_SESSION['finance_lab_mp_error'] = $e->getMessage();
            header('Location: /admin/billing-lab.php#finance-mercado-pago');
            exit;
        }
        if (in_array($failedAction,array('finance_lab_smtp_save','finance_lab_smtp_test','finance_lab_smtp_dispatch_now'),true)) {
            $_SESSION['finance_lab_smtp_error'] = $e->getMessage();
            header('Location: /admin/billing-lab.php#finance-smtp');
            exit;
        }
        if ($failedAction === 'finance_lab_client_update') {
            $clientId=(int)($_POST['client_id'] ?? 0);
            $_SESSION['finance_lab_client_edit_error']=$e->getMessage();
            $_SESSION['finance_lab_client_edit_old']=array(
                'name'=>(string)($_POST['name'] ?? ''),
                'company_name'=>(string)($_POST['company_name'] ?? ''),
                'email'=>(string)($_POST['email'] ?? ''),
                'whatsapp'=>(string)($_POST['whatsapp'] ?? ''),
                'phone'=>(string)($_POST['phone'] ?? ''),
                'document'=>(string)($_POST['document'] ?? ''),
                'notes'=>(string)($_POST['notes'] ?? ''),
                'active'=>!empty($_POST['active'])?1:0
            );
            header('Location: /admin/billing-lab.php?client='.$clientId.'&edit_client=1#client-contact');
            exit;
        }
        if ($failedAction === 'finance_lab_ai_description') {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array(
                'ok'=>false,
                'message'=>$e->getMessage()
            ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        if ($failedAction === 'finance_lab_competency_create') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $_SESSION['finance_lab_charge_error'] = $e->getMessage();
            $_SESSION['finance_lab_charge_old'] = array(
                'contract_id'=>(string)($_POST['contract_id'] ?? ''),
                'competence_month'=>(string)($_POST['competence_month'] ?? ''),
                'installment_amount'=>is_array($_POST['installment_amount'] ?? null) ? $_POST['installment_amount'] : array(),
                'installment_due'=>is_array($_POST['installment_due'] ?? null) ? $_POST['installment_due'] : array()
            );
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&new_charge=1');
            exit;
        }
        if ($failedAction === 'finance_lab_payment_method_save') {
            $_SESSION['finance_lab_method_error'] = $e->getMessage();
            $_SESSION['finance_lab_method_old'] = array(
                'payment_method_id'=>(string)($_POST['payment_method_id'] ?? ''),
                'label'=>(string)($_POST['label'] ?? ''),
                'method_type'=>(string)($_POST['method_type'] ?? 'pix'),
                'recipient_name'=>(string)($_POST['recipient_name'] ?? ''),
                'bank_name'=>(string)($_POST['bank_name'] ?? ''),
                'agency'=>(string)($_POST['agency'] ?? ''),
                'account_number'=>(string)($_POST['account_number'] ?? ''),
                'account_type'=>(string)($_POST['account_type'] ?? ''),
                'pix_key'=>(string)($_POST['pix_key'] ?? ''),
                'pix_key_type'=>(string)($_POST['pix_key_type'] ?? ''),
                'payment_url'=>(string)($_POST['payment_url'] ?? ''),
                'instructions'=>(string)($_POST['instructions'] ?? ''),
                'active'=>(string)($_POST['active'] ?? '1')
            );
            $target = '/admin/billing-lab.php?new_method=1';
            $methodId = (int)($_POST['payment_method_id'] ?? 0);
            if ($methodId > 0) $target = '/admin/billing-lab.php?edit_method=' . $methodId;
            header('Location: ' . $target);
            exit;
        }
        if ($failedAction === 'finance_lab_share_create') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $_SESSION['finance_lab_share_error'] = $e->getMessage();
            header('Location: /admin/billing-lab.php?client=' . $clientId);
            exit;
        }
        if ($failedAction === 'finance_lab_payment_confirm' || $failedAction === 'finance_lab_proof_reject') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $_SESSION['finance_lab_share_error'] = $e->getMessage();
            header('Location: /admin/billing-lab.php?client=' . $clientId);
            exit;
        }
        if ($failedAction === 'finance_lab_one_off_create') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $_SESSION['finance_lab_one_off_error'] = $e->getMessage();
            $_SESSION['finance_lab_one_off_old'] = array(
                'source_client_id'=>(string)($_POST['source_client_id'] ?? ''),
                'entry_type'=>(string)($_POST['entry_type'] ?? 'extra_service'),
                'title'=>(string)($_POST['title'] ?? ''),
                'description'=>(string)($_POST['description'] ?? ''),
                'amount'=>(string)($_POST['amount'] ?? ''),
                'competence_month'=>(string)($_POST['competence_month'] ?? ''),
                'due_date'=>(string)($_POST['due_date'] ?? ''),
                'received_now'=>(string)($_POST['received_now'] ?? '0'),
                'payment_method_id'=>(string)($_POST['payment_method_id'] ?? ''),
                'paid_on'=>(string)($_POST['paid_on'] ?? '')
            );
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&new_one_off=1');
            exit;
        }
        if ($failedAction === 'finance_lab_one_off_update') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $oneOffId = (int)($_POST['one_off_id'] ?? 0);
            $_SESSION['finance_lab_one_off_edit_error'] = $e->getMessage();
            $_SESSION['finance_lab_one_off_edit_id'] = $oneOffId;
            $_SESSION['finance_lab_one_off_edit_old'] = array(
                'source_client_id'=>(string)($_POST['source_client_id'] ?? ''),
                'entry_type'=>(string)($_POST['entry_type'] ?? 'extra_service'),
                'title'=>(string)($_POST['title'] ?? ''),
                'description'=>(string)($_POST['description'] ?? ''),
                'amount'=>(string)($_POST['amount'] ?? ''),
                'competence_month'=>(string)($_POST['competence_month'] ?? ''),
                'due_date'=>(string)($_POST['due_date'] ?? '')
            );
            header('Location: /admin/billing-lab.php?client=' . $clientId . '&edit_one_off=' . $oneOffId . '#one-off-' . $oneOffId);
            exit;
        }
        if ($failedAction === 'finance_lab_one_off_receive') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $_SESSION['finance_lab_one_off_error'] = $e->getMessage();
            header('Location: /admin/billing-lab.php?client=' . $clientId);
            exit;
        }
        if ($failedAction === 'finance_lab_manual_payment_create') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $_SESSION['finance_lab_manual_payment_error'] = $e->getMessage();
            header('Location: /admin/billing-lab.php?client=' . $clientId);
            exit;
        }
        if ($failedAction === 'finance_lab_movement_update') {
            $paymentId = (int)($_POST['payment_id'] ?? 0);
            $year = (int)($_POST['return_year'] ?? date('Y'));
            $month = (int)($_POST['return_month'] ?? date('n'));
            $_SESSION['finance_lab_movement_error'] = $e->getMessage();
            $_SESSION['finance_lab_movement_id'] = $paymentId;
            $_SESSION['finance_lab_movement_old'] = array(
                'paid_on'=>(string)($_POST['paid_on'] ?? ''),
                'competence_month'=>(string)($_POST['competence_month'] ?? '')
            );
            header('Location: /admin/billing-lab.php?year=' . $year . '&month=' . $month . '&edit_movement=' . $paymentId . '#movement-' . $paymentId);
            exit;
        }
        if (in_array($failedAction,array('finance_lab_document_statement_create','finance_lab_document_receipt_create','finance_lab_document_share_create'),true)) {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $_SESSION['finance_lab_document_error'] = $e->getMessage();
            header('Location: /admin/billing-lab.php?client=' . $clientId);
            exit;
        }
        if (in_array($failedAction,array('finance_lab_comms_prepare','finance_lab_comms_mark_sent','finance_lab_comms_snooze','finance_lab_comms_dismiss','finance_lab_comms_templates_save'),true)) {
            $_SESSION['finance_lab_comms_error'] = $e->getMessage();
            header('Location: /admin/billing-lab.php#finance-communications');
            exit;
        }
        if (in_array($failedAction,array('finance_lab_mp_save','finance_lab_mp_test'),true)) {
            $_SESSION['finance_lab_mp_error'] = $e->getMessage();
            header('Location: /admin/billing-lab.php#finance-mercado-pago');
            exit;
        }
        if ($failedAction === 'finance_lab_contract_create' || $failedAction === 'finance_lab_contract_update') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $contractId = (int)($_POST['contract_id'] ?? 0);
            $_SESSION['finance_lab_contract_error'] = $e->getMessage();
            $_SESSION['finance_lab_contract_old'] = array(
                'services'=>is_array($_POST['services'] ?? null) ? $_POST['services'] : array(),
                'custom_service'=>(string)($_POST['custom_service'] ?? ''),
                'monthly_amount'=>(string)($_POST['monthly_amount'] ?? ''),
                'billing_day'=>(string)($_POST['billing_day'] ?? ''),
                'starts_on'=>(string)($_POST['starts_on'] ?? ''),
                'description'=>(string)($_POST['description'] ?? ''),
                'status'=>(string)($_POST['status'] ?? 'active')
            );
            $target = '/admin/billing-lab.php?client=' . $clientId;
            if ($failedAction === 'finance_lab_contract_update' && $contractId > 0) {
                $target .= '&edit_contract=' . $contractId;
            } else {
                $target .= '&new_contract=1';
            }
            header('Location: ' . $target);
            exit;
        }
        $_SESSION['finance_lab_error'] = $e->getMessage();
        $_SESSION['finance_lab_old'] = array(
            'name'=>(string)($_POST['name'] ?? ''),
            'company_name'=>(string)($_POST['company_name'] ?? ''),
            'whatsapp'=>(string)($_POST['whatsapp'] ?? ''),
            'email'=>(string)($_POST['email'] ?? ''),
            'document'=>(string)($_POST['document'] ?? ''),
            'phone'=>(string)($_POST['phone'] ?? ''),
            'notes'=>(string)($_POST['notes'] ?? '')
        );
        header('Location: /admin/billing-lab.php?create=1');
        exit;
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    try {
        $recurringSync=finance_lab_auto_generate_recurring(true,'finance_lab_open');
        if(!empty($recurringSync['created']) || !empty($recurringSync['repaired']) || !empty($recurringSync['reconciled']) || !empty($recurringSync['errors'])){
            adm_log('FINANCE_RECURRING_FINANCE_LAB_SYNC',$recurringSync);
        }
    } catch (Throwable $e) {
        adm_log('FINANCE_RECURRING_FINANCE_LAB_SYNC_ERROR',array('error'=>$e->getMessage()));
    }

    try {
        $communicationSync=finance_comms_prepare_queue('finance_lab_open');
        if(!empty($communicationSync['created'])){
            adm_log('FINANCE_COMMS_FINANCE_LAB_SYNC',$communicationSync);
        }
        // Do not send email during an HTTP GET: viewing a client, dashboard
        // or history must not trigger external financial notifications.
        // The authenticated Finance Lab retains explicit POST actions;
        // automatic SMTP dispatch belongs exclusively to cron/worker.php.
    } catch (Throwable $e) {
        adm_log('FINANCE_COMMS_FINANCE_LAB_SYNC_ERROR',array('error'=>$e->getMessage()));
    }
}

?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Finance Lab | Cotativa</title>
<script src="<?php echo adm_e(adm_asset('theme-init.js')); ?>"></script>
<link rel="stylesheet" href="<?php echo adm_e(adm_asset('admin.css')); ?>">
<link rel="stylesheet" href="<?php echo adm_e(adm_asset('themes.css')); ?>">
<link rel="stylesheet" href="<?php echo adm_e(adm_asset('finance-lab.css')); ?>">
</head>
<body class="finance-lab-body">
<?php finance_lab_render(); ?>
<script src="<?php echo adm_e(adm_asset('finance-lab.js')); ?>" defer></script>
</body>
</html>
