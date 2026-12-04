<?php

declare(strict_types=1);

function adm_view_prospector_interested(): void
{
    adm_prospector_module_assets();
    adm_prospector_module_header(
        'RELACIONAMENTO COTATIVA', 'Carteira de Interessados',
        'Acompanhe quem demonstrou interesse e registre confirmações para receber dicas do Radar.'
    );
    adm_prospector_pipeline_nav('prospector-interested');
    if (!adm_prospector_relationship_available()) {
        echo '<p class="muted">Carteira indisponível até a atualização do banco.</p>';
        return;
    }

    $page = max(1, min(100000, (int)($_GET['p'] ?? 1)));
    $offset = ($page - 1) * 50;
    $query = adm_db()->prepare("SELECT i.id,i.last_inbound_id,i.interested_at,
        i.consent_status,i.confirmed_at,i.consent_evidence,l.name,
        CASE WHEN SHA2(LOWER(TRIM(l.email)),256)=i.email_key THEN l.email ELSE '' END AS email,
        " . adm_prospector_relationship_hold_sql() . " AS hold_reason
        FROM prospector_interested_contacts i LEFT JOIN prospector_leads l ON l.id=i.lead_id
        ORDER BY i.id DESC LIMIT 51 OFFSET ?");
    $query->bindValue(1, $offset, PDO::PARAM_INT);
    $query->execute();
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    $canEdit = in_array(strtolower((string)(adm_user()['role'] ?? '')), ['administrator','admin','superadmin','owner'], true);
    $labels = ['pending'=>'Aguardando confirmação','confirmed'=>'Confirmada','revoked'=>'Encerrada'];
    ?>
    <section class="panel">
      <div class="panel-head">
        <h2>Respostas e inscrições</h2>
        <a class="btn ghost" href="<?=adm_e(adm_url('prospector-remarketing'))?>">Abrir Remarketing</a>
      </div>
      <?php if (!$rows): ?>
        <p class="muted">Nenhum interesse registrado nesta página.</p>
      <?php else: ?>
        <div class="prospector-module-table-wrap">
          <table class="prospector-module-table">
            <thead><tr><th>Contato</th><th>Interesse</th><th>Inscrição</th><th>Preferência</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($rows, 0, 50) as $row):
                $status = (string)$row['consent_status'];
                $held = $row['hold_reason']!=='';
            ?>
              <tr>
                <td><strong><?=adm_e((string)($row['name'] ?? 'Contato indisponível'))?></strong><small><?=adm_e((string)$row['email'])?></small></td>
                <td>
                  <?=adm_e(adm_prospector_fmt_dt((string)$row['interested_at']))?>
                  <small>Resposta #<?=intval($row['last_inbound_id'])?></small>
                </td>
                <td>
                  <span class="prospector-stage-tag <?=($status==='confirmed' && !$held)?'ready':'waiting'?>"><?=adm_e($held && $status!=='revoked'?'Retida':($labels[$status] ?? $status))?></span>
                  <?php if ($status==='confirmed' && !$held): ?>
                    <small><?=adm_e(adm_prospector_fmt_dt((string)$row['confirmed_at']))?></small>
                    <?php if ($canEdit): ?><small><?=adm_e((string)$row['consent_evidence'])?></small><?php endif; ?>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($canEdit && $status==='pending' && !$held): ?>
                    <details>
                      <summary>Registrar confirmação</summary>
                      <form method="post">
                        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                        <input type="hidden" name="action" value="prospector_interest_confirm">
                        <input type="hidden" name="interest_id" value="<?=intval($row['id'])?>">
                        <label>Referência da confirmação
                          <input name="consent_evidence" type="text" maxlength="300" minlength="12" required>
                        </label>
                        <label><input type="checkbox" name="recipient_confirmed" value="1" required> O destinatário confirmou que quer receber dicas do Radar Cotativa.</label>
                        <button type="submit" class="btn ghost">Registrar inscrição</button>
                      </form>
                    </details>
                  <?php elseif ($canEdit && $status==='confirmed'): ?>
                    <form method="post">
                      <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                      <input type="hidden" name="action" value="prospector_interest_revoke">
                      <input type="hidden" name="interest_id" value="<?=intval($row['id'])?>">
                      <button type="submit" class="btn ghost">Encerrar inscrição</button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      <?php if ($page>1): ?><a class="btn ghost" href="<?=adm_e(adm_url('prospector-interested',['p'=>$page-1]))?>">Anterior</a><?php endif; ?>
      <?php if (count($rows)>50): ?><a class="btn ghost" href="<?=adm_e(adm_url('prospector-interested',['p'=>$page+1]))?>">Próxima</a><?php endif; ?>
    </section>
    <?php
}

function adm_view_prospector_remarketing(): void
{
    adm_prospector_module_assets();
    adm_prospector_module_header('RELACIONAMENTO COTATIVA', 'Cotativa Remarketing',
        'Sequência de conteúdo do Radar para inscrições confirmadas. Os rascunhos ficam disponíveis para revisão interna.'
    );
    adm_prospector_pipeline_nav('prospector-remarketing');
    if (!adm_prospector_relationship_available()) {
        echo '<p class="muted">Remarketing indisponível até a atualização do banco.</p>';
        return;
    }

    $page = max(1,min(100000,(int)($_GET['p'] ?? 1)));
    $query = adm_db()->prepare("SELECT j.*,l.name,i.consent_status," . adm_prospector_relationship_hold_sql() . " AS hold_reason
        FROM prospector_remarketing_jobs j JOIN prospector_interested_contacts i ON i.id=j.interest_id
        LEFT JOIN prospector_leads l ON l.id=i.lead_id
        ORDER BY j.updated_at DESC,j.interest_id DESC,j.day_offset LIMIT 51 OFFSET ?");
    $query->bindValue(1,($page-1)*50,PDO::PARAM_INT);
    $query->execute();
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <section class="panel">
      <div class="panel-head">
        <h2>Sequência D0, D3, D8 e D15</h2>
        <a class="btn ghost" href="<?=adm_e(adm_url('prospector-interested'))?>">Abrir Carteira de Interessados</a>
      </div>
      <?php if (!$rows): ?>
        <p class="muted"><?=$page===1?'Aguardando a primeira inscrição confirmada.':'Nenhuma etapa nesta página.'?></p>
      <?php else: ?>
        <div class="prospector-module-table-wrap">
          <table class="prospector-module-table">
            <thead><tr><th>Contato</th><th>Dia</th><th>Previsto para</th><th>Situação</th><th>Conteúdo</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($rows,0,50) as $row):
                $closed = $row['status']==='cancelled' || $row['consent_status']!=='confirmed' || $row['hold_reason']!=='';
                $draft = !$closed && $row['status']==='draft';
                $label = $closed?'Encerrado':($draft?'Rascunho interno':($row['next_at']?'Aguardando conteúdo':'Programado'));
            ?>
              <tr>
                <td><strong><?=adm_e((string)($row['name'] ?? 'Contato indisponível'))?></strong></td>
                <td>D<?=intval($row['day_offset'])?></td>
                <td><?=adm_e(adm_prospector_fmt_dt((string)$row['scheduled_at']))?></td>
                <td><span class="prospector-stage-tag <?=$draft?'ready':'waiting'?>"><?=adm_e($label)?></span></td>
                <td>
                  <?php if ($draft): ?>
                    <details>
                      <summary><?=adm_e((string)$row['subject'])?></summary>
                      <p><?=adm_e((string)$row['body'])?></p>
                      <a href="/conteudos/<?=rawurlencode((string)$row['article_slug'])?>/">Abrir artigo do Radar</a>
                    </details>
                  <?php else: ?>—<?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      <div class="prospector-pagination">
        <?php if ($page>1): ?><a class="btn ghost" href="<?=adm_e(adm_url('prospector-remarketing',['p'=>$page-1]))?>">Anterior</a><?php endif; ?>
        <?php if (count($rows)>50): ?><a class="btn ghost" href="<?=adm_e(adm_url('prospector-remarketing',['p'=>$page+1]))?>">Próxima</a><?php endif; ?>
      </div>
    </section>
    <?php
}
