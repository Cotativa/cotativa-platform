<?php

declare(strict_types=1);

// Isolated tests: no network calls, no database writes and no SMTP.
function adm_setting(string $key,mixed $default=null): mixed{return $default;}
function adm_integration(string $slug): array{return ['slug'=>$slug,'enabled'=>false,'secret'=>'','config'=>[]];}
require dirname(__DIR__).'/app/site_intelligence_offer.php';

$catalog=cot_si_offer_catalog();
if(count($catalog)!==6)throw new RuntimeException('Commercial catalog must have six plans.');
$sector=cot_si_offer_sector('JURIDICO');
if($sector!=='juridico')throw new RuntimeException('Sector normalization failed.');
if(cot_si_offer_sector('<script>')!=='outros')throw new RuntimeException('Unknown sector must be isolated.');
if(cot_si_offer_infer_sector('Empresa de aquecimento solar e trocador de calor')!=='aquecimento')throw new RuntimeException('Auto sector from scan failed.');
if(cot_si_offer_infer_sector('Página genérica de marketing sem ramo identificável')!=='outros')throw new RuntimeException('Unknown sector must stay generic.');

$offer=cot_si_offer_build('juridico',[
 'overall'=>58,'seo'=>42,'performance'=>78,'security'=>91,'conversion'=>35,
],['priority'=>'Formulários sem CTA visível no site.'],[], 'exemplo.com.br');
if(count($offer['plans'])!==6 || $offer['goal']==='' || $offer['focus']!== 'geração de contatos'){
 throw new RuntimeException('Tailored offer incorrect.');
}
$featured=array_values(array_filter($offer['plans'],static fn(array $p)=>!empty($p['featured'])));
if(count($featured)!==1)throw new RuntimeException('Offer needs exactly one suggested plan.');
foreach($offer['plans'] as $plan){
 if((int)$plan['price']<100)throw new RuntimeException('Invalid initial plan price.');
}
if(cot_si_offer_mail_ready())throw new RuntimeException('Unconfigured SMTP must not send mail.');
echo "SITE_INTELLIGENCE_SALES_SMOKE_OK\n";
