<?php

declare(strict_types=1);

require_once __DIR__.'/seo_suggestion_guard.php';

function adm_word_count(string $s): int { $s=trim(strip_tags($s)); return $s===''?0:count(preg_split('/\s+/u',$s,-1,PREG_SPLIT_NO_EMPTY)); }
function adm_seo_audit_segment(array $s,array $freq): array {
    $issues=[];$technical=100;$content=100;$original=100;$links=60;
    $p=json_decode((string)($s['payload_json']??'{}'),true)?:[];$title='Marketing Digital para '.($s['name']??'').' | Cotativa';$desc='Estratégia digital para '.($s['name']??'').'.';
    if(mb_strlen($title)<30||mb_strlen($title)>65){$technical-=12;$issues[]='Ajustar comprimento do title.';} if(mb_strlen($desc)<80){$technical-=12;$issues[]='Meta description curta e genérica.';}
    if(empty($s['indexable'])){$technical-=30;$issues[]='Página marcada como não indexável.';}
    $blocks=['hero_subtitle','challenge_copy','opportunity_copy','strategy_copy','cta_line'];$words=0;$dupBlocks=0;
    foreach($blocks as $b){$v=trim((string)($s[$b]??''));$words+=adm_word_count($v);if($v===''){$content-=10;$issues[]='Bloco '.$b.' vazio.';}elseif(($freq[$b][$v]??0)>8){$dupBlocks++;}}
    if($words<120){$content-=25;$issues[]='Conteúdo principal pouco desenvolvido.';}
    if($dupBlocks>=3){$original-=45;$issues[]='Múltiplos blocos repetidos em muitos segmentos.';}elseif($dupBlocks===2){$original-=30;$issues[]='Dois blocos com alta repetição editorial.';}elseif($dupBlocks===1){$original-=15;$issues[]='Um bloco com alta repetição editorial.';}
    $services=json_decode((string)($s['services_json']??'[]'),true)?:[]; if(count($services)<2){$links-=15;$issues[]='Poucas relações de soluções para linkagem interna.';}
    $score=(int)round($technical*.32+$content*.30+$original*.28+$links*.10);$status=$score>=85?'excelente':($score>=70?'bom':($score>=55?'revisar':'prioridade_alta'));
    return ['score'=>max(0,$score),'technical'=>max(0,$technical),'content'=>max(0,$content),'originality'=>max(0,$original),'links'=>max(0,$links),'similarity'=>100-max(0,$original),'status'=>$status,'issues'=>$issues];
}
function adm_run_local_seo_audit(): array {
    $rows=adm_db()->query("SELECT s.*,p.id page_id FROM segments s LEFT JOIN pages p ON p.page_type='segment' AND p.entity_slug=s.slug ORDER BY s.id")->fetchAll();$freq=[];
    foreach(['hero_subtitle','challenge_copy','opportunity_copy','strategy_copy','cta_line'] as $b){$freq[$b]=[];foreach($rows as $s){$v=trim((string)($s[$b]??''));if($v!=='')$freq[$b][$v]=($freq[$b][$v]??0)+1;}}
    $ins=adm_db()->prepare('INSERT INTO seo_audits(page_id,score,technical_score,content_score,originality_score,links_score,similarity_score,issues_json,status,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,NOW(),NOW())');$counts=[];
    foreach($rows as $s){$a=adm_seo_audit_segment($s,$freq);$ins->execute([$s['page_id']?:null,$a['score'],$a['technical'],$a['content'],$a['originality'],$a['links'],$a['similarity'],json_encode($a['issues'],JSON_UNESCAPED_UNICODE),$a['status']]);$counts[$a['status']]=($counts[$a['status']]??0)+1;}
    adm_set_setting('seo_last_audit',adm_now());return ['total'=>count($rows),'counts'=>$counts];
}
function adm_latest_seo_rows(int $limit=100): array {
    $sql="SELECT p.id page_id,p.route,p.entity_slug,p.title,a.score,a.technical_score,a.content_score,a.originality_score,a.links_score,a.similarity_score,a.status,a.issues_json,a.created_at,sc.clicks,sc.impressions,sc.position,ix.coverage_state FROM pages p JOIN seo_audits a ON a.id=(SELECT a2.id FROM seo_audits a2 WHERE a2.page_id=p.id ORDER BY a2.id DESC LIMIT 1) LEFT JOIN search_console_metrics sc ON sc.page_id=p.id LEFT JOIN indexation_status ix ON ix.page_id=p.id WHERE p.page_type='segment' ORDER BY (a.status='prioridade_alta') DESC, sc.impressions DESC, a.score ASC LIMIT ".max(1,min(600,$limit)); return adm_db()->query($sql)->fetchAll();
}
function adm_ai_daily_calls(): int { $st=adm_db()->prepare("SELECT calls FROM ai_usage WHERE usage_date=CURDATE() AND provider='gemini'");$st->execute();return (int)($st->fetchColumn()?:0); }
function adm_ai_increment(): void { adm_db()->exec("INSERT INTO ai_usage(usage_date,provider,calls,updated_at) VALUES(CURDATE(),'gemini',1,NOW()) ON DUPLICATE KEY UPDATE calls=calls+1,updated_at=NOW()"); }
function adm_gemini_review_segment(int $segmentId): array
{
    require_once __DIR__.'/gemini.php';
    if($segmentId<=0)throw new RuntimeException('Segmento inválido para revisão SEO.');
    $st=adm_db()->prepare("SELECT s.*,p.id page_id,p.title page_title,p.description page_description,
       sc.clicks,sc.impressions,sc.position,ix.coverage_state
       FROM segments s
       LEFT JOIN pages p ON p.page_type='segment' AND p.entity_slug=s.slug
       LEFT JOIN search_console_metrics sc ON sc.page_id=p.id
       LEFT JOIN indexation_status ix ON ix.page_id=p.id WHERE s.id=?");
    $st->execute([$segmentId]);$s=$st->fetch();
    if(!$s)throw new RuntimeException('Segmento não encontrado.');

    // Unique DB claim BEFORE quota checks and Gemini calls protects all workers.
    $claim=adm_seo_suggestion_claim($segmentId);
    if(!$claim['created']){
        adm_log('SEO_SUGGESTION_DUPLICATE_SKIPPED',[
            'segment_id'=>$segmentId,'suggestion_id'=>(int)($claim['suggestion_id']??0),
            'reason'=>$claim['reason']
        ]);
        return [
            'summary'=>'Este nicho já possui revisão SEO registrada ou em geração.',
            'duplicate_skipped'=>true,
            'suggestion_id'=>(int)($claim['suggestion_id']??0),
        ];
    }

    try{
        $limit=(int)adm_setting('gemini_daily_limit',20);
        if(adm_ai_daily_calls()>=$limit)
            throw new RuntimeException('Limite interno diário do Gemini atingido.');
        $prompt="Você é um revisor editorial de SEO. Analise a página de segmento da Cotativa sem inventar dados factuais sobre a empresa. Retorne SOMENTE JSON válido, sem markdown, com as chaves: summary (string curta), risks (array), opportunities (array), title_suggestion, description_suggestion, intro_suggestion, faq_suggestions (array de objetos question/answer), internal_link_suggestions (array de strings), priority (alta|media|baixa). Preserve intenção comercial, evite conteúdo genérico e diferencie o nicho. DADOS:\\n"
          .json_encode([
            'name'=>$s['name'],'category'=>$s['category'],'objective'=>$s['objective'],
            'hero_subtitle'=>$s['hero_subtitle'],'challenge_copy'=>$s['challenge_copy'],
            'opportunity_copy'=>$s['opportunity_copy'],'strategy_copy'=>$s['strategy_copy'],
            'cta_line'=>$s['cta_line'],'services'=>json_decode((string)$s['services_json'],true),
            'search_console'=>['clicks'=>$s['clicks'],'impressions'=>$s['impressions'],
                'position'=>$s['position'],'coverage'=>$s['coverage_state']]
          ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        $r=adm_gemini_request($prompt,null,null,null,null,'seo_optimization');
        if(!$r['ok'])throw new RuntimeException((string)($r['message']??'Gemini indisponível.'));
        adm_ai_increment();
        $text=trim((string)($r['detail']??''));
        $text=preg_replace('/^\x60\x60\x60(?:json)?\\s*|\\s*\x60\x60\x60$/u','',$text);
        $json=json_decode((string)$text,true);
        if(!is_array($json))$json=['summary'=>$text,'raw'=>$text];
        $hash=hash('sha256',$prompt);
        $db=adm_db();
        $insert=$db->prepare("INSERT INTO ai_suggestions
            (page_id,segment_id,suggestion_type,status,model,input_hash,
             summary,result_json,created_at)
            VALUES(?,?,'seo_review','pending',?,?,?,?,NOW())");
        $insert->execute([
            $s['page_id']?:null,$segmentId,$r['model']??'', $hash,
            (string)($json['summary']??'Revisão Gemini'),
            json_encode($json,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)
        ]);
        $id=(int)$db->lastInsertId();
        adm_seo_suggestion_complete($segmentId,$id);
        $json['suggestion_id']=$id;
        return $json;
    }catch(Throwable $e){
        // Failed generation can be retried; never release a saved review.
        try{
            if(adm_seo_suggestion_existing($segmentId)===null)
                adm_seo_suggestion_release($segmentId);
        }catch(Throwable $ignored){}
        throw $e;
    }
}
