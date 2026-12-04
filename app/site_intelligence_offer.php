<?php

declare(strict_types=1);

/**
 * Cotativa Public Diagnosis -> Commercial Offers.
 * Plans are indicative, editable by an administrator, and never an automatic quote/contract.
 * Deterministic, based on already collected technical evidence; no extra Gemini/API calls.
 */

function cot_si_offer_base_catalog(): array
{
    // Cotativa launch pricing: compact, explicitly bounded services.
    // Human delivery and custom projects are scoped at quotation time.
    return [
        'monthly_start'=>[
            'label'=>'Essencial Digital','amount'=>490,'kind'=>'monthly',
            'summary'=>'Monitoramento do site, manutenção leve e resumo mensal da presença digital.',
            'included'=>['Monitoramento técnico e verificação do site','Até 1 ajuste simples de conteúdo ou SEO por mês','Resumo mensal de pendências e oportunidades'],
            'limits'=>'1 site e até 1 ajuste simples/mês (até 30 minutos). Atendimento em horário comercial.',
            'not_included'=>'Redesign, correções complexas, criação de páginas e gestão de anúncios.',
            'delivery'=>'Acompanhamento mensal; ajuste conforme disponibilidade e acesso ao site.',
        ],
        'monthly_growth'=>[
            'label'=>'Crescimento Local','amount'=>890,'kind'=>'monthly',
            'summary'=>'SEO local e melhorias pontuais para gerar mais contatos na região.',
            'included'=>['Tudo do Essencial Digital','Até 2 melhorias leves de SEO ou páginas de serviço por mês','Acompanhamento básico do Perfil da Empresa e contatos'],
            'limits'=>'1 site, 1 Perfil da Empresa autorizado e até 2 melhorias simples/mês no total. Sem produção contínua de artigos.',
            'not_included'=>'Verba de mídia, gestão Google Ads, backlinks pagos e reconstrução de site.',
            'delivery'=>'Revisão e prioridades mensais; acesso ao Perfil da Empresa depende de autorização.',
        ],
        'monthly_performance'=>[
            'label'=>'Performance & Leads','amount'=>1490,'kind'=>'monthly',
            'summary'=>'Gestão enxuta de Google Ads e conversões com melhorias mensais no site.',
            'included'=>['Acompanhamento do site e SEO local prioritário','Gestão de até 1 campanha Google Ads já configurada','Até 2 otimizações mensais e relatório de leads/conversões'],
            'limits'=>'1 site, 1 conta Google Ads e até 1 campanha existente; até 2 otimizações simples/mês. Escopo adicional sob orçamento.',
            'not_included'=>'Verba dos anúncios, criação inicial de campanha, novas landing pages, múltiplas campanhas e atendimento aos leads.',
            'delivery'=>'Monitoramento e revisão mensal; implantação inicial depende dos acessos e mensuração disponível.',
        ],
        'oneoff_audit'=>[
            'label'=>'Sprint técnico de conversão','amount'=>890,'kind'=>'oneoff',
            'summary'=>'Revisão especializada do diagnóstico e plano de correções priorizado.',
            'included'=>['Revisão manual de 1 domínio e do diagnóstico existente','Conferência de até 10 achados prioritários','Relatório de ações, risco, impacto e forma de validação'],
            'limits'=>'1 domínio e até 10 achados examinados; entrega é um plano técnico, não execução de correções.',
            'not_included'=>'Implementação de código, mudanças na hospedagem e auditoria invasiva de segurança.',
            'delivery'=>'Prazo estimado de até 7 dias úteis após receber acesso às evidências necessárias.',
        ],
        'oneoff_landing'=>[
            'label'=>'Landing page de conversão','amount'=>1400,'kind'=>'oneoff',
            'summary'=>'Uma página responsiva com oferta, CTA WhatsApp e mensuração básica.',
            'included'=>['1 landing page responsiva com até 6 seções','CTA para WhatsApp ou formulário simples','SEO inicial, conversão básica e 1 rodada de revisão'],
            'limits'=>'1 página, até 6 seções e 1 rodada de revisão após apresentação.',
            'not_included'=>'Domínio, hospedagem, textos extensos, fotos pagas e integrações avançadas.',
            'delivery'=>'Prazo estimado de até 10 dias úteis após recebimento do briefing e materiais.',
        ],
        'oneoff_site'=>[
            'label'=>'Site institucional premium','amount'=>3490,'kind'=>'oneoff',
            'summary'=>'Site institucional responsivo, até 5 páginas, SEO inicial e contatos.',
            'included'=>['Site responsivo de até 5 páginas institucionais','SEO inicial, formulário simples e link WhatsApp','Publicação e 1 rodada de revisão de conteúdo'],
            'limits'=>'Até 5 páginas, 1 idioma e 1 rodada de revisão; funcionalidades extras sob orçamento.',
            'not_included'=>'Hospedagem, domínio, e-commerce, sistemas sob medida e manutenção mensal.',
            'delivery'=>'Prazo estimado de até 20 dias úteis após aprovação do escopo e envio dos materiais.',
        ],
    ];
}

/**
 * Public catalog receives ONLY explicitly published snapshots copied from
 * Finance Lab. Never fetch billing tables or disclose the source contract,
 * client identity, contract description, or financial history publicly.
 */
function cot_si_offer_custom_public_catalog(): array
{
    $saved=adm_setting('si_offer_finance_plan_drafts',[]);
    if(!is_array($saved))return [];
    $out=[];
    foreach($saved as $row){
        if(!is_array($row)||(string)($row['status']??'')!=='published')continue;
        $id=(string)($row['id']??'');
        if(!preg_match('/^fl_[a-f0-9]{16}$/D',$id))continue;
        $label=trim((string)($row['label']??''));
        $kind=(string)($row['kind']??'monthly');
        $amount=round((float)($row['amount']??0),2);
        if($label===''||mb_strlen($label)>100
           ||!in_array($kind,['monthly','oneoff'],true)
           ||$amount<=0||$amount>100000)continue;

        $included=array_values(array_filter(array_map('trim',(array)($row['included']??[])),static fn(string $v):bool=>$v!==''));
        if(!$included||count($included)>5)continue;
        if(count(array_filter($included,static fn(string $v):bool=>mb_strlen($v)>160))>0)continue;
        $scope=[];
        foreach(['summary'=>220,'limits'=>320,'not_included'=>320,'delivery'=>320] as $key=>$max){
            $value=trim((string)($row[$key]??''));
            if($value===''||mb_strlen($value)>$max)continue 2;
            $scope[$key]=$value;
        }
        $out[$id]=[
            'label'=>$label,'amount'=>$amount,'kind'=>$kind,
            'summary'=>$scope['summary'],'included'=>$included,
            'limits'=>$scope['limits'],'not_included'=>$scope['not_included'],
            'delivery'=>$scope['delivery'],'custom'=>true,
        ];
    }
    return $out;
}

function cot_si_offer_catalog(): array
{
    return array_merge(cot_si_offer_base_catalog(),cot_si_offer_custom_public_catalog());
}

/**
 * Returns published scope for a plan, honoring independent Admin edits.
 * Uses existing settings JSON: no schema change and no extra AI calls.
 */
function cot_si_offer_scope(string $key): array
{
    $catalog=cot_si_offer_catalog();
    if(!isset($catalog[$key]))return [];
    $row=$catalog[$key];
    // Publicly approved custom plans carry a self-contained commercial
    // scope; they must not inherit the six standard-plan settings.
    if(!empty($row['custom'])){
        return [
            'summary'=>(string)$row['summary'],
            'included'=>(array)$row['included'],
            'limits'=>(string)$row['limits'],
            'not_included'=>(string)$row['not_included'],
            'delivery'=>(string)$row['delivery'],
        ];
    }
    $override=adm_setting('si_offer_'.$key.'_scope',null);
    if(!is_array($override))$override=[];
    $included=$override['included']??$row['included'];
    if(!is_array($included) || count($included)<1 || count($included)>5){
        $included=$row['included'];
    }
    $included=array_values(array_filter(array_map(static fn(mixed $v):string=>
        mb_substr(trim((string)$v),0,160),$included),static fn(string $v):bool=>$v!==''));
    if(!$included)$included=$row['included'];
    $out=['included'=>$included];
    foreach(['summary','limits','not_included','delivery'] as $field){
        $v=trim((string)($override[$field]??$row[$field]));
        $out[$field]=mb_substr($v!==''?$v:$row[$field],0,320);
    }
    $out['summary']=mb_substr($out['summary'],0,220);
    return $out;
}

function cot_si_offer_price(string $key): int|float
{
    $catalog=cot_si_offer_catalog();
    if(!isset($catalog[$key]))return 0;
    if(!empty($catalog[$key]['custom']))return round((float)$catalog[$key]['amount'],2);
    return max(100,min(100000,(int)adm_setting('si_offer_'.$key.'_brl',(int)$catalog[$key]['amount'])));
}

function cot_si_offer_sector(string $sector): string
{
    $allowed=[
      'aquecimento'=>'Aquecimento, energia e climatização',
      'construcao'=>'Construção, obras e engenharia',
      'saude'=>'Saúde, clínicas e bem-estar',
      'juridico'=>'Advocacia e serviços jurídicos',
      'varejo'=>'Comércio e e-commerce',
      'industria'=>'Indústria e negócios B2B',
      'imobiliario'=>'Imobiliário e serviços patrimoniais',
      'servicos'=>'Serviços locais',
      'outros'=>'Outros segmentos',
    ];
    $sector=trim(mb_strtolower($sector,'UTF-8'));
    return isset($allowed[$sector])?$sector:'outros';
}

/**
 * Conservative sector inference from the already collected domain/AI summary.
 * This is NOT an additional crawl or AI request. Unknown sector stays generic.
 */
function cot_si_offer_infer_sector(string $siteEvidence): string
{
    $text=mb_strtolower(mb_substr(strip_tags($siteEvidence),0,1800),'UTF-8');
    $rules=[
      'juridico'=>'/(advoga|jur[ií]dic|licita[cç]|escrit[oó]rio de advocacia|direito empresarial)/iu',
      'saude'=>'/(cl[ií]nic|odontolog|veterin|psic[oó]log|tratamento m[eé]dic|hospital|oncologia)/iu',
      'aquecimento'=>'/(aquec|climatiza|ar.?condicionado|trocador de calor|energia solar|boiler)/iu',
      'construcao'=>'/(paviment|construtor|engenhar|asfalto|recape|terraplen|obra civil)/iu',
      'imobiliario'=>'/(imobili[aá]r|corretor de im[oó]vel|aluguel de im[oó]vel|empreendimento residencial)/iu',
      'industria'=>'/(metal[uú]rg|maquin[aá]rio industrial|f[aá]brica|ind[uú]stria|usinagem)/iu',
      'varejo'=>'/(loja virtual|e.commerce|com[eé]rcio eletr[oô]nico|carrinho de compras|shopify)/iu',
    ];
    foreach($rules as $sector=>$pattern)if(preg_match($pattern,$text))return $sector;
    return 'outros';
}

function cot_si_offer_sector_label(string $sector): string
{
    return [
      'aquecimento'=>'Aquecimento, energia e climatização',
      'construcao'=>'Construção, obras e engenharia',
      'saude'=>'Saúde, clínicas e bem-estar',
      'juridico'=>'Advocacia e serviços jurídicos',
      'varejo'=>'Comércio e e-commerce',
      'industria'=>'Indústria e negócios B2B',
      'imobiliario'=>'Imobiliário e serviços patrimoniais',
      'servicos'=>'Serviços locais',
      'outros'=>'Seu segmento',
    ][cot_si_offer_sector($sector)];
}

function cot_si_offer_build(string $sector,array $scores,array $analysis,array $conversion=[],string $host=''): array
{
    $sector=cot_si_offer_sector($sector);
    $technical=[];
    foreach(['seo'=>'SEO','performance'=>'Velocidade e performance','security'=>'Segurança','conversion'=>'Conversão e contato'] as $key=>$label){
        if(isset($scores[$key]) && is_numeric($scores[$key]))$technical[$key]=(int)$scores[$key];
    }
    asort($technical,SORT_NUMERIC);
    $weakest=array_key_first($technical)?:'conversion';
    $labels=['seo'=>'visibilidade no Google','performance'=>'experiência e velocidade','security'=>'confiança e segurança','conversion'=>'geração de contatos'];
    $focus=$labels[$weakest]??'conversão';
    if($weakest==='security' && count($technical)>1){
        // A security check is important, but commercial offers prioritize the
        // next customer-facing improvement after basic risk remediation.
        $keys=array_keys($technical);$second=$keys[1]??'security';
        if($second!=='security')$focus='segurança do site e '.$labels[$second];
    }
    $specialty=[
      'aquecimento'=>'mais pedidos de orçamento de sistemas e instalações',
      'construcao'=>'mais pedidos de orçamento para obras e serviços',
      'saude'=>'mais agendamentos e contatos de pacientes',
      'juridico'=>'mais consultas qualificadas sobre serviços jurídicos',
      'varejo'=>'mais pedidos e oportunidades comerciais',
      'industria'=>'mais contatos B2B e solicitações de proposta',
      'imobiliario'=>'mais interessados em imóveis e serviços',
      'servicos'=>'mais solicitações de atendimento',
      'outros'=>'mais contatos comerciais qualificados',
    ][$sector];
    $score=max(0,min(100,(int)($scores['overall']??0)));
    $recommend=$score<65?'monthly_growth':($score<85?'monthly_growth':'monthly_start');
    if($weakest==='conversion' && ($technical['conversion']??100)<40)$recommend='monthly_performance';
    $plans=[];
    foreach(cot_si_offer_catalog() as $key=>$row){
        $scope=cot_si_offer_scope($key);
        $plans[]=[
            'id'=>$key,'name'=>$row['label'],'price'=>cot_si_offer_price($key),
            'period'=>$row['kind']==='monthly'?'mês':'projeto',
            'kind'=>$row['kind'],'description'=>$scope['summary'],
            'scope'=>$scope,
            'featured'=>$key===$recommend,
        ];
    }
    $summary=trim((string)($analysis['priority']??''));
    if($summary==='')$summary='O diagnóstico aponta pontos de melhoria que merecem priorização técnica.';
    return [
        'sector'=>$sector,'sector_label'=>cot_si_offer_sector_label($sector),
        'focus'=>$focus,'goal'=>$specialty,'score'=>$score,
        'site'=>$host,'priority'=>mb_substr($summary,0,260),
        'recommended'=>$recommend,
        'plans'=>$plans,
        'disclaimer'=>'Valores promocionais de entrada, a partir de, sujeitos à confirmação do escopo e disponibilidade. Sem garantia de resultados. Mídia paga, domínio, hospedagem, licenças, integrações e atividades fora dos limites descritos não estão incluídos.',
    ];
}

function cot_si_offer_mail_integration(): array
{
    return adm_integration('site_diagnostic_mailer');
}

function cot_si_offer_mail_config(): array
{
    $i=cot_si_offer_mail_integration();$c=(array)($i['config']??[]);
    return [
      'enabled'=>!empty($i['enabled']),
      'notify_to'=>trim((string)($c['notify_to']??'')),
      'username'=>trim((string)($c['username']??'')),
      'from_email'=>trim((string)($c['username']??'')),
      'from_name'=>'Cotativa Diagnóstico IA',
      'host'=>trim((string)($c['host']??'smtp.titan.email')),
      'port'=>(int)($c['port']??465),
      'encryption'=>(string)($c['encryption']??'ssl'),
      'send_customer'=>!empty($c['send_customer']),
      'secret'=>(string)($i['secret']??''),
    ];
}

function cot_si_offer_mail_ready(): bool
{
    $c=cot_si_offer_mail_config();
    return $c['enabled'] && filter_var($c['username'],FILTER_VALIDATE_EMAIL)
        && filter_var($c['notify_to'],FILTER_VALIDATE_EMAIL)
        && $c['secret']!=='';
}

function cot_si_offer_mail_queue(int $requestId): array
{
    if($requestId<=0||!cot_si_offer_mail_ready())return ['queued'=>0,'reason'=>'mail_not_configured'];
    $stmt=adm_db()->prepare("SELECT COUNT(*) FROM jobs WHERE type='si_public_lead_mail'
        AND CAST(JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.request_id')) AS UNSIGNED)=?");
    $stmt->execute([$requestId]);
    if((int)$stmt->fetchColumn()>0)return ['queued'=>0,'reason'=>'already_queued'];
    $payload=json_encode(['request_id'=>$requestId],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,
        progress_percent,progress_stage,progress_message,progress_updated_at,created_at,updated_at)
        VALUES('si_public_lead_mail',?,'pending',55,0,1,NOW(),5,'Comercial · diagnóstico',
               'Aviso comercial na fila, sem bloquear o formulário público.',NOW(),NOW(),NOW())")
        ->execute([$payload]);
    return ['queued'=>1,'job_id'=>(int)adm_db()->lastInsertId()];
}

function cot_si_offer_mail_dispatch(int $requestId): array
{
    if($requestId<=0)throw new RuntimeException('Solicitação comercial inválida.');
    $cfg=cot_si_offer_mail_config();
    if(!cot_si_offer_mail_ready())return ['sent'=>false,'reason'=>'not_configured'];
    $st=adm_db()->prepare("SELECT r.id,r.host,r.target_url,r.generic_lead_id,r.scan_id,r.captured_at,
        l.name,l.email,l.phone,l.payload_json
        FROM site_intelligence_public_requests r
        LEFT JOIN leads l ON l.id=r.generic_lead_id
        WHERE r.id=? LIMIT 1");
    $st->execute([$requestId]);$r=$st->fetch();
    if(!$r||empty($r['captured_at']))throw new RuntimeException('Lead do diagnóstico ainda não capturado.');
    $lead=json_decode((string)($r['payload_json']??'{}'),true);if(!is_array($lead))$lead=[];
    $sector=cot_si_offer_sector((string)($lead['sector']??'outros'));
    $scan=adm_site_intelligence_scan_row((int)$r['scan_id']);
    if(!$scan)throw new RuntimeException('Análise comercial não encontrada.');
    $display=adm_site_intelligence_display_model($scan);
    $analysis=json_decode((string)($scan['ai_summary_json']??'{}'),true);if(!is_array($analysis))$analysis=[];
    $conversion=json_decode((string)($scan['conversion_json']??'{}'),true);if(!is_array($conversion))$conversion=[];
    $offer=cot_si_offer_build($sector,[
        'overall'=>(int)($display['overall']??0),'seo'=>(int)($display['seo']??0),
        'performance'=>(int)($display['performance']??0),'security'=>(int)($display['security']??0),
        'conversion'=>(int)($conversion['score']??0),
    ],$analysis,$conversion,(string)$r['host']);
    $money=static fn(int $n):string=>'R$ '.number_format($n,0,',','.');
    $plans=array_filter($offer['plans'],static fn(array $p)=>$p['kind']==='monthly');
    $lines=[];
    foreach($plans as $p)$lines[]=htmlspecialchars((string)$p['name'],ENT_QUOTES,'UTF-8').' — '.$money((int)$p['price']).'/mês';
    $esc=static fn(mixed $s):string=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $text="Novo lead do Diagnóstico Cotativa\nEmpresa: ".(string)($lead['company']??'')."\nNome: ".(string)($r['name']??'')."\n".
       "E-mail: ".(string)($r['email']??'')."\nWhatsApp: ".(string)($r['phone']??'')."\nSite: ".(string)$r['target_url']."\n".
       "Segmento: ".(string)$offer['sector_label']."\nScore: ".(int)$offer['score']."/100\nFoco: ".(string)$offer['focus']."\n".
       "Proposta inicial: ".implode(', ',array_map(static fn(array $p)=>$p['name'].' '.$money((int)$p['price']).'/mês',$plans));
    $html='<div style="font-family:Arial,sans-serif;color:#192638;max-width:660px;margin:auto">'.
        '<h1 style="font-size:24px">Novo diagnóstico comercial · Cotativa</h1><p>Solicitação #'.(int)$r['id'].'</p>'.
        '<p><b>Empresa:</b> '.$esc($lead['company']??'').'<br><b>Contato:</b> '.$esc($r['name']??'').
        '<br><b>E-mail:</b> '.$esc($r['email']??'').'<br><b>WhatsApp:</b> '.$esc($r['phone']??'').
        '<br><b>Site:</b> '.$esc($r['target_url']).'<br><b>Segmento:</b> '.$esc($offer['sector_label']).'</p>'.
        '<p><b>Score:</b> '.(int)$offer['score'].'/100<br><b>Prioridade:</b> '.$esc($offer['priority']).'</p>'.
        '<h2 style="font-size:18px">Propostas iniciais</h2><p>'.implode('<br>',$lines).'</p><p style="font-size:12px">'.$esc($offer['disclaimer']).'</p></div>';
    require_once __DIR__.'/../admin/app/finance_mailer.php';
    finance_mailer_smtp_send($cfg['notify_to'],'[Cotativa] Diagnóstico · '.(string)$r['host'],$html,$text,false,[
        'enabled'=>true,'host'=>$cfg['host'],'port'=>$cfg['port'],'encryption'=>$cfg['encryption'],
        'username'=>$cfg['username'],'from_email'=>$cfg['username'],'from_name'=>$cfg['from_name'],'secret'=>$cfg['secret'],
    ]);
    // Customer email is intentionally NOT automated here. A commercial proposal
    // should be confirmed by a human; notification goes only to the configured inbox.
    adm_log('SITE_DIAGNOSTIC_MAIL_SENT',['request_id'=>$requestId,'scan_id'=>(int)$r['scan_id']]);
    return ['sent'=>true,'request_id'=>$requestId];
}
