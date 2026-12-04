<?php
declare(strict_types=1);
require __DIR__.'/../admin/app/pavibem_diarias.php';
require __DIR__.'/../admin/app/pavibem_exports.php';
require __DIR__.'/../admin/app/pavibem_calendar.php';
$expected=['Pedreiro'=>[220.0,27.50,33.0], 'Pintor'=>[200.0,25.0,30.0],
    'Ajudante'=>[150.0,18.75,22.50], 'Encarregado'=>[350.0,43.75,52.50]];
foreach($expected as $role=>$prices){
    $rates=pav_role_defaults(mb_strtoupper($role,'UTF-8'));
    if(!$rates || abs($rates['daily_rate']-$prices[0])>.001 ||
       abs($rates['base_hour']-$prices[1])>.001 ||
       abs($rates['extra_hour']-$prices[2])>.001 ||
       $rates['extra_percent']!==20)throw new RuntimeException('Valores incorretos: '.$role);
}
$groups=pav_pdf_groups(['workers'=>[
    ['id'=>2,'name'=>'Zeca','role'=>'Pintor','normal_days'=>1,'premium_days'=>0,'extra_hours'=>2],
    ['id'=>3,'name'=>'Ana','role'=>'Pedreiro','normal_days'=>2,'premium_days'=>1,'extra_hours'=>3],
    ['id'=>1,'name'=>'Bruno','role'=>'Pintor','normal_days'=>3,'premium_days'=>0,'extra_hours'=>1],
]]);
if(array_column($groups,'role')!==['Pedreiro','Pintor'])throw new RuntimeException('Ordem por função incorreta');
if(array_column($groups[1]['workers'],'name')!==['Bruno','Zeca'])
    throw new RuntimeException('Nomes não estão em ordem alfabética');
if(abs($groups[1]['normal']-4)>0.001 || abs($groups[1]['extra']-3)>0.001)
    throw new RuntimeException('Subtotais por função incorretos');
// Domingo 01/11, feriado 02/11 e domingo+feriado 15/11/2026.
// O dia 15/11 é contado uma só vez, na coluna feriados.
$specialWorker=[
    'name'=>'Teste feriados','role'=>'Pintor','normal_days'=>0,'premium_days'=>3,
    'extra_hours'=>4,'gross'=>0,'paid_by_pavibem'=>0,
    'days'=>[
        ['date'=>'2026-11-01','type'=>'normal','fraction'=>1,'premium'=>true],
        ['date'=>'2026-11-02','type'=>'holiday','fraction'=>1,'premium'=>true],
        ['date'=>'2026-11-15','type'=>'holiday','fraction'=>1,'premium'=>true],
    ]
];
$breakdown=pav_pdf_day_counts($specialWorker);
if($breakdown!==['sunday'=>1.0,'holiday'=>2.0,'other'=>0.0])
    throw new RuntimeException('Domingo e feriado classificados incorretamente: '.json_encode($breakdown));
$specialGroups=pav_pdf_groups(['workers'=>[$specialWorker]]);
if(abs($specialGroups[0]['sunday']-1)>0.001 || abs($specialGroups[0]['holiday']-2)>0.001 ||
    abs($specialGroups[0]['special']-3)>0.001)
    throw new RuntimeException('O resumo contou duas vezes domingo/feriado.');
// Faltas, ainda que no domingo, não entram nas horas e diárias especiais.
$absent=$specialWorker;
$absent['days'][]=['date'=>'2026-11-22','type'=>'absence','fraction'=>0,'premium'=>true];
if(pav_pdf_day_counts($absent)!==$breakdown)
    throw new RuntimeException('Falta inserida indevidamente no resumo.');
echo "Pavibem roles/report smoke OK\n";
