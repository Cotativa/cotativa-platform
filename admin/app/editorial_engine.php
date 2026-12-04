<?php

declare(strict_types=1);

/**
 * Cotativa Editorial Intelligence
 *
 * Princípio: a IA pode pesquisar, diagnosticar e redigir propostas.
 * Quando a automação estiver ativada, apenas propostas que passam nas travas
 * técnicas e de similaridade podem ser publicadas, sempre com snapshot e rollback.
 */

function adm_editorial_json(string $text): array
{
    $text = trim($text);
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
    $text = preg_replace('/^```(?:json)?\s*|\s*```$/u', '', $text) ?? $text;

    $decoded = json_decode($text, true);
    if (is_array($decoded)) return $decoded;

    // Alguns provedores/versões podem encapsular o JSON como uma string JSON.
    if (is_string($decoded)) {
        $decoded2 = json_decode($decoded, true);
        if (is_array($decoded2)) return $decoded2;
    }

    // Fallback defensivo: extrai o primeiro objeto JSON balanceado mesmo se houver
    // texto acidental antes/depois. Structured Outputs deve tornar isso raro.
    $start = strpos($text, '{');
    if ($start !== false) {
        $depth = 0; $inString = false; $escape = false; $len = strlen($text);
        for ($i=$start; $i<$len; $i++) {
            $ch = $text[$i];
            if ($inString) {
                if ($escape) { $escape = false; continue; }
                if ($ch === '\\') { $escape = true; continue; }
                if ($ch === '"') $inString = false;
                continue;
            }
            if ($ch === '"') { $inString = true; continue; }
            if ($ch === '{') $depth++;
            elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    $candidate = substr($text, $start, $i-$start+1);
                    $json = json_decode($candidate, true);
                    if (is_array($json)) return $json;
                    break;
                }
            }
        }
    }

    $err = json_last_error_msg();
    throw new RuntimeException('O Gemini não retornou JSON válido para o motor editorial. Detalhe: '.$err);
}

function adm_editorial_string_array_schema(int $min=1, int $max=20): array
{
    return [
        'type'=>'array',
        'items'=>['type'=>'string'],
        'minItems'=>$min,
        'maxItems'=>$max,
    ];
}

function adm_editorial_category_dna_schema(): array
{
    // Schema propositalmente raso. A documentação do Gemini alerta que schemas
    // grandes/profundamente aninhados podem ser rejeitados com INVALID_ARGUMENT.
    // Os blocos complexos retornam como strings padronizadas e são normalizados
    // para a estrutura rica usada internamente pelo Cotativa Admin.
    $arr = static fn(): array => ['type'=>'array','items'=>['type'=>'string']];
    return [
        'type'=>'object',
        'properties'=>[
            'schema_version'=>['type'=>'string'],
            'category_summary'=>['type'=>'string'],
            'category_scope'=>$arr(),
            'business_goals'=>$arr(),
            'common_pains'=>$arr(),
            'digital_failures'=>$arr(),
            'business_impacts'=>$arr(),
            'search_intents'=>$arr(),
            'buyer_objections'=>$arr(),
            'priority_channels'=>$arr(),
            'solution_priorities'=>$arr(),
            'phased_strategy'=>$arr(),
            'editorial_angles'=>$arr(),
            'variation_dimensions'=>$arr(),
            'language_guidance'=>$arr(),
            'unsafe_assumptions'=>$arr(),
            'questions_to_answer'=>$arr(),
        ],
        'required'=>[
            'schema_version','category_summary','category_scope','business_goals','common_pains',
            'digital_failures','business_impacts','search_intents','buyer_objections','priority_channels',
            'solution_priorities','phased_strategy','editorial_angles','variation_dimensions',
            'language_guidance','unsafe_assumptions','questions_to_answer'
        ],
    ];
}

function adm_editorial_labeled_parts(string $line): array
{
    $out=[];
    foreach (preg_split('/\\s*\\|\\s*/u', trim($line)) ?: [] as $part) {
        if (!str_contains($part, ':')) continue;
        [$k,$v]=array_map('trim', explode(':',$part,2));
        $k=mb_strtolower($k,'UTF-8');
        $k=strtr($k,['á'=>'a','à'=>'a','ã'=>'a','â'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c']);
        $out[$k]=$v;
    }
    return $out;
}

function adm_editorial_split_list(string $value): array
{
    return array_values(array_filter(array_map('trim', preg_split('/\\s*;\\s*/u',$value) ?: []), static fn($v)=>$v!==''));
}

function adm_editorial_normalize_category_dna(array $p): array
{
    $p['schema_version']='2.1';

    if (!empty($p['category_scope']) && is_string($p['category_scope'][0] ?? null)) {
        $rows=[];
        foreach ($p['category_scope'] as $line) {
            $x=adm_editorial_labeled_parts((string)$line);
            $rows[]=[
                'cluster'=>$x['cluster'] ?? trim((string)$line),
                'examples'=>adm_editorial_split_list($x['exemplos'] ?? ''),
                'typical_needs'=>adm_editorial_split_list($x['necessidades'] ?? ''),
            ];
        }
        $p['category_scope']=$rows;
    }
    if (!empty($p['search_intents']) && is_string($p['search_intents'][0] ?? null)) {
        $rows=[];
        foreach ($p['search_intents'] as $line) {
            $x=adm_editorial_labeled_parts((string)$line);
            $rows[]=['intent'=>$x['intencao'] ?? trim((string)$line),'moment'=>$x['momento'] ?? '','relevance'=>$x['relevancia'] ?? ''];
        }
        $p['search_intents']=$rows;
    }
    if (!empty($p['priority_channels']) && is_string($p['priority_channels'][0] ?? null)) {
        $rows=[];
        foreach ($p['priority_channels'] as $line) {
            $x=adm_editorial_labeled_parts((string)$line);
            $rows[]=['channel'=>$x['canal'] ?? trim((string)$line),'role'=>$x['papel'] ?? '','when_to_prioritize'=>$x['priorizar quando'] ?? ''];
        }
        $p['priority_channels']=$rows;
    }
    if (!empty($p['solution_priorities']) && is_string($p['solution_priorities'][0] ?? null)) {
        $rows=[];
        foreach ($p['solution_priorities'] as $line) {
            $x=adm_editorial_labeled_parts((string)$line);
            $rows[]=['solution'=>$x['solucao'] ?? trim((string)$line),'business_problem'=>$x['problema'] ?? '','stage'=>$x['etapa'] ?? '','why'=>$x['por que'] ?? ($x['porque'] ?? '')];
        }
        $p['solution_priorities']=$rows;
    }
    if (!empty($p['phased_strategy']) && is_string($p['phased_strategy'][0] ?? null)) {
        $rows=[];
        foreach ($p['phased_strategy'] as $line) {
            $x=adm_editorial_labeled_parts((string)$line);
            $rows[]=['phase'=>$x['fase'] ?? trim((string)$line),'goal'=>$x['objetivo'] ?? '','actions'=>adm_editorial_split_list($x['acoes'] ?? '')];
        }
        $p['phased_strategy']=$rows;
    }
    return $p;
}

function adm_editorial_draft_schema(): array
{
    $stringArray = static fn(int $min, int $max): array => adm_editorial_string_array_schema($min, $max);
    return [
        'type'=>'object','additionalProperties'=>false,
        'properties'=>[
            'editorial_angle'=>['type'=>'string'],
            'positioning_summary'=>['type'=>'string'],
            'customer_situation'=>$stringArray(3,6),
            'recognized_pains'=>$stringArray(4,8),
            'business_impacts'=>$stringArray(3,6),
            'diagnosis'=>['type'=>'string'],
            'phased_plan'=>[
                'type'=>'array','minItems'=>3,'maxItems'=>3,
                'items'=>[
                    'type'=>'object','additionalProperties'=>false,
                    'properties'=>[
                        'phase'=>['type'=>'string'],
                        'title'=>['type'=>'string'],
                        'goal'=>['type'=>'string'],
                        'actions'=>$stringArray(1,8),
                    ],
                    'required'=>['phase','title','goal','actions'],
                ],
            ],
            'title'=>['type'=>'string'],
            'description'=>['type'=>'string'],
            'hero_subtitle'=>['type'=>'string'],
            'challenge_title'=>['type'=>'string'],
            'challenge_copy'=>['type'=>'string'],
            'opportunity_title'=>['type'=>'string'],
            'opportunity_copy'=>['type'=>'string'],
            'strategy_title'=>['type'=>'string'],
            'strategy_copy'=>['type'=>'string'],
            'solution_priorities'=>[
                'type'=>'array','minItems'=>3,'maxItems'=>8,
                'items'=>[
                    'type'=>'object','additionalProperties'=>false,
                    'properties'=>[
                        'solution'=>['type'=>'string'],
                        'why'=>['type'=>'string'],
                        'stage'=>['type'=>'string'],
                    ],
                    'required'=>['solution','why','stage'],
                ],
            ],
            'faq'=>[
                'type'=>'array','minItems'=>4,'maxItems'=>6,
                'items'=>[
                    'type'=>'object','additionalProperties'=>false,
                    'properties'=>[
                        'question'=>['type'=>'string'],
                        'answer'=>['type'=>'string'],
                    ],
                    'required'=>['question','answer'],
                ],
            ],
            'internal_links'=>$stringArray(1,12),
            'cta_line'=>['type'=>'string'],
            'quality_notes'=>$stringArray(1,12),
        ],
        'required'=>[
            'editorial_angle','positioning_summary','customer_situation','recognized_pains','business_impacts',
            'diagnosis','phased_plan','title','description','hero_subtitle','challenge_title','challenge_copy',
            'opportunity_title','opportunity_copy','strategy_title','strategy_copy','solution_priorities','faq',
            'internal_links','cta_line','quality_notes'
        ],
    ];
}


function adm_editorial_list_count(mixed $value): int
{
    return is_array($value) ? count(array_filter($value, static fn($v) => $v !== null && $v !== '' && $v !== [])) : 0;
}

function adm_editorial_category_dna_quality(array $profile): array
{
    $summary = trim((string)($profile['category_summary'] ?? ''));
    $goals = is_array($profile['business_goals'] ?? null) ? $profile['business_goals'] : [];
    $buyerLike = 0;
    foreach ($goals as $goal) {
        $g = mb_strtolower(trim((string)$goal), 'UTF-8');
        if ($g === '') continue;
        if (preg_match('/^(quero|preciso|busco|procuro)\b/u', $g)) $buyerLike++;
        if (preg_match('/\b(encontrar uma empresa|solicitar orçamento|agendar visita|falar com um especialista|comparar fornecedores?)\b/u', $g)) $buyerLike++;
    }

    $checks = [
        'category_summary' => mb_strlen($summary, 'UTF-8') >= 300,
        'category_scope' => adm_editorial_list_count($profile['category_scope'] ?? []) >= 2,
        'business_goals' => adm_editorial_list_count($goals) >= 5 && $buyerLike <= 1,
        'common_pains' => adm_editorial_list_count($profile['common_pains'] ?? []) >= 6,
        'digital_failures' => adm_editorial_list_count($profile['digital_failures'] ?? []) >= 5,
        'business_impacts' => adm_editorial_list_count($profile['business_impacts'] ?? []) >= 5,
        'search_intents' => adm_editorial_list_count($profile['search_intents'] ?? []) >= 4,
        'buyer_objections' => adm_editorial_list_count($profile['buyer_objections'] ?? []) >= 4,
        'priority_channels' => adm_editorial_list_count($profile['priority_channels'] ?? []) >= 3,
        'solution_priorities' => adm_editorial_list_count($profile['solution_priorities'] ?? []) >= 4,
        'editorial_angles' => adm_editorial_list_count($profile['editorial_angles'] ?? []) >= 8,
        'variation_dimensions' => adm_editorial_list_count($profile['variation_dimensions'] ?? []) >= 6,
        'unsafe_assumptions' => adm_editorial_list_count($profile['unsafe_assumptions'] ?? []) >= 4,
    ];
    $failed = array_keys(array_filter($checks, static fn($ok) => !$ok));
    $score = (int)round((count($checks) - count($failed)) / max(1, count($checks)) * 100);

    return [
        'valid' => !$failed,
        'score' => $score,
        'failed' => $failed,
        'business_goal_buyer_signals' => $buyerLike,
    ];
}

function adm_editorial_assert_category_dna(array $profile): array
{
    $q = adm_editorial_category_dna_quality($profile);
    if (!$q['valid']) {
        throw new RuntimeException(
            'DNA estratégico incompleto ou semanticamente inconsistente. Revisar: ' .
            implode(', ', $q['failed']) . '.'
        );
    }
    $profile['_quality'] = [
        'score' => $q['score'],
        'validated_at' => date('c'),
    ];
    return $profile;
}

function adm_editorial_daily_guard(): void
{
    $limit = max(1, (int)adm_setting('gemini_daily_limit', 20));
    if (adm_ai_daily_calls() >= $limit) {
        throw new RuntimeException('Limite interno diário do Gemini atingido.');
    }
}

function adm_editorial_source_hash(array $segment): string
{
    return hash('sha256', implode('|', [
        (string)($segment['name'] ?? ''),
        (string)($segment['category'] ?? ''),
        (string)($segment['objective'] ?? ''),
        (string)($segment['hero_subtitle'] ?? ''),
        (string)($segment['challenge_copy'] ?? ''),
        (string)($segment['opportunity_copy'] ?? ''),
        (string)($segment['strategy_copy'] ?? ''),
        (string)($segment['cta_line'] ?? ''),
        (string)($segment['services_json'] ?? ''),
    ]));
}

function adm_editorial_normalize(string $text): array
{
    $text = mb_strtolower(strip_tags($text), 'UTF-8');
    $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;
    $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $stop = array_flip(['a','o','as','os','de','da','do','das','dos','e','em','no','na','nos','nas','um','uma','para','por','com','que','se','ao','aos','à','às','ou','como','mais','sua','seu','suas','seus','é','ser','ter']);
    $out = [];
    foreach ($words as $w) {
        if (mb_strlen($w, 'UTF-8') < 3 || isset($stop[$w])) continue;
        $out[] = $w;
    }
    return $out;
}

function adm_editorial_shingles(string $text, int $size = 3): array
{
    $w = adm_editorial_normalize($text);
    if (count($w) < $size) return array_values(array_unique($w));
    $s = [];
    for ($i=0, $n=count($w)-$size+1; $i<$n; $i++) {
        $s[] = implode(' ', array_slice($w, $i, $size));
    }
    return array_values(array_unique($s));
}

function adm_editorial_jaccard(string $a, string $b): float
{
    $sa = adm_editorial_shingles($a); $sb = adm_editorial_shingles($b);
    if (!$sa || !$sb) return 0.0;
    $aa = array_fill_keys($sa, true); $bb = array_fill_keys($sb, true);
    $inter = count(array_intersect_key($aa, $bb));
    $union = count($aa + $bb);
    return $union ? ($inter / $union) * 100 : 0.0;
}

function adm_editorial_proposed_text(array $p): string
{
    $parts = [];
    foreach (['hero_subtitle','challenge_copy','opportunity_copy','strategy_copy','cta_line'] as $k) {
        if (!empty($p[$k])) $parts[] = (string)$p[$k];
    }
    foreach (($p['faq'] ?? []) as $faq) {
        if (is_array($faq)) $parts[] = (string)($faq['question'] ?? '').' '.(string)($faq['answer'] ?? '');
    }
    return trim(implode("\n", $parts));
}

function adm_editorial_similarity(array $proposal, int $segmentId): array
{
    $candidate = adm_editorial_proposed_text($proposal);
    if ($candidate === '') return ['score'=>0.0,'slug'=>null,'name'=>null];
    $rows = adm_db()->query("SELECT id,slug,name,hero_subtitle,challenge_copy,opportunity_copy,strategy_copy,cta_line FROM segments WHERE status IN ('publicado','published') OR status IS NOT NULL")->fetchAll();
    $max = 0.0; $closest = null;
    foreach ($rows as $r) {
        if ((int)$r['id'] === $segmentId) continue;
        $existing = implode("\n", [(string)$r['hero_subtitle'],(string)$r['challenge_copy'],(string)$r['opportunity_copy'],(string)$r['strategy_copy'],(string)$r['cta_line']]);
        $score = adm_editorial_jaccard($candidate, $existing);
        if ($score > $max) { $max = $score; $closest = $r; }
    }
    return ['score'=>round($max,1),'slug'=>$closest['slug']??null,'name'=>$closest['name']??null];
}

function adm_editorial_category_context(string $categorySlug): array
{
    $st = adm_db()->prepare('SELECT * FROM categories WHERE slug=? LIMIT 1');
    $st->execute([$categorySlug]);
    $cat = $st->fetch();
    if (!$cat) {
        $st = adm_db()->prepare('SELECT category_slug slug, category name FROM segments WHERE category_slug=? LIMIT 1');
        $st->execute([$categorySlug]); $cat = $st->fetch();
    }
    if (!$cat) throw new RuntimeException('Categoria não encontrada: '.$categorySlug);

    // O DNA precisa representar a categoria como guarda-chuva. Usamos uma amostra
    // maior e ordenada por nome para reduzir o risco de o modelo se prender aos
    // primeiros registros inseridos no banco.
    $ex = adm_db()->prepare('SELECT name,objective,intent,services_json FROM segments WHERE category_slug=? ORDER BY name LIMIT 36');
    $ex->execute([$categorySlug]);
    $examples = $ex->fetchAll();

    $count = adm_db()->prepare('SELECT COUNT(*) FROM segments WHERE category_slug=?');
    $count->execute([$categorySlug]);

    return [
        'category'=>$cat,
        'segment_count'=>(int)$count->fetchColumn(),
        'examples'=>$examples,
    ];
}

function adm_generate_category_dna(string $categorySlug): array
{
    require_once __DIR__.'/gemini.php';
    adm_editorial_daily_guard();
    $ctx = adm_editorial_category_context($categorySlug);
    $cat = $ctx['category'];
    $sourceHash = hash('sha256', json_encode($ctx, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));

    $prompt = <<<'PROMPT'
Você é estrategista sênior de crescimento, aquisição e conteúdo da Cotativa. A Cotativa integra site, SEO, Google Perfil da Empresa, Google Ads, mensuração, conteúdo e identidade digital para ajudar empresas a construir presença comercial mais sólida.

Crie o DNA ESTRATÉGICO de uma CATEGORIA INTEIRA de negócios. Esse DNA será usado como base por várias páginas de segmentos; portanto, ele precisa representar a amplitude da categoria sem transformar todos os negócios em um único subnicho.

PRINCÍPIO COMERCIAL
O empresário não quer “SEO”, “site” ou “Google Ads” como fim. Ele quer crescer, vender mais, receber contatos melhores, aparecer para quem já procura, reduzir dependência de indicação, profissionalizar a presença digital e construir previsibilidade. As ferramentas da Cotativa são meios.

DISTINÇÃO OBRIGATÓRIA ENTRE DUAS PERSPECTIVAS
- business_goals = objetivos DO EMPRESÁRIO/DA EMPRESA que contratará a Cotativa. Exemplos de formato: “Gerar mais pedidos de orçamento qualificados”, “Reduzir dependência de indicação”, “Expandir presença em regiões estratégicas”. NÃO escreva “Quero encontrar uma empresa”, “Preciso resolver meu problema”, “Quero solicitar orçamento” — isso é voz do cliente final.
- buyer_objections = dúvidas, medos e barreiras DO CLIENTE FINAL do segmento antes de contratar/comprar da empresa daquele nicho.

COBERTURA DA CATEGORIA
- Analise TODOS os exemplos de segmentos fornecidos.
- Crie de 2 a 6 clusters que representem os principais grupos de negócio existentes nos exemplos.
- Não generalize urgência, sazonalidade, recorrência, ticket, atendimento local ou comportamento de compra para toda a categoria sem evidência.
- Quando algo não for universal, escreva “em muitos casos”, “quando fizer sentido” ou delimite o cluster em que se aplica.
- Não invente submercados que não estejam sugeridos pelos exemplos.

LÓGICA COMERCIAL
1. Reconhecer: sintomas que o empresário identifica.
2. Diagnosticar: onde posicionamento, site, Google, mídia paga, mensuração ou integração podem falhar.
3. Explicar impacto: como isso limita procura, confiança, conversão, expansão ou previsibilidade.
4. Construir por etapas: começar pela prioridade mais urgente e evoluir para uma estrutura integrada.
5. Converter: apresentar soluções Cotativa como meios, sem prometer resultado garantido.

QUALIDADE E SEGURANÇA
- Não invente estatísticas, ticket médio, sazonalidade, certificações, volume de buscas, ROI ou resultados.
- Não prometa faturamento, vendas, posição no Google ou volume de leads.
- Linguagem simples, comercial e consultiva.
- Evite jargões e clichês vazios.
- Os ângulos editoriais devem ser realmente diferentes entre si.
- O JSON precisa conter TODOS os campos pedidos e nenhum campo pode ficar vazio.

RETORNE SOMENTE JSON VÁLIDO, SEM MARKDOWN, com estas chaves:
schema_version (string, use "2.1"),
category_summary (string de 90 a 160 palavras),
category_scope (array de 2 a 6 strings no formato exato "Cluster: ... | Exemplos: exemplo 1; exemplo 2 | Necessidades: necessidade 1; necessidade 2"),
business_goals (array de 6 a 8 strings, sempre objetivos empresariais e nunca frases em primeira pessoa do comprador final),
common_pains (array de 7 a 10 strings),
digital_failures (array de 6 a 8 strings),
business_impacts (array de 5 a 8 strings),
search_intents (array de 5 a 7 strings no formato exato "Intenção: ... | Momento: ... | Relevância: ..."),
buyer_objections (array de 5 a 7 strings),
priority_channels (array de 4 a 6 strings no formato exato "Canal: ... | Papel: ... | Priorizar quando: ..."),
solution_priorities (array de 5 a 7 strings no formato exato "Solução: ... | Problema: ... | Etapa: ... | Por que: ..."),
phased_strategy (array de 3 a 4 strings no formato exato "Fase: ... | Objetivo: ... | Ações: ação 1; ação 2; ação 3"),
editorial_angles (array de 10 a 12 strings),
variation_dimensions (array de 8 a 10 strings),
language_guidance (array de 4 a 6 strings),
unsafe_assumptions (array de 5 a 8 strings),
questions_to_answer (array de 8 a 10 strings).

ANTES DE RESPONDER, faça uma checagem silenciosa:
- business_goals fala do empresário, não do consumidor final?
- category_scope tem pelo menos 2 clusters?
- buyer_objections está preenchido?
- solution_priorities está preenchido?
- variation_dimensions está preenchido?
- unsafe_assumptions está preenchido?
Se alguma resposta for “não”, corrija antes de devolver o JSON.

CONTEXTO DA CATEGORIA:
PROMPT;
    $prompt .= "
".json_encode([
        'category_slug'=>$categorySlug,
        'category_name'=>$cat['name']??$categorySlug,
        'segment_count'=>$ctx['segment_count']??count($ctx['examples']),
        'category_payload'=>json_decode((string)($cat['payload_json']??'{}'),true),
        'segment_examples'=>$ctx['examples'],
    ], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

    $r = adm_gemini_request($prompt, null, null, adm_editorial_category_dna_schema(), 16384, 'category_dna');
    if (!$r['ok']) throw new RuntimeException($r['message']);
    adm_ai_increment();
    $json = adm_editorial_json((string)($r['detail']??''));
    $json = adm_editorial_normalize_category_dna($json);
    $json = adm_editorial_assert_category_dna($json);
    $sql = "INSERT INTO editorial_category_dna(category_slug,category_name,status,model,source_hash,profile_json,generated_at,updated_at)
            VALUES(?,?,'ready',?,?,?,NOW(),NOW())
            ON DUPLICATE KEY UPDATE category_name=VALUES(category_name),status='ready',model=VALUES(model),source_hash=VALUES(source_hash),profile_json=VALUES(profile_json),generated_at=NOW(),updated_at=NOW()";
    adm_db()->prepare($sql)->execute([$categorySlug,(string)($cat['name']??$categorySlug),(string)($r['model']??''),$sourceHash,json_encode($json,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    return $json;
}

function adm_editorial_category_dna(string $categorySlug): ?array
{
    $st = adm_db()->prepare("SELECT * FROM editorial_category_dna WHERE category_slug=? AND status='ready' LIMIT 1");
    $st->execute([$categorySlug]); $r = $st->fetch();
    if (!$r) return null;
    $r['profile'] = json_decode((string)$r['profile_json'], true) ?: [];
    $quality = adm_editorial_category_dna_quality($r['profile']);
    if (!$quality['valid']) return null;
    $r['quality'] = $quality;
    return $r;
}

function adm_editorial_segment_row(int $segmentId): array
{
    $sql = "SELECT s.*,p.id page_id,p.title page_title,p.description page_description,p.route,
            sc.clicks,sc.impressions,sc.position,ix.coverage_state,
            (SELECT a.score FROM seo_audits a WHERE a.page_id=p.id ORDER BY a.id DESC LIMIT 1) seo_score,
            (SELECT a.originality_score FROM seo_audits a WHERE a.page_id=p.id ORDER BY a.id DESC LIMIT 1) originality_score
            FROM segments s
            LEFT JOIN pages p ON p.page_type='segment' AND p.entity_slug=s.slug
            LEFT JOIN search_console_metrics sc ON sc.page_id=p.id
            LEFT JOIN indexation_status ix ON ix.page_id=p.id
            WHERE s.id=? LIMIT 1";
    $st = adm_db()->prepare($sql); $st->execute([$segmentId]); $s = $st->fetch();
    if (!$s) throw new RuntimeException('Segmento não encontrado.');
    return $s;
}

function adm_generate_editorial_draft(int $segmentId, array $generationContext = []): array
{
    require_once __DIR__.'/gemini.php';
    adm_editorial_daily_guard();
    $s = adm_editorial_segment_row($segmentId);
    $dna = adm_editorial_category_dna((string)$s['category_slug']);
    if (!$dna) throw new RuntimeException('DNA da categoria ainda não foi gerado: '.$s['category_slug']);
    $sourceHash = adm_editorial_source_hash($s);

    $prompt = <<<'PROMPT'
Você é o estrategista editorial da Cotativa. Escreva uma PROPOSTA de melhoria para uma landing page de segmento. A pessoa chegou à página porque quer crescer, vender mais, gerar mais contatos, melhorar posicionamento ou entender por que sua presença digital não está funcionando.

A página deve fazer o empresário reconhecer a própria situação antes de apresentar serviços. Construa a lógica:
1) contexto realista do segmento;
2) sintomas e falhas digitais que ele reconhece;
3) impacto dessas falhas no crescimento;
4) diagnóstico simples: ferramentas isoladas costumam perder eficiência quando não trabalham juntas;
5) plano por etapas: começar pela maior prioridade e evoluir para uma estrutura sólida;
6) soluções Cotativa como meios para alcançar objetivos, nunca como fim;
7) CTA consultivo e claro.

Regras obrigatórias:
- Não invente estatísticas, clientes, resultados, certificações ou fatos não fornecidos.
- Não prometa vendas, ranking, faturamento ou resultado garantido.
- Evite frases genéricas que serviriam igualmente para qualquer empresa.
- Use o DNA da categoria como mapa, não como texto para copiar. Selecione apenas os elementos realmente relevantes a ESTE segmento.
- Diferencie este nicho usando processo de compra, momento de contratação, confiança, localização, recorrência, urgência, comparação ou decisão SOMENTE quando isso puder ser inferido com segurança do nome do segmento, do objetivo, do intent e do DNA fornecido.
- Escolha uma combinação própria de: 1 dor principal + 1 objetivo do empresário + 1 momento de busca/contratação + 1 falha digital + 1 caminho por etapas. Essa combinação deve orientar a página inteira.
- Consulte variation_dimensions e editorial_angles do DNA para evitar repetir a mesma estrutura narrativa dos outros segmentos.
- Se uma característica não for segura, formule como possibilidade (“em muitos casos”, “quando fizer sentido”), não como fato universal.
- Linguagem simples, humana, comercial e consultiva.
- Não repita a mesma abertura dos demais segmentos.
- O texto deve explicar que a Cotativa pode começar por partes e integrar as ferramentas progressivamente.
- O conteúdo é uma proposta para revisão humana; não diga que já foi publicado.

Retorne SOMENTE JSON válido, sem markdown, com as chaves:
editorial_angle (string),
positioning_summary (string),
customer_situation (array de 3 a 6 strings),
recognized_pains (array de 4 a 8 strings),
business_impacts (array de 3 a 6 strings),
diagnosis (string),
phased_plan (array de 3 objetos com phase, title, goal, actions[array]),
title (string, preferencialmente até 65 caracteres),
description (string, preferencialmente 120 a 160 caracteres),
hero_subtitle (string),
challenge_title (string),
challenge_copy (string de 90 a 180 palavras),
opportunity_title (string),
opportunity_copy (string de 90 a 180 palavras),
strategy_title (string),
strategy_copy (string de 120 a 220 palavras),
solution_priorities (array de objetos com solution, why, stage),
faq (array de 4 a 6 objetos question/answer),
internal_links (array de strings),
cta_line (string),
quality_notes (array de strings).

DADOS PARA A PROPOSTA:
PROMPT;

    $generationReason=trim((string)($generationContext['reason']??''));
    if($generationReason==='structural_uniqueness'){
        $prompt .= <<<'STRUCTURAL'

MODO ESPECIAL — UNICIDADE ESTRUTURAL:
Esta página foi selecionada porque aparece em vários pares com estrutura editorial excessivamente parecida, mas NÃO há evidência de duplicação textual real.
Seu objetivo é DIFERENCIAR A ARQUITETURA NARRATIVA sem mudar o posicionamento comercial correto do segmento.

Regras adicionais:
- Não faça simples troca de sinônimos.
- Mude o ângulo editorial dominante e a progressão do raciocínio.
- Evite repetir a mesma sequência de dores, diagnóstico, oportunidade e solução usada nas páginas comparadas.
- Escolha um foco mais específico para ESTE nicho: momento de decisão, tipo de confiança necessária, recorrência, comparação, urgência, descoberta local, reputação, processo comercial ou outra dimensão segura do DNA.
- Faça challenge_copy, opportunity_copy e strategy_copy cumprirem funções narrativas diferentes entre si.
- Varie títulos de seção, exemplos de situações, ordem interna dos argumentos e perguntas do FAQ.
- FAQ deve responder dúvidas plausíveis deste segmento, não perguntas genéricas de marketing digital.
- CTA deve refletir o momento de decisão do nicho, mantendo tom consultivo.
- Preserve fatos, serviços e escopo reais. Não invente características do setor.
- A proposta precisa continuar clara e comercial, mas deve parecer escrita especificamente para este segmento.
- Considere as páginas listadas em generation_context.structural_peers como referências do que NÃO repetir em estrutura narrativa.
STRUCTURAL;
    }

    $prompt .= "\n".json_encode([
        'segment'=>[
            'name'=>$s['name'],'slug'=>$s['slug'],'category'=>$s['category'],'objective'=>$s['objective'],'intent'=>$s['intent'],
            'services'=>json_decode((string)$s['services_json'],true)?:[],
            'current'=>[
                'title'=>$s['page_title'],'description'=>$s['page_description'],'hero_subtitle'=>$s['hero_subtitle'],
                'challenge_copy'=>$s['challenge_copy'],'opportunity_copy'=>$s['opportunity_copy'],'strategy_copy'=>$s['strategy_copy'],'cta_line'=>$s['cta_line'],
            ],
        ],
        'category_dna'=>$dna['profile'],
        'signals'=>[
            'seo_score'=>$s['seo_score'],'originality_score'=>$s['originality_score'],
            'search_console'=>['clicks'=>$s['clicks'],'impressions'=>$s['impressions'],'position'=>$s['position'],'coverage'=>$s['coverage_state']],
        ],
        'generation_context'=>$generationContext,
    ], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

    $r = adm_gemini_request($prompt, null, null, adm_editorial_draft_schema(), 16384, 'editorial_generation');
    if (!$r['ok']) throw new RuntimeException($r['message']);
    adm_ai_increment();
    $json = adm_editorial_json((string)($r['detail']??''));
    $sim = adm_editorial_similarity($json, $segmentId);
    $threshold = max(5, min(95, (int)adm_setting('editorial_similarity_threshold', 42)));
    $status = $sim['score'] >= $threshold ? 'similarity_review' : 'pending';
    $current = [
        'title'=>$s['page_title'],'description'=>$s['page_description'],'hero_subtitle'=>$s['hero_subtitle'],
        'challenge_copy'=>$s['challenge_copy'],'opportunity_copy'=>$s['opportunity_copy'],'strategy_copy'=>$s['strategy_copy'],'cta_line'=>$s['cta_line'],
    ];
    $notes = ['similarity_threshold'=>$threshold,'closest_name'=>$sim['name'],'closest_slug'=>$sim['slug'],'generation_reason'=>$generationReason?:'standard','generation_context'=>$generationContext];
    $sql = "INSERT INTO editorial_drafts(page_id,segment_id,category_slug,status,model,source_hash,editorial_angle,similarity_score,closest_segment_slug,current_json,proposed_json,notes_json,created_at,updated_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())";
    adm_db()->prepare($sql)->execute([
        $s['page_id']?:null,$segmentId,$s['category_slug'],$status,(string)($r['model']??''),$sourceHash,
        (string)($json['editorial_angle']??''),(float)$sim['score'],$sim['slug'],
        json_encode($current,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        json_encode($json,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        json_encode($notes,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
    ]);
    $draftId=(int)adm_db()->lastInsertId();
    return ['draft_id'=>$draftId,'proposal'=>$json,'similarity'=>$sim,'status'=>$status];
}

function adm_editorial_job_exists(string $type, array $needle): bool
{
    $sql = "SELECT payload_json FROM jobs WHERE type=? AND status IN ('pending','retry','processing')";
    $st = adm_db()->prepare($sql); $st->execute([$type]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $raw) {
        $p = json_decode((string)$raw, true) ?: [];
        $match = true;
        foreach ($needle as $k=>$v) if (($p[$k]??null) != $v) { $match=false; break; }
        if ($match) return true;
    }
    return false;
}

function adm_editorial_queue_job(string $type, array $payload, int $priority = 70): bool
{
    if (adm_editorial_job_exists($type, $payload)) return false;
    adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,created_at,updated_at) VALUES(?,?,'pending',?,0,3,NOW(),NOW(),NOW())")
        ->execute([$type,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$priority]);
    return true;
}

function adm_editorial_queue_missing_dna(): int
{
    $rows = adm_db()->query("SELECT DISTINCT category_slug,category FROM segments ORDER BY category")->fetchAll();
    $n=0;
    foreach ($rows as $r) {
        $st=adm_db()->prepare("SELECT profile_json FROM editorial_category_dna WHERE category_slug=? AND status='ready' LIMIT 1");
        $st->execute([$r['category_slug']]);
        $raw=$st->fetchColumn();
        if ($raw !== false && $raw !== null) {
            $profile=json_decode((string)$raw,true)?:[];
            if (adm_editorial_category_dna_quality($profile)['valid']) continue;
        }
        if (adm_editorial_queue_job('gemini_category_dna',['category_slug'=>$r['category_slug']],40)) $n++;
    }
    return $n;
}

function adm_editorial_priority_segments(int $limit=20): array
{
    $limit=max(1,min(500,$limit));
    $sql="SELECT s.id,s.slug,s.name,s.category_slug,s.content_hash,p.id page_id,
        COALESCE((SELECT a.score FROM seo_audits a WHERE a.page_id=p.id ORDER BY a.id DESC LIMIT 1),50) seo_score,
        COALESCE((SELECT a.originality_score FROM seo_audits a WHERE a.page_id=p.id ORDER BY a.id DESC LIMIT 1),50) originality_score,
        COALESCE(sc.impressions,0) impressions,
        CASE WHEN ix.verdict='PASS' THEN 1 ELSE 0 END indexed
        FROM segments s
        LEFT JOIN pages p ON p.page_type='segment' AND p.entity_slug=s.slug
        LEFT JOIN search_console_metrics sc ON sc.page_id=p.id
        LEFT JOIN indexation_status ix ON ix.page_id=p.id
        WHERE s.indexable=1
          AND NOT EXISTS (SELECT 1 FROM editorial_drafts d WHERE d.segment_id=s.id AND d.status IN ('pending','similarity_review','approved','applied','needs_review'))
        ORDER BY indexed ASC, originality_score ASC, seo_score ASC, impressions DESC, s.id ASC
        LIMIT $limit";
    return adm_db()->query($sql)->fetchAll();
}

function adm_editorial_queue_priority(int $limit=20): int
{
    $n=0;
    foreach (adm_editorial_priority_segments($limit) as $s) {
        if (adm_editorial_queue_job('gemini_editorial_segment',['segment_id'=>(int)$s['id']],70)) $n++;
    }
    return $n;
}

function adm_editorial_autofill_queue(): array
{
    $publishBatch=max(1,min(20,(int)adm_setting('editorial_auto_publish_batch',5)));
    $publishing=adm_editorial_auto_publish_ready($publishBatch);

    if (!(bool)adm_setting('editorial_auto_enabled', false)) {
        return ['enabled'=>false,'dna'=>0,'segments'=>0,'publishing'=>$publishing];
    }

    $dna = adm_editorial_queue_missing_dna();
    $stats = adm_editorial_stats();
    $missing=max(0,(int)$stats['dnaTotal']-(int)$stats['dnaReady']);
    if ($missing>0) return ['enabled'=>true,'dna'=>$dna,'segments'=>0,'waiting_dna'=>$missing,'publishing'=>$publishing];

    $backlog=(int)adm_db()->query("SELECT COUNT(*) FROM jobs WHERE type='gemini_editorial_segment' AND status IN ('pending','retry','processing')")->fetchColumn();
    $target=max(2,min(30,(int)adm_setting('editorial_queue_target',10)));
    $segments=0;
    if ($backlog<$target) $segments=adm_editorial_queue_priority($target-$backlog);
    return ['enabled'=>true,'dna'=>$dna,'segments'=>$segments,'backlog'=>$backlog,'publishing'=>$publishing];
}

function adm_editorial_stats(): array
{
    $dnaTotal=(int)adm_db()->query("SELECT COUNT(DISTINCT category_slug) FROM segments")->fetchColumn();
    $dnaReady=0;
    foreach (adm_db()->query("SELECT profile_json FROM editorial_category_dna WHERE status='ready'")->fetchAll(PDO::FETCH_COLUMN) as $raw) {
        $profile=json_decode((string)$raw,true)?:[];
        if (adm_editorial_category_dna_quality($profile)['valid']) $dnaReady++;
    }
    $drafts=(int)adm_db()->query("SELECT COUNT(*) FROM editorial_drafts")->fetchColumn();
    $pending=(int)adm_db()->query("SELECT COUNT(*) FROM editorial_drafts WHERE status IN ('pending','approved')")->fetchColumn();
    $approved=(int)adm_db()->query("SELECT COUNT(*) FROM editorial_drafts WHERE status='approved'")->fetchColumn();
    $applied=(int)adm_db()->query("SELECT COUNT(*) FROM editorial_drafts WHERE status='applied'")->fetchColumn();
    $needsReview=(int)adm_db()->query("SELECT COUNT(*) FROM editorial_drafts WHERE status IN ('needs_review','similarity_review')")->fetchColumn();
    $remaining=max(0,(int)adm_db()->query("SELECT COUNT(*) FROM segments s WHERE s.indexable=1 AND NOT EXISTS(SELECT 1 FROM editorial_drafts d WHERE d.segment_id=s.id AND d.status IN ('pending','similarity_review','approved','applied','needs_review'))")->fetchColumn());
    return compact('dnaTotal','dnaReady','drafts','pending','approved','applied','needsReview','remaining');
}


function adm_editorial_apply_draft(int $draftId): array
{
    if ((string)adm_setting('content_source','files') !== 'database') {
        throw new RuntimeException('A fonte de conteúdo precisa estar em Banco de dados antes de aplicar a proposta ao site.');
    }

    $db = adm_db();
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT d.*,s.slug,s.payload_json,s.hero_subtitle,s.challenge_copy,s.opportunity_copy,s.strategy_copy,s.cta_line,s.content_hash
            FROM editorial_drafts d
            JOIN segments s ON s.id=d.segment_id
            WHERE d.id=? FOR UPDATE");
        $st->execute([$draftId]);
        $draft = $st->fetch();
        if (!$draft) throw new RuntimeException('Proposta não encontrada.');
        if ((string)$draft['status'] !== 'approved') throw new RuntimeException('A proposta precisa estar aprovada antes de ser aplicada.');

        $proposal = json_decode((string)$draft['proposed_json'], true) ?: [];
        if (!$proposal) throw new RuntimeException('A proposta aprovada não possui conteúdo válido.');

        $payload = json_decode((string)$draft['payload_json'], true) ?: [];
        $page = null;
        if (!empty($draft['page_id'])) {
            $pst = $db->prepare('SELECT id,title,description,source,content_hash,lastmod FROM pages WHERE id=? LIMIT 1');
            $pst->execute([(int)$draft['page_id']]);
            $page = $pst->fetch() ?: null;
        }

        $snapshot = [
            'segment'=>[
                'payload_json'=>$draft['payload_json'],
                'hero_subtitle'=>$draft['hero_subtitle'],
                'challenge_copy'=>$draft['challenge_copy'],
                'opportunity_copy'=>$draft['opportunity_copy'],
                'strategy_copy'=>$draft['strategy_copy'],
                'cta_line'=>$draft['cta_line'],
                'content_hash'=>$draft['content_hash'],
            ],
            'page'=>$page,
        ];

        foreach (['hero_subtitle','challenge_copy','opportunity_copy','strategy_copy','cta_line'] as $field) {
            if (array_key_exists($field,$proposal)) $payload[$field]=(string)$proposal[$field];
        }
        $payload['editorial'] = [
            'source'=>'gemini_editorial',
            'source_draft_id'=>$draftId,
            'applied_at'=>date('c'),
            'title'=>(string)($proposal['title'] ?? ''),
            'description'=>(string)($proposal['description'] ?? ''),
            'challenge_title'=>(string)($proposal['challenge_title'] ?? ''),
            'opportunity_title'=>(string)($proposal['opportunity_title'] ?? ''),
            'strategy_title'=>(string)($proposal['strategy_title'] ?? ''),
            'recognized_pains'=>is_array($proposal['recognized_pains'] ?? null)?$proposal['recognized_pains']:[],
            'phased_plan'=>is_array($proposal['phased_plan'] ?? null)?$proposal['phased_plan']:[],
            'solution_priorities'=>is_array($proposal['solution_priorities'] ?? null)?$proposal['solution_priorities']:[],
            'faq'=>is_array($proposal['faq'] ?? null)?$proposal['faq']:[],
            'diagnosis'=>(string)($proposal['diagnosis'] ?? ''),
            'editorial_angle'=>(string)($proposal['editorial_angle'] ?? ''),
            'positioning_summary'=>(string)($proposal['positioning_summary'] ?? ''),
            'customer_situation'=>is_array($proposal['customer_situation'] ?? null)?$proposal['customer_situation']:[],
            'business_impacts'=>is_array($proposal['business_impacts'] ?? null)?$proposal['business_impacts']:[],
            'internal_links'=>is_array($proposal['internal_links'] ?? null)?$proposal['internal_links']:[],
            'quality_notes'=>is_array($proposal['quality_notes'] ?? null)?$proposal['quality_notes']:[],
        ];

        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if (!is_string($payloadJson)) throw new RuntimeException('Não foi possível serializar o conteúdo editorial.');
        $hash = hash('sha256',$payloadJson);

        $db->prepare('UPDATE segments SET hero_subtitle=?,challenge_copy=?,opportunity_copy=?,strategy_copy=?,cta_line=?,payload_json=?,content_hash=?,updated_at=NOW() WHERE id=?')
            ->execute([
                (string)($payload['hero_subtitle'] ?? ''),
                (string)($payload['challenge_copy'] ?? ''),
                (string)($payload['opportunity_copy'] ?? ''),
                (string)($payload['strategy_copy'] ?? ''),
                (string)($payload['cta_line'] ?? ''),
                $payloadJson,$hash,(int)$draft['segment_id']
            ]);

        if ($page) {
            $title = trim((string)($proposal['title'] ?? '')) ?: (string)($page['title'] ?? '');
            $description = trim((string)($proposal['description'] ?? '')) ?: (string)($page['description'] ?? '');
            $db->prepare("UPDATE pages SET title=?,description=?,source='editorial',content_hash=?,lastmod=NOW(),updated_at=NOW() WHERE id=?")
                ->execute([$title,$description,$hash,(int)$page['id']]);
        }

        $applied = [
            'segment_slug'=>$draft['slug'],
            'proposal'=>$proposal,
            'payload_hash'=>$hash,
        ];
        $db->prepare("INSERT INTO editorial_publications(draft_id,segment_id,status,snapshot_json,applied_json,applied_at,applied_by)
            VALUES(?,?,'active',?,?,NOW(),?)")
            ->execute([
                $draftId,(int)$draft['segment_id'],
                json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                json_encode($applied,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                adm_user()['id']??null
            ]);

        $db->prepare("UPDATE editorial_drafts SET status='applied',applied_at=NOW(),updated_at=NOW() WHERE id=?")->execute([$draftId]);
        $db->commit();
        if(function_exists('adm_sitemap_rebuild_if_changed')) adm_sitemap_rebuild_if_changed();
        adm_audit('editorial_draft_applied','editorial_draft',(string)$draftId,['segment_slug'=>$draft['slug'],'content_hash'=>$hash]);
        return ['slug'=>(string)$draft['slug'],'hash'=>$hash];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function adm_editorial_rollback_draft(int $draftId): array
{
    $db = adm_db();
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT d.*,s.slug FROM editorial_drafts d JOIN segments s ON s.id=d.segment_id WHERE d.id=? FOR UPDATE");
        $st->execute([$draftId]);
        $draft = $st->fetch();
        if (!$draft) throw new RuntimeException('Proposta não encontrada.');
        if ((string)$draft['status'] !== 'applied') throw new RuntimeException('Essa proposta não está aplicada.');

        $pst = $db->prepare("SELECT * FROM editorial_publications WHERE draft_id=? AND status='active' ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $pst->execute([$draftId]);
        $pub = $pst->fetch();
        if (!$pub) throw new RuntimeException('Snapshot de segurança não encontrado.');

        $snapshot = json_decode((string)$pub['snapshot_json'],true) ?: [];
        $seg = is_array($snapshot['segment'] ?? null) ? $snapshot['segment'] : [];
        if (!array_key_exists('payload_json',$seg)) throw new RuntimeException('Snapshot do segmento está incompleto.');

        $db->prepare('UPDATE segments SET hero_subtitle=?,challenge_copy=?,opportunity_copy=?,strategy_copy=?,cta_line=?,payload_json=?,content_hash=?,updated_at=NOW() WHERE id=?')
            ->execute([
                $seg['hero_subtitle']??'',$seg['challenge_copy']??'',$seg['opportunity_copy']??'',
                $seg['strategy_copy']??'',$seg['cta_line']??'',$seg['payload_json']??'{}',
                $seg['content_hash']??null,(int)$draft['segment_id']
            ]);

        $page = is_array($snapshot['page'] ?? null) ? $snapshot['page'] : null;
        if ($page && !empty($page['id'])) {
            $db->prepare('UPDATE pages SET title=?,description=?,source=?,content_hash=?,lastmod=?,updated_at=NOW() WHERE id=?')
                ->execute([
                    $page['title']??null,$page['description']??null,$page['source']??'import',
                    $page['content_hash']??null,$page['lastmod']??null,(int)$page['id']
                ]);
        }

        $db->prepare("UPDATE editorial_publications SET status='rolled_back',rolled_back_at=NOW(),rolled_back_by=? WHERE id=?")
            ->execute([adm_user()['id']??null,(int)$pub['id']]);
        $db->prepare("UPDATE editorial_drafts SET status='approved',applied_at=NULL,updated_at=NOW() WHERE id=?")->execute([$draftId]);
        $db->commit();
        if(function_exists('adm_sitemap_rebuild_if_changed')) adm_sitemap_rebuild_if_changed();
        adm_audit('editorial_draft_rolled_back','editorial_draft',(string)$draftId,['segment_slug'=>$draft['slug']]);
        return ['slug'=>(string)$draft['slug']];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}


function adm_editorial_validate_proposal(array $proposal, float $similarity): array
{
    $errors=[]; $warnings=[];
    $required=[
        'title'=>'title SEO','description'=>'meta description','hero_subtitle'=>'hero',
        'challenge_copy'=>'desafio','opportunity_copy'=>'oportunidade','strategy_copy'=>'estratégia',
        'cta_line'=>'CTA','diagnosis'=>'diagnóstico'
    ];
    foreach($required as $key=>$label){
        $v=trim((string)($proposal[$key]??''));
        if($v==='') $errors[]='Campo obrigatório vazio: '.$label.'.';
    }

    $arrays=[
        'recognized_pains'=>3,
        'phased_plan'=>3,
        'solution_priorities'=>3,
        'faq'=>4,
    ];
    foreach($arrays as $key=>$min){
        $v=$proposal[$key]??null;
        if(!is_array($v)||count($v)<$min) $errors[]='Bloco incompleto: '.$key.' (mínimo '.$min.').';
    }

    foreach(($proposal['faq']??[]) as $i=>$faq){
        if(!is_array($faq)||trim((string)($faq['question']??''))===''||trim((string)($faq['answer']??''))===''){
            $errors[]='FAQ #'.($i+1).' incompleto.';
        }
    }

    foreach(($proposal['phased_plan']??[]) as $i=>$phase){
        if(!is_array($phase)||trim((string)($phase['title']??''))===''||trim((string)($phase['goal']??''))===''){
            $errors[]='Etapa #'.($i+1).' do plano incompleta.';
        }
    }

    $allText=json_encode($proposal,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'';
    $markers=['�',chr(96).chr(96).chr(96),'lorem ipsum','{{','}}','[insira','<script'];
    foreach($markers as $marker){
        if(mb_stripos($allText,$marker,0,'UTF-8')!==false) $errors[]='Marcador técnico/suspeito encontrado: '.$marker;
    }

    $title=trim((string)($proposal['title']??''));
    $description=trim((string)($proposal['description']??''));
    if(mb_strlen($title,'UTF-8')<20||mb_strlen($title,'UTF-8')>90) $warnings[]='Title fora da faixa recomendada de 20–90 caracteres.';
    if(mb_strlen($description,'UTF-8')<50||mb_strlen($description,'UTF-8')>220) $warnings[]='Description fora da faixa recomendada de 50–220 caracteres.';

    $threshold=max(5,min(95,(int)adm_setting('editorial_similarity_threshold',42)));
    if($similarity >= $threshold) $errors[]='Similaridade '.$similarity.'% acima do limite automático de '.$threshold.'%.';

    $main=[];
    foreach(['challenge_copy','opportunity_copy','strategy_copy'] as $key){
        $v=trim((string)($proposal[$key]??''));
        if($v!=='') $main[$key]=mb_strtolower(preg_replace('/\s+/u',' ',$v)??$v,'UTF-8');
    }
    if(count($main)!==count(array_unique($main))) $errors[]='Blocos principais duplicados entre si.';

    $score=max(0,100-(count($errors)*18)-(count($warnings)*3));
    return ['valid'=>count($errors)===0,'score'=>$score,'errors'=>array_values(array_unique($errors)),'warnings'=>array_values(array_unique($warnings))];
}

function adm_editorial_save_auto_validation(int $draftId, array $validation, ?string $error=null): void
{
    $st=adm_db()->prepare('SELECT notes_json FROM editorial_drafts WHERE id=? LIMIT 1');
    $st->execute([$draftId]);
    $notes=json_decode((string)($st->fetchColumn()?:'{}'),true)?:[];
    $notes['auto_validation']=$validation;
    $notes['auto_validation']['checked_at']=date('c');
    if($error!==null) $notes['auto_validation']['publish_error']=$error;
    adm_db()->prepare('UPDATE editorial_drafts SET notes_json=?,updated_at=NOW() WHERE id=?')
        ->execute([json_encode($notes,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$draftId]);
}

function adm_editorial_auto_publish_draft(int $draftId): array
{
    if(!(bool)adm_setting('editorial_auto_publish_enabled',false)) return ['status'=>'disabled','draft_id'=>$draftId];
    if((string)adm_setting('content_source','files')!=='database') return ['status'=>'deferred','draft_id'=>$draftId,'reason'=>'content_source'];

    $st=adm_db()->prepare("SELECT d.*,s.slug,s.name FROM editorial_drafts d JOIN segments s ON s.id=d.segment_id WHERE d.id=? LIMIT 1");
    $st->execute([$draftId]); $draft=$st->fetch();
    if(!$draft) return ['status'=>'missing','draft_id'=>$draftId];

    $status=(string)$draft['status'];
    if($status==='applied') return ['status'=>'applied','draft_id'=>$draftId,'slug'=>$draft['slug']];
    if(in_array($status,['similarity_review','needs_review','rejected'],true)) return ['status'=>'review','draft_id'=>$draftId,'reason'=>$status];
    if(!in_array($status,['pending','approved'],true)) return ['status'=>'deferred','draft_id'=>$draftId,'reason'=>$status];

    $proposal=json_decode((string)$draft['proposed_json'],true)?:[];
    $validation=adm_editorial_validate_proposal($proposal,(float)$draft['similarity_score']);

    // A publicação editorial também respeita a trava global de unicidade de metadados.
    if(function_exists('adm_autopilot_metadata_collision') && !empty($draft['page_id'])){
        $collision=adm_autopilot_metadata_collision(
            (int)$draft['page_id'],
            trim((string)($proposal['title']??'')),
            trim((string)($proposal['description']??''))
        );
        if(!empty($collision['duplicate'])){
            $validation['valid']=false;
            $validation['errors'][]='Title/description muito semelhante à página '.$collision['route'].' ('.number_format((float)$collision['similarity'],1).'%).';
            $validation['errors']=array_values(array_unique($validation['errors']));
            $validation['score']=max(0,(int)$validation['score']-18);
        }
    }

    adm_editorial_save_auto_validation($draftId,$validation);

    if(!$validation['valid']){
        adm_db()->prepare("UPDATE editorial_drafts SET status='needs_review',updated_at=NOW() WHERE id=?")->execute([$draftId]);
        adm_audit('editorial_auto_validation_failed','editorial_draft',(string)$draftId,$validation);
        return ['status'=>'review','draft_id'=>$draftId,'score'=>$validation['score'],'errors'=>$validation['errors']];
    }

    if($status==='pending'){
        adm_db()->prepare("UPDATE editorial_drafts SET status='approved',updated_at=NOW() WHERE id=?")->execute([$draftId]);
    }

    try{
        $applied=adm_editorial_apply_draft($draftId);
        adm_audit('editorial_auto_published','editorial_draft',(string)$draftId,['score'=>$validation['score'],'slug'=>$applied['slug']]);
        return ['status'=>'applied','draft_id'=>$draftId,'slug'=>$applied['slug'],'score'=>$validation['score']];
    }catch(Throwable $e){
        adm_editorial_save_auto_validation($draftId,$validation,$e->getMessage());
        adm_log('EDITORIAL_AUTO_PUBLISH_DEFERRED',['draft_id'=>$draftId,'error'=>$e->getMessage()]);
        return ['status'=>'deferred','draft_id'=>$draftId,'reason'=>$e->getMessage(),'score'=>$validation['score']];
    }
}

function adm_editorial_auto_publish_ready(int $limit=5): array
{
    $out=['checked'=>0,'applied'=>0,'review'=>0,'deferred'=>0,'disabled'=>0];
    if(!(bool)adm_setting('editorial_auto_publish_enabled',false)){ $out['disabled']=1; return $out; }

    $limit=max(1,min(20,$limit));
    $rows=adm_db()->query("SELECT id FROM editorial_drafts WHERE status IN ('pending','approved') ORDER BY id ASC LIMIT ".$limit)->fetchAll(PDO::FETCH_COLUMN);
    foreach($rows as $id){
        $out['checked']++;
        $r=adm_editorial_auto_publish_draft((int)$id);
        if(($r['status']??'')==='applied') $out['applied']++;
        elseif(($r['status']??'')==='review') $out['review']++;
        else $out['deferred']++;
    }
    return $out;
}
