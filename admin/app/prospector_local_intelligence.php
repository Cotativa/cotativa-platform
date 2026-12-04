<?php

declare(strict_types=1);

/**
 * Cotativa Codex Local — deterministic research models. No paid API, Gemini,
 * OpenAI API, background browser, hidden external calls or text generation.
 *
 * This module reuses the Prospector's public OSM/Overture data and optionally
 * the existing guarded website auditor. It explains evidence, uncertainty,
 * and a suggested next commercial action. It does not certify inboxes, infer
 * consent, save CRM leads, or dispatch SMTP.
 */
function adm_prospector_local_model_version(): string
{
    return 'cotativa-local-evidence-v1';
}

function adm_prospector_local_fingerprint(string $segment,array $company): string
{
    return hash('sha256',json_encode([
        adm_prospector_normalize($segment),
        adm_prospector_normalize((string)($company['name']??'')),
        adm_prospector_normalize((string)($company['category']??'')),
        strtolower(trim((string)($company['website']??''))),
    ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'');
}

function adm_prospector_local_terms_match(string $value,array $terms): bool
{
    $value=adm_prospector_normalize(mb_substr($value,0,2200));
    if($value==='')return false;
    foreach($terms as $term){
        $needle=adm_prospector_normalize((string)$term);
        if(strlen($needle)>=3 && str_contains($value,$needle))return true;
    }
    return false;
}

/**
 * Pure decision model: independently test public business tags and up to
 * three homepage fields. A tag-only clue does not prove a business niche;
 * independent website fields must corroborate it. Contradictions are held.
 */
function adm_prospector_local_assess(string $segment,array $company,array $audit=[]): array
{
    $base=adm_prospector_niche_relevance_assess($segment,$company);
    $profile=adm_prospector_niche_relevance_profile($segment);
    $fingerprint=adm_prospector_local_fingerprint($segment,$company);
    $version=adm_prospector_local_model_version();
    $evidence=[];
    $status=(string)$base['status'];
    $confidence='low';
    $reason=(string)$base['reason'];

    if(!$profile){
        return compact('version','fingerprint','status','confidence','reason','evidence')
            +['model'=>'local-decision-rules','website_used'=>false,'recommendation'=>'Revisar nicho não mapeado.'];
    }
    $terms=(array)$profile['positive'];
    $osmtags=is_array($company['tags']??null)?$company['tags']:[];
    $tagMatches=0;
    foreach(['description','service','services','speciality','specialty','craft','shop',
        'office','business','products','trade'] as $field){
        $raw=trim((string)($osmtags[$field]??''));
        if($raw!=='' && adm_prospector_local_terms_match($raw,$terms)){
            $tagMatches++;
            $evidence[]='Cadastro público · '.$field.': '.mb_substr($raw,0,115);
        }
    }

    $websiteUsed=!empty($audit['reachable']);
    $websiteMatches=0;
    $strongWebsiteMatches=0;
    if($websiteUsed){
        foreach(['title'=>'Título do site','h1'=>'H1 do site','meta_description'=>'Descrição do site'] as $field=>$label){
            $value=trim((string)($audit[$field]??''));
            if($value!=='' && adm_prospector_local_terms_match($value,$terms)){
                $websiteMatches++;
                if($field!=='meta_description')$strongWebsiteMatches++;
                $evidence[]=$label.': '.mb_substr($value,0,150);
            }
        }
    }

    if($status==='relevant'){
        $confidence=$websiteMatches>0||$tagMatches>0?'high':'medium';
        $reason='Nicho já identificado na fonte pública; análise local confirmou sinais adicionais quando disponíveis.';
    }elseif($status==='off_topic'){
        // A store may mention refrigeration products on its website without
        // actually supplying the requested professional service. Never
        // promote a contradictory category automatically.
        if($websiteMatches>=2 && $strongWebsiteMatches>=1){
            $status='review';
            $reason='Site menciona o nicho, mas a categoria pública é conflitante; revisão necessária.';
        }
        $confidence='low';
    }elseif($status==='review'){
        if($websiteMatches>=2 && $strongWebsiteMatches>=1){
            $status='relevant';$confidence='high';
            $reason='Título/H1 e outro campo do site corroboram a atividade pesquisada.';
        }elseif($websiteMatches>=1 && $tagMatches>=1){
            $status='relevant';$confidence='medium';
            $reason='Site e atividade pública independente corroboram o nicho.';
        }elseif($tagMatches>=2 && $websiteMatches===0){
            $status='review';$confidence='medium';
            $reason='Há sinais estruturados de atividade, mas falta uma segunda fonte de confirmação.';
        }elseif($websiteMatches>0 || $tagMatches>0){
            $status='review';$confidence='medium';
            $reason='Sinal parcial encontrado; sem evidência independente suficiente para promover.';
        }else{
            $reason='Não foi encontrada evidência pública suficiente para confirmar este nicho.';
        }
    }

    if(!$evidence)$evidence[]='Nome, categoria e metadados existentes insuficientes.';
    if($websiteUsed){
        $technical=(int)($audit['quality_score']??0);
        $evidence[]='Site consultado por auditoria local · qualidade técnica '.$technical.'/100.';
    }
    $recommendation=$status==='relevant'
        ?'Pode entrar na triagem comercial, respeitando verificação do contato e Guardião.'
        :($status==='off_topic'
            ?'Não qualificar para este nicho; preservar apenas no histórico da busca.'
            :'Manter em revisão, sem encaminhamento automático.');

    return [
        'version'=>$version,'fingerprint'=>$fingerprint,'status'=>$status,
        'confidence'=>$confidence,'reason'=>$reason,
        'evidence'=>array_slice($evidence,0,6),
        'model'=>'local-decision-rules',
        'website_used'=>$websiteUsed,
        'website_signals'=>[
            'title'=>mb_substr((string)($audit['title']??''),0,180),
            'h1'=>mb_substr((string)($audit['h1']??''),0,180),
            'meta_description'=>mb_substr((string)($audit['meta_description']??''),0,300),
            'reachable'=>$websiteUsed
        ],
        'recommendation'=>$recommendation,
    ];
}

/** Only retain results generated for exactly this company, search and model. */
function adm_prospector_local_cached_valid(string $segment,array $company): bool
{
    $local=$company['local_intelligence']??null;
    return is_array($local)
        && (string)($local['version']??'')===adm_prospector_local_model_version()
        && (string)($local['fingerprint']??'')===adm_prospector_local_fingerprint($segment,$company)
        && in_array((string)($local['status']??''),['relevant','review','off_topic','not_evaluated'],true);
}

/**
 * Configurable daily shared-host audit budget. These are Cotativa operating
 * limits, NOT HostGator contractual allowances. Inspect cPanel CPU/process
 * charts before raising above the balanced default.
 */
function adm_prospector_local_web_budget(): int
{
    $value=(int)adm_setting('prospector_local_daily_web_budget',60);
    return in_array($value,[30,60,90,120],true)?$value:60;
}

function adm_prospector_local_web_budget_status(): array
{
    $budget=adm_prospector_local_web_budget();
    $dayKey='prospector_local_web_'.date('Ymd');
    $used=max(0,(int)adm_setting($dayKey,0));
    $cooldownUntil=(string)adm_setting('prospector_local_web_cooldown_until','');
    $cooldown=$cooldownUntil!=='' && (strtotime($cooldownUntil)?:0)>time();
    return [
        'limit'=>$budget,'used'=>$used,'remaining'=>max(0,$budget-$used),
        'cooldown'=>$cooldown,'cooldown_until'=>$cooldown?$cooldownUntil:'',
        'mode'=>$budget===30?'conservador':($budget===60?'equilibrado':'avancado'),
    ];
}

function adm_prospector_local_set_web_budget(int $dailyBudget): array
{
    if(!in_array(strtolower((string)(adm_user()['role']??'')),
        ['administrator','admin','superadmin','owner'],true)){
        throw new RuntimeException('Somente administradores podem configurar limites.');
    }
    if(!in_array($dailyBudget,[30,60,90,120],true)){
        throw new RuntimeException('Selecione 30, 60, 90 ou 120 auditorias públicas por dia.');
    }
    $previous=adm_prospector_local_web_budget();
    adm_set_setting('prospector_local_daily_web_budget',$dailyBudget,'int');
    adm_audit('prospector_local_web_budget_updated','prospector_settings','daily_web_budget',[
        'before'=>$previous,'after'=>$dailyBudget,'note'=>'Não é limite oficial de HostGator.'
    ]);
    return adm_prospector_local_web_budget_status();
}

function adm_prospector_local_batch(int $searchId,int $limit=6): array
{
    if(!in_array(strtolower((string)(adm_user()['role']??'')),
        ['administrator','admin','superadmin','owner'],true)){
        throw new RuntimeException('Somente administradores podem executar a inteligência local.');
    }
    if($searchId<1 || !adm_table_exists('prospector_searches')){
        throw new RuntimeException('Busca inexistente ou sem resultados preservados.');
    }

    $db=adm_db();
    $mysql=$db instanceof PDO && (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $lockQuoted=$mysql?$db->quote('cotativa_prospector_local_research_v1'):'';
    $locked=false;
    if($mysql){
        $locked=(int)($db->query('SELECT GET_LOCK('.$lockQuoted.',4)')->fetchColumn()?:0)===1;
        if(!$locked)throw new RuntimeException('Uma análise local já está em andamento. Tente novamente.');
    }

    try{
        $st=$db->prepare('SELECT id,payload_json FROM prospector_searches WHERE id=? LIMIT 1');
        $st->execute([$searchId]);
        $row=$st->fetch();
        if(!$row)throw new RuntimeException('A pesquisa selecionada não foi encontrada.');
        $payload=json_decode((string)$row['payload_json'],true);
        if(!is_array($payload)||!is_array($payload['results']??null)){
            throw new RuntimeException('A pesquisa não preservou empresas para análise.');
        }
        $segment=(string)($payload['segment']??'');
        if(!adm_prospector_niche_relevance_profile($segment)){
            throw new RuntimeException('Este nicho ainda não possui modelo local. Configure regras antes de aprofundar.');
        }

        // Larger cheap local batches; maximum ONE external website per HTTP
        // request avoids long-lived concurrent PHP workers on shared hosting.
        $limit=max(1,min(8,$limit));
        $budgetStatus=adm_prospector_local_web_budget_status();
        $dailyKey='prospector_local_web_'.date('Ymd');
        $used=(int)$budgetStatus['used'];
        $remainingBudget=(int)$budgetStatus['remaining'];
        $webCooldown=(bool)$budgetStatus['cooldown'];
        $maxWebThisRequest=1;
        $webUsed=0;$processed=0;$changes=[];$waitingBudget=0;

        foreach($payload['results'] as $index=>&$company){
            if(!is_array($company))continue;
            if(adm_prospector_local_cached_valid($segment,$company))continue;
            $base=adm_prospector_niche_relevance_assess($segment,$company);
            if((string)$base['status']!=='review')continue;
            if($processed>=$limit)break;

            $audit=[];
            $existing=$company['intelligence']['website_audit']??null;
            if(is_array($existing))$audit=$existing;
            $site=trim((string)($company['website']??''));
            if($site!=='' && !$audit){
                if($remainingBudget<=0 || $webUsed>=$maxWebThisRequest || $webCooldown){
                    $waitingBudget++;
                    continue;
                }
                // A project-wide mutex and reserved daily quota protect shared
                // HostGator resources. No external paid AI/provider is called.
                adm_set_setting($dailyKey,$used+1,'int');
                $used++;$remainingBudget--;$webUsed++;
                try{
                    $audit=adm_prospector_website_audit($company);
                    // Back off after HTTP 429/503; these are external site
                    // rate limits/outages, not proof the whole server is healthy.
                    $http=(int)($audit['http_code']??0);
                    if(in_array($http,[429,503],true)){
                        $cooldownMinutes=$http===429?60:15;
                        $until=date('Y-m-d H:i:s',time()+$cooldownMinutes*60);
                        adm_set_setting('prospector_local_web_cooldown_until',$until);
                        $webCooldown=true;
                        adm_log('PROSPECTOR_LOCAL_SITE_COOLDOWN',[
                            'http'=>$http,'until'=>$until,'search_id'=>$searchId
                        ]);
                    }
                }catch(Throwable $e){
                    $audit=['reachable'=>false,'error'=>'Auditoria pública indisponível.'];
                    adm_log('PROSPECTOR_LOCAL_SITE_AUDIT_ERROR',[
                        'search_id'=>$searchId,'company'=>(string)($company['name']??''),
                        'error'=>mb_substr($e->getMessage(),0,160)
                    ]);
                }
            }
            $result=adm_prospector_local_assess($segment,$company,$audit);
            $result['analyzed_at']=adm_now();
            $company['local_intelligence']=$result;
            $processed++;
            $changes[]=['index'=>$index,'local_intelligence'=>$result];
        }
        unset($company);

        $payload=adm_prospector_niche_relevance_annotate_payload($payload);
        foreach($changes as &$change){
            $change['niche_relevance']=
                (array)($payload['results'][$change['index']]['niche_relevance']??[]);
        }
        unset($change);
        $remaining=0;
        foreach($payload['results'] as $company){
            if(!is_array($company))continue;
            if((string)adm_prospector_niche_relevance_assess($segment,$company)['status']==='review'
                && !adm_prospector_local_cached_valid($segment,$company))$remaining++;
        }

        if($processed>0){
            $json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            if($json===false)throw new RuntimeException('Falha ao armazenar o resultado da inteligência local.');
            $up=$db->prepare('UPDATE prospector_searches SET payload_json=?,updated_at=NOW() WHERE id=?');
            $up->execute([$json,$searchId]);
        }

        adm_audit('prospector_local_intelligence_batch','prospector_search',(string)$searchId,[
            'processed'=>$processed,'remaining'=>$remaining,'homepage_audits'=>$webUsed,
            'model'=>adm_prospector_local_model_version(),
            'outbound_emails_sent'=>0,
        ]);
        return [
            'processed'=>$processed,'remaining'=>$remaining,'changes'=>$changes,
            'summary'=>$payload['relevance_summary']??[],
            'web_used'=>$webUsed,'daily_web_remaining'=>$remainingBudget,
            'daily_web_limit'=>adm_prospector_local_web_budget(),
            'daily_web_used'=>$used,
            'web_cooldown'=>$webCooldown,
            'web_cooldown_until'=>$webCooldown?(string)adm_setting('prospector_local_web_cooldown_until',''):'',
            'waiting_budget'=>$waitingBudget,
            'model'=>adm_prospector_local_model_version(),
            'search_id'=>$searchId
        ];
    }finally{
        if($locked){
            try{$db->query('SELECT RELEASE_LOCK('.$lockQuoted.')');}
            catch(Throwable $e){
                adm_log('PROSPECTOR_LOCAL_UNLOCK_ERROR',['error'=>mb_substr($e->getMessage(),0,160)]);
            }
        }
    }
}
