<?php

declare(strict_types=1);

/** Offline screening contract: no database, live API, SMTP or paid AI. */
function adm_prospector_normalize(string $s): string
{
    $s=trim(mb_strtolower($s,'UTF-8'));
    $ascii=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$s);
    if(is_string($ascii)&&$ascii!=='')$s=strtolower($ascii);
    return trim((string)preg_replace('/[^a-z0-9]+/',' ',$s));
}
function adm_setting(string $key,mixed $default=null): mixed { return $default; }
function assert_screening(bool $ok,string $reason): void
{
    if(!$ok)throw new RuntimeException('Screening contract failed: '.$reason);
}
require dirname(__DIR__).'/admin/app/prospector_niche_relevance.php';
require dirname(__DIR__).'/admin/app/prospector_local_intelligence.php';
require dirname(__DIR__).'/admin/app/prospector_agents/screening.php';

$segment='Instalação de Ar Condicionado';
$base=[
    'source'=>'osm','source_type'=>'node','source_id'=>'17',
    'name'=>'Clima Predial Instalação e Manutenção',
    'category'=>'Instalação de ar condicionado comercial',
    'email'=>'contato@climapredial.example.br',
    'phone'=>'11988889999','address'=>'Rua da Fábrica, 20',
    'tags'=>['craft'=>'hvac'],
];
$accepted=adm_prospector_screening_assess($segment,$base);
assert_screening($accepted['status']==='approved','real service profile can enter diagnosis');
assert_screening($accepted['score']>=65,'explicit explainable triage score');
assert_screening(str_contains(implode(' ',$accepted['evidence']),'Formato do e-mail válido'),
    'email syntax must not be presented as mailbox verification');

$existing=$base;$existing['website']='https://climapredial.example.br';
$site=adm_prospector_screening_assess($segment,$existing);
assert_screening($site['status']==='approved','business with a site can be diagnosed');
assert_screening($site['score']<$accepted['score'],'missing website is a triage signal only');
assert_screening(str_contains(implode(' ',$site['evidence']),'qualidade ainda não auditada'),
    'must not fabricate SEO or website findings');

$automotive=$base;
$automotive['name']='Ar Condicionado Automotivo';
$automotive['category']='Oficina automotiva';
$auto=adm_prospector_screening_assess($segment,$automotive);
assert_screening($auto['status']==='rejected','automotive-only AC is excluded');

$hybrid=$base;
$hybrid['name']='Clima Automotiva e Predial';
$hybrid['category']='Climatização comercial e automotiva';
$combo=adm_prospector_screening_assess($segment,$hybrid);
assert_screening($combo['status']==='review','hybrid service stays in review');

$missingEmail=$base;$missingEmail['email']='';
assert_screening(adm_prospector_screening_assess($segment,$missingEmail)['status']==='review',
    'no email cannot move to automated diagnosis');

$generic=$base;
$generic['name']='ABC Produtos';
$generic['category']='Empresa local';
$generic['tags']=[];
assert_screening(adm_prospector_screening_assess($segment,$generic)['status']==='review',
    'unknown relevance stays on hold');

$other=$base;$other['source_id']='18';
assert_screening(adm_prospector_screening_identity($segment,$base)!==
    adm_prospector_screening_identity($segment,$other),'source IDs are isolated');
assert_screening(adm_prospector_screening_identity($segment,$base)!==
    adm_prospector_screening_identity('Refrigeração Industrial',$base),'niches are isolated');
echo "PROSPECTOR_SCREENING_OK\n";
