<?php
declare(strict_types=1);

/**
 * Competência do lote de fichas não é necessariamente o período de execução.
 * Mantém o lote de novembro de 2026, com trabalho de outubro a 04/11.
 * O calendário não presume presença em domingos ou feriados.
 */
function pav_period_range(int $projectId,string $month): array
{
    [$defaultStart,$defaultEnd,$normalized]=pav_month($month);
    if($projectId<1)return [$defaultStart,$defaultEnd,$normalized];
    $row=pav_one("SELECT period_start,period_end FROM pavibem_periods
      WHERE project_id=? AND reference_month=?",[$projectId,$defaultStart]);
    if(!$row)return [$defaultStart,$defaultEnd,$normalized];
    return [(string)$row['period_start'],(string)$row['period_end'],$normalized];
}

/** Data de referência da competência, distinta do primeiro dia de trabalho. */
function pav_period_reference_date(int $projectId,string $start,string $end): string
{
    $row=pav_one("SELECT reference_month FROM pavibem_periods
        WHERE project_id=? AND period_start=? AND period_end=?",
        [$projectId,$start,$end]);
    return $row?(string)$row['reference_month']:substr($start,0,7).'-01';
}

function pav_period_save(array $in): void
{
    pav_access();
    $pid=(int)($in['project_id']??0);
    pav_require_project($pid);
    $month=(string)($in['month']??'');
    [$reference]=pav_month($month);
    $start=pav_date($in['period_start']??'');
    $end=pav_date($in['period_end']??'');
    if($start>$end)throw new RuntimeException('O início do período não pode ser posterior ao fim.');
    $duration=(int)(new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days;
    if($duration>62)throw new RuntimeException('O período de trabalho deve ter no máximo 63 dias.');
    // A competência da ficha não é alterada; esta configuração controla quais
    // dias integram o apuramento financeiro.
    $closing=pav_one("SELECT id FROM pavibem_closings
       WHERE project_id=? AND status='closed' AND
       (period_start<=? AND period_end>=?) LIMIT 1",[$pid,$end,$start]);
    if($closing)throw new RuntimeException('Há um período fechado que cruza essas datas. Reabra antes de alterar.');
    $existing=pav_one("SELECT period_start,period_end FROM pavibem_periods WHERE project_id=? AND reference_month=?",
      [$pid,$reference]);
    if($existing){
        $previous=pav_one("SELECT id FROM pavibem_closings WHERE project_id=? AND status='closed'
           AND period_start=? AND period_end=?",[$pid,$existing['period_start'],$existing['period_end']]);
        if($previous)throw new RuntimeException('Este período está fechado. Reabra antes de editar.');
    }
    $overlap=pav_one("SELECT reference_month FROM pavibem_periods
       WHERE project_id=? AND reference_month<>?
         AND period_start<=? AND period_end>=? LIMIT 1",[$pid,$reference,$end,$start]);
    if($overlap)throw new RuntimeException('As datas se sobrepõem a outra competência configurada nesta obra.');
    adm_db()->prepare("INSERT INTO pavibem_periods
       (project_id,reference_month,period_start,period_end,created_at,updated_at)
       VALUES(?,?,?,?,NOW(),NOW())
       ON DUPLICATE KEY UPDATE period_start=VALUES(period_start),
       period_end=VALUES(period_end),updated_at=NOW()")
       ->execute([$pid,$reference,$start,$end]);
    adm_audit('pavibem_period_configured','pavibem_project',(string)$pid,
       ['reference_month'=>$reference,'period_start'=>$start,'period_end'=>$end]);
}

function pav_national_holiday_label(string $date): ?string
{
    if(!preg_match('/^\d{4}-(\d{2})-(\d{2})$/',$date,$m))return null;
    // Feriados nacionais de data fixa. Pontos facultativos NÃO estão incluídos.
    $fixed=[
      '01-01'=>'Confraternização Universal',
      '04-21'=>'Tiradentes',
      '05-01'=>'Dia do Trabalho',
      '09-07'=>'Independência do Brasil',
      '10-12'=>'Nossa Senhora Aparecida',
      '11-02'=>'Finados',
      '11-15'=>'Proclamação da República',
      '11-20'=>'Consciência Negra',
      '12-25'=>'Natal',
    ];
    return $fixed[$m[1].'-'.$m[2]]??null;
}

function pav_day_meta(string $date,string $dayType='normal'): array
{
    $date=trim($date);
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    $valid=$d!==false && $d->format('Y-m-d')===$date;
    if(!$valid)return ['valid'=>false,'sunday'=>false,'holiday'=>false,
        'premium'=>$dayType==='holiday'||$dayType==='sunday',
        'label'=>'Data a conferir'];
    $sunday=$d->format('w')==='0';
    $holiday=pav_national_holiday_label($date);
    $manualHoliday=$dayType==='holiday';
    $premium=$sunday||$holiday!==null||$manualHoliday||$dayType==='sunday';
    $label=$holiday!==null?'Feriado nacional: '.$holiday:
      ($manualHoliday?'Feriado informado manualmente':($sunday?'Domingo':
      ($dayType==='sunday'?'Domingo informado manualmente':'Dia normal')));
    if($dayType==='absence')$label.=' · falta (sem diária)';
    return ['valid'=>true,'sunday'=>$sunday,'holiday'=>$holiday!==null||$manualHoliday,
        'premium'=>$premium,'label'=>$label];
}

function pav_period_special_days(string $start,string $end): array
{
    $list=[];$from=new DateTimeImmutable($start);$to=new DateTimeImmutable($end);
    for($d=$from;$d<=$to;$d=$d->modify('+1 day')){
        $iso=$d->format('Y-m-d');$meta=pav_day_meta($iso);
        if($meta['premium'])$list[]=['date'=>$iso,'label'=>$meta['label']];
    }
    return $list;
}
