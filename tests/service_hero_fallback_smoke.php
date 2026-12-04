<?php

declare(strict_types=1);

/**
 * Offline regression: omitted/restricted hero images must gracefully fall back
 * to the existing branded orbit illustration in the service template.
 */
require_once dirname(__DIR__).'/app/service_hero_assets.php';

function hero_assert(bool $result, string $message): void
{
    if(!$result)throw new RuntimeException('SERVICE_HERO_FALLBACK: '.$message);
}

$root=sys_get_temp_dir().'/cotativa-hero-'.bin2hex(random_bytes(6));
$dir=$root.'/assets/img/heroes';
if(!mkdir($dir,0700,true) && !is_dir($dir)){
    throw new RuntimeException('SERVICE_HERO_FALLBACK: cannot create fixture directory');
}
try{
    hero_assert(cotativa_service_hero_asset('seo-hero.webp',$root)===null,
        'A missing image should not produce an external URL');
    hero_assert(cotativa_service_hero_asset('../config/secrets.php',$root)===null,
        'Parent-directory traversal must be rejected');
    hero_assert(cotativa_service_hero_asset('other.png',$root)===null,
        'Only WebP service heroes are valid');
    hero_assert(cotativa_service_hero_asset('https://example.com/foo.webp',$root)===null,
        'External images must not be loaded');
    hero_assert(cotativa_service_hero_asset('GOOD-hero.webp',$root)===null,
        'Hero filenames must match the established local slug format');

    $file=$dir.'/seo-hero.webp';
    file_put_contents($file, 'synthetic webp test fixture');
    hero_assert(cotativa_service_hero_asset('seo-hero.webp',$root)==='img/heroes/seo-hero.webp',
        'Existing local media must continue to work in private production');

    file_put_contents($dir.'/empty-hero.webp','');
    hero_assert(cotativa_service_hero_asset('empty-hero.webp',$root)===null,
        'Empty/corrupted empty media must not be treated as present');

    if(function_exists('symlink') && @symlink($file,$dir.'/linked-hero.webp')){
        hero_assert(cotativa_service_hero_asset('linked-hero.webp',$root)===null,
            'Symlink media must not be presented as a bundled image');
        unlink($dir.'/linked-hero.webp');
    }
    $template=file_get_contents(dirname(__DIR__).'/templates/service.php');
    hero_assert(is_string($template)
        && str_contains($template,'cotativa_service_hero_asset(')
        && str_contains($template,"$heroImage ? ' service-image-hero' : ''"),
        'Template must use local file availability for image/orbit fallback');
    hero_assert(str_contains($template,"$hasMobileHero ? ' service-has-mobile-hero' : ''"),
        'Mobile image class must depend on available local files');
    echo "SERVICE_HERO_FALLBACK_SMOKE_OK\n";
}finally{
    foreach(['seo-hero.webp','empty-hero.webp','linked-hero.webp'] as $file){
        @unlink($dir.'/'.$file);
    }
    @rmdir($dir);@rmdir(dirname($dir));@rmdir(dirname(dirname($dir)));
}
