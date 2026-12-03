<?php
// server/api/web_push.php
// Phone / desktop push notifications for agents (Web Push, RFC 8030/8291/8292).
//
// No extra library: the message is encrypted (aes128gcm) and signed (VAPID, ES256)
// with PHP's own openssl, so the deploy needs nothing new from composer.
//
// Keys ("VAPID keys") identify BeeChat to Google/Apple/Mozilla push services.
// Where they come from, in order:
//   1. environment variables BEECHAT_VAPID_PUBLIC (base64url) + BEECHAT_VAPID_PRIVATE_PEM;
//   2. a file .beechat_vapid.php kept OUTSIDE the website folder (one level above
//      public_html on Hostinger), so deploys never touch it and it is never in git;
//   3. if neither exists yet, a key pair is created in that file on first use
//      (falling back to server/api/ if the folder above is not writable; the file is
//      PHP, so requesting it over the web prints nothing).
// Deleting the file means every phone has to turn notifications on again.
//
// Sending happens after the API response has gone back to the browser, so a slow
// push service never slows down a visitor's chat.

if (!function_exists('pushB64UrlEncode')) {
    function pushB64UrlEncode($data) { return rtrim(strtr(base64_encode($data), '+/', '-_'), '='); }
    function pushB64UrlDecode($data) {
        if (!is_string($data) || !preg_match('/^[A-Za-z0-9_-]*={0,2}$/', $data)) return false;
        $data = rtrim($data, '=');
        $pad = strlen($data) % 4;
        if ($pad) $data .= str_repeat('=', 4 - $pad);
        return base64_decode(strtr($data, '-_', '+/'), true);
    }
}

/** openssl on Windows/XAMPP sometimes needs to be told where openssl.cnf is. */
function pushOpensslNewEcKey() {
    $args = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
    $key = @openssl_pkey_new($args);
    if ($key) return $key;
    foreach ([getenv('OPENSSL_CONF'), PHP_BINDIR . '/extras/openssl/openssl.cnf', dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf', 'C:/xampp/apache/conf/openssl.cnf'] as $cnf) {
        if ($cnf && @is_file($cnf)) {
            $key = @openssl_pkey_new($args + ['config' => $cnf]);
            if ($key) return $key;
        }
    }
    return null;
}

function pushExportPrivatePem($key) {
    $pem = null;
    if (@openssl_pkey_export($key, $pem)) return $pem;
    foreach ([getenv('OPENSSL_CONF'), PHP_BINDIR . '/extras/openssl/openssl.cnf', dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf', 'C:/xampp/apache/conf/openssl.cnf'] as $cnf) {
        if ($cnf && @is_file($cnf) && @openssl_pkey_export($key, $pem, null, ['config' => $cnf])) return $pem;
    }
    return null;
}

/** 65-byte uncompressed P-256 public point (0x04 || X || Y) of a key. */
function pushRawPublicKey($key) {
    $d = openssl_pkey_get_details($key);
    if (!$d || empty($d['ec']['x'])) return null;
    return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
}

/** Turn a 65-byte P-256 public point into a key openssl can use. */
function pushPublicKeyFromRaw($raw) {
    if (strlen($raw) !== 65 || $raw[0] !== "\x04") return null;
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    return openssl_pkey_get_public($pem) ?: null;
}

function pushVapidFileCandidates() {
    return [
        dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '.beechat_vapid.php', // outside public_html
        __DIR__ . DIRECTORY_SEPARATOR . '.beechat_vapid.php',             // fallback
    ];
}

/** ['public' => base64url raw key, 'private_pem' => PEM] or null. */
function getVapidKeys() {
    static $keys = null;
    if ($keys !== null) return $keys ?: null;

    $envPub = getenv('BEECHAT_VAPID_PUBLIC');
    $envPriv = getenv('BEECHAT_VAPID_PRIVATE_PEM');
    if ($envPub && $envPriv) return $keys = ['public' => $envPub, 'private_pem' => str_replace('\n', "\n", $envPriv)];

    $read = function ($f) {
        if (!@is_file($f)) return null;
        $k = @include $f;
        return (is_array($k) && !empty($k['public']) && !empty($k['private_pem'])) ? $k : null;
    };
    $files = pushVapidFileCandidates();
    foreach ($files as $f) {
        if ($k = $read($f)) return $keys = $k;
    }

    // First run: make a key pair. 'x' mode only succeeds if the file does not exist,
    // so two requests racing here end up sharing whichever file won.
    $key = pushOpensslNewEcKey();
    $pem = $key ? pushExportPrivatePem($key) : null;
    $pub = $key ? pushRawPublicKey($key) : null;
    if (!$pem || !$pub) {
        error_log('BeeChat push: could not create VAPID keys (openssl EC support missing?)');
        $keys = false;
        return null;
    }
    $body = "<?php\n// BeeChat push-notification keys (VAPID). Keep private. Deleting this file means\n// every device has to turn notifications on again.\nreturn " . var_export(['public' => pushB64UrlEncode($pub), 'private_pem' => $pem], true) . ";\n";
    foreach ($files as $f) {
        $dir = dirname($f);
        if (!@is_dir($dir) || !@is_writable($dir)) continue;
        $h = @fopen($f, 'x');
        if ($h) { fwrite($h, $body); fclose($h); @chmod($f, 0600); }
        if ($k = $read($f)) return $keys = $k;
    }
    error_log('BeeChat push: no writable place for the VAPID key file');
    $keys = false;
    return null;
}

/** Only real browser push services; stops the server being used to call other URLs. */
function pushEndpointAllowed($endpoint) {
    $u = parse_url((string)$endpoint);
    if (!$u || ($u['scheme'] ?? '') !== 'https' || empty($u['host'])) return false;
    $host = strtolower($u['host']);
    foreach (['fcm.googleapis.com', 'android.googleapis.com', 'updates.push.services.mozilla.com', 'push.services.mozilla.com', 'push.apple.com', 'notify.windows.com'] as $ok) {
        if ($host === $ok || substr($host, -strlen('.' . $ok)) === '.' . $ok) return true;
    }
    return false;
}

function ensurePushTable($pdo) {
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS push_subscriptions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        tenant_id INT NOT NULL,
        user_id INT NOT NULL,
        endpoint TEXT NOT NULL,
        endpoint_hash CHAR(64) NOT NULL,
        p256dh VARCHAR(255) NOT NULL,
        auth VARCHAR(64) NOT NULL,
        notify_chats TINYINT(1) NOT NULL DEFAULT 1,
        notify_tickets TINYINT(1) NOT NULL DEFAULT 1,
        user_agent VARCHAR(255) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        last_success_at TIMESTAMP NULL DEFAULT NULL,
        UNIQUE KEY uq_endpoint (endpoint_hash),
        KEY idx_tenant (tenant_id),
        KEY idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** VAPID "Authorization" header value for one push service. */
function pushVapidHeader($endpoint, $keys, $subject) {
    $u = parse_url($endpoint);
    $aud = $u['scheme'] . '://' . $u['host'];
    $h = pushB64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $p = pushB64UrlEncode(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $subject]));
    $priv = openssl_pkey_get_private($keys['private_pem']);
    if (!$priv || !openssl_sign("$h.$p", $der, $priv, OPENSSL_ALGO_SHA256)) return null;
    // DER ECDSA signature -> raw r||s (32 bytes each)
    $off = 3; // 0x30 len 0x02
    $rLen = ord($der[$off]); $r = substr($der, $off + 1, $rLen);
    $off = $off + 1 + $rLen + 1;
    $sLen = ord($der[$off]); $s = substr($der, $off + 1, $sLen);
    $r = str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT);
    $s = str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    return 'vapid t=' . "$h.$p." . pushB64UrlEncode($r . $s) . ', k=' . $keys['public'];
}

/** Encrypt a payload for one subscription (RFC 8291, aes128gcm). Returns the body or null. */
function pushEncrypt($payload, $p256dhB64, $authB64) {
    $uaPublic = pushB64UrlDecode($p256dhB64);
    $authSecret = pushB64UrlDecode($authB64);
    if (!$uaPublic || strlen($uaPublic) !== 65 || !$authSecret) return null;
    $uaKey = pushPublicKeyFromRaw($uaPublic);
    $asKey = pushOpensslNewEcKey();
    if (!$uaKey || !$asKey) return null;
    $asPublic = pushRawPublicKey($asKey);
    $ecdh = openssl_pkey_derive($uaKey, $asKey, 32);
    if ($ecdh === false || !$asPublic) return null;

    $ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $uaPublic . $asPublic, $authSecret);
    $salt = random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $tag = '';
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($ct === false) return null;
    return $salt . pack('N', 4096) . chr(65) . $asPublic . $ct . $tag;
}

function pushSubject() {
    global $pdo;
    try {
        $mail = $pdo->query("SELECT setting_value FROM platform_settings WHERE setting_key = 'support_email'")->fetchColumn();
        if ($mail && filter_var($mail, FILTER_VALIDATE_EMAIL)) return 'mailto:' . $mail;
        $url = $pdo->query("SELECT setting_value FROM platform_settings WHERE setting_key = 'seo_canonical_url'")->fetchColumn();
        if ($url && strpos($url, 'https://') === 0) return rtrim($url, '/');
    } catch (Exception $e) { /* ignore */ }
    return 'https://www.beechat.online';
}

/**
 * Send one notification to a list of subscription rows. Removes subscriptions the
 * push service says are gone (404/410). Returns [subscription id => HTTP status].
 */
function sendPushToSubscriptions(array $subs, array $message) {
    global $pdo;
    $keys = getVapidKeys();
    if (!$keys || !$subs || !function_exists('curl_multi_init')) return [];
    $payload = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (strlen($payload) > 3000) { // push services cap payloads at ~4 KB
        $message['body'] = mb_substr($message['body'] ?? '', 0, 200);
        $payload = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $subject = pushSubject();
    $mh = curl_multi_init();
    $handles = [];
    foreach ($subs as $sub) {
        if (!pushEndpointAllowed($sub['endpoint'])) continue;
        $body = pushEncrypt($payload, $sub['p256dh'], $sub['auth']);
        $auth = pushVapidHeader($sub['endpoint'], $keys, $subject);
        if ($body === null || $auth === null) continue;
        $ch = curl_init($sub['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_HTTPHEADER => [
                'Authorization: ' . $auth,
                'Content-Encoding: aes128gcm',
                'Content-Type: application/octet-stream',
                'TTL: ' . (int)($message['ttl'] ?? 86400),
                'Urgency: high',
            ],
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[(int)$sub['id']] = $ch;
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 1.0);
    } while ($running && $status === CURLM_OK);

    $result = [];
    foreach ($handles as $id => $ch) {
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $result[$id] = $code;
        try {
            if ($code === 404 || $code === 410) {
                $pdo->prepare("DELETE FROM push_subscriptions WHERE id = ?")->execute([$id]);
            } elseif ($code >= 200 && $code < 300) {
                $pdo->prepare("UPDATE push_subscriptions SET last_success_at = NOW() WHERE id = ?")->execute([$id]);
            } else {
                error_log("BeeChat push: subscription $id got HTTP $code " . substr((string)curl_multi_getcontent($ch), 0, 200));
            }
        } catch (Exception $e) { /* ignore */ }
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $result;
}

/**
 * Which dashboard events become phone notifications, and in which group
 * (each device can turn "chats" and "tickets" on or off).
 */
function pushCategoryFor($type) {
    $map = [
        'visitor_waiting' => 'chats',
        'visitor_message' => 'chats',
        'chat_assigned'   => 'chats',
        'new_ticket'      => 'tickets',
        'ticket_reply'    => 'tickets',
        'ticket'          => 'tickets',
    ];
    return $map[$type] ?? null;
}

/**
 * Queue a push for a workspace's agents; it is sent after the response is finished.
 * $meta: lead_id (opens that chat; a claimed chat only notifies its agent),
 *        ticket (tracking id to open), agent_id (only this agent), skip_user (not this user).
 */
function queueWebPush($tenantId, $type, $title, $body, $link = '', array $meta = []) {
    $category = pushCategoryFor($type);
    if ($category === null || !$tenantId) return;
    // "Chat claimed" is the agent's own action; only a transfer (to a named agent) is news.
    if ($type === 'chat_assigned' && empty($meta['agent_id'])) return;
    static $queue = null;
    if ($queue === null) {
        $queue = [];
        register_shutdown_function(function () use (&$queue) {
            if (!$queue) return;
            // Let the browser have its answer first, then talk to the push services.
            if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
            elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request();
            @ignore_user_abort(true);
            foreach ($queue as $job) {
                try { deliverWebPush(...$job); } catch (Throwable $e) { error_log('BeeChat push: ' . $e->getMessage()); }
            }
        });
    }
    $queue[] = [(int)$tenantId, $type, $category, $title, $body, $link, $meta];
}

function deliverWebPush($tenantId, $type, $category, $title, $body, $link, array $meta) {
    global $pdo;
    ensurePushTable($pdo);

    $onlyUser = isset($meta['agent_id']) ? (int)$meta['agent_id'] : 0;
    $url = '/dashboard';
    $tag = $type;
    if (!empty($meta['lead_id'])) {
        $leadId = (int)$meta['lead_id'];
        $url = '/dashboard/leads?lead=' . $leadId;
        $tag = 'chat-' . $leadId;
        if (!$onlyUser && $type === 'visitor_message') {
            // A chat an agent has claimed: only that agent hears about new messages.
            $st = $pdo->prepare("SELECT assigned_to FROM leads WHERE id = ? AND tenant_id = ?");
            $st->execute([$leadId, $tenantId]);
            $assigned = (int)$st->fetchColumn();
            if ($assigned) $onlyUser = $assigned;
        }
    } elseif (!empty($meta['ticket'])) {
        $url = '/dashboard/tickets?ticket=' . rawurlencode($meta['ticket']);
        $tag = 'ticket-' . $meta['ticket'];
    } elseif ($category === 'tickets') {
        $url = '/dashboard/tickets';
    } elseif ($link) {
        $url = $link;
    }

    $col = $category === 'tickets' ? 'notify_tickets' : 'notify_chats';
    $sql = "SELECT ps.* FROM push_subscriptions ps JOIN users u ON u.id = ps.user_id
            WHERE ps.tenant_id = ? AND u.tenant_id = ps.tenant_id AND ps.$col = 1";
    $args = [$tenantId];
    if ($onlyUser) { $sql .= " AND ps.user_id = ?"; $args[] = $onlyUser; }
    if (!empty($meta['skip_user'])) { $sql .= " AND ps.user_id <> ?"; $args[] = (int)$meta['skip_user']; }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $subs = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$subs) return;

    sendPushToSubscriptions($subs, [
        'title' => $title,
        'body'  => mb_substr(trim((string)$body), 0, 180),
        'url'   => $url,
        'tag'   => $tag,
        'type'  => $type,
    ]);
}
