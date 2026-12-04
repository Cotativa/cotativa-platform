<?php

declare(strict_types=1);

/**
 * Cotativa CRM — confirmed inbound contacts and manually created leads only.
 * Prospector discoveries are kept in Prospector; anonymous clicks in Interest.
 * Never sends an email, changes financial contracts or alters Prospector stages.
 */

function adm_crm_stages(): array
{
    return [
        'new'=>'Novo','contacted'=>'Em contato','qualified'=>'Qualificado',
        'meeting'=>'Reunião','proposal'=>'Proposta','won'=>'Fechado',
        'lost'=>'Perdido','archived'=>'Arquivado',
    ];
}
function adm_crm_priorities(): array
{
    return ['low'=>'Baixa','normal'=>'Normal','high'=>'Alta','urgent'=>'Urgente'];
}
function adm_crm_can_edit(): bool
{
    return in_array(strtolower((string)(adm_user()['role']??'')),
        ['administrator','admin','superadmin','owner'],true);
}
function adm_crm_clean(mixed $value,int $max=190): string
{
    return mb_substr(trim(strip_tags((string)$value)),0,$max);
}
function adm_crm_whatsapp(string $phone): string
{
    $digits=preg_replace('/\D/','',$phone)??'';
    if(strlen($digits)===10||strlen($digits)===11)$digits='55'.$digits;
    if(strlen($digits)<12||strlen($digits)>15)return '';
    return 'https://wa.me/'.$digits;
}
function adm_crm_users(): array
{
    if(!adm_table_exists('users'))return [];
    return adm_db()->query("SELECT id,name FROM users WHERE active=1 ORDER BY name LIMIT 100")->fetchAll()?:[];
}
function adm_crm_lead_row(int $id): ?array
{
    if($id<=0||!adm_table_exists('leads'))return null;
    $st=adm_db()->prepare("SELECT l.*,u.name assigned_name
        FROM leads l LEFT JOIN users u ON u.id=l.assigned_user_id
        WHERE l.id=? LIMIT 1");
    $st->execute([$id]);
    return $st->fetch()?:null;
}
function adm_crm_lead_payload(array $lead): array
{
    $payload=json_decode((string)($lead['payload_json']??''),true);
    return is_array($payload)?$payload:[];
}
function adm_crm_lead_company(array $lead): string
{
    $payload=adm_crm_lead_payload($lead);
    return trim((string)($lead['company']??''))?:trim((string)($payload['company']??''));
}
function adm_crm_lead_service(array $lead): string
{
    $payload=adm_crm_lead_payload($lead);
    return trim((string)($lead['service_interest']??''))
        ?:trim((string)($payload['sector']??$payload['service']??''));
}

function adm_crm_stats(): array
{
    $out=['total'=>0,'new'=>0,'contacted'=>0,'qualified'=>0,'meeting'=>0,
        'proposal'=>0,'won'=>0,'lost'=>0,'archived'=>0,'overdue'=>0,'open_value'=>0.0];
    if(!adm_table_exists('leads'))return $out;
    $stmt=adm_db()->query("SELECT status,COUNT(*) total,
        COALESCE(SUM(CASE WHEN status NOT IN ('won','lost','archived')
          THEN estimated_value ELSE 0 END),0) potential_value
        FROM leads GROUP BY status");
    foreach($stmt->fetchAll()?:[] as $row){
        $stage=(string)$row['status'];
        $n=(int)$row['total'];$out['total']+=$n;
        if(isset($out[$stage]))$out[$stage]+=$n;
        $out['open_value']+=(float)$row['potential_value'];
    }
    $out['overdue']=(int)(adm_db()->query("SELECT COUNT(*) FROM leads
      WHERE next_followup_at<NOW()
        AND status NOT IN ('won','lost','archived')")->fetchColumn()?:0);
    return $out;
}

function adm_crm_page(int $page,string $stage,string $query,string $focus,int $perPage=28): array
{
    $page=max(1,$page);
    $perPage=max(10,min(60,$perPage));
    $where=['1=1'];$params=[];
    $stages=adm_crm_stages();
    if(isset($stages[$stage])){$where[]='l.status=?';$params[]=$stage;}
    if($focus==='overdue'){
        $where[]="l.next_followup_at<NOW() AND l.status NOT IN ('won','lost','archived')";
    }
    $query=mb_substr(trim($query),0,100);
    if($query!==''){
        $term='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$query).'%';
        $where[]='(l.name LIKE ? OR l.company LIKE ? OR l.email LIKE ? OR l.phone LIKE ? OR l.service_interest LIKE ? OR l.payload_json LIKE ?)';
        array_push($params,$term,$term,$term,$term,$term,$term);
    }
    $filter=implode(' AND ',$where);
    $count=adm_db()->prepare('SELECT COUNT(*) FROM leads l WHERE '.$filter);
    $count->execute($params);
    $total=(int)($count->fetchColumn()?:0);
    $pages=max(1,(int)ceil($total/$perPage));$page=min($page,$pages);
    $offset=($page-1)*$perPage;
    $sql="SELECT l.id,l.name,l.company,l.phone,l.email,l.source,l.status,l.priority,
        l.service_interest,l.assigned_user_id,l.estimated_value,l.next_followup_at,
        l.created_at,l.updated_at,l.payload_json,u.name assigned_name
        FROM leads l LEFT JOIN users u ON u.id=l.assigned_user_id
        WHERE ".$filter." ORDER BY
        CASE WHEN l.next_followup_at<NOW() AND l.status NOT IN ('won','lost','archived') THEN 0 ELSE 1 END,
        FIELD(l.priority,'urgent','high','normal','low'),
        l.created_at DESC LIMIT ".$perPage." OFFSET ".$offset;
    $stmt=adm_db()->prepare($sql);$stmt->execute($params);
    return ['rows'=>$stmt->fetchAll()?:[],'total'=>$total,
        'page'=>$page,'pages'=>$pages,'per_page'=>$perPage];
}

function adm_crm_linked_prospector(int $leadId): int
{
    if($leadId<=0||!adm_table_exists('site_intelligence_public_requests'))return 0;
    $st=adm_db()->prepare("SELECT prospector_lead_id
        FROM site_intelligence_public_requests
        WHERE generic_lead_id=? AND prospector_lead_id IS NOT NULL
        ORDER BY id DESC LIMIT 1");
    $st->execute([$leadId]);
    return (int)($st->fetchColumn()?:0);
}

function adm_crm_lead_activities(int $id): array
{
    if($id<=0||!adm_table_exists('crm_lead_activities'))return [];
    $st=adm_db()->prepare("SELECT a.*,u.name user_name FROM crm_lead_activities a
        LEFT JOIN users u ON u.id=a.user_id
        WHERE a.lead_id=? ORDER BY a.id DESC LIMIT 80");
    $st->execute([$id]);return $st->fetchAll()?:[];
}
function adm_crm_activity_add(int $leadId,string $type,string $details,
    ?string $previous=null,?string $next=null): void
{
    $st=adm_db()->prepare("INSERT INTO crm_lead_activities
      (lead_id,user_id,activity_type,details,previous_stage,next_stage,created_at)
      VALUES(?,?,?,?,?,?,NOW())");
    $st->execute([$leadId,(int)(adm_user()['id']??0)?:null,
        $type,mb_substr($details,0,2000),$previous,$next]);
}

function adm_crm_lead_create(array $input): int
{
    if(!adm_crm_can_edit())throw new RuntimeException('Sem permissão para cadastrar leads.');
    if(!adm_table_exists('leads'))throw new RuntimeException('Cadastro de leads ainda não instalado.');
    $name=adm_crm_clean($input['name']??'',190);
    $company=adm_crm_clean($input['company']??'',190);
    $email=strtolower(adm_crm_clean($input['email']??'',190));
    $phone=adm_crm_clean($input['phone']??'',80);
    $service=adm_crm_clean($input['service_interest']??'',160);
    if(mb_strlen($name)<2)throw new RuntimeException('Informe o nome do contato.');
    if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('E-mail inválido.');
    if($email===''&&strlen(preg_replace('/\D/','',$phone)??'')<10)
        throw new RuntimeException('Informe ao menos um e-mail ou WhatsApp válido.');
    $db=adm_db();
    if($email!==''){
        $q=$db->prepare('SELECT id FROM leads WHERE LOWER(TRIM(email))=? ORDER BY id DESC LIMIT 1');
        $q->execute([$email]);$found=(int)($q->fetchColumn()?:0);
        if($found>0)throw new RuntimeException('Já existe um lead com esse e-mail (#'.$found.'). Abra o cadastro existente.');
    }
    // Check a previously submitted phone, but never overwrite a possibly
    // different customer's contact details automatically.
    $digits=preg_replace('/\\D/','',$phone)??'';
    if(strlen($digits)>=10){
        $tail=substr($digits,-10);
        $q=$db->prepare("SELECT id FROM leads WHERE phone IS NOT NULL
            AND REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'(',''),')',''),'+','') LIKE ?
            ORDER BY id DESC LIMIT 1");
        $q->execute(['%'.$tail]);$existing=(int)($q->fetchColumn()?:0);
        if($existing>0)throw new RuntimeException('Possível contato duplicado pelo telefone (#'.$existing.'). Revise o cadastro existente.');
    }
    $db->beginTransaction();
    try{
        $q=$db->prepare("INSERT INTO leads
          (name,company,email,phone,source,page_url,utm_json,status,payload_json,
           priority,service_interest,created_at,updated_at)
          VALUES(?,?,?,?,'manual','/admin/','{}','new','{}','normal',?,NOW(),NOW())");
        $q->execute([$name,$company,$email?:null,$phone?:null,$service]);
        $id=(int)$db->lastInsertId();
        adm_crm_activity_add($id,'created','Cadastro manual no CRM Cotativa.');
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    adm_audit('cot_crm_lead_created','lead',(string)$id,['source'=>'manual']);
    return $id;
}

function adm_crm_followup_parse(mixed $value): ?string
{
    $raw=trim((string)$value);
    if($raw==='')return null;
    $time=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$raw);
    if(!$time || $time->format('Y-m-d\TH:i')!==$raw)throw new RuntimeException('Data ou horário do próximo contato inválido.');
    return $time->format('Y-m-d H:i:s');
}

function adm_crm_lead_update(int $id,array $input): void
{
    if(!adm_crm_can_edit())throw new RuntimeException('Sem permissão para editar leads.');
    $old=adm_crm_lead_row($id);
    if(!$old)throw new RuntimeException('Lead não encontrado.');
    $stage=(string)($input['stage']??$old['status']);
    $priority=(string)($input['priority']??$old['priority']);
    if(!isset(adm_crm_stages()[$stage]))throw new RuntimeException('Etapa comercial inválida.');
    if(!isset(adm_crm_priorities()[$priority]))throw new RuntimeException('Prioridade inválida.');
    $company=adm_crm_clean($input['company']??'',190);
    $service=adm_crm_clean($input['service_interest']??'',160);
    $assigned=max(0,(int)($input['assigned_user_id']??0));
    if($assigned>0){
        $q=adm_db()->prepare('SELECT COUNT(*) FROM users WHERE id=? AND active=1');
        $q->execute([$assigned]);
        if((int)$q->fetchColumn()===0)throw new RuntimeException('Responsável não encontrado ou inativo.');
    }
    $followup=adm_crm_followup_parse($input['next_followup_at']??'');
    $amountRaw=str_replace(',','.',trim((string)($input['estimated_value']??'')));
    if($amountRaw!=='' && (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D',$amountRaw)
        ||(float)$amountRaw>99999999.99)){
        throw new RuntimeException('Valor potencial inválido.');
    }
    $amount=$amountRaw===''?null:round((float)$amountRaw,2);
    $contactDone=(string)($input['contact_done']??'')==='1';
    $note=trim((string)($input['note']??''));
    if(mb_strlen($note)>2000)throw new RuntimeException('Observação deve ter até 2.000 caracteres.');

    $db=adm_db();$db->beginTransaction();
    try{
        $q=$db->prepare("UPDATE leads SET company=?,service_interest=?,status=?,priority=?,
            assigned_user_id=?,estimated_value=?,next_followup_at=?,
            last_contact_at=CASE WHEN ?=1 THEN NOW() ELSE last_contact_at END,
            closed_at=CASE WHEN ? IN ('won','lost') THEN COALESCE(closed_at,NOW()) ELSE NULL END,
            updated_at=NOW() WHERE id=?");
        $q->execute([$company,$service,$stage,$priority,$assigned?:null,$amount,$followup,$contactDone?1:0,$stage,$id]);
        $changes=[];
        if((string)$old['status']!==$stage)$changes[]='Etapa: '.(adm_crm_stages()[(string)$old['status']]??$old['status']).' → '.adm_crm_stages()[$stage];
        if((string)$old['priority']!==$priority)$changes[]='Prioridade: '.(adm_crm_priorities()[$priority]??$priority);
        if((int)($old['assigned_user_id']??0)!==$assigned)$changes[]='Responsável atualizado';
        if((string)($old['next_followup_at']??'')!==($followup??''))$changes[]='Próximo contato atualizado';
        if((string)($old['service_interest']??'')!==$service)$changes[]='Serviço de interesse atualizado';
        if($changes)adm_crm_activity_add($id,'updated',implode(' · ',$changes),(string)$old['status'],$stage);
        if($contactDone)adm_crm_activity_add($id,'contact','Atendimento realizado e registrado pelo operador.');
        if($note!=='')adm_crm_activity_add($id,'note',$note);
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    adm_audit('cot_crm_lead_updated','lead',(string)$id,
        ['previous_stage'=>(string)$old['status'],'new_stage'=>$stage,'has_note'=>$note!=='']);
}

function adm_view_leads(): void
{
    $installed=adm_table_exists('leads')&&adm_table_exists('crm_lead_activities');
    $stats=$installed?adm_crm_stats():[];
    $stage=(string)($_GET['status']??'all');
    $query=mb_substr(trim((string)($_GET['q']??'')),0,100);
    $focus=(string)($_GET['focus']??'');
    $page=max(1,(int)($_GET['p']??1));
    $listing=$installed?adm_crm_page($page,$stage,$query,$focus):['rows'=>[],'total'=>0,'pages'=>1,'page'=>1];
    $id=max(0,(int)($_GET['lead']??0));
    $lead=$installed&&$id>0?adm_crm_lead_row($id):null;
    $activities=$lead?adm_crm_lead_activities($id):[];
    $users=$installed?adm_crm_users():[];
    $canEdit=adm_crm_can_edit();
    $stages=adm_crm_stages();
    $priorities=adm_crm_priorities();
    $link=static fn(int $number):string=>adm_url('leads',[
        'p'=>$number,'status'=>$stage,'q'=>$query,'focus'=>$focus
    ]).'#cot-crm-list';
    ?>
    <div class="cot-commercial-shell cot-crm">
      <section class="cot-commercial-hero">
        <div>
          <span class="eyebrow">CRM · PIPELINE COMERCIAL COTATIVA</span>
          <h2>Central de Leads</h2>
          <p>Organize solicitações reais de clientes, diagnósticos públicos e cadastros manuais. Registre a próxima ação, o responsável e a evolução da negociação, sem confundir empresas apenas descobertas pelo Caçador com contatos interessados.</p>
          <div class="cot-commercial-hero-actions">
            <a class="btn ghost" href="<?=adm_e(adm_url('interest'))?>">Painel de Interesse</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('conversions'))?>">Conversões</a>
            <a class="btn ghost" href="<?=adm_e(adm_url('prospector-portfolio'))?>">Carteira do Prospector</a>
          </div>
        </div>
        <span class="cot-commercial-live <?=$installed?'on':'off'?>"><?=$installed?'CRM ATIVO':'CRM EM CONFIGURAÇÃO'?></span>
      </section>
      <?php if(!$installed):?>
        <div class="inline-note danger">As tabelas do CRM ainda não estão disponíveis. Execute a migração v4.29.45 pelo Deploy Center.</div>
      <?php endif;?>
      <div class="cot-commercial-kpis">
        <?php foreach([
            ['Leads cadastrados',(int)($stats['total']??0),'Contatos reais',''],
            ['Novos',(int)($stats['new']??0),'Aguardando atendimento',''],
            ['Reuniões',(int)($stats['meeting']??0),'Em negociação',''],
            ['Propostas',(int)($stats['proposal']??0),'Oportunidades abertas',''],
            ['Próximos contatos vencidos',(int)($stats['overdue']??0),'Precisam de ação','warn']
        ] as [$label,$value,$desc,$tone]):?><article class="<?=$tone?>">
          <span><?=adm_e($label)?></span><strong><?=number_format($value,0,',','.')?></strong><small><?=adm_e($desc)?></small>
        </article><?php endforeach;?>
      </div>
      <div class="cot-crm-stages">
        <?php foreach($stages as $slug=>$label):
            if($slug==='archived')continue;
        ?>
          <a href="<?=adm_e(adm_url('leads',['status'=>$slug]))?>#cot-crm-list" class="<?=$stage===$slug?'active':''?>">
            <span><?=adm_e($label)?></span><strong><?=intval($stats[$slug]??0)?></strong>
          </a>
        <?php endforeach;?>
      </div>

      <?php if($canEdit&&$installed):?>
        <section class="panel cot-crm-new">
          <details>
            <summary>+ Cadastrar lead manualmente</summary>
            <form method="post" class="cot-crm-form-grid">
              <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
              <input type="hidden" name="action" value="cot_crm_lead_create">
              <label><span>Nome do contato *</span><input name="name" maxlength="190" required></label>
              <label><span>Empresa</span><input name="company" maxlength="190"></label>
              <label><span>E-mail</span><input name="email" type="email" maxlength="190"></label>
              <label><span>WhatsApp</span><input name="phone" type="tel" maxlength="80"></label>
              <label class="wide"><span>Serviço de interesse</span><input name="service_interest" maxlength="160" placeholder="Ex.: Google Ads, SEO, criação de site"></label>
              <button class="btn primary" type="submit">Cadastrar novo lead</button>
            </form>
          </details>
        </section>
      <?php endif;?>

      <section class="panel cot-crm-list" id="cot-crm-list">
        <div class="panel-head">
          <div><span class="eyebrow">CARTEIRA DE CONTATOS</span><h2>Leads e oportunidades</h2>
            <p>Pesquisa no banco inteiro, com filtros de etapa e acompanhamento de follow-ups.</p></div>
          <span class="soft-tag"><?=intval($listing['total'])?> resultado(s)</span>
        </div>
        <form method="get" class="cot-crm-filters">
          <input type="hidden" name="page" value="leads">
          <label><span>Buscar contato, empresa ou serviço</span><input name="q" value="<?=adm_e($query)?>" placeholder="Nome, e-mail, telefone ou serviço"></label>
          <label><span>Etapa</span><select name="status">
            <option value="all">Todas as etapas</option>
            <?php foreach($stages as $slug=>$label):?><option value="<?=adm_e($slug)?>" <?=$stage===$slug?'selected':''?>><?=adm_e($label)?></option><?php endforeach;?>
          </select></label>
          <label><span>Prioridade de atenção</span><select name="focus">
            <option value="">Todos</option><option value="overdue" <?=$focus==='overdue'?'selected':''?>>Próximos contatos vencidos</option>
          </select></label>
          <button class="btn primary" type="submit">Filtrar</button>
          <a class="btn ghost" href="<?=adm_e(adm_url('leads'))?>">Limpar</a>
        </form>
        <div class="cot-commercial-table-wrap">
          <table class="cot-commercial-table cot-crm-table">
            <thead><tr><th>Contato / empresa</th><th>Origem</th><th>Etapa</th><th>Responsável</th><th>Próxima ação</th><th></th></tr></thead>
            <tbody>
              <?php foreach($listing['rows'] as $item):
                $due=(string)($item['next_followup_at']??'');
                $late=$due!==''&&strtotime($due)<time()&&!in_array((string)$item['status'],['won','lost','archived'],true);
                $source=(string)($item['source']??'');
                $sourceLabel=match($source){'site_intelligence_public'=>'Diagnóstico público','manual'=>'Manual',default=>($source!==''?$source:'Não identificado')};
              ?>
                <tr>
                  <td><strong><?=adm_e((string)($item['name']?:$item['company']?:'Contato sem nome'))?></strong>
                    <small><?=adm_e(adm_crm_lead_company($item))?> · <?=adm_e(adm_crm_lead_service($item))?></small>
                    <small><?=adm_e((string)($item['email']?:$item['phone']?:''))?></small>
                  </td>
                  <td><?=adm_e($sourceLabel)?></td>
                  <td><span class="cot-crm-stage-label"><?=adm_e($stages[(string)$item['status']]??(string)$item['status'])?></span>
                    <small><?=adm_e($priorities[(string)($item['priority']??'normal')]??'Normal')?></small></td>
                  <td><?=adm_e((string)($item['assigned_name']??'Sem responsável'))?></td>
                  <td class="<?=$late?'cot-crm-overdue':''?>"><?=adm_e($due!==''?date('d/m/Y H:i',strtotime($due)?:time()):'Não agendado')?></td>
                  <td><a class="btn ghost" href="<?=adm_e(adm_url('leads',['lead'=>(int)$item['id'],'status'=>$stage,'q'=>$query,'focus'=>$focus]))?>#cot-crm-detail">Abrir</a></td>
                </tr>
              <?php endforeach;?>
              <?php if(empty($listing['rows'])):?><tr><td colspan="6">Nenhum lead encontrado para esses filtros.</td></tr><?php endif;?>
            </tbody>
          </table>
        </div>
        <?php if((int)$listing['pages']>1):?>
          <nav class="cot-crm-pagination" aria-label="Navegação de leads">
            <?php if($listing['page']>1):?><a href="<?=adm_e($link($listing['page']-1))?>">← Anterior</a><?php endif;?>
            <span>Página <?=intval($listing['page'])?> de <?=intval($listing['pages'])?></span>
            <?php if($listing['page']<$listing['pages']):?><a href="<?=adm_e($link($listing['page']+1))?>">Próxima →</a><?php endif;?>
          </nav>
        <?php endif;?>
      </section>

      <?php if($lead):
        $payload=adm_crm_lead_payload($lead);
        $wa=adm_crm_whatsapp((string)($lead['phone']??''));
        $linkedScan=(int)($payload['scan_id']??0);
        $linkedProspector=adm_crm_linked_prospector($id);
        $next=(string)($lead['next_followup_at']??'');
        $nextValue=$next!==''?date('Y-m-d\TH:i',strtotime($next)?:time()):'';
      ?>
      <section class="panel cot-crm-detail" id="cot-crm-detail">
        <div class="panel-head">
          <div><span class="eyebrow">FICHA COMERCIAL #<?=$id?></span><h2><?=adm_e((string)($lead['name']??'Contato'))?></h2>
            <p><?=adm_e(adm_crm_lead_company($lead))?> · <?=adm_e(adm_crm_lead_service($lead))?></p></div>
          <div class="cot-commercial-hero-actions">
            <?php if($wa!==''):?><a href="<?=adm_e($wa)?>" class="btn primary" target="_blank" rel="noopener noreferrer">Conversar no WhatsApp</a><?php endif;?>
            <?php if(filter_var((string)($lead['email']??''),FILTER_VALIDATE_EMAIL)):?><a class="btn ghost" href="mailto:<?=adm_e((string)$lead['email'])?>">Abrir e-mail</a><?php endif;?>
            <?php if($linkedScan>0):?><a class="btn ghost" href="<?=adm_e(adm_url('site-intelligence',['scan'=>$linkedScan]))?>">Ver diagnóstico #<?=$linkedScan?></a><?php endif;?>
            <?php if($linkedProspector>0):?><a class="btn ghost" href="<?=adm_e(adm_url('prospector-portfolio',['lead'=>$linkedProspector]))?>">Histórico no Prospector</a><?php endif;?>
          </div>
        </div>
        <div class="cot-crm-detail-grid">
          <div>
            <?php if($canEdit):?>
              <form method="post" class="cot-crm-edit">
                <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
                <input type="hidden" name="action" value="cot_crm_lead_update">
                <input type="hidden" name="lead_id" value="<?=$id?>">
                <div class="cot-crm-form-grid">
                  <label><span>Empresa</span><input name="company" maxlength="190" value="<?=adm_e(adm_crm_lead_company($lead))?>"></label>
                  <label><span>Serviço / necessidade</span><input name="service_interest" maxlength="160" value="<?=adm_e(adm_crm_lead_service($lead))?>"></label>
                  <label><span>Etapa comercial</span><select name="stage" required>
                    <?php if(!isset($stages[(string)$lead['status']])):?>
                      <option value="" selected>Revisar etapa antiga: <?=adm_e((string)$lead['status'])?></option>
                    <?php endif;?>
                    <?php foreach($stages as $slug=>$label):?><option value="<?=adm_e($slug)?>" <?=$lead['status']===$slug?'selected':''?>><?=adm_e($label)?></option><?php endforeach;?>
                  </select></label>
                  <label><span>Prioridade</span><select name="priority">
                    <?php foreach($priorities as $slug=>$label):?><option value="<?=adm_e($slug)?>" <?=(string)($lead['priority']??'normal')===$slug?'selected':''?>><?=adm_e($label)?></option><?php endforeach;?>
                  </select></label>
                  <label><span>Responsável</span><select name="assigned_user_id">
                    <option value="0">Não atribuído</option>
                    <?php foreach($users as $user):?><option value="<?=intval($user['id'])?>" <?=(int)($lead['assigned_user_id']??0)===(int)$user['id']?'selected':''?>><?=adm_e((string)$user['name'])?></option><?php endforeach;?>
                  </select></label>
                  <label><span>Próximo contato</span><input type="datetime-local" name="next_followup_at" value="<?=adm_e($nextValue)?>"></label>
                  <label><span>Valor potencial (R$)</span><input type="number" step="0.01" min="0" max="99999999.99" name="estimated_value" value="<?=adm_e((string)($lead['estimated_value']??''))?>"></label>
                  <label class="wide cot-crm-contact-done"><input type="checkbox" name="contact_done" value="1"> Registrar contato realizado agora (atualiza a data e a timeline)</label>
                  <label class="wide"><span>Observação / interação</span><textarea name="note" rows="3" maxlength="2000" placeholder="Registre a conversa, objeção, proposta ou próximo passo."></textarea></label>
                </div>
                <button class="btn primary" type="submit">Salvar ficha e histórico</button>
              </form>
            <?php else:?>
              <p class="muted">A atualização desta ficha está disponível para administradores autorizados.</p>
            <?php endif;?>
          </div>
          <div class="cot-crm-timeline">
            <h3>Histórico comercial</h3>
            <?php foreach($activities as $activity):?>
              <article>
                <strong><?=adm_e((string)$activity['activity_type'])?></strong>
                <small><?=adm_e((string)$activity['created_at'])?> · <?=adm_e((string)($activity['user_name']??'Sistema'))?></small>
                <p><?=nl2br(adm_e((string)($activity['details']??'')))?></p>
              </article>
            <?php endforeach;?>
            <?php if(!$activities):?><p class="muted">Sem atividades registradas até agora. Dados antigos foram preservados.</p><?php endif;?>
          </div>
        </div>
      </section>
      <?php endif;?>
      <p class="cot-commercial-disclaimer">O valor potencial é uma estimativa comercial, não faturamento. Marcar uma negociação como fechada não gera automaticamente contrato no Finance Lab. A ficha não realiza envios automáticos e respeita as regras de e-mail e supressão da Cotativa.</p>
    </div>
    <?php
}
