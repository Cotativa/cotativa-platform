<?php

declare(strict_types=1);

/**
 * Public Cotativa Site Intelligence.
 *
 * This layer exposes only a safe, commercial summary of the technical scan.
 * Raw crawl data remains internal. Public requests are tokenized, rate-limited
 * and tied to the same Site Intelligence engine used by the Admin.
 */

function cot_si_public_ip_hash(): string
{
    $ip=trim((string)($_SERVER['REMOTE_ADDR']??'unknown'));
    $key=adm_secret_key();
    return hash_hmac('sha256',$ip,$key!==''?$key:'cotativa-site-intelligence');
}

function cot_si_public_session_key(): string
{
    if(session_status()!==PHP_SESSION_ACTIVE) throw new RuntimeException('Sessão pública indisponível.');
    if(empty($_SESSION['cotativa_si_public_session'])) $_SESSION['cotativa_si_public_session']=bin2hex(random_bytes(18));
    return (string)$_SESSION['cotativa_si_public_session'];
}

function cot_si_public_token_hash(string $token): string
{
    return hash('sha256',trim($token));
}

function cot_si_public_origin_guard(): void
{
    $origin=trim((string)($_SERVER['HTTP_ORIGIN']??''));
    if($origin==='') return;
    $site=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/');
    $allowedHost=strtolower((string)(parse_url($site,PHP_URL_HOST)?:''));
    $originHost=strtolower((string)(parse_url($origin,PHP_URL_HOST)?:''));
    if($allowedHost!=='' && $originHost!=='' && $originHost!==$allowedHost){
        throw new RuntimeException('Origem não autorizada.');
    }
}

function cot_si_public_rate_guard(): void
{
    if(!adm_table_exists('site_intelligence_public_requests')) return;
    $ipHash=cot_si_public_ip_hash();
    $hourly=max(1,min(20,(int)adm_setting('site_intelligence_public_rate_hour',3)));
    $daily=max($hourly,min(50,(int)adm_setting('site_intelligence_public_rate_day',8)));
    $st=adm_db()->prepare("SELECT
        SUM(created_at>=DATE_SUB(NOW(),INTERVAL 1 HOUR)) hourly_count,
        SUM(created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)) daily_count
        FROM site_intelligence_public_requests WHERE ip_hash=?");
    $st->execute([$ipHash]);$r=$st->fetch()?:[];
    if((int)($r['hourly_count']??0)>=$hourly) throw new RuntimeException('Limite temporário atingido. Aguarde um pouco antes de iniciar outra análise.');
    if((int)($r['daily_count']??0)>=$daily) throw new RuntimeException('Limite diário de análises atingido para esta conexão.');
}

function cot_si_public_request_by_token(string $token): ?array
{
    $token=trim($token);
    if($token===''||!adm_table_exists('site_intelligence_public_requests')) return null;
    $hash=cot_si_public_token_hash($token);
    $st=adm_db()->prepare("SELECT r.*,s.host,s.target_url,s.status scan_status,s.progress_percent,s.progress_stage,s.progress_message,
        s.overall_score,s.seo_score,s.performance_score,s.security_score,s.accessibility_score,s.best_practices_score,
        s.total_urls,s.critical_count,s.warning_count,s.info_count,s.raw_json,s.ai_status,s.ai_model,s.ai_summary_json,s.conversion_json,
        s.provider,s.last_error,s.updated_at scan_updated_at
        FROM site_intelligence_public_requests r
        JOIN site_intelligence_scans s ON s.id=r.scan_id
        WHERE r.public_token_hash=? AND r.expires_at>NOW()
        LIMIT 1");
    $st->execute([$hash]);$row=$st->fetch();
    if(!$row) return null;
    try{adm_db()->prepare("UPDATE site_intelligence_public_requests SET last_viewed_at=NOW(),updated_at=NOW() WHERE id=?")->execute([(int)$row['id']]);}catch(Throwable){}
    return $row;
}

function cot_si_public_queue_ai(int $scanId): int
{
    if($scanId<=0) return 0;
    $scan=adm_site_intelligence_scan_row($scanId);
    if(!$scan || (string)$scan['status']!=='done') return 0;
    $aiStatus=(string)($scan['ai_status']??'');
    if(in_array($aiStatus,['queued','running','done','fallback'],true)) return 0;

    $existing=0;
    try{
        $st=adm_db()->prepare("SELECT id FROM jobs WHERE type='site_intelligence_ai' AND status IN ('pending','retry','processing')
            AND JSON_EXTRACT(payload_json,'$.scan_id')=? ORDER BY id DESC LIMIT 1");
        $st->execute([$scanId]);$existing=(int)($st->fetchColumn()?:0);
    }catch(Throwable){}
    if($existing>0) return $existing;

    adm_db()->prepare("UPDATE site_intelligence_scans SET ai_status='queued',updated_at=NOW() WHERE id=?")->execute([$scanId]);
    $payload=json_encode(['scan_id'=>$scanId],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,
        progress_percent,progress_stage,progress_message,progress_updated_at,created_at,updated_at)
        VALUES('site_intelligence_ai',?,'pending',24,0,2,NOW(),8,'IA Cotativa','Preparando interpretação do diagnóstico.',NOW(),NOW(),NOW())")
        ->execute([$payload]);
    $jobId=(int)adm_db()->lastInsertId();
    adm_log('SITE_INTELLIGENCE_PUBLIC_AI_QUEUED',['scan_id'=>$scanId,'job_id'=>$jobId]);
    if(function_exists('adm_operation_wake_worker')) adm_operation_wake_worker($jobId);
    return $jobId;
}

function cot_si_public_start(string $target,string $honeypot=''): array
{
    cot_si_public_origin_guard();
    if(trim($honeypot)!=='') throw new RuntimeException('Solicitação inválida.');
    if(!(bool)adm_setting('site_intelligence_public_enabled',true)) throw new RuntimeException('O diagnóstico público está temporariamente indisponível.');

    cot_si_public_rate_guard();
    $targetInfo=adm_site_intelligence_normalize_url($target);
    $sessionKey=cot_si_public_session_key();
    $ipHash=cot_si_public_ip_hash();

    $queued=adm_site_intelligence_queue_scan($targetInfo['url'],'prospect','public',false);
    $scan=(array)($queued['scan']??[]);
    $scanId=(int)($scan['id']??0);
    if($scanId<=0) throw new RuntimeException('Não foi possível criar o diagnóstico.');

    $token=bin2hex(random_bytes(24));
    $tokenHash=cot_si_public_token_hash($token);
    adm_db()->prepare("INSERT INTO site_intelligence_public_requests(
        public_token_hash,scan_id,session_key,ip_hash,target_url,host,status,created_at,updated_at,expires_at
    ) VALUES(?,?,?,?,?,?,'active',NOW(),NOW(),DATE_ADD(NOW(),INTERVAL 24 HOUR))")
        ->execute([$tokenHash,$scanId,$sessionKey,$ipHash,(string)$targetInfo['url'],(string)$targetInfo['host']]);
    $requestId=(int)adm_db()->lastInsertId();

    if((string)($scan['status']??'')==='done') cot_si_public_queue_ai($scanId);

    adm_log('SITE_INTELLIGENCE_PUBLIC_STARTED',[
        'request_id'=>$requestId,'scan_id'=>$scanId,'host'=>$targetInfo['host'],'cached'=>!empty($queued['cached'])
    ]);

    return [
        'token'=>$token,
        'scan_id'=>$scanId,
        'host'=>$targetInfo['host'],
        'cached'=>!empty($queued['cached']),
    ];
}

function cot_si_public_conversion_audit(string $url): array
{
    $out=[
        'reachable'=>false,'whatsapp'=>false,'form'=>false,'analytics'=>false,'gtm'=>false,'ads'=>false,'meta_pixel'=>false,
        'score'=>0,'signals'=>[],
    ];
    $safe=adm_site_intelligence_normalize_url($url);
    if(!function_exists('curl_init')) return $out;

    $ch=curl_init($safe['url']);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,
        CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_TIMEOUT=>10,CURLOPT_USERAGENT=>'Cotativa-Site-Intelligence/1.0',
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_ENCODING=>'',
    ]);
    $html=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if(!is_string($html)||$html===''||$code<200||$code>=400) return $out;
    $out['reachable']=true;
    $lower=strtolower($html);
    $out['whatsapp']=str_contains($lower,'wa.me/')||str_contains($lower,'api.whatsapp.com')||str_contains($lower,'whatsapp');
    $out['form']=preg_match('/<form\b/i',$html)===1;
    $out['gtm']=str_contains($lower,'googletagmanager.com/gtm.js')||str_contains($lower,'gtm-');
    $out['analytics']=str_contains($lower,'googletagmanager.com/gtag/js')||preg_match('/\bG-[A-Z0-9]{6,}\b/i',$html)===1||str_contains($lower,'google-analytics.com');
    $out['ads']=preg_match('/\bAW-[0-9]{6,}\b/i',$html)===1||str_contains($lower,'googleadservices.com');
    $out['meta_pixel']=str_contains($lower,'connect.facebook.net')&&str_contains($lower,'fbq(');

    $score=10;
    if($out['whatsapp']){$score+=25;$out['signals'][]='CTA de WhatsApp detectado';}
    if($out['form']){$score+=20;$out['signals'][]='Formulário detectado';}
    if($out['analytics']){$score+=20;$out['signals'][]='Analytics detectado';}
    if($out['gtm']){$score+=15;$out['signals'][]='Google Tag Manager detectado';}
    if($out['ads']||$out['meta_pixel']){$score+=10;$out['signals'][]='Sinal de mídia/conversão detectado';}
    $out['score']=max(0,min(100,$score));
    return $out;
}

function cot_si_public_ai_fallback(array $scan,array $display,array $conversion): array
{
    $score=(int)($display['overall']??$scan['overall_score']??0);
    $priority=$score>=85?'A base técnica está saudável; as melhores oportunidades estão em refinamento e mensuração.'
        :($score>=70?'Há uma boa base, mas alguns pontos merecem prioridade antes de ampliar aquisição.'
        :'Existem sinais técnicos que merecem atenção antes de escalar tráfego e campanhas.');
    $ops=[];
    foreach((array)($display['findings']??[]) as $f){
        if(in_array((string)($f['severity']??''),['CRITICAL','WARNING'],true)) $ops[]=(string)$f['message'];
        if(count($ops)>=3) break;
    }
    if(!$ops) $ops[]='Revisar oportunidades de mensuração, conversão e consistência técnica.';
    return [
        'headline'=>'Diagnóstico consolidado pela Cotativa',
        'summary'=>'O motor técnico concluiu a leitura do site e organizou os sinais mais relevantes em uma visão comercial.',
        'priority'=>$priority,
        'business_impact'=>'A prioridade é corrigir primeiro o que pode afetar descoberta, confiança, velocidade ou capacidade de medir contatos.',
        'opportunities'=>$ops,
        'healthy'=>array_values(array_slice(array_filter([
            ((int)($display['seo']??0)>=85?'SEO técnico com boa base':null),
            ((int)($display['performance']??0)>=85?'Performance técnica saudável':null),
            ((int)($display['accessibility']??0)>=85?'Acessibilidade com boa pontuação':null),
            (!empty($conversion['whatsapp'])?'Caminho de contato por WhatsApp identificado':null),
        ]),0,3)),
        'cta'=>'Receba o diagnóstico completo e veja quais prioridades fazem mais sentido para o seu negócio.',
        'source'=>'rules',
    ];
}

function cot_si_public_run_ai(int $scanId): array
{
    $scan=adm_site_intelligence_scan_row($scanId);
    if(!$scan) throw new RuntimeException('Scan não encontrado.');
    if((string)$scan['status']!=='done') throw new RuntimeException('O diagnóstico técnico ainda não terminou.');

    adm_db()->prepare("UPDATE site_intelligence_scans SET ai_status='running',updated_at=NOW() WHERE id=?")->execute([$scanId]);
    $display=adm_site_intelligence_display_model($scan);
    $conversion=cot_si_public_conversion_audit((string)$scan['target_url']);

    $findings=[];
    foreach(array_slice((array)($display['findings']??[]),0,12) as $f){
        $findings[]=[
            'severity'=>(string)($f['severity']??'INFO'),
            'message'=>(string)($f['message']??''),
        ];
    }

    $input=[
        'site'=>(string)$scan['host'],
        'scores'=>[
            'saude_digital'=>(int)($display['overall']??0),
            'seo'=>(int)($display['seo']??0),
            'performance'=>(int)($display['performance']??0),
            'security'=>(int)($display['security']??0),
            'accessibility'=>(int)($display['accessibility']??0),
            'best_practices'=>(int)($display['bestPractices']??0),
            'conversion_measurement'=>(int)($conversion['score']??0),
        ],
        'urls_analisadas'=>(int)($scan['total_urls']??0),
        'achados'=>$findings,
        'conversao_mensuracao'=>$conversion,
    ];
    $prompt="Você é a Cotativa Intelligence, camada de interpretação de um diagnóstico público de site.
Analise APENAS os dados técnicos fornecidos abaixo. Sua função é separar ruído de prioridade real e traduzir os sinais para linguagem de negócio.
Regras:
- não invente tráfego, faturamento, leads, posições no Google, clientes, resultados ou causas não observadas;
- não prometa resultado;
- não entregue tutorial técnico completo nem receita de implementação;
- dê no máximo 3 oportunidades principais e até 3 pontos saudáveis;
- seja claro, premium, objetivo e comercial, sem alarmismo;
- quando um sinal for apenas opcional ou de baixa prioridade, trate como oportunidade e não como falha crítica;
- o texto será mostrado ao visitante antes de falar com a Cotativa.

DADOS REAIS DO DIAGNÓSTICO:
".json_encode($input,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);

    $schema=[
        'type'=>'object',
        'properties'=>[
            'headline'=>['type'=>'string'],
            'summary'=>['type'=>'string'],
            'priority'=>['type'=>'string'],
            'business_impact'=>['type'=>'string'],
            'opportunities'=>['type'=>'array','items'=>['type'=>'string']],
            'healthy'=>['type'=>'array','items'=>['type'=>'string']],
            'cta'=>['type'=>'string'],
        ],
        'required'=>['headline','summary','priority','business_impact','opportunities','healthy','cta'],
        'additionalProperties'=>false,
    ];

    $analysis=null;$status='fallback';$model='';$result=[];
    try{
        $result=adm_gemini_request($prompt,null,null,$schema,1400,'site_intelligence_public');
        if(!empty($result['ok'])){
            $decoded=json_decode((string)($result['detail']??''),true);
            if(is_array($decoded)){
                $analysis=$decoded;
                $analysis['source']='ai';
                $status='done';
                $model=(string)($result['model']??'');
            }
        }
    }catch(Throwable $e){
        adm_log('SITE_INTELLIGENCE_PUBLIC_AI_ERROR',['scan_id'=>$scanId,'error'=>$e->getMessage()]);
    }
    if(!is_array($analysis)) $analysis=cot_si_public_ai_fallback($scan,$display,$conversion);

    $analysisJson=json_encode($analysis,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    $conversionJson=json_encode($conversion,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    adm_db()->prepare("UPDATE site_intelligence_scans SET ai_status=?,ai_model=?,ai_summary_json=?,conversion_json=?,updated_at=NOW() WHERE id=?")
        ->execute([$status,$model?:null,$analysisJson?:'{}',$conversionJson?:'{}',$scanId]);

    adm_log('SITE_INTELLIGENCE_PUBLIC_AI_DONE',[
        'scan_id'=>$scanId,'status'=>$status,'model'=>$model,'conversion_score'=>(int)($conversion['score']??0)
    ]);
    return ['status'=>$status,'model'=>$model,'analysis'=>$analysis,'conversion'=>$conversion];
}

function cot_si_public_module_progress(array $row): array
{
    $technical=max(0,min(100,(int)($row['progress_percent']??0)));
    $scanStatus=(string)($row['scan_status']??'queued');
    $ai=(string)($row['ai_status']??'');
    $techDone=$scanStatus==='done';
    $crawl=$techDone?100:max(4,min(96,(int)round(($technical-18)*1.22)));
    $phase=$techDone?'Concluído':($technical>=35?'Analisando':'Aguardando');

    $aiPct=match($ai){
        'queued'=>18,
        'running'=>68,
        'done','fallback'=>100,
        default=>0,
    };
    $conversionPct=$techDone?($ai==='running'?72:(in_array($ai,['done','fallback'],true)?100:42)):max(0,min(28,(int)round($technical*.28)));

    $modules=[
        ['key'=>'infra','label'=>'Infraestrutura & domínio','detail'=>'DNS, HTTPS, TLS e resposta','percent'=>$technical>=20?100:max(8,$technical),'state'=>$technical>=20?'Concluído':'Validando'],
        ['key'=>'architecture','label'=>'Rastreamento & arquitetura','detail'=>'Páginas, links, sitemap e profundidade','percent'=>$crawl,'state'=>$phase],
        ['key'=>'seo','label'=>'SEO técnico','detail'=>'Titles, descriptions, H1, canonical e indexabilidade','percent'=>$crawl,'state'=>$phase],
        ['key'=>'performance','label'=>'Performance','detail'=>'Resposta, peso, cache e compressão','percent'=>$crawl,'state'=>$phase],
        ['key'=>'security','label'=>'Segurança & acessibilidade','detail'=>'Headers, TLS, estrutura, ALT e labels','percent'=>$crawl,'state'=>$phase],
        ['key'=>'conversion','label'=>'Conversão & mensuração','detail'=>'WhatsApp, formulários e sinais de Analytics/Ads','percent'=>$conversionPct,'state'=>$conversionPct>=100?'Concluído':($techDone?'Correlacionando':'Aguardando')],
        ['key'=>'ai','label'=>'IA Cotativa','detail'=>'Prioridade, impacto e leitura comercial','percent'=>$aiPct,'state'=>$aiPct>=100?'Concluído':($ai==='running'?'Analisando com IA':($ai==='queued'?'Na fila':'Aguardando dados'))],
    ];
    $weights=['infra'=>8,'architecture'=>18,'seo'=>18,'performance'=>13,'security'=>13,'conversion'=>12,'ai'=>18];
    $total=0;
    foreach($modules as $m)$total+=($m['percent']/100)*($weights[$m['key']]??0);
    return ['total'=>max(1,min(100,(int)round($total))),'modules'=>$modules];
}

function cot_si_public_status(string $token,bool $unlocked=false): array
{
    $row=cot_si_public_request_by_token($token);
    if(!$row) throw new RuntimeException('Análise expirada ou não encontrada.');

    if((string)($row['provider']??'')==='cotativa_local' && (string)$row['scan_status']==='running'){
        $updated=strtotime((string)($row['scan_updated_at']??''))?:0;
        if($updated===0 || time()-$updated>=6){
            try{adm_site_intelligence_local_watchdog((int)$row['scan_id']);}catch(Throwable){}
            $row=cot_si_public_request_by_token($token)?:$row;
        }
    }elseif(in_array((string)$row['scan_status'],['remote_queued','running'],true)){
        $updated=strtotime((string)($row['scan_updated_at']??''))?:0;
        if(time()-$updated>=4){
            try{adm_site_intelligence_poll_remote(1,(int)$row['scan_id']);}catch(Throwable){}
            $row=cot_si_public_request_by_token($token)?:$row;
        }
    }

    if((string)$row['scan_status']==='done' && !in_array((string)($row['ai_status']??''),['queued','running','done','fallback'],true)){
        cot_si_public_queue_ai((int)$row['scan_id']);
        $row=cot_si_public_request_by_token($token)?:$row;
    }

    $progress=cot_si_public_module_progress($row);
    $scan=[
        'id'=>(int)$row['scan_id'],
        'host'=>(string)$row['host'],
        'status'=>(string)$row['scan_status'],
        'stage'=>(string)$row['progress_stage'],
        'message'=>(string)$row['progress_message'],
        'urls'=>(int)$row['total_urls'],
        'provider'=>(string)($row['provider']??''),
        'limited_scope'=>(string)($row['provider']??'')==='cotativa_local',
    ];

    $events=[];
    if((int)$row['progress_percent']>=5)$events[]=['type'=>'ok','text'=>'Domínio validado e protegido contra destinos internos.'];
    if((int)$row['progress_percent']>=20){
        $events[]=['type'=>'ok','text'=>(string)($row['provider']??'')==='cotativa_local'
            ?'Contingência técnica local ativada automaticamente.'
            :'Runner técnico conectado ao SiteOne.'];
    }
    if((int)$row['progress_percent']>=40 && (string)$row['scan_status']!=='done'){
        $events[]=['type'=>'live','text'=>(string)($row['provider']??'')==='cotativa_local'
            ?'Cotativa Local está auditando páginas e sinais HTTP/HTML.'
            :'Rastreamento técnico em andamento no domínio.'];
    }

    $display=null;$analysis=null;$conversion=null;
    if((string)$row['scan_status']==='done'){
        $scanRow=adm_site_intelligence_scan_row((int)$row['scan_id']);
        if($scanRow) $display=adm_site_intelligence_display_model($scanRow);
        $events[]=['type'=>'ok','text'=>(int)$row['total_urls'].' URL(s) processadas no diagnóstico técnico.'];
        foreach(array_slice((array)($display['findings']??[]),0,3) as $f){
            $events[]=[
                'type'=>(string)($f['severity']??'INFO')==='CRITICAL'?'alert':((string)($f['severity']??'INFO')==='WARNING'?'warn':'info'),
                'text'=>(string)($f['message']??''),
            ];
        }
    }
    if((string)($row['ai_status']??'')==='queued')$events[]=['type'=>'live','text'=>'IA Cotativa entrou na fila para interpretar os sinais técnicos.'];
    if((string)($row['ai_status']??'')==='running')$events[]=['type'=>'live','text'=>'IA Cotativa está separando prioridade real de ruído técnico.'];
    if(in_array((string)($row['ai_status']??''),['done','fallback'],true))$events[]=['type'=>'ok','text'=>'Cotativa Intelligence concluiu a priorização do diagnóstico.'];

    if(!empty($row['ai_summary_json']))$analysis=json_decode((string)$row['ai_summary_json'],true);
    if(!empty($row['conversion_json']))$conversion=json_decode((string)$row['conversion_json'],true);
    if(!is_array($analysis))$analysis=[];
    if(!is_array($conversion))$conversion=[];

    $complete=(string)$row['scan_status']==='done' && in_array((string)($row['ai_status']??''),['done','fallback'],true);
    $captured=!empty($row['captured_at']);
    $unlocked=$unlocked||$captured;

    $result=null;
    if($complete && is_array($display)){
        $allFindings=(array)($display['findings']??[]);
        $visibleCount=$unlocked?min(14,count($allFindings)):min(4,count($allFindings));
        $result=[
            'score'=>(int)($display['overall']??0),
            'scores'=>[
                'seo'=>(int)($display['seo']??0),
                'performance'=>(int)($display['performance']??0),
                'security'=>(int)($display['security']??0),
                'accessibility'=>(int)($display['accessibility']??0),
                'best_practices'=>(int)($display['bestPractices']??0),
                'conversion'=>(int)($conversion['score']??0),
            ],
            'analysis'=>$analysis,
            'findings'=>array_values(array_slice($allFindings,0,$visibleCount)),
            'findings_total'=>count($allFindings),
            'findings_hidden'=>max(0,count($allFindings)-$visibleCount),
            'unlocked'=>$unlocked,
            'ai_used'=>(string)($analysis['source']??'')==='ai',
        ];
    }

    return [
        'ok'=>true,
        'host'=>(string)$row['host'],
        'scan'=>$scan,
        'progress'=>$progress,
        'events'=>array_slice($events,-8),
        'complete'=>$complete,
        'captured'=>$captured,
        'result'=>$result,
        'error'=>(string)($row['last_error']??''),
    ];
}

/**
 * Allowlisted marketing attribution for visitors who voluntarily submit
 * a diagnostic contact. No click IDs, IPs, cookies or arbitrary query strings.
 */
function cot_si_public_utm(array $data): array
{
    $out=[];
    foreach(['utm_source'=>45,'utm_medium'=>45,'utm_campaign'=>100,
             'utm_content'=>80,'utm_term'=>80] as $field=>$max){
        $raw=trim((string)($data[$field]??''));
        if($raw===''||str_contains($raw,'@')||preg_match('/\\d{9,}/',$raw))continue;
        $text=mb_strtolower($raw,'UTF-8');
        if(function_exists('iconv')){
            $ascii=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$text);
            if(is_string($ascii)&&$ascii!=='')$text=$ascii;
        }
        $slug=trim(preg_replace('/[^a-z0-9_-]+/','-',$text)??'', '-_');
        if($slug!=='')$out[$field]=mb_substr($slug,0,$max,'UTF-8');
    }
    return isset($out['utm_source'],$out['utm_medium'],$out['utm_campaign'])
        ?$out:[];
}

function cot_si_public_capture(string $token,array $data): array
{
    cot_si_public_origin_guard();
    $row=cot_si_public_request_by_token($token);
    if(!$row) throw new RuntimeException('Análise expirada ou não encontrada.');

    $name=trim(strip_tags((string)($data['name']??'')));
    $company=trim(strip_tags((string)($data['company']??'')));
    $sectorInput=trim((string)($data['sector']??''));
    $sector=cot_si_offer_sector($sectorInput);
    $phone=trim(strip_tags((string)($data['phone']??'')));
    $email=trim((string)($data['email']??''));
    $hp=trim((string)($data['company_site']??''));
    if($hp!=='') throw new RuntimeException('Solicitação inválida.');
    if(mb_strlen($name)<2) throw new RuntimeException('Informe seu nome.');
    if(mb_strlen($phone)<8) throw new RuntimeException('Informe um WhatsApp válido.');
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Informe um e-mail válido.');

    $name=mb_substr($name,0,190);$company=mb_substr($company,0,190);$phone=mb_substr($phone,0,80);$email=mb_substr($email,0,190);
    $scan=adm_site_intelligence_scan_row((int)$row['scan_id']);
    if(!$scan) throw new RuntimeException('Diagnóstico não encontrado.');
    $display=adm_site_intelligence_display_model($scan);
    $analysis=json_decode((string)($scan['ai_summary_json']??'{}'),true);if(!is_array($analysis))$analysis=[];
    if($sectorInput===''){
        $evidence=implode(' ',[
            (string)($scan['host']??''),(string)($analysis['headline']??''),
            (string)($analysis['summary']??''),
            mb_substr((string)($scan['raw_json']??''),0,900),
        ]);
        $sector=cot_si_offer_infer_sector($evidence);
    }
    $payload=[
        'origin'=>'Diagnóstico Público Cotativa',
        'company'=>$company,
        'sector'=>$sector,
        'website'=>(string)$scan['target_url'],
        'scan_id'=>(int)$scan['id'],
        'score'=>(int)($display['overall']??0),
        'ai'=>$analysis,
    ];

    $genericLeadId=(int)($row['generic_lead_id']??0);
    $utmJson=json_encode(cot_si_public_utm($data),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}';
    if($genericLeadId<=0 && adm_table_exists('leads')){
        adm_db()->prepare("INSERT INTO leads(name,email,phone,source,page_url,utm_json,status,payload_json,created_at,updated_at)
            VALUES(?,?,?,'site_intelligence_public','/diagnostico-site.php',?,'new',?,NOW(),NOW())")
            ->execute([$name,$email,$phone,$utmJson,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
        $genericLeadId=(int)adm_db()->lastInsertId();
    }

    $prospectorLeadId=(int)($row['prospector_lead_id']??0);
    if($prospectorLeadId<=0 && adm_table_exists('prospector_leads')){
        $sourceId='diag-'.(int)$row['id'];
        $leadName=$company!==''?$company:$name;
        $score=max(70,min(100,70+(int)round((100-(int)($display['overall']??0))*.2)));
        $tags=[
            'origin'=>'diagnostico_publico_cotativa',
            'contact_name'=>$name,
            'scan_id'=>(int)$scan['id'],
            'declared_interest'=>true,
            'sector'=>$sector,
            'sector_label'=>cot_si_offer_sector_label($sector),
        ];
        adm_db()->prepare("INSERT INTO prospector_leads(
            source,source_type,source_id,name,category,address,city,state,phone,email,website,lat,lng,osm_url,score,status,notes,source_tags_json,
            first_found_at,last_found_at,created_by,created_at,updated_at
        ) VALUES('inbound','diagnostic',?,?,?,'','','',?,?,?,NULL,NULL,'',?,'qualified',?,?,NOW(),NOW(),NULL,NOW(),NOW())
        ON DUPLICATE KEY UPDATE name=VALUES(name),phone=VALUES(phone),email=VALUES(email),website=VALUES(website),
            score=GREATEST(score,VALUES(score)),status=IF(status='new','qualified',status),source_tags_json=VALUES(source_tags_json),
            last_found_at=NOW(),updated_at=NOW()")
            ->execute([
                $sourceId,mb_substr($leadName,0,255),mb_substr(cot_si_offer_sector_label($sector),0,160),
                $phone,$email,mb_substr((string)$scan['target_url'],0,500),$score,
                'Lead inbound solicitou o diagnóstico completo da Cotativa.',
                json_encode($tags,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            ]);
        $st=adm_db()->prepare("SELECT id FROM prospector_leads WHERE source='inbound' AND source_type='diagnostic' AND source_id=? LIMIT 1");
        $st->execute([$sourceId]);$prospectorLeadId=(int)($st->fetchColumn()?:0);

        if($prospectorLeadId>0 && adm_table_exists('prospector_intelligence')){
            $audit=[
                'source'=>'site_intelligence_public',
                'scan_id'=>(int)$scan['id'],
                'scores'=>[
                    'overall'=>(int)($display['overall']??0),
                    'seo'=>(int)($display['seo']??0),
                    'performance'=>(int)($display['performance']??0),
                    'security'=>(int)($display['security']??0),
                ],
                'findings'=>array_slice((array)($display['findings']??[]),0,12),
            ];
            adm_db()->prepare("INSERT INTO prospector_intelligence(
                lead_id,website_url,website_status,website_quality_score,website_audit_json,ai_analysis_json,ai_model,analyzed_at,created_at,updated_at
            ) VALUES(?,?,'reachable',?,?,?,?,NOW(),NOW(),NOW())
            ON DUPLICATE KEY UPDATE website_url=VALUES(website_url),website_status='reachable',
                website_quality_score=VALUES(website_quality_score),website_audit_json=VALUES(website_audit_json),
                ai_analysis_json=VALUES(ai_analysis_json),ai_model=VALUES(ai_model),analyzed_at=NOW(),updated_at=NOW()")
                ->execute([
                    $prospectorLeadId,(string)$scan['target_url'],(int)($display['overall']??0),
                    json_encode($audit,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                    json_encode($analysis,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                    (string)($scan['ai_model']??''),
                ]);
        }
    }

    adm_db()->prepare("UPDATE site_intelligence_public_requests
        SET generic_lead_id=?,prospector_lead_id=?,captured_at=COALESCE(captured_at,NOW()),updated_at=NOW()
        WHERE id=?")->execute([$genericLeadId?:null,$prospectorLeadId?:null,(int)$row['id']]);

    if(empty($row['captured_at'])){
        try{cot_si_offer_mail_queue((int)$row['id']);}catch(Throwable $e){adm_log('SITE_DIAGNOSTIC_MAIL_QUEUE_ERROR',['request_id'=>(int)$row['id'],'error'=>$e->getMessage()]);}
    }

    adm_log('SITE_INTELLIGENCE_PUBLIC_LEAD_CAPTURED',[
        'request_id'=>(int)$row['id'],'scan_id'=>(int)$scan['id'],'prospector_lead_id'=>$prospectorLeadId,'generic_lead_id'=>$genericLeadId
    ]);

    return cot_si_public_status($token,true);
}

/**
 * After capture, reveal a tailored but non-binding commercial offer.
 * Public token is high entropy and expires with the technical scan.
 * No extra provider call or second crawler run.
 */
function cot_si_public_proposal(string $token): array
{
    $row=cot_si_public_request_by_token($token);
    if(!$row || empty($row['captured_at']) || (int)($row['generic_lead_id']??0)<=0){
        throw new RuntimeException('O diagnóstico completo ainda não foi liberado.');
    }
    // Commercial PII may only be read in the same anonymous browser session
    // that originally requested this high-entropy public token.
    $sessionKey=cot_si_public_session_key();
    if($sessionKey==='' || !hash_equals((string)($row['session_key']??''),$sessionKey)){
        throw new RuntimeException('Abra a proposta na mesma sessão utilizada para o diagnóstico.');
    }
    $st=adm_db()->prepare('SELECT name,email,phone,payload_json FROM leads WHERE id=? LIMIT 1');
    $st->execute([(int)$row['generic_lead_id']]);$lead=$st->fetch();
    if(!$lead)throw new RuntimeException('Contato não encontrado para este diagnóstico.');
    $p=json_decode((string)($lead['payload_json']??'{}'),true);if(!is_array($p))$p=[];
    $scan=adm_site_intelligence_scan_row((int)$row['scan_id']);
    if(!$scan || (string)($scan['status']??'')!=='done')throw new RuntimeException('Análise técnica ainda não concluída.');
    $display=adm_site_intelligence_display_model($scan);
    $analysis=json_decode((string)($scan['ai_summary_json']??'{}'),true);if(!is_array($analysis))$analysis=[];
    $conversion=json_decode((string)($scan['conversion_json']??'{}'),true);if(!is_array($conversion))$conversion=[];
    $offer=cot_si_offer_build((string)($p['sector']??'outros'),[
        'overall'=>(int)($display['overall']??0),'seo'=>(int)($display['seo']??0),
        'performance'=>(int)($display['performance']??0),'security'=>(int)($display['security']??0),
        'conversion'=>(int)($conversion['score']??0),
    ],$analysis,$conversion,(string)$row['host']);
    return [
        'ok'=>true,'host'=>(string)$row['host'],
        'name'=>mb_substr((string)($lead['name']??''),0,100),
        'company'=>mb_substr((string)($p['company']??''),0,150),
        'offer'=>$offer,
        'scores'=>[
            'overall'=>(int)($display['overall']??0),
            'seo'=>(int)($display['seo']??0),
            'conversion'=>(int)($conversion['score']??0),
        ],
    ];
}
