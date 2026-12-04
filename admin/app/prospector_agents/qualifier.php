<?php

declare(strict_types=1);

require_once __DIR__.'/../prospector_niche_relevance.php';

/**
 * Gmail and other free providers can be legitimate B2B contacts.
 * Only syntactic usability affects the selection order; business score
 * determines priority across valid corporate and free-provider addresses.
 * No address is confirmed or authorized to send by this function.
 */
function adm_prospector_autopilot_email_priority(string $email): int
{
    return filter_var(strtolower(trim($email)),FILTER_VALIDATE_EMAIL)!==false?0:1;
}

/**
 * The Caçador does not save or email businesses anymore.
 * Every discovery goes to the independent Peneira queue first.
 */
function adm_prospector_autopilot_process_payload(array $payload,int $searchRunId=0): array
{
    $screening=adm_prospector_screening_enqueue_payload($payload,$searchRunId);
    return $screening+[
        'saved'=>0,'queued'=>0,'discarded_without_email'=>0,
        'discarded_irrelevant'=>0,'needs_relevance_review'=>0,
    ];
}
