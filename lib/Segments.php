<?php
declare(strict_types=1);

/*
 * Dynamic Contact Segments & Audience Evaluation (lib/Segments.php)
 * Builds SQL filters from tags, source, customer_type (B2C/B2B), city, and order history,
 * and computes opt-in exclusions, frequency-cap exclusions, and 3-contact sample previews.
 */

function segment_build_where(int $wsId, array $f): array
{
    $where = ['c.workspace_id = :ws'];
    $p = ['ws' => $wsId];

    // Always exclude contacts flagged as invalid WhatsApp numbers
    $where[] = "(c.tags IS NULL OR FIND_IN_SET('invalid-whatsapp', REPLACE(c.tags, ', ', ',')) = 0)";

    $tag = trim((string)($f['tag'] ?? ''));
    if ($tag !== '') {
        $where[] = 'FIND_IN_SET(:tag, REPLACE(c.tags, ", ", ",")) > 0';
        $p['tag'] = $tag;
    }
    $exTag = trim((string)($f['exclude_tag'] ?? ''));
    if ($exTag !== '') {
        $where[] = '(c.tags IS NULL OR FIND_IN_SET(:extag, REPLACE(c.tags, ", ", ",")) = 0)';
        $p['extag'] = $exTag;
    }
    $src = trim((string)($f['source'] ?? ''));
    if ($src !== '' && in_array($src, ['ctwa_ad', 'landing_page', 'inbound', 'import', 'manual'], true)) {
        $where[] = 'c.source = :src';
        $p['src'] = $src;
    }
    $ctype = strtolower(trim((string)($f['customer_type'] ?? '')));
    if (in_array($ctype, ['b2c', 'b2b'], true)) {
        $where[] = 'c.customer_type = :ctype';
        $p['ctype'] = $ctype;
    }
    $city = trim((string)($f['city'] ?? ''));
    if ($city !== '') {
        $where[] = 'c.city LIKE :city';
        $p['city'] = '%' . $city . '%';
    }
    $orderRule = (string)($f['order_rule'] ?? '');
    $days = max(1, (int)($f['order_days'] ?? 30));
    if ($orderRule === 'never_ordered') {
        $where[] = 'c.last_order_at IS NULL';
    } elseif ($orderRule === 'past_buyers') {
        $where[] = 'c.last_order_at IS NOT NULL';
    } elseif ($orderRule === 'ordered_within') {
        $where[] = "c.last_order_at >= DATE_SUB(NOW(), INTERVAL $days DAY)";
    } elseif ($orderRule === 'inactive_over') {
        $where[] = "(c.last_order_at IS NOT NULL AND c.last_order_at < DATE_SUB(NOW(), INTERVAL $days DAY))";
    }

    return [implode(' AND ', $where), $p];
}

/**
 * Evaluate a broadcast audience:
 * Returns ['matched_total', 'removed_no_optin', 'removed_freq_cap', 'removed_already_sent', 'eligible_ids', 'sample_contacts'].
 */
function evaluate_broadcast_audience(int $wsId, array $filter, ?array $tpl = null, bool $skipSent = true, int $limit = 0): array
{
    $ws = row('SELECT freq_cap_days FROM workspaces WHERE id = ?', [$wsId]) ?: ['freq_cap_days' => 7];
    $freqDays = max(0, (int)($ws['freq_cap_days'] ?? 7));
    $isMarketing = !$tpl || strtoupper((string)($tpl['category'] ?? 'MARKETING')) === 'MARKETING';

    [$baseWhere, $baseParams] = segment_build_where($wsId, $filter);
    $sent = '0';
    if ($skipSent && !empty($tpl['id'])) {
        $baseParams['template'] = $tpl['id'];
        $sent = "EXISTS (SELECT 1 FROM broadcast_recipients r JOIN broadcasts b ON b.id=r.broadcast_id
            WHERE r.contact_id=c.id AND b.workspace_id=c.workspace_id AND b.template_id=:template
              AND (r.status='sent' OR r.error_text LIKE 'Delivery uncertain:%'))";
    }
    $capped = $isMarketing && $freqDays ? "c.last_marketing_at >= DATE_SUB(NOW(), INTERVAL $freqDays DAY)" : '0';
    $reason = "CASE WHEN c.opted_in=0 THEN 'optout' WHEN $sent THEN 'sent' WHEN $capped THEN 'cap' ELSE 'eligible' END";
    $source = "FROM contacts c WHERE $baseWhere";
    $counts = array_column(rows("SELECT $reason AS reason, COUNT(*) AS n $source GROUP BY reason", $baseParams), 'n', 'reason');
    $count = (int)($counts['eligible'] ?? 0);
    if ($limit > 0) $count = min($count,$limit);
    $source .= " AND ($reason)='eligible'";
    $samples = rows("SELECT c.* $source ORDER BY c.id LIMIT " . min(3,$count), $baseParams);
    return [
        'matched_total' => array_sum($counts),
        'removed_no_optin' => (int)($counts['optout'] ?? 0),
        'removed_freq_cap' => (int)($counts['cap'] ?? 0),
        'removed_already_sent' => (int)($counts['sent'] ?? 0),
        'eligible_count' => $count,
        'eligible_ids' => audience_ids($source, $baseParams, $count),
        'sample_contacts' => $samples,
    ];
}

function audience_ids(string $source, array $params, int $remaining): Generator
{
    $cursor = 0;
    while ($remaining > 0) {
        $batch = rows("SELECT c.id $source AND c.id>:cursor ORDER BY c.id LIMIT " . min(400,$remaining), $params + ['cursor'=>$cursor]);
        if (!$batch) return;
        foreach ($batch as $contact) {
            $cursor = (int)$contact['id'];
            --$remaining;
            yield $cursor;
        }
    }
}
