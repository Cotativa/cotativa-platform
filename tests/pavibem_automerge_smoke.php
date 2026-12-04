<?php
declare(strict_types=1);
require __DIR__.'/../admin/app/pavibem_diarias.php';
require __DIR__.'/../admin/app/pavibem_calendar.php';
require __DIR__.'/../admin/app/pavibem_duplicates.php';
require __DIR__.'/../admin/app/pavibem_automerge.php';
function insist(bool $valid,string $reason):void {
    if(!$valid)throw new RuntimeException($reason);
}
$workers=[
    ['id'=>1,'name'=>'José Francisco','role_name'=>'Pintor','phone'=>'11999991234','pix'=>'',
        'daily_rate'=>200],
    ['id'=>2,'name'=>'Maria Martins','role_name'=>'Ajudante','phone'=>'','pix'=>'',
        'daily_rate'=>150],
    ['id'=>3,'name'=>'Carlos Pereira','role_name'=>'Pedreiro','phone'=>'','pix'=>'',
        'daily_rate'=>220],
    ['id'=>4,'name'=>'CARLOS PEREIRA','role_name'=>'Pedreiro','phone'=>'','pix'=>'',
        'daily_rate'=>220]
];
$days=[[
    'worker_id'=>1,'work_date'=>'2026-11-03','day_type'=>'normal',
    'fraction'=>1,'extra_hours'=>0,'extra_hour_rate'=>null,'note'=>null,'worker_daily_rate'=>200
],[
    'worker_id'=>1,'work_date'=>'2026-11-08','day_type'=>'sunday',
    'fraction'=>1,'extra_hours'=>2,'extra_hour_rate'=>30,'note'=>null,'worker_daily_rate'=>200
]];
function input_sheet(int $id,string $name,array $days,array $details=[]):array {
    return [
        'id'=>$id,'status'=>'analyzed','ai_json'=>json_encode([
          'name'=>$name,'role_name'=>$details['role_name']??'Pintor',
          'phone'=>$details['phone']??'','pix'=>$details['pix']??'',
          'daily_rate'=>$details['daily_rate']??null,
          'uncertainties'=>$details['uncertainties']??[],
          'days'=>$days
        ],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)
    ];
}
$d3=['date'=>'2026-11-03','day_type'=>'normal','fraction'=>1,'extra_hours'=>0];
$d9=['date'=>'2026-11-09','day_type'=>'normal','fraction'=>1,'extra_hours'=>3];
$imports=[
    input_sheet(34,'JOSE FRANCISCO',[$d3,$d9]),
    input_sheet(112,'José Francisco',[$d3]),
    input_sheet(113,'José Francisco',[
       ['date'=>'2026-11-03','day_type'=>'normal','fraction'=>1,'extra_hours'=>5]
    ]),
    input_sheet(114,'José Francisco',[$d3],['phone'=>'11911112222']),
    input_sheet(115,'José',[$d3]),
    input_sheet(116,'Maria Martins',[
       ['date'=>'2026-11-05','day_type'=>'normal','fraction'=>1,'extra_hours'=>0]
    ],['role_name'=>'Ajudante']),
    input_sheet(117,'José Francisco',[$d3],['uncertainties'=>['Não consegui ler a data']]),
    input_sheet(118,'José Francisco',[$d3,$d3]),
    input_sheet(119,'José Francisco',[['date'=>'2026-12-10','day_type'=>'normal','fraction'=>1,'extra_hours'=>0]]),
    input_sheet(120,'João Oliveira',[$d3]),
    input_sheet(121,'Carlos Pereira',[$d3],['role_name'=>'Pedreiro']),
    input_sheet(122,'José Francisco',[
        ['date'=>'2026-11-08','day_type'=>'sunday','fraction'=>1,'extra_hours'=>2]
    ])
];
$before=json_encode([$imports,$workers,$days]);
$plan=pav_auto_consolidation_plan($imports,$workers,$days,'2026-11-01','2026-11-30');
$summary=$plan['summary'];
insist($summary['analyzed']===12,'Número de fichas examinadas incorreto');
insist($summary['ready']===4,'Prontas para consolidação incorretas');
insist($summary['review']===8,'Pendências indevidas ou omitidas');
insist($summary['new_days']===2,'Contagem de dias novos incorreta');
insist($summary['repeated_days']===3,'Contagem de dias repetidos incorreta');
insist($summary['repeated_sheets']===2,'Fichas totalmente repetidas incorretas');
$byId=[];foreach($plan['items'] as $item)$byId[$item['id']]=$item;
insist($byId[34]['status']==='ready_new' &&
    $byId[34]['new_days']===1 && $byId[34]['repeated_days']===1,
    'José Francisco: um dia novo, um repetido');
insist($byId[112]['status']==='ready_repeat','Ficha repetida não identificada');
insist($byId[116]['status']==='ready_new' && $byId[116]['worker_id']===2,
    'Maria Martins não associada ao cadastro existente');
insist($byId[122]['status']==='ready_repeat','Domingo e horas extras repetidos incorretos');
foreach([113,114,115,117,118,119,120,121] as $id)
    insist($byId[$id]['status']==='review','Ficha com divergência liberada: '.$id);
insist(json_encode([$imports,$workers,$days])===$before,
    'Simulação modificou os dados de entrada');
insist(!array_filter($plan['items'],static fn($item)=>$item['id']===113&&$item['new_days']>0),
    'A ficha 113 divergente não pode incluir dias');
echo "Pavibem auto-consolidation dry-run: new, repeated, conflicts and no mutations OK\n";
