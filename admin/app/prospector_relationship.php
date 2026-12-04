<?php

declare(strict_types=1);

function adm_prospector_relationship_available(): bool
{
    return adm_table_exists('prospector_interested_contacts') && adm_table_exists('prospector_remarketing_jobs');
}

/** Aliases i = interested contact; l = current CRM lead. */
function adm_prospector_relationship_hold_sql(): string
{
    return "CASE
        WHEN l.id IS NULL OR COALESCE(SHA2(LOWER(TRIM(l.email)),256),'')<>i.email_key
            THEN 'contact_changed'
        WHEN l.status='discarded'
          OR EXISTS (SELECT 1 FROM prospector_suppressions s WHERE s.email_key=i.email_key AND s.active=1)
          OR EXISTS (SELECT 1 FROM cotativa_titan_bounce_blocks b WHERE b.email_key=i.email_key AND b.active=1)
          OR EXISTS (SELECT 1 FROM prospector_email_verifications v WHERE v.email_key=i.email_key AND v.status IN ('invalid','blocked'))
          OR EXISTS (SELECT 1 FROM prospector_inbound_messages m
            WHERE m.lead_id=i.lead_id AND m.classification IN ('optout','not_interested')
                AND SHA2(LOWER(TRIM(m.from_email)),256)=i.email_key)
            THEN 'contact_blocked'
        ELSE '' END";
}

/** Responses can create pending interest. Only recorded recipient consent can change it to confirmed. */
function adm_prospector_interest_collect(int $limit): int
{
    $db = adm_db();
    $limit = max(1, min(300, $limit));
    $rows = $db->query("SELECT m.id,m.lead_id,m.from_email,m.processed_at,l.email
        FROM prospector_inbound_messages m LEFT JOIN prospector_leads l ON l.id=m.lead_id
        WHERE m.classification='interested' AND m.interest_processed_at IS NULL
        ORDER BY m.id LIMIT " . $limit)->fetchAll(PDO::FETCH_ASSOC);
    $save = $db->prepare("INSERT INTO prospector_interested_contacts
        (lead_id,email_key,first_inbound_id,last_inbound_id,interested_at,updated_at)
        VALUES(?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE
            updated_at=IF(last_inbound_id<VALUES(last_inbound_id),NOW(),updated_at),
            last_inbound_id=GREATEST(last_inbound_id,VALUES(last_inbound_id))");
    $processed = $db->prepare("UPDATE prospector_inbound_messages SET interest_processed_at=NOW() WHERE id=?");

    $changed = 0;
    $db->beginTransaction();
    try {
        foreach ($rows as $reply) {
            $id = (int)$reply['id'];
            $email = adm_prospector_email_normalize((string)$reply['from_email']);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email)<=190
                && $email === adm_prospector_email_normalize((string)$reply['email'])) {
                $save->execute([(int)$reply['lead_id'], adm_prospector_email_key($email), $id, $id, $reply['processed_at']]);
                $changed += (int)($save->rowCount()>0);
            }
            $processed->execute([$id]);
        }
        $db->commit();
        return $changed;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

function adm_prospector_interest_confirm(int $id, int $userId, string $evidence): bool
{
    $evidence = trim($evidence);
    if ($id <= 0 || $userId <= 0 || mb_strlen($evidence)<12 || mb_strlen($evidence)>300) {
        throw new InvalidArgumentException('Informe a referência da confirmação recebida, entre 12 e 300 caracteres.');
    }
    $db = adm_db();
    $db->beginTransaction();
    try {
        $read = $db->prepare("SELECT i.consent_status," . adm_prospector_relationship_hold_sql() . " AS hold_reason
            FROM prospector_interested_contacts i LEFT JOIN prospector_leads l ON l.id=i.lead_id
            WHERE i.id=? FOR UPDATE");
        $read->execute([$id]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['consent_status']==='revoked' || $row['hold_reason']!=='') {
            throw new RuntimeException('A inscrição está indisponível para este destinatário.');
        }
        if ($row['consent_status']==='confirmed') {
            $db->commit();
            return false;
        }

        $db->prepare("UPDATE prospector_interested_contacts
            SET consent_status='confirmed',confirmed_at=NOW(),confirmed_by=?,consent_evidence=?,updated_at=NOW()
            WHERE id=?")->execute([$userId, $evidence, $id]);
        $schedule = $db->prepare("INSERT INTO prospector_remarketing_jobs
            (interest_id,day_offset,scheduled_at,updated_at)
            SELECT id,?,DATE_ADD(confirmed_at,INTERVAL ? DAY),NOW() FROM prospector_interested_contacts WHERE id=?");
        foreach ([0, 3, 8, 15] as $day) {
            $schedule->execute([$day, $day, $id]);
        }
        $db->commit();
        return true;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

function adm_prospector_interest_revoke(int $id, string $reason = 'admin_revocation'): bool
{
    $db = adm_db();
    $db->beginTransaction();
    try {
        $revoke = $db->prepare("UPDATE prospector_interested_contacts
            SET consent_status='revoked',revoked_at=NOW(),revoke_reason=?,updated_at=NOW()
            WHERE id=? AND consent_status='confirmed'");
        $revoke->execute([$reason, $id]);
        $changed = $revoke->rowCount() === 1;
        if ($changed) {
            $db->prepare("UPDATE prospector_remarketing_jobs
                SET status='cancelled',next_at=NULL,updated_at=NOW()
                WHERE interest_id=? AND status IN ('pending','draft')")->execute([$id]);
        }
        $db->commit();
        return $changed;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

function adm_prospector_remarketing_pick(array $articles, int $day, string $category, array $used): ?array
{
    $topics = [
        0 => ['site', 'presença digital', 'conversão', 'página'],
        3 => ['google ads', 'tráfego', 'campanha', 'anúncio'],
        8 => ['whatsapp', 'resposta', 'atendimento', 'orçamento'],
        15 => ['métrica', 'mensuração', 'analytics', 'resultados'],
    ];
    $niche = trim($category);
    $best = null;
    $bestScore = 0;
    foreach ($articles as $article) {
        $slug = (string)$article['slug'];
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) || in_array($slug, $used, true)) {
            continue;
        }
        $payload = json_decode((string)$article['payload_json'], true);
        $title = trim(strip_tags((string)$article['title']));
        $description = trim(strip_tags((string)($payload['description'] ?? '')));
        if ($title==='' || $description==='') {
            continue;
        }
        $text = $title . ' ' . $description . ' ' . (string)($payload['category'] ?? '');
        $score = 2 * (int)adm_prospector_local_terms_match($text, $topics[$day] ?? [])
            + (int)adm_prospector_local_terms_match($text, [$niche]);
        if ($score > $bestScore) {
            $best = ['slug' => $slug, 'title' => mb_substr($title, 0, 255), 'description' => mb_substr($description, 0, 600)];
            $bestScore = $score;
        }
    }
    return $best;
}

/** This cycle prepares internal Radar drafts. It has no transport or send queue. */
function adm_prospector_relationship_cycle(int $limit = 8): array
{
    if (!adm_prospector_relationship_available()) {
        return ['ran' => false, 'reason' => 'schema_missing'];
    }
    $db = adm_db();
    $lock = 'prospector_relationship:' . sha1((string)$db->query('SELECT DATABASE()')->fetchColumn());
    $claim = $db->prepare('SELECT GET_LOCK(?,0)');
    $claim->execute([$lock]);
    if ((int)$claim->fetchColumn() !== 1) {
        return ['ran' => false, 'reason' => 'busy'];
    }
    try {
        $limit = max(1, min(30, $limit));
        $counts = ['ran' => true, 'interested' => adm_prospector_interest_collect($limit*10), 'revoked' => 0, 'drafted' => 0, 'waiting_content' => 0];
        $hold = adm_prospector_relationship_hold_sql();
        $revocations = $db->query("SELECT i.id, {$hold} AS hold_reason
            FROM prospector_interested_contacts i LEFT JOIN prospector_leads l ON l.id=i.lead_id
            WHERE i.consent_status='confirmed' AND ({$hold})<>''
            ORDER BY i.id LIMIT " . $limit)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($revocations as $item) {
            $counts['revoked'] += (int)adm_prospector_interest_revoke((int)$item['id'], (string)$item['hold_reason']);
        }

        $jobs = $db->query("SELECT j.id,j.interest_id,j.day_offset,l.category
            FROM prospector_remarketing_jobs j JOIN prospector_interested_contacts i ON i.id=j.interest_id
            JOIN prospector_leads l ON l.id=i.lead_id
            WHERE i.consent_status='confirmed' AND i.confirmed_at IS NOT NULL AND ({$hold})=''
              AND j.status='pending' AND j.scheduled_at<=NOW() AND (j.next_at IS NULL OR j.next_at<=NOW())
              AND NOT EXISTS (SELECT 1 FROM prospector_remarketing_jobs earlier
                  WHERE earlier.interest_id=j.interest_id AND earlier.day_offset<j.day_offset AND earlier.status='pending')
            ORDER BY COALESCE(j.next_at,j.scheduled_at),j.id LIMIT " . $limit)->fetchAll(PDO::FETCH_ASSOC);
        if (!$jobs) {
            return $counts;
        }

        // Match the public Radar publication registry and ignore unpublished material.
        $articles = adm_table_exists('articles') && adm_table_exists('pages')
            ? $db->query("SELECT a.slug,a.title,a.payload_json FROM articles a
            JOIN pages p ON p.route=CONCAT('/conteudos/',a.slug,'/')
            WHERE p.page_type='article' AND p.status='published' AND p.source='radar'
            ORDER BY a.published_date DESC,a.id DESC LIMIT 150")->fetchAll(PDO::FETCH_ASSOC)
            : [];
        $used = $db->prepare("SELECT article_slug FROM prospector_remarketing_jobs WHERE interest_id=? AND article_slug IS NOT NULL");
        $postpone = $db->prepare("UPDATE prospector_remarketing_jobs
            SET next_at=DATE_ADD(NOW(),INTERVAL 1 DAY),updated_at=NOW() WHERE id=? AND status='pending'");
        $draft = $db->prepare("UPDATE prospector_remarketing_jobs j
            JOIN prospector_interested_contacts i ON i.id=j.interest_id JOIN prospector_leads l ON l.id=i.lead_id
            SET j.status='draft',j.article_slug=?,j.subject=?,j.body=?,j.next_at=NULL,j.updated_at=NOW()
            WHERE j.id=? AND j.status='pending' AND i.consent_status='confirmed'
              AND i.confirmed_at IS NOT NULL AND ({$hold})=''");
        foreach ($jobs as $job) {
            $used->execute([(int)$job['interest_id']]);
            $article = adm_prospector_remarketing_pick($articles, (int)$job['day_offset'], (string)$job['category'], $used->fetchAll(PDO::FETCH_COLUMN));
            if ($article === null) {
                $postpone->execute([(int)$job['id']]);
                $counts['waiting_content'] += $postpone->rowCount();
                continue;
            }
            $draft->execute([$article['slug'], $article['title'], $article['description'], (int)$job['id']]);
            $counts['drafted'] += $draft->rowCount();
        }
        return $counts;
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}
