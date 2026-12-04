<?php
declare(strict_types=1);

/** Fichas originais privadas. Com piloto desligado exigem aprovação; ligado usam conciliação automática auditada. */
function pav_imports(int $projectId,string $month): array {
  return pav_all("SELECT * FROM pavibem_imports WHERE project_id=? AND reference_month=? AND status<>'reset'
    ORDER BY FIELD(status,'analyzed','uploaded','error','approved','discarded'),id DESC",[$projectId,$month.'-01']);
}
/**
 * Reinicia somente as fichas de uma obra e competência. Preserva arquivos
 * originais no armazenamento PRIVADO e cadastros/pagamentos. Os dias vinculados
 * às fichas arquivadas são retirados para permitir uma nova conferência.
 * Não é acionado automaticamente no deploy.
 */
function pav_reset_import_batch(int $projectId,string $month,string $confirmation): array
{
  pav_access();pav_require_project($projectId);
  if($confirmation!=='REINICIAR_FICHAS')throw new RuntimeException('Confirmação de reinício inválida.');
  [$reference]=pav_month($month);
  [$periodStart,$periodEnd]=pav_period_range($projectId,$month);
  if(pav_closing($projectId,$periodStart,$periodEnd))
    throw new RuntimeException('Reabra o fechamento da competência antes de reiniciar as fichas.');
  $db=adm_db();$db->beginTransaction();
  try{
    $stmt=$db->prepare("SELECT id,status FROM pavibem_imports
      WHERE project_id=? AND reference_month=? AND status<>'reset' FOR UPDATE");
    $stmt->execute([$projectId,$reference]);$imports=$stmt->fetchAll(PDO::FETCH_ASSOC);
    if(!$imports){$db->rollBack();return ['sheets'=>0,'days'=>0];}
    foreach($imports as $import){
      if((string)$import['status']==='processing')
        throw new RuntimeException('A análise IA ainda está executando. Aguarde a conclusão antes de reiniciar.');
    }
    $ids=array_map(static fn(array $i):int=>(int)$i['id'],$imports);
    $holders=implode(',',array_fill(0,count($ids),'?'));
    $st=$db->prepare("DELETE FROM pavibem_days WHERE project_id=? AND import_id IN ($holders)");
    $st->execute(array_merge([$projectId],$ids));
    $deletedDays=$st->rowCount();
    $st=$db->prepare("UPDATE pavibem_imports SET status='reset',file_sha256=?,updated_at=NOW() WHERE id=?");
    foreach($ids as $id)$st->execute([hash('sha256','archived-'.$id.'-'.bin2hex(random_bytes(16))),$id]);
    $db->commit();
  }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
  adm_audit('pavibem_import_batch_reset','pavibem_project',(string)$projectId,[
    'reference_month'=>$reference,'archived_sheets'=>count($ids),'removed_linked_days'=>$deletedDays]);
  return ['sheets'=>count($ids),'days'=>$deletedDays];
}
function pav_import(int $id): array {
  $r=pav_one("SELECT * FROM pavibem_imports WHERE id=?",[$id]);
  if(!$r)throw new RuntimeException('Ficha não encontrada.');
  return $r;
}
function pav_import_path(array $r): string {
  $rel=(string)($r['storage_path']??'');
  if(!preg_match('~^storage/pavibem/imports/[0-9]{4}/[0-9]{2}/[a-f0-9]{40}\.(jpg|png|pdf)$~',$rel))
    throw new RuntimeException('Caminho privado inválido.');
  $root=realpath(COTATIVA_ROOT.'/storage/pavibem/imports');
  $file=realpath(COTATIVA_ROOT.'/'.$rel);
  if(!$root||!$file||!str_starts_with($file,$root.DIRECTORY_SEPARATOR))throw new RuntimeException('Arquivo não encontrado.');
  return $file;
}
function pav_upload_files(int $projectId,string $month,array $files): array {
  pav_access();pav_require_project($projectId);
  [$start]=pav_month($month);
  $names=$files['name']??[];if(!is_array($names))$names=[$names];
  if(count($names)>120)throw new RuntimeException('Envie no máximo 120 fichas por seleção.');
  $ok=0;$dup=0;$errors=[];$allow=['image/jpeg'=>'jpg','image/png'=>'png','application/pdf'=>'pdf'];
  $root=COTATIVA_ROOT.'/storage/pavibem';
  $rel='storage/pavibem/imports/'.date('Y').'/'.date('m');$dir=COTATIVA_ROOT.'/'.$rel;
  if(!is_dir($dir)&&!@mkdir($dir,0750,true)&&!is_dir($dir))throw new RuntimeException('Armazenamento indisponível.');
  $protection=$root.'/.htaccess';
  if(!is_file($protection)){
    if(@file_put_contents($protection,"Require all denied\nDeny from all\n")===false)
      throw new RuntimeException('Proteção de privacidade indisponível; upload cancelado.');
  }
  if(!is_readable($protection))throw new RuntimeException('Proteção das fichas não pôde ser validada.');
  $finfo=new finfo(FILEINFO_MIME_TYPE);
  foreach($names as $i=>$name){
    $err=(int)($files['error'][$i]??UPLOAD_ERR_NO_FILE);
    if($err===UPLOAD_ERR_NO_FILE)continue;
    try{
      if($err!==UPLOAD_ERR_OK)throw new RuntimeException('Upload inválido: '.$err);
      $size=(int)($files['size'][$i]??0);
      if($size<=0||$size>12*1024*1024)throw new RuntimeException('Máximo 12 MB por ficha.');
      $tmp=(string)($files['tmp_name'][$i]??'');
      if(!is_uploaded_file($tmp))throw new RuntimeException('Arquivo temporário inválido.');
      $mime=(string)$finfo->file($tmp);
      if(!isset($allow[$mime]))throw new RuntimeException('Use JPG, PNG ou PDF.');
      $hash=hash_file('sha256',$tmp);
      if(pav_one("SELECT id FROM pavibem_imports WHERE project_id=? AND file_sha256=?",[$projectId,$hash])){
        $dup++;continue;
      }
      $path=$rel.'/'.bin2hex(random_bytes(20)).'.'.$allow[$mime];
      if(!move_uploaded_file($tmp,COTATIVA_ROOT.'/'.$path))throw new RuntimeException('Falha ao armazenar.');
      @chmod(COTATIVA_ROOT.'/'.$path,0640);
      adm_db()->prepare("INSERT INTO pavibem_imports(project_id,reference_month,original_name,storage_path,mime_type,file_sha256,status,created_at,updated_at)
        VALUES(?,?,?,?,?,?,'uploaded',NOW(),NOW())")->execute([$projectId,$start,mb_substr((string)$name,0,255),$path,$mime,$hash]);
      $ok++;
    }catch(Throwable $e){$errors[]=mb_substr((string)$name,0,80).': '.$e->getMessage();}
  }
  adm_audit('pavibem_upload','pavibem_project',(string)$projectId,['saved'=>$ok,'duplicates'=>$dup]);
  return ['uploaded'=>$ok,'duplicates'=>$dup,'errors'=>$errors];
}
function pav_ai_decode(string $text): array {
  $text=trim($text);
  $text=preg_replace('/^[\x60]{3}(?:json)?\s*|\s*[\x60]{3}$/u','',$text)??$text;
  $a=json_decode($text,true);
  if(!is_array($a))throw new RuntimeException('A IA não retornou JSON válido. Revise ou tente de novo.');
  $days=[];
  foreach(array_slice((array)($a['days']??[]),0,70) as $d){
    if(!is_array($d))continue;
    $type=(string)($d['day_type']??'normal');
    if(!in_array($type,['normal','sunday','holiday','absence'],true))$type='normal';
    $days[]=['date'=>mb_substr(trim((string)($d['date']??'')),0,30),
      'day_type'=>$type,'fraction'=>$d['fraction']??1,'extra_hours'=>$d['extra_hours']??0,
      'extra_hour_rate'=>$d['extra_hour_rate']??'','note'=>mb_substr((string)($d['note']??''),0,400)];
  }
  return ['name'=>mb_substr((string)($a['name']??''),0,190),
    'phone'=>mb_substr((string)($a['phone']??''),0,80),'pix'=>mb_substr((string)($a['pix']??''),0,190),
    'role_name'=>mb_substr((string)($a['role_name']??''),0,140),
    'daily_rate'=>$a['daily_rate']??null,'reported_total'=>$a['reported_total']??null,
    'reported_days'=>$a['reported_days']??null,'notes'=>mb_substr((string)($a['notes']??''),0,1200),
    'uncertainties'=>array_slice(array_map('strval',(array)($a['uncertainties']??[])),0,15),'days'=>$days];
}
function pav_analyze_import(int $id,bool $claimed=false): array {
  if(!$claimed){
    pav_access();
    $row=pav_import($id);
    if(in_array((string)$row['status'],['approved','discarded','analyzed','processing'],true))
      throw new RuntimeException('Esta ficha já foi analisada, aprovada ou está em processamento.');
    adm_db()->prepare("UPDATE pavibem_imports SET status='uploaded',attempts=0,next_attempt_at=NULL,
      ai_error=NULL,updated_at=NOW() WHERE id=?")->execute([$id]);
    $result=pav_batch_process_next((int)$row['project_id'],substr((string)$row['reference_month'],0,7),$id);
    if(!$result||!empty($result['busy']))throw new RuntimeException('A IA está ocupada; a ficha ficou na fila automática.');
    return $result;
  }

  $r=pav_import($id);
  if((string)$r['status']!=='processing')throw new RuntimeException('Ficha não foi reservada para processamento.');
  try{
    $file=pav_import_path($r);
    if(filesize($file)>12*1024*1024)throw new RuntimeException('Arquivo muito grande.');
    if(!function_exists('curl_init'))throw new RuntimeException('cURL indisponível.');
    $g=adm_integration('gemini');$key=(string)($g['secret']??'');
    if($key==='')throw new RuntimeException('Configure a API Gemini na Central de IA.');
    require_once __DIR__.'/gemini.php';
    $model=adm_gemini_model($g);
    $month=substr((string)$r['reference_month'],0,7);
    [$workStart,$workEnd]=function_exists('pav_period_range')
        ?pav_period_range((int)$r['project_id'],$month):pav_month($month);
    $prompt="Leia com cuidado esta ficha MANUSCRITA de diárias da Pavibem. ".
      "O mês $month é a competência do lote de fotografias, NÃO a data do trabalho. ".
      "Os serviços desta obra ocorreram entre $workStart e $workEnd. ".
      "Não presuma presença, feriados, mês ou ano a partir do dia de envio da foto. ".
      "Datas incertas devem ficar em uncertainties, sem inventar precisão. ".
      "Retorne APENAS um objeto JSON válido: name, phone, pix, role_name, daily_rate, reported_total, reported_days, notes, ".
      "uncertainties (array de textos), days (array de objetos date,day_type,fraction,extra_hours,extra_hour_rate,note). ".
      "Datas em AAAA-MM-DD só quando inequívocas; ambiguidades ficam em uncertainties e conservam grafia original. ".
      "Leia a sequência manuscrita de dias sem copiar a mesma data em todas as linhas. ".
      "Se houver sequência 28, 29, 30, 31, 01 e 02, considere passagem de mês SOMENTE se imagem e período real confirmarem. ".
      "Resumo manuscrito (por exemplo 4 diárias, 1 domingo, 1 feriado e 3 horas extras) ".
      "NÃO é uma lista de presenças nem autoriza distribuir horas em datas inventadas. ".
      "Deixe uma data ilegível com texto original e dúvida, nunca use uma data genérica ou repetida para preencher. ".
      "Tipos: normal, sunday, holiday, absence. Não invente datas, presença, feriados ou valores. ".
      "Nunca calcule o total. Se não aparecer taxa da hora extra, use null. ".
      "Separe vale, adiantamentos e total manuscrito de diária, sem misturar. ".
      "Asterisco ou OK não bastam para provar presença; indique dúvidas. ".
      "Não coloque informações não visíveis na fotografia.";
    $payload=['model'=>$model,'store'=>false,'input'=>[
      ['type'=>'text','text'=>$prompt],
      ['type'=>(string)$r['mime_type']==='application/pdf'?'document':'image',
        'data'=>base64_encode(file_get_contents($file)),'mime_type'=>(string)$r['mime_type']]
    ]];
    if(function_exists('set_time_limit'))@set_time_limit(110);
    $ch=curl_init('https://generativelanguage.googleapis.com/v1beta/interactions');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
      CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-goog-api-key: '.$key],
      CURLOPT_POSTFIELDS=>json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
      CURLOPT_CONNECTTIMEOUT=>12,CURLOPT_TIMEOUT=>85]);
    $raw=curl_exec($ch);$err=curl_error($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($raw===false||$http<200||$http>=300){
      $json=json_decode((string)$raw,true);
      $detail=is_array($json)?(string)($json['error']['message']??''):'';
      throw new RuntimeException('Gemini HTTP '.$http.': '.mb_substr($detail?:($err?:'quota ou indisponibilidade'),0,300));
    }
    $json=json_decode((string)$raw,true);
    $detail=adm_gemini_extract_text(is_array($json)?$json:[]);
    $data=pav_ai_decode($detail);
    adm_db()->prepare("UPDATE pavibem_imports SET status='analyzed',ai_json=?,ai_model=?,
       ai_error=NULL,next_attempt_at=NULL,finished_at=NOW(),updated_at=NOW() WHERE id=?")
       ->execute([json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$model,$id]);
    adm_audit('pavibem_ai_analyzed','pavibem_import',(string)$id,
       ['model'=>$model,'uncertainties'=>count($data['uncertainties'])]);
    $autoResult=null;
    if(function_exists('pav_auto_enabled') &&
       pav_auto_enabled((int)$r['project_id']) &&
       function_exists('pav_auto_reconcile_one')){
        try{$autoResult=pav_auto_reconcile_one($id);}
        catch(Throwable $autoError){
          // A leitura da imagem já foi concluída; jamais marcar como erro Gemini
          // por uma falha posterior do reconciliador.
          if(function_exists('pav_auto_mark_attention'))
              pav_auto_mark_attention($id,$autoError->getMessage());
          adm_log('PAVIBEM_AUTO_CONSOLIDATION_ERROR',[
              'id'=>$id,'error'=>mb_substr($autoError->getMessage(),0,300)]);
        }
    }
    return ['id'=>$id,'status'=>(string)($autoResult['status']??'analyzed'),
        'name'=>$data['name'],'auto'=>$autoResult];
  }catch(Throwable $e){
    $attempts=max(1,(int)($r['attempts']??1));
    $delay=min(60,max(3,(int)(3*pow(2,min($attempts,4)))));
    $msg=mb_substr($e->getMessage(),0,600);
    if(str_contains($msg,'429')||str_contains(strtolower($msg),'quota'))
        $delay=max($delay,20);
    $next=(new DateTimeImmutable())->modify('+'.$delay.' minutes')->format('Y-m-d H:i:s');
    adm_db()->prepare("UPDATE pavibem_imports SET status='error',ai_error=?,
      next_attempt_at=?,finished_at=NOW(),updated_at=NOW() WHERE id=?")
      ->execute([$msg,$next,$id]);
    adm_log('PAVIBEM_AI_IMPORT_FAILED',['id'=>$id,'attempt'=>$attempts,'retry_in_minutes'=>$delay,'error'=>$msg]);
    throw $e;
  }
}
function pav_analyze_next(int $projectId,string $month): ?array {
  pav_access();
  return pav_batch_process_next($projectId,$month);
}
function pav_discard_import(int $id,int $expectedProjectId=0,string $expectedMonth=''): void {
  pav_access();
  $r=pav_import($id);
  $pid=(int)$r['project_id'];
  $month=substr((string)$r['reference_month'],0,7);
  if($expectedProjectId>0&&$pid!==$expectedProjectId)
    throw new RuntimeException('A ficha selecionada pertence a outra obra.');
  if($expectedMonth!==''&&$month!==$expectedMonth)
    throw new RuntimeException('A ficha selecionada pertence a outra competência.');
  if($r['status']==='approved')
    throw new RuntimeException('Ficha #'.$id.' já aprovada: não é possível descartar sem conferir os dias registrados.');
  if(!in_array((string)$r['status'],['analyzed','uploaded','error'],true))
    throw new RuntimeException('A ficha #'.$id.' não pode ser descartada no estado atual: '.(string)$r['status']);
  [$start,$end]=function_exists('pav_period_range')?pav_period_range($pid,$month):pav_month($month);
  if(pav_closing($pid,$start,$end))
    throw new RuntimeException('Competência fechada. Reabra antes de descartar fichas.');
  $st=adm_db()->prepare("UPDATE pavibem_imports SET status='discarded',updated_at=NOW()
    WHERE id=? AND project_id=? AND reference_month=? AND status IN ('analyzed','uploaded','error')");
  $st->execute([$id,$pid,$month.'-01']);
  if($st->rowCount()!==1)
    throw new RuntimeException('Ficha alterada por outro processo. Atualize a página antes de descartar.');
  adm_audit('pavibem_sheet_discarded','pavibem_import',(string)$id,
    ['project_id'=>$pid,'reference_month'=>$month,'file_preserved'=>true]);
}
/**
 * Consolida fichas analisadas por nome completo, preservando um único registro
 * por data/funcionário. Divergências de HE/diárias exigem conferência humana.
 */
function pav_approve_import(int $id,array $input): array {
  pav_access();$r=pav_import($id);
  if($r['status']!=='analyzed')throw new RuntimeException('Analise a ficha antes de aprovar.');
  $pid=(int)$r['project_id'];$month=substr((string)$r['reference_month'],0,7);
  [$start,$end]=function_exists('pav_period_range')
    ?pav_period_range($pid,$month) : pav_month($month);
  $dates=(array)($input['day_date']??[]);
  if(count($dates)>70)throw new RuntimeException('Muitos lançamentos.');
  $days=[];$undated=0;
  foreach($dates as $i=>$raw){
    $raw=trim((string)$raw);
    if($raw===''){$undated++;continue;}
    $date=pav_date($raw);
    if($date<$start||$date>$end)throw new RuntimeException('Data fora da competência: '.$date);
    pav_assert_open($pid,$date);
    if(isset($days[$date]))throw new RuntimeException('Data repetida: '.$date);
    $days[$date]=['work_date'=>$date,'project_id'=>$pid,
      'day_type'=>$input['day_type'][$i]??'normal',
      'fraction'=>$input['day_fraction'][$i]??1,
      'extra_hours'=>$input['day_extra_hours'][$i]??0,
      'extra_hour_rate'=>$input['day_extra_rate'][$i]??'',
      'note'=>$input['day_note'][$i]??''];
  }
  if($undated>0)throw new RuntimeException(
    'Há '.$undated.' linha(s) sem data na ficha. Use a releitura por IA ou remova as linhas que não representam trabalho antes de salvar.');
  if(!$days)throw new RuntimeException(
    'A ficha não possui nenhuma data trabalhada confirmada. Não é possível aprovar nem calcular diárias com campos vazios.');
  $requestedId=(int)($input['worker_id']??0);
  if($requestedId>0&&!pav_worker($requestedId))
    throw new RuntimeException('Funcionário não encontrado.');
  $db=adm_db();$db->beginTransaction();
  try{
    // Serializa aprovações da mesma obra para evitar dois cadastros simultâneos.
    $projectLock=$db->prepare('SELECT id FROM pavibem_projects WHERE id=? FOR UPDATE');
    $projectLock->execute([$pid]);
    if(!$projectLock->fetchColumn())throw new RuntimeException('Obra não encontrada.');
    $st=$db->prepare("SELECT status FROM pavibem_imports WHERE id=? FOR UPDATE");
    $st->execute([$id]);
    if((string)$st->fetchColumn()!=='analyzed')
      throw new RuntimeException('Esta ficha já foi aprovada ou está em outra operação.');
    $selected=function_exists('pav_dup_select_approval_worker')
      ?pav_dup_select_approval_worker($input,$requestedId)
      :($requestedId>0?pav_worker($requestedId):null);
    $workerId=(int)($selected['id']??0);
    if($workerId===0){
      // Nenhum cadastro confiável com o mesmo nome: criar um novo.
      $workerId=pav_save_worker([
        'worker_id'=>0,'project_id'=>$pid,
        'confirm_separate_person'=>$input['confirm_separate_person']??null,
        'name'=>$input['name']??'','phone'=>$input['phone']??'',
        'pix'=>$input['pix']??'','role_name'=>$input['role_name']??'',
        'daily_rate'=>$input['daily_rate']??'','notes'=>$input['notes']??''
      ]);
      $selected=pav_worker($workerId);
    }else{
      // Reaproveita o cadastro e seu valor diário; nunca o sobrescreve com a leitura da IA.
      $db->prepare("INSERT IGNORE INTO pavibem_project_workers(project_id,worker_id,created_at)
        VALUES(?,?,NOW())")->execute([$pid,$workerId]);
    }
    $role=(string)($selected['role_name']??'');
    $known=[];
    if($days){
      $params=array_merge([$workerId,$pid],array_keys($days));
      $query="SELECT d.*,w.daily_rate AS worker_daily_rate
        FROM pavibem_days d JOIN pavibem_workers w ON w.id=d.worker_id
        WHERE d.worker_id=? AND d.project_id=? AND d.work_date IN (".
        implode(',',array_fill(0,count($days),'?')).") FOR UPDATE";
      foreach(pav_all($query,$params) as $existing)
        $known[(string)$existing['work_date']]=$existing;
    }
    $newDays=[];$repeated=0;$conflicts=[];
    foreach($days as $date=>$day){
      if(!isset($known[$date])){$newDays[$date]=$day;continue;}
      if(function_exists('pav_dup_day_equal_for_merge') &&
         pav_dup_day_equal_for_merge($day,$known[$date],$role)){
        $repeated++;continue;
      }
      $conflicts[]=$date;
    }
    if($conflicts)
      throw new RuntimeException('Existem datas já cadastradas para este funcionário com informações diferentes: '.
        implode(', ',array_slice($conflicts,0,10)).
        '. Confira presença, fração, domingo/feriado e horas extras. Nenhuma data foi sobrescrita.');
    $roleHasRate=function_exists('pav_role_defaults')&&pav_role_defaults($role)!==null;
    foreach($newDays as $day){
      // Tabela por função mantém o adicional de HE em 20%, ignorando tarifa manuscrita.
      if($roleHasRate)$day['extra_hour_rate']='';
      $day['worker_id']=$workerId;
      pav_save_day($day,true); // somente INSERT: conflito único causa rollback, nunca UPDATE
      $db->prepare("UPDATE pavibem_days SET import_id=?
        WHERE worker_id=? AND project_id=? AND work_date=?")
        ->execute([$id,$workerId,$pid,$day['work_date']]);
    }
    $status=($days && !$newDays && $repeated===count($days))?'discarded':'approved';
    $query=$status==='approved'
      ?"UPDATE pavibem_imports SET status='approved',approved_by=?,updated_at=NOW() WHERE id=?"
      :"UPDATE pavibem_imports SET status='discarded',updated_at=NOW() WHERE id=?";
    $db->prepare($query)->execute($status==='approved'
      ?[(int)(adm_user()['id']??0),$id]:[$id]);
    $db->commit();
  }catch(Throwable $e){
    if($db->inTransaction())$db->rollBack();
    throw $e;
  }
  $result=['worker_id'=>$workerId,'new_days'=>count($newDays),
    'repeated_days'=>$repeated,'status'=>$status];
  adm_audit('pavibem_sheet_consolidated','pavibem_import',(string)$id,$result);
  return $result;
}
