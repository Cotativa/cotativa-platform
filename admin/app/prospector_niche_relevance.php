<?php

declare(strict_types=1);

/**
 * Deterministic niche-relevance gate for public search results.
 *
 * Commercial score estimates *service fit* for Cotativa. It must NOT be
 * mistaken for niche relevance, mailbox verification or permission to send.
 * Unknown niches remain "not_evaluated": do not claim false precision.
 */
function adm_prospector_niche_relevance_profile(string $segment): ?array
{
    if(trim($segment)==='')return null;
    $n=adm_prospector_normalize($segment);
    $groups=[
        'refrigeracao_climatizacao'=>[
            'triggers'=>['refriger','climatiz','ar condicionado','hvac','camara fria'],
            'positive'=>['refriger','climatiz','ar condicionado','air conditioning',
                'hvac','ar condicionado','camara fria','camara frigor',
                'refrigera','cold room','chiller','resfriamento','frigorific',
                'refrigeraçao','split system'],
            'tags'=>['hvac','refrigeration'],
        ],
        'aquecimento'=>[
            'triggers'=>['aqueced','aquecimento','boiler','gasista','aquecedor'],
            'positive'=>['aqueced','aquecimento','boiler','gasista','agua quente',
                'solar termico','heating','thermal','trocador de calor'],
            'tags'=>['hvac','heating'],
        ],
        'energia_solar'=>[
            'triggers'=>['energia solar','painel solar','fotovolta','placa solar'],
            'positive'=>['energia solar','fotovolta','painel solar','placa solar',
                'solar energy','solar panel','solar installer'],
            'tags'=>['solar_panel_installer','solar_energy'],
        ],
        'odontologia'=>[
            'triggers'=>['dentist','dentista','odontolog','ortodont','endodont'],
            'positive'=>['dentist','dentista','odontolog','ortodont','endodont',
                'implantodont','clinica dentaria','dental'],
            'tags'=>['dentist'],
        ],
        'veterinaria'=>[
            'triggers'=>['veterinar','pet shop','banho e tosa','petshop'],
            'positive'=>['veterinar','pet shop','petshop','banho e tosa','hospital veterinario',
                'veterinary','clinica pet'],
            'tags'=>['veterinary','pet'],
        ],
        'advocacia'=>[
            'triggers'=>['advogad','advocac','escritorio jurid','direito'],
            'positive'=>['advogad','advocac','juridic','escritorio jurid',
                'lawyer','law office','advogado'],
            'tags'=>['lawyer'],
        ],
        'clinicas'=>[
            'triggers'=>['clinica','consultorio','medico','medicina'],
            'positive'=>['clinica','consultorio','medic','odontolog','terapeut',
                'fisioterap','psicolog','saude','healthcare','doctors'],
            'tags'=>['clinic','doctors','hospital'],
        ],
        'pavimentacao'=>[
            'triggers'=>['paviment','asfalto','recape','terraplen'],
            'positive'=>['paviment','asfalto','recape','terraplen','asphalt',
                'paver','base e sub base'],
            'tags'=>['paver'],
        ],
    ];
    foreach($groups as $id=>$group){
        foreach($group['triggers'] as $word){
            if(str_contains($n,adm_prospector_normalize($word))){
                return ['id'=>$id,'positive'=>$group['positive'],'tags'=>$group['tags']];
            }
        }
    }
    return null;
}

function adm_prospector_niche_relevance_assess(string $segment,array $company): array
{
    $profile=adm_prospector_niche_relevance_profile($segment);
    if(!$profile){
        return ['status'=>'not_evaluated','score'=>null,'profile'=>'other',
            'reason'=>'Nicho ainda sem regras de pertinência específicas.'];
    }

    $name=adm_prospector_normalize((string)($company['name']??''));
    $category=adm_prospector_normalize((string)($company['category']??''));
    $tags=is_array($company['tags']??null)?$company['tags']:[];
    $inName=false;$inCategory=false;$inTags=false;
    foreach($profile['positive'] as $needle){
        $needle=adm_prospector_normalize($needle);
        if($needle==='')continue;
        if($name!==''&&str_contains($name,$needle))$inName=true;
        if($category!==''&&str_contains($category,$needle))$inCategory=true;
    }
    foreach(['craft','shop','amenity','office','healthcare','business'] as $key){
        $value=adm_prospector_normalize((string)($tags[$key]??''));
        foreach($profile['tags'] as $needle){
            $needle=adm_prospector_normalize($needle);
            if($needle!=='' && $value!=='' && str_contains($value,$needle))$inTags=true;
        }
    }

    // HVAC: vehicle-only repair must not count as residential/commercial
    // installation. Hybrid/unclear businesses require review, not rejection.
    if($profile['id']==='refrigeracao_climatizacao'){
        $context=$name.' '.$category;
        foreach(['description','services','service','craft','shop'] as $field){
            $context.=' '.adm_prospector_normalize((string)($tags[$field]??''));
        }
        $vehicleWords=['automot','veicul','automovel','auto center','oficina mecanica',
            'ar condicionado de carro','ar condicionado para carro','car air conditioning'];
        $buildingWords=['residencial','predial','comercial','industrial','split',
            'instalacao de ar condicionado','instalacao ar condicionado',
            'vrf','refrigeracao comercial','camara fria','climatizacao de ambientes'];
        $vehicle=false;$building=false;
        foreach($vehicleWords as $word){
            if(str_contains($context,adm_prospector_normalize($word))){$vehicle=true;break;}
        }
        foreach($buildingWords as $word){
            if(str_contains($context,adm_prospector_normalize($word))){$building=true;break;}
        }
        if($vehicle && !$building){
            return ['status'=>'off_topic','score'=>0,'profile'=>$profile['id'],
                'reason'=>'Atividade automotiva identificada sem evidência de climatização predial ou residencial.'];
        }
        if($vehicle && $building){
            return ['status'=>'review','score'=>40,'profile'=>$profile['id'],
                'reason'=>'Serviços automotivos e prediais aparecem juntos; confirmar foco do negócio.'];
        }
    }

    // Explicit category or company-name contradictions, not a generic blacklist
    // of companies without websites. Keep reviewable cases in the search map.
    $unrelated=[
        'hardware store','construction materials','building material',
        'material de construcao','materiais de construcao','ferragens',
        'loja de tintas','paint store','supermercado','supermarket',
        'clothing store','loja de roupas','beauty salon','hairdresser',
        'restaurante','restaurant','pizzaria','lanchonete','grocery store',
    ];
    $negative=false;
    foreach($unrelated as $word){
        $word=adm_prospector_normalize($word);
        if($word!==''&&($category!==''&&str_contains($category,$word)
            || $name!==''&&str_contains($name,$word))){
            $negative=true;break;
        }
    }

    if(($inName||$inCategory||$inTags)&&!$negative){
        return ['status'=>'relevant','score'=>($inName&&($inCategory||$inTags))?100:90,
            'profile'=>$profile['id'],
            'reason'=>'Correspondência identificada no nome, categoria ou atividade pública.'];
    }
    if(($inName||$inCategory||$inTags)&&$negative){
        return ['status'=>'review','score'=>45,'profile'=>$profile['id'],
            'reason'=>'Informações de atividade conflitantes. Revisar antes de qualificar.'];
    }
    if($negative){
        return ['status'=>'off_topic','score'=>0,'profile'=>$profile['id'],
            'reason'=>'Nome ou categoria identifica atividade diferente do nicho pesquisado.'];
    }
    return ['status'=>'review','score'=>25,'profile'=>$profile['id'],
        'reason'=>'A fonte pública não confirma relação com o nicho pesquisado.'];
}

/**
 * Final independent commercial fit veto, even for old approved searches.
 * A search label or broad category is not proof the company sells that product.
 * Ambiguous HVAC + heating hybrids are held only when heating is unsupported.
 * This does not modify historical records or trigger email verification/SMTP.
 */
function adm_prospector_niche_send_gate(string $segment,array $company): array
{
    $profile=adm_prospector_niche_relevance_profile($segment);
    if(!$profile){
        return ['allowed'=>true,'reason'=>'niche_not_configured'];
    }
    $name=adm_prospector_normalize((string)($company['name']??''));
    $tags=is_array($company['tags']??null)?$company['tags']:[];
    $service='';
    foreach(['service','services','description','product','products','craft'] as $field){
        $item=$tags[$field]??null;
        if(is_scalar($item))$service.=' '.(string)$item;
        elseif(is_array($item)){
            foreach(array_slice($item,0,12) as $word){
                if(is_scalar($word))$service.=' '.(string)$word;
            }
        }
    }
    $service=adm_prospector_normalize($service);

    // Specific known false-positive: an "Aquecedor a Gás" search may pull
    // businesses offering only air conditioning or cold refrigeration.
    // Do not allow a search-derived generic category to override explicit
    // company-name evidence, but accept clearly documented hybrid services.
    if($profile['id']==='aquecimento'){
        $cooling=(bool)preg_match('/\b(ar condicionado|refrigeracao|refrigeracao comercial|climatizacao|climatizador|resfriamento|split)\b/',$name);
        $heatingEvidence=(bool)preg_match('/\b(aqueced\w*|aquecimento|boiler|gasista|agua quente|trocador de calor|solar termico|calefacao)\b/',$name.' '.$service);
        if($cooling && !$heatingEvidence){
            return ['allowed'=>false,'reason'=>'niche_conflict_cooling_only',
                'detail'=>'Nome indica ar-condicionado ou refrigeração, mas o cadastro foi classificado como aquecimento; confirmar serviços antes do envio.'];
        }
    }

    $match=adm_prospector_niche_relevance_assess($segment,$company);
    if(($match['status']??'')!=='relevant'){
        return ['allowed'=>false,'reason'=>'niche_evidence_inconclusive',
            'detail'=>'A pertinência do negócio ao nicho não está confirmada; revisar antes de consumir créditos ou enviar proposta.'];
    }
    return ['allowed'=>true,'reason'=>'niche_confirmed'];
}

function adm_prospector_niche_relevance_annotate_payload(array $payload): array
{
    $segment=(string)($payload['segment']??'');
    $profile=adm_prospector_niche_relevance_profile($segment);
    $summary=['relevant'=>0,'review'=>0,'off_topic'=>0,'not_evaluated'=>0];
    if(!is_array($payload['results']??null))return $payload;
    foreach($payload['results'] as &$company){
        if(!is_array($company))continue;
        $relevance=adm_prospector_niche_relevance_assess($segment,$company);
        // A local evidence result is usable only for the exact current
        // company, niche and model version, and only when the initial
        // classification left the business awaiting verification.
        if($relevance['status']==='review'
           && function_exists('adm_prospector_local_cached_valid')
           && adm_prospector_local_cached_valid($segment,$company)){
            $local=$company['local_intelligence'];
            $relevance=[
                'status'=>(string)$local['status'],
                'score'=>$local['status']==='relevant'?85:25,
                'profile'=>(string)$relevance['profile'],
                'reason'=>(string)($local['reason']??'Pesquisa local em revisão.'),
                'confidence'=>(string)($local['confidence']??'low'),
                'engine'=>'cotativa-local-evidence',
            ];
        }
        $company['niche_relevance']=$relevance;
        $summary[(string)$relevance['status']]++;
    }
    unset($company);
    $payload['relevance_summary']=$summary;
    $payload['relevance_profile']=$profile['id']??'other';
    return $payload;
}
