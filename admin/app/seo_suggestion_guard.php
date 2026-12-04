<?php

declare(strict_types=1);

/**
 * SEO reviews: one durable Gemini suggestion per segment/niche.
 * Existing proposals are never deleted, reclassified or overwritten.
 * Called by both Admin and the Cron Worker before spending Gemini quota.
 */
function adm_seo_suggestion_niche_key(array $row): string
{
    $segment=(int)($row['segment_id']??0);
    if($segment>0)return 's:'.$segment;
    $page=(int)($row['page_id']??0);
    if($page>0)return 'p:'.$page;
    return 'r:'.(int)($row['id']??0);
}

function adm_seo_suggestion_existing(int $segmentId): ?array
{
    if($segmentId<=0)throw new RuntimeException('Segmento inválido para revisão SEO.');
    $st=adm_db()->prepare("SELECT id,status,created_at FROM ai_suggestions
        WHERE segment_id=? AND suggestion_type='seo_review'
        ORDER BY id DESC LIMIT 1");
    $st->execute([$segmentId]);
    return $st->fetch()?:null;
}

function adm_seo_suggestion_has_review(int $segmentId): bool
{
    if($segmentId<=0)return false;
    // Fail closed if database is unavailable. Repeated AI calls are costly.
    if(adm_seo_suggestion_existing($segmentId)!==null)return true;
    $st=adm_db()->prepare('SELECT COUNT(*) FROM ai_suggestion_niche_guards WHERE segment_id=?');
    $st->execute([$segmentId]);
    return (int)$st->fetchColumn()>0;
}

function adm_seo_suggestion_claim(int $segmentId): array
{
    if($existing=adm_seo_suggestion_existing($segmentId)){
        return ['created'=>false,'reason'=>'existing','suggestion_id'=>(int)$existing['id']];
    }
    // Unique primary key handles concurrent cron/manual jobs across PHP requests.
    $db=adm_db();
    $stmt=$db->prepare("INSERT IGNORE INTO ai_suggestion_niche_guards
        (segment_id,suggestion_id,state,claimed_at,updated_at)
        VALUES(?,NULL,'generating',NOW(),NOW())");
    $stmt->execute([$segmentId]);
    if($stmt->rowCount()!==1){
        return ['created'=>false,'reason'=>'claimed','suggestion_id'=>0];
    }
    // Historical entry inserted between the first SELECT and unique claim:
    // keep it, reserve the same niche permanently and do not call Gemini.
    if($existing=adm_seo_suggestion_existing($segmentId)){
        $update=$db->prepare("UPDATE ai_suggestion_niche_guards
            SET suggestion_id=?,state='completed',updated_at=NOW() WHERE segment_id=?");
        $update->execute([(int)$existing['id'],$segmentId]);
        return ['created'=>false,'reason'=>'existing','suggestion_id'=>(int)$existing['id']];
    }
    return ['created'=>true,'reason'=>'reserved','suggestion_id'=>0];
}

function adm_seo_suggestion_release(int $segmentId): void
{
    // Allow retry after failed generation, but never delete the historical
    // row or a completed guard.
    $st=adm_db()->prepare("DELETE FROM ai_suggestion_niche_guards
        WHERE segment_id=? AND state='generating' AND suggestion_id IS NULL");
    $st->execute([$segmentId]);
}

function adm_seo_suggestion_complete(int $segmentId,int $suggestionId): void
{
    $st=adm_db()->prepare("UPDATE ai_suggestion_niche_guards
        SET suggestion_id=?,state='completed',updated_at=NOW()
        WHERE segment_id=?");
    $st->execute([$suggestionId,$segmentId]);
}

function adm_seo_suggestions_group_expression(): string
{
    // Also groups old page-only suggestions without confusing unrelated null IDs.
    return "CASE WHEN segment_id>0 THEN CONCAT('s:',segment_id)
      WHEN page_id>0 THEN CONCAT('p:',page_id)
      ELSE CONCAT('r:',id) END";
}

function adm_seo_suggestions_group_sql(): string
{
    $key=adm_seo_suggestions_group_expression();
    return "SELECT ".$key." niche_key,COUNT(*) versions,
        COALESCE(SUM(status='pending'),0) pending_versions,
        COALESCE(
          NULLIF(MAX(CASE WHEN status='approved' THEN id ELSE 0 END),0),
          NULLIF(MAX(CASE WHEN status='pending' THEN id ELSE 0 END),0),
          MAX(id)) representative_id
        FROM ai_suggestions WHERE suggestion_type='seo_review'
        GROUP BY ".$key;
}

function adm_seo_suggestions_summary(): array
{
    $empty=['total'=>0,'niches'=>0,'duplicated_niches'=>0,
        'duplicate_versions'=>0,'pending_duplicates'=>0];
    if(!adm_table_exists('ai_suggestions'))return $empty;
    $sql="SELECT COUNT(*) niches,COALESCE(SUM(versions),0) total,
        COALESCE(SUM(versions>1),0) duplicated_niches,
        COALESCE(SUM(GREATEST(versions-1,0)),0) duplicate_versions,
        COALESCE(SUM(GREATEST(pending_versions-1,0)),0) pending_duplicates
        FROM (".adm_seo_suggestions_group_sql().") grouped";
    $row=adm_db()->query($sql)->fetch()?:[];
    foreach($empty as $key=>$unused)$empty[$key]=(int)($row[$key]??0);
    return $empty;
}

function adm_seo_suggestions_unique_rows(bool $onlyDuplicates=false,int $limit=250): array
{
    $limit=max(1,min(500,$limit));
    $where=$onlyDuplicates?'WHERE g.versions>1':'';
    $sql="SELECT a.*,s.name segment_name,p.route,
        g.versions,g.pending_versions,g.niche_key
        FROM (".adm_seo_suggestions_group_sql().") g
        JOIN ai_suggestions a ON a.id=g.representative_id
        LEFT JOIN segments s ON s.id=a.segment_id
        LEFT JOIN pages p ON p.id=a.page_id
        ".$where."
        ORDER BY (a.status='pending') DESC,g.versions DESC,a.id DESC
        LIMIT ".$limit;
    return adm_db()->query($sql)->fetchAll()?:[];
}

function adm_seo_suggestions_niche_history(int $segmentId): array
{
    if($segmentId<=0)return [];
    $st=adm_db()->prepare("SELECT id,status,summary,model,input_hash,
        created_at,reviewed_at FROM ai_suggestions
        WHERE segment_id=? AND suggestion_type='seo_review'
        ORDER BY id DESC LIMIT 150");
    $st->execute([$segmentId]);return $st->fetchAll()?:[];
}

function adm_view_ai_suggestions_premium(): void
{
    $stats=adm_seo_suggestions_summary();
    $onlyDuplicates=(string)($_GET['duplicates']??'')==='1';
    $rows=adm_seo_suggestions_unique_rows($onlyDuplicates,250);
    $focus=max(0,(int)($_GET['niche']??0));
    $history=$focus>0?adm_seo_suggestions_niche_history($focus):[];
    $labels=['pending'=>'Pendente','approved'=>'Aprovada',
        'rejected'=>'Rejeitada','superseded'=>'Histórica'];
    ?>
    <div class="seo-dedup">
      <section class="panel seo-dedup-hero">
        <div>
          <span class="eyebrow">CONTROLE EDITORIAL · ANTIDUPLICIDADE</span>
          <h2>Sugestões SEO por nicho</h2>
          <p>Uma sugestão principal por segmento, mesmo que existam várias versões antigas. O bloqueio é aplicado <strong>antes de chamar o Gemini</strong> e vale para gerações manuais ou automáticas. Nenhum registro anterior foi apagado.</p>
        </div>
        <span class="pill on">Proteção por nicho</span>
      </section>
      <div class="metric-grid seo-dedup-metrics">
        <?=adm_metric('Sugestões históricas',number_format($stats['total'],0,',','.'),'Todos os registros originais')?>
        <?=adm_metric('Nichos distintos',number_format($stats['niches'],0,',','.'),'Agrupados por segmento')?>
        <?=adm_metric('Nichos com duplicatas',number_format($stats['duplicated_niches'],0,',','.'),'Exigem análise editorial',$stats['duplicated_niches']?'warn':'good')?>
        <?=adm_metric('Versões adicionais',number_format($stats['duplicate_versions'],0,',','.'),'Histórico preservado',$stats['duplicate_versions']?'warn':'good')?>
        <?=adm_metric('Pendências repetidas',number_format($stats['pending_duplicates'],0,',','.'),'Não geram novos pedidos Gemini',$stats['pending_duplicates']?'warn':'good')?>
      </div>
      <section class="panel seo-dedup-list">
        <div class="panel-head">
          <div><span class="eyebrow">REVISÃO SEM REPETIÇÕES</span><h2><?=$onlyDuplicates?'Nichos com sugestões repetidas':'Uma sugestão por nicho'?></h2></div>
          <div class="seo-dedup-actions">
            <a class="btn <?=$onlyDuplicates?'ghost':'primary'?>" href="<?=adm_e(adm_url('ai-suggestions'))?>">Todos os nichos</a>
            <a class="btn <?=$onlyDuplicates?'primary':'ghost'?>" href="<?=adm_e(adm_url('ai-suggestions',['duplicates'=>1]))?>">Analisar duplicados</a>
          </div>
        </div>
        <p class="muted seo-dedup-intro">Sugestões já aprovadas ou rejeitadas continuam registradas. Versões antigas permanecem acessíveis na análise do nicho. Aprovar aqui registra uma decisão, não altera a página automaticamente.</p>
        <?php foreach($rows as $row):
            $result=json_decode((string)($row['result_json']??''),true)?:[];
            $segmentId=(int)($row['segment_id']??0);
            $versions=(int)($row['versions']??1);
            $status=(string)($row['status']??'pending');
        ?>
          <article class="ai-review seo-dedup-card" id="seo-suggestion-<?=(int)$row['id']?>">
            <div class="ai-review-head">
              <div>
                <strong><?=adm_e((string)($row['segment_name']?:$row['route']?:'Nicho não identificado'))?></strong>
                <small><?=adm_e((string)($row['summary']??''))?> · <?=adm_e((string)($row['model']??''))?></small>
                <small>Registro #<?=(int)$row['id']?> · <?=adm_e((string)($row['created_at']??''))?></small>
              </div>
              <div class="seo-dedup-badges">
                <?php if($versions>1):?><span class="pill pending"><?=$versions?> versões históricas</span><?php endif;?>
                <span class="pill <?=$status==='approved'?'on':($status==='rejected'?'off':'pending')?>"><?=adm_e($labels[$status]??$status)?></span>
              </div>
            </div>
            <div class="ai-review-grid">
              <div><span class="eyebrow">Riscos</span><ul><?php foreach(($result['risks']??[]) as $item):?><li><?=adm_e((string)$item)?></li><?php endforeach;?></ul></div>
              <div><span class="eyebrow">Oportunidades</span><ul><?php foreach(($result['opportunities']??[]) as $item):?><li><?=adm_e((string)$item)?></li><?php endforeach;?></ul></div>
            </div>
            <?php if(!empty($result['title_suggestion'])):?><div class="suggestion-box">
              <b>Title sugerido</b><p><?=adm_e((string)$result['title_suggestion'])?></p>
              <b>Description sugerida</b><p><?=adm_e((string)($result['description_suggestion']??''))?></p>
            </div><?php endif;?>
            <?php if($versions>1 && $segmentId>0):?>
              <a class="seo-dedup-history-link" href="<?=adm_e(adm_url('ai-suggestions',['niche'=>$segmentId,'duplicates'=>$onlyDuplicates?'1':'0']))?>#seo-niche-history">Ver as <?=$versions?> versões deste nicho</a>
            <?php endif;?>
            <?php if($status==='pending'):?>
              <div class="form-actions">
                <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="review_ai_suggestion"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><input type="hidden" name="decision" value="approved"><button class="btn primary">Aprovar sugestão</button></form>
                <form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="review_ai_suggestion"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><input type="hidden" name="decision" value="rejected"><button class="btn ghost">Rejeitar</button></form>
              </div>
              <p class="muted">Esta decisão não modifica a página automaticamente.</p>
            <?php endif;?>
          </article>
        <?php endforeach;?>
        <?php if(!$rows):?><div class="empty-chart"><strong><?=$onlyDuplicates?'Nenhuma duplicata identificada':'Nenhuma sugestão ainda'?></strong><p><?=$onlyDuplicates?'Não foram encontradas várias versões para o mesmo segmento.':'Execute a auditoria SEO e envie páginas prioritárias à fila Gemini.'?></p></div><?php endif;?>
      </section>
      <?php if($focus>0):?>
        <section class="panel seo-dedup-history" id="seo-niche-history">
          <div class="panel-head"><div><span class="eyebrow">AUDITORIA HISTÓRICA</span><h2>Versões armazenadas do nicho #<?=$focus?></h2></div><a class="btn ghost" href="<?=adm_e(adm_url('ai-suggestions',['duplicates'=>$onlyDuplicates?'1':'0']))?>">Fechar histórico</a></div>
          <p class="muted">Histórico somente para consulta. Não apagamos sugestões, aprovações ou rejeições anteriores.</p>
          <div class="table-wrap"><table class="data-table"><thead><tr><th>Versão</th><th>Situação</th><th>Resumo</th><th>Gerada em</th></tr></thead><tbody>
            <?php foreach($history as $item):?><tr>
              <td>#<?=(int)$item['id']?></td>
              <td><?=adm_e($labels[(string)$item['status']]??(string)$item['status'])?></td>
              <td><?=adm_e((string)$item['summary'])?></td>
              <td><?=adm_e((string)$item['created_at'])?></td>
            </tr><?php endforeach;?>
            <?php if(!$history):?><tr><td colspan="4">Sem registros para este nicho.</td></tr><?php endif;?>
          </tbody></table></div>
        </section>
      <?php endif;?>
    </div>
    <?php
}
