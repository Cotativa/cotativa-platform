<?php
declare(strict_types=1);

require __DIR__.'/../admin/app/dot_dispatcher.php';

$cases=[
    'social_publish'=>'dot-social',
    'social_image_autopilot'=>'dot-social-designer',
    'radar_video_generate'=>'dot-content-video',
    'radar_image_generate'=>'dot-content-image',
    'radar_generate_article'=>'dot-content',
    'gemini_category_dna'=>'dot-content',
    'search_console_sync'=>'dot-seo',
    'url_inspection'=>'dot-seo',
    'seo_local_audit'=>'dot-seo-audit',
    'seo_schema_audit'=>'dot-seo-audit',
    'seo_similarity_audit'=>'dot-seo-audit',
    'seo_internal_links_refresh'=>'dot-seo-links',
    'deploy_release'=>'dot-engineering',
    'github_backup'=>'dot-engineering-infra',
    'system_health'=>'dot-operations-monitor',
    'gemini_healthcheck'=>'dot-operations-monitor',
    'autopilot_page_fix'=>'dot-operations-autopilot',
    'autopilot_verify'=>'dot-operations-autopilot',
    'unknown_future_job'=>'dot-primary',
];

foreach($cases as $type=>$expected){
    $owner=adm_dot_dispatch_owner_for_type($type);
    $actual=(string)($owner['agent_key']??'');
    if($actual!==$expected){
        fwrite(STDERR,"Routing failed: {$type} -> {$actual}; expected {$expected}\n");
        exit(1);
    }
}

$catalog=adm_dot_dispatch_agent_catalog();
if(count($catalog)!==14){
    fwrite(STDERR,'Expected 14 real office employees in catalog, got '.count($catalog)."\n");
    exit(1);
}
foreach($catalog as $key=>$agent){
    if($key==='dot-manager')continue;
    if(trim((string)($agent['station']??''))===''){
        fwrite(STDERR,"Agent {$key} missing station\n");exit(1);
    }
}
echo "Department specialist routing smoke passed\n";
