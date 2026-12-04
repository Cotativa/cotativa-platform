<?php

declare(strict_types=1);

require dirname(__DIR__).'/admin/app/radar_images.php';

// The rejected 3D/isometric result must produce concrete 2D corrective guidance.
$correction=adm_radar_image_recovery_prompt([
    'isometric_diorama'=>true,
    'score'=>45,
    'corrective_prompt'=>'Replace the miniature office with a grounded business scene.',
]);
if(!str_contains($correction,'RECOMPOSE FROM SCRATCH')
    || !str_contains($correction,'eye-level 2D')
    || !str_contains($correction,'SPECIFIC CORRECTION:')
    || mb_strlen($correction)>950){
    throw new RuntimeException('Semantic retry correction contract failed.');
}

$article=[
    'title'=>'Como identificar cliques que não viram clientes',
    'category'=>'Google Ads',
    'description'=>'Separar cliques de leads qualificados.',
    'image_prompt'=>'Marketing specialist reviewing campaign quality.',
];
$prompt=adm_radar_image_cover_prompt($article,$correction);
foreach([
    'eye-level or front-facing 2D',
    'SHOW AT LEAST TWO recognizable anchors',
    'CORRECT A PREVIOUS REJECTED IMAGE',
    'No isometric diorama',
] as $required){
    if(!str_contains($prompt,$required)) throw new RuntimeException('Missing visual constraint: '.$required);
}
echo "RADAR_SEMANTIC_RETRY_SMOKE_OK\n";
