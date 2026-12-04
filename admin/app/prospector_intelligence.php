<?php

declare(strict_types=1);

/**
 * Cotativa Prospector Intelligence v4.26.2
 * Website audit + commercial score + assisted AI diagnosis.
 * No outbound message is sent by this module.
 */

function adm_prospector_category_label(string $raw): string
{
    $raw=trim($raw);
    if($raw==='') return 'Empresa local';
    $n=adm_prospector_normalize($raw);
    $map=[
        'contractor'=>'Instalação e manutenção',
        'general contractor'=>'Construção e serviços',
        'construction company'=>'Construção e serviços',
        'appliance repair service'=>'Assistência técnica',
        'hvac services'=>'Aquecimento e climatização',
        'hvac service'=>'Aquecimento e climatização',
        'hvac supplier'=>'Aquecimento e climatização',
        'water heater installation repair'=>'Aquecedores de água',
        'solar installation'=>'Energia solar',
        'plumbing'=>'Hidráulica',
        'veterinarian'=>'Veterinária',
        'veterinary clinic'=>'Clínica veterinária',
        'animal hospital'=>'Hospital veterinário',
        'pet store'=>'Pet shop',
        'pet groomer'=>'Banho e tosa',
        'restaurant'=>'Restaurante',
        'fast food restaurant'=>'Alimentação',
        'pizza'=>'Pizzaria',
        'dentist'=>'Odontologia',
        'dental clinic'=>'Clínica odontológica',
        'medical clinic'=>'Clínica médica',
        'doctor'=>'Saúde',
        'real estate agent'=>'Imobiliária',
        'real estate services'=>'Imobiliária',
        'accountant'=>'Contabilidade',
        'accounting service'=>'Contabilidade',
        'lawyer'=>'Advocacia',
        'law firm'=>'Advocacia',
        'gym'=>'Academia',
        'fitness center'=>'Academia',
        'hotel'=>'Hotel',
        'guest house'=>'Pousada',
        'inn'=>'Pousada',
        'auto repair'=>'Oficina mecânica',
        'auto repair shop'=>'Oficina mecânica',
        'car repair'=>'Oficina mecânica',
        'car repair shop'=>'Oficina mecânica',
        'auto body shop'=>'Funilaria e pintura',
        'auto body repair'=>'Funilaria e pintura',
        'auto body repair shop'=>'Funilaria e pintura',
        'car body shop'=>'Funilaria e pintura',
        'body shop'=>'Funilaria e pintura',
        'auto dent removal service'=>'Martelinho de ouro',
        'car detailing service'=>'Estética automotiva',
        'auto detailing service'=>'Estética automotiva',
        'car wash'=>'Lava-rápido',
        'auto glass shop'=>'Vidros automotivos',
        'tire shop'=>'Auto center',
        'beauty salon'=>'Salão de beleza',
        'hair salon'=>'Cabeleireiro',
        'barber shop'=>'Barbearia',
        'clothing store'=>'Moda e vestuário',
        'fashion'=>'Moda e vestuário',
    ];
    if(isset($map[$n])) return $map[$n];

    if(strpos($n,'aquec')!==false || strpos($n,'water heater')!==false || strpos($n,'hvac')!==false) return 'Aquecimento e climatização';
    if(strpos($n,'solar')!==false || strpos($n,'fotovolta')!==false) return 'Energia solar';
    if(strpos($n,'pav')!==false || strpos($n,'asfalt')!==false) return 'Pavimentação';
    if(strpos($n,'veterin')!==false) return 'Veterinária';
    if(strpos($n,'auto body')!==false || strpos($n,'car body')!==false || strpos($n,'body shop')!==false) return 'Funilaria e pintura';
    if(strpos($n,'detail')!==false && (strpos($n,'car')!==false || strpos($n,'auto')!==false)) return 'Estética automotiva';
    if(strpos($n,'repair')!==false || strpos($n,'assist')!==false) return 'Assistência técnica';

    $label=str_replace('_',' ',$raw);
    return mb_convert_case($label,MB_CASE_TITLE,'UTF-8');
}

function adm_prospector_category_phrase(string $raw): string
{
    $label=trim(adm_prospector_category_label($raw));
    if($label==='') return 'empresa local';
    return mb_strtolower($label,'UTF-8');
}

function adm_prospector_naturalize_category_copy(string $copy,string $rawCategory): string
{
    $copy=trim($copy);
    $rawCategory=trim($rawCategory);
    if($copy===''||$rawCategory==='') return $copy;
    $natural=adm_prospector_category_phrase($rawCategory);
    if($natural===''||adm_prospector_normalize($natural)===adm_prospector_normalize($rawCategory)) return $copy;
    return preg_replace('/'.preg_quote($rawCategory,'/').'/ui',$natural,$copy)??$copy;
}

function adm_prospector_canonical_name(string $name): string
{
    $n=adm_prospector_normalize($name);
    $n=preg_replace('/\b(?:assistencia tecnica|assistencia|servicos|service|services|empresa|comercio|comercial|ltda|me|eireli|brasil|sp)\b/',' ',$n);
    $n=preg_replace('/\b\d{2,}\b/',' ',$n);
    $n=preg_replace('/\s+/',' ',(string)$n);
    return trim((string)$n);
}

function adm_prospector_distance_km(float $lat1,float $lng1,float $lat2,float $lng2): float
{
    $r=6371.0;
    $p1=deg2rad($lat1);$p2=deg2rad($lat2);
    $dp=deg2rad($lat2-$lat1);$dl=deg2rad($lng2-$lng1);
    $a=sin($dp/2)*sin($dp/2)+cos($p1)*cos($p2)*sin($dl/2)*sin($dl/2);
    return $r*2*atan2(sqrt($a),sqrt(max(0,1-$a)));
}

function adm_prospector_company_fingerprint(array $company): array
{
    $phone=preg_replace('/\D+/','',(string)($company['phone']??''));
    $website=adm_prospector_safe_url((string)($company['website']??''));
    $host=$website!==''?strtolower((string)parse_url($website,PHP_URL_HOST)):'';
    $host=preg_replace('/^www\./','',(string)$host);
    return [
        'phone'=>strlen((string)$phone)>=8?(string)$phone:'',
        'host'=>(string)$host,
        'name'=>adm_prospector_canonical_name((string)($company['name']??'')),
        'lat'=>(float)($company['lat']??0),
        'lng'=>(float)($company['lng']??0),
    ];
}

function adm_prospector_same_company(array $a,array $b): bool
{
    $fa=adm_prospector_company_fingerprint($a);
    $fb=adm_prospector_company_fingerprint($b);
    if($fa['phone']!=='' && $fa['phone']===$fb['phone']) return true;
    if($fa['host']!=='' && $fa['host']===$fb['host']) return true;

    if($fa['name']!=='' && $fb['name']!==''){
        $sameName=$fa['name']===$fb['name'];
        $contains=false;
        if(strlen($fa['name'])>=6 && strlen($fb['name'])>=6){
            $contains=strpos($fa['name'],$fb['name'])!==false || strpos($fb['name'],$fa['name'])!==false;
        }
        if(($sameName||$contains) && $fa['lat'] && $fa['lng'] && $fb['lat'] && $fb['lng']){
            return adm_prospector_distance_km($fa['lat'],$fa['lng'],$fb['lat'],$fb['lng'])<=0.8;
        }
    }
    return false;
}

function adm_prospector_merge_company(array $primary,array $secondary): array
{
    foreach(['phone','email','website','address','city','state','osm_url'] as $field){
        if(empty($primary[$field]) && !empty($secondary[$field])) $primary[$field]=$secondary[$field];
    }
    if(empty($primary['category']) || adm_prospector_normalize((string)$primary['category'])==='empresa local'){
        $primary['category']=$secondary['category']??$primary['category']??'Empresa local';
    }
    $primary['category']=adm_prospector_category_label((string)($primary['category']??''));
    $primary['score']=max((int)($primary['score']??0),(int)($secondary['score']??0));
    $sources=(array)($primary['sources']??[]);
    $sources[]=(string)($primary['source']??'');
    $sources[]=(string)($secondary['source']??'');
    $primary['sources']=array_values(array_unique(array_filter($sources)));
    return $primary;
}

function adm_prospector_dedupe(array $companies): array
{
    $out=[];
    foreach($companies as $company){
        if(!is_array($company)) continue;
        $company['category']=adm_prospector_category_label((string)($company['category']??''));
        $merged=false;
        foreach($out as $i=>$existing){
            if(adm_prospector_same_company($existing,$company)){
                $out[$i]=adm_prospector_merge_company($existing,$company);
                $merged=true;
                break;
            }
        }
        if(!$merged) $out[]=$company;
    }
    return $out;
}

function adm_prospector_site_intelligence_domain(string $website,bool $resolve=true): array
{
    $url=adm_prospector_safe_url($website);
    if($url===''){
        return ['valid'=>false,'status'=>'no_website','url'=>'','host'=>'','reason'=>'Nenhum domínio público foi informado nas fontes consultadas.'];
    }

    $host=strtolower(trim((string)(parse_url($url,PHP_URL_HOST)?:'')));
    $host=preg_replace('/^www\./','',$host);
    if($host===''){
        return ['valid'=>false,'status'=>'invalid','url'=>$url,'host'=>'','reason'=>'O endereço informado não possui um domínio válido.'];
    }

    if(in_array($host,['localhost','localhost.localdomain'],true)||str_ends_with($host,'.local')){
        return ['valid'=>false,'status'=>'blocked','url'=>$url,'host'=>$host,'reason'=>'Hosts locais não podem entrar no Technical Engine.'];
    }
    if(filter_var($host,FILTER_VALIDATE_IP)){
        if(filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)===false){
            return ['valid'=>false,'status'=>'blocked','url'=>$url,'host'=>$host,'reason'=>'IPs privados ou reservados não podem ser analisados.'];
        }
    }elseif(!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i',$host)){
        return ['valid'=>false,'status'=>'invalid','url'=>$url,'host'=>$host,'reason'=>'O endereço não possui um domínio público reconhecível.'];
    }

    if(!$resolve){
        return ['valid'=>true,'status'=>'ready','url'=>$url,'host'=>$host,'reason'=>'Domínio com formato válido; a resolução segura será confirmada somente quando a análise técnica for acionada.'];
    }

    if(!adm_prospector_public_host($host)){
        return ['valid'=>false,'status'=>'unavailable','url'=>$url,'host'=>$host,'reason'=>'O domínio não resolveu para um destino público seguro neste momento.'];
    }

    if(function_exists('adm_site_intelligence_normalize_url')){
        try{
            $normalized=adm_site_intelligence_normalize_url($url);
            return [
                'valid'=>true,
                'status'=>'ready',
                'url'=>(string)($normalized['url']??$url),
                'host'=>(string)($normalized['host']??$host),
                'reason'=>'Domínio público válido para o Cotativa Technical Engine.',
            ];
        }catch(Throwable $e){
            return ['valid'=>false,'status'=>'blocked','url'=>$url,'host'=>$host,'reason'=>$e->getMessage()];
        }
    }

    return ['valid'=>true,'status'=>'ready','url'=>$url,'host'=>$host,'reason'=>'Domínio público válido; Technical Engine ainda não carregado neste contexto.'];
}

function adm_prospector_site_intelligence_recent_cache(string $host): ?array
{
    $host=strtolower(trim($host));
    if($host===''||!adm_table_exists('site_intelligence_scans')) return null;
    $cacheHours=max(1,min(168,(int)adm_setting('site_intelligence_cache_hours',24)));
    try{
        $st=adm_db()->prepare("SELECT * FROM site_intelligence_scans
            WHERE host=? AND mode='prospect' AND status='done'
              AND completed_at>=DATE_SUB(NOW(),INTERVAL ".$cacheHours." HOUR)
            ORDER BY id DESC LIMIT 1");
        $st->execute([$host]);$row=$st->fetch();
        return $row?:null;
    }catch(Throwable){
        return null;
    }
}

function adm_prospector_site_intelligence_depth_policy(int $leadId,array $lead,array $audit,int $commercialScore): array
{
    $website=(string)($audit['final_url']??$lead['website']??'');
    $domain=adm_prospector_site_intelligence_domain($website,false);
    $base=[
        'decision'=>'skip',
        'label'=>'Sem aprofundamento técnico',
        'depth_score'=>0,
        'threshold'=>max(30,min(80,(int)adm_setting('prospector_site_intelligence_depth_threshold',42))),
        'defer_threshold'=>max(10,min(70,(int)adm_setting('prospector_site_intelligence_defer_threshold',28))),
        'commercial_score'=>$commercialScore,
        'audit_quality'=>(int)($audit['quality_score']??0),
        'gap_count'=>0,
        'contactable'=>trim((string)($lead['phone']??''))!==''||trim((string)($lead['email']??''))!=='',
        'host'=>(string)($domain['host']??''),
        'reasons'=>[],
        'signals'=>[],
        'cached_scan_id'=>0,
        'active_scan_id'=>0,
        'can_force'=>(bool)($domain['valid']??false),
        'cost_guard'=>'Nenhum runner técnico foi consumido.',
        'decided_at'=>adm_now(),
    ];

    if(!(bool)adm_setting('prospector_site_intelligence_on_analyze',true)){
        $base['decision']='disabled';
        $base['label']='Aprofundamento automático desativado';
        $base['reasons'][]='A automação técnica do Prospector está desativada nas configurações.';
        $base['can_force']=(bool)($domain['valid']??false);
        return $base;
    }

    if(empty($domain['valid'])){
        $base['decision']='skip';
        $base['label']='Sem domínio elegível';
        $base['reasons'][]=(string)($domain['reason']??'Não há domínio público elegível para aprofundamento.');
        $base['can_force']=false;
        return $base;
    }

    if($leadId>0 && adm_table_exists('prospector_intelligence') && function_exists('adm_site_intelligence_scan_row')){
        try{
            $st=adm_db()->prepare('SELECT site_intelligence_scan_id FROM prospector_intelligence WHERE lead_id=? LIMIT 1');
            $st->execute([$leadId]);$linkedId=(int)($st->fetchColumn()?:0);
            if($linkedId>0){
                $scan=adm_site_intelligence_scan_row($linkedId);
                if($scan && (string)($scan['status']??'')==='runner_waiting'){
                    $base['decision']='restart_required';
                    $base['label']='Reiniciar diagnóstico';
                    $base['active_scan_id']=$linkedId;
                    $base['depth_score']=100;
                    $base['reasons'][]='O GitHub Actions esgotou as tentativas de alocação de runner para este scan.';
                    $base['cost_guard']='A execução anterior está estacionada; reinicie para abrir um novo ciclo limpo sem reutilizar cache.';
                    return $base;
                }
                if($scan && in_array((string)($scan['status']??''),['queued','dispatching','remote_queued','running'],true)){
                    $base['decision']='continue';
                    $base['label']='Continuar diagnóstico em andamento';
                    $base['active_scan_id']=$linkedId;
                    $base['depth_score']=100;
                    $base['reasons'][]='Já existe um scan técnico ativo para este domínio; criar outro desperdiçaria processamento.';
                    $base['cost_guard']='O scan existente será acompanhado sem criar um novo runner.';
                    return $base;
                }
            }
        }catch(Throwable){}
    }

    $cached=adm_prospector_site_intelligence_recent_cache((string)$domain['host']);
    if($cached){
        $base['decision']='reuse';
        $base['label']='Reaproveitar diagnóstico recente';
        $base['cached_scan_id']=(int)($cached['id']??0);
        $base['depth_score']=100;
        $base['reasons'][]='Já existe um diagnóstico Prospect recente para o mesmo domínio.';
        $base['cost_guard']='Cache reutilizado: nenhum novo runner técnico é necessário.';
        return $base;
    }

    if(empty($audit['has_website'])){
        $base['decision']='skip';
        $base['label']='Sem site para aprofundar';
        $base['reasons'][]='A análise comercial não encontrou um site publicado nas fontes consultadas.';
        $base['can_force']=false;
        return $base;
    }

    if(empty($audit['reachable'])){
        $base['decision']='defer';
        $base['label']='Aguardar validação do site';
        $base['depth_score']=20;
        $base['reasons'][]='A auditoria leve não conseguiu acessar o site; acionar o crawler agora teria alta chance de consumir processamento sem gerar diagnóstico útil.';
        $base['cost_guard']='Scan profundo adiado até o domínio responder normalmente.';
        return $base;
    }

    $quality=(int)($audit['quality_score']??0);
    $contactable=(bool)$base['contactable'];
    $depth=0;$reasons=[];$gaps=0;$signals=[];

    if($commercialScore>=85){$depth+=24;$reasons[]='Oportunidade comercial muito quente.';}
    elseif($commercialScore>=70){$depth+=18;$reasons[]='Oportunidade comercial quente.';}
    elseif($commercialScore>=55){$depth+=10;$reasons[]='Oportunidade com potencial comercial.';}
    else{$depth+=3;}

    if($quality<=45){$depth+=28;$reasons[]='A auditoria leve encontrou uma base técnica muito fraca.';}
    elseif($quality<=65){$depth+=22;$reasons[]='A auditoria leve encontrou uma base técnica fraca.';}
    elseif($quality<=80){$depth+=12;$reasons[]='A base técnica é intermediária e pode justificar investigação.';}
    else{$depth+=2;$signals[]='base_tecnica_saudavel';}

    $checks=[
        ['key'=>'https','missing'=>empty($audit['https']),'points'=>8,'reason'=>'HTTPS não foi confirmado na auditoria leve.'],
        ['key'=>'title','missing'=>trim((string)($audit['title']??''))==='','points'=>6,'reason'=>'Título SEO não foi identificado.'],
        ['key'=>'meta','missing'=>trim((string)($audit['meta_description']??''))==='','points'=>5,'reason'=>'Meta description não foi identificada.'],
        ['key'=>'h1','missing'=>trim((string)($audit['h1']??''))==='','points'=>6,'reason'=>'H1 principal não foi identificado.'],
        ['key'=>'canonical','missing'=>empty($audit['canonical']),'points'=>3,'reason'=>'Canonical não foi identificada.'],
        ['key'=>'schema','missing'=>empty($audit['schema']),'points'=>2,'reason'=>'Schema estruturado não foi identificado.'],
        ['key'=>'analytics','missing'=>empty($audit['analytics']),'points'=>7,'reason'=>'Mensuração de Analytics/Ads não foi identificada no HTML.'],
        ['key'=>'conversion','missing'=>empty($audit['conversion_contact']),'points'=>14,'reason'=>'CTA ou canal de conversão forte não foi identificado no HTML.'],
    ];
    foreach($checks as $check){
        if(empty($check['missing'])) continue;
        $gaps++;$depth+=(int)$check['points'];$signals[]=(string)$check['key'];
        if(count($reasons)<5) $reasons[]=(string)$check['reason'];
    }

    if($contactable){$depth+=5;$signals[]='contato_publico';}
    else{$depth-=10;$signals[]='sem_contato_publico';}

    $effectiveThreshold=(int)$base['threshold']+($contactable?0:10);
    $depth=max(0,min(100,$depth));
    $strong=($quality<=65)
        || (!empty($audit['conversion_contact'])===false && $contactable)
        || ($commercialScore>=70 && $gaps>=3);

    if($depth>=$effectiveThreshold || $strong){
        $decision='scan';$label='Aprofundar agora';
        $cost='Os sinais justificam um scan Prospect de até '.max(10,min(100,(int)adm_setting('site_intelligence_prospect_limit',40))).' URLs.';
    }elseif($depth>=(int)$base['defer_threshold']){
        $decision='defer';$label='Aguardar próximo sinal comercial';
        $cost='A análise leve é suficiente por enquanto; o crawler fica preservado para oportunidades mais fortes.';
    }else{
        $decision='light_only';$label='Análise leve suficiente';
        $cost='Os sinais atuais não justificam consumir um runner técnico.';
    }

    $base['decision']=$decision;
    $base['label']=$label;
    $base['depth_score']=$depth;
    $base['gap_count']=$gaps;
    $base['reasons']=array_slice(array_values(array_unique($reasons)),0,5);
    $base['signals']=array_values(array_unique($signals));
    $base['cost_guard']=$cost;
    $base['effective_threshold']=$effectiveThreshold;
    return $base;
}

function adm_prospector_site_intelligence_store_policy(int $leadId,array $policy): void
{
    if($leadId<=0||!adm_table_exists('prospector_intelligence')) return;
    $json=json_encode($policy,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    adm_db()->prepare("UPDATE prospector_intelligence SET
        site_intelligence_policy=?,site_intelligence_policy_score=?,site_intelligence_policy_json=?,
        site_intelligence_policy_decided_at=NOW(),updated_at=NOW()
        WHERE lead_id=?")->execute([
            (string)($policy['decision']??'skip'),
            max(0,min(100,(int)($policy['depth_score']??0))),
            $json?:'{}',
            $leadId
        ]);
}

function adm_prospector_site_intelligence_clear_current(int $leadId): void
{
    if($leadId<=0||!adm_table_exists('prospector_intelligence')) return;
    adm_db()->prepare("UPDATE prospector_intelligence SET
        site_intelligence_scan_id=NULL,site_intelligence_cached=0,site_intelligence_requested_at=NULL,
        site_intelligence_base_score=NULL,site_intelligence_score_adjustment=NULL,
        site_intelligence_summary_json=NULL,site_intelligence_applied_at=NULL,updated_at=NOW()
        WHERE lead_id=?")->execute([$leadId]);
}

function adm_prospector_site_intelligence_summary(int $leadId,?array $row=null): array
{
    $base=[
        'eligible'=>false,'domain_status'=>'unknown','domain_reason'=>'','host'=>'','target_url'=>'',
        'scan_id'=>0,'scan_status'=>'','scan_status_label'=>'','cached'=>false,'score'=>0,'score_available'=>false,'urls'=>0,
        'critical'=>0,'warning'=>0,'requested_at'=>'','completed_at'=>'','open_url'=>'',
        'outcome'=>'pending','policy'=>null,
    ];
    if($leadId<=0) return $base;

    if($row===null && adm_table_exists('prospector_intelligence')){
        try{
            $st=adm_db()->prepare('SELECT * FROM prospector_intelligence WHERE lead_id=? LIMIT 1');
            $st->execute([$leadId]);$row=$st->fetch()?:null;
        }catch(Throwable){}
    }

    $leadWebsite='';
    try{
        $st=adm_db()->prepare('SELECT website FROM prospector_leads WHERE id=? LIMIT 1');
        $st->execute([$leadId]);$leadWebsite=(string)($st->fetchColumn()?:'');
    }catch(Throwable){}

    $domain=adm_prospector_site_intelligence_domain($leadWebsite,false);
    $base['eligible']=(bool)$domain['valid'];
    $base['domain_status']=(string)$domain['status'];
    $base['domain_reason']=(string)$domain['reason'];
    $base['host']=(string)$domain['host'];
    $base['target_url']=(string)$domain['url'];

    $scanId=(int)($row['site_intelligence_scan_id']??0);
    $base['scan_id']=$scanId;
    $base['cached']=!empty($row['site_intelligence_cached']);
    $base['requested_at']=(string)($row['site_intelligence_requested_at']??'');
    $policy=json_decode((string)($row['site_intelligence_policy_json']??''),true);
    if(is_array($policy)&&$policy) $base['policy']=$policy;

    if($scanId>0 && function_exists('adm_site_intelligence_scan_row')){
        $scan=adm_site_intelligence_scan_row($scanId);
        if($scan){
            $status=(string)($scan['status']??'');
            $base['scan_status']=$status;
            $base['scan_status_label']=function_exists('adm_site_intelligence_status_label')
                ?adm_site_intelligence_status_label($status)
                :ucfirst($status);
            $base['outcome']=$status==='unreachable'?'unreachable':($status==='done'?'scored':'pending');
            $base['score_available']=$status==='done';
            $base['score']=(int)($scan['overall_score']??0);
            $base['urls']=(int)($scan['total_urls']??0);
            $base['critical']=(int)($scan['critical_count']??0);
            $base['warning']=(int)($scan['warning_count']??0);
            $base['completed_at']=(string)($scan['completed_at']??'');
            $base['open_url']='/admin/?page=site-intelligence&scan='.$scanId;
        }
    }
    return $base;
}

function adm_prospector_site_intelligence_priority_label(string $key): string
{
    return match($key){
        'headings'=>'Estrutura de conteúdo e SEO',
        'metadata'=>'Metadados e presença orgânica',
        'navigation'=>'Navegação e rastreamento',
        'conversion'=>'Conversão e contato',
        'structure'=>'Estrutura HTML e acessibilidade',
        'delivery'=>'Performance e entrega',
        'security'=>'Segurança técnica',
        'infrastructure'=>'Infraestrutura',
        default=>'Qualidade técnica',
    };
}

function adm_prospector_site_intelligence_overlay(array $scan,array $bundle): array
{
    $display=(array)($bundle['display']??[]);
    $clusters=(array)($bundle['clusters']??[]);
    $actions=(array)($bundle['actions']??[]);

    $health=(int)($display['overall']??$scan['overall_score']??0);
    $critical=(int)($display['critical']??0);
    $warning=(int)($display['warning']??0);
    $quickWins=0;
    foreach($clusters as $cluster) $quickWins+=(int)($cluster['quick_wins']??0);

    $adjustment=0;$reasons=[];
    if($health<=45){$adjustment+=10;$reasons[]='Saúde Digital muito baixa aumenta a oportunidade de melhoria técnica.';}
    elseif($health<=60){$adjustment+=8;$reasons[]='Saúde Digital baixa cria uma oportunidade técnica relevante.';}
    elseif($health<=75){$adjustment+=5;$reasons[]='Saúde Digital intermediária indica espaço concreto para evolução.';}
    elseif($health<=85){$adjustment+=2;$reasons[]='Há espaço técnico moderado para evolução.';}
    elseif($health>=95){$adjustment-=4;$reasons[]='Base técnica muito saudável reduz a oportunidade de venda puramente técnica.';}
    elseif($health>=90){$adjustment-=2;$reasons[]='Base técnica saudável reduz a urgência de uma intervenção técnica.';}

    if($critical>0){
        $inc=min(6,$critical*3);
        $adjustment+=$inc;
        $reasons[]=$critical.' achado'.($critical===1?' crítico':'s críticos').' aumenta'.($critical===1?'':'m').' a prioridade comercial.';
    }

    if($quickWins>0){
        $inc=min(4,$quickWins*2);
        $adjustment+=$inc;
        $reasons[]=$quickWins.' Quick Win'.($quickWins===1?'':'s').' melhora'.($quickWins===1?'':'m').' a relação impacto × esforço.';
    }

    if($warning>=3 && $health<86){
        $inc=min(2,(int)ceil($warning/4));
        $adjustment+=$inc;
        $reasons[]='O volume de alertas reforça a necessidade de uma revisão técnica coordenada.';
    }

    foreach($clusters as $cluster){
        if((string)($cluster['key']??'')==='conversion' && (int)($cluster['priority_rank']??9)<=2){
            $adjustment+=2;
            $reasons[]='Há uma frente de conversão/contato entre as prioridades técnicas.';
            break;
        }
    }

    $adjustment=max(-5,min(15,$adjustment));

    $priorities=[];
    foreach(array_slice($actions,0,3) as $action){
        $key=(string)($action['cluster_key']??'other');
        $priorities[]=[
            'key'=>$key,
            'label'=>adm_prospector_site_intelligence_priority_label($key),
            'title'=>(string)($action['title']??$action['cluster_label']??'Prioridade técnica'),
            'impact'=>(int)($action['impact']??0),
            'effort'=>(int)($action['effort']??0),
            'confidence'=>(string)($action['confidence']??''),
            'quick_wins'=>(int)($action['quick_wins']??0),
            'finding_count'=>(int)($action['finding_count']??0),
            'why'=>(string)($action['why']??''),
        ];
    }

    $talkingPoints=[];
    foreach($priorities as $priority){
        $label=(string)$priority['label'];
        $text=match((string)$priority['key']){
            'conversion'=>'Há pontos nos canais de contato e conversão que merecem revisão.',
            'headings'=>'A estrutura de conteúdo e headings apresenta oportunidades de organização.',
            'metadata'=>'Os metadados e sinais de presença orgânica têm espaço para melhoria.',
            'navigation'=>'Há sinais de navegação ou rastreamento que merecem revisão.',
            'structure'=>'A estrutura HTML apresenta pontos técnicos que podem ser organizados.',
            'delivery'=>'A camada de entrega e recursos apresenta oportunidades de otimização.',
            'security'=>'Há configurações de segurança técnica que merecem validação.',
            'infrastructure'=>'A infraestrutura apresenta sinais que merecem validação antes de qualquer mudança.',
            default=>'O diagnóstico encontrou uma frente técnica relevante para revisão.',
        };
        $talkingPoints[]=['label'=>$label,'text'=>$text];
        if(count($talkingPoints)>=2) break;
    }

    return [
        'applied'=>true,
        'scan_id'=>(int)($scan['id']??0),
        'health_score'=>$health,
        'critical'=>$critical,
        'warning'=>$warning,
        'quick_wins'=>$quickWins,
        'score_adjustment'=>$adjustment,
        'reasons'=>array_slice($reasons,0,5),
        'priorities'=>$priorities,
        'safe_talking_points'=>$talkingPoints,
        'generated_at'=>adm_now(),
    ];
}

function adm_prospector_site_intelligence_apply(int $scanId): array
{
    if($scanId<=0||!adm_table_exists('prospector_intelligence')) return ['updated'=>0,'scan_id'=>$scanId];
    if(!function_exists('adm_site_intelligence_scan_row')||!function_exists('adm_site_intelligence_internal_bundle')) return ['updated'=>0,'scan_id'=>$scanId,'reason'=>'engine_unavailable'];

    $scan=adm_site_intelligence_scan_row($scanId);
    $scanStatus=(string)($scan['status']??'');
    if(!$scan||!in_array($scanStatus,['done','unreachable'],true)) return ['updated'=>0,'scan_id'=>$scanId,'reason'=>'scan_not_done'];

    if($scanStatus==='unreachable'){
        $overlayBase=[
            'applied'=>true,
            'outcome'=>'unreachable',
            'scan_id'=>$scanId,
            'health_score'=>null,
            'critical'=>0,
            'warning'=>0,
            'quick_wins'=>0,
            'score_adjustment'=>0,
            'reasons'=>['O domínio não respondeu ao crawler técnico; nenhum score técnico foi aplicado.'],
            'priorities'=>[],
            'safe_talking_points'=>[[
                'label'=>'Disponibilidade do site',
                'text'=>'O domínio não respondeu ao crawler técnico no momento da análise. Vale validar a disponibilidade antes de qualquer diagnóstico técnico.'
            ]],
            'generated_at'=>adm_now(),
        ];

        $st=adm_db()->prepare('SELECT * FROM prospector_intelligence WHERE site_intelligence_scan_id=?');
        $st->execute([$scanId]);$rows=$st->fetchAll()?:[];
        $updated=0;$leadIds=[];

        foreach($rows as $row){
            $leadId=(int)($row['lead_id']??0);
            if($leadId<=0) continue;
            $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
            $q->execute([$leadId]);$lead=$q->fetch();
            if(!$lead) continue;

            $audit=json_decode((string)($row['website_audit_json']??''),true);
            if(!is_array($audit)) $audit=[];
            $baseScore=adm_prospector_commercial_score($lead,$audit);
            $overlay=$overlayBase;
            $overlay['base_score']=$baseScore;
            $overlay['final_score']=$baseScore;
            $overlay['score_delta']=0;
            $overlay['score_explanation']='O crawler técnico não conseguiu acessar o domínio, então o Score Cotativa permanece baseado apenas nos sinais comerciais e na auditoria leve.';

            $json=json_encode($overlay,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
            adm_db()->prepare("UPDATE prospector_intelligence SET
                site_intelligence_base_score=?,site_intelligence_score_adjustment=0,site_intelligence_summary_json=?,
                site_intelligence_applied_at=NOW(),updated_at=NOW()
                WHERE lead_id=?")->execute([$baseScore,$json?:'{}',$leadId]);
            adm_db()->prepare('UPDATE prospector_leads SET score=?,updated_at=NOW() WHERE id=?')->execute([$baseScore,$leadId]);

            adm_audit('prospector_site_intelligence_unreachable','prospector_lead',(string)$leadId,[
                'scan_id'=>$scanId,'base_score'=>$baseScore,'adjustment'=>0,'final_score'=>$baseScore
            ]);
            $updated++;$leadIds[]=$leadId;
        }

        if($updated>0){
            adm_log('PROSPECTOR_SITE_INTELLIGENCE_UNREACHABLE_APPLIED',[
                'scan_id'=>$scanId,'updated'=>$updated,'lead_ids'=>$leadIds,
            ]);
        }
        return ['updated'=>$updated,'scan_id'=>$scanId,'lead_ids'=>$leadIds,'overlay'=>$overlayBase];
    }

    $bundle=adm_site_intelligence_internal_bundle($scan);
    $overlayBase=adm_prospector_site_intelligence_overlay($scan,$bundle);

    $st=adm_db()->prepare('SELECT * FROM prospector_intelligence WHERE site_intelligence_scan_id=?');
    $st->execute([$scanId]);$rows=$st->fetchAll()?:[];
    $updated=0;$leadIds=[];

    foreach($rows as $row){
        $leadId=(int)($row['lead_id']??0);
        if($leadId<=0) continue;

        $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
        $q->execute([$leadId]);$lead=$q->fetch();
        if(!$lead) continue;

        $audit=json_decode((string)($row['website_audit_json']??''),true);
        if(!is_array($audit)) $audit=[];
        $baseScore=adm_prospector_commercial_score($lead,$audit);
        $adjustment=(int)($overlayBase['score_adjustment']??0);
        $finalScore=max(0,min(100,$baseScore+$adjustment));

        $overlay=$overlayBase;
        $overlay['base_score']=$baseScore;
        $overlay['final_score']=$finalScore;
        $overlay['score_delta']=$finalScore-$baseScore;
        $overlay['score_explanation']='O Score Cotativa mede potencial comercial. Problemas técnicos podem elevar a oportunidade; uma base técnica saudável pode reduzir a urgência técnica sem zerar outros serviços possíveis.';

        $json=json_encode($overlay,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
        adm_db()->prepare("UPDATE prospector_intelligence SET
            site_intelligence_base_score=?,site_intelligence_score_adjustment=?,site_intelligence_summary_json=?,
            site_intelligence_applied_at=NOW(),updated_at=NOW()
            WHERE lead_id=?")->execute([$baseScore,$finalScore-$baseScore,$json?:'{}',$leadId]);
        adm_db()->prepare('UPDATE prospector_leads SET score=?,updated_at=NOW() WHERE id=?')->execute([$finalScore,$leadId]);

        adm_audit('prospector_site_intelligence_score_applied','prospector_lead',(string)$leadId,[
            'scan_id'=>$scanId,
            'base_score'=>$baseScore,
            'adjustment'=>$finalScore-$baseScore,
            'final_score'=>$finalScore,
            'health_score'=>(int)($overlay['health_score']??0),
            'critical'=>(int)($overlay['critical']??0),
            'quick_wins'=>(int)($overlay['quick_wins']??0),
        ]);
        $updated++;$leadIds[]=$leadId;
    }

    if($updated>0){
        adm_log('PROSPECTOR_SITE_INTELLIGENCE_SCORE_UPDATED',[
            'scan_id'=>$scanId,'updated'=>$updated,'lead_ids'=>$leadIds,
        ]);
    }
    return ['updated'=>$updated,'scan_id'=>$scanId,'lead_ids'=>$leadIds,'overlay'=>$overlayBase];
}

function adm_prospector_site_intelligence_bridge(int $leadId,string $website,bool $queue=true,bool $force=false): array
{
    if($leadId<=0) throw new RuntimeException('Oportunidade inválida para o Site Intelligence.');
    $domain=adm_prospector_site_intelligence_domain($website,$queue);

    if(!$queue || empty($domain['valid']) || !function_exists('adm_site_intelligence_queue_scan')){
        return [
            'eligible'=>(bool)$domain['valid'],
            'domain_status'=>(string)$domain['status'],
            'domain_reason'=>(string)$domain['reason'],
            'host'=>(string)$domain['host'],
            'target_url'=>(string)$domain['url'],
            'scan_id'=>0,'scan_status'=>'',
        ];
    }

    try{
        $queued=adm_site_intelligence_queue_scan((string)$domain['url'],'prospect','prospector',$force);
        $scan=(array)($queued['scan']??[]);
        $scanId=(int)($scan['id']??0);
        if($scanId<=0) throw new RuntimeException('O Technical Engine não retornou um diagnóstico válido.');

        adm_db()->prepare("UPDATE prospector_intelligence SET
            site_intelligence_scan_id=?,site_intelligence_cached=?,site_intelligence_requested_at=NOW(),updated_at=NOW()
            WHERE lead_id=?")->execute([$scanId,!empty($queued['cached'])?1:0,$leadId]);

        adm_log('PROSPECTOR_SITE_INTELLIGENCE_LINKED',[
            'lead_id'=>$leadId,
            'scan_id'=>$scanId,
            'host'=>(string)$domain['host'],
            'cached'=>(bool)($queued['cached']??false),
            'queued'=>(bool)($queued['queued']??false),
        ]);

        $summary=adm_prospector_site_intelligence_summary($leadId);
        if(in_array((string)($summary['scan_status']??''),['done','unreachable'],true)){
            try{adm_prospector_site_intelligence_apply($scanId);}catch(Throwable $e){
                adm_log('PROSPECTOR_SITE_INTELLIGENCE_CACHED_APPLY_ERROR',['lead_id'=>$leadId,'scan_id'=>$scanId,'error'=>$e->getMessage()]);
            }
            $summary=adm_prospector_site_intelligence_summary($leadId);
        }
        $summary['worker_awake']=(bool)($queued['worker_awake']??false);
        return $summary;
    }catch(Throwable $e){
        adm_log('PROSPECTOR_SITE_INTELLIGENCE_BRIDGE_ERROR',['lead_id'=>$leadId,'error'=>$e->getMessage()]);
        return [
            'eligible'=>true,
            'domain_status'=>'error',
            'domain_reason'=>'O domínio é válido, mas o scan técnico não pôde ser iniciado agora: '.$e->getMessage(),
            'host'=>(string)$domain['host'],
            'target_url'=>(string)$domain['url'],
            'scan_id'=>0,'scan_status'=>'error',
        ];
    }
}

function adm_prospector_site_intelligence_restart(int $leadId): array
{
    if($leadId<=0) throw new RuntimeException('Oportunidade inválida para reiniciar o diagnóstico técnico.');

    $db=adm_db();
    $st=$db->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
    $st->execute([$leadId]);$lead=$st->fetch();
    if(!$lead) throw new RuntimeException('Oportunidade não encontrada.');

    $intelSt=$db->prepare('SELECT * FROM prospector_intelligence WHERE lead_id=? LIMIT 1');
    $intelSt->execute([$leadId]);$intel=$intelSt->fetch();
    if(!$intel) throw new RuntimeException('Faça a análise comercial antes de reiniciar o diagnóstico técnico.');

    $website=(string)($intel['website_url']??$lead['website']??'');
    $domain=adm_prospector_site_intelligence_domain($website,false);
    if(empty($domain['valid'])) throw new RuntimeException((string)($domain['reason']??'O domínio não está elegível para reinício.'));

    $current=adm_prospector_site_intelligence_summary($leadId,$intel);
    $oldScanId=(int)($current['scan_id']??0);
    $oldStatus=(string)($current['scan_status']??'');

    $existing=json_decode((string)($intel['site_intelligence_policy_json']??''),true);
    if(!is_array($existing)) $existing=[];
    $policy=$existing;
    $policy['automatic_decision']=(string)($existing['automatic_decision']??$existing['decision']??'');
    $policy['decision']='manual';
    $policy['label']='Reinício manual';
    $policy['depth_score']=100;
    $policy['reasons']=array_values(array_unique(array_merge(
        ['O diagnóstico anterior foi encerrado manualmente para iniciar uma execução limpa.'],
        array_map('strval',(array)($existing['reasons']??[]))
    )));
    $policy['cost_guard']='Reinício manual: o scan anterior foi isolado e o novo ciclo não reutiliza cache.';
    $policy['can_force']=false;
    $policy['decided_at']=adm_now();

    if($oldScanId>0&&function_exists('adm_site_intelligence_restart_scan')){
        $restart=adm_site_intelligence_restart_scan($oldScanId,'prospector');
        $newScanId=(int)($restart['new_scan_id']??0);
        if($newScanId<=0) throw new RuntimeException('O novo diagnóstico técnico não foi criado.');

        $db->prepare("UPDATE prospector_intelligence SET
            site_intelligence_scan_id=?,site_intelligence_cached=0,site_intelligence_requested_at=NOW(),
            site_intelligence_base_score=NULL,site_intelligence_score_adjustment=NULL,
            site_intelligence_summary_json=NULL,site_intelligence_applied_at=NULL,updated_at=NOW()
            WHERE lead_id=?")->execute([$newScanId,$leadId]);
        adm_prospector_site_intelligence_store_policy($leadId,$policy);
        $result=adm_prospector_site_intelligence_summary($leadId);
        $result['worker_awake']=(bool)($restart['worker_awake']??false);
    }else{
        adm_prospector_site_intelligence_clear_current($leadId);
        adm_prospector_site_intelligence_store_policy($leadId,$policy);
        $result=adm_prospector_site_intelligence_bridge($leadId,$website,true,true);
        if((int)($result['scan_id']??0)<=0){
            throw new RuntimeException((string)($result['domain_reason']??'O novo diagnóstico técnico não pôde ser iniciado.'));
        }
    }

    $result['restarted_from_scan_id']=$oldScanId;
    $result['restarted_from_status']=$oldStatus;

    adm_audit('prospector_site_intelligence_restarted','prospector_lead',(string)$leadId,[
        'old_scan_id'=>$oldScanId,
        'old_status'=>$oldStatus,
        'new_scan_id'=>(int)($result['scan_id']??0),
        'new_status'=>(string)($result['scan_status']??''),
        'host'=>(string)($domain['host']??''),
    ]);
    adm_log('PROSPECTOR_SITE_INTELLIGENCE_RESTARTED',[
        'lead_id'=>$leadId,'old_scan_id'=>$oldScanId,'old_status'=>$oldStatus,
        'new_scan_id'=>(int)($result['scan_id']??0),'new_status'=>(string)($result['scan_status']??'')
    ]);

    return $result;
}

function adm_prospector_site_intelligence_force(int $leadId): array
{
    if($leadId<=0) throw new RuntimeException('Oportunidade inválida para aprofundamento técnico.');

    $st=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
    $st->execute([$leadId]);$lead=$st->fetch();
    if(!$lead) throw new RuntimeException('Oportunidade não encontrada.');

    $intelSt=adm_db()->prepare('SELECT * FROM prospector_intelligence WHERE lead_id=? LIMIT 1');
    $intelSt->execute([$leadId]);$intel=$intelSt->fetch();
    if(!$intel) throw new RuntimeException('Faça a análise comercial antes de aprofundar o diagnóstico técnico.');

    $current=adm_prospector_site_intelligence_summary($leadId,$intel);
    if(in_array((string)($current['scan_status']??''),['queued','dispatching','remote_queued','running'],true)){
        return $current;
    }

    $website=(string)($intel['website_url']??$lead['website']??'');
    $domain=adm_prospector_site_intelligence_domain($website,false);
    if(empty($domain['valid'])) throw new RuntimeException((string)($domain['reason']??'O domínio não está elegível para aprofundamento.'));

    $existing=json_decode((string)($intel['site_intelligence_policy_json']??''),true);
    if(!is_array($existing)) $existing=[];
    $policy=$existing;
    $policy['automatic_decision']=(string)($existing['automatic_decision']??$existing['decision']??'');
    $policy['decision']='manual';
    $policy['label']='Aprofundamento manual';
    $policy['depth_score']=max((int)($existing['depth_score']??0),100);
    $policy['reasons']=array_values(array_unique(array_merge(
        ['Aprofundamento solicitado manualmente pelo operador do Prospector.'],
        array_map('strval',(array)($existing['reasons']??[]))
    )));
    $policy['cost_guard']='Override manual: o Technical Engine pode consumir um runner se não houver cache recente.';
    $policy['can_force']=false;
    $policy['decided_at']=adm_now();
    adm_prospector_site_intelligence_store_policy($leadId,$policy);

    $result=adm_prospector_site_intelligence_bridge($leadId,$website,true);
    adm_audit('prospector_site_intelligence_forced','prospector_lead',(string)$leadId,[
        'scan_id'=>(int)($result['scan_id']??0),
        'cached'=>(bool)($result['cached']??false),
        'automatic_decision'=>(string)($policy['automatic_decision']??''),
    ]);
    return $result;
}

function adm_prospector_score_label(int $score): string
{
    if($score>=85) return 'Muito quente';
    if($score>=70) return 'Quente';
    if($score>=55) return 'Potencial';
    return 'Monitorar';
}


/**
 * Commercial fit inspired by actual customer types reported by the Cotativa
 * operator: specialised professional practices and established service firms.
 * This is an explicit, inspectable heuristic, NOT a model trained on two
 * clients and NOT a probability of conversion or a mailbox-validity check.
 * It never penalizes a Gmail domain relative to a corporate domain.
 */
function adm_prospector_customer_profile_fit(array $company): array
{
    $label=trim((string)($company['name']??'').' '.(string)($company['category']??''));
    $label=mb_strtolower($label);
    $label=strtr($label,[
        'á'=>'a','à'=>'a','â'=>'a','ã'=>'a','é'=>'e','ê'=>'e',
        'í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c'
    ]);
    $specialist=[
        'clinica','consultorio','odontolog','dentist','medic','fisioterap',
        'psicolog','fonoaudiolog','especialista','dor orofacial','dtm',
        'veterinar','dermatolog','ortodont','ortoped','nutricionista',
        'advocac','escritorio jurid','contabil','arquitet'
    ];
    $service=[
        'climatiz','ar condicionado','hvac','aqueced','refriger',
        'instalac','manutenc','assistencia tecnica','energia solar',
        'fotovoltaic','portoes','portao automatic','engenharia',
        'paviment','impermeabiliz','construc','hidraulic','eletricist',
        'automacao','dedetiz','controle de pragas','limpeza tecnica'
    ];
    $profile='outros';
    foreach($specialist as $term){
        if(str_contains($label,$term)){$profile='profissional_especializado';break;}
    }
    if($profile==='outros'){
        foreach($service as $term){
            if(str_contains($label,$term)){$profile='empresa_de_servicos';break;}
        }
    }
    $score=12;$reasons=[];
    if($profile==='profissional_especializado'){
        $score+=43;$reasons[]='Especialidade profissional identificada';
    }elseif($profile==='empresa_de_servicos'){
        $score+=43;$reasons[]='Serviço técnico/comercial compatível';
    }
    $email=trim((string)($company['email']??''));
    if(filter_var($email,FILTER_VALIDATE_EMAIL)){
        $score+=13;$reasons[]='E-mail comercial publicado (existência não confirmada)';
    }
    if(trim((string)($company['phone']??''))!==''){
        $score+=12;$reasons[]='Canal telefônico informado';
    }
    if(trim((string)($company['website']??''))!==''){
        $score+=8;$reasons[]='Site informado';
    }
    if(trim((string)($company['city']??''))!=='') $score+=5;
    if(trim((string)($company['address']??''))!=='') $score+=5;
    return ['score'=>min(100,$score),'profile'=>$profile,'reasons'=>$reasons];
}

function adm_prospector_commercial_score(array $company,?array $audit=null): int
{
    $score=28;
    $hasPhone=trim((string)($company['phone']??''))!=='';
    $hasEmail=trim((string)($company['email']??''))!=='';
    $hasSite=adm_prospector_safe_url((string)($company['website']??''))!=='';

    if($hasPhone) $score+=20;
    if($hasEmail) $score+=9;
    if(trim((string)($company['address']??''))!=='') $score+=5;
    if(trim((string)($company['category']??''))!=='') $score+=4;

    if(!$hasSite){
        $score+=($hasPhone||$hasEmail)?22:8;
    }else{
        $score+=5;
    }

    $confidence=(float)($company['confidence']??0);
    if($confidence>=0.8) $score+=5;
    elseif($confidence>=0.6) $score+=3;

    if(is_array($audit)){
        $auditHasWebsite=(bool)($audit['has_website']??$hasSite);
        if($auditHasWebsite && empty($audit['reachable'])){
            // Site informado mas indisponível é um sinal adicional.
            // "Sem site" já foi pontuado acima e não pode ser contado novamente como falha de reachability.
            $score+=10;
        }elseif($auditHasWebsite && !empty($audit['reachable'])){
            $quality=(int)($audit['quality_score']??0);
            if($quality<45) $score+=13;
            elseif($quality<65) $score+=8;
            elseif($quality<80) $score+=4;
            else $score+=1;
            if(empty($audit['conversion_contact'])) $score+=4;
            if(empty($audit['analytics'])) $score+=3;
        }
    }

    // Reward a profile resembling proven Cotativa service buyers, without
    // confusing contact richness or technical gaps with actual purchase intent.
    $fit=adm_prospector_customer_profile_fit($company);
    $score=(int)round(($score*0.65)+(((int)$fit['score'])*0.35));
    return max(0,min(100,$score));
}

function adm_prospector_public_host(string $host): bool
{
    $host=strtolower(trim($host,'. '));
    if($host==='' || $host==='localhost' || substr($host,-6)==='.local') return false;
    if(filter_var($host,FILTER_VALIDATE_IP)){
        return filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)!==false;
    }
    $ips=@gethostbynamel($host);
    if(!is_array($ips)||!$ips) return false;
    foreach($ips as $ip){
        if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)===false) return false;
    }
    return true;
}

function adm_prospector_website_fetch(string $website,int $depth=0): array
{
    $url=adm_prospector_safe_url($website);
    if($url==='') return ['reachable'=>false,'url'=>'','error'=>'Site não informado.'];
    $host=(string)parse_url($url,PHP_URL_HOST);
    if(!adm_prospector_public_host($host)) return ['reachable'=>false,'url'=>$url,'error'=>'Host não público ou não resolvido.'];
    if(!function_exists('curl_init')) return ['reachable'=>false,'url'=>$url,'error'=>'cURL indisponível no servidor.'];

    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>7,
        CURLOPT_TIMEOUT=>16,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_HTTPHEADER=>[
            'Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.2',
            'Accept-Language: pt-BR,pt;q=0.9,en;q=0.4',
            'Range: bytes=0-450000',
        ],
        CURLOPT_USERAGENT=>'Cotativa-Prospector/4.26.2 (+https://cotativa.com)',
    ]);
    $body=curl_exec($ch);
    $error=(string)curl_error($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    $final=(string)curl_getinfo($ch,CURLINFO_EFFECTIVE_URL);
    $contentType=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
    $redirect=(string)curl_getinfo($ch,CURLINFO_REDIRECT_URL);
    curl_close($ch);

    if($code>=300 && $code<400 && $redirect!=='' && $depth<2){
        if(strpos($redirect,'//')===0){
            $redirect=(string)parse_url($url,PHP_URL_SCHEME).':'.$redirect;
        }elseif(strpos($redirect,'/')===0){
            $redirect=(string)parse_url($url,PHP_URL_SCHEME).'://'.(string)parse_url($url,PHP_URL_HOST).$redirect;
        }
        $redirect=adm_prospector_safe_url($redirect);
        $redirectHost=$redirect!==''?(string)parse_url($redirect,PHP_URL_HOST):'';
        if($redirect!=='' && adm_prospector_public_host($redirectHost)){
            return adm_prospector_website_fetch($redirect,$depth+1);
        }
        return ['reachable'=>false,'url'=>$url,'http_code'=>$code,'error'=>'Redirecionamento para destino não permitido.'];
    }

    if($body===false || $body===''){
        return ['reachable'=>false,'url'=>$url,'final_url'=>$final,'http_code'=>$code,'error'=>$error!==''?$error:'Sem HTML utilizável.'];
    }
    if($code<200 || $code>=400){
        return ['reachable'=>false,'url'=>$url,'final_url'=>$final,'http_code'=>$code,'error'=>'HTTP '.$code];
    }
    $html=mb_substr((string)$body,0,500000,'8bit');
    return [
        'reachable'=>true,'url'=>$url,'final_url'=>$final!==''?$final:$url,'http_code'=>$code,
        'content_type'=>$contentType,'html'=>$html,
    ];
}

function adm_prospector_meta_content(DOMXPath $xp,string $name): string
{
    $nodes=$xp->query('//meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="'.$name.'"]/@content');
    if($nodes && $nodes->length) return trim((string)$nodes->item(0)->nodeValue);
    return '';
}

function adm_prospector_website_audit(array $company): array
{
    $website=adm_prospector_safe_url((string)($company['website']??''));
    if($website===''){
        return [
            'has_website'=>false,'reachable'=>false,'url'=>'','final_url'=>'','http_code'=>0,
            'https'=>false,'title'=>'','meta_description'=>'','viewport'=>false,'h1'=>'',
            'canonical'=>false,'schema'=>false,'analytics'=>false,'conversion_contact'=>false,
            'quality_score'=>0,'signals'=>['Sem site publicado nas fontes consultadas.'],
        ];
    }

    $fetch=adm_prospector_website_fetch($website);
    if(empty($fetch['reachable'])){
        return [
            'has_website'=>true,'reachable'=>false,'url'=>$website,'final_url'=>(string)($fetch['final_url']??$website),
            'http_code'=>(int)($fetch['http_code']??0),'https'=>strpos($website,'https://')===0,
            'title'=>'','meta_description'=>'','viewport'=>false,'h1'=>'','canonical'=>false,'schema'=>false,
            'analytics'=>false,'conversion_contact'=>false,'quality_score'=>5,
            'signals'=>['Site informado, mas não respondeu à auditoria do Prospector.'],
            'error'=>(string)($fetch['error']??''),
        ];
    }

    $html=(string)($fetch['html']??'');
    $title='';$description='';$viewport=false;$h1='';$canonical=false;$schema=false;
    if(class_exists('DOMDocument')){
        $dom=new DOMDocument();
        $old=libxml_use_internal_errors(true);
        @$dom->loadHTML($html,LIBXML_NOWARNING|LIBXML_NOERROR|LIBXML_NONET);
        libxml_clear_errors();libxml_use_internal_errors($old);
        $xp=new DOMXPath($dom);
        $titles=$xp->query('//title');
        if($titles && $titles->length) $title=trim((string)$titles->item(0)->textContent);
        $description=adm_prospector_meta_content($xp,'description');
        $viewport=adm_prospector_meta_content($xp,'viewport')!=='';
        $h1s=$xp->query('//h1');
        if($h1s && $h1s->length) $h1=trim((string)$h1s->item(0)->textContent);
        $canonicalNodes=$xp->query('//link[translate(@rel,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="canonical"]/@href');
        $canonical=$canonicalNodes && $canonicalNodes->length>0;
        $schemaNodes=$xp->query('//script[contains(translate(@type,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"ld+json")]');
        $schema=$schemaNodes && $schemaNodes->length>0;
    }else{
        if(preg_match('/<title[^>]*>(.*?)<\/title>/is',$html,$m)) $title=trim(strip_tags($m[1]));
        $viewport=stripos($html,'name="viewport"')!==false || stripos($html,"name='viewport'")!==false;
        $schema=stripos($html,'application/ld+json')!==false;
        $canonical=stripos($html,'rel="canonical"')!==false || stripos($html,"rel='canonical'")!==false;
    }

    $lower=mb_strtolower($html,'UTF-8');
    $analytics=strpos($lower,'googletagmanager.com')!==false
        || strpos($lower,'gtag(')!==false
        || strpos($lower,'google-analytics.com')!==false
        || strpos($lower,'connect.facebook.net')!==false;
    $conversion=strpos($lower,'wa.me/')!==false
        || strpos($lower,'api.whatsapp.com')!==false
        || strpos($lower,'whatsapp')!==false
        || strpos($lower,'tel:')!==false
        || strpos($lower,'<form')!==false;

    $final=(string)($fetch['final_url']??$website);
    $https=strpos(strtolower($final),'https://')===0;
    $quality=10;
    if($https)$quality+=15;
    if($title!=='')$quality+=15;
    if($description!=='')$quality+=15;
    if($viewport)$quality+=15;
    if($h1!=='')$quality+=10;
    if($canonical)$quality+=5;
    if($schema)$quality+=5;
    if($conversion)$quality+=10;
    if($analytics)$quality+=5;
    $quality=min(100,$quality);

    $signals=[];
    if(!$https)$signals[]='Site sem HTTPS.';
    if($title==='')$signals[]='Título SEO não identificado.';
    if($description==='')$signals[]='Meta description não identificada.';
    if(!$viewport)$signals[]='Viewport mobile não identificado.';
    if($h1==='')$signals[]='H1 principal não identificado.';
    if(!$canonical)$signals[]='Canonical não identificada.';
    if(!$schema)$signals[]='Schema estruturado não identificado.';
    if(!$analytics)$signals[]='Tag de Analytics/Ads não identificada no HTML.';
    if(!$conversion)$signals[]='CTA claro de contato não identificado.';
    if(!$signals)$signals[]='Site com boa base técnica nos sinais avaliados.';

    return [
        'has_website'=>true,'reachable'=>true,'url'=>$website,'final_url'=>$final,'http_code'=>(int)($fetch['http_code']??200),
        'https'=>$https,'title'=>mb_substr($title,0,180),'meta_description'=>mb_substr($description,0,300),
        'viewport'=>$viewport,'h1'=>mb_substr($h1,0,180),'canonical'=>$canonical,'schema'=>$schema,
        'analytics'=>$analytics,'conversion_contact'=>$conversion,'quality_score'=>$quality,'signals'=>$signals,
    ];
}

function adm_prospector_local_diagnosis(array $company,array $audit,int $score): array
{
    $opportunities=[];
    $services=[];

    if(empty($audit['has_website'])){
        $opportunities[]='Não foi localizado um site público nas fontes consultadas, abrindo oportunidade para estruturar presença digital própria.';
        $services[]='Criação de site';
        $services[]='SEO local';
    }elseif(empty($audit['reachable'])){
        $opportunities[]='O site informado não respondeu à auditoria automática.';
        $services[]='Revisão ou reconstrução do site';
    }else{
        if((int)($audit['quality_score']??0)<65){
            $opportunities[]='A base técnica do site apresenta pontos claros de melhoria.';
            $services[]='Otimização de site e SEO';
        }
        if(empty($audit['analytics'])){
            $opportunities[]='Não foi identificada mensuração de Analytics/Ads no HTML analisado.';
            $services[]='Analytics e conversões';
        }
        if(empty($audit['conversion_contact'])){
            $opportunities[]='Não foi identificado CTA de contato forte no HTML analisado.';
            $services[]='Otimização de conversão';
        }
    }

    if(!empty($company['phone']) || !empty($company['email'])){
        $opportunities[]='Há canal público de contato, facilitando uma abordagem comercial manual.';
    }
    if(!$services) $services=['Google Ads','SEO local','Otimização de conversão'];

    return [
        'summary'=>'Oportunidade '.mb_strtolower(adm_prospector_score_label($score),'UTF-8').' para a Cotativa, considerando presença digital e facilidade de contato.',
        'opportunities'=>array_slice(array_values(array_unique($opportunities)),0,4),
        'recommended_services'=>array_slice(array_values(array_unique($services)),0,4),
        'approach'=>'Abordagem consultiva: apresentar 1 ou 2 pontos objetivos encontrados e oferecer uma análise curta, sem prometer resultado nem fazer disparo em massa.',
        'priority_reason'=>$score>=85?'Prioridade alta pelo conjunto de contato disponível e sinais de oportunidade digital.':'Vale qualificar manualmente antes da proposta.',
        'model'=>'local-rules',
        'fallback'=>true,
    ];
}

function adm_prospector_ai_diagnosis(array $company,array $audit,int $score): array
{
    $fallback=adm_prospector_local_diagnosis($company,$audit,$score);
    if(!function_exists('adm_gemini_request')) return $fallback;

    $context=[
        'empresa'=>[
            'nome'=>(string)($company['name']??''),
            'categoria'=>adm_prospector_category_label((string)($company['category']??'')),
            'cidade'=>(string)($company['city']??''),
            'telefone_publico'=>trim((string)($company['phone']??''))!==''?'sim':'nao',
            'email_publico'=>trim((string)($company['email']??''))!==''?'sim':'nao',
            'site'=>(string)($company['website']??''),
        ],
        'score_cotativa'=>$score,
        'classificacao'=>adm_prospector_score_label($score),
        'auditoria_site'=>[
            'tem_site'=>(bool)($audit['has_website']??false),
            'acessivel'=>(bool)($audit['reachable']??false),
            'qualidade_tecnica'=>(int)($audit['quality_score']??0),
            'https'=>(bool)($audit['https']??false),
            'titulo_seo'=>(string)($audit['title']??''),
            'meta_description'=>(string)($audit['meta_description']??''),
            'mobile_viewport'=>(bool)($audit['viewport']??false),
            'h1'=>(string)($audit['h1']??''),
            'schema'=>(bool)($audit['schema']??false),
            'analytics_detectado'=>(bool)($audit['analytics']??false),
            'cta_contato_detectado'=>(bool)($audit['conversion_contact']??false),
            'sinais'=>(array)($audit['signals']??[]),
        ],
    ];

    $prompt="Você é o analista comercial da Cotativa, agência de tecnologia e marketing digital.\n"
        ."Analise SOMENTE os dados públicos e a auditoria técnica abaixo. Não invente faturamento, tamanho, campanhas, avaliações, tráfego, problemas ou fatos que não estejam nos dados.\n"
        ."Objetivo: decidir se a empresa merece prospecção e quais serviços da Cotativa fazem sentido. Seja curto, específico e em português do Brasil.\n"
        ."A abordagem sugerida deve ser consultiva, individual e sem spam.\n"
        ."REGRAS DE INTERPRETAÇÃO DO SCORE:\n"
        ."- o score Cotativa é composto por vários sinais, incluindo contato público, localização/categoria, presença digital e auditabilidade;\n"
        ."- nunca diga que o score foi causado exclusivamente por um único fator, salvo se isso estiver matematicamente explícito nos dados;\n"
        ."- ausência de site deve ser tratada como oportunidade comercial, não como prova de perda de clientes;\n"
        ."- não afirmar que a falta de site impede clientes, moradores ou buscas sem evidência;\n"
        ."- se houver telefone e e-mail públicos, considerar a facilidade de abordagem como sinal positivo separado da presença digital;\n"
        ."- canal público disponível NÃO prova receptividade, interesse, intenção de compra ou probabilidade de resposta; nunca use expressões como alta receptividade sem evidência de interação real.\n\nDADOS:\n"
        .json_encode($context,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

    $schema=[
        'type'=>'object',
        'properties'=>[
            'summary'=>['type'=>'string'],
            'opportunities'=>['type'=>'array','items'=>['type'=>'string']],
            'recommended_services'=>['type'=>'array','items'=>['type'=>'string']],
            'approach'=>['type'=>'string'],
            'priority_reason'=>['type'=>'string'],
        ],
        'required'=>['summary','opportunities','recommended_services','approach','priority_reason'],
    ];

    $res=adm_gemini_request($prompt,null,null,$schema,900,'prospector_analysis');
    if(empty($res['ok'])) return $fallback;

    $decoded=json_decode((string)($res['detail']??''),true);
    if(!is_array($decoded)) return $fallback;
    foreach(['summary','approach','priority_reason'] as $key){
        if(trim((string)($decoded[$key]??''))==='') return $fallback;
    }
    $decoded['opportunities']=array_slice(array_values(array_filter(array_map('strval',(array)($decoded['opportunities']??[])))),0,4);
    $decoded['recommended_services']=array_slice(array_values(array_filter(array_map('strval',(array)($decoded['recommended_services']??[])))),0,4);
    $decoded['model']=(string)($res['model']??'gemini');
    $decoded['fallback']=false;
    return $decoded;
}

function adm_prospector_intelligence_for_lead(int $leadId): array
{
    if($leadId<=0 || !adm_table_exists('prospector_intelligence')) return [];
    $st=adm_db()->prepare('SELECT * FROM prospector_intelligence WHERE lead_id=? LIMIT 1');
    $st->execute([$leadId]);$row=$st->fetch();
    if(!$row){
        return [
            'website_audit'=>null,
            'analysis'=>null,
            'analyzed_at'=>'',
            'model'=>'',
            'site_intelligence'=>adm_prospector_site_intelligence_summary($leadId,null),
            'technical_overlay'=>null,
        ];
    }
    $audit=json_decode((string)($row['website_audit_json']??''),true);
    $analysis=json_decode((string)($row['ai_analysis_json']??''),true);
    $technical=json_decode((string)($row['site_intelligence_summary_json']??''),true);

    if((!is_array($technical)||!$technical) && (int)($row['site_intelligence_scan_id']??0)>0 && function_exists('adm_site_intelligence_scan_row')){
        $linkedScan=adm_site_intelligence_scan_row((int)$row['site_intelligence_scan_id']);
        if($linkedScan && (string)($linkedScan['status']??'')==='done'){
            try{
                adm_prospector_site_intelligence_apply((int)$row['site_intelligence_scan_id']);
                $st=adm_db()->prepare('SELECT * FROM prospector_intelligence WHERE lead_id=? LIMIT 1');
                $st->execute([$leadId]);$fresh=$st->fetch();
                if($fresh){
                    $row=$fresh;
                    $technical=json_decode((string)($row['site_intelligence_summary_json']??''),true);
                }
            }catch(Throwable $e){
                adm_log('PROSPECTOR_SITE_INTELLIGENCE_LAZY_APPLY_ERROR',['lead_id'=>$leadId,'error'=>$e->getMessage()]);
            }
        }
    }

    return [
        'website_audit'=>(is_array($audit)&&$audit)?$audit:null,
        'analysis'=>(is_array($analysis)&&$analysis)?$analysis:null,
        'analyzed_at'=>(string)($row['analyzed_at']??''),
        'model'=>(string)($row['ai_model']??''),
        'site_intelligence'=>adm_prospector_site_intelligence_summary($leadId,$row),
        'technical_overlay'=>(is_array($technical)&&$technical)?$technical:null,
    ];
}

function adm_prospector_external_safe_points(array $analysis,array $technical=[]): array
{
    $points=[];

    foreach(array_slice((array)($technical['safe_talking_points']??[]),0,2) as $item){
        if(!is_array($item)) continue;
        $text=trim((string)($item['text']??''));
        if($text!=='') $points[]=$text;
    }

    if(!$points){
        foreach(array_slice((array)($analysis['opportunities']??[]),0,2) as $item){
            $text=trim((string)$item);
            if($text==='') continue;
            $text=preg_replace('/\b\d{1,3}\s*\/\s*100\b/u','',$text);
            $text=preg_replace('/\bhttps?:\/\/\S+/iu','',$text);
            $text=preg_replace('/\s{2,}/u',' ',$text);
            $text=trim((string)$text," .\t\n\r\0\x0B");
            if($text!=='') $points[]=$text.'.';
        }
    }

    return array_values(array_unique(array_filter($points)));
}

function adm_prospector_offer_snapshot(): array
{
    return [
        'basic'=>[
            'name'=>'Essencial',
            'label'=>'Básico',
            'price'=>500,
            'price_label'=>'R$ 500 a partir de',
            'positioning'=>'Porta de entrada que pode evoluir conforme a empresa cresce.',
            'items'=>['Site profissional','Domínio incluído','Hospedagem incluída','Estrutura preparada para receber contatos'],
        ],
        'premium'=>[
            'name'=>'Crescimento',
            'label'=>'Premium',
            'price'=>1000,
            'price_label'=>'R$ 1.000 a partir de',
            'positioning'=>'Plano recomendado para combinar presença digital, geração de demanda e evolução contínua.',
        ],
        'top'=>[
            'name'=>'Cotativa 360',
            'label'=>'Top',
            'price'=>null,
            'price_label'=>'Sob medida',
            'positioning'=>'Operação digital integrada construída conforme os objetivos do negócio.',
        ],
        'ads_daily'=>18,
        'ads_label'=>'Google Ads a partir de R$ 18/dia de mídia',
        'services'=>[
            'Criação/Manutenção de Sites',
            'Google Ads',
            'Meta Ads',
            'SEO',
            'Google Perfil da Empresa',
            'Gestão de Redes Sociais',
            'Identidade Visual/Logotipo',
            'Presença Digital',
        ],
        'positioning'=>'A empresa pode começar pequeno e adicionar serviços conforme cresce e o investimento passa a fazer sentido.',
        'proof'=>'A Cotativa trabalha com relações de longo prazo e evolução contínua, com clientes que permanecem conosco por anos.',
    ];
}

function adm_prospector_cotativa_whatsapp_url(array $lead=[]): string
{
    $phone=preg_replace('/\D+/','',(string)adm_setting('phone_e164',''));
    if($phone==='') return '';
    $company=trim((string)($lead['name']??''));
    $message='Olá, Cotativa! Recebi a oportunidade'.($company!==''?' para a '.$company:'').' e gostaria de entender melhor como podemos começar.';
    return 'https://wa.me/'.$phone.'?text='.rawurlencode($message);
}

function adm_prospector_outreach_fallback(array $lead,array $analysis,array $technical=[]): array
{
    $name=trim((string)($lead['name']??''));
    $city=trim((string)($lead['city']??''));
    $category=trim((string)($lead['category']??''));
    $offer=adm_prospector_offer_snapshot();
    $company=$name!==''?$name:'sua empresa';
    $segment=$category!==''?adm_prospector_category_phrase($category):'empresas da sua região';
    $safePoints=adm_prospector_external_safe_points($analysis,$technical);
    $selectionIntro='Selecionamos a '.$company.' para uma análise comercial individual porque ela apareceu entre as empresas de '.$segment.($city!==''?' em '.$city:' da região').' e identificamos potencial para crescer no digital com uma entrada acessível.';
    $personalAnalysis=$safePoints
        ?implode(' ',array_slice($safePoints,0,2))
        :'A leitura inicial indica espaço para fortalecer a presença digital e criar uma estrutura mais preparada para transformar interesse online em novos contatos e pedidos de orçamento.';

    $whatsapp="Olá! Tudo bem? Estava pesquisando ".$segment.($city!==''?' em '.$city:' na região')." e conheci a ".$company.".

"
        ."A Cotativa trabalha com pequenas empresas que querem crescer no digital começando com investimento acessível.

"
        ."Hoje dá para começar com um site profissional a partir de R$ 500, com domínio e hospedagem, e campanhas no Google a partir de R$ 18/dia de mídia.

"
        ."A ideia é começar pequeno, buscar mais procura e orçamentos qualificados e ampliar conforme fizer sentido.

"
        ."Se quiser, posso te mostrar de forma objetiva por onde eu começaria na ".$company.".

"
        ."Cotativa · O meu negócio é vender o seu.";

    $subject='🔥 '.$company.': uma oportunidade para crescer no digital';
    $email="Olá!

Estava pesquisando ".$segment.($city!==''?' em '.$city:' na região')." e conheci a ".$company.".

"
        ."A Cotativa trabalha com pequenas empresas que querem fortalecer a presença digital e crescer com um investimento inicial acessível.

"
        ."Hoje é possível começar com:
"
        ."• Site profissional a partir de R$ 500, com domínio e hospedagem.
"
        ."• Google Ads a partir de R$ 18 por dia de investimento em mídia.

"
        ."A proposta é começar pequeno, acompanhar as oportunidades e os pedidos de orçamento e ampliar o investimento conforme fizer sentido para o negócio.

"
        ."Se quiser, posso te mostrar de forma objetiva por onde eu começaria na ".$company.".

"
        ."Cotativa
O meu negócio é vender o seu.";

    return [
        'whatsapp_message'=>$whatsapp,
        'email_subject'=>$subject,
        'email_body'=>$email,
        'email_intro'=>$selectionIntro,
        'email_analysis'=>$personalAnalysis,
        'proposal_title'=>'Oportunidade Cotativa · '.$company,
        'proposal_body'=>'Plano inicial de crescimento digital com investimento acessível, combinando presença profissional, geração de demanda e evolução mensal conforme os resultados comerciais.',
        'cta'=>'Se quiser, posso te mostrar de forma objetiva por onde eu começaria na '.$company.'.',
        'template'=>'professional_opportunity_v2',
        'offer'=>$offer,
        'model'=>'local-rules',
        'fallback'=>true,
        'technical_safe'=>true,
        'technical_scan_id'=>(int)($technical['scan_id']??0),
        'generated_at'=>adm_now(),
    ];
}

function adm_prospector_prepare_outreach(int $leadId): array
{
    if($leadId<=0) throw new RuntimeException('Oportunidade inválida.');
    $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
    $q->execute([$leadId]);$row=$q->fetch();
    if(!$row) throw new RuntimeException('Oportunidade não encontrada.');

    $lead=adm_prospector_public_lead($row);
    $intel=adm_prospector_intelligence_for_lead($leadId);
    $analysis=is_array($intel['analysis']??null)?$intel['analysis']:[];
    if(!$analysis) throw new RuntimeException('Analise a empresa antes de preparar o contato.');
    $technical=is_array($intel['technical_overlay']??null)?$intel['technical_overlay']:[];
    $audit=is_array($intel['website_audit']??null)?$intel['website_audit']:[];
    $safePoints=adm_prospector_external_safe_points($analysis,$technical);

    $fallback=adm_prospector_outreach_fallback($lead,$analysis,$technical);
    $outreach=$fallback;

    if(function_exists('adm_gemini_request')){
        $offer=adm_prospector_offer_snapshot();
        $context=[
            'empresa'=>[
                'nome'=>(string)($lead['name']??''),
                'categoria'=>adm_prospector_category_label((string)($lead['category']??'')),
                'cidade'=>(string)($lead['city']??''),
            ],
            'servicos_recomendados'=>array_slice(array_values(array_filter(array_map('strval',(array)($analysis['recommended_services']??[])))),0,3),
            'fatos_verificados'=>[
                'pontos_comerciais_seguros'=>$safePoints,
                'site_publico_localizado'=>!empty($audit['has_website']),
                'site_responde'=>!empty($audit['reachable']),
                'telefone_publico'=>trim((string)($lead['phone']??''))!=='',
                'email_publico'=>trim((string)($lead['email']??''))!=='',
            ],
            'oferta_comercial_aprovada'=>$offer,
        ];
        $prompt="Você é o assistente comercial da Cotativa. Use SEMPRE o Template Profissional de Oportunidade da Cotativa.\n"
            ."OBJETIVO: apresentar uma oportunidade de crescimento acessível para uma pequena empresa, com uma primeira impressão humana, personalizada e baseada somente em informações reais encontradas para aquela empresa.\n"
            ."ESTRUTURA OBRIGATÓRIA DA MENSAGEM:\n"
            ."1. no WhatsApp, manter uma abordagem curta e simples;\n"
            ."2. no e-mail, dizer de forma natural que a empresa foi selecionada para uma análise comercial individual porque apareceu na pesquisa do segmento/região e demonstrou potencial de crescimento digital;\n"
            ."3. criar uma leitura personalizada da empresa usando SOMENTE os fatos verificados fornecidos no contexto;\n"
            ."4. explicar que a Cotativa trabalha justamente com pequenas empresas e negócios locais que querem transformar a internet em novos contatos e pedidos de orçamento, ganhar competitividade e começar com investimento controlado;\n"
            ."5. explicar que a ideia é começar pequeno, inclusive com uma etapa mensal enxuta nos serviços recorrentes, para a empresa conhecer o trabalho da Cotativa e, se fizer sentido, continuar ou ampliar;\n"
            ."6. apresentar a lógica das três opções comerciais: Básico/Essencial a partir de R$ 500; Premium/Crescimento a partir de R$ 1.000; Top/Cotativa 360 sob medida. Quando mencionar Google Ads, deixar claro que a mídia pode começar em R$ 18/dia e é separada da gestão quando aplicável;\n"
            ."7. terminar convidando para mostrar objetivamente por onde começar.\n"
            ."REGRAS ABSOLUTAS:\n"
            ."- WhatsApp deve ser curto, escaneável e caber confortavelmente numa tela;\n"
            ."- nunca iniciar com frases artificiais como 'Olá da Cotativa'; prefira 'Olá! Somos da Cotativa.' ou uma saudação natural equivalente;\n"
            ."- no WhatsApp, não mencionar falta de site, H1, SEO ruim, erros, falhas, score, diagnóstico, auditoria, crawler, ferramentas ou qualquer deficiência técnica;\n"
            ."- no e-mail personalizado, pode mencionar fatos neutros e comprovados, como não ter sido localizado um site público ou existirem canais públicos de contato, mas sem tom de crítica;\n"
            ."- não inventar comportamento de mercado, perfil de cliente, urgência, volume de buscas, hábitos da região ou qualquer contexto que não esteja nos fatos verificados fornecidos;\n"
            ."- não criar exemplos como 'moradores', 'empresas da região', 'atendimento rápido' ou equivalentes sem evidência específica;\n"
            ."- nunca despejar jargão técnico, score, nome de ferramenta, crawler, auditoria interna ou detalhes de infraestrutura no e-mail;\n"
            ."- não usar medo, crítica ou tom de correção;\n"
            ."- não prometer quantidade de clientes, faturamento, posição no Google, superar concorrentes ou qualquer resultado garantido; quando falar de concorrência, tratar como objetivo de ganhar espaço e competitividade;\n"
            ."- falar em contatos e pedidos de orçamento reais como objetivo da estratégia, nunca como resultado já garantido;\n"
            ."- não alterar os preços aprovados nem inventar composição fechada de serviços que não esteja definida;\n"
            ."- a possibilidade mensal se refere à forma de começar e experimentar serviços recorrentes; não transformar todos os planos em mensalidades se isso não estiver definido;\n"
            ."- R$ 18/dia deve ser descrito como investimento inicial em mídia;\n"
            ."- linguagem profissional, premium, simples e comercial;\n"
            ."- escrever obrigatoriamente em português do Brasil com acentuação correta; nunca remover acentos de palavras como Olá, São Paulo, negócios, acessível, opções, mídia, gestão, começar, orçamentos e vocês;\n"
            ."- nunca usar palavras internas como aprovado, níveis aprovados, regra, template, score ou política comercial na mensagem ao prospect;\n"
            ."- no WhatsApp, não usar Markdown, asteriscos, sublinhados, crases ou outros marcadores de formatação;\n"
            ."- personalize nome, segmento e cidade, mas preserve a proposta central da Cotativa.\n"
            ."- o assunto do e-mail deve começar com exatamente um emoji 🔥, incluir o nome da empresa e ser curto; prefira formato como '🔥 Empresa: oportunidade de crescimento digital'; nunca use construções como 'presença digital na Cotativa' ou 'presença digital da Cotativa'.\n"
            ."- email_analysis deve ser um único parágrafo natural de 2 a 4 frases; não usar bullets, não copiar literalmente a lista de oportunidades e não escrever como checklist técnico. A análise deve conectar os fatos verificados a uma oportunidade comercial clara, sem inventar contexto.\n"
            ."- evite caixa alta, múltiplos emojis, exclamações repetidas ou linguagem que pareça spam.\n"
            ."- escreva de forma natural em português brasileiro; não use fórmulas artificiais como 'Esperamos que este e-mail o encontre bem'.\n"
            ."- revise concordância, acentuação e espaçamento antes de responder; não use barras invertidas antes de hífens ou bullets.\n"
            ."Crie: 1 WhatsApp curto, 1 assunto de e-mail, 1 abertura personalizada para o e-mail (email_intro), 1 análise personalizada baseada nos fatos verificados (email_analysis), 1 e-mail curto em texto simples que incorpore essa personalização e 1 resumo de proposta inicial.\n\nCONTEXTO:\n"
            .json_encode($context,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

        $schema=[
            'type'=>'object',
            'properties'=>[
                'whatsapp_message'=>['type'=>'string'],
                'email_subject'=>['type'=>'string'],
                'email_body'=>['type'=>'string'],
                'email_intro'=>['type'=>'string'],
                'email_analysis'=>['type'=>'string'],
                'proposal_title'=>['type'=>'string'],
                'proposal_body'=>['type'=>'string'],
                'cta'=>['type'=>'string'],
            ],
            'required'=>['whatsapp_message','email_subject','email_body','email_intro','email_analysis','proposal_title','proposal_body','cta'],
        ];
        $res=adm_gemini_request($prompt,null,null,$schema,1100,'prospector_outreach');
        if(!empty($res['ok'])){
            $decoded=json_decode((string)($res['detail']??''),true);
            if(is_array($decoded)){
                $valid=true;
                foreach(['whatsapp_message','email_subject','email_body','email_intro','email_analysis','proposal_title','proposal_body','cta'] as $key){
                    if(trim((string)($decoded[$key]??''))===''){$valid=false;break;}
                }
                if($valid){
                    foreach(['whatsapp_message','email_subject','email_body','email_intro','email_analysis','proposal_title','proposal_body','cta'] as $copyKey){
                        $decoded[$copyKey]=adm_prospector_external_copy_sanitize((string)$decoded[$copyKey],$copyKey==='whatsapp_message');
                    }
                    $outreach=$decoded;
                    $outreach['model']=(string)($res['model']??'gemini');
                    $outreach['fallback']=false;
                    $outreach['template']='professional_opportunity_v2';
                    $outreach['offer']=adm_prospector_offer_snapshot();
                    $outreach['technical_safe']=!empty($technical['applied']);
                    $outreach['technical_scan_id']=(int)($technical['scan_id']??0);
                    $outreach['generated_at']=adm_now();
                }
            }
        }
    }

    $analysis['outreach']=$outreach;
    adm_db()->prepare('UPDATE prospector_intelligence SET ai_analysis_json=?,updated_at=NOW() WHERE lead_id=?')
        ->execute([json_encode($analysis,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$leadId]);

    adm_audit('prospector_outreach_prepared','prospector_lead',(string)$leadId,[
        'has_phone'=>trim((string)($lead['phone']??''))!=='',
        'has_email'=>trim((string)($lead['email']??''))!=='',
        'model'=>(string)($outreach['model']??'local-rules'),
        'technical_safe'=>!empty($outreach['technical_safe']),
        'technical_scan_id'=>(int)($outreach['technical_scan_id']??0),
        'automatic_send'=>false,
    ]);

    $lead=adm_prospector_public_lead($row);
    $lead['intelligence']['analysis']=$analysis;
    return ['lead'=>$lead,'outreach'=>$outreach];
}

function adm_prospector_client_link_summary(int $leadId,?array $leadRow=null): array
{
    $base=[
        'linked'=>false,'client_id'=>0,'name'=>'','company_name'=>'','url'=>'',
        'converted_at'=>'','sync_status'=>'','sync_error'=>'','origin_scan_id'=>0,
    ];
    if($leadId<=0||!adm_table_exists('prospector_leads')) return $base;

    if($leadRow===null){
        $st=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
        $st->execute([$leadId]);$leadRow=$st->fetch()?:null;
    }
    if(!$leadRow) return $base;

    $base['client_id']=(int)($leadRow['billing_client_id']??0);
    $base['converted_at']=(string)($leadRow['client_converted_at']??'');
    $base['sync_status']=(string)($leadRow['client_sync_status']??'');
    $base['sync_error']=(string)($leadRow['client_sync_error']??'');

    if($base['client_id']>0 && adm_table_exists('billing_clients')){
        $st=adm_db()->prepare('SELECT id,name,company_name,prospector_site_intelligence_scan_id FROM billing_clients WHERE id=? LIMIT 1');
        $st->execute([$base['client_id']]);$client=$st->fetch();
        if($client){
            $base['linked']=true;
            $base['name']=(string)($client['name']??'');
            $base['company_name']=(string)($client['company_name']??'');
            $base['origin_scan_id']=(int)($client['prospector_site_intelligence_scan_id']??0);
            $base['url']='/admin/billing-lab.php?client='.(int)$client['id'];
        }
    }
    return $base;
}

function adm_prospector_client_history_snapshot(array $lead,array $intel,int $clientId): array
{
    $siteIntelligence=is_array($intel['site_intelligence']??null)?$intel['site_intelligence']:[];
    $host=trim((string)($siteIntelligence['host']??''));
    if($host===''){
        $website=trim((string)($lead['website']??''));
        if($website!==''){
            if(!preg_match('~^https?://~i',$website)) $website='https://'.$website;
            $host=strtolower((string)(parse_url($website,PHP_URL_HOST)?:''));
            $host=preg_replace('/^www\./','',$host);
        }
    }

    $scans=[];
    if($host!=='' && adm_table_exists('site_intelligence_scans')){
        $st=adm_db()->prepare("SELECT id,origin,mode,status,overall_score,total_urls,critical_count,warning_count,requested_at,completed_at
            FROM site_intelligence_scans
            WHERE host=? ORDER BY id ASC LIMIT 60");
        $st->execute([$host]);
        foreach($st->fetchAll()?:[] as $scan){
            $scans[]=[
                'id'=>(int)($scan['id']??0),
                'origin'=>(string)($scan['origin']??''),
                'mode'=>(string)($scan['mode']??''),
                'status'=>(string)($scan['status']??''),
                'overall_score'=>(int)($scan['overall_score']??0),
                'total_urls'=>(int)($scan['total_urls']??0),
                'critical'=>(int)($scan['critical_count']??0),
                'warning'=>(int)($scan['warning_count']??0),
                'requested_at'=>(string)($scan['requested_at']??''),
                'completed_at'=>(string)($scan['completed_at']??''),
            ];
        }
    }

    $analysis=is_array($intel['analysis']??null)?$intel['analysis']:[];
    return [
        'schema'=>1,
        'converted_at'=>adm_now(),
        'billing_client_id'=>$clientId,
        'prospector_lead_id'=>(int)($lead['id']??0),
        'lead'=>[
            'name'=>(string)($lead['name']??''),
            'category'=>(string)($lead['category']??''),
            'address'=>(string)($lead['address']??''),
            'city'=>(string)($lead['city']??''),
            'state'=>(string)($lead['state']??''),
            'phone'=>(string)($lead['phone']??''),
            'email'=>(string)($lead['email']??''),
            'website'=>(string)($lead['website']??''),
            'score'=>(int)($lead['score']??0),
            'first_found_at'=>(string)($lead['first_found_at']??''),
            'last_found_at'=>(string)($lead['last_found_at']??''),
            'source'=>(string)($lead['source']??''),
            'source_type'=>(string)($lead['source_type']??''),
            'source_id'=>(string)($lead['source_id']??''),
        ],
        'commercial'=>[
            'analyzed_at'=>(string)($intel['analyzed_at']??''),
            'model'=>(string)($intel['model']??''),
            'summary'=>(string)($analysis['summary']??''),
            'opportunities'=>array_slice(array_values(array_filter(array_map('strval',(array)($analysis['opportunities']??[])))),0,6),
            'recommended_services'=>array_slice(array_values(array_filter(array_map('strval',(array)($analysis['recommended_services']??[])))),0,6),
            'approach'=>(string)($analysis['approach']??''),
            'priority_reason'=>(string)($analysis['priority_reason']??''),
            'outreach'=>is_array($analysis['outreach']??null)?$analysis['outreach']:null,
        ],
        'technical'=>[
            'site_intelligence'=>$siteIntelligence,
            'overlay'=>is_array($intel['technical_overlay']??null)?$intel['technical_overlay']:null,
            'scan_history'=>$scans,
        ],
    ];
}

function adm_prospector_client_find_existing(array $lead): array
{
    if(!adm_table_exists('billing_clients')) return ['client_id'=>0,'match'=>'','ambiguous'=>false];

    $email=trim((string)($lead['email']??''));
    if($email!=='' && filter_var($email,FILTER_VALIDATE_EMAIL)){
        $st=adm_db()->prepare("SELECT id FROM billing_clients WHERE LOWER(COALESCE(email,''))=LOWER(?) ORDER BY active DESC,id ASC LIMIT 3");
        $st->execute([$email]);$ids=array_map('intval',$st->fetchAll(PDO::FETCH_COLUMN)?:[]);
        $ids=array_values(array_unique(array_filter($ids)));
        if(count($ids)===1) return ['client_id'=>$ids[0],'match'=>'email','ambiguous'=>false];
        if(count($ids)>1) return ['client_id'=>0,'match'=>'email','ambiguous'=>true];
    }

    $website=trim((string)($lead['website']??''));
    if($website!==''){
        $variants=[$website,rtrim($website,'/')];
        if(!preg_match('~^https?://~i',$website)){
            $variants[]='https://'.$website;
            $variants[]='http://'.$website;
        }
        $variants=array_values(array_unique(array_filter(array_map('trim',$variants))));
        $ph=implode(',',array_fill(0,count($variants),'?'));
        $st=adm_db()->prepare("SELECT id FROM billing_clients WHERE website IN ($ph) ORDER BY active DESC,id ASC LIMIT 3");
        $st->execute($variants);$ids=array_map('intval',$st->fetchAll(PDO::FETCH_COLUMN)?:[]);
        $ids=array_values(array_unique(array_filter($ids)));
        if(count($ids)===1) return ['client_id'=>$ids[0],'match'=>'website','ambiguous'=>false];
        if(count($ids)>1) return ['client_id'=>0,'match'=>'website','ambiguous'=>true];
    }

    $phone=trim((string)($lead['phone']??''));
    if($phone!==''){
        $st=adm_db()->prepare("SELECT id FROM billing_clients WHERE phone=? OR whatsapp=? ORDER BY active DESC,id ASC LIMIT 3");
        $st->execute([$phone,$phone]);$ids=array_map('intval',$st->fetchAll(PDO::FETCH_COLUMN)?:[]);
        $ids=array_values(array_unique(array_filter($ids)));
        if(count($ids)===1) return ['client_id'=>$ids[0],'match'=>'phone','ambiguous'=>false];
        if(count($ids)>1) return ['client_id'=>0,'match'=>'phone','ambiguous'=>true];
    }

    return ['client_id'=>0,'match'=>'','ambiguous'=>false];
}

function adm_prospector_convert_to_client(int $leadId): array
{
    if($leadId<=0) throw new RuntimeException('Oportunidade inválida para conversão em cliente.');
    if(!adm_table_exists('prospector_leads')||!adm_table_exists('billing_clients')){
        throw new RuntimeException('A carteira de clientes ainda não está disponível.');
    }

    $st=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
    $st->execute([$leadId]);$lead=$st->fetch();
    if(!$lead) throw new RuntimeException('Oportunidade não encontrada.');
    if((string)($lead['status']??'')!=='won') throw new RuntimeException('Marque a oportunidade como Cliente antes de criar o vínculo com o Billing.');

    adm_db()->prepare("UPDATE prospector_leads SET client_sync_status='syncing',client_sync_error=NULL,updated_at=NOW() WHERE id=?")->execute([$leadId]);

    $clientId=(int)($lead['billing_client_id']??0);
    $match='linked';

    if($clientId>0){
        $q=adm_db()->prepare('SELECT id FROM billing_clients WHERE id=? LIMIT 1');
        $q->execute([$clientId]);
        if(!(int)($q->fetchColumn()?:0)) $clientId=0;
    }

    if($clientId<=0){
        $q=adm_db()->prepare('SELECT id FROM billing_clients WHERE prospector_lead_id=? LIMIT 1');
        $q->execute([$leadId]);
        $clientId=(int)($q->fetchColumn()?:0);
        if($clientId>0) $match='prospector_link';
    }

    if($clientId<=0){
        $found=adm_prospector_client_find_existing($lead);
        if(!empty($found['ambiguous'])){
            throw new RuntimeException('Há mais de um cliente compatível no Billing. O vínculo automático foi interrompido para evitar duplicação.');
        }
        $clientId=(int)($found['client_id']??0);
        $match=(string)($found['match']??'');
    }

    $email=trim((string)($lead['email']??''));
    if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL)) $email='';
    $phone=trim((string)($lead['phone']??''));
    $website=trim((string)($lead['website']??''));
    $name=trim((string)($lead['name']??''));
    if($name==='') $name='Cliente originado do Prospector';

    if($clientId<=0){
        $notes='Origem: Prospector Cotativa · histórico comercial e técnico preservado automaticamente.';
        $ins=adm_db()->prepare("INSERT INTO billing_clients
            (name,company_name,document,email,whatsapp,phone,website,responsible_name,notes,active,
             prospector_lead_id,prospector_linked_at,created_at,updated_at)
            VALUES(?,?,NULL,?,?,?,?,NULL,?,1,?,NOW(),NOW(),NOW())");
        $ins->execute([$name,$name,$email?:null,$phone?:null,$phone?:null,$website?:null,$notes,$leadId]);
        $clientId=(int)adm_db()->lastInsertId();
        $match='created';
    }else{
        $q=adm_db()->prepare('SELECT prospector_lead_id FROM billing_clients WHERE id=? LIMIT 1');
        $q->execute([$clientId]);$existingLead=(int)($q->fetchColumn()?:0);
        if($existingLead>0 && $existingLead!==$leadId){
            throw new RuntimeException('Este cliente já está vinculado a outra oportunidade do Prospector.');
        }

        adm_db()->prepare("UPDATE billing_clients SET
            company_name=IF(COALESCE(company_name,'')='',?,company_name),
            email=IF(COALESCE(email,'')='',?,email),
            whatsapp=IF(COALESCE(whatsapp,'')='',?,whatsapp),
            phone=IF(COALESCE(phone,'')='',?,phone),
            website=IF(COALESCE(website,'')='',?,website),
            prospector_lead_id=?,prospector_linked_at=COALESCE(prospector_linked_at,NOW()),
            active=1,updated_at=NOW()
            WHERE id=?")->execute([
                $name,$email?:null,$phone?:null,$phone?:null,$website?:null,$leadId,$clientId
            ]);
    }

    $intel=adm_prospector_intelligence_for_lead($leadId);
    $snapshot=adm_prospector_client_history_snapshot($lead,$intel,$clientId);
    $snapshotJson=json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    $originScan=(int)($intel['site_intelligence']['scan_id']??0);

    adm_db()->prepare("UPDATE billing_clients SET
        prospector_site_intelligence_scan_id=?,prospector_history_json=?,updated_at=NOW()
        WHERE id=?")->execute([$originScan?:null,$snapshotJson?:'{}',$clientId]);

    adm_db()->prepare("UPDATE prospector_leads SET
        billing_client_id=?,client_converted_at=COALESCE(client_converted_at,NOW()),
        client_sync_status='linked',client_sync_error=NULL,client_history_json=?,updated_at=NOW()
        WHERE id=?")->execute([$clientId,$snapshotJson?:'{}',$leadId]);

    adm_audit('prospector_converted_to_billing_client','prospector_lead',(string)$leadId,[
        'billing_client_id'=>$clientId,
        'match'=>$match,
        'origin_scan_id'=>$originScan,
        'scan_history_count'=>count((array)($snapshot['technical']['scan_history']??[])),
    ]);
    adm_log('PROSPECTOR_CLIENT_HISTORY_LINKED',[
        'lead_id'=>$leadId,'billing_client_id'=>$clientId,'match'=>$match,'origin_scan_id'=>$originScan
    ]);

    return [
        'linked'=>true,
        'client_id'=>$clientId,
        'match'=>$match,
        'origin_scan_id'=>$originScan,
        'history'=>$snapshot,
        'url'=>'/admin/billing-lab.php?client='.$clientId,
    ];
}

function adm_prospector_restore_ptbr_accents(string $value): string
{
    $map=[
        'Ola'=>'Olá','ola'=>'olá',
        'Portoes'=>'Portões','portoes'=>'portões',
        'Automaticos'=>'Automáticos','automaticos'=>'automáticos',
        'Assistencia'=>'Assistência','assistencia'=>'assistência',
        'Tecnica'=>'Técnica','tecnica'=>'técnica',
        'Sao Paulo'=>'São Paulo','sao paulo'=>'são paulo',
        'pesquisavamos'=>'pesquisávamos','Pesquisavamos'=>'Pesquisávamos',
        'negocios'=>'negócios','Negocios'=>'Negócios',
        'acessivel'=>'acessível','Acessivel'=>'Acessível',
        'opcoes'=>'opções','Opcoes'=>'Opções',
        'tres'=>'três','Tres'=>'Três',
        'alem'=>'além','Alem'=>'Além',
        'midia'=>'mídia','Midia'=>'Mídia',
        'gestao'=>'gestão','Gestao'=>'Gestão',
        'comecar'=>'começar','Comecar'=>'Começar',
        'orcamentos'=>'orçamentos','Orcamentos'=>'Orçamentos',
        'voces'=>'vocês','Voces'=>'Vocês',
        'tambem'=>'também','Tambem'=>'Também',
        'possivel'=>'possível','Possivel'=>'Possível',
        'presenca'=>'presença','Presenca'=>'Presença',
        'geracao'=>'geração','Geracao'=>'Geração',
        'evolucao'=>'evolução','Evolucao'=>'Evolução',
        'operacoes'=>'operações','Operacoes'=>'Operações',
        'servico'=>'serviço','Servico'=>'Serviço',
        'servicos'=>'serviços','Servicos'=>'Serviços',
        'pagina'=>'página','Pagina'=>'Página',
        'analise'=>'análise','Analise'=>'Análise',
        'proprio'=>'próprio','Proprio'=>'Próprio',
        'propria'=>'própria','Propria'=>'Própria',
        'publico'=>'público','Publico'=>'Público',
        'publica'=>'pública','Publica'=>'Pública',
        'criacao'=>'criação','Criacao'=>'Criação',
        'otimizacao'=>'otimização','Otimizacao'=>'Otimização',
        'conversao'=>'conversão','Conversao'=>'Conversão',
        'configuracao'=>'configuração','Configuracao'=>'Configuração',
        'trafego'=>'tráfego','Trafego'=>'Tráfego',
        'moveis'=>'móveis','Moveis'=>'Móveis',
        'rapido'=>'rápido','Rapido'=>'Rápido',
        'regiao'=>'região','Regiao'=>'Região',
        'publicos'=>'públicos','Publicos'=>'Públicos',
        'publicas'=>'públicas','Publicas'=>'Públicas',
        'solido'=>'sólido','Solido'=>'Sólido',
        'solida'=>'sólida','Solida'=>'Sólida',
        'orcamento'=>'orçamento','Orcamento'=>'Orçamento',
        'basico'=>'básico','Basico'=>'Básico',
        'basica'=>'básica','Basica'=>'Básica',
        'aplicavel'=>'aplicável','Aplicavel'=>'Aplicável',
        'evolucao'=>'evolução','Evolucao'=>'Evolução',
        'implementacao'=>'implementação','Implementacao'=>'Implementação',
        'opcao'=>'opção','Opcao'=>'Opção',
        'comeca'=>'começa','Comeca'=>'Começa',
        'estrategia'=>'estratégia','Estrategia'=>'Estratégia',
        'analitica'=>'analítica','Analitica'=>'Analítica',
        'periodo'=>'período','Periodo'=>'Período',
        'nao'=>'não','Nao'=>'Não',
        'cenario'=>'cenário','Cenario'=>'Cenário',
        'endereco'=>'endereço','Endereco'=>'Endereço',
        'atracao'=>'atração','Atracao'=>'Atração',
        'voce'=>'você','Voce'=>'Você',
        'captacao'=>'captação','Captacao'=>'Captação'
    ];
    foreach($map as $plain=>$accented){
        $value=preg_replace('/(?<![\\p{L}\\p{N}_])'.preg_quote($plain,'/').'(?![\\p{L}\\p{N}_])/u',$accented,$value)??$value;
    }
    return $value;
}

function adm_prospector_external_copy_sanitize(string $value,bool $whatsapp=false): string
{
    $value=adm_prospector_restore_ptbr_accents($value);
    $value=str_replace(
        [
            'três níveis aprovados','Três níveis aprovados','níveis aprovados','Níveis Aprovados','Níveis aprovados',
            'oferta comercial aprovada','Oferta comercial aprovada',
            'amidia','a midia','e e separada','e e separado','A ideia e começar','a ideia e começar',
            'Gostaria de convidarmos vocês para conversarmos','Gostaria de convidarmos vocês',
            'Esperamos que este e-mail o encontre bem.','Esperamos que este email o encontre bem.',
            'Podermos conversar','podermos conversar','Podemo conversar','podemo conversar',
            'Olá da Cotativa.','Olá da Cotativa,','Ola da Cotativa.','Ola da Cotativa,',
            '\\- '
        ],
        [
            'três opções','Três opções','opções','Opções','Opções',
            'oferta comercial','Oferta comercial',
            'a mídia','a mídia','e é separada','e é separado','A ideia é começar','a ideia é começar',
            'Gostaríamos de conversar com vocês','Gostaríamos de conversar com vocês',
            '','',
            'Podemos conversar','podemos conversar','Podemos conversar','podemos conversar',
            'Olá! Somos da Cotativa.','Olá! Somos da Cotativa,','Olá! Somos da Cotativa.','Olá! Somos da Cotativa,',
            '- '
        ],
        $value
    );
    $value=str_replace(
        ['evolução continua','Evolução continua','web e essencial','Web e essencial'],
        ['evolução contínua','Evolução contínua','web é essencial','Web é essencial'],
        $value
    );
    $value=preg_replace("/\n{3,}/u","\n\n",$value)??$value;
    if($whatsapp){
        $value=preg_replace('/[*_~]+/u','',$value)??$value;
        $value=str_replace(chr(96),'',$value);
        $value=str_replace(['\\*','\\_','\\~'],['','',''],$value);
    }
    return trim($value);
}

function adm_prospector_outreach_channel_content(array $lead,array $analysis,array $outreach=[],array $audit=[],array $technical=[]): array
{
    $fallback=adm_prospector_outreach_fallback($lead,$analysis,$technical);
    $wa=trim((string)($outreach['whatsapp_message']??''));
    $subject=trim((string)($outreach['email_subject']??''));
    $emailBody=trim((string)($outreach['email_body']??''));
    $emailIntro=trim((string)($outreach['email_intro']??''));
    $emailAnalysis=trim((string)($outreach['email_analysis']??''));
    $cta=trim((string)($outreach['cta']??''));

    if($wa==='') $wa=(string)$fallback['whatsapp_message'];
    if($subject==='') $subject=(string)$fallback['email_subject'];
    if($emailBody==='') $emailBody=(string)$fallback['email_body'];
    if($emailIntro==='') $emailIntro=(string)($fallback['email_intro']??'');
    if($emailAnalysis==='') $emailAnalysis=(string)($fallback['email_analysis']??'');
    if($cta==='') $cta=(string)$fallback['cta'];

    $wa=adm_prospector_external_copy_sanitize($wa,true);
    $subject=adm_prospector_external_copy_sanitize($subject,false);
    $emailBody=adm_prospector_external_copy_sanitize($emailBody,false);
    $emailIntro=adm_prospector_external_copy_sanitize($emailIntro,false);
    $emailAnalysis=adm_prospector_external_copy_sanitize($emailAnalysis,false);
    $cta=adm_prospector_external_copy_sanitize($cta,false);

    $rawLeadCategory=trim((string)($lead['category']??''));
    $wa=adm_prospector_naturalize_category_copy($wa,$rawLeadCategory);
    $emailBody=adm_prospector_naturalize_category_copy($emailBody,$rawLeadCategory);
    $emailIntro=adm_prospector_naturalize_category_copy($emailIntro,$rawLeadCategory);
    $emailAnalysis=adm_prospector_naturalize_category_copy($emailAnalysis,$rawLeadCategory);
    $cta=adm_prospector_naturalize_category_copy($cta,$rawLeadCategory);

    $companyName=adm_prospector_external_copy_sanitize(trim((string)($lead['name']??'')),false);
    if($companyName==='') $companyName='Empresa';
    if(preg_match('/\\b(?:na|da)\\s+Cotativa\\b/ui',$subject)){
        $subject='🔥 '.$companyName.': oportunidade de crescimento digital';
    }

    $emailAnalysis=preg_replace('/\\s*\\n+\\s*/u',' ',trim($emailAnalysis))??trim($emailAnalysis);
    if(preg_match('/^(?:Desenvolvimento|Implementação|Criação|Otimização|Melhoria)\\b/ui',$emailAnalysis)){
        $hasSite=!empty($audit['has_website']);
        $hasPhone=trim((string)($lead['phone']??''))!=='';
        $hasEmail=trim((string)($lead['email']??''))!=='';
        if(!$hasSite){
            $contactText=($hasPhone||$hasEmail)
                ?' A empresa já possui canais públicos de contato, o que facilita a criação de uma jornada mais direta entre a pesquisa online e o pedido de orçamento.'
                :'';
            $emailAnalysis='Na análise inicial da '.$companyName.', não localizamos um site próprio nas fontes consultadas.'.$contactText.' Isso cria uma oportunidade concreta para estruturar uma presença digital própria, organizar melhor a apresentação dos serviços e abrir um caminho mais preparado para novos contatos vindos da internet.';
        }
    }

    $cotativaWhatsapp=adm_prospector_cotativa_whatsapp_url($lead);
    if($cotativaWhatsapp!=='' && !str_contains($emailBody,'wa.me/')){
        $emailBody.="\n\nFale com a Cotativa no WhatsApp: ".$cotativaWhatsapp;
    }

    return [
        'whatsapp_message'=>mb_substr($wa,0,1200),
        'email_subject'=>mb_substr($subject,0,190),
        'email_body'=>mb_substr($emailBody,0,5000),
        'email_intro'=>mb_substr($emailIntro,0,1600),
        'email_analysis'=>mb_substr($emailAnalysis,0,2200),
        'cta'=>mb_substr($cta,0,500),
        'offer'=>adm_prospector_offer_snapshot(),
        'template'=>'professional_opportunity_v2',
        'technical_safe'=>true,
    ];
}

function adm_prospector_outreach_email_html(array $lead,array $analysis,array $outreach,array $channel,array $audit=[],array $technical=[]): string
{
    $e=static fn(string $v): string => htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $rawName=adm_prospector_external_copy_sanitize((string)($lead['name']??'Empresa'),false);
    $rawCategory=adm_prospector_external_copy_sanitize(adm_prospector_category_phrase((string)($lead['category']??'empresa local')),false);
    $rawCity=adm_prospector_external_copy_sanitize((string)($lead['city']??''),false);
    $name=$e($rawName);
    $category=$e($rawCategory);
    $city=$e($rawCity);
    $cta=$e((string)($channel['cta']??$outreach['cta']??'Se quiser, posso te mostrar de forma objetiva por onde começar.'));
    $fallback=adm_prospector_outreach_fallback($lead,$analysis,$technical);
    $emailIntroRaw=trim((string)($channel['email_intro']??$outreach['email_intro']??$fallback['email_intro']??''));
    $emailAnalysisRaw=trim((string)($channel['email_analysis']??$outreach['email_analysis']??$fallback['email_analysis']??''));
    $emailIntro=nl2br($e(adm_prospector_external_copy_sanitize($emailIntroRaw,false)));
    $emailAnalysis=nl2br($e(adm_prospector_external_copy_sanitize($emailAnalysisRaw,false)));
    $whatsappUrl=adm_prospector_cotativa_whatsapp_url($lead);
    $unsubscribeUrl=function_exists('adm_prospector_unsubscribe_url')?adm_prospector_unsubscribe_url($lead):'';
    $unsubscribeHtml=$unsubscribeUrl!==''?(
        '<div style="margin-top:14px;color:#98A5B3;font-size:10px;line-height:1.55;text-align:center">Se preferir não receber novos contatos comerciais da Cotativa, <a href="'.$e($unsubscribeUrl).'" style="color:#738394;text-decoration:underline">clique aqui para sair da lista</a>.</div>'
    ):'';
    $whatsappButton=$whatsappUrl!==''?(
        '<table role="presentation" cellspacing="0" cellpadding="0" border="0" align="center" style="margin:24px auto 0"><tr><td bgcolor="#25D366" style="border-radius:12px;text-align:center">'
        .'<a href="'.$e($whatsappUrl).'" target="_blank" style="display:inline-block;padding:16px 28px;font-family:Arial,Helvetica,sans-serif;font-size:15px;font-weight:800;line-height:20px;color:#FFFFFF;text-decoration:none">Conversar com a Cotativa no WhatsApp</a>'
        .'</td></tr></table>'
    ):'';
    $intro=$e('A '.$rawName.' entrou no nosso radar enquanto pesquisávamos empresas de '.$rawCategory.($rawCity!==''?' em '.$rawCity:' na região').'.');

    $basic=
        '<table role="presentation" width="100%" height="390" cellspacing="0" cellpadding="0" border="0" style="height:390px;border-collapse:separate;border-spacing:0;border:1px solid #DDE5EC;border-radius:16px;overflow:hidden;background:#FFFFFF">'
        .'<tr><td style="padding:13px 15px;background:#F7F9FB;border-bottom:1px solid #DDE5EC"><div style="font-size:9px;font-weight:900;letter-spacing:.08em;color:#687C8D">BÁSICO</div></td></tr>'
        .'<tr><td height="325" valign="top" style="padding:18px 15px">'
        .'<div style="font-size:16px;font-weight:900;color:#17324C">Essencial</div>'
        .'<div style="margin-top:9px;font-size:28px;font-weight:900;color:#17324C">R$ 500</div>'
        .'<div style="font-size:9px;color:#8A99A7">a partir de</div>'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-top:15px;border-top:1px solid #E8EDF2">'
        .'<tr><td style="padding:10px 0 6px;font-size:11px;color:#536779">✓ Site profissional</td></tr>'
        .'<tr><td style="padding:6px 0;font-size:11px;color:#536779">✓ Domínio incluído</td></tr>'
        .'<tr><td style="padding:6px 0;font-size:11px;color:#536779">✓ Hospedagem incluída</td></tr>'
        .'<tr><td style="padding:6px 0;font-size:11px;color:#536779">✓ Estrutura para receber contatos</td></tr>'
        .'</table>'
        .'<div style="margin-top:14px;padding:9px 10px;border-radius:9px;background:#F2F6FA;font-size:10px;line-height:1.45;color:#607487"><b>Comece aqui.</b><br>Pode evoluir para outros serviços depois.</div>'
        .'</td></tr></table>';

    $premium=
        '<table role="presentation" width="100%" height="390" cellspacing="0" cellpadding="0" border="0" style="height:390px;border-collapse:separate;border-spacing:0;border:2px solid #39D98A;border-radius:16px;overflow:hidden;background:#F9FFFB">'
        .'<tr><td style="padding:13px 15px;background:#EAF8F0;border-bottom:1px solid #CAEAD8">'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr><td><div style="font-size:9px;font-weight:900;letter-spacing:.08em;color:#317552">PREMIUM</div></td><td align="right"><span style="display:inline-block;padding:4px 6px;border-radius:999px;background:#17324C;color:#FFFFFF;font-size:7px;font-weight:900">RECOMENDADO</span></td></tr></table>'
        .'</td></tr>'
        .'<tr><td height="325" valign="top" style="padding:18px 15px">'
        .'<div style="font-size:16px;font-weight:900;color:#18583A">Crescimento</div>'
        .'<div style="margin-top:9px;font-size:28px;font-weight:900;color:#18583A">R$ 1.000</div>'
        .'<div style="font-size:9px;color:#769183">a partir de · pacote de serviços</div>'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-top:15px;border-top:1px solid #D8EADF">'
        .'<tr><td style="padding:10px 0 6px;font-size:11px;color:#526F5D">✓ Estratégia de evolução digital</td></tr>'
        .'<tr><td style="padding:6px 0;font-size:11px;color:#526F5D">✓ Combinação de serviços Cotativa</td></tr>'
        .'<tr><td style="padding:6px 0;font-size:11px;color:#526F5D">✓ Presença + geração de demanda</td></tr>'
        .'<tr><td style="padding:6px 0;font-size:11px;color:#526F5D">✓ Acompanhamento e evolução</td></tr>'
        .'</table>'
        .'<div style="margin-top:14px;padding:9px 10px;border-radius:9px;background:#EAF8F0;font-size:10px;line-height:1.45;color:#3C6B50"><b>Mais equilíbrio.</b><br>Ideal para quem quer crescer com uma estrutura mais completa.</div>'
        .'</td></tr></table>';

    $top=
        '<table role="presentation" width="100%" height="390" cellspacing="0" cellpadding="0" border="0" style="height:390px;border-collapse:separate;border-spacing:0;border:1px solid #223F59;border-radius:16px;overflow:hidden;background:#10283D">'
        .'<tr><td style="padding:13px 15px;background:#0C2133;border-bottom:1px solid #29475F"><div style="font-size:9px;font-weight:900;letter-spacing:.08em;color:#71DAA1">TOP</div></td></tr>'
        .'<tr><td height="325" valign="top" style="padding:18px 15px">'
        .'<div style="font-size:16px;font-weight:900;color:#FFFFFF">Cotativa 360</div>'
        .'<div style="margin-top:9px;font-size:23px;font-weight:900;color:#FFFFFF">Sob medida</div>'
        .'<div style="font-size:9px;color:#8FDDB7">operação digital integrada</div>'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-top:15px;border-top:1px solid #29475F">'
        .'<tr><td style="padding:10px 0 6px;font-size:11px;color:#C4D5E2">✓ Estratégia multicanal</td></tr>'
        .'<tr><td style="padding:6px 0;font-size:11px;color:#C4D5E2">✓ Serviços integrados</td></tr>'
        .'<tr><td style="padding:6px 0;font-size:11px;color:#C4D5E2">✓ Prioridades contínuas</td></tr>'
        .'<tr><td style="padding:6px 0;font-size:11px;color:#C4D5E2">✓ Evolução acompanhada</td></tr>'
        .'</table>'
        .'<div style="margin-top:14px;padding:9px 10px;border-radius:9px;background:#16344D;font-size:10px;line-height:1.45;color:#BED2E1"><b>Para acelerar.</b><br>Estrutura desenhada conforme os objetivos do negócio.</div>'
        .'</td></tr></table>';

    $services=
        '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-top:10px;border-collapse:separate;border-spacing:0;border:1px solid #DCE6ED;border-radius:14px;overflow:hidden">'
        .'<tr><td width="50%" style="padding:13px 16px;background:#F7F9FB;border-right:1px solid #DCE6ED;border-bottom:1px solid #DCE6ED;font-size:11px;color:#526779">✓ Criação / manutenção de sites</td><td width="50%" style="padding:13px 16px;background:#F7F9FB;border-bottom:1px solid #DCE6ED;font-size:11px;color:#526779">✓ Google Ads</td></tr>'
        .'<tr><td style="padding:13px 16px;border-right:1px solid #DCE6ED;border-bottom:1px solid #DCE6ED;font-size:11px;color:#526779">✓ Meta Ads</td><td style="padding:13px 16px;border-bottom:1px solid #DCE6ED;font-size:11px;color:#526779">✓ SEO</td></tr>'
        .'<tr><td style="padding:13px 16px;background:#F7F9FB;border-right:1px solid #DCE6ED;border-bottom:1px solid #DCE6ED;font-size:11px;color:#526779">✓ Google Perfil da Empresa</td><td style="padding:13px 16px;background:#F7F9FB;border-bottom:1px solid #DCE6ED;font-size:11px;color:#526779">✓ Gestão de Redes Sociais</td></tr>'
        .'<tr><td style="padding:13px 16px;border-right:1px solid #DCE6ED;font-size:11px;color:#526779">✓ Identidade Visual / Logotipo</td><td style="padding:13px 16px;font-size:11px;color:#526779">✓ Presença Digital</td></tr>'
        .'</table>';

    return '<!doctype html><html><body style="margin:0;padding:0;background:#EEF3F6;font-family:Arial,Helvetica,sans-serif;color:#17324C">'
        .'<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent">Uma proposta acessível para a '.$name.' começar e evoluir no digital.</div>'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr><td align="center" style="padding:30px 12px">'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:780px;background:#FFFFFF;border:1px solid #DCE5EC;border-radius:22px;overflow:hidden">'
        .'<tr><td style="padding:28px 32px;background:#071A2B;border-bottom:4px solid #39D98A">'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr><td><div style="font-size:25px;font-weight:900;letter-spacing:.14em;color:#FFFFFF">COTATIVA<span style="color:#39D98A">.</span></div><div style="margin-top:5px;color:#8FDDB7;font-size:10px;font-weight:700;letter-spacing:.12em">TECNOLOGIA PARA NEGÓCIOS</div></td><td align="right"><div style="font-size:9px;font-weight:900;letter-spacing:.09em;color:#90A9BC">PROPOSTA INICIAL</div><div style="margin-top:4px;font-size:12px;font-weight:700;color:#FFFFFF">'.$name.'</div></td></tr></table>'
        .'</td></tr>'
        .'<tr><td style="padding:32px">'
        .'<div style="display:inline-block;padding:6px 10px;border-radius:999px;background:#E9F8F0;color:#207A4D;font-size:9px;font-weight:900;letter-spacing:.09em">OPORTUNIDADE COTATIVA</div>'
        .'<h1 style="margin:13px 0 8px;font-size:27px;line-height:1.16;color:#14273A">Selecionamos a '.$name.' porque enxergamos potencial para crescer no digital.</h1>'
        .'<p style="margin:14px 0 0;color:#536779;font-size:14px;line-height:1.7">'.$emailIntro.'</p>'
        .'<div style="margin-top:20px;padding:18px 20px;border:1px solid #D7E6DF;border-left:5px solid #39D98A;border-radius:14px;background:#F7FCF9">'
        .'<div style="font-size:9px;font-weight:900;letter-spacing:.10em;color:#28724C">LEITURA PERSONALIZADA DA COTATIVA</div>'
        .'<div style="margin-top:9px;color:#38566A;font-size:13px;line-height:1.7">'.$emailAnalysis.'</div>'
        .'<div style="margin-top:10px;color:#789087;font-size:9px;line-height:1.5">Leitura preparada a partir das informações públicas e sinais reais identificados para esta empresa.</div>'
        .'</div>'
        .'<div style="margin-top:22px;padding:19px 20px;border:1px solid #DCE6ED;border-radius:14px;background:#FFFFFF">'
        .'<div style="font-size:9px;font-weight:900;letter-spacing:.10em;color:#687B8C">COMO A COTATIVA TRABALHA</div>'
        .'<p style="margin:9px 0 0;color:#536779;font-size:13px;line-height:1.7">A Cotativa trabalha justamente com pequenas empresas e negócios locais que querem transformar a internet em novos contatos e pedidos de orçamento, ganhar espaço diante dos concorrentes e começar com um investimento inicial controlado.</p>'
        .'<p style="margin:9px 0 0;color:#536779;font-size:13px;line-height:1.7">A proposta é começar com uma estrutura enxuta. Nos serviços recorrentes, podemos iniciar em formato mensal para a empresa conhecer nosso trabalho na prática; fazendo sentido para o negócio, a parceria pode continuar e ser ampliada gradualmente.</p>'
        .'</div>'
        .'<div style="margin-top:24px;font-size:11px;font-weight:900;letter-spacing:.08em;color:#687B8C">PLANOS DE ENTRADA</div>'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-top:10px"><tr>'
        .'<td width="33.33%" valign="top" style="padding-right:5px">'.$basic.'</td>'
        .'<td width="33.33%" valign="top" style="padding:0 5px">'.$premium.'</td>'
        .'<td width="33.33%" valign="top" style="padding-left:5px">'.$top.'</td>'
        .'</tr></table>'
        .'<div style="margin-top:25px;font-size:11px;font-weight:900;letter-spacing:.08em;color:#687B8C">SERVIÇOS QUE A COTATIVA PODE ACOPLAR CONFORME A EVOLUÇÃO</div>'
        .$services
        .'<div style="margin-top:22px;padding:18px 20px;border:1px solid #CFE6D8;border-left:5px solid #39D98A;border-radius:12px;background:#F7FCF9;color:#38566A;font-size:14px;line-height:1.6"><b>Não precisa começar com tudo.</b><br>A Cotativa pode montar o primeiro passo e ir adicionando serviços conforme a empresa cresce e o investimento passa a fazer sentido.</div>'
        .'<div style="margin-top:14px;padding:16px 18px;border:1px solid #DCE6ED;border-radius:12px;background:#FFFFFF;color:#526779;font-size:13px;line-height:1.6">'.$cta.'</div>'
        .$whatsappButton
        .'<div style="margin-top:24px;padding-top:18px;border-top:1px solid #E6ECF1;color:#7C8B99;font-size:10px;line-height:1.6;text-align:center">Os valores são pontos de entrada e podem variar conforme o escopo e a combinação escolhida. Investimentos de mídia são separados dos serviços de gestão quando aplicável.</div>'
        .'</td></tr>'
        .'<tr><td style="padding:20px 30px;background:#F7F9FB;border-top:1px solid #E2E8EE;text-align:center"><div style="font-size:11px;font-weight:800;color:#536779">Cotativa · O meu negócio é vender o seu.</div>'.$unsubscribeHtml.'</td></tr>'
        .'</table></td></tr></table></body></html>';
}

function adm_prospector_followup_email_content(array $lead,int $days): array
{
    $e=static fn(string $v): string => htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $name=trim((string)($lead['name']??''));
    $company=$name!==''?$name:'sua empresa';
    $safeName=$e($company);
    $whatsappUrl=adm_prospector_cotativa_whatsapp_url($lead);
    $unsubscribeUrl=function_exists('adm_prospector_unsubscribe_url')?adm_prospector_unsubscribe_url($lead):'';
    $unsubscribeHtml=$unsubscribeUrl!==''?(
        '<div style="margin-top:14px;color:#97A3AF;font-size:10px;line-height:1.5;text-align:center">Se preferir não receber novos contatos, <a href="'.$e($unsubscribeUrl).'" style="color:#6D7F90;text-decoration:underline">clique aqui para sair da lista</a>.</div>'
    ):'';
    $whatsappButton=$whatsappUrl!==''?(
        '<table role="presentation" cellspacing="0" cellpadding="0" border="0" align="center" style="margin:22px auto 0"><tr><td bgcolor="#25D366" style="border-radius:12px;text-align:center">'
        .'<a href="'.$e($whatsappUrl).'" target="_blank" style="display:inline-block;padding:15px 24px;font-family:Arial,Helvetica,sans-serif;font-size:15px;font-weight:800;line-height:20px;color:#FFFFFF;text-decoration:none">Falar com a Cotativa no WhatsApp</a>'
        .'</td></tr></table>'
    ):'';

    if($days<=3){
        $subject='🔥 '.$company.': posso te mostrar por onde começar?';
        $headline='Uma ideia simples para dar o próximo passo';
        $body='Há alguns dias enviamos uma oportunidade da Cotativa para a '.$safeName.'. A proposta continua simples: começar com um investimento acessível, acompanhar os contatos gerados e evoluir conforme fizer sentido para o negócio.';
        $cta='Se quiser, eu posso te mostrar em poucos minutos como eu começaria na '.$safeName.'.';
        $label='FOLLOW-UP · 3 DIAS';
    }else{
        $subject='🔥 '.$company.': ainda faz sentido conversar?';
        $headline='Vale uma conversa rápida?';
        $body='Estou retomando nosso contato sobre a oportunidade enviada para a '.$safeName.'. A Cotativa trabalha justamente com pequenas empresas que querem crescer no digital sem precisar começar com um investimento alto.';
        $cta='Se fizer sentido, me chama no WhatsApp e eu te mostro uma sugestão objetiva para começar.';
        $label='FOLLOW-UP · 7 DIAS';
    }

    $text="Olá!\n\n".strip_tags($body)."\n\n".strip_tags($cta);
    if($whatsappUrl!=='') $text.="\n\nWhatsApp: ".$whatsappUrl;
    if($unsubscribeUrl!=='') $text.="\n\nNão quer receber novos contatos? ".$unsubscribeUrl;
    $text.="\n\nCotativa · O meu negócio é vender o seu.";

    $html='<!doctype html><html><body style="margin:0;padding:0;background:#F3F6F9;font-family:Arial,Helvetica,sans-serif;color:#17324C">'
        .'<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent">'.$e(strip_tags($headline)).' · Cotativa.</div>'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr><td align="center" style="padding:28px 14px">'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:640px;background:#FFFFFF;border:1px solid #E1E8EF;border-radius:22px;overflow:hidden">'
        .'<tr><td style="padding:24px 28px;background:#071A2B"><div style="font-size:23px;font-weight:900;letter-spacing:.14em;color:#FFFFFF">COTATIVA<span style="color:#39D98A">.</span></div><div style="margin-top:5px;color:#8FDDB7;font-size:10px;font-weight:700;letter-spacing:.12em">TECNOLOGIA PARA NEGÓCIOS</div></td></tr>'
        .'<tr><td style="padding:30px">'
        .'<div style="display:inline-block;padding:6px 10px;border-radius:999px;background:#FFF4E8;color:#A95714;font-size:10px;font-weight:900;letter-spacing:.08em">'.$label.'</div>'
        .'<h1 style="margin:12px 0 10px;font-size:25px;line-height:1.18;color:#14273A">'.$headline.'</h1>'
        .'<p style="margin:0;color:#536679;font-size:14px;line-height:1.7">'.$body.'</p>'
        .'<div style="margin-top:20px;padding:18px;border-left:4px solid #39D98A;background:#F7FBF9;color:#3D5368;font-size:14px;line-height:1.6">'.$cta.'</div>'
        .$whatsappButton
        .'<div style="margin-top:22px;color:#8A97A5;font-size:11px;line-height:1.55;text-align:center">Cotativa · crescimento digital para pequenas empresas, com evolução contínua e investimento acessível.'.$unsubscribeHtml.'</div>'
        .'</td></tr></table></td></tr></table></body></html>';

    return ['subject'=>$subject,'text'=>$text,'html'=>$html,'stage'=>$days<=3?'d3':'d7'];
}

function adm_prospector_send_followup_email(int $leadId,int $days,string $source='autopilot',string $senderEmail=''): array
{
    if($leadId<=0) throw new RuntimeException('Oportunidade inválida.');
    $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
    $q->execute([$leadId]);$row=$q->fetch();
    if(!$row) throw new RuntimeException('Oportunidade não encontrada.');

    $status=(string)($row['status']??'new');
    if(in_array($status,['replied','meeting','proposal','won','lost','discarded'],true)){
        throw new RuntimeException('Follow-up cancelado porque a oportunidade já avançou de estágio.');
    }

    $lead=adm_prospector_public_lead($row);
    $email=trim((string)($lead['email']??''));
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Esta empresa não possui um e-mail público válido.');
    if(function_exists('adm_prospector_suppression_is_active') && adm_prospector_suppression_is_active($email)){
        throw new RuntimeException('Envio bloqueado pelo Guardião: contato está na lista de supressão.');
    }

    adm_prospector_email_assert_sendable($email);
    $content=adm_prospector_followup_email_content($lead,$days);
    require_once __DIR__.'/finance_mailer.php';
    $senderEmail=strtolower(trim($senderEmail));
    $sender=null;
    if(!filter_var($senderEmail,FILTER_VALIDATE_EMAIL) && function_exists('adm_prospector_email_sender_pick')){
        $sender=adm_prospector_email_sender_pick();
        $senderEmail=strtolower(trim((string)($sender['email']??'')));
    }
    if(!filter_var($senderEmail,FILTER_VALIDATE_EMAIL)){
        throw new RuntimeException('Nenhum remetente do Agente E-mail possui capacidade disponível.');
    }
    if(!$sender && function_exists('adm_prospector_email_sender_find')) $sender=adm_prospector_email_sender_find($senderEmail);
    $senderPassword=(string)($sender['password']??'');
    if($senderPassword==='') throw new RuntimeException('A senha do remetente '.$senderEmail.' não está configurada.');
    $senderOverride=['username'=>$senderEmail,'from_email'=>$senderEmail,'secret'=>$senderPassword];
    try{
        adm_prospector_email_send_with_quota($email,(string)$content['subject'],(string)$content['html'],(string)$content['text'],$senderOverride,$senderEmail,$leadId,'followup_d'.$days);
    }catch(Throwable $e){
        if(function_exists('adm_prospector_email_sender_find')&&function_exists('adm_prospector_email_sender_note_error')){
            $sender=adm_prospector_email_sender_find($senderEmail);
            if($sender) adm_prospector_email_sender_note_error($sender,$e->getMessage());
        }
        throw $e;
    }

    adm_audit('prospector_followup_email_sent','prospector_lead',(string)$leadId,[
        'recipient'=>$email,'days'=>$days,'stage'=>(string)$content['stage'],'source'=>$source,'sender'=>$senderEmail
    ]);
    adm_log('PROSPECTOR_FOLLOWUP_EMAIL_SENT',[
        'lead_id'=>$leadId,'recipient'=>$email,'days'=>$days,'source'=>$source,'sender'=>$senderEmail
    ]);
    if(function_exists('adm_prospector_contact_event')){
        adm_prospector_contact_event($leadId,'email','followup_sent',$email,(string)$content['subject'],[
            'source'=>$source,'days'=>$days,'stage'=>(string)$content['stage'],'sender'=>$senderEmail
        ]);
    }
    return ['lead'=>$lead,'recipient'=>$email,'subject'=>(string)$content['subject'],'sent_at'=>adm_now(),'days'=>$days,'sender'=>$senderEmail];
}

function adm_prospector_send_outreach_email(int $leadId,bool $prepareAi=true,string $source='manual',string $senderEmail='',?array $approvedDraft=null): array
{
    if($leadId<=0) throw new RuntimeException('Oportunidade inválida.');

    $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
    $q->execute([$leadId]);$row=$q->fetch();
    if(!$row) throw new RuntimeException('Oportunidade não encontrada.');
    $lead=adm_prospector_public_lead($row);

    $email=trim((string)($lead['email']??''));
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Esta empresa não possui um e-mail público válido.');
    if(function_exists('adm_prospector_suppression_is_active') && adm_prospector_suppression_is_active($email)){
        throw new RuntimeException('Envio bloqueado pelo Guardião: contato está na lista de supressão.');
    }

    // Only the already-approved preflight snapshot may supply content for
    // vNext; do not regenerate AI or silently send refreshed copy.
    if($source==='approved_pipeline'){
        if($prepareAi || !is_array($approvedDraft)
            || (int)($approvedDraft['lead_id']??0)!==$leadId
            || adm_prospector_email_normalize((string)($approvedDraft['email']??''))!==adm_prospector_email_normalize($email)
            || (string)($approvedDraft['recipient_key']??'')!==adm_prospector_email_key($email)
            || !is_array($approvedDraft['outreach']??null)
            || (string)($approvedDraft['outreach']['template']??'')!=='professional_opportunity_v2'
            || trim((string)($approvedDraft['subject']??''))===''
            || trim((string)($approvedDraft['body']??''))===''){
            throw new RuntimeException('Proposta V2 aprovada não corresponde ao destinatário ou está incompleta.');
        }
    }

    adm_prospector_email_assert_sendable($email);
    $intel=adm_prospector_intelligence_for_lead($leadId);
    $analysis=is_array($intel['analysis']??null)?$intel['analysis']:[];
    $outreach=is_array($analysis['outreach']??null)?$analysis['outreach']:[];
    $technical=is_array($intel['technical_overlay']??null)?$intel['technical_overlay']:[];
    $currentTechnicalScan=(int)($technical['scan_id']??0);
    $outreachTechnicalScan=(int)($outreach['technical_scan_id']??0);

    if($prepareAi && $analysis && (!$outreach || ($currentTechnicalScan>0 && $outreachTechnicalScan!==$currentTechnicalScan))){
        adm_prospector_prepare_outreach($leadId);
        $intel=adm_prospector_intelligence_for_lead($leadId);
        $analysis=is_array($intel['analysis']??null)?$intel['analysis']:[];
        $outreach=is_array($analysis['outreach']??null)?$analysis['outreach']:[];
        $technical=is_array($intel['technical_overlay']??null)?$intel['technical_overlay']:[];
    }
    if($source==='approved_pipeline'){
        // Match the exact saved diagnosis/approach draft, independent from
        // changes to the current intelligence record. No additional API token.
        $outreach=$approvedDraft['outreach'];
        $analysis=is_array($approvedDraft['analysis']??null)?$approvedDraft['analysis']:[];
        $outreach['email_subject']=(string)$approvedDraft['subject'];
        $outreach['email_body']=(string)$approvedDraft['body'];
    }elseif(!$outreach){
        $outreach=adm_prospector_outreach_fallback($lead,$analysis,$technical);
    }

    $audit=is_array($intel['website_audit']??null)?$intel['website_audit']:[];
    $channel=adm_prospector_outreach_channel_content($lead,$analysis,$outreach,$audit,$technical);
    if($source==='approved_pipeline'){
        // The HTML layout uses approved outreach fields. The text and subject
        // must be byte-for-byte the same copy which was internally approved,
        // not a newly synthesized or rewritten message.
        $channel['email_subject']=(string)$approvedDraft['subject'];
        $channel['email_body']=(string)$approvedDraft['body'];
    }
    require_once __DIR__.'/finance_mailer.php';

    $subject=(string)$channel['email_subject'];
    $textBody=(string)$channel['email_body'];
    $unsubscribeUrl=function_exists('adm_prospector_unsubscribe_url')?adm_prospector_unsubscribe_url($lead):'';
    if($unsubscribeUrl!=='' && !str_contains($textBody,$unsubscribeUrl)){
        $textBody.="

Não quer receber novos contatos? ".$unsubscribeUrl;
    }
    $html=adm_prospector_outreach_email_html($lead,$analysis,$outreach,$channel,$audit,$technical);
    $senderEmail=strtolower(trim($senderEmail));
    $sender=null;
    if(!filter_var($senderEmail,FILTER_VALIDATE_EMAIL) && function_exists('adm_prospector_email_sender_pick')){
        $sender=adm_prospector_email_sender_pick();
        $senderEmail=strtolower(trim((string)($sender['email']??'')));
    }
    if(!filter_var($senderEmail,FILTER_VALIDATE_EMAIL)){
        throw new RuntimeException('Nenhum remetente do Agente E-mail possui capacidade disponível.');
    }
    if(!$sender && function_exists('adm_prospector_email_sender_find')) $sender=adm_prospector_email_sender_find($senderEmail);
    $senderPassword=(string)($sender['password']??'');
    if($senderPassword==='') throw new RuntimeException('A senha do remetente '.$senderEmail.' não está configurada.');
    $senderOverride=['username'=>$senderEmail,'from_email'=>$senderEmail,'secret'=>$senderPassword];
    try{
        adm_prospector_email_send_with_quota($email,$subject,$html,$textBody,$senderOverride,$senderEmail,$leadId,'outreach');
    }catch(Throwable $e){
        if(function_exists('adm_prospector_email_sender_find')&&function_exists('adm_prospector_email_sender_note_error')){
            $sender=adm_prospector_email_sender_find($senderEmail);
            if($sender) adm_prospector_email_sender_note_error($sender,$e->getMessage());
        }
        throw $e;
    }

    adm_db()->prepare("UPDATE prospector_leads
        SET status=CASE WHEN status IN ('new','analyzing','qualified','prospected') THEN 'contacted' ELSE status END,
            updated_at=NOW()
        WHERE id=?")->execute([$leadId]);

    adm_audit('prospector_outreach_email_sent','prospector_lead',(string)$leadId,[
        'recipient'=>$email,
        'subject'=>$subject,
        'source'=>$source==='approved_pipeline'?'prospector_approved_pipeline_smtp':($source==='autopilot'?'prospector_autopilot_smtp':'prospector_internal_smtp'),
        'technical_safe'=>!empty($channel['technical_safe']),
        'technical_scan_id'=>(int)($technical['scan_id']??0),
        'sender'=>$senderEmail,
    ]);
    adm_log('PROSPECTOR_OUTREACH_EMAIL_SENT',[
        'lead_id'=>$leadId,'recipient'=>$email,'source'=>$source,
        'technical_safe'=>!empty($channel['technical_safe']),
        'technical_scan_id'=>(int)($technical['scan_id']??0),
        'sender'=>$senderEmail,
    ]);
    if(function_exists('adm_prospector_contact_event')){
        adm_prospector_contact_event($leadId,'email','sent',$email,$subject,[
            'source'=>$source,
            'template'=>(string)($channel['template']??'professional_opportunity_v2'),
            'sender'=>$senderEmail
        ]);
    }
    // vNext: no automatic reuse of legacy D+3/D+7 follow-ups.
    if($source!=='approved_pipeline' && function_exists('adm_prospector_autopilot_schedule_followups')){
        adm_prospector_autopilot_schedule_followups($leadId,$email);
    }

    $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
    $q->execute([$leadId]);$updated=$q->fetch();
    if(!$updated) throw new RuntimeException('E-mail enviado, mas não foi possível atualizar a oportunidade.');
    return [
        'lead'=>adm_prospector_public_lead($updated),
        'recipient'=>$email,
        'subject'=>$subject,
        'sent_at'=>adm_now(),
        'sender'=>$senderEmail,
    ];
}

function adm_prospector_refresh_intelligence(int $leadId): array
{
    if($leadId<=0) throw new RuntimeException('Oportunidade inválida.');

    $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
    $q->execute([$leadId]);
    $row=$q->fetch();
    if(!$row) throw new RuntimeException('Oportunidade não encontrada.');

    $lead=adm_prospector_public_lead($row);
    $audit=adm_prospector_website_audit($lead);
    $score=adm_prospector_commercial_score($lead,$audit);
    $diagnosis=adm_prospector_ai_diagnosis($lead,$audit,$score);

    adm_db()->prepare('UPDATE prospector_leads SET score=?,category=?,updated_at=NOW() WHERE id=?')
        ->execute([$score,adm_prospector_category_label((string)($lead['category']??'')),$leadId]);

    $sql="INSERT INTO prospector_intelligence(
            lead_id,website_url,website_status,website_quality_score,website_audit_json,ai_analysis_json,ai_model,analyzed_at,created_at,updated_at
          ) VALUES(?,?,?,?,?,?,?,NOW(),NOW(),NOW())
          ON DUPLICATE KEY UPDATE
            website_url=VALUES(website_url),website_status=VALUES(website_status),website_quality_score=VALUES(website_quality_score),
            website_audit_json=VALUES(website_audit_json),ai_analysis_json=VALUES(ai_analysis_json),ai_model=VALUES(ai_model),
            analyzed_at=NOW(),updated_at=NOW()";
    adm_db()->prepare($sql)->execute([
        $leadId,(string)($audit['final_url']??$audit['url']??''),
        !empty($audit['reachable'])?'reachable':(!empty($audit['has_website'])?'unreachable':'no_website'),
        (int)($audit['quality_score']??0),
        json_encode($audit,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        json_encode($diagnosis,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        (string)($diagnosis['model']??'local-rules'),
    ]);

    $policy=adm_prospector_site_intelligence_depth_policy($leadId,$lead,$audit,$score);
    adm_prospector_site_intelligence_store_policy($leadId,$policy);
    $decision=(string)($policy['decision']??'skip');
    $targetWebsite=(string)($audit['final_url']??$lead['website']??'');

    if(in_array($decision,['scan','reuse'],true)){
        $siteIntelligence=adm_prospector_site_intelligence_bridge($leadId,$targetWebsite,true);
    }elseif($decision==='continue'){
        $siteIntelligence=adm_prospector_site_intelligence_summary($leadId);
    }else{
        adm_prospector_site_intelligence_clear_current($leadId);
        $siteIntelligence=adm_prospector_site_intelligence_summary($leadId);
    }

    if(function_exists('adm_prospector_contact_event')){
        adm_prospector_contact_event($leadId,'system','reanalyzed','','',[
            'score'=>$score,
            'website_quality'=>(int)($audit['quality_score']??0),
            'score_version'=>(string)adm_setting('prospector_score_version','commercial_v2'),
            'site_intelligence_depth_decision'=>$decision
        ]);
    }

    adm_audit('prospector_intelligence_reanalyzed','prospector_lead',(string)$leadId,[
        'score'=>$score,
        'website_quality'=>(int)($audit['quality_score']??0),
        'ai_model'=>(string)($diagnosis['model']??'local-rules'),
        'site_intelligence_scan_id'=>(int)($siteIntelligence['scan_id']??0),
        'site_intelligence_depth_decision'=>$decision,
        'score_version'=>(string)adm_setting('prospector_score_version','commercial_v2'),
    ]);

    $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
    $q->execute([$leadId]);
    $updated=$q->fetch();
    if(!$updated) throw new RuntimeException('Não foi possível recuperar a oportunidade reanalisada.');

    $public=adm_prospector_public_lead($updated);
    $public['intelligence']=adm_prospector_intelligence_for_lead($leadId);
    return $public;
}

function adm_prospector_refresh_opportunity(int $leadId): array
{
    $lead=adm_prospector_refresh_intelligence($leadId);
    $prepared=function_exists('adm_prospector_opportunity_agent_prepare')
        ?adm_prospector_opportunity_agent_prepare($leadId)
        :adm_prospector_prepare_outreach($leadId);

    $fresh=is_array($prepared['lead']??null)?$prepared['lead']:$lead;
    return [
        'lead'=>$fresh,
        'outreach'=>(array)($prepared['outreach']??[]),
        'score'=>(int)($fresh['score']??$lead['score']??0),
        'score_label'=>adm_prospector_score_label((int)($fresh['score']??$lead['score']??0)),
        'reanalyzed'=>true,
    ];
}

function adm_prospector_analyze(array $company, bool $screenEmail = true): array
{
    $lead=adm_prospector_save($company, $screenEmail);
    $leadId=(int)$lead['id'];

    $audit=adm_prospector_website_audit($lead);
    $score=adm_prospector_commercial_score($lead,$audit);
    $diagnosis=adm_prospector_ai_diagnosis($lead,$audit,$score);

    adm_db()->prepare('UPDATE prospector_leads SET score=?,category=?,status=IF(status="new","analyzing",status),updated_at=NOW() WHERE id=?')
        ->execute([$score,adm_prospector_category_label((string)($lead['category']??'')),$leadId]);

    $sql="INSERT INTO prospector_intelligence(
            lead_id,website_url,website_status,website_quality_score,website_audit_json,ai_analysis_json,ai_model,analyzed_at,created_at,updated_at
          ) VALUES(?,?,?,?,?,?,?,NOW(),NOW(),NOW())
          ON DUPLICATE KEY UPDATE
            website_url=VALUES(website_url),website_status=VALUES(website_status),website_quality_score=VALUES(website_quality_score),
            website_audit_json=VALUES(website_audit_json),ai_analysis_json=VALUES(ai_analysis_json),ai_model=VALUES(ai_model),
            analyzed_at=NOW(),updated_at=NOW()";
    adm_db()->prepare($sql)->execute([
        $leadId,(string)($audit['final_url']??$audit['url']??''),
        !empty($audit['reachable'])?'reachable':(!empty($audit['has_website'])?'unreachable':'no_website'),
        (int)($audit['quality_score']??0),
        json_encode($audit,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        json_encode($diagnosis,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        (string)($diagnosis['model']??'local-rules'),
    ]);

    $policy=adm_prospector_site_intelligence_depth_policy($leadId,$lead,$audit,$score);
    adm_prospector_site_intelligence_store_policy($leadId,$policy);
    $decision=(string)($policy['decision']??'skip');
    $targetWebsite=(string)($audit['final_url']??$lead['website']??'');

    if(in_array($decision,['scan','reuse'],true)){
        $siteIntelligence=adm_prospector_site_intelligence_bridge($leadId,$targetWebsite,true);
    }elseif($decision==='continue'){
        $siteIntelligence=adm_prospector_site_intelligence_summary($leadId);
    }else{
        adm_prospector_site_intelligence_clear_current($leadId);
        $siteIntelligence=adm_prospector_site_intelligence_summary($leadId);
    }

    adm_log('PROSPECTOR_SITE_INTELLIGENCE_DEPTH_DECISION',[
        'lead_id'=>$leadId,
        'decision'=>$decision,
        'depth_score'=>(int)($policy['depth_score']??0),
        'threshold'=>(int)($policy['effective_threshold']??$policy['threshold']??0),
        'commercial_score'=>$score,
        'website_quality'=>(int)($audit['quality_score']??0),
        'gap_count'=>(int)($policy['gap_count']??0),
        'scan_id'=>(int)($siteIntelligence['scan_id']??0),
        'cached'=>(bool)($siteIntelligence['cached']??false),
    ]);

    $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');$q->execute([$leadId]);
    $updated=$q->fetch();
    if(!$updated) throw new RuntimeException('Não foi possível recuperar a oportunidade analisada.');
    $public=adm_prospector_public_lead($updated);
    $public['intelligence']=adm_prospector_intelligence_for_lead($leadId);

    if(function_exists('adm_prospector_contact_event')){
        adm_prospector_contact_event($leadId,'system','analyzed','','',[
            'score'=>$score,
            'website_quality'=>(int)($audit['quality_score']??0)
        ]);
    }

    adm_audit('prospector_intelligence_analyzed','prospector_lead',(string)$leadId,[
        'score'=>$score,'website_quality'=>(int)($audit['quality_score']??0),
        'ai_model'=>(string)($diagnosis['model']??'local-rules'),'ai_fallback'=>(bool)($diagnosis['fallback']??false),
        'site_intelligence_scan_id'=>(int)($siteIntelligence['scan_id']??0),
        'site_intelligence_cached'=>(bool)($siteIntelligence['cached']??false),
        'site_intelligence_depth_decision'=>$decision,
        'site_intelligence_depth_score'=>(int)($policy['depth_score']??0),
    ]);
    return $public;
}
