<?php
declare(strict_types=1);
/*
 * Checks the Marketio lead outcome rules (no database or network needed).
 * Run: php test/outcomes_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require dirname(__DIR__) . '/lib/functions.php';
require dirname(__DIR__) . '/lib/Outcomes.php';

$failures = 0;
$count = 0;
function check(string $name, bool $ok): void
{
    global $failures, $count;
    $count++;
    if (!$ok) { $failures++; echo "FAIL  $name\n"; }
}
function eq($a, $b): bool { return $a === $b; }

date_default_timezone_set('Asia/Kolkata');
$now = new DateTimeImmutable('2026-12-11 15:00:00', new DateTimeZone('Asia/Kolkata'));

// Stages match Marketio's list exactly
check('stages match Marketio', eq(array_keys(LEAD_STAGES), ['new', 'contacted', 'qualified', 'site_visit', 'won', 'lost', 'junk']));
check('junk reasons match Marketio', eq(array_keys(JUNK_REASONS), ['wrong_number', 'not_interested', 'outside_area', 'spam', 'duplicate', 'no_budget', 'other']));

// Endpoint
check('endpoint from bare host', eq(marketio_endpoint('https://marketio.example.com'), 'https://marketio.example.com/api/v1/outcomes'));
check('endpoint keeps a sub-path', eq(marketio_endpoint('https://example.com/app/'), 'https://example.com/app/api/v1/outcomes'));
check('endpoint accepts the full URL', eq(marketio_endpoint('https://example.com/api/v1/outcomes'), 'https://example.com/api/v1/outcomes'));
foreach (['http://example.com', 'https://user:pw@example.com', 'https://example.com:8443', 'https://127.0.0.1', 'https://localhost',
          'https://example.com/?x=1', 'https://example.com/#a', 'ftp://example.com', 'https://exa mple.com', ''] as $bad) {
    check("endpoint refuses $bad", marketio_endpoint($bad) === null);
}

// Key and client ID
check('key ok', marketio_key_ok('mk_live_' . str_repeat('A', 32)));
check('key too short', !marketio_key_ok('mk_live_abc'));
check('key wrong prefix', !marketio_key_ok('sk_live_' . str_repeat('A', 32)));
check('client id ok', marketio_client_id_ok('client_abc-1.2:3'));
check('client id bad', !marketio_client_id_ok('client abc'));

// Phone hash: E.164 with +, never the raw number
check('phone hash', eq(outcome_phone_hash('919876543210'), hash('sha256', '+919876543210')));
check('phone hash ignores formatting', eq(outcome_phone_hash('+91 98765-43210'), hash('sha256', '+919876543210')));
check('empty phone', outcome_phone_hash('') === null);

// Source
$meta = outcome_source('120210000000003', 'clid123', ['campaign_id' => '120210000000001', 'adset_id' => '120210000000002'], null);
check('ctwa is meta', eq($meta, ['platform' => 'meta', 'campaign_id' => '120210000000001', 'adset_id' => '120210000000002', 'ad_id' => '120210000000003', 'click_id' => 'clid123']));
$metaNoCache = outcome_source('120210000000003', null, null, null);
check('ctwa without cache still has the ad', $metaNoCache['ad_id'] === '120210000000003' && $metaNoCache['campaign_id'] === null);
check('non-numeric ad id dropped', outcome_source('abc', null, null, null)['ad_id'] === null);
$g = outcome_source('lp:4', null, null, ['gclid' => 'Cj0K', 'utm_campaign' => '2233445566', 'utm_source' => 'google']);
check('landing page with gclid is google', $g['platform'] === 'google' && $g['click_id'] === 'Cj0K' && $g['campaign_id'] === '2233445566');
$g2 = outcome_source('lp:4', null, null, ['gclid' => 'Cj0K', 'utm_campaign' => 'diwali sale']);
check('named utm_campaign is not sent as an ID', $g2['campaign_id'] === null);
check('landing page with fbclid is meta', outcome_source('lp:4', null, null, ['fbclid' => 'IwAR'])['platform'] === 'meta');
check('landing page with no click id is skipped', outcome_source('lp:4', null, null, ['utm_source' => 'newsletter']) === null);
check('no ad is skipped', outcome_source(null, null, null, null) === null && outcome_source('', null, null, null) === null);

// Change detection
$lead = ['lead_stage' => 'qualified', 'lead_value' => null, 'junk_reason' => null, 'outcome_stage' => null, 'outcome_value' => null, 'outcome_junk_reason' => null];
check('never sent is changed', outcome_changed($lead));
check('same stage is not changed', !outcome_changed(['outcome_stage' => 'qualified'] + $lead));
check('new stage is changed', outcome_changed(['outcome_stage' => 'contacted'] + $lead));
$won = ['lead_stage' => 'won', 'lead_value' => '45000.00', 'outcome_stage' => 'won', 'outcome_value' => '45000'] + $lead;
check('won with same value (different format) is not changed', !outcome_changed($won));
check('won with new value is changed', outcome_changed(['lead_value' => '50000'] + $won));
$junk = ['lead_stage' => 'junk', 'junk_reason' => 'spam', 'outcome_stage' => 'junk', 'outcome_junk_reason' => 'spam'] + $lead;
check('junk with same reason is not changed', !outcome_changed($junk));
check('junk with new reason is changed', outcome_changed(['junk_reason' => 'duplicate'] + $junk));
check('value change on a non-won lead is ignored', !outcome_changed(['lead_value' => '999', 'outcome_stage' => 'qualified'] + $lead));
check('SQL mirror mentions each part', str_contains(OUTCOME_CHANGED_SQL, 'outcome_stage') && str_contains(OUTCOME_CHANGED_SQL, 'outcome_value')
    && str_contains(OUTCOME_CHANGED_SQL, 'outcome_junk_reason'));

// Events
$base = ['ws' => 3, 'id' => 41, 'wa_id' => '919876543210', 'created_at' => '2026-12-09 10:00:00', 'lead_value' => null, 'junk_reason' => null, 'outcome_stage' => null];
$ev = outcome_events(['lead_stage' => 'new'] + $base, $meta, 'client_abc', $now);
check('first new lead is one event', count($ev) === 1);
check('lead id', $ev[0]['lead_id'] === 'lw_3_41');
check('new is dated when the chat started', $ev[0]['occurred_at'] === '2026-12-09T10:00:00+05:30');
check('client id and ad ids sent', $ev[0]['client_id'] === 'client_abc' && $ev[0]['ad_id'] === '120210000000003' && $ev[0]['campaign_id'] === '120210000000001');
check('phone is hashed, raw number absent', $ev[0]['phone_hash'] === hash('sha256', '+919876543210') && !str_contains(json_encode($ev), '9876543210'));

$ev = outcome_events(['lead_stage' => 'qualified'] + $base, $meta, null, $now);
check('first send of a later stage adds a dated new event', count($ev) === 2 && $ev[0]['stage'] === 'new' && $ev[1]['stage'] === 'qualified');
check('later stage dated now', $ev[1]['occurred_at'] === '2026-12-11T15:00:00+05:30');
check('no client id when not set', !isset($ev[0]['client_id']));

$ev = outcome_events(['lead_stage' => 'won', 'lead_value' => '45000.50', 'outcome_stage' => 'qualified'] + $base, $meta, null, $now);
check('already sent lead gets one event', count($ev) === 1);
check('won carries value', $ev[0]['value'] === 45000.5);

$ev = outcome_events(['lead_stage' => 'junk', 'junk_reason' => 'spam', 'outcome_stage' => 'new'] + $base, $meta, null, $now);
check('junk carries reason', $ev[0]['junk_reason'] === 'spam');
$ev = outcome_events(['lead_stage' => 'junk', 'junk_reason' => null, 'outcome_stage' => 'new'] + $base, $meta, null, $now);
check('junk without reason sends other', $ev[0]['junk_reason'] === 'other');
$ev = outcome_events(['lead_stage' => 'qualified', 'lead_value' => '100', 'outcome_stage' => 'new'] + $base, $meta, null, $now);
check('value only sent with won', !isset($ev[0]['value']));
$ev = outcome_events(['lead_stage' => 'new', 'created_at' => '2027-01-01 00:00:00'] + $base, $meta, null, $now);
check('future start time clamped to now', $ev[0]['occurred_at'] === '2026-12-11T15:00:00+05:30');

// Backoff
check('backoff grows', outcome_backoff_minutes(1) === 1 && outcome_backoff_minutes(2) === 5 && outcome_backoff_minutes(4) === 60);
check('backoff caps at 4 hours', outcome_backoff_minutes(20) === 240);

// Reading Marketio's answer
$ok = outcome_read_response(200, json_encode(['accepted' => 2, 'rejected' => 1, 'results' => [
    ['lead_id' => 'lw_3_41', 'ok' => true], ['lead_id' => 'lw_3_41', 'ok' => true], ['lead_id' => 'lw_3_42', 'ok' => false, 'error' => 'client_id is not a client in this workspace'],
]]));
check('200 is ok', $ok['kind'] === 'ok');
check('per-lead results', $ok['results']['lw_3_41'] === null && str_contains((string)$ok['results']['lw_3_42'], 'client_id'));
$mixed = outcome_read_response(200, json_encode(['results' => [['lead_id' => 'a', 'ok' => true], ['lead_id' => 'a', 'ok' => false, 'error' => 'bad']]]));
check('a lead with one refused event keeps the error', $mixed['results']['a'] === 'bad');
$all = outcome_read_response(400, json_encode(['accepted' => 0, 'rejected' => 1, 'results' => [['lead_id' => 'a', 'ok' => false, 'error' => 'x']]]));
check('400 with results is read per lead', $all['kind'] === 'ok' && $all['results']['a'] === 'x');
check('429 retries with Retry-After', eq(outcome_read_response(429, '{}', 30)['retry_after'], 30) && outcome_read_response(429, '{}', 30)['kind'] === 'retry');
check('5xx retries', outcome_read_response(503, '')['kind'] === 'retry');
check('network failure retries', outcome_read_response(0, '')['kind'] === 'retry');
$auth = outcome_read_response(401, json_encode(['error' => 'Invalid API key']));
check('401 is a setup error with a plain message', $auth['kind'] === 'error' && str_contains($auth['error'], 'new LeadWave key'));
check('400 without results is an error', outcome_read_response(400, json_encode(['error' => 'Send at most 100 events per request']))['kind'] === 'error');

// Batch size stays inside Marketio's limit even if every lead needs two events
check('batch limit', OUTCOME_MAX_LEADS * 2 >= OUTCOME_BATCH && OUTCOME_BATCH <= 100);

echo $failures ? "\n$failures of $count checks failed\n" : "All $count checks passed\n";
exit($failures ? 1 : 0);
