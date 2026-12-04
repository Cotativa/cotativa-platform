<?php

declare(strict_types=1);

require __DIR__ . '/app/core.php';
if (!adm_installed()) { header('Location: /admin/install/'); exit; }
adm_require_auth();
require __DIR__ . '/app/migrations.php';
adm_run_migrations();

$draftId = (int)($_GET['id'] ?? 0);
if ($draftId <= 0) { http_response_code(400); exit('Proposta inválida.'); }

$st = adm_db()->prepare("SELECT d.*,s.slug,s.name,s.payload_json FROM editorial_drafts d JOIN segments s ON s.id=d.segment_id WHERE d.id=? LIMIT 1");
$st->execute([$draftId]);
$draft = $st->fetch();
if (!$draft) { http_response_code(404); exit('Proposta não encontrada.'); }
if (!in_array((string)$draft['status'], ['approved','applied'], true)) { http_response_code(403); exit('A proposta precisa estar aprovada antes do preview final.'); }

$proposal = json_decode((string)$draft['proposed_json'], true) ?: [];
if (!$proposal) { http_response_code(422); exit('A proposta aprovada não possui conteúdo válido.'); }

require COTATIVA_ROOT . '/app/bootstrap.php';
$segment = find_by_slug($segments, (string)$draft['slug']);
if (!$segment) $segment = json_decode((string)$draft['payload_json'], true) ?: [];
if (!$segment) { http_response_code(404); exit('Conteúdo-base do segmento não encontrado.'); }

$editorialPreview = [
    'draft_id' => $draftId,
    'status' => (string)$draft['status'],
    'proposal' => $proposal,
];

header('X-Robots-Tag: noindex, nofollow', true);
header('Cache-Control: no-store, no-cache, must-revalidate', true);
render('segment', compact('segment','segments','categories','services','articles','editorialPreview'));
