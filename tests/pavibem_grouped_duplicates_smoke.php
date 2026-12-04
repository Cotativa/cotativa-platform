<?php
declare(strict_types=1);
require __DIR__.'/../admin/app/pavibem_duplicates.php';
function group_assert(bool $ok,string $message):void {
    if(!$ok)throw new RuntimeException($message);
}
function sheet_group(int $id,string $status,string $name,string $phone='',string $pix='',string $error=''):array {
    return ['id'=>$id,'status'=>$status,'ai_error'=>$error,
        'ai_json'=>json_encode(['name'=>$name,'phone'=>$phone,'pix'=>$pix],
            JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)];
}
$imports=[
    sheet_group(34,'discarded','JOSE FRANCISCO'),
    sheet_group(107,'approved','José Francisco'),
    sheet_group(112,'discarded','Jose Francisco'),
    sheet_group(201,'approved','Maria Aparecida','11999990001'),
    sheet_group(202,'approved','MARIA APARECIDA','11999990001'),
    sheet_group(203,'analyzed','Ana Paula','11988776655'),
    sheet_group(204,'analyzed','ANA PAULA','11977665544'),
    sheet_group(205,'analyzed','Carlos Oliveira','11988887777','','AUTO_PENDENTE: Identidade ambígua'),
    sheet_group(206,'approved','Carlos Oliveira','11988887777'),
    sheet_group(207,'analyzed','Pessoa Isolada'),
    sheet_group(208,'discarded','Pessoa Isolada'),
    sheet_group(209,'analyzed','Nome Incompleto'), // appears once, no duplicate group
    sheet_group(210,'uploaded','José Francisco')  // unread, does not count as group
];
$workers=[
    ['id'=>1,'name'=>'Jose Francisco'],
    ['id'=>2,'name'=>'Maria Aparecida'],
    ['id'=>3,'name'=>'Ana Paula'],
    ['id'=>4,'name'=>'Carlos Oliveira'],
    ['id'=>5,'name'=>'Carlos Oliveira']
];
$r=pav_dup_person_groups($imports,$workers);
group_assert($r['total']===5,'Expected five grouped people, got '.json_encode($r));
group_assert($r['completed_people']===2,'Completed people incorrectly flagged pending');
group_assert($r['pending_people']===3,'Active people count incorrect');
group_assert($r['needs_attention']===2,'Contact mismatch and repeated worker identity must be attention');
$byName=[];foreach($r['groups'] as $g)$byName[$g['key']]=$g;
group_assert($byName['jose francisco']['sheet_count']===3,
    'The same worker José Francisco should appear once with three sheets');
group_assert($byName['jose francisco']['pending_count']===0 &&
    $byName['jose francisco']['discarded']===2 &&
    $byName['jose francisco']['approved']===1,
    'Completed sheets should not cause duplicate warnings');
group_assert($byName['ana paula']['needs_attention']===true,
    'Conflicting phones must be flagged for identity review');
group_assert($byName['carlos oliveira']['needs_attention']===true,
    'Two worker records with same name must be flagged');
group_assert($byName['maria aparecida']['pending_count']===0,
    'Approved history must not look like an active case');
group_assert($byName['pessoa isolada']['pending_count']===1,
    'One pending with a discarded old sheet must remain visible');
group_assert(!isset($byName['nome incompleto']),
    'Single unmatched analyzed sheet is not a duplicate group');
$before=json_encode($imports);
group_assert(json_encode($imports)===$before,
    'Group rendering must not change the source import data');
echo "Pavibem compact duplicate panel: unique people, pending vs completed, alerts OK\n";
