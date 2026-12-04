<?php
declare(strict_types=1);

/**
 * Resumo de funcionários, não de fotografias.
 *
 * Sem alterações no banco: mantém todas as provas, e os totais financeiros
 * vêm EXCLUSIVAMENTE de pav_report() (diárias aprovadas).
 * Nunca confunde uma fotografia mais recente com um dia adicional.
 */
function pav_people_date_suggestions(array $rows,string $start,string $end): array
{
    $normalized=[];$unknown=0;$seen=[];
    $from=new DateTimeImmutable($start);$to=new DateTimeImmutable($end);
    $calendar=[];
    for($d=$from;$d<=$to;$d=$d->modify('+1 day')){
        $calendar[(int)$d->format('j')][]=$d->format('Y-m-d');
    }
    $rawDays=(array)($rows['days']??[]);
    $previousDate=null;
    foreach($rawDays as $day){
        if(!is_array($day)){$unknown++;continue;}
        $raw=trim((string)($day['date']??''));
        $iso=pav_auto_normalize_date($raw,$start,$end);
        $inferred=false;
        // "28" é inequívoco se ocorre em um único mês do período.
        // Em sequência crescente 28,29,30,31,01,02, o mês vira só
        // depois de 31/10. Sem uma âncora, "01" segue ambíguo.
        if($iso===null && preg_match('/^\d{1,2}$/',$raw)){
            $candidates=$calendar[(int)$raw]??[];
            if(count($candidates)===1){$iso=$candidates[0];$inferred=true;}
            elseif($previousDate!==null){
                $matches=array_values(array_filter($candidates,
                    static function(string $candidate)use($previousDate):bool{
                        $gap=(new DateTimeImmutable($previousDate))->diff(
                            new DateTimeImmutable($candidate));
                        return $gap->invert===0 && (int)$gap->days>=1 &&
                            (int)$gap->days<=7;
                    }));
                if(count($matches)===1){$iso=$matches[0];$inferred=true;}
            }
        }
        if($iso===null||$iso<$start||$iso>$end){$unknown++;continue;}
        if(isset($seen[$iso])){$unknown++;continue;}
        $seen[$iso]=true;
        $previousDate=$iso;
        $type=(string)($day['day_type']??'normal');
        if(!in_array($type,['normal','sunday','holiday','absence'],true))
            $type='normal';
        $meta=pav_day_meta($iso,$type);
        $normalized[$iso]=[
            'date'=>$iso,'type'=>$type,
            'premium'=>$type!=='absence' && $meta['premium'],
            'label'=>$meta['label'],
            'extra_hours'=>$day['extra_hours']??0,
            'inferred'=>$inferred
        ];
    }
    ksort($normalized,SORT_STRING);
    return ['days'=>$normalized,'unknown'=>$unknown];
}

function pav_people_preview(array $imports,array $report,string $start,string $end): array
{
    $groups=[];$linked=[];
    foreach((array)($report['workers']??[]) as $worker){
        $key=pav_dup_name((string)($worker['name']??''));
        if($key==='')continue;
        $linked[$key][]=$worker;
    }
    foreach($imports as $photo){
        if((string)($photo['status']??'')==='reset')continue;
        $data=json_decode((string)($photo['ai_json']??''),true);
        $data=is_array($data)?$data:[];
        $name=trim((string)($data['name']??''));
        $valid=pav_oneclick_valid_name($name);
        $id=(int)($photo['id']??0);
        if($id<=0)continue;
        $key=$valid?pav_dup_name($name):'sem_nome_foto_'.$id;
        if(!isset($groups[$key]))$groups[$key]=[
            'key'=>$key,'name'=>$valid?$name:'Nome não identificado · ficha #'.$id,
            'valid_name'=>$valid,'photos'=>[],'pending'=>0,
            'approved'=>0,'uncertain'=>0,'suggestions'=>[],
            'conflicts'=>[],'latest_id'=>0,'latest_name'=>'',
            'latest_status'=>'','latest_at'=>'','approved_ids'=>[],
            'worker_ids'=>[],'confirmed_dates'=>[],'missing_candidates'=>[],
            'suggested_dates'=>[],'photo_count'=>0,'identity_warning'=>false,
            'updated_after_approval'=>false,'requires_attention'=>false
        ];
        $g=&$groups[$key];
        $status=(string)($photo['status']??'');
        $at=(string)($photo['created_at']??'');
        $g['photos'][]=['id'=>$id,'status'=>$status,'created_at'=>$at,
            'mime_type'=>(string)($photo['mime_type']??'')];
        $g['photo_count']++;
        if(in_array($status,['analyzed','uploaded','processing','error'],true))$g['pending']++;
        if($status==='approved'){$g['approved']++;$g['approved_ids'][]=$id;}
        $daySummary=pav_people_date_suggestions($data,$start,$end);
        $g['uncertain']+=(int)$daySummary['unknown'];
        $g['suggestions'][$id]=$daySummary;
        // Documento arquivado é preservado no histórico, mas não substitui
        // a última fotografia ATIVA do mesmo funcionário.
        $latestDiscarded=($g['latest_status']==='discarded');
        $currentDiscarded=($status==='discarded');
        if($g['latest_id']===0 ||
          ($latestDiscarded&&!$currentDiscarded) ||
          ($latestDiscarded===$currentDiscarded &&
            ($at>$g['latest_at']||($at===$g['latest_at']&&$id>$g['latest_id'])))){
            $g['latest_id']=$id;$g['latest_status']=$status;
            $g['latest_at']=$at;$g['latest_name']=$name;
        }
        foreach(['phone','pix'] as $field){
            $value=$field==='phone'
                ?pav_dup_phone((string)($data[$field]??''))
                :pav_dup_pix((string)($data[$field]??''));
            if($value!=='')$g['contacts'][$field][$value]=true;
        }
        unset($g);
    }
    foreach($groups as $key=>&$g){
        if($g['valid_name']){
            foreach($linked[$key]??[] as $worker){
                $g['worker_ids'][]=(int)$worker['id'];
                foreach((array)($worker['days']??[]) as $day)
                    if(isset($day['date']))$g['confirmed_dates'][(string)$day['date']]=true;
            }
        }
        sort($g['worker_ids'],SORT_NUMERIC);
        // O último documento, inclusive uma correção posterior, prevalece
        // como REFERÊNCIA para conferir. Não substitui diárias já pagas.
        $latest=(array)($g['suggestions'][$g['latest_id']]??[]);
        $g['suggested_dates']=(array)($latest['days']??[]);
        // Anotações/erros da versão ANTIGA não contaminam a ficha reenvia-
        // da e corrigida: o aviso usa somente a versão mais recente.
        $g['uncertain']=(int)($latest['unknown']??0);
        foreach($g['suggested_dates'] as $date=>$info){
            if(!isset($g['confirmed_dates'][$date]))
                $g['missing_candidates'][$date]=$info;
        }
        $g['identity_warning']=count($g['contacts']['phone']??[])>1 ||
            count($g['contacts']['pix']??[])>1 ||
            count($g['worker_ids'])>1;
        unset($g['contacts']);
        $hasEarlierApproved=false;
        foreach($g['photos'] as $p){
            if($p['status']==='approved' && $p['id']!==$g['latest_id'])
                $hasEarlierApproved=true;
        }
        $g['updated_after_approval']=$hasEarlierApproved &&
            $g['latest_status']!=='approved';
        $g['latest_approved']=$g['approved']>0 && $g['latest_status']==='approved';
        $g['requires_attention']=!$g['valid_name']||$g['pending']>0||
            $g['uncertain']>0||$g['identity_warning']||
            (bool)$g['missing_candidates']||$g['updated_after_approval'];
        usort($g['photos'],static fn(array $a,array $b):int=>
            strcmp($b['created_at'],$a['created_at']) ?:($b['id']<=>$a['id']));
    }
    unset($g);
    // Um nome de duas pessoas reais não vira automaticamente uma pessoa.
    $complete=0;$pending=0;$possibleNew=0;$unidentified=0;$duplicateNames=0;
    foreach($groups as $g){
        if($g['requires_attention'])$pending++;else $complete++;
        if($g['missing_candidates'])$possibleNew++;
        if(!$g['valid_name'])$unidentified++;
        if(count($g['worker_ids'])>1)$duplicateNames++;
    }
    $rows=array_values($groups);
    usort($rows,static fn(array $a,array $b):int=>
        ((int)$b['requires_attention']<=>(int)$a['requires_attention'])
        ?:strcmp(pav_dup_name($a['name']),pav_dup_name($b['name'])));
    return ['people'=>$rows,'unique_names'=>count($rows),
        'photo_count'=>array_sum(array_column($rows,'photo_count')),
        'ready_people'=>$complete,'review_people'=>$pending,
        'possibly_missing'=>$possibleNew,'unidentified'=>$unidentified,
        'duplicate_worker_names'=>$duplicateNames];
}

/** Pré-checagem do PDF: nomes e datas pendentes nunca devem gerar PDF "final". */
function pav_people_export_check(array $preview,array $report): array
{
    $reasons=[];
    if((int)$preview['review_people']>0)
        $reasons[]=$preview['review_people'].' funcionário(s) com documentos ou datas para conferir';
    if((int)$preview['duplicate_worker_names']>0)
        $reasons[]=$preview['duplicate_worker_names'].' nome(s) com mais de um cadastro de funcionário';
    if((int)$preview['unidentified']>0)
        $reasons[]=$preview['unidentified'].' foto(s) sem nome confiável';
    if((int)($report['pending_workers']??0)>0)
        $reasons[]=$report['pending_workers'].' cadastro(s) com valores pendentes';
    return ['ready'=>!$reasons,'reasons'=>$reasons,
        'unique_names'=>(int)$preview['unique_names'],
        'count_report_workers'=>count((array)($report['workers']??[]))];
}
