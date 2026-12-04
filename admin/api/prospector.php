<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/core.php';
if(!adm_installed()){http_response_code(503);exit;}
require dirname(__DIR__).'/app/migrations.php';
adm_run_migrations();
require dirname(__DIR__).'/app/deploy_center.php';
require dirname(__DIR__).'/app/gemini.php';
require dirname(__DIR__).'/app/site_intelligence.php';
require dirname(__DIR__).'/app/prospector.php';

adm_require_auth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){
    http_response_code(405);
    echo json_encode(['ok'=>false,'message'=>'Metodo nao permitido.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}
if(strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH']??''))!=='xmlhttprequest'){
    http_response_code(400);
    echo json_encode(['ok'=>false,'message'=>'Requisicao AJAX invalida.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

adm_csrf_check();
$action=(string)($_POST['action']??'');

try{
    if($action==='strategy_ai_assist'){
        $kind=trim((string)($_POST['kind']??''));
        $raw=(string)($_POST['payload']??'');
        if($raw===''||strlen($raw)>12000) throw new RuntimeException('Dados insuficientes para a sugestão da IA.');
        $payload=json_decode($raw,true);
        if(!is_array($payload)) throw new RuntimeException('Dados inválidos para a sugestão da IA.');
        $result=adm_prospector_strategy_ai_assist($kind,$payload);
        echo json_encode([
            'ok'=>true,
            'message'=>'Sugestão da IA preparada. Revise antes de salvar.',
            'suggestion'=>$result
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='strategy_niche_save'){
        $result=adm_prospector_strategy_niche_save(
            max(0,(int)($_POST['id']??0)),
            trim((string)($_POST['name']??'')),
            (string)($_POST['variations']??''),
            (int)($_POST['priority']??3),
            (string)($_POST['active']??'1')==='1',
            trim((string)($_POST['notes']??''))
        );
        echo json_encode(['ok'=>true,'message'=>'Nicho salvo na estratégia comercial.','strategy'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='strategy_region_save'){
        $result=adm_prospector_strategy_region_save(
            max(0,(int)($_POST['id']??0)),
            trim((string)($_POST['name']??'')),
            trim((string)($_POST['location_text']??'')),
            trim((string)($_POST['city']??'')),
            trim((string)($_POST['state']??'')),
            (int)($_POST['radius_km']??10),
            (int)($_POST['priority']??3),
            (string)($_POST['active']??'1')==='1',
            trim((string)($_POST['notes']??''))
        );
        echo json_encode(['ok'=>true,'message'=>'Região salva na estratégia comercial.','strategy'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='strategy_toggle'){
        $result=adm_prospector_strategy_toggle(
            trim((string)($_POST['kind']??'')),
            max(0,(int)($_POST['id']??0)),
            (string)($_POST['active']??'0')==='1'
        );
        echo json_encode(['ok'=>true,'message'=>'Estratégia atualizada.','strategy'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='local_intelligence_budget_save'){
        $budget=(int)($_POST['daily_budget']??0);
        $result=adm_prospector_local_set_web_budget($budget);
        echo json_encode([
            'ok'=>true,
            'message'=>'Limite de auditoria local atualizado.',
            'data'=>$result
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='local_intelligence_batch'){
        $searchId=max(0,(int)($_POST['search_id']??0));
        $limit=max(1,min(8,(int)($_POST['limit']??6)));
        $result=adm_prospector_local_batch($searchId,$limit);
        echo json_encode([
            'ok'=>true,'message'=>'Inteligência local aplicada sem APIs de IA pagas.',
            'data'=>$result
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='history_open'){
        $searchId=max(0,(int)($_POST['search_id']??0));
        $payload=adm_prospector_search_payload_by_id($searchId);
        echo json_encode(['ok'=>true,'data'=>$payload],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='search'){
        $segment=trim((string)($_POST['segment']??''));
        $location=trim((string)($_POST['location']??''));
        $radius=(int)($_POST['radius_km']??20);
        $nicheId=max(0,(int)($_POST['niche_id']??0));
        $regionId=max(0,(int)($_POST['region_id']??0));
        $result=adm_prospector_search($segment,$location,$radius,$nicheId,$regionId);
        if(!empty($result['search_run_id'])){
            $result['search_run']=adm_prospector_search_run_row((int)$result['search_run_id']);
        }
        echo json_encode(['ok'=>true,'message'=>$result['count'].' empresa(s) encontrada(s).','data'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='save'){
        $raw=(string)($_POST['company']??'');
        if($raw==='' || strlen($raw)>60000) throw new RuntimeException('Dados da empresa invalidos.');
        $company=json_decode($raw,true);
        if(!is_array($company)) throw new RuntimeException('Dados da empresa invalidos.');
        $lead=adm_prospector_save($company);
        $runId=max(0,(int)($company['search_run_id']??0));
        echo json_encode([
            'ok'=>true,
            'message'=>'Oportunidade salva na carteira comercial.',
            'lead'=>$lead,
            'stats'=>adm_prospector_stats(),
            'search_run'=>$runId>0?adm_prospector_search_run_row($runId):null
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='status'){
        $lead=adm_prospector_status((int)($_POST['lead_id']??0),trim((string)($_POST['status']??'')));
        echo json_encode(['ok'=>true,'message'=>'Status comercial atualizado.','lead'=>$lead,'stats'=>adm_prospector_stats()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='analyze'){
        $raw=(string)($_POST['company']??'');
        if($raw==='' || strlen($raw)>60000) throw new RuntimeException('Dados da empresa invalidos.');
        $company=json_decode($raw,true);
        if(!is_array($company)) throw new RuntimeException('Dados da empresa invalidos.');
        $lead=adm_prospector_analyze($company);
        $runId=max(0,(int)($company['search_run_id']??0));
        echo json_encode([
            'ok'=>true,
            'message'=>'Analise comercial concluida.',
            'lead'=>$lead,
            'stats'=>adm_prospector_stats(),
            'search_run'=>$runId>0?adm_prospector_search_run_row($runId):null
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='site_intelligence_status'){
        $leadId=(int)($_POST['lead_id']??0);
        if($leadId<=0) throw new RuntimeException('Oportunidade inválida.');
        $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
        $q->execute([$leadId]);$row=$q->fetch();
        if(!$row) throw new RuntimeException('Oportunidade não encontrada.');

        $intel=adm_prospector_intelligence_for_lead($leadId);
        $si=(array)($intel['site_intelligence']??[]);
        if(in_array((string)($si['scan_status']??''),['remote_queued','running'],true)){
            try{adm_site_intelligence_poll_remote(1);}catch(Throwable $e){
                adm_log('PROSPECTOR_SITE_INTELLIGENCE_POLL_ERROR',['lead_id'=>$leadId,'error'=>$e->getMessage()]);
            }
        }

        $lead=adm_prospector_public_lead($row);
        echo json_encode(['ok'=>true,'message'=>'Site Intelligence sincronizado.','lead'=>$lead],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='retry_client_sync'){
        $leadId=(int)($_POST['lead_id']??0);
        if($leadId<=0) throw new RuntimeException('Oportunidade inválida.');
        try{
            $sync=adm_prospector_convert_to_client($leadId);
        }catch(Throwable $e){
            $msg=mb_substr($e->getMessage(),0,950);
            try{
                adm_db()->prepare("UPDATE prospector_leads SET client_sync_status='error',client_sync_error=?,updated_at=NOW() WHERE id=?")
                    ->execute([$msg,$leadId]);
            }catch(Throwable){}
            throw $e;
        }
        $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
        $q->execute([$leadId]);$row=$q->fetch();
        if(!$row) throw new RuntimeException('Oportunidade não encontrada após sincronização.');
        $lead=adm_prospector_public_lead($row);
        echo json_encode([
            'ok'=>true,
            'message'=>'Cliente vinculado ao Billing com histórico preservado.',
            'lead'=>$lead,
            'sync'=>$sync,
            'stats'=>adm_prospector_stats()
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='restart_site_intelligence'){
        $leadId=(int)($_POST['lead_id']??0);
        $result=adm_prospector_site_intelligence_restart($leadId);
        $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
        $q->execute([$leadId]);$row=$q->fetch();
        if(!$row) throw new RuntimeException('Oportunidade não encontrada após reinício.');
        $lead=adm_prospector_public_lead($row);
        $newStatus=(string)($result['scan_status']??'');
        echo json_encode([
            'ok'=>true,
            'message'=>in_array($newStatus,['queued','dispatching','remote_queued','running'],true)
                ?'Diagnóstico anterior encerrado. Novo scan técnico iniciado do zero.'
                :'Diagnóstico anterior liberado, mas o novo scan ainda não iniciou: '.(string)($result['domain_reason']??'verifique o Technical Engine.'),
            'lead'=>$lead,
            'site_intelligence'=>$result
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='force_site_intelligence'){
        $leadId=(int)($_POST['lead_id']??0);
        $result=adm_prospector_site_intelligence_force($leadId);
        $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
        $q->execute([$leadId]);$row=$q->fetch();
        if(!$row) throw new RuntimeException('Oportunidade não encontrada após aprofundamento.');
        $lead=adm_prospector_public_lead($row);
        echo json_encode([
            'ok'=>true,
            'message'=>!empty($result['cached'])
                ?'Diagnóstico técnico recente reaproveitado.'
                :'Aprofundamento técnico iniciado.',
            'lead'=>$lead,
            'site_intelligence'=>$result
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='prepare_outreach'){
        $leadId=(int)($_POST['lead_id']??0);
        $result=function_exists('adm_prospector_opportunity_agent_prepare')?adm_prospector_opportunity_agent_prepare($leadId):adm_prospector_prepare_outreach($leadId);
        echo json_encode(['ok'=>true,'message'=>'Abordagem comercial preparada.']+$result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='refresh_opportunity'){
        $leadId=(int)($_POST['lead_id']??0);
        $result=adm_prospector_refresh_opportunity($leadId);
        echo json_encode([
            'ok'=>true,
            'message'=>'Diagnóstico, score e abordagem atualizados.',
            'stats'=>adm_prospector_stats()
        ]+$result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='whatsapp_opened'){
        $leadId=(int)($_POST['lead_id']??0);
        $message=trim((string)($_POST['message']??''));
        $result=adm_prospector_whatsapp_record($leadId,'whatsapp_opened',$message);
        echo json_encode(['ok'=>true,'message'=>'WhatsApp aberto e abordagem iniciada registrada.']+$result+['stats'=>adm_prospector_stats()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='whatsapp_sent'){
        $leadId=(int)($_POST['lead_id']??0);
        $message=trim((string)($_POST['message']??''));
        $result=adm_prospector_whatsapp_record($leadId,'whatsapp_sent',$message);
        echo json_encode(['ok'=>true,'message'=>'WhatsApp confirmado como enviado.']+$result+['stats'=>adm_prospector_stats()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='send_outreach_email'){
        $leadId=(int)($_POST['lead_id']??0);
        $result=adm_prospector_send_outreach_email($leadId);
        echo json_encode(['ok'=>true,'message'=>'E-mail enviado pelo sistema interno da Cotativa.']+$result+['stats'=>adm_prospector_stats()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    if($action==='poll_overture'){
        $result=adm_prospector_overture_poll(trim((string)($_POST['request_id']??'')));
        $runId=max(0,(int)($_POST['search_run_id']??0));
        if($runId>0 && (string)($result['status']??'')==='done' && is_array($result['data']??null)){
            adm_prospector_search_run_update($runId,(array)$result['data']);
            $result['data']['search_run_id']=$runId;
            $result['data']['search_run']=adm_prospector_search_run_row($runId);
        }
        echo json_encode(['ok'=>true]+$result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }

    throw new RuntimeException('Acao do Prospector nao reconhecida.');
}catch(Throwable $e){
    http_response_code(400);
    adm_log('PROSPECTOR_API_ERROR',['action'=>$action,'error'=>$e->getMessage()]);
    echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
