<?php

declare(strict_types=1);

function adm_radar_editorial_schema(): array
{
    $arr=static function(int $min=0,int $max=0): array{
        $schema=['type'=>'array','items'=>['type'=>'string']];
        if($min>0) $schema['minItems']=$min;
        if($max>0) $schema['maxItems']=$max;
        return $schema;
    };
    return [
        'type'=>'object',
        'properties'=>[
            'title'=>['type'=>'string'],
            'description'=>['type'=>'string'],
            'category_slug'=>['type'=>'string'],
            'cluster_slug'=>['type'=>'string'],
            'journey_stage'=>['type'=>'string'],
            'content_kind'=>['type'=>'string'],
            'reading_time'=>['type'=>'string'],
            'sections'=>$arr(5,7),
            'faq'=>$arr(3,5),
            'image_prompt'=>['type'=>'string'],
            'internal_image_prompts'=>$arr(2,4),
            'visual_plan'=>['type'=>'string'],
            'social_angle'=>['type'=>'string'],
        ],
        'required'=>['title','description','category_slug','cluster_slug','journey_stage','content_kind','reading_time','sections','faq','image_prompt','internal_image_prompts','visual_plan','social_angle'],
    ];
}

function adm_radar_slugify(string $value): string
{
    $value=trim($value);
    if(function_exists('iconv')){
        $x=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$value);
        if(is_string($x)&&$x!=='') $value=$x;
    }
    $value=strtolower($value);
    $value=preg_replace('/[^a-z0-9]+/','-',$value)??'';
    return trim($value,'-');
}

function adm_radar_category_map(): array
{
    $out=[];
    foreach(adm_radar_categories() as $c) $out[(string)$c['slug']]=$c;
    return $out;
}

function adm_radar_recent_titles(int $limit=40): array
{
    $rows=adm_db()->query("SELECT title FROM articles ORDER BY id DESC LIMIT ".max(1,min(100,$limit)))->fetchAll(PDO::FETCH_COLUMN)?:[];
    return array_values(array_filter(array_map('strval',$rows)));
}

function adm_radar_similarity_score(string $title,string $description): array
{
    $needle=adm_radar_slugify($title.' '.$description);
    $tokens=array_values(array_unique(array_filter(explode('-',$needle),static fn($x)=>strlen($x)>=4)));
    $best=['score'=>0.0,'title'=>''];
    if(!$tokens) return $best;
    $rows=adm_db()->query("SELECT title,payload_json FROM articles ORDER BY id DESC LIMIT 120")->fetchAll()?:[];
    foreach($rows as $row){
        $p=json_decode((string)($row['payload_json']??''),true)?:[];
        $hay=adm_radar_slugify((string)$row['title'].' '.(string)($p['description']??''));
        $matches=0;
        foreach($tokens as $t) if(str_contains($hay,$t)) $matches++;
        $score=($matches/max(1,count($tokens)))*100;
        if($score>$best['score']) $best=['score'=>round($score,1),'title'=>(string)$row['title']];
    }
    return $best;
}

function adm_radar_parse_sections(array $rows): array
{
    $out=[];
    foreach($rows as $line){
        $line=trim((string)$line);
        if($line==='') continue;
        [$h2,$p]=array_pad(explode('|||',$line,2),2,'');
        $h2=trim($h2);$p=trim($p);
        if($h2!==''&&$p!=='') $out[]=['h2'=>$h2,'p'=>$p];
    }
    return $out;
}

function adm_radar_word_count(string $text): int
{
    $parts=preg_split('/\s+/u',trim(strip_tags($text)))?:[];
    return count(array_values(array_filter($parts,static fn($v)=>trim((string)$v)!=='')));
}

function adm_radar_editorial_quality_gate(array $data,array $sections,array $faq,array $similarity): array
{
    $score=100;$issues=[];$notes=[];
    $title=trim((string)($data['title']??''));
    $description=trim((string)($data['description']??''));
    $titleLen=mb_strlen($title);
    $descLen=mb_strlen($description);

    if($titleLen<28||$titleLen>96){$score-=12;$issues[]='título fora do padrão editorial';}
    if($descLen<110||$descLen>175){$score-=12;$issues[]='description fora do padrão';}
    if(count($sections)<5||count($sections)>7){$score-=25;$issues[]='estrutura precisa ter 5 a 7 blocos';}
    if(count($faq)<3||count($faq)>5){$score-=15;$issues[]='FAQ precisa ter 3 a 5 itens';}

    $sectionWords=[];$validSections=0;$totalWords=0;
    foreach($sections as $section){
        $wc=adm_radar_word_count((string)($section['p']??''));
        $sectionWords[]=$wc;$totalWords+=$wc;
        if($wc>=45&&$wc<=125) $validSections++;
        $h2Len=mb_strlen(trim((string)($section['h2']??'')));
        if($h2Len<8||$h2Len>90) $score-=3;
    }
    if($sections){
        $ratio=$validSections/max(1,count($sections));
        if($ratio<0.8){$score-=14;$notes[]='blocos com profundidade irregular';}
    }
    $depthStatus='ideal';
    if($totalWords<220||$totalWords>1100){
        $score-=25;
        $issues[]='profundidade total crítica ('.$totalWords.' palavras)';
        $depthStatus='blocked';
    }elseif($totalWords<300||$totalWords>900){
        // Faixa fora do ideal reduz a nota, mas não bloqueia sozinha um conteúdo
        // que ainda supera o score mínimo. Evita retry inútil em artigos bons.
        $score-=12;
        $notes[]='profundidade total fora da faixa ideal ('.$totalWords.' palavras; alvo 300–900)';
        $depthStatus='warning';
    }

    $internal=array_values(array_filter(array_map('trim',array_map('strval',(array)($data['internal_image_prompts']??[])))));
    if(count($internal)<2||count($internal)>4){$score-=8;$notes[]='plano visual incompleto';}

    $socialAngle=trim((string)($data['social_angle']??''));
    if(mb_strlen($socialAngle)<20){$score-=5;$notes[]='ângulo social fraco';}

    $sim=(float)($similarity['score']??0);
    if($sim>=72){$score-=35;$issues[]='similaridade editorial alta';}
    elseif($sim>=58){$score-=10;$notes[]='similaridade moderada';}

    $allText=mb_strtolower($title.' '.$description.' '.implode(' ',array_map(static fn($s)=>(string)($s['h2']??'').' '.(string)($s['p']??''),$sections)));
    if(preg_match('/\b(lorem ipsum|texto de teste|placeholder|resultado garantido|primeiro lugar garantido|vendas garantidas|faturamento garantido)\b/iu',$allText)){
        $score-=45;$issues[]='placeholder ou promessa indevida';
    }

    $score=max(0,min(100,$score));
    $min=max(70,min(95,(int)adm_setting('radar_editorial_quality_min_score',82)));
    return [
        'ok'=>$score>=$min&&!$issues,
        'score'=>$score,
        'min_score'=>$min,
        'issues'=>$issues,
        'notes'=>$notes,
        'word_count'=>$totalWords,
        'depth_status'=>$depthStatus,
        'depth_ideal_min'=>300,
        'depth_ideal_max'=>900,
        'depth_hard_min'=>220,
        'depth_hard_max'=>1100,
        'section_words'=>$sectionWords,
        'similarity'=>$sim,
    ];
}


function adm_radar_editorial_repair_reasons(array $data,array $sections,array $faq,array $quality): array
{
    $reasons=[];
    $titleLen=mb_strlen(trim((string)($data['title']??'')));
    $descLen=mb_strlen(trim((string)($data['description']??'')));
    $wordCount=(int)($quality['word_count']??0);
    if($titleLen<28||$titleLen>96) $reasons[]='ajustar título para 28–96 caracteres';
    if($descLen<110||$descLen>175) $reasons[]='ajustar description para 110–175 caracteres';
    if(count($sections)<5||count($sections)>7) $reasons[]='entregar 5–7 sections';
    if(count($faq)<3||count($faq)>5) $reasons[]='entregar 3–5 FAQs';
    if($wordCount<300||$wordCount>900) $reasons[]='ajustar profundidade para 350–700 palavras em sections';
    $sectionWords=(array)($quality['section_words']??[]);
    if($sectionWords){
        $valid=0;
        foreach($sectionWords as $wc) if((int)$wc>=45&&(int)$wc<=125) $valid++;
        if(($valid/max(1,count($sectionWords)))<0.8) $reasons[]='equilibrar cada bloco em aproximadamente 60–100 palavras';
    }
    return array_values(array_unique($reasons));
}

function adm_radar_editorial_should_repair(array $data,array $sections,array $faq,array $quality): bool
{
    if(!(bool)adm_setting('radar_editorial_quality_repair_enabled',true)) return false;
    if(!empty($quality['ok'])) return false;
    $reasons=adm_radar_editorial_repair_reasons($data,$sections,$faq,$quality);
    return !empty($reasons);
}

function adm_radar_editorial_repair_draft(array $data,array $quality,string $topic='',string $requiredCategory=''): array
{
    $sections=adm_radar_parse_sections((array)($data['sections']??[]));
    $faq=adm_radar_parse_sections((array)($data['faq']??[]));
    $reasons=adm_radar_editorial_repair_reasons($data,$sections,$faq,$quality);
    if(!$reasons) return ['ok'=>false,'status'=>'not_needed','message'=>'Sem defeito estrutural reparável.'];

    $json=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($json===false) return ['ok'=>false,'status'=>'encode_failed','message'=>'Não foi possível preparar o rascunho para reparo.'];

    $prompt="Você é o revisor editorial do Radar Cotativa. Corrija APENAS a estrutura e profundidade do rascunho JSON abaixo para que ele passe no Quality Gate, preservando o tema, a intenção, os fatos já presentes e a categoria.\n\n".
        "REGRAS OBRIGATÓRIAS:\n".
        "- Não invente estatísticas, clientes, rankings, resultados, certificações, mudanças do Google nem fatos externos.\n".
        "- Mantenha português do Brasil, tom consultivo para empresários e sem promessas garantidas.\n".
        "- sections: 5 a 7 strings H2|||parágrafo; prefira 5 ou 6 blocos; cada parágrafo com aproximadamente 65–95 palavras.\n".
        "- Soma dos parágrafos de sections: alvo 380–600 palavras; nunca abaixo de 320.\n".
        "- FAQ: 3 a 5 strings Pergunta|||Resposta, sempre completas e úteis.\n".
        "- description: 120–160 caracteres.\n".
        "- Preserve image_prompt, internal_image_prompts, visual_plan e social_angle quando já estiverem adequados; internal_image_prompts deve ter 2 a 4 itens.\n".
        "- Não transforme o texto em parede de conteúdo: cada bloco deve ter uma ideia principal clara.\n".
        ($requiredCategory!==''?"- category_slug obrigatório: {$requiredCategory}.\n":'').
        ($topic!==''?"- Tema solicitado deve permanecer: {$topic}.\n":'').
        "\nFALHAS A CORRIGIR: ".implode('; ',$reasons).".\n".
        "Score atual: ".(int)($quality['score']??0)."/".(int)($quality['min_score']??82).
        " · palavras atuais: ".(int)($quality['word_count']??0).".\n\n".
        "RASCUNHO ORIGINAL:\n".$json."\n\nRetorne somente o JSON corrigido no mesmo schema.";

    $r=adm_gemini_request($prompt,null,null,adm_radar_editorial_schema(),null,'radar_editorial');
    if(empty($r['ok'])){
        return ['ok'=>false,'status'=>'provider_failed','message'=>(string)($r['message']??'Falha ao reparar conteúdo editorial.'),'reasons'=>$reasons];
    }
    $candidate=json_decode((string)($r['detail']??''),true);
    if(!is_array($candidate)){
        return ['ok'=>false,'status'=>'invalid_json','message'=>'O reparo editorial retornou JSON inválido.','reasons'=>$reasons];
    }
    if($requiredCategory!=='') $candidate['category_slug']=$requiredCategory;
    return ['ok'=>true,'status'=>'repaired','data'=>$candidate,'reasons'=>$reasons,'model'=>(string)($r['model']??'')];
}

function adm_radar_branded_cover(string $slug,string $title,string $category): string
{
    $dir=COTATIVA_ROOT.'/assets/img/radar-generated';
    if(!is_dir($dir) && !@mkdir($dir,0755,true) && !is_dir($dir)) return '';
    if(!is_writable($dir)) return '';

    $safe=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $titleLines=[];
    $words=preg_split('/\s+/u',trim($title))?:[];
    $line='';
    foreach($words as $word){
        $test=trim($line.' '.$word);
        if(mb_strlen($test)>28 && $line!==''){
            $titleLines[]=$line;$line=$word;
        }else{$line=$test;}
        if(count($titleLines)>=2) break;
    }
    if($line!==''&&count($titleLines)<3) $titleLines[]=$line;
    $titleLines=array_slice($titleLines,0,3);
    $y=280;$text='';
    foreach($titleLines as $line){$text.='<text x="80" y="'.$y.'" font-family="Arial,Helvetica,sans-serif" font-size="54" font-weight="700" fill="#ffffff">'.$safe($line).'</text>';$y+=66;}

    $svg='<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900" viewBox="0 0 1600 900">'
        .'<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#0f1b26"/><stop offset="1" stop-color="#17334a"/></linearGradient><radialGradient id="r" cx="78%" cy="20%" r="55%"><stop offset="0" stop-color="#3ea477" stop-opacity=".36"/><stop offset="1" stop-color="#3ea477" stop-opacity="0"/></radialGradient></defs>'
        .'<rect width="1600" height="900" fill="url(#g)"/><rect width="1600" height="900" fill="url(#r)"/>'
        .'<circle cx="1340" cy="170" r="220" fill="none" stroke="#4caf83" stroke-opacity=".32" stroke-width="2"/><circle cx="1340" cy="170" r="150" fill="none" stroke="#68b996" stroke-opacity=".22" stroke-width="2"/>'
        .'<text x="80" y="110" font-family="Arial,Helvetica,sans-serif" font-size="26" font-weight="700" letter-spacing="4" fill="#7dd5ae">RADAR COTATIVA</text>'
        .'<text x="80" y="175" font-family="Arial,Helvetica,sans-serif" font-size="24" fill="#a9bac7">'.$safe($category).'</text>'
        .$text
        .'<text x="80" y="805" font-family="Arial,Helvetica,sans-serif" font-size="24" fill="#b7c5d1">cotativa.com</text>'
        .'</svg>';
    $file=$dir.'/'.$slug.'.svg';
    if(@file_put_contents($file,$svg,LOCK_EX)===false) return '';
    return 'assets/img/radar-generated/'.$slug.'.svg';
}

function adm_radar_generate_article(string $topic='',string $categorySlug=''): array
{
    require_once __DIR__.'/gemini.php';
    $cats=adm_radar_category_map();
    if($categorySlug!==''&&!isset($cats[$categorySlug])) throw new RuntimeException('Categoria do Radar inválida.');

    $catList=[];
    foreach($cats as $slug=>$c) $catList[]=$slug.' = '.(string)$c['name'].' — '.(string)$c['description'];
    $recent=adm_radar_recent_titles(35);
    $topic=trim($topic);

    $prompt="Você é o editor do Radar Cotativa, portal editorial para empresários. Gere um conteúdo útil, original e comercialmente inteligente, sem expor arquitetura interna proprietária da Cotativa.\n\n".
        "OBJETIVO: ajudar empresários a entender problemas reais de presença digital, Google, SEO, sites, anúncios, reputação ou crescimento.\n".
        "NÃO ABORDAR: como construir sites inteligentes com IA, arquitetura interna da Cotativa, automações proprietárias, APIs internas, fluxos técnicos secretos ou detalhes que facilitem cópia do produto.\n".
        "NÃO INVENTE estatísticas, clientes, rankings, resultados, certificações, mudanças do Google ou dados externos não fornecidos.\n".
        "Não prometa primeira posição, vendas ou faturamento.\n".
        "Escreva em português do Brasil, tom claro, consultivo e útil.\n".
        "Escolha uma categoria SOMENTE desta lista:\n- ".implode("\n- ",$catList)."\n".
        ($categorySlug!==''?"Categoria obrigatória: {$categorySlug}\n":'').
        ($topic!==''?"Tema solicitado: {$topic}\n":"Escolha uma pauta forte e não redundante com o acervo atual.\n").
        "Títulos recentes para evitar repetição:\n- ".implode("\n- ",array_slice($recent,0,35))."\n\n".
        "Retorne JSON. sections deve ter 5 a 7 strings no formato H2|||parágrafo, com cada parágrafo curto e visualmente escaneável (aprox. 60 a 100 palavras), uma ideia central por bloco e sem paredes de texto. O conjunto dos parágrafos de sections deve ficar preferencialmente entre 350 e 700 palavras e nunca deliberadamente abaixo de 300. FAQ deve ter 3 a 5 strings no formato Pergunta|||Resposta. ".
        "description entre 120 e 160 caracteres. reading_time como '5 min'. journey_stage: discovery, diagnosis, solution ou decision. ".
        "content_kind: guide, checklist, diagnostic, comparison, question ou update. ".
        "image_prompt deve descrever UMA ILUSTRAÇÃO editorial premium 16:9 para card/capa: tecnologia + negócios, contemporânea, rica em composição, editorial plana 2D com perspectiva frontal discreta, elementos conectados ao tema, sem maquetes 3D ou objetos flutuantes; sem texto dentro da imagem, sem logotipos inventados, sem pixel art, sem estética terminal/hacker, sem neon gamer e sem pessoa fotorealista falsa. ".
        "internal_image_prompts deve ter 2 a 4 prompts para IMAGENS INTERNAS REAIS/REALISTAS, fotografia editorial profissional coerente com o tema: ambiente de trabalho, notebook, tela, análise, equipe ou operação quando fizer sentido; sem pose de banco genérica, sem texto legível inventado em telas e sem marcas não fornecidas. ".
        "visual_plan deve explicar em uma frase como alternar texto, imagem real e cards nas cenas da página, sem parede de texto. ".
        "social_angle deve resumir em uma frase o ângulo para distribuição social. Escreva pensando em uma landing page editorial premium: títulos fortes, contraste entre cenas, ritmo, clareza e poucos textos por tela.";

    $r=adm_gemini_request($prompt,null,null,adm_radar_editorial_schema(),null,'radar_editorial');
    if(empty($r['ok'])) throw new RuntimeException((string)($r['message']??'A IA não conseguiu gerar o conteúdo do Radar.'));
    $data=json_decode((string)($r['detail']??''),true);
    if(!is_array($data)) throw new RuntimeException('A IA respondeu em formato inválido.');

    $title=trim((string)($data['title']??''));
    $description=trim((string)($data['description']??''));
    $categorySlug=trim((string)($data['category_slug']??$categorySlug));
    if($title===''||$description===''||!isset($cats[$categorySlug])) throw new RuntimeException('Pacote editorial incompleto.');
    $sections=adm_radar_parse_sections((array)($data['sections']??[]));
    $faq=adm_radar_parse_sections((array)($data['faq']??[]));

    $sim=adm_radar_similarity_score($title,$description);
    $quality=adm_radar_editorial_quality_gate($data,$sections,$faq,$sim);
    $qualityRepair=[
        'attempted'=>false,
        'status'=>'not_needed',
        'initial_score'=>(int)($quality['score']??0),
        'initial_words'=>(int)($quality['word_count']??0),
    ];

    if(empty($quality['ok'])&&adm_radar_editorial_should_repair($data,$sections,$faq,$quality)){
        $qualityRepair['attempted']=true;
        $repair=adm_radar_editorial_repair_draft($data,$quality,$topic,$categorySlug);
        $qualityRepair['status']=(string)($repair['status']??'failed');
        $qualityRepair['reasons']=(array)($repair['reasons']??[]);

        if(!empty($repair['ok'])&&is_array($repair['data']??null)){
            $candidate=(array)$repair['data'];
            $candidateTitle=trim((string)($candidate['title']??''));
            $candidateDescription=trim((string)($candidate['description']??''));
            $candidateCategory=trim((string)($candidate['category_slug']??$categorySlug));
            if($candidateTitle!==''&&$candidateDescription!==''&&isset($cats[$candidateCategory])){
                $candidateSections=adm_radar_parse_sections((array)($candidate['sections']??[]));
                $candidateFaq=adm_radar_parse_sections((array)($candidate['faq']??[]));
                $candidateSim=adm_radar_similarity_score($candidateTitle,$candidateDescription);
                $candidateQuality=adm_radar_editorial_quality_gate($candidate,$candidateSections,$candidateFaq,$candidateSim);

                $qualityRepair['candidate_score']=(int)($candidateQuality['score']??0);
                $qualityRepair['candidate_words']=(int)($candidateQuality['word_count']??0);
                $qualityRepair['model']=(string)($repair['model']??'');

                if(!empty($candidateQuality['ok'])||(int)$candidateQuality['score']>(int)$quality['score']){
                    $data=$candidate;
                    $title=$candidateTitle;
                    $description=$candidateDescription;
                    $categorySlug=$candidateCategory;
                    $sections=$candidateSections;
                    $faq=$candidateFaq;
                    $sim=$candidateSim;
                    $quality=$candidateQuality;
                    $qualityRepair['status']=!empty($candidateQuality['ok'])?'passed_after_repair':'improved_but_blocked';
                }
            }
        }
        adm_log('RADAR_EDITORIAL_QUALITY_REPAIR',[
            'status'=>$qualityRepair['status'],
            'initial_score'=>$qualityRepair['initial_score'],
            'initial_words'=>$qualityRepair['initial_words'],
            'candidate_score'=>$qualityRepair['candidate_score']??null,
            'candidate_words'=>$qualityRepair['candidate_words']??null,
            'reasons'=>$qualityRepair['reasons']??[],
        ]);
    }

    if(empty($quality['ok'])){
        $reasons=(array)($quality['issues']??[]);
        if((int)$quality['score']<(int)$quality['min_score']){
            array_unshift($reasons,'score abaixo do mínimo');
        }
        if(!$reasons) $reasons=(array)($quality['notes']??[]);
        if(!$reasons) $reasons[]='reprovado por regra editorial';
        throw new RuntimeException(
            'RADAR_QUALITY_GATE: score '.(int)$quality['score'].'/'.(int)$quality['min_score'].
            ' · palavras '.(int)($quality['word_count']??0).
            ' · reparo '.(string)($qualityRepair['status']??'not_attempted').
            ' · '.implode('; ',$reasons)
        );
    }

    $slug=adm_radar_slugify($title);
    if($slug==='') throw new RuntimeException('Não foi possível gerar slug.');
    $base=$slug;$n=2;
    $st=adm_db()->prepare('SELECT COUNT(*) FROM articles WHERE slug=?');
    while(true){$st->execute([$slug]);if((int)$st->fetchColumn()===0)break;$slug=$base.'-'.$n++;}

    $categoryName=(string)$cats[$categorySlug]['name'];
    $cover=adm_radar_branded_cover($slug,$title,$categoryName);
    $payload=[
        'title'=>$title,
        'description'=>$description,
        'category'=>$categoryName,
        'category_slug'=>$categorySlug,
        'cluster_slug'=>adm_radar_slugify((string)($data['cluster_slug']??$categorySlug)),
        'journey_stage'=>(string)($data['journey_stage']??'discovery'),
        'content_kind'=>(string)($data['content_kind']??'guide'),
        'date'=>date('Y-m-d'),
        'reading_time'=>trim((string)($data['reading_time']??'5 min')),
        'content'=>$sections,
        'faq'=>$faq,
        'quality_score'=>(int)$quality['score'],
        'quality_gate'=>'passed',
        'quality_repair'=>$qualityRepair,
        'image'=>$cover,
        'hero_image'=>$cover,
        'card_visual_kind'=>'illustration',
        'content_visual_kind'=>'real',
        'design_system_version'=>'radar-ds-1',
        'image_prompt'=>trim((string)($data['image_prompt']??'')),
        'internal_image_prompts'=>array_values(array_filter(array_map('strval',(array)($data['internal_image_prompts']??[])))),
        'visual_plan'=>trim((string)($data['visual_plan']??'')),
        'social_angle'=>trim((string)($data['social_angle']??'')),
    ];
    $json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($json===false) throw new RuntimeException('Falha ao serializar artigo.');

    $pdo=adm_db();
    $pdo->beginTransaction();
    try{
        $pdo->prepare("INSERT INTO articles(slug,title,published_date,payload_json,content_hash,created_at,updated_at) VALUES(?,?,?,?,?,NOW(),NOW())")
            ->execute([$slug,$title,date('Y-m-d'),$json,hash('sha256',$json)]);
        $route='/conteudos/'.$slug.'/';
        $site=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/');
        $pdo->prepare("INSERT INTO pages(route,page_type,entity_slug,title,description,canonical,robots,status,source,content_hash,lastmod,created_at,updated_at)
          VALUES(?,'article',?,?,?,?, 'index,follow,max-image-preview:large','published','radar',?,NOW(),NOW(),NOW())
          ON DUPLICATE KEY UPDATE title=VALUES(title),description=VALUES(description),canonical=VALUES(canonical),robots=VALUES(robots),status='published',source='radar',content_hash=VALUES(content_hash),lastmod=NOW(),updated_at=NOW()")
          ->execute([$route,$slug,$title.' | Radar Cotativa',$description,$site.$route,hash('sha256',$json)]);

        $imageStatus=$cover!==''?'ready':'prompt_ready';
        $internalPrompts=array_values(array_filter(array_map('strval',(array)($data['internal_image_prompts']??[]))));
        $visualPlan=trim((string)($data['visual_plan']??''));
        $pdo->prepare("INSERT INTO radar_content_meta(article_slug,category_slug,cluster_slug,journey_stage,content_kind,hero_image,social_image,image_status,image_provider,image_prompt,card_visual_status,card_visual_kind,content_visual_status,content_visual_kind,internal_image_prompts_json,visual_plan,design_system_version,video_status,distribution_status,updated_at,created_at)
          VALUES(?,?,?,?,?,?,?,?,?,?,'prompt_ready','illustration','prompt_ready','real',?,?,'radar-ds-1','not_generated','not_distributed',NOW(),NOW())
          ON DUPLICATE KEY UPDATE category_slug=VALUES(category_slug),cluster_slug=VALUES(cluster_slug),journey_stage=VALUES(journey_stage),content_kind=VALUES(content_kind),hero_image=VALUES(hero_image),social_image=VALUES(social_image),image_status=VALUES(image_status),image_provider=VALUES(image_provider),image_prompt=VALUES(image_prompt),card_visual_status=VALUES(card_visual_status),card_visual_kind='illustration',content_visual_status=VALUES(content_visual_status),content_visual_kind='real',internal_image_prompts_json=VALUES(internal_image_prompts_json),visual_plan=VALUES(visual_plan),design_system_version='radar-ds-1',updated_at=NOW()")
          ->execute([$slug,$categorySlug,$payload['cluster_slug'],$payload['journey_stage'],$payload['content_kind'],$cover?:null,$cover?:null,$imageStatus,$cover!==''?'cotativa_branded_svg':null,trim((string)($data['image_prompt']??'')),json_encode($internalPrompts,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$visualPlan]);
        $pdo->commit();
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        throw $e;
    }

    adm_set_setting('sitemap_source_hash','');
    $imageJobId=0;$socialJobId=0;$videoJobId=0;
    if(function_exists('adm_radar_image_enabled') && adm_radar_image_enabled() && function_exists('adm_radar_image_queue')){
        try{$imageJobId=adm_radar_image_queue($slug,false);}catch(Throwable $e){adm_log('RADAR_IMAGE_QUEUE_ERROR',['slug'=>$slug,'error'=>$e->getMessage()]);}
    }elseif((bool)adm_setting('radar_social_auto_create',true) && function_exists('adm_radar_social_queue')){
        try{$socialJobId=adm_radar_social_queue($slug,false);}catch(Throwable $e){adm_log('RADAR_SOCIAL_QUEUE_ERROR',['slug'=>$slug,'error'=>$e->getMessage()]);}
    }

    // Video Autopilot v4.10.6: o artigo fica elegível quando o pacote visual estiver pronto.
    // O Worker controla cadência, limite diário e concorrência para evitar vários renders simultâneos.
    $videoJobId=0;

    adm_audit('radar_article_generated','article',$slug,[
        'category'=>$categorySlug,'model'=>$r['model']??'','similarity'=>$sim,
        'quality_score'=>(int)$quality['score'],'quality_gate'=>'passed',
        'cover'=>$cover!==''?'placeholder':'prompt_ready',
        'image_job_id'=>$imageJobId,'social_job_id'=>$socialJobId,'video_job_id'=>$videoJobId,
        'video_auto_create'=>(bool)adm_setting('radar_video_auto_create',true),
    ]);
    return [
        'slug'=>$slug,'title'=>$title,'category'=>$categoryName,'cover'=>$cover,
        'image_status'=>$imageJobId>0?'image_queued':($cover!==''?'placeholder':'prompt_ready'),
        'model'=>$r['model']??'','similarity'=>$sim,'quality_score'=>(int)$quality['score'],
        'image_job_id'=>$imageJobId,'social_job_id'=>$socialJobId,'video_job_id'=>$videoJobId
    ];
}

function adm_radar_queue_generate(string $topic='',string $categorySlug=''): int
{
    $payload=json_encode(['topic'=>trim($topic),'category_slug'=>trim($categorySlug)],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,progress_percent,progress_stage,progress_message,progress_updated_at,created_at,updated_at)
      VALUES('radar_generate_article',?,'pending',52,0,2,NOW(),5,'Pauta Radar','Aguardando Worker.',NOW(),NOW(),NOW())")->execute([$payload]);
    return (int)adm_db()->lastInsertId();
}


function adm_radar_content_autopilot_config(): array
{
    return [
        'enabled'=>(bool)adm_setting('radar_content_autopilot_enabled',true),
        'daily_cap'=>max(1,min(24,(int)adm_setting('radar_content_autopilot_daily_cap',6))),
        'interval_minutes'=>max(30,min(1440,(int)adm_setting('radar_content_autopilot_interval_minutes',90))),
        'last_queue_at'=>(string)adm_setting('radar_content_autopilot_last_queue_at',''),
        'last_status'=>(string)adm_setting('radar_content_autopilot_last_status','Aguardando primeiro ciclo'),
    ];
}

function adm_radar_content_autopilot_daily_count(): int
{
    try{
        return (int)adm_db()->query("SELECT COUNT(*) FROM audit_logs WHERE action='radar_article_generated' AND created_at>=CURDATE()")->fetchColumn();
    }catch(Throwable){return 0;}
}

function adm_radar_content_autopilot_existing_job(): int
{
    try{
        return (int)adm_db()->query("SELECT id FROM jobs WHERE type='radar_generate_article' AND status IN ('pending','processing','retry') ORDER BY id DESC LIMIT 1")->fetchColumn();
    }catch(Throwable){return 0;}
}

function adm_radar_content_autopilot_next_category(): string
{
    $cats=function_exists('adm_radar_categories')?adm_radar_categories():[];
    if(!$cats) return '';
    $slugs=[];
    foreach($cats as $cat){
        $slug=trim((string)($cat['slug']??''));
        if($slug!=='') $slugs[]=$slug;
    }
    if(!$slugs) return '';
    $cursor=max(0,(int)adm_setting('radar_content_autopilot_category_cursor',0));
    $pick=$slugs[$cursor%count($slugs)];
    adm_set_setting('radar_content_autopilot_category_cursor',$cursor+1,'int');
    return $pick;
}

function adm_radar_content_autopilot_schedule_due(): array
{
    $cfg=adm_radar_content_autopilot_config();
    if(!$cfg['enabled']) return ['queued'=>0,'status'=>'disabled'];

    $today=adm_radar_content_autopilot_daily_count();
    if($today>=(int)$cfg['daily_cap']){
        adm_set_setting('radar_content_autopilot_last_status','Meta diária concluída');
        return ['queued'=>0,'status'=>'daily_cap','today'=>$today,'daily_cap'=>(int)$cfg['daily_cap']];
    }
    if(adm_radar_content_autopilot_existing_job()>0) return ['queued'=>0,'status'=>'busy'];

    $last=trim((string)$cfg['last_queue_at']);
    if($last!==''){
        $ts=strtotime($last);
        if($ts!==false&&$ts>time()-((int)$cfg['interval_minutes']*60)){
            return ['queued'=>0,'status'=>'cadence','last_queue_at'=>$last];
        }
    }

    $category=adm_radar_content_autopilot_next_category();
    $jobId=adm_radar_queue_generate('',$category);
    $now=adm_now();
    adm_set_setting('radar_content_autopilot_last_queue_at',$now);
    adm_set_setting('radar_content_autopilot_last_status','Conteúdo automático na fila'.($category!==''?' · '.$category:''));
    adm_audit('radar_content_autopilot_queued','radar','autopilot',[
        'job_id'=>$jobId,'category_slug'=>$category,'today_success'=>$today,
        'daily_cap'=>(int)$cfg['daily_cap'],'quality_min'=>(int)adm_setting('radar_editorial_quality_min_score',82),
    ]);
    return ['queued'=>1,'status'=>'queued','job_id'=>$jobId,'category_slug'=>$category,'today'=>$today];
}
