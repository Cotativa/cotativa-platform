<?php

declare(strict_types=1);

/**
 * Sales settings for inbound Site Intelligence leads.
 * SMTP credentials are isolated from Prospector and Finance and encrypted.
 */
/**
 * Independent action: update ONLY the dedicated diagnostic SMTP integration.
 * Pricing settings are intentionally never read or modified here.
 */
function adm_si_sales_mail_save(array $input): array
{
    $to=strtolower(trim((string)($input['notify_to']??'')));
    $user=strtolower(trim((string)($input['sender_username']??'')));
    $host=strtolower(trim((string)($input['smtp_host']??'smtp.titan.email')));
    $port=(int)($input['smtp_port']??465);
    $encryption=(string)($input['smtp_encryption']??'ssl');
    $enabled=!empty($input['mail_enabled']);
    $secret=trim((string)($input['smtp_password']??''));

    if($to!==''&&!filter_var($to,FILTER_VALIDATE_EMAIL)){
        throw new RuntimeException('O e-mail de recebimento dos diagnósticos é inválido.');
    }
    if($user!==''&&!filter_var($user,FILTER_VALIDATE_EMAIL)){
        throw new RuntimeException('A conta remetente SMTP é inválida.');
    }
    if(!preg_match('/^[a-z0-9][a-z0-9.\\-]{2,190}[a-z0-9]$/',$host)){
        throw new RuntimeException('Servidor SMTP inválido.');
    }
    if(!in_array($port,[465,587],true)||!in_array($encryption,['ssl','tls'],true)){
        throw new RuntimeException('Use SMTP 465/SSL ou 587/STARTTLS.');
    }
    if(($port===465&&$encryption!=='ssl')||($port===587&&$encryption!=='tls')){
        throw new RuntimeException('Porta e criptografia SMTP incompatíveis.');
    }

    $old=cot_si_offer_mail_integration();
    if($enabled&&($to===''||$user===''||($secret===''&&(string)($old['secret']??'')===''))){
        throw new RuntimeException('Para ativar, configure destinatário, remetente e senha SMTP dedicada.');
    }
    adm_save_integration('site_diagnostic_mailer','Diagnóstico Cotativa · Comercial',$enabled,[
        'notify_to'=>$to,'username'=>$user,'host'=>$host,'port'=>$port,'encryption'=>$encryption,
    ],$secret!==''?$secret:null);
    adm_audit('site_diagnostic_mail_settings_saved','integration','site_diagnostic_mailer',[
        'enabled'=>$enabled,'notify_to'=>$to,'sender'=>$user,
        'password_updated'=>$secret!=='',
    ]);
    return ['enabled'=>$enabled,'notify_to'=>$to,'sender'=>$user];
}

/**
 * Send one real SMTP test to the SAVED commercial mailbox.
 * No pricing update, no integration change, no lead, no job/queue entry.
 * Notifications may stay disabled while the administrator validates SMTP.
 * The optional sender is injected only by isolated smoke tests.
 */
function adm_si_sales_mail_test(?callable $sender=null): array
{
    $cfg=cot_si_offer_mail_config();
    if(!filter_var((string)$cfg['notify_to'],FILTER_VALIDATE_EMAIL)
       ||!filter_var((string)$cfg['username'],FILTER_VALIDATE_EMAIL)){
        throw new RuntimeException('Salve primeiro um destinatário e uma conta remetente válidos.');
    }
    if(trim((string)$cfg['host'])===''||(string)$cfg['secret']===''){
        throw new RuntimeException('Salve primeiro o servidor SMTP e a senha da caixa remetente.');
    }
    $port=(int)$cfg['port'];
    $encryption=(string)$cfg['encryption'];
    if(!in_array($port,[465,587],true)
       ||!(($port===465&&$encryption==='ssl')||($port===587&&$encryption==='tls'))){
        throw new RuntimeException('Confira a porta e a segurança SMTP salvas (465/SSL ou 587/STARTTLS).');
    }

    // Admin-only route plus CSRF validation are enforced in admin/index.php.
    // Fixed destination (saved notify_to) prevents this endpoint becoming an open mail relay.
    $now=time();
    $attempts=array_values(array_filter(
        (array)($_SESSION['si_sales_mail_test_attempts']??[]),
        static fn(mixed $stamp):bool=>is_int($stamp)&&$stamp>$now-600
    ));
    $last=$attempts===[]?0:max($attempts);
    if($last>$now-30)throw new RuntimeException('Aguarde 30 segundos entre os testes SMTP.');
    if(count($attempts)>=5)throw new RuntimeException('Limite de 5 testes em 10 minutos atingido. Tente mais tarde.');
    $attempts[]=$now;
    $_SESSION['si_sales_mail_test_attempts']=$attempts;

    $recipient=(string)$cfg['notify_to'];
    $from=(string)$cfg['username'];
    $subject='[Cotativa] Teste SMTP · Diagnóstico IA';
    $plain="Teste de envio SMTP do Diagnóstico IA Cotativa.\n\nA conta comercial foi autenticada e o servidor aceitou esta mensagem.\nNenhum lead, preço ou envio da fila foi alterado.";
    $html='<div style="font:15px/1.6 Arial,sans-serif;color:#20394f;max-width:580px;margin:30px auto;padding:28px;border:1px solid #dfeae5;border-radius:16px">'
        .'<p style="font-size:12px;font-weight:bold;color:#18764d;letter-spacing:1px">COTATIVA · DIAGNÓSTICO IA</p>'
        .'<h1 style="font-size:23px">Teste de e-mail realizado</h1>'
        .'<p>Este é um envio de validação da configuração SMTP exclusiva dos diagnósticos.</p>'
        .'<p><b>Remetente:</b> '.htmlspecialchars($from,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p>'
        .'<p style="font-size:12px;color:#738494">Nenhum diagnóstico, lead ou disparo comercial foi gerado por este teste.</p></div>';

    if($sender===null){
        require_once __DIR__.'/finance_mailer.php';
        $sender='finance_mailer_smtp_send';
    }
    try{
        $sender($recipient,$subject,$html,$plain,false,[
            'enabled'=>true,
            'host'=>(string)$cfg['host'],
            'port'=>$port,
            'encryption'=>$encryption,
            'username'=>$from,
            'from_email'=>$from,
            'from_name'=>(string)$cfg['from_name'],
            'secret'=>(string)$cfg['secret'],
            'skip_sent_archive'=>true,
        ]);
    }catch(Throwable $e){
        // Do not expose raw SMTP banners, addresses, or passwords in the UI/log.
        $reason=$e->getMessage();
        if(preg_match('/(?:535|534|5\\.7\\.|AUTH LOGIN|Senha SMTP|Usuario SMTP|Usuário SMTP|autentica)/i',$reason)){
            $message='Autenticação SMTP recusada. Confira a senha da caixa e as permissões de envio do provedor.';
            $category='authentication';
        }elseif(preg_match('/(?:RCPT TO|550|551|553|554|destinatario|destinatário)/i',$reason)){
            $message='O servidor rejeitou o destinatário. Confira a caixa comercial configurada.';
            $category='recipient';
        }elseif(preg_match('/(?:TLS|SSL|criptografia|certificate|certificado)/i',$reason)){
            $message='Falha na segurança da conexão SMTP. Confira o servidor, a porta e SSL/STARTTLS.';
            $category='tls';
        }elseif(preg_match('/(?:conex|connect|timed? ?out|resolv|network|rede|socket)/i',$reason)){
            $message='Não foi possível conectar ao SMTP. Confira o endereço, a porta e as regras de rede da hospedagem.';
            $category='connection';
        }else{
            $message='O servidor SMTP não confirmou o envio. Verifique as configurações e os registros do provedor.';
            $category='smtp_rejected';
        }
        adm_audit('site_diagnostic_mail_test_failed','integration','site_diagnostic_mailer',[
            'reason'=>$category,'port'=>$port,
        ]);
        throw new RuntimeException($message);
    }
    adm_audit('site_diagnostic_mail_test_sent','integration','site_diagnostic_mailer',[
        'recipient'=>$recipient,'sender'=>$from,'port'=>$port,
    ]);
    return ['recipient'=>$recipient,'accepted'=>true];
}

/**
 * Independent action: update ONLY Cotativa's public commercial price table.
 * All values are validated BEFORE the first write, then committed as a unit.
 * No SMTP integration, email password or notification flag is touched.
 */
function adm_si_sales_prices_save(array $input): array
{
    $catalog=cot_si_offer_base_catalog();
    $prices=[];
    foreach($catalog as $key=>$plan){
        $field='price_'.$key;
        $raw=$input[$field]??null;
        if(!is_scalar($raw)||!preg_match('/^\\d+$/D',trim((string)$raw))){
            throw new RuntimeException('Informe um valor inteiro válido para '.$plan['label'].'.');
        }
        $value=(int)trim((string)$raw);
        if($value<100||$value>100000){
            throw new RuntimeException('Valor inválido para '.$plan['label'].' (R$ 100 a R$ 100.000).');
        }
        $prices[$key]=$value;
    }

    // Commercial scopes are part of the pricing catalog, not SMTP settings.
    // Accept price-only clients without overwriting previously edited scopes.
    $scopes=[];
    foreach($catalog as $key=>$plan){
        $prefix='scope_'.$key.'_';
        $fields=['summary','included','limits','not_included','delivery'];
        $found=0;
        foreach($fields as $field){
            if(array_key_exists($prefix.$field,$input))$found++;
        }
        if($found===0)continue;
        if($found!==count($fields)){
            throw new RuntimeException('Preencha todas as informações do escopo de '.$plan['label'].'.');
        }
        $items=trim((string)$input[$prefix.'included']);
        $bullets=array_values(array_filter(array_map('trim',preg_split('/\\R/u',$items)?:[]),static fn(string $v):bool=>$v!==''));
        if(count($bullets)<1||count($bullets)>5){
            throw new RuntimeException($plan['label'].': informe de 1 a 5 entregas, uma por linha.');
        }
        foreach($bullets as $v){
            if(mb_strlen($v)>160)throw new RuntimeException($plan['label'].': cada entrega deve ter até 160 caracteres.');
        }
        $scope=['included'=>$bullets];
        foreach(['summary','limits','not_included','delivery'] as $field){
            $value=trim((string)$input[$prefix.$field]);
            $maxLen=$field==='summary'?220:320;
            if($value===''||mb_strlen($value)>$maxLen){
                throw new RuntimeException($plan['label'].': o campo '.$field.' deve ter de 1 a '.$maxLen.' caracteres.');
            }
            $scope[$field]=$value;
        }
        $scopes[$key]=$scope;
    }

    $db=adm_db();
    $db->beginTransaction();
    try{
        foreach($prices as $key=>$value){
            adm_set_setting('si_offer_'.$key.'_brl',$value,'int');
        }
        foreach($scopes as $key=>$scope){
            adm_set_setting('si_offer_'.$key.'_scope',$scope,'json');
        }
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        // In-memory settings must not show uncommitted catalog changes.
        foreach(array_keys($prices) as $key)unset($GLOBALS['cotativa_setting_cache']['si_offer_'.$key.'_brl']);
        foreach(array_keys($scopes) as $key)unset($GLOBALS['cotativa_setting_cache']['si_offer_'.$key.'_scope']);
        throw $e;
    }
    adm_audit('site_diagnostic_prices_saved','setting','site_diagnostic_prices',[
        'prices_brl'=>$prices,'scope_updated'=>array_keys($scopes),
    ]);
    return ['updated'=>count($prices),'scopes_updated'=>count($scopes),'prices'=>$prices];
}

function adm_view_diagnostic_sales(): void
{
    $mail=cot_si_offer_mail_config();
    $canTestMail=filter_var((string)$mail['notify_to'],FILTER_VALIDATE_EMAIL)
        &&filter_var((string)$mail['username'],FILTER_VALIDATE_EMAIL)
        &&(string)$mail['secret']!=='';
    $x10Quota=null;
    if(strtolower(trim((string)$mail['username']))==='contato@cotativa.x10.mx'){
        require_once __DIR__.'/finance_mailer.php';
        $x10Quota=finance_mailer_x10_quota_status();
    }
    $catalog=cot_si_offer_base_catalog();
    $siFinanceAdmin=in_array(strtolower((string)(adm_user()['role']??'')),
        ['administrator','admin','superadmin','owner'],true);
    $customPlans=$siFinanceAdmin?adm_si_finance_plans_load():[];
    $financeImportedIds=array_map(static fn(array $p):int=>(int)($p['source_contract_id']??0),$customPlans);
    $financeContracts=['available'=>false,'contracts'=>[],'count'=>0,'sum'=>0,'service_counts'=>[],'error'=>''];
    if($siFinanceAdmin){
        try{$financeContracts=adm_si_finance_contracts_preview(80);}
        catch(Throwable $e){
            $financeContracts['error']='Não foi possível consultar os contratos do Finance Lab. Consulte os registros do servidor.';
            adm_log('SI_FINANCE_PLAN_PREVIEW_ERROR',['error'=>$e->getMessage()]);
        }
    }
    $feedback=is_array($_SESSION['si_sales_feedback']??null)?$_SESSION['si_sales_feedback']:[];
    unset($_SESSION['si_sales_feedback']);
    $recent=[];
    try{
        $recent=adm_db()->query("SELECT r.id,r.host,r.captured_at,r.scan_id,l.name,l.email,l.phone
            FROM site_intelligence_public_requests r
            LEFT JOIN leads l ON l.id=r.generic_lead_id
            WHERE r.captured_at IS NOT NULL
            ORDER BY r.captured_at DESC LIMIT 20")->fetchAll()?:[];
    }catch(Throwable $e){adm_log('SI_SALES_LEADS_ERROR',['error'=>$e->getMessage()]);}
    ?>
    <section class="command-hero si-sales-hero">
      <div class="command-hero-copy">
        <span class="eyebrow">DIAGNÓSTICO IA · CONVERSÃO</span>
        <h2>Do diagnóstico gratuito ao cliente pagante.</h2>
        <p>Personalize preços, configure a caixa comercial exclusiva e acompanhe os leads que solicitaram o diagnóstico completo. Propostas são indicativas até revisão humana.</p>
        <div class="form-actions">
          <a class="btn primary" href="/diagnostico-site/" target="_blank" rel="noopener">Abrir diagnóstico público ↗</a>
          <a class="btn ghost" href="<?=adm_e(adm_url('leads'))?>">Ver leads cadastrados →</a>
        </div>
      </div>
      <div class="command-live-status"><small>CAPTURA COMERCIAL</small><strong><?=count($recent)>0?'ATIVA':'PRONTA'?></strong><span>SMTP dedicado: <?=!empty($mail['enabled'])?'CONFIGURADO':'DESATIVADO'?></span></div>
    </section>

    <form method="post" class="panel si-sales-card" id="diagnostic-email" style="margin-top:20px">
      <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
      <input type="hidden" name="action" value="si_sales_mail_save">
      <div class="si-sales-card-head">
        <div class="si-sales-card-icon" aria-hidden="true">✉</div>
        <div><span class="eyebrow">CANAL COMERCIAL · CONFIGURAÇÃO INDEPENDENTE</span>
          <h2>E-mail exclusivo para diagnósticos</h2>
          <p>O cliente vê a proposta imediatamente. Um Worker separado envia o aviso para sua caixa comercial, sem atrasar a página pública.</p>
        </div>
        <span class="si-sales-status <?=!empty($mail['enabled'])?'on':'off'?>"><?=!empty($mail['enabled'])?'Notificações ativas':'Notificações desativadas'?></span>
      </div>
      <?php if(($feedback['section']??'')==='email'):?>
        <div class="si-sales-feedback <?=($feedback['type']??'')==='error'?'is-error':'is-success'?>" role="status"><?=adm_e((string)($feedback['message']??''))?></div>
      <?php endif;?>
      <div class="field-grid">
        <label><span>E-mail que receberá os leads *</span><input type="email" name="notify_to" value="<?=adm_e($mail['notify_to'])?>" placeholder="diagnosticos@cotativa.com"></label>
        <label><span>Conta remetente SMTP *</span><input type="email" name="sender_username" value="<?=adm_e($mail['username'])?>" placeholder="diagnosticos@cotativa.com"></label>
        <label><span>Servidor SMTP</span><input type="text" name="smtp_host" value="<?=adm_e($mail['host'])?>" placeholder="smtp.titan.email"></label>
        <label><span>Porta</span><select name="smtp_port"><option value="465" <?=$mail['port']===465?'selected':''?>>465 (SSL)</option><option value="587" <?=$mail['port']===587?'selected':''?>>587 (STARTTLS)</option></select></label>
        <label><span>Segurança SMTP</span><select name="smtp_encryption"><option value="ssl" <?=$mail['encryption']==='ssl'?'selected':''?>>SSL</option><option value="tls" <?=$mail['encryption']==='tls'?'selected':''?>>STARTTLS</option></select></label>
        <label><span>Senha da caixa SMTP</span><input type="password" name="smtp_password" autocomplete="new-password" placeholder="<?=$mail['secret']!==''?'Já configurada · deixe vazio para preservar':'Informe a senha da caixa'?>"></label>
        <label><span>Notificações comerciais</span><select name="mail_enabled"><option value="0" <?=empty($mail['enabled'])?'selected':''?>>Desativadas até validar a conta</option><option value="1" <?=!empty($mail['enabled'])?'selected':''?>>Ativadas</option></select></label>
      </div>
      <div class="inline-note"><strong>Proteção:</strong> senha criptografada, SMTP exclusivo e notificação somente à equipe comercial. O limite e a política antispam do provedor continuam aplicáveis.</div>
      <?php if($x10Quota!==null):?>
        <div class="inline-note" role="status"><strong>Cota SMTP da caixa contato@cotativa.x10.mx:</strong> <?=intval($x10Quota['used'])?> / <?=intval($x10Quota['limit'])?> tentativa(s) registradas nas últimas 24h · <?=intval($x10Quota['remaining'])?> restante(s). Margem conservadora abaixo das 100 mensagens/dia informadas. Os testes SMTP também consomem esta cota.</div>
      <?php endif;?>
      <div class="si-sales-test-panel">
        <div class="si-sales-test-copy">
          <strong>Validar envio SMTP</strong>
          <p>Envia um e-mail real para <b><?=adm_e($mail['notify_to']!==''?$mail['notify_to']:'o destinatário salvo')?></b>, usando a última configuração salva. Não modifica os preços, os leads ou a fila de envios. Funciona mesmo com as notificações desativadas.</p>
        </div>
        <button class="btn ghost si-sales-test-btn" type="submit" form="diagnostic-email-test-form" <?=$canTestMail?'':'disabled title="Salve o e-mail remetente, destinatário e senha antes de testar."'?>>Enviar e-mail de teste</button>
      </div>
      <div class="si-sales-card-footer">
        <span><strong>Independente:</strong> salvar este formulário não altera nenhum preço ou plano.</span>
        <button class="btn primary" type="submit">Salvar configurações do e-mail</button>
      </div>
    </form>
    <form method="post" id="diagnostic-email-test-form">
      <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
      <input type="hidden" name="action" value="si_sales_mail_test">
    </form>
    <script>
    (() => {
      const form = document.getElementById('diagnostic-email-test-form');
      const button = document.querySelector('[form="diagnostic-email-test-form"][type="submit"]');
      if (!form || !button) return;
      form.addEventListener('submit', () => {
        button.disabled = true;
        button.textContent = 'Testando SMTP...';
        button.setAttribute('aria-busy', 'true');
      });
    })();
    </script>

    <form method="post" class="panel si-sales-card" id="diagnostic-prices">
      <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
      <input type="hidden" name="action" value="si_sales_prices_save">
      <div class="si-sales-card-head">
        <div class="si-sales-card-icon prices" aria-hidden="true">R$</div>
        <div><span class="eyebrow">PROPOSTAS COMERCIAIS · CONFIGURAÇÃO INDEPENDENTE</span>
          <h2>Preços iniciais da Cotativa</h2>
          <p>Preços de entrada e escopos claros: entregas, limites e exclusões publicados ao cliente. Este formulário não altera o e-mail.</p>
        </div>
        <span class="si-sales-status neutral">6 serviços</span>
      </div>
      <?php if(($feedback['section']??'')==='prices'):?>
        <div class="si-sales-feedback <?=($feedback['type']??'')==='error'?'is-error':'is-success'?>" role="status"><?=adm_e((string)($feedback['message']??''))?></div>
      <?php endif;?>
      <div class="si-sales-service-grid">
        <?php foreach($catalog as $key=>$plan):
          $scope=cot_si_offer_scope($key); $isMonthly=$plan['kind']==='monthly'; ?>
          <section class="si-sales-service">
            <div class="si-sales-service-header">
              <div>
                <span class="si-sales-service-type"><?=$isMonthly?'PLANO MENSAL':'SERVIÇO PONTUAL'?></span>
                <h3><?=adm_e($plan['label'])?></h3>
                <p><?=adm_e($scope['summary'])?></p>
              </div>
            </div>
            <label class="si-sales-price-label">
              <span>Valor inicial (R$) · <?=$isMonthly?'por mês':'por projeto'?></span>
              <input type="number" name="price_<?=adm_e($key)?>" min="100" max="100000" step="10" value="<?=cot_si_offer_price($key)?>" required>
            </label>
            <details class="si-sales-scope-editor">
              <summary><span>Editar entregas e limites</span><span aria-hidden="true">⌄</span></summary>
              <div class="si-sales-scope-fields">
                <label><span>Descrição curta da oferta</span>
                  <textarea name="scope_<?=adm_e($key)?>_summary" rows="2" maxlength="220" required oninvalid="this.closest('details').open=true"><?=adm_e($scope['summary'])?></textarea>
                </label>
                <label><span>O que inclui · 1 entrega por linha (até 5)</span>
                  <textarea name="scope_<?=adm_e($key)?>_included" rows="4" maxlength="900" required oninvalid="this.closest('details').open=true"><?=adm_e(implode("\n",$scope['included']))?></textarea>
                </label>
                <label><span>Limites do serviço</span>
                  <textarea name="scope_<?=adm_e($key)?>_limits" rows="2" maxlength="320" required oninvalid="this.closest('details').open=true"><?=adm_e($scope['limits'])?></textarea>
                </label>
                <label><span>O que não está incluído</span>
                  <textarea name="scope_<?=adm_e($key)?>_not_included" rows="2" maxlength="320" required oninvalid="this.closest('details').open=true"><?=adm_e($scope['not_included'])?></textarea>
                </label>
                <label><span>Prazo ou periodicidade</span>
                  <textarea name="scope_<?=adm_e($key)?>_delivery" rows="2" maxlength="320" required oninvalid="this.closest('details').open=true"><?=adm_e($scope['delivery'])?></textarea>
                </label>
              </div>
            </details>
          </section>
        <?php endforeach;?>
      </div>
      <div class="inline-note"><strong>Posicionamento de entrada:</strong> cada serviço possui entregas e limites explícitos. Orçamentos finais dependem da análise, sem garantia de resultados nem verba de mídia incluída. Edite o escopo antes de prometer serviços adicionais.</div>
      <div class="si-sales-card-footer">
        <span><strong>Independente:</strong> salvar preços e escopos não modifica o SMTP, a senha nem as notificações.</span>
        <button class="btn primary" type="submit">Salvar tabela de preços e escopos</button>
      </div>
    </form>

    <?php if($siFinanceAdmin):?>
    <section class="panel si-sales-finance-library" id="diagnostic-finance-plans" style="margin-top:20px">
      <div class="si-sales-card-head">
        <div class="si-sales-card-icon prices" aria-hidden="true">FL</div>
        <div>
          <span class="eyebrow">CATÁLOGO COMERCIAL · FINANCE LAB</span>
          <h2>Planos utilizados com seus clientes</h2>
          <p>Consulte os contratos vigentes e importe uma composição real de serviços como <strong>rascunho privado</strong>. Você define o nome, o preço de referência, as entregas e as condições antes de publicar a oferta no Site Intelligence.</p>
          <a class="btn ghost" href="/admin/billing-lab.php" target="_blank" rel="noopener" style="margin-top:12px">Abrir Finance Lab ↗</a>
        </div>
        <span class="si-sales-status neutral"><?=count($customPlans)?> personalizado(s)</span>
      </div>
      <?php if(($feedback['section']??'')==='finance-plans'):?>
        <div class="si-sales-feedback <?=($feedback['type']??'')==='error'?'is-error':'is-success'?>" role="status"><?=adm_e((string)($feedback['message']??''))?></div>
      <?php endif;?>
      <div class="si-sales-finance-note">
        <strong>Dados financeiros privados.</strong> Os nomes de clientes e valores contratuais são exibidos somente neste Admin. Importar não altera cobranças, não muda os seis planos existentes e <strong>não publica automaticamente</strong> preços praticados com clientes.
      </div>
      <?php if(!$financeContracts['available']):?>
        <div class="si-sales-feedback is-error"><?=adm_e((string)($financeContracts['error']??'Finance Lab indisponível.'))?></div>
      <?php else:?>
        <div class="si-sales-finance-kpis">
          <div><span>Contratos ativos consultados</span><strong><?=intval($financeContracts['count'])?></strong></div>
          <div><span>Mensalidades na amostra</span><strong>R$ <?=number_format((float)$financeContracts['sum'],2,',','.')?></strong></div>
          <div><span>Serviços distintos</span><strong><?=count($financeContracts['service_counts'])?></strong></div>
        </div>
        <p class="si-sales-finance-fineprint">Consulta de até 80 contratos ativos mais recentes; os valores representam contratos, não preços individuais de cada serviço. Um contrato pode incluir vários serviços e descontos particulares.</p>
        <?php if(!empty($financeContracts['service_counts'])):?>
          <details class="si-sales-finance-frequency">
            <summary>Ver serviços encontrados nos contratos</summary>
            <div class="si-sales-finance-tags">
              <?php foreach($financeContracts['service_counts'] as $service=>$frequency):?>
                <span><?=adm_e((string)$service)?> <b><?=intval($frequency)?></b></span>
              <?php endforeach;?>
            </div>
          </details>
        <?php endif;?>
        <form method="post" class="si-sales-finance-import">
          <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
          <input type="hidden" name="action" value="si_sales_finance_plan_import">
          <label>
            <span>Selecionar contrato do Finance Lab</span>
            <select name="contract_id" required>
              <option value="">Escolha um contrato ativo</option>
              <?php foreach($financeContracts['contracts'] as $contract):
                $services=(array)($contract['services']??[]);
                $clientName=(string)(($contract['company_name']??'')?:($contract['client_name']??'Cliente'));
              ?>
                <option value="<?=intval($contract['id'])?>" <?=(!$services||(float)$contract['monthly_amount']<=0||in_array((int)$contract['id'],$financeImportedIds,true))?'disabled':''?>>
                  <?=adm_e(mb_substr($clientName,0,62))?> — R$ <?=number_format((float)$contract['monthly_amount'],2,',','.')?>/mês — <?=adm_e(mb_substr(implode(' + ',$services)?:'Sem serviços cadastrados',0,130))?>
                  <?=in_array((int)$contract['id'],$financeImportedIds,true)?' · JÁ IMPORTADO':''?>
                </option>
              <?php endforeach;?>
            </select>
          </label>
          <button class="btn primary" type="submit" <?=empty($financeContracts['contracts'])?'disabled':''?>>Criar rascunho deste contrato</button>
        </form>
      <?php endif;?>

      <div class="si-sales-custom-plan-list">
        <div class="si-sales-custom-heading">
          <h3>Biblioteca de planos personalizados</h3>
          <p>Salve as alterações de cada plano separadamente. Para publicar, revise todos os campos e confirme que a oferta pode ser apresentada publicamente, sem dados específicos de clientes.</p>
        </div>
        <?php if(!$customPlans):?>
          <div class="si-sales-custom-empty">Nenhum plano importado ainda. Selecione um contrato vigente acima para criar o primeiro rascunho.</div>
        <?php endif;?>
        <?php foreach($customPlans as $custom):
          $cid=(string)$custom['id'];
          $status=(string)($custom['status']??'draft');
          $published=$status==='published';
          $archived=$status==='archived';
          $serviceSource=array_values((array)($custom['source_services']??[]));
        ?>
          <article class="si-sales-custom-plan <?=$published?'is-live':($archived?'is-archived':'is-draft')?>">
            <header class="si-sales-custom-plan-head">
              <div>
                <span class="si-sales-service-type">REFERÊNCIA FINANCE LAB #<?=intval($custom['source_contract_id']??0)?></span>
                <h4><?=adm_e((string)$custom['label'])?></h4>
                <p>Serviços cadastrados: <?=adm_e(implode(' · ',$serviceSource))?></p>
              </div>
              <span class="si-sales-status <?=$published?'on':'neutral'?>"><?=$published?'PUBLICADO':($archived?'ARQUIVADO':'RASCUNHO PRIVADO')?></span>
            </header>
            <?php if(!$archived):?>
              <form method="post" class="si-sales-custom-plan-form">
                <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                <input type="hidden" name="action" value="si_sales_finance_plan_save">
                <input type="hidden" name="plan_id" value="<?=adm_e($cid)?>">
                <div class="si-sales-custom-fields">
                  <label><span>Nome comercial do plano</span><input name="plan_label" maxlength="100" required value="<?=adm_e((string)$custom['label'])?>"></label>
                  <label><span>Preço inicial (R$)</span><input name="plan_amount" type="number" min="0.01" max="100000" step="0.01" required value="<?=adm_e(number_format((float)$custom['amount'],2,'.',''))?>"></label>
                  <label><span>Modalidade</span><select name="plan_kind">
                    <option value="monthly" <?=(string)$custom['kind']==='monthly'?'selected':''?>>Mensal</option>
                    <option value="oneoff" <?=(string)$custom['kind']==='oneoff'?'selected':''?>>Serviço pontual</option>
                  </select></label>
                </div>
                <details class="si-sales-scope-editor" open>
                  <summary>Escopo comercial e condições públicas</summary>
                  <div class="si-sales-scope-fields">
                    <label><span>Resumo comercial</span><textarea name="plan_summary" maxlength="220" rows="2" required><?=adm_e((string)$custom['summary'])?></textarea></label>
                    <label><span>Serviços e entregas (1 por linha, até 5)</span><textarea name="plan_included" maxlength="850" rows="4" required><?=adm_e(implode("\n",(array)$custom['included']))?></textarea></label>
                    <label><span>Limites e quantidade de entregas</span><textarea name="plan_limits" maxlength="320" rows="2" required><?=adm_e((string)$custom['limits'])?></textarea></label>
                    <label><span>Exclusões e custos não incluídos</span><textarea name="plan_not_included" maxlength="320" rows="2" required><?=adm_e((string)$custom['not_included'])?></textarea></label>
                    <label><span>Prazo ou periodicidade</span><textarea name="plan_delivery" maxlength="320" rows="2" required><?=adm_e((string)$custom['delivery'])?></textarea></label>
                  </div>
                </details>
                <label class="si-sales-custom-consent">
                  <input type="checkbox" name="confirm_public" value="1">
                  Revisei preço e escopo para novos clientes e confirmo que nenhum dado contratual particular será exposto.
                </label>
                <div class="si-sales-custom-actions">
                  <button class="btn ghost" type="submit" name="plan_operation" value="save">Salvar rascunho</button>
                  <button class="btn primary" type="submit" name="plan_operation" value="publish" onclick="return confirm('Publicar este plano no diagnóstico público com o preço e escopo exibidos?')">Salvar e publicar</button>
                </div>
              </form>
              <div class="si-sales-custom-secondary">
                <?php if($published):?>
                <form method="post">
                  <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                  <input type="hidden" name="action" value="si_sales_finance_plan_save">
                  <input type="hidden" name="plan_id" value="<?=adm_e($cid)?>">
                  <input type="hidden" name="plan_operation" value="unpublish">
                  <button class="btn ghost" type="submit">Retirar do público</button>
                </form>
                <?php endif;?>
                <form method="post" onsubmit="return confirm('Arquivar esta oferta? Contratos e cobranças do Finance Lab serão preservados.');">
                  <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                  <input type="hidden" name="action" value="si_sales_finance_plan_save">
                  <input type="hidden" name="plan_id" value="<?=adm_e($cid)?>">
                  <input type="hidden" name="plan_operation" value="archive">
                  <button class="btn ghost" type="submit">Arquivar plano</button>
                </form>
              </div>
            <?php else:?>
              <p class="si-sales-finance-fineprint">Este plano está arquivado e não aparece na página pública. O contrato de origem permanece intacto no Finance Lab.</p>
              <form method="post" class="si-sales-custom-secondary">
                <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                <input type="hidden" name="action" value="si_sales_finance_plan_save">
                <input type="hidden" name="plan_id" value="<?=adm_e($cid)?>">
                <input type="hidden" name="plan_operation" value="restore">
                <button class="btn ghost" type="submit">Restaurar como rascunho</button>
              </form>
            <?php endif;?>
          </article>
        <?php endforeach;?>
      </div>
    </section>
    <?php endif;?>

    <section class="panel" style="margin-top:20px">
      <div class="panel-head"><div><span class="eyebrow">LEADS INBOUND</span><h2>Últimas solicitações comerciais</h2></div><span class="pill on"><?=count($recent)?> recente(s)</span></div>
      <?php if(!$recent):?><p class="muted">Nenhum contato capturado até o momento.</p><?php else:?>
      <div class="prospector-module-table-wrap"><table class="prospector-module-table">
        <thead><tr><th>Recebido</th><th>Empresa / site</th><th>Contato</th><th>WhatsApp</th></tr></thead>
        <tbody><?php foreach($recent as $lead):?><tr>
          <td><?=adm_e((string)$lead['captured_at'])?></td>
          <td><strong><?=adm_e((string)$lead['host'])?></strong><small>Diagnóstico #<?=(int)$lead['scan_id']?></small></td>
          <td><?=adm_e((string)($lead['name']??''))?><small><?=adm_e((string)($lead['email']??''))?></small></td>
          <td><?=adm_e((string)($lead['phone']??''))?></td>
        </tr><?php endforeach;?></tbody>
      </table></div><?php endif;?>
    </section>
    <?php
}
