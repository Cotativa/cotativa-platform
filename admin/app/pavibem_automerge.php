<?php
declare(strict_types=1);

/**
 * Pavibem · Simulador de consolidação (dry-run).
 * Não escreve dados durante a simulação e não consome API de IA.
 * A execução é opcional e reutiliza pav_approve_import(), que valida
 * novamente identidade, datas e concorrência dentro de transação.
 */

/** Planejamento puro: permite testes automatizados sem acessar banco. */
function pav_auto_consolidation_plan(array $imports,array $workers,array $savedDays,
    string $start,string $end): array
{
    $byName=[];
    foreach($workers as $worker){
        $name=pav_dup_name((string)($worker['name']??''));
        if($name!=='')$byName[$name][]=$worker;
    }
    $byWorker=[];
    foreach($savedDays as $day){
        $wid=(int)($day['worker_id']??0);
        $date=(string)($day['work_date']??'');
        if($wid>0&&$date!=='')$byWorker[$wid][$date]=$day;
    }
    $items=[];
    $totals=['analyzed'=>0,'ready'=>0,'review'=>0,'new_days'=>0,'repeated_days'=>0,'repeated_sheets'=>0];
    foreach($imports as $import){
        if((string)($import['status']??'')!=='analyzed')continue;
        $totals['analyzed']++;
        $id=(int)($import['id']??0);
        $ai=json_decode((string)($import['ai_json']??''),true);
        $name=is_array($ai)?trim((string)($ai['name']??'')):'';
        $item=['id'=>$id,'name'=>$name?:'Não identificado','worker_id'=>0,
            'worker_name'=>'','status'=>'review','new_days'=>0,'repeated_days'=>0,
            'reason'=>'','dates'=>[]];
        $fail=static function(string $reason)use(&$item,&$items,&$totals):void{
            $item['reason']=$reason;
            $items[]=$item;$totals['review']++;
        };
        if(!is_array($ai)){$fail('Leitura da ficha indisponível.');continue;}
        $key=pav_dup_name($name);
        if(strlen($key)<8||count(explode(' ',$key))<2){
            $fail('Nome completo ausente ou incompleto.');continue;
        }
        if(!empty($ai['uncertainties'])){
            $fail('A IA indicou informações incertas.');continue;
        }
        $matches=$byName[$key]??[];
        if(count($matches)!==1){
            $fail(!$matches?'Ainda não existe cadastro principal confirmado para esse nome.':
                'Há mais de um cadastro com o mesmo nome; selecione o correto manualmente.');
            continue;
        }
        $worker=$matches[0];$wid=(int)($worker['id']??0);
        if($wid<=0){$fail('Cadastro de funcionário inválido.');continue;}
        try{
            if(trim((string)($ai['role_name']??''))==='')
                throw new RuntimeException('Função não identificada na ficha.');
            pav_dup_assert_contact_compatible($ai,$worker);
        }catch(Throwable $e){$fail($e->getMessage());continue;}
        $days=(array)($ai['days']??[]);
        if(!$days||count($days)>70){$fail('Ficha sem datas válidas ou com datas demais.');continue;}
        $seen=[];$new=0;$repeated=0;$problem='';
        foreach($days as $day){
            if(!is_array($day)){$problem='Dia extraído com formato inválido.';break;}
            $date=trim((string)($day['date']??''));
            $type=(string)($day['day_type']??'normal');
            if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date) ||
               !in_array($type,['normal','sunday','holiday','absence'],true) ||
               !pav_dup_day_class($date,$type) ||
               $date<$start||$date>$end){
                $problem='Há datas inválidas ou fora do período.';break;
            }
            if(isset($seen[$date])){$problem='A ficha apresenta data repetida internamente.';break;}
            $seen[$date]=true;
            try{
                $fraction=pav_decimal($day['fraction']??1);
                $hours=pav_decimal($day['extra_hours']??0);
                $hourRate=pav_decimal($day['extra_hour_rate']??null);
            }catch(Throwable){
                $problem='Há valores manuscritos ambíguos em uma data.';break;
            }
            if($fraction===null||$hours===null||$fraction<0||$fraction>2||
               $hours<0||$hours>24||($hourRate!==null&&$hourRate<0)){
                $problem='Fração, horas extras ou tarifa inválidas.';break;
            }
            if($type==='absence'){$fraction=0.0;$hours=0.0;}
            elseif($fraction<=0&&$hours>0){
                $problem='Há horas extras sem diária de trabalho confirmada.';break;
            }
            $normalized=['work_date'=>$date,'day_type'=>$type,
                'fraction'=>$fraction,'extra_hours'=>$hours,
                'extra_hour_rate'=>$day['extra_hour_rate']??null,
                'note'=>(string)($day['note']??'')];
            $previous=$byWorker[$wid][$date]??null;
            if($previous!==null){
                if(!pav_dup_day_equal_for_merge($normalized,$previous,
                    (string)($worker['role_name']??''))){
                    $problem='Conflito em '.$date.': horas, diária, tipo ou observação diferente.';break;
                }
                $repeated++;
            }else{$new++;}
            $item['dates'][]=$date;
        }
        if($problem!==''){$fail($problem);continue;}
        $item['worker_id']=$wid;
        $item['worker_name']=(string)($worker['name']??'');
        $item['new_days']=$new;$item['repeated_days']=$repeated;
        $item['status']=$new>0?'ready_new':'ready_repeat';
        $item['reason']=$new>0
            ?$new.' data(s) nova(s); '.$repeated.' já cadastrada(s).'
            :'Todas as datas já foram cadastradas, sem divergências.';
        $items[]=$item;
        $totals['ready']++;
        $totals['new_days']+=$new;$totals['repeated_days']+=$repeated;
        if($new===0)$totals['repeated_sheets']++;
    }
    usort($items,static function(array $a,array $b):int{
        $aa=str_starts_with((string)$a['status'],'ready')?0:1;
        $bb=str_starts_with((string)$b['status'],'ready')?0:1;
        return $aa<=>$bb ?: ($a['id']<=>$b['id']);
    });
    return ['summary'=>$totals,'items'=>$items];
}

/** Busca dados atuais da obra apenas ao acionar "Simular". */
function pav_auto_consolidation_preview(int $projectId,string $month): array
{
    pav_access();pav_require_project($projectId);
    [$start,$end,$period]=pav_period_range($projectId,$month);
    $imports=pav_imports($projectId,$period);
    $workers=pav_workers();
    $days=pav_all("SELECT d.*,w.daily_rate AS worker_daily_rate
        FROM pavibem_days d JOIN pavibem_workers w ON w.id=d.worker_id
        WHERE d.project_id=? AND d.work_date BETWEEN ? AND ?",[$projectId,$start,$end]);
    return pav_auto_consolidation_plan($imports,$workers,$days,$start,$end);
}

/**
 * Consolidação em pequenos lotes após confirmação explícita.
 * Chama a mesma validação da aprovação individual. Uma ficha com conflito
 * não afeta as demais e não substitui lançamentos existentes.
 */
function pav_auto_consolidation_apply(int $projectId,string $month,string $confirmation): array
{
    pav_access();pav_require_project($projectId);
    if($confirmation!=='CONSOLIDAR_SEGUROS')
        throw new RuntimeException('É necessário confirmar a consolidação segura.');
    [$start,$end,$month]=pav_period_range($projectId,$month);
    if(pav_closing($projectId,$start,$end))
        throw new RuntimeException('Período fechado. Reabra para consolidar os lançamentos.');
    $preview=pav_auto_consolidation_preview($projectId,$month);
    $applied=0;$new=0;$repeated=0;$allRepeat=0;$errors=[];
    foreach($preview['items'] as $item){
        if(!str_starts_with((string)$item['status'],'ready'))continue;
        if($applied>=25)break; // mantém o POST compatível com os limites do servidor
        $id=(int)$item['id'];
        try{
            $sheet=pav_import($id);
            if((int)$sheet['project_id']!==$projectId ||
               substr((string)$sheet['reference_month'],0,7)!==$month ||
               (string)$sheet['status']!=='analyzed')
                throw new RuntimeException('Ficha não está mais disponível para consolidação.');
            $ai=json_decode((string)($sheet['ai_json']??''),true);
            if(!is_array($ai))throw new RuntimeException('A ficha perdeu os dados da análise.');
            $input=['worker_id'=>(int)$item['worker_id'],
                'name'=>(string)($ai['name']??''),
                'phone'=>(string)($ai['phone']??''),
                'pix'=>(string)($ai['pix']??''),
                'role_name'=>(string)($ai['role_name']??''),
                'daily_rate'=>$ai['daily_rate']??'',
                'notes'=>(string)($ai['notes']??''),
                'day_date'=>[],'day_type'=>[],'day_fraction'=>[],
                'day_extra_hours'=>[],'day_extra_rate'=>[],'day_note'=>[]];
            foreach((array)($ai['days']??[]) as $day){
                if(!is_array($day))throw new RuntimeException('Data ilegível.');
                $input['day_date'][]=$day['date']??'';
                $input['day_type'][]=$day['day_type']??'normal';
                $input['day_fraction'][]=$day['fraction']??1;
                $input['day_extra_hours'][]=$day['extra_hours']??0;
                $input['day_extra_rate'][]=$day['extra_hour_rate']??'';
                $input['day_note'][]=$day['note']??'';
            }
            // Revalidação transacional e INSERT estrito, compartilhados com a aprovação manual.
            $result=pav_approve_import($id,$input);
            $applied++;$new+=(int)$result['new_days'];
            $repeated+=(int)$result['repeated_days'];
            if($result['status']==='discarded')$allRepeat++;
        }catch(Throwable $e){
            $errors[]='Ficha #'.$id.': '.mb_substr($e->getMessage(),0,180);
        }
    }
    adm_audit('pavibem_auto_consolidation','pavibem_project',(string)$projectId,[
        'month'=>$month,'processed'=>$applied,'new_days'=>$new,
        'repeated_days'=>$repeated,'repeated_sheets'=>$allRepeat,
        'errors'=>array_slice($errors,0,10)]);
    return ['processed'=>$applied,'new_days'=>$new,'repeated_days'=>$repeated,
        'discarded_sheets'=>$allRepeat,'errors'=>$errors];
}


/**
 * Piloto automático por obra. Fica DESLIGADO até o administrador ativar.
 * Quando ligado, cada ficha analisada pela IA é conciliada sem aprovação manual.
 * Diferenças nunca sobrescrevem o lançamento original; são registradas para o resumo.
 */
function pav_auto_enabled(int $projectId): bool
{
    // O modo "um clique por grupo" tem prioridade sobre a antiga
    // consolidação isolada de fichas para não ocorrerem aprovações concorrentes.
    if($projectId>0 && function_exists('pav_recovery_active') &&
       pav_recovery_active($projectId))return false;
    if($projectId>0 && function_exists('pav_oneclick_priority') &&
       pav_oneclick_priority($projectId))return false;
    return $projectId>0 && adm_setting('pavibem_auto_consolidate_'.$projectId,false)===true;
}


/** Normaliza somente datas que sejam verificáveis dentro do período real da obra. */
function pav_auto_normalize_date(mixed $raw,string $start,string $end): ?string
{
    $value=trim((string)$raw);
    if($value==='')return null;
    if(preg_match('/^\d{4}-\d{1,2}-\d{1,2}$/',$value)){
        [$y,$m,$d]=array_map('intval',explode('-',$value));
        $date=sprintf('%04d-%02d-%02d',$y,$m,$d);
        return checkdate($m,$d,$y)?$date:null;
    }
    if(preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})$/',$value,$m)){
        $date=sprintf('%04d-%02d-%02d',(int)$m[3],(int)$m[2],(int)$m[1]);
        return checkdate((int)$m[2],(int)$m[1],(int)$m[3])?$date:null;
    }
    // DD/MM sem ano é aceito APENAS se existir uma única data correspondente
    // dentro do período de trabalho configurado (nunca pressupõe o mês do upload).
    if(preg_match('/^(\d{1,2})[\/.-](\d{1,2})$/',$value,$m)){
        $day=(int)$m[1];$month=(int)$m[2];$matches=[];
        foreach(array_unique([substr($start,0,4),substr($end,0,4)]) as $year){
            if(!checkdate($month,$day,(int)$year))continue;
            $date=sprintf('%04d-%02d-%02d',(int)$year,$month,$day);
            if($date>=$start&&$date<=$end)$matches[]=$date;
        }
        return count($matches)===1?$matches[0]:null;
    }
    return null; // DD isolado nunca é presumido como novembro ou outubro
}

function pav_auto_canonical_role(string $value): ?string
{
    $key=pav_dup_name($value);
    return match($key){
        'ajudante','ajudante geral','ajudante obra','ajudante de obras','ajudante obras',
        'auxiliar pedreiro','auxiliar de pedreiro','servente','servente pedreiro',
        'servente de obras'=>'Ajudante',
        'pedreiro','pedreiro de obras','pedreiro obras','pedreiro obra'=>'Pedreiro',
        'pintor','pintor de obras','pintor obras','pintor obra'=>'Pintor',
        'encarregado','encarregado de obras','encarregado obras','encarregado obra','encarregado geral'=>'Encarregado',
        default=>null
    };
}

function pav_auto_attention_message(array $warnings,string $start,string $end): string
{
    $periodIssues=array_values(array_filter($warnings,
        static fn(string $s):bool=>str_starts_with($s,'Data fora do período:')));
    $invalid=array_values(array_filter($warnings,
        static fn(string $s):bool=>str_starts_with($s,'Data ilegível:')));
    $parts=[];
    if($periodIssues){
        $parts[]=count($periodIssues).' data(s) fora do período configurado ('.
            date('d/m/Y',strtotime($start)).' a '.date('d/m/Y',strtotime($end)).
            '): '.implode('; ',array_slice($periodIssues,0,3)).
            '. Confira "Configurar datas reais da obra".';
    }
    if($invalid){
        $parts[]=count($invalid).' data(s) ilegível(is) ou sem mês/ano confiável: '.
            implode('; ',array_slice($invalid,0,2));
    }
    foreach($warnings as $w){
        if(str_starts_with($w,'Data fora do período:')||
           str_starts_with($w,'Data ilegível:'))continue;
        $parts[]=$w;
        if(count($parts)>=5)break;
    }
    return implode(' | ',$parts);
}

/** Reabre apenas pendências automáticas da obra/competência, sem tocar nas fichas. */
function pav_auto_retry_pending(int $projectId,string $month): int
{
    pav_access();pav_require_project($projectId);
    [$start,$end,$normalized]=pav_period_range($projectId,$month);
    if(pav_closing($projectId,$start,$end))
        throw new RuntimeException('Competência fechada: reabra antes de tentar novamente.');
    $st=adm_db()->prepare("UPDATE pavibem_imports SET ai_error=NULL,updated_at=NOW()
        WHERE project_id=? AND reference_month=? AND status='analyzed'
          AND ai_error LIKE 'AUTO_PENDENTE:%'");
    $st->execute([$projectId,$normalized.'-01']);
    return (int)$st->rowCount();
}

function pav_auto_reconcile_days(array $rawDays,array $known,string $role,string $start,string $end): array
{
    $accepted=[];$repeatedRows=[];$seen=[];$repeated=0;$warnings=[];
    if(!$rawDays){return ['accepted'=>[],'repeated_rows'=>[],'new'=>0,'repeated'=>0,
        'warnings'=>['A IA não identificou datas trabalhadas.']];}
    if(count($rawDays)>70){return ['accepted'=>[],'repeated_rows'=>[],'new'=>0,'repeated'=>0,
        'warnings'=>['A ficha ultrapassa o limite de 70 datas.']];}
    foreach($rawDays as $i=>$raw){
        if(!is_array($raw)){
            $warnings[]='Linha '.($i+1).' sem dados de dia reconhecíveis.';continue;
        }
        $rawDate=trim((string)($raw['date']??''));
        $date=pav_auto_normalize_date($rawDate,$start,$end);
        $type=(string)($raw['day_type']??'normal');
        if($date===null||!pav_dup_day_class($date,$type)){
            $warnings[]='Data ilegível: linha '.($i+1).
                ' ('.mb_substr($rawDate?:'sem data',0,28).').';continue;
        }
        if($date<$start||$date>$end){
            $warnings[]='Data fora do período: '.$date.' (linha '.($i+1).').';continue;
        }
        if(isset($seen[$date])){
            $warnings[]='Data '.$date.' apareceu duas vezes na mesma ficha.';
            unset($accepted[$date],$repeatedRows[$date]);continue;
        }
        $seen[$date]=true;
        try{
            $fraction=pav_decimal($raw['fraction']??1);
            $hours=pav_decimal($raw['extra_hours']??0);
            $rate=pav_decimal($raw['extra_hour_rate']??null);
        }catch(Throwable){
            $warnings[]='Valor numérico ilegível em '.$date.'.';continue;
        }
        if($fraction===null||$hours===null||$fraction<0||$fraction>2||
            $hours<0||$hours>24||($rate!==null&&$rate<0)){
            $warnings[]='Frações ou horas fora dos limites em '.$date.'.';continue;
        }
        if($type==='absence'){$fraction=0.0;$hours=0.0;}
        if($type!=='absence' && $fraction<=0 && $hours>0){
            $warnings[]='Hora extra sem presença confirmada em '.$date.'.';continue;
        }
        $day=['work_date'=>$date,'day_type'=>$type,'fraction'=>$fraction,
            'extra_hours'=>$hours,'extra_hour_rate'=>$raw['extra_hour_rate']??'',
            'note'=>(string)($raw['note']??'')];
        if(isset($known[$date])){
            if(pav_dup_day_equal_for_merge($day,$known[$date],$role)){
                $repeatedRows[$date]=$day;
                $repeated++;
            }else $warnings[]='Diferença em '.$date.' (presença, fração, tipo de dia ou hora extra); registro anterior preservado.';
        }else{
            $accepted[$date]=$day;
        }
    }
    ksort($accepted);ksort($repeatedRows);
    return ['accepted'=>array_values($accepted),'repeated_rows'=>array_values($repeatedRows),
        'new'=>count($accepted),'repeated'=>count($repeatedRows),
        'warnings'=>array_values(array_unique($warnings))];
}

function pav_auto_mark_attention(int $id,string $message): void
{
    $message='AUTO_PENDENTE: '.mb_substr($message,0,570);
    adm_db()->prepare("UPDATE pavibem_imports SET ai_error=?,updated_at=NOW()
        WHERE id=? AND status='analyzed'")->execute([$message,$id]);
}

/**
 * Uma única ficha: não duplica cadastro por nome e usa exclusivamente INSERT
 * para datas novas. Os campos manuscritos são preservados em ai_json.
 */
function pav_auto_reconcile_one(int $id): array
{
    $import=pav_import($id);
    if((string)$import['status']!=='analyzed')return ['status'=>'skipped','id'=>$id];
    $pid=(int)$import['project_id'];$month=substr((string)$import['reference_month'],0,7);
    if(!pav_auto_enabled($pid))return ['status'=>'disabled','id'=>$id];
    [$start,$end]=pav_period_range($pid,$month);
    if(pav_closing($pid,$start,$end)){
        pav_auto_mark_attention($id,'Competência fechada; não foram inseridas diárias.');
        return ['status'=>'attention','id'=>$id,'reason'=>'Período fechado'];
    }
    $ai=json_decode((string)($import['ai_json']??''),true);
    if(!is_array($ai)){
        pav_auto_mark_attention($id,'A IA não retornou dados estruturados.');
        return ['status'=>'attention','id'=>$id,'reason'=>'Sem leitura estruturada'];
    }
    $name=pav_dup_name((string)($ai['name']??''));
    if(strlen($name)<8||count(explode(' ',$name))<2){
        pav_auto_mark_attention($id,'Nome completo insuficiente para identificar o funcionário.');
        return ['status'=>'attention','id'=>$id,'reason'=>'Nome insuficiente'];
    }
    $roleRead=(string)($ai['role_name']??'');
    $role=pav_auto_canonical_role($roleRead);
    // Incerteza sobre a IDENTIDADE do profissional impede a associação.
    // Outras ressalvas da IA permanecem no resumo para checagem pelos totais,
    // enquanto as datas legíveis continuam podendo ser aproveitadas.
    $uncertainties=array_values(array_filter(array_map('strval',
        (array)($ai['uncertainties']??[])),static fn(string $s):bool=>trim($s)!==''));
    foreach($uncertainties as $question){
        if(preg_match('/nome|identidade|func[aã]o|cargo|titular|hom[oô]nimo/ui',$question)){
            pav_auto_mark_attention($id,'Identidade ou função incerta: '.$question);
            return ['status'=>'attention','id'=>$id,'reason'=>'Identidade incerta'];
        }
    }
    // Acordos por função prevalecem sobre uma leitura eventual de valor de diária.
    $profile=['name'=>(string)($ai['name']??''),'phone'=>(string)($ai['phone']??''),
        'pix'=>(string)($ai['pix']??''),'role_name'=>$role??'','daily_rate'=>'',
        'notes'=>(string)($ai['notes']??'')];
    try{
        $existing=pav_dup_select_approval_worker($profile,0);
    }catch(Throwable $e){
        pav_auto_mark_attention($id,$e->getMessage());
        return ['status'=>'attention','id'=>$id,'reason'=>'Identidade ambígua'];
    }
    $wid=(int)($existing['id']??0);
    if($role===null && $existing && pav_role_defaults((string)($existing['role_name']??''))!==null){
        // Função ilegível na foto, mas já conhecida no cadastro único identificado.
        $role=(string)$existing['role_name'];
        $profile['role_name']=$role;
    }
    if($role===null || pav_role_defaults($role)===null){
        pav_auto_mark_attention($id,'Função não identificada com segurança: '.
            mb_substr($roleRead?:'não informada',0,90).
            '. A ficha só será associada quando houver função válida ou cadastro existente.');
        return ['status'=>'attention','id'=>$id,'reason'=>'Função não identificada'];
    }
    $known=[];
    if($wid>0){
        foreach(pav_all("SELECT d.*,w.daily_rate AS worker_daily_rate
            FROM pavibem_days d JOIN pavibem_workers w ON w.id=d.worker_id
            WHERE d.project_id=? AND d.worker_id=? AND d.work_date BETWEEN ? AND ?",
            [$pid,$wid,$start,$end]) as $r)$known[(string)$r['work_date']]=$r;
    }
    $days=pav_auto_reconcile_days((array)($ai['days']??[]),$known,
        (string)($existing['role_name']??$role),$start,$end);
    $warnings=$days['warnings'];
    $warningText=pav_auto_attention_message($warnings,$start,$end);
    if($uncertainties){
        $warnings[]='Observações da IA: '.implode('; ',array_slice($uncertainties,0,3));
    }
    $accepted=$days['accepted'];
    $repeatedRows=$days['repeated_rows'];
    if(!$accepted && !$repeatedRows){
        pav_auto_mark_attention($id,$warningText?:'Nenhuma diária válida identificada.');
        return ['status'=>'attention','id'=>$id,'reason'=>'Sem datas confiáveis'];
    }
    $input=$profile+['worker_id'=>$wid,'day_date'=>[],
        'day_type'=>[],'day_fraction'=>[],'day_extra_hours'=>[],
        'day_extra_rate'=>[],'day_note'=>[]];
    // Envia também datas repetidas verificadas para REVALIDAÇÃO transacional.
    // O importador registra somente novas e nunca atualiza as existentes.
    foreach(array_merge($accepted,$repeatedRows) as $day){
        $input['day_date'][]=$day['work_date'];
        $input['day_type'][]=$day['day_type'];
        $input['day_fraction'][]=$day['fraction'];
        $input['day_extra_hours'][]=$day['extra_hours'];
        $input['day_extra_rate'][]=$day['extra_hour_rate'];
        $input['day_note'][]=$day['note'];
    }
    try{$result=pav_approve_import($id,$input);}
    catch(Throwable $e){
        pav_auto_mark_attention($id,$e->getMessage());
        return ['status'=>'attention','id'=>$id,'reason'=>'Validação: '.$e->getMessage()];
    }
    if($warnings){
        adm_db()->prepare("UPDATE pavibem_imports
            SET ai_error=?,updated_at=NOW() WHERE id=? AND status IN ('approved','discarded')")
            ->execute(['AUTO_ALERTA: '.mb_substr(pav_auto_attention_message($warnings,$start,$end),0,580),$id]);
    }
    $out=['id'=>$id,'status'=>$result['status'],
        'worker_id'=>(int)$result['worker_id'],
        'new_days'=>(int)$result['new_days'],
        'repeated_days'=>(int)$result['repeated_days'],
        'warnings'=>count($warnings)];
    adm_audit('pavibem_automatic_sheet_reconciled','pavibem_import',(string)$id,$out);
    return $out;
}

/** Executa a fila em lotes: cada execução é idempotente, sem Gemini extra. */
function pav_auto_reconcile_batch(?int $projectId=null,?string $month=null,int $limit=6): array
{
    $limit=max(1,min(25,$limit));
    $enabled=[];
    foreach(pav_projects() as $project){
        $pid=(int)$project['id'];
        if(($projectId===null||$projectId===$pid) && pav_auto_enabled($pid))
            $enabled[]=$pid;
    }
    $result=['enabled'=>count($enabled),'processed'=>0,'new_days'=>0,
        'repeated_days'=>0,'attention'=>0,'errors'=>0];
    if(!$enabled)return $result;
    $params=$enabled;
    $filter="project_id IN (".implode(',',array_fill(0,count($enabled),'?')).")";
    if($month!==null){[$ref]=pav_month($month);$filter.=" AND reference_month=?";$params[]=$ref;}
    $sql="SELECT id FROM pavibem_imports WHERE ".$filter."
        AND status='analyzed'
        AND (ai_error IS NULL OR ai_error NOT LIKE 'AUTO_PENDENTE:%')
        ORDER BY id ASC LIMIT ".$limit;
    foreach(pav_all($sql,$params) as $row){
        try{
            $out=pav_auto_reconcile_one((int)$row['id']);
            $result['processed']++;
            $result['new_days']+=(int)($out['new_days']??0);
            $result['repeated_days']+=(int)($out['repeated_days']??0);
            if(($out['status']??'')==='attention')$result['attention']++;
        }catch(Throwable $e){
            $result['errors']++;
            pav_auto_mark_attention((int)$row['id'],$e->getMessage());
            adm_log('PAVIBEM_AUTO_CONSOLIDATION_FAILED',[
                'id'=>(int)$row['id'],'error'=>mb_substr($e->getMessage(),0,250)]);
        }
    }
    return $result;
}


/**
 * Recupera dias legíveis ignorados em uma ficha JÁ APROVADA por período incorreto.
 * Não altera o status nem dias antigos. Usado somente após pedido explícito
 * de reprocessamento ou alteração do período, não em cada ciclo automático.
 */
function pav_auto_recover_approved_one(int $id): array
{
    $sheet=pav_import($id);
    $pid=(int)$sheet['project_id'];$month=substr((string)$sheet['reference_month'],0,7);
    if((string)$sheet['status']!=='approved' ||
       !str_starts_with((string)($sheet['ai_error']??''),'AUTO_ALERTA:') ||
       !pav_auto_enabled($pid))return ['status'=>'skipped','added'=>0];
    [$start,$end]=pav_period_range($pid,$month);
    if(pav_closing($pid,$start,$end))return ['status'=>'closed','added'=>0];
    $ai=json_decode((string)($sheet['ai_json']??''),true);
    if(!is_array($ai))return ['status'=>'unreadable','added'=>0];
    $name=pav_dup_name((string)($ai['name']??''));
    if(strlen($name)<8 || count(explode(' ',$name))<2)
        return ['status'=>'identity','added'=>0];
    foreach((array)($ai['uncertainties']??[]) as $question)
        if(preg_match('/nome|identidade|func[aã]o|cargo|titular|hom[oô]nimo/ui',(string)$question))
            return ['status'=>'identity','added'=>0];
    $linked=pav_all("SELECT DISTINCT worker_id FROM pavibem_days
        WHERE import_id=? AND project_id=?",[$id,$pid]);
    if(count($linked)>1)return ['status'=>'ambiguous','added'=>0];
    $worker=$linked
        ?pav_worker((int)$linked[0]['worker_id'])
        :pav_dup_select_approval_worker([
            'name'=>(string)($ai['name']??''),'phone'=>(string)($ai['phone']??''),
            'pix'=>(string)($ai['pix']??''),
            'role_name'=>pav_auto_canonical_role((string)($ai['role_name']??''))??'',
            'daily_rate'=>''
        ],0);
    if(!$worker||pav_dup_name((string)$worker['name'])!==$name)
        return ['status'=>'ambiguous','added'=>0];
    $profile=['name'=>(string)$ai['name'],'phone'=>(string)($ai['phone']??''),
        'pix'=>(string)($ai['pix']??''),'role_name'=>
            pav_auto_canonical_role((string)($ai['role_name']??''))??'',
        'daily_rate'=>''];
    pav_dup_assert_contact_compatible($profile,$worker);
    $wid=(int)$worker['id'];$role=(string)$worker['role_name'];
    if(pav_role_defaults($role)===null)return ['status'=>'role','added'=>0];
    $db=adm_db();$db->beginTransaction();
    try{
        $lock=$db->prepare("SELECT id FROM pavibem_projects WHERE id=? FOR UPDATE");
        $lock->execute([$pid]);
        if(!$lock->fetchColumn())throw new RuntimeException('Obra não encontrada.');
        $lock=$db->prepare("SELECT status,ai_error FROM pavibem_imports WHERE id=? FOR UPDATE");
        $lock->execute([$id]);$current=$lock->fetch(PDO::FETCH_ASSOC);
        if(!$current||(string)$current['status']!=='approved' ||
            !str_starts_with((string)($current['ai_error']??''),'AUTO_ALERTA:'))
            throw new RuntimeException('Ficha já atualizada em outro processo.');
        $known=[];
        foreach(pav_all("SELECT d.*,w.daily_rate AS worker_daily_rate
            FROM pavibem_days d JOIN pavibem_workers w ON w.id=d.worker_id
            WHERE d.project_id=? AND d.worker_id=? AND d.work_date BETWEEN ? AND ? FOR UPDATE",
            [$pid,$wid,$start,$end]) as $day)$known[(string)$day['work_date']]=$day;
        $merge=pav_auto_reconcile_days((array)($ai['days']??[]),$known,$role,$start,$end);
        $warnings=$merge['warnings'];
        foreach((array)($ai['uncertainties']??[]) as $comment)
            if(trim((string)$comment)!=='')$warnings[]='Observação IA: '.(string)$comment;
        $added=0;
        foreach($merge['accepted'] as $day){
            pav_assert_open($pid,(string)$day['work_date']);
            $day['worker_id']=$wid;$day['project_id']=$pid;
            $day['extra_hour_rate']=''; // aplica tarifa tabelada para a função
            pav_save_day($day,true);
            $st=$db->prepare("UPDATE pavibem_days SET import_id=? WHERE project_id=?
                AND worker_id=? AND work_date=?");
            $st->execute([$id,$pid,$wid,$day['work_date']]);
            $added++;
        }
        $note=$warnings?'AUTO_ALERTA: '.mb_substr(
            pav_auto_attention_message($warnings,$start,$end),0,580):null;
        $st=$db->prepare("UPDATE pavibem_imports SET ai_error=?,updated_at=NOW()
            WHERE id=? AND status='approved'");
        $st->execute([$note,$id]);
        $db->commit();
        adm_audit('pavibem_approved_sheet_recovered','pavibem_import',(string)$id,
            ['worker_id'=>$wid,'added_days'=>$added,'repeated_days'=>$merge['repeated'],
             'warnings'=>count($warnings)]);
        return ['status'=>'ok','added'=>$added,'repeated'=>$merge['repeated'],
            'warnings'=>count($warnings)];
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
}

function pav_auto_recover_approved_batch(int $projectId,string $month,int $limit=25): array
{
    pav_access();pav_require_project($projectId);
    [$start,$end,$month]=pav_period_range($projectId,$month);
    if(pav_closing($projectId,$start,$end))
        throw new RuntimeException('Período fechado: reabra antes de recuperar dias.');
    $limit=max(1,min(40,$limit));
    $rows=pav_all("SELECT id FROM pavibem_imports WHERE project_id=?
        AND reference_month=? AND status='approved'
        AND ai_error LIKE 'AUTO_ALERTA:%' ORDER BY id ASC LIMIT ".$limit,
        [$projectId,$month.'-01']);
    $out=['checked'=>0,'added_days'=>0,'errors'=>0];
    foreach($rows as $row){
        try{
            $a=pav_auto_recover_approved_one((int)$row['id']);
            $out['checked']++;
            $out['added_days']+=(int)($a['added']??0);
        }catch(Throwable $e){
            $out['errors']++;
            adm_log('PAVIBEM_APPROVED_RECOVERY_ERROR',[
                'id'=>(int)$row['id'],'error'=>mb_substr($e->getMessage(),0,220)]);
        }
    }
    return $out;
}
