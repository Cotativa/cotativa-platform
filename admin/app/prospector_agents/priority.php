<?php

declare(strict_types=1);

/**
 * Free, local and explainable pre-selection before spending Verifalia credits.
 *
 * Important: This is only a priority for an API check, not a probability of
 * closing a sale, proof of company size, consent or permission to send.
 * A known-niche mismatch is a veto. Gmail and other free domains are neutral.
 */
function adm_prospector_verification_priority(array $job): array
{
    $company=json_decode((string)($job['company_json']??''),true);
    if(!is_array($company))return ['score'=>0,'eligible'=>false,'evidence'=>['Cadastro incompleto.']];
    $email=strtolower(trim((string)($company['email']??'')));
    if(!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>190){
        return ['score'=>0,'eligible'=>false,'evidence'=>['E-mail não possui formato utilizável.']];
    }

    $segment=(string)($job['segment']??'');
    $screenScore=max(0,min(100,(int)($job['screening_score']??0)));
    $evidence=[];
    // Recheck old Peneira approvals against the current free niche rules.
    // Contradictory company identities never reach the paid Verifalia API.
    if(function_exists('adm_prospector_niche_send_gate')){
        $niche=adm_prospector_niche_send_gate($segment,$company);
        if(empty($niche['allowed'])){
            return ['score'=>0,'eligible'=>false,
                'evidence'=>[(string)($niche['detail']??'Revisar correspondência de nicho.')]];
        }
    }
    $score=20; // The Peneira approved the niche and free local checks.
    $evidence[]='Peneira aprovada e diagnóstico concluído.';

    if(function_exists('adm_prospector_niche_relevance_assess')){
        $relevance=adm_prospector_niche_relevance_assess($segment,$company);
        if(($relevance['status']??'')==='off_topic'){
            return ['score'=>0,'eligible'=>false,
                'evidence'=>['Nicho incompatível com a atividade anunciada.']];
        }
        if(($relevance['status']??'')==='review'){
            return ['score'=>0,'eligible'=>false,
                'evidence'=>['Atividade conflitante: revisar o nicho antes de gastar crédito.']];
        }
    }

    $tags=is_array($company['tags']??null)?$company['tags']:[];
    $detailsArray=[];
    foreach(['name','category'] as $key){
        if(is_scalar($company[$key]??null))$detailsArray[]=(string)$company[$key];
    }
    foreach(['name','description','service','services','operator','brand'] as $key){
        $value=$tags[$key]??null;
        if(is_scalar($value))$detailsArray[]=(string)$value;
        if(is_array($value)){
            foreach(array_slice($value,0,12) as $entry){
                if(is_scalar($entry))$detailsArray[]=(string)$entry;
            }
        }
    }
    $details=implode(' ',array_filter($detailsArray,static fn($value)=>$value!==''));
    $text=mb_strtolower(mb_substr($details,0,2500));
    $text=strtr($text,['á'=>'a','à'=>'a','ã'=>'a','â'=>'a','é'=>'e',
        'ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c']);

    if(preg_match('/\b(instalac|manutenc|assistenc|repar|refrigera|climatiz|aqueced|reforma|montagem|servic|eletric|solar|ar condicionado)\w*/u',$text)){
        $score+=15;
        $evidence[]='Serviço local identificável no cadastro público.';
    }
    $website=trim((string)($company['website']??($tags['website']??'')));
    if($website===''){
        $score+=15;
        $evidence[]='Cadastro sem website informado; verificar oportunidade digital no diagnóstico.';
    }else{
        $score+=5;
        $evidence[]='Website informado; diagnóstico necessário para avaliar melhorias reais.';
    }
    // Gmail is not a negative signal and is never proof of size/ownership.
    $score+=10;
    $evidence[]='Endereço de contato público com formato válido (caixa ainda não confirmada).';
    if(trim((string)($company['phone']??($tags['phone']??'')))!==''){
        $score+=10;
        $evidence[]='Telefone comercial público disponível.';
    }
    if(trim((string)($company['address']??($company['city']??'')))!==''){
        $score+=10;
        $evidence[]='Referência geográfica pública disponível.';
    }
    if($screenScore>=80){
        $score+=10;
        $evidence[]='Boa avaliação preliminar da Peneira.';
    }elseif($screenScore>=65){
        $score+=5;
        $evidence[]='Avaliação inicial da Peneira aprovada, ainda moderada.';
    }

    if(preg_match('/\b(mei|microempresa|empresa familiar|autonomo|proprietario|socio proprietario|negocio local)\b/u',$text)){
        $score+=10;
        $evidence[]='Indício textual de operação independente; porte não confirmado.';
    }
    if(preg_match('/\b(multinacional|franquia|franchise|holding|grupo empresarial|rede nacional|rede de lojas|filiais)\b/u',$text)){
        $score-=25;
        $evidence[]='Sinal de estrutura corporativa; contratação pode exigir mais aprovações.';
    }

    // Use the FREE diagnostic findings already produced before the mailbox
    // validation. A fully functioning audited site is lower priority than
    // a site with actual SEO/conversion gaps; never invent those findings.
    $diagnosis=json_decode((string)($job['diagnosis_result_json']??''),true);
    $audit=is_array($diagnosis['website_audit']??null)?$diagnosis['website_audit']:[];
    if(!empty($audit['has_website']) && !empty($audit['reachable'])
        && isset($audit['quality_score'],$audit['analytics'],$audit['conversion_contact'])){
        $quality=max(0,min(100,(int)$audit['quality_score']));
        if($quality<65){
            $score+=15;
            $evidence[]='Auditoria detectou oportunidades técnicas no website (score abaixo de 65).';
        }elseif($quality>=85 && !empty($audit['analytics']) && !empty($audit['conversion_contact'])){
            $score-=15;
            $evidence[]='Site auditado com boa estrutura e canais de conversão; menor urgência comercial.';
        }
        if(empty($audit['analytics'])){
            $score+=5;
            $evidence[]='Tag de Analytics/Ads não localizada na auditoria pública.';
        }
        if(empty($audit['conversion_contact'])){
            $score+=5;
            $evidence[]='CTA ou contato de conversão não identificado na auditoria pública.';
        }
    }elseif(!empty($audit['has_website']) && empty($audit['reachable'])){
        $score+=5;
        $evidence[]='Site informado não respondeu ao teste no momento da auditoria.';
    }

    $score=max(0,min(100,$score));
    $threshold=80;
    return ['score'=>$score,'eligible'=>$score>=$threshold,
        'evidence'=>array_slice($evidence,0,9),'threshold'=>$threshold];
}

/**
 * Pending provider jobs are polled before new submissions (no new paid check).
 * The remaining candidates are compared by locally computed commercial
 * suitability, not by discovery ID or arrival time.
 */
function adm_prospector_verification_rank_jobs(array $jobs,int $limit): array
{
    foreach($jobs as &$job){
        $job['verification_priority']=adm_prospector_verification_priority($job);
        $previous=json_decode((string)($job['previous_result_json']??''),true);
        $job['verifalia_resuming']=
            is_array($previous)&&($previous['verification_reason']??'')==='verifalia_pending';
    }
    unset($job);
    usort($jobs,static function(array $a,array $b): int{
        $pending=(int)!empty($b['verifalia_resuming'])<=>(int)!empty($a['verifalia_resuming']);
        if($pending!==0)return $pending;
        $score=(int)($b['verification_priority']['score']??0)
            <=>(int)($a['verification_priority']['score']??0);
        return $score!==0?$score:((int)($a['id']??0)<=>(int)($b['id']??0));
    });
    return array_slice($jobs,0,max(1,$limit));
}
