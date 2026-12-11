<?php
declare(strict_types=1);

/* ---------- config & db ---------- */

function cfg(string $key, $default = null)
{
    $c = $GLOBALS['LW_CONFIG'] ?? null;
    return is_array($c) && array_key_exists($key, $c) ? $c[$key] : $default;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . cfg('db_host') . ';dbname=' . cfg('db_name') . ';charset=utf8mb4';
        $pdo = new PDO($dsn, cfg('db_user'), cfg('db_pass'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => true, // lets a named param repeat; never bind LIMIT values
        ]);
        $pdo->exec("SET time_zone = '" . (new DateTime())->format('P') . "'");
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function row(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function rows(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function val(string $sql, array $params = [])
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

/* ---------- output helpers ---------- */

function h($s): string
{
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
}

function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

function flash(?string $msg = null, string $type = 'ok')
{
    if ($msg !== null) {
        $_SESSION['flash'][] = ['msg' => $msg, 'type' => $type];
        return null;
    }
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function time_ago(?string $dt): string
{
    if (!$dt) return '';
    $d = time() - strtotime($dt);
    if ($d < 60) return 'now';
    if ($d < 3600) return floor($d / 60) . 'm';
    if ($d < 86400) return floor($d / 3600) . 'h';
    if ($d < 604800) return floor($d / 86400) . 'd';
    return date('d M', strtotime($dt));
}

function inr($n): string
{
    return '₹' . number_format((float)$n, 0);
}

/** Client IP address (truncated for VARCHAR(45)). */
function request_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/** Neutralize spreadsheet formula prefixes (=, +, -, @, tab, CR) on untrusted CSV cells. */
function csv_safe($val): string
{
    $s = (string)($val ?? '');
    if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $s;
    }
    return $s;
}

/** Send transactional plain-text email via configured SMTP (TLS/STARTTLS) or fallback PHP mail(). */
function send_mail(string $to, string $subject, string $body): bool
{
    $to = trim($to);
    if ($to === '' || str_contains($to, "\r") || str_contains($to, "\n")) return false;
    $subject = str_replace(["\r", "\n"], ' ', $subject);
    $host = parse_url((string)cfg('base_url', 'https://leadswave.digital'), PHP_URL_HOST) ?: 'leadswave.digital';
    $fromEmail = (string)cfg('smtp_from', "no-reply@$host");
    $fromName = (string)cfg('app_name', 'LeadWave');

    $smtpHost = trim((string)cfg('smtp_host', ''));
    if ($smtpHost !== '') {
        $port = (int)cfg('smtp_port', 465);
        $user = (string)cfg('smtp_user', '');
        $pass = (string)cfg('smtp_pass', '');
        $remote = ($port === 465 ? 'ssl://' : 'tcp://') . $smtpHost . ':' . $port;
        $fp = @stream_socket_client($remote, $errno, $errstr, 10);
        if (!$fp) return false;
        stream_set_timeout($fp, 10);
        $read = function () use ($fp): string {
            $out = '';
            while (($line = fgets($fp, 515)) !== false) {
                $out .= $line;
                if (isset($line[3]) && $line[3] === ' ') break;
            }
            return $out;
        };
        $cmd = function (string $c, int $expect) use ($fp, $read): bool {
            fwrite($fp, $c . "\r\n");
            $r = $read();
            return (int)substr($r, 0, 3) === $expect;
        };
        if ((int)substr($read(), 0, 3) !== 220) { fclose($fp); return false; }
        if (!$cmd("EHLO $host", 250)) { fclose($fp); return false; }
        if ($port === 587) {
            if (!$cmd('STARTTLS', 220) || !@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) || !$cmd("EHLO $host", 250)) {
                fclose($fp); return false;
            }
        }
        if ($user !== '') {
            if (!$cmd('AUTH LOGIN', 334) || !$cmd(base64_encode($user), 334) || !$cmd(base64_encode($pass), 235)) {
                fclose($fp); return false;
            }
        }
        if (!$cmd("MAIL FROM:<$fromEmail>", 250) || !$cmd("RCPT TO:<$to>", 250) || !$cmd('DATA', 354)) {
            fclose($fp); return false;
        }
        $msg = "Date: " . date('r') . "\r\n"
             . "From: =?UTF-8?B?" . base64_encode($fromName) . "?= <$fromEmail>\r\n"
             . "To: <$to>\r\n"
             . "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n"
             . "MIME-Version: 1.0\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n"
             . "Content-Transfer-Encoding: 8bit\r\n\r\n"
             . preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $body));
        $msg = str_replace("\n", "\r\n", $msg);
        $ok = $cmd($msg . "\r\n.", 250);
        fwrite($fp, "QUIT\r\n");
        fclose($fp);
        return $ok;
    }

    if (!function_exists('mail')) return false;
    return @mail($to, $subject, $body, "From: $fromName <$fromEmail>\r\nContent-Type: text/plain; charset=UTF-8");
}

/* ---------- csrf ---------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">';
}

function csrf_check(): void
{
    $t = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF'] ?? '');
    if (!is_string($t) || !hash_equals(csrf_token(), $t)) {
        http_response_code(419);
        exit('Session expired. Go back and reload the page.');
    }
}

/* ---------- auth ---------- */

function current_user(): ?array
{
    static $u = false;
    if ($u === false) {
        $u = empty($_SESSION['uid']) ? null : row('SELECT * FROM users WHERE id = ?', [$_SESSION['uid']]);
    }
    return $u;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        if (str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')) json_out(['error' => 'Not logged in'], 401);
        redirect(base_path() . 'login.php');
    }
    return $u;
}

function is_superadmin(): bool
{
    return (current_user()['role'] ?? '') === 'superadmin';
}

function require_superadmin(): void
{
    if (!is_superadmin()) {
        http_response_code(403);
        exit('Only the LeadWave admin can open this page.');
    }
}

/** Current workspace id. Superadmin chooses one via workspaces.php (stored in session). */
function ws_id(): ?int
{
    $u = current_user();
    if (!$u) return null;
    if ($u['role'] === 'superadmin') {
        return isset($_SESSION['ws']) ? (int)$_SESSION['ws'] : null;
    }
    return (int)$u['workspace_id'];
}

function require_ws(): int
{
    $id = ws_id();
    if (!$id) {
        if (str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')) json_out(['error' => 'No workspace selected'], 400);
        flash('Pick or create a client workspace first.', 'warn');
        redirect(base_path() . 'workspaces.php');
    }
    if (!is_superadmin()) {
        $w = row('SELECT * FROM workspaces WHERE id = ?', [$id]);
        if (is_file(__DIR__ . '/trial_guard.php')) { require_once __DIR__ . '/trial_guard.php'; lw_trial_guard($w); }
        $isApi = str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
        if (($w['status'] ?? '') === 'paused') {
            if ($isApi) json_out(['error' => 'This account is paused'], 403);
            http_response_code(403);
            exit('This LeadWave account is paused. Please contact your account manager.');
        }
        if (trial_expired($w) && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'billing.php') {
            if ($isApi) json_out(['error' => 'Your free trial has ended. Choose a plan to continue.'], 402);
            redirect(base_path() . 'billing.php');
        }
    }
    return $id;
}

function current_ws(): ?array
{
    $id = ws_id();
    return $id ? row('SELECT * FROM workspaces WHERE id = ?', [$id]) : null;
}

function base_path(): string
{
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    if (str_ends_with($dir, '/api')) $dir = substr($dir, 0, -4);
    return $dir . '/';
}

/* ---------- crypto for stored tokens ---------- */

function enc(string $plain): string
{
    $key = hex2bin((string)cfg('app_key'));
    $iv = random_bytes(12);
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $ct);
}

function dec(string $blob): string
{
    $key = hex2bin((string)cfg('app_key'));
    $raw = base64_decode($blob, true);
    if ($raw === false || strlen($raw) < 29) return '';
    $out = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $out === false ? '' : $out;
}

/* ---------- domain helpers ---------- */

function normalize_phone(string $p): string
{
    $d = preg_replace('/\D+/', '', $p);
    if (strlen($d) === 10) $d = '91' . $d;          // default India for 10-digit numbers
    if (str_starts_with($d, '0') && strlen($d) === 11) $d = '91' . substr($d, 1);
    return $d;
}

function wa_accounts(int $ws): array
{
    return rows('SELECT * FROM wa_accounts WHERE workspace_id = ? ORDER BY id', [$ws]);
}

function wa_account(int $ws, ?int $id = null): ?array
{
    if ($id) return row('SELECT * FROM wa_accounts WHERE id = ? AND workspace_id = ?', [$id, $ws]);
    return row('SELECT * FROM wa_accounts WHERE workspace_id = ? ORDER BY id LIMIT 1', [$ws]);
}

function graph_for(array $acct): Graph
{
    return new Graph(dec($acct['access_token_enc']));
}

function upsert_contact(int $ws, string $waId, ?string $name, string $source): int
{
    q("INSERT INTO contacts (workspace_id, wa_id, name, source) VALUES (?,?,?,?)
        ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id),
            name = COALESCE(NULLIF(name, ''), ?)", [$ws, $waId, $name, $source, $name]);
    return (int)db()->lastInsertId();
}

function get_conversation(int $ws, int $acctId, int $contactId): array
{
    q('INSERT INTO conversations (workspace_id, wa_account_id, contact_id)
        SELECT a.workspace_id, a.id, c.id FROM wa_accounts a JOIN contacts c ON c.workspace_id = a.workspace_id
        WHERE a.workspace_id = ? AND a.id = ? AND c.id = ?
        ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(conversations.id)', [$ws, $acctId, $contactId]);
    $conv = row('SELECT * FROM conversations WHERE workspace_id = ? AND wa_account_id = ? AND contact_id = ?',
        [$ws, $acctId, $contactId]);
    if (!$conv) throw new RuntimeException('No conversation for this workspace, number, and contact.');
    return $conv;
}

/** WhatsApp only allows free-form replies within 24h of the customer's last message. */
function window_open(?string $lastInbound): bool
{
    return $lastInbound !== null && (time() - strtotime($lastInbound)) < 86400;
}

function preview_of(string $type, ?string $body): string
{
    $b = trim((string)$body);
    if ($type === 'text' || $type === 'button' || $type === 'interactive' || $type === 'template') return mb_substr($b, 0, 120);
    return '[' . $type . ']' . ($b !== '' ? ' ' . mb_substr($b, 0, 100) : '');
}

/** Record an outbound message we sent through the API. */
function log_outbound(array $conv, string $type, string $body, ?string $wamid, ?string $error, ?int $userId, $payload = null, ?array $media = null): int
{
    q('INSERT INTO messages (conversation_id, direction, type, body, wamid, status, error_text, sent_by_user_id, media_path, media_mime, media_filename, payload) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [
        $conv['id'], 'out', $type, $body, $wamid, $error ? 'failed' : 'sent', $error, $userId,
        $media['path'] ?? null, $media['mime'] ?? null, $media['filename'] ?? null,
        $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
    ]);
    $id = (int)db()->lastInsertId();
    q("UPDATE conversations SET last_message_at = NOW(), last_preview = ?,
         lead_stage = IF(lead_stage = 'new', 'contacted', lead_stage) WHERE id = ?", [preview_of($type, $body), $conv['id']]);
    return $id;
}

/** Fill {{1}}, {{2}} placeholders for display. */
function fill_params(string $text, array $params): string
{
    return preg_replace_callback('/\{\{(\d+)\}\}/', fn($m) => $params[(int)$m[1] - 1] ?? $m[0], $text);
}

function template_body(array $components): string
{
    foreach ($components as $c) {
        if (strtoupper($c['type'] ?? '') === 'BODY') return (string)($c['text'] ?? '');
    }
    return '';
}

/** Upload a local template header file to Meta's /{phone_id}/media endpoint and cache its media_id for 20 days. */
function ensure_template_meta_media_id(array &$tpl): ?string
{
    $media = (string)($tpl['header_media_url'] ?? '');
    if ($media === '' || !str_starts_with($media, '/')) return null;

    // Reuse cached Meta media_id if uploaded within the last 20 days (Meta retains uploaded media for 30 days)
    if (!empty($tpl['header_media_id']) && !empty($tpl['header_media_uploaded_at'])) {
        if ((time() - strtotime((string)$tpl['header_media_uploaded_at'])) < 20 * 86400) {
            return (string)$tpl['header_media_id'];
        }
    }

    $absPath = LW_ROOT . '/' . ltrim((string)parse_url($media, PHP_URL_PATH), '/');
    if (!is_file($absPath) || empty($tpl['wa_account_id']) || empty($tpl['workspace_id'])) return null;

    $acct = wa_account((int)$tpl['workspace_id'], (int)$tpl['wa_account_id']);
    if (!$acct) return null;

    $ext = strtolower(pathinfo($absPath, PATHINFO_EXTENSION));
    $rule = template_media_types()[$ext] ?? null;
    $mime = $rule ? $rule[0] : ((function_exists('mime_content_type') ? mime_content_type($absPath) : '') ?: 'application/pdf');

    $up = graph_for($acct)->uploadMedia($acct['phone_number_id'], $absPath, (string)$mime, basename($absPath));
    if (!$up['ok'] || empty($up['data']['id'])) return null;

    $mid = (string)$up['data']['id'];
    if (!empty($tpl['id'])) {
        q('UPDATE templates SET header_media_id = ?, header_media_uploaded_at = NOW() WHERE id = ?', [$mid, $tpl['id']]);
    }
    $tpl['header_media_id'] = $mid;
    $tpl['header_media_uploaded_at'] = date('Y-m-d H:i:s');
    return $mid;
}

/** Build the API payload for sending a template: media header (via Meta media_id to avoid 403 link blocks) + body params. */
function template_payload(array $tpl, array $bodyParams, ?string $mediaUrl = null): array
{
    $t = ['name' => $tpl['name'], 'language' => ['code' => $tpl['language']]];
    $components = [];
    $fmt = strtoupper((string)($tpl['header_format'] ?? ''));
    $media = $mediaUrl ?: (string)($tpl['header_media_url'] ?? '');
    if (in_array($fmt, ['IMAGE', 'VIDEO', 'DOCUMENT'], true) && $media !== '') {
        $kind = strtolower($fmt);
        $fname = basename(parse_url($media, PHP_URL_PATH) ?: 'document.pdf');
        $metaMediaId = $mediaUrl === null ? ensure_template_meta_media_id($tpl) : null;
        if ($metaMediaId) {
            $obj = ['id' => $metaMediaId];
        } else {
            if (str_starts_with($media, '/')) $media = rtrim((string)cfg('base_url', ''), '/') . $media;
            $obj = ['link' => $media];
        }
        if ($kind === 'document') $obj['filename'] = $fname;
        $components[] = ['type' => 'header', 'parameters' => [['type' => $kind, $kind => $obj]]];
    }
    if ($bodyParams) {
        $components[] = [
            'type' => 'body',
            'parameters' => array_map(fn($p) => ['type' => 'text', 'text' => (string)$p], $bodyParams),
        ];
    }
    if ($components) $t['components'] = $components;
    return $t;
}

/** Text stored in the inbox for a sent template, with a line for any media header. */
function template_display_body(array $tpl, array $bodyParams): string
{
    $body = fill_params((string)$tpl['body_text'], $bodyParams);
    $fmt = strtoupper((string)($tpl['header_format'] ?? ''));
    $media = (string)($tpl['header_media_url'] ?? '');
    if (in_array($fmt, ['IMAGE', 'VIDEO', 'DOCUMENT'], true) && $media !== '') {
        $label = ['IMAGE' => 'Image', 'VIDEO' => 'Video', 'DOCUMENT' => 'PDF'][$fmt];
        $body = "📎 $label: " . basename((string)parse_url($media, PHP_URL_PATH)) . "\n" . $body;
    }
    return $body;
}

/** Header format of a template from its Meta components (TEXT, IMAGE, VIDEO, DOCUMENT or null). */
function template_header_format(array $components): ?string
{
    foreach ($components as $c) {
        if (strtoupper($c['type'] ?? '') === 'HEADER') return strtoupper((string)($c['format'] ?? 'TEXT'));
    }
    return null;
}

/** Media rules for template headers: extension => [mime, max bytes, kind]. */
function template_media_types(): array
{
    return [
        'jpg' => ['image/jpeg', 5 << 20, 'IMAGE'], 'jpeg' => ['image/jpeg', 5 << 20, 'IMAGE'], 'png' => ['image/png', 5 << 20, 'IMAGE'],
        'mp4' => ['video/mp4', 16 << 20, 'VIDEO'],
        'pdf' => ['application/pdf', 16 << 20, 'DOCUMENT'],
    ];
}

/** Save an uploaded template header file under /uploads/tpl. Returns [publicPath, absPath, mime] or throws. */
function save_template_media(string $field, int $wsId, string $kind): array
{
    $f = $_FILES[$field] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Choose a file for the header.');
    if ($f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('The file could not be uploaded. It may be too large for the server.');
    $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
    $rule = template_media_types()[$ext] ?? null;
    if (!$rule || $rule[2] !== $kind) {
        $allowed = ['IMAGE' => 'JPG or PNG', 'VIDEO' => 'MP4', 'DOCUMENT' => 'PDF'][$kind] ?? '';
        throw new RuntimeException("For a " . strtolower($kind) . " header, upload a $allowed file.");
    }
    if ($f['size'] > $rule[1]) throw new RuntimeException('That file is too large. Images can be up to 5 MB; videos and PDFs up to 16 MB.');
    $mime = (string)(function_exists('mime_content_type') ? mime_content_type($f['tmp_name']) : $rule[0]);
    $okMime = ['IMAGE' => ['image/jpeg', 'image/png'], 'VIDEO' => ['video/mp4', 'application/mp4'], 'DOCUMENT' => ['application/pdf']][$kind];
    if (!in_array($mime, $okMime, true)) throw new RuntimeException('That file does not look like a valid ' . strtolower($kind) . '.');
    // Keep the original file name (recipients see it on documents) inside a random folder.
    $sub = $wsId . '-' . bin2hex(random_bytes(8));
    $dir = LW_ROOT . '/uploads/tpl/' . $sub;
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $base = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', pathinfo((string)$f['name'], PATHINFO_FILENAME)), '._-') ?: 'file';
    $name = mb_substr($base, 0, 80) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
    if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) throw new RuntimeException('The file could not be saved.');
    return ["/uploads/tpl/$sub/$name", "$dir/$name", $rule[0]];
}

/** Ensure private /uploads/media/<wsId> directory exists and is blocked from direct Apache HTTP access. */
function ensure_private_media_dir(int $wsId): string
{
    $root = LW_ROOT . '/uploads/media';
    if (!is_dir($root)) mkdir($root, 0755, true);
    $ht = "$root/.htaccess";
    if (!is_file($ht)) @file_put_contents($ht, "Options -Indexes -ExecCGI\nRequire all denied\n");
    $dir = "$root/$wsId";
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    return $dir;
}

/** Map MIME type to a safe file extension for stored WhatsApp chat media. */
function media_ext_for_mime(string $mime, string $fallbackExt = 'bin'): string
{
    $map = [
        'image/jpeg' => 'jpg', 'image/jpg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'audio/ogg' => 'ogg', 'audio/opus' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/amr' => 'amr',
        'video/mp4' => 'mp4', 'video/3gpp' => '3gp',
        'application/pdf' => 'pdf', 'text/plain' => 'txt', 'text/csv' => 'csv',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];
    return $map[strtolower(trim(explode(';', $mime)[0]))] ?? $fallbackExt;
}

/** Download inbound WhatsApp media by Meta media ID, cache privately on disk, and update messages row. */
function fetch_and_cache_inbound_media(int $wsId, array $acct, int $msgId, string $mediaId, ?string $origName = null): ?array
{
    $g = graph_for($acct);
    $info = $g->mediaInfo($mediaId);
    if (!$info['ok'] || empty($info['data']['url'])) return null;
    $dl = $g->downloadMedia((string)$info['data']['url']);
    if (!$dl['ok'] || $dl['bytes'] === '') return null;

    $mime = $dl['mime'] ?: (string)($info['data']['mime_type'] ?? 'application/octet-stream');
    $origExt = $origName ? strtolower(preg_replace('/[^a-z0-9]/i', '', pathinfo($origName, PATHINFO_EXTENSION))) : '';
    $ext = media_ext_for_mime($mime, $origExt ?: 'bin');
    $dir = ensure_private_media_dir($wsId);
    $stored = $msgId . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (file_put_contents("$dir/$stored", $dl['bytes']) === false) return null;

    $relPath = "uploads/media/$wsId/$stored";
    $cleanName = $origName ? mb_substr(trim((string)preg_replace('/[^\w.\- ()]+/u', '_', $origName)), 0, 180) : "$msgId.$ext";
    q('UPDATE messages SET media_path = ?, media_mime = ?, media_filename = COALESCE(media_filename, ?) WHERE id = ?',
        [$relPath, mb_substr($mime, 0, 100), $cleanName, $msgId]);
    return ['path' => $relPath, 'mime' => $mime, 'filename' => $cleanName];
}

const LEAD_STAGES = ['new' => 'New', 'contacted' => 'Contacted', 'qualified' => 'Qualified', 'site_visit' => 'Site visit', 'won' => 'Won', 'lost' => 'Lost', 'junk' => 'Junk'];
/** Why a lead was marked junk. Same keys as Marketio's lead outcomes. */
const JUNK_REASONS = ['wrong_number' => 'Wrong number', 'not_interested' => 'Not interested', 'outside_area' => 'Outside service area', 'spam' => 'Spam', 'duplicate' => 'Duplicate', 'no_budget' => 'No budget', 'other' => 'Other'];
