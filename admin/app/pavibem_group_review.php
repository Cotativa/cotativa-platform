<?php
declare(strict_types=1);

/**
 * Reanálise conjunta de fotografias do MESMO nome completo.
 * A prévia NÃO grava dados. O salvamento é uma transação confirmada pelo admin:
 * datas existentes nunca são atualizadas, imagens originais nunca são removidas.
 */
function pav_group_sources(int $projectId,string $month,string $nameKey,array $ids=[],
    bool $allowSingle=false): array
{
    pav_access();pav_require_project($projectId);
    $key=pav_dup_name($nameKey);
    if(strlen($key)<8||!str_contains($key,' '))throw new RuntimeException('Informe o nome completo do funcionário.');
    [$start,$end,$month]=pav_period_range($projectId,$month);
    $source=[];
    foreach(pav_imports($projectId,$month) as $row){
        if(!in_array((string)$row['status'],['analyzed','approved','discarded'],true))continue;
        $ai=json_decode((string)($row['ai_json']??''),true);
        if(!is_array($ai)||pav_dup_name((string)($ai['name']??''))!==$key)continue;
        $row['data']=$ai;$source[(int)$row['id']]=$row;
    }
    if(count($source)<($allowSingle?1:2))
        throw new RuntimeException('Fotografias insuficientes para este funcionário.');
    if($ids){
        $selected=array_values(array_unique(array_map('intval',$ids)));
        if(count($selected)<($allowSingle?1:2)||count($selected)>6)
            throw new RuntimeException('Selecione de 2 a 6 fotografias por reanálise.');
        foreach($selected as $id)
            if($id<1||!isset($source[$id]))
                throw new RuntimeException('Uma das fotografias não pertence a este funcionário/obra.');
        $source=array_intersect_key($source,array_fill_keys($selected,true));
    }
    // Mesma ordem em prévia e salvamento, mesmo quando o usuário envia IDs.
    uasort($source,static function(array $a,array $b):int{
        $rank=['analyzed'=>0,'approved'=>1,'discarded'=>2];
        return ($rank[$a['status']]<=>$rank[$b['status']])
            ?:((int)$a['id']<=>(int)$b['id']);
    });
    if(!$ids)$source=array_slice($source,0,6,true);
    $pix=[];$phones=[];$roles=[];
    foreach($source as $row){
        $data=$row['data'];
        $p=pav_dup_pix((string)($data['pix']??''));
        $t=pav_dup_phone((string)($data['phone']??''));
        if($p!=='')$pix[$p]=true;
        if($t!=='')$phones[$t]=true;
        $role=pav_auto_canonical_role((string)($data['role_name']??''));
        if($role!==null)$roles[$role]=true;
    }
    if(count($pix)>1||count($phones)>1||count($roles)>1)
        throw new RuntimeException('As fotografias têm PIX, telefone ou função divergentes. Não é seguro agrupar somente pelo nome; confira a identidade.');
    return ['name'=>(string)reset($source)['data']['name'],'key'=>$key,
        'sources'=>array_values($source),'period_start'=>$start,'period_end'=>$end,
        'month'=>$month,'total_candidates'=>count($ids)?count($ids):count($source)];
}

/** Combina leituras INDEPENDENTES, confrontando linha por linha e nunca somando iguais. */
function pav_group_merge_readings(array $readings,string $nameKey,string $start,string $end): array
{
    $key=pav_dup_name($nameKey);$days=[];$warnings=[];$duplicates=0;$conflicts=0;$readIds=[];
    foreach($readings as $sheet){
        if(!is_array($sheet))throw new RuntimeException('Resposta da IA inválida.');
        $id=(int)($sheet['import_id']??0);if($id<1||isset($readIds[$id]))
            throw new RuntimeException('A IA repetiu ou omitiu o identificador de uma fotografia.');
        $readIds[$id]=true;
        $name=pav_dup_name((string)($sheet['name']??''));
        if($name!==$key)
            throw new RuntimeException('A IA leu outro nome na ficha #'.$id.'. Refaça a conferência da identidade antes de juntar os dias.');
        $reading=pav_review_unique_days((array)($sheet['days']??[]),$start,$end,false);
        $duplicates+=(int)$reading['removed_duplicates'];
        foreach($reading['warnings'] as $warning)$warnings[]='Ficha #'.$id.': '.$warning;
        foreach(array_slice((array)($sheet['uncertainties']??[]),0,10) as $warning)
            $warnings[]='Ficha #'.$id.': '.mb_substr((string)$warning,0,200);
        if(!$reading['days'])$warnings[]='Ficha #'.$id.': nenhuma data inequívoca identificada na fotografia.';
        foreach($reading['days'] as $day){
            $date=(string)$day['date'];
            if(!pav_day_meta($date)['valid'])continue;
            if(!isset($days[$date])){
                $day['sources']=[$id];$day['conflict']=false;$day['variants']=[];
                $days[$date]=$day;continue;
            }
            $previous=&$days[$date];
            $previous['sources'][]=$id;
            $same=(string)$previous['day_type']===(string)$day['day_type'] &&
                pav_dup_number_equal($previous['fraction']??1,$day['fraction']??1,1) &&
                pav_dup_number_equal($previous['extra_hours']??0,$day['extra_hours']??0,0);
            if(!$same){
                $conflicts++;$previous['conflict']=true;
                $previous['variants'][]=['source'=>$id,'day_type'=>$day['day_type'],
                    'fraction'=>$day['fraction'],'extra_hours'=>$day['extra_hours']];
                $warnings[]='Data '.$date.' divergente entre fotografias #'.
                    implode(', #',$previous['sources']).
                    '. Confira presença, falta e horas extras: nenhuma soma foi feita.';
            }else{
                $duplicates++;
                if(trim((string)($previous['note']??''))===''&&trim((string)($day['note']??''))!=='')
                    $previous['note']=$day['note'];
            }
            unset($previous);
        }
    }
    ksort($days,SORT_STRING);
    return ['days'=>array_values($days),'warnings'=>array_values(array_unique($warnings)),
        'duplicates'=>$duplicates,'conflicts'=>$conflicts,'images_read'=>array_keys($readIds)];
}

/**
 * Alguns modelos devolvem JSON cercado por Markdown ou texto introdutório.
 * Aceita somente objeto JSON contendo "sheets"; a validação de IDs, nomes e
 * dias ainda será feita pelo servidor antes de qualquer lançamento.
 */
function pav_group_decode_response(string $text): array
{
    $raw=trim($text);
    if($raw==='')throw new RuntimeException('A IA retornou resposta vazia para as fotografias.');
    $raw=preg_replace('/^[\x60]{3}(?:json)?\s*|\s*[\x60]{3}$/u','',$raw)??$raw;
    $variants=[$raw];
    $begin=strpos($raw,'{');$end=strrpos($raw,'}');
    if($begin!==false && $end!==false && $end>$begin)
        $variants[]=substr($raw,$begin,$end-$begin+1);
    foreach(array_unique($variants) as $candidate){
        $parsed=json_decode(trim($candidate),true);
        if(is_array($parsed)&&isset($parsed['sheets'])&&is_array($parsed['sheets']))
            return $parsed;
        if(is_array($parsed)){
            foreach(['result','data','output'] as $wrapper){
                if(isset($parsed[$wrapper]['sheets'])&&is_array($parsed[$wrapper]['sheets']))
                    return $parsed[$wrapper];
            }
        }
    }
    throw new RuntimeException('A IA não retornou a lista de fotografias em JSON estruturado; nenhuma diária foi salva.');
}

function pav_group_gemini_read(array $sources,string $name,string $start,string $end): array
{
    if(!function_exists('curl_init'))throw new RuntimeException('cURL não está disponível.');
    $g=adm_integration('gemini');$apiKey=(string)($g['secret']??'');
    if($apiKey==='')throw new RuntimeException('Configure a API Gemini na Central de IA.');
    require_once __DIR__.'/gemini.php';
    $model=adm_gemini_model($g);
    $input=[['type'=>'text','text'=>
        "Você está analisando um GRUPO de fotografias da MESMA pessoa: ".$name.".\n".
        "Leia as imagens INDEPENDENTEMENTE. Cada imagem vem rotulada FICHA #ID. ".
        "O período REAL de trabalho é ".$start." a ".$end.". A competência de upload não é data trabalhada.\n".
        "Retorne APENAS JSON: {\"sheets\":[{\"import_id\":123,\"name\":\"NOME COMPLETO LIDO\", ".
        "\"days\":[{\"date\":\"AAAA-MM-DD\",\"day_type\":\"normal|sunday|holiday|absence\", ".
        "\"fraction\":1,\"extra_hours\":0,\"extra_hour_rate\":null,\"note\":\"prova manuscrita\"}],".
        "\"uncertainties\":[\"dúvidas desta foto\"]}],\"uncertainties\":[\"dúvidas gerais\"]}.\n".
        "Inclua EXATAMENTE uma entrada em sheets para CADA ficha recebida, incluindo seu ID. ".
        "Nunca invente datas, presenças, meses, diárias ou horas extras. Uma sequência 28,29,30,31,01,02 ".
        "pode atravessar outubro e novembro SOMENTE com evidência do contexto/período. ".
        "Um OK ou marca isolada pode ser ambíguo; indique em uncertainties. ".
        "Resumo 4 diárias, 1 domingo, 1 feriado, 3 horas extras não equivale a 6 datas ".
        "e não autoriza distribuir horas extras sem indicação do dia específico. ".
        "FALTA: absence, fraction 0 e horas 0. ".
        "Domingos e feriados só recebem adicional se houve trabalho. ".
        "Se duas fotografias divergem na mesma data, preserve as duas informações em sheets diferentes; ".
        "NÃO some, não arbitre nem apague a divergência. ".
        "Se algum nome parecer diferente, transcreva-o sem forçar correspondência."
    ]];
    $size=0;
    foreach($sources as $row){
        $path=pav_import_path($row);$bytes=(int)filesize($path);
        if($bytes<=0||$bytes>12*1024*1024)
            throw new RuntimeException('Uma das imagens está fora do limite permitido.');
        $size+=$bytes;
        if($size>22*1024*1024)
            throw new RuntimeException('O grupo ultrapassa 22 MB. Divida a reanálise em grupos menores de imagens.');
        $mime=(string)$row['mime_type'];
        if(!in_array($mime,['image/jpeg','image/png','application/pdf'],true))
            throw new RuntimeException('Formato de imagem incompatível.');
        $input[]=['type'=>'text','text'=>'FICHA #'.(int)$row['id']];
        $input[]=['type'=>$mime==='application/pdf'?'document':'image',
            'data'=>base64_encode(file_get_contents($path)),'mime_type'=>$mime];
    }
    $payload=['model'=>$model,'store'=>false,'input'=>$input];
    if(function_exists('set_time_limit'))@set_time_limit(120);
    $ch=curl_init('https://generativelanguage.googleapis.com/v1beta/interactions');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-goog-api-key: '.$apiKey],
        CURLOPT_POSTFIELDS=>json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
        CURLOPT_CONNECTTIMEOUT=>12,CURLOPT_TIMEOUT=>95]);
    $raw=curl_exec($ch);$error=curl_error($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($raw===false||$http<200||$http>=300)
        throw new RuntimeException('A IA não conseguiu reanalisar o grupo (HTTP '.$http.'). '.
            mb_substr($error,0,130));
    $response=json_decode((string)$raw,true);
    $text=trim(adm_gemini_extract_text(is_array($response)?$response:[]));
    return pav_group_decode_response($text);
}

function pav_group_preview(int $projectId,string $month,string $nameKey,
    ?callable $reader=null,array $selectedIds=[],bool $allowSingle=false): array
{
    $group=pav_group_sources($projectId,$month,$nameKey,$selectedIds,$allowSingle);
    [$start,$end]=[$group['period_start'],$group['period_end']];
    if(pav_closing($projectId,$start,$end))
        throw new RuntimeException('O período está fechado. Reabra antes de conferir dados.');
    $sources=$group['sources'];
    $raw=$reader!==null?$reader($sources,$group['name'],$start,$end)
        :pav_group_gemini_read($sources,$group['name'],$start,$end);
    if(!is_array($raw)||!isset($raw['sheets'])||!is_array($raw['sheets']))
        throw new RuntimeException('Releitura do grupo inválida.');
    $expected=array_map(static fn(array $row):int=>(int)$row['id'],$sources);
    $read=array_map(static fn(array $row):int=>(int)($row['import_id']??0),$raw['sheets']);
    sort($expected,SORT_NUMERIC);sort($read,SORT_NUMERIC);
    if($expected!==$read)
        throw new RuntimeException('A IA não identificou corretamente TODAS as fotografias do grupo. Nenhuma alteração foi feita.');
    $merged=pav_group_merge_readings($raw['sheets'],$group['key'],$start,$end);
    $merged['warnings']=array_slice(array_merge($merged['warnings'],
        array_map('strval',(array)($raw['uncertainties']??[]))),0,60);
    $merged['name']=$group['name'];
    $merged['name_key']=$group['key'];
    $merged['source_ids']=$expected;
    $merged['images']=array_map(static fn(array $row):array=>[
        'id'=>(int)$row['id'],'mime'=>(string)$row['mime_type'],
        'status'=>(string)$row['status']
    ],$sources);
    $merged['saved']=false;
    adm_audit('pavibem_group_ai_preview','pavibem_project',(string)$projectId,[
        'images'=>count($sources),'days'=>count($merged['days']),
        'duplicates'=>$merged['duplicates'],'conflicts'=>$merged['conflicts']]);
    return $merged;
}

/** Salva uma ÚNICA tabela conferida; não atualiza nem duplica diárias existentes. */
function pav_group_save(int $projectId,string $month,array $post): array
{
    pav_access();pav_require_project($projectId);
    $automatic=(string)($post['group_confirm']??'')==='AUTOMATICO_SEGURO'
        && defined('COTATIVA_PAVIBEM_WORKER_AUTH')
        && COTATIVA_PAVIBEM_WORKER_AUTH===true;
    if(!$automatic && (string)($post['group_confirm']??'')!=='CONFERI')
        throw new RuntimeException('Confirme a conferência do grupo antes de salvar.');
    if((int)($post['group_warnings_count']??0)>0 && empty($post['confirm_conflicts']))
        throw new RuntimeException('Leia e confirme as observações das fotografias antes de salvar.');
    $ids=(array)($post['source_ids']??[]);
    $group=pav_group_sources($projectId,$month,(string)($post['group_key']??''),$ids,true);
    [$start,$end,$month]=[$group['period_start'],$group['period_end'],$group['month']];
    if(pav_closing($projectId,$start,$end))
        throw new RuntimeException('Período fechado: reabra antes de salvar.');
    $dates=(array)($post['day_date']??[]);
    if(!$dates||count($dates)>70)throw new RuntimeException('A proposta precisa conter entre 1 e 70 datas.');
    $entries=[];
    foreach($dates as $i=>$raw){
        $date=pav_date(trim((string)$raw));
        if($date<$start||$date>$end)throw new RuntimeException('Data fora do período real: '.$date);
        if(isset($entries[$date]))throw new RuntimeException('Data repetida no grupo: '.$date);
        $type=(string)($post['day_type'][$i]??'normal');
        if(!in_array($type,['normal','sunday','holiday','absence'],true))
            throw new RuntimeException('Tipo de dia inválido em '.$date);
        $meta=pav_day_meta($date,$type);
        if($type!=='absence'){
            if($meta['holiday'])$type='holiday';
            elseif($meta['sunday'])$type='sunday';
        }
        $fraction=pav_decimal($post['day_fraction'][$i]??1);
        $hours=pav_decimal($post['day_extra_hours'][$i]??0);
        if($fraction===null||$hours===null||$fraction<0||$fraction>2||$hours<0||$hours>24)
            throw new RuntimeException('Presença ou horas inválidas em '.$date);
        if($type==='absence'){$fraction=0;$hours=0;}
        $entries[$date]=['project_id'=>$projectId,'work_date'=>$date,'day_type'=>$type,
            'fraction'=>$fraction,'extra_hours'=>$hours,'extra_hour_rate'=>'',
            'note'=>mb_substr((string)($post['day_note'][$i]??''),0,400)];
    }
    $photos=$group['sources'];$db=adm_db();$db->beginTransaction();
    try{
        $lock=$db->prepare("SELECT id FROM pavibem_projects WHERE id=? FOR UPDATE");
        $lock->execute([$projectId]);
        if(!$lock->fetchColumn())throw new RuntimeException('Obra não encontrada.');
        if($automatic && function_exists('pav_recovery_active') &&
           pav_recovery_active($projectId))
            throw new RuntimeException('Recuperação dos dois envios ativa: aprovação automática bloqueada.');
        $sourceIds=array_map(static fn(array $r):int=>(int)$r['id'],$photos);
        $current=[];
        $sql="SELECT id,status FROM pavibem_imports WHERE id IN (".
            implode(',',array_fill(0,count($sourceIds),'?')).") FOR UPDATE";
        foreach(pav_all($sql,$sourceIds) as $row)$current[(int)$row['id']]=$row['status'];
        foreach($photos as $row){
            $id=(int)$row['id'];
            if(($current[$id]??'')!==$row['status'])
                throw new RuntimeException('O status da ficha #'.$id.' mudou. Reanalise o grupo.');
        }
        $example=$photos[0]['data'];$role='';
        foreach($photos as $row){
            $candidate=pav_auto_canonical_role((string)($row['data']['role_name']??''));
            if($candidate!==null){$role=$candidate;break;}
        }
        $identity=['name'=>$group['name'],'role_name'=>$role,'phone'=>'','pix'=>'','daily_rate'=>''];
        foreach(['phone','pix'] as $field)
            foreach($photos as $row)if(trim((string)($row['data'][$field]??''))!==''){
                $identity[$field]=(string)$row['data'][$field];break;
            }
        $worker=pav_dup_select_approval_worker($identity,0);
        if($worker){
            $workerId=(int)$worker['id'];$role=(string)$worker['role_name'];
            $db->prepare("INSERT IGNORE INTO pavibem_project_workers(project_id,worker_id,created_at)
                VALUES(?,?,NOW())")->execute([$projectId,$workerId]);
        }else{
            if(pav_role_defaults($role)===null)
                throw new RuntimeException('A função do funcionário ainda não foi identificada. Confira antes de salvar.');
            $workerId=pav_save_worker($identity+['project_id'=>$projectId]);
            $worker=pav_worker($workerId);
        }
        $known=[];
        foreach(pav_all("SELECT d.*,w.daily_rate AS worker_daily_rate
            FROM pavibem_days d JOIN pavibem_workers w ON w.id=d.worker_id
            WHERE d.worker_id=? AND d.project_id=? AND d.work_date BETWEEN ? AND ? FOR UPDATE",
            [$workerId,$projectId,$start,$end]) as $day)$known[(string)$day['work_date']]=$day;
        $new=0;$repeated=0;$conflicts=[];
        foreach($entries as $date=>$day){
            if(isset($known[$date])){
                // A observação nova da IA não altera nem substitui a nota antiga;
                // só presença, fração, categoria e horas podem definir repetição.
                $compareDay=$day;$compareDay['note']='';
                if(pav_dup_day_equal_for_merge($compareDay,$known[$date],$role)){$repeated++;continue;}
                $conflicts[]=$date;continue;
            }
            pav_assert_open($projectId,$date);
        }
        if($conflicts)
            throw new RuntimeException('As datas '.implode(', ',array_slice($conflicts,0,10)).
                ' já possuem lançamentos DIFERENTES. Nenhum dia foi modificado. Ajuste a proposta antes de salvar.');
        $primary=(int)($photos[0]['id']??0);
        foreach($entries as $date=>$day){
            if(isset($known[$date]))continue;
            $day['worker_id']=$workerId;
            pav_save_day($day,true);
            $db->prepare("UPDATE pavibem_days SET import_id=? WHERE worker_id=? AND project_id=? AND work_date=?")
                ->execute([$primary,$workerId,$projectId,$date]);
            $new++;
        }
        $pending=array_values(array_filter($photos,static fn(array $row):bool=>$row['status']==='analyzed'));
        foreach($pending as $i=>$row){
            $id=(int)$row['id'];
            $status=($new>0 && $i===0)?'approved':'discarded';
            $sql=$status==='approved'
                ?"UPDATE pavibem_imports SET status='approved',approved_by=?,updated_at=NOW() WHERE id=? AND status='analyzed'"
                :"UPDATE pavibem_imports SET status='discarded',updated_at=NOW() WHERE id=? AND status='analyzed'";
            $args=$status==='approved'?[(int)(adm_user()['id']??0),$id]:[$id];
            $stmt=$db->prepare($sql);$stmt->execute($args);
            if($stmt->rowCount()!==1)throw new RuntimeException('Ficha alterada durante o salvamento.');
        }
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    $summary=['worker_id'=>$workerId,'new_days'=>$new,'repeated_days'=>$repeated,
        'processed_images'=>count($photos),'completed_pending'=>count($pending)];
    adm_audit($automatic?'pavibem_oneclick_auto_group_saved':'pavibem_group_images_consolidated',
        'pavibem_project',(string)$projectId,$summary);
    return $summary;
}
