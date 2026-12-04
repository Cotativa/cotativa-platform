<?php

require_once __DIR__ . '/finance_payment_allocation.php';
require_once __DIR__ . '/finance_mercado_pago.php';

function payment_portal_e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function payment_portal_money($value)
{
    return 'R$ ' . number_format((float)$value, 2, ',', '.');
}

function payment_portal_display_text($value)
{
    $text=(string)$value;
    if($text==='') return '';

    // Corrige termos legados gravados antes da padronizacao UTF-8/pt-BR,
    // sem alterar nomes de clientes, URLs ou identificadores.
    return strtr($text,array(
        'CRIACAO'=>'CRIAÇÃO',
        'Criacao'=>'Criação',
        'criacao'=>'criação',
        'MANUTENCAO'=>'MANUTENÇÃO',
        'Manutencao'=>'Manutenção',
        'manutencao'=>'manutenção',
        'PRESENCA'=>'PRESENÇA',
        'Presenca'=>'Presença',
        'presenca'=>'presença',
        'SERVICOS'=>'SERVIÇOS',
        'Servicos'=>'Serviços',
        'servicos'=>'serviços',
        'OTIMIZACAO'=>'OTIMIZAÇÃO',
        'Otimizacao'=>'Otimização',
        'otimizacao'=>'otimização',
        'GESTAO'=>'GESTÃO',
        'Gestao'=>'Gestão',
        'gestao'=>'gestão',
        'ANUNCIOS'=>'ANÚNCIOS',
        'Anuncios'=>'Anúncios',
        'anuncios'=>'anúncios',
        'CONFIGURACAO'=>'CONFIGURAÇÃO',
        'Configuracao'=>'Configuração',
        'configuracao'=>'configuração',
        'INTEGRACAO'=>'INTEGRAÇÃO',
        'Integracao'=>'Integração',
        'integracao'=>'integração',
        'AUTOMACAO'=>'AUTOMAÇÃO',
        'Automacao'=>'Automação',
        'automacao'=>'automação',
        'CONTEUDO'=>'CONTEÚDO',
        'Conteudo'=>'Conteúdo',
        'conteudo'=>'conteúdo',
        'CONTEUDOS'=>'CONTEÚDOS',
        'Conteudos'=>'Conteúdos',
        'conteudos'=>'conteúdos'
    ));
}

function payment_portal_method_type_label($type)
{
    $map = array(
        'pix'=>'PIX',
        'bank_transfer'=>'Transferência bancária',
        'mercado_pago'=>'Mercado Pago'
    );
    return isset($map[$type]) ? $map[$type] : ucfirst((string)$type);
}

function payment_portal_load($token)
{
    $token = trim((string)$token);
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    if (!adm_table_exists('billing_share_links') || !adm_table_exists('billing_payment_methods')) {
        return null;
    }

    $hash = hash('sha256',$token);
    $st = adm_db()->prepare(
        "SELECT s.*,cp.contract_id,cp.competence_date,cp.expected_amount,cp.status competency_status,
                c.name client_name,c.company_name,c.email,c.whatsapp,
                ct.title contract_title
         FROM billing_share_links s
         JOIN billing_competencies cp ON cp.id=s.competency_id
         JOIN billing_clients c ON c.id=s.client_id
         LEFT JOIN billing_contracts ct ON ct.id=cp.contract_id
         WHERE s.token_hash=? AND s.revoked_at IS NULL AND s.expires_at>=NOW()
         LIMIT 1"
    );
    $st->execute(array($hash));
    $share = $st->fetch();
    if (!$share) return null;

    $view = adm_db()->prepare(
        "UPDATE billing_share_links
         SET first_viewed_at=COALESCE(first_viewed_at,NOW()),last_viewed_at=NOW()
         WHERE id=?"
    );
    $view->execute(array((int)$share['id']));

    $charges = array();
    if (adm_table_exists('billing_charges')) {
        $paidExpr=finance_payment_effective_paid_sql('c','cp');
        $lastPaidExpr=finance_payment_effective_last_paid_sql('c','cp');
        $q = adm_db()->prepare(
            "SELECT c.*,
                    ".$paidExpr." paid_amount,
                    ".$lastPaidExpr." last_paid_at,
                    (SELECT COUNT(*) FROM billing_payments p WHERE p.charge_id=c.id) payment_count
             FROM billing_charges c
             JOIN billing_competencies cp ON cp.id=c.competency_id
             WHERE c.competency_id=?
             ORDER BY c.installment_number ASC,c.due_date ASC,c.id ASC"
        );
        $q->execute(array((int)$share['competency_id']));
        $charges = $q->fetchAll() ?: array();
    }

    $methods = array();
    $q = adm_db()->query(
        "SELECT * FROM billing_payment_methods
         WHERE active=1
         ORDER BY sort_order ASC,id ASC"
    );
    $methods = $q->fetchAll() ?: array();
    $methods=array_values(array_filter($methods,static function($method){
        if((string)($method['method_type']??'')!=='mercado_pago') return true;
        $dynamicEnabled=function_exists('finance_mp_enabled') && finance_mp_enabled();
        if($dynamicEnabled) return empty($method['payment_url']);
        return !empty($method['payment_url']);
    }));

    $selected = null;
    $selectedId = (int)($share['selected_payment_method_id'] ?? 0);
    if ($selectedId > 0) {
        foreach ($methods as $method) {
            if ((int)$method['id'] === $selectedId) {
                $selected = $method;
                break;
            }
        }
    }

    $proofs = array();
    if (adm_table_exists('billing_proofs')) {
        $q = adm_db()->prepare(
            "SELECT id,charge_id,declared_amount,original_name,status,uploaded_at
             FROM billing_proofs
             WHERE share_link_id=?
             ORDER BY id DESC"
        );
        $q->execute(array((int)$share['id']));
        $proofs = $q->fetchAll() ?: array();
    }

    return array(
        'share'=>$share,
        'charges'=>$charges,
        'methods'=>$methods,
        'selected'=>$selected,
        'proofs'=>$proofs
    );
}

function payment_portal_select_method($token, $methodId)
{
    $portal = payment_portal_load($token);
    if (!$portal) {
        throw new RuntimeException('Este link de cobrança é inválido ou expirou.');
    }

    $methodId = (int)$methodId;
    $method = null;
    foreach ($portal['methods'] as $candidate) {
        if ((int)$candidate['id'] === $methodId) {
            $method = $candidate;
            break;
        }
    }
    if (!$method) {
        throw new RuntimeException('Selecione uma forma de pagamento válida.');
    }

    $st = adm_db()->prepare(
        "UPDATE billing_share_links
         SET selected_payment_method_id=?,selected_at=NOW(),last_viewed_at=NOW()
         WHERE id=? AND revoked_at IS NULL AND expires_at>=NOW()"
    );
    $st->execute(array($methodId,(int)$portal['share']['id']));

    adm_log('PAYMENT_PORTAL_METHOD_SELECTED',array(
        'share_id'=>(int)$portal['share']['id'],
        'competency_id'=>(int)$portal['share']['competency_id'],
        'payment_method_id'=>$methodId,
        'method_type'=>(string)$method['method_type']
    ));

    return $method;
}

function payment_portal_parse_money($value)
{
    $raw = trim((string)$value);
    if ($raw === '') throw new RuntimeException('Informe o valor pago.');
    $raw = str_replace(' ', '', $raw);
    if (strpos($raw, ',') !== false) {
        $raw = str_replace('.', '', $raw);
        $raw = str_replace(',', '.', $raw);
    }
    if (!is_numeric($raw)) throw new RuntimeException('Informe um valor pago válido.');
    $amount = round((float)$raw,2);
    if ($amount <= 0) throw new RuntimeException('O valor pago precisa ser maior que zero.');
    return $amount;
}

function payment_portal_submit_proof($token, $input, $file)
{
    $portal = payment_portal_load($token);
    if (!$portal) throw new RuntimeException('Este link de cobrança é inválido ou expirou.');
    if (!$portal['selected']) throw new RuntimeException('Escolha a forma de pagamento antes de enviar o comprovante.');
    if (!adm_table_exists('billing_proofs')) throw new RuntimeException('O recebimento de comprovantes ainda não está disponível.');

    $chargeId = (int)($input['charge_id'] ?? 0);
    $charge = null;
    foreach ($portal['charges'] as $candidate) {
        if ((int)$candidate['id'] === $chargeId) {
            $charge = $candidate;
            break;
        }
    }
    if (!$charge) throw new RuntimeException('Selecione uma parcela válida.');

    $remaining = round((float)($charge['amount'] ?? 0) - (float)($charge['paid_amount'] ?? 0),2);
    if ($remaining <= 0) throw new RuntimeException('Esta parcela já está quitada.');

    $declared = payment_portal_parse_money($input['declared_amount'] ?? '');
    if ($declared > $remaining + 0.001) {
        throw new RuntimeException('O valor informado excede o saldo desta parcela.');
    }

    if (!is_array($file) || !isset($file['error'])) throw new RuntimeException('Selecione o comprovante.');
    $error = (int)$file['error'];
    if ($error !== UPLOAD_ERR_OK) {
        if ($error === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Selecione o comprovante.');
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) throw new RuntimeException('O comprovante excede o limite permitido.');
        throw new RuntimeException('Não foi possível receber o comprovante.');
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 8 * 1024 * 1024) {
        throw new RuntimeException('O comprovante deve ter no máximo 8 MB.');
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) throw new RuntimeException('Upload de comprovante inválido.');

    if (!class_exists('finfo')) {
        throw new RuntimeException('A validação segura do arquivo não está disponível no servidor.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file($tmp);
    $allowed = array(
        'application/pdf'=>'pdf',
        'image/jpeg'=>'jpg',
        'image/png'=>'png'
    );
    if (!isset($allowed[$mime])) {
        throw new RuntimeException('Envie o comprovante em PDF, JPG ou PNG.');
    }

    $pending = adm_db()->prepare(
        "SELECT COUNT(*) FROM billing_proofs
         WHERE share_link_id=? AND charge_id=? AND status='pending'"
    );
    $pending->execute(array((int)$portal['share']['id'],$chargeId));
    if ((int)$pending->fetchColumn() >= 3) {
        throw new RuntimeException('Já existem comprovantes aguardando conferência para esta parcela.');
    }

    $dirRelative = 'storage/billing/proofs/' . date('Y') . '/' . date('m');
    $dir = COTATIVA_ROOT . '/' . $dirRelative;
    if (!is_dir($dir) && !@mkdir($dir,0755,true) && !is_dir($dir)) {
        throw new RuntimeException('Não foi possível preparar o armazenamento do comprovante.');
    }

    $filename = bin2hex(random_bytes(20)) . '.' . $allowed[$mime];
    $relativePath = $dirRelative . '/' . $filename;
    $destination = COTATIVA_ROOT . '/' . $relativePath;
    if (!move_uploaded_file($tmp,$destination)) {
        throw new RuntimeException('Não foi possível armazenar o comprovante.');
    }
    @chmod($destination,0640);

    $original = trim((string)($file['name'] ?? 'comprovante'));
    if ($original === '') $original = 'comprovante.' . $allowed[$mime];
    if (function_exists('mb_substr')) $original = mb_substr($original,0,255,'UTF-8');
    else $original = substr($original,0,255);

    try {
        $st = adm_db()->prepare(
            "INSERT INTO billing_proofs
            (share_link_id,client_id,competency_id,charge_id,payment_method_id,declared_amount,original_name,storage_path,mime_type,file_size,status,review_notes,uploaded_at,reviewed_at,reviewed_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,'pending',NULL,NOW(),NULL,NULL)"
        );
        $st->execute(array(
            (int)$portal['share']['id'],
            (int)$portal['share']['client_id'],
            (int)$portal['share']['competency_id'],
            $chargeId,
            (int)$portal['selected']['id'],
            $declared,
            $original,
            $relativePath,
            $mime,
            $size
        ));
        $proofId = (int)adm_db()->lastInsertId();
    } catch (Throwable $e) {
        @unlink($destination);
        throw $e;
    }

    adm_log('PAYMENT_PORTAL_PROOF_RECEIVED',array(
        'proof_id'=>$proofId,
        'share_id'=>(int)$portal['share']['id'],
        'competency_id'=>(int)$portal['share']['competency_id'],
        'charge_id'=>$chargeId,
        'declared_amount'=>$declared,
        'mime_type'=>$mime,
        'file_size'=>$size
    ));

    return $proofId;
}

function payment_portal_charge_status($charge)
{
    $status = (string)($charge['status'] ?? 'open');
    if ($status === 'cancelled') return array('label'=>'Cancelada','class'=>'cancelled');

    $amount=max(0.0,round((float)($charge['amount'] ?? 0),2));
    $paid=max(0.0,round((float)($charge['paid_amount'] ?? 0),2));
    if($amount>0 && $paid >= $amount-0.001) return array('label'=>'Paga','class'=>'paid');
    if($paid>0.001) return array('label'=>'Parcial','class'=>'partial');

    $isRecurring=!empty($charge['contract_id'])
        && !empty($charge['competency_id'])
        && (string)($charge['category']??'')==='Mensalidade'
        && (int)($charge['installment_count']??1)===1;
    if(!$isRecurring){
        if ($status === 'paid') return array('label'=>'Paga','class'=>'paid');
        if ($status === 'partial') return array('label'=>'Parcial','class'=>'partial');
    }

    $due = (string)($charge['due_date'] ?? '');
    $today = date('Y-m-d');
    if ($due !== '' && $due < $today) return array('label'=>'Vencida','class'=>'overdue');
    if ($due === $today) return array('label'=>'Vence hoje','class'=>'today');
    return array('label'=>'Em aberto','class'=>'open');
}

function payment_portal_render_method_details($method,$portal=array(),$token='')
{
    if (!$method) return;

    $type = (string)($method['method_type'] ?? '');
    echo '<section class="pp-card pp-selected">';
    echo '<div class="pp-section-head"><div><span class="pp-eyebrow">FORMA ESCOLHIDA</span><h2>'.payment_portal_e($method['label'] ?? 'Pagamento').'</h2></div><span class="pp-method-type">'.payment_portal_e(payment_portal_method_type_label($type)).'</span></div>';

    echo '<div class="pp-details">';
    if (!empty($method['recipient_name'])) {
        echo '<div><span>Favorecido</span><strong>'.payment_portal_e($method['recipient_name']).'</strong></div>';
    }

    if ($type === 'pix') {
        if (!empty($method['pix_key_type'])) echo '<div><span>Tipo da chave</span><strong>'.payment_portal_e($method['pix_key_type']).'</strong></div>';
        if (!empty($method['pix_key'])) {
            echo '<div class="pp-copy-row"><span>Chave PIX</span><strong data-copy-value>'.payment_portal_e($method['pix_key']).'</strong><button type="button" data-copy-button>Copiar chave</button></div>';
        }
    } elseif ($type === 'bank_transfer') {
        if (!empty($method['bank_name'])) echo '<div><span>Banco</span><strong>'.payment_portal_e($method['bank_name']).'</strong></div>';
        if (!empty($method['agency'])) echo '<div><span>Agencia</span><strong>'.payment_portal_e($method['agency']).'</strong></div>';
        if (!empty($method['account_number'])) echo '<div><span>Conta</span><strong>'.payment_portal_e($method['account_number']).'</strong></div>';
        if (!empty($method['account_type'])) echo '<div><span>Tipo de conta</span><strong>'.payment_portal_e($method['account_type']).'</strong></div>';
    } elseif ($type === 'mercado_pago') {
        $dynamic=function_exists('finance_mp_enabled') && finance_mp_enabled() && empty($method['payment_url']);
        if($dynamic){
            echo '<div class="pp-mp-intro"><strong>Pagamento seguro pelo Mercado Pago</strong><p>Escolha a parcela abaixo. No checkout você poderá usar Pix, boleto ou cartão. A baixa será automática depois da confirmação do Mercado Pago.</p></div>';
            $charges=is_array($portal['charges']??null)?$portal['charges']:array();
            echo '<div class="pp-mp-charges">';
            foreach($charges as $charge){
                if((string)($charge['status']??'')==='cancelled') continue;
                $remaining=max(0.0,round((float)($charge['amount']??0)-(float)($charge['paid_amount']??0),2));
                if($remaining<=0.001) continue;
                echo '<form method="post" class="pp-mp-charge">';
                echo '<input type="hidden" name="t" value="'.payment_portal_e($token).'">';
                echo '<input type="hidden" name="action" value="mercado_pago_checkout">';
                echo '<input type="hidden" name="charge_id" value="'.(int)$charge['id'].'">';
                echo '<div><span>Parcela '.(int)($charge['installment_number']??0).'/'.(int)($charge['installment_count']??count($charges)).'</span><strong>'.payment_portal_money($remaining).'</strong><small>Vencimento '.payment_portal_e(!empty($charge['due_date'])?date('d/m/Y',strtotime((string)$charge['due_date'])):'—').'</small></div>';
                echo '<button type="submit" class="pp-pay-button">Pagar com Mercado Pago</button>';
                echo '</form>';
            }
            echo '</div>';
        }elseif(!empty($method['payment_url'])){
            echo '<a class="pp-pay-button" href="'.payment_portal_e($method['payment_url']).'" target="_blank" rel="noopener noreferrer">Abrir Mercado Pago</a>';
        }
    }

    $dynamicMp=$type==='mercado_pago' && function_exists('finance_mp_enabled') && finance_mp_enabled() && empty($method['payment_url']);
    $hasInstructions=!empty($method['instructions']);
    if ($hasInstructions) {
        echo '<div class="pp-instructions"><span>Instruções</span><p>'.nl2br(payment_portal_e($method['instructions'])).'</p></div>';
    }

    echo '</div>';
    if(!$hasInstructions && !$dynamicMp){
        echo '<div class="pp-proof-note"><strong>Depois do pagamento</strong><p>Envie o comprovante abaixo. A Cotativa fará a conferência antes de dar baixa na cobrança.</p></div>';
    }elseif($dynamicMp){
        echo '<div class="pp-proof-note pp-auto-confirm"><strong>Baixa automatica</strong><p>Não é necessário enviar comprovante. Assim que o Mercado Pago confirmar o pagamento, o Financeiro da Cotativa será atualizado automaticamente.</p></div>';
    }
    echo '</section>';
}

function payment_portal_render($portal, $token, $message, $mpLaunchUrl='')
{
    $share = $portal['share'];
    $charges = $portal['charges'];
    $methods = $portal['methods'];
    $selected = $portal['selected'];

    $clientLabel = trim((string)($share['company_name'] ?? ''));
    if ($clientLabel === '') $clientLabel = (string)($share['client_name'] ?? 'Cliente');
    $competence = !empty($share['competence_date']) ? date('m/Y',strtotime((string)$share['competence_date'])) : '';
    $expires = !empty($share['expires_at']) ? date('d/m/Y H:i',strtotime((string)$share['expires_at'])) : '';

    echo '<main class="pp-shell">';
    echo '<header class="pp-header"><div><span class="pp-brand">COTATIVA</span><small>TECNOLOGIA PARA NEGÓCIOS</small></div><span class="pp-secure">COBRANÇA SEGURA</span></header>';

    if ($message !== '') {
        echo '<div class="pp-message">'.payment_portal_e($message).'</div>';
    }
    if ($mpLaunchUrl !== '') {
        echo '<section class="pp-card pp-mp-launch">';
        echo '<span class="pp-eyebrow">CHECKOUT PRONTO</span>';
        echo '<h2>Continuar no Mercado Pago</h2>';
        echo '<p>A Order foi criada com sucesso. Abra o checkout seguro oficial do Mercado Pago para concluir o teste.</p>';
        echo '<a class="pp-pay-button pp-mp-launch-button" href="'.payment_portal_e($mpLaunchUrl).'" rel="noopener noreferrer">Abrir Checkout do Mercado Pago</a>';
        echo '<small>Se o navegador bloquear um redirecionamento automático, este botão continua funcionando como navegação normal.</small>';
        echo '</section>';
    }

    $openBalance=0.0;
    $paidTotal=0.0;
    $paymentDates=array();
    foreach($charges as $charge){
        if((string)($charge['status'] ?? '')==='cancelled') continue;
        $paid=max(0.0,round((float)($charge['paid_amount'] ?? 0),2));
        $paidTotal+=$paid;
        $openBalance+=max(0.0,round((float)($charge['amount'] ?? 0)-$paid,2));
        if($paid>0 && !empty($charge['last_paid_at'])){
            $ts=strtotime((string)$charge['last_paid_at']);
            if($ts!==false) $paymentDates[]=$ts;
        }
    }
    $lastPaymentTs=$paymentDates ? max($paymentDates) : null;
    $hasPartialPayment=$paidTotal>0.001 && $openBalance>0.001;

    echo '<section class="pp-hero">';
    echo '<div><span class="pp-eyebrow">COBRANÇA · '.payment_portal_e($competence).'</span><h1>'.payment_portal_e($clientLabel).'</h1><p>'.payment_portal_e(payment_portal_display_text($share['contract_title'] ?? 'Serviços Cotativa')).'</p></div>';
    echo '<div class="pp-total">';
    if($hasPartialPayment){
        echo '<span>Saldo em aberto</span>';
        echo '<strong>'.payment_portal_money($openBalance).'</strong>';
        echo '<div class="pp-total-breakdown">';
        echo '<span>Total da competência <b>'.payment_portal_money($share['expected_amount'] ?? 0).'</b></span>';
        echo '<span class="paid">Já pago <b>'.payment_portal_money($paidTotal).'</b>'.($lastPaymentTs?' em '.date('d/m/Y',$lastPaymentTs):'').'</span>';
        echo '</div>';
    }else{
        echo '<span>Total da competência</span>';
        echo '<strong>'.payment_portal_money($paidTotal>0?$paidTotal:($share['expected_amount'] ?? 0)).'</strong>';
    }
    echo '<small>Link válido até '.payment_portal_e($expires).'</small>';
    echo '</div>';
    echo '</section>';

    echo '<section class="pp-card"><div class="pp-section-head"><div><span class="pp-eyebrow">VENCIMENTOS</span><h2>Parcelas da cobrança</h2></div></div><div class="pp-installments">';
    if (!$charges) echo '<div class="pp-empty">Nenhuma parcela encontrada para esta cobrança.</div>';
    foreach ($charges as $charge) {
        $status = payment_portal_charge_status($charge);
        $paid=max(0.0,round((float)($charge['paid_amount'] ?? 0),2));
        $remaining=max(0.0,round((float)($charge['amount'] ?? 0)-$paid,2));
        $lastPaidAt='';
        if($paid>0 && !empty($charge['last_paid_at'])){
            $ts=strtotime((string)$charge['last_paid_at']);
            if($ts!==false) $lastPaidAt=date('d/m/Y',$ts);
        }

        echo '<article>';
        echo '<div class="pp-installment-main">';
        echo '<strong>Parcela '.(int)($charge['installment_number'] ?? 0).'/'.(int)($charge['installment_count'] ?? count($charges)).'</strong>';
        echo '<small>Vencimento '.payment_portal_e(!empty($charge['due_date'])?date('d/m/Y',strtotime((string)$charge['due_date'])):'—').'</small>';
        if($paid>0){
            $paymentCount=max(1,(int)($charge['payment_count'] ?? 1));
            $paidLabel=$paymentCount>1?'Pago acumulado ':'Pago ';
            echo '<span class="pp-installment-paid">'.$paidLabel.'<b>'.payment_portal_money($paid).'</b>'.($lastPaidAt!==''?($paymentCount>1?' · último pagamento em ':' em ').payment_portal_e($lastPaidAt):'').' · saldo <b>'.payment_portal_money($remaining).'</b></span>';
        }
        echo '</div>';
        echo '<div class="pp-installment-amount"><span>Valor da parcela</span><b>'.payment_portal_money($charge['amount'] ?? 0).'</b></div>';
        echo '<em class="'.payment_portal_e($status['class']).'">'.payment_portal_e($status['label']).'</em>';
        echo '</article>';
    }
    echo '</div></section>';

    if($charges && $openBalance<=0.001){
        echo '<section class="pp-card pp-paid-banner">';
        echo '<span class="pp-eyebrow">PAGAMENTO CONFIRMADO</span>';
        echo '<h2>Cobrança quitada</h2>';
        echo '<p>O pagamento desta competência já foi registrado pela Cotativa. Nenhuma nova ação de pagamento é necessária.</p>';
        echo '<strong>'.payment_portal_money($share['expected_amount'] ?? 0).'</strong>';
        echo '</section>';
        echo '<footer class="pp-footer"><strong>COTATIVA</strong><span>O meu negócio é vender o seu.</span></footer>';
        echo '</main>';
        return;
    }

    echo '<section class="pp-card"><div class="pp-section-head"><div><span class="pp-eyebrow">PAGAMENTO</span><h2>Escolha como pagar</h2><p>Selecione uma das opções disponibilizadas pela Cotativa.</p></div></div>';
    if (!$methods) {
        echo '<div class="pp-empty">Nenhuma forma de pagamento está disponível no momento.</div>';
    } else {
        echo '<div class="pp-methods">';
        foreach ($methods as $method) {
            $isSelected = $selected && (int)$selected['id'] === (int)$method['id'];
            echo '<form method="post" class="pp-method'.($isSelected?' selected':'').'">';
            echo '<input type="hidden" name="t" value="'.payment_portal_e($token).'">';
            echo '<input type="hidden" name="action" value="select_method">';
            echo '<input type="hidden" name="payment_method_id" value="'.(int)$method['id'].'">';
            echo '<div><span>'.payment_portal_e(payment_portal_method_type_label((string)$method['method_type'])).'</span><strong>'.payment_portal_e($method['label'] ?? 'Pagamento').'</strong></div>';
            echo '<button type="submit">'.($isSelected?'Selecionado':'Escolher').'</button>';
            echo '</form>';
        }
        echo '</div>';
    }
    echo '</section>';

    payment_portal_render_method_details($selected,$portal,$token);

    $selectedDynamicMp=is_array($selected)
        && (string)($selected['method_type']??'')==='mercado_pago'
        && empty($selected['payment_url'])
        && function_exists('finance_mp_enabled')
        && finance_mp_enabled();
    if ($selected && !$selectedDynamicMp) {
        echo '<section class="pp-card"><div class="pp-section-head"><div><span class="pp-eyebrow">COMPROVANTE</span><h2>Enviar comprovante</h2><p>PDF, JPG ou PNG de até 8 MB. O envio não confirma o pagamento automaticamente.</p></div></div>';
        echo '<form method="post" enctype="multipart/form-data" class="pp-proof-form">';
        echo '<input type="hidden" name="t" value="'.payment_portal_e($token).'">';
        echo '<input type="hidden" name="action" value="submit_proof">';
        echo '<div class="pp-proof-grid">';
        echo '<label><span>Parcela *</span><select name="charge_id" required data-proof-charge><option value="">Selecione</option>';
        foreach ($charges as $charge) {
            $remaining = max(0,round((float)($charge['amount'] ?? 0) - (float)($charge['paid_amount'] ?? 0),2));
            if ($remaining <= 0) continue;
            echo '<option value="'.(int)$charge['id'].'" data-remaining="'.payment_portal_e(number_format($remaining,2,'.','')).'">Parcela '.(int)($charge['installment_number'] ?? 0).'/'.(int)($charge['installment_count'] ?? count($charges)).' · saldo '.payment_portal_money($remaining).'</option>';
        }
        echo '</select></label>';
        echo '<label><span>Valor pago *</span><input name="declared_amount" inputmode="decimal" required data-proof-amount placeholder="0,00"></label>';
        echo '<label class="pp-proof-file"><span>Arquivo *</span><input type="file" name="proof" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required></label>';
        echo '</div>';
        echo '<button type="submit" class="pp-proof-submit">Enviar comprovante</button>';
        echo '</form>';

        if (!empty($portal['proofs'])) {
            echo '<div class="pp-proof-history"><span class="pp-eyebrow">ENVIOS DESTA COBRANÇA</span>';
            foreach ($portal['proofs'] as $proof) {
                $statusLabel = (string)$proof['status'] === 'approved' ? 'Confirmado' : ((string)$proof['status'] === 'rejected' ? 'Rejeitado' : 'Aguardando conferência');
                echo '<div><span><strong>'.payment_portal_e($proof['original_name']).'</strong><small>'.payment_portal_money($proof['declared_amount']).' · '.payment_portal_e(!empty($proof['uploaded_at'])?date('d/m/Y H:i',strtotime((string)$proof['uploaded_at'])):'').'</small></span><em class="'.payment_portal_e((string)$proof['status']).'">'.payment_portal_e($statusLabel).'</em></div>';
            }
            echo '</div>';
        }
        echo '</section>';
    }

    echo '<footer class="pp-footer"><strong>COTATIVA</strong><span>O meu negócio é vender o seu.</span></footer>';
    echo '</main>';
}
