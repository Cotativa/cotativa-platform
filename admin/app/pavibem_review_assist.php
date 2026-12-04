<?php
declare(strict_types=1);

/**
 * Pavibem: assistente de correção da ficha antes de aprovar.
 * É uma SUGESTÃO somente na interface: não altera ai_json, fotos,
 * status, funcionários, lançamentos ou pagamentos.
 * A gravação real usa a aprovação existente, com sua validação de datas únicas.
 */

function pav_review_rows_from_form(array $draft): array
{
    $rows=(array)($draft['days']??[]);
    if(count($rows)>85)throw new RuntimeException('A ficha ultrapassa o limite de linhas para conferência.');
    $clean=[];
    foreach($rows as $row){
        if(!is_array($row))continue;
        $type=(string)($row['day_type']??'normal');
        if(!in_array($type,['normal','sunday','holiday','absence'],true))$type='normal';
        $clean[]=[
            'date'=>mb_substr(trim((string)($row['date']??'')),0,30),
            'day_type'=>$type,
            'fraction'=>$row['fraction']??1,
            'extra_hours'=>$row['extra_hours']??0,
            'extra_hour_rate'=>$row['extra_hour_rate']??null,
            'note'=>mb_substr(trim((string)($row['note']??'')),0,400)
        ];
    }
    return $clean;
}

/**
 * Normalização pura usada no retorno da IA e como opção quando a API está
 * indisponível. Mesmo dia nunca aparece duas vezes na sugestão.
 * Em conflito NÃO soma diárias nem horas extras: preserva a primeira linha e
 * destaca a outra para o administrador decidir.
 */
function pav_review_unique_days(array $rows,string $start,string $end,bool $keepAmbiguous=true): array
{
    $unique=[];$warnings=[];$removed=0;$invalid=0;$conflicts=0;$outOfRange=0;
    foreach($rows as $i=>$item){
        if(!is_array($item))continue;
        $raw=trim((string)($item['date']??''));
        $date=function_exists('pav_auto_normalize_date')
            ?pav_auto_normalize_date($raw,$start,$end):$raw;
        if($date===null||$date===''){
            // Não descartar uma linha manuscrita ambígua: mantê-la para edição.
            $invalid++;
            $warnings[]='Linha '.($i+1).': data "'.mb_substr($raw,0,30).
                '" não é inequívoca; confira na foto.';
            if(!$keepAmbiguous)continue; // Releitura independente não inventa data nem cria linha vazia.
            $date=$raw;
        }
        $type=(string)($item['day_type']??'normal');
        if(!in_array($type,['normal','sunday','holiday','absence'],true))$type='normal';
        $meta=pav_day_meta($date,$type);
        if($meta['valid'] && $type!=='absence'){
            // 12/10 é feriado uma única vez, nunca duas diárias de 100%.
            if(!empty($meta['holiday']))$type='holiday';
            elseif(!empty($meta['sunday']))$type='sunday';
        }
        if($meta['valid']&&($date<$start||$date>$end)){
            $outOfRange++;
            $warnings[]='Data '.$date.' fora do período real ('.$start.' a '.$end.').';
            if(!$keepAmbiguous)continue; // Não sugerir pagamento fora do período da obra.
        }
        $entry=[
            'date'=>$date,'day_type'=>$type,
            'fraction'=>$item['fraction']??1,
            'extra_hours'=>$item['extra_hours']??0,
            'extra_hour_rate'=>$item['extra_hour_rate']??null,
            'note'=>mb_substr(trim((string)($item['note']??'')),0,400)
        ];
        if($type==='absence'){
            $entry['fraction']=0;
            $entry['extra_hours']=0;
            $entry['extra_hour_rate']=null;
        }
        // Com data ambígua, manter todas as linhas em vez de mesclar no chute.
        $key=$meta['valid']?$date:'__invalid_'.$i;
        if(!isset($unique[$key])){$unique[$key]=$entry;continue;}
        $original=$unique[$key];
        $same=(string)$original['day_type']===(string)$entry['day_type'] &&
            pav_dup_number_equal($original['fraction'],$entry['fraction'],1) &&
            pav_dup_number_equal($original['extra_hours'],$entry['extra_hours'],0);
        // Se R$/hora ou observação diferirem, não perder o detalhe.
        $oldRate=pav_dup_numeric($original['extra_hour_rate']);
        $newRate=pav_dup_numeric($entry['extra_hour_rate']);
        if($oldRate!==null&&$newRate!==null&&abs($oldRate-$newRate)>0.005)$same=false;
        $oldNote=trim((string)$original['note']);
        $newNote=trim((string)$entry['note']);
        if($oldNote!==''&&$newNote!==''&&pav_dup_text($oldNote)!==pav_dup_text($newNote))
            $same=false;
        $removed++;
        if(!$same){
            $conflicts++;
            $warnings[]='A data '.$date.' aparece com informações diferentes ('.
                'linha '.($i+1).'): verifique presença, horas extras e observações. '.
                'Não somamos nem duplicamos a diária.';
        }else{
            $warnings[]='Data '.$date.' repetida na leitura; mantida uma única vez.';
            if($oldNote===''&&$newNote!=='')$unique[$key]['note']=$newNote;
            if($oldRate===null&&$newRate!==null)$unique[$key]['extra_hour_rate']=$newRate;
        }
    }
    return [
        'days'=>array_values($unique),
        'removed_duplicates'=>$removed,
        'conflicting_duplicates'=>$conflicts,
        'invalid_dates'=>$invalid,
        'outside_period'=>$outOfRange,
        'warnings'=>array_values(array_unique($warnings))
    ];
}

function pav_review_gemini_suggest(array $import,array $draft,string $start,string $end): array
{
    $file=pav_import_path($import);
    if(!is_file($file)||filesize($file)>12*1024*1024)
        throw new RuntimeException('A imagem da ficha não está disponível para nova leitura.');
    if(!function_exists('curl_init'))throw new RuntimeException('cURL indisponível.');
    $g=adm_integration('gemini');$key=(string)($g['secret']??'');
    if($key==='')throw new RuntimeException('Gemini não configurado.');
    require_once __DIR__.'/gemini.php';
    $model=adm_gemini_model($g);
    // NÃO mandar as datas antigas no prompt: elas podem estar todas vazias ou
    // incorretas e enviesar a segunda leitura (caso real de várias linhas
    // exibindo apenas o placeholder 2026-10-10).
    $prompt="RELEITURA INDEPENDENTE DE FOTO MANUSCRITA DE FOLHA DE DIÁRIAS PAVIBEM.\n".
      "Ignore totalmente quaisquer extrações anteriores: leia SOMENTE a IMAGEM ORIGINAL.\n".
      "Período real de trabalho: ".$start." a ".$end." (a competência do upload NÃO prova data de trabalho).\n".
      "Primeiro identifique a sequência de dias escritos na folha, seguindo a ordem vertical da fotografia. ".
      "Algumas fichas atravessam o fim de um mês, como 28,29,30,31 e 01,02: reconstrua ".
      "o mês/ano somente quando o período da obra e o contexto da foto tornarem isso inequívoco. ".
      "Caso contrário, NÃO invente mês ou ano: anote a dúvida em uncertainties.\n".
      "Separe datas MARCADAS, faltas, anotações de VALORES e RESUMOS. ".
      "Resumo como '4 diárias, 1 domingo, 1 feriado, 3 horas extras' NÃO significa ".
      "6 linhas automaticamente pagas; é uma conferência de totais manuscritos.\n".
      "Não copie a mesma data em várias linhas. Extraia no máximo uma ocorrência por ".
      "data de trabalho identificável, registrando-a SOMENTE se legível e associável ".
      "a uma presença/ausência. Ausência 'FALTA' gera fraction 0 e extra_hours 0. ".
      "Domingo e feriado são categorias de calendário, não prova de presença. ".
      "Marcação 'OK' pode ser indicação, mas em caso de dúvida explique em uncertainties.\n".
      "Horas extras anotadas como TOTAL (por exemplo 3 horas) NÃO devem ser atribuídas ".
      "a um dia específico sem indicação clara na fotografia; sinalize em uncertainties.\n".
      "Resposta SOMENTE JSON: {\"days\": [{\"date\":\"AAAA-MM-DD\", ".
      "\"day_type\":\"normal|sunday|holiday|absence\", \"fraction\":1, ".
      "\"extra_hours\":0,\"extra_hour_rate\":null,\"note\":\"evidência breve da linha\"}], ".
      "\"uncertainties\":[\"dúvidas ou diferença do resumo manuscrito\"],".
      "\"handwritten_summary\":\"resumo manuscrito, se visível\"}. ".
      "Não crie campos sem evidência; datas parciais não comprováveis ficam apenas em uncertainties.";
    $payload=['model'=>$model,'store'=>false,'input'=>[
        ['type'=>'text','text'=>$prompt],
        ['type'=>((string)$import['mime_type']==='application/pdf'?'document':'image'),
            'data'=>base64_encode(file_get_contents($file)),
            'mime_type'=>(string)$import['mime_type']]
    ]];
    if(function_exists('set_time_limit'))@set_time_limit(115);
    $ch=curl_init('https://generativelanguage.googleapis.com/v1beta/interactions');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-goog-api-key: '.$key],
        CURLOPT_POSTFIELDS=>json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
        CURLOPT_CONNECTTIMEOUT=>12,CURLOPT_TIMEOUT=>95]);
    $raw=curl_exec($ch);$err=curl_error($ch);
    $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($raw===false||$http<200||$http>=300){
        $message='A IA não conseguiu conferir a foto (HTTP '.$http.').';
        if($err)$message.=' '.mb_substr($err,0,110);
        throw new RuntimeException($message);
    }
    $json=json_decode((string)$raw,true);
    $text=adm_gemini_extract_text(is_array($json)?$json:[]);
    $decoded=pav_ai_decode($text);
    return ['days'=>(array)$decoded['days'],
        'uncertainties'=>(array)$decoded['uncertainties'],'model'=>$model];
}

/**
 * Ação AJAX exclusiva de fichas ainda não aprovadas.
 * A saída é apenas a prévia para edição do usuário.
 */
function pav_review_assist(int $id,int $expectedProject,string $month,array $draft,
    ?callable $reader=null): array
{
    pav_access();pav_require_project($expectedProject);
    $import=pav_import($id);
    if((int)$import['project_id']!==$expectedProject ||
       substr((string)$import['reference_month'],0,7)!==$month)
        throw new RuntimeException('A ficha pertence a outra obra ou competência.');
    if((string)$import['status']!=='analyzed')
        throw new RuntimeException('A ficha já foi aprovada ou alterada. Recarregue a página.');
    [$start,$end]=pav_period_range($expectedProject,$month);
    if(pav_closing($expectedProject,$start,$end))
        throw new RuntimeException('Período fechado; reabra antes de editar.');
    $rows=pav_review_rows_from_form($draft);
    if(!$rows)throw new RuntimeException('Esta ficha não possui linhas para comparar.');
    // A validação local já elimina repetições exatas sem custo Gemini.
    $originalPreview=pav_review_unique_days($rows,$start,$end);
    $local=$originalPreview;
    $source='conferencia_local';$extraWarnings=[];
    try{
        $gemini=$reader!==null?$reader($import,$draft,$start,$end)
            :pav_review_gemini_suggest($import,$draft,$start,$end);
        if(!is_array($gemini))throw new RuntimeException('Resposta de IA inválida.');
        if(!empty($gemini['days'])){
            // Sugestão: datas deduzidas DE NOVO pela foto. Linhas sem data segura
            // ficam fora da proposta, nunca preenchidas com um exemplo visual.
            $fromAI=pav_review_unique_days((array)$gemini['days'],$start,$end,false);
            if($fromAI['days']){
                $newDates=[];
                foreach($fromAI['days'] as $day){
                    if(pav_day_meta((string)$day['date'])['valid'])
                        $newDates[(string)$day['date']]=true;
                }
                // O original só serve para explicar divergências, jamais para
                // recolocar automaticamente uma data inventada pela leitura anterior.
                foreach($originalPreview['days'] as $day){
                    $key=(string)$day['date'];
                    if($key!=='' && pav_day_meta($key)['valid'] && !isset($newDates[$key]))
                        $extraWarnings[]='A data '.$key.
                            ' apareceu na leitura anterior, mas não foi confirmada '.
                            'pela releitura da foto; não foi copiada automaticamente.';
                }
                if($fromAI['invalid_dates']>0)
                    $extraWarnings[]=$fromAI['invalid_dates'].
                        ' linha(s) sem data confiável foram deixadas fora da sugestão.';
                if($fromAI['outside_period']>0)
                    $extraWarnings[]=$fromAI['outside_period'].
                        ' linha(s) fora do período de trabalho foram deixadas fora da sugestão.';
                $local=$fromAI;
                $source='gemini';
                $extraWarnings=array_merge($extraWarnings,
                    array_slice(array_map('strval',
                        (array)($gemini['uncertainties']??[])),0,12));
            }else{
                $extraWarnings[]='A IA não conseguiu confirmar nenhuma data na fotografia; '.
                    'os campos anteriores foram preservados. Não salve datas vazias.';
            }
        }else{
            $extraWarnings[]='A IA não conseguiu confirmar nenhum dia trabalhado '.
                'na fotografia; a tabela permanece como estava.';
        }
    }catch(Throwable $e){
        $extraWarnings[]='A nova leitura da imagem não ficou disponível: '.
            mb_substr($e->getMessage(),0,160).'. Sugestão local aplicada; confirme com a foto.';
    }
    // Não pode haver duas linhas com a mesma data na sugestão.
    $result=$local;
    $result['source']=$source;
    $result['removed_duplicates']=max(
        (int)$originalPreview['removed_duplicates'],(int)$local['removed_duplicates']);
    $originalUndated=count(array_filter($rows,static fn(array $day):bool=>
        trim((string)($day['date']??''))===''));
    if($originalUndated>0 && $source==='gemini')
        $extraWarnings[]=$originalUndated.' linha(s) que estavam sem data na tela '.
            'foram substituídas pela releitura independente da foto.';
    $result['conflicting_duplicates']=max(
        (int)$originalPreview['conflicting_duplicates'],
        (int)$local['conflicting_duplicates']);
    $initialWarnings=$source==='gemini'
        ?array_values(array_filter($originalPreview['warnings'],
            static fn(string $s):bool=>!preg_match('/^Linha \\d+: data ""/', $s)))
        :$originalPreview['warnings'];
    $result['warnings']=array_values(array_unique(array_merge(
        $initialWarnings,$local['warnings'],$extraWarnings)));
    $result['original_rows']=count($rows);
    $result['suggested_rows']=count($local['days']);
    $result['changed']=json_encode($rows,JSON_UNESCAPED_UNICODE)!==
        json_encode($local['days'],JSON_UNESCAPED_UNICODE);
    $result['saved']=false;
    adm_audit('pavibem_review_assistance','pavibem_import',(string)$id,[
        'source'=>$source,'original_rows'=>$result['original_rows'],
        'suggested_rows'=>$result['suggested_rows'],
        'removed_duplicates'=>$result['removed_duplicates'],
        'conflicting_duplicates'=>$result['conflicting_duplicates'],
        'warning_count'=>count($result['warnings']),
        'saved'=>false
    ]);
    return $result;
}
