<?php
declare(strict_types=1);
require __DIR__.'/../admin/app/pavibem_diarias.php';
require __DIR__.'/../admin/app/pavibem_calendar.php';
require __DIR__.'/../admin/app/pavibem_imports.php';
require __DIR__.'/../admin/app/pavibem_duplicates.php';
require __DIR__.'/../admin/app/pavibem_automerge.php';
require __DIR__.'/../admin/app/pavibem_oneclick.php';
require __DIR__.'/../admin/app/pavibem_consolidated.php';
function pav_check(bool $ok,string $msg):void {
    if(!$ok)throw new RuntimeException($msg);
}
function photo(int $id,string $name,string $status,array $days,string $at):array {
    return ['id'=>$id,'status'=>$status,'created_at'=>$at,'mime_type'=>'image/jpeg',
        'ai_json'=>json_encode(['name'=>$name,'role_name'=>'Ajudante',
            'days'=>$days],JSON_UNESCAPED_UNICODE)];
}
$start='2026-10-01';$end='2026-11-04';
$span=pav_people_date_suggestions(['days'=>[
    ['date'=>'28','day_type'=>'normal'],
    ['date'=>'29','day_type'=>'normal'],
    ['date'=>'30','day_type'=>'normal'],
    ['date'=>'31','day_type'=>'normal'],
    ['date'=>'01','day_type'=>'normal'],
    ['date'=>'2026-11-02','day_type'=>'holiday']
]],$start,$end);
pav_check(isset($span['days']['2026-10-28']), 'Dia 28 é único no período: 28/10');
pav_check(isset($span['days']['2026-11-01']) && $span['unknown']===0,
    'Sequência 28 a 31/10 e 01 a 02/11 tem virada inequívoca');
$isolated=pav_people_date_suggestions(['days'=>[
    ['date'=>'01','day_type'=>'normal']
]],$start,$end);
pav_check($isolated['unknown']===1,'Dia 01 isolado atravessa dois meses e não pode ser inventado');
pav_check(!empty($span['days']['2026-11-02']['premium']),
    'Finados precisa aparecer em vermelho quando houver trabalho');

$imports=[
    photo(113,'JOSEVAL SOUZA DA SILVA','approved',[
        ['date'=>'2026-10-28','day_type'=>'normal'],
        ['date'=>'2026-10-29','day_type'=>'normal']
    ],'2026-11-10 11:21:00'),
    photo(114,'Joseval Souza da Silva','analyzed',[
        ['date'=>'2026-10-28','day_type'=>'normal'],
        ['date'=>'2026-10-29','day_type'=>'normal'],
        ['date'=>'2026-11-02','day_type'=>'holiday']
    ],'2026-11-10 17:47:00'),
    photo(27,'José Francisco','approved',[
        ['date'=>'2026-10-30','day_type'=>'normal']
    ],'2026-11-09 10:00:00'),
    photo(82,'JOSE FRANCISCO','analyzed',[
        ['date'=>'01','day_type'=>'normal'],['date'=>'30','day_type'=>'normal']
    ],'2026-11-10 12:00:00')
];
$before=json_encode($imports);
$report=['workers'=>[
    ['id'=>3,'name'=>'JOSEVAL SOUZA DA SILVA','days'=>[
        ['date'=>'2026-10-28','type'=>'normal','fraction'=>1],
        ['date'=>'2026-10-29','type'=>'normal','fraction'=>1]
    ]],
    ['id'=>8,'name'=>'Jose Francisco','days'=>[
        ['date'=>'2026-10-30','type'=>'normal','fraction'=>1]
    ]]
], 'pending_workers'=>0];
$preview=pav_people_preview($imports,$report,$start,$end);
pav_check($preview['unique_names']===2,'Quatro fotos devem resultar em dois funcionários');
pav_check($preview['photo_count']===4,'Nenhuma fotografia deve ser apagada pelo resumo');
$byKey=[];foreach($preview['people'] as $person)$byKey[$person['key']]=$person;
$j=$byKey['joseval souza silva'];
pav_check($j['latest_id']===114 && $j['updated_after_approval']===true,
    'A foto de correção de Joseval deve ser marcada como versão mais recente e pendente de revisão');
pav_check(count($j['confirmed_dates'])===2 && count($j['missing_candidates'])===1,
    'Foto corrigida NÃO pode incluir o dia sugerido no cadastro financeiro antes de aprovar');
pav_check(isset($j['missing_candidates']['2026-11-02']),
    'Dia adicional do reenvio de Joseval precisa ser mostrado separado dos aprovados');
pav_check($byKey['jose francisco']['uncertain']===1,
    'Dia 01 sem mês só pode constar como ambíguo; não atribuir competência');
pav_check($byKey['jose francisco']['missing_candidates']===[],
    'Dia 30 já aprovado não deve aparecer outra vez como nova diária');
pav_check(json_encode($imports)===$before,'Resumo não pode modificar dados originais');
$check=pav_people_export_check($preview,$report);
pav_check(!$check['ready'] && $check['count_report_workers']===2,
    'PDF precisa ser preliminar enquanto houver foto corrigida ainda não conferida');
$duplicateWorker=$report;
$duplicateWorker['workers'][]=['id'=>9,'name'=>'JOSE FRANCISCO','days'=>[]];
$withDup=pav_people_preview($imports,$duplicateWorker,$start,$end);
pav_check($withDup['duplicate_worker_names']===1,
    'Dois cadastros da mesma pessoa devem ser apontados antes de um PDF final');
$latestApproved=$imports;
$latestApproved[1]['status']='approved';
$latestApproved[0]['status']='analyzed';
$latestApproved[0]['ai_json']=json_encode(['name'=>'JOSEVAL SOUZA DA SILVA',
    'days'=>[['date'=>'01','day_type'=>'normal']]],JSON_UNESCAPED_UNICODE);
$approved=pav_people_preview($latestApproved,$report,$start,$end);
$pj=null;foreach($approved['people'] as $person)
    if($person['key']==='joseval souza silva')$pj=$person;
pav_check($pj!==null && $pj['latest_approved'],
    'A foto mais recente já aprovada precisa ser identificada como referência principal');
pav_check($pj['uncertain']===0,
    'Erros da leitura antiga não devem contaminar o reenvio mais recente já aprovado');
echo "Pavibem: pessoas unificadas, reenvio corrigido, datas de outubro/novembro, feriado vermelho, PDF preliminar e ledger intacto OK\n";
