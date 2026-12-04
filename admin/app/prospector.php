<?php

declare(strict_types=1);

require_once __DIR__ . '/prospector_email_verification.php';
require_once __DIR__ . '/prospector_verifalia.php';
require_once __DIR__ . '/prospector_mail_intelligence.php';
require_once __DIR__ . '/prospector_intelligence.php';
require_once __DIR__ . '/prospector_niche_relevance.php';
require_once __DIR__ . '/prospector_local_intelligence.php';
require_once __DIR__ . '/prospector_overture.php';
require_once __DIR__ . '/prospector_safe_reset.php';
require_once __DIR__ . '/prospector_safe_restart.php';
require_once __DIR__ . '/prospector_smtp_test.php';

/**
 * Cotativa Prospector v1
 * Descoberta comercial zero-cost com OpenStreetMap/Overpass + Nominatim.
 * A busca e a estratégia alimentam os agentes especialistas do Prospector.
 */

/**
 * Current campaign is an allowlisted identifier. A reset rotates this key so
 * historic sent/cancelled messages cannot be mistaken for fresh work.
 */
function adm_prospector_active_campaign(): string
{
    $value=(string)adm_setting('prospector_autopilot_campaign','professional_opportunity_v1');
    return in_array($value,['professional_opportunity_v1','professional_opportunity_v3_202612'],true)
        ?$value:'professional_opportunity_v1';
}

function adm_prospector_normalize(string $value): string
{
    $value=trim(mb_strtolower($value,'UTF-8'));
    $ascii=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$value);
    if(is_string($ascii) && $ascii!=='') $value=strtolower($ascii);
    $value=preg_replace('/[^a-z0-9]+/',' ',(string)$value);
    return trim((string)$value);
}

function adm_prospector_niche_search_terms(int $nicheId,string $segment): array
{
    $terms=[];
    $segment=trim($segment);
    if($segment!=='') $terms[]=$segment;

    if($nicheId>0 && adm_table_exists('prospector_strategy_niches')){
        try{
            $st=adm_db()->prepare("SELECT name FROM prospector_strategy_niches WHERE id=? LIMIT 1");
            $st->execute([$nicheId]);
            $name=trim((string)($st->fetchColumn()?:''));
            if($name!=='') $terms[]=$name;

            if(adm_table_exists('prospector_strategy_terms')){
                $st=adm_db()->prepare("SELECT term FROM prospector_strategy_terms
                    WHERE niche_id=? AND active=1 ORDER BY id ASC LIMIT 20");
                $st->execute([$nicheId]);
                foreach($st->fetchAll()?:[] as $row){
                    $term=trim((string)($row['term']??''));
                    if($term!=='') $terms[]=$term;
                }
            }
        }catch(Throwable $e){
            adm_log('PROSPECTOR_NICHE_TERMS_ERROR',['niche_id'=>$nicheId,'error'=>$e->getMessage()]);
        }
    }

    $out=[];$seen=[];
    foreach($terms as $term){
        $term=mb_substr(trim((string)$term),0,190);
        if($term==='') continue;
        $key=adm_prospector_normalize($term);
        if($key===''||isset($seen[$key])) continue;
        $seen[$key]=true;$out[]=$term;
        if(count($out)>=14) break;
    }
    return $out;
}

function adm_prospector_segment_profile(string $segment,array $extraTerms=[]): array
{
    $joined=trim($segment.' '.implode(' ',array_map('strval',$extraTerms)));
    $n=adm_prospector_normalize($joined);
    $filters=[];$terms=[];

    $profiles=[
        ['needles'=>['veterin','clinica veterin','oncologia veterin'],'filters'=>['["amenity"="veterinary"]'],'terms'=>['veterin','animal','pet']],
        ['needles'=>['pet shop','petshop','banho e tosa'],'filters'=>['["shop"="pet"]'],'terms'=>['pet','animal','banho','tosa']],
        ['needles'=>['aquecedor','aquecimento','boiler','gasista'],'filters'=>['["craft"="hvac"]','["shop"="hvac"]','["craft"="plumber"]'],'terms'=>['aquec','aquecimento','boiler','gasista','rinnai','komeco','clima','termica']],
        ['needles'=>['ar condicionado','climatizacao','hvac','refrigeracao comercial','manutencao de refrigeracao'],'filters'=>['["craft"="hvac"]','["shop"="hvac"]','["craft"="refrigeration"]'],'terms'=>['ar condicionado','ar-condicionado','climatizacao','climat','refrigeracao','refrig','hvac','split','clima','air conditioning']],
        ['needles'=>['autopeca','auto pecas','pecas automotivas'],'filters'=>['["shop"="car_parts"]'],'terms'=>['autopec','pecas automot','car parts']],
        ['needles'=>['energia solar','solar','fotovolta'],'filters'=>['["craft"="solar_panel_installer"]','["shop"="solar_energy"]'],'terms'=>['solar','fotovolta','energia']],
        ['needles'=>['paviment','asfalto','asfalt'],'filters'=>['["craft"="paver"]','["office"="construction_company"]'],'terms'=>['paviment','asfalt','cbuq','terraplen']],
        ['needles'=>['construtor','construcao','obra'],'filters'=>['["craft"="builder"]','["office"="construction_company"]'],'terms'=>['construt','construcao','engenharia','obra']],
        ['needles'=>['restaurante','pizzaria','hamburguer','lanchonete'],'filters'=>['["amenity"="restaurant"]','["amenity"="fast_food"]'],'terms'=>['restaurant','pizz','hamburg','lanch']],
        ['needles'=>['dentista','odontolog'],'filters'=>['["amenity"="dentist"]','["healthcare"="dentist"]'],'terms'=>['dent','odont']],
        ['needles'=>['clinica','medico','saude'],'filters'=>['["amenity"="clinic"]','["healthcare"="clinic"]','["amenity"="doctors"]'],'terms'=>['clinic','medic','saude']],
        ['needles'=>['imobiliaria','imoveis'],'filters'=>['["office"="estate_agent"]'],'terms'=>['imobili','imoveis','imovel']],
        ['needles'=>['contabil','contabilidade','contador'],'filters'=>['["office"="accountant"]'],'terms'=>['contab','contador']],
        ['needles'=>['advogado','advocacia'],'filters'=>['["office"="lawyer"]'],'terms'=>['advog','jurid']],
        ['needles'=>['academia','fitness'],'filters'=>['["leisure"="fitness_centre"]','["leisure"="sports_centre"]'],'terms'=>['academia','fitness']],
        ['needles'=>['hotel','pousada'],'filters'=>['["tourism"="hotel"]','["tourism"="guest_house"]'],'terms'=>['hotel','pousada']],
        ['needles'=>['oficina','mecanica','auto center'],'filters'=>['["shop"="car_repair"]','["shop"="tyres"]'],'terms'=>['oficina','mecan','auto']],
        ['needles'=>['estacionamento','parking','garagem'],'filters'=>['["amenity"="parking"]'],'terms'=>['estacionamento','parking','garagem']],
        ['needles'=>['salao','cabeleireiro','barbearia','beleza'],'filters'=>['["shop"="hairdresser"]','["shop"="beauty"]'],'terms'=>['salao','cabele','barbear','beleza']],
        ['needles'=>['roupa','moda','confeccao'],'filters'=>['["shop"="clothes"]'],'terms'=>['roupa','moda','confecc']],
    ];

    foreach($profiles as $p){
        foreach($p['needles'] as $needle){
            if($needle!=='' && strpos($n,$needle)!==false){
                $filters=array_merge($filters,$p['filters']);
                $terms=array_merge($terms,$p['terms']);
                break 2;
            }
        }
    }

    if(!$terms){
        $parts=array_values(array_filter(explode(' ',adm_prospector_normalize($segment)),static function($x){return strlen($x)>=3;}));
        $terms=array_slice($parts,0,4);
    }

    foreach($extraTerms as $term){
        $term=trim((string)$term);
        if($term!=='') $terms[]=$term;
    }
    $raw=trim($segment);
    if($raw!=='') $terms[]=$raw;

    $dedup=[];$seen=[];
    foreach($terms as $term){
        $term=trim((string)$term);
        if($term==='') continue;
        $key=adm_prospector_normalize($term);
        if($key===''||isset($seen[$key])) continue;
        $seen[$key]=true;$dedup[]=$term;
        if(count($dedup)>=14) break;
    }

    return ['filters'=>array_values(array_unique($filters)),'terms'=>$dedup];
}

function adm_prospector_regex(array $terms): string
{
    $safe=[];
    foreach($terms as $term){
        $term=trim((string)$term);
        if($term==='') continue;
        $term=preg_replace('/[\x00-\x1F\x7F]/u','',$term);
        $term=preg_quote((string)$term,'/');
        $term=str_replace(['\\','"'],['\\\\','\\"'],$term);
        if($term!=='') $safe[]=$term;
    }
    return implode('|',array_slice(array_unique($safe),0,14));
}

function adm_prospector_overpass_query(string $segment,float $lat,float $lng,int $radiusKm,array $extraTerms=[]): string
{
    $profile=adm_prospector_segment_profile($segment,$extraTerms);
    $meters=max(1000,min(30000,$radiusKm*1000));
    $lat=number_format($lat,7,'.','');
    $lng=number_format($lng,7,'.','');
    $blocks=[];

    foreach($profile['filters'] as $filter){
        $blocks[]='nwr(around:'.$meters.','.$lat.','.$lng.')'.$filter.';';
    }

    $regex=adm_prospector_regex($profile['terms']);
    if($regex!=='') $blocks[]='nwr(around:'.$meters.','.$lat.','.$lng.')["name"~"'.$regex.'",i];';

    if(!$blocks) throw new RuntimeException('Informe um segmento mais especifico para pesquisar.');

    return "[out:json][timeout:28];\n(\n  ".implode("\n  ",$blocks)."\n);\nout center 160;";
}

function adm_prospector_http_get_json(string $url,array $headers=[],int $timeout=20): array
{
    if(!function_exists('curl_init')) throw new RuntimeException('A extensao cURL nao esta disponivel no servidor.');
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HTTPHEADER=>array_merge(['Accept: application/json'],$headers),
        CURLOPT_CONNECTTIMEOUT=>8,
        CURLOPT_TIMEOUT=>$timeout,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_USERAGENT=>'Cotativa-Prospector/4.26.2 (+https://cotativa.com)',
    ]);
    $body=curl_exec($ch);
    $error=(string)curl_error($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    if($body===false || $body==='') throw new RuntimeException('Falha de rede na busca geografica'.($error!==''?': '.$error:'.'));
    $json=json_decode((string)$body,true);
    if($code<200 || $code>=300) throw new RuntimeException('Servico geografico indisponivel no momento (HTTP '.$code.').');
    if(!is_array($json)) throw new RuntimeException('Resposta geografica invalida.');
    return $json;
}

function adm_prospector_http_post_json(string $url,array $fields,int $timeout=14): array
{
    if(!function_exists('curl_init')) throw new RuntimeException('A extensao cURL nao esta disponivel no servidor.');
    $timeout=max(6,min(30,$timeout));
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>http_build_query($fields),
        CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT=>5,
        CURLOPT_TIMEOUT=>$timeout,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_USERAGENT=>'Cotativa-Prospector/4.26.59 (+https://cotativa.com)',
    ]);
    $body=curl_exec($ch);
    $error=(string)curl_error($ch);
    $errno=(int)curl_errno($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    if($body===false || $body===''){
        $suffix=$error!==''?': '.$error:'.';
        if($errno===28) $suffix=': tempo limite excedido pela fonte pública.';
        throw new RuntimeException('Falha na consulta de empresas'.$suffix);
    }
    $json=json_decode((string)$body,true);
    if($code<200 || $code>=300) throw new RuntimeException('Fonte de empresas temporariamente indisponivel (HTTP '.$code.').');
    if(!is_array($json)) throw new RuntimeException('A fonte de empresas respondeu em formato invalido.');
    return $json;
}

function adm_prospector_public_rate_limit(string $name,float $seconds): void
{
    $name=preg_replace('/[^a-z0-9_-]/i','',$name);
    if($name==='') return;
    $dir=COTATIVA_ROOT.'/storage/cache';
    if(!is_dir($dir)) @mkdir($dir,0755,true);
    $file=$dir.'/prospector-'.$name.'.limit';
    $fp=@fopen($file,'c+');
    if(!$fp) return;
    if(@flock($fp,LOCK_EX)){
        rewind($fp);
        $last=(float)trim((string)stream_get_contents($fp));
        $wait=$seconds-(microtime(true)-$last);
        if($wait>0) usleep((int)ceil($wait*1000000));
        ftruncate($fp,0);rewind($fp);
        fwrite($fp,(string)microtime(true));fflush($fp);
        flock($fp,LOCK_UN);
    }
    fclose($fp);
}

function adm_prospector_geocode(string $location): array
{
    $location=trim($location);
    if($location==='') throw new RuntimeException('Informe a cidade, bairro ou regiao.');
    if(mb_strlen($location)>190) throw new RuntimeException('Local de busca muito longo.');

    $key=hash('sha256',adm_prospector_normalize($location));
    if(adm_table_exists('prospector_geocodes')){
        $st=adm_db()->prepare('SELECT * FROM prospector_geocodes WHERE lookup_key=? LIMIT 1');
        $st->execute([$key]);$row=$st->fetch();
        if($row){
            return [
                'lat'=>(float)$row['lat'],
                'lng'=>(float)$row['lng'],
                'display_name'=>(string)$row['display_name'],
                'cached'=>true,
            ];
        }
    }

    $url='https://nominatim.openstreetmap.org/search?'.http_build_query([
        'format'=>'jsonv2','limit'=>1,'countrycodes'=>'br','addressdetails'=>1,'q'=>$location,
    ]);
    // A instancia publica do Nominatim pede uso leve (maximo aproximado de 1 req/s).
    // O cache acima evita chamadas repetidas e este lock serializa buscas novas.
    adm_prospector_public_rate_limit('nominatim',1.1);
    $json=adm_prospector_http_get_json($url,['Accept-Language: pt-BR,pt;q=0.9,en;q=0.5'],20);
    if(empty($json[0]['lat']) || empty($json[0]['lon'])) throw new RuntimeException('Nao consegui localizar "'.$location.'" no mapa.');

    $lat=(float)$json[0]['lat'];$lng=(float)$json[0]['lon'];
    $display=(string)($json[0]['display_name']??$location);

    if(adm_table_exists('prospector_geocodes')){
        $sql="INSERT INTO prospector_geocodes(lookup_key,query_text,display_name,lat,lng,payload_json,fetched_at,created_at,updated_at)
              VALUES(?,?,?,?,?,?,NOW(),NOW(),NOW())
              ON DUPLICATE KEY UPDATE display_name=VALUES(display_name),lat=VALUES(lat),lng=VALUES(lng),payload_json=VALUES(payload_json),fetched_at=NOW(),updated_at=NOW()";
        adm_db()->prepare($sql)->execute([$key,$location,$display,$lat,$lng,json_encode($json[0],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }

    return ['lat'=>$lat,'lng'=>$lng,'display_name'=>$display,'cached'=>false];
}

function adm_prospector_tag(array $tags,array $keys): string
{
    foreach($keys as $key){
        $v=trim((string)($tags[$key]??''));
        if($v!=='') return $v;
    }
    return '';
}

function adm_prospector_category(array $tags): string
{
    $pairs=[
        'amenity'=>['veterinary'=>'Veterinaria','restaurant'=>'Restaurante','fast_food'=>'Alimentacao','dentist'=>'Odontologia','clinic'=>'Clinica','doctors'=>'Saude'],
        'shop'=>['pet'=>'Pet shop','clothes'=>'Moda','car_repair'=>'Oficina','tyres'=>'Auto center','hairdresser'=>'Cabeleireiro','beauty'=>'Beleza','solar_energy'=>'Energia solar'],
        'office'=>['estate_agent'=>'Imobiliaria','accountant'=>'Contabilidade','lawyer'=>'Advocacia','construction_company'=>'Construcao'],
        'craft'=>['hvac'=>'Climatizacao / aquecimento','plumber'=>'Hidraulica','solar_panel_installer'=>'Energia solar','builder'=>'Construcao','paver'=>'Pavimentacao'],
        'tourism'=>['hotel'=>'Hotel','guest_house'=>'Pousada'],
        'leisure'=>['fitness_centre'=>'Academia','sports_centre'=>'Esportes'],
    ];
    foreach($pairs as $key=>$map){
        $v=(string)($tags[$key]??'');
        if(isset($map[$v])) return $map[$v];
        if($v!=='') return ucfirst(str_replace('_',' ',$v));
    }
    return 'Empresa local';
}

function adm_prospector_address(array $tags): string
{
    $road=adm_prospector_tag($tags,['addr:street','addr:place']);
    $number=adm_prospector_tag($tags,['addr:housenumber']);
    $district=adm_prospector_tag($tags,['addr:suburb','addr:neighbourhood','addr:quarter']);
    $city=adm_prospector_tag($tags,['addr:city','addr:town','addr:municipality','addr:village']);
    $state=adm_prospector_tag($tags,['addr:state']);
    $parts=[];
    if($road!=='') $parts[]=$road.($number!==''?', '.$number:'');
    if($district!=='') $parts[]=$district;
    if($city!=='') $parts[]=$city;
    if($state!=='') $parts[]=$state;
    return implode(' · ',array_values(array_unique($parts)));
}

function adm_prospector_initial_score(array $company): int
{
    return function_exists('adm_prospector_commercial_score')
        ?adm_prospector_commercial_score($company,null)
        :60;
}

function adm_prospector_parse_elements(array $json): array
{
    $out=[];
    foreach(($json['elements']??[]) as $el){
        if(!is_array($el)) continue;
        $type=(string)($el['type']??'');
        $id=(string)($el['id']??'');
        $tags=is_array($el['tags']??null)?$el['tags']:[];
        $name=trim((string)($tags['name']??$tags['brand']??$tags['operator']??''));
        if($name==='') continue;
        $lat=isset($el['lat'])?(float)$el['lat']:(float)($el['center']['lat']??0);
        $lng=isset($el['lon'])?(float)$el['lon']:(float)($el['center']['lon']??0);
        if(abs($lat)<0.000001 && abs($lng)<0.000001) continue;

        $phone=adm_prospector_tag($tags,['contact:phone','phone','contact:mobile','mobile']);
        $website=adm_prospector_tag($tags,['contact:website','website','url']);
        $email=adm_prospector_tag($tags,['contact:email','email']);
        $city=adm_prospector_tag($tags,['addr:city','addr:town','addr:municipality','addr:village']);
        $state=adm_prospector_tag($tags,['addr:state']);

        $company=[
            'source'=>'osm','source_type'=>$type,'source_id'=>$id,
            'name'=>$name,'category'=>adm_prospector_category_label(adm_prospector_category($tags)),
            'address'=>adm_prospector_address($tags),'city'=>$city,'state'=>$state,
            'phone'=>$phone,'email'=>$email,'website'=>$website,
            'lat'=>$lat,'lng'=>$lng,
            'osm_url'=>'https://www.openstreetmap.org/'.rawurlencode($type).'/'.rawurlencode($id),
            'tags'=>$tags,
        ];
        $company['score']=adm_prospector_initial_score($company);
        $out[$type.':'.$id]=$company;
    }
    return array_values($out);
}

function adm_prospector_search(string $segment,string $location,int $radiusKm,int $nicheId=0,int $regionId=0): array
{
    $segment=trim($segment);$location=trim($location);
    if(mb_strlen($segment)<2) throw new RuntimeException('Informe o segmento que deseja prospectar.');
    if(mb_strlen($segment)>120) throw new RuntimeException('Segmento muito longo.');
    $radiusKm=max(2,min(30,$radiusKm));
    $searchTerms=adm_prospector_niche_search_terms($nicheId,$segment);
    $termSignature=implode('|',array_map('adm_prospector_normalize',$searchTerms));
    $discoveryEngine='stable-around-v2';
    $cacheHours=max(1,min(48,(int)adm_setting('prospector_cache_hours',6)));
    $cacheKey=hash('sha256',$discoveryEngine.'|'.adm_prospector_normalize($segment).'|'.adm_prospector_normalize($location).'|'.$radiusKm.'|'.$termSignature);

    if(adm_table_exists('prospector_searches')){
        $st=adm_db()->prepare("SELECT * FROM prospector_searches WHERE cache_key=? AND fetched_at>=DATE_SUB(NOW(),INTERVAL ".$cacheHours." HOUR) LIMIT 1");
        $st->execute([$cacheKey]);$row=$st->fetch();
        if($row){
            $payload=json_decode((string)$row['payload_json'],true);
            if(is_array($payload)){
                $payload['cached']=true;
                $payload['search_id']=(int)$row['id'];
                if((int)($payload['count']??0)<(int)(adm_prospector_overture_config()['min_results']??5)){
                    $center=is_array($payload['center']??null)?$payload['center']:[];
                    $enrichment=adm_prospector_overture_dispatch(
                        $cacheKey,$segment,$location,$radiusKm,
                        (float)($center['lat']??0),(float)($center['lng']??0),$searchTerms
                    );
                    $payload['enrichment']=$enrichment;
                    if((string)($enrichment['status']??'')==='done' && is_array($enrichment['data']??null)){
                        $resolved=(array)$enrichment['data'];
                        $resolved['cached']=true;
                        $resolved['search_id']=(int)$row['id'];
                        $payload=$resolved;
                    }
                }
                $payload=adm_prospector_attach_saved($payload);
                $payload['search_run_id']=adm_prospector_search_run_record($payload,$nicheId,$regionId,true);
                return $payload;
            }
        }
    }

    $geo=adm_prospector_geocode($location);
    $ql=adm_prospector_overpass_query($segment,(float)$geo['lat'],(float)$geo['lng'],$radiusKm,$searchTerms);
    $endpoints=[
        'https://overpass-api.de/api/interpreter',
        'https://overpass.kumi.systems/api/interpreter',
        'https://lz4.overpass-api.de/api/interpreter',
        'https://z.overpass-api.de/api/interpreter',
    ];
    $json=null;$last='';$overpassErrors=[];$overpassEndpoint='';
    foreach($endpoints as $endpoint){
        try{
            // Mantemos a consulta estável por raio e apenas ampliamos a redundância da fonte.
            $json=adm_prospector_http_post_json($endpoint,['data'=>$ql],14);
            $overpassEndpoint=(string)parse_url($endpoint,PHP_URL_HOST);
            break;
        }catch(Throwable $e){
            $last=$e->getMessage();
            $overpassErrors[]=[
                'endpoint'=>(string)parse_url($endpoint,PHP_URL_HOST),
                'error'=>mb_substr($last,0,500),
            ];
        }
    }
    $overpassOk=is_array($json);
    $companies=$overpassOk
        ?adm_prospector_dedupe(adm_prospector_parse_elements($json))
        :[];
    usort($companies,static function($a,$b){
        $score=((int)$b['score'])<=>((int)$a['score']);
        return $score!==0?$score:strcasecmp((string)$a['name'],(string)$b['name']);
    });
    $limit=max(20,min(160,(int)adm_setting('prospector_max_results',120)));
    $companies=array_slice($companies,0,$limit);

    $payload=[
        'segment'=>$segment,'location'=>$location,'radius_km'=>$radiusKm,'search_terms'=>$searchTerms,'discovery_engine'=>$discoveryEngine,
        'center'=>['lat'=>(float)$geo['lat'],'lng'=>(float)$geo['lng'],'label'=>(string)$geo['display_name']],
        'results'=>$companies,'count'=>count($companies),'cached'=>false,
        'source'=>$overpassOk?'OpenStreetMap / Overpass':'Overture Places · fallback',
        'source_diagnostic'=>[
            'overpass_ok'=>$overpassOk,
            'endpoint'=>$overpassEndpoint,
            'raw_elements'=>$overpassOk?count((array)($json['elements']??[])):0,
            'parsed_companies'=>count($companies),
            'errors'=>$overpassErrors,
        ],
        'degraded'=>!$overpassOk,
        'notice'=>$overpassOk
            ?(count($companies)===0?'OpenStreetMap respondeu, mas não confirmou empresas para este nicho nesta consulta.':'')
            :'OpenStreetMap temporariamente lento. A busca gratuita foi transferida para o Overture Places.',
    ];

    if(adm_table_exists('prospector_searches')){
        $sql="INSERT INTO prospector_searches(cache_key,segment,location_text,radius_km,center_lat,center_lng,result_count,payload_json,fetched_at,created_by,created_at,updated_at)
              VALUES(?,?,?,?,?,?,?,?,NOW(),?,NOW(),NOW())
              ON DUPLICATE KEY UPDATE segment=VALUES(segment),location_text=VALUES(location_text),radius_km=VALUES(radius_km),
              center_lat=VALUES(center_lat),center_lng=VALUES(center_lng),
              result_count=IF(VALUES(result_count)=0 AND result_count>0,result_count,VALUES(result_count)),
              payload_json=IF(VALUES(result_count)=0 AND result_count>0,payload_json,VALUES(payload_json)),
              fetched_at=IF(VALUES(result_count)=0 AND result_count>0,fetched_at,NOW()),
              updated_at=NOW()";
        adm_db()->prepare($sql)->execute([
            $cacheKey,$segment,$location,$radiusKm,(float)$geo['lat'],(float)$geo['lng'],count($companies),
            json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),(int)(adm_user()['id']??0)?:null
        ]);
        $st=adm_db()->prepare('SELECT id FROM prospector_searches WHERE cache_key=? LIMIT 1');$st->execute([$cacheKey]);
        $payload['search_id']=(int)($st->fetchColumn()?:0);
    }

    adm_audit('prospector_search','prospector_search',(string)($payload['search_id']??''),[
        'segment'=>$segment,
        'location'=>$location,
        'radius_km'=>$radiusKm,
        'results'=>count($companies),
        'source'=>$overpassOk?'osm_overpass':'overture_fallback',
        'overpass_ok'=>$overpassOk,
        'overpass_endpoint'=>$overpassEndpoint,
        'overpass_raw_elements'=>$overpassOk?count((array)($json['elements']??[])):0,
        'discovery_engine'=>$discoveryEngine,
        'search_terms'=>$searchTerms,
        'overpass_errors'=>$overpassErrors,
    ]);
    $payload=adm_prospector_attach_saved($payload);
    $payload['search_run_id']=adm_prospector_search_run_record($payload,$nicheId,$regionId,false);

    if(!$overpassOk || count($companies)<(int)(adm_prospector_overture_config()['min_results']??5)){
        $enrichment=adm_prospector_overture_dispatch(
            $cacheKey,$segment,$location,$radiusKm,(float)$geo['lat'],(float)$geo['lng'],$searchTerms
        );
        $payload['enrichment']=$enrichment;
        if((string)($enrichment['status']??'')==='done' && is_array($enrichment['data']??null)){
            $runId=(int)($payload['search_run_id']??0);
            $payload=(array)$enrichment['data'];
            $payload['search_run_id']=$runId;
            if($runId>0) adm_prospector_search_run_update($runId,$payload);
        }
    }

    if(!$overpassOk){
        $enrichment=is_array($payload['enrichment']??null)?$payload['enrichment']:[];
        $status=(string)($enrichment['status']??'unavailable');

        if($status==='paused'){
            $payload['notice']='OpenStreetMap não respondeu e o Overture está temporariamente pausado após falha de infraestrutura do GitHub Actions. A execução foi preservada para histórico e nova tentativa futura.';
            $payload['degraded']=true;
        }elseif(!in_array($status,['queued','running','done'],true)){
            $friendly='As fontes públicas do mapa estão lentas neste momento.';
            if($status==='failed' && !empty($enrichment['message'])) $friendly.=' O fallback Overture também não iniciou: '.(string)$enrichment['message'];
            else $friendly.=' O fallback Overture ainda não está disponível.';
            adm_prospector_search_run_fail((int)($payload['search_run_id']??0),$friendly);
            throw new RuntimeException($friendly);
        }
    }

    return $payload;
}

function adm_prospector_attach_saved(array $payload): array
{
    if(empty($payload['results']) || !is_array($payload['results'])) return $payload;

    $payload['results']=adm_prospector_dedupe($payload['results']);
    foreach($payload['results'] as &$result){
        if(!is_array($result)) continue;
        $result['category']=adm_prospector_category_label((string)($result['category']??''));
        if(empty($result['intelligence']['website_audit'])){
            $result['score']=adm_prospector_commercial_score($result,null);
        }
    }
    unset($result);
    $payload['count']=count($payload['results']);
    $payload=adm_prospector_niche_relevance_annotate_payload($payload);

    if(!adm_table_exists('prospector_leads')) return $payload;
    $rows=adm_db()->query("SELECT id,source,source_type,source_id,status,score FROM prospector_leads")->fetchAll()?:[];
    $idx=[];
    foreach($rows as $r){
        $idx[(string)$r['source'].':'.(string)$r['source_type'].':'.(string)$r['source_id']]=$r;
    }
    foreach($payload['results'] as &$company){
        $source=(string)($company['source']??'osm');
        $key=$source.':'.(string)($company['source_type']??'').':'.(string)($company['source_id']??'');
        if(isset($idx[$key])){
            $company['saved_id']=(int)$idx[$key]['id'];
            $company['saved_status']=(string)$idx[$key]['status'];
            $company['score']=(int)$idx[$key]['score'];
            $intel=adm_prospector_intelligence_for_lead((int)$idx[$key]['id']);
            if($intel) $company['intelligence']=$intel;
        }
    }
    unset($company);
    return $payload;
}

function adm_prospector_safe_url(string $value): string
{
    $value=trim($value);
    if($value==='') return '';
    if(!preg_match('#^https?://#i',$value)) $value='https://'.$value;
    return filter_var($value,FILTER_VALIDATE_URL)?$value:'';
}

function adm_prospector_save(array $company, bool $screenEmail = true): array
{
    if(!adm_table_exists('prospector_leads')) throw new RuntimeException('Prospector ainda nao foi inicializado.');
    $source=trim((string)($company['source']??'osm'));
    $type=trim((string)($company['source_type']??''));
    $sourceId=trim((string)($company['source_id']??''));
    $name=trim((string)($company['name']??''));
    if($type==='' || $sourceId==='' || $name==='') throw new RuntimeException('Empresa invalida para salvar.');
    // Policy: do not add businesses without a usable email to the prospecting
    // portfolio. Gmail and other valid free-provider addresses remain accepted.
    // No historical records are deleted by this guard.
    $candidateEmail=trim((string)($company['email']??''));
    if(!filter_var($candidateEmail,FILTER_VALIDATE_EMAIL)){
        throw new RuntimeException('Empresa sem e-mail válido: não adicionada à carteira.');
    }
    if(!in_array($source,['osm','overture'],true)) throw new RuntimeException('Fonte comercial invalida.');
    if($source==='osm'&&!in_array($type,['node','way','relation'],true)) throw new RuntimeException('Fonte geografica OSM invalida.');
    if($source==='overture'&&$type!=='place') throw new RuntimeException('Fonte Overture invalida.');

    $score=adm_prospector_commercial_score($company,null);
    $tags=is_array($company['tags']??null)?$company['tags']:[];
    $sql="INSERT INTO prospector_leads(
            source,source_type,source_id,name,category,address,city,state,phone,email,website,lat,lng,osm_url,score,status,source_tags_json,
            first_found_at,last_found_at,created_by,created_at,updated_at
          ) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW(),?,NOW(),NOW())
          ON DUPLICATE KEY UPDATE
            name=VALUES(name),category=VALUES(category),address=VALUES(address),city=VALUES(city),state=VALUES(state),
            phone=VALUES(phone),email=IF(TRIM(VALUES(email))='',email,VALUES(email)),website=VALUES(website),lat=VALUES(lat),lng=VALUES(lng),osm_url=VALUES(osm_url),
            source_tags_json=VALUES(source_tags_json),last_found_at=NOW(),updated_at=NOW()";
    adm_db()->prepare($sql)->execute([
        $source,$type,$sourceId,mb_substr($name,0,255),mb_substr(adm_prospector_category_label((string)($company['category']??'Empresa local')),0,190),
        mb_substr((string)($company['address']??''),0,500),mb_substr((string)($company['city']??''),0,190),mb_substr((string)($company['state']??''),0,100),
        mb_substr((string)($company['phone']??''),0,100),mb_substr((string)($company['email']??''),0,190),
        mb_substr(adm_prospector_safe_url((string)($company['website']??'')),0,500),
        (float)($company['lat']??0),(float)($company['lng']??0),mb_substr((string)($company['osm_url']??''),0,500),
        $score,'new',json_encode($tags,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),(int)(adm_user()['id']??0)?:null
    ]);

    $st=adm_db()->prepare("SELECT * FROM prospector_leads WHERE source=? AND source_type=? AND source_id=? LIMIT 1");
    $st->execute([$source,$type,$sourceId]);$lead=$st->fetch();
    if(!$lead) throw new RuntimeException('Nao foi possivel recuperar a oportunidade salva.');
    adm_audit('prospector_lead_saved','prospector_lead',(string)$lead['id'],['name'=>$name,'score'=>$score]);
    adm_prospector_search_run_link_lead((int)($company['search_run_id']??0),(int)$lead['id']);
    if($screenEmail && function_exists('adm_prospector_email_screen')&&trim((string)($lead['email']??''))!==''){
        try{adm_prospector_email_screen((string)$lead['email'],(int)$lead['id']);}
        catch(Throwable $e){adm_log('PROSPECTOR_EMAIL_SCREEN_ERROR',['lead_id'=>(int)$lead['id'],'error'=>$e->getMessage()]);}
    }
    return adm_prospector_public_lead($lead);
}

function adm_prospector_status(int $id,string $status): array
{
    $allowed=['new','analyzing','qualified','prospected','contacted','replied','meeting','proposal','won','lost','discarded'];
    if($id<=0 || !in_array($status,$allowed,true)) throw new RuntimeException('Status comercial invalido.');
    $st=adm_db()->prepare('UPDATE prospector_leads SET status=?,updated_at=NOW() WHERE id=?');
    $st->execute([$status,$id]);
    if(function_exists('adm_prospector_contact_event')){
        adm_prospector_contact_event($id,'system','status_changed','','',[
            'status'=>$status,'source'=>'admin'
        ]);
    }

    if(in_array($status,['replied','meeting','proposal','won','lost','discarded'],true) && function_exists('adm_prospector_autopilot_cancel_ineligible_followups')){
        adm_prospector_autopilot_cancel_ineligible_followups();
    }

    $clientSync=null;
    if($status==='won' && function_exists('adm_prospector_convert_to_client')){
        try{
            $clientSync=adm_prospector_convert_to_client($id);
        }catch(Throwable $e){
            $msg=mb_substr($e->getMessage(),0,950);
            try{
                adm_db()->prepare("UPDATE prospector_leads SET client_sync_status='error',client_sync_error=?,updated_at=NOW() WHERE id=?")
                    ->execute([$msg,$id]);
            }catch(Throwable){}
            adm_log('PROSPECTOR_CLIENT_SYNC_ERROR',['lead_id'=>$id,'error'=>$msg]);
        }
    }

    $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');$q->execute([$id]);$lead=$q->fetch();
    if(!$lead) throw new RuntimeException('Oportunidade nao encontrada.');
    adm_audit('prospector_status_changed','prospector_lead',(string)$id,[
        'status'=>$status,
        'billing_client_id'=>(int)($clientSync['client_id']??$lead['billing_client_id']??0),
        'client_sync_status'=>(string)($lead['client_sync_status']??''),
    ]);
    return adm_prospector_public_lead($lead);
}

function adm_prospector_public_lead(array $row): array
{
    $leadId=(int)($row['id']??0);

    if((string)($row['status']??'')==='won'
        && (int)($row['billing_client_id']??0)<=0
        && !in_array((string)($row['client_sync_status']??''),['error','syncing'],true)
        && function_exists('adm_prospector_convert_to_client')){
        try{
            adm_prospector_convert_to_client($leadId);
            $q=adm_db()->prepare('SELECT * FROM prospector_leads WHERE id=? LIMIT 1');
            $q->execute([$leadId]);$fresh=$q->fetch();
            if($fresh) $row=$fresh;
        }catch(Throwable $e){
            $msg=mb_substr($e->getMessage(),0,950);
            try{
                adm_db()->prepare("UPDATE prospector_leads SET client_sync_status='error',client_sync_error=?,updated_at=NOW() WHERE id=?")
                    ->execute([$msg,$leadId]);
                $row['client_sync_status']='error';
                $row['client_sync_error']=$msg;
            }catch(Throwable){}
            adm_log('PROSPECTOR_CLIENT_LAZY_SYNC_ERROR',['lead_id'=>$leadId,'error'=>$msg]);
        }
    }

    $intel=adm_prospector_intelligence_for_lead($leadId);

    if(is_array($intel['analysis']??null) && is_array($intel['analysis']['outreach']??null)
        && function_exists('adm_prospector_external_copy_sanitize')){
        $publicOutreach=$intel['analysis']['outreach'];
        foreach(['whatsapp_message','email_subject','email_body','email_intro','email_analysis','proposal_title','proposal_body','cta'] as $copyKey){
            if(!array_key_exists($copyKey,$publicOutreach)) continue;
            $publicOutreach[$copyKey]=adm_prospector_external_copy_sanitize(
                (string)$publicOutreach[$copyKey],
                $copyKey==='whatsapp_message'
            );
            $publicOutreach[$copyKey]=adm_prospector_naturalize_category_copy(
                (string)$publicOutreach[$copyKey],
                (string)($row['category']??'')
            );
        }

        $companyName=adm_prospector_external_copy_sanitize(trim((string)($row['name']??'')),false);
        if($companyName==='') $companyName='Empresa';

        if(preg_match('/\\b(?:na|da)\\s+Cotativa\\b/ui',(string)($publicOutreach['email_subject']??''))){
            $publicOutreach['email_subject']='🔥 '.$companyName.': oportunidade de crescimento digital';
        }

        $publicOutreach['email_analysis']=preg_replace(
            '/\\s*\\n+\\s*/u',
            ' ',
            trim((string)($publicOutreach['email_analysis']??''))
        )??trim((string)($publicOutreach['email_analysis']??''));

        if(preg_match('/^(?:Desenvolvimento|Implementação|Criação|Otimização|Melhoria)\\b/ui',(string)$publicOutreach['email_analysis'])){
            $audit=is_array($intel['website_audit']??null)?$intel['website_audit']:[];
            $hasSite=!empty($audit['has_website']);
            $hasPhone=trim((string)($row['phone']??''))!=='';
            $hasEmail=trim((string)($row['email']??''))!=='';
            if(!$hasSite){
                $contactText=($hasPhone||$hasEmail)
                    ?' A empresa já possui canais públicos de contato, o que facilita a criação de uma jornada mais direta entre a pesquisa online e o pedido de orçamento.'
                    :'';
                $publicOutreach['email_analysis']='Na análise inicial da '.$companyName.', não localizamos um site próprio nas fontes consultadas.'.$contactText.' Isso cria uma oportunidade concreta para estruturar uma presença digital própria, organizar melhor a apresentação dos serviços e abrir um caminho mais preparado para novos contatos vindos da internet.';
            }
        }

        $intel['analysis']['outreach']=$publicOutreach;
    }

    $client=function_exists('adm_prospector_client_link_summary')
        ?adm_prospector_client_link_summary($leadId,$row)
        :['linked'=>false,'client_id'=>(int)($row['billing_client_id']??0)];
    return [
        'id'=>$leadId,'source'=>(string)($row['source']??'osm'),'name'=>(string)$row['name'],'category'=>adm_prospector_category_label((string)($row['category']??'')),
        'address'=>(string)($row['address']??''),'city'=>(string)($row['city']??''),'state'=>(string)($row['state']??''),
        'phone'=>(string)($row['phone']??''),'email'=>(string)($row['email']??''),'website'=>(string)($row['website']??''),
        'lat'=>(float)($row['lat']??0),'lng'=>(float)($row['lng']??0),'osm_url'=>(string)($row['osm_url']??''),
        'score'=>(int)($row['score']??0),'status'=>(string)($row['status']??'new'),
        'source_type'=>(string)($row['source_type']??''),'source_id'=>(string)($row['source_id']??''),
        'first_found_at'=>(string)($row['first_found_at']??''),'last_found_at'=>(string)($row['last_found_at']??''),
        'client'=>$client,
        'intelligence'=>$intel,
    ];
}

function adm_prospector_strategy_snapshot(): array
{
    $out=['niches'=>[],'regions'=>[],'counts'=>['niches'=>0,'regions'=>0,'combinations'=>0]];
    if(adm_table_exists('prospector_strategy_niches')){
        $rows=adm_db()->query("SELECT * FROM prospector_strategy_niches ORDER BY active DESC,priority ASC,name ASC,id ASC")->fetchAll()?:[];
        $termMap=[];
        if(adm_table_exists('prospector_strategy_terms')){
            $terms=adm_db()->query("SELECT * FROM prospector_strategy_terms ORDER BY niche_id ASC,active DESC,term ASC,id ASC")->fetchAll()?:[];
            foreach($terms as $term){
                $nid=(int)($term['niche_id']??0);
                if($nid<=0) continue;
                $termMap[$nid][]= [
                    'id'=>(int)$term['id'],
                    'term'=>(string)$term['term'],
                    'active'=>(bool)$term['active'],
                ];
            }
        }
        foreach($rows as $row){
            $id=(int)$row['id'];
            $out['niches'][]=[
                'id'=>$id,'name'=>(string)$row['name'],'priority'=>(int)$row['priority'],
                'active'=>(bool)$row['active'],'notes'=>(string)($row['notes']??''),
                'terms'=>$termMap[$id]??[],
            ];
        }
    }
    if(adm_table_exists('prospector_strategy_regions')){
        $rows=adm_db()->query("SELECT * FROM prospector_strategy_regions ORDER BY active DESC,priority ASC,name ASC,id ASC")->fetchAll()?:[];
        foreach($rows as $row){
            $out['regions'][]=[
                'id'=>(int)$row['id'],'name'=>(string)$row['name'],
                'location_text'=>(string)$row['location_text'],'city'=>(string)($row['city']??''),
                'state'=>(string)($row['state']??''),'radius_km'=>(int)$row['radius_km'],
                'priority'=>(int)$row['priority'],'active'=>(bool)$row['active'],
                'notes'=>(string)($row['notes']??''),
            ];
        }
    }
    $activeNiches=count(array_filter($out['niches'],static fn(array $r): bool => !empty($r['active'])));
    $activeRegions=count(array_filter($out['regions'],static fn(array $r): bool => !empty($r['active'])));
    $out['counts']=[
        'niches'=>$activeNiches,
        'regions'=>$activeRegions,
        'combinations'=>$activeNiches*$activeRegions,
    ];
    return $out;
}

function adm_prospector_strategy_ai_context(): array
{
    $strategy=adm_prospector_strategy_snapshot();
    $niches=[];
    foreach((array)($strategy['niches']??[]) as $niche){
        if(!is_array($niche)) continue;
        $niches[]=[
            'name'=>(string)($niche['name']??''),
            'priority'=>(int)($niche['priority']??3),
            'active'=>!empty($niche['active']),
            'variations'=>array_values(array_filter(array_map(
                static fn($term): string => is_array($term)?trim((string)($term['term']??'')):'',
                (array)($niche['terms']??[])
            ))),
        ];
    }
    $regions=[];
    foreach((array)($strategy['regions']??[]) as $region){
        if(!is_array($region)) continue;
        $regions[]=[
            'name'=>(string)($region['name']??''),
            'location_text'=>(string)($region['location_text']??''),
            'city'=>(string)($region['city']??''),
            'state'=>(string)($region['state']??''),
            'radius_km'=>(int)($region['radius_km']??10),
            'priority'=>(int)($region['priority']??3),
            'active'=>!empty($region['active']),
        ];
    }

    $performance=[];
    if(adm_table_exists('prospector_search_runs')){
        try{
            $rows=adm_db()->query("SELECT
                COALESCE(n.name,r.segment) niche_name,
                COUNT(*) searches,
                SUM(r.result_count) results,
                SUM(r.new_count) new_results,
                SUM(r.saved_count) saved_results
              FROM prospector_search_runs r
              LEFT JOIN prospector_strategy_niches n ON n.id=r.niche_id
              WHERE r.status IN ('done','enriching')
              GROUP BY COALESCE(n.name,r.segment)
              ORDER BY searches DESC,results DESC
              LIMIT 30")->fetchAll()?:[];
            foreach($rows as $row){
                $performance[]=[
                    'niche'=>(string)($row['niche_name']??''),
                    'searches'=>(int)($row['searches']??0),
                    'results'=>(int)($row['results']??0),
                    'new_results'=>(int)($row['new_results']??0),
                    'saved_results'=>(int)($row['saved_results']??0),
                ];
            }
        }catch(Throwable){}
    }
    return ['niches'=>$niches,'regions'=>$regions,'search_performance'=>$performance];
}

function adm_prospector_strategy_ai_assist(string $kind,array $input): array
{
    if(!function_exists('adm_gemini_request')) throw new RuntimeException('IA da Cotativa não está disponível neste módulo.');
    if(!in_array($kind,['niche','region'],true)) throw new RuntimeException('Tipo de sugestão inválido.');

    $clean=[];
    foreach($input as $key=>$value){
        if(!is_scalar($value)) continue;
        $clean[(string)$key]=mb_substr(trim((string)$value),0,700);
    }
    $existing=adm_prospector_strategy_ai_context();

    if($kind==='niche'){
        $name=trim((string)($clean['name']??''));
        $context=[
            'modo'=>$name!==''?'completar_nicho_digitado':'sugerir_proximo_nicho',
            'cadastro_atual'=>[
                'name'=>$name,
                'variations'=>(string)($clean['variations']??''),
                'priority'=>(int)($clean['priority']??3),
                'notes'=>(string)($clean['notes']??''),
            ],
            'estrategia_existente'=>$existing,
            'objetivo'=>'Encontrar empresas locais com potencial real de contratar os serviços da Cotativa e gerar novos clientes.',
            'servicos_cotativa'=>[
                'sites e presença digital','SEO e SEO local','Google Ads',
                'Perfil da Empresa no Google','identidade e posicionamento',
                'mensuração e geração de demanda'
            ],
        ];
        $prompt="Você é o estrategista comercial interno da Cotativa.\n"
            ."Sua tarefa pode ser COMPLETAR um nicho digitado ou, quando o nome estiver vazio, SUGERIR O PRÓXIMO NICHO que deve ser acrescentado à estratégia.\n"
            ."Você recebe abaixo TODOS os nichos já cadastrados, suas variações, regiões existentes e um resumo das pesquisas já realizadas.\n"
            ."Objetivo: ampliar a carteira comercial com empresas locais que tenham boa chance de valorizar geração de demanda, Google, WhatsApp, site, SEO, anúncios ou presença digital.\n"
            ."Regras obrigatórias:\n"
            ."- não repita nem recrie um nicho já cadastrado com outro nome equivalente;\n"
            ."- quando o formulário estiver vazio, escolha UM novo nicho complementar aos existentes;\n"
            ."- prefira negócios em que um novo orçamento/cliente tenha valor suficiente para justificar investimento moderado em marketing;\n"
            ."- dê preferência a negócios locais, serviços, B2B, manutenção, instalação, construção, automotivo e outras atividades com intenção comercial clara, mas varie a carteira quando fizer sentido;\n"
            ."- sugira entre 5 e 10 variações de busca que ajudem a localizar EMPRESAS, não consumidores buscando informação;\n"
            ."- prioridade vai de 1 a 5: 1 máxima, 5 mínima;\n"
            ."- observação deve dizer que tipo de empresa priorizar e o motivo comercial, em até 2 frases;\n"
            ."- reason deve explicar por que esse nicho complementa a estratégia atual;\n"
            ."- não invente demanda, faturamento, quantidade de empresas, avaliações, renda, cases ou estatísticas;\n"
            ."- não use um case como prova se ele não estiver explicitamente nos dados fornecidos.\n\nCONTEXTO:\n"
            .json_encode($context,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

        $schema=[
            'type'=>'object',
            'properties'=>[
                'name'=>['type'=>'string'],
                'variations'=>['type'=>'array','items'=>['type'=>'string']],
                'priority'=>['type'=>'integer'],
                'notes'=>['type'=>'string'],
                'reason'=>['type'=>'string'],
            ],
            'required'=>['name','variations','priority','notes','reason'],
        ];
        $res=adm_gemini_request($prompt,null,null,$schema,780,'prospector_strategy_assist');
        if(empty($res['ok'])) throw new RuntimeException((string)($res['message']??'A IA não respondeu.'));

        $data=json_decode((string)($res['detail']??''),true);
        if(!is_array($data)) throw new RuntimeException('A IA respondeu em formato inválido.');
        $nameOut=trim((string)($data['name']??$name));
        if($nameOut==='') throw new RuntimeException('A IA não conseguiu definir um nicho útil.');

        if($name===''){
            $candidate=adm_prospector_normalize($nameOut);
            foreach((array)($existing['niches']??[]) as $savedNiche){
                if($candidate!=='' && $candidate===adm_prospector_normalize((string)($savedNiche['name']??''))){
                    throw new RuntimeException('A IA sugeriu um nicho que já existe. Clique novamente para buscar outra oportunidade.');
                }
            }
        }

        $variations=[];
        foreach((array)($data['variations']??[]) as $variation){
            $variation=trim((string)$variation);
            if($variation===''||mb_strlen($variation)>190) continue;
            $key=adm_prospector_normalize($variation);
            if($key===''||isset($variations[$key])) continue;
            $variations[$key]=$variation;
            if(count($variations)>=10) break;
        }
        return [
            'kind'=>'niche',
            'mode'=>$name!==''?'complete':'suggest',
            'name'=>mb_substr($nameOut,0,190),
            'variations'=>array_values($variations),
            'priority'=>max(1,min(5,(int)($data['priority']??3))),
            'notes'=>mb_substr(trim((string)($data['notes']??'')),0,500),
            'reason'=>mb_substr(trim((string)($data['reason']??'')),0,500),
            'model'=>(string)($res['model']??'gemini'),
        ];
    }

    $name=trim((string)($clean['name']??''));
    $locationText=trim((string)($clean['location_text']??''));
    $context=[
        'modo'=>($name!==''||$locationText!=='')?'completar_bairro_digitado':'sugerir_proximo_bairro',
        'universo_geografico_obrigatorio'=>'Município de São Paulo, SP, Brasil',
        'cadastro_atual'=>[
            'name'=>$name,
            'location_text'=>$locationText,
            'city'=>(string)($clean['city']??'São Paulo'),
            'state'=>(string)($clean['state']??'SP'),
            'radius_km'=>(int)($clean['radius_km']??10),
            'priority'=>(int)($clean['priority']??3),
            'notes'=>(string)($clean['notes']??''),
        ],
        'estrategia_existente'=>$existing,
        'objetivo'=>'Cobrir São Paulo gradualmente sem repetir bairros, equilibrando regiões e oportunidades comerciais.',
    ];
    $prompt="Você é o estrategista geográfico do Prospector Cotativa.\n"
        ."Sua tarefa pode ser COMPLETAR um bairro digitado ou, se o formulário estiver vazio, SUGERIR O PRÓXIMO BAIRRO do MUNICÍPIO DE SÃO PAULO/SP que deve entrar na estratégia.\n"
        ."Você recebe todos os bairros/regiões já cadastrados e deve evitar repetição e sobreposição desnecessária.\n"
        ."Regras obrigatórias:\n"
        ."- toda sugestão automática deve ficar dentro do município de São Paulo, SP;\n"
        ."- quando vazio, escolha UM bairro ou distrito ainda não cadastrado;\n"
        ."- não sugerir Osasco, Guarulhos, Barueri, Cotia, ABC ou qualquer outro município nesta função;\n"
        ."- location_text deve seguir o padrão 'Bairro, São Paulo, SP';\n"
        ."- city deve ser exatamente 'São Paulo' e state exatamente 'SP';\n"
        ."- radius_km deve ser 2, 5, 10, 15, 20 ou 30; use 10 km como padrão e altere somente quando houver justificativa territorial/comercial;\n"
        ."- prioridade vai de 1 a 5;\n"
        ."- observação deve dizer em até 2 frases que tipos de empresas/serviços vale procurar naquela área, sem inventar dados de renda, população ou quantidade de empresas;\n"
        ."- reason deve explicar por que esse bairro complementa os bairros já cadastrados;\n"
        ."- não invente estatísticas ou fatos não fornecidos.\n\nCONTEXTO:\n"
        .json_encode($context,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

    $schema=[
        'type'=>'object',
        'properties'=>[
            'name'=>['type'=>'string'],
            'location_text'=>['type'=>'string'],
            'city'=>['type'=>'string'],
            'state'=>['type'=>'string'],
            'radius_km'=>['type'=>'integer'],
            'priority'=>['type'=>'integer'],
            'notes'=>['type'=>'string'],
            'reason'=>['type'=>'string'],
        ],
        'required'=>['name','location_text','city','state','radius_km','priority','notes','reason'],
    ];
    $res=adm_gemini_request($prompt,null,null,$schema,720,'prospector_strategy_assist');
    if(empty($res['ok'])) throw new RuntimeException((string)($res['message']??'A IA não respondeu.'));
    $data=json_decode((string)($res['detail']??''),true);
    if(!is_array($data)) throw new RuntimeException('A IA respondeu em formato inválido.');

    $nameOut=trim((string)($data['name']??$name));
    if($nameOut==='') throw new RuntimeException('A IA não conseguiu definir um bairro útil.');
    if($name===''&&$locationText===''){
        $candidate=adm_prospector_normalize($nameOut);
        foreach((array)($existing['regions']??[]) as $savedRegion){
            if($candidate!=='' && $candidate===adm_prospector_normalize((string)($savedRegion['name']??''))){
                throw new RuntimeException('A IA sugeriu um bairro que já está cadastrado. Clique novamente para buscar outro.');
            }
        }
    }

    $allowedRadii=[2,5,10,15,20,30];
    $radius=(int)($data['radius_km']??10);
    if(!in_array($radius,$allowedRadii,true)){
        usort($allowedRadii,static fn($a,$b)=>abs($a-$radius)<=>abs($b-$radius));
        $radius=$allowedRadii[0];
    }
    return [
        'kind'=>'region',
        'mode'=>($name!==''||$locationText!=='')?'complete':'suggest',
        'name'=>mb_substr($nameOut,0,190),
        'location_text'=>mb_substr(trim((string)($data['location_text']??($nameOut.', São Paulo, SP'))),0,255),
        'city'=>'São Paulo',
        'state'=>'SP',
        'radius_km'=>$radius,
        'priority'=>max(1,min(5,(int)($data['priority']??3))),
        'notes'=>mb_substr(trim((string)($data['notes']??'')),0,500),
        'reason'=>mb_substr(trim((string)($data['reason']??'')),0,500),
        'model'=>(string)($res['model']??'gemini'),
    ];
}

function adm_prospector_strategy_niche_save(int $id,string $name,string $variations,int $priority=3,bool $active=true,string $notes=''): array
{
    if(!adm_table_exists('prospector_strategy_niches')||!adm_table_exists('prospector_strategy_terms')){
        throw new RuntimeException('Estratégia do Prospector ainda não foi inicializada.');
    }
    $name=trim($name);
    if(mb_strlen($name)<2||mb_strlen($name)>190) throw new RuntimeException('Informe um nicho válido.');
    $priority=max(1,min(5,$priority));
    $notes=mb_substr(trim($notes),0,500);
    $key=hash('sha256',adm_prospector_normalize($name));
    $db=adm_db();

    $db->beginTransaction();
    try{
        if($id>0){
            $st=$db->prepare("UPDATE prospector_strategy_niches SET name=?,name_key=?,priority=?,active=?,notes=?,updated_at=NOW() WHERE id=?");
            $st->execute([$name,$key,$priority,$active?1:0,$notes!==''?$notes:null,$id]);
            if($st->rowCount()===0){
                $exists=$db->prepare("SELECT id FROM prospector_strategy_niches WHERE id=? LIMIT 1");$exists->execute([$id]);
                if(!$exists->fetchColumn()) throw new RuntimeException('Nicho não encontrado.');
            }
        }else{
            $st=$db->prepare("INSERT INTO prospector_strategy_niches(name,name_key,priority,active,notes,created_at,updated_at)
                VALUES(?,?,?,?,?,NOW(),NOW())");
            $st->execute([$name,$key,$priority,$active?1:0,$notes!==''?$notes:null]);
            $id=(int)$db->lastInsertId();
        }

        $parts=preg_split('/[\r\n,;|]+/u',$variations)?:[];
        $terms=[];
        foreach($parts as $part){
            $term=trim((string)$part);
            if($term===''||mb_strlen($term)>190) continue;
            $tk=adm_prospector_normalize($term);
            if($tk===''||$tk===adm_prospector_normalize($name)) continue;
            $terms[$tk]=$term;
        }
        $db->prepare("DELETE FROM prospector_strategy_terms WHERE niche_id=?")->execute([$id]);
        if($terms){
            $ins=$db->prepare("INSERT INTO prospector_strategy_terms(niche_id,term,term_key,active,created_at,updated_at)
                VALUES(?,?,?,1,NOW(),NOW())");
            foreach($terms as $tk=>$term) $ins->execute([$id,$term,hash('sha256',$tk)]);
        }
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    adm_audit('prospector_strategy_niche_saved','prospector_strategy_niche',(string)$id,[
        'name'=>$name,'priority'=>$priority,'active'=>$active,'variation_count'=>count($terms)
    ]);
    return adm_prospector_strategy_snapshot();
}

function adm_prospector_strategy_region_save(
    int $id,string $name,string $locationText,string $city,string $state,int $radiusKm=10,int $priority=3,bool $active=true,string $notes=''
): array {
    if(!adm_table_exists('prospector_strategy_regions')) throw new RuntimeException('Estratégia do Prospector ainda não foi inicializada.');
    $name=trim($name);$locationText=trim($locationText);$city=trim($city);$state=trim($state);
    if(mb_strlen($name)<2||mb_strlen($name)>190) throw new RuntimeException('Informe um nome válido para a região.');
    if($locationText===''){
        $locationText=implode(', ',array_values(array_filter([$name,$city,$state],static fn($v)=>trim((string)$v)!=='')));
    }
    if(mb_strlen($locationText)<2||mb_strlen($locationText)>255) throw new RuntimeException('Informe uma localização válida.');
    $radiusKm=max(2,min(30,$radiusKm));$priority=max(1,min(5,$priority));$notes=mb_substr(trim($notes),0,500);
    $db=adm_db();
    if($id>0){
        $st=$db->prepare("UPDATE prospector_strategy_regions SET name=?,location_text=?,city=?,state=?,radius_km=?,priority=?,active=?,notes=?,updated_at=NOW() WHERE id=?");
        $st->execute([$name,$locationText,$city!==''?$city:null,$state!==''?$state:null,$radiusKm,$priority,$active?1:0,$notes!==''?$notes:null,$id]);
        if($st->rowCount()===0){
            $exists=$db->prepare("SELECT id FROM prospector_strategy_regions WHERE id=? LIMIT 1");$exists->execute([$id]);
            if(!$exists->fetchColumn()) throw new RuntimeException('Região não encontrada.');
        }
    }else{
        $st=$db->prepare("INSERT INTO prospector_strategy_regions(name,location_text,city,state,radius_km,priority,active,notes,created_at,updated_at)
            VALUES(?,?,?,?,?,?,?,?,NOW(),NOW())");
        $st->execute([$name,$locationText,$city!==''?$city:null,$state!==''?$state:null,$radiusKm,$priority,$active?1:0,$notes!==''?$notes:null]);
        $id=(int)$db->lastInsertId();
    }
    adm_audit('prospector_strategy_region_saved','prospector_strategy_region',(string)$id,[
        'name'=>$name,'location'=>$locationText,'radius_km'=>$radiusKm,'priority'=>$priority,'active'=>$active
    ]);
    return adm_prospector_strategy_snapshot();
}

function adm_prospector_strategy_toggle(string $kind,int $id,bool $active): array
{
    if($id<=0) throw new RuntimeException('Item inválido.');
    $table=$kind==='niche'?'prospector_strategy_niches':($kind==='region'?'prospector_strategy_regions':'');
    if($table===''||!adm_table_exists($table)) throw new RuntimeException('Tipo de estratégia inválido.');
    $st=adm_db()->prepare("UPDATE ".$table." SET active=?,updated_at=NOW() WHERE id=?");
    $st->execute([$active?1:0,$id]);
    adm_audit('prospector_strategy_toggled',$kind==='niche'?'prospector_strategy_niche':'prospector_strategy_region',(string)$id,['active'=>$active]);
    return adm_prospector_strategy_snapshot();
}

function adm_prospector_search_existing_count(array $results,int $excludeRunId=0): int
{
    if(!$results) return 0;
    $known=[];
    if(adm_table_exists('prospector_search_run_results')){
        $sql="SELECT DISTINCT source,source_type,source_id FROM prospector_search_run_results";
        $args=[];
        if($excludeRunId>0){$sql.=" WHERE search_run_id<>?";$args[]=$excludeRunId;}
        $st=adm_db()->prepare($sql);$st->execute($args);
        foreach($st->fetchAll()?:[] as $row){
            $known[(string)$row['source'].':'.(string)$row['source_type'].':'.(string)$row['source_id']]=true;
        }
    }elseif(adm_table_exists('prospector_leads')){
        foreach(adm_db()->query("SELECT source,source_type,source_id FROM prospector_leads")->fetchAll()?:[] as $row){
            $known[(string)$row['source'].':'.(string)$row['source_type'].':'.(string)$row['source_id']]=true;
        }
    }
    $count=0;
    foreach($results as $company){
        if(!is_array($company)) continue;
        $key=(string)($company['source']??'osm').':'.(string)($company['source_type']??'').':'.(string)($company['source_id']??'');
        if(isset($known[$key])) $count++;
    }
    return $count;
}

function adm_prospector_search_run_store_results(int $runId,array $results): void
{
    if($runId<=0||!adm_table_exists('prospector_search_run_results')) return;
    $db=adm_db();
    $db->prepare("DELETE FROM prospector_search_run_results WHERE search_run_id=?")->execute([$runId]);
    if(!$results) return;
    $ins=$db->prepare("INSERT IGNORE INTO prospector_search_run_results(
        search_run_id,source,source_type,source_id,name,category,phone,website,snapshot_json,created_at
      ) VALUES(?,?,?,?,?,?,?,?,?,NOW())");
    foreach($results as $company){
        if(!is_array($company)) continue;
        $source=trim((string)($company['source']??'osm'));
        $type=trim((string)($company['source_type']??''));
        $sourceId=trim((string)($company['source_id']??''));
        $name=trim((string)($company['name']??''));
        if($source===''||$type===''||$sourceId===''||$name==='') continue;
        $snapshot=[
            'address'=>(string)($company['address']??''),
            'city'=>(string)($company['city']??''),
            'state'=>(string)($company['state']??''),
            'lat'=>(float)($company['lat']??0),
            'lng'=>(float)($company['lng']??0),
            'email'=>(string)($company['email']??''),
            'score'=>(int)($company['score']??0),
        ];
        $ins->execute([
            $runId,mb_substr($source,0,30),mb_substr($type,0,30),mb_substr($sourceId,0,120),
            mb_substr($name,0,255),mb_substr((string)($company['category']??''),0,190),
            mb_substr((string)($company['phone']??''),0,100),mb_substr((string)($company['website']??''),0,500),
            json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}'
        ]);
    }
}

function adm_prospector_search_run_record(array $payload,int $nicheId=0,int $regionId=0,bool $cacheHit=false): int
{
    if(!adm_table_exists('prospector_search_runs')) return 0;
    $results=is_array($payload['results']??null)?$payload['results']:[];
    $total=count($results);
    $existing=adm_prospector_search_existing_count($results);
    $source=mb_substr(trim((string)($payload['source']??'')),0,120);
    $enrichmentStatus=(string)($payload['enrichment']['status']??'');
    $runStatus=in_array($enrichmentStatus,['queued','running'],true)?'enriching':'done';
    $metadata=[
        'search_id'=>(int)($payload['search_id']??0),
        'search_terms'=>array_values((array)($payload['search_terms']??[])),
        'discovery_engine'=>(string)($payload['discovery_engine']??''),
        'source_diagnostic'=>(array)($payload['source_diagnostic']??[]),
        'degraded'=>!empty($payload['degraded']),
        'notice'=>(string)($payload['notice']??''),
        'enrichment'=>(array)($payload['enrichment']??[]),
    ];
    $json=json_encode($metadata,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $st=adm_db()->prepare("INSERT INTO prospector_search_runs(
        search_id,niche_id,region_id,segment,location_text,radius_km,source,cache_hit,status,
        result_count,new_count,existing_count,saved_count,metadata_json,started_at,completed_at,created_by,created_at,updated_at
      ) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW(),?,NOW(),NOW())");
    $st->execute([
        (int)($payload['search_id']??0)?:null,$nicheId?:null,$regionId?:null,
        (string)($payload['segment']??''),(string)($payload['location']??''),(int)($payload['radius_km']??20),
        $source!==''?$source:null,$cacheHit?1:0,$runStatus,$total,max(0,$total-$existing),$existing,0,
        $json?:'{}',(int)(adm_user()['id']??0)?:null
    ]);
    $runId=(int)adm_db()->lastInsertId();
    adm_prospector_search_run_store_results($runId,$results);
    return $runId;
}

function adm_prospector_search_run_update(int $runId,array $payload): void
{
    if($runId<=0||!adm_table_exists('prospector_search_runs')) return;
    $results=is_array($payload['results']??null)?$payload['results']:[];
    $total=count($results);$existing=adm_prospector_search_existing_count($results,$runId);
    $metadata=[
        'search_id'=>(int)($payload['search_id']??0),
        'degraded'=>!empty($payload['degraded']),
        'notice'=>(string)($payload['notice']??''),
        'enrichment'=>(array)($payload['enrichment']??[]),
    ];
    $json=json_encode($metadata,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    adm_db()->prepare("UPDATE prospector_search_runs SET
        source=?,status='done',result_count=?,new_count=?,existing_count=?,metadata_json=?,completed_at=NOW(),updated_at=NOW()
        WHERE id=?")->execute([
            mb_substr((string)($payload['source']??''),0,120),$total,max(0,$total-$existing),$existing,$json?:'{}',$runId
        ]);
    adm_prospector_search_run_store_results($runId,$results);
}

function adm_prospector_search_run_fail(int $runId,string $message): void
{
    if($runId<=0||!adm_table_exists('prospector_search_runs')) return;
    adm_db()->prepare("UPDATE prospector_search_runs SET status='failed',
        metadata_json=?,completed_at=NOW(),updated_at=NOW() WHERE id=?")->execute([
        json_encode(['error'=>mb_substr($message,0,1000)],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}',
        $runId
    ]);
}

function adm_prospector_search_run_link_lead(int $runId,int $leadId): void
{
    if($runId<=0||$leadId<=0||!adm_table_exists('prospector_search_run_leads')||!adm_table_exists('prospector_search_runs')) return;
    $st=adm_db()->prepare("INSERT IGNORE INTO prospector_search_run_leads(search_run_id,lead_id,created_at) VALUES(?,?,NOW())");
    $st->execute([$runId,$leadId]);
    if($st->rowCount()>0){
        adm_db()->prepare("UPDATE prospector_search_runs SET saved_count=saved_count+1,updated_at=NOW() WHERE id=?")->execute([$runId]);
    }
}

function adm_prospector_search_run_row(int $runId): ?array
{
    if($runId<=0||!adm_table_exists('prospector_search_runs')) return null;
    $st=adm_db()->prepare("SELECT r.*,n.name niche_name,g.name region_name
        FROM prospector_search_runs r
        LEFT JOIN prospector_strategy_niches n ON n.id=r.niche_id
        LEFT JOIN prospector_strategy_regions g ON g.id=r.region_id
        WHERE r.id=? LIMIT 1");
    $st->execute([$runId]);$row=$st->fetch();
    return $row?:null;
}

function adm_prospector_search_runs_total(): int
{
    if(!adm_table_exists('prospector_search_runs')) return 0;
    try{return (int)adm_db()->query("SELECT COUNT(*) FROM prospector_search_runs")->fetchColumn();}
    catch(Throwable){return 0;}
}

function adm_prospector_search_runs_recent(int $limit=24): array
{
    if(!adm_table_exists('prospector_search_runs')) return [];
    $limit=max(1,min(100,$limit));
    return adm_db()->query("SELECT r.*,n.name niche_name,g.name region_name
        FROM prospector_search_runs r
        LEFT JOIN prospector_strategy_niches n ON n.id=r.niche_id
        LEFT JOIN prospector_strategy_regions g ON g.id=r.region_id
        ORDER BY r.id DESC LIMIT ".$limit)->fetchAll()?:[];
}

function adm_prospector_recent_searches(int $limit=12): array
{
    if(!adm_table_exists('prospector_searches')) return [];
    $limit=max(1,min(30,$limit));
    $rows=adm_db()->query("SELECT id,segment,location_text,radius_km,result_count,fetched_at,updated_at
        FROM prospector_searches
        ORDER BY COALESCE(updated_at,fetched_at) DESC,id DESC
        LIMIT ".$limit)->fetchAll()?:[];

    $out=[];
    foreach($rows as $row){
        $segment=trim((string)($row['segment']??''));
        $location=trim((string)($row['location_text']??''));
        if($segment===''||$location==='') continue;
        $out[]=[
            'id'=>(int)($row['id']??0),
            'segment'=>$segment,
            'location'=>$location,
            'radius_km'=>max(2,min(30,(int)($row['radius_km']??20))),
            'result_count'=>(int)($row['result_count']??0),
            'searched_at'=>(string)(($row['updated_at']??'') ?: ($row['fetched_at']??'')),
        ];
    }
    return $out;
}

function adm_prospector_positive_history(int $limit=24): array
{
    $limit=max(1,min(60,$limit));
    $out=[];$seen=[];

    if(adm_table_exists('prospector_searches')){
        $rows=adm_db()->query("SELECT id,segment,location_text,radius_km,result_count,payload_json,fetched_at,updated_at
            FROM prospector_searches
            WHERE result_count>0
            ORDER BY result_count DESC,COALESCE(updated_at,fetched_at) DESC,id DESC
            LIMIT ".$limit)->fetchAll()?:[];

        foreach($rows as $row){
            $payload=json_decode((string)($row['payload_json']??''),true);
            if(!is_array($payload)) $payload=[];
            $enrichment=is_array($payload['enrichment']??null)?$payload['enrichment']:[];
            $source=trim((string)($payload['source']??''));
            $release=trim((string)($enrichment['release']??''));
            $requestId=trim((string)($enrichment['request_id']??''));
            $remoteStatus='';$remoteResults=0;$runId=0;
            if($requestId!==''&&adm_table_exists('prospector_remote_searches')){
                try{
                    $st=adm_db()->prepare("SELECT status,result_count,run_id FROM prospector_remote_searches WHERE request_id=? LIMIT 1");
                    $st->execute([$requestId]);
                    if($remote=$st->fetch()){
                        $remoteStatus=(string)($remote['status']??'');
                        $remoteResults=(int)($remote['result_count']??0);
                        $runId=(int)($remote['run_id']??0);
                    }
                }catch(Throwable){}
            }
            $key='cache:'.(int)($row['id']??0);
            $seen[$key]=true;
            $out[]=[
                'id'=>(int)($row['id']??0),
                'segment'=>(string)($row['segment']??''),
                'location'=>(string)($row['location_text']??''),
                'radius_km'=>(int)($row['radius_km']??0),
                'result_count'=>(int)($row['result_count']??0),
                'source'=>$source!==''?$source:'Fonte não registrada',
                'release'=>$release,
                'request_id'=>$requestId,
                'remote_status'=>$remoteStatus,
                'remote_results'=>$remoteResults,
                'run_id'=>$runId,
                'searched_at'=>(string)(($row['updated_at']??'') ?: ($row['fetched_at']??'')),
                'discovery_engine'=>(string)($payload['discovery_engine']??''),
                'origin'=>'cache',
            ];
        }
    }

    // Audit log is append-only and can recover successful searches later overwritten in prospector_searches.
    if(adm_table_exists('audit_logs')){
        try{
            $rows=adm_db()->query("SELECT id,action,entity_id,meta_json,created_at
                FROM audit_logs
                WHERE action IN ('prospector_search','prospector_overture_completed')
                ORDER BY id DESC
                LIMIT 800")->fetchAll()?:[];

            foreach($rows as $row){
                $meta=json_decode((string)($row['meta_json']??''),true);
                if(!is_array($meta)) continue;
                $count=0;$source='';$segment='';$location='';$radius=0;$release='';$runId=0;$requestId='';
                if((string)$row['action']==='prospector_search'){
                    $count=(int)($meta['results']??0);
                    if($count<=0) continue;
                    $source=(string)($meta['source']??'prospector_search');
                    $segment=(string)($meta['segment']??'');
                    $location=(string)($meta['location']??'');
                    $radius=(int)($meta['radius_km']??0);
                }else{
                    $count=(int)($meta['results']??0);
                    if($count<=0) continue;
                    $source='Overture Places';
                    $release=(string)($meta['release']??'');
                    $requestId=(string)($row['entity_id']??'');
                    if($requestId!==''&&adm_table_exists('prospector_remote_searches')){
                        try{
                            $st=adm_db()->prepare("SELECT segment,location_text,radius_km,run_id FROM prospector_remote_searches WHERE request_id=? LIMIT 1");
                            $st->execute([$requestId]);
                            if($remote=$st->fetch()){
                                $segment=(string)($remote['segment']??'');
                                $location=(string)($remote['location_text']??'');
                                $radius=(int)($remote['radius_km']??0);
                                $runId=(int)($remote['run_id']??0);
                            }
                        }catch(Throwable){}
                    }
                }
                $key=(string)$row['action'].'|'.$segment.'|'.$location.'|'.$radius.'|'.$count.'|'.substr((string)$row['created_at'],0,16);
                if(isset($seen[$key])) continue;
                $seen[$key]=true;
                $out[]=[
                    'id'=>(int)($row['id']??0),
                    'segment'=>$segment!==''?$segment:'—',
                    'location'=>$location!==''?$location:'—',
                    'radius_km'=>$radius,
                    'result_count'=>$count,
                    'source'=>$source!==''?$source:'Auditoria',
                    'release'=>$release,
                    'request_id'=>$requestId,
                    'remote_status'=>'',
                    'remote_results'=>$count,
                    'run_id'=>$runId,
                    'searched_at'=>(string)($row['created_at']??''),
                    'discovery_engine'=>'audit_log',
                    'origin'=>'audit',
                ];
            }
        }catch(Throwable $e){
            adm_log('PROSPECTOR_POSITIVE_HISTORY_AUDIT_ERROR',['error'=>$e->getMessage()]);
        }
    }

    usort($out,static function(array $a,array $b): int{
        $count=((int)$b['result_count'])<=>((int)$a['result_count']);
        if($count!==0) return $count;
        return strcmp((string)$b['searched_at'],(string)$a['searched_at']);
    });
    return array_slice($out,0,$limit);
}

function adm_prospector_search_payload_by_id(int $searchId): array
{
    if($searchId<=0||!adm_table_exists('prospector_searches')) throw new RuntimeException('Busca histórica inválida.');
    $st=adm_db()->prepare("SELECT id,payload_json,result_count FROM prospector_searches WHERE id=? LIMIT 1");
    $st->execute([$searchId]);
    $row=$st->fetch();
    if(!$row) throw new RuntimeException('Busca histórica não encontrada.');
    $payload=json_decode((string)($row['payload_json']??''),true);
    if(!is_array($payload)) throw new RuntimeException('O resultado histórico não está mais disponível.');
    $payload['search_id']=(int)$row['id'];
    $payload['historical']=true;
    $payload['cached']=true;
    $payload=adm_prospector_attach_saved($payload);
    if(empty($payload['results'])||!is_array($payload['results'])){
        throw new RuntimeException('Esta busca foi registrada, mas a lista de empresas não está mais preservada.');
    }
    return $payload;
}

function adm_prospector_saved(int $limit=80): array
{
    if(!adm_table_exists('prospector_leads')) return [];
    $limit=max(1,min(200,$limit));
    $rows=adm_db()->query('SELECT * FROM prospector_leads ORDER BY FIELD(status,"won","proposal","replied","contacted","prospected","qualified","analyzing","new","discarded"),score DESC,updated_at DESC LIMIT '.$limit)->fetchAll()?:[];
    return array_map('adm_prospector_public_lead',$rows);
}

function adm_prospector_stats(): array
{
    $base=['total'=>0,'qualified'=>0,'prospected'=>0,'contacted'=>0,'replied'=>0,'meeting'=>0,'proposal'=>0,'won'=>0,'lost'=>0,'discarded'=>0];
    if(!adm_table_exists('prospector_leads')) return $base;
    $row=adm_db()->query("SELECT
        COUNT(*) total,
        SUM(status IN ('qualified','prospected','contacted','replied','meeting','proposal','won')) qualified,
        SUM(status IN ('prospected','contacted','replied','meeting','proposal','won')) prospected,
        SUM(status IN ('contacted','replied','meeting','proposal','won')) contacted,
        SUM(status IN ('replied','meeting','proposal','won')) replied,
        SUM(status IN ('meeting','proposal','won')) meeting,
        SUM(status IN ('proposal','won')) proposal,
        SUM(status='won') won,
        SUM(status='lost') lost,
        SUM(status='discarded') discarded
        FROM prospector_leads")->fetch();
    if(!$row) return $base;
    foreach($base as $k=>$v)$base[$k]=(int)($row[$k]??0);
    return $base;
}

require_once __DIR__.'/prospector_autopilot.php';

function adm_view_prospector(): void
{
    $saved=adm_prospector_saved(100);
    $stats=adm_prospector_stats();
    $history=adm_prospector_recent_searches(12);
    $positiveHistory=adm_prospector_positive_history(24);
    $strategy=adm_prospector_strategy_snapshot();
    $searchRuns=adm_prospector_search_runs_recent(30);
    $searchRunTotal=adm_prospector_search_runs_total();
    $autopilot=adm_prospector_autopilot_summary();
    $localWebBudget=adm_prospector_local_web_budget_status();
    $hunterEnabled=!empty($autopilot['enabled']);
    $deliveryGate=function_exists('adm_prospector_guardian_delivery_gate')
        ?adm_prospector_guardian_delivery_gate():['allowed'=>false];
    $outboundAllowed=(bool)adm_setting('prospector_pipeline_outreach_enabled',false) && !empty($deliveryGate['allowed']);
    $portfolio=adm_prospector_contact_portfolio(120);
    $portfolioStatusLabels=[
      'new'=>'Novo','analyzing'=>'Analisado','qualified'=>'Pronto para abordagem','prospected'=>'Abordagem iniciada',
      'contacted'=>'Abordado','replied'=>'Respondeu','meeting'=>'Reunião','proposal'=>'Proposta','won'=>'Cliente','lost'=>'Perdido','discarded'=>'Descartado'
    ];
    $bootstrap=json_encode(['saved'=>$saved,'stats'=>$stats,'history'=>$history,'strategy'=>$strategy,'search_runs'=>$searchRuns,'search_run_total'=>$searchRunTotal,'autopilot'=>$autopilot],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
    if($bootstrap===false)$bootstrap='{"saved":[],"stats":{},"history":[],"strategy":{"niches":[],"regions":[],"counts":{}},"search_runs":[],"search_run_total":0}';
    ?>
    <link rel="stylesheet" href="https://unpkg.com/maplibre-gl@6.14.0/dist/maplibre-gl.css">
    <link rel="stylesheet" href="<?=adm_e(adm_asset('prospector.css'))?>">
    <div class="prospector-shell" data-prospector-app data-endpoint="/admin/api/prospector.php" data-csrf="<?=adm_e(adm_csrf())?>">
      <section class="prospector-hero">
        <div>
          <span class="eyebrow">COTATIVA · COMERCIAL</span>
          <h2>Agente Caçador</h2>
          <p>Pesquise empresas por nicho e região, acompanhe as fontes públicas e alimente os próximos agentes do fluxo comercial.</p>
        </div>
        <div class="prospector-free"><b>R$ 0</b><span>OSM + Overture Places + OpenFreeMap</span><small>Busca manual + automática · OSM + Overture</small></div>
      </section>

      <?php adm_prospector_pipeline_nav('prospector-hunter'); ?>
      <?php require_once __DIR__.'/prospector_flow_health.php'; adm_prospector_flow_health_panel($strategy); ?>
      <section class="prospector-kpis" data-prospector-stats>
        <article><span>Oportunidades salvas</span><strong data-stat="total"><?=number_format($stats['total'],0,',','.')?></strong><small>carteira atual</small></article>
        <article><span>Qualificadas</span><strong data-stat="qualified"><?=number_format($stats['qualified'],0,',','.')?></strong><small>com potencial comercial</small></article>
        <article><span>Prospectadas</span><strong data-stat="prospected"><?=number_format($stats['prospected'],0,',','.')?></strong><small>abordagem comercial iniciada</small></article>
        <article class="good"><span>Viraram clientes</span><strong data-stat="won"><?=number_format($stats['won'],0,',','.')?></strong><small>meta inicial: 5</small></article>
      </section>

      <section class="panel prospector-strategy" data-prospector-strategy>
        <div class="panel-head prospector-strategy-head">
          <div>
            <h2>Onde e o que a Cotativa deve procurar</h2>
            <p>Cadastre os nichos, variações e regiões usados nas buscas automáticas do Caçador.</p>
          </div>
        </div>

        <div class="prospector-strategy-kpis">
          <article><span>Nichos ativos</span><strong data-strategy-count="niches"><?=(int)($strategy['counts']['niches']??0)?></strong><small>cadastro livre</small></article>
          <article><span>Regiões ativas</span><strong data-strategy-count="regions"><?=(int)($strategy['counts']['regions']??0)?></strong><small>cidades, bairros ou áreas</small></article>
          <article class="good"><span>Combinações</span><strong data-strategy-count="combinations"><?=(int)($strategy['counts']['combinations']??0)?></strong><small>nicho × região disponíveis</small></article>
          <article class="<?=$hunterEnabled?'good':''?>"><span>Automação de buscas</span><strong><?=$hunterEnabled?'ATIVA':'PAUSADA'?></strong><small><?=$hunterEnabled?'Caçador habilitado (confira o Worker e as buscas acima)':'Caçador desligado'?> · e-mails <?=$outboundAllowed?'dependem de confirmação e cotas':'com envio automático bloqueado'?></small></article>
        </div>

        <div class="prospector-strategy-grid">
          <section class="prospector-strategy-card">
            <div class="prospector-strategy-card-head">
              <div><span class="eyebrow">NICHOS</span><strong>Produtos e serviços que queremos prospectar</strong></div>
              <button type="button" class="btn ghost" data-strategy-new="niche">+ Novo nicho</button>
            </div>
            <form class="prospector-strategy-form" data-strategy-niche-form>
              <input type="hidden" name="id" value="0">
              <label><span>Nome do nicho *</span><input name="name" maxlength="190" required placeholder="Ex.: Aluguel de máquinas"><small>Digite um nicho para a IA completar ou deixe vazio para ela sugerir um novo olhando sua estratégia.</small></label>
              <label class="wide"><span>Variações / termos</span><textarea name="variations" rows="3" placeholder="A IA pode completar: locação de máquinas, aluguel de equipamentos, locação de equipamentos"></textarea><small>Esses termos alimentam a busca e o worker Overture. Revise antes de salvar.</small></label>
              <label><span>Prioridade</span><select name="priority"><option value="1">1 · Máxima</option><option value="2">2 · Alta</option><option value="3" selected>3 · Normal</option><option value="4">4 · Baixa</option><option value="5">5 · Mínima</option></select></label>
              <label class="prospector-strategy-active"><input type="checkbox" name="active" value="1" checked><span>Ativo</span></label>
              <label class="wide"><span>Observação</span><input name="notes" maxlength="500" placeholder="Opcional"></label>
              <div class="prospector-strategy-ai-note wide" data-strategy-ai-note="niche" hidden></div>
              <div class="prospector-strategy-form-actions wide">
                <button class="btn ai" type="button" data-strategy-ai="niche">✨ IA · Sugerir novo nicho</button>
                <button class="btn primary" type="submit">Salvar nicho</button>
                <button class="btn ghost" type="button" data-strategy-cancel="niche" hidden>Cancelar edição</button>
              </div>
            </form>
            <div class="prospector-strategy-list" data-strategy-niche-list></div>
          </section>

          <section class="prospector-strategy-card">
            <div class="prospector-strategy-card-head">
              <div><span class="eyebrow">REGIÕES</span><strong>Bairros de São Paulo + cadastro manual livre</strong></div>
              <button type="button" class="btn ghost" data-strategy-new="region">+ Nova região</button>
            </div>
            <form class="prospector-strategy-form" data-strategy-region-form>
              <input type="hidden" name="id" value="0">
              <label><span>Nome *</span><input name="name" maxlength="190" required placeholder="Ex.: Lapa"><small>Digite um bairro para a IA completar ou deixe vazio para ela sugerir uma área ainda não cadastrada.</small></label>
              <label><span>Consulta de localização *</span><input name="location_text" maxlength="255" required placeholder="Ex.: Lapa, São Paulo, SP"><small>A IA padroniza a localização e sugere o raio de busca.</small></label>
              <label><span>Cidade</span><input name="city" maxlength="190" value="São Paulo" placeholder="São Paulo"></label>
              <label><span>Estado</span><input name="state" maxlength="100" value="SP" placeholder="SP"></label>
              <label><span>Raio padrão</span><select name="radius_km"><option value="2">2 km</option><option value="5">5 km</option><option value="10" selected>10 km</option><option value="15">15 km</option><option value="20">20 km</option><option value="30">30 km</option></select></label>
              <label><span>Prioridade</span><select name="priority"><option value="1">1 · Máxima</option><option value="2">2 · Alta</option><option value="3" selected>3 · Normal</option><option value="4">4 · Baixa</option><option value="5">5 · Mínima</option></select></label>
              <label class="prospector-strategy-active"><input type="checkbox" name="active" value="1" checked><span>Ativa</span></label>
              <label class="wide"><span>Observação</span><input name="notes" maxlength="500" placeholder="Opcional"></label>
              <div class="prospector-strategy-ai-note wide" data-strategy-ai-note="region" hidden></div>
              <div class="prospector-strategy-form-actions wide">
                <button class="btn ai" type="button" data-strategy-ai="region">✨ IA · Sugerir novo bairro</button>
                <button class="btn primary" type="submit">Salvar região</button>
                <button class="btn ghost" type="button" data-strategy-cancel="region" hidden>Cancelar edição</button>
              </div>
            </form>
            <div class="prospector-strategy-list" data-strategy-region-list></div>
          </section>
        </div>
      </section>

      <section class="panel prospector-search-panel">
        <div class="prospector-search-strategy">
          <div><span class="eyebrow">BUSCA MANUAL / TESTE P1</span><strong>Use seu cadastro ou digite livremente</strong></div>
          <div class="prospector-search-presets">
            <label><span>Nicho cadastrado</span><select name="niche_pick" data-prospector-niche-pick><option value="0">Digitar manualmente</option></select></label>
            <label><span>Região cadastrada</span><select name="region_pick" data-prospector-region-pick><option value="0">Digitar manualmente</option></select></label>
          </div>
        </div>
        <form class="prospector-search-form" data-prospector-search>
          <input type="hidden" name="niche_id" value="0">
          <input type="hidden" name="region_id" value="0">
          <label><span>Segmento</span><input name="segment" type="search" placeholder="Ex.: Aquecedores" autocomplete="off" required></label>
          <label><span>Cidade, bairro ou região</span><input name="location" type="search" placeholder="Ex.: Cotia, SP" autocomplete="off" required></label>
          <label><span>Raio</span><select name="radius_km"><option value="2">2 km</option><option value="5">5 km</option><option value="10">10 km</option><option value="15">15 km</option><option value="20" selected>20 km</option><option value="30">30 km</option></select></label>
          <button class="btn primary" type="submit" data-prospector-submit>Buscar empresas</button>
        </form>
        <div class="prospector-search-note"><span class="status-dot"></span><span data-prospector-message>Pronto para buscar. Os resultados são armazenados em cache para economizar as fontes gratuitas.</span></div>
        <div class="prospector-history" data-prospector-history <?=empty($history)?'hidden':''?>>
          <div class="prospector-history-head">
            <div><span class="eyebrow">BUSCAS RECENTES</span><strong>Pesquisar novamente com 1 clique</strong></div>
            <small>O histórico reutiliza segmento, região e raio.</small>
          </div>
          <div class="prospector-history-chips" data-prospector-history-chips></div>
        </div>
      </section>

      <details class="panel prospector-run-history" data-prospector-run-history-panel>
        <summary class="prospector-run-summary">
          <div class="prospector-run-summary-copy">
            <span class="eyebrow">MEMÓRIA DE PESQUISA</span>
            <strong>Execuções registradas</strong>
          </div>
          <div class="prospector-run-summary-right">
            <span class="pill" data-run-history-count><?=$searchRunTotal?> execuções</span>
            <span class="prospector-run-chevron" aria-hidden="true">›</span>
          </div>
        </summary>
        <div class="prospector-run-history-body">
          <p>Cada rodada fica salva, inclusive quando usa cache. Abra somente quando quiser consultar o histórico.</p>
          <div class="prospector-run-history-list" data-prospector-run-history></div>
        </div>
      </details>

      <section class="prospector-workspace">
        <div class="panel prospector-results-panel">
          <div class="panel-head">
            <div><span class="eyebrow">EMPRESAS</span><h2 data-prospector-result-title>Resultados da busca</h2></div>
            <select data-prospector-filter aria-label="Filtrar empresas">
              <option value="relevant">Compatíveis com o nicho</option>
              <option value="review">Precisam de revisão</option>
              <option value="off_topic">Fora do nicho</option>
              <option value="all">Todas (sem filtro)</option>
              <option value="phone">Com telefone</option>
              <option value="website">Com site</option>
              <option value="no_website">Sem site</option>
              <option value="hot">Oportunidades quentes</option>
              <option value="analyzed">Já analisadas</option>
              <option value="unsaved">Ainda não salvas</option>
            </select>
          </div>
          <div class="prospector-local-intelligence">
            <div class="prospector-local-intelligence-copy">
              <strong>Codex IA Local · pesquisa por evidências</strong>
              <span>Modelo de decisão próprio, sem API de IA paga. Analisa cadastros públicos e, quando disponível, metadados do site com cache e uma auditoria externa por vez.</span>
              <small data-prospector-local-progress aria-live="polite">Execute uma busca para consultar oportunidades em revisão.</small>
              <details class="prospector-local-advanced">
                <summary>Configurações avançadas · auditorias de sites</summary>
              <div class="prospector-local-budget-control">
                <label for="prospector-local-budget">Auditorias de sites por dia</label>
                <select id="prospector-local-budget" data-prospector-local-budget aria-label="Capacidade diária de auditorias públicas">
                  <?php foreach([30=>'30 · Conservador',60=>'60 · Equilibrado',90=>'90 · Avançado',120=>'120 · Avançado máximo'] as $capacity=>$description): ?>
                    <option value="<?=intval($capacity)?>" <?=$localWebBudget['limit']===$capacity?'selected':''?>><?=adm_e($description)?></option>
                  <?php endforeach; ?>
                </select>
                <button type="button" class="btn ghost" data-prospector-local-budget-save>Salvar limite</button>
              </div>
              <small class="prospector-local-budget-status" data-prospector-local-budget-status>
                <?=intval($localWebBudget['used'])?> / <?=intval($localWebBudget['limit'])?> auditorias usadas hoje.
                <strong>Limite operacional da Cotativa; não é cota garantida do provedor.</strong>
              </small>
              </details>
            </div>
            <button type="button" class="btn ai" data-prospector-local-run disabled
              title="Analisa até 120 pendências por clique, com cache, uma auditoria externa por requisição e limite diário ajustável. Não envia e-mails.">
              Analisar pendências
            </button>
          </div>
          <p class="muted"><a href="<?=adm_e(adm_url('prospector-screening'))?>">Abrir Peneira Inteligente</a> · As empresas encontradas passam pela triagem automática antes do diagnóstico. Nenhum envio é iniciado nesta tela.</p>
          <div class="prospector-results-empty" data-prospector-empty>
            <b>Faça a primeira busca</b>
            <span>Escolha um segmento, uma região e o raio. As empresas encontradas aparecerão aqui e no mapa.</span>
          </div>
          <div class="prospector-results" data-prospector-results></div>
        </div>

        <div class="panel prospector-map-panel">
          <div class="prospector-map-head"><div><span class="eyebrow">MAPA COMERCIAL</span><strong data-prospector-map-label>São Paulo · aguardando busca</strong></div><span class="pill on">OpenFreeMap</span></div>
          <div class="prospector-map" id="prospector-map"><div class="prospector-map-loading">Carregando mapa…</div></div>
          <div class="prospector-map-foot">Empresas: OpenStreetMap + Overture Places · mapa OpenFreeMap. A busca não dispara crawl. Ao usar “Analisar com IA”, o Prospector faz primeiro uma auditoria leve e decide se vale aprofundar, reaproveitar cache ou preservar o crawler.</div>
        </div>
      </section>

      <section class="panel prospector-pipeline">
        <div class="panel-head">
          <div><span class="eyebrow">CARTEIRA COMERCIAL</span><h2>Oportunidades salvas</h2></div>
          <span class="pill">Exibindo <?=count($saved)?> de <?=number_format((int)$stats['total'],0,',','.')?> oportunidades</span>
        </div>
        <div class="prospector-saved" data-prospector-saved></div>
      </section>

      <section class="panel prospector-next">
        <div><span class="eyebrow">INTELIGÊNCIA COMERCIAL + TÉCNICA</span><h2>Profundidade inteligente por oportunidade</h2><p>“Analisar com IA” continua sob seu controle, mas o Site Intelligence agora usa uma política determinística: reaproveita diagnóstico recente primeiro, evita duplicar scan em andamento e só consome um novo runner quando Score Cotativa + auditoria leve + gaps técnicos justificam o aprofundamento. Se a Cotativa decidir aguardar, você ainda pode usar “Aprofundar agora”.</p></div>
        <div class="prospector-next-actions"><span class="pill on">Cache primeiro</span><span class="pill">Crawler preservado</span><span class="pill">Override manual</span></div>
      </section>
    </div>
    <script type="application/json" id="prospector-bootstrap"><?=$bootstrap?></script>
    <script type="module" src="<?=adm_e(adm_asset('prospector.js'))?>"></script>
    <?php
}
