<?php
declare(strict_types=1);
require_once __DIR__.'/finance_mailbox.php';

function finance_mailbox_render_inbox(): void
{
    $cfg=finance_mailbox_public_config();
    echo '<section class="fec-filters fec-settings" id="finance-inbox"><div class="fec-section-heading"><div>';
    echo '<span class="fec-eyebrow">IMAP · SOMENTE LEITURA</span><h2>Caixa de entrada financeira</h2></div>';
    echo '<a class="fec-settings-link" href="/admin/billing-email.php?box=settings">Configurar IMAP</a></div>';
    echo '<p class="fec-muted">Mensagens recebidas diretamente da caixa configurada. Abrir mensagens não marca como lido nem envia respostas. Use uma conta de e-mail exclusiva para não exibir respostas de outros módulos.</p>';
    if(empty($cfg['enabled'])||empty($cfg['password_configured'])){
        echo '<div class="fec-empty"><strong>Caixa de entrada ainda não conectada.</strong><p>Configure seu servidor IMAP e a senha exclusiva no Finance Lab. Nenhum e-mail será enviado durante a conexão.</p>';
        echo '<a class="fec-settings-link" href="/admin/billing-email.php?box=settings">Abrir configurações</a></div></section>';
        return;
    }
    $requestedPage=max(1,min(10000,(int)($_GET['page']??1)));
    try{
        $inbox=finance_mailbox_inbox(20,$requestedPage);
        $rows=$inbox['rows'];
    }catch(Throwable $e){
        try{adm_log('FINANCE_IMAP_INBOX_ERROR',['error'=>$e->getMessage()]);}catch(Throwable){}
        echo '<div class="fec-empty"><strong>Não foi possível consultar a caixa IMAP.</strong><p>';
        echo 'Confira servidor, senha, SSL/TLS e permissões em Configurações. Nenhuma mensagem foi alterada.';
        echo '</p></div></section>';
        return;
    }
    echo '<div class="fec-inbox-summary"><span>Conta: '.finance_email_center_h($cfg['username']).'</span><span>'.(int)$inbox['total'].' recebidos · página '.(int)$inbox['page'].' de '.(int)$inbox['pages'].'</span></div>';
    if(!$rows){
        echo '<div class="fec-empty"><strong>Caixa sem mensagens no servidor.</strong><p>Não há recebidos para mostrar no momento.</p></div>';
    }
    foreach($rows as $row){
        $uid=(int)$row['uid'];
        echo '<article class="fec-inbox-mail"><div><strong>'.finance_email_center_h($row['from']).'</strong>';
        echo '<p>'.finance_email_center_h($row['subject']).'</p>';
        echo '<small>'.finance_email_center_h($row['date']).'</small></div>';
        echo '<a href="/admin/billing-email.php?box=inbox&amp;page='.(int)$inbox['page'].'&amp;uid='.$uid.'#finance-message">Ler mensagem</a></article>';
    }
    if($inbox['pages']>1){
        echo '<nav class="fec-pages" aria-label="Paginação da caixa de entrada"><span>Página '.(int)$inbox['page'].' de '.(int)$inbox['pages'].'</span>';
        if($inbox['page']>1)echo '<a href="/admin/billing-email.php?box=inbox&amp;page='.(int)($inbox['page']-1).'">Anterior</a>';
        if($inbox['page']<$inbox['pages'])echo '<a href="/admin/billing-email.php?box=inbox&amp;page='.(int)($inbox['page']+1).'">Próxima</a>';
        echo '</nav>';
    }
    $uid=(int)($_GET['uid']??0);
    if($uid>0){
        echo '<section class="fec-inbox-detail" id="finance-message">';
        try{
            $message=finance_mailbox_message($uid);
            echo '<div class="fec-section-heading"><h3>'.finance_email_center_h($message['subject']).'</h3>';
            echo '<a class="fec-settings-link" href="/admin/billing-email.php?box=inbox&amp;page='.(int)$inbox['page'].'">Fechar</a></div>';
            echo '<dl class="fec-details"><div><dt>De</dt><dd>'.finance_email_center_h($message['from']).'</dd></div>';
            echo '<div><dt>Para</dt><dd>'.finance_email_center_h($message['to']).'</dd></div>';
            echo '<div><dt>Data informada</dt><dd>'.finance_email_center_h($message['date']).'</dd></div></dl>';
            echo '<pre class="fec-received-body">'.finance_email_center_h($message['body']).'</pre>';
            if($message['truncated'])echo '<p class="fec-muted">Prévia limitada a 96 KB. Abra o webmail para consultar o restante e os anexos.</p>';
            echo '<p class="fec-muted">Conteúdo exibido apenas como texto. Anexos não são executados ou baixados.</p>';
        }catch(Throwable $e){
            echo '<p class="fec-muted">Esta mensagem não pôde ser carregada. Ela pode ter sido movida ou removida do servidor.</p>';
        }
        echo '</section>';
    }
    echo '</section>';
}

function finance_mailbox_render_settings(): void
{
    $cfg=finance_mailbox_public_config();
    $usage=finance_mailer_daily_quota_status();
    $csrf=finance_email_center_h(adm_csrf());
    ?>
    <section class="fec-filters fec-settings" id="finance-settings">
        <div class="fec-section-heading"><div>
            <span class="fec-eyebrow">CONTROLES INDEPENDENTES</span>
            <h2>Configurações financeiras de e-mail</h2>
        </div></div>
        <div class="fec-settings-grid">
            <article class="fec-setting-card">
                <span class="fec-eyebrow">LIMITE DE ENVIOS</span>
                <h3>Cota do Finance Lab</h3>
                <p>Defina o limite de tentativas do Finance Lab em uma janela móvel de 24 horas, incluindo testes SMTP e falhas. A fila e o envio manual respeitam este valor.</p>
                <div class="fec-usage"><strong><?= (int)$usage['used'] ?>/<?= (int)$usage['limit'] ?></strong><span>tentativas nas últimas 24 horas · <?= (int)$usage['remaining'] ?> disponíveis</span></div>
                <form method="post" action="/admin/billing-email.php" class="fec-setting-form">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="save_daily_limit">
                    <input type="hidden" name="return_box" value="settings">
                    <label>Quantidade máxima por 24 horas
                        <input type="number" name="daily_limit" min="1" max="100" required value="<?= (int)$usage['limit'] ?>">
                    </label>
                    <button type="submit">Salvar limite diário</button>
                </form>
                <p class="fec-muted">Este controle não altera a cota do Prospector nem aumenta os limites do provedor. Se a mesma conta for utilizada em outros módulos, o consumo total poderá ser maior.</p>
            </article>
            <article class="fec-setting-card">
                <span class="fec-eyebrow">CAIXA DE ENTRADA</span>
                <h3>Acesso IMAP seguro</h3>
                <p>Conecte o recebimento da caixa financeira. A senha é guardada criptografada e não aparece no painel.</p>
                <form method="post" action="/admin/billing-email.php" class="fec-setting-form">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="save_imap">
                    <input type="hidden" name="return_box" value="settings">
                    <label>Servidor IMAP
                        <input name="imap_host" type="text" maxlength="190" required value="<?= finance_email_center_h($cfg['host']) ?>" autocomplete="off">
                    </label>
                    <label>Porta SSL/TLS
                        <input name="imap_port" type="number" min="1" max="65535" required value="<?= (int)$cfg['port'] ?>">
                    </label>
                    <label>Conta de e-mail
                        <input name="imap_username" type="email" maxlength="190" required value="<?= finance_email_center_h($cfg['username']) ?>" autocomplete="off">
                    </label>
                    <label>Senha <?= !empty($cfg['password_configured'])?'(deixe vazia para manter a atual)':'' ?>
                        <input name="imap_password" type="password" autocomplete="new-password" placeholder="<?= !empty($cfg['password_configured'])?'Senha já configurada':'Informe a senha do e-mail' ?>">
                    </label>
                    <label class="fec-check"><input name="imap_enabled" type="checkbox" value="1" <?= !empty($cfg['enabled'])?'checked':'' ?>>Habilitar consulta IMAP</label>
                    <button type="submit">Salvar IMAP</button>
                </form>
                <form method="post" action="/admin/billing-email.php" class="fec-setting-form">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="test_imap">
                    <input type="hidden" name="return_box" value="settings">
                    <button type="submit" class="fec-outline-btn">Testar conexão IMAP</button>
                </form>
                <small>Último teste bem-sucedido: <?= finance_email_center_date($cfg['last_test_ok_at']) ?></small>
            </article>
            <article class="fec-setting-card">
                <span class="fec-eyebrow">ENVIO</span>
                <h3>SMTP financeiro</h3>
                <p>A autenticação, os horários de automação e os estágios de cobrança permanecem na configuração existente do Finance Lab.</p>
                <a class="fec-settings-link" href="/admin/billing-lab.php#finance-smtp">Abrir configurações SMTP</a>
                <p class="fec-muted">O recebimento IMAP e os envios SMTP são configurações separadas: alterar o IMAP não ativa disparos automáticos.</p>
            </article>
        </div>
    </section>
    <?php
}
