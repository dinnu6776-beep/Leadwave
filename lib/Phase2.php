<?php
declare(strict_types=1);

/*
 * Phase 2 shared foundation:
 * - India INR rate cards, 72h CTWA Free Entry Point window, monthly 1,000 free service messages
 * - Immutable consent audit log + opt-in/STOP helpers
 * - Contact custom fields & template variable mapping
 * - Business hours / holidays & round-robin assignment
 * - Workspace integrations: Razorpay Payment Links, Google Sheets sync, Meta Ads enrichment & CAPI
 */

function rate_card(string $country = 'IN'): array
{
    static $cache = [];
    if (!isset($cache[$country])) {
        try {
            $r = row('SELECT * FROM rate_cards WHERE country = ?', [$country]);
        } catch (Throwable $e) {
            $r = null;
        }
        $cache[$country] = $r ?: [
            'country' => 'IN', 'currency' => 'INR',
            'marketing_rate' => 0.88, 'utility_rate' => 0.125,
            'authentication_rate' => 0.125, 'service_rate' => 0.30,
            'free_service_monthly' => 1000,
        ];
    }
    return $cache[$country];
}

/** True if the 72-hour Click-to-WhatsApp Free Entry Point window is currently open on a conversation. */
function fep_open(?array $conv): bool
{
    return !empty($conv['fep_expires_at']) && strtotime((string)$conv['fep_expires_at']) > time();
}

/** Configured INR list estimate. Unknown recipient markets have no estimate. */
function estimate_msg_cost(int $acctId, string $category, ?array $conv = null, ?string $recipient = null): ?float
{
    $category = strtolower($category);
    if ($category === 'service' || fep_open($conv)) return 0.0;
    if ($category === 'utility' && $conv && window_open($conv['last_inbound_at'] ?? null)) return 0.0;
    if (!$recipient || !preg_match('/^91[0-9]{10}$/D', ltrim($recipient,'+'))) return null;
    if (!in_array($category, ['marketing','utility','authentication'], true)) return null;
    return (float)rate_card('IN')[$category . '_rate'];
}

/** Record immutable consent change and update contact opt-in flags. */
function record_consent(int $wsId, int $contactId, bool $optIn, string $source, ?string $detail = null): void
{
    if ($optIn) {
        q('UPDATE contacts SET opted_in = 1, opted_in_at = NOW(), opted_out_at = NULL, opt_in_source = ? WHERE id = ? AND workspace_id = ?',
            [mb_substr($source, 0, 80), $contactId, $wsId]);
    } else {
        q('UPDATE contacts SET opted_in = 0, opted_out_at = NOW() WHERE id = ? AND workspace_id = ?', [$contactId, $wsId]);
    }
    try {
        q('INSERT INTO consent_log (workspace_id, contact_id, action, source, detail) VALUES (?,?,?,?,?)', [
            $wsId, $contactId, $optIn ? 'opt_in' : 'opt_out', mb_substr($source, 0, 120), $detail ? mb_substr($detail, 0, 255) : null,
        ]);
    } catch (Throwable $e) {}
}

/** Get/merge custom fields JSON on a contact. */
function contact_custom(array $contact): array
{
    $d = json_decode((string)($contact['custom_fields'] ?? ''), true);
    return is_array($d) ? $d : [];
}

function set_contact_custom(int $contactId, array $updates): void
{
    $cur = row('SELECT custom_fields, city, pincode, address, customer_type, name, email FROM contacts WHERE id = ?', [$contactId]);
    if (!$cur) return;
    $cf = contact_custom($cur);
    $cols = [];
    $params = [];
    foreach ($updates as $k => $v) {
        $v = trim((string)$v);
        if (in_array($k, ['name', 'email', 'city', 'pincode', 'address', 'customer_type'], true) && $v !== '') {
            if ($k === 'customer_type' && !in_array($v, ['b2c', 'b2b', 'unknown'], true)) continue;
            $cols[] = "$k = ?";
            $params[] = $v;
        } else {
            $cf[$k] = $v;
        }
    }
    $cols[] = 'custom_fields = ?';
    $params[] = json_encode($cf, JSON_UNESCAPED_UNICODE);
    $params[] = $contactId;
    q('UPDATE contacts SET ' . implode(', ', $cols) . ' WHERE id = ?', $params);
}

/** Add or remove a comma-separated tag on a contact. */
function modify_contact_tag(int $contactId, string $tag, bool $add = true): void
{
    $tag = trim($tag);
    if ($tag === '') return;
    $cur = (string)val('SELECT tags FROM contacts WHERE id = ?', [$contactId]);
    $tags = array_values(array_filter(array_map('trim', explode(',', $cur)), 'strlen'));
    if ($add) {
        if (!in_array($tag, $tags, true)) $tags[] = $tag;
    } else {
        $tags = array_values(array_filter($tags, fn($t) => strcasecmp($t, $tag) !== 0));
    }
    q('UPDATE contacts SET tags = ? WHERE id = ?', [$tags ? implode(', ', $tags) : null, $contactId]);
}

/**
 * Score how well an inbound message or ad text matches a comma-separated keyword/phrase list.
 * Exact matches score 1000+len; whole-word/phrase boundary matches score len (longer phrases win).
 */
function keyword_match_score(string $input, string $csvKeywords): int
{
    $in = trim($input);
    $csv = trim($csvKeywords);
    if ($in === '' || $csv === '') return 0;

    $score = 0;
    foreach (explode(',', $csv) as $rawKw) {
        $kw = trim($rawKw);
        if ($kw === '') continue;
        if (strcasecmp($in, $kw) === 0) {
            $score += 1000 + mb_strlen($kw);
        } elseif (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($kw, '/') . '(?![\p{L}\p{N}])/iu', $in) === 1) {
            $score += mb_strlen($kw);
        }
    }
    return $score;
}

/** True if input exactly matches or contains any whole-word/phrase keyword from the comma-separated list. */
function text_matches_keywords(string $input, string $csvKeywords): bool
{
    return keyword_match_score($input, $csvKeywords) > 0;
}

/** Resolve template variable expressions (e.g. "{first_name}", "{city}", "{custom.shop_name}", or static text) for a contact. */
function resolve_template_vars(array $varSpecs, array $contact, array $extra = []): array
{
    $fullName = trim((string)($contact['name'] ?? ''));
    $firstName = trim(explode(' ', $fullName)[0] ?? '') ?: 'there';
    $cf = contact_custom($contact);
    $tokens = array_merge([
        '{name}' => $firstName,
        '{first_name}' => $firstName,
        '{full_name}' => $fullName ?: 'Customer',
        '{phone}' => '+' . ($contact['wa_id'] ?? ''),
        '{email}' => (string)($contact['email'] ?? '-'),
        '{city}' => (string)($contact['city'] ?? '-'),
        '{pincode}' => (string)($contact['pincode'] ?? '-'),
        '{customer_type}' => strtoupper((string)($contact['customer_type'] ?? 'B2C')),
        '{ad_name}' => (string)($contact['ad_name'] ?? '-'),
        '{campaign}' => (string)($contact['ad_campaign_name'] ?? '-'),
    ], $extra);
    foreach ($cf as $k => $v) $tokens['{custom.' . $k . '}'] = (string)$v;

    $out = [];
    foreach ($varSpecs as $spec) {
        $val = strtr((string)$spec, $tokens);
        // Replace any unresolved {custom.*} placeholder with sensible fallback
        $val = preg_replace('/\{[a-z0-9_.]+\}/i', 'there', $val);
        $out[] = trim($val) !== '' ? mb_substr(trim($val), 0, 200) : '-';
    }
    return $out;
}

/** Default business hours structure (Mon-Sat 09:30-19:30 IST). */
function default_business_hours(): array
{
    $d = [];
    foreach (['mon', 'tue', 'wed', 'thu', 'fri', 'sat'] as $k) $d[$k] = ['open' => 1, 'start' => '09:30', 'end' => '19:30'];
    $d['sun'] = ['open' => 0, 'start' => '10:00', 'end' => '17:00'];
    return $d;
}

/** True if the workspace is currently within its configured business hours (and not on a holiday). */
function is_business_open(array $ws): bool
{
    if (empty($ws['business_hours_json'])) return true; // No restriction unless configured
    $bh = json_decode((string)$ws['business_hours_json'], true);
    if (!is_array($bh)) return true;
    $tz = new DateTimeZone(!empty($ws['timezone']) ? (string)$ws['timezone'] : 'Asia/Kolkata');
    $now = new DateTime('now', $tz);
    $today = $now->format('Y-m-d');
    $holidays = array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string)($ws['holidays_json'] ?? ''))));
    if (in_array($today, $holidays, true)) return false;

    $dayKey = strtolower($now->format('D')); // mon..sun
    $cfg = $bh[$dayKey] ?? null;
    if (!$cfg || empty($cfg['open'])) return false;
    $hm = $now->format('H:i');
    return $hm >= ($cfg['start'] ?? '09:00') && $hm <= ($cfg['end'] ?? '19:00');
}

/** Assign a conversation using round-robin across workspace team members (or specific user ID). */
function assign_conversation(int $wsId, int $convId, ?int $specificUserId = null): ?int
{
    if ($specificUserId) {
        $ok = val('SELECT id FROM users WHERE id = ? AND workspace_id = ?', [$specificUserId, $wsId]);
        if ($ok) { q('UPDATE conversations SET assigned_user_id = ? WHERE id = ?', [$specificUserId, $convId]); return $specificUserId; }
    }
    $members = rows("SELECT id FROM users WHERE workspace_id = ? AND role <> 'superadmin' ORDER BY id ASC", [$wsId]);
    if (!$members) return null;
    $last = (int)val('SELECT COALESCE(last_assigned_user_id, 0) FROM workspaces WHERE id = ?', [$wsId]);
    $chosen = (int)$members[0]['id'];
    foreach ($members as $m) {
        if ((int)$m['id'] > $last) { $chosen = (int)$m['id']; break; }
    }
    q('UPDATE conversations SET assigned_user_id = ? WHERE id = ?', [$chosen, $convId]);
    q('UPDATE workspaces SET last_assigned_user_id = ? WHERE id = ?', [$chosen, $wsId]);
    return $chosen;
}

/** Load decrypted workspace integrations row. */
function ws_integrations(int $wsId): array
{
    $r = row('SELECT * FROM workspace_integrations WHERE workspace_id = ?', [$wsId]) ?: [];
    $r['razorpay_key_secret'] = !empty($r['razorpay_key_secret_enc']) ? dec((string)$r['razorpay_key_secret_enc']) : '';
    $r['razorpay_webhook_secret'] = !empty($r['razorpay_webhook_secret_enc']) ? dec((string)$r['razorpay_webhook_secret_enc']) : '';
    $r['meta_ads_token'] = !empty($r['meta_ads_token_enc']) ? dec((string)$r['meta_ads_token_enc']) : '';
    return $r;
}

/** Create a Razorpay Payment Link (supports UPI apps, cards, netbanking + fires webhook on payment). */
function razorpay_create_link(int $wsId, array $order, array $contact): array
{
    $int = ws_integrations($wsId);
    $keyId = trim((string)($int['razorpay_key_id'] ?? ''));
    $keySec = trim((string)($int['razorpay_key_secret'] ?? ''));
    if ($keyId === '' || $keySec === '') {
        return ['ok' => false, 'error' => 'Razorpay API keys are not configured in Integrations.'];
    }
    $paise = (int)round(((float)$order['total']) * 100);
    if ($paise < 100) return ['ok' => false, 'error' => 'Order total must be at least ₹1.'];

    $payload = [
        'amount' => $paise,
        'currency' => $order['currency'] ?? 'INR',
        'accept_partial' => false,
        'reference_id' => 'lw_' . $wsId . '_' . $order['order_number'] . '_' . substr((string)time(), -4),
        'description' => 'Order #' . $order['order_number'],
        'customer' => [
            'name' => $order['customer_name'] ?: ($contact['name'] ?: 'Customer'),
            'contact' => '+' . preg_replace('/\D+/', '', (string)$contact['wa_id']),
        ],
        'notify' => ['sms' => false, 'email' => false],
        'reminder_enable' => false,
        'notes' => [
            'workspace_id' => (string)$wsId,
            'order_id' => (string)$order['id'],
            'order_number' => (string)$order['order_number'],
        ],
    ];
    if (!empty($contact['email'])) $payload['customer']['email'] = $contact['email'];

    $ch = curl_init('https://api.razorpay.com/v1/payment_links');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_USERPWD => "$keyId:$keySec",
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = curl_error($ch);
    curl_close($ch);
    if ($raw === false) return ['ok' => false, 'error' => 'Razorpay network error: ' . $cerr];
    $data = json_decode((string)$raw, true) ?: [];
    if ($code >= 400 || empty($data['short_url'])) {
        return ['ok' => false, 'error' => $data['error']['description'] ?? "Razorpay error (HTTP $code)"];
    }
    q('UPDATE orders SET razorpay_plink_id = ?, razorpay_short_url = ?, updated_at = NOW() WHERE id = ?',
        [$data['id'], $data['short_url'], $order['id']]);
    return ['ok' => true, 'id' => $data['id'], 'url' => $data['short_url']];
}

/** Recognize only supported provider endpoints. The Google response URL is never a POST destination. */
function sheets_webhook_provider(string $url, bool $googleResponse = false): ?string
{
    if (preg_match('/[[:space:][:cntrl:]]/', $url) || str_contains($url, chr(92))) return null;
    $parts = parse_url($url);
    if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        || (isset($parts['port']) && $parts['port'] !== 443)) return null;

    $host = strtolower($parts['host'] ?? '');
    $path = $parts['path'] ?? '';
    if ($googleResponse) {
        return $host === 'script.googleusercontent.com' && $path === '/macros/echo' ? 'google' : null;
    }
    if ($host === 'script.google.com' && preg_match('~^/macros/s/[A-Za-z0-9_-]+/exec$~D', $path)) return 'google';
    if ($host === 'hooks.zapier.com' && preg_match('~^/hooks/catch/[A-Za-z0-9_/-]+/?$~D', $path)) return 'zapier';
    if (in_array($host, ['hook.eu1.make.com', 'hook.eu2.make.com', 'hook.us1.make.com', 'hook.us2.make.com'], true)
        && preg_match('~^/[A-Za-z0-9_-]+/?$~D', $path)) return 'make';
    return null;
}

/** Decode an optional map. Return null for malformed or empty configured maps. */
function sheets_column_map(string $value): ?array
{
    if (trim($value) === '') return [];
    $decoded = json_decode($value);
    if (!is_object($decoded)) return null;
    $map = (array)$decoded;
    if (!$map) return null;
    foreach ($map as $column => $field) {
        if (trim((string)$column) === '' || !is_string($field) || trim($field) === '') return null;
    }
    return $map;
}

/** Send only the selected columns, or the documented default columns when no map is saved. */
function sheets_sync_row(int $wsId, string $sheetKind, array $data, ?string $overrideUrl = null): array
{
    if (!in_array($sheetKind, ['leads', 'orders'], true)) {
        return ['ok' => false, 'error' => 'Unsupported Sheets sync type'];
    }
    $int = ws_integrations($wsId);
    $url = trim((string)($overrideUrl ?: ($int['sheets_webhook_url'] ?? '')));
    $provider = sheets_webhook_provider($url);
    if ($provider === null) {
        return ['ok' => false, 'error' => 'Configure a supported Google Apps Script, Make, or Zapier webhook'];
    }
    $map = sheets_column_map((string)($int['sheets_' . $sheetKind . '_map_json'] ?? ''));
    if ($map === null) return ['ok' => false, 'error' => 'The Sheets column map is invalid'];

    if ($map) {
        $row = [];
        foreach ($map as $column => $field) $row[$column] = $data[$field] ?? '';
    } else {
        $defaults = $sheetKind === 'orders'
            ? ['date', 'order_number', 'name', 'phone', 'items', 'subtotal', 'shipping_fee', 'total', 'payment_method', 'payment_status', 'address', 'ad_source_id']
            : ['date', 'name', 'phone', 'email', 'city', 'pincode', 'customer_type', 'tags', 'ad_source_id', 'ad_headline', 'campaign', 'adset'];
        $row = array_intersect_key($data, array_flip($defaults));
    }
    $payload = json_encode(['sheet' => $sheetKind, 'timestamp' => date('Y-m-d H:i:s'), 'row' => (object)$row], JSON_UNESCAPED_UNICODE);
    if ($payload === false) return ['ok' => false, 'error' => 'Could not encode the Sheets row'];

    // Only Google Content Service can redirect. Fetch its result with a fresh GET and no lead data.
    $request = static function (string $target, ?string $body): array {
        $ch = curl_init($target);
        $options = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_WRITEFUNCTION => static fn($handle, string $chunk): int => strlen($chunk),
        ];
        if ($body !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch) !== false;
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $redirect = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);
        return [$ok, $status, $redirect];
    };
    [$ok, $code, $redirect] = $request($url, $payload);
    if ($ok && $provider === 'google' && in_array($code, [302, 303], true)
        && sheets_webhook_provider($redirect, true) === 'google') {
        [$ok, $code] = $request($redirect, null);
    }
    if (!$ok || $code < 200 || $code >= 300) {
        return ['ok' => false, 'error' => $code ? "Sheets endpoint returned HTTP $code" : 'Could not reach the Sheets endpoint'];
    }
    return ['ok' => true, 'error' => null];
}

/** Enrich CTWA ad_source_id into Campaign + Ad Set + Ad names if Meta Ads token is configured. */
function enrich_ctwa_ad(int $wsId, string $adSourceId): ?array
{
    if ($adSourceId === '' || str_starts_with($adSourceId, 'lp:')) return null;
    $cached = row('SELECT * FROM ad_sources_cache WHERE workspace_id = ? AND ad_source_id = ?', [$wsId, $adSourceId]);
    if ($cached) return $cached;

    $int = ws_integrations($wsId);
    $tok = trim((string)($int['meta_ads_token'] ?? ''));
    if ($tok === '') return null;

    $g = new Graph($tok);
    $res = $g->call('GET', $adSourceId, ['fields' => 'name,adset{id,name},campaign{id,name}']);
    if (!$res['ok']) return null;
    $d = $res['data'];
    $entry = [
        'ad_name' => mb_substr((string)($d['name'] ?? ''), 0, 190) ?: null,
        'adset_id' => mb_substr((string)($d['adset']['id'] ?? ''), 0, 60) ?: null,
        'adset_name' => mb_substr((string)($d['adset']['name'] ?? ''), 0, 190) ?: null,
        'campaign_id' => mb_substr((string)($d['campaign']['id'] ?? ''), 0, 60) ?: null,
        'campaign_name' => mb_substr((string)($d['campaign']['name'] ?? ''), 0, 190) ?: null,
    ];
    q('INSERT IGNORE INTO ad_sources_cache (workspace_id, ad_source_id, ad_name, adset_id, adset_name, campaign_id, campaign_name) VALUES (?,?,?,?,?,?,?)',
        [$wsId, $adSourceId, $entry['ad_name'], $entry['adset_id'], $entry['adset_name'], $entry['campaign_id'], $entry['campaign_name']]);
    return $entry;
}

/** Fire Click-to-WhatsApp offline/business messaging conversion event (Purchase / LeadSubmitted) to Meta Conversions API. */
function meta_capi_event(int $wsId, string $eventName, array $contact, ?string $ctwaClid = null, ?float $value = null): bool
{
    $int = ws_integrations($wsId);
    if (empty($int['meta_capi_enabled']) || empty($int['meta_dataset_id']) || empty($int['meta_ads_token'])) return false;
    $acct = wa_account($wsId);
    $userData = ['ph' => [hash('sha256', preg_replace('/\D+/', '', (string)($contact['wa_id'] ?? '')))]];
    if ($ctwaClid) $userData['ctwa_clid'] = $ctwaClid;
    if ($acct && !empty($acct['waba_id'])) $userData['whatsapp_business_account_id'] = $acct['waba_id'];

    $ev = [
        'event_name' => $eventName,
        'event_time' => time(),
        'action_source' => $ctwaClid ? 'business_messaging' : 'system_generated',
        'user_data' => $userData,
    ];
    if ($ctwaClid) $ev['messaging_channel'] = 'whatsapp';
    if ($value !== null) $ev['custom_data'] = ['currency' => 'INR', 'value' => round($value, 2)];

    $g = new Graph((string)$int['meta_ads_token']);
    $res = $g->call('POST', trim((string)$int['meta_dataset_id']) . '/events', ['data' => [$ev]]);
    return $res['ok'];
}
