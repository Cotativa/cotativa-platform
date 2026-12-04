<?php

declare(strict_types=1);

/**
 * Radar Image Engine v4.10.39
 * ZERO-COST ROUTER: Cloudflare Workers AI → Pollinations (optional free balance) → Hugging Face.
 * AI Horde remains legacy-only and is disabled by default.
 * Card/cover = premium illustration. Internal scenes = realistic editorial photography.
 */

function adm_radar_image_zero_cost_lock(): bool
{
    return true;
}

function adm_radar_image_provider(): string
{
    $provider=trim((string)adm_setting('radar_image_provider','cloudflare'));
    return in_array($provider,['cloudflare','pollinations','huggingface','aihorde'],true)?$provider:'cloudflare';
}

function adm_radar_image_model(?string $provider=null): string
{
    $provider=$provider?:adm_radar_image_provider();
    if($provider==='pollinations'){
        return trim((string)adm_setting('radar_image_model_pollinations','flux')) ?: 'flux';
    }
    if($provider==='huggingface'){
        return trim((string)adm_setting('radar_image_model_hf','black-forest-labs/FLUX.1-schnell')) ?: 'black-forest-labs/FLUX.1-schnell';
    }
    if($provider==='aihorde'){
        // Vazio = deixar a própria Horde escolher o modelo com maior disponibilidade.
        return trim((string)adm_setting('radar_image_model_aihorde',''));
    }
    return trim((string)adm_setting('radar_image_model_cf','@cf/black-forest-labs/flux-1-schnell')) ?: '@cf/black-forest-labs/flux-1-schnell';
}

function adm_radar_image_enabled(): bool
{
    return (bool)adm_setting('radar_image_engine_enabled',true);
}

function adm_radar_image_integration(string $provider): array
{
    $slug=match($provider){
        'cloudflare'=>'cloudflare_ai',
        'pollinations'=>'pollinations_image',
        'huggingface'=>'huggingface_image',
        'aihorde'=>'aihorde_image',
        default=>'cloudflare_ai',
    };
    return adm_integration($slug);
}

function adm_radar_image_daily_cap(string $provider=''): int
{
    $legacy=max(1,min(250,(int)adm_setting('radar_image_daily_cap',60)));
    $provider=trim($provider);
    if(!in_array($provider,['cloudflare','pollinations','huggingface','aihorde'],true)) return $legacy;

    $default=match($provider){
        'cloudflare'=>140,
        'pollinations'=>30,
        'huggingface'=>20,
        'aihorde'=>1,
        default=>$legacy,
    };
    $key='radar_image_'.$provider.'_daily_cap';
    return max(1,min(250,(int)adm_setting($key,$default)));
}

function adm_radar_image_daily_requests(string $provider=''): int
{
    try{
        $provider=trim($provider);
        if(in_array($provider,['cloudflare','pollinations','huggingface','aihorde'],true)){
            $st=adm_db()->prepare("SELECT COUNT(*) FROM audit_logs
                WHERE action='radar_image_provider_request'
                  AND entity='integration' AND entity_id=?
                  AND created_at>=CURDATE()");
            $st->execute([$provider]);
            return (int)$st->fetchColumn();
        }
        $st=adm_db()->prepare("SELECT COUNT(*) FROM audit_logs
            WHERE action='radar_image_provider_request' AND created_at>=CURDATE()");
        $st->execute();
        return (int)$st->fetchColumn();
    }catch(Throwable){return 0;}
}

function adm_radar_image_quota_guard(string $provider=''): void
{
    $provider=trim($provider);
    $used=adm_radar_image_daily_requests($provider);
    $cap=adm_radar_image_daily_cap($provider);
    if($used<$cap) return;

    if(in_array($provider,['cloudflare','pollinations','huggingface','aihorde'],true)){
        throw new RuntimeException(
            'Trava zero-custo do provedor '.$provider.' atingida hoje ('.$used.'/'.$cap.'). '.
            'O próximo provedor FREE continua elegível para fallback.'
        );
    }
    throw new RuntimeException('Trava zero-custo do Radar atingida hoje. A geração foi interrompida antes de consumir mais cota.');
}

function adm_radar_image_compact_prompt(string $prompt,int $maxChars=1900,string $provider=''): array
{
    $prompt=trim((string)preg_replace('/\s+/u',' ',$prompt));
    $maxChars=max(700,min(4000,$maxChars));
    $original=mb_strlen($prompt);
    if($original<=$maxChars){
        return ['prompt'=>$prompt,'original_chars'=>$original,'final_chars'=>$original,'compacted'=>false,'provider'=>$provider];
    }

    // Keep the semantic/story opening and the safety/style tail.
    // Cloudflare FLUX rejects /prompt > 2048, so we keep a safe margin.
    $tailBudget=min(320,max(180,(int)floor($maxChars*.16)));
    $headBudget=max(400,$maxChars-$tailBudget-9);
    $head=trim(mb_substr($prompt,0,$headBudget));
    $tail=trim(mb_substr($prompt,-$tailBudget));

    // Avoid cutting the head in the middle of a word when possible.
    $cut=mb_strrpos($head,' ');
    if($cut!==false && $cut>($headBudget-80)) $head=trim(mb_substr($head,0,$cut));

    $compact=$head.' … '.$tail;
    if(mb_strlen($compact)>$maxChars) $compact=mb_substr($compact,0,$maxChars);

    return [
        'prompt'=>$compact,
        'original_chars'=>$original,
        'final_chars'=>mb_strlen($compact),
        'compacted'=>true,
        'provider'=>$provider,
    ];
}

function adm_radar_image_extract(array $json): array
{
    $found=[];
    foreach(($json['steps']??[]) as $step){
        if(!is_array($step) || (string)($step['type']??'')!=='model_output') continue;
        foreach(($step['content']??[]) as $block){
            if(!is_array($block) || (string)($block['type']??'')!=='image') continue;
            $data=trim((string)($block['data']??''));
            if($data==='') continue;
            $found[]=[
                'data'=>$data,
                'mime_type'=>(string)($block['mime_type']??'image/jpeg'),
            ];
        }
    }
    if(!$found && isset($json['output_image']) && is_array($json['output_image'])){
        $data=trim((string)($json['output_image']['data']??''));
        if($data!=='') $found[]=[
            'data'=>$data,
            'mime_type'=>(string)($json['output_image']['mime_type']??'image/jpeg'),
        ];
    }
    return $found;
}

function adm_radar_image_request_cloudflare(string $prompt,string $aspect='16:9'): array
{
    adm_radar_image_quota_guard('cloudflare');
    $i=adm_radar_image_integration('cloudflare');
    $token=trim((string)($i['secret']??''));
    $accountId=trim((string)($i['config']['account_id']??''));
    $model=adm_radar_image_model('cloudflare');
    if($token===''||$accountId==='') return ['ok'=>false,'message'=>'Cloudflare Workers AI ainda não está conectado.','code'=>0,'provider'=>'cloudflare','model'=>$model];
    if(!function_exists('curl_init')) return ['ok'=>false,'message'=>'Extensão cURL indisponível.','code'=>0,'provider'=>'cloudflare','model'=>$model];

    $promptMeta=adm_radar_image_compact_prompt($prompt,1900,'cloudflare');
    $prompt=(string)$promptMeta['prompt'];
    if(!empty($promptMeta['compacted'])){
        adm_audit('radar_image_prompt_compacted','integration','cloudflare',[
            'original_chars'=>(int)$promptMeta['original_chars'],
            'final_chars'=>(int)$promptMeta['final_chars'],
            'limit'=>1900,
            'model'=>$model,
        ]);
    }

    $payload=['prompt'=>$prompt,'steps'=>4];
    $encoded=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($encoded===false) return ['ok'=>false,'message'=>'Falha ao serializar prompt Cloudflare.','code'=>0,'provider'=>'cloudflare','model'=>$model];

    $url='https://api.cloudflare.com/client/v4/accounts/'.rawurlencode($accountId).'/ai/run/'.str_replace('%2F','/',rawurlencode($model));
    $started=microtime(true);
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_POST=>true,
        CURLOPT_HTTPHEADER=>[
            'Authorization: Bearer '.$token,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS=>$encoded,
        CURLOPT_CONNECTTIMEOUT=>15,
        CURLOPT_TIMEOUT=>150,
    ]);
    $body=curl_exec($ch);
    $err=(string)curl_error($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    $latency=(int)round((microtime(true)-$started)*1000);

    adm_audit('radar_image_provider_request','integration','cloudflare',[
        'code'=>$code,'model'=>$model,'latency_ms'=>$latency,
        'prompt_chars'=>(int)($promptMeta['final_chars']??mb_strlen($prompt)),
        'prompt_compacted'=>!empty($promptMeta['compacted']),
    ]);

    if($body===false||$body==='') return ['ok'=>false,'message'=>'Falha de rede Cloudflare: '.$err,'code'=>$code,'provider'=>'cloudflare','model'=>$model,'latency_ms'=>$latency];
    $json=json_decode((string)$body,true);
    if(!is_array($json)) $json=[];
    if($code<200||$code>=300||empty($json['success'])){
        $msg='HTTP '.$code;
        if(!empty($json['errors'][0]['message'])) $msg=(string)$json['errors'][0]['message'];
        return ['ok'=>false,'message'=>'Cloudflare Workers AI respondeu com erro: '.$msg,'code'=>$code,'provider'=>'cloudflare','model'=>$model,'latency_ms'=>$latency];
    }
    $data=trim((string)($json['result']['image']??''));
    $raw=$data!==''?base64_decode($data,true):false;
    if($raw===false||strlen($raw)<1000) return ['ok'=>false,'message'=>'Cloudflare respondeu sem imagem utilizável.','code'=>$code,'provider'=>'cloudflare','model'=>$model,'latency_ms'=>$latency];
    return ['ok'=>true,'bytes'=>$raw,'mime_type'=>'image/jpeg','provider'=>'cloudflare','model'=>$model,'code'=>$code,'latency_ms'=>$latency];
}

function adm_radar_image_request_hf(string $prompt,string $aspect='16:9'): array
{
    adm_radar_image_quota_guard('huggingface');
    $promptMeta=adm_radar_image_compact_prompt($prompt,2400,'huggingface');
    $prompt=(string)$promptMeta['prompt'];
    $i=adm_radar_image_integration('huggingface');
    $key=trim((string)($i['secret']??''));
    $model=adm_radar_image_model('huggingface');
    if($key==='') return ['ok'=>false,'message'=>'Hugging Face ainda não está conectado.','code'=>0,'provider'=>'huggingface','model'=>$model];
    if(!function_exists('curl_init')) return ['ok'=>false,'message'=>'Extensão cURL indisponível.','code'=>0,'provider'=>'huggingface','model'=>$model];

    [$w,$h]=match($aspect){
        '3:2'=>[960,640],
        '4:5'=>[768,960],
        default=>[1024,576],
    };
    $payload=[
        'inputs'=>$prompt,
        'parameters'=>[
            'width'=>$w,
            'height'=>$h,
            'num_inference_steps'=>4,
            'guidance_scale'=>3.5,
        ],
        'options'=>['wait_for_model'=>true],
    ];
    $encoded=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($encoded===false) return ['ok'=>false,'message'=>'Falha ao serializar prompt Hugging Face.','code'=>0,'provider'=>'huggingface','model'=>$model];

    $url='https://router.huggingface.co/hf-inference/models/'.str_replace('%2F','/',rawurlencode($model));
    $started=microtime(true);
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_POST=>true,
        CURLOPT_HTTPHEADER=>[
            'Authorization: Bearer '.$key,
            'Content-Type: application/json',
            'Accept: image/jpeg,image/png,image/webp,*/*',
        ],
        CURLOPT_POSTFIELDS=>$encoded,
        CURLOPT_CONNECTTIMEOUT=>15,
        CURLOPT_TIMEOUT=>150,
    ]);
    $body=curl_exec($ch);
    $err=(string)curl_error($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    $ctype=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    $latency=(int)round((microtime(true)-$started)*1000);

    adm_audit('radar_image_provider_request','integration','huggingface',['code'=>$code,'model'=>$model,'latency_ms'=>$latency]);

    if($body===false||$body==='') return ['ok'=>false,'message'=>'Falha de rede Hugging Face: '.$err,'code'=>$code,'provider'=>'huggingface','model'=>$model,'latency_ms'=>$latency];
    if($code<200||$code>=300){
        $j=json_decode((string)$body,true);
        $msg=is_array($j)?(string)($j['error']??$j['message']??('HTTP '.$code)):('HTTP '.$code);
        return ['ok'=>false,'message'=>'Hugging Face respondeu com erro: '.$msg,'code'=>$code,'provider'=>'huggingface','model'=>$model,'latency_ms'=>$latency];
    }
    if(strlen((string)$body)<1000) return ['ok'=>false,'message'=>'Hugging Face respondeu sem imagem utilizável.','code'=>$code,'provider'=>'huggingface','model'=>$model,'latency_ms'=>$latency];

    return ['ok'=>true,'bytes'=>(string)$body,'mime_type'=>$ctype?:'image/jpeg','provider'=>'huggingface','model'=>$model,'code'=>$code,'latency_ms'=>$latency];
}

function adm_radar_image_request_pollinations(string $prompt,string $aspect='16:9'): array
{
    adm_radar_image_quota_guard('pollinations');
    $promptMeta=adm_radar_image_compact_prompt($prompt,1600,'pollinations');
    $prompt=(string)$promptMeta['prompt'];
    $i=adm_radar_image_integration('pollinations');
    $key=trim((string)($i['secret']??''));
    $model=adm_radar_image_model('pollinations');
    if(empty($i['enabled'])||$key===''){
        return ['ok'=>false,'message'=>'Pollinations ainda não está conectado.','code'=>0,'provider'=>'pollinations','model'=>$model];
    }
    if(!function_exists('curl_init')) return ['ok'=>false,'message'=>'Extensão cURL indisponível.','code'=>0,'provider'=>'pollinations','model'=>$model];

    [$w,$h]=match($aspect){
        '3:2'=>[960,640],
        '4:5'=>[768,960],
        default=>[1024,576],
    };
    $url='https://gen.pollinations.ai/image/'.rawurlencode($prompt).'?'.http_build_query([
        'model'=>$model,'width'=>$w,'height'=>$h,'nologo'=>'true',
    ]);
    $started=microtime(true);
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_FOLLOWLOCATION=>true,
        CURLOPT_MAXREDIRS=>3,
        CURLOPT_HTTPHEADER=>[
            'Authorization: Bearer '.$key,
            'Accept: image/jpeg,image/png,image/webp,*/*',
        ],
        CURLOPT_CONNECTTIMEOUT=>15,
        CURLOPT_TIMEOUT=>150,
        CURLOPT_SSL_VERIFYPEER=>true,
    ]);
    $body=curl_exec($ch);
    $err=(string)curl_error($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    $ctype=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    $latency=(int)round((microtime(true)-$started)*1000);

    adm_audit('radar_image_provider_request','integration','pollinations',[
        'code'=>$code,'model'=>$model,'latency_ms'=>$latency,
    ]);

    if($body===false||$body===''){
        return ['ok'=>false,'message'=>'Falha de rede Pollinations: '.$err,'code'=>$code,'provider'=>'pollinations','model'=>$model,'latency_ms'=>$latency];
    }
    if($code<200||$code>=300){
        $json=json_decode((string)$body,true);
        $msg=is_array($json)?(string)($json['message']??$json['error']??('HTTP '.$code)):('HTTP '.$code);
        return ['ok'=>false,'message'=>'Pollinations respondeu com erro: '.$msg,'code'=>$code,'provider'=>'pollinations','model'=>$model,'latency_ms'=>$latency];
    }
    if(strlen((string)$body)<1000){
        return ['ok'=>false,'message'=>'Pollinations respondeu sem imagem utilizável.','code'=>$code,'provider'=>'pollinations','model'=>$model,'latency_ms'=>$latency];
    }
    return [
        'ok'=>true,'bytes'=>(string)$body,'mime_type'=>$ctype?:'image/jpeg',
        'provider'=>'pollinations','model'=>$model,'code'=>$code,'latency_ms'=>$latency
    ];
}

function adm_radar_image_aihorde_pending_key(string $prompt,string $aspect): string
{
    return 'radar_image_aihorde_pending_'.substr(hash('sha256',$aspect.'|'.$prompt),0,32);
}

function adm_radar_image_aihorde_pending_get(string $prompt,string $aspect): array
{
    $key=adm_radar_image_aihorde_pending_key($prompt,$aspect);
    $state=adm_setting($key,[]);
    if(!is_array($state)) return [];
    $id=trim((string)($state['id']??''));
    $created=trim((string)($state['created_at']??''));
    $ts=$created!==''?strtotime($created):false;
    if($id===''||$ts===false||$ts<time()-(20*60)){
        adm_set_setting($key,[],'json');
        return [];
    }
    return $state;
}

function adm_radar_image_aihorde_pending_save(string $prompt,string $aspect,string $id,array $meta=[]): void
{
    adm_set_setting(adm_radar_image_aihorde_pending_key($prompt,$aspect),array_merge([
        'id'=>$id,'created_at'=>adm_now(),'aspect'=>$aspect,
    ],$meta),'json');
}

function adm_radar_image_aihorde_pending_clear(string $prompt,string $aspect): void
{
    adm_set_setting(adm_radar_image_aihorde_pending_key($prompt,$aspect),[],'json');
}

function adm_radar_image_aihorde_http(string $method,string $path,string $apiKey,array $payload=[]): array
{
    if(!function_exists('curl_init')) return ['ok'=>false,'code'=>0,'json'=>[],'body'=>'','message'=>'Extensão cURL indisponível.','latency_ms'=>0];
    $url='https://aihorde.net'.('/'.ltrim($path,'/'));
    $headers=[
        'Accept: application/json',
        'Client-Agent: Cotativa:v4.10.24:https://cotativa.com',
        'apikey: '.$apiKey,
    ];
    $opts=[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CUSTOMREQUEST=>$method,
        CURLOPT_CONNECTTIMEOUT=>12,
        CURLOPT_TIMEOUT=>40,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_HTTPHEADER=>$headers,
    ];
    if($method!=='GET'){
        $encoded=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if($encoded===false) return ['ok'=>false,'code'=>0,'json'=>[],'body'=>'','message'=>'Falha ao serializar pedido AI Horde.','latency_ms'=>0];
        $headers[]='Content-Type: application/json';
        $opts[CURLOPT_HTTPHEADER]=$headers;
        $opts[CURLOPT_POSTFIELDS]=$encoded;
    }

    $started=microtime(true);
    $ch=curl_init($url);
    curl_setopt_array($ch,$opts);
    $body=curl_exec($ch);
    $err=(string)curl_error($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    $latency=(int)round((microtime(true)-$started)*1000);

    if($body===false) return ['ok'=>false,'code'=>$code,'json'=>[],'body'=>'','message'=>'AI Horde: '.$err,'latency_ms'=>$latency];
    $json=json_decode((string)$body,true);
    if(!is_array($json)) $json=[];
    $message=(string)($json['message']??$json['error']??($code>=200&&$code<300?'OK':'HTTP '.$code));
    return [
        'ok'=>$code>=200&&$code<300,
        'code'=>$code,'json'=>$json,'body'=>(string)$body,
        'message'=>$message,'latency_ms'=>$latency,
    ];
}

function adm_radar_image_aihorde_download(string $value): array
{
    $value=trim($value);
    if($value==='') return ['ok'=>false,'bytes'=>'','mime_type'=>'','message'=>'AI Horde retornou imagem vazia.'];

    if(preg_match('#^https://#i',$value)){
        if(!function_exists('curl_init')) return ['ok'=>false,'bytes'=>'','mime_type'=>'','message'=>'cURL indisponível para baixar imagem AI Horde.'];
        $bytes='';$tooLarge=false;
        $ch=curl_init($value);
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>false,
            CURLOPT_FOLLOWLOCATION=>true,
            CURLOPT_MAXREDIRS=>3,
            CURLOPT_CONNECTTIMEOUT=>12,
            CURLOPT_TIMEOUT=>50,
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_WRITEFUNCTION=>function($ch,string $chunk)use(&$bytes,&$tooLarge){
                if(strlen($bytes)+strlen($chunk)>20*1024*1024){$tooLarge=true;return 0;}
                $bytes.=$chunk;return strlen($chunk);
            },
        ]);
        $ok=curl_exec($ch);
        $err=(string)curl_error($ch);
        $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
        $ctype=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        if($tooLarge) return ['ok'=>false,'bytes'=>'','mime_type'=>'','message'=>'Imagem AI Horde excedeu 20 MB.'];
        if($ok===false||$code<200||$code>=300||strlen($bytes)<1000){
            return ['ok'=>false,'bytes'=>'','mime_type'=>'','message'=>'Falha ao baixar imagem AI Horde'.($err!==''?': '.$err:' · HTTP '.$code)];
        }
        return ['ok'=>true,'bytes'=>$bytes,'mime_type'=>$ctype?:'image/webp','message'=>'OK'];
    }

    if(str_starts_with($value,'data:')&&str_contains($value,',')) $value=substr($value,strpos($value,',')+1);
    $raw=base64_decode($value,true);
    if($raw===false||strlen($raw)<1000) return ['ok'=>false,'bytes'=>'','mime_type'=>'','message'=>'Imagem AI Horde não veio em URL HTTPS nem Base64 utilizável.'];
    return ['ok'=>true,'bytes'=>$raw,'mime_type'=>'image/webp','message'=>'OK'];
}

function adm_radar_image_request_aihorde(string $prompt,string $aspect='16:9'): array
{
    $i=adm_radar_image_integration('aihorde');
    if(empty($i['enabled'])) return ['ok'=>false,'message'=>'AI Horde está desativado.','code'=>0,'provider'=>'aihorde','model'=>''];

    $apiKey=trim((string)($i['secret']??''));
    $anonymous=$apiKey==='';
    if($apiKey==='') $apiKey='0000000000';
    $model=trim((string)($i['config']['model']??adm_radar_image_model('aihorde')));
    $pending=adm_radar_image_aihorde_pending_get($prompt,$aspect);
    $requestId=trim((string)($pending['id']??''));

    if($requestId===''){
        adm_radar_image_quota_guard('aihorde');
        [$w,$h]=match($aspect){
            '3:2'=>[768,512],
            '4:5'=>[512,640],
            default=>[896,512],
        };
        $payload=[
            'prompt'=>$prompt,
            'params'=>[
                'width'=>$w,'height'=>$h,'steps'=>20,'n'=>1,
                'sampler_name'=>'k_euler_a','cfg_scale'=>7,
            ],
            'nsfw'=>false,
            'censor_nsfw'=>true,
            'trusted_workers'=>false,
            'validated_backends'=>true,
            'slow_workers'=>true,
            'extra_slow_workers'=>true,
            'r2'=>true,
            'shared'=>true,
            'allow_downgrade'=>true,
        ];
        if($model!=='') $payload['models']=[$model];

        $submit=adm_radar_image_aihorde_http('POST','/api/v2/generate/async',$apiKey,$payload);
        adm_audit('radar_image_provider_request','integration','aihorde',[
            'code'=>(int)$submit['code'],'model'=>$model!==''?$model:'auto',
            'latency_ms'=>(int)$submit['latency_ms'],'anonymous'=>$anonymous,
        ]);
        if(empty($submit['ok'])||(int)$submit['code']!==202){
            return [
                'ok'=>false,'message'=>'AI Horde respondeu com erro: '.(string)$submit['message'],
                'code'=>(int)$submit['code'],'provider'=>'aihorde','model'=>$model?:'auto',
            ];
        }
        $requestId=trim((string)($submit['json']['id']??''));
        if($requestId==='') return ['ok'=>false,'message'=>'AI Horde aceitou o pedido, mas não retornou request ID.','code'=>202,'provider'=>'aihorde','model'=>$model?:'auto'];
        adm_radar_image_aihorde_pending_save($prompt,$aspect,$requestId,[
            'model'=>$model,'anonymous'=>$anonymous,
        ]);
        adm_log('RADAR_IMAGE_AIHORDE_SUBMITTED',['request_id'=>$requestId,'model'=>$model?:'auto','anonymous'=>$anonymous]);
    }

    // Uma consulta imediata curta permite aproveitar respostas rápidas sem prender o Worker.
    // Se ainda estiver na fila comunitária, o próprio job volta em ~1 minuto usando o mesmo request ID.
    for($attempt=0;$attempt<3;$attempt++){
        if($attempt>0) usleep(1200000);
        $check=adm_radar_image_aihorde_http('GET','/api/v2/generate/check/'.rawurlencode($requestId),$apiKey);
        if((int)$check['code']===404){
            adm_radar_image_aihorde_pending_clear($prompt,$aspect);
            return [
                'ok'=>false,'message'=>'Fallback do roteador agendado: pedido AI Horde expirou; será recriado no próximo ciclo.',
                'code'=>202,'provider'=>'aihorde','model'=>$model?:'auto','deferred'=>true,
            ];
        }
        if(empty($check['ok'])){
            return ['ok'=>false,'message'=>'AI Horde check: '.(string)$check['message'],'code'=>(int)$check['code'],'provider'=>'aihorde','model'=>$model?:'auto'];
        }
        if(!empty($check['json']['faulted'])){
            adm_radar_image_aihorde_pending_clear($prompt,$aspect);
            return ['ok'=>false,'message'=>'AI Horde informou falha terminal na geração.','code'=>500,'provider'=>'aihorde','model'=>$model?:'auto'];
        }
        if(!empty($check['json']['done'])) break;

        if($attempt===2){
            $queue=(int)($check['json']['queue_position']??0);
            $wait=(int)($check['json']['wait_time']??0);
            return [
                'ok'=>false,
                'message'=>'Fallback do roteador agendado: AI Horde processando request '.$requestId.
                    ($queue>0?' · fila '.$queue:'').($wait>0?' · estimativa '.$wait.'s':'').'.',
                'code'=>202,'provider'=>'aihorde','model'=>$model?:'auto','deferred'=>true,'request_id'=>$requestId,
            ];
        }
    }

    $status=adm_radar_image_aihorde_http('GET','/api/v2/generate/status/'.rawurlencode($requestId),$apiKey);
    if(empty($status['ok'])){
        if((int)$status['code']===404) adm_radar_image_aihorde_pending_clear($prompt,$aspect);
        return ['ok'=>false,'message'=>'AI Horde status: '.(string)$status['message'],'code'=>(int)$status['code'],'provider'=>'aihorde','model'=>$model?:'auto'];
    }

    $generations=is_array($status['json']['generations']??null)?$status['json']['generations']:[];
    $generation=$generations[0]??[];
    if(!is_array($generation)||trim((string)($generation['img']??''))===''){
        return [
            'ok'=>false,'message'=>'Fallback do roteador agendado: AI Horde marcou a solicitação como pronta, mas a imagem ainda não foi materializada.',
            'code'=>202,'provider'=>'aihorde','model'=>$model?:'auto','deferred'=>true,'request_id'=>$requestId,
        ];
    }
    if(!empty($generation['censored'])){
        adm_radar_image_aihorde_pending_clear($prompt,$aspect);
        return ['ok'=>false,'message'=>'AI Horde censurou a geração; o Radar não utilizará essa imagem.','code'=>422,'provider'=>'aihorde','model'=>$model?:'auto'];
    }

    $download=adm_radar_image_aihorde_download((string)$generation['img']);
    if(empty($download['ok'])){
        return ['ok'=>false,'message'=>(string)$download['message'],'code'=>502,'provider'=>'aihorde','model'=>$model?:'auto'];
    }

    adm_radar_image_aihorde_pending_clear($prompt,$aspect);
    adm_log('RADAR_IMAGE_AIHORDE_READY',['request_id'=>$requestId,'bytes'=>strlen((string)$download['bytes'])]);
    return [
        'ok'=>true,'bytes'=>(string)$download['bytes'],'mime_type'=>(string)$download['mime_type'],
        'provider'=>'aihorde','model'=>(string)($generation['model']??($model?:'auto')),
        'code'=>200,'request_id'=>$requestId,'anonymous'=>$anonymous,
    ];
}

function adm_radar_image_provider_cooldown_state(string $provider): array
{
    $provider=in_array($provider,['cloudflare','pollinations','huggingface','aihorde'],true)?$provider:'cloudflare';
    $until=trim((string)adm_setting('radar_image_'.$provider.'_cooldown_until',''));
    $reason=trim((string)adm_setting('radar_image_'.$provider.'_cooldown_reason',''));
    $ts=$until!==''?strtotime($until):false;
    $active=$ts!==false&&$ts>time();

    if(!$active&&$until!==''){
        adm_set_setting('radar_image_'.$provider.'_cooldown_until','');
        adm_set_setting('radar_image_'.$provider.'_cooldown_reason','');
        $until='';$reason='';
    }
    return ['provider'=>$provider,'active'=>$active,'until'=>$until,'reason'=>$reason];
}

function adm_radar_image_provider_quota_failure(array $result): bool
{
    $code=(int)($result['code']??0);
    $message=mb_strtolower(trim((string)($result['message']??'')));
    if(in_array($code,[402,429],true)) return true;
    if($message==='') return false;
    return preg_match('/daily free allocation|used up your daily|quota|free tier|resource[_ ]?exhausted|rate limit|too many requests|neurons|payment required|budget exhausted|pollen|limite di[aá]rio|cota gratuita/iu',$message)===1;
}

function adm_radar_image_daily_reset_at(string $provider): string
{
    $provider=in_array($provider,['cloudflare','pollinations','huggingface','aihorde'],true)?$provider:'cloudflare';

    // Cloudflare Workers AI reinicia a franquia diária em 00:00 UTC.
    // Usamos 5 minutos de margem para evitar corrida no instante da virada.
    if($provider==='cloudflare'){
        $utc=new DateTimeImmutable('now',new DateTimeZone('UTC'));
        $resetUtc=$utc->modify('tomorrow')->setTime(0,5,0);
        $localTz=date_default_timezone_get()?:'UTC';
        return $resetUtc->setTimezone(new DateTimeZone($localTz))->format('Y-m-d H:i:s');
    }

    // Demais provedores mantêm a janela conservadora local até termos
    // um reset oficial específico por provedor.
    $tomorrow=strtotime('tomorrow 00:20');
    return date('Y-m-d H:i:s',$tomorrow!==false?$tomorrow:time()+21600);
}

function adm_radar_image_provider_open_cooldown(string $provider,array $result): array
{
    $provider=in_array($provider,['cloudflare','pollinations','huggingface','aihorde'],true)?$provider:'cloudflare';
    $message=trim((string)($result['message']??'Cota gratuita temporariamente indisponível.'));
    $lower=mb_strtolower($message);
    $daily=preg_match('/daily free allocation|used up your daily|neurons|limite di[aá]rio|cota gratuita/iu',$lower)===1;

    if($daily){
        $until=adm_radar_image_daily_reset_at($provider);
    }else{
        $minutes=max(30,min(720,(int)adm_setting('radar_image_provider_rate_cooldown_minutes',120)));
        $until=date('Y-m-d H:i:s',time()+($minutes*60));
    }

    adm_set_setting('radar_image_'.$provider.'_cooldown_until',$until);
    adm_set_setting('radar_image_'.$provider.'_cooldown_reason',mb_substr($message,0,600));
    adm_log('RADAR_IMAGE_PROVIDER_COOLDOWN',[
        'provider'=>$provider,'until'=>$until,'code'=>(int)($result['code']??0),'reason'=>mb_substr($message,0,600),
    ]);
    return ['provider'=>$provider,'active'=>true,'until'=>$until,'reason'=>$message];
}

function adm_radar_image_provider_close_cooldown(string $provider): void
{
    $provider=in_array($provider,['cloudflare','pollinations','huggingface','aihorde'],true)?$provider:'cloudflare';
    $state=adm_radar_image_provider_cooldown_state($provider);
    if(empty($state['active'])&&trim((string)($state['until']??''))==='') return;
    adm_set_setting('radar_image_'.$provider.'_cooldown_until','');
    adm_set_setting('radar_image_'.$provider.'_cooldown_reason','');
    adm_log('RADAR_IMAGE_PROVIDER_RESUMED',['provider'=>$provider]);
}

function adm_radar_image_provider_available(string $provider): array
{
    $i=adm_radar_image_integration($provider);
    $enabled=!empty($i['enabled']);
    $secret=trim((string)($i['secret']??''));
    $config=is_array($i['config']??null)?$i['config']:[];
    $reason='ready';

    if($provider==='cloudflare'){
        $accountId=trim((string)($config['account_id']??''));
        $connected=$enabled&&$secret!==''&&$accountId!=='';
        if(!$enabled)$reason='disabled';
        elseif($secret==='')$reason='token_missing';
        elseif($accountId==='')$reason='account_id_missing';
    }elseif(in_array($provider,['pollinations','huggingface'],true)){
        $connected=$enabled&&$secret!=='';
        if(!$enabled)$reason='disabled';
        elseif($secret==='')$reason='token_missing';
    }else{
        // Horde remains visible only for legacy observability; new routing never selects it.
        $connected=$enabled;
        if(!$enabled)$reason='legacy_disabled';
    }

    $cooldown=adm_radar_image_provider_cooldown_state($provider);
    $used=adm_radar_image_daily_requests($provider);
    $cap=adm_radar_image_daily_cap($provider);
    $budgetExhausted=$used>=$cap;
    if(!empty($cooldown['active']))$reason='cooldown';
    elseif($budgetExhausted)$reason='internal_daily_cap';

    return [
        'provider'=>$provider,
        'enabled'=>$enabled,
        'connected'=>$connected,
        'reason'=>$reason,
        'anonymous'=>$provider==='aihorde'&&$secret==='',
        'cooldown'=>$cooldown,
        'daily_used'=>$used,
        'daily_cap'=>$cap,
        'budget_exhausted'=>$budgetExhausted,
        'ready'=>$connected&&empty($cooldown['active'])&&!$budgetExhausted&&$provider!=='aihorde',
    ];
}

function adm_radar_image_engine_capacity(): array
{
    $states=[];$fastReady=false;$hordeReady=false;
    foreach(['cloudflare','pollinations','huggingface','aihorde'] as $provider){
        $state=adm_radar_image_provider_available($provider);
        $states[$provider]=$state;
        if(!empty($state['ready'])){
            if($provider==='aihorde') $hordeReady=true;
            else $fastReady=true;
        }
    }

    $hordeInflight=0;
    try{
        $hordeInflight=(int)adm_db()->query("SELECT COUNT(*) FROM jobs
            WHERE type IN ('radar_image_generate','social_image_autopilot')
              AND status='retry'
              AND last_error LIKE '%AI Horde processando request%'")->fetchColumn();
    }catch(Throwable){}

    // Community fallback is intentionally throttled. Without this guard every new
    // article can open another Horde request and turn external waiting into a retry avalanche.
    $hordeSlots=max(1,min(3,(int)adm_setting('radar_image_aihorde_max_inflight',1)));
    $readyForNew=$fastReady;

    return [
        'ready_for_new'=>$readyForNew,
        'fast_ready'=>$fastReady,
        'horde_ready'=>$hordeReady,
        'horde_inflight'=>$hordeInflight,
        'horde_slots'=>$hordeSlots,
        'providers'=>$states,
    ];
}

function adm_radar_image_release_waiting_retries(int $limit=8): array
{
    $limit=max(1,min(100,$limit));
    $releasedSemantic=0;$releasedQuota=0;
    try{
        $rows=adm_db()->query("SELECT id,payload_json,last_error FROM jobs
            WHERE type='radar_image_generate' AND status='retry'
              AND last_error LIKE '%Semantic Image Gate%'
            ORDER BY id ASC LIMIT ".$limit)->fetchAll()?:[];

        foreach($rows as $row){
            $payload=json_decode((string)($row['payload_json']??'{}'),true)?:[];
            $slug=trim((string)($payload['slug']??''));
            if($slug==='') continue;
            $st=adm_db()->prepare("SELECT payload_json FROM articles WHERE slug=? LIMIT 1");
            $st->execute([$slug]);
            $article=json_decode((string)($st->fetchColumn()?:'{}'),true)?:[];
            $candidate=trim((string)($article['image_semantic_candidate']??''));
            if($candidate==='') continue;
            $abs=COTATIVA_ROOT.'/'.ltrim($candidate,'/');
            if(!is_file($abs)||!is_readable($abs)) continue;

            adm_db()->prepare("UPDATE jobs SET status='pending',run_after=NOW(),locked_at=NULL,
                progress_percent=12,progress_stage='Semantic Gate recovery',
                progress_message='Candidato já gerado será concluído sem bloquear a fila por quota do gate.',
                progress_updated_at=NOW(),updated_at=NOW() WHERE id=? AND status='retry'")
                ->execute([(int)$row['id']]);
            $releasedSemantic++;
        }

        $capacity=adm_radar_image_engine_capacity();
        if(!empty($capacity['ready_for_new'])){
            $remaining=max(0,min(2,$limit-$releasedSemantic));
            if($remaining>0){
                $quotaRows=adm_db()->query("SELECT id FROM jobs
                    WHERE type IN ('radar_image_generate','social_image_autopilot')
                      AND status='retry'
                      AND last_error IS NOT NULL
                      AND last_error NOT LIKE '%Semantic Image Gate%'
                      AND (
                        last_error LIKE '%quota%' OR last_error LIKE '%HTTP 429%' OR
                        last_error LIKE '%429%' OR last_error LIKE '%rate limit%' OR
                        last_error LIKE '%trava zero-custo%' OR last_error LIKE '%cota gratuita%'
                      )
                    ORDER BY run_after ASC,id ASC LIMIT ".$remaining)->fetchAll(PDO::FETCH_COLUMN)?:[];
                foreach($quotaRows as $id){
                    adm_db()->prepare("UPDATE jobs SET status='pending',run_after=NOW(),locked_at=NULL,
                        progress_stage='Quota recovery',progress_message='Provedor FREE voltou a ter capacidade; retomando sem criar job duplicado.',
                        progress_updated_at=NOW(),updated_at=NOW() WHERE id=? AND status='retry'")
                        ->execute([(int)$id]);
                    $releasedQuota++;
                }
            }
        }
    }catch(Throwable $e){
        adm_log('RADAR_IMAGE_RETRY_RELEASE_ERROR',['error'=>$e->getMessage()]);
    }

    if($releasedSemantic>0||$releasedQuota>0){
        adm_log('RADAR_IMAGE_RETRIES_RELEASED',[
            'semantic'=>$releasedSemantic,'quota'=>$releasedQuota,
        ]);
    }
    return ['semantic'=>$releasedSemantic,'quota'=>$releasedQuota,'released'=>$releasedSemantic+$releasedQuota];
}

function adm_radar_image_request(string $prompt,string $aspect='16:9',string $size='1K'): array
{
    $primary=adm_radar_image_provider();
    $order=match($primary){
        'pollinations'=>['pollinations','cloudflare','huggingface'],
        'huggingface'=>['huggingface','cloudflare','pollinations'],
        // Horde is legacy-only: old pending requests may finish, but new work never starts there.
        'aihorde'=>['cloudflare','pollinations','huggingface'],
        default=>['cloudflare','pollinations','huggingface'],
    };
    $last=['ok'=>false,'message'=>'Nenhum provedor gratuito de imagem está conectado.','code'=>0,'provider'=>'none'];
    $skipped=[];$attempted=[];

    foreach($order as $provider){
        $availability=adm_radar_image_provider_available($provider);
        $pendingHorde=$provider==='aihorde'?adm_radar_image_aihorde_pending_get($prompt,$aspect):[];
        if($provider==='aihorde'&&$pendingHorde&&!empty($availability['connected'])){
            $availability['budget_exhausted']=false;
            $availability['cooldown']['active']=false;
            $availability['ready']=true;
        }
        if(empty($availability['connected'])){
            $skipped[]=$provider.':not_connected';
            continue;
        }
        if(!empty($availability['budget_exhausted'])){
            $skipped[]=$provider.':internal_daily_cap';
            $last=[
                'ok'=>false,
                'message'=>'Trava zero-custo do provedor '.$provider.' atingida hoje ('.
                    (int)$availability['daily_used'].'/'.(int)$availability['daily_cap'].
                    '). O fallback FREE continua procurando outro provedor.',
                'code'=>429,'provider'=>$provider,'internal_guard'=>true,
            ];
            continue;
        }
        if(!empty($availability['cooldown']['active'])){
            $skipped[]=$provider.':cooldown';
            $last=[
                'ok'=>false,
                'message'=>ucfirst($provider).' em cooldown ZERO-COST até '.(string)$availability['cooldown']['until'].'. '.(string)$availability['cooldown']['reason'],
                'code'=>429,'provider'=>$provider,'cooldown_until'=>(string)$availability['cooldown']['until'],
            ];
            continue;
        }

        $attempted[]=$provider;
        try{
            $r=match($provider){
                'cloudflare'=>adm_radar_image_request_cloudflare($prompt,$aspect),
                'pollinations'=>adm_radar_image_request_pollinations($prompt,$aspect),
                'huggingface'=>adm_radar_image_request_hf($prompt,$aspect),
                'aihorde'=>adm_radar_image_request_aihorde($prompt,$aspect),
                default=>['ok'=>false,'message'=>'Provedor inválido.','code'=>0,'provider'=>$provider],
            };
        }catch(RuntimeException $e){
            $msg=$e->getMessage();
            if(str_contains(mb_strtolower($msg),'trava zero-custo do provedor')){
                $r=['ok'=>false,'message'=>$msg,'code'=>429,'provider'=>$provider,'internal_guard'=>true];
            }else{
                throw $e;
            }
        }

        if(!empty($r['ok'])){
            adm_radar_image_provider_close_cooldown($provider);
            $r['fallback_chain']=$attempted;
            $r['skipped']=$skipped;
            return $r;
        }

        $last=$r;
        // AI Horde em processamento não é falha: o job deve voltar rapidamente
        // e consultar o mesmo request ID, sem enviar uma segunda geração.
        if(!empty($r['deferred'])){
            $last['fallback_chain']=$attempted;
            $last['skipped']=$skipped;
            return $last;
        }

        if(adm_radar_image_provider_quota_failure($r)){
            if(empty($r['internal_guard'])){
                $cooldown=adm_radar_image_provider_open_cooldown($provider,$r);
                $last['cooldown_until']=$cooldown['until'];
            }
            continue;
        }
    }

    $last['fallback_chain']=$attempted;
    $last['skipped']=$skipped;
    if(!$attempted&&$skipped){
        $last['message']='Image Engine ZERO-COST: quota/cooldown FREE aguardando provedor gratuito disponível · '.implode(' · ',$skipped).'.';
    }elseif(empty($last['ok'])&&count($attempted)>1){
        $last['message']=trim((string)($last['message']??'Falha nos provedores FREE.')).
            ' · fallback tentado: '.implode(' → ',$attempted).'.';
    }
    return $last;
}

function adm_radar_image_quality_gate(string $bytes,string $kind='cover'): array
{
    $minBytes=$kind==='cover'?25000:18000;
    if(strlen($bytes)<$minBytes) return ['ok'=>false,'message'=>'Arquivo visual abaixo do tamanho mínimo de qualidade.'];
    if(!function_exists('getimagesizefromstring')) return ['ok'=>true,'width'=>0,'height'=>0,'message'=>'Validação de dimensão indisponível no PHP; bytes validados.'];
    $info=@getimagesizefromstring($bytes);
    if(!is_array($info)) return ['ok'=>false,'message'=>'Arquivo retornado não é uma imagem válida.'];
    $w=(int)($info[0]??0);$h=(int)($info[1]??0);
    if($w<512||$h<512) return ['ok'=>false,'message'=>'Imagem abaixo de 512 px no menor eixo.','width'=>$w,'height'=>$h];
    $ratio=$h>0?$w/$h:0;
    if($kind==='cover' && ($ratio<1.35||$ratio>2.1)) return ['ok'=>false,'message'=>'Proporção da capa fora do intervalo premium esperado.','width'=>$w,'height'=>$h];
    if($kind==='internal' && ($ratio<1.2||$ratio>1.8)) return ['ok'=>false,'message'=>'Proporção da imagem interna fora do intervalo esperado.','width'=>$w,'height'=>$h];
    return ['ok'=>true,'width'=>$w,'height'=>$h,'message'=>'Quality Gate aprovado.'];
}

function adm_radar_image_to_jpeg(string $bytes): string
{
    if(strlen($bytes)<1000) return $bytes;
    if(!function_exists('imagecreatefromstring')||!function_exists('imagejpeg')) return $bytes;
    $im=@imagecreatefromstring($bytes);
    if(!$im) return $bytes;
    ob_start();
    $ok=@imagejpeg($im,null,90);
    $jpeg=(string)ob_get_clean();
    imagedestroy($im);
    return $ok&&strlen($jpeg)>1000?$jpeg:$bytes;
}

function adm_radar_image_dir(string $slug): string
{
    $slug=preg_replace('/[^a-z0-9-]/i','-',trim($slug))?:'radar';
    return COTATIVA_ROOT.'/assets/img/radar-ai/'.$slug;
}

function adm_radar_image_public(string $slug,string $file): string
{
    return 'assets/img/radar-ai/'.trim($slug,'/').'/'.ltrim($file,'/');
}

function adm_radar_image_save(string $slug,string $file,string $bytes): string
{
    $dir=adm_radar_image_dir($slug);
    if(!is_dir($dir)&&!@mkdir($dir,0755,true)&&!is_dir($dir)) throw new RuntimeException('Não foi possível criar pasta de imagens do Radar.');
    if(!is_writable($dir)) throw new RuntimeException('Pasta de imagens do Radar sem permissão de escrita.');
    $path=$dir.'/'.$file;
    if(@file_put_contents($path,$bytes,LOCK_EX)===false) throw new RuntimeException('Falha ao gravar imagem do Radar.');
    return adm_radar_image_public($slug,$file);
}

function adm_radar_image_social_crop(string $slug,string $coverPath): string
{
    $abs=COTATIVA_ROOT.'/'.ltrim($coverPath,'/');
    if(!is_file($abs)||!function_exists('imagecreatefromjpeg')||!function_exists('imagejpeg')) return $coverPath;
    $src=@imagecreatefromjpeg($abs);
    if(!$src) return $coverPath;
    $sw=imagesx($src);$sh=imagesy($src);
    if($sw<10||$sh<10){imagedestroy($src);return $coverPath;}

    $tw=1080;$th=1350;$targetRatio=$tw/$th;$srcRatio=$sw/$sh;
    if($srcRatio>$targetRatio){
        $cropH=$sh;$cropW=(int)round($sh*$targetRatio);$sx=(int)(($sw-$cropW)/2);$sy=0;
    }else{
        $cropW=$sw;$cropH=(int)round($sw/$targetRatio);$sx=0;$sy=(int)(($sh-$cropH)/2);
    }
    $dst=imagecreatetruecolor($tw,$th);
    if(!$dst){imagedestroy($src);return $coverPath;}
    imagecopyresampled($dst,$src,0,0,$sx,$sy,$tw,$th,$cropW,$cropH);
    $out=adm_radar_image_dir($slug).'/social.jpg';
    $ok=@imagejpeg($dst,$out,88);
    imagedestroy($dst);imagedestroy($src);
    return $ok?adm_radar_image_public($slug,'social.jpg'):$coverPath;
}

function adm_radar_image_semantic_version(): string
{
    return 'radar-semantic-v3-editorial';
}

function adm_radar_image_semantic_contract(array $article): array
{
    $title=trim((string)($article['title']??''));
    $category=trim((string)($article['category']??'Radar Cotativa'));
    $description=trim((string)($article['description']??''));
    $social=trim((string)($article['social_angle']??''));
    $text=mb_strtolower($title.' '.$category.' '.$description.' '.$social,'UTF-8');

    $scene='a concrete Brazilian business decision connected directly to the article topic';
    $anchors=[
        'one recognizable business action',
        'one clear digital channel or customer touchpoint',
        'one visible business consequence, path or decision'
    ];

    if(preg_match('/google ads|an[uú]ncio|campanha|clique|lead|aquisi[cç][aã]o|tr[aá]fego pago/u',$text)){
        $scene='a marketing professional evaluating paid-media lead quality and separating wasted clicks from valuable commercial opportunities';
        $anchors=[
            'laptop or desktop with an unreadable but recognizable paid-campaign dashboard',
            'clear funnel or filter separating clicks, inquiries and qualified opportunities',
            'professional comparing lead quality or campaign segments',
            'target, filter or conversion markers tied to the campaign flow',
        ];
        if(preg_match('/desqualific|curioso|comprador|qualific/u',$text)){
            array_unshift($anchors,'visually obvious split between low-quality inquiries and qualified buyer opportunities');
        }
    }elseif(preg_match('/google maps|perfil da empresa|avalia[cç][aã]o|reputa[cç][aã]o|negativa|local/u',$text)){
        $scene='a local business managing how customers discover, evaluate and contact it through search and maps';
        $anchors=[
            'smartphone or laptop with map/search discovery cues and no readable text',
            'physical storefront, office or service business connected to a location pin',
            'review or reputation signals without text',
            'business owner monitoring local customer discovery',
        ];
    }elseif(preg_match('/seo|org[aâ]nic|busca|indexa|autoridade|conte[uú]do/u',$text)){
        $scene='a professional improving organic search visibility through structured pages, indexing and discovery';
        $anchors=[
            'recognizable search-result or webpage structure with no readable text',
            'magnifying-glass, search or indexing cue connected to a real webpage',
            'organic performance path or discovery progression',
            'connected pages or content relationships rather than floating random objects',
        ];
    }elseif(preg_match('/site|landing|convers[aã]o|formul[aá]rio|whatsapp|contato/u',$text)){
        $scene='a customer journey moving through a website toward a clear commercial contact or conversion';
        $anchors=[
            'responsive website on laptop and/or smartphone with no readable text',
            'clear contact, form, message or CTA interaction represented visually',
            'customer path from page visit to commercial contact',
            'business professional reviewing usability or conversion flow',
        ];
    }elseif(preg_match('/presen[cç]a digital|marca|branding|canais|desorganiza|estrutura na internet/u',$text)){
        $scene='a business organizing website, search and social channels into one coherent digital presence';
        $anchors=[
            'website on a real device as the central digital property',
            'smartphone representing social or customer communication',
            'search or map discovery touchpoint connected to the same business',
            'clear organization of channels into one system instead of scattered objects',
        ];
    }elseif(preg_match('/instagram|facebook|rede social|social media|conte[uú]do social/u',$text)){
        $scene='a business planning and publishing purposeful social content tied to customer acquisition';
        $anchors=[
            'smartphone with recognizable social-feed composition and no readable text',
            'creative asset or campaign card being reviewed',
            'business professional scheduling or evaluating social content',
            'clear path from content to customer interaction',
        ];
    }elseif(preg_match('/crescimento|venda|oportunidade|prospec[cç][aã]o|b2b/u',$text)){
        $scene='a commercial team turning digital demand into qualified business opportunities';
        $anchors=[
            'visible opportunity pipeline with distinct stages',
            'professional reviewing qualified opportunities on a real device',
            'customer or account cards without readable text',
            'clear distinction between activity volume and valuable commercial outcomes',
        ];
    }

    return [
        'version'=>adm_radar_image_semantic_version(),
        'title'=>$title,
        'category'=>$category,
        'scene'=>$scene,
        'anchors'=>array_values(array_unique($anchors)),
        'style_required'=>[
            'premium business editorial illustration',
            'one coherent scene instead of a collage',
            'flat-to-soft-depth 2D/2.5D illustration with restrained perspective',
            'human-centered or task-centered composition with recognizable business context',
            'clean Cotativa navy, white and restrained emerald palette with limited blue/violet accents',
            'modern magazine/editorial feel rather than a 3D technology render',
        ],
        'forbidden'=>[
            'isometric diorama or miniature 3D office scene',
            'abstract collage of unrelated floating objects',
            'random devices with no relationship to the article subject',
            'generic blue/cyan technology wallpaper',
            'decorative 3D render that does not communicate the business problem',
            'large empty scene filled with floating geometric shapes',
            'visible words, letters, pseudo-text, gibberish, fake UI labels or invented logos',
            'visual metaphor so vague that the topic cannot be inferred without the title',
        ],
    ];
}

function adm_radar_image_semantic_gate_daily_count(): int
{
    try{
        return (int)adm_db()->query("SELECT COUNT(*) FROM audit_logs
            WHERE action='radar_image_semantic_gate' AND created_at>=CURDATE()")->fetchColumn();
    }catch(Throwable){return 0;}
}

function adm_radar_image_semantic_gate_schema(): array
{
    return [
        'type'=>'object',
        'properties'=>[
            'relevant'=>['type'=>'boolean'],
            'score'=>['type'=>'integer'],
            'abstract_generic'=>['type'=>'boolean'],
            'style_match'=>['type'=>'boolean'],
            'isometric_diorama'=>['type'=>'boolean'],
            'text_artifacts'=>['type'=>'boolean'],
            'visible_subjects'=>['type'=>'array','items'=>['type'=>'string']],
            'matched_anchors'=>['type'=>'array','items'=>['type'=>'string']],
            'reason'=>['type'=>'string'],
            'corrective_prompt'=>['type'=>'string'],
        ],
        'required'=>[
            'relevant','score','abstract_generic','style_match','isometric_diorama',
            'text_artifacts','visible_subjects','matched_anchors','reason','corrective_prompt'
        ],
    ];
}

function adm_radar_image_semantic_gate_model(string $bytes,array $article,array $contract,string $model,string $key): array
{
    if(!function_exists('curl_init')) return ['ok'=>false,'code'=>0,'message'=>'cURL indisponível para Semantic Image Gate.','model'=>$model];

    $mime='image/jpeg';
    if(function_exists('getimagesizefromstring')){
        $info=@getimagesizefromstring($bytes);
        $detected=is_array($info)?trim((string)($info['mime']??'')):'';
        if(in_array($detected,['image/jpeg','image/png','image/webp'],true)) $mime=$detected;
    }

    $title=trim((string)($article['title']??''));
    $category=trim((string)($article['category']??''));
    $description=trim((string)($article['description']??''));
    $anchors=implode("\n- ",array_map('strval',(array)($contract['anchors']??[])));
    $styles=implode("\n- ",array_map('strval',(array)($contract['style_required']??[])));
    $forbidden=implode("\n- ",array_map('strval',(array)($contract['forbidden']??[])));

    $prompt="Você é o Semantic + Visual Quality Gate do Radar Cotativa.\n".
        "Avalie se a imagem representa diretamente o artigo E se respeita o padrão editorial visual aprovado.\n\n".
        "Artigo: {$title}\nCategoria: {$category}\nResumo: ".mb_substr($description,0,500)."\n".
        "Cena obrigatória: ".(string)($contract['scene']??'')."\n".
        "Âncoras esperadas:\n- {$anchors}\n\n".
        "Estilo obrigatório:\n- {$styles}\n\n".
        "Reprovar automaticamente quando ocorrer qualquer item abaixo:\n- {$forbidden}\n\n".
        "text_artifacts deve ser true se houver qualquer palavra, letra, pseudo-texto, gibberish, rótulo falso ou logotipo inventado visível, mesmo pequeno. ".
        "isometric_diorama deve ser true quando a composição parecer maquete 3D/isométrica, cenário miniatura ou conjunto de objetos flutuantes em perspectiva. ".
        "style_match só pode ser true se parecer uma ilustração editorial de negócios clara e coerente, não um wallpaper tecnológico. ".
        "Aprovar exige: relevant=true, style_match=true, abstract_generic=false, isometric_diorama=false, text_artifacts=false e pelo menos 2 âncoras reconhecíveis. ".
        "score 0–100; score deve considerar relevância + aderência visual. A aprovação exige score >= 82. ".
        "corrective_prompt deve ser uma instrução curta em inglês para corrigir a próxima geração.";

    $payload=[
        'model'=>$model,
        'input'=>[
            ['type'=>'text','text'=>$prompt],
            ['type'=>'image','data'=>base64_encode($bytes),'mime_type'=>$mime],
        ],
        'store'=>false,
        'response_format'=>[
            'type'=>'text',
            'mime_type'=>'application/json',
            'schema'=>adm_radar_image_semantic_gate_schema(),
        ],
    ];
    $encoded=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($encoded===false) return ['ok'=>false,'code'=>0,'message'=>'Falha ao serializar Semantic Image Gate.','model'=>$model];

    $started=microtime(true);
    $ch=curl_init('https://generativelanguage.googleapis.com/v1beta/interactions');
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_POST=>true,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-goog-api-key: '.$key],
        CURLOPT_POSTFIELDS=>$encoded,
        CURLOPT_CONNECTTIMEOUT=>12,
        CURLOPT_TIMEOUT=>55,
    ]);
    $body=curl_exec($ch);$err=(string)curl_error($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    $latency=(int)round((microtime(true)-$started)*1000);

    if($body===false) return ['ok'=>false,'code'=>0,'message'=>'Falha de rede no Semantic Image Gate: '.$err,'model'=>$model,'latency_ms'=>$latency];
    $json=json_decode((string)$body,true);
    if(!is_array($json)) $json=[];

    if($code<200||$code>=300){
        return [
            'ok'=>false,'code'=>$code,'model'=>$model,'latency_ms'=>$latency,
            'message'=>'Gemini Semantic Gate: '.(string)($json['error']['message']??('HTTP '.$code)),
        ];
    }

    $text=function_exists('adm_gemini_extract_text')?adm_gemini_extract_text($json):trim((string)($json['output_text']??''));
    $data=json_decode($text,true);
    if(!is_array($data)){
        return ['ok'=>false,'code'=>$code,'model'=>$model,'latency_ms'=>$latency,'message'=>'Semantic Image Gate retornou JSON inválido.'];
    }

    $score=max(0,min(100,(int)($data['score']??0)));
    $relevant=!empty($data['relevant']);
    $abstract=!empty($data['abstract_generic']);
    $styleMatch=!empty($data['style_match']);
    $isometric=!empty($data['isometric_diorama']);
    $textArtifacts=!empty($data['text_artifacts']);
    $matched=array_values(array_filter(array_map('strval',(array)($data['matched_anchors']??[]))));
    $passed=$relevant && $styleMatch && !$abstract && !$isometric && !$textArtifacts && count($matched)>=2 && $score>=82;

    return [
        'ok'=>true,'passed'=>$passed,'score'=>$score,'relevant'=>$relevant,
        'abstract_generic'=>$abstract,'style_match'=>$styleMatch,
        'isometric_diorama'=>$isometric,'text_artifacts'=>$textArtifacts,
        'visible_subjects'=>array_values(array_filter(array_map('strval',(array)($data['visible_subjects']??[])))),
        'matched_anchors'=>$matched,
        'reason'=>trim((string)($data['reason']??'')),
        'corrective_prompt'=>trim((string)($data['corrective_prompt']??'')),
        'model'=>$model,'code'=>$code,'latency_ms'=>$latency,
        'interaction_id'=>(string)($json['id']??''),
    ];
}

function adm_radar_image_semantic_gate(string $bytes,array $article,string $slug): array
{
    $cap=max(1,min(50,(int)adm_setting('radar_image_semantic_gate_daily_cap',18)));
    $used=adm_radar_image_semantic_gate_daily_count();
    if($used>=$cap){
        return [
            'ok'=>false,'deferred'=>true,'quota'=>true,'code'=>429,'score'=>0,
            'message'=>'Trava zero-custo do Semantic Image Gate atingida hoje ('.$used.'/'.$cap.').',
        ];
    }

    if(!function_exists('adm_ai_router_candidates')||!function_exists('adm_gemini_model')){
        require_once __DIR__.'/gemini.php';
    }
    $int=adm_integration('gemini');
    $key=trim((string)($int['secret']??''));
    if($key===''){
        return ['ok'=>false,'deferred'=>true,'quota'=>true,'code'=>429,'score'=>0,'message'=>'Semantic Image Gate aguardando Gemini FREE conectado.'];
    }

    $contract=adm_radar_image_semantic_contract($article);
    $candidates=function_exists('adm_ai_router_candidates')
        ?adm_ai_router_candidates('image_semantic_gate',null,$int)
        :[adm_gemini_model($int)];
    $candidates=array_slice(array_values(array_unique(array_filter(array_map('strval',$candidates)))),0,2);
    if(!$candidates){
        return ['ok'=>false,'deferred'=>true,'quota'=>false,'code'=>503,'score'=>0,'message'=>'Semantic Image Gate aguardando cooldown do AI Router FREE.'];
    }

    $last=null;
    foreach($candidates as $index=>$model){
        $r=adm_radar_image_semantic_gate_model($bytes,$article,$contract,$model,$key);
        if(!empty($r['ok'])){
            if(function_exists('adm_ai_router_record')){
                adm_ai_router_record($model,'image_semantic_gate','success',(int)($r['code']??200),'',$index>0,0,(int)($r['latency_ms']??0),(string)($r['interaction_id']??''));
            }
            adm_audit('radar_image_semantic_gate','article',$slug,[
                'passed'=>(bool)($r['passed']??false),
                'score'=>(int)($r['score']??0),
                'abstract_generic'=>(bool)($r['abstract_generic']??false),
                'style_match'=>(bool)($r['style_match']??false),
                'isometric_diorama'=>(bool)($r['isometric_diorama']??false),
                'text_artifacts'=>(bool)($r['text_artifacts']??false),
                'matched_anchors'=>(array)($r['matched_anchors']??[]),
                'reason'=>(string)($r['reason']??''),
                'model'=>$model,
                'semantic_version'=>adm_radar_image_semantic_version(),
            ]);
            $r['contract']=$contract;
            return $r;
        }

        $last=$r;
        $status=function_exists('adm_ai_router_classify_failure')?adm_ai_router_classify_failure($r):'error';
        if(function_exists('adm_ai_router_record')){
            adm_ai_router_record($model,'image_semantic_gate',$status,(int)($r['code']??0),(string)($r['message']??''),$index>0,0,(int)($r['latency_ms']??0),'');
        }
        $fallback=function_exists('adm_ai_router_should_fallback')?adm_ai_router_should_fallback($r):false;
        if(!$fallback) break;
    }

    $msg=(string)($last['message']??'Semantic Image Gate indisponível.');
    $code=(int)($last['code']??0);
    $quota=$code===429||preg_match('/quota|cota|rate limit|resource[_ ]?exhausted/iu',$msg)===1;
    return [
        'ok'=>false,'deferred'=>true,'quota'=>$quota,'code'=>$code,'score'=>0,
        'message'=>$quota?'Semantic Image Gate em quota/cooldown FREE: '.$msg:'Semantic Image Gate temporariamente indisponível: '.$msg,
    ];
}

function adm_radar_image_semantic_repair_daily_count(): int
{
    try{
        return (int)adm_db()->query("SELECT COUNT(*) FROM audit_logs
            WHERE action='radar_image_semantic_repair_queued' AND created_at>=CURDATE()")->fetchColumn();
    }catch(Throwable){return 0;}
}

function adm_radar_image_semantic_repair_existing_job(): int
{
    try{
        return (int)adm_db()->query("SELECT id FROM jobs
            WHERE type='radar_image_generate'
              AND status IN ('pending','processing','retry')
              AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.semantic_repair'))='true'
            ORDER BY id DESC LIMIT 1")->fetchColumn();
    }catch(Throwable){return 0;}
}

function adm_radar_image_semantic_repair_schedule_due(): array
{
    if(!(bool)adm_setting('radar_image_semantic_repair_enabled',true)) return ['queued'=>0,'status'=>'disabled'];
    $cap=max(1,min(8,(int)adm_setting('radar_image_semantic_repair_daily_cap',3)));
    $today=adm_radar_image_semantic_repair_daily_count();
    if($today>=$cap) return ['queued'=>0,'status'=>'daily_cap','today'=>$today,'cap'=>$cap];
    if(adm_radar_image_semantic_repair_existing_job()>0) return ['queued'=>0,'status'=>'busy'];

    $gateCap=max(1,min(50,(int)adm_setting('radar_image_semantic_gate_daily_cap',18)));
    $gateUsed=adm_radar_image_semantic_gate_daily_count();
    if($gateUsed>=$gateCap) return ['queued'=>0,'status'=>'gate_daily_cap','used'=>$gateUsed,'cap'=>$gateCap];

    if(!function_exists('adm_ai_router_candidates')||!function_exists('adm_gemini_model')){
        require_once __DIR__.'/gemini.php';
    }
    $gemini=adm_integration('gemini');
    if(trim((string)($gemini['secret']??''))==='') return ['queued'=>0,'status'=>'gate_unavailable'];
    $gateCandidates=function_exists('adm_ai_router_candidates')
        ?adm_ai_router_candidates('image_semantic_gate',null,$gemini)
        :[adm_gemini_model($gemini)];
    if(!$gateCandidates) return ['queued'=>0,'status'=>'gate_cooldown'];

    try{
        $st=adm_db()->prepare("SELECT a.slug
            FROM articles a
            INNER JOIN radar_content_meta m ON m.article_slug=a.slug
            WHERE COALESCE(m.hero_image,'')<>''
              AND COALESCE(m.card_visual_status,'')='ready'
              AND COALESCE(m.image_provider,'') NOT IN ('','cotativa_branded_svg')
              AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(a.payload_json,'$.image_semantic_version')),'')<>?
              AND NOT EXISTS (
                SELECT 1 FROM jobs j
                WHERE j.type='radar_image_generate'
                  AND j.status IN ('pending','processing','retry')
                  AND JSON_UNQUOTE(JSON_EXTRACT(j.payload_json,'$.slug'))=a.slug
              )
            ORDER BY a.id DESC LIMIT 1");
        $st->execute([adm_radar_image_semantic_version()]);
        $slug=trim((string)($st->fetchColumn()?:''));
        if($slug==='') return ['queued'=>0,'status'=>'nothing_to_repair'];

        $payload=json_encode([
            'slug'=>$slug,'force'=>true,'cover_only_repair'=>true,'semantic_repair'=>true,'cost_mode'=>'free_only',
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,progress_percent,progress_stage,progress_message,progress_updated_at,created_at,updated_at)
            VALUES('radar_image_generate',?,'pending',54,0,3,NOW(),5,'Semantic Image Repair','Revalidando capa recente · ZERO-COST LOCK.',NOW(),NOW(),NOW())")
            ->execute([$payload]);
        $jobId=(int)adm_db()->lastInsertId();
        adm_audit('radar_image_semantic_repair_queued','article',$slug,[
            'job_id'=>$jobId,'semantic_version'=>adm_radar_image_semantic_version(),'daily_count'=>$today+1,'daily_cap'=>$cap,
        ]);
        return ['queued'=>1,'status'=>'queued','job_id'=>$jobId,'slug'=>$slug,'today'=>$today+1,'cap'=>$cap];
    }catch(Throwable $e){
        return ['queued'=>0,'status'=>'error','error'=>$e->getMessage()];
    }
}

function adm_radar_image_visual_dna(string $category): string
{
    $c=mb_strtolower($category);
    $scene='a clear business editorial scene with one central action and a small number of meaningful visual elements';

    if(str_contains($c,'google')||str_contains($c,'map')){
        $scene='a clear editorial scene about search discovery or local visibility, using recognizable search/map cues tied to one real business context';
    }elseif(str_contains($c,'seo')||str_contains($c,'autoridade')){
        $scene='a clear editorial scene about organic discovery, indexing and connected web pages, with one focal action rather than a technology collage';
    }elseif(str_contains($c,'anún')||str_contains($c,'aquis')){
        $scene='a clear editorial scene about campaign decisions, lead quality, funnel filtering and conversion, centered on one professional action';
    }elseif(str_contains($c,'site')||str_contains($c,'convert')){
        $scene='a clear editorial scene about a website customer journey and conversion, with recognizable devices and one central interaction';
    }elseif(str_contains($c,'presen')){
        $scene='a clear editorial scene organizing website, search and social touchpoints around one coherent business presence';
    }elseif(str_contains($c,'venda')||str_contains($c,'cres')){
        $scene='a clear editorial scene about qualified opportunities and commercial growth, focused on a real decision or pipeline';
    }

    return $scene.'. Radar Cotativa cover style: premium contemporary business editorial illustration, flat-to-soft-depth 2D/2.5D, clean magazine composition, restrained perspective, realistic proportions, crisp shapes, subtle paper/vector texture, sophisticated navy and off-white base with restrained emerald accent and limited blue/violet highlights. One coherent scene, one focal point, 1 to 4 meaningful elements maximum. Fill the frame with the subject while preserving clean breathing room. No isometric diorama, no miniature 3D office, no floating-object collage, no glossy 3D technology render, no cyan wash, no generic tech wallpaper, no text of any kind.';
}

/**
 * Keep the visual correction from one rejected render across worker retries.
 * A failed quality gate must never be bypassed merely to empty the queue.
 */
function adm_radar_image_recovery_prompt(array $gate): string
{
    $rule='RECOMPOSE FROM SCRATCH as a clean eye-level 2D business magazine illustration. '
        .'Use a straight-on view, flat layered vector-like shapes, one grounded business setting '
        .'and one concrete action tied directly to the article. '
        .'Keep people or real devices at natural scale, with at least two recognizable topic anchors. '
        .'Avoid angled miniature scenes, stacked platforms, exploded views, floating gadgets, '
        .'glossy materials, 3D volumes and dramatic isometric perspective.';
    $specific=trim((string)($gate['corrective_prompt']??''));
    return mb_substr($rule.($specific!==''?' SPECIFIC CORRECTION: '.$specific:''),0,950);
}

function adm_radar_image_cover_prompt(array $article,string $correctivePrompt=''): string
{
    $base=trim((string)($article['image_prompt']??''));
    $title=trim((string)($article['title']??''));
    $category=trim((string)($article['category']??'Radar Cotativa'));
    $contract=adm_radar_image_semantic_contract($article);
    $anchors=implode('; ',array_map('strval',(array)($contract['anchors']??[])));
    $forbidden=implode('; ',array_map('strval',(array)($contract['forbidden']??[])));

    return "Create a premium editorial hero ILLUSTRATION for Radar Cotativa, a Brazilian business publication. ".
        "This is a magazine-style business illustration, NOT a 3D render and NOT an isometric diorama. ".
        "ARTICLE: {$title}. CATEGORY: {$category}. ".
        "MANDATORY STORY: ".(string)$contract['scene'].". ".
        "SHOW AT LEAST TWO recognizable anchors: {$anchors}. ".
        "The topic must be understandable visually before reading the article title. ".
        adm_radar_image_visual_dna($category).' '.
        ($base!==''?"Use this article brief only when it reinforces the concrete scene: {$base}. ":'').
        ($correctivePrompt!==''?"CORRECT A PREVIOUS REJECTED IMAGE: {$correctivePrompt}. ":'').
        "Composition rules: one coherent editorial scene; one central business action; maximum four meaningful visual elements; real-world proportions; devices only when relevant; screens use simple abstract blocks/icons and NEVER text. ". 
        "Render with an eye-level or front-facing 2D editorial viewpoint, flat layered shapes and a visible ground plane. Show one specific business action at human scale instead of arranging devices as a miniature model. ".
        "Do not create floating collections of laptops, phones, charts or geometric decorations. Do not create a blue technology wallpaper. ".
        "ABSOLUTELY NO typography, letters, pseudo-letters, fake words, gibberish, labels, UI text, logos or brand marks anywhere in the image. ".
        "Forbidden: {$forbidden}. ".
        "Also exclude pixel art, terminal/hacker aesthetic, cyberpunk, retro computer styling, generic corporate poster and stock-photo appearance.";
}

function adm_radar_image_internal_prompt(array $article,string $prompt,int $index): string
{
    $title=trim((string)($article['title']??''));
    return "Create a premium realistic editorial photograph for a Brazilian business article titled '{$title}'. ".
        trim($prompt)." ".
        "Photographic direction: authentic contemporary office or business environment, real-looking notebook/monitor/workspace/activity, natural professional light, credible materials, subtle depth of field, candid documentary/editorial composition, refined but believable. ".
        "People only when relevant and never posed like stock photography. Screens may show abstract interfaces but no readable fake text. No invented logos. ".
        "Strict exclusions: illustration, 3D render, sci-fi interface, neon cyberpunk, exaggerated gestures, generic smiling stock team, artificial plastic skin, text artifacts. ".
        "The result must feel like a real premium corporate editorial photograph. Scene ".($index+1).".";
}

function adm_radar_image_crop_bytes(string $bytes,int $targetW,int $targetH,int $quality=90): string
{
    if(!function_exists('imagecreatefromstring')||!function_exists('imagecreatetruecolor')||!function_exists('imagejpeg')) return adm_radar_image_to_jpeg($bytes);
    $src=@imagecreatefromstring($bytes);
    if(!$src) return adm_radar_image_to_jpeg($bytes);
    $sw=imagesx($src);$sh=imagesy($src);
    if($sw<2||$sh<2){imagedestroy($src);return adm_radar_image_to_jpeg($bytes);}
    $targetRatio=$targetW/$targetH;$srcRatio=$sw/$sh;
    if($srcRatio>$targetRatio){$cropH=$sh;$cropW=(int)round($sh*$targetRatio);$sx=(int)(($sw-$cropW)/2);$sy=0;}
    else{$cropW=$sw;$cropH=(int)round($sw/$targetRatio);$sx=0;$sy=(int)(($sh-$cropH)/2);}
    $dst=imagecreatetruecolor($targetW,$targetH);
    if(!$dst){imagedestroy($src);return adm_radar_image_to_jpeg($bytes);}
    imagecopyresampled($dst,$src,0,0,$sx,$sy,$targetW,$targetH,$cropW,$cropH);
    ob_start();$ok=@imagejpeg($dst,null,$quality);$out=(string)ob_get_clean();
    imagedestroy($dst);imagedestroy($src);
    return $ok&&strlen($out)>1000?$out:adm_radar_image_to_jpeg($bytes);
}

function adm_radar_image_internal_prompts_for_article(array $article,int $limit=2): array
{
    $limit=max(1,min(4,$limit));
    $stored=array_values(array_filter(array_map(
        static fn($v): string=>trim((string)$v),
        (array)($article['internal_image_prompts']??[])
    )));
    if($stored) return array_slice($stored,0,$limit);

    $title=trim((string)($article['title']??'Radar Cotativa'));
    $category=trim((string)($article['category']??'negócios digitais'));
    $blocks=array_values(array_filter((array)($article['content']??[]),static function($b): bool {
        return is_array($b) && trim((string)($b['h2']??''))!=='';
    }));

    $prompts=[];$seen=[];
    if($blocks){
        $count=count($blocks);
        $indexes=[0,min(3,$count-1),$count-1,min(1,$count-1)];
        foreach($indexes as $idx){
            if(isset($seen[$idx])||!isset($blocks[$idx])) continue;
            $seen[$idx]=true;
            $block=$blocks[$idx];
            $h2=trim((string)($block['h2']??''));
            $p=trim((string)($block['p']??''));
            $context=$p!==''?mb_substr($p,0,260):$h2;
            $prompts[]="Realistic Brazilian business editorial scene for the article '{$title}', category '{$category}'. Section focus: '{$h2}'. Context: {$context}. Show a credible professional decision-making moment connected to the subject, with contemporary workspace, notebook or smartphone only when relevant, natural professional light, authentic materials and documentary composition. No readable fake text, no invented logos, no stock-photo posing.";
            if(count($prompts)>=$limit) break;
        }
    }

    $fallbacks=[
        "Realistic Brazilian business editorial photograph connected to '{$title}', category '{$category}': a professional reviewing a digital customer journey and practical business decisions in a credible contemporary workspace, natural professional light, candid documentary composition, no readable fake text and no invented logos.",
        "Realistic Brazilian business editorial photograph connected to '{$title}', category '{$category}': a close, believable work scene focused on analysis, website performance or customer contact flow as appropriate to the topic, real devices and materials, subtle depth of field, no posed stock-team look and no readable fake text.",
    ];
    foreach($fallbacks as $prompt){
        if(count($prompts)>=$limit) break;
        $prompts[]=$prompt;
    }
    return array_slice($prompts,0,$limit);
}

function adm_radar_image_article(string $slug,bool $force=false,bool $coverOnlyRepair=false): array
{
    if(!adm_radar_image_enabled()) return ['status'=>'disabled','slug'=>$slug];

    $st=adm_db()->prepare("SELECT payload_json FROM articles WHERE slug=? LIMIT 1");
    $st->execute([$slug]);$row=$st->fetch();
    if(!$row) throw new RuntimeException('Artigo Radar não encontrado.');
    $article=json_decode((string)$row['payload_json'],true);
    if(!is_array($article)) throw new RuntimeException('Payload do artigo inválido.');

    $pdo=adm_db();
    $persist=function(array $payload,string $contentHashStatus='generating')use($pdo,$slug): void{
        $json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if($json===false) return;
        $pdo->prepare("UPDATE articles SET payload_json=?,content_hash=?,updated_at=NOW() WHERE slug=?")
            ->execute([$json,hash('sha256',$json),$slug]);
        $pdo->prepare("UPDATE radar_content_meta SET content_visual_status=?,updated_at=NOW() WHERE article_slug=?")
            ->execute([$contentHashStatus,$slug]);
    };

    $limit=max(1,min(4,(int)adm_setting('radar_internal_images_per_article',2)));
    $storedPrompts=array_values(array_filter(array_map(static fn($v): string=>trim((string)$v),(array)($article['internal_image_prompts']??[]))));
    $prompts=adm_radar_image_internal_prompts_for_article($article,$limit);
    if(!$storedPrompts && $prompts) $article['internal_image_prompts']=$prompts;
    $existingInternal=array_values(array_filter((array)($article['internal_images']??[])));
    $existingCover=trim((string)($article['ai_cover_image']??''));
    $coverReady=!$force && $existingCover!=='' && is_file(COTATIVA_ROOT.'/'.ltrim($existingCover,'/'));
    $needInternal=max(0,count($prompts)-count($existingInternal));

    if($coverReady && $needInternal===0){
        return ['status'=>'ready','slug'=>$slug,'cover'=>$existingCover,'internal_count'=>count($existingInternal),'reused'=>true];
    }

    $pdo->prepare("UPDATE radar_content_meta SET card_visual_status=?,content_visual_status='generating',updated_at=NOW() WHERE article_slug=?")
        ->execute([$coverReady?'ready':'generating',$slug]);

    $cover=$existingCover;
    $social=trim((string)($article['social_image']??''));
    $coverProvider=(string)($article['image_provider']??'');
    $coverModel=(string)($article['image_model']??'');
    $semanticGate=[];
    $semanticDeferred=false;

    if(!$coverReady){
        $candidateVersion=trim((string)($article['image_semantic_candidate_version']??''));
        $candidateRel=$candidateVersion===adm_radar_image_semantic_version()
            ?trim((string)($article['image_semantic_candidate']??'')):'';
        $candidateAbs=$candidateRel!==''?COTATIVA_ROOT.'/'.ltrim($candidateRel,'/'):'';
        $candidateBytes=$candidateAbs!==''&&is_file($candidateAbs)?(string)@file_get_contents($candidateAbs):'';
        // The preceding job may already have failed twice on the same visual style.
        // Preserve its safe composition guidance rather than repeating that prompt.
        $corrective=mb_substr(trim((string)($article['image_semantic_recovery_prompt']??'')),0,950);
        $approved=false;

        for($attempt=1;$attempt<=2&&!$approved;$attempt++){
            if(strlen($candidateBytes)>1000){
                $coverBytes=$candidateBytes;
                $coverProvider=(string)($article['image_semantic_candidate_provider']??$coverProvider);
                $coverModel=(string)($article['image_semantic_candidate_model']??$coverModel);
                $candidateBytes='';
            }else{
                $coverResult=adm_radar_image_request(adm_radar_image_cover_prompt($article,$corrective),'16:9','1K');
                if(empty($coverResult['ok'])){
                    if(!empty($coverResult['deferred'])){
                        $pdo->prepare("UPDATE radar_content_meta
                            SET card_visual_status='generating',content_visual_status='generating',updated_at=NOW()
                            WHERE article_slug=?")->execute([$slug]);
                    }else{
                        $pdo->prepare("UPDATE radar_content_meta
                            SET card_visual_status='failed',content_visual_status='prompt_ready',updated_at=NOW()
                            WHERE article_slug=?")->execute([$slug]);
                    }
                    throw new RuntimeException((string)($coverResult['message']??'Falha ao gerar capa IA.'));
                }
                $coverBytes=adm_radar_image_crop_bytes((string)$coverResult['bytes'],1280,720,91);
                $coverProvider=(string)($coverResult['provider']??adm_radar_image_provider());
                $coverModel=(string)($coverResult['model']??'');
            }

            $gate=adm_radar_image_quality_gate($coverBytes,'cover');
            if(empty($gate['ok'])){
                if($attempt<2){$corrective='Generate a cleaner coherent scene with correct 16:9 framing and one central subject.';continue;}
                $pdo->prepare("UPDATE radar_content_meta SET card_visual_status='failed',content_visual_status='prompt_ready',updated_at=NOW() WHERE article_slug=?")->execute([$slug]);
                throw new RuntimeException('Quality Gate da capa: '.(string)($gate['message']??'reprovada'));
            }

            $semanticGate=adm_radar_image_semantic_gate($coverBytes,$article,$slug);
            if(empty($semanticGate['ok'])){
                $msg=(string)($semanticGate['message']??'Semantic Image Gate indisponível.');
                if(!empty($semanticGate['deferred'])){
                    // O verificador semântico é um gate de qualidade adicional, não pode
                    // bloquear imagem/social/vídeo quando a cota FREE dele termina.
                    $semanticDeferred=true;
                    $semanticGate=[
                        'ok'=>true,'passed'=>true,'deferred'=>true,
                        'quota'=>(bool)($semanticGate['quota']??false),
                        'score'=>0,'matched_anchors'=>[],
                        'model'=>'deferred_free_gate',
                        'reason'=>'Validação semântica adiada sem bloquear a publicação: '.$msg,
                    ];
                    adm_audit('radar_image_semantic_deferred','article',$slug,[
                        'reason'=>$msg,'quota'=>(bool)($semanticGate['quota']??false),
                        'semantic_version'=>adm_radar_image_semantic_version(),
                    ]);
                }else{
                    $pdo->prepare("UPDATE radar_content_meta SET card_visual_status='failed',content_visual_status='prompt_ready',updated_at=NOW() WHERE article_slug=?")
                        ->execute([$slug]);
                    throw new RuntimeException('Semantic Image Gate: '.$msg);
                }
            }

            if(empty($semanticGate['passed'])){
                $corrective=adm_radar_image_recovery_prompt($semanticGate);
                adm_log('RADAR_IMAGE_SEMANTIC_REJECTED',[
                    'slug'=>$slug,'attempt'=>$attempt,'score'=>(int)($semanticGate['score']??0),
                    'reason'=>(string)($semanticGate['reason']??''),'model'=>(string)($semanticGate['model']??''),
                ]);
                if($candidateAbs!==''&&is_file($candidateAbs)) @unlink($candidateAbs);
                unset($article['image_semantic_candidate'],$article['image_semantic_candidate_provider'],$article['image_semantic_candidate_model'],$article['image_semantic_candidate_version']);
                if($attempt<2) continue;

                // Persist only the corrective instruction, never a rejected image.
                // The next scheduled retry begins with an improved prompt.
                $article['image_semantic_recovery_prompt']=$corrective;
                $article['image_semantic_recovery_last_score']=(int)($semanticGate['score']??0);
                $persist($article,'prompt_ready');
                $pdo->prepare("UPDATE radar_content_meta SET card_visual_status='failed',content_visual_status='prompt_ready',updated_at=NOW() WHERE article_slug=?")->execute([$slug]);
                throw new RuntimeException(
                    'Semantic Quality Gate reprovou a capa após 2 tentativas · score '.
                    (int)($semanticGate['score']??0).' · '.(string)($semanticGate['reason']??'imagem sem relação suficiente com o artigo')
                );
            }

            $approved=true;
            unset($article['image_semantic_recovery_prompt'],$article['image_semantic_recovery_last_score']);
        }

        if(!$approved) throw new RuntimeException('Semantic Quality Gate não aprovou a capa.');

        $cover=adm_radar_image_save($slug,'cover.jpg',$coverBytes);
        $social=adm_radar_image_social_crop($slug,$cover);
        if($semanticDeferred){
            $article['image_semantic_candidate']=$cover;
            $article['image_semantic_candidate_provider']=$coverProvider;
            $article['image_semantic_candidate_model']=$coverModel;
            $article['image_semantic_candidate_version']=adm_radar_image_semantic_version();
        }else{
            if($candidateAbs!==''&&$candidateAbs!==COTATIVA_ROOT.'/'.ltrim($cover,'/')&&is_file($candidateAbs)) @unlink($candidateAbs);
            unset($article['image_semantic_candidate'],$article['image_semantic_candidate_provider'],$article['image_semantic_candidate_model'],$article['image_semantic_candidate_version']);
        }

        $existingInternal=($force&&!$coverOnlyRepair)?[]:$existingInternal;

        $article['image']=$cover;
        $article['hero_image']=$cover;
        $article['ai_cover_image']=$cover;
        $article['social_image']=$social;
        $article['internal_images']=$existingInternal;
        $article['card_visual_status']='ready';
        $article['content_visual_status']='generating';
        $article['image_provider']=$coverProvider;
        $article['image_model']=$coverModel;
        $article['image_cost_mode']='free_only';
        $article['image_semantic_version']=$semanticDeferred?'deferred-free-gate':adm_radar_image_semantic_version();
        $article['image_semantic_status']=$semanticDeferred?'deferred':'validated';
        $article['image_semantic_score']=(int)($semanticGate['score']??0);
        $article['image_semantic_model']=(string)($semanticGate['model']??'');
        $article['image_semantic_reason']=(string)($semanticGate['reason']??'');
        $article['image_semantic_anchors']=(array)($semanticGate['matched_anchors']??[]);
        $article['design_system_version']='radar-ds-2-semantic';
        $persist($article,'generating');
        $pdo->prepare("UPDATE radar_content_meta SET
            hero_image=?,social_image=?,image_provider=?,card_visual_status='ready',
            card_visual_kind='illustration',social_image_status='ready',
            social_image_format='jpg',social_image_generated_at=NOW(),design_system_version='radar-ds-2-semantic',updated_at=NOW()
            WHERE article_slug=?")->execute([$cover,$social,$coverProvider,$slug]);
    }

    $internal=$existingInternal;$failures=[];
    if(!$coverOnlyRepair){
        for($i=count($internal);$i<count($prompts);$i++){
            $r=adm_radar_image_request(adm_radar_image_internal_prompt($article,$prompts[$i],$i),'3:2','1K');
            if(empty($r['ok'])){
                if(!empty($r['deferred'])){
                    $article['internal_images']=$internal;
                    $article['content_visual_status']='generating';
                    $persist($article,'generating');
                    throw new RuntimeException((string)($r['message']??'Fallback do roteador agendado: AI Horde ainda processando imagem interna.'));
                }
                $failures[]=(string)($r['message']??'Falha');
                continue;
            }
            $bytes=adm_radar_image_crop_bytes((string)$r['bytes'],1200,800,90);
            $gate=adm_radar_image_quality_gate($bytes,'internal');
            if(empty($gate['ok'])){$failures[]='Quality Gate: '.(string)($gate['message']??'reprovada');continue;}
            $path=adm_radar_image_save($slug,'internal-'.($i+1).'.jpg',$bytes);
            $internal[]=[
                'src'=>$path,
                'alt'=>trim((string)($article['title']??'Radar Cotativa')).' — imagem editorial '.($i+1),
                'caption'=>'',
                'kind'=>'realistic_editorial',
                'provider'=>(string)($r['provider']??'free-tier'),
                'model'=>(string)($r['model']??''),
            ];

            $article['internal_images']=$internal;
            $article['content_visual_status']='generating';
            $persist($article,'generating');
        }
    }

    $contentReady=$coverOnlyRepair
        ?(count($prompts)===0||count($internal)>=count($prompts))
        :(count($prompts)>0 && count($internal)>=count($prompts));

    $article['image']=$cover;
    $article['hero_image']=$cover;
    $article['ai_cover_image']=$cover;
    $article['social_image']=$social;
    $article['internal_images']=$internal;
    $article['card_visual_status']='ready';
    $article['content_visual_status']=$contentReady?'ready':'partial';
    $article['image_provider']=$coverProvider;
    $article['image_model']=$coverModel;
    $article['image_cost_mode']='free_only';
    $article['design_system_version']='radar-ds-2-semantic';

    $json=json_encode($article,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($json===false) throw new RuntimeException('Falha ao serializar artigo com imagens.');
    $pdo->prepare("UPDATE articles SET payload_json=?,content_hash=?,updated_at=NOW() WHERE slug=?")->execute([$json,hash('sha256',$json),$slug]);

    $pdo->prepare("UPDATE radar_content_meta SET
      hero_image=?,social_image=?,image_status='ready',image_provider=?,
      card_visual_status='ready',card_visual_kind='illustration',
      content_visual_status=?,content_visual_kind='real',
      social_image_status='ready',social_image_format='jpg',social_image_generated_at=NOW(),
      design_system_version='radar-ds-2-semantic',updated_at=NOW()
      WHERE article_slug=?")->execute([$cover,$social,$coverProvider,$contentReady?'ready':'partial',$slug]);

    $postId=function_exists('adm_radar_social_existing_post')?adm_radar_social_existing_post($slug):0;
    if($postId>0 && function_exists('adm_radar_social_repair_draft')){
        adm_radar_social_repair_draft($slug,$postId,adm_radar_social_absolute_url($social));
    }elseif((bool)adm_setting('radar_social_auto_create',true) && function_exists('adm_radar_social_queue')){
        adm_radar_social_queue($slug,false);
    }

    adm_set_setting('sitemap_source_hash','');
    adm_audit('radar_images_generated','article',$slug,[
        'cost_mode'=>'free_only','provider'=>$coverProvider,'model'=>$coverModel,'cover'=>$cover,'social'=>$social,
        'internal_count'=>count($internal),'internal_failures'=>count($failures),'quality_gate'=>'passed',
        'semantic_version'=>(string)($article['image_semantic_version']??''),
        'semantic_score'=>(int)($article['image_semantic_score']??0),
        'cover_only_repair'=>$coverOnlyRepair,
    ]);

    return [
        'status'=>$contentReady?'ready':'partial','slug'=>$slug,'cover'=>$cover,'social'=>$social,
        'internal_count'=>count($internal),'internal_failures'=>count($failures),
        'provider'=>$coverProvider,'model'=>$coverModel,'cost_mode'=>'free_only',
        'semantic_score'=>(int)($article['image_semantic_score']??0),
        'semantic_version'=>(string)($article['image_semantic_version']??''),
        'cover_only_repair'=>$coverOnlyRepair,
    ];
}

function adm_radar_image_existing_job(string $slug): int
{
    try{
        $st=adm_db()->prepare("SELECT id FROM jobs WHERE type='radar_image_generate' AND status IN ('pending','processing','retry') AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.slug'))=? ORDER BY id DESC LIMIT 1");
        $st->execute([$slug]);
        return (int)($st->fetchColumn()?:0);
    }catch(Throwable){return 0;}
}

function adm_radar_image_queue(string $slug,bool $force=false): int
{
    $slug=trim($slug);
    if($slug==='') throw new RuntimeException('Slug Radar ausente.');
    $existing=adm_radar_image_existing_job($slug);
    if($existing>0) return $existing;

    if(!$force){
        $capacity=adm_radar_image_engine_capacity();
        if(empty($capacity['ready_for_new'])){
            adm_log('RADAR_IMAGE_BACKPRESSURE',[
                'slug'=>$slug,
                'horde_inflight'=>(int)($capacity['horde_inflight']??0),
                'horde_slots'=>(int)($capacity['horde_slots']??0),
            ]);
            return 0;
        }
    }
    $payload=json_encode(['slug'=>$slug,'force'=>$force,'cost_mode'=>'free_only'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,progress_percent,progress_stage,progress_message,progress_updated_at,created_at,updated_at)
      VALUES('radar_image_generate',?,'pending',53,0,2,NOW(),5,'Radar Image Engine','Aguardando Worker · ZERO-COST LOCK.',NOW(),NOW(),NOW())")->execute([$payload]);
    return (int)adm_db()->lastInsertId();
}

function adm_radar_image_queue_pending(int $limit=1,bool $force=false): array
{
    $limit=max(1,min(3,$limit));
    if(!$force){
        $capacity=adm_radar_image_engine_capacity();
        if(empty($capacity['ready_for_new'])) return [
            'queued'=>0,'job_ids'=>[],'skipped'=>0,'cost_mode'=>'free_only',
            'status'=>'backpressure','capacity'=>$capacity,
        ];
    }
    $sql="SELECT a.slug
      FROM articles a
      LEFT JOIN radar_content_meta m ON m.article_slug=a.slug
      WHERE (".($force?"1=1":"COALESCE(m.card_visual_status,'prompt_ready')<>'ready' OR COALESCE(m.content_visual_status,'prompt_ready')<>'ready'").")
        AND NOT EXISTS (
          SELECT 1 FROM jobs j
          WHERE j.type='radar_image_generate'
            AND j.status IN ('pending','processing','retry')
            AND JSON_UNQUOTE(JSON_EXTRACT(j.payload_json,'$.slug'))=a.slug
        )
      ORDER BY a.id DESC LIMIT ".$limit;
    $rows=adm_db()->query($sql)->fetchAll(PDO::FETCH_COLUMN)?:[];
    $jobs=[];$skipped=0;
    foreach($rows as $slug){
        $slug=(string)$slug;
        if($slug==='') continue;
        $existing=adm_radar_image_existing_job($slug);
        if($existing>0){$skipped++;continue;}
        $jobs[]=adm_radar_image_queue($slug,$force);
    }
    return ['queued'=>count($jobs),'job_ids'=>$jobs,'skipped'=>$skipped,'cost_mode'=>'free_only'];
}

function adm_radar_image_queue_legacy(int $limit=1): array
{
    $limit=max(1,min(3,$limit));
    $sql="SELECT a.slug
      FROM articles a
      WHERE COALESCE(JSON_UNQUOTE(JSON_EXTRACT(a.payload_json,'$.ai_cover_image')),'') NOT LIKE 'assets/img/radar-ai/%'
         OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(a.payload_json,'$.social_image')),'') LIKE 'assets/img/radar-social/%'
      ORDER BY a.id DESC LIMIT ".$limit;
    $rows=adm_db()->query($sql)->fetchAll(PDO::FETCH_COLUMN)?:[];
    $jobs=[];$skipped=0;
    foreach($rows as $slug){
        $slug=(string)$slug;
        if($slug==='') continue;
        $existing=adm_radar_image_existing_job($slug);
        if($existing>0){$skipped++;continue;}
        $jobs[]=adm_radar_image_queue($slug,true);
    }
    return ['queued'=>count($jobs),'job_ids'=>$jobs,'skipped'=>$skipped,'cost_mode'=>'free_only'];
}

function adm_radar_image_last_generated(): array
{
    $out=[
        'provider'=>'',
        'provider_label'=>'',
        'model'=>'',
        'slug'=>'',
        'created_at'=>'',
        'cost_mode'=>'',
        'cover'=>'',
        'social'=>'',
        'internal_count'=>0,
    ];
    try{
        $st=adm_db()->prepare("SELECT entity_id,meta_json,created_at FROM audit_logs WHERE action='radar_images_generated' ORDER BY id DESC LIMIT 1");
        $st->execute();
        $row=$st->fetch();
        if(!$row) return $out;
        $meta=json_decode((string)($row['meta_json']??'{}'),true);
        if(!is_array($meta))$meta=[];
        $provider=trim((string)($meta['provider']??''));
        $labels=['huggingface'=>'Hugging Face','cloudflare'=>'Cloudflare Workers AI','gemini'=>'Gemini Image'];
        $out=[
            'provider'=>$provider,
            'provider_label'=>$labels[$provider]??($provider!==''?ucwords(str_replace(['_','-'],' ',$provider)):''),
            'model'=>trim((string)($meta['model']??'')),
            'slug'=>trim((string)($row['entity_id']??'')),
            'created_at'=>(string)($row['created_at']??''),
            'cost_mode'=>trim((string)($meta['cost_mode']??'free_only')),
            'cover'=>trim((string)($meta['cover']??'')),
            'social'=>trim((string)($meta['social']??'')),
            'internal_count'=>(int)($meta['internal_count']??0),
        ];
    }catch(Throwable){}
    return $out;
}

function adm_radar_image_stats(): array
{
    $out=['ready'=>0,'partial'=>0,'pending'=>0,'failed'=>0];
    if(!adm_table_exists('radar_content_meta')) return $out;
    try{
        $rows=adm_db()->query("SELECT COALESCE(card_visual_status,'prompt_ready') card_status,COALESCE(content_visual_status,'prompt_ready') content_status,COUNT(*) n FROM radar_content_meta GROUP BY card_status,content_status")->fetchAll()?:[];
        foreach($rows as $r){
            $n=(int)$r['n'];$card=(string)$r['card_status'];$content=(string)$r['content_status'];
            if($card==='failed'||$content==='failed')$out['failed']+=$n;
            elseif($card==='ready'&&$content==='ready')$out['ready']+=$n;
            elseif($card==='ready'&&$content==='partial')$out['partial']+=$n;
            else $out['pending']+=$n;
        }
    }catch(Throwable){}
    return $out;
}
