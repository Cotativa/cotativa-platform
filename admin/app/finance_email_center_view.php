<?php
declare(strict_types=1);
require_once __DIR__.'/finance_email_center.php';
require_once __DIR__.'/finance_mailbox_view.php';

function finance_email_center_render(array $filters,array $flash=[]): void
{
    $data=finance_email_center_data($filters);
    $c=$data['counts'];
    $smtp=$data['smtp'];
    $smtpReady=!empty($smtp['enabled'])&&!empty($smtp['password_configured'])&&
        trim((string)($smtp['last_test_ok_at']??''))!=='';
    $lastDispatch=json_decode((string)$data['last_dispatch_json'],true);
    if(!is_array($lastDispatch))$lastDispatch=[];
    $statuses=[
        'pending'=>'Pendentes (preparados + falhas)',
        'prepared'=>'Preparados',
        'retry'=>'Falhas / retry',
        'exhausted'=>'Limite de tentativas',
        'sent'=>'Enviados',
        'snoozed'=>'Adiadas',
        'sending'=>'Em verificação',
        'resolved'=>'Encerrados',
        'superseded'=>'Substituídos',
        'dismissed'=>'Dispensados',
        'all'=>'Todos os estados'
    ];
    ?>
    <div class="fec-page">
      <header class="fec-topbar">
        <a href="/admin/billing-lab.php" class="fec-brand">◈ COTATIVA <span>FINANCE LAB</span></a>
        <nav aria-label="Navegação financeira">
          <a href="/admin/billing-email.php?box=inbox">Entrada</a>
          <a href="/admin/billing-email.php?box=outbox">Saída</a>
          <a href="/admin/billing-email.php?box=settings">Configurações</a>
          <a href="/admin/billing-lab.php#finance-communications">Cobranças</a>
          <a href="/admin/">Admin</a>
        </nav>
      </header>

      <main class="fec-main" id="email-top">
        <section class="fec-hero">
          <div>
            <p class="fec-eyebrow">FINANCE LAB · CENTRAL EXCLUSIVA</p>
            <h1>Gestão de e-mails financeiros</h1>
            <p>Controle individual de cobranças, lembretes e comprovantes. Consulte a fila, confira erros e autorize cada envio com segurança.</p>
          </div>
          <div class="fec-hero-side">
            <span class="fec-live-dot"></span>
            <span><?= $smtpReady?'SMTP testado e habilitado':'SMTP indisponível para envio' ?></span>
            <small><?= finance_email_center_h((string)($smtp['from_email']??'')) ?></small>
          </div>
        </section>

        <?php if(!empty($flash['success'])): ?>
          <div class="fec-flash fec-success" role="status"><?= finance_email_center_h($flash['success']) ?></div>
        <?php endif; ?>
        <?php if(!empty($flash['error'])): ?>
          <div class="fec-flash fec-error" role="alert"><?= finance_email_center_h($flash['error']) ?></div>
        <?php endif; ?>

        <nav class="fec-modules" aria-label="Seções de e-mail financeiro">
          <?php foreach(['inbox'=>'Caixa de entrada','outbox'=>'Caixa de saída','queue'=>'Fila de envios','errors'=>'Falhas','history'=>'Histórico','settings'=>'Configurações'] as $key=>$label): ?>
            <a href="/admin/billing-email.php?box=<?= finance_email_center_h($key) ?>"<?= $filters['box']===$key?' class="active" aria-current="page"':'' ?>><?= finance_email_center_h($label) ?></a>
          <?php endforeach; ?>
        </nav>

        <section class="fec-kpis" aria-label="Indicadores da fila">
          <a class="fec-kpi-link" href="/admin/billing-email.php?box=queue&amp;status=pending#finance-email-list"><span>Na fila</span><strong><?= (int)($c['pending']??0) ?></strong><small>Preparados e tentativas pendentes</small></a>
          <a class="fec-kpi-link" href="/admin/billing-email.php?box=errors&amp;status=retry#finance-email-list"><span>Falhas</span><strong><?= (int)($c['retry']??0) ?></strong><small>Mensagens com erro de envio</small></a>
          <a class="fec-kpi-link fec-kpi-warning" href="/admin/billing-email.php?box=errors&amp;status=exhausted#finance-email-list"><span>Limite atingido</span><strong><?= (int)($c['exhausted']??0) ?></strong><small>5/5 ou mais tentativas</small></a>
          <a class="fec-kpi-link fec-kpi-positive" href="/admin/billing-email.php?box=outbox&amp;status=sent#finance-email-list"><span>Enviados</span><strong><?= (int)($c['sent']??0) ?></strong><small>Histórico registrado</small></a>
        </section>

        <section class="fec-system-status" aria-label="Saúde do SMTP financeiro">
          <div><span>Servidor</span><strong><?= finance_email_center_h((string)($smtp['host']??'—')) ?>:<?= (int)($smtp['port']??0) ?></strong></div>
          <div><span>Criptografia</span><strong><?= finance_email_center_h(strtoupper((string)($smtp['encryption']??'—'))) ?></strong></div>
          <div><span>Último teste</span><strong><?= finance_email_center_date($smtp['last_test_ok_at']??'') ?></strong></div>
          <div><span>Automação</span><strong><?= !empty($smtp['auto_enabled'])?'Habilitada':'Desligada' ?></strong></div>
          <div><span>Janela automática</span><strong><?= sprintf('%02d:00–%02d:00',(int)($smtp['send_hour_start']??9),(int)($smtp['send_hour_end']??18)) ?></strong></div>
          <div><span>Último processamento</span><strong><?= finance_email_center_date($data['last_dispatch_at']) ?></strong></div>
        </section>

        <div class="fec-brief">
          <div><strong>Consulta segura.</strong> Abrir esta página não prepara cobranças nem envia mensagens. O botão individual exige confirmação e revalida o cliente e a cobrança antes do SMTP.</div>
          <small>Último ciclo: <?= (int)($lastDispatch['sent']??0) ?> enviados · <?= (int)($lastDispatch['failed']??0) ?> falhas · <?= (int)($lastDispatch['resolved']??0) ?> encerrados<br>
          Worker central: <?= finance_email_center_h((string)$data['worker_status']) ?> · <?= finance_email_center_date($data['worker_last_start']) ?></small>
        </div>

        <?php if($filters['box']==='inbox'): ?>
            <?php finance_mailbox_render_inbox(); ?>
        <?php elseif($filters['box']==='settings'): ?>
            <?php finance_mailbox_render_settings(); ?>
        <?php else: ?>
        <section class="fec-filters" id="finance-email-list" aria-labelledby="fec-filter-title">
          <div class="fec-section-heading"><div><span class="fec-eyebrow">CONSULTA DA FILA</span><h2 id="fec-filter-title"><?= finance_email_center_h(match($filters['box']){'outbox'=>'Caixa de saída · enviados','queue'=>'Fila de mensagens pendentes','errors'=>'Falhas e tentativas','history'=>'Histórico completo',default=>'Comunicações financeiras'}) ?></h2></div>
            <span class="fec-total"><?= (int)$data['total'] ?> resultado(s)</span>
          </div>
          <form method="get" action="/admin/billing-email.php" class="fec-filter-grid">
            <input type="hidden" name="box" value="<?= finance_email_center_h($filters['box']) ?>">
            <label><span>Buscar cliente ou destinatário</span><input name="q" type="search" maxlength="90" placeholder="Cliente, e-mail, assunto..." value="<?= finance_email_center_h($filters['q']) ?>"></label>
            <label><span>Situação</span><select name="status">
              <?php foreach($statuses as $key=>$title): ?>
                <option value="<?= finance_email_center_h($key) ?>"<?= $filters['status']===$key?' selected':'' ?>><?= finance_email_center_h($title) ?></option>
              <?php endforeach; ?>
            </select></label>
            <label><span>Tipo de mensagem</span><select name="type">
              <?php foreach(finance_email_center_types() as $key=>$title): ?>
                <option value="<?= finance_email_center_h($key) ?>"<?= $filters['type']===$key?' selected':'' ?>><?= finance_email_center_h($title) ?></option>
              <?php endforeach; ?>
            </select></label>
            <div class="fec-filter-actions"><button type="submit">Filtrar</button><a href="/admin/billing-email.php">Limpar</a></div>
          </form>
          <div class="fec-filter-shortcuts">
            <?php foreach(['pending'=>'Pendentes','exhausted'=>'5/5 tentativas','sent'=>'Enviados','all'=>'Todos'] as $key=>$title):
                $shortcutBox=match($key){'pending'=>'queue','exhausted'=>'errors','sent'=>'outbox',default=>'history'};
                $href=finance_email_center_url(array_merge($filters,['box'=>$shortcutBox,'status'=>$key,'page'=>1])); ?>
              <a href="<?= finance_email_center_h($href) ?>"<?= $filters['status']===$key?' aria-current="page" class="active"':'' ?>><?= finance_email_center_h($title) ?></a>
            <?php endforeach; ?>
          </div>
        </section>

        <section class="fec-results" aria-label="E-mails filtrados">
          <?php if(empty($data['rows'])): ?>
            <div class="fec-empty"><strong>Nenhum e-mail encontrado neste filtro.</strong><p>Experimente outro status, remova a pesquisa ou consulte todos os estados. Nenhum envio foi realizado.</p></div>
          <?php endif; ?>
          <?php foreach($data['rows'] as $row):
            $id=(int)$row['id'];$status=(string)$row['status'];
            $attempts=max(0,(int)($row['send_attempts']??0));
            $client=trim((string)($row['client_company']??''));if($client==='')$client=trim((string)($row['client_name']??''));if($client==='')$client='Cliente #'.(int)$row['client_id'];
            [$canSend,$reason]=finance_email_center_can_send($row,$smtp);
            if($canSend){
              try{
                if(!finance_mailer_communication_valid($row)){
                  $canSend=false;
                  $reason='A etapa de cobrança/pagamento não está mais válida. Gere uma comunicação atualizada.';
                }
              }catch(Throwable $e){$canSend=false;$reason='Não foi possível revalidar a cobrança. Consulte o financeiro.';}
            }
            $exceptional=$attempts===5;
          ?>
            <article class="fec-mail" id="email-<?= $id ?>">
              <div class="fec-mail-heading">
                <div class="fec-mail-title">
                  <span class="fec-monogram" aria-hidden="true"><?= finance_email_center_h(mb_substr($client,0,1)) ?></span>
                  <div>
                    <span class="fec-type"><?= finance_email_center_h(finance_email_center_type_label((string)$row['communication_type'])) ?></span>
                    <h3><?= finance_email_center_h($client) ?></h3>
                    <p><?= finance_email_center_h((string)($row['subject']??'')) ?></p>
                  </div>
                </div>
                <div class="fec-badges">
                  <span class="fec-status fec-<?= finance_email_center_h(preg_replace('/[^a-z]/','',$status)?:'other') ?>"><?= finance_email_center_h(finance_email_center_status_label($status)) ?></span>
                  <span class="fec-attempts<?= $attempts>=5?' is-max':'' ?>"><?= $attempts ?>/5 tentativas</span>
                </div>
              </div>
              <div class="fec-mail-content">
                <div class="fec-mail-info">
                  <dl class="fec-details">
                    <div><dt>Destinatário</dt><dd><?= finance_email_center_h((string)($row['recipient']??'—')) ?></dd></div>
                    <div><dt>Cliente cadastrado</dt><dd><?= finance_email_center_h((string)($row['client_email']??'—')) ?></dd></div>
                    <div><dt>Preparado em</dt><dd><?= finance_email_center_date($row['prepared_at']??'') ?></dd></div>
                    <div><dt>Última tentativa</dt><dd><?= finance_email_center_date($row['last_attempt_at']??'') ?></dd></div>
                    <div><dt>Enviado em</dt><dd><?= finance_email_center_date($row['sent_at']??'') ?></dd></div>
                    <div><dt>Cobrança / pagamento</dt><dd><?= !empty($row['charge_id'])?'#'.(int)$row['charge_id']:(!empty($row['payment_id'])?'Pagamento #'.(int)$row['payment_id']:'—') ?></dd></div>
                    <?php if(!empty($row['charge_id'])): ?>
                      <div><dt>Valor da cobrança</dt><dd>R$ <?= number_format((float)($row['charge_amount']??0),2,',','.') ?></dd></div>
                      <div><dt>Vencimento</dt><dd><?= finance_email_center_date($row['charge_due_date']??'') ?></dd></div>
                      <div><dt>Estado da cobrança</dt><dd><?= finance_email_center_h((string)($row['charge_status']??'—')) ?></dd></div>
                    <?php elseif(!empty($row['payment_id'])): ?>
                      <div><dt>Valor recebido</dt><dd>R$ <?= number_format((float)($row['payment_amount']??0),2,',','.') ?></dd></div>
                      <div><dt>Data do pagamento</dt><dd><?= finance_email_center_date($row['payment_date']??'') ?></dd></div>
                    <?php endif; ?>
                  </dl>
                  <details class="fec-message"><summary>Visualizar mensagem completa e link associado</summary>
                    <div><strong>Mensagem registrada</strong><pre><?= finance_email_center_h((string)($row['message']??'')) ?></pre>
                    <?php if(trim((string)($row['related_url']??''))!==''): ?>
                      <strong>Link registrado</strong><p class="fec-stored-url"><?= finance_email_center_h((string)$row['related_url']) ?></p>
                    <?php endif; ?></div>
                  </details>
                </div>
                <aside class="fec-mail-actions">
                  <?php if(trim((string)($row['last_error']??''))!==''): ?>
                    <div class="fec-last-error"><strong>Último erro SMTP</strong><p><?= finance_email_center_h(mb_substr((string)$row['last_error'],0,650)) ?></p></div>
                  <?php endif; ?>
                  <?php if($canSend): ?>
                    <details class="fec-send-panel">
                      <summary>Enviar agora</summary>
                      <form method="post" action="/admin/billing-email.php" class="fec-send-form">
                        <input type="hidden" name="csrf" value="<?= finance_email_center_h(adm_csrf()) ?>">
                        <input type="hidden" name="action" value="send_one">
                        <input type="hidden" name="communication_id" value="<?= $id ?>">
                        <input type="hidden" name="return_box" value="<?= finance_email_center_h($filters['box']) ?>">
                        <input type="hidden" name="return_status" value="<?= finance_email_center_h($filters['status']) ?>">
                        <input type="hidden" name="return_type" value="<?= finance_email_center_h($filters['type']) ?>">
                        <input type="hidden" name="return_q" value="<?= finance_email_center_h($filters['q']) ?>">
                        <input type="hidden" name="return_page" value="<?= (int)($data['page']??1) ?>">
                        <p>O sistema irá verificar a cobrança, destinatário, tentativas e SMTP antes de enviar <strong>somente este e-mail</strong>.</p>
                        <label class="fec-consent"><input type="checkbox" name="confirm_review" value="1" required>
                          <span>Conferi o cliente, e-mail e situação financeira. Autorizo este envio individual.</span></label>
                        <?php if($exceptional): ?>
                          <div class="fec-extra-warning">5/5 tentativas atingidas. É permitida, no máximo, uma tentativa excepcional adicional, registrada na auditoria.</div>
                          <label class="fec-consent"><input type="checkbox" name="confirm_extra" value="1" required>
                            <span>Entendi o histórico de cinco tentativas e autorizo uma sexta tentativa única.</span></label>
                          <input type="hidden" name="manual_extra" value="1">
                        <?php endif; ?>
                        <button type="submit">Confirmar envio deste e-mail</button>
                      </form>
                    </details>
                  <?php else: ?>
                    <div class="fec-action-unavailable"><strong>Envio individual indisponível</strong><p><?= finance_email_center_h($reason) ?></p></div>
                  <?php endif; ?>
                  <a class="fec-client-link" href="/admin/billing-lab.php?client=<?= (int)$row['client_id'] ?>">Abrir ficha financeira do cliente</a>
                  <small>Registro #<?= $id ?> · Canal: E-mail</small>
                </aside>
              </div>
            </article>
          <?php endforeach; ?>
        </section>

        <?php if($data['pages']>1):
          $page=(int)$data['page'];
        ?>
          <nav class="fec-pages" aria-label="Paginação dos e-mails">
            <span>Página <?= $page ?> de <?= (int)$data['pages'] ?></span>
            <?php if($page>1): ?><a href="<?= finance_email_center_h(finance_email_center_url(array_merge($filters,['page'=>$page-1]))) ?>">Anterior</a><?php endif; ?>
            <?php if($page<$data['pages']): ?><a href="<?= finance_email_center_h(finance_email_center_url(array_merge($filters,['page'=>$page+1]))) ?>">Próxima</a><?php endif; ?>
          </nav>
        <?php endif; ?>
        <?php endif; ?>
        <footer class="fec-footer">Cotativa Finance Lab · E-mails financeiros isolados do WhatsApp e do Prospector · Dados privados, acesso autenticado.</footer>
      </main>
    </div>
    <?php
}
