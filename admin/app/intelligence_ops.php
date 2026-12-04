<?php

declare(strict_types=1);

/**
 * Cotativa Intelligence Operations v4.7.1
 * Real modules for AI History, Prompts, Tasks and Logs.
 */

function adm_iops_query(string $sql,array $args=[]): array
{
    try{$st=adm_db()->prepare($sql);$st->execute($args);return $st->fetchAll()?:[];}
    catch(Throwable $e){adm_log('IOPS_QUERY_ERROR',['error'=>$e->getMessage(),'sql'=>mb_substr($sql,0,240)]);return [];}
}

function adm_iops_scalar(string $sql,array $args=[],mixed $default=0): mixed
{
    try{$st=adm_db()->prepare($sql);$st->execute($args);$v=$st->fetchColumn();return $v===false?$default:$v;}
    catch(Throwable){return $default;}
}

function adm_iops_task_label(string $type): string
{
    return match($type){
        'category_dna'=>'DNA de categoria',
        'editorial_generation'=>'Geração editorial',
        'seo_optimization'=>'SEO / metadados',
        'social_copy'=>'Conteúdo social',
        'healthcheck'=>'Teste de modelo',
        'general'=>'Uso geral',
        default=>ucfirst(str_replace('_',' ',$type)),
    };
}

function adm_iops_prompt_rows(): array
{
    if(!adm_table_exists('ai_prompt_templates')) return [];
    return adm_iops_query("SELECT * FROM ai_prompt_templates ORDER BY active DESC,sort_order ASC,id ASC");
}

function adm_iops_prompt(int $id): ?array
{
    $r=adm_iops_query("SELECT * FROM ai_prompt_templates WHERE id=? LIMIT 1",[$id]);
    return $r[0]??null;
}

function adm_iops_save_prompt(array $data): int
{
    $id=(int)($data['id']??0);
    $key=trim((string)($data['prompt_key']??''));
    $title=trim((string)($data['title']??''));
    $task=trim((string)($data['task_type']??'general'));
    $instruction=trim((string)($data['instruction']??''));
    $notes=trim((string)($data['notes']??''));
    $active=!empty($data['active'])?1:0;
    if($key===''||!preg_match('/^[a-z0-9_.-]{2,80}$/',$key)) throw new RuntimeException('Chave do prompt inválida. Use letras minúsculas, números, ponto, hífen ou underline.');
    if($title==='') throw new RuntimeException('Informe o nome do prompt.');
    if($instruction==='') throw new RuntimeException('A instrução do prompt não pode ficar vazia.');

    if($active){
        adm_db()->prepare("UPDATE ai_prompt_templates SET active=0,updated_at=NOW() WHERE task_type=? AND id<>?")->execute([$task,$id]);
    }

    if($id>0){
        $old=adm_iops_prompt($id);if(!$old)throw new RuntimeException('Prompt não encontrado.');
        if((string)$old['instruction']!==$instruction || (string)$old['title']!==$title || (string)$old['task_type']!==$task){
            adm_db()->prepare("INSERT INTO ai_prompt_versions(prompt_id,version_no,title,task_type,instruction,notes,created_by,created_at)
                VALUES(?,?,?,?,?,?,?,NOW())")->execute([$id,(int)$old['version_no'],(string)$old['title'],(string)$old['task_type'],(string)$old['instruction'],(string)$old['notes'],(int)(adm_user()['id']??0)?:null]);
        }
        $next=(int)$old['version_no']+(((string)$old['instruction']!==$instruction || (string)$old['title']!==$title || (string)$old['task_type']!==$task)?1:0);
        adm_db()->prepare("UPDATE ai_prompt_templates SET prompt_key=?,title=?,task_type=?,instruction=?,notes=?,active=?,version_no=?,updated_by=?,updated_at=NOW() WHERE id=?")
            ->execute([$key,$title,$task,$instruction,$notes,$active,$next,(int)(adm_user()['id']??0)?:null,$id]);
        adm_audit('ai_prompt_updated','ai_prompt',(string)$id,['key'=>$key,'version'=>$next,'active'=>(bool)$active]);
        return $id;
    }

    adm_db()->prepare("INSERT INTO ai_prompt_templates(prompt_key,title,task_type,instruction,notes,active,version_no,sort_order,created_by,updated_by,created_at,updated_at)
        VALUES(?,?,?,?,?,?,1,100,?,?,NOW(),NOW())")->execute([$key,$title,$task,$instruction,$notes,$active,(int)(adm_user()['id']??0)?:null,(int)(adm_user()['id']??0)?:null]);
    $id=(int)adm_db()->lastInsertId();
    adm_audit('ai_prompt_created','ai_prompt',(string)$id,['key'=>$key,'active'=>(bool)$active]);
    return $id;
}

function adm_iops_task_rows(string $status='open',int $limit=80): array
{
    if(!adm_table_exists('admin_tasks')) return [];
    $where='1=1';$args=[];
    if($status!=='all'){$where='status=?';$args[]=$status;}
    return adm_iops_query("SELECT t.*,u.name created_by_name FROM admin_tasks t LEFT JOIN users u ON u.id=t.created_by WHERE $where ORDER BY FIELD(priority,'urgent','high','normal','low'),due_at IS NULL,due_at ASC,id DESC LIMIT ".max(1,min(200,$limit)),$args);
}

function adm_iops_save_task(array $data): int
{
    $title=trim((string)($data['title']??''));
    if($title==='')throw new RuntimeException('Informe o título da tarefa.');
    $priority=(string)($data['priority']??'normal');if(!in_array($priority,['low','normal','high','urgent'],true))$priority='normal';
    $due=trim((string)($data['due_at']??''));$due=$due!==''?date('Y-m-d H:i:s',strtotime($due)):null;
    $description=trim((string)($data['description']??''));
    adm_db()->prepare("INSERT INTO admin_tasks(title,description,priority,status,due_at,source_type,created_by,created_at,updated_at)
      VALUES(?,?,?,'open',?,'manual',?,NOW(),NOW())")->execute([$title,$description,$priority,$due,(int)(adm_user()['id']??0)?:null]);
    $id=(int)adm_db()->lastInsertId();adm_audit('admin_task_created','admin_task',(string)$id,['priority'=>$priority]);return $id;
}

function adm_iops_task_set_status(int $id,string $status): void
{
    if(!in_array($status,['open','done','cancelled'],true))throw new RuntimeException('Status de tarefa inválido.');
    $done=$status==='done'?'NOW()':'NULL';
    adm_db()->exec("UPDATE admin_tasks SET status=".adm_db()->quote($status).",completed_at=$done,updated_at=NOW() WHERE id=".(int)$id);
    adm_audit('admin_task_status','admin_task',(string)$id,['status'=>$status]);
}

function adm_iops_operational_attention(int $limit=30): array
{
    $out=[];
    foreach(adm_iops_query("SELECT id,type,status,attempts,max_attempts,run_after,last_error,updated_at FROM jobs WHERE status IN ('failed','retry') ORDER BY FIELD(status,'failed','retry'),updated_at DESC LIMIT ".max(1,$limit)) as $r){
        $out[]=['kind'=>'job','id'=>(int)$r['id'],'tone'=>$r['status']==='failed'?'off':'pending','title'=>function_exists('adm_autopilot_job_type_label')?adm_autopilot_job_type_label((string)$r['type']):(string)$r['type'],'detail'=>(string)($r['last_error']?:('Tentativa '.(int)$r['attempts'].'/'.(int)$r['max_attempts'])),'at'=>(string)$r['updated_at'],'url'=>adm_url('jobs')];
    }
    if(adm_table_exists('autopilot_manual_exceptions')){
        foreach(adm_iops_query("SELECT * FROM autopilot_manual_exceptions WHERE status IN ('open','retrying') ORDER BY updated_at DESC LIMIT ".max(1,$limit)) as $r){
            $out[]=['kind'=>'exception','id'=>(int)$r['id'],'tone'=>'warn','title'=>'Exceção · '.(function_exists('adm_autopilot_job_type_label')?adm_autopilot_job_type_label((string)$r['job_type']):(string)$r['job_type']),'detail'=>(string)($r['reason']?:$r['last_error']?:'Revisão manual necessária'),'at'=>(string)$r['updated_at'],'url'=>adm_url('autopilot')];
        }
    }
    usort($out,fn($a,$b)=>strcmp((string)$b['at'],(string)$a['at']));
    return array_slice($out,0,$limit);
}

function adm_iops_log_rows(string $source='all',int $limit=120): array
{
    $limit=max(20,min(300,$limit));$rows=[];
    if($source==='all'||$source==='audit'){
        foreach(adm_iops_query("SELECT id,action,entity,entity_id,meta_json,created_at FROM audit_logs ORDER BY id DESC LIMIT $limit") as $r){
            $meta=json_decode((string)($r['meta_json']??'{}'),true);if(!is_array($meta))$meta=[];
            $rows[]=['source'=>'AUDIT','level'=>'info','at'=>$r['created_at'],'title'=>$r['action'],'detail'=>trim((string)$r['entity'].(!empty($r['entity_id'])?' #'.$r['entity_id']:'')),'meta'=>$meta];
        }
    }
    if($source==='all'||$source==='worker'){
        foreach(adm_iops_query("SELECT id,status,message,jobs_processed,started_at,finished_at FROM cron_logs ORDER BY id DESC LIMIT $limit") as $r){
            $rows[]=['source'=>'WORKER','level'=>in_array((string)$r['status'],['done','success'],true)?'success':'error','at'=>$r['finished_at']?:$r['started_at'],'title'=>'Worker · '.strtoupper((string)$r['status']),'detail'=>(string)$r['message'],'meta'=>['jobs'=>(int)$r['jobs_processed']]];
        }
    }
    if($source==='all'||$source==='autopilot'){
        foreach(adm_iops_query("SELECT id,event_type,severity,title,message,meta_json,created_at FROM autopilot_events ORDER BY id DESC LIMIT $limit") as $r){
            $meta=json_decode((string)($r['meta_json']??'{}'),true);if(!is_array($meta))$meta=[];
            $rows[]=['source'=>'AUTOPILOT','level'=>(string)$r['severity'],'at'=>$r['created_at'],'title'=>(string)$r['title'],'detail'=>(string)$r['message'],'meta'=>$meta];
        }
    }
    if($source==='all'||$source==='ai'){
        foreach(adm_iops_query("SELECT id,model,task_type,status,http_code,is_fallback,latency_ms,error_message,created_at FROM ai_model_events ORDER BY id DESC LIMIT $limit") as $r){
            $rows[]=['source'=>'AI','level'=>$r['status']==='success'?'success':($r['status']==='limited'?'warning':'error'),'at'=>$r['created_at'],'title'=>(string)$r['model'].' · '.adm_iops_task_label((string)$r['task_type']),'detail'=>$r['status'].($r['http_code']?' · HTTP '.$r['http_code']:'').($r['latency_ms']?' · '.number_format(((int)$r['latency_ms'])/1000,1,',','.').'s':'').(!empty($r['error_message'])?' · '.$r['error_message']:''),'meta'=>['fallback'=>(bool)$r['is_fallback']]];
        }
    }
    usort($rows,fn($a,$b)=>strcmp((string)$b['at'],(string)$a['at']));
    return array_slice($rows,0,$limit);
}

function adm_iops_file_log_tail(int $lines=80): array
{
    $path=COTATIVA_ROOT.'/storage/logs/admin.log';if(!is_file($path)||!is_readable($path))return [];
    $lines=max(10,min(200,$lines));$fh=fopen($path,'rb');if(!$fh)return [];
    $buffer='';$chunk=4096;fseek($fh,0,SEEK_END);$pos=ftell($fh);
    while($pos>0 && substr_count($buffer,"\n")<=$lines+2){
        $read=min($chunk,$pos);$pos-=$read;fseek($fh,$pos);$buffer=fread($fh,$read).$buffer;
    }
    fclose($fh);$all=preg_split('/\r?\n/',trim($buffer))?:[];return array_slice($all,-$lines);
}

function adm_iops_handle_post_action(string $action): bool
{
    if(!str_starts_with($action,'iops_'))return false;
    if($action==='iops_prompt_save'){
        $id=adm_iops_save_prompt($_POST);adm_flash('success','Prompt #'.$id.' salvo e versionado.');header('Location: '.adm_url('prompts',['edit'=>$id]));exit;
    }
    if($action==='iops_prompt_toggle'){
        $id=(int)($_POST['id']??0);$active=!empty($_POST['active'])?1:0;
        $p=adm_iops_prompt($id);if(!$p)throw new RuntimeException('Prompt não encontrado.');
        if($active)adm_db()->prepare("UPDATE ai_prompt_templates SET active=0,updated_at=NOW() WHERE task_type=? AND id<>?")->execute([(string)$p['task_type'],$id]);
        adm_db()->prepare('UPDATE ai_prompt_templates SET active=?,updated_by=?,updated_at=NOW() WHERE id=?')->execute([$active,(int)(adm_user()['id']??0)?:null,$id]);
        adm_audit('ai_prompt_toggled','ai_prompt',(string)$id,['active'=>(bool)$active]);adm_flash('success',$active?'Prompt ativado.':'Prompt desativado.');header('Location: '.adm_url('prompts'));exit;
    }
    if($action==='iops_task_create'){
        $id=adm_iops_save_task($_POST);adm_flash('success','Tarefa #'.$id.' criada.');header('Location: '.adm_url('tasks'));exit;
    }
    if($action==='iops_task_status'){
        adm_iops_task_set_status((int)($_POST['id']??0),(string)($_POST['status']??'open'));adm_flash('success','Tarefa atualizada.');header('Location: '.adm_url('tasks'));exit;
    }
    throw new RuntimeException('Ação operacional não reconhecida.');
}

function adm_view_ai_history(): void
{
    $days=max(1,min(90,(int)($_GET['days']??7)));$task=trim((string)($_GET['task']??''));$status=trim((string)($_GET['status']??''));
    $where="created_at>=DATE_SUB(NOW(),INTERVAL $days DAY)";$args=[];
    if($task!==''){$where.=" AND task_type=?";$args[]=$task;}
    if($status!==''){$where.=" AND status=?";$args[]=$status;}
    $rows=adm_table_exists('ai_interactions')?adm_iops_query("SELECT * FROM ai_interactions WHERE $where ORDER BY id DESC LIMIT 120",$args):[];
    $events=adm_iops_query("SELECT status,COUNT(*) n,AVG(latency_ms) avg_ms FROM ai_model_events WHERE created_at>=DATE_SUB(NOW(),INTERVAL $days DAY) GROUP BY status");
    $stats=['calls'=>0,'success'=>0,'errors'=>0,'quota'=>0,'avg'=>0];$weighted=0;
    foreach($events as $e){$n=(int)$e['n'];$stats['calls']+=$n;$weighted+=(int)$e['avg_ms']*$n;if($e['status']==='success')$stats['success']+=$n;elseif($e['status']==='limited')$stats['quota']+=$n;else$stats['errors']+=$n;}
    $stats['avg']=$stats['calls']?round($weighted/$stats['calls']):0;
    $tasks=adm_iops_query("SELECT DISTINCT task_type FROM ai_model_events ORDER BY task_type");
    ?>
    <div class="iops-shell">
      <section class="iops-hero ai"><div><span class="eyebrow">AI OBSERVABILITY</span><h2>Histórico real das chamadas de IA</h2><p>Veja quando a IA foi chamada, qual modelo respondeu, qual tarefa motivou a chamada, latência, fallback, prompt efetivo e resposta registrada.</p></div><a class="btn ghost" href="<?=adm_e(adm_url('gemini'))?>">Central de IA →</a></section>
      <div class="iops-kpis">
        <article><span>Chamadas</span><strong><?=$stats['calls']?></strong><small>últimos <?=$days?> dia(s)</small></article>
        <article class="good"><span>Sucesso</span><strong><?=$stats['success']?></strong><small><?=$stats['calls']?number_format(($stats['success']/$stats['calls'])*100,1,',','.'):0?>%</small></article>
        <article class="<?=$stats['errors']?'warn':''?>"><span>Erros</span><strong><?=$stats['errors']?></strong><small><?=$stats['quota']?> limitação(ões)</small></article>
        <article><span>Latência média</span><strong><?=number_format($stats['avg']/1000,1,',','.')?>s</strong><small>eventos registrados</small></article>
      </div>
      <section class="panel"><form method="get" class="iops-filter"><input type="hidden" name="page" value="ai-history"><label><span>Período</span><select name="days"><?php foreach([1,7,14,30,90] as $d):?><option value="<?=$d?>" <?=$days===$d?'selected':''?>><?=$d?> dia(s)</option><?php endforeach;?></select></label><label><span>Tarefa</span><select name="task"><option value="">Todas</option><?php foreach($tasks as $t):$v=(string)$t['task_type'];?><option value="<?=adm_e($v)?>" <?=$task===$v?'selected':''?>><?=adm_e(adm_iops_task_label($v))?></option><?php endforeach;?></select></label><label><span>Status</span><select name="status"><option value="">Todos</option><option value="success" <?=$status==='success'?'selected':''?>>Sucesso</option><option value="limited" <?=$status==='limited'?'selected':''?>>Limitado</option><option value="error" <?=$status==='error'?'selected':''?>>Erro</option><option value="degraded" <?=$status==='degraded'?'selected':''?>>Degradado</option></select></label><button class="btn ghost">Filtrar</button></form></section>
      <section class="panel"><div class="panel-head"><div><span class="eyebrow">INTERAÇÕES</span><h2>Últimas chamadas registradas</h2></div><span class="soft-tag"><?=count($rows)?> exibida(s)</span></div>
      <?php if(!$rows):?><div class="empty-chart"><strong>Sem interações detalhadas neste período</strong><p>O histórico detalhado começa a ser preenchido após esta versão. Os contadores acima continuam usando os eventos já existentes.</p></div><?php else:?><div class="iops-list"><?php foreach($rows as $x):?><details class="iops-row <?=$x['status']==='success'?'ok':'bad'?>"><summary><span class="pill <?=$x['status']==='success'?'on':'off'?>"><?=adm_e(strtoupper((string)$x['status']))?></span><strong><?=adm_e(adm_iops_task_label((string)$x['task_type']))?></strong><small><?=adm_e((string)$x['model'])?> · <?=number_format(((int)$x['latency_ms'])/1000,1,',','.')?>s · <?=adm_e((string)$x['created_at'])?></small></summary><div class="iops-detail-grid"><div><b>Prompt enviado</b><pre><?=adm_e((string)$x['input_text'])?></pre></div><div><b>Resposta / erro</b><pre><?=adm_e((string)($x['output_text']?:$x['error_message']))?></pre></div></div></details><?php endforeach;?></div><?php endif;?></section>
    </div><?php
}

function adm_view_prompts(): void
{
    $rows=adm_iops_prompt_rows();$editId=(int)($_GET['edit']??0);$edit=$editId?adm_iops_prompt($editId):null;
    $versions=$edit?adm_iops_query("SELECT * FROM ai_prompt_versions WHERE prompt_id=? ORDER BY version_no DESC,id DESC LIMIT 12",[$editId]):[];
    ?>
    <div class="iops-shell">
      <section class="iops-hero prompts"><div><span class="eyebrow">PROMPT GOVERNANCE</span><h2>Prompts com versão, status e uso por tarefa</h2><p>As instruções ativas são anexadas automaticamente às chamadas do mesmo tipo. Alterações ficam versionadas para auditoria e rollback manual.</p></div><span class="iops-hero-badge"><?=count($rows)?> prompt(s)</span></section>
      <div class="iops-grid">
        <section class="panel span-2"><div class="panel-head"><div><span class="eyebrow">CATÁLOGO</span><h2>Prompts gerenciados</h2></div><a class="btn ghost" href="<?=adm_e(adm_url('prompts'))?>">+ Novo</a></div><div class="iops-prompt-list"><?php foreach($rows as $p):?><a class="<?=$editId===(int)$p['id']?'active':''?>" href="<?=adm_e(adm_url('prompts',['edit'=>(int)$p['id']]))?>"><span class="pill <?=!empty($p['active'])?'on':'pending'?>"><?=!empty($p['active'])?'ATIVO':'PAUSADO'?></span><div><strong><?=adm_e((string)$p['title'])?></strong><small><?=adm_e((string)$p['prompt_key'])?> · <?=adm_e(adm_iops_task_label((string)$p['task_type']))?> · v<?=(int)$p['version_no']?></small></div></a><?php endforeach;?></div></section>
        <section class="panel"><div class="panel-head"><div><span class="eyebrow"><?=$edit?'EDITAR':'NOVO'?></span><h2><?=$edit?'Prompt #'.(int)$edit['id']:'Criar prompt'?></h2></div></div><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="iops_prompt_save"><input type="hidden" name="id" value="<?=(int)($edit['id']??0)?>"><label><span>Chave</span><input name="prompt_key" required value="<?=adm_e((string)($edit['prompt_key']??''))?>" placeholder="ex.: social_copy"></label><label><span>Nome</span><input name="title" required value="<?=adm_e((string)($edit['title']??''))?>"></label><label><span>Tipo de tarefa</span><input name="task_type" required value="<?=adm_e((string)($edit['task_type']??'general'))?>"></label><label><span>Instrução gerenciada</span><textarea name="instruction" rows="10" required><?=adm_e((string)($edit['instruction']??''))?></textarea></label><label><span>Notas internas</span><textarea name="notes" rows="3"><?=adm_e((string)($edit['notes']??''))?></textarea></label><label class="toggle-row"><span>Aplicar automaticamente nas chamadas deste tipo</span><input type="checkbox" name="active" value="1" <?=!$edit||!empty($edit['active'])?'checked':''?>></label><button class="btn primary">Salvar e versionar</button></form></section>
      </div>
      <?php if($edit):?><section class="panel"><div class="panel-head"><div><span class="eyebrow">VERSÕES</span><h2>Histórico deste prompt</h2></div></div><?php if(!$versions):?><p class="muted">Ainda não há versão anterior. A primeira alteração ficará registrada aqui.</p><?php else:?><div class="iops-version-list"><?php foreach($versions as $v):?><details><summary><strong>v<?=(int)$v['version_no']?> · <?=adm_e((string)$v['title'])?></strong><small><?=adm_e((string)$v['created_at'])?></small></summary><pre><?=adm_e((string)$v['instruction'])?></pre></details><?php endforeach;?></div><?php endif;?></section><?php endif;?>
    </div><?php
}

function adm_view_tasks(): void
{
    $status=(string)($_GET['status']??'open');if(!in_array($status,['open','done','cancelled','all'],true))$status='open';
    $tasks=adm_iops_task_rows($status);$attention=adm_iops_operational_attention(30);
    $open=(int)adm_iops_scalar("SELECT COUNT(*) FROM admin_tasks WHERE status='open'");
    $over=(int)adm_iops_scalar("SELECT COUNT(*) FROM admin_tasks WHERE status='open' AND due_at IS NOT NULL AND due_at<NOW()");
    $done7=(int)adm_iops_scalar("SELECT COUNT(*) FROM admin_tasks WHERE status='done' AND completed_at>=DATE_SUB(NOW(),INTERVAL 7 DAY)");
    ?>
    <div class="iops-shell">
      <section class="iops-hero tasks"><div><span class="eyebrow">OPERATION DESK</span><h2>Tarefas humanas + exceções automáticas</h2><p>A Fila continua sendo técnica. Aqui ficam as tarefas de negócio e tudo que realmente exige decisão humana.</p></div><a class="btn ghost" href="<?=adm_e(adm_url('jobs'))?>">Abrir fila técnica →</a></section>
      <div class="iops-kpis"><article><span>Abertas</span><strong><?=$open?></strong><small>tarefas manuais</small></article><article class="<?=$over?'warn':''?>"><span>Atrasadas</span><strong><?=$over?></strong><small>prazo vencido</small></article><article class="<?=count($attention)?'warn':'good'?>"><span>Exigem atenção</span><strong><?=count($attention)?></strong><small>retries, falhas e exceções</small></article><article class="good"><span>Concluídas 7d</span><strong><?=$done7?></strong><small>tarefas humanas</small></article></div>
      <div class="iops-grid">
        <section class="panel span-2"><div class="panel-head"><div><span class="eyebrow">ATENÇÃO OPERACIONAL</span><h2>O sistema trouxe isto até você</h2></div><span class="soft-tag"><?=count($attention)?> item(ns)</span></div><?php if(!$attention):?><div class="empty-chart"><strong>Nenhuma exceção crítica</strong><p>Worker e automações não têm retry/falha que precise de intervenção agora.</p></div><?php else:?><div class="iops-attention"><?php foreach($attention as $a):?><a href="<?=adm_e((string)$a['url'])?>"><span class="pill <?=adm_e((string)$a['tone'])?>"><?=adm_e(strtoupper((string)$a['kind']))?></span><div><strong><?=adm_e((string)$a['title'])?></strong><small><?=adm_e(mb_strimwidth((string)$a['detail'],0,180,'…'))?> · <?=adm_e((string)$a['at'])?></small></div><b>→</b></a><?php endforeach;?></div><?php endif;?></section>
        <section class="panel"><div class="panel-head"><div><span class="eyebrow">NOVA TAREFA</span><h2>Adicionar lembrete operacional</h2></div></div><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="iops_task_create"><label><span>Título</span><input name="title" required placeholder="Ex.: revisar Perfil da Empresa"></label><label><span>Descrição</span><textarea name="description" rows="3"></textarea></label><div class="social-form-grid"><label><span>Prioridade</span><select name="priority"><option value="normal">Normal</option><option value="high">Alta</option><option value="urgent">Urgente</option><option value="low">Baixa</option></select></label><label><span>Prazo</span><input type="datetime-local" name="due_at"></label></div><button class="btn primary">Criar tarefa</button></form></section>
      </div>
      <section class="panel"><div class="panel-head"><div><span class="eyebrow">MINHAS TAREFAS</span><h2>Controle operacional</h2></div><div class="iops-tabs"><?php foreach(['open'=>'Abertas','done'=>'Concluídas','all'=>'Todas'] as $k=>$l):?><a class="<?=$status===$k?'active':''?>" href="<?=adm_e(adm_url('tasks',['status'=>$k]))?>"><?=$l?></a><?php endforeach;?></div></div><?php if(!$tasks):?><div class="empty-chart"><strong>Nenhuma tarefa nesta visão</strong></div><?php else:?><div class="iops-task-list"><?php foreach($tasks as $t):$late=$t['status']==='open'&&!empty($t['due_at'])&&strtotime((string)$t['due_at'])<time();?><article class="<?=$late?'late':''?>"><span class="iops-priority <?=adm_e((string)$t['priority'])?>"></span><div><strong><?=adm_e((string)$t['title'])?></strong><p><?=adm_e((string)$t['description'])?></p><small><?=adm_e(strtoupper((string)$t['priority']))?><?=!empty($t['due_at'])?' · prazo '.adm_e((string)$t['due_at']):''?> · criada <?=adm_e((string)$t['created_at'])?></small></div><form method="post"><input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>"><input type="hidden" name="action" value="iops_task_status"><input type="hidden" name="id" value="<?=(int)$t['id']?>"><?php if($t['status']==='open'):?><button class="btn primary" name="status" value="done">Concluir</button><button class="btn ghost" name="status" value="cancelled">Cancelar</button><?php else:?><button class="btn ghost" name="status" value="open">Reabrir</button><?php endif;?></form></article><?php endforeach;?></div><?php endif;?></section>
    </div><?php
}

function adm_view_logs(): void
{
    $source=(string)($_GET['source']??'all');if(!in_array($source,['all','audit','worker','autopilot','ai'],true))$source='all';
    $rows=adm_iops_log_rows($source,140);$tail=adm_iops_file_log_tail(60);
    $workerLast=adm_iops_scalar("SELECT COALESCE(finished_at,started_at) FROM cron_logs ORDER BY id DESC LIMIT 1",[],'—');
    $errors24=(int)adm_iops_scalar("SELECT COUNT(*) FROM ai_model_events WHERE status<>'success' AND created_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)");
    $audit24=(int)adm_iops_scalar("SELECT COUNT(*) FROM audit_logs WHERE created_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)");
    ?>
    <div class="iops-shell">
      <section class="iops-hero logs"><div><span class="eyebrow">SYSTEM OBSERVABILITY</span><h2>Logs úteis, sem precisar abrir arquivo no servidor</h2><p>Auditoria administrativa, Worker, Autopilot, IA e log técnico em uma única tela, ordenados por horário.</p></div><span class="iops-hero-badge">LIVE DB</span></section>
      <div class="iops-kpis"><article><span>Eventos exibidos</span><strong><?=count($rows)?></strong><small>visão atual</small></article><article><span>Auditoria 24h</span><strong><?=$audit24?></strong><small>ações administrativas</small></article><article class="<?=$errors24?'warn':'good'?>"><span>IA não-success 24h</span><strong><?=$errors24?></strong><small>erros/limitações</small></article><article><span>Último Worker</span><strong class="iops-small-value"><?=adm_e((string)$workerLast)?></strong><small>cron central</small></article></div>
      <section class="panel"><div class="panel-head"><div><span class="eyebrow">EVENT STREAM</span><h2>Eventos estruturados</h2></div><div class="iops-tabs"><?php foreach(['all'=>'Tudo','worker'=>'Worker','autopilot'=>'Autopilot','ai'=>'IA','audit'=>'Auditoria'] as $k=>$l):?><a class="<?=$source===$k?'active':''?>" href="<?=adm_e(adm_url('logs',['source'=>$k]))?>"><?=$l?></a><?php endforeach;?></div></div><div class="iops-log-stream"><?php foreach($rows as $x):?><details><summary><span class="iops-source"><?=adm_e((string)$x['source'])?></span><span class="status-dot <?=$x['level']==='success'?'':'warn'?>"></span><strong><?=adm_e((string)$x['title'])?></strong><small><?=adm_e((string)$x['at'])?></small></summary><p><?=adm_e((string)$x['detail'])?></p><?php if(!empty($x['meta'])):?><pre><?=adm_e((string)json_encode($x['meta'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))?></pre><?php endif;?></details><?php endforeach;?></div></section>
      <section class="panel"><div class="panel-head"><div><span class="eyebrow">ADMIN.LOG</span><h2>Últimas linhas do arquivo técnico</h2></div><span class="soft-tag"><?=count($tail)?> linhas</span></div><?php if(!$tail):?><p class="muted">Arquivo sem conteúdo ou indisponível.</p><?php else:?><pre class="iops-file-log"><?=adm_e(implode("\n",$tail))?></pre><?php endif;?></section>
    </div><?php
}
