<?php
declare(strict_types=1);

/*
 * Lead outcomes → Marketio.
 *
 * Every minute the worker looks for ad leads whose stage, value or junk reason changed since they
 * were last sent, and posts them to Marketio's POST /api/v1/outcomes. Marketio joins them with ad
 * spend to show cost per qualified lead and cost per sale. Contract: Marketio docs/leadwave-outcome-webhook.md.
 *
 * The functions marked "pure" use no database or network, so test/outcomes_test.php can check them.
 */

const OUTCOME_BATCH = 100;          // Marketio accepts up to 100 events a request
const OUTCOME_MAX_LEADS = 90;       // a lead sent for the first time can take two events
const OUTCOME_BACKFILL_DAYS = 30;

/** Pure. Normalizes the Marketio address an owner typed into the endpoint URL, or null if it isn't a safe https address. */
function marketio_endpoint(string $base): ?string
{
    $base = trim($base);
    if ($base === '' || preg_match('/[[:space:][:cntrl:]]/', $base) || str_contains($base, chr(92))) return null;
    $p = parse_url($base);
    if (!$p || strtolower($p['scheme'] ?? '') !== 'https' || empty($p['host'])
        || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
        || (isset($p['port']) && (int)$p['port'] !== 443)) return null;
    $host = strtolower($p['host']);
    if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host)) return null;   // a real domain name, not an IP or localhost
    $path = rtrim($p['path'] ?? '', '/');
    if (str_ends_with($path, '/api/v1/outcomes')) $path = substr($path, 0, -strlen('/api/v1/outcomes'));
    if ($path !== '' && !preg_match('~^(/[A-Za-z0-9._-]+)+$~D', $path)) return null;
    return 'https://' . $host . $path . '/api/v1/outcomes';
}

/** Pure. True for a key made on Marketio's Lead outcomes page. */
function marketio_key_ok(string $key): bool
{
    return (bool)preg_match('/^mk_live_[A-Za-z0-9_-]{32}$/D', $key);
}

/** Pure. Marketio client IDs use the same characters as its lead IDs. */
function marketio_client_id_ok(string $id): bool
{
    return (bool)preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $id);
}

/** Pure. The ID Marketio stores for this lead: stable per LeadWave install, workspace and chat. */
function outcome_lead_id(int $wsId, int $convId): string
{
    return 'lw_' . $wsId . '_' . $convId;
}

/** Pure. True when Marketio hasn't seen this lead in its current stage, sale value or junk reason. Mirrors OUTCOME_CHANGED_SQL. */
function outcome_changed(array $lead): bool
{
    $stage = (string)$lead['lead_stage'];
    if (($lead['outcome_stage'] ?? null) === null || $lead['outcome_stage'] !== $stage) return true;
    $money = fn($v) => ($v === null || $v === '') ? null : number_format((float)$v, 2, '.', '');
    if ($stage === 'won' && $money($lead['lead_value'] ?? null) !== $money($lead['outcome_value'] ?? null)) return true;
    if ($stage === 'junk' && (string)($lead['junk_reason'] ?? '') !== (string)($lead['outcome_junk_reason'] ?? '')) return true;
    return false;
}

const OUTCOME_CHANGED_SQL = "(c.outcome_stage IS NULL OR c.outcome_stage <> c.lead_stage
    OR (c.lead_stage = 'won' AND NOT (c.outcome_value <=> c.lead_value))
    OR (c.lead_stage = 'junk' AND NOT (COALESCE(c.outcome_junk_reason, '') <=> COALESCE(c.junk_reason, ''))))";

/** Pure. SHA-256 of the E.164 number, which is all Marketio accepts for a phone. */
function outcome_phone_hash(string $waId): ?string
{
    $digits = preg_replace('/\D+/', '', $waId);
    return $digits === '' ? null : hash('sha256', '+' . $digits);
}

/**
 * Pure. Works out where a lead came from.
 * - A Click-to-WhatsApp chat has Meta's ad ID in ad_source_id (campaign and ad set come from the ad cache).
 * - A landing page lead ("lp:<id>") carries UTMs: gclid means Google, fbclid means Meta.
 * Returns null for a lead with no ad behind it, which is not sent.
 */
function outcome_source(?string $adSourceId, ?string $ctwaClid, ?array $adCache, ?array $utm): ?array
{
    $adSourceId = trim((string)$adSourceId);
    if ($adSourceId === '') return null;
    $num = fn($v) => preg_match('/^\d{1,32}$/', (string)$v) ? (string)$v : null;

    if (!str_starts_with($adSourceId, 'lp:')) {
        return [
            'platform' => 'meta',
            'campaign_id' => $num($adCache['campaign_id'] ?? null),
            'adset_id' => $num($adCache['adset_id'] ?? null),
            'ad_id' => $num($adSourceId),
            'click_id' => $ctwaClid ? mb_substr($ctwaClid, 0, 512) : null,
        ];
    }

    $utm = $utm ?: [];
    if (!empty($utm['gclid'])) {
        return ['platform' => 'google', 'campaign_id' => $num($utm['utm_campaign'] ?? null), 'adset_id' => null,
                'ad_id' => $num($utm['utm_content'] ?? null), 'click_id' => mb_substr((string)$utm['gclid'], 0, 512)];
    }
    if (!empty($utm['fbclid'])) {
        return ['platform' => 'meta', 'campaign_id' => $num($utm['utm_campaign'] ?? null), 'adset_id' => null,
                'ad_id' => $num($utm['utm_content'] ?? null), 'click_id' => mb_substr((string)$utm['fbclid'], 0, 512)];
    }
    return null;
}

/**
 * Pure. Builds the events for one lead. A lead sent for the first time also gets a "new" event dated
 * when the chat started, so Marketio counts it on the day it arrived, not the day it was sent.
 *
 * $lead keys: ws, id, lead_stage, lead_value, junk_reason, created_at, wa_id, outcome_stage.
 */
function outcome_events(array $lead, array $source, ?string $clientId, DateTimeImmutable $now): array
{
    $base = [
        'lead_id' => outcome_lead_id((int)$lead['ws'], (int)$lead['id']),
        'platform' => $source['platform'],
    ];
    if ($clientId) $base['client_id'] = $clientId;
    foreach (['campaign_id', 'adset_id', 'ad_id', 'click_id'] as $k) {
        if (!empty($source[$k])) $base[$k] = $source[$k];
    }
    $hash = outcome_phone_hash((string)($lead['wa_id'] ?? ''));
    if ($hash) $base['phone_hash'] = $hash;

    $stage = (string)$lead['lead_stage'];
    $events = [];
    $created = !empty($lead['created_at']) ? new DateTimeImmutable((string)$lead['created_at'], $now->getTimezone()) : $now;
    if ($created > $now) $created = $now;
    if (($lead['outcome_stage'] ?? null) === null && $stage !== 'new') {
        $events[] = $base + ['stage' => 'new', 'occurred_at' => $created->format(DATE_ATOM)];
    }
    $e = $base + ['stage' => $stage, 'occurred_at' => ($stage === 'new' ? $created : $now)->format(DATE_ATOM)];
    if ($stage === 'won' && $lead['lead_value'] !== null && $lead['lead_value'] !== '' && (float)$lead['lead_value'] >= 0) {
        $e['value'] = round((float)$lead['lead_value'], 2);
    }
    if ($stage === 'junk') {
        $r = (string)($lead['junk_reason'] ?? '');
        $e['junk_reason'] = isset(JUNK_REASONS[$r]) ? $r : 'other';
    }
    $events[] = $e;
    return $events;
}

/** Pure. Minutes to wait before the next try after $fails failures in a row. */
function outcome_backoff_minutes(int $fails): int
{
    $steps = [1, 5, 15, 60, 240];
    return $steps[max(0, min($fails, count($steps)) - 1)] ?? 1;
}

/**
 * Pure. Reads Marketio's answer.
 * Returns ['kind' => 'ok'|'retry'|'error', 'results' => [lead_id => error|null], 'error' => string|null, 'retry_after' => seconds|null].
 */
function outcome_read_response(int $code, string $body, ?int $retryAfter = null): array
{
    $data = json_decode($body, true);
    $results = [];
    if (is_array($data) && isset($data['results']) && is_array($data['results'])) {
        foreach ($data['results'] as $r) {
            if (!is_array($r) || !isset($r['lead_id'])) continue;
            $id = (string)$r['lead_id'];
            $err = empty($r['ok']) ? mb_substr((string)($r['error'] ?? 'Rejected'), 0, 200) : null;
            // A lead's two events come back as two rows: keep the first error.
            if (!array_key_exists($id, $results) || $results[$id] === null) $results[$id] = $err;
        }
    }
    if ($code === 0) return ['kind' => 'retry', 'results' => [], 'error' => 'Could not reach Marketio', 'retry_after' => null];
    if ($code === 429 || $code >= 500) {
        return ['kind' => 'retry', 'results' => [], 'error' => "Marketio returned HTTP $code", 'retry_after' => $code === 429 ? $retryAfter : null];
    }
    if (($code === 200 || $code === 400) && $results) {
        return ['kind' => 'ok', 'results' => $results, 'error' => null, 'retry_after' => null];
    }
    $msg = is_array($data) && !empty($data['error']) ? (string)(is_array($data['error']) ? ($data['error']['message'] ?? json_encode($data['error'])) : $data['error']) : '';
    if ($code === 401 || $code === 403) $msg = 'Marketio refused the key. Create a new LeadWave key in Marketio and paste it here.' . ($msg ? " ($msg)" : '');
    return ['kind' => 'error', 'results' => [], 'error' => mb_substr($msg ?: "Marketio returned HTTP $code", 0, 500), 'retry_after' => null];
}

/* ------------------------------------------------------------------ database and network ---- */

/** Ad leads in one workspace that Marketio hasn't seen in their current state. */
function outcome_pending_leads(int $wsId, string $since, int $limit = OUTCOME_MAX_LEADS): array
{
    return rows("SELECT c.id, c.workspace_id AS ws, c.contact_id, c.lead_stage, c.lead_value, c.junk_reason, c.created_at,
            c.ad_source_id, c.ctwa_clid, c.outcome_stage, c.outcome_value, c.outcome_junk_reason, ct.wa_id
        FROM conversations c JOIN contacts ct ON ct.id = c.contact_id
        WHERE c.workspace_id = ? AND c.ad_source_id IS NOT NULL AND c.created_at >= ? AND " . OUTCOME_CHANGED_SQL . "
        ORDER BY c.id LIMIT " . max(1, min($limit, 5000)), [$wsId, $since]);
}

/** Remembers what Marketio now has for a lead. */
function outcome_mark_sent(array $lead, bool $sent = true): void
{
    q('UPDATE conversations SET outcome_stage = ?, outcome_value = ?, outcome_junk_reason = ?, outcome_sent_at = IF(?, NOW(), outcome_sent_at) WHERE id = ?', [
        $lead['lead_stage'],
        $lead['lead_stage'] === 'won' ? $lead['lead_value'] : null,
        $lead['lead_stage'] === 'junk' ? $lead['junk_reason'] : null,
        $sent ? 1 : 0,
        $lead['id'],
    ]);
}

function outcome_source_for(array $lead): ?array
{
    $wsId = (int)$lead['ws'];
    $src = (string)$lead['ad_source_id'];
    $cache = null;
    $utm = null;
    if (str_starts_with($src, 'lp:')) {
        $json = val('SELECT utm FROM lp_submissions WHERE workspace_id = ? AND landing_page_id = ? AND contact_id = ? ORDER BY id DESC LIMIT 1',
            [$wsId, (int)substr($src, 3), (int)$lead['contact_id']]);
        $utm = $json ? (json_decode((string)$json, true) ?: null) : null;
    } else {
        $cache = function_exists('enrich_ctwa_ad') ? enrich_ctwa_ad($wsId, $src) : null;
    }
    return outcome_source($src, $lead['ctwa_clid'] ?? null, $cache, $utm);
}

/** POSTs a batch to Marketio. Returns [http code, body, retry-after seconds]. */
function outcome_post(string $url, string $key, array $events): array
{
    $retryAfter = null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key, 'User-Agent: LeadWave-Outcomes/1'],
        CURLOPT_POSTFIELDS => json_encode(['events' => $events], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$retryAfter) {
            if (stripos($line, 'Retry-After:') === 0) $retryAfter = max(1, min(3600, (int)trim(substr($line, 12))));
            return strlen($line);
        },
    ]);
    $raw = curl_exec($ch);
    $code = $raw === false ? 0 : (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, (string)$raw, $retryAfter];
}

/** Sends one workspace's changed leads. Returns how many leads Marketio stored. */
function outcome_sync_workspace(array $int, ?callable $post = null): int
{
    $wsId = (int)$int['workspace_id'];
    $url = marketio_endpoint((string)($int['marketio_url'] ?? ''));
    $key = !empty($int['marketio_key_enc']) ? dec((string)$int['marketio_key_enc']) : '';
    if (!$url || $key === '') return 0;
    $since = (string)($int['marketio_since'] ?: date('Y-m-d H:i:s'));
    $tz = new DateTimeZone(date_default_timezone_get());
    $now = new DateTimeImmutable('now', $tz);

    $events = [];
    $sent = [];
    foreach (outcome_pending_leads($wsId, $since) as $lead) {
        $source = outcome_source_for($lead);
        if (!$source) {   // no ad behind it: remember it so it isn't looked at every minute
            outcome_mark_sent($lead, false);
            continue;
        }
        $leadEvents = outcome_events($lead, $source, $int['marketio_client_id'] ?: null, $now);
        if (count($events) + count($leadEvents) > OUTCOME_BATCH) break;
        array_push($events, ...$leadEvents);
        $sent[outcome_lead_id($wsId, (int)$lead['id'])] = $lead;
    }
    if (!$events) return 0;

    [$code, $body, $retryAfter] = ($post ?? 'outcome_post')($url, $key, $events);
    $res = outcome_read_response($code, $body, $retryAfter);

    // Nothing accepted usually means a setup problem (wrong client ID, key for another workspace).
    // Keep the leads and try again in an hour rather than marking them handled.
    if ($res['kind'] === 'ok' && !in_array(null, $res['results'], true)) {
        $first = (string)reset($res['results']);
        $res = ['kind' => 'error', 'results' => [], 'error' => mb_substr('Marketio refused every lead: ' . $first, 0, 500), 'retry_after' => null];
    }

    if ($res['kind'] !== 'ok') {
        $fails = (int)($int['marketio_fail_count'] ?? 0) + 1;
        $wait = $res['retry_after'] ? (int)ceil($res['retry_after'] / 60) : ($res['kind'] === 'error' ? 60 : outcome_backoff_minutes($fails));
        q('UPDATE workspace_integrations SET marketio_last_error = ?, marketio_fail_count = ?, marketio_retry_at = NOW() + INTERVAL ? MINUTE WHERE workspace_id = ?',
            [$res['error'], $fails, max(1, $wait), $wsId]);
        return 0;
    }

    $stored = 0;
    $rejected = [];
    foreach ($sent as $leadId => $lead) {
        if (!array_key_exists($leadId, $res['results'])) continue;   // not answered: try again next minute
        // A refused event won't pass on a retry either, so it is marked as handled and reported.
        outcome_mark_sent($lead);
        if ($res['results'][$leadId] === null) $stored++;
        else $rejected[] = "$leadId: " . $res['results'][$leadId];
    }
    q('UPDATE workspace_integrations SET marketio_last_ok_at = NOW(), marketio_fail_count = 0, marketio_retry_at = NULL, marketio_last_error = ? WHERE workspace_id = ?',
        [$rejected ? mb_substr(count($rejected) . ' lead(s) refused. ' . implode('; ', array_slice($rejected, 0, 3)), 0, 500) : null, $wsId]);
    return $stored;
}

/** Worker entry point: one request per connected workspace per run, which stays inside Marketio's 60 a minute. */
function outcome_sync_all(): int
{
    if (!(int)val("SELECT GET_LOCK('leadwave_outcomes',0)")) return 0;
    $n = 0;
    try {
        $list = rows("SELECT wi.* FROM workspace_integrations wi JOIN workspaces w ON w.id = wi.workspace_id
            WHERE wi.marketio_enabled = 1 AND w.status = 'active' AND (wi.marketio_retry_at IS NULL OR wi.marketio_retry_at <= NOW())");
        foreach ($list as $int) {
            try {
                $n += outcome_sync_workspace($int);
            } catch (Throwable $e) {
                q('UPDATE workspace_integrations SET marketio_last_error = ?, marketio_retry_at = NOW() + INTERVAL 5 MINUTE WHERE workspace_id = ?',
                    [mb_substr('LeadWave error: ' . $e->getMessage(), 0, 500), $int['workspace_id']]);
            }
        }
    } finally {
        val("SELECT RELEASE_LOCK('leadwave_outcomes')");
    }
    return $n;
}

/** How many ad leads are waiting to go to Marketio, for the settings card. */
function outcome_pending_count(int $wsId, ?string $since): int
{
    if (!$since) return 0;
    return (int)val("SELECT COUNT(*) FROM conversations c WHERE c.workspace_id = ? AND c.ad_source_id IS NOT NULL AND c.created_at >= ? AND " . OUTCOME_CHANGED_SQL,
        [$wsId, $since]);
}
