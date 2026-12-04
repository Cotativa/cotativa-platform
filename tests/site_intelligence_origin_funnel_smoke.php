<?php

declare(strict_types=1);

/**
 * Deterministic, read-only attribution regression.
 * ALL figures below are fixtures: never production counts.
 * No SMTP, external API, DB writes, crawls, IPs or personal information.
 */
$GLOBALS['si_attribution_tables']=[
    'site_intelligence_scans'=>true,
    'site_intelligence_public_requests'=>true,
];
$GLOBALS['si_attribution_queries']=[];
function adm_table_exists(string $name): bool
{
    return $GLOBALS['si_attribution_tables'][$name]??false;
}
function adm_log(string $code,array $details=[]): void {}
function si_attribution_check(bool $ok,string $message): void
{
    if(!$ok)throw new RuntimeException($message);
}
final class SiAttributionStatement
{
    public function __construct(private string $sql){}
    public function execute(array $params=[]): bool {return true;}
    public function fetchAll(): array
    {
        if(str_contains($this->sql,'GROUP BY COALESCE(NULLIF(LOWER(TRIM(origin))')){
            return [
                ['source_origin'=>'prospector','total_count'=>4],
                ['source_origin'=>'public','total_count'=>2],
                ['source_origin'=>'manual','total_count'=>1],
                ['source_origin'=>'legacy_custom','total_count'=>1],
            ];
        }
        return [];
    }
    public function fetch(): array|false
    {
        if(str_contains($this->sql,'FROM site_intelligence_public_requests')){
            return [
                'requests'=>10,'sessions'=>4,'scans_reused_or_started'=>3,
                'contacts'=>7,'linked_leads'=>6,'sessions_with_contact'=>3,
            ];
        }
        return false;
    }
    public function fetchColumn(): mixed {return 4;}
}
final class SiAttributionDb
{
    public function query(string $sql): SiAttributionStatement
    {
        $GLOBALS['si_attribution_queries'][]=$sql;
        if(str_contains($sql,'INSERT ')||str_contains($sql,'UPDATE ')||str_contains($sql,'DELETE ')){
            throw new RuntimeException('Analytics must be read-only.');
        }
        return new SiAttributionStatement($sql);
    }
    public function prepare(string $sql): SiAttributionStatement
    {
        $GLOBALS['si_attribution_queries'][]=$sql;
        return new SiAttributionStatement($sql);
    }
}
function adm_db(): SiAttributionDb{return new SiAttributionDb();}

require dirname(__DIR__).'/admin/app/site_intelligence.php';

si_attribution_check(adm_si_source_bucket('prospector_autopilot')==='prospector','Prospector variants should have same source bucket.');
si_attribution_check(adm_si_source_bucket('client')==='manual','Client admin scans should count separately from internet.');
si_attribution_check(adm_si_source_bucket('unknown_workflow')==='other','Unknown origins must not be silently classified as public.');

$summary=adm_si_attribution_scan_summary();
si_attribution_check($summary['available']&&$summary['total']===8,'Source totals are inconsistent.');
si_attribution_check($summary['prospector']===4&&$summary['public']===2
    &&$summary['manual']===1&&$summary['other']===1,'Source buckets double-count or omit scans.');
si_attribution_check($summary['other_origins']['legacy_custom']===1,'Unidentified scan origins need disclosure.');

$funnel=adm_si_attribution_public_funnel();
si_attribution_check($funnel['available']&&$funnel['requests']===10&&$funnel['sessions']===4,
    'Sessions are not the same as requests.');
si_attribution_check($funnel['contacts']===7&&$funnel['linked_leads']===6,
    'Contact submission and linked CRM lead must stay separate.');
si_attribution_check($funnel['conversion_rate']===70.0,'Conversion denominator must be public requests.');
si_attribution_check($funnel['scans_reused_or_started']===3,
    'Cached public requests must not be counted as new technical scans.');
si_attribution_check($funnel['sessions_with_contact']===3,
    'Session-level funnel should not be confused with unique people.');

$history=adm_site_intelligence_history_page(1,'all','',36,'prospector');
si_attribution_check($history['origin']==='prospector','Origin filter was not preserved across pagination.');
$queries=implode("\n",$GLOBALS['si_attribution_queries']);
si_attribution_check(str_contains($queries,"LOWER(TRIM(origin)) LIKE 'prospector%'"),
    'History needs server-side origin filtering across all rows.');
si_attribution_check(str_contains($queries,"status<>'superseded'"),
    'Source totals must exclude superseded scans as existing dashboard does.');
si_attribution_check(str_contains($queries,'COUNT(DISTINCT NULLIF(session_key'),
    'Browser sessions must be distinct but not claimed as unique people.');
si_attribution_check(str_contains($queries,'COALESCE(generic_lead_id,0)'),
    'One request with two CRM records should count one linked lead.');

$ui=file_get_contents(dirname(__DIR__).'/admin/app/site_intelligence.php')?:'';
si_attribution_check(str_contains($ui,'Solicitações públicas')
    &&str_contains($ui,'Leads vinculados')
    &&str_contains($ui,'name="history_origin"'),
    'Source and conversion UI missing.');
$GLOBALS['si_attribution_tables']['site_intelligence_public_requests']=false;
$missing=adm_si_attribution_public_funnel();
si_attribution_check($missing['available']===false,
    'Missing public tracking must be shown as unavailable, never invented zero.');
echo "SITE_INTELLIGENCE_ORIGIN_FUNNEL_OK\n";
