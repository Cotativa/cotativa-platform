<?php

declare(strict_types=1);

require_once __DIR__ . '/ai_router.php';

function adm_gemini_model(?array $integration = null, ?string $overrideModel = null): string
{
    $int = $integration ?? adm_integration('gemini');
    $model = trim((string)($overrideModel ?: ($int['config']['model'] ?? 'gemini-3.5-flash-lite')));

    // Compatibilidade automática com instalações antigas.
    if ($model === '' || $model === 'gemini-2.5-flash-lite') {
        return 'gemini-3.5-flash-lite';
    }
    return $model;
}

function adm_gemini_extract_text(array $json): string
{
    if (isset($json['output_text']) && is_string($json['output_text'])) {
        return trim($json['output_text']);
    }

    $chunks = [];
    foreach (($json['steps'] ?? []) as $step) {
        if (($step['type'] ?? '') !== 'model_output') continue;
        foreach (($step['content'] ?? []) as $content) {
            if (($content['type'] ?? '') === 'text' && isset($content['text'])) {
                $chunks[] = (string)$content['text'];
            }
        }
    }

    foreach (($json['outputs'] ?? []) as $output) {
        foreach (($output['content'] ?? []) as $content) {
            if (($content['type'] ?? '') === 'text' && isset($content['text'])) {
                $chunks[] = (string)$content['text'];
            }
        }
    }

    return trim(implode("\n", $chunks));
}

function adm_gemini_retry_after_seconds(array $json): int
{
    foreach (($json['error']['details'] ?? []) as $detail) {
        if (!is_array($detail)) continue;
        $delay = (string)($detail['retryDelay'] ?? '');
        if ($delay !== '' && preg_match('/^(\d+(?:\.\d+)?)s$/', $delay, $m)) {
            return max(1, (int)ceil((float)$m[1]));
        }
    }
    return 0;
}

function adm_gemini_request_single(
    string $input,
    string $key,
    string $model,
    ?array $responseSchema = null,
    ?int $maxOutputTokens = null,
    int $timeoutSeconds = 120
): array {
    $url = 'https://generativelanguage.googleapis.com/v1beta/interactions';
    $payload = [
        'model' => $model,
        'input' => $input,
        'store' => false,
    ];

    if ($responseSchema !== null) {
        $payload['response_format'] = [
            'type' => 'text',
            'mime_type' => 'application/json',
            'schema' => $responseSchema,
        ];
    }

    $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        return ['ok'=>false,'message'=>'Não foi possível serializar a requisição do Gemini: '.json_last_error_msg(),'model'=>$model,'code'=>0];
    }

    $started = microtime(true);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $key,
        ],
        CURLOPT_POSTFIELDS => $encoded,
        CURLOPT_CONNECTTIMEOUT => min(15,max(5,$timeoutSeconds)),
        CURLOPT_TIMEOUT => max(20,$timeoutSeconds),
    ]);

    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $latencyMs = (int)round((microtime(true)-$started)*1000);

    if ($body === false) {
        return ['ok'=>false,'message'=>'Falha de rede: '.$err,'code'=>0,'model'=>$model,'latency_ms'=>$latencyMs];
    }

    $json = json_decode((string)$body, true);
    if (!is_array($json)) $json = [];

    if ($code >= 200 && $code < 300) {
        $detail = adm_gemini_extract_text($json);
        if ($detail === '') {
            return ['ok'=>false,'message'=>'Gemini respondeu sem texto de saída utilizável.','code'=>$code,'model'=>$model,'latency_ms'=>$latencyMs];
        }
        return [
            'ok' => true,
            'message' => 'Gemini conectado com sucesso.',
            'detail' => $detail,
            'model' => $model,
            'code' => $code,
            'interaction_id' => (string)($json['id'] ?? ''),
            'latency_ms' => $latencyMs,
        ];
    }

    $msg = $json['error']['message'] ?? ('HTTP '.$code);
    $extra = '';
    if (!empty($json['error']['details']) && is_array($json['error']['details'])) {
        $parts = [];
        foreach ($json['error']['details'] as $detail) {
            if (!is_array($detail)) continue;
            foreach (($detail['fieldViolations'] ?? []) as $v) {
                if (!is_array($v)) continue;
                $field = trim((string)($v['field'] ?? ''));
                $desc = trim((string)($v['description'] ?? ''));
                if ($field !== '' || $desc !== '') {
                    $parts[] = trim($field.($field !== '' && $desc !== '' ? ': ' : '').$desc);
                }
            }
        }
        if ($parts) $extra = ' · '.implode(' | ', $parts);
    }

    return [
        'ok'=>false,
        'message'=>'Gemini respondeu com erro: '.$msg.$extra,
        'code'=>$code,
        'model'=>$model,
        'retry_after_seconds'=>adm_gemini_retry_after_seconds($json),
        'latency_ms'=>$latencyMs,
    ];
}

function adm_ai_prompt_policy_for_task(string $taskType): array
{
    if(!adm_table_exists('ai_prompt_templates')) return ['key'=>'','instruction'=>''];
    try{
        $st=adm_db()->prepare("SELECT prompt_key,instruction FROM ai_prompt_templates WHERE active=1 AND task_type=? ORDER BY sort_order,id LIMIT 1");
        $st->execute([$taskType]);$r=$st->fetch();
        if(!$r && $taskType!=='general'){
            $st=adm_db()->query("SELECT prompt_key,instruction FROM ai_prompt_templates WHERE active=1 AND task_type='general' ORDER BY sort_order,id LIMIT 1");
            $r=$st->fetch();
        }
        return $r?['key'=>(string)$r['prompt_key'],'instruction'=>trim((string)$r['instruction'])]:['key'=>'','instruction'=>''];
    }catch(Throwable){return ['key'=>'','instruction'=>''];}
}

function adm_ai_interaction_record(string $taskType,string $promptKey,string $input,string $model,string $status,array $result,bool $fallback): void
{
    if(!adm_table_exists('ai_interactions')) return;
    try{
        $max=60000;
        $in=mb_substr($input,0,$max);
        $out=mb_substr((string)($result['detail']??''),0,$max);
        $err=mb_substr((string)($result['message']??''),0,1900);
        adm_db()->prepare("INSERT INTO ai_interactions(interaction_id,task_type,prompt_key,model,status,http_code,is_fallback,latency_ms,input_text,output_text,error_message,created_at)
          VALUES(?,?,?,?,?,?,?,?,?,?,?,NOW())")->execute([
            (string)($result['interaction_id']??''),$taskType,$promptKey,$model,$status,(int)($result['code']??0)?:null,
            $fallback?1:0,(int)($result['latency_ms']??0)?:null,$in,$out,$status==='success'?'':$err
        ]);
    }catch(Throwable $e){adm_log('AI_INTERACTION_LOG_ERROR',['task_type'=>$taskType,'model'=>$model,'error'=>$e->getMessage()]);}
}

function adm_gemini_request(
    string $input,
    ?string $overrideKey = null,
    ?string $overrideModel = null,
    ?array $responseSchema = null,
    ?int $maxOutputTokens = null,
    ?string $taskType = null
): array {
    $int = adm_integration('gemini');
    $key = trim((string)($overrideKey ?: ($int['secret'] ?? '')));
    $taskType = trim((string)($taskType ?: 'general'));
    $managed=adm_ai_prompt_policy_for_task($taskType);
    $promptKey=(string)($managed['key']??'');
    $policy=trim((string)($managed['instruction']??''));
    if($policy!==''){
        $input .= "\n\nINSTRUÇÃO GERENCIADA COTATIVA (".$promptKey."):\n".$policy;
    }

    if ($key === '') return ['ok'=>false,'message'=>'Cadastre a chave da API do Gemini.'];
    if (!function_exists('curl_init')) return ['ok'=>false,'message'=>'Extensão cURL não disponível no servidor.'];

    $candidates = adm_ai_router_candidates($taskType, $overrideModel, $int);
    if (!$candidates) {
        return [
            'ok'=>false,
            'message'=>'Nenhum modelo de IA está disponível agora. Verifique limites internos, cooldowns e modelos habilitados.',
            'code'=>429,
            'router_exhausted'=>true,
            'task_type'=>$taskType,
        ];
    }

    $attempted = [];
    $last = null;
    foreach ($candidates as $index=>$model) {
        $routerEnabled=(bool)adm_setting('ai_router_enabled',false);
        $timeoutSeconds=($routerEnabled && $overrideModel===null) ? 60 : 120;
        if($taskType==='healthcheck') $timeoutSeconds=30;
        $result = adm_gemini_request_single($input, $key, $model, $responseSchema, $maxOutputTokens, $timeoutSeconds);
        $attempted[] = [
            'model'=>$model,
            'ok'=>(bool)($result['ok']??false),
            'code'=>(int)($result['code']??0),
        ];

        if (!empty($result['ok'])) {
            adm_ai_interaction_record($taskType,$promptKey,$input,$model,'success',$result,$index>0);
            adm_ai_router_record($model,$taskType,'success',(int)($result['code']??200),'',$index>0,0,(int)($result['latency_ms']??0),(string)($result['interaction_id']??''));
            $result['attempted_models']=$attempted;
            $result['fallback_used']=$index>0;
            $result['task_type']=$taskType;
            $result['router_enabled']=(bool)adm_setting('ai_router_enabled',false);
            return $result;
        }

        $status = adm_ai_router_classify_failure($result);
        $retry = adm_ai_router_retry_seconds($result);
        adm_ai_interaction_record($taskType,$promptKey,$input,$model,$status,$result,$index>0);
        adm_ai_router_record(
            $model,
            $taskType,
            $status,
            (int)($result['code']??0),
            (string)($result['message']??''),
            $index>0,
            $retry,
            (int)($result['latency_ms']??0),
            (string)($result['interaction_id']??'')
        );

        $last = $result;
        $forced = $overrideModel !== null && trim($overrideModel) !== '';
        $fallbackable = adm_ai_router_should_fallback($result);
        $slowTransient = $fallbackable
            && $routerEnabled
            && !$forced
            && (int)($result['latency_ms']??0) >= 45000
            && in_array($status,['degraded','limited'],true);
        if ($slowTransient) {
            $result['message']='Fallback do roteador agendado: '.(string)($result['message']??'falha transitória');
            $result['deferred_fallback']=true;
            $result['attempted_models']=$attempted;
            $result['fallback_used']=$index>0;
            $result['task_type']=$taskType;
            $result['router_enabled']=$routerEnabled;
            return $result;
        }
        if ($forced || !$fallbackable) {
            $result['attempted_models']=$attempted;
            $result['fallback_used']=$index>0;
            $result['task_type']=$taskType;
            $result['router_enabled']=(bool)adm_setting('ai_router_enabled',false);
            return $result;
        }
    }

    $last = is_array($last) ? $last : ['ok'=>false,'message'=>'Nenhum modelo respondeu.','code'=>503];
    $last['attempted_models']=$attempted;
    $last['fallback_used']=count($attempted)>1;
    $last['task_type']=$taskType;
    $last['router_enabled']=(bool)adm_setting('ai_router_enabled',false);
    return $last;
}

function adm_gemini_test(?string $overrideKey = null, ?string $overrideModel = null): array
{
    return adm_gemini_request('Responda somente: COTATIVA_OK', $overrideKey, $overrideModel, null, null, 'healthcheck');
}
