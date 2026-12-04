<?php

declare(strict_types=1);

/**
 * Cotativa Interest Intelligence.
 * Anonymous, aggregate analytics based on the HRClima interest funnel.
 * NEVER stores IP, cookies, visitor IDs, fingerprint, email, phone, form fields
 * or full referrer/advertising click IDs. A click is not a confirmed lead.
 */
function cot_interest_period(mixed $period): int
{
    $value=(int)$period;
    return in_array($value,[7,30,90],true)?$value:30;
}

function cot_interest_clean(mixed $value,int $max=120): string
{
    if(!is_scalar($value))return '';
    $v=trim(strip_tags((string)$value));
    $v=preg_replace('/[\x00-\x1f\x7f]+/u',' ',$v)??'';
    // No contact fields or personal information should ever reach interest events.
    $v=preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu','[endereco omitido]',$v)??'';
    $v=preg_replace('/(?:\+?\d[\d\s().-]{9,}\d)/u','[numero omitido]',$v)??'';
    return mb_substr($v,0,$max,'UTF-8');
}

function cot_interest_path(mixed $input): string
{
    if(!is_string($input)||$input===''||strlen($input)>400)return '';
    $v=trim($input);
    // Only local paths without URL parameters; do not collect customer query data.
    if($v[0]!=='/'||str_starts_with($v,'//')||str_contains($v,'?')
       ||str_contains($v,'#')||preg_match('/[<>"\\\\]/u',$v))return '';
    $v=preg_replace('#/{2,}#','/',$v)??'';
    if(str_contains($v,'@')||preg_match('/\\d{9,}/',$v))return '';
    if(preg_match('#^/(?:admin|api|storage|webhooks|config|pagamento|recibo)(?:/|$)#i',$v))return '';
    return mb_substr($v,0,240,'UTF-8');
}

function cot_interest_normalize(array $input): ?array
{
    $event=(string)($input['event_type']??'');
    $allowed=['page_view','whatsapp_click','cta_click','phone_click',
        'email_click','navigation_click','contact_start','diagnostic_start'];
    if(!in_array($event,$allowed,true))return null;
    $path=cot_interest_path($input['page_path']??null);
    if($path==='')return null;
    $channel=strtolower(cot_interest_clean($input['source_channel']??'unknown',30));
    if(!in_array($channel,['google_ads','google_organic','meta_ads','social',
        'referral','direct','email','other','unknown'],true))$channel='unknown';
    $pageKind=strtolower(cot_interest_clean($input['page_kind']??'other',30));
    if(!in_array($pageKind,['home','service','services','segment','segments',
        'article','case','diagnostic','contact','content','other'],true))$pageKind='other';
    $contentKind=strtolower(cot_interest_clean($input['content_kind']??'',30));
    if(!in_array($contentKind,['service','segment','diagnostic','article',
        'case','content',''],true))$contentKind='';
    return [
        'event_type'=>$event,
        'page_path'=>$path,
        'page_kind'=>$pageKind,
        'page_name'=>cot_interest_clean($input['page_name']??'',150),
        'content_kind'=>$contentKind,
        'content_name'=>cot_interest_clean($input['content_name']??'',150),
        'click_label'=>cot_interest_clean($input['click_label']??'',100),
        'placement'=>cot_interest_clean($input['placement']??'',50),
        'source_channel'=>$channel,
        'campaign'=>cot_interest_clean($input['campaign']??'',100),
    ];
}

function cot_interest_insert(PDO $db,array $input): bool
{
    $event=cot_interest_normalize($input);
    if(!$event)return false;
    $names=array_keys($event);
    $sql='INSERT INTO cot_interest_events ('.implode(',',$names).',created_at) VALUES ('.
        implode(',',array_fill(0,count($names),'?')).',NOW())';
    $stmt=$db->prepare($sql);
    return $stmt->execute(array_values($event));
}

function cot_interest_report(PDO $db,int $days=30): array
{
    $days=cot_interest_period($days);
    $from=date('Y-m-d H:i:s',time()-$days*86400);
    $run=static function(string $sql,array $params=[])use($db,$from):array{
        $stmt=$db->prepare($sql);
        $stmt->execute(array_merge([$from],$params));
        return $stmt->fetchAll(PDO::FETCH_ASSOC)?:[];
    };
    $totals=$run("SELECT COUNT(*) events,
      COALESCE(SUM(event_type='page_view'),0) views,
      COALESCE(SUM(event_type='whatsapp_click'),0) whatsapp,
      COALESCE(SUM(event_type='cta_click'),0) ctas,
      COALESCE(SUM(event_type='contact_start'),0) contact_starts,
      COALESCE(SUM(event_type='diagnostic_start'),0) diagnostic_starts
      FROM cot_interest_events WHERE created_at>=?");
    $daily=$run("SELECT DATE(created_at) day,
      COALESCE(SUM(event_type='page_view'),0) views,
      COALESCE(SUM(event_type='whatsapp_click'),0) whatsapp,
      COALESCE(SUM(event_type='cta_click'),0) ctas
      FROM cot_interest_events WHERE created_at>=?
      GROUP BY DATE(created_at) ORDER BY day DESC LIMIT 30");
    $pages=$run("SELECT page_path,
      MAX(NULLIF(page_name,'')) page_name,
      COALESCE(SUM(event_type='page_view'),0) views,
      COALESCE(SUM(event_type='whatsapp_click'),0) whatsapp,
      COALESCE(SUM(event_type='cta_click'),0) ctas
      FROM cot_interest_events WHERE created_at>=?
      GROUP BY page_path ORDER BY whatsapp DESC,ctas DESC,views DESC LIMIT 25");
    $content=$run("SELECT content_kind,content_name,
      COALESCE(SUM(event_type='page_view'),0) views,
      COALESCE(SUM(event_type='whatsapp_click'),0) whatsapp,
      COALESCE(SUM(event_type='cta_click'),0) ctas
      FROM cot_interest_events
      WHERE created_at>=? AND content_kind<>'' AND content_name<>''
      GROUP BY content_kind,content_name ORDER BY whatsapp DESC,ctas DESC,views DESC LIMIT 25");
    $actions=$run("SELECT event_type,click_label,placement,
      COUNT(*) clicks
      FROM cot_interest_events
      WHERE created_at>=? AND event_type IN ('whatsapp_click','cta_click','phone_click','email_click','diagnostic_start','contact_start')
      GROUP BY event_type,click_label,placement ORDER BY clicks DESC LIMIT 25");
    $sources=$run("SELECT source_channel,campaign,
      COALESCE(SUM(event_type='page_view'),0) views,
      COALESCE(SUM(event_type='whatsapp_click'),0) whatsapp,
      COALESCE(SUM(event_type='diagnostic_start'),0) diagnostics,
      COALESCE(SUM(event_type='contact_start'),0) contact_starts
      FROM cot_interest_events
      WHERE created_at>=?
      GROUP BY source_channel,campaign ORDER BY whatsapp DESC,diagnostics DESC,views DESC LIMIT 25");
    $recent=$run("SELECT event_type,page_path,page_name,content_name,
        click_label,source_channel,campaign,created_at
      FROM cot_interest_events WHERE created_at>=? AND event_type<>'page_view'
      ORDER BY id DESC LIMIT 35");
    return [
        'days'=>$days,'totals'=>$totals[0]??[],
        'daily'=>array_reverse($daily),'pages'=>$pages,
        'content'=>$content,'actions'=>$actions,
        'sources'=>$sources,'recent'=>$recent,
    ];
}
