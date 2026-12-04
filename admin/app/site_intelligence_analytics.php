<?php

declare(strict_types=1);

/**
 * Read-only attribution / conversion analytics for the Site Intelligence Admin.
 *
 * A scan is a technical execution, NOT a person. Public requests can reuse a
 * previously completed scan through cache, possibly with a different origin.
 * All values are aggregates; no visitor IPs, tokens or emails are retrieved.
 */
function adm_si_source_bucket(string $origin): string
{
    $origin=strtolower(trim($origin));
    if($origin==='public')return 'public';
    if(str_starts_with($origin,'prospector'))return 'prospector';
    if(in_array($origin,['','manual','client'],true))return 'manual';
    return 'other';
}

function adm_si_attribution_scan_summary(): array
{
    $out=['available'=>false,'total'=>0,'prospector'=>0,'public'=>0,
        'manual'=>0,'other'=>0,'other_origins'=>[]];
    if(!adm_table_exists('site_intelligence_scans'))return $out;
    try{
        $rows=adm_db()->query("SELECT COALESCE(NULLIF(LOWER(TRIM(origin)),''),'manual') AS source_origin,
                COUNT(*) AS total_count
            FROM site_intelligence_scans
            WHERE status<>'superseded'
            GROUP BY COALESCE(NULLIF(LOWER(TRIM(origin)),''),'manual')
            ORDER BY total_count DESC")->fetchAll()?:[];
        foreach($rows as $row){
            $origin=(string)($row['source_origin']??'');
            $count=max(0,(int)($row['total_count']??0));
            $bucket=adm_si_source_bucket($origin);
            $out[$bucket]+=$count;
            $out['total']+=$count;
            if($bucket==='other')$out['other_origins'][$origin]=$count;
        }
        $out['available']=true;
    }catch(Throwable $e){
        adm_log('SITE_INTELLIGENCE_ORIGIN_STATS_ERROR',['error'=>$e->getMessage()]);
    }
    return $out;
}

function adm_si_attribution_public_funnel(): array
{
    $out=['available'=>false,'requests'=>0,'sessions'=>0,'scans_reused_or_started'=>0,
        'contacts'=>0,'linked_leads'=>0,'sessions_with_contact'=>0,'conversion_rate'=>0.0];
    if(!adm_table_exists('site_intelligence_public_requests'))return $out;
    try{
        $row=adm_db()->query("SELECT
                COUNT(*) AS requests,
                COUNT(DISTINCT NULLIF(session_key,'')) AS sessions,
                COUNT(DISTINCT scan_id) AS scans_reused_or_started,
                COALESCE(SUM(CASE WHEN captured_at IS NOT NULL THEN 1 ELSE 0 END),0) AS contacts,
                COALESCE(SUM(CASE WHEN captured_at IS NOT NULL
                    AND (COALESCE(generic_lead_id,0)>0 OR COALESCE(prospector_lead_id,0)>0)
                    THEN 1 ELSE 0 END),0) AS linked_leads,
                COUNT(DISTINCT CASE WHEN captured_at IS NOT NULL
                    THEN NULLIF(session_key,'') ELSE NULL END) AS sessions_with_contact
            FROM site_intelligence_public_requests")->fetch()?:[];
        foreach(['requests','sessions','scans_reused_or_started','contacts',
                  'linked_leads','sessions_with_contact'] as $field){
            $out[$field]=max(0,(int)($row[$field]??0));
        }
        $out['conversion_rate']=$out['requests']>0
            ?round(100*$out['contacts']/$out['requests'],1):0.0;
        $out['available']=true;
    }catch(Throwable $e){
        adm_log('SITE_INTELLIGENCE_PUBLIC_FUNNEL_ERROR',['error'=>$e->getMessage()]);
    }
    return $out;
}
