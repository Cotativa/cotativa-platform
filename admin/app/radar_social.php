<?php

declare(strict_types=1);

/**
 * Radar → Social Center distribution.
 * Creates channel-adapted drafts linked to the source article.
 * Automatic external publication stays gated by media compatibility and settings.
 */

function adm_radar_social_workspace_id(): int
{
    $st=adm_db()->prepare("SELECT id FROM social_workspaces WHERE slug='cotativa' AND active=1 LIMIT 1");
    $st->execute();
    return (int)$st->fetchColumn();
}

function adm_radar_social_absolute_url(string $path): string
{
    $path=trim($path);
    if($path==='') return '';
    if(preg_match('#^https?://#i',$path)) return $path;
    $site=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/');
    return $site.'/'.ltrim($path,'/');
}

function adm_radar_social_media_is_publishable(string $url): bool
{
    $path=(string)(parse_url($url,PHP_URL_PATH)?:'');
    return (bool)preg_match('/\.(?:jpe?g|png|webp)$/i',$path);
}


function adm_radar_social_font_cache(string $file): string
{
    $allowed=['Montserrat-Regular.ttf','Montserrat-SemiBold.ttf'];
    if(!in_array($file,$allowed,true)) return '';

    $dir=COTATIVA_ROOT.'/storage/cache/social-fonts';
    $target=$dir.'/'.$file;
    if(is_file($target)&&is_readable($target)&&filesize($target)>50000) return $target;

    if(!function_exists('curl_init')) return '';
    if(!is_dir($dir)&&!@mkdir($dir,0755,true)&&!is_dir($dir)) return '';
    if(!is_writable($dir)) return '';

    $url='https://raw.githubusercontent.com/JulietaUla/Montserrat/master/fonts/ttf/'.rawurlencode($file);
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_FOLLOWLOCATION=>true,
        CURLOPT_MAXREDIRS=>3,
        CURLOPT_CONNECTTIMEOUT=>8,
        CURLOPT_TIMEOUT=>25,
        CURLOPT_HTTPHEADER=>['User-Agent: Cotativa-Social-Art/'.COTATIVA_ADMIN_VERSION],
    ]);
    $body=curl_exec($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    if(!is_string($body)||$code<200||$code>=300||strlen($body)<50000) return '';

    $sig=substr($body,0,4);
    if(!in_array($sig,["\x00\x01\x00\x00",'OTTO','true'],true)) return '';

    $tmp=$target.'.tmp-'.bin2hex(random_bytes(4));
    if(@file_put_contents($tmp,$body,LOCK_EX)===false) return '';
    @chmod($tmp,0644);
    if(!@rename($tmp,$target)){@unlink($tmp);return '';}
    return is_file($target)&&is_readable($target)?$target:'';
}

function adm_radar_social_font(bool $bold=false): string
{
    $project=$bold
        ? COTATIVA_ROOT.'/assets/fonts/montserrat/Montserrat-SemiBold.ttf'
        : COTATIVA_ROOT.'/assets/fonts/montserrat/Montserrat-Regular.ttf';
    if(is_file($project)&&is_readable($project)) return $project;

    static $cached=[];
    $key=$bold?'semibold':'regular';
    if(!array_key_exists($key,$cached)){
        $cached[$key]=adm_radar_social_font_cache($bold?'Montserrat-SemiBold.ttf':'Montserrat-Regular.ttf');
    }
    if((string)$cached[$key]!==''&&is_readable((string)$cached[$key])) return (string)$cached[$key];

    $candidates=$bold?[
        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/truetype/liberation2/LiberationSans-Bold.ttf',
        '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
        '/usr/share/fonts/liberation/LiberationSans-Bold.ttf',
        '/usr/share/fonts/google-noto/NotoSans-Bold.ttf',
        '/usr/share/fonts/noto/NotoSans-Bold.ttf',
        '/usr/local/share/fonts/NotoSans-Bold.ttf',
        '/usr/local/share/fonts/DejaVuSans-Bold.ttf',
        '/usr/local/cpanel/3rdparty/share/fonts/DejaVuSans-Bold.ttf',
    ]:[
        '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        '/usr/share/fonts/dejavu/DejaVuSans.ttf',
        '/usr/share/fonts/truetype/liberation2/LiberationSans-Regular.ttf',
        '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
        '/usr/share/fonts/liberation/LiberationSans-Regular.ttf',
        '/usr/share/fonts/google-noto/NotoSans-Regular.ttf',
        '/usr/share/fonts/noto/NotoSans-Regular.ttf',
        '/usr/local/share/fonts/NotoSans-Regular.ttf',
        '/usr/local/share/fonts/DejaVuSans.ttf',
        '/usr/local/cpanel/3rdparty/share/fonts/DejaVuSans.ttf',
    ];
    foreach($candidates as $file) if(is_file($file)&&is_readable($file)) return $file;
    return '';
}

function adm_radar_social_rounded_rect($im,int $x1,int $y1,int $x2,int $y2,int $radius,int $color): void
{
    $radius=max(2,min($radius,(int)(($x2-$x1)/2),(int)(($y2-$y1)/2)));
    imagefilledrectangle($im,$x1+$radius,$y1,$x2-$radius,$y2,$color);
    imagefilledrectangle($im,$x1,$y1+$radius,$x2,$y2-$radius,$color);
    imagefilledellipse($im,$x1+$radius,$y1+$radius,$radius*2,$radius*2,$color);
    imagefilledellipse($im,$x2-$radius,$y1+$radius,$radius*2,$radius*2,$color);
    imagefilledellipse($im,$x1+$radius,$y2-$radius,$radius*2,$radius*2,$color);
    imagefilledellipse($im,$x2-$radius,$y2-$radius,$radius*2,$radius*2,$color);
}

function adm_radar_social_ascii(string $text): string
{
    if(function_exists('iconv')){
        $x=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$text);
        if(is_string($x)&&$x!=='') return $x;
    }
    return preg_replace('/[^\x20-\x7E]/','',$text)??$text;
}

function adm_radar_social_wrap(string $text,int $max=24,int $lines=5): array
{
    $words=preg_split('/\s+/u',trim($text))?:[];
    $out=[];$line='';
    foreach($words as $word){
        $test=trim($line.' '.$word);
        if(mb_strlen($test)>$max && $line!==''){
            $out[]=$line;$line=$word;
            if(count($out)>=$lines-1) break;
        }else $line=$test;
    }
    if($line!==''&&count($out)<$lines)$out[]=$line;
    return array_slice($out,0,$lines);
}

function adm_radar_social_bitmap_text($im,int $x,int $y,int $scale,int $color,string $text): int
{
    $text=adm_radar_social_ascii($text);
    $font=5;$cw=imagefontwidth($font);$ch=imagefontheight($font);
    $tmpW=max(2,$cw*strlen($text)+4);$tmpH=$ch+4;
    $tmp=imagecreatetruecolor($tmpW,$tmpH);
    $transparent=imagecolorallocate($tmp,0,0,0);
    imagecolortransparent($tmp,$transparent);
    imagefill($tmp,0,0,$transparent);
    $rgb=imagecolorsforindex($im,$color);
    $ink=imagecolorallocate($tmp,(int)$rgb['red'],(int)$rgb['green'],(int)$rgb['blue']);
    imagestring($tmp,$font,2,2,$text,$ink);
    imagecopyresampled($im,$tmp,$x,$y,0,0,$tmpW*$scale,$tmpH*$scale,$tmpW,$tmpH);
    imagedestroy($tmp);
    return $y+$tmpH*$scale;
}

function adm_radar_social_text($im,int $size,int $x,int $y,int $color,string $text,bool $bold=false): int
{
    $font=adm_radar_social_font($bold);
    if($font!=='' && function_exists('imagettftext')){
        imagettftext($im,$size,0,$x,$y,$color,$font,$text);
        return $y+$size+12;
    }
    $scale=max(2,(int)round($size/10));
    return adm_radar_social_bitmap_text($im,$x,$y,$scale,$color,$text)+8;
}

function adm_radar_social_generate_png(string $slug,string $title,string $category,string $description=''): string
{
    if(!function_exists('imagecreatetruecolor')||!function_exists('imagepng')) return '';
    $dir=COTATIVA_ROOT.'/assets/img/radar-social';
    if(!is_dir($dir)&&!@mkdir($dir,0755,true)&&!is_dir($dir)) return '';
    if(!is_writable($dir)) return '';

    $w=1080;$h=1350;
    $im=imagecreatetruecolor($w,$h);
    if(!$im) return '';
    imagealphablending($im,true);
    $navy=imagecolorallocate($im,8,19,30);
    $navy2=imagecolorallocate($im,16,38,55);
    $green=imagecolorallocate($im,103,225,179);
    $greenSoft=imagecolorallocatealpha($im,103,225,179,102);
    $blueSoft=imagecolorallocatealpha($im,94,147,255,112);
    $white=imagecolorallocate($im,248,250,252);
    $muted=imagecolorallocate($im,177,195,207);
    $panel=imagecolorallocatealpha($im,255,255,255,112);
    imagefilledrectangle($im,0,0,$w,$h,$navy);

    for($y=0;$y<$h;$y++){
        $ratio=$y/$h;
        $r=(int)(8+8*$ratio);$g=(int)(19+19*$ratio);$b=(int)(30+25*$ratio);
        $c=imagecolorallocate($im,$r,$g,$b);
        imageline($im,0,$y,$w,$y,$c);
    }

    // Premium visual system: halo + floating product cards.
    imagefilledellipse($im,940,130,520,520,imagecolorallocatealpha($im,103,225,179,116));
    imagefilledellipse($im,900,220,340,340,imagecolorallocatealpha($im,94,147,255,120));
    for($r=390;$r>=150;$r-=80) imageellipse($im,875,225,$r,$r,imagecolorallocatealpha($im,103,225,179,90));
    imagefilledellipse($im,875,225,18,18,$green);

    // Brand rail.
    adm_radar_social_rounded_rect($im,64,60,1016,142,26,$navy2);
    imagefilledrectangle($im,88,84,154,91,$green);
    adm_radar_social_text($im,18,88,124,$green,'RADAR COTATIVA',true);
    $cat=mb_strtoupper(trim($category));
    adm_radar_social_text($im,16,710,124,$muted,$cat,true);

    // Hero title.
    $y=265;
    foreach(adm_radar_social_wrap($title,25,4) as $line){
        $y=adm_radar_social_text($im,52,72,$y,$white,$line,true)+10;
    }
    if($description!==''){
        $y+=18;
        foreach(adm_radar_social_wrap($description,45,3) as $line){
            $y=adm_radar_social_text($im,20,74,$y,$muted,$line,false)+4;
        }
    }

    // Visual "site intelligence" panel instead of empty space.
    $px=72;$py=760;$pw=936;$ph=400;
    adm_radar_social_rounded_rect($im,$px,$py,$px+$pw,$py+$ph,34,$panel);
    adm_radar_social_rounded_rect($im,$px+22,$py+22,$px+$pw-22,$py+80,18,imagecolorallocatealpha($im,8,19,30,40));
    imagefilledellipse($im,$px+58,$py+51,12,12,$green);
    imagefilledellipse($im,$px+82,$py+51,12,12,imagecolorallocate($im,116,145,166));
    imagefilledellipse($im,$px+106,$py+51,12,12,imagecolorallocate($im,74,101,121));

    $cardY=$py+112;
    for($i=0;$i<3;$i++){
        $cx=$px+24+($i*294);
        adm_radar_social_rounded_rect($im,$cx,$cardY,$cx+270,$cardY+220,22,imagecolorallocatealpha($im,8,19,30,52));
        imagefilledrectangle($im,$cx+22,$cardY+28,$cx+92,$cardY+34,$greenSoft);
        imagefilledrectangle($im,$cx+22,$cardY+58,$cx+220,$cardY+68,$white);
        imagefilledrectangle($im,$cx+22,$cardY+83,$cx+192,$cardY+91,$muted);
        imagefilledrectangle($im,$cx+22,$cardY+107,$cx+210,$cardY+115,$muted);
        adm_radar_social_rounded_rect($im,$cx+22,$cardY+158,$cx+128,$cardY+190,14,$green);
    }

    // Footer.
    imagefilledrectangle($im,72,1220,1008,1222,imagecolorallocatealpha($im,255,255,255,104));
    adm_radar_social_text($im,17,72,1285,$muted,'INSIGHT PARA DECISOES DIGITAIS',true);
    adm_radar_social_text($im,20,800,1285,$white,'cotativa.com',true);

    $file=$dir.'/'.$slug.'.png';
    $ok=@imagepng($im,$file,6);
    imagedestroy($im);
    return $ok?'assets/img/radar-social/'.$slug.'.png':'';
}

function adm_radar_social_regenerate_image(string $slug,array &$article): string
{
    $current=trim((string)($article['social_image']??''));
    if($current!=='' && !str_starts_with($current,'assets/img/radar-social/')){
        $absolute=adm_radar_social_absolute_url($current);
        if(adm_radar_social_media_is_publishable($absolute)) return $current;
    }

    $png=adm_radar_social_generate_png(
        $slug,
        trim((string)($article['title']??$slug)),
        trim((string)($article['category']??'Radar Cotativa')),
        trim((string)($article['description']??''))
    );
    if($png==='') return '';

    $article['social_image']=$png;
    $json=json_encode($article,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($json!==false){
        adm_db()->prepare("UPDATE articles SET payload_json=?,content_hash=?,updated_at=NOW() WHERE slug=?")
          ->execute([$json,hash('sha256',$json),$slug]);
    }
    adm_db()->prepare("INSERT INTO radar_content_meta(article_slug,social_image,social_image_status,social_image_format,social_image_generated_at,updated_at,created_at)
      VALUES(?,?,'ready','png',NOW(),NOW(),NOW())
      ON DUPLICATE KEY UPDATE social_image=VALUES(social_image),social_image_status='ready',social_image_format='png',social_image_generated_at=NOW(),updated_at=NOW()")
      ->execute([$slug,$png]);
    return $png;
}

function adm_radar_social_ensure_image(string $slug,array &$article): string
{
    $existing=trim((string)($article['social_image']??''));
    if($existing!=='' && adm_radar_social_media_is_publishable(adm_radar_social_absolute_url($existing))) return $existing;

    foreach(['image','hero_image'] as $key){
        $candidate=trim((string)($article[$key]??''));
        if($candidate!=='' && adm_radar_social_media_is_publishable(adm_radar_social_absolute_url($candidate))){
            $article['social_image']=$candidate;
            return $candidate;
        }
    }

    $png=adm_radar_social_generate_png(
        $slug,
        trim((string)($article['title']??$slug)),
        trim((string)($article['category']??'Radar Cotativa')),
        trim((string)($article['description']??''))
    );
    if($png==='') return '';

    $article['social_image']=$png;
    $json=json_encode($article,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($json!==false){
        adm_db()->prepare("UPDATE articles SET payload_json=?,content_hash=?,updated_at=NOW() WHERE slug=?")
          ->execute([$json,hash('sha256',$json),$slug]);
    }
    adm_db()->prepare("INSERT INTO radar_content_meta(article_slug,social_image,social_image_status,social_image_format,social_image_generated_at,updated_at,created_at)
      VALUES(?,?,'ready','png',NOW(),NOW(),NOW())
      ON DUPLICATE KEY UPDATE social_image=VALUES(social_image),social_image_status='ready',social_image_format='png',social_image_generated_at=NOW(),updated_at=NOW()")
      ->execute([$slug,$png]);
    return $png;
}

function adm_radar_social_repair_draft(string $slug,int $postId,string $mediaUrl): bool
{
    $post=adm_social_post($postId);
    if(!$post || in_array((string)$post['status'],['publishing','published'],true)) return false;
    adm_db()->prepare("UPDATE social_posts SET media_type='image',media_url=?,last_error=NULL,updated_at=NOW() WHERE id=?")
      ->execute([$mediaUrl,$postId]);
    return true;
}

function adm_radar_social_existing_post(string $slug): int
{
    if(!adm_table_exists('social_posts')) return 0;
    try{
        $st=adm_db()->prepare("SELECT id FROM social_posts WHERE source_type='radar' AND source_ref=? ORDER BY id DESC LIMIT 1");
        $st->execute([$slug]);
        return (int)$st->fetchColumn();
    }catch(Throwable){return 0;}
}

function adm_radar_social_brief(array $article,string $slug): string
{
    $url=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/').'/conteudos/'.$slug.'/';
    $title=trim((string)($article['title']??''));
    $desc=trim((string)($article['description']??''));
    $category=trim((string)($article['category']??'Radar Cotativa'));
    $angle=trim((string)($article['social_angle']??''));
    $blocks=[];
    foreach(array_slice((array)($article['content']??[]),0,3) as $b){
        if(!is_array($b)) continue;
        $h=trim((string)($b['h2']??''));$p=trim((string)($b['p']??''));
        if($h!==''||$p!=='') $blocks[]=trim($h.': '.$p);
    }
    return "Fonte: Radar Cotativa\n".
        "Categoria: {$category}\n".
        "Título: {$title}\n".
        "Resumo: {$desc}\n".
        ($angle!==''?"Ângulo social sugerido: {$angle}\n":'').
        ($blocks?"Pontos principais:\n- ".implode("\n- ",$blocks)."\n":'').
        "Link do conteúdo: {$url}\n".
        "Objetivo: levar o empresário ao conteúdo e gerar interesse real, sem clickbait e sem promessas.";
}

function adm_radar_social_autopublish_post(int $workspaceId,int $postId,bool $publishable): array
{
    $enabled=(bool)adm_setting('radar_social_auto_publish',true);
    if(!$enabled) return ['queued'=>0,'status'=>'disabled'];
    if(!$publishable) return ['queued'=>0,'status'=>'waiting_media'];

    $channels=function_exists('adm_social_connected_meta_channels')
        ?adm_social_connected_meta_channels($workspaceId)
        :[];
    if(!$channels) return ['queued'=>0,'status'=>'channels_missing'];

    try{
        $queued=adm_social_autopilot_queue_publish($workspaceId,$postId,$channels);
        return [
            'queued'=>1,
            'status'=>!empty($queued['immediate'])?'publish_now':'scheduled',
            'job_id'=>(int)($queued['job_id']??0),
            'scheduled_at'=>(string)($queued['scheduled_at']??''),
            'quality_score'=>(int)($queued['quality_score']??0),
        ];
    }catch(Throwable $e){
        adm_audit('radar_social_autopublish_waiting','social_post',(string)$postId,[
            'workspace_id'=>$workspaceId,
            'error'=>mb_substr($e->getMessage(),0,700),
        ]);
        return ['queued'=>0,'status'=>'quality_wait','error'=>$e->getMessage()];
    }
}

function adm_radar_social_distribute(string $slug,bool $force=false): array
{
    require_once __DIR__.'/social_media.php';
    require_once __DIR__.'/gemini.php';

    $slug=trim($slug);
    if($slug==='') throw new RuntimeException('Slug do Radar ausente.');

    $st=adm_db()->prepare("SELECT payload_json FROM articles WHERE slug=? LIMIT 1");
    $st->execute([$slug]);
    $row=$st->fetch();
    if(!$row) throw new RuntimeException('Artigo do Radar não encontrado.');
    $article=json_decode((string)$row['payload_json'],true);
    if(!is_array($article)) throw new RuntimeException('Payload do artigo inválido.');

    $workspaceId=adm_radar_social_workspace_id();
    if($workspaceId<=0) throw new RuntimeException('Workspace social Cotativa não encontrado.');

    $media=adm_radar_social_ensure_image($slug,$article);
    $mediaUrl=adm_radar_social_absolute_url($media);
    $publishable=$mediaUrl!=='' && adm_radar_social_media_is_publishable($mediaUrl);
    $brief=adm_radar_social_brief($article,$slug);

    $existingPost=adm_radar_social_existing_post($slug);
    if($existingPost>0){
        if($publishable) adm_radar_social_repair_draft($slug,$existingPost,$mediaUrl);

        $auto=adm_radar_social_autopublish_post($workspaceId,$existingPost,$publishable);
        $status=!empty($auto['queued'])?'publish_queued':('existing_'.(string)($auto['status']??'ready'));
        adm_db()->prepare("UPDATE radar_content_meta
          SET distribution_status=?,last_distribution_at=NOW(),updated_at=NOW()
          WHERE article_slug=?")->execute([$status,$slug]);

        return [
            'status'=>$status,
            'post_id'=>$existingPost,
            'media_url'=>$mediaUrl,
            'media_publishable'=>$publishable,
            'auto_publish'=>(bool)adm_setting('radar_social_auto_publish',true),
            'autopilot'=>$auto,
        ];
    }

    $postId=adm_social_generate_ai(
        $workspaceId,
        $brief,
        $mediaUrl!==''?'image':'text',
        $mediaUrl,
        ['instagram','facebook'],
        0
    );

    $sourceUrl=rtrim((string)adm_setting('site_url','https://cotativa.com'),'/').'/conteudos/'.$slug.'/';
    $meta=[
        'source'=>'radar',
        'source_ref'=>$slug,
        'source_url'=>$sourceUrl,
        'media_publishable'=>$publishable,
        'distribution_mode'=>'full_autopilot',
    ];

    adm_db()->prepare("UPDATE social_posts
      SET source_type='radar',source_ref=?,source_url=?,ai_meta_json=JSON_MERGE_PATCH(COALESCE(ai_meta_json,'{}'),?),updated_at=NOW()
      WHERE id=?")
      ->execute([$slug,$sourceUrl,json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$postId]);

    $auto=adm_radar_social_autopublish_post($workspaceId,$postId,$publishable);
    $status=!empty($auto['queued'])?'publish_queued':('auto_'.(string)($auto['status']??'waiting'));

    adm_db()->prepare("UPDATE radar_content_meta
      SET distribution_status=?,last_distribution_at=NOW(),updated_at=NOW()
      WHERE article_slug=?")->execute([$status,$slug]);

    adm_audit('radar_social_distributed','article',$slug,[
        'post_id'=>$postId,
        'status'=>$status,
        'media_url'=>$mediaUrl,
        'media_publishable'=>$publishable,
        'auto_publish'=>(bool)adm_setting('radar_social_auto_publish',true),
        'autopilot'=>$auto,
    ]);

    return [
        'status'=>$status,
        'post_id'=>$postId,
        'media_url'=>$mediaUrl,
        'media_publishable'=>$publishable,
        'auto_publish'=>(bool)adm_setting('radar_social_auto_publish',true),
        'autopilot'=>$auto,
    ];
}

function adm_radar_social_autopublish_backfill(int $workspaceId=0,int $limit=10): array
{
    require_once __DIR__.'/social_media.php';

    if(!(bool)adm_setting('radar_social_auto_publish',true)){
        return ['queued'=>0,'checked'=>0,'status'=>'disabled'];
    }
    if($workspaceId<=0) $workspaceId=adm_radar_social_workspace_id();
    if($workspaceId<=0) return ['queued'=>0,'checked'=>0,'status'=>'workspace_missing'];

    $channels=adm_social_connected_meta_channels($workspaceId);
    if(!$channels) return ['queued'=>0,'checked'=>0,'status'=>'channels_missing'];

    $limit=max(1,min(30,$limit));
    try{
        $st=adm_db()->prepare("SELECT p.id,p.source_ref,p.media_url,p.media_asset_id
            FROM social_posts p
            WHERE p.workspace_id=?
              AND p.source_type='radar'
              AND p.status IN ('draft','review','failed')
              AND p.media_type='image'
              AND (COALESCE(p.media_asset_id,0)>0 OR COALESCE(p.media_url,'')<>'')
              AND NOT EXISTS (
                SELECT 1 FROM jobs j
                WHERE j.type='social_publish'
                  AND j.status IN ('pending','retry','processing')
                  AND CAST(JSON_UNQUOTE(JSON_EXTRACT(j.payload_json,'$.post_id')) AS UNSIGNED)=p.id
              )
            ORDER BY p.id ASC
            LIMIT ".$limit);
        $st->execute([$workspaceId]);
        $rows=$st->fetchAll()?:[];
    }catch(Throwable $e){
        return ['queued'=>0,'checked'=>0,'status'=>'query_error','error'=>$e->getMessage()];
    }

    $queued=0;$waiting=0;$items=[];
    foreach($rows as $row){
        $postId=(int)$row['id'];
        $mediaUrl=trim((string)($row['media_url']??''));
        $publishable=(int)($row['media_asset_id']??0)>0
            || ($mediaUrl!=='' && adm_radar_social_media_is_publishable($mediaUrl));

        $result=adm_radar_social_autopublish_post($workspaceId,$postId,$publishable);
        if(!empty($result['queued'])) $queued++; else $waiting++;
        $items[]=[
            'post_id'=>$postId,
            'source_ref'=>(string)($row['source_ref']??''),
            'status'=>(string)($result['status']??'unknown'),
            'job_id'=>(int)($result['job_id']??0),
            'scheduled_at'=>(string)($result['scheduled_at']??''),
        ];
    }

    if($queued>0){
        adm_audit('radar_social_full_autopilot_backfill','workspace',(string)$workspaceId,[
            'checked'=>count($rows),'queued'=>$queued,'waiting'=>$waiting
        ]);
    }

    return [
        'queued'=>$queued,
        'checked'=>count($rows),
        'waiting'=>$waiting,
        'status'=>$queued>0?'queued':'nothing_ready',
        'items'=>$items,
    ];
}


function adm_radar_social_queue(string $slug,bool $force=false): int
{
    $payload=json_encode(['slug'=>$slug,'force'=>$force],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,progress_percent,progress_stage,progress_message,progress_updated_at,created_at,updated_at)
      VALUES('radar_social_distribute',?,'pending',56,0,2,NOW(),5,'Radar Social','Aguardando Worker.',NOW(),NOW(),NOW())")->execute([$payload]);
    return (int)adm_db()->lastInsertId();
}


function adm_radar_social_queue_pending(int $limit=10): array
{
    $limit=max(1,min(50,$limit));
    $rows=adm_db()->query("SELECT a.slug
      FROM articles a
      LEFT JOIN radar_content_meta m ON m.article_slug=a.slug
      WHERE COALESCE(m.distribution_status,'not_distributed') IN ('not_distributed','failed')
      ORDER BY a.id DESC
      LIMIT ".$limit)->fetchAll(PDO::FETCH_COLUMN)?:[];
    $queued=[];
    foreach($rows as $slug){
        $slug=(string)$slug;
        if($slug===''||adm_radar_social_existing_post($slug)>0) continue;
        $queued[]=adm_radar_social_queue($slug,false);
    }
    return ['queued'=>count($queued),'job_ids'=>$queued];
}


function adm_radar_social_repair_assets(int $limit=50): array
{
    require_once __DIR__.'/social_media.php';
    $limit=max(1,min(100,$limit));
    $rows=adm_db()->query("SELECT slug,payload_json FROM articles ORDER BY id DESC LIMIT ".$limit)->fetchAll()?:[];
    $generated=0;$repaired=0;$failed=0;$items=[];
    foreach($rows as $row){
        $slug=(string)$row['slug'];
        $article=json_decode((string)$row['payload_json'],true);
        if(!is_array($article)){ $failed++; continue; }
        $before=trim((string)($article['social_image']??''));
        $media=adm_radar_social_regenerate_image($slug,$article);
        if($media===''){ $failed++;$items[]=['slug'=>$slug,'status'=>'failed'];continue; }
        if($before!==$media)$generated++;
        $postId=adm_radar_social_existing_post($slug);
        if($postId>0 && adm_radar_social_repair_draft($slug,$postId,adm_radar_social_absolute_url($media))) $repaired++;
        $items[]=['slug'=>$slug,'status'=>'ready','post_id'=>$postId,'media'=>$media];
    }
    adm_audit('radar_social_assets_repaired','radar','batch',['generated'=>$generated,'repaired'=>$repaired,'failed'=>$failed]);
    return ['generated'=>$generated,'repaired'=>$repaired,'failed'=>$failed,'items'=>$items];
}

function adm_radar_social_queue_asset_repair(int $limit=50): int
{
    $payload=json_encode(['limit'=>$limit],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    adm_db()->prepare("INSERT INTO jobs(type,payload_json,status,priority,attempts,max_attempts,run_after,progress_percent,progress_stage,progress_message,progress_updated_at,created_at,updated_at)
      VALUES('radar_social_assets_repair',?,'pending',54,0,2,NOW(),5,'Radar Social Media','Aguardando Worker.',NOW(),NOW(),NOW())")->execute([$payload]);
    return (int)adm_db()->lastInsertId();
}
