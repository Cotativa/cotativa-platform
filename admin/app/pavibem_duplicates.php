<?php
declare(strict_types=1);

/**
 * Pavibem · verificação conservadora de possíveis duplicidades.
 * Sem IA adicional: compara apenas dados já armazenados e editados pelo administrador.
 * Nunca mescla cadastros nem descarta documentos automaticamente.
 */
function pav_dup_name(string $value): string
{
    $value=mb_strtolower(trim($value),'UTF-8');
    $value=strtr($value,[
      'á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a',
      'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i',
      'ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u',
      'ü'=>'u','ç'=>'c','ñ'=>'n'
    ]);
    $value=preg_replace('/[^a-z0-9]+/u',' ',$value)??'';
    $words=array_values(array_filter(explode(' ',trim($value)),static fn(string $w)=>$w!==''));
    $words=array_values(array_filter($words,static fn(string $w)=>!in_array($w,['de','da','do','das','dos'],true)));
    return implode(' ',$words);
}
function pav_dup_pix(string $value): string
{
    $s=mb_strtolower(trim($value),'UTF-8');
    if($s==='')return '';
    $s=preg_replace('/\s+/u','',$s)??'';
    if(str_contains($s,'@'))return $s;
    $digits=preg_replace('/\D+/','',$s)??'';
    if(strlen($digits)>=10 && strlen($digits)<=14 && preg_match('/^[+().\-\d]+$/',$s))return $digits;
    return $s;
}
function pav_dup_phone(string $value): string
{
    $digits=preg_replace('/\D+/','',$value)??'';
    if(str_starts_with($digits,'55') && strlen($digits)>11)$digits=substr($digits,2);
    return strlen($digits)>=10 && strlen($digits)<=11?$digits:'';
}
function pav_dup_identity(array $left,array $right): ?array
{
    $reasons=[];$confidence=0;
    $pix1=pav_dup_pix((string)($left['pix']??''));
    $pix2=pav_dup_pix((string)($right['pix']??''));
    if($pix1!=='' && strlen($pix1)>=8 && hash_equals($pix1,$pix2)){
        $reasons[]='Mesma chave Pix';$confidence=max($confidence,100);
    }
    $tel1=pav_dup_phone((string)($left['phone']??''));
    $tel2=pav_dup_phone((string)($right['phone']??''));
    if($tel1!==''&&$tel1===$tel2){
        $reasons[]='Mesmo telefone';$confidence=max($confidence,96);
    }
    $name1=pav_dup_name((string)($left['name']??''));
    $name2=pav_dup_name((string)($right['name']??''));
    if($name1!==''&&$name2!==''){
        if($name1===$name2 && strlen($name1)>=8 && str_contains($name1,' ')){
            $reasons[]='Nome igual';$confidence=max($confidence,90);
        }elseif(strlen($name1)>=12 && strlen($name2)>=12){
            $first1=explode(' ',$name1)[0];$first2=explode(' ',$name2)[0];
            similar_text($name1,$name2,$similarity);
            if($first1===$first2 && $similarity>=92){
                $reasons[]='Nome muito semelhante';$confidence=max($confidence,77);
            }
        }
    }
    return $reasons?['score'=>$confidence,'reasons'=>$reasons,'strong'=>$confidence>=90]:null;
}
function pav_dup_valid_dates(array $days): array
{
    $dates=[];
    foreach($days as $d){
        if(!is_array($d))continue;
        $date=trim((string)($d['date']??$d['work_date']??''));
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date))continue;
        $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if($dt && $dt->format('Y-m-d')===$date)$dates[$date]=true;
    }
    return array_keys($dates);
}

/** Contexto único para todo o lote: funciona também com as fichas já analisadas. */
function pav_dup_context(int $projectId,string $month,?array $imports=null,?array $workers=null): array
{
    [$start,$end]=function_exists('pav_period_range')
        ?pav_period_range($projectId,$month) : pav_month($month);
    $imports??=pav_imports($projectId,$month);
    $workers??=pav_workers();
    $days=[];
    foreach(pav_all("SELECT worker_id,work_date FROM pavibem_days
      WHERE project_id=? AND work_date BETWEEN ? AND ?",[$projectId,$start,$end]) as $d){
        $days[(int)$d['worker_id']][(string)$d['work_date']]=true;
    }
    $sheets=[];
    foreach($imports as $r){
        if(!in_array((string)($r['status']??''),['analyzed','approved'],true))continue;
        $ai=json_decode((string)($r['ai_json']??''),true);
        if(!is_array($ai))continue;
        $sheets[]=['id'=>(int)$r['id'],'status'=>(string)$r['status'],
          'data'=>$ai,'dates'=>pav_dup_valid_dates((array)($ai['days']??[]))];
    }
    return ['sheets'=>$sheets,'workers'=>$workers,'worker_days'=>$days,'project_id'=>$projectId,'month'=>$month];
}
function pav_dup_candidates(array $data,int $excludeImportId,array $context,array $dates=[]): array
{
    $dates=$dates?:pav_dup_valid_dates((array)($data['days']??[]));
    $found=[];
    foreach($context['sheets'] as $other){
        if((int)$other['id']===$excludeImportId)continue;
        $match=pav_dup_identity($data,(array)$other['data']);
        if(!$match)continue;
        $overlap=array_values(array_intersect($dates,(array)$other['dates']));
        $found[]=[
            'kind'=>'sheet','id'=>(int)$other['id'],
            'label'=>'Ficha #'.(int)$other['id'].' — '.trim((string)($other['data']['name']??'Sem nome')),
            'status'=>(string)$other['status'],
            'score'=>(int)$match['score'],'strong'=>(bool)$match['strong'],
            'reasons'=>$match['reasons'],'overlapping_dates'=>array_slice($overlap,0,12),
            'overlap_count'=>count($overlap)
        ];
    }
    foreach($context['workers'] as $other){
        $match=pav_dup_identity($data,$other);
        if(!$match)continue;
        $id=(int)$other['id'];
        $already=array_keys((array)($context['worker_days'][$id]??[]));
        $overlap=array_values(array_intersect($dates,$already));
        $found[]=[
            'kind'=>'worker','id'=>$id,
            'label'=>'Funcionário #'.$id.' — '.trim((string)($other['name']??'')),
            'status'=>'cadastrado','score'=>(int)$match['score'],'strong'=>(bool)$match['strong'],
            'reasons'=>$match['reasons'],'overlapping_dates'=>array_slice($overlap,0,12),
            'overlap_count'=>count($overlap)
        ];
    }
    usort($found,static function(array $a,array $b): int{
        return ($b['overlap_count']<=>$a['overlap_count'])
            ?:($b['score']<=>$a['score'])
            ?:strcmp($a['kind'],$b['kind'])
            ?:($a['id']<=>$b['id']);
    });
    return array_slice($found,0,8);
}
function pav_dup_overview(array $context): array
{
    $result=[];$suspect=0;
    foreach($context['sheets'] as $sheet){
        // Apenas fichas ainda analisadas precisam de alerta. As aprovadas
        // permanecem disponíveis como referência de comparação, mas deixam
        // de gerar linhas extras no painel.
        if((string)$sheet['status']!=='analyzed')continue;
        $matches=pav_dup_candidates((array)$sheet['data'],(int)$sheet['id'],$context,(array)$sheet['dates']);
        if($matches)$suspect++;
        $result[(int)$sheet['id']]=$matches;
    }
    return ['count'=>$suspect,'by_import'=>$result];
}



/**
 * Resumo visual por NOME COMPLETO, sem confundir vários documentos com
 * vários funcionários. Não altera cadastros, diárias ou status.
 * Agrupamento é somente para exibição, não para mesclagem automática.
 */
function pav_dup_person_groups(array $imports,array $workers): array
{
    $people=[];$workerByName=[];
    foreach($workers as $worker){
        $key=pav_dup_name((string)($worker['name']??''));
        if(strlen($key)<8 || !str_contains($key,' '))continue;
        $workerByName[$key][(int)($worker['id']??0)]=true;
    }
    foreach($imports as $sheet){
        if(!in_array((string)($sheet['status']??''),
            ['analyzed','approved','discarded'],true))continue;
        $ai=json_decode((string)($sheet['ai_json']??''),true);
        if(!is_array($ai))continue;
        $name=trim((string)($ai['name']??''));
        $key=pav_dup_name($name);
        if(strlen($key)<8 || !str_contains($key,' '))continue;
        if(!isset($people[$key]))$people[$key]=[
            'name'=>$name,'key'=>$key,'sheet_ids'=>[],'pending_ids'=>[],
            'approved'=>0,'discarded'=>0,'phones'=>[],'pix'=>[],
            'worker_ids'=>[],'identity_alerts'=>0,'needs_attention'=>false
        ];
        $item=&$people[$key];
        $id=(int)$sheet['id'];$status=(string)$sheet['status'];
        $item['sheet_ids'][]=$id;
        if($status==='analyzed'){
            $item['pending_ids'][]=$id;
            $error=(string)($sheet['ai_error']??'');
            if(str_starts_with($error,'AUTO_PENDENTE:') &&
                preg_match('/identidade|hom[oô]nim|nome completo|telefone|chave PIX|fun[cç][aã]o/ui',$error))
                $item['identity_alerts']++;
        }elseif($status==='approved')$item['approved']++;
        else $item['discarded']++;
        $phone=pav_dup_phone((string)($ai['phone']??''));
        $pix=pav_dup_pix((string)($ai['pix']??''));
        if($phone!=='')$item['phones'][$phone]=true;
        if($pix!=='')$item['pix'][$pix]=true;
        unset($item);
    }
    $groups=[];$needsAttention=0;$pendingPeople=0;$completedPeople=0;
    foreach($people as $key=>$item){
        $item['worker_ids']=array_values(array_filter(
            array_map('intval',array_keys($workerByName[$key]??[])),
            static fn(int $v):bool=>$v>0));
        // Um nome mencionado em uma única ficha não é, por si só, duplicidade.
        if(count($item['sheet_ids'])<2 && count($item['worker_ids'])<2)continue;
        $item['needs_attention']=count($item['worker_ids'])>1 ||
            count($item['phones'])>1 || count($item['pix'])>1 ||
            $item['identity_alerts']>0;
        // Não chamar mero nome repetido de "conflito".
        if($item['needs_attention'])$needsAttention++;
        if($item['pending_ids'])$pendingPeople++;
        else $completedPeople++;
        $item['sheet_count']=count($item['sheet_ids']);
        $item['pending_count']=count($item['pending_ids']);
        sort($item['sheet_ids'],SORT_NUMERIC);
        sort($item['pending_ids'],SORT_NUMERIC);
        unset($item['phones'],$item['pix']);
        $groups[]=$item;
    }
    usort($groups,static function(array $a,array $b):int{
        return ((int)$b['needs_attention']<=>(int)$a['needs_attention'])
            ?:((int)($b['pending_count']>0)<=>(int)($a['pending_count']>0))
            ?:strcmp($a['key'],$b['key']);
    });
    return ['total'=>count($groups),'pending_people'=>$pendingPeople,
        'completed_people'=>$completedPeople,
        'needs_attention'=>$needsAttention,'groups'=>$groups];
}

/**
 * Uma ficha secundária só oferece descarte rápido quando TODOS os seus dias
 * coincidem com a ficha principal escolhida. Não compara apenas o nome.
 * Casos incertos ficam na conferência manual.
 */
function pav_dup_confirm_same_days(array $keep,array $discard): bool
{
    $nameA=pav_dup_name((string)($keep['name']??''));
    $nameB=pav_dup_name((string)($discard['name']??''));
    if(strlen($nameA)<8||!str_contains($nameA,' ')||$nameA!==$nameB)return false;
    $roleA=pav_dup_name((string)($keep['role_name']??''));
    $roleB=pav_dup_name((string)($discard['role_name']??''));
    if($roleA!==''&&$roleB!==''&&$roleA!==$roleB)return false;
    if(!empty($keep['uncertainties'])||!empty($discard['uncertainties']))return false;
    foreach(['phone','pix'] as $key){
        if($key==='phone'){
            $a=pav_dup_phone((string)($keep[$key]??''));
            $b=pav_dup_phone((string)($discard[$key]??''));
        }else{
            $a=pav_dup_pix((string)($keep[$key]??''));
            $b=pav_dup_pix((string)($discard[$key]??''));
        }
        if($a!==''&&$b!==''&&$a!==$b)return false;
    }
    $keepDays=(array)($keep['days']??[]);
    $discardDays=(array)($discard['days']??[]);
    if(!$discardDays||!$keepDays)return false;
    $map=[];
    foreach($keepDays as $d){
        if(!is_array($d))return false;
        $date=trim((string)($d['date']??''));
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)||isset($map[$date]))return false;
        $map[$date]=$d;
    }
    $seen=[];
    foreach($discardDays as $d){
        if(!is_array($d))return false;
        $date=trim((string)($d['date']??''));
        if(!isset($map[$date])||isset($seen[$date]))return false;
        $seen[$date]=true;$source=$map[$date];
        $aType=(string)($source['day_type']??'normal');
        $bType=(string)($d['day_type']??'normal');
        if(function_exists('pav_dup_day_class')){
            if(pav_dup_day_class($date,$aType)!==pav_dup_day_class($date,$bType))return false;
        }elseif($aType!==$bType)return false;
        foreach(['fraction','extra_hours'] as $field){
            $default=$field==='fraction'?1.0:0.0;
            if(function_exists('pav_dup_number_equal')){
                if(!pav_dup_number_equal($source[$field]??$default,$d[$field]??$default,$default))return false;
            }elseif(abs((float)($source[$field]??$default)-(float)($d[$field]??$default))>0.005)return false;
        }
        if(pav_dup_name((string)($d['note']??''))!=='' &&
           pav_dup_name((string)($d['note']??''))!==pav_dup_name((string)($source['note']??'')))return false;
    }
    return true;
}


/**
 * Reutiliza automaticamente o cadastro pelo NOME COMPLETO (acentos/caixa/partículas
 * normalizados). Nomes parciais ou homônimos ambíguos não são mesclados.
 */
function pav_dup_select_approval_worker(array $input,int $requestedId=0): ?array
{
    $name=pav_dup_name((string)($input['name']??''));
    $validName=strlen($name)>=8 && count(explode(' ',$name))>=2;
    $distinct=!empty($input['confirm_separate_person']);
    if($requestedId>0){
        $worker=pav_worker($requestedId);
        if(!$worker)throw new RuntimeException('Funcionário selecionado não encontrado.');
        $existingName=pav_dup_name((string)($worker['name']??''));
        if($validName && $existingName!=='' && $name!==$existingName)
            throw new RuntimeException('O nome completo informado não corresponde ao funcionário selecionado.');
        pav_dup_assert_contact_compatible($input,$worker);
        return $worker;
    }
    if(!$validName || $distinct)return null;
    $matching=[];
    foreach(pav_workers() as $w)
        if(pav_dup_name((string)($w['name']??''))===$name)
            $matching[]=$w;
    if(count($matching)>1)
        throw new RuntimeException('Existem '.count($matching).' cadastros com o mesmo nome completo. Escolha manualmente o funcionário correto; não será criado outro cadastro.');
    if(!$matching)return null;
    pav_dup_assert_contact_compatible($input,$matching[0]);
    return $matching[0];
}
function pav_dup_assert_contact_compatible(array $input,array $worker): void
{
    $newRole=pav_dup_name((string)($input['role_name']??''));
    $oldRole=pav_dup_name((string)($worker['role_name']??''));
    if($newRole!==''&&$oldRole!==''&&$newRole!==$oldRole)
        throw new RuntimeException('O nome completo coincide, mas a função é diferente. Confira a ficha antes de associar.');
    $newDaily=pav_dup_numeric($input['daily_rate']??null);
    $oldDaily=pav_dup_numeric($worker['daily_rate']??null);
    if($newDaily!==null&&$oldDaily!==null&&abs($newDaily-$oldDaily)>0.005)
        throw new RuntimeException('O nome completo coincide, mas o valor da diária é diferente. Confira antes de associar.');
    $pix1=pav_dup_pix((string)($input['pix']??''));
    $pix2=pav_dup_pix((string)($worker['pix']??''));
    if($pix1!==''&&$pix2!==''&&!hash_equals($pix1,$pix2))
        throw new RuntimeException('A ficha tem o mesmo nome, mas chave PIX diferente. Confira a identidade antes de associar.');
    $phone1=pav_dup_phone((string)($input['phone']??''));
    $phone2=pav_dup_phone((string)($worker['phone']??''));
    if($phone1!==''&&$phone2!==''&&$phone1!==$phone2)
        throw new RuntimeException('A ficha tem o mesmo nome, mas telefone diferente. Confira a identidade antes de associar.');
}
/** Datas iguais só são ignoradas se trabalho, fração e horas coincidirem. */
function pav_dup_day_equal_for_merge(array $incoming,array $existing,string $role): bool
{
    $date=(string)($incoming['work_date']??'');
    $sourceType=(string)($existing['day_type']??'normal');
    $newType=(string)($incoming['day_type']??'normal');
    if(!function_exists('pav_dup_day_class')||
       pav_dup_day_class($date,$sourceType)!==pav_dup_day_class($date,$newType))
        return false;
    $fraction=$newType==='absence'?0.0:pav_dup_numeric($incoming['fraction']??1);
    $hours=$newType==='absence'?0.0:pav_dup_numeric($incoming['extra_hours']??0);
    if($fraction===null||$hours===null)return false;
    if(!pav_dup_number_equal($fraction,$existing['fraction']??null,1.0) ||
       !pav_dup_number_equal($hours,$existing['extra_hours']??null,0.0))
        return false;
    $oldNote=trim((string)($existing['note']??''));
    $newNote=trim((string)($incoming['note']??''));
    if($newNote!=='' && pav_dup_text($newNote)!==pav_dup_text($oldNote))return false;
    if($hours>0){
        if(function_exists('pav_role_defaults') && pav_role_defaults($role)!==null){
            // A tarifa horária deve refletir a regra já aprovada (+20%).
            // Diferença em pagamentos anteriores requer conferência, nunca substituição.
            $expected=pav_extra_rate_for_worker(['role_name'=>$role,
                'daily_rate'=>$existing['worker_daily_rate']??null]);
            if($expected===null ||
               !pav_dup_number_equal($expected,$existing['extra_hour_rate']??null))return false;
        }elseif(!pav_dup_number_equal($incoming['extra_hour_rate']??null,
            $existing['extra_hour_rate']??null))return false;
    }
    return true;
}

/**
 * Aprovação de ficha nunca regrava uma diária existente nem duplica funcionário
 * sem confirmação explícita. Deve ser executada dentro da transação de aprovação.
 */
function pav_dup_guard_approval(int $projectId,int $importId,int $workerId,array $input,array $dates): array
{
    $month=substr((string)pav_import($importId)['reference_month'],0,7);
    $context=pav_dup_context($projectId,$month);
    $profile=['name'=>(string)($input['name']??''),'phone'=>(string)($input['phone']??''),
        'pix'=>(string)($input['pix']??'')];
    $known=pav_dup_candidates($profile,$importId,$context,array_keys($dates));
    if($workerId===0){
        $workerMatches=array_values(array_filter($known,
            static fn(array $r)=>$r['kind']==='worker' && $r['strong']));
        if($workerMatches && empty($input['confirm_separate_person'])){
            $first=$workerMatches[0];
            throw new RuntimeException('Possível funcionário duplicado: '.$first['label'].
                ' ('.implode(', ',$first['reasons']).'). Selecione esse cadastro ou confirme que é outra pessoa.');
        }
    }else{
        $current=pav_worker($workerId);
        if(!$current)throw new RuntimeException('Funcionário associado não foi encontrado.');
        $currentHasIdentity=trim((string)($current['name']??'').(string)($current['pix']??'').(string)($current['phone']??''))!=='';
        $inputHasIdentity=trim((string)($profile['name'].$profile['phone'].$profile['pix']))!=='';
        if($currentHasIdentity&&$inputHasIdentity
            &&!pav_dup_identity($profile,$current)){
            throw new RuntimeException('A ficha não corresponde aos dados do funcionário #'.$workerId.
                '. Não é permitido substituir os dados de outra pessoa. Selecione o cadastro correto ou crie um novo funcionário.');
        }
        // Lock the worker so parallel sheet approvals cannot silently replace days.
        $locked=pav_one("SELECT id FROM pavibem_workers WHERE id=? FOR UPDATE",[$workerId]);
        if(!$locked)throw new RuntimeException('Funcionário não encontrado durante a conferência.');
        if($dates){
            $params=array_merge([$workerId,$projectId],array_keys($dates));
            $sql="SELECT work_date,import_id FROM pavibem_days
              WHERE worker_id=? AND project_id=? AND work_date IN (".
              implode(',',array_fill(0,count($dates),'?')).") FOR UPDATE";
            $collisions=pav_all($sql,$params);
            if($collisions){
                $display=array_slice(array_column($collisions,'work_date'),0,8);
                throw new RuntimeException('Diárias já registradas para o funcionário #'.$workerId.
                    ' nas datas '.implode(', ',$display).
                    '. Confira a ficha anterior e remova as datas repetidas deste rascunho antes de aprovar.');
            }
        }
    }
    return $known;
}

/**
 * Triagem de fichas já analisadas. Somente sinaliza uma repetição segura quando
 * todos os dias conferem com lançamentos vinculados a uma ficha APROVADA.
 * Sem leitura adicional de foto, sem consumo de Gemini e sem exclusão de arquivos.
 */
function pav_dup_numeric(mixed $value): ?float
{
    if($value===null||trim((string)$value)==='')return null;
    if(function_exists('pav_decimal')){
        try{return pav_decimal($value);}catch(Throwable){return null;}
    }
    // Helper isolado também é exercitado pela suíte de regressão de duplicatas.
    $raw=trim((string)$value);
    $normalized=str_replace(',','.',$raw);
    return is_numeric($normalized)?(float)$normalized:null;
}
function pav_dup_day_class(string $date,string $type): ?string
{
    if(!in_array($type,['normal','sunday','holiday','absence'],true))return null;
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    if(!$dt||$dt->format('Y-m-d')!==$date)return null;
    if($type==='absence')return 'absence';
    $meta=function_exists('pav_day_meta')?pav_day_meta($date,$type):null;
    if($meta!==null){
        if(!empty($meta['holiday']))return 'holiday';
        if(!empty($meta['sunday'])||$type==='sunday')return 'sunday';
    }else{
        if($type==='holiday')return 'holiday';
        if($dt->format('w')==='0'||$type==='sunday')return 'sunday';
    }
    return $type==='holiday'?'holiday':'normal';
}
function pav_dup_number_equal(mixed $left,mixed $right,float $default=0.0): bool
{
    $a=pav_dup_numeric($left);$b=pav_dup_numeric($right);
    if($a===null&&trim((string)($left??''))!=='')return false;
    if($b===null&&trim((string)($right??''))!=='')return false;
    return abs(($a??$default)-($b??$default))<0.005;
}
function pav_dup_text(string $value): string
{
    return mb_strtolower(trim(preg_replace('/\s+/u',' ',$value)??$value),'UTF-8');
}

/** Retorna null se houver QUALQUER dúvida sobre a cobertura integral. */
function pav_dup_verified_coverage(array $candidate,array $approvedDays): ?array
{
    $identity=pav_dup_name((string)($candidate['name']??''));
    $role=pav_dup_name((string)($candidate['role_name']??''));
    $rawDays=(array)($candidate['days']??[]);
    if(strlen($identity)<8||!str_contains($identity,' ')||$role===''||!$rawDays||count($rawDays)>70)
        return null;
    if(!empty($candidate['uncertainties']))return null;
    $dates=[];$workerId=0;$sources=[];$covered=0;$reference=null;
    foreach($rawDays as $day){
        if(!is_array($day))return null;
        $date=trim((string)($day['date']??''));
        $type=(string)($day['day_type']??'normal');
        $class=pav_dup_day_class($date,$type);
        if($class===null||isset($dates[$date]))return null;
        $dates[$date]=true;
        $fraction=$class==='absence'?0.0:pav_dup_numeric($day['fraction']??1);
        $hours=$class==='absence'?0.0:pav_dup_numeric($day['extra_hours']??0);
        if($fraction===null||$hours===null||$fraction<0||$fraction>2||$hours<0||$hours>24)
            return null;
        // Observações novas ou diferentes exigem conferência humana.
        $dayNote=pav_dup_text((string)($day['note']??''));
        $matches=[];
        foreach((array)($approvedDays[$date]??[]) as $source){
            if(pav_dup_name((string)($source['name']??''))!==$identity)continue;
            if(pav_dup_name((string)($source['role_name']??''))!==$role)continue;
            $sourcePix=pav_dup_pix((string)($source['pix']??''));
            $candidatePix=pav_dup_pix((string)($candidate['pix']??''));
            if($candidatePix!==''&&$sourcePix!==''&&!hash_equals($candidatePix,$sourcePix))continue;
            $sourcePhone=pav_dup_phone((string)($source['phone']??''));
            $candidatePhone=pav_dup_phone((string)($candidate['phone']??''));
            if($candidatePhone!==''&&$sourcePhone!==''&&$candidatePhone!==$sourcePhone)continue;
            if(pav_dup_day_class($date,(string)($source['day_type']??'normal'))!==$class)continue;
            if(!pav_dup_number_equal($fraction,$source['fraction']??null,0.0))continue;
            if(!pav_dup_number_equal($hours,$source['extra_hours']??null,0.0))continue;
            if($dayNote!==''&&$dayNote!==pav_dup_text((string)($source['note']??'')))continue;
            $candidateRate=pav_dup_numeric($candidate['daily_rate']??null);
            $sourceRate=pav_dup_numeric($source['daily_rate']??null);
            if(trim((string)($candidate['daily_rate']??''))!=='' && $candidateRate===null)continue;
            if($candidateRate!==null && $sourceRate!==null &&
                abs($candidateRate-$sourceRate)>0.005)continue;
            // Nas quatro funções tabeladas, a aprovação já recalcula HE com +20%.
            // Para outras funções, a taxa deve conferir também.
            if($hours>0 && function_exists('pav_role_defaults') &&
                pav_role_defaults((string)($source['role_name']??''))===null &&
                !pav_dup_number_equal($day['extra_hour_rate']??null,$source['extra_hour_rate']??null))
                continue;
            $matches[]=$source;
        }
        // Dois cadastros distintos possíveis para a mesma data = revisão manual.
        $unique=array_unique(array_map(static fn(array $s):int=>(int)$s['worker_id'],$matches));
        if(count($unique)!==1)return null;
        $match=$matches[0];
        if($workerId!==0&&$workerId!==(int)$match['worker_id'])return null;
        $workerId=(int)$match['worker_id'];
        $sourceId=(int)($match['source_import_id']??0);
        if($workerId<=0||$sourceId<=0)return null;
        $sources[$sourceId]=true;$reference=$match;$covered++;
    }
    if($covered!==count($rawDays)||count($sources)!==1||$reference===null)return null;
    $previous=json_decode((string)($reference['source_ai_json']??''),true);
    if(is_array($previous)){
        foreach(['reported_days','reported_total'] as $field){
            $new=pav_dup_numeric($candidate[$field]??null);
            $old=pav_dup_numeric($previous[$field]??null);
            if($new!==null&&$old!==null&&abs($new-$old)>0.005)return null;
        }
        $notes=pav_dup_text((string)($candidate['notes']??''));
        $originalNotes=pav_dup_text((string)($previous['notes']??''));
        if($notes!==''&&$notes!==$originalNotes)return null;
    }
    return ['worker_id'=>$workerId,'source_import_id'=>(int)array_key_first($sources),
        'days'=>$covered,'name'=>(string)($reference['name']??'')];
}

/** Consulta somente dados privados da obra/competência selecionadas. */
function pav_dup_verified_preview(int $projectId,string $month,?array $imports=null): array
{
    [$start,$end]=function_exists('pav_period_range')
        ?pav_period_range($projectId,$month):pav_month($month);
    $imports??=pav_imports($projectId,$month);
    $approved=pav_all("SELECT d.*,w.name,w.phone,w.pix,w.role_name,w.daily_rate,
         i.id AS source_import_id,i.ai_json AS source_ai_json
       FROM pavibem_days d
       JOIN pavibem_imports i ON i.id=d.import_id AND i.project_id=d.project_id AND i.status='approved'
       JOIN pavibem_workers w ON w.id=d.worker_id
       WHERE d.project_id=? AND d.work_date BETWEEN ? AND ?",[$projectId,$start,$end]);
    $byDate=[];
    foreach($approved as $row)$byDate[(string)$row['work_date']][]=$row;
    $safe=[];
    foreach($imports as $import){
        if((string)($import['status']??'')!=='analyzed')continue;
        $candidate=json_decode((string)($import['ai_json']??''),true);
        if(!is_array($candidate))continue;
        $coverage=pav_dup_verified_coverage($candidate,$byDate);
        if($coverage)$safe[(int)$import['id']]=$coverage;
    }
    return $safe;
}

/**
 * Descartar em lote exige POST autenticado/CSRF (feitos pelo handler) e confirmação
 * explícita. O servidor RECALCULA os casos aptos dentro da transação.
 * Não toca fichas aprovadas, lançamentos, funcionários, Pix ou pagamentos.
 */
function pav_dup_discard_verified_batch(int $projectId,string $month,string $confirmation): array
{
    pav_access();pav_require_project($projectId);
    if($confirmation!=='DESCARTAR_REPETIDAS')throw new RuntimeException('Confirmação de descarte inválida.');
    [$start,$end,$month]=function_exists('pav_period_range')
        ?pav_period_range($projectId,$month):pav_month($month);
    if(pav_closing($projectId,$start,$end))
        throw new RuntimeException('Esta competência está fechada. Reabra antes de descartar fichas.');
    $db=adm_db();$db->beginTransaction();
    try{
        [$referenceMonth]=pav_month($month);
        $st=$db->prepare("SELECT * FROM pavibem_imports
            WHERE project_id=? AND reference_month=? AND status='analyzed'
            ORDER BY id FOR UPDATE");
        $st->execute([$projectId,$referenceMonth]);
        $candidates=$st->fetchAll(PDO::FETCH_ASSOC);
        $safe=pav_dup_verified_preview($projectId,$month,$candidates);
        $discarded=[];
        $update=$db->prepare("UPDATE pavibem_imports SET status='discarded',updated_at=NOW()
            WHERE id=? AND project_id=? AND reference_month=? AND status='analyzed'");
        foreach($safe as $id=>$coverage){
            $update->execute([(int)$id,$projectId,$referenceMonth]);
            if($update->rowCount()===1)
                $discarded[]=['id'=>(int)$id,'source_id'=>(int)$coverage['source_import_id']];
        }
        $db->commit();
    }catch(Throwable $error){
        if($db->inTransaction())$db->rollBack();
        throw $error;
    }
    adm_audit('pavibem_verified_duplicates_discarded','pavibem_project',(string)$projectId,
        ['reference_month'=>$referenceMonth,'count'=>count($discarded),'verified_pairs'=>$discarded]);
    return ['discarded'=>count($discarded),'pairs'=>$discarded];
}
