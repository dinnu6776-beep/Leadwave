<?php
declare(strict_types=1);

/** Minimal client for the WhatsApp Cloud API (Meta Graph API). */
class Graph
{
    private string $token;

    public function __construct(string $token)
    {
        $this->token = $token;
    }

    public static function base(): string
    {
        // 'graph_base' is only for local testing against a mock server
        return rtrim((string)cfg('graph_base', 'https://graph.facebook.com'), '/') . '/' . cfg('graph_version', 'v25.0') . '/';
    }

    /** @return array{ok:bool,status:int,data:array,error:?string} */
    public function call(string $method, string $path, array $params = [], ?string $token = null): array
    {
        $url = self::base() . ltrim($path, '/');
        $ch = curl_init();
        $headers = ['Authorization: Bearer ' . ($token ?? $this->token)];
        if ($method === 'GET') {
            if ($params) $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($params);
        } else {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($params, JSON_UNESCAPED_UNICODE));
        }
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);

        if ($raw === false) return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'Network error: ' . $cerr];
        $data = json_decode((string)$raw, true) ?: [];
        if ($status >= 400 || isset($data['error'])) {
            $e = $data['error'] ?? [];
            $msg = trim(($e['error_user_msg'] ?? '') ?: ($e['message'] ?? 'Unknown error'));
            if (!empty($e['code'])) $msg .= ' (code ' . $e['code'] . ')';
            return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $msg];
        }
        return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => null];
    }

    public function sendText(string $phoneId, string $to, string $body): array
    {
        return $this->call('POST', "$phoneId/messages", [
            'messaging_product' => 'whatsapp', 'recipient_type' => 'individual',
            'to' => $to, 'type' => 'text', 'text' => ['preview_url' => true, 'body' => $body],
        ]);
    }

    public function sendTemplate(string $phoneId, string $to, array $template): array
    {
        return $this->call('POST', "$phoneId/messages", [
            'messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => $template,
        ]);
    }

    public function markRead(string $phoneId, string $wamid): array
    {
        return $this->call('POST', "$phoneId/messages", [
            'messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $wamid,
        ]);
    }

    public function phoneInfo(string $phoneId): array
    {
        return $this->call('GET', $phoneId, ['fields' => 'display_phone_number,verified_name,quality_rating,messaging_limit_tier']);
    }

    /** Parse Meta messaging_limit_tier (e.g. TIER_250, TIER_2K) into integer daily limit (0 = unlimited). */
    public static function tierToLimit(?string $tier): int
    {
        return match (strtoupper((string)$tier)) {
            'TIER_50' => 50,
            'TIER_250' => 250,
            'TIER_1K' => 1000,
            'TIER_2K' => 2000,
            'TIER_10K' => 10000,
            'TIER_100K' => 100000,
            'TIER_UNLIMITED' => 0,
            default => 250,
        };
    }

    /** Send interactive messages: reply buttons, list menus, catalog_message, product_list, or WhatsApp Flow. */
    public function sendInteractive(string $phoneId, string $to, array $interactive): array
    {
        return $this->call('POST', "$phoneId/messages", [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'interactive',
            'interactive' => $interactive,
        ]);
    }

    /** Create a WhatsApp Flow on Meta and upload its static JSON definition. */
    public function createFlow(string $wabaId, string $name, array $categories = ['OTHER']): array
    {
        return $this->call('POST', "$wabaId/flows", ['name' => $name, 'categories' => $categories]);
    }

    public function uploadFlowJson(string $flowId, string $flowJson): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lwflow_');
        file_put_contents($tmp, $flowJson);
        $ch = curl_init(self::base() . "$flowId/assets");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token],
            CURLOPT_POSTFIELDS => [
                'name' => 'flow.json',
                'asset_type' => 'FLOW_JSON',
                'file' => new CURLFile($tmp, 'application/json', 'flow.json'),
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);
        @unlink($tmp);
        if ($raw === false) return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'Network error: ' . $cerr];
        $data = json_decode((string)$raw, true) ?: [];
        if ($status >= 400 || isset($data['error']) || !empty($data['validation_errors'])) {
            $ve = $data['validation_errors'][0]['message'] ?? null;
            $msg = $ve ?: (($data['error']['error_user_msg'] ?? '') ?: ($data['error']['message'] ?? 'Flow JSON validation failed'));
            return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $msg];
        }
        return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => null];
    }

    public function publishFlow(string $flowId): array
    {
        return $this->call('POST', "$flowId/publish");
    }

    public function templates(string $wabaId): array
    {
        $all = [];
        $after = null;
        for ($page = 0; $page < 10; $page++) {
            $params = ['fields' => 'id,name,status,category,language,components', 'limit' => 100];
            if ($after) $params['after'] = $after;
            $res = $this->call('GET', "$wabaId/message_templates", $params);
            if (!$res['ok']) return $res;
            foreach ($res['data']['data'] ?? [] as $row) $all[] = $row;
            $next = $res['data']['paging']['cursors']['after'] ?? null;
            if (!$next || empty($res['data']['paging']['next'])) break;
            $after = (string)$next;
        }
        return ['ok' => true, 'status' => 200, 'data' => $all, 'error' => null];
    }

    /** Look up temporary download URL and metadata for a WhatsApp media ID. */
    public function mediaInfo(string $mediaId): array
    {
        return $this->call('GET', $mediaId);
    }

    /** Download binary media from Meta's temporary lookaside URL. */
    public function downloadMedia(string $url, int $maxBytes = 20971520): array
    {
        $ch = curl_init($url);
        $buf = '';
        $aborted = false;
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token, 'User-Agent: LeadWave/1.0'],
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$buf, $maxBytes, &$aborted): int {
                if (strlen($buf) + strlen($chunk) > $maxBytes) { $aborted = true; return 0; }
                $buf .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $mime = strtolower(trim(explode(';', (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE))[0]));
        $cerr = curl_error($ch);
        curl_close($ch);
        if ($aborted) return ['ok' => false, 'bytes' => '', 'mime' => '', 'error' => 'Media file exceeds maximum allowed size'];
        if ($ok === false || $status >= 400 || $buf === '') {
            return ['ok' => false, 'bytes' => '', 'mime' => '', 'error' => $cerr ?: "Media download failed (HTTP $status)"];
        }
        return ['ok' => true, 'bytes' => $buf, 'mime' => $mime, 'error' => null];
    }

    /** Upload a file to WhatsApp Cloud API /{phone_id}/media for outbound chat messages. */
    public function uploadMedia(string $phoneId, string $filePath, string $mime, string $fileName): array
    {
        $ch = curl_init(self::base() . "$phoneId/media");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token],
            CURLOPT_POSTFIELDS => [
                'messaging_product' => 'whatsapp',
                'type' => $mime,
                'file' => new CURLFile($filePath, $mime, $fileName),
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 90,
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);
        if ($raw === false) return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'Network error: ' . $cerr];
        $data = json_decode((string)$raw, true) ?: [];
        if ($status >= 400 || empty($data['id'])) {
            $e = $data['error'] ?? [];
            $msg = trim(($e['error_user_msg'] ?? '') ?: ($e['message'] ?? 'Media upload failed'));
            return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $msg];
        }
        return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => null];
    }

    /** Send an image, document, video, or audio message inside the 24-hour window. */
    public function sendMedia(string $phoneId, string $to, string $kind, string $mediaId, string $caption = '', string $fileName = ''): array
    {
        $obj = ['id' => $mediaId];
        if ($caption !== '' && in_array($kind, ['image', 'video', 'document'], true)) $obj['caption'] = $caption;
        if ($fileName !== '' && $kind === 'document') $obj['filename'] = $fileName;
        return $this->call('POST', "$phoneId/messages", [
            'messaging_product' => 'whatsapp', 'recipient_type' => 'individual',
            'to' => $to, 'type' => $kind, $kind => $obj,
        ]);
    }

    /**
     * Upload a sample file with Meta's Resumable Upload API and return its handle,
     * which template creation needs for image/video/document headers.
     * @return array{ok:bool,status:int,data:array,error:?string}
     */
    public function uploadHandle(string $appId, string $filePath, string $mime, string $fileName): array
    {
        $size = (int)filesize($filePath);
        $start = $this->rawPost(self::base() . $appId . '/uploads?' . http_build_query([
            'file_name' => $fileName, 'file_length' => $size, 'file_type' => $mime,
        ]), ['Authorization: Bearer ' . $this->token], '');
        if (!$start['ok'] || empty($start['data']['id'])) return $start['ok'] ? ['ok' => false, 'status' => 0, 'data' => $start['data'], 'error' => 'Meta did not start the upload'] : $start;
        $up = $this->rawPost(self::base() . $start['data']['id'], ['Authorization: OAuth ' . $this->token, 'file_offset: 0'], (string)file_get_contents($filePath));
        if ($up['ok'] && empty($up['data']['h'])) return ['ok' => false, 'status' => $up['status'], 'data' => $up['data'], 'error' => 'Meta did not return a file handle'];
        return $up;
    }

    private function rawPost(string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);
        if ($raw === false) return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'Network error: ' . $cerr];
        $data = json_decode((string)$raw, true) ?: [];
        if ($status >= 400 || isset($data['error'])) {
            $e = $data['error'] ?? [];
            $msg = trim(($e['error_user_msg'] ?? '') ?: ($e['message'] ?? 'Upload failed'));
            return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $msg];
        }
        return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => null];
    }

    public function createTemplate(string $wabaId, array $tpl): array
    {
        return $this->call('POST', "$wabaId/message_templates", $tpl);
    }

    public function subscribeApp(string $wabaId): array
    {
        return $this->call('POST', "$wabaId/subscribed_apps");
    }

    public function registerPhone(string $phoneId, string $pin): array
    {
        return $this->call('POST', "$phoneId/register", ['messaging_product' => 'whatsapp', 'pin' => $pin]);
    }

    /** Embedded Signup: exchange the code from FB.login for a business token. */
    public static function exchangeCode(string $code): array
    {
        $res = (new self(''))->call('GET', 'oauth/access_token', [
            'client_id' => cfg('meta_app_id'), 'client_secret' => cfg('meta_app_secret'), 'code' => $code,
        ], '');
        if (!$res['ok'] || empty($res['data']['access_token'])) {
            return ['ok' => false, 'error' => $res['error'] ?: ($res['data']['error']['message'] ?? 'Could not exchange code'), 'data' => $res['data']];
        }
        return ['ok' => true, 'error' => null, 'data' => $res['data']];
    }
}
