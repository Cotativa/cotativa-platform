<?php

declare(strict_types=1);

// No database, network or SMTP. Confirm source-derived historical labels.
require dirname(__DIR__).'/admin/app/prospector_modules.php';

function expect_origin(string $source,string $origin,string $label): void
{
    $got=adm_prospector_email_origin($source);
    if(($got['origin']??null)!==$origin || ($got['label']??null)!==$label){
        throw new RuntimeException('Incorrect sent history label for source: '.$source);
    }
}
expect_origin('approved_pipeline','automatic','Automático · Premium V2');
expect_origin(' APPROVED_PIPELINE ','automatic','Automático · Premium V2');
expect_origin('prospector_approved_pipeline_smtp','automatic','Automático · Premium V2');
expect_origin('autopilot','automatic','Automático');
expect_origin('prospector_autopilot_smtp','automatic','Automático');
expect_origin('manual','manual','Manual');
expect_origin('prospector_internal_smtp','manual','Manual');
expect_origin('','unknown','Não identificado');
expect_origin('legacy_undocumented_source','unknown','Não identificado');

$source=file_get_contents(dirname(__DIR__).'/admin/app/prospector_modules.php');
if(!str_contains($source,'adm_prospector_email_origin((string)($meta[\'source\']??\'\'))')){
    throw new RuntimeException('History must use recorded event metadata to classify origin');
}
if(str_contains($source, '$source===\'autopilot\'?\'automatic\':\'manual\'')){
    throw new RuntimeException('Obsolete binary source classification is still present');
}
echo "PROSPECTOR_SENT_ORIGIN_OK\n";
