<?php

declare(strict_types=1);

/**
 * Locate a locally installed service hero. This is intentionally filesystem-
 * based: an external/public source may omit WebP media awaiting rights review,
 * while an already-installed private production copy can retain its own media.
 *
 * Never fetch images over a network and never interpret dynamic path fragments.
 * The caller provides the project root so fixtures can test this offline.
 */
function cotativa_service_hero_asset(?string $fileName, string $projectRoot): ?string
{
    if($fileName===null || !preg_match('/\A[a-z0-9][a-z0-9-]*\.webp\z/D', $fileName)) {
        return null;
    }
    $absolute=rtrim($projectRoot, '/').'/assets/img/heroes/'.$fileName;
    if(!is_file($absolute) || is_link($absolute) || !is_readable($absolute)
        || (int)@filesize($absolute)<1) {
        return null;
    }
    return 'img/heroes/'.$fileName;
}
